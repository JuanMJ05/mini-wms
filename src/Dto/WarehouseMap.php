<?php

declare(strict_types=1);

namespace MiniWms\Dto;

final readonly class WarehouseMap
{
    /**
     * @param list<Aisle> $aisles
     * @param list<Bin> $others locations whose code is not AISLE-RACK-LEVEL
     * @param int $fullest units on hand in the fullest location
     */
    public function __construct(
        public array $aisles,
        public array $others,
        public int $fullest,
    ) {
    }
}
