<?php

declare(strict_types=1);

namespace MiniWms\Core;

use LogicException;
use MiniWms\Dto\User;
use MiniWms\Enum\Access;
use MiniWms\Exception\NotFoundException;
use MiniWms\Service\AuthService;
use mysqli_sql_exception;
use Throwable;

final class App
{
    private const MAX_TRACE_FRAMES = 10;

    private const SECURITY_HEADERS = [
        'Content-Security-Policy' => "default-src 'self'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'",
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
        'Referrer-Policy' => 'same-origin',
        'Permissions-Policy' => 'geolocation=(), camera=(), microphone=()',
    ];

    public function __construct(
        private readonly Container $container,
        private readonly Router $router,
    ) {
    }

    public function handle(Request $request): Response
    {
        try {
            $view = $this->container->get(View::class);
            // Reset first, so an error page never shows data left over from an earlier request.
            $view->share('currentUser', null);
            $view->share('csrfToken', '');
            $view->share('currentPath', $request->path);
            $view->share('flashes', []);

            $match = $this->router->match($request->method, $request->path);
            if ($match->route?->access === Access::Webhook) {
                // No session is started, so no cookie is sent.
                $response = $this->call($request, $match->route, $match->params);
            } else {
                $this->container->get(Session::class)->start();
                $auth = $this->container->get(AuthService::class);
                $auth->forgetCurrentUser();
                $response = $this->dispatch($request, $match, $auth->currentUser());
            }
        } catch (Throwable $exception) {
            $response = $this->serverError($exception);
        }

        return $this->secure($response);
    }

    private function dispatch(Request $request, RouteMatch $match, ?User $user): Response
    {
        $view = $this->container->get(View::class);
        $csrf = $this->container->get(Csrf::class);
        $view->share('currentUser', $user);
        $view->share('csrfToken', $csrf->token());

        $route = $match->route;

        if ($route === null) {
            if ($match->allowedMethods === []) {
                return $this->notFound();
            }

            return $this->errorPage(405, 'Method not allowed', 'This page does not accept that request method.')
                ->withHeader('Allow', implode(', ', $match->allowedMethods));
        }

        if ($route->access !== Access::Public && $user === null) {
            return Response::redirect('/login');
        }
        if ($route->access === Access::Admin && !$user->isAdmin()) {
            return $this->errorPage(403, 'Forbidden', 'You do not have permission to view this page.');
        }
        if ($request->isPost() && !$csrf->isValid($request->input('_csrf'))) {
            return $this->errorPage(403, 'Forbidden', 'Invalid or expired form token');
        }

        // POSTs normally redirect, so messages are kept for the page that follows.
        if (!$request->isPost()) {
            $view->share('flashes', $this->container->get(Session::class)->pullFlashes());
        }

        return $this->call($request, $route, $match->params);
    }

    /** @param array<string, int|string> $params */
    private function call(Request $request, Route $route, array $params): Response
    {
        $action = [$this->container->get($route->handler[0]), $route->handler[1]];
        if (!is_callable($action)) {
            throw new LogicException('Route handler is not callable: ' . $route->pattern);
        }
        try {
            $response = $action($request, ...array_values($params));
        } catch (NotFoundException) {
            return $this->notFound();
        }
        if (!$response instanceof Response) {
            throw new LogicException('Route handler must return a Response: ' . $route->pattern);
        }

        return $response;
    }

    private function notFound(): Response
    {
        return $this->errorPage(404, 'Page not found', 'The page you requested does not exist.');
    }

    private function errorPage(int $status, string $title, string $message): Response
    {
        $body = $this->container->get(View::class)->render('errors/error', [
            'title' => $title,
            'message' => $message,
        ]);

        return Response::html($body, $status);
    }

    private function serverError(Throwable $exception): Response
    {
        // Driver messages can quote row values (a duplicate-key error names the duplicated
        // email), so database errors are logged by code only.
        $isDatabaseError = $exception instanceof mysqli_sql_exception;
        $this->container->get(Logger::class)->error('Unhandled exception', [
            'class' => $exception::class,
            'message' => $isDatabaseError ? 'code ' . $exception->getCode() : $exception->getMessage(),
            'at' => $exception->getFile() . ':' . $exception->getLine(),
            'trace' => $this->compactTrace($exception),
        ]);

        try {
            return $this->errorPage(500, 'Something went wrong', 'The request could not be completed.');
        } catch (Throwable) {
            // The templates themselves may be what failed.
            return Response::html('<!DOCTYPE html><title>Error</title><p>Something went wrong.</p>', 500);
        }
    }

    /**
     * File and line only, because arguments can hold secrets or personal data.
     *
     * @return list<string>
     */
    private function compactTrace(Throwable $exception): array
    {
        $frames = [];
        foreach (array_slice($exception->getTrace(), 0, self::MAX_TRACE_FRAMES) as $frame) {
            if (isset($frame['file'], $frame['line'])) {
                $frames[] = $frame['file'] . ':' . $frame['line'];
            }
        }

        return $frames;
    }

    private function secure(Response $response): Response
    {
        foreach (self::SECURITY_HEADERS as $name => $value) {
            $response = $response->withHeader($name, $value);
        }
        // Every page can carry a CSRF token, a session cookie or account data.
        $response = $response->withHeader('Cache-Control', 'no-store');
        if ($this->container->get(Config::class)->sessionSecureCookie) {
            $response = $response->withHeader('Strict-Transport-Security', 'max-age=31536000');
        }

        return $response;
    }
}
