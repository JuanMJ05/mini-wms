<?php

declare(strict_types=1);

namespace MiniWms\Tests\Support;

use Closure;
use MiniWms\Carrier\CarrierInterface;
use MiniWms\Dto\ShipmentRequest;
use MiniWms\Dto\TrackingReport;

/** Another carrier with hooks: onTrack can answer instead of it, and null lets it answer. */
final class ScriptedCarrier implements CarrierInterface
{
    /** @var (Closure(): void)|null */
    public ?Closure $onCreate = null;

    /** @var (Closure(string): ?TrackingReport)|null */
    public ?Closure $onTrack = null;

    public function __construct(private readonly CarrierInterface $inner)
    {
    }

    public function code(): string
    {
        return $this->inner->code();
    }

    public function createShipment(ShipmentRequest $request): string
    {
        if ($this->onCreate !== null) {
            ($this->onCreate)();
        }

        return $this->inner->createShipment($request);
    }

    public function track(string $trackingNumber): TrackingReport
    {
        return ($this->onTrack === null ? null : ($this->onTrack)($trackingNumber))
            ?? $this->inner->track($trackingNumber);
    }
}
