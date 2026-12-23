<?php

declare(strict_types=1);

namespace MiniWms\Tests\Unit\Support;

use MiniWms\Support\Csv;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CsvTest extends TestCase
{
    /** @return array<string, array{string|int, string}> */
    public static function cells(): array
    {
        return [
            'equals' => ['=1+1', "'=1+1"],
            'plus' => ['+1', "'+1"],
            'minus' => ['-1+2', "'-1+2"],
            'at' => ['@SUM', "'@SUM"],
            'tab' => ["\t=1", "\"'\t=1\""],
            'carriage return' => ["\r=1", "\"'\r=1\""],
            'plain text' => ['A-1=2', 'A-1=2'],
            'negative number' => [-3, '-3'],
        ];
    }

    #[Test]
    #[DataProvider('cells')]
    public function writesACellThatCannotBeAFormula(string|int $cell, string $written): void
    {
        $stream = fopen('php://memory', 'w+');
        self::assertIsResource($stream);

        Csv::writeRow($stream, [$cell]);
        rewind($stream);

        self::assertSame($written . "\n", stream_get_contents($stream));
    }
}
