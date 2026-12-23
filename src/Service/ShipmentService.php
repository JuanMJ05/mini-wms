<?php

declare(strict_types=1);

namespace MiniWms\Service;

use DateTimeImmutable;
use LogicException;
use MiniWms\Carrier\CarrierInterface;
use MiniWms\Core\Clock;
use MiniWms\Core\Database;
use MiniWms\Core\Logger;
use MiniWms\Dto\OrderLine;
use MiniWms\Dto\Page;
use MiniWms\Dto\Shipment;
use MiniWms\Dto\ShipmentDetails;
use MiniWms\Dto\ShipmentRequest;
use MiniWms\Dto\SyncReport;
use MiniWms\Dto\TrackingReport;
use MiniWms\Enum\OrderStatus;
use MiniWms\Enum\ShipmentStatus;
use MiniWms\Exception\CarrierRejectedException;
use MiniWms\Exception\CarrierUnavailableException;
use MiniWms\Exception\NotFoundException;
use MiniWms\Exception\ValidationException;
use MiniWms\Repository\OrderRepository;
use MiniWms\Repository\ShipmentRepository;
use Throwable;

final class ShipmentService
{
    public const PAGE_SIZE = 25;

    /** Failed syncs in a row after which a shipment is left for a person to look at. */
    public const MAX_ATTEMPTS = 10;

    /** Below the 10 minutes between two cron runs, so every run picks the shipment up again. */
    private const SYNC_MINUTES = 5;

    private const MAX_RETRY_MINUTES = 360;

    private const NOT_PICKED = 'Only picked orders can be shipped.';

    public function __construct(
        private readonly Database $db,
        private readonly ShipmentRepository $shipments,
        private readonly OrderRepository $orders,
        private readonly OrderService $orderService,
        private readonly CarrierInterface $carrier,
        private readonly Clock $clock,
        private readonly Logger $logger,
    ) {
    }

    /**
     * Ships a picked order. An order that already has a shipment gets that one back.
     *
     * The carrier is called first and outside any transaction, so a slow carrier never holds a
     * lock. Nothing is saved when the call fails. If saving fails after the carrier answered,
     * shipping again sends the same order number and gets the same tracking number, not a second
     * label. The transaction then locks the order, so of two simultaneous calls the second finds
     * the shipment of the first; the unique key on order_id backs that up.
     *
     * @throws ValidationException when the order is not picked
     * @throws CarrierUnavailableException
     * @throws CarrierRejectedException
     */
    public function ship(int $orderId, ?int $userId): Shipment
    {
        $order = $this->orders->findById($orderId) ?? throw new NotFoundException('Order not found.');
        $existing = $this->shipments->findByOrderId($orderId);
        if ($existing !== null) {
            return $existing;
        }
        if (!$order->status->canTransitionTo(OrderStatus::Shipped)) {
            throw new ValidationException(['status' => self::NOT_PICKED]);
        }

        $trackingNumber = $this->carrier->createShipment(new ShipmentRequest(
            $order->number,
            $order->customerName,
            $order->shippingAddress,
            array_sum(array_map(static fn (OrderLine $line): int => $line->quantity, $this->orders->lines($orderId))),
        ));

        $this->db->retryOnDeadlock(fn () => $this->db->transaction(
            function () use ($orderId, $userId, $trackingNumber): void {
                $status = $this->orders->lockStatus($orderId) ?? throw new NotFoundException('Order not found.');
                if ($this->shipments->findByOrderId($orderId) !== null) {
                    return;
                }
                if (!$status->canTransitionTo(OrderStatus::Shipped)) {
                    throw new ValidationException(['status' => self::NOT_PICKED]);
                }

                $now = $this->clock->now();
                $id = $this->shipments->create($orderId, $this->carrier->code(), $trackingNumber, $now);
                $this->orderService->markShipped($orderId, $now);
                $this->logger->info('Shipment created', ['order' => $orderId, 'shipment' => $id, 'user' => $userId]);
            },
        ));

        return $this->shipments->findByOrderId($orderId)
            ?? throw new LogicException('A shipped order has no shipment.');
    }

    /**
     * Reads the tracking from the carrier and stores what is new. A carrier failure is not thrown:
     * it is recorded on the returned shipment (lastError) together with the time of the next try.
     */
    public function sync(int $shipmentId): Shipment
    {
        $shipment = $this->find($shipmentId);

        try {
            $report = $this->carrier->track($shipment->trackingNumber);
        } catch (CarrierUnavailableException) {
            $this->recordFailure($shipmentId, 'The carrier was unavailable.', true);

            return $this->find($shipmentId);
        } catch (CarrierRejectedException) {
            $this->recordFailure($shipmentId, 'The carrier rejected the tracking number.', false);

            return $this->find($shipmentId);
        }

        $this->recordReport($shipmentId, $report);

        return $this->find($shipmentId);
    }

