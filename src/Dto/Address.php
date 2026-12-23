<?php

declare(strict_types=1);

namespace MiniWms\Dto;

final readonly class Address
{
    public function __construct(
        public ?string $line1,
        public ?string $line2,
        public ?string $city,
        public ?string $region,
        public ?string $postalCode,
        public ?string $countryCode,
    ) {
    }
}
