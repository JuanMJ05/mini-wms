<?php

declare(strict_types=1);

namespace MiniWms\Tests\Unit\Support;

use InvalidArgumentException;
use MiniWms\Support\Money;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MoneyTest extends TestCase
{
    /** @return iterable<string, array{string, int}> */
    public static function amounts(): iterable
    {
        yield 'whole' => ['12', 1200];
        yield 'one decimal' => ['12.3', 1230];
        yield 'two decimals' => ['12.34', 1234];
        yield 'cents only' => ['0.05', 5];
        yield 'zero' => ['0', 0];
        yield 'surrounding spaces' => ['  7.50  ', 750];
        yield 'leading zeros' => ['007', 700];
        // As floats, these times 100 give 28.999999999999996 and 114.99999999999999.
        yield 'float trap 0.29' => ['0.29', 29];
        yield 'float trap 1.15' => ['1.15', 115];
        yield 'large' => ['90000000000000000.01', 9000000000000000001];
    }

    #[Test]
    #[DataProvider('amounts')]
    public function parsesAnAmountIntoCents(string $input, int $cents): void
    {
        self::assertSame($cents, Money::parse($input));
    }

    /** @return iterable<array{string}> */
    public static function invalidAmounts(): iterable
    {
        foreach (['', '  ', '12.345', '-1', '+1', 'abc', '1e3', '1,50', '12.', '.5', '1 000'] as $input) {
            yield [$input];
        }
        yield ['92233720368547759'];
        yield ['99999999999999999999999999'];
    }

    #[Test]
    #[DataProvider('invalidAmounts')]
    public function rejectsAnythingElse(string $input): void
    {
        $this->expectException(InvalidArgumentException::class);

        Money::parse($input);
    }

    #[Test]
    public function formatsCents(): void
    {
        self::assertSame('12.34', Money::format(1234));
        self::assertSame('0.05', Money::format(5));
        self::assertSame('0.00', Money::format(0));
        self::assertSame('-0.05', Money::format(-5));
        self::assertSame('90000000000000000.01', Money::format(9000000000000000001));
    }

    #[Test]
    public function formattingAndParsingRoundTrip(): void
    {
        for ($cents = 0; $cents <= 2000; $cents++) {
            self::assertSame($cents, Money::parse(Money::format($cents)));
        }
    }
}
