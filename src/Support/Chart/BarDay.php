<?php

declare(strict_types=1);

namespace MiniWms\Support\Chart;

use MiniWms\Dto\DailyActivity;

final readonly class BarDay
{
    public function __construct(
        public DailyActivity $activity,
        public Rect $in,
        public Rect $out,
    ) {
    }
}
