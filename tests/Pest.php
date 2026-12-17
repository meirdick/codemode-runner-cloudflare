<?php

declare(strict_types=1);

use CodeMode\Cloudflare\CloudflareRunner;
use CodeMode\Cloudflare\Tests\Support\LocalHosted;
use CodeMode\Contracts\Closeable;
use CodeMode\Contracts\CodeRunner;
use CodeMode\Contracts\ToolBridge;
use CodeMode\Exceptions\RunnerUnavailable;
use CodeMode\Limits;
use CodeMode\RunInputs;
use CodeMode\RunResult;
use CodeMode\Workerd\Bridge;

// No test child may leave a core: a core can hold tool results (packages/codemode/README.md).
CodeMode\NoCoreDump::apply();

/** The repository root (packages/runner-cloudflare/tests -> root). */
function repoRoot(): string
{
    return dirname(__DIR__, 3);
}

/**
 * The hosted entry with its Durable Object, in one local workerd for the
 * whole test run (offline).
 */
function localHosted(): LocalHosted
{
    static $hosted = null;
    if ($hosted === null) {
        if (LocalHosted::binary() === null) {
            test()->markTestSkipped('workerd is not installed. Run: vendor/bin/codemode-workerd --install');
        }
        $hosted = new LocalHosted(bin2hex(random_bytes(32)));
        $hosted->start();
    }

    return $hosted;
}

function localRunner(Bridge $bridge = Bridge::WebSocket, bool $keep = false): CloudflareRunner
{
    return new CloudflareRunner(localHosted()->url(), (string) localHosted()->token, $bridge, $keep);
}

/** A free TCP port on 127.0.0.1 above 1023, never 8787. */
function freeHighPort(): int
{
    do {
        $server = stream_socket_server('tcp://127.0.0.1:0');
        $name = (string) stream_socket_get_name($server, false);
        fclose($server);
        $port = (int) substr($name, strrpos($name, ':') + 1);
    } while ($port === 8787 || $port < 1024);

    return $port;
}

/**
 * A fake loader Worker (tests/Unit/fixtures/fake-worker.php) on a free high
 * port: it answers GET /health only. It stops in the afterEach of the test
 * file (\$GLOBALS['deployWorkers']), or at the end of the test run.
 *
 * @param  string  $dir  FAKE_DIR: it writes worker.log there
 * @param  int  $status  not 0: every route answers this status (503: no RUNNER_TOKEN)
 * @return string its URL
 */
function fakeWorker(string $dir, string $token, int $cap = 1000, string $version = 'loader-5/harness-5', int $count = 3, int $status = 0): string
{
    $port = freeHighPort();
    $proc = proc_open(
        [PHP_BINARY, '-S', "127.0.0.1:{$port}", __DIR__.'/Unit/fixtures/fake-worker.php'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        null,
        ['PATH' => (string) getenv('PATH'), 'FAKE_TOKEN' => $token, 'FAKE_CAP' => (string) $cap, 'FAKE_COUNT' => (string) $count, 'FAKE_VERSION' => $version, 'FAKE_DIR' => $dir, 'FAKE_STATUS' => (string) $status],
    );
    $GLOBALS['deployWorkers'][] = $proc;
    register_shutdown_function(function () use ($proc): void {
        if (is_resource($proc)) {
            proc_terminate($proc, 9);
            proc_close($proc);
        }
    });
    $until = microtime(true) + 5;
    while (microtime(true) < $until) {
        $ch = curl_init("http://127.0.0.1:{$port}/ready");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT_MS => 200]);
        if (curl_exec($ch) !== false) {
            break;
        }
        usleep(20_000);
    }

    return "http://127.0.0.1:{$port}";
}

/** @return array<string, array{Bridge}> */
function cloudflareBridges(): array
{
    $only = array_filter(explode(',', (string) getenv('CODEMODE_CLOUDFLARE_BRIDGES')));
    $out = [];
    foreach (Bridge::cases() as $bridge) {
        if ($only === [] || in_array($bridge->value, $only, true)) {
            $out[$bridge->value] = [$bridge];
        }
    }

    return $out;
}

/**
 * The deployed runner: CODEMODE_CLOUDFLARE_ENV, or .cache/cloudflare/runner.env
 * (written by bin/codemode-cloudflare-deploy). Tests that call it are in the
 * group "hosted" and skip when the file is absent.
 *
 * @return array{url: string, token: string}
 */
