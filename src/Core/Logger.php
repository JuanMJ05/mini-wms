<?php

declare(strict_types=1);

namespace MiniWms\Core;

/** Pass ids in the context, never secrets or personal data. */
final class Logger
{
    public function __construct(
        private readonly string $file,
        private readonly Clock $clock,
    ) {
    }

    /** @param array<string, int|string|bool|list<string>|null> $context */
    public function info(string $message, array $context = []): void
    {
        $this->write('INFO', $message, $context);
    }

    /** @param array<string, int|string|bool|list<string>|null> $context */
    public function warning(string $message, array $context = []): void
    {
        $this->write('WARNING', $message, $context);
    }

    /** @param array<string, int|string|bool|list<string>|null> $context */
    public function error(string $message, array $context = []): void
    {
        $this->write('ERROR', $message, $context);
    }

    /** @param array<string, int|string|bool|list<string>|null> $context */
    private function write(string $level, string $message, array $context): void
    {
        $line = sprintf(
            "[%s] %s %s %s\n",
            $this->clock->now()->format('Y-m-d\TH:i:s\Z'),
            $level,
            str_replace(["\r", "\n"], ' ', $message),
            json_encode((object) $context, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR),
        );

        $directory = dirname($this->file);
        if (!is_dir($directory)) {
            @mkdir($directory, 0775, true);
        }
        // The warnings are suppressed because the failure is handled: stderr reaches the container logs.
        if (@file_put_contents($this->file, $line, FILE_APPEND | LOCK_EX) === false) {
            error_log(rtrim($line));
        }
    }
}
