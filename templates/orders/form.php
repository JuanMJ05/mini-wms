<?php

declare(strict_types=1);

/**
 * @var MiniWms\Dto\Customer|null $customer
 * @var MiniWms\Dto\OrderInput $input
 * @var list<MiniWms\Dto\OrderLineInput> $rows
 * @var array<string, string> $errors
 * @var int $maxLines
 * @var string $csrfToken
 */

$crumbs = [['Orders', '/orders'], ['New order', null]];
require __DIR__ . '/../partials/breadcrumbs.php';
?>
<header class="page-header">
    <h1>New order</h1>
</header>

<section class="card form-card">
    <form method="post" action="/orders" novalidate>
        <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
        <input type="hidden" name="customer_id" value="<?= e($input->customerId) ?>">

        <div class="section__header">
            <h2>Customer</h2>
            <a href="/orders/new"><?= $customer === null ? 'Choose a customer' : 'Change' ?></a>
        </div>
        <?php if ($customer !== null) : ?>
            <p><strong><?= e($customer->name) ?></strong></p>
            <?php
            $address = $customer->address;
            require __DIR__ . '/../partials/address.php';
            ?>
        <?php endif; ?>
        <?= field_error($errors, 'customer_id') ?>

        <fieldset class="fieldset section">
            <legend>Lines</legend>
            <p class="field__help" id="lines-help">
                Scan or type a SKU or barcode. Leave the price empty to use the price of the product.
                Empty rows are ignored.
            </p>
            <?= field_error($errors, 'lines') ?>

            <div data-lines>
                <?php foreach ($rows as $index => $row) : ?>
                    <?php $prefix = 'lines.' . $index . '.'; ?>
                    <fieldset class="fieldset line">
                        <legend class="visually-hidden">Line <?= e($index + 1) ?></legend>
                        <div class="field">
                            <label for="<?= e($prefix) ?>product_code">Product</label>
                            <input type="text" class="mono" id="<?= e($prefix) ?>product_code"
                                name="lines[<?= e($index) ?>][product_code]" value="<?= e($row->productCode) ?>"
                                autocomplete="off" autocapitalize="off" spellcheck="false"
                                <?= field_attributes($errors, $prefix . 'product_code') ?>>
                            <?= field_error($errors, $prefix . 'product_code') ?>
                        </div>
                        <div class="field">
                            <label for="<?= e($prefix) ?>quantity">Quantity</label>
                            <input type="text" id="<?= e($prefix) ?>quantity" name="lines[<?= e($index) ?>][quantity]"
                                value="<?= e($row->quantity) ?>" inputmode="numeric" autocomplete="off"
                                <?= field_attributes($errors, $prefix . 'quantity') ?>>
                            <?= field_error($errors, $prefix . 'quantity') ?>
                        </div>
                        <div class="field">
                            <label for="<?= e($prefix) ?>unit_price">Unit price</label>
                            <input type="text" id="<?= e($prefix) ?>unit_price"
                                name="lines[<?= e($index) ?>][unit_price]" value="<?= e($row->unitPrice) ?>"
                                inputmode="decimal" autocomplete="off"
                                <?= field_attributes($errors, $prefix . 'unit_price') ?>>
                            <?= field_error($errors, $prefix . 'unit_price') ?>
                        </div>
                    </fieldset>
                <?php endforeach; ?>
            </div>

            <button type="button" class="button button--secondary add-line" data-add-line
                data-max-lines="<?= e($maxLines) ?>">Add line</button>
        </fieldset>

        <div class="field section">
            <label for="note">Note <span class="muted">(optional)</span></label>
            <textarea id="note" name="note"<?= field_attributes($errors, 'note') ?>><?= e($input->note) ?></textarea>
            <?= field_error($errors, 'note') ?>
        </div>

        <div class="form-actions">
            <button type="submit" class="button">Create order</button>
            <a class="button button--quiet" href="/orders">Cancel</a>
        </div>
        <!-- Keep last: its absence means the server received only part of the form. -->
        <input type="hidden" name="form_end" value="1">
    </form>
</section>
