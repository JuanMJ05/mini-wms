<?php

declare(strict_types=1);

/**
 * @var array<string, string> $values
 * @var array<string, string> $errors
 */

$crumbs = [['Inventory', '/inventory'], ['Receive stock', null]];
require __DIR__ . '/../partials/breadcrumbs.php';
?>
<header class="page-header">
    <div>
        <h1>Receive stock</h1>
        <p class="page-header__description">Add goods that have arrived to a location.</p>
    </div>
</header>

<section class="card form-card">
    <form method="post" action="/inventory/receive">
        <?php require __DIR__ . '/../partials/stock-fields.php'; ?>

        <?php
        $field = 'location_id';
        $label = 'Location';
        require __DIR__ . '/../partials/location-select.php';
        ?>

        <div class="field field--short">
            <label for="quantity">Quantity</label>
            <input type="text" id="quantity" name="quantity" value="<?= e($values['quantity'] ?? '') ?>" required
                inputmode="numeric" autocomplete="off"<?= field_attributes($errors, 'quantity') ?>>
            <?= field_error($errors, 'quantity') ?>
        </div>

        <div class="field">
            <label for="reason">Reason <span class="muted">(optional)</span></label>
            <input type="text" id="reason" name="reason" value="<?= e($values['reason'] ?? '') ?>"
                <?= field_attributes($errors, 'reason') ?>>
            <?= field_error($errors, 'reason') ?>
        </div>

        <div class="form-actions">
            <button type="submit" class="button">Receive stock</button>
            <a class="button button--quiet" href="/inventory">Cancel</a>
        </div>
    </form>
</section>
