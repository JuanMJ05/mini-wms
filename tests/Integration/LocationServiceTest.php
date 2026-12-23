<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use MiniWms\Core\Database;
use MiniWms\Dto\Location;
use MiniWms\Dto\LocationInput;
use MiniWms\Exception\NotFoundException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

final class LocationServiceTest extends InventoryTestCase
{
    #[Test]
    public function createsALocationWithAnUpperCaseCode(): void
    {
        $id = $this->locations->create(new LocationInput('a-01', ''));

        $location = $this->locations->get($id);
        self::assertSame('A-01', $location->code);
        self::assertNull($location->description);
        self::assertTrue($location->isActive);
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function invalidInputs(): iterable
    {
        yield 'no code' => ['', '', 'code'];
        yield 'space in code' => ['A 1', '', 'code'];
        yield 'underscore in code' => ['A_1', '', 'code'];
        yield 'long code' => [str_repeat('A', 33), '', 'code'];
        yield 'long description' => ['A', str_repeat('x', 191), 'description'];
    }

    #[Test]
    #[DataProvider('invalidInputs')]
    public function rejectsInvalidInput(string $code, string $description, string $field): void
    {
        $this->assertInvalid(fn () => $this->locations->create(new LocationInput($code, $description)), $field);
    }

    #[Test]
    public function rejectsADuplicateCodeOnCreateAndUpdate(): void
    {
        $this->location('A');
        $other = $this->location('B');

        $this->assertInvalid(fn () => $this->location('a'), 'code');
        $this->assertInvalid(fn () => $this->locations->update($other, new LocationInput('A', '')), 'code');

        $this->locations->update($other, new LocationInput('b', 'Back wall'));
        self::assertSame('Back wall', $this->locations->get($other)->description);
    }

    #[Test]
    public function reportsADuplicateInsertedAtTheSameMoment(): void
    {
        $other = Database::fromConfig($this->config);
        $other->connection()->begin_transaction();
        $other->execute("INSERT INTO locations (code) VALUES ('A')");
        $this->commitLater($other);

        $this->assertInvalid(fn () => $this->location('A'), 'code');
        $other->connection()->reap_async_query();
    }

    #[Test]
    public function listsByCodeAndSeparatesInactiveOnes(): void
    {
        $this->location('C');
        $b = $this->location('B');
        $this->location('A');
        $this->locations->deactivate($b);

        $code = static fn (Location $location): string => $location->code;
        self::assertSame(['A', 'B', 'C'], array_map($code, $this->locations->all()));
        self::assertSame(['A', 'C'], array_map($code, $this->locations->active()));
        self::assertSame(2, $this->locations->countActive());

        $this->locations->activate($b);
        self::assertSame(3, $this->locations->countActive());
    }

    #[Test]
    public function cannotBeDeactivatedWhileItHoldsStock(): void
    {
        $product = $this->product('P');
        $bin = $this->location('BIN');
        $this->stock->receive($product, $bin, 2, null);

        $this->assertInvalid(fn () => $this->locations->deactivate($bin), 'location');
        self::assertTrue($this->locations->get($bin)->isActive);

        $this->stock->adjust($product, $bin, -2, 'count', null);
        $this->locations->deactivate($bin);
        self::assertFalse($this->locations->get($bin)->isActive);
    }

    #[Test]
    public function staysActiveWhenStockArrivesWhileBeingDeactivated(): void
    {
        $product = $this->product('P');
        $bin = $this->location('BIN');
        $other = Database::fromConfig($this->config);

        $other->transaction(function () use ($other, $product, $bin): void {
            $this->stockService($other)->receive($product, $bin, 5, null);
            $this->commitLater($other);
            $this->assertInvalid(fn () => $this->locations->deactivate($bin), 'location');
            $other->connection()->reap_async_query();
        });

        self::assertTrue($this->locations->get($bin)->isActive);
    }

    #[Test]
    public function reportsUnknownLocations(): void
    {
        $actions = [
            fn () => $this->locations->get(999),
            fn () => $this->locations->update(999, new LocationInput('A', '')),
            fn () => $this->locations->deactivate(999),
            fn () => $this->locations->activate(999),
        ];
        foreach ($actions as $action) {
            try {
                $action();
                self::fail('Expected the location to be missing.');
            } catch (NotFoundException) {
                self::addToAssertionCount(1);
            }
        }
    }
}
