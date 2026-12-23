<?php

declare(strict_types=1);

use MiniWms\Controller\AuthController;
use MiniWms\Controller\DashboardController;
use MiniWms\Core\Router;
use MiniWms\Enum\Access;

return static function (Router $router): void {
    $router->get('/login', [AuthController::class, 'showLogin'], Access::Public);
    $router->post('/login', [AuthController::class, 'login'], Access::Public);
    $router->post('/logout', [AuthController::class, 'logout']);

    $router->get('/', [DashboardController::class, 'index']);
};
