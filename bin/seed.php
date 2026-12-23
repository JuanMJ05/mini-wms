<?php

declare(strict_types=1);

use MiniWms\Core\Config;
use MiniWms\Core\Database;
use MiniWms\Core\Env;
use MiniWms\Enum\Role;
use MiniWms\Repository\UserRepository;
use MiniWms\Service\AuthService;

require dirname(__DIR__) . '/vendor/autoload.php';

if (PHP_SAPI !== 'cli') {
    exit(1);
}

$config = Config::fromEnv(dirname(__DIR__));

if ($config->isProduction()) {
    fwrite(STDERR, "Refusing to seed demo users in production.\n");
    exit(1);
}

$users = new UserRepository(Database::fromConfig($config));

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
