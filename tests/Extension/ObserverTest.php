<?php

declare(strict_types=1);

namespace ZendTop\Tests\Extension;

use ZendTop\Profile\ProfileLoader;
use ZendTop\Tests\TestCase;

final class ObserverTest extends TestCase
{
    public function testExtensionLoadsAndExportsPrimitives(): void
    {
        $ext = self::extPath();
        $this->assertFileExists($ext);

        [$code, $out, $err] = self::runShell([PHP_BINARY, '-d', 'extension='.$ext, '-m']);
        $this->assertSame(0, $code, $err);
        $this->assertMatchesRegularExpression('/^zendtop\r?$/m', $out);

        [$ttyCode, $ttyOut] = self::runShell([
            PHP_BINARY, '-d', 'extension='.$ext, '-r',
            'echo (int)(function_exists("zendtop_tty_enter") && function_exists("zendtop_tty_leave") && function_exists("zendtop_tty_size") && function_exists("zendtop_tty_read_key") && function_exists("zendtop_discard"));',
        ]);
        $this->assertSame(0, $ttyCode);
        $this->assertSame('1', trim($ttyOut));
    }

    public function testInactiveModeWritesNothing(): void
    {
        [$code, $out] = self::runShell([PHP_BINARY, '-d', 'extension='.self::extPath(), '-r', 'echo "idle-ok";']);
        $this->assertSame(0, $code);
        $this->assertSame('idle-ok', $out);
    }

    public function testEdgeCasesFiberRecursionExceptionGeneratorMemoryAndPdo(): void
    {
        $edgeFile = $this->tmpDir().'/edge.ztp';
        $edgePhp = $this->tmpDir().'/edge.php';
        file_put_contents($edgePhp, <<<'PHP'
<?php
function rec(int $n): int { return $n <= 1 ? 1 : rec($n - 1) + rec($n - 2); }
function boom(): void { throw new RuntimeException('test'); }
function gen(): Generator { yield 'a'; yield 'b'; }
function allocBig(): array { $x = []; for ($i = 0; $i < 1500; $i++) { $x[] = str_repeat('a', 128); } return $x; }
$f = new Fiber(function (): int { $k = Fiber::suspend(7); return $k + rec(8); });
$v1 = $f->start();
$f->resume(3);
$v2 = $f->getReturn();
try { boom(); } catch (RuntimeException) {}
iterator_to_array(gen());
$a = allocBig();
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT)');
$st = $pdo->prepare('INSERT INTO t (v) VALUES (?)');
for ($i = 0; $i < 6; $i++) { $st->execute(['val_'.$i]); }
$sel = $pdo->prepare('SELECT v FROM t WHERE id = ?');
for ($i = 1; $i <= 6; $i++) { $sel->execute([$i]); $sel->fetchColumn(); }
echo "v1={$v1},v2={$v2},c=".count($a);
PHP);

        [$code, $out, $err] = self::runShell(
            [PHP_BINARY, '-d', 'extension='.self::extPath(), $edgePhp],
            ['ZENDTOP_OUT' => $edgeFile],
        );
        $this->assertSame(0, $code, $err);
        $this->assertSame('v1=7,v2=37,c=1500', $out);
        $this->assertFileExists($edgeFile);

        $edge = ProfileLoader::loadFile($edgeFile);
        $byName = [];
        foreach ($edge->funcs as $f) {
            $byName[$f->name] = $f;
        }

