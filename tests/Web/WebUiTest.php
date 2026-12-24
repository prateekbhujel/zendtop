<?php

declare(strict_types=1);

namespace ZendTop\Tests\Web;

use ZendTop\Export\HtmlFlamegraphExporter;
use ZendTop\Profile\ProfileDiff;
use ZendTop\Profile\ProfileLoader;
use ZendTop\Tests\TestCase;
use ZendTop\Tui\Ansi;
use ZendTop\Tui\WatchApp;
use ZendTop\Web\CaptureStore;
use ZendTop\Web\WebUiProcess;
use ZendTop\Web\WebUiServer;

final class WebUiTest extends TestCase
{
    public function testCaptureStoreBoundsListHandlesTwoAppsSameFilenameAndPinSurvivesReplaceAndDelete(): void
    {
        $apiDir = $this->tmpDir().'/api';
        $billingDir = $this->tmpDir().'/billing';
        mkdir($apiDir, 0700, true);
        mkdir($billingDir, 0700, true);

        $makeProfile = static function (string $uri, int $wallNs, int $sqlCount): string {
            $sql = [];
            for ($i = 1; $i <= $sqlCount; $i++) {
                $sql[] = [
                    'sql' => "SELECT * FROM order_items WHERE order_id = {$i}",
                    'driver' => 'sqlite',
                    'ns' => 100_000,
                    'alloc' => 0,
                    'caller' => 'OrderRepo::items',
                    'file' => '/srv/app/OrderRepo.php',
                    'line' => 65,
                    'node' => 0,
                    'start_ns' => $i * 100_000,
                ];
            }

            return json_encode([
                'version' => 1,
                'meta' => [
                    'php_version' => PHP_VERSION,
                    'sapi' => 'cli-server',
                    'script' => '/srv/app/index.php',
                    'http_method' => 'GET',
                    'http_uri' => $uri,
                    'http_status' => 200,
                    'started_at' => 1_700_000_000,
                    'wall_ns' => $wallNs,
                    'peak_mem_bytes' => 2_000_000,
                    'total_calls' => 50,
                    'total_sql' => $sqlCount,
                    'total_sql_ns' => $sqlCount * 100_000,
                ],
                'funcs' => [[
                    'id' => 0,
                    'name' => 'OrderRepo::items',
                    'file' => '/srv/app/OrderRepo.php',
                    'line' => 60,
                    'internal' => false,
                    'calls' => 1,
                    'self_ns' => $wallNs,
                    'incl_ns' => $wallNs,
                    'self_alloc' => 1024,
                    'incl_alloc' => 2048,
                ]],
                'nodes' => [[
                    'id' => 0,
                    'parent' => -1,
                    'func' => 0,
                    'calls' => 1,
                    'self_ns' => $wallNs,
                    'incl_ns' => $wallNs,
                    'self_alloc' => 1024,
                    'incl_alloc' => 2048,
                ]],
                'sql' => $sql,
                'http' => [],
            ], \JSON_THROW_ON_ERROR);
        };

        // Two apps with the exact same basename "1000-01.ztp" must not collide.
        $apiFile = $apiDir.'/1000-01.ztp';
        $billingFile = $billingDir.'/1000-01.ztp';
        file_put_contents($apiFile, $makeProfile('/orders', 18_000_000, 12));
        file_put_contents($billingFile, $makeProfile('/invoices', 4_000_000, 2));

        $store = new CaptureStore(['api' => $apiDir, 'billing' => $billingDir], maxEntries: 3);
        $list = $store->listRequests();
        $this->assertSame(2, $list['total']);
        $this->assertSame([['name' => 'api', 'count' => 1], ['name' => 'billing', 'count' => 1]], $list['apps']);

        $byApp = [];
        foreach ($list['requests'] as $req) {
            $this->assertTrue(CaptureStore::isValidOpaqueId($req['id']));
            $this->assertFalse(isset($req['sourcePath']));
            $byApp[$req['app']] = $req;
        }
        $this->assertNotSame($byApp['api']['id'], $byApp['billing']['id']);
        $this->assertSame('GET /orders', $byApp['api']['display']);
        $this->assertSame('GET /invoices', $byApp['billing']['display']);

        // App filter returns only the selected app.
        $onlyApi = $store->listRequests('api');
        $this->assertCount(1, $onlyApi['requests']);
        $this->assertSame('api', $onlyApi['requests'][0]['app']);

        // Pin the 12-query api capture, then atomically replace api/1000-01.ztp with a 1-query capture.
        $pin = $store->pin($byApp['api']['id']);
        $this->assertNotNull($pin);
        $tmpReplace = $apiDir.'/.replace.tmp';
        file_put_contents($tmpReplace, $makeProfile('/orders-fast', 2_000_000, 1));
        rename($tmpReplace, $apiFile);

        $afterReplace = $store->listRequests();
        $this->assertSame(2, $afterReplace['total']);
        $newApiId = null;
        foreach ($afterReplace['requests'] as $req) {
            if ('api' === $req['app']) {
                $newApiId = $req['id'];
                $this->assertSame('GET /orders-fast', $req['display']);
            }
        }
        $this->assertNotNull($newApiId);
        $this->assertNotSame($byApp['api']['id'], $newApiId);
        $this->assertNull($store->loadCapture($byApp['api']['id']));

        // Comparing the pinned snapshot against the replaced file still uses the original 12-query snapshot.
        $cmp = $store->compare($pin['pinId'], $newApiId);
        $this->assertNotNull($cmp);
        $this->assertSame(12, $cmp['diff']->before->totalSql);
        $this->assertSame(1, $cmp['diff']->after->totalSql);

        // Deleting the original file leaves the pinned snapshot usable while pruning it from live requests.
        unlink($apiFile);
        $afterDelete = $store->listRequests();
        $this->assertSame(1, $afterDelete['total']);
        $this->assertSame('billing', $afterDelete['requests'][0]['app']);

        $pinnedStillThere = $store->getPin($pin['pinId']);
        $this->assertNotNull($pinnedStillThere);
        $this->assertSame(12, $pinnedStillThere['profile']->totalSql);
        $cmpAfterDelete = $store->compare($pin['pinId'], $byApp['billing']['id']);
        $this->assertNotNull($cmpAfterDelete);
        $this->assertSame(12, $cmpAfterDelete['diff']->before->totalSql);
        $this->assertSame(2, $cmpAfterDelete['diff']->after->totalSql);

        // Bounded list keeps at most maxEntries (3) newest captures.
        for ($i = 2; $i <= 5; $i++) {
            file_put_contents($billingDir."/1000-0{$i}.ztp", $makeProfile("/item/{$i}", 1_000_000, 1));
        }
        $bounded = $store->listRequests();
        $this->assertSame(3, $bounded['total']);
        $this->assertCount(3, $bounded['requests']);
    }

