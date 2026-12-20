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
        $this->assertSame('5.00ms (save ~10.00ms)', $whole[0]->metrics['Parallel est']);

        $partial = $findings([...$loop, ['start_ns' => 35_000_000] + $event]);
        $this->assertFalse(isset($partial[0]->metrics['Parallel est']));
        $this->assertSame(Diagnostic::KIND_HTTP_SEQ, $partial[1]->kind);

        // Both the loop and the chain have three calls, but only two are shared.
        foreach ([['line' => 9], ['file' => 'b.php'], ['caller' => 'other'], ['url' => 'https://api.test/orders']] as $change) {
            $split = $findings([
                $loop[0], $loop[1], ['start_ns' => 10_000_000] + $change + $event, ['start_ns' => 35_000_000] + $event,
            ]);
            $this->assertFalse(isset($split[0]->metrics['Parallel est']));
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

            [$code, $summary] = self::runShell([
                PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $out, '--', PHP_BINARY, $client,
            ]);
            $this->assertSame(0, $code);
            $this->assertStringContainsString('[SEQ ]', $summary);
            $this->assertStringContainsString('parallel ~', $summary);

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
}
