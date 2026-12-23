<?php

declare(strict_types=1);

use MiniWms\Carrier\CarrierInterface;
use MiniWms\Carrier\FakeCarrier;
use MiniWms\Controller\AuthController;
use MiniWms\Controller\CustomerController;
use MiniWms\Controller\DashboardController;
use MiniWms\Controller\InventoryController;
use MiniWms\Controller\LocationController;
use MiniWms\Controller\OrderController;
use MiniWms\Controller\ProductController;
use MiniWms\Controller\ShipmentController;
use MiniWms\Controller\WebhookController;
use MiniWms\Controller\WebhookEventController;
use MiniWms\Core\Clock;
use MiniWms\Core\Config;
use MiniWms\Core\Container;
use MiniWms\Core\Csrf;
use MiniWms\Core\Database;
use MiniWms\Core\Logger;
use MiniWms\Core\Session;
use MiniWms\Core\SystemClock;
use MiniWms\Core\View;
use MiniWms\Repository\CarrierParcelRepository;
use MiniWms\Repository\CustomerRepository;
use MiniWms\Repository\LocationRepository;
use MiniWms\Repository\LoginAttemptRepository;
use MiniWms\Repository\OrderRepository;
use MiniWms\Repository\ProductRepository;
use MiniWms\Repository\ShipmentRepository;
use MiniWms\Repository\StockRepository;
use MiniWms\Repository\UserRepository;
use MiniWms\Repository\WebhookEventRepository;
use MiniWms\Service\AuthService;
use MiniWms\Service\CustomerService;
use MiniWms\Service\LocationService;
use MiniWms\Service\LoginThrottle;
use MiniWms\Service\OrderService;
use MiniWms\Service\ProductService;
use MiniWms\Service\ShipmentService;
use MiniWms\Service\ShopifyHmacVerifier;
use MiniWms\Service\ShopifyOrderMapper;
use MiniWms\Service\StockService;
use MiniWms\Service\WebhookService;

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
    $container->set(CustomerRepository::class, static fn (Container $c): CustomerRepository => new CustomerRepository(
        $c->get(Database::class),
    ));
    $container->set(OrderRepository::class, static fn (Container $c): OrderRepository => new OrderRepository(
        $c->get(Database::class),
    ));
    $container->set(
        WebhookEventRepository::class,
        static fn (Container $c): WebhookEventRepository => new WebhookEventRepository($c->get(Database::class)),
    );
    $container->set(ShipmentRepository::class, static fn (Container $c): ShipmentRepository => new ShipmentRepository(
        $c->get(Database::class),
    ));

    // Carrier. The only implementation is a simulation.
    $container->set(CarrierInterface::class, static fn (Container $c): CarrierInterface => new FakeCarrier(
        new CarrierParcelRepository($c->get(Database::class)),
        $c->get(Clock::class),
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
    $container->set(CustomerService::class, static fn (Container $c): CustomerService => new CustomerService(
        $c->get(CustomerRepository::class),
        $c->get(OrderRepository::class),
        $c->get(Clock::class),
    ));
    $container->set(OrderService::class, static fn (Container $c): OrderService => new OrderService(
        $c->get(Database::class),
        $c->get(OrderRepository::class),
        $c->get(CustomerRepository::class),
        $c->get(ProductRepository::class),
        $c->get(StockService::class),
        $c->get(Clock::class),
        $c->get(Logger::class),
    ));
    $container->set(ShipmentService::class, static fn (Container $c): ShipmentService => new ShipmentService(
        $c->get(Database::class),
        $c->get(ShipmentRepository::class),
        $c->get(OrderRepository::class),
        $c->get(OrderService::class),
        $c->get(CarrierInterface::class),
        $c->get(Clock::class),
        $c->get(Logger::class),
    ));
    $container->set(
        ShopifyHmacVerifier::class,
        static fn (): ShopifyHmacVerifier => new ShopifyHmacVerifier($config->shopifyWebhookSecret),
    );
    $container->set(ShopifyOrderMapper::class, static fn (): ShopifyOrderMapper => new ShopifyOrderMapper());
    $container->set(WebhookService::class, static fn (Container $c): WebhookService => new WebhookService(
        $c->get(Database::class),
        $c->get(WebhookEventRepository::class),
        $c->get(CustomerRepository::class),
        $c->get(OrderRepository::class),
        $c->get(OrderService::class),
        $c->get(ShopifyHmacVerifier::class),
        $c->get(ShopifyOrderMapper::class),
        $c->get(Clock::class),
        $c->get(Logger::class),
    ));

    // Controllers
    $container->set(WebhookController::class, static fn (Container $c): WebhookController => new WebhookController(
        $c->get(WebhookService::class),
    ));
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
            $c->get(OrderService::class),
            $c->get(ShipmentService::class),
        ),
    );
    $container->set(CustomerController::class, static fn (Container $c): CustomerController => new CustomerController(
        $c->get(CustomerService::class),
        $c->get(View::class),
        $c->get(Session::class),
    ));
    $container->set(OrderController::class, static fn (Container $c): OrderController => new OrderController(
        $c->get(OrderService::class),
        $c->get(CustomerService::class),
        $c->get(AuthService::class),
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(ShipmentService::class),
        $c->get(Logger::class),
    ));
    $container->set(ShipmentController::class, static fn (Container $c): ShipmentController => new ShipmentController(
        $c->get(ShipmentService::class),
        $c->get(AuthService::class),
        $c->get(View::class),
        $c->get(Session::class),
        $c->get(Logger::class),
    ));
    $container->set(
        WebhookEventController::class,
        static fn (Container $c): WebhookEventController => new WebhookEventController(
            $c->get(WebhookService::class),
            $c->get(View::class),
            $c->get(Session::class),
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
            $c->get(OrderService::class),
            $c->get(Logger::class),
        ),
    );

    return $container;
};
