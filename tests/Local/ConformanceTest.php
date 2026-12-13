<?php

declare(strict_types=1);

use CodeMode\Testing\ConformanceCase;
use CodeMode\Testing\ConformanceCases;
use CodeMode\Workerd\Bridge;

// The conformance cases through the hosted entry (hosted.js and the
// Durable Object) in a local workerd: the code that the deploy runs, offline.
// The variants of the Cloudflare runner are the hosted ones
// (tests/Hosted/ConformanceTest.php). Local workerd has no CPU and no memory
// limit for each isolate (README, F7): a busy program blocks it, and a heap
// past --max-old-space-size kills the whole process. So the two cases of
// those limits run only on Cloudflare.
const PLATFORM_LIMIT_CASES = ['infinite-loop-hits-limit', 'memory-cap'];

$cases = [];
foreach (ConformanceCases::all() as $case) {
    if (! in_array($case->name, PLATFORM_LIMIT_CASES, true)) {
        $cases[$case->name] = [$case];
    }
}

it('passes the conformance case through the local hosted entry', function (Bridge $bridge, bool $keep, ConformanceCase $case) {
    static $runners = [];
    $runner = $runners[$bridge->value.$keep] ??= localRunner($bridge, $keep);

    expect($case->check($runner))->toBe([]);
})->with([
    'websocket' => [Bridge::WebSocket, false],
    'websocket, kept connection' => [Bridge::WebSocket, true],
    'replay' => [Bridge::Replay, false],
])->with($cases);

it('names the cases that run only on Cloudflare', function () {
    $names = array_map(fn (ConformanceCase $c) => $c->name, ConformanceCases::all());

    expect(array_intersect(PLATFORM_LIMIT_CASES, $names))->toBe(PLATFORM_LIMIT_CASES);
});
