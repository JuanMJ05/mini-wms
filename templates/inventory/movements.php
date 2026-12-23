<?php

declare(strict_types=1);

/**
 * @var array{product: string, location: string, type: string} $filters
 * @var bool $isFiltered
 * @var array<string, string> $errors
 * @var list<MiniWms\Dto\Location> $locations
 * @var list<MiniWms\Enum\MovementType> $types
 * @var list<MiniWms\Dto\MovementRecord> $movements
 * @var array{previous: ?string, next: ?string} $pageLinks
 */

$crumbs = [['Inventory', '/inventory'], ['Movements', null]];
require __DIR__ . '/../partials/breadcrumbs.php';
?>
<header class="page-header">
    <div>
        <h1>Movements</h1>
        <p class="page-header__description">Every change to stock, newest first.</p>
    </div>
    <div class="page-header__actions">
        <a class="button button--secondary" href="/inventory">Stock overview</a>
    </div>
</header>

<form class="toolbar" method="get" action="/inventory/movements" role="search">
    <div class="field toolbar__search">
        <label for="product">SKU or barcode</label>
        <input type="search" class="mono" id="product" name="product" value="<?= e($filters['product']) ?>"
            spellcheck="false"<?= field_attributes($errors, 'product') ?>>
    </div>
    <div class="field">
        <label for="location">Location</label>
        <select id="location" name="location">
            <option value="">All locations</option>
            <?php foreach ($locations as $location) : ?>
                <option value="<?= e($location->id) ?>"<?= $filters['location'] === (string) $location->id
                    ? ' selected' : '' ?>><?= e($location->code) ?></option>
            <?php endforeach; ?>
        </select>
    </div>
    <div class="field">
        <label for="type">Type</label>
        <select id="type" name="type">
            <option value="">All types</option>
            <?php foreach ($types as $type) : ?>
                <option value="<?= e($type->value) ?>"<?= $filters['type'] === $type->value ? ' selected' : '' ?>>
                    <?= e(ucfirst($type->value)) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </div>
    <button type="submit" class="button button--secondary">Filter</button>
    <?php if ($isFiltered) : ?>
        <a class="button button--quiet" href="/inventory/movements">Clear</a>
    <?php endif; ?>
</form>

<?= field_error($errors, 'product') ?>

<?php
$showProduct = true;
require __DIR__ . '/../partials/movements.php';
require __DIR__ . '/../partials/pagination.php';
?>
