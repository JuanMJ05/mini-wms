<?php

declare(strict_types=1);

namespace MiniWms\Support\Chart;

use MiniWms\Dto\LocationTotals;
use MiniWms\Dto\ProductStock;

/** Fill widths of the one bar meters, in the order of the rows given. */
final class MeterChart
{
    public const WIDTH = 100;

    /**
     * Available units against the low stock threshold.
     *
     * @param list<ProductStock> $rows
     * @return list<float>
     */
    public static function lowStock(array $rows): array
    {
        return array_map(static fn (ProductStock $row): float
            => AxisScale::length($row->available(), $row->product->lowStockThreshold, self::WIDTH), $rows);
    }

    /**
     * Units on hand against the fullest of the locations.
     *
     * @param list<LocationTotals> $rows
     * @return list<float>
     */
    public static function locations(array $rows): array
    {
        $fullest = 0;
        foreach ($rows as $row) {
            $fullest = max($fullest, $row->units);
        }

        return array_map(static fn (LocationTotals $row): float
            => AxisScale::length($row->units, $fullest, self::WIDTH), $rows);
    }
}
