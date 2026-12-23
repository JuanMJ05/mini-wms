<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use Closure;
use ErrorException;
use MiniWms\Carrier\CarrierInterface;
use MiniWms\Carrier\FakeCarrier;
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
use MiniWms\Dto\CustomerInput;
use MiniWms\Dto\LocationInput;
use MiniWms\Dto\OrderInput;
use MiniWms\Dto\OrderLineInput;
use MiniWms\Dto\ProductInput;
use MiniWms\Enum\OrderStatus;
use MiniWms\Enum\Role;
use MiniWms\Repository\CarrierParcelRepository;
use MiniWms\Repository\UserRepository;
use MiniWms\Service\AuthService;
use MiniWms\Service\CustomerService;
use MiniWms\Service\LocationService;
use MiniWms\Service\OrderService;
use MiniWms\Service\ProductService;
use MiniWms\Service\ShipmentService;
use MiniWms\Service\StockService;
use MiniWms\Service\WebhookService;
use MiniWms\Tests\Support\FixedClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/** Customers, orders, shipments and webhook events through HTTP. */
final class SalesHttpTest extends DatabaseTestCase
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
        $logFile = sys_get_temp_dir() . '/sales-' . bin2hex(random_bytes(6)) . '.log';
        $this->logFile = $logFile;
        $this->container->set(Logger::class, static fn (): Logger => new Logger($logFile, new FixedClock()));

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
        if (is_file($this->logFile)) {
            unlink($this->logFile);
        }

        parent::tearDown();
    }

    #[Test]
    public function rendersEveryPageForBothRolesWithTheRightNumbers(): void
    {
        [$customerId, $productId] = $this->createCustomerAndStock(10);
        $reserved = $this->order($customerId, 3);
        $onHold = $this->order($customerId, 50);

        $pages = [
            '/', '/customers', '/customers/new', '/customers/' . $customerId,
            '/customers/' . $customerId . '/edit', '/orders', '/orders/new', '/orders/new?customer_id=' . $customerId,
            '/orders/' . $reserved, '/orders/' . $onHold,
        ];
        foreach ([Role::Clerk, Role::Admin] as $role) {
            $_SESSION = [];
            $this->signIn($role);
            foreach ($pages as $path) {
                [$path, $query] = [...explode('?', $path), ''];
                parse_str($query, $params);
                /** @var array<string, string> $params */
                self::assertSame(200, $this->get($path, $params)->status, $role->value . ' ' . $path);
            }

            $dashboard = $this->get('/')->body;
            self::assertSame(
                ['new' => '0', 'on_hold' => '1', 'reserved' => '1', 'picked' => '0', 'shipped' => '0'],
                $this->pipeline($dashboard),
            );
            self::assertSame($role === Role::Admin, str_contains($dashboard, 'href="/webhooks"'));

            $list = $this->get('/orders')->body;
            self::assertMatchesRegularExpression('/All <span class="tabs__count">2</', $list);
            self::assertStringContainsString('>19.50</td>', $list);
            $filtered = $this->get('/orders', ['status' => 'on_hold'])->body;
            self::assertStringContainsString('href="/orders/' . $onHold . '"', $filtered);
            self::assertStringNotContainsString('href="/orders/' . $reserved . '"', $filtered);

            $order = $this->get('/orders/' . $reserved)->body;
            self::assertStringContainsString('data-total="order">19.50<', $order);
            self::assertMatchesRegularExpression('/A-01-01<\/a>\s*x 3\s/', $order);
            self::assertStringContainsString('Mark as picked', $order);
            self::assertStringContainsString('Reserve stock', $this->get('/orders/' . $onHold)->body);
            $customer = $this->get('/customers/' . $customerId)->body;
            self::assertStringContainsString('href="/orders/' . $onHold . '"', $customer);
            self::assertSame($role === Role::Admin, str_contains($customer, '/delete"'));
        }

        $_SESSION = [];
        $this->signIn(Role::Admin);
        self::assertSame(200, $this->get('/webhooks')->status);
        self::assertGreaterThan(0, $productId);
    }

    #[Test]
    public function createsAndEditsACustomer(): void
    {
        $this->signIn(Role::Clerk);

        $response = $this->post('/customers', $this->customerForm());

        self::assertSame(303, $response->status);
        $path = $response->headers['Location'];
        $page = $this->get($path)->body;
        self::assertStringContainsString('Customer Sample Studio was created.', $page);
        self::assertStringContainsString('1 Example Street', $page);

        self::assertSame(303, $this->post($path, [...$this->customerForm(), 'city' => 'Sampleton'])->status);
        self::assertStringContainsString('Sampleton', $this->get($path)->body);
    }

    #[Test]
    public function keepsTheValuesOfAnInvalidCustomer(): void
    {
        $this->signIn(Role::Clerk);

        $response = $this->post('/customers', [...$this->customerForm(), 'name' => '', 'country_code' => 'USA']);

        self::assertSame(422, $response->status);
        self::assertStringContainsString('id="name-error"', $response->body);
        self::assertStringContainsString('id="country_code-error"', $response->body);
        self::assertStringContainsString('value="1 Example Street"', $response->body);
    }

    #[Test]
    public function createsAnOrderAndSaysWhetherItWasReserved(): void
    {
        [$customerId] = $this->createCustomerAndStock(10);
        $this->signIn(Role::Clerk);

        $reserved = $this->post('/orders', $this->orderForm($customerId, '4'));
        self::assertSame(303, $reserved->status);
        self::assertStringContainsString('its stock is reserved', $this->get($reserved->headers['Location'])->body);

        $short = $this->post('/orders', $this->orderForm($customerId, '9'));
        self::assertSame(303, $short->status);
        $page = $this->get($short->headers['Location'])->body;
        self::assertStringContainsString('put on hold', $page);
        self::assertStringContainsString('MUG-1 short by 3', $page);
    }

    #[Test]
    public function keepsTheValuesOfAnInvalidOrder(): void
    {
        [$customerId] = $this->createCustomerAndStock(10);
        $this->signIn(Role::Clerk);

        $response = $this->post('/orders', [
            'form_end' => '1',
            'customer_id' => (string) $customerId,
            'note' => 'Leave at the door',
            'lines' => [
                ['product_code' => '', 'quantity' => '', 'unit_price' => ''],
                ['product_code' => 'NOPE', 'quantity' => '1.5', 'unit_price' => 'abc'],
            ],
        ]);

        self::assertSame(422, $response->status);
        foreach (['product_code', 'quantity', 'unit_price'] as $field) {
            self::assertStringContainsString('id="lines.1.' . $field . '-error"', $response->body);
        }
        self::assertStringContainsString('value="NOPE"', $response->body);
        self::assertStringContainsString('value="abc"', $response->body);
        self::assertStringContainsString('Leave at the door</textarea>', $response->body);

        $empty = $this->post('/orders', ['customer_id' => '999999', 'form_end' => '1']);
        self::assertSame(422, $empty->status);
        self::assertStringContainsString('id="customer_id-error"', $empty->body);
        self::assertStringContainsString('id="lines-error"', $empty->body);
    }

    #[Test]
    public function refusesAnOrderFormThatArrivedCutShort(): void
    {
        [$customerId] = $this->createCustomerAndStock(10);
        $this->signIn(Role::Clerk);
        $form = $this->get('/orders/new', ['customer_id' => (string) $customerId])->body;
        self::assertMatchesRegularExpression('#name="form_end" value="1">\s*</form>#', $form);

        $cut = $this->orderForm($customerId, '1');
        unset($cut['form_end']);
        $response = $this->post('/orders', $cut);

        self::assertSame(422, $response->status);
        self::assertStringContainsString('The form was cut short', $response->body);
        self::assertSame(0, array_sum($this->container->get(OrderService::class)->countByStatus()));
    }

    #[Test]
    public function saysWhenAnOrderWasSavedButNotReserved(): void
    {
        [$customerId] = $this->createCustomerAndStock(10);
        $this->signIn(Role::Clerk);
        $holder = $this->holding('SELECT * FROM stock FOR UPDATE');

        $response = $this->withoutLockWait(
            fn (): Response => $this->post('/orders', $this->orderForm($customerId, '4'))
        );
        $holder->connection()->rollback();

        self::assertSame(303, $response->status);
        $page = $this->get($response->headers['Location'])->body;
        self::assertStringContainsString('its stock is not reserved yet', $page);
        self::assertStringContainsString('Reserve stock', $page);
        self::assertSame(1, $this->container->get(OrderService::class)->countByStatus()['new']);
        $log = (string) file_get_contents($this->logFile);
        self::assertStringContainsString('Reservation of a new order failed {"code":1205}', $log);
    }

    #[Test]
    public function keepsAReceiptWhenTheOrdersOnHoldCannotBeRead(): void
    {
        [, , $locationId] = $this->createCustomerAndStock(0);
        $this->signIn(Role::Clerk);
        $holder = Database::fromConfig($this->config);
        $holder->connection()->query('LOCK TABLES orders WRITE');

        $response = $this->withoutLockWait(fn (): Response => $this->post('/inventory/receive', [
            'product_code' => 'MUG-1',
            'location_id' => (string) $locationId,
            'quantity' => '2',
        ]));
        $holder->connection()->query('UNLOCK TABLES');

        self::assertSame(303, $response->status);
        self::assertStringContainsString('Received 2 of MUG-1', $this->get($response->headers['Location'])->body);
        $log = (string) file_get_contents($this->logFile);
        self::assertStringContainsString('Retrying orders on hold failed', $log);
    }

    #[Test]
    public function reservesAndPicksThroughTheButtons(): void
    {
        [$customerId, $productId, $locationId] = $this->createCustomerAndStock(2);
        $orderId = $this->order($customerId, 5);
        $this->signIn(Role::Clerk);

        $this->post('/orders/' . $orderId . '/reserve');
        self::assertStringContainsString('MUG-1 short by 3', $this->get('/orders/' . $orderId)->body);

        $this->container->get(StockService::class)->receive($productId, $locationId, 8, null);
        $this->post('/orders/' . $orderId . '/reserve');
        self::assertSame(OrderStatus::Reserved, $this->orderStatus($orderId));

        self::assertSame(303, $this->post('/orders/' . $orderId . '/pick')->status);
        self::assertSame(OrderStatus::Picked, $this->orderStatus($orderId));
        self::assertStringContainsString('/orders/' . $orderId . '/ship"', $this->get('/orders/' . $orderId)->body);

        $this->post('/orders/' . $orderId . '/pick');
        $page = $this->get('/orders/' . $orderId)->body;
        self::assertStringContainsString('Only reserved orders can be picked.', $page);
        $this->post('/orders/' . $orderId . '/reserve');
        self::assertStringContainsString('alert alert--error', $this->get('/orders/' . $orderId)->body);
    }

    #[Test]
    public function asksToTryAgainWhenAReservationOrAPickCannotGetItsLock(): void
    {
        [$customerId] = $this->createCustomerAndStock(10);
        $reserved = $this->order($customerId, 3);
        $onHold = $this->order($customerId, 50);
        $this->signIn(Role::Clerk);

        foreach (['reserve' => $onHold, 'pick' => $reserved] as $action => $orderId) {
            $holder = $this->holding('SELECT id FROM orders WHERE id = ' . $orderId . ' FOR UPDATE');
            $response = $this->withoutLockWait(
                fn (): Response => $this->post('/orders/' . $orderId . '/' . $action)
            );
            $holder->connection()->rollback();

            self::assertSame(303, $response->status, $action);
            self::assertStringContainsString('Please try again.', $this->get('/orders/' . $orderId)->body);
            $log = (string) file_get_contents($this->logFile);
            self::assertStringContainsString('{"order":' . $orderId . ',"code":1205}', $log);
        }
        self::assertSame(OrderStatus::OnHold, $this->orderStatus($onHold));
        self::assertSame(OrderStatus::Reserved, $this->orderStatus($reserved));
    }

    #[Test]
    public function shipsFromTheOrderPageAndListsTheShipment(): void
    {
        [$customerId] = $this->createCustomerAndStock(10);
        $orderId = $this->pickedOrder($customerId);
        $this->signIn(Role::Clerk);

        $response = $this->post('/orders/' . $orderId . '/ship');

        self::assertSame('/orders/' . $orderId, $response->headers['Location']);
        $page = $this->get('/orders/' . $orderId)->body;
        self::assertSame(1, preg_match('/The order is shipped with tracking number (SIM\w+)\./', $page, $matches));
        $number = $matches[1] ?? '';
        self::assertStringContainsString('Simulated carrier', $page);
        self::assertStringContainsString('tag--label_created', $page);
        self::assertStringContainsString('No tracking updates yet.', $page);
        self::assertStringNotContainsString('/sync"', $page);
        self::assertStringNotContainsString('/ship"', $page);

        foreach ([Role::Clerk, Role::Admin] as $role) {
            $_SESSION = [];
            $this->signIn($role);
            self::assertStringContainsString($number, $this->get('/shipments')->body, $role->value);
            self::assertStringContainsString($number, $this->get('/shipments', ['status' => 'label_created'])->body);
            self::assertStringNotContainsString($number, $this->get('/shipments', ['status' => 'delivered'])->body);
            $dashboard = $this->get('/')->body;
            self::assertStringContainsString('data-total="pending">1<', $dashboard);
            self::assertMatchesRegularExpression('#pipeline__state" href="/orders/' . $orderId . '"#', $dashboard);
        }

        $admin = $this->get('/orders/' . $orderId)->body;
        self::assertSame(1, preg_match('#action="(/shipments/\d+/sync)"#', $admin, $matches));
        self::assertSame(303, $this->post($matches[1] ?? '')->status);
        $page = $this->get('/orders/' . $orderId)->body;
        self::assertStringContainsString('The tracking is up to date.', $page);
        self::assertStringContainsString('Shipping label created', $page);
    }

    #[Test]
    public function onlyAnAdminCanSyncAShipment(): void
    {
        [$customerId] = $this->createCustomerAndStock(10);
        $orderId = $this->pickedOrder($customerId);
        $shipment = $this->container->get(ShipmentService::class)->ship($orderId, null);
        $this->signIn(Role::Clerk);

        self::assertSame(403, $this->post('/shipments/' . $shipment->id . '/sync')->status);
        self::assertNull($this->container->get(ShipmentService::class)->forOrder($orderId)?->shipment->lastSyncedAt);
    }

    #[Test]
    public function saysWhenTheCarrierIsUnavailable(): void
    {
        [$customerId] = $this->createCustomerAndStock(10);
        $orderId = $this->pickedOrder($customerId);
        $db = $this->db;
        $this->container->set(CarrierInterface::class, static fn (): CarrierInterface => new FakeCarrier(
            new CarrierParcelRepository($db),
            new FixedClock(),
            static fn (): bool => true,
        ));
        $this->signIn(Role::Clerk);

        self::assertSame(303, $this->post('/orders/' . $orderId . '/ship')->status);

        $page = $this->get('/orders/' . $orderId)->body;
        self::assertStringContainsString('The carrier is unavailable.', $page);
        self::assertStringContainsString('/ship"', $page);
        self::assertSame(OrderStatus::Picked, $this->orderStatus($orderId));
    }

    #[Test]
    public function saysWhatTheCarrierRejected(): void
    {
        $this->createCustomerAndStock(10);
        $customerId = $this->container->get(CustomerService::class)->create(new CustomerInput('No Address'));
        $orderId = $this->pickedOrder($customerId);
        $this->signIn(Role::Clerk);

        self::assertSame(303, $this->post('/orders/' . $orderId . '/ship')->status);

        $page = $this->get('/orders/' . $orderId)->body;
        self::assertStringContainsString(
            'The carrier rejected the shipment. The order has no shipping address. The order is still picked.',
            $page,
        );
        self::assertSame(OrderStatus::Picked, $this->orderStatus($orderId));
    }

    #[Test]
    public function showsTheShipmentsThatNeedAttention(): void
    {
        [$customerId] = $this->createCustomerAndStock(10);
        $shipments = $this->container->get(ShipmentService::class);
        $stuck = $shipments->ship($this->pickedOrder($customerId), null);
        $fine = $shipments->ship($this->pickedOrder($customerId), null);
        $this->signIn(Role::Clerk);
        self::assertStringNotContainsString('Needs attention:', $this->get('/')->body);

        $this->db->execute('UPDATE shipments SET next_sync_at = NULL WHERE id = ?', [$stuck->id]);

        self::assertStringContainsString('Needs attention: 1<', $this->get('/')->body);
        $list = $this->get('/shipments', ['attention' => '1'])->body;
        self::assertStringContainsString($stuck->trackingNumber, $list);
        self::assertStringNotContainsString($fine->trackingNumber, $list);
    }

    #[Test]
    public function retriesOrdersOnHoldByButtonAndOnReceipt(): void
    {
        [$customerId, , $locationId] = $this->createCustomerAndStock(0);
        $first = $this->order($customerId, 2);
        $this->signIn(Role::Clerk);

        $this->post('/orders/retry-on-hold');
        self::assertStringContainsString('No order on hold could be reserved.', $this->get('/orders')->body);

        $this->post('/inventory/receive', [
            'product_code' => 'MUG-1',
            'location_id' => (string) $locationId,
            'quantity' => '2',
        ]);
        self::assertStringContainsString('1 waiting order was reserved.', $this->get('/')->body);
        self::assertSame(OrderStatus::Reserved, $this->orderStatus($first));

        $second = $this->order($customerId, 1);
        $product = $this->container->get(ProductService::class)->findByCode('MUG-1');
        self::assertNotNull($product);
        $this->container->get(StockService::class)->receive($product->id, $locationId, 1, null);
        $this->post('/orders/retry-on-hold');

        self::assertStringContainsString('1 order on hold was reserved.', $this->get('/orders')->body);
        self::assertSame(OrderStatus::Reserved, $this->orderStatus($second));
    }

    #[Test]
    public function deletesOnlyACustomerWithoutOrders(): void
    {
        [$customerId] = $this->createCustomerAndStock(1);
        $this->order($customerId, 1);
        $other = $this->container->get(CustomerService::class)->create(new CustomerInput('No Orders'));
        $this->signIn(Role::Admin);

        self::assertSame('/customers/' . $customerId, $this->post('/customers/' . $customerId . '/delete')
            ->headers['Location']);
        self::assertStringContainsString(
            'This customer has orders and cannot be deleted.',
            $this->get('/customers/' . $customerId)->body,
        );
        self::assertSame('/customers', $this->post('/customers/' . $other . '/delete')->headers['Location']);
        self::assertSame(404, $this->get('/customers/' . $other)->status);
    }

    #[Test]
    public function listsAndRetriesWebhookEventsWithoutThePayload(): void
    {
        $this->createCustomerAndStock(5);
        $this->deliver('delivery-1', 1001, 'MUG-1');
        $this->deliver('delivery-2', 1002, 'LATE-1');
        $this->signIn(Role::Admin);

        $page = $this->get('/webhooks')->body;
        self::assertStringContainsString('tag--processed', $page);
        self::assertStringContainsString('Unknown SKU: LATE-1', $page);
        self::assertStringContainsString('View order', $page);
        self::assertStringNotContainsString('Casey', $page);
        self::assertSame(1, preg_match('#action="/webhooks/(\d+)/retry"#', $page, $matches));
        $retry = '/webhooks/' . ($matches[1] ?? '') . '/retry';
        self::assertSame(1, substr_count($page, '/retry"'));

        $this->post($retry);
        self::assertStringContainsString('The event failed again.', $this->get('/webhooks')->body);

        $this->container->get(ProductService::class)->create(new ProductInput('LATE-1', '', 'Late', '2.00', '0'));
        $this->post($retry);
        $page = $this->get('/webhooks')->body;
        self::assertStringContainsString('The event was processed.', $page);
        self::assertStringNotContainsString('/retry"', $page);

        $this->post($retry);
        self::assertStringContainsString('This event was already processed.', $this->get('/webhooks')->body);
    }

    #[Test]
    public function searchesTreatingWildcardsAsText(): void
    {
        $customers = $this->container->get(CustomerService::class);
        $percent = $customers->create(new CustomerInput('100% Sample'));
        $plain = $customers->create(new CustomerInput('1000 Sample', 'plain@example.com'));
        [, , $locationId] = $this->createCustomerAndStock(0);
        self::assertGreaterThan(0, $locationId);
        $this->order($percent, 1);
        $this->order($plain, 1);
        $this->signIn(Role::Clerk);

        foreach (['/customers' => 'q', '/orders' => 'q', '/orders/new' => 'customer'] as $path => $parameter) {
            $found = $this->get($path, [$parameter => '100%'])->body;
            self::assertStringContainsString('100% Sample', $found, $path);
            self::assertStringNotContainsString('1000 Sample', $found, $path);
            self::assertStringNotContainsString('1000 Sample', $this->get($path, [$parameter => '_'])->body, $path);
        }
        self::assertStringContainsString('1000 Sample', $this->get('/customers', ['q' => 'plain@example.com'])->body);
    }

    #[Test]
    public function answersUnknownIdsWithNotFound(): void
    {
        $this->signIn(Role::Admin);

        foreach (['/customers/999', '/customers/999/edit', '/customers/abc', '/orders/999', '/orders/abc'] as $path) {
            self::assertSame(404, $this->get($path)->status, $path);
        }
        self::assertSame(404, $this->get('/orders/new', ['customer_id' => '999'])->status);
        $posts = [
            '/customers/999', '/customers/999/delete', '/orders/999/reserve', '/orders/999/pick',
            '/webhooks/999/retry', '/orders/999/ship', '/shipments/999/sync',
        ];
        foreach ($posts as $path) {
            self::assertSame(404, $this->post($path, $this->customerForm())->status, $path);
        }
    }

    /** @return iterable<string, array{string, string}> */
    public static function adminRoutes(): iterable
    {
        yield 'delete a customer' => ['POST', '/customers/{customer}/delete'];
        yield 'webhook events' => ['GET', '/webhooks'];
        yield 'retry an event' => ['POST', '/webhooks/{event}/retry'];
    }

    #[Test]
    #[DataProvider('adminRoutes')]
    public function refusesAClerkOnAdminRoutes(string $method, string $path): void
    {
        $customerId = $this->container->get(CustomerService::class)->create(new CustomerInput('Sample'));
        $this->deliver('delivery-1', 1001, 'NONE-1');
        $event = $this->db->fetchOne('SELECT id FROM webhook_events');
        $path = strtr($path, ['{customer}' => (string) $customerId, '{event}' => (string) ($event['id'] ?? 0)]);
        $this->signIn(Role::Clerk);

        $response = $method === 'GET' ? $this->get($path) : $this->post($path);

        self::assertSame(403, $response->status);
        self::assertNotNull($this->db->fetchOne('SELECT 1 FROM customers WHERE id = ?', [$customerId]));
    }

    /** @return iterable<string, array{string, string}> */
    public static function newRoutes(): iterable
    {
        $routes = [
            ['GET', '/customers'], ['GET', '/customers/new'], ['POST', '/customers'], ['GET', '/customers/1'],
            ['GET', '/customers/1/edit'], ['POST', '/customers/1'], ['POST', '/customers/1/delete'],
            ['GET', '/orders'], ['GET', '/orders/new'], ['POST', '/orders'], ['POST', '/orders/retry-on-hold'],
            ['GET', '/orders/1'], ['POST', '/orders/1/reserve'], ['POST', '/orders/1/pick'],
            ['GET', '/webhooks'], ['POST', '/webhooks/1/retry'],
            ['GET', '/shipments'], ['POST', '/orders/1/ship'], ['POST', '/shipments/1/sync'],
        ];

        foreach ($routes as [$method, $path]) {
            yield $method . ' ' . $path => [$method, $path];
        }
    }

    #[Test]
    #[DataProvider('newRoutes')]
    public function redirectsGuestsAndRefusesPostsWithoutAToken(string $method, string $path): void
    {
        $guest = $method === 'GET' ? $this->get($path) : $this->post($path);
        self::assertSame(303, $guest->status);
        self::assertSame('/login', $guest->headers['Location']);

        if ($method === 'POST') {
            $this->signIn(Role::Admin);
            self::assertSame(403, $this->send('POST', $path, $this->customerForm())->status);
        }
    }

    /** @return array<string, string> count by status on the dashboard */
    private function pipeline(string $body): array
    {
        preg_match_all('/status--(\w+)">[^<]+<\/span>\s*<span class="pipeline__count">(\d+)</', $body, $matches);

        return array_combine($matches[1], $matches[2]);
    }

    /** @return array{int, int, int} customer, product MUG-1 at 6.50, location holding $units of it */
    private function createCustomerAndStock(int $units): array
    {
        $productId = $this->container->get(ProductService::class)
            ->create(new ProductInput('MUG-1', '', 'Ceramic mug', '6.50', '0'));
        $locationId = $this->container->get(LocationService::class)->create(new LocationInput('A-01-01', ''));
        if ($units > 0) {
            $this->container->get(StockService::class)->receive($productId, $locationId, $units, null);
        }

        return [
            $this->container->get(CustomerService::class)
                ->create(new CustomerInput('Sample Customer', addressLine1: '1 Example Street')),
            $productId,
            $locationId,
        ];
    }

    private function order(int $customerId, int $quantity): int
    {
        $input = new OrderInput((string) $customerId, [new OrderLineInput('MUG-1', (string) $quantity)]);

        return $this->container->get(OrderService::class)->create($input, null)->id;
    }

    private function pickedOrder(int $customerId): int
    {
        $id = $this->order($customerId, 2);
        $this->container->get(OrderService::class)->pick($id, null);

        return $id;
    }

    private function orderStatus(int $orderId): OrderStatus
    {
        return $this->container->get(OrderService::class)->get($orderId)->order->status;
    }

    private function deliver(string $webhookId, int $shopifyOrderId, string $sku): void
    {
        $body = json_encode([
            'id' => $shopifyOrderId,
            'shipping_address' => ['name' => 'Casey Sample'],
            'line_items' => [['sku' => $sku, 'quantity' => 1, 'price' => '6.50']],
        ], JSON_THROW_ON_ERROR);
        $signature = base64_encode(hash_hmac('sha256', $body, $this->config->shopifyWebhookSecret, true));

        $this->container->get(WebhookService::class)
            ->handle($body, $signature, $webhookId, 'orders/create', 'demo-shop.example');
    }

    /** @return array<string, string> */
    private function customerForm(): array
    {
        return [
            'name' => 'Sample Studio',
            'email' => 'studio@example.com',
            'address_line1' => '1 Example Street',
            'city' => 'Springfield',
            'country_code' => 'us',
        ];
    }

    /** @return array<string, mixed> */
    private function orderForm(int $customerId, string $quantity): array
    {
        return [
            'customer_id' => (string) $customerId,
            'note' => '',
            'lines' => [['product_code' => 'MUG-1', 'quantity' => $quantity, 'unit_price' => '']],
            'form_end' => '1',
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

    /** @param array<string, mixed> $post sent with a valid token */
    private function post(string $path, array $post = []): Response
    {
        return $this->send('POST', $path, [...$post, '_csrf' => $this->container->get(Csrf::class)->token()]);
    }

    /**
     * @param array<string, mixed> $post
     * @param array<string, string> $query
     */
    private function send(string $method, string $path, array $post = [], array $query = []): Response
    {
        return $this->app->handle(new Request($method, $path, $query, $post, ['REMOTE_ADDR' => '192.0.2.10']));
    }
}
