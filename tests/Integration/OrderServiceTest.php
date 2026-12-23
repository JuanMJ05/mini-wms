<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use MiniWms\Dto\CustomerInput;
use MiniWms\Dto\Order;
use MiniWms\Dto\OrderInput;
use MiniWms\Dto\OrderLineInput;
use MiniWms\Dto\ProductInput;
use MiniWms\Enum\OrderSource;
use MiniWms\Enum\OrderStatus;
use MiniWms\Exception\NotFoundException;
use MiniWms\Exception\ValidationException;
use MiniWms\Service\OrderService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

final class OrderServiceTest extends OrderTestCase
{
    #[Test]
    public function savesTheOrderWithItsNumberCopiesAndTotals(): void
    {
        $this->products->create(new ProductInput('MUG-1', '4006381333931', 'Mug', '12.50', '0'));
        $this->products->create(new ProductInput('PEN-1', '', 'Pen', '0.99', '0'));
        $customer = $this->customers->create(new CustomerInput('Ana', addressLine1: '1 Example St', countryCode: 'us'));

        $created = $this->orders->create(new OrderInput((string) $customer, [
            new OrderLineInput('4006381333931', '3'),
            new OrderLineInput('', ''),
            new OrderLineInput('pen-1', '7', '1.01'),
        ], 'Gift'), null);
        $this->customers->update($customer, new CustomerInput('Renamed'));

        $details = $this->orders->get($created->id);
        self::assertFalse($created->reservation?->reserved);
        self::assertSame(sprintf('SO-%06d', $created->id), $details->order->number);
        self::assertSame(OrderSource::Manual, $details->order->source);
        self::assertNull($details->order->externalId);
        self::assertSame('Ana', $details->order->customerName);
        self::assertSame('Renamed', $details->customer->name);
        self::assertSame('1 Example St', $details->order->shippingAddress->line1);
        self::assertSame('US', $details->order->shippingAddress->countryCode);
        self::assertSame('Gift', $details->order->note);
        self::assertSame(3 * 1250 + 7 * 101, $details->order->totalCents);
        self::assertSame(['MUG-1', 1250, 3750], [
            $details->lines[0]->sku,
            $details->lines[0]->unitPriceCents,
            $details->lines[0]->lineTotalCents,
        ]);
        self::assertSame(707, $details->lines[1]->lineTotalCents);
    }

    #[Test]
    public function mergesAProductListedTwiceAtTheSamePrice(): void
    {
        $this->product('MUG-1');
        $customer = (string) $this->customer();

        $id = $this->orders->create(new OrderInput($customer, [
            new OrderLineInput('MUG-1', '2'),
            new OrderLineInput('MUG-1', '3', '1.00'),
        ]), null)->id;

        $lines = $this->orders->get($id)->lines;
        self::assertCount(1, $lines);
        self::assertSame([5, 500], [$lines[0]->quantity, $lines[0]->lineTotalCents]);

        $this->assertInvalid(fn () => $this->orders->create(new OrderInput($customer, [
            new OrderLineInput('MUG-1', '2'),
            new OrderLineInput('MUG-1', '3', '2.00'),
        ]), null), 'lines.1.unit_price');
    }

    /** @return array<string, array{string, string, string}> quantity, unit price, field in error */
    public static function badNumbers(): array
    {
        return [
            'zero quantity' => ['0', '1.00', 'quantity'],
            'negative quantity' => ['-1', '1.00', 'quantity'],
            'fractional quantity' => ['1.5', '1.00', 'quantity'],
            'empty quantity' => ['', '1.00', 'quantity'],
            'quantity over the column' => ['2147483648', '1.00', 'quantity'],
            'zero price' => ['1', '0.00', 'unit_price'],
            'negative price' => ['1', '-1.00', 'unit_price'],
            'three decimals' => ['1', '1.005', 'unit_price'],
            'price over the column' => ['1', '42949672.96', 'unit_price'],
            'total too large' => ['2147483647', '42949672.95', 'quantity'],
        ];
    }

