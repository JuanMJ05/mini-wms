<?php

declare(strict_types=1);

/**
 * @var string $content
 * @var string|null $title
 */

$currentUser ??= null;
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <title><?= isset($title) ? e($title) . ' - ' : '' ?>mini-wms</title>
    <link rel="icon" href="/assets/favicon.svg" type="image/svg+xml">
    <link rel="stylesheet" href="/assets/css/app.css">
    <script src="/assets/js/theme.js"></script>
    <script src="/assets/js/app.js" defer></script>
</head>
<body class="shell<?= $currentUser !== null ? ' shell--signed-in' : '' ?>">
    <a class="skip-link" href="#main">Skip to content</a>

    <header class="masthead">
        <a class="brand" href="/">
            <svg class="brand__mark" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false">
                <path d="M3 3h8v8H3zM3 13h8v8H3zM13 13h8v8h-8z"/>
                <path class="brand__bin" d="M13 3h8v8h-8z"/>
            </svg>
            mini-wms
        </a>

        <?php if ($currentUser !== null) : ?>
            <nav class="nav" aria-label="Main">
                <a class="nav__link" href="/"<?= $currentPath === '/' ? ' aria-current="page"' : '' ?>>
                    <svg viewBox="0 0 16 16" width="16" height="16" aria-hidden="true" focusable="false">
                        <path d="M2 2h5v7H2zM9 2h5v4H9zM9 8h5v6H9zM2 11h5v3H2z"/>
                    </svg>
                    Dashboard
                </a>
            </nav>

            <div class="account">
                <p class="account__who">
                    <span class="account__name"><?= e($currentUser->name) ?></span>
                    <span class="badge"><?= e($currentUser->role->value) ?></span>
                </p>
                <form method="post" action="/logout">
                    <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">
                    <button type="submit" class="button button--secondary">Log out</button>
                </form>
            </div>
        <?php endif; ?>
    </header>

    <div class="shell__body">
        <main class="main" id="main" tabindex="-1">
            <?php if (($flashes ?? []) !== []) : ?>
                <div class="flashes" role="status">
                    <?php foreach ($flashes as $flash) : ?>
                        <div class="alert alert--<?= e($flash['type']) ?>">
                            <p><?= e($flash['message']) ?></p>
                            <button type="button" class="alert__dismiss" data-dismiss>
                                <span class="visually-hidden">Dismiss message</span>
                            </button>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php endif; ?>

            <?= $content ?>
        </main>

        <footer class="footer">
            <p>Sample project. The carrier integration is simulated.</p>

            <fieldset class="theme-switch">
                <legend class="visually-hidden">Colour theme</legend>
                <label><input type="radio" name="theme" value="system" checked><span>System</span></label>
                <label><input type="radio" name="theme" value="light"><span>Light</span></label>
                <label><input type="radio" name="theme" value="dark"><span>Dark</span></label>
            </fieldset>
        </footer>
    </div>
</body>
</html>
