<?php

declare(strict_types=1);

use CodeMode\Cloudflare\CloudflareRunner;
use CodeMode\Cloudflare\Tests\Support\LocalHosted;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\RunnerFault;
use CodeMode\Testing\FakeBridge;
use CodeMode\Workerd\Bridge;
use CodeMode\Workerd\Protocol;

// Rule 12.11: the loader adds 1 to the day's count for each start, a
// refused start too. The first start of a loader isolate in a UTC day waits
// for the counter; a later start is refused when the count that the isolate
// knows, plus its own starts with no answer from the counter (waiting starts
// too), reaches the cap. Local workerd has one loader isolate, and in one
// loader isolate no start passes the cap. /health gives the count.
// tests/Unit/DailyCapLogicTest.php of runner-workerd tests the same code in
// node, with a counter that fails.

function capRunner(LocalHosted $hosted, Bridge $bridge = Bridge::WebSocket, bool $keep = false): CloudflareRunner
{
    return new CloudflareRunner($hosted->url(), (string) $hosted->token, $bridge, $keep);
}

/** The count on /health, after the adds in flight have landed. */
function capOnHealth(LocalHosted $hosted, int $atLeast = 0): array
{
    $deadline = microtime(true) + 2;
    do {
        $cap = capRunner($hosted)->dailyCap();
        if ($cap !== null && $cap['count'] >= $atLeast) {
            return $cap;
        }
        usleep(20_000);
    } while (microtime(true) < $deadline);

    return $cap ?? [];
}

it('refuses every run with capacity at a daily cap of 0', function (Bridge $bridge) {
    $hosted = new LocalHosted(bin2hex(random_bytes(32)), dailyCap: 0);
    $hosted->start();
    try {
        capRunner($hosted, $bridge)->run('return 1;', new FakeBridge);
    } catch (RunnerUnavailable $e) {
        expect($e->reason)->toBe(RunnerFault::Capacity)->and($e->getMessage())->toContain('MAX_DYNAMIC_WORKERS_PER_DAY');

        return;
    }
    throw new RuntimeException('no fault');
})->with(cloudflareBridges());

it('allows exactly the cap and counts each start, refused starts too', function () {
    // Cap 25: runs 1 to 25 pass. Each later run is refused once: a refusal
    // of the daily cap is not retried (rule 12.10), so 30 runs make
    // 25 + 5 = 30 starts.
    $hosted = new LocalHosted(bin2hex(random_bytes(32)), dailyCap: 25);
    $hosted->start();
    $runner = capRunner($hosted);
    $ok = 0;
    $refused = 0;
    for ($i = 0; $i < 30; $i++) {
        try {
            $runner->run('return 1;', new FakeBridge);
            $ok++;
        } catch (RunnerUnavailable $e) {
            expect($e->reason)->toBe(RunnerFault::Capacity);
            $refused++;
        }
    }

    expect($ok)->toBe(25)->and($refused)->toBe(5)
        ->and(capOnHealth($hosted, 30))->toBe(['day' => gmdate('Y-m-d'), 'count' => 30, 'cap' => 25]);
});

it('counts the starts of every bridge on /health', function () {
    $hosted = new LocalHosted(bin2hex(random_bytes(32)), dailyCap: 1000);
    $hosted->start();
    expect(capOnHealth($hosted))->toBe(['day' => gmdate('Y-m-d'), 'count' => 0, 'cap' => 1000]);

    $tools = new FakeBridge(['t' => fn (array $a) => 1]);
    capRunner($hosted, Bridge::WebSocket)->run('return 1;', $tools);
    capRunner($hosted, Bridge::WebSocket)->run('return await tools.t({});', $tools);
    $kept = capRunner($hosted, Bridge::WebSocket, keep: true);
    $kept->run('return 1;', $tools);
    $kept->run('return await tools.t({});', $tools);
    $kept->close();
    // A replay run of 3 tool calls loads one Dynamic Worker: one count.
    capRunner($hosted, Bridge::Replay)->run('let n = 0; for (let i = 0; i < 3; i++) n += await tools.t({ i }); return n;', $tools);
    capRunner($hosted, Bridge::Replay)->run('return 1;', $tools);

    expect(capOnHealth($hosted, 6)['count'])->toBe(6);
});

