<?php

declare(strict_types=1);

namespace MiniWms\Dto;

use DateTimeImmutable;

final readonly class DailyActivity
{
    public function __construct(
        public DateTimeImmutable $day,
        public int $unitsIn,
        public int $unitsOut,
    ) {
    }
}
