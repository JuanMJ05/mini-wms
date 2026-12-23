<?php

declare(strict_types=1);

namespace MiniWms\Dto;

final readonly class CreatedOrder
{
    /** @param ReservationResult|null $reservation null when the order was saved but not reserved yet */
    public function __construct(
        public int $id,
        public ?ReservationResult $reservation,
    ) {
    }
}
