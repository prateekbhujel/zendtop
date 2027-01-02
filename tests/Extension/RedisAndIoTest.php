<?php

declare(strict_types=1);

namespace ZendTop\Tests\Extension;

use ZendTop\Cli\Application;
use ZendTop\Export\HtmlFlamegraphExporter;
use ZendTop\Export\MarkdownDiffExporter;
use ZendTop\Profile\Diagnostic;
use ZendTop\Profile\ProfileChecker;
use ZendTop\Profile\ProfileDiff;
use ZendTop\Profile\ProfileLoader;
use ZendTop\Profile\RedisGroup;
use ZendTop\Tests\TestCase;
use ZendTop\Tui\Ansi;
use ZendTop\Tui\App;
use ZendTop\Tui\AppState;
use ZendTop\Tui\DashboardRenderer;

final class RedisAndIoTest extends TestCase
{
    public function testHttpStreamsCaptureSanitizedUrlsSkipLocalFilesAndFlagTransactions(): void
    {
        $srvFile = $this->tmpDir().'/stream_srv.php';
        file_put_contents($srvFile, '<?php header("Content-Type: text/plain"); echo "OK";');
        $port = self::allocateFreePort();
        $nullDev = self::nullDevice();

        $srv = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", $srvFile],
            [0 => ['file', $nullDev, 'r'], 1 => ['file', $nullDev, 'w'], 2 => ['file', $nullDev, 'w']],
            $pipes,
        );

