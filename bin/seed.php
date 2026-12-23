<?php

declare(strict_types=1);

use MiniWms\Core\Clock;
use MiniWms\Core\Config;
use MiniWms\Core\Container;
use MiniWms\Core\Env;
use MiniWms\Dto\CustomerInput;
use MiniWms\Dto\LocationInput;
use MiniWms\Dto\OrderInput;
use MiniWms\Dto\OrderLineInput;
use MiniWms\Dto\ProductInput;
use MiniWms\Enum\Role;
use MiniWms\Enum\WebhookOutcome;
use MiniWms\Repository\UserRepository;
use MiniWms\Service\AuthService;
use MiniWms\Service\CustomerService;
use MiniWms\Service\LocationService;
use MiniWms\Service\OrderService;
use MiniWms\Service\ProductService;
use MiniWms\Service\ShipmentService;
use MiniWms\Service\StockService;
use MiniWms\Service\WebhookService;

require dirname(__DIR__) . '/vendor/autoload.php';

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$config = Config::fromEnv(dirname(__DIR__));

if ($config->isProduction()) {
    fwrite(STDERR, "Refusing to seed demo users in production.\n");
    exit(1);
}

/** @var Closure(Config): Container $buildContainer */
$buildContainer = require dirname(__DIR__) . '/config/container.php';
$container = $buildContainer($config);

// The demo history is replayed over about three weeks, so the services get a clock the script can move.
$clock = new class implements Clock {
    private ?DateTimeImmutable $time = null;

    public function now(): DateTimeImmutable
    {
        return $this->time ?? new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }

    /**
     * Moves to a time of day some days ago. Entries are replayed in order, so the clock never
     * goes back, and an entry later than the real time is squeezed in just before it.
     */
    public function moveTo(int $daysAgo, string $timeOfDay): void
    {
        $previous = $this->time;
        $this->time = null;
        $now = $this->now();
        $time = $now->modify('-' . $daysAgo . ' days')->modify($timeOfDay);
        if ($time > $now) {
            [$hours, $minutes] = array_map('intval', explode(':', $timeOfDay));
            $early = $now->modify('-' . (24 * 60 - $hours * 60 - $minutes) . ' seconds');
            $time = max($now->setTime(0, 0), $early);
        }
        if ($previous !== null && $time <= $previous) {
            $time = min($now, $previous->modify('+1 second'));
        }
        $this->time = $time;
    }
};
$container->set(Clock::class, static fn (): Clock => $clock);

$users = $container->get(UserRepository::class);

$demoUsers = [
    ['admin@example.com', 'Demo Admin', Role::Admin, 'SEED_ADMIN_PASSWORD'],
    ['clerk@example.com', 'Demo Clerk', Role::Clerk, 'SEED_CLERK_PASSWORD'],
];

foreach ($demoUsers as [$email, $name, $role, $passwordVariable]) {
    if ($users->findByEmail($email) !== null) {
        echo "Skipped {$email}: already exists.\n";
        continue;
    }

    $users->create($email, $name, $role, AuthService::hashPassword(Env::require($passwordVariable)));
    echo "Created {$email} ({$role->value}); password taken from {$passwordVariable}.\n";
}

$products = $container->get(ProductService::class);
$locations = $container->get(LocationService::class);
$stock = $container->get(StockService::class);
$customers = $container->get(CustomerService::class);
$orders = $container->get(OrderService::class);
$shipping = $container->get(ShipmentService::class);
$webhooks = $container->get(WebhookService::class);

if ($products->list('', null, null)->items !== []) {
    echo "Skipped demo inventory: products already exist.\n";
    exit(0);
}

$userId = $users->findByEmail('admin@example.com')?->id;

$locationIds = [];
foreach ($locations->all() as $location) {
    $locationIds[$location->code] = $location->id;
}

$demoLocations = [
    'A-01-01' => 'Aisle A, rack 1, level 1',
    'A-01-02' => 'Aisle A, rack 1, level 2',
    'A-01-03' => 'Aisle A, rack 1, level 3',
    'A-02-01' => 'Aisle A, rack 2, level 1',
    'A-02-02' => 'Aisle A, rack 2, level 2',
    'A-03-01' => 'Aisle A, rack 3, level 1',
    'A-03-02' => 'Aisle A, rack 3, level 2, damaged shelf',
    'B-01-01' => 'Aisle B, rack 1, level 1',
    'B-01-02' => 'Aisle B, rack 1, level 2',
    'B-02-01' => 'Aisle B, rack 2, level 1',
    'B-02-02' => 'Aisle B, rack 2, level 2',
    'R-01-01' => 'Receiving area',
    'DOCK' => 'Dispatch dock',
];

