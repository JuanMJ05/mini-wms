<?php

declare(strict_types=1);

namespace MiniWms\Dto;

/** Trimmed form values, not yet validated. */
final readonly class OrderInput
{
    /** @param list<OrderLineInput> $lines */
    public function __construct(
        public string $customerId,
        public array $lines,
        public string $note = '',
    ) {
    }
}
