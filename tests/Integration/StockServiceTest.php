<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use MiniWms\Core\Database;
use MiniWms\Dto\MovementRecord;
use MiniWms\Dto\ProductStock;
use MiniWms\Enum\MovementType;
use MiniWms\Enum\Role;
use MiniWms\Exception\InsufficientStockException;
use MiniWms\Exception\NotFoundException;
use MiniWms\Repository\UserRepository;
use mysqli_sql_exception;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

final class StockServiceTest extends InventoryTestCase
{
    private int $product;

    private int $from;

    private int $to;

    protected function setUp(): void
    {
        parent::setUp();

        $this->product = $this->product('P-1');
        $this->from = $this->location('A');
        $this->to = $this->location('B');
    }

    #[Test]
    public function receivingAddsStockAndALedgerRow(): void
    {
        $user = (new UserRepository($this->db))->create('c@example.com', 'Carla', Role::Clerk, 'x');

        $this->stock->receive($this->product, $this->from, 10, $user, 'PO 7');
        $this->stock->receive($this->product, $this->from, 5, null);

        self::assertSame([15, 0], $this->balance($this->product, $this->from));
        [$second, $first] = $this->stock->movements(null, null, null, null, null)->items;
        self::assertSame(MovementType::Receive, $first->type);
        self::assertSame(10, $first->onHandDelta);
        self::assertSame(0, $first->reservedDelta);
        self::assertSame('P-1', $first->sku);
        self::assertSame('Item P-1', $first->productName);
        self::assertSame('A', $first->locationCode);
        self::assertNull($first->counterLocationCode);
        self::assertNull($first->orderId);
        self::assertSame('PO 7', $first->reason);
        self::assertSame('Carla', $first->userName);
        self::assertSame('UTC', $first->createdAt->getTimezone()->getName());
        self::assertNull($second->userName);
        self::assertNull($second->reason);
    }

    #[Test]
    public function adjustingChangesStockInBothDirections(): void
    {
        $this->stock->adjust($this->product, $this->from, 8, 'found', null);
        $this->stock->adjust($this->product, $this->from, -3, 'broken', null);

        self::assertSame([5, 0], $this->balance($this->product, $this->from));
        $latest = $this->stock->movements(null, null, null, null, null)->items[0];
        self::assertSame(MovementType::Adjust, $latest->type);
        self::assertSame(-3, $latest->onHandDelta);
        self::assertSame('broken', $latest->reason);
    }

    #[Test]
    public function adjustingWorksForArchivedProductsAndInactiveLocations(): void
    {
        $this->products->archive($this->product);
        $this->locations->deactivate($this->from);

        $this->stock->adjust($this->product, $this->from, 2, 'correction', null);
        self::assertSame([2, 0], $this->balance($this->product, $this->from));

        $this->stock->adjust($this->product, $this->from, -1, 'correction', null);
        self::assertSame([1, 0], $this->balance($this->product, $this->from));
    }