        try {
            $this->assertTrue(self::waitForPort($port));

            $client = $this->tmpDir().'/stream_client.php';
            $copyDst = $this->tmpDir().'/copied.txt';
            $out = $this->tmpDir().'/stream_client.ztp';
            $copyDstExport = var_export($copyDst, true);
            file_put_contents($client, <<<PHP
<?php
function runStreams(int \$port): void {
    // Local file open/read/copy must NOT appear as HTTP events.
    \$local = fopen(__FILE__, 'r');
    if (\$local) {
        fclose(\$local);
    }
    file(__FILE__);

    \$pdo = new PDO('sqlite::memory:');
    \$pdo->beginTransaction();
    \$fp = fopen("http://alice:supersecret@127.0.0.1:{\$port}/stream-tx?token=leak1#frag", 'r');
    if (\$fp) {
        stream_get_contents(\$fp);
        fclose(\$fp);
    }
    \$pdo->commit();

    ob_start();
    readfile("http://127.0.0.1:{\$port}/stream-readfile?secret=leak2");
    ob_end_clean();

    file("http://127.0.0.1:{\$port}/stream-file?secret=leak3");
    copy("http://127.0.0.1:{\$port}/stream-copy?secret=leak4", {$copyDstExport});
    get_headers("http://127.0.0.1:{\$port}/stream-headers?secret=leak5");
}
runStreams({$port});
PHP);

            [$code] = self::runShell([
                PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.output="'.$out.'"', $client,
            ]);
            $this->assertSame(0, $code);

            $raw = (string) file_get_contents($out);
            $this->assertStringNotContainsString('supersecret', $raw);
            $this->assertStringNotContainsString('leak1', $raw);
            $this->assertStringNotContainsString('leak2', $raw);
            $this->assertStringNotContainsString('leak5', $raw);

            $prof = ProfileLoader::loadFile($out);
            $this->assertSame(5, $prof->totalHttp);
            $this->assertCount(5, $prof->httpEvents);

            $tx = $prof->transactionHttpEvents();
            $this->assertCount(1, $tx);
            $this->assertSame("http://127.0.0.1:{$port}/stream-tx", $tx[0]->url);
            $this->assertSame('pdo', $tx[0]->txDriver);

            $urls = array_map(static fn ($ev): string => $ev->url, $prof->httpEvents);
            $this->assertContains("http://127.0.0.1:{$port}/stream-readfile", $urls);
            $this->assertContains("http://127.0.0.1:{$port}/stream-file", $urls);
            $this->assertContains("http://127.0.0.1:{$port}/stream-copy", $urls);
            $this->assertContains("http://127.0.0.1:{$port}/stream-headers", $urls);
        } finally {
            if (\is_resource($srv)) {
                proc_terminate($srv);
                proc_close($srv);
            }
        }
    }

    public function testRedisGroupingDiffMergeDiagnosticsTuiSummaryMarkdownAndHtml(): void
    {
        $srcFile = $this->tmpDir().'/ProductCache.php';
        file_put_contents($srcFile, "<?php\n// line 2\nclass ProductCache {\n    public function load(): void {\n        // redis call\n    }\n}\n");

        $directEvents = [];
        for ($i = 0; $i < 10; $i++) {
            $directEvents[] = [
                'cmd' => 'GET',
                'mode' => 'direct',
                'cmds' => 1,
                'keys' => 1,
                'start_ns' => 1_000_000 + $i * 500_000,
                'ns' => 400_000,
                'alloc' => 0,
                'caller' => 'ProductCache::load',
                'file' => $srcFile,
                'line' => 5,
                'node' => 1,
                'dtor_call' => 1,
            ];
        }
        $directEvents[] = [
            'cmd' => 'MULTI',
            'ops' => 'SET',
            'mode' => 'multi',
            'cmds' => 2,
            'keys' => 2,
            'failed' => true,
            'start_ns' => 7_000_000,
            'ns' => 600_000,
            'alloc' => 0,
            'caller' => 'ProductCache::save',
            'file' => $srcFile,
            'line' => 5,
            'node' => 1,
        ];
        $directEvents[] = [
            'cmd' => 'MULTI',
            'ops' => 'DEL',
            'mode' => 'multi',
            'cmds' => 1,
            'keys' => 1,
            'discarded' => true,
            'start_ns' => 8_000_000,
            'ns' => 200_000,
            'alloc' => 0,
            'caller' => 'ProductCache::abort',
            'file' => $srcFile,
            'line' => 5,
            'node' => 1,
        ];

        $directJson = json_encode([
            'version' => 1,
            'meta' => [
                'php_version' => PHP_VERSION,
                'sapi' => 'cli',
                'script' => 'products.php',
                'wall_ns' => 20_000_000,
                'peak_mem_bytes' => 2_000_000,
                'total_calls' => 20,
                'total_sql' => 1,
                'total_sql_ns' => 500_000,
                'total_http' => 0,
                'total_http_ns' => 0,
                'total_redis' => \count($directEvents),
                'redis_dropped' => 0,
                'total_redis_ns' => 4_800_000,
                'worker_dtors' => [
                    'capture' => 2,
                    'live' => 1,
                    'skipped' => 0,
                    'partial' => false,
                    'calls' => [['id' => 1, 'node' => 1, 'first_ctor' => 1]],
                ],
            ],
            'funcs' => [
                ['id' => 0, 'name' => '{main}', 'file' => $srcFile, 'line' => 1, 'internal' => false, 'calls' => 1, 'self_ns' => 1_000_000, 'incl_ns' => 20_000_000, 'self_alloc' => 0, 'incl_alloc' => 0],
                ['id' => 1, 'name' => 'ProductCache::__destruct', 'file' => $srcFile, 'line' => 4, 'internal' => false, 'calls' => 1, 'self_ns' => 500_000, 'incl_ns' => 5_000_000, 'self_alloc' => 0, 'incl_alloc' => 0],
            ],
            'nodes' => [
                ['id' => 0, 'parent' => -1, 'func' => 0, 'calls' => 1, 'self_ns' => 1_000_000, 'incl_ns' => 20_000_000, 'self_alloc' => 0, 'incl_alloc' => 0],
                ['id' => 1, 'parent' => 0, 'func' => 1, 'calls' => 1, 'self_ns' => 500_000, 'incl_ns' => 5_000_000, 'self_alloc' => 0, 'incl_alloc' => 0],
            ],
            'sql' => [
                ['sql' => 'SELECT id FROM products', 'driver' => 'mysql', 'start_ns' => 100_000, 'ns' => 500_000, 'alloc' => 0, 'caller' => 'ProductCache::load', 'file' => $srcFile, 'line' => 4, 'node' => 1],
            ],
            'http' => [],
            'redis' => $directEvents,
        ], \JSON_THROW_ON_ERROR);

        $pipeJson = json_encode([
            'version' => 1,
            'meta' => [
                'php_version' => PHP_VERSION,
                'sapi' => 'cli',
                'script' => 'products.php',
                'wall_ns' => 8_000_000,
                'peak_mem_bytes' => 1_800_000,
                'total_calls' => 10,
                'total_sql' => 1,
                'total_sql_ns' => 500_000,
                'total_http' => 0,
                'total_http_ns' => 0,
                'total_redis' => 1,
                'redis_dropped' => 0,
                'total_redis_ns' => 700_000,
            ],
            'funcs' => [
                ['id' => 0, 'name' => '{main}', 'file' => $srcFile, 'line' => 1, 'internal' => false, 'calls' => 1, 'self_ns' => 1_000_000, 'incl_ns' => 8_000_000, 'self_alloc' => 0, 'incl_alloc' => 0],
            ],
            'nodes' => [
                ['id' => 0, 'parent' => -1, 'func' => 0, 'calls' => 1, 'self_ns' => 1_000_000, 'incl_ns' => 8_000_000, 'self_alloc' => 0, 'incl_alloc' => 0],
            ],
            'sql' => [
                ['sql' => 'SELECT id FROM products', 'driver' => 'mysql', 'start_ns' => 100_000, 'ns' => 500_000, 'alloc' => 0, 'caller' => 'ProductCache::load', 'file' => $srcFile, 'line' => 4, 'node' => 0],
            ],
            'http' => [],
            'redis' => [
                ['cmd' => 'PIPELINE', 'ops' => 'GET', 'mode' => 'pipeline', 'cmds' => 10, 'keys' => 10, 'start_ns' => 1_000_000, 'ns' => 700_000, 'alloc' => 0, 'caller' => 'ProductCache::load', 'file' => $srcFile, 'line' => 5, 'node' => 0],
            ],
        ], \JSON_THROW_ON_ERROR);

        $mgetJson = json_encode([
            'version' => 1,
            'meta' => [
                'php_version' => PHP_VERSION,
                'sapi' => 'cli',
                'script' => 'products.php',
                'wall_ns' => 6_000_000,
                'peak_mem_bytes' => 1_700_000,
                'total_calls' => 8,
                'total_sql' => 0,
                'total_sql_ns' => 0,
                'total_http' => 0,
                'total_http_ns' => 0,
                'total_redis' => 1,
                'redis_dropped' => 0,
                'total_redis_ns' => 450_000,
            ],
            'funcs' => [],
            'nodes' => [],
            'sql' => [],
            'http' => [],
            'redis' => [
                ['cmd' => 'MGET', 'mode' => 'direct', 'cmds' => 1, 'keys' => 10, 'start_ns' => 1_000_000, 'ns' => 450_000, 'alloc' => 0, 'caller' => 'ProductCache::load', 'file' => $srcFile, 'line' => 5, 'node' => -1],
            ],
        ], \JSON_THROW_ON_ERROR);

        $legacyJson = json_encode([
            'version' => 1,
            'meta' => ['wall_ns' => 10_000_000, 'peak_mem_bytes' => 1_000_000, 'total_sql' => 0, 'total_http' => 0],
            'funcs' => [],
            'nodes' => [],
            'sql' => [],
            'http' => [],
        ], \JSON_THROW_ON_ERROR);

        $pDirect = ProfileLoader::fromJson($directJson, 'direct.ztp');
        $pPipe = ProfileLoader::fromJson($pipeJson, 'pipe.ztp');
        $pMget = ProfileLoader::fromJson($mgetJson, 'mget.ztp');
        $pLegacy = ProfileLoader::fromJson($legacyJson, 'legacy.ztp');

        $this->assertTrue($pDirect->redisTracked);
        $this->assertFalse($pLegacy->redisTracked);
        $this->assertSame(1, $pDirect->redisLoopCount());
        $this->assertSame(0, $pPipe->redisLoopCount());
        $this->assertSame(0, $pMget->redisLoopCount());

        $groups = $pDirect->redisGroups();
        $this->assertCount(3, $groups);
        $this->assertSame(RedisGroup::SEVERITY_LOOP, $groups[0]->severity);
        $this->assertSame('GET (10 keys)', $groups[0]->summaryLabel());
        $this->assertStringContainsString('10 during ProductCache::__destruct() · constructor observed in capture #1', (string) $pDirect->redisGroupDtorSummary($groups[0]));
        $this->assertSame(RedisGroup::SEVERITY_FAIL, $groups[1]->severity);
        $this->assertStringContainsString('[FAILED]', $groups[1]->summaryLabel());
        $this->assertStringContainsString('[DISCARDED]', $groups[2]->summaryLabel());

        $this->assertSame('PIPELINE (10 GET · 10 keys)', $pPipe->redisGroups()[0]->summaryLabel());
        $this->assertSame('MGET (10 keys)', $pMget->redisGroups()[0]->summaryLabel());

        // Diagnostics surface Redis loop and Overview Enter jumps to Redis row in I/O tab.
        $rdsDiags = array_values(array_filter($pDirect->diagnostics(), static fn (Diagnostic $d): bool => Diagnostic::KIND_REDIS === $d->kind));
        $this->assertCount(1, $rdsDiags);
        $this->assertSame(0, $rdsDiags[0]->redisGroupIndex);

        $state = new AppState($pDirect, ProfileDiff::compare($pDirect, $pPipe));
        $state->tab = AppState::TAB_OVERVIEW;
        $app = new App(self::dummyDriver());
        $this->assertTrue($app->handleKey($state, 'enter', 100, 30));
        $this->assertSame(AppState::TAB_SQL, $state->tab);
        $this->assertSame(1, $state->sqlCursor); // 1 SQL group + index 0 Redis group

        // TUI renders Redis I/O row, details, dtor attribution, and Diff cleanly at 80x22 and 120x32.
        $ioFrame = Ansi::strip(DashboardRenderer::renderFrame($state, 120, 32));
        $this->assertStringContainsString('Redis · direct', $ioFrame);
        $this->assertStringContainsString('GET (10 keys)', $ioFrame);
        $this->assertStringContainsString('Destruct', $ioFrame);
        $this->assertStringContainsString('capture #1', $ioFrame);

        $ioCompact = Ansi::strip(DashboardRenderer::renderFrame($state, 80, 22));
        $this->assertStringContainsString('Redis · direct', $ioCompact);

        $state->tab = AppState::TAB_DIFF;
        $diffFrame = Ansi::strip(DashboardRenderer::renderFrame($state, 120, 32));
        $this->assertStringContainsString('Redis Calls', $diffFrame);
        $this->assertStringContainsString('Redis pipeline batches', $diffFrame);

        // Diffs accurately show direct -> pipeline -> MGET shifts, while legacy vs new stays quiet.
        $d1 = ProfileDiff::compare($pDirect, $pPipe);
        $map1 = [];
        foreach ($d1->workChanges as $c) {
            $map1[$c['label']] = [$c['before'], $c['after']];
        }
        $this->assertSame([10, 0], $map1['Redis direct commands'] ?? null);
        $this->assertSame([0, 1], $map1['Redis pipeline batches'] ?? null);
        $this->assertSame([0, 10], $map1['Redis pipelined commands'] ?? null);
        $this->assertSame([2, 0], $map1['Redis failed/discarded batches'] ?? null);

        $d2 = ProfileDiff::compare($pPipe, $pMget);
        $map2 = [];
        foreach ($d2->workChanges as $c) {
            $map2[$c['label']] = [$c['before'], $c['after']];
        }
        $this->assertSame([0, 1], $map2['Redis direct commands'] ?? null);
        $this->assertSame([1, 0], $map2['Redis pipeline batches'] ?? null);
        $this->assertSame([10, 0], $map2['Redis pipelined commands'] ?? null);
        $this->assertSame([0, 1], $map2['Redis multi-key ops'] ?? null);

        $dLegacy = ProfileDiff::compare($pLegacy, $pPipe);
        $this->assertSame([], $dLegacy->workChanges);

        // Markdown and HTML exporters include Redis metrics, tables, and waterfall events.
        $md = MarkdownDiffExporter::export($d1);
        $this->assertStringContainsString('| Redis Calls |', $md);
        $this->assertStringContainsString('`Redis pipeline batches` 0 -> 1', $md);

        $html = HtmlFlamegraphExporter::export($pDirect, $d1);
        $this->assertStringContainsString('<span>redis <b>12</b>', $html);
        $this->assertStringContainsString('GET (10 keys)', $html);
        $this->assertStringContainsString('Redis pipeline batches', $html);
        $this->assertStringContainsString('"kind":"redis"', $html);
        $this->assertStringNotContainsString('var(--amber)', $html);

        // Multi-process merge preserves process isolation (5 procs x 1 GET is NOT a Redis loop) and strips dtor_call.
        $childFiles = [];
        for ($p = 0; $p < 5; $p++) {
            $f = $this->tmpDir()."/child_{$p}.ztp";
            file_put_contents($f, json_encode([
                'version' => 1,
                'meta' => [
                    'request_start_ns' => 1_000_000 + $p * 2_000_000,
                    'wall_ns' => 1_000_000,
                    'total_redis' => 1,
                    'total_redis_ns' => 200_000,
                ],
                'funcs' => [['id' => 0, 'name' => '{main}', 'file' => $srcFile, 'line' => 1, 'internal' => false, 'calls' => 1, 'self_ns' => 1_000_000, 'incl_ns' => 1_000_000]],
                'nodes' => [['id' => 0, 'parent' => -1, 'func' => 0, 'calls' => 1, 'self_ns' => 1_000_000, 'incl_ns' => 1_000_000]],
                'sql' => [],
                'http' => [],
                'redis' => [[
                    'cmd' => 'GET',
                    'mode' => 'direct',
                    'cmds' => 1,
                    'keys' => 1,
                    'start_ns' => 100_000,
                    'ns' => 200_000,
                    'alloc' => 0,
                    'caller' => 'ProductCache::load',
                    'file' => $srcFile,
                    'line' => 5,
                    'node' => 0,
                    'dtor_call' => 1,
                ]],
            ], \JSON_THROW_ON_ERROR));
            $childFiles[] = $f;
        }
        $mergedPath = $this->tmpDir().'/merged_redis.ztp';
        $this->assertSame(5, ProfileLoader::mergeFilesToFile($childFiles, $mergedPath));
        $merged = ProfileLoader::loadFile($mergedPath);
        $this->assertSame(5, $merged->totalRedis);
        $this->assertSame(0, $merged->redisLoopCount());
        $this->assertSame(0, $merged->redisEvents[0]->dtorCall);
        $this->assertSame(0, $merged->redisEvents[0]->process);
        $this->assertSame(4, $merged->redisEvents[4]->process);
        $this->assertGreaterThan($merged->redisEvents[0]->startNs, $merged->redisEvents[4]->startNs);
    }

    public function testDriverSpecificTransactionLabelsForMysqliPgsqlAndMixed(): void
    {
        $makeProfile = static function (array $httpEvents): \ZendTop\Profile\Profile {
            return ProfileLoader::fromJson(json_encode([
                'version' => 1,
                'meta' => [
                    'wall_ns' => 10_000_000,
                    'peak_mem_bytes' => 1_000_000,
                    'pdo_transactions' => true,
                    'db_transactions' => true,
                    'total_http' => \count($httpEvents),
                    'total_http_ns' => \count($httpEvents) * 5_000_000,
                ],
                'funcs' => [],
                'nodes' => [],
                'sql' => [],
                'http' => $httpEvents,
            ], \JSON_THROW_ON_ERROR));
        };

        $clean = $makeProfile([]);
        $my = $makeProfile([[
            'url' => 'https://api.example.com/charge',
            'tx_driver' => 'mysqli',
            'start_ns' => 1_000_000,
            'ns' => 5_000_000,
            'alloc' => 0,
            'caller' => 'Billing::charge',
            'file' => '/app/Billing.php',
            'line' => 42,
        ]]);
        $pg = $makeProfile([[
            'url' => 'https://api.example.com/charge',
            'tx_driver' => 'pgsql',
            'start_ns' => 1_000_000,
            'ns' => 5_000_000,
            'alloc' => 0,
            'caller' => 'Billing::charge',
            'file' => '/app/Billing.php',
            'line' => 42,
        ]]);
        $mixed = $makeProfile([
            ['url' => 'https://api.example.com/a', 'in_pdo_tx' => true, 'start_ns' => 1_000_000, 'ns' => 5_000_000, 'alloc' => 0, 'caller' => 'Billing::a', 'file' => '/app/Billing.php', 'line' => 10],
            ['url' => 'https://api.example.com/b', 'tx_driver' => 'mysqli', 'start_ns' => 7_000_000, 'ns' => 5_000_000, 'alloc' => 0, 'caller' => 'Billing::b', 'file' => '/app/Billing.php', 'line' => 20],
        ]);

        $this->assertSame('mysqli', $my->transactionDriverLabel());
        $this->assertSame('pgsql', $pg->transactionDriverLabel());
        $this->assertSame('DB', $mixed->transactionDriverLabel());

        $this->assertSame('1 HTTP call in mysqli transaction', $my->diagnostics()[0]->title);
        $this->assertSame('1 HTTP call in pgsql transaction', $pg->diagnostics()[0]->title);
        $this->assertSame('2 HTTP calls in DB transaction', $mixed->diagnostics()[0]->title);

        $diffMy = ProfileDiff::compare($clean, $my);
        $this->assertSame('HTTP in mysqli transaction', $diffMy->workChanges[0]['label']);
        $diffPg = ProfileDiff::compare($clean, $pg);
        $this->assertSame('HTTP in pgsql transaction', $diffPg->workChanges[0]['label']);

        $htmlMy = HtmlFlamegraphExporter::export($my, $diffMy);
        $this->assertStringContainsString('"txLabel":"mysqli"', $htmlMy);
        $this->assertStringContainsString('HTTP in mysqli transaction', $htmlMy);
    }

    public function testPartialRedisCaptureNotesAndWorkerDtorSuppression(): void
    {
        $partial = ProfileLoader::fromJson(json_encode([
            'version' => 1,
            'meta' => [
                'wall_ns' => 10_000_000,
                'peak_mem_bytes' => 1_000_000,
                'total_redis' => 1,
                'redis_dropped' => 2,
                'total_redis_ns' => 100_000,
                'worker_dtors' => ['capture' => 2, 'live' => 0, 'skipped' => 0, 'partial' => false, 'calls' => []],
            ],
            'funcs' => [],
            'nodes' => [],
            'sql' => [],
            'http' => [],
            'redis' => [
                ['cmd' => 'GET', 'mode' => 'direct', 'cmds' => 1, 'keys' => 1, 'start_ns' => 0, 'ns' => 100_000, 'alloc' => 0, 'caller' => '{main}', 'file' => '', 'line' => 0],
            ],
        ], \JSON_THROW_ON_ERROR), 'partial.ztp');

        $this->assertFalse($partial->hasCompleteWorkerDtors());
        $res = ProfileChecker::evaluate($partial, ['max_wall_ns' => 50_000_000]);
        $this->assertStringContainsString('2 Redis', $res['notes'][0]);
        $this->assertSame([], ProfileDiff::compare($partial, $partial)->workChanges);

        $out = $this->tmpDir().'/partial.ztp';
        file_put_contents($out, json_encode([
            'version' => 1,
            'meta' => ['wall_ns' => 10_000_000, 'peak_mem_bytes' => 1_000_000, 'total_redis' => 1, 'redis_dropped' => 2, 'total_redis_ns' => 100_000],
            'funcs' => [],
            'nodes' => [],
            'sql' => [],
            'http' => [],
            'redis' => [
                ['cmd' => 'PIPELINE', 'ops' => 'GET', 'mode' => 'pipeline', 'cmds' => 8, 'keys' => 8, 'start_ns' => 0, 'ns' => 100_000, 'alloc' => 0, 'caller' => 'Cache::getMany', 'file' => '/app/Cache.php', 'line' => 12],
            ],
        ], \JSON_THROW_ON_ERROR));
        [$code, $stdout] = self::runShell([PHP_BINARY, self::binPath(), 'view', $out, '--summary']);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('Redis: 1', $stdout);
        $this->assertStringContainsString('2 Redis events', $stdout);
        $this->assertStringContainsString('[PIPE]', $stdout);
        $this->assertStringContainsString('PIPELINE (8 GET · 8 keys)', $stdout);
    }

    public function testRedisStreamsConsumerGroupEventsBlockingTimeoutVsFailureAndOptInFlag(): void
    {
        $workerFile = $this->tmpDir().'/StreamWorker.php';
        file_put_contents($workerFile, "<?php\nclass StreamWorker {\n    public function poll(): void {}\n}\n");

        // 6 blocking XREADGROUP timeouts (250ms each, > 10ms slow & >= 5 loop threshold)
        // must classify as SEVERITY_TIMEOUT, never FAIL, SLOW, or LOOP.
        $events = [];
        for ($i = 0; $i < 6; $i++) {
            $events[] = [
                'cmd' => 'XREADGROUP',
                'mode' => 'direct',
                'cmds' => 1,
                'keys' => 1,
                'timed_out' => true,
                'start_ns' => 1_000_000 + $i * 260_000_000,
                'ns' => 250_000_000,
                'alloc' => 0,
                'caller' => 'StreamWorker::poll',
                'file' => $workerFile,
                'line' => 3,
                'node' => 0,
            ];
        }
        $events[] = [
            'cmd' => 'XREADGROUP',
            'mode' => 'direct',
            'cmds' => 1,
            'keys' => 2,
            'failed' => true,
            'start_ns' => 1_600_000_000,
            'ns' => 1_200_000,
            'alloc' => 0,
            'caller' => 'StreamWorker::poll',
            'file' => $workerFile,
            'line' => 3,
            'node' => 0,
        ];
        $events[] = [
            'cmd' => 'XPENDING',
            'mode' => 'direct',
            'cmds' => 1,
            'keys' => 1,
            'start_ns' => 1_602_000_000,
            'ns' => 400_000,
            'alloc' => 0,
            'caller' => 'StreamWorker::poll',
            'file' => $workerFile,
            'line' => 3,
            'node' => 0,
        ];
        $events[] = [
            'cmd' => 'XACK',
            'mode' => 'direct',
            'cmds' => 1,
            'keys' => 1,
            'start_ns' => 1_603_000_000,
            'ns' => 300_000,
            'alloc' => 0,
            'caller' => 'StreamWorker::poll',
            'file' => $workerFile,
            'line' => 3,
            'node' => 0,
        ];

        $ztpPath = $this->tmpDir().'/streams.ztp';
        file_put_contents($ztpPath, json_encode([
            'version' => 1,
            'meta' => [
                'php_version' => PHP_VERSION,
                'sapi' => 'cli',
                'script' => 'StreamWorker.php',
                'wall_ns' => 1_700_000_000,
                'peak_mem_bytes' => 2_000_000,
                'total_calls' => 10,
                'total_sql' => 0,
                'total_http' => 0,
                'total_redis' => \count($events),
                'total_redis_ns' => 1_501_900_000,
            ],
            'funcs' => [['id' => 0, 'name' => 'StreamWorker::poll', 'file' => $workerFile, 'line' => 3, 'internal' => false, 'calls' => 1, 'self_ns' => 10_000_000, 'incl_ns' => 1_700_000_000]],
            'nodes' => [['id' => 0, 'parent' => -1, 'func' => 0, 'calls' => 1, 'self_ns' => 10_000_000, 'incl_ns' => 1_700_000_000]],
            'sql' => [],
            'http' => [],
            'redis' => $events,
        ], \JSON_THROW_ON_ERROR));

        $profile = ProfileLoader::loadFile($ztpPath);
        $groups = $profile->redisGroups();
        $this->assertCount(4, $groups);

        $byLabel = [];
        foreach ($groups as $g) {
            $byLabel[$g->summaryLabel()] = $g;
        }
        $this->assertTrue(isset($byLabel['XREADGROUP [FAILED] (2 keys)']));
        $this->assertSame(RedisGroup::SEVERITY_FAIL, $byLabel['XREADGROUP [FAILED] (2 keys)']->severity);
        $this->assertTrue(isset($byLabel['XREADGROUP [TIMEOUT] (6 keys)']));
        $this->assertSame(RedisGroup::SEVERITY_TIMEOUT, $byLabel['XREADGROUP [TIMEOUT] (6 keys)']->severity);
        $this->assertTrue($byLabel['XREADGROUP [TIMEOUT] (6 keys)']->timedOut);
        $this->assertFalse($byLabel['XREADGROUP [TIMEOUT] (6 keys)']->failed);
        $this->assertTrue(isset($byLabel['XPENDING (1 key)']));
        $this->assertSame(RedisGroup::SEVERITY_OK, $byLabel['XPENDING (1 key)']->severity);
        $this->assertTrue(isset($byLabel['XACK (1 key)']));
        $this->assertSame(RedisGroup::SEVERITY_OK, $byLabel['XACK (1 key)']->severity);

        // Diagnostics flag only the failed read, NOT the blocking timeouts.
        $rdsDiags = array_values(array_filter($profile->diagnostics(), static fn (Diagnostic $d): bool => Diagnostic::KIND_REDIS === $d->kind));
        $this->assertCount(1, $rdsDiags);
        $this->assertStringContainsString('FAILED', $rdsDiags[0]->title);

        // Summary shows [WAIT] for blocking timeouts and [FAIL] for errors; --tab=sql lists all 4 commands.
        [$rcSum, $sumOut] = self::runShell([PHP_BINARY, self::binPath(), 'view', $ztpPath, '--summary']);
        $this->assertSame(0, $rcSum);
        $this->assertStringContainsString('[WAIT]', $sumOut);
        $this->assertStringContainsString('XREADGROUP [TIMEOUT]', $sumOut);
        $this->assertStringContainsString('[FAIL]', $sumOut);
        $this->assertStringContainsString('XREADGROUP [FAILED]', $sumOut);

        [$rcTab, $tabOut] = self::runShell([PHP_BINARY, self::binPath(), 'view', $ztpPath, '--tab=sql']);
        $this->assertSame(0, $rcTab);
        $this->assertStringContainsString('XPENDING (1 key)', $tabOut);
        $this->assertStringContainsString('XACK (1 key)', $tabOut);

        [$rcJson, $jsonOut] = self::runShell([PHP_BINARY, self::binPath(), 'view', $ztpPath, '--json']);
        $this->assertSame(0, $rcJson);
        $parsed = json_decode($jsonOut, true, 64, \JSON_THROW_ON_ERROR);
        $timeoutRows = array_values(array_filter($parsed['redis_groups'], static fn (array $r): bool => true === ($r['timed_out'] ?? false)));
        $this->assertCount(1, $timeoutRows);
        $this->assertSame('timeout', $timeoutRows[0]['severity']);

        // TUI I/O tab renders WAIT badge and blocking timeout description.
        $state = new AppState($profile);
        $state->tab = AppState::TAB_SQL;
        $state->sqlCursor = 1; // index 0 = FAIL, index 1 = TIMEOUT
        $frame = Ansi::strip(DashboardRenderer::renderFrame($state, 120, 32));
        $this->assertStringContainsString('WAIT', $frame);
        $this->assertStringContainsString('blocking read timeout (no messages)', $frame);

        // HTML export includes timedOut metadata, WAIT badge logic, and [TIMEOUT] waterfall label.
        $html = HtmlFlamegraphExporter::export($profile);
        $this->assertStringContainsString('"timedOut":true', $html);
        $this->assertStringContainsString('XREADGROUP [TIMEOUT]', $html);

        // Multi-process merge preserves timed_out flag.
        $mergedPath = $this->tmpDir().'/streams-merged.ztp';
        $this->assertSame(1, ProfileLoader::mergeFilesToFile([$ztpPath], $mergedPath));
        $merged = ProfileLoader::loadFile($mergedPath);
        $this->assertTrue($merged->redisEvents[0]->timedOut);

        // CLI --redis-streams enables zendtop.redis_streams=1 while default keeps it off.
        [$rcDef, $outDef] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--summary', '--',
            PHP_BINARY, '-r', 'echo "RS=".ini_get("zendtop.redis_streams").PHP_EOL;',
        ]);
        $this->assertSame(0, $rcDef);
        $this->assertStringContainsString('RS=0', $outDef);

        [$rcOpt, $outOpt] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--summary', '--redis-streams', '--',
            PHP_BINARY, '-r', 'echo "RS=".ini_get("zendtop.redis_streams").PHP_EOL;',
        ]);
        $this->assertSame(0, $rcOpt);
        $this->assertStringContainsString('RS=1', $outOpt);
    }

    public function testLivePhpRedisStreamsOptInAndTimeoutVsFailure(): void
    {
        if (!\extension_loaded('redis')) {
            $this->markTestSkipped('phpredis extension not installed');
        }

        $mockServer = $this->tmpDir().'/mock_redis.php';
        $port = self::allocateFreePort();
        file_put_contents($mockServer, <<<PHP
<?php
\$srv = stream_socket_server('tcp://127.0.0.1:{$port}', \$errno, \$errstr);
if (!\$srv) { exit(1); }
stream_set_timeout(\$srv, 5);
\$readResp = static function (\$conn): ?array {
    \$line = fgets(\$conn);
    if (false === \$line) return null;
    if ('*' !== \$line[0]) return [trim(\$line)];
    \$n = (int) substr(\$line, 1);
    \$args = [];
    for (\$i = 0; \$i < \$n; \$i++) {
        \$lenLine = fgets(\$conn);
        if (false === \$lenLine) return null;
        \$len = (int) substr(\$lenLine, 1);
        \$data = '';
        while (strlen(\$data) < \$len + 2) {
            \$chunk = fread(\$conn, (\$len + 2) - strlen(\$data));
            if (false === \$chunk || '' === \$chunk) return null;
            \$data .= \$chunk;
        }
        \$args[] = substr(\$data, 0, \$len);
    }
    return \$args;
};
\$bulk = static fn (string \$s): string => '\$'.strlen(\$s)."\\r\\n".\$s."\\r\\n";
while (\$conn = @stream_socket_accept(\$srv, 4)) {
    while (null !== (\$cmd = \$readResp(\$conn))) {
        \$op = strtoupper(\$cmd[0] ?? '');
        if ('XADD' === \$op) {
            fwrite(\$conn, \$bulk('1-0'));
        } elseif ('XREAD' === \$op) {
            // Blocking XREAD times out with nil multibulk; non-blocking returns one message.
            if (in_array('BLOCK', \$cmd, true)) {
                fwrite(\$conn, "*-1\\r\\n");
            } else {
                fwrite(\$conn, "*1\\r\\n*2\\r\\n".\$bulk('secret-stream')."*1\\r\\n*2\\r\\n".\$bulk('1-0')."*2\\r\\n".\$bulk('payload').\$bulk('secret-value'));
            }
        } elseif ('XREADGROUP' === \$op) {
            \$group = \$cmd[2] ?? '';
            if ('missing-group' === \$group) {
                fwrite(\$conn, "-NOGROUP No such key or consumer group\\r\\n");
            } elseif (in_array('BLOCK', \$cmd, true) && 'idle-consumer' === (\$cmd[3] ?? '')) {
                fwrite(\$conn, "*-1\\r\\n");
            } else {
                fwrite(\$conn, "*1\\r\\n*2\\r\\n".\$bulk('secret-stream')."*1\\r\\n*2\\r\\n".\$bulk('1-0')."*2\\r\\n".\$bulk('payload').\$bulk('secret-value'));
            }
        } elseif ('XPENDING' === \$op) {
            fwrite(\$conn, "*4\\r\\n:1\\r\\n".\$bulk('1-0').\$bulk('1-0')."*1\\r\\n*2\\r\\n".\$bulk('secret-worker').\$bulk('1'));
        } elseif ('XACK' === \$op) {
            \$id = \$cmd[3] ?? '';
            fwrite(\$conn, '0-0' === \$id ? ":0\\r\\n" : ":1\\r\\n");
        } else {
            fwrite(\$conn, "+OK\\r\\n");
        }
    }
    fclose(\$conn);
}
PHP);

        $nullDev = self::nullDevice();
        $proc = proc_open([PHP_BINARY, $mockServer], [0 => ['file', $nullDev, 'r'], 1 => ['file', $nullDev, 'w'], 2 => ['file', $nullDev, 'w']], $pipes);

        try {
            $this->assertTrue(self::waitForPort($port));
            $client = $this->tmpDir().'/stream_client_redis.php';
            file_put_contents($client, <<<PHP
<?php
\$r = new Redis();
\$r->connect('127.0.0.1', {$port}, 2.0);
\$r->xAdd('secret-stream', '*', ['payload' => 'secret-value']);
\$r->xRead(['secret-stream' => '0-0'], 1);
\$r->xRead(['secret-stream' => '$'], 1, 50);
\$r->xReadGroup('secret-group', 'secret-worker', ['secret-stream' => '>'], 1, 50);
\$r->xReadGroup('secret-group', 'idle-consumer', ['secret-stream' => '>'], 1, 50);
try {
    \$r->xReadGroup('missing-group', 'secret-worker', ['secret-stream' => '>'], 1, 50);
} catch (Throwable) {
}
\$r->xPending('secret-stream', 'secret-group');
\$r->xAck('secret-stream', 'secret-group', ['1-0']);
\$r->xAck('secret-stream', 'secret-group', ['0-0']);
PHP);

            // Default (opt-in OFF): XADD and XREAD captured, consumer group commands skipped.
            $offOut = $this->tmpDir().'/redis_streams_off.ztp';
            [$rcOff, $outOff, $errOff] = self::runShell([
                PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.output="'.$offOut.'"', $client,
            ]);
            $this->assertSame(0, $rcOff, $errOff."\n".$outOff);
            $offProf = ProfileLoader::loadFile($offOut);
            $offCmds = array_map(static fn ($e): string => $e->cmd, $offProf->redisEvents);
            $this->assertSame(['XADD', 'XREAD', 'XREAD'], $offCmds);

            // Opt-in ON: XREADGROUP, XPENDING, XACK captured, timeouts vs failures separated, no sensitive strings stored.
            $onOut = $this->tmpDir().'/redis_streams_on.ztp';
            [$rcOn, $outOn, $errOn] = self::runShell([
                PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.redis_streams=1', '-d', 'zendtop.output="'.$onOut.'"', $client,
            ]);
            $this->assertSame(0, $rcOn, $errOn."\n".$outOn);
            $rawOn = (string) file_get_contents($onOut);
            $this->assertStringNotContainsString('secret-stream', $rawOn);
            $this->assertStringNotContainsString('secret-group', $rawOn);
            $this->assertStringNotContainsString('secret-worker', $rawOn);
            $this->assertStringNotContainsString('secret-value', $rawOn);

            $onProf = ProfileLoader::loadFile($onOut);
            $onCmds = array_map(static fn ($e): string => $e->cmd, $onProf->redisEvents);
            $this->assertSame(['XADD', 'XREAD', 'XREAD', 'XREADGROUP', 'XREADGROUP', 'XREADGROUP', 'XPENDING', 'XACK', 'XACK'], $onCmds);

            // XREAD non-blocking: ok; XREAD blocking empty: timed_out.
            $this->assertFalse($onProf->redisEvents[1]->timedOut);
            $this->assertFalse($onProf->redisEvents[1]->failed);
            $this->assertTrue($onProf->redisEvents[2]->timedOut);
            $this->assertFalse($onProf->redisEvents[2]->failed);

            // XREADGROUP delivered: ok; idle blocking: timed_out; NOGROUP: failed (NOT timed_out).
            $this->assertFalse($onProf->redisEvents[3]->timedOut);
            $this->assertFalse($onProf->redisEvents[3]->failed);
            $this->assertTrue($onProf->redisEvents[4]->timedOut);
            $this->assertFalse($onProf->redisEvents[4]->failed);
            $this->assertFalse($onProf->redisEvents[5]->timedOut);
            $this->assertTrue($onProf->redisEvents[5]->failed);

            // XPENDING ok; XACK returning 1 and 0 both ok (not failed).
            $this->assertFalse($onProf->redisEvents[6]->failed);
            $this->assertFalse($onProf->redisEvents[7]->failed);
            $this->assertFalse($onProf->redisEvents[8]->failed);
        } finally {
            self::terminateProcess($proc);
        }
    }

    public function testNestedMultiInPipelineFailedBatchCommandsKeysAndSqlTx(): void
    {
        if (!\extension_loaded('redis')) {
            $this->markTestSkipped('ext-redis not installed');
        }

        $port = self::allocateFreePort();
        $mockServer = $this->tmpDir().'/mock_redis_batches.php';
        file_put_contents($mockServer, <<<PHP
<?php
\$srv = stream_socket_server('tcp://127.0.0.1:{$port}', \$errno, \$errstr);
if (!\$srv) exit(1);
\$readResp = static function (\$conn): ?array {
    \$line = fgets(\$conn);
    if (false === \$line || '' === \$line) return null;
    if (\$line[0] !== '*') return null;
    \$n = (int) substr(\$line, 1);
    \$args = [];
    for (\$i = 0; \$i < \$n; \$i++) {
        \$lenLine = fgets(\$conn);
        if (false === \$lenLine) return null;
        \$len = (int) substr(\$lenLine, 1);
        \$data = '';
        while (strlen(\$data) < \$len + 2) {
            \$chunk = fread(\$conn, (\$len + 2) - strlen(\$data));
            if (false === \$chunk || '' === \$chunk) return null;
            \$data .= \$chunk;
        }
        \$args[] = substr(\$data, 0, \$len);
    }
    return \$args;
};
\$bulk = static fn (string \$s): string => '\$'.strlen(\$s)."\\r\\n".\$s."\\r\\n";
\$store = [];
\$inMulti = false;
\$queue = [];
\$execOne = static function (array \$cmd) use (&\$store, \$bulk): string {
    \$op = strtoupper(\$cmd[0] ?? '');
    if ('SET' === \$op) {
        \$store[\$cmd[1] ?? ''] = \$cmd[2] ?? '';
        return "+OK\\r\\n";
    }
    if ('GET' === \$op) {
        \$k = \$cmd[1] ?? '';
        return array_key_exists(\$k, \$store) ? \$bulk(\$store[\$k]) : "\$-1\\r\\n";
    }
    if ('INCR' === \$op) {
        \$k = \$cmd[1] ?? '';
        \$v = \$store[\$k] ?? '0';
        if (!preg_match('/^-?\\d+\$/', \$v)) {
            return "-ERR value is not an integer or out of range\\r\\n";
        }
        \$n = (int) \$v + 1;
        \$store[\$k] = (string) \$n;
        return ":\$n\\r\\n";
    }
    if ('MGET' === \$op) {
        \$keys = array_slice(\$cmd, 1);
        \$out = '*'.count(\$keys)."\\r\\n";
        foreach (\$keys as \$k) {
            \$out .= array_key_exists(\$k, \$store) ? \$bulk(\$store[\$k]) : "\$-1\\r\\n";
        }
        return \$out;
    }
    if ('KEYS' === \$op) {
        return "*2\\r\\n".\$bulk('zt:a').\$bulk('zt:b');
    }
    if ('BLPOP' === \$op) {
        usleep(120_000);
        return "*-1\\r\\n";
    }
    return "+OK\\r\\n";
};
while (\$conn = @stream_socket_accept(\$srv, 4)) {
    while (null !== (\$cmd = \$readResp(\$conn))) {
        \$op = strtoupper(\$cmd[0] ?? '');
        if ('MULTI' === \$op) {
            \$inMulti = true;
            \$queue = [];
            fwrite(\$conn, "+OK\\r\\n");
        } elseif ('EXEC' === \$op) {
            \$inMulti = false;
            \$out = '*'.count(\$queue)."\\r\\n";
            foreach (\$queue as \$q) {
                \$out .= \$execOne(\$q);
            }
            \$queue = [];
            fwrite(\$conn, \$out);
        } elseif (\$inMulti) {
            \$queue[] = \$cmd;
            fwrite(\$conn, "+QUEUED\\r\\n");
        } else {
            fwrite(\$conn, \$execOne(\$cmd));
        }
    }
    fclose(\$conn);
}
PHP);

        $nullDev = self::nullDevice();
        $proc = proc_open([PHP_BINARY, $mockServer], [0 => ['file', $nullDev, 'r'], 1 => ['file', $nullDev, 'w'], 2 => ['file', $nullDev, 'w']], $pipes);

        try {
            $this->assertTrue(self::waitForPort($port));
            $client = $this->tmpDir().'/redis_batch_bugs.php';
            $out = $this->tmpDir().'/redis_batch_bugs.ztp';
            file_put_contents($client, <<<PHP
<?php
\$pdo = new PDO('sqlite::memory:');
\$r = new Redis();
\$r->connect('127.0.0.1', {$port}, 2.0);

// #82: nested multi() inside pipeline() keeps outer pipeline alive and attributes full exec duration.
\$r->pipeline();
\$r->multi()->set('item', 'ok')->exec();
for (\$i = 0; \$i < 4; ++\$i) {
    \$r->get('item');
}
\$r->blPop(['unused'], 1);
\$r->exec();

// #96: failing INCR inside pipeline & multi marks failed, while subsequent GET miss stays ok.
\$r->set('counter', 'hello');
\$r->pipeline();
\$r->incr('counter');
\$r->incr('counter');
\$r->exec();

\$r->pipeline();
\$r->mget(['missing_a', 'missing_b']);
\$r->get('missing_a');
\$r->exec();

\$r->multi();
\$r->incr('counter');
\$r->exec();

// #98: Redis::keys() is captured as KEYS.
for (\$i = 0; \$i < 3; ++\$i) {
    \$r->keys('zt:*');
}

// #102: SQL-initiated PDO transaction marks Redis calls until COMMIT.
\$pdo->exec('BEGIN DEFERRED TRANSACTION');
\$r->get('item');
\$pdo->exec('COMMIT');
\$r->get('item');
PHP);

            [$rc, $stdout, $err] = self::runShell([
                PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.output="'.$out.'"', $client,
            ]);
            $this->assertSame(0, $rc, $err."\n".$stdout);

            $prof = ProfileLoader::loadFile($out);
            $batches = array_values(array_filter($prof->redisEvents, static fn ($e): bool => 'direct' !== $e->mode));
            $this->assertCount(4, $batches);

            // #82: single PIPELINE event with 6 queued commands and >= 80ms duration.
            $this->assertSame('PIPELINE', $batches[0]->cmd);
            $this->assertSame(6, $batches[0]->cmds);
            $this->assertGreaterThan(80_000_000, $batches[0]->ns);
            $this->assertFalse($batches[0]->failed);

            // #96: failing INCR pipeline = failed; MGET+GET miss after stale error = ok; failing MULTI = failed.
            $this->assertTrue($batches[1]->failed);
            $this->assertFalse($batches[2]->failed);
            $this->assertTrue($batches[3]->failed);

            // #98: 3 KEYS events captured.
            $keysEvents = array_values(array_filter($prof->redisEvents, static fn ($e): bool => 'KEYS' === $e->cmd));
            $this->assertCount(3, $keysEvents);

            // #102: second-to-last GET is inside PDO tx; last GET is outside.
            $n = \count($prof->redisEvents);
            $this->assertSame('pdo', $prof->redisEvents[$n - 2]->txDriver);
            $this->assertSame('', $prof->redisEvents[$n - 1]->txDriver);
        } finally {
            self::terminateProcess($proc);
        }
    }

    public function testRedisLargePipelinesDirectFailuresQueueCommandsStringTimeoutAndAbortedWatchMulti(): void
    {
        if (!\extension_loaded('redis')) {
            $this->markTestSkipped('phpredis extension not installed');
        }

        $mockServer = $this->tmpDir().'/mock_redis_v045.php';
        $port = self::allocateFreePort();
        file_put_contents($mockServer, <<<PHP
<?php
\$srv = stream_socket_server("tcp://127.0.0.1:{$port}", \$errno, \$errstr);
if (!\$srv) exit(1);
\$readResp = static function (\$conn): ?array {
    \$line = fgets(\$conn);
    if (false === \$line) return null;
    \$line = rtrim(\$line, "\\r\\n");
    if ('' === \$line || '*' !== \$line[0]) return null;
    \$n = (int) substr(\$line, 1);
    \$args = [];
    for (\$i = 0; \$i < \$n; \$i++) {
        \$lenLine = fgets(\$conn);
        if (false === \$lenLine) return null;
        \$len = (int) substr(\$lenLine, 1);
        \$data = '';
        while (strlen(\$data) < \$len + 2) {
            \$chunk = fread(\$conn, (\$len + 2) - strlen(\$data));
            if (false === \$chunk || '' === \$chunk) return null;
            \$data .= \$chunk;
        }
        \$args[] = substr(\$data, 0, \$len);
    }
    return \$args;
};
\$bulk = static fn (string \$s): string => '\$'.strlen(\$s)."\\r\\n".\$s."\\r\\n";
\$store = [];
\$inMulti = false;
\$abortNextMulti = false;
\$queue = [];
\$execOne = static function (array \$cmd) use (&\$store, &\$abortNextMulti, \$bulk): string {
    \$op = strtoupper(\$cmd[0] ?? '');
    if ('SET' === \$op) {
        \$store[\$cmd[1] ?? ''] = \$cmd[2] ?? '';
        return "+OK\\r\\n";
    }
    if ('GET' === \$op) {
        \$k = \$cmd[1] ?? '';
        return array_key_exists(\$k, \$store) ? \$bulk(\$store[\$k]) : "\$-1\\r\\n";
    }
    if ('INCR' === \$op) {
        \$k = \$cmd[1] ?? '';
        \$v = \$store[\$k] ?? '0';
        if (!preg_match('/^-?\\d+\$/', \$v)) {
            return "-ERR value is not an integer or out of range\\r\\n";
        }
        \$n = (int) \$v + 1;
        \$store[\$k] = (string) \$n;
        return ":\$n\\r\\n";
    }
    if ('INCRBY' === \$op) {
        \$k = \$cmd[1] ?? '';
        \$n = (int) (\$store[\$k] ?? 0) + (int) (\$cmd[2] ?? 0);
        \$store[\$k] = (string) \$n;
        return ":\$n\\r\\n";
    }
    if ('ZPOPMIN' === \$op) {
        return "*2\\r\\n".\$bulk('order').\$bulk('1');
    }
    if ('BZPOPMIN' === \$op) {
        usleep(25_000);
        return "*0\\r\\n";
    }
    if ('BLMOVE' === \$op) {
        usleep(25_000);
        return "\$-1\\r\\n";
    }
    if ('BLPOP' === \$op) {
        usleep(25_000);
        return "*-1\\r\\n";
    }
    if ('XREADGROUP' === \$op) {
        usleep(15_000);
        return "*-1\\r\\n";
    }
    if ('WATCH' === \$op) {
        \$abortNextMulti = ('conflict' === (\$cmd[1] ?? ''));
        return "+OK\\r\\n";
    }
    return "+OK\\r\\n";
};
while (\$conn = @stream_socket_accept(\$srv, 4)) {
    while (null !== (\$cmd = \$readResp(\$conn))) {
        \$op = strtoupper(\$cmd[0] ?? '');
        if ('MULTI' === \$op) {
            \$inMulti = true;
            \$queue = [];
            fwrite(\$conn, "+OK\\r\\n");
        } elseif ('EXEC' === \$op) {
            \$inMulti = false;
            if (\$abortNextMulti) {
                \$abortNextMulti = false;
                \$queue = [];
                fwrite(\$conn, "*-1\\r\\n");
            } else {
                \$out = '*'.count(\$queue)."\\r\\n";
                foreach (\$queue as \$q) {
                    \$out .= \$execOne(\$q);
                }
                \$queue = [];
                fwrite(\$conn, \$out);
            }
        } elseif (\$inMulti) {
            \$queue[] = \$cmd;
            fwrite(\$conn, "+QUEUED\\r\\n");
        } else {
            fwrite(\$conn, \$execOne(\$cmd));
        }
    }
    fclose(\$conn);
}
PHP);

        $nullDev = self::nullDevice();
        $proc = proc_open([PHP_BINARY, $mockServer], [0 => ['file', $nullDev, 'r'], 1 => ['file', $nullDev, 'w'], 2 => ['file', $nullDev, 'w']], $pipes);

        try {
            $this->assertTrue(self::waitForPort($port));
            $client = $this->tmpDir().'/redis_v045_client.php';
            $out = $this->tmpDir().'/redis_v045_client.ztp';
            file_put_contents($client, <<<PHP
<?php
\$pdo = new PDO('sqlite::memory:');
\$pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
\$r = new Redis();
\$r->connect('127.0.0.1', {$port}, 2.0);
\$r->set('hello_key', 'hello');

// #110: two direct failing INCR calls must both be failed; subsequent GET miss stays ok.
\$r->incr('hello_key');
\$r->incr('hello_key');
\$r->get('missing_key');

// #107: pipelines exceeding 64 commands ending with failing INCR (with unchanged stale error) must be failed.
foreach ([65, 100] as \$n) {
    \$r->pipeline();
    for (\$j = 1; \$j < \$n; \$j++) {
        \$r->get('hello_key');
    }
    \$r->incr('hello_key');
    \$r->exec();
}

// #114: zPopMin at the start of a pipeline must keep slot alignment intact for both good and bad batches.
\$r->pipeline();
\$r->zPopMin('queue');
\$r->get('missing_key');
\$r->incr('good_counter');
\$r->exec();

\$r->pipeline();
\$r->zPopMin('queue');
\$r->incr('hello_key');
\$r->exec();

// #115: bzPopMin, blMove, blPop are all captured without false failures on timeout.
\$r->bzPopMin(['q'], 1);
\$r->blMove('q', 'q-res', 'LEFT', 'RIGHT', 1);
\$r->blPop(['q'], 1);

// #109: numeric string block timeout from env marks XREADGROUP as timedOut (WAIT).
\$r->xReadGroup('g', 'c', ['stream' => '>'], 1, '25');

// #117: WATCH conflict inside pipeline()->multi() returning [[]] marks failed; clean [[5]] stays ok.
\$r->watch('conflict');
\$r->pipeline();
\$r->multi()->incrBy('conflict', 5);
\$res = \$r->exec();
if (\$res === \$r) {
    \$r->exec();
}

\$r->watch('clean');
\$r->pipeline();
\$r->multi()->incrBy('clean', 5);
\$res = \$r->exec();
if (\$res === \$r) {
    \$r->exec();
}

// #116: SQLite SAVEPOINT marks Redis calls with tx_driver=pdo until outermost RELEASE.
\$pdo->exec('SAVEPOINT ship');
\$pdo->exec('INSERT INTO orders DEFAULT VALUES');
\$r->get('inside_sp');
\$pdo->exec('RELEASE ship');
\$r->get('outside_sp');
PHP);

            [$rc, $stdout, $err] = self::runShell([
                PHP_BINARY, '-d', 'extension="'.self::extPath().'"',
                '-d', 'zendtop.redis_streams=1',
                '-d', 'zendtop.output="'.$out.'"',
                $client,
            ]);
            $this->assertSame(0, $rc, $err."\n".$stdout);

            $prof = ProfileLoader::loadFile($out);

            // #110: first 2 direct INCR failed, following GET miss not failed.
            $directIncrs = array_values(array_filter($prof->redisEvents, static fn ($e): bool => 'direct' === $e->mode && 'INCR' === $e->cmd));
            $this->assertCount(2, $directIncrs);
            $this->assertTrue($directIncrs[0]->failed);
            $this->assertTrue($directIncrs[1]->failed);

            $directGets = array_values(array_filter($prof->redisEvents, static fn ($e): bool => 'direct' === $e->mode && 'GET' === $e->cmd));
            $this->assertCount(3, $directGets);
            $this->assertFalse($directGets[0]->failed);

            // #116: SAVEPOINT tx_driver tracking.
            $this->assertSame('pdo', $directGets[1]->txDriver);
            $this->assertSame('', $directGets[2]->txDriver);

            // #107, #114, #117: 6 pipelines in order.
            $pipes = array_values(array_filter($prof->redisEvents, static fn ($e): bool => 'PIPELINE' === $e->cmd));
            $this->assertCount(6, $pipes);
            $this->assertSame(65, $pipes[0]->cmds);
            $this->assertTrue($pipes[0]->failed);
            $this->assertSame(100, $pipes[1]->cmds);
            $this->assertTrue($pipes[1]->failed);
            $this->assertSame(3, $pipes[2]->cmds);
            $this->assertFalse($pipes[2]->failed);
            $this->assertSame(2, $pipes[3]->cmds);
            $this->assertTrue($pipes[3]->failed);
            $this->assertTrue($pipes[4]->failed);
            $this->assertFalse($pipes[5]->failed);

            // #115: queue commands captured without false failure.
            foreach (['BZPOPMIN', 'BLMOVE', 'BLPOP'] as $qCmd) {
                $matched = array_values(array_filter($prof->redisEvents, static fn ($e): bool => $qCmd === $e->cmd));
                $this->assertCount(1, $matched, "Missing {$qCmd}");
                $this->assertFalse($matched[0]->failed, "{$qCmd} falsely flagged failed");
            }

            // #109: XREADGROUP with string block timeout marked timedOut.
            $xrg = array_values(array_filter($prof->redisEvents, static fn ($e): bool => 'XREADGROUP' === $e->cmd));
            $this->assertCount(1, $xrg);
            $this->assertTrue($xrg[0]->timedOut);
            $this->assertFalse($xrg[0]->failed);
        } finally {
            self::terminateProcess($proc);
        }
    }
}
