<?php

declare(strict_types=1);

namespace MiniWms\Dto;

final readonly class StockLevel
{
    public function __construct(
        public int $productId,
        public int $locationId,
        public int $onHand,
        public int $reserved,
    ) {
    }

    public function available(): int
    {
        return $this->onHand - $this->reserved;
    }
}
