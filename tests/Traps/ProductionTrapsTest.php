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
}
