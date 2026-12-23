<?php

declare(strict_types=1);

namespace MiniWms\Dto;

/** Outcome of one retry of the orders on hold. "failed" are those a database error stopped. */
final readonly class RetryReport
{
    public function __construct(
        public int $reserved,
        public int $failed,
    ) {
    }
}
