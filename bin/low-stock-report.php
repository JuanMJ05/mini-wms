<?php

declare(strict_types=1);

use MiniWms\Core\Config;
use MiniWms\Core\Container;
use MiniWms\Core\SystemClock;
use MiniWms\Service\StockService;
use MiniWms\Support\Csv;

// Prints the products at or below their threshold, as text or with --format=csv.

require dirname(__DIR__) . '/vendor/autoload.php';

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$arguments = array_slice($argv, 1);
if ($arguments !== [] && $arguments !== ['--format=csv']) {
    fwrite(STDERR, "Usage: php bin/low-stock-report.php [--format=csv]\n");
    exit(2);
}

try {
    $config = Config::fromEnv(dirname(__DIR__));
    /** @var Closure(Config): Container $buildContainer */
    $buildContainer = require dirname(__DIR__) . '/config/container.php';
    // No row limit: the report lists every low product.
    $rows = $buildContainer($config)->get(StockService::class)->lowStock(PHP_INT_MAX);
} catch (Throwable $e) {
    // Driver messages can name the user and host, so only the code is shown for them.
    $reason = $e instanceof mysqli_sql_exception ? 'database error ' . $e->getCode() : $e->getMessage();
    fwrite(STDERR, 'Low stock report failed: ' . $reason . "\n");
    exit(1);
}

if ($arguments !== []) {
    Csv::writeRow(STDOUT, ['sku', 'name', 'available', 'threshold']);
    foreach ($rows as $row) {
        $product = $row->product;
        Csv::writeRow(STDOUT, [$product->sku, $product->name, $row->available(), $product->lowStockThreshold]);
    }
    exit(0);
}

printf("Low stock report, %s UTC\n\n", (new SystemClock())->now()->format('Y-m-d H:i'));
if ($rows === []) {
    echo "No product is at or below its threshold.\n";
    exit(0);
}

$width = max(array_map(static fn ($row): int => strlen($row->product->sku), $rows));
printf("%-{$width}s  Available  Threshold  Name\n", 'SKU');
foreach ($rows as $row) {
    printf(
        "%-{$width}s  %9d  %9d  %s\n",
        $row->product->sku,
        $row->available(),
        $row->product->lowStockThreshold,
        $row->product->name,
    );
}
