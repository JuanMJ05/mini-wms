<?php

declare(strict_types=1);

/**
 * @var MiniWms\Dto\Location|null $location
 * @var MiniWms\Dto\LocationInput $input
 * @var array<string, string> $errors
 * @var string $csrfToken
 */

$action = $location === null ? '/locations' : '/locations/' . $location->id;
$crumbs = $location === null
    ? [['Locations', '/locations'], ['New location', null]]
    : [['Locations', '/locations'], [$location->code, '/locations/' . $location->id], ['Edit', null]];
require __DIR__ . '/../partials/breadcrumbs.php';
?>
<header class="page-header">
    <h1><?= $location === null ? 'New location' : 'Edit location' ?></h1>
</header>

<section class="card form-card">
    <form method="post" action="<?= e($action) ?>">
        <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">

        <div class="field field--short">
            <label for="code">Code</label>
            <input type="text" class="mono" id="code" name="code" value="<?= e($input->code) ?>" required
                autocomplete="off" spellcheck="false"<?= field_attributes($errors, 'code', true) ?>>
            <p class="field__help" id="code-help">For example A-01-01</p>
            <?= field_error($errors, 'code') ?>
        </div>

        <div class="field">
            <label for="description">Description <span class="muted">(optional)</span></label>
            <input type="text" id="description" name="description" value="<?= e($input->description) ?>"
                <?= field_attributes($errors, 'description') ?>>
            <?= field_error($errors, 'description') ?>
        </div>

        <div class="form-actions">
            <button type="submit" class="button"><?= $location === null ? 'Create location' : 'Save changes' ?></button>
            <a class="button button--quiet" href="<?= e($location === null ? '/locations' : $action) ?>">Cancel</a>
        </div>
    </form>
</section>
