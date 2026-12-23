<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;

final class ShipmentConcurrencyTest extends ShipmentTestCase
{
    #[Test]
    public function processesShippingTheSameOrdersShipEachOnce(): void
    {
        $orderIds = [];
        for ($i = 0; $i < 10; $i++) {
            $orderIds[] = $this->pickedOrder();
        }

        // Holding the orders makes every worker reach the first one before any of them has saved it.
        $results = $this->runTogether(
            array_fill(0, 4, ['ship', ...$orderIds]),
            'SELECT * FROM orders FOR UPDATE',
        );

        // Every call gets the shipment, whichever worker made it.
        self::assertSame([10, 10, 10, 10], array_column($results, 'done'));
        self::assertSame(10, $this->rows('shipments'));
        self::assertSame(10, $this->rows('carrier_parcels'));
        self::assertSame(10, $this->orders->countByStatus()['shipped']);
        $shippedOnce = $this->db->fetchOne(
            'SELECT COUNT(*) AS total FROM orders o
               JOIN shipments s ON s.order_id = o.id AND s.created_at = o.shipped_at'
        );
        self::assertSame(10, (int) ($shippedOnce['total'] ?? 0));
    }
}
