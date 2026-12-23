<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

final class ReservationConcurrencyTest extends OrderTestCase
{
    #[Test]
    public function processesReservingScarceStockNeverOversell(): void
    {
        $mug = $this->product('MUG-1');
        $pen = $this->product('PEN-1');
        $first = $this->location('A');
        $second = $this->location('B');

        // 30 orders of 3 of each product. Lines are entered in both orders of the two products.
        $orderIds = [];
        for ($i = 0; $i < 30; $i++) {
            $orderIds[] = $this->order($i % 2 === 0 ? ['MUG-1' => 3, 'PEN-1' => 3] : ['PEN-1' => 3, 'MUG-1' => 3]);
        }
        $this->db->execute("UPDATE orders SET status = 'new'");
        // Enough for exactly 6 of them.
        $this->stock->receive($mug, $first, 10, null);
        $this->stock->receive($mug, $second, 10, null);
        $this->stock->receive($pen, $second, 10, null);
        $this->stock->receive($pen, $first, 10, null);

        // Two workers share each group of 10 orders, one of them going backwards.
        $commands = [];
        foreach (array_chunk($orderIds, 10) as $group) {
            foreach ([$group, array_reverse($group)] as $ids) {
                $commands[] = ['reserve', ...$ids];
            }
        }

        $reserved = 0;
        foreach ($this->runTogether($commands) as $result) {
            self::assertSame(10, $result['done'] + $result['short'] + $result['refused']);
            $reserved += $result['done'];
        }

        self::assertSame(6, $reserved);
        $counts = $this->orders->countByStatus();
        self::assertSame([0, 6, 24], [$counts['new'], $counts['reserved'], $counts['on_hold']]);
        $held = $this->db->fetchAll(
            'SELECT SUM(on_hand) AS on_hand, SUM(reserved) AS reserved FROM stock GROUP BY product_id'
        );
        foreach ($held as $row) {
            self::assertSame([20, 18], [(int) $row['on_hand'], (int) $row['reserved']]);
        }
        $this->assertLedgerHolds();
    }

    #[Test]
    public function processesWorkingOnTheSameOrdersReserveAndPickEachOnce(): void
    {
        $mug = $this->product('MUG-1');
        $location = $this->location('A');
        $orderIds = [];
        for ($i = 0; $i < 10; $i++) {
            $orderIds[] = $this->order(['MUG-1' => 2]);
        }
        // Plenty, so only the order locks stand between an order and a second reservation or pick.
        $this->stock->receive($mug, $location, 100, null);

        // Holding the stock makes every worker reach the first order before any of them is done.
        foreach (['reserve', 'pick'] as $action) {
            $results = $this->runTogether(
                array_fill(0, 4, [$action, ...$orderIds]),
                'SELECT * FROM stock FOR UPDATE',
            );
            self::assertSame(10, array_sum(array_column($results, 'done')), $action);
            self::assertSame(30, array_sum(array_column($results, 'refused')), $action);
        }

        $movements = fn (string $type): array => $this->db->fetchAll(
            'SELECT order_id, location_id, on_hand_delta, reserved_delta FROM stock_movements
              WHERE type = ? ORDER BY order_id',
            [$type],
        );
        $allocated = $this->db->fetchAll(
            'SELECT ol.order_id, a.location_id, 0 AS on_hand_delta, a.quantity AS reserved_delta
               FROM order_allocations a JOIN order_lines ol ON ol.id = a.order_line_id ORDER BY ol.order_id'
        );
        self::assertEquals($allocated, $movements('reserve'));
        $lines = $this->db->fetchAll('SELECT order_id, quantity FROM order_lines ORDER BY order_id');
        self::assertSame(
            array_map(static fn (array $l): array => [(int) $l['order_id'], -(int) $l['quantity']], $lines),
            array_map(
                static fn (array $m): array => [(int) $m['order_id'], (int) $m['on_hand_delta']],
                $movements('pick'),
            ),
        );
        self::assertSame([80, 0], $this->balance($mug, $location));
        $this->assertLedgerHolds();
    }

    /** @return array<string, array{list<string>}> */
    public static function deliveryIds(): array
    {
        return [
            'one delivery, repeated' => [['d-1', 'd-1', 'd-1', 'd-1']],
            'one order, several deliveries' => [['d-1', 'd-2', 'd-3', 'd-4']],
        ];
    }

