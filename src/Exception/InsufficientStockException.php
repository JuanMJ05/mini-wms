<?php

declare(strict_types=1);

namespace MiniWms\Exception;

use RuntimeException;

/** The message is safe to show to the user. */
final class InsufficientStockException extends RuntimeException
{
}
