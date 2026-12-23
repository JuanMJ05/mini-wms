<?php

declare(strict_types=1);

/**
 * @var list<MiniWms\Dto\Customer> $customers
 * @var string $search
 * @var array{previous: ?string, next: ?string} $pageLinks
 */

?>
<header class="page-header">
    <div>
        <h1>Customers</h1>
        <p class="page-header__description">Who orders, and where the goods go.</p>
    </div>
    <div class="page-header__actions">
        <a class="button" href="/customers/new">New customer</a>
    </div>
</header>

<form class="toolbar" method="get" action="/customers" role="search">
    <div class="field toolbar__search">
        <label for="q">Search by name or email</label>
        <input type="search" id="q" name="q" value="<?= e($search) ?>">
    </div>
    <button type="submit" class="button button--secondary">Search</button>
    <?php if ($search !== '') : ?>
        <a class="button button--quiet" href="/customers">Clear</a>
    <?php endif; ?>
</form>

<?php if ($customers === []) : ?>
    <section class="card empty">
        <?php if ($search !== '') : ?>
            <h2>No matching customers</h2>
            <p>Nothing matches "<?= e($search) ?>". Search matches the start of a name, or a whole email address.</p>
            <a class="button button--secondary" href="/customers">Show all customers</a>
        <?php else : ?>
            <h2>No customers yet</h2>
            <p>An order needs a customer to ship to.</p>
            <a class="button" href="/customers/new">New customer</a>
        <?php endif; ?>
    </section>
<?php else : ?>
    <div class="table-wrap table-wrap--tall" role="region" aria-label="Customers" tabindex="0">
        <table class="table">
            <thead>
                <tr>
                    <th scope="col">Name</th>
                    <th scope="col">Email</th>
                    <th scope="col">Phone</th>
                    <th scope="col">City</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($customers as $customer) : ?>
                    <tr>
                        <td class="cell-text">
                            <a class="cell-link" href="/customers/<?= e($customer->id) ?>"><?= e($customer->name) ?></a>
                        </td>
                        <td><?= e($customer->email) ?></td>
                        <td class="nowrap"><?= e($customer->phone) ?></td>
                        <td><?= e($customer->address->city) ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
    </div>
<?php endif; ?>

<?php require __DIR__ . '/../partials/pagination.php'; ?>
