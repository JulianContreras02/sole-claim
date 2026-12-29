<?php

// Issues one invoice per paid order. Cron runs it every minute; overlapping or killed runs are fine.

declare(strict_types=1);

use SoleClaim\SoleClaim;
use SoleClaim\Source;
use SoleClaim\Workload;

require __DIR__ . '/../vendor/autoload.php';
require __DIR__ . '/invoicing.php'; // issueInvoice(): one HTTP call with a 2 s timeout

$env = getenv();
$pdo = new PDO($env['DB_DSN'] ?? 'mysql:host=127.0.0.1;dbname=shop;charset=utf8mb4', $env['DB_USER'] ?? 'shop', $env['DB_PASSWORD'] ?? '');
$soleClaim = SoleClaim::usingPdo($pdo);

// Ten calls of 2 s at most, plus their commits, fit in 25 s. The orders of a run that dies come back after 60 s.
$invoicing = new Workload('order-invoices', chunkSize: 10, worstChunkSeconds: 25, leaseSeconds: 60);

// 1. Register: each order gets one row in the control table, no matter how often this runs.
$registration = $soleClaim->register($invoicing, Source::query(
    'SELECT id AS unit_key, store_id AS partition_key, paid_at AS sort_key FROM orders WHERE paid_at > ?',
    [date('Y-m-d', strtotime('-7 days'))],
));
foreach ($registration->invalid as $row) {
    error_log("Order {$row->unitKey} cannot be invoiced: {$row->reason}");
}

// Same $pdo as above: that is what makes step 3 atomic.
$saveInvoice = $pdo->prepare('INSERT INTO invoices (order_id, number) VALUES (?, ?)');

// One store at a time, 45 s at most each (20 + 25). Two runs may work on the same store, never on the same order.
foreach ($soleClaim->claimable($invoicing) as $store) {
    // 2. Claim: run() takes ten orders at a time. While its lease lasts, an order belongs to this run and to no other.
    // After 20 s no new chunk starts; the last one may still take its 25 s.
    $soleClaim->run($invoicing, $store->partition, budgetSeconds: 20, work: function (array $orders) use ($saveInvoice): void {
        foreach ($orders as $order) {
            try {
                // This call repeats if a run dies right after it, so the service gets a key that never changes.
                $number = issueInvoice($order->key, $order->idempotencyKey);
            } catch (RuntimeException $e) {
                $order->fail($e); // Only this one. The next run tries it again; there is no limit of attempts.

                continue;
            }

            // 3. Complete: BEGIN, complete the order if it is still ours, run the closure, COMMIT. Both are saved, or neither.
            if (! $order->complete('invoiced', write: fn() => $saveInvoice->execute([$order->key, $number]))) {
                return; // The lease expired: another run has this order, and may have the rest. Saves nothing and ends this run.
            }
        }
    });
}
