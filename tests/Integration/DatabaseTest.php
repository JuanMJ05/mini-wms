<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use LogicException;
use MiniWms\Core\Database;
use mysqli_sql_exception;
use RuntimeException;
use Throwable;

final class DatabaseTest extends DatabaseTestCase
{
    public function testTransactionCommits(): void
    {
        $result = $this->db->transaction(function (): string {
            $this->insertAttempt('a');
            self::assertTrue($this->db->inTransaction());

            return 'done';
        });

        self::assertSame('done', $result);
        self::assertFalse($this->db->inTransaction());
        self::assertSame(1, $this->countAttempts());
    }

    public function testExceptionRollsBack(): void
    {
        $error = $this->errorFrom(fn () => $this->db->transaction(function (): void {
            $this->insertAttempt('a');

            throw new RuntimeException('boom');
        }));

        self::assertSame('boom', $error?->getMessage());
        self::assertFalse($this->db->inTransaction());
        self::assertSame(0, $this->countAttempts());
    }

    public function testNestedFailureRollsBackEverything(): void
    {
        $error = $this->errorFrom(fn () => $this->db->transaction(function (): void {
            $this->insertAttempt('outer');
            $this->db->transaction(function (): void {
                $this->insertAttempt('inner');

                throw new RuntimeException('inner failure');
            });
        }));

        self::assertSame('inner failure', $error?->getMessage());
        self::assertSame(0, $this->countAttempts());
    }

    public function testSwallowedNestedFailureStillRollsBack(): void
    {
        try {
            $this->db->transaction(function (): void {
                $this->insertAttempt('outer');
                try {
                    $this->db->transaction(static function (): void {
                        throw new RuntimeException('inner failure');
                    });
                } catch (Throwable) {
                    // Deliberately ignored.
                }
            });
            self::fail('The outer transaction must not commit.');
        } catch (RuntimeException) {
            self::assertFalse($this->db->inTransaction());
        }

        self::assertSame(0, $this->countAttempts());
    }

    public function testNestedTransactionJoinsTheOuterOne(): void
    {
        try {
            $this->db->transaction(function (): void {
                $this->db->transaction(fn () => $this->insertAttempt('inner'));
                self::assertTrue($this->db->inTransaction());

                throw new RuntimeException('outer failure after inner success');
            });
        } catch (RuntimeException) {
            // Expected.
        }

        self::assertSame(0, $this->countAttempts());
    }

    public function testParameterTypesRoundTrip(): void
    {
        $row = $this->db->fetchOne('SELECT ? AS i, ? AS s, ? AS n', [42, '42', null]);

        self::assertSame(['i' => 42, 's' => '42', 'n' => null], $row);
    }

    public function testLimitAcceptsAnIntegerParameter(): void
    {
        $this->insertAttempt('a');
        $this->insertAttempt('b');

        self::assertCount(1, $this->db->fetchAll('SELECT id FROM login_attempts ORDER BY id LIMIT ?', [1]));
    }

    public function testExecuteReturnsAffectedRowsAndLastInsertId(): void
    {
        $this->insertAttempt('a');
        self::assertGreaterThan(0, $this->db->lastInsertId());
        self::assertSame(1, $this->db->execute('DELETE FROM login_attempts'));
        self::assertNull($this->db->fetchOne('SELECT id FROM login_attempts'));
    }

    public function testDeadlockRollsBackEvenWhenTheErrorIsSwallowed(): void
    {
        $this->insertAttempt('a');
        $first = $this->db->lastInsertId();
        $this->insertAttempt('b');
        $second = $this->db->lastInsertId();
        $touch = 'UPDATE login_attempts SET attempted_at = UTC_TIMESTAMP() WHERE id = ';

        $other = Database::fromConfig($this->config);
        $other->connection()->begin_transaction();
        $other->execute($touch . $second);
        // The extra rows make this transaction the heavier one, so the server picks ours as the victim.
        for ($i = 0; $i < 10; $i++) {
            $other->execute("INSERT INTO login_attempts (throttle_key, attempted_at) VALUES ('w', UTC_TIMESTAMP())");
        }

        /** @var list<Throwable|null> $errors */
        $errors = [];
        $work = function () use ($other, $touch, $first, $second, &$errors): void {
            $this->insertAttempt('outer');
            $this->db->execute($touch . $first);
            $other->connection()->query($touch . $first, MYSQLI_ASYNC);

            // Both errors are swallowed here on purpose.
            $errors[] = $this->errorFrom(fn () => $this->db->execute($touch . $second));
            $errors[] = $this->errorFrom(fn () => $this->insertAttempt('late'));
        };
        $outcome = $this->errorFrom(fn () => $this->db->transaction($work));

        $other->connection()->reap_async_query();
        $other->connection()->rollback();

        self::assertInstanceOf(mysqli_sql_exception::class, $errors[0]);
        self::assertSame(1213, $errors[0]->getCode());
        self::assertInstanceOf(RuntimeException::class, $errors[1]);
        self::assertInstanceOf(RuntimeException::class, $outcome);
        self::assertFalse($this->db->inTransaction());
        self::assertSame(2, $this->countAttempts());
    }

