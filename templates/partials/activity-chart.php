<?php

declare(strict_types=1);

use MiniWms\Support\Chart\ActivityChart;

/** @var ActivityChart $activity */

$first = $activity->days[0]->activity->day;
$last = $activity->days[count($activity->days) - 1]->activity->day;
?>
<figure class="chart">
    <figcaption class="chart__caption">
        <span><?= e($first->format('j M')) ?> to <?= e($last->format('j M')) ?>, UTC. Transfers are not counted.</span>
        <span class="legend">
            <span><span class="swatch swatch--in" aria-hidden="true"></span> In <?= e($activity->totalIn) ?></span>
            <span><span class="swatch swatch--out" aria-hidden="true"></span> Out <?= e($activity->totalOut) ?></span>
        </span>
    </figcaption>
    <div class="chart__plot">
        <div class="chart__y" aria-hidden="true">
            <span><?= e($activity->max) ?></span>
            <span><?= e(intdiv($activity->max, 2)) ?></span>
            <span>0</span>
        </div>
        <svg class="chart__svg chart__svg--bars" viewBox="0 0 <?= e(ActivityChart::WIDTH) ?> <?= e(
            ActivityChart::HEIGHT
        ) ?>" preserveAspectRatio="none" role="img" aria-label="Units in and out per day">
            <path class="chart__grid" d="M0 0H1000M0 100H1000M0 200H1000"/>
            <?php foreach ($activity->days as $day) : ?>
                <?php foreach (
                    [['in', $day->in, $day->activity->unitsIn], ['out', $day->out, $day->activity->unitsOut]]
                    as [$series, $rect, $units]
                ) : ?>
                    <?php if ($units > 0) : ?>
                        <rect class="chart__bar chart__bar--<?= e($series) ?>" x="<?= e($rect->x) ?>"
                            y="<?= e($rect->y) ?>" width="<?= e($rect->width) ?>" height="<?= e($rect->height) ?>">
                            <title><?= e($day->activity->day->format('j M') . ': ' . $units . ' ' . $series) ?></title>
                        </rect>
                    <?php endif; ?>
                <?php endforeach; ?>
            <?php endforeach; ?>
        </svg>
        <div class="chart__x chart__x--slots" aria-hidden="true">
            <?php foreach ($activity->days as $day) : ?>
                <span><?= e($day->activity->day->format('j')) ?></span>
            <?php endforeach; ?>
        </div>
    </div>
    <details class="chart__data">
        <summary>Show the numbers</summary>
        <table class="table">
            <thead>
                <tr>
                    <th scope="col">Day</th>
                    <th scope="col" class="num">Units in</th>
                    <th scope="col" class="num">Units out</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($activity->days as $day) : ?>
                    <tr>
                        <th scope="row"><?= e($day->activity->day->format('j M')) ?></th>
                        <td class="num"><?= e($day->activity->unitsIn) ?></td>
                        <td class="num"><?= e($day->activity->unitsOut) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </details>
</figure>
