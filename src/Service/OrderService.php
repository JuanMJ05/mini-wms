<?php

declare(strict_types=1);

namespace MiniWms\Service;

use DateTimeImmutable;
use InvalidArgumentException;
use LogicException;
use MiniWms\Core\Clock;
use MiniWms\Core\Database;
use MiniWms\Core\Logger;
use MiniWms\Dto\Address;
use MiniWms\Dto\CreatedOrder;
use MiniWms\Dto\NewOrderLine;
use MiniWms\Dto\Order;
use MiniWms\Dto\OrderAllocation;
use MiniWms\Dto\OrderDetails;
use MiniWms\Dto\OrderInput;
use MiniWms\Dto\OrderLine;
use MiniWms\Dto\OrderLineInput;
use MiniWms\Dto\Page;
use MiniWms\Dto\Product;
use MiniWms\Dto\ReservationResult;
use MiniWms\Dto\RetryReport;
use MiniWms\Dto\ShopifyOrder;
use MiniWms\Dto\Shortage;
use MiniWms\Dto\StockQuantity;
use MiniWms\Enum\OrderSource;
use MiniWms\Enum\OrderStatus;
use MiniWms\Exception\NotFoundException;
use MiniWms\Exception\ValidationException;
use MiniWms\Repository\CustomerRepository;
use MiniWms\Repository\OrderRepository;
use MiniWms\Repository\ProductRepository;
use MiniWms\Support\Money;
use mysqli_sql_exception;

/**
 * Every status change locks the order first and checks the state machine against the locked status.
 * Stock is moved through StockService only.
 */
final class OrderService
{
    public const PAGE_SIZE = 25;

    /** Lines that can be entered on one order. */
    public const MAX_LINES = 100;

    /** Largest quantity of a stock movement (INT). */
    private const MAX_QUANTITY = 2147483647;

    /** Largest value of an INT UNSIGNED column. */
    private const MAX_UNIT_PRICE_CENTS = 4294967295;

    /** Keeps every line total and order total far from the limits of an int. */
    private const MAX_TOTAL_CENTS = 999999999999;

    private const MAX_NOTE_LENGTH = 500;

    public function __construct(
        private readonly Database $db,
        private readonly OrderRepository $orders,
        private readonly CustomerRepository $customers,
        private readonly ProductRepository $products,
        private readonly StockService $stock,
        private readonly Clock $clock,
        private readonly Logger $logger,
        private readonly int $retryBatchSize = 500,
    ) {
    }

    public function get(int $id): OrderDetails
    {
        $order = $this->orders->findById($id) ?? throw new NotFoundException('Order not found.');
        $customer = $this->customers->findById($order->customerId)
            ?? throw new LogicException('The customer of an order is missing.');

        $allocations = [];
        foreach ($this->orders->allocations($id) as $allocation) {
            $allocations[$allocation->orderLineId][] = $allocation;
        }

        return new OrderDetails($order, $customer, $this->orders->lines($id, $allocations));
    }

    /** @return Page<Order> newest first */
    public function list(?OrderStatus $status, string $search, ?string $after, ?string $before): Page
    {
        $search = mb_scrub($search);

        return Page::keyset(
            $this->cursor($after),
            $this->cursor($before),
            self::PAGE_SIZE,
            fn (?string $cursor, bool $backward, int $limit): array => $this->orders->search(
                $status,
                $search,
                $cursor === null ? null : (int) $cursor,
                $backward,
                $limit,
            ),
            static fn (Order $order): string => (string) $order->id,
        );
    }

    /** @return array<string, int> by status value, every status included */
    public function countByStatus(): array
    {
        $counts = $this->orders->countByStatus();
        $all = [];
        foreach (OrderStatus::cases() as $status) {
            $all[$status->value] = $counts[$status->value] ?? 0;
        }

        return $all;
    }

