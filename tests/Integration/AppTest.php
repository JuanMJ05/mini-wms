<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use Closure;
use MiniWms\Controller\DashboardController;
use MiniWms\Core\App;
use MiniWms\Core\Clock;
use MiniWms\Core\Config;
use MiniWms\Core\Container;
use MiniWms\Core\Csrf;
use MiniWms\Core\Database;
use MiniWms\Core\Logger;
use MiniWms\Core\Request;
use MiniWms\Core\Response;
use MiniWms\Core\Router;
use MiniWms\Enum\Access;
use MiniWms\Enum\Role;
use MiniWms\Repository\UserRepository;
use MiniWms\Service\AuthService;
use MiniWms\Tests\Support\FailingController;
use MiniWms\Tests\Support\FixedClock;
use PHPUnit\Framework\Attributes\Test;

final class AppTest extends DatabaseTestCase
{
    private const PASSWORD = 'test-password';

    private Container $container;

    private App $app;

    private string $logFile;

    protected function setUp(): void
    {
        parent::setUp();

        $_SESSION = [];

        /** @var Closure(Config): Container $buildContainer */
        $buildContainer = require $this->config->rootPath . '/config/container.php';
        /** @var Closure(Router): void $registerRoutes */
        $registerRoutes = require $this->config->rootPath . '/config/routes.php';

        $this->container = $buildContainer($this->config);
        $this->container->set(Clock::class, static fn (): Clock => new FixedClock());
        $db = $this->db;
        $this->container->set(Database::class, static fn (): Database => $db);

        $logFile = sys_get_temp_dir() . '/app-' . bin2hex(random_bytes(6)) . '.log';
        $this->logFile = $logFile;
        $this->container->set(Logger::class, static fn (): Logger => new Logger($logFile, new FixedClock()));
        $this->container->set(FailingController::class, static fn (): FailingController => new FailingController());

        $router = new Router();
        $registerRoutes($router);
        $router->get('/fail', [FailingController::class, 'fail'], Access::Public);
        $router->get('/missing', [FailingController::class, 'missing'], Access::Public);
        $router->get('/echo/{id:int}/{name}', [FailingController::class, 'echoParameters'], Access::Public);
        $router->get('/admin-only', [DashboardController::class, 'index'], Access::Admin);

        $this->app = new App($this->container, $router);
    }

    protected function tearDown(): void
    {
        if (is_file($this->logFile)) {
            unlink($this->logFile);
        }

        parent::tearDown();
    }

    #[Test]
    public function redirectsAGuestToTheLoginPage(): void
    {
        $response = $this->send('GET', '/');

        self::assertSame(303, $response->status);
        self::assertSame('/login', $response->headers['Location']);
    }

    #[Test]
    public function rejectsAPostWithoutAValidToken(): void
    {
        $this->container->get(Csrf::class)->token();

        self::assertSame(403, $this->send('POST', '/login')->status);

        $response = $this->send('POST', '/login', ['_csrf' => 'wrong']);
        self::assertSame(403, $response->status);
        self::assertStringContainsString('Invalid or expired form token', $response->body);
    }

    #[Test]
    public function answersUnknownPathsAndMethods(): void
    {
        self::assertSame(404, $this->send('GET', '/nope')->status);

        $response = $this->send('GET', '/logout');
        self::assertSame(405, $response->status);
        self::assertSame('POST', $response->headers['Allow']);
    }

    #[Test]
    public function answersAMissingRecordWithTheNotFoundPage(): void
    {
        $response = $this->send('GET', '/missing');

        self::assertSame(404, $response->status);
        self::assertStringContainsString('Page not found', $response->body);
        $this->assertSecurityHeaders($response);
        self::assertFileDoesNotExist($this->logFile);
    }

    #[Test]
    public function passesRouteParametersToTheController(): void
    {
        self::assertSame('{"id":42,"name":"a b"}', $this->send('GET', '/echo/42/a%20b')->body);
        self::assertSame(404, $this->send('GET', '/echo/abc/x')->status);
    }

    #[Test]
    public function restrictsAdminRoutes(): void
    {
        $this->signIn(Role::Clerk);
        self::assertSame(403, $this->send('GET', '/admin-only')->status);

        $_SESSION = [];
        $this->signIn(Role::Admin);
        self::assertSame(200, $this->send('GET', '/admin-only')->status);
    }

    #[Test]
    public function signsInThroughTheLoginForm(): void
    {
        self::assertSame(200, $this->send('GET', '/login')->status);

        $response = $this->signIn(Role::Clerk);
        self::assertSame(303, $response->status);
        self::assertSame('/', $response->headers['Location']);

        $dashboard = $this->send('GET', '/');
        self::assertSame(200, $dashboard->status);
    }

    #[Test]
    public function addsSecurityHeadersToPagesAndErrors(): void
    {
        foreach (['/login' => 200, '/nope' => 404] as $path => $status) {
            $response = $this->send('GET', $path);

            self::assertSame($status, $response->status);
            $this->assertSecurityHeaders($response);
        }
    }

    #[Test]
    public function hidesTheDetailsOfAnUnhandledException(): void
    {
        $response = $this->send('GET', '/fail');

        self::assertSame(500, $response->status);
        self::assertStringNotContainsString(FailingController::MESSAGE, $response->body);
        $this->assertSecurityHeaders($response);

        $log = (string) file_get_contents($this->logFile);
        self::assertStringContainsString(FailingController::MESSAGE, $log);
        self::assertMatchesRegularExpression('#"trace":\["[^"]+App\.php:\d+"#', $log);
    }

    private function assertSecurityHeaders(Response $response): void
    {
        self::assertStringContainsString("default-src 'self'", $response->headers['Content-Security-Policy']);
        self::assertSame('nosniff', $response->headers['X-Content-Type-Options']);
        self::assertSame('DENY', $response->headers['X-Frame-Options']);
        self::assertSame('same-origin', $response->headers['Referrer-Policy']);
        self::assertSame('no-store', $response->headers['Cache-Control']);
        self::assertArrayHasKey('Permissions-Policy', $response->headers);
    }

    private function signIn(Role $role): Response
    {
        $email = $role->value . '@example.com';
        $this->container->get(UserRepository::class)
            ->create($email, 'Test User', $role, AuthService::hashPassword(self::PASSWORD));

        return $this->send('POST', '/login', [
            '_csrf' => $this->container->get(Csrf::class)->token(),
            'email' => $email,
            'password' => self::PASSWORD,
        ]);
    }

    /** @param array<string, string> $post */
    private function send(string $method, string $path, array $post = []): Response
    {
        return $this->app->handle(new Request($method, $path, [], $post, ['REMOTE_ADDR' => '192.0.2.10']));
    }
}
