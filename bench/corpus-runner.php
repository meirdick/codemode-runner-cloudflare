<?php

// Runner file for the corpus diff tool of the code mode project (SPEC.md
// rule 16.5). The tool and the corpus are not in this repository; the tool
// loads this file with --runner=<this file> --variant=<name>. Variants:
//   websocket, ws-kept, replay
//                       the deployed Worker (CODEMODE_CLOUDFLARE_ENV, see
//                       tests/Pest.php):
//                       a new WebSocket for each run (the default), a kept
//                       WebSocket, the replay bridge. Each program loads 1
//                       Dynamic Worker or more; the ledger counts them, and
//                       the run stops at the budget.
//   websocket-local, ws-kept-local, replay-local
//                       the same variants on the hosted entry and its
//                       Durable Object in a local workerd (offline, no cost).

declare(strict_types=1);

if (realpath((string) ($_SERVER['SCRIPT_FILENAME'] ?? '')) === __FILE__) {
    fwrite(STDERR, basename(__FILE__).": a runner file for the corpus diff tool of the code mode project. The tool and the corpus are not in this repository. This file does nothing alone.\n");
    exit(1);
}

require dirname(__DIR__).'/vendor/autoload.php';
require dirname(__DIR__).'/tests/Pest.php';

use CodeMode\Cloudflare\CloudflareRunner;
use CodeMode\Cloudflare\Tests\Support\LocalHosted;
use CodeMode\Workerd\Bridge;

$local = function (Bridge $bridge, bool $keep): CloudflareRunner {
    static $hosted = null;
    $hosted ??= new LocalHosted(bin2hex(random_bytes(32)));
    $hosted->start();

    return new CloudflareRunner($hosted->url(), (string) $hosted->token, $bridge, $keep);
};

return [
    'websocket' => fn () => hostedRunner(Bridge::WebSocket, false, 'v1 corpus'),
    'ws-kept' => fn () => hostedRunner(Bridge::WebSocket, true, 'v1 corpus'),
    'replay' => fn () => hostedRunner(Bridge::Replay, false, 'v1 corpus'),
    'websocket-local' => fn () => $local(Bridge::WebSocket, false),
    'ws-kept-local' => fn () => $local(Bridge::WebSocket, true),
    'replay-local' => fn () => $local(Bridge::Replay, false),
];
