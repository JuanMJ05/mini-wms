<?php

declare(strict_types=1);

namespace MiniWms\Service;

use Closure;
use DateTimeImmutable;
use LogicException;
use MiniWms\Core\Clock;
use MiniWms\Core\Database;
use MiniWms\Dto\DailyActivity;
use MiniWms\Dto\DailyStock;
use MiniWms\Dto\Location;
use MiniWms\Dto\LocationStock;
use MiniWms\Dto\MovementRecord;
use MiniWms\Dto\Page;
use MiniWms\Dto\Product;
use MiniWms\Dto\ProductStock;
use MiniWms\Dto\StockLevel;
use MiniWms\Dto\StockQuantity;
use MiniWms\Dto\StockReservation;
use MiniWms\Enum\MovementType;
use MiniWms\Exception\InsufficientStockException;
use MiniWms\Exception\NotFoundException;
use MiniWms\Exception\ValidationException;
use MiniWms\Repository\LocationRepository;
use MiniWms\Repository\ProductRepository;
use MiniWms\Repository\StockRepository;

/**
 * The only writer of stock. Every change inserts its movement rows and updates the balance in one
 * transaction: lock the balance, check the rule against the locked values, then write.
 */
final class StockService
{
    public const PAGE_SIZE = 25;

    /** Largest movement (INT) and largest balance (INT UNSIGNED). */
    private const MAX_QUANTITY = 2147483647;
    private const MAX_BALANCE = 4294967295;

    private const MAX_REASON_LENGTH = 255;

    public function __construct(
        private readonly Database $db,
        private readonly StockRepository $stock,
        private readonly ProductRepository $products,
        private readonly LocationRepository $locations,
        private readonly Clock $clock,
    ) {
    }

    /**
     * Units in and out for each of the last $days days, today included, in UTC.
     *
     * @return list<DailyActivity> oldest first
     */
    public function dailyActivity(int $days = 14): array
    {
        $calendar = $this->lastDays($days);
        $totals = $this->stock->dailyInOut($calendar[0], $calendar[count($calendar) - 1]->modify('+1 day'));

        return array_map(static function (DateTimeImmutable $day) use ($totals): DailyActivity {
            [$in, $out] = $totals[$day->format('Y-m-d')] ?? [0, 0];

            return new DailyActivity($day, $in, $out);
        }, $calendar);
    }

    /**
     * Units of a product on hand at the end of each of the last $days days, worked out from the
     * ledger alone.
     *
     * @return list<DailyStock> oldest first
     */
    public function onHandHistory(Product $product, int $days = 30): array
    {
        $calendar = $this->lastDays($days);

        // One statement, so a receipt committed while it runs cannot be counted only in part.
        [$onHand, $changes] = $this->stock->onHandChanges(
            $product->id,
            $calendar[0],
            $calendar[count($calendar) - 1]->modify('+1 day'),
        );

        $series = [];
        foreach ($calendar as $day) {
            $onHand += $changes[$day->format('Y-m-d')] ?? 0;
            $series[] = new DailyStock($day, $onHand);
        }

        return $series;
    }

    /** @return list<MovementRecord> newest first */
    public function recentMovements(int $limit): array
    {
        return $this->stock->movements(null, null, null, null, false, max(0, $limit));
    }

    /** @return non-empty-list<DateTimeImmutable> midnight of each day, oldest first, ending today */
    private function lastDays(int $days): array
    {
        $today = $this->clock->now()->setTime(0, 0);
        $calendar = [];
        for ($ago = max(1, $days) - 1; $ago > 0; $ago--) {
            $calendar[] = $today->modify('-' . $ago . ' days');
        }
        $calendar[] = $today;

        return $calendar;
    }

