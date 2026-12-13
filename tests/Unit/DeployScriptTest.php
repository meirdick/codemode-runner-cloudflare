<?php

declare(strict_types=1);

// bin/codemode-cloudflare-deploy with a fake wrangler (fixtures/fake-wrangler)
// and a fake Worker (fixtures/fake-worker.php, a local HTTP server on a free
// high port). No test calls Cloudflare. Each test runs the script from a copy
// of the package in vendor/codemode of a new app folder.

/**
 * A new app folder: vendor/codemode/runner-cloudflare (the script and the
 * wrangler config), vendor/codemode/runner-workerd/worker, a fake wrangler,
 * a TMPDIR and a HOME.
 *
 * @return array{dir: string, app: string, fake: string, tmp: string, script: string, wrangler: string}
 */
function deploySandbox(?string $env = "APP_NAME=Laravel\n"): array
{
    $dir = sys_get_temp_dir().'/cm-deploy-'.bin2hex(random_bytes(4));
    $package = dirname(__DIR__, 2);
    foreach (['app', 'fake', 'tmp', 'home', 'app/vendor/codemode/runner-cloudflare/bin', 'app/vendor/codemode/runner-cloudflare/worker', 'app/vendor/codemode/runner-workerd'] as $sub) {
        mkdir("{$dir}/{$sub}", 0700, true);
    }
    copy("{$package}/bin/codemode-cloudflare-deploy", "{$dir}/app/vendor/codemode/runner-cloudflare/bin/codemode-cloudflare-deploy");
    chmod("{$dir}/app/vendor/codemode/runner-cloudflare/bin/codemode-cloudflare-deploy", 0755);
    copy("{$package}/worker/wrangler.jsonc", "{$dir}/app/vendor/codemode/runner-cloudflare/worker/wrangler.jsonc");
    exec('cp -R '.escapeshellarg(dirname($package).'/runner-workerd/worker').' '.escapeshellarg("{$dir}/app/vendor/codemode/runner-workerd/worker"));
    exec('rm -rf '.escapeshellarg("{$dir}/app/vendor/codemode/runner-workerd/worker/.wrangler"));
    copy(__DIR__.'/fixtures/fake-wrangler', "{$dir}/fake/wrangler");
    chmod("{$dir}/fake/wrangler", 0755);
    // curl reaches only the fake Worker on 127.0.0.1: no test calls Cloudflare.
    mkdir("{$dir}/fake/bin", 0700);
    $curl = trim((string) shell_exec('command -v curl'));
    file_put_contents("{$dir}/fake/bin/curl", "#!/usr/bin/env bash\nfor a in \"\$@\"; do case \"\$a\" in http://127.0.0.1:*) exec ".escapeshellarg($curl)." \"\$@\" ;; esac; done\necho \"curl: the tests reach only 127.0.0.1\" >&2\nexit 7\n");
    chmod("{$dir}/fake/bin/curl", 0755);
    if ($env !== null) {
        file_put_contents("{$dir}/app/.env", $env);
        chmod("{$dir}/app/.env", 0644);
    }
    $GLOBALS['deploySandboxes'][] = $dir;

    return [
        'dir' => $dir,
        'app' => "{$dir}/app",
        'fake' => "{$dir}/fake",
        'tmp' => "{$dir}/tmp",
        'script' => "{$dir}/app/vendor/codemode/runner-cloudflare/bin/codemode-cloudflare-deploy",
        'wrangler' => "{$dir}/fake/wrangler",
    ];
}

/**
 * Runs the deploy script in the app folder.
 *
 * @param  list<string>  $args
 * @param  array<string, string>  $env
 * @return array{status: int, out: string, err: string}
 */
