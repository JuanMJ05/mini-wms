<?php

declare(strict_types=1);

namespace MiniWms\Support\Chart;

use MiniWms\Dto\DailyStock;

/** Units on hand at the end of each day, as a line over an area. */
final readonly class StockLineChart
{
    public const WIDTH = 1000;
    public const HEIGHT = 160;

    /** @param list<LinePoint> $points */
    private function __construct(
        public array $points,
        public int $max,
        public string $line,
        public string $area,
    ) {
    }

    /** @param list<DailyStock> $series oldest first */
    public static function from(array $series): self
    {
        $largest = 0;
        foreach ($series as $day) {
            $largest = max($largest, $day->onHand);
        }
        $max = AxisScale::niceMax($largest);
        $slot = self::WIDTH / max(1, count($series));

        $points = [];
        $path = [];
        foreach ($series as $index => $day) {
            $x = round(($index + 0.5) * $slot, 2);
            $y = round(self::HEIGHT - max(0, $day->onHand) / $max * self::HEIGHT, 2);
            $strip = new Rect(round($index * $slot, 2), 0, round($slot, 2), self::HEIGHT);
            $points[] = new LinePoint($day, $x, $y, $strip);
            $path[] = $x . ' ' . $y;
        }

        if ($points === []) {
            return new self([], $max, '', '');
        }

        $line = 'M' . implode(' L', $path);
        $first = $points[0]->x;
        $last = $points[count($points) - 1]->x;
        $area = $line . ' L' . $last . ' ' . self::HEIGHT . ' L' . $first . ' ' . self::HEIGHT . ' Z';

        return new self($points, $max, $line, $area);
    }

    public function isEmpty(): bool
    {
        foreach ($this->points as $point) {
            if ($point->stock->onHand > 0) {
                return false;
            }
        }

        return true;
    }
}
