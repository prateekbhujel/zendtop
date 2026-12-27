<?php

declare(strict_types=1);

namespace ZendTop\Tests\Traps;

use ZendTop\Export\HtmlFlamegraphExporter;
use ZendTop\Profile\Diagnostic;
use ZendTop\Profile\ProfileDiff;
use ZendTop\Profile\ProfileLoader;
use ZendTop\Profile\ScalingAnalyzer;
use ZendTop\Tests\TestCase;

/**
 * Reproducible real-world PHP performance and correctness trap suite.
 * Every trap pairs a real failing pattern with an explicit negative control
 * so detections prove both sensitivity and zero false positives.
 */
final class ProductionTrapsTest extends TestCase
{
    public function testTrap1BulkUpdateSilentlyDropsAuditWritesAndObserverCallbacks(): void
    {
        $script = $this->tmpDir().'/bulk_audit_trap.php';
        file_put_contents($script, <<<'PHP'
<?php
$mode = $argv[1] ?? 'original';
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, status TEXT)');
$pdo->exec('CREATE TABLE audit_log (id INTEGER PRIMARY KEY AUTOINCREMENT, order_id INTEGER, event TEXT)');
$ins = $pdo->prepare('INSERT INTO orders (id, status) VALUES (?, ?)');
for ($i = 1; $i <= 40; $i++) {
    $ins->execute([$i, 'pending']);
}

final class OrderObserver
{
    public function __construct(private PDO $pdo) {}
    public function updated(int $orderId): void
    {
        $st = $this->pdo->prepare('INSERT INTO audit_log (order_id, event) VALUES (?, ?)');
        $st->execute([$orderId, 'shipped']);
    }
}

$observer = new OrderObserver($pdo);
if ('original' === $mode) {
    $upd = $pdo->prepare('UPDATE orders SET status = ? WHERE id = ?');
    for ($i = 1; $i <= 40; $i++) {
        $upd->execute(['shipped', $i]);
        $observer->updated($i);
    }
} elseif ('broken_fast' === $mode) {
    // Bulk update cuts SQL by ~98%, silently skipping OrderObserver::updated and audit_log inserts.
    $pdo->exec("UPDATE orders SET status = 'shipped'");
} elseif ('correct_fast' === $mode) {
    $pdo->exec("UPDATE orders SET status = 'shipped'");
    $placeholders = implode(',', array_fill(0, 40, '(?, ?)'));
    $params = [];
    for ($i = 1; $i <= 40; $i++) {
        $params[] = $i;
        $params[] = 'shipped';
    }
    $pdo->prepare("INSERT INTO audit_log (order_id, event) VALUES {$placeholders}")->execute($params);
}
echo (int) $pdo->query('SELECT COUNT(*) FROM audit_log')->fetchColumn();
PHP);

        $origOut = $this->tmpDir().'/orig.ztp';
        $brokenOut = $this->tmpDir().'/broken.ztp';
        $correctOut = $this->tmpDir().'/correct.ztp';

