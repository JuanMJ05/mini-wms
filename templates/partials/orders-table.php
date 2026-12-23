<?php

declare(strict_types=1);

use MiniWms\Enum\OrderSource;
use MiniWms\Support\Money;

/**
 * @var list<MiniWms\Dto\Order> $orders
 * @var bool $showCustomer
 * @var string $emptyText
 */

?>
<div class="table-wrap table-wrap--tall" role="region" aria-label="Orders" tabindex="0">
    <table class="table">
        <thead>
            <tr>
                <th scope="col">Number</th>
                <?php if ($showCustomer) : ?>
                    <th scope="col">Customer</th>
                <?php endif; ?>
                <th scope="col">Status</th>
                <th scope="col">Source</th>
                <th scope="col" class="num">Total</th>
                <th scope="col">Created</th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($orders as $order) : ?>
                <tr>
                    <td><a class="mono" href="/orders/<?= e($order->id) ?>"><?= e($order->number) ?></a></td>
                    <?php if ($showCustomer) : ?>
                        <td class="cell-text">
                            <a class="cell-link" href="/customers/<?= e($order->customerId) ?>">
                                <?= e($order->customerName) ?></a>
                        </td>
                    <?php endif; ?>
                    <td>
                        <span class="status status--<?= e($order->status->value) ?>">
                            <?= e(status_label($order->status)) ?></span>
                    </td>
                    <td><?= $order->source === OrderSource::Shopify ? 'Shopify' : 'Manual' ?></td>
                    <td class="num"><?= e(Money::format($order->totalCents)) ?></td>
                    <td class="nowrap"><?= time_tag($order->createdAt, relative: false) ?></td>
                </tr>
            <?php endforeach; ?>
            <?php if ($orders === []) : ?>
                <tr>
                    <td class="table__empty" colspan="<?= $showCustomer ? 6 : 5 ?>"><?= e($emptyText) ?></td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>
