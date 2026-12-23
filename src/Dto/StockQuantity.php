<?php

declare(strict_types=1);

namespace MiniWms\Dto;

/** Units of one product in one location. */
final readonly class StockQuantity
{
    public function __construct(
        public int $productId,
        public int $locationId,
        public int $quantity,
    ) {
    }
}