    public function testWebUiServerSecurityBoundariesOpaqueIdsSanitizedModelAndReadOnly(): void
    {
        $dir = $this->tmpDir().'/sec-watch';
        mkdir($dir, 0700, true);
        $secretFile = $dir.'/1000-01.ztp';
        file_put_contents($secretFile, json_encode([
            'version' => 1,
            'meta' => [
                'php_version' => '8.4.0',
                'sapi' => 'cli-server',
                'script' => '/private/secret-root/public/index.php',
                'http_method' => 'GET',
                'http_uri' => '/checkout?token=SECRET_QUERY_TOKEN',
                'http_status' => 200,
                'wall_ns' => 8_000_000,
                'peak_mem_bytes' => 1_000_000,
                'total_calls' => 5,
                'total_sql' => 1,
                'total_sql_ns' => 500_000,
                'total_http' => 1,
                'total_http_ns' => 600_000,
                'total_redis' => 1,
                'total_redis_ns' => 200_000,
            ],
            'funcs' => [[
                'id' => 0,
                'name' => 'Checkout::run',
                'file' => '/private/secret-root/src/Checkout.php',
                'line' => 42,
                'internal' => false,
                'calls' => 1,
                'self_ns' => 8_000_000,
                'incl_ns' => 8_000_000,
                'self_alloc' => 512,
                'incl_alloc' => 512,
            ]],
            'nodes' => [[
                'id' => 0,
                'parent' => -1,
                'func' => 0,
                'calls' => 1,
                'self_ns' => 8_000_000,
                'incl_ns' => 8_000_000,
                'self_alloc' => 512,
                'incl_alloc' => 512,
            ]],
            'sql' => [[
                'sql' => "SELECT * FROM users WHERE api_key = 'SECRET_SQL_LITERAL'",
                'driver' => 'mysql',
                'ns' => 500_000,
                'alloc' => 0,
                'caller' => 'Checkout::run',
                'file' => '/private/secret-root/src/Checkout.php',
                'line' => 48,
                'node' => 0,
                'start_ns' => 100_000,
            ]],
            'http' => [[
                'url' => 'https://admin:SECRET_PASS@pay.example/charge?key=SECRET_URL_KEY',
                'ns' => 600_000,
                'alloc' => 0,
                'caller' => 'Checkout::run',
                'file' => '/private/secret-root/src/Checkout.php',
                'line' => 51,
                'node' => 0,
                'start_ns' => 700_000,
            ]],
            'redis' => [[
                'cmd' => 'GET',
                'mode' => 'direct',
                'cmds' => 1,
                'keys' => 1,
                'ns' => 200_000,
                'alloc' => 0,
                'caller' => 'Checkout::run',
                'file' => '/private/secret-root/src/Checkout.php',
                'line' => 45,
                'node' => 0,
                'start_ns' => 50_000,
            ]],
        ], \JSON_THROW_ON_ERROR));

        $store = new CaptureStore($dir);
        $server = new WebUiServer($store, 'watch', 'sec', 'http://127.0.0.1:8000');
        $server->setBoundPort(8001);
        $okHeaders = ['host' => '127.0.0.1:8001'];

        // DNS rebinding / bad Host rejected.
        $badHost = $server->handleHttpRequest('GET', '/api/requests', ['host' => 'evil.example:8001']);
        $this->assertSame(403, $badHost['status']);

        // Disallowed HTTP methods rejected.
        $del = $server->handleHttpRequest('DELETE', '/api/requests', $okHeaders);
        $this->assertSame(405, $del['status']);

        // Arbitrary file paths / path traversal rejected.
        foreach (['/api/capture/1000-01.ztp', '/api/capture/..%2f..%2fetc%2fpasswd', '/etc/passwd', '/api/pin/not-hex'] as $badPath) {
            $res = $server->handleHttpRequest('GET', $badPath, $okHeaders);
            $this->assertSame(404, $res['status'], "Expected 404 for {$badPath}");
        }

        // Cross-origin / missing-header / oversized POST rejected.
        $noUiHdr = $server->handleHttpRequest('POST', '/api/pin', $okHeaders, '{"id":"0123456789abcdef"}');
        $this->assertSame(403, $noUiHdr['status']);
        $badOrigin = $server->handleHttpRequest('POST', '/api/pin', [
            'host' => '127.0.0.1:8001',
            'x-zendtop-ui' => '1',
            'origin' => 'http://evil.example',
        ], '{"id":"0123456789abcdef"}');
        $this->assertSame(403, $badOrigin['status']);
        $badFetchSite = $server->handleHttpRequest('POST', '/api/pin', [
            'host' => '127.0.0.1:8001',
            'x-zendtop-ui' => '1',
            'sec-fetch-site' => 'cross-site',
        ], '{"id":"0123456789abcdef"}');
        $this->assertSame(403, $badFetchSite['status']);
        $tooBig = $server->handleHttpRequest('POST', '/api/pin', [
            'host' => '127.0.0.1:8001',
            'x-zendtop-ui' => '1',
        ], str_repeat('a', 5000));
        $this->assertSame(413, $tooBig['status']);

        // Valid request list and capture detail omit absolute paths, raw SQL literals, and credentials.
        $listRes = $server->handleHttpRequest('GET', '/api/requests', $okHeaders);
        $this->assertSame(200, $listRes['status']);
        $listJson = json_decode($listRes['body'], true, 512, \JSON_THROW_ON_ERROR);
        $this->assertCount(1, $listJson['requests']);
        $id = $listJson['requests'][0]['id'];
        $this->assertStringNotContainsString('secret-root', $listRes['body']);
        $this->assertStringNotContainsString('SECRET_', $listRes['body']);

        $detailRes = $server->handleHttpRequest('GET', '/api/capture/'.$id, $okHeaders);
        $this->assertSame(200, $detailRes['status']);
        $this->assertStringNotContainsString('secret-root', $detailRes['body']);
        $this->assertStringNotContainsString('SECRET_SQL_LITERAL', $detailRes['body']);
        $this->assertStringNotContainsString('SECRET_PASS', $detailRes['body']);
        $this->assertStringNotContainsString('SECRET_URL_KEY', $detailRes['body']);
        $this->assertStringNotContainsString('SECRET_QUERY_TOKEN', $detailRes['body']);

        $detailJson = json_decode($detailRes['body'], true, 512, \JSON_THROW_ON_ERROR);
        $this->assertSame(0, $detailJson['report']['sql'][0]['nodeId']);
        $this->assertSame(['Checkout::run'], $detailJson['report']['sql'][0]['callPath']);

        // Pin via valid same-origin POST works without writing any files to disk.
        $beforeFiles = scandir($dir);
        $pinRes = $server->handleHttpRequest('POST', '/api/pin', [
            'host' => '127.0.0.1:8001',
            'x-zendtop-ui' => '1',
            'origin' => 'http://127.0.0.1:8001',
            'sec-fetch-site' => 'same-origin',
        ], json_encode(['id' => $id], \JSON_THROW_ON_ERROR));
        $this->assertSame(200, $pinRes['status']);
        $this->assertSame($beforeFiles, scandir($dir));

        $pinJson = json_decode($pinRes['body'], true, 512, \JSON_THROW_ON_ERROR);
        $cmpRes = $server->handleHttpRequest('GET', '/api/compare?pin='.$pinJson['pinId'].'&target='.$id, $okHeaders);
        $this->assertSame(200, $cmpRes['status']);
        $this->assertStringNotContainsString('SECRET_', $cmpRes['body']);
    }

