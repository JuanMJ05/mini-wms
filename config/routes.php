<?php

declare(strict_types=1);

use MiniWms\Controller\AuthController;
use MiniWms\Controller\DashboardController;
use MiniWms\Controller\InventoryController;
use MiniWms\Controller\LocationController;
use MiniWms\Controller\ProductController;
use MiniWms\Core\Router;
use MiniWms\Enum\Access;

return static function (Router $router): void {
    $router->get('/login', [AuthController::class, 'showLogin'], Access::Public);
    $router->post('/login', [AuthController::class, 'login'], Access::Public);
    $router->post('/logout', [AuthController::class, 'logout']);

    $router->get('/', [DashboardController::class, 'index']);

    $router->get('/products', [ProductController::class, 'index']);
    $router->get('/products/new', [ProductController::class, 'newForm'], Access::Admin);
    $router->post('/products', [ProductController::class, 'create'], Access::Admin);
    $router->get('/products/{id:int}', [ProductController::class, 'show']);
    $router->get('/products/{id:int}/edit', [ProductController::class, 'edit'], Access::Admin);
    $router->post('/products/{id:int}', [ProductController::class, 'update'], Access::Admin);
    $router->post('/products/{id:int}/archive', [ProductController::class, 'archive'], Access::Admin);
    $router->post('/products/{id:int}/restore', [ProductController::class, 'restore'], Access::Admin);
    $router->post('/products/{id:int}/delete', [ProductController::class, 'delete'], Access::Admin);

    $router->get('/locations', [LocationController::class, 'index']);
    $router->get('/locations/new', [LocationController::class, 'newForm'], Access::Admin);
    $router->post('/locations', [LocationController::class, 'create'], Access::Admin);
    $router->get('/locations/{id:int}', [LocationController::class, 'show']);
    $router->get('/locations/{id:int}/edit', [LocationController::class, 'edit'], Access::Admin);
    $router->post('/locations/{id:int}', [LocationController::class, 'update'], Access::Admin);
    $router->post('/locations/{id:int}/deactivate', [LocationController::class, 'deactivate'], Access::Admin);
    $router->post('/locations/{id:int}/activate', [LocationController::class, 'activate'], Access::Admin);

    $router->get('/inventory', [InventoryController::class, 'index']);
    $router->get('/inventory/movements', [InventoryController::class, 'movements']);
    $router->get('/inventory/receive', [InventoryController::class, 'receiveForm']);
    $router->post('/inventory/receive', [InventoryController::class, 'receive']);
    $router->get('/inventory/transfer', [InventoryController::class, 'transferForm']);
    $router->post('/inventory/transfer', [InventoryController::class, 'transfer']);
    $router->get('/inventory/adjust', [InventoryController::class, 'adjustForm'], Access::Admin);
    $router->post('/inventory/adjust', [InventoryController::class, 'adjust'], Access::Admin);
};
