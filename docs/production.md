# Production VPS and live server guide

You can profile a live PHP server safely without slowing down regular visitors. Pick one of the two paths below depending on whether the slow code runs in CLI or PHP-FPM.

## Path 1: Profile a production CLI job, cron, or queue worker

This does not touch PHP-FPM, Apache, or live web traffic at all.

1. Install `zendtop` on the VPS:
   ```sh
   curl -fsSL https://raw.githubusercontent.com/prateekbhujel/zendtop/main/install.sh | sh
   ```
2. Run a single profiled job with `--summary` and save the `.ztp` file:
   ```sh
   zendtop run --summary -o /tmp/prod-job.ztp -- php artisan queue:work --once
   ```
3. Copy `/tmp/prod-job.ztp` to your laptop to explore interactively, or export a standalone HTML flamegraph on the server:
   ```sh
   # On your laptop
   scp user@vps:/tmp/prod-job.ztp .
   zendtop view prod-job.ztp

   # Or export HTML directly
   zendtop html /tmp/prod-job.ztp -o /tmp/prod-job.html
   ```

## Path 2: Profile a single live HTTP request on PHP-FPM, Apache, or FrankenPHP

To profile one slow request on a production web server without affecting other users, gate profiling behind a secret token using `zendtop.trigger`.

### Step 1: Locate `zendtop.so`

Install `zendtop` on the server. Make sure the CLI uses the same PHP minor version and thread safety mode as PHP-FPM. Profile a short command to fetch the extension, then use `doctor` to find its path.

```sh
zendtop run --summary -- php -r "echo PHP_VERSION, PHP_EOL;"
zendtop doctor
```

Copy the binary to a system path owned by root (for example `/usr/local/lib/zendtop.so`) so PHP-FPM workers running as `www-data` can read it:

```sh
sudo cp /path/to/zendtop.so /usr/local/lib/zendtop.so
sudo chmod 755 /usr/local/lib/zendtop.so
```

### Step 2: Create the output directory

Make a private directory writable by your PHP-FPM user (`www-data` on Debian/Ubuntu, `nginx` or `apache` on RHEL/Alpine):

```sh
sudo mkdir -p /tmp/zendtop
sudo chown www-data:www-data /tmp/zendtop
sudo chmod 750 /tmp/zendtop
```

Never place `zendtop.output_dir` inside your public web root. Profile files contain function names, file paths, and SQL query text.

### Step 3: Enable in PHP-FPM with a secret trigger

Generate a random token:

```sh
openssl rand -hex 16
```

Create `/etc/php/8.4/fpm/conf.d/99-zendtop.ini` (adjust `8.4` for your PHP version):

```ini
extension=/usr/local/lib/zendtop.so
zendtop.output_dir=/tmp/zendtop
zendtop.trigger=PASTE_YOUR_RANDOM_TOKEN_HERE
```

Reload PHP-FPM:

```sh
sudo systemctl reload php8.4-fpm
```

Note on Nginx: Nginx forwards `X-ZendTop` to PHP-FPM as `HTTP_X_ZENDTOP` by default (it only drops headers with underscores). No `nginx.conf` changes are required.

### Step 4: Watch live and trigger your own request

In one SSH terminal, start watching the directory (run as a user that can read `/tmp/zendtop`, or with `sudo -u www-data`):

```sh
zendtop watch /tmp/zendtop
```

Trigger a single profiled request with `curl`:

```sh
curl -H "X-ZendTop: PASTE_YOUR_RANDOM_TOKEN_HERE" https://your-site.com/slow-page
```

Or trigger from your own browser by opening DevTools Console on your site, setting the cookie, and reloading the slow page:

```js
document.cookie = "zendtop=PASTE_YOUR_RANDOM_TOKEN_HERE; path=/; SameSite=Lax";
```

Clear the cookie in DevTools when finished:

```js
document.cookie = "zendtop=; path=/; max-age=0";
```

## How `zendtop.trigger` stays safe for normal traffic

1. At the start of each HTTP request (`RINIT`), `ext/zendtop.c` reads `HTTP_X_ZENDTOP` directly via `sapi_getenv` (O(1) lookup in PHP-FPM and Apache without forcing `$_SERVER` JIT initialization) and checks `SG(request_info).cookie_data` using constant-time byte comparison (`zt_consttime_eq`).
2. When the token is missing or wrong, `ZTG(active)` stays `false`.
3. When PHP checks observer callbacks, `zendtop_fcall_init` returns `{NULL, NULL}`. Zend marks each function `ZEND_OBSERVER_NONE_OBSERVED` for the rest of that request, so no begin/end hooks fire and no `.ztp` file is written.
4. Between requests in a PHP-FPM worker, Zend resets the function runtime cache (`zend_reset_internal_run_time_cache` and `map_ptr`), so the next request with a valid `X-ZendTop` header profiles cleanly in the same worker process.
5. `zendtop.trigger` never reads query strings (`?_zendtop=...`) so your secret token cannot leak into web server access logs.
6. All `zendtop.*` INI entries (`zendtop.output`, `zendtop.output_dir`, `zendtop.trigger`, `zendtop.all_internals`) are `PHP_INI_SYSTEM` only. A `.user.ini`, `.htaccess`, or `ini_set()` call inside a web directory cannot weaken the trigger or redirect profile output, and generated `.ztp` files are created with mode `0640` on Unix.

## Docker and Alpine PHP-FPM

Prebuilt Alpine `musl` binaries (`zendtop-php8.X-linux-musl-x86_64.so`) are published on GitHub Releases for PHP 8.2 through 8.5. Mount a shared volume for `/tmp/zendtop`, set `zendtop.output_dir` and `zendtop.trigger` in `/usr/local/etc/php/conf.d/99-zendtop.ini`, and run `zendtop watch` against the mounted folder.

## Known limitations

- SAPI lifecycle: `zendtop.trigger` runs in `RINIT` and flushes in `RSHUTDOWN`. It works with PHP-FPM, Apache `mod_php`, CGI, `php -S`, and FrankenPHP classic mode. It does not separate individual HTTP requests inside long-lived single-request worker loops such as Swoole, RoadRunner, or Laravel Octane.
- Disk cleanup: `zendtop` does not auto-rotate `.ztp` files in `zendtop.output_dir`. Delete old `.ztp` files after debugging, and remove or comment out `99-zendtop.ini` and reload PHP-FPM if you do not need permanent on-demand profiling.
