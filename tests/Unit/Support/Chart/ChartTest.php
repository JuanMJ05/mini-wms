<?php

declare(strict_types=1);

namespace MiniWms\Tests\Unit\Support\Chart;

use DateTimeImmutable;
use MiniWms\Dto\DailyActivity;
use MiniWms\Dto\DailyStock;
use MiniWms\Dto\Location;
use MiniWms\Dto\LocationStock;
use MiniWms\Support\Chart\ActivityChart;
use MiniWms\Support\Chart\AxisScale;
use MiniWms\Support\Chart\DistributionBar;
use MiniWms\Support\Chart\Segment;
use MiniWms\Support\Chart\StockLineChart;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ChartTest extends TestCase
{
    /** @return iterable<int, array{int, int}> */
    public static function axisMaximums(): iterable
    {
        $cases = [0 => 2, 1 => 2, 3 => 4, 7 => 8, 9 => 10, 11 => 20, 41 => 50, 100 => 100, 101 => 200, 913 => 1000];
        foreach ($cases as $value => $max) {
            yield $value => [$value, $max];
        }
    }

    #[Test]
    #[DataProvider('axisMaximums')]
    public function roundsTheAxisUpToAReadableNumber(int $value, int $max): void
    {
        self::assertSame($max, AxisScale::niceMax($value));
    }

    #[Test]
    public function drawsNoBarsForQuietDays(): void
    {
        $chart = ActivityChart::from([$this->day(0, 0), $this->day(0, 0)]);

        self::assertTrue($chart->isEmpty());
        self::assertSame(2, $chart->max);
        self::assertSame(0.0, $chart->days[1]->in->height);
        self::assertSame((float) ActivityChart::HEIGHT, $chart->days[1]->out->y);
    }

    #[Test]
    public function placesTheTwoBarsOfASingleDay(): void
    {
        $chart = ActivityChart::from([$this->day(100, 50)]);
        $day = $chart->days[0];

        self::assertFalse($chart->isEmpty());
        self::assertSame([100, 50], [$chart->totalIn, $chart->totalOut]);
        self::assertSame([200.0, 0.0], [$day->in->height, $day->in->y]);
        self::assertSame([100.0, 100.0], [$day->out->height, $day->out->y]);
        self::assertSame(340.0, $day->in->width);
        self::assertSame(140.0, $day->in->x);
        self::assertSame(520.0, $day->out->x);
    }

    #[Test]
    public function keepsSmallBarsVisibleNextToALargeOutlier(): void
    {
        $chart = ActivityChart::from([$this->day(100000, 0), $this->day(1, 0)]);

        self::assertSame(100000, $chart->max);
        self::assertSame(2.0, $chart->days[1]->in->height);
        self::assertSame(0.0, $chart->days[1]->out->height);
    }

    #[Test]
    public function drawsTheStockLineAndItsArea(): void
    {
        $chart = StockLineChart::from([$this->stock(0), $this->stock(10)]);

        self::assertSame(10, $chart->max);
        self::assertSame('M250 160 L750 0', $chart->line);
        self::assertSame('M250 160 L750 0 L750 160 L250 160 Z', $chart->area);
        self::assertSame(500.0, $chart->points[1]->slot->x);
        self::assertFalse($chart->isEmpty());
        self::assertTrue(StockLineChart::from([$this->stock(0)])->isEmpty());
        self::assertSame('', StockLineChart::from([])->line);
    }

    #[Test]
    public function splitsTheBarByShareLargestFirst(): void
    {
        $segments = DistributionBar::segments([$this->level('A', 25), $this->level('B', 0), $this->level('C', 75)]);

        self::assertSame(['C', 'A'], array_map(
            static fn (Segment $segment): string => $segment->level->location->code,
            $segments,
        ));
        self::assertSame([75, 25], [$segments[0]->percent, $segments[1]->percent]);
        self::assertSame(743.75, $segments[0]->width);
        self::assertSame([746.75, 253.25], [$segments[1]->x, $segments[1]->width]);
        self::assertSame([], DistributionBar::segments([]));
    }

    /** @return iterable<string, array{list<int>, list<string>}> */
    public static function distributions(): iterable
    {
        yield 'one tiny share' => [[99999, 1], ['100%', '<1%']];
        yield 'several tiny shares' => [[10000, 1, 1, 1], ['100%', '<1%', '<1%', '<1%']];
        yield 'thirds' => [[1, 1, 1], ['34%', '33%', '33%']];
        yield 'five and six ones' => [[5, 1, 1, 1, 1, 1, 1], ['46%', '9%', '9%', '9%', '9%', '9%', '9%']];
        yield 'a single location' => [[7], ['100%']];
        yield 'more locations than minimum widths fit' => [array_fill(0, 200, 1), [
            ...array_fill(0, 100, '1%'),
            ...array_fill(0, 100, '<1%'),
        ]];
    }

    /**
     * @param list<int> $quantities largest first
     * @param list<string> $labels
     */
    #[Test]
    #[DataProvider('distributions')]
    public function fitsEverySegmentIntoTheBar(array $quantities, array $labels): void
    {
        $levels = [];
        foreach ($quantities as $index => $quantity) {
            $levels[] = $this->level(sprintf('L%03d', $index), $quantity);
        }

        $segments = DistributionBar::segments($levels);

        self::assertSame($labels, array_map(
            static fn (Segment $segment): string => $segment->percentLabel(),
            $segments,
        ));
        self::assertSame(100, array_sum(array_map(static fn (Segment $segment): int => $segment->percent, $segments)));
        $end = 0.0;
        foreach ($segments as $segment) {
            self::assertGreaterThanOrEqual($end, $segment->x);
            self::assertGreaterThanOrEqual(min(8.0, 500 / count($segments)), $segment->width);
            $end = $segment->x + $segment->width;
        }
        self::assertSame(0.0, $segments[0]->x);
        self::assertEqualsWithDelta(DistributionBar::WIDTH, $end, 0.001);
    }

    private function day(int $in, int $out): DailyActivity
    {
        return new DailyActivity(new DateTimeImmutable('2026-01-15'), $in, $out);
    }

    private function stock(int $onHand): DailyStock
    {
        return new DailyStock(new DateTimeImmutable('2026-01-15'), $onHand);
    }

    private function level(string $code, int $onHand): LocationStock
    {
        return new LocationStock(new Location(1, $code, null, true), $onHand, 0);
    }
}
