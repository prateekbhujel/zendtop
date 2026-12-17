# zendtop

[![CI](https://github.com/prateekbhujel/zendtop/actions/workflows/ci.yml/badge.svg)](https://github.com/prateekbhujel/zendtop/actions/workflows/ci.yml)

Terminal profiler for PHP 8.2 through 8.6. It hooks into PHP's `zend_observer` C API to record function timings, Zend heap allocations, and PDO/mysqli SQL queries, then renders a call table, flamegraph, N+1 query list, and source view directly in your terminal.

Runs on Linux (glibc and Alpine musl), macOS, and Windows (cmd, PowerShell, and WSL). Ships with built-in native C terminal input/resize (`zendtop-tty` / `zendtop-win32`), uses `ext-terminal` when installed, and requires no `ext-ffi` or `ext-mbstring`.

![zendtop demo](demo/zendtop-demo.gif)

[Documentation](https://prateekbhujel.github.io/zendtop/) · [Latest release](https://github.com/prateekbhujel/zendtop/releases/latest) · [Packagist](https://packagist.org/packages/prateekbhujel/zendtop)

## Install

Linux, Ubuntu, and macOS (standalone install into `~/.zendtop`, no Composer required):

```sh
curl -fsSL https://raw.githubusercontent.com/prateekbhujel/zendtop/main/install.sh | sh
```

With Composer directly:

```sh
composer global require prateekbhujel/zendtop
```

If Ubuntu or Linux prints `command not found: zendtop`, add Composer's global bin directory to your shell profile (`~/.bashrc` or `~/.zshrc`):

```sh
export PATH="$(composer global config bin-dir --absolute --quiet):$PATH"
```

Per-project install (works on Windows, Linux, and macOS with no `PATH` changes):

```sh
composer require --dev prateekbhujel/zendtop
./vendor/bin/zendtop run -- php your-script.php
```

The first time you use `zendtop run` or `zendtop serve`, it downloads the matching prebuilt C extension binary from GitHub Releases (Linux glibc x86_64, Alpine musl x86_64, macOS arm64, Windows x64 NTS and TS), verifies it against the release `SHA256SUMS.txt`, or compiles it locally with `phpize`. You do not need to edit `php.ini` for local use.

From source:

```sh
git clone https://github.com/prateekbhujel/zendtop.git
cd zendtop
make test
./bin/zendtop run -- php examples/demo_slow.php
```

## Usage

### Local web apps

Move into a Laravel, Symfony, WordPress, or plain PHP project and run `zendtop serve`:

```sh
cd /path/to/your-project
zendtop serve
```

It picks `public/` automatically when present, or the current directory otherwise, and listens on `http://127.0.0.1:8000` (pass `--port=8080` or `--docroot=web` to change it). Open the site in your browser and use it normally. Each PHP request appears in the terminal with status code, wall time, peak memory, SQL count, and N+1 alerts. Static files such as CSS, JS, and images are skipped.

Press `Enter` on a slow request to inspect its flamegraph, SQL queries, and highlighted PHP source. Press `b` on one request and `d` on another to diff them side by side.

You can try this immediately with the included web demo:

```sh
zendtop serve examples/demo_web.php
```

### CLI scripts, queues, and tests

Prefix any PHP command with `zendtop run --`:

```sh
# Plain PHP script
zendtop run -- php index.php
zendtop run -- php scripts/import-csv.php data.csv

# Laravel
zendtop run -- php artisan queue:work --once
zendtop run -- php artisan test --filter=OrderDashboardTest

# Symfony
zendtop run -- php bin/console messenger:consume async --limit=1
zendtop run -- vendor/bin/phpunit tests/Controller/OrderControllerTest.php
```

### Production VPS and PHP-FPM

For live HTTP traffic, load the extension in PHP-FPM's `conf.d` (for example `/etc/php/8.4/fpm/conf.d/99-zendtop.ini`) with a secret trigger token. Follow the [PHP-FPM setup guide](docs/production.md) to download the extension and locate `zendtop.so` with `zendtop doctor`.

```ini
extension=/path/to/zendtop.so
zendtop.output_dir=/tmp/zendtop
zendtop.trigger=replace-with-a-random-secret
```

Create the directory so PHP-FPM can write to it, then reload PHP-FPM:

```sh
mkdir -p /tmp/zendtop
chown www-data:www-data /tmp/zendtop
chmod 750 /tmp/zendtop
```

Open a live view over SSH:

```sh
zendtop watch /tmp/zendtop
```

Trigger a single request with a header or cookie:

```sh
curl -H "X-ZendTop: replace-with-a-random-secret" https://your-site.com/slow-page
```

Or set the cookie in browser DevTools and reload the slow page:

```js
document.cookie = "zendtop=replace-with-a-random-secret; path=/";
```

Requests without the matching `X-ZendTop` header or `zendtop` cookie fail the constant-time check in `RINIT`. For those requests, `zendtop` returns `{NULL, NULL}` from its observer callback, so PHP skips profiling and writes nothing to disk. All `zendtop.*` INI directives are `PHP_INI_SYSTEM`, so `.user.ini`, `.htaccess`, and `ini_set()` cannot override your trigger or output path.

Because `zendtop.trigger` checks once per PHP request (`RINIT` and `RSHUTDOWN`), it works with PHP-FPM, Apache `mod_php`, CGI, `php -S`, and FrankenPHP classic mode. It does not fire per HTTP request inside long-lived worker loops such as Swoole, RoadRunner, or Laravel Octane. Remove old `.ztp` files from `/tmp/zendtop` or disable the `.ini` file when you finish debugging.

For production CLI jobs, cron scripts, or queue workers, you do not need to touch PHP-FPM at all:

```sh
zendtop run --summary -o prod-job.ztp -- php artisan queue:work --once
zendtop view prod-job.ztp
zendtop html prod-job.ztp -o flamegraph.html
```

### Diff two runs

Save a profile before and after a change, then compare them in the terminal or print a Markdown table for a pull request:

```sh
zendtop run -o before.ztp -- php your-script.php
# make your fix
zendtop run -o after.ztp -- php your-script.php

zendtop diff before.ztp after.ztp
zendtop diff --markdown before.ztp after.ztp
```

## Example numbers

Measured on `examples/demo_slow.php` versus `examples/demo_fast.php` (PHP 8.4.27):

| Metric | Before | After | Delta |
| :--- | ---: | ---: | ---: |
| Wall Time | 28.34ms | 3.80ms | -86.6% (7.47x faster) |
| Peak Memory | 8.02 MB | 1.44 MB | -82.0% |
| Function Calls | 7,215 | 919 | -87.3% |
| SQL Queries | 607 | 9 | -98.5% |
| SQL Time | 10.75ms | 1.21ms | -88.7% |
| N+1 Patterns | 2 | 0 | -2 |

Measure observer overhead on your own script:

```sh
zendtop bench --runs=5 -- php examples/demo_slow.php
```

## Keys

| Key | Action |
| :--- | :--- |
| `1` `2` `3` `4` or `Tab` | Switch between Overview, Flamegraph, SQL, and Diff |
| Arrow keys or `h` `j` `k` `l` | Move through diagnostics, functions, SQL queries, or flamegraph frames |
| `Enter` | Open the selected request, jump to SQL, or zoom into a flamegraph frame |
| `Backspace` or `Esc` | Zoom out or clear search |
| `m` | Switch flamegraph between Time and Memory |
| `s` | Cycle function sort column in Overview |
| `v` | Hide or show `vendor/` frames in Overview |
| `/` | Filter by name |
| `b` `d` `c` | In `serve` and `watch`, mark baseline, diff against baseline, or clear the list |
| `e` | Export standalone HTML flamegraph |
| `q` | Back to request list, or quit |

## Screenshots

| Overview | Flamegraph |
| :---: | :---: |
| ![Overview](demo/screen-1-overview.png) | ![Flamegraph](demo/screen-2-flamegraph.png) |

| SQL and N+1 | Diff |
| :---: | :---: |
| ![SQL](demo/screen-3-sql.png) | ![Diff](demo/screen-4-diff.png) |

## How it works

- `ext/zendtop.c` registers `zend_observer` callbacks for function calls and fibers, stores call trees in an open-addressed C trie, records `PDO` and `mysqli` queries with their PHP callsites, and writes `.ztp` JSON atomically at `RSHUTDOWN`.
- `src/Terminal/` talks to `ext-terminal` (`Io\Terminal\Terminal`) when available, with POSIX `stty` and Windows Console fallbacks.
- `src/Sql/QueryNormalizer.php` normalizes SQL literals and `IN (...)` lists to group repeated queries by callsite (`file:line`).
- `src/Tui/` and `src/Export/` render the terminal views, Markdown diff tables, and standalone HTML/SVG flamegraphs in plain PHP with no Composer runtime dependencies.

## Docs and AI agents

Live docs site: https://prateekbhujel.github.io/zendtop/

- [Getting started](docs/getting-started.md) for Ubuntu, Linux, macOS, and Windows setup (including `PATH` fixes and troubleshooting)
- [Real-world workflows](docs/workflows.md) for N+1 queries, queue memory spikes, PHPUnit tests, and PR diffs
- [Production VPS and PHP-FPM guide](docs/production.md) for `zendtop.trigger`, Nginx, Docker/Alpine, and security cleanup
- [Changelog](CHANGELOG.md) for release history and fixes
- [llms.txt](https://prateekbhujel.github.io/zendtop/llms.txt) and [skills/zendtop/SKILL.md](https://prateekbhujel.github.io/zendtop/SKILL.md) for coding agents (Claude Code, Codex, Cursor, Antigravity) to profile PHP apps in ~300 tokens via `--summary` and `diff --markdown` instead of scanning dozens of files

## Tests

```sh
make test
```

## License

MIT
