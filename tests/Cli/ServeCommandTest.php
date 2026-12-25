<?php

declare(strict_types=1);

namespace ZendTop\Tests\Cli;

use ZendTop\Cli\Application;
use ZendTop\Tests\TestCase;
use ZendTop\Tui\WatchApp;

final class ServeCommandTest extends TestCase
{
    public function testHttpServerTriggerHeaderCookieAndWatchStream(): void
    {
        $httpDir = $this->tmpDir().'/http-watch';
        mkdir($httpDir, 0777, true);
        $port = self::allocateFreePort();
        $nullDev = self::nullDevice();

        $proc = proc_open(
            [PHP_BINARY, '-d', 'extension='.self::extPath(), '-S', "127.0.0.1:{$port}", self::rootDir().'/examples/demo_web.php'],
            [0 => ['file', $nullDev, 'r'], 1 => ['file', $nullDev, 'w'], 2 => ['file', $nullDev, 'w']],
            $pipes,
            self::rootDir(),
            array_merge(getenv(), [
                'ZENDTOP_OUT_DIR' => $httpDir,
                'ZENDTOP_TRIGGER' => 'prod-secret-123',
            ]),
        );

        try {
            $this->assertTrue(self::waitForPort($port), "HTTP server failed to boot on {$port}");

            $r0 = @file_get_contents("http://127.0.0.1:{$port}/api/health");
            $wrongCtx = stream_context_create(['http' => ['header' => "X-ZendTop: wrong-secret\r\nCookie: zendtop=wrong\r\n"]]);
            $rWrong = @file_get_contents("http://127.0.0.1:{$port}/api/health", false, $wrongCtx);
            usleep(80_000);
            $this->assertTrue(\is_string($r0) && str_contains($r0, '"ok"') && \is_string($rWrong));
            $this->assertCount(0, glob($httpDir.'/*.ztp') ?: []);

            $hdrCtx = stream_context_create(['http' => ['header' => "X-ZendTop: prod-secret-123\r\n"]]);
            $cookieCtx = stream_context_create(['http' => ['header' => "Cookie: sid=xyz; zendtop=prod-secret-123; theme=dark\r\n"]]);
            $r1 = @file_get_contents("http://127.0.0.1:{$port}/orders", false, $hdrCtx);
            $r2 = @file_get_contents("http://127.0.0.1:{$port}/orders-fast", false, $cookieCtx);
            usleep(120_000);
            $this->assertTrue(\is_string($r1) && str_contains($r1, 'Rendered 300 orders') && \is_string($r2));

            $watch = new WatchApp(self::dummyDriver(), $httpDir, 'serve', "http://127.0.0.1:{$port}", 'hint');
            $this->assertSame(2, $watch->pollDirectory());
            $this->assertCount(2, $watch->profiles);

            $uris = array_map(static fn ($p): string => $p->httpMethod.' '.$p->httpUri, $watch->profiles);
            $this->assertContains('GET /orders', $uris);
            $this->assertContains('GET /orders-fast', $uris);

            $slowHttp = null;
            foreach ($watch->profiles as $hp) {
                if ('/orders' === $hp->httpUri) {
                    $slowHttp = $hp;
                }
            }
            $this->assertNotNull($slowHttp);
            $this->assertSame(200, $slowHttp->httpStatus);
            $this->assertGreaterThanOrEqual(2, $slowHttp->nPlusOneCount());

            $frame = $watch->renderFrame(128, 34);
            $this->assertStringContainsString('Live Requests', $frame);
            $this->assertStringContainsString('/orders', $frame);
            $this->assertSame('stay', $watch->handleKey('b'));
            $this->assertNotNull($watch->baseline);
            $this->assertSame('diff', $watch->handleKey('d'));
        } finally {
            self::terminateProcess($proc);
        }
    }

