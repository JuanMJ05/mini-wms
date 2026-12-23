<?php

declare(strict_types=1);

namespace MiniWms\Dto;

/** @template T */
final readonly class Page
{
    /** @param list<T> $items */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
        public ?string $previousCursor,
    ) {
    }

    /**
     * Keyset pagination. $fetch returns up to $limit rows past the cursor: in list order going
     * forward, in reverse list order going backward. One extra row shows whether more exist.
     * A cursor with nothing on its side yields the first page.
     *
     * @template TItem
     * @param callable(?string, bool, int): list<TItem> $fetch arguments: cursor, backward, limit
     * @param callable(TItem): string $cursorOf
     * @return self<TItem>
     */
    public static function keyset(
        ?string $after,
        ?string $before,
        int $size,
        callable $fetch,
        callable $cursorOf,
    ): self {
        $cursor = $after ?? $before;
        $backward = $after === null && $before !== null;
        $rows = $fetch($cursor, $backward, $size + 1);
        if ($rows === [] && $cursor !== null) {
            $cursor = null;
            $backward = false;
            $rows = $fetch(null, false, $size + 1);
        }

        $hasMore = count($rows) > $size;
        $items = array_slice($rows, 0, $size);
        if ($backward) {
            $items = array_reverse($items);
        }
        if ($items === []) {
            return new self([], null, null);
        }

        $follows = $backward || $hasMore;
        $precedes = $backward ? $hasMore : $cursor !== null;

        return new self(
            $items,
            $follows ? $cursorOf($items[count($items) - 1]) : null,
            $precedes ? $cursorOf($items[0]) : null,
        );
    }
}