foreach ($demoLocations as $code => $description) {
    if (isset($locationIds[$code])) {
        continue;
    }
    $locationIds[$code] = $locations->create(new LocationInput($code, $description));
    if ($code === 'A-03-02') {
        $locations->deactivate($locationIds[$code]);
    }
}

// SKU, barcode, name, unit price, low stock threshold, location, opening quantity.
$demoProducts = [
    ['BOX-S', '2000000000015', 'Shipping box, small', '0.45', '100', 'A-01-01', 220],
    ['BOX-M', '2000000000022', 'Shipping box, medium', '0.70', '100', 'A-01-02', 160],
    ['BOX-L', '2000000000039', 'Shipping box, large', '1.10', '60', 'A-02-01', 90],
    ['TAPE-48', '2000000000046', 'Packing tape 48 mm', '1.95', '30', 'A-02-02', 48],
    ['LABEL-4X6', '2000000000053', 'Thermal labels 4 x 6 in, roll', '8.90', '12', 'B-01-01', 20],
    ['WRAP-500', '2000000000060', 'Stretch wrap 500 mm', '11.50', '10', 'B-01-02', 18],
    ['MUG-WHT', '2000000000077', 'Ceramic mug, white', '6.50', '24', 'B-02-01', 48],
    ['BOTTLE-750', '2000000000084', 'Steel bottle 750 ml', '12.50', '20', 'R-01-01', 30],
    ['NOTE-A5', '2000000000091', 'Notebook A5, ruled', '3.25', '50', 'R-01-01', 80],
    ['PEN-BLK', '', 'Ballpoint pen, black', '0.60', '100', 'A-01-01', 150],
    ['TOTE-NAT', '', 'Cotton tote bag, natural', '4.80', '25', 'B-02-01', 40],
    ['LAMP-DESK', '', 'Desk lamp, adjustable', '27.90', '5', 'A-02-01', 9],
];

// Everything that was already on the shelves, dated before the two weeks of activity
// so the opening quantities do not dwarf the daily figures.
$productIds = [];
$clock->moveTo(20, '08:00');
foreach ($demoProducts as [$sku, $barcode, $name, $price, $threshold, $code, $quantity]) {
    $productIds[$sku] = $products->create(new ProductInput($sku, $barcode, $name, $price, $threshold));
    $stock->receive($productIds[$sku], $locationIds[$code], $quantity, $userId, 'Opening stock');
}

// Days ago, time, operation, SKU, quantity, then the location(s) or the reason. Days 9 and 3 are quiet.
$history = [
    [12, '09:10', 'receive', 'BOX-S', 200, 'R-01-01'],
    [12, '11:40', 'transfer', 'BOX-S', 200, 'R-01-01', 'A-01-01'],
    [11, '08:30', 'receive', 'BOTTLE-750', 48, 'R-01-01'],
    [11, '09:05', 'receive', 'TAPE-48', 96, 'R-01-01'],
    [11, '14:20', 'transfer', 'BOTTLE-750', 60, 'R-01-01', 'B-02-01'],
    [11, '14:45', 'transfer', 'TAPE-48', 96, 'R-01-01', 'A-02-02'],
    [10, '16:15', 'adjust', 'MUG-WHT', -3, 'B-02-01', 'Damaged during counting'],
    [8, '08:15', 'receive', 'BOX-M', 240, 'R-01-01'],
    [8, '08:50', 'receive', 'LABEL-4X6', 24, 'R-01-01'],
    [8, '10:30', 'transfer', 'BOX-M', 240, 'R-01-01', 'A-01-02'],
    [8, '10:55', 'transfer', 'LABEL-4X6', 24, 'R-01-01', 'B-01-01'],
    [7, '09:20', 'receive', 'NOTE-A5', 160, 'R-01-01'],
    [7, '13:00', 'transfer', 'NOTE-A5', 180, 'R-01-01', 'B-01-01'],
    [6, '10:05', 'receive', 'PEN-BLK', 100, 'R-01-01'],
    [6, '11:30', 'transfer', 'PEN-BLK', 100, 'R-01-01', 'A-01-01'],
    [6, '15:40', 'adjust', 'WRAP-500', -4, 'B-01-02', 'Torn rolls'],
    [5, '08:40', 'receive', 'BOX-S', 150, 'R-01-01'],
    [5, '09:00', 'receive', 'TOTE-NAT', 30, 'R-01-01'],
    [5, '12:10', 'transfer', 'BOX-S', 150, 'R-01-01', 'A-01-01'],
    [5, '12:30', 'transfer', 'TOTE-NAT', 30, 'R-01-01', 'A-03-01'],
    [4, '11:00', 'adjust', 'BOX-L', -25, 'A-02-01', 'Water damage'],
    [4, '11:20', 'adjust', 'LAMP-DESK', -5, 'A-02-01', 'Display samples'],
    [2, '08:20', 'receive', 'MUG-WHT', 96, 'R-01-01'],
    [2, '08:35', 'receive', 'BOTTLE-750', 24, 'R-01-01'],
    [2, '13:15', 'transfer', 'MUG-WHT', 72, 'R-01-01', 'B-02-01'],
    [1, '09:30', 'adjust', 'BOX-L', -20, 'A-02-01', 'Count correction'],
    [1, '10:00', 'adjust', 'WRAP-500', -6, 'B-01-02', 'Damaged on the dock'],
    [1, '14:00', 'transfer', 'BOTTLE-750', 24, 'R-01-01', 'A-01-03'],
    [0, '08:10', 'receive', 'BOX-M', 80, 'R-01-01'],
    [0, '08:45', 'transfer', 'BOX-M', 80, 'R-01-01', 'A-01-02'],
    [0, '09:15', 'adjust', 'NOTE-A5', -2, 'B-01-01', 'Count correction'],
];

