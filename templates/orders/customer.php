<?php

declare(strict_types=1);

/**
 * @var string $search
 * @var list<MiniWms\Dto\Customer> $customers
 * @var bool $hasMore
 */

$crumbs = [['Orders', '/orders'], ['New order', null]];
require __DIR__ . '/../partials/breadcrumbs.php';
?>
<header class="page-header">
    <div>
        <h1>New order</h1>
        <p class="page-header__description">First choose who the order is for.</p>
    </div>
    <div class="page-header__actions">
        <a class="button button--secondary" href="/customers/new">New customer</a>
    </div>
</header>

<section class="card form-card">
    <form class="toolbar" method="get" action="/orders/new" role="search">
        <div class="field toolbar__search">
            <label for="customer">Name or email</label>
            <input type="search" id="customer" name="customer" value="<?= e($search) ?>">
        </div>
        <button type="submit" class="button button--secondary">Search</button>
    </form>

    <?php if ($customers === []) : ?>
        <p class="muted">No customer matches. Search matches the start of a name, or a whole email address.</p>
    <?php else : ?>
        <ul class="rows">
            <?php foreach ($customers as $customer) : ?>
                <li>
                    <a class="cell-link" href="/orders/new?customer_id=<?= e($customer->id) ?>">
                        <?= e($customer->name) ?></a>
                    <span class="cell-note">
                        <?= e(implode(', ', array_filter([$customer->email, $customer->address->city]))) ?></span>
                </li>
            <?php endforeach; ?>
        </ul>
        <?php if ($hasMore) : ?>
            <p class="field__help">Only the first <?= e(count($customers)) ?> are listed. Search to narrow the list.</p>
        <?php endif; ?>
    <?php endif; ?>
</section>
