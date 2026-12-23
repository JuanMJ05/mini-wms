<?php

declare(strict_types=1);

namespace MiniWms\Tests\Unit\Service;

use MiniWms\Exception\ValidationException;
use MiniWms\Service\ShopifyOrderMapper;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ShopifyOrderMapperTest extends TestCase
{
    #[Test]
    public function readsAnOrder(): void
    {
        $order = (new ShopifyOrderMapper())->map($this->fixture('shopify_order_create'));

        self::assertSame(820982911946154500, $order->id);
        self::assertSame(115310627314723950, $order->customerId);
        self::assertSame('Sample Buyer', $order->customer->name);
        self::assertSame('buyer@example.com', $order->customer->email);
        self::assertSame('Sample Recipient', $order->shipping->name);
        self::assertSame('1 Example Street', $order->shipping->addressLine1);
        self::assertSame('Illinois', $order->shipping->region);
        self::assertSame('62701', $order->shipping->postalCode);
        self::assertSame('US', $order->shipping->countryCode);
        self::assertSame('Leave at the front desk', $order->note);
        self::assertCount(2, $order->lines);
        self::assertSame(['PEN-1', '5', '1.7'], [
            $order->lines[1]->productCode,
            $order->lines[1]->quantity,
            $order->lines[1]->unitPrice,
        ]);
    }

    #[Test]
    public function buildsTheCustomerFromTheAddressWhenThereIsNone(): void
    {
        $order = (new ShopifyOrderMapper())->map($this->fixture('shopify_order_without_customer'));

        self::assertNull($order->customerId);
        self::assertSame('Walk In', $order->customer->name);
        self::assertSame('2 Example Avenue', $order->customer->addressLine1);
        self::assertSame('', $order->customer->email);
        self::assertSame('', $order->note);
    }

    #[Test]
    public function cutsLongTextAndDropsWhatIsNotValid(): void
    {
        $payload = $this->fixture('shopify_order_create');
        $payload['customer'] = ['id' => 'abc', 'first_name' => str_repeat('n', 300), 'email' => 'not-an-email'];
        $payload['email'] = null;
        $payload['shipping_address'] = ['country_code' => 'USA'];

        $order = (new ShopifyOrderMapper())->map($payload);

        self::assertNull($order->customerId);
        self::assertSame(190, mb_strlen($order->customer->name));
        self::assertSame('', $order->customer->email);
        self::assertSame('', $order->shipping->countryCode);
    }

    /** @return array<string, array{array<string, mixed>, string}> */
    public static function unusable(): array
    {
        $line = ['sku' => 'A', 'quantity' => 1, 'price' => '1.00'];

        return [
            'no id' => [['line_items' => [$line]], 'order'],
            'no lines' => [['id' => 1, 'line_items' => []], 'lines'],
            'no sku' => [['id' => 1, 'line_items' => [['sku' => null] + $line]], 'lines'],
            'sku too long' => [['id' => 1, 'line_items' => [['sku' => str_repeat('A', 65)] + $line]], 'lines'],
            'sku too long after a space' => [
                ['id' => 1, 'line_items' => [['sku' => str_repeat('A', 64) . ' B'] + $line]],
                'lines',
            ],
            'no price' => [['id' => 1, 'line_items' => [['price' => null] + $line]], 'lines'],
        ];
    }

    /** @param array<string, mixed> $payload */
    #[Test]
    #[DataProvider('unusable')]
    public function refusesAPayloadItCannotUse(array $payload, string $field): void
    {
        try {
            (new ShopifyOrderMapper())->map($payload);
            self::fail('Expected a validation error.');
        } catch (ValidationException $e) {
            self::assertSame([$field], array_keys($e->errors()));
        }
    }

    /** @return array<array-key, mixed> */
    private function fixture(string $name): array
    {
        $data = json_decode((string) file_get_contents(dirname(__DIR__, 2) . "/Fixtures/$name.json"), true);
        self::assertIsArray($data);

        return $data;
    }
}
