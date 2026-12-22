# zendtop

[![CI](https://github.com/prateekbhujel/zendtop/actions/workflows/ci.yml/badge.svg)](https://github.com/prateekbhujel/zendtop/actions/workflows/ci.yml)

Find out why a PHP request is slow. `zendtop` records function calls, SQL queries and outgoing HTTP requests. Inspect them locally or check for regressions in CI.

[Try the interactive report](https://prateekbhujel.github.io/zendtop/demo/flamegraph.html) · [Docs](https://prateekbhujel.github.io/zendtop/) · [Releases](https://github.com/prateekbhujel/zendtop/releases/latest) · [Packagist](https://packagist.org/packages/prateekbhujel/zendtop)

![Inspecting two repeated queries and comparing the fix in zendtop](demo/zendtop-demo.gif)

## Try it

In a PHP 8.2+ project, install it and run one quick test (no app or database needed):

```sh
composer require --dev prateekbhujel/zendtop
./vendor/bin/zendtop run --summary -- php -r "usleep(50000);"
```

To profile your own app, run bare `./vendor/bin/zendtop` in a terminal to pick from the interactive menu, or jump straight in:

```sh
./vendor/bin/zendtop serve
./vendor/bin/zendtop run report.php
```

In `serve`, open [127.0.0.1:8000](http://127.0.0.1:8000), press `Enter` on a request, `2` for the flamegraph or `3` for SQL and HTTP, and `q` to go back.

[Windows and standalone install](docs/getting-started.md) · [Workflows and keys](docs/workflows.md) · [PHP-FPM and workers](docs/production.md) · [CI/CD checks](docs/ci.md)

## Compare changes and gate CI

Press `b` on the first request, then `d` on the second (or run `zendtop diff before.ztp after.ztp`). Diffs compare wall time, memory, function calls, SQL write counts (`INSERT`/`UPDATE`/`DELETE`) and HTTP calls inside open PDO transactions. In the [orders demo](examples/demo_slow.php), [batching two lookups](examples/demo_fast.php) cuts 607 queries to 9.

To catch regressions in CI, run `zendtop check pr.ztp` in a terminal to pick checks and save `zendtop.json`, then run `zendtop check` with no flags on pull requests.

Profiles include raw SQL by default unless `zendtop.redact_sql=1` is set. Review exports before sharing.

[Build from source](CONTRIBUTING.md) · [Changelog](CHANGELOG.md) · [Security](SECURITY.md) · [MIT license](LICENSE)
