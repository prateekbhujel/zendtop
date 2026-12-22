# Getting started

zendtop records one PHP command or web request. Open the profile to see which functions took the most time and where repeated queries came from.

## Try it with Composer

Use PHP 8.2 or newer. Run these commands in your project directory. The second works without an app or database.

In PowerShell, replace `./vendor/bin/zendtop` with `.\vendor\bin\zendtop.bat`. For a standalone install, use `zendtop`.

```sh
composer require --dev prateekbhujel/zendtop
./vendor/bin/zendtop run --summary -- php -r "usleep(50000);"
```

Look for **Wall** near 50 ms. PHP spent most of that time asleep, so **CPU** should be much smaller. The first run downloads a matching extension if needed and checks its SHA-256 checksum.

## Profile your app

From v0.3.0, run `./vendor/bin/zendtop` in a terminal to choose what to profile.

For a PHP script, run `./vendor/bin/zendtop run report.php` with your script's filename. For a web app, start the local server.

```sh
./vendor/bin/zendtop serve
```

1. Open [127.0.0.1:8000](http://127.0.0.1:8000) and load the slow page.
2. Select a request with the arrow keys and press `Enter`.
3. Press `2` for the flamegraph or `3` for SQL and outgoing HTTP calls.
4. Press `q` to return to the list and again to stop the server.

The server uses `public/` if present, otherwise the current directory. For another folder, run `./vendor/bin/zendtop serve --docroot=web`. If port 8000 is busy, use `./vendor/bin/zendtop serve --port=8080`.

See [Workflows](workflows.md) to compare two runs or trace a query to the line that called it.

## Prebuilt extensions

| Platform | PHP versions |
| --- | --- |
| Linux x86-64, glibc | 8.2 to 8.6 |
| Alpine Linux x86-64, musl | 8.2 to 8.5 |
| macOS, Apple silicon | 8.2 to 8.5 |
| Windows x64, NTS and TS | 8.2 to 8.5 |

Linux and macOS downloads require non-thread-safe PHP. For other Unix builds, install a C compiler, `phpize` and the matching PHP development headers. Run `./vendor/bin/zendtop build` to compile locally.

## Use an existing local server

Skip this section if you use `./vendor/bin/zendtop serve`. For Laravel Herd, Laragon or XAMPP, first run the Composer example above, then check the extension path.

```sh
./vendor/bin/zendtop doctor
```

Match your terminal's PHP version, architecture and thread-safety mode to the server. Apache with `mod_php` on Windows needs a thread-safe DLL. Edit the server's active `php.ini`. Use the extension path from `doctor` unless the extension is already loaded.

### macOS or Linux

```ini
extension="/path/to/zendtop.so"
zendtop.output_dir=/tmp/zendtop
```

Create the directory, restart the server and watch for requests.

```sh
mkdir -p /tmp/zendtop
./vendor/bin/zendtop watch /tmp/zendtop
```

### Windows

```ini
extension="C:\path\to\php_zendtop.dll"
zendtop.output_dir="C:\temp\zendtop"
```

Create `C:\temp\zendtop`, restart the server and open the watcher.

```powershell
.\vendor\bin\zendtop.bat watch C:\temp\zendtop
```

Visit a page on your usual local server. If the list stays empty, check that the server can write to the directory and your terminal user can read it.

This setup records every PHP request. Remove the settings you added and restart the server when done. For a shared server, use [a PHP-FPM trigger](production.md).

## Standalone install on Linux or macOS

```sh
curl -fsSL https://raw.githubusercontent.com/prateekbhujel/zendtop/main/install.sh | sh
```

The installer links `zendtop` in `/usr/local/bin` or `~/.local/bin`. Make sure that directory is on your `PATH`.

## Upgrade

Run `composer update prateekbhujel/zendtop` or rerun the standalone installer. If you loaded an extension in `php.ini`, update the extension path and restart PHP.
