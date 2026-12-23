<?php

declare(strict_types=1);

use MiniWms\Enum\OrderStatus;
use MiniWms\Support\Chart\MeterChart;

/**
 * @var MiniWms\Dto\User $currentUser
 * @var int $activeProducts
 * @var int $activeLocations
 * @var int $unitsOnHand
 * @var int $lowStockCount
 * @var MiniWms\Support\Chart\ActivityChart $activity
 * @var list<MiniWms\Dto\LocationTotals> $stocked
 * @var list<float> $stockedWidths
 * @var list<MiniWms\Dto\ProductStock> $lowStock
 * @var list<float> $lowStockWidths
 * @var list<MiniWms\Dto\MovementRecord> $recent
 * @var array<string, int> $orderCounts
 * @var int $pendingCount
 * @var int $attentionCount
 * @var list<MiniWms\Dto\Shipment> $pendingShipments
 */

?>
<header class="page-header">
    <div>
        <h1>Dashboard</h1>
        <p class="page-header__description">What is in the warehouse and what has moved lately.</p>
    </div>
    <div class="page-header__actions">
        <a class="button" href="/inventory/receive">Receive</a>
        <a class="button button--secondary" href="/inventory/transfer">Transfer</a>
    </div>
</header>

<div class="stats">
    <a class="stat" href="/products">
        <span class="stat__label">Active products</span>
        <span class="stat__value"><?= e($activeProducts) ?></span>
    </a>
    <a class="stat" href="/locations">
        <span class="stat__label">Active locations</span>
        <span class="stat__value"><?= e($activeLocations) ?></span>
    </a>
    <a class="stat" href="/inventory">
        <span class="stat__label">Units on hand</span>
        <span class="stat__value"><?= e($unitsOnHand) ?></span>
    </a>
    <a class="stat<?= $lowStockCount > 0 ? ' stat--attention' : '' ?>" href="/inventory?low=1">
        <span class="stat__label">Low stock products</span>
        <span class="stat__value"><?= e($lowStockCount) ?></span>
    </a>
</div>

<section class="card pipeline" aria-labelledby="pipeline-title">
    <div class="section__header">
        <h2 id="pipeline-title">Orders by state</h2>
        <a href="/orders">All orders</a>
    </div>
    <ul class="pipeline__states">
        <?php foreach (OrderStatus::cases() as $state) : ?>
            <li>
                <a class="pipeline__state" href="/orders?status=<?= e($state->value) ?>">
                    <span class="status status--<?= e($state->value) ?>"><?= e(status_label($state)) ?></span>
                    <span class="pipeline__count"><?= e($orderCounts[$state->value]) ?></span>
                </a>
            </li>
        <?php endforeach; ?>
    </ul>
</section>

<section class="card pipeline" aria-labelledby="pending-title">
    <div class="section__header">
        <h2 id="pending-title">Pending shipments
            <span class="muted" data-total="pending"><?= e($pendingCount) ?></span></h2>
        <?php if ($attentionCount > 0) : ?>
            <a class="tag tag--low" href="/shipments?attention=1">Needs attention: <?= e($attentionCount) ?></a>
        <?php endif; ?>
        <a href="/shipments">All shipments</a>
    </div>
    <?php if ($pendingShipments === []) : ?>
        <p class="muted">No parcel is waiting to be delivered.</p>
    <?php else : ?>
        <ul class="pipeline__states">
            <?php foreach ($pendingShipments as $shipment) : ?>
                <li>
                    <a class="pipeline__state" href="/orders/<?= e($shipment->orderId) ?>">
                        <span class="mono"><?= e($shipment->orderNumber) ?></span>
                        <?php require __DIR__ . '/../partials/shipment-status.php'; ?>
                        <span class="muted">Shipped <?= time_tag($shipment->createdAt) ?></span>
                    </a>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($pendingCount > count($pendingShipments)) : ?>
            <p class="field__help">The oldest <?= e(count($pendingShipments)) ?> are shown.</p>
        <?php endif; ?>
    <?php endif; ?>
</section>

