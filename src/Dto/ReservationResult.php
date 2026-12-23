<?php

declare(strict_types=1);

namespace MiniWms\Dto;

final readonly class ReservationResult
{
    /** @param list<Shortage> $shortages empty when the order was reserved */
    public function __construct(
        public bool $reserved,
        public array $shortages = [],
    ) {
    }
}
