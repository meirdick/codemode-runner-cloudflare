# Cloudflare runner for code mode

`codemode/runner-cloudflare`, contract version 1 (`packages/codemode/SPEC.md`).

Documentation: <https://codemode-laravel.meirdick.com/docs/>

## What it is

- A `CodeRunner` that runs a model's JavaScript program in a Cloudflare Dynamic Worker: a new V8 isolate for each run, with no network, an empty `env` and one capability, the `tools` binding.
- Your PHP app opens the connection. Each tool call comes back over it and runs in your PHP process. Your app needs no public route.
- It is the workerd runner (`codemode/runner-workerd`) pointed at a deployed Worker. The loader files are the same; the Worker entry is `runner-workerd/worker/hosted.js`.
- One Worker for each app (default name `codemode-runner`; give each app its own `codemode-` name). The secret `RUNNER_TOKEN` guards every route.

## When to pick it

Pick it when you cannot run workerd next to PHP, or when one tenant must not slow another: Cloudflare limits the CPU of each isolate, so a busy program does not block other runs (local workerd has no such limit).

Do not pick it when:

- You need a memory cap other than 128 MB. A `max_memory_bytes` above 134217728 is `misconfigured`; a lower value is not kept. The execute_code description of `codemode/laravel` says 128 MB for this runner.
- You need no cost for each run, or no network between PHP and the runner. See "Cost".

## Install

Needs a Cloudflare account on the Workers Paid plan (Dynamic Workers need it), wrangler 4.156 or later (logged in), `openssl`, `curl`, and PHP 8.2 or later with `ext-curl` and `ext-json`.

In a Laravel app, `php artisan codemode:install cloudflare` does the steps at a terminal: it asks, deploys after a yes, and checks the Worker (see the README of `codemode/laravel`). By hand:

```sh
composer require codemode/runner-cloudflare
CLOUDFLARE_ACCOUNT_ID=<account ID> vendor/bin/codemode-cloudflare-deploy --name codemode-<app> --env-file .env
```

- The script deploys the Worker, sets a new random `RUNNER_TOKEN` (`openssl rand -hex 32`, through stdin), and writes `CODEMODE_CLOUDFLARE_URL`, `CODEMODE_CLOUDFLARE_TOKEN` and `CODEMODE_CLOUDFLARE_WORKER` (the name) to the env file. It replaces these lines where they are, and keeps the other lines, their order, and the owner, the group and the mode of the file (a new file gets mode 600). For a symlinked env file, it writes the target, and the link stays. When a rename cannot keep the owner and the group, or the folder is read-only, it writes the file in place. It prints no URL, no token and no account ID.
- **It does not lose a new token.** Before a deploy that makes a new token, the script checks that it can write the env file. If it cannot, it stops (exit 1) and changes nothing on the account. If the write still fails after the secret is put, the message says that the Worker has a new token, that each app server gets HTTP 401, and gives the command that makes a new token again.
- `--env-file PATH`: the env file (default: `.env` in the current directory).
- `--name codemode-x`: the Worker name. It must start with `codemode-` (lowercase letters, digits and `-`). With no `--name`, the script takes `CODEMODE_CLOUDFLARE_WORKER` of the env file, else the name in its `CODEMODE_CLOUDFLARE_URL`, else `codemode-runner`. So a redeploy needs no `--name`.
- **It does not write over a Worker of another app.** Before a deploy, when the env file does not hold the URL and the token of this Worker name, the script asks wrangler whether a Worker of this name is on the account. If it is, the script stops (exit 2) and names `--name` and `--replace`. This applies to `--keep-token` too: a code-only deploy sets the code and the daily cap of that Worker. `--replace` writes over it: its code and cap change, a deploy with no `--keep-token` changes its token, and an app that uses it stops.
- **It does not give a new token to a Worker of another account.** When the env file holds a Worker of this name on a workers.dev subdomain, and the deploy reached a Worker of the same name on another subdomain (another account, for example an env file of production and the account ID of staging), the script stops before the new token (exit 2). The code and the cap of that Worker are deployed then, but its token and the env file do not change. Check `CLOUDFLARE_ACCOUNT_ID`, or give `--replace`. The script cannot see the subdomain of an account before the deploy, so this check comes after it.
- `--keep-token`: deploy the code only. The secret and the env file stay as they are.
- `--daily-cap N`: the daily cap of Dynamic Worker starts. With no `--daily-cap`, a redeploy keeps the cap that the Worker has now (`GET /health` with the URL and the token of the env file). When it cannot read it, `--keep-token` stops (exit 2) and asks for `--daily-cap`; a deploy with a new token sets 1000. A first deploy sets 1000. The script prints the cap as a number.
- `WRANGLER`: the wrangler command (default: `wrangler` on `PATH`). It can have arguments, split at spaces, for example `WRANGLER="npx wrangler"`. It is not run as shell code, so a path with a space does not work.
- The script deploys from a copy in a temp folder, so wrangler writes nothing in `vendor`. The copy goes at the end, also after a fault.
- Each failure of a wrangler call (the check for a Worker of the name, the deploy, a deploy output with no URL, the secret) starts and ends with one line: what failed, and what to check (the account ID with `wrangler whoami`, `wrangler login`, the Workers Paid plan, the workers.dev subdomain). The wrangler output between them has no account data. After an auth error wrangler prints the login: the email, a table of the accounts (name and ID) and the scopes of the token. The script drops the table, the scopes and the list of accounts, and replaces each account ID (32 hex characters), each email address and each workers.dev host. It runs wrangler with `WRANGLER_HIDE_BANNER=true`, `FORCE_COLOR=0` and `NO_COLOR=1`. It also removes the color codes that wrangler still prints, drops the line with the path of the wrangler credentials, and writes `~` for the home folder.
- After a deploy that makes a new token, the script says: run `php artisan config:cache` again if the app caches its config, and give each app server that uses the Worker the new token line (the old token no longer works).
- An option with no value gives `<option> needs a value` (exit 2).
- After `composer update`, run the script again with `--keep-token`: the loader and the runner must have the same protocol version (`loader-5/harness-5`). A mismatch is `RunnerUnavailable(misconfigured)`, and the message names `vendor/bin/codemode-cloudflare-deploy --keep-token --name <the Worker of the URL>`.
- The Worker fails closed: without the secret, or with a secret of less than 32 characters, every route answers 503. Without the token, every route answers 401, `/health` too. For a 503, the fault message names a deploy that makes a new token (`vendor/bin/codemode-cloudflare-deploy --name <the Worker of the URL>`, also `CloudflareRunner::tokenCommand()`), not `--keep-token`: a code-only deploy does not set a token.

