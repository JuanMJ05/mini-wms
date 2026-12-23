<?php

declare(strict_types=1);

/**
 * @var array<string, string> $values
 * @var array<string, string> $errors
 */

$crumbs = [['Inventory', '/inventory'], ['Adjust stock', null]];
require __DIR__ . '/../partials/breadcrumbs.php';
?>
<header class="page-header">
    <div>
        <h1>Adjust stock</h1>
        <p class="page-header__description">Correct a count that does not match the shelf.</p>
    </div>
</header>

<section class="card form-card">
    <form method="post" action="/inventory/adjust">
        <?php require __DIR__ . '/../partials/stock-fields.php'; ?>

        <?php
        $field = 'location_id';
        $label = 'Location';
        require __DIR__ . '/../partials/location-select.php';
        ?>

        <div class="field field--short">
            <label for="delta">Change in quantity</label>
            <input type="text" id="delta" name="delta" value="<?= e($values['delta'] ?? '') ?>" required
                autocomplete="off"<?= field_attributes($errors, 'delta', true) ?>>
            <p class="field__help" id="delta-help">5 adds units, -3 removes them.</p>
            <?= field_error($errors, 'delta') ?>
        </div>

        <div class="field">
            <label for="reason">Reason</label>
            <input type="text" id="reason" name="reason" value="<?= e($values['reason'] ?? '') ?>" required
                <?= field_attributes($errors, 'reason') ?>>
            <?= field_error($errors, 'reason') ?>
        </div>

        <div class="form-actions">
            <button type="submit" class="button">Adjust stock</button>
            <a class="button button--quiet" href="/inventory">Cancel</a>
        </div>
    </form>
</section>