    public function receive(
        int $productId,
        int $locationId,
        int $quantity,
        ?int $userId,
        ?string $reason = null,
    ): void {
        $reason = trim($reason ?? '');
        $this->assertValid([
            'quantity' => $this->quantityError($quantity),
            'reason' => $this->reasonError($reason),
        ]);

        $this->write(function () use ($productId, $locationId, $quantity, $userId, $reason): void {
            $product = $this->requireProduct($productId);
            $location = $this->requireLocation($locationId);
            $this->assertValid([
                'product' => $product->isActive ? null : 'Archived products cannot receive stock.',
                'location' => $location->isActive ? null : 'This location is inactive.',
            ]);

            $level = $this->lockOrCreate($productId, $locationId);
            $this->assertFits($level->onHand + $quantity, 'quantity');

            $this->apply(
                $this->clock->now(),
                MovementType::Receive,
                $level,
                $quantity,
                null,
                $reason === '' ? null : $reason,
                $userId,
            );
        });
    }

    public function adjust(int $productId, int $locationId, int $delta, string $reason, ?int $userId): void
    {
        $reason = trim($reason);
        $deltaError = null;
        if ($delta === 0) {
            $deltaError = 'Enter a number other than zero.';
        } elseif ($delta < -self::MAX_QUANTITY || $delta > self::MAX_QUANTITY) {
            $deltaError = 'The number is too large.';
        }
        $this->assertValid([
            'delta' => $deltaError,
            'reason' => $reason === '' ? 'Enter a reason.' : $this->reasonError($reason),
        ]);

        // Archived products and inactive locations are allowed, so mistakes can still be corrected.
        $this->write(function () use ($productId, $locationId, $delta, $reason, $userId): void {
            $this->requireProduct($productId);
            $this->requireLocation($locationId);

            $level = $delta > 0
                ? $this->lockOrCreate($productId, $locationId)
                : $this->stock->lockLevel($productId, $locationId) ?? $this->emptyLevel($productId, $locationId);
            if ($level->available() + $delta < 0) {
                throw $this->shortOfStock('removed', $level);
            }
            $this->assertFits($level->onHand + $delta, 'delta');

            $this->apply($this->clock->now(), MovementType::Adjust, $level, $delta, null, $reason, $userId);
        });
    }

    public function transfer(
        int $productId,
        int $fromLocationId,
        int $toLocationId,
        int $quantity,
        ?int $userId,
    ): void {
        $this->assertValid([
            'quantity' => $this->quantityError($quantity),
            'to_location' => $fromLocationId === $toLocationId ? 'Choose two different locations.' : null,
        ]);

        $this->write(function () use (
            $productId,
            $fromLocationId,
            $toLocationId,
            $quantity,
            $userId,
        ): void {
            $this->requireProduct($productId);
            $this->requireLocation($fromLocationId);
            $destination = $this->requireLocation($toLocationId);
            $this->assertValid(['to_location' => $destination->isActive ? null : 'This location is inactive.']);

            // Always the lower location id first, so two opposite transfers cannot deadlock.
            $ids = [$fromLocationId, $toLocationId];
            sort($ids);
            $levels = [];
            foreach ($ids as $id) {
                $levels[$id] = $this->stock->lockLevel($productId, $id);
            }

            $source = $levels[$fromLocationId] ?? $this->emptyLevel($productId, $fromLocationId);
            if ($source->available() < $quantity) {
                throw $this->shortOfStock('moved', $source);
            }
            // Created only now, so a refused transfer never inserts a row.
            $target = $levels[$toLocationId] ?? $this->lockOrCreate($productId, $toLocationId);
            $this->assertFits($target->onHand + $quantity, 'quantity');

            // Read once: both rows of a transfer carry the same time.
            $now = $this->clock->now();
            $this->apply($now, MovementType::Transfer, $source, -$quantity, $toLocationId, null, $userId);
            $this->apply($now, MovementType::Transfer, $target, $quantity, $fromLocationId, null, $userId);
        });
    }

