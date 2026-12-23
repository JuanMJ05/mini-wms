<?php

declare(strict_types=1);

namespace MiniWms\Dto;

final readonly class OrderLine
{
    /** @param list<OrderAllocation> $allocations empty until the order is reserved */
    public function __construct(
        public int $id,
        public int $productId,
        public string $sku,
        public string $name,
        public int $quantity,
        public int $unitPriceCents,
        public int $lineTotalCents,
        public array $allocations,
    ) {
    }
}