## Config

```php
'cloudflare' => [
    'driver' => 'cloudflare',
    'url' => env('CODEMODE_CLOUDFLARE_URL'),
    'token' => env('CODEMODE_CLOUDFLARE_TOKEN'),
    'bridge' => 'websocket',      // or 'replay'
    'keep_connection' => false,
    'start_timeout_ms' => 5000,
    'worker' => env('CODEMODE_CLOUDFLARE_WORKER'),
],
```

- The keys: `driver`, `url`, `token`, `bridge`, `keep_connection`, `start_timeout_ms`, `worker`. No other key.
- `worker`: the Worker name that the deploy script writes as `CODEMODE_CLOUDFLARE_WORKER`. A fault text puts it in the deploy command when the URL names no Worker (a custom domain); with no `worker`, that command says `NAME`. `null` is not set. Another value must be a name that the deploy script takes (`codemode-`, then lowercase letters, digits and `-`, at most 63 characters), else the block is `misconfigured`.
- `url` must be `https://` (or `http://` for `127.0.0.1` and `localhost`); a `unix://` URL is refused. `token` must have 32 or more characters. A missing `url` or `token` makes the factory throw `InvalidArgumentException`, and the message names `codemode:install cloudflare` and the deploy script; the manager turns it into `RunnerUnavailable(misconfigured)` (rule 14.6).
- `CloudflareRunner::check()` makes one `GET /health` with the token and gives `status` (`ok`, `auth`, `no_token`, `version`, `unreachable` or `other`), `httpCode`, the loader `version`, the day's `count` and `cap`, and a `detail` with no URL and no token. `codemode:install cloudflare` uses it.
- `start_timeout_ms`: default 5000, a whole number from 1 to 600000. It bounds one start attempt: connect, the cap check, the isolate load and the harness setup. A pass is `RunnerUnavailable(unreachable)`. With the one retry of rule 11.4, a start fault comes at most 2 × `start_timeout_ms` + 50 ms after the call of `run()` (rule 12.13).
- `bridge`: `websocket` sends the run and each tool call over one WebSocket. `replay` posts one HTTPS round for each tool call to a Durable Object that holds the run between rounds, so the program runs once in one Dynamic Worker. If the object lost the run, it answers `resend`, PHP sends the whole journal, and the object runs the program again with it in a new Dynamic Worker (pinned clock and seed).
- `keep_connection` is false by default: it is not measured whether an idle kept WebSocket is billed (rule 12.13). A kept connection carries no program state.
- `max_memory_bytes` above 134217728 is `RunnerUnavailable(misconfigured)`. A deploy does not change this cap: the message names no deploy command.
- An unknown key throws `InvalidArgumentException`.

