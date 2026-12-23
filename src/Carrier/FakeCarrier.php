<?php

declare(strict_types=1);

namespace MiniWms\Carrier;

use Closure;
use MiniWms\Core\Clock;
use MiniWms\Dto\ShipmentRequest;
use MiniWms\Dto\TrackingEvent;
use MiniWms\Dto\TrackingReport;
use MiniWms\Enum\ShipmentStatus;
use MiniWms\Exception\CarrierRejectedException;
use MiniWms\Exception\CarrierUnavailableException;
use MiniWms\Repository\CarrierParcelRepository;

/**
 * A simulated carrier: nothing is sent and no network is used. The tracking number comes from the
 * reference, and a parcel moves on as time passes since it was registered.
 */
final class FakeCarrier implements CarrierInterface
{
    /** Hours after registration at which each stage is reached. */
    private const STAGES = [
        [0, ShipmentStatus::LabelCreated, 'Shipping label created'],
        [4, ShipmentStatus::InTransit, 'Parcel on its way'],
        [44, ShipmentStatus::OutForDelivery, 'Out for delivery'],
        [48, ShipmentStatus::Delivered, 'Parcel delivered'],
    ];

    /**
     * @param (Closure(string): bool)|null $isDown simulates an outage: gets the reference or the
     *     tracking number of a call, and the call fails when it returns true
     */
    public function __construct(
        private readonly CarrierParcelRepository $parcels,
        private readonly Clock $clock,
        private readonly ?Closure $isDown = null,
    ) {
    }

    public function code(): string
    {
        return 'simulated';
    }

    public function createShipment(ShipmentRequest $request): string
    {
        $this->answer($request->reference);
        if ($request->recipientName === '' || $request->units < 1) {
            throw new CarrierRejectedException('A shipment needs a recipient and at least one unit.');
        }
        if ($request->address->isEmpty()) {
            throw new CarrierRejectedException('The order has no shipping address.');
        }

        $trackingNumber = 'SIM' . strtoupper(substr(hash('sha256', $request->reference), 0, 12));
        $this->parcels->register($trackingNumber, $this->clock->now());

        return $trackingNumber;
    }

    public function track(string $trackingNumber): TrackingReport
    {
        $this->answer($trackingNumber);
        $registeredAt = $this->parcels->registeredAt($trackingNumber)
            ?? throw new CarrierRejectedException('Unknown tracking number.');

        $now = $this->clock->now();
        $status = ShipmentStatus::LabelCreated;
        $events = [];
        foreach (self::STAGES as [$hours, $stage, $description]) {
            $at = $registeredAt->modify('+' . $hours . ' hours');
            if ($at > $now) {
                break;
            }
            $status = $stage;
            $events[] = new TrackingEvent($stage, $description, $at);
        }

        return new TrackingReport($status, $events);
    }

    private function answer(string $subject): void
    {
        if ($this->isDown !== null && ($this->isDown)($subject)) {
            throw new CarrierUnavailableException('The simulated carrier is down.');
        }
    }
}
