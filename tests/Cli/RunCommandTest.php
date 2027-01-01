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

    public function testRunPreservesExplicitEmptyPhpIniScanDir(): void
    {
        $script = $this->tmpDir().'/scan_files.php';
        file_put_contents($script, '<?php echo "SCANNED=" . json_encode(php_ini_scanned_files() ?: "") . "\n";');

        $parseScanned = static function (string $out): array {
            if (1 !== preg_match('/SCANNED=(".*")/', $out, $m)) {
                return [];
            }
            $raw = json_decode($m[1], true, 512, \JSON_THROW_ON_ERROR);
            if (!\is_string($raw) || '' === trim($raw)) {
                return [];
            }

            return array_values(array_filter(array_map('trim', explode(',', $raw)), static fn (string $s): bool => '' !== $s));
        };

        $runWithCurrentEnv = static function (array $cmd, ?array $env = null): array {
            $proc = proc_open($cmd, [0 => ['file', self::nullDevice(), 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, null, $env);
            $out = (string) stream_get_contents($pipes[1]);
            $err = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);

            return [proc_close($proc), $out, $err];
        };

        // Explicit empty PHP_INI_SCAN_DIR must scan ONLY zendtop's temporary 99-zendtop.ini.
        // Note: PHP's proc_open() omits empty values from explicit $env arrays, so inherit via putenv().
        if ('Windows' !== \PHP_OS_FAMILY) {
            $prevScan = getenv('PHP_INI_SCAN_DIR');
            putenv('PHP_INI_SCAN_DIR=');
            try {
                [$rcEmpty, $outEmpty, $errEmpty] = $runWithCurrentEnv([
                    PHP_BINARY, self::binPath(), 'run', '--summary', '--', PHP_BINARY, $script,
                ]);
            } finally {
                putenv(false === $prevScan ? 'PHP_INI_SCAN_DIR' : 'PHP_INI_SCAN_DIR='.$prevScan);
            }
            $this->assertSame(0, $rcEmpty, $errEmpty);
            $scannedEmpty = $parseScanned($outEmpty);
            $this->assertCount(1, $scannedEmpty, 'Expected only 99-zendtop.ini, got: '.implode(', ', $scannedEmpty));
            $this->assertSame('99-zendtop.ini', basename($scannedEmpty[0]));
        }

        // Explicit non-empty PHP_INI_SCAN_DIR keeps that directory plus 99-zendtop.ini without system conf.d.
        $customDir = $this->tmpDir().'/custom-ini';
        mkdir($customDir, 0700, true);
        file_put_contents($customDir.'/10-custom.ini', "; test marker\n");
        [$rcCustom, $outCustom, $errCustom] = self::runShell(
            [PHP_BINARY, self::binPath(), 'run', '--summary', '--', PHP_BINARY, $script],
            ['PHP_INI_SCAN_DIR' => $customDir],
        );
        $this->assertSame(0, $rcCustom, $errCustom);
        $scannedCustom = array_map('basename', $parseScanned($outCustom));
        $this->assertSame(['10-custom.ini', '99-zendtop.ini'], $scannedCustom);

        // Unset PHP_INI_SCAN_DIR still preserves PHP's compiled-in default scan directory.
        $unsetEnv = getenv();
        foreach (array_keys($unsetEnv) as $k) {
            if (0 === strcasecmp((string) $k, 'PHP_INI_SCAN_DIR')) {
                unset($unsetEnv[$k]);
            }
        }
        [$rcPlain, $outPlain] = $runWithCurrentEnv([PHP_BINARY, $script], $unsetEnv);
        $this->assertSame(0, $rcPlain);
        $defaultScanned = $parseScanned($outPlain);
        if ([] !== $defaultScanned) {
            [$rcUnset, $outUnset, $errUnset] = $runWithCurrentEnv(
                [PHP_BINARY, self::binPath(), 'run', '--summary', '--', PHP_BINARY, $script],
                $unsetEnv,
            );
            $this->assertSame(0, $rcUnset, $errUnset);
            $scannedUnset = $parseScanned($outUnset);
            $this->assertGreaterThan(\count($defaultScanned), \count($scannedUnset));
            $this->assertContains($defaultScanned[0], $scannedUnset);
        }
    }

    public function testScaleCapturesSubprocessWorkAndFlagsIntermediateSpikes(): void
    {
        // Issue #41: scale must propagate INI capture to PHP subprocesses and merge child profiles.
        $childScript = $this->tmpDir().'/scale_child.php';
        file_put_contents($childScript, <<<'PHP'
<?php
if ($argc === 2) {
    $cmd = [PHP_BINARY, __FILE__, $argv[1], 'child'];
    exit(proc_close(proc_open($cmd, [STDIN, STDOUT, STDERR], $pipes)));
}
$db = new PDO('sqlite::memory:');
$n = (int) $argv[1];
for ($i = 0; $i < $n * $n; ++$i) {
    $db->query("SELECT $i");
}
PHP);

        [$rcSub, $outSub, $errSub] = self::runShell([
            PHP_BINARY, self::binPath(), 'scale', '--sizes=10,20,40', '--json', '--no-quadratic', '--max-sql-order=constant',
            '--', PHP_BINARY, $childScript, '{n}',
        ]);
        $this->assertSame(1, $rcSub, $errSub.$outSub);
        $subReport = json_decode($outSub, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame([100, 400, 1600], $subReport['totals']['sql']['values']);
        $this->assertSame(\ZendTop\Profile\ScalingAnalyzer::ORDER_QUADRATIC, $subReport['totals']['sql']['order']);
        $this->assertFalse($subReport['passed']);

        // Issue #42: intermediate spikes that drop back to the starting count must be irregular, never O(1).
        $spike = \ZendTop\Profile\ScalingAnalyzer::classifySeries([1, 1000, 2000], [1, 1000, 1], 'count', 5);
        $this->assertSame(\ZendTop\Profile\ScalingAnalyzer::ORDER_IRREGULAR, $spike['order']);
        $spikeSmallEnd = \ZendTop\Profile\ScalingAnalyzer::classifySeries([1, 1000, 2000], [10, 1000, 11], 'count', 5);
        $this->assertSame(\ZendTop\Profile\ScalingAnalyzer::ORDER_IRREGULAR, $spikeSmallEnd['order']);
        $flat = \ZendTop\Profile\ScalingAnalyzer::classifySeries([1, 1000, 2000], [5, 5, 5], 'count', 5);
        $this->assertSame(\ZendTop\Profile\ScalingAnalyzer::ORDER_CONSTANT, $flat['order']);
        $byteJitter = \ZendTop\Profile\ScalingAnalyzer::classifySeries([10, 50, 200], [10_000_000, 10_400_000, 10_000_000], 'bytes', 131_072);
        $this->assertSame(\ZendTop\Profile\ScalingAnalyzer::ORDER_CONSTANT, $byteJitter['order']);

        $thresholdScript = $this->tmpDir().'/threshold.php';
        file_put_contents($thresholdScript, <<<'PHP'
<?php
$n = (int) $argv[1];
$count = $n < 1024 ? $n : (int) ($argv[2] ?? 1);
$db = new PDO('sqlite::memory:');
for ($i = 0; $i < $count; ++$i) {
    $db->query('SELECT 1')->fetchColumn();
}
PHP);
        foreach ([1, 6] as $batchCount) {
            [$rcSpike, $outSpike, $errSpike] = self::runShell([
                PHP_BINARY, self::binPath(), 'scale', '--sizes=1,1000,2000', '--json', '--max-sql-order=constant',
                '--', PHP_BINARY, $thresholdScript, '{n}', (string) $batchCount,
            ]);
            $this->assertSame(1, $rcSpike, $errSpike.$outSpike);
            $rep = json_decode($outSpike, true, 512, \JSON_THROW_ON_ERROR);
            $this->assertSame([1, 1000, $batchCount], $rep['totals']['sql']['values']);
            $this->assertSame(\ZendTop\Profile\ScalingAnalyzer::ORDER_IRREGULAR, $rep['totals']['sql']['order']);
        }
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

    public function testRunForwardsSigtermAndWaitsForChildToStop(): void
    {
        if (!\function_exists('pcntl_signal') || !\function_exists('posix_kill')) {
            $this->markTestSkipped('pcntl/posix extensions not available');
        }

        $dir = $this->tmpDir();
        $ready = $dir.'/ready';
        $go = $dir.'/go';
        $finished = $dir.'/finished';

        $worker = $dir.'/worker.php';
        file_put_contents($worker, <<<'PHP'
<?php
touch($argv[1]);
for ($i = 0; $i < 500 && !file_exists($argv[2]); $i++) {
    usleep(10_000);
}
if (file_exists($argv[2])) {
    touch($argv[3]);
}
PHP);

        $proc = proc_open(
            [PHP_BINARY, self::binPath(), 'run', '--summary', '--', PHP_BINARY, $worker, $ready, $go, $finished],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $dir,
        );
        $this->assertTrue(\is_resource($proc));
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        $deadline = microtime(true) + 5.0;
        while (!is_file($ready) && microtime(true) < $deadline) {
            usleep(10_000);
        }
        $this->assertFileExists($ready);

        $status = proc_get_status($proc);
        $this->assertTrue($status['running']);
        posix_kill($status['pid'], \SIGTERM);

        $waitDeadline = microtime(true) + 5.0;
        $exitCode = -1;
        while (microtime(true) < $waitDeadline) {
            $st = proc_get_status($proc);
            if (!$st['running']) {
                $exitCode = (int) $st['exitcode'];
                break;
            }
            usleep(10_000);
        }
        fclose($pipes[1]);
        fclose($pipes[2]);
        $closeCode = proc_close($proc);
        if ($exitCode < 0 && $closeCode >= 0) {
            $exitCode = $closeCode;
        }

        touch($go);
        usleep(150_000);
        $this->assertFileDoesNotExist($finished, 'Child process kept running after zendtop run received SIGTERM.');
        $this->assertSame(128 + \SIGTERM, $exitCode);

        // Graceful SIGTERM handler in child: wrapper must wait until child finishes work before exiting.
        $graceReady = $dir.'/grace_ready';
        $graceDone = $dir.'/grace_done';
        $graceWorker = $dir.'/grace_worker.php';
        file_put_contents($graceWorker, <<<'PHP'
<?php
pcntl_async_signals(true);
$stop = false;
pcntl_signal(SIGTERM, static function () use (&$stop): void {
    $stop = true;
});
touch($argv[1]);
$deadline = microtime(true) + 5.0;
while (!$stop && microtime(true) < $deadline) {
    usleep(10_000);
}
if ($stop) {
    usleep(80_000);
    file_put_contents($argv[2], 'clean');
}
PHP);

        $proc2 = proc_open(
            [PHP_BINARY, self::binPath(), 'run', '--summary', '--', PHP_BINARY, $graceWorker, $graceReady, $graceDone],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes2,
            $dir,
        );
        $this->assertTrue(\is_resource($proc2));
        fclose($pipes2[0]);
        stream_set_blocking($pipes2[1], false);
        stream_set_blocking($pipes2[2], false);

        $deadline = microtime(true) + 5.0;
        while (!is_file($graceReady) && microtime(true) < $deadline) {
            usleep(10_000);
        }
        $this->assertFileExists($graceReady);

        $st2 = proc_get_status($proc2);
        posix_kill($st2['pid'], \SIGTERM);

        $waitDeadline = microtime(true) + 5.0;
        $exitCode2 = -1;
        while (microtime(true) < $waitDeadline) {
            $cur = proc_get_status($proc2);
            if (!$cur['running']) {
                $exitCode2 = (int) $cur['exitcode'];
                break;
            }
            usleep(10_000);
        }
        fclose($pipes2[1]);
        fclose($pipes2[2]);
        $closeCode2 = proc_close($proc2);
        if ($exitCode2 < 0 && $closeCode2 >= 0) {
            $exitCode2 = $closeCode2;
        }

        $this->assertSame(0, $exitCode2);
        $this->assertSame('clean', is_file($graceDone) ? file_get_contents($graceDone) : null);
    }

    public function testSummaryPreservesLineNumbersShowsOverflowSeparatesAppHotspotsAndSupportsAgentFlags(): void
    {
        // #64: Format::truncateLocation keeps the :line suffix intact on long filenames.
        $shortLoc = \ZendTop\Format::truncateLocation('ReconcileOutstandingCustomerInvoices.php:7', 24);
        $this->assertLessThanOrEqual(24, \ZendTop\Format::strLen($shortLoc));
        $this->assertTrue(str_ends_with($shortLoc, ':7'));
        $this->assertStringContainsString('…', $shortLoc);

        // Build a synthetic profile with 7 flagged SQL groups, 4 HTTP loops, 5 Redis loops,
        // a long filename, and vendor/ frames crowding [HOT ] over userland app/ frames.
        $sql = [];
        for ($g = 1; $g <= 7; $g++) {
            for ($i = 1; $i <= 6; $i++) {
                $sql[] = [
                    'sql' => "SELECT * FROM tbl_{$g} WHERE id = {$i}",
                    'driver' => 'pgsql',
                    'ns' => 500_000,
                    'alloc' => 0,
                    'caller' => "Service::load{$g}",
                    'file' => '/app/ReconcileOutstandingCustomerInvoices.php',
                    'line' => $g * 10 + 7,
                    'node' => 1,
                    'plan' => 0,
                ];
            }
        }
        $http = [];
        for ($g = 1; $g <= 4; $g++) {
            for ($i = 1; $i <= 3; $i++) {
                $http[] = [
                    'url' => "https://api.example/svc{$g}/{$i}",
                    'start_ns' => ($g * 10 + $i) * 100_000,
                    'ns' => 1_000_000,
                    'caller' => "Client::call{$g}",
                    'file' => '/app/Client.php',
                    'line' => $g,
                    'node' => 1,
                ];
            }
        }
        $redis = [];
        for ($g = 1; $g <= 5; $g++) {
            for ($i = 1; $i <= 6; $i++) {
                $redis[] = [
                    'cmd' => "GET_{$g}",
                    'ns' => 200_000,
                    'start_ns' => ($g * 10 + $i) * 10_000,
                    'caller' => "Cache::get{$g}",
                    'file' => '/app/Cache.php',
                    'line' => $g,
                    'node' => 1,
                    'mode' => 'direct',
                    'count' => 1,
                ];
            }
        }
        $pgPlan = json_encode([[
            'Plan' => [
                'Node Type' => 'Seq Scan',
                'Relation Name' => 'tbl_1',
                'Plan Rows' => 500,
                'Total Cost' => 12.5,
                'Filter' => '(lower(code) = ?)',
            ],
        ]], \JSON_THROW_ON_ERROR);

        $profA = $this->tmpDir().'/agent_a.ztp';
        file_put_contents($profA, json_encode([
            'version' => 1,
            'meta' => [
                'php_version' => '8.4.0',
                'sapi' => 'cli',
                'script' => 'worker.php',
                'wall_ns' => 50_000_000,
                'peak_mem_bytes' => 8_000_000,
                'total_calls' => 50,
                'total_sql' => \count($sql),
                'total_http' => \count($http),
                'total_redis' => \count($redis),
            ],
            'funcs' => [
                ['id' => 0, 'name' => 'Composer\\Autoload\\ClassLoader::loadClass', 'file' => '/app/vendor/composer/ClassLoader.php', 'line' => 576, 'internal' => false, 'calls' => 40, 'self_ns' => 20_000_000, 'incl_ns' => 20_000_000, 'self_alloc' => 4096, 'incl_alloc' => 4096],
                ['id' => 1, 'name' => 'Illuminate\\Container\\Container::make', 'file' => '/app/vendor/laravel/framework/Container.php', 'line' => 912, 'internal' => false, 'calls' => 30, 'self_ns' => 15_000_000, 'incl_ns' => 15_000_000, 'self_alloc' => 2048, 'incl_alloc' => 2048],
                ['id' => 2, 'name' => 'Illuminate\\View\\Factory::make', 'file' => '/app/vendor/laravel/framework/Factory.php', 'line' => 118, 'internal' => false, 'calls' => 10, 'self_ns' => 10_000_000, 'incl_ns' => 10_000_000, 'self_alloc' => 1024, 'incl_alloc' => 1024],
                ['id' => 3, 'name' => 'App\\Billing\\InvoiceReconciler::run', 'file' => '/app/ReconcileOutstandingCustomerInvoices.php', 'line' => 7, 'internal' => false, 'calls' => 1, 'self_ns' => 4_000_000, 'incl_ns' => 5_000_000, 'self_alloc' => 512, 'incl_alloc' => 512],
            ],
            'nodes' => [
                ['id' => 0, 'parent' => -1, 'func' => 3, 'calls' => 1, 'self_ns' => 4_000_000, 'incl_ns' => 50_000_000],
                ['id' => 1, 'parent' => 0, 'func' => 1, 'calls' => 1, 'self_ns' => 15_000_000, 'incl_ns' => 15_000_000],
            ],
            'sql' => $sql,
            'sql_plans' => [['driver' => 'pgsql', 'json' => $pgPlan]],
            'http' => $http,
            'redis' => $redis,
        ], \JSON_THROW_ON_ERROR));

        // #64, #66, #67 in default --summary
        [$rcSum, $sumOut, $sumErr] = self::runShell([PHP_BINARY, self::binPath(), 'view', '--summary', $profA]);
        $this->assertSame(0, $rcSum, $sumErr);
        $this->assertStringContainsString('... and 2 more SQL findings', $sumOut);
        $this->assertStringContainsString('... and 1 more HTTP finding', $sumOut);
        $this->assertStringContainsString('... and 1 more Redis finding', $sumOut);
        $this->assertStringContainsString('[APP ]', $sumOut);
        $this->assertStringContainsString('InvoiceReconciler::run', $sumOut);
        $this->assertStringContainsString(':7', $sumOut);

        // #67: --app-only hides vendor frames from [HOT ]
        [$rcApp, $appOut, $appErr] = self::runShell([PHP_BINARY, self::binPath(), 'view', '--summary', '--app-only', $profA]);
        $this->assertSame(0, $rcApp, $appErr);
        $this->assertStringContainsString('InvoiceReconciler::run', $appOut);
        $this->assertStringNotContainsString('ClassLoader::loadClass', $appOut);
        $this->assertStringNotContainsString('[APP ]', $appOut);

        // #55: non-TTY view honors --tab=sql and --tab=flame
        [$rcSqlTab, $sqlTabOut, $sqlTabErr] = self::runShell([PHP_BINARY, self::binPath(), 'view', $profA, '--tab=sql']);
        $this->assertSame(0, $rcSqlTab, $sqlTabErr);
        $this->assertStringContainsString('zendtop sql -', $sqlTabOut);
        $this->assertStringContainsString('SELECT * FROM tbl_7', $sqlTabOut);
        $this->assertStringContainsString('Seq Scan on tbl_1', $sqlTabOut);
        $this->assertStringContainsString('Filter: (lower(code) = ?)', $sqlTabOut);

        [$rcFlameTab, $flameTabOut, $flameTabErr] = self::runShell([PHP_BINARY, self::binPath(), 'view', $profA, '--tab=flame', '--app-only']);
        $this->assertSame(0, $rcFlameTab, $flameTabErr);
        $this->assertStringContainsString('zendtop flame -', $flameTabOut);
        $this->assertStringContainsString('InvoiceReconciler::run', $flameTabOut);
        $this->assertStringNotContainsString('ClassLoader::loadClass', $flameTabOut);

        // #55: --json on view and diff
        [$rcViewJson, $viewJsonOut, $viewJsonErr] = self::runShell([PHP_BINARY, self::binPath(), 'view', $profA, '--json']);
        $this->assertSame(0, $rcViewJson, $viewJsonErr);
        $viewJson = json_decode($viewJsonOut, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame('worker.php', $viewJson['script']);
        $this->assertCount(7, $viewJson['sql_groups']);
        $this->assertCount(1, $viewJson['app_functions']);

        $profB = $this->tmpDir().'/agent_b.ztp';
        file_put_contents($profB, json_encode([
            'version' => 1,
            'meta' => ['php_version' => '8.4.0', 'script' => 'worker.php', 'wall_ns' => 10_000_000, 'peak_mem_bytes' => 4_000_000, 'total_calls' => 5],
            'funcs' => [],
            'nodes' => [],
            'sql' => [],
            'http' => [],
        ], \JSON_THROW_ON_ERROR));
        [$rcDiffJson, $diffJsonOut, $diffJsonErr] = self::runShell([PHP_BINARY, self::binPath(), 'diff', $profA, $profB, '--json']);
        $this->assertSame(0, $rcDiffJson, $diffJsonErr);
        $diffJson = json_decode($diffJsonOut, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame(-40_000_000, $diffJson['deltas']['wall_ns']);
        $this->assertSame(-42, $diffJson['deltas']['total_sql']);

        // #63: --app-log and --quiet-app suppress noisy app stdout while keeping stderr, exit code, and summary.
        $noisy = $this->tmpDir().'/noisy.php';
        file_put_contents($noisy, <<<'PHP'
<?php
for ($i = 1; $i <= 200; $i++) {
    echo "Processed order {$i}\n";
}
fwrite(STDERR, "warning-from-app\n");
exit(5);
PHP);
        $logFile = $this->tmpDir().'/app.log';
        [$rcLog, $outLog, $errLog] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--summary', '--app-log='.$logFile, '--', PHP_BINARY, $noisy,
        ]);
        $this->assertSame(5, $rcLog);
        $this->assertStringNotContainsString('Processed order 1', $outLog);
        $this->assertStringContainsString('zendtop summary - noisy.php', $outLog);
        $this->assertStringContainsString('warning-from-app', $errLog);
        $this->assertFileExists($logFile);
        $this->assertStringContainsString('Processed order 200', (string) file_get_contents($logFile));

        [$rcQuiet, $outQuiet, $errQuiet] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--summary', '--quiet-app', '--', PHP_BINARY, $noisy,
        ]);
        $this->assertSame(5, $rcQuiet);
        $this->assertStringNotContainsString('Processed order 1', $outQuiet);
        $this->assertStringContainsString('zendtop summary - noisy.php', $outQuiet);
        $this->assertStringContainsString('warning-from-app', $errQuiet);

        // #55: run --json --quiet-app yields pure parseable JSON even when the script writes to stdout.
        [$rcRunJson, $outRunJson, $errRunJson] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--json', '--quiet-app', '--', PHP_BINARY, $noisy,
        ]);
        $this->assertSame(5, $rcRunJson, $errRunJson);
        $runJson = json_decode($outRunJson, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame('noisy.php', $runJson['script']);

        // #87: run --json --quiet-app --html=... sends the HTML write notice to STDERR so STDOUT stays valid JSON.
        $htmlOut = $this->tmpDir().'/json_run_report.html';
        [$rcRunHtml, $outRunHtml, $errRunHtml] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--json', '--quiet-app', '--html='.$htmlOut, '--', PHP_BINARY, $noisy,
        ]);
        $this->assertSame(5, $rcRunHtml, $errRunHtml);
        $runHtmlJson = json_decode($outRunHtml, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame('noisy.php', $runHtmlJson['script']);
        $this->assertStringContainsString('Wrote HTML to ', $errRunHtml);
        $this->assertFileExists($htmlOut);

        // #93: diff --json exposes dropped event counts on both sides and partial_capture.
        $partialB = $this->tmpDir().'/partial_b.ztp';
        file_put_contents($partialB, json_encode([
            'version' => 1,
            'meta' => [
                'php_version' => '8.4.0',
                'script' => 'worker.php',
                'wall_ns' => 10_000_000,
                'peak_mem_bytes' => 4_000_000,
                'total_calls' => 5,
                'total_redis' => 20_000,
                'redis_dropped' => 5001,
            ],
            'funcs' => [],
            'nodes' => [],
            'sql' => [],
            'http' => [],
            'redis' => [],
        ], \JSON_THROW_ON_ERROR));
        [$rcDropDiff, $dropDiffOut, $dropDiffErr] = self::runShell([PHP_BINARY, self::binPath(), 'diff', $profA, $partialB, '--json']);
        $this->assertSame(0, $rcDropDiff, $dropDiffErr);
        $dropDiff = json_decode($dropDiffOut, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertTrue($dropDiff['partial_capture']);
        $this->assertSame(['nodes' => 0, 'sql' => 0, 'http' => 0, 'redis' => 0], $dropDiff['before']['dropped']);
        $this->assertSame(['nodes' => 0, 'sql' => 0, 'http' => 0, 'redis' => 5001], $dropDiff['after']['dropped']);
    }

    public function testScaleChecksHttpHotspotsAndCloseQuadraticSizes(): void
    {
        // #84: close sizes (10, 15, 20) with exact N^2 counts (100, 225, 400) must classify O(N^2) and fail --max-sql-order=linear.
        $closeQuad = \ZendTop\Profile\ScalingAnalyzer::classifySeries([10, 15, 20], [100, 225, 400], 'count', 10);
        $this->assertSame(\ZendTop\Profile\ScalingAnalyzer::ORDER_QUADRATIC, $closeQuad['order']);

        $quadScript = $this->tmpDir().'/quad_close.php';
        file_put_contents($quadScript, <<<'PHP'
<?php
$db = new PDO('sqlite::memory:');
$n = (int) $argv[1];
for ($i = 0; $i < $n * $n; ++$i) {
    $db->query('SELECT 1');
}
PHP);
        [$rc84, $out84, $err84] = self::runShell([
            PHP_BINARY, self::binPath(), 'scale', '--sizes=10,15,20', '--max-sql-order=linear', '--json', '--', PHP_BINARY, $quadScript, '{n}',
        ]);
        $this->assertSame(1, $rc84, $err84."\n".$out84);
        $j84 = json_decode($out84, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertFalse($j84['passed']);
        $this->assertSame(\ZendTop\Profile\ScalingAnalyzer::ORDER_QUADRATIC, $j84['totals']['sql']['order']);

        // #83: quadratic HTTP endpoint alongside a larger linear HTTP endpoint must fail --no-quadratic.
        $port = self::allocateFreePort();
        $okScript = $this->tmpDir().'/scale_ok.php';
        file_put_contents($okScript, "<?php echo 'ok';\n");
        $nullDev = self::nullDevice();
        $proc = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", $okScript],
            [0 => ['file', $nullDev, 'r'], 1 => ['file', $nullDev, 'w'], 2 => ['file', $nullDev, 'w']],
            $pipes,
        );

        try {
            $this->assertTrue(self::waitForPort($port));
            $httpScript = $this->tmpDir().'/scale_http.php';
            file_put_contents($httpScript, <<<'PHP'
<?php
$n = (int) $argv[1];
for ($i = 0; $i < 20 * $n; ++$i) {
    file_get_contents($argv[2].'/orders');
}
for ($i = 0; $i < $n * $n; ++$i) {
    file_get_contents($argv[2].'/items');
}
PHP);
            [$rc83, $out83, $err83] = self::runShell([
                PHP_BINARY, self::binPath(), 'scale', '--sizes=2,4,8', '--no-quadratic', '--json', '--',
                PHP_BINARY, $httpScript, '{n}', "http://127.0.0.1:{$port}",
            ]);
            $this->assertSame(1, $rc83, $err83."\n".$out83);
            $j83 = json_decode($out83, true, 512, \JSON_THROW_ON_ERROR);
            $this->assertFalse($j83['passed']);
            $this->assertStringContainsString('/items', implode("\n", $j83['failures']));
        } finally {
            self::terminateProcess($proc);
        }
    }
}
