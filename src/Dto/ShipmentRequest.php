<?php

declare(strict_types=1);

namespace MiniWms\Dto;

/** What a carrier needs to know to create a shipment. */
final readonly class ShipmentRequest
{
    /** @param string $reference the order number; the same reference always gives the same shipment */
    public function __construct(
        public string $reference,
        public string $recipientName,
        public Address $address,
        public int $units,
    ) {
    }
}
