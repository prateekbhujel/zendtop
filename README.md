# zendtop

[![CI](https://github.com/prateekbhujel/zendtop/actions/workflows/ci.yml/badge.svg)](https://github.com/prateekbhujel/zendtop/actions/workflows/ci.yml)

zendtop shows where a PHP request or script spends its time. Open a slow page, pick the request in your terminal, and jump from a repeated query to the PHP line that ran it.

[Getting started](https://prateekbhujel.github.io/zendtop/getting-started/) · [Workflows](docs/workflows.md) · [Releases](https://github.com/prateekbhujel/zendtop/releases/latest) · [Packagist](https://packagist.org/packages/prateekbhujel/zendtop)

![Inspecting an orders page, two repeated queries and the before and after profiles](demo/zendtop-demo.gif)

## Try it in your project

Run these commands in your PHP project with PHP 8.2 or newer.

```sh
composer require --dev prateekbhujel/zendtop
./vendor/bin/zendtop serve
```

On Windows, use `.\vendor\bin\zendtop.bat serve`. On Linux or macOS you can also install the standalone command.

```sh
curl -fsSL https://raw.githubusercontent.com/prateekbhujel/zendtop/main/install.sh | sh
zendtop serve
```

Visit [localhost](http://127.0.0.1:8000), then press `Enter` on a request. The server uses `public/` if it exists, otherwise the current directory. Press `q` to go back and `q` again to stop the server.

On first use, zendtop downloads a matching PHP extension and checks its checksum. Local runs need no `php.ini` edits. See [supported builds and setup](docs/getting-started.md) for Alpine, macOS, Windows, Herd and XAMPP.

## What to look for

- **Overview** shows the busiest functions. Self time excludes child calls. Inclusive time includes them.
- **Flamegraph** shows who called what. Wide frames take more time. Press `m` to see allocations.
- **SQL and HTTP** groups repeated calls by source line. In the [orders example](examples/demo_slow.php), two queries each run 300 times. [Batching the lookups](examples/demo_fast.php) brings the total from 607 queries to 9.
- **Diff** compares two runs. In the request list press `b` on the first request, then `d` on the second.

## Profile a command

The examples below use `zendtop`. For a Composer project, use `./vendor/bin/zendtop`.

```sh
zendtop run -- php artisan queue:work --once
zendtop run -- php bin/console messenger:consume async --limit=1
zendtop run --summary -- vendor/bin/phpunit
```

Save a baseline, make a change, then repeat the same command with the same data.

```sh
zendtop run -o before.ztp -- php report.php
zendtop run -o after.ztp -- php report.php
zendtop diff before.ztp after.ztp
zendtop html after.ztp -o report.html
```

Use `diff --markdown` for a pull request. Check exports before sharing. Profiles can contain SQL values, paths and request URLs.

For an existing server, see [PHP-FPM and Apache](docs/production.md). Each profile covers one PHP request or process. Long-running workers do not get a separate profile for each job.

## Keys

| Key | Action |
| :--- | :--- |
| `1` `2` `3` `4` / `Tab` | Switch tabs (Overview, Flamegraph, SQL or I/O, Diff) |
| Arrows / `h` `j` `k` `l` | Navigate lists or flamegraph frames |
| `Enter` | Inspect request, jump to SQL, or zoom flamegraph frame |
| `Backspace` / `Esc` | Zoom out or clear filter |
| `m` | Toggle Time / Memory in Flamegraph |
| `s` | Sort by time, allocations, net memory or calls |
| `v` | Filter library functions in Overview |
| `/` | Filter by name |
| `b` `d` `c` | Mark baseline, diff, or clear list in `serve`/`watch` |
| `e` | Export standalone HTML flamegraph |
| `q` | Back or quit |

## Build from source

```sh
git clone https://github.com/prateekbhujel/zendtop.git
cd zendtop
make test
./bin/zendtop run -- php examples/demo_slow.php
```

The extension uses the Zend Observer API. The CLI has no Composer runtime dependencies.

[Contributing](CONTRIBUTING.md) · [Changelog](CHANGELOG.md) · [Security](SECURITY.md) · [MIT license](LICENSE)
