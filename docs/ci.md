# CI/CD performance gates

`zendtop check` exits `0` when every budget passes and `1` when a profile breaks a budget or regresses against a baseline. It works on GitHub Actions, GitLab CI, Gitea Actions, Jenkins and self-hosted runners.

SQL query count, N+1 count, HTTP call count and Zend heap memory are deterministic on shared CI runners. Prefer those over strict wall-time limits on noisy VMs.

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

- `--no-n1`: fail if the profile has any SQL N+1 pattern
- `--no-http-loops`: fail if the profile has any repeated outgoing HTTP loop
- `--max-sql=N`, `--max-http=N`: hard query / HTTP call caps
- `--max-mem=64M`, `--max-wall=200ms`: hard peak memory (`B`, `K`, `M`, `G`) or wall-time (`ns`, `us`, `ms`, `s`) caps
- `--no-new-n1`, `--no-new-http-loops`: fail if N+1 or HTTP loop count increases vs baseline
- `--max-sql-delta=0|10%`, `--max-http-delta=0|10%`, `--max-mem-delta=5M|10%`, `--max-wall-delta=50ms|20%`: allowed growth vs baseline
- `--markdown`: format output as Markdown for PR comments or job summaries

## GitHub Actions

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
      - run: composer install --no-interaction --no-progress
      - run: vendor/bin/zendtop run --summary -o pr.ztp --html=flamegraph.html -- vendor/bin/phpunit tests/Feature/OrdersTest.php
      - run: vendor/bin/zendtop check pr.ztp --no-n1 --max-sql=25 --max-mem=64M --markdown >> "$GITHUB_STEP_SUMMARY"
      - uses: actions/upload-artifact@v4
        if: always()
        with:
          name: zendtop-flamegraph
          path: flamegraph.html
```

## GitLab CI

```yaml
perf_check:
  image: php:8.4-cli
  script:
    - composer install --no-interaction --no-progress
    - vendor/bin/zendtop run --summary -o pr.ztp --html=flamegraph.html -- vendor/bin/phpunit tests/Feature/OrdersTest.php
    - vendor/bin/zendtop check pr.ztp --no-n1 --max-sql=25 --max-mem=64M
  artifacts:
    when: always
    paths:
      - flamegraph.html
```

## Gitea Actions

```yaml
name: Perf check
on: [pull_request]

jobs:
  perf:
    runs-on: ubuntu-latest
    steps:
      - uses: actions/checkout@v4
      - run: composer install --no-interaction --no-progress
      - run: vendor/bin/zendtop run --summary -o pr.ztp -- vendor/bin/phpunit tests/Feature/OrdersTest.php
      - run: vendor/bin/zendtop check pr.ztp --no-n1 --max-sql=25 --max-mem=64M
```

## Offline or air-gapped runners

On runners with internet access, `zendtop` downloads the matching prebuilt extension and checks its SHA-256 sum on first run. On air-gapped runners, build `zendtop.so` once in your PHP runner image (`vendor/bin/zendtop build`) or preload `extension=/usr/local/lib/zendtop.so` in `php.ini`. No network calls are made when the extension is already present.
