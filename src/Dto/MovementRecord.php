<?php

declare(strict_types=1);

namespace MiniWms\Dto;

use DateTimeImmutable;
use MiniWms\Enum\MovementType;

final readonly class MovementRecord
{
    public function __construct(
        public int $id,
        public MovementType $type,
        public int $productId,
        public string $sku,
        public string $productName,
        public int $locationId,
        public string $locationCode,
        public ?string $counterLocationCode,
        public int $onHandDelta,
        public int $reservedDelta,
        public ?int $orderId,
        public ?string $reason,
        public ?string $userName,
        public DateTimeImmutable $createdAt,
    ) {
    }
}
