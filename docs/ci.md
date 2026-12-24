# CI/CD performance gates

`zendtop check` stops slow pull requests from merging automatically. Run one test or script under `zendtop`, set plain limits (for example: no N+1 queries, or at most 30 SQL queries), and your CI pipeline turns red when a change breaks them.

Here is what a failing check looks like in CI logs:

```text
zendtop check [FAIL] (examples/demo_slow.php)
  [FAIL] SQL N+1       2          (limit: 0)
  [FAIL] SQL queries   607        (limit: <= 30)
  [PASS] Peak memory   7.94 MB    (limit: <= 64.00 MB)

Offenders:
  [N+1] 300x (5.12ms) at demo_slow.php:65: SELECT * FROM order_items WHERE order_id = ?
```

CI tools (GitHub Actions, GitLab CI, Gitea Actions, Jenkins, or any shell script) decide green vs red from the command's exit status:

| Exit status | What it means | What CI does |
| :--- | :--- | :--- |
| `0` | Every rule passed with complete capture data | Green build |
| `1` | A rule failed, a new loop/regression appeared vs baseline, or required capture data was incomplete (dropped events or sampled worker memory) | Red build (blocks merge) |
| `2` | Bad flag, invalid `zendtop.json`, missing rules, or an empty/unreadable profile file | Red build (fix the CI step) |

SQL query count, suspected N+1 count, and outgoing HTTP call count stay repeatable on fixed test inputs. Peak Zend heap memory varies across PHP versions, loaded extensions, and runners; worker mode (`zendtop.worker=1`) samples peak memory at call boundaries, so `--max-mem` and `--max-mem-delta` fail on sampled worker captures instead of approving incomplete data. Prefer query and HTTP counts over tight wall-time caps on noisy shared runners.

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

Run `zendtop check pr.ztp`, pick your checks and press F, then Enter to save them. Pass two profiles to save comparison rules. `"check"` and `"compare"` live in `zendtop.json` in the project root (unreleased on `main`: `"apps"` can also live in the same file for multi-project `zendtop watch`).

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
