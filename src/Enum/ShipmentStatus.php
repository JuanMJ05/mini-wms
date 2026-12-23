<?php

declare(strict_types=1);

namespace MiniWms\Enum;

/** Where the carrier says the parcel is. The cases are in the order a parcel goes through them. */
enum ShipmentStatus: string
{
    case LabelCreated = 'label_created';
    case InTransit = 'in_transit';
    case OutForDelivery = 'out_for_delivery';
    case Delivered = 'delivered';

    public function isBefore(self $other): bool
    {
        return array_search($this, self::cases(), true) < array_search($other, self::cases(), true);
    }

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }
}