function runDeploy(array $box, array $args = [], array $env = []): array
{
    // Files, not pipes: a full pipe of stderr would block the script while
    // the test reads stdout.
    $outFile = $box['dir'].'/out.txt';
    $errFile = $box['dir'].'/err.txt';
    $proc = proc_open(
        ['bash', $box['script'], ...$args],
        [0 => ['file', '/dev/null', 'r'], 1 => ['file', $outFile, 'w'], 2 => ['file', $errFile, 'w']],
        $pipes,
        $box['app'],
        [
            'PATH' => $box['fake'].'/bin:'.getenv('PATH'),
            'HOME' => $box['dir'].'/home',
            'TMPDIR' => $box['tmp'],
            'CLOUDFLARE_ACCOUNT_ID' => '0123456789abcdef0123456789abcdef',
            'WRANGLER' => $box['wrangler'],
            'FAKE_DIR' => $box['fake'],
            ...$env,
        ],
    );
    $status = proc_close($proc);
    $out = (string) file_get_contents($outFile);
    $err = (string) file_get_contents($errFile);

    return ['status' => $status, 'out' => $out, 'err' => $err];
}

/** @return list<string> the calls of the fake wrangler, without the directory */
function wranglerCalls(array $box): array
{
    $file = $box['fake'].'/wrangler.log';
    $log = is_file($file) ? file_get_contents($file) : '';

    return array_values(array_map(fn (string $line) => explode(' :: ', $line, 2)[1] ?? $line, array_filter(explode("\n", (string) $log))));
}

/** @return list<string> every file and folder under vendor of the app */
function vendorTree(array $box): array
{
    $files = [];
    $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($box['app'].'/vendor', FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::SELF_FIRST);
    foreach ($it as $file) {
        $files[] = substr((string) $file, strlen($box['app']));
    }
    sort($files);

    return $files;
}

function envLine(array $box, string $name): ?string
{
    clearstatcache();

    $file = $box['app'].'/.env';

    return preg_match('/^'.$name.'=(.*)$/m', is_file($file) ? (string) file_get_contents($file) : '', $m) === 1 ? $m[1] : null;
}

afterEach(function () {
    foreach ($GLOBALS['deployWorkers'] ?? [] as $proc) {
        proc_terminate($proc, 9);
        proc_close($proc);
    }
    foreach ($GLOBALS['deploySandboxes'] ?? [] as $dir) {
        exec('chmod -R u+w '.escapeshellarg($dir).' 2> /dev/null; rm -rf '.escapeshellarg($dir));
    }
    $GLOBALS['deployWorkers'] = [];
    $GLOBALS['deploySandboxes'] = [];
});

$token = str_repeat('c', 64);

// a. The daily cap

it('keeps the cap that the Worker has now on a redeploy with --keep-token', function () use ($token) {
    $box = deploySandbox();
    $url = fakeWorker($box['fake'], $token, cap: 250);
    file_put_contents($box['app'].'/.env', "CODEMODE_CLOUDFLARE_URL={$url}\nCODEMODE_CLOUDFLARE_TOKEN={$token}\nCODEMODE_CLOUDFLARE_WORKER=codemode-shop\n");

    $run = runDeploy($box, ['--keep-token']);

    expect($run['status'])->toBe(0, $run['err'])
        ->and(file_get_contents($box['fake'].'/var'))->toBe('MAX_DYNAMIC_WORKERS_PER_DAY:250')
        ->and($run['out'])->toContain('daily cap: 250 ')
        ->and($run['out'])->toContain('kept');
});

it('sets the cap of --daily-cap on a redeploy with --keep-token', function () use ($token) {
    $box = deploySandbox();
    $url = fakeWorker($box['fake'], $token, cap: 250);
    file_put_contents($box['app'].'/.env', "CODEMODE_CLOUDFLARE_URL={$url}\nCODEMODE_CLOUDFLARE_TOKEN={$token}\nCODEMODE_CLOUDFLARE_WORKER=codemode-shop\n");

    $run = runDeploy($box, ['--keep-token', '--daily-cap', '77']);

    expect($run['status'])->toBe(0, $run['err'])
        ->and(file_get_contents($box['fake'].'/var'))->toBe('MAX_DYNAMIC_WORKERS_PER_DAY:77')
        ->and($run['out'])->toContain('daily cap: 77 ');
});

