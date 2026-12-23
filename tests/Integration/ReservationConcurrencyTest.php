<?php

declare(strict_types=1);

namespace MiniWms\Tests\Integration;

use PHPUnit\Framework\Attributes\Test;

final class ReservationConcurrencyTest extends OrderTestCase
{
    #[Test]
    public function processesReservingScarceStockNeverOversell(): void
    {
        $mug = $this->product('MUG-1');
        $pen = $this->product('PEN-1');
        $first = $this->location('A');
        $second = $this->location('B');

        // 30 orders of 3 of each product. Lines are entered in both orders of the two products.
        $orderIds = [];
        for ($i = 0; $i < 30; $i++) {
            $orderIds[] = $this->order($i % 2 === 0 ? ['MUG-1' => 3, 'PEN-1' => 3] : ['PEN-1' => 3, 'MUG-1' => 3]);
        }
        $this->db->execute("UPDATE orders SET status = 'new'");
        // Enough for exactly 6 of them.
        $this->stock->receive($mug, $first, 10, null);
        $this->stock->receive($mug, $second, 10, null);
        $this->stock->receive($pen, $second, 10, null);
        $this->stock->receive($pen, $first, 10, null);

        // Two workers share each group of 10 orders, one of them going backwards.
        $workers = [];
        foreach (array_chunk($orderIds, 10) as $group) {
            foreach ([$group, array_reverse($group)] as $ids) {
                $process = proc_open(
                    [PHP_BINARY, dirname(__DIR__) . '/Support/order_worker.php', ...array_map('strval', $ids)],
                    [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
                    $pipes,
                );
                self::assertIsResource($process);
                $workers[] = [$process, $pipes];
            }
        }
        foreach ($workers as [, $pipes]) {
            self::assertSame("ready\n", fgets($pipes[1]));
        }
        foreach ($workers as [, $pipes]) {
            fwrite($pipes[0], "go\n");
            fclose($pipes[0]);
        }

        $reserved = 0;
        foreach ($workers as [$process, $pipes]) {
            $output = (string) stream_get_contents($pipes[1]);
            $problems = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            self::assertSame(0, proc_close($process), $output . $problems);
            self::assertSame('', $problems);

            $result = json_decode($output, true);
            self::assertIsArray($result, $output);
            self::assertSame([], $result['errors']);
            self::assertSame(10, $result['reserved'] + $result['short'] + $result['taken']);
            $reserved += $result['reserved'];
        }

        self::assertSame(6, $reserved);
        $counts = $this->orders->countByStatus();
        self::assertSame([0, 6, 24], [$counts['new'], $counts['reserved'], $counts['on_hold']]);
        $held = $this->db->fetchAll(
            'SELECT SUM(on_hand) AS on_hand, SUM(reserved) AS reserved FROM stock GROUP BY product_id'
        );
        foreach ($held as $row) {
            self::assertSame([20, 18], [(int) $row['on_hand'], (int) $row['reserved']]);
        }
        $this->assertLedgerHolds();
    }
}
