<?php

declare(strict_types=1);

namespace ZendTop\Tests\Extension;

use ZendTop\Export\HtmlFlamegraphExporter;
use ZendTop\Profile\ProfileLoader;
use ZendTop\Tests\TestCase;

final class SqlCaptureTest extends TestCase
{
    public function testSqlCallerSkipsVendorAndWordPressWrappersAndPreservesQuotedIdentifiers(): void
    {
        $appDir = $this->tmpDir().'/sql-app';
        mkdir($appDir.'/vendor/fake-orm', 0777, true);
        mkdir($appDir.'/wp-includes', 0777, true);
        mkdir($appDir.'/app', 0777, true);

        file_put_contents($appDir.'/vendor/fake-orm/Connection.php', <<<'PHP'
<?php
final class FakeOrmConnection {
    public function __construct(private PDO $pdo) {}
    public function select(string $sql): array {
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute();
        return $stmt->fetchAll();
    }
}
PHP);
        file_put_contents($appDir.'/wp-includes/class-wpdb.php', <<<'PHP'
<?php
final class FakeWpdb {
    public function __construct(private PDO $pdo) {}
    public function get_results(string $sql): array {
        return $this->pdo->query($sql)->fetchAll();
    }
}
PHP);
        file_put_contents($appDir.'/app/OrderController.php', <<<'PHP'
<?php
require __DIR__ . '/../vendor/fake-orm/Connection.php';
require __DIR__ . '/../wp-includes/class-wpdb.php';

$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE "users" ("id" INTEGER, "email" TEXT)');
$pdo->exec('CREATE TABLE "posts" ("id" INTEGER, "user_id" INTEGER)');
$pdo->exec("INSERT INTO \"users\" VALUES (1, 'secret-user@example.com')");
$pdo->exec('INSERT INTO "posts" VALUES (10, 1)');

$orm = new FakeOrmConnection($pdo);
$wpdb = new FakeWpdb($pdo);

function loadDashboard(FakeOrmConnection $orm, FakeWpdb $wpdb): void {
    for ($i = 1; $i <= 5; $i++) {
        $orm->select('SELECT * FROM "users" WHERE "users"."id" = ' . $i . " AND \"email\" = 'secret-user@example.com'");
    }
    for ($i = 1; $i <= 5; $i++) {
        $wpdb->get_results('SELECT * FROM "posts" WHERE "posts"."user_id" = ' . $i);
    }
}
loadDashboard($orm, $wpdb);
PHP);

        $out = $this->tmpDir().'/sql-app.ztp';
        [$rc] = self::runShell(
            [PHP_BINARY, '-d', 'extension='.self::extPath(), '-d', 'zendtop.trigger=', $appDir.'/app/OrderController.php'],
            ['ZENDTOP_OUT' => $out],
        );
        $this->assertSame(0, $rc);

        $profile = ProfileLoader::loadFile($out);
        $raw = json_decode((string) file_get_contents($out), true, flags: JSON_THROW_ON_ERROR);
        $this->assertGreaterThan(0, $raw['meta']['request_start_ns']);
        $end = 0;
        foreach ($profile->sqlEvents as $event) {
            $this->assertGreaterThanOrEqual($end, $event->startNs);
            $end = $event->startNs + $event->ns;
        }
        $this->assertGreaterThanOrEqual($end, $profile->wallNs);
        $usersGroup = null;
        $postsGroup = null;
        foreach ($profile->sqlGroups() as $g) {
            if (str_contains($g->normalizedSql, '"users"') && str_contains($g->normalizedSql, 'SELECT')) {
                $usersGroup = $g;
            }
            if (str_contains($g->normalizedSql, '"posts"') && str_contains($g->normalizedSql, 'SELECT')) {
                $postsGroup = $g;
            }
        }

        $this->assertNotNull($usersGroup);
        $this->assertNotNull($postsGroup);
        $this->assertSame('loadDashboard', $usersGroup->caller);
        $this->assertSame('OrderController.php', basename($usersGroup->file));
        $this->assertSame('loadDashboard', $postsGroup->caller);
        $this->assertSame('OrderController.php', basename($postsGroup->file));
        $this->assertSame(5, $usersGroup->count);
        $this->assertSame(5, $postsGroup->count);
        $this->assertNotSame($usersGroup->normalizedSql, $postsGroup->normalizedSql);

        $html = HtmlFlamegraphExporter::export($profile);
        $this->assertStringNotContainsString('secret-user@example.com', $html);
        $this->assertStringNotContainsString('"sample"', $html);
    }

