<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use MiniWms\Dto\RetryReport;
use MiniWms\Dto\Shortage;
use MiniWms\Enum\MovementType;
use MiniWms\Enum\OrderStatus;
use MiniWms\Enum\Role;
use MiniWms\Exception\InsufficientStockException;
use MiniWms\Repository\UserRepository;
use PHPUnit\Framework\Attributes\Test;

final class ReservationTest extends OrderTestCase
{
    private int $mug;

    private int $pen;

    private int $first;

    private int $second;

    protected function setUp(): void
    {
        parent::setUp();

        $this->mug = $this->product('MUG-1');
        $this->pen = $this->product('PEN-1');
        $this->first = $this->location('A');
        $this->second = $this->location('B');
    }

    #[Test]
    public function reservesEveryLineAndRecordsWhereFrom(): void
    {
        $this->stock->receive($this->mug, $this->first, 5, null);
        $this->stock->receive($this->pen, $this->second, 8, null);

        $id = $this->order(['MUG-1' => 2, 'PEN-1' => 8]);

        $details = $this->orders->get($id);
        self::assertSame(OrderStatus::Reserved, $details->order->status);
        self::assertSame('2026-01-15 12:00:00', $details->order->reservedAt?->format('Y-m-d H:i:s'));
        self::assertSame([5, 2], $this->balance($this->mug, $this->first));
        self::assertSame([8, 8], $this->balance($this->pen, $this->second));
        self::assertSame('A', $details->lines[0]->allocations[0]->locationCode);
        self::assertSame(2, $details->lines[0]->allocations[0]->quantity);

        $movement = $this->stock->movements($this->mug, null, MovementType::Reserve, null, null)->items[0];
        self::assertSame([0, 2, $id], [$movement->onHandDelta, $movement->reservedDelta, $movement->orderId]);
        $this->assertLedgerHolds();
    }

    #[Test]
    public function reservesNothingWhenOneLineIsShort(): void
    {
        $this->stock->receive($this->mug, $this->first, 5, null);
        $this->stock->receive($this->pen, $this->first, 3, null);
        $customer = $this->customer();
        $id = $this->order(['MUG-1' => 2, 'PEN-1' => 10], $customer);

        $result = $this->orders->reserve($id);

        self::assertFalse($result->reserved);
        self::assertEquals([new Shortage($this->pen, 'PEN-1', 'Item PEN-1', 7)], $result->shortages);
        self::assertSame(OrderStatus::OnHold, $this->orderStatus($id));
        self::assertSame([5, 0], $this->balance($this->mug, $this->first));
        self::assertSame([3, 0], $this->balance($this->pen, $this->first));
        self::assertSame([], $this->orders->get($id)->lines[0]->allocations);
        self::assertNull($this->orders->get($id)->order->reservedAt);
        $this->assertLedgerHolds();
    }

    #[Test]
    public function splitsALineBetweenLocationsFromTheLowestIdUp(): void
    {
        $this->stock->receive($this->mug, $this->second, 10, null);
        $this->stock->receive($this->mug, $this->first, 4, null);

        $id = $this->order(['MUG-1' => 7]);

        self::assertSame([4, 4], $this->balance($this->mug, $this->first));
        self::assertSame([10, 3], $this->balance($this->mug, $this->second));
        self::assertCount(2, $this->orders->get($id)->lines[0]->allocations);
        $this->assertLedgerHolds();
    }

    #[Test]
    public function ignoresInactiveLocations(): void
    {
        $this->stock->receive($this->mug, $this->first, 10, null);
        $this->stock->receive($this->mug, $this->second, 2, null);
        // The service refuses to deactivate a location with stock, so this is done directly.
        $this->db->execute('UPDATE locations SET is_active = 0 WHERE id = ?', [$this->first]);

        self::assertSame(OrderStatus::OnHold, $this->orderStatus($this->order(['MUG-1' => 3])));
        self::assertSame(OrderStatus::Reserved, $this->orderStatus($this->order(['MUG-1' => 2])));
        self::assertSame([10, 0], $this->balance($this->mug, $this->first));
    }

    #[Test]
    public function doesNotPromiseTheSameUnitTwice(): void
    {
        $this->stock->receive($this->mug, $this->first, 5, null);

        self::assertSame(OrderStatus::Reserved, $this->orderStatus($this->order(['MUG-1' => 4])));
        self::assertSame(OrderStatus::OnHold, $this->orderStatus($this->order(['MUG-1' => 2])));
        self::assertSame([5, 4], $this->balance($this->mug, $this->first));
    }

    #[Test]
    public function retriesTheOrdersOnHoldOldestFirstAfterStockArrives(): void
    {
        $large = $this->order(['MUG-1' => 8]);
        $older = $this->order(['MUG-1' => 3]);
        $newer = $this->order(['MUG-1' => 3]);
        self::assertSame(0, $this->orders->retryOnHold()->reserved);

        $this->stock->receive($this->mug, $this->first, 5, null);

        self::assertSame(1, $this->orders->retryOnHold()->reserved);
        self::assertSame(OrderStatus::OnHold, $this->orderStatus($large));
        self::assertSame(OrderStatus::Reserved, $this->orderStatus($older));
        self::assertSame(OrderStatus::OnHold, $this->orderStatus($newer));
        self::assertSame([5, 3], $this->balance($this->mug, $this->first));
    }

