# Workflows

## Find repeated queries

1. Run `zendtop serve` in your project. Open the slow page in your browser.
2. Select the request and press `Enter`. The right pane shows the source line for the selected finding.
3. Press `3` to compare call counts and total time. Follow the most expensive group back to the caller.

Suppose a page shows 300 orders. One query loads the list and another runs for every order. That pattern is called **N+1**. Loading the related rows in one query can save hundreds of round trips.

- **N+1** marks five or more queries with the same shape from one call site within one process. Prepared statements are flagged as suspected N+1 because bound values are not inspected; check the loop before changing it.
- **DUP** marks repeated queries, including identical SQL. Check whether one result could be reused.
- **TX** marks outgoing HTTP calls that started while a PDO transaction was open. Holding a transaction open across network I/O can block concurrent writers on the same rows.
- **LOOP** marks at least three calls to the same HTTP endpoint from one line within one process. Numeric IDs in the path are grouped together.
- **SEQ** marks back-to-back outgoing HTTP calls on one request, showing total sequential time and the longest single call. Parallelizing only helps if the requests are independent.
- **SESS** points to the slowest `session_start()`. If two requests share a session, the second may wait for the first to finish. Slow storage can look the same.

The SQL view covers PDO (including first-class callables), mysqli, SQLite3 and PostgreSQL (`pg_query`, `pg_prepare`/`pg_execute`, and async `pg_send_*` dispatch timing). Queries are grouped per database driver so identical SQL on different databases never merges. Blade and Twig queries can point back to the template. HTTP capture covers `curl_exec`, `curl_multi_*` and HTTP streams opened with `file_get_contents`.

Three parallel 100 ms calls can take about 100 ms together. The HTTP summary counts overlapping time once. The waterfall shows each call separately.

## Compare two requests

Press `q` to return to the request list. Mark the original request with `b`. After changing the code, reload the same page with the same data. Select the new request and press `d`. Check the response as well as the query count and time.

For a script, save both runs. Make your change between the first and second commands.

```sh
zendtop run -o before.ztp report.php
zendtop run -o after.ztp report.php
zendtop diff before.ztp after.ztp
```

Use `zendtop diff --markdown before.ztp after.ztp` for a pull request. For automated CI budgets and regression checks, see [CI/CD](ci.md).

## Read a flamegraph

Press `2`. A wide frame took more time, including its children. Press `Enter` to zoom in and `Backspace` to zoom out. **Self** excludes time in recorded child calls.

- **Wall** includes waiting. **CPU** measures work on the PHP thread. If the gap is large, check SQL and HTTP first.
- **{gc}** shows PHP collecting cycles. Destructors appear underneath it. The GC total excludes their own recorded time.
- **{compile}** shows file compilation. Compare the first request with a repeat on a warm OPcache.

## Trace memory in a job

```sh
zendtop run artisan queue:work --once
```

Press `s` in Overview until the sort reads **Net Mem**. A positive number means the function ended with more memory in use. A negative number means it released memory. A single positive result does not establish a leak.

Press `2` then `m` for allocations. A wide frame with a small net change can mean the function used a lot of temporary memory. Press `v` in Overview to hide library functions.

## Profile a test

A test can replay an authenticated request or a form submission with fixed data.

```sh
zendtop run artisan test --filter=CheckoutControllerTest
zendtop run vendor/bin/phpunit tests/Controller/CheckoutControllerTest.php
```

Spawned PHP processes that inherit the profiler settings appear together. Their combined time can exceed wall time when they overlap.

## See an internal function

By default, untracked PHP internals count toward the caller’s self time. To see specific functions separately, name them or use a prefix such as `ob_*`.

```sh
zendtop run --internals=ob_start,ob_get_clean -- php script.php
zendtop serve --internals='ob_*'
```

For PHP-FPM, set `zendtop.internals="ob_*,preg_match"` in the server configuration.

## Open a report in a browser

```sh
zendtop html before.ztp -o before.html
```

Open the file locally. Click a frame to zoom or an entry in the waterfall to see when a query or HTTP call started. The waterfall shows the first 250 timed events. Earlier profiles without timestamps still show grouped queries.

Review reports before sharing. A `.ztp` file contains raw SQL unless `zendtop.redact_sql=1` is set. Incoming `REQUEST_URI` query strings and outgoing URL credentials/query strings are stripped at capture time. HTML exports use normalized SQL and include before/after comparison tables when exported from the Diff tab.

## Keys

| Key | Action |
| :--- | :--- |
| `1` `2` `3` `4` / `Tab` | Switch tabs (Overview, Flamegraph, SQL or I/O, Diff) |
| Arrows / `h` `j` `k` `l` | Navigate lists or flamegraph frames |
| `Enter` | Inspect request, jump to SQL, or zoom flamegraph frame |
| `Backspace` / `Esc` | Zoom out or clear filter |
| `m` | Toggle Time / Memory in Flamegraph |
| `s` | Sort by time, allocations, net memory or calls |
| `v` | Filter library functions in Overview |
| `/` | Filter by name |
| `b` `d` `c` | Mark baseline, diff, or clear list in `serve`/`watch` |
| `a` | Cycle app filter in `watch` when multiple apps are present |
| `e` | Export standalone HTML report (unique timestamped file; includes comparison on Diff tab) |
| `q` | Back or quit |

## Measure overhead

```sh
zendtop bench --runs=5 -- php report.php
```

This runs the command repeatedly with plain PHP, with the extension idle and with profiling enabled. Use a command you can safely repeat.
