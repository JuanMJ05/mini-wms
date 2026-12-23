<?php

declare(strict_types=1);

namespace MiniWms\Repository;

use MiniWms\Core\Database;
use MiniWms\Dto\Product;

final class ProductRepository
{
    public const COLUMNS = 'p.id, p.sku, p.barcode, p.name, p.unit_price_cents, p.low_stock_threshold, p.is_active';

    private const SELECT = 'SELECT ' . self::COLUMNS . ' FROM products p';

    public function __construct(private readonly Database $db)
    {
    }

    public function findById(int $id): ?Product
    {
        return $this->findOne(self::SELECT . ' WHERE p.id = ?', [$id]);
    }

    /** Shared lock, so the product cannot be changed until the transaction ends. */
    public function findByIdForShare(int $id): ?Product
    {
        return $this->findOne(self::SELECT . ' WHERE p.id = ? LOCK IN SHARE MODE', [$id]);
    }

    public function findBySku(string $sku): ?Product
    {
        return $this->findOne(self::SELECT . ' WHERE p.sku = ?', [$sku]);
    }

    public function findByBarcode(string $barcode): ?Product
    {
        return $this->findOne(self::SELECT . ' WHERE p.barcode = ?', [$barcode]);
    }

    /**
     * Products whose SKU or barcode is one of the codes, with a shared lock.
     *
     * @param list<string> $codes not empty
     * @return list<Product>
     */
    public function findByCodesForShare(array $codes): array
    {
        $marks = implode(', ', array_fill(0, count($codes), '?'));
        $rows = $this->db->fetchAll(
            self::SELECT . ' WHERE p.sku IN (' . $marks . ') OR p.barcode IN (' . $marks . ') LOCK IN SHARE MODE',
            [...$codes, ...$codes],
        );

        return array_map(self::hydrate(...), $rows);
    }

    /**
     * @return list<Product> by sku, descending when going backward
     */
    public function search(string $search, ?string $cursor, bool $backward, int $limit): array
    {
        [$conditions, $params] = self::listConditions($search, $cursor, $backward);
        $sql = self::SELECT
            . ($conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions))
            . ' ORDER BY p.sku ' . ($backward ? 'DESC' : 'ASC') . ' LIMIT ?';

        return array_map(self::hydrate(...), $this->db->fetchAll($sql, [...$params, $limit]));
    }

    /**
     * Search and cursor filters shared by every list of products ordered by sku.
     * Prefix matching keeps the search index-backed.
     *
     * @return array{list<string>, list<string>} SQL conditions on the alias "p" and their parameters
     */
    public static function listConditions(string $search, ?string $cursor, bool $backward): array
    {
        $conditions = [];
        $params = [];
        if ($search !== '') {
            $prefix = addcslashes($search, '\\%_') . '%';
            $conditions[] = '(p.sku LIKE ? OR p.name LIKE ? OR p.barcode = ?)';
            $params = [$prefix, $prefix, $search];
        }
        if ($cursor !== null) {
            $conditions[] = $backward ? 'p.sku < ?' : 'p.sku > ?';
            $params[] = $cursor;
        }

        return [$conditions, $params];
    }

    public function countActive(): int
    {
        $row = $this->db->fetchOne('SELECT COUNT(*) AS total FROM products WHERE is_active = 1');

        return (int) ($row['total'] ?? 0);
    }

    public function create(string $sku, ?string $barcode, string $name, int $unitPriceCents, int $threshold): int
    {
        $this->db->execute(
            'INSERT INTO products (sku, barcode, name, unit_price_cents, low_stock_threshold) VALUES (?, ?, ?, ?, ?)',
            [$sku, $barcode, $name, $unitPriceCents, $threshold],
        );

        return $this->db->lastInsertId();
    }

    public function update(
        int $id,
        string $sku,
        ?string $barcode,
        string $name,
        int $unitPriceCents,
        int $threshold,
    ): void {
        $this->db->execute(
            'UPDATE products SET sku = ?, barcode = ?, name = ?, unit_price_cents = ?, low_stock_threshold = ?
              WHERE id = ?',
            [$sku, $barcode, $name, $unitPriceCents, $threshold, $id],
        );
    }

    public function setActive(int $id, bool $active): void
    {
        $this->db->execute('UPDATE products SET is_active = ? WHERE id = ?', [(int) $active, $id]);
    }

    public function delete(int $id): void
    {
        $this->db->execute('DELETE FROM products WHERE id = ?', [$id]);
    }

    /** @param array<string, int|float|string|null> $row */
    public static function hydrate(array $row): Product
    {
        return new Product(
            (int) $row['id'],
            (string) $row['sku'],
            $row['barcode'] === null ? null : (string) $row['barcode'],
            (string) $row['name'],
            (int) $row['unit_price_cents'],
            (int) $row['low_stock_threshold'],
            (int) $row['is_active'] === 1,
        );
    }

    /** @param list<int|string> $params */
    private function findOne(string $sql, array $params): ?Product
    {
        $row = $this->db->fetchOne($sql, $params);

        return $row === null ? null : self::hydrate($row);
    }
}
