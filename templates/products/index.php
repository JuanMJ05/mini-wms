<?php

declare(strict_types=1);

/**
 * @var MiniWms\Dto\User $currentUser
 * @var list<MiniWms\Dto\Product> $products
 * @var string $search
 * @var array{previous: ?string, next: ?string} $pageLinks
 */

?>
<header class="page-header">
    <div>
        <h1>Products</h1>
        <p class="page-header__description">The catalogue, with SKU, barcode and unit price.</p>
    </div>
    <?php if ($currentUser->isAdmin()) : ?>
        <div class="page-header__actions">
            <a class="button" href="/products/new">New product</a>
        </div>
    <?php endif; ?>
</header>

<form class="toolbar" method="get" action="/products" role="search">
    <div class="field toolbar__search">
        <label for="q">Search products</label>
        <input type="search" id="q" name="q" value="<?= e($search) ?>">
    </div>
    <button type="submit" class="button button--secondary">Search</button>
    <?php if ($search !== '') : ?>
        <a class="button button--quiet" href="/products">Clear</a>
    <?php endif; ?>
</form>

<?php if ($products === []) : ?>
    <section class="card empty">
        <?php if ($search !== '') : ?>
            <h2>No matching products</h2>
            <p>Nothing matches "<?= e($search) ?>". Search matches the start of a SKU or name, or an exact barcode.</p>
            <a class="button button--secondary" href="/products">Show all products</a>
        <?php else : ?>
            <h2>No products yet</h2>
            <p>Products need to exist before stock can be received.</p>
            <?php if ($currentUser->isAdmin()) : ?>
                <a class="button" href="/products/new">New product</a>
            <?php endif; ?>
        <?php endif; ?>
    </section>
<?php else : ?>
    <div class="table-wrap table-wrap--tall" role="region" aria-label="Products" tabindex="0">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col">SKU</th>
                    <th scope="col">Name</th>
                    <th scope="col">Barcode</th>
                    <th scope="col" class="num">Unit price</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($products as $product) : ?>
                    <tr>
                        <td><a class="mono" href="/products/<?= e($product->id) ?>"><?= e($product->sku) ?></a></td>
                        <td class="cell-text">
                            <a class="cell-link" href="/products/<?= e($product->id) ?>"><?= e($product->name) ?></a>
                            <?php if (!$product->isActive) : ?>
                                <span class="tag tag--off">Archived</span>
                            <?php endif; ?>
                        </td>
                        <td>
                            <?php if ($product->barcode !== null) : ?>
                                <span class="mono"><?= e($product->barcode) ?></span>
                            <?php else : ?>
                                <span class="muted">None</span>
                            <?php endif; ?>
                        </td>
                        <td class="num"><?= e(MiniWms\Support\Money::format($product->unitPriceCents)) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../partials/pagination.php'; ?>
