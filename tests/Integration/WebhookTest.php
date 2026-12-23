<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use Closure;
use MiniWms\Core\App;
use MiniWms\Core\Clock;
use MiniWms\Core\Config;
use MiniWms\Core\Container;
use MiniWms\Core\Database;
use MiniWms\Core\Logger;
use MiniWms\Core\Request;
use MiniWms\Core\Response;
use MiniWms\Core\Router;
use MiniWms\Dto\LocationInput;
use MiniWms\Dto\ProductInput;
use MiniWms\Enum\OrderSource;
use MiniWms\Enum\OrderStatus;
use MiniWms\Enum\WebhookStatus;
use MiniWms\Exception\ValidationException;
use MiniWms\Repository\WebhookEventRepository;
use MiniWms\Service\CustomerService;
use MiniWms\Service\LocationService;
use MiniWms\Service\OrderService;
use MiniWms\Service\ProductService;
use MiniWms\Service\ShopifyHmacVerifier;
use MiniWms\Service\StockService;
use MiniWms\Service\WebhookService;
use MiniWms\Tests\Support\FixedClock;
use PHPUnit\Framework\Attributes\Test;

final class WebhookTest extends DatabaseTestCase
{
    private const SECRET = 'test-webhook-secret';
    private const PATH = '/webhooks/shopify/orders-create';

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
        $db = $this->db;
        $this->container->set(Database::class, static fn (): Database => $db);
        $this->container->set(Clock::class, static fn (): Clock => new FixedClock());
        $this->container->set(
            ShopifyHmacVerifier::class,
            static fn (): ShopifyHmacVerifier => new ShopifyHmacVerifier(self::SECRET),
        );
        $logFile = sys_get_temp_dir() . '/webhook-' . bin2hex(random_bytes(6)) . '.log';
        $this->logFile = $logFile;
        $this->container->set(Logger::class, static fn (): Logger => new Logger($logFile, new FixedClock()));

        $router = new Router();
        $registerRoutes($router);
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
    public function createsTheCustomerTheOrderAndTheReservation(): void
    {
        $this->stockUp(['MUG-1' => 10, 'PEN-1' => 10]);

        $response = $this->deliver($this->fixture('shopify_order_create'), 'delivery-1');

        self::assertSame(200, $response->status);
        self::assertSame('{"status":"accepted"}', $response->body);
        // No session was started, so there is nothing to send a cookie for.
        self::assertSame([], $_SESSION);
        self::assertArrayNotHasKey('Set-Cookie', $response->headers);

        $event = $this->container->get(WebhookService::class)->events(null, null)->items[0];
        self::assertSame(WebhookStatus::Processed, $event->status);
        self::assertSame('delivery-1', $event->webhookId);
        self::assertSame('demo-shop.myshopify.com', $event->shopDomain);
        self::assertNull($event->error);
        self::assertNotNull($event->processedAt);
        self::assertNotNull($event->orderId);

        $details = $this->container->get(OrderService::class)->get($event->orderId);
        self::assertSame(OrderStatus::Reserved, $details->order->status);
        self::assertSame(OrderSource::Shopify, $details->order->source);
        self::assertSame(820982911946154500, $details->order->externalId);
        self::assertSame('Sample Recipient', $details->order->customerName);
        self::assertSame('Sample Buyer', $details->customer->name);
        self::assertSame(115310627314723950, $details->customer->shopifyCustomerId);
        self::assertSame(2 * 1250 + 5 * 170, $details->order->totalCents);
        self::assertNull($details->order->createdBy);
        self::assertFileDoesNotExist($this->logFile);
    }

    #[Test]
    public function ignoresARepeatedDelivery(): void
    {
        $this->stockUp(['MUG-1' => 10, 'PEN-1' => 10]);
        $body = $this->fixture('shopify_order_create');

        $this->deliver($body, 'delivery-1');
        $response = $this->deliver($body, 'delivery-1');

        self::assertSame(200, $response->status);
        self::assertSame('{"status":"duplicate"}', $response->body);
        self::assertSame([1, 1, 1], $this->counts());
    }

    #[Test]
    public function createsAnOrderOnceEvenUnderAnotherDeliveryId(): void
    {
        $this->stockUp(['MUG-1' => 10, 'PEN-1' => 10]);
        $body = $this->fixture('shopify_order_create');

        $this->deliver($body, 'delivery-1');
        $this->deliver($body, 'delivery-2');

        self::assertSame([2, 1, 1], $this->counts());
        [$second, $first] = $this->container->get(WebhookService::class)->events(null, null)->items;
        self::assertSame(WebhookStatus::Processed, $second->status);
        self::assertSame($first->orderId, $second->orderId);
    }

