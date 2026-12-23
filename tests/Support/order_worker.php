<?php

declare(strict_types=1);

use MiniWms\Core\Config;
use MiniWms\Core\Container;
use MiniWms\Core\Database;
use MiniWms\Enum\OrderStatus;
use MiniWms\Exception\InsufficientStockException;
use MiniWms\Exception\ValidationException;
use MiniWms\Service\OrderService;
use MiniWms\Service\ShipmentService;
use MiniWms\Service\ShopifyHmacVerifier;
use MiniWms\Service\StockService;
use MiniWms\Service\WebhookService;

// Started by the order and shipment concurrency tests as "action arguments":
//   reserve orderId...        pick orderId...
//   pick-all orderId...       keeps trying until every order is picked
//   transfer productId fromId toId times
//   deliver webhookId base64Body
//   ship orderId...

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
$secret = 'test-webhook-secret';
$container->set(ShopifyHmacVerifier::class, static fn (): ShopifyHmacVerifier => new ShopifyHmacVerifier($secret));
$orders = $container->get(OrderService::class);
$container->get(Database::class)->connection();

// All workers connect first and then start together.
echo "ready\n";
fgets(STDIN);

$action = $argv[1];
$arguments = array_slice($argv, 2);
$result = ['done' => 0, 'short' => 0, 'refused' => 0, 'errors' => []];
$attempt = static function (callable $work) use (&$result): void {
    try {
        $result[$work()]++;
    } catch (ValidationException | InsufficientStockException) {
        // Another worker got there first, or took the units.
        $result['refused']++;
    } catch (Throwable $e) {
        $result['errors'][] = $e::class . ' ' . $e->getCode() . ': ' . $e->getMessage();
    }
};
$pick = static function (int $id) use ($orders): string {
    $orders->pick($id, null);

    return 'done';
};

if ($action === 'reserve') {
    foreach (array_map('intval', $arguments) as $id) {
        $attempt(static fn (): string => $orders->reserve($id)->reserved ? 'done' : 'short');
    }
} elseif ($action === 'pick') {
    foreach (array_map('intval', $arguments) as $id) {
        $attempt(static fn (): string => $pick($id));
    }
} elseif ($action === 'pick-all') {
    $pending = array_map('intval', $arguments);
    $deadline = time() + 20;
    while ($pending !== [] && $result['errors'] === [] && time() < $deadline) {
        foreach ($pending as $index => $id) {
            if ($orders->get($id)->order->status === OrderStatus::Reserved) {
                $attempt(static fn (): string => $pick($id));
                unset($pending[$index]);
            }
        }
    }
} elseif ($action === 'ship') {
    $shipments = $container->get(ShipmentService::class);
    foreach (array_map('intval', $arguments) as $id) {
        $attempt(static function () use ($shipments, $id): string {
            $shipments->ship($id, null);

            return 'done';
        });
    }
} elseif ($action === 'transfer') {
    [$productId, $fromId, $toId, $times] = array_map('intval', $arguments);
    $stock = $container->get(StockService::class);
    for ($i = 0; $i < $times; $i++) {
        $attempt(static function () use ($stock, $productId, $fromId, $toId): string {
            $stock->transfer($productId, $fromId, $toId, 3, null);

            return 'done';
        });
    }
} else {
    [$webhookId, $body] = [$arguments[0], (string) base64_decode($arguments[1], true)];
    $signature = base64_encode(hash_hmac('sha256', $body, $secret, true));
    $webhooks = $container->get(WebhookService::class);
    $attempt(static function () use ($webhooks, $body, $signature, $webhookId): string {
        $webhooks->handle($body, $signature, $webhookId, 'orders/create', 'demo-shop.example');

        return 'done';
    });
}

echo json_encode($result, JSON_THROW_ON_ERROR), "\n";
