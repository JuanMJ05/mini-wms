<?php

declare(strict_types=1);

namespace MiniWms\Dto;

final readonly class Shortage
{
    public function __construct(
        public int $productId,
        public string $sku,
        public string $name,
        public int $missing,
    ) {
    }
}
