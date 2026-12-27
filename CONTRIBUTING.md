# Contributing

Issues and pull requests are welcome.

## Local setup

You need PHP 8.2+, `phpize`, and a C compiler (GCC or Clang on Linux/macOS, MSVC PHP SDK on Windows).

```sh
git clone https://github.com/prateekbhujel/zendtop.git
cd zendtop
make test
```

If you have Composer installed and want to run the tests with PHPUnit directly:

```sh
composer install
composer test
```

To include the PostgreSQL regression tests, enable `pdo_pgsql` and set `ZENDTOP_TEST_PG_DSN` to a test database such as `pgsql:dbname=zendtop_test`. To include the MySQL regression tests, enable `pdo_mysql` and set `ZENDTOP_TEST_MYSQL_DSN` (plus optional `ZENDTOP_TEST_MYSQL_USER` and `ZENDTOP_TEST_MYSQL_PASSWORD`). The tests use read-only queries and need no tables.

## Layout

- `ext/` - C extension (`zend_observer` hooks, SQL capture, `.ztp` writer, native TTY helpers)
- `src/` - CLI, profile loader/diff, SQL normalizer, TUI renderer, HTML/Markdown exporters
- `tests/` - PHPUnit test suites (also executable with zero dependencies via `php tests/run_tests.php`)
- `docs/` and `scripts/build-docs.php` - static documentation site

## Pull requests

- Keep changes focused and add a regression test under `tests/`.
- Avoid adding Composer runtime dependencies in `composer.json` (`require`).
- Make sure `make test`, `php -l` on changed PHP files, and `composer validate --strict` pass.
- For larger changes, open an issue first before writing code.

Questions can go in a GitHub issue or by email at `prateekbhujelpb@gmail.com`.
