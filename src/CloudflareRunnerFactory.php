<?php

declare(strict_types=1);

namespace CodeMode\Cloudflare;

use CodeMode\Contracts\CodeRunner;
use CodeMode\Contracts\RunnerFactory;
use CodeMode\Workerd\WorkerdRunnerFactory;
use InvalidArgumentException;

/**
 * Builds a CloudflareRunner from the `cloudflare` block of
 * config/codemode.php (SPEC.md rules 12.13, 14.6):
 *
 *   'cloudflare' => [
 *       'driver' => 'cloudflare',
 *       'url' => env('CODEMODE_CLOUDFLARE_URL'),
 *       'token' => env('CODEMODE_CLOUDFLARE_TOKEN'),
 *       'bridge' => 'websocket',        // or 'replay' (the Durable Object path)
 *       'keep_connection' => false,
 *       'start_timeout_ms' => 5000,
 *       'worker' => env('CODEMODE_CLOUDFLARE_WORKER'), // the Worker name for the deploy command of a fault text
 *   ],
 *
 * vendor/bin/codemode-cloudflare-deploy writes the URL, the token and the Worker name.
 */
final class CloudflareRunnerFactory implements RunnerFactory
{
    public const KEYS = ['driver', 'url', 'token', 'bridge', 'keep_connection', 'start_timeout_ms', 'worker'];

    public function make(array $config): CodeRunner
    {
        $c = WorkerdRunnerFactory::read($config, 'cloudflare', false, CloudflareRunner::DEFAULT_START_TIMEOUT_MS, self::KEYS);
        // Rule 14.6: a bad block is InvalidArgumentException; the manager
        // turns it into RunnerUnavailable(misconfigured).
        if ($c['url'] === null || $c['token'] === null) {
            throw new InvalidArgumentException('The cloudflare runner needs url and token (CODEMODE_CLOUDFLARE_URL and CODEMODE_CLOUDFLARE_TOKEN). To deploy the Worker and write them, run php artisan codemode:install cloudflare in a Laravel app, or '.CloudflareRunner::UPDATE_COMMAND.' with CLOUDFLARE_ACCOUNT_ID set and --name for the Worker name.');
        }

        $worker = $config['worker'] ?? null;
        if ($worker !== null && ! is_string($worker)) {
            throw new InvalidArgumentException('The cloudflare runner key [worker] must be a Worker name that starts with codemode-, got '.get_debug_type($worker).'.');
        }

        return new CloudflareRunner(
            url: $c['url'],
            token: $c['token'],
            bridge: $c['bridge'],
            keepConnection: $c['keep_connection'],
            startTimeoutMs: $c['start_timeout_ms'],
            worker: $worker,
        );
    }
}
