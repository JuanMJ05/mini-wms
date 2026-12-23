<?php

declare(strict_types=1);

use MiniWms\Enum\OrderStatus;

/**
 * @var MiniWms\Enum\OrderStatus|null $status
 * @var string $search
 * @var array<string, int> $counts
 * @var list<MiniWms\Dto\Order> $orders
 * @var array{previous: ?string, next: ?string} $pageLinks
 * @var string $csrfToken
 */

$link = static function (?OrderStatus $state) use ($search): string {
    $query = http_build_query(array_filter(
        ['status' => $state === null ? '' : $state->value, 'q' => $search],
        static fn (string $value): bool => $value !== '',
    ));

    return $query === '' ? '/orders' : '/orders?' . $query;
};
?>
<header class="page-header">
    <div>
        <h1>Orders</h1>
        <p class="page-header__description">What customers have asked for, newest first.</p>
    </div>
    <div class="page-header__actions">
        <a class="button" href="/orders/new">New order</a>
        <form method="post" action="/orders/retry-on-hold">
            <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
            <button type="submit" class="button button--secondary">Retry on hold orders</button>
        </form>
    </div>
</header>

<nav aria-label="Filter by status">
    <ul class="tabs">
        <li>
            <a href="<?= e($link(null)) ?>"<?= $status === null ? ' aria-current="page"' : '' ?>>
                All <span class="tabs__count"><?= e(array_sum($counts)) ?></span></a>
        </li>
        <?php foreach (OrderStatus::cases() as $state) : ?>
            <li>
                <a href="<?= e($link($state)) ?>"<?= $status === $state ? ' aria-current="page"' : '' ?>>
                    <?= e(status_label($state)) ?>
                    <span class="tabs__count"><?= e($counts[$state->value]) ?></span></a>
            </li>
        <?php endforeach; ?>
    </ul>
</nav>

<form class="toolbar" method="get" action="/orders" role="search">
    <?php if ($status !== null) : ?>
        <input type="hidden" name="status" value="<?= e($status->value) ?>">
    <?php endif; ?>
    <div class="field toolbar__search">
        <label for="q">Order number or customer</label>
        <input type="search" id="q" name="q" value="<?= e($search) ?>">
    </div>
    <button type="submit" class="button button--secondary">Search</button>
    <?php if ($search !== '') : ?>
        <a class="button button--quiet" href="<?= e($status === null ? '/orders' : '/orders?status=' . $status->value) ?>">
            Clear</a>
    <?php endif; ?>
</form>

<?php
$showCustomer = true;
$emptyText = $search !== ''
    ? 'No orders match. Search matches the start of an order number or customer name.'
    : ($status === null ? 'No orders yet.' : 'No orders in this state.');
require __DIR__ . '/../partials/orders-table.php';
require __DIR__ . '/../partials/pagination.php';
?>
