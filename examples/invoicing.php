<?php

declare(strict_types=1);

/**
 * @return string the invoice number
 *
 * @throws RuntimeException the order was rejected, or the service did not answer
 */
function issueInvoice(string $orderId, string $idempotencyKey): string
{
    $curl = curl_init((getenv()['INVOICING_URL'] ?? 'https://invoicing.example') . '/orders/' . rawurlencode($orderId));
    curl_setopt_array($curl, [
        CURLOPT_POST => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FAILONERROR => true,
        CURLOPT_TIMEOUT => 2,
        CURLOPT_HTTPHEADER => ["Idempotency-Key: $idempotencyKey"],
    ]);
    $number = curl_exec($curl);

    return is_string($number) ? $number : throw new RuntimeException('Invoicing: ' . curl_error($curl));
}
