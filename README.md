# zendtop

[![CI](https://github.com/prateekbhujel/zendtop/actions/workflows/ci.yml/badge.svg)](https://github.com/prateekbhujel/zendtop/actions/workflows/ci.yml)

Find out why a PHP request is slow, or why a query that looks fast locally will break in production. `zendtop` records function calls, line-level hotspots, SQL queries with automatic read-only `EXPLAIN` plans (SQLite, MySQL, PostgreSQL), Redis operations, outgoing HTTP requests, and long-lived worker memory retention. Inspect profiles in the terminal or local browser UI, or fail CI on regressions.

[Try the interactive report](https://prateekbhujel.github.io/zendtop/demo/flamegraph.html) · [Docs](https://prateekbhujel.github.io/zendtop/) · [Releases](https://github.com/prateekbhujel/zendtop/releases/latest) · [Packagist](https://packagist.org/packages/prateekbhujel/zendtop)

![Interactive menu, write and transaction diff, flamegraph, and CI check in zendtop](demo/zendtop-demo.gif)

## Try it

In a PHP 8.2+ project, install it and run one quick test (no app or database needed):

```sh
composer require --dev prateekbhujel/zendtop
./vendor/bin/zendtop run --summary -- php -r "usleep(50000);"
```

To profile your own app, run bare `./vendor/bin/zendtop` in a terminal to pick from the interactive menu, or jump straight in:

```sh
./vendor/bin/zendtop serve              # terminal UI (add --web for the local browser UI)
./vendor/bin/zendtop run report.php     # automatic read-only SQL EXPLAIN enabled by default
./vendor/bin/zendtop run --sample-only --summary report.php
```

In `serve`, open [127.0.0.1:8000](http://127.0.0.1:8000), press `Enter` on a request, `2` for the flamegraph, `3` for SQL/HTTP/Redis, `w` to open the local browser UI, and `q` to go back.

[Windows and standalone install](docs/getting-started.md) · [Workflows and keys](docs/workflows.md) · [PHP-FPM and workers](docs/production.md) · [CI/CD checks](docs/ci.md)

## Catch hidden production traps and gate CI

- **Automatic SQL `EXPLAIN`**: catches correlated subqueries (`SUBQ`), unindexed full table scans (`SCAN`), and filesorts (`SORT`) on small local datasets before shipping, and blocks them in CI with `zendtop check --no-full-scans`.
- **Empirical scaling**: run `zendtop scale 10=n10.ztp 50=n50.ztp 200=n200.ztp --no-quadratic` to classify `O(1)`, `O(N)`, and `O(N^2)` growth across SQL, HTTP, Redis, calls, and memory.
- **Worker memory leaks**: run `zendtop leaks <worker-dir> --fail-on-leak` to prove or rule out heap and object retention across jobs and GC cycles.
- **Before/after diffs**: press `b` on the first request and `d` on the second (or run `zendtop diff before.ztp after.ztp`) to compare wall time, memory, function calls, SQL write counts, query plan issues, Redis batches, worker destructor SQL, and HTTP calls inside open database transactions. In the [orders demo](examples/demo_slow.php), [batching two lookups](examples/demo_fast.php) cuts 607 queries to 9.

To catch regressions in CI, run `zendtop check pr.ztp` in a terminal to pick checks and save `zendtop.json`, then run `zendtop check` with no flags on pull requests.

<details>
<summary>More screenshots (write and TX diff, TX source view, flamegraph, interactive CI)</summary>

![Diff catching dropped audit_log inserts and an HTTP call inside a PDO transaction](demo/screen-5-tx-diff.png)

![Overview highlighting an HTTP call inside a PDO transaction and its PHP source line](demo/screen-6-tx-overview.png)

![Flamegraph with source preview](demo/screen-2-flamegraph.png)

![Interactive zendtop check saving zendtop.json and inline launcher menu](demo/screen-7-check.png)

</details>

Profiles include raw SQL by default unless `zendtop.redact_sql=1` is set. Review exports before sharing.

[Build from source](CONTRIBUTING.md) · [Changelog](CHANGELOG.md) · [Security](SECURITY.md) · [MIT license](LICENSE)
