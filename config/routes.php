<?php

declare(strict_types=1);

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
use MiniWms\Core\Router;
use MiniWms\Enum\Access;

return static function (Router $router): void {
    $router->get('/login', [AuthController::class, 'showLogin'], Access::Public);
    $router->post('/login', [AuthController::class, 'login'], Access::Public);
    $router->post('/logout', [AuthController::class, 'logout']);

    $router->post('/webhooks/shopify/orders-create', [WebhookController::class, 'ordersCreate'], Access::Webhook);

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

    $router->get('/customers', [CustomerController::class, 'index']);
    $router->get('/customers/new', [CustomerController::class, 'newForm']);
    $router->post('/customers', [CustomerController::class, 'create']);
    $router->get('/customers/{id:int}', [CustomerController::class, 'show']);
    $router->get('/customers/{id:int}/edit', [CustomerController::class, 'edit']);
    $router->post('/customers/{id:int}', [CustomerController::class, 'update']);
    $router->post('/customers/{id:int}/delete', [CustomerController::class, 'delete'], Access::Admin);

    $router->get('/orders', [OrderController::class, 'index']);
    $router->get('/orders/new', [OrderController::class, 'newForm']);
    $router->post('/orders', [OrderController::class, 'create']);
    $router->post('/orders/retry-on-hold', [OrderController::class, 'retryOnHold']);
    $router->get('/orders/{id:int}', [OrderController::class, 'show']);
    $router->post('/orders/{id:int}/reserve', [OrderController::class, 'reserve']);
    $router->post('/orders/{id:int}/pick', [OrderController::class, 'pick']);
    $router->post('/orders/{id:int}/ship', [ShipmentController::class, 'ship']);

    $router->get('/shipments', [ShipmentController::class, 'index']);
    $router->post('/shipments/{id:int}/sync', [ShipmentController::class, 'sync'], Access::Admin);

    $router->get('/webhooks', [WebhookEventController::class, 'index'], Access::Admin);
    $router->post('/webhooks/{id:int}/retry', [WebhookEventController::class, 'retry'], Access::Admin);
};
