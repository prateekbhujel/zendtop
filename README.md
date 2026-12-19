# zendtop

[![CI](https://github.com/prateekbhujel/zendtop/actions/workflows/ci.yml/badge.svg)](https://github.com/prateekbhujel/zendtop/actions/workflows/ci.yml)

Terminal profiler for PHP 8.2 through 8.6 built on `zend_observer`. Captures function wall time, Zend heap allocations, and SQL queries (`PDO`, `mysqli`, `SQLite3`, `pg_query`) with PHP callsites, then opens a live request stream, flamegraph, N+1 table, and source view in your terminal.

Runs on Linux (glibc and Alpine musl), macOS, and Windows (NTS and TS). Ships with native C terminal input/resize (`zendtop-tty` / `zendtop-win32`), uses `ext-terminal` when installed, and has no Composer runtime dependencies.

![zendtop demo](demo/zendtop-demo.gif)

[Docs](https://prateekbhujel.github.io/zendtop/) · [Releases](https://github.com/prateekbhujel/zendtop/releases/latest) · [Packagist](https://packagist.org/packages/prateekbhujel/zendtop)

## Install

Linux and macOS (standalone install into `~/.zendtop`, no Composer required):

```sh
curl -fsSL https://raw.githubusercontent.com/prateekbhujel/zendtop/main/install.sh | sh
```

Per-project with Composer (Windows, Linux, and macOS):

```sh
composer require --dev prateekbhujel/zendtop
./vendor/bin/zendtop serve
```

Or global Composer install (`export PATH="$(composer global config bin-dir --absolute --quiet):$PATH"` if `zendtop` is not found):

```sh
composer global require prateekbhujel/zendtop
```

First run downloads the matching prebuilt C extension binary from GitHub Releases and verifies it against `SHA256SUMS.txt`, or builds locally with `phpize`. No `php.ini` edits needed for local use.

From source:

```sh
git clone https://github.com/prateekbhujel/zendtop.git
cd zendtop
make test
./bin/zendtop run -- php examples/demo_slow.php
```

## Usage

### Local web apps (`serve`)

Run from inside any Laravel, Symfony, WordPress, or plain PHP project:

```sh
zendtop serve
```

Serves `public/` if present (otherwise the current directory) on `http://127.0.0.1:8000` (`--port=8080`, `--docroot=web`). Static files are skipped. Press `Enter` on any request to inspect its flamegraph, SQL N+1s (with compiled Blade and Twig template resolution), and source. Press `b` then `d` on another request to diff live.

Using Laravel Herd, Laragon, or XAMPP? See the [local stack guide](docs/getting-started.md#laravel-herd-laragon-and-xampp).

### CLI scripts, queues, and tests (`run`)

```sh
zendtop run -- php index.php
zendtop run -- php artisan queue:work --once
zendtop run -- php artisan test --filter=OrderDashboardTest
zendtop run -- php bin/console messenger:consume async --limit=1
zendtop run -- vendor/bin/phpunit tests/Controller/OrderControllerTest.php
```

Pass `--summary` for plain text output, or `--internals=ob_start,ob_get_clean` (supports `prefix*` and `Class::method`) to measure specific internal PHP functions without `--all-internals` overhead.

### Production VPS and PHP-FPM (`watch`)

Load `zendtop.so` in PHP-FPM's `conf.d` with a secret trigger (see [docs/production.md](docs/production.md)):

```ini
extension=/usr/local/lib/zendtop.so
zendtop.output_dir=/tmp/zendtop
zendtop.trigger=replace-with-a-random-secret
```

Watch live over SSH and trigger one request with a header or cookie:

```sh
zendtop watch /tmp/zendtop
curl -H "X-ZendTop: replace-with-a-random-secret" https://your-site.com/slow-page
```

Untriggered requests fail the constant-time check in `RINIT`, return `{NULL, NULL}` from `zend_observer`, and write nothing to disk. All `zendtop.*` INI directives are `PHP_INI_SYSTEM`. Works with PHP-FPM, Apache `mod_php`, CGI, `php -S`, and FrankenPHP classic mode (not long-lived worker loops like Octane/RoadRunner/Swoole yet).

### Diff and HTML export

```sh
zendtop run -o before.ztp -- php your-script.php
zendtop run -o after.ztp -- php your-script.php
zendtop diff before.ztp after.ztp
zendtop diff --markdown before.ztp after.ztp
zendtop html before.ztp -o flamegraph.html
```

## Keys

| Key | Action |
| :--- | :--- |
| `1` `2` `3` `4` / `Tab` | Switch tabs (Overview, Flamegraph, SQL, Diff) |
| Arrows / `h` `j` `k` `l` | Navigate lists or flamegraph frames |
| `Enter` | Inspect request, jump to SQL, or zoom flamegraph frame |
| `Backspace` / `Esc` | Zoom out or clear filter |
| `m` | Toggle Time / Memory in Flamegraph |
| `s` | Cycle sort column in Overview |
| `v` | Toggle `vendor/` and `wp-includes/` frames |
| `/` | Filter by name |
| `b` `d` `c` | Mark baseline, diff, or clear list in `serve`/`watch` |
| `e` | Export standalone HTML flamegraph |
| `q` | Back or quit |

## Screenshots

| Overview | Flamegraph |
| :---: | :---: |
| ![Overview](demo/screen-1-overview.png) | ![Flamegraph](demo/screen-2-flamegraph.png) |

| SQL and N+1 | Diff |
| :---: | :---: |
| ![SQL](demo/screen-3-sql.png) | ![Diff](demo/screen-4-diff.png) |

## Docs

- [Getting started](docs/getting-started.md) (Linux, macOS, Windows, Herd, Laragon, XAMPP)
- [Workflows](docs/workflows.md) (N+1 queries, memory spikes, `--internals`, PR diffs)
- [Production VPS and PHP-FPM](docs/production.md) (`zendtop.trigger`, Alpine/Docker, security)
- [Changelog](CHANGELOG.md)
- AI agents: [llms.txt](https://prateekbhujel.github.io/zendtop/llms.txt) and [SKILL.md](https://prateekbhujel.github.io/zendtop/SKILL.md)

## Contributing and security

Issues and pull requests are welcome. See [CONTRIBUTING.md](CONTRIBUTING.md) to build and run the test suite (`make test` or `composer test`).

For security reports or private questions, see [SECURITY.md](SECURITY.md) or email `prateekbhujelpb@gmail.com`.

## License

MIT
