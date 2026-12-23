<?php

declare(strict_types=1);

use MiniWms\Support\Chart\StockLineChart;

/** @var StockLineChart $history */

$points = $history->points;
$first = $points[0]->stock;
$middle = $points[intdiv(count($points), 2)]->stock;
$latest = $points[count($points) - 1];
?>
<figure class="chart">
    <figcaption class="chart__caption">
        <span>Units at the end of each day (UTC). Now <?= e($latest->stock->onHand) ?>.</span>
    </figcaption>
    <div class="chart__plot">
        <div class="chart__y" aria-hidden="true">
            <span><?= e($history->max) ?></span>
            <span><?= e(intdiv($history->max, 2)) ?></span>
            <span>0</span>
        </div>
        <svg class="chart__svg chart__svg--line" viewBox="0 0 <?= e(StockLineChart::WIDTH) ?> <?= e(
            StockLineChart::HEIGHT
        ) ?>" preserveAspectRatio="none" role="img" aria-label="Units on hand over the last 30 days">
            <path class="chart__grid" d="M0 0H1000M0 80H1000M0 160H1000"/>
            <path class="chart__area" d="<?= e($history->area) ?>"/>
            <path class="chart__line" d="<?= e($history->line) ?>"/>
            <path class="chart__dot" d="M<?= e($latest->x) ?> <?= e($latest->y) ?>h0"/>
            <?php foreach ($points as $point) : ?>
                <rect class="chart__hit" x="<?= e($point->slot->x) ?>" y="<?= e($point->slot->y) ?>"
                    width="<?= e($point->slot->width) ?>" height="<?= e($point->slot->height) ?>">
                    <title><?= e($point->stock->day->format('j M') . ': ' . $point->stock->onHand) ?> on hand</title>
                </rect>
            <?php endforeach; ?>
        </svg>
        <div class="chart__x chart__x--ends" aria-hidden="true">
            <span><?= e($first->day->format('j M')) ?></span>
            <span><?= e($middle->day->format('j M')) ?></span>
            <span><?= e($latest->stock->day->format('j M')) ?></span>
        </div>
    </div>
    <details class="chart__data">
        <summary>Show the numbers</summary>
        <table class="table">
            <thead>
                <tr>
                    <th scope="col">Day</th>
                    <th scope="col" class="num">On hand</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($points as $point) : ?>
                    <tr>
                        <th scope="row"><?= e($point->stock->day->format('j M')) ?></th>
                        <td class="num"><?= e($point->stock->onHand) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </details>
</figure>
