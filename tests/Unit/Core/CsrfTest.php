<?php

declare(strict_types=1);

namespace MiniWms\Tests\Unit\Core;

use MiniWms\Core\Csrf;
use MiniWms\Core\Session;
use MiniWms\Tests\Support\FixedClock;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class CsrfTest extends TestCase
{
    private Session $session;

    private Csrf $csrf;

    protected function setUp(): void
    {
        $_SESSION = [];
        $this->session = new Session(new FixedClock(), false);
        $this->csrf = new Csrf($this->session);
    }

    #[Test]
    public function keepsOneTokenPerSession(): void
    {
        self::assertSame(64, strlen($this->csrf->token()));
        self::assertSame($this->csrf->token(), $this->csrf->token());
    }

    #[Test]
    public function acceptsOnlyTheSessionToken(): void
    {
        self::assertFalse($this->csrf->isValid(''));

        $token = $this->csrf->token();

        self::assertTrue($this->csrf->isValid($token));
        self::assertFalse($this->csrf->isValid('wrong'));
        self::assertFalse($this->csrf->isValid(null));
    }

    #[Test]
    public function rotatesWhenTheSessionIsRegenerated(): void
    {
        $old = $this->csrf->token();
        $this->session->regenerate();

        self::assertFalse($this->csrf->isValid($old));
        self::assertNotSame($old, $this->csrf->token());
    }
}
