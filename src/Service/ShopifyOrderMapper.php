<?php

declare(strict_types=1);

namespace MiniWms\Service;

use MiniWms\Dto\CustomerInput;
use MiniWms\Dto\OrderLineInput;
use MiniWms\Dto\ShopifyOrder;
use MiniWms\Exception\ValidationException;

/**
 * Reads the parts of an "orders/create" payload that are stored. Text from outside is cut to the
 * column sizes instead of being refused: the order matters more than a long address line. A SKU
 * identifies a product, so it is never cut.
 */
final class ShopifyOrderMapper
{
    private const UNNAMED = 'Shopify customer';

    /** @param array<array-key, mixed> $payload */
    public function map(array $payload): ShopifyOrder
    {
        $orderId = $payload['id'] ?? null;
        if (!is_int($orderId) || $orderId <= 0) {
            throw new ValidationException(['order' => 'The order has no valid id.']);
        }

        $items = $payload['line_items'] ?? null;
        if (!is_array($items) || $items === []) {
            throw new ValidationException(['lines' => 'The order has no line items.']);
        }
        $lines = [];
        foreach ($items as $item) {
            $item = is_array($item) ? $item : [];
            // Read whole: a SKU cut to the column size could name another product.
            $sku = $this->text($item, 'sku', PHP_INT_MAX);
            if ($sku === '') {
                throw new ValidationException(['lines' => 'A line item has no SKU.']);
            }
            if (mb_strlen($sku) > 64) {
                throw new ValidationException(['lines' => 'A line item has a SKU longer than 64 characters.']);
            }
            $quantity = $item['quantity'] ?? null;
            $price = $this->text($item, 'price', 32);
            // An empty price would mean "use the product price", which is not what was charged.
            if ($price === '') {
                throw new ValidationException(['lines' => 'A line item has no price (SKU ' . $sku . ').']);
            }
            $lines[] = new OrderLineInput($sku, is_int($quantity) ? (string) $quantity : '', $price);
        }

        $customer = is_array($payload['customer'] ?? null) ? $payload['customer'] : [];
        $address = is_array($payload['shipping_address'] ?? null) ? $payload['shipping_address'] : [];
        $customerId = $customer['id'] ?? null;

        $recipient = $this->text($address, 'name', 190) ?: $this->fullName($address);
        $buyer = $this->fullName($customer) ?: $recipient ?: self::UNNAMED;
        $email = $this->text($customer, 'email', 190) ?: $this->text($payload, 'email', 190);
        if (filter_var($email, FILTER_VALIDATE_EMAIL, FILTER_FLAG_EMAIL_UNICODE) === false) {
            $email = '';
        }
        $phone = $this->text($customer, 'phone', 40) ?: $this->text($address, 'phone', 40);

        return new ShopifyOrder(
            $orderId,
            is_int($customerId) && $customerId > 0 ? $customerId : null,
            $this->contact($buyer, $email, $phone, $address),
            $this->contact($recipient ?: $buyer, $email, $phone, $address),
            $lines,
            $this->text($payload, 'note', 500),
        );
    }

    /** @param array<array-key, mixed> $address */
    private function contact(string $name, string $email, string $phone, array $address): CustomerInput
    {
        // One character more than a code has, so a longer value is dropped and not cut to two.
        $country = $this->text($address, 'country_code', 3);

        return new CustomerInput(
            $name,
            $email,
            $phone,
            $this->text($address, 'address1', 190),
            $this->text($address, 'address2', 190),
            $this->text($address, 'city', 100),
            $this->text($address, 'province', 100),
            $this->text($address, 'zip', 20),
            preg_match('/^[A-Za-z]{2}$/D', $country) === 1 ? strtoupper($country) : '',
        );
    }

    /** @param array<array-key, mixed> $data */
    private function fullName(array $data): string
    {
        $name = trim($this->text($data, 'first_name', 190) . ' ' . $this->text($data, 'last_name', 190));

        return mb_substr($name, 0, 190);
    }

    /** @param array<array-key, mixed> $data */
    private function text(array $data, string $key, int $max): string
    {
        $value = $data[$key] ?? null;

        return is_string($value) ? trim(mb_substr(trim(mb_scrub($value)), 0, $max)) : '';
    }
}
