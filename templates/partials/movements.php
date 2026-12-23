<?php

declare(strict_types=1);

/**
 * @var list<MiniWms\Dto\MovementRecord> $movements
 * @var bool $showProduct
 */

?>
<div class="table-wrap" role="region" aria-label="Stock movements" tabindex="0">
    <table class="table">
        <thead>
            <tr>
                <th scope="col">Date and time (UTC)</th>
                <th scope="col">Type</th>
                <?php if ($showProduct) : ?>
                    <th scope="col">SKU</th>
                <?php endif; ?>
                <th scope="col">Location</th>
                <th scope="col" class="num">On hand</th>
                <th scope="col" class="num">Reserved</th>
                <th scope="col">Reason</th>
                <th scope="col">User</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($movements as $movement) : ?>
                <tr>
                    <td class="nowrap">
                        <time datetime="<?= e($movement->createdAt->format(DATE_ATOM)) ?>">
                            <?= e($movement->createdAt->format('Y-m-d H:i')) ?>
                        </time>
                    </td>
                    <td>
                        <span class="tag tag--<?= e($movement->type->value) ?>">
                            <?= e(ucfirst($movement->type->value)) ?>
                        </span>
                    </td>
                    <?php if ($showProduct) : ?>
                        <td>
                            <a class="mono" href="/products/<?= e($movement->productId) ?>"
                                title="<?= e($movement->productName) ?>"><?= e($movement->sku) ?></a>
                        </td>
                    <?php endif; ?>
                    <td>
                        <a class="mono" href="/locations/<?= e($movement->locationId) ?>">
                            <?= e($movement->locationCode) ?></a>
                        <?php if ($movement->counterLocationCode !== null) : ?>
                            <span class="cell-note">
                                <?= $movement->onHandDelta < 0 ? 'to' : 'from' ?>
                                <span class="mono"><?= e($movement->counterLocationCode) ?></span>
                            </span>
                        <?php endif; ?>
                    </td>
                    <?php foreach ([$movement->onHandDelta, $movement->reservedDelta] as $delta) : ?>
                        <td class="num">
                            <span class="delta delta--<?= $delta > 0 ? 'up' : ($delta < 0 ? 'down' : 'none') ?>">
                                <?= e($delta > 0 ? '+' . $delta : $delta) ?>
                            </span>
                        </td>
                    <?php endforeach; ?>
                    <td class="cell-text"><?= e($movement->reason) ?></td>
                    <td class="nowrap"><?= e($movement->userName) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($movements === []) : ?>
                <tr>
                    <td class="table__empty" colspan="<?= $showProduct ? 8 : 7 ?>">No movements to show.</td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>
