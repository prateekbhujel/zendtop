# Workflows

With Composer, replace `zendtop` with `./vendor/bin/zendtop`. From v0.3.0, run `zendtop` on its own to open the menu.

## Find repeated queries

One query loads 300 orders. Fetching each customer separately adds 300 more queries. That's **N+1**.

1. Run `zendtop serve` and open the page in your browser.
2. Select the request and press `Enter`. Look for **N+1** in Overview.
3. Press `Enter` on a finding to see the query and caller. Press `3` for all SQL and HTTP calls.

Try fetching all customers together. Check that the page still shows the right names.

| Finding | What to check |
| --- | --- |
| N+1 | Five or more queries with varying values or placeholders from one line in one process. Check the loop. Bound values are hidden. |
| SUBQ / SCAN / SORT | Unreleased on `main`: automatic database `EXPLAIN` query plan analysis (SQLite, MySQL, PostgreSQL) catches correlated subqueries, subquery full scans, unindexed full table scans, temporary automatic indexes, and filesorts automatically on `run`, `serve`, and `scale` (pass `--no-explain` to opt out). Only read-only `SELECT`/`WITH` queries are explained, literals are scrubbed before writing, and open transactions or unbuffered cursors are deferred safely. |
| DUP | Repeated SQL. Can the caller reuse one result? |
| TX | An HTTP call started inside an open PDO transaction (unreleased on `main`: also `mysqli` and `ext-pgsql`). Can it wait until after commit? |
| LOOP | Three or more calls to one HTTP endpoint (unreleased on `main`: or five or more direct Redis calls) from one line in a process. Numeric URL path IDs count together. |
| RDS | Unreleased on `main`: direct Redis loops, failed or discarded `MULTI`/`PIPELINE` batches, or slow Redis calls. Keys and values are never recorded. |
| SEQ | Back-to-back HTTP calls. Check for dependencies before parallelizing. |
| SESS | The slowest `session_start()`. A shared session lock or slow storage can cause a delay. |

zendtop groups SQL by database driver. It covers PDO (including first-class callables), mysqli, SQLite3 and PostgreSQL. The terminal can trace Blade and Twig queries back to the template. Browser reports use the captured filename. Timings for `pg_send_query`, `pg_send_query_params`, `pg_send_execute`, and (unreleased on `main`) `pg_send_prepare` cover dispatch only.

For `curl_exec`, `curl_multi_*`, `file_get_contents`, and (unreleased on `main`) HTTP/HTTPS stream functions (`fopen`, `readfile`, `file`, `copy`, `get_headers`), the summary counts overlapping time once per process. Three parallel 100 ms calls can take about 100 ms together.

Unreleased on `main`: for `phpredis` (`Redis` and `RedisCluster`), zendtop distinguishes direct commands, multi-key operations (`MGET`, `MSET`, `DEL`, `UNLINK`, `EXISTS`), `pipeline()`, `multi(Redis::PIPELINE)`, `multi()`/`exec()`, `discard()`, and failed batches without capturing keys, values, or credentials.

![Overview highlighting an HTTP call inside a PDO transaction with source line](../demo/screen-6-tx-overview.png)

## Compare two requests

Press `q` for the request list. Mark the original request with `b`. Change the code, reload the same page with the same data, then press `d` on the new request.

For a script, edit the code between the two runs.

```sh
zendtop run -o before.ztp report.php
zendtop run -o after.ztp report.php
zendtop diff before.ztp after.ztp
```

Check **Changed calls** in diffs. If `INSERT audit_log` dropped from 6 to 0, verify the audit records. Diffs also surface shifts between direct Redis commands, pipelines, `MULTI/EXEC`, and multi-key operations, HTTP calls inside database transactions, and worker destructor SQL attributed to an earlier capture. The diff counts calls, so it cannot tell how many rows changed.

![Diff showing dropped audit_log inserts and an HTTP call inside a PDO transaction](../demo/screen-5-tx-diff.png)

Add `--markdown` for a pull request. See [CI checks](ci.md) to catch regressions automatically.

## Read a flamegraph

Press `2`. Wider frames took longer, including time in child calls. **Self** excludes recorded children. Use `Enter` to zoom in and `Backspace` to zoom out.

- **Wall** includes waiting. **CPU** measures work on the PHP thread. If the gap is large, check SQL and HTTP first.
- **{gc}** shows PHP collecting cycles. Destructors appear underneath it. The GC total excludes their recorded time.
- **{compile}** shows file compilation. Compare the first request with a repeat on a warm OPcache.

