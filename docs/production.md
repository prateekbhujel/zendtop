# Production and PHP-FPM

These examples use the standalone `zendtop` command. For a local Composer install, use `./vendor/bin/zendtop`.

To profile one Laravel queue job, save the run and open it locally.

```sh
zendtop run --summary -o job.ztp -- php artisan queue:work --once
zendtop view job.ztp
```

For a web request, configure the server to record only requests with a matching token. The example uses PHP-FPM 8.4 on Linux with the `www-data` user. Adjust the version, paths and user for your server.

## 1. Match the extension to PHP

Match the PHP minor version, architecture and thread-safety mode of CLI PHP and PHP-FPM. Run a short profile to fetch the extension, then find its path.

```sh
zendtop run --summary -- php -r "usleep(50000);"
zendtop doctor
```

Replace `/path/to/zendtop.so` with that path. Keep profiles outside the web root.

```sh
sudo install -m 755 /path/to/zendtop.so /usr/local/lib/zendtop.so
sudo install -d -o www-data -g www-data -m 750 /var/lib/zendtop
```

## 2. Set a trigger

Generate a token with `openssl rand -hex 16`. Replace the placeholder below with the result in `/etc/php/8.4/fpm/conf.d/99-zendtop.ini`. An empty trigger allows every request through to sampling.

```ini
extension=/usr/local/lib/zendtop.so
zendtop.output_dir=/var/lib/zendtop
zendtop.trigger=PASTE_YOUR_RANDOM_TOKEN_HERE
zendtop.redact_sql=1
```

Reload PHP-FPM with `sudo systemctl reload php8.4-fpm`.

The extension automatically drops incoming query strings and fragments at capture time. Set `zendtop.redact_sql=1` to mask SQL literals and comments, including double-quoted text outside PostgreSQL (extensions older than v0.3.0 can save raw SQL and query strings even with this setting). Review profiles before sharing: identifiers, paths, and labels can still contain private data.

## 3. Record one request

Start the watcher as a user who can read the output directory.

```sh
zendtop watch /var/lib/zendtop
```

In another terminal, use your own URL and send the same token in the `X-ZendTop` header.

```sh
curl -H "X-ZendTop: PASTE_YOUR_RANDOM_TOKEN_HERE" https://app.example/slow-page
```

Press `Enter` on the request. If the list stays empty, check that your proxy forwards the header, the web worker can write to the directory and both processes see the same path. The trigger also accepts a `zendtop` cookie. Query parameters do not enable profiling.

## 4. Sampling, limits and multi-app watch

Add these settings to the server configuration to sample 5% of requests that pass the trigger. Only profiles lasting at least 200 ms are saved. Shorter requests still pay the cost of recording.

```ini
zendtop.app=shop-api
zendtop.sample_rate=0.05
zendtop.min_wall_ms=200
zendtop.max_nodes=50000
zendtop.max_files=200
```

`max_nodes` caps the call tree. `max_files` prunes old captures in the output directory. Give each app its own directory and press `a` in the watcher to filter by app.

You can also save `"apps"` in `zendtop.json` or pass `name=dir` pairs so `zendtop watch` loads all projects automatically:

```sh
zendtop watch shop=/var/lib/zendtop/shop billing=/var/lib/zendtop/billing
```

For continuous low-overhead production CPU and line-level profiling without per-call observer hooks, enable sample-only mode in `99-zendtop.ini`:

```ini
zendtop.sample_only=1
zendtop.sample_interval_ms=2
```

When `zendtop.sample_only=1` is set in `php.ini`, zendtop skips `zend_observer` registration completely and uses a signal-free background ticker with PHP's `vm_interrupt` hook (compatible with OPcache JIT, ZTS, and `pcntl`). It records call stacks and exact hot `file:line` locations with minimal overhead, without capturing per-call SQL/HTTP/Redis events or exact call counts. Setting `zendtop.sample_interval_ms=2` without `sample_only` adds line-level sampling on top of full tracing.

When finished, remove the temporary configuration, reload PHP-FPM, and delete remaining profiles.

## Containers and long-lived workers

For Docker, put `99-zendtop.ini` in `/usr/local/etc/php/conf.d/` and mount the output directory where the watcher can read it. Alpine uses musl builds.

