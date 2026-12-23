<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use MiniWms\Carrier\CarrierInterface;
use MiniWms\Dto\Shipment;
use MiniWms\Dto\ShipmentRequest;
use MiniWms\Dto\TrackingEvent;
use MiniWms\Dto\TrackingReport;
use MiniWms\Enum\OrderStatus;
use MiniWms\Enum\ShipmentStatus;
use MiniWms\Exception\CarrierUnavailableException;
use MiniWms\Exception\NotFoundException;
use MiniWms\Exception\ValidationException;
use MiniWms\Service\ShipmentService;
use mysqli_sql_exception;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

final class ShipmentServiceTest extends ShipmentTestCase
{
    #[Test]
    public function shipsAPickedOrder(): void
    {
        $id = $this->pickedOrder(3);
        $this->clock->advance('+1 hour');

        $shipment = $this->shipmentService()->ship($id, null);

        self::assertSame($id, $shipment->orderId);
        self::assertSame('simulated', $shipment->carrier);
        self::assertSame(ShipmentStatus::LabelCreated, $shipment->status);
        self::assertSame('13:00', $shipment->createdAt->format('H:i'));
        self::assertEquals($shipment->createdAt, $shipment->nextSyncAt);
        self::assertNull($shipment->lastSyncedAt);
        self::assertSame(OrderStatus::Shipped, $this->orderStatus($id));
        self::assertEquals($shipment->createdAt, $this->orders->get($id)->order->shippedAt);
        self::assertStringContainsString('Shipment created', (string) file_get_contents($this->logFile));
    }

    #[Test]
    public function shipsOnlyPickedOrders(): void
    {
        $reserved = $this->order(['MUG-1' => 1]);
        $onHold = $this->order(['MUG-1' => 5000]);
        // Shipped without a shipment, as older data could be.
        $shipped = $this->pickedOrder();
        $this->orders->markShipped($shipped);

        foreach ([$reserved, $onHold, $shipped] as $id) {
            $this->assertInvalid(fn () => $this->shipmentService()->ship($id, null), 'status');
        }
        self::assertSame(0, $this->rows('shipments'));
        self::assertSame(0, $this->rows('carrier_parcels'));

        $this->expectException(NotFoundException::class);
        $this->shipmentService()->ship(999999, null);
    }

    #[Test]
    public function shippingAgainReturnsTheSameShipment(): void
    {
        $id = $this->pickedOrder();
        $service = $this->shipmentService();

        $first = $service->ship($id, null);
        $this->clock->advance('+1 day');

        self::assertEquals($first, $service->ship($id, null));
        self::assertSame(1, $this->rows('shipments'));
    }

    #[Test]
    public function anUnavailableCarrierLeavesTheOrderPicked(): void
    {
        $id = $this->pickedOrder();

        try {
            $this->shipmentService($this->carrier(static fn (): bool => true))->ship($id, null);
            self::fail('The carrier should be down.');
        } catch (CarrierUnavailableException) {
            self::assertSame(OrderStatus::Picked, $this->orderStatus($id));
            self::assertSame(0, $this->rows('shipments'));
        }
    }

    #[Test]
    public function shippingAgainAfterAFailedSaveGivesOneShipment(): void
    {
        $id = $this->pickedOrder();
        $holder = $this->holding('SELECT id FROM orders WHERE id = ' . $id . ' FOR UPDATE');

        try {
            $this->withoutLockWait(fn () => $this->shipmentService()->ship($id, null));
            self::fail('The order is locked elsewhere.');
        } catch (mysqli_sql_exception $e) {
            self::assertSame(1205, $e->getCode());
        }
        $holder->connection()->rollback();

        // The carrier has answered, but nothing of it was saved here.
        $parcel = $this->db->fetchOne('SELECT tracking_number FROM carrier_parcels');
        self::assertNotNull($parcel);
        self::assertSame(0, $this->rows('shipments'));
        self::assertSame(OrderStatus::Picked, $this->orderStatus($id));

        $shipment = $this->shipmentService()->ship($id, null);

        self::assertSame($parcel['tracking_number'], $shipment->trackingNumber);
        self::assertSame(1, $this->rows('shipments'));
        self::assertSame(1, $this->rows('carrier_parcels'));
    }

    #[Test]
    public function repeatedSyncsStoreEveryEventOnce(): void
    {
        $orderId = $this->pickedOrder();
        $service = $this->shipmentService();
        $id = $service->ship($orderId, null)->id;

        $this->clock->advance('+5 hours');
        $service->sync($id);
        $shipment = $service->sync($id);

        self::assertSame(ShipmentStatus::InTransit, $shipment->status);
        self::assertSame(2, $this->rows('shipment_events'));
        self::assertNull($shipment->deliveredAt);
        self::assertSame('17:00', $shipment->lastSyncedAt?->format('H:i'));
        self::assertSame('17:05', $shipment->nextSyncAt?->format('H:i'));

        $this->clock->advance('+3 days');
        $shipment = $service->sync($id);
        $service->sync($id);

        self::assertSame(ShipmentStatus::Delivered, $shipment->status);
        // When the carrier delivered it, not when it was read.
        self::assertSame('2026-01-17 12:00', $shipment->deliveredAt?->format('Y-m-d H:i'));
        self::assertNull($shipment->nextSyncAt);
        self::assertFalse($shipment->needsAttention());
        $tracking = $service->forOrder($orderId);
        self::assertSame(
            ShipmentStatus::cases(),
            array_map(static fn (TrackingEvent $e): ShipmentStatus => $e->status, $tracking->events ?? []),
        );
    }

