<?php

declare(strict_types=1);

namespace MiniWms\Service;

use JsonException;
use MiniWms\Core\Clock;
use MiniWms\Core\Database;
use MiniWms\Core\Logger;
use MiniWms\Dto\Address;
use MiniWms\Dto\Page;
use MiniWms\Dto\ShopifyOrder;
use MiniWms\Dto\WebhookEvent;
use MiniWms\Enum\OrderSource;
use MiniWms\Enum\WebhookOutcome;
use MiniWms\Enum\WebhookStatus;
use MiniWms\Exception\NotFoundException;
use MiniWms\Exception\ValidationException;
use MiniWms\Repository\CustomerRepository;
use MiniWms\Repository\OrderRepository;
use MiniWms\Repository\WebhookEventRepository;
use mysqli_sql_exception;
use Throwable;

/**
 * Stores each delivery first and processes it afterwards, so a failure is recorded on the event and
 * can be retried. Two keys make it safe to receive the same thing twice: the webhook id of the
 * delivery and the Shopify id of the order. Payloads and their contents are never logged.
 */
final class WebhookService
{
    public const PAGE_SIZE = 25;

    private const TOPIC = 'orders/create';

    private const ERROR_DUPLICATE_KEY = 1062;

    private const ATTEMPTS = 3;

    public function __construct(
        private readonly Database $db,
        private readonly WebhookEventRepository $events,
        private readonly CustomerRepository $customers,
        private readonly OrderRepository $orders,
        private readonly OrderService $orderService,
        private readonly ShopifyHmacVerifier $verifier,
        private readonly ShopifyOrderMapper $mapper,
        private readonly Clock $clock,
        private readonly Logger $logger,
    ) {
    }

    /** Accepted means stored, whether or not processing then succeeded. */
    public function handle(
        string $body,
        string $signature,
        string $webhookId,
        string $topic,
        string $shopDomain,
    ): WebhookOutcome {
        if (!$this->verifier->verify($body, $signature)) {
            return WebhookOutcome::BadSignature;
        }
        if ($topic !== self::TOPIC || preg_match('/^[\x21-\x7E]{1,64}$/D', $webhookId) !== 1) {
            return WebhookOutcome::BadRequest;
        }

        try {
            $eventId = $this->events->add(
                $topic,
                $webhookId,
                mb_substr(mb_scrub($shopDomain), 0, 190),
                mb_scrub($body),
                $this->clock->now(),
            );
        } catch (mysqli_sql_exception $e) {
            if ($e->getCode() === self::ERROR_DUPLICATE_KEY) {
                $this->processIfNeverProcessed($webhookId);

                return WebhookOutcome::Duplicate;
            }

            throw $e;
        }

        $this->process($eventId);

        return WebhookOutcome::Accepted;
    }

    /** @return Page<WebhookEvent> newest first */
    public function events(?string $after, ?string $before): Page
    {
        $cursor = static fn (?string $value): ?string
            => $value !== null && preg_match('/^\d{1,18}$/D', $value) === 1 ? $value : null;

        return Page::keyset(
            $cursor($after),
            $cursor($before),
            self::PAGE_SIZE,
            fn (?string $from, bool $backward, int $limit): array
                => $this->events->page($from === null ? null : (int) $from, $backward, $limit),
            static fn (WebhookEvent $event): string => (string) $event->id,
        );
    }

    /**
     * Processes a failed event again, or one that was stored but never processed.
     *
     * @return WebhookEvent the event afterwards: processed, or failed with the new reason
     */
    public function retry(int $eventId): WebhookEvent
    {
        if ($this->get($eventId)->status === WebhookStatus::Processed) {
            throw new ValidationException(['event' => 'This event was already processed.']);
        }
        $this->process($eventId);

        return $this->get($eventId);
    }

    private function get(int $eventId): WebhookEvent
    {
        return $this->events->findById($eventId) ?? throw new NotFoundException('Event not found.');
    }

