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

For a queue worker or a server that handles one request at a time, enable worker mode before boot. This keeps startup code out of each profile and still captures functions the worker has already called.

```ini
extension=/usr/local/lib/zendtop.so
zendtop.worker=1
zendtop.output_dir=/var/lib/zendtop
zendtop.max_files=200
zendtop.min_wall_ms=50
```

In Laravel middleware, always pass the request on, even when sampling skips it.

```php
$started = function_exists('zendtop_start')
    && zendtop_start($request->getMethod().' '.$request->getPathInfo());

try {
    return $next($request);
} finally {
    if ($started) {
        zendtop_stop();
    }
}
```

For a queue job, use the job name as the label. Keep private values out of labels. `zendtop_start()` respects `sample_rate`. Worker mode ignores the HTTP trigger. `zendtop_stop()` returns the file path or `null` if no file was written.

Only one profile can run per PHP thread. Overlapping coroutines share it. Worker peak memory is sampled at call boundaries, so short spikes can be missed.

## Shared hosting

With SSH and permission to load a PHP extension, try `zendtop run report.php`. Profiling web requests requires your host to enable the extension for the web server.
