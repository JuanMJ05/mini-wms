<?php

declare(strict_types=1);

namespace MiniWms\Tests\Unit\Support;

use MiniWms\Support\LockFile;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LockFileTest extends TestCase
{
    private string $path;

    protected function setUp(): void
    {
        $this->path = sys_get_temp_dir() . '/lock-' . bin2hex(random_bytes(6)) . '.lock';
    }

    protected function tearDown(): void
    {
        if (is_file($this->path)) {
            unlink($this->path);
        }
    }

    #[Test]
    public function aSecondHolderIsTurnedAwayUntilTheFirstLetsGo(): void
    {
        $first = LockFile::acquire($this->path);

        self::assertNotNull($first);
        self::assertNull(LockFile::acquire($this->path));
        [$process, $pipes, $answer] = $this->holder();
        self::assertSame("busy\n", $answer);
        fclose($pipes[0]);
        proc_close($process);

        unset($first);
        self::assertNotNull(LockFile::acquire($this->path));
    }

    #[Test]
    public function theLockIsFreedWhenItsProcessDies(): void
    {
        [$process, $pipes, $answer] = $this->holder();
        self::assertSame("locked\n", $answer);
        self::assertNull(LockFile::acquire($this->path));

        proc_terminate($process, 9);
        proc_close($process);

        self::assertNotNull(LockFile::acquire($this->path));
    }

    /** As root this passes either way; it matters for any other user. */
    #[Test]
    public function locksAFileItMayOnlyRead(): void
    {
        touch($this->path);
        chmod($this->path, 0444);

        self::assertNotNull(LockFile::acquire($this->path));
    }

    /** @return array{resource, array<int, resource>, string|false} process, pipes and its answer */
    private function holder(): array
    {
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__, 2) . '/Support/lock_holder.php', $this->path],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);

        return [$process, $pipes, fgets($pipes[1])];
    }
}
