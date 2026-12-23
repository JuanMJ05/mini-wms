<?php

declare(strict_types=1);

namespace MiniWms\Controller;

use MiniWms\Core\Request;
use MiniWms\Core\Response;
use MiniWms\Core\View;
use MiniWms\Enum\LoginResult;
use MiniWms\Service\AuthService;

final class AuthController
{
    public function __construct(
        private readonly AuthService $auth,
        private readonly View $view,
    ) {
    }

    public function showLogin(): Response
    {
        return $this->auth->currentUser() === null ? $this->loginForm() : Response::redirect('/');
    }

    public function login(Request $request): Response
    {
        $email = $request->input('email');
        // Read raw: spaces are a legitimate part of a password.
        $password = $request->post['password'] ?? null;

        $result = $this->auth->attempt($email, is_string($password) ? $password : '', $request->ip());

        return match ($result) {
            LoginResult::Success => Response::redirect('/'),
            LoginResult::InvalidCredentials => $this->loginForm($email, 'Invalid email or password.'),
            LoginResult::Throttled => $this->loginForm(
                $email,
                'Too many attempts. Try again in a few minutes.',
                429,
            ),
        };
    }

    public function logout(): Response
    {
        $this->auth->logout();

        return Response::redirect('/login');
    }

    private function loginForm(string $email = '', ?string $error = null, int $status = 200): Response
    {
        $body = $this->view->render('auth/login', [
            'title' => 'Sign in',
            'email' => $email,
            'error' => $error,
        ]);

        return Response::html($body, $status);
    }
}
