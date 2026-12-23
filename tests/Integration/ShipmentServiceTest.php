<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use MiniWms\Carrier\CarrierInterface;
use MiniWms\Core\Database;
use MiniWms\Dto\Address;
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
use MiniWms\Tests\Support\ScriptedCarrier;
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
        foreach ([$reserved, $onHold] as $id) {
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
        self::assertEquals([0, 0, 0, 0], array_values((array) $service->syncDue(10)));

        // A failed sync by hand does not count past the last attempt or schedule another.
        $shipment = $service->sync($id);
        self::assertSame(ShipmentService::MAX_ATTEMPTS, $shipment->syncAttempts);
        self::assertNull($shipment->nextSyncAt);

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
        $carrier = $this->scriptedCarrier();
        $service = $this->shipmentService($carrier);
        $broken = $service->ship($this->pickedOrder(), null)->trackingNumber;
        $service->ship($this->pickedOrder(), null);
        $carrier->onTrack = self::breaking([$broken]);

        $report = $service->syncDue(10);

        self::assertSame([1, 0, 1], [$report->synced, $report->failed, $report->errors]);
        self::assertStringContainsString('RuntimeException', (string) file_get_contents($this->logFile));
    }

    #[Test]
    public function shipmentsThatKeepThrowingBackOffAndDoNotStarveTheOthers(): void
    {
        $carrier = $this->scriptedCarrier();
        $service = $this->shipmentService($carrier);
        $first = $service->ship($this->pickedOrder(), null);
        $second = $service->ship($this->pickedOrder(), null);
        $healthy = $service->ship($this->pickedOrder(), null);
        $carrier->onTrack = self::breaking([$first->trackingNumber, $second->trackingNumber]);

        self::assertSame(2, $service->syncDue(2)->errors);
        self::assertSame(1, $service->syncDue(2)->synced);
        self::assertNotNull($this->find($healthy->id)->lastSyncedAt);
        $broken = $this->find($first->id);
        self::assertSame([1, 'Unexpected error.'], [$broken->syncAttempts, $broken->lastError]);
        self::assertSame('12:05', $broken->nextSyncAt?->format('H:i'));

        for ($i = 1; $i < ShipmentService::MAX_ATTEMPTS; $i++) {
            $this->clock->advance('+7 hours');
            $service->syncDue(10);
        }
        self::assertTrue($this->find($first->id)->needsAttention());
        self::assertTrue($this->find($second->id)->needsAttention());
        self::assertSame(2, $service->countNeedingAttention());
        self::assertSame(
            [$second->trackingNumber, $first->trackingNumber],
            array_column($service->list(null, null, null, true)->items, 'trackingNumber'),
        );
    }

    #[Test]
    public function syncsTheShipmentThatHasWaitedLongestFirst(): void
    {
        $service = $this->shipmentService();
        $first = $service->ship($this->pickedOrder(), null);
        $second = $service->ship($this->pickedOrder(), null);
        $third = $service->ship($this->pickedOrder(), null);
        foreach ([$second, $third, $first] as $shipment) {
            $service->sync($shipment->id);
            $this->clock->advance('+1 minute');
        }
        $this->clock->advance('+1 hour');

        self::assertSame(2, $service->syncDue(2)->synced);

        $now = $this->clock->now()->format('H:i');
        self::assertSame($now, $this->find($second->id)->lastSyncedAt?->format('H:i'));
        self::assertSame($now, $this->find($third->id)->lastSyncedAt?->format('H:i'));
        self::assertNotSame($now, $this->find($first->id)->lastSyncedAt?->format('H:i'));
    }

    #[Test]
    public function theCarrierIsNeverCalledInsideATransaction(): void
    {
        $carrier = $this->scriptedCarrier();
        $inTransaction = [];
        $record = function () use (&$inTransaction): void {
            $inTransaction[] = $this->db->inTransaction();
        };
        $carrier->onCreate = $record;
        $carrier->onTrack = static function () use ($record): ?TrackingReport {
            $record();

            return null;
        };
        $service = $this->shipmentService($carrier);

        $service->sync($service->ship($this->pickedOrder(), null)->id);

        self::assertSame([false, false], $inTransaction);
    }

    #[Test]
    public function deliveredIsFinalAndKeepsItsFirstTime(): void
    {
        $carrier = $this->scriptedCarrier();
        $service = $this->shipmentService($carrier);
        $id = $service->ship($this->pickedOrder(), null)->id;
        $this->clock->advance('+3 days');
        // The event says delivered even though the summary of the same answer does not.
        $carrier->onTrack = fn (): TrackingReport => new TrackingReport(
            ShipmentStatus::InTransit,
            [$this->event(ShipmentStatus::Delivered, '2026-01-17 09:00')],
        );
        $shipment = $service->sync($id);
        self::assertSame(ShipmentStatus::Delivered, $shipment->status);
        self::assertNull($shipment->nextSyncAt);

        foreach (
            [
                new TrackingReport(ShipmentStatus::InTransit, []),
                new TrackingReport(ShipmentStatus::Delivered, []),
                new TrackingReport(
                    ShipmentStatus::Delivered,
                    [$this->event(ShipmentStatus::Delivered, '2026-01-18 10:00')],
                ),
            ] as $later
        ) {
            $this->clock->advance('+1 hour');
            $carrier->onTrack = static fn (): TrackingReport => $later;
            $shipment = $service->sync($id);

            self::assertSame(ShipmentStatus::Delivered, $shipment->status);
            self::assertSame('2026-01-17 09:00', $shipment->deliveredAt?->format('Y-m-d H:i'));
            self::assertNull($shipment->nextSyncAt);
        }
    }

    #[Test]
    public function aFailureAfterDeliveryIsNotRecorded(): void
    {
        $service = $this->shipmentService();
        $id = $service->ship($this->pickedOrder(), null)->id;
        $this->clock->advance('+3 days');
        $service->sync($id);

        $shipment = $this->shipmentService($this->carrier(static fn (): bool => true))->sync($id);

        self::assertNull($shipment->lastError);
        self::assertSame(0, $shipment->syncAttempts);
        self::assertNull($shipment->nextSyncAt);
    }

    #[Test]
    public function theStatusNeverMovesBackwards(): void
    {
        $carrier = $this->scriptedCarrier();
        $service = $this->shipmentService($carrier);
        $id = $service->ship($this->pickedOrder(), null)->id;
        $this->clock->advance('+45 hours');
        self::assertSame(ShipmentStatus::OutForDelivery, $service->sync($id)->status);

        $this->clock->advance('+1 hour');
        $carrier->onTrack = static fn (): TrackingReport => new TrackingReport(ShipmentStatus::InTransit, []);

        self::assertSame(ShipmentStatus::OutForDelivery, $service->sync($id)->status);
    }

    #[Test]
    public function anAnswerAskedForBeforeTheStoredOneIsDropped(): void
    {
        $carrier = $this->scriptedCarrier();
        $service = $this->shipmentService($carrier);
        $id = $service->ship($this->pickedOrder(), null)->id;
        $this->clock->advance('+5 hours');
        // While the first call waits for the carrier, another sync asks later and stores first.
        $carrier->onTrack = function () use ($carrier, $service, $id): TrackingReport {
            $carrier->onTrack = null;
            $this->clock->advance('+1 minute');
            $service->sync($id);

            return new TrackingReport(
                ShipmentStatus::OutForDelivery,
                [$this->event(ShipmentStatus::OutForDelivery, '2026-01-15 16:00')],
            );
        };

        $shipment = $service->sync($id);

        self::assertSame(ShipmentStatus::InTransit, $shipment->status);
        self::assertSame('17:01', $shipment->lastSyncedAt?->format('H:i'));
        self::assertSame(2, $this->rows('shipment_events'));
    }

    #[Test]
    public function aFailureWaitsForADeliveryBeingSavedElsewhere(): void
    {
        $service = $this->shipmentService($this->carrier(static fn (): bool => false));
        $id = $service->ship($this->pickedOrder(), null)->id;
        $holder = $this->deliveringElsewhere($id);

        $shipment = $this->shipmentService($this->carrier(static fn (): bool => true))->sync($id);
        $holder->connection()->reap_async_query();

        self::assertNull($shipment->lastError);
        self::assertNull($shipment->nextSyncAt);
    }

    #[Test]
    public function anAnswerWaitsForADeliveryBeingSavedElsewhere(): void
    {
        $service = $this->shipmentService();
        $id = $service->ship($this->pickedOrder(), null)->id;
        $holder = $this->deliveringElsewhere($id);

        $shipment = $service->sync($id);
        $holder->connection()->reap_async_query();

        self::assertSame(ShipmentStatus::Delivered, $shipment->status);
        self::assertNull($shipment->nextSyncAt);
    }

    #[Test]
    public function nothingIsDatedBeforeTheShipmentExists(): void
    {
        $orderId = $this->pickedOrder();
        // The carrier registered the parcel, but saving the shipment failed at the time.
        $this->carrier()->createShipment(new ShipmentRequest(
            $this->orders->get($orderId)->order->number,
            'Sample Customer',
            new Address('1 Example Street', null, null, null, null, null),
            1,
        ));
        $this->clock->advance('+3 days');
        $service = $this->shipmentService();
        $shipment = $service->sync($service->ship($orderId, null)->id);

        self::assertEquals($shipment->createdAt, $shipment->deliveredAt);
        foreach ($service->forOrder($orderId)->events ?? [] as $event) {
            self::assertEquals($shipment->createdAt, $event->occurredAt);
        }
        self::assertSame(4, $this->rows('shipment_events'));
    }

    #[Test]
    public function anOrderCanOnlyBeMarkedShippedInsideATransaction(): void
    {
        $id = $this->pickedOrder();

        try {
            $this->orders->markShipped($id, $this->clock->now());
            self::fail('There is no transaction.');
        } catch (LogicException) {
            self::assertSame(OrderStatus::Picked, $this->orderStatus($id));
        }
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

    /** Another connection marks the shipment delivered and commits a second from now. */
    private function deliveringElsewhere(int $id): Database
    {
        $holder = $this->holding(
            "UPDATE shipments SET status = 'delivered', delivered_at = '2026-01-15 12:00:00', next_sync_at = NULL
              WHERE id = " . $id
        );
        $this->commitLater($holder);

        return $holder;
    }

    private function event(ShipmentStatus $status, string $at): TrackingEvent
    {
        return new TrackingEvent($status, $status->label(), new DateTimeImmutable($at, new DateTimeZone('UTC')));
    }

    /**
     * @param list<string> $numbers tracking numbers whose reading fails in an unforeseen way
     * @return Closure(string): ?TrackingReport
     */
    private static function breaking(array $numbers): Closure
    {
        return static fn (string $number): ?TrackingReport => in_array($number, $numbers, true)
            ? throw new RuntimeException('Unexpected answer.')
            : null;
    }

    private function scriptedCarrier(): ScriptedCarrier
    {
        return new ScriptedCarrier($this->carrier());
    }

    private function find(int $id): Shipment
    {
        $row = $this->db->fetchOne('SELECT order_id FROM shipments WHERE id = ?', [$id]);

        return $this->shipmentService()->forOrder((int) ($row['order_id'] ?? 0))->shipment
            ?? throw new RuntimeException('No shipment.');
    }
}