    #[Test]
    public function transferringMovesStockWithTwoRowsNamingEachOther(): void
    {
        $this->stock->receive($this->product, $this->from, 10, null);

        $this->stock->transfer($this->product, $this->from, $this->to, 4, null);

        self::assertSame([6, 0], $this->balance($this->product, $this->from));
        self::assertSame([4, 0], $this->balance($this->product, $this->to));
        [$in, $out] = $this->stock->movements(null, null, MovementType::Transfer, null, null)->items;
        self::assertSame(['A', 'B', -4], [$out->locationCode, $out->counterLocationCode, $out->onHandDelta]);
        self::assertSame(['B', 'A', 4], [$in->locationCode, $in->counterLocationCode, $in->onHandDelta]);
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function invalidOperations(): iterable
    {
        yield 'receive nothing' => ['receive', 0, 'quantity'];
        yield 'receive negative' => ['receive', -1, 'quantity'];
        yield 'receive too much' => ['receive', 2147483648, 'quantity'];
        yield 'adjust by zero' => ['adjust', 0, 'delta'];
        yield 'transfer nothing' => ['transfer', 0, 'quantity'];
        yield 'transfer to itself' => ['transfer to itself', 1, 'to_location'];
        yield 'adjust without reason' => ['adjust without reason', 1, 'reason'];
        yield 'long reason' => ['long reason', 1, 'reason'];
    }

    #[Test]
    #[DataProvider('invalidOperations')]
    public function rejectsInvalidArgumentsWithoutWriting(string $operation, int $quantity, string $field): void
    {
        $this->stock->receive($this->product, $this->from, 10, null);
        $before = $this->snapshot();
        [$p, $a, $b] = [$this->product, $this->from, $this->to];

        $this->assertInvalid(fn () => match ($operation) {
            'receive' => $this->stock->receive($p, $a, $quantity, null),
            'adjust' => $this->stock->adjust($p, $a, $quantity, 'why', null),
            'adjust without reason' => $this->stock->adjust($p, $a, $quantity, '  ', null),
            'long reason' => $this->stock->receive($p, $a, $quantity, null, str_repeat('r', 256)),
            'transfer' => $this->stock->transfer($p, $a, $b, $quantity, null),
            default => $this->stock->transfer($p, $a, $a, $quantity, null),
        }, $field);
        self::assertSame($before, $this->snapshot());
    }

    #[Test]
    public function rejectsArchivedProductsAndInactiveLocations(): void
    {
        $this->stock->receive($this->product, $this->from, 10, null);
        $this->locations->deactivate($this->to);
        $before = $this->snapshot();

        $this->assertInvalid(fn () => $this->stock->receive($this->product, $this->to, 1, null), 'location');
        $this->assertInvalid(
            fn () => $this->stock->transfer($this->product, $this->from, $this->to, 1, null),
            'to_location',
        );
        $this->products->archive($this->product);
        $this->assertInvalid(fn () => $this->stock->receive($this->product, $this->from, 1, null), 'product');

        self::assertSame($before, $this->snapshot());
    }

    #[Test]
    public function rejectsUnknownProductsAndLocationsWithoutWriting(): void
    {
        [$p, $a] = [$this->product, $this->from];
        $actions = [
            fn () => $this->stock->receive(999, $a, 1, null),
            fn () => $this->stock->receive($p, 999, 1, null),
            fn () => $this->stock->adjust(999, $a, 1, 'why', null),
            fn () => $this->stock->adjust($p, 999, 1, 'why', null),
            fn () => $this->stock->transfer(999, $a, $this->to, 1, null),
            fn () => $this->stock->transfer($p, 999, $a, 1, null),
            fn () => $this->stock->transfer($p, $a, 999, 1, null),
        ];

        foreach ($actions as $action) {
            try {
                $action();
                self::fail('Expected something to be missing.');
            } catch (NotFoundException) {
                self::assertSame([[], []], $this->snapshot());
            }
        }
    }

    #[Test]
    public function neverRemovesMoreThanThereIs(): void
    {
        $this->stock->receive($this->product, $this->from, 3, null);
        $before = $this->snapshot();

        $this->assertInsufficient(
            fn () => $this->stock->adjust($this->product, $this->from, -4, 'why', null),
            'At most 3 can be removed',
        );
        $this->assertInsufficient(
            fn () => $this->stock->transfer($this->product, $this->from, $this->to, 4, null),
            'At most 3 can be moved',
        );
        $this->assertInsufficient(
            fn () => $this->stock->adjust($this->product, $this->to, -1, 'why', null),
            'At most 0',
        );

        self::assertSame($before, $this->snapshot());
    }

    #[Test]
    public function keepsReservedStockInPlace(): void
    {
        $this->stock->receive($this->product, $this->from, 10, null);
        // Reserving arrives with orders, so the reservation is written directly for now.
        $this->db->execute('UPDATE stock SET reserved = 7 WHERE product_id = ?', [$this->product]);
        $before = $this->snapshot();

        $this->assertInsufficient(
            fn () => $this->stock->transfer($this->product, $this->from, $this->to, 4, null),
            'At most 3',
        );
        $this->assertInsufficient(
            fn () => $this->stock->adjust($this->product, $this->from, -4, 'why', null),
            'At most 3',
        );
        self::assertSame($before, $this->snapshot());

        $this->stock->transfer($this->product, $this->from, $this->to, 3, null);
        self::assertSame([7, 7], $this->balance($this->product, $this->from));

        $level = $this->stock->levelsForProduct($this->product)[0];
        self::assertSame([7, 7, 0], [$level->onHand, $level->reserved, $level->available()]);
        $total = $this->stock->overview('', false, null, null)->items[0];
        self::assertSame([10, 7, 3], [$total->onHand, $total->reserved, $total->available()]);
    }

    #[Test]
    public function rejectsABalanceThatDoesNotFitTheColumn(): void
    {
        $this->stock->receive($this->product, $this->from, 2147483647, null);
        $this->stock->receive($this->product, $this->from, 2147483647, null);
        $before = $this->snapshot();

        $this->assertInvalid(fn () => $this->stock->receive($this->product, $this->from, 2, null), 'quantity');
        $this->assertInvalid(fn () => $this->stock->adjust($this->product, $this->from, 2, 'x', null), 'delta');
        self::assertSame($before, $this->snapshot());
    }

    #[Test]
    public function joinsAnOuterTransactionThatRollsBack(): void
    {
        try {
            $this->db->transaction(function (): void {
                $this->stock->receive($this->product, $this->from, 10, null);
                $this->stock->transfer($this->product, $this->from, $this->to, 4, null);

                throw new RuntimeException('later failure');
            });
        } catch (RuntimeException) {
            // Expected.
        }

        self::assertSame([[], []], $this->snapshot());
    }

    /** @return iterable<string, array{string}> */
    public static function forbiddenUpdates(): iterable
    {
        yield 'negative on hand' => ['on_hand = on_hand - 2'];
        yield 'reserved over on hand' => ['reserved = 2'];
    }

    #[Test]
    #[DataProvider('forbiddenUpdates')]
    public function theDatabaseRefusesAnImpossibleBalance(string $change): void
    {
        $this->stock->receive($this->product, $this->from, 1, null);

        $this->expectException(mysqli_sql_exception::class);

        $this->db->execute('UPDATE stock SET ' . $change);
    }

    #[Test]
    public function aSecondWriterWaitsForTheLockAndSeesTheNewBalance(): void
    {
        $this->stock->receive($this->product, $this->from, 1, null);
        $other = Database::fromConfig($this->config);

        $waited = 0.0;
        $other->transaction(function () use ($other, &$waited): void {
            $this->stockService($other)->receive($this->product, $this->from, 9, null);
            $this->commitLater($other);

            // Only possible after the receipt: before it there was a single unit.
            $start = microtime(true);
            $this->stock->adjust($this->product, $this->from, -10, 'count', null);
            $waited = microtime(true) - $start;
            $other->connection()->reap_async_query();
        });

        self::assertGreaterThan(0.8, $waited);
        self::assertSame([0, 0], $this->balance($this->product, $this->from));
    }

    #[Test]
    public function transfersLockTheLowerLocationFirstSoTheyCannotDeadlock(): void
    {
        $this->stock->receive($this->product, $this->from, 5, null);
        $this->stock->receive($this->product, $this->to, 5, null);
        $row = 'SELECT on_hand FROM stock WHERE product_id = ' . $this->product . ' AND location_id = ';

        // Behaves like a transfer from the lower to the higher location, paused between its two locks.
        $other = Database::fromConfig($this->config);
        $other->connection()->begin_transaction();
        $other->fetchOne($row . $this->from . ' FOR UPDATE');
        $other->connection()->query(
            'BEGIN NOT ATOMIC DECLARE held INT; DO SLEEP(1); '
            . str_replace(' FROM', ' INTO held FROM', $row) . $this->to . ' FOR UPDATE; COMMIT; END',
            MYSQLI_ASYNC,
        );

        // The opposite direction must queue on the lower row, not grab the higher one first.
        $this->stock->transfer($this->product, $this->to, $this->from, 2, null);
        $other->connection()->reap_async_query();

        self::assertSame([7, 0], $this->balance($this->product, $this->from));
        self::assertSame([3, 0], $this->balance($this->product, $this->to));
    }

    #[Test]
    public function listsOnlyLocationsThatHoldSomething(): void
    {
        $second = $this->product('P-0');
        $this->stock->receive($this->product, $this->to, 2, null);
        $this->stock->receive($this->product, $this->from, 3, null);
        $this->stock->receive($second, $this->from, 1, null);
        $this->stock->transfer($this->product, $this->from, $this->to, 3, null);

        $levels = $this->stock->levelsForProduct($this->product);
        self::assertCount(1, $levels);
        self::assertSame('B', $levels[0]->location->code);
        self::assertSame(5, $levels[0]->available());

        $this->stock->receive($this->product, $this->from, 4, null);
        $inA = $this->stock->levelsForLocation($this->from);
        self::assertSame(
            ['P-0' => 1, 'P-1' => 4],
            array_combine(
                array_map(static fn (ProductStock $row): string => $row->product->sku, $inA),
                array_map(static fn (ProductStock $row): int => $row->onHand, $inA),
            ),
        );
    }

    #[Test]
    public function filtersTheMovementList(): void
    {
        $second = $this->product('P-2');
        $this->stock->receive($this->product, $this->from, 5, null);
        $this->stock->receive($second, $this->to, 5, null);
        $this->stock->transfer($this->product, $this->from, $this->to, 1, null);

        $count = fn (?int $p, ?int $l, ?MovementType $t): int
            => count($this->stock->movements($p, $l, $t, null, null)->items);

        self::assertSame(4, $count(null, null, null));
        self::assertSame(3, $count($this->product, null, null));
        self::assertSame(2, $count(null, $this->to, null));
        self::assertSame(2, $count(null, null, MovementType::Receive));
        self::assertSame(1, $count($this->product, $this->from, MovementType::Transfer));
        self::assertSame(0, $count($second, $this->from, null));
    }

    #[Test]
    public function pagesMovementsNewestFirst(): void
    {
        for ($i = 0; $i < 60; $i++) {
            $this->stock->receive($this->product, $this->from, 1, null);
        }
        $expected = array_map(
            static fn (array $row): string => (string) $row['id'],
            $this->db->fetchAll('SELECT id FROM stock_movements ORDER BY id DESC'),
        );
        $key = static fn (MovementRecord $movement): string => (string) $movement->id;

        foreach ([null, $this->product] as $productId) {
            $this->assertPaging(
                fn (?string $a, ?string $b) => $this->stock->movements($productId, null, null, $a, $b),
                $key,
                $expected,
            );
        }
        self::assertCount(25, $this->stock->movements(null, null, null, 'abc', null)->items);
    }

    #[Test]
    public function reportsTotalsPerProductAndLowStock(): void
    {
        // P-1 from setUp has no threshold, so it is never low.
        $low = $this->product('LOW', 5);
        $fine = $this->product('FINE', 5);
        $this->product('EMPTY', 1);
        $archived = $this->product('OLD', 5);
        $this->products->archive($archived);
        $this->stock->receive($low, $this->from, 3, null);
        $this->stock->receive($low, $this->to, 2, null);
        $this->stock->receive($fine, $this->from, 3, null);
        $this->stock->receive($fine, $this->to, 3, null);

        $all = $this->stock->overview('', false, null, null)->items;
        self::assertSame(['EMPTY', 'FINE', 'LOW', 'OLD', 'P-1'], $this->skus($all));
        self::assertSame([0, 6, 5, 0, 0], array_map(static fn (ProductStock $r): int => $r->onHand, $all));
        self::assertSame(
            [true, false, true, false, false],
            array_map(static fn (ProductStock $r): bool => $r->isLow(), $all),
        );

        self::assertSame(['EMPTY', 'LOW'], $this->skus($this->stock->overview('', true, null, null)->items));
        self::assertSame(['LOW'], $this->skus($this->stock->overview('lo', true, null, null)->items));
        self::assertSame(['EMPTY'], $this->skus($this->stock->lowStock(1)));
        self::assertSame(2, $this->stock->countLowStock());

        // Reserved units are not available.
        $this->db->execute('UPDATE stock SET reserved = 1 WHERE product_id = ? AND location_id = ?', [
            $fine,
            $this->from,
        ]);
        self::assertSame(3, $this->stock->countLowStock());
    }

    #[Test]
    public function pagesTheOverview(): void
    {
        $this->db->execute('DELETE FROM products');
        $expected = [];
        for ($i = 1; $i <= 60; $i++) {
            $expected[] = sprintf('P-%03d', $i);
            $this->product($expected[$i - 1], 1);
        }
        $key = static fn (ProductStock $row): string => $row->product->sku;

        foreach ([false, true] as $lowOnly) {
            $this->assertPaging(
                fn (?string $a, ?string $b) => $this->stock->overview('', $lowOnly, $a, $b),
                $key,
                $expected,
            );
        }
    }

    /**
     * @param array<array-key, ProductStock> $rows
     * @return list<string>
     */
    private function skus(array $rows): array
    {
        return array_values(array_map(static fn (ProductStock $row): string => $row->product->sku, $rows));
    }

    /** @param callable(): mixed $action */
    private function assertInsufficient(callable $action, string $message): void
    {
        try {
            $action();
        } catch (InsufficientStockException $e) {
            self::assertStringContainsString($message, $e->getMessage());

            return;
        }
        self::fail('Expected not to have enough stock.');
    }
}
