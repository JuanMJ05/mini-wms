<?php

declare(strict_types=1);

namespace MiniWms\Repository;

use MiniWms\Core\Database;
use MiniWms\Dto\User;
use MiniWms\Enum\Role;

final class UserRepository
{
    private const SELECT = 'SELECT id, email, name, role, password_hash, is_active FROM users';

    public function __construct(private readonly Database $db)
    {
    }

    public function findByEmail(string $email): ?User
    {
        $row = $this->db->fetchOne(self::SELECT . ' WHERE email = ?', [$email]);

        return $row === null ? null : $this->hydrate($row);
    }

    public function findById(int $id): ?User
    {
        $row = $this->db->fetchOne(self::SELECT . ' WHERE id = ?', [$id]);

        return $row === null ? null : $this->hydrate($row);
    }

    public function create(string $email, string $name, Role $role, string $passwordHash): int
    {
        $this->db->execute(
            'INSERT INTO users (email, name, role, password_hash) VALUES (?, ?, ?, ?)',
            [$email, $name, $role->value, $passwordHash],
        );

        return $this->db->lastInsertId();
    }

    public function updatePasswordHash(int $id, string $hash): void
    {
        $this->db->execute('UPDATE users SET password_hash = ? WHERE id = ?', [$hash, $id]);
    }

    /** @param array<string, int|float|string|null> $row */
    private function hydrate(array $row): User
    {
        return new User(
            (int) $row['id'],
            (string) $row['email'],
            (string) $row['name'],
            Role::from((string) $row['role']),
            (string) $row['password_hash'],
            (int) $row['is_active'] === 1,
        );
    }
}
