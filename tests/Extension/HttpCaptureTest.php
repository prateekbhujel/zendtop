<?php

declare(strict_types=1);

namespace ZendTop\Tests\Extension;

use ZendTop\Profile\HttpGroup;
use ZendTop\Profile\ProfileLoader;
use ZendTop\Sql\UrlNormalizer;
use ZendTop\Tests\TestCase;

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
}
