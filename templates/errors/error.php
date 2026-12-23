<?php

declare(strict_types=1);

/**
 * @var string $title
 * @var string $message
 */

?>
<section class="card empty empty--page">
    <svg class="empty__art" viewBox="0 0 96 64" width="96" height="64" aria-hidden="true" focusable="false">
        <path d="M8 4v56M48 4v56M88 4v56M4 32h88M4 56h88"/>
        <path class="empty__slot" d="M56 40h24v16H56z"/>
    </svg>
    <h1><?= e($title) ?></h1>
    <p><?= e($message) ?></p>
    <p><a class="button button--secondary" href="/">Back to the dashboard</a></p>
</section>
