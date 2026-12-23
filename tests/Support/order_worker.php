<?php

declare(strict_types=1);

use MiniWms\Core\Config;
use MiniWms\Core\Container;
use MiniWms\Core\Database;
use MiniWms\Exception\ValidationException;
use MiniWms\Service\OrderService;

// Started by ReservationConcurrencyTest: the ids of the orders to reserve, in that order.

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
$orders = $container->get(OrderService::class);
$container->get(Database::class)->connection();

// All workers connect first and then start together.
echo "ready\n";
fgets(STDIN);

$result = ['reserved' => 0, 'short' => 0, 'taken' => 0, 'errors' => []];
foreach (array_map('intval', array_slice($argv, 1)) as $orderId) {
    try {
        $result[$orders->reserve($orderId)->reserved ? 'reserved' : 'short']++;
    } catch (ValidationException) {
        // The other worker with this order reserved it first.
        $result['taken']++;
    } catch (Throwable $e) {
        $result['errors'][] = $e::class . ' ' . $e->getCode() . ': ' . $e->getMessage();
    }
}

echo json_encode($result, JSON_THROW_ON_ERROR), "\n";