## Trace memory in a job

Run one Laravel job on a local test queue.

```sh
zendtop run artisan queue:work --once
```

In Overview, press `s` until **Net Mem** appears. A positive number means the PHP heap grew during a call. A negative number means the call freed more than it allocated.

A method that returns a 1 MB string can show `+1 MB` even if the caller frees it immediately. To check retention, compare heap usage at the end of several identical jobs.

Press `2` then `m` for allocations. A wide frame with small net change points to short-lived allocations that were already freed.

## Profile a test

Replay a login or form submission with fixed data. Choose Laravel or PHPUnit.

```sh
zendtop run artisan test --filter=OrdersTest
zendtop run vendor/bin/phpunit tests/Feature/OrdersTest.php
```

Child PHP processes inherit the profile settings by default. If they overlap, their combined time can exceed wall time.

## See an internal function

Untracked PHP internals count toward the caller's self time. To see them separately, name the functions or use a prefix.

```sh
zendtop run --internals=ob_start,ob_get_clean report.php
zendtop serve --internals='ob_*'
```

For PHP-FPM, set `zendtop.internals="ob_*,preg_match"` in the server configuration.

## Open a report in a browser

Save a single HTML file and open it offline.

```sh
zendtop html before.ztp -o before.html
```

### Compare live requests

**Unreleased.** The live viewer and Classes view are available in this development checkout. From the repository root with PDO SQLite enabled, run the demo.

```sh
php bin/zendtop serve --web examples/demo_web.php
```

1. Open the viewer address printed by zendtop, usually `http://127.0.0.1:8001`. **Open app** takes you to the other port.
2. Visit `/orders` in the app. In the viewer, select **GET /orders** and click **Pin as baseline**.
3. Visit `/orders-fast`, select it and click **Compare with baseline**. Both pages render 300 orders. SQL drops from 607 queries to 9.

Already running `serve` or `watch`? Press `w` in the request list. The viewer listens on `127.0.0.1` until you quit zendtop. Use `--web=9001` to choose a different viewer port.

The list shows the latest 200 captures across all apps. **Pause** stops list updates while profiling continues. Pins live in the viewer process, so replacing or deleting the original file leaves the baseline available. The viewer keeps up to eight pins across tabs.

### Read the report

- Select a finding or a file in **I/O** to jump to the PHP caller. If zendtop cannot identify a single frame, the zoom stays put. Click a query's plan summary in **I/O** to expand the database execution plan without leaving the table.
- Search by function or filename. **Jump** reaches calls too narrow to draw. In the search box, `Enter` moves forward and `Shift+Enter` moves back. On a frame, use the arrows, `Enter` to zoom and `Esc` to zoom out.
- Expand a row in **Classes** to see its methods. Self time excludes child calls. Net memory adds the signed changes from those calls. The file link opens the call site with the most self time.
- **Waterfall** shows the first 250 timed events. Expand a row for its start time. Untimed calls still appear in **I/O**.

Review URL paths, filenames, labels and SQL identifiers before sharing HTML. Keep raw `.ztp` files private. See [production settings](production.md) for `zendtop.redact_sql`.

## Terminal keys

| Key | Action |
| --- | --- |
| `1` `2` `3` `4` / `Tab` | Switch between Overview, Flame, SQL or I/O, and Diff when comparing |
| Arrows / `h` `j` `k` `l` | Navigate lists or flamegraph frames |
| `Enter` | Inspect a request, follow a finding or zoom in |
| `Backspace` | Zoom out one level |
| `Esc` | Clear a filter or reset zoom |
| `m` | Toggle time and memory in Flame |
| `s` | Sort by time, allocations, net memory or calls |
| `v` | Hide or show library functions in Overview |
| `/` | Filter by name |
| `b` `d` `c` | Mark baseline, compare or clear the request list |
| `a` | Cycle app filters in `watch` |
| `w` | Open the local viewer in `serve` or `watch` (unreleased) |
| `e` | Export a timestamped HTML file, including the comparison if open |
| `q` | Back or quit |

## Measure overhead

```sh
zendtop bench -- php report.php
```

Use a repeatable command. After one warmup, `bench` reports median wall time for five runs each with ordinary PHP, the idle extension and active profiling. Add `--runs=9` before `--` for more samples.
