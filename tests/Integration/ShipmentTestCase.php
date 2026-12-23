<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use Closure;
use MiniWms\Carrier\CarrierInterface;
use MiniWms\Carrier\FakeCarrier;
use MiniWms\Core\Database;
use MiniWms\Core\Logger;
use MiniWms\Repository\CarrierParcelRepository;
use MiniWms\Repository\OrderRepository;
use MiniWms\Repository\ShipmentRepository;
use MiniWms\Service\ShipmentService;

/** Orders to ship: there is plenty of MUG-1. */
abstract class ShipmentTestCase extends OrderTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->stock->receive($this->product('MUG-1'), $this->location('A'), 1000, null);
    }

    protected function pickedOrder(int $quantity = 1): int
    {
        $id = $this->order(['MUG-1' => $quantity]);
        $this->orders->pick($id, null);

        return $id;
    }

    /** @param (Closure(string): bool)|null $isDown see FakeCarrier */
    protected function carrier(?Closure $isDown = null): FakeCarrier
    {
        return new FakeCarrier(new CarrierParcelRepository($this->db), $this->clock, $isDown);
    }

    protected function shipmentService(?CarrierInterface $carrier = null, ?Database $db = null): ShipmentService
    {
        $db ??= $this->db;

        return new ShipmentService(
            $db,
            new ShipmentRepository($db),
            new OrderRepository($db),
            $this->orderService($db),
            $carrier ?? $this->carrier(),
            $this->clock,
            new Logger($this->logFile, $this->clock),
        );
    }

    protected function rows(string $table): int
    {
        return (int) ($this->db->fetchOne('SELECT COUNT(*) AS total FROM ' . $table)['total'] ?? -1);
    }
}
