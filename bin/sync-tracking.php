<?php

declare(strict_types=1);

use MiniWms\Core\Config;
use MiniWms\Core\Container;
use MiniWms\Service\ShipmentService;
use MiniWms\Support\LockFile;

// Shipments handled by one run. The rest stays due for the next one.
const SYNC_LIMIT = 500;

require dirname(__DIR__) . '/vendor/autoload.php';

if (PHP_SAPI !== 'cli') {
    exit(1);
}

try {
    $config = Config::fromEnv(dirname(__DIR__));

    $lock = LockFile::acquire($config->storagePath() . '/locks/sync-tracking-' . $config->dbName . '.lock');
    if ($lock === null) {
        echo "Another tracking sync is still running, nothing to do.\n";
        exit(0);
    }

    /** @var Closure(Config): Container $buildContainer */
    $buildContainer = require dirname(__DIR__) . '/config/container.php';
    $report = $buildContainer($config)->get(ShipmentService::class)->syncDue(SYNC_LIMIT);
} catch (Throwable $e) {
    // Driver messages can name the user and host, so only the code is shown for them.
    $reason = $e instanceof mysqli_sql_exception ? 'database error ' . $e->getCode() : $e->getMessage();
    fwrite(STDERR, 'Tracking sync failed: ' . $reason . "\n");
    exit(1);
}

printf("Tracking sync: %d synced, %d delivered, %d failed.\n", $report->synced, $report->delivered, $report->failed);
// A carrier that is down is normal and retried later. Anything else is for a person: cron mails it.
if ($report->errors > 0) {
    fprintf(STDERR, "Tracking sync failed for %d shipments, see storage/logs/app.log.\n", $report->errors);
    exit(1);
}
