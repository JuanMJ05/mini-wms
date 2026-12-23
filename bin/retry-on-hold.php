<?php

declare(strict_types=1);

use MiniWms\Core\Config;
use MiniWms\Core\Container;
use MiniWms\Service\OrderService;
use MiniWms\Support\LockFile;

require dirname(__DIR__) . '/vendor/autoload.php';

if (PHP_SAPI !== 'cli') {
    exit(1);
}

try {
    $config = Config::fromEnv(dirname(__DIR__));

    $lock = LockFile::acquire($config->storagePath() . '/locks/retry-on-hold-' . $config->dbName . '.lock');
    if ($lock === null) {
        echo "Another retry of orders on hold is still running, nothing to do.\n";
        exit(0);
    }

    /** @var Closure(Config): Container $buildContainer */
    $buildContainer = require dirname(__DIR__) . '/config/container.php';
    $report = $buildContainer($config)->get(OrderService::class)->retryOnHold();
} catch (Throwable $e) {
    // Driver messages can name the user and host, so only the code is shown for them.
    $reason = $e instanceof mysqli_sql_exception ? 'database error ' . $e->getCode() : $e->getMessage();
    fwrite(STDERR, 'Retry of orders on hold failed: ' . $reason . "\n");
    exit(1);
}

printf("Orders on hold reserved: %d.\n", $report->reserved);
// Cron mails what is written here.
if ($report->failed > 0) {
    fprintf(STDERR, "Retry of orders on hold failed for %d orders, see storage/logs/app.log.\n", $report->failed);
    exit(1);
}
