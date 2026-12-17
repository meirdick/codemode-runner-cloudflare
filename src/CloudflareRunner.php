<?php

declare(strict_types=1);

namespace CodeMode\Cloudflare;

use CodeMode\Contracts\Closeable;
use CodeMode\Contracts\CodeRunner;
use CodeMode\Contracts\ToolBridge;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Limits;
use CodeMode\RunInputs;
use CodeMode\RunnerFault;
use CodeMode\RunResult;
use CodeMode\Workerd\Bridge;
use CodeMode\Workerd\Endpoint;
use CodeMode\Workerd\Protocol;
use CodeMode\Workerd\WorkerdRunner;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * The Cloudflare runner. It runs each program in a new Cloudflare Dynamic
 * Worker (rule 12.2), through the loader Worker `codemode-runner` that
 * vendor/bin/codemode-cloudflare-deploy deploys. The loader is the one of
 * codemode/runner-workerd (worker/hosted.js); the PHP client is its
 * WorkerdRunner. Tool calls run in this PHP process. Cloudflare never calls
 * the PHP app.
 */
final class CloudflareRunner implements CodeRunner, Closeable
{
    /** Same as MIN_TOKEN_CHARS in hosted.js. */
    public const MIN_TOKEN_CHARS = 32;

    /** Rule 12.12: the platform cap is 128 MB for each isolate. */
    public const MEMORY_CAP_BYTES = 134_217_728;

    public const DEFAULT_START_TIMEOUT_MS = 5000;

    public const UPDATE_COMMAND = 'vendor/bin/codemode-cloudflare-deploy';

    /** The name in a deploy command when the URL names no Worker. The deploy script refuses it. */
    public const NAME_PLACEHOLDER = 'NAME';

    /** A Worker name that the deploy script takes (at most 63 characters). */
    public const WORKER_NAME = '/^codemode-[a-z0-9]([a-z0-9-]*[a-z0-9])?$/';

    private WorkerdRunner $client;

    private string $updateCommand;

    private string $tokenCommand;

    private string $token;

    /**
     * @param  string  $url  https://codemode-runner.<subdomain>.workers.dev (http:// only for 127.0.0.1 or localhost, for tests)
     * @param  string  $token  the RUNNER_TOKEN secret of the Worker
     * @param  bool  $keepConnection  keep the WebSocket for the next run (rule 12.13; default false)
     * @param  int  $startTimeoutMs  the bound of connect, load and harness setup (rule 12.13)
     * @param  string|null  $worker  the Worker name (CODEMODE_CLOUDFLARE_WORKER) for the deploy command of a fault text, when the URL names no Worker
     */
    public function __construct(
        string $url,
        #[SensitiveParameter] string $token,
        Bridge $bridge = Bridge::WebSocket,
        bool $keepConnection = false,
        int $startTimeoutMs = self::DEFAULT_START_TIMEOUT_MS,
        ?string $worker = null,
    ) {
        $endpoint = Endpoint::parse($url);
        if ($endpoint->unixSocket !== null) {
            throw new InvalidArgumentException('The Cloudflare runner needs an https:// URL, not a unix socket.');
        }
        $parts = parse_url($endpoint->baseUrl);
        $host = $parts['host'] ?? '';
        $local = in_array($host, ['127.0.0.1', 'localhost', '[::1]', '::1'], true);
        if (($parts['scheme'] ?? '') !== 'https' && ! (($parts['scheme'] ?? '') === 'http' && $local)) {
            throw new InvalidArgumentException('The Cloudflare runner needs an https:// URL.');
        }
        if (strlen($token) < self::MIN_TOKEN_CHARS) {
            throw new InvalidArgumentException('The Cloudflare runner needs a token of '.self::MIN_TOKEN_CHARS.' or more characters (the RUNNER_TOKEN secret of the Worker).');
        }
        $this->token = $token;
        // Never the bare script in a fault text: run as it is, it can
        // deploy a Worker of another name, or rotate the token.
        if ($worker !== null && (strlen($worker) > 63 || preg_match(self::WORKER_NAME, $worker) !== 1)) {
            throw new InvalidArgumentException('The cloudflare runner key [worker] must be a Worker name that starts with codemode-, with only lowercase letters, digits and - (at most 63 characters). It is the CODEMODE_CLOUDFLARE_WORKER line that the deploy script writes.');
        }
        $name = self::workerName($url) ?? $worker;
        $this->updateCommand = self::UPDATE_COMMAND.' --keep-token --name '.($name ?? self::NAME_PLACEHOLDER)
            .($name === null ? ' (NAME: the name of the Worker; with CLOUDFLARE_ACCOUNT_ID set)' : ' (with CLOUDFLARE_ACCOUNT_ID set)');
        // A Worker with no RUNNER_TOKEN (HTTP 503) needs a new token: a
        // deploy with --keep-token does not set one.
        $this->tokenCommand = self::UPDATE_COMMAND.' --name '.($name ?? self::NAME_PLACEHOLDER)
            .' (in the app folder, with CLOUDFLARE_ACCOUNT_ID set'.($name === null ? '; NAME: the name of the Worker' : '')
            .': it makes a new token and writes it to .env; give each app server the new CODEMODE_CLOUDFLARE_TOKEN line)';
        $this->client = new WorkerdRunner(
            url: $url,
            token: $token,
            bridge: $bridge,
            keepConnection: $keepConnection,
            startTimeoutMs: $startTimeoutMs,
            name: 'cloudflare',
            updateCommand: $this->updateCommand,
            hosted: true,
            tokenCommand: $this->tokenCommand,
        );
    }

