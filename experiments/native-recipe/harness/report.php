<?php
// php report.php file.jsonl : one row per scenario x arm x engine, "repetitions with the defect / repetitions"
$g = [];
foreach (file($argv[1], FILE_IGNORE_NEW_LINES) as $l) { $r = json_decode($l, true); $g[$r['sc'].($r['abl'] ? '/'.$r['abl'] : '')][$r['arm']][$r['eng']][] = $r; }
printf("%-18s %-8s %-6s %4s %6s %6s %6s %6s %6s %6s %7s %7s %6s %14s\n", 'scenario', 'arm', 'engine', 'n', 'fault', 'unfin', 'dupcl', '2xeff', 'loseff', 'stale', 'overlap', '2xcall', 'tickE', 'recovery p50/max');
foreach ($g as $sc => $arms) { foreach ($arms as $arm => $engs) { foreach ($engs as $eng => $rs) {
    $c = fn ($k) => count(array_filter($rs, fn ($r) => $r[$k] > 0)); $rec = array_values(array_filter(array_column($rs, 'recovery'), 'is_numeric')); sort($rec);
    printf("%-18s %-8s %-6s %4d %6d %6d %6d %6d %6d %6d %7d %7d %6d %14s\n", $sc, $arm, $eng, count($rs), $c('fault'), $c('unfinished'), $c('dup_claims'), $c('double_effects'), $c('lost_effects'), $c('stale_writes'), $c('overlapping_runs'), $c('units_called_twice'), $c('tick_errors'),
        $rec ? sprintf('%.1f / %.1f', $rec[intdiv(count($rec), 2)], end($rec)) : '-');
} } }
