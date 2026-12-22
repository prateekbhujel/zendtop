<?php

declare(strict_types=1);

namespace ZendTop\Tests\Cli;

use ZendTop\Cli\Application;
use ZendTop\Cli\ConfigLoader;
use ZendTop\Format;
use ZendTop\Terminal\TerminalDriver;
use ZendTop\Tests\TestCase;
use ZendTop\Tui\Ansi;
use ZendTop\Tui\ChoiceMenu;
use ZendTop\Tui\ChoiceOption;

final class InteractiveUxTest extends TestCase
{
    public function testChoiceMenuHotkeysNavigationWrapAndStrictLayout(): void
    {
        $options = [
            new ChoiceOption('A', 'Standard check', 'Fail on SQL N+1 or HTTP loops', 'std'),
            new ChoiceOption('B', 'Strict API budget', 'Standard + max 30 SQL, 64 MB RAM', 'strict'),
            new ChoiceOption('C', 'Save zendtop.json', 'Run zendtop check with no flags in CI', 'save'),
        ];
        $menu = new ChoiceMenu('Check pr.ztp', 'Choose a check preset', $options, 'Press A-C directly');

        // Direct case-insensitive A/B/C hotkeys
        $resA = $menu->handleKey('a', 2);
        $this->assertSame('select', $resA['action']);
        $this->assertSame('std', $resA['option']?->value);

        $resB = $menu->handleKey('B', 0);
        $this->assertSame('select', $resB['action']);
        $this->assertSame('strict', $resB['option']?->value);

        // Number hotkeys 1..3
        $res3 = $menu->handleKey('3', 0);
        $this->assertSame('select', $res3['action']);
        $this->assertSame('save', $res3['option']?->value);

        // Arrow & vim navigation with wrap-around
        $up = $menu->handleKey('up', 0);
        $this->assertSame('stay', $up['action']);
        $this->assertSame(2, $up['selected']);

        $down = $menu->handleKey('down', 2);
        $this->assertSame(0, $down['selected']);

        $j = $menu->handleKey('j', 0);
        $this->assertSame(1, $j['selected']);

        $enter = $menu->handleKey('enter', 1);
        $this->assertSame('select', $enter['action']);
        $this->assertSame('strict', $enter['option']?->value);

        // Cancel on Escape, Q, Ctrl+C
        foreach (['escape', 'q', 'Q', "\x03"] as $cancelKey) {
            $cancel = $menu->handleKey($cancelKey, 0);
            $this->assertSame('cancel', $cancel['action']);
            $this->assertNull($cancel['option']);
        }

        // Strict fit across standard 80x22 and compact 50x12 viewports
        foreach ([[80, 22], [50, 12]] as [$cols, $rows]) {
            $frame = $menu->renderFrame($cols, $rows, 1);
            $lines = explode("\r\n", $frame);
            $this->assertCount($rows, $lines);
            foreach ($lines as $line) {
                $this->assertSame($cols, Format::strLen(Ansi::strip($line)));
            }
            $plain = Ansi::strip($frame);
            $this->assertStringContainsString('[A]', $plain);
            $this->assertStringContainsString('[B]', $plain);
            $this->assertStringContainsString('[C]', $plain);
            $this->assertStringContainsString('A-C select', $plain);
        }

        // Direct hotkey J/Q takes precedence over j/q navigation/cancel aliases
        $jqMenu = new ChoiceMenu('Keys', 'Pick', [
            new ChoiceOption('J', 'Job mode', '', 'job'),
            new ChoiceOption('Q', 'Quick mode', '', 'quick'),
        ]);
        $this->assertSame('job', $jqMenu->handleKey('j', 0)['option']?->value);
        $this->assertSame('quick', $jqMenu->handleKey('q', 0)['option']?->value);
    }

    public function testChoiceMenuPickLifecycleHandlesResizeAndAlwaysLeavesTerminal(): void
    {
        $driver = new class(['resize', 'down', 'b']) implements TerminalDriver {
            public int $entered = 0;
            public int $left = 0;
            public int $writes = 0;
            private int $idx = 0;

            /** @param list<string> $keys */
            public function __construct(private readonly array $keys) {}

            public function backendName(): string { return 'scripted'; }
            public function enter(): void { $this->entered++; }
            public function leave(): void { $this->left++; }
            public function size(): array { return ['cols' => 80, 'rows' => 22]; }
            public function supportsTrueColor(): bool { return true; }
            public function write(string $data): void { $this->writes++; }
            public function setTitle(string $title): void {}
            public function readKey(float $timeoutSec = 0.05): ?string
            {
                return $this->keys[$this->idx++] ?? 'escape';
            }
        };

        $menu = new ChoiceMenu('Title', 'Pick one', [
            new ChoiceOption('A', 'First', 'Option A', 'first'),
            new ChoiceOption('B', 'Second', 'Option B', 'second'),
        ]);

        $picked = $menu->pick($driver);
        $this->assertSame('second', $picked?->value);
        $this->assertSame(1, $driver->entered);
        $this->assertSame(1, $driver->left);
        $this->assertGreaterThanOrEqual(3, $driver->writes);
    }

