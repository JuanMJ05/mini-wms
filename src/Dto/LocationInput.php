<?php

declare(strict_types=1);

namespace MiniWms\Dto;

/** Trimmed form values, not yet validated. */
final readonly class LocationInput
{
    public function __construct(
        public string $code,
        public string $description,
    ) {
    }
}