    #[Test]
    #[DataProvider('badNumbers')]
    public function refusesBadQuantitiesAndPrices(string $quantity, string $price, string $field): void
    {
        $this->product('MUG-1');
        $input = new OrderInput((string) $this->customer(), [new OrderLineInput('MUG-1', $quantity, $price)]);

        $this->assertInvalid(fn () => $this->orders->create($input, null), 'lines.0.' . $field);
        self::assertSame(0, array_sum($this->orders->countByStatus()));
    }

    #[Test]
    public function refusesATotalThatGrowsTooLargeAcrossLines(): void
    {
        $this->product('A');
        $this->product('B');
        $input = new OrderInput((string) $this->customer(), [
            new OrderLineInput('A', '200', '40000000.00'),
            new OrderLineInput('B', '100', '40000000.00'),
        ]);

        $this->assertInvalid(fn () => $this->orders->create($input, null), 'lines.1.quantity');
    }

    #[Test]
    public function reportsEveryFieldInError(): void
    {
        $archived = $this->product('OLD-1');
        $this->products->archive($archived);

        $this->assertInvalid(
            fn () => $this->orders->create(new OrderInput('999', [
                new OrderLineInput('NOPE', '1'),
                new OrderLineInput('OLD-1', '1'),
            ], str_repeat('x', 501)), null),
            'customer_id',
            'lines.0.product_code',
            'lines.1.product_code',
            'note',
        );
        $this->assertInvalid(
            fn () => $this->orders->create(new OrderInput((string) $this->customer(), []), null),
            'lines',
        );
    }

    #[Test]
    public function refusesMoreLinesThanAnOrderCanHave(): void
    {
        $this->product('MUG-1');
        $customer = (string) $this->customer();
        $lines = array_fill(0, OrderService::MAX_LINES, new OrderLineInput('MUG-1', '1'));

        $this->assertInvalid(fn () => $this->orders->create(
            new OrderInput($customer, [...$lines, new OrderLineInput('MUG-1', '1')]),
            null,
        ), 'lines');
        $id = $this->orders->create(new OrderInput($customer, [...$lines, new OrderLineInput('', '')]), null)->id;
        self::assertSame(OrderService::MAX_LINES, $this->orders->get($id)->lines[0]->quantity);
    }

    #[Test]
    public function reportsACustomerDeletedWhileTheOrderIsBeingCreated(): void
    {
        $this->product('MUG-1');
        $customer = $this->customer();
        $holder = $this->holding('DELETE FROM customers WHERE id = ' . $customer);
        $this->commitLater($holder);

        $this->assertInvalid(
            fn () => $this->orders->create(new OrderInput((string) $customer, [
                new OrderLineInput('MUG-1', '1'),
            ]), null),
            'customer_id',
        );
        $holder->connection()->reap_async_query();
    }

    #[Test]
    public function matchesProductCodesAsTheReceiveFormDoes(): void
    {
        $cafe = $this->product('CAFE-1', barcode: 'ABC-9');
        $customer = (string) $this->customer();

        foreach (["caf\u{e9}-1", 'cafe-1', 'abc-9'] as $code) {
            self::assertSame($cafe, $this->products->findByCode($code)?->id, $code);
            $id = $this->orders->create(new OrderInput($customer, [new OrderLineInput($code, '1')]), null)->id;
            self::assertSame($cafe, $this->orders->get($id)->lines[0]->productId, $code);
        }
    }

    /** @return iterable<string, array{OrderStatus, string, ?OrderStatus}> from, action, result or null */
    public static function transitions(): iterable
    {
        $allowed = [
            'new reserve' => OrderStatus::Reserved,
            'on_hold reserve' => OrderStatus::Reserved,
            'reserved pick' => OrderStatus::Picked,
            'picked markShipped' => OrderStatus::Shipped,
        ];
        foreach (OrderStatus::cases() as $from) {
            foreach (['reserve', 'pick', 'markShipped'] as $action) {
                $name = $from->value . ' ' . $action;
                yield $name => [$from, $action, $allowed[$name] ?? null];
            }
        }
    }

