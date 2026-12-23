<?php

declare(strict_types=1);

namespace MiniWms\Core;

use mysqli;
use mysqli_result;
use mysqli_sql_exception;
use mysqli_stmt;
use RuntimeException;
use Throwable;

final class Database
{
    /** Seconds a statement waits for a row lock before it gives up. MariaDB's default is 50. */
    public const LOCK_WAIT_SECONDS = 5;

    private const ERROR_LOCK_WAIT_TIMEOUT = 1205;
    private const ERROR_DEADLOCK = 1213;

    private ?mysqli $mysqli = null;

    private int $transactionDepth = 0;

    private bool $rollbackOnly = false;

    private bool $transactionLost = false;

    public function __construct(
        private readonly string $host,
        private readonly int $port,
        private readonly string $user,
        #[\SensitiveParameter]
        private readonly string $password,
        private readonly string $database,
    ) {
    }

    public static function fromConfig(Config $config): self
    {
        return new self(
            $config->dbHost,
            $config->dbPort,
            $config->dbUser,
            $config->dbPassword,
            $config->dbName,
        );
    }

    public function connection(): mysqli
    {
        if ($this->mysqli === null) {
            mysqli_report(MYSQLI_REPORT_ERROR | MYSQLI_REPORT_STRICT);

            $mysqli = mysqli_init();
            if ($mysqli === false) {
                throw new RuntimeException('Could not initialise mysqli.');
            }
            $mysqli->real_connect(
                $this->host,
                $this->user,
                $this->password,
                $this->database,
                $this->port,
                null,
                MYSQLI_CLIENT_FOUND_ROWS,
            );
            $mysqli->set_charset('utf8mb4');
            $mysqli->query("SET time_zone = '+00:00'");
            // Under REPEATABLE READ, MariaDB 11.8 snapshot isolation fails a SELECT ... FOR UPDATE with
            // error 1020 if the row changed since the transaction first read it. Here it reads the new row.
            $mysqli->query('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
            $mysqli->query('SET SESSION innodb_lock_wait_timeout = ' . self::LOCK_WAIT_SECONDS);
            $this->mysqli = $mysqli;
        }

        return $this->mysqli;
    }

    /**
     * @param list<int|float|string|null> $params
     * @return list<array<string, int|float|string|null>>
     */
    public function fetchAll(string $sql, array $params = []): array
    {
        $statement = $this->run($sql, $params);
        $result = $statement->get_result();
        if (!$result instanceof mysqli_result) {
            throw new RuntimeException('Statement did not return a result set.');
        }

        /** @var list<array<string, int|float|string|null>> $rows */
        $rows = $result->fetch_all(MYSQLI_ASSOC);
        $statement->close();

        return $rows;
    }

    /**
     * @param list<int|float|string|null> $params
     * @return array<string, int|float|string|null>|null
     */
    public function fetchOne(string $sql, array $params = []): ?array
    {
        return $this->fetchAll($sql, $params)[0] ?? null;
    }

    /**
     * For UPDATE the result counts matched rows, even those that already had the new values.
     *
     * @param list<int|float|string|null> $params
     */
    public function execute(string $sql, array $params = []): int
    {
        $statement = $this->run($sql, $params);
        $affected = (int) $statement->affected_rows;
        $statement->close();

        return $affected;
    }

    public function lastInsertId(): int
    {
        return (int) $this->connection()->insert_id;
    }

    /**
     * Re-entrant: a nested call joins the outer transaction (no savepoints), so a
     * failure at any depth rolls back everything, even if an outer level catches
     * the exception. Only the outermost call commits or rolls back.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function transaction(callable $fn): mixed
    {
        if ($this->transactionDepth === 0) {
            $this->connection()->begin_transaction();
        }
        $this->transactionDepth++;

        try {
            $result = $fn();
            if ($this->transactionDepth === 1) {
                if ($this->rollbackOnly) {
                    throw new RuntimeException('Transaction was marked for rollback by a nested failure.');
                }
                $this->connection()->commit();
            }

            return $result;
        } catch (Throwable $e) {
            $this->rollbackOnly = true;
            if ($this->transactionDepth === 1) {
                $this->rollbackOrDisconnect();
            }

            throw $e;
        } finally {
            $this->transactionDepth--;
            if ($this->transactionDepth === 0) {
                $this->rollbackOnly = false;
                $this->transactionLost = false;
            }
        }
    }

    /**
     * Runs $fn again when it fails with a deadlock or a lock wait timeout. Inside a transaction
     * it runs once, because only the outermost level can repeat the whole transaction.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    public function retryOnDeadlock(callable $fn, int $attempts = 3): mixed
    {
        $attempt = 1;
        while (true) {
            try {
                return $fn();
            } catch (mysqli_sql_exception $e) {
                if ($this->inTransaction() || $attempt >= $attempts || !self::isLockFailure($e)) {
                    throw $e;
                }
                $attempt++;
            }
        }
    }

    public function inTransaction(): bool
    {
        return $this->transactionDepth > 0;
    }

    /** A deadlock or a lock wait that ran out: the statement can work on another try. */
    public static function isLockFailure(mysqli_sql_exception $e): bool
    {
        return in_array($e->getCode(), [self::ERROR_DEADLOCK, self::ERROR_LOCK_WAIT_TIMEOUT], true);
    }

    /** A failed rollback means the connection is unusable, so the next use opens a new one. */
    private function rollbackOrDisconnect(): void
    {
        try {
            $rolledBack = $this->connection()->rollback();
        } catch (mysqli_sql_exception) {
            // Swallowed so the caller receives the error that caused the rollback.
            $rolledBack = false;
        }

        if (!$rolledBack) {
            $this->mysqli = null;
        }
    }

    /**
     * @param list<int|float|string|null> $params
     */
    private function run(string $sql, array $params): mysqli_stmt
    {
        if ($this->transactionLost) {
            throw new RuntimeException('The server rolled back the transaction, so no more statements can run in it.');
        }

        try {
            $statement = $this->connection()->prepare($sql);
            if ($statement === false) {
                throw new RuntimeException('Could not prepare statement.');
            }

            // execute_query() binds everything as string, which breaks "LIMIT ?".
            if ($params !== []) {
                $types = '';
                foreach ($params as $param) {
                    $types .= match (true) {
                        is_int($param) => 'i',
                        is_float($param) => 'd',
                        default => 's',
                    };
                }
                $statement->bind_param($types, ...$params);
            }

            $statement->execute();
        } catch (mysqli_sql_exception $e) {
            // A deadlock (and, depending on server settings, a lock timeout) ends the transaction
            // on the server, so anything run afterwards would be committed on its own.
            if (self::isLockFailure($e) && $this->transactionDepth > 0) {
                $this->rollbackOnly = true;
                $this->transactionLost = true;
            }

            throw $e;
        }

        return $statement;
    }
}
