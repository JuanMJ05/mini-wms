<?php

declare(strict_types=1);

namespace MiniWms\Dto;

final readonly class OrderDetails
{
    /** @param list<OrderLine> $lines */
    public function __construct(
        public Order $order,
        public Customer $customer,
        public array $lines,
    ) {
    }
}
