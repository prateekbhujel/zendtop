<?php

declare(strict_types=1);

namespace ZendTop\Web;

/**
 * Supervises the optional local loopback web UI child process with guaranteed teardown.
 */
final class WebUiProcess
{
    /** @var resource|null */
    private mixed $proc;

    /** @var array<int, resource> */
    private array $pipes;

    /** @var list<string> */
    private array $tempFiles;

    /**
     * @param resource $proc
     * @param array<int, resource> $pipes
     * @param list<string> $tempFiles
     */
    private function __construct(
        mixed $proc,
        array $pipes,
        private readonly string $url,
        private readonly int $port,
        array $tempFiles = [],
    ) {
        $this->proc = $proc;
        $this->pipes = $pipes;
        $this->tempFiles = $tempFiles;
    }

    /**
     * Launches the read-only loopback web UI child process without loading ext-zendtop.
     *
     * @param string|array<int|string, string> $watchDirs
     */
    public static function start(
        string $rootDir,
        string|array $watchDirs,
        string $modeTitle,
        string $targetLabel,
        ?string $appUrl = null,
        int $preferredPort = 0,
        bool $strictPort = false,
    ): self {
        $serverScript = $rootDir.\DIRECTORY_SEPARATOR.'src'.\DIRECTORY_SEPARATOR.'Web'.\DIRECTORY_SEPARATOR.'server.php';
        if (!is_file($serverScript)) {
            throw new \RuntimeException("Missing web UI server entrypoint: {$serverScript}");
        }

        $resolvedWatchDirs = self::resolveWatchDirs($watchDirs);

        $config = json_encode([
            'watchDirs' => $resolvedWatchDirs,
            'mode' => $modeTitle,
            'target' => $targetLabel,
            'appUrl' => $appUrl,
            'port' => $preferredPort,
            'strictPort' => $strictPort,
        ], \JSON_THROW_ON_ERROR);

        $env = getenv();
        unset(
            $env['ZENDTOP_OUT'],
            $env['ZENDTOP_OUT_DIR'],
            $env['ZENDTOP_TRIGGER'],
            $env['ZENDTOP_INTERNALS'],
            $env['ZENDTOP_ALL_INTERNALS'],
        );
        $env['ZENDTOP_WEB_CONFIG'] = $config;

        $cmd = [
            PHP_BINARY,
            '-n',
            $serverScript,
        ];

        $isWindows = 'Windows' === \PHP_OS_FAMILY;
        $tempFiles = [];
        if ($isWindows) {
            // Avoid stream_select() on anonymous Win32 pipes, which is unsupported on newer PHP builds.
            $token = bin2hex(random_bytes(8));
            $outFile = sys_get_temp_dir().\DIRECTORY_SEPARATOR.'zendtop-web-'.$token.'.out';
            $errFile = sys_get_temp_dir().\DIRECTORY_SEPARATOR.'zendtop-web-'.$token.'.err';
            $tempFiles = [$outFile, $errFile];
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['file', $outFile, 'wb'],
                2 => ['file', $errFile, 'wb'],
            ];
        } else {
            $outFile = null;
            $errFile = null;
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
        }

        $proc = proc_open($cmd, $descriptors, $pipes, $rootDir, $env);
        if (!\is_resource($proc)) {
            self::cleanupTempFiles($tempFiles);
            throw new \RuntimeException('Failed to start zendtop local web UI process.');
        }

        $buf = '';
        $errBuf = '';
        $deadline = microtime(true) + ($isWindows ? 5.0 : 3.0);
        $boundUrl = null;
        $boundPort = 0;

