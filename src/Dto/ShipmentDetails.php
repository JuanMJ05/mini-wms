<?php

declare(strict_types=1);

namespace MiniWms\Dto;

final readonly class ShipmentDetails
{
    /** @param list<TrackingEvent> $events oldest first */
    public function __construct(
        public Shipment $shipment,
        public array $events,
    ) {
    }
}