    public function testConfigLoaderAllowsZeroFlagCheckAndRejectsInvalidConfigs(): void
    {
        $dir = $this->tmpDir().'/proj';
        mkdir($dir, 0700, true);

        $this->assertNull(ConfigLoader::loadRulesFromCwd(false, $dir));

        $goodProf = $dir.'/ok.ztp';
        $n1Prof = $dir.'/n1.ztp';
        $n1Rows = [];
        for ($i = 1; $i <= 6; $i++) {
            $n1Rows[] = ['sql' => "SELECT * FROM items WHERE id = {$i}", 'ns' => 1000, 'caller' => 'load', 'file' => 'app.php', 'line' => 10];
        }
        file_put_contents($goodProf, json_encode([
            'version' => 1,
            'meta' => ['wall_ns' => 5_000_000, 'peak_mem_bytes' => 1_000_000, 'total_sql' => 1, 'total_http' => 0],
            'sql' => [['sql' => 'SELECT 1', 'ns' => 1000, 'caller' => 'load', 'file' => 'app.php', 'line' => 5]],
        ], \JSON_THROW_ON_ERROR));
        file_put_contents($n1Prof, json_encode([
            'version' => 1,
            'meta' => ['wall_ns' => 8_000_000, 'peak_mem_bytes' => 1_500_000, 'total_sql' => 6, 'total_http' => 0],
            'sql' => $n1Rows,
        ], \JSON_THROW_ON_ERROR));

        // Write starter zendtop.json and run `zendtop check` with ZERO flags!
        $cfgPath = $dir.'/zendtop.json';
        ConfigLoader::writeStarter(
            $cfgPath,
            ['no_n1' => true, 'no_http_loops' => true, 'max_sql' => 10, 'max_mem' => '64M', 'max_wall' => '200ms'],
            ['no_new_n1' => true, 'max_sql_delta' => '0'],
        );

        // Preserves existing check section if writeStarter is called again
        ConfigLoader::writeStarter($cfgPath, ['no_n1' => false], ['no_new_n1' => true]);
        $reloaded = ConfigLoader::loadRulesFromCwd(false, $dir);
        $this->assertSame(10, $reloaded['max_sql'] ?? null);

        $cwd = getcwd();
        try {
            chdir($dir);

            // Single-profile check with ZERO flags passes on clean profile, fails on N+1 profile
            [$rcOk, $outOk] = self::runShell([PHP_BINARY, self::binPath(), 'check', 'ok.ztp']);
            $this->assertSame(0, $rcOk, $outOk);
            $this->assertStringContainsString('[PASS] SQL N+1', $outOk);

            [$rcFail, $outFail] = self::runShell([PHP_BINARY, self::binPath(), 'check', 'n1.ztp']);
            $this->assertSame(1, $rcFail, $outFail);
            $this->assertStringContainsString('[FAIL] SQL N+1', $outFail);

            // Two-profile compare check with ZERO flags catches regression
            [$rcCmp, $outCmp] = self::runShell([PHP_BINARY, self::binPath(), 'check', 'ok.ztp', 'n1.ztp']);
            $this->assertSame(1, $rcCmp, $outCmp);
            $this->assertStringContainsString('[FAIL] SQL N+1 delta', $outCmp);
            $this->assertStringContainsString('[FAIL] SQL queries delta', $outCmp);

            // Explicit CLI flag overrides zendtop.json
            [$rcOverride, $outOverride] = self::runShell([PHP_BINARY, self::binPath(), 'check', 'n1.ztp', '--max-sql=10']);
            $this->assertSame(0, $rcOverride, $outOverride);

            // Invalid/unknown rule key exits 2 with clear message
            file_put_contents($cfgPath, '{"check":{"unknown_rule":true}}');
            [$rcBad, , $errBad] = self::runShell([PHP_BINARY, self::binPath(), 'check', 'ok.ztp']);
            $this->assertSame(2, $rcBad);
            $this->assertStringContainsString('Unknown rule', $errBad);

            // Compare section without baseline rule exits 2
            file_put_contents($cfgPath, '{"compare":{"no_n1":true}}');
            [$rcNoBase, , $errNoBase] = self::runShell([PHP_BINARY, self::binPath(), 'check', 'ok.ztp', 'n1.ztp']);
            $this->assertSame(2, $rcNoBase);
            $this->assertStringContainsString('requires at least one baseline rule', $errNoBase);
        } finally {
            chdir($cwd);
        }
    }

