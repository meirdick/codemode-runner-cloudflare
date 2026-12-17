<?php

declare(strict_types=1);

use CodeMode\Cloudflare\CloudflareRunner;
use CodeMode\Cloudflare\CloudflareRunnerFactory;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Limits;
use CodeMode\RunnerFault;
use CodeMode\Testing\FakeBridge;
use CodeMode\Workerd\Bridge;

$token = str_repeat('a', 64);

it('needs an https URL', function () use ($token) {
    new CloudflareRunner('http://example.com', $token);
})->throws(InvalidArgumentException::class, 'https://');

it('allows http only for a local URL', function () use ($token) {
    expect(new CloudflareRunner('http://127.0.0.1:8787', $token))->toBeInstanceOf(CloudflareRunner::class);
});

it('needs a token of 32 or more characters', function () {
    new CloudflareRunner('https://codemode-runner.example.workers.dev', 'short');
})->throws(InvalidArgumentException::class, '32 or more');

it('builds a runner with the defaults of rule 12.13', function () use ($token) {
    $runner = (new CloudflareRunnerFactory)->make(['driver' => 'cloudflare', 'url' => 'https://codemode-runner.example.workers.dev', 'token' => $token]);

    expect($runner)->toBeInstanceOf(CloudflareRunner::class)
        ->and($runner->bridge())->toBe(Bridge::WebSocket)
        ->and($runner->keepsConnection())->toBeFalse()
        ->and($runner->startTimeoutMs())->toBe(5000);
});

it('reads every key of its block', function () use ($token) {
    $runner = (new CloudflareRunnerFactory)->make([
        'driver' => 'cloudflare', 'url' => 'https://x.workers.dev', 'token' => $token, 'bridge' => 'replay', 'keep_connection' => true, 'start_timeout_ms' => 8000,
    ]);

    expect($runner->bridge())->toBe(Bridge::Replay)
        ->and($runner->keepsConnection())->toBeTrue()
        ->and($runner->startTimeoutMs())->toBe(8000);
});

it('reads keep_connection as a boolean setting (rule 14.6)', function (mixed $keep, ?bool $expected) use ($token) {
    $make = fn () => (new CloudflareRunnerFactory)->make(['url' => 'https://x.workers.dev', 'token' => $token, 'keep_connection' => $keep]);

    if ($expected === null) {
        expect($make)->toThrow(InvalidArgumentException::class, 'The cloudflare runner key [keep_connection] must be true or false');
    } else {
        expect($make()->keepsConnection())->toBe($expected);
    }
})->with([
    'string "1"' => ['1', true], 'string "true"' => ['true', true], 'integer 1' => [1, true],
    'string "0"' => ['0', false], 'string "false"' => ['false', false], 'integer 0' => [0, false],
    'yes' => ['yes', null], 'integer 2' => [2, null],
]);

it('refuses an unknown key and each removed key (rules 12.13, 14.6)', function (string $key) use ($token) {
    (new CloudflareRunnerFactory)->make(['url' => 'https://x.workers.dev', 'token' => $token, $key => 1]);
})->throws(InvalidArgumentException::class)->with(['grace_ms', 'connect_timeout_ms', 'mode', 'engine', 'bwrap', 'lifetime', 'endpoint']);

it('refuses the bridge names of version 0 (rule 12.9)', function (string $bridge) use ($token) {
    (new CloudflareRunnerFactory)->make(['url' => 'https://x.workers.dev', 'token' => $token, 'bridge' => $bridge]);
})->throws(InvalidArgumentException::class, 'websocket or replay')->with(['durable', 'replay-fresh', 'replay-run']);

it('refuses a block with no URL or token with InvalidArgumentException (rule 14.6, F15)', function (array $config) {
    // The manager turns this into RunnerUnavailable(misconfigured).
    (new CloudflareRunnerFactory)->make($config);
})->throws(InvalidArgumentException::class, 'codemode-cloudflare-deploy')->with([
    'no token' => [['url' => 'https://x.workers.dev']],
    'no url' => [['token' => str_repeat('a', 64)]],
]);

it('refuses a unix socket URL (F15)', function () use ($token) {
    (new CloudflareRunnerFactory)->make(['url' => 'unix:///tmp/codemode.sock', 'token' => $token]);
})->throws(InvalidArgumentException::class, 'https://');

