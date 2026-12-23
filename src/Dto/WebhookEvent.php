<?php

declare(strict_types=1);

namespace MiniWms\Dto;

use DateTimeImmutable;
use MiniWms\Enum\WebhookStatus;

/** Without the payload, which holds personal data. */
final readonly class WebhookEvent
{
    public function __construct(
        public int $id,
        public string $topic,
        public string $webhookId,
        public string $shopDomain,
        public WebhookStatus $status,
        public ?int $orderId,
        public ?string $error,
        public DateTimeImmutable $receivedAt,
        public ?DateTimeImmutable $processedAt,
    ) {
    }
}
