# zendtop

[![CI](https://github.com/prateekbhujel/zendtop/actions/workflows/ci.yml/badge.svg)](https://github.com/prateekbhujel/zendtop/actions/workflows/ci.yml)

Zero-config, low-overhead PHP profiler with a live interactive terminal flamegraph, automatic PDO SQL & N+1 detective, live PHP source preview, and PR-ready before/after diffing.

Powered by PHP's native **`zend_observer`** C API (not Xdebug) and **`ext-terminal` (`Io\Terminal`)** for native raw-mode TUI rendering (with automatic POSIX `stty` and Windows Console fallbacks on stock PHP). Supports **Linux (glibc & Alpine musl), macOS, and Windows (native cmd/PowerShell + WSL)** across **PHP 8.2-8.6**.

![zendtop interactive demo](demo/zendtop-demo.gif)

## Install

### Option 1: One-line installer (Linux / Ubuntu / macOS, puts `zendtop` on `PATH`)

```sh
curl -fsSL https://raw.githubusercontent.com/prateekbhujel/zendtop/main/install.sh | sh
```

### Option 2: Composer (global or per-project)

Global install:
```sh
composer global require prateekbhujel/zendtop
```
If your shell says `command not found: zendtop` (common on Ubuntu/Linux when Composer's global bin folder isn't in `PATH`), add it once:
```sh
export PATH="$(composer global config bin-dir --absolute --quiet):$PATH"
# Add the line above to ~/.bashrc (Ubuntu/Linux) or ~/.zshrc (macOS) to make it permanent
```

Or install per-project with zero `PATH` setup:
```sh
composer require --dev prateekbhujel/zendtop
./vendor/bin/zendtop run -- php your-script.php
```

On first `zendtop run`, it automatically downloads the matching prebuilt C extension binary from GitHub Releases (Linux glibc `x86_64`, Alpine `musl`, macOS `arm64`, Windows `x64` NTS/TS), or builds locally via `phpize`. **No `php.ini` edits required.**

### Option 3: Clone and build from source

```sh
git clone https://github.com/prateekbhujel/zendtop.git
cd zendtop
make test
./bin/zendtop run -- php examples/demo_slow.php
```

## How to Use It on Real Projects

`cd` into any PHP, Laravel, or Symfony project folder and prefix your command with `zendtop run --`:

### Plain PHP script or CLI tool
```sh
cd /path/to/my-php-project
zendtop run -- php index.php
zendtop run -- php scripts/import-csv.php data.csv
```

### Laravel (Artisan commands, Queue jobs, Route tests)
```sh
cd /path/to/laravel-app

# Profile a slow Artisan command
zendtop run -- php artisan report:generate

# Profile a single queued job
zendtop run -- php artisan queue:work --once

# Profile an HTTP controller / API endpoint via a Feature test
zendtop run -- php artisan test --filter=OrderDashboardTest
```

### Symfony (Console commands, Messenger workers, WebTestCase)
```sh
cd /path/to/symfony-app

# Profile a console command or Messenger job
zendtop run -- php bin/console app:sync-orders
zendtop run -- php bin/console messenger:consume async --limit=1

# Profile an HTTP route via PHPUnit
zendtop run -- vendor/bin/phpunit tests/Controller/OrderControllerTest.php
```

### Before vs After Diff (TUI or GitHub PR Markdown)
```sh
# 1. Capture baseline before making changes
zendtop run -o before.ztp -- php artisan report:generate

# 2. Fix the N+1 query or memory hotspot

# 3. Capture after the fix
zendtop run -o after.ztp -- php artisan report:generate

# 4. Inspect interactively in your terminal
zendtop diff before.ztp after.ztp

# 5. Print a Markdown table ready to paste into a GitHub PR
zendtop diff --markdown before.ztp after.ztp
```

### Remote server / CI / Sharing a flamegraph
```sh
# Print a clean text summary (no interactive TTY required)
zendtop run --summary -o prod-job.ztp -- php bin/console app:billing

# Open a saved profile later on your laptop
zendtop view prod-job.ztp

# Export a zero-dependency interactive HTML flamegraph to share in Slack/PRs
zendtop html prod-job.ztp -o flamegraph.html
```

## Reading the TUI in 30 Seconds

1. **Overview (`1`, default view)**: Check the 4 top KPI cards (`Wall Time`, `Peak Memory`, `SQL Queries`, `Diagnostics`).
2. **Diagnostics (top-left)**: Arrow `↓` through auto-detected `N+1`, `MEM`, and `CPU` findings. The right-hand **Inspector** highlights the exact PHP source line causing each bottleneck.
3. **Jump straight in**: Press **`Enter`** on an `N+1` finding to open **SQL (`3`)** with the normalized query + callsite code, or press **`Enter`** on a function to zoom into **Flamegraph (`2`)**.
4. **Cut framework noise**: Press **`v`** on Overview to hide `vendor/` frames so only your app code stays visible. Press **`s`** to cycle sort (`Self Time`, `Incl Time`, `Self Mem`, `Incl Mem`, `Calls`).
5. **Memory mode**: On **Flamegraph (`2`)**, press **`m`** to toggle between **Time** and **Memory Allocation** flamegraphs.

## Benchmark & Example Diff

Example output on `examples/demo_slow.php` vs `examples/demo_fast.php` (PHP 8.4.27):

| Metric | Before | After | Delta |
| :--- | ---: | ---: | ---: |
| Wall Time | 28.34ms | 3.80ms | **-86.6% (7.47x faster)** |
| Peak Memory | 8.02 MB | 1.44 MB | **-82.0%** |
| Function Calls | 7,215 | 919 | **-87.3%** |
| SQL Queries | 607 | 9 | **-98.5%** |
| SQL Time | 10.75ms | 1.21ms | **-88.7%** |
| N+1 Patterns | 2 | 0 | **-2** |

Measure observer overhead yourself on any script:

```sh
zendtop bench --runs=5 -- php examples/demo_slow.php
```

## Keybindings

| Key | Action |
| :--- | :--- |
| `1` `2` `3` `4` / `Tab` | Switch views (Overview, Flamegraph, SQL, Diff) |
| `↑` `↓` `←` `→` or `h` `j` `k` `l` | Navigate diagnostics, functions, SQL queries, or flamegraph frames |
| `Enter` | Overview: jump to SQL or zoomed Flamegraph · Flamegraph: zoom into frame |
| `Backspace` / `Esc` | Step out of zoom / reset zoom & search |
| `m` | Toggle Time vs Memory flamegraph (Flamegraph view) |
| `s` | Cycle Top Functions sort (Overview: Self Time, Incl Time, Self Mem, Incl Mem, Calls) |
| `v` | Toggle hiding `vendor/` frames in Overview |
| `/` | Live search filter |
| `e` | Export interactive standalone HTML flamegraph |
| `q` | Quit |

## Screenshots

| Overview (Diagnostics + Source) | Interactive Flamegraph + Children |
| :---: | :---: |
| ![Overview](demo/screen-1-overview.png) | ![Flamegraph](demo/screen-2-flamegraph.png) |

| SQL & N+1 Detective + Callsite Source | Before vs After Diff |
| :---: | :---: |
| ![SQL](demo/screen-3-sql.png) | ![Diff](demo/screen-4-diff.png) |

## Architecture

- **`ext/zendtop.c`**: Native C extension using `zend_observer_fcall_register`, `zend_observer_fiber_switch_register`, and `zend_observer_fiber_destroy_register`. Aggregates call trees in an O(1) open-addressed C trie (zero string hashing on the hot path), returns `{NULL, NULL}` when `ZENDTOP_OUT` is unset for zero idle overhead, and emits compact `.ztp` JSON at `RSHUTDOWN`.
- **`src/Terminal/`**: Uses `ext-terminal` (`Io\Terminal\Terminal`) when installed, with native `PosixTerminalDriver` (`stty`) and `WindowsTerminalDriver` (`sapi_windows_vt100_support` + `ext-ffi`) fallbacks.
- **`src/Sql/QueryNormalizer.php`**: Normalizes SQL literals and `IN (...)` lists and ranks `N+1`, `SLOW`, `DUP`, and `OK` query groups by PHP callsite (`file:line`).
- **`src/Tui/` & `src/Export/`**: Pure-PHP TrueColor terminal UI (`DashboardRenderer`), `MarkdownDiffExporter`, and zero-dependency SVG `HtmlFlamegraphExporter`.

## Tests

```sh
make test
```

## License

MIT