    /**
     * Reserves all the units or none. Takes from the lowest location id first: a fixed rule that
     * empties locations in a stable order. Must run inside the transaction that updates the order.
     *
     * @param array<int, int> $quantities units needed by product id
     */
    public function reserveForOrder(
        int $orderId,
        array $quantities,
        ?int $userId,
        DateTimeImmutable $at,
    ): StockReservation {
        $levels = $this->lockProducts(array_keys($quantities));
        $active = array_flip($this->locations->activeIds());

        $taken = [];
        $missing = [];
        foreach ($quantities as $productId => $needed) {
            foreach ($levels[$productId] ?? [] as $locationId => $level) {
                $units = isset($active[$locationId]) ? min($needed, $level->available()) : 0;
                if ($units > 0) {
                    $taken[] = new StockQuantity($productId, $locationId, $units);
                    $needed -= $units;
                }
            }
            if ($needed > 0) {
                $missing[$productId] = $needed;
            }
        }
        if ($missing !== []) {
            return new StockReservation([], $missing);
        }

        foreach ($taken as $take) {
            $level = $levels[$take->productId][$take->locationId];
            $this->apply($at, MovementType::Reserve, $level, 0, null, null, $userId, $take->quantity, $orderId);
        }

        return new StockReservation($taken, []);
    }

    /**
     * Takes reserved units out of their locations. Must run inside the transaction that updates the order.
     *
     * @param list<StockQuantity> $allocations what was reserved, one entry per product and location
     */
    public function pickForOrder(int $orderId, array $allocations, ?int $userId, DateTimeImmutable $at): void
    {
        $levels = $this->lockProducts(array_map(static fn (StockQuantity $a): int => $a->productId, $allocations));

        foreach ($allocations as $allocation) {
            $level = $levels[$allocation->productId][$allocation->locationId] ?? null;
            if ($level === null || $level->reserved < $allocation->quantity) {
                throw new LogicException('The reserved stock of this order is missing.');
            }
            $units = -$allocation->quantity;
            $this->apply($at, MovementType::Pick, $level, $units, null, null, $userId, $units, $orderId);
        }
    }

    /** @return Page<ProductStock> */
    public function overview(string $search, bool $lowOnly, ?string $after, ?string $before): Page
    {
        $search = mb_scrub($search);

        return Page::keyset(
            $after === null || $after === '' ? null : mb_scrub($after),
            $before === null || $before === '' ? null : mb_scrub($before),
            self::PAGE_SIZE,
            fn (?string $cursor, bool $backward, int $limit): array
                => $this->stock->overview($search, $lowOnly, $cursor, $backward, $limit),
            static fn (ProductStock $row): string => $row->product->sku,
        );
    }

    /** @return list<LocationStock> */
    public function levelsForProduct(int $productId): array
    {
        return $this->stock->levelsForProduct($productId);
    }

    /**
     * The stock of one product added up over all locations.
     *
     * @param list<LocationStock> $levels as returned by levelsForProduct()
     */
    public function totalForProduct(Product $product, array $levels): ProductStock
    {
        $onHand = 0;
        $reserved = 0;
        foreach ($levels as $level) {
            $onHand += $level->onHand;
            $reserved += $level->reserved;
        }

        return new ProductStock($product, $onHand, $reserved);
    }

    /**
     * The quantities are for this location only, so isLow() does not apply to these rows.
     *
     * @return list<ProductStock>
     */
    public function levelsForLocation(int $locationId): array
    {
        return $this->stock->levelsForLocation($locationId);
    }

    /** @return Page<MovementRecord> */
    public function movements(
        ?int $productId,
        ?int $locationId,
        ?MovementType $type,
        ?string $after,
        ?string $before,
    ): Page {
        return Page::keyset(
            $this->movementCursor($after),
            $this->movementCursor($before),
            self::PAGE_SIZE,
            fn (?string $cursor, bool $backward, int $limit): array => $this->stock->movements(
                $productId,
                $locationId,
                $type,
                $cursor === null ? null : (int) $cursor,
                $backward,
                $limit,
            ),
            static fn (MovementRecord $movement): string => (string) $movement->id,
        );
    }

