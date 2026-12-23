<?php

declare(strict_types=1);

use MiniWms\Controller\AuthController;
use MiniWms\Controller\DashboardController;
use MiniWms\Controller\InventoryController;
use MiniWms\Controller\LocationController;
use MiniWms\Controller\ProductController;
use MiniWms\Core\Clock;
use MiniWms\Core\Config;
use MiniWms\Core\Container;
use MiniWms\Core\Csrf;
use MiniWms\Core\Database;
use MiniWms\Core\Logger;
use MiniWms\Core\Session;
use MiniWms\Core\SystemClock;
use MiniWms\Core\View;
use MiniWms\Repository\LocationRepository;
use MiniWms\Repository\LoginAttemptRepository;
use MiniWms\Repository\ProductRepository;
use MiniWms\Repository\StockRepository;
use MiniWms\Repository\UserRepository;
use MiniWms\Service\AuthService;
use MiniWms\Service\LocationService;
use MiniWms\Service\LoginThrottle;
use MiniWms\Service\ProductService;
use MiniWms\Service\StockService;

return static function (Config $config): Container {
    $container = new Container();

    // Core
    $container->set(Config::class, static fn (): Config => $config);
    $container->set(Clock::class, static fn (): Clock => new SystemClock());
    $container->set(Database::class, static fn (): Database => Database::fromConfig($config));
    $container->set(Logger::class, static fn (Container $c): Logger => new Logger(
        $config->storagePath() . '/logs/app.log',
        $c->get(Clock::class),
    ));
    $container->set(Session::class, static fn (Container $c): Session => new Session(
        $c->get(Clock::class),
        $config->sessionSecureCookie,
    ));
    $container->set(Csrf::class, static fn (Container $c): Csrf => new Csrf($c->get(Session::class)));
    $container->set(View::class, static fn (): View => new View($config->templatesPath()));

    // Repositories
    $container->set(UserRepository::class, static fn (Container $c): UserRepository => new UserRepository(
        $c->get(Database::class),
    ));
    $container->set(
        LoginAttemptRepository::class,
        static fn (Container $c): LoginAttemptRepository => new LoginAttemptRepository($c->get(Database::class)),
    );
    $container->set(ProductRepository::class, static fn (Container $c): ProductRepository => new ProductRepository(
        $c->get(Database::class),
    ));
    $container->set(LocationRepository::class, static fn (Container $c): LocationRepository => new LocationRepository(
        $c->get(Database::class),
    ));
    $container->set(StockRepository::class, static fn (Container $c): StockRepository => new StockRepository(
        $c->get(Database::class),
    ));

    // Services
    $container->set(LoginThrottle::class, static fn (Container $c): LoginThrottle => new LoginThrottle(
        $c->get(LoginAttemptRepository::class),
        $c->get(Clock::class),
        $config->appKey,
    ));
    $container->set(AuthService::class, static fn (Container $c): AuthService => new AuthService(
        $c->get(UserRepository::class),
        $c->get(LoginThrottle::class),
        $c->get(Session::class),
    ));
    $container->set(ProductService::class, static fn (Container $c): ProductService => new ProductService(
        $c->get(ProductRepository::class),
        $c->get(StockRepository::class),
    ));
    $container->set(LocationService::class, static fn (Container $c): LocationService => new LocationService(
        $c->get(LocationRepository::class),
        $c->get(StockRepository::class),
    ));
    $container->set(StockService::class, static fn (Container $c): StockService => new StockService(
        $c->get(Database::class),
        $c->get(StockRepository::class),
        $c->get(ProductRepository::class),
        $c->get(LocationRepository::class),
        $c->get(Clock::class),
    ));

    // Controllers
    $container->set(AuthController::class, static fn (Container $c): AuthController => new AuthController(
        $c->get(AuthService::class),
        $c->get(View::class),
    ));
    $container->set(
        DashboardController::class,
        static fn (Container $c): DashboardController => new DashboardController(
            $c->get(View::class),
            $c->get(ProductService::class),
            $c->get(LocationService::class),
            $c->get(StockService::class),
        ),
    );
    $container->set(ProductController::class, static fn (Container $c): ProductController => new ProductController(
        $c->get(ProductService::class),
        $c->get(StockService::class),
        $c->get(View::class),
        $c->get(Session::class),
    ));
    $container->set(LocationController::class, static fn (Container $c): LocationController => new LocationController(
        $c->get(LocationService::class),
        $c->get(StockService::class),
        $c->get(View::class),
        $c->get(Session::class),
    ));
    $container->set(
        InventoryController::class,
        static fn (Container $c): InventoryController => new InventoryController(
            $c->get(StockService::class),
            $c->get(ProductService::class),
            $c->get(LocationService::class),
            $c->get(AuthService::class),
            $c->get(View::class),
            $c->get(Session::class),
        ),
    );

    return $container;
};
