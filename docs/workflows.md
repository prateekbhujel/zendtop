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
| DUP | Repeated SQL. Can the caller reuse one result? |
| TX | An HTTP call started inside a PDO, mysqli, or PostgreSQL transaction. Can it wait until after commit? |
| LOOP | Three or more calls to one HTTP endpoint (or five or more direct Redis calls) from one line in a process. Numeric URL path IDs count together. |
| RDS | Direct Redis loops, failed or discarded `MULTI`/`PIPELINE` batches, or slow Redis calls. Keys and values are never recorded. |
| SEQ | Back-to-back HTTP calls. Check for dependencies before parallelizing. |
| SESS | The slowest `session_start()`. A shared session lock or slow storage can cause a delay. |

zendtop groups SQL by database driver. It covers PDO (including first-class callables), mysqli, SQLite3 and PostgreSQL. Blade and Twig queries can point back to the template. Timings for `pg_send_query`, `pg_send_query_params`, `pg_send_prepare` and `pg_send_execute` cover dispatch only.

For `curl_exec`, `curl_multi_*` and HTTP/HTTPS stream calls (`file_get_contents`, `fopen`, `readfile`, `file`, `copy`, `get_headers`), the summary counts overlapping time once per process. Three parallel 100 ms calls can take about 100 ms together.

For `phpredis` (`Redis` and `RedisCluster`), zendtop distinguishes direct commands, multi-key operations (`MGET`, `MSET`, `DEL`, `UNLINK`, `EXISTS`), `pipeline()`, `multi(Redis::PIPELINE)`, `multi()`/`exec()`, `discard()`, and failed batches without capturing keys, values, or credentials.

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

In Overview, press `s` until **Net Mem** appears. Positive means memory grew. Negative means it shrank. Check several jobs before calling it a leak.

Press `2` then `m` for allocations. A wide frame with little net change suggests temporary allocations.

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

```sh
zendtop html before.ztp -o before.html
```

Click a frame to zoom. Expand a waterfall row to see its start time. The waterfall shows the first 250 timed events. Untimed queries still appear in groups.

Check identifiers, URL paths and file paths before sharing HTML. Profiles contain raw SQL by default. See [production settings](production.md) for `zendtop.redact_sql`.

## Keys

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
| `e` | Export a timestamped HTML file, including the comparison if open |
| `q` | Back or quit |

## Measure overhead

```sh
zendtop bench -- php report.php
```

Use a repeatable command. After one warmup, `bench` reports median wall time for five runs each with ordinary PHP, the idle extension and active profiling. Add `--runs=9` before `--` for more samples.
