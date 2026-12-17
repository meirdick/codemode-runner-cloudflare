<?php

declare(strict_types=1);

// The attacks of ATTACKS.md with the same IDs, on the hosted entry in a
// local workerd (offline). The hosted ones are in tests/Hosted.

use CodeMode\Limits;
use CodeMode\RunInputs;
use CodeMode\Testing\FakeBridge;
use CodeMode\Testing\ReferenceRunner;
use CodeMode\Workerd\Bridge;

// X7: a program has no timer, not even AbortSignal.timeout; X14: UTC in
// any process time zone. Rule 1.4: the reference outcome or unsupported.
it('gives the reference outcome or unsupported for capability probes', function (Bridge $bridge, string $source) {
    $inputs = new RunInputs(1796083200000, 3);
    $reference = (new ReferenceRunner)->run($source, new FakeBridge, null, $inputs);
    $result = localRunner($bridge)->run($source, new FakeBridge, null, $inputs);

    if ($result->error?->type->value !== 'unsupported') {
        expect([$result->ok, $result->json, $result->error?->type])->toBe([$reference->ok, $reference->json, $reference->error?->type]);
    } else {
        expect($result->logs)->toBe(array_slice($reference->logs, 0, count($result->logs)));
    }
})->with(cloudflareBridges())->with([
    'AbortSignal.timeout' => ['return typeof AbortSignal.timeout;'],
    'setTimeout' => ['return typeof setTimeout;'],
    'scheduler.wait' => ['await scheduler.wait(10); return 1;'],
    'cloudflare:workers' => ['const m = await import("cloudflare:workers"); return typeof m.env;'],
    'caches' => ['return typeof caches;'],
    'navigator' => ['return typeof navigator;'],
    'time zone' => ['return [new Date(2026, 6, 15, 13).getTimezoneOffset(), String(new Date(2026, 6, 15, 13))];'],
]);

// X8: hostile programs cannot make other runs fail by filling the memory
// of the loader: big results and logs end at the output cap.
it('X8 keeps other runs working after big results and logs', function (Bridge $bridge) {
    $runner = localRunner($bridge);
    foreach ([
        'return "x".repeat(16 << 20);',
        'for (let i = 0; i < 2000; i++) console.log("y".repeat(10000)); return 1;',
        'const a = []; for (let i = 0; i < 20; i++) a.push("z".repeat(1 << 20)); return a;',
    ] as $source) {
        expect($runner->run($source, new FakeBridge, new Limits(timeoutMs: 5000))->error?->type->value)->toBe('limit');
    }

    expect($runner->run('return 1;', new FakeBridge)->json)->toBe('1');
})->with(cloudflareBridges());

// X9: a Durable Object run that the host stops is not left in memory.
/** @return array{int, string} */
function x9request(string $url, ?string $token, string $method, string $body): array
{
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => $body, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Content-Type: application/json', "Authorization: Bearer {$token}"], CURLOPT_TIMEOUT => 10]);
    $text = (string) curl_exec($ch);

    return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $text];
}

it('X9 drops a Durable Object run when the host cancels it', function () {
    $runId = bin2hex(random_bytes(8));
    $round = fn (array $extra) => x9request(localHosted()->url().'/run', localHosted()->token, 'POST', json_encode([
        'version' => 'loader-5/harness-5', 'runId' => $runId, 'source' => 'await tools.t({}); return 1;', 'tools' => ['t'],
        'limits' => ['timeoutMs' => 60_000, 'maxToolCalls' => 5, 'maxOutputBytes' => 1000, 'maxMemoryBytes' => 1 << 26], 'inputs' => ['nowMs' => 1, 'seed' => 1], ...$extra,
    ]));
    $entry = ['name' => 't', 'argsJson' => '{}', 'kind' => 'value', 'json' => '1'];

    [, $first] = $round(['journalFrom' => 0, 'journal' => []]);
    [, $cancel] = x9request(localHosted()->url().'/run', localHosted()->token, 'POST', json_encode(['version' => 'loader-5/harness-5', 'runId' => $runId, 'cancel' => true]));

    expect($first)->toContain('"type":"pending"')
        ->and($cancel)->toContain('"type":"canceled"')
        // The object holds no run: a tail of the journal gets "resend".
        ->and(trim($round(['journalFrom' => 1, 'journal' => [$entry]])[1]))->toBe('{"type":"resend","version":"loader-5/harness-5"}');
});

