<?php

declare(strict_types=1);

namespace MiniWms\Support\Chart;

final class AxisScale
{
    /**
     * The axis maximum for a largest value: a readable number at or above it, whose half is a
     * whole number so the middle gridline can be labelled.
     */
    public static function niceMax(int $value): int
    {
        if ($value <= 2) {
            return 2;
        }

        for ($magnitude = 1;; $magnitude *= 10) {
            foreach ($magnitude === 1 ? [4, 6, 8, 10] : [2, 4, 5, 6, 8, 10] as $step) {
                if ($value <= $step * $magnitude) {
                    return $step * $magnitude;
                }
            }
        }
    }

    /** The share of $length that $value takes of $max. A value above zero stays visible. */
    public static function length(int $value, int $max, float $length, float $minimum = 2.0): float
    {
        if ($value <= 0 || $max <= 0) {
            return 0.0;
        }

        return round(max($minimum, min(1, $value / $max) * $length), 2);
    }
}
