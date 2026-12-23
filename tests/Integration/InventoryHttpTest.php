<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use Closure;
use ErrorException;
use MiniWms\Core\App;
use MiniWms\Core\Clock;
use MiniWms\Core\Config;
use MiniWms\Core\Container;
use MiniWms\Core\Csrf;
use MiniWms\Core\Database;
use MiniWms\Core\Request;
use MiniWms\Core\Response;
use MiniWms\Core\Router;
use MiniWms\Dto\LocationInput;
use MiniWms\Dto\ProductInput;
use MiniWms\Enum\Role;
use MiniWms\Repository\UserRepository;
use MiniWms\Service\AuthService;
use MiniWms\Service\LocationService;
use MiniWms\Service\ProductService;
use MiniWms\Service\StockService;
use MiniWms\Tests\Support\FixedClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

final class InventoryHttpTest extends DatabaseTestCase
{
    private const PASSWORD = 'test-password';

    private Container $container;

    private App $app;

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

        $router = new Router();
        $registerRoutes($router);
        $this->app = new App($this->container, $router);

        // A notice in a template becomes an exception, so the page fails with a 500.
        set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
            if ((error_reporting() & $severity) === 0) {
                return false;
            }

            throw new ErrorException($message, 0, $severity, $file, $line);
        });
    }

    protected function tearDown(): void
    {
        restore_error_handler();

        parent::tearDown();
    }

    #[Test]
    public function asksToTryAgainWhenAStockActionCannotGetItsLock(): void
    {
        $product = $this->container->get(ProductService::class)
            ->create(new ProductInput('BUSY-1', '', 'Busy', '1.00', '0'));
        $from = $this->container->get(LocationService::class)->create(new LocationInput('B-01', ''));
        $to = $this->container->get(LocationService::class)->create(new LocationInput('B-02', ''));
        $this->container->get(StockService::class)->receive($product, $from, 5, null);
        $this->signIn(Role::Admin);
        $location = (string) $from;
        $actions = [
            'receive' => ['location_id' => $location, 'quantity' => '1'],
            'transfer' => ['from_location_id' => $location, 'to_location_id' => (string) $to, 'quantity' => '1'],
            'adjust' => ['location_id' => $location, 'delta' => '1', 'reason' => 'count'],
        ];

        foreach ($actions as $action => $form) {
            $holder = $this->holding('SELECT * FROM stock FOR UPDATE');
            $response = $this->withoutLockWait(
                fn (): Response => $this->post('/inventory/' . $action, ['product_code' => 'BUSY-1', ...$form]),
            );
            $holder->connection()->rollback();

            self::assertSame(409, $response->status, $action);
            self::assertStringContainsString('Please try again.', $response->body, $action);
        }
    }

    #[Test]
    public function keepsAdminActionsAwayFromClerks(): void
    {
        $this->signIn(Role::Clerk);

        self::assertSame(403, $this->post('/products', $this->productForm())->status);
        self::assertSame(403, $this->get('/inventory/adjust')->status);
        self::assertStringNotContainsString('href="/products/new"', $this->get('/products')->body);
    }

    /**
     * The catalogue and stock admin routes. The names in braces are filled in by the test.
     *
     * @return iterable<string, array{string, string, array<string, string>}>
     */
    public static function adminRoutes(): iterable
    {
        $product = ['sku' => 'NEW-1', 'name' => 'New', 'unit_price' => '1.00'];
        $location = ['code' => 'Z-09', 'description' => ''];
        $adjustment = ['product_code' => 'MUG-1', 'location_id' => '{location}', 'delta' => '2', 'reason' => 'count'];
        $routes = [
            ['GET', '/products/new', []],
            ['POST', '/products', $product],
            ['GET', '/products/{product}/edit', []],
            ['POST', '/products/{product}', $product],
            ['POST', '/products/{product}/archive', []],
            ['POST', '/products/{archived}/restore', []],
            ['POST', '/products/{product}/delete', []],
            ['GET', '/locations/new', []],
            ['POST', '/locations', $location],
            ['GET', '/locations/{location}/edit', []],
            ['POST', '/locations/{location}', $location],
            ['POST', '/locations/{location}/deactivate', []],
            ['POST', '/locations/{inactive}/activate', []],
            ['GET', '/inventory/adjust', []],
            ['POST', '/inventory/adjust', $adjustment],
        ];

        foreach ($routes as [$method, $path, $post]) {
            yield $method . ' ' . $path => [$method, $path, $post];
        }
    }

    /** @param array<string, string> $post */
    #[Test]
    #[DataProvider('adminRoutes')]
    public function refusesAClerkOnAdminRoutes(string $method, string $path, array $post): void
    {
        [$productId, $locationId, $inactiveId] = $this->createProductAndLocations();
        $products = $this->container->get(ProductService::class);
        $archivedId = $products->create(new ProductInput('OLD-1', '', 'Old', '1.00', '0'));
        $products->archive($archivedId);
        $this->container->get(LocationService::class)->deactivate($inactiveId);

        $ids = [
            '{product}' => (string) $productId,
            '{archived}' => (string) $archivedId,
            '{location}' => (string) $locationId,
            '{inactive}' => (string) $inactiveId,
        ];
        $path = strtr($path, $ids);
        $post = array_map(static fn (string $value): string => strtr($value, $ids), $post);
        $request = fn (): Response => $method === 'GET' ? $this->get($path) : $this->post($path, $post);

        $this->signIn(Role::Clerk);
        $before = $this->contents();
        self::assertSame(403, $request()->status);
        self::assertSame($before, $this->contents());

        // The same request works for an admin, so the refusal above is about the role.
        $_SESSION = [];
        $this->signIn(Role::Admin);
        self::assertSame($method === 'GET' ? 200 : 303, $request()->status);
        if ($method === 'POST') {
            self::assertNotSame($before, $this->contents());
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function signedInRoutes(): iterable
    {
        $routes = [
            ['GET', '/'],
            ['GET', '/products'],
            ['GET', '/products/{product}'],
            ['GET', '/locations'],
            ['GET', '/locations/{location}'],
            ['GET', '/inventory'],
            ['GET', '/inventory/movements'],
            ['GET', '/inventory/receive'],
            ['POST', '/inventory/receive'],
            ['GET', '/inventory/transfer'],
            ['POST', '/inventory/transfer'],
            ['POST', '/logout'],
        ];

        foreach ($routes as [$method, $path]) {
            yield $method . ' ' . $path => [$method, $path];
        }
    }

    #[Test]
    #[DataProvider('signedInRoutes')]
    public function allowsAClerkOnTheOtherRoutes(string $method, string $path): void
    {
        [$productId, $locationId] = $this->createProductAndLocations();
        $path = strtr($path, ['{product}' => (string) $productId, '{location}' => (string) $locationId]);
        $this->signIn(Role::Clerk);

        $response = $method === 'GET' ? $this->get($path) : $this->post($path);

        self::assertNotSame(403, $response->status);
        self::assertLessThan(500, $response->status);
    }

    #[Test]
    public function offersInactiveLocationsOnlyForAdjustments(): void
    {
        [, , $inactiveId] = $this->createProductAndLocations();
        $this->container->get(LocationService::class)->deactivate($inactiveId);
        $this->signIn(Role::Admin);

        self::assertStringContainsString('A-01-02 (inactive)', $this->get('/inventory/adjust')->body);
        self::assertStringNotContainsString('A-01-02', $this->get('/inventory/receive')->body);
        self::assertStringNotContainsString('A-01-02', $this->get('/inventory/transfer')->body);
    }

    #[Test]
    public function pagesPastASkuOfZero(): void
    {
        $products = $this->container->get(ProductService::class);
        // Dashes sort before digits, so "0" is the last product of the first page.
        for ($i = 1; $i < ProductService::PAGE_SIZE; $i++) {
            $products->create(new ProductInput(sprintf('-%02d', $i), '', 'Dash', '1.00', '0'));
        }
        $products->create(new ProductInput('0', '', 'Zero', '1.00', '0'));
        $products->create(new ProductInput('Z-NEXT', '', 'Next', '1.00', '0'));
        $this->signIn(Role::Clerk);

        foreach (['/products', '/inventory'] as $path) {
            self::assertStringContainsString('href="' . $path . '?after=0"', $this->get($path)->body);
            $second = $this->get($path, ['after' => '0'])->body;
            self::assertStringContainsString('Z-NEXT', $second);
            self::assertStringNotContainsString('-01', $second);
        }
    }

    #[Test]
    public function saysWhenANumberIsTooLarge(): void
    {
        $this->createProductAndLocations();
        $this->signIn(Role::Admin);

        $received = $this->post('/inventory/receive', ['product_code' => 'MUG-1', 'quantity' => '10000000000']);
        $adjusted = $this->post('/inventory/adjust', ['product_code' => 'MUG-1', 'delta' => '-10000000000']);

        self::assertStringContainsString('That number is too large.', $received->body);
        self::assertStringContainsString('That number is too large.', $adjusted->body);
    }

    #[Test]
    public function namesANewLocationAsStored(): void
    {
        $this->signIn(Role::Admin);

        $response = $this->post('/locations', ['code' => 'c-01', 'description' => '']);

        $page = $this->get($response->headers['Location']);
        self::assertStringContainsString('Location C-01 was created.', $page->body);
    }

    #[Test]
    public function createsAProductThroughTheForm(): void
    {
        $this->signIn(Role::Admin);

        $response = $this->post('/products', $this->productForm());

        self::assertSame(303, $response->status);
        self::assertStringContainsString('MUG-1', $this->get('/products')->body);
    }

    #[Test]
    public function showsTheErrorsOfAnInvalidProduct(): void
    {
        $this->signIn(Role::Admin);

        $response = $this->post('/products', [...$this->productForm(), 'sku' => '', 'unit_price' => 'abc']);

        self::assertSame(422, $response->status);
        self::assertStringContainsString('id="sku-error"', $response->body);
        self::assertStringContainsString('id="unit_price-error"', $response->body);
        self::assertStringContainsString('value="abc"', $response->body);
    }

    #[Test]
    public function answersANonNumericIdWithNotFound(): void
    {
        $this->signIn(Role::Admin);

        self::assertSame(404, $this->get('/products/abc')->status);
        self::assertSame(404, $this->get('/locations/abc')->status);
    }

    #[Test]
    public function receivesStockThroughTheForm(): void
    {
        [$productId, $fromId] = $this->createProductAndLocations();
        $this->signIn(Role::Clerk);

        $response = $this->post('/inventory/receive', [
            'product_code' => 'MUG-1',
            'location_id' => (string) $fromId,
            'quantity' => '7',
        ]);

        self::assertSame(303, $response->status);
        self::assertSame('/products/' . $productId, $response->headers['Location']);

        $page = $this->get('/products/' . $productId);
        self::assertSame(200, $page->status);
        self::assertStringContainsString('data-total="on-hand">7<', $page->body);
        self::assertStringContainsString('Received 7 of MUG-1', $page->body);
    }

    #[Test]
    public function rejectsAnUnknownCodeAndAFractionalQuantity(): void
    {
        [, $fromId] = $this->createProductAndLocations();
        $this->signIn(Role::Clerk);

        $response = $this->post('/inventory/receive', [
            'product_code' => 'NOPE',
            'location_id' => (string) $fromId,
            'quantity' => '1.5',
        ]);

        self::assertSame(422, $response->status);
        self::assertStringContainsString('id="product_code-error"', $response->body);
        self::assertStringContainsString('id="quantity-error"', $response->body);
    }

    #[Test]
    public function refusesToTransferMoreThanIsAvailable(): void
    {
        [$productId, $fromId, $toId] = $this->createProductAndLocations();
        $stock = $this->container->get(StockService::class);
        $stock->receive($productId, $fromId, 3, null);
        $this->signIn(Role::Clerk);

        $response = $this->post('/inventory/transfer', [
            'product_code' => 'MUG-1',
            'from_location_id' => (string) $fromId,
            'to_location_id' => (string) $toId,
            'quantity' => '4',
        ]);

        self::assertSame(422, $response->status);
        self::assertStringContainsString('alert alert--error', $response->body);

        $levels = $stock->levelsForProduct($productId);
        self::assertSame(3, array_sum(array_map(static fn ($level): int => $level->onHand, $levels)));
        self::assertCount(1, $stock->movements($productId, null, null, null, null)->items);
    }

    #[Test]
    public function keepsAProductWithStockHistory(): void
    {
        [$productId, $fromId] = $this->createProductAndLocations();
        $this->container->get(StockService::class)->receive($productId, $fromId, 1, null);
        $this->signIn(Role::Admin);

        $response = $this->post('/products/' . $productId . '/delete');

        self::assertSame(303, $response->status);
        self::assertSame('/products/' . $productId, $response->headers['Location']);
        self::assertStringContainsString('alert alert--error', $this->get('/products/' . $productId)->body);
    }

    #[Test]
    public function refusesAPostWithoutAToken(): void
    {
        $this->signIn(Role::Admin);

        $response = $this->send('POST', '/products', $this->productForm());

        self::assertSame(403, $response->status);
        self::assertSame(0, $this->container->get(ProductService::class)->countActive());
    }

    #[Test]
    public function rendersEveryPageForBothRoles(): void
    {
        [$productId, $fromId, $toId] = $this->createProductAndLocations();
        $stock = $this->container->get(StockService::class);
        $stock->receive($productId, $fromId, 9, null, 'Opening stock');
        $stock->transfer($productId, $fromId, $toId, 2, null);

        $shared = [
            '/', '/products', '/products/' . $productId, '/locations', '/locations/' . $toId,
            '/inventory', '/inventory/movements', '/inventory/receive', '/inventory/transfer',
        ];
        $adminOnly = [
            '/products/new', '/products/' . $productId . '/edit', '/locations/new',
            '/locations/' . $fromId . '/edit', '/inventory/adjust',
        ];

        foreach ([Role::Clerk, Role::Admin] as $role) {
            $_SESSION = [];
            $this->signIn($role);

            foreach ($shared as $path) {
                self::assertSame(200, $this->get($path)->status, $role->value . ' ' . $path);
            }
            foreach ($adminOnly as $path) {
                $expected = $role === Role::Admin ? 200 : 403;
                self::assertSame($expected, $this->get($path)->status, $role->value . ' ' . $path);
            }
        }

        $filtered = $this->get('/inventory/movements', ['product' => 'NOPE', 'type' => 'pick']);
        self::assertSame(200, $filtered->status);
        self::assertStringContainsString('No movements to show.', $filtered->body);
        self::assertSame(200, $this->get('/inventory', ['q' => 'mug', 'low' => '1'])->status);
    }

    #[Test]
    public function rendersTheOverviewPagesWithAnEmptyDatabase(): void
    {
        foreach ([Role::Clerk, Role::Admin] as $role) {
            $_SESSION = [];
            $this->signIn($role);

            $dashboard = $this->get('/');
            self::assertSame(200, $dashboard->status);
            self::assertStringContainsString('No movements yet.', $dashboard->body);
            self::assertStringContainsString('No location holds stock yet.', $dashboard->body);
            self::assertSame(200, $this->get('/locations')->status);
        }

        $productId = $this->container->get(ProductService::class)
            ->create(new ProductInput('MUG-1', '', 'Mug', '1.00', '0'));
        $page = $this->get('/products/' . $productId);
        self::assertSame(200, $page->status);
        self::assertStringContainsString('No stock at the end of any of the last 30 days.', $page->body);
    }

    #[Test]
    public function drawsTheChartsAndTheMapWithData(): void
    {
        [$productId, $fromId, $toId] = $this->createProductAndLocations();
        $stock = $this->container->get(StockService::class);
        $stock->receive($productId, $fromId, 9, null);
        $stock->transfer($productId, $fromId, $toId, 2, null);
        $stock->adjust($productId, $toId, -1, 'broken', null);

        foreach ([Role::Clerk, Role::Admin] as $role) {
            $_SESSION = [];
            $this->signIn($role);

            $dashboard = $this->get('/')->body;
            // Transfers are not activity: 9 came in and 1 went out.
            self::assertStringContainsString('</span> In 9</span>', $dashboard);
            self::assertStringContainsString('</span> Out 1</span>', $dashboard);
            self::assertSame(
                ['Active products' => '1', 'Active locations' => '2', 'Units on hand' => '8',
                    'Low stock products' => '0'],
                $this->statTiles($dashboard),
            );
            self::assertStringContainsString('chart__bar--in', $dashboard);
            self::assertStringContainsString('<time datetime="2026-01-15T12:00:00+00:00" data-relative>', $dashboard);
            $map = $this->get('/locations')->body;
            self::assertStringContainsString('Aisle A', $map);
            self::assertMatchesRegularExpression('/>A-01-01<\/span>\s*<span class="bin__units">\s*7 units\s/', $map);
            self::assertMatchesRegularExpression('/>A-01-02<\/span>\s*<span class="bin__units">\s*1 unit\s/', $map);
            $product = $this->get('/products/' . $productId)->body;
            self::assertStringContainsString('distribution__bar', $product);
            self::assertStringContainsString('data-total="on-hand">8<', $product);
            self::assertStringContainsString('7 (88%)', $product);
            self::assertStringContainsString('1 (12%)', $product);
            self::assertStringContainsString('Now 8.', $product);
            self::assertStringContainsString('chart__line', $product);
            self::assertStringContainsString('aria-label="Breadcrumb"', $product);
        }
    }

    /** @return array<string, string> value by label of the figures at the top of the dashboard */
    private function statTiles(string $body): array
    {
        preg_match_all('/stat__label">([^<]+)<\/span>\s*<span class="stat__value">([^<]+)</', $body, $matches);

        return array_combine($matches[1], $matches[2]);
    }

    /** @return list<list<array<string, mixed>>> everything an admin request could change */
    private function contents(): array
    {
        return array_map(
            fn (string $table): array => $this->db->fetchAll('SELECT * FROM ' . $table . ' ORDER BY 1, 2'),
            ['products', 'locations', 'stock', 'stock_movements'],
        );
    }

    /** @return array<string, string> */
    private function productForm(): array
    {
        return [
            'sku' => 'MUG-1',
            'barcode' => '',
            'name' => 'Ceramic mug',
            'unit_price' => '6.50',
            'low_stock_threshold' => '5',
        ];
    }

    /** @return array{int, int, int} product, first location, second location */
    private function createProductAndLocations(): array
    {
        $locations = $this->container->get(LocationService::class);

        return [
            $this->container->get(ProductService::class)
                ->create(new ProductInput('MUG-1', '', 'Ceramic mug', '6.50', '5')),
            $locations->create(new LocationInput('A-01-01', '')),
            $locations->create(new LocationInput('A-01-02', '')),
        ];
    }

    private function signIn(Role $role): void
    {
        $email = $role->value . '@example.com';
        $users = $this->container->get(UserRepository::class);
        if ($users->findByEmail($email) === null) {
            $users->create($email, 'Test User', $role, AuthService::hashPassword(self::PASSWORD));
        }

        $response = $this->post('/login', ['email' => $email, 'password' => self::PASSWORD]);
        self::assertSame(303, $response->status);
    }

    /** @param array<string, string> $query */
    private function get(string $path, array $query = []): Response
    {
        return $this->send('GET', $path, [], $query);
    }

    /** @param array<string, string> $post sent with a valid token */
    private function post(string $path, array $post = []): Response
    {
        return $this->send('POST', $path, [...$post, '_csrf' => $this->container->get(Csrf::class)->token()]);
    }

    /**
     * @param array<string, string> $post
     * @param array<string, string> $query
     */
    private function send(string $method, string $path, array $post = [], array $query = []): Response
    {
        return $this->app->handle(new Request($method, $path, $query, $post, ['REMOTE_ADDR' => '192.0.2.10']));
    }
}
