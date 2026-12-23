<?php

declare(strict_types=1);

namespace MiniWms\Controller;

use MiniWms\Dto\Page;

final class PageLinks
{
    /**
     * @param Page<covariant mixed> $page
     * @param array<string, string> $filters
     * @return array{previous: ?string, next: ?string}
     */
    public static function for(Page $page, string $path, array $filters): array
    {
        $filters = array_filter($filters, static fn (string $value): bool => $value !== '');
        $link = static fn (string $key, string $cursor): string
            => $path . '?' . http_build_query([...$filters, $key => $cursor]);

        return [
            'previous' => $page->previousCursor === null ? null : $link('before', $page->previousCursor),
            'next' => $page->nextCursor === null ? null : $link('after', $page->nextCursor),
        ];
    }
}
