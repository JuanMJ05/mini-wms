<?php

declare(strict_types=1);

namespace MiniWms\Dto;

final readonly class StockReservation
{
    /**
     * @param list<StockQuantity> $taken what was reserved, empty when anything was missing
     * @param array<int, int> $missing units that could not be covered, by product id
     */
    public function __construct(
        public array $taken,
        public array $missing,
    ) {
    }
}
