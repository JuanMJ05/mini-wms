<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use MiniWms\Dto\DailyActivity;
use MiniWms\Dto\DailyStock;
use MiniWms\Dto\LocationTotals;
use MiniWms\Dto\MovementRecord;
use MiniWms\Tests\Support\TickingClock;
use PHPUnit\Framework\Attributes\Test;

/** The figures behind the dashboard, the warehouse map and the product charts. */
final class StockOverviewTest extends InventoryTestCase
{
    #[Test]
    public function stampsMovementsWithTheApplicationClock(): void
    {
        $this->at('2025-03-04 05:06:07');
        $this->stock->receive($this->product('MUG'), $this->location('A-01-01'), 1, null);

        $movement = $this->stock->recentMovements(1)[0];

        self::assertSame('2025-03-04 05:06:07', $movement->createdAt->format('Y-m-d H:i:s'));
    }

    #[Test]
    public function stampsAdjustmentsAndBothTransferRowsWithTheApplicationClock(): void
    {
        $product = $this->product('MUG');
        $from = $this->location('A-01-01');
        $to = $this->location('A-01-02');
        $this->at('2025-03-04 05:06:07');
        $this->stock->adjust($product, $from, 5, 'found', null);
        $this->at('2025-04-05 06:07:08');
        $this->stock->transfer($product, $from, $to, 2, null);

        self::assertSame(
            ['2025-04-05 06:07:08', '2025-04-05 06:07:08', '2025-03-04 05:06:07'],
            $this->timestamps(),
        );
    }

    #[Test]
    public function givesBothRowsOfATransferTheSameTime(): void
    {
        $product = $this->product('MUG');
        $from = $this->location('A-01-01');
        $to = $this->location('A-01-02');
        $stock = $this->stockService($this->db, new TickingClock('2026-01-15 12:00:00'));
        $stock->receive($product, $from, 5, null);

        $stock->transfer($product, $from, $to, 2, null);

        self::assertSame(
            ['2026-01-15 12:00:01', '2026-01-15 12:00:01', '2026-01-15 12:00:00'],
            $this->timestamps(),
        );
    }

    #[Test]
    public function addsUpUnitsInAndOutPerDayWithoutTransfers(): void
    {
        $product = $this->product('MUG');
        $from = $this->location('A-01-01');
        $to = $this->location('A-01-02');

        $this->at('2026-01-13 09:00:00');
        $this->stock->receive($product, $from, 10, null);
        $this->stock->receive($product, $from, 5, null);
        $this->stock->adjust($product, $from, -4, 'count', null);
        $this->stock->transfer($product, $from, $to, 6, null);
        $this->at('2026-01-15 12:00:00');
        $this->stock->adjust($product, $to, 2, 'found', null);

        $days = $this->stock->dailyActivity();

        self::assertCount(14, $days);
        self::assertSame('2026-01-02', $days[0]->day->format('Y-m-d'));
        self::assertSame(['2026-01-13', 15, 4], $this->activity($days[11]));
        self::assertSame(['2026-01-14', 0, 0], $this->activity($days[12]));
        self::assertSame(['2026-01-15', 2, 0], $this->activity($days[13]));
    }

    #[Test]
    public function startsTheFourteenDayWindowAtMidnightUtc(): void
    {
        $product = $this->product('MUG');
        $location = $this->location('A-01-01');
        $this->at('2026-01-01 23:59:59');
        $this->stock->receive($product, $location, 100, null);
        $this->at('2026-01-02 00:00:00');
        $this->stock->receive($product, $location, 7, null);
        $this->at('2026-01-15 23:59:59');
        $this->stock->receive($product, $location, 3, null);

        $days = $this->stock->dailyActivity();

        self::assertSame(10, array_sum(array_map(static fn (DailyActivity $day): int => $day->unitsIn, $days)));
        self::assertSame(7, $days[0]->unitsIn);
        self::assertSame(3, $days[13]->unitsIn);
    }

