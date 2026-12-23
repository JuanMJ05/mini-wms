<?php

declare(strict_types=1);

namespace MiniWms\Dto;

use DateTimeImmutable;

final readonly class Customer
{
    public function __construct(
        public int $id,
        public string $name,
        public ?string $email,
        public ?string $phone,
        public Address $address,
        public ?int $shopifyCustomerId,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
    ) {
    }
}
