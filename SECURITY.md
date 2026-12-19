# Security Policy

## Reporting a vulnerability

Please do not open a public GitHub issue for security bugs.

Email `prateekbhujelpb@gmail.com` with:

- Affected version and PHP/OS/SAPI details
- Minimal reproduction steps
- Expected vs actual security impact

You can also use GitHub private vulnerability reporting on the repository's Security tab if enabled. I will acknowledge reports within a few days and coordinate a fix before public disclosure.

## Scope

Security-relevant areas include:

- `zendtop.trigger` authentication bypass or timing leaks in `ext/zendtop.c`
- `PHP_INI_SYSTEM` enforcement for `zendtop.*` directives
- Symlink traversal, path traversal, or unsafe file permissions when writing `.ztp` files or serving files via `zendtop serve`
- Memory corruption or crashes triggered by untrusted request data in `ext/zendtop.c`
- Prebuilt binary download and `SHA256SUMS.txt` checksum verification

Local developer CLI flags (such as running `zendtop run` against an arbitrary local command or intentionally setting `zendtop.output_dir` without `zendtop.trigger` on a local machine) are outside scope.