    /**
     * The request that stored the event may have died before processing it. Processing locks the
     * event, so this is safe while that request is still at work.
     */
    private function processIfNeverProcessed(string $webhookId): void
    {
        $event = $this->events->findByWebhookId($webhookId);
        if ($event?->status === WebhookStatus::Received) {
            $this->process($event->id);
        }
    }

    private function process(int $eventId): void
    {
        try {
            $orderId = $this->importWithRetry($eventId);
        } catch (ValidationException $e) {
            $this->fail($eventId, implode(' ', array_unique(array_values($e->errors()))));

            return;
        } catch (JsonException) {
            $this->fail($eventId, 'The payload is not valid JSON.');

            return;
        } catch (Throwable $e) {
            $this->logFailure('Webhook processing failed', ['event' => $eventId], $e);
            $this->fail($eventId, 'Unexpected error. See the application log.');

            return;
        }

        if ($orderId === null) {
            return;
        }
        try {
            $this->orderService->reserve($orderId);
        } catch (Throwable $e) {
            // The order is saved as "new" and can be reserved by hand.
            $this->logFailure('Reservation after webhook failed', ['order' => $orderId], $e);
        }
    }

    /**
     * A duplicate key here means another delivery created the order or the customer in the meantime.
     * The next attempt finds it.
     */
    private function importWithRetry(int $eventId): ?int
    {
        for ($attempt = 1;; $attempt++) {
            try {
                return $this->db->retryOnDeadlock(
                    fn (): ?int => $this->db->transaction(fn (): ?int => $this->import($eventId)),
                );
            } catch (mysqli_sql_exception $e) {
                if ($e->getCode() !== self::ERROR_DUPLICATE_KEY || $attempt >= self::ATTEMPTS) {
                    throw $e;
                }
            }
        }
    }

    /** @return int|null the order created by this call */
    private function import(int $eventId): ?int
    {
        [$status, $payload] = $this->events->lock($eventId) ?? throw new NotFoundException('Event not found.');
        if ($status === WebhookStatus::Processed) {
            return null;
        }

        $data = json_decode($payload, true, 64, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new JsonException('Not an object.');
        }
        $order = $this->mapper->map($data);

        $existing = $this->orders->findIdByExternalId(OrderSource::Shopify, $order->id);
        if ($existing !== null) {
            $this->events->markProcessed($eventId, $existing, $this->clock->now());

            return null;
        }

        $orderId = $this->orderService->createFromShopify($order, $this->customerFor($order));
        $this->events->markProcessed($eventId, $orderId, $this->clock->now());

        return $orderId;
    }

    /** A known Shopify customer is used as stored; their details are not overwritten. */
    private function customerFor(ShopifyOrder $order): int
    {
        if ($order->customerId !== null) {
            $id = $this->customers->findIdByShopifyId($order->customerId);
            if ($id !== null) {
                return $id;
            }
        }

        $input = $order->customer;
        $optional = static fn (string $value): ?string => $value === '' ? null : $value;

        return $this->customers->create(
            $input->name,
            $optional($input->email),
            $optional($input->phone),
            new Address(
                $optional($input->addressLine1),
                $optional($input->addressLine2),
                $optional($input->city),
                $optional($input->region),
                $optional($input->postalCode),
                $optional($input->countryCode),
            ),
            $order->customerId,
            $this->clock->now(),
        );
    }

    private function fail(int $eventId, string $error): void
    {
        $this->events->markFailed($eventId, mb_substr($error, 0, 255), $this->clock->now());
    }

    /**
     * Class, code and place only: messages can quote values from the payload.
     *
     * @param array<string, int> $context
     */
    private function logFailure(string $message, array $context, Throwable $e): void
    {
        $this->logger->error($message, $context + [
            'class' => $e::class,
            'code' => (int) $e->getCode(),
            'at' => $e->getFile() . ':' . $e->getLine(),
        ]);
    }
}
