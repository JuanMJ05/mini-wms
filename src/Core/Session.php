<?php

declare(strict_types=1);

namespace MiniWms\Core;

/**
 * All data goes through $_SESSION, so the class also works in CLI tests where
 * no native session is started.
 */
final class Session
{
    private const NAME = 'mwms_session';
    private const IDLE_TIMEOUT_SECONDS = 1800;
    private const ABSOLUTE_LIFETIME_SECONDS = 28800;
    private const CREATED_AT = '_created_at';
    private const LAST_SEEN_AT = '_last_seen_at';
    private const FLASHES = '_flashes';

    public function __construct(
        private readonly Clock $clock,
        private readonly bool $secureCookie,
    ) {
    }

    public function start(): void
    {
        if (PHP_SAPI !== 'cli' && session_status() === PHP_SESSION_NONE) {
            session_start([
                'name' => self::NAME,
                'use_strict_mode' => true,
                'use_only_cookies' => true,
                'cookie_httponly' => true,
                'cookie_samesite' => 'Lax',
                'cookie_secure' => $this->secureCookie,
                'cookie_path' => '/',
                'cookie_lifetime' => 0,
                // The default (24 min) would collect sessions before the idle timeout.
                'gc_maxlifetime' => self::IDLE_TIMEOUT_SECONDS,
                // Cache headers are decided by the application, not by the session extension.
                'cache_limiter' => '',
            ]);
        }

        $this->enforceLifetime();
    }

    public function get(string $key): mixed
    {
        return $_SESSION[$key] ?? null;
    }

    public function set(string $key, mixed $value): void
    {
        $_SESSION[$key] = $value;
    }

    public function remove(string $key): void
    {
        unset($_SESSION[$key]);
    }

    /** New session id, and a new CSRF token on next use. */
    public function regenerate(): void
    {
        if (session_status() === PHP_SESSION_ACTIVE) {
            session_regenerate_id(true);
        }
        $this->remove(Csrf::SESSION_KEY);
    }

    public function destroy(): void
    {
        $_SESSION = [];

        if (session_status() !== PHP_SESSION_ACTIVE) {
            return;
        }

        setcookie(self::NAME, '', [
            'expires' => 1,
            'path' => '/',
            'secure' => $this->secureCookie,
            'httponly' => true,
            'samesite' => 'Lax',
        ]);
        session_destroy();
    }

    public function flash(string $type, string $message): void
    {
        $flashes = $this->get(self::FLASHES);
        $flashes = is_array($flashes) ? $flashes : [];
        $flashes[] = ['type' => $type, 'message' => $message];
        $this->set(self::FLASHES, $flashes);
    }

    /** @return list<array{type: string, message: string}> */
    public function pullFlashes(): array
    {
        $stored = $this->get(self::FLASHES);
        $this->remove(self::FLASHES);

        $flashes = [];
        foreach (is_array($stored) ? $stored : [] as $flash) {
            if (is_array($flash) && is_string($flash['type'] ?? null) && is_string($flash['message'] ?? null)) {
                $flashes[] = ['type' => $flash['type'], 'message' => $flash['message']];
            }
        }

        return $flashes;
    }

    private function enforceLifetime(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $createdAt = $this->get(self::CREATED_AT);
        $lastSeenAt = $this->get(self::LAST_SEEN_AT);

        if (
            is_int($createdAt) && is_int($lastSeenAt)
            && ($now - $lastSeenAt > self::IDLE_TIMEOUT_SECONDS
                || $now - $createdAt > self::ABSOLUTE_LIFETIME_SECONDS)
        ) {
            $_SESSION = [];
            $this->regenerate();
            $createdAt = null;
        }

        $this->set(self::CREATED_AT, is_int($createdAt) ? $createdAt : $now);
        $this->set(self::LAST_SEEN_AT, $now);
    }
}
