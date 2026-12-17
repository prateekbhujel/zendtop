# Changelog

All notable changes to `zendtop` are documented in this file.

## [Unreleased]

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
