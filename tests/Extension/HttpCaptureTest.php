<?php

declare(strict_types=1);

namespace ZendTop\Tests\Extension;

use ZendTop\Export\HtmlFlamegraphExporter;
use ZendTop\Profile\Diagnostic;
use ZendTop\Profile\HttpEvent;
use ZendTop\Profile\HttpGroup;
use ZendTop\Profile\ProfileLoader;
use ZendTop\Sql\UrlNormalizer;
use ZendTop\Tests\TestCase;
use ZendTop\Tui\Ansi;
use ZendTop\Tui\App;
use ZendTop\Tui\AppState;
use ZendTop\Tui\DashboardRenderer;

final class HttpCaptureTest extends TestCase
{
    public function testUrlNormalizerCollapsesNumericUuidAndHexSegments(): void
    {
        $this->assertSame(
            'https://api.example.com/v1/users/{id}/orders/{uuid}/blob/{hash}',
            UrlNormalizer::normalize('https://api.example.com/v1/users/42/orders/550e8400-e29b-41d4-a716-446655440000/blob/deadbeef0123456789abcdef'),
        );
    }

    public function testCurlAndFileGetContentsCaptureSanitizedUrlsAndDetectLoops(): void
    {
        $srvFile = $this->tmpDir().'/http_srv.php';
        file_put_contents($srvFile, '<?php echo "OK";');
        $port = self::allocateFreePort();
        $nullDev = self::nullDevice();

        $srv = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", $srvFile],
            [0 => ['file', $nullDev, 'r'], 1 => ['file', $nullDev, 'w'], 2 => ['file', $nullDev, 'w']],
            $pipes,
        );

