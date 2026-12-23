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

    public function label(): string
    {
        return ucfirst(str_replace('_', ' ', $this->value));
    }
}