// Name, email, phone, street, city, region, postal code, country.
$demoCustomers = [
    'outfitters' => ['Example Outfitters', 'orders@outfitters.example.com', '+1 555 0110',
        '1 Example Street', 'Springfield', 'Illinois', '62701', 'US'],
    'bakery' => ['Sample Bakery', 'hello@bakery.example.com', '+1 555 0111',
        '22 Placeholder Avenue', 'Sampleton', 'Oregon', '97000', 'US'],
    'studio' => ['Placeholder Studio', 'studio@example.com', '+1 555 0112',
        '3 Demo Lane', 'Testville', 'Vermont', '05000', 'US'],
    'garden' => ['Demo Garden Center', 'garden@example.com', '+1 555 0113',
        '400 Fixture Road', 'Mockford', 'Ohio', '43000', 'US'],
    'books' => ['Test Harbor Books', 'books@example.com', '+1 555 0114',
        '5 Specimen Quay', 'Port Example', 'Maine', '04000', 'US'],
    'alex' => ['Alex Sample', 'alex.sample@example.com', '',
        '6 Illustration Way', 'Springfield', 'Illinois', '62702', 'US'],
    'jordan' => ['Jordan Placeholder', 'jordan.placeholder@example.com', '',
        '7 Dummy Court', 'Sampleton', 'Oregon', '97001', 'US'],
    'robin' => ['Robin Example', 'robin.example@example.com', '',
        '8 Template Terrace', 'Testville', 'Vermont', '05001', 'US'],
];

$customerIds = [];
$clock->moveTo(20, '09:00');
foreach ($demoCustomers as $key => [$name, $email, $phone, $street, $city, $region, $postalCode, $country]) {
    $customerIds[$key] = $customers->create(
        new CustomerInput($name, $email, $phone, $street, '', $city, $region, $postalCode, $country),
    );
}

// Days ago, time, order key, customer, quantities by SKU. Picking and shipping name the key.
// Three orders ask for more than there is (BOX-L, LAMP-DESK, WRAP-500) and stay on hold.
$sales = [
    [10, '10:00', 'a', 'outfitters', ['BOTTLE-750' => 6, 'NOTE-A5' => 20]],
    [9, '11:00', 'b', 'bakery', ['MUG-WHT' => 4, 'TAPE-48' => 6]],
    [7, '14:00', 'c', 'studio', ['BOX-S' => 100, 'BOX-M' => 50]],
    [6, '12:00', 'd', 'garden', ['TOTE-NAT' => 5, 'PEN-BLK' => 30]],
    [5, '13:00', 'e', 'books', ['LABEL-4X6' => 4]],
    [4, '15:00', 'f', 'alex', ['BOX-L' => 80]],
    [3, '10:00', 'g', 'outfitters', ['NOTE-A5' => 10, 'PEN-BLK' => 20]],
    [3, '16:00', 'h', 'jordan', ['MUG-WHT' => 6]],
    [2, '09:00', 'i', 'bakery', ['LAMP-DESK' => 6]],
    [2, '16:00', 'j', 'robin', ['BOTTLE-750' => 8, 'TOTE-NAT' => 4]],
    [1, '11:00', 'k', 'studio', ['BOX-M' => 40, 'TAPE-48' => 10]],
    [1, '15:00', 'l', 'garden', ['WRAP-500' => 12]],
    [0, '08:30', 'm', 'books', ['MUG-WHT' => 12]],
];
$picks = [
    [10, '15:00', 'a'],
    [9, '14:00', 'b'],
    [6, '09:00', 'c'],
    [5, '10:00', 'd'],
    [4, '14:00', 'e'],
    [2, '11:00', 'g'],
    [2, '15:00', 'h'],
    [1, '08:30', 'j'],
    [1, '12:00', 'k'],
];
$shipments = [
    [9, '10:00', 'a'],
    [8, '16:00', 'b'],
    [6, '17:00', 'c'],
    [4, '09:00', 'd'],
    [3, '09:00', 'e'],
    [1, '10:00', 'h'],
    [1, '16:00', 'j'],
];