    /** Syncs the due shipments one at a time. One that fails does not stop the others. */
    public function syncDue(int $limit): SyncReport
    {
        $synced = 0;
        $delivered = 0;
        $failed = 0;
        foreach ($this->shipments->dueIds($this->clock->now(), $limit) as $id) {
            try {
                $shipment = $this->sync($id);
            } catch (Throwable $e) {
                // Class and code only: driver messages can quote row values.
                $this->logger->error('Tracking sync failed', [
                    'shipment' => $id,
                    'class' => $e::class,
                    'code' => (int) $e->getCode(),
                ]);
                $failed++;
                continue;
            }

            if ($shipment->lastError !== null) {
                $failed++;
                continue;
            }
            $synced++;
            $delivered += $shipment->status === ShipmentStatus::Delivered ? 1 : 0;
        }

        return new SyncReport($synced, $delivered, $failed);
    }

    public function forOrder(int $orderId): ?ShipmentDetails
    {
        $shipment = $this->shipments->findByOrderId($orderId);

        return $shipment === null ? null : new ShipmentDetails($shipment, $this->shipments->events($shipment->id));
    }

    /** @return list<Shipment> not delivered yet, oldest first */
    public function pending(int $limit): array
    {
        return $this->shipments->pending(max(0, $limit));
    }

    public function countPending(): int
    {
        return $this->shipments->countPending();
    }

    /** @return Page<Shipment> newest first */
    public function list(?ShipmentStatus $status, ?string $after, ?string $before): Page
    {
        return Page::keyset(
            $this->cursor($after),
            $this->cursor($before),
            self::PAGE_SIZE,
            fn (?string $cursor, bool $backward, int $limit): array => $this->shipments->page(
                $status,
                $cursor === null ? null : (int) $cursor,
                $backward,
                $limit,
            ),
            static fn (Shipment $shipment): string => (string) $shipment->id,
        );
    }

    private function find(int $id): Shipment
    {
        return $this->shipments->findById($id) ?? throw new NotFoundException('Shipment not found.');
    }

    private function recordReport(int $id, TrackingReport $report): void
    {
        $this->db->retryOnDeadlock(fn () => $this->db->transaction(function () use ($id, $report): void {
            $this->shipments->lock($id);
            $shipment = $this->find($id);
            $now = $this->clock->now();

            $deliveredAt = $shipment->deliveredAt;
            foreach ($report->events as $event) {
                $this->shipments->addEvent($id, $event);
                if ($event->status === ShipmentStatus::Delivered) {
                    $deliveredAt ??= $event->occurredAt;
                }
            }
            if ($report->status === ShipmentStatus::Delivered) {
                $deliveredAt ??= $now;
            }

            // Delivered is final, whatever a slower, older answer says.
            $this->shipments->recordSync(
                $id,
                $deliveredAt === null ? $report->status : ShipmentStatus::Delivered,
                $deliveredAt,
                $now,
                $deliveredAt === null ? $this->minutesAfter($now, self::SYNC_MINUTES) : null,
            );
        }));
    }

    /**
     * The wait doubles with each failure, up to six hours. After MAX_ATTEMPTS, or at once when
     * trying again is pointless, nothing more is scheduled; an admin can still sync by hand.
     */
    private function recordFailure(int $id, string $error, bool $canRetry): void
    {
        $this->db->retryOnDeadlock(fn () => $this->db->transaction(function () use ($id, $error, $canRetry): void {
            $this->shipments->lock($id);
            $shipment = $this->find($id);
            $attempts = min($shipment->syncAttempts + 1, self::MAX_ATTEMPTS);
            $giveUp = !$canRetry || $attempts >= self::MAX_ATTEMPTS || $shipment->deliveredAt !== null;
            $minutes = min(self::MAX_RETRY_MINUTES, self::SYNC_MINUTES * 2 ** ($attempts - 1));

            $this->shipments->recordFailure(
                $id,
                $attempts,
                $giveUp ? null : $this->minutesAfter($this->clock->now(), $minutes),
                $error,
            );
            $this->logger->warning('Tracking sync failed', ['shipment' => $id, 'attempts' => $attempts]);
        }));
    }

    private function minutesAfter(DateTimeImmutable $time, int $minutes): DateTimeImmutable
    {
        return $time->modify('+' . $minutes . ' minutes');
    }

    private function cursor(?string $cursor): ?string
    {
        return $cursor !== null && preg_match('/^\d{1,18}$/D', $cursor) === 1 ? $cursor : null;
    }
}
