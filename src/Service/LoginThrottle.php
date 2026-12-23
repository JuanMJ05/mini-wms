<?php

declare(strict_types=1);

namespace MiniWms\Service;

use DateInterval;
use DateTimeImmutable;
use MiniWms\Core\Clock;
use MiniWms\Repository\LoginAttemptRepository;

final class LoginThrottle
{
    public const MAX_ATTEMPTS_PER_EMAIL = 5;
    public const MAX_ATTEMPTS_PER_IP = 20;
    public const WINDOW_MINUTES = 15;

    public function __construct(
        private readonly LoginAttemptRepository $attempts,
        private readonly Clock $clock,
        #[\SensitiveParameter]
        private readonly string $appKey,
    ) {
    }

    /**
     * Records the attempt before it is checked, so parallel requests cannot all pass the check.
     *
     * @return int Id of the row that counts against the IP address.
     */
    public function register(string $ip, string $email): int
    {
        $now = $this->clock->now();
        $this->attempts->purgeOlderThan($this->windowStart());
        $this->attempts->record($this->emailKey($email), $now);

        return $this->attempts->record($this->ipKey($ip), $now);
    }

    /** Call after register(): the counts include the current attempt. */
    public function isExceeded(string $ip, string $email): bool
    {
        $since = $this->windowStart();

        return $this->attempts->countSince($this->emailKey($email), $since) > self::MAX_ATTEMPTS_PER_EMAIL
            || $this->attempts->countSince($this->ipKey($ip), $since) > self::MAX_ATTEMPTS_PER_IP;
    }

    /**
     * Only this attempt is removed from the IP counter: otherwise one valid account could reset
     * the per-IP limit.
     */
    public function recordSuccess(string $email, int $ipAttemptId): void
    {
        $this->attempts->clear($this->emailKey($email));
        $this->attempts->delete($ipAttemptId);
    }

    private function windowStart(): DateTimeImmutable
    {
        return $this->clock->now()->sub(new DateInterval('PT' . self::WINDOW_MINUTES . 'M'));
    }

    private function emailKey(string $email): string
    {
        return hash_hmac('sha256', 'email:' . strtolower($email), $this->appKey);
    }

    private function ipKey(string $ip): string
    {
        return hash_hmac('sha256', 'ip:' . $ip, $this->appKey);
    }
}
