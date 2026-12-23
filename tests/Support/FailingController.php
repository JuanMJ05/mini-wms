<?php

declare(strict_types=1);

namespace MiniWms\Tests\Support;

use MiniWms\Core\Response;
use RuntimeException;

final class FailingController
{
    public const MESSAGE = 'internal detail that must stay private';

    public function fail(): Response
    {
        throw new RuntimeException(self::MESSAGE);
    }
}
