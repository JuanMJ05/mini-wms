<?php

declare(strict_types=1);

namespace MiniWms\Repository;

use DateTimeImmutable;
use DateTimeZone;
use MiniWms\Core\Database;

final class LoginAttemptRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /** @return int Id of the new row. */
    public function record(string $throttleKey, DateTimeImmutable $at): int
    {
        $this->db->execute(
            'INSERT INTO login_attempts (throttle_key, attempted_at) VALUES (?, ?)',
            [$throttleKey, $this->toSql($at)],
        );

        return $this->db->lastInsertId();
    }

    public function delete(int $id): void
    {
        $this->db->execute('DELETE FROM login_attempts WHERE id = ?', [$id]);
    }

    public function countSince(string $throttleKey, DateTimeImmutable $since): int
    {
        $row = $this->db->fetchOne(
            'SELECT COUNT(*) AS attempts FROM login_attempts WHERE throttle_key = ? AND attempted_at > ?',
            [$throttleKey, $this->toSql($since)],
        );

        return (int) ($row['attempts'] ?? 0);
    }

    public function clear(string $throttleKey): void
    {
        $this->db->execute('DELETE FROM login_attempts WHERE throttle_key = ?', [$throttleKey]);
    }

    public function purgeOlderThan(DateTimeImmutable $before): int
    {
        return $this->db->execute('DELETE FROM login_attempts WHERE attempted_at < ?', [$this->toSql($before)]);
    }

    private function toSql(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }
}
