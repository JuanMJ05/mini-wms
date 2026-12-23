<?php

declare(strict_types=1);

/**
 * @var MiniWms\Dto\User $currentUser
 * @var int $activeProducts
 * @var int $activeLocations
 * @var int $lowStockCount
 * @var list<MiniWms\Dto\ProductStock> $lowStock
 */

?>
<header class="page-header">
    <div>
        <h1>Dashboard</h1>
        <p class="page-header__description">
            Welcome, <?= e($currentUser->name) ?>. You are signed in as
            <strong><?= e($currentUser->role->value) ?></strong>.
        </p>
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
    <a class="stat<?= $lowStockCount > 0 ? ' stat--attention' : '' ?>" href="/inventory?low=1">
        <span class="stat__label">Low stock products</span>
        <span class="stat__value"><?= e($lowStockCount) ?></span>
    </a>
</div>

<div class="split">
    <section>
        <div class="section__header">
            <h2>Low stock</h2>
            <?php if ($lowStockCount > count($lowStock)) : ?>
                <a href="/inventory?low=1">See all <?= e($lowStockCount) ?></a>
            <?php endif; ?>
        </div>

        <?php if ($lowStock === []) : ?>
            <div class="card empty">
                <h3>Stock levels are fine</h3>
                <p>No product is at or below its threshold.</p>
            </div>
        <?php else : ?>
            <div class="table-wrap" role="region" aria-label="Low stock" tabindex="0">
                <table class="table">
                    <thead>
                        <tr>
                            <th scope="col">SKU</th>
                            <th scope="col">Name</th>
                            <th scope="col" class="num">Available</th>
                            <th scope="col" class="num">Threshold</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($lowStock as $row) : ?>
                            <tr>
                                <td>
                                    <a class="mono" href="/products/<?= e($row->product->id) ?>">
                                        <?= e($row->product->sku) ?></a>
                                </td>
                                <td class="cell-text"><?= e($row->product->name) ?></td>
                                <td class="num"><strong><?= e($row->available()) ?></strong></td>
                                <td class="num muted"><?= e($row->product->lowStockThreshold) ?></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>

    <section class="card">
        <h2>Your account</h2>
        <dl class="details">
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
</div>
