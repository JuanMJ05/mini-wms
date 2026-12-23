<?php

declare(strict_types=1);

namespace MiniWms\Repository;

use DateTimeImmutable;
use DateTimeZone;
use MiniWms\Core\Database;
use MiniWms\Dto\Shipment;
use MiniWms\Dto\TrackingEvent;
use MiniWms\Enum\ShipmentStatus;

final class ShipmentRepository
{
    private const SELECT = 'SELECT s.id, s.order_id, o.number AS order_number, o.customer_id, o.customer_name,
            s.carrier, s.tracking_number, s.status, s.created_at, s.delivered_at, s.last_synced_at,
            s.sync_attempts, s.next_sync_at, s.last_error
        FROM shipments s
        JOIN orders o ON o.id = s.order_id';

    public function __construct(private readonly Database $db)
    {
    }

    /** A new shipment is due for its first sync at once. */
    public function create(int $orderId, string $carrier, string $trackingNumber, DateTimeImmutable $at): int
    {
        $now = $at->format('Y-m-d H:i:s');
        $this->db->execute(
            'INSERT INTO shipments (order_id, carrier, tracking_number, status, created_at, next_sync_at)
             VALUES (?, ?, ?, ?, ?, ?)',
            [$orderId, $carrier, $trackingNumber, ShipmentStatus::LabelCreated->value, $now, $now],
        );

        return $this->db->lastInsertId();
    }

    public function findById(int $id): ?Shipment
    {
        $row = $this->db->fetchOne(self::SELECT . ' WHERE s.id = ?', [$id]);

        return $row === null ? null : $this->hydrate($row);
    }

    public function findByOrderId(int $orderId): ?Shipment
    {
        $row = $this->db->fetchOne(self::SELECT . ' WHERE s.order_id = ?', [$orderId]);

        return $row === null ? null : $this->hydrate($row);
    }

    /** Locks the shipment until the transaction ends. */
    public function lock(int $id): void
    {
        $this->db->fetchOne('SELECT id FROM shipments WHERE id = ? FOR UPDATE', [$id]);
    }

    /** @return list<int> the shipments to sync at $now, the longest waiting first */
    public function dueIds(DateTimeImmutable $now, int $limit): array
    {
        $rows = $this->db->fetchAll(
            'SELECT id FROM shipments WHERE next_sync_at <= ? ORDER BY next_sync_at, id LIMIT ?',
            [$now->format('Y-m-d H:i:s'), $limit],
        );

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    public function recordSync(
        int $id,
        ShipmentStatus $status,
        ?DateTimeImmutable $deliveredAt,
        DateTimeImmutable $syncedAt,
        ?DateTimeImmutable $nextSyncAt,
    ): void {
        $this->db->execute(
            'UPDATE shipments SET status = ?, delivered_at = ?, last_synced_at = ?, sync_attempts = 0,
                next_sync_at = ?, last_error = NULL
              WHERE id = ?',
            [
                $status->value,
                $deliveredAt?->format('Y-m-d H:i:s'),
                $syncedAt->format('Y-m-d H:i:s'),
                $nextSyncAt?->format('Y-m-d H:i:s'),
                $id,
            ],
        );
    }

    public function recordFailure(int $id, int $attempts, ?DateTimeImmutable $nextSyncAt, string $error): void
    {
        $this->db->execute(
            'UPDATE shipments SET sync_attempts = ?, next_sync_at = ?, last_error = ? WHERE id = ?',
            [$attempts, $nextSyncAt?->format('Y-m-d H:i:s'), $error, $id],
        );
    }

    /** An event stored before is left as it is. */
    public function addEvent(int $shipmentId, TrackingEvent $event): void
    {
        $this->db->execute(
            'INSERT INTO shipment_events (shipment_id, status, description, occurred_at) VALUES (?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE shipment_id = shipment_id',
            [$shipmentId, $event->status->value, $event->description, $event->occurredAt->format('Y-m-d H:i:s')],
        );
    }

    /** @return list<TrackingEvent> oldest first */
    public function events(int $shipmentId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT status, description, occurred_at FROM shipment_events
              WHERE shipment_id = ? ORDER BY occurred_at, id',
            [$shipmentId],
        );

        return array_map(static fn (array $row): TrackingEvent => new TrackingEvent(
            ShipmentStatus::from((string) $row['status']),
            (string) $row['description'],
            new DateTimeImmutable((string) $row['occurred_at'], new DateTimeZone('UTC')),
        ), $rows);
    }

    /** @return list<Shipment> newest first, oldest first when going backward */
    public function page(
        ?ShipmentStatus $status,
        ?int $cursor,
        bool $backward,
        int $limit,
        bool $needingAttention = false,
    ): array {
        $conditions = $needingAttention ? ['s.delivered_at IS NULL AND s.next_sync_at IS NULL'] : [];
        $params = [];
        if ($status !== null) {
            $conditions[] = 's.status = ?';
            $params[] = $status->value;
        }
        if ($cursor !== null) {
            $conditions[] = $backward ? 's.id > ?' : 's.id < ?';
            $params[] = $cursor;
        }
        $sql = self::SELECT
            . ($conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions))
            . ' ORDER BY s.id ' . ($backward ? 'ASC' : 'DESC') . ' LIMIT ?';

        return array_map($this->hydrate(...), $this->db->fetchAll($sql, [...$params, $limit]));
    }

    /** @return list<Shipment> not delivered yet, oldest first */
    public function pending(int $limit): array
    {
        $rows = $this->db->fetchAll(self::SELECT . ' WHERE s.delivered_at IS NULL ORDER BY s.id LIMIT ?', [$limit]);

        return array_map($this->hydrate(...), $rows);
    }

    public function countPending(): int
    {
        $row = $this->db->fetchOne('SELECT COUNT(*) AS total FROM shipments WHERE delivered_at IS NULL');

        return (int) ($row['total'] ?? 0);
    }

    /** Not delivered and no longer synced automatically, as in Shipment::needsAttention(). */
    public function countNeedingAttention(): int
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS total FROM shipments WHERE delivered_at IS NULL AND next_sync_at IS NULL'
        );

        return (int) ($row['total'] ?? 0);
    }

    /** @param array<string, int|float|string|null> $row */
    private function hydrate(array $row): Shipment
    {
        $utc = new DateTimeZone('UTC');
        $time = static fn (string $column): ?DateTimeImmutable => $row[$column] === null
            ? null
            : new DateTimeImmutable((string) $row[$column], $utc);

        return new Shipment(
            (int) $row['id'],
            (int) $row['order_id'],
            (string) $row['order_number'],
            (int) $row['customer_id'],
            (string) $row['customer_name'],
            (string) $row['carrier'],
            (string) $row['tracking_number'],
            ShipmentStatus::from((string) $row['status']),
            new DateTimeImmutable((string) $row['created_at'], $utc),
            $time('delivered_at'),
            $time('last_synced_at'),
            (int) $row['sync_attempts'],
            $time('next_sync_at'),
            $row['last_error'] === null ? null : (string) $row['last_error'],
        );
    }
}
