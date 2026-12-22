# Changelog

All notable changes to `zendtop` are documented in this file.

## [Unreleased]

- Fixed HTTP estimates and source links when several lines call the same endpoint or one request runs inside another.
- Capture parallel `curl_multi_*` calls (including handles added before `zendtop_start()` in worker mode) and count overlapping HTTP time once per process.
- Show the slowest `session_start()` call and its source line under `SESS`.
- Profile one job at a time with `zendtop.worker=1`, `zendtop_start()` and `zendtop_stop()`. ([#7](https://github.com/prateekbhujel/zendtop/issues/7))
- Added `zendtop check` for CI/CD budgets and baseline regression gates (`--no-n1`, `--no-http-loops`, `--max-sql`, `--max-http`, `--max-mem`, `--max-wall`, delta flags, and `--markdown`) with identity-based loop matching, incomplete-capture guards, sampled-memory detection, and high-precision failure reporting.
- Captured SQL database driver identity (`sqlite`, `mysql`, `pgsql`, `pdo`), PDOStatement first-class callables / `Closure::fromCallable`, PostgreSQL `pg_prepare`/`pg_execute` and async `pg_send_*` dispatches, and checked `mysqli_stmt::prepare` return values before updating statement metadata.
- Recorded originating call nodes (`node`) and process boundaries on SQL and HTTP events so diagnostics trace the actual caller path and separate processes do not merge into false N+1 loops; kept recording SQL, HTTP, session, and transaction hooks even when `zendtop.max_nodes` is hit.
- Tracked PDO transactions (`PDO::beginTransaction`, `commit`, `rollBack`) to flag external HTTP calls inside open transactions (`TX`) and added changed SQL writes (`INSERT`/`UPDATE`/`DELETE`) plus transaction-HTTP counts to `zendtop diff` (TUI, Markdown, and HTML).
- Added `zendtop.redact_sql` (`PHP_INI_SYSTEM`) to strip SQL literals and comments at capture time and stripped query strings/fragments from captured `http_uri` values.
- Hardened CLI and TUI UX: exit `2` on unknown commands, preserve explicit `/path/to/php` executables, verify extension loadability in `zendtop doctor`, fail `zendtop bench` on non-zero child exits, discard `/favicon.ico` noise in `zendtop serve`, preserve selection and distinguish same-second requests in `WatchApp`, and export diff reports to distinct timestamped HTML files.
- Added interactive A/B terminal menus for bare `zendtop`, `zendtop check` without flags, and missing file prompts on `run`/`view`/`diff`, plus optional `zendtop.json` config so `zendtop check` runs with zero flags locally and in CI.

## [0.2.4] - 2026-12-20

Hardens terminal, INI, and Markdown output against injection and adds production capture limits and sequential HTTP savings.

### Security

- Stripped ANSI/OSC escape sequences and C0/C1 control characters from profile metadata, SQL/HTTP labels, window titles, and source snippets before rendering to terminals or Markdown reports.
- Stripped newlines, quotes, and NUL bytes when generating temporary PHP INI files and `-d` flags in `zendtop run` and `zendtop serve`.
- Escaped backticks, newlines, and pipes in Markdown diff headers and function tables so untrusted request URIs cannot break out of inline code spans.

### Profiling and watch

- Added `PHP_INI_SYSTEM` capture controls: `zendtop.sample_rate`, `zendtop.min_wall_ms`, `zendtop.max_nodes` (with `nodes_dropped`), and `zendtop.max_files` ring-buffer pruning on `output_dir`.
- Added `zendtop.app` tagging, multi-directory `zendtop watch <dir1> [dir2 ...]`, and `a` app filtering inside `watch`.
- Detected back-to-back sequential outgoing HTTP calls and reported estimated parallel time and savings in Overview (`SEQ`), CLI `--summary`, and the HTML I/O Waterfall.
- Diffs now show both call counts with `n/a` delta when comparing runs that traced different PHP internals.

[Full diff](https://github.com/prateekbhujel/zendtop/compare/v0.2.3...v0.2.4)

## [0.2.3] - 2026-12-20

Garbage collection now has its own frame in the flamegraph. You can see what PHP collected and compare GC time across runs. [#6](https://github.com/prateekbhujel/zendtop/issues/6)

- Press `3` to see SQL and outgoing HTTP calls together.
- Compare CPU and wall time, sort by net memory, or see how much time PHP spent compiling files.
- Failed exports and dropped events are now visible.

[Explore the orders demo](https://prateekbhujel.github.io/zendtop/demo/flamegraph.html) · [Install or upgrade](https://prateekbhujel.github.io/zendtop/getting-started/)

## [0.2.2] - 2026-12-19

Tested across Laravel 9 to 13, Symfony 8 (Doctrine + Twig), and WordPress 7.

### Profiling and frameworks

- Added `--internals=<csv>` and `zendtop.internals` (`PHP_INI_SYSTEM`) to trace selected internal PHP functions (exact names, `prefix*`, or `Class::method`) without `--all-internals` overhead.
- Profiles now record `internals_mode`, `extra_internals`, and `unobserved_internals_attribution` (`caller_self`), and `--summary` prints an `Internals:` line.
- Added faster function lookup in `ext/zendtop.c` for named user functions and methods, plus thread-safe ZTS output filenames (for Windows XAMPP/Laragon Apache `mod_php` TS).
- Added SQL capture for native `SQLite3`, `mysqli::multi_query`, and `pg_query` / `pg_query_params`.
- Resolved compiled Laravel Blade views (`.blade.php`) and Twig templates (`.html.twig` with mapped lines) in SQL and Diagnostics, and skipped Doctrine ORM `Proxies/` in SQL caller attribution.
- Stopped flagging transaction/session control statements (`BEGIN`, `COMMIT`, `ROLLBACK`, `SAVEPOINT`, `PRAGMA`, `SET`) as `N+1` or `DUP`, shortened PHP 8.4+ file-level closure paths, and included WordPress `/wp-includes/` in the `v` ("App Only") filter.

### Server, CLI, and security

- `zendtop serve` now serves Laravel `public/storage` symlinks while blocking path traversal and symlinked `.php` execution outside the document root, uses a `0700` temp directory, and cleans up cleanly on `SIGINT`/`SIGTERM`.
- Enforced `PHP_INI_SYSTEM` precedence over `ZENDTOP_OUT`, `ZENDTOP_ALL_INTERNALS`, and `ZENDTOP_INTERNALS` env vars, added `O_NOFOLLOW` and write-error cleanup in the native writer, and reused destroyed fiber stack slots.
- `zendtop doctor` now prints the loaded `php.ini` path.
- Refreshed `SourceSnippet` cache on file edits, pruned deleted `.ztp` files from `WatchApp::$seenFiles`, and tightened TUI/CLI copy and documentation (including Laravel Herd, Laragon, and XAMPP guides).
- Organized tests into PHPUnit suites under `tests/` while keeping zero-dependency `make test` / `php tests/run_tests.php`.

[Full diff](https://github.com/prateekbhujel/zendtop/compare/v0.2.1...v0.2.2)

## [0.2.1] - 2026-12-17

This release makes it easier to follow a slow request from PHP-FPM to the application code that issued a query. CLI profiles now include PHP child processes, so a command such as `php artisan test` also shows work done by the test runner.

### Profiling

- PHP-FPM profiles keep the requested URI and script path, even when every route goes through `index.php`.
- SQL results point to the nearest application frame above database wrappers in `vendor/` or `wp-includes/`. Prepared mysqli statements are now captured too.
- Query grouping preserves double-quoted and backtick identifiers. Queries containing binary data produce valid JSON profiles.
- Includes, closures, first-class callables and `__call` keep separate timings when PHP reuses memory. Resuming a generator no longer increments its call count.
- `zendtop run` merges child profiles into one file and handles `php -n` when the CLI already loads the extension.

### Terminal and web server

- Built-in terminal drivers handle native keyboard input, resizing and terminal restoration on Windows and Unix. The interface fits 80×22 terminals and falls back to 256 colors where needed.
- `zendtop watch` keeps lightweight summaries and loads full profiles on demand.
- `zendtop serve` profiles directory indexes with or without a trailing slash, skips static files and reports an occupied port at startup.
- HTML flamegraphs support deeply nested calls. The [documentation](https://prateekbhujel.github.io/zendtop/) includes a new demo and setup guides.

### Installation and upgrades

- Downloads of prebuilt extensions are checked against `SHA256SUMS.txt`. Profiles record the runtime PHP version.
- Fixed rebuilds on Apple Silicon, Windows paths containing `~`, server shutdown on Windows and startup without mbstring or ctype.
- **For server deployments**, set `zendtop.*` directives in the system PHP configuration. Per-directory overrides and `ini_set()` no longer change them.
- New Unix profiles, including merged profiles, use mode `0640` or stricter according to the process umask.
- HTML exports omit raw SQL samples. Review normalized SQL, comments and request URLs for sensitive data before sharing an export.

[Full diff](https://github.com/prateekbhujel/zendtop/compare/v0.2.0...v0.2.1)

## [0.2.0] - 2026-12-15

### Added
- `zendtop serve` for live local HTTP request profiling with automatic `public/` detection.
- `zendtop watch` for live tailing of `zendtop.output_dir` profiles over SSH or locally.
- Production `zendtop.trigger` gating via `X-ZendTop` header or `zendtop` cookie with constant-time comparison.
- Initial `mysqli::query` / `mysqli_query` SQL capture and Alpine `musl` + Windows prebuilt binaries.

## [0.1.1] - 2026-12-15

### Added
- One-line `install.sh` installer for Linux and macOS.
- `curl` CLI fallback when `allow_url_fopen` is disabled.

## [0.1.0] - 2026-12-15

### Added
- Initial `zend_observer` C profiler extension (`ext/zendtop.c`) for PHP 8.2 through 8.6.
- Interactive terminal UI with Overview, Flamegraph (Time and Memory), SQL & N+1 Detective, and Diff tabs.
- Standalone HTML/SVG flamegraph export and PR-ready Markdown diff output.
