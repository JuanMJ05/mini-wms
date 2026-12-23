<?php

declare(strict_types=1);

namespace MiniWms\Controller;

use MiniWms\Core\Logger;
use MiniWms\Core\Request;
use MiniWms\Core\Response;
use MiniWms\Core\Session;
use MiniWms\Core\View;
use MiniWms\Dto\Product;
use MiniWms\Enum\MovementType;
use MiniWms\Exception\InsufficientStockException;
use MiniWms\Exception\ValidationException;
use MiniWms\Service\AuthService;
use MiniWms\Service\LocationService;
use MiniWms\Service\OrderService;
use MiniWms\Service\ProductService;
use MiniWms\Service\StockService;
use mysqli_sql_exception;

final class InventoryController
{
    private const TOO_LARGE = 'That number is too large.';

    /** Service error keys and the form fields they belong to. */
    private const FIELDS = [
        'product' => 'product_code',
        'location' => 'location_id',
        'from_location' => 'from_location_id',
        'to_location' => 'to_location_id',
        'quantity' => 'quantity',
        'delta' => 'delta',
        'reason' => 'reason',
    ];

    public function __construct(
        private readonly StockService $stock,
        private readonly ProductService $products,
        private readonly LocationService $locations,
        private readonly AuthService $auth,
        private readonly View $view,
        private readonly Session $session,
        private readonly OrderService $orders,
        private readonly Logger $logger,
    ) {
    }

    public function index(Request $request): Response
    {
        $search = $request->query('q');
        $lowOnly = $request->query('low') === '1';
        $page = $this->stock->overview(
            $search,
            $lowOnly,
            $request->query('after'),
            $request->query('before'),
        );

        return $this->page('inventory/index', [
            'title' => 'Inventory',
            'search' => $search,
            'lowOnly' => $lowOnly,
            'rows' => $page->items,
            'pageLinks' => PageLinks::for($page, '/inventory', ['q' => $search, 'low' => $lowOnly ? '1' : '']),
        ]);
    }

    public function movements(Request $request): Response
    {
        $code = $request->query('product');
        $locationId = $this->wholeNumber($request->query('location'));
        $type = MovementType::tryFrom($request->query('type'));
        $product = $code === '' ? null : $this->products->findByCode($code);

        // An unknown code must not fall back to showing every product.
        $unknownProduct = $code !== '' && $product === null;
        $page = $unknownProduct ? null : $this->stock->movements(
            $product?->id,
            $locationId,
            $type,
            $request->query('after'),
            $request->query('before'),
        );
        $filters = [
            'product' => $code,
            'location' => $locationId === null ? '' : (string) $locationId,
            'type' => $type === null ? '' : $type->value,
        ];

        return $this->page('inventory/movements', [
            'title' => 'Movements',
            'filters' => $filters,
            'isFiltered' => implode('', $filters) !== '',
            'errors' => $unknownProduct ? ['product' => 'No product matches this SKU or barcode.'] : [],
            'locations' => $this->locations->all(),
            'types' => MovementType::cases(),
            'movements' => $page === null ? [] : $page->items,
            'pageLinks' => $page === null
                ? ['previous' => null, 'next' => null]
                : PageLinks::for($page, '/inventory/movements', $filters),
        ]);
    }

    public function receiveForm(Request $request): Response
    {
        return $this->form('receive', ['product_code' => $request->query('sku')]);
    }

    public function transferForm(Request $request): Response
    {
        return $this->form('transfer', ['product_code' => $request->query('sku')]);
    }

    public function adjustForm(Request $request): Response
    {
        return $this->form('adjust', ['product_code' => $request->query('sku')]);
    }

    public function receive(Request $request): Response
    {
        $values = $this->values($request, ['product_code', 'location_id', 'quantity', 'reason']);
        $errors = [];
        $product = $this->resolveProduct($values['product_code'], $errors);
        $locationId = $this->locationId($values['location_id'], 'location_id', $errors);
        $quantity = $this->quantity($values['quantity'], $errors);

        if ($product === null || $locationId === null || $quantity === null) {
            return $this->form('receive', $values, $errors, null, 422);
        }

        return $this->apply('receive', $values, $product, function () use (
            $product,
            $locationId,
            $quantity,
            $values,
        ): string {
            $this->stock->receive(
                $product->id,
                $locationId,
                $quantity,
                $this->userId(),
                $values['reason'] === '' ? null : $values['reason'],
            );

            return sprintf(
                'Received %d of %s into %s.',
                $quantity,
                $product->sku,
                $this->locations->get($locationId)->code,
            ) . $this->reserveWaitingOrders();
        });
    }

    public function transfer(Request $request): Response
    {
        $values = $this->values($request, ['product_code', 'from_location_id', 'to_location_id', 'quantity']);
        $errors = [];
        $product = $this->resolveProduct($values['product_code'], $errors);
        $fromId = $this->locationId($values['from_location_id'], 'from_location_id', $errors);
        $toId = $this->locationId($values['to_location_id'], 'to_location_id', $errors);
        $quantity = $this->quantity($values['quantity'], $errors);

        if ($product === null || $fromId === null || $toId === null || $quantity === null) {
            return $this->form('transfer', $values, $errors, null, 422);
        }

        return $this->apply('transfer', $values, $product, function () use (
            $product,
            $fromId,
            $toId,
            $quantity,
        ): string {
            $this->stock->transfer($product->id, $fromId, $toId, $quantity, $this->userId());

            return sprintf(
                'Moved %d of %s from %s to %s.',
                $quantity,
                $product->sku,
                $this->locations->get($fromId)->code,
                $this->locations->get($toId)->code,
            );
        });
    }