        try {
            $this->assertTrue(self::waitForPort($port));

            $client = $this->tmpDir().'/http_client.php';
            $out = $this->tmpDir().'/http_client.ztp';
            file_put_contents($client, <<<PHP
<?php
function fetchAll(int \$port): void {
    @file_get_contents("http://alice:supersecret@127.0.0.1:{\$port}/v1/profile?api_key=sk_live_999#frag");
    file_get_contents(__FILE__);
    if (function_exists('curl_init')) {
        \$ch = curl_init("http://127.0.0.1:{\$port}/v1/orders/101?token=a");
        curl_setopt(\$ch, CURLOPT_RETURNTRANSFER, true);
        \$ch2 = curl_copy_handle(\$ch);
        @curl_close(\$ch2); // A no-op on PHP 8, deprecated since 8.5.
        curl_exec(\$ch2);
        foreach ([101, 102, 103] as \$id) {
            curl_setopt_array(\$ch, [CURLOPT_URL => "http://127.0.0.1:{\$port}/v1/orders/{\$id}?token=b"]);
            curl_exec(\$ch);
        }
        try {
            curl_setopt_array(\$ch, [0 => 42, CURLOPT_URL => "http://127.0.0.1:{\$port}/wrong"]);
        } catch (ValueError) {
        }
        curl_exec(\$ch);
        curl_setopt(\$ch, CURLOPT_URL, "http://127.0.0.1:{\$port}/restored");
        curl_exec(\$ch);
        curl_reset(\$ch);
        @curl_exec(\$ch);
    }
}
fetchAll({$port});
PHP);

            [$code] = self::runShell([
                PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.output="'.$out.'"', $client,
            ]);
            $this->assertSame(0, $code);

            $raw = (string) file_get_contents($out);
            $this->assertStringNotContainsString('supersecret', $raw);
            $this->assertStringNotContainsString('sk_live_999', $raw);
            $this->assertStringNotContainsString('token=a', $raw);

            $prof = ProfileLoader::loadFile($out);
            $expectedTotal = \function_exists('curl_init') ? 6 : 1;
            $this->assertSame($expectedTotal, $prof->totalHttp);
            $this->assertGreaterThan(0, $prof->totalHttpNs);
            $this->assertSame("http://127.0.0.1:{$port}/v1/profile", $prof->httpEvents[0]->url);
            $this->assertSame('fetchAll', $prof->httpEvents[0]->caller);
            $end = 0;
            foreach ($prof->httpEvents as $event) {
                $this->assertGreaterThanOrEqual($end, $event->startNs);
                $end = $event->startNs + $event->ns;
            }
            $this->assertGreaterThanOrEqual($end, $prof->wallNs);

            if (\function_exists('curl_init')) {
                $this->assertSame(1, $prof->httpDropped);
                $this->assertStringNotContainsString('/wrong', $raw);
                $this->assertSame("http://127.0.0.1:{$port}/restored", $prof->httpEvents[5]->url);
                $loopGroup = null;
                foreach ($prof->httpGroups() as $g) {
                    if (str_contains($g->normalizedUrl, '/v1/orders/{id}') && HttpGroup::SEVERITY_N_PLUS_ONE === $g->severity) {
                        $loopGroup = $g;
                    }
                }
                $this->assertNotNull($loopGroup);
                $this->assertSame(3, $loopGroup->count);
                $this->assertSame(1, $prof->httpNPlusOneCount());
            }
        } finally {
            self::terminateProcess($srv);
        }
    }

    public function testCurlHandleReuseDoesNotCarryOverThePreviousUrl(): void
    {
        if (!\function_exists('curl_init')) {
            $this->markTestSkipped('cURL not loaded');
        }
        $out = $this->tmpDir().'/reuse.ztp';
        [$code, , $err] = self::runShell([
            PHP_BINARY, '-d', 'extension='.self::extPath(), '-r', <<<'PHP'
$empty = curl_init();
foreach (['init', 'copy'] as $mode) {
    $old = curl_init('http://127.0.0.1/old');
    unset($old);
    $ch = $mode === 'init' ? curl_init() : curl_copy_handle($empty);
    curl_exec($ch);
    unset($ch);
}
PHP,
        ], ['ZENDTOP_OUT' => $out]);
        $this->assertSame(0, $code, $err);
        $this->assertSame(0, ProfileLoader::loadFile($out)->totalHttp);
    }

    public function testSequentialHttpChainsHandleOverlapGapsAndUntimedEvents(): void
    {
        // Untimed legacy events never invent a chain
        $untimed = [
            new HttpEvent('https://api.a.test/one', 10_000_000, 0, 'Sync::run', 'a.php', 10, null),
            new HttpEvent('https://api.b.test/two', 10_000_000, 0, 'Sync::run', 'a.php', 11, null),
        ];
        $this->assertSame([], UrlNormalizer::sequentialChains($untimed));

        // Overlapping events (e.g. concurrent child processes) are not sequential
        $overlapping = [
            new HttpEvent('https://api.a.test/one', 10_000_000, 0, 'Sync::run', 'a.php', 10, 1_000_000),
            new HttpEvent('https://api.b.test/two', 10_000_000, 0, 'Sync::run', 'a.php', 11, 5_000_000),
        ];
        $this->assertSame([], UrlNormalizer::sequentialChains($overlapping));

        // Large gap (> 10ms) splits calls so unrelated phases do not merge
        $gapped = [
            new HttpEvent('https://api.a.test/one', 5_000_000, 0, 'Sync::run', 'a.php', 10, 1_000_000),
            new HttpEvent('https://api.b.test/two', 5_000_000, 0, 'Sync::run', 'a.php', 11, 30_000_000),
        ];
        $this->assertSame([], UrlNormalizer::sequentialChains($gapped));

        // Three back-to-back distinct API calls produce one chain with exact parallel savings
        $seq = [
            new HttpEvent('https://api.stripe.com/v1/customers/42', 12_000_000, 0, 'Checkout::load', 'Checkout.php', 20, 1_000_000),
            new HttpEvent('https://api.sendgrid.com/v3/templates', 8_000_000, 0, 'Checkout::load', 'Checkout.php', 21, 13_500_000),
            new HttpEvent('https://api.tax.test/v1/rates', 5_000_000, 0, 'Checkout::load', 'Checkout.php', 22, 22_000_000),
        ];
        $chains = UrlNormalizer::sequentialChains($seq);
        $this->assertCount(1, $chains);
        $this->assertSame(3, $chains[0]->count);
        $this->assertSame(25_000_000, $chains[0]->totalNs);
        $this->assertSame(12_000_000, $chains[0]->longestNs);
        $this->assertSame(13_000_000, $chains[0]->saveableNs());
        $this->assertSame([
            'https://api.stripe.com/v1/customers/{id}',
            'https://api.sendgrid.com/v3/templates',
            'https://api.tax.test/v1/rates',
        ], $chains[0]->endpoints);

        // Multi-process merged profiles do not claim cross-process HTTP calls were sequential
        $multiProc = ProfileLoader::fromJson(json_encode([
            'version' => 1,
            'meta' => ['wall_ns' => 30_000_000, 'processes' => 2],
            'http' => [
                ['url' => 'https://api.a.test/one', 'ns' => 10_000_000, 'start_ns' => 1_000_000],
                ['url' => 'https://api.b.test/two', 'ns' => 10_000_000, 'start_ns' => 12_000_000],
            ],
        ], \JSON_THROW_ON_ERROR));
        $this->assertSame([], $multiProc->httpChains());
    }

    public function testNestedRequestDoesNotBorrowItsParentsEndTime(): void
    {
        $events = [
            new HttpEvent('https://api.test/outer', 100_000_000, 0, 'load', 'a.php', 1, 0),
            new HttpEvent('https://api.test/inner', 7_000_000, 0, 'callback', 'a.php', 2, 5_000_000),
            new HttpEvent('https://api.test/next', 5_000_000, 0, 'load', 'a.php', 3, 101_000_000),
            new HttpEvent('https://api.test/last', 6_000_000, 0, 'load', 'a.php', 4, 106_000_000),
        ];
        $chains = UrlNormalizer::sequentialChains($events);
        $this->assertCount(1, $chains);
        $this->assertSame(['https://api.test/next', 'https://api.test/last'], $chains[0]->endpoints);
        $this->assertSame(5_000_000, $chains[0]->saveableNs());
    }

    public function testHttpChainOpensItsOwnCallsiteAndLeavesOtherLoopsAlone(): void
    {
        $site = ['caller' => 'load', 'file' => 'a.php', 'line' => 8];
        $call = ['url' => 'https://api.test/users/1', 'ns' => 5_000_000];
        foreach ([['line' => 4], ['file' => 'b.php'], ['caller' => 'other'], ['url' => 'https://api.test/orders']] as $change) {
            $other = $change + $site + $call;
            $profile = ProfileLoader::fromJson(json_encode(['version' => 1, 'http' => [
                ['start_ns' => 0] + $other,
                ['start_ns' => 30_000_000] + $other,
                ['start_ns' => 60_000_000] + $other,
                ['start_ns' => 90_000_000] + $site + $call,
                ['start_ns' => 95_000_000, 'url' => 'https://api.test/users/2'] + $site + $call,
            ]], \JSON_THROW_ON_ERROR));
            $findings = $profile->diagnostics();
            $this->assertFalse(isset($findings[0]->metrics['Parallel est']));
            $this->assertSame(Diagnostic::KIND_HTTP_SEQ, $findings[1]->kind);
            $state = new AppState($profile);
            $state->overviewCursor = 1;
            (new App(self::dummyDriver()))->handleKey($state, 'enter', 80, 22);
            $this->assertSame(AppState::TAB_SQL, $state->tab);
            $this->assertSame(1, $state->sqlCursor);
        }
    }

    public function testOnlyAWholeLoopGetsItsOwnParallelEstimate(): void
    {
        $event = ['url' => 'https://api.test/users/1', 'ns' => 5_000_000, 'line' => 8];
        $loop = [
            ['start_ns' => 0] + $event,
            ['start_ns' => 5_000_000] + $event,
            ['start_ns' => 10_000_000] + $event,
        ];
        $findings = static fn (array $http): array => ProfileLoader::fromJson(
            json_encode(['version' => 1, 'http' => $http], \JSON_THROW_ON_ERROR),
        )->diagnostics();
        $whole = $findings($loop);
        $this->assertCount(1, $whole);
        $this->assertSame('15.00ms (longest 5.00ms)', $whole[0]->metrics['Sequential']);

        $partial = $findings([...$loop, ['start_ns' => 35_000_000] + $event]);
        $this->assertFalse(isset($partial[0]->metrics['Sequential']));
        $this->assertSame(Diagnostic::KIND_HTTP_SEQ, $partial[1]->kind);

        // Both the loop and the chain have three calls, but only two are shared.
        foreach ([['line' => 9], ['file' => 'b.php'], ['caller' => 'other'], ['url' => 'https://api.test/orders']] as $change) {
            $split = $findings([
                $loop[0], $loop[1], ['start_ns' => 10_000_000] + $change + $event, ['start_ns' => 35_000_000] + $event,
            ]);
            $this->assertFalse(isset($split[0]->metrics['Sequential']));
            $this->assertSame(Diagnostic::KIND_HTTP_SEQ, $split[1]->kind);
        }
    }

    public function testRealSequentialCurlCallsSurfaceInDiagnosticsSummaryTuiAndHtml(): void
    {
        if (!\function_exists('curl_init')) {
            $this->markTestSkipped('cURL not loaded');
        }

        $srvFile = $this->tmpDir().'/seq_srv.php';
        file_put_contents($srvFile, '<?php usleep(3500); echo "OK";');
        $port = self::allocateFreePort();
        $nullDev = self::nullDevice();

        $srv = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", $srvFile],
            [0 => ['file', $nullDev, 'r'], 1 => ['file', $nullDev, 'w'], 2 => ['file', $nullDev, 'w']],
            $pipes,
        );

        try {
            $this->assertTrue(self::waitForPort($port));

            $client = $this->tmpDir().'/seq_client.php';
            $out = $this->tmpDir().'/seq_client.ztp';
            file_put_contents($client, <<<PHP
<?php
function loadDashboard(int \$port): void {
    foreach (['/v1/users', '/v1/orders', '/v1/inventory'] as \$path) {
        \$ch = curl_init("http://127.0.0.1:{\$port}{\$path}");
        curl_setopt(\$ch, CURLOPT_RETURNTRANSFER, true);
        curl_exec(\$ch);
    }
}
loadDashboard({$port});
PHP);

            [$code] = self::runShell([
                PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $out, '--', PHP_BINARY, $client,
            ]);
            $this->assertSame(0, $code);

            // Verify the real capture before removing scheduler gaps for the UI checks.
            $data = json_decode((string) file_get_contents($out), true, 512, \JSON_THROW_ON_ERROR);
            $this->assertCount(3, $data['http']);
            $end = $offset = 0;
            foreach (['users', 'orders', 'inventory'] as $i => $resource) {
                $event = $data['http'][$i];
                $this->assertSame("http://127.0.0.1:{$port}/v1/{$resource}", $event['url']);
                $this->assertTrue($event['start_ns'] >= $end);
                $this->assertGreaterThan(0, $event['ns']);
                $end = $event['start_ns'] + $event['ns'];
                $data['http'][$i]['start_ns'] = $offset;
                $offset += $event['ns'];
            }

            // A busy runner can pause between curl_exec calls longer than the 10 ms chain limit.
            $out = $this->tmpDir().'/seq_adjacent.ztp';
            file_put_contents($out, json_encode($data, \JSON_THROW_ON_ERROR));
            [$code, $summary] = self::runShell([PHP_BINARY, self::binPath(), 'view', '--summary', $out]);
            $this->assertSame(0, $code);
            $this->assertStringContainsString('[SEQ ]', $summary);
            $this->assertStringContainsString('longest ', $summary);

            $prof = ProfileLoader::loadFile($out);
            $chains = $prof->httpChains();
            $this->assertCount(1, $chains);
            $this->assertSame(3, $chains[0]->count);
            $this->assertGreaterThan(4_000_000, $chains[0]->saveableNs());

            $seqDiag = null;
            foreach ($prof->diagnostics() as $d) {
                if (Diagnostic::KIND_HTTP_SEQ === $d->kind) {
                    $seqDiag = $d;
                }
            }
            $this->assertNotNull($seqDiag);
            $this->assertSame('SEQ', $seqDiag->badge);
            $this->assertCount(3, $seqDiag->endpoints);

            $state = new AppState($prof);
            $ov = Ansi::strip(DashboardRenderer::renderFrame($state, 128, 34));
            $this->assertStringContainsString('SEQ', $ov);
            $this->assertStringContainsString('Sequential Endpoints', $ov);

            $app = new App(self::dummyDriver());
            $app->handleKey($state, 'enter', 128, 34);
            $this->assertSame(AppState::TAB_SQL, $state->tab);

            $html = HtmlFlamegraphExporter::export($prof);
            $this->assertStringContainsString('"httpChains":[', $html);
            $this->assertStringContainsString('sequential HTTP calls', $html);
        } finally {
            self::terminateProcess($srv);
        }
    }

    public function testCurlMultiKeepsPoolsSeparateWhenPhpReusesObjectIds(): void
    {
        if (!\function_exists('curl_multi_init')) {
            $this->markTestSkipped('cURL multi not loaded');
        }

        $out = $this->tmpDir().'/pools.ztp';
        [$code, , $err] = self::runShell([
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-r', <<<'PHP'
// An invalid port completes locally without touching the network.
$url = 'http://127.0.0.1:65536/';
$unused = curl_init($url.'never');
$pool = curl_multi_init();
curl_multi_add_handle($pool, $unused);
unset($pool);
$other = curl_multi_init();
curl_multi_exec($other, $active);

for ($i = 0; $i < 4; ++$i) {
    $pool = curl_multi_init();
    $ch = curl_init($url.'sent'.$i);
    curl_multi_add_handle($pool, $ch);
    curl_multi_remove_handle($other, $ch);
    curl_multi_exec($pool, $active);
    unset($pool, $ch);
}
PHP,
        ], ['ZENDTOP_OUT' => $out]);
        $this->assertSame(0, $code, $err);
        $events = ProfileLoader::loadFile($out)->httpEvents;
        $names = array_map(static fn (HttpEvent $event): string => basename($event->url), $events);
        sort($names);
        $this->assertSame(['sent0', 'sent1', 'sent2', 'sent3'], $names);
    }

    public function testCurlMultiRetainsCompletionTimesUntilInfoRead(): void
    {
        if (!\function_exists('curl_getinfo') || !\defined('CURLINFO_TOTAL_TIME_T')) {
            $this->markTestSkipped('cURL transfer timings unavailable');
        }

        $port = self::allocateFreePort();
        $null = self::nullDevice();
        $server = $this->tmpDir().'/server.php';
        file_put_contents($server, '<?php echo "ok";');
        $srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $server],
            [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes);
        try {
            $this->assertTrue(self::waitForPort($port));
            $out = $this->tmpDir().'/staggered.ztp';
            [$code, $stdout, $err] = self::runShell([
                PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.all_internals=1', '-r', <<<'PHP'
$base = 'http://127.0.0.1:'.$argv[1];
$pool = curl_multi_init();
$first = curl_init($base.'/first');
$bad = curl_init('http://127.0.0.1:65536/bad');
curl_setopt($first, CURLOPT_RETURNTRANSFER, true);
curl_multi_add_handle($pool, $first);
curl_multi_add_handle($pool, $bad);
curl_multi_exec($pool, $active);
// The invalid URL has already failed. Defer reading the queue until both real calls finish.
$late = curl_init($base.'/late');
curl_setopt($late, CURLOPT_RETURNTRANSFER, true);
curl_multi_add_handle($pool, $late);
do {
    curl_multi_exec($pool, $active);
    if ($active) curl_multi_select($pool, 0.05);
} while ($active);
curl_multi_remove_handle($pool, $first);
while ($done = curl_multi_info_read($pool)) {
    curl_multi_remove_handle($pool, $done['handle']);
}
echo json_encode([curl_getinfo($bad, CURLINFO_TOTAL_TIME_T), curl_getinfo($first, CURLINFO_TOTAL_TIME_T)]);
PHP, '--', (string) $port,
            ], ['ZENDTOP_OUT' => $out]);
            $this->assertSame(0, $code, $err);
            $profile = ProfileLoader::loadFile($out);
            $this->assertCount(3, $profile->httpEvents);
            $byName = [];
            foreach ($profile->httpEvents as $event) {
                $byName[basename($event->url)] = $event;
            }
            $this->assertSame($byName['first']->startNs, $byName['bad']->startNs);
            [$bad, $first] = json_decode($stdout, true, flags: \JSON_THROW_ON_ERROR);
            // libcurl rounds to microseconds. The profiler caps transfers at the end of exec.
            $this->assertLessThan(2_000, abs(1000 * $bad - $byName['bad']->ns));
            $this->assertLessThan(2_000, abs(1000 * $first - $byName['first']->ns));
            $this->assertSame(2, array_column($profile->funcs, 'calls', 'name')['curl_getinfo']);
        } finally {
            self::terminateProcess($srv);
        }
    }

    public function testCurlUsesTransactionAtDispatchEvenWithCallbacksOrUnreadCompletions(): void
    {
        if (!\function_exists('curl_multi_init')) {
            $this->markTestSkipped('ext-curl not loaded');
        }
        $port = self::allocateFreePort();
        $null = self::nullDevice();
        $server = $this->tmpDir().'/server.php';
        file_put_contents($server, '<?php echo "ok";');
        $srv = proc_open([PHP_BINARY, '-S', "127.0.0.1:{$port}", $server],
            [0 => ['file', $null, 'r'], 1 => ['file', $null, 'w'], 2 => ['file', $null, 'w']], $pipes);
        try {
            $this->assertTrue(self::waitForPort($port));
            $out = $this->tmpDir().'/dispatch.ztp';
            [$code, , $err] = self::runShell([
                PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-r', <<<'PHP'
$pdo = new PDO('sqlite::memory:');
$base = 'http://127.0.0.1:'.$argv[1];
$begin = $pdo->beginTransaction(...);
$begin();
$ch = curl_init($base.'/callback');
curl_setopt($ch, CURLOPT_WRITEFUNCTION, function ($ch, $data) use ($pdo) {
    $pdo->commit();
    return strlen($data);
});
curl_exec($ch);
$pool = curl_multi_init();
foreach (['before', 'during'] as $path) {
    if ('during' === $path) $begin();
    $ch = curl_init($base.'/'.$path);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_multi_add_handle($pool, $ch);
    do {
        curl_multi_exec($pool, $active);
        if ($active) curl_multi_select($pool, 0.05);
    } while ($active);
}
$pdo->rollBack();
while ($done = curl_multi_info_read($pool)) {
    curl_multi_remove_handle($pool, $done['handle']);
}
PHP, '--', (string) $port,
            ], ['ZENDTOP_OUT' => $out]);
            $this->assertSame(0, $code, $err);
            $profile = ProfileLoader::loadFile($out);
            $this->assertCount(3, $profile->httpEvents);
            $this->assertSame(['callback', 'during'], array_map('basename', array_column($profile->transactionHttpEvents(), 'url')));
        } finally {
            self::terminateProcess($srv);
        }
    }

    public function testCurlMultiDoesNotInvokeAUserReplacementForCurlGetinfo(): void
    {
        if (!\function_exists('curl_multi_init')) {
            $this->markTestSkipped('cURL multi not loaded');
        }

        $out = $this->tmpDir().'/fallback.ztp';
        [$code, , $err] = self::runShell([
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'disable_functions=curl_getinfo', '-r', <<<'PHP'
$pool = curl_multi_init();
$ch = curl_init('http://127.0.0.1:65536/bad');
for ($i = 0; $i < 2; ++$i) {
    if ($i === 1) {
        function curl_getinfo() { throw new LogicException('unexpected callback'); }
    }
    curl_multi_add_handle($pool, $ch);
    curl_multi_exec($pool, $active);
    curl_multi_info_read($pool);
    curl_multi_remove_handle($pool, $ch);
}
PHP,
        ], ['ZENDTOP_OUT' => $out]);
        $this->assertSame(0, $code, $err);
        $this->assertSame(2, ProfileLoader::loadFile($out)->totalHttp);
    }

    public function testCurlMultiCapturesConcurrentAndFallbackTransfersWithoutFalseSequentialFlag(): void
    {
        if (!\function_exists('curl_multi_init')) {
            $this->markTestSkipped('cURL multi not loaded');
        }

        $port = self::allocateFreePort();
        $srvFile = $this->tmpDir().'/async_http_srv.php';
        // Non-blocking stream_select server handles multiple concurrent sockets on POSIX and Windows.
        file_put_contents($srvFile, <<<PHP
<?php
\$srv = stream_socket_server('tcp://127.0.0.1:{$port}', \$errno, \$errstr);
if (!\$srv) {
    fwrite(STDERR, "bind failed: {\$errstr}\\n");
    exit(1);
}
stream_set_blocking(\$srv, false);
\$clients = [];
\$deadline = hrtime(true) + 15_000_000_000;
while (hrtime(true) < \$deadline) {
    \$read = [\$srv];
    foreach (\$clients as \$id => \$c) {
        if (!\$c['ready']) {
            \$read[] = \$c['sock'];
        }
    }
    \$w = \$e = null;
    @stream_select(\$read, \$w, \$e, 0, 5000);
    if (in_array(\$srv, \$read, true)) {
        while (\$conn = @stream_socket_accept(\$srv, 0)) {
            stream_set_blocking(\$conn, false);
            \$clients[(int) \$conn] = ['sock' => \$conn, 'buf' => '', 'ready' => false, 'sendAt' => 0];
        }
    }
    \$now = hrtime(true);
    foreach (\$clients as \$id => &\$c) {
        if (!\$c['ready'] && in_array(\$c['sock'], \$read, true)) {
            \$chunk = fread(\$c['sock'], 4096);
            if (\$chunk === '' || \$chunk === false) {
                if (feof(\$c['sock'])) {
                    fclose(\$c['sock']);
                    unset(\$clients[\$id]);
                    continue;
                }
            } else {
                \$c['buf'] .= \$chunk;
                if (str_contains(\$c['buf'], "\\r\\n\\r\\n")) {
                    \$delayMs = 10;
                    if (preg_match('#GET /delay/(\d+)#', \$c['buf'], \$m)) {
                        \$delayMs = min(200, max(1, (int) \$m[1]));
                    }
                    \$c['ready'] = true;
                    \$c['sendAt'] = \$now + \$delayMs * 1_000_000;
                }
            }
        }
        if (\$c['ready'] && \$now >= \$c['sendAt']) {
            @fwrite(\$c['sock'], "HTTP/1.1 200 OK\\r\\nContent-Length: 2\\r\\nConnection: close\\r\\n\\r\\nOK");
            fclose(\$c['sock']);
            unset(\$clients[\$id]);
        }
    }
    unset(\$c);
}
PHP);

        $nullDev = self::nullDevice();
        $srv = proc_open(
            [PHP_BINARY, $srvFile],
            [0 => ['file', $nullDev, 'r'], 1 => ['file', $nullDev, 'w'], 2 => ['file', $nullDev, 'w']],
            $pipes,
        );

        try {
            $this->assertTrue(self::waitForPort($port));

            $client = $this->tmpDir().'/multi_client.php';
            $out = $this->tmpDir().'/multi_client.ztp';
            file_put_contents($client, <<<PHP
<?php
function runConcurrentPool(int \$port): void {
    \$mh = curl_multi_init();
    \$handles = [];
    foreach ([20, 55, 90] as \$ms) {
        \$ch = curl_init("http://bob:topsecret@127.0.0.1:{\$port}/delay/{\$ms}?token=xyz");
        curl_setopt(\$ch, CURLOPT_RETURNTRANSFER, true);
        curl_multi_add_handle(\$mh, \$ch);
        \$handles[] = \$ch;
    }
    do {
        \$status = curl_multi_exec(\$mh, \$active);
        if (\$active) {
            curl_multi_select(\$mh, 0.05);
        }
        while (false !== (\$info = curl_multi_info_read(\$mh))) {
            curl_multi_remove_handle(\$mh, \$info['handle']);
        }
    } while (\$active && \$status === CURLM_OK);
    curl_multi_close(\$mh);
}

function runFallbackAndEdgeCases(int \$port): void {
    // 1. Remove-only path (no curl_multi_info_read)
    \$mh = curl_multi_init();
    \$ch = curl_init("http://127.0.0.1:{\$port}/delay/15?step=remove");
    curl_setopt(\$ch, CURLOPT_RETURNTRANSFER, true);
    curl_multi_add_handle(\$mh, \$ch);
    do {
        \$status = curl_multi_exec(\$mh, \$active);
        if (\$active) {
            curl_multi_select(\$mh, 0.05);
        }
    } while (\$active && \$status === CURLM_OK);
    curl_multi_remove_handle(\$mh, \$ch);

    // 2. Added then removed before curl_multi_exec must not record a fake request
    \$unused = curl_init("http://127.0.0.1:{\$port}/never-sent");
    curl_multi_add_handle(\$mh, \$unused);
    curl_multi_remove_handle(\$mh, \$unused);

    // 3. Failed curl_setopt_array sentinel inside curl_multi increments http_dropped
    \$bad = curl_init("http://127.0.0.1:{\$port}/delay/10");
    curl_setopt(\$bad, CURLOPT_RETURNTRANSFER, true);
    try {
        curl_setopt_array(\$bad, [0 => 1, CURLOPT_URL => "http://127.0.0.1:{\$port}/wrong"]);
    } catch (ValueError) {
    }
    curl_multi_add_handle(\$mh, \$bad);
    do {
        \$status = curl_multi_exec(\$mh, \$active);
        if (\$active) {
            curl_multi_select(\$mh, 0.05);
        }
    } while (\$active && \$status === CURLM_OK);
    curl_multi_close(\$mh);

    // 4. Abandoned multi handle (no remove, no close) flushes cleanly at shutdown
    \$mh2 = curl_multi_init();
    \$ch2 = curl_init("http://127.0.0.1:{\$port}/delay/15?step=abandoned");
    curl_setopt(\$ch2, CURLOPT_RETURNTRANSFER, true);
    curl_multi_add_handle(\$mh2, \$ch2);
    do {
        \$status = curl_multi_exec(\$mh2, \$active);
        if (\$active) {
            curl_multi_select(\$mh2, 0.05);
        }
    } while (\$active && \$status === CURLM_OK);
}

runConcurrentPool({$port});
usleep(15000);
runFallbackAndEdgeCases({$port});
PHP);

            [$code, , $err] = self::runShell([
                PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.output="'.$out.'"', $client,
            ]);
            $this->assertSame(0, $code, $err);

            $raw = (string) file_get_contents($out);
            $this->assertStringNotContainsString('topsecret', $raw);
            $this->assertStringNotContainsString('token=xyz', $raw);
            $this->assertStringNotContainsString('/never-sent', $raw);
            $this->assertStringNotContainsString('/wrong', $raw);

            $prof = ProfileLoader::loadFile($out);
            $this->assertSame(5, $prof->totalHttp);
            $this->assertSame(1, $prof->httpDropped);

            $poolEvents = array_values(array_filter(
                $prof->httpEvents,
                static fn (HttpEvent $ev): bool => 'runConcurrentPool' === $ev->caller,
            ));
            $this->assertCount(3, $poolEvents);
            // All 3 concurrent handles started in the same curl_multi_exec call and overlap.
            $this->assertSame($poolEvents[0]->startNs, $poolEvents[1]->startNs);
            $this->assertSame($poolEvents[0]->startNs, $poolEvents[2]->startNs);
            $durations = array_map(static fn (HttpEvent $ev): int => $ev->ns, $poolEvents);
            sort($durations);
            $this->assertGreaterThan($durations[0] + 25_000_000, $durations[2]);

            // Overlapping parallel calls have strictly smaller wall union than cumulative total.
            $this->assertLessThan($prof->totalHttpNs, $prof->httpWallNs());
            $this->assertSame([], $prof->httpChains());

            $fallbackEvents = array_values(array_filter(
                $prof->httpEvents,
                static fn (HttpEvent $ev): bool => 'runFallbackAndEdgeCases' === $ev->caller,
            ));
            $this->assertCount(2, $fallbackEvents);
            foreach ($fallbackEvents as $ev) {
                $this->assertGreaterThan(5_000_000, $ev->ns);
            }

            // Concurrent loop calls never print >100% of wall time in diagnostics.
            $parallelLoop = ProfileLoader::fromJson(json_encode([
                'version' => 1,
                'meta' => ['wall_ns' => 50_000_000, 'total_http' => 3, 'total_http_ns' => 120_000_000],
                'http' => [
                    ['url' => 'https://api.test/items/1', 'start_ns' => 5_000_000, 'ns' => 40_000_000, 'caller' => 'pool', 'file' => 'a.php', 'line' => 5],
                    ['url' => 'https://api.test/items/2', 'start_ns' => 5_000_000, 'ns' => 40_000_000, 'caller' => 'pool', 'file' => 'a.php', 'line' => 5],
                    ['url' => 'https://api.test/items/3', 'start_ns' => 5_000_000, 'ns' => 40_000_000, 'caller' => 'pool', 'file' => 'a.php', 'line' => 5],
                ],
            ], \JSON_THROW_ON_ERROR));
            $this->assertSame(40_000_000, $parallelLoop->httpWallNs());
            $diags = $parallelLoop->diagnostics();
            $this->assertSame(Diagnostic::KIND_HTTP, $diags[0]->kind);
            $this->assertStringContainsString('cumulative', $diags[0]->summary);
            $this->assertStringContainsString('(parallel)', $diags[0]->metrics['Total HTTP']);
        } finally {
            self::terminateProcess($srv);
        }
    }

    public function testCurlCapturesStringableUriAndSchemelessUrlsWithoutExtraToString(): void
    {
        if (!\function_exists('curl_init')) {
            $this->markTestSkipped('cURL not loaded');
        }

        $srvFile = $this->tmpDir().'/uri_srv.php';
        file_put_contents($srvFile, '<?php echo "ok";');
        $port = self::allocateFreePort();
        $nullDev = self::nullDevice();
        $srv = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", $srvFile],
            [0 => ['file', $nullDev, 'r'], 1 => ['file', $nullDev, 'w'], 2 => ['file', $nullDev, 'w']],
            $pipes,
        );

        try {
            $this->assertTrue(self::waitForPort($port));
            $client = $this->tmpDir().'/uri_client.php';
            $out = $this->tmpDir().'/uri_client.ztp';
            file_put_contents($client, <<<PHP
<?php
final class TestUri implements Stringable {
    public int \$calls = 0;
    public function __construct(private string \$url) {}
    public function __toString(): string {
        \$this->calls++;
        return \$this->url;
    }
}
\$uri = new TestUri("http://user:topsecret@127.0.0.1:{$port}/orders?token=abc");
for (\$i = 0; \$i < 3; \$i++) {
    \$ch = curl_init();
    curl_setopt_array(\$ch, [
        CURLOPT_URL => \$uri,
        CURLOPT_RETURNTRANSFER => true,
    ]);
    curl_exec(\$ch);
}
echo "CALLS={\$uri->calls}\\n";

// Schemeless host:port/path URL defaults to http:// in libcurl.
\$plain = curl_init("127.0.0.1:{$port}/plain?secret=1");
curl_setopt(\$plain, CURLOPT_RETURNTRANSFER, true);
curl_exec(\$plain);

// Stringable and schemeless URLs inside curl_multi (even after unsetting handles).
\$mh = curl_multi_init();
\$m1 = curl_init();
curl_setopt(\$m1, CURLOPT_URL, new TestUri("http://127.0.0.1:{$port}/multi-uri?pw=1"));
curl_setopt(\$m1, CURLOPT_RETURNTRANSFER, true);
\$m2 = curl_init("127.0.0.1:{$port}/multi-plain?pw=2");
curl_setopt(\$m2, CURLOPT_RETURNTRANSFER, true);
curl_multi_add_handle(\$mh, \$m1);
curl_multi_add_handle(\$mh, \$m2);
unset(\$m1, \$m2);
do {
    curl_multi_exec(\$mh, \$active);
    if (\$active) {
        curl_multi_select(\$mh, 0.05);
    }
} while (\$active);
curl_multi_close(\$mh);
PHP);

            [$rc, $stdout, $err] = self::runShell([
                PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.output="'.$out.'"', $client,
            ]);
            $this->assertSame(0, $rc, $err."\n".$stdout);
            $this->assertStringContainsString('CALLS=3', $stdout);

            $raw = (string) file_get_contents($out);
            $this->assertStringNotContainsString('topsecret', $raw);
            $this->assertStringNotContainsString('token=abc', $raw);
            $this->assertStringNotContainsString('secret=1', $raw);
            $this->assertStringNotContainsString('pw=', $raw);

            $prof = ProfileLoader::loadFile($out);
            $this->assertSame(6, $prof->totalHttp);
            $this->assertSame(0, $prof->httpDropped);
            $urls = array_map(static fn (HttpEvent $e): string => $e->url, $prof->httpEvents);
            $this->assertContains("http://127.0.0.1:{$port}/orders", $urls);
            $this->assertContains("http://127.0.0.1:{$port}/plain", $urls);
            $this->assertContains("http://127.0.0.1:{$port}/multi-uri", $urls);
            $this->assertContains("http://127.0.0.1:{$port}/multi-plain", $urls);
        } finally {
            self::terminateProcess($srv);
        }
    }

    public function testCurlMultiClosePreservesPerHandleTimingsWithFastAndTimedOutTransfers(): void
    {
        if (!\function_exists('curl_multi_init')) {
            $this->markTestSkipped('cURL not loaded');
        }

        $port = self::allocateFreePort();
        $srvFile = $this->tmpDir().'/multi_close_srv.php';
        file_put_contents($srvFile, <<<PHP
<?php
\$srv = stream_socket_server("tcp://127.0.0.1:{$port}", \$errno, \$errstr);
if (!\$srv) exit(1);
stream_set_blocking(\$srv, false);
\$clients = [];
\$deadline = hrtime(true) + 15_000_000_000;
while (hrtime(true) < \$deadline) {
    \$read = [\$srv];
    foreach (\$clients as \$id => \$c) {
        if (!\$c['ready']) \$read[] = \$c['sock'];
    }
    \$w = \$e = null;
    @stream_select(\$read, \$w, \$e, 0, 5000);
    if (in_array(\$srv, \$read, true)) {
        while (\$conn = @stream_socket_accept(\$srv, 0)) {
            stream_set_blocking(\$conn, false);
            \$clients[(int) \$conn] = ['sock' => \$conn, 'buf' => '', 'ready' => false, 'sendAt' => 0];
        }
    }
    \$now = hrtime(true);
    foreach (\$clients as \$id => &\$c) {
        if (!\$c['ready'] && in_array(\$c['sock'], \$read, true)) {
            \$chunk = fread(\$c['sock'], 4096);
            if (\$chunk === '' || \$chunk === false) {
                if (feof(\$c['sock'])) {
                    fclose(\$c['sock']);
                    unset(\$clients[\$id]);
                    continue;
                }
            } else {
                \$c['buf'] .= \$chunk;
                if (str_contains(\$c['buf'], "\\r\\n\\r\\n")) {
                    \$delayMs = str_contains(\$c['buf'], 'GET /slow') ? 220 : 1;
                    \$c['ready'] = true;
                    \$c['sendAt'] = \$now + \$delayMs * 1_000_000;
                }
            }
        }
        if (\$c['ready'] && \$now >= \$c['sendAt']) {
            @fwrite(\$c['sock'], "HTTP/1.1 200 OK\\r\\nContent-Length: 2\\r\\nConnection: close\\r\\n\\r\\nOK");
            fclose(\$c['sock']);
            unset(\$clients[\$id]);
        }
    }
    unset(\$c);
}
PHP);

        $nullDev = self::nullDevice();
        $srv = proc_open(
            [PHP_BINARY, $srvFile],
            [0 => ['file', $nullDev, 'r'], 1 => ['file', $nullDev, 'w'], 2 => ['file', $nullDev, 'w']],
            $pipes,
        );

        try {
            $this->assertTrue(self::waitForPort($port));
            $client = $this->tmpDir().'/multi_close_client.php';
            $out = $this->tmpDir().'/multi_close_client.ztp';
            file_put_contents($client, <<<PHP
<?php
\$mh = curl_multi_init();
foreach (['fast', 'slow'] as \$path) {
    \$ch = curl_init("http://127.0.0.1:{$port}/{\$path}");
    curl_setopt(\$ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt(\$ch, CURLOPT_TIMEOUT_MS, 150);
    curl_multi_add_handle(\$mh, \$ch);
}
unset(\$ch);
do {
    curl_multi_exec(\$mh, \$active);
    if (\$active) {
        curl_multi_select(\$mh, 0.05);
    }
} while (\$active);
curl_multi_close(\$mh);
PHP);

            [$rc, , $err] = self::runShell([
                PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.output="'.$out.'"', $client,
            ]);
            $this->assertSame(0, $rc, $err);

            $prof = ProfileLoader::loadFile($out);
            $this->assertCount(2, $prof->httpEvents);
            $byPath = [];
            foreach ($prof->httpEvents as $ev) {
                if (str_ends_with($ev->url, '/fast')) {
                    $byPath['fast'] = $ev->ns;
                } elseif (str_ends_with($ev->url, '/slow')) {
                    $byPath['slow'] = $ev->ns;
                }
            }
            $this->assertTrue(isset($byPath['fast'], $byPath['slow']));
            $this->assertLessThan(60_000_000, $byPath['fast']);
            $this->assertGreaterThan(100_000_000, $byPath['slow']);
        } finally {
            self::terminateProcess($srv);
        }
    }
}
