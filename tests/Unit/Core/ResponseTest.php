<?php

declare(strict_types=1);

namespace MiniWms\Tests\Unit\Core;

use MiniWms\Core\Response;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ResponseTest extends TestCase
{
    #[Test]
    public function redirectsWithSeeOther(): void
    {
        $response = Response::redirect('/login');

        self::assertSame(303, $response->status);
        self::assertSame('/login', $response->headers['Location']);
    }

    #[Test]
    public function addingAHeaderReturnsACopy(): void
    {
        $original = Response::json(['ok' => true]);
        $copy = $original->withHeader('X-Test', '1');

        self::assertSame('{"ok":true}', $copy->body);
        self::assertSame('1', $copy->headers['X-Test']);
        self::assertArrayNotHasKey('X-Test', $original->headers);
    }
}