it('refuses --keep-token with no --daily-cap when it cannot read the cap of the Worker, and deploys nothing', function () use ($token) {
    $box = deploySandbox();
    $url = fakeWorker($box['fake'], 'another-token-of-the-worker-000000000000');
    file_put_contents($box['app'].'/.env', "CODEMODE_CLOUDFLARE_URL={$url}\nCODEMODE_CLOUDFLARE_TOKEN={$token}\nCODEMODE_CLOUDFLARE_WORKER=codemode-shop\n");

    $run = runDeploy($box, ['--keep-token']);

    expect($run['status'])->toBe(2)
        ->and($run['err'])->toContain('cannot read the daily cap')
        ->and($run['err'])->toContain('--daily-cap')
        ->and(wranglerCalls($box))->toBe([]);
});

it('prints the cap as a number after a first deploy', function () {
    $box = deploySandbox();

    $run = runDeploy($box, ['--name', 'codemode-shop']);

    expect($run['status'])->toBe(0, $run['err'])
        ->and(file_get_contents($box['fake'].'/var'))->toBe('MAX_DYNAMIC_WORKERS_PER_DAY:1000')
        ->and($run['out'])->toContain('daily cap: 1000 ');
});

// b. The Worker name in the env file

it('writes the Worker name to the env file, and a redeploy with no --name uses it', function () use ($token) {
    $box = deploySandbox();
    $first = runDeploy($box, ['--name', 'codemode-shop']);
    expect($first['status'])->toBe(0, $first['err'])
        ->and(envLine($box, 'CODEMODE_CLOUDFLARE_WORKER'))->toBe('codemode-shop');

    $second = runDeploy($box, ['--keep-token', '--daily-cap', '10']);

    expect($second['status'])->toBe(0, $second['err'])
        ->and(wranglerCalls($box)[count(wranglerCalls($box)) - 1])->toContain('deploy -c ')
        ->and(wranglerCalls($box)[count(wranglerCalls($box)) - 1])->toContain('--name codemode-shop')
        ->and($second['out'])->toContain('codemode-shop');
});

it('reads the Worker name from the URL of the env file when it has no Worker line', function () use ($token) {
    $box = deploySandbox("CODEMODE_CLOUDFLARE_URL=https://codemode-blog.fake-sub.workers.dev\nCODEMODE_CLOUDFLARE_TOKEN={$token}\n");

    $run = runDeploy($box, ['--keep-token', '--daily-cap', '10']);

    expect($run['status'])->toBe(0, $run['err'])
        ->and(implode("\n", wranglerCalls($box)))->toContain('--name codemode-blog');
});

// c. Do not write over a Worker of another app

it('refuses to write over a Worker of the name that the env file does not hold', function () {
    $box = deploySandbox();

    $run = runDeploy($box, [], ['FAKE_EXISTS' => 'codemode-runner']);

    expect($run['status'])->toBe(2)
        ->and($run['err'])->toContain('A Worker named codemode-runner is on the account')
        ->and($run['err'])->toContain('--name')
        ->and($run['err'])->toContain('--replace')
        ->and(implode("\n", wranglerCalls($box)))->not->toContain('deploy -c')
        ->and(file_get_contents($box['app'].'/.env'))->toBe("APP_NAME=Laravel\n");
});

it('writes over that Worker with --replace', function () {
    $box = deploySandbox();

    $run = runDeploy($box, ['--replace'], ['FAKE_EXISTS' => 'codemode-runner']);

    expect($run['status'])->toBe(0, $run['err'])
        ->and(envLine($box, 'CODEMODE_CLOUDFLARE_WORKER'))->toBe('codemode-runner');
});

it('deploys a Worker of a name that is not on the account', function () {
    $box = deploySandbox();

    $run = runDeploy($box, ['--name', 'codemode-new'], ['FAKE_EXISTS' => 'codemode-runner']);

    expect($run['status'])->toBe(0, $run['err'])
        ->and(wranglerCalls($box)[0])->toBe('deployments list --name codemode-new');
});

