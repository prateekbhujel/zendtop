# Production VPS and PHP-FPM

Two ways to profile a live server without slowing down regular traffic.

## CLI jobs, cron, or queue workers

No PHP-FPM or web server changes needed:

```sh
zendtop run --summary -o /tmp/prod-job.ztp -- php artisan queue:work --once
```

Copy `/tmp/prod-job.ztp` locally for `zendtop view`, or export HTML directly on the server with `zendtop html /tmp/prod-job.ztp -o /tmp/prod-job.html`. Delete temporary `.ztp` files when done.

## Live HTTP requests on PHP-FPM, Apache, or FrankenPHP

Gate profiling behind a secret token using `zendtop.trigger`. Untriggered traffic stays untouched.

### 1. Install and copy `zendtop.so`

Make sure CLI PHP matches your PHP-FPM minor version and thread-safety mode. Fetch the extension, check its path, and copy it to a root-owned path readable by PHP-FPM (`www-data`, `nginx`, or `apache`):

```sh
zendtop run --summary -- php -r "echo PHP_VERSION, PHP_EOL;"
zendtop doctor
sudo cp /path/to/zendtop.so /usr/local/lib/zendtop.so
sudo chmod 755 /usr/local/lib/zendtop.so
```

### 2. Create a private output directory

Never put `zendtop.output_dir` inside your public web root. `.ztp` files contain file paths, function names, and SQL text.

```sh
sudo mkdir -p /tmp/zendtop
sudo chown www-data:www-data /tmp/zendtop
sudo chmod 750 /tmp/zendtop
```

### 3. Configure PHP-FPM with a secret trigger

Generate a random token:

```sh
openssl rand -hex 16
```

Create `/etc/php/8.4/fpm/conf.d/99-zendtop.ini` (adjust the PHP version as needed):

```ini
extension=/usr/local/lib/zendtop.so
zendtop.output_dir=/tmp/zendtop
zendtop.trigger=PASTE_YOUR_RANDOM_TOKEN_HERE
```

Reload PHP-FPM:

```sh
sudo systemctl reload php8.4-fpm
```

Nginx forwards `X-ZendTop` as `HTTP_X_ZENDTOP` by default; no `nginx.conf` change is needed.

### 4. Watch and trigger one request

In an SSH session (as a user that can read `/tmp/zendtop`, or via `sudo -u www-data`):

```sh
zendtop watch /tmp/zendtop
```

Trigger one request with `curl`:

```sh
curl -H "X-ZendTop: PASTE_YOUR_RANDOM_TOKEN_HERE" https://your-site.com/slow-page
```

Or from browser DevTools:

```js
document.cookie = "zendtop=PASTE_YOUR_RANDOM_TOKEN_HERE; path=/; SameSite=Lax";
```

Clear the cookie when done:

```js
document.cookie = "zendtop=; path=/; max-age=0";
```

## Safety guarantees

- In `RINIT`, `ext/zendtop.c` reads `HTTP_X_ZENDTOP` via `sapi_getenv` (O(1), no `$_SERVER` JIT init) and checks `SG(request_info).cookie_data` with constant-time comparison (`zt_consttime_eq`).
- Missing or wrong tokens keep `ZTG(active)` false. `zendtop_fcall_init` returns `{NULL, NULL}`, so Zend marks functions `ZEND_OBSERVER_NONE_OBSERVED` for that request and writes nothing to disk.
- Query strings (`?_zendtop=...`) are never accepted, so tokens cannot leak into access logs.
- All `zendtop.*` directives (`zendtop.output`, `zendtop.output_dir`, `zendtop.trigger`, `zendtop.internals`, `zendtop.all_internals`) are `PHP_INI_SYSTEM`. Neither `.user.ini`, `.htaccess`, nor `ini_set()` can override them.
- Generated `.ztp` files are written atomically with `O_NOFOLLOW` and mode `0640` (subject to umask) on Unix.

## Docker and Alpine PHP-FPM

Prebuilt Alpine `musl` binaries (`zendtop-php8.X-linux-musl-x86_64.so`) ship on GitHub Releases for PHP 8.2 through 8.5. Mount a shared volume for `/tmp/zendtop`, add `99-zendtop.ini` under `/usr/local/etc/php/conf.d/`, and run `zendtop watch` against the mounted folder.

## Limitations

- `zendtop.trigger` checks once per PHP request (`RINIT`/`RSHUTDOWN`). It works with PHP-FPM, Apache `mod_php`, CGI, `php -S`, and FrankenPHP classic mode. It does not separate individual HTTP requests inside long-lived worker loops (Laravel Octane, FrankenPHP worker mode, RoadRunner, Swoole).
- `zendtop` does not auto-rotate `.ztp` files. Delete old files and remove `99-zendtop.ini` when you finish debugging.
