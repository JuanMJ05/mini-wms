<?php

declare(strict_types=1);

/** @var MiniWms\Dto\Bin $bin */

$location = $bin->totals->location;
$classes = 'bin bin--step' . $bin->step . ($location->isActive ? '' : ' bin--inactive');
?>
<a class="<?= e($classes) ?>" href="/locations/<?= e($location->id) ?>">
    <span class="bin__code mono"><?= e($location->code) ?></span>
    <span class="bin__units">
        <?php if ($bin->totals->units === 0) : ?>
            Empty
        <?php else : ?>
            <?= e($bin->totals->units) ?> <?= $bin->totals->units === 1 ? 'unit' : 'units' ?>
        <?php endif; ?>
    </span>
    <span class="bin__meta">
        <?php if (!$location->isActive) : ?>
            Inactive
        <?php else : ?>
            <?= e($bin->totals->products) ?> <?= $bin->totals->products === 1 ? 'product' : 'products' ?>
        <?php endif; ?>
    </span>
    <span class="gauge gauge--<?= e($bin->step) ?>" aria-hidden="true"><i></i><i></i><i></i><i></i></span>
</a>
