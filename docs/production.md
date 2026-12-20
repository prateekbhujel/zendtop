# Production and PHP-FPM

For a single CLI job, save a profile and open it locally with `zendtop view job.ztp`.

```sh
zendtop run --summary -o job.ztp -- php artisan queue:work --once
```

For a web request, configure the server to record only requests with a matching token. The example uses PHP-FPM 8.4 on Linux with the `www-data` user. Adjust the version, paths and user for your server.

## 1. Match the extension to PHP

Check that CLI PHP and PHP-FPM use the same PHP minor version and thread-safety mode. Run a short profile to fetch the extension, then find its path.

```sh
zendtop run --summary -- php -r "echo PHP_VERSION, PHP_EOL;"
zendtop doctor
```

Replace `/path/to/zendtop.so` with that path. Keep the output directory outside the web root. Profiles contain paths, request URLs and raw SQL.

```sh
sudo install -m 755 /path/to/zendtop.so /usr/local/lib/zendtop.so
sudo install -d -o www-data -g www-data -m 750 /var/lib/zendtop
```

## 2. Set a trigger

Generate a token with `openssl rand -hex 16`. Replace the placeholder below with the result in `/etc/php/8.4/fpm/conf.d/99-zendtop.ini`. Leaving the trigger empty records every request.

```ini
extension=/usr/local/lib/zendtop.so
zendtop.output_dir=/var/lib/zendtop
zendtop.trigger=PASTE_YOUR_RANDOM_TOKEN_HERE
```

Reload PHP-FPM with `sudo systemctl reload php8.4-fpm`.

## 3. Record one request

Start the watcher as a user who can read the output directory.

```sh
zendtop watch /var/lib/zendtop
```

In another terminal, send the same token in the `X-ZendTop` header.

```sh
curl -H "X-ZendTop: PASTE_YOUR_RANDOM_TOKEN_HERE" https://your-site.com/slow-page
```

Press `Enter` on the request. If the list stays empty, check that your proxy forwards the header, the web worker can write to the directory and both processes see the same path. The trigger also accepts a `zendtop` cookie. Query parameters do not enable profiling.

## 4. Sampling, limits and multi-app watch

All `zendtop.*` settings are `PHP_INI_SYSTEM` and can be combined for ongoing production sampling:

```ini
zendtop.app=shop-api
zendtop.sample_rate=0.05
zendtop.min_wall_ms=200
zendtop.max_nodes=50000
zendtop.max_files=200
```

Watch multiple apps or directories at once and press `a` inside `watch` to filter by app:

```sh
zendtop watch /var/lib/zendtop/shop /var/lib/zendtop/billing
```

When finished, remove the temporary configuration, reload PHP-FPM, and delete remaining profiles.

## Containers and long-lived workers

For Docker, put `99-zendtop.ini` in `/usr/local/etc/php/conf.d/` and mount the output directory where the watcher can read it. Alpine uses musl builds.

PHP-FPM, Apache mod_php, CGI and FrankenPHP classic mode cycle a PHP request per HTTP hit. Long-lived workers (Swoole, Laravel Octane, FrankenPHP worker mode, RoadRunner, `queue:work`, `messenger:consume`) stay inside one PHP request across thousands of iterations. Set `zendtop.worker=1` (`PHP_INI_SYSTEM`) so `RINIT` stays idle while keeping observer hooks armed for pre-warmed functions and closures:

```ini
extension=/usr/local/lib/zendtop.so
zendtop.worker=1
zendtop.output_dir=/var/lib/zendtop
zendtop.max_files=200
zendtop.min_wall_ms=50
```

Then wrap each request or queue job with `zendtop_start()` and `zendtop_stop()`:

```php
if (function_exists('zendtop_start') && zendtop_start($request->getMethod().' '.$request->getRequestUri())) {
    try {
        $response = $next($request);
    } finally {
        zendtop_stop(); // returns the written .ztp path, or null if skipped by min_wall_ms
    }
}
```

`zendtop_start(?string $label = null, ?string $outputPath = null): bool` respects `zendtop.sample_rate`, and `zendtop_stop(?string $outputPath = null): ?string` writes an isolated `.ztp` file with its own call tree, SQL/HTTP events, and per-iteration peak memory. Note: worker profiling is per-process/per-thread, so run it on sequential worker loops rather than overlapping Swoole coroutines inside one process.

## Shared hosting (cPanel)

If your host gives you SSH access, you can profile CLI scripts and commands without root (`php -d extension=~/.zendtop/zendtop.so ...` or `zendtop run --summary -- php artisan ...`). For web traffic on locked-down shared cPanel plans that block custom `extension=` directives in `php.ini` / PHP Selector, PHP cannot load a C `zend_observer` extension for web requests.
