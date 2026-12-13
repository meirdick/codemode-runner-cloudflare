<?php

// Latency of the deployed Cloudflare runner from this machine: a trivial
// run and a run with 10 tool calls, median and p95, on each variant. The
// programs and the method are the ones of runner-workerd/bench/timing.php.
// Each run loads 1 Dynamic Worker ($0.002); the ledger in .cache/cloudflare
// counts them (tests/Pest.php, LedgerRunner).
//
//   php bench/timing.php [n=20]

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/tests/Pest.php';
require dirname(__DIR__, 2).'/runner-workerd/bench/timing.php';

use CodeMode\Workerd\Bridge;

$n = (int) ($argv[1] ?? 20);
$out = ['n' => $n, 'date' => gmdate('c')];
foreach (['websocket, new connection' => [Bridge::WebSocket, false], 'websocket, kept connection' => [Bridge::WebSocket, true], 'replay' => [Bridge::Replay, false]] as $variant => [$bridge, $keep]) {
    $out[$variant] = timeRunner(hostedRunner($bridge, $keep, 'v1 timing'), $n, 3);
}
echo json_encode($out, JSON_PRETTY_PRINT), "\n";
