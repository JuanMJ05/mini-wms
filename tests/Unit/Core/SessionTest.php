<?php

declare(strict_types=1);

namespace MiniWms\Tests\Unit\Core;

use MiniWms\Core\Session;
use MiniWms\Tests\Support\FixedClock;
use PHPUnit\Framework\TestCase;

/** No native session is started in CLI, so start() only applies the lifetime rules to $_SESSION. */
final class SessionTest extends TestCase
{
    private FixedClock $clock;

    private Session $session;

    protected function setUp(): void
    {
        $_SESSION = [];
        $this->clock = new FixedClock();
        $this->session = new Session($this->clock, false);
        $this->session->start();
        $this->session->set('user_id', 1);
    }

    protected function tearDown(): void
    {
        $_SESSION = [];
    }

    public function testIdleTimeoutClearsTheData(): void
    {
        $this->requestAfter('+31 minutes');

        self::assertNull($this->session->get('user_id'));
    }

    public function testActivityExtendsTheIdleTimeout(): void
    {
        $this->requestAfter('+29 minutes');
        $this->requestAfter('+29 minutes');

        self::assertSame(1, $this->session->get('user_id'));
    }

    public function testAbsoluteLifetimeClearsTheDataDespiteActivity(): void
    {
        // 16 requests, 29 minutes apart, stay within 8 hours.
        for ($i = 0; $i < 16; $i++) {
            $this->requestAfter('+29 minutes');
        }
        self::assertSame(1, $this->session->get('user_id'));

        $this->requestAfter('+29 minutes');

        self::assertNull($this->session->get('user_id'));
    }

    public function testFlashesAreReturnedOnce(): void
    {
        $this->session->flash('success', 'Saved.');

        self::assertSame([['type' => 'success', 'message' => 'Saved.']], $this->session->pullFlashes());
        self::assertSame([], $this->session->pullFlashes());
    }

    private function requestAfter(string $delay): void
    {
        $this->clock->advance($delay);
        $this->session->start();
    }
}
