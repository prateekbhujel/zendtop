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
}
