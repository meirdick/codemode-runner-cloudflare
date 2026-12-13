<?php

declare(strict_types=1);

use CodeMode\Testing\ConformanceCase;
use CodeMode\Testing\ConformanceCases;
use CodeMode\Workerd\Bridge;

// The conformance cases on the deployed Worker (group "hosted"): the three
// variants of the Cloudflare runner (websocket with a new connection for
// each run, websocket with a kept connection, replay). Each run loads at
// least one Dynamic Worker ($0.002); the ledger in .cache/cloudflare counts
// them.

$cases = [];
foreach (ConformanceCases::all() as $case) {
    $cases[$case->name] = [$case];
}

$variants = [];
foreach (cloudflareBridges() as $name => [$bridge]) {
    $variants[$name] = [$bridge, false];
    if ($bridge === Bridge::WebSocket) {
        $variants["{$name} kept"] = [$bridge, true];
    }
}

it('passes the conformance case on Cloudflare', function (Bridge $bridge, bool $keep, ConformanceCase $case) {
    static $runners = [];
    $runner = $runners[$bridge->value.($keep ? '-kept' : '')] ??= hostedRunner($bridge, $keep, 'v1 hosted conformance');

    expect($case->check($runner))->toBe([]);
})->with($variants)->with($cases)->group('hosted');
