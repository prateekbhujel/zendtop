<?php

declare(strict_types=1);

namespace ZendTop\Tests\Cli;

use ZendTop\Cli\Application;
use ZendTop\Profile\ProfileLoader;
use ZendTop\Tests\TestCase;

final class RunCommandTest extends TestCase
{
    public function testShortHelpAndDirectScriptInvocation(): void
    {
        [$code, $short] = self::runShell([PHP_BINARY, self::binPath()]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('zendtop run report.php', $short);
        $this->assertStringNotContainsString('--internals', $short);
        [$code, $full] = self::runShell([PHP_BINARY, self::binPath(), '--help']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('--internals', $full);

        $script = $this->tmpDir().'/report.php';
        file_put_contents($script, '<?php echo $argv[1], PHP_EOL;');
        [$code, $output] = self::runShell([PHP_BINARY, self::binPath(), 'run', $script, '--report']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('--report', $output);
        $this->assertStringContainsString('zendtop summary', $output);
    }

    public function testDemoReportsProduceTheSamePayload(): void
    {
        $reports = [];
        foreach (['slow', 'fast'] as $version) {
            [$rc, $output, $err] = self::runShell([
                PHP_BINARY, '-r', 'require $argv[1]; echo $payload;',
                self::rootDir()."/examples/demo_{$version}.php",
            ]);
            $this->assertSame(0, $rc, $err);
            $this->assertStringContainsString('"audit_bytes"', $output);
            $this->assertStringContainsString('"checksum"', $output);
            $reports[] = $output;
        }
        $this->assertSame($reports[0], $reports[1]);
    }

    public function testDemoSlowAndFastEndToEndWithHtmlAndMarkdownDiff(): void
    {
        $demo = self::demoProfiles();
        $this->assertStringContainsString('N+1', $demo['slowOut']);
        $this->assertStringContainsString('Rendered 300 orders', $demo['fastOut']);

        $this->assertFileExists($demo['htmlFile']);
        $html = (string) file_get_contents($demo['htmlFile']);
        $this->assertTrue(str_contains($html, '<svg') || str_contains($html, 'DATA ='));

        $this->assertGreaterThan(500, $demo['slow']->totalSql);
        $this->assertLessThan(20, $demo['fast']->totalSql);
        $this->assertGreaterThanOrEqual(2, $demo['slow']->nPlusOneCount());
        $this->assertSame(0, $demo['fast']->nPlusOneCount());
        $this->assertLessThan($demo['slow']->wallNs, $demo['fast']->wallNs);

        [$cd, $od] = self::runShell([PHP_BINARY, self::binPath(), 'diff', '--markdown', $demo['slowFile'], $demo['fastFile']]);
        $this->assertSame(0, $cd);
        $this->assertStringContainsString('wall speedup', $od);
    }

    public function testChildProcessesAreProfiledMergedAndRespectPermissions(): void
    {
        $childScript = $this->tmpDir().'/child_worker.php';
        $parentScript = $this->tmpDir().'/parent_runner.php';
        $mergedOut = $this->tmpDir().'/child_merged.ztp';

        file_put_contents($childScript, <<<'PHP'
<?php
function childHotWorker(): void {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE items (id INT)');
    for ($i = 1; $i <= 6; $i++) {
        $pdo->query('SELECT * FROM items WHERE id = ' . $i)->fetchAll();
    }
}
childHotWorker();
echo "CHILD_OK\n";
PHP);
        file_put_contents(
            $parentScript,
            "<?php\n\$out = [];\n\$rc = 0;\nexec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(".var_export($childScript, true)."), \$out, \$rc);\necho implode(\"\\n\", \$out) . \"\\n\";\nexit(\$rc);\n",
        );

        $oldUmask = umask(0022);
        try {
            [$rc, $out] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $mergedOut, '--', PHP_BINARY, $parentScript]);
        } finally {
            umask($oldUmask);
        }

        $this->assertSame(0, $rc);
        $this->assertStringContainsString('CHILD_OK', $out);

        $merged = ProfileLoader::loadFile($mergedOut);
        $this->assertGreaterThanOrEqual(2, $merged->processes);
        $this->assertContains('childHotWorker', array_column($merged->funcs, 'name'));
        $this->assertGreaterThanOrEqual(1, $merged->nPlusOneCount());

        if ('Windows' !== \PHP_OS_FAMILY) {
            $this->assertSame(0640, fileperms($mergedOut) & 0777);

            $demo = self::demoProfiles();
            $oldUmask = umask(0077);
            try {
                ProfileLoader::mergeFilesToFile([$demo['slowFile'], $demo['fastFile']], $mergedOut);
            } finally {
                umask($oldUmask);
            }
            clearstatcache(true, $mergedOut);
            $this->assertSame(0600, fileperms($mergedOut) & 0777);
        }

        $badOutput = $this->tmpDir().'/output-directory';
        mkdir($badOutput);
        $beforeSave = scandir($this->tmpDir());
        [$rcSave, , $errSave] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $badOutput, '--', PHP_BINARY, $parentScript]);
        $this->assertSame(1, $rcSave);
        $this->assertStringContainsString('could not merge captured profiles', $errSave);
        $this->assertSame($beforeSave, scandir($this->tmpDir()));
    }

    public function testRunKeepsEveryProcessWhenWorkerIniLimitsSavedFiles(): void
    {
        $dir = $this->tmpDir();
        file_put_contents($dir.'/worker.ini', 'extension="'.self::extPath().'"'."\nzendtop.max_files=1\n");
        $out = $dir.'/run.ztp';
        $script = <<<'PHP'
(new PDO('sqlite::memory:'))->query('SELECT 1');
$child = '(new PDO("sqlite::memory:"))->query("SELECT 2"); exit(17);';
$proc = proc_open([PHP_BINARY, '-r', $child], [STDIN, STDOUT, STDERR], $pipes);
exit(proc_close($proc));
PHP;
        [$rc, , $err] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $out, '--', PHP_BINARY, '-r', $script,
        ], ['PHP_INI_SCAN_DIR' => \PATH_SEPARATOR.$dir]);

        $this->assertSame(17, $rc, $err);
        $profile = ProfileLoader::loadFile($out);
        $this->assertSame(2, $profile->processes);
        $this->assertSame(2, $profile->totalSql);
        [$checkRc] = self::runShell([PHP_BINARY, self::binPath(), 'check', $out, '--max-sql=1']);
        $this->assertSame(1, $checkRc);
    }

    public function testRunAndBenchCaptureWithWorkerSettingsInPhpIni(): void
    {
        $dir = $this->tmpDir();
        file_put_contents($dir.'/worker.ini', 'extension="'.self::extPath().'"'."\nzendtop.worker=1\nzendtop.sample_rate=0\nzendtop.min_wall_ms=60000\n");
        $env = ['PHP_INI_SCAN_DIR' => \PATH_SEPARATOR.$dir, 'ZENDTOP_WORKER' => '1'];
        $out = $dir.'/run.ztp';
        [$rc, , $err] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $out, '--', PHP_BINARY, '-r', 'echo PHP_VERSION;',
        ], $env);
        $this->assertSame(0, $rc, $err);
        $this->assertFileExists($out);

        $script = <<<'PHP'
