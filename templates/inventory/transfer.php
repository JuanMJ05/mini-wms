<?php

declare(strict_types=1);

/**
 * @var array<string, string> $values
 * @var array<string, string> $errors
 */

$crumbs = [['Inventory', '/inventory'], ['Transfer stock', null]];
require __DIR__ . '/../partials/breadcrumbs.php';
?>
<header class="page-header">
    <div>
        <h1>Transfer stock</h1>
        <p class="page-header__description">Move goods from one location to another.</p>
    </div>
</header>

<section class="card form-card">
    <form method="post" action="/inventory/transfer">
        <?php require __DIR__ . '/../partials/stock-fields.php'; ?>

        <div class="field-row">
            <?php
            $field = 'from_location_id';
            $label = 'From';
            require __DIR__ . '/../partials/location-select.php';

            $field = 'to_location_id';
            $label = 'To';
            require __DIR__ . '/../partials/location-select.php';
            ?>
        </div>

        <div class="field field--short">
            <label for="quantity">Quantity</label>
            <input type="text" id="quantity" name="quantity" value="<?= e($values['quantity'] ?? '') ?>" required
                inputmode="numeric" autocomplete="off"<?= field_attributes($errors, 'quantity') ?>>
            <?= field_error($errors, 'quantity') ?>
        </div>

        <div class="form-actions">
            <button type="submit" class="button">Transfer stock</button>
            <a class="button button--quiet" href="/inventory">Cancel</a>
        </div>
    </form>
</section>
