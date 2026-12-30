---
name: zendtop
description: Profile slow PHP scripts, Laravel/Symfony commands, PHPUnit tests, local HTTP routes, long-lived workers, and production PHP-FPM requests with zendtop to find CPU hotspots, Zend heap allocations, GC pauses, file compiles, slow session startup, HTTP calls inside PDO/mysqli/PostgreSQL transactions, SQL (PDO, mysqli, SQLite3, PostgreSQL) suspected N+1 callsites, native phpredis loops and pipelines, cross-capture worker destructor work, and outgoing HTTP loops or sequential chains (curl, curl_multi, HTTP streams) in ~120 tokens before editing code. Use whenever a user reports slow PHP execution, high memory usage, N+1 queries, slow Redis or API calls, slow sessions, or asks for before/after performance numbers.
---

# zendtop profiling skill

Use `zendtop` to measure first instead of reading dozens of PHP files and guessing where time or memory goes.

## 1. Check availability

Find `zendtop` on `PATH` or in the project's `vendor/bin`:

```sh
if command -v zendtop >/dev/null 2>&1; then
  ZT=zendtop
elif [ -x ./vendor/bin/zendtop ]; then
  ZT=./vendor/bin/zendtop
fi
```

If neither exists, ask the user before installing, or suggest:
- Linux / macOS: `curl -fsSL https://raw.githubusercontent.com/prateekbhujel/zendtop/main/install.sh | sh` (set `ZENDTOP_AGENT_FILES=1` to also install `llms.txt` and `skills/zendtop/SKILL.md`)
- Per-project (Linux / macOS / Windows): `composer require --dev prateekbhujel/zendtop`

On a fresh install, run `$ZT run --summary -- php -r "echo PHP_VERSION, PHP_EOL;"` to fetch the extension. Then verify the path with `$ZT doctor`.

## 2. Choose the right mode

| Situation | What to run |
| :--- | :--- |
| Slow PHP script, cron, Artisan command, Symfony Console, queue worker, or PHPUnit/Pest test | `$ZT run --summary [--app-log=/tmp/job.log\|--quiet-app] [--app-only] -o /tmp/zt-before.ztp -- <php command>` |
| Pinpoint hot source lines inside large functions or profile with minimal overhead | `$ZT run --lines --summary -- <php command>` or `$ZT run --sample-only --sample-ms=2 --summary -- <php command>` |
| Isolate specific internal PHP calls (for example `ob_start`/`ob_get_clean` or `preg_*`) | `$ZT run --summary --internals=ob_*,preg_match -- <php command>` |
| Local HTTP route (agent non-interactive shell) | `$ZT request --summary [-H "Accept: application/json"] [-b "sid=..."] [-o /tmp/route.ztp] /orders [router.php]` (see Section 4) |
| User wants to browse their own web app interactively | Tell the user to run `zendtop serve` (or `zendtop serve --web` for the optional loopback browser view) in their terminal |
| Saved `.ztp` file from a server or teammate | `$ZT view --summary [--tab=overview\|sql\|flame] [--app-only] [--json] <file.ztp>` |
| Verify a fix with exact numbers | Capture `/tmp/zt-after.ztp`, then run `$ZT diff --markdown /tmp/zt-before.ztp /tmp/zt-after.ztp` (or `--json`) |
| Classify empirical SQL/HTTP/Redis/call/RAM scaling across sizes | `$ZT scale 10=n10.ztp 50=n50.ztp 200=n200.ztp --json --no-quadratic` |
| Prove or rule out long-lived worker memory leaks across GC runs | `$ZT leaks <worker-dir> --json --fail-on-leak` |
| Gate CI builds on N+1s, full table scans, or SQL/HTTP/RAM budgets | `$ZT check [base.ztp] pr.ztp` (reads `zendtop.json`) or `--no-n1 --no-full-scans --max-sql=30 --max-mem=64M [--exclude-file=harness.php] [--only-under=app] [--markdown\|--json] [--verbose]` |
| Production VPS / PHP-FPM request | Configure `zendtop.output_dir` with `zendtop.trigger=<secret>` (or bounded `sample_rate`/`min_wall_ms`/`max_nodes`/`max_files`) and inspect via `$ZT view --summary` or `zendtop watch` (see Section 5) |

## 3. Standard fix-and-verify loop (low token budget)