    #[Test]
    public function rebuildsTheStockOfAProductDayByDay(): void
    {
        $product = $this->product('MUG');
        $other = $this->product('CUP');
        $from = $this->location('A-01-01');
        $to = $this->location('A-01-02');

        $this->at('2025-11-01 10:00:00');
        $this->stock->receive($product, $from, 20, null);
        $this->at('2026-01-10 10:00:00');
        $this->stock->receive($product, $from, 10, null);
        $this->stock->receive($other, $from, 500, null);
        $this->at('2026-01-12 00:00:00');
        $this->stock->transfer($product, $from, $to, 8, null);
        $this->stock->adjust($product, $to, -5, 'count', null);
        $this->at('2026-01-15 12:00:00');

        $series = $this->stock->onHandHistory($this->products->get($product));

        self::assertCount(30, $series);
        self::assertSame('2025-12-17', $series[0]->day->format('Y-m-d'));
        foreach ($series as $day) {
            $ledger = $this->db->fetchOne(
                'SELECT SUM(on_hand_delta) AS total FROM stock_movements WHERE product_id = ? AND created_at < ?',
                [$product, $day->day->modify('+1 day')->format('Y-m-d H:i:s')],
            );
            self::assertSame((int) ($ledger['total'] ?? 0), $day->onHand, $day->day->format('Y-m-d'));
        }
        self::assertSame(25, $series[29]->onHand);
    }

    #[Test]
    public function reportsAFlatZeroSeriesWithoutStock(): void
    {
        $series = $this->stock->onHandHistory($this->products->get($this->product('MUG')));

        self::assertSame(array_fill(0, 30, 0), array_map(static fn (DailyStock $day): int => $day->onHand, $series));
    }

    #[Test]
    public function totalsTheUnitsAndProductsOfEveryLocation(): void
    {
        $mug = $this->product('MUG');
        $cup = $this->product('CUP');
        $first = $this->location('A-01-01');
        $second = $this->location('A-01-02');
        $this->location('A-01-03');
        $this->stock->receive($mug, $first, 4, null);
        $this->stock->receive($cup, $first, 6, null);
        $this->stock->receive($mug, $second, 30, null);
        // A balance that went back to zero does not count as a product.
        $this->stock->adjust($cup, $first, -6, 'count', null);

        $totals = $this->locations->totals();

        self::assertSame(
            [['A-01-01', 4, 1], ['A-01-02', 30, 1], ['A-01-03', 0, 0]],
            array_map(
                static fn (LocationTotals $row): array => [$row->location->code, $row->units, $row->products],
                $totals,
            ),
        );
        self::assertSame(34, array_sum(array_map(static fn (LocationTotals $row): int => $row->units, $totals)));
        self::assertSame(['A-01-02', 'A-01-01'], array_map(
            static fn (LocationTotals $row): string => $row->location->code,
            $this->locations->largestFirst($totals),
        ));
    }

    #[Test]
    public function listsTheNewestMovementsUpToTheLimit(): void
    {
        $product = $this->product('MUG');
        $location = $this->location('A-01-01');
        foreach (range(1, 10) as $quantity) {
            $this->stock->receive($product, $location, $quantity, null);
        }

        $recent = $this->stock->recentMovements(8);

        self::assertSame(
            [10, 9, 8, 7, 6, 5, 4, 3],
            array_map(static fn (MovementRecord $movement): int => $movement->onHandDelta, $recent),
        );
        self::assertSame([], $this->stock->recentMovements(0));
    }

    /** @return list<string> creation times of the ledger rows, newest first */
    private function timestamps(): array
    {
        return array_map(
            static fn (MovementRecord $movement): string => $movement->createdAt->format('Y-m-d H:i:s'),
            $this->stock->recentMovements(10),
        );
    }

    private function at(string $time): void
    {
        $this->clock->set($time);
    }

    /** @return array{string, int, int} */
    private function activity(DailyActivity $day): array
    {
        return [$day->day->format('Y-m-d'), $day->unitsIn, $day->unitsOut];
    }
}
