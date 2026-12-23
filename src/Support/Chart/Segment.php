<?php

declare(strict_types=1);

namespace MiniWms\Support\Chart;

use MiniWms\Dto\LocationStock;

final readonly class Segment
{
    /** @param int $shade 1 to 5, repeating */
    public function __construct(
        public LocationStock $level,
        public float $x,
        public float $width,
        public int $percent,
        public int $shade,
    ) {
    }

    /** A segment always holds something, so a whole number of zero means a very small share. */
    public function percentLabel(): string
    {
        return $this->percent === 0 ? '<1%' : $this->percent . '%';
    }
}
