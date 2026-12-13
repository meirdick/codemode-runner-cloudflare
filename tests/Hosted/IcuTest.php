<?php

declare(strict_types=1);

use CodeMode\RunInputs;
use CodeMode\Testing\FakeBridge;
use CodeMode\Testing\ReferenceRunner;
use CodeMode\Workerd\Bridge;

// Rule 13.9 on Cloudflare: the Intl programs of the workerd package give the
// node 26.13 text or unsupported. The ICU list (worker/icu.js) is made on
// local workerd; this checks that the Cloudflare runtime gives the same.
// WebSocket bridge only: the harness is the same on both bridges.

$programs = [];
foreach (require dirname(__DIR__, 3).'/runner-workerd/tests/Intl/programs.php' as $name => $source) {
    $programs[$name] = [$source];
}

it('gives the reference text or unsupported on Cloudflare', function (string $source) {
    static $runner = null;
    $runner ??= hostedRunner(Bridge::WebSocket, true, 'v1 hosted icu');
    $inputs = new RunInputs(1796083200000, 1);
    $reference = (new ReferenceRunner)->run($source, new FakeBridge, null, $inputs);
    $result = $runner->run($source, new FakeBridge, null, $inputs);

    if ($result->error?->type->value === 'unsupported') {
        expect($result->error->message)->toContain('is not available in this runtime');

        return;
    }
    expect($result->ok)->toBe($reference->ok)
        ->and($result->json)->toBe($reference->json);
})->with($programs)->group('hosted');