    /** @param list<string> $webhookIds */
    #[Test]
    #[DataProvider('deliveryIds')]
    public function parallelDeliveriesOfAnOrderCreateItOnce(array $webhookIds): void
    {
        $this->product('MUG-1');
        $this->product('PEN-1');
        $body = base64_encode((string) file_get_contents(dirname(__DIR__) . '/Fixtures/shopify_order_create.json'));

        // Holding the products keeps the first import open while the others catch up with it.
        $this->runTogether(
            array_map(static fn (string $id): array => ['deliver', $id, $body], $webhookIds),
            'SELECT * FROM products FOR UPDATE',
        );

        $row = $this->db->fetchOne(
            "SELECT (SELECT COUNT(*) FROM orders) AS orders, (SELECT COUNT(*) FROM customers) AS customers,
                    (SELECT COUNT(*) FROM webhook_events) AS events,
                    (SELECT COUNT(*) FROM webhook_events WHERE status = 'processed') AS processed"
        );
        $events = count(array_unique($webhookIds));
        self::assertEquals(['orders' => 1, 'customers' => 1, 'events' => $events, 'processed' => $events], $row);
    }

    #[Test]
    public function reservingTransferringAndPickingTogetherKeepsTheLedgerRight(): void
    {
        $mug = $this->product('MUG-1');
        $first = $this->location('A');
        $second = $this->location('B');
        $orderIds = [];
        for ($i = 0; $i < 40; $i++) {
            $orderIds[] = $this->order(['MUG-1' => 2]);
        }
        $this->stock->receive($mug, $first, 100, null);
        $this->stock->receive($mug, $second, 100, null);
        [$lower, $upper] = array_chunk($orderIds, 20);

        $results = $this->runTogether([
            ['reserve', ...$lower],
            ['reserve', ...$upper],
            ['pick-all', ...$lower],
            ['pick-all', ...$upper],
            ['transfer', $mug, $first, $second, 60],
            ['transfer', $mug, $second, $first, 60],
        ], 'SELECT * FROM stock FOR UPDATE');

        self::assertSame(20, $results[0]['done']);
        self::assertSame(20, $results[1]['done']);
        self::assertSame(20, $results[2]['done']);
        self::assertSame(20, $results[3]['done']);
        $totals = $this->db->fetchOne('SELECT SUM(on_hand) AS on_hand, SUM(reserved) AS reserved FROM stock');
        self::assertEquals(['on_hand' => 120, 'reserved' => 0], $totals);
        $this->assertLedgerHolds();
    }

    #[Test]
    public function aReservationThatLosesADeadlockIsTriedAgain(): void
    {
        $mug = $this->product('MUG-1');
        $location = $this->location('A');
        $id = $this->order(['MUG-1' => 2]);
        $this->stock->receive($mug, $location, 5, null);

        // The other side has written more, so the database picks the reservation as the victim.
        $holder = $this->holding(
            "INSERT INTO login_attempts (throttle_key, attempted_at) SELECT 'x', NOW() FROM seq_1_to_500"
        );
        $holder->fetchAll('SELECT * FROM stock FOR UPDATE');
        $holder->connection()->query(
            'BEGIN NOT ATOMIC DECLARE held INT; DO SLEEP(1); '
            . 'SELECT id INTO held FROM orders WHERE id = ' . $id . ' FOR UPDATE; COMMIT; END',
            MYSQLI_ASYNC,
        );

        self::assertTrue($this->orders->reserve($id)->reserved);
        $holder->connection()->reap_async_query();
        $this->assertLedgerHolds();
    }

    /**
     * Starts one worker per command, lets them all go at once and returns what each reports. With
     * $gate, its rows stay locked until the workers have had time to queue up behind them.
     *
     * @param list<list<int|string>> $commands action and arguments, see order_worker.php
     * @return list<array{done: int, short: int, refused: int, errors: list<string>}>
     */
    private function runTogether(array $commands, ?string $gate = null): array
    {
        $holder = $gate === null ? null : $this->holding($gate);
        $workers = [];
        foreach ($commands as $command) {
            $process = proc_open(
                [PHP_BINARY, dirname(__DIR__) . '/Support/order_worker.php', ...array_map('strval', $command)],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            self::assertIsResource($process);
            $workers[] = [$process, $pipes];
        }
        foreach ($workers as [, $pipes]) {
            self::assertSame("ready\n", fgets($pipes[1]));
        }
        foreach ($workers as [, $pipes]) {
            fwrite($pipes[0], "go\n");
            fclose($pipes[0]);
        }
        if ($holder !== null) {
            usleep(500000);
            $holder->connection()->rollback();
        }

        $results = [];
        foreach ($workers as [$process, $pipes]) {
            $output = (string) stream_get_contents($pipes[1]);
            $problems = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $output . $problems);
            self::assertSame('', $problems);

            $result = json_decode($output, true);
            self::assertIsArray($result, $output);
            self::assertSame([], $result['errors']);
            /** @var array{done: int, short: int, refused: int, errors: list<string>} $result */
            $results[] = $result;
        }

        return $results;
    }
}