    /** @return list<ProductStock> */
    public function lowStock(int $limit): array
    {
        return $this->stock->lowStock(max(0, $limit));
    }

    public function countLowStock(): int
    {
        return $this->stock->countLowStock();
    }

    private function movementCursor(?string $cursor): ?string
    {
        return $cursor !== null && preg_match('/^\d{1,18}$/D', $cursor) === 1 ? $cursor : null;
    }

    /** @param Closure(): void $work */
    private function write(Closure $work): void
    {
        $this->db->retryOnDeadlock(fn () => $this->db->transaction($work));
    }

    /**
     * Locks the balances in one statement, in (product, location) order, so two orders that share
     * products cannot lock them in opposite order.
     *
     * @param list<int> $productIds
     * @return array<int, array<int, StockLevel>> by product id, then location id
     */
    private function lockProducts(array $productIds): array
    {
        if (!$this->db->inTransaction()) {
            throw new LogicException('Stock can only be locked inside a transaction.');
        }

        $levels = [];
        foreach ($this->stock->lockLevelsForProducts(array_values(array_unique($productIds))) as $level) {
            $levels[$level->productId][$level->locationId] = $level;
        }

        return $levels;
    }

    private function shortOfStock(string $verb, StockLevel $level): InsufficientStockException
    {
        $message = sprintf('Not enough stock. At most %d can be %s from this location.', $level->available(), $verb);
        if ($level->reserved > 0) {
            $message .= sprintf(' Another %d are reserved for orders.', $level->reserved);
        }

        return new InsufficientStockException($message);
    }

    /** For the side that adds stock. Must run inside a transaction. */
    private function lockOrCreate(int $productId, int $locationId): StockLevel
    {
        $this->stock->ensureLevel($productId, $locationId);

        return $this->stock->lockLevel($productId, $locationId) ?? $this->emptyLevel($productId, $locationId);
    }

    private function emptyLevel(int $productId, int $locationId): StockLevel
    {
        return new StockLevel($productId, $locationId, 0, 0);
    }

    private function apply(
        DateTimeImmutable $at,
        MovementType $type,
        StockLevel $level,
        int $onHandDelta,
        ?int $counterLocationId,
        ?string $reason,
        ?int $userId,
        int $reservedDelta = 0,
        ?int $orderId = null,
    ): void {
        $this->stock->addMovement(
            $type,
            $level->productId,
            $level->locationId,
            $onHandDelta,
            $reservedDelta,
            $counterLocationId,
            $reason,
            $userId,
            $at,
            $orderId,
        );
        $this->stock->saveLevel(new StockLevel(
            $level->productId,
            $level->locationId,
            $level->onHand + $onHandDelta,
            $level->reserved + $reservedDelta,
        ));
    }

    private function requireProduct(int $id): Product
    {
        return $this->products->findByIdForShare($id) ?? throw new NotFoundException('Product not found.');
    }

    private function requireLocation(int $id): Location
    {
        return $this->locations->findByIdForShare($id) ?? throw new NotFoundException('Location not found.');
    }

    private function quantityError(int $quantity): ?string
    {
        if ($quantity <= 0) {
            return 'Enter a quantity greater than zero.';
        }

        return $quantity > self::MAX_QUANTITY ? 'The quantity is too large.' : null;
    }

    private function reasonError(string $reason): ?string
    {
        return mb_check_encoding($reason, 'UTF-8') && mb_strlen($reason) <= self::MAX_REASON_LENGTH
            ? null
            : 'The reason can have at most 255 characters.';
    }

    private function assertFits(int $balance, string $field): void
    {
        if ($balance > self::MAX_BALANCE) {
            throw new ValidationException([$field => 'The stock in this location would be too large.']);
        }
    }

    /** @param array<string, string|null> $errors */
    private function assertValid(array $errors): void
    {
        $errors = array_filter($errors, static fn (?string $message): bool => $message !== null);
        if ($errors !== []) {
            throw new ValidationException($errors);
        }
    }
}
