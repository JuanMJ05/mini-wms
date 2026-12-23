<?php

declare(strict_types=1);

/**
 * @var string $field
 * @var string $label
 * @var list<MiniWms\Dto\Location> $locations
 * @var array<string, string> $values
 * @var array<string, string> $errors
 */

?>
<div class="field">
    <label for="<?= e($field) ?>"><?= e($label) ?></label>
    <select class="mono" id="<?= e($field) ?>" name="<?= e($field) ?>" required<?= field_attributes($errors, $field) ?>>
        <option value="">Choose a location</option>
        <?php foreach ($locations as $location) : ?>
            <option value="<?= e($location->id) ?>"<?= ($values[$field] ?? '') === (string) $location->id
                ? ' selected' : '' ?>><?= e($location->code) ?><?= $location->isActive ? '' : ' (inactive)' ?></option>
        <?php endforeach; ?>
    </select>
    <?= field_error($errors, $field) ?>
</div>
