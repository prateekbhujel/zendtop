<?php

declare(strict_types=1);

namespace ZendTop\Tests\Terminal;

use ZendTop\Tests\TestCase;

final class TerminalDriverTest extends TestCase
{
    public function testCookedWindowsPromptLeavesNextLineIntact(): void
    {
        $script = <<<'CODE'
require 'tests/bootstrap.php';
$d = new ZendTop\Terminal\WindowsTerminalDriver();
$d->enter(true);
$keys = [$d->readKey()];
$d->leave();
$d->enter(true);
for ($i = 0; $i < 5; ++$i) {
    $keys[] = $d->readKey();
}
$d->leave();
echo json_encode($keys);
CODE;
        $out = $this->runWithInput($script, "b\r\nrép\r\n");
        $this->assertStringContainsString('["b","r","\u00e9","p","enter","\u0003"]', $out);
    }

    public function testLegacyExtensionKeepsReceiptsAndStdinMode(): void
    {
        if ('Windows' === \PHP_OS_FAMILY) {
            $this->markTestSkipped('POSIX fallback');
        }
        $script = <<<'CODE'
require 'tests/bootstrap.php';
function zendtop_tty_enter(): bool { echo 'ALT'; return true; }
function zendtop_tty_leave(): void { echo 'RESTORE'; }
function zendtop_tty_read_key(int $timeout): string { return 'native'; }
$d = new ZendTop\Terminal\ZendTopTerminalDriver();
$d->enter(true);
$keys = [];
for ($i = 0; $i < 67; ++$i) {
    $keys[] = $d->readKey(0.01);
}
$d->leave();
echo json_encode([array_slice($keys, 63), stream_get_meta_data(STDIN)['blocked']]);
$d->enter();
echo $d->readKey();
$d->leave();
CODE;
        $out = $this->runWithInput($script, str_repeat('a', 63)."é名😀\e[3~");
        $this->assertStringContainsString('[["\u00e9","\u540d","\ud83d\ude00","delete"],true]ALTnativeRESTORE', $out);
        $this->assertSame(1, substr_count($out, 'ALT'));
    }

    public function testNativeKeyAndDimensionContracts(): void
    {
        foreach (['open', 'fromStdio'] as $factory) {
            $script = <<<'CODE'
namespace Time {
    if (!class_exists(Duration::class)) {
        class Duration {
            public static function fromMicroseconds(int $us): self { return new self(); }
        }
    }
}
namespace Io\Terminal {
    if (class_exists(Terminal::class)) { exit(77); }
    if (!class_exists(Terminal::class)) {
        enum Key { case Delete; case ShiftTab; }
        class Terminal {
            public static function FACTORY(): self { return new self(); }
            public function getSize(): object { return (object) ['cols'=>90,'rows'=>30]; }
            public function getDimensions(): object { return (object) ['columns'=>90,'rows'=>30]; }
            public function readKey(TIMEOUT $timeout): Key { return Key::DELETE_KEY; }
        }
    }
}
namespace {
    require 'tests/bootstrap.php';
    if (ZendTop\Terminal\NativeTerminalDriver::isAvailable()) {
        $d = new ZendTop\Terminal\NativeTerminalDriver();
        echo json_encode([$d->size(), $d->readKey()]);
    }
}
CODE;
            $core = 'fromStdio' === $factory;
            [$rc, $out, $err] = self::runShell([PHP_BINARY, '-n', '-r', strtr($script, [
                'FACTORY' => $factory, 'TIMEOUT' => $core ? '\Time\Duration' : 'float',
                'DELETE_KEY' => $core ? 'ShiftTab' : 'Delete',
            ])], [], self::rootDir());
            if (77 === $rc) {
                $this->markTestSkipped('Built-in terminal');
            }
            $this->assertSame(0, $rc, $err.$out);
            $this->assertSame([['cols' => 90, 'rows' => 30], $core ? 'backtab' : 'delete'], json_decode($out, true));
        }
    }