    #[Test]
    public function reusesAKnownCustomerAndHoldsAnOrderWithoutStock(): void
    {
        $this->stockUp(['MUG-1' => 2, 'PEN-1' => 5]);
        $body = $this->fixture('shopify_order_create');

        $this->deliver($body, 'delivery-1');
        $this->deliver(str_replace('820982911946154500', '99', $body), 'delivery-2');

        self::assertSame([2, 2, 1], $this->counts());
        $counts = $this->container->get(OrderService::class)->countByStatus();
        self::assertSame([1, 1], [$counts['reserved'], $counts['on_hold']]);
    }

    #[Test]
    public function buildsACustomerWhenThePayloadHasNone(): void
    {
        $this->stockUp(['MUG-1' => 1]);

        $this->deliver($this->fixture('shopify_order_without_customer'), 'delivery-1');

        self::assertSame([1, 1, 1], $this->counts());
        $customer = $this->container->get(CustomerService::class)->list('Walk', null, null)->items[0];
        self::assertNull($customer->shopifyCustomerId);
    }

    #[Test]
    public function refusesABadSignatureWithoutStoringAnything(): void
    {
        $body = $this->fixture('shopify_order_create');

        foreach (['', 'wrong', $this->sign($body . ' ')] as $signature) {
            self::assertSame(401, $this->deliver($body, 'delivery-1', $signature)->status);
        }

        self::assertSame([0, 0, 0], $this->counts());
        self::assertSame([], $_SESSION);
    }

    #[Test]
    public function refusesAMissingDeliveryIdOrAnotherTopic(): void
    {
        $body = $this->fixture('shopify_order_create');

        self::assertSame(400, $this->deliver($body, '')->status);
        self::assertSame(400, $this->deliver($body, str_repeat('x', 65))->status);
        self::assertSame(400, $this->deliver($body, 'delivery-1', null, 'orders/updated')->status);
        self::assertSame([0, 0, 0], $this->counts());
    }

    #[Test]
    public function refusesABodyThatIsTooLarge(): void
    {
        $body = str_repeat(' ', Request::MAX_BODY_BYTES + 1);

        self::assertSame(413, $this->deliver($body, 'delivery-1')->status);
        self::assertSame([0, 0, 0], $this->counts());
    }

    #[Test]
    public function recordsAnUnknownSkuAndSucceedsWhenRetried(): void
    {
        $this->stockUp(['MUG-1' => 10]);
        $webhooks = $this->container->get(WebhookService::class);

        $response = $this->deliver($this->fixture('shopify_order_create'), 'delivery-1');

        self::assertSame(200, $response->status);
        $event = $webhooks->events(null, null)->items[0];
        self::assertSame(WebhookStatus::Failed, $event->status);
        self::assertSame('Unknown SKU: PEN-1', $event->error);
        self::assertNull($event->orderId);
        // The customer of the failed import was rolled back with it.
        self::assertSame([1, 0, 0], $this->counts());

        self::assertSame(WebhookStatus::Failed, $webhooks->retry($event->id)->status);
        $this->stockUp(['PEN-1' => 10]);
        $retried = $webhooks->retry($event->id);

        self::assertSame(WebhookStatus::Processed, $retried->status);
        self::assertNull($retried->error);
        self::assertSame([1, 1, 1], $this->counts());
        $this->expectException(ValidationException::class);
        $webhooks->retry($event->id);
    }

    #[Test]
    public function recordsAPayloadThatIsNotJson(): void
    {
        foreach (['{"id": 1,', '"text"'] as $index => $body) {
            self::assertSame(200, $this->deliver($body, 'delivery-' . $index)->status);
        }

        foreach ($this->container->get(WebhookService::class)->events(null, null)->items as $event) {
            self::assertSame(WebhookStatus::Failed, $event->status);
            self::assertSame('The payload is not valid JSON.', $event->error);
        }
    }

    #[Test]
    public function processesARedeliveredEventThatWasStoredButNeverProcessed(): void
    {
        $this->stockUp(['MUG-1' => 10, 'PEN-1' => 10]);
        $body = $this->fixture('shopify_order_create');
        $this->storeWithoutProcessing($body, 'delivery-1');

        $response = $this->deliver($body, 'delivery-1');

        self::assertSame('{"status":"duplicate"}', $response->body);
        self::assertSame([1, 1, 1], $this->counts());
        $event = $this->container->get(WebhookService::class)->events(null, null)->items[0];
        self::assertSame(WebhookStatus::Processed, $event->status);
    }

