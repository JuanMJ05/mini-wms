<?php

declare(strict_types=1);

use MiniWms\Enum\OrderSource;
use MiniWms\Enum\OrderStatus;
use MiniWms\Support\Money;

/**
 * @var MiniWms\Dto\Order $order
 * @var MiniWms\Dto\Customer $customer
 * @var list<MiniWms\Dto\OrderLine> $lines
 * @var MiniWms\Dto\ShipmentDetails|null $tracking
 * @var string $csrfToken
 */

$onHold = $order->status === OrderStatus::OnHold;
// An order on hold has not moved past the first step of the track.
$current = $onHold ? OrderStatus::New : $order->status;
$steps = [
    [OrderStatus::New, $order->createdAt],
    [OrderStatus::Reserved, $order->reservedAt],
    [OrderStatus::Picked, $order->pickedAt],
    [OrderStatus::Shipped, $order->shippedAt],
];
$action = match ($order->status) {
    OrderStatus::New, OrderStatus::OnHold => ['reserve', 'Reserve stock'],
    OrderStatus::Reserved => ['pick', 'Mark as picked'],
    OrderStatus::Picked => ['ship', 'Ship'],
    default => null,
};

$crumbs = [['Orders', '/orders'], [$order->number, null]];
require __DIR__ . '/../partials/breadcrumbs.php';
?>
<header class="page-header">
    <div>
        <h1>Order <span class="mono"><?= e($order->number) ?></span></h1>
        <p class="page-header__description">
            <span class="status status--<?= e($order->status->value) ?>"><?= e(status_label($order->status)) ?></span>
        </p>
    </div>
    <?php if ($action !== null) : ?>
        <div class="page-header__actions">
            <form method="post" action="/orders/<?= e($order->id) ?>/<?= e($action[0]) ?>">
                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                <button type="submit" class="button"><?= e($action[1]) ?></button>
            </form>
        </div>
    <?php endif; ?>
</header>

<section class="card progress" aria-label="Progress of the order">
    <ol class="steps">
        <?php foreach ($steps as [$state, $at]) : ?>
            <li class="step<?= $at !== null ? ' step--done' : '' ?>"<?= $state === $current && !$onHold
                ? ' aria-current="step"' : '' ?>>
                <span class="step__name"><?= e(status_label($state)) ?></span>
                <span class="step__when"><?= $at !== null ? time_tag($at, relative: false) : 'Not yet' ?></span>
            </li>
        <?php endforeach; ?>
    </ol>
    <p class="progress__side<?= $onHold ? ' progress__side--current' : '' ?>">
        <span class="status status--on_hold">On hold</span>
        <?php if ($onHold) : ?>
            <span>Waiting for stock since <?= time_tag($order->updatedAt, relative: false) ?>.
                Nothing is reserved.</span>
        <?php else : ?>
            <span>An order waits here when stock is short.</span>
        <?php endif; ?>
    </p>
</section>

<?php if ($tracking !== null) : ?>
    <?php require __DIR__ . '/../partials/shipment-card.php'; ?>
<?php endif; ?>

<div class="split split--late">
    <section>
        <h2>Lines</h2>
        <div class="table-wrap" role="region" aria-label="Order lines" tabindex="0">
            <table class="table">
                <thead>
                    <tr>
                        <th scope="col">SKU</th>
                        <th scope="col">Product</th>
                        <th scope="col" class="num">Quantity</th>
                        <th scope="col" class="num">Unit price</th>
                        <th scope="col" class="num">Line total</th>
                        <th scope="col">Allocated from</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($lines as $line) : ?>
                        <tr>
                            <td><a class="mono" href="/products/<?= e($line->productId) ?>"><?= e($line->sku) ?></a></td>
                            <td class="cell-text"><?= e($line->name) ?></td>
                            <td class="num"><?= e($line->quantity) ?></td>
                            <td class="num"><?= e(Money::format($line->unitPriceCents)) ?></td>
                            <td class="num"><?= e(Money::format($line->lineTotalCents)) ?></td>
                            <td>
                                <?php if ($line->allocations === []) : ?>
                                    <span class="muted">Not reserved</span>
                                <?php else : ?>
                                    <ul class="allocations">
                                        <?php foreach ($line->allocations as $allocation) : ?>
                                            <li>
                                                <a class="mono" href="/locations/<?= e($allocation->locationId) ?>">
                                                    <?= e($allocation->locationCode) ?></a>
                                                x <?= e($allocation->quantity) ?>
                                            </li>
                                        <?php endforeach; ?>
                                    </ul>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <th scope="row" colspan="4">Total</th>
                        <td class="num" data-total="order"><?= e(Money::format($order->totalCents)) ?></td>
                        <td></td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <?php if ($order->note !== null) : ?>
            <h2 class="section">Note</h2>
            <p><?= e($order->note) ?></p>
        <?php endif; ?>
    </section>

    <section class="card">
        <h2>Ship to</h2>
        <p><strong><?= e($order->customerName) ?></strong></p>
        <?php
        $address = $order->shippingAddress;
        require __DIR__ . '/../partials/address.php';
        ?>
        <dl class="details">
            <div>
                <dt>Customer</dt>
                <dd><a href="/customers/<?= e($customer->id) ?>"><?= e($customer->name) ?></a></dd>
            </div>
            <div>
                <dt>Source</dt>
                <dd>
                    <?php if ($order->source === OrderSource::Shopify) : ?>
                        Shopify order <span class="mono"><?= e($order->externalId) ?></span>
                    <?php else : ?>
                        Manual<?= $order->createdByName === null ? '' : ', by ' . e($order->createdByName) ?>
                    <?php endif; ?>
                </dd>
            </div>
        </dl>
    </section>
</div>
