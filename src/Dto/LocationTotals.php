<?php

declare(strict_types=1);

namespace MiniWms\Dto;

final readonly class LocationTotals
{
    public function __construct(
        public Location $location,
        public int $units,
        public int $products,
    ) {
    }
}
