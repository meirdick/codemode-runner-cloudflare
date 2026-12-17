<?php

// Router for `php -S`: a fake loader Worker for the tests of the deploy
// script and of codemode:install cloudflare. It answers only GET /health.
// FAKE_TOKEN      the token that it takes
// FAKE_VERSION    the loader version (default loader-5/harness-5)
// FAKE_CAP        the cap that /health gives (default 1000)
// FAKE_COUNT      the count that /health gives (default 3)
// FAKE_DIR        each request appends one line to FAKE_DIR/worker.log
// FAKE_STATUS     not 0: every route answers this status (503: no RUNNER_TOKEN)

file_put_contents(getenv('FAKE_DIR').'/worker.log', ($_SERVER['REQUEST_METHOD'] ?? '').' '.($_SERVER['REQUEST_URI'] ?? '')."\n", FILE_APPEND);
if ((int) getenv('FAKE_STATUS') !== 0) {
    http_response_code((int) getenv('FAKE_STATUS'));
    echo 'the runner has no RUNNER_TOKEN secret of 32 or more characters: every run is refused';

    return true;
}
if (($_SERVER['REQUEST_URI'] ?? '') !== '/health') {
    http_response_code(404);
    echo 'not found';

    return true;
}
if (($_SERVER['HTTP_AUTHORIZATION'] ?? '') !== 'Bearer '.getenv('FAKE_TOKEN')) {
    http_response_code(401);
    echo 'unauthorized';

    return true;
}
header('Content-Type: application/json');
echo json_encode([
    'ok' => true,
    'version' => getenv('FAKE_VERSION') ?: 'loader-5/harness-5',
    'lastExit' => null,
    'cap' => ['day' => gmdate('Y-m-d'), 'count' => (int) (getenv('FAKE_COUNT') ?: 3), 'cap' => (int) (getenv('FAKE_CAP') ?: 1000)],
]);

return true;
