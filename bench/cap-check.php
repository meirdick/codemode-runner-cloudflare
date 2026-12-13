<?php

// The daily cap on the deployed Worker (rule 12.11): reads the count on
// /health, makes sequential starts on a new connection, a kept connection
// and the replay bridge, reads the count again, and prints the cost of the
// cap check (capMs of each `started` message) and the start time
// (stats.startMs). Each start loads 1 Dynamic Worker ($0.002); the ledger
// in .cache/cloudflare counts them (tests/Pest.php, LedgerRunner).
//
//   CODEMODE_LEDGER_WHO=me php bench/cap-check.php [new=60] [kept=20] [replay=10]

declare(strict_types=1);

require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/tests/Pest.php';

use CodeMode\Cloudflare\CloudflareRunner;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Testing\FakeBridge;
use CodeMode\Workerd\Bridge;

/** @param list<int|float> $xs */
function capStats(array $xs): array
{
    if ($xs === []) {
        return ['n' => 0];
    }
    sort($xs);
    $at = fn (float $p) => $xs[max(0, (int) ceil($p * count($xs)) - 1)];

    return ['n' => count($xs), 'median' => $at(0.5), 'p95' => $at(0.95), 'max' => end($xs), 'zero' => count(array_filter($xs, fn ($x) => $x == 0))];
}

$config = hostedConfig();
$plain = new CloudflareRunner($config['url'], $config['token'], Bridge::WebSocket);
$counts = ['new' => (int) ($argv[1] ?? 60), 'kept' => (int) ($argv[2] ?? 20), 'replay' => (int) ($argv[3] ?? 10)];
$out = ['from' => gmdate('Y-m-d\TH:i:s\Z'), 'before' => $plain->dailyCap()];
$starts = 0;
$refused = 0;
foreach ($counts as $variant => $n) {
    [$bridge, $keep] = match ($variant) {
        'new' => [Bridge::WebSocket, false],
        'kept' => [Bridge::WebSocket, true],
        'replay' => [Bridge::Replay, false],
    };
    $runner = $keep ? hostedRunner($bridge, true, "cap check {$variant}") : null;
    $cap = [];
    $start = [];
    for ($i = 0; $i < $n; $i++) {
        $r = $runner ?? hostedRunner($bridge, false, "cap check {$variant}");
        $before = count($r->runner->capTimes());
        try {
            $result = $r->run('return 1;', new FakeBridge);
            $start[] = $result->stats['startMs'] ?? null;
        } catch (RunnerUnavailable $e) {
            $refused++;
        }
        $taken = array_slice($r->runner->capTimes(), $before);
        $starts += max(1, count($taken));
        array_push($cap, ...$taken);
        if ($runner === null) {
            $r->close();
        }
    }
    $runner?->close();
    $out[$variant] = ['capMs' => capStats($cap), 'startMs' => capStats(array_values(array_filter($start, fn ($x) => $x !== null))), 'capMsAll' => $cap];
}
$out['to'] = gmdate('Y-m-d\TH:i:s\Z');
$out['starts'] = $starts;
$out['refused'] = $refused;
// The adds of the last starts may still be in flight.
usleep(500_000);
$out['after'] = $plain->dailyCap();
echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES), "\n";
