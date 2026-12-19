# Getting started

## Requirements

- 64-bit PHP 8.2 through 8.6 (Windows prebuilt binaries cover PHP 8.2 through 8.5)
- `curl` for the standalone installer, or Composer
- No `php.ini` changes required for `zendtop serve` or `zendtop run`

## Install on Linux or macOS

```sh
curl -fsSL https://raw.githubusercontent.com/prateekbhujel/zendtop/main/install.sh | sh
```

This installs into `~/.zendtop` and symlinks into `/usr/local/bin` or `~/.local/bin`. Run one short profile to download and verify the extension, then check `doctor`:

```sh
zendtop run --summary -- php -r "echo PHP_VERSION, PHP_EOL;"
zendtop doctor
```

If you installed with `composer global require prateekbhujel/zendtop` and your shell says `command not found: zendtop`, add Composer's global bin dir to `~/.bashrc` or `~/.zshrc`:

```sh
export PATH="$(composer global config bin-dir --absolute --quiet):$PATH"
```

Or install per project without touching `PATH`:

```sh
composer require --dev prateekbhujel/zendtop
./vendor/bin/zendtop run --summary -- php -r "echo PHP_VERSION, PHP_EOL;"
```

## Install on Windows

Per-project install (PowerShell or Command Prompt):

```powershell
composer require --dev prateekbhujel/zendtop
.\vendor\bin\zendtop.bat run --summary -- php -r "echo PHP_VERSION, PHP_EOL;"
.\vendor\bin\zendtop.bat doctor
```

Or globally:

```powershell
composer global require prateekbhujel/zendtop
zendtop run --summary -- php -r "echo PHP_VERSION, PHP_EOL;"
zendtop doctor
```

On first run, `zendtop` checks your PHP version and thread-safety mode (NTS or TS), downloads the matching `php_zendtop.dll` into `%LOCALAPPDATA%\zendtop\`, and verifies it against `SHA256SUMS.txt`. No Visual Studio, `phpize`, `ext-ffi`, or `ext-mbstring` required.

## First profile

### Local web app

Run `zendtop serve` inside any Laravel, Symfony, WordPress, or plain PHP project:

```sh
cd /path/to/your-app
zendtop serve
```

It serves `public/` if present (otherwise the current directory) on `http://127.0.0.1:8000` (override with `--port=8080` or `--docroot=web`). Visit pages in your browser; each PHP request appears live in the terminal. Press `Enter` to inspect a request, or `q` to quit.

### CLI script, queue, or test

Prefix any PHP command with `zendtop run --`:

```sh
zendtop run -- php index.php
zendtop run -- php artisan queue:work --once
zendtop run -- php bin/console app:sync
```

Pass `--summary` for plain text output (CI or non-TTY shells).

## Laravel Herd, Laragon, and XAMPP

You can use `zendtop serve` inside any project folder without changing your local stack. If you want to profile requests through Herd's Nginx/PHP-FPM or Laragon/XAMPP's Apache directly, load the extension in your stack's `php.ini` and stream profiles into `zendtop watch`.

First fetch the binary and print its path along with your loaded `php.ini`:

```sh
zendtop run --summary -- php -r "echo PHP_VERSION;"
zendtop doctor
```

### Laravel Herd (macOS and Windows)

1. Open the `php.ini` for your active PHP version (on macOS, usually `~/Library/Application Support/Herd/config/php/<version>/php.ini`; on Windows, `%USERPROFILE%\.config\herd\bin\php<version>\php.ini`).
2. Add the extension path from `zendtop doctor` and an output directory:

```ini
extension=/path/to/zendtop.so
zendtop.output_dir=/tmp/zendtop
```

3. Create `/tmp/zendtop`, restart Herd services, and watch live traffic:

```sh
mkdir -p /tmp/zendtop
zendtop watch /tmp/zendtop
```

### Laragon and XAMPP (Windows)

Apache `mod_php` in XAMPP and Laragon uses Thread Safe (TS) PHP. Make sure `php -v` on your `PATH` points to the same PHP binary that Apache uses before running `zendtop run` so `zendtop` fetches the matching `ts` DLL (`php_zendtop-php8.X-win-x64-ts.dll`).

1. Open your stack's `php.ini` (for example `C:\xampp\php\php.ini` or `C:\laragon\bin\php\php-8.x\php.ini`).
2. Add:

```ini
extension="C:\Users\<you>\AppData\Local\zendtop\v0.2.2-php_zendtop-php8.4-win-x64-ts.dll"
zendtop.output_dir="C:\temp\zendtop"
```

3. Create `C:\temp\zendtop`, restart Apache, and run:

```powershell
zendtop watch C:\temp\zendtop
```

Remove or comment out those two lines in `php.ini` when finished so old `.ztp` files do not accumulate.

## Troubleshooting

`zendtop.so not found` or offline machine
: Run `zendtop build` to compile `ext/zendtop.c` locally (requires `php-dev` / `phpize` and a C compiler).

`allow_url_fopen` is disabled in `php.ini`
: `zendtop` falls back to `curl` automatically when downloading prebuilt binaries.

Linux ARM64 or ZTS Unix builds
: Prebuilt `.so` binaries cover NTS builds on Linux x86_64, Alpine musl x86_64, and macOS arm64. Run `zendtop build` once to compile locally.
