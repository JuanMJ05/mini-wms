<?php

declare(strict_types=1);

use MiniWms\Core\Config;
use MiniWms\Core\Container;
use MiniWms\Core\Env;
use MiniWms\Dto\LocationInput;
use MiniWms\Dto\ProductInput;
use MiniWms\Enum\Role;
use MiniWms\Repository\UserRepository;
use MiniWms\Service\AuthService;
use MiniWms\Service\LocationService;
use MiniWms\Service\ProductService;
use MiniWms\Service\StockService;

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
    'A-02-01' => 'Aisle A, rack 2, level 1',
    'A-02-02' => 'Aisle A, rack 2, level 2',
    'B-01-01' => 'Aisle B, rack 1, level 1',
    'B-01-02' => 'Aisle B, rack 1, level 2',
    'B-02-01' => 'Aisle B, rack 2, level 1',
    'R-01-01' => 'Receiving area',
];

foreach ($demoLocations as $code => $description) {
    $locationIds[$code] ??= $locations->create(new LocationInput($code, $description));
}

// SKU, barcode, name, unit price, low stock threshold, location, opening quantity.
$demoProducts = [
    ['BOX-S', '2000000000015', 'Shipping box, small', '0.45', '100', 'A-01-01', 480],
    ['BOX-M', '2000000000022', 'Shipping box, medium', '0.70', '100', 'A-01-02', 320],
    ['BOX-L', '2000000000039', 'Shipping box, large', '1.10', '60', 'A-02-01', 45],
    ['TAPE-48', '2000000000046', 'Packing tape 48 mm', '1.95', '30', 'A-02-02', 144],
    ['LABEL-4X6', '2000000000053', 'Thermal labels 4 x 6 in, roll', '8.90', '12', 'B-01-01', 40],
    ['WRAP-500', '2000000000060', 'Stretch wrap 500 mm', '11.50', '10', 'B-01-02', 8],
    ['MUG-WHT', '2000000000077', 'Ceramic mug, white', '6.50', '24', 'B-02-01', 96],
    ['BOTTLE-750', '2000000000084', 'Steel bottle 750 ml', '12.50', '20', 'R-01-01', 72],
    ['NOTE-A5', '2000000000091', 'Notebook A5, ruled', '3.25', '50', 'R-01-01', 200],
    ['PEN-BLK', '', 'Ballpoint pen, black', '0.60', '100', 'A-01-01', 90],
    ['TOTE-NAT', '', 'Cotton tote bag, natural', '4.80', '25', 'B-02-01', 60],
    ['LAMP-DESK', '', 'Desk lamp, adjustable', '27.90', '5', 'A-02-01', 14],
];

$productIds = [];
foreach ($demoProducts as [$sku, $barcode, $name, $price, $threshold, $code, $quantity]) {
    $productIds[$sku] = $products->create(new ProductInput($sku, $barcode, $name, $price, $threshold));
    $stock->receive($productIds[$sku], $locationIds[$code], $quantity, $userId, 'Opening stock');
}

$productId = static fn (string $sku): int => $productIds[$sku] ?? throw new LogicException("Unknown demo SKU {$sku}.");

$stock->transfer($productId('BOTTLE-750'), $locationIds['R-01-01'], $locationIds['B-02-01'], 48, $userId);
$stock->transfer($productId('NOTE-A5'), $locationIds['R-01-01'], $locationIds['B-01-01'], 120, $userId);
$stock->adjust($productId('MUG-WHT'), $locationIds['B-02-01'], -3, 'Damaged during counting', $userId);

printf("Created %d demo products in %d locations.\n", count($productIds), count($demoLocations));
