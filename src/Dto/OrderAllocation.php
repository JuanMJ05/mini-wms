<?php

declare(strict_types=1);

namespace MiniWms\Dto;

final readonly class OrderAllocation
{
    public function __construct(
        public int $orderLineId,
        public int $productId,
        public int $locationId,
        public string $locationCode,
        public int $quantity,
    ) {
    }
}
