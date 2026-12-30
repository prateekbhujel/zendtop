# Workflows

With Composer, replace `zendtop` with `vendor/bin/zendtop`. Run `zendtop` with no arguments in a terminal to open the interactive launcher menu.

## Catch bad SQL plans before production (`EXPLAIN`)

A query that runs in 15 microseconds on 50 local rows can take down production at 5 million rows. For example, Laravel's `Order::withCount('items')` compiles into a correlated subquery that scans `order_items` for every row in `orders`, and `WHERE LOWER(email) = ?` defeats an index on `email`.

`zendtop run`, `serve`, and `scale` run read-only database `EXPLAIN` automatically (SQLite, MySQL, PostgreSQL) with zero extra flags. Pass `--no-explain` to turn it off.

- Only read-only `SELECT` and `WITH` queries are explained (`EXPLAIN ANALYZE` is never run).
- When a parameter array contains an object, Zendtop records the query but skips running another statement that could call the object's `__toString()` again.
- Open transactions, unbuffered cursors, and async queries are deferred safely, literals in plan conditions are scrubbed before writing, and `EXPLAIN` time is subtracted from profile wall time.
- In `--summary`, TUI Overview/SQL, and Web UI Findings, look for `SUBQ`, `SCAN`, or `SORT` badges, inspect the indented database execution plan, and jump straight to the PHP caller line.

## Find repeated queries and I/O loops

One query loads 300 orders. Fetching each customer separately adds 300 more queries. That is **N+1**.

1. Run `zendtop serve --web` and load the page in your browser.
2. Open the request in the browser UI or terminal and check **Findings** / **Overview**.
3. Click a finding (or press `Enter` in the terminal) to inspect the query and jump to the PHP caller line. Press `3` in the terminal for all SQL, Redis, and HTTP calls.

| Finding | What it means and what to check |
| --- | --- |
| SUBQ | Correlated subquery or subquery full table scan from database `EXPLAIN`. Rewrite as a `JOIN` or pre-aggregated CTE and index the join columns. |
| SCAN | Unindexed full table scan, full index scan, or automatic temporary index from `EXPLAIN`. Add an index or remove functions wrapping indexed columns (`LOWER(col)`). |
| SORT | Filesort or temporary B-tree for `ORDER BY` / `GROUP BY`. Check composite index order. |
| N+1 | Five or more queries with varying values or placeholders from one line in one process. Batch with `IN (...)` or eager loading (`with()`). |
| DUP | Identical SQL repeated without writes in between. Can the caller reuse one result? |
| XDUP | The same read appeared at multiple source locations in one process. Check whether each caller needs it. Zendtop skips redacted SQL and statements with placeholders. |
| TX | An HTTP call started inside an open PDO, `mysqli`, or `ext-pgsql` transaction. Move external network calls outside the transaction so database locks are not held waiting on HTTP. |
| LOOP | Three or more calls to one HTTP endpoint, or five or more direct Redis calls, from one line in a process. Numeric URL path IDs group together. |
| RDS | Direct Redis loops, failed or discarded `MULTI`/`PIPELINE` batches, or slow Redis calls. Keys and values are never recorded. |
| SEQ | Back-to-back sequential outgoing HTTP calls. Check whether they are independent and can run concurrently. |
| SESS | Slow `session_start()`. Often caused by session lock contention across parallel requests. |

`zendtop` tracks PDO (including first-class callables), `mysqli`, `SQLite3`, and PostgreSQL (`pg_query*`, `pg_prepare`, `pg_execute`, `pg_send_*`, where async `pg_send_*` timings cover dispatch only). The terminal resolves compiled Blade and Twig templates back to the original template line.

For `curl_exec`, `curl_multi_*`, `file_get_contents`, and HTTP/HTTPS stream functions (`fopen`, `readfile`, `file`, `copy`, `get_headers`), overlapping concurrent calls count elapsed wall time once per process.

For `phpredis` (`Redis` and `RedisCluster`), `zendtop` separates direct commands, multi-key operations (`MGET`, `MSET`, `DEL`, `UNLINK`, `EXISTS`), `pipeline()`, `multi(Redis::PIPELINE)`, `multi()`/`exec()`, `discard()`, and failed batches without capturing keys, values, or credentials. Pass `--redis-streams` (or set `zendtop.redis_streams=1`) to also profile Redis Streams consumer group commands (`XREADGROUP`, `XPENDING`, `XACK`) and distinguish blocking read timeouts (`[WAIT]` / `[TIMEOUT]`) from failed reads (`[FAIL]`) without recording stream keys, group names, or message payloads.

