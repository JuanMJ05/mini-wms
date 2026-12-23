<?php

declare(strict_types=1);

namespace MiniWms\Core;

use mysqli_result;
use mysqli_sql_exception;
use RuntimeException;
use Throwable;

/**
 * Applies numbered .sql files once, in name order.
 *
 * MariaDB commits DDL implicitly, so a migration that fails halfway leaves its
 * earlier statements applied: undo that part by hand (or restore a backup), fix
 * the file and run again. Keep one schema change per file where possible.
 */
final class Migrator
{
    private const LOCK_NAME = 'mini_wms_migrations';
    private const LOCK_TIMEOUT_SECONDS = 30;

    public function __construct(
        private readonly Database $db,
        private readonly string $migrationsPath,
    ) {
    }

    /**
     * @return list<string> versions applied in this run
     */
    public function migrate(): array
    {
        // Validate every file name before touching the database.
        $files = $this->files();

        // Two containers starting together must not apply the same file twice.
        $lock = $this->db->fetchOne(
            'SELECT GET_LOCK(?, ?) AS acquired',
            [self::LOCK_NAME, self::LOCK_TIMEOUT_SECONDS],
        );
        if ((int) ($lock['acquired'] ?? 0) !== 1) {
            throw new RuntimeException('Could not acquire the migration lock. Is another migration running?');
        }

        try {
            return $this->applyPending($files);
        } finally {
            $this->releaseLock();
        }
    }

    /**
     * @param array<string, string> $files version => path
     * @return list<string>
     */
    private function applyPending(array $files): array
    {
        $this->db->execute(
            'CREATE TABLE IF NOT EXISTS schema_migrations (
                version    VARCHAR(64) NOT NULL PRIMARY KEY,
                applied_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci'
        );

        $recorded = array_column($this->db->fetchAll('SELECT version FROM schema_migrations'), 'version');
        $applied = [];

        foreach ($files as $version => $file) {
            if (in_array($version, $recorded, true)) {
                continue;
            }

            try {
                $this->run($file);
                $this->db->execute('INSERT INTO schema_migrations (version) VALUES (?)', [$version]);
            } catch (Throwable $e) {
                throw new RuntimeException(sprintf('Cannot apply migration %s', $version), 0, $e);
            }
            $applied[] = $version;
        }

        return $applied;
    }

    private function releaseLock(): void
    {
        try {
            $this->db->fetchOne('SELECT RELEASE_LOCK(?)', [self::LOCK_NAME]);
        } catch (mysqli_sql_exception) {
            // The server frees the lock when the connection closes. Do not hide the original error.
        }
    }

    /**
     * @return array<string, string> version => path, sorted by name
     */
    private function files(): array
    {
        if (!is_dir($this->migrationsPath)) {
            throw new RuntimeException('Migrations directory not found.');
        }

        $paths = glob($this->migrationsPath . '/*.sql');
        if ($paths === false) {
            throw new RuntimeException('Cannot list migration files.');
        }
        sort($paths, SORT_STRING);

        $files = [];
        foreach ($paths as $path) {
            $name = basename($path);
            if (preg_match('/^\d{4}_[a-z0-9_]+\.sql$/D', $name) !== 1) {
                throw new RuntimeException(sprintf('Invalid migration file name: %s', $name));
            }
            $files[basename($name, '.sql')] = $path;
        }

        return $files;
    }

    private function run(string $file): void
    {
        $sql = file_get_contents($file);
        if ($sql === false) {
            throw new RuntimeException(sprintf('Cannot read migration: %s', basename($file)));
        }

        $connection = $this->db->connection();
        $connection->multi_query($sql);

        // Every result must be drained; next_result() throws on a later failing statement.
        do {
            $result = $connection->store_result();
            if ($result instanceof mysqli_result) {
                $result->free();
            }
        } while ($connection->more_results() && $connection->next_result());
    }
}
