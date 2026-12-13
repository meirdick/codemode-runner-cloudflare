<?php

declare(strict_types=1);

namespace CodeMode\Cloudflare\Tests\Support;

use CodeMode\Profile;
use CodeMode\Workerd\WorkerdBinary;
use RuntimeException;

/**
 * The hosted entry (hosted.js) with its Durable Object, in a local workerd.
 * Offline tests of what the deploy runs: the same files, the same routes.
 * Local workerd enforces no CPU limit for each isolate (README, F7), so
 * these tests do not start a busy program.
 *
 * Durable Object storage is on disk in a temporary folder, as it is durable
 * on Cloudflare: the day's count stays when workerd evicts the budget
 * object or restarts. With $counterDelayMs, a test main module wraps the
 * budget object so that each add answers that many ms later each way (the
 * round trip to the counter on Cloudflare was 27 to 59 ms).
 */
final class LocalHosted
{
    public const WORKER_FILES = ['hosted.js', 'core.js', 'forms.js', 'icu.js', 'durable-run.js', 'vendor/acorn.mjs', 'isolate/harness.js', 'isolate/gate.js', 'isolate/math.js', 'isolate/sort.js'];

    /** @var resource|null */
    private $process = null;

    private string $dir;

    public readonly int $port;

    public function __construct(
        public readonly ?string $token,
        private readonly int $dailyCap = 100000,
        private readonly int $counterDelayMs = 0,
    ) {
        $this->dir = sys_get_temp_dir().'/codemode-cf-local-'.bin2hex(random_bytes(6));
        $this->port = self::freePort();
    }

    public static function binary(): ?string
    {
        return WorkerdBinary::find();
    }

    public function url(): string
    {
        return "http://127.0.0.1:{$this->port}";
    }

    public function start(): void
    {
        $binary = self::binary() ?? throw new RuntimeException('workerd is not installed.');
        foreach (['vendor', 'isolate', 'storage'] as $sub) {
            if (! is_dir("{$this->dir}/{$sub}") && ! mkdir("{$this->dir}/{$sub}", 0700, true)) {
                throw new RuntimeException("Cannot make {$this->dir}/{$sub}.");
            }
        }
        $source = dirname(__DIR__, 3).'/runner-workerd/worker';
        foreach (self::WORKER_FILES as $file) {
            copy("{$source}/{$file}", "{$this->dir}/{$file}");
        }
        file_put_contents("{$this->dir}/profile.json", json_encode(Profile::toArray(), JSON_THROW_ON_ERROR));
        if ($this->counterDelayMs > 0) {
            file_put_contents("{$this->dir}/slow-counter.js", $this->slowCounter());
        }
        file_put_contents("{$this->dir}/config.capnp", $this->config());
        chmod("{$this->dir}/config.capnp", 0600);
        $this->process = proc_open(
            [$binary, 'serve', '--experimental', "{$this->dir}/config.capnp"],
            [0 => ['pipe', 'r'], 1 => ['file', "{$this->dir}/out.log", 'a'], 2 => ['file', "{$this->dir}/out.log", 'a']],
            $pipes,
            null,
            [...getenv(), 'TZ' => 'UTC'],
        );
        $deadline = microtime(true) + 10;
        while (microtime(true) < $deadline) {
            $ch = curl_init($this->url().'/health');
            $headers = $this->token !== null ? ["Authorization: Bearer {$this->token}"] : [];
            curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 500, CURLOPT_HTTPHEADER => $headers]);
            curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            if ($code !== 0) {
                return;
            }
            usleep(20_000);
        }
        throw new RuntimeException('The local hosted Worker did not start: '.@file_get_contents("{$this->dir}/out.log"));
    }

    public function stop(): void
    {
        if (is_resource($this->process)) {
            proc_terminate($this->process, 9);
            proc_close($this->process);
        }
        $this->process = null;
    }

    /** Stop and start on the same port: every Durable Object loses its memory, not its storage. */
    public function restart(): void
    {
        $this->stop();
        $this->start();
    }

    public function log(): string
    {
        return (string) @file_get_contents("{$this->dir}/out.log");
    }

    public function __destruct()
    {
        $this->stop();
        foreach ([...self::WORKER_FILES, 'profile.json', 'slow-counter.js', 'config.capnp', 'out.log'] as $file) {
            if (file_exists("{$this->dir}/{$file}")) {
                @unlink("{$this->dir}/{$file}");
            }
        }
        self::remove("{$this->dir}/storage");
        @rmdir("{$this->dir}/vendor");
        @rmdir("{$this->dir}/isolate");
        @rmdir($this->dir);
    }

    private static function remove(string $path): void
    {
        if (is_dir($path) && ! is_link($path)) {
            foreach (scandir($path) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::remove("{$path}/{$entry}");
                }
            }
            @rmdir($path);
        } elseif (file_exists($path) || is_link($path)) {
            @unlink($path);
        }
    }

    /** Test only: the main module of hosted.js, with a budget object that answers late. */
    private function slowCounter(): string
    {
        return <<<JS
            export { default, RunEntry } from "./hosted.js";
            import { DurableRun as Base } from "./durable-run.js";

            const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

            export class DurableRun extends Base {
              async add(ids) {
                await sleep({$this->counterDelayMs});
                const count = await super.add(ids);
                await sleep({$this->counterDelayMs});
                return count;
              }
            }

            JS;
    }

    private static function freePort(): int
    {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        if ($server === false) {
            throw new RuntimeException('No free port.');
        }
        $name = (string) stream_socket_get_name($server, false);
        fclose($server);

        return (int) substr($name, strrpos($name, ':') + 1);
    }

    private function config(): string
    {
        $token = $this->token !== null ? "\n    (name = \"RUNNER_TOKEN\", text = \"{$this->token}\")," : '';
        $modules = [];
        $files = $this->counterDelayMs > 0 ? ['slow-counter.js', ...self::WORKER_FILES] : self::WORKER_FILES;
        foreach ([...$files, 'profile.json'] as $file) {
            $kind = str_starts_with($file, 'isolate/') || $file === 'profile.json' ? 'text' : 'esModule';
            $modules[] = "    (name = \"{$file}\", {$kind} = embed \"{$file}\"),";
        }
        $modules = implode("\n", $modules);

        return <<<CAPNP
            using Workerd = import "/workerd/workerd.capnp";

            const config :Workerd.Config = (
              services = [
                (name = "main", worker = .main),
                (name = "no-network", network = (allow = [])),
                (name = "do-storage", disk = (path = "{$this->dir}/storage", writable = true)),
              ],
              sockets = [ (name = "http", address = "127.0.0.1:{$this->port}", http = (), service = "main") ],
              v8Flags = [ "--max-old-space-size=128" ],
            );

            const main :Workerd.Worker = (
              modules = [
            {$modules}
              ],
              compatibilityDate = "2026-12-01",
              bindings = [
                (name = "LOADER", workerLoader = ()),
                (name = "MAX_DYNAMIC_WORKERS_PER_DAY", text = "{$this->dailyCap}"),
                (name = "DURABLE_RUN", durableObjectNamespace = "DurableRun"),{$token}
              ],
              durableObjectNamespaces = [ (className = "DurableRun", uniqueKey = "codemode-durable-run", enableSql = true) ],
              durableObjectStorage = (localDisk = "do-storage"),
              globalOutbound = "no-network",
            );

            CAPNP;
    }
}
