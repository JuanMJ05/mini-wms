<?php

declare(strict_types=1);

use MiniWms\Core\Config;
use MiniWms\Core\Container;
use MiniWms\Core\Database;
use MiniWms\Exception\InsufficientStockException;
use MiniWms\Service\StockService;

// Started by StockConcurrencyTest: productId locationId change times.
// A positive change receives that many units, a negative one adjusts them away.

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$root = dirname(__DIR__, 2);
$config = Config::fromEnv($root);
if (!str_ends_with($config->dbName, '_test')) {
    fwrite(STDERR, "The worker only runs against a test database.\n");
    exit(1);
}

/** @var Closure(Config): Container $buildContainer */
$buildContainer = require $root . '/config/container.php';
$container = $buildContainer($config);
$stock = $container->get(StockService::class);
$container->get(Database::class)->connection();

[, $productId, $locationId, $change, $times] = array_map('intval', $argv);

// All workers connect first and then start together.
echo "ready\n";
fgets(STDIN);
if ($change > 0) {
    // Lets the removals run for a while against the row that does not exist yet.
    usleep(20000);
}

$result = ['accepted' => 0, 'refused' => 0, 'errors' => []];
for ($i = 0; $i < $times; $i++) {
    try {
        if ($change > 0) {
            $stock->receive($productId, $locationId, $change, null);
        } else {
            $stock->adjust($productId, $locationId, $change, 'count', null);
        }
        $result['accepted']++;
    } catch (InsufficientStockException) {
        $result['refused']++;
    } catch (Throwable $e) {
        $result['errors'][] = $e::class . ' ' . $e->getCode() . ': ' . $e->getMessage();
    }
}

echo json_encode($result, JSON_THROW_ON_ERROR), "\n";
