# Workflows

## 1. Find an N+1 query on a web page

1. Start `zendtop serve` in your project root:
   ```sh
   zendtop serve
   ```
2. Open the slow route in your browser (for example `http://127.0.0.1:8000/orders`).
3. Requests with repeated queries show a red `N+1(N)` badge. Highlight the request and press `Enter`.
4. In Overview (`1`), highlight the `N+1` diagnostic to see the PHP source line in the right pane. Compiled Laravel Blade views (`.blade.php`) and Twig templates (`.html.twig`) resolve back to the original template path.
5. Press `Enter` to open the SQL tab (`3`) with grouped normalized queries from `PDO`, `mysqli`, `SQLite3`, and `pg_query`.
6. Press `q` to return to Live Requests, press `b` to mark the slow request as your baseline, fix the query, reload the page, and press `d` on the new request to view the live diff.

## 2. Find a memory spike in a queue or cron job

1. Profile one execution:
   ```sh
   zendtop run -- php artisan queue:work --once
   # or: zendtop run -- php bin/console messenger:consume async --limit=1
   ```
2. Press `v` in Overview (`1`) to hide `vendor/` and WordPress `wp-includes/` frames.
3. Press `s` until Top Functions sorts by `Self Mem` or `Incl Mem`.
4. Press `2` for Flamegraph, then `m` to switch from wall time to heap allocation bytes. Press `Enter` to zoom into wide frames.

## 3. Profile a controller via PHPUnit or Pest

When a route requires auth, seeded state, or POST payloads, profile the test directly:

```sh
zendtop run -- php artisan test --filter=CheckoutControllerTest
zendtop run -- vendor/bin/phpunit tests/Controller/CheckoutControllerTest.php
```

`zendtop run` also profiles spawned PHP child processes and merges them into one view. Press `v` to hide `vendor/` frames.

## 4. Isolate specific internal PHP functions

By default, `zendtop` observes user functions plus SQL, I/O, and JSON internals. Other PHP internals (such as `ob_start`, `ob_get_clean`, `preg_match`, or `array_map`) stay unobserved so tight loops stay fast, and their time rolls into their PHP caller's self time.

To measure specific internals without paying `--all-internals` overhead, pass `--internals`:

```sh
zendtop run --internals=ob_start,ob_get_clean -- php script.php
zendtop run --internals=ob_*,preg_*,DateTimeImmutable::__construct -- php script.php
zendtop serve --internals=ob_*
```

Under PHP-FPM or `php.ini`, set `zendtop.internals="ob_*,preg_match"`.

## 5. Before/after diff for a pull request

```sh
zendtop run -o before.ztp -- php scripts/generate-report.php
# apply your fix
zendtop run -o after.ztp -- php scripts/generate-report.php

zendtop diff before.ztp after.ztp
zendtop diff --markdown before.ztp after.ztp
```

Export a standalone HTML flamegraph teammates can open without installing `zendtop`:

```sh
zendtop html before.ztp -o before.html
```

Review HTML exports before sharing. Raw SQL samples are omitted, but normalized SQL can still include comments or quoted identifiers, and request URLs can contain query parameters.

## 6. Measure profiler overhead

```sh
zendtop bench --runs=5 -- php scripts/generate-report.php
```

Compare raw PHP against `zendtop loaded (idle)` and `zendtop profiling active`.
