<?php

declare(strict_types=1);

namespace ZendTop\Cli;

/**
 * Locates, downloads, verifies, and probes the native zendtop PHP extension binary.
 */
class ExtensionManager
{
    public function __construct(
        protected readonly string $rootDir,
    ) {}

    public function resolveExtensionPath(): ?string
    {
        $override = trim((string) getenv('ZENDTOP_EXTENSION'));
        if ('' !== $override) {
            if (is_file($override) && is_readable($override)) {
                $head = @file_get_contents($override, false, null, 0, 4);
                if (\is_string($head) && self::looksLikeSharedLibrary($head)) {
                    return $override;
                }
            }

            return null;
        }

        $extFile = 'Windows' === \PHP_OS_FAMILY ? 'php_zendtop.dll' : 'zendtop.so';
        $candidates = [
            $this->rootDir.'/ext/modules/'.$extFile,
        ];

        $cached = $this->cachedBinaryPath();
        if (null !== $cached) {
            $candidates[] = $cached;
        }

        foreach ($candidates as $c) {
            if ('' !== $c && is_file($c) && is_readable($c)) {
                $head = @file_get_contents($c, false, null, 0, 4);
                if (\is_string($head) && self::looksLikeSharedLibrary($head)) {
                    return $c;
                }
            }
        }

        return null;
    }

    public function ensureExtensionPath(): ?string
    {
        $existing = $this->resolveExtensionPath();
        if (null !== $existing || '' !== trim((string) getenv('ZENDTOP_EXTENSION'))) {
            return $existing;
        }

        $downloaded = $this->downloadPrebuiltExtension();
        if (null !== $downloaded) {
            if ($this->canLoadExtension($downloaded)) {
                return $downloaded;
            }
            @unlink($downloaded);
            fwrite(\STDERR, "Prebuilt extension cannot load in this PHP runtime; falling back to local source build.\n");
        }

        if ('Windows' !== \PHP_OS_FAMILY && 0 === $this->buildFromSource()) {
            return $this->resolveExtensionPath();
        }

        return null;
    }

    public function buildFromSource(): int
    {
        $script = $this->rootDir.'/scripts/build-ext.sh';
        if (!is_file($script)) {
            fwrite(\STDERR, "Build script not found at {$script}\n");

            return 1;
        }

        passthru('sh '.escapeshellarg($script), $code);

        return $code;
    }

    protected function cachedBinaryPath(): ?string
    {
        $asset = $this->prebuiltAssetName();
        if (null === $asset) {
            return null;
        }
        if ('Windows' === \PHP_OS_FAMILY) {
            $base = getenv('LOCALAPPDATA') ?: getenv('USERPROFILE') ?: sys_get_temp_dir();

            return rtrim($base, '\\/').\DIRECTORY_SEPARATOR.'zendtop'.\DIRECTORY_SEPARATOR.'v'.Application::VERSION.'-'.$asset;
        }
        $home = getenv('HOME') ?: sys_get_temp_dir();

        return rtrim($home, '/').'/.cache/zendtop/v'.Application::VERSION.'-'.$asset;
    }

    protected function prebuiltAssetName(): ?string
    {
        if ('Windows' === \PHP_OS_FAMILY) {
            $arch = \PHP_INT_SIZE === 8 ? 'x64' : null;
            if (null === $arch) {
                return null;
            }
            $ts = \PHP_ZTS ? 'ts' : 'nts';

            return sprintf('php_zendtop-php%d.%d-win-%s-%s.dll', \PHP_MAJOR_VERSION, \PHP_MINOR_VERSION, $arch, $ts);
        }

        if (\PHP_ZTS) {
            return null;
        }
        $os = match (\PHP_OS_FAMILY) {
            'Darwin' => 'darwin',
            'Linux' => self::isMuslLinux() ? 'linux-musl' : 'linux',
            default => null,
        };
        if (null === $os) {
            return null;
        }
        $machine = strtolower(php_uname('m'));
        $arch = match (true) {
            str_contains($machine, 'arm64') || str_contains($machine, 'aarch64') => 'arm64',
            str_contains($machine, 'x86_64') || str_contains($machine, 'amd64') => 'x86_64',
            default => null,
        };
        if (null === $arch) {
            return null;
        }

        return sprintf('zendtop-php%d.%d-%s-%s.so', \PHP_MAJOR_VERSION, \PHP_MINOR_VERSION, $os, $arch);
    }

    protected static function isMuslLinux(): bool
    {
        if (is_file('/etc/alpine-release')) {
            return true;
        }

        return [] !== (glob('/lib/ld-musl-*.so*') ?: []);
    }

