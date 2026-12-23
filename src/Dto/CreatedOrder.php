<?php

declare(strict_types=1);

namespace MiniWms\Dto;

final readonly class CreatedOrder
{
    public function __construct(
        public int $id,
        public ReservationResult $reservation,
    ) {
    }
}
