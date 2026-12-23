<?php

declare(strict_types=1);

namespace MiniWms\Support\Chart;

use MiniWms\Dto\DailyActivity;

/** Units in and out per day, as two bars side by side. The view box stretches to its container. */
final readonly class ActivityChart
{
    public const WIDTH = 1000;
    public const HEIGHT = 200;

    /** @param list<BarDay> $days */
    private function __construct(
        public array $days,
        public int $max,
        public int $totalIn,
        public int $totalOut,
    ) {
    }

    /** @param list<DailyActivity> $activity oldest first */
    public static function from(array $activity): self
    {
        $largest = 0;
        $totalIn = 0;
        $totalOut = 0;
        foreach ($activity as $day) {
            $largest = max($largest, $day->unitsIn, $day->unitsOut);
            $totalIn += $day->unitsIn;
            $totalOut += $day->unitsOut;
        }
        $max = AxisScale::niceMax($largest);

        $slot = self::WIDTH / max(1, count($activity));
        $width = round($slot * 0.34, 2);
        $bar = static function (float $x, int $value) use ($max, $width): Rect {
            $height = AxisScale::length($value, $max, self::HEIGHT);

            return new Rect(round($x, 2), round(self::HEIGHT - $height, 2), $width, $height);
        };

        $days = [];
        foreach ($activity as $index => $day) {
            $left = $index * $slot + $slot * 0.14;
            $days[] = new BarDay($day, $bar($left, $day->unitsIn), $bar($left + $slot * 0.38, $day->unitsOut));
        }

        return new self($days, $max, $totalIn, $totalOut);
    }

    public function isEmpty(): bool
    {
        return $this->totalIn === 0 && $this->totalOut === 0;
    }
}
