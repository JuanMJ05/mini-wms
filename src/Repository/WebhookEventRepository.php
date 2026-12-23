<?php

declare(strict_types=1);

namespace MiniWms\Repository;

use DateTimeImmutable;
use DateTimeZone;
use MiniWms\Core\Database;
use MiniWms\Dto\WebhookEvent;
use MiniWms\Enum\WebhookStatus;

final class WebhookEventRepository
{
    private const SELECT = 'SELECT id, topic, webhook_id, shop_domain, status, order_id, error, received_at,
            processed_at
        FROM webhook_events';

    public function __construct(private readonly Database $db)
    {
    }

    /** Fails with a duplicate key error when this delivery was stored before. */
    public function add(
        string $topic,
        string $webhookId,
        string $shopDomain,
        string $payload,
        DateTimeImmutable $receivedAt,
    ): int {
        $this->db->execute(
            "INSERT INTO webhook_events (source, topic, webhook_id, shop_domain, payload, status, received_at)
             VALUES ('shopify', ?, ?, ?, ?, ?, ?)",
            [
                $topic,
                $webhookId,
                $shopDomain,
                $payload,
                WebhookStatus::Received->value,
                $receivedAt->format('Y-m-d H:i:s'),
            ],
        );

        return $this->db->lastInsertId();
    }

    public function findById(int $id): ?WebhookEvent
    {
        $row = $this->db->fetchOne(self::SELECT . ' WHERE id = ?', [$id]);

        return $row === null ? null : $this->hydrate($row);
    }

    public function findByWebhookId(string $webhookId): ?WebhookEvent
    {
        $row = $this->db->fetchOne(self::SELECT . " WHERE source = 'shopify' AND webhook_id = ?", [$webhookId]);

        return $row === null ? null : $this->hydrate($row);
    }

    /**
     * The event stays locked until the transaction ends.
     *
     * @return array{WebhookStatus, string}|null status and payload
     */
    public function lock(int $id): ?array
    {
        $row = $this->db->fetchOne('SELECT status, payload FROM webhook_events WHERE id = ? FOR UPDATE', [$id]);

        return $row === null ? null : [WebhookStatus::from((string) $row['status']), (string) $row['payload']];
    }

    public function markProcessed(int $id, int $orderId, DateTimeImmutable $at): void
    {
        $this->db->execute(
            'UPDATE webhook_events SET status = ?, order_id = ?, error = NULL, processed_at = ? WHERE id = ?',
            [WebhookStatus::Processed->value, $orderId, $at->format('Y-m-d H:i:s'), $id],
        );
    }

    /** A processed event is left as it is. */
    public function markFailed(int $id, string $error, DateTimeImmutable $at): void
    {
        $this->db->execute(
            'UPDATE webhook_events SET status = ?, error = ?, processed_at = ? WHERE id = ? AND status <> ?',
            [
                WebhookStatus::Failed->value,
                $error,
                $at->format('Y-m-d H:i:s'),
                $id,
                WebhookStatus::Processed->value,
            ],
        );
    }

    /** @return list<WebhookEvent> newest first, oldest first when going backward */
    public function page(?int $cursor, bool $backward, int $limit): array
    {
        $sql = self::SELECT
            . ($cursor === null ? '' : ($backward ? ' WHERE id > ?' : ' WHERE id < ?'))
            . ' ORDER BY id ' . ($backward ? 'ASC' : 'DESC') . ' LIMIT ?';

        return array_map(
            $this->hydrate(...),
            $this->db->fetchAll($sql, $cursor === null ? [$limit] : [$cursor, $limit]),
        );
    }

    /** @param array<string, int|float|string|null> $row */
    private function hydrate(array $row): WebhookEvent
    {
        $utc = new DateTimeZone('UTC');

        return new WebhookEvent(
            (int) $row['id'],
            (string) $row['topic'],
            (string) $row['webhook_id'],
            (string) $row['shop_domain'],
            WebhookStatus::from((string) $row['status']),
            $row['order_id'] === null ? null : (int) $row['order_id'],
            $row['error'] === null ? null : (string) $row['error'],
            new DateTimeImmutable((string) $row['received_at'], $utc),
            $row['processed_at'] === null ? null : new DateTimeImmutable((string) $row['processed_at'], $utc),
        );
    }
}
