<?php

declare(strict_types=1);

/** @var MiniWms\Dto\WarehouseMap $map */

?>
<section class="map" aria-labelledby="map-title">
    <div class="section__header">
        <h2 id="map-title">Warehouse map</h2>
        <ul class="legend">
            <li><span class="swatch swatch--empty" aria-hidden="true"></span> Empty</li>
            <li><span class="swatch swatch--inactive" aria-hidden="true"></span> Inactive</li>
            <li>
                <span class="gauge gauge--2" aria-hidden="true"><i></i><i></i><i></i><i></i></span>
                Units on hand relative to the fullest location (<?= e($map->fullest) ?>)
            </li>
        </ul>
    </div>

    <div class="map__aisles">
    <?php foreach ($map->aisles as $aisle) : ?>
        <div class="aisle">
            <h3 class="aisle__name">Aisle <?= e($aisle->name) ?></h3>
            <div class="aisle__racks" role="region" aria-label="Aisle <?= e($aisle->name) ?>" tabindex="0">
                <?php foreach ($aisle->racks as $rack) : ?>
                    <div class="rack-column">
                        <ul class="rack-column__shelves" aria-label="Rack <?= e($rack->name) ?>">
                            <?php foreach ($rack->slots as $bin) : ?>
                                <li class="shelf">
                                    <?php if ($bin !== null) : ?>
                                        <?php require __DIR__ . '/bin.php'; ?>
                                    <?php else : ?>
                                        <span class="visually-hidden">No bin</span>
                                    <?php endif; ?>
                                </li>
                            <?php endforeach; ?>
                        </ul>
                        <p class="rack-column__name">Rack <?= e($rack->name) ?></p>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    <?php endforeach; ?>
    </div>

    <?php if ($map->others !== []) : ?>
        <div class="aisle">
            <h3 class="aisle__name">Other locations</h3>
            <ul class="map__others">
                <?php foreach ($map->others as $bin) : ?>
                    <li class="shelf">
                        <?php require __DIR__ . '/bin.php'; ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        </div>
    <?php endif; ?>
</section>
