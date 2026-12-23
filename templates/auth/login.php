<?php

declare(strict_types=1);

/**
 * @var string $email
 * @var string|null $error
 * @var string $csrfToken
 */

?>
<div class="signin">
    <div class="signin__identity">
        <p class="brand brand--large">
            <svg class="brand__mark" viewBox="0 0 24 24" width="24" height="24" aria-hidden="true" focusable="false">
                <path d="M3 3h8v8H3zM3 13h8v8H3zM13 13h8v8h-8z"/>
                <path class="brand__bin" d="M13 3h8v8h-8z"/>
            </svg>
            mini-wms
        </p>
        <p class="signin__tagline">Warehouse and sales management</p>

        <svg class="rack" viewBox="0 0 400 304" aria-hidden="true" focusable="false">
            <path class="rack__frame" d="M4 0v304M136 0v304M268 0v304M396 0v304"/>
            <path class="rack__frame" d="M4 72h392M4 146h392M4 220h392M4 294h392"/>
            <path class="rack__box" d="M16 30h52v40H16zM74 42h52v28H74zM280 22h104v48H280z"/>
            <path class="rack__box" d="M16 96h110v48H16zM148 112h52v32h-52zM332 104h52v40h-52z"/>
            <path class="rack__box" d="M74 178h52v40H74zM206 170h50v48h-50zM280 188h48v30h-48zM334 188h50v30h-50z"/>
            <path class="rack__box" d="M16 244h52v48H16zM74 244h52v48H74zM148 262h108v30H148z"/>
            <path class="rack__stock" d="M148 30h52v40h-52zM280 104h46v40h-46zM16 178h52v40H16zM280 252h104v40H280z"/>
            <path class="rack__pick" d="M206 100h50v44h-50z"/>
            <path class="rack__label" d="M216 116h30M216 126h18"/>
        </svg>
    </div>

    <div class="signin__panel">
        <section class="signin__form">
            <h1>Sign in</h1>
            <p class="signin__lead">Enter your email and password to continue.</p>

            <?php if ($error !== null) : ?>
                <p class="alert alert--error" role="alert" id="login-error"><?= e($error) ?></p>
            <?php endif; ?>

            <form method="post" action="/login">
                <input type="hidden" name="_csrf" value="<?= e($csrfToken) ?>">

                <div class="field">
                    <label for="email">Email</label>
                    <input type="email" id="email" name="email" value="<?= e($email) ?>" autocomplete="username"
                        required<?= $error !== null ? ' aria-invalid="true" aria-describedby="login-error"' : '' ?>>
                </div>

                <div class="field">
                    <label for="password">Password</label>
                    <div class="reveal">
                        <input type="password" id="password" name="password" autocomplete="current-password"
                            required<?= $error !== null ? ' aria-invalid="true" aria-describedby="login-error"' : '' ?>>
                        <button type="button" class="reveal__toggle" data-reveal aria-controls="password"
                            aria-pressed="false">
                            <span class="visually-hidden">Show password</span>
                        </button>
                    </div>
                </div>

                <button type="submit" class="button button--block">Sign in</button>
            </form>
        </section>
    </div>
</div>
