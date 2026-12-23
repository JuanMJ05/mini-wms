<?php

declare(strict_types=1);

namespace MiniWms\Support\Chart;

/** A rectangle in the coordinates of an SVG view box. */
final readonly class Rect
{
    public function __construct(
        public float $x,
        public float $y,
        public float $width,
        public float $height,
    ) {
    }
}