if (getenv('ZENDTOP_OUT')) {
    file_put_contents($argv[1], json_encode([
        (bool) ini_get('zendtop.worker'), (bool) getenv('ZENDTOP_WORKER'),
        (float) ini_get('zendtop.sample_rate'), (int) ini_get('zendtop.min_wall_ms'),
    ]));
}
PHP;
        [$rc, , $err] = self::runShell([
            PHP_BINARY, self::binPath(), 'bench', '--runs=1', '--', PHP_BINARY, '-r', $script, $dir.'/settings',
        ], $env);
        $this->assertSame(0, $rc, $err);
        $this->assertSame('[false,false,1,0]', file_get_contents($dir.'/settings'));
    }

    public function testRunHandlesPhpNoIniWhenExtensionPreloadedInCli(): void
    {
        $scanDir = $this->tmpDir().'/preloaded';
        mkdir($scanDir);
        file_put_contents($scanDir.'/zendtop.ini', 'extension="'.self::extPath().'"');
        $out = $this->tmpDir().'/no-ini.ztp';

        [$rc] = self::runShell(
            [PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $out, '--', PHP_BINARY, '-n', '-r', 'echo PHP_VERSION;'],
            ['PHP_INI_SCAN_DIR' => $scanDir],
        );
        $this->assertSame(0, $rc);
        $this->assertFileExists($out);
    }

    public function testSingleProcessUnwritableOutputFailsCleanly(): void
    {
        $badOut = $this->tmpDir().'/no-such-dir-xyz/single.ztp';
        [$code, , $err] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $badOut,
            '--', PHP_BINARY, '-r', 'echo "done";',
        ]);
        $this->assertNotSame(0, $code);
        $this->assertStringContainsString('could not save profile', $err);
        $this->assertStringNotContainsString('Uncaught RuntimeException', $err);
    }

    public function testHtmlWriteErrorsNeverReportSuccessOrReplaceTheInput(): void
    {
        $bad = $this->tmpDir().'/missing/view.html';
        $profile = $this->tmpDir().'/saved.ztp';
        [$rc, $out, $err] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $profile, '--html='.$bad,
            '--', PHP_BINARY, '-r', 'exit(7);',
        ]);
        $this->assertSame(7, $rc);
        $this->assertStringContainsString('Could not write HTML', $err);
        $this->assertStringContainsString('zendtop summary', $out);
        $this->assertStringNotContainsString('Wrote HTML', $out);
        $saved = file_get_contents($profile);
        foreach ([$bad, $profile] as $dest) {
            [$code, $stdout, $stderr] = self::runShell([PHP_BINARY, self::binPath(), 'html', $profile, '-o', $dest]);
            $this->assertSame(1, $code);
            $this->assertSame('', $stdout);
            $this->assertStringContainsString($dest, $stderr);
            $this->assertSame($saved, file_get_contents($profile));
        }
        [$rc] = self::runShell([PHP_BINARY, self::binPath(), 'html', $profile]);
        $this->assertSame(0, $rc);
        $this->assertFileExists($this->tmpDir().'/saved.html');
    }

    public function testProfileErrorsAreReadableWithoutAStackTrace(): void
    {
        $file = $this->tmpDir().'/broken.ztp';
        foreach ([null, '{', '{"version":0}'] as $content) {
            if (null !== $content) {
                file_put_contents($file, $content);
            }
            [$rc, , $err] = self::runShell([PHP_BINARY, self::binPath(), 'view', $file, '--summary']);
            $this->assertSame(1, $rc);
            $this->assertStringContainsString($file, $err);
            $this->assertStringNotContainsString('Stack trace', $err);
        }
    }

    public function testDoctorOutputsExtensionPhpIniAndBackend(): void
    {
        [$code, $out] = self::runShell([PHP_BINARY, self::binPath(), 'doctor']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Loaded php.ini :', $out);
        $this->assertTrue(str_contains($out, 'zendtop.so') || str_contains($out, 'php_zendtop.dll'));
        $this->assertTrue(
            str_contains($out, 'ext-terminal')
            || str_contains($out, 'zendtop-tty')
            || str_contains($out, 'zendtop-win32')
            || str_contains($out, 'posix-tty')
            || str_contains($out, 'windows-con'),
        );
    }

    public function testVersionMatchesAcrossApplicationHeaderAndInstaller(): void
    {
        $ver = Application::VERSION;
        $hdr = (string) file_get_contents(self::rootDir().'/ext/php_zendtop.h');
        $inst = (string) file_get_contents(self::rootDir().'/install.sh');

        $this->assertStringContainsString('#define PHP_ZENDTOP_VERSION "'.$ver.'"', $hdr);
        $this->assertStringContainsString('VERSION="${ZENDTOP_VERSION:-v'.$ver.'}"', $inst);
    }

    public function testUnknownCommandDoctorInvalidExtAndBenchChildFailure(): void
    {
        // Unknown command must exit 2, never 0
        [$rcUnknown, , $errUnknown] = self::runShell([PHP_BINARY, self::binPath(), 'chek']);
        $this->assertSame(2, $rcUnknown);
        $this->assertStringContainsString('Unknown command: chek', $errUnknown);

        // doctor must reject a non-library file in ZENDTOP_EXTENSION
        $readme = self::rootDir().'/README.md';
        [$rcDoc, $outDoc] = self::runShell(
            [PHP_BINARY, self::binPath(), 'doctor'],
            ['ZENDTOP_EXTENSION' => $readme],
        );
        $this->assertSame(1, $rcDoc, $outDoc);
        $this->assertStringContainsString('invalid ZENDTOP_EXTENSION', $outDoc);

        // Corrupt shared library must fail the real extension load probe
        $fakeSo = $this->tmpDir().'/fake.so';
        file_put_contents($fakeSo, "\x7fELF".str_repeat("\0", 64));
        [$rcFake, $outFake] = self::runShell(
            [PHP_BINARY, self::binPath(), 'doctor'],
            ['ZENDTOP_EXTENSION' => $fakeSo],
        );
        $this->assertSame(1, $rcFake, $outFake);
        $this->assertStringContainsString('failed to load', $outFake);

        // bench must fail if the benchmarked command exits non-zero
        [$rcBench, , $errBench] = self::runShell([
            PHP_BINARY, self::binPath(), 'bench', '--runs=1', '--', PHP_BINARY, '-r', 'exit(3);',
        ]);
        $this->assertSame(1, $rcBench);
        $this->assertStringContainsString('exited with status 3', $errBench);

        // Explicit /path/to/php executable must not be replaced by PHP_BINARY
        if ('Windows' !== \PHP_OS_FAMILY) {
            $wrapperDir = $this->tmpDir().'/custom-bin';
            mkdir($wrapperDir, 0700, true);
            $marker = $this->tmpDir().'/custom-php-used.txt';
            $wrapper = $wrapperDir.'/php';
            file_put_contents($wrapper, "#!/bin/sh\necho used > ".escapeshellarg($marker)."\nexec ".escapeshellarg(PHP_BINARY)." \"\$@\"\n");
            chmod($wrapper, 0755);

            [$rcCustom, , $errCustom] = self::runShell([
                PHP_BINARY, self::binPath(), 'run', '--summary', '--', $wrapper, '-r', 'echo 1;',
            ]);
            $this->assertSame(0, $rcCustom, $errCustom);
            $this->assertFileExists($marker);
        }
    }

    public function testScaleDrainsLargeStderrAndReportsChildFailure(): void
    {
        $dir = $this->tmpDir();
        $script = 'echo "progress"; fwrite(STDERR, str_repeat("x", 1048576)."job failed"); exit(17);';
        $proc = proc_open(
            [PHP_BINARY, self::binPath(), 'scale', '--sizes=1,2', '--', PHP_BINARY, '-r', $script],
            [0 => ['file', self::nullDevice(), 'r'], 1 => ['file', $dir.'/out', 'w'], 2 => ['file', $dir.'/err', 'w']],
            $pipes,
            $dir,
            array_merge(getenv(), ['TMPDIR' => $dir, 'TEMP' => $dir]),
        );
        $this->assertTrue(\is_resource($proc));
        $deadline = microtime(true) + 10;
        while (($status = proc_get_status($proc))['running'] && microtime(true) < $deadline) {
            usleep(20_000);
        }
        if ($status['running']) {
            self::terminateProcess($proc);
            $this->fail('scale blocked reading the child output');
        }
        proc_close($proc);

        $this->assertSame(1, $status['exitcode']);
        $this->assertSame('', file_get_contents($dir.'/out'));
        $err = file_get_contents($dir.'/err');
        $this->assertStringContainsString('Command failed for N=1 (exit 17)', $err);
        $this->assertStringContainsString('job failed', $err);
    }

    public function testSubcommandHelpFlagsPrintUsageAndExitZero(): void
    {
        foreach (['run', 'serve', 'watch', 'view', 'diff', 'html', 'bench'] as $cmd) {
            foreach (['--help', '-h'] as $flag) {
                [$rc, $out, $err] = self::runShell([PHP_BINARY, self::binPath(), $cmd, $flag]);
                $this->assertSame(0, $rc, "{$cmd} {$flag}: {$err}");
                $this->assertStringContainsString("Usage: zendtop {$cmd}", $out);
                $this->assertSame('', $err);
            }
        }
    }

    public function testMalformedProfileEntriesFailCleanlyWithoutWarnings(): void
    {
        $badFunc = $this->tmpDir().'/bad_func.ztp';
        file_put_contents($badFunc, json_encode([
            'version' => 1,
            'meta' => [],
            'funcs' => [['name' => 'missing_id']],
            'nodes' => [],
            'sql' => [],
            'http' => [],
        ]));

        [$rc, , $err] = self::runShell([PHP_BINARY, self::binPath(), 'view', '--summary', $badFunc]);
        $this->assertSame(1, $rc);
        $this->assertStringNotContainsString('Warning:', $err);
        $this->assertStringContainsString('missing required id or name', $err);

        $badNode = $this->tmpDir().'/bad_node.ztp';
        file_put_contents($badNode, json_encode([
            'version' => 1,
            'meta' => [],
            'funcs' => [['id' => 0, 'name' => '{main}']],
            'nodes' => [['id' => 0, 'parent' => -1]],
            'sql' => [],
            'http' => [],
        ]));

        [$rc2, , $err2] = self::runShell([PHP_BINARY, self::binPath(), 'view', '--summary', $badNode]);
        $this->assertSame(1, $rc2);
        $this->assertStringNotContainsString('Warning:', $err2);
        $this->assertStringContainsString('missing required id, parent, or func', $err2);
    }

    public function testCompactSummaryKeepsSignalTinyAndIncludesSavedProfilePath(): void
    {
        $saved = $this->tmpDir().'/slow_saved.ztp';
        [$rc, $out, $err] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $saved, '--',
            PHP_BINARY, self::rootDir().'/examples/demo_slow.php',
        ]);
        $this->assertSame(0, $rc, $err);

        $lines = array_values(array_filter(
            preg_split('/\r?\n/', trim($out)) ?: [],
            static fn (string $l): bool => '' !== trim($l),
        ));
        $this->assertLessThan(13, \count($lines), "Summary should stay compact:\n{$out}");
        $this->assertStringContainsString('zendtop summary - demo_slow.php', $out);
        $this->assertStringContainsString('Wall:', $out);
        $this->assertStringContainsString('Peak RAM:', $out);
        $this->assertStringContainsString('[N+1 ]', $out);
        $this->assertStringContainsString('demo_slow.php:65', $out);
        $this->assertStringContainsString('[HOT ]', $out);
        $this->assertStringContainsString("Profile: {$saved}", $out);
        $this->assertStringNotContainsString('[ OK ]', $out);

        // Without -o (temporary file deleted), never print a stale temp Profile: path; non-TTY auto-prints same compact summary
        [$rcPiped, $outPiped, $errPiped] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--',
            PHP_BINARY, self::rootDir().'/examples/demo_slow.php',
        ]);
        $this->assertSame(0, $rcPiped, $errPiped);
        $this->assertStringContainsString('[N+1 ]', $outPiped);
        $this->assertStringNotContainsString('Profile:', $outPiped);

        // Non-zero child exit code is still preserved in non-interactive compact summary mode
        $failScript = $this->tmpDir().'/fail_exit.php';
        file_put_contents($failScript, '<?php usleep(1000); exit(7);');
        [$rcFail, $outFail] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--', PHP_BINARY, $failScript]);
        $this->assertSame(7, $rcFail);
        $this->assertStringContainsString('zendtop summary - fail_exit.php', $outFail);

        // Userland classes prefixed like PDO* stay visible in [HOT ], while internal PDOStatement::execute is filtered
        $synthetic = $this->tmpDir().'/userland_pdo.ztp';
        file_put_contents($synthetic, json_encode([
            'version' => 1,
            'meta' => ['php_version' => '8.4.0', 'sapi' => 'cli', 'script' => 'app.php', 'wall_ns' => 10_000_000, 'peak_mem_bytes' => 1_000_000, 'total_calls' => 2],
            'funcs' => [
                ['id' => 0, 'name' => 'PDOStatement::execute', 'file' => '', 'line' => 0, 'internal' => true, 'calls' => 5, 'self_ns' => 6_000_000, 'incl_ns' => 6_000_000, 'self_alloc' => 0, 'incl_alloc' => 0],
                ['id' => 1, 'name' => 'PDOHelper::load', 'file' => '/app/PDOHelper.php', 'line' => 19, 'internal' => false, 'calls' => 1, 'self_ns' => 4_000_000, 'incl_ns' => 10_000_000, 'self_alloc' => 1024, 'incl_alloc' => 1024],
            ],
            'nodes' => [],
            'sql' => [],
            'http' => [],
        ], \JSON_THROW_ON_ERROR));
        [$rcSyn, $outSyn, $errSyn] = self::runShell([PHP_BINARY, self::binPath(), 'view', '--summary', $synthetic]);
        $this->assertSame(0, $rcSyn, $errSyn);
        $this->assertStringContainsString('PDOHelper::load', $outSyn);
        $this->assertStringContainsString('PDOHelper.php:19', $outSyn);
        $this->assertStringNotContainsString('PDOStatement::execute', $outSyn);
    }
}
