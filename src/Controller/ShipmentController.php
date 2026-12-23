<?php

declare(strict_types=1);

namespace MiniWms\Controller;

use MiniWms\Core\Logger;
use MiniWms\Core\Request;
use MiniWms\Core\Response;
use MiniWms\Core\Session;
use MiniWms\Core\View;
use MiniWms\Enum\ShipmentStatus;
use MiniWms\Exception\CarrierRejectedException;
use MiniWms\Exception\CarrierUnavailableException;
use MiniWms\Exception\ValidationException;
use MiniWms\Service\AuthService;
use MiniWms\Service\ShipmentService;
use mysqli_sql_exception;

final class ShipmentController
{
    public function __construct(
        private readonly ShipmentService $shipments,
        private readonly AuthService $auth,
        private readonly View $view,
        private readonly Session $session,
        private readonly Logger $logger,
    ) {
    }

    public function index(Request $request): Response
    {
        $status = ShipmentStatus::tryFrom($request->query('status'));
        $attention = $request->query('attention') === '1';
        $page = $this->shipments->list($status, $request->query('after'), $request->query('before'), $attention);
        $filters = ['status' => $status === null ? '' : $status->value, 'attention' => $attention ? '1' : ''];

        return Response::html($this->view->render('shipments/index', [
            'title' => 'Shipments',
            'status' => $status,
            'attention' => $attention,
            'shipments' => $page->items,
            'pageLinks' => PageLinks::for($page, '/shipments', $filters),
        ]));
    }

    public function ship(Request $request, int $orderId): Response
    {
        try {
            $shipment = $this->shipments->ship($orderId, $this->auth->currentUser()?->id);
            $this->session->flash('success', sprintf(
                'The order is shipped with tracking number %s.',
                $shipment->trackingNumber,
            ));
        } catch (ValidationException $exception) {
            $this->session->flash('error', implode(' ', $exception->errors()));
        } catch (CarrierUnavailableException) {
            $this->session->flash('error', 'The carrier is unavailable. The order is still picked, try again later.');
        } catch (CarrierRejectedException $exception) {
            $this->session->flash('error', sprintf(
                'The carrier rejected the shipment. %s The order is still picked.',
                $exception->getMessage(),
            ));
        } catch (mysqli_sql_exception $e) {
            $this->tryAgain($e, $orderId);
        }

        return Response::redirect('/orders/' . $orderId);
    }

    public function sync(Request $request, int $id): Response
    {
        try {
            $shipment = $this->shipments->sync($id);
        } catch (mysqli_sql_exception $e) {
            $this->tryAgain($e, null);

            return Response::redirect('/shipments');
        }

        if ($shipment->lastError === null) {
            $this->session->flash('success', 'The tracking is up to date.');
        } else {
            $this->session->flash('error', $shipment->lastError . ' Try again later.');
        }

        return Response::redirect('/orders/' . $shipment->orderId);
    }

    private function tryAgain(mysqli_sql_exception $e, ?int $orderId): void
    {
        LockFailure::log($e, $this->logger, 'Shipping action gave up on a lock', ['order' => $orderId]);
        $this->session->flash('error', 'Someone else is working on this record. Please try again.');
    }
}
