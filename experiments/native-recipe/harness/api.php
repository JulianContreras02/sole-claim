<?php
// Fake third party. One JSON line per event, stamped with this process's clock.
$log = getenv('API_LOG'); $in = json_decode(file_get_contents('php://input'), true) ?? [];
$w = static fn (array $r) => file_put_contents($log, json_encode($r)."\n", FILE_APPEND | LOCK_EX);
if ($_SERVER['REQUEST_URI'] === '/event') { $w(['t' => microtime(true)] + $in); echo '{}'; return; }
$w(['t' => microtime(true), 'type' => 'call'] + $in);
if (file_exists($log.'.down')) { http_response_code(503); return; }
usleep(400_000);
if (in_array(getenv('POISON') ?: '-', $in['keys'], true)) { http_response_code(500); return; }
header('Content-Type: application/json');
echo json_encode(array_combine($in['keys'], array_map(static fn ($k) => 'r-'.$k, $in['keys'])));
