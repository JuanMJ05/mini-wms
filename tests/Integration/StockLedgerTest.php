<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use MiniWms\Exception\InsufficientStockException;
use PHPUnit\Framework\Attributes\Test;
use Random\Engine\Mt19937;
use Random\Randomizer;

final class StockLedgerTest extends InventoryTestCase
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

        $mismatches = $this->db->fetchAll(
            'SELECT s.product_id, s.location_id
               FROM stock s
               LEFT JOIN stock_movements m ON m.product_id = s.product_id AND m.location_id = s.location_id
              GROUP BY s.product_id, s.location_id, s.on_hand, s.reserved
             HAVING s.on_hand <> COALESCE(SUM(m.on_hand_delta), 0)
                 OR s.reserved <> COALESCE(SUM(m.reserved_delta), 0)'
        );
        self::assertSame([], $mismatches);

        $orphans = $this->db->fetchAll(
            'SELECT m.id FROM stock_movements m
               LEFT JOIN stock s ON s.product_id = m.product_id AND s.location_id = m.location_id
              WHERE s.product_id IS NULL'
        );
        self::assertSame([], $orphans);
    }
}
