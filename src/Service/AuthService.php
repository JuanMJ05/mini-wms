<?php

declare(strict_types=1);

namespace MiniWms\Service;

use MiniWms\Core\Session;
use MiniWms\Dto\User;
use MiniWms\Enum\LoginResult;
use MiniWms\Repository\UserRepository;

final class AuthService
{
    private const USER_ID = 'user_id';

    /** Hash of a discarded random string, with the same cost as real hashes on PHP 8.3. */
    private const DUMMY_HASH = '$2y$10$jbBp.RAejLoya/7Mm/JZle7prBEyyMqlIqXPZ.j6tuEgYHy3w3Szq';

    private ?User $currentUser = null;

    private bool $resolved = false;

    public function __construct(
        private readonly UserRepository $users,
        private readonly LoginThrottle $throttle,
        private readonly Session $session,
    ) {
    }

    public static function hashPassword(#[\SensitiveParameter] string $password): string
    {
        return password_hash($password, PASSWORD_DEFAULT);
    }

    public function attempt(string $email, #[\SensitiveParameter] string $password, string $ip): LoginResult
    {
        $ipAttemptId = $this->throttle->register($ip, $email);
        // Attempts made while locked are recorded too, so they extend the lock.
        if ($this->throttle->isExceeded($ip, $email)) {
            return LoginResult::Throttled;
        }

        $user = $this->users->findByEmail($email);
        // The column collation also matches accented variants, which would each get
        // their own throttle counter. Only accept the address as stored (any case).
        if ($user !== null && (strtolower($user->email) !== strtolower($email) || !$user->isActive)) {
            $user = null;
        }

        // Always verify something, so response time does not reveal which emails exist.
        $valid = password_verify($password, $user->passwordHash ?? self::DUMMY_HASH);

        if ($user === null || !$valid) {
            return LoginResult::InvalidCredentials;
        }

        $this->session->regenerate();
        $this->session->set(self::USER_ID, $user->id);
        $this->throttle->recordSuccess($email, $ipAttemptId);

        if (password_needs_rehash($user->passwordHash, PASSWORD_DEFAULT)) {
            $this->users->updatePasswordHash($user->id, self::hashPassword($password));
        }

        $this->forgetCurrentUser();

        return LoginResult::Success;
    }

    public function logout(): void
    {
        $this->session->destroy();
        $this->forgetCurrentUser();
    }

    /** Looked up once per request; deactivated or deleted users count as logged out. */
    public function currentUser(): ?User
    {
        if ($this->resolved) {
            return $this->currentUser;
        }

        $id = $this->session->get(self::USER_ID);
        $user = is_int($id) ? $this->users->findById($id) : null;
        if ($user !== null && !$user->isActive) {
            $user = null;
        }
        if ($user === null) {
            $this->session->remove(self::USER_ID);
        }

        $this->resolved = true;

        return $this->currentUser = $user;
    }

    public function forgetCurrentUser(): void
    {
        $this->resolved = false;
        $this->currentUser = null;
    }
}