    public function adjust(Request $request): Response
    {
        $values = $this->values($request, ['product_code', 'location_id', 'delta', 'reason']);
        $errors = [];
        $product = $this->resolveProduct($values['product_code'], $errors);
        $locationId = $this->locationId($values['location_id'], 'location_id', $errors);
        $delta = preg_match('/^[+-]?\d{1,9}$/D', $values['delta']) === 1 ? (int) $values['delta'] : 0;
        if ($delta === 0) {
            $errors['delta'] = $this->isTooLarge(ltrim($values['delta'], '+-'))
                ? self::TOO_LARGE
                : 'Enter a whole number other than zero, such as 5 or -3.';
        }
        if ($values['reason'] === '') {
            $errors['reason'] = 'Enter a reason for the adjustment.';
        }

        if ($product === null || $locationId === null || $errors !== []) {
            return $this->form('adjust', $values, $errors, null, 422);
        }

        return $this->apply('adjust', $values, $product, function () use (
            $product,
            $locationId,
            $delta,
            $values,
        ): string {
            $this->stock->adjust($product->id, $locationId, $delta, $values['reason'], $this->userId());

            return sprintf(
                'Adjusted %s at %s by %+d.',
                $product->sku,
                $this->locations->get($locationId)->code,
                $delta,
            );
        });
    }

    /**
     * Goods have arrived, so orders on hold get another try. The receipt is already saved: a failure
     * here must not look like a failed receipt, or it would be entered twice.
     */
    private function reserveWaitingOrders(): string
    {
        try {
            $reserved = $this->orders->retryOnHold()->reserved;
        } catch (mysqli_sql_exception $e) {
            $this->logger->error('Retrying orders on hold failed', ['code' => $e->getCode()]);

            return '';
        }

        return match ($reserved) {
            0 => '',
            1 => ' 1 waiting order was reserved.',
            default => sprintf(' %d waiting orders were reserved.', $reserved),
        };
    }

    /**
     * @param array<string, string> $values
     * @param callable(): string $operation returns the success message
     */
    private function apply(string $form, array $values, Product $product, callable $operation): Response
    {
        try {
            $message = $operation();
        } catch (ValidationException $exception) {
            $errors = [];
            foreach ($exception->errors() as $key => $error) {
                $errors[self::FIELDS[$key] ?? $key] = $error;
            }

            return $this->form($form, $values, $errors, null, 422);
        } catch (InsufficientStockException $exception) {
            return $this->form($form, $values, [], $exception->getMessage(), 422);
        } catch (mysqli_sql_exception $e) {
            LockFailure::log($e, $this->logger, 'Stock action gave up on a lock', ['product' => $product->id]);
            $busy = 'Someone else is working on this stock. Please try again.';

            return $this->form($form, $values, [], $busy, 409);
        }

        $this->session->flash('success', $message);

        return Response::redirect('/products/' . $product->id);
    }

    /**
     * @param list<string> $names
     * @return array<string, string>
     */
    private function values(Request $request, array $names): array
    {
        $values = [];
        foreach ($names as $name) {
            $values[$name] = $request->input($name);
        }

        return $values;
    }

    /** @param array<string, string> $errors */
    private function resolveProduct(string $code, array &$errors): ?Product
    {
        if ($code === '') {
            $errors['product_code'] = 'Scan or type a SKU or barcode.';

            return null;
        }

        $product = $this->products->findByCode($code);
        if ($product === null) {
            $errors['product_code'] = 'No product matches this SKU or barcode.';
        }

        return $product;
    }

    /** @param array<string, string> $errors */
    private function locationId(string $value, string $field, array &$errors): ?int
    {
        $id = $this->wholeNumber($value);
        if ($id === null) {
            $errors[$field] = 'Choose a location.';
        }

        return $id;
    }

    /** @param array<string, string> $errors */
    private function quantity(string $value, array &$errors): ?int
    {
        $quantity = $this->wholeNumber($value);
        if ($quantity === null) {
            $errors['quantity'] = $this->isTooLarge($value)
                ? self::TOO_LARGE
                : 'Enter a whole number greater than zero.';
        }

        return $quantity;
    }

    /** Digits only and greater than zero; anything else is null. */
    private function wholeNumber(string $value): ?int
    {
        return preg_match('/^\d{1,9}$/D', $value) === 1 && (int) $value > 0 ? (int) $value : null;
    }

    /** A whole number with more digits than wholeNumber() accepts. */
    private function isTooLarge(string $value): bool
    {
        return preg_match('/^0*[1-9]\d{9,}$/D', $value) === 1;
    }

    private function userId(): ?int
    {
        return $this->auth->currentUser()?->id;
    }

    /**
     * @param array<string, string> $values
     * @param array<string, string> $errors
     */
    private function form(
        string $form,
        array $values,
        array $errors = [],
        ?string $formError = null,
        int $status = 200,
    ): Response {
        $titles = ['receive' => 'Receive stock', 'transfer' => 'Transfer stock', 'adjust' => 'Adjust stock'];

        return $this->page('inventory/' . $form, [
            'title' => $titles[$form],
            'values' => $values,
            'errors' => $errors,
            'formError' => $formError,
            // A count can be corrected anywhere, but stock only goes into active locations.
            'locations' => $form === 'adjust' ? $this->locations->all() : $this->locations->active(),
        ], $status);
    }

    /** @param array<string, mixed> $data */
    private function page(string $template, array $data, int $status = 200): Response
    {
        return Response::html($this->view->render($template, $data), $status);
    }
}
