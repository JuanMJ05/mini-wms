<?php

declare(strict_types=1);

namespace MiniWms\Dto;

final readonly class Bin
{
    /** @param int $step 0 when empty, otherwise 1 to 4 relative to the fullest location */
    public function __construct(
        public LocationTotals $totals,
        public int $step,
    ) {
    }
}
