<?php

declare(strict_types=1);

namespace MiniWms\Controller;

use MiniWms\Core\Response;
use MiniWms\Core\View;
use MiniWms\Service\LocationService;
use MiniWms\Service\ProductService;
use MiniWms\Service\StockService;

final class DashboardController
{
    private const LOW_STOCK_ROWS = 10;

    public function __construct(
        private readonly View $view,
        private readonly ProductService $products,
        private readonly LocationService $locations,
        private readonly StockService $stock,
    ) {
    }

    public function index(): Response
    {
        return Response::html($this->view->render('dashboard/index', [
            'title' => 'Dashboard',
            'activeProducts' => $this->products->countActive(),
            'activeLocations' => $this->locations->countActive(),
            'lowStockCount' => $this->stock->countLowStock(),
            'lowStock' => $this->stock->lowStock(self::LOW_STOCK_ROWS),
        ]));
    }
}
