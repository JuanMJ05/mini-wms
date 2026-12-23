<?php

declare(strict_types=1);

namespace MiniWms\Tests\Unit\Core;

use MiniWms\Controller\DashboardController;
use MiniWms\Core\Request;
use MiniWms\Core\Router;
use MiniWms\Enum\Access;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class RouterTest extends TestCase
{
    private Router $router;

    protected function setUp(): void
    {
        $this->router = new Router();
        $this->router->get('/', [DashboardController::class, 'index']);
        $this->router->get('/items/{id}', [DashboardController::class, 'index']);
        $this->router->post('/items/{id}', [DashboardController::class, 'index'], Access::Admin);
    }

    #[Test]
    public function matchesAStaticRouteWithDefaultAccess(): void
    {
        $match = $this->router->match('GET', '/');

        self::assertNotNull($match->route);
        self::assertSame(Access::Authenticated, $match->route->access);
        self::assertSame([], $match->params);
    }

    #[Test]
    public function extractsNamedParameters(): void
    {
        $match = $this->router->match('POST', '/items/42');

        self::assertNotNull($match->route);
        self::assertSame(Access::Admin, $match->route->access);
        self::assertSame(['id' => '42'], $match->params);
    }

    #[Test]
    public function passesIntPlaceholdersAsIntegers(): void
    {
        $this->router->get('/products/{id:int}/bins/{code}', [DashboardController::class, 'index']);

        $match = $this->router->match('GET', '/products/007/bins/A%2001');

        self::assertSame(['id' => 7, 'code' => 'A 01'], $match->params);
    }

    #[Test]
    public function doesNotMatchAnIntPlaceholderWithAnythingButDigits(): void
    {
        $this->router->get('/products/{id:int}', [DashboardController::class, 'index']);

        foreach (['abc', '1a', '-1', '1.5', str_repeat('9', 19)] as $segment) {
            $match = $this->router->match('GET', '/products/' . $segment);

            self::assertNull($match->route, $segment);
            self::assertSame([], $match->allowedMethods, $segment);
        }
    }

    #[Test]
    public function reportsAnUnknownPathAsNotFound(): void
    {
        $match = $this->router->match('GET', '/items/42/edit');

        self::assertNull($match->route);
        self::assertSame([], $match->allowedMethods);
    }

    #[Test]
    public function listsAllowedMethodsForAKnownPath(): void
    {
        $match = $this->router->match('DELETE', '/items/42');

        self::assertNull($match->route);
        self::assertSame(['GET', 'POST'], $match->allowedMethods);
    }

    #[Test]
    public function answersHeadWithTheGetRoute(): void
    {
        $match = $this->router->match('HEAD', '/');

        self::assertNotNull($match->route);
        self::assertSame('GET', $match->route->method);
    }

    #[Test]
    public function requestPathsLoseTheirTrailingSlash(): void
    {
        self::assertSame('/items/42', (new Request('GET', '/items/42/'))->path);
        self::assertSame('/', (new Request('GET', '/'))->path);
    }
}