it('does not pass the cap with concurrent starts in one loader isolate', function () {
    // 12 PHP processes start at once against a cap of 6. One run before
    // them makes the loader isolate know the count, so the 12 starts take
    // the path that does not wait for the counter. Each run holds its
    // Dynamic Worker for 300 ms in a tool call, so the starts overlap.
    $hosted = new LocalHosted(bin2hex(random_bytes(32)), dailyCap: 6);
    $hosted->start();
    capRunner($hosted)->run('return 1;', new FakeBridge);

    $code = 'require '.var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true).';'
        .'try { echo (new CodeMode\Cloudflare\CloudflareRunner($argv[1], $argv[2], CodeMode\Workerd\Bridge::WebSocket))'
        .'->run("return await tools.t({});", new CodeMode\Testing\FakeBridge(["t" => function () { usleep(300_000); return 1; }]))->json; }'
        .' catch (CodeMode\Exceptions\RunnerUnavailable $e) { echo $e->reason->value; }';
    $procs = [];
    $outs = [];
    for ($i = 0; $i < 12; $i++) {
        $procs[] = proc_open([PHP_BINARY, '-r', $code, $hosted->url(), (string) $hosted->token], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        $outs[] = $pipes[1];
    }
    $answers = [];
    foreach ($procs as $i => $proc) {
        $answers[] = trim((string) stream_get_contents($outs[$i]));
        proc_close($proc);
    }
    $counts = array_count_values($answers);

    // The run before them took 1 of the 6: 5 pass, 7 are refused.
    expect($counts['1'] ?? 0)->toBe(5, implode(',', $answers))->and($counts['capacity'] ?? 0)->toBe(7);
});

it('does not pass the cap in one loader isolate when the counter answers late', function () {
    // F1 of the check of the cap counter fix. The budget object answers 25 ms
    // later each way, as the round trip on Cloudflare (27 to 59 ms). Wave 1
    // (20 starts) waits for the counter; wave 2 (20 starts) comes 65 ms
    // later, after the first answer and before the last. Before the fix all
    // 40 started against a cap of 25.
    if (trim((string) shell_exec('command -v node')) === '') {
        test()->markTestSkipped('node is not installed.');
    }
    $hosted = new LocalHosted(bin2hex(random_bytes(32)), dailyCap: 25, counterDelayMs: 25);
    $hosted->start();
    $out = shell_exec(implode(' ', array_map('escapeshellarg', [
        'node', __DIR__.'/fixtures/burst.mjs', $hosted->url(), (string) $hosted->token, Protocol::VERSION, '2', '20', '65',
    ])));

    expect(json_decode((string) $out, true))->toBe(['started' => 25, 'refused' => 15, 'other' => 0])
        ->and(capOnHealth($hosted, 40)['count'])->toBe(40);
});

it('keeps the day\'s count when workerd restarts', function () {
    // F6: the budget object keeps its count in storage. The fixture had
    // storage in memory, so the count fell to 0 when workerd evicted the
    // object (about 60 s idle). A restart drops every object from memory.
    $hosted = new LocalHosted(bin2hex(random_bytes(32)), dailyCap: 1000);
    $hosted->start();
    for ($i = 0; $i < 3; $i++) {
        capRunner($hosted)->run('return 1;', new FakeBridge);
    }
    expect(capOnHealth($hosted, 3)['count'])->toBe(3);

    $hosted->restart();
    capRunner($hosted)->run('return 1;', new FakeBridge);

    expect(capOnHealth($hosted, 4)['count'])->toBe(4);
});

it('reports the time of the cap check with each start', function () {
    $runner = localRunner(Bridge::WebSocket);
    $runner->run('return 1;', new FakeBridge);

    expect($runner->capTimes())->toHaveCount(1)->and($runner->capTimes()[0])->toBeGreaterThanOrEqual(0);
});
