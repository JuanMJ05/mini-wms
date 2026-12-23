<?php

declare(strict_types=1);

namespace MiniWms\Dto;

final readonly class ProductStock
{
    public function __construct(
        public Product $product,
        public int $onHand,
        public int $reserved,
    ) {
    }

    public function available(): int
    {
        return $this->onHand - $this->reserved;
    }

    public function isLow(): bool
    {
        return $this->product->isActive
            && $this->product->lowStockThreshold > 0
            && $this->available() <= $this->product->lowStockThreshold;
    }
}
