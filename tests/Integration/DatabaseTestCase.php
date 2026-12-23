<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use MiniWms\Core\Config;
use MiniWms\Core\Database;
use MiniWms\Core\Migrator;
use PHPUnit\Framework\TestCase;
use RuntimeException;

abstract class DatabaseTestCase extends TestCase
{
    protected Database $db;

    protected Config $config;

    private static ?Database $sharedDb = null;

    protected function setUp(): void
    {
        parent::setUp();

        $this->config = Config::fromEnv(dirname(__DIR__, 2));

        // Every table gets emptied, so never run against a non-test database.
        if (!str_ends_with($this->config->dbName, '_test')) {
            throw new RuntimeException('Refusing to run tests: the database name must end in "_test".');
        }

        if (self::$sharedDb === null) {
            $db = Database::fromConfig($this->config);
            (new Migrator($db, $this->config->migrationsPath()))->migrate();
            self::$sharedDb = $db;
        }

        $this->db = self::$sharedDb;
        $this->emptyTables();
    }

    private function emptyTables(): void
    {
        $tables = $this->db->fetchAll(
            "SELECT table_name AS name FROM information_schema.tables
              WHERE table_schema = DATABASE() AND table_type = 'BASE TABLE'
                AND table_name <> 'schema_migrations'"
        );

        $this->db->execute('SET FOREIGN_KEY_CHECKS = 0');
        try {
            foreach ($tables as $table) {
                $this->db->execute(sprintf('TRUNCATE TABLE `%s`', (string) $table['name']));
            }
        } finally {
            $this->db->execute('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    /**
     * Runs $fn with this connection failing at once, not after the usual wait, when another
     * connection holds a lock it needs.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    protected function withoutLockWait(callable $fn): mixed
    {
        $this->db->execute('SET SESSION innodb_lock_wait_timeout = 0, SESSION lock_wait_timeout = 0');
        try {
            return $fn();
        } finally {
            $this->db->execute(
                'SET SESSION innodb_lock_wait_timeout = ' . Database::LOCK_WAIT_SECONDS
                . ', SESSION lock_wait_timeout = DEFAULT'
            );
        }
    }

    /**
     * Commits the open transaction of another connection one second from now, without blocking,
     * so this connection can meanwhile run into its locks.
     */
    protected function commitLater(Database $holder): void
    {
        $holder->connection()->query('BEGIN NOT ATOMIC DO SLEEP(1); COMMIT; END', MYSQLI_ASYNC);
    }

    /** Another connection with an open transaction that has run $sql, so it holds those locks. */
    protected function holding(string $sql): Database
    {
        $holder = Database::fromConfig($this->config);
        $holder->connection()->begin_transaction();
        $holder->connection()->query($sql);

        return $holder;
    }
}
