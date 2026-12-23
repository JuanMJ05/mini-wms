<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use MiniWms\Enum\OrderStatus;
use MiniWms\Support\LockFile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/** The scripts in bin/ that cron runs, as processes against the test database. */
final class CronScriptsTest extends ShipmentTestCase
{
    #[Test]
    public function syncsTheDueShipments(): void
    {
        // The script uses the real clock, so these parcels were sent in its past.
        $this->clock->set(gmdate('Y-m-d H:i:s', time() - 3 * 86400));
        $orderId = $this->pickedOrder();
        $this->shipmentService()->ship($orderId, null);

        self::assertSame(
            [0, "Tracking sync: 1 synced, 1 delivered, 0 failed.\n", ''],
            $this->runScript('sync-tracking.php'),
        );
        self::assertSame(
            [0, "Tracking sync: 0 synced, 0 delivered, 0 failed.\n", ''],
            $this->runScript('sync-tracking.php'),
        );
        self::assertNotNull($this->shipmentService()->forOrder($orderId)?->shipment->deliveredAt);
    }

    #[Test]
    public function reservesTheOrdersOnHold(): void
    {
        $id = $this->order(['MUG-1' => 1001]);
        $this->stock->receive(
            $this->products->findByCode('MUG-1')->id ?? 0,
            $this->locations->all()[0]->id,
            1,
            null,
        );

        self::assertSame([0, "Orders on hold reserved: 1.\n", ''], $this->runScript('retry-on-hold.php'));
        self::assertSame(OrderStatus::Reserved, $this->orderStatus($id));
    }

    #[Test]
    public function reportsTheLowStockProducts(): void
    {
        self::assertStringContainsString(
            "No product is at or below its threshold.\n",
            $this->runScript('low-stock-report.php')[1],
        );
        $this->product('LOW-1', 5, 'Tape, wide');

        [$exit, $text, $errors] = $this->runScript('low-stock-report.php');

        self::assertSame([0, ''], [$exit, $errors]);
        self::assertStringContainsString("SKU    Available  Threshold  Name\n", $text);
        self::assertStringContainsString("LOW-1          0          5  Tape, wide\n", $text);
        self::assertStringNotContainsString('MUG-1', $text);
        self::assertSame(
            [0, "sku,name,available,threshold\nLOW-1,\"Tape, wide\",0,5\n", ''],
            $this->runScript('low-stock-report.php', ['--format=csv']),
        );
        self::assertSame(2, $this->runScript('low-stock-report.php', ['--format=xml'])[0]);
    }

    #[Test]
    public function theCsvReportKeepsAFormulaAsText(): void
    {
        $this->product('=1+1', 5, '@SUM(A1)');

        self::assertSame(
            "sku,name,available,threshold\n'=1+1,'@SUM(A1),0,5\n",
            $this->runScript('low-stock-report.php', ['--format=csv'])[1],
        );
    }

    #[Test]
    public function aCarrierThatDoesNotKnowAParcelIsNotAScriptError(): void
    {
        $this->shipmentService()->ship($this->pickedOrder(), null);
        $this->db->execute('DELETE FROM carrier_parcels');
        $this->db->execute("UPDATE shipments SET next_sync_at = '2000-01-01 00:00:00'");

        self::assertSame(
            [0, "Tracking sync: 0 synced, 0 delivered, 1 failed.\n", ''],
            $this->runScript('sync-tracking.php'),
        );
    }

    #[Test]
    public function aSyncThatTheDatabaseStopsIsReportedOnStderr(): void
    {
        $this->clock->set(gmdate('Y-m-d H:i:s', time() - 3 * 86400));
        $orderId = $this->pickedOrder();
        $this->shipmentService()->ship($orderId, null);

        $result = $this->whileRefusing(
            'INSERT ON shipment_events',
            fn (): array => $this->runScript('sync-tracking.php'),
        );

        self::assertSame([
            1,
            "Tracking sync: 0 synced, 0 delivered, 0 failed.\n",
            "Tracking sync failed for 1 shipments, see storage/logs/app.log.\n",
        ], $result);
        self::assertSame(1, $this->shipmentService()->forOrder($orderId)?->shipment->syncAttempts);
    }

    #[Test]
    public function aReservationThatTheDatabaseStopsIsReportedOnStderr(): void
    {
        $id = $this->order(['MUG-1' => 1001]);
        $this->stock->receive(
            $this->products->findByCode('MUG-1')->id ?? 0,
            $this->locations->all()[0]->id,
            1,
            null,
        );

        $result = $this->whileRefusing(
            'INSERT ON order_allocations',
            fn (): array => $this->runScript('retry-on-hold.php'),
        );

        self::assertSame([
            1,
            "Orders on hold reserved: 0.\n",
            "Retry of orders on hold failed for 1 orders, see storage/logs/app.log.\n",
        ], $result);
        self::assertSame(OrderStatus::OnHold, $this->orderStatus($id));
    }

    /** @return array<string, array{string, string}> */
    public static function lockedScripts(): array
    {
        return [
            'tracking sync' => ['sync-tracking.php', 'sync-tracking'],
            'orders on hold' => ['retry-on-hold.php', 'retry-on-hold'],
        ];
    }

    #[Test]
    #[DataProvider('lockedScripts')]
    public function aSecondRunLeavesAtOnce(string $script, string $name): void
    {
        $lock = LockFile::acquire($this->config->storagePath() . '/locks/' . $name . '-' . $this->config->dbName
            . '.lock');
        self::assertNotNull($lock);

        [$exit, $output, $errors] = $this->runScript($script);

        self::assertSame([0, ''], [$exit, $errors]);
        self::assertStringContainsString('still running, nothing to do.', $output);
    }

    /** @return array<string, array{string}> */
    public static function scripts(): array
    {
        return [
            'tracking sync' => ['sync-tracking.php'],
            'orders on hold' => ['retry-on-hold.php'],
            'low stock report' => ['low-stock-report.php'],
        ];
    }

    #[Test]
    #[DataProvider('scripts')]
    public function failsWithACodeWhenTheDatabaseIsDown(string $script): void
    {
        [$exit, $output, $errors] = $this->runScript($script, [], ['DB_HOST' => '127.0.0.1', 'DB_PORT' => '1']);

        self::assertSame(1, $exit);
        self::assertSame('', $output);
        self::assertStringEndsWith("failed: database error 2002\n", $errors);
    }

    /**
     * Runs $fn while the database refuses the given write, as a failing one would.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function whileRefusing(string $write, callable $fn): mixed
    {
        $this->db->connection()->query(
            'CREATE OR REPLACE TRIGGER refuse_write BEFORE ' . $write
            . " FOR EACH ROW SIGNAL SQLSTATE '45000'"
        );
        try {
            return $fn();
        } finally {
            $this->db->connection()->query('DROP TRIGGER IF EXISTS refuse_write');
        }
    }

    /**
     * @param list<string> $arguments
     * @param array<string, string> $environment on top of the current one
     * @return array{int, string, string} exit code, output and errors
     */
    private function runScript(string $script, array $arguments = [], array $environment = []): array
    {
        $process = proc_open(
            [PHP_BINARY, $this->config->rootPath . '/bin/' . $script, ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            [...getenv(), ...$environment],
        );
        self::assertIsResource($process);
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return [proc_close($process), $output, $errors];
    }
}
