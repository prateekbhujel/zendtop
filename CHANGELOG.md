# Changelog

All notable changes to `zendtop` are documented in this file.

## [Unreleased]

## [0.2.1] - 2026-12-17

### Security
- Changed all `zendtop.*` INI settings (`zendtop.output`, `zendtop.output_dir`, `zendtop.trigger`, `zendtop.all_internals`) to `PHP_INI_SYSTEM` so `.user.ini`, `.htaccess`, and `ini_set()` cannot override a server's trigger secret or output path.
- Removed the unused raw SQL `sample` field from exported HTML flamegraphs so literal values (emails, tokens, passwords) never leak into shared `.html` files.
- Enforced `SHA256SUMS.txt` verification via `hash_equals()` when auto-downloading prebuilt `.so` and `.dll` binaries from GitHub Releases.
- Created `.ztp` profiles with mode `0640` and `O_EXCL` on Unix.

### Fixed
- Fixed function identity aliasing when PHP reuses `zend_function *` memory addresses across `include`d files, recreated closures, and `__call` trampolines (with OPcache both on and off).
- Fixed PHP-FPM (`fpm-fcgi`) request metadata capture so `http_uri` records the real `REQUEST_URI` instead of `SCRIPT_NAME` (`/index.php`) and `script` is preserved before FPM frees `path_translated`.
- Fixed SQL callsite attribution to skip `/vendor/` and `/wp-includes/` database wrappers (Laravel Eloquent, WordPress `wpdb`, Doctrine) and blame the nearest application frame.
- Fixed SQL query normalization to preserve double-quoted and backtick identifiers (for example `"users"` vs `"posts"`) instead of collapsing them to `?`.
- Fixed generator call counts so a generator invoked once and resumed 1,000 times counts as 1 call while keeping all CPU and memory totals intact.
- Fixed `zendtop run` to profile spawned PHP child processes (such as `php artisan test` running PHPUnit) via `PHP_INI_SCAN_DIR` and merge them into a single `.ztp` profile.
- Fixed non-UTF-8 / binary bytes in SQL queries so profiles always emit valid UTF-8 JSON and never corrupt `.ztp` files.
- Fixed HTML flamegraph export on deep recursion (300+ frames) by emitting flat nodes and rendering iteratively in JS.
- Fixed `zendtop watch` memory usage when opening directories with hundreds of profiles by keeping lightweight summaries in RAM and loading full profiles on demand (600 profiles now retain ~0.2 MB instead of 472 MB).
- Fixed `zendtop serve` routing for subdirectories such as `/admin/` and `/wp-admin/`, and skipped writing `.ztp` profiles for static files (`.css`, `.js`, images).
- Fixed stock Windows PHP crashes when `ext-mbstring` or `ext-ctype` are not enabled, and quoted `-d` INI paths so Windows 8.3 short paths containing `~` parse cleanly.
- Fixed Windows `zendtop serve` child process cleanup on exit and `mode con` scrollback buffer (`Lines: 9001`) height clamping.
- Fixed TUI color rendering in non-TrueColor terminals (such as macOS Terminal.app) with an automatic 256-color palette fallback, removed leaked background cells, improved contrast across theme and flamegraph bars, and fixed `80x24` / `80x22` clipping across all views.
- Fixed prebuilt binaries reporting CI's build-time `PHP_VERSION` instead of runtime `PHP_VERSION`.
- Fixed `zendtop build` on Apple Silicon: rebuilding over an already-loaded `zendtop.so` made macOS kill PHP with `SIGKILL`; the build now replaces the file and ad-hoc signs it.

### Added
- Built-in native C terminal driver (`ext/zendtop_tty.h`: `zendtop-win32` on Windows and `zendtop-tty` on POSIX) with raw arrow keys, `SIGWINCH` / Win32 resize events, UTF-8 console output (`SetConsoleOutputCP(65001)`), and automatic terminal restoration in `RSHUTDOWN`.
- Full `mysqli` prepared statement SQL capture (`mysqli::prepare`, `mysqli_prepare`, `mysqli_stmt::prepare`, `mysqli_stmt::execute`, `mysqli::execute_query`, and procedural equivalents).
- `zendtop_discard()` C function for discarding unwanted profiles (used by `zendtop serve` on static assets).
- Synchronized terminal rendering (`?2026h`/`?2026l`), graceful small-terminal notice below `80x22`, and `PageUp`/`PageDown`/`Home`/`End`/`Shift+Tab` navigation.
- GitHub Pages documentation site (`docs/`, `llms.txt`, `skills/zendtop/SKILL.md`).
- This changelog, and release notes generated from it by the release workflow.

### Changed
- Refreshed README and docs demo GIF and screenshots (live `zendtop serve` capture, high-contrast UI) and removed the 1 MB `demo/zendtop-demo.mp4` from the repository.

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
