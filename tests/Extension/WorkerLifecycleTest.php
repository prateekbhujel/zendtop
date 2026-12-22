<?php

declare(strict_types=1);

namespace ZendTop\Tests\Extension;

use ZendTop\Profile\ProfileLoader;
use ZendTop\Tests\TestCase;
use ZendTop\Tui\Ansi;
use ZendTop\Tui\WatchApp;
use ZendTop\Tui\WatchEntry;

final class WorkerLifecycleTest extends TestCase
{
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
}
