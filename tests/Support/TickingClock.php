<?php

declare(strict_types=1);

namespace MiniWms\Tests\Support;

use DateTimeImmutable;
use DateTimeZone;
use MiniWms\Core\Clock;

/** Moves one second forward on every read, so two reads never give the same time. */
final class TickingClock implements Clock
{
    private DateTimeImmutable $next;

    public function __construct(string $start = '2026-01-15 12:00:00')
    {
        $this->next = new DateTimeImmutable($start, new DateTimeZone('UTC'));
    }

    public function now(): DateTimeImmutable
    {
        $now = $this->next;
        $this->next = $now->modify('+1 second');

        return $now;
    }
}
