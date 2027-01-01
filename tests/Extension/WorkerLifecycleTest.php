<?php

declare(strict_types=1);

namespace ZendTop\Tests\Extension;

use ZendTop\Export\HtmlFlamegraphExporter;
use ZendTop\Export\MarkdownDiffExporter;
use ZendTop\Profile\ProfileDiff;
use ZendTop\Profile\ProfileLoader;
use ZendTop\Tests\TestCase;
use ZendTop\Tui\Ansi;
use ZendTop\Tui\AppState;
use ZendTop\Tui\DashboardRenderer;
use ZendTop\Tui\WatchApp;
use ZendTop\Tui\WatchEntry;

final class WorkerLifecycleTest extends TestCase
{
    public function testForkCapturesOnlyNewWorkInEachChild(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('pcntl_waitpid') || !\extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('Requires pcntl and pdo_sqlite');
        }

        $dir = $this->tmpDir();
        $script = <<<'PHP'
function query(int $id): void {
    (new PDO('sqlite::memory:'))->query("SELECT $id");
}
function dispatchJobs(): void {
    query(1);
    foreach ([2, 3, 0] as $job) {
        $pid = pcntl_fork();
        if ($pid < 0) exit(1);
        if ($pid === 0) {
            if ($job) query($job);
            exit(0);
        }
        pcntl_waitpid($pid, $status);
        if ($status !== 0) exit(2);
    }
    query(4);
}
dispatchJobs();
PHP;
        [$code, , $err] = self::runShell([
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.output_dir="'.$dir.'"',
            '-d', 'zendtop.all_internals=1', '-r', $script,
        ]);
        $this->assertSame(0, $code, $err);
        $files = glob($dir.'/*.ztp');
        $this->assertCount(4, $files);
        $queries = [];
        foreach ($files as $file) {
            $queries[] = implode(',', array_column(ProfileLoader::loadFile($file)->sqlEvents, 'sql'));
        }
        sort($queries);
        $this->assertSame(['', 'SELECT 1,SELECT 4', 'SELECT 2', 'SELECT 3'], $queries);
        $this->assertSame(4, ProfileLoader::mergeFilesToFile($files, $dir.'/merged.ztp'));
        $merged = ProfileLoader::loadFile($dir.'/merged.ztp');
        $this->assertSame(4, $merged->totalSql);
        $calls = array_column($merged->funcs, 'calls', 'name');
        $this->assertSame(1, $calls['dispatchJobs']);
        $this->assertSame(4, $calls['query']);
    }

    public function testForkReservesExplicitOutputForParentAndAcceptsWorkerOverride(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('pcntl_waitpid')) {
            $this->markTestSkipped('Requires pcntl');
        }

        $script = <<<'PHP'
function parentOnly() {}
function childOnly() {}
$worker = (bool)ini_get('zendtop.worker');
if ($worker) {
    zendtop_start('warmup');
    $survivor = new class {
        public function __construct() {}
        public function __destruct() {}
    };
    zendtop_discard();
    zendtop_start('job');
}
parentOnly();
$pid = pcntl_fork();
unset($survivor);
if ($pid < 0) exit(1);
if ($pid === 0) {
    childOnly();
    if ($worker && zendtop_stop($argv[2]) !== $argv[2]) exit(2);
    exit(0);
}
pcntl_waitpid($pid, $status);
if ($status !== 0 || file_exists($argv[1])) exit(3);
if ($worker && zendtop_stop() !== $argv[1]) exit(4);
echo $pid;
PHP;
        $childFile = $this->tmpDir().'/child.ztp';
        foreach ([0, 1] as $worker) {
            $parentFile = $this->tmpDir()."/parent-{$worker}.ztp";
            [$code, $pid, $err] = self::runShell([
                PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.output="'.$parentFile.'"',
                '-d', 'zendtop.worker='.$worker, '-r', $script, '--', $parentFile, $childFile,
            ]);
            $this->assertSame(0, $code, $err);
            $parent = ProfileLoader::loadFile($parentFile);
            $this->assertContains('parentOnly', array_column($parent->funcs, 'name'));
            $this->assertNotContains('childOnly', array_column($parent->funcs, 'name'));
            if ($worker) {
                $child = ProfileLoader::loadFile($childFile);
                $this->assertSame((int) $pid, $child->workerPid);
                $this->assertSame('job', $child->label);
                $this->assertSame(1, $child->workerCapture);
                $this->assertSame(2, $parent->workerCapture);
                $this->assertSame(1, $parent->workerDtorCalls[1]->firstCtorCapture);
                $this->assertNull($child->workerDtorCalls[1]->firstCtorCapture);
                $this->assertContains('childOnly', array_column($child->funcs, 'name'));
                $this->assertNotContains('parentOnly', array_column($child->funcs, 'name'));
            }
        }
    }

    public function testForkBetweenJobsDoesNotReuseParentWorkerFile(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('pcntl_waitpid')) {
            $this->markTestSkipped('Requires pcntl');
        }

        $script = <<<'PHP'
