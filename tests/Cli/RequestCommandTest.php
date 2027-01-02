<?php

declare(strict_types=1);

namespace ZendTop\Tests\Cli;

use ZendTop\Cli\RequestCommand;
use ZendTop\Profile\ProfileLoader;
use ZendTop\Tests\TestCase;

final class RequestCommandTest extends TestCase
{
    public function testParseTargetAndHeaderHelpers(): void
    {
        $this->assertSame(['path' => '/orders', 'host' => null], RequestCommand::parseTarget('/orders'));
        $this->assertSame(['path' => '/orders?page=2', 'host' => null], RequestCommand::parseTarget('orders?page=2'));
        $this->assertSame(['path' => '/api/items?a=1', 'host' => 'app.test'], RequestCommand::parseTarget('http://app.test/api/items?a=1'));
        $this->assertSame(['path' => '/', 'host' => '127.0.0.1:8080'], RequestCommand::parseTarget('http://127.0.0.1:8080'));
        $this->assertNull(RequestCommand::parseTarget('https://app.test/orders'));
        $this->assertNull(RequestCommand::parseTarget("bad\r\npath"));
        $this->assertNull(RequestCommand::parseTarget(''));

        $this->assertSame(['Accept', 'application/json'], RequestCommand::parseHeaderLine('Accept: application/json'));
        $this->assertSame(['X-Empty', ''], RequestCommand::parseHeaderLine('X-Empty:'));
        $this->assertNull(RequestCommand::parseHeaderLine('NoColonHeader'));
        $this->assertNull(RequestCommand::parseHeaderLine("X-Test: a\r\nInjected: b"));
    }

    public function testRequestProfilesCustomRouterSavesProfileAndPrintsSummary(): void
    {
        $outZtp = $this->tmpDir().'/route-orders.ztp';
        $outHtml = $this->tmpDir().'/route-orders.html';

        [$code, $stdout, $stderr] = self::runShell([
            PHP_BINARY, self::binPath(), 'request',
            '--summary',
            '-o', $outZtp,
            '--html='.$outHtml,
            '/orders',
            self::rootDir().'/examples/demo_web.php',
        ]);

        $this->assertSame(0, $code, $stderr."\n".$stdout);
        $this->assertFileExists($outZtp);
        $this->assertFileExists($outHtml);
        $this->assertStringContainsString('zendtop summary - GET /orders', $stdout);
        $this->assertStringContainsString('Profile: '.$outZtp, $stdout);

        $profile = ProfileLoader::loadFile($outZtp);
        $this->assertSame('GET', $profile->httpMethod);
        $this->assertSame('/orders', $profile->httpUri);
        $this->assertSame(200, $profile->httpStatus);
        $this->assertGreaterThanOrEqual(2, $profile->nPlusOneCount());
    }

    public function testRequestForwardsMethodHeadersCookiesBodyHostAndSupportsJsonAndTab(): void
    {
        $doc = $this->tmpDir().'/req-app';
        mkdir($doc, 0777, true);
        $captureJson = $this->tmpDir().'/received.json';
        $captureExport = var_export($captureJson, true);
        file_put_contents($doc.'/index.php', <<<PHP
<?php
\$pdo = new PDO('sqlite::memory:');
\$pdo->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT)');
\$pdo->exec("INSERT INTO items (name) VALUES ('alpha')");
\$stmt = \$pdo->prepare('SELECT * FROM items WHERE id = ?');
\$stmt->execute([1]);
\$stmt->fetchAll();

file_put_contents({$captureExport}, json_encode([
    'method' => \$_SERVER['REQUEST_METHOD'] ?? '',
    'uri' => \$_SERVER['REQUEST_URI'] ?? '',
    'host' => \$_SERVER['HTTP_HOST'] ?? '',
    'custom' => \$_SERVER['HTTP_X_CUSTOM'] ?? '',
    'cookie' => \$_SERVER['HTTP_COOKIE'] ?? '',
    'content_type' => \$_SERVER['CONTENT_TYPE'] ?? '',
    'body' => file_get_contents('php://input'),
    'post' => \$_POST,
]));
header('Content-Type: application/json');
echo '{"ok":true}';
PHP);

        $outZtp = $this->tmpDir().'/post-route.ztp';
        [$code, $stdout, $stderr] = self::runShell([
            PHP_BINARY, self::binPath(), 'request',
            '--docroot='.$doc,
            '-H', 'X-Custom: hello-world',
            '-H', 'Cookie: a=1',
            '-b', 'session=xyz',
            '-d', 'foo=bar&baz=2',
            '--json',
            '-o', $outZtp,
            'http://tenant.test/api/items?limit=5',
        ]);

        $this->assertSame(0, $code, $stderr."\n".$stdout);
        $this->assertFileExists($captureJson);
        $received = json_decode((string) file_get_contents($captureJson), true, 16, \JSON_THROW_ON_ERROR);
        $this->assertSame('POST', $received['method']);
        $this->assertSame('/api/items?limit=5', $received['uri']);
        $this->assertSame('tenant.test', $received['host']);
        $this->assertSame('hello-world', $received['custom']);
        $this->assertStringContainsString('a=1', $received['cookie']);
        $this->assertStringContainsString('session=xyz', $received['cookie']);
        $this->assertSame('application/x-www-form-urlencoded', $received['content_type']);
        $this->assertSame('foo=bar&baz=2', $received['body']);
        $this->assertSame(['foo' => 'bar', 'baz' => '2'], $received['post']);

