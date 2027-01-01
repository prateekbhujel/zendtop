# Changelog

All notable changes to `zendtop` are documented in this file.

## [0.4.4] - 2027-01-01

Adds non-interactive local HTTP route profiling (`zendtop request`), file-scoped `zendtop check` filtering (`--only-under` / `--exclude-file`), opt-in Redis Streams consumer group profiling (`--redis-streams`), and fixes 19 bugs across SQL `EXPLAIN`, Redis batches, `scale`, `diff --json`, worker leak detection, `max_files` rotation, TUI `watch`, and the local Web UI.

### CLI, HTTP route profiling, and Redis Streams

- Added `zendtop request` to profile one local HTTP route non-interactively (starting an ephemeral `php -S`, forwarding method, headers, cookies, and body, saving one `.ztp` profile, and cleaning up automatically) and added `--only-under` / `--exclude-file` filters to `zendtop check`. ([#89](https://github.com/prateekbhujel/zendtop/pull/89))
- Added opt-in Redis Streams consumer group profiling via `--redis-streams` (`zendtop.redis_streams=1`) covering `XREADGROUP`, `XPENDING`, and `XACK` with blocking timeout (`[WAIT]`) vs error (`[FAIL]`) separation and zero key or payload capture. ([#90](https://github.com/prateekbhujel/zendtop/pull/90))
- Tightened `.gitattributes` archive exports, refreshed CLI help, docs, favicons, and `CaptureStore` previous-second verification. ([#91](https://github.com/prateekbhujel/zendtop/pull/91))

### SQL EXPLAIN, Redis, and C extension fixes

- Probed distinct parameter and literal plan discriminants per query template with per-template plan deduplication so partial-index scans are caught regardless of execution order, and replaced persisted `PDOStatement` bind snapshots on `execute(array)` calls (active and idle) to match PDO semantics. ([#81](https://github.com/prateekbhujel/zendtop/issues/81), [#101](https://github.com/prateekbhujel/zendtop/issues/101))
- Stripped leading UTF-8 BOMs from SQL strings across `EXPLAIN`, transaction tracking, query normalization, and diagnostics; emitted per-connection IDs on SQL events so distinct tenant connections do not collapse into duplicate-read or N+1 advice; and tracked SQL-initiated PDO transactions (`BEGIN DEFERRED TRANSACTION`, `COMMIT`, `ROLLBACK`) for HTTP and Redis TX warnings. ([#85](https://github.com/prateekbhujel/zendtop/issues/85), [#92](https://github.com/prateekbhujel/zendtop/issues/92), [#102](https://github.com/prateekbhujel/zendtop/issues/102))
- Kept outer `phpredis` pipelines alive across nested `multi()`/`exec()` blocks with full outer latency attribution, detected failed commands inside `pipeline()`/`multi()` replies without false positives on cache misses, observed `Redis::keys()` / `Redis::getKeys()` as `KEYS`, and switched capture filenames to microsecond timestamps with `mtime`-based `max_files` pruning that keeps the newly written profile. ([#82](https://github.com/prateekbhujel/zendtop/issues/82), [#96](https://github.com/prateekbhujel/zendtop/issues/96), [#98](https://github.com/prateekbhujel/zendtop/issues/98), [#99](https://github.com/prateekbhujel/zendtop/issues/99))

### Scale, diff, leaks, watch, and Web UI fixes

- Checked HTTP and Redis hotspots under `scale --no-quadratic`, tightened rate-growth thresholds so close sample sizes (such as `10,15,20`) classify exact `O(N^2)` accurately, included `before.dropped`, `after.dropped`, and `partial_capture` in `diff --json`, and routed the `--html` write notice to `STDERR` when `--json` is set. ([#83](https://github.com/prateekbhujel/zendtop/issues/83), [#84](https://github.com/prateekbhujel/zendtop/issues/84), [#87](https://github.com/prateekbhujel/zendtop/issues/87), [#93](https://github.com/prateekbhujel/zendtop/issues/93))
- Used settled post-GC heap floors and monotonic suffix detection in `WorkerLeakAnalyzer` so an early transient payload spike does not hide a sustained worker leak. ([#100](https://github.com/prateekbhujel/zendtop/issues/100))
- Fixed `WatchApp` numeric app filter cycling and refreshed-file ordering so updated files are not evicted at the 200-entry cap; resolved relative watch directories against caller cwd in `WebUiProcess`, surfaced `[XDUP]` badges in Web UI Recent Requests and report I/O warnings, and guarded the `p` keyboard shortcut off baseline and compare views. ([#86](https://github.com/prateekbhujel/zendtop/issues/86), [#88](https://github.com/prateekbhujel/zendtop/issues/88), [#94](https://github.com/prateekbhujel/zendtop/issues/94), [#95](https://github.com/prateekbhujel/zendtop/issues/95), [#97](https://github.com/prateekbhujel/zendtop/issues/97))

[Full diff](https://github.com/prateekbhujel/zendtop/compare/v0.4.3...v0.4.4)

## [0.4.3] - 2026-12-30

Adds agent-friendly CLI views and structured JSON output, separates execution time from PHP file compilation, detects cross-callsite duplicate SQL reads (`[XDUP]`), unifies the docs, Web UI, HTML reports, terminal TUI, and logos around the new crimson ink design, and fixes runtime, TTY, watch, and SQL `EXPLAIN` bugs across Linux, macOS, and Windows.

### CLI, diagnostics, and agent workflows

- Added non-TTY `--tab=overview|sql|flame`, `--json` output for `view`, `run`, `check`, and `diff`, `--app-log` / `--quiet-app` stdout separation, userland `[APP]` hotspots alongside `[HOT]` functions, SQL finding overflow counts, line-number preservation on truncated paths, offending `EXPLAIN` step details in `check --verbose`, and `.ztp` JSON schema documentation in `llms.txt` and `skills/zendtop/SKILL.md`. ([#55](https://github.com/prateekbhujel/zendtop/issues/55), [#57](https://github.com/prateekbhujel/zendtop/issues/57), [#63](https://github.com/prateekbhujel/zendtop/issues/63), [#64](https://github.com/prateekbhujel/zendtop/issues/64), [#66](https://github.com/prateekbhujel/zendtop/issues/66), [#67](https://github.com/prateekbhujel/zendtop/issues/67), [#68](https://github.com/prateekbhujel/zendtop/issues/68))
- Separated execution time (`Wall - Compile`) from PHP file compile time across CLI `--summary`, `--json`, Markdown diffs, TUI diffs, and HTML/Web UI comparisons, omitting exec deltas when compile timing is missing, nodes were dropped, or multi-process timings overlap. ([#59](https://github.com/prateekbhujel/zendtop/issues/59))
- Added cross-callsite duplicate SQL read detection (`[XDUP]`) across `--summary`, SQL views, and diagnostics when identical cacheable read queries run from multiple source files/lines in one process, while skipping redacted SQL, parameterized statements, writes, locking reads, and truncated queries. ([#65](https://github.com/prateekbhujel/zendtop/issues/65))

### Ink UX across Terminal, Web UI, HTML reports, and Docs

- Added shared `src/Export/assets/ink.css` styling (`#fa304b` crimson ink marks, grained meters, diagonal hatched tracks, and active tab underlines) across the docs homepage, offline HTML exports, and live Web UI, including relative wall-time meters in the Web UI request list.
- Aligned the terminal TUI with the ink design: updated crimson accents to `#fa304b`, added crimson-stamped `zendtop` via SGR reverse video (`Ansi::brand()`) while preserving transparent dark/light and 256-color terminal support, switched progress/anatomy bars to stippled `▓` fills over dim `╱` diagonal tracks with underlined active tabs, and added inline wall-time meters in `WatchApp` on wide terminals (`>= 110` cols).
- Updated brand SVG logos (`demo/icon.svg`, `demo/logo-banner.svg`, `demo/logo-dark.svg`, `demo/logo-light.svg`), regenerated all 8 Web/HTML and PTY terminal screenshots plus `demo/zendtop-demo.gif`, and refreshed the interactive Laravel 13 HTML demos.

### C extension, Windows/POSIX TTY, Watch, and EXPLAIN fixes

- Fixed Windows VT input parsing, lost `ESC` follow-ups, console resize drops, partial writes, and Windows FFI driver delegation (`ext/zendtop_tty.h`, `ZendTopTerminalDriver`), avoided `stream_select()` on Windows `proc_open` pipes in `WebUiProcess`, fixed POSIX stdin EOF spinning at 100% CPU, and fixed `sapi_getenv()` return type compatibility for PHP 8.7 (`ext/zendtop.c`).
- Fixed sampler signal deferral and `run` `SIGTERM` forwarding, prevented SQLite3 authorizer callbacks from running twice during automatic `EXPLAIN`, removed the 20-level PostgreSQL JSON plan depth limit, and refined PostgreSQL `--no-full-scans` checks for tiny/RLS tables. ([#54](https://github.com/prateekbhujel/zendtop/issues/54), [#56](https://github.com/prateekbhujel/zendtop/issues/56), [#73](https://github.com/prateekbhujel/zendtop/issues/73))
- Fixed `WatchApp` and `CaptureStore` same-second capture starvation across multi-app directories, replaced-file refresh on same-size/same-second overwrites, unbounded `seqByPath` growth during capture rotation, and dropped an undeclared `ext-ctype` dependency in CLI port/scale parsing. ([#60](https://github.com/prateekbhujel/zendtop/issues/60), [#61](https://github.com/prateekbhujel/zendtop/issues/61), [#62](https://github.com/prateekbhujel/zendtop/issues/62))

[Full diff](https://github.com/prateekbhujel/zendtop/compare/v0.4.2...v0.4.3)

## [0.4.2] - 2026-12-28

Unifies the Web UI, HTML exports, and TUI around an obsidian and crimson theme, hardens Windows (ConPTY and Git Bash) and cross-distro Linux compatibility (glibc 2.34+ and ARM64), fixes runtime correctness issues across `EXPLAIN`, `scale`, and `leaks`, and makes agent files opt-in in `install.sh`.

### Terminal, Web UI, and demos

- Aligned the local browser UI and offline HTML reports on an obsidian and crimson palette (`#0a0a0d` / `#e0243c`) while keeping flamegraph bars calm and light mode and mobile (`390px`) readable. ([#29](https://github.com/prateekbhujel/zendtop/issues/29))
- Removed solid full-screen background fills from the TUI (`Theme::BG = null`) and switched primary text to default terminal foreground (`\e[39m`) with dark/light-balanced RGB accents so the terminal UI adapts to any terminal theme. ([#30](https://github.com/prateekbhujel/zendtop/issues/30))
- Added gzip responses in `WebUiServer`, debounced flamegraph search on large profiles, progressive Classes paging, crimson `HTTP 500` / `ERR 500` badges in the Web UI and `watch`, fixed Pause `aria-pressed` and pinned baseline switcher sync, and fixed mobile diff column layout after stress-testing against a real Symfony 8.2 + Doctrine ORM application. ([#31](https://github.com/prateekbhujel/zendtop/issues/31))
- Refreshed the interactive HTML demos, README and docs screenshots, and demo GIF to match the obsidian and crimson Web UI and transparent TUI.

### Windows and Linux compatibility

- Hardened the native Win32 C TTY driver (`ext/zendtop_tty.h`): cleared `ENABLE_QUICK_EDIT_MODE` during raw mode, added `zendtop_tty_is_mintty()` via `GetFileInformationByHandleEx(FileNameInfo)` to detect real Git Bash (`mintty`) PTYs without triggering on pipes or AI agents, auto-bridged standalone Git Bash sessions through `winpty`, hooked `sapi_windows_set_ctrl_handler()` for clean `Ctrl+C` shutdown in `serve`, `watch`, and `WebUiServer`, and added live ConPTY and MSYS2 PTY verification in Windows CI.
- Preferred `ZendTopTerminalDriver` over `NativeTerminalDriver` (`Io\Terminal` / `ext-terminal`) so future PHP core terminal RFC changes cannot interfere with `zendtop`'s built-in TTY driver.
- Replaced `strtol()` in `ext/zendtop.c` with an inline decimal parser so prebuilt Linux extensions drop their glibc floor from `GLIBC_2.38` to `GLIBC_2.34` (working natively on Ubuntu 22.04+, Debian 12+, Arch, Fedora, and RHEL/Rocky 9+), added `linux-arm64` and `linux-musl-arm64` release binaries, and fixed `ExtensionManager::ensureExtensionPath()` to verify freshly downloaded binaries with `canLoadExtension()` and fall back cleanly to `buildFromSource()` on Unix.
- Made `llms.txt` and `skills/zendtop/SKILL.md` opt-in during `install.sh` (interactive `[y/N]` prompt or `ZENDTOP_AGENT_FILES=1`) so standalone installs stay lean unless requested.

### Capture correctness, `EXPLAIN`, `scale`, and `leaks`

- Deferred MySQL PDO `EXPLAIN` to preserve `SHOW WARNINGS`, drained `UnwindExit`/`GracefulExit` cleanly on PHP 8.2 to 8.6, guarded `LIKE`/`GLOB` pattern shape hashing and fail-closed opaque `bindParam()`/`Stringable` parameters under `--no-full-scans`, and deducted `EXPLAIN` duration from I/O timeline timestamps. ([#35](https://github.com/prateekbhujel/zendtop/issues/35), [#36](https://github.com/prateekbhujel/zendtop/issues/36), [#43](https://github.com/prateekbhujel/zendtop/issues/43))
- Fixed CLI `PHP_INI_SCAN_DIR=''` handling, multi-process profile merging and non-monotonic growth classification in `zendtop scale`, and mixed `sample_only` child capture handling (`n/a` I/O deltas and incomplete-capture CI failures). ([#40](https://github.com/prateekbhujel/zendtop/issues/40), [#41](https://github.com/prateekbhujel/zendtop/issues/41), [#42](https://github.com/prateekbhujel/zendtop/issues/42), [#44](https://github.com/prateekbhujel/zendtop/issues/44))
- Fixed `WorkerLeakAnalyzer` post-GC tail leak detection, matched job boundaries for transient buffers, and bounded omitted-class output to the top 16 classes. ([#37](https://github.com/prateekbhujel/zendtop/issues/37), [#38](https://github.com/prateekbhujel/zendtop/issues/38), [#39](https://github.com/prateekbhujel/zendtop/issues/39))

[Full diff](https://github.com/prateekbhujel/zendtop/compare/v0.4.1...v0.4.2)

## [0.4.1] - 2026-12-26

Fixes a SQLite query plan deduplication bug where double-quoted table or column identifiers could collide and let `zendtop check --no-full-scans` pass an unindexed full table scan.

### Fixes

- Preserved double-quoted identifiers when computing internal SQLite `EXPLAIN` shape hashes in `ext/zt_explain.h` (`zt_redact_sql_ex()`), while keeping `[bracket]` identifiers, SQLite single-quote rules, and `zendtop.redact_sql=1` output redaction intact. Queries on different double-quoted SQLite tables or columns (Laravel's default SQLite grammar) now always receive separate execution plans.
- Promoted higher-severity query plans (`SUBQ` > `SCAN` > `SORT` > clean) when multiple distinct queries from the same callsite normalize into one `SqlGroup` in `QueryNormalizer::analyze()`, preventing an earlier indexed lookup from masking a later unindexed scan on the same table.
- Displayed both loop/TX and SQL plan warning badges together in the local Web UI Recent Requests list (`src/Web/assets/app.js`).

[Full diff](https://github.com/prateekbhujel/zendtop/compare/v0.4.0...v0.4.1)

## [0.4.0] - 2026-12-25

Adds automatic read-only SQL `EXPLAIN` query plan analysis, signal-free line sampling and `--sample-only` mode, empirical `O(N^2)` scaling analysis, GC-proven worker memory leak detection, an optional local browser UI, native `phpredis` capture, and multi-project watch.

### Automatic SQL EXPLAIN and CI plan gates

- Added automatic read-only database `EXPLAIN` query plan analysis for SQLite (`EXPLAIN QUERY PLAN`), MySQL (`EXPLAIN FORMAT=JSON`), and PostgreSQL (`EXPLAIN (FORMAT JSON)`) to catch correlated subqueries (`[SUBQ]`), unindexed full table scans (`[SCAN]`), temporary automatic indexes, and filesorts (`[SORT]`) even when a query only runs once on small local data.
- Enabled `EXPLAIN` by default on CLI `zendtop run`, `serve`, and `scale` (pass `--no-explain` or `ZENDTOP_EXPLAIN=0` to disable), while keeping `zendtop.explain=0` (`PHP_INI_SYSTEM`) by default in `php.ini` so production PHP-FPM stays passive unless explicitly opted in. Only read-only `SELECT`/`WITH` statements are explained, literals are scrubbed before writing, open transactions and unbuffered cursors are deferred safely, and `EXPLAIN` overhead is subtracted from profile wall time.
- Added `--no-full-scans` to `zendtop check` (and `"no_full_scans": true` in `zendtop.json`) and surfaced query plan findings and plan diffs across CLI `--summary`, TUI, local Web UI, HTML exports, and Markdown diffs.

### Line-level sampling, scaling, and worker leak proof

- Added a signal-free `vm_interrupt` background sampler (`--lines`, `--sample-ms=N`, `zendtop.sample_interval_ms`) and low-overhead production `--sample-only` mode (`zendtop.sample_only=1`) that skips `zend_observer` registration completely, supports OPcache JIT, ZTS, `pcntl`, and Windows high-resolution waitable timers, and renders exact hot `file:line` hits in `--summary` and the HTML/Web UI **Lines** tab.
- Added `zendtop scale` (`zendtop scale 10=a.ztp 50=b.ztp 200=c.ztp [--json] [--no-quadratic] [--max-sql-order=constant|linear]`) to classify empirical SQL, HTTP, Redis, call count, and memory growth across input sizes (`O(1)`, `O(N)`, `O(N^2)`, `> O(N^2)`).
- Added C-level `EG(objects_store)` worker heap and object retention tracking (`[RET ]`) and `zendtop leaks <dir-or-files...> [--json] [--fail-on-leak]` to prove or rule out long-lived worker memory leaks across jobs and GC cycles.

### Optional local Web UI and HTML report

- Added optional loopback browser UI (`zendtop serve --web[=PORT]`, `zendtop watch --web[=PORT]`, or press `w` in the TUI) backed by a hardened `127.0.0.1`-only `WebUiServer` with `Host`/`Origin` validation, bounded capture lists, and immutable pinned baseline snapshots.
- Upgraded the shared HTML report and local Web UI with a full-width Requests table, real tabs (**Findings**, **Flamegraph**, **I/O**, **Classes**, **Lines**, **Waterfall**, **Comparison**), verified cross-tab caller jumps from SQL/plan findings directly to PHP frames, all-node search and jump on large profiles, expandable database `EXPLAIN` plans, and **Classes & Scopes** grouping by full class name with self time and signed net memory.

### Capture, workers, and distribution

- Added native `phpredis` (`Redis` and `RedisCluster`) capture for direct commands, multi-key operations (`MGET`, `MSET`, `DEL`, `UNLINK`, `EXISTS`), `pipeline()`, `multi(Redis::PIPELINE)`, `multi()`/`exec()`, `discard()`, failed batches, first-class callables, and `rawCommand()`, recording only command names, mode, command/key counts, client time, and PHP callsites (never raw keys, values, or credentials).
- Added cross-capture worker destructor attribution (`zendtop.worker=1`) linking SQL and Redis calls executed inside `__destruct()` back to an earlier observed constructor capture with zero PHP heap overhead, stripped on multi-process merge and withheld on partial captures.
- Extended transaction-overlap (`[TX]`) tracking to `mysqli` (`begin_transaction`, `commit`, `rollback`, `autocommit`, `close`, and single-statement SQL) and `ext-pgsql` (single-statement SQL, preserving open transactions across `ROLLBACK TO SAVEPOINT`), added `pg_send_prepare`, and added PHP HTTP/HTTPS stream hooks (`fopen`, `readfile`, `file`, `copy`, `get_headers`) stripping URL credentials and query strings.
- Added optional `"apps"` configuration in `zendtop.json` for zero-flag multi-project `zendtop watch`, `name=dir` CLI targets, per-app counts, interactive checkbox selection, immutable pinned Watch baselines, preserved `zendtop run` picker flags, and Composer `bin`/test runner discovery.
- Tightened non-interactive and piped `--summary` output to a compact list of wall/CPU time, peak memory, counts, top findings, and top hotspots with `file:line`, added app-caller attribution, sped up SQL normalization, skipped native TTY re-exec on `-h`/`--help`, and trimmed Composer release archives via `.gitattributes` (~90% smaller while preserving `llms.txt` and `skills/zendtop/SKILL.md`).

[Full diff](https://github.com/prateekbhujel/zendtop/compare/v0.3.0...v0.4.0)

## [0.3.0] - 2026-12-22

Adds CI/CD regression checks, inline interactive terminal prompts, worker-mode profiling, PDO transaction HTTP tracking, database driver attribution, and capture-time SQL redaction.

### CI/CD and diff visibility

- Added `zendtop check` for single-profile budgets (`--no-n1`, `--no-http-loops`, `--max-sql`, `--max-http`, `--max-mem`, `--max-wall`) and baseline regression gates (`--no-new-n1`, `--no-new-http-loops`, `--max-*-delta`, `--markdown`), plus optional `zendtop.json` in the project root so CI runs with zero budget flags.
- Matched `--no-new-n1` and `--no-new-http-loops` by normalized finding identity (driver, SQL/URL pattern, caller, file) rather than total count, kept separate worker processes from merging into false loops, failed checks when required capture evidence was dropped or peak memory was sampled, and printed exact excess on rounded failures.
- Tracked `PDO::beginTransaction`, `commit`, and `rollBack` per connection to mark HTTP calls that start inside an open PDO transaction (`TX`) across summary, TUI, diff, and HTML exports. Transaction overlap does not by itself prove database lock contention.
- Added **Changed calls** to `zendtop diff` (TUI, Markdown, and HTML) showing counts of SQL writes (`INSERT`/`UPDATE`/`DELETE`) and HTTP calls inside PDO transactions before and after a change.

### Capture accuracy, workers, and privacy

- Profile one job or request at a time in long-lived workers with `zendtop.worker=1`, `zendtop_start()`, and `zendtop_stop()`. ([#7](https://github.com/prateekbhujel/zendtop/issues/7))
- Captured `curl_multi_*` transfers (including handles pre-added before `zendtop_start()`), counted overlapping HTTP time once per process, and fixed sequential HTTP callsite attribution.
- Captured slow `session_start()` calls and their source lines under `SESS`.
- Captured database driver identity (`sqlite`, `mysql`, `pgsql`, `pdo`), PDOStatement first-class callables and `Closure::fromCallable`, connection-scoped `pg_prepare`/`pg_execute`, async `pg_send_query`/`pg_send_query_params`/`pg_send_execute` dispatches (dispatch time only), and guarded failed `mysqli_stmt::prepare` re-prepares.
- Recorded the real originating call node on SQL and HTTP events and kept recording SQL, HTTP, session, and transaction hooks when `zendtop.max_nodes` is hit.
- Stripped incoming `REQUEST_URI` query strings and fragments at capture time and added `zendtop.redact_sql` (`PHP_INI_SYSTEM`) to mask SQL literals and comments before saving `.ztp` files.

### Interactive UX and terminal reliability

- Added inline rounded-box interactive prompts (`zendtop` home menu, `zendtop check` checkbox multi-select, inline text input with `Did you mean:` Tab completion, and `Did you mean?` typo recovery) backed by all four terminal drivers (`Io\Terminal`, `zendtop-tty`/`zendtop-win32`, POSIX, and Windows Console).
- Hardened CLI/TUI workflows: exit `2` on unknown commands, verify extension loadability in `zendtop doctor`, fail `zendtop bench` on non-zero child exits, preserve explicit `/path/to/php` paths, discard missing `/favicon.ico` requests in `zendtop serve`, preserve selection and disambiguate same-second requests in `WatchApp`, and export diff reports to distinct timestamped HTML files.

[Full diff](https://github.com/prateekbhujel/zendtop/compare/v0.2.4...v0.3.0)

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
