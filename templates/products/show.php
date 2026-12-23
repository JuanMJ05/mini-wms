<?php

declare(strict_types=1);

/**
 * @var MiniWms\Dto\User $currentUser
 * @var MiniWms\Dto\Product $product
 * @var string $price
 * @var list<MiniWms\Dto\LocationStock> $levels
 * @var MiniWms\Dto\ProductStock $total
 * @var list<MiniWms\Dto\MovementRecord> $movements
 * @var string $csrfToken
 * @var list<MiniWms\Support\Chart\Segment> $segments
 * @var MiniWms\Support\Chart\StockLineChart $history
 */

$sku = http_build_query(['sku' => $product->sku]);
$crumbs = [['Products', '/products'], [$product->sku, null]];
require __DIR__ . '/../partials/breadcrumbs.php';
?>
<header class="page-header">
    <div>
        <h1><?= e($product->name) ?></h1>
        <p class="page-header__description">
            <span class="mono"><?= e($product->sku) ?></span>
            <?php if (!$product->isActive) : ?>
                <span class="tag tag--off">Archived</span>
            <?php elseif ($total->isLow()) : ?>
                <span class="tag tag--low">Low stock</span>
            <?php endif; ?>
        </p>
    </div>
    <div class="page-header__actions">
        <a class="button" href="/inventory/receive?<?= e($sku) ?>">Receive</a>
        <a class="button button--secondary" href="/inventory/transfer?<?= e($sku) ?>">Transfer</a>
        <?php if ($currentUser->isAdmin()) : ?>
            <a class="button button--secondary" href="/inventory/adjust?<?= e($sku) ?>">Adjust</a>
        <?php endif; ?>
    </div>
</header>

<div class="split">
    <section>
        <h2>Stock by location</h2>
        <?php if ($segments !== []) : ?>
            <?php require __DIR__ . '/../partials/distribution.php'; ?>
        <?php endif; ?>
        <div class="table-wrap" role="region" aria-label="Stock by location" tabindex="0">
            <table class="table">
                <thead>
                    <tr>
                        <th scope="col">Location</th>
                        <th scope="col" class="num">On hand</th>
                        <th scope="col" class="num">Reserved</th>
                        <th scope="col" class="num">Available</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($levels as $level) : ?>
                        <tr>
                            <td>
                                <a class="mono" href="/locations/<?= e($level->location->id) ?>">
                                    <?= e($level->location->code) ?></a>
                            </td>
                            <td class="num"><?= e($level->onHand) ?></td>
                            <td class="num"><?= e($level->reserved) ?></td>
                            <td class="num"><?= e($level->available()) ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ($levels === []) : ?>
                        <tr>
                            <td class="table__empty" colspan="4">No stock in any location.</td>
                        </tr>
                    <?php endif; ?>
                </tbody>
                <tfoot>
                    <tr>
                        <th scope="row">Total</th>
                        <td class="num" data-total="on-hand"><?= e($total->onHand) ?></td>
                        <td class="num" data-total="reserved"><?= e($total->reserved) ?></td>
                        <td class="num" data-total="available"><?= e($total->available()) ?></td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <h2 class="section">On hand, last 30 days</h2>
        <?php if ($history->isEmpty()) : ?>
            <p class="muted">No stock at the end of any of the last 30 days.</p>
        <?php else : ?>
            <?php require __DIR__ . '/../partials/history-chart.php'; ?>
        <?php endif; ?>
    </section>

    <section class="card">
        <h2>Details</h2>
        <dl class="details">
            <div>
                <dt>SKU</dt>
                <dd class="mono"><?= e($product->sku) ?></dd>
            </div>
            <div>
                <dt>Barcode</dt>
                <dd class="mono"><?= e($product->barcode ?? 'None') ?></dd>
            </div>
            <div>
                <dt>Unit price</dt>
                <dd><?= e($price) ?></dd>
            </div>
            <div>
                <dt>Low stock threshold</dt>
                <dd><?= e($product->lowStockThreshold === 0 ? 'Off' : $product->lowStockThreshold) ?></dd>
            </div>
            <div>
                <dt>Status</dt>
                <dd><?= $product->isActive ? 'Active' : 'Archived' ?></dd>
            </div>
        </dl>

        <?php if ($currentUser->isAdmin()) : ?>
            <div class="card__actions">
                <a class="button button--secondary" href="/products/<?= e($product->id) ?>/edit">Edit</a>
                <form method="post"
                    action="/products/<?= e($product->id) ?>/<?= $product->isActive ? 'archive' : 'restore' ?>">
                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                    <button type="submit" class="button button--secondary">
                        <?= $product->isActive ? 'Archive' : 'Restore' ?>
                    </button>
                </form>
                <form method="post" action="/products/<?= e($product->id) ?>/delete"
                    data-confirm="Delete <?= e($product->sku) ?>? This cannot be undone.">
                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                    <button type="submit" class="button button--danger">Delete</button>
                </form>
            </div>
        <?php endif; ?>
    </section>
</div>

<section class="section">
    <div class="section__header">
        <h2>Recent movements</h2>
        <a href="/inventory/movements?<?= e(http_build_query(['product' => $product->sku])) ?>">Full history</a>
    </div>
    <?php
    $showProduct = false;
    require __DIR__ . '/../partials/movements.php';
    ?>
</section>
