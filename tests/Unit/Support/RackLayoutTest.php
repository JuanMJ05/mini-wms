<?php

declare(strict_types=1);

namespace MiniWms\Tests\Unit\Support;

use MiniWms\Dto\Aisle;
use MiniWms\Dto\Bin;
use MiniWms\Dto\Location;
use MiniWms\Dto\LocationTotals;
use MiniWms\Dto\Rack;
use MiniWms\Support\RackLayout;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RackLayoutTest extends TestCase
{
    #[Test]
    public function sortsAislesAndRacksByNumberAndPutsTheHighestLevelOnTop(): void
    {
        $map = RackLayout::build($this->locations([
            'B-01-1' => 0, 'A-10-1' => 0, 'A-2-10' => 0, 'A-2-9' => 0, 'A-2-1' => 0,
        ]));

        self::assertSame(['A', 'B'], array_map(static fn (Aisle $aisle): string => $aisle->name, $map->aisles));
        $racks = $map->aisles[0]->racks;
        self::assertSame(['2', '10'], array_map(static fn (Rack $rack): string => $rack->name, $racks));
        self::assertSame(['A-2-10', 'A-2-9', 'A-2-1'], $this->codes($racks[0]->slots));
    }

    #[Test]
    public function leavesAGapWhereARackHasNoBinOnALevel(): void
    {
        $map = RackLayout::build($this->locations(['A-01-01' => 0, 'A-01-03' => 0, 'A-02-02' => 0]));

        [$first, $second] = $map->aisles[0]->racks;
        self::assertSame(['A-01-03', null, 'A-01-01'], $this->codes($first->slots));
        self::assertSame([null, 'A-02-02', null], $this->codes($second->slots));
    }

    #[Test]
    public function treatsRacksThatDifferOnlyByALeadingZeroAsDifferent(): void
    {
        $map = RackLayout::build($this->locations(['A-2-1' => 0, 'A-02-2' => 0]));

        $racks = $map->aisles[0]->racks;
        self::assertSame(['02', '2'], array_map(static fn (Rack $rack): string => $rack->name, $racks));
        self::assertSame(['A-02-2', null], $this->codes($racks[0]->slots));
        self::assertSame([null, 'A-2-1'], $this->codes($racks[1]->slots));
    }

    #[Test]
    public function keepsOtherCodesApart(): void
    {
        $map = RackLayout::build($this->locations(['DOCK' => 0, 'A-1' => 0, 'A-1-2-3' => 0, 'A--1' => 0]));

        self::assertSame([], $map->aisles);
        self::assertSame(['A--1', 'A-1', 'A-1-2-3', 'DOCK'], $this->codes($map->others));
    }

    #[Test]
    public function gradesBinsAgainstTheFullestLocation(): void
    {
        $map = RackLayout::build($this->locations(['E' => 0, 'F' => 1, 'G' => 100, 'H' => 101, 'I' => 400]));

        self::assertSame(400, $map->fullest);
        self::assertSame([0, 1, 1, 2, 4], array_map(static fn (Bin $bin): int => $bin->step, $map->others));
    }

    #[Test]
    public function handlesNoLocationsAndOnlyEmptyOnes(): void
    {
        self::assertSame(0, RackLayout::build([])->fullest);
        self::assertSame(0, RackLayout::build($this->locations(['A' => 0]))->others[0]->step);
    }

    /**
     * @param array<string, int> $units units on hand by code
     * @return list<LocationTotals>
     */
    private function locations(array $units): array
    {
        $totals = [];
        foreach ($units as $code => $count) {
            $totals[] = new LocationTotals(new Location(count($totals) + 1, $code, null, true), $count, 0);
        }

        return $totals;
    }

    /**
     * @param list<?Bin> $bins
     * @return list<?string>
     */
    private function codes(array $bins): array
    {
        return array_map(static fn (?Bin $bin): ?string => $bin?->totals->location->code, $bins);
    }
}