Enable worker mode before boot to profile individual jobs in a long-lived process (Octane, RoadRunner, FrankenPHP, queue workers). Use this configuration in place of the PHP-FPM example. Worker mode ignores the HTTP trigger.

```ini
extension=/usr/local/lib/zendtop.so
zendtop.worker=1
zendtop.output_dir=/var/lib/zendtop
zendtop.redact_sql=1
zendtop.sample_rate=0.05
zendtop.max_files=200
zendtop.min_wall_ms=50
```

For example, put this in Laravel middleware on a checkout route. The request still runs when sampling skips it.

```php
$started = function_exists('zendtop_start')
    && zendtop_start('checkout');

try {
    return $next($request);
} finally {
    if ($started) {
        zendtop_stop();
    }
}
```

For queue jobs, use the job name as the label. `zendtop_start()` respects `sample_rate`. `zendtop_stop()` returns the file path or `null` if no file was written.

Only one profile can run per PHP thread. Overlapping coroutines share it. Worker peak memory is sampled at call boundaries, so short spikes can be missed.

## Overhead and limitations

This local PHP-FPM 8.4 run used two static workers and 200 FastCGI requests after warmup. Each request made 200 user calls and 211 SQLite queries. Each saved profile was about 44 KB.

| Mode | p50 latency | p95 latency | Throughput | Worker RSS |
| :--- | ---: | ---: | ---: | ---: |
| Extension absent | 0.200 ms | 0.224 ms | 4,859 req/s | 7.1 MB |
| Loaded, idle (trigger set) | 0.202 ms | 0.252 ms | 4,762 req/s | 7.3 MB |
| Recording every request | 0.764 ms | 0.855 ms | 1,291 req/s | 8.0 MB |
| Recording + `redact_sql=1` | 0.780 ms | 0.890 ms | 1,273 req/s | 7.8 MB |

PHP-FPM writes profiles synchronously during request shutdown. Use a trigger or a low sample rate and measure the impact on your app.

- Timings for `pg_send_query`, `pg_send_query_params`, `pg_send_execute`, and `pg_send_prepare` cover dispatch only.
- `TX` marks an HTTP call that started with a tracked PDO, `mysqli` (`begin_transaction`, `commit`, `rollback`, `autocommit`, `close`, and single-statement transaction SQL), or `ext-pgsql` (single-statement transaction SQL; `ROLLBACK TO SAVEPOINT` keeps the transaction open) transaction. For `curl_multi` handles, zendtop checks on first dispatch. Multi-statement SQL strings are ignored, and transaction overlap alone does not prove lock contention. SQLite on PHP before 8.4 can miss implicit rollbacks.
- Native Redis capture covers `phpredis` (`Redis` and `RedisCluster`) without recording keys, values, or credentials. `Predis` is not hooked natively, though its PHP methods still appear in the call tree. To opt into Redis Streams consumer group tracking (`XREADGROUP`, `XPENDING`, `XACK`) and distinguish blocking read timeouts from failed reads, set `zendtop.redis_streams=1` (`PHP_INI_SYSTEM`, default `0`; CLI `--redis-streams`). Stream keys, group/consumer names, and message contents are never recorded.
- Automatic SQL `EXPLAIN` query plan capture (`zendtop.explain=1`, `PHP_INI_SYSTEM`) defaults to `0` in `php.ini` so production PHP-FPM stays passive unless you explicitly enable it (CLI `zendtop run`, `serve`, and `scale` turn it on automatically; pass `--no-explain` or `ZENDTOP_EXPLAIN=0` to disable). Only read-only `SELECT`/`WITH` statements are explained, literals inside MySQL/PostgreSQL plan conditions are redacted before writing, unbuffered cursors and open transactions are deferred safely, and `EXPLAIN` time is subtracted from profile wall time.
- Worker mode (`zendtop.worker=1`) links SQL and Redis calls executed inside userland `__destruct()` back to an earlier observed constructor capture within the same PHP worker process (capped at 512 live objects and 128 destructor calls per capture; withheld on partial captures or multi-process merges). Use `zendtop leaks <dir>` to verify heap and object retention across worker jobs and GC cycles.

## Shared hosting

With SSH and permission to load a PHP extension, try `zendtop run report.php`. Profiling web requests requires your host to enable the extension for the web server.
