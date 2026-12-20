# Getting started

A profile is a record of one PHP request or command. It shows which functions ran, how long they took and which queries they sent.

## Install with Composer

From your project directory, check that `php -v` shows PHP 8.2 or newer, then install zendtop.

```sh
composer require --dev prateekbhujel/zendtop
```

Use `./vendor/bin/zendtop` on Linux or macOS. In PowerShell, use `.\vendor\bin\zendtop.bat`. The rest of this guide uses the shorter `zendtop` for a standalone or global install.

## Install on Linux or macOS

```sh
curl -fsSL https://raw.githubusercontent.com/prateekbhujel/zendtop/main/install.sh | sh
```

The installer puts zendtop in `~/.zendtop` and links the command in `/usr/local/bin` or `~/.local/bin`.

## Upgrade

For a Composer project, run `composer update prateekbhujel/zendtop`. For a standalone install, run the installer again. If you copied the extension into your server configuration, replace that copy and restart PHP.

## First profile

Start with a short PHP command. It runs without an application or database.

```sh
zendtop run --summary -- php -r "usleep(50000);"
```

Look for **Wall** near 50 ms. PHP spent most of that time asleep. **CPU** measures time the thread spent working, so it should be much smaller.

On the first run, zendtop downloads the PHP extension and checks its checksum. Run `zendtop doctor` to see the PHP version, configuration and extension it found.

## Open a web request

Run this in your project directory.

```sh
zendtop serve
```

1. Open [127.0.0.1:8000](http://127.0.0.1:8000) and visit a page that runs PHP.
2. Select a request with the arrow keys and press `Enter`.
3. Press `2` for the call tree or `3` for queries and outgoing HTTP calls.
4. Press `q` to return to the request list. Press it again to stop the server.

The server uses `public/` when present, otherwise the current directory. Use `zendtop serve --docroot=web` for a different folder or `zendtop serve --port=8080` if port 8000 is busy. Static assets skip profiling.

For a script, use `zendtop run report.php`. [Workflows](workflows.md) covers repeated queries, memory and comparisons.

## Prebuilt extensions

| Platform | PHP versions |
| --- | --- |
| Linux x86-64, glibc | 8.2 to 8.6 |
| Alpine Linux x86-64, musl | 8.2 to 8.5 |
| macOS, Apple silicon | 8.2 to 8.5 |
| Windows x64, NTS and TS | 8.2 to 8.5 |

Unix downloads target non-thread-safe PHP. For other Unix builds, install the matching PHP development headers, `phpize` and a C compiler, then run `zendtop build`.

## Laravel Herd, Laragon, and XAMPP

Skip this section for `zendtop serve`. To profile your existing local server, load the extension in that server’s `php.ini` and point `zendtop watch` at its output directory.

Use the same PHP version and thread-safety mode as the server. Copy the extension path printed by `doctor`.

```sh
zendtop run --summary -- php -r "echo PHP_VERSION;"
zendtop doctor
```

### Laravel Herd (macOS and Windows)

1. Open the `php.ini` for your active PHP version (on macOS, usually `~/Library/Application Support/Herd/config/php/<version>/php.ini`; on Windows, `%USERPROFILE%\.config\herd\bin\php<version>\php.ini`).
2. Add the extension path from `zendtop doctor` and an output directory.

```ini
extension=/path/to/zendtop.so
zendtop.output_dir=/tmp/zendtop
```

3. Create `/tmp/zendtop`, restart Herd services, and watch live traffic.

```sh
mkdir -p /tmp/zendtop
zendtop watch /tmp/zendtop
```

### Laragon and XAMPP (Windows)

Apache `mod_php` in XAMPP and Laragon uses Thread Safe (TS) PHP. Make sure `php -v` on your `PATH` points to the same PHP binary that Apache uses before running `zendtop run` so `zendtop` fetches the matching `ts` DLL (`php_zendtop-php8.X-win-x64-ts.dll`).

1. Open your stack's `php.ini` (for example `C:\xampp\php\php.ini` or `C:\laragon\bin\php\php-8.x\php.ini`).
2. Replace the example DLL path with the full path from `zendtop doctor`.

```ini
extension="C:\path\from\doctor\php_zendtop.dll"
zendtop.output_dir="C:\temp\zendtop"
```

3. Create `C:\temp\zendtop`, restart Apache, and open the watcher.

```powershell
zendtop watch C:\temp\zendtop
```

Remove or comment out those two lines in `php.ini` when finished so old `.ztp` files do not accumulate.

## Troubleshooting

**Command not found.** If you installed locally, run `./vendor/bin/zendtop` or `.\vendor\bin\zendtop.bat`. For a global Composer install, add the directory printed by `composer global config bin-dir --absolute` to your `PATH`.

**No requests appear.** Check that you opened the address printed by `serve`. For `watch`, make sure the web server can write to the configured directory and the terminal user can read it.

**No extension found.** Check `zendtop doctor` and the table above. On Unix, `zendtop build` compiles the extension locally.
