<?php

declare(strict_types=1);

namespace MiniWms\Support;

use InvalidArgumentException;

/** Money is integer cents everywhere; no float is ever involved. */
final class Money
{
    public static function parse(string $input): int
    {
        if (preg_match('/^(\d+)(?:\.(\d{1,2}))?$/D', trim($input), $matches) !== 1) {
            throw new InvalidArgumentException('Not a valid amount.');
        }

        // The cast saturates at PHP_INT_MAX for longer input, so the limit check still holds.
        $units = (int) $matches[1];
        if ($units > intdiv(PHP_INT_MAX - 99, 100)) {
            throw new InvalidArgumentException('The amount is too large.');
        }

        return $units * 100 + (int) str_pad($matches[2] ?? '', 2, '0');
    }

    public static function format(int $cents): string
    {
        return sprintf('%s%d.%02d', $cents < 0 ? '-' : '', abs(intdiv($cents, 100)), abs($cents % 100));
    }
}
