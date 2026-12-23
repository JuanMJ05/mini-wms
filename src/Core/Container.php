<?php

declare(strict_types=1);

namespace MiniWms\Core;

use Closure;
use RuntimeException;

/** Services are registered by class name and built once, on first use. */
final class Container
{
    /** @var array<string, Closure(Container): object> */
    private array $factories = [];

    /** @var array<string, object> */
    private array $instances = [];

    /** @param callable(Container): object $factory */
    public function set(string $id, callable $factory): void
    {
        $this->factories[$id] = $factory(...);
        unset($this->instances[$id]);
    }

    /**
     * @template T of object
     * @param class-string<T> $id
     * @return T
     */
    public function get(string $id): object
    {
        if (!isset($this->instances[$id])) {
            $factory = $this->factories[$id]
                ?? throw new RuntimeException(sprintf('No service registered for "%s".', $id));
            $this->instances[$id] = $factory($this);
        }

        $instance = $this->instances[$id];
        if (!$instance instanceof $id) {
            throw new RuntimeException(sprintf('Service "%s" has an unexpected type.', $id));
        }

        return $instance;
    }
}