    protected function downloadPrebuiltExtension(): ?string
    {
        $asset = $this->prebuiltAssetName();
        $dest = $this->cachedBinaryPath();
        if (null === $asset || null === $dest) {
            return null;
        }

        $dir = \dirname($dest);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            return null;
        }

        $baseUrl = sprintf('https://github.com/prateekbhujel/zendtop/releases/download/v%s', Application::VERSION);
        $url = $baseUrl.'/'.$asset;
        fwrite(\STDERR, "Downloading prebuilt {$asset}...\n");

        $bin = self::fetchUrl($url);
        if (null === $bin || \strlen($bin) < 4096 || !self::looksLikeSharedLibrary($bin)) {
            return null;
        }

        $sums = self::fetchUrl($baseUrl.'/SHA256SUMS.txt') ?? self::fetchUrl($baseUrl.'/SHA256SUMS');
        if (null === $sums || !self::verifyAssetChecksum($bin, $sums, $asset)) {
            fwrite(\STDERR, "Checksum verification failed for {$asset}; refusing to install unverified binary.\n");

            return null;
        }

        $tmp = $dest.'.tmp.'.getmypid();
        if (false === @file_put_contents($tmp, $bin)) {
            return null;
        }
        @chmod($tmp, 0755);
        if (!@rename($tmp, $dest)) {
            @unlink($tmp);

            return null;
        }

        return $dest;
    }

    public static function parseSha256Sums(string $content, string $asset): ?string
    {
        foreach (preg_split('/\r?\n/', $content) ?: [] as $line) {
            $line = trim($line);
            if ('' === $line || str_starts_with($line, '#')) {
                continue;
            }
            if (preg_match('/^([0-9a-fA-F]{64})\s+\*?(.+)$/', $line, $m)) {
                $name = basename(trim($m[2]));
                if ($name === $asset) {
                    return strtolower($m[1]);
                }
            }
        }

        return null;
    }

    public static function verifyAssetChecksum(string $bytes, string $sumsContent, string $asset): bool
    {
        $expected = self::parseSha256Sums($sumsContent, $asset);
        if (null === $expected) {
            return false;
        }

        return hash_equals($expected, hash('sha256', $bytes));
    }


    public function canLoadExtension(string $path): bool
    {
        $nullDev = 'Windows' === \PHP_OS_FAMILY ? 'NUL' : '/dev/null';
        $proc = @proc_open(
            [PHP_BINARY, '-n', '-d', Application::iniSetting('extension', $path), '-r', 'echo extension_loaded("zendtop") ? "OK" : "NO";'],
            [0 => ['file', $nullDev, 'r'], 1 => ['pipe', 'w'], 2 => ['file', $nullDev, 'w']],
            $pipes,
            getcwd() ?: null,
            getenv(),
        );
        if (!\is_resource($proc)) {
            return false;
        }
        $out = trim((string) stream_get_contents($pipes[1]));
        fclose($pipes[1]);
        $code = proc_close($proc);

        return 0 === $code && 'OK' === $out;
    }


    protected static function fetchUrl(string $url): ?string
    {
        if (\in_array(strtolower(trim((string) \ini_get('allow_url_fopen'))), ['1', 'on', 'true', 'yes'], true)) {
            $ctx = stream_context_create([
                'http' => [
                    'timeout' => 20,
                    'follow_location' => 1,
                    'user_agent' => 'zendtop/'.Application::VERSION,
                ],
            ]);
            $bin = @file_get_contents($url, false, $ctx);
            if (\is_string($bin) && '' !== $bin) {
                return $bin;
            }
        }

        // Fallback to curl CLI when allow_url_fopen is disabled or TLS streams fail
        $proc = @proc_open(
            ['curl', '-fsSL', '--max-time', '25', $url],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
        );
        if (!\is_resource($proc)) {
            return null;
        }
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        return 0 === $code && \is_string($out) && '' !== $out ? $out : null;
    }

    protected static function looksLikeSharedLibrary(string $bytes): bool
    {
        if ('MZ' === substr($bytes, 0, 2)) {
            return true;
        }
        $magic = substr($bytes, 0, 4);

        return "\x7fELF" === $magic
            || "\xcf\xfa\xed\xfe" === $magic
            || "\xfe\xed\xfa\xcf" === $magic
            || "\xca\xfe\xba\xbe" === $magic;
    }

    /**
     * @param list<string> $cmd
     * @return list<string>
     */
}
