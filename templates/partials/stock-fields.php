<?php

declare(strict_types=1);

/**
 * Opening of a stock form: token, form-level error and the product field.
 *
 * @var array<string, string> $values
 * @var array<string, string> $errors
 * @var string|null $formError
 * @var string $csrfToken
 */

$productCode = $values['product_code'] ?? '';
?>
<?php if ($formError !== null) : ?>
    <p class="alert alert--error" role="alert"><?= e($formError) ?></p>
<?php endif; ?>

<input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">

<div class="field">
    <label for="product_code">Product</label>
    <input type="text" class="mono" id="product_code" name="product_code" value="<?= e($productCode) ?>" required
        autocomplete="off" autocapitalize="off" spellcheck="false" data-scan
        <?= $productCode === '' ? 'autofocus' : '' ?><?= field_attributes($errors, 'product_code', true) ?>>
    <p class="field__help" id="product_code-help">Scan a barcode or type a SKU.</p>
    <?= field_error($errors, 'product_code') ?>
</div>
