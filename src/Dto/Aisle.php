<?php

declare(strict_types=1);

namespace MiniWms\Dto;

final readonly class Aisle
{
    /** @param list<Rack> $racks */
    public function __construct(
        public string $name,
        public array $racks,
    ) {
    }
}
