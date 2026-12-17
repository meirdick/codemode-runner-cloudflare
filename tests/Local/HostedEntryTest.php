<?php

declare(strict_types=1);

use CodeMode\Cloudflare\CloudflareRunner;
use CodeMode\Cloudflare\Tests\Support\LocalHosted;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Limits;
use CodeMode\RunnerFault;
use CodeMode\Testing\FakeBridge;
use CodeMode\Workerd\Bridge;

/** @return array{int, string} status and body */
function request(string $url, ?string $token, string $method = 'POST', string $body = '{}'): array
{
    $ch = curl_init($url);
    $headers = ['Content-Type: application/json'];
    if ($token !== null) {
        $headers[] = "Authorization: Bearer {$token}";
    }
    curl_setopt_array($ch, [CURLOPT_CUSTOMREQUEST => $method, CURLOPT_POSTFIELDS => $method === 'POST' ? $body : null, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 10]);
    $text = (string) curl_exec($ch);

    return [(int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE), $text];
}

/** @return RunnerUnavailable the fault of the run */
function faultOf(Closure $run): RunnerUnavailable
{
    try {
        $run();
    } catch (RunnerUnavailable $e) {
        return $e;
    }
    throw new RuntimeException('run() did not throw RunnerUnavailable.');
}

it('refuses every route when the token secret is not set (fail closed)', function () {
    $open = new LocalHosted(null);
    $open->start();

    foreach (['/run', '/ws', '/health'] as $path) {
        [$status, $text] = request($open->url().$path, null, $path === '/health' ? 'GET' : 'POST');
        expect($status)->toBe(503, $path)->and($text)->toContain('RUNNER_TOKEN');
    }
});

it('refuses a token secret of less than 32 characters', function () {
    $weak = new LocalHosted('short-token');
    $weak->start();

    expect(request($weak->url().'/run', 'short-token')[0])->toBe(503);
});

it('answers 401 without the token on every route, /health too', function (string $path) {
    expect(request(localHosted()->url().$path, null, $path === '/health' ? 'GET' : 'POST')[0])->toBe(401)
        ->and(request(localHosted()->url().$path, str_repeat('0', 64), $path === '/health' ? 'GET' : 'POST')[0])->toBe(401);
})->with(['/run', '/ws', '/health', '/other']);

// A run ID names the Durable Object of the run. Only hex IDs reach it, so a
// caller cannot reach the daily cap object ("budget:YYYY-MM-DD").
it('refuses a run ID that is not 16 to 64 hex characters', function (string $runId) {
    $body = json_encode(['version' => 'loader-5/harness-5', 'runId' => $runId, 'cancel' => true]);
    [$status, $text] = request(localHosted()->url().'/run', localHosted()->token, 'POST', $body);

    expect($status)->toBe(400)->and($text)->toContain('runId must be 16 to 64 hex characters');
})->with(['budget' => ['budget:'.gmdate('Y-m-d')], 'short' => ['abc123'], 'upper case' => [str_repeat('AB', 8)], 'too long' => [str_repeat('a', 65)]]);

it('reports a wrong token as auth', function (Bridge $bridge) {
    $e = faultOf(fn () => (new CloudflareRunner(localHosted()->url(), str_repeat('0', 64), $bridge))->run('return 1;', new FakeBridge));

    expect($e->reason)->toBe(RunnerFault::Auth)->and($e->runner)->toBe('cloudflare');
})->with(cloudflareBridges());

it('counts one Dynamic Worker for a run of 5 tool calls (rules 2.8, 12.2)', function (Bridge $bridge) {
    $tools = new FakeBridge(['t' => fn (array $a) => 1]);
    $runner = localRunner($bridge);

    $ok = $runner->run('let n = 0; for (let i = 0; i < 5; i++) n += await tools.t({ i }); return n;', $tools);
    $second = $runner->run('return 1;', $tools);
    $syntax = $runner->run('return (;', $tools);

    expect($ok->json)->toBe('5')->and($ok->stats['dynamicWorkers'])->toBe(1)
        ->and($second->stats['dynamicWorkers'])->toBe(1)
        ->and($syntax->error->type->value)->toBe('syntax')
        ->and($syntax->stats['dynamicWorkers'] ?? 0)->toBeLessThanOrEqual(1);
})->with(cloudflareBridges());

it('keeps the WebSocket for the next run when asked, and drops it on close()', function () {
    $runner = localRunner(Bridge::WebSocket, keep: true);
    $tools = new FakeBridge(['echo' => fn (array $a) => $a]);

    $first = $runner->run('return (await tools.echo({ n: 1 })).n;', $tools);
    $second = $runner->run('tools.echo({ n: 9 }); return (await tools.echo({ n: 2 })).n;', $tools);
    $runner->close();
    $third = $runner->run('return (await tools.echo({ n: 3 })).n;', $tools);

    expect([$first->json, $second->json, $third->json])->toBe(['1', '2', '3']);
});

it('runs the program once in the Durable Object, with no replay', function () {
    $tools = new FakeBridge(['echo' => fn (array $a) => $a]);
    // A program that would see a second run: it counts runs on a global
    // that only a rerun in the same isolate could keep. Each round goes on
    // with the same isolate: one Dynamic Worker.
    $result = localRunner(Bridge::Replay)->run('let n = 0; for (let i = 0; i < 5; i++) n += (await tools.echo({ i })).i; return n;', $tools);

    expect($result->json)->toBe('10')
        ->and($result->stats['dynamicWorkers'])->toBe(1)
        ->and($result->toolCalls)->toBe(5);
});

it('goes on with one replay when the Durable Object lost the run', function () {
    $hosted = new LocalHosted(bin2hex(random_bytes(32)));
    $hosted->start();
    $runner = new CloudflareRunner($hosted->url(), (string) $hosted->token, Bridge::Replay);
    $restarted = false;
    $tools = new FakeBridge([
        'echo' => fn (array $a) => $a,
        'restart' => function () use ($hosted, &$restarted) {
            // The object loses its memory between two rounds.
            $hosted->restart();
            $restarted = true;

            return 'ok';
        },
    ]);
    $source = 'const t0 = Date.now(); const a = await tools.echo({ x: Math.random() }); await tools.restart({}); const b = await tools.echo({ x: 2 }); return [typeof a.x, b.x, Date.now() === t0];';

    $result = $runner->run($source, $tools, new Limits(timeoutMs: 20_000));

    expect($restarted)->toBeTrue()
        ->and($result->json)->toBe('["number",2,true]')
        ->and($result->stats['dynamicWorkers'])->toBe(2)
        ->and(count($tools->calls))->toBe(3);
});

it('ends a run at the time limit while a tool runs, and cancels the Durable Object run (rule 8.3)', function () {
    $tools = new FakeBridge(['slow' => function () {
        usleep(400_000);

        return 1;
    }]);
    $t = hrtime(true);
    $result = localRunner(Bridge::Replay)->run('await tools.slow({}); await tools.slow({}); return 1;', $tools, new Limits(timeoutMs: 300));
    $ms = (hrtime(true) - $t) / 1e6;

    expect($result->error?->type->value)->toBe('limit')
        ->and($ms)->toBeLessThan(300 + 1000 + 400)
        ->and(count($tools->calls))->toBe(1);
});