## Limits and faults

- **Time.** The loader sets `limits.cpuMs` to `timeoutMs` on each Dynamic Worker. A program that waits ends at the deadline; a busy program ends when Cloudflare stops the isolate, and PHP reports `limit` by `timeoutMs` + 1000 ms. The next run is not blocked. After a `limit` for CPU, the isolate can use CPU for about 2.5 s more, and this time is billed.
- **Memory.** 128 MB for each isolate (the platform cap). Past it the run gets `limit` with the memory message. The runner cannot take a lower cap, so the execute_code description of `codemode/laravel` says 128 MB, not `max_memory_bytes`.
- **Sizes.** As in the workerd runner: source 262144 bytes, tool arguments 4 MiB, a replay journal 32 MiB, depth 500, messages 4096 bytes in `RunResult` (the program sees the whole message of a tool error, rule 4.5).
- **Faults.** `auth` for 401 or 403. `capacity` when Cloudflare refuses a new Dynamic Worker, or at the daily cap. `unreachable` with no connection or no start in `start_timeout_ms`. `lost` when the connection ends after the start. A start fault is retried once (rule 11.4); never after a tool call, and never after a refusal of the daily cap (rule 12.10).
- **Intl.** The calls of the ICU list give `unsupported` (see the workerd README: `formatRange`, currency and collation lists, 17 time zones in some spans, 75 zone names). The 344 Intl programs give the node 26.13 text or `unsupported` on Cloudflare too. The zone spans were found on local workerd; the tz data of Cloudflare can change without a new package.
- **What the runner cannot enforce.** `maxMemoryBytes` below 128 MB (the platform cap is fixed). CPU after a time `limit` (about 2.5 s more, billed). The daily cap under a burst of starts (see the bound below). Who else can call the Worker: anyone with the token can start runs up to the daily cap.

## Daily cap (rule 12.11)

- `MAX_DYNAMIC_WORKERS_PER_DAY` (default 1000, `--daily-cap N`) caps the Dynamic Worker starts of one UTC day. Past it, every run gets `RunnerUnavailable(capacity)` with a message that names the variable, until 00:00 UTC.
- **What it counts.** Each start adds 1: a run on a new or a kept connection, a replay run (once for the whole run), the resend of a replay run, and each retry of a start (rule 11.4). A refused start adds 1 too, but loads no Dynamic Worker. The runner does not retry a start that the daily cap refused, so a run refused at the cap adds 1. (Before 2026-12-13 it retried it, and such a run added 2.) The runner knows the refusal by the start of its message, `The daily cap of `, which the loader that is deployed now sends too: an old loader needs no redeploy. A syntax error that the loader finds before the load adds nothing. So on a day with no refusals, the count is the number of Dynamic Workers that this Worker loaded.
- **Where.** One Durable Object for each UTC day (`budget:YYYY-MM-DD`) keeps the count. It deletes the count two days later. A redeploy keeps the count.
- **Read it.** `GET /health` with the token:

  ```sh
  curl -H "Authorization: Bearer $CODEMODE_CLOUDFLARE_TOKEN" "$CODEMODE_CLOUDFLARE_URL/health"
  # {"ok":true,"version":"loader-5/harness-5","lastExit":null,"cap":{"day":"2026-12-12","count":61459,"cap":70000}}
  ```

  From PHP: `$runner->dailyCap()` on a `CloudflareRunner` gives `['day' => ..., 'count' => ..., 'cap' => ...]`, or null. The add of a start that has just begun can come some ms after the start.
