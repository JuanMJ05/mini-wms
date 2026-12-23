<?php

declare(strict_types=1);

namespace MiniWms\Core;

use MiniWms\Enum\Access;

/** Placeholders: "{name}" matches one path segment, "{name:int}" matches digits only. */
final class Router
{
    /** @var list<array{regex: string, integers: list<string>, route: Route}> */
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

        foreach ($this->routes as ['regex' => $regex, 'integers' => $integers, 'route' => $route]) {
            if (preg_match($regex, $path, $matches) !== 1) {
                continue;
            }
            if ($route->method === $method) {
                return RouteMatch::found($route, $this->params($matches, $integers));
            }
            $allowed[] = $route->method;
        }

        return $allowed === []
            ? RouteMatch::notFound()
            : RouteMatch::methodNotAllowed(array_values(array_unique($allowed)));
    }

    private function add(Route $route): void
    {
        $integers = [];
        // preg_quote() escapes the braces and the colon, so placeholders are matched in escaped form.
        $regex = (string) preg_replace_callback(
            '/\\\\\{([a-zA-Z_]\w*)(\\\\:int)?\\\\\}/',
            static function (array $placeholder) use (&$integers): string {
                if (!isset($placeholder[2])) {
                    return '(?<' . $placeholder[1] . '>[^/]+)';
                }
                $integers[] = $placeholder[1];

                // At most 18 digits, so the value always fits in an int.
                return '(?<' . $placeholder[1] . '>\d{1,18})';
            },
            preg_quote($route->pattern, '#'),
        );

        $this->routes[] = ['regex' => '#^' . $regex . '$#D', 'integers' => $integers, 'route' => $route];
    }

    /**
     * @param array<array-key, string> $matches
     * @param list<string> $integers names of the int placeholders
     * @return array<string, int|string>
     */
    private function params(array $matches, array $integers): array
    {
        $params = [];
        foreach ($matches as $name => $value) {
            if (is_string($name)) {
                $params[$name] = in_array($name, $integers, true) ? (int) $value : rawurldecode($value);
            }
        }

        return $params;
    }
}
