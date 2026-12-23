<?php

declare(strict_types=1);

namespace MiniWms\Repository;

use DateTimeImmutable;
use DateTimeZone;
use MiniWms\Core\Database;
use MiniWms\Dto\Address;
use MiniWms\Dto\Customer;

final class CustomerRepository
{
    private const SELECT = 'SELECT id, name, email, phone, address_line1, address_line2, city, region, postal_code,
            country_code, shopify_customer_id, created_at, updated_at
        FROM customers';

    public function __construct(private readonly Database $db)
    {
    }

    public function findById(int $id): ?Customer
    {
        $row = $this->db->fetchOne(self::SELECT . ' WHERE id = ?', [$id]);

        return $row === null ? null : $this->hydrate($row);
    }

    /** Shared lock, so the customer cannot be deleted until the transaction ends. */
    public function findByIdForShare(int $id): ?Customer
    {
        $row = $this->db->fetchOne(self::SELECT . ' WHERE id = ? LOCK IN SHARE MODE', [$id]);

        return $row === null ? null : $this->hydrate($row);
    }

    public function findIdByShopifyId(int $shopifyCustomerId): ?int
    {
        $row = $this->db->fetchOne('SELECT id FROM customers WHERE shopify_customer_id = ?', [$shopifyCustomerId]);

        return $row === null ? null : (int) $row['id'];
    }

    /**
     * Matches the start of the name or the exact email.
     * The cursor is an id, so that names never appear in a URL.
     *
     * @return list<Customer> by name then id, descending when going backward
     */
    public function search(string $search, ?int $cursor, bool $backward, int $limit): array
    {
        $conditions = [];
        $params = [];
        if ($search !== '') {
            $conditions[] = '(name LIKE ? OR email = ?)';
            $params = [addcslashes($search, '\\%_') . '%', $search];
        }
        if ($cursor !== null) {
            $last = $this->db->fetchOne('SELECT name FROM customers WHERE id = ?', [$cursor]);
            if ($last === null) {
                return [];
            }
            // Written out instead of "(name, id) > (?, ?)", which does not use the index as a range.
            $conditions[] = $backward
                ? 'name <= ? AND (name < ? OR id < ?)'
                : 'name >= ? AND (name > ? OR id > ?)';
            $params = [...$params, (string) $last['name'], (string) $last['name'], $cursor];
        }

        $direction = $backward ? 'DESC' : 'ASC';
        $sql = self::SELECT
            . ($conditions === [] ? '' : ' WHERE ' . implode(' AND ', $conditions))
            . ' ORDER BY name ' . $direction . ', id ' . $direction . ' LIMIT ?';

        return array_map($this->hydrate(...), $this->db->fetchAll($sql, [...$params, $limit]));
    }

    public function create(
        string $name,
        ?string $email,
        ?string $phone,
        Address $address,
        ?int $shopifyCustomerId,
        DateTimeImmutable $at,
    ): int {
        $now = $at->format('Y-m-d H:i:s');
        $this->db->execute(
            'INSERT INTO customers (name, email, phone, address_line1, address_line2, city, region, postal_code,
                country_code, shopify_customer_id, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
            [
                $name,
                $email,
                $phone,
                $address->line1,
                $address->line2,
                $address->city,
                $address->region,
                $address->postalCode,
                $address->countryCode,
                $shopifyCustomerId,
                $now,
                $now,
            ],
        );

        return $this->db->lastInsertId();
    }

    public function update(
        int $id,
        string $name,
        ?string $email,
        ?string $phone,
        Address $address,
        DateTimeImmutable $at,
    ): void {
        $this->db->execute(
            'UPDATE customers SET name = ?, email = ?, phone = ?, address_line1 = ?, address_line2 = ?, city = ?,
                region = ?, postal_code = ?, country_code = ?, updated_at = ?
              WHERE id = ?',
            [
                $name,
                $email,
                $phone,
                $address->line1,
                $address->line2,
                $address->city,
                $address->region,
                $address->postalCode,
                $address->countryCode,
                $at->format('Y-m-d H:i:s'),
                $id,
            ],
        );
    }

    public function delete(int $id): void
    {
        $this->db->execute('DELETE FROM customers WHERE id = ?', [$id]);
    }

    /** @param array<string, int|float|string|null> $row */
    private function hydrate(array $row): Customer
    {
        $text = static fn (string $column): ?string => $row[$column] === null ? null : (string) $row[$column];
        $utc = new DateTimeZone('UTC');

        return new Customer(
            (int) $row['id'],
            (string) $row['name'],
            $text('email'),
            $text('phone'),
            new Address(
                $text('address_line1'),
                $text('address_line2'),
                $text('city'),
                $text('region'),
                $text('postal_code'),
                $text('country_code'),
            ),
            $row['shopify_customer_id'] === null ? null : (int) $row['shopify_customer_id'],
            new DateTimeImmutable((string) $row['created_at'], $utc),
            new DateTimeImmutable((string) $row['updated_at'], $utc),
        );
    }
}
