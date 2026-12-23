<?php

declare(strict_types=1);

use App\Jobs\DeliverWebhooks;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schedule;
use SoleClaim\SoleClaim;
use SoleClaim\Source;

// This task is what recovers the work of dead workers: raising $tries on the job does not replace it.
Schedule::call(function (SoleClaim $soleClaim): void {
    $registration = $soleClaim->register(DeliverWebhooks::workload(), Source::query(
        "SELECT CONCAT(e.id, ':', s.id) AS unit_key, s.endpoint_id AS partition_key, e.created_at AS sort_key
           FROM events e JOIN subscriptions s ON s.event_type = e.type AND s.active
          WHERE e.created_at > ?",
        [now()->subDays(3)->toDateTimeString()],
    ));

    if ($registration->invalid !== []) {
        Log::warning('Some webhooks cannot be registered.', ['rows' => $registration->invalid]);
    }

    foreach ($soleClaim->claimable(DeliverWebhooks::workload()) as $endpoint) {
        DeliverWebhooks::dispatch($endpoint->partition);
    }
})->everyMinute()->name('deliver-webhooks');
