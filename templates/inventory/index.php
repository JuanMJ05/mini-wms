<?php

declare(strict_types=1);

/**
 * @var MiniWms\Dto\User $currentUser
 * @var string $search
 * @var bool $lowOnly
 * @var list<MiniWms\Dto\ProductStock> $rows
 * @var array{previous: ?string, next: ?string} $pageLinks
 */

?>
<header class="page-header">
    <div>
        <h1>Inventory</h1>
        <p class="page-header__description">Stock per product, added up over all locations.</p>
    </div>
    <div class="page-header__actions">
        <a class="button" href="/inventory/receive">Receive</a>
        <a class="button button--secondary" href="/inventory/transfer">Transfer</a>
        <?php if ($currentUser->isAdmin()) : ?>
            <a class="button button--secondary" href="/inventory/adjust">Adjust</a>
        <?php endif; ?>
        <a class="button button--quiet" href="/inventory/movements">Movements</a>
    </div>
</header>

<form class="toolbar" method="get" action="/inventory" role="search">
    <div class="field toolbar__search">
        <label for="q">Search products</label>
        <input type="search" id="q" name="q" value="<?= e($search) ?>">
    </div>
    <label class="check">
        <input type="checkbox" name="low" value="1"<?= $lowOnly ? ' checked' : '' ?>>
        Low stock only
    </label>
    <button type="submit" class="button button--secondary">Apply</button>
    <?php if ($search !== '' || $lowOnly) : ?>
        <a class="button button--quiet" href="/inventory">Clear</a>
    <?php endif; ?>
</form>

<div class="table-wrap table-wrap--tall" role="region" aria-label="Stock overview" tabindex="0">
    <table class="table">
        <thead>
            <tr>
                <th scope="col">SKU</th>
                <th scope="col">Name</th>
                <th scope="col" class="num">On hand</th>
                <th scope="col" class="num">Reserved</th>
                <th scope="col" class="num">Available</th>
                <th scope="col" class="num">Threshold</th>
                <th scope="col"><span class="visually-hidden">Warning</span></th>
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
                    <td class="num muted"><?= e($row->product->lowStockThreshold) ?></td>
                    <td>
                        <?php if ($row->isLow()) : ?>
                            <span class="tag tag--low">Low stock</span>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($rows === []) : ?>
                <tr>
                    <td class="table__empty" colspan="7">
                        <?php if ($search !== '') : ?>
                            No products match this search. It matches the start of a SKU or name,
                            or an exact barcode.
                        <?php elseif ($lowOnly) : ?>
                            Nothing is at or below its threshold.
                        <?php else : ?>
                            There are no products to show yet.
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<?php require __DIR__ . '/../partials/pagination.php'; ?>
