<?php

declare(strict_types=1);

namespace MiniWms\Dto;

final readonly class Product
{
    public function __construct(
        public int $id,
        public string $sku,
        public ?string $barcode,
        public string $name,
        public int $unitPriceCents,
        public int $lowStockThreshold,
        public bool $isActive,
    ) {
    }
}