![Overview highlighting an HTTP call inside a PDO transaction with source line](../demo/screen-6-tx-overview.png)

## Compare two requests or runs

In `serve` or `watch`, mark the original request with `b` (or click **Pin as baseline** in the browser UI). Edit the code, reload the same route with comparable data, and press `d` (or click **Compare with baseline**) on the new request.

For CLI scripts or tests:

```sh
zendtop run -o before.ztp report.php
zendtop run -o after.ztp report.php
zendtop diff before.ztp after.ztp
```

Compare **Wall** (elapsed time), **Compile** (PHP file compilation) and **Exec** (Wall minus Compile, including I/O). For example, if Wall drops from 120 ms to 50 ms and Compile drops from 80 ms to 10 ms, Exec stays at 40 ms. Zendtop omits the Exec comparison when compile timing is missing, call nodes were dropped or a capture combines processes whose compile times may overlap.

For a warm comparison, run the same read-only workload once before measuring each version. A new CLI process still has startup costs. To measure a warm worker, profile a later job in that worker. Zendtop runs your command once, so you control any repeat that could change data.

Check **Changed calls** in diffs. If `INSERT audit_log` dropped from 6 to 0 after a refactor, verify you did not silently bypass model observers or audit writes. Diffs also surface SQL plan issue changes (`SUBQ`/`SCAN`), Redis direct-vs-batch shifts, HTTP calls inside database transactions, and worker destructor SQL attributed to earlier captures.

![Diff showing dropped audit_log inserts and an HTTP call inside a PDO transaction](../demo/screen-5-tx-diff.png)

Add `--markdown` for pull request comments. See [CI/CD checks](ci.md) to enforce these rules automatically.

## Prove scaling behavior (`zendtop scale`)

A single profile only shows one dataset size. To prove whether SQL, HTTP, Redis, PHP calls, or memory stay constant (`O(1)`), grow linearly (`O(N)`), or blow up quadratically (`O(N^2)`), capture three input sizes and compare them:

```sh
zendtop run -o n10.ztp  -- php report.php --count=10
zendtop run -o n50.ztp  -- php report.php --count=50
zendtop run -o n200.ztp -- php report.php --count=200
zendtop scale 10=n10.ztp 50=n50.ztp 200=n200.ztp --no-quadratic
```

`zendtop scale` classifies each metric (`O(1)`, `O(N)`, `O(N^2)`, `> O(N^2)`), projects counts at `N=10,000`, and highlights the exact SQL call sites and PHP functions growing with `N`. Pass `--json` for scripts or `--max-sql-order=constant` to fail CI if query counts scale with input size.

## Prove long-lived worker memory leaks (`zendtop leaks`)

A single job showing `+1 MB` on a method does **not** prove a leak: the caller may free that string right after the call, or PHP may hold cyclic garbage until the next GC cycle.

To prove or rule out a real leak in Octane, RoadRunner, FrankenPHP, or Symfony Messenger workers, capture several sequential jobs in worker mode (`zendtop.worker=1`) and run:

```sh
zendtop leaks /var/lib/zendtop --fail-on-leak
```

`zendtop leaks` groups captures by worker PID, skips Job #1 cold-boot warmup, tracks real PHP `gc_collect_cycles()` boundaries, and classifies each worker as:

- `proven_leak`: heap and/or live class instances grew strictly across PHP GC runs (or with zero added GC roots).
- `likely_leak`: monotonic growth across 3+ jobs with no GC run observed yet.
- `gc_collected`: cyclic garbage that PHP reclaimed when GC ran.
- `warmup_only` / `stable`: one-time boot warmup or flat heap.

Add `--json` for CI or automation.

## Pinpoint hot lines inside large functions (`--lines` & `--sample-only`)

Function-level tracing tells you `ReportService::build()` took 400 ms, but not which line inside a 150-line method did the work. Pass `--lines` to add signal-free 1 ms `vm_interrupt` line sampling:

```sh
zendtop run --lines --summary report.php
```

For continuous low-overhead profiling without per-call observer hooks (compatible with OPcache JIT, ZTS, and `pcntl`), use `--sample-only`:

