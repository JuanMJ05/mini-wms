<?php

declare(strict_types=1);

namespace MiniWms\Dto;

use DateTimeImmutable;
use MiniWms\Enum\ShipmentStatus;

/** A shipment with the number and recipient of its order. */
final readonly class Shipment
{
    public function __construct(
        public int $id,
        public int $orderId,
        public string $orderNumber,
        public int $customerId,
        public string $customerName,
        public string $carrier,
        public string $trackingNumber,
        public ShipmentStatus $status,
        public DateTimeImmutable $createdAt,
        public ?DateTimeImmutable $deliveredAt,
        public ?DateTimeImmutable $lastSyncedAt,
        public int $syncAttempts,
        public ?DateTimeImmutable $nextSyncAt,
        public ?string $lastError,
    ) {
    }

    /** Not delivered and no longer synced automatically. */
    public function needsAttention(): bool
    {
        return $this->deliveredAt === null && $this->nextSyncAt === null;
    }
}
