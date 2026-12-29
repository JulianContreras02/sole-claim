<?php

declare(strict_types=1);

// The invoicing service of examples/, for `php -S`. It rejects the order 2 the first time and writes down what it is asked.

['REQUEST_URI' => $uri, 'HTTP_IDEMPOTENCY_KEY' => $key] = $_SERVER;
assert(is_string($uri) && is_string($key));
$order = basename($uri);
$log = (string) getenv('INVOICING_LOG');
$known = is_file($log) ? (string) file_get_contents($log) : '';
file_put_contents($log, "$order $key\n", FILE_APPEND);

if ($order === '2' && ! str_contains($known, '2 ')) {
    http_response_code(503);
} else {
    echo "INV-$order";
}
