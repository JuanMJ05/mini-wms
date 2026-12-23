<?php

declare(strict_types=1);

namespace MiniWms\Exception;

use RuntimeException;

/** The carrier could not answer. The same call may work later. */
final class CarrierUnavailableException extends RuntimeException
{
}
