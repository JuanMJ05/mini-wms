<?php

declare(strict_types=1);

use MiniWms\Core\Config;
use MiniWms\Core\Database;
use MiniWms\Core\Migrator;

$rootPath = dirname(__DIR__);

require $rootPath . '/vendor/autoload.php';

try {
    $config = Config::fromEnv($rootPath);
    $migrator = new Migrator(Database::fromConfig($config), $config->migrationsPath());
    $applied = $migrator->migrate();
} catch (Throwable $e) {
    // A failed migration wraps the cause, and its own message names the version.
    $cause = $e->getPrevious() ?? $e;
    // Driver messages can name the user and host, so only report the error code for them.
    $reason = $cause instanceof mysqli_sql_exception ? 'database error ' . $cause->getCode() : $cause->getMessage();
    if ($cause !== $e) {
        $reason = $e->getMessage() . ': ' . $reason;
    }
    fwrite(STDERR, 'Migration failed: ' . $reason . PHP_EOL);
    exit(1);
}

foreach ($applied as $version) {
    echo 'Applied ' . $version . PHP_EOL;
}

if ($applied === []) {
    echo 'Nothing to migrate.' . PHP_EOL;
}
