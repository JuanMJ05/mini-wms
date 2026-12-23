<?php

declare(strict_types=1);

namespace MiniWms\Repository;

use MiniWms\Core\Database;
use MiniWms\Dto\Location;
use MiniWms\Dto\LocationTotals;

final class LocationRepository
{
    public const COLUMNS = 'l.id, l.code, l.description, l.is_active';

    private const SELECT = 'SELECT ' . self::COLUMNS . ' FROM locations l';

    public function __construct(private readonly Database $db)
    {
    }

    /**
     * Every location with what it holds, in one query.
     *
     * @return list<LocationTotals> by code
     */
    public function withTotals(): array
    {
        $rows = $this->db->fetchAll(
            'SELECT ' . self::COLUMNS . ',
                    COALESCE(SUM(s.on_hand), 0) AS units,
                    COUNT(CASE WHEN s.on_hand > 0 THEN 1 END) AS products
               FROM locations l
               LEFT JOIN stock s ON s.location_id = l.id
              GROUP BY l.id
              ORDER BY l.code',
        );

        return array_map(static fn (array $row): LocationTotals => new LocationTotals(
            self::hydrate($row),
            (int) $row['units'],
            (int) $row['products'],
        ), $rows);
    }

    public function findById(int $id): ?Location
    {
        return $this->findOne(self::SELECT . ' WHERE l.id = ?', [$id]);
    }

    /** Shared lock, so the location cannot be changed until the transaction ends. */
    public function findByIdForShare(int $id): ?Location
    {
        return $this->findOne(self::SELECT . ' WHERE l.id = ? LOCK IN SHARE MODE', [$id]);
    }

    public function findByCode(string $code): ?Location
    {
        return $this->findOne(self::SELECT . ' WHERE l.code = ?', [$code]);
    }

    /** @return list<Location> */
    public function all(): array
    {
        return array_map(self::hydrate(...), $this->db->fetchAll(self::SELECT . ' ORDER BY l.code'));
    }

    /** @return list<Location> */
    public function active(): array
    {
        $sql = self::SELECT . ' WHERE l.is_active = 1 ORDER BY l.code';

        return array_map(self::hydrate(...), $this->db->fetchAll($sql));
    }

    public function countActive(): int
    {
        $row = $this->db->fetchOne('SELECT COUNT(*) AS total FROM locations WHERE is_active = 1');

        return (int) ($row['total'] ?? 0);
    }

    public function create(string $code, ?string $description): int
    {
        $this->db->execute('INSERT INTO locations (code, description) VALUES (?, ?)', [$code, $description]);

        return $this->db->lastInsertId();
    }

    public function update(int $id, string $code, ?string $description): void
    {
        $this->db->execute(
            'UPDATE locations SET code = ?, description = ? WHERE id = ?',
            [$code, $description, $id],
        );
    }

    public function activate(int $id): void
    {
        $this->db->execute('UPDATE locations SET is_active = 1 WHERE id = ?', [$id]);
    }

    /**
     * One statement, so stock received at the same moment cannot slip in: the update waits for
     * the receiving transaction and only then looks at the balances.
     */
    public function deactivateIfEmpty(int $id): bool
    {
        return $this->db->execute(
            'UPDATE locations SET is_active = 0
              WHERE id = ? AND NOT EXISTS (SELECT 1 FROM stock WHERE location_id = ? AND on_hand > 0)',
            [$id, $id],
        ) > 0;
    }

    /** @return list<int> */
    public function activeIds(): array
    {
        $rows = $this->db->fetchAll('SELECT id FROM locations WHERE is_active = 1');

        return array_map(static fn (array $row): int => (int) $row['id'], $rows);
    }

    /** @param array<string, int|float|string|null> $row */
    public static function hydrate(array $row): Location
    {
        return new Location(
            (int) $row['id'],
            (string) $row['code'],
            $row['description'] === null ? null : (string) $row['description'],
            (int) $row['is_active'] === 1,
        );
    }

    /** @param list<int|string> $params */
    private function findOne(string $sql, array $params): ?Location
    {
        $row = $this->db->fetchOne($sql, $params);

        return $row === null ? null : self::hydrate($row);
    }
}
