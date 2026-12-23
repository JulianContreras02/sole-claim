<?php

declare(strict_types=1);

namespace App\Webhooks;

use Illuminate\Support\Facades\Http;

final class WebhookSender
{
    /** @return int the HTTP status of the receiver */
    public function send(string $deliveryKey, string $idempotencyKey): int
    {
        [$eventId, $subscriptionId] = explode(':', $deliveryKey) + ['', ''];

        return Http::connectTimeout(1)->timeout(3)
            ->withHeader('Idempotency-Key', $idempotencyKey)
            ->post("https://hooks.example/subscriptions/$subscriptionId", ['event' => $eventId])
            ->status();
    }
}