    /**
     * Saves the order as "new", then tries to reserve it. The two steps are separate transactions,
     * so a shortage still leaves a saved order, on hold. A database failure in the second step is
     * not passed on: the order exists, and reporting an error would get it entered twice.
     *
     * Errors are keyed "customer_id", "lines", "lines.N.product_code", "lines.N.quantity",
     * "lines.N.unit_price" and "note", where N is the index in the input. Blank lines are skipped.
     */
    public function create(OrderInput $input, ?int $userId): CreatedOrder
    {
        $id = $this->db->retryOnDeadlock(
            fn (): int => $this->db->transaction(function () use ($input, $userId): int {
                $errors = [];

                $customer = preg_match('/^\d{1,18}$/D', $input->customerId) === 1
                    ? $this->customers->findByIdForShare((int) $input->customerId)
                    : null;
                if ($customer === null) {
                    $errors['customer_id'] = 'Choose a customer.';
                }

                [$lines, $total, $lineErrors] = $this->buildLines($input->lines, false);
                $errors += $lineErrors;

                if (!mb_check_encoding($input->note, 'UTF-8') || mb_strlen($input->note) > self::MAX_NOTE_LENGTH) {
                    $errors['note'] = 'The note can have at most 500 characters.';
                }
                if ($errors !== [] || $customer === null) {
                    throw new ValidationException($errors);
                }

                return $this->insert(
                    $customer->id,
                    OrderSource::Manual,
                    null,
                    $customer->name,
                    $customer->address,
                    $lines,
                    $total,
                    $input->note,
                    $userId,
                );
            }),
        );

        try {
            $reservation = $this->reserve($id, $userId);
        } catch (mysqli_sql_exception $e) {
            $this->logger->error('Reservation of a new order failed', ['code' => $e->getCode()]);
            $reservation = null;
        }

        return new CreatedOrder($id, $reservation);
    }

    /**
     * Saves a Shopify order as "new" without reserving it. Runs inside the caller's transaction.
     * Errors name the SKU.
     */
    public function createFromShopify(ShopifyOrder $order, int $customerId): int
    {
        return $this->db->transaction(function () use ($order, $customerId): int {
            [$lines, $total, $errors] = $this->buildLines($order->lines, true);
            if ($errors !== []) {
                throw new ValidationException($errors);
            }

            $optional = static fn (string $value): ?string => $value === '' ? null : $value;
            $shipping = $order->shipping;

            return $this->insert(
                $customerId,
                OrderSource::Shopify,
                $order->id,
                $shipping->name,
                new Address(
                    $optional($shipping->addressLine1),
                    $optional($shipping->addressLine2),
                    $optional($shipping->city),
                    $optional($shipping->region),
                    $optional($shipping->postalCode),
                    $optional($shipping->countryCode),
                ),
                $lines,
                $total,
                $order->note,
                null,
            );
        });
    }

    /**
     * All lines or nothing. A shortage is a result, not an error: the order goes on hold.
     *
     * @throws ValidationException when the order is past the reservation step
     * @throws mysqli_sql_exception when the database gives up, for example on a lock
     */
    public function reserve(int $id, ?int $userId = null): ReservationResult
    {
        return $this->db->retryOnDeadlock(
            fn (): ReservationResult => $this->db->transaction(function () use ($id, $userId): ReservationResult {
                $status = $this->lockFor($id, OrderStatus::Reserved, 'Only new or on hold orders can be reserved.');

                $lines = $this->orders->lines($id);
                $quantities = [];
                foreach ($lines as $line) {
                    $quantities[$line->productId] = $line->quantity;
                }

                $now = $this->clock->now();
                $reservation = $this->stock->reserveForOrder($id, $quantities, $userId, $now);

                if ($reservation->missing !== []) {
                    if ($status === OrderStatus::New) {
                        $this->orders->setStatus($id, OrderStatus::OnHold, $now);
                    }

                    return new ReservationResult(false, $this->shortages($lines, $reservation->missing));
                }

                $lineIds = [];
                foreach ($lines as $line) {
                    $lineIds[$line->productId] = $line->id;
                }
                foreach ($reservation->taken as $taken) {
                    $this->orders->addAllocation($lineIds[$taken->productId], $taken->locationId, $taken->quantity);
                }
                $this->orders->setStatus($id, OrderStatus::Reserved, $now);

                return new ReservationResult(true);
            }),
        );
    }