```sh
zendtop run --sample-only --sample-ms=2 --summary report.php
```

Hot lines appear as `[LINE]` rows in `--summary`, highlighted inside TUI Overview, and in the **Lines** tab in HTML and browser reports.

## Read a flamegraph

Press `2` in the terminal or open the **Flamegraph** tab in the browser UI. Wider frames took longer, including child calls. **Self** excludes recorded children. Use `Enter` to zoom in and `Backspace` (or `Esc` in the browser) to zoom out.

- **Wall** includes waiting. **CPU** measures work on the PHP thread. A large gap points to SQL, Redis, HTTP, or sleeps.
- **{gc}** shows PHP cycle collection. Destructors appear underneath `{gc}` and are excluded from the GC total.
- **{compile}** shows PHP file compilation. Compare a cold request against a warm OPcache repeat.

## Profile a test or trace specific PHP internals

```sh
zendtop run --summary -- php artisan test --filter=OrdersTest
zendtop run --summary -- vendor/bin/phpunit tests/Feature/OrdersTest.php
zendtop request --summary -o route.ztp -H "Accept: application/json" /api/orders
```

`zendtop request` profiles one local HTTP route without opening the interactive TUI (starting an ephemeral `php -S` on a free port, forwarding method/headers/cookies/body, saving `-o`, and cleaning up automatically). When profiling through a PHP bootstrap harness under `zendtop run`, use `zendtop check --exclude-file=hit_route.php` or `--only-under=app` so setup queries do not pollute route budgets.

Child PHP processes inherit profiling settings automatically and merge into one profile. Untracked internal PHP functions roll into their caller's self time; pass `--internals=ob_*,preg_match` to isolate specific internals without `--all-internals` overhead.

With `pcntl_fork()`, each child records only work done after the fork. Use `zendtop run` to merge those captures or set `zendtop.output_dir` to keep separate files. A fixed `zendtop.output` filename belongs to the parent.

## Local browser UI and offline HTML reports

Export a standalone HTML report you can share or attach to a CI artifact:

```sh
zendtop html before.ztp -o before.html
```

Or run the live local browser UI alongside `serve` or `watch` (listens on `127.0.0.1` only; use `--web=9001` to pick a port, or press `w` inside the terminal request list):

```sh
zendtop serve --web
```

- **Findings:** prioritized `SUBQ`/`SCAN`/`N+1`/`TX`/`RET` cards with exact PHP call paths and one-click **Show in flamegraph**.
- **I/O:** click any query's plan summary to expand its database `EXPLAIN` tree inline, or click its file location to jump directly to the PHP caller frame.
- **Search:** search any function or filename across the full call tree; **Jump** reaches frames too narrow to draw (`Enter` next, `Shift+Enter` previous).
- **Classes:** groups self time and signed net memory by full class name; expand a class to inspect every method and call site.
- **Lines & Waterfall:** inspect 1 ms sampled hot lines and the first 250 timed I/O events.
- **Pins:** baselines live in the viewer process (up to 8 pins), so replacing or deleting the original `.ztp` file leaves pinned comparisons intact.

Review URL paths, filenames, and SQL identifiers before sharing HTML exports. Keep raw `.ztp` files private. See [production settings](production.md) for `zendtop.redact_sql`.

## Terminal keys

| Key | Action |
| --- | --- |
| `1` `2` `3` `4` / `Tab` | Switch between Overview, Flame, SQL/I/O, and Diff when comparing |
| Arrows / `h` `j` `k` `l` | Navigate lists or flamegraph frames |
| `Enter` | Inspect a request, follow a finding, or zoom in |
| `Backspace` | Zoom out one level |
| `Esc` | Clear a filter or reset zoom |
| `m` | Toggle time and memory in Flame |
| `s` | Sort by time, allocations, net memory, or calls |
| `v` | Hide or show library (`vendor/`) functions in Overview |
| `/` | Filter by name |
| `b` `d` `c` | Mark baseline, compare, or clear the request list |
| `a` | Cycle app filters in `watch` |
| `w` | Open the local browser viewer in `serve` or `watch` |
| `e` | Export a timestamped HTML file, including the active comparison |
| `q` | Back or quit |

## Measure profiler overhead

```sh
zendtop bench -- php report.php
```

After one warmup, `bench` reports median wall time across five runs each for stock PHP, the idle extension, and active profiling. Pass `--runs=9` before `--` for more samples.