- **Checked against Cloudflare.** On 2026-12-12 the counter grew by exactly the starts of each measured run: 100 of 100 (14:33 UTC), 100 and 169 (14:57 and 14:58, the adversarial check), 100 of 100 (15:19 to 15:20, after the fix of the add IDs). Cloudflare's own count (`workersInvocationsByOwnerAndScriptGroups { uniq { distinctDynamicWorkerCount } }`) was 0 to 3 lower than the starts in a minute: 100 at 14:33, 99 at 14:57, 166 at 14:58. It was never higher than the counter, so the counter errs on the safe side. It is not known if `uniq` is exact.
- **The check.** Each loader isolate keeps the last count that the counter gave it, the time of that answer, its own starts with no answer yet (a start that waits for the counter is one of them), and its starts whose add failed.
  - When that count plus the starts with no answer and the failed ones reaches the cap, the start is refused at once. (The count only grows in a day.)
  - When the answer is at most 60 s old and that sum is under the cap minus 1% of the cap (rounded up), the start does not wait. It begins, and its add goes on after it.
  - Else the start waits for the counter, and the counter's answer decides: the first start of a loader isolate in the day, an answer older than 60 s, and the last 1% under the cap.
- **Each start is counted once.** Each start has an ID. The counter object stores the IDs of the day and adds only the IDs that it has not seen, so a retry of an add whose answer was lost does not count twice. An add is tried 3 times (pauses of 100 ms and 1 s). When all 3 fail, the isolate keeps the IDs, counts them in the check above, and sends them with its next add. A start that waits for the counter and gets no answer does not start; it counts as a refused start.
- **Bound.** Real starts can pass the cap only through a start that did not wait, while other loader isolates made more than 1% of the cap in starts after the answer that this isolate has. Each such isolate then passes at most 1 start, plus the starts that it begins within one round trip to the counter (about 50 ms measured). So:
  - In one loader isolate no start passes the cap, also in a burst and with a slow counter (local tests: 12 concurrent starts; 2 waves of 20 starts with a counter that answers 25 ms later each way, cap 25: 25 start). Before the fix (deployed 2026-12-12 15:19 UTC) this burst started 40: the starts that waited for the counter were not in the sum.
  - When the Worker makes at most 1% of the cap in starts in any 60 s, no real start passes the cap.
  - Measured on the deployed Worker on 2026-12-12 with a cap 12 above the count: 12 runs passed, every later run was refused, and the count grew by 28 (12 starts, 16 refused starts). Before the 1% margin, the same test let 2 runs on a kept connection pass the cap. This test was not run again after the fix.
- **Cost of the check.** Target: 5 ms on the median run. Measured on the deployed Worker on 2026-12-12 (the `capMs` that the loader sends with `started`; sequential `return 1;` runs from the test machine; `bench/cap-check.php`). Median / p95 in ms:

  | Design | New connection | Kept connection | Replay |
  |---|---|---|---|
  | Shipped, 14:33 UTC, n = 40 / 40 / 20 | 42 / 51 (1 at 0) | 0 / 0 (39 at 0) | 45 / 49 (0 at 0) |
  | Shipped before the 1% margin (the same path far from the cap), 14:28 UTC, n = 100 / 70 / 40 | 43 / 56 (18 at 0) | 0 / 0 (69 at 0) | 49 / 56 (2 at 0) |
  | Wait for the counter on each start, 14:26 UTC, n = 30 / 20 / 10 | 45 / 58 | 55 / 57 | 53 / 57 |
  | Blocks reserved ahead (before this fix), n = 753 corpus starts | 23 / 40 (302 at 0) | not measured | not measured |

  - The target is met on a kept connection: the isolate keeps its count, so only the first run waits.
  - The target is missed on a new connection (median 42 ms) and on replay (median 45 ms). Over the 100 starts of the last run: median 31 ms, p95 49 ms, 40 at 0 ms. Cloudflare sends most new connections to a loader isolate that has no count yet (39 of 40 in the last run), and each replay run has its own Durable Object. The round trip to the counter object was 27 to 59 ms. The check is part of the start, so it adds to `stats.startMs`, not to `durationMs`.
  - The block scheme had a lower median on new connections. It took starts from counts that it reserved ahead, and it lost the counts that it did not use: on 2026-12-12 its count was about 16,000 above the Dynamic Workers that Cloudflare counted.
  - Not chosen: wait for the counter on each start (exact, no real start past the cap, but 55 ms on a kept connection too); start the add and the load at the same time, or let the first start of an isolate go without waiting (a refused start would have loaded a Dynamic Worker, and most new connections land on a new isolate, so real starts past the cap would have no bound).

## Cost

- Each run loads one new Dynamic Worker ($0.002 at the time of writing), also a replay run with many tool calls. `RunResult::stats['dynamicWorkers']` gives the count (1).
- A refused start (daily cap) also counts against the cap, but loads no Dynamic Worker. The runner does not retry it.
- The Durable Object requests of the replay bridge and of the daily cap are billed as Durable Object requests. The daily cap makes one request and one storage write of 2 rows (the count and the start ID) for each start, and one request for each `/health` call. The IDs of a day are deleted with its count, two days later.

