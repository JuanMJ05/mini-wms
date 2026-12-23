<?php

declare(strict_types=1);

namespace MiniWms\Repository;

use DateTimeImmutable;
use DateTimeZone;
use MiniWms\Core\Database;

/** Storage of the simulated carrier. */
final class CarrierParcelRepository
{
    public function __construct(private readonly Database $db)
    {
    }

    /** A parcel registered before keeps its first time. */
    public function register(string $trackingNumber, DateTimeImmutable $at): void
    {
        $this->db->execute(
            'INSERT INTO carrier_parcels (tracking_number, created_at) VALUES (?, ?)
             ON DUPLICATE KEY UPDATE tracking_number = tracking_number',
            [$trackingNumber, $at->format('Y-m-d H:i:s')],
        );
    }

    public function registeredAt(string $trackingNumber): ?DateTimeImmutable
    {
        $row = $this->db->fetchOne(
            'SELECT created_at FROM carrier_parcels WHERE tracking_number = ?',
            [$trackingNumber],
        );

        return $row === null ? null : new DateTimeImmutable((string) $row['created_at'], new DateTimeZone('UTC'));
    }
}
