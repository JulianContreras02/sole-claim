<?php
declare(strict_types=1);
// One repetition: php run.php <arm> <scenario> <mysql|pgsql> <rep> <port> [ablation]
[, $arm, $sc, $eng, $rep, $port] = $argv; $abl = $argv[6] ?? '';
$db = strtolower("t_{$arm}_{$sc}_{$abl}_{$rep}"); $log = "/tmp/h/$eng-$db.log"; @mkdir('/tmp/h');
foreach (['', '.down', '.tick', '.err'] as $s) { @unlink($log.$s); } touch($log); touch($log.'.tick'); if ($sc === 'pause_mid') { touch($log.'.freeze'); }
$my = $eng === 'mysql'; $host = $my ? 'mysql' : 'pgsql'; $user = $my ? 'root' : 'postgres';
$opt = [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION];
$root = new PDO($my ? "mysql:host=$host" : "pgsql:host=$host;dbname=postgres", $user, 'secret', $opt);
$drop = $my ? "DROP DATABASE IF EXISTS $db" : "DROP DATABASE IF EXISTS $db WITH (FORCE)";
$root->exec($drop); $root->exec("CREATE DATABASE $db");
$tz = $sc === 'tz' ? 'America/Bogota' : 'UTC';
$env = ['PATH' => getenv('PATH'), 'HOME' => '/tmp', 'ARM' => $arm, 'ABLATE' => $abl, 'API_PORT' => $port, 'API_LOG' => $log, 'TICK_ERRORS' => $log.'.tick',
    'APP_KEY' => 'base64:'.base64_encode(str_repeat('k', 32)), 'APP_ENV' => 'production', 'APP_TIMEZONE' => $tz, 'TZ' => $tz, 'LOG_CHANNEL' => 'null',
    'DB_CONNECTION' => $eng, 'DB_HOST' => $host, 'DB_PORT' => $my ? '3306' : '5432', 'DB_DATABASE' => $db, 'DB_USERNAME' => $user, 'DB_PASSWORD' => 'secret',
    'QUEUE_CONNECTION' => 'database', 'CACHE_STORE' => 'database', 'DB_QUEUE_RETRY_AFTER' => '8', 'QUEUE_FAILED_DRIVER' => 'null', 'SESSION_DRIVER' => 'array'];
