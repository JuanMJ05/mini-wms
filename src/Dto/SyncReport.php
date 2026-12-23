<?php

declare(strict_types=1);

namespace MiniWms\Dto;

/** Counts of one run over the due shipments. "synced" includes those that turned out delivered. */
final readonly class SyncReport
{
    public function __construct(
        public int $synced,
        public int $delivered,
        public int $failed,
    ) {
    }
}
