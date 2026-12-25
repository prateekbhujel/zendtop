<?php

declare(strict_types=1);

namespace ZendTop\Tests;

use PHPUnit\Framework\TestCase as BaseTestCase;
use ZendTop\Profile\Profile;
use ZendTop\Profile\ProfileLoader;
use ZendTop\Terminal\TerminalDriver;

abstract class TestCase extends BaseTestCase
{
    private ?string $tmpDir = null;

    /** @var array{dir: string, slowFile: string, fastFile: string, htmlFile: string, slow: Profile, fast: Profile, slowOut: string, fastOut: string}|null */
    private static ?array $demoCache = null;

    protected function tearDown(): void
    {
        if (null !== $this->tmpDir) {
            self::removeDir($this->tmpDir);
            $this->tmpDir = null;
        }
        parent::tearDown();
    }

    protected static function rootDir(): string
    {
        return dirname(__DIR__);
    }

    protected static function extPath(): string
    {
        $override = trim((string) getenv('ZENDTOP_EXTENSION'));
        if ('' !== $override && is_file($override)) {
            return $override;
        }

        return self::rootDir().'/ext/modules/'.('Windows' === \PHP_OS_FAMILY ? 'php_zendtop.dll' : 'zendtop.so');
    }

    protected static function binPath(): string
    {
        return self::rootDir().'/bin/zendtop';
    }

    protected static function nullDevice(): string
    {
        return 'Windows' === \PHP_OS_FAMILY ? 'NUL' : '/dev/null';
    }

    protected function tmpDir(): string
    {
        if (null === $this->tmpDir) {
            $this->tmpDir = sys_get_temp_dir().'/zendtop-test-'.getmypid().'-'.bin2hex(random_bytes(4));
            mkdir($this->tmpDir, 0777, true);
        }

        return $this->tmpDir;
    }

    /**
     * @param list<string>          $cmd
     * @param array<string, string> $env
     * @return array{0: int, 1: string, 2: string}
     */
    protected static function runShell(array $cmd, array $env = [], ?string $cwd = null): array
    {
        $fullEnv = array_merge(getenv(), $env);
        $spec = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $proc = proc_open($cmd, $spec, $pipes, $cwd, $fullEnv);
        if (!\is_resource($proc)) {
            return [-1, '', 'proc_open failed'];
        }
        fclose($pipes[0]);
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $code = proc_close($proc);

        return [$code, (string) $out, (string) $err];
    }

    protected static function dummyDriver(): TerminalDriver
    {
        return new class implements TerminalDriver {
            public function backendName(): string
            {
                return 'test';
            }

            public function enter(bool $inline = false): void {}

            public function leave(): void {}

            public function size(): array
            {
                return ['cols' => 128, 'rows' => 32];
            }

            public function supportsTrueColor(): bool
            {
                return true;
            }

            public function write(string $data): void {}

            public function setTitle(string $title): void {}

            public function readKey(float $timeoutSec = 0.05): ?string
            {
                return 'q';
            }
        };
    }

    protected static function allocateFreePort(): int
    {
        $sock = @stream_socket_server('tcp://127.0.0.1:0', $eno, $estr);
        if (\is_resource($sock)) {
            $name = stream_socket_get_name($sock, false);
            fclose($sock);
            if (\is_string($name) && preg_match('/:(\d+)$/', $name, $m)) {
                return (int) $m[1];
            }
        }

        return random_int(23000, 39000);
    }

    protected static function waitForPort(int $port, float $timeoutSec = 3.0): bool
    {
        $deadline = microtime(true) + $timeoutSec;
        while (microtime(true) < $deadline) {
            $sock = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.05);
            if (\is_resource($sock)) {
                fclose($sock);

                return true;
            }
            usleep(50_000);
        }

        return false;
    }

    /** @param resource|false $proc */
    protected static function terminateProcess($proc): void
    {
        if (!\is_resource($proc)) {
            return;
        }
        $st = proc_get_status($proc);
        $pid = (int) ($st['pid'] ?? 0);
        @proc_terminate($proc);
        if ('Windows' === \PHP_OS_FAMILY && $pid > 0) {
            @exec('taskkill /F /T /PID '.$pid.' >NUL 2>&1');
        }
        @proc_close($proc);
    }

    /**
     * @return array{dir: string, slowFile: string, fastFile: string, htmlFile: string, slow: Profile, fast: Profile, slowOut: string, fastOut: string}
     */
    protected static function demoProfiles(): array
    {
        if (null !== self::$demoCache) {
            return self::$demoCache;
        }

        $dir = sys_get_temp_dir().'/zendtop-demo-fixture-'.getmypid().'-'.bin2hex(random_bytes(3));
        mkdir($dir, 0777, true);
        register_shutdown_function(static function () use ($dir): void {
            self::removeDir($dir);
        });

        $slowFile = $dir.'/slow.ztp';
        $fastFile = $dir.'/fast.ztp';
        $htmlFile = $dir.'/slow.html';

        [$c1, $o1, $e1] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--summary',
            '-o', $slowFile, '--html='.$htmlFile,
            '--', PHP_BINARY, self::rootDir().'/examples/demo_slow.php',
        ]);
        self::assertSame(0, $c1, "demo_slow.php failed: {$e1}");

        [$c2, $o2, $e2] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--summary',
            '-o', $fastFile,
            '--', PHP_BINARY, self::rootDir().'/examples/demo_fast.php',
        ]);
        self::assertSame(0, $c2, "demo_fast.php failed: {$e2}");

        return self::$demoCache = [
            'dir' => $dir,
            'slowFile' => $slowFile,
            'fastFile' => $fastFile,
            'htmlFile' => $htmlFile,
            'slow' => ProfileLoader::loadFile($slowFile),
            'fast' => ProfileLoader::loadFile($fastFile),
            'slowOut' => $o1,
            'fastOut' => $o2,
        ];
    }

    protected static function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ('.' === $entry || '..' === $entry) {
                continue;
            }
            $p = $dir.\DIRECTORY_SEPARATOR.$entry;
            if (is_dir($p) && !is_link($p)) {
                self::removeDir($p);
            } else {
                @unlink($p);
            }
        }
        @rmdir($dir);
    }
}