it('caps start_timeout_ms at 600000 (F15)', function (int $ms, bool $ok) use ($token) {
    $make = fn () => (new CloudflareRunnerFactory)->make(['url' => 'https://x.workers.dev', 'token' => $token, 'start_timeout_ms' => $ms]);
    if ($ok) {
        expect($make()->startTimeoutMs())->toBe($ms);

        return;
    }
    expect($make)->toThrow(InvalidArgumentException::class, '1 to 600000');
})->with([[600000, true], [600001, false], [PHP_INT_MAX, false]]);

it('refuses max_memory_bytes above 128 MiB as misconfigured (rule 12.12)', function () use ($token) {
    $runner = new CloudflareRunner('http://127.0.0.1:9', $token);
    try {
        $runner->run('return 1;', new FakeBridge, new Limits(maxMemoryBytes: 134_217_729));
    } catch (RunnerUnavailable $e) {
        expect($e->reason)->toBe(RunnerFault::Misconfigured)->and($e->runner)->toBe('cloudflare')
            // A deploy does not change the cap: no deploy command, but the setting to change.
            ->and($e->getMessage())->not->toContain('codemode-cloudflare-deploy')
            ->and($e->getMessage())->toContain('Lower max_memory_bytes');

        return;
    }
    throw new RuntimeException('no fault');
});

it('takes max_memory_bytes of 128 MiB', function () use ($token) {
    $runner = new CloudflareRunner('http://127.0.0.1:'.(function () {
        $s = stream_socket_server('tcp://127.0.0.1:0');
        $n = (string) stream_socket_get_name($s, false);
        fclose($s);

        return (int) substr($n, strrpos($n, ':') + 1);
    })(), $token);
    try {
        $runner->run('return 1;', new FakeBridge, new Limits(maxMemoryBytes: 134_217_728));
    } catch (RunnerUnavailable $e) {
        // Nothing listens: the check passed, the connect failed.
        expect($e->reason)->toBe(RunnerFault::Unreachable);

        return;
    }
    throw new RuntimeException('no fault');
});

it('reads the env file that the deploy script writes', function () use ($token) {
    $path = tempnam(sys_get_temp_dir(), 'cf-env');
    file_put_contents($path, "# test\nCODEMODE_CLOUDFLARE_URL=https://codemode-runner.example.workers.dev\nCODEMODE_CLOUDFLARE_TOKEN={$token}\n");

    expect(CloudflareRunner::readEnvFile($path))->toBe(['url' => 'https://codemode-runner.example.workers.dev', 'token' => $token])
        ->and(CloudflareRunner::readEnvFile($path.'-absent'))->toBeNull();
    unlink($path);
});

it('does not show the token in a stack trace', function () {
    $reflection = new ReflectionParameter([CloudflareRunner::class, '__construct'], 'token');

    expect($reflection->getAttributes(SensitiveParameter::class))->toHaveCount(1);
});

it('declares its factory and its script (rules 15.1, 15.5)', function () {
    $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2).'/composer.json'), true);

    expect($composer['extra']['laravel']['codemode-runners'])->toBe(['cloudflare' => CloudflareRunnerFactory::class])
        ->and($composer['require']['php'])->toBe('^8.2')
        ->and($composer['require']['codemode/codemode'])->toBe('^0.2.0')
        ->and($composer['bin'])->toBe(['bin/codemode-cloudflare-deploy'])
        ->and(is_executable(dirname(__DIR__, 2).'/bin/codemode-cloudflare-deploy'))->toBeTrue();
});

it('deploys the loader files of the workerd package, the harness as text', function () {
    $text = (string) file_get_contents(dirname(__DIR__, 2).'/worker/wrangler.jsonc');
    $config = json_decode((string) preg_replace('#^\s*//.*$#m', '', $text), true);
    $rules = array_column($config['rules'], 'globs', 'type');

    expect($config['name'])->toBe('codemode-runner')
        ->and($config['main'])->toBe('../../runner-workerd/worker/hosted.js')
        ->and($rules['Text'])->toBe(['isolate/harness.js', 'isolate/gate.js', 'isolate/math.js', 'isolate/sort.js', 'profile.json'])
        ->and($rules['ESModule'])->toContain('core.js', 'forms.js', 'icu.js', 'durable-run.js');
});

