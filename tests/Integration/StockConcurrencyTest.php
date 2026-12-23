<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;

final class StockConcurrencyTest extends InventoryTestCase
{
    /** Units per operation and number of operations of each worker process. */
    private const WORKERS = [
        [-1000, 40],
        [-1000, 40],
        [-1000, 40],
        [-1, 40],
        [3, 10],
        [2, 10],
    ];

    #[Test]
    public function processesSharingAMissingBalanceRowDoNotFail(): void
    {
        $product = $this->product('P-1');
        $location = $this->location('A');

        $workers = [];
        foreach (self::WORKERS as [$change, $times]) {
            $process = proc_open(
                [
                    PHP_BINARY,
                    dirname(__DIR__) . '/Support/stock_worker.php',
                    (string) $product,
                    (string) $location,
                    (string) $change,
                    (string) $times,
                ],
                [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                $pipes,
            );
            self::assertIsResource($process);
            $workers[] = [$process, $pipes, $change, $times];
        }
        foreach ($workers as [, $pipes]) {
            self::assertSame("ready\n", fgets($pipes[1]));
        }
        foreach ($workers as [, $pipes]) {
            fwrite($pipes[0], "go\n");
            fclose($pipes[0]);
        }

        $received = 0;
        $removed = 0;
        $refused = 0;
        foreach ($workers as [$process, $pipes, $change, $times]) {
            $output = (string) stream_get_contents($pipes[1]);
            $problems = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $output . $problems);
            self::assertSame('', $problems);

            $result = json_decode($output, true);
            self::assertIsArray($result, $output);
            self::assertSame([], $result['errors']);
            self::assertSame($times, $result['accepted'] + $result['refused']);

            if ($change > 0) {
                self::assertSame($times, $result['accepted']);
                $received += $change * $result['accepted'];
            } else {
                $removed -= $change * $result['accepted'];
                $refused += $result['refused'];
            }
        }

        // The three workers that remove 1000 units can never succeed.
        self::assertGreaterThanOrEqual(120, $refused);
        self::assertSame([$received - $removed, 0], $this->balance($product, $location));
        $sum = $this->db->fetchOne(
            'SELECT SUM(on_hand_delta) AS total FROM stock_movements WHERE product_id = ? AND location_id = ?',
            [$product, $location],
        );
        self::assertSame($received - $removed, (int) ($sum['total'] ?? 0));
    }
}