        [$rc1, $out1] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $origOut, '--', PHP_BINARY, $script, 'original']);
        [$rc2, $out2] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $brokenOut, '--', PHP_BINARY, $script, 'broken_fast']);
        [$rc3, $out3] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $correctOut, '--', PHP_BINARY, $script, 'correct_fast']);

        $this->assertSame(0, $rc1, $out1);
        $this->assertSame(0, $rc2, $out2);
        $this->assertSame(0, $rc3, $out3);

        $orig = ProfileLoader::loadFile($origOut);
        $broken = ProfileLoader::loadFile($brokenOut);
        $correct = ProfileLoader::loadFile($correctOut);

        $brokenDiff = ProfileDiff::compare($orig, $broken);
        $brokenLabels = [];
        foreach ($brokenDiff->workChanges as $wc) {
            $brokenLabels[$wc['label']] = [$wc['before'], $wc['after']];
        }
        $foundMissingAudit = false;
        foreach ($brokenLabels as $label => [$b, $a]) {
            if (str_contains($label, 'INSERT audit_log') && 40 === $b && 0 === $a) {
                $foundMissingAudit = true;
            }
        }
        $this->assertTrue($foundMissingAudit, 'Expected diff to surface missing INSERT audit_log (40 -> 0): '.json_encode($brokenLabels));

        $foundObserverDrop = false;
        foreach ($brokenDiff->functions as $fd) {
            if (str_contains($fd->name, 'OrderObserver::updated') && 40 === $fd->beforeCalls && 0 === $fd->afterCalls) {
                $foundObserverDrop = true;
            }
        }
        $this->assertTrue($foundObserverDrop, 'Expected diff to surface dropped OrderObserver::updated (40 -> 0).');

        // Control: correct bulk optimization keeps INSERT audit_log non-zero (40 -> 1 batched insert).
        $correctDiff = ProfileDiff::compare($orig, $correct);
        $foundBatchedAudit = false;
        foreach ($correctDiff->workChanges as $wc) {
            if (str_contains($wc['label'], 'INSERT audit_log') && 40 === $wc['before'] && 1 === $wc['after']) {
                $foundBatchedAudit = true;
            }
        }
        $this->assertTrue($foundBatchedAudit, 'Expected correct bulk optimization to show INSERT audit_log 40 -> 1.');
    }

    public function testTrap2HttpInsideOpenTransactionVsOutsideControl(): void
    {
        if (!\extension_loaded('curl')) {
            $this->markTestSkipped('ext-curl required');
        }

        // Start a tiny ephemeral HTTP stub on loopback.
        $srv = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        if (!\is_resource($srv)) {
            $this->markTestSkipped('Unable to bind local test socket');
        }
        $addr = (string) stream_socket_get_name($srv, false);
        fclose($srv);
        $port = (int) substr($addr, strrpos($addr, ':') + 1);

        $router = $this->tmpDir().'/stub_http.php';
        file_put_contents($router, "<?php header('Content-Type: text/plain'); echo 'paid';");
        $httpProc = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", $router],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $httpPipes,
        );
        if (!\is_resource($httpProc)) {
            $this->markTestSkipped('Unable to launch local HTTP stub');
        }

        try {
            $ready = false;
            for ($i = 0; $i < 30; $i++) {
                $c = @stream_socket_client("tcp://127.0.0.1:{$port}", $e, $s, 0.2);
                if (\is_resource($c)) {
                    fclose($c);
                    $ready = true;
                    break;
                }
                usleep(50_000);
            }
            $this->assertTrue($ready, 'Local HTTP stub did not start');

            $script = $this->tmpDir().'/tx_http_trap.php';
            file_put_contents($script, <<<'PHP'
<?php
$mode = $argv[1];
$url = $argv[2];
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, status TEXT)');
$pdo->exec("INSERT INTO orders VALUES (1, 'pending')");

function callPaymentGateway(string $url): string {
    $ch = curl_init($url);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    $res = (string) curl_exec($ch);
    curl_close($ch);
    return $res;
}

$pdo->beginTransaction();
$pdo->exec("UPDATE orders SET status = 'paid' WHERE id = 1");
if ('inside' === $mode) {
    callPaymentGateway($url);
    $pdo->commit();
} else {
    $pdo->commit();
    callPaymentGateway($url);
}
PHP);

            $inOut = $this->tmpDir().'/tx-in.ztp';
            $outOut = $this->tmpDir().'/tx-out.ztp';
            [$rc1, $s1] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $inOut, '--', PHP_BINARY, $script, 'inside', "http://127.0.0.1:{$port}/pay"]);
            [$rc2, $s2] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $outOut, '--', PHP_BINARY, $script, 'outside', "http://127.0.0.1:{$port}/pay"]);

            $this->assertSame(0, $rc1, $s1);
            $this->assertSame(0, $rc2, $s2);

            $inside = ProfileLoader::loadFile($inOut);
            $outside = ProfileLoader::loadFile($outOut);

            // Identical SQL and HTTP counts, yet TX diagnostic catches ONLY the inside-transaction call.
            $this->assertSame($inside->totalSql, $outside->totalSql);
            $this->assertSame($inside->totalHttp, $outside->totalHttp);
            $this->assertCount(1, $inside->transactionHttpEvents());
            $this->assertCount(0, $outside->transactionHttpEvents());
            $this->assertStringContainsString('[TX  ]', $s1);
            $this->assertStringNotContainsString('[TX  ]', $s2);
        } finally {
            foreach ($httpPipes as $pipe) {
                if (\is_resource($pipe)) {
                    fclose($pipe);
                }
            }
            proc_terminate($httpProc);
            proc_close($httpProc);
        }
    }

    public function testTrap3EmpiricalScalingClassifiesConstantLinearQuadraticMemoryAndCacheControl(): void
    {
        $script = $this->tmpDir().'/scale_traps.php';
        file_put_contents($script, <<<'PHP'
<?php
$mode = $argv[1];
$n = (int) ($argv[2] ?? getenv('ZENDTOP_N') ?: 10);

if ('n1' === $mode) {
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, v TEXT)');
    $ins = $pdo->prepare('INSERT INTO t VALUES (?, ?)');
    for ($i = 1; $i <= $n; $i++) $ins->execute([$i, "v$i"]);
    $sel = $pdo->prepare('SELECT v FROM t WHERE id = ?');
    for ($i = 1; $i <= $n; $i++) { $sel->execute([$i]); $sel->fetchColumn(); }
} elseif ('quad_calls' === $mode) {
    function pairScore(int $a, int $b): int { return ($a ^ $b) & 3; }
    $acc = 0;
    for ($i = 0; $i < $n; $i++) {
        for ($j = 0; $j < $n; $j++) $acc += pairScore($i, $j);
    }
    echo $acc;
} elseif ('quad_alloc' === $mode) {
    function growList(int $n): array {
        $all = [];
        for ($i = 0; $i < $n; $i++) {
            $all = array_merge($all, [$i, $i + 1, $i + 2, $i + 3]);
        }
        return $all;
    }
    echo count(growList($n));
} elseif ('batch_ram' === $mode) {
    // O(1) SQL queries (0), but O(N) unchunked memory allocation.
    $rows = [];
    $chunk = str_repeat('z', 8192);
    for ($i = 0; $i < $n; $i++) {
        $rows[] = $chunk.$i;
    }
    echo count($rows);
} elseif ('cache_warmup' === $mode) {
    // Intentional 1-per-50k prefetch cache (avg_php_dev control): must stay O(1) with zero alarm!
    $pdo = new PDO('sqlite::memory:');
    $pdo->exec('CREATE TABLE k (id INTEGER PRIMARY KEY, v TEXT)');
    $pdo->exec("INSERT INTO k VALUES (1, 'ok')");
    $cache = [];
    for ($i = 1; $i <= $n; $i++) {
        if (!isset($cache[$i])) {
            $pdo->query('SELECT id, v FROM k LIMIT 50000')->fetchAll();
            for ($j = $i; $j < $i + 50000; $j++) $cache[$j] = true;
        }
    }
}
PHP);

        // 1. N+1 SQL fails --max-sql-order=constant (exit 1) and identifies O(N) SQL.
        [$rcN1, $jsonN1] = self::runShell([PHP_BINARY, self::binPath(), 'scale', '--sizes=10,40,160', '--json', '--max-sql-order=constant', '--', PHP_BINARY, $script, 'n1', '{n}']);
        $this->assertSame(1, $rcN1, $jsonN1);
        $dN1 = json_decode($jsonN1, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame(ScalingAnalyzer::ORDER_LINEAR, $dN1['totals']['sql']['order']);
        $this->assertGreaterThan(0, \count($dN1['sqlHotspots']));

        // 2. Quadratic nested loop fails --no-quadratic (exit 1) and pinpoints pairScore.
        [$rcQ, $jsonQ] = self::runShell([PHP_BINARY, self::binPath(), 'scale', '--sizes=10,30,90', '--json', '--no-quadratic', '--', PHP_BINARY, $script, 'quad_calls', '{n}']);
        $this->assertSame(1, $rcQ, $jsonQ);
        $dQ = json_decode($jsonQ, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame(ScalingAnalyzer::ORDER_QUADRATIC, $dQ['totals']['calls']['order']);
        $this->assertSame('pairScore', $dQ['functionHotspots'][0]['name']);
        $this->assertSame(ScalingAnalyzer::ORDER_QUADRATIC, $dQ['functionHotspots'][0]['series']['order']);

        // 3. Quadratic array_merge in loop triggers O(N^2) peak RAM / alloc and fails --no-quadratic!
        [$rcQa, $jsonQa] = self::runShell([PHP_BINARY, self::binPath(), 'scale', '--sizes=80,160,320', '--json', '--no-quadratic', '--all-internals', '--', PHP_BINARY, $script, 'quad_alloc', '{n}']);
        $this->assertSame(1, $rcQa, $jsonQa);
        $dQa = json_decode($jsonQa, true, 512, \JSON_THROW_ON_ERROR);
        $foundQuadAlloc = false;
        foreach ($dQa['functionHotspots'] as $fn) {
            if (ScalingAnalyzer::ORDER_QUADRATIC === $fn['series']['order']) {
                $foundQuadAlloc = true;
            }
        }
        $this->assertTrue($foundQuadAlloc, 'Expected O(N^2) allocation hotspot for array_merge loop: '.$jsonQa);

        // 4. Unchunked batch memory: O(1) SQL, O(N) Peak RAM with projection!
        [$rcM, $jsonM] = self::runShell([PHP_BINARY, self::binPath(), 'scale', '--sizes=20,80,320', '--json', '--', PHP_BINARY, $script, 'batch_ram', '{n}']);
        $this->assertSame(0, $rcM, $jsonM);
        $dM = json_decode($jsonM, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame(ScalingAnalyzer::ORDER_CONSTANT, $dM['totals']['sql']['order']);
        $this->assertSame(ScalingAnalyzer::ORDER_LINEAR, $dM['totals']['peakMem']['order']);
        $this->assertGreaterThan(50_000_000, $dM['totals']['peakMem']['projectedValue']);

        // 5. Intentional 1-per-50k cache warmup control passes BOTH gates (exit 0, O(1) SQL and RAM).
        [$rcCtrl, $jsonCtrl] = self::runShell([PHP_BINARY, self::binPath(), 'scale', '--sizes=10,50,200', '--json', '--max-sql-order=constant', '--no-quadratic', '--', PHP_BINARY, $script, 'cache_warmup', '{n}']);
        $this->assertSame(0, $rcCtrl, $jsonCtrl);
        $dCtrl = json_decode($jsonCtrl, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame(ScalingAnalyzer::ORDER_CONSTANT, $dCtrl['totals']['sql']['order']);
        $this->assertSame(ScalingAnalyzer::ORDER_CONSTANT, $dCtrl['totals']['peakMem']['order']);
        $this->assertTrue($dCtrl['passed']);

        // 6. Incomplete capture (dropped SQL or sampled memory) must report incomplete and fail gates honestly.
        $p1 = ProfileLoader::fromJson(json_encode(['version' => 1, 'meta' => ['total_sql' => 5, 'sql_dropped' => 1, 'peak_mem_bytes' => 1_000_000, 'peak_mem_mode' => 'sampled']]));
        $p2 = ProfileLoader::fromJson(json_encode(['version' => 1, 'meta' => ['total_sql' => 5, 'peak_mem_bytes' => 1_000_000]]));
        $inc = ScalingAnalyzer::analyze([['n' => 10, 'profile' => $p1], ['n' => 50, 'profile' => $p2]]);
        $this->assertSame(ScalingAnalyzer::ORDER_INCOMPLETE, $inc['totals']['sql']['order']);
        $this->assertSame(ScalingAnalyzer::ORDER_INCOMPLETE, $inc['totals']['peakMem']['order']);
    }

    public function testTrap4WorkerHeapRetentionDistinguishesFreedVsRetainedStringsAndLeakedObjects(): void
    {
        $ext = self::extPath();
        $outDir = $this->tmpDir().'/worker-ret';
        mkdir($outDir, 0700, true);

        $workerScript = $this->tmpDir().'/worker_ret.php';
        file_put_contents($workerScript, <<<'PHP'
<?php
$outDir = $argv[1];
final class ReportBuilder { public static function rows(): string { return str_repeat('r', 1024 * 1024); } }
final class EventBuffer { public function __construct(public string $id) {} }

$retainedStrings = [];
$retainedObjs = [];
for ($job = 1; $job <= 7; $job++) {
    $file = "{$outDir}/job-{$job}.ztp";
    zendtop_start("job-{$job}", $file);
    $payload = ReportBuilder::rows();
    if ($job <= 3) {
        // Temporary allocation immediately freed before job ends.
        unset($payload);
    } elseif ($job <= 6) {
        // Real heap + object retention across jobs.
        $retainedStrings[] = $payload;
        for ($k = 0; $k < 20; $k++) {
            $retainedObjs[] = new EventBuffer("ev-{$job}-{$k}");
        }
    } else {
        // Pure non-object string retention (0 object growth -> must NOT invent a class owner).
        $retainedStrings[] = $payload;
    }
    zendtop_stop();
}
PHP);

        [$rc, $out] = self::runShell([
            PHP_BINARY, '-n',
            '-d', 'extension='.$ext,
            '-d', 'zendtop.worker=1',
            $workerScript,
            $outDir,
        ]);
        $this->assertSame(0, $rc, $out);

        // Jobs 1-3: ReportBuilder::rows() has +1 MB selfNet, yet worker retained bytes ~0 -> ZERO RET diagnostic!
        for ($j = 1; $j <= 3; $j++) {
            $p = ProfileLoader::loadFile("{$outDir}/job-{$j}.ztp");
            $this->assertTrue(\is_int($p->workerRetainedBytes));
            $this->assertLessThan(8192, $p->workerRetainedBytes);
            $this->assertSame(0, $p->workerLiveObjectsDelta);
            $this->assertSame([], $p->workerGrownClasses);
            $retDiags = array_filter($p->diagnostics(), static fn (Diagnostic $d): bool => Diagnostic::KIND_RETENTION === $d->kind);
            $this->assertCount(0, $retDiags, "Freed job {$j} must not trigger retention finding");
        }

        // Jobs 4-6: proven +1 MB heap retention AND exact EventBuffer +20 live object growth!
        for ($j = 4; $j <= 6; $j++) {
            $p = ProfileLoader::loadFile("{$outDir}/job-{$j}.ztp");
            $this->assertGreaterThan(1_000_000, $p->workerRetainedBytes);
            $this->assertSame(20, $p->workerLiveObjectsDelta);
            $this->assertSame('EventBuffer', $p->workerGrownClasses[0]['class']);
            $this->assertSame(20, $p->workerGrownClasses[0]['delta']);
            $this->assertSame(($j - 3) * 20, $p->workerGrownClasses[0]['live']);

            $retDiags = array_values(array_filter($p->diagnostics(), static fn (Diagnostic $d): bool => Diagnostic::KIND_RETENTION === $d->kind));
            $this->assertCount(1, $retDiags);
            $this->assertStringContainsString('EventBuffer +20', $retDiags[0]->advice);

            $vm = HtmlFlamegraphExporter::buildViewModel($p);
            $this->assertGreaterThan(1_000_000, $vm['meta']['workerMemory']['retainedBytes']);
            $this->assertSame('EventBuffer', $vm['meta']['workerMemory']['grownClasses'][0]['class']);
        }

        // Job 7: pure string retention (no object growth) reports honestly without inventing a class owner.
        $p7 = ProfileLoader::loadFile("{$outDir}/job-7.ztp");
        $this->assertGreaterThan(1_000_000, $p7->workerRetainedBytes);
        $this->assertSame(0, $p7->workerLiveObjectsDelta);
        $this->assertSame([], $p7->workerGrownClasses);
        $ret7 = array_values(array_filter($p7->diagnostics(), static fn (Diagnostic $d): bool => Diagnostic::KIND_RETENTION === $d->kind));
        $this->assertCount(1, $ret7);
        $this->assertStringContainsString('no live object growth', $ret7[0]->advice);
    }

    public function testTrap5ProvablyRedundantDupSqlVsLegitimateWriteInterleavedReads(): void
    {
        $script = $this->tmpDir().'/dup_write_trap.php';
        file_put_contents($script, <<<'PHP'
<?php
$mode = $argv[1];
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE settings (k TEXT PRIMARY KEY, v TEXT)');
$pdo->exec("INSERT INTO settings VALUES ('currency', 'USD')");

function readCurrency(PDO $pdo): string {
    return (string) $pdo->query("SELECT v FROM settings WHERE k = 'currency'")->fetchColumn();
}

for ($i = 0; $i < 8; $i++) {
    readCurrency($pdo);
    if ('with_write' === $mode && 3 === $i) {
        $pdo->exec("UPDATE settings SET v = 'EUR' WHERE k = 'currency'");
    }
}
PHP);

        $noWriteOut = $this->tmpDir().'/dup-nowrite.ztp';
        $withWriteOut = $this->tmpDir().'/dup-write.ztp';
        [$rc1, $o1] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $noWriteOut, '--', PHP_BINARY, $script, 'no_write']);
        [$rc2, $o2] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $withWriteOut, '--', PHP_BINARY, $script, 'with_write']);
        $this->assertSame(0, $rc1, $o1);
        $this->assertSame(0, $rc2, $o2);

        $pNoWrite = ProfileLoader::loadFile($noWriteOut);
        $pWithWrite = ProfileLoader::loadFile($withWriteOut);

        $d1 = array_values(array_filter($pNoWrite->diagnostics(), static fn (Diagnostic $d): bool => Diagnostic::KIND_SQL_DUP === $d->kind));
        $d2 = array_values(array_filter($pWithWrite->diagnostics(), static fn (Diagnostic $d): bool => Diagnostic::KIND_SQL_DUP === $d->kind));

        $this->assertCount(1, $d1);
        $this->assertStringContainsString('0 writes in between', $d1[0]->metrics['Pattern']);
        $this->assertStringContainsString('avoids 7 redundant queries', $d1[0]->advice);

        $this->assertCount(1, $d2);
        $this->assertStringContainsString('writes occurred in between', $d2[0]->metrics['Pattern']);
        $this->assertStringNotContainsString('redundant queries', $d2[0]->advice);
    }

    public function testTrap6LoopParentAttributionAndWebFindingsViewModel(): void
    {
        $slowOut = $this->tmpDir().'/slow-loop.ztp';
        [$rc, $out] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $slowOut, '--', PHP_BINARY, self::rootDir().'/examples/demo_slow.php']);
        $this->assertSame(0, $rc, $out);

        $p = ProfileLoader::loadFile($slowOut);
        $n1 = array_values(array_filter($p->diagnostics(), static fn (Diagnostic $d): bool => Diagnostic::KIND_N_PLUS_ONE === $d->kind));
        $this->assertGreaterThan(0, \count($n1));
        $this->assertSame('OrderDashboardService::build (1x)', $n1[0]->metrics['Loop caller'] ?? '');
        $this->assertStringContainsString('OrderDashboardService::build (1x) called OrderItemRepository::findForOrder 300x', $n1[0]->advice);

        $vm = HtmlFlamegraphExporter::buildViewModel($p);
        $this->assertGreaterThan(0, \count($vm['diagnostics']));
        $this->assertTrue(\is_int($vm['diagnostics'][0]['nodeId']));
        $this->assertStringContainsString('OrderDashboardService::build', $vm['diagnostics'][0]['advice']);
    }

    public function testTrap7WorkerRetentionHandlesLargeContainersCyclicGcAndGcMaskedLeaks(): void
    {
        $outDir = $this->tmpDir().'/worker-hostile';
        mkdir($outDir, 0700, true);
        $script = $this->tmpDir().'/worker_hostile.php';
        file_put_contents($script, <<<'PHP'
<?php
// Simulate a booted Laravel/Symfony DI container with 320 distinct service classes alive before Job 1.
$container = [];
for ($i = 0; $i < 320; $i++) {
    eval("class HostileSvc_{$i} {}");
    $cls = "HostileSvc_{$i}";
    $container[] = new $cls();
}
eval('class LeakingOrder { public string $pad; public function __construct() { $this->pad = str_repeat("x", 8192); } }');

// Job 1: 30 LeakingOrder objects leaked AFTER 320 container classes exist (must NOT truncate or lose class name).
$leaked = [];
zendtop_start('job-320-classes');
for ($i = 0; $i < 30; $i++) {
    $leaked[] = new LeakingOrder();
}
zendtop_stop();

// Job 2: 50 temporary cyclic stdClass pairs unset immediately (uncollected GC roots, NOT proven static leak).
zendtop_start('job-cyclic-temp');
for ($i = 0; $i < 50; $i++) {
    $a = new stdClass();
    $b = new stdClass();
    $a->b = $b;
    $b->a = $a;
    $a->buf = str_repeat('c', 8192);
    unset($a, $b);
}
zendtop_stop();

// Job 3: GC frees prior cyclic garbage (-450KB) WHILE LeakingOrder genuinely leaks +35 objects (+286KB).
// Overall retained_bytes is negative, yet LeakingOrder MUST still trigger a [RET] finding.
$masked = [];
zendtop_start('job-gc-masked-leak');
gc_collect_cycles();
for ($i = 0; $i < 35; $i++) {
    $masked[] = new LeakingOrder();
}
zendtop_stop();
PHP);

        [$rc, , $err] = self::runShell([
            PHP_BINARY,
            '-d', 'extension="'.self::extPath().'"',
            '-d', 'zendtop.worker=1',
            '-d', 'zendtop.output_dir="'.$outDir.'"',
            '-d', 'zendtop.sample_rate=1',
            '-d', 'zendtop.min_wall_ms=0',
            $script,
        ]);
        $this->assertSame(0, $rc, $err);

        $files = glob($outDir.'/*.ztp') ?: [];
        sort($files);
        $this->assertCount(3, $files);

        $p1 = ProfileLoader::loadFile($files[0]);
        $this->assertFalse($p1->workerObjectsTruncated, '320 container classes must fit without truncation');
        $this->assertSame('LeakingOrder', $p1->workerGrownClasses[0]['class'] ?? '');
        $this->assertSame(30, $p1->workerGrownClasses[0]['delta'] ?? 0);
        $ret1 = array_values(array_filter($p1->diagnostics(false), static fn (Diagnostic $d): bool => Diagnostic::KIND_RETENTION === $d->kind));
        $this->assertCount(1, $ret1);
        $this->assertSame('LeakingOrder', $ret1[0]->title);

        $p2 = ProfileLoader::loadFile($files[1]);
        $ret2 = array_values(array_filter($p2->diagnostics(false), static fn (Diagnostic $d): bool => Diagnostic::KIND_RETENTION === $d->kind));
        $this->assertCount(1, $ret2);
        $this->assertStringContainsString('compare multiple jobs', $ret2[0]->advice);
        $this->assertStringNotContainsString('Check static properties', $ret2[0]->advice);

        $p3 = ProfileLoader::loadFile($files[2]);
        $this->assertLessThan(0, $p3->workerRetainedBytes ?? 0);
        $this->assertSame('LeakingOrder', $p3->workerGrownClasses[0]['class'] ?? '');
        $this->assertSame(35, $p3->workerGrownClasses[0]['delta'] ?? 0);
        $ret3 = array_values(array_filter($p3->diagnostics(false), static fn (Diagnostic $d): bool => Diagnostic::KIND_RETENTION === $d->kind));
        $this->assertCount(1, $ret3, 'GC freeing unrelated cycles must not mask +35 LeakingOrder growth');
        $this->assertStringContainsString('LeakingOrder +35', $ret3[0]->advice);
    }

    public function testTrap8ExactNodeJumpSafeSqlChecksBoundedNormalizerCacheAndHonestScaling(): void
    {
        // 1. Exact nodeId jump: shared vendor method with slow ReportController (node 3) vs N+1 OrderController (node 5).
        $sqls = [
            ['sql' => 'SELECT * FROM big_report', 'caller' => 'Illuminate\\Database\\Connection::select', 'file' => '/app/vendor/Connection.php', 'line' => 50, 'ns' => 20_000_000, 'start_ns' => 1000, 'alloc' => 1000, 'driver' => 'mysql', 'node' => 3, 'process' => 0],
        ];
        for ($i = 1; $i <= 6; $i++) {
            $sqls[] = ['sql' => "SELECT * FROM items WHERE order_id = {$i}", 'caller' => 'Illuminate\\Database\\Connection::select', 'file' => '/app/vendor/Connection.php', 'line' => 50, 'ns' => 1_000_000, 'start_ns' => 21_000_000 + $i * 1_000_000, 'alloc' => 1000, 'driver' => 'mysql', 'node' => 5, 'process' => 0];
        }
        $sharedProfile = ProfileLoader::fromJson(json_encode([
            'version' => 1,
            'meta' => ['php_version' => '8.4.0', 'script' => 'index.php', 'wall_ns' => 30_000_000, 'peak_mem_bytes' => 2_000_000, 'total_calls' => 10, 'total_sql' => 7, 'total_sql_ns' => 26_000_000],
            'funcs' => [
                ['id' => 0, 'name' => '{main}', 'file' => '/app/index.php', 'line' => 1, 'calls' => 1, 'self_ns' => 100_000, 'incl_ns' => 30_000_000],
                ['id' => 1, 'name' => 'App\\ReportController::show', 'file' => '/app/ReportController.php', 'line' => 10, 'calls' => 1, 'self_ns' => 100_000, 'incl_ns' => 20_100_000],
                ['id' => 2, 'name' => 'App\\OrderController::index', 'file' => '/app/OrderController.php', 'line' => 20, 'calls' => 1, 'self_ns' => 100_000, 'incl_ns' => 6_100_000],
                ['id' => 3, 'name' => 'Illuminate\\Database\\Connection::select', 'file' => '/app/vendor/Connection.php', 'line' => 50, 'calls' => 7, 'self_ns' => 26_000_000, 'incl_ns' => 26_000_000],
            ],
            'nodes' => [
                ['id' => 0, 'parent' => -1, 'func' => 0, 'calls' => 1, 'self_ns' => 100_000, 'incl_ns' => 30_000_000],
                ['id' => 1, 'parent' => 0, 'func' => 1, 'calls' => 1, 'self_ns' => 100_000, 'incl_ns' => 20_100_000],
                ['id' => 3, 'parent' => 1, 'func' => 3, 'calls' => 1, 'self_ns' => 20_000_000, 'incl_ns' => 20_000_000],
                ['id' => 4, 'parent' => 0, 'func' => 2, 'calls' => 1, 'self_ns' => 100_000, 'incl_ns' => 6_100_000],
                ['id' => 5, 'parent' => 4, 'func' => 3, 'calls' => 6, 'self_ns' => 6_000_000, 'incl_ns' => 6_000_000],
            ],
            'sql' => $sqls,
            'http' => [],
        ], \JSON_THROW_ON_ERROR));

        $vm = HtmlFlamegraphExporter::buildViewModel($sharedProfile);
        $this->assertSame('N+1', $vm['diagnostics'][0]['badge']);
        $this->assertSame(5, $vm['diagnostics'][0]['nodeId'], 'Must jump to OrderController SQL node 5, not ReportController node 3');
        $this->assertSame(4, $vm['diagnostics'][0]['appNodeId'], 'Must jump to OrderController app node 4');

        // 2. Safe SQL write/cacheability checks: Postgres write-CTE, nextval(), FOR UPDATE, and comment-prefixed reads.
        $mkSqlProfile = static function (array $queries): \ZendTop\Profile\Profile {
            $evs = [];
            foreach ($queries as $i => $sql) {
                $evs[] = ['sql' => $sql, 'caller' => 'App\\Svc::run', 'file' => '/app/Svc.php', 'line' => 10, 'ns' => 100_000, 'start_ns' => $i * 200_000, 'alloc' => 256, 'driver' => 'pgsql', 'node' => 1, 'process' => 0];
            }

            return ProfileLoader::fromJson(json_encode([
                'version' => 1,
                'meta' => ['php_version' => '8.4.0', 'script' => 'app.php', 'wall_ns' => 5_000_000, 'peak_mem_bytes' => 2_000_000, 'total_calls' => 4, 'total_sql' => \count($evs), 'total_sql_ns' => 600_000],
                'funcs' => [
                    ['id' => 0, 'name' => '{main}', 'file' => '/app/app.php', 'line' => 1, 'calls' => 1, 'self_ns' => 100_000, 'incl_ns' => 5_000_000],
                    ['id' => 1, 'name' => 'App\\Svc::run', 'file' => '/app/Svc.php', 'line' => 10, 'calls' => 1, 'self_ns' => 4_000_000, 'incl_ns' => 4_900_000],
                ],
                'nodes' => [
                    ['id' => 0, 'parent' => -1, 'func' => 0, 'calls' => 1, 'self_ns' => 100_000, 'incl_ns' => 5_000_000],
                    ['id' => 1, 'parent' => 0, 'func' => 1, 'calls' => 1, 'self_ns' => 4_000_000, 'incl_ns' => 4_900_000],
                ],
                'sql' => $evs,
                'http' => [],
            ], \JSON_THROW_ON_ERROR));
        };

        $dCte = $mkSqlProfile([
            'SELECT count(*) FROM jobs',
            'SELECT count(*) FROM jobs',
            'WITH d AS (DELETE FROM jobs WHERE id = 1 RETURNING id) SELECT id FROM d',
            'SELECT count(*) FROM jobs',
            'SELECT count(*) FROM jobs',
            'SELECT count(*) FROM jobs',
        ])->diagnostics(false)[0];
        $this->assertStringContainsString('writes occurred in between', $dCte->metrics['Pattern']);
        $this->assertStringNotContainsString('Caching', $dCte->advice);

        $dSeq = $mkSqlProfile(array_fill(0, 6, "SELECT nextval('order_seq')"))->diagnostics(false)[0];
        $this->assertStringContainsString('stateful or locking', $dSeq->metrics['Pattern']);
        $this->assertStringNotContainsString('Caching', $dSeq->advice);

        $dLock = $mkSqlProfile(array_fill(0, 6, 'SELECT id FROM queue LIMIT 1 FOR UPDATE SKIP LOCKED'))->diagnostics(false)[0];
        $this->assertStringContainsString('stateful or locking', $dLock->metrics['Pattern']);
        $this->assertStringNotContainsString('Caching', $dLock->advice);

        $dCmt = $mkSqlProfile([
            'SELECT * FROM settings',
            'SELECT * FROM settings',
            '/* route=/home */ SELECT id FROM users',
            'SELECT * FROM settings',
            'SELECT * FROM settings',
            'SELECT * FROM settings',
        ])->diagnostics(false)[0];
        $this->assertStringContainsString('0 writes in between', $dCmt->metrics['Pattern']);

        // Second-order SQL bypass hardening: multi-statement, backslash-quote, PRAGMA write, SELECT INTO, bare CURRENT_TIMESTAMP, backtick column `delete`.
        $dMulti = $mkSqlProfile([
            'SELECT * FROM settings', 'SELECT * FROM settings',
            'SELECT 1; DELETE FROM settings',
            'SELECT * FROM settings', 'SELECT * FROM settings', 'SELECT * FROM settings',
        ])->diagnostics(false)[0];
        $this->assertStringContainsString('writes occurred in between', $dMulti->metrics['Pattern']);

        $dBs = $mkSqlProfile([
            'SELECT * FROM settings', 'SELECT * FROM settings',
            "SELECT 'C:\\'; DELETE FROM settings WHERE a = 'x'",
            'SELECT * FROM settings', 'SELECT * FROM settings', 'SELECT * FROM settings',
        ])->diagnostics(false)[0];
        $this->assertStringContainsString('writes occurred in between', $dBs->metrics['Pattern']);

        $dPragma = $mkSqlProfile([
            'SELECT * FROM settings', 'SELECT * FROM settings',
            'PRAGMA foreign_keys = OFF',
            'SELECT * FROM settings', 'SELECT * FROM settings', 'SELECT * FROM settings',
        ])->diagnostics(false)[0];
        $this->assertStringContainsString('writes occurred in between', $dPragma->metrics['Pattern']);

        $dInto = $mkSqlProfile([
            'SELECT * FROM settings', 'SELECT * FROM settings',
            'SELECT * INTO backup_settings FROM settings',
            'SELECT * FROM settings', 'SELECT * FROM settings', 'SELECT * FROM settings',
        ])->diagnostics(false)[0];
        $this->assertStringContainsString('writes occurred in between', $dInto->metrics['Pattern']);

        $dBacktick = $mkSqlProfile([
            'SELECT * FROM settings', 'SELECT * FROM settings',
            'WITH c AS (SELECT `delete` FROM t) SELECT * FROM c',
            'SELECT * FROM settings', 'SELECT * FROM settings', 'SELECT * FROM settings',
        ])->diagnostics(false)[0];
        $this->assertStringContainsString('0 writes in between', $dBacktick->metrics['Pattern']);

        $dTs = $mkSqlProfile(array_fill(0, 6, 'SELECT CURRENT_TIMESTAMP'))->diagnostics(false)[0];
        $this->assertStringContainsString('stateful or locking', $dTs->metrics['Pattern']);
        $this->assertStringNotContainsString('Caching', $dTs->advice);

        // 3. QueryNormalizer static cache must NOT pin megabytes of raw SQL literals in RAM.
        $memBefore = memory_get_usage(false);
        for ($i = 0; $i < 1000; $i++) {
            \ZendTop\Sql\QueryNormalizer::normalize("INSERT INTO logs (id, body) VALUES ({$i}, '".str_repeat('Z', 30_000)."')", 'mysql');
        }
        $memAfter = memory_get_usage(false);
        $this->assertLessThan(2_000_000, $memAfter - $memBefore, 'Static SQL normalization cache must stay tiny and never retain raw SQL payloads');

        // 4. ScalingAnalyzer distinguishes > O(N^2) from O(N^2) and suppresses wild linear projections on rising slopes.
        $cubic = ScalingAnalyzer::classifySeries([10, 20, 40], [1000, 8000, 64000], 'count', 20);
        $this->assertSame(ScalingAnalyzer::ORDER_SUPERQUADRATIC, $cubic['order']);

        $smallQuad = ScalingAnalyzer::classifySeries([10, 50, 200], [51, 275, 1400], 'count', 20);
        $this->assertSame(ScalingAnalyzer::ORDER_GROWING, $smallQuad['order']);
        $this->assertNull($smallQuad['projectedValue'], 'Must not extrapolate a linear projection when marginal rate is rising');
    }

    public function testTrap9WorkerLeakProofDistinguishesWarmupCyclicGcAndRealLeaksAcrossJobs(): void
    {
        $runWorker = function (string $name, string $mode): array {
            $dir = $this->tmpDir().'/leaks-'.$name;
            mkdir($dir, 0700, true);
            $script = $this->tmpDir().'/worker_'.$name.'.php';
            file_put_contents($script, <<<'PHP'
<?php
$mode = $argv[1] ?? 'warmup';
final class RealLeakingOrder {
    public string $pad;
    public function __construct() { $this->pad = str_repeat('O', 4096); }
}
final class OrderRegistry {
    /** @var list<RealLeakingOrder> */
    public static array $items = [];
    public static function record(RealLeakingOrder $o): void { self::$items[] = $o; }
}
$warmup = [];
$stringLeak = [];

for ($job = 1; $job <= 10; $job++) {
    zendtop_start("job-{$job}");
    if ($mode === 'warmup') {
        if ($job === 1) {
            for ($i = 0; $i < 40; $i++) {
                $warmup[] = str_repeat('W', 16384);
            }
        } else {
            $tmp = str_repeat('t', 32768);
            unset($tmp);
        }
    } elseif ($mode === 'cyclic_gc') {
        for ($i = 0; $i < 40; $i++) {
            $a = new stdClass();
            $b = new stdClass();
            $a->b = $b;
            $b->a = $a;
            $a->pad = str_repeat('c', 4096);
            unset($a, $b);
        }
        if ($job === 5 || $job === 10) {
            gc_collect_cycles();
        }
    } elseif ($mode === 'post_gc_same_job_cycles') {
        if ($job === 4) {
            gc_collect_cycles();
            for ($i = 0; $i < 40; $i++) {
                $a = new stdClass();
                $b = new stdClass();
                $a->b = $b;
                $b->a = $a;
                $a->pad = str_repeat('p', 4096);
                unset($a, $b);
            }
        }
    } elseif ($mode === 'real_obj_leak') {
        // Real pattern: local variable passed to static registry then leaves scope (refcount 2 -> 1).
        for ($i = 0; $i < 25; $i++) {
            $item = new RealLeakingOrder();
            OrderRegistry::record($item);
            unset($item);
        }
        if ($job === 5 || $job === 10) {
            gc_collect_cycles();
        }
    } elseif ($mode === 'real_string_leak') {
        $stringLeak[] = str_repeat('S', 262144);
        if ($job === 5 || $job === 10) {
            gc_collect_cycles();
        }
    }
    zendtop_stop();
}
PHP);

            [$rc, , $err] = self::runShell([
                PHP_BINARY,
                '-d', 'extension="'.self::extPath().'"',
                '-d', 'zendtop.worker=1',
                '-d', 'zendtop.output_dir="'.$dir.'"',
                '-d', 'zendtop.sample_rate=1',
                '-d', 'zendtop.min_wall_ms=0',
                $script,
                $mode,
            ]);
            $this->assertSame(0, $rc, $err);

            [$lrc, $lout, $lerr] = self::runShell([
                PHP_BINARY, self::binPath(), 'leaks', $dir, '--json', '--fail-on-leak',
            ]);

            return [$lrc, json_decode($lout, true, 512, \JSON_THROW_ON_ERROR), $lerr];
        };

        // 1. Job #1 warmup only -> PASS (exit 0, warmup_only)
        [$rcW, $repW] = $runWorker('warmup', 'warmup');
        $this->assertSame(0, $rcW);
        $this->assertSame(\ZendTop\Profile\WorkerLeakAnalyzer::VERDICT_WARMUP_ONLY, $repW['workers'][0]['verdict']);
        $this->assertFalse($repW['hasProvenLeak']);

        // 2. Temporary cyclic garbage cleared by PHP GC -> PASS (exit 0, gc_collected)
        [$rcC, $repC] = $runWorker('cyclic', 'cyclic_gc');
        $this->assertSame(0, $rcC);
        $this->assertSame(\ZendTop\Profile\WorkerLeakAnalyzer::VERDICT_GC_COLLECTED, $repC['workers'][0]['verdict']);
        $this->assertFalse($repC['hasProvenLeak']);

        // 3. Same-job post-GC cycles -> MUST NOT falsely claim proven_leak
        [$rcP, $repP] = $runWorker('postgc', 'post_gc_same_job_cycles');
        $this->assertSame(0, $rcP);
        $this->assertNotSame(\ZendTop\Profile\WorkerLeakAnalyzer::VERDICT_PROVEN_LEAK, $repP['workers'][0]['verdict']);

        // 4. Real static-array object leak (local var -> static registry, survives GC) -> FAIL (exit 1, proven_leak)
        [$rcO, $repO] = $runWorker('objleak', 'real_obj_leak');
        $this->assertSame(1, $rcO);
        $this->assertSame(\ZendTop\Profile\WorkerLeakAnalyzer::VERDICT_PROVEN_LEAK, $repO['workers'][0]['verdict']);
        $this->assertSame('RealLeakingOrder', $repO['workers'][0]['leakingClasses'][0]['class'] ?? '');
        $this->assertGreaterThan(100, $repO['workers'][0]['leakingClasses'][0]['growth'] ?? 0);

        // 5. Real string/array leak (zero object growth, survives GC) -> FAIL (exit 1, proven_leak)
        [$rcS, $repS] = $runWorker('strleak', 'real_string_leak');
        $this->assertSame(1, $rcS);
        $this->assertSame(\ZendTop\Profile\WorkerLeakAnalyzer::VERDICT_PROVEN_LEAK, $repS['workers'][0]['verdict']);
        $this->assertGreaterThan(1_000_000, $repS['workers'][0]['netBytes']);
    }

    /**
     * Trap 10: Signal-free vm_interrupt line-level sampler and sample-only production mode
     * pinpoint exact hot lines inside a single function, propagate across php -n and multi-process
     * merges, stay safe across pcntl_fork/pcntl_async_signals and worker start/stop/discard,
     * redact full paths in HTML exports, and highlight hot lines in TUI Overview.
     */
    public function testTrap10LineSamplerAndSampleOnlyProductionMode(): void
    {
        $ext = self::extPath();
        $workDir = $this->tmpDir().'/trap10';
        mkdir($workDir, 0700, true);

        $giantScript = $workDir.'/giant_fn.php';
        file_put_contents($giantScript, <<<'PHP'
<?php
declare(strict_types=1);

function singleGiantFunction(int $iters): int
{
    $acc = 0;
    for ($i = 0; $i < 1000; $i++) {
        $acc += ($i * 3) & 0xFF;
    }

    $seed = 'zendtop-line-pinpoint-test';
    for ($i = 0; $i < $iters; $i++) {
        $h = hash('sha256', $seed.$i);
        $clean = preg_replace('/[a-f]+/', 'X', $h);
        $acc += strlen((string) $clean);
    }

    for ($i = 0; $i < 2000; $i++) {
        $acc += $i & 7;
    }

    return $acc;
}

echo singleGiantFunction(45000), "\n";
PHP);

        // 1. --lines (observer + 1ms line sampling) pinpoints lines 12-15 inside singleGiantFunction.
        $outLines = $workDir.'/lines.ztp';
        [$rc1, $stdout1, $stderr1] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--lines', '--sample-ms=1', '--summary', '-o', $outLines, '--', PHP_BINARY, $giantScript,
        ]);
        $this->assertSame(0, $rc1, $stderr1.$stdout1);
        $this->assertStringContainsString('[LINE]', $stdout1);
        $pLines = ProfileLoader::loadFile($outLines);
        $this->assertSame(1, $pLines->sampleIntervalMs);
        $this->assertFalse($pLines->sampleOnly);
        $this->assertGreaterThan(0, $pLines->sampleCount);
        $this->assertGreaterThan(0, \count($pLines->lineSamples));
        $topLine = $pLines->lineSamples[0];
        $this->assertTrue($topLine['line'] >= 12 && $topLine['line'] <= 16, 'Expected hot line in 12..16, got '.$topLine['line']);
        $this->assertSame('singleGiantFunction', $topLine['func']);

        // 2. --sample-only skips observer hooks, builds sampled call tree + hot lines, and suppresses Internals: default.
        $outSo = $workDir.'/sample_only.ztp';
        [$rc2, $stdout2, $stderr2] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--sample-only', '--sample-ms=1', '--summary', '-o', $outSo, '--', PHP_BINARY, $giantScript,
        ]);
        $this->assertSame(0, $rc2, $stderr2.$stdout2);
        $this->assertStringContainsString('Sample-only: 1ms', $stdout2);
        $this->assertStringNotContainsString('Internals: default', $stdout2);
        $pSo = ProfileLoader::loadFile($outSo);
        $this->assertTrue($pSo->sampleOnly);
        $this->assertGreaterThan(0, $pSo->sampleCount);
        $this->assertGreaterThan(0, \count($pSo->lineSamples));
        $this->assertGreaterThan(0, \count($pSo->funcs));

        // 3. HTML export includes lineSamples & sampling metadata while redacting full local paths.
        $vm = HtmlFlamegraphExporter::buildViewModel($pSo);
        $this->assertTrue($vm['meta']['sampling']['sampleOnly'] ?? false);
        $this->assertGreaterThan(0, \count($vm['lineSamples']));
        $html = HtmlFlamegraphExporter::export($pSo);
        $this->assertStringNotContainsString($workDir, $html);
        $this->assertStringContainsString('giant_fn.php:', $html);

        // 3b. Honest guards: check, scale, and diff must NEVER falsely pass I/O budgets on sample-only captures.
        $chkIo = \ZendTop\Profile\ProfileChecker::evaluate($pSo, ['no_n1' => true, 'max_sql' => 10, 'max_wall_ns' => 5_000_000_000]);
        $this->assertFalse($chkIo['passed']);
        $this->assertSame('incomplete', $chkIo['checks'][0]['actual']);
        $this->assertSame('incomplete', $chkIo['checks'][1]['actual']);
        $this->assertTrue($chkIo['checks'][2]['passed']);
        $chkWallOnly = \ZendTop\Profile\ProfileChecker::evaluate($pSo, ['max_wall_ns' => 5_000_000_000]);
        $this->assertTrue($chkWallOnly['passed']);

        $scaleSo = ScalingAnalyzer::analyze([['n' => 10, 'profile' => $pSo], ['n' => 50, 'profile' => $pSo]]);
        $this->assertSame(ScalingAnalyzer::ORDER_INCOMPLETE, $scaleSo['totals']['sql']['order']);
        $this->assertSame(ScalingAnalyzer::ORDER_INCOMPLETE, $scaleSo['totals']['calls']['order']);

        $diffMixed = \ZendTop\Profile\ProfileDiff::compare($pLines, $pSo);
        $this->assertTrue(null !== $diffMixed->tracingNote && str_contains($diffMixed->tracingNote, 'sample-only'));
        $this->assertSame([], $diffMixed->workChanges);

        // 4. TUI Overview renders cleanly and highlights the hot sampled line on both Finding & Function views.
        $state = new \ZendTop\Tui\AppState($pLines);
        $plainFrame = \ZendTop\Tui\Ansi::strip(\ZendTop\Tui\DashboardRenderer::renderFrame($state, 96, 28, true));
        $this->assertStringContainsString('sampled 1ms', $plainFrame);
        $this->assertStringContainsString('hot (', $plainFrame);
        $state->overviewCursor = \count($pLines->diagnostics());
        $funcFrame = \ZendTop\Tui\Ansi::strip(\ZendTop\Tui\DashboardRenderer::renderFrame($state, 96, 28, true));
        $this->assertStringContainsString('Source', $funcFrame);
        $this->assertStringContainsString('hot (', $funcFrame);

        // 5. php -n propagates --lines properly (does not silently disable sampling via has_ini_scope).
        $outNoIni = $workDir.'/no_ini.ztp';
        [$rc3, $stdout3, $stderr3] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--lines', '--sample-ms=1', '--summary', '-o', $outNoIni, '--', PHP_BINARY, '-n', $giantScript,
        ]);
        $this->assertSame(0, $rc3, $stderr3.$stdout3);
        $pNoIni = ProfileLoader::loadFile($outNoIni);
        $this->assertGreaterThan(0, $pNoIni->sampleCount);

        // 6. Multi-process merge preserves meta.sampling and merges line_samples across parent + child.
        $childScript = $workDir.'/mp_child.php';
        file_put_contents($childScript, <<<'PHP'
<?php
$acc = 0;
for ($i = 0; $i < 25000; $i++) {
    $acc += strlen(hash('sha256', "child-$i"));
}
echo $acc, "\n";
PHP);
        $parentScript = $workDir.'/mp_parent.php';
        file_put_contents($parentScript, <<<'PHP'
<?php
$acc = 0;
for ($i = 0; $i < 25000; $i++) {
    $acc += strlen(hash('sha256', "parent-$i"));
}
passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/mp_child.php'));
echo $acc, "\n";
PHP);
        $outMp = $workDir.'/merged_mp.ztp';
        [$rc4, $stdout4, $stderr4] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--lines', '--sample-ms=1', '--summary', '-o', $outMp, '--', PHP_BINARY, $parentScript,
        ]);
        $this->assertSame(0, $rc4, $stderr4.$stdout4);
        $pMp = ProfileLoader::loadFile($outMp);
        $this->assertSame(2, $pMp->processes);
        $this->assertSame(1, $pMp->sampleIntervalMs);
        $this->assertGreaterThan(0, $pMp->sampleCount);
        $this->assertGreaterThan(0, \count($pMp->lineSamples));

        // 7. Worker mode with sample_only=1 handles start/stop/discard cleanly with zero heap retention.
        $workerDir = $workDir.'/worker_so';
        mkdir($workerDir, 0700, true);
        $workerScript = $workDir.'/worker_so.php';
        file_put_contents($workerScript, <<<'PHP'
<?php
$dir = $argv[1];
for ($j = 1; $j <= 4; $j++) {
    zendtop_start("job-$j", "$dir/job-$j.ztp");
    $acc = 0;
    for ($i = 0; $i < 25000; $i++) {
        $acc += strlen(hash('sha256', "$j-$i"));
    }
    if (2 === $j) {
        zendtop_discard();
    } else {
        zendtop_stop();
    }
}
PHP);
        [$rc5, , $stderr5] = self::runShell([
            PHP_BINARY,
            '-d', 'extension='.$ext,
            '-d', 'zendtop.worker=1',
            '-d', 'zendtop.sample_only=1',
            '-d', 'zendtop.sample_interval_ms=1',
            $workerScript,
            $workerDir,
        ]);
        $this->assertSame(0, $rc5, $stderr5);
        $this->assertFalse(file_exists($workerDir.'/job-2.ztp'));
        foreach ([1, 3, 4] as $j) {
            $pj = ProfileLoader::loadFile("{$workerDir}/job-{$j}.ztp");
            $this->assertTrue($pj->sampleOnly);
            $this->assertGreaterThan(0, $pj->sampleCount);
            $this->assertLessThan(8192, $pj->workerRetainedBytes ?? 0);
        }

        // 8. pcntl_fork() safety + pcntl_async_signals chaining (POSIX only when ext-pcntl is present).
        if (\function_exists('pcntl_fork') && \function_exists('pcntl_waitpid')) {
            $forkDir = $workDir.'/fork_out';
            mkdir($forkDir, 0700, true);
            $forkScript = $workDir.'/fork_safe.php';
            file_put_contents($forkScript, <<<'PHP'
<?php
$acc = 0;
for ($i = 0; $i < 15000; $i++) {
    $acc += strlen(hash('sha256', "p$i"));
}
$pid = pcntl_fork();
if ($pid === 0) {
    for ($i = 0; $i < 15000; $i++) {
        $acc += strlen(hash('sha256', "c$i"));
    }
    exit(0);
}
pcntl_waitpid($pid, $status);
echo "ok\n";
PHP);
            [$rc6, $stdout6, $stderr6] = self::runShell([
                PHP_BINARY,
                '-d', 'extension="'.$ext.'"',
                '-d', 'zendtop.output_dir="'.$forkDir.'"',
                '-d', 'zendtop.sample_interval_ms=1',
                $forkScript,
            ]);
            $this->assertSame(0, $rc6, $stderr6);
            $this->assertStringContainsString('ok', $stdout6);
        }
    }

    /**
     * Trap 11: Full-in automatic SQL EXPLAIN query plan analysis catches correlated subqueries,
     * subquery scans, unindexed full table scans, and non-sargable filters out of the box (zero flags),
     * verifies before/after index diffs and --no-full-scans CI gates (including honest incomplete guards),
     * stays invisible to PDO subclasses, blocks unsafe write CTEs/multi-statements, preserves SQLite3 state,
     * remaps plans across multi-process merges, and tracks pre-prepared statements in worker mode.
     */
    public function testTrap11AutomaticSqlQueryPlanAnalysisAndSafetyInvariants(): void
    {
        if (!\extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('pdo_sqlite required');
        }

        $ext = self::extPath();
        $workDir = $this->tmpDir().'/trap11';
        mkdir($workDir, 0700, true);

        // 1. Slow script: correlated subquery scanning inner table + LOWER(email) defeating index + subclassed PDO + hostile SQL safety.
        $slowScript = $workDir.'/subquery_slow.php';
        file_put_contents($slowScript, <<<'PHP'
<?php
declare(strict_types=1);

class CountingPdo extends PDO {
    public int $queryCalls = 0;
    public int $prepareCalls = 0;
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false {
        $this->queryCalls++;
        return $fetchMode === null ? parent::query($query) : parent::query($query, $fetchMode, ...$fetchModeArgs);
    }
    public function prepare(string $query, array $options = []): PDOStatement|false {
        $this->prepareCalls++;
        return parent::prepare($query, $options);
    }
}

$errHits = 0;
set_error_handler(static function () use (&$errHits): bool {
    $errHits++;
    return false;
});

$pdo = new CountingPdo('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, email TEXT, total INT)');
$pdo->exec('CREATE INDEX idx_orders_email ON orders (email)');
$pdo->exec('CREATE TABLE order_items (id INTEGER PRIMARY KEY, order_id INT, qty INT)');
$pdo->exec('CREATE TABLE audit (id INTEGER PRIMARY KEY, note TEXT)');
$pdo->exec("INSERT INTO audit (note) VALUES ('keep-1'), ('keep-2'), ('del-me')");

$insO = $pdo->prepare('INSERT INTO orders (email, total) VALUES (?, ?)');
$insI = $pdo->prepare('INSERT INTO order_items (order_id, qty) VALUES (?, ?)');
for ($i = 1; $i <= 40; $i++) {
    $insO->execute(["u{$i}@supersecret.test", $i * 10]);
    for ($j = 1; $j <= 3; $j++) {
        $insI->execute([$i, $j]);
    }
}

// Reset counters after setup
$pdo->queryCalls = 0;
$pdo->prepareCalls = 0;

// (a) Correlated scalar subquery scanning unindexed order_items
$rows = $pdo->query(
    'SELECT o.id, (SELECT SUM(i.qty) FROM order_items i WHERE i.order_id = o.id) AS qty_sum FROM orders o WHERE o.total > 50'
)->fetchAll();

// (b) Non-sargable LOWER(email) defeating idx_orders_email via bindParam late assignment
$st = $pdo->prepare('SELECT id FROM orders WHERE LOWER(email) = :em');
$em = null;
$st->bindParam(':em', $em, PDO::PARAM_STR);
$em = 'u5@supersecret.test';
$st->execute();
$emRows = $st->fetchAll();

// (c) Hostile SQL safety: write CTE + EXPLAIN must never double-execute or recurse
$pdo->exec("DELETE FROM audit WHERE note = 'del-me'");
$remaining = (int) $pdo->query('SELECT COUNT(*) FROM audit')->fetchColumn();
$pdo->query('EXPLAIN QUERY PLAN SELECT id FROM orders WHERE id = 1')->fetchAll();

echo json_encode([
    'rows' => count($rows),
    'emRows' => count($emRows),
    'remaining' => $remaining,
    'queryCalls' => $pdo->queryCalls,
    'prepareCalls' => $pdo->prepareCalls,
    'errHits' => $errHits,
]), "\n";
PHP);

        $beforeZtp = $workDir.'/before.ztp';
        [$rcBefore, $outBefore, $errBefore] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $beforeZtp, '--', PHP_BINARY, $slowScript,
        ], ['ZENDTOP_REDACT_SQL' => '1']);
        $this->assertSame(0, $rcBefore, $errBefore.$outBefore);

        // Verify user app invariants: subclass saw exact calls (3 user queries, 1 user prepare), 0 error handler hits!
        $firstLine = strtok($outBefore, "\n");
        $appOut = json_decode((string) $firstLine, true, 16, \JSON_THROW_ON_ERROR);
        $this->assertGreaterThan(30, $appOut['rows']);
        $this->assertSame(1, $appOut['emRows']);
        $this->assertSame(2, $appOut['remaining']);
        $this->assertSame(3, $appOut['queryCalls'], 'EXPLAIN must never invoke overridden PDO::query()');
        $this->assertSame(1, $appOut['prepareCalls'], 'EXPLAIN must never invoke overridden PDO::prepare()');
        $this->assertSame(0, $appOut['errHits']);

        // Verify full-in default summary output & Profile model
        $this->assertStringContainsString('[SUBQ]', $outBefore);
        $this->assertStringContainsString('SQL plans:', $outBefore);
        $this->assertStringContainsString('correlated subquery scanning', $outBefore);

        $rawBefore = (string) file_get_contents($beforeZtp);
        $this->assertStringNotContainsString('supersecret.test', $rawBefore);

        $pBefore = ProfileLoader::loadFile($beforeZtp);
        $this->assertGreaterThanOrEqual(2, \count($pBefore->sqlPlans));
        $this->assertGreaterThanOrEqual(2, $pBefore->sqlPlanIssueCount());
        $this->assertGreaterThanOrEqual(2, $pBefore->sqlFullScanCount());

        // Verify TUI Overview + SQL Tab render the Query Plan cleanly
        $state = new \ZendTop\Tui\AppState($pBefore);
        $ovFrame = \ZendTop\Tui\Ansi::strip(\ZendTop\Tui\DashboardRenderer::renderFrame($state, 108, 30, true));
        $this->assertStringContainsString('SUBQ', $ovFrame);
        $subqIndex = null;
        foreach ($pBefore->sqlGroups() as $idx => $sg) {
            if (null !== $sg->plan && $sg->plan->hasCorrelatedSubquery) {
                $subqIndex = $idx;
                break;
            }
        }
        $this->assertNotNull($subqIndex, 'Expected correlated subquery group in SQL tab');
        $state->tab = \ZendTop\Tui\AppState::TAB_SQL;
        $state->sqlCursor = $subqIndex;
        $sqlFrame = \ZendTop\Tui\Ansi::strip(\ZendTop\Tui\DashboardRenderer::renderFrame($state, 108, 30, true));
        $this->assertStringContainsString('Query Plan', $sqlFrame);
        $this->assertStringContainsString('CORRELATED SCALAR SUBQUERY', $sqlFrame);

        // Verify HTML export includes structured plan data & zero PII
        $vm = HtmlFlamegraphExporter::buildViewModel($pBefore);
        $this->assertGreaterThanOrEqual(2, $vm['meta']['sqlPlanIssues'] ?? 0);
        $hasPlanInSql = false;
        foreach ($vm['sql'] as $sg) {
            if (!empty($sg['plan']['actionable']) && 'SUBQ' === ($sg['plan']['badge'] ?? '')) {
                $hasPlanInSql = true;
                break;
            }
        }
        $this->assertTrue($hasPlanInSql, 'Expected SUBQ plan in HTML view model');
        $html = HtmlFlamegraphExporter::export($pBefore);
        $this->assertStringNotContainsString('supersecret.test', $html);
        $this->assertStringContainsString('correlated subquery scanning', $html);

        // 2. Fixed script: indexed JOIN + direct indexed email lookup -> 0 plan issues!
        $fastScript = $workDir.'/subquery_fast.php';
        file_put_contents($fastScript, <<<'PHP'
<?php
declare(strict_types=1);
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, email TEXT, total INT)');
$pdo->exec('CREATE INDEX idx_orders_email ON orders (email)');
$pdo->exec('CREATE INDEX idx_orders_total ON orders (total)');
$pdo->exec('CREATE TABLE order_items (id INTEGER PRIMARY KEY, order_id INT, qty INT)');
$pdo->exec('CREATE INDEX idx_items_order ON order_items (order_id)');
$insO = $pdo->prepare('INSERT INTO orders (email, total) VALUES (?, ?)');
$insI = $pdo->prepare('INSERT INTO order_items (order_id, qty) VALUES (?, ?)');
for ($i = 1; $i <= 40; $i++) {
    $insO->execute(["u{$i}@example.test", $i * 10]);
    for ($j = 1; $j <= 3; $j++) {
        $insI->execute([$i, $j]);
    }
}
$rows = $pdo->query(
    'SELECT o.id, SUM(i.qty) AS qty_sum FROM orders o JOIN order_items i ON i.order_id = o.id WHERE o.id BETWEEN 6 AND 40 GROUP BY o.id'
)->fetchAll();
$st = $pdo->prepare('SELECT id FROM orders WHERE email = ?');
$st->execute(['u5@example.test']);
$emRows = $st->fetchAll();
echo count($rows), ':', count($emRows), "\n";
PHP);

        $afterZtp = $workDir.'/after.ztp';
        [$rcAfter, $outAfter, $errAfter] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $afterZtp, '--', PHP_BINARY, $fastScript,
        ]);
        $this->assertSame(0, $rcAfter, $errAfter.$outAfter);
        $pAfter = ProfileLoader::loadFile($afterZtp);
        $this->assertGreaterThanOrEqual(2, \count($pAfter->sqlPlans));
        $this->assertSame(0, $pAfter->sqlPlanIssueCount());

        // Check CI gate: --no-full-scans fails on before.ztp, passes on after.ztp
        [$rcChkFail, $outChkFail] = self::runShell([PHP_BINARY, self::binPath(), 'check', $beforeZtp, '--no-full-scans']);
        $this->assertSame(1, $rcChkFail, $outChkFail);
        $this->assertStringContainsString('[FAIL] SQL full scans', $outChkFail);

        [$rcChkPass, $outChkPass] = self::runShell([PHP_BINARY, self::binPath(), 'check', $afterZtp, '--no-full-scans']);
        $this->assertSame(0, $rcChkPass, $outChkPass);
        $this->assertStringContainsString('[PASS] SQL full scans', $outChkPass);

        // Zero-flag zendtop.json with "no_full_scans": true
        $cfgDir = $workDir.'/cfg_proj';
        mkdir($cfgDir, 0700, true);
        file_put_contents($cfgDir.'/zendtop.json', json_encode(['check' => ['no_full_scans' => true]], \JSON_THROW_ON_ERROR));
        $prevCwd = getcwd();
        try {
            chdir($cfgDir);
            [$rcCfgFail, $outCfgFail] = self::runShell([PHP_BINARY, self::binPath(), 'check', $beforeZtp]);
            $this->assertSame(1, $rcCfgFail, $outCfgFail);
            $this->assertStringContainsString('[FAIL] SQL full scans', $outCfgFail);
            [$rcCfgPass, $outCfgPass] = self::runShell([PHP_BINARY, self::binPath(), 'check', $afterZtp]);
            $this->assertSame(0, $rcCfgPass, $outCfgPass);
            $this->assertStringContainsString('[PASS] SQL full scans', $outCfgPass);
        } finally {
            if (false !== $prevCwd) {
                chdir($prevCwd);
            }
        }

        // Diff markdown shows SQL Plan Issues drop
        [$rcDiff, $outDiff] = self::runShell([PHP_BINARY, self::binPath(), 'diff', '--markdown', $beforeZtp, $afterZtp]);
        $this->assertSame(0, $rcDiff, $outDiff);
        $this->assertStringContainsString('| SQL Plan Issues |', $outDiff);

        // 3. --no-explain and ZENDTOP_EXPLAIN=0 disable plans, and --no-full-scans fails honestly as incomplete!
        $noExpZtp = $workDir.'/no_explain.ztp';
        [$rcNoExp, $outNoExp, $errNoExp] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--no-explain', '--summary', '-o', $noExpZtp, '--', PHP_BINARY, $fastScript,
        ]);
        $this->assertSame(0, $rcNoExp, $errNoExp.$outNoExp);
        $pNoExp = ProfileLoader::loadFile($noExpZtp);
        $this->assertSame([], $pNoExp->sqlPlans);

        $envOffZtp = $workDir.'/env_off.ztp';
        [$rcEnvOff, , $errEnvOff] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $envOffZtp, '--', PHP_BINARY, $fastScript,
        ], ['ZENDTOP_EXPLAIN' => '0']);
        $this->assertSame(0, $rcEnvOff, $errEnvOff);
        $this->assertSame([], ProfileLoader::loadFile($envOffZtp)->sqlPlans);

        [$rcInc, $outInc] = self::runShell([PHP_BINARY, self::binPath(), 'check', $noExpZtp, '--no-full-scans']);
        $this->assertSame(1, $rcInc, $outInc);
        $this->assertStringContainsString('incomplete', $outInc);

        // 4. SQLite3 native extension + php -n propagation
        if (\extension_loaded('sqlite3')) {
            $sq3Script = $workDir.'/sq3.php';
            file_put_contents($sq3Script, <<<'PHP'
<?php
$db = new SQLite3(':memory:');
$db->exec('CREATE TABLE t (id INTEGER PRIMARY KEY, k INT)');
$db->exec('INSERT INTO t (k) VALUES (1), (2), (3)');
$lid = $db->lastInsertRowID();
$chg = $db->changes();
$st = $db->prepare('SELECT id FROM t WHERE k = :k');
$st->bindValue(':k', 2, SQLITE3_INTEGER);
$r = $st->execute();
$cnt = 0; while ($r->fetchArray()) $cnt++;
$r->finalize(); $st->close();
echo ($cnt === 1 && $db->lastInsertRowID() === $lid && $db->changes() === $chg && $db->lastErrorCode() === 0) ? "SQ3_OK\n" : "SQ3_FAIL\n";
PHP);
            $sq3Ztp = $workDir.'/sq3.ztp';
            [$rcSq3, $outSq3, $errSq3] = self::runShell([
                PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $sq3Ztp, '--', PHP_BINARY, $sq3Script,
            ]);
            $this->assertSame(0, $rcSq3, $errSq3.$outSq3);
            $this->assertStringContainsString('SQ3_OK', $outSq3);
            $pSq3 = ProfileLoader::loadFile($sq3Ztp);
            $this->assertCount(1, $pSq3->sqlPlans);
            $this->assertSame(1, $pSq3->sqlFullScanCount());
        }

        // 5. Multi-process merge remaps plan IDs cleanly without cross-process collision
        $mpChild = $workDir.'/mp_sql_child.php';
        file_put_contents($mpChild, <<<'PHP'
<?php
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE child_tbl (id INTEGER PRIMARY KEY, code TEXT)');
$pdo->exec("INSERT INTO child_tbl (code) VALUES ('a'), ('b')");
$pdo->query("SELECT id FROM child_tbl WHERE code = 'a'")->fetchAll();
PHP);
        $mpParent = $workDir.'/mp_sql_parent.php';
        file_put_contents($mpParent, <<<'PHP'
<?php
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE parent_tbl (id INTEGER PRIMARY KEY, tag TEXT)');
$pdo->exec("INSERT INTO parent_tbl (tag) VALUES ('x'), ('y')");
$pdo->query("SELECT id FROM parent_tbl WHERE tag = 'x'")->fetchAll();
passthru(escapeshellarg(PHP_BINARY).' '.escapeshellarg(__DIR__.'/mp_sql_child.php'));
PHP);
        $mpZtp = $workDir.'/mp_sql.ztp';
        [$rcMp, , $errMp] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $mpZtp, '--', PHP_BINARY, $mpParent,
        ]);
        $this->assertSame(0, $rcMp, $errMp);
        $pMp = ProfileLoader::loadFile($mpZtp);
        $this->assertSame(2, $pMp->processes);
        $this->assertCount(2, $pMp->sqlPlans);
        $scannedAcrossProcs = [];
        foreach ($pMp->sqlGroups() as $g) {
            if (null !== $g->plan && [] !== $g->plan->scannedTables) {
                $scannedAcrossProcs[$g->plan->scannedTables[0]] = $g->normalizedSql;
            }
        }
        $this->assertStringContainsString('parent_tbl', $scannedAcrossProcs['parent_tbl'] ?? '');
        $this->assertStringContainsString('child_tbl', $scannedAcrossProcs['child_tbl'] ?? '');

        // 6. Worker mode with pre-prepared statement reused across jobs
        $wDir = $workDir.'/worker_explain';
        mkdir($wDir, 0700, true);
        $wScript = $workDir.'/worker_explain.php';
        file_put_contents($wScript, <<<'PHP'
<?php
$dir = $argv[1];
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE jobs (id INTEGER PRIMARY KEY, queue TEXT)');
$pdo->exec("INSERT INTO jobs (queue) VALUES ('default'), ('emails')");
// Pre-prepared BEFORE zendtop_start()!
$stmt = $pdo->prepare('SELECT id FROM jobs WHERE queue = ?');

for ($j = 1; $j <= 2; $j++) {
    zendtop_start("job-$j", "$dir/job-$j.ztp");
    $stmt->execute(['default']);
    $stmt->fetchAll();
    zendtop_stop();
}
PHP);
        [$rcW, , $errW] = self::runShell([
            PHP_BINARY,
            '-d', 'extension='.$ext,
            '-d', 'zendtop.worker=1',
            '-d', 'zendtop.explain=1',
            $wScript,
            $wDir,
        ]);
        $this->assertSame(0, $rcW, $errW);
        foreach ([1, 2] as $j) {
            $pj = ProfileLoader::loadFile("{$wDir}/job-{$j}.ztp");
            $this->assertCount(1, $pj->sqlPlans, "Worker job {$j} must capture plan for pre-prepared PDOStatement");
            $this->assertSame(1, $pj->sqlFullScanCount());
            $this->assertLessThan(8192, $pj->workerRetainedBytes ?? 0);
        }
    }

    public function testTrap12SqliteDoubleQuotedTablesAndColumnsKeepDistinctPlans(): void
    {
        $workDir = $this->tmpDir().'/trap12_sqlite_quotes';
        mkdir($workDir, 0700, true);

        // 1. Two double-quoted tables ("users" indexed, "posts" unindexed) must NEVER share a plan hash.
        $twoTables = $workDir.'/two_tables.php';
        file_put_contents($twoTables, <<<'PHP'
<?php
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE "users" ("id" INTEGER PRIMARY KEY, "email" TEXT, "bio" TEXT)');
$pdo->exec('CREATE INDEX "idx_users_email" ON "users" ("email")');
$pdo->exec('CREATE TABLE "posts" ("id" INTEGER PRIMARY KEY, "title" TEXT)');
$pdo->exec('INSERT INTO "users" ("email", "bio") VALUES (\'a@secret.test\', \'hello\')');
$pdo->exec('INSERT INTO "posts" ("title") VALUES (\'first post\')');

$s1 = $pdo->prepare('SELECT * FROM "users" WHERE "email" = ?');
$s1->execute(['a@secret.test']);
$s1->fetchAll();

$s2 = $pdo->prepare('SELECT * FROM "posts" WHERE "title" = ?');
$s2->execute(['first post']);
$s2->fetchAll();

// Bracket-quoted tables + trailing backslash literal must also stay distinct.
$pdo->query("SELECT * FROM [users] WHERE [email] = 'C:\\'")->fetchAll();
$pdo->query("SELECT * FROM [posts] WHERE [title] = 'C:\\'")->fetchAll();
PHP);

        $twoZtp = $workDir.'/two_tables.ztp';
        [$rc1, $out1, $err1] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $twoZtp, '--', PHP_BINARY, $twoTables,
        ]);
        $this->assertSame(0, $rc1, $err1.$out1);

        $p1 = ProfileLoader::loadFile($twoZtp);
        $this->assertCount(4, $p1->sqlPlans, 'All four SQLite queries across quoted and bracketed tables must keep distinct plans');
        $this->assertGreaterThanOrEqual(2, $p1->sqlFullScanCount());
        $this->assertStringContainsString('[SCAN]', $out1);
        $this->assertStringContainsString('full table scan on posts', $out1);

        // Privacy invariant: zendtop.redact_sql=1 (PHP_INI_SYSTEM) must still mask SQLite literals and
        // double-quoted tokens in saved SQL while EXPLAIN shape hashing keeps all four plans distinct.
        $redZtp = $workDir.'/two_tables_redacted.ztp';
        [$rcRed, , $errRed] = self::runShell([
            PHP_BINARY,
            '-d', 'extension="'.self::extPath().'"',
            '-d', 'zendtop.output="'.$redZtp.'"',
            '-d', 'zendtop.explain=1',
            '-d', 'zendtop.redact_sql=1',
            $twoTables,
        ]);
        $this->assertSame(0, $rcRed, $errRed);
        $rawRed = (string) file_get_contents($redZtp);
        $this->assertStringNotContainsString('a@secret.test', $rawRed);
        $this->assertStringNotContainsString('first post', $rawRed);
        $this->assertStringNotContainsString('"email"', $rawRed);
        $this->assertCount(4, ProfileLoader::loadFile($redZtp)->sqlPlans);

        [$chkRc1, $chkOut1] = self::runShell([PHP_BINARY, self::binPath(), 'check', $twoZtp, '--no-full-scans']);
        $this->assertSame(1, $chkRc1, $chkOut1);
        $this->assertStringContainsString('[FAIL] SQL full scans', $chkOut1);
        $this->assertStringContainsString('posts', $chkOut1);

        // 2. Same table, two double-quoted columns from the SAME helper function:
        //    an earlier indexed lookup must NOT mask a later unindexed column scan in QueryNormalizer.
        $sameTable = $workDir.'/same_table.php';
        file_put_contents($sameTable, <<<'PHP'
<?php
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE "users" ("id" INTEGER PRIMARY KEY, "email" TEXT, "bio" TEXT)');
$pdo->exec('CREATE INDEX "idx_users_email" ON "users" ("email")');
$pdo->exec('INSERT INTO "users" ("email", "bio") VALUES (\'a@test.local\', \'engineer\')');

function findUserBy(PDO $pdo, string $col, string $val): array {
    $st = $pdo->prepare('SELECT * FROM "users" WHERE "' . $col . '" = ?');
    $st->execute([$val]);
    return $st->fetchAll();
}

findUserBy($pdo, 'email', 'a@test.local');
findUserBy($pdo, 'bio', 'engineer');
PHP);

        $sameZtp = $workDir.'/same_table.ztp';
        [$rc2, $out2, $err2] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $sameZtp, '--', PHP_BINARY, $sameTable,
        ]);
        $this->assertSame(0, $rc2, $err2.$out2);

        $p2 = ProfileLoader::loadFile($sameZtp);
        $this->assertCount(2, $p2->sqlPlans, 'Different double-quoted columns on the same SQLite table must capture distinct plans');
        $this->assertSame(1, $p2->sqlFullScanCount(), 'Higher-severity full scan plan must win over clean plan in shared SQL group');

        [$chkRc2, $chkOut2] = self::runShell([PHP_BINARY, self::binPath(), 'check', $sameZtp, '--no-full-scans']);
        $this->assertSame(1, $chkRc2, $chkOut2);
        $this->assertStringContainsString('[FAIL] SQL full scans', $chkOut2);
        $this->assertStringContainsString('users', $chkOut2);
    }

    public function testTrap13ExplainPlanCacheKeysPerDatabaseConnection(): void
    {
        $workDir = $this->tmpDir().'/trap13_per_conn_explain';
        mkdir($workDir, 0700, true);

        // 1. Two concurrent PDO SQLite connections running the exact same SQL from the same helper:
        //    $db1 has an index on email, $db2 does not. Repeated queries on $db1 still reuse $db1's plan,
        //    while $db2 must get its own plan and fail --no-full-scans.
        $twoConns = $workDir.'/two_conns.php';
        file_put_contents($twoConns, <<<'PHP'
<?php
function findUser(PDO $pdo, string $email): array {
    $st = $pdo->prepare('SELECT * FROM "users" WHERE "email" = ?');
    $st->execute([$email]);
    return $st->fetchAll();
}

$db1 = new PDO('sqlite::memory:');
$db1->exec('CREATE TABLE "users" ("id" INTEGER PRIMARY KEY, "email" TEXT)');
$db1->exec('CREATE INDEX "idx_users_email" ON "users" ("email")');
$db1->exec('INSERT INTO "users" ("email") VALUES (\'a@test.local\'), (\'b@test.local\')');

$db2 = new PDO('sqlite::memory:');
$db2->exec('CREATE TABLE "users" ("id" INTEGER PRIMARY KEY, "email" TEXT)');
$db2->exec('INSERT INTO "users" ("email") VALUES (\'a@test.local\')');

// Two calls on $db1 (should share 1 cached plan) + one call on $db2 (must capture a 2nd plan).
findUser($db1, 'a@test.local');
findUser($db1, 'b@test.local');
findUser($db2, 'a@test.local');
PHP);

        $twoZtp = $workDir.'/two_conns.ztp';
        [$rc1, $out1, $err1] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $twoZtp, '--', PHP_BINARY, $twoConns,
        ]);
        $this->assertSame(0, $rc1, $err1.$out1);

        $p1 = ProfileLoader::loadFile($twoZtp);
        $this->assertCount(2, $p1->sqlPlans, 'Two connections running the same query must get 2 plans (while repeated queries on db1 share 1)');
        $this->assertSame(1, $p1->sqlFullScanCount());
        $this->assertStringContainsString('[SCAN]', $out1);

        [$chkRc1, $chkOut1] = self::runShell([PHP_BINARY, self::binPath(), 'check', $twoZtp, '--no-full-scans']);
        $this->assertSame(1, $chkRc1, $chkOut1);
        $this->assertStringContainsString('[FAIL] SQL full scans', $chkOut1);

        // 2. Sequential PDO SQLite connections where $db1 is destroyed before $db2 is opened
        //    so PHP reuses the exact same zend_object* / handle slot.
        $recycled = $workDir.'/recycled_conn.php';
        file_put_contents($recycled, <<<'PHP'
<?php
$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT)');
$db->exec('CREATE INDEX idx_users_email ON users (email)');
$db->exec("INSERT INTO users (email) VALUES ('a@test.local')");
$db->query("SELECT * FROM users WHERE email = 'a@test.local'")->fetchAll();
$db = null;
gc_collect_cycles();

