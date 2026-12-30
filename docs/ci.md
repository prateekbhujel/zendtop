# CI/CD performance gates

`zendtop check` tests a profile against limits you choose. To block a merge when a limit fails, make the job a required check in your repository.

For example, run a checkout test with a budget of 30 queries. Here are the first lines of a failed check on the orders demo.

```text
zendtop check [FAIL] - demo_slow.php
  [FAIL] SQL N+1            2                            (limit 0)
  [FAIL] SQL queries        607                          (limit <= 30)
  [PASS] Peak memory        8.02 MB                      (limit <= 64.00 MB)
```

| Exit status | Meaning in CI/CD |
| --- | --- |
| `0` | **Green build:** every rule passed. |
| `1` | **Red build:** a rule failed (for example an N+1 loop or full table scan was found) or the capture lacked data needed to verify it. |
| `2` | **Red build (config error):** invalid flag, missing rules, or unreadable profile file. |

Use fixed inputs. Query and HTTP counts are usually more repeatable than timings on a shared runner. Worker mode samples peak memory at call boundaries, so `--max-mem` and `--max-mem-delta` fail on sampled worker profiles.

## Budgets and flags

Check a single profile:

```sh
zendtop run --summary -o pr.ztp -- php artisan test --filter=CheckoutTest
zendtop check pr.ztp --no-n1 --no-http-loops --max-sql=30 --max-http=5 --max-mem=64M
```

Or compare against a baseline profile from your default branch:

```sh
zendtop check main.ztp pr.ztp --no-new-n1 --max-sql-delta=0 --max-http-delta=0 --max-mem-delta=5M --markdown
```

Available flags:

- `--no-n1`: fail if the profile has any suspected SQL N+1 pattern (5+ parameterized or varying queries from one callsite within one process; bound values on prepared statements are not inspected)
- `--no-full-scans` fails on actionable table or subquery scans. It reports `incomplete` if any `SELECT` or `WITH` query lacks a plan, SQL events were dropped, or the capture used `--sample-only`. Each capture stores up to 32 distinct plans. Split larger workloads into smaller runs to check every query.
- `--no-http-loops`: fail if the profile has any repeated outgoing HTTP loop (3+ calls from one callsite within one process)
- `--max-sql=N`, `--max-http=N`: hard query / HTTP call caps (fail as `incomplete` if call nodes were dropped)
- `--max-mem=64M`, `--max-wall=200ms`: hard peak memory (`B`, `K`, `M`, `G`) or wall-time (`ns`, `us`, `ms`, `s`) caps
- `--no-new-n1`, `--no-new-http-loops`: compare normalized loop identities (driver, normalized SQL/URL, caller, file) rather than raw counts, so replacing one loop with another elsewhere still fails while line shifts and checkout paths match
- `--max-sql-delta=0|10%`, `--max-http-delta=0|10%`, `--max-mem-delta=5M|10%`, `--max-wall-delta=50ms|20%`: allowed growth vs baseline
- `--markdown`: format output as Markdown for PR comments or job summaries
- `--json`: emit structured JSON check results for CI scripts and coding agents
- `--verbose`: print full untruncated normalized SQL and offending `EXPLAIN` plan steps
- `--exclude-file=PATTERN`: exclude SQL and HTTP events from matching files or globs (repeatable; useful for test or route harness bootstrap files)
- `--only-under=DIR`: evaluate SQL and HTTP checks only on events originating under `DIR` (repeatable)

Passing two profile files requires at least one baseline flag, and you can combine absolute budgets with baseline rules (for example `--no-n1 --no-full-scans --max-sql-delta=0`). To check multiple profiles independently, run `zendtop check` on each file.

You can also gate scaling regressions and long-lived worker leaks in CI using the same exit-code contract (`0` pass, `1` fail):

```sh
zendtop scale 10=n10.ztp 50=n50.ztp 200=n200.ztp --no-quadratic --max-sql-order=constant
zendtop leaks /tmp/worker-captures --fail-on-leak
```

## Zero-flag config (`zendtop.json`)

Run `zendtop check pr.ztp`, pick your checks and press F, then Enter to save them. Pass two profiles to save comparison rules. `"check"`, `"compare"`, and `"apps"` (for multi-project `zendtop watch`) live in `zendtop.json` in the project root.

![Interactive zendtop check saving zendtop.json and inline launcher menu](../demo/screen-7-check.png)

```json
{
  "check": {
    "no_n1": true,
    "no_full_scans": true,
    "no_http_loops": true,
    "max_sql": 30,
    "max_mem": "64M",
    "exclude_files": ["scripts/hit_route.php"]
  },
  "compare": {
    "no_new_n1": true,
    "no_new_http_loops": true,
    "max_sql_delta": "0"
  },
  "apps": {
    "api": "/var/lib/zendtop/api",
    "billing": "/var/lib/zendtop/billing"
  }
}
```

Then CI runs without budget flags (explicit CLI flags override `zendtop.json`):

```sh
zendtop check pr.ztp
zendtop check main.ztp pr.ztp --markdown
```

## GitHub Actions

Commit `zendtop.json` with a `check` section. These examples use Composer and PHPUnit. Replace `tests/Feature/OrdersTest.php` with a test that exercises the code you care about.

```yaml
name: Perf check
on: [pull_request]

jobs:
  perf:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v7
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.4'
          tools: composer:v2
      - run: composer install --no-interaction --no-progress
      - run: vendor/bin/zendtop run -o pr.ztp --html=flamegraph.html vendor/bin/phpunit tests/Feature/OrdersTest.php
      - run: vendor/bin/zendtop check pr.ztp --markdown >> "$GITHUB_STEP_SUMMARY"
      - uses: actions/upload-artifact@v7
        if: always()
        with:
          name: zendtop-flamegraph
          path: flamegraph.html
```

The job summary shows the failed check and any matching calls. The HTML artifact includes file paths and SQL identifiers. Skip the upload if these are private.

## GitLab CI

Use a runner or project image with PHP, Composer and your app's PHP extensions installed.

```yaml
perf_check:
  script:
    - composer install --no-interaction --no-progress
    - vendor/bin/zendtop run -o pr.ztp --html=flamegraph.html vendor/bin/phpunit tests/Feature/OrdersTest.php
    - vendor/bin/zendtop check pr.ztp
  artifacts:
    when: always
    paths:
      - flamegraph.html
```

## Gitea Actions

Choose a runner with PHP and Composer. Set `runs-on` to its label.

```yaml
name: Perf check
on: [pull_request]

jobs:
  perf:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v7
      - run: composer install --no-interaction --no-progress
      - run: vendor/bin/zendtop run -o pr.ztp vendor/bin/phpunit tests/Feature/OrdersTest.php
      - run: vendor/bin/zendtop check pr.ztp
```

## Offline or air-gapped runners

On first use, zendtop looks for a local extension, then tries to download a matching build and verify its SHA-256 checksum.

For an offline runner, include the extension in the image and point zendtop to it. Match the runner's PHP version, architecture and thread safety.

```sh
export ZENDTOP_EXTENSION=/usr/local/lib/zendtop.so
vendor/bin/zendtop doctor
```

You can also load the extension in `php.ini` or run `vendor/bin/zendtop build` on Unix with [PHP development tools](getting-started.md).
