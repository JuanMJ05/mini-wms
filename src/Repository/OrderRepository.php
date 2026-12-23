<?php

declare(strict_types=1);

namespace MiniWms\Repository;

use DateTimeImmutable;
use DateTimeZone;
use MiniWms\Core\Database;
use MiniWms\Dto\Address;
use MiniWms\Dto\NewOrderLine;
use MiniWms\Dto\Order;
use MiniWms\Dto\OrderAllocation;
use MiniWms\Dto\OrderLine;
use MiniWms\Enum\OrderSource;
use MiniWms\Enum\OrderStatus;

final class OrderRepository
{
    private const SELECT = 'SELECT o.id, o.number, o.customer_id, o.customer_name, o.status, o.source, o.external_id,
            o.ship_line1, o.ship_line2, o.ship_city, o.ship_region, o.ship_postal_code, o.ship_country,
            o.total_cents, o.note, o.created_by, u.name AS created_by_name, o.created_at, o.updated_at,
            o.reserved_at, o.picked_at, o.shipped_at
        FROM orders o
        LEFT JOIN users u ON u.id = o.created_by';

    public function __construct(private readonly Database $db)
    {
    }

    /** Inserts a "new" order and gives it its number. Must run inside a transaction. */
    public function create(
        int $customerId,
        OrderSource $source,
        ?int $externalId,
        string $customerName,
        Address $address,
        int $totalCents,
        ?string $note,
        ?int $createdBy,
        DateTimeImmutable $at,
    ): int {
        $now = $at->format('Y-m-d H:i:s');
        $this->db->execute(
            'INSERT INTO orders (customer_id, status, source, external_id, customer_name, ship_line1, ship_line2,
                ship_city, ship_region, ship_postal_code, ship_country, total_cents, note, created_by, created_at,
                updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $customerId,
                OrderStatus::New->value,
                $source->value,
                $externalId,
                $customerName,
                $address->line1,
                $address->line2,
                $address->city,
                $address->region,
                $address->postalCode,
                $address->countryCode,
                $totalCents,
                $note,
                $createdBy,
                $now,
                $now,
            ],
        );
        $id = $this->db->lastInsertId();
        $this->db->execute('UPDATE orders SET number = ? WHERE id = ?', [sprintf('SO-%06d', $id), $id]);

