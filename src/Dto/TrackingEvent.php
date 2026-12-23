<?php

declare(strict_types=1);

namespace MiniWms\Dto;

use DateTimeImmutable;
use MiniWms\Enum\ShipmentStatus;

final readonly class TrackingEvent
{
    public function __construct(
        public ShipmentStatus $status,
        public string $description,
        public DateTimeImmutable $occurredAt,
    ) {
    }
}
