<?php

declare(strict_types=1);

/**
 * @var MiniWms\Dto\ShipmentDetails $tracking
 * @var MiniWms\Dto\User $currentUser
 * @var string $csrfToken
 */

$shipment = $tracking->shipment;
?>
<section class="card shipment" aria-labelledby="shipment-title">
    <div class="section__header">
        <h2 id="shipment-title">Shipment</h2>
        <?php if ($currentUser->isAdmin() && $shipment->deliveredAt === null) : ?>
            <form method="post" action="/shipments/<?= e($shipment->id) ?>/sync">
                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                <button type="submit" class="button button--secondary">Sync now</button>
            </form>
        <?php endif; ?>
    </div>

    <div class="shipment__body">
        <dl class="details">
            <div>
                <dt>Carrier</dt>
                <dd>Simulated carrier</dd>
            </div>
            <div>
                <dt>Tracking number</dt>
                <dd class="mono"><?= e($shipment->trackingNumber) ?></dd>
            </div>
            <div>
                <dt>Status</dt>
                <dd><?php require __DIR__ . '/shipment-status.php'; ?></dd>
            </div>
            <div>
                <dt>Last synced</dt>
                <dd><?= $shipment->lastSyncedAt === null ? 'Not yet' : time_tag($shipment->lastSyncedAt) ?></dd>
            </div>
            <?php if ($shipment->lastError !== null) : ?>
                <div>
                    <dt>Last problem</dt>
                    <dd><?= e($shipment->lastError) ?></dd>
                </div>
            <?php endif; ?>
        </dl>

        <div>
            <h3>Tracking history</h3>
            <?php if ($tracking->events === []) : ?>
                <p class="muted">No tracking updates yet. They arrive with the next sync.</p>
            <?php else : ?>
                <ol class="timeline">
                    <?php foreach ($tracking->events as $event) : ?>
                        <li>
                            <strong><?= e($event->status->label()) ?></strong>
                            <span><?= e($event->description) ?></span>
                            <span class="timeline__when"><?= time_tag($event->occurredAt, relative: false) ?></span>
                        </li>
                    <?php endforeach; ?>
                </ol>
            <?php endif; ?>
        </div>
    </div>
</section>