    public function testNativeInlineModeSkipsRedirectedOutput(): void
    {
        if ('Windows' === \PHP_OS_FAMILY || 0 !== self::runShell(['python3', '-c', 'import pty'])[0]) {
            $this->markTestSkipped('Requires python3 pty');
        }
        $py = <<<'PY'
import pty, subprocess, sys
master, slave = pty.openpty()
sys.stdout.buffer.write(subprocess.check_output(sys.argv[1:], stdin=slave))
PY;
        [$rc, $out, $err] = self::runShell([
            'python3', '-c', $py, PHP_BINARY, '-d', 'extension="'.self::extPath().'"',
            '-r', 'var_export(zendtop_tty_enter(inline: true)); zendtop_tty_leave();',
        ]);
        $this->assertSame(0, $rc, $err.$out);
        $this->assertSame('false', $out);
    }

    public function testMinttyDetectionReturnsFalseOnPipesEvenWithMsystemEnv(): void
    {
        [$rc, $out, $err] = self::runShell(
            [PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-r', 'var_export(zendtop_tty_is_mintty());'],
            ['MSYSTEM' => 'MINGW64', 'TERM_PROGRAM' => 'mintty'],
            self::rootDir(),
        );
        $this->assertSame(0, $rc, $err.$out);
        $this->assertSame('false', $out);
    }

    public function testPipedCliNeverBlocksOrInvokesWinptyWithMsystemEnv(): void
    {
        [$rc, $out, $err] = self::runShell(
            [PHP_BINARY, self::rootDir().'/bin/zendtop'],
            [
                'ZENDTOP_EXTENSION' => self::extPath(),
                'MSYSTEM' => 'MINGW64',
                'TERM_PROGRAM' => 'mintty',
            ],
            self::rootDir(),
        );
        $this->assertSame(0, $rc, $err.$out);
        $this->assertStringContainsString('zendtop v', $out);
        $this->assertStringNotContainsString('winpty', $err);
    }

    public function testZendTopDriverTakesPrecedenceOverIoTerminal(): void
    {
        $script = <<<'CODE'
namespace Time {
    if (!class_exists(Duration::class)) {
        class Duration {
            public static function fromMicroseconds(int $us): self { return new self(); }
        }
    }
}
namespace Io\Terminal {
    if (!class_exists(Terminal::class)) {
        class Terminal {
            public static function fromStdio(): self { throw new \RuntimeException('must not be selected'); }
        }
    }
}
namespace {
    require 'tests/bootstrap.php';
    $app = new ZendTop\Cli\Application(getcwd());
    echo $app->createDriver()::class;
}
CODE;
        [$rc, $out, $err] = self::runShell(
            [PHP_BINARY, '-n', '-d', 'extension="'.self::extPath().'"', '-r', $script],
            [],
            self::rootDir(),
        );
        $this->assertSame(0, $rc, $err.$out);
        $this->assertSame(\ZendTop\Terminal\ZendTopTerminalDriver::class, trim($out));
    }

    public function testPosixDriversReturnCtrlCOnStdinEofWithoutSpinning(): void
    {
        if ('Windows' === \PHP_OS_FAMILY) {
            $this->markTestSkipped('POSIX stdin EOF behavior');
        }

        $phpDriverScript = <<<'CODE'
require 'tests/bootstrap.php';
$d = new ZendTop\Terminal\PosixTerminalDriver();
echo json_encode([$d->readKey(0.05), $d->readKey(0.05)]);
CODE;
        $out = $this->runWithInput($phpDriverScript, '');
        $this->assertSame(["\x03", "\x03"], json_decode(trim($out), true));

        $cDriverScript = <<<'CODE'
echo json_encode([zendtop_tty_read_key(50), zendtop_tty_read_key(50)]);
CODE;
        $emptyFile = $this->tmpDir().'/empty-eof';
        file_put_contents($emptyFile, '');
        $proc = proc_open([PHP_BINARY, '-n', '-d', 'extension="'.self::extPath().'"', '-r', $cDriverScript], [
            0 => ['file', $emptyFile, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes, self::rootDir());
        $cOut = stream_get_contents($pipes[1]);
        $cErr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($proc), $cOut.$cErr);
        $this->assertSame(["\x03", "\x03"], json_decode(trim($cOut), true));
    }

    public function testWindowsTerminalDriverDecodesVtEscapeSequencesAndPreservesFollowUpKeys(): void
    {
        $noop = static function (int $ms): void {};

        $buf = "\e[A\e[5~\e[Z\eOA";
        $this->assertSame('up', \ZendTop\Terminal\WindowsTerminalDriver::decodeVtEscape($buf, $noop));
        $this->assertSame('pageup', \ZendTop\Terminal\WindowsTerminalDriver::decodeVtEscape($buf, $noop));
        $this->assertSame('backtab', \ZendTop\Terminal\WindowsTerminalDriver::decodeVtEscape($buf, $noop));
        $this->assertSame('up', \ZendTop\Terminal\WindowsTerminalDriver::decodeVtEscape($buf, $noop));
        $this->assertSame('', $buf);

        // Modified CSI, F5, and SGR mouse sequences must be discarded without leaking stray keys.
        $buf = "\e[1;5A\e[15~\e[<0;10;5Mq";
        $this->assertNull(\ZendTop\Terminal\WindowsTerminalDriver::decodeVtEscape($buf, $noop));
        $this->assertNull(\ZendTop\Terminal\WindowsTerminalDriver::decodeVtEscape($buf, $noop));
        $this->assertNull(\ZendTop\Terminal\WindowsTerminalDriver::decodeVtEscape($buf, $noop));
        $this->assertSame('q', $buf);

        // ESC followed by a regular key preserves the follow-up key.
        $buf = "\eq";
        $this->assertSame('escape', \ZendTop\Terminal\WindowsTerminalDriver::decodeVtEscape($buf, $noop));
        $this->assertSame('q', $buf);

        // Bare ESC still decodes as escape.
        $buf = "\e";
        $this->assertSame('escape', \ZendTop\Terminal\WindowsTerminalDriver::decodeVtEscape($buf, $noop));
        $this->assertSame('', $buf);
    }

    public function testZendTopDriverDelegatesMethodsWhenFallbackIsActive(): void
    {
        $script = <<<'CODE'
require 'tests/bootstrap.php';
function zendtop_tty_enter(bool $inline = false): bool { return false; }
function zendtop_tty_leave(): void { throw new \RuntimeException('native leave must not run'); }
function zendtop_tty_size(): array { return ['cols' => 999, 'rows' => 999]; }
function zendtop_tty_read_key(int $timeout = 50): ?string { return null; }
putenv('COLUMNS=88');
putenv('LINES=26');
$d = new ZendTop\Terminal\ZendTopTerminalDriver();
$d->enter(true);
$info = [
    'backend' => $d->backendName(),
    'size' => $d->size(),
];
$d->leave();
echo json_encode($info);
CODE;
        $out = $this->runWithInput($script, '');
        $this->assertStringContainsString('"cols":88,"rows":26', $out);
        $this->assertStringNotContainsString('999', $out);
        $expectedBackend = 'Windows' === \PHP_OS_FAMILY ? 'windows-con' : 'posix-tty';
        $this->assertStringContainsString('"backend":"'.$expectedBackend, $out);
    }

    private function runWithInput(string $script, string $input): string
    {
        $file = $this->tmpDir().'/input';
        file_put_contents($file, $input);
        $proc = proc_open([PHP_BINARY, '-n', '-d', 'disable_functions=shell_exec', '-r', $script], [
            0 => ['file', $file, 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w'],
        ], $pipes, self::rootDir());
        $out = stream_get_contents($pipes[1]);
        $err = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($proc), $out.$err);

        return $out;
    }
}
