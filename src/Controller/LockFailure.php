<?php

declare(strict_types=1);

namespace MiniWms\Controller;

use MiniWms\Core\Database;
use MiniWms\Core\Logger;
use mysqli_sql_exception;

/** For an action the database gave up on because of a lock: it can be asked to be tried again. */
final class LockFailure
{
    /**
     * @param array<string, int|null> $context
     * @throws mysqli_sql_exception any other database error, which stays an error
     */
    public static function log(mysqli_sql_exception $e, Logger $logger, string $message, array $context): void
    {
        if (!Database::isLockFailure($e)) {
            throw $e;
        }
        $logger->error($message, [...$context, 'code' => $e->getCode()]);
    }
}