    #[Test]
    public function ordersThatStayShortDoNotHideNewerOnesFromTheRetry(): void
    {
        for ($i = 0; $i < 4; $i++) {
            $this->order(['MUG-1' => 100]);
        }
        $newest = $this->order(['MUG-1' => 1]);
        $this->stock->receive($this->mug, $this->first, 5, null);

        self::assertSame(1, $this->orderService($this->db, retryBatchSize: 2)->retryOnHold()->reserved);
        self::assertSame(OrderStatus::Reserved, $this->orderStatus($newest));
    }

    #[Test]
    public function anOrderLockedElsewhereDoesNotStopTheRetryOfTheOthers(): void
    {
        $locked = $this->order(['MUG-1' => 1]);
        $next = $this->order(['MUG-1' => 1]);
        $this->stock->receive($this->mug, $this->first, 5, null);
        $holder = $this->holding('SELECT id FROM orders WHERE id = ' . $locked . ' FOR UPDATE');

        $report = $this->withoutLockWait(fn (): RetryReport => $this->orders->retryOnHold());
        $holder->connection()->rollback();

        self::assertEquals(new RetryReport(1, 1), $report);
        self::assertSame(OrderStatus::OnHold, $this->orderStatus($locked));
        self::assertSame(OrderStatus::Reserved, $this->orderStatus($next));
        $log = (string) file_get_contents($this->logFile);
        self::assertStringContainsString('{"order":' . $locked . ',"code":1205}', $log);
    }

    #[Test]
    public function anOrderReservedElsewhereSinceTheListWasReadIsSkipped(): void
    {
        $taken = $this->order(['MUG-1' => 1]);
        $next = $this->order(['MUG-1' => 1]);
        $this->stock->receive($this->mug, $this->first, 5, null);
        // Not committed yet, so the list still shows the order and its lock has to be waited for.
        $holder = $this->holding("UPDATE orders SET status = 'reserved' WHERE id = " . $taken);
        $this->commitLater($holder);

        self::assertSame(1, $this->orders->retryOnHold()->reserved);
        $holder->connection()->reap_async_query();

        self::assertSame(OrderStatus::Reserved, $this->orderStatus($next));
        self::assertSame([5, 1], $this->balance($this->mug, $this->first));
    }

    #[Test]
    public function pickingTakesExactlyWhatWasReserved(): void
    {
        $user = (new UserRepository($this->db))->create('c@example.com', 'Clerk', Role::Clerk, 'x');
        $this->stock->receive($this->mug, $this->first, 4, null);
        $this->stock->receive($this->mug, $this->second, 10, null);
        $this->stock->receive($this->pen, $this->first, 6, null);
        $other = $this->order(['MUG-1' => 1]);
        $id = $this->order(['MUG-1' => 7, 'PEN-1' => 2]);

        $this->clock->advance('+1 hour');
        $this->orders->pick($id, $user);

        self::assertSame([1, 1], $this->balance($this->mug, $this->first));
        self::assertSame([6, 0], $this->balance($this->mug, $this->second));
        self::assertSame([4, 0], $this->balance($this->pen, $this->first));
        self::assertSame(OrderStatus::Picked, $this->orderStatus($id));
        self::assertSame(OrderStatus::Reserved, $this->orderStatus($other));
        self::assertSame('13:00', $this->orders->get($id)->order->pickedAt?->format('H:i'));
        $picks = $this->stock->movements(null, null, MovementType::Pick, null, null)->items;
        self::assertCount(3, $picks);
        foreach ($picks as $pick) {
            self::assertSame([$id, 'Clerk'], [$pick->orderId, $pick->userName]);
            self::assertSame($pick->onHandDelta, $pick->reservedDelta);
        }
        $this->assertLedgerHolds();
    }

    #[Test]
    public function transfersAndAdjustmentsCannotTakeReservedUnits(): void
    {
        $this->stock->receive($this->mug, $this->first, 5, null);
        $this->order(['MUG-1' => 3]);
        $before = $this->snapshot();

        foreach (
            [
                fn () => $this->stock->transfer($this->mug, $this->first, $this->second, 3, null),
                fn () => $this->stock->adjust($this->mug, $this->first, -3, 'count', null),
            ] as $action
        ) {
            try {
                $action();
                self::fail('Reserved units were taken.');
            } catch (InsufficientStockException $e) {
                self::assertStringContainsString('At most 2', $e->getMessage());
                self::assertStringContainsString('3 are reserved for orders', $e->getMessage());
            }
        }
        self::assertSame($before, $this->snapshot());

        $this->stock->transfer($this->mug, $this->first, $this->second, 2, null);
        self::assertSame([3, 3], $this->balance($this->mug, $this->first));
    }
}
