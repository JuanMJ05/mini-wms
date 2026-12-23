<?php

declare(strict_types=1);

use MiniWms\Controller\AuthController;
use MiniWms\Controller\DashboardController;
use MiniWms\Core\Clock;
use MiniWms\Core\Config;
use MiniWms\Core\Container;
use MiniWms\Core\Csrf;
use MiniWms\Core\Database;
use MiniWms\Core\Logger;
use MiniWms\Core\Session;
use MiniWms\Core\SystemClock;
use MiniWms\Core\View;
use MiniWms\Repository\LoginAttemptRepository;
use MiniWms\Repository\UserRepository;
use MiniWms\Service\AuthService;
use MiniWms\Service\LoginThrottle;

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

    // Controllers
    $container->set(AuthController::class, static fn (Container $c): AuthController => new AuthController(
        $c->get(AuthService::class),
        $c->get(View::class),
    ));
    $container->set(
        DashboardController::class,
        static fn (Container $c): DashboardController => new DashboardController($c->get(View::class)),
    );

    return $container;
};