it('makes a new token for the Worker of the env file with no check', function () use ($token) {
    $box = deploySandbox("CODEMODE_CLOUDFLARE_URL=https://codemode-shop.fake-sub.workers.dev\nCODEMODE_CLOUDFLARE_TOKEN={$token}\nCODEMODE_CLOUDFLARE_WORKER=codemode-shop\n");

    $run = runDeploy($box, ['--daily-cap', '5'], ['FAKE_EXISTS' => 'codemode-shop']);

    expect($run['status'])->toBe(0, $run['err'])
        ->and(implode("\n", wranglerCalls($box)))->not->toContain('deployments list')
        ->and(envLine($box, 'CODEMODE_CLOUDFLARE_TOKEN'))->not->toBe($token);
});

it('refuses a code-only deploy (--keep-token) over a Worker of the name that the env file does not hold', function () {
    $box = deploySandbox();

    $run = runDeploy($box, ['--keep-token', '--daily-cap', '5'], ['FAKE_EXISTS' => 'codemode-runner']);

    expect($run['status'])->toBe(2)
        ->and($run['err'])->toContain('A Worker named codemode-runner is on the account')
        ->and($run['err'])->toContain('--replace')
        ->and(wranglerCalls($box))->toBe(['deployments list --name codemode-runner'])
        ->and(file_get_contents($box['app'].'/.env'))->toBe("APP_NAME=Laravel\n");
});

it('does not give a new token to a Worker of the same name on another account', function () use ($token) {
    // The env file holds codemode-shop on another workers.dev subdomain
    // (another account): the deploy reached a Worker of the same name.
    $env = "CODEMODE_CLOUDFLARE_URL=https://codemode-shop.other-sub.workers.dev\nCODEMODE_CLOUDFLARE_TOKEN={$token}\nCODEMODE_CLOUDFLARE_WORKER=codemode-shop\n";
    $box = deploySandbox($env);

    $run = runDeploy($box, ['--daily-cap', '5'], ['FAKE_EXISTS' => 'codemode-shop']);

    expect($run['status'])->toBe(2)
        ->and($run['err'])->toContain('another workers.dev subdomain')
        ->and($run['err'])->toContain('CLOUDFLARE_ACCOUNT_ID')
        ->and($run['err'])->toContain('--replace')
        ->and($run['err'])->not->toContain('other-sub')
        ->and($run['err'])->not->toContain('fake-sub')
        ->and(implode("\n", wranglerCalls($box)))->not->toContain('secret put')
        ->and(file_get_contents($box['app'].'/.env'))->toBe($env);
});

it('gives a new token to the Worker on another subdomain with --replace', function () use ($token) {
    $box = deploySandbox("CODEMODE_CLOUDFLARE_URL=https://codemode-shop.other-sub.workers.dev\nCODEMODE_CLOUDFLARE_TOKEN={$token}\nCODEMODE_CLOUDFLARE_WORKER=codemode-shop\n");

    $run = runDeploy($box, ['--daily-cap', '5', '--replace'], ['FAKE_EXISTS' => 'codemode-shop']);

    expect($run['status'])->toBe(0, $run['err'])
        ->and(envLine($box, 'CODEMODE_CLOUDFLARE_URL'))->toBe('https://codemode-shop.fake-sub.workers.dev');
});

it('stops when it cannot check the account, with a short hint first', function () {
    $box = deploySandbox();

    $run = runDeploy($box, [], ['FAKE_LIST_FAIL' => '1']);

    expect($run['status'])->toBe(1)
        ->and(strtok($run['err'], "\n"))->toContain('wrangler whoami')
        ->and(implode("\n", wranglerCalls($box)))->not->toContain('deploy -c')
        ->and($run['err'])->not->toContain('0123456789abcdef0123456789abcdef');
});

// d. An option with no value

