# Getting started

`zendtop` profiles a PHP script, test, queue worker, or web request without editing `php.ini` or changing your app code. It shows which functions took time or memory, which SQL queries ran in a loop, and which queries have bad database execution plans (like correlated subqueries or full table scans) that will break in production.

## 1. Install and run a 5-second test

Requires PHP 8.2 or newer. Run these two commands in your project folder (no database or app setup needed):

```sh
composer require --dev prateekbhujel/zendtop
vendor/bin/zendtop run --summary -- php -r "usleep(50000);"
```

In PowerShell on Windows, use `.\vendor\bin\zendtop.bat` instead of `vendor/bin/zendtop`.

The first run automatically downloads the matching prebuilt extension and checks its SHA-256 checksum. Look for **Wall** near `50ms` and **CPU** under `1ms`: wall time includes waiting (sleep, database, HTTP), while CPU measures actual PHP execution.

## 2. Profile your web app (terminal or browser UI)

You do not need to memorize flags. Run bare `vendor/bin/zendtop` in a terminal to open the interactive menu, or start the live local server directly:

```sh
vendor/bin/zendtop serve --web
```

1. Open your app at [127.0.0.1:8000](http://127.0.0.1:8000) and load the slow page.
2. Open the local browser viewer printed by zendtop (usually [127.0.0.1:8001](http://127.0.0.1:8001)), or inspect requests right in the terminal (`Enter` to open, `2` for Flamegraph, `3` for SQL/HTTP/Redis, `w` to open the browser UI, `q` to go back).
3. Automatic read-only SQL `EXPLAIN` runs by default on `serve` and `run`. Any correlated subquery (`SUBQ`), full table scan (`SCAN`), or filesort (`SORT`) appears in Findings alongside the exact PHP file and line that triggered it.

`serve` automatically uses `public/` if present (Laravel, Symfony), otherwise the current directory. Pass `--docroot=web` for another folder or `--port=8080` if port 8000 is busy.

## 3. Profile a script, Artisan command, or test

```sh
vendor/bin/zendtop run report.php
vendor/bin/zendtop run --summary -- php artisan test --filter=OrderControllerTest
```

Add `-o before.ztp` to save a profile, fix the code, save `-o after.ztp`, and compare them with `vendor/bin/zendtop diff before.ztp after.ztp`.

### What to explore next

- [Workflows](workflows.md): automatic SQL `EXPLAIN`, before/after diffs, `zendtop scale` (`O(N^2)` proof), `zendtop leaks` (worker memory leak proof), and `--lines` / `--sample-only` line sampling.
- [CI/CD checks](ci.md): fail pull requests automatically on N+1 loops, full table scans (`--no-full-scans`), or query/memory budgets with zero flags via `zendtop.json`.
- [Production and PHP-FPM](production.md): header/cookie trigger gating, SQL redaction, low-overhead `sample_only` mode, and long-lived worker profiling.

## Prebuilt extensions

| Platform | PHP versions |
| --- | --- |
| Linux x86-64 & ARM64, glibc 2.34+ (Ubuntu 22.04+, Debian 12+, Arch, Fedora, RHEL/Rocky 9+) | 8.2 to 8.6 |
| Alpine Linux x86-64 & ARM64, musl | 8.2 to 8.5 |
| macOS, Apple silicon | 8.2 to 8.5 |
| Windows x64, NTS and TS (Windows Terminal, PowerShell, cmd, VS Code, Git Bash) | 8.2 to 8.5 |

Linux and macOS downloads require non-thread-safe PHP. On other Unix platforms (older glibc, ZTS, BSD, or custom PHP builds), `zendtop` automatically falls back to building from source with `phpize` when a C compiler and PHP headers are installed, or you can run `vendor/bin/zendtop build`.

## Use an existing local server (Herd, Laragon, XAMPP)

Skip this section if you use `vendor/bin/zendtop serve`. To profile requests served by Laravel Herd, Laragon, XAMPP, or local PHP-FPM, first run the quick test above to fetch the extension, then check its path:

```sh
vendor/bin/zendtop doctor
```

Match your terminal's PHP version, architecture, and thread-safety mode to the server (Apache with `mod_php` on Windows requires a thread-safe DLL). Add these two lines to the server's active `php.ini`:

### macOS or Linux

```ini
extension="/path/to/zendtop.so"
zendtop.output_dir=/tmp/zendtop
```

Create the directory, restart the server, and stream live requests (add `--web` for the browser UI):

```sh
mkdir -p /tmp/zendtop
vendor/bin/zendtop watch --web /tmp/zendtop
```

### Windows

```ini
extension="C:\path\to\php_zendtop.dll"
zendtop.output_dir="C:\temp\zendtop"
```

Create `C:\temp\zendtop`, restart the server, and open the watcher:

```powershell
.\vendor\bin\zendtop.bat watch --web C:\temp\zendtop
```

Visit a page on your usual local server. If the list stays empty, verify the web server can write to `output_dir` and your terminal user can read it. Remove those two INI lines and restart the server when finished. For shared or production servers, use a [secret trigger](production.md).

## Standalone install on Linux or macOS

Install `zendtop` globally so you can run bare `zendtop` in any project without Composer:

```sh
curl -fsSL https://raw.githubusercontent.com/prateekbhujel/zendtop/main/install.sh | sh
```

The installer links `zendtop` in `/usr/local/bin` or `~/.local/bin` and asks in interactive terminals whether to also install the optional AI agent files (`llms.txt` and `skills/zendtop/SKILL.md`; skipped by default, or pass `ZENDTOP_AGENT_FILES=1`). Make sure that directory is on your `PATH`.

## Upgrade

Run `composer update prateekbhujel/zendtop` or rerun the standalone installer. If you loaded the extension manually in `php.ini`, update the path from `zendtop doctor` and restart PHP.
