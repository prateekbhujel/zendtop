# CI/CD performance gates

`zendtop check` exits `0` when every budget passes, `1` when a profile breaks a budget, regresses against a baseline, or lacks required capture data (dropped events or sampled worker memory), and `2` on invalid flags, missing rules, or an empty/unreadable profile. It works on GitHub Actions, GitLab CI, Gitea Actions, Jenkins and self-hosted runners.

SQL query count, suspected N+1 count, and outgoing HTTP call count are repeatable on fixed test inputs. Peak Zend heap memory can vary across PHP versions, loaded extensions, and runner environments; worker mode (`zendtop.worker=1`) samples peak memory at call boundaries, so `--max-mem` and `--max-mem-delta` fail on sampled worker captures instead of passing on incomplete data. Prefer query/HTTP counts over tight wall-time caps on noisy shared VMs.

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
- `--no-http-loops`: fail if the profile has any repeated outgoing HTTP loop (3+ calls from one callsite within one process)
- `--max-sql=N`, `--max-http=N`: hard query / HTTP call caps (fail as `incomplete` if call nodes were dropped)
- `--max-mem=64M`, `--max-wall=200ms`: hard peak memory (`B`, `K`, `M`, `G`) or wall-time (`ns`, `us`, `ms`, `s`) caps
- `--no-new-n1`, `--no-new-http-loops`: compare normalized loop identities (driver, normalized SQL/URL, caller, file) rather than raw counts, so replacing one loop with another elsewhere still fails while line shifts and checkout paths match
- `--max-sql-delta=0|10%`, `--max-http-delta=0|10%`, `--max-mem-delta=5M|10%`, `--max-wall-delta=50ms|20%`: allowed growth vs baseline
- `--markdown`: format output as Markdown for PR comments or job summaries

Passing two profile files requires at least one baseline flag, and you can combine absolute budgets with baseline rules (for example `--no-n1 --max-sql-delta=0`). To check multiple profiles independently, run `zendtop check` on each file.

## Zero-flag config (`zendtop.json`)

Run `zendtop check pr.ztp`, pick your checks and press F, then Enter to save them. Pass two profiles to save comparison rules. `"check"`, `"compare"`, and multi-project `"apps"` watch folders can share one `zendtop.json` in the project root.

![Interactive zendtop check saving zendtop.json and inline launcher menu](../demo/screen-7-check.png)

```json
{
  "check": {
    "no_n1": true,
    "no_http_loops": true,
    "max_sql": 30,
    "max_mem": "64M"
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
      - uses: actions/checkout@v4
      - uses: shivammathur/setup-php@v2
        with:
          php-version: '8.4'
          tools: composer:v2
      - run: composer install --no-interaction --no-progress
      - run: vendor/bin/zendtop run -o pr.ztp --html=flamegraph.html vendor/bin/phpunit tests/Feature/OrdersTest.php
      - run: vendor/bin/zendtop check pr.ztp --markdown >> "$GITHUB_STEP_SUMMARY"
      - uses: actions/upload-artifact@v4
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
      - uses: actions/checkout@v4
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