it('says which option needs a value', function (array $args, string $option) {
    $box = deploySandbox();

    $run = runDeploy($box, $args);

    expect($run['status'])->toBe(2)
        ->and($run['err'])->toBe("codemode-cloudflare-deploy: {$option} needs a value\n")
        ->and(wranglerCalls($box))->toBe([]);
})->with([
    '--env-file' => [['--env-file'], '--env-file'],
    '--name' => [['--name'], '--name'],
    '--daily-cap' => [['--daily-cap'], '--daily-cap'],
    '--name before an option' => [['--name', '--keep-token'], '--name'],
]);

// e. WRANGLER with arguments

it('runs a WRANGLER command with arguments, with no eval', function () {
    $box = deploySandbox();

    $run = runDeploy($box, ['--name', 'codemode-shop'], ['WRANGLER' => 'bash '.$box['wrangler']]);

    expect($run['status'])->toBe(0, $run['err'])
        ->and(envLine($box, 'CODEMODE_CLOUDFLARE_URL'))->toBe('https://codemode-shop.fake-sub.workers.dev');
});

it('gives a clear error when the WRANGLER command is not found', function () {
    $box = deploySandbox();

    $run = runDeploy($box, ['--name', 'codemode-shop'], ['WRANGLER' => $box['dir'].'/no-such-wrangler --x']);

    expect($run['status'])->toBe(2)
        ->and($run['err'])->toContain('WRANGLER')
        ->and($run['err'])->toContain('is not found');
});

it('takes a relative WRANGLER path from the current directory, also with arguments', function (string $wrangler) {
    $box = deploySandbox();
    mkdir($box['app'].'/node_modules/.bin', 0700, true);
    copy($box['wrangler'], $box['app'].'/node_modules/.bin/wrangler');
    chmod($box['app'].'/node_modules/.bin/wrangler', 0755);

    $run = runDeploy($box, ['--name', 'codemode-shop'], ['WRANGLER' => $wrangler]);

    // The fake wrangler logs each call; it ran from the temp folder, not the app folder.
    expect($run['status'])->toBe(0, $run['err'])
        ->and(envLine($box, 'CODEMODE_CLOUDFLARE_URL'))->toBe('https://codemode-shop.fake-sub.workers.dev')
        ->and(wranglerCalls($box))->not->toBe([])
        ->and((string) file_get_contents($box['fake'].'/wrangler.log'))->not->toContain($box['app'].' :: ');
})->with([
    'node_modules/.bin/wrangler' => ['node_modules/.bin/wrangler'],
    './node_modules/.bin/wrangler' => ['./node_modules/.bin/wrangler'],
]);

it('does not run text of WRANGLER as shell code', function () {
    $box = deploySandbox();
    $marker = $box['dir'].'/ran';

    runDeploy($box, ['--name', 'codemode-shop'], ['WRANGLER' => $box['wrangler'].' ; touch '.$marker]);

    expect(file_exists($marker))->toBeFalse();
});

// f. The mode of the env file

it('keeps the mode, the order and the other lines of an existing env file', function () {
    $box = deploySandbox("APP_NAME=Laravel\nCODEMODE_CLOUDFLARE_URL=old\n# keep\nAPP_KEY=x\n");

    $run = runDeploy($box, ['--name', 'codemode-shop']);
    clearstatcache();

    expect($run['status'])->toBe(0, $run['err'])
        ->and(fileperms($box['app'].'/.env') & 0777)->toBe(0644)
        ->and(preg_replace('/TOKEN=\w+/', 'TOKEN=t', (string) file_get_contents($box['app'].'/.env')))
        ->toBe("APP_NAME=Laravel\nCODEMODE_CLOUDFLARE_URL=https://codemode-shop.fake-sub.workers.dev\n# keep\nAPP_KEY=x\nCODEMODE_CLOUDFLARE_TOKEN=t\nCODEMODE_CLOUDFLARE_WORKER=codemode-shop\n");
});