    public function testFailedRollbackKeepsTheOriginalErrorAndReconnects(): void
    {
        $victim = Database::fromConfig($this->config);
        $connectionId = 'SELECT CONNECTION_ID() AS id';
        $killed = (int) ($victim->fetchOne($connectionId)['id'] ?? 0);

        $error = $this->errorFrom(fn () => $victim->transaction(function () use ($killed): void {
            $this->db->connection()->query('KILL CONNECTION ' . $killed);

            throw new LogicException('original');
        }));

        self::assertInstanceOf(LogicException::class, $error);
        self::assertSame('original', $error->getMessage());
        self::assertFalse($victim->inTransaction());
        self::assertNotSame($killed, (int) ($victim->fetchOne($connectionId)['id'] ?? 0));
    }

    public function testLockingReadSeesARowChangedAfterTheFirstRead(): void
    {
        $this->insertAttempt('before');
        $id = $this->db->lastInsertId();
        $other = Database::fromConfig($this->config);
        $select = 'SELECT throttle_key FROM login_attempts WHERE id = ?';

        $locked = $this->db->transaction(function () use ($other, $select, $id): ?array {
            $this->db->fetchOne($select, [$id]);
            $other->execute('UPDATE login_attempts SET throttle_key = ? WHERE id = ?', ['after', $id]);

            return $this->db->fetchOne($select . ' FOR UPDATE', [$id]);
        });

        self::assertSame('after', $locked['throttle_key'] ?? null);
    }

    public function testARowLockIsNotWaitedForLong(): void
    {
        $row = Database::fromConfig($this->config)->fetchOne('SELECT @@innodb_lock_wait_timeout AS seconds');

        self::assertSame(Database::LOCK_WAIT_SECONDS, (int) ($row['seconds'] ?? 0));
    }

    public function testExecuteCountsMatchedRowsOnUpdate(): void
    {
        $this->insertAttempt('a');
        $update = 'UPDATE login_attempts SET throttle_key = ? WHERE id = ?';
        $id = $this->db->lastInsertId();

        self::assertSame(1, $this->db->execute($update, ['a', $id]));
        self::assertSame(0, $this->db->execute($update, ['a', $id + 1]));
    }

    public function testRetriesADeadlockUntilItSucceeds(): void
    {
        $runs = 0;

        $result = $this->db->retryOnDeadlock(function () use (&$runs): string {
            return $this->db->transaction(function () use (&$runs): string {
                $this->insertAttempt('a');
                if (++$runs < 3) {
                    throw new mysqli_sql_exception('deadlock', $runs === 1 ? 1213 : 1205);
                }

                return 'done';
            });
        });

        self::assertSame('done', $result);
        self::assertSame(3, $runs);
        self::assertSame(1, $this->countAttempts());
    }

    public function testGivesUpAfterTheLimitAndRethrowsTheLastError(): void
    {
        $runs = 0;

        $work = function () use (&$runs): never {
            throw new mysqli_sql_exception('attempt ' . ++$runs, 1213);
        };

        $error = $this->errorFrom(fn () => $this->db->retryOnDeadlock($work, 4));

        self::assertSame(4, $runs);
        self::assertSame('attempt 4', $error?->getMessage());
    }

    public function testDoesNotRetryOtherErrors(): void
    {
        foreach ([new mysqli_sql_exception('duplicate', 1062), new RuntimeException('other', 1213)] as $thrown) {
            $runs = 0;

            $work = function () use ($thrown, &$runs): never {
                $runs++;

                throw $thrown;
            };

            $error = $this->errorFrom(fn () => $this->db->retryOnDeadlock($work));

            self::assertSame($thrown, $error);
            self::assertSame(1, $runs);
        }
    }

    public function testRetriesAtTheOutermostLevelOnly(): void
    {
        $outer = 0;
        $inner = 0;
        $work = function () use (&$inner): never {
            $inner++;

            throw new mysqli_sql_exception('deadlock', 1213);
        };

        $repeated = function () use (&$outer, $work): void {
            $outer++;
            $this->db->transaction(fn () => $this->db->retryOnDeadlock($work));
        };

        $error = $this->errorFrom(fn () => $this->db->retryOnDeadlock($repeated));

        self::assertInstanceOf(mysqli_sql_exception::class, $error);
        self::assertSame(3, $outer);
        self::assertSame(3, $inner);
        self::assertFalse($this->db->inTransaction());
    }

    private function errorFrom(callable $fn): ?Throwable
    {
        try {
            $fn();
        } catch (Throwable $e) {
            return $e;
        }

        return null;
    }

    private function insertAttempt(string $key): int
    {
        return $this->db->execute(
            'INSERT INTO login_attempts (throttle_key, attempted_at) VALUES (?, UTC_TIMESTAMP())',
            [$key]
        );
    }

    private function countAttempts(): int
    {
        return (int) ($this->db->fetchOne('SELECT COUNT(*) AS total FROM login_attempts')['total'] ?? -1);
    }
}
