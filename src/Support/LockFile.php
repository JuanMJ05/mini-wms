<?php

declare(strict_types=1);

namespace MiniWms\Support;

use RuntimeException;

/**
 * An exclusive lock on a file, so a script does not run twice at once. It lasts as long as the
 * object, and the system releases it when the process ends for any reason.
 */
final class LockFile
{
    /** @param resource $handle */
    private function __construct(private readonly mixed $handle)
    {
    }

    /** @return self|null null when another process holds the lock; this never waits */
    public static function acquire(string $path): ?self
    {
        $directory = dirname($path);
        if (!is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }
        // A lock file made by another user, root through "docker compose exec" for example, cannot
        // be opened for writing, but reading is enough to lock it.
        $handle = @fopen($path, 'c') ?: @fopen($path, 'r');
        if ($handle === false) {
            throw new RuntimeException('Cannot open the lock file ' . $path);
        }
        if (!flock($handle, LOCK_EX | LOCK_NB, $wouldBlock)) {
            fclose($handle);
            if ($wouldBlock !== 1) {
                throw new RuntimeException('Cannot lock the file ' . $path);
            }

            return null;
        }

        return new self($handle);
    }

    public function __destruct()
    {
        fclose($this->handle);
    }
}
