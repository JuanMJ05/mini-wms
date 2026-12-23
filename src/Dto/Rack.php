<?php

declare(strict_types=1);

namespace MiniWms\Dto;

final readonly class Rack
{
    /** @param list<?Bin> $slots one per level of the aisle, highest first, null where there is no bin */
    public function __construct(
        public string $name,
        public array $slots,
    ) {
    }
}
