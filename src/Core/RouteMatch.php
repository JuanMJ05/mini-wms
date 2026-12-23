<?php

declare(strict_types=1);

namespace MiniWms\Core;

/** Found: route is set. Method not allowed: allowedMethods is not empty. Otherwise: not found. */
final readonly class RouteMatch
{
    /**
     * @param array<string, int|string> $params
     * @param list<string> $allowedMethods
     */
    private function __construct(
        public ?Route $route,
        public array $params = [],
        public array $allowedMethods = [],
    ) {
    }

    /** @param array<string, int|string> $params */
    public static function found(Route $route, array $params): self
    {
        return new self($route, $params);
    }

    public static function notFound(): self
    {
        return new self(null);
    }

    /** @param list<string> $allowedMethods */
    public static function methodNotAllowed(array $allowedMethods): self
    {
        return new self(null, [], $allowedMethods);
    }
}
