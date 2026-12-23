<?php

declare(strict_types=1);

/** @var array{previous: ?string, next: ?string} $pageLinks */

?>
<?php if ($pageLinks['previous'] !== null || $pageLinks['next'] !== null) : ?>
    <nav class="pagination" aria-label="Pages">
        <?php if ($pageLinks['previous'] !== null) : ?>
            <a class="button button--secondary pagination__previous" href="<?= e($pageLinks['previous']) ?>"
                rel="prev">Previous</a>
        <?php else : ?>
            <span class="button pagination__previous" aria-disabled="true">Previous</span>
        <?php endif; ?>
        <?php if ($pageLinks['next'] !== null) : ?>
            <a class="button button--secondary pagination__next" href="<?= e($pageLinks['next']) ?>" rel="next">Next</a>
        <?php else : ?>
            <span class="button pagination__next" aria-disabled="true">Next</span>
        <?php endif; ?>
    </nav>
<?php endif; ?>