        if ($isWindows && null !== $outFile && null !== $errFile) {
            while (microtime(true) < $deadline) {
                $content = is_file($outFile) ? @file_get_contents($outFile) : false;
                if (\is_string($content) && 1 === preg_match('/^ZENDTOP_WEB_READY (http:\/\/127\.0\.0\.1:(\d+))\r?\n/m', $content, $m)) {
                    $boundUrl = $m[1];
                    $boundPort = (int) $m[2];
                    break;
                }
                $st = proc_get_status($proc);
                if (!$st['running']) {
                    $err = is_file($errFile) ? @file_get_contents($errFile) : false;
                    $errBuf = \is_string($err) ? $err : '';
                    break;
                }
                usleep(25_000);
            }
            if (null === $boundUrl && '' === $errBuf && is_file($errFile)) {
                $err = @file_get_contents($errFile);
                $errBuf = \is_string($err) ? $err : '';
            }
        } else {
            stream_set_blocking($pipes[1], false);
            stream_set_blocking($pipes[2], false);

            while (microtime(true) < $deadline) {
                $read = [$pipes[1], $pipes[2]];
                $write = null;
                $except = null;
                $changed = @stream_select($read, $write, $except, 0, 50_000);
                if ($changed > 0) {
                    if (\in_array($pipes[1], $read, true)) {
                        $chunk = @fread($pipes[1], 1024);
                        if (\is_string($chunk) && '' !== $chunk) {
                            $buf .= $chunk;
                            if (1 === preg_match('/^ZENDTOP_WEB_READY (http:\/\/127\.0\.0\.1:(\d+))\r?\n/m', $buf, $m)) {
                                $boundUrl = $m[1];
                                $boundPort = (int) $m[2];
                                break;
                            }
                        }
                    }
                    if (\in_array($pipes[2], $read, true)) {
                        $chunk = @fread($pipes[2], 1024);
                        if (\is_string($chunk) && '' !== $chunk) {
                            $errBuf .= $chunk;
                        }
                    }
                }
                $st = proc_get_status($proc);
                if (!$st['running']) {
                    $errBuf .= (string) @stream_get_contents($pipes[2]);
                    break;
                }
            }
        }

        if (null === $boundUrl || $boundPort <= 0) {
            self::terminateProc($proc, $pipes, $tempFiles);
            $detail = trim($errBuf);
            throw new \RuntimeException(
                '' !== $detail
                    ? $detail
                    : 'Timed out waiting for zendtop local web UI to listen on 127.0.0.1.',
            );
        }

        return new self($proc, $pipes, $boundUrl, $boundPort, $tempFiles);
    }

    public function url(): string
    {
        return $this->url;
    }

    public function port(): int
    {
        return $this->port;
    }

    public function isRunning(): bool
    {
        return \is_resource($this->proc) && proc_get_status($this->proc)['running'];
    }

    public function stop(): void
    {
        if (!\is_resource($this->proc)) {
            return;
        }
        self::terminateProc($this->proc, $this->pipes, $this->tempFiles);
        $this->proc = null;
        $this->pipes = [];
        $this->tempFiles = [];
    }

    public function __destruct()
    {
        $this->stop();
    }

    /**
     * Resolves relative watch paths against the caller's working directory before the web
     * child process starts with $rootDir as its cwd.
     *
     * @param string|array<int|string, string> $watchDirs
     * @return string|array<int|string, string>
     */
    public static function resolveWatchDirs(string|array $watchDirs, ?string $baseDir = null): string|array
    {
        $cwd = $baseDir ?? (getcwd() ?: '');
        if (\is_string($watchDirs)) {
            return self::resolveWatchPath($watchDirs, $cwd);
        }

        $resolved = [];
        foreach ($watchDirs as $key => $dir) {
            $resolved[$key] = self::resolveWatchPath($dir, $cwd);
        }

        return $resolved;
    }

    private static function resolveWatchPath(string $path, string $baseDir): string
    {
        if ('' === $path || self::isAbsolutePath($path) || '' === $baseDir) {
            return $path;
        }
        $candidate = rtrim($baseDir, '/\\').\DIRECTORY_SEPARATOR.$path;
        $real = realpath($candidate);

        return false !== $real ? $real : $candidate;
    }

    private static function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/')
            || str_starts_with($path, '\\')
            || 1 === preg_match('/^[A-Za-z]:[\/\\\\]/', $path);
    }

    /**
     * @param resource $proc
     * @param array<int, resource> $pipes
     * @param list<string> $tempFiles
     */
    private static function terminateProc(mixed $proc, array $pipes, array $tempFiles = []): void
    {
        $st = proc_get_status($proc);
        $pid = (int) ($st['pid'] ?? 0);

        // Closing stdin wakes the POSIX event loop cleanly even before signals arrive.
        foreach ($pipes as $pipe) {
            if (\is_resource($pipe)) {
                @fclose($pipe);
            }
        }

        @proc_terminate($proc);
        if ('Windows' === \PHP_OS_FAMILY && $pid > 0) {
            @exec('taskkill /F /T /PID '.$pid.' >NUL 2>&1');
        } elseif ($pid > 0) {
            $deadline = microtime(true) + 1.0;
            while (microtime(true) < $deadline && proc_get_status($proc)['running']) {
                usleep(20_000);
            }
            if (proc_get_status($proc)['running']) {
                @proc_terminate($proc, 9);
            }
        }
        @proc_close($proc);
        self::cleanupTempFiles($tempFiles);
    }

    /** @param list<string> $files */
    private static function cleanupTempFiles(array $files): void
    {
        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
            }
        }
    }
}