zendtop_start('parent');
zendtop_stop();
$pid = pcntl_fork();
if ($pid < 0) exit(1);
if ($pid === 0) {
    zendtop_start('inherited');
    if (zendtop_stop() !== null) exit(2);
    zendtop_start('explicit', $argv[1]);
    if (zendtop_stop() !== $argv[1]) exit(3);
    if ($argv[2] === 'env') {
        putenv("ZENDTOP_OUT=$argv[1].new");
        zendtop_start('changed');
        if (zendtop_stop() !== $argv[1].'.new') exit(4);
    }
    exit(0);
}
pcntl_waitpid($pid, $status);
if ($status !== 0) exit(5);
PHP;
        foreach (['ini', 'env'] as $mode) {
            $parent = $this->tmpDir()."/parent-{$mode}.ztp";
            $child = $this->tmpDir()."/child-{$mode}.ztp";
            [$code, , $err] = self::runShell([
                PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.worker=1',
                '-d', 'zendtop.output="'.('ini' === $mode ? $parent : '').'"', '-r', $script, '--', $child, $mode,
            ], ['ZENDTOP_OUT' => 'env' === $mode ? $parent : '', 'ZENDTOP_OUT_DIR' => '']);
            $this->assertSame('parent', ProfileLoader::loadFile($parent)->label);
            $this->assertSame(0, $code, $err);
            $this->assertSame('explicit', ProfileLoader::loadFile($child)->label);
            if ('env' === $mode) {
                $this->assertSame('changed', ProfileLoader::loadFile($child.'.new')->label);
            }
        }
    }

    public function testForkRestartsSampleOnlyTickerWithoutInheritingParentSamples(): void
    {
        if (!\function_exists('pcntl_fork') || !\function_exists('pcntl_waitpid')) {
            $this->markTestSkipped('Requires pcntl');
        }

        $dir = $this->tmpDir();
        $script = <<<'PHP'
function parentHot() {
    for ($i = 0; $i < 30; ++$i) usleep(1000);
}
function childHot() {
    for ($i = 0; $i < 30; ++$i) usleep(1000);
}
parentHot();
$pid = pcntl_fork();
if ($pid < 0) exit(1);
if ($pid === 0) {
    childHot();
    exit(0);
}
pcntl_waitpid($pid, $status);
if ($status !== 0) exit(2);
echo $pid;
PHP;
        [$code, $pid, $err] = self::runShell([
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.output_dir="'.$dir.'"',
            '-d', 'zendtop.sample_only=1', '-d', 'zendtop.sample_interval_ms=1', '-r', $script,
        ]);
        $this->assertSame(0, $code, $err);
        $files = glob($dir.'/*.ztp');
        $this->assertCount(2, $files);
        foreach ($files as $file) {
            $profile = ProfileLoader::loadFile($file);
            $child = str_contains(basename($file), "-{$pid}-");
            $sampled = array_column($profile->lineSamples, 'func');
            $this->assertContains($child ? 'childHot' : 'parentHot', $sampled);
            $this->assertNotContains($child ? 'parentHot' : 'childHot', $sampled);
        }
    }

    public function testWorkerApiLeavesAutomaticProfilesAlone(): void
    {
        $out = $this->tmpDir().'/automatic.ztp';
        $script = <<<'PHP'
function warm() {}
function afterStop() {}
warm();
echo json_encode([zendtop_start(), zendtop_stop()]);
afterStop();
PHP;
        foreach (['', $out] as $path) {
            [$code, $stdout, $err] = self::runShell([
                PHP_BINARY, '-d', 'extension="'.self::extPath().'"',
                '-d', 'zendtop.output="'.$path.'"', '-r', $script,
            ], ['ZENDTOP_WORKER' => '0']);
            $this->assertSame(0, $code, $err);
            $this->assertSame('[false,null]', trim($stdout));
        }
        $this->assertContains('afterStop', array_column(ProfileLoader::loadFile($out)->funcs, 'name'));
    }

    public function testWorkerCanExecuteStatementsPreparedBeforeOrDuringAnEarlierJob(): void
    {
        if (!\class_exists(\SQLite3::class)) {
            $this->markTestSkipped('Requires SQLite3');
        }
        $script = <<<'PHP'
$db = new SQLite3(':memory:');
$stmt = $db->prepare('SELECT 1');
$stmt->execute();
foreach ([1, 2, 3] as $id) {
    zendtop_start('job', $argv[1].'/'.$id.'.ztp');
    if (2 === $id) {
        $stmt->close();
        $stmt = $db->prepare('SELECT 2');
    }
    $stmt->execute();
    zendtop_stop();
    $stmt->execute();
}
PHP;
        [$rc, , $err] = self::runShell([
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.worker=1',
            '-r', $script, $this->tmpDir(),
        ]);
        $this->assertSame(0, $rc, $err);
        foreach ([1 => 'SELECT 1', 2 => 'SELECT 2', 3 => 'SELECT 2'] as $job => $query) {
            $profile = ProfileLoader::loadFile($this->tmpDir().'/'.$job.'.ztp');
            $this->assertSame([$query], array_column($profile->sqlEvents, 'sql'));
        }
    }

    public function testWorkerKeepsCurlHandlesAcrossJobsButResetsEvents(): void
    {
        if (!\function_exists('curl_init')) {
            $this->markTestSkipped('Requires curl');
        }
        $port = self::allocateFreePort();
        $router = $this->tmpDir().'/router.php';
        file_put_contents($router, '<?php echo "ok";');
        $dev = self::nullDevice();
        $server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:'.$port, $router],
            [0 => ['file', $dev, 'r'], 1 => ['file', $dev, 'w'], 2 => ['file', $dev, 'w']],
            $pipes,
        );
        try {
            $this->assertTrue(self::waitForPort($port));
            $base = 'http://127.0.0.1:'.$port;
            $script = <<<'PHP'
$ch = curl_init($argv[1].'/warm?key=private');
curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
curl_exec($ch);
foreach (['warm', 'reuse', 'updated', 'copy'] as $job) {
    if ('updated' === $job) {
        curl_setopt_array($ch, [CURLOPT_URL => $argv[1].'/updated#fragment']);
    } elseif ('copy' === $job) {
        $ch = curl_copy_handle($ch);
    }
    zendtop_start($job, $argv[2].'/'.$job.'.ztp');
    try {
        if ('ok' !== curl_exec($ch)) {
            exit(2);
        }
        if ('warm' === $job) {
            throw new RuntimeException('job failed');
        }
    } catch (RuntimeException) {
    } finally {
        zendtop_stop();
    }
}
PHP;
            [$rc, , $err] = self::runShell([
                PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.worker=1',
                '-r', $script, $base, $this->tmpDir(),
            ]);
            $this->assertSame(0, $rc, $err);
            foreach (['warm' => 'warm', 'reuse' => 'warm', 'updated' => 'updated', 'copy' => 'updated'] as $job => $path) {
                $profile = ProfileLoader::loadFile($this->tmpDir().'/'.$job.'.ztp');
                $this->assertSame($job, $profile->label);
                $this->assertSame([$base.'/'.$path], array_column($profile->httpEvents, 'url'));
            }
        } finally {
            self::terminateProcess($server);
        }
    }

    public function testWorkerModeProfilesPrewarmedFunctionsClosuresAndMultipleIterations(): void
    {
        $outDir = $this->tmpDir().'/worker-out';
        mkdir($outDir, 0700, true);
        $script = $this->tmpDir().'/worker_loop.php';
        file_put_contents($script, <<<'PHP'
<?php
class WorkerService {
    public function handle(PDO $pdo, int $queries, bool $spikeMem): int {
        $sum = 0;
        if ($spikeMem) {
            $buf = [];
            for ($i = 0; $i < 400; $i++) {
                $buf[] = str_repeat('M', 8192);
            }
            $sum += prewarmedHelper(count($buf));
            unset($buf);
        }
        $stmt = $pdo->prepare('SELECT v FROM items WHERE id = ?');
        for ($i = 1; $i <= $queries; $i++) {
            $stmt->execute([$i]);
            $sum += strlen((string) $stmt->fetchColumn());
        }
        return $sum;
    }
}

function prewarmedHelper(int $n): int {
    return $n * 2;
}

$routeClosure = static function (int $x): int {
    return prewarmedHelper($x) + 1;
};

$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, v TEXT)');
for ($i = 1; $i <= 6; $i++) {
    $pdo->exec("INSERT INTO items (v) VALUES ('row_{$i}')");
}
$svc = new WorkerService();

// Boot / warm-up before any zendtop_start() call: every symbol executes once while idle.
$svc->handle($pdo, 1, false);
$routeClosure(5);

$beforeFiles = glob(ini_get('zendtop.output_dir').'/*.ztp') ?: [];

$written = [];
$jobs = [
    ['GET /orders', 6, true],
    ['App\\Jobs\\SendInvoice', 0, false],
    ['POST /webhooks/stripe', 0, false],
    ['POST /webhooks/github', 0, false],
];
foreach ($jobs as $idx => [$label, $queries, $spike]) {
    $started = zendtop_start($label);
    if (!$started) {
        fwrite(STDERR, "start failed at {$idx}\n");
        exit(2);
    }
    $svc->handle($pdo, $queries, $spike);
    $routeClosure($idx + 1);
    $path = zendtop_stop();
    $written[] = $path;
}

echo json_encode(['before' => count($beforeFiles), 'written' => $written], JSON_THROW_ON_ERROR);
PHP);

        [$code, $stdout, $err] = self::runShell([
            PHP_BINARY,
            '-d', 'extension="'.self::extPath().'"',
            '-d', 'zendtop.worker=1',
            '-d', 'zendtop.output_dir="'.$outDir.'"',
            '-d', 'zendtop.max_files=3',
            '-d', 'zendtop.app=octane-api',
            $script,
        ]);
        $this->assertSame(0, $code, $err);

        $res = json_decode(trim($stdout), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertSame(0, $res['before']);
        $this->assertCount(4, $res['written']);
        foreach ($res['written'] as $path) {
            $this->assertTrue(\is_string($path) && '' !== $path);
        }

        // max_files=3 pruned the oldest profile (iteration 0), leaving the latest 3 on disk.
        $remaining = glob($outDir.'/*.ztp') ?: [];
        sort($remaining);
        $this->assertCount(3, $remaining);
        $this->assertFileDoesNotExist($res['written'][0]);

        // Re-run without max_files pruning to inspect both iteration 0 and iteration 1 in full.
        $fullDir = $this->tmpDir().'/worker-full';
        mkdir($fullDir, 0700, true);
        [$code2, $stdout2, $err2] = self::runShell([
            PHP_BINARY,
            '-d', 'extension="'.self::extPath().'"',
            '-d', 'zendtop.worker=1',
            '-d', 'zendtop.output_dir="'.$fullDir.'"',
            '-d', 'zendtop.app=octane-api',
            $script,
        ]);
        $this->assertSame(0, $code2, $err2);
        $res2 = json_decode(trim($stdout2), true, flags: \JSON_THROW_ON_ERROR);

        $p0 = ProfileLoader::loadFile($res2['written'][0]);
        $p1 = ProfileLoader::loadFile($res2['written'][1]);

        $this->assertSame('GET /orders', $p0->label);
        $this->assertSame('GET /orders', $p0->displayScript());
        $this->assertSame('octane-api', $p0->app);
        $this->assertSame(6, $p0->totalSql);
        $this->assertSame(1, $p0->nPlusOneCount());

        $this->assertSame('App\\Jobs\\SendInvoice', $p1->label);
        $this->assertSame('App\\Jobs\\SendInvoice', $p1->displayScript());
        $this->assertSame(0, $p1->totalSql);
        $this->assertSame('sampled', $p0->peakMemMode);
        // Sampled worker peak memory must not falsely pass --max-mem budgets
        [$memRc, $memOut] = self::runShell([PHP_BINARY, self::binPath(), 'check', $res2['written'][0], '--max-mem=64M']);
        $this->assertSame(1, $memRc, $memOut);
        $this->assertStringContainsString('(sampled)', $memOut);
        // Iteration 0's temporary 3MB spike must not poison Iteration 1's peak_mem_bytes.
        $this->assertGreaterThan($p1->peakMemBytes + 1_500_000, $p0->peakMemBytes);

        // Prewarmed method, helper function, and closure must all be captured in both iterations.
        foreach ([$p0, $p1] as $prof) {
            $names = array_column($prof->funcs, 'name');
            $this->assertContains('WorkerService::handle', $names);
            $this->assertContains('prewarmedHelper', $names);
            $hasClosure = false;
            foreach ($names as $n) {
                if (str_contains($n, 'closure')) {
                    $hasClosure = true;
                    break;
                }
            }
            $this->assertTrue($hasClosure, 'prewarmed closure was captured');
            foreach ($prof->nodes as $node) {
                $this->assertSame($node->selfNs + array_sum(array_column($node->children, 'inclNs')), $node->inclNs);
                $this->assertSame($node->selfNetAlloc + array_sum(array_column($node->children, 'inclNetAlloc')), $node->inclNetAlloc);
            }
        }

        // WatchApp displays custom worker labels without basename() stripping.
        $watch = new WatchApp(self::dummyDriver(), $fullDir, 'watch', $fullDir, 'hint');
        $watch->pollDirectory();
        $this->assertCount(4, $watch->profiles);
        $rendered = Ansi::strip($watch->renderFrame(120, 24));
        $this->assertStringContainsString('GET /orders', $rendered);
        $this->assertStringContainsString('App\\Jobs\\SendInvoice', $rendered);
        $this->assertSame('GET /orders', WatchEntry::fromProfile($p0)->displayScript());
    }

    public function testStartStopGuardsMismatchedDepthsLimitsAndExplicitOutput(): void
    {
        $out1 = $this->tmpDir().'/explicit1.ztp';
        $out2 = $this->tmpDir().'/explicit2.ztp';
        $out1Export = var_export($out1, true);
        $out2Export = var_export($out2, true);
        $script = $this->tmpDir().'/worker_edges.php';
        file_put_contents($script, <<<PHP
<?php
function innerWork(): int {
    \$s = 0;
    for (\$i = 0; \$i < 50; \$i++) { \$s += \$i; }
    return \$s;
}
function onRequestReceived(string \$label, string \$path): bool {
    return zendtop_start(\$label, \$path);
}
function onRequestTerminated(?string \$override = null): ?string {
    return zendtop_stop(\$override);
}

// 1. Stopping while idle returns null
\$idleStop = zendtop_stop();

// 2. Mismatched listener depths + double-start guard + explicit output path
\$s1 = onRequestReceived('listener-req', {$out1Export});
\$doubleStart = zendtop_start('ignored');
innerWork();
\$p1 = onRequestTerminated();

// 3. Explicit output override passed to zendtop_stop()
\$s2 = zendtop_start('override-req');
innerWork();
\$p2 = zendtop_stop({$out2Export});

echo json_encode([
    'idleStop' => \$idleStop,
    's1' => \$s1,
    'doubleStart' => \$doubleStart,
    'p1' => \$p1,
    's2' => \$s2,
    'p2' => \$p2,
], JSON_THROW_ON_ERROR);
PHP);

        [$code, $stdout, $err] = self::runShell(
            [
                PHP_BINARY,
                '-d', 'extension="'.self::extPath().'"',
                '-d', 'zendtop.all_internals=1',
                $script,
            ],
            ['ZENDTOP_WORKER' => '1'],
        );
        $this->assertSame(0, $code, $err);

        $res = json_decode(trim($stdout), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertNull($res['idleStop']);
        $this->assertTrue($res['s1']);
        $this->assertFalse($res['doubleStart']);
        $this->assertSame($out1, $res['p1']);
        $this->assertTrue($res['s2']);
        $this->assertSame($out2, $res['p2']);

        $prof1 = ProfileLoader::loadFile($out1);
        $prof2 = ProfileLoader::loadFile($out2);
        $names1 = array_column($prof1->funcs, 'name');
        $this->assertContains('innerWork', $names1);
        $this->assertNotContains('zendtop_start', $names1);
        $this->assertNotContains('zendtop_stop', $names1);
        $this->assertNotContains('zendtop_discard', $names1);
        $this->assertSame('override-req', $prof2->label);
        foreach ($prof1->nodes as $node) {
            $this->assertSame($node->selfNs + array_sum(array_column($node->children, 'inclNs')), $node->inclNs);
        }

        // 4. sample_rate=0 disables zendtop_start() cleanly
        [$rcSample, $outSample] = self::runShell([
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"',
            '-d', 'zendtop.worker=1', '-d', 'zendtop.sample_rate=0',
            '-r', 'echo (int) zendtop_start("blocked");',
        ]);
        $this->assertSame(0, $rcSample);
        $this->assertSame('0', trim($outSample));

        // 5. min_wall_ms skips fast worker iterations and returns null
        $fastOut = $this->tmpDir().'/fast-worker.ztp';
        [$rcMin, $outMin] = self::runShell([
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"',
            '-d', 'zendtop.worker=1', '-d', 'zendtop.min_wall_ms=60',
            '-r', 'zendtop_start("fast", '.var_export($fastOut, true).'); echo zendtop_stop() === null ? "null" : "written";',
        ]);
        $this->assertSame(0, $rcMin);
        $this->assertSame('null', trim($outMin));
        $this->assertFileDoesNotExist($fastOut);
    }

    public function testWorkerCapturesPreAddedCurlMultiHandlesAcrossJobs(): void
    {
        if (!\function_exists('curl_multi_init')) {
            $this->markTestSkipped('ext-curl not loaded');
        }

        $srvFile = $this->tmpDir().'/worker_http_srv.php';
        file_put_contents($srvFile, '<?php usleep(3000); echo "OK";');
        $port = self::allocateFreePort();
        $nullDev = self::nullDevice();
        $srv = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", $srvFile],
            [0 => ['file', $nullDev, 'r'], 1 => ['file', $nullDev, 'w'], 2 => ['file', $nullDev, 'w']],
            $pipes,
        );

        try {
            $this->assertTrue(self::waitForPort($port));

            $out1 = $this->tmpDir().'/multi_job1.ztp';
            $out2 = $this->tmpDir().'/multi_job2.ztp';
            $out1Export = var_export($out1, true);
            $out2Export = var_export($out2, true);
            $script = $this->tmpDir().'/worker_multi_http.php';
            file_put_contents($script, <<<PHP
<?php
\$mh = curl_multi_init();
\$ch = curl_init('http://127.0.0.1:{$port}/preadded');
curl_setopt(\$ch, CURLOPT_RETURNTRANSFER, true);
curl_multi_add_handle(\$mh, \$ch);

function runBatch(CurlMultiHandle \$mh): void {
    do {
        \$status = curl_multi_exec(\$mh, \$active);
        if (\$active) {
            curl_multi_select(\$mh, 0.05);
        }
    } while (\$active && \$status === CURLM_OK);
}

zendtop_start('job-1', {$out1Export});
runBatch(\$mh);
zendtop_stop();

curl_multi_remove_handle(\$mh, \$ch);
curl_setopt(\$ch, CURLOPT_URL, 'http://127.0.0.1:{$port}/job2');
curl_multi_add_handle(\$mh, \$ch);

zendtop_start('job-2', {$out2Export});
runBatch(\$mh);
zendtop_stop();

curl_multi_remove_handle(\$mh, \$ch);
curl_multi_close(\$mh);
PHP);

            [$code, , $err] = self::runShell([
                PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.worker=1', $script,
            ]);
            $this->assertSame(0, $code, $err);

            $p1 = ProfileLoader::loadFile($out1);
            $p2 = ProfileLoader::loadFile($out2);
            $this->assertSame(1, $p1->totalHttp);
            $this->assertSame(0, $p1->httpDropped);
            $this->assertStringContainsString('/preadded', $p1->httpEvents[0]->url);
            $this->assertSame(1, $p2->totalHttp);
            $this->assertSame(0, $p2->httpDropped);
            $this->assertStringContainsString('/job2', $p2->httpEvents[0]->url);
        } finally {
            self::terminateProcess($srv);
        }
    }

    public function testWorkerDestructorAttributionTracksCrossCaptureLifetimeAndEdgeCases(): void
    {
        if (!\extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('Requires pdo_sqlite');
        }

        $dir = $this->tmpDir().'/dtor-lifetime';
        mkdir($dir, 0700, true);
        $script = $dir.'/lifetime.php';
        file_put_contents($script, <<<'PHP'
<?php
declare(strict_types=1);

function check(bool $ok, string $why): void {
    if (!$ok) throw new RuntimeException($why);
}
function startJob(string $dir): void {
    check(zendtop_start('same-label', $dir.'/one.ztp'), 'start');
}
function stopJob(string $dir): array {
    $path = zendtop_stop();
    check((bool) $path, 'stop');
    $data = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
    return $data['meta']['worker_dtors'] + ['sql' => $data['sql'], 'nodes_dropped' => $data['meta']['nodes_dropped'] ?? 0];
}
function origins(array $wd): array {
    return array_column($wd['calls'], 'first_ctor');
}
function events(array $wd): array {
    return array_map(static fn (array $row): ?int => $row['dtor_call'] ?? null, $wd['sql']);
}

class BaseNoDtor {
    public function __construct() {}
}
class SubWithDtor extends BaseNoDtor {
    public function __destruct() {}
}
class ParentDtor {
    public function __construct() {}
    public function __destruct() {}
}
class ChildReviveAfterParent extends ParentDtor {
    public function __destruct() {
        parent::__destruct();
        global $holdParent;
        $holdParent = $this;
    }
}
class SameJobRevive {
    public function __construct() {}
    public function __destruct() {
        global $holdSame;
        $holdSame = $this;
    }
}
class SameJobCycle {
    public ?self $c = null;
    public function __construct() {}
    public function __destruct() {}
}
class Marker {
    public ?self $cycle = null;
    public function __construct(public string $mode = '') {}
    public function __destruct() {
        global $db, $revived, $inner;
        switch ($this->mode ?? '') {
            case 'revive':
                $revived = $this;
                break;
            case 'fiber':
                $db->exec('SELECT 1');
                Fiber::suspend();
                $db->exec('SELECT 3');
                break;
            case 'outer':
                $db->exec('SELECT 1');
                $inner = null;
                $db->exec('SELECT 3');
                break;
            case 'inner':
                $db->exec('SELECT 2');
                break;
        }
    }
}
class FailedStart extends Marker {
    public function __construct() { throw new LogicException(); }
}
class StoppedEarly extends Marker {
    public function __destruct() { throw new LogicException(); }
}

$dir = $argv[1];
$db = new PDO('sqlite::memory:');

if (($argv[2] ?? '') === 'limited') {
    startJob($dir);
    $outer = new Marker('outer');
    $inner = new Marker('inner');
    unset($outer);
    $wd = stopJob($dir);
    check($wd['nodes_dropped'] > 0, 'force partial capture');
    check($wd['partial'] && events($wd) === [null, null, null], 'partial capture must keep SQL and withhold dtor_call');
    echo "LIMITED_OK";
    exit;
}

// 1. Prewarmed idle object, clone, and constructor replay
$old = new Marker();
startJob($dir);
$source = new Marker();
$a = stopJob($dir);
startJob($dir);
$source->__construct();
$clone = clone $source;
unset($old, $clone, $source);
$b = stopJob($dir);
check(origins($b) === [null, null, $a['capture']] && $b['live'] === 0, 'idle/clone/constructor replay');

// 2. newInstanceWithoutConstructor + manual __destruct() + later automatic __destruct()
$ref = new ReflectionClass(Marker::class);
$x = $ref->newInstanceWithoutConstructor();
startJob($dir);
$x->__construct();
$x->__destruct();
$weak = WeakReference::create($x);
$b = stopJob($dir);
check(origins($b) === [$b['capture']] && $weak->get() !== null, 'direct destructor call');
startJob($dir);
unset($x);
$c = stopJob($dir);
check(origins($c) === [$b['capture']] && !$weak->get(), 'automatic destructor');

// 3. Cycle GC across captures
gc_disable();
startJob($dir);
$cycle = new Marker();
$cycle->cycle = $cycle;
$weak = WeakReference::create($cycle);
unset($cycle);
$a = stopJob($dir);
check($weak->get() !== null, 'cycle must stay alive');
startJob($dir);
gc_collect_cycles();
$b = stopJob($dir);
gc_enable();
check(origins($b) === [$a['capture']] && !$weak->get() && !$b['live'], 'cross-capture cycle GC');

// 4. Resurrection across captures + weakref release
startJob($dir);
$x = new Marker('revive');
$weak = WeakReference::create($x);
$a = stopJob($dir);
startJob($dir);
unset($x);
$b = stopJob($dir);
check(origins($b) === [$a['capture']] && $weak->get() !== null && $b['live'] === 1, 'resurrection');
unset($revived);
check(!$weak->get(), 'weak table must not extend revived object lifetime');

// 5. Nested destructors
startJob($dir);
$outer = new Marker('outer');
$a = stopJob($dir);
startJob($dir);
$inner = new Marker('inner');
unset($outer);
$b = stopJob($dir);
check(origins($b) === [$a['capture'], $b['capture']] && events($b) === [1, 2, 1], 'nested destructors');

// 6. Fiber interleaving inside destructor
if (PHP_VERSION_ID >= 80400) {
    startJob($dir);
    $box = [new Marker('fiber')];
    $a = stopJob($dir);
    startJob($dir);
    $fiber = new Fiber(static function () use (&$box) { unset($box[0]); });
    $fiber->start();
    $db->exec('SELECT 2');
    $fiber->resume();
    $b = stopJob($dir);
    check(origins($b) === [$a['capture']] && events($b) === [1, null, 1], 'interleaved fiber SQL');
} else {
    startJob($dir);
    $box = [new Marker('inner')];
    $a = stopJob($dir);
    startJob($dir);
    $fiber = new Fiber(static function () use (&$box) { unset($box[0]); });
    $fiber->start();
    $db->exec('SELECT 3');
    $b = stopJob($dir);
    check(origins($b) === [$a['capture']] && events($b) === [1, null], 'fiber completion');
}

// 7. Handle reuse after idle release
startJob($dir);
$obj = new Marker();
stopJob($dir);
unset($obj);
startJob($dir);
$next = $ref->newInstanceWithoutConstructor();
unset($next);
$b = stopJob($dir);
check(origins($b) === [null], 'stale handle identity across idle release');

// 8. Discarded capture preserves survivor origin
startJob($dir);
$obj = new Marker();
zendtop_discard();
startJob($dir);
unset($obj);
$b = stopJob($dir);
check(origins($b) === [$b['capture'] - 1], 'discarded capture');

// 9. Throwing constructor and throwing destructor unwind cleanly
startJob($dir);
try { new FailedStart(); } catch (LogicException) {}
$x = new StoppedEarly();
try { unset($x); } catch (LogicException) {}
$db->exec('SELECT 4');
$wd = stopJob($dir);
check(!$wd['live'] && events($wd) === [null] && origins($wd) === [$wd['capture']], 'exception unwinding');

// 10. Inherited constructor on base without __destruct(), subclass with __destruct()
startJob($dir);
$sub = new SubWithDtor();
$a = stopJob($dir);
startJob($dir);
unset($sub);
$b = stopJob($dir);
check(origins($b) === [$a['capture']], 'inherited ctor from BaseNoDtor');

// 11. Same-job resurrection + unset + handle reuse
$refRev = new ReflectionClass(SameJobRevive::class);
startJob($dir);
$sjr = new SameJobRevive();
unset($sjr);
unset($holdSame);
$sjr2 = $refRev->newInstanceWithoutConstructor();
unset($sjr2);
$b = stopJob($dir);
check(origins($b) === [$b['capture'], null], 'same-job resurrection + handle reuse');

// 12. Same-job cycle GC + handle reuse
$refCyc = new ReflectionClass(SameJobCycle::class);
startJob($dir);
$sjc = new SameJobCycle();
$sjc->c = $sjc;
unset($sjc);
gc_collect_cycles();
$sjc2 = $refCyc->newInstanceWithoutConstructor();
unset($sjc2);
$b = stopJob($dir);
check(origins($b) === [$b['capture'], null] && $b['live'] === 0, 'same-job cycle GC + reuse');

// 13. Child::__destruct() -> parent::__destruct() -> resurrection -> handle reuse
$refPar = new ReflectionClass(ChildReviveAfterParent::class);
startJob($dir);
$cp = new ChildReviveAfterParent();
unset($cp);
unset($holdParent);
$cp2 = $refPar->newInstanceWithoutConstructor();
unset($cp2);
$b = stopJob($dir);
check(origins($b) === [$b['capture'], $b['capture'], null, null], 'child->parent->revive');

// 14. Hard bounds: 512 live objects & 128 destructor calls mark partial
startJob($dir);
$items = [];
for ($i = 0; $i < 513; ++$i) $items[] = new Marker();
$a = stopJob($dir);
check($a['partial'] && $a['live'] === 512 && $a['skipped'] === 1, 'live bound');
startJob($dir);
unset($items[512]);
$items = [];
$b = stopJob($dir);
check($b['partial'] && $b['live'] === 0 && count($b['calls']) === 128 && $b['skipped'] === 385 && origins($b)[0] === null, 'call bound');

// 15. 200 captures x 20 short-lived objects + 1 survivor
startJob($dir);
$survivor = new Marker();
$origin = stopJob($dir)['capture'];
for ($i = 0; $i < 200; ++$i) {
    startJob($dir);
    for ($n = 0; $n < 20; ++$n) {
        $tmp = new Marker();
        unset($tmp);
    }
    $wd = stopJob($dir);
    check($wd['live'] === 1 && origins($wd) === array_fill(0, 20, $wd['capture']), 'churn '.$i);
}
startJob($dir);
unset($survivor);
$wd = stopJob($dir);
check($wd['live'] === 0 && origins($wd) === [$origin], 'survivor');
echo "ALL_OK";
PHP);

        foreach ([0, 1] as $opcache) {
            [$rc, $out, $err] = self::runShell([
                PHP_BINARY,
                '-d', 'opcache.enable_cli='.$opcache,
                '-d', 'extension="'.self::extPath().'"',
                '-d', 'zendtop.worker=1',
                $script, $dir,
            ]);
            $this->assertSame(0, $rc, "OPcache={$opcache} failed: {$err}\n{$out}");
            $this->assertSame('ALL_OK', trim($out));

            [$rcLim, $outLim, $errLim] = self::runShell([
                PHP_BINARY,
                '-d', 'opcache.enable_cli='.$opcache,
                '-d', 'extension="'.self::extPath().'"',
                '-d', 'zendtop.worker=1',
                '-d', 'zendtop.max_nodes=3',
                $script, $dir, 'limited',
            ]);
            $this->assertSame(0, $rcLim, "limited OPcache={$opcache} failed: {$errLim}\n{$outLim}");
            $this->assertSame('LIMITED_OK', trim($outLim));
        }
    }

    public function testWorkerDestructorSqlAttributionSurfacesInTuiDiffHtmlAndStripsOnMerge(): void
    {
        if (!\extension_loaded('pdo_sqlite')) {
            $this->markTestSkipped('Requires pdo_sqlite');
        }

        $dir = $this->tmpDir().'/dtor-ui';
        mkdir($dir, 0700, true);
        $script = $dir.'/mixed_batches.php';
        file_put_contents($script, <<<'PHP'
<?php
declare(strict_types=1);

final class DeferredBuffer {
    /** @var list<string> */
    private array $items = [];
    public function __construct(private PDO $db) {}
    public function queue(string $val): void { $this->items[] = $val; }
    public function __destruct() {
        $stmt = $this->db->prepare('INSERT INTO buf_items (v) VALUES (?)');
        foreach ($this->items as $val) {
            $stmt->execute([$val]);
        }
    }
}

function dropSlot(array &$slots, int $idx): void {
    unset($slots[$idx]);
}

$dir = $argv[1];
$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE buf_items (v TEXT)');
$slots = [];

zendtop_start('job-1', $dir.'/job1.ztp');
$b1 = new DeferredBuffer($db);
for ($i = 0; $i < 7; $i++) $b1->queue('a'.$i);
$slots[] = $b1;
unset($b1);
zendtop_stop();

zendtop_start('job-2', $dir.'/job2.ztp');
$b2 = new DeferredBuffer($db);
for ($i = 0; $i < 3; $i++) $b2->queue('b'.$i);
$slots[] = $b2;
unset($b2);
foreach ([0, 1] as $idx) {
    dropSlot($slots, $idx);
}
zendtop_stop();
PHP);

        [$rc, , $err] = self::runShell([
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.worker=1', $script, $dir,
        ]);
        $this->assertSame(0, $rc, $err);

        $p1 = ProfileLoader::loadFile($dir.'/job1.ztp');
        $p2 = ProfileLoader::loadFile($dir.'/job2.ztp');

        $this->assertSame(1, $p1->workerCapture);
        $this->assertSame(1, $p1->workerDtorLive);
        $this->assertFalse($p1->workerDtorPartial);
        $this->assertSame(0, $p1->crossCaptureDtorSqlCount());

        $this->assertSame(2, $p2->workerCapture);
        $this->assertSame(0, $p2->workerDtorLive);
        $this->assertFalse($p2->workerDtorPartial);
        $this->assertCount(2, $p2->workerDtorCalls);
        // Both destructors share the exact same call-tree node (via dropSlot) yet separate 7 from capture #1 and 3 from capture #2
        $this->assertSame($p2->workerDtorCalls[1]->nodeId, $p2->workerDtorCalls[2]->nodeId);
        $this->assertSame(1, $p2->workerDtorCalls[1]->firstCtorCapture);
        $this->assertSame(2, $p2->workerDtorCalls[2]->firstCtorCapture);
        $this->assertSame(7, $p2->crossCaptureDtorSqlCount());

        $groups = $p2->sqlGroups();
        $this->assertCount(1, $groups);
        $note = $p2->sqlGroupDtorSummary($groups[0]);
        $this->assertSame('10 during DeferredBuffer::__destruct() · 7 from capture #1, 3 from this capture', $note);

        // TUI SQL Details panel renders the wrapped lifecycle note cleanly without clipping the capture origins
        $state = new AppState($p2, null, 'test', AppState::TAB_SQL);
        $tui = Ansi::strip(DashboardRenderer::renderFrame($state, 120, 30));
        $this->assertStringContainsString('Destruct', $tui);
        $this->assertStringContainsString('DeferredBuffer::__destruct()', $tui);
        $this->assertStringContainsString('capture #1', $tui);
        $this->assertStringContainsString('this capture', $tui);

        // ProfileDiff + MarkdownDiffExporter surface prior-capture destructor SQL change
        $diff = ProfileDiff::compare($p1, $p2);
        $md = MarkdownDiffExporter::export($diff);
        $this->assertStringContainsString('SQL during __destruct (prior capture ctor)', $md);
        $this->assertStringContainsString('0 -> 7', $md);

        // HTML exporter embeds the note and uses defined CSS variables
        $html = HtmlFlamegraphExporter::export($p2, $diff);
        $this->assertStringContainsString('7 from capture #1, 3 from this capture', $html);
        $this->assertStringNotContainsString('var(--amber)', $html);

        // Multi-process merge must strip per-process dtor_call and withhold worker_dtors
        $mergedPath = $dir.'/merged.ztp';
        $this->assertSame(2, ProfileLoader::mergeFilesToFile([$dir.'/job1.ztp', $dir.'/job2.ztp'], $mergedPath));
        $merged = ProfileLoader::loadFile($mergedPath);
        $this->assertSame(0, $merged->workerCapture);
        $this->assertSame([], $merged->workerDtorCalls);
        $this->assertFalse($merged->hasCompleteWorkerDtors());
        foreach ($merged->sqlEvents as $ev) {
            $this->assertSame(0, $ev->dtorCall);
        }
        $this->assertNull($merged->sqlGroupDtorSummary($merged->sqlGroups()[0]));

        // Destroying tracked objects after hitting max_nodes must never dereference freed pointers at stop()
        $maxNodesScript = $dir.'/max_nodes_dtor.php';
        file_put_contents($maxNodesScript, <<<'PHP'
<?php
final class Ephemeral {
    public function __construct(public string $pad) {}
    public function __destruct() {}
}
function fillNodes(int $n): void {
    if ($n > 0) fillNodes($n - 1);
}
$dir = $argv[1];
zendtop_start('cap-1', $dir.'/mn1.ztp');
$objs = [];
for ($i = 0; $i < 8; $i++) {
    $objs[] = new Ephemeral(str_repeat('x', 256));
}
fillNodes(10);
$objs = [];
$noise = array_fill(0, 200, str_repeat('y', 256));
unset($noise);
zendtop_stop();

zendtop_start('cap-2', $dir.'/mn2.ztp');
$fresh = new Ephemeral('ok');
unset($fresh);
zendtop_stop();
PHP);
        [$rcMn, , $errMn] = self::runShell([
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.worker=1', '-d', 'zendtop.max_nodes=4',
            $maxNodesScript, $dir,
        ]);
        $this->assertSame(0, $rcMn, $errMn);
        $mn1 = ProfileLoader::loadFile($dir.'/mn1.ztp');
        $this->assertTrue($mn1->workerDtorPartial);
        $this->assertSame(0, $mn1->workerDtorLive);
        $mn2 = ProfileLoader::loadFile($dir.'/mn2.ztp');
        $this->assertSame(0, $mn2->workerDtorLive);
    }

    public function testLeakAnalyzerHandlesPostGcLeaksTransientBuffersAndTop16RankingShifts(): void
    {
        $runLeaks = function (string $name, string $phpCode, string $flag = '--fail-on-leak'): array {
            $outDir = $this->tmpDir().'/leaks-'.$name;
            mkdir($outDir, 0700, true);
            $script = $this->tmpDir().'/worker-'.$name.'.php';
            file_put_contents($script, $phpCode);

            [$rc, , $err] = self::runShell([
                PHP_BINARY,
                '-d', 'extension="'.self::extPath().'"',
                '-d', 'zendtop.worker=1',
                '-d', 'zendtop.output_dir="'.$outDir.'"',
                '-d', 'zendtop.sample_rate=1',
                '-d', 'zendtop.min_wall_ms=0',
                $script,
            ]);
            $this->assertSame(0, $rc, "{$name}: {$err}");

            [$lrc, $lout, $lerr] = self::runShell([
                PHP_BINARY, self::binPath(), 'leaks', $outDir, '--json', $flag,
            ]);

            return [$lrc, json_decode($lout, true, 512, \JSON_THROW_ON_ERROR), $lerr];
        };

        // Issue #39: freeing 16 unrelated classes lets Permanent enter top_classes without any allocation growth.
        [$rc39, $rep39] = $runLeaks('ranking_shift', <<<'PHP'
<?php
class Permanent {}
for ($i = 0; $i < 20; $i++) {
    $registry[] = new Permanent();
}
for ($i = 0; $i < 16; $i++) {
    $class = "Batch{$i}";
    eval("class {$class} {}");
    for ($j = 0; $j < 21; $j++) {
        $batch[] = new $class();
    }
}
for ($job = 1; $job <= 5; $job++) {
    zendtop_start();
    if (3 === $job) {
        unset($batch);
    }
    $cycle = new stdClass();
    $cycle->self = $cycle;
    unset($cycle);
    gc_collect_cycles();
    zendtop_stop();
}
PHP);
        $this->assertSame(0, $rc39);
        $this->assertSame(\ZendTop\Profile\WorkerLeakAnalyzer::VERDICT_GC_COLLECTED, $rep39['workers'][0]['verdict']);
        $this->assertSame([], $rep39['workers'][0]['leakingClasses']);

        // Issue #38: temporary per-job response buffers freed after zendtop_stop() must stay stable.
        [$rc38, $rep38] = $runLeaks('transient_response', <<<'PHP'
<?php
for ($i = 0; $i < 10; ++$i) {
    zendtop_start();
    $response = str_repeat('x', 1048576);
    zendtop_stop();
    unset($response);
}
PHP);
        $this->assertSame(0, $rc38);
        $this->assertSame(\ZendTop\Profile\WorkerLeakAnalyzer::VERDICT_STABLE, $rep38['workers'][0]['verdict']);
        $this->assertSame(0, $rep38['workers'][0]['netBytes']);
        $this->assertSame(0, $rep38['workers'][0]['heapPerJob']);

        // Issue #38 analog for objects: transient per-job objects freed between jobs must not trigger monotonic class leak.
        [$rc38Obj, $rep38Obj] = $runLeaks('transient_objects', <<<'PHP'
<?php
class TransientDto {}
for ($i = 0; $i < 6; ++$i) {
    zendtop_start();
    $dtos = [];
    for ($j = 0; $j < 30; ++$j) {
        $dtos[] = new TransientDto();
    }
    zendtop_stop();
    unset($dtos);
}
PHP, '--fail-on-likely');
        $this->assertSame(0, $rc38Obj);
        $this->assertSame(\ZendTop\Profile\WorkerLeakAnalyzer::VERDICT_STABLE, $rep38Obj['workers'][0]['verdict']);

        // Issue #37: sustained retention starting after two early GC runs must fail both --fail-on-likely and --fail-on-leak.
        [$rc37, $rep37] = $runLeaks('early_gc_then_leak', <<<'PHP'
<?php
$keep = [];
for ($job = 1; $job <= 12; $job++) {
    zendtop_start("job-{$job}");
    if ($job >= 4) {
        $keep[] = str_repeat('x', 1048576);
    }
    if (2 === $job || 3 === $job) {
        $o = new stdClass();
        $o->self = $o;
        unset($o);
        gc_collect_cycles();
    }
    zendtop_stop();
}
PHP, '--fail-on-likely');
        $this->assertSame(1, $rc37);
        $this->assertSame(\ZendTop\Profile\WorkerLeakAnalyzer::VERDICT_PROVEN_LEAK, $rep37['workers'][0]['verdict']);
        $this->assertGreaterThan(8_000_000, $rep37['workers'][0]['netBytes']);

        // Issue #37 cyclic variant: uncollected cyclic growth after early GCs must at least report likely_leak.
        [$rc37Cyc, $rep37Cyc] = $runLeaks('early_gc_then_cycles', <<<'PHP'
<?php
class CyclicNode {
    public ?self $other = null;
    public string $pad;
    public function __construct() { $this->pad = str_repeat('c', 32768); }
}
for ($job = 1; $job <= 10; $job++) {
    zendtop_start("job-{$job}");
    if (2 === $job || 3 === $job) {
        $o = new stdClass();
        $o->self = $o;
        unset($o);
        gc_collect_cycles();
    }
    if ($job >= 4) {
        for ($i = 0; $i < 10; $i++) {
            $a = new CyclicNode();
            $b = new CyclicNode();
            $a->other = $b;
            $b->other = $a;
            unset($a, $b);
        }
    }
    zendtop_stop();
}
PHP, '--fail-on-likely');
        $this->assertSame(1, $rc37Cyc);
        $this->assertSame(\ZendTop\Profile\WorkerLeakAnalyzer::VERDICT_LIKELY_LEAK, $rep37Cyc['workers'][0]['verdict']);

        // Issue #100: a large transient payload freed between job 2 and job 3 must not hide a subsequent 1 MB/job leak.
        [$rc100, $rep100] = $runLeaks('transient_spike_then_leak', <<<'PHP'
<?php
$keep = [];
for ($job = 1; $job <= 12; $job++) {
    zendtop_start();
    if ($job >= 3) {
        $keep[] = str_repeat('x', 1048576);
    }
    $cycle = new stdClass();
    $cycle->self = $cycle;
    unset($cycle);
    gc_collect_cycles();
    if (2 === $job) {
        $payload = str_repeat('p', 16 * 1048576);
    }
    zendtop_stop();
    unset($payload);
}
PHP, '--fail-on-likely');
        $this->assertSame(1, $rc100);
        $this->assertSame(\ZendTop\Profile\WorkerLeakAnalyzer::VERDICT_PROVEN_LEAK, $rep100['workers'][0]['verdict']);
        $this->assertGreaterThan(8_000_000, $rep100['workers'][0]['netBytes']);
    }

    public function testMaxFilesPreservesNewestLowerPidCaptureInSameSecond(): void
    {
        if (!\function_exists('pcntl_fork')) {
            $this->markTestSkipped('pcntl extension not available');
        }

        $outDir = $this->tmpDir().'/max_files_race';
        mkdir($outDir, 0700, true);
        $script = $this->tmpDir().'/race.php';
        file_put_contents($script, <<<'PHP'
<?php
while (microtime(true) - time() > 0.1) {
    usleep(1000);
}
$pid = pcntl_fork();
if (0 === $pid) {
    for ($i = 0; $i < 200; ++$i) {
        zendtop_start('job');
        usleep(25);
        zendtop_stop();
    }
    exit(0);
}
pcntl_waitpid($pid, $status);
zendtop_start('checkout');
usleep(25);
$path = zendtop_stop();
echo json_encode(['path' => $path, 'exists' => is_string($path) && is_file($path)], JSON_THROW_ON_ERROR);
PHP);

        [$rc, $stdout, $err] = self::runShell([
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"',
            '-d', 'zendtop.worker=1', '-d', 'zendtop.output_dir="'.$outDir.'"', '-d', 'zendtop.max_files=200',
            $script,
        ]);
        $this->assertSame(0, $rc, $err);
        $res = json_decode(trim($stdout), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertTrue($res['exists'], 'Newest lower-PID capture was unexpectedly pruned: '.($res['path'] ?? ''));
        $this->assertCount(200, glob($outDir.'/*.ztp') ?: []);
    }
}
