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
        return $this->customers->create(new CustomerInput($name));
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
