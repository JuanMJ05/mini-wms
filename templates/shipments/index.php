<?php

declare(strict_types=1);

use MiniWms\Enum\ShipmentStatus;

/**
 * @var MiniWms\Enum\ShipmentStatus|null $status
 * @var bool $attention
 * @var list<MiniWms\Dto\Shipment> $shipments
 * @var array{previous: ?string, next: ?string} $pageLinks
 */

?>
<header class="page-header">
    <div>
        <h1>Shipments</h1>
        <p class="page-header__description">Parcels handed to the simulated carrier, newest first.</p>
    </div>
</header>

<nav aria-label="Filter by status">
    <ul class="tabs">
        <li><a href="/shipments"<?= $status === null && !$attention ? ' aria-current="page"' : '' ?>>All</a></li>
        <?php foreach (ShipmentStatus::cases() as $state) : ?>
            <li>
                <a href="/shipments?status=<?= e($state->value) ?>"<?= $status === $state
                    ? ' aria-current="page"' : '' ?>><?= e($state->label()) ?></a>
            </li>
        <?php endforeach; ?>
        <li>
            <a href="/shipments?attention=1"<?= $attention ? ' aria-current="page"' : '' ?>>Needs attention</a>
        </li>
    </ul>
</nav>

<div class="table-wrap table-wrap--tall" role="region" aria-label="Shipments" tabindex="0">
    <table class="table">
        <thead>
            <tr>
                <th scope="col">Tracking number</th>
                <th scope="col">Order</th>
                <th scope="col">Customer</th>
                <th scope="col">Status</th>
                <th scope="col">Created</th>
                <th scope="col">Last synced</th>
                <th scope="col">Delivered</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($shipments as $shipment) : ?>
                <tr>
                    <td><span class="mono"><?= e($shipment->trackingNumber) ?></span></td>
                    <td>
                        <a class="mono" href="/orders/<?= e($shipment->orderId) ?>">
                            <?= e($shipment->orderNumber) ?></a>
                    </td>
                    <td class="cell-text">
                        <a class="cell-link" href="/customers/<?= e($shipment->customerId) ?>">
                            <?= e($shipment->customerName) ?></a>
                    </td>
                    <td class="nowrap"><?php require __DIR__ . '/../partials/shipment-status.php'; ?></td>
                    <td class="nowrap"><?= time_tag($shipment->createdAt, relative: false) ?></td>
                    <td class="nowrap">
                        <?= $shipment->lastSyncedAt === null
                            ? '<span class="muted">Not yet</span>'
                            : time_tag($shipment->lastSyncedAt, relative: false) ?>
                    </td>
                    <td class="nowrap">
                        <?= $shipment->deliveredAt === null
                            ? '<span class="muted">Not yet</span>'
                            : time_tag($shipment->deliveredAt, relative: false) ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($shipments === []) : ?>
                <tr>
                    <td class="table__empty" colspan="7">
                        <?= $status === null && !$attention ? 'No shipments yet.' : 'No shipments in this state.' ?></td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<?php require __DIR__ . '/../partials/pagination.php'; ?>
