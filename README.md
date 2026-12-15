# zendtop

Zero-config, low-overhead PHP profiler with a live interactive terminal flamegraph, automatic PDO SQL & N+1 detective, and PR-ready before/after diffing.

Powered by PHP's native **`zend_observer`** C API (not Xdebug) and **`ext-terminal` (`Io\Terminal`)** for native raw-mode TUI rendering (with automatic POSIX `stty` fallback on stock PHP).

![zendtop interactive demo](demo/zendtop-demo.gif)

## Why zendtop

- **Zero accounts, zero cloud, zero framework setup.** Point `zendtop run` at any plain PHP, Laravel, or Symfony CLI command and inspect immediately.
- **Native `zend_observer` C extension (`ext/zendtop.c`).** Tracks exact wall time, self time, recursion-safe inclusive time, Zend heap memory allocations (`zend_memory_usage`), and Fibers/generators/exceptions cleanly in C. When `ZENDTOP_OUT` is unset, `zendtop_fcall_init` returns `{NULL, NULL}` for zero runtime overhead.
- **Automatic SQL & N+1 Detective.** Hooks `PDO::query`, `PDO::exec`, and `PDOStatement::execute` directly inside the Zend observer, normalizes SQL literals and `IN (...)` lists, flags `N+1` / `DUP` / `SLOW` patterns, and points at the exact PHP file and line.
- **Interactive TrueColor TUI (`ext-terminal`).** 4 views: Flamegraph (zoom, search, Time/Memory toggle), sortable Hotspots, SQL & N+1 Detective, and visual Before/After Diff.
- **PR-ready Diff & Standalone HTML Export.** Paste exact speedup/memory/SQL tables straight into GitHub PRs with `zendtop diff --markdown`, or share a zero-dependency interactive SVG flamegraph with `zendtop html`.

## Quick Start

### 1. Build the C extension (PHP 8.2–8.5)

```sh
./scripts/build-ext.sh
./bin/zendtop doctor
```

### 2. Profile any PHP command

```sh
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
| Wall Time | 28.25ms | 4.03ms | **-85.7% (7.02x faster)** |
| Peak Memory | 8.02 MB | 1.44 MB | **-82.0%** |
| Function Calls | 8,752 | 919 | **-89.5%** |
| SQL Queries | 2,144 | 9 | **-99.6%** |
| SQL Time | 10.72ms | 1.27ms | **-88.2%** |
| N+1 Patterns | 5 | 0 | **-5** |

### 4. Measure observer overhead yourself

```sh
./bin/zendtop bench --runs=7 -- php examples/demo_slow.php
```

## Keybindings

| Key | Action |
| :--- | :--- |
| `1` `2` `3` `4` / `Tab` | Switch tabs (Flamegraph, Hotspots, SQL & N+1, Diff) |
| `↑` `↓` `←` `→` or `h` `j` `k` `l` | Navigate flamegraph frames or table rows |
| `Enter` / `Backspace` / `Esc` | Zoom into frame / step out / reset zoom & search |
| `m` | Toggle Time vs Memory allocation flamegraph |
| `s` | Cycle Hotspot sort column (Self Time, Incl Time, Self Mem, Incl Mem, Calls) |
| `/` | Live search filter (highlights matching flamegraph spans in cyan) |
| `e` | Export interactive standalone HTML flamegraph |
| `q` | Quit |

## Screenshots

| Interactive Flamegraph | Memory Allocation Flamegraph |
| :---: | :---: |
| ![Flamegraph](demo/screen-1-flamegraph.png) | ![Memory](demo/screen-2-memory.png) |

| SQL & N+1 Detective | Before vs After Diff |
| :---: | :---: |
| ![SQL N+1](demo/screen-3-sql-n1.png) | ![Diff](demo/screen-4-diff.png) |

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
