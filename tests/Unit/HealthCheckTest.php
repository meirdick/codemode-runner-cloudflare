<?php

declare(strict_types=1);

use CodeMode\Cloudflare\CloudflareRunner;
use CodeMode\Workerd\Protocol;

// CloudflareRunner::check(): one GET /health with the token, against a fake
// Worker on a free high port (tests/Unit/fixtures/fake-worker.php). No test
// calls Cloudflare.

afterEach(function () {
    foreach ($GLOBALS['deployWorkers'] ?? [] as $proc) {
        proc_terminate($proc, 9);
        proc_close($proc);
    }
    $GLOBALS['deployWorkers'] = [];
    foreach ($GLOBALS['checkDirs'] ?? [] as $dir) {
        exec('rm -rf '.escapeshellarg($dir));
    }
    $GLOBALS['checkDirs'] = [];
});

function checkDir(): string
{
    $dir = sys_get_temp_dir().'/cm-check-'.bin2hex(random_bytes(4));
    mkdir($dir, 0700);
    $GLOBALS['checkDirs'][] = $dir;

    return $dir;
}

$token = str_repeat('d', 64);

it('gives the loader version and the daily cap of a Worker that takes the token', function () use ($token) {
    $url = fakeWorker(checkDir(), $token, cap: 400, count: 12);

    expect((new CloudflareRunner($url, $token))->check())->toBe([
        'status' => 'ok', 'httpCode' => 200, 'version' => Protocol::VERSION, 'count' => 12, 'cap' => 400, 'detail' => '',
    ]);
});

it('gives auth for a token that the Worker refuses', function () use ($token) {
    $url = fakeWorker(checkDir(), str_repeat('e', 64));

    expect((new CloudflareRunner($url, $token))->check())->toMatchArray(['status' => 'auth', 'httpCode' => 401]);
});

it('gives version for a loader of another protocol version', function () use ($token) {
    $url = fakeWorker(checkDir(), $token, version: 'loader-3/harness-3');

    expect((new CloudflareRunner($url, $token))->check())->toMatchArray(['status' => 'version', 'version' => 'loader-3/harness-3']);
});

it('gives unreachable when nothing answers', function () use ($token) {
    $check = (new CloudflareRunner('http://127.0.0.1:'.freeHighPort(), $token))->check(500);

    expect($check['status'])->toBe('unreachable')
        ->and($check['httpCode'])->toBe(0)
        ->and($check['detail'])->not->toContain('127.0.0.1');
});

it('does not show the token or the URL in its detail', function () use ($token) {
    $url = fakeWorker(checkDir(), str_repeat('e', 64));
    $check = (new CloudflareRunner($url, $token))->check();

    expect($check['detail'])->not->toContain($token)->not->toContain($url);
});