it('writes the target of a symlinked env file: the link, the mode and the other lines stay', function () use ($token) {
    $box = deploySandbox(null);
    mkdir($box['dir'].'/shared');
    $shared = $box['dir'].'/shared/.env';
    file_put_contents($shared, "APP_KEY=secret\nCODEMODE_CLOUDFLARE_URL=https://codemode-shop.fake-sub.workers.dev\nCODEMODE_CLOUDFLARE_TOKEN={$token}\nCODEMODE_CLOUDFLARE_WORKER=codemode-shop\n");
    chmod($shared, 0640);
    symlink('../shared/.env', $box['app'].'/.env');

    $run = runDeploy($box, ['--daily-cap', '5']);
    clearstatcache();

    expect($run['status'])->toBe(0, $run['err'])
        ->and(is_link($box['app'].'/.env'))->toBeTrue()
        ->and(readlink($box['app'].'/.env'))->toBe('../shared/.env')
        ->and(fileperms($shared) & 0777)->toBe(0640)
        ->and($run['out'])->toContain('(mode 640)')
        ->and((string) file_get_contents($shared))->toStartWith("APP_KEY=secret\n")
        ->and(envLine($box, 'CODEMODE_CLOUDFLARE_TOKEN'))->not->toBe($token)
        ->and(strlen((string) envLine($box, 'CODEMODE_CLOUDFLARE_TOKEN')))->toBe(64);
});

it('keeps the group of an existing env file', function () use ($token) {
    $mine = posix_getgid();
    $other = null;
    foreach (posix_getgroups() ?: [] as $gid) {
        if ($gid !== $mine) {
            $other = $gid;
            break;
        }
    }
    if ($other === null) {
        $this->markTestSkipped('The user has only one group.');
    }
    $box = deploySandbox("APP_KEY=x\nCODEMODE_CLOUDFLARE_URL=https://codemode-shop.fake-sub.workers.dev\nCODEMODE_CLOUDFLARE_TOKEN={$token}\nCODEMODE_CLOUDFLARE_WORKER=codemode-shop\n");
    chgrp($box['app'].'/.env', $other);
    chmod($box['app'].'/.env', 0640);

    $run = runDeploy($box, ['--daily-cap', '5']);
    clearstatcache();

    expect($run['status'])->toBe(0, $run['err'])
        ->and(filegroup($box['app'].'/.env'))->toBe($other)
        ->and(fileperms($box['app'].'/.env') & 0777)->toBe(0640)
        ->and(envLine($box, 'CODEMODE_CLOUDFLARE_TOKEN'))->not->toBe($token);
});

it('writes the env file in place when its folder is read-only', function () use ($token) {
    $box = deploySandbox("CODEMODE_CLOUDFLARE_URL=https://codemode-shop.fake-sub.workers.dev\nCODEMODE_CLOUDFLARE_TOKEN={$token}\nCODEMODE_CLOUDFLARE_WORKER=codemode-shop\n");
    chmod($box['app'].'/.env', 0666);
    chmod($box['app'], 0555);

    $run = runDeploy($box, ['--daily-cap', '5']);
    chmod($box['app'], 0700);
    clearstatcache();

    expect($run['status'])->toBe(0, $run['err'])
        ->and(fileperms($box['app'].'/.env') & 0777)->toBe(0666)
        ->and(envLine($box, 'CODEMODE_CLOUDFLARE_TOKEN'))->not->toBe($token)
        ->and(strlen((string) envLine($box, 'CODEMODE_CLOUDFLARE_TOKEN')))->toBe(64);
});

it('changes nothing on the account when it cannot write the env file', function (string $case) use ($token) {
    $box = deploySandbox("CODEMODE_CLOUDFLARE_URL=https://codemode-shop.fake-sub.workers.dev\nCODEMODE_CLOUDFLARE_TOKEN={$token}\nCODEMODE_CLOUDFLARE_WORKER=codemode-shop\n");
    if ($case === 'a read-only file') {
        chmod($box['app'].'/.env', 0444);
        $args = ['--daily-cap', '5'];
    } else {
        chmod($box['app'], 0555);
        $args = ['--daily-cap', '5', '--name', 'codemode-shop', '--env-file', $box['app'].'/new/.env'];
    }
    $before = (string) file_get_contents($box['app'].'/.env');

    $run = runDeploy($box, $args);
    chmod($box['app'], 0700);
    chmod($box['app'].'/.env', 0644);

    expect($run['status'])->toBe(1)
        ->and($run['err'])->toContain('cannot write')
        ->and($run['err'])->toContain('Nothing was deployed')
        ->and(wranglerCalls($box))->toBe([])
        ->and((string) file_get_contents($box['app'].'/.env'))->toBe($before);
})->with(['a read-only file', 'a new file in a read-only folder']);