    #[Test]
    public function backsOffAndGivesUpAfterTheLastAttempt(): void
    {
        $up = $this->shipmentService();
        $service = $this->shipmentService($this->carrier(static fn (): bool => true));
        $id = $up->ship($this->pickedOrder(), null)->id;

        $waits = [];
        for ($attempt = 1; $attempt < ShipmentService::MAX_ATTEMPTS; $attempt++) {
            $shipment = $service->sync($id);
            self::assertSame($attempt, $shipment->syncAttempts);
            self::assertNotNull($shipment->nextSyncAt);
            $waits[] = ($shipment->nextSyncAt->getTimestamp() - $this->clock->now()->getTimestamp()) / 60;
        }
        self::assertSame([5, 10, 20, 40, 80, 160, 320, 360, 360], $waits);

        $shipment = $service->sync($id);
        self::assertTrue($shipment->needsAttention());
        self::assertSame('The carrier was unavailable.', $shipment->lastError);
        $this->clock->advance('+30 days');
        self::assertEquals([0, 0, 0], array_values((array) $service->syncDue(10)));

        $shipment = $up->sync($id);
        self::assertSame(0, $shipment->syncAttempts);
        self::assertNull($shipment->lastError);
        self::assertFalse($shipment->needsAttention());
    }

    #[Test]
    public function aRejectedTrackingNumberIsNotTriedAgain(): void
    {
        $service = $this->shipmentService();
        $id = $service->ship($this->pickedOrder(), null)->id;
        $this->db->execute('DELETE FROM carrier_parcels');

        $shipment = $service->sync($id);

        self::assertTrue($shipment->needsAttention());
        self::assertSame(1, $shipment->syncAttempts);
        self::assertSame('The carrier rejected the tracking number.', $shipment->lastError);
    }

    #[Test]
    public function syncsTheDueShipmentsAndOneFailureDoesNotStopTheOthers(): void
    {
        $down = '';
        $service = $this->shipmentService($this->carrier(function (string $subject) use (&$down): bool {
            return $subject === $down;
        }));
        $first = $service->ship($this->pickedOrder(), null);
        $second = $service->ship($this->pickedOrder(), null);
        $third = $service->ship($this->pickedOrder(), null);
        $down = $second->trackingNumber;

        $report = $service->syncDue(10);

        self::assertSame([2, 0, 1], [$report->synced, $report->delivered, $report->failed]);
        self::assertSame(1, $this->find($second->id)->syncAttempts);
        self::assertNotNull($this->find($third->id)->lastSyncedAt);

        // Nothing is due until the time that was set.
        $this->clock->advance('+4 minutes');
        self::assertSame(0, $service->syncDue(10)->synced);

        $down = '';
        $this->clock->advance('+3 days');
        $report = $service->syncDue(2);
        self::assertSame([2, 2, 0], [$report->synced, $report->delivered, $report->failed]);
        $report = $service->syncDue(10);
        self::assertSame([1, 1, 0], [$report->synced, $report->delivered, $report->failed]);
        self::assertSame(0, $service->syncDue(10)->synced);
        self::assertNotNull($this->find($first->id)->deliveredAt);
    }

    #[Test]
    public function anUnexpectedErrorInOneShipmentDoesNotStopTheOthers(): void
    {
        $carrier = new class ($this->carrier()) implements CarrierInterface {
            public string $broken = '';

            public function __construct(private readonly CarrierInterface $inner)
            {
            }

            public function code(): string
            {
                return $this->inner->code();
            }

            public function createShipment(ShipmentRequest $request): string
            {
                return $this->inner->createShipment($request);
            }

            public function track(string $trackingNumber): TrackingReport
            {
                if ($trackingNumber === $this->broken) {
                    throw new RuntimeException('Unexpected answer.');
                }

                return $this->inner->track($trackingNumber);
            }
        };
        $service = $this->shipmentService($carrier);
        $carrier->broken = $service->ship($this->pickedOrder(), null)->trackingNumber;
        $service->ship($this->pickedOrder(), null);

        $report = $service->syncDue(10);

        self::assertSame([1, 1], [$report->synced, $report->failed]);
        self::assertStringContainsString('RuntimeException', (string) file_get_contents($this->logFile));
    }

    #[Test]
    public function listsPendingAndFilteredShipments(): void
    {
        $service = $this->shipmentService();
        $old = $service->ship($this->pickedOrder(), null);
        $this->clock->advance('+3 days');
        $service->sync($old->id);
        $expected = [];
        for ($i = 0; $i < 2 * ShipmentService::PAGE_SIZE + 1; $i++) {
            $expected[] = $service->ship($this->pickedOrder(), null)->trackingNumber;
        }

        self::assertSame(count($expected), $service->countPending());
        self::assertSame(
            array_slice($expected, 0, 2),
            array_column($service->pending(2), 'trackingNumber'),
        );
        $this->assertPaging(
            static fn (?string $after, ?string $before) => $service->list(
                ShipmentStatus::LabelCreated,
                $after,
                $before,
            ),
            static fn ($shipment): string => $shipment->trackingNumber,
            array_reverse($expected),
        );
        self::assertSame(
            [$old->trackingNumber],
            array_column($service->list(ShipmentStatus::Delivered, null, null)->items, 'trackingNumber'),
        );
        self::assertNull($service->forOrder(999999));
    }

    private function find(int $id): Shipment
    {
        $row = $this->db->fetchOne('SELECT order_id FROM shipments WHERE id = ?', [$id]);

        return $this->shipmentService()->forOrder((int) ($row['order_id'] ?? 0))->shipment
            ?? throw new RuntimeException('No shipment.');
    }
}
