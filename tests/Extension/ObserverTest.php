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
            'echo (int)(function_exists("zendtop_tty_enter") && function_exists("zendtop_tty_leave") && function_exists("zendtop_tty_size") && function_exists("zendtop_tty_read_key") && function_exists("zendtop_start") && function_exists("zendtop_stop") && function_exists("zendtop_discard"));',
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
    return static function (): int { usleep(40000); return 2 + 2; };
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

    public function testInterleavedFibersKeepSeparateTimeMemoryAndRecursionTotals(): void
    {
        $out = $this->tmpDir().'/fibers.ztp';
        $script = $this->tmpDir().'/fibers.php';
        file_put_contents($script, <<<'PHP'
<?php
function worker(int $depth): void {
    if ($depth) {
        worker($depth - 1);
        return;
    }
    $GLOBALS['retained'][] = str_repeat('x', 65536);
    Fiber::suspend();
    usleep(1000);
}
for ($i = 0; $i < 12; $i++) {
    $fibers[] = $fiber = new Fiber(worker(...));
    $fiber->start(2);
}
foreach ($fibers as $fiber) {
    $fiber->resume();
}
PHP);
        [$code, , $err] = self::runShell([
            PHP_BINARY, '-d', 'extension='.self::extPath(), $script,
        ], ['ZENDTOP_OUT' => $out]);
        $this->assertSame(0, $code, $err);

        $profile = ProfileLoader::loadFile($out);
        $rootNs = 0;
        $worker = null;
        foreach ($profile->nodes as $node) {
            $this->assertSame($node->selfNs + array_sum(array_column($node->children, 'inclNs')), $node->inclNs);
            $this->assertSame($node->selfNetAlloc + array_sum(array_column($node->children, 'inclNetAlloc')), $node->inclNetAlloc);
            if ($node->parentId < 0) {
                $rootNs += $node->inclNs;
                if ('worker' === $node->func->name) {
                    $worker = $node;
                }
            }
        }
        $this->assertGreaterThanOrEqual($rootNs, $profile->wallNs);
        $this->assertNotNull($worker);
        $this->assertSame(36, $worker->func->calls);
        $this->assertSame($worker->inclNs, $worker->func->inclNs);
        $this->assertSame($worker->inclAlloc, $worker->func->inclAlloc);
        $this->assertSame($worker->inclNetAlloc, $worker->func->inclNetAlloc);
        $this->assertGreaterThanOrEqual(12 * 65536, $worker->func->inclNetAlloc);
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

        [$code, $diff] = self::runShell([PHP_BINARY, self::binPath(), 'diff', $defOut, $selOut]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Tracing settings differ', $diff);
        $this->assertStringContainsString("| Function Calls | {$defRaw['meta']['total_calls']} | {$selProf->totalCalls} | n/a |", $diff);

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

    public function testGcHookCapturesCyclesDestructorsPostGcAllocsNetAllocAndExactTreeMath(): void
    {
        $script = $this->tmpDir().'/gc_probe.php';
        $out = $this->tmpDir().'/gc_probe.ztp';
        file_put_contents($script, <<<'PHP'
<?php
class CyclicNode {
    public ?CyclicNode $peer = null;
    public string $payload;
    public static int $destructs = 0;
    public function __construct(int $size = 4096) { $this->payload = str_repeat("x", $size); }
    public function __destruct() { self::$destructs++; }
}
$retained = [];
function leaker(): void {
    global $retained;
    for ($i = 0; $i < 200; $i++) { $retained[] = str_repeat("L", 8192); }
}
function churner(): void {
    for ($i = 0; $i < 200; $i++) { $tmp = str_repeat("C", 8192); unset($tmp); }
}
function triggerGcAndAllocAfter(): array {
    for ($i = 0; $i < 500; $i++) {
        $a = new CyclicNode(4096);
        $b = new CyclicNode(4096);
        $a->peer = $b;
        $b->peer = $a;
    }
    gc_collect_cycles();
    $after = [];
    for ($i = 0; $i < 100; $i++) { $after[] = str_repeat("A", 4096); }
    return $after;
}
leaker();
churner();
$kept = triggerGcAndAllocAfter();
echo json_encode(gc_status());
// Windows can wake before the requested sleep interval.
$deadline = hrtime(true) + 25_000_000;
do {
    usleep(5000);
} while (hrtime(true) < $deadline);
PHP);

        [$code, $stdout] = self::runShell([
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.output="'.$out.'"', $script,
        ]);
        $this->assertSame(0, $code);

        $gc = json_decode($stdout, true, flags: JSON_THROW_ON_ERROR);
        $prof = ProfileLoader::loadFile($out);
        $this->assertGreaterThanOrEqual(1, $prof->gcRuns);
        $this->assertSame($gc['runs'], $prof->gcRuns);
        $this->assertSame($gc['collected'], $prof->gcCollected);
        $this->assertGreaterThanOrEqual(998, $prof->gcCollected);
        $this->assertGreaterThan(1_000_000, $prof->gcFreedBytes);
        $this->assertGreaterThan(0, $prof->gcNs);
        $this->assertGreaterThanOrEqual(20_000_000, $prof->wallNs);
        if ($prof->cpuNs > 0) {
            $this->assertLessThan($prof->wallNs, $prof->cpuNs);
        }

        // Exact 0 ns & 0 byte tree reconciliation across every node
        foreach ($prof->nodes as $n) {
            $childNs = 0;
            $childNet = 0;
            foreach ($n->children as $c) {
                $childNs += $c->inclNs;
                $childNet += $c->inclNetAlloc;
            }
            $this->assertSame($n->selfNs + $childNs, $n->inclNs);
            $this->assertSame($n->selfNetAlloc + $childNet, $n->inclNetAlloc);
        }

        $byName = [];
        foreach ($prof->funcs as $f) {
            $byName[$f->name] = $f;
        }
        $this->assertNotNull($byName['{gc}'] ?? null);
        $this->assertLessThan(0, $byName['{gc}']->selfNetAlloc);
        $this->assertGreaterThan(1_000_000, $byName['leaker']->selfNetAlloc);
        $this->assertSame(0, $byName['churner']->selfNetAlloc);
        $this->assertGreaterThan(300_000, $byName['triggerGcAndAllocAfter']->selfAlloc);

        // Destructors triggered during GC must appear as children of {gc}
        $gcChildDestruct = false;
        foreach ($prof->nodes as $n) {
            if ('CyclicNode::__destruct' === $n->func->name && $n->parentId >= 0) {
                $parent = $prof->nodes[$n->parentId] ?? null;
                if (null !== $parent && '{gc}' === $parent->func->name && $n->calls > 500) {
                    $gcChildDestruct = true;
                }
            }
        }
        $this->assertTrue($gcChildDestruct);
    }

    public function testDestructorCollectionAttemptsDoNotCreateExtraGcFrames(): void
    {
        $out = $this->tmpDir().'/recursive-gc.ztp';
        [$code, $stdout] = self::runShell([
            PHP_BINARY, '-d', 'extension='.self::extPath(), '-r', <<<'PHP'
class Ring {
    public self $peer;
    public function __construct() { $this->peer = $this; }
    public function __destruct() { gc_collect_cycles(); }
}
for ($i = 0; $i < 50; $i++) new Ring();
gc_collect_cycles();
echo gc_status()['runs'];
PHP,
        ], ['ZENDTOP_OUT' => $out]);
        $this->assertSame(0, $code);
        $profile = ProfileLoader::loadFile($out);
        $this->assertSame((int) $stdout, $profile->gcRuns);
        $calls = array_column($profile->funcs, 'calls', 'name');
        $this->assertSame(1, $calls['{gc}']);
        $this->assertSame(50, $calls['Ring::__destruct']);
    }

    public function testMissingOutputDirectoryLogsFailureWithoutChangingTheResponse(): void
    {
        $log = $this->tmpDir().'/errors.log';
        [$code, $stdout, $stderr] = self::runShell([
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'error_log="'.$log.'"',
            '-d', 'zendtop.output_dir="'.$this->tmpDir().'/missing"', '-r', 'echo "ok";',
        ]);
        $this->assertSame(0, $code);
        $this->assertSame('ok', $stdout);
        $this->assertFileExists($log, $stderr);
        $this->assertStringContainsString('cannot open profile output', (string) file_get_contents($log));
    }

    public function testEmptyGcCallsDoNotCountAsCollectionRuns(): void
    {
        $out = $this->tmpDir().'/empty-gc.ztp';
        [$code, $stdout] = self::runShell([
            PHP_BINARY, '-d', 'extension='.self::extPath(), '-r',
            'for ($i = 0; $i < 10; $i++) gc_collect_cycles(); echo gc_status()["runs"];',
        ], ['ZENDTOP_OUT' => $out]);
        $this->assertSame(0, $code);
        $profile = ProfileLoader::loadFile($out);
        $this->assertSame((int) $stdout, $profile->gcRuns);
        $this->assertSame(0, $profile->gcCollected);
        $this->assertSame(0, $profile->gcFreedBytes);
    }

    public function testCompileHookDistinguishesOpcacheHitsFromDiskCompiles(): void
    {
        if (!\extension_loaded('Zend OPcache')) {
            $this->markTestSkipped('Zend OPcache not loaded');
        }

        $appDir = $this->tmpDir().'/opcache-app';
        $outOn = $this->tmpDir().'/opcache-on';
        $outOff = $this->tmpDir().'/opcache-off';
        mkdir($appDir, 0777, true);
        mkdir($outOn, 0700, true);
        mkdir($outOff, 0700, true);

        for ($i = 1; $i <= 5; $i++) {
            $f = $appDir."/mod{$i}.php";
            file_put_contents($f, "<?php \$GLOBALS['m{$i}'] = {$i};\n");
            touch($f, time() - 10);
        }
        $idx = $appDir.'/index.php';
        file_put_contents($idx, "<?php for (\$i = 1; \$i <= 5; \$i++) { require __DIR__ . \"/mod{\$i}.php\"; } echo 'OK';\n");
        touch($idx, time() - 10);

        $runPair = function (int $opEnable, string $outDir) use ($appDir): array {
            $port = self::allocateFreePort();
            $nullDev = self::nullDevice();
            $proc = proc_open(
                [
                    PHP_BINARY,
                    '-d', "opcache.enable={$opEnable}",
                    '-d', "opcache.enable_cli={$opEnable}",
                    '-d', 'extension="'.self::extPath().'"',
                    '-d', 'zendtop.output=',
                    '-d', 'zendtop.output_dir="'.$outDir.'"',
                    '-d', 'zendtop.trigger=',
                    '-S', "127.0.0.1:{$port}",
                    '-t', $appDir,
                ],
                [0 => ['file', $nullDev, 'r'], 1 => ['file', $nullDev, 'w'], 2 => ['file', $nullDev, 'w']],
                $pipes,
                $appDir,
            );
            try {
                $this->assertTrue(self::waitForPort($port));
                @file_get_contents("http://127.0.0.1:{$port}/index.php");
                usleep(80_000);
                @file_get_contents("http://127.0.0.1:{$port}/index.php");
                usleep(100_000);
            } finally {
                self::terminateProcess($proc);
            }

            $files = glob($outDir.'/*.ztp') ?: [];
            sort($files);

            return array_map(static fn (string $f) => ProfileLoader::loadFile($f), $files);
        };

        $offProfs = $runPair(0, $outOff);
        $this->assertCount(2, $offProfs);
        $this->assertSame(6, $offProfs[0]->compileCount);
        $this->assertSame(6, $offProfs[1]->compileCount);

        $onProfs = $runPair(1, $outOn);
        $this->assertCount(2, $onProfs);
        $this->assertSame(6, $onProfs[0]->compileCount);
        $this->assertSame(0, $onProfs[1]->compileCount);
        $this->assertSame(0, $onProfs[1]->compileNs);
    }

    public function testProductionSafetySampleRateMinWallMaxNodesMaxFilesAndAppTag(): void
    {
        // 1. sample_rate=0 skips profiling completely
        $zeroOut = $this->tmpDir().'/sample_zero.ztp';
        [$rc] = self::runShell([
            PHP_BINARY, '-d', 'extension='.self::extPath(),
            '-d', 'zendtop.output="'.$zeroOut.'"',
            '-d', 'zendtop.sample_rate=0',
            '-r', 'echo "ok";',
        ]);
        $this->assertSame(0, $rc);
        $this->assertFileDoesNotExist($zeroOut);

        // 2. min_wall_ms skips fast requests and keeps slow requests
        $fastOut = $this->tmpDir().'/min_fast.ztp';
        $slowOut = $this->tmpDir().'/min_slow.ztp';
        [$rc1] = self::runShell([
            PHP_BINARY, '-d', 'extension='.self::extPath(),
            '-d', 'zendtop.output="'.$fastOut.'"',
            '-d', 'zendtop.min_wall_ms=60',
            '-r', 'echo "fast";',
        ]);
        [$rc2] = self::runShell([
            PHP_BINARY, '-d', 'extension='.self::extPath(),
            '-d', 'zendtop.output="'.$slowOut.'"',
            '-d', 'zendtop.min_wall_ms=30',
            '-d', 'zendtop.app=shop-api',
            '-r', 'usleep(45000); echo "slow";',
        ]);
        $this->assertSame(0, $rc1);
        $this->assertSame(0, $rc2);
        $this->assertFileDoesNotExist($fastOut);
        $this->assertFileExists($slowOut);
        $slowProf = ProfileLoader::loadFile($slowOut);
        $this->assertSame('shop-api', $slowProf->app);
        $this->assertGreaterThanOrEqual(30_000_000, $slowProf->wallNs);

        // 3. max_nodes caps call tree size, reports nodes_dropped, and keeps 0ns/0B tree math
        $capOut = $this->tmpDir().'/max_nodes.ztp';
        [$rc3] = self::runShell([
            PHP_BINARY, '-d', 'extension='.self::extPath(),
            '-d', 'zendtop.output="'.$capOut.'"',
            '-d', 'zendtop.max_nodes=4',
            '-r', 'function f1(){} function f2(){} function f3(){} function f4(){} function f5(){} function f6(){} f1();f2();f3();f4();f5();f6();',
        ]);
        $this->assertSame(0, $rc3);
        $capProf = ProfileLoader::loadFile($capOut);
        $this->assertSame(4, \count($capProf->nodes));
        $this->assertGreaterThanOrEqual(3, $capProf->nodesDropped);
        foreach ($capProf->nodes as $node) {
            $this->assertSame($node->selfNs + array_sum(array_column($node->children, 'inclNs')), $node->inclNs);
            $this->assertSame($node->selfNetAlloc + array_sum(array_column($node->children, 'inclNetAlloc')), $node->inclNetAlloc);
        }

        // 4. max_files prunes oldest .ztp files in output_dir
        $ringDir = $this->tmpDir().'/ring-dir';
        mkdir($ringDir, 0700, true);
        for ($i = 0; $i < 5; $i++) {
            [$rcRing] = self::runShell([
                PHP_BINARY, '-d', 'extension='.self::extPath(),
                '-d', 'zendtop.output_dir="'.$ringDir.'"',
                '-d', 'zendtop.max_files=2',
                '-r', 'echo '.$i.';',
            ]);
            $this->assertSame(0, $rcRing);
        }
        $remaining = glob($ringDir.'/*.ztp') ?: [];
        $this->assertCount(2, $remaining);
    }

    public function testUserFastPathHandlesLoopsExceptionsAndExactTreeMath(): void
    {
        $out = $this->tmpDir().'/user_fast_path.ztp';
        [$rc, $stdout, $stderr] = self::runShell([
            PHP_BINARY, '-d', 'extension='.self::extPath(), '-r', <<<'PHP'
function leafA(int $n): int { return $n + 1; }
function leafB(int $n): int {
    if ($n === 3) {
        throw new RuntimeException('boom');
    }
    return leafA($n) * 2;
}
function runner(): int {
    $sum = 0;
    for ($i = 0; $i < 50; ++$i) {
        $sum += leafA($i);
    }
    for ($i = 0; $i < 5; ++$i) {
        try {
            $sum += leafB($i);
        } catch (RuntimeException) {
            $sum += 1000;
        }
    }
    return $sum;
}
echo runner();
PHP,
        ], ['ZENDTOP_OUT' => $out]);
        $this->assertSame(0, $rc, $stderr);
        $this->assertSame('2297', $stdout);

        $profile = ProfileLoader::loadFile($out);
        $calls = array_column($profile->funcs, 'calls', 'name');
        $this->assertSame(1, $calls['runner']);
        $this->assertSame(5, $calls['leafB']);
        $this->assertSame(54, $calls['leafA']);
        foreach ($profile->nodes as $node) {
            $this->assertSame($node->selfNs + array_sum(array_column($node->children, 'inclNs')), $node->inclNs);
            $this->assertSame($node->selfNetAlloc + array_sum(array_column($node->children, 'inclNetAlloc')), $node->inclNetAlloc);
        }
    }

    public function testLineSamplingDefersPcntlSignalsUntilDispatchAndPreservesAsyncSignals(): void
    {
        if (!\function_exists('pcntl_signal') || !\function_exists('pcntl_async_signals') || !\function_exists('posix_kill')) {
            $this->markTestSkipped('pcntl/posix extensions not available');
        }

        $deferredScript = $this->tmpDir().'/deferred_signal.php';
        file_put_contents($deferredScript, <<<'PHP'
<?php
pcntl_async_signals(false);
pcntl_signal(SIGTERM, static function (): void {
    echo "handled\n";
    exit(0);
});

$db = new PDO('sqlite:'.$argv[1]);
$db->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY)');
$db->beginTransaction();
$db->exec('INSERT INTO jobs VALUES (1)');
posix_kill(getmypid(), SIGTERM);
for ($i = 0; $i < 20; ++$i) {
    usleep(1000);
}
$db->commit();
echo "committed\n";
pcntl_signal_dispatch();
PHP);

        foreach (['--lines', '--sample-only'] as $mode) {
            for ($i = 0; $i < 3; ++$i) {
                $dbPath = $this->tmpDir()."/job_{$mode}_{$i}.db";
                [$rc, $out, $err] = self::runShell([
                    PHP_BINARY, self::binPath(), 'run', '--summary', $mode, '--', PHP_BINARY, $deferredScript, $dbPath,
                ]);
                $this->assertSame(0, $rc, "{$mode} run {$i}: {$err}");
                $this->assertMatchesRegularExpression('/committed\Rhandled\R/', $out, "{$mode} run {$i}: {$out}");
                $pdo = new \PDO('sqlite:'.$dbPath);
                $this->assertSame(1, (int) $pdo->query('SELECT COUNT(*) FROM jobs')->fetchColumn());
            }
        }

        $asyncScript = $this->tmpDir().'/async_signal.php';
        file_put_contents($asyncScript, <<<'PHP'
<?php
pcntl_async_signals(true);
pcntl_signal(SIGTERM, static function (): void {
    echo "async_handled\n";
    exit(0);
});
posix_kill(getmypid(), SIGTERM);
for ($i = 0; $i < 40; ++$i) {
    usleep(1000);
}
echo "not_handled\n";
PHP);

        foreach (['--lines', '--sample-only'] as $mode) {
            [$rc, $out, $err] = self::runShell([
                PHP_BINARY, self::binPath(), 'run', '--summary', $mode, '--', PHP_BINARY, $asyncScript,
            ]);
            $this->assertSame(0, $rc, "{$mode}: {$err}");
            $this->assertStringContainsString('async_handled', $out);
            $this->assertStringNotContainsString('not_handled', $out);
        }
    }
}
