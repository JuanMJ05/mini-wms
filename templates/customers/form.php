<?php

declare(strict_types=1);

/**
 * @var MiniWms\Dto\Customer|null $customer
 * @var MiniWms\Dto\CustomerInput $input
 * @var array<string, string> $errors
 * @var string $csrfToken
 */

$action = $customer === null ? '/customers' : '/customers/' . $customer->id;
$crumbs = $customer === null
    ? [['Customers', '/customers'], ['New customer', null]]
    : [['Customers', '/customers'], [$customer->name, '/customers/' . $customer->id], ['Edit', null]];
require __DIR__ . '/../partials/breadcrumbs.php';
?>
<header class="page-header">
    <h1><?= $customer === null ? 'New customer' : 'Edit customer' ?></h1>
</header>

<section class="card form-card">
    <form method="post" action="<?= e($action) ?>">
        <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">

        <div class="field">
            <label for="name">Name</label>
            <input type="text" id="name" name="name" value="<?= e($input->name) ?>" required autocomplete="off"
                <?= field_attributes($errors, 'name') ?>>
            <?= field_error($errors, 'name') ?>
        </div>

        <div class="field-row">
            <div class="field">
                <label for="email">Email <span class="muted">(optional)</span></label>
                <input type="email" id="email" name="email" value="<?= e($input->email) ?>" autocomplete="off"
                    <?= field_attributes($errors, 'email') ?>>
                <?= field_error($errors, 'email') ?>
            </div>
            <div class="field">
                <label for="phone">Phone <span class="muted">(optional)</span></label>
                <input type="tel" id="phone" name="phone" value="<?= e($input->phone) ?>" autocomplete="off"
                    <?= field_attributes($errors, 'phone') ?>>
                <?= field_error($errors, 'phone') ?>
            </div>
        </div>

        <h2 class="section">Shipping address</h2>

        <div class="field">
            <label for="address_line1">Address line 1</label>
            <input type="text" id="address_line1" name="address_line1" value="<?= e($input->addressLine1) ?>"
                autocomplete="off"<?= field_attributes($errors, 'address_line1') ?>>
            <?= field_error($errors, 'address_line1') ?>
        </div>

        <div class="field">
            <label for="address_line2">Address line 2 <span class="muted">(optional)</span></label>
            <input type="text" id="address_line2" name="address_line2" value="<?= e($input->addressLine2) ?>"
                autocomplete="off"<?= field_attributes($errors, 'address_line2') ?>>
            <?= field_error($errors, 'address_line2') ?>
        </div>

        <div class="field-row">
            <div class="field">
                <label for="city">City</label>
                <input type="text" id="city" name="city" value="<?= e($input->city) ?>" autocomplete="off"
                    <?= field_attributes($errors, 'city') ?>>
                <?= field_error($errors, 'city') ?>
            </div>
            <div class="field">
                <label for="region">State or region</label>
                <input type="text" id="region" name="region" value="<?= e($input->region) ?>" autocomplete="off"
                    <?= field_attributes($errors, 'region') ?>>
                <?= field_error($errors, 'region') ?>
            </div>
        </div>

        <div class="field-row">
            <div class="field">
                <label for="postal_code">Postal code</label>
                <input type="text" id="postal_code" name="postal_code" value="<?= e($input->postalCode) ?>"
                    autocomplete="off"<?= field_attributes($errors, 'postal_code') ?>>
                <?= field_error($errors, 'postal_code') ?>
            </div>
            <div class="field">
                <label for="country_code">Country code</label>
                <input type="text" id="country_code" name="country_code" value="<?= e($input->countryCode) ?>"
                    autocomplete="off"<?= field_attributes($errors, 'country_code', true) ?>>
                <p class="field__help" id="country_code-help">Two letters, such as US.</p>
                <?= field_error($errors, 'country_code') ?>
            </div>
        </div>

        <div class="form-actions">
            <button type="submit" class="button"><?= $customer === null ? 'Create customer' : 'Save changes' ?></button>
            <a class="button button--quiet" href="<?= e($customer === null ? '/customers' : $action) ?>">Cancel</a>
        </div>
    </form>
</section>
