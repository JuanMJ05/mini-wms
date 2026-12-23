<?php

declare(strict_types=1);

namespace MiniWms\Exception;

use RuntimeException;

/** The carrier refused the request. Repeating it gives the same answer. */
final class CarrierRejectedException extends RuntimeException
{
}
