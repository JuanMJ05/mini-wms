<?php

declare(strict_types=1);

namespace MiniWms\Dto;

use DateTimeImmutable;

/** Units on hand at the end of a day. */
final readonly class DailyStock
{
    public function __construct(
        public DateTimeImmutable $day,
        public int $onHand,
    ) {
    }
}
