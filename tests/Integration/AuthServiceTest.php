<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use MiniWms\Core\Session;
use MiniWms\Enum\LoginResult;
use MiniWms\Enum\Role;
use MiniWms\Repository\LoginAttemptRepository;
use MiniWms\Repository\UserRepository;
use MiniWms\Service\AuthService;
use MiniWms\Service\LoginThrottle;
use MiniWms\Tests\Support\FixedClock;
use PHPUnit\Framework\Attributes\Test;

final class AuthServiceTest extends DatabaseTestCase
{
    private const EMAIL = 'clerk@example.com';
    private const PASSWORD = 'test-password';
    private const IP = '192.0.2.10';

    private FixedClock $clock;

    private AuthService $auth;

    private int $userId;

    protected function setUp(): void
    {
        parent::setUp();

        $_SESSION = [];
        $this->clock = new FixedClock();
        $users = new UserRepository($this->db);
        $this->userId = $users->create(self::EMAIL, 'Clerk', Role::Clerk, AuthService::hashPassword(self::PASSWORD));
        $this->auth = new AuthService(
            $users,
            new LoginThrottle(new LoginAttemptRepository($this->db), $this->clock, $this->config->appKey),
            new Session($this->clock, false),
        );
    }

    #[Test]
    public function signsInWithValidCredentials(): void
    {
        self::assertSame(LoginResult::Success, $this->attempt());
        self::assertSame($this->userId, $_SESSION['user_id'] ?? null);
        self::assertSame($this->userId, $this->auth->currentUser()?->id);
    }

    #[Test]
    public function rejectsAWrongPassword(): void
    {
        self::assertSame(LoginResult::InvalidCredentials, $this->attempt('wrong'));
        self::assertArrayNotHasKey('user_id', $_SESSION);
    }

    #[Test]
    public function rejectsAnUnknownEmail(): void
    {
        $result = $this->auth->attempt('nobody@example.com', self::PASSWORD, self::IP);

        self::assertSame(LoginResult::InvalidCredentials, $result);
    }

    #[Test]
    public function rejectsAnInactiveUser(): void
    {
        $this->deactivateUser();

        self::assertSame(LoginResult::InvalidCredentials, $this->attempt());
    }

    #[Test]
    public function treatsADeactivatedUserAsLoggedOut(): void
    {
        $this->attempt();
        $this->deactivateUser();
        $this->auth->forgetCurrentUser();

        self::assertNull($this->auth->currentUser());
    }

    #[Test]
    public function blocksAnEmailAfterFiveFailures(): void
    {
        $this->failTimes(LoginThrottle::MAX_ATTEMPTS_PER_EMAIL);

        self::assertSame(LoginResult::Throttled, $this->attempt());
    }

    #[Test]
    public function unblocksOnceTheWindowHasPassed(): void
    {
        $this->failTimes(LoginThrottle::MAX_ATTEMPTS_PER_EMAIL);
        $this->clock->advance('+16 minutes');

        self::assertSame(LoginResult::Success, $this->attempt());
    }

    #[Test]
    public function aSuccessfulLoginClearsTheEmailCounter(): void
    {
        $this->failTimes(4);
        self::assertSame(LoginResult::Success, $this->attempt());
        $this->failTimes(4);

        self::assertSame(LoginResult::Success, $this->attempt());
    }

    #[Test]
    public function blocksAnIpAcrossDifferentEmails(): void
    {
        $this->failWithDifferentEmails(LoginThrottle::MAX_ATTEMPTS_PER_IP);

        self::assertSame(LoginResult::Throttled, $this->attempt());
    }

    #[Test]
    public function aSuccessfulLoginDoesNotResetTheIpCounter(): void
    {
        $this->failWithDifferentEmails(LoginThrottle::MAX_ATTEMPTS_PER_IP - 1);
        self::assertSame(LoginResult::Success, $this->attempt());

        // The success did not count, so one more failure fits under the limit.
        self::assertSame(LoginResult::InvalidCredentials, $this->attempt('wrong'));
        self::assertSame(LoginResult::Throttled, $this->attempt());
    }

    #[Test]
    public function rejectsAnAddressThatOnlyMatchesThroughTheCollation(): void
    {
        $accented = "cl\u{E9}rk@example.com";
        self::assertNotNull((new UserRepository($this->db))->findByEmail($accented));

        $result = $this->auth->attempt($accented, self::PASSWORD, self::IP);

        self::assertSame(LoginResult::InvalidCredentials, $result);
        self::assertArrayNotHasKey('user_id', $_SESSION);
    }

    #[Test]
    public function logoutClearsTheSession(): void
    {
        $this->attempt();

        $this->auth->logout();

        self::assertSame([], $_SESSION);
        self::assertNull($this->auth->currentUser());
    }

    private function failWithDifferentEmails(int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->auth->attempt("nobody{$i}@example.com", 'wrong', self::IP);
        }
    }

    private function attempt(string $password = self::PASSWORD): LoginResult
    {
        return $this->auth->attempt(self::EMAIL, $password, self::IP);
    }

    private function failTimes(int $times): void
    {
        for ($i = 0; $i < $times; $i++) {
            $this->attempt('wrong');
        }
    }

    private function deactivateUser(): void
    {
        $this->db->execute('UPDATE users SET is_active = 0 WHERE id = ?', [$this->userId]);
    }
}
