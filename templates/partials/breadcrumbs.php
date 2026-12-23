<?php

declare(strict_types=1);

/** @var list<array{string, ?string}> $crumbs label and link; the last one is the current page */

?>
<nav class="breadcrumbs" aria-label="Breadcrumb">
    <ol>
        <?php foreach ($crumbs as [$label, $href]) : ?>
            <li>
                <?php if ($href === null) : ?>
                    <span aria-current="page"><?= e($label) ?></span>
                <?php else : ?>
                    <a href="<?= e($href) ?>"><?= e($label) ?></a>
                <?php endif; ?>
            </li>
        <?php endforeach; ?>
    </ol>
</nav>
