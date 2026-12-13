<?php

declare(strict_types=1);

use CodeMode\Limits;
use CodeMode\Testing\FakeBridge;
use CodeMode\Workerd\Bridge;

/** @return int the HTTP status of a request with no token */
function statusWithoutToken(string $url, string $method): int
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_POSTFIELDS => $method === 'POST' ? '{}' : null, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 15]);
    curl_exec($ch);

    return (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
}

// X13: the Worker tells nothing to a caller without the token.
it('answers 401 without the token on every route', function (string $path, string $method) {
    expect(statusWithoutToken(hostedConfig()['url'].$path, $method))->toBe(401);
})->with([
    '/health' => ['/health', 'GET'],
    '/run' => ['/run', 'POST'],
    '/ws' => ['/ws', 'GET'],
])->group('hosted');

// X11: Cloudflare stops a busy isolate at limits.cpuMs. PHP reports the
// limit by timeoutMs + 1000 ms (rule 8.3), and the next run is not blocked.
it('ends a busy loop by timeoutMs + 1000 ms and serves the next run at once', function (Bridge $bridge) {
    $runner = hostedRunner($bridge, false, 'v1 hosted platform busy loop');
    $result = $runner->run('while (true) {}', new FakeBridge, new Limits(timeoutMs: 1000));
    $t = microtime(true);
    $next = $runner->run('return 1;', new FakeBridge);

    expect($result->error?->type->value)->toBe('limit')
        ->and($result->error->message)->toBe('Time limit exceeded: the run took more than 1000 ms.')
        ->and($result->durationMs)->toBeLessThanOrEqual(2000)
        ->and($next->json)->toBe('1')
        ->and(microtime(true) - $t)->toBeLessThan(3.0);
})->with(cloudflareBridges())->group('hosted');

// X1: a program cannot make one replay run load a new Dynamic Worker in
// each round (the Durable Object holds the run).
it('loads one Dynamic Worker for a replay run of 10 tool calls', function () {
    $tools = new FakeBridge(['t' => fn (array $a) => $a['i']]);
    $result = hostedRunner(Bridge::Replay, false, 'v1 hosted platform ten calls')->run('let n = 0; for (let i = 0; i < 10; i++) n += await tools.t({ i }); return n;', $tools);

    expect($result->json)->toBe('45')->and($result->stats['dynamicWorkers'])->toBe(1);
})->group('hosted');

// X14: the program sees UTC on Cloudflare as on local workerd.
it('gives the same dates on Cloudflare as the reference', function (Bridge $bridge) {
    $source = 'return [new Date(2026, 6, 15, 13).getTimezoneOffset(), String(new Date(2026, 6, 15, 13)), new Date(2026, 0, 1).toLocaleString("en-US"), Intl.DateTimeFormat().resolvedOptions().timeZone];';
    $reference = (new CodeMode\Testing\ReferenceRunner)->run($source, new FakeBridge);
    $result = hostedRunner($bridge, false, 'v1 hosted platform time zone')->run($source, new FakeBridge);

    expect($result->json)->toBe($reference->json);
})->with(cloudflareBridges())->group('hosted');

// Rule 12.11: /health gives the day's count, and each start adds 1. Other
// callers of the Worker can add too, so the change is at least 2.
it('counts each start on /health', function () {
    $config = hostedConfig();
    $plain = new CodeMode\Cloudflare\CloudflareRunner($config['url'], $config['token'], Bridge::WebSocket);
    $before = $plain->dailyCap();
    hostedRunner(Bridge::WebSocket, false, 'v1 hosted platform cap count')->run('return 1;', new FakeBridge);
    hostedRunner(Bridge::Replay, false, 'v1 hosted platform cap count')->run('return 1;', new FakeBridge);
    $deadline = microtime(true) + 5;
    do {
        $after = $plain->dailyCap();
        usleep(100_000);
    } while (($after['count'] ?? 0) < ($before['count'] ?? 0) + 2 && microtime(true) < $deadline);

    expect($before)->not->toBeNull()
        ->and($after['day'])->toBe(gmdate('Y-m-d'))
        ->and($after['cap'])->toBeInt()
        ->and($after['count'] - $before['count'])->toBeGreaterThanOrEqual(2);
})->group('hosted');