    public function testDiscoveryAndCommandLineSplitting(): void
    {
        $dir = $this->tmpDir().'/scan';
        mkdir($dir.'/vendor', 0700, true);
        mkdir($dir.'/profiles', 0700, true);
        file_put_contents($dir.'/artisan', '#!/usr/bin/env php');
        file_put_contents($dir.'/report.php', '<?php');
        file_put_contents($dir.'/vendor/ignored.ztp', '{}');
        file_put_contents($dir.'/old.ztp', '{}');
        touch($dir.'/old.ztp', time() - 100);
        file_put_contents($dir.'/profiles/new.ztp', '{}');
        touch($dir.'/profiles/new.ztp', time());

        $scripts = Application::discoverPhpScripts($dir);
        $this->assertSame(['artisan', 'report.php'], $scripts);

        $ztps = Application::discoverZtpFiles($dir);
        $this->assertSame(['profiles/new.ztp', 'old.ztp'], $ztps);
        $this->assertSame(['old.ztp'], Application::discoverZtpFiles($dir, 'profiles/new.ztp'));

        $this->assertSame(
            ['php', 'my script.php', '--name=foo bar', "it's"],
            Application::splitCommandLine('php "my script.php" --name="foo bar" "it\'s"'),
        );
    }

    public function testInteractivePtyLauncherAndCheckPresetMenu(): void
    {
        if ('Windows' === \PHP_OS_FAMILY) {
            $this->markTestSkipped('POSIX PTY test');
        }
        [$pyRc] = self::runShell(['python3', '-c', 'import pty']);
        if (0 !== $pyRc) {
            $this->markTestSkipped('python3 pty not available');
        }

        $dir = $this->tmpDir().'/pty';
        mkdir($dir, 0700, true);
        $prof = $dir.'/clean.ztp';
        file_put_contents($prof, json_encode([
            'version' => 1,
            'meta' => ['script' => 'clean.php', 'wall_ns' => 5_000_000, 'peak_mem_bytes' => 1_000_000, 'total_sql' => 1],
            'sql' => [['sql' => 'SELECT 1', 'ns' => 1000, 'caller' => 'run', 'file' => 'clean.php', 'line' => 3]],
        ], \JSON_THROW_ON_ERROR));

        $py = <<<'PY'
import os, pty, select, subprocess, sys, time

cmd = sys.argv[2:]
send_key = sys.argv[1].encode()
master, slave = pty.openpty()
env = os.environ.copy()
env['TERM'] = 'xterm-256color'
proc = subprocess.Popen(cmd, stdin=slave, stdout=slave, stderr=slave, env=env, close_fds=True)
os.close(slave)

buf = bytearray()
sent = False
deadline = time.time() + 8.0
while time.time() < deadline:
    r, _, _ = select.select([master], [], [], 0.1)
    if r:
        try:
            chunk = os.read(master, 4096)
        except OSError:
            break
        if not chunk:
            break
        buf.extend(chunk)
        if not sent and (b'[A]' in buf):
            os.write(master, send_key)
            sent = True
    if proc.poll() is not None:
        # drain remaining output
        while True:
            r2, _, _ = select.select([master], [], [], 0.05)
            if not r2:
                break
            try:
                chunk = os.read(master, 4096)
            except OSError:
                break
            if not chunk:
                break
            buf.extend(chunk)
        break

os.close(master)
rc = proc.wait(timeout=2)
sys.stdout.buffer.write(buf)
sys.exit(rc)
PY;

        // 1. Bare `zendtop` in a real PTY renders the A/B menu and pressing 'h' prints full help
        [$rcHome, $outHome] = self::runShell([
            'python3', '-c', $py, 'h',
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"', self::binPath(),
        ]);
        $this->assertSame(0, $rcHome, Ansi::strip($outHome));
        $plainHome = Ansi::strip($outHome);
        $this->assertStringContainsString('What do you want to do?', $plainHome);
        $this->assertStringContainsString('Profile a local web app', $plainHome);
        $this->assertStringContainsString('zendtop doctor', $plainHome);

        // 2. `zendtop check clean.ztp` (no flags) in a real PTY shows A/B preset menu; pressing 'a' runs Standard check and passes
        [$rcCheck, $outCheck] = self::runShell([
            'python3', '-c', $py, 'a',
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"', self::binPath(), 'check', $prof,
        ]);
        $this->assertSame(0, $rcCheck, Ansi::strip($outCheck));
        $plainCheck = Ansi::strip($outCheck);
        $this->assertStringContainsString('Standard check', $plainCheck);
        $this->assertStringContainsString('[PASS] SQL N+1', $plainCheck);
        $this->assertStringContainsString('CLI equivalent:', $plainCheck);
    }
}
