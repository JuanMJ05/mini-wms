<?php

declare(strict_types=1);

namespace MiniWms\Controller;

use MiniWms\Core\Response;
use MiniWms\Core\View;

final class DashboardController
{
    public function __construct(private readonly View $view)
    {
    }

    public function index(): Response
    {
        return Response::html($this->view->render('dashboard/index', ['title' => 'Dashboard']));
    }
}
