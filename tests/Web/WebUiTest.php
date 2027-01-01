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
use ZendTop\Web\WebUiPage;
use ZendTop\Web\WebUiProcess;
use ZendTop\Web\WebUiServer;

final class WebUiTest extends TestCase
{
    public function testReportAndLiveViewerShareStylesAndCompareOnlyMeasuredTimes(): void
    {
        $cold = ProfileLoader::fromJson('{"version":1,"meta":{"wall_ns":120000000,"compile_ns":80000000,"compile_count":10}}');
        $warm = ProfileLoader::fromJson('{"version":1,"meta":{"wall_ns":40000000,"compile_ns":0}}');
        $legacy = ProfileLoader::fromJson('{"version":1,"meta":{"wall_ns":50000000}}');

        $diff = ProfileDiff::compare($cold, $warm);
        $data = HtmlFlamegraphExporter::buildViewModel($warm, $diff)['diff'];
        $this->assertSame(40_000_000, $data['beforeExecNs']);
        $this->assertSame(40_000_000, $data['afterExecNs']);
        $this->assertSame(80_000_000, $data['beforeCompileNs']);
        $this->assertSame(0, $data['afterCompileNs']);
        $partial = HtmlFlamegraphExporter::buildViewModel($legacy, ProfileDiff::compare($cold, $legacy))['diff'];
        $this->assertNull($partial['afterExecNs']);
        $this->assertNull($partial['afterCompileNs']);

        $viewer = WebUiPage::render('watch', 'shop');
        $this->assertStringContainsString('class="ink-meter" aria-hidden="true"', $viewer);
        foreach ([$viewer, HtmlFlamegraphExporter::export($warm, $diff)] as $html) {
            $this->assertStringContainsString('--ink-grain:', $html);
            $this->assertStringContainsString('--ink-hatch:', $html);
            $this->assertStringContainsString('d.beforeExecNs', $html);
        }
    }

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
        $this->assertSame(['/item/5', '/item/4', '/item/3'], array_column($bounded['requests'], 'uri'));
        $this->assertSame(0, $store->poll());
        $this->assertSame($bounded, $store->listRequests());
        unlink($billingDir.'/1000-04.ztp');
        $next = $store->listRequests()['requests'];
        $this->assertSame(['/item/5', '/item/3', '/item/2'], array_column($next, 'uri'));
        $this->assertSame($bounded['requests'][0]['id'], $next[0]['id']);
        $this->assertSame($bounded['requests'][2]['id'], $next[1]['id']);
    }

    public function testPartialCapturesSameSizeWritesAndLeastRecentlyUsedPins(): void
    {
        $dir = $this->tmpDir().'/app[one]';
        mkdir($dir);
        $file = $dir.'/old.ztp';
        $first = '{"version":1,"meta":{"wall_ns":111}}';
        $next = str_replace('111', '222', $first);
        file_put_contents($file, $first);
        $stamp = filemtime($file);
        $store = new CaptureStore($dir, maxEntries: 1, maxPins: 2);
        $original = $store->listRequests()['requests'][0];
        $pin = $store->pin($original['id']);
        file_put_contents($file, $next);
        touch($file, $stamp);
        $this->assertNull($store->pin($original['id']));
        $current = $store->listRequests()['requests'][0];
        $this->assertNotSame($original['id'], $current['id']);
        $this->assertSame(222, $current['wallNs']);

        $older = $store->pin($current['id']);
        $this->assertSame(111, $store->getPin($pin['pinId'])['profile']->wallNs);
        $newest = $store->pin($current['id']);
        $this->assertNull($store->getPin($older['pinId']));
        $this->assertSame(111, $store->getPin($pin['pinId'])['profile']->wallNs);
        $this->assertTrue($store->unpin($newest['pinId']));
        $this->assertFalse($store->unpin($newest['pinId']));

        // Incomplete files must not displace a valid capture or be stuck after a rewrite.
        file_put_contents($dir.'/z.ztp', str_repeat(' ', \strlen($first)));
        $this->assertSame([$current], $store->listRequests()['requests']);
        file_put_contents($dir.'/z.ztp', $first);
        $this->assertSame(111, $store->listRequests()['requests'][0]['wallNs']);
        $this->assertFalse(CaptureStore::isValidOpaqueId("0123456789abcdef\n"));

        foreach ([[0, 1], [1, 0]] as [$entries, $pins]) {
            try {
                new CaptureStore($dir, $entries, $pins);
                $this->fail('Expected a positive capacity.');
            } catch (\InvalidArgumentException $e) {
                $this->assertSame('Capture and pin limits must be positive.', $e->getMessage());
            }
        }
    }

    public function testOnlyRegularCapturesInTheWatchDirectoryAreRead(): void
    {
        $dir = $this->tmpDir().'/captures';
        mkdir($dir);
        mkdir($dir.'/folder.ztp');
        file_put_contents($dir.'/.pending.ztp', '{"version":1}');
        $file = $dir.'/request.ztp';
        file_put_contents($file, '{"version":1}');
        $store = new CaptureStore($dir);
        $this->assertSame(1, $store->listRequests()['total']);
        $id = $store->listRequests()['requests'][0]['id'];
        rename($file, $this->tmpDir().'/outside.ztp');
        if ('Windows' !== \PHP_OS_FAMILY && \function_exists('symlink')) {
            symlink($this->tmpDir().'/outside.ztp', $file);
        }
        $this->assertNull($store->loadCapture($id));
        $this->assertSame(0, $store->listRequests()['total']);
    }

    public function testLocalApiRequiresTheViewerOriginAndOriginFormTargets(): void
    {
        $server = new WebUiServer(new CaptureStore($this->tmpDir()), 'watch', '/private/work/captures');
        $server->setBoundPort(8001);
        $host = ['host' => 'localhost:8001'];
        $post = $host + ['x-zendtop-ui' => '1'];
        $this->assertSame(403, $server->handleHttpRequest('GET', '/', [])['status']);
        foreach (['//other/api/health', 'http://localhost:8001/api/health', '/api/health#part', "/api/health\n"] as $target) {
            $this->assertSame(400, $server->handleHttpRequest('GET', $target, $host)['status']);
        }
        foreach ([[], ['origin' => 'null'], ['origin' => 'http://127.0.0.1:8001'], ['origin' => 'http://localhost:8000'],
            ['origin' => 'http://localhost:8001', 'sec-fetch-site' => 'same-site']] as $extra) {
            $this->assertSame(403, $server->handleHttpRequest('POST', '/api/pin', $post + $extra)['status']);
        }
        $this->assertSame(403, $server->handleHttpRequest('GET', '/api/requests', $host + ['sec-fetch-site' => 'cross-site'])['status']);
        $this->assertSame(403, $server->handleHttpRequest('GET', '/api/requests', $host + ['origin' => 'http://localhost:8000'])['status']);
        $this->assertSame(400, $server->handleHttpRequest('POST', '/api/pin', $post + ['origin' => 'http://localhost:8001'], '{}')['status']);
        $this->assertSame(200, $server->handleHttpRequest('GET', '/', $host + ['sec-fetch-site' => 'none'])['status']);
        $this->assertSame('', $server->handleHttpRequest('HEAD', '/api/requests', $host)['body']);
        foreach (['/', '/api/requests'] as $target) {
            $body = $server->handleHttpRequest('GET', $target, $host)['body'];
            $this->assertStringNotContainsString('private', $body);
        }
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

    public function testReportAndApiRedactLegacyValuesAndDoNotResolveLocalSourceFiles(): void
    {
        $dir = $this->tmpDir();
        mkdir($dir.'/views');
        $view = $dir.'/views/order.php';
        file_put_contents($view, '<?php /**PATH /resources/views/PRIVATE_TEMPLATE.blade.php ENDPATH**/');
        $file = 'C:\\PRIVATE_ROOT\\App Files\\Loader.php';
        $caller = "class@anonymous\0{$file}:18\$0::read";
        $raw = json_encode([
            'version' => 1,
            'meta' => ['script' => $file, 'app' => '/PRIVATE_ROOT/shop', 'wall_ns' => 30_000_000],
            'funcs' => [
                ['id' => 1, 'name' => $caller, 'file' => $file, 'line' => 20],
                ['id' => 2, 'name' => '{closure:C:\\PRIVATE_ROOT\\Job.php:17}', 'file' => $file, 'internal' => true],
            ],
            'nodes' => [['id' => 1, 'parent' => -1, 'func' => 1]],
            'sql' => [
                ['sql' => "SELECT 'PRIVATE_SQL' /* PRIVATE_COMMENT */", 'caller' => $caller, 'node' => 1, 'file' => $file, 'start_ns' => 1],
                ['sql' => 'SELECT $$PRIVATE_BODY$$', 'driver' => 'pgsql', 'caller' => '{main:order.php}', 'file' => $view, 'ns' => 400_000_000],
            ],
            'http' => [
                ['url' => 'https://user:PRIVATE_PASS@host:bad/path?PRIVATE_QUERY', 'file' => $file, 'start_ns' => 2],
                ['url' => 'https://user:PRIVATE_PASS@example.test/list?token=PRIVATE_TOKEN', 'caller' => 'wrong', 'node' => 1, 'file' => $file, 'start_ns' => 3],
            ],
            'redis' => [
                ['cmd' => 'GET', 'key' => 'PRIVATE_KEY', 'keys' => 1, 'file' => $file, 'start_ns' => 4],
                ['cmd' => 'GET PRIVATE_ARGS', 'file' => $file, 'start_ns' => 5],
                ['cmd' => 'PIPELINE', 'mode' => 'pipeline', 'ops' => 'SET PRIVATE_BATCH', 'file' => $file, 'start_ns' => 6],
            ],
        ], \JSON_THROW_ON_ERROR);
        file_put_contents($dir.'/test.ztp', $raw);
        $profile = ProfileLoader::fromJson($raw);
        $report = HtmlFlamegraphExporter::buildViewModel($profile);
        $this->assertSame('Loader.php', $report['meta']['script']);
        $this->assertSame('shop', $report['meta']['app']);
        $this->assertSame('Loader.php:20', $report['nodes'][0]['loc']);
        $this->assertSame('class@anonymous (Loader.php:18)::read', $report['nodes'][0]['name']);
        $this->assertSame(1, $report['timeline'][0]['nodeId']);
        $this->assertSame('[unknown URL]', $report['timeline'][1]['label']);
        $this->assertSame('https://example.test/list', $report['timeline'][2]['label']);
        $this->assertNull($report['timeline'][2]['nodeId']);
        $this->assertSame('RAW', $report['timeline'][4]['label']);
        $this->assertStringNotContainsString('PRIVATE_', json_encode($report, \JSON_THROW_ON_ERROR));

        $before = ProfileLoader::fromJson('{"version":1,"meta":{"http_method":"GET","http_uri":"https://me:PRIVATE_PASS@test.dev/list?token=PRIVATE_TOKEN"}}');
        $this->assertSame('GET /list', $before->displayScript());
        $this->assertStringNotContainsString('PRIVATE_', HtmlFlamegraphExporter::export($profile, ProfileDiff::compare($before, $profile)));

        $store = new CaptureStore($dir);
        $server = new WebUiServer($store, 'watch', '/PRIVATE_ROOT/shop');
        $headers = ['host' => 'localhost:8001'];
        $id = $store->listRequests()['requests'][0]['id'];
        $pin = $store->pin($id)['pinId'];
        foreach (['/', '/api/requests', '/api/capture/'.$id, '/api/pin/'.$pin, "/api/compare?pin={$pin}&target={$id}"] as $url) {
            $response = $server->handleHttpRequest('GET', $url, $headers);
            $this->assertSame(200, $response['status']);
            $this->assertStringNotContainsString('PRIVATE_', $response['body']);
        }
    }

    public function testClassTotalsIncludeSmallGroupsAndSeparateAnonymousScopes(): void
    {
        $funcs = [];
        for ($i = 0; $i < 205; $i++) {
            $funcs[] = ['id' => $i, 'name' => "App\\Job{$i}::run", 'self_ns' => 100, 'incl_ns' => 500];
        }
        foreach (['A', 'B'] as $i => $dir) {
            $funcs[] = ['id' => 205 + $i, 'name' => "class@anonymous\0/{$dir}/Task.php:4\$0::go", 'self_ns' => 1, 'self_net_alloc' => -50];
        }
        $p = ProfileLoader::fromJson(json_encode(['version' => 1, 'funcs' => $funcs, 'nodes' => [
            ['id' => 8, 'func' => 0, 'parent' => -1, 'self_ns' => 20, 'incl_ns' => 400],
            ['id' => 9, 'func' => 0, 'parent' => -1, 'self_ns' => 80, 'incl_ns' => 100],
        ]], \JSON_THROW_ON_ERROR));
        $groups = HtmlFlamegraphExporter::buildClasses($p);
        $this->assertCount(207, $groups);
        $this->assertSame(20502, array_sum(array_column($groups, 'selfNs')));
        $this->assertSame(-100, array_sum(array_column($groups, 'selfNet')));
        $this->assertCount(207, array_unique(array_column($groups, 'name')));
        $this->assertSame(9, $groups[0]['methods'][0]['nodeId']);
        $this->assertFalse(isset($groups[0]['selfAlloc']));
        $this->assertFalse(isset($groups[0]['methods'][0]['inclNs']));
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
        $this->assertStringContainsString('[hidden] { display:none !important; }', $html);
        $this->assertStringContainsString('<td><span class="flag ', $html);
        $this->assertStringContainsString('delta-good', $html);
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
            $this->assertStringContainsString('Cross-Origin-Resource-Policy: same-origin', $hdrs);
            $this->assertSame(1, preg_match('/<script nonce="([^"]+)">/', $html, $match));
            $this->assertStringContainsString("script-src 'nonce-{$match[1]}'", $hdrs);
            $this->assertStringNotContainsString("script-src 'unsafe-inline'", $hdrs);

            $send = static function (string $request) use ($port): string {
                $client = stream_socket_client("tcp://127.0.0.1:{$port}", $errno, $errstr, 3);
                stream_set_timeout($client, 3);
                fwrite($client, $request);
                stream_socket_shutdown($client, \STREAM_SHUT_WR);
                $result = stream_get_contents($client);
                fclose($client);

                return $result;
            };
            $base = "GET /api/health HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\n";
            foreach (["Host: localhost:{$port}", 'Bad header', 'Host : x', "Origin: x\r\norigin: x",
                "Content-Length: 1\r\nContent-Length: 0", 'Content-Length: -1', 'Transfer-Encoding: chunked',
                'Content-Length: 3'] as $header) {
                $this->assertStringStartsWith('HTTP/1.1 400 ', $send($base.$header."\r\n\r\n"), $header);
            }
            $this->assertStringStartsWith('HTTP/1.1 413 ', $send($base."Content-Length: 4097\r\n\r\n"));
            $this->assertStringStartsWith('HTTP/1.1 431 ', $send($base.'X-Pad: '.str_repeat('a', 8192)."\r\n\r\n"));
            $head = $send("HEAD /missing HTTP/1.1\r\nHost: 127.0.0.1:{$port}\r\n\r\n");
            $this->assertSame('', explode("\r\n\r\n", $head)[1]);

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
        $isWindows = 'Windows' === \PHP_OS_FAMILY;
        if (!$isWindows && (!\function_exists('pcntl_signal') || !\function_exists('posix_kill'))) {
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
            [0 => ['file', self::nullDevice(), 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']],
            $pipes,
            self::rootDir(),
            array_merge(getenv(), ['ZENDTOP_NO_BROWSER' => '1']),
        );
        $this->assertTrue(\is_resource($proc));

        $watchDir = null;
        try {
            $deadline = microtime(true) + ($isWindows ? 10.0 : 5.0);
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
            $pollDeadline = microtime(true) + ($isWindows ? 6.0 : 3.0);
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
            if ($isWindows) {
                self::terminateProcess($proc);
            } else {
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
        }

        // Verify temp dir removed on graceful POSIX SIGTERM (on Windows taskkill /F skips finally, so clean up).
        if (null !== $watchDir) {
            clearstatcache(true, $watchDir);
            if ($isWindows) {
                self::removeDir($watchDir);
            } else {
                $this->assertDirectoryDoesNotExist($watchDir);
            }
        }
        foreach ([$appPort, $webPort] as $p) {
            $rebind = false;
            $bindErr = '';
            $rebindDeadline = microtime(true) + ($isWindows ? 2.0 : 0.5);
            while (microtime(true) < $rebindDeadline) {
                $rebind = @stream_socket_server("tcp://127.0.0.1:{$p}", $e1, $bindErr);
                if (\is_resource($rebind)) {
                    break;
                }
                usleep(50_000);
            }
            $this->assertTrue(\is_resource($rebind), "Port {$p} still occupied after shutdown: {$bindErr}");
            fclose($rebind);
        }
    }

    public function testWatchWithWebFlagFiltersAppsAndReleasesPortOnSigterm(): void
    {
        $isWindows = 'Windows' === \PHP_OS_FAMILY;
        if (!$isWindows && (!\function_exists('pcntl_signal') || !\function_exists('posix_kill'))) {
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
            [0 => ['file', self::nullDevice(), 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']],
            $pipes,
            self::rootDir(),
            array_merge(getenv(), ['ZENDTOP_NO_BROWSER' => '1']),
        );
        $this->assertTrue(\is_resource($proc));

        try {
            $deadline = microtime(true) + ($isWindows ? 10.0 : 4.0);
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
            if ($isWindows) {
                self::terminateProcess($proc);
            } else {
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
        }

        $rebind = false;
        $bindErr = '';
        $rebindDeadline = microtime(true) + ($isWindows ? 2.0 : 0.5);
        while (microtime(true) < $rebindDeadline) {
            $rebind = @stream_socket_server("tcp://127.0.0.1:{$webPort}", $e1, $bindErr);
            if (\is_resource($rebind)) {
                break;
            }
            usleep(50_000);
        }
        $this->assertTrue(\is_resource($rebind), "Watch web port {$webPort} still occupied after shutdown: {$bindErr}");
        fclose($rebind);
    }

    public function testClassViewGroupsByFqnSumsSelfTimeAndSignedNetMemoryWithoutInventingOwnersOrLeakLabels(): void
    {
        $profile = ProfileLoader::fromJson(json_encode([
            'version' => 1,
            'meta' => ['php_version' => '8.4.0', 'script' => 'worker.php', 'wall_ns' => 10_000_000, 'peak_mem_bytes' => 4_000_000, 'total_calls' => 12],
            'funcs' => [
                ['id' => 0, 'name' => '{main:/private/root/worker.php}', 'file' => '/private/root/worker.php', 'line' => 1, 'calls' => 1, 'self_ns' => 100_000, 'incl_ns' => 10_000_000, 'self_alloc' => 0, 'incl_alloc' => 2_000_000, 'self_net_alloc' => -1_048_576],
                ['id' => 1, 'name' => 'App\\Billing\\InvoiceService::build', 'file' => '/private/root/src/Billing/InvoiceService.php', 'line' => 20, 'calls' => 1, 'self_ns' => 1_000_000, 'incl_ns' => 6_000_000, 'self_alloc' => 2048, 'incl_alloc' => 1_050_000, 'self_net_alloc' => 1024],
                ['id' => 2, 'name' => 'App\\Billing\\InvoiceService::rows', 'file' => '/private/root/src/Billing/InvoiceService.php', 'line' => 45, 'calls' => 2, 'self_ns' => 2_500_000, 'incl_ns' => 5_000_000, 'self_alloc' => 1_048_576, 'incl_alloc' => 1_048_576, 'self_net_alloc' => 1_048_576],
                ['id' => 3, 'name' => 'App\\Orders\\InvoiceService::build', 'file' => '/private/root/src/Orders/InvoiceService.php', 'line' => 15, 'calls' => 1, 'self_ns' => 400_000, 'incl_ns' => 400_000, 'self_alloc' => 512, 'incl_alloc' => 512, 'self_net_alloc' => -512],
                ['id' => 4, 'name' => 'App\\Helpers\\format_total', 'file' => '/private/root/src/helpers.php', 'line' => 8, 'calls' => 3, 'self_ns' => 300_000, 'incl_ns' => 300_000, 'self_alloc' => 256, 'incl_alloc' => 256, 'self_net_alloc' => 0],
                ['id' => 5, 'name' => '{closure:/private/root/routes.php:12}', 'file' => '/private/root/routes.php', 'line' => 12, 'calls' => 1, 'self_ns' => 200_000, 'incl_ns' => 200_000, 'self_alloc' => 128, 'incl_alloc' => 128, 'self_net_alloc' => 128],
                ['id' => 6, 'name' => "class@anonymous\0/private/root/Order.php:14\$0::handle", 'file' => '/private/root/Order.php', 'line' => 14, 'calls' => 1, 'self_ns' => 150_000, 'incl_ns' => 150_000, 'self_alloc' => 64, 'incl_alloc' => 64, 'self_net_alloc' => 64],
                ['id' => 7, 'name' => "Base@anonymous\0C:\\secret\\Job.php:9\$1::run", 'file' => 'C:\\secret\\Job.php', 'line' => 9, 'calls' => 1, 'self_ns' => 120_000, 'incl_ns' => 120_000, 'self_alloc' => 64, 'incl_alloc' => 64, 'self_net_alloc' => 0],
                ['id' => 8, 'name' => '{gc}', 'file' => '', 'line' => 0, 'internal' => true, 'calls' => 1, 'self_ns' => 50_000, 'incl_ns' => 50_000, 'self_alloc' => 0, 'incl_alloc' => 0, 'self_net_alloc' => -4096],
            ],
            'nodes' => [
                ['id' => 0, 'parent' => -1, 'func' => 0, 'calls' => 1, 'self_ns' => 100_000, 'incl_ns' => 10_000_000],
                ['id' => 1, 'parent' => 0, 'func' => 1, 'calls' => 1, 'self_ns' => 1_000_000, 'incl_ns' => 6_000_000],
                ['id' => 2, 'parent' => 1, 'func' => 2, 'calls' => 1, 'self_ns' => 1_500_000, 'incl_ns' => 3_000_000],
                ['id' => 3, 'parent' => 0, 'func' => 2, 'calls' => 1, 'self_ns' => 1_000_000, 'incl_ns' => 2_000_000],
                ['id' => 4, 'parent' => 0, 'func' => 3, 'calls' => 1, 'self_ns' => 400_000, 'incl_ns' => 400_000],
                ['id' => 5, 'parent' => 0, 'func' => 4, 'calls' => 3, 'self_ns' => 300_000, 'incl_ns' => 300_000],
                ['id' => 6, 'parent' => 0, 'func' => 5, 'calls' => 1, 'self_ns' => 200_000, 'incl_ns' => 200_000],
                ['id' => 7, 'parent' => 0, 'func' => 6, 'calls' => 1, 'self_ns' => 150_000, 'incl_ns' => 150_000],
                ['id' => 8, 'parent' => 0, 'func' => 7, 'calls' => 1, 'self_ns' => 120_000, 'incl_ns' => 120_000],
            ],
            'sql' => [],
            'http' => [],
        ], \JSON_THROW_ON_ERROR));

        $classes = HtmlFlamegraphExporter::buildClasses($profile);
        $byName = [];
        foreach ($classes as $c) {
            $byName[$c['name']] = $c;
        }

        // Two classes with identical short names stay separate by FQN; selfNs is summed (3.5ms, never 11ms inclusive).
        $this->assertTrue(isset($byName['App\\Billing\\InvoiceService']));
        $this->assertTrue(isset($byName['App\\Orders\\InvoiceService']));
        $this->assertSame(3_500_000, $byName['App\\Billing\\InvoiceService']['selfNs']);
        $this->assertSame(1_049_600, $byName['App\\Billing\\InvoiceService']['selfNet']);
        $this->assertSame(3, $byName['App\\Billing\\InvoiceService']['calls']);
        $this->assertSame(-512, $byName['App\\Orders\\InvoiceService']['selfNet']);

        // Method called from two call sites exposes hottest nodeId and honest nodeCount=2.
        $rowsMethod = $byName['App\\Billing\\InvoiceService']['methods'][0];
        $this->assertSame('rows', $rowsMethod['name']);
        $this->assertSame(2, $rowsMethod['nodeId']);
        $this->assertSame(2, $rowsMethod['nodeCount']);
        $this->assertSame('InvoiceService.php:45', $rowsMethod['loc']);

        // Plain functions, closures, anonymous classes, and runtime frames never invent class owners or leak full paths.
        $this->assertTrue(isset($byName['(functions)']));
        $this->assertSame('function', $byName['(functions)']['kind']);
        $this->assertTrue(isset($byName['(closures)']));
        $this->assertSame('{closure:routes.php:12}', $byName['(closures)']['methods'][0]['name']);
        $this->assertTrue(isset($byName['class@anonymous (Order.php:14)']));
        $this->assertSame('anonymous', $byName['class@anonymous (Order.php:14)']['kind']);
        $this->assertTrue(isset($byName['Base@anonymous (Job.php:9)']));
        $this->assertTrue(isset($byName['{runtime / scripts}']));

        $html = HtmlFlamegraphExporter::export($profile);
        $this->assertStringNotContainsString('/private/root', $html);
        $this->assertStringNotContainsString('C:\\secret', $html);
        $this->assertFalse(stripos($html, 'memory leak'), 'Class view must never label net memory as a leak');
    }

    public function testTenJobWorkerReportBuilderShowsPositiveSelfNetWithoutClaimingLeak(): void
    {
        $outDir = $this->tmpDir().'/worker-10jobs';
        mkdir($outDir, 0700, true);
        $script = $this->tmpDir().'/worker_report.php';
        file_put_contents($script, <<<'PHP'
<?php
final class ReportBuilder {
    public static function rows(): string {
        return str_repeat('r', 1024 * 1024);
    }
}
$retained = [];
$deltas = [];
for ($i = 1; $i <= 10; $i++) {
    $before = memory_get_usage(false);
    $ok = zendtop_start('job-' . $i);
    $data = ReportBuilder::rows();
    if ($i <= 5) {
        unset($data);
    } else {
        $retained[] = $data;
        unset($data);
    }
    if ($ok) {
        zendtop_stop();
    }
    $deltas[$i] = memory_get_usage(false) - $before;
}
echo json_encode($deltas);
PHP);

        [$rc, $out, $err] = self::runShell([
            PHP_BINARY,
            '-d', 'extension="'.self::extPath().'"',
            '-d', 'zendtop.worker=1',
            '-d', 'zendtop.output_dir="'.$outDir.'"',
            '-d', 'zendtop.sample_rate=1',
            '-d', 'zendtop.min_wall_ms=0',
            $script,
        ]);
        $this->assertSame(0, $rc, $err);
        $deltas = json_decode(trim($out), true, 512, \JSON_THROW_ON_ERROR);
        $this->assertCount(10, $deltas);
        // First 5 jobs freed the 1 MB return value; last 5 jobs retained ~1 MB each.
        $this->assertLessThan(100_000, abs($deltas[2]));
        $this->assertGreaterThan(1_000_000, $deltas[8]);

        $files = glob($outDir.'/*.ztp') ?: [];
        sort($files);
        $this->assertCount(10, $files);

        foreach ([$files[1], $files[7]] as $file) {
            $p = ProfileLoader::loadFile($file);
            $classes = HtmlFlamegraphExporter::buildClasses($p);
            $rb = null;
            foreach ($classes as $c) {
                if ('ReportBuilder' === $c['name']) {
                    $rb = $c;
                    break;
                }
            }
            $this->assertNotNull($rb, 'Expected ReportBuilder class group');
            $this->assertGreaterThan(1_000_000, $rb['selfNet']);
            $html = HtmlFlamegraphExporter::export($p);
            $this->assertFalse(stripos($html, 'leak'), 'Report must not label ReportBuilder +1 MB selfNet as a leak');
        }
    }

    public function testVendorFindingAttachesNearestAppCallerAndClassesMarksAppGroups(): void
    {
        $sqlEvents = [];
        for ($i = 1; $i <= 8; $i++) {
            $sqlEvents[] = [
                'sql' => "SELECT * FROM posts WHERE author_id = {$i}",
                'caller' => 'Illuminate\\Database\\Connection::select',
                'file' => '/srv/app/vendor/laravel/framework/Connection.php',
                'line' => 412,
                'ns' => 500_000,
                'start_ns' => $i * 600_000,
                'alloc' => 4096,
                'driver' => 'mysql',
                'node' => 3,
            ];
        }

        $profile = ProfileLoader::fromJson(json_encode([
            'version' => 1,
            'meta' => [
                'php_version' => '8.4.0',
                'script' => '/srv/app/public/index.php',
                'wall_ns' => 10_000_000,
                'peak_mem_bytes' => 4_000_000,
                'total_calls' => 12,
                'total_sql' => 8,
                'total_sql_ns' => 4_000_000,
            ],
            'funcs' => [
                ['id' => 0, 'name' => '{main:/srv/app/public/index.php}', 'file' => '/srv/app/public/index.php', 'line' => 1, 'calls' => 1, 'self_ns' => 100_000, 'incl_ns' => 10_000_000],
                ['id' => 1, 'name' => 'App\\Http\\Controllers\\HomeController::index', 'file' => '/srv/app/app/Http/Controllers/HomeController.php', 'line' => 42, 'calls' => 1, 'self_ns' => 900_000, 'incl_ns' => 9_000_000],
                ['id' => 2, 'name' => 'Illuminate\\Database\\Eloquent\\Builder::get', 'file' => '/srv/app/vendor/laravel/framework/Builder.php', 'line' => 610, 'calls' => 8, 'self_ns' => 1_000_000, 'incl_ns' => 8_000_000],
                ['id' => 3, 'name' => 'Illuminate\\Database\\Connection::select', 'file' => '/srv/app/vendor/laravel/framework/Connection.php', 'line' => 412, 'calls' => 8, 'self_ns' => 5_000_000, 'incl_ns' => 7_000_000],
                ['id' => 4, 'name' => 'PDOStatement::execute', 'file' => '', 'line' => 0, 'internal' => true, 'calls' => 8, 'self_ns' => 2_000_000, 'incl_ns' => 2_000_000],
            ],
            'nodes' => [
                ['id' => 0, 'parent' => -1, 'func' => 0, 'calls' => 1, 'self_ns' => 100_000, 'incl_ns' => 10_000_000],
                ['id' => 1, 'parent' => 0, 'func' => 1, 'calls' => 1, 'self_ns' => 900_000, 'incl_ns' => 9_000_000],
                ['id' => 2, 'parent' => 1, 'func' => 2, 'calls' => 8, 'self_ns' => 1_000_000, 'incl_ns' => 8_000_000],
                ['id' => 3, 'parent' => 2, 'func' => 3, 'calls' => 8, 'self_ns' => 5_000_000, 'incl_ns' => 7_000_000],
                ['id' => 4, 'parent' => 3, 'func' => 4, 'calls' => 8, 'self_ns' => 2_000_000, 'incl_ns' => 2_000_000],
            ],
            'sql' => $sqlEvents,
            'http' => [],
        ], \JSON_THROW_ON_ERROR));

        $vm = HtmlFlamegraphExporter::buildViewModel($profile);
        $this->assertGreaterThan(0, \count($vm['diagnostics']));
        $sqlDiag = $vm['diagnostics'][0];
        $this->assertSame('N+1', $sqlDiag['badge']);
        $this->assertSame('App\\Http\\Controllers\\HomeController::index (HomeController.php:42)', $sqlDiag['appCaller']);
        $this->assertSame(1, $sqlDiag['appNodeId']);
        $this->assertSame(3, $sqlDiag['nodeId']);
        $this->assertStringContainsString('HomeController.php:42', $sqlDiag['advice']);
        $this->assertStringNotContainsString('/srv/app/', $sqlDiag['advice']);

        $byName = [];
        foreach ($vm['classes'] as $c) {
            $byName[$c['name']] = $c;
        }
        $this->assertTrue($byName['App\\Http\\Controllers\\HomeController']['app']);
        $this->assertFalse($byName['Illuminate\\Database\\Connection']['app']);
        $this->assertFalse($byName['PDOStatement']['app']);
        $this->assertFalse($byName['{runtime / scripts}']['app']);
    }

    public function testGitattributesAndInstallScriptExcludeNonRuntimeBloat(): void
    {
        $attrs = (string) file_get_contents(self::rootDir().'/.gitattributes');
        foreach (['* text=auto eol=lf', '*.png binary', '*.gif binary', '/demo/*.html linguist-generated=true', '/demo export-ignore', '/docs export-ignore', '/examples export-ignore', '/tests export-ignore', '/.github export-ignore'] as $rule) {
            $this->assertStringContainsString($rule, $attrs);
        }
        $this->assertStringNotContainsString('/src export-ignore', $attrs);
        $this->assertStringNotContainsString('/ext export-ignore', $attrs);
        $this->assertStringNotContainsString('/bin export-ignore', $attrs);
        $this->assertStringNotContainsString('/llms.txt export-ignore', $attrs);
        $this->assertStringNotContainsString('/skills export-ignore', $attrs);

        $inst = (string) file_get_contents(self::rootDir().'/install.sh');
        $this->assertStringNotContainsString('"${SRC_DIR}/examples"', $inst);
        $this->assertStringContainsString('scripts/build-ext.sh', $inst);
        $this->assertStringContainsString('llms.txt', $inst);
        $this->assertStringContainsString('skills', $inst);
    }

    public function testObsidianThemeGzipCompressionAndStressTestContracts(): void
    {
        $dir = $this->tmpDir().'/obsidian-gzip';
        mkdir($dir, 0700, true);

        $funcs = [];
        $nodes = [];
        for ($i = 0; $i < 120; $i++) {
            $funcs[] = ['id' => $i, 'name' => "App\\Service\\Handler{$i}::run", 'file' => "/app/Handler{$i}.php", 'line' => 12, 'calls' => 2, 'self_ns' => 50_000, 'incl_ns' => 100_000];
            $nodes[] = ['id' => $i, 'parent' => $i === 0 ? -1 : 0, 'func' => $i, 'calls' => 2, 'self_ns' => 50_000, 'incl_ns' => 100_000];
        }
        file_put_contents($dir.'/large.ztp', json_encode([
            'version' => 1,
            'meta' => ['script' => 'index.php', 'http_method' => 'GET', 'http_uri' => '/orders', 'http_status' => 200, 'wall_ns' => 15_000_000, 'peak_mem_bytes' => 2_000_000, 'total_sql' => 1, 'total_sql_ns' => 2_000_000],
            'funcs' => $funcs,
            'nodes' => $nodes,
            'sql_plans' => [['driver' => 'sqlite', 'steps' => [['id' => 1, 'parent' => 0, 'detail' => 'SCAN orders']]]],
            'sql' => [['sql' => 'SELECT id FROM orders WHERE title LIKE ?', 'driver' => 'sqlite', 'ns' => 2_000_000, 'caller' => 'App\\Service\\Handler0::run', 'file' => '/app/Handler0.php', 'line' => 18, 'node' => 0, 'plan' => 0]],
        ], \JSON_THROW_ON_ERROR));

        $store = new CaptureStore($dir);
        $list = $store->listRequests();
        $this->assertSame(1, $list['requests'][0]['sqlFullScans']);

        $proc = WebUiProcess::start(self::rootDir(), $dir, 'watch', 'obsidian-test', null, 0, false);
        try {
            $port = $proc->port();
            $reqCtx = stream_context_create(['http' => ['timeout' => 3]]);
            $html = (string) file_get_contents("http://127.0.0.1:{$port}/", false, $reqCtx);

            // Obsidian dark + light theme tokens and UI interaction contracts.
            foreach (['--bg:#0a0a0d', '--panel:#111116', '--accent:#e0243c', '--bg:#fbfaf9', '--accent:#c41a31', 'aria-pressed="false">Pause', 'Viewing baseline', 'Show ${moreStep} more', 'HTTP ${r.status}'] as $token) {
                $this->assertStringContainsString($token, $html);
            }

            if (\function_exists('gzdecode')) {
                $reqs = json_decode((string) file_get_contents("http://127.0.0.1:{$port}/api/requests", false, $reqCtx), true, 512, \JSON_THROW_ON_ERROR);
                $id = $reqs['requests'][0]['id'];
                $gzCtx = stream_context_create(['http' => ['header' => "Accept-Encoding: gzip\r\n", 'timeout' => 3]]);
                $gzBody = (string) file_get_contents("http://127.0.0.1:{$port}/api/capture/{$id}", false, $gzCtx);
                $hdrs = implode("\n", $http_response_header ?? []);
                $this->assertStringContainsString('Content-Encoding: gzip', $hdrs);
                $this->assertStringContainsString('Vary: Accept-Encoding', $hdrs);
                $decoded = gzdecode($gzBody);
                $this->assertTrue(\is_string($decoded));
                $this->assertLessThan(\strlen($decoded), \strlen($gzBody));
                $parsed = json_decode($decoded, true, 512, \JSON_THROW_ON_ERROR);
                $this->assertCount(120, $parsed['report']['nodes']);
            }
        } finally {
            $proc->stop();
        }
    }

    public function testCaptureStoreKeepsOtherAppNewestRequestInSameSecond(): void
    {
        $apiDir = $this->tmpDir().'/same-sec-api';
        $ordDir = $this->tmpDir().'/same-sec-orders';
        mkdir($apiDir, 0700, true);
        mkdir($ordDir, 0700, true);

        $ordersJson = json_encode(['version' => 1, 'meta' => ['script' => 'orders.php', 'wall_ns' => 5_000_000]], \JSON_THROW_ON_ERROR);
        $apiJson = json_encode(['version' => 1, 'meta' => ['script' => 'api.php', 'wall_ns' => 1_000_000]], \JSON_THROW_ON_ERROR);

        $ts = time();
        for ($i = 1; $i <= 200; $i++) {
            $f = sprintf('%s/%d-2002-%06d.ztp', $ordDir, $ts, $i);
            file_put_contents($f, $ordersJson);
            touch($f, $ts);
        }

        // First poll sees 200 orders; then api arrives later in the same second with a lower PID (1001).
        $store = new CaptureStore(['api' => $apiDir, 'orders' => $ordDir], maxEntries: 200);
        $first = $store->listRequests();
        $this->assertSame(200, $first['total']);

        $apiFile = sprintf('%s/%d-1001-000001.ztp', $apiDir, $ts);
        file_put_contents($apiFile, $apiJson);
        touch($apiFile, $ts);

        $afterApi = $store->listRequests('api');
        $this->assertSame(200, $afterApi['total']);
        $this->assertCount(1, $afterApi['requests']);
        $this->assertSame('api', $afterApi['requests'][0]['app']);
        $this->assertSame('api.php', $afterApi['requests'][0]['display']);

        // Subsequent poll with unchanged files must remain stable with zero churn and keep api visible.
        $all = $store->listRequests();
        $this->assertSame(0, $store->poll());
        $this->assertSame($all, $store->listRequests());
        $this->assertCount(1, $store->listRequests('api')['requests']);

        // Fresh CaptureStore started after all 201 files exist must also include api regardless of dir order.
        foreach ([['api' => $apiDir, 'orders' => $ordDir], ['orders' => $ordDir, 'api' => $apiDir]] as $dirs) {
            $fresh = new CaptureStore($dirs, maxEntries: 200);
            $filtered = $fresh->listRequests('api');
            $this->assertSame(200, $filtered['total']);
            $this->assertCount(1, $filtered['requests']);
            $this->assertSame('api.php', $filtered['requests'][0]['display']);
        }
    }

    public function testCaptureStoreRechecksRecentPreviousSecondPartialWriteAndBuildHelpPrintsUsage(): void
    {
        $dir = $this->tmpDir().'/clock-boundary';
        mkdir($dir, 0700, true);
        $file = $dir.'/late.ztp';
        $valid = '{"version":1,"meta":{"wall_ns":333}}';
        $prevSec = time() - 1;

        file_put_contents($file, str_repeat(' ', \strlen($valid)));
        touch($file, $prevSec);

        $store = new CaptureStore($dir, maxEntries: 4);
        $this->assertSame([], $store->listRequests()['requests']);

        // Overwriting with the same byte size and same previous-second mtime must recover.
        file_put_contents($file, $valid);
        touch($file, $prevSec);
        $recovered = $store->listRequests()['requests'];
        $this->assertCount(1, $recovered);
        $this->assertSame(333, $recovered[0]['wallNs']);

        // zendtop build --help must print usage without compiling.
        [$rc, $out] = self::runShell([PHP_BINARY, self::binPath(), 'build', '--help']);
        $this->assertSame(0, $rc);
        $this->assertStringContainsString('Usage: zendtop build', $out);
    }

    public function testWebUiRelativeWatchDirsXdupBadgesAndBaselinePinGuard(): void
    {
        // #94: relative watch directories resolve against caller cwd before passing to WebUiProcess.
        $base = $this->tmpDir().'/rel-web';
        mkdir($base.'/laravel', 0700, true);
        mkdir($base.'/symfony', 0700, true);
        $xdupJson = json_encode([
            'version' => 1,
            'meta' => ['script' => 'tenant.php', 'wall_ns' => 5_000_000],
            'sql' => [
                ['sql' => 'SELECT name FROM tenants WHERE id = 1', 'file' => '/app/tenant.php', 'line' => 4, 'driver' => 'sqlite', 'ns' => 1000],
                ['sql' => 'SELECT name FROM tenants WHERE id = 1', 'file' => '/app/tenant.php', 'line' => 5, 'driver' => 'sqlite', 'ns' => 1000],
                ['sql' => 'SELECT name FROM tenants WHERE id = 1', 'file' => '/app/tenant.php', 'line' => 6, 'driver' => 'sqlite', 'ns' => 1000],
            ],
        ], \JSON_THROW_ON_ERROR);
        file_put_contents($base.'/laravel/a.ztp', $xdupJson);
        file_put_contents($base.'/symfony/b.ztp', $xdupJson);

        $prevCwd = getcwd();
        $this->assertTrue(\is_string($prevCwd));
        chdir($base);
        try {
            $resolved = \ZendTop\Web\WebUiProcess::resolveWatchDirs(['laravel' => './laravel', 'symfony' => './symfony']);
        } finally {
            chdir($prevCwd);
        }
        $this->assertSame(realpath($base.'/laravel'), $resolved['laravel']);
        $this->assertSame(realpath($base.'/symfony'), $resolved['symfony']);

        // #88: CaptureStore summary + HTML export expose XDUP count and frontend renders XDUP badges.
        $store = new CaptureStore($resolved);
        $listed = $store->listRequests();
        $this->assertSame(2, $listed['total']);
        $this->assertSame(1, $listed['requests'][0]['sqlXdupCount']);

        $prof = \ZendTop\Profile\ProfileLoader::fromJson($xdupJson, $base.'/laravel/a.ztp');
        $html = \ZendTop\Export\HtmlFlamegraphExporter::export($prof);
        $this->assertStringContainsString('"sqlXdup":1', $html);

        $appJs = (string) file_get_contents(\dirname(__DIR__, 2).'/src/Web/assets/app.js');
        $reportJs = (string) file_get_contents(\dirname(__DIR__, 2).'/src/Export/assets/report.js');
        $this->assertStringContainsString('sqlXdupCount', $appJs);
        $this->assertStringContainsString("d.badge === 'XDUP'", $reportJs);
        $this->assertStringContainsString('`${xdup} XDUP`', $reportJs);

        // #86: pressing 'p' is guarded to single view when pin button is enabled.
        $this->assertStringContainsString("if (e.key === 'p' && state.viewMode === 'single' && state.selectedId && !btnPin.disabled)", $appJs);
    }
}
