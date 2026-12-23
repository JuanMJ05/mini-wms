<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use MiniWms\Core\Database;
use MiniWms\Dto\Product;
use MiniWms\Dto\ProductInput;
use MiniWms\Exception\NotFoundException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

final class ProductServiceTest extends InventoryTestCase
{
    #[Test]
    public function createsAProduct(): void
    {
        $id = $this->products->create(new ProductInput('A-1', '', 'Widget', '12.30', ''));

        $product = $this->products->get($id);
        self::assertSame('A-1', $product->sku);
        self::assertNull($product->barcode);
        self::assertSame('Widget', $product->name);
        self::assertSame(1230, $product->unitPriceCents);
        self::assertSame(0, $product->lowStockThreshold);
        self::assertTrue($product->isActive);
    }

    #[Test]
    public function allowsSeveralProductsWithoutABarcode(): void
    {
        $this->product('A');
        $this->product('B');

        self::assertSame(2, $this->products->countActive());
    }

    /** @return iterable<string, array{ProductInput, string}> */
    public static function invalidInputs(): iterable
    {
        $long = str_repeat('x', 191);
        yield 'no sku' => [new ProductInput('', '', 'N', '1', ''), 'sku'];
        yield 'long sku' => [new ProductInput(str_repeat('s', 65), '', 'N', '1', ''), 'sku'];
        yield 'long barcode' => [new ProductInput('S', str_repeat('1', 65), 'N', '1', ''), 'barcode'];
        yield 'no name' => [new ProductInput('S', '', '', '1', ''), 'name'];
        yield 'long name' => [new ProductInput('S', '', $long, '1', ''), 'name'];
        yield 'broken text' => [new ProductInput('S', '', "\xff", '1', ''), 'name'];
        yield 'no price' => [new ProductInput('S', '', 'N', '', ''), 'unit_price'];
        yield 'bad price' => [new ProductInput('S', '', 'N', '1,50', ''), 'unit_price'];
        yield 'price over column' => [new ProductInput('S', '', 'N', '42949672.96', ''), 'unit_price'];
        yield 'negative threshold' => [new ProductInput('S', '', 'N', '1', '-1'), 'low_stock_threshold'];
        yield 'decimal threshold' => [new ProductInput('S', '', 'N', '1', '1.5'), 'low_stock_threshold'];
        yield 'huge threshold' => [new ProductInput('S', '', 'N', '1', '4294967296'), 'low_stock_threshold'];
    }

    #[Test]
    #[DataProvider('invalidInputs')]
    public function rejectsInvalidInput(ProductInput $input, string $field): void
    {
        $this->assertInvalid(fn () => $this->products->create($input), $field);
        self::assertSame(0, $this->products->countActive());
    }

    #[Test]
    public function acceptsTheLargestPriceTheColumnHolds(): void
    {
        $id = $this->products->create(new ProductInput('S', '', 'N', '42949672.95', '4294967295'));

        self::assertSame(4294967295, $this->products->get($id)->unitPriceCents);
    }

    #[Test]
    public function rejectsADuplicateSkuAndBarcode(): void
    {
        $this->product('A', barcode: '111');
        $other = $this->product('B', barcode: '222');

        $this->assertInvalid(fn () => $this->product('a', barcode: '111'), 'sku', 'barcode');
        $this->assertInvalid(
            fn () => $this->products->update($other, new ProductInput('A', '222', 'N', '1', '')),
            'sku',
        );
        $this->assertInvalid(
            fn () => $this->products->update($other, new ProductInput('B', '111', 'N', '1', '')),
            'barcode',
        );
    }

    #[Test]
    public function rejectsASkuThatIsAnotherProductsBarcode(): void
    {
        $this->product('A', barcode: '555');
        $other = $this->product('B');

        $this->assertInvalid(fn () => $this->product('555'), 'sku');
        $this->assertInvalid(
            fn () => $this->products->update($other, new ProductInput('555', '', 'N', '1', '')),
            'sku',
        );
    }

