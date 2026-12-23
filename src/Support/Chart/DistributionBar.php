<?php

declare(strict_types=1);

namespace MiniWms\Support\Chart;

use MiniWms\Dto\LocationStock;

/** How the on hand stock of a product is split between locations. */
final class DistributionBar
{
    public const WIDTH = 1000;

    private const GAP = 3;
    private const MIN_WIDTH = 8;
    private const SHADES = 5;

    /**
     * @param list<LocationStock> $levels
     * @return list<Segment> largest first, without locations that hold nothing
     */
    public static function segments(array $levels): array
    {
        $levels = array_values(array_filter($levels, static fn (LocationStock $level): bool => $level->onHand > 0));
        usort($levels, static fn (LocationStock $a, LocationStock $b): int
            => [$b->onHand, $a->location->code] <=> [$a->onHand, $b->location->code]);

        $total = 0;
        foreach ($levels as $level) {
            $total += $level->onHand;
        }

        // Every segment first gets a width that can be seen, and only the rest is shared out. With
        // very many locations both the gap and that width shrink so the bar still holds them all.
        $count = count($levels);
        $slot = self::WIDTH / max(1, $count);
        $gap = min(self::GAP, $slot / 4);
        $minimum = min(self::MIN_WIDTH, $slot - $gap);
        $shared = self::WIDTH - $gap * ($count - 1) - $minimum * $count;
        $percents = self::percents($levels, $total);

        $segments = [];
        $x = 0.0;
        foreach ($levels as $index => $level) {
            $width = $index === $count - 1
                ? round(self::WIDTH - $x, 2)
                : round($minimum + $level->onHand / $total * $shared, 2);
            $segments[] = new Segment($level, $x, $width, $percents[$index], $index % self::SHADES + 1);
            $x = round($x + $width + $gap, 2);
        }

        return $segments;
    }

    /**
     * Whole percentages that add up to 100: each share is rounded down, then the points left over
     * go to the shares that lost the most.
     *
     * @param list<LocationStock> $levels
     * @return list<int>
     */
    private static function percents(array $levels, int $total): array
    {
        $percents = [];
        $remainders = [];
        foreach ($levels as $level) {
            $percents[] = intdiv($level->onHand * 100, $total);
            $remainders[] = $level->onHand * 100 % $total;
        }

        arsort($remainders);
        $missing = $levels === [] ? 0 : 100 - array_sum($percents);
        foreach (array_slice(array_keys($remainders), 0, $missing) as $index) {
            $percents[$index]++;
        }

        return array_values($percents);
    }
}
