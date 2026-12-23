<?php

declare(strict_types=1);

namespace MiniWms\Dto;

final readonly class Location
{
    public function __construct(
        public int $id,
        public string $code,
        public ?string $description,
        public bool $isActive,
    ) {
    }
}
