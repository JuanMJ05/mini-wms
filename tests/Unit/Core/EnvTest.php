<?php

declare(strict_types=1);

namespace MiniWms\Tests\Unit\Core;

use MiniWms\Core\Env;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class EnvTest extends TestCase
{
    private const KEYS = ['ENVT_PLAIN', 'ENVT_DOUBLE', 'ENVT_SINGLE', 'ENVT_EQUALS', 'ENVT_EXISTING', 'ENVT_EMPTY'];

    private string $file;

    protected function setUp(): void
    {
        $this->clear();
        $this->file = sys_get_temp_dir() . '/env-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        $this->clear();
        if (is_file($this->file)) {
            unlink($this->file);
        }
    }

    public function testParsesCommentsBlanksAndQuotes(): void
    {
        file_put_contents($this->file, implode("\n", [
            '# ENVT_PLAIN=commented',
            '',
            'ENVT_PLAIN = value ',
            'ENVT_DOUBLE="two words"',
            "ENVT_SINGLE='# not a comment'",
            'ENVT_EQUALS=a=b',
            'not a pair',
        ]));

        Env::load($this->file);

        self::assertSame('value', Env::get('ENVT_PLAIN'));
        self::assertSame('two words', Env::get('ENVT_DOUBLE'));
        self::assertSame('# not a comment', Env::get('ENVT_SINGLE'));
        self::assertSame('a=b', Env::get('ENVT_EQUALS'));
    }

    public function testDoesNotOverrideTheRealEnvironment(): void
    {
        putenv('ENVT_EXISTING=real');
        file_put_contents($this->file, 'ENVT_EXISTING=file');

        Env::load($this->file);

        self::assertSame('real', Env::get('ENVT_EXISTING'));
    }

    public function testMissingFileIsNotAnError(): void
    {
        Env::load($this->file);

        self::assertSame('fallback', Env::get('ENVT_PLAIN', 'fallback'));
    }

    public function testRequireNamesTheMissingKey(): void
    {
        putenv('ENVT_EMPTY=');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ENVT_EMPTY');

        Env::require('ENVT_EMPTY');
    }

    private function clear(): void
    {
        foreach (self::KEYS as $key) {
            putenv($key);
            unset($_ENV[$key]);
        }
    }
}
