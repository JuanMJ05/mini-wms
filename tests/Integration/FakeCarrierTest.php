<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use MiniWms\Dto\Address;
use MiniWms\Dto\ShipmentRequest;
use MiniWms\Dto\TrackingEvent;
use MiniWms\Enum\ShipmentStatus;
use MiniWms\Exception\CarrierRejectedException;
use MiniWms\Exception\CarrierUnavailableException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

final class FakeCarrierTest extends ShipmentTestCase
{
    #[Test]
    public function theSameReferenceGivesTheSameParcel(): void
    {
        $carrier = $this->carrier();

        $first = $carrier->createShipment($this->request('SO-000001'));
        $this->clock->advance('+5 hours');

        self::assertSame($first, $carrier->createShipment($this->request('SO-000001')));
        self::assertNotSame($first, $carrier->createShipment($this->request('SO-000002')));
        self::assertMatchesRegularExpression('/^SIM[0-9A-F]{12}$/D', $first);
        self::assertSame(2, $this->rows('carrier_parcels'));
        // The time of the first call still counts.
        self::assertSame(ShipmentStatus::InTransit, $carrier->track($first)->status);
    }

    /** @return array<string, array{string, ShipmentStatus, int}> */
    public static function stages(): array
    {
        return [
            'at once' => ['+0 seconds', ShipmentStatus::LabelCreated, 1],
            'just before pick up' => ['+4 hours -1 second', ShipmentStatus::LabelCreated, 1],
            'on its way' => ['+4 hours', ShipmentStatus::InTransit, 2],
            'last day' => ['+44 hours', ShipmentStatus::OutForDelivery, 3],
            'arrived' => ['+48 hours', ShipmentStatus::Delivered, 4],
            'long after' => ['+30 days', ShipmentStatus::Delivered, 4],
        ];
    }

    #[Test]
    #[DataProvider('stages')]
    public function aParcelMovesOnWithTheClock(string $later, ShipmentStatus $status, int $events): void
    {
        $carrier = $this->carrier();
        $number = $carrier->createShipment($this->request('SO-000001'));
        $this->clock->advance($later);

        $report = $carrier->track($number);

        self::assertSame($status, $report->status);
        self::assertCount($events, $report->events);
        self::assertSame(
            '2026-01-15 12:00:00',
            $report->events[0]->occurredAt->format('Y-m-d H:i:s'),
        );
        self::assertSame(
            array_slice(ShipmentStatus::cases(), 0, $events),
            array_map(static fn (TrackingEvent $e): ShipmentStatus => $e->status, $report->events),
        );
    }

    #[Test]
    public function failsOnlyWhileItIsDown(): void
    {
        $down = true;
        $carrier = $this->carrier(function () use (&$down): bool {
            return $down;
        });

        try {
            $carrier->createShipment($this->request('SO-000001'));
            self::fail('The carrier should be down.');
        } catch (CarrierUnavailableException) {
            self::assertSame(0, $this->rows('carrier_parcels'));
        }

        $down = false;
        $number = $carrier->createShipment($this->request('SO-000001'));
        $down = true;
        $this->expectException(CarrierUnavailableException::class);
        $carrier->track($number);
    }

    #[Test]
    public function rejectsAnUnknownTrackingNumber(): void
    {
        $this->expectException(CarrierRejectedException::class);

        $this->carrier()->track('SIM000000000000');
    }

    #[Test]
    public function rejectsAnEmptyAddress(): void
    {
        $this->expectException(CarrierRejectedException::class);

        $this->carrier()->createShipment(new ShipmentRequest(
            'SO-000001',
            'Sample Recipient',
            new Address(null, null, null, null, null, null),
            2,
        ));
    }

    private function request(string $reference): ShipmentRequest
    {
        $address = new Address('1 Example Street', null, null, null, null, null);

        return new ShipmentRequest($reference, 'Sample Recipient', $address, 2);
    }
}