it('says that the token changed, and gives the step to recover, when the env file write fails after the secret is put', function (bool $holds) use ($token) {
    $box = $holds
        ? deploySandbox("CODEMODE_CLOUDFLARE_URL=https://codemode-shop.fake-sub.workers.dev\nCODEMODE_CLOUDFLARE_TOKEN={$token}\nCODEMODE_CLOUDFLARE_WORKER=codemode-shop\n")
        : deploySandbox();
    // A read-only folder: no rename, so the write goes in place and fails.
    chmod($box['app'], 0555);

    $run = runDeploy($box, ['--daily-cap', '5', '--name', 'codemode-shop'], ['FAKE_SECRET_LOCK' => $box['app'].'/.env']);
    chmod($box['app'], 0700);
    chmod($box['app'].'/.env', 0644);

    expect($run['status'])->toBe(1)
        ->and(wranglerCalls($box)[count(wranglerCalls($box)) - 1])->toStartWith('secret put RUNNER_TOKEN')
        ->and($run['err'])->toContain('codemode-shop has a new token')
        ->and($run['err'])->toContain('HTTP 401')
        ->and($run['err'])->toContain('vendor/bin/codemode-cloudflare-deploy --name codemode-shop --env-file '.$box['app'].'/.env'.($holds ? '' : ' --replace'))
        ->and(envLine($box, 'CODEMODE_CLOUDFLARE_TOKEN'))->toBe($holds ? $token : null);
})->with(['the env file holds the Worker' => true, 'a first deploy' => false]);

it('makes a new env file with mode 600', function () {
    $box = deploySandbox(null);

    $run = runDeploy($box, ['--name', 'codemode-shop']);
    clearstatcache();

    expect($run['status'])->toBe(0, $run['err'])
        ->and(fileperms($box['app'].'/.env') & 0777)->toBe(0600);
});

// g. Nothing in vendor

it('writes nothing in vendor and removes its temp folder', function (array $env, int $status) {
    $box = deploySandbox();
    $before = vendorTree($box);

    $run = runDeploy($box, ['--name', 'codemode-shop'], $env);

    expect($run['status'])->toBe($status, $run['err'])
        ->and(vendorTree($box))->toBe($before)
        ->and(scandir($box['tmp']))->toBe(['.', '..'])
        ->and(implode("\n", wranglerCalls($box)))->toContain('deploy -c ');
})->with([
    'a deploy' => [[], 0],
    'a failed deploy' => [['FAKE_DEPLOY_FAIL' => '1'], 1],
]);

// h. A failed deploy

it('starts the output of a failed deploy with one short line, and does not print the account ID', function () {
    $box = deploySandbox();

    $run = runDeploy($box, ['--name', 'codemode-shop'], ['FAKE_DEPLOY_FAIL' => '1']);
    $first = strtok($run['err'], "\n");

    expect($run['status'])->toBe(1)
        ->and($first)->toContain('wrangler deploy of codemode-shop failed')
        ->and($first)->toContain('wrangler whoami')
        ->and($first)->toContain('wrangler login')
        ->and($first)->toContain('Workers Paid plan')
        ->and($first)->toContain('workers.dev subdomain')
        ->and($run['err'])->not->toContain('0123456789abcdef0123456789abcdef')
        ->and(file_get_contents($box['app'].'/.env'))->toBe("APP_NAME=Laravel\n");
});

// i. After a new token

