<?php

declare(strict_types=1);

namespace MiniWms\Core;

use MiniWms\Enum\Access;

final readonly class Route
{
    /** @param array{class-string, string} $handler */
    public function __construct(
        public string $method,
        public string $pattern,
        public array $handler,
        public Access $access,
    ) {
    }
}
