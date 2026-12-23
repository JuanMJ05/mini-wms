<?php

declare(strict_types=1);

namespace MiniWms\Dto;

/** Trimmed form values, not yet validated. */
final readonly class ProductInput
{
    public function __construct(
        public string $sku,
        public string $barcode,
        public string $name,
        public string $unitPrice,
        public string $lowStockThreshold,
    ) {
    }
}
