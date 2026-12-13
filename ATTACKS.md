# Cloudflare runner: attacks (contract version 1)

Date: 2026-12-12. Target: this package and the deployed Worker `codemode-runner` (entry `runner-workerd/worker/hosted.js`). The attacks of the loader and the harness (A01 to A23, W1, W2, and F01 to F13 of the adversarial check) are in `runner-workerd/ATTACKS.md`; the same files run here. The hosted conformance and Intl suites ran on the deployed Worker after these fixes (877 passed).

Run them with `vendor/bin/pest --testsuite=Attack` (local workerd with the hosted entry, no cost) and `vendor/bin/pest --group=hosted` (the deployed Worker; billed).

## Results

All pass.

| ID | Attack | Result | Test |
|---|---|---|---|
| Probes | `AbortSignal.timeout`, `setTimeout`, `scheduler.wait`, `cloudflare:workers` `env`, `caches`, `navigator`, the local time zone. | The reference outcome or `unsupported`, on both bridges. | Attack |
| X1, X3 | A replay run with many tool calls, to load a Dynamic Worker in each round. | One Dynamic Worker for 10 calls; `stats.dynamicWorkers` is 1. | Hosted, Local |
| X4 | Runs past the daily cap. | `RunnerUnavailable(capacity)`. Cap 0 refuses every run; cap 25 allows 31 runs from one loader isolate (at most 19 over). | Local |
| X8 | Big results (16 MiB), 2000 log lines of 10 KB, 20 strings of 1 MiB. | Each run gets `limit`; the next run works. | Attack |
| X9 | A run that the host cancels, then a later round of the same run ID. | The Durable Object drops the run; the later round gets `resend`, not the old run. | Attack |
| X11 | `while (true) {}` with `timeoutMs` 1000. | `limit` within 2000 ms; the next run starts at once. | Hosted |
| X13 | Requests without the token to `/health`, `/run`, `/ws`. | 401 on each. A missing or short secret gives 503 on each (fail closed). | Hosted, Local |
| X14 | The program reads the time zone. | UTC, the same as the reference. | Hosted, Attack |
| Run ID | A `/run` with a run ID that is not 16 to 64 hex characters (to reach the `budget:` object). | Refused. | Local |

## What stays open

- **CPU after the limit is billed.** After a `limit` for CPU, the isolate can use CPU for about 2.5 s more. A program that loops costs about `timeoutMs` + 2.5 s of CPU.
- **The daily cap is not exact.** It can pass the cap by 19 for each loader isolate. A refused start counts.
- **The token is one secret for the whole Worker.** Anyone with it can start runs up to the daily cap. Rotate it with `vendor/bin/codemode-cloudflare-deploy` (without `--keep-token`).
- **`RunEntry` is an entrypoint of the Worker.** Each WebSocket run loads its Dynamic Worker in a sub-request through `ctx.exports.RunEntry`, so the isolate is freed when the run ends (F08). It is not a route, but another Worker of the same account can bind to it. It checks `RUNNER_TOKEN` and counts against the daily cap.
- **The time zone spans come from local workerd.** Cloudflare can update its tz data without a new package; a zone that starts to differ then gives a wrong text until the list changes. The hosted Intl suite checks 344 programs, not every zone.
