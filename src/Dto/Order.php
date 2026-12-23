<?php

declare(strict_types=1);

namespace MiniWms\Dto;

use DateTimeImmutable;
use MiniWms\Enum\OrderSource;
use MiniWms\Enum\OrderStatus;

final readonly class Order
{
    public function __construct(
        public int $id,
        public string $number,
        public int $customerId,
        public string $customerName,
        public OrderStatus $status,
        public OrderSource $source,
        public ?int $externalId,
        public Address $shippingAddress,
        public int $totalCents,
        public ?string $note,
        public ?int $createdBy,
        public ?string $createdByName,
        public DateTimeImmutable $createdAt,
        public DateTimeImmutable $updatedAt,
        public ?DateTimeImmutable $reservedAt,
        public ?DateTimeImmutable $pickedAt,
        public ?DateTimeImmutable $shippedAt,
    ) {
    }
}