$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE users (id INTEGER PRIMARY KEY, email TEXT)');
$db->exec("INSERT INTO users (email) VALUES ('b@test.local')");
$db->query("SELECT * FROM users WHERE email = 'b@test.local'")->fetchAll();
PHP);

        $recycledZtp = $workDir.'/recycled_conn.ztp';
        [$rc2, $out2, $err2] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $recycledZtp, '--', PHP_BINARY, $recycled,
        ]);
        $this->assertSame(0, $rc2, $err2.$out2);

        $p2 = ProfileLoader::loadFile($recycledZtp);
        $this->assertCount(2, $p2->sqlPlans, 'Closing db1 and opening db2 in the recycled object handle must still produce distinct plans');
        $this->assertSame(1, $p2->sqlFullScanCount());

        [$chkRc2, $chkOut2] = self::runShell([PHP_BINARY, self::binPath(), 'check', $recycledZtp, '--no-full-scans']);
        $this->assertSame(1, $chkRc2, $chkOut2);
        $this->assertStringContainsString('[FAIL] SQL full scans', $chkOut2);

        // 3. Two SQLite3 native connections (sequentially recycled) must also stay distinct.
        if (\class_exists(\SQLite3::class)) {
            $sq3 = $workDir.'/sqlite3_recycled.php';
            file_put_contents($sq3, <<<'PHP'
<?php
$db = new SQLite3(':memory:');
$db->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, sku TEXT)');
$db->exec('CREATE INDEX idx_items_sku ON items (sku)');
$db->exec("INSERT INTO items (sku) VALUES ('A1')");
$db->query("SELECT * FROM items WHERE sku = 'A1'")->fetchArray();
$db->close();
$db = null;
gc_collect_cycles();

$db = new SQLite3(':memory:');
$db->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, sku TEXT)');
$db->exec("INSERT INTO items (sku) VALUES ('B2')");
$db->query("SELECT * FROM items WHERE sku = 'B2'")->fetchArray();
$db->close();
PHP);

            $sq3Ztp = $workDir.'/sqlite3_recycled.ztp';
            [$rc3, $out3, $err3] = self::runShell([
                PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $sq3Ztp, '--', PHP_BINARY, $sq3,
            ]);
            $this->assertSame(0, $rc3, $err3.$out3);

            $p3 = ProfileLoader::loadFile($sq3Ztp);
            $this->assertCount(2, $p3->sqlPlans, 'Recycled SQLite3 connections must capture independent plans');
            $this->assertSame(1, $p3->sqlFullScanCount());

            [$chkRc3, $chkOut3] = self::runShell([PHP_BINARY, self::binPath(), 'check', $sq3Ztp, '--no-full-scans']);
            $this->assertSame(1, $chkRc3, $chkOut3);
        }
    }
}
