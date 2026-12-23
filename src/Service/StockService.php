<?php

declare(strict_types=1);

namespace MiniWms\Service;

use Closure;
use MiniWms\Core\Database;
use MiniWms\Dto\Location;
use MiniWms\Dto\LocationStock;
use MiniWms\Dto\MovementRecord;
use MiniWms\Dto\Page;
use MiniWms\Dto\Product;
use MiniWms\Dto\ProductStock;
use MiniWms\Dto\StockLevel;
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
    ) {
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
                throw new InsufficientStockException(sprintf(
                    'Not enough stock. At most %d can be removed from this location.',
                    $level->available(),
                ));
            }
            $this->assertFits($level->onHand + $delta, 'delta');

            $this->apply(MovementType::Adjust, $level, $delta, null, $reason, $userId);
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
                throw new InsufficientStockException(sprintf(
                    'Not enough stock. At most %d can be moved from this location.',
                    $source->available(),
                ));
            }
            // Created only now, so a refused transfer never inserts a row.
            $target = $levels[$toLocationId] ?? $this->lockOrCreate($productId, $toLocationId);
            $this->assertFits($target->onHand + $quantity, 'quantity');

            $this->apply(MovementType::Transfer, $source, -$quantity, $toLocationId, null, $userId);
            $this->apply(MovementType::Transfer, $target, $quantity, $fromLocationId, null, $userId);
        });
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

    /** The stock of one product added up over all locations. */
    public function totalForProduct(Product $product): ProductStock
    {
        $onHand = 0;
        $reserved = 0;
        foreach ($this->stock->levelsForProduct($product->id) as $level) {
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
        MovementType $type,
        StockLevel $level,
        int $onHandDelta,
        ?int $counterLocationId,
        ?string $reason,
        ?int $userId,
    ): void {
        $this->stock->addMovement(
            $type,
            $level->productId,
            $level->locationId,
            $onHandDelta,
            0,
            $counterLocationId,
            $reason,
            $userId,
        );
        $this->stock->saveLevel(new StockLevel(
            $level->productId,
            $level->locationId,
            $level->onHand + $onHandDelta,
            $level->reserved,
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
