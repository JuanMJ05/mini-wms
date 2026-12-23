<?php

declare(strict_types=1);

/** @var MiniWms\Dto\User $currentUser */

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

<div class="split">
    <section class="card empty">
        <svg class="empty__art" viewBox="0 0 96 64" width="96" height="64" aria-hidden="true" focusable="false">
            <path d="M8 4v56M48 4v56M88 4v56M4 32h88M4 56h88"/>
            <path class="empty__slot" d="M56 40h24v16H56z"/>
        </svg>
        <h2>Nothing to report yet</h2>
        <p>Inventory, orders and shipments arrive in later phases.</p>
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
