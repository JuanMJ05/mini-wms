<?php

declare(strict_types=1);

namespace MiniWms\Core;

use DateTimeImmutable;

interface Clock
{
    /** Always in UTC. */
    public function now(): DateTimeImmutable;
}