    /**
     * The name of the Worker of a workers.dev URL: https://<name>.<subdomain>.workers.dev.
     * Null for another URL, and for a name that does not start with codemode-.
     */
    public static function workerName(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (! is_string($host) || ! str_ends_with(strtolower($host), '.workers.dev')) {
            return null;
        }
        $label = strtolower(explode('.', $host)[0]);

        return preg_match('/^codemode-[a-z0-9-]+$/', $label) === 1 ? $label : null;
    }

    /** The command that deploys the loader again with the same token, as the fault texts give it. */
    public function updateCommand(): string
    {
        return $this->updateCommand;
    }

    /** The command that gives the Worker a new token, for a Worker with no RUNNER_TOKEN (HTTP 503). */
    public function tokenCommand(): string
    {
        return $this->tokenCommand;
    }

    public function run(string $source, ToolBridge $bridge, ?Limits $limits = null, ?RunInputs $inputs = null, mixed $input = null): RunResult
    {
        if ($limits !== null && $limits->maxMemoryBytes > self::MEMORY_CAP_BYTES) {
            throw new RunnerUnavailable('cloudflare', RunnerFault::Misconfigured, "max_memory_bytes is {$limits->maxMemoryBytes}; the Cloudflare runner takes at most ".self::MEMORY_CAP_BYTES.' (the platform cap is 128 MB for each isolate). Lower max_memory_bytes (in Laravel: CODEMODE_MAX_MEMORY_BYTES) to '.self::MEMORY_CAP_BYTES.' or less. A deploy of the Worker does not change this cap.');
        }

        return $this->client->run($source, $bridge, $limits, $inputs);
    }

    public function close(): void
    {
        $this->client->close();
    }

    public function bridge(): Bridge
    {
        return $this->client->bridge();
    }

    public function keepsConnection(): bool
    {
        return $this->client->keepsConnection();
    }

    public function startTimeoutMs(): int
    {
        return $this->client->startTimeoutMs();
    }

    public function url(): string
    {
        return $this->client->url();
    }

    /** @return array<string, mixed>|null GET /health, or null when the Worker does not answer */
    public function health(int $timeoutMs = 5000): ?array
    {
        return $this->client->health($timeoutMs);
    }