if ($sc === 'poison') { $env['POISON'] = 'a-005'; }
$noTimeout = $sc === 'pause_mid'; if ($noTimeout) { $env['NO_TIMEOUT'] = '1'; }
$procs = [];
$start = function (string $name, array $cmd, bool $skew = false) use (&$procs, $env, $log, $abl): int {
    if ($name === 'api') { $env['PHP_CLI_SERVER_WORKERS'] = '6'; }
    if ($skew) { $env['LD_PRELOAD'] = glob('/usr/lib/*/faketime/libfaketime.so.1')[0]; $env['FAKETIME'] = preg_match('~^ahead(\d+[smh])$~', $abl, $m) ? "+$m[1]" : '+5h'; $env['DONT_FAKE_MONOTONIC'] = '1'; }
    $p = proc_open($cmd, [['file', '/dev/null', 'r'], ['file', $log.'.err', 'a'], ['file', $log.'.err', 'a']], $pipes, '/app', $env);
    $pid = proc_get_status($p)['pid']; $procs[$pid] = [$name, $p, microtime(true), null]; return $pid;
};
$reap = function () use (&$procs): void { foreach ($procs as $pid => &$x) { if ($x[3] === null && ! proc_get_status($x[1])['running']) { $x[3] = microtime(true); } } };
$events = fn (): array => array_map(fn ($l) => json_decode($l, true), file($log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES));
$artisan = ['php', 'artisan'];
$worker = [...$artisan, 'queue:work', '--sleep=0.1', '--tries=1', '--timeout='.($noTimeout ? '0' : '4')];
$mig = proc_open([...$artisan, 'migrate', '--force', '-q'], [1 => ['file', $log.'.err', 'a'], 2 => ['file', $log.'.err', 'a']], $pp, '/app', $env);
if (proc_close($mig) !== 0) { fwrite(STDERR, "migrate failed: ".file_get_contents($log.'.err')); exit(1); }
$pdo = new PDO($my ? "mysql:host=$host;dbname=$db" : "pgsql:host=$host;dbname=$db", $user, 'secret', $opt);
if ($arm === 'library') {   // the same questions for every arm: its table, seen as the one of the recipe
    $pdo->exec('DROP TABLE units');
    $pdo->exec("CREATE VIEW units AS SELECT unit_key, partition_key, CASE state WHEN 'completed' THEN 'done' ELSE state END AS status,
        outcome AS done_by, (SELECT MAX(e.run) FROM effects e WHERE e.unit_key = w.unit_key) AS last_run FROM work_units w");
}
$n = $sc === 'claimrace' ? 4000 : 60; $rows = [];
$one = in_array($sc, ['dup', 'skew_host', 'conn', 'pause_mid'], true);   // one busy partition: the second worker always contends for it
foreach ($one ? ['a'] : ['a', 'b', 'c'] as $p) { for ($i = 1; $i <= ($sc === 'claimrace' ? intdiv($n, 3) : ($one ? 120 : $n)); $i++) { $rows[] = sprintf("('%s-%03d','%s')", $p, $i, $p); } }
foreach (array_chunk($rows, 1000) as $c) { $pdo->exec('INSERT INTO source (unit_key, partition_key) VALUES '.implode(',', $c)); }
$total = count($rows);
$start('api', ['php', '-S', "127.0.0.1:$port", '/recipe/harness/api.php']);
for ($i = 0; $i < 100 && ! @fsockopen('127.0.0.1', (int) $port); $i++) { usleep(50_000); }
$allSkew = $sc === 'skew_app'; $t0 = microtime(true);
$w = [];
if ($sc !== 'claimrace') { $w[1] = $start('worker', $worker, $allSkew); $w[2] = $start('worker', $worker, $allSkew || in_array($sc, ['skew_host', 'skew_kill'], true)); }
for ($i = 0; $i < ($sc === 'claimrace' ? 4 : 1); $i++) { $start('tick', [...$artisan, 'arm:tick'], $allSkew); }
$victim = $tFault = $resume = $up = null; $deadline = $t0 + 45;
$count = fn (string $q): int => (int) $pdo->query($q)->fetchColumn();
while (microtime(true) < $deadline) {
    usleep(30_000); $reap();
    foreach ($w as $k => $pid) { if ($procs[$pid][3] !== null) { $w[$k] = $start('worker', $worker, $allSkew || ($sc === 'skew_host' && $k === 2)); } }
    if ($tFault === null && ! in_array($sc, ['base', 'claimrace', 'skew_host', 'poison'], true)) {
        foreach (array_reverse($events()) as $e) {
            if ($sc === 'pause_mid') { if ($e['type'] !== 'frozen') { continue; } $tFault = microtime(true); foreach ($events() as $c) { if ($c['type'] === 'call' && $c['run'] === $e['run']) { $victim = $c; } } break; }
            if ($e['type'] !== 'call' || microtime(true) - $e['t'] > 0.25 || ! in_array($e['pid'], $w, true)) { continue; }   // a call that is in flight right now
            if ($sc === 'skew_kill' && $e['pid'] !== $w[2]) { continue; }
            $tFault = microtime(true); $victim = $e;
            $conn = array_values(array_filter($events(), fn ($x) => $x['type'] === 'run_start' && $x['run'] === $e['run']))[0]['conn'] ?? null;
            match ($sc) {
                'kill', 'tz', 'skew_app', 'skew_kill' => posix_kill($e['pid'], SIGKILL),
                'pause', 'gone' => posix_kill($e['pid'], SIGSTOP),   // gone: never resumed, like a host that vanished with its connection open
                'down' => touch($log.'.down'),
                'dup' => $pdo->exec('INSERT INTO jobs (queue, payload, attempts, reserved_at, available_at, created_at) SELECT queue, payload, 0, NULL, 0, created_at FROM jobs WHERE reserved_at IS NOT NULL'),
                'conn' => $root->exec($my ? "KILL $conn" : "SELECT pg_terminate_backend($conn)"),
                'lost' => [$pdo->exec('DELETE FROM jobs'), posix_kill($e['pid'], SIGKILL)],
            };
            break;
        }
    }
    // pause: longer than the TTL. pause_mid: wake up exactly while ANOTHER run is calling the API for the same units
    $rival = $sc === 'pause_mid' && $tFault && array_filter($events(), fn ($e) => $e['type'] === 'call' && $e['run'] !== $victim['run'] && in_array($victim['keys'][0], $e['keys'], true));
    if (str_starts_with($sc, 'pause') && $tFault && ! $resume && ($rival || microtime(true) - $tFault > ($sc === 'pause_mid' ? 16 : 9))) { posix_kill($victim['pid'], SIGCONT); $resume = microtime(true); }
    if ($sc === 'down' && $tFault && ! $up && microtime(true) - $tFault > 5) { unlink($log.'.down'); $up = microtime(true); }
    $final = $sc === 'claimrace' ? $count('SELECT COUNT(*) FROM units') : $count("SELECT COUNT(*) FROM units WHERE status = 'done'");
    if ($final >= $total && (! str_starts_with($sc, 'pause') || $resume)) { break; }
}
$tEnd = microtime(true); usleep(1_200_000); $reap();   // let late writers write
foreach ($procs as $pid => $x) { if ($x[0] === 'api') { exec("pkill -KILL -P $pid"); } if ($x[3] === null) { posix_kill($pid, SIGKILL); } }
usleep(100_000); foreach ($procs as $pid => $x) { if ($x[3] === null) { $procs[$pid][3] = INF; } }
// runs as intervals on the API's clock; a run with no end lasts until its process died
$runs = $calls = [];
foreach ($events() as $e) {
    if ($e['type'] === 'run_start') { $runs[$e['run']] = ['p' => $e['partition'], 's' => $e['t'], 'e' => $procs[$e['pid']][3] ?? INF]; }
    elseif ($e['type'] === 'run_end') { $runs[$e['run']]['e'] = $e['t']; }
    elseif ($e['type'] === 'call') { foreach ($e['keys'] as $k) { $calls[$k][] = $e['run']; } }
}
$overlap = 0; $list = array_values($runs);
foreach ($list as $i => $a) { foreach (array_slice($list, $i + 1) as $b) { if ($a['p'] === $b['p'] && $a['s'] < $b['e'] && $b['s'] < $a['e']) { $overlap++; } } }
$healthy = $sc === 'poison' ? " AND unit_key <> 'a-005'" : '';
$out = ['arm' => $arm, 'abl' => $abl, 'sc' => $sc, 'eng' => $eng, 'rep' => (int) $rep, 'fault' => $tFault !== null,
    'unfinished' => $total - $count($sc === 'claimrace' ? 'SELECT COUNT(*) FROM units' : "SELECT COUNT(*) FROM units WHERE status = 'done'") - ($sc === 'poison' ? 1 : 0),
    'dup_claims' => $count('SELECT COUNT(*) - COUNT(DISTINCT unit_key) FROM units'),
    'double_effects' => $count('SELECT COUNT(*) - COUNT(DISTINCT unit_key) FROM effects'),
    'lost_effects' => $count("SELECT COUNT(*) FROM units u WHERE status = 'done' AND NOT EXISTS (SELECT 1 FROM effects e WHERE e.unit_key = u.unit_key)"),
    'stale_writes' => $count("SELECT COUNT(*) FROM units WHERE status = 'done' AND done_by <> last_run"),
    'units_called_twice' => count(array_filter($calls, fn ($r) => count($r) > 1)), 'overlapping_runs' => $overlap,
    'tick_errors' => count(file($log.'.tick')), 'secs' => round($tEnd - $t0, 1), 'recovery' => $tFault ? round($tEnd - $tFault, 1) : null];
file_put_contents(getenv('OUT') ?: '/app/results.jsonl', json_encode($out)."\n", FILE_APPEND | LOCK_EX);
echo json_encode($out), "\n";
$pdo = null; $root->exec($drop);
if (! getenv('KEEP')) { foreach (['', '.err'] as $s) { if ($out['tick_errors'] === 0) { @unlink($log.$s); } } }
