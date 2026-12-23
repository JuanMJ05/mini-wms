<?php

declare(strict_types=1);

/** @var MiniWms\Dto\Address $address */

$addressLines = array_filter([
    $address->line1,
    $address->line2,
    implode(' ', array_filter([$address->postalCode, $address->city])),
    implode(', ', array_filter([$address->region, $address->countryCode])),
]);
?>
<?php if ($addressLines === []) : ?>
    <p class="muted">No address.</p>
<?php else : ?>
    <address class="address">
        <?php foreach ($addressLines as $addressLine) : ?>
            <?= e($addressLine) ?><br>
        <?php endforeach; ?>
    </address>
<?php endif; ?>