    #[Test]
    public function rejectsABarcodeThatIsAnotherProductsSku(): void
    {
        $this->product('555');
        $other = $this->product('B');

        $this->assertInvalid(fn () => $this->product('C', barcode: '555'), 'barcode');
        $this->assertInvalid(
            fn () => $this->products->update($other, new ProductInput('B', '555', 'N', '1', '')),
            'barcode',
        );
    }

    #[Test]
    public function allowsAProductToUseItsSkuAsItsBarcode(): void
    {
        $id = $this->product('555', barcode: '555');

        $this->products->update($id, new ProductInput('555', '555', 'Renamed', '1', ''));

        self::assertSame($id, $this->products->findByCode('555')?->id);
    }

    /** @return iterable<string, array{ProductInput, string}> */
    public static function hiddenCharacters(): iterable
    {
        foreach (['zero-width space' => "\u{200B}", 'tab' => "\t", 'NUL' => "\0"] as $label => $character) {
            $value = 'A' . $character . 'B';
            yield $label . ' in sku' => [new ProductInput($value, '', 'N', '1', ''), 'sku'];
            yield $label . ' in barcode' => [new ProductInput('S', $value, 'N', '1', ''), 'barcode'];
            yield $label . ' in name' => [new ProductInput('S', '', $value, '1', ''), 'name'];
        }
    }

