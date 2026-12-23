<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use MiniWms\Core\Clock;
use MiniWms\Core\Database;
use MiniWms\Dto\LocationInput;
use MiniWms\Dto\Page;
use MiniWms\Dto\ProductInput;
use MiniWms\Exception\ValidationException;
use MiniWms\Repository\LocationRepository;
use MiniWms\Repository\ProductRepository;
use MiniWms\Repository\StockRepository;
use MiniWms\Service\LocationService;
use MiniWms\Service\ProductService;
use MiniWms\Service\StockService;
use MiniWms\Tests\Support\FixedClock;

abstract class InventoryTestCase extends DatabaseTestCase
{
    protected ProductService $products;

    protected LocationService $locations;

    protected StockService $stock;

    protected FixedClock $clock;

    protected function setUp(): void
    {
        parent::setUp();

        $this->clock = new FixedClock();
        $this->products = $this->productService($this->db);
        $this->locations = new LocationService(new LocationRepository($this->db), new StockRepository($this->db));
        $this->stock = $this->stockService($this->db);
    }

    protected function productService(Database $db): ProductService
    {
        return new ProductService(new ProductRepository($db), new StockRepository($db));
    }

    protected function stockService(Database $db, ?Clock $clock = null): StockService
    {
        return new StockService(
            $db,
            new StockRepository($db),
            new ProductRepository($db),
            new LocationRepository($db),
            $clock ?? $this->clock,
        );
    }

    protected function product(string $sku, int $threshold = 0, string $name = '', string $barcode = ''): int
    {
        return $this->products->create(new ProductInput(
            $sku,
            $barcode,
            $name === '' ? 'Item ' . $sku : $name,
            '1.00',
            (string) $threshold,
        ));
    }

    protected function location(string $code): int
    {
        return $this->locations->create(new LocationInput($code, ''));
    }

    /** @return array{int, int} on hand and reserved */
    protected function balance(int $productId, int $locationId): array
    {
        $row = $this->db->fetchOne(
            'SELECT on_hand, reserved FROM stock WHERE product_id = ? AND location_id = ?',
            [$productId, $locationId],
        );

        return [(int) ($row['on_hand'] ?? 0), (int) ($row['reserved'] ?? 0)];
    }

    /** @return array{list<array<string, mixed>>, list<array<string, mixed>>} balances and ledger */
    protected function snapshot(): array
    {
        return [
            $this->db->fetchAll('SELECT * FROM stock ORDER BY product_id, location_id'),
            $this->db->fetchAll('SELECT * FROM stock_movements ORDER BY id'),
        ];
    }

    /** @param callable(): mixed $action */
    protected function assertInvalid(callable $action, string ...$fields): void
    {
        try {
            $action();
        } catch (ValidationException $e) {
            self::assertSame($fields, array_keys($e->errors()));

            return;
        }
        self::fail('Expected a validation error.');
    }

    /**
     * Commits the open transaction of another connection one second from now, without blocking,
     * so this connection can meanwhile run into its locks.
     */
    protected function commitLater(Database $holder): void
    {
        $holder->connection()->query('BEGIN NOT ATOMIC DO SLEEP(1); COMMIT; END', MYSQLI_ASYNC);
    }

    /**
     * Walks a list forward to the last page and back again.
     *
     * @template T
     * @param callable(?string, ?string): Page<T> $list arguments: after, before
     * @param callable(T): string $key
     * @param list<string> $expected every key in list order
     */
    protected function assertPaging(callable $list, callable $key, array $expected): void
    {
        $size = ProductService::PAGE_SIZE;
        $chunks = array_chunk($expected, $size);
        self::assertGreaterThanOrEqual(3, count($chunks));

        $page = $list(null, null);
        self::assertNull($page->previousCursor);
        foreach ($chunks as $index => $chunk) {
            self::assertSame($chunk, array_map($key, $page->items));
            if ($index < count($chunks) - 1) {
                self::assertNotNull($page->nextCursor);
                $page = $list($page->nextCursor, null);
            }
        }
        self::assertNull($page->nextCursor);

        for ($index = count($chunks) - 2; $index >= 0; $index--) {
            self::assertNotNull($page->previousCursor);
            $page = $list(null, $page->previousCursor);
            self::assertSame($chunks[$index], array_map($key, $page->items));
            self::assertNotNull($page->nextCursor);
        }
        self::assertNull($page->previousCursor);
    }
}