1. Capture a baseline profile with `--summary`:
   ```sh
   $ZT run --summary -o /tmp/zt-before.ztp -- php artisan test --filter=OrderControllerTest
   ```
   `--summary` (and piped non-TTY runs) prints a compact ~8-12 line summary (~120 tokens): wall, exec (wall minus compile), and CPU time, peak RAM, GC pauses, file compiles, SQL/HTTP/Redis counts, dropped-event warnings, `Internals:` mode, top findings (`[N+1 ]`, `[SUBQ]`, `[SCAN]`, `[SORT]`, `[SLOW]`, `[DUP ]`, `[XDUP]`, `[LOOP]`, `[SEQ ]`, `[PIPE]`, `[MLTI]`, `[FAIL]`, `[WAIT]`, `[TX  ]`, `[SESS]`, automatic read-only SQL `EXPLAIN` plans, and worker destructor attribution), top `[HOT ]` functions with exact `file:line`, and the saved `Profile:` path when `-o` is used. Pass `--no-explain` to disable automatic SQL query plan capture, or `--redis-streams` (`zendtop.redis_streams=1`) to opt into Redis Streams consumer group profiling (`XREADGROUP`, `XPENDING`, `XACK`). Full detail stays in the saved `.ztp` file.
2. Read only the files and line ranges cited by the hotspots, SQL, and HTTP findings. Avoid scanning unrelated directories.
3. If you need full query lists, `EXPLAIN` trees, or structured JSON without writing a custom parser, use `$ZT view --tab=sql <file.ztp>`, `$ZT view --tab=flame --app-only <file.ztp>`, or `--json` (`view`, `check`, `diff`). If you filter a raw `.ztp` file directly with `php -r`, the exact JSON schema keys are:
   - `meta`: `wall_ns`, `cpu_ns`, `peak_mem_bytes`, `total_calls`, `total_sql`, `total_http`, `total_redis`, `gc_runs`, `gc_ns`, `compile_count`, `compile_ns`, `nodes_dropped`, `sql_dropped`, `http_dropped`, `redis_dropped`
   - `funcs[]`: `id`, `name`, `file`, `line`, `internal`, `calls`, `self_ns`, `incl_ns`, `self_alloc`, `incl_alloc`, `self_net_alloc`, `incl_net_alloc`
   - `sql[]`: `sql`, `ns`, `alloc`, `caller`, `file`, `line`, `start_ns`, `driver`, `async`, `node`, `process`, `dtor_call`, `plan` (int index into `sql_plans`)
   - `sql_plans[]`: raw DB `EXPLAIN` payload (`{driver, steps}` for SQLite or `{driver, json}` for MySQL/PostgreSQL), indexed by `sql[].plan`
   - `http[]`: `url`, `ns`, `start_ns`, `alloc`, `caller`, `file`, `line`, `node`, `status`, `method`, `in_pdo_tx`, `tx_driver`, `process`
   - `redis[]`: `cmd`, `ns`, `start_ns`, `alloc`, `caller`, `file`, `line`, `node`, `mode`, `cmds`, `keys`, `failed`, `timed_out`, `process`, `dtor_call`

   Example memory-sorted one-liner:
   ```sh
   php -r '
     $d = json_decode(file_get_contents("/tmp/zt-before.ztp"), true);
     usort($d["funcs"], fn($a, $b) => $b["incl_alloc"] <=> $a["incl_alloc"]);
     foreach (array_slice($d["funcs"], 0, 10) as $f) {
       printf("%8.1f KB  %6dx  %s (%s:%d)\n", $f["incl_alloc"]/1024, $f["calls"], $f["name"], basename($f["file"]), $f["line"]);
     }
   '
   ```
4. Apply the minimal root-cause fix.
5. Re-run the exact same command and capture `/tmp/zt-after.ztp`:
   ```sh
   $ZT run --summary -o /tmp/zt-after.ztp -- php artisan test --filter=OrderControllerTest
   ```
6. Print the exact delta and include it in your reply or PR description:
   ```sh
   $ZT diff --markdown /tmp/zt-before.ztp /tmp/zt-after.ztp
   ```
7. Clean up temporary files:
   ```sh
   rm -f /tmp/zt-before.ztp /tmp/zt-after.ztp
   ```

## 4. Profiling a local HTTP route non-interactively

Do not run `zendtop serve` in a non-TTY agent shell because it opens a persistent interactive TUI. Use `zendtop request` instead:

```sh
$ZT request --summary -o /tmp/zt-route.ztp /orders
```

