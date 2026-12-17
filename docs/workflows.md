# Real-world workflows

Practical recipes for finding slow code, N+1 SQL queries, and memory spikes in real PHP applications.

## 1. Find an N+1 query on a slow web page

Suppose `/orders` in a Laravel, Symfony, or WordPress app feels slow in development.

1. Start `zendtop serve` inside the project root:
   ```sh
   cd /path/to/app
   zendtop serve
   ```
2. Open `http://127.0.0.1:8000/orders` in your browser.
3. Look at the Live Requests table. Rows with repeated queries show a red `N+1 (N)` badge and the total SQL count.
4. Highlight `/orders` and press `Enter`.
5. In Overview (`1`), the top-left Diagnostics panel ranks `N+1`, `MEM`, and `CPU` issues first. Highlight the `N+1` finding and look at the right-hand Inspector to see the exact PHP source line triggering the loop.
6. Press `Enter` on that finding to open the SQL view (`3`). It groups repeated queries by normalized SQL and shows the count, total SQL time, and PHP callsite (`file:line`).
7. Press `q` to return to Live Requests, then press `b` on the slow `/orders` row to mark it as your baseline.
8. Fix the query in your code (for example add eager loading with `->with('items')` or replace the loop with a single `WHERE id IN (...)` query).
9. Reload `/orders` in your browser.
10. Highlight the new `/orders` row and press `d` to compare before vs after live in the Diff tab (`4`).

## 2. Track down a memory spike or OOM in a queue worker or cron job

Memory limits usually blow up inside background jobs, imports, or exports.

1. Profile one job execution:
   ```sh
   # Laravel
   zendtop run -- php artisan queue:work --once

   # Symfony
   zendtop run -- php bin/console messenger:consume async --limit=1

   # Plain PHP cron script
   zendtop run -- php scripts/export-invoices.php
   ```
2. In Overview (`1`), press `v` to hide `vendor/` frames so your own application code stands out.
3. Press `s` until Top Functions sorts by `Incl Mem` or `Self Mem`.
4. Press `2` to open the Flamegraph, then press `m` to switch the flamegraph width from wall time to Zend heap allocation bytes.
5. Navigate wide frames with arrow keys and press `Enter` to zoom into the caller allocating the most memory. The Inspector panel shows the exact function definition and callsite.

## 3. Profile an HTTP controller using PHPUnit or Pest

When a route needs authentication headers, seeded database state, or specific POST payloads, running the existing feature test is often faster than clicking through a browser.

```sh
# Laravel
zendtop run -- php artisan test --filter=CheckoutControllerTest

# Symfony / PHPUnit
zendtop run -- vendor/bin/phpunit tests/Controller/CheckoutControllerTest.php
```

Inside Overview (`1`), press `v` to hide PHPUnit and framework frames under `vendor/` so you see only your controller, services, and SQL queries.

## 4. Prove a performance fix in a pull request

Capture a profile before and after your change:

```sh
zendtop run -o before.ztp -- php scripts/generate-report.php
# apply your fix
zendtop run -o after.ztp -- php scripts/generate-report.php
```

Inspect the diff in your terminal:

```sh
zendtop diff before.ztp after.ztp
```

Generate a Markdown table to paste straight into your GitHub PR description:

```sh
zendtop diff --markdown before.ztp after.ztp
```

Example output:

```markdown
| Metric | Before | After | Delta |
| :--- | ---: | ---: | ---: |
| Wall Time | 28.34ms | 3.80ms | **-86.6% (7.47x faster)** |
| Peak Memory | 8.02 MB | 1.44 MB | **-82.0%** |
| Function Calls | 7,215 | 919 | **-87.3%** |
| SQL Queries | 607 | 9 | **-98.5%** |
| SQL Time | 10.75ms | 1.21ms | **-88.7%** |
| N+1 Patterns | 2 | 0 | **-2** |
```

Teammates can open an exported flamegraph in their browser without installing `zendtop`.

```sh
zendtop html before.ztp -o before.html
```

Review the HTML before sharing it. The export omits raw SQL samples, but normalized SQL can contain quoted values and comments. Request URLs can include query parameters.

## 5. Measure profiler overhead on your workload

Before deploying `zendtop.so` to a staging or production server, benchmark raw PHP against idle and active profiling on a representative script:

```sh
zendtop bench --runs=5 -- php scripts/generate-report.php
```

`zendtop loaded (idle)` shows the cost when the extension is loaded in PHP without an active trigger.
