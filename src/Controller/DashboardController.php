<?php

declare(strict_types=1);

namespace MiniWms\Controller;

use MiniWms\Core\Response;
use MiniWms\Core\View;
use MiniWms\Dto\LocationTotals;
use MiniWms\Service\LocationService;
use MiniWms\Service\OrderService;
use MiniWms\Service\ProductService;
use MiniWms\Service\ShipmentService;
use MiniWms\Service\StockService;
use MiniWms\Support\Chart\ActivityChart;
use MiniWms\Support\Chart\MeterChart;

final class DashboardController
{
    private const LOW_STOCK_ROWS = 6;
    private const RECENT_ROWS = 8;
    private const PENDING_SHIPMENTS = 4;

    public function __construct(
        private readonly View $view,
        private readonly ProductService $products,
        private readonly LocationService $locations,
        private readonly StockService $stock,
        private readonly OrderService $orders,
        private readonly ShipmentService $shipments,
    ) {
    }

    public function index(): Response
    {
        $totals = $this->locations->totals();
        $stocked = $this->locations->largestFirst($totals);
        $lowStock = $this->stock->lowStock(self::LOW_STOCK_ROWS);

        return Response::html($this->view->render('dashboard/index', [
            'title' => 'Dashboard',
            'orderCounts' => $this->orders->countByStatus(),
            'pendingCount' => $this->shipments->countPending(),
            'pendingShipments' => $this->shipments->pending(self::PENDING_SHIPMENTS),
            'attentionCount' => $this->shipments->countNeedingAttention(),
            'activeProducts' => $this->products->countActive(),
            'activeLocations' => $this->locations->countActive(),
            'unitsOnHand' => array_sum(array_map(static fn (LocationTotals $row): int => $row->units, $totals)),
            'activity' => ActivityChart::from($this->stock->dailyActivity()),
            'stocked' => $stocked,
            'stockedWidths' => MeterChart::locations($stocked),
            'lowStockCount' => $this->stock->countLowStock(),
            'lowStock' => $lowStock,
            'lowStockWidths' => MeterChart::lowStock($lowStock),
            'recent' => $this->stock->recentMovements(self::RECENT_ROWS),
        ]));
    }
}