it('reads the Worker name from a workers.dev URL', function (string $url, ?string $name) {
    expect(CloudflareRunner::workerName($url))->toBe($name);
})->with([
    ['https://codemode-runner.sub.workers.dev', 'codemode-runner'],
    ['https://codemode-shop-2.sub.workers.dev/', 'codemode-shop-2'],
    ['https://runner.sub.workers.dev', null],
    ['https://codemode-runner.example.com', null],
    ['http://127.0.0.1:9', null],
    ['not a url', null],
]);

it('names the Worker of its URL and no --keep-token in the advice for a Worker with no token', function () {
    $runner = new CloudflareRunner('https://codemode-shop.sub.workers.dev', str_repeat('a', 64));

    expect($runner->tokenCommand())->toBe('vendor/bin/codemode-cloudflare-deploy --name codemode-shop (in the app folder, with CLOUDFLARE_ACCOUNT_ID set: it makes a new token and writes it to .env; give each app server the new CODEMODE_CLOUDFLARE_TOKEN line)');
});

it('gives the command that sets a token when the Worker answers 503 (no RUNNER_TOKEN)', function () {
    $dir = sys_get_temp_dir().'/cm-503-'.bin2hex(random_bytes(4));
    mkdir($dir);
    $url = fakeWorker($dir, str_repeat('a', 64), status: 503);

    try {
        (new CloudflareRunner($url, str_repeat('a', 64), Bridge::Replay))->run('return 1;', new FakeBridge);
        $e = null;
    } catch (CodeMode\Exceptions\RunnerUnavailable $e) {
    } finally {
        foreach ($GLOBALS['deployWorkers'] ?? [] as $proc) {
            proc_terminate($proc, 9);
            proc_close($proc);
        }
        $GLOBALS['deployWorkers'] = [];
        exec('rm -rf '.escapeshellarg($dir));
    }

    expect($e)->not->toBeNull()
        ->and($e->reason)->toBe(CodeMode\RunnerFault::Misconfigured)
        ->and($e->getMessage())->toContain('vendor/bin/codemode-cloudflare-deploy --name NAME')
        ->and($e->getMessage())->not->toContain('--keep-token');
});

it('names the Worker of the worker key when the URL names no Worker (C7)', function () {
    $runner = new CloudflareRunner('https://runner.example.com', str_repeat('a', 64), worker: 'codemode-shop');

    expect($runner->updateCommand())->toBe('vendor/bin/codemode-cloudflare-deploy --keep-token --name codemode-shop (with CLOUDFLARE_ACCOUNT_ID set)')
        ->and($runner->tokenCommand())->toContain('--name codemode-shop (in the app folder')
        ->and($runner->tokenCommand())->not->toContain('NAME');
});

it('takes the Worker name of the URL before the worker key', function () {
    $runner = new CloudflareRunner('https://codemode-a.sub.workers.dev', str_repeat('a', 64), worker: 'codemode-b');

    expect($runner->updateCommand())->toContain('--name codemode-a ');
});

it('passes the worker key of its block to the runner (CODEMODE_CLOUDFLARE_WORKER)', function () use ($token) {
    $runner = (new CloudflareRunnerFactory)->make(['url' => 'https://runner.example.com', 'token' => $token, 'worker' => 'codemode-shop']);

    expect($runner->updateCommand())->toContain('--name codemode-shop ');
});

it('takes a worker key of null as not set: the advice says NAME', function () use ($token) {
    $runner = (new CloudflareRunnerFactory)->make(['url' => 'https://runner.example.com', 'token' => $token, 'worker' => null]);

    expect($runner->updateCommand())->toContain('--name NAME (NAME: the name of the Worker');
});

it('refuses a worker key that is not a Worker name of the deploy script (rule 14.6)', function (mixed $worker) use ($token) {
    (new CloudflareRunnerFactory)->make(['url' => 'https://runner.example.com', 'token' => $token, 'worker' => $worker]);
})->throws(InvalidArgumentException::class, 'The cloudflare runner key [worker] must be a Worker name that starts with codemode-')
    ->with(['shop', 'codemode-Shop', 'codemode-a b', '', 5, str_repeat('codemode-x', 7)]);

it('names the Worker of its URL and --keep-token in the update advice', function () {
    $runner = new CloudflareRunner('https://codemode-shop.sub.workers.dev', str_repeat('a', 64));

    expect($runner->updateCommand())->toBe('vendor/bin/codemode-cloudflare-deploy --keep-token --name codemode-shop (with CLOUDFLARE_ACCOUNT_ID set)');
});
