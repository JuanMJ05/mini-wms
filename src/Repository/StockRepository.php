<?php

declare(strict_types=1);

namespace MiniWms\Repository;

use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use MiniWms\Core\Database;
use MiniWms\Dto\LocationStock;
use MiniWms\Dto\MovementRecord;
use MiniWms\Dto\ProductStock;
use MiniWms\Dto\StockLevel;
use MiniWms\Enum\MovementType;

final class StockRepository
{
    private const SELECT_TOTALS = 'SELECT ' . ProductRepository::COLUMNS . ',
            COALESCE(SUM(s.on_hand), 0) AS on_hand, COALESCE(SUM(s.reserved), 0) AS reserved
        FROM products p
        LEFT JOIN stock s ON s.product_id = p.id';

    private const IS_LOW = 'p.is_active = 1 AND p.low_stock_threshold > 0';

    private const LOW_TOTAL = 'COALESCE(SUM(s.on_hand - s.reserved), 0) <= p.low_stock_threshold';

    public function __construct(private readonly Database $db)
    {
    }

    /** Inserts a zero balance when missing. A concurrent insert of the same row is not an error. */
    public function ensureLevel(int $productId, int $locationId): void
    {
        $this->db->execute(
            'INSERT INTO stock (product_id, location_id) VALUES (?, ?) ON DUPLICATE KEY UPDATE product_id = product_id',
            [$productId, $locationId],
        );
    }

    /** Null when there is no row. A row that exists stays locked until the transaction ends. */
    public function lockLevel(int $productId, int $locationId): ?StockLevel
    {
        $row = $this->db->fetchOne(
            'SELECT on_hand, reserved FROM stock WHERE product_id = ? AND location_id = ? FOR UPDATE',
            [$productId, $locationId],
        );

        return $row === null
            ? null
            : new StockLevel($productId, $locationId, (int) $row['on_hand'], (int) $row['reserved']);
    }

    /**
     * Only the stock rows are locked: locking the locations too would deadlock with a receipt, which
     * locks its location first.
     *
     * @param list<int> $productIds
     * @return list<StockLevel> by product id, then location id, all locked until the transaction ends
     */
    public function lockLevelsForProducts(array $productIds): array
    {
        if ($productIds === []) {
            return [];
        }
        // The primary key is (product_id, location_id), so the rows are locked in that order.
        $rows = $this->db->fetchAll(
            'SELECT product_id, location_id, on_hand, reserved FROM stock FORCE INDEX (PRIMARY)
              WHERE product_id IN (' . implode(', ', array_fill(0, count($productIds), '?')) . ')
              ORDER BY product_id, location_id FOR UPDATE',
            $productIds,
        );

        return array_map(static fn (array $row): StockLevel => new StockLevel(
            (int) $row['product_id'],
            (int) $row['location_id'],
            (int) $row['on_hand'],
            (int) $row['reserved'],
        ), $rows);
    }

    public function saveLevel(StockLevel $level): void
    {
        $matched = $this->db->execute(
            'UPDATE stock SET on_hand = ?, reserved = ? WHERE product_id = ? AND location_id = ?',
            [$level->onHand, $level->reserved, $level->productId, $level->locationId],
        );
        if ($matched === 0) {
            throw new LogicException('There is no stock row to update.');
        }
    }

