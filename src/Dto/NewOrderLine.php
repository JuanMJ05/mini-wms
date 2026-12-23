<?php

declare(strict_types=1);

namespace MiniWms\Dto;

/** A validated order line, ready to be stored. */
final readonly class NewOrderLine
{
    public function __construct(
        public int $productId,
        public string $sku,
        public string $name,
        public int $quantity,
        public int $unitPriceCents,
        public int $lineTotalCents,
    ) {
    }
}