Pass `--docroot=public`, `--router=router.php`, `-X POST`, `-H "Accept: application/json"`, `-b "session=..."`, `-d '{"id":1}'`, or `--json` when needed. `zendtop request` starts an ephemeral local PHP server on a free loopback port, sends one request, captures the `.ztp` profile, and stops the server automatically.

When profiling via a PHP harness script under `$ZT run` (for example booting Laravel's HTTP kernel and logging in a user before dispatching a route), exclude harness setup queries in `$ZT check` with `--exclude-file=hit_route.php` or `--only-under=app`.

## 5. Production VPS safety rules

- Never enable `zendtop.output_dir` on production PHP-FPM without either `zendtop.trigger=<random-secret>` or explicit sampling and disk bounds (`zendtop.sample_rate`, `zendtop.min_wall_ms`, `zendtop.max_nodes`, `zendtop.max_files`). Enable `zendtop.redact_sql=1` in production to strip SQL string/number literals and comments at capture time. Incoming `REQUEST_URI` query strings and outgoing URL credentials/query parameters are stripped automatically. All `zendtop.*` INI directives are `PHP_INI_SYSTEM`.
- Store `zendtop.output_dir` outside the public web root (for example `/var/lib/zendtop`, `chmod 750`, owned by the PHP-FPM user).
- Trigger a specific request via header (`curl -H "X-ZendTop: <secret>" https://...`) or cookie (`Cookie: zendtop=<secret>`). Untriggered and unsampled requests return `{NULL, NULL}` from `zend_observer` and write nothing to disk. When both `zendtop.trigger` and `zendtop.sample_rate` are set, a request must match both.
- For multi-app servers, set `zendtop.app=<name>` per PHP-FPM pool (or configure `"apps"` in `zendtop.json`) and tell the user they can run `zendtop watch` or `zendtop watch api=/dir1 billing=/dir2` (pressing `a` to filter by app).
- For sequential workers, set `zendtop.worker=1` and `zendtop.output_dir`. Always run the job. If `zendtop_start($label)` returned true, call `zendtop_stop()` in `finally`. The HTTP trigger is ignored in worker mode.
- Never commit `.ztp` files to Git; they contain file paths, request URIs, and SQL query strings.

## 6. CI/CD performance gates (`zendtop check`)

Use `zendtop check` to fail CI builds on performance budgets or baseline regressions across GitHub Actions, GitLab CI, Gitea Actions, Jenkins, or local pre-merge checks:

```sh
# Single-profile budget
$ZT run --summary -o /tmp/pr.ztp -- vendor/bin/phpunit tests/Feature/OrdersTest.php
$ZT check /tmp/pr.ztp --no-n1 --no-full-scans --no-http-loops --max-sql=30 --max-http=5 --max-mem=64M

# Baseline comparison (default branch vs PR) with Markdown report
$ZT check /tmp/main.ztp /tmp/pr.ztp --no-new-n1 --no-full-scans --max-sql-delta=0 --max-http-delta=0 --max-mem-delta=5M --markdown
```

- Exit codes: `0` when all checks pass, `1` when a budget/delta check fails or required capture data is incomplete (dropped events, sampled worker peak memory, mixed `sample_only` child captures, or opaque `LIKE`/`GLOB` parameters under `--no-full-scans`), `2` on invalid flags, missing rules, or an empty/unreadable profile.
- `--no-new-n1` and `--no-new-http-loops` match normalized loop identities (driver, SQL/URL, caller, file) rather than raw counts.
- Prefer repeatable counts (SQL query count, suspected N+1 count, HTTP call count, HTTP loops) over tight wall-time limits on shared CI runners. Peak memory depends on PHP version/allocator and is sampled at call boundaries in worker mode.

## 7. Hard rules

- Never `cat` or `read_file` a raw `.ztp` JSON file into agent context.
- Always pass `--summary` to `run` and `view`, or `--markdown` to `diff` and `check`, inside agent shells.
- Never fabricate before/after numbers; always run `zendtop diff --markdown` on real captures.
- Check for dropped events (`nodes_dropped`, `sql_dropped`, `http_dropped`, `redis_dropped`) before treating a profile as complete.
- Remember that unobserved internal PHP functions roll their time and allocations into their PHP caller's `self_ns` / `self_alloc` (`meta.unobserved_internals_attribution: "caller_self"`). Use `--internals=<csv>` to measure specific internals separately without `--all-internals` overhead. When two runs traced different internals, `zendtop diff` prints `n/a` for the call-count delta instead of a misleading percentage.