    public function testServeReportsOccupiedPort(): void
    {
        if ('Windows' === \PHP_OS_FAMILY) {
            $this->markTestSkipped('Winsock allows port reuse');
        }

        $listener = stream_socket_server('tcp://127.0.0.1:0');
        try {
            $occupiedPort = parse_url('tcp://'.stream_socket_get_name($listener, false), PHP_URL_PORT);
            [$rc, $out, $err] = self::runShell([PHP_BINARY, self::binPath(), 'serve', '--port='.$occupiedPort]);
            $this->assertSame(1, $rc);
            $this->assertStringNotContainsString('listening', $out);
            $this->assertStringContainsString('failed to start', $err);
        } finally {
            fclose($listener);
        }
    }

    public function testServeRouterHandlesDirectoryIndexesAndSkipsStaticFiles(): void
    {
        $doc = $this->tmpDir().'/serve-doc';
        $outDir = $this->tmpDir().'/serve-profiles';
        mkdir($doc.'/admin', 0777, true);
        mkdir($outDir, 0777, true);
        file_put_contents($doc.'/index.php', "<?php echo 'ROOT-INDEX';");
        file_put_contents($doc.'/admin/index.php', "<?php echo 'ADMIN-INDEX';");
        file_put_contents($doc.'/style.css', 'body { color: #333; }');

        $router = $outDir.'/.router.php';
        file_put_contents($router, Application::buildServeRouterCode($doc, $doc.'/index.php'));

        $port = self::allocateFreePort();
        $nullDev = self::nullDevice();
        $proc = proc_open(
            [PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.output=', '-d', 'zendtop.output_dir="'.$outDir.'"', '-d', 'zendtop.trigger=', '-S', "127.0.0.1:{$port}", '-t', $doc, $router],
            [0 => ['file', $nullDev, 'r'], 1 => ['file', $nullDev, 'w'], 2 => ['file', $nullDev, 'w']],
            $pipes,
            $doc,
            array_merge(getenv(), ['ZENDTOP_OUT_DIR' => $outDir]),
        );

        try {
            $this->assertTrue(self::waitForPort($port));

            $cssBody = @file_get_contents("http://127.0.0.1:{$port}/style.css");
            @file_get_contents("http://127.0.0.1:{$port}/favicon.ico");
            usleep(100_000);
            $this->assertSame('body { color: #333; }', $cssBody);
            $this->assertCount(0, glob($outDir.'/*.ztp') ?: []);

            $this->assertSame('ADMIN-INDEX', @file_get_contents("http://127.0.0.1:{$port}/admin"));
            $this->assertSame('ADMIN-INDEX', @file_get_contents("http://127.0.0.1:{$port}/admin/"));
            $this->assertSame('ROOT-INDEX', @file_get_contents("http://127.0.0.1:{$port}/orders/123"));
            usleep(120_000);
            $this->assertCount(3, glob($outDir.'/*.ztp') ?: []);
        } finally {
            self::terminateProcess($proc);
        }
    }

    public function testServeRouterSupportsStorageSymlinksWhileBlockingTraversalAndSymlinkPhp(): void
    {
        if ('Windows' === \PHP_OS_FAMILY) {
            $this->markTestSkipped('POSIX symlink test');
        }

        $appDir = $this->tmpDir().'/laravel-sym-app';
        $pub = $appDir.'/public';
        $storage = $appDir.'/storage/app/public';
        $outDir = $this->tmpDir().'/laravel-sym-out';
        mkdir($pub, 0777, true);
        mkdir($storage, 0777, true);
        mkdir($outDir, 0700, true);
        file_put_contents($appDir.'/secret.txt', 'TOP_SECRET');
        file_put_contents($storage.'/hello.txt', 'STORAGE_ASSET_OK');
        file_put_contents($storage.'/evil.php', '<?php echo "SYMLINK_PHP_RAN";');
        symlink($storage, $pub.'/storage');
        file_put_contents($pub.'/index.php', '<?php echo "LARAVEL:" . ($_SERVER["REQUEST_URI"] ?? "");');

        $router = $this->tmpDir().'/laravel-sym-router.php';
        file_put_contents($router, Application::buildServeRouterCode($pub, $pub.'/index.php'));

        $port = self::allocateFreePort();
        $proc = proc_open(
            [PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.output=', '-d', 'zendtop.output_dir="'.$outDir.'"', '-d', 'zendtop.trigger=', '-S', "127.0.0.1:{$port}", '-t', $pub, $router],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $appDir,
        );

        try {
            $this->assertTrue(self::waitForPort($port, 4.0));

            $assetBody = @file_get_contents("http://127.0.0.1:{$port}/storage/hello.txt");
            usleep(100_000);
            $this->assertSame('STORAGE_ASSET_OK', $assetBody);
            $this->assertCount(0, glob($outDir.'/*.ztp') ?: []);

            $trav1 = (string) @file_get_contents("http://127.0.0.1:{$port}/%2e%2e/secret.txt");
            $trav2 = (string) @file_get_contents("http://127.0.0.1:{$port}/storage/%2e%2e/%2e%2e/secret.txt");
            $symPhp = (string) @file_get_contents("http://127.0.0.1:{$port}/storage/evil.php");
            $this->assertStringStartsWith('LARAVEL:', $trav1);
            $this->assertStringStartsWith('LARAVEL:', $trav2);
            $this->assertStringStartsWith('LARAVEL:', $symPhp);
        } finally {
            self::terminateProcess($proc);
        }
    }

    public function testServeCreatesPrivateTempDirAndCleansUpOnSigterm(): void
    {
        if ('Windows' === \PHP_OS_FAMILY || !\function_exists('pcntl_signal') || !\function_exists('posix_kill')) {
            $this->markTestSkipped('POSIX pcntl/posix signal cleanup');
        }

        $docroot = $this->tmpDir().'/sig-serve-docroot';
        mkdir($docroot, 0777, true);
        file_put_contents($docroot.'/index.php', '<?php echo "OK";');
        file_put_contents($this->tmpDir().'/worker.ini', "zendtop.worker=1\nzendtop.sample_rate=0\nzendtop.min_wall_ms=60000\n");

        $port = self::allocateFreePort();
        $stdout = $this->tmpDir().'/sig-serve.stdout';
        $stderr = $this->tmpDir().'/sig-serve.stderr';
        $proc = proc_open(
            [PHP_BINARY, self::binPath(), 'serve', '--port='.$port, '--docroot='.$docroot],
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', $stdout, 'w'], 2 => ['file', $stderr, 'w']],
            $pipes,
            self::rootDir(),
            array_merge(getenv(), ['PHP_INI_SCAN_DIR' => \PATH_SEPARATOR.$this->tmpDir()]),
        );

        $watchDir = null;
        $profiles = [];
        $dirMode = 0;
        if (\is_resource($proc)) {
            $deadline = microtime(true) + 4.0;
            while (microtime(true) < $deadline) {
                $outStr = is_file($stdout) ? (string) file_get_contents($stdout) : '';
                if (preg_match('/dir:\s+([^)]+)\)/', $outStr, $dm)) {
                    $watchDir = $dm[1];
                    clearstatcache(true, $watchDir);
                    $dirMode = is_dir($watchDir) ? (fileperms($watchDir) & 0777) : 0;
                    file_get_contents("http://127.0.0.1:{$port}/");
                    $profiles = glob($watchDir.'/*.ztp') ?: [];
                    break;
                }
                usleep(50_000);
            }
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

        $this->assertNotNull($watchDir);
        $this->assertCount(1, $profiles);
        $this->assertSame(0700, $dirMode);
        clearstatcache(true, $watchDir);
        $this->assertDirectoryDoesNotExist($watchDir);

        $rebind = @stream_socket_server("tcp://127.0.0.1:{$port}", $reErr, $reStr);
        $this->assertTrue(\is_resource($rebind));
        fclose($rebind);
    }
}
