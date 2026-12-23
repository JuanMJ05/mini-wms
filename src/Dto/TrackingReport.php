<?php

declare(strict_types=1);

namespace MiniWms\Dto;

use MiniWms\Enum\ShipmentStatus;

final readonly class TrackingReport
{
    /** @param list<TrackingEvent> $events oldest first */
    public function __construct(
        public ShipmentStatus $status,
        public array $events,
    ) {
    }
}
