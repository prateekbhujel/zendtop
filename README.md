# zendtop

[![CI](https://github.com/prateekbhujel/zendtop/actions/workflows/ci.yml/badge.svg)](https://github.com/prateekbhujel/zendtop/actions/workflows/ci.yml)

Find out why a PHP request is slow. `zendtop` records function calls, SQL queries and outgoing HTTP requests. Inspect them locally or check for regressions in CI.

[Try the interactive report](https://prateekbhujel.github.io/zendtop/demo/flamegraph.html) · [Docs](https://prateekbhujel.github.io/zendtop/) · [Releases](https://github.com/prateekbhujel/zendtop/releases/latest) · [Packagist](https://packagist.org/packages/prateekbhujel/zendtop)

![Inspecting two repeated queries and comparing the fix in zendtop](demo/zendtop-demo.gif)

## Try it

In a PHP 8.2+ project, run

```sh
composer require --dev prateekbhujel/zendtop
./vendor/bin/zendtop serve
```

Open [127.0.0.1:8000](http://127.0.0.1:8000). Press `Enter` on a request, `2` for the flamegraph or `3` for SQL and HTTP. Press `q` to go back.

For a script, use `./vendor/bin/zendtop run report.php`, or run bare `./vendor/bin/zendtop` in a terminal to pick from an interactive A/B menu without typing flags.

[Windows and standalone install](docs/getting-started.md) · [Keyboard shortcuts](docs/workflows.md#keys) · [PHP-FPM](docs/production.md) · [CI/CD](docs/ci.md)

## Compare two requests

Press `b` on the first request, then `d` on the second. `zendtop diff` compares wall time, memory, function calls, database writes and HTTP calls inside PDO transactions. In the [orders demo](examples/demo_slow.php), [batching two lookups](examples/demo_fast.php) cuts 607 queries to 9. Both versions return the same 300 orders.

Profiles can include raw SQL unless `zendtop.redact_sql=1` is enabled. Review exports before sharing.

[Build from source](CONTRIBUTING.md) · [Changelog](CHANGELOG.md) · [Security](SECURITY.md) · [MIT license](LICENSE)
