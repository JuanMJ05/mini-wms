<?php

declare(strict_types=1);

/**
 * Product rows with their quantities.
 *
 * @var list<MiniWms\Dto\ProductStock> $rows
 */

?>
<div class="table-wrap" role="region" aria-label="Stock by product" tabindex="0">
    <table class="table">
        <thead>
            <tr>
                <th scope="col">SKU</th>
                <th scope="col">Name</th>
                <th scope="col" class="num">On hand</th>
                <th scope="col" class="num">Reserved</th>
                <th scope="col" class="num">Available</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($rows as $row) : ?>
                <tr>
                    <td><a class="mono" href="/products/<?= e($row->product->id) ?>"><?= e($row->product->sku) ?></a></td>
                    <td class="cell-text"><?= e($row->product->name) ?></td>
                    <td class="num"><?= e($row->onHand) ?></td>
                    <td class="num"><?= e($row->reserved) ?></td>
                    <td class="num"><strong><?= e($row->available()) ?></strong></td>
                </tr>
            <?php endforeach; ?>
        </tbody>
    </table>
</div>