## Tests

```sh
vendor/bin/pest                                   # Unit, Local, Attack (offline, with local workerd)
CODEMODE_LEDGER_WHO=me vendor/bin/pest --group=hosted   # the deployed Worker (see below)
```

| Suite | Tests | What |
|---|---|---|
| Unit | 27 | Config, URL and token checks (`unix://` refused, a missing URL or token is `InvalidArgumentException`, the `start_timeout_ms` cap), the env file, the factory, `composer.json`. |
| Local | 548 | The hosted entry and its Durable Object in a local workerd, with Durable Object storage on disk: the 175 cases on WebSocket new, WebSocket kept and replay (173 each; the 2 platform-limit cases run hosted), auth, the daily cap (exact at the cap, each start counted on `/health`, 12 concurrent starts, a burst with a slow counter, the count after a restart), the ledger rows. |
| Attack | 17 | Capability probes, X8, X9. |
| Hosted (group `hosted`) | 878 | The 175 cases on WebSocket new, WebSocket kept and replay (525); 401 on every route, the busy loop, 1 Dynamic Worker for 10 calls, the time zone, the count on `/health` (9); the 344 Intl programs. |

The hosted tests read the URL and the token of your deployed Worker from an env file: `CODEMODE_CLOUDFLARE_ENV`, default `.cache/cloudflare/runner.env` of the repository (deploy with `--env-file` set to that file). Without the file they skip. Each Dynamic Worker run costs money. The tests write each run to a ledger (`CODEMODE_LEDGER_FILE`, default `.cache/cloudflare/ledger.jsonl`) and stop at a budget (`CODEMODE_LEDGER_BUDGET`, default 3000 Dynamic Workers). `.cache/` is not in git.

## Numbers

Median / p95 (nearest rank) in ms from the test machine over the internet, n = 20 for each cell after 3 warm-up runs, 2026-12-12 10:47 UTC, `bench/timing.php` (hrtime around `run()`; the programs of `runner-workerd/bench/timing.php`; in-process fake tools):

| Program | WebSocket, new connection | WebSocket, kept | replay |
|---|---|---|---|
| `return 1;` | 80 / 107 | 22 / 50 | 259 / 318 |
| 10 tool calls | 138 / 187 | 76 / 89 | 1053 / 1369 |

n = 20 is small: the p95 is the 19th value. The time includes the network path from this machine to Cloudflare.

Replay pays one HTTPS round trip for each wave of tool calls (6 waves in the 10-call program).

## Corpus

The corpus of the project: 770 model-written programs against the reference, 2026-12-12 after the last deploy. The corpus diff tool and the corpus are not in this repository; `bench/corpus-runner.php` is the runner file for it.

| Variant | same | unsupported | limit | different |
|---|---|---|---|---|
| `websocket` (deployed Worker, new connection) | 770 | 0 | 0 | 0 |
| `replay` (deployed Worker) | 770 | 0 | 0 | 0 |
| `websocket-local`, `ws-kept-local`, `replay-local` (the hosted entry in local workerd) | 770 each | 0 | 0 | 0 |

`ws-kept` (deployed Worker, kept connection) did not run, to keep the number of Dynamic Workers low.

## Open risks

- The cap check misses its 5 ms target on new connections (median 42 ms) and on replay (median 45 ms). It meets it on a kept connection (median 0 ms).
- Real starts can pass the daily cap when other loader isolates make more than 1% of the cap in starts within 60 s (see the bound). A refused start counts.
- When all 3 tries of an add fail, its starts are counted only with the next add of the same loader isolate. If that isolate makes no other start that UTC day (it is evicted, or the day ends), they are not counted. The loader logs each such add with `console.error`; observability is off by default. A counter failure was tested in node only; it was not made to happen on workerd or Cloudflare.
- CPU after a time `limit` (about 2.5 s) is billed.
- It is not measured whether an idle kept WebSocket is billed. `keep_connection` is false by default.
- One token guards the whole Worker. Anyone with it can start runs up to the daily cap.
- The zone spans of the ICU list were found on local workerd. Cloudflare can change its tz data without a new package.
- The local test suite cannot run the 2 platform-limit cases (busy loop, memory cap); they run only on the deployed Worker.
- No load test was run on contract version 1.
