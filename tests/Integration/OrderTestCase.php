<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use MiniWms\Core\Database;
use MiniWms\Core\Logger;
use MiniWms\Dto\CustomerInput;
use MiniWms\Dto\OrderInput;
use MiniWms\Dto\OrderLineInput;
use MiniWms\Enum\OrderStatus;
use MiniWms\Repository\CustomerRepository;
use MiniWms\Repository\OrderRepository;
use MiniWms\Repository\ProductRepository;
use MiniWms\Service\CustomerService;
use MiniWms\Service\OrderService;

abstract class OrderTestCase extends InventoryTestCase
{
    protected CustomerService $customers;

    protected OrderService $orders;

    protected string $logFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->logFile = sys_get_temp_dir() . '/orders-' . bin2hex(random_bytes(6)) . '.log';
        $this->customers = new CustomerService(
            new CustomerRepository($this->db),
            new OrderRepository($this->db),
            $this->clock,
        );
        $this->orders = $this->orderService($this->db);
    }

    protected function tearDown(): void
    {
        if (is_file($this->logFile)) {
            unlink($this->logFile);
        }

        parent::tearDown();
    }

    protected function orderService(Database $db, int $retryBatchSize = 500): OrderService
    {
        return new OrderService(
            $db,
            new OrderRepository($db),
            new CustomerRepository($db),
            new ProductRepository($db),
            $this->stockService($db),
            $this->clock,
            new Logger($this->logFile, $this->clock),
            $retryBatchSize,
        );
    }

    protected function customer(string $name = 'Sample Customer'): int
    {
        return $this->customers->create(new CustomerInput($name, addressLine1: '1 Example Street'));
    }

    /**
     * @param array<string, int> $lines quantity by SKU
     * @return int the new order, already reserved or on hold
     */
    protected function order(array $lines, ?int $customerId = null): int
    {
        $inputs = [];
        foreach ($lines as $sku => $quantity) {
            $inputs[] = new OrderLineInput((string) $sku, (string) $quantity);
        }
        $input = new OrderInput((string) ($customerId ?? $this->customer()), $inputs);

        return $this->orders->create($input, null)->id;
    }

    protected function orderStatus(int $orderId): OrderStatus
    {
        return $this->orders->get($orderId)->order->status;
    }

    /**
     * Starts one worker per command, lets them all go at once and returns what each reports. With
     * $gate, its rows stay locked until the workers have had time to queue up behind them.
     *
     * @param list<list<int|string>> $commands action and arguments, see order_worker.php
     * @return list<array{done: int, short: int, refused: int, errors: list<string>}>
     */
    protected function runTogether(array $commands, ?string $gate = null): array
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

    /** Every balance equals the sum of its movements, and every reservation is backed by allocations. */
    protected function assertLedgerHolds(): void
    {
        $mismatches = $this->db->fetchAll(
            'SELECT s.product_id, s.location_id
               FROM stock s
               LEFT JOIN stock_movements m ON m.product_id = s.product_id AND m.location_id = s.location_id
              GROUP BY s.product_id, s.location_id, s.on_hand, s.reserved
             HAVING s.on_hand <> COALESCE(SUM(m.on_hand_delta), 0)
                 OR s.reserved <> COALESCE(SUM(m.reserved_delta), 0)
                 OR s.reserved > s.on_hand'
        );
        self::assertSame([], $mismatches);

        $unbacked = $this->db->fetchAll(
            "SELECT s.product_id, s.location_id
               FROM stock s
               LEFT JOIN (
                    SELECT ol.product_id, a.location_id, SUM(a.quantity) AS units
                      FROM order_allocations a
                      JOIN order_lines ol ON ol.id = a.order_line_id
                      JOIN orders o ON o.id = ol.order_id
                     WHERE o.status = 'reserved'
                     GROUP BY ol.product_id, a.location_id
               ) held ON held.product_id = s.product_id AND held.location_id = s.location_id
              WHERE s.reserved <> COALESCE(held.units, 0)"
        );
        self::assertSame([], $unbacked);
    }
}