    /**
     * Tries every order on hold, oldest first. Call it after stock arrives. An order that fails with
     * a database error stays on hold and does not stop the others.
     *
     */
    public function retryOnHold(): RetryReport
    {
        $reserved = 0;
        $failed = 0;
        $after = 0;
        do {
            // Read in batches by id, so orders that stay short do not hide the newer ones.
            $ids = $this->orders->idsByStatus(OrderStatus::OnHold, $after, $this->retryBatchSize);
            foreach ($ids as $id) {
                $done = $this->reserveWaiting($id);
                $reserved += $done === true ? 1 : 0;
                $failed += $done === null ? 1 : 0;
                $after = $id;
            }
        } while (count($ids) === $this->retryBatchSize);

        return new RetryReport($reserved, $failed);
    }

    /** @return bool|null null when a database error stopped the try */
    private function reserveWaiting(int $id): ?bool
    {
        try {
            return $this->reserve($id)->reserved;
        } catch (ValidationException) {
            // Someone else moved the order on since the list was read.
            return false;
        } catch (mysqli_sql_exception $e) {
            $this->logger->error('Reservation of a waiting order failed', ['order' => $id, 'code' => $e->getCode()]);

            return null;
        }
    }

    public function pick(int $id, ?int $userId): void
    {
        $this->db->retryOnDeadlock(fn () => $this->db->transaction(function () use ($id, $userId): void {
            $this->lockFor($id, OrderStatus::Picked, 'Only reserved orders can be picked.');

            $now = $this->clock->now();
            $this->stock->pickForOrder($id, array_map(
                static fn (OrderAllocation $a): StockQuantity
                    => new StockQuantity($a->productId, $a->locationId, $a->quantity),
                $this->orders->allocations($id),
            ), $userId, $now);
            $this->orders->setStatus($id, OrderStatus::Picked, $now);
        }));
    }

    /**
     * Runs inside the transaction that saves the shipment, so no order is shipped without one.
     * No stock change: it left the warehouse when the order was picked.
     */
    public function markShipped(int $id, DateTimeImmutable $at): void
    {
        if (!$this->db->inTransaction()) {
            throw new LogicException('An order is marked shipped inside the transaction that saves its shipment.');
        }
        $this->lockFor($id, OrderStatus::Shipped, 'Only picked orders can be shipped.');
        $this->orders->setStatus($id, OrderStatus::Shipped, $at);
    }

    /** Locks the order and returns its status, if it can move to $next. */
    private function lockFor(int $id, OrderStatus $next, string $refusal): OrderStatus
    {
        $status = $this->orders->lockStatus($id) ?? throw new NotFoundException('Order not found.');
        if (!$status->canTransitionTo($next)) {
            throw new ValidationException(['status' => $refusal]);
        }

        return $status;
    }

    /**
     * @param list<OrderLine> $lines
     * @param array<int, int> $missing by product id
     * @return list<Shortage>
     */
    private function shortages(array $lines, array $missing): array
    {
        $shortages = [];
        foreach ($lines as $line) {
            if (isset($missing[$line->productId])) {
                $shortages[] = new Shortage($line->productId, $line->sku, $line->name, $missing[$line->productId]);
            }
        }

        return $shortages;
    }

    /** @param list<NewOrderLine> $lines */
    private function insert(
        int $customerId,
        OrderSource $source,
        ?int $externalId,
        string $customerName,
        Address $address,
        array $lines,
        int $totalCents,
        string $note,
        ?int $userId,
    ): int {
        $id = $this->orders->create(
            $customerId,
            $source,
            $externalId,
            $customerName,
            $address,
            $totalCents,
            $note === '' ? null : $note,
            $userId,
            $this->clock->now(),
        );
        foreach ($lines as $line) {
            $this->orders->addLine($id, $line);
        }

        return $id;
    }