    #[Test]
    #[DataProvider('hiddenCharacters')]
    public function rejectsHiddenCharacters(ProductInput $input, string $field): void
    {
        $this->assertInvalid(fn () => $this->products->create($input), $field);
        self::assertSame(0, $this->products->countActive());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function concurrentDuplicates(): iterable
    {
        yield 'sku' => ['TAKEN', '1', 'sku'];
        yield 'barcode' => ['OTHER', '999', 'barcode'];
    }

    #[Test]
    #[DataProvider('concurrentDuplicates')]
    public function reportsADuplicateInsertedAtTheSameMoment(string $sku, string $barcode, string $field): void
    {
        $other = Database::fromConfig($this->config);
        $other->connection()->begin_transaction();
        $this->productService($other)->create(new ProductInput('TAKEN', '999', 'N', '1', ''));
        // Not committed yet, so the check passes here and the unique index has to reject the insert.
        $this->commitLater($other);

        $this->assertInvalid(
            fn () => $this->products->create(new ProductInput($sku, $barcode, 'N', '1', '')),
            $field,
        );
        $other->connection()->reap_async_query();
    }

    #[Test]
    public function updatesAProductKeepingItsOwnCodes(): void
    {
        $id = $this->product('A', barcode: '111');

        $this->products->update($id, new ProductInput('A', '111', 'Renamed', '2.50', '3'));

        $product = $this->products->get($id);
        self::assertSame('Renamed', $product->name);
        self::assertSame(250, $product->unitPriceCents);
        self::assertSame(3, $product->lowStockThreshold);
    }

    #[Test]
    public function reportsUnknownProducts(): void
    {
        $actions = [
            fn () => $this->products->get(999),
            fn () => $this->products->update(999, new ProductInput('', '', '', '', '')),
            fn () => $this->products->archive(999),
            fn () => $this->products->restore(999),
            fn () => $this->products->delete(999),
        ];
        foreach ($actions as $action) {
            try {
                $action();
                self::fail('Expected the product to be missing.');
            } catch (NotFoundException) {
                self::addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function findsBySkuOrBarcode(): void
    {
        $bySku = $this->product('555');
        $this->product('C', barcode: '777');

        self::assertSame($bySku, $this->products->findByCode('555')?->id);
        self::assertSame('C', $this->products->findByCode('777')?->sku);
        self::assertNull($this->products->findByCode('nope'));
        self::assertNull($this->products->findByCode(''));
    }

    #[Test]
    public function archivesAndRestores(): void
    {
        $id = $this->product('A');

        $this->products->archive($id);
        self::assertFalse($this->products->get($id)->isActive);
        self::assertSame(0, $this->products->countActive());
        self::assertCount(1, $this->products->list('', null, null)->items);

        $this->products->restore($id);
        self::assertTrue($this->products->get($id)->isActive);
    }

    #[Test]
    public function deletesAProductWithoutHistory(): void
    {
        $id = $this->product('A');

        $this->products->delete($id);

        self::assertNull($this->products->findByCode('A'));
    }

    #[Test]
    public function keepsAProductThatHasStockHistory(): void
    {
        $id = $this->product('A');
        $bin = $this->location('BIN');
        $this->stock->receive($id, $bin, 1, null);
        $this->stock->adjust($id, $bin, -1, 'damaged', null);

        $this->assertInvalid(fn () => $this->products->delete($id), 'product');
        self::assertSame('A', $this->products->get($id)->sku);
    }

    #[Test]
    public function keepsAProductThatReceivesStockWhileBeingDeleted(): void
    {
        $id = $this->product('A');
        $bin = $this->location('BIN');
        $other = Database::fromConfig($this->config);

        $other->transaction(function () use ($other, $id, $bin): void {
            $this->stockService($other)->receive($id, $bin, 5, null);
            $this->commitLater($other);
            $this->assertInvalid(fn () => $this->products->delete($id), 'product');
            $other->connection()->reap_async_query();
        });

        self::assertSame([5, 0], $this->balance($id, $bin));
    }

    #[Test]
    public function searchesBySkuPrefixNamePrefixAndExactBarcode(): void
    {
        $this->product('BOLT-1', name: 'Steel bolt');
        $this->product('NUT-1', name: 'Bolt nut', barcode: '12345');
        $this->product('X-9', name: 'Washer for bolts');

        self::assertSame(['BOLT-1', 'NUT-1'], $this->skus('bolt'));
        self::assertSame(['NUT-1'], $this->skus('12345'));
        self::assertSame([], $this->skus('1234'));
        self::assertSame(['BOLT-1', 'NUT-1', 'X-9'], $this->skus(''));
        self::assertSame([], $this->skus("\xff"));
    }

    #[Test]
    public function treatsLikeWildcardsAsPlainText(): void
    {
        $this->product('A%1');
        $this->product('AB1');
        $this->product('C_1');
        $this->product('CD1');
        $this->product('E\\1');

        self::assertSame(['A%1'], $this->skus('A%'));
        self::assertSame([], $this->skus('%'));
        self::assertSame(['C_1'], $this->skus('C_'));
        self::assertSame([], $this->skus('_'));
        self::assertSame(['E\\1'], $this->skus('E\\'));
    }

    #[Test]
    public function pagesForwardAndBackward(): void
    {
        $expected = [];
        for ($i = 1; $i <= 60; $i++) {
            $expected[] = sprintf('P-%03d', $i);
        }
        // Inserted out of order, so the ordering has to come from the query.
        foreach (array_reverse($expected) as $sku) {
            $this->product($sku);
        }

        $key = static fn (Product $product): string => $product->sku;
        $this->assertPaging(fn (?string $a, ?string $b) => $this->products->list('', $a, $b), $key, $expected);
        $this->assertPaging(fn (?string $a, ?string $b) => $this->products->list('P-0', $a, $b), $key, $expected);
    }

    #[Test]
    public function showsTheFirstPageForAnUnusableCursor(): void
    {
        $this->product('A');

        foreach ([['ZZZ', null], [null, '0'], ['', ''], ["\xff", null]] as [$after, $before]) {
            $page = $this->products->list('', $after, $before);
            self::assertCount(1, $page->items);
            self::assertNull($page->nextCursor);
        }
    }

    /** @return list<string> */
    private function skus(string $search): array
    {
        return array_map(
            static fn (Product $product): string => $product->sku,
            $this->products->list($search, null, null)->items,
        );
    }
}
