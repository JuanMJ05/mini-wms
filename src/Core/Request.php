<?php

declare(strict_types=1);

namespace MiniWms\Core;

final readonly class Request
{
    /** Without query string; no trailing slash except for "/". */
    public string $path;

    /**
     * @param array<array-key, mixed> $query
     * @param array<array-key, mixed> $post
     * @param array<array-key, mixed> $server
     */
    public function __construct(
        public string $method,
        string $path,
        public array $query = [],
        public array $post = [],
        public array $server = [],
        public string $body = '',
    ) {
        $this->path = '/' . trim($path, '/');
    }

    public static function fromGlobals(): self
    {
        $method = $_SERVER['REQUEST_METHOD'] ?? null;
        $uri = $_SERVER['REQUEST_URI'] ?? null;

        return new self(
            is_string($method) ? strtoupper($method) : 'GET',
            // Not parse_url(): it reads a leading "//" as a host name.
            explode('?', is_string($uri) ? $uri : '/', 2)[0],
            $_GET,
            $_POST,
            $_SERVER,
            (string) file_get_contents('php://input'),
        );
    }

    public function input(string $key): string
    {
        $value = $this->post[$key] ?? null;

        return is_string($value) ? trim($value) : '';
    }

    public function query(string $key): string
    {
        $value = $this->query[$key] ?? null;

        return is_string($value) ? trim($value) : '';
    }

    public function header(string $name): ?string
    {
        $key = strtoupper(str_replace('-', '_', $name));
        if ($key !== 'CONTENT_TYPE' && $key !== 'CONTENT_LENGTH') {
            $key = 'HTTP_' . $key;
        }
        $value = $this->server[$key] ?? null;

        return is_string($value) ? $value : null;
    }

    /** X-Forwarded-For is ignored on purpose: any client can forge it. */
    public function ip(): string
    {
        $address = $this->server['REMOTE_ADDR'] ?? null;

        return is_string($address) ? $address : '';
    }

    public function isPost(): bool
    {
        return $this->method === 'POST';
    }
}