    public function addMovement(
        MovementType $type,
        int $productId,
        int $locationId,
        int $onHandDelta,
        int $reservedDelta,
        ?int $counterLocationId,
        ?string $reason,
        ?int $userId,
        DateTimeImmutable $createdAt,
        ?int $orderId = null,
    ): void {
        $this->db->execute(
            'INSERT INTO stock_movements
                (product_id, location_id, type, on_hand_delta, reserved_delta, counter_location_id, reason, user_id,
                 created_at, order_id)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $productId,
                $locationId,
                $type->value,
                $onHandDelta,
                $reservedDelta,
                $counterLocationId,
                $reason,
                $userId,
                $createdAt->format('Y-m-d H:i:s'),
                $orderId,
            ],
        );
    }

    /**
     * Units added and removed per day. Transfers are left out because their two rows cancel out.
     *
     * @return array<string, array{int, int}> by day (Y-m-d), units in and units out; quiet days are absent
     */
    public function dailyInOut(DateTimeImmutable $from, DateTimeImmutable $until): array
    {
        $rows = $this->db->fetchAll(
            "SELECT DATE(created_at) AS day,
                    COALESCE(SUM(CASE WHEN on_hand_delta > 0 THEN on_hand_delta END), 0) AS units_in,
                    COALESCE(-SUM(CASE WHEN on_hand_delta < 0 THEN on_hand_delta END), 0) AS units_out
               FROM stock_movements
              WHERE created_at >= ? AND created_at < ? AND type <> 'transfer'
              GROUP BY DATE(created_at)",
            [$from->format('Y-m-d H:i:s'), $until->format('Y-m-d H:i:s')],
        );

        $days = [];
        foreach ($rows as $row) {
            $days[(string) $row['day']] = [(int) $row['units_in'], (int) $row['units_out']];
        }

        return $days;
    }

    /**
     * Changes in the units on hand of a product before $until, with everything before $from added
     * up into one opening figure.
     *
     * @return array{int, array<string, int>} units on hand at $from, then the net change per day
     *     (Y-m-d); quiet days are absent
     */
    public function onHandChanges(int $productId, DateTimeImmutable $from, DateTimeImmutable $until): array
    {
        // The opening figure comes back as the row without a day.
        $rows = $this->db->fetchAll(
            'SELECT CASE WHEN created_at >= ? THEN DATE(created_at) END AS day, SUM(on_hand_delta) AS net
               FROM stock_movements
              WHERE product_id = ? AND created_at < ?
              GROUP BY day',
            [$from->format('Y-m-d H:i:s'), $productId, $until->format('Y-m-d H:i:s')],
        );

        $opening = 0;
        $days = [];
        foreach ($rows as $row) {
            if ($row['day'] === null) {
                $opening = (int) $row['net'];
            } else {
                $days[(string) $row['day']] = (int) $row['net'];
            }
        }

        return [$opening, $days];
    }

    public function hasMovements(int $productId): bool
    {
        $sql = 'SELECT 1 FROM stock_movements WHERE product_id = ? LIMIT 1';

        return $this->db->fetchOne($sql, [$productId]) !== null;
    }

    public function hasStockAt(int $locationId): bool
    {
        $sql = 'SELECT 1 FROM stock WHERE location_id = ? AND on_hand > 0 LIMIT 1';

        return $this->db->fetchOne($sql, [$locationId]) !== null;
    }

    /**
     * @return list<ProductStock> by sku, descending when going backward
     */
    public function overview(string $search, bool $lowOnly, ?string $cursor, bool $backward, int $limit): array
    {
        [$conditions, $params] = ProductRepository::listConditions($search, $cursor, $backward);
        if ($lowOnly) {
            $conditions[] = self::IS_LOW;
        }

        // Grouping by the unique sku lets the server walk its index and stop at the limit.
        $sql = self::SELECT_TOTALS
            . ($conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions))
            . ' GROUP BY p.sku'
            . ($lowOnly ? ' HAVING ' . self::LOW_TOTAL : '')
            . ' ORDER BY p.sku ' . ($backward ? 'DESC' : 'ASC') . ' LIMIT ?';

        return $this->fetchProductStock($sql, [...$params, $limit]);
    }

    /** @return list<ProductStock> */
    public function lowStock(int $limit): array
    {
        return $this->overview('', true, null, false, $limit);
    }

    public function countLowStock(): int
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS total FROM (
                SELECT p.sku, p.low_stock_threshold FROM products p
                LEFT JOIN stock s ON s.product_id = p.id
                WHERE ' . self::IS_LOW . '
                GROUP BY p.sku
                HAVING ' . self::LOW_TOTAL . '
            ) AS low_products'
        );

        return (int) ($row['total'] ?? 0);
    }

    /** @return list<LocationStock> */
    public function levelsForProduct(int $productId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT ' . LocationRepository::COLUMNS . ', s.on_hand, s.reserved
               FROM stock s
               JOIN locations l ON l.id = s.location_id
              WHERE s.product_id = ? AND (s.on_hand > 0 OR s.reserved > 0)
              ORDER BY l.code',
            [$productId],
        );

        return array_map(static fn (array $row): LocationStock => new LocationStock(
            LocationRepository::hydrate($row),
            (int) $row['on_hand'],
            (int) $row['reserved'],
        ), $rows);
    }

    /** @return list<ProductStock> */
    public function levelsForLocation(int $locationId): array
    {
        return $this->fetchProductStock(
            'SELECT ' . ProductRepository::COLUMNS . ', s.on_hand, s.reserved
               FROM stock s
               JOIN products p ON p.id = s.product_id
              WHERE s.location_id = ? AND (s.on_hand > 0 OR s.reserved > 0)
              ORDER BY p.sku',
            [$locationId],
        );
    }

    /**
     * @return list<MovementRecord> newest first, oldest first when going backward
     */
    public function movements(
        ?int $productId,
        ?int $locationId,
        ?MovementType $type,
        ?int $cursor,
        bool $backward,
        int $limit,
    ): array {
        $conditions = [];
        $params = [];
        if ($productId !== null) {
            $conditions[] = 'm.product_id = ?';
            $params[] = $productId;
        }
        if ($locationId !== null) {
            $conditions[] = 'm.location_id = ?';
            $params[] = $locationId;
        }
        if ($type !== null) {
            $conditions[] = 'm.type = ?';
            $params[] = $type->value;
        }
        if ($cursor !== null) {
            $conditions[] = $backward ? 'm.id > ?' : 'm.id < ?';
            $params[] = $cursor;
        }

        // STRAIGHT_JOIN keeps the ledger first, so rows come out of its index already in order.
        $rows = $this->db->fetchAll(
            'SELECT STRAIGHT_JOIN m.id, m.type, m.product_id, p.sku, p.name AS product_name, m.location_id,
                    l.code AS location_code, c.code AS counter_code, m.on_hand_delta, m.reserved_delta,
                    m.order_id, m.reason, u.name AS user_name, m.created_at
               FROM stock_movements m
               JOIN products p ON p.id = m.product_id
               JOIN locations l ON l.id = m.location_id
               LEFT JOIN locations c ON c.id = m.counter_location_id
               LEFT JOIN users u ON u.id = m.user_id'
            . ($conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions))
            . ' ORDER BY m.id ' . ($backward ? 'ASC' : 'DESC') . ' LIMIT ?',
            [...$params, $limit],
        );

        return array_map($this->hydrateMovement(...), $rows);
    }

    /**
     * @param list<int|string> $params
     * @return list<ProductStock>
     */
    private function fetchProductStock(string $sql, array $params): array
    {
        return array_map(static fn (array $row): ProductStock => new ProductStock(
            ProductRepository::hydrate($row),
            (int) $row['on_hand'],
            (int) $row['reserved'],
        ), $this->db->fetchAll($sql, $params));
    }

    /** @param array<string, int|float|string|null> $row */
    private function hydrateMovement(array $row): MovementRecord
    {
        return new MovementRecord(
            (int) $row['id'],
            MovementType::from((string) $row['type']),
            (int) $row['product_id'],
            (string) $row['sku'],
            (string) $row['product_name'],
            (int) $row['location_id'],
            (string) $row['location_code'],
            $row['counter_code'] === null ? null : (string) $row['counter_code'],
            (int) $row['on_hand_delta'],
            (int) $row['reserved_delta'],
            $row['order_id'] === null ? null : (int) $row['order_id'],
            $row['reason'] === null ? null : (string) $row['reason'],
            $row['user_name'] === null ? null : (string) $row['user_name'],
            new DateTimeImmutable((string) $row['created_at'], new DateTimeZone('UTC')),
        );
    }
}
