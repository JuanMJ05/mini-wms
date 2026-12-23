<?php

declare(strict_types=1);

namespace MiniWms\Core;

use RuntimeException;

final readonly class Config
{
    private const KEYS = [
        'APP_ENV',
        'APP_KEY',
        'DB_HOST',
        'DB_PORT',
        'DB_NAME',
        'DB_TEST_NAME',
        'DB_USER',
        'DB_PASSWORD',
        'SESSION_SECURE_COOKIE',
        'SHOPIFY_WEBHOOK_SECRET',
    ];
    private const DEMO_APP_KEY = '0123456789abcdef0123456789abcdef0123456789abcdef0123456789abcdef';
    private const MIN_APP_KEY_LENGTH = 32;
    private const DEMO_WEBHOOK_SECRET = 'demo-shopify-webhook-secret';
    private const MIN_WEBHOOK_SECRET_LENGTH = 32;

    public function __construct(
        public string $appEnv,
        public string $appKey,
        public string $dbHost,
        public int $dbPort,
        public string $dbName,
        public string $dbUser,
        public string $dbPassword,
        public bool $sessionSecureCookie,
        public string $rootPath,
        public string $shopifyWebhookSecret = '',
    ) {
    }

    public static function fromEnv(string $rootPath): self
    {
        Env::load($rootPath . '/.env');

        $values = [];
        foreach (self::KEYS as $key) {
            $values[$key] = Env::get($key);
        }

        return self::fromValues($rootPath, $values);
    }

    /**
     * An empty value counts as unset, because Compose passes undefined variables as empty strings.
     *
     * @param array<string, string|null> $values Environment variables by name.
     */
    public static function fromValues(string $rootPath, #[\SensitiveParameter] array $values): self
    {
        $values = array_filter($values, static fn (?string $value): bool => $value !== null && $value !== '');
        $required = static fn (string $key): string => $values[$key]
            ?? throw new RuntimeException(sprintf('Missing required environment variable: %s', $key));

        $appEnv = $values['APP_ENV'] ?? 'production';
        $isProduction = $appEnv === 'production';

        $appKey = $required('APP_KEY');
        if ($isProduction && (strlen($appKey) < self::MIN_APP_KEY_LENGTH || $appKey === self::DEMO_APP_KEY)) {
            throw new RuntimeException(sprintf(
                'APP_KEY must be a private value of at least %d characters in production.',
                self::MIN_APP_KEY_LENGTH,
            ));
        }

        // Optional: without it every webhook call is refused.
        $webhookSecret = $values['SHOPIFY_WEBHOOK_SECRET'] ?? '';
        $isWeakSecret = strlen($webhookSecret) < self::MIN_WEBHOOK_SECRET_LENGTH
            || $webhookSecret === self::DEMO_WEBHOOK_SECRET;
        if ($isProduction && $webhookSecret !== '' && $isWeakSecret) {
            throw new RuntimeException(sprintf(
                'SHOPIFY_WEBHOOK_SECRET must be empty or a private value of at least %d characters in production.',
                self::MIN_WEBHOOK_SECRET_LENGTH,
            ));
        }

        return new self(
            appEnv: $appEnv,
            appKey: $appKey,
            dbHost: $required('DB_HOST'),
            dbPort: (int) ($values['DB_PORT'] ?? '3306'),
            dbName: $required($appEnv === 'testing' ? 'DB_TEST_NAME' : 'DB_NAME'),
            dbUser: $required('DB_USER'),
            dbPassword: $required('DB_PASSWORD'),
            sessionSecureCookie: isset($values['SESSION_SECURE_COOKIE'])
                ? filter_var($values['SESSION_SECURE_COOKIE'], FILTER_VALIDATE_BOOLEAN)
                : $isProduction,
            rootPath: $rootPath,
            shopifyWebhookSecret: $webhookSecret,
        );
    }

    public function templatesPath(): string
    {
        return $this->rootPath . '/templates';
    }

    public function migrationsPath(): string
    {
        return $this->rootPath . '/database/migrations';
    }

    public function storagePath(): string
    {
        return $this->rootPath . '/storage';
    }

    public function isProduction(): bool
    {
        return $this->appEnv === 'production';
    }
}
