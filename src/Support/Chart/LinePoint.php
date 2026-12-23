<?php

declare(strict_types=1);

namespace MiniWms\Support\Chart;

use MiniWms\Dto\DailyStock;

final readonly class LinePoint
{
    /** @param Rect $slot the full height strip of this day, used for its tooltip */
    public function __construct(
        public DailyStock $stock,
        public float $x,
        public float $y,
        public Rect $slot,
    ) {
    }
}
