<?php

declare(strict_types=1);

use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\RunnerFault;
use CodeMode\Testing\FakeBridge;
use CodeMode\Workerd\Bridge;

// The ledger of the hosted tests (Pest.php, LedgerRunner) gets a row for
// every run. F5 of the check of the cap counter fix: a run that ended with a
// Throwable of the host (rule 4.8) got no row, so the hosted conformance
// suite wrote 4 Dynamic Workers too few for each pass. Here the runner is
// the local hosted entry and the ledger is a temporary file.

function withLedger(Closure $work): array
{
    $file = sys_get_temp_dir().'/codemode-ledger-test-'.bin2hex(random_bytes(4)).'.jsonl';
    $old = getenv('CODEMODE_LEDGER_FILE');
    putenv("CODEMODE_LEDGER_FILE={$file}");
    try {
        $work();
    } finally {
        putenv($old === false ? 'CODEMODE_LEDGER_FILE' : "CODEMODE_LEDGER_FILE={$old}");
    }
    $rows = array_map(fn (string $line) => json_decode($line, true), file($file, FILE_IGNORE_NEW_LINES) ?: []);
    @unlink($file);

    return $rows;
}

it('writes a ledger row for a run that ends with a Throwable of the host', function () {
    $runner = new LedgerRunner(localRunner(Bridge::WebSocket), 'ledger test');
    $thrown = null;
    $rows = withLedger(function () use ($runner, &$thrown) {
        try {
            $runner->run('return await tools.t({});', new FakeBridge(['t' => fn () => throw new LogicException('host code fails')]));
        } catch (LogicException $e) {
            $thrown = $e;
        }
    });

    expect($thrown?->getMessage())->toBe('host code fails')
        ->and($rows)->toHaveCount(1)
        ->and($rows[0]['dynamicWorkers'])->toBe(1)
        ->and($rows[0]['host'])->toBe(LogicException::class);
});

it('writes a ledger row for a result and for a runner fault', function () {
    $hosted = new CodeMode\Cloudflare\Tests\Support\LocalHosted(bin2hex(random_bytes(32)), dailyCap: 0);
    $hosted->start();
    $refused = new LedgerRunner(new CodeMode\Cloudflare\CloudflareRunner($hosted->url(), (string) $hosted->token), 'ledger test');
    $ok = new LedgerRunner(localRunner(Bridge::WebSocket), 'ledger test');
    $rows = withLedger(function () use ($ok, $refused) {
        $ok->run('return 1;', new FakeBridge);
        try {
            $refused->run('return 1;', new FakeBridge);
        } catch (RunnerUnavailable $e) {
            expect($e->reason)->toBe(RunnerFault::Capacity);
        }
    });

    expect(array_column($rows, 'dynamicWorkers'))->toBe([1, 2])
        ->and($rows[1]['fault'])->toBe('capacity');
});
