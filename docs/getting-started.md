# Getting started

This guide covers installing `zendtop` and running your first profile on Ubuntu/Linux, macOS, and Windows.

## Requirements

- 64-bit PHP 8.2 through 8.6 (Windows binaries cover PHP 8.2 through 8.5)
- `curl` for the standalone installer on Linux and macOS, or Composer for a global or per-project install
- No `php.ini` edits required for local profiling

## Install on Ubuntu, Debian, or macOS

Run the installer script:

```sh
curl -fsSL https://raw.githubusercontent.com/prateekbhujel/zendtop/main/install.sh | sh
```

The installer puts `zendtop` in `~/.zendtop` and links it into `/usr/local/bin` or `~/.local/bin`. If the installer prints an `export PATH` command, run it in your shell.

Profile a short PHP command to download and verify the matching extension. Then use `doctor` to see its path.

```sh
zendtop run --summary -- php -r "echo PHP_VERSION, PHP_EOL;"
zendtop doctor
```

### Fixing `command not found: zendtop`

If you installed via `composer global require prateekbhujel/zendtop` directly instead of `install.sh`, Ubuntu and Debian do not include Composer's global bin directory on `PATH` by default. Add it once:

```sh
export PATH="$(composer global config bin-dir --absolute --quiet):$PATH"
```

Put that line in `~/.bashrc` (Linux) or `~/.zshrc` (macOS) and open a new terminal.

If you do not want to touch `PATH` at all, install per project instead:

```sh
cd /path/to/your-project
composer require --dev prateekbhujel/zendtop
./vendor/bin/zendtop run --summary -- php -r "echo PHP_VERSION, PHP_EOL;"
./vendor/bin/zendtop doctor
```

## Install on Windows

On Windows (PowerShell or Command Prompt), the simplest path is a per-project dev install:

```powershell
cd C:\path\to\your-project
composer require --dev prateekbhujel/zendtop
.\vendor\bin\zendtop.bat run --summary -- php -r "echo PHP_VERSION, PHP_EOL;"
.\vendor\bin\zendtop.bat doctor
```

Or install globally:

```powershell
composer global require prateekbhujel/zendtop
zendtop run --summary -- php -r "echo PHP_VERSION, PHP_EOL;"
zendtop doctor
```

On the first `zendtop run` or `zendtop serve`, `zendtop` detects your PHP version (8.2 to 8.5) and thread safety mode (NTS or TS), downloads the matching `php_zendtop.dll` into `%LOCALAPPDATA%\zendtop\`, and verifies it against the release `SHA256SUMS.txt`. You do not need Visual Studio, `phpize`, `ext-ffi`, or `ext-mbstring`. `php_zendtop.dll` includes native Win32 raw console, UTF-8 box drawing, and resize support out of the box on `cmd.exe`, PowerShell, and Windows Terminal.

## Your first profile on a real project

You do not need to write any special script or Artisan command.

### Web app (Laravel, Symfony, WordPress, plain PHP)

Move into the project folder and start the profiling server:

```sh
cd /path/to/your-app
zendtop serve
```

`zendtop serve` uses `public/` automatically when it exists (Laravel, Symfony) or the current folder otherwise (WordPress, plain PHP), and opens `http://127.0.0.1:8000`. Open that URL in your browser and visit a slow page.

Each PHP request appears in your terminal with status code, wall time, peak memory, SQL count, and N+1 alerts. Static files such as CSS, JS, and images are ignored.

- Use arrow keys (or `j`/`k`) to pick a slow request.
- Press `Enter` to open its Overview, Flamegraph, SQL queries, and PHP source.
- Press `q` to go back to the request list, or `q` again to stop the server.

If port 8000 is already taken, pick another port:

```sh
zendtop serve --port=8080
```

### Existing CLI script or framework command

Prefix whatever PHP command you already run with `zendtop run --`:

```sh
zendtop run -- php index.php
zendtop run -- php artisan queue:work --once
zendtop run -- php bin/console app:sync
```

If you only want text output (for example over a slow SSH connection or inside CI), add `--summary`:

```sh
zendtop run --summary -- php index.php
```

## Troubleshooting

`zendtop.so not found` or offline machine
: Run `zendtop build` to compile `ext/zendtop.c` locally (requires `php-dev` / `phpize` and a C compiler).

`allow_url_fopen` is disabled in `php.ini`
: `zendtop` automatically falls back to the `curl` CLI when downloading prebuilt binaries. Make sure `curl` is installed.

Unsupported PHP version or custom build (ZTS on Linux/macOS)
: Prebuilt `.so` binaries cover NTS builds on Linux x86_64, Alpine musl x86_64, and macOS arm64. For Linux ARM64 or ZTS Unix builds, run `zendtop build` once to compile from source.
