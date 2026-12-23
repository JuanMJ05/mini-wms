<?php

declare(strict_types=1);

use MiniWms\Support\Chart\DistributionBar;

/** @var non-empty-list<MiniWms\Support\Chart\Segment> $segments */

?>
<figure class="chart distribution">
    <figcaption class="visually-hidden">How the units on hand are split between locations</figcaption>
    <svg class="distribution__bar" viewBox="0 0 <?= e(DistributionBar::WIDTH) ?> 20" preserveAspectRatio="none"
        role="img" aria-label="Share of units on hand per location">
        <?php foreach ($segments as $segment) : ?>
            <rect class="shade--<?= e($segment->shade) ?>" x="<?= e($segment->x) ?>" y="0"
                width="<?= e($segment->width) ?>" height="20">
                <title><?= e($segment->level->location->code . ': ' . $segment->level->onHand) ?> units</title>
            </rect>
        <?php endforeach; ?>
    </svg>
    <ul class="legend">
        <?php foreach ($segments as $segment) : ?>
            <li>
                <svg class="swatch" viewBox="0 0 10 10" width="10" height="10" aria-hidden="true" focusable="false">
                    <rect class="shade--<?= e($segment->shade) ?>" width="10" height="10"/>
                </svg>
                <span class="mono"><?= e($segment->level->location->code) ?></span>
                <span><?= e($segment->level->onHand) ?> (<?= e($segment->percentLabel()) ?>)</span>
            </li>
        <?php endforeach; ?>
    </ul>
</figure>
