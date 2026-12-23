<?php

declare(strict_types=1);

namespace MiniWms\Dto;

/** Trimmed form values, not yet validated. An empty unit price means the price of the product. */
final readonly class OrderLineInput
{
    public function __construct(
        public string $productCode,
        public string $quantity,
        public string $unitPrice = '',
    ) {
    }
}
