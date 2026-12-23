<?php

declare(strict_types=1);

namespace MiniWms\Support;

/** CSV rows that are safe to open in a spreadsheet. */
final class Csv
{
    /**
     * @param resource $stream
     * @param list<string|int> $cells
     */
    public static function writeRow($stream, array $cells): void
    {
        fputcsv($stream, array_map(self::cell(...), $cells), escape: '');
    }

    /** A spreadsheet runs a text that starts like this as a formula; the quote keeps it text. */
    private static function cell(string|int $cell): string|int
    {
        return is_string($cell) && preg_match('/^[=+\-@\t\r]/', $cell) === 1 ? "'" . $cell : $cell;
    }
}