    #[Test]
    public function waitsForWhoeverIsProcessingTheSameEvent(): void
    {
        $this->stockUp(['MUG-1' => 10, 'PEN-1' => 10]);
        $id = $this->storeWithoutProcessing($this->fixture('shopify_order_create'), 'delivery-1');
        // Stands for another request that is about to finish with this event.
        $holder = $this->holding("UPDATE webhook_events SET status = 'processed' WHERE id = " . $id);
        $this->commitLater($holder);

        $this->container->get(WebhookService::class)->retry($id);
        $holder->connection()->reap_async_query();

        self::assertSame([1, 0, 0], $this->counts());
    }

    #[Test]
    public function acceptsTheDeliveryWhenTheReservationFails(): void
    {
        $this->stockUp(['MUG-1' => 10, 'PEN-1' => 10]);
        $holder = $this->holding('SELECT * FROM stock FOR UPDATE');
        $body = $this->fixture('shopify_order_create');

        $response = $this->withoutLockWait(fn (): Response => $this->deliver($body, 'delivery-1'));
        $holder->connection()->rollback();

        self::assertSame('{"status":"accepted"}', $response->body);
        $event = $this->container->get(WebhookService::class)->events(null, null)->items[0];
        self::assertSame(WebhookStatus::Processed, $event->status);
        self::assertSame(1, $this->container->get(OrderService::class)->countByStatus()['new']);
        self::assertStringContainsString('Reservation after webhook failed', (string) file_get_contents(
            $this->logFile
        ));
    }

    #[Test]
    public function treatsDeliveryIdsThatDifferInCaseAsDifferent(): void
    {
        $this->stockUp(['MUG-1' => 10, 'PEN-1' => 10]);
        $body = $this->fixture('shopify_order_create');

        $this->deliver($body, 'AbC');
        $response = $this->deliver($body, 'abc');

        self::assertSame('{"status":"accepted"}', $response->body);
        self::assertSame([2, 1, 1], $this->counts());
    }

    private function storeWithoutProcessing(string $body, string $webhookId): int
    {
        return (new WebhookEventRepository($this->db))->add(
            'orders/create',
            $webhookId,
            'demo-shop.myshopify.com',
            $body,
            (new FixedClock())->now(),
        );
    }

    /** @param array<string, int> $units by SKU */
    private function stockUp(array $units): void
    {
        $products = $this->container->get(ProductService::class);
        $location = $this->db->fetchOne('SELECT id FROM locations');
        $locationId = $location === null
            ? $this->container->get(LocationService::class)->create(new LocationInput('A-01-01', ''))
            : (int) $location['id'];
        foreach ($units as $sku => $quantity) {
            $id = $products->create(new ProductInput($sku, '', 'Item ' . $sku, '1.00', '0'));
            $this->container->get(StockService::class)->receive($id, $locationId, $quantity, null);
        }
    }

    /** @return array{int, int, int} events, orders, customers */
    private function counts(): array
    {
        $row = $this->db->fetchOne(
            'SELECT (SELECT COUNT(*) FROM webhook_events) AS events, (SELECT COUNT(*) FROM orders) AS orders,
                    (SELECT COUNT(*) FROM customers) AS customers'
        );

        return [(int) ($row['events'] ?? 0), (int) ($row['orders'] ?? 0), (int) ($row['customers'] ?? 0)];
    }

    private function fixture(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__) . "/Fixtures/$name.json");
    }

    private function sign(string $body): string
    {
        return base64_encode(hash_hmac('sha256', $body, self::SECRET, true));
    }

    /** Sent as Shopify does: no cookie and no CSRF token. */
    private function deliver(
        string $body,
        string $webhookId,
        ?string $signature = null,
        string $topic = 'orders/create',
    ): Response {
        return $this->app->handle(new Request('POST', self::PATH, [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_X_SHOPIFY_HMAC_SHA256' => $signature ?? $this->sign($body),
            'HTTP_X_SHOPIFY_WEBHOOK_ID' => $webhookId,
            'HTTP_X_SHOPIFY_TOPIC' => $topic,
            'HTTP_X_SHOPIFY_SHOP_DOMAIN' => 'demo-shop.myshopify.com',
        ], $body));
    }
}
