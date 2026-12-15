# zendtop

[![CI](https://github.com/prateekbhujel/zendtop/actions/workflows/ci.yml/badge.svg)](https://github.com/prateekbhujel/zendtop/actions/workflows/ci.yml)

Zero-config, low-overhead PHP profiler with a live interactive terminal flamegraph, automatic PDO SQL & N+1 detective, live PHP source preview, and PR-ready before/after diffing.

Powered by PHP's native **`zend_observer`** C API (not Xdebug) and **`ext-terminal` (`Io\Terminal`)** for native raw-mode TUI rendering (with automatic POSIX `stty` and Windows Console fallbacks on stock PHP). Supports **Linux (glibc & Alpine musl), macOS, and Windows (native cmd/PowerShell + WSL)** across **PHP 8.2-8.6**.

![zendtop interactive demo](demo/zendtop-demo.gif)

## Why zendtop

- **Zero accounts, zero cloud, zero framework setup.** Point `zendtop run` at any plain PHP, Laravel, or Symfony CLI command and inspect immediately.
- **Native `zend_observer` C extension (`ext/zendtop.c`).** Tracks exact wall time, self time, recursion-safe inclusive time, Zend heap memory allocations (`zend_memory_usage`), and Fibers/generators/exceptions cleanly in C. When `ZENDTOP_OUT` is unset, `zendtop_fcall_init` returns `{NULL, NULL}` for zero runtime overhead.
- **Automatic SQL & N+1 Detective.** Hooks `PDO::query`, `PDO::exec`, and `PDOStatement::execute` directly inside the Zend observer, normalizes SQL literals and `IN (...)` lists, flags `N+1` / `DUP` / `SLOW` patterns, and points at the exact PHP file and line.
- **Interactive TrueColor TUI (`ext-terminal`).** 4 views built around instant clarity and live PHP source context: Overview (KPI cards, auto-detected N+1/memory/CPU diagnostics, sortable top functions, live source inspector), Interactive Flamegraph (Time & Memory toggle, direct children breakdown, call path, source), SQL & N+1 Detective, and visual Before/After Diff.
- **PR-ready Diff & Standalone HTML Export.** Paste exact speedup/memory/SQL tables straight into GitHub PRs with `zendtop diff --markdown`, or share a zero-dependency interactive SVG flamegraph with `zendtop html`.

## Quick Start

### Option 1: Install via Composer (easiest)

Global install:
```sh
composer global require prateekbhujel/zendtop
zendtop run -- php your-script.php
```

If your shell says `command not found: zendtop`, add Composer's global `bin` directory to your `PATH` (or run it directly):
```sh
export PATH="$(composer global config bin-dir --absolute --quiet):$PATH"
```

Or install per-project (no `PATH` setup needed):
```sh
composer require --dev prateekbhujel/zendtop
./vendor/bin/zendtop run -- php your-script.php
```

On first run, `zendtop` downloads the matching prebuilt extension binary from GitHub Releases (Linux glibc, Alpine musl, macOS arm64, and Windows x64 NTS/TS), or builds locally via `phpize`. No `php.ini` changes required.

### Option 2: Clone and build from source (PHP 8.2-8.6)

```sh
git clone https://github.com/prateekbhujel/zendtop.git
cd zendtop
make test
./bin/zendtop run -- php examples/demo_slow.php
```

Save a `.ztp` profile and standalone HTML flamegraph:

```sh
./bin/zendtop run -o before.ztp --html=flame.html -- php examples/demo_slow.php
./bin/zendtop run -o after.ztp -- php examples/demo_fast.php
```

### 3. Diff before vs after (TUI or GitHub PR Markdown)

```sh
# Interactive terminal diff view
./bin/zendtop diff before.ztp after.ztp

# Copy-paste Markdown table for a PR description
./bin/zendtop diff --markdown before.ztp after.ztp
```

Example output on `examples/demo_slow.php` vs `examples/demo_fast.php` (PHP 8.4.27):

| Metric | Before | After | Delta |
| :--- | ---: | ---: | ---: |
| Wall Time | 28.34ms | 3.80ms | **-86.6% (7.47x faster)** |
| Peak Memory | 8.02 MB | 1.44 MB | **-82.0%** |
| Function Calls | 7,215 | 919 | **-87.3%** |
| SQL Queries | 607 | 9 | **-98.5%** |
| SQL Time | 10.75ms | 1.21ms | **-88.7%** |
| N+1 Patterns | 2 | 0 | **-2** |

### 4. Measure observer overhead yourself

```sh
./bin/zendtop bench --runs=7 -- php examples/demo_slow.php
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

- **`ext/zendtop.c`**: C extension using `zend_observer_fcall_register`, `zend_observer_fiber_switch_register`, and `zend_observer_fiber_destroy_register`. Aggregates call trees in an O(1) open-addressed C trie (zero string hashing on the hot path) and emits compact `.ztp` JSON at `RSHUTDOWN`.
- **`src/Terminal/NativeTerminalDriver.php`**: Uses `ext-terminal` (`Io\Terminal\Terminal`) for native raw mode, truecolor detection, and low-level key/resize handling, with `PosixTerminalDriver` fallback.
- **`src/Sql/QueryNormalizer.php`**: Normalizes SQL literals and `IN (...)` lists and ranks `N+1`, `SLOW`, `DUP`, and `OK` query groups by callsite.
- **`src/Tui/` & `src/Export/`**: Pure-PHP TrueColor terminal renderer (`DashboardRenderer`), `MarkdownDiffExporter`, and zero-dependency SVG `HtmlFlamegraphExporter`.

## Tests

```sh
./tests/run_tests.php
```

## License

MIT
