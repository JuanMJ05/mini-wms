<?php

declare(strict_types=1);

namespace MiniWms\Dto;

final readonly class LocationStock
{
    public function __construct(
        public Location $location,
        public int $onHand,
        public int $reserved,
    ) {
    }

    public function available(): int
    {
        return $this->onHand - $this->reserved;
    }
}