it('names config:cache and the other app servers after a deploy that makes a new token, and prints no token or URL', function () {
    $box = deploySandbox();

    $run = runDeploy($box, ['--name', 'codemode-shop']);
    $token = (string) envLine($box, 'CODEMODE_CLOUDFLARE_TOKEN');

    expect($run['status'])->toBe(0, $run['err'])
        ->and(strlen($token))->toBe(64)
        ->and((int) file_get_contents($box['fake'].'/secret-length'))->toBe(64)
        ->and($run['out'])->toContain('php artisan config:cache')
        ->and($run['out'])->toContain('each app server')
        ->and($run['out'].$run['err'])->not->toContain($token)
        ->and($run['out'].$run['err'])->not->toContain('fake-sub.workers.dev');
});

it('refuses a Worker name that does not start with codemode-', function () {
    $box = deploySandbox();

    $run = runDeploy($box, ['--name', 'NAME']);

    expect($run['status'])->toBe(2)
        ->and($run['err'])->toContain('codemode-')
        ->and(wranglerCalls($box))->toBe([]);
});

// j. No account data of wrangler in the output (the fresh-app check of 2026-12-13)

it('prints no account ID, email, account name, token scope or workers.dev host of wrangler on a failure', function (array $env, array $args) {
    $box = deploySandbox();

    $run = runDeploy($box, $args, ['FAKE_AUTH_TABLE' => '1', ...$env]);
    $all = $run['out'].$run['err'];

    expect($run['status'])->toBe(1)
        ->and($all)->toContain('Authentication error')
        ->and($all)->not->toContain('0123456789abcdef0123456789abcdef')
        ->and($all)->not->toContain('fedcba9876543210fedcba9876543210')
        ->and($all)->not->toContain('00112233445566778899aabbccddeeff')
        ->and($all)->not->toContain('owner@example.org')
        ->and($all)->not->toContain('Example Widgets')
        ->and($all)->not->toContain("owner@example.org's Account")
        ->and($all)->not->toContain('workers_scripts')
        ->and($all)->not->toContain('owner-sub')
        ->and($all)->not->toContain('fake-sub')
        // No color codes, and no path in the home folder (it holds the user name of the machine).
        ->and($all)->toContain('A colored line of wrangler')
        ->and($all)->not->toContain("\033")
        ->and($all)->not->toContain($box['dir'].'/home')
        ->and($all)->not->toContain('Credentials are stored');
})->with([
    'the check for a Worker of the name' => [['FAKE_LIST_FAIL' => '1'], []],
    'the deploy' => [['FAKE_DEPLOY_FAIL' => '1'], ['--name', 'codemode-shop']],
    'no URL in the deploy output' => [['FAKE_DEPLOY_NO_URL' => '1'], ['--name', 'codemode-shop']],
    'the secret put' => [['FAKE_SECRET_FAIL' => '1'], ['--name', 'codemode-shop']],
]);

it('runs wrangler with no banner and no colors', function () {
    $box = deploySandbox();

    $run = runDeploy($box, ['--name', 'codemode-shop']);
    $lines = array_values(array_unique(array_filter(explode("\n", (string) file_get_contents($box['fake'].'/env')))));

    expect($run['status'])->toBe(0, $run['err'])
        ->and($lines)->toBe(['true 0 1']);
});

it('ends the output of each failure with the hint', function (array $env, array $args) {
    $box = deploySandbox();

    $run = runDeploy($box, $args, $env);
    $lines = array_values(array_filter(explode("\n", $run['err'])));

    expect($run['status'])->toBe(1)
        ->and(end($lines))->toContain('wrangler whoami')
        ->and(end($lines))->toContain('wrangler login');
})->with([
    'the check for a Worker of the name' => [['FAKE_LIST_FAIL' => '1'], []],
    'the deploy' => [['FAKE_DEPLOY_FAIL' => '1'], ['--name', 'codemode-shop']],
    'no URL in the deploy output' => [['FAKE_DEPLOY_NO_URL' => '1'], ['--name', 'codemode-shop']],
    'the secret put' => [['FAKE_SECRET_FAIL' => '1'], ['--name', 'codemode-shop']],
]);
