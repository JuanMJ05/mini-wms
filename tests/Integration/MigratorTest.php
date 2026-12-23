<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use MiniWms\Core\Migrator;
use mysqli_sql_exception;
use RuntimeException;

final class MigratorTest extends DatabaseTestCase
{
    private const VERSIONS = ['9001_migrator_scratch', '9002_migrator_scratch_row'];

    private string $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->directory = sys_get_temp_dir() . '/migrator-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->dropScratch();
    }

    protected function tearDown(): void
    {
        array_map('unlink', glob($this->directory . '/*') ?: []);
        rmdir($this->directory);
        $this->dropScratch();

        parent::tearDown();
    }

    public function testAppliesPendingFilesOnlyOnce(): void
    {
        $this->write(
            '9001_migrator_scratch.sql',
            'CREATE TABLE migrator_scratch (id INT); INSERT INTO migrator_scratch VALUES (1);'
        );
        $this->write('9002_migrator_scratch_row.sql', 'INSERT INTO migrator_scratch VALUES (2);');
        $migrator = new Migrator($this->db, $this->directory);

        self::assertSame(self::VERSIONS, $migrator->migrate());
        self::assertSame([], $migrator->migrate());
        self::assertCount(2, $this->db->fetchAll('SELECT id FROM migrator_scratch'));
    }

    public function testRejectsAnInvalidFileName(): void
    {
        $this->write('9001_migrator_scratch.sql', 'CREATE TABLE migrator_scratch (id INT);');
        $this->write('bad-name.sql', 'SELECT 1;');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('bad-name.sql');

        (new Migrator($this->db, $this->directory))->migrate();
    }

    public function testFailingStatementIsReportedAndNotRecorded(): void
    {
        $this->write('9001_migrator_scratch.sql', 'SELECT 1; INSERT INTO missing_table VALUES (1);');

        try {
            (new Migrator($this->db, $this->directory))->migrate();
            self::fail('A failing statement must throw.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString(self::VERSIONS[0], $e->getMessage());
            self::assertInstanceOf(mysqli_sql_exception::class, $e->getPrevious());
            self::assertNull($this->db->fetchOne(
                'SELECT version FROM schema_migrations WHERE version = ?',
                [self::VERSIONS[0]]
            ));
        }
    }

    private function write(string $name, string $sql): void
    {
        file_put_contents($this->directory . '/' . $name, $sql);
    }

    private function dropScratch(): void
    {
        $this->db->execute('DROP TABLE IF EXISTS migrator_scratch');
        $this->db->execute('DELETE FROM schema_migrations WHERE version IN (?, ?)', self::VERSIONS);
    }
}
