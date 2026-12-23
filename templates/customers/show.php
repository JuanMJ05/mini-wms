<?php

declare(strict_types=1);

/**
 * @var MiniWms\Dto\User $currentUser
 * @var MiniWms\Dto\Customer $customer
 * @var list<MiniWms\Dto\Order> $orders
 * @var array{previous: ?string, next: ?string} $pageLinks
 * @var string $csrfToken
 */

$crumbs = [['Customers', '/customers'], [$customer->name, null]];
require __DIR__ . '/../partials/breadcrumbs.php';
?>
<header class="page-header">
    <div>
        <h1><?= e($customer->name) ?></h1>
        <p class="page-header__description">Customer since <?= e($customer->createdAt->format('Y-m-d')) ?></p>
    </div>
    <div class="page-header__actions">
        <a class="button" href="/orders/new?customer_id=<?= e($customer->id) ?>">New order</a>
    </div>
</header>

<div class="split split--late">
    <section>
        <h2>Orders</h2>
        <?php
        $showCustomer = false;
        $emptyText = 'No orders yet.';
        require __DIR__ . '/../partials/orders-table.php';
        require __DIR__ . '/../partials/pagination.php';
        ?>
    </section>

    <section class="card">
        <h2>Shipping address</h2>
        <?php
        $address = $customer->address;
        require __DIR__ . '/../partials/address.php';
        ?>
        <dl class="details">
            <div>
                <dt>Email</dt>
                <dd><?= e($customer->email ?? 'None') ?></dd>
            </div>
            <div>
                <dt>Phone</dt>
                <dd><?= e($customer->phone ?? 'None') ?></dd>
            </div>
        </dl>
        <div class="card__actions">
            <a class="button button--secondary" href="/customers/<?= e($customer->id) ?>/edit">Edit</a>
            <?php if ($currentUser->isAdmin()) : ?>
                <form method="post" action="/customers/<?= e($customer->id) ?>/delete"
                    data-confirm="Delete <?= e($customer->name) ?>? This cannot be undone.">
                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                    <button type="submit" class="button button--danger">Delete</button>
                </form>
            <?php endif; ?>
        </div>
    </section>
</div>