        return $id;
    }

    public function addLine(int $orderId, NewOrderLine $line): void
    {
        $this->db->execute(
            'INSERT INTO order_lines
                (order_id, product_id, sku, name, quantity, unit_price_cents, line_total_cents)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [
                $orderId,
                $line->productId,
                $line->sku,
                $line->name,
                $line->quantity,
                $line->unitPriceCents,
                $line->lineTotalCents,
            ],
        );
    }

    public function findById(int $id): ?Order
    {
        $row = $this->db->fetchOne(self::SELECT . ' WHERE o.id = ?', [$id]);

        return $row === null ? null : $this->hydrate($row);
    }

    public function findIdByExternalId(OrderSource $source, int $externalId): ?int
    {
        $row = $this->db->fetchOne(
            'SELECT id FROM orders WHERE source = ? AND external_id = ?',
            [$source->value, $externalId],
        );

        return $row === null ? null : (int) $row['id'];
    }

    /** The order stays locked until the transaction ends. */
    public function lockStatus(int $id): ?OrderStatus
    {
        $row = $this->db->fetchOne('SELECT status FROM orders WHERE id = ? FOR UPDATE', [$id]);

        return $row === null ? null : OrderStatus::from((string) $row['status']);
    }

    /** Sets the status, and the time that goes with it. */
    public function setStatus(int $id, OrderStatus $status, DateTimeImmutable $at): void
    {
        $column = match ($status) {
            OrderStatus::Reserved => 'reserved_at',
            OrderStatus::Picked => 'picked_at',
            OrderStatus::Shipped => 'shipped_at',
            OrderStatus::New, OrderStatus::OnHold => null,
        };
        $now = $at->format('Y-m-d H:i:s');
        $this->db->execute(
            'UPDATE orders SET status = ?, updated_at = ?'
                . ($column === null ? '' : ', ' . $column . ' = ?')
                . ' WHERE id = ?',
            $column === null ? [$status->value, $now, $id] : [$status->value, $now, $now, $id],
        );
    }

    /**
     * @param array<int, list<OrderAllocation>> $allocations by line id
     * @return list<OrderLine> in the order they were entered
     */
    public function lines(int $orderId, array $allocations = []): array
    {
        $rows = $this->db->fetchAll(
            'SELECT id, product_id, sku, name, quantity, unit_price_cents, line_total_cents
               FROM order_lines WHERE order_id = ? ORDER BY id',
            [$orderId],
        );

        return array_map(static fn (array $row): OrderLine => new OrderLine(
            (int) $row['id'],
            (int) $row['product_id'],
            (string) $row['sku'],
            (string) $row['name'],
            (int) $row['quantity'],
            (int) $row['unit_price_cents'],
            (int) $row['line_total_cents'],
            $allocations[(int) $row['id']] ?? [],
        ), $rows);
    }

    public function addAllocation(int $orderLineId, int $locationId, int $quantity): void
    {
        $this->db->execute(
            'INSERT INTO order_allocations (order_line_id, location_id, quantity) VALUES (?, ?, ?)',
            [$orderLineId, $locationId, $quantity],
        );
    }

    /** @return list<OrderAllocation> by line, then location code */
    public function allocations(int $orderId): array
    {
        $rows = $this->db->fetchAll(
            'SELECT a.order_line_id, ol.product_id, a.location_id, l.code, a.quantity
               FROM order_lines ol
               JOIN order_allocations a ON a.order_line_id = ol.id
               JOIN locations l ON l.id = a.location_id
              WHERE ol.order_id = ?
              ORDER BY a.order_line_id, l.code',
            [$orderId],
        );

        return array_map(static fn (array $row): OrderAllocation => new OrderAllocation(
            (int) $row['order_line_id'],
            (int) $row['product_id'],
            (int) $row['location_id'],
            (string) $row['code'],
            (int) $row['quantity'],
        ), $rows);
    }

    /**
     * Matches the start of the order number or of the customer name.
     *
     * @return list<Order> newest first, oldest first when going backward
     */
    public function search(?OrderStatus $status, string $search, ?int $cursor, bool $backward, int $limit): array
    {
        $conditions = [];
        $params = [];
        if ($status !== null) {
            $conditions[] = 'o.status = ?';
            $params[] = $status->value;
        }
        if ($search !== '') {
            $prefix = addcslashes($search, '\\%_') . '%';
            $conditions[] = '(o.number LIKE ? OR o.customer_name LIKE ?)';
            $params[] = $prefix;
            $params[] = $prefix;
        }

        return $this->page($conditions, $params, $cursor, $backward, $limit);
    }

    /** @return list<Order> newest first, oldest first when going backward */
    public function byCustomer(int $customerId, ?int $cursor, bool $backward, int $limit): array
    {
        return $this->page(['o.customer_id = ?'], [$customerId], $cursor, $backward, $limit);
    }

    public function customerHasOrders(int $customerId): bool
    {
        return $this->db->fetchOne('SELECT 1 FROM orders WHERE customer_id = ? LIMIT 1', [$customerId]) !== null;
    }

    /** @return list<int> the ids after $afterId, oldest first */
    public function idsByStatus(OrderStatus $status, int $afterId, int $limit): array
    {
        $rows = $this->db->fetchAll(
            'SELECT id FROM orders WHERE status = ? AND id > ? ORDER BY id LIMIT ?',
            [$status->value, $afterId, $limit],
        );

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /** @return array<string, int> by status value; statuses without orders are absent */
    public function countByStatus(): array
    {
        $counts = [];
        foreach ($this->db->fetchAll('SELECT status, COUNT(*) AS total FROM orders GROUP BY status') as $row) {
            $counts[(string) $row['status']] = (int) $row['total'];
        }

        return $counts;
    }

    /**
     * @param list<string> $conditions
     * @param list<int|string> $params
     * @return list<Order>
     */
    private function page(array $conditions, array $params, ?int $cursor, bool $backward, int $limit): array
    {
        if ($cursor !== null) {
            $conditions[] = $backward ? 'o.id > ?' : 'o.id < ?';
            $params[] = $cursor;
        }
        $sql = self::SELECT
            . ($conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions))
            . ' ORDER BY o.id ' . ($backward ? 'ASC' : 'DESC') . ' LIMIT ?';

        return array_map($this->hydrate(...), $this->db->fetchAll($sql, [...$params, $limit]));
    }

    /** @param array<string, int|float|string|null> $row */
    private function hydrate(array $row): Order
    {
        $text = static fn (string $column): ?string => $row[$column] === null ? null : (string) $row[$column];
        $utc = new DateTimeZone('UTC');
        $time = static fn (string $column): ?DateTimeImmutable => $row[$column] === null
            ? null
            : new DateTimeImmutable((string) $row[$column], $utc);

        return new Order(
            (int) $row['id'],
            (string) $row['number'],
            (int) $row['customer_id'],
            (string) $row['customer_name'],
            OrderStatus::from((string) $row['status']),
            OrderSource::from((string) $row['source']),
            $row['external_id'] === null ? null : (int) $row['external_id'],
            new Address(
                $text('ship_line1'),
                $text('ship_line2'),
                $text('ship_city'),
                $text('ship_region'),
                $text('ship_postal_code'),
                $text('ship_country'),
            ),
            (int) $row['total_cents'],
            $text('note'),
            $row['created_by'] === null ? null : (int) $row['created_by'],
            $text('created_by_name'),
            new DateTimeImmutable((string) $row['created_at'], $utc),
            new DateTimeImmutable((string) $row['updated_at'], $utc),
            $time('reserved_at'),
            $time('picked_at'),
            $time('shipped_at'),
        );
    }
}