<div class="split">
    <section class="card">
        <h2>Stock activity, last 14 days</h2>
        <?php if ($activity->isEmpty()) : ?>
            <p class="muted">Nothing has been received or adjusted in the last 14 days.</p>
        <?php else : ?>
            <?php require __DIR__ . '/../partials/activity-chart.php'; ?>
        <?php endif; ?>
    </section>

    <section class="card">
        <div class="section__header">
            <h2>Low stock</h2>
            <?php if ($lowStockCount > count($lowStock)) : ?>
                <a href="/inventory?low=1">See all <?= e($lowStockCount) ?></a>
            <?php endif; ?>
        </div>
        <?php if ($lowStock === []) : ?>
            <p class="muted">No product is at or below its threshold.</p>
        <?php else : ?>
            <ul class="rows">
                <?php foreach ($lowStock as $index => $row) : ?>
                    <li class="meter-row">
                        <a class="mono" href="/products/<?= e($row->product->id) ?>"><?= e($row->product->sku) ?></a>
                        <span class="meter-row__value">
                            <strong><?= e($row->available()) ?></strong> of <?= e($row->product->lowStockThreshold) ?>
                        </span>
                        <svg class="meter-row__bar" viewBox="0 0 <?= e(MeterChart::WIDTH) ?> 8" preserveAspectRatio="none"
                            aria-hidden="true" focusable="false">
                            <rect class="meter-row__track" width="<?= e(MeterChart::WIDTH) ?>" height="8"/>
                            <rect class="meter-row__fill" width="<?= e($lowStockWidths[$index]) ?>" height="8"/>
                        </svg>
                        <span class="meter-row__note"><?= e($row->product->name) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
            <p class="field__help">Available units against the low stock threshold.</p>
        <?php endif; ?>
    </section>
</div>

<div class="split split--even section">
    <section class="card">
        <h2>Stock by location</h2>
        <?php if ($stocked === []) : ?>
            <p class="muted">No location holds stock yet.</p>
        <?php else : ?>
            <ul class="rows rows--scroll" tabindex="0" aria-label="Units on hand per location">
                <?php foreach ($stocked as $index => $row) : ?>
                    <li class="meter-row meter-row--inline">
                        <a class="mono" href="/locations/<?= e($row->location->id) ?>">
                            <?= e($row->location->code) ?></a>
                        <svg class="meter-row__bar" viewBox="0 0 <?= e(MeterChart::WIDTH) ?> 8" preserveAspectRatio="none"
                            aria-hidden="true" focusable="false">
                            <rect class="meter-row__fill" width="<?= e($stockedWidths[$index]) ?>" height="8"/>
                        </svg>
                        <span class="meter-row__value"><?= e($row->units) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>

    <section class="card">
        <div class="section__header">
            <h2>Recent movements</h2>
            <a href="/inventory/movements">Full history</a>
        </div>
        <?php if ($recent === []) : ?>
            <p class="muted">No movements yet. Receive stock to start the history.</p>
        <?php else : ?>
            <ul class="rows">
                <?php foreach ($recent as $movement) : ?>
                    <?php $delta = $movement->onHandDelta !== 0 ? $movement->onHandDelta : $movement->reservedDelta; ?>
                    <li class="activity">
                        <span class="tag tag--<?= e($movement->type->value) ?>">
                            <?= e(ucfirst($movement->type->value)) ?></span>
                        <span class="activity__what">
                            <a class="mono" href="/products/<?= e($movement->productId) ?>"
                                title="<?= e($movement->productName) ?>"><?= e($movement->sku) ?></a>
                            <span class="muted">at <?= e($movement->locationCode) ?></span>
                        </span>
                        <span class="delta delta--<?= $delta > 0 ? 'up' : ($delta < 0 ? 'down' : 'none') ?>">
                            <?= e($delta > 0 ? '+' . $delta : $delta) ?></span>
                        <span class="activity__when"><?= time_tag($movement->createdAt) ?></span>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>
    </section>
</div>

<section class="account-line section" aria-labelledby="account-title">
    <h2 id="account-title">Your account</h2>
    <dl>
        <div>
            <dt>Name</dt>
            <dd><?= e($currentUser->name) ?></dd>
        </div>
        <div>
            <dt>Email</dt>
            <dd><?= e($currentUser->email) ?></dd>
        </div>
        <div>
            <dt>Role</dt>
            <dd><?= e($currentUser->role->value) ?></dd>
        </div>
    </dl>
</section>
