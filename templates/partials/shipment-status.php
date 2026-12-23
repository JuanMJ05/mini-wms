<?php

declare(strict_types=1);

/** @var MiniWms\Dto\Shipment $shipment */

?>
<span class="tag tag--<?= e($shipment->status->value) ?>"><?= e($shipment->status->label()) ?></span>
<?php if ($shipment->needsAttention()) : ?>
    <span class="tag tag--low">Needs attention</span>
<?php endif; ?>
