<?php

declare(strict_types=1);

namespace MiniWms\Controller;

use MiniWms\Core\Database;
use MiniWms\Core\Logger;
use MiniWms\Core\Request;
use MiniWms\Core\Response;
use MiniWms\Core\Session;
use MiniWms\Core\View;
use MiniWms\Dto\Customer;
use MiniWms\Dto\OrderInput;
use MiniWms\Dto\OrderLineInput;
use MiniWms\Dto\ReservationResult;
use MiniWms\Dto\Shortage;
use MiniWms\Enum\OrderStatus;
use MiniWms\Exception\NotFoundException;
use MiniWms\Exception\ValidationException;
use MiniWms\Service\AuthService;
use MiniWms\Service\CustomerService;
use MiniWms\Service\OrderService;
use MiniWms\Service\ShipmentService;
use mysqli_sql_exception;

final class OrderController
{
    /** Line rows offered before "Add line" is used, so the form also works without scripts. */
    private const EMPTY_ROWS = 4;

    public function __construct(
        private readonly OrderService $orders,
        private readonly CustomerService $customers,
        private readonly AuthService $auth,
        private readonly View $view,
        private readonly Session $session,
        private readonly ShipmentService $shipments,
        private readonly Logger $logger,
    ) {
    }

    public function index(Request $request): Response
    {
        $status = OrderStatus::tryFrom($request->query('status'));
        $search = $request->query('q');
        $page = $this->orders->list($status, $search, $request->query('after'), $request->query('before'));
        $filters = ['status' => $status === null ? '' : $status->value, 'q' => $search];

        return $this->page('orders/index', [
            'title' => 'Orders',
            'status' => $status,
            'search' => $search,
            'counts' => $this->orders->countByStatus(),
            'orders' => $page->items,
            'pageLinks' => PageLinks::for($page, '/orders', $filters),
        ]);
    }

    public function show(Request $request, int $id): Response
    {
        $details = $this->orders->get($id);

        return $this->page('orders/show', [
            'title' => 'Order ' . $details->order->number,
            'order' => $details->order,
            'customer' => $details->customer,
            'lines' => $details->lines,
            'tracking' => $this->shipments->forOrder($id),
        ]);
    }

    /** Without a customer the first step is shown: search, then choose one. */
    public function newForm(Request $request): Response
    {
        $customerId = $request->query('customer_id');
        if (preg_match('/^\d{1,18}$/D', $customerId) === 1) {
            return $this->form($this->customers->get((int) $customerId), new OrderInput($customerId, []));
        }

        $search = $request->query('customer');
        $page = $this->customers->list($search, null, null);

        return $this->page('orders/customer', [
            'title' => 'New order',
            'search' => $search,
            'customers' => $page->items,
            'hasMore' => $page->nextCursor !== null,
        ]);
    }

    public function create(Request $request): Response
    {
        $input = new OrderInput($request->input('customer_id'), $this->lines($request), $request->input('note'));

        // The last field of the form. PHP drops the fields past max_input_vars without an error.
        if ($request->input('form_end') !== '1') {
            $errors = ['lines' => 'The form was cut short, the order has too many lines.'];

            return $this->form($this->findCustomer($input->customerId), $input, $errors, 422);
        }

        try {
            $created = $this->orders->create($input, $this->userId());
        } catch (ValidationException $exception) {
            return $this->form($this->findCustomer($input->customerId), $input, $exception->errors(), 422);
        }

        $number = $this->orders->get($created->id)->order->number;
        if ($created->reservation === null) {
            $this->session->flash('info', sprintf(
                'Order %s was saved, but its stock is not reserved yet. Press "Reserve stock" to try again.',
                $number,
            ));
        } elseif ($created->reservation->reserved) {
            $this->session->flash('success', sprintf('Order %s was created and its stock is reserved.', $number));
        } else {
            $this->session->flash('info', sprintf(
                'Order %s was created and put on hold. %s',
                $number,
                $this->shortageText($created->reservation),
            ));
        }

        return Response::redirect('/orders/' . $created->id);
    }

    public function reserve(Request $request, int $id): Response
    {
        try {
            $result = $this->orders->reserve($id, $this->userId());
            if ($result->reserved) {
                $this->session->flash('success', 'The stock is reserved.');
            } else {
                $this->session->flash('info', 'The order is on hold. ' . $this->shortageText($result));
            }
        } catch (ValidationException $exception) {
            $this->session->flash('error', implode(' ', $exception->errors()));
        } catch (mysqli_sql_exception $e) {
            $this->tryAgain($e, $id);
        }

        return Response::redirect('/orders/' . $id);
    }

    public function pick(Request $request, int $id): Response
    {
        try {
            $this->orders->pick($id, $this->userId());
            $this->session->flash('success', 'The order is picked.');
        } catch (ValidationException $exception) {
            $this->session->flash('error', implode(' ', $exception->errors()));
        } catch (mysqli_sql_exception $e) {
            $this->tryAgain($e, $id);
        }

        return Response::redirect('/orders/' . $id);
    }

    public function retryOnHold(Request $request): Response
    {
        $reserved = $this->orders->retryOnHold();
        $this->session->flash(
            $reserved === 0 ? 'info' : 'success',
            match ($reserved) {
                0 => 'No order on hold could be reserved.',
                1 => '1 order on hold was reserved.',
                default => sprintf('%d orders on hold were reserved.', $reserved),
            },
        );

        return Response::redirect('/orders');
    }

    /** For a lock the database gave up on. Any other database error stays an error. */
    private function tryAgain(mysqli_sql_exception $e, int $id): void
    {
        if (!Database::isLockFailure($e)) {
            throw $e;
        }
        $this->logger->error('Order action gave up on a lock', ['order' => $id, 'code' => $e->getCode()]);
        $this->session->flash('error', 'Someone else is working on this order. Please try again.');
    }

    /** @return list<OrderLineInput> in the order of the rows on the form */
    private function lines(Request $request): array
    {
        $rows = $request->post['lines'] ?? null;
        $lines = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $row = is_array($row) ? $row : [];
            $text = static fn (string $key): string => is_string($row[$key] ?? null) ? trim($row[$key]) : '';
            $lines[] = new OrderLineInput($text('product_code'), $text('quantity'), $text('unit_price'));
        }

        return $lines;
    }

    private function findCustomer(string $id): ?Customer
    {
        if (preg_match('/^\d{1,18}$/D', $id) !== 1) {
            return null;
        }

        try {
            return $this->customers->get((int) $id);
        } catch (NotFoundException) {
            return null;
        }
    }

    private function shortageText(ReservationResult $result): string
    {
        return 'Not enough stock: ' . implode(', ', array_map(
            static fn (Shortage $shortage): string => sprintf('%s short by %d', $shortage->sku, $shortage->missing),
            $result->shortages,
        )) . '.';
    }

    private function userId(): ?int
    {
        return $this->auth->currentUser()?->id;
    }

    /** @param array<string, string> $errors */
    private function form(?Customer $customer, OrderInput $input, array $errors = [], int $status = 200): Response
    {
        $rows = $input->lines;
        while (count($rows) < self::EMPTY_ROWS) {
            $rows[] = new OrderLineInput('', '');
        }

        return $this->page('orders/form', [
            'title' => 'New order',
            'customer' => $customer,
            'input' => $input,
            'rows' => $rows,
            'errors' => $errors,
            'maxLines' => OrderService::MAX_LINES,
        ], $status);
    }

    /** @param array<string, mixed> $data */
    private function page(string $template, array $data, int $status = 200): Response
    {
        return Response::html($this->view->render($template, $data), $status);
    }
}
