<?php

declare(strict_types=1);

namespace MiniWms\Carrier;

use MiniWms\Dto\ShipmentRequest;
use MiniWms\Dto\TrackingReport;
use MiniWms\Exception\CarrierRejectedException;
use MiniWms\Exception\CarrierUnavailableException;

interface CarrierInterface
{
    /** The short name stored with each shipment. */
    public function code(): string;

    /**
     * Idempotent: a repeated reference returns the tracking number of the first call.
     *
     * @return string the tracking number
     * @throws CarrierUnavailableException
     * @throws CarrierRejectedException
     */
    public function createShipment(ShipmentRequest $request): string;

    /**
     * @throws CarrierUnavailableException
     * @throws CarrierRejectedException
     */
    public function track(string $trackingNumber): TrackingReport;
}
