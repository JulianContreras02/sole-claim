<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Webhooks\WebhookSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use SoleClaim\SoleClaim;
use SoleClaim\Unit;
use SoleClaim\Workload;

/** Delivers the pending webhooks of one endpoint. An ordinary job: no base class, no middleware, no failed(). */
final class DeliverWebhooks implements ShouldQueue
{
    use Queueable;

    /**
     * Greater than budgetSeconds + worstChunkSeconds: if it is not, run() refuses to start and says so.
     * Several seconds less than retry_after in config/queue.php (90 by default): nobody checks that one for you.
     */
    public int $timeout = 80;

    public function __construct(private readonly string $endpointId) {}

    /** The only place where the workload is declared: the scheduled task uses it too. */
    public static function workload(): Workload
    {
        // Ten deliveries of 3 s at most, plus their commits.
        return new Workload('webhooks', chunkSize: 10, worstChunkSeconds: 40, leaseSeconds: 120);
    }

    public function handle(SoleClaim $soleClaim, WebhookSender $sender): void
    {
        $soleClaim->run(self::workload(), $this->endpointId, budgetSeconds: 30, work: function (array $deliveries) use ($sender): void {
            foreach ($deliveries as $delivery) {
                try {
                    $status = $sender->send($delivery->key, $delivery->idempotencyKey);
                } catch (ConnectionException $e) {
                    $delivery->fail($e);

                    return; // The endpoint is down: the other deliveries go back untouched and wait for the next job.
                }

                if ($status >= 200 && $status < 300) {
                    $this->close($delivery, 'delivered');
                } elseif (in_array($status, [400, 404, 410], true)) {
                    $this->close($delivery, 'abandoned'); // repeating it would not help
                } else {
                    $delivery->fail("The endpoint answered $status"); // only this one; it comes back, with no limit of attempts
                }
            }
        });
    }

    private function close(Unit $delivery, string $outcome): void
    {
        // Nothing of ours to save, so there is no closure. With local writes it would be complete($outcome, fn () => …).
        if (! $delivery->completeWithoutWriting($outcome)) {
            Log::notice('Another job has this webhook now; it may be delivered twice.', ['delivery' => $delivery->key]);
        }
    }
}
