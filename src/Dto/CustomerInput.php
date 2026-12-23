<?php

declare(strict_types=1);

namespace MiniWms\Dto;

/** Trimmed form values, not yet validated. */
final readonly class CustomerInput
{
    public function __construct(
        public string $name,
        public string $email = '',
        public string $phone = '',
        public string $addressLine1 = '',
        public string $addressLine2 = '',
        public string $city = '',
        public string $region = '',
        public string $postalCode = '',
        public string $countryCode = '',
    ) {
    }
}
