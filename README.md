<p align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="demo/logo-dark.svg">
    <source media="(prefers-color-scheme: light)" srcset="demo/logo-light.svg">
    <img src="demo/logo-dark.svg" alt="zendtop - PHP profiler with automatic SQL EXPLAIN and flamegraphs" width="440">
  </picture>
</p>

<p align="center">
  <a href="https://github.com/prateekbhujel/zendtop/actions/workflows/ci.yml"><img src="https://github.com/prateekbhujel/zendtop/actions/workflows/ci.yml/badge.svg" alt="CI"></a>
  <a href="https://github.com/prateekbhujel/zendtop/releases/latest"><img src="https://img.shields.io/github/v/release/prateekbhujel/zendtop?color=e0243c&label=release" alt="Latest release"></a>
  <a href="https://packagist.org/packages/prateekbhujel/zendtop"><img src="https://img.shields.io/badge/PHP-8.2%20--%208.6-777bb4" alt="PHP 8.2 to 8.6"></a>
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-MIT-2ea043" alt="MIT license"></a>
</p>

<p align="center">
  <strong>Find out why a PHP request is slow, or why a query that looks fast locally will break in production.</strong><br>
  Zero Xdebug. Zero <code>php.ini</code> edits. Built on PHP's <code>zend_observer</code> C API.
</p>

<p align="center">
  <a href="https://prateekbhujel.github.io/zendtop/demo/flamegraph.html">Interactive report</a> ·
  <a href="https://prateekbhujel.github.io/zendtop/demo/diff.html">Before/after diff</a> ·
  <a href="https://prateekbhujel.github.io/zendtop/">Docs</a> ·
  <a href="https://github.com/prateekbhujel/zendtop/releases/latest">Releases</a> ·
  <a href="https://packagist.org/packages/prateekbhujel/zendtop">Packagist</a>
</p>

<p align="center">
  <img src="demo/zendtop-demo.gif" alt="zendtop v0.4.0 catching a Laravel 13 correlated subquery with automatic SQL EXPLAIN, local Web UI, flamegraph, diff, and CI gate" width="840">
</p>

`zendtop` records PHP function calls, 1ms line-level hotspots, SQL queries with automatic read-only `EXPLAIN` plans (SQLite, MySQL, PostgreSQL), native `phpredis` operations, outgoing HTTP requests, and long-lived worker memory retention. Inspect profiles in the interactive terminal UI or local browser UI, or fail CI on regressions.

## Try it

In a PHP 8.2+ project, install it and run one quick test (no app or database needed):

```sh
composer require --dev prateekbhujel/zendtop
vendor/bin/zendtop run --summary -- php -r "usleep(50000);"
```

To profile your own app, run bare `vendor/bin/zendtop` in a terminal to pick from the interactive menu, or jump straight in:

```sh
vendor/bin/zendtop serve              # terminal UI (add --web for the local browser UI)
vendor/bin/zendtop run report.php     # automatic read-only SQL EXPLAIN enabled by default
vendor/bin/zendtop run --sample-only --summary report.php
```

In `serve`, open [127.0.0.1:8000](http://127.0.0.1:8000), press `Enter` on a request, `2` for the flamegraph, `3` for SQL/HTTP/Redis, `w` to open the local browser UI, and `q` to go back.

[Windows and standalone install](docs/getting-started.md) · [Workflows and keys](docs/workflows.md) · [PHP-FPM and workers](docs/production.md) · [CI/CD checks](docs/ci.md)

## Catch hidden production traps and gate CI

- **Automatic SQL `EXPLAIN`**: catches correlated subqueries (`SUBQ`), unindexed full table scans (`SCAN`), and filesorts (`SORT`) on small local datasets before shipping, and blocks them in CI with `zendtop check --no-full-scans`.
- **Empirical scaling**: run `zendtop scale 10=n10.ztp 50=n50.ztp 200=n200.ztp --no-quadratic` to classify `O(1)`, `O(N)`, and `O(N^2)` growth across SQL, HTTP, Redis, calls, and memory.
- **Worker memory leaks**: run `zendtop leaks <worker-dir> --fail-on-leak` to prove or rule out heap and object retention across jobs and GC cycles.
- **Line-level sampling**: pass `--lines` or `--sample-only` for signal-free `vm_interrupt` sampling that pinpoints exact hot lines inside large functions with minimal overhead.
- **Before/after diffs**: press `b` on the first request and `d` on the second (or run `zendtop diff before.ztp after.ztp`) to compare wall time, memory, function calls, SQL write counts, query plan issues, Redis batches, worker destructor SQL, and HTTP calls inside open database transactions.

To catch regressions in CI, run `zendtop check pr.ztp` in a terminal to pick checks and save `zendtop.json`, then run `zendtop check` with no flags on pull requests.

<details>
<summary>Screenshots (Findings & SQL EXPLAIN, Flamegraph, Classes & Scopes, Before/After Diff, TX & CI)</summary>

![Findings view catching a Laravel 13 correlated subquery with automatic SQL EXPLAIN](demo/screen-1-overview.png)

![Interactive flamegraph highlighting OrderController::reportSlow with N+1 and SUBQ caller chips](demo/screen-2-flamegraph.png)

![Classes & Scopes grouping self time and signed net memory across Eloquent and app classes](demo/screen-8-classes.png)

![Before/after comparison cutting wall time by 67.6% and SQL queries from 181 to 2](demo/screen-4-diff.png)

![Diff catching dropped audit_log inserts and an HTTP call inside a PDO transaction](demo/screen-5-tx-diff.png)

![Interactive zendtop check saving zendtop.json and inline launcher menu](demo/screen-7-check.png)

</details>

Profiles include raw SQL by default unless `zendtop.redact_sql=1` is set. Review exports before sharing.

[Build from source](CONTRIBUTING.md) · [Changelog](CHANGELOG.md) · [Security](SECURITY.md) · [MIT license](LICENSE)
