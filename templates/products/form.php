<?php

declare(strict_types=1);

/**
 * @var MiniWms\Dto\Product|null $product
 * @var MiniWms\Dto\ProductInput $input
 * @var array<string, string> $errors
 * @var string $csrfToken
 */

$action = $product === null ? '/products' : '/products/' . $product->id;
$crumbs = $product === null
    ? [['Products', '/products'], ['New product', null]]
    : [['Products', '/products'], [$product->sku, '/products/' . $product->id], ['Edit', null]];
require __DIR__ . '/../partials/breadcrumbs.php';
?>
<header class="page-header">
    <h1><?= $product === null ? 'New product' : 'Edit product' ?></h1>
</header>

<section class="card form-card">
    <form method="post" action="<?= e($action) ?>">
        <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">

        <div class="field">
            <label for="name">Name</label>
            <input type="text" id="name" name="name" value="<?= e($input->name) ?>" required
                <?= field_attributes($errors, 'name') ?>>
            <?= field_error($errors, 'name') ?>
        </div>

        <div class="field-row">
            <div class="field">
                <label for="sku">SKU</label>
                <input type="text" class="mono" id="sku" name="sku" value="<?= e($input->sku) ?>" required
                    autocomplete="off" spellcheck="false"<?= field_attributes($errors, 'sku') ?>>
                <?= field_error($errors, 'sku') ?>
            </div>
            <div class="field">
                <label for="barcode">Barcode <span class="muted">(optional)</span></label>
                <input type="text" class="mono" id="barcode" name="barcode" value="<?= e($input->barcode) ?>"
                    autocomplete="off" spellcheck="false" data-scan<?= field_attributes($errors, 'barcode') ?>>
                <?= field_error($errors, 'barcode') ?>
            </div>
        </div>

        <div class="field-row">
            <div class="field">
                <label for="unit_price">Unit price</label>
                <input type="text" id="unit_price" name="unit_price" value="<?= e($input->unitPrice) ?>" required
                    inputmode="decimal" autocomplete="off"<?= field_attributes($errors, 'unit_price', true) ?>>
                <p class="field__help" id="unit_price-help">For example 12.50</p>
                <?= field_error($errors, 'unit_price') ?>
            </div>
            <div class="field">
                <label for="low_stock_threshold">Low stock threshold</label>
                <input type="text" id="low_stock_threshold" name="low_stock_threshold"
                    value="<?= e($input->lowStockThreshold) ?>" required inputmode="numeric" autocomplete="off"
                    <?= field_attributes($errors, 'low_stock_threshold', true) ?>>
                <p class="field__help" id="low_stock_threshold-help">0 turns the warning off.</p>
                <?= field_error($errors, 'low_stock_threshold') ?>
            </div>
        </div>

        <div class="form-actions">
            <button type="submit" class="button"><?= $product === null ? 'Create product' : 'Save changes' ?></button>
            <a class="button button--quiet" href="<?= e($product === null ? '/products' : $action) ?>">Cancel</a>
        </div>
    </form>
</section>