    public function testInvalidUtf8BytesInSqlProduceValidProfile(): void
    {
        $script = $this->tmpDir().'/bad_utf8.php';
        $out = $this->tmpDir().'/bad_utf8.ztp';
        file_put_contents($script, <<<'PHP'
<?php
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE blobs (val BLOB)');
$bad = "\x80\xff\xc0\xaf\xed\xa0\x80";
$pdo->exec("INSERT INTO blobs VALUES ('" . $bad . "')");
PHP);

        [$rc] = self::runShell(
            [PHP_BINARY, '-d', 'extension='.self::extPath(), '-d', 'zendtop.trigger=', $script],
            ['ZENDTOP_OUT' => $out],
        );
        $this->assertSame(0, $rc);

        $profile = ProfileLoader::loadFile($out);
        $this->assertSame(2, $profile->totalSql);
        $this->assertNotSame('', HtmlFlamegraphExporter::export($profile));
    }

    public function testSqlCallerSkipsDoctrineOrmProxies(): void
    {
        $proxyDir = $this->tmpDir().'/doctrine-proxy-app';
        mkdir($proxyDir.'/var/cache/dev/doctrine/orm/Proxies', 0777, true);
        mkdir($proxyDir.'/src/Controller', 0777, true);

        file_put_contents($proxyDir.'/var/cache/dev/doctrine/orm/Proxies/__CG__Customer.php', <<<'PHP'
<?php
class __CG__Customer {
    public function __construct(private PDO $pdo) {}
    public function getName(int $id): string {
        $st = $this->pdo->prepare('SELECT name FROM customers WHERE id = ?');
        $st->execute([$id]);
        return (string) $st->fetchColumn();
    }
}
PHP);
        file_put_contents($proxyDir.'/src/Controller/OrderController.php', <<<'PHP'
<?php
require __DIR__ . '/../../var/cache/dev/doctrine/orm/Proxies/__CG__Customer.php';
class ProxyOrderController {
    public function index(): void {
        $pdo = new PDO('sqlite::memory:');
        $pdo->exec('CREATE TABLE customers (id INT, name TEXT)');
        $pdo->exec("INSERT INTO customers VALUES (1, 'Alice')");
        $proxy = new __CG__Customer($pdo);
        for ($i = 0; $i < 6; $i++) {
            $proxy->getName(1);
        }
    }
}
(new ProxyOrderController())->index();
PHP);

        $out = $this->tmpDir().'/doctrine_proxy.ztp';
        [$code] = self::runShell([
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.output="'.$out.'"',
            $proxyDir.'/src/Controller/OrderController.php',
        ]);
        $this->assertSame(0, $code);

        $prof = ProfileLoader::loadFile($out);
        $blamed = false;
        foreach ($prof->sqlGroups() as $g) {
            if (str_contains($g->normalizedSql, 'SELECT name FROM customers') && 'ProxyOrderController::index' === $g->caller) {
                $blamed = true;
            }
        }
        $this->assertTrue($blamed);
    }

    public function testNativeSqlite3ExtensionQueriesAreCaptured(): void
    {
        if (!\class_exists(\SQLite3::class)) {
            $this->markTestSkipped('ext-sqlite3 not loaded');
        }

        $script = $this->tmpDir().'/sqlite3_native.php';
        $out = $this->tmpDir().'/sqlite3_native.ztp';
        file_put_contents($script, <<<'PHP'
<?php
$db = new SQLite3(':memory:');
$db->exec('CREATE TABLE items (id INTEGER PRIMARY KEY, name TEXT)');
$stmt = $db->prepare('INSERT INTO items (name) VALUES (:n)');
for ($i = 1; $i <= 6; $i++) {
    $stmt->bindValue(':n', "item-{$i}", SQLITE3_TEXT);
    $stmt->execute();
}
$stmt->close();
$db->query('SELECT * FROM items');
$db->querySingle('SELECT COUNT(*) FROM items');
$db->close();
PHP);

        [$code] = self::runShell([
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.output="'.$out.'"', $script,
        ]);
        $this->assertSame(0, $code);

        $prof = ProfileLoader::loadFile($out);
        $this->assertSame(9, $prof->totalSql);
        $this->assertSame(1, $prof->nPlusOneCount());
    }
}