        $json = json_decode($stdout, true, 16, \JSON_THROW_ON_ERROR);
        $this->assertSame('POST /api/items', $json['script']);
        $this->assertSame($outZtp, $json['profile']);
        $this->assertGreaterThanOrEqual(3, $json['total_sql']);

        [$tabCode, $tabOut, $tabErr] = self::runShell([
            PHP_BINARY, self::binPath(), 'request',
            '--docroot='.$doc,
            '--tab=sql',
            '/api/items',
        ]);
        $this->assertSame(0, $tabCode, $tabErr."\n".$tabOut);
        $this->assertStringContainsString('SELECT * FROM items', $tabOut);
    }

    public function testRequestCapturesHttp500AndErrorsCleanlyOnStaticFilesAndBadArgs(): void
    {
        $doc = $this->tmpDir().'/req-edge';
        mkdir($doc, 0777, true);
        file_put_contents($doc.'/style.css', 'body { color: red; }');
        file_put_contents($doc.'/index.php', <<<'PHP'
<?php
http_response_code(500);
usleep(1000);
echo 'boom';
PHP);

        [$code500, $out500, $err500] = self::runShell([
            PHP_BINARY, self::binPath(), 'request', '--docroot='.$doc, '--summary', '/fail-route',
        ]);
        $this->assertSame(0, $code500, $err500."\n".$out500);
        $this->assertStringContainsString('GET /fail-route', $out500);

        [$staticCode, , $staticErr] = self::runShell([
            PHP_BINARY, self::binPath(), 'request', '--docroot='.$doc, '--summary', '/style.css',
        ]);
        $this->assertSame(1, $staticCode);
        $this->assertStringContainsString('No profile was captured', $staticErr);

        [$badUrlCode, , $badUrlErr] = self::runShell([
            PHP_BINARY, self::binPath(), 'request', 'https://example.com/orders',
        ]);
        $this->assertSame(2, $badUrlCode);
        $this->assertStringContainsString('Invalid target path or URL', $badUrlErr);

        [$badHdrCode, , $badHdrErr] = self::runShell([
            PHP_BINARY, self::binPath(), 'request', '-H', 'BadHeaderNoColon', '/orders',
        ]);
        $this->assertSame(2, $badHdrCode);
        $this->assertStringContainsString('Invalid header', $badHdrErr);

        [$missingCode] = self::runShell([
            PHP_BINARY, self::binPath(), 'request',
        ]);
        $this->assertSame(2, $missingCode);
    }

    public function testRequestFailsWhenSlowRouteExceedsTimeout(): void
    {
        $slow = $this->tmpDir().'/slow_route.php';
        file_put_contents($slow, '<?php usleep(900000); echo "ok";');

        [$code, $stdout, $stderr] = self::runShell([
            PHP_BINARY, self::binPath(), 'request',
            '--timeout=0.2',
            '--json',
            '/orders',
            $slow,
        ]);

        $this->assertSame(1, $code, $stdout."\n".$stderr);
        $this->assertStringContainsString('timed out', $stderr);
    }

    public function testRequestAndServerStopLeaveNoOrphanedWorkers(): void
    {
        $doc = $this->tmpDir().'/workers-app';
        mkdir($doc.'/public', 0777, true);
        file_put_contents($doc.'/public/index.php', '<?php echo "ok";');
        $port = self::allocateFreePort();

        [$rc1, $out1, $err1] = self::runShell(
            [PHP_BINARY, self::binPath(), 'request', '--port='.$port, '--json', '/workers'],
            ['PHP_CLI_SERVER_WORKERS' => '2'],
            $doc,
        );
        $this->assertSame(0, $rc1, $err1."\n".$out1);

        // Immediately reusing the same port proves no worker was left listening.
        [$rc2, $out2, $err2] = self::runShell(
            [PHP_BINARY, self::binPath(), 'request', '--port='.$port, '--json', '/workers'],
            ['PHP_CLI_SERVER_WORKERS' => '2'],
            $doc,
        );
        $this->assertSame(0, $rc2, $err2."\n".$out2);

        if ('Windows' !== \PHP_OS_FAMILY) {
            $srvPort = self::allocateFreePort();
            $nullDev = self::nullDevice();
            $env = array_merge(getenv(), ['PHP_CLI_SERVER_WORKERS' => '2']);
            $proc = proc_open(
                [PHP_BINARY, '-S', "127.0.0.1:{$srvPort}", '-t', $doc.'/public'],
                [0 => ['file', $nullDev, 'r'], 1 => ['file', $nullDev, 'w'], 2 => ['file', $nullDev, 'w']],
                $pipes,
                $doc,
                $env,
            );
            $this->assertTrue(\is_resource($proc));
            $this->assertTrue(self::waitForPort($srvPort));

            \ZendTop\Cli\Application::stopServerProcess($proc);

            // Re-binding the exact same port proves forked PHP_CLI_SERVER_WORKERS children were stopped too.
            $bound = false;
            $deadline = microtime(true) + 2.0;
            while (microtime(true) < $deadline) {
                $probe = @stream_socket_server("tcp://127.0.0.1:{$srvPort}", $errno, $errstr);
                if (\is_resource($probe)) {
                    fclose($probe);
                    $bound = true;
                    break;
                }
                usleep(25_000);
            }
            $this->assertTrue($bound, "Port {$srvPort} remained bound after Application::stopServerProcess().");
        }
    }
}