        $this->assertNotNull($byName['rec'] ?? null);
        $this->assertSame(67, $byName['rec']->calls);
        $this->assertGreaterThanOrEqual($byName['rec']->selfNs, $byName['rec']->inclNs);
        $this->assertGreaterThan(200_000, $byName['allocBig']->selfAlloc);
        $this->assertSame(1, $byName['boom']->calls);
        $this->assertSame(13, $edge->totalSql);
        $this->assertGreaterThanOrEqual(2, $edge->nPlusOneCount());
    }

    public function testFunctionPointerReuseAcrossIncludesClosuresAndCallables(): void
    {
        $reuseDir = $this->tmpDir().'/reuse';
        mkdir($reuseDir, 0777, true);
        for ($i = 1; $i <= 4; $i++) {
            file_put_contents($reuseDir."/inc{$i}.php", "<?php\n\$GLOBALS['inc_sum'] = (\$GLOBALS['inc_sum'] ?? 0) + {$i};\n");
        }
        $reuseScript = $reuseDir.'/driver.php';
        file_put_contents($reuseScript, <<<'PHP'
<?php
$dir = __DIR__;
for ($i = 1; $i <= 4; $i++) {
    include $dir . "/inc{$i}.php";
}

function makeFastClosure(): Closure {
    return static function (): int { return 1 + 1; };
}
function makeSlowClosure(): Closure {
    return static function (): int { usleep(25000); return 2 + 2; };
}
function parentSameLine(): int { return (static fn(): int => 42)(); }
function fastH(): int { return 1; }
function slowH(): int { usleep(15000); return 2; }

$c1 = makeFastClosure();
$c1();
unset($c1);
$c2 = makeSlowClosure();
$c2();
unset($c2);
parentSameLine();
$t1 = static fn(): int => fastH(); $t2 = static fn(): int => slowH();
$t1(); unset($t1); $t2(); unset($t2);

for ($i = 0; $i < 2; $i++) {
    $encode = json_encode(...);
    $json = $encode([$i]);
    unset($encode);
    $decode = json_decode(...);
    $decode($json);
    unset($decode);
}
PHP);

        $opcacheModes = [0];
        if (\extension_loaded('Zend OPcache')) {
            $opcacheModes[] = 1;
        }

        foreach ($opcacheModes as $opMode) {
            $reuseOut = $this->tmpDir()."/reuse-op{$opMode}.ztp";
            [$rc] = self::runShell(
                [PHP_BINARY, '-d', 'extension='.self::extPath(), '-d', 'zendtop.trigger=', '-d', "opcache.enable_cli={$opMode}", $reuseScript],
                ['ZENDTOP_OUT' => $reuseOut],
            );
            $this->assertSame(0, $rc);
            $profile = ProfileLoader::loadFile($reuseOut);

            $incSeen = [];
            $slowLine = null;
            $fastLine = null;
            $parentFound = false;
            $sameLineClosureFound = false;
            $twinLineClosures = 0;
            foreach ($profile->funcs as $fn) {
                if (preg_match('/^\{main:(inc[1-4]\.php)\}$/', $fn->name, $m)) {
                    $incSeen[$m[1]] = true;
                }
                if ($fn->file === realpath($reuseScript) || 'driver.php' === basename($fn->file)) {
                    if ('parentSameLine' === $fn->name) {
                        $parentFound = true;
                    } elseif (str_contains($fn->name, 'closure')) {
                        if (8 === $fn->line) {
                            $fastLine = $fn;
                        } elseif (11 === $fn->line) {
                            $slowLine = $fn;
                        } elseif (13 === $fn->line) {
                            $sameLineClosureFound = true;
                        } elseif (24 === $fn->line) {
                            $twinLineClosures++;
                        }
                    }
                }
            }

            $this->assertCount(4, $incSeen, "included files stay distinct (opcache={$opMode})");
            $this->assertNotNull($fastLine);
            $this->assertNotNull($slowLine);
            $this->assertGreaterThanOrEqual(15_000_000, $slowLine->inclNs);
            $this->assertLessThan(10_000_000, $fastLine->inclNs);
            $this->assertTrue($parentFound && $sameLineClosureFound);
            $this->assertSame(2, $twinLineClosures);

            $calls = array_column($profile->funcs, 'calls', 'name');
            $this->assertSame(2, $calls['json_encode'] ?? 0);
            $this->assertSame(2, $calls['json_decode'] ?? 0);
        }
    }

    public function testGeneratorCountsOncePerInvocation(): void
    {
        $script = $this->tmpDir().'/gen_test.php';
        $out = $this->tmpDir().'/gen_test.ztp';
        file_put_contents($script, <<<'PHP'
<?php
function genThousand(): Generator {
    for ($i = 0; $i < 1000; $i++) {
        yield $i;
    }
}
$sum = 0;
foreach (genThousand() as $v) { $sum += $v; }
foreach (genThousand() as $v) { $sum += $v; }
echo $sum;
PHP);

        [$rc, $stdout] = self::runShell(
            [PHP_BINARY, '-d', 'extension='.self::extPath(), '-d', 'zendtop.trigger=', $script],
            ['ZENDTOP_OUT' => $out],
        );
        $this->assertSame(0, $rc);
        $this->assertSame('999000', trim($stdout));

        $profile = ProfileLoader::loadFile($out);
        $genStat = null;
        foreach ($profile->funcs as $fn) {
            if ('genThousand' === $fn->name) {
                $genStat = $fn;
            }
        }
        $this->assertNotNull($genStat);
        $this->assertSame(2, $genStat->calls);
    }

    public function testDestroyedFiberSlotsAreReused(): void
    {
        $out = $this->tmpDir().'/fiber-reuse.ztp';
        $script = $this->tmpDir().'/fiber_reuse.php';
        file_put_contents($script, <<<'PHP'
<?php
function fiberBody(): int {
    Fiber::suspend(1);
    return 2;
}
for ($i = 0; $i < 2000; $i++) {
    $f = new Fiber(fiberBody(...));
    $f->start();
    $f->resume();
}
PHP);

        [$code] = self::runShell([
            PHP_BINARY, '-d', 'extension='.self::extPath(), '-d', 'zendtop.output="'.$out.'"', $script,
        ]);
        $this->assertSame(0, $code);

        $prof = ProfileLoader::loadFile($out);
        $calls = 0;
        foreach ($prof->funcs as $fn) {
            if ('fiberBody' === $fn->name) {
                $calls = $fn->calls;
            }
        }
        $this->assertSame(2000, $calls);
    }

    public function testSelectiveInternalsAndAttributionMetadata(): void
    {
        $script = $this->tmpDir().'/selective_internals.php';
        file_put_contents($script, <<<'PHP'
<?php
function renderChunk(int $n): string {
    ob_start();
    echo str_repeat('x', $n);
    $len = strlen('probe');
    $dt = new DateTimeImmutable('2026-12-19');
    return (string) ob_get_clean() . $len . $dt->format('Y');
}
for ($i = 0; $i < 12; $i++) {
    renderChunk(16);
}
PHP);

        $selOut = $this->tmpDir().'/selective.ztp';
        [$selCode, $selStdOut] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--summary',
            '--internals=ob_*,DateTimeImmutable::__construct',
            '-o', $selOut, '--', PHP_BINARY, $script,
        ]);
        $this->assertSame(0, $selCode);
        $selRaw = json_decode((string) file_get_contents($selOut), true);
        $selProf = ProfileLoader::loadFile($selOut);
        $selCalls = array_column($selProf->funcs, 'calls', 'name');

        $this->assertSame(12, $selCalls['ob_start'] ?? 0);
        $this->assertSame(12, $selCalls['ob_get_clean'] ?? 0);
        $this->assertSame(12, $selCalls['DateTimeImmutable::__construct'] ?? 0);
        $this->assertNull($selCalls['strlen'] ?? null);
        $this->assertSame('custom', $selRaw['meta']['internals_mode'] ?? '');
        $this->assertSame('caller_self', $selRaw['meta']['unobserved_internals_attribution'] ?? '');
        $this->assertSame(['ob_*', 'DateTimeImmutable::__construct'], $selRaw['meta']['extra_internals'] ?? []);
        $this->assertStringContainsString('Internals: default + ob_*, DateTimeImmutable::__construct', $selStdOut);

        $defOut = $this->tmpDir().'/default.ztp';
        [$defCode, $defStdOut] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $defOut, '--', PHP_BINARY, $script]);
        $this->assertSame(0, $defCode);
        $defRaw = json_decode((string) file_get_contents($defOut), true);
        $this->assertSame('default', $defRaw['meta']['internals_mode'] ?? '');
        $this->assertSame('caller_self', $defRaw['meta']['unobserved_internals_attribution'] ?? '');
        $this->assertStringContainsString('Internals: default (untracked roll into caller', $defStdOut);

        $allOut = $this->tmpDir().'/all.ztp';
        [$allCode, $allStdOut] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '--all-internals', '-o', $allOut, '--', PHP_BINARY, $script]);
        $this->assertSame(0, $allCode);
        $allRaw = json_decode((string) file_get_contents($allOut), true);
        $this->assertSame('all', $allRaw['meta']['internals_mode'] ?? '');
        $this->assertNull($allRaw['meta']['unobserved_internals_attribution'] ?? null);
        $this->assertStringContainsString('Internals: all', $allStdOut);
    }

    public function testPhp84FileLevelClosurePathShortening(): void
    {
        if (\PHP_VERSION_ID < 80400) {
            $this->markTestSkipped('PHP 8.4+ closure naming');
        }

        $clDir = $this->tmpDir().'/deep/nested/plugin-dir';
        mkdir($clDir, 0777, true);
        $clScript = $clDir.'/my_plugin.php';
        file_put_contents($clScript, <<<'PHP'
<?php
namespace App\Demo;
class Runner {
    public function run(): int {
        $fn = static fn (): int => 42;
        return $fn();
    }
}
$top = static function (): int { return 7; };
$top();
(new Runner())->run();
PHP);

        $clOut = $this->tmpDir().'/closure_names.ztp';
        [$code] = self::runShell([PHP_BINARY, '-d', 'extension='.self::extPath(), '-d', 'zendtop.output="'.$clOut.'"', $clScript]);
        $this->assertSame(0, $code);

        $prof = ProfileLoader::loadFile($clOut);
        $names = array_column($prof->funcs, 'name');
        $this->assertContains('{closure:my_plugin.php:9}', $names);
        foreach ($names as $name) {
            $this->assertStringNotContainsString('plugin-dir/my_plugin.php', $name);
            $this->assertStringNotContainsString('plugin-dir\\my_plugin.php', $name);
        }
        $hasMethodClosure = false;
        foreach ($names as $name) {
            if (str_contains($name, 'App\\Demo\\Runner::{closure:App\\Demo\\Runner::run():5}')) {
                $hasMethodClosure = true;
            }
        }
        $this->assertTrue($hasMethodClosure);
    }

    public function testOutputDirFilenameIncludesThreadIdUnderZts(): void
    {
        $outDir = $this->tmpDir().'/out-dir';
        mkdir($outDir, 0700, true);

        [$code] = self::runShell([
            PHP_BINARY,
            '-d', 'extension="'.self::extPath().'"',
            '-d', 'zendtop.output=',
            '-d', 'zendtop.output_dir="'.$outDir.'"',
            '-d', 'zendtop.trigger=',
            '-r', 'echo "ok";',
        ]);
        $this->assertSame(0, $code);

        $files = glob($outDir.'/*.ztp') ?: [];
        $this->assertCount(1, $files);
        $base = basename($files[0]);

        if (\PHP_ZTS) {
            $this->assertMatchesRegularExpression('/^\d+-\d+-[0-9a-f]+-\d{6}\.ztp$/', $base);
        } else {
            $this->assertMatchesRegularExpression('/^\d+-\d+-\d{6}\.ztp$/', $base);
        }
    }
}
