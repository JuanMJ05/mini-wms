<?php

declare(strict_types=1);

use MiniWms\Enum\WebhookStatus;

/**
 * @var list<MiniWms\Dto\WebhookEvent> $events
 * @var array{previous: ?string, next: ?string} $pageLinks
 * @var string $csrfToken
 */

?>
<header class="page-header">
    <div>
        <h1>Webhooks</h1>
        <p class="page-header__description">Deliveries received from Shopify, newest first.</p>
    </div>
</header>

<div class="table-wrap table-wrap--tall" role="region" aria-label="Webhook events" tabindex="0">
    <table class="table">
        <thead>
            <tr>
                <th scope="col">Received</th>
                <th scope="col">Status</th>
                <th scope="col">Order</th>
                <th scope="col">Error</th>
                <th scope="col">Topic</th>
                <th scope="col">Shop</th>
                <th scope="col">Webhook id</th>
                <th scope="col"><span class="visually-hidden">Actions</span></th>
            </tr>
        </thead>
        <tbody>
            <?php foreach ($events as $event) : ?>
                <tr>
                    <td class="nowrap"><?= time_tag($event->receivedAt, relative: false) ?></td>
                    <td>
                        <span class="tag tag--<?= e($event->status->value) ?>">
                            <?= e(ucfirst($event->status->value)) ?></span>
                    </td>
                    <td class="nowrap">
                        <?php if ($event->orderId !== null) : ?>
                            <a href="/orders/<?= e($event->orderId) ?>">View order</a>
                        <?php else : ?>
                            <span class="muted">None</span>
                        <?php endif; ?>
                    </td>
                    <td class="cell-text"><?= e($event->error) ?></td>
                    <td class="nowrap"><?= e($event->topic) ?></td>
                    <td class="nowrap"><?= e($event->shopDomain) ?></td>
                    <td><span class="mono"><?= e($event->webhookId) ?></span></td>
                    <td>
                        <?php if ($event->status !== WebhookStatus::Processed) : ?>
                            <form method="post" action="/webhooks/<?= e($event->id) ?>/retry">
                                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                                <button type="submit" class="button button--secondary">Retry</button>
                            </form>
                        <?php endif; ?>
                    </td>
                </tr>
            <?php endforeach; ?>
            <?php if ($events === []) : ?>
                <tr>
                    <td class="table__empty" colspan="8">No webhooks received yet.</td>
                </tr>
            <?php endif; ?>
        </tbody>
    </table>
</div>

<?php require __DIR__ . '/../partials/pagination.php'; ?>