// Stock and sales are replayed as one timeline, so nothing is sold before it arrived.
/** @var list<array{int, string, Closure(): void}> $timeline */
$timeline = [];

foreach ($history as $entry) {
    [$daysAgo, $time, $operation, $sku, $quantity, $code] = $entry;
    // The destination of a transfer, or the reason of an adjustment.
    $detail = $entry[6] ?? '';
    $productId = $productIds[$sku] ?? throw new LogicException("Unknown demo SKU {$sku}.");

    $timeline[] = [$daysAgo, $time, static function () use (
        $stock,
        $locationIds,
        $userId,
        $operation,
        $productId,
        $quantity,
        $code,
        $detail,
    ): void {
        match ($operation) {
            'receive' => $stock->receive($productId, $locationIds[$code], $quantity, $userId),
            'transfer' => $stock->transfer(
                $productId,
                $locationIds[$code],
                $locationIds[$detail],
                $quantity,
                $userId,
            ),
            'adjust' => $stock->adjust($productId, $locationIds[$code], $quantity, $detail, $userId),
        };
    }];
}

$orderIds = [];
foreach ($sales as [$daysAgo, $time, $key, $customer, $quantities]) {
    $lines = [];
    foreach ($quantities as $sku => $quantity) {
        $lines[] = new OrderLineInput($sku, (string) $quantity);
    }
    $customerId = $customerIds[$customer] ?? throw new LogicException("Unknown demo customer {$customer}.");
    $input = new OrderInput((string) $customerId, $lines);

    $timeline[] = [$daysAgo, $time, static function () use (&$orderIds, $orders, $key, $input, $userId): void {
        $orderIds[$key] = $orders->create($input, $userId)->id;
    }];
}
foreach ($picks as [$daysAgo, $time, $key]) {
    $timeline[] = [$daysAgo, $time, static function () use (&$orderIds, $orders, $key, $userId): void {
        $orders->pick($orderIds[$key], $userId);
    }];
}
foreach ($shipments as [$daysAgo, $time, $key]) {
    $timeline[] = [$daysAgo, $time, static function () use (&$orderIds, $shipping, $key, $userId): void {
        $shipping->ship($orderIds[$key], $userId);
    }];
}

usort($timeline, static fn (array $a, array $b): int => [$b[0], $a[1]] <=> [$a[0], $b[1]]);
foreach ($timeline as [$daysAgo, $time, $action]) {
    $clock->moveTo($daysAgo, $time);
    $action();
}

printf("Created %d demo products in %d locations.\n", count($productIds), count($demoLocations));
printf("Created %d demo customers and %d manual orders.\n", count($customerIds), count($orderIds));

// Two deliveries signed like Shopify signs them: one is imported, one names a product that is unknown.
$deliveries = [
    ['09:20', 'demo-seed-1', 5001, [
        ['sku' => 'MUG-WHT', 'quantity' => 2, 'price' => '6.50'],
        ['sku' => 'NOTE-A5', 'quantity' => 3, 'price' => '3.25'],
    ]],
    ['09:35', 'demo-seed-2', 5002, [['sku' => 'MUG-RED', 'quantity' => 1, 'price' => '6.50']]],
];
if ($config->shopifyWebhookSecret === '') {
    echo "Skipped demo webhooks: SHOPIFY_WEBHOOK_SECRET is empty.\n";
    $deliveries = [];
}
foreach ($deliveries as [$time, $webhookId, $shopifyOrderId, $items]) {
    $clock->moveTo(0, $time);
    $body = json_encode([
        'id' => $shopifyOrderId,
        'customer' => ['id' => 9001, 'first_name' => 'Casey', 'last_name' => 'Sample'],
        'email' => 'casey.sample@example.com',
        'shipping_address' => [
            'name' => 'Casey Sample',
            'address1' => '9 Example Street',
            'city' => 'Springfield',
            'province' => 'Illinois',
            'zip' => '62703',
            'country_code' => 'US',
        ],
        'line_items' => $items,
    ], JSON_THROW_ON_ERROR);
    $signature = base64_encode(hash_hmac('sha256', $body, $config->shopifyWebhookSecret, true));
    $outcome = $webhooks->handle($body, $signature, $webhookId, 'orders/create', 'demo-shop.example');
    if ($outcome !== WebhookOutcome::Accepted) {
        throw new LogicException('A demo webhook was not accepted.');
    }
}

printf("Delivered %d demo webhooks.\n", count($deliveries));

// The tracking is read as of now: the older parcels have arrived, the recent ones are on their way.
$clock->moveTo(0, '23:59');
$report = $shipping->syncDue(100);
printf("Synced %d demo shipments, %d of them delivered.\n", $report->synced, $report->delivered);