function hostedConfig(): array
{
    $path = getenv('CODEMODE_CLOUDFLARE_ENV') ?: repoRoot().'/.cache/cloudflare/runner.env';
    $config = CloudflareRunner::readEnvFile($path);
    if ($config === null) {
        test()->markTestSkipped("No deployed runner: {$path} is absent. Run bin/codemode-cloudflare-deploy.");
    }

    return $config;
}

/**
 * A runner on the deployed Worker that writes each run to the ledger.
 */
function hostedRunner(Bridge $bridge, bool $keep = false, string $what = 'hosted test'): LedgerRunner
{
    $config = hostedConfig();
    LedgerRunner::checkBudget();

    return new LedgerRunner(new CloudflareRunner($config['url'], $config['token'], $bridge, $keep), "{$what} {$bridge->value}");
}

/**
 * Writes the Dynamic Workers of each hosted run to the ledger in
 * .cache/cloudflare (not in git), and stops the test run at the budget of
 * the task (CODEMODE_LEDGER_BUDGET, default 3000; CODEMODE_LEDGER_WHO
 * names the task in the ledger; CODEMODE_LEDGER_FILE names another file).
 * Every run gets a row: a result, a runner fault, and a Throwable of the
 * host (rule 4.8).
 */
final class LedgerRunner implements CodeRunner, Closeable
{
    public function __construct(public readonly CloudflareRunner $runner, private readonly string $what) {}

    public static function who(): string
    {
        return getenv('CODEMODE_LEDGER_WHO') ?: 'runner-cloudflare tests';
    }

    public static function file(): string
    {
        return getenv('CODEMODE_LEDGER_FILE') ?: repoRoot().'/.cache/cloudflare/ledger.jsonl';
    }

    /** Dynamic Workers that the ledger counts for this task. */
    public static function spent(): int
    {
        $n = 0;
        foreach ((is_file(self::file()) ? file(self::file(), FILE_IGNORE_NEW_LINES) : []) ?: [] as $line) {
            $row = json_decode($line, true);
            if (is_array($row) && ($row['who'] ?? null) === self::who()) {
                $n += (int) ($row['dynamicWorkers'] ?? 0);
            }
        }

        return $n;
    }

    public static function checkBudget(): void
    {
        $budget = (int) (getenv('CODEMODE_LEDGER_BUDGET') ?: 3000);
        if (self::spent() + 10 > $budget) {
            throw new RuntimeException('The Dynamic Worker budget of this task is spent ('.self::spent()." of {$budget}). Stop.");
        }
    }

    public static function write(string $what, int $dynamicWorkers, array $extra = []): void
    {
        if (! is_dir(dirname(self::file()))) {
            return;
        }
        $line = json_encode(['at' => gmdate('c'), 'who' => self::who(), 'what' => $what, 'dynamicWorkers' => $dynamicWorkers, ...$extra], JSON_UNESCAPED_SLASHES)."\n";
        file_put_contents(self::file(), $line, FILE_APPEND | LOCK_EX);
    }

    public function run(string $source, ToolBridge $bridge, ?Limits $limits = null, ?RunInputs $inputs = null, mixed $input = null): RunResult
    {
        self::checkBudget();
        $t = microtime(true);
        $caps = count($this->runner->capTimes());
        try {
            $result = $this->runner->run($source, $bridge, $limits, $inputs);
        } catch (RunnerUnavailable $e) {
            // A start may have loaded a Dynamic Worker, and one retry: count 2.
            self::write($this->what, 2, ['fault' => $e->reason->value, 'ms' => round((microtime(true) - $t) * 1000)]);
            throw $e;
        } catch (Throwable $e) {
            // A Throwable of the host (rule 4.8) comes from a tool call, after
            // the start of one Dynamic Worker. (A Throwable before the start
            // loads none; then the row is 1 too high, on the safe side.)
            self::write($this->what, 1, ['host' => $e::class, 'ms' => round((microtime(true) - $t) * 1000)]);
            throw $e;
        }
        self::write($this->what, (int) ($result->stats['dynamicWorkers'] ?? 1), [
            'ok' => $result->ok, 'error' => $result->error?->type->value, 'ms' => round((microtime(true) - $t) * 1000), 'startMs' => $result->stats['startMs'] ?? null,
            'capMs' => array_slice($this->runner->capTimes(), $caps),
        ]);

        return $result;
    }

    public function close(): void
    {
        $this->runner->close();
    }
}
