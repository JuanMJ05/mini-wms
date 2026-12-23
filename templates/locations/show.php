<?php

declare(strict_types=1);

/**
 * @var MiniWms\Dto\User $currentUser
 * @var MiniWms\Dto\Location $location
 * @var list<MiniWms\Dto\ProductStock> $levels
 * @var string $csrfToken
 */

$crumbs = [['Locations', '/locations'], [$location->code, null]];
require __DIR__ . '/../partials/breadcrumbs.php';
?>
<header class="page-header">
    <div>
        <h1>Location <span class="mono"><?= e($location->code) ?></span></h1>
        <p class="page-header__description">
            <?= e($location->description) ?>
            <?php if (!$location->isActive) : ?>
                <span class="tag tag--off">Inactive</span>
            <?php endif; ?>
        </p>
    </div>
    <?php if ($currentUser->isAdmin()) : ?>
        <div class="page-header__actions">
            <a class="button button--secondary" href="/locations/<?= e($location->id) ?>/edit">Edit</a>
            <form method="post"
                action="/locations/<?= e($location->id) ?>/<?= $location->isActive ? 'deactivate' : 'activate' ?>">
                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                <button type="submit" class="button button--secondary">
                    <?= $location->isActive ? 'Deactivate' : 'Activate' ?>
                </button>
            </form>
        </div>
    <?php endif; ?>
</header>

<?php if ($levels === []) : ?>
    <section class="card empty">
        <h2>This location is empty</h2>
        <p>Products appear here once stock is received or transferred in.</p>
        <?php if ($location->isActive) : ?>
            <a class="button button--secondary" href="/inventory/receive">Receive stock</a>
        <?php endif; ?>
    </section>
<?php else : ?>
    <?php
    $rows = $levels;
    require __DIR__ . '/../partials/levels.php';
    ?>
<?php endif; ?>
