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
    public function testChoiceMenuHotkeysNavigationWrapAndInlineLayout(): void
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

        // Inline rounded box fits cleanly within terminal width on both 80x22 and 50x12
        foreach ([[80, 22], [50, 12], [36, 8]] as [$cols, $rows]) {
            $frame = $menu->renderFrame($cols, $rows, 1);
            $lines = explode("\r\n", $frame);
            $this->assertSame(\count($options) + 3, \count($lines));
            foreach ($lines as $line) {
                $this->assertTrue(Format::strLen(Ansi::strip($line)) <= $cols);
            }
            $plain = Ansi::strip($frame);
            $this->assertStringContainsString('╭', $plain);
            $this->assertStringContainsString('╰', $plain);
            $this->assertStringContainsString('[A]', $plain);
            $this->assertStringContainsString('[B]', $plain);
            $this->assertStringContainsString('[C]', $plain);
        }

        foreach ([$menu->renderMultiFrame(34, 5, 2, [2 => true]), ChoiceMenu::renderTextFrame('File', 'p', 1, '', [str_repeat('p', 80)], 34)] as $frame) {
            foreach (explode("\r\n", $frame) as $line) {
                $this->assertTrue(Ansi::visibleLen($line) <= 34, Ansi::strip($line));
            }
        }

        // Direct hotkey J/Q takes precedence over j/q navigation/cancel aliases
        $jqMenu = new ChoiceMenu('Keys', 'Pick', [
            new ChoiceOption('J', 'Job mode', '', 'job'),
            new ChoiceOption('Q', 'Quick mode', '', 'quick'),
        ]);
        $this->assertSame('job', $jqMenu->handleKey('j', 0)['option']?->value);
        $this->assertSame('quick', $jqMenu->handleKey('q', 0)['option']?->value);
    }

    public function testInlineMultiselectAndTextInputWithDidYouMeanCompletion(): void
    {
        $scripted = static function (array $keys): TerminalDriver {
            return new class($keys) implements TerminalDriver {
                public bool $enteredInline = false;
                public int $left = 0;
                public string $output = '';
                private int $idx = 0;

                /** @param list<string> $keys */
                public function __construct(private readonly array $keys) {}

                public function backendName(): string { return 'scripted'; }
                public function enter(bool $inline = false): void { $this->enteredInline = $inline; }
                public function leave(): void { $this->left++; }
                public function size(): array { return ['cols' => 80, 'rows' => 22]; }
                public function supportsTrueColor(): bool { return true; }
                public function write(string $data): void { $this->output .= $data; }
                public function setTitle(string $title): void {}
                public function readKey(float $timeoutSec = 0.05): ?string
                {
                    return $this->keys[$this->idx++] ?? 'escape';
                }
            };
        };

        // 1. Inline select uses inline mode and collapses to a receipt
        $drv1 = $scripted(['resize', 'down', 'b']);
        $menu = new ChoiceMenu('Title', 'Pick one', [
            new ChoiceOption('A', 'First', 'Option A', 'first'),
            new ChoiceOption('B', 'Second', 'Option B', 'second'),
        ]);
        $picked = $menu->pick($drv1);
        $this->assertSame('second', $picked?->value);
        $this->assertTrue($drv1->enteredInline);
        $this->assertSame(1, $drv1->left);
        $this->assertStringContainsString('✓ Pick one', Ansi::strip($drv1->output));

        // 2. Inline multi-select checkboxes toggle with Space & letter hotkeys and confirm with Enter
        $drv2 = $scripted(['c', 'down', ' ', 'enter']);
        $multi = new ChoiceMenu('pr.ztp', 'Which checks?', [
            new ChoiceOption('A', 'N+1', '', 'n1'),
            new ChoiceOption('B', 'HTTP loops', '', 'http'),
            new ChoiceOption('C', 'Max SQL', '', 'sql'),
        ]);
        $chosen = $multi->pickMany($drv2, [0, 1]);
        $this->assertNotNull($chosen);
        // Starts with [0,1], 'c' toggles [2] on (cursor=2), 'down' wraps to 0, ' ' toggles [0] off -> [1, 2]
        $this->assertSame(['http', 'sql'], array_map(static fn (ChoiceOption $o): string => (string) $o->value, $chosen));
        $this->assertTrue($drv2->enteredInline);
        $this->assertSame(1, $drv2->left);
        $this->assertStringContainsString('[✓]', Ansi::strip($drv2->output));

        // 3. Inline text input supports typing, backspace, cursor editing, and "Did you mean?" Tab completion
        $this->assertSame('report.php', ChoiceMenu::findSuggestion('rep', ['artisan', 'report.php']));
        $this->assertSame('report.php', ChoiceMenu::findSuggestion('reprot.php', ['artisan', 'report.php']));
        $this->assertNull(ChoiceMenu::findSuggestion('report.php', ['report.php']));

        $drv3 = $scripted(['r', 'e', 'p', 'x', 'backspace', 'tab', 'enter']);
        $typed = ChoiceMenu::text($drv3, 'Which PHP script?', 'report.php', '', ['artisan', 'report.php']);
        $this->assertSame('report.php', $typed);
        $this->assertTrue($drv3->enteredInline);
        $this->assertSame(1, $drv3->left);
        $plain3 = Ansi::strip($drv3->output);
        $this->assertStringContainsString('Did you mean: report.php', $plain3);
        $this->assertStringContainsString('✓ Which PHP script?', $plain3);

        // Command typo suggestions
        $this->assertSame('check', Application::suggestCommand('chek'));
        $this->assertSame('serve', Application::suggestCommand('serv'));
        $this->assertSame('doctor', Application::suggestCommand('doctr'));
        $this->assertNull(Application::suggestCommand('completely-unrelated'));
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

        $cfgPath = $dir.'/zendtop.json';
        ConfigLoader::writeStarter(
            $cfgPath,
            ['no_n1' => true, 'no_http_loops' => true, 'max_sql' => 10, 'max_mem' => '64M', 'max_wall' => '200ms'],
            ['no_new_n1' => true, 'max_sql_delta' => '0'],
        );

        ConfigLoader::writeStarter($cfgPath, ['no_n1' => false], ['no_new_n1' => true]);
        $reloaded = ConfigLoader::loadRulesFromCwd(false, $dir);
        $this->assertSame(10, $reloaded['max_sql'] ?? null);

        $cwd = getcwd();
        try {
            chdir($dir);

            [$rcOk, $outOk] = self::runShell([PHP_BINARY, self::binPath(), 'check', 'ok.ztp']);
            $this->assertSame(0, $rcOk, $outOk);
            $this->assertStringContainsString('[PASS] SQL N+1', $outOk);

            [$rcFail, $outFail] = self::runShell([PHP_BINARY, self::binPath(), 'check', 'n1.ztp']);
            $this->assertSame(1, $rcFail, $outFail);
            $this->assertStringContainsString('[FAIL] SQL N+1', $outFail);

            [$rcCmp, $outCmp] = self::runShell([PHP_BINARY, self::binPath(), 'check', 'ok.ztp', 'n1.ztp']);
            $this->assertSame(1, $rcCmp, $outCmp);
            $this->assertStringContainsString('[FAIL] SQL N+1 delta', $outCmp);
            $this->assertStringContainsString('[FAIL] SQL queries delta', $outCmp);

            [$rcOverride, $outOverride] = self::runShell([PHP_BINARY, self::binPath(), 'check', 'n1.ztp', '--max-sql=10']);
            $this->assertSame(0, $rcOverride, $outOverride);

            file_put_contents($cfgPath, '{"check":{"unknown_rule":true}}');
            [$rcBad, , $errBad] = self::runShell([PHP_BINARY, self::binPath(), 'check', 'ok.ztp']);
            $this->assertSame(2, $rcBad);
            $this->assertStringContainsString('Unknown rule', $errBad);

            file_put_contents($cfgPath, '{"compare":{"no_n1":true}}');
            [$rcNoBase, , $errNoBase] = self::runShell([PHP_BINARY, self::binPath(), 'check', 'ok.ztp', 'n1.ztp']);
            $this->assertSame(2, $rcNoBase);
            $this->assertStringContainsString('requires at least one baseline rule', $errNoBase);
        } finally {
            chdir($cwd);
        }
    }

    public function testSavingOnlySelectedChecksPreservesOtherRules(): void
    {
        $dir = $this->tmpDir();
        $path = $dir.'/zendtop.json';
        ConfigLoader::writeStarter($path, ['no_n1' => true], []);
        $this->assertNull(ConfigLoader::loadRulesFromCwd(true, $dir));
        file_put_contents($path, '{"check":{"no_n1":false},"compare":{"max_http_delta":"5%"}}');
        ConfigLoader::writeStarter($path, ['max_sql' => 0], []);
        $this->assertSame(['max_sql' => 0], ConfigLoader::loadRulesFromCwd(false, $dir));
        $this->assertSame(['kind' => 'pct', 'value' => 5.0], ConfigLoader::loadRulesFromCwd(true, $dir)['max_http_delta']);

        foreach (['{', '{"check":"bad"}', '{"compare":{"typo":true}}'] as $invalid) {
            file_put_contents($path, $invalid);
            try {
                ConfigLoader::writeStarter($path, ['max_sql' => 1], []);
                $this->fail('Invalid config was overwritten');
            } catch (\RuntimeException) {
                $this->assertSame($invalid, file_get_contents($path));
            }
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

        // Composer package repo: composer.json bin entries + PHP test runners (non-PHP bins excluded)
        $pkgDir = $this->tmpDir().'/pkg';
        mkdir($pkgDir.'/bin', 0700, true);
        mkdir($pkgDir.'/vendor/bin', 0700, true);
        file_put_contents($pkgDir.'/composer.json', json_encode([
            'bin' => ['bin/my-tool', 'bin/shell-only', '../escape.php'],
        ], \JSON_THROW_ON_ERROR));
        file_put_contents($pkgDir.'/bin/my-tool', "#!/usr/bin/env php\n<?php echo 1;\n");
        file_put_contents($pkgDir.'/bin/shell-only', "#!/bin/sh\necho hi\n");
        file_put_contents($pkgDir.'/vendor/bin/simple-phpunit', "#!/usr/bin/env php\n<?php\n");
        $this->assertSame(['bin/my-tool', 'vendor/bin/simple-phpunit'], Application::discoverPhpScripts($pkgDir));

        $ztps = Application::discoverZtpFiles($dir);
        $this->assertSame(['profiles/new.ztp', 'old.ztp'], $ztps);
        $this->assertSame(['old.ztp'], Application::discoverZtpFiles($dir, 'profiles/new.ztp'));

        $this->assertSame(
            ['php', 'my script.php', '--name=foo bar', "it's"],
            Application::splitCommandLine('php "my script.php" --name="foo bar" "it\'s"'),
        );
        $this->assertSame(['task.php', '', '0'], Application::splitCommandLine('task.php "" 0'));
        try {
            Application::splitCommandLine('task.php "wrong path');
            $this->fail('Unclosed quote should not run a partial command');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('quote', $e->getMessage());
        }
    }

    public function testInteractivePtyInlinePromptsMultiselectTextCompletionAndDidYouMean(): void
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
        file_put_contents($dir.'/report.php', '<?php echo "REPORT_OK\n";');

        $py = <<<'PY'
import json, os, pty, select, subprocess, sys, time

steps = json.loads(sys.argv[1])
cwd = sys.argv[2]
cmd = sys.argv[3:]
master, slave = pty.openpty()
env = os.environ.copy()
env['TERM'] = 'xterm-256color'
proc = subprocess.Popen(cmd, stdin=slave, stdout=slave, stderr=slave, cwd=cwd, env=env, close_fds=True)
os.close(slave)

buf = bytearray()
step_idx = 0
cursor_pos = 0
deadline = time.time() + 10.0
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
        if step_idx < len(steps):
            wait_str, send_str = steps[step_idx]
            if wait_str.encode() in buf[cursor_pos:]:
                cursor_pos = len(buf)
                time.sleep(0.04)
                os.write(master, send_str.encode())
                step_idx += 1
    if proc.poll() is not None:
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

        // Reading help in a terminal must not start a second PHP process.
        foreach (['run', 'serve', 'watch', 'view', 'diff'] as $cmd) {
            foreach (['--help', '-h'] as $flag) {
                [$rcHelp, $outHelp] = self::runShell([
                    'python3', '-c', $py, '[]', $dir,
                    PHP_BINARY, '-n', '-d', 'disable_functions=proc_open', self::binPath(), $cmd, $flag,
                ], ['ZENDTOP_EXTENSION' => self::extPath()]);
                $this->assertSame(0, $rcHelp, $outHelp);
                $this->assertStringContainsString("Usage: zendtop {$cmd}", $outHelp);
            }
        }

        file_put_contents($dir.'/forward.php', '<?php echo "SCRIPT_ARG=".$argv[1].PHP_EOL;');
        [$rcFwd, $outFwd] = self::runShell([
            'python3', '-c', $py, json_encode([['Overview', 'q']]), $dir,
            PHP_BINARY, self::binPath(), 'run', '--', 'php', 'forward.php', '--help',
        ], ['ZENDTOP_EXTENSION' => self::extPath()]);
        $this->assertSame(0, $rcFwd, Ansi::strip($outFwd));
        $this->assertStringContainsString('SCRIPT_ARG=--help', $outFwd);
        $this->assertStringContainsString("\e[?1049h", $outFwd);

        // 1. Bare `zendtop` opens inline (no alternate screen wipe), pressing 'h' collapses to receipt and prints full help
        [$rcHome, $outHome] = self::runShell([
            'python3', '-c', $py, json_encode([['[A]', 'h']]), $dir,
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"', self::binPath(),
        ]);
        $this->assertSame(0, $rcHome, Ansi::strip($outHome));
        $this->assertStringNotContainsString("\e[?1049h", $outHome);
        $plainHome = Ansi::strip($outHome);
        $this->assertStringContainsString('What do you want to do?', $plainHome);
        $this->assertStringContainsString('✓ What do you want to do?', $plainHome);
        $this->assertStringContainsString('zendtop doctor', $plainHome);

        // 2. `zendtop check clean.ztp` opens inline multiselect checkboxes; 'c' toggles Max 30 SQL, Enter runs check
        [$rcCheck, $outCheck] = self::runShell([
            'python3', '-c', $py, json_encode([['Max 30 SQL', "c\r"]]), $dir,
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"', self::binPath(), 'check', $prof,
        ]);
        $this->assertSame(0, $rcCheck, Ansi::strip($outCheck));
        $plainCheck = Ansi::strip($outCheck);
        $this->assertStringContainsString('[✓] Fail on SQL N+1 queries', $plainCheck);
        $this->assertStringContainsString('[PASS] SQL queries', $plainCheck);
        $this->assertStringContainsString('--max-sql=30', $plainCheck);

        // 3. Typo `zendtop chek clean.ztp --no-n1` asks "Did you mean check?", pressing 'y' runs it
        [$rcTypo, $outTypo] = self::runShell([
            'python3', '-c', $py, json_encode([['Did you mean "check"?', 'y']]), $dir,
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"', self::binPath(), 'chek', $prof, '--no-n1',
        ]);
        $this->assertSame(0, $rcTypo, Ansi::strip($outTypo));
        $this->assertStringContainsString('[PASS] SQL N+1', Ansi::strip($outTypo));

        // 4. Guided Laravel-style `zendtop run`: press 't' (type script), type 'rep' + Tab (completes report.php) + Enter, 'b' (save), Enter (default report.ztp)
        [$rcRun, $outRun] = self::runShell([
            'python3', '-c', $py,
            json_encode([
                ['Type a script', 't'],
                ['report.php or php artisan test', "rep\t\r"],
                ['Summary + save', 'b'],
                ['Save profile as', "\r"],
            ]),
            $dir,
            PHP_BINARY, self::binPath(), 'run',
        ]);
        $this->assertSame(0, $rcRun, Ansi::strip($outRun));
        $plainRun = Ansi::strip($outRun);
        $this->assertStringContainsString('Did you mean: report.php', $plainRun);
        $this->assertStringContainsString('zendtop summary', $plainRun);
        $this->assertFileExists($dir.'/report.ztp');

        file_put_contents($dir.'/order list.php', '<?php echo "ORDER_OK\n";');
        [$rc, $out] = self::runShell([
            'python3', '-c', $py, json_encode([
                ['Type a script', 't'], ['report.php or php artisan test', "ord\t\r"],
                ['Summary + save', 'b'], ['Save profile as', "\r"],
            ]), $dir, PHP_BINARY, self::binPath(), 'run',
        ]);
        $this->assertSame(0, $rc, Ansi::strip($out));
        $this->assertFileExists($dir.'/order-list.ztp');

        [$rc, $out] = self::runShell([
            'python3', '-c', $py, json_encode([['Max 30 SQL', "abf\r"]]), $dir,
            PHP_BINARY, self::binPath(), 'check', $prof,
        ]);
        $this->assertSame(2, $rc, Ansi::strip($out));
        $this->assertStringContainsString('Select at least one check', $out);
        $this->assertFalse(is_file($dir.'/zendtop.json'));

        [$rc, $out] = self::runShell([
            'python3', '-c', $py, json_encode([['Zero SQL', "cdf\r"]]), $dir,
            PHP_BINARY, self::binPath(), 'check', 'clean.ztp', 'report.ztp',
        ]);
        $this->assertSame(0, $rc, Ansi::strip($out));
        $this->assertStringNotContainsString('Warning:', $out);
        $this->assertStringContainsString('[PASS] SQL queries delta', $out);
        $this->assertStringContainsString('[PASS] HTTP calls delta', $out);
        $this->assertSame(['kind' => 'abs', 'value' => 0], ConfigLoader::loadRulesFromCwd(true, $dir)['max_sql_delta']);
        $this->assertNull(ConfigLoader::loadRulesFromCwd(false, $dir));

        // 5. Interactive `zendtop run` retains pre-parsed flags (--all-internals, --internals, --summary, -o)
        $flagsDir = $this->tmpDir().'/pty-flags';
        mkdir($flagsDir, 0700, true);
        file_put_contents($flagsDir.'/report.php', '<?php echo strlen("ok")."\n";');

        [$rcKeep, $outKeep] = self::runShell([
            'python3', '-c', $py,
            json_encode([
                ['report.php', 'a'],
                ['Summary + save', 'b'],
                ['Save profile as', "\r"],
            ]),
            $flagsDir,
            PHP_BINARY, self::binPath(), 'run', '--all-internals',
        ]);
        $this->assertSame(0, $rcKeep, Ansi::strip($outKeep));
        $keptMeta = json_decode((string) file_get_contents($flagsDir.'/report.ztp'), true, 512, \JSON_THROW_ON_ERROR)['meta'] ?? [];
        $this->assertSame('all', $keptMeta['internals_mode'] ?? null);

        $customOut = $flagsDir.'/custom-flag.ztp';
        [$rcOut, $outOut] = self::runShell([
            'python3', '-c', $py,
            json_encode([['report.php', 'a']]),
            $flagsDir,
            PHP_BINARY, self::binPath(), 'run', '--summary', '--internals=str_*', '-o', $customOut,
        ]);
        $this->assertSame(0, $rcOut, Ansi::strip($outOut));
        $this->assertFileExists($customOut);
        $customMeta = json_decode((string) file_get_contents($customOut), true, 512, \JSON_THROW_ON_ERROR)['meta'] ?? [];
        $this->assertSame('custom', $customMeta['internals_mode'] ?? null);
        $this->assertSame(['str_*'], $customMeta['extra_internals'] ?? null);

        // 6. Interactive home menu surfaces configured multi-project apps and lets user open watch chooser
        $mpDir = $this->tmpDir().'/pty-apps';
        mkdir($mpDir, 0700, true);
        ConfigLoader::writeApps($mpDir.'/zendtop.json', [
            'api' => 'profiles/api',
            'billing' => 'profiles/billing',
        ]);
        [$rcMp, $outMp] = self::runShell([
            'python3', '-c', $py,
            json_encode([
                ['Watch configured apps: api, billing', 'e'],
                ['Watch all configured apps', "\x1b"],
            ]),
            $mpDir,
            PHP_BINARY, self::binPath(),
        ]);
        $this->assertSame(0, $rcMp, Ansi::strip($outMp));
        $plainMp = Ansi::strip($outMp);
        $this->assertStringContainsString('Watch configured apps: api, billing', $plainMp);
        $this->assertStringContainsString('Pick specific apps', $plainMp);
    }

    public function testMultiProjectAppsConfigWatchResolutionAndRoundTrip(): void
    {
        $dir = $this->tmpDir().'/multi-proj';
        mkdir($dir, 0700, true);
        $cfg = $dir.'/zendtop.json';

        $this->assertSame([], ConfigLoader::loadAppsFromCwd($dir));

        // Write check rules first, then write apps: both sections must survive round-trips.
        ConfigLoader::writeStarter($cfg, ['no_n1' => true, 'max_sql' => 25], ['no_new_n1' => true]);
        ConfigLoader::writeApps($cfg, [
            'api' => 'profiles/api',
            'billing' => 'profiles/billing',
        ]);

        // Re-running writeStarter must NOT clobber apps!
        ConfigLoader::writeStarter($cfg, ['no_n1' => false], []);
        $apps = ConfigLoader::loadAppsFromCwd($dir);
        $this->assertSame([
            'api' => $dir.\DIRECTORY_SEPARATOR.'profiles/api',
            'billing' => $dir.\DIRECTORY_SEPARATOR.'profiles/billing',
        ], $apps);
        $this->assertSame(25, ConfigLoader::loadRulesFromCwd(false, $dir)['max_sql'] ?? null);

        // parseWatchArgs: zero args loads configured apps
        $this->assertSame($apps, Application::parseWatchArgs([], $dir));

        // parseWatchArgs: single configured app name resolves to that app
        $this->assertSame(['api' => $apps['api']], Application::parseWatchArgs(['api'], $dir));

        // parseWatchArgs: explicit name=dir pairs + Windows absolute drive paths never misparsed as name=dir
        $parsed = Application::parseWatchArgs(['svc-a=/tmp/a', 'C:\\profiles\\win-app'], $dir);
        $this->assertSame(['svc-a' => '/tmp/a', 0 => 'C:\\profiles\\win-app'], $parsed);

        // Non-TTY `zendtop watch` with zero args auto-loads configured apps and creates missing dirs
        $cwd = getcwd();
        try {
            chdir($dir);
            [$rc, $out] = self::runShell([PHP_BINARY, self::binPath(), 'watch']);
            $this->assertSame(0, $rc, $out);
            $this->assertStringContainsString('Watching api (', $out);
            $this->assertStringContainsString('billing (', $out);
            $this->assertTrue(is_dir($dir.'/profiles/api'));
            $this->assertTrue(is_dir($dir.'/profiles/billing'));
        } finally {
            chdir($cwd);
        }

        // Validation rejects invalid apps sections (list, empty app name, empty path, unknown section)
        foreach (['{"apps":["a"]}', '{"apps":{"":"dir"}}', '{"apps":{"api":""}}', '{"weird":{}}'] as $bad) {
            file_put_contents($cfg, $bad);
            try {
                ConfigLoader::loadAppsFromCwd($dir);
                $this->fail("Invalid config should have thrown: {$bad}");
            } catch (\RuntimeException) {
                $this->assertTrue(true);
            }
        }

        // Invalid zendtop.json in cwd returns exit 2 cleanly on `zendtop watch`
        file_put_contents($cfg, '{"apps":{"\u001b[31m":"dir"}}');
        $cwd = getcwd();
        try {
            chdir($dir);
            [$rcBad, $outBad] = self::runShell([PHP_BINARY, self::binPath(), 'watch']);
            $this->assertSame(2, $rcBad, $outBad);
            $this->assertStringNotContainsString("\x1b[31m", $outBad);
        } finally {
            chdir($cwd);
        }
    }
}