    public function testHtmlExporterCarriesVerifiedCallerNodeIdsHonestFallbackAndScopedMobileLabels(): void
    {
        $slowOut = $this->tmpDir().'/slow.ztp';
        $fastOut = $this->tmpDir().'/fast.ztp';
        [$rc1] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $slowOut, '--', PHP_BINARY, self::rootDir().'/examples/demo_slow.php']);
        [$rc2] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $fastOut, '--', PHP_BINARY, self::rootDir().'/examples/demo_fast.php']);
        $this->assertSame(0, $rc1);
        $this->assertSame(0, $rc2);

        $slow = ProfileLoader::loadFile($slowOut);
        $fast = ProfileLoader::loadFile($fastOut);
        $vm = HtmlFlamegraphExporter::buildViewModel($slow);

        // Both 300-call N+1 groups must carry verified node IDs and call paths.
        $foundOrderItems = false;
        $foundCustomers = false;
        foreach ($vm['sql'] as $g) {
            if (str_contains($g['sql'], 'order_items') && 300 === $g['count']) {
                $foundOrderItems = true;
                $this->assertTrue(\is_int($g['nodeId']));
                $this->assertGreaterThan(0, \count($g['callPath']));
                $this->assertSame('demo_slow.php:65', $g['loc']);
            }
            if (str_contains($g['sql'], 'customers') && 300 === $g['count']) {
                $foundCustomers = true;
                $this->assertTrue(\is_int($g['nodeId']));
                $this->assertGreaterThan(0, \count($g['callPath']));
            }
        }
        $this->assertTrue($foundOrderItems, 'Expected 300x order_items group with verified nodeId');
        $this->assertTrue($foundCustomers, 'Expected 300x customers group with verified nodeId');

        // Ambiguous caller (two nodes for same function, node = -1) must stay null rather than guess.
        $ambiguous = ProfileLoader::fromJson(json_encode([
            'version' => 1,
            'meta' => ['wall_ns' => 5_000_000],
            'funcs' => [
                ['id' => 0, 'name' => 'main', 'file' => '/a.php', 'line' => 1],
                ['id' => 1, 'name' => 'runQuery', 'file' => '/a.php', 'line' => 10],
            ],
            'nodes' => [
                ['id' => 0, 'parent' => -1, 'func' => 0, 'calls' => 1, 'self_ns' => 1_000_000, 'incl_ns' => 5_000_000],
                ['id' => 1, 'parent' => 0, 'func' => 1, 'calls' => 1, 'self_ns' => 2_000_000, 'incl_ns' => 2_000_000],
                ['id' => 2, 'parent' => 0, 'func' => 1, 'calls' => 1, 'self_ns' => 2_000_000, 'incl_ns' => 2_000_000],
            ],
            'sql' => [
                ['sql' => 'SELECT 1', 'ns' => 100_000, 'caller' => 'runQuery', 'file' => '/a.php', 'line' => 12],
            ],
        ], \JSON_THROW_ON_ERROR));
        $ambVm = HtmlFlamegraphExporter::buildViewModel($ambiguous);
        $this->assertNull($ambVm['sql'][0]['nodeId']);
        $this->assertSame([], $ambVm['sql'][0]['callPath']);

        // Offline diff HTML must scope mobile "avg " ONLY to .io-table and include keyboard + search jump hooks.
        $diff = ProfileDiff::compare($slow, $fast);
        $html = HtmlFlamegraphExporter::export($fast, $diff);
        $this->assertStringNotContainsString('td:nth-child(4)::before', $html);
        $this->assertStringContainsString('table.io-table td.col-avg::before', $html);
        $this->assertStringContainsString('table.diff-table td[data-label]::before', $html);
        $this->assertStringContainsString('tabindex="0" role="button"', $html);
        $this->assertStringContainsString('btn-match-jump', $html);
    }

    public function testWatchAppWebKeyStartsLazilyAndFits80x22(): void
    {
        $dir = $this->tmpDir().'/watch-web-key';
        mkdir($dir, 0700, true);
        $starts = 0;

        $watch = new WatchApp(
            self::dummyDriver(),
            $dir,
            'serve',
            'http://127.0.0.1:8000',
            'Press w for web UI.',
            static function () use (&$starts): string {
                $starts++;

                return 'http://127.0.0.1:8001';
            },
        );

        // Off until w is pressed.
        $this->assertSame(0, $starts);
        $this->assertNull($watch->webUiUrl);
        $beforePlain = Ansi::strip($watch->renderFrame(100, 24));
        $this->assertStringContainsString('w web', $beforePlain);
        $this->assertStringNotContainsString('web :8001', $beforePlain);

        // Pressing w starts web UI lazily and surfaces the loopback URL.
        $this->assertSame('stay', $watch->handleKey('w'));
        $this->assertSame(1, $starts);
        $this->assertSame('http://127.0.0.1:8001', $watch->webUiUrl);
        $this->assertStringContainsString('http://127.0.0.1:8001', (string) $watch->flashMessage);

        // Strict 80x22 fit with web badge active.
        $f80 = $watch->renderFrame(80, 22);
        preg_match_all('/\e\[(\d+);1H(.*?)\e\[K/s', $f80, $rowsMatch, \PREG_SET_ORDER);
        $this->assertSame(22, \count($rowsMatch));
        foreach ($rowsMatch as $rm) {
            $this->assertLessThan(81, Ansi::visibleLen($rm[2]), "WatchApp web row {$rm[1]} exceeded 80 cols");
        }
    }

    public function testWebUiProcessLoopbackServeLiveRequestsAndCleanShutdown(): void
    {
        $dir = $this->tmpDir().'/live-web-proc';
        mkdir($dir, 0700, true);

        $proc = WebUiProcess::start(self::rootDir(), $dir, 'watch', 'live-test', 'http://127.0.0.1:8000', 0, false);
        $port = $proc->port();
        $url = $proc->url();
        try {
            $this->assertSame("http://127.0.0.1:{$port}", $url);

            $ctx = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 3]]);
            $html = (string) @file_get_contents($url.'/', false, $ctx);
            $this->assertStringContainsString('zendtop watch', $html);
            $this->assertStringContainsString('Recent Requests', $html);

            // Check security headers on the live HTTP response.
            $hdrs = implode("\n", $http_response_header ?? []);
            $this->assertStringContainsString('Content-Security-Policy:', $hdrs);
            $this->assertStringContainsString('X-Content-Type-Options: nosniff', $hdrs);
            $this->assertStringNotContainsString('Access-Control-Allow-Origin', $hdrs);

            $health = json_decode((string) @file_get_contents($url.'/api/health', false, $ctx), true, 512, \JSON_THROW_ON_ERROR);
            $this->assertSame('ok', $health['status']);
        } finally {
            $proc->stop();
        }

        // Verify port is released immediately after stop().
        $this->assertFalse($proc->isRunning());
        $rebind = @stream_socket_server("tcp://127.0.0.1:{$port}", $errno, $errstr);
        $this->assertTrue(\is_resource($rebind), "Expected port {$port} to be free after stop(): {$errstr}");
        fclose($rebind);
    }

    public function testServeWithWebFlagServesOrdersSeparateFromViewerAndShutsDownCleanly(): void
    {
        if ('Windows' === \PHP_OS_FAMILY || !\function_exists('pcntl_signal') || !\function_exists('posix_kill')) {
            $this->markTestSkipped('POSIX SIGTERM shutdown check');
        }

        // Reject same port for app and --web.
        [$rcSame, , $errSame] = self::runShell([PHP_BINARY, self::binPath(), 'serve', '--port=9123', '--web=9123', self::rootDir().'/examples/demo_web.php']);
        $this->assertSame(2, $rcSame);
        $this->assertStringContainsString('must differ', $errSame);

        $appPort = self::allocateFreePort();
        $webPort = self::allocateFreePort();
        while ($webPort === $appPort) {
            $webPort = self::allocateFreePort();
        }

        $stdout = $this->tmpDir().'/serve-web.stdout';
        $stderr = $this->tmpDir().'/serve-web.stderr';
        $proc = proc_open(
            [PHP_BINARY, self::binPath(), 'serve', '--port='.$appPort, '--web='.$webPort, self::rootDir().'/examples/demo_web.php'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']],
            $pipes,
            self::rootDir(),
            array_merge(getenv(), ['ZENDTOP_NO_BROWSER' => '1']),
        );
        $this->assertTrue(\is_resource($proc));

        $watchDir = null;
        try {
            $deadline = microtime(true) + 5.0;
            $ready = false;
            while (microtime(true) < $deadline) {
                $outStr = is_file($stdout) ? (string) file_get_contents($stdout) : '';
                if (str_contains($outStr, "http://127.0.0.1:{$appPort}") && str_contains($outStr, "http://127.0.0.1:{$webPort}")) {
                    if (preg_match('/dir:\s+([^)]+)\)/', $outStr, $dm)) {
                        $watchDir = $dm[1];
                    }
                    $ready = true;
                    break;
                }
                usleep(50_000);
            }
            $this->assertTrue($ready, 'Expected both app and web UI listeners to start: '.(string) @file_get_contents($stderr));

            // Hit /orders and /orders-fast on the separate app port.
            $slowBody = (string) @file_get_contents("http://127.0.0.1:{$appPort}/orders");
            $fastBody = (string) @file_get_contents("http://127.0.0.1:{$appPort}/orders-fast");
            $this->assertStringContainsString('Rendered 300 orders', $slowBody);
            $this->assertStringContainsString('Rendered 300 orders', $fastBody);

            // Poll web UI /api/requests until both captures appear.
            $requests = [];
            $pollDeadline = microtime(true) + 3.0;
            while (microtime(true) < $pollDeadline) {
                $raw = @file_get_contents("http://127.0.0.1:{$webPort}/api/requests");
                if (\is_string($raw)) {
                    $json = json_decode($raw, true);
                    if (\is_array($json) && \count($json['requests'] ?? []) >= 2) {
                        $requests = $json['requests'];
                        break;
                    }
                }
                usleep(60_000);
            }
            $this->assertCount(2, $requests);

            $slowId = null;
            $fastId = null;
            foreach ($requests as $r) {
                if ('/orders' === $r['uri']) {
                    $slowId = $r['id'];
                } elseif ('/orders-fast' === $r['uri']) {
                    $fastId = $r['id'];
                }
            }
            $this->assertNotNull($slowId);
            $this->assertNotNull($fastId);

            // Pin /orders and compare with /orders-fast via the local web UI API.
            $pinCtx = stream_context_create([
                'http' => [
                    'method' => 'POST',
                    'header' => "Content-Type: application/json\r\nX-ZendTop-UI: 1\r\nOrigin: http://127.0.0.1:{$webPort}\r\n",
                    'content' => json_encode(['id' => $slowId], \JSON_THROW_ON_ERROR),
                ],
            ]);
            $pinResp = json_decode((string) file_get_contents("http://127.0.0.1:{$webPort}/api/pin", false, $pinCtx), true, 512, \JSON_THROW_ON_ERROR);
            $cmpResp = json_decode((string) file_get_contents("http://127.0.0.1:{$webPort}/api/compare?pin={$pinResp['pinId']}&target={$fastId}"), true, 512, \JSON_THROW_ON_ERROR);
            $this->assertSame(607, $cmpResp['report']['diff']['beforeSql']);
            $this->assertSame(9, $cmpResp['report']['diff']['afterSql']);
        } finally {
            $st = proc_get_status($proc);
            if (!empty($st['pid'])) {
                posix_kill((int) $st['pid'], \SIGTERM);
            }
            $exitDeadline = microtime(true) + 3.0;
            while (microtime(true) < $exitDeadline && proc_get_status($proc)['running']) {
                usleep(50_000);
            }
            @proc_close($proc);
        }

        // Verify temp dir removed and BOTH app and web UI ports are completely released.
        if (null !== $watchDir) {
            clearstatcache(true, $watchDir);
            $this->assertDirectoryDoesNotExist($watchDir);
        }
        foreach ([$appPort, $webPort] as $p) {
            $rebind = @stream_socket_server("tcp://127.0.0.1:{$p}", $e1, $e2);
            $this->assertTrue(\is_resource($rebind), "Port {$p} still occupied after SIGTERM: {$e2}");
            fclose($rebind);
        }
    }

    public function testWatchWithWebFlagFiltersAppsAndReleasesPortOnSigterm(): void
    {
        if ('Windows' === \PHP_OS_FAMILY || !\function_exists('pcntl_signal') || !\function_exists('posix_kill')) {
            $this->markTestSkipped('POSIX SIGTERM shutdown check');
        }

        $apiDir = $this->tmpDir().'/w-api';
        $billDir = $this->tmpDir().'/w-billing';
        mkdir($apiDir, 0700, true);
        mkdir($billDir, 0700, true);
        file_put_contents($apiDir.'/same.ztp', '{"version":1,"meta":{"script":"api.php","wall_ns":4000000,"peak_mem_bytes":1000000,"total_sql":1}}');
        file_put_contents($billDir.'/same.ztp', '{"version":1,"meta":{"script":"billing.php","wall_ns":9000000,"peak_mem_bytes":2000000,"total_sql":3}}');

        // Without --web, non-TTY watch exits immediately without opening a listener.
        [$rcNoWeb, $outNoWeb] = self::runShell([PHP_BINARY, self::binPath(), 'watch', "api={$apiDir}", "billing={$billDir}"]);
        $this->assertSame(0, $rcNoWeb);
        $this->assertStringContainsString('interactive TTY required', $outNoWeb);
        $this->assertStringNotContainsString('web UI listening', $outNoWeb);

        $webPort = self::allocateFreePort();
        $stdout = $this->tmpDir().'/watch-web.stdout';
        $stderr = $this->tmpDir().'/watch-web.stderr';
        $proc = proc_open(
            [PHP_BINARY, self::binPath(), 'watch', '--web='.$webPort, "api={$apiDir}", "billing={$billDir}"],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']],
            $pipes,
            self::rootDir(),
            array_merge(getenv(), ['ZENDTOP_NO_BROWSER' => '1']),
        );
        $this->assertTrue(\is_resource($proc));

        try {
            $deadline = microtime(true) + 4.0;
            $ready = false;
            while (microtime(true) < $deadline) {
                $outStr = is_file($stdout) ? (string) file_get_contents($stdout) : '';
                if (str_contains($outStr, "http://127.0.0.1:{$webPort}")) {
                    $ready = true;
                    break;
                }
                usleep(50_000);
            }
            $this->assertTrue($ready, 'Expected watch --web to start: '.(string) @file_get_contents($stderr));

            $all = json_decode((string) file_get_contents("http://127.0.0.1:{$webPort}/api/requests"), true, 512, \JSON_THROW_ON_ERROR);
            $this->assertSame(2, $all['total']);
            $onlyApi = json_decode((string) file_get_contents("http://127.0.0.1:{$webPort}/api/requests?app=api"), true, 512, \JSON_THROW_ON_ERROR);
            $this->assertCount(1, $onlyApi['requests']);
            $this->assertSame('api', $onlyApi['requests'][0]['app']);
            $this->assertSame('api.php', $onlyApi['requests'][0]['display']);
        } finally {
            $st = proc_get_status($proc);
            if (!empty($st['pid'])) {
                posix_kill((int) $st['pid'], \SIGTERM);
            }
            $exitDeadline = microtime(true) + 3.0;
            while (microtime(true) < $exitDeadline && proc_get_status($proc)['running']) {
                usleep(50_000);
            }
            @proc_close($proc);
        }

        $rebind = @stream_socket_server("tcp://127.0.0.1:{$webPort}", $e1, $e2);
        $this->assertTrue(\is_resource($rebind), "Watch web port {$webPort} still occupied after SIGTERM: {$e2}");
        fclose($rebind);
    }
}
