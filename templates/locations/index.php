<?php

declare(strict_types=1);

/**
 * @var MiniWms\Dto\User $currentUser
 * @var list<MiniWms\Dto\Location> $locations
 * @var MiniWms\Dto\WarehouseMap $map
 */

?>
<header class="page-header">
    <div>
        <h1>Locations</h1>
        <p class="page-header__description">The bins where stock is kept.</p>
    </div>
    <?php if ($currentUser->isAdmin()) : ?>
        <div class="page-header__actions">
            <a class="button" href="/locations/new">New location</a>
        </div>
    <?php endif; ?>
</header>

<?php if ($locations === []) : ?>
    <section class="card empty">
        <h2>No locations yet</h2>
        <p>Stock is received into a location, so at least one is needed.</p>
        <?php if ($currentUser->isAdmin()) : ?>
            <a class="button" href="/locations/new">New location</a>
        <?php endif; ?>
    </section>
<?php else : ?>
    <?php require __DIR__ . '/../partials/warehouse-map.php'; ?>

    <h2 class="section">All locations</h2>
    <div class="table-wrap table-wrap--tall" role="region" aria-label="Locations" tabindex="0">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col">Code</th>
                    <th scope="col">Description</th>
                    <th scope="col">Status</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($locations as $location) : ?>
                    <tr>
                        <td><a class="mono" href="/locations/<?= e($location->id) ?>"><?= e($location->code) ?></a></td>
                        <td class="cell-text"><?= e($location->description) ?></td>
                        <td>
                            <?php if ($location->isActive) : ?>
                                <span class="tag">Active</span>
                            <?php else : ?>
                                <span class="tag tag--off">Inactive</span>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>