    #[Test]
    #[DataProvider('transitions')]
    public function allowsOnlyTheArrowsOfTheStateMachine(OrderStatus $from, string $action, ?OrderStatus $to): void
    {
        $product = $this->product('MUG-1');
        $location = $this->location('A');
        // Without stock at creation the order is not reserved, so it can stand for "new" or "on hold".
        $late = $from === OrderStatus::New || $from === OrderStatus::OnHold;
        if (!$late) {
            $this->stock->receive($product, $location, 5, null);
        }
        $id = $this->order(['MUG-1' => 2]);
        if ($late) {
            $this->stock->receive($product, $location, 5, null);
        }
        if ($from === OrderStatus::Picked || $from === OrderStatus::Shipped) {
            $this->orders->pick($id, null);
        }
        // What ShipmentService does when it saves a shipment.
        $ship = fn () => $this->db->transaction(fn () => $this->orders->markShipped($id, $this->clock->now()));
        if ($from === OrderStatus::Shipped) {
            $ship();
        }
        if ($from === OrderStatus::New) {
            // Creation reserves at once, so an order stays "new" only if that step never ran.
            $this->db->execute("UPDATE orders SET status = 'new' WHERE id = ?", [$id]);
        }
        $run = fn () => match ($action) {
            'reserve' => $this->orders->reserve($id),
            'pick' => $this->orders->pick($id, null),
            default => $ship(),
        };

        if ($to !== null) {
            $run();
            self::assertSame($to, $this->orderStatus($id));

            return;
        }
        $before = [$this->snapshot(), $this->orders->get($id)->order];
        $this->assertInvalid($run, 'status');
        self::assertEquals($before, [$this->snapshot(), $this->orders->get($id)->order]);
    }

    #[Test]
    public function statusEnumMatchesTheDocumentedArrows(): void
    {
        $arrows = [];
        foreach (OrderStatus::cases() as $from) {
            foreach (OrderStatus::cases() as $to) {
                if ($from->canTransitionTo($to)) {
                    $arrows[] = $from->value . '>' . $to->value;
                }
            }
        }

        self::assertSame(
            ['new>on_hold', 'new>reserved', 'on_hold>reserved', 'reserved>picked', 'picked>shipped'],
            $arrows,
        );
    }

    #[Test]
    public function answersAnUnknownOrderWithNotFound(): void
    {
        $this->expectException(NotFoundException::class);

        $this->orders->reserve(999);
    }

    #[Test]
    public function listsFiltersAndCountsOrders(): void
    {
        $this->product('MUG-1');
        $ana = $this->customer('Ana Sample');
        $bo = $this->customer('Bo Sample');
        $ids = [];
        for ($i = 0; $i < 60; $i++) {
            $ids[] = $this->order(['MUG-1' => 1], $i < 55 ? $ana : $bo);
        }
        $newestFirst = array_reverse(array_map('strval', $ids));
        $key = static fn (Order $order): string => (string) $order->id;

        $this->assertPaging(fn (?string $a, ?string $b) => $this->orders->list(null, '', $a, $b), $key, $newestFirst);
        $this->assertPaging(
            fn (?string $a, ?string $b) => $this->customers->ordersOf($ana, $a, $b),
            $key,
            array_slice($newestFirst, 5),
        );
        self::assertCount(5, $this->orders->list(null, 'Bo', null, null)->items);
        $number = sprintf('SO-%06d', $ids[0]);
        self::assertSame($ids[0], $this->orders->list(null, $number, null, null)->items[0]->id);
        self::assertSame([], $this->orders->list(null, '%', null, null)->items);
        self::assertSame([], $this->orders->list(OrderStatus::Reserved, '', null, null)->items);
        self::assertCount(5, $this->orders->list(OrderStatus::OnHold, 'bo', null, null)->items);
        self::assertSame(
            ['new' => 0, 'on_hold' => 60, 'reserved' => 0, 'picked' => 0, 'shipped' => 0],
            $this->orders->countByStatus(),
        );
    }
}
