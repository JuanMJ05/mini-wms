<?php

declare(strict_types=1);

namespace MiniWms\Core;

use MiniWms\Enum\Access;

final class Router
{
    /** @var list<array{regex: string, route: Route}> */
    private array $routes = [];

    /** @param array{class-string, string} $handler */
    public function get(string $pattern, array $handler, Access $access = Access::Authenticated): void
    {
        $this->add(new Route('GET', $pattern, $handler, $access));
    }

    /** @param array{class-string, string} $handler */
    public function post(string $pattern, array $handler, Access $access = Access::Authenticated): void
    {
        $this->add(new Route('POST', $pattern, $handler, $access));
    }

    public function match(string $method, string $path): RouteMatch
    {
        // HEAD is answered by the GET route; Apache drops the body.
        if ($method === 'HEAD') {
            $method = 'GET';
        }
        $allowed = [];

        foreach ($this->routes as ['regex' => $regex, 'route' => $route]) {
            if (preg_match($regex, $path, $matches) !== 1) {
                continue;
            }
            if ($route->method === $method) {
                return RouteMatch::found($route, $this->namedGroups($matches));
            }
            $allowed[] = $route->method;
        }

        return $allowed === []
            ? RouteMatch::notFound()
            : RouteMatch::methodNotAllowed(array_values(array_unique($allowed)));
    }

    private function add(Route $route): void
    {
        // preg_quote() escapes the braces, so placeholders are replaced in their escaped form.
        $regex = (string) preg_replace(
            '/\\\\\{([a-zA-Z_]\w*)\\\\\}/',
            '(?<$1>[^/]+)',
            preg_quote($route->pattern, '#'),
        );

        $this->routes[] = ['regex' => '#^' . $regex . '$#D', 'route' => $route];
    }

    /**
     * @param array<array-key, string> $matches
     * @return array<string, string>
     */
    private function namedGroups(array $matches): array
    {
        $params = [];
        foreach ($matches as $name => $value) {
            if (is_string($name)) {
                $params[$name] = $value;
            }
        }

        return $params;
    }
}