    /**
     * Matches the lines to products and works out the totals. Lines of the same product at the same
     * price become one; at different prices they are refused.
     *
     * @param list<OrderLineInput> $inputs
     * @param bool $bySku match the SKU only, and name it in the errors
     * @return array{list<NewOrderLine>, int, array<string, string>} lines, total in cents, errors
     */
    private function buildLines(array $inputs, bool $bySku): array
    {
        $inputs = array_filter(
            $inputs,
            static fn (OrderLineInput $l): bool => $l->productCode . $l->quantity . $l->unitPrice !== '',
        );
        if ($inputs === []) {
            return [[], 0, ['lines' => 'Add at least one line.']];
        }
        if (count($inputs) > self::MAX_LINES) {
            return [[], 0, ['lines' => sprintf('An order can have at most %d lines.', self::MAX_LINES)]];
        }

        $errors = [];
        $lines = [];
        $total = 0;
        foreach ($inputs as $index => $input) {
            $field = 'lines.' . $index . '.';
            $suffix = $bySku ? ' (SKU ' . $input->productCode . ')' : '';

            $product = $this->findProduct(mb_scrub($input->productCode), $bySku);
            if ($product === null) {
                $errors[$field . 'product_code'] = $bySku
                    ? 'Unknown SKU: ' . $input->productCode
                    : 'No product has this SKU or barcode.';
            } elseif (!$product->isActive) {
                $errors[$field . 'product_code'] = 'Archived products cannot be ordered.' . $suffix;
            }

            $quantity = 0;
            if (preg_match('/^\d+$/D', $input->quantity) !== 1 || (int) $input->quantity === 0) {
                $errors[$field . 'quantity'] = 'Enter a whole number greater than zero.' . $suffix;
            } elseif ((int) $input->quantity > self::MAX_QUANTITY) {
                $errors[$field . 'quantity'] = 'The quantity is too large.' . $suffix;
            } else {
                $quantity = (int) $input->quantity;
            }

            $price = null;
            if ($input->unitPrice !== '') {
                try {
                    $price = Money::parse($input->unitPrice);
                } catch (InvalidArgumentException) {
                    $errors[$field . 'unit_price'] = 'Enter a price such as 12.50.' . $suffix;
                }
            } elseif ($product !== null) {
                $price = $product->unitPriceCents;
            }
            if ($price === 0) {
                $errors[$field . 'unit_price'] = 'Enter a price greater than zero.' . $suffix;
            } elseif ($price > self::MAX_UNIT_PRICE_CENTS) {
                $errors[$field . 'unit_price'] = 'The price is too large.' . $suffix;
            }

            if ($product === null || $price === null || $quantity === 0 || isset($errors[$field . 'unit_price'])) {
                continue;
            }

            $previous = $lines[$product->id] ?? null;
            if ($previous !== null && $previous->unitPriceCents !== $price) {
                $errors[$field . 'unit_price'] = 'This product is already on the order at another price.' . $suffix;
                continue;
            }
            // Checked by division, so the multiplication cannot overflow.
            $units = $quantity + ($previous->quantity ?? 0);
            $others = $total - ($previous->lineTotalCents ?? 0);
            if ($units > self::MAX_QUANTITY || $units > intdiv(self::MAX_TOTAL_CENTS - $others, $price)) {
                $errors[$field . 'quantity'] = 'The order total is too large.' . $suffix;
                continue;
            }
            $lines[$product->id] = new NewOrderLine(
                $product->id,
                $product->sku,
                $product->name,
                $units,
                $price,
                $units * $price,
            );
            $total = $others + $units * $price;
        }

        return [array_values($lines), $total, $errors];
    }

    /**
     * The database compares the codes, so they match as they do everywhere else (without case or
     * accents). The product stays locked until the order is saved.
     */
    private function findProduct(string $code, bool $skuOnly): ?Product
    {
        if ($code === '') {
            return null;
        }

        return $this->products->findBySkuForShare($code)
            ?? ($skuOnly ? null : $this->products->findByBarcodeForShare($code));
    }

    private function cursor(?string $cursor): ?string
    {
        return $cursor !== null && preg_match('/^\d{1,18}$/D', $cursor) === 1 ? $cursor : null;
    }
}
