<?php

declare(strict_types=1);

namespace MiniWms\Support;

use MiniWms\Dto\Aisle;
use MiniWms\Dto\Bin;
use MiniWms\Dto\LocationTotals;
use MiniWms\Dto\Rack;
use MiniWms\Dto\WarehouseMap;

/** Arranges locations into aisles, racks and levels from codes such as A-01-02. */
final class RackLayout
{
    public const STEPS = 4;

    /** @param list<LocationTotals> $locations in any order */
    public static function build(array $locations): WarehouseMap
    {
        usort($locations, static fn (LocationTotals $a, LocationTotals $b): int
            => strnatcmp($a->location->code, $b->location->code));

        $fullest = 0;
        foreach ($locations as $totals) {
            $fullest = max($fullest, $totals->units);
        }

        $aisles = [];
        $others = [];
        foreach ($locations as $totals) {
            $bin = new Bin($totals, self::step($totals->units, $fullest));
            $parts = explode('-', $totals->location->code);
            if (count($parts) !== 3 || in_array('', $parts, true)) {
                $others[] = $bin;
                continue;
            }
            [$aisle, $rack, $level] = $parts;
            $aisles[$aisle][$rack][$level] = $bin;
        }
        uksort($aisles, static fn (int|string $a, int|string $b): int => strnatcmp((string) $a, (string) $b));

        $result = [];
        foreach ($aisles as $aisleName => $racks) {
            $result[] = self::aisle((string) $aisleName, $racks);
        }

        return new WarehouseMap($result, $others, $fullest);
    }

    private static function step(int $units, int $fullest): int
    {
        return $units <= 0 ? 0 : (int) ceil($units * self::STEPS / $fullest);
    }

    /** @param array<int|string, array<int|string, Bin>> $racks */
    private static function aisle(string $name, array $racks): Aisle
    {
        // Every rack gets the same levels, so shelves line up across the aisle.
        $levels = [];
        foreach ($racks as $bins) {
            $levels += $bins;
        }
        $levels = array_map(strval(...), array_keys($levels));
        usort($levels, static fn (string $a, string $b): int => strnatcmp($b, $a));
        uksort($racks, static fn (int|string $a, int|string $b): int => strnatcmp((string) $a, (string) $b));

        $columns = [];
        foreach ($racks as $rackName => $bins) {
            $columns[] = new Rack(
                (string) $rackName,
                array_map(static fn (string $level): ?Bin => $bins[$level] ?? null, $levels),
            );
        }

        return new Aisle($name, $columns);
    }
}
