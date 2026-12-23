<?php

declare(strict_types=1);

namespace MiniWms\Service;

/** Shopify signs the raw request body with the secret of the app: base64 of HMAC-SHA256. */
final class ShopifyHmacVerifier
{
    public function __construct(
        #[\SensitiveParameter]
        private readonly string $secret,
    ) {
    }

    /** Without a configured secret nothing is accepted. */
    public function verify(string $body, string $signature): bool
    {
        if ($this->secret === '') {
            return false;
        }

        return hash_equals(base64_encode(hash_hmac('sha256', $body, $this->secret, true)), $signature);
    }
}
