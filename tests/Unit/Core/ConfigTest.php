<?php

declare(strict_types=1);

namespace MiniWms\Tests\Unit\Core;

use MiniWms\Core\Config;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ConfigTest extends TestCase
{
    private const VALUES = [
        'APP_ENV' => 'production',
        'APP_KEY' => 'a-private-key-of-at-least-32-characters',
        'DB_HOST' => 'db',
        'DB_NAME' => 'mini_wms',
        'DB_USER' => 'mini_wms',
        'DB_PASSWORD' => 'secret',
    ];

    public function testSecureCookieDefaultsToTheEnvironment(): void
    {
        self::assertTrue($this->config([])->sessionSecureCookie);
        self::assertTrue($this->config(['SESSION_SECURE_COOKIE' => ''])->sessionSecureCookie);
        self::assertFalse($this->config(['SESSION_SECURE_COOKIE' => '0'])->sessionSecureCookie);
        self::assertFalse($this->config(['APP_ENV' => 'local'])->sessionSecureCookie);
    }

    #[DataProvider('weakKeys')]
    public function testProductionRejectsAWeakAppKey(string $key): void
    {
        self::assertSame($key, $this->config(['APP_ENV' => 'local', 'APP_KEY' => $key])->appKey);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('APP_KEY');

        $this->config(['APP_KEY' => $key]);
    }

    /** @return array<string, array{string}> */
    public static function weakKeys(): array
    {
        $example = (string) file_get_contents(dirname(__DIR__, 3) . '/.env.example');
        preg_match('/^APP_KEY=(\S+)/m', $example, $matches);

        return [
            'too short' => [str_repeat('k', 31)],
            'demo value' => [$matches[1] ?? ''],
        ];
    }

    #[DataProvider('weakSecrets')]
    public function testProductionRejectsAWeakWebhookSecret(string $secret): void
    {
        $local = $this->config(['APP_ENV' => 'local', 'SHOPIFY_WEBHOOK_SECRET' => $secret]);
        self::assertSame($secret, $local->shopifyWebhookSecret);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('SHOPIFY_WEBHOOK_SECRET');

        $this->config(['SHOPIFY_WEBHOOK_SECRET' => $secret]);
    }

    /** @return array<string, array{string}> */
    public static function weakSecrets(): array
    {
        $example = (string) file_get_contents(dirname(__DIR__, 3) . '/.env.example');
        preg_match('/^SHOPIFY_WEBHOOK_SECRET=(\S+)/m', $example, $matches);

        return [
            'too short' => [str_repeat('s', 31)],
            'demo value' => [$matches[1] ?? ''],
        ];
    }

    public function testProductionAcceptsAStrongWebhookSecretOrNone(): void
    {
        self::assertSame('', $this->config([])->shopifyWebhookSecret);
        $secret = str_repeat('s', 32);
        self::assertSame($secret, $this->config(['SHOPIFY_WEBHOOK_SECRET' => $secret])->shopifyWebhookSecret);
    }

    /** @param array<string, string> $overrides */
    private function config(array $overrides): Config
    {
        return Config::fromValues('/app', [...self::VALUES, ...$overrides]);
    }
}