    /**
     * One GET /health with the token, for a setup check (codemode:install
     * cloudflare). status: ok; auth (401 or 403: the Worker refuses the
     * token); no_token (503: the Worker has no RUNNER_TOKEN secret); version
     * (the loader speaks another protocol version than this runner);
     * unreachable (no answer); other (another answer: not a code mode
     * loader). version, count and cap are the values of the answer, when it
     * has them. detail holds no URL and no token.
     *
     * @return array{status: string, httpCode: int, version: ?string, count: ?int, cap: ?int, detail: string}
     */
    public function check(int $timeoutMs = 5000): array
    {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => rtrim($this->url(), '/').'/health',
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT_MS => $timeoutMs,
            CURLOPT_CONNECTTIMEOUT_MS => $timeoutMs,
            CURLOPT_HTTPHEADER => ["Authorization: Bearer {$this->token}"],
            CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($ch);
        $out = ['status' => 'other', 'httpCode' => $code, 'version' => null, 'count' => null, 'cap' => null, 'detail' => ''];
        if (! is_string($body) || $code === 0) {
            return [...$out, 'status' => 'unreachable', 'httpCode' => 0, 'detail' => "no answer in {$timeoutMs} ms (curl error {$errno})"];
        }
        if ($code === 401 || $code === 403) {
            return [...$out, 'status' => 'auth', 'detail' => "HTTP {$code}: the Worker refuses the token"];
        }
        if ($code === 503) {
            return [...$out, 'status' => 'no_token', 'detail' => 'HTTP 503: the Worker has no RUNNER_TOKEN secret of 32 or more characters, so it refuses every run'];
        }
        $data = $code === 200 ? json_decode($body, true) : null;
        if (! is_array($data) || ($data['ok'] ?? null) !== true) {
            return [...$out, 'detail' => "HTTP {$code}: the answer is not the health of a code mode loader"];
        }
        $cap = is_array($data['cap'] ?? null) ? $data['cap'] : [];
        $out['version'] = is_string($data['version'] ?? null) ? $data['version'] : null;
        $out['count'] = is_int($cap['count'] ?? null) ? $cap['count'] : null;
        $out['cap'] = is_int($cap['cap'] ?? null) ? $cap['cap'] : null;
        if ($out['version'] !== Protocol::VERSION) {
            return [...$out, 'status' => 'version', 'detail' => 'the Worker runs the loader '.($out['version'] ?? '(no version)').', and this runner needs '.Protocol::VERSION];
        }

        return [...$out, 'status' => 'ok'];
    }

    /**
     * The daily cap of the Worker for the UTC day (rule 12.11), from GET
     * /health: ['day' => 'YYYY-MM-DD', 'count' => starts so far, refused
     * starts included, 'cap' => MAX_DYNAMIC_WORKERS_PER_DAY]. Null when the
     * Worker does not answer or gives no count.
     *
     * @return array{day: string, count: int, cap: int}|null
     */
    public function dailyCap(int $timeoutMs = 5000): ?array
    {
        $cap = $this->health($timeoutMs)['cap'] ?? null;
        if (! is_array($cap) || ! is_string($cap['day'] ?? null) || ! is_int($cap['count'] ?? null) || ! is_int($cap['cap'] ?? null)) {
            return null;
        }

        return ['day' => $cap['day'], 'count' => $cap['count'], 'cap' => $cap['cap']];
    }

    /**
     * Milliseconds of the daily cap check of the recent Dynamic Worker starts
     * (rule 12.11), as the loader reports them.
     *
     * @return list<int|float>
     */
    public function capTimes(): array
    {
        return $this->client->capTimes;
    }

    /**
     * Reads CODEMODE_CLOUDFLARE_URL and CODEMODE_CLOUDFLARE_TOKEN from a file
     * of KEY=value lines, as codemode-cloudflare-deploy writes it.
     *
     * @return array{url: string, token: string}|null null when the file is absent
     */
    public static function readEnvFile(string $path): ?array
    {
        if (! is_file($path)) {
            return null;
        }
        $values = [];
        foreach (file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
            if (str_starts_with(trim($line), '#') || ! str_contains($line, '=')) {
                continue;
            }
            [$key, $value] = explode('=', $line, 2);
            $values[trim($key)] = trim($value, " \t\"'");
        }
        if (! isset($values['CODEMODE_CLOUDFLARE_URL'], $values['CODEMODE_CLOUDFLARE_TOKEN'])) {
            throw new InvalidArgumentException("{$path} needs CODEMODE_CLOUDFLARE_URL and CODEMODE_CLOUDFLARE_TOKEN.");
        }

        return ['url' => $values['CODEMODE_CLOUDFLARE_URL'], 'token' => $values['CODEMODE_CLOUDFLARE_TOKEN']];
    }
}
