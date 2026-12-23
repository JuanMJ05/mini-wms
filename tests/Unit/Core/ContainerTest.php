<?php

declare(strict_types=1);

namespace MiniWms\Tests\Unit\Core;

use MiniWms\Core\Container;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;

final class ContainerTest extends TestCase
{
    #[Test]
    public function buildsEachServiceOnce(): void
    {
        $container = new Container();
        $container->set(stdClass::class, static fn (): stdClass => new stdClass());

        self::assertSame($container->get(stdClass::class), $container->get(stdClass::class));
    }

    #[Test]
    public function passesItselfToTheFactory(): void
    {
        $container = new Container();
        $container->set(stdClass::class, static function (Container $c): stdClass {
            $service = new stdClass();
            $service->container = $c;

            return $service;
        });

        self::assertSame($container, $container->get(stdClass::class)->container);
    }

    #[Test]
    public function rejectsAnUnknownId(): void
    {
        $this->expectException(RuntimeException::class);

        (new Container())->get(stdClass::class);
    }
}
