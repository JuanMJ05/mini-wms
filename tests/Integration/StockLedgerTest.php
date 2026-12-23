<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use MiniWms\Enum\OrderStatus;
use MiniWms\Exception\InsufficientStockException;
use PHPUnit\Framework\Attributes\Test;
use Random\Engine\Mt19937;
use Random\Randomizer;

final class StockLedgerTest extends OrderTestCase
{
    #[Test]
    public function everyBalanceEqualsTheSumOfItsMovements(): void
    {
        $products = [$this->product('A'), $this->product('B'), $this->product('C')];
        $locations = [$this->location('L1'), $this->location('L2'), $this->location('L3')];
        // Seeded, so a failure can be reproduced.
        $random = new Randomizer(new Mt19937(1234));
        $pick = static fn (array $ids): int => $ids[$random->getInt(0, count($ids) - 1)];
        $rejected = 0;

        for ($i = 0; $i < 300; $i++) {
            $product = $pick($products);
            [$from, $to] = $random->shuffleArray($locations);
            $quantity = $random->getInt(1, 20);
            try {
                match ($random->getInt(0, 2)) {
                    0 => $this->stock->receive($product, $from, $quantity, null),
                    1 => $this->stock->adjust($product, $from, $random->getInt(0, 1) * 2 - 1, 'count', null),
                    default => $this->stock->transfer($product, $from, $to, $quantity, null),
                };
            } catch (InsufficientStockException) {
                $rejected++;
            }
        }
        self::assertGreaterThan(0, $rejected);

        $this->assertLedgerHolds();

        $orphans = $this->db->fetchAll(
            'SELECT m.id FROM stock_movements m
               LEFT JOIN stock s ON s.product_id = m.product_id AND s.location_id = m.location_id
              WHERE s.product_id IS NULL'
        );
        self::assertSame([], $orphans);
    }

    #[Test]
    public function reservationsAndPicksKeepTheLedgerInStep(): void
    {
        $skus = ['A', 'B', 'C'];
        $products = array_map($this->product(...), $skus);
        $locations = [$this->location('L1'), $this->location('L2'), $this->location('L3')];
        $customer = $this->customer();
        $random = new Randomizer(new Mt19937(5678));
        $pick = static fn (array $ids): int => $ids[$random->getInt(0, count($ids) - 1)];

        for ($i = 0; $i < 200; $i++) {
            $product = $pick($products);
            [$from, $to] = $random->shuffleArray($locations);
            $quantity = $random->getInt(1, 10);
            $reserved = $this->orders->list(OrderStatus::Reserved, '', null, null)->items;
            try {
                match ($random->getInt(0, 4)) {
                    0 => $this->stock->receive($product, $from, $quantity, null),
                    1 => $this->stock->adjust($product, $from, -$quantity, 'count', null),
                    2 => $this->stock->transfer($product, $from, $to, $quantity, null),
                    3 => $this->order(
                        array_fill_keys(array_slice($random->shuffleArray($skus), 0, 2), $quantity),
                        $customer,
                    ),
                    default => $reserved === []
                        ? $this->orders->retryOnHold()
                        : $this->orders->pick($reserved[0]->id, null),
                };
            } catch (InsufficientStockException) {
                continue;
            }
        }

        $counts = $this->orders->countByStatus();
        self::assertGreaterThan(0, $counts['picked']);
        self::assertGreaterThan(0, $counts['on_hold']);
        $this->assertLedgerHolds();
    }
}
