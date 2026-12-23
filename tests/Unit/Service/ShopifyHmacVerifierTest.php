<?php

declare(strict_types=1);

namespace MiniWms\Tests\Unit\Service;

use MiniWms\Service\ShopifyHmacVerifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class ShopifyHmacVerifierTest extends TestCase
{
    /** The published HMAC-SHA256 example for this key and text, in base64. */
    private const BODY = 'The quick brown fox jumps over the lazy dog';
    private const SIGNATURE = '97yD9DBThCSxMpjmqm+xQ+9NWaFJRhdZl0edvC0aPNg=';

    #[Test]
    public function acceptsAKnownSignature(): void
    {
        self::assertTrue((new ShopifyHmacVerifier('key'))->verify(self::BODY, self::SIGNATURE));
    }

    /** @return array<string, array{string, string, string}> */
    public static function refused(): array
    {
        $unkeyed = base64_encode(hash_hmac('sha256', self::BODY, '', true));

        return [
            'tampered body' => ['key', self::BODY . ' ', self::SIGNATURE],
            'wrong secret' => ['other', self::BODY, self::SIGNATURE],
            'empty secret' => ['', self::BODY, $unkeyed],
            'missing signature' => ['key', self::BODY, ''],
            'not base64' => ['key', self::BODY, '!!! not base64 !!!'],
            'truncated' => ['key', self::BODY, substr(self::SIGNATURE, 0, -2)],
            'hex digest' => ['key', self::BODY, hash_hmac('sha256', self::BODY, 'key')],
        ];
    }

    #[Test]
    #[DataProvider('refused')]
    public function refusesAnythingElse(string $secret, string $body, string $signature): void
    {
        self::assertFalse((new ShopifyHmacVerifier($secret))->verify($body, $signature));
    }
}
