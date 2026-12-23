<?php

declare(strict_types=1);

namespace MiniWms\Dto;

/**
 * Counts of one run over the due shipments. "synced" includes those that turned out delivered.
 * "failed" are the carrier failures, which are expected now and then; "errors" are everything else.
 */
final readonly class SyncReport
{
    public function __construct(
        public int $synced,
        public int $delivered,
        public int $failed,
        public int $errors,
    ) {
    }
}
