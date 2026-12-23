<?php

declare(strict_types=1);

namespace MiniWms\Tests\Support;

use DateTimeImmutable;
use DateTimeZone;
use MiniWms\Core\Clock;

final class FixedClock implements Clock
{
    private DateTimeImmutable $now;

    public function __construct(string $time = '2026-01-15 12:00:00')
    {
        $this->now = new DateTimeImmutable($time, new DateTimeZone('UTC'));
    }

    public function now(): DateTimeImmutable
    {
        return $this->now;
    }

    public function set(string $time): void
    {
        $this->now = new DateTimeImmutable($time, new DateTimeZone('UTC'));
    }

    /** @param string $modifier Relative format, e.g. "+16 minutes". */
    public function advance(string $modifier): void
    {
        $this->now = new DateTimeImmutable(
            $this->now->format('Y-m-d H:i:s.u') . ' ' . $modifier,
            new DateTimeZone('UTC'),
        );
    }
}
