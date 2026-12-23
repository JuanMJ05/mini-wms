<?php

declare(strict_types=1);

namespace MiniWms\Dto;

/** A Shopify order reduced to what is stored, not yet matched to products. */
final readonly class ShopifyOrder
{
    /**
     * @param CustomerInput $customer the buyer, or the recipient when the payload names no customer
     * @param CustomerInput $shipping recipient name and address of this order
     * @param list<OrderLineInput> $lines the product code is the SKU
     */
    public function __construct(
        public int $id,
        public ?int $customerId,
        public CustomerInput $customer,
        public CustomerInput $shipping,
        public array $lines,
        public string $note,
    ) {
    }
}
