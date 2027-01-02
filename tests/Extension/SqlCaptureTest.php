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

    public function testExplainDoesNotConstructExtraApplicationStatements(): void
    {
        $out = $this->tmpDir().'/audit.ztp';
        [$code, $stdout, $err] = self::runShell([
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.explain=1',
            '-d', 'zendtop.output="'.$out.'"', '-r', <<<'PHP'
class AuditedStatement extends PDOStatement {
    protected function __construct(PDO $db) {
        $db->exec('INSERT INTO audit DEFAULT VALUES');
    }
}
$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE audit (id INTEGER PRIMARY KEY)');
$db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [AuditedStatement::class, [$db]]);
$direct = $db->query('SELECT 1');
$prepared = $db->prepare('SELECT id FROM audit WHERE id = ?');
$prepared->execute([2]);
echo $direct::class, ' ', $prepared::class, ' ', $prepared->fetchColumn(), ' ';
echo $db->getAttribute(PDO::ATTR_STATEMENT_CLASS)[0], ' ';
$db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [PDOStatement::class]);
echo $db->query('SELECT COUNT(*) FROM audit')->fetchColumn();
PHP,
        ]);
        $this->assertSame(0, $code, $err);
        $this->assertSame('AuditedStatement AuditedStatement 2 AuditedStatement 2', $stdout);
        $this->assertCount(3, ProfileLoader::loadFile($out)->sqlPlans);
    }

    public function testExplainDoesNotConvertApplicationParametersTwice(): void
    {
        $out = $this->tmpDir().'/params.ztp';
        [$code, $stdout, $err] = self::runShell([
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.explain=1',
            '-d', 'zendtop.output="'.$out.'"', '-r', <<<'PHP'
$id = new class {
    public int $calls = 0;
    public function __toString(): string {
        ++$this->calls;
        return '42';
    }
};
$db = new PDO('sqlite::memory:');
$stmt = $db->prepare('SELECT :id');
$stmt->execute(['id' => $id]);
echo $stmt->fetchColumn(), ' ', $id->calls;
$scalar = $db->prepare('SELECT ? AS scalar_id');
$scalar->execute([42]);
PHP,
        ]);
        $this->assertSame(0, $code, $err);
        $this->assertSame('42 1', $stdout);
        $profile = ProfileLoader::loadFile($out);
        $this->assertCount(2, $profile->sqlEvents);
        $this->assertNull($profile->sqlEvents[0]->planId);
        $this->assertNotNull($profile->sqlEvents[1]->planId);
    }

    public function testFailedPostgresExplainDoesNotRetryWithApplicationStatementClass(): void
    {
        if (!getenv('ZENDTOP_TEST_PG_DSN') || !\extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('Requires pdo_pgsql and ZENDTOP_TEST_PG_DSN');
        }

        $out = $this->tmpDir().'/fallback.ztp';
        [$code, $stdout, $err] = self::runShell([
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.explain=1',
            '-d', 'zendtop.output="'.$out.'"', '-r', <<<'PHP'
class AuditedStatement extends PDOStatement {
    public static int $destroyed = 0;
    public function __destruct() { ++self::$destroyed; }
}
$db = new PDO(getenv('ZENDTOP_TEST_PG_DSN'));
$db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [AuditedStatement::class]);
// The placeholder captured at bind time is not a UUID. Only the real execute succeeds.
$stmt = $db->prepare('SELECT CAST(:id AS uuid)');
$stmt->bindParam(':id', $id);
$id = '12345678-1122-3344-5566-77889900aabb';
$stmt->execute();
echo $stmt->fetchColumn(), ' ';
unset($stmt, $db);
echo AuditedStatement::$destroyed;
PHP,
        ]);
        $this->assertSame(0, $code, $err);
        $this->assertSame('12345678-1122-3344-5566-77889900aabb 1', $stdout);
    }

    public function testDeferredExplainPreservesUncaughtApplicationExceptions(): void
    {
        if (!getenv('ZENDTOP_TEST_PG_DSN') || !\extension_loaded('pdo_pgsql')) {
            $this->markTestSkipped('Requires pdo_pgsql and ZENDTOP_TEST_PG_DSN');
        }

        $script = $this->tmpDir().'/exception.php';
        file_put_contents($script, <<<'PHP'
<?php
$db = new PDO(getenv('ZENDTOP_TEST_PG_DSN'));
set_exception_handler(static function (Throwable $e): void {
    echo $e->getMessage();
    exit(73);
});
$db->beginTransaction();
$db->query('SELECT 42')->fetchColumn();
if ('commit' === $argv[1]) {
    $db->commit();
}
throw new RuntimeException('Order processing failed');
PHP);
        foreach (['open', 'commit'] as $state) {
            $out = $this->tmpDir().'/'.$state.'.ztp';
            [$code, $stdout, $err] = self::runShell([
                PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.explain=1',
                '-d', 'zendtop.output="'.$out.'"', $script, $state,
            ]);
            $this->assertSame(73, $code, $state.' '.$err);
            $this->assertSame('Order processing failed', $stdout);
            $this->assertCount('commit' === $state ? 1 : 0, ProfileLoader::loadFile($out)->sqlPlans);
        }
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

    public function testFirstClassCallableClosureDriverAttributionAndCallPath(): void
    {
        $script = $this->tmpDir().'/fcc_callpath.php';
        $out = $this->tmpDir().'/fcc_callpath.ztp';
        file_put_contents($script, <<<'PHP'
<?php
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE orders (id INT, status TEXT)');
$ins = $pdo->prepare('INSERT INTO orders VALUES (?, ?)');
$fcc = $ins->execute(...);
$fcc([1, 'new']);
$cfc = Closure::fromCallable([$ins, 'execute']);
$cfc([2, 'paid']);

function sharedHelper(PDO $pdo, bool $query): void {
    if ($query) {
        $st = $pdo->prepare('SELECT * FROM orders WHERE id = ?');
        for ($i = 1; $i <= 6; $i++) {
            $st->execute([$i]);
        }
    } else {
        usleep(12_000);
    }
}
function cacheOnly(PDO $pdo): void { sharedHelper($pdo, false); }
function loadOrders(PDO $pdo): void { sharedHelper($pdo, true); }

cacheOnly($pdo);
loadOrders($pdo);
PHP);

        [$code, , $err] = self::runShell([
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.output="'.$out.'"', $script,
        ]);
        $this->assertSame(0, $code, $err);

        $prof = ProfileLoader::loadFile($out);
        $this->assertSame(9, $prof->totalSql);
        foreach ($prof->sqlEvents as $ev) {
            $this->assertSame('sqlite', $ev->driver);
            $this->assertGreaterThanOrEqual(0, $ev->nodeId);
        }

        // Real call path must trace to loadOrders, never the hotter cacheOnly sibling
        $n1Diag = null;
        foreach ($prof->diagnostics() as $d) {
            if (\ZendTop\Profile\Diagnostic::KIND_N_PLUS_ONE === $d->kind) {
                $n1Diag = $d;
                break;
            }
        }
        $this->assertNotNull($n1Diag);
        $this->assertContains('loadOrders', $n1Diag->callPath);
        $this->assertNotContains('cacheOnly', $n1Diag->callPath);
        $this->assertStringContainsString('suspected N+1 (prepared)', $n1Diag->summary);
    }

    public function testIdenticalSqlAcrossDriversDoesNotCollapseIntoFalseNPlusOne(): void
    {
        $events = [];
        for ($i = 1; $i <= 3; $i++) {
            $events[] = new \ZendTop\Profile\SqlEvent('SELECT * FROM users WHERE id = ?', 1000, 0, 'load', 'repo.php', 20, null, 'mysql');
            $events[] = new \ZendTop\Profile\SqlEvent('SELECT * FROM users WHERE id = ?', 1000, 0, 'load', 'repo.php', 20, null, 'pgsql');
        }
        $groups = \ZendTop\Sql\QueryNormalizer::analyze($events);
        $this->assertCount(2, $groups);
        foreach ($groups as $g) {
            $this->assertSame(3, $g->count);
            $this->assertNotSame(\ZendTop\Profile\SqlGroup::SEVERITY_N_PLUS_ONE, $g->severity);
        }
    }

    public function testMaxNodesStillCapturesSqlAndFailsIncompleteBudget(): void
    {
        $script = $this->tmpDir().'/max_nodes_sql.php';
        $out = $this->tmpDir().'/max_nodes_sql.ztp';
        file_put_contents($script, <<<'PHP'
<?php
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE items (id INT)');
for ($i = 1; $i <= 6; $i++) {
    $pdo->exec("INSERT INTO items VALUES ({$i})");
}
PHP);

        [$code, , $err] = self::runShell([
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.output="'.$out.'"', '-d', 'zendtop.max_nodes=1', $script,
        ]);
        $this->assertSame(0, $code, $err);

        $prof = ProfileLoader::loadFile($out);
        $this->assertCount(1, $prof->nodes);
        $this->assertGreaterThan(0, $prof->nodesDropped);
        $this->assertSame(7, $prof->totalSql);

        [$checkCode, $checkOut] = self::runShell([PHP_BINARY, self::binPath(), 'check', $out, '--max-sql=0', '--no-n1']);
        $this->assertSame(1, $checkCode, $checkOut);
    }

    public function testRedactSqlAndStripRequestUriQueryAtCaptureTime(): void
    {
        $doc = $this->tmpDir().'/redact-doc';
        $outDir = $this->tmpDir().'/redact-out';
        mkdir($doc, 0777, true);
        mkdir($outDir, 0700, true);
        file_put_contents($doc.'/index.php', <<<'PHP'
<?php
$pdo = new PDO('sqlite::memory:');
$pdo->exec('CREATE TABLE users (id INT, email TEXT)');
$pdo->exec("INSERT INTO users VALUES (42, 'alice@secret.test') /* pii-comment */ -- line-pii");
echo 'OK';
PHP);

        $port = self::allocateFreePort();
        $nullDev = self::nullDevice();
        $proc = proc_open(
            [
                PHP_BINARY, '-d', 'extension="'.self::extPath().'"',
                '-d', 'zendtop.output_dir="'.$outDir.'"', '-d', 'zendtop.redact_sql=1',
                '-S', "127.0.0.1:{$port}", '-t', $doc, $doc.'/index.php',
            ],
            [0 => ['file', $nullDev, 'r'], 1 => ['file', $nullDev, 'w'], 2 => ['file', $nullDev, 'w']],
            $pipes,
            $doc,
        );
        try {
            $this->assertTrue(self::waitForPort($port));
            $body = @file_get_contents("http://127.0.0.1:{$port}/checkout?token=topsecret999&email=bob@secret.test");
            $this->assertSame('OK', $body);
            usleep(120_000);
        } finally {
            self::terminateProcess($proc);
        }

        $files = glob($outDir.'/*.ztp') ?: [];
        $this->assertCount(1, $files);
        $raw = (string) file_get_contents($files[0]);
        $this->assertStringNotContainsString('alice@secret.test', $raw);
        $this->assertStringNotContainsString('pii-comment', $raw);
        $this->assertStringNotContainsString('line-pii', $raw);
        $this->assertStringNotContainsString('topsecret999', $raw);
        $this->assertStringNotContainsString('bob@secret.test', $raw);

        $prof = ProfileLoader::loadFile($files[0]);
        $this->assertTrue($prof->sqlRedacted);
        $this->assertSame('/checkout', $prof->httpUri);
        $this->assertSame(2, $prof->totalSql);
    }

    public function testSqliteRedactionHandlesBackslashesAndAmbiguousQuotes(): void
    {
        $out = $this->tmpDir().'/literals.ztp';
        [$code, $stdout, $err] = self::runShell([
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.redact_sql=1',
            '-d', 'zendtop.output="'.$out.'"', '-r', <<<'PHP'
$pdo = new PDO('sqlite::memory:');
$query = <<<'SQL'
SELECT 'C:\', 'private@example.test' AS email, 'it''s here' /*! comment */
SQL;
echo $pdo->query($query)->fetchColumn(1);
// SQLite builds may disable double-quoted strings or lack digit separators.
// Even unsuccessful calls must be redacted.
$pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_SILENT);
$pdo->query('SELECT "private@example.test", 98_765_432, 0x90_FF, 1.23_45e1_2');
$pdo->query("SELECT 1 AS [user's id], 'private@example.test'");
PHP,
        ]);
        $this->assertSame(0, $code, $err);
        $this->assertSame('private@example.test', $stdout);
        $queries = array_map('trim', array_column(ProfileLoader::loadFile($out)->sqlEvents, 'sql'));
        $this->assertSame(['SELECT ?, ? AS email, ?', 'SELECT ?, ?, ?, ?', "SELECT ? AS [user's id], ?"], $queries);
    }

    public function testHttpChecksDriverStateAfterImplicitRollback(): void
    {
        $out = $this->tmpDir().'/rollback.ztp';
        [$code, $stdout, $err] = self::runShell([
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.output="'.$out.'"', '-r', <<<'PHP'
$pdo = new PDO('sqlite::memory:');
$pdo->beginTransaction();
$pdo->exec('CREATE TABLE ids (id INTEGER PRIMARY KEY); INSERT INTO ids VALUES (1)');
try {
    $pdo->exec('INSERT OR ROLLBACK INTO ids VALUES (1)');
} catch (PDOException) {
}
echo (int) $pdo->inTransaction();
@file_get_contents('http://127.0.0.1:'.$argv[1].'/after');
PHP, '--', (string) self::allocateFreePort(),
        ]);
        $this->assertSame(0, $code, $err);
        $profile = ProfileLoader::loadFile($out);
        $this->assertCount(1, $profile->httpEvents);
        $this->assertSame('1' === $stdout, $profile->httpEvents[0]->inPdoTx);
    }

    public function testPdoTransactionHttpOverlapAndObservedWriteChangesInDiffAndHtml(): void
    {
        $srvFile = $this->tmpDir().'/tx_srv.php';
        file_put_contents($srvFile, '<?php usleep(5000); echo "OK";');
        $port = self::allocateFreePort();
        $nullDev = self::nullDevice();
        $srv = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", $srvFile],
            [0 => ['file', $nullDev, 'r'], 1 => ['file', $nullDev, 'w'], 2 => ['file', $nullDev, 'w']],
            $pipes,
        );

        try {
            $this->assertTrue(self::waitForPort($port));

            $beforeScript = $this->tmpDir().'/tx_before.php';
            $afterScript = $this->tmpDir().'/tx_after.php';
            $beforeZtp = $this->tmpDir().'/tx_before.ztp';
            $afterZtp = $this->tmpDir().'/tx_after.ztp';

            file_put_contents($beforeScript, <<<PHP
<?php
\$pdo = new PDO('sqlite::memory:');
\$pdo->exec('CREATE TABLE orders (id INT, status TEXT)');
\$pdo->exec('CREATE TABLE audit_log (order_id INT)');
\$pdo->beginTransaction();
for (\$i = 1; \$i <= 5; \$i++) {
    \$pdo->exec("UPDATE orders SET status = 'paid' WHERE id = {\$i}");
    \$pdo->exec("INSERT INTO audit_log VALUES ({\$i})");
}
\$pdo->commit();
file_get_contents('http://127.0.0.1:{$port}/notify');
PHP);
            file_put_contents($afterScript, <<<PHP
<?php
\$pdo = new PDO('sqlite::memory:');
\$pdo->exec('CREATE TABLE orders (id INT, status TEXT)');
\$pdo->exec('CREATE TABLE audit_log (order_id INT)');
\$pdo->beginTransaction();
\$pdo->exec("UPDATE orders SET status = 'paid'");
file_get_contents('http://127.0.0.1:{$port}/notify');
\$pdo->commit();
PHP);

            [$rc1, $sum1] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $beforeZtp, '--', PHP_BINARY, $beforeScript]);
            [$rc2, $sum2] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $afterZtp, '--', PHP_BINARY, $afterScript]);
            $this->assertSame(0, $rc1);
            $this->assertSame(0, $rc2);
            $this->assertStringNotContainsString('[TX  ]', $sum1);
            $this->assertStringContainsString('[TX  ]', $sum2);

            $before = ProfileLoader::loadFile($beforeZtp);
            $after = ProfileLoader::loadFile($afterZtp);
            $this->assertTrue($before->pdoTransactions);
            $this->assertTrue($after->pdoTransactions);
            $this->assertCount(0, $before->transactionHttpEvents());
            $this->assertCount(1, $after->transactionHttpEvents());

            $diff = \ZendTop\Profile\ProfileDiff::compare($before, $after);
            $labels = array_column($diff->workChanges, 'label');
            $this->assertContains('HTTP in PDO transaction', $labels);
            $this->assertContains('INSERT audit_log', $labels);

            $md = \ZendTop\Export\MarkdownDiffExporter::export($diff);
            $this->assertStringContainsString('`HTTP in PDO transaction` 0 -> 1', $md);
            $this->assertStringContainsString('`INSERT audit_log` 5 -> 0', $md);

            $html = HtmlFlamegraphExporter::export($after, $diff);
            $this->assertStringContainsString('HTTP in PDO transaction', $html);
            $this->assertStringContainsString('INSERT audit_log', $html);
            $this->assertStringContainsString('Comparison:', $html);
        } finally {
            self::terminateProcess($srv);
        }
    }

    public function testExplainKeepsEventTimestampsWithinWallTime(): void
    {
        $script = $this->tmpDir().'/timeline.php';
        $out = $this->tmpDir().'/timeline.ztp';
        file_put_contents($script, <<<'PHP'
<?php
$db = new PDO('sqlite::memory:');
for ($i = 0; $i < 31; ++$i) {
    $db->query("SELECT 1 AS col{$i}")->fetchColumn();
}
$db->query('SELECT 42')->fetchColumn();
PHP);

        for ($run = 0; $run < 3; ++$run) {
            [$rc, , $err] = self::runShell([
                PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $out, '--', PHP_BINARY, $script,
            ]);
            $this->assertSame(0, $rc, $err);

            $profile = ProfileLoader::loadFile($out);
            $this->assertCount(32, $profile->sqlEvents);
            $this->assertCount(32, $profile->sqlPlans);

            $prevStart = 0;
            foreach ($profile->sqlEvents as $ev) {
                $this->assertNotNull($ev->startNs);
                $this->assertGreaterThanOrEqual($prevStart, $ev->startNs);
                $this->assertLessThanOrEqual($profile->wallNs, $ev->startNs + $ev->ns);
                $prevStart = $ev->startNs;
            }
        }
    }

    public function testExplainPlanCacheDistinguishesLikeWildcardsAndFailsClosedOnOpaqueParams(): void
    {
        $setup = <<<'PHP'
$db = new PDO('sqlite::memory:');
$db->exec("CREATE TABLE products(id INTEGER PRIMARY KEY, name TEXT COLLATE NOCASE);
           CREATE INDEX names ON products(name)");
$db->exec("INSERT INTO products WITH RECURSIVE nums(i) AS (SELECT 1 UNION ALL SELECT i+1 FROM nums WHERE i < 500)
           SELECT i, 'sku-' || i FROM nums");
PHP;

        // Prepared LIKE: both prefix-then-suffix and suffix-then-prefix must catch the full scan.
        foreach (['prefix_first' => ['sku-1%', '%-1'], 'suffix_first' => ['%-1', 'sku-1%']] as $label => $patterns) {
            $script = $this->tmpDir()."/{$label}.php";
            $out = $this->tmpDir()."/{$label}.ztp";
            $patExport = var_export($patterns, true);
            file_put_contents($script, "<?php\n{$setup}\n\$st = \$db->prepare('SELECT id FROM products WHERE name LIKE ?');\nforeach ({$patExport} as \$p) { \$st->execute([\$p]); \$st->fetchAll(); }\n");

            [$rc, , $err] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $out, '--', PHP_BINARY, $script]);
            $this->assertSame(0, $rc, $err);
            $profile = ProfileLoader::loadFile($out);
            $this->assertCount(2, $profile->sqlPlans, $label);

            [$chkRc, $chkOut] = self::runShell([PHP_BINARY, self::binPath(), 'check', $out, '--no-full-scans']);
            $this->assertSame(1, $chkRc, "{$label}: {$chkOut}");
            $this->assertStringContainsString('[SCAN] full table scan on products', $chkOut);
        }

        // Prefix-only patterns reuse a single cached indexed plan and pass --no-full-scans.
        $prefixOnly = $this->tmpDir().'/prefix_only.php';
        $prefixOut = $this->tmpDir().'/prefix_only.ztp';
        file_put_contents($prefixOnly, "<?php\n{$setup}\n\$st = \$db->prepare('SELECT id FROM products WHERE name LIKE ?');\nforeach (['sku-1%', 'sku-2%', 'sku-3%'] as \$p) { \$st->execute([\$p]); \$st->fetchAll(); }\n");
        [$rcP, , $errP] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $prefixOut, '--', PHP_BINARY, $prefixOnly]);
        $this->assertSame(0, $rcP, $errP);
        $this->assertCount(1, ProfileLoader::loadFile($prefixOut)->sqlPlans);
        [$chkP, $chkPOut] = self::runShell([PHP_BINARY, self::binPath(), 'check', $prefixOut, '--no-full-scans']);
        $this->assertSame(0, $chkP, $chkPOut);

        // Inline literal LIKE queries with prefix then leading wildcard must also get distinct plans.
        $litScript = $this->tmpDir().'/literal_like.php';
        $litOut = $this->tmpDir().'/literal_like.ztp';
        file_put_contents($litScript, "<?php\n{$setup}\n\$db->query(\"SELECT id FROM products WHERE name LIKE 'sku-1%'\")->fetchAll();\n\$db->query(\"SELECT id FROM products WHERE name LIKE '%-1'\")->fetchAll();\n");
        [$rcL, , $errL] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $litOut, '--', PHP_BINARY, $litScript]);
        $this->assertSame(0, $rcL, $errL);
        $this->assertCount(2, ProfileLoader::loadFile($litOut)->sqlPlans);
        [$chkL, $chkLOut] = self::runShell([PHP_BINARY, self::binPath(), 'check', $litOut, '--no-full-scans']);
        $this->assertSame(1, $chkL, $chkLOut);

        // Reference-bound bindParam() on LIKE and Stringable object parameters must fail closed instead of borrowing a cached SEARCH plan.
        $bpScript = $this->tmpDir().'/bindparam_like.php';
        $bpOut = $this->tmpDir().'/bindparam_like.ztp';
        file_put_contents($bpScript, "<?php\n{$setup}\n\$st = \$db->prepare('SELECT id FROM products WHERE name LIKE ?');\n\$pat = 'sku-1%';\n\$st->bindParam(1, \$pat);\n\$st->execute(); \$st->fetchAll();\n\$pat = '%-1';\n\$st->execute(); \$st->fetchAll();\n");
        [$rcB, , $errB] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $bpOut, '--', PHP_BINARY, $bpScript]);
        $this->assertSame(0, $rcB, $errB);
        [$chkB, $chkBOut] = self::runShell([PHP_BINARY, self::binPath(), 'check', $bpOut, '--no-full-scans']);
        $this->assertSame(1, $chkB, $chkBOut);
        $this->assertStringContainsString('incomplete', $chkBOut);

        $objScript = $this->tmpDir().'/obj_like.php';
        $objOut = $this->tmpDir().'/obj_like.ztp';
        file_put_contents($objScript, "<?php\n{$setup}\n\$st = \$db->prepare('SELECT id FROM products WHERE name LIKE ?');\n\$st->execute(['sku-1%']); \$st->fetchAll();\n\$obj = new class { public int \$n = 0; public function __toString(): string { ++\$this->n; return '%-1'; } };\n\$st->execute([\$obj]); \$st->fetchAll();\necho 'CALLS=', \$obj->n;\n");
        [$rcO, $outO, $errO] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $objOut, '--', PHP_BINARY, $objScript]);
        $this->assertSame(0, $rcO, $errO);
        $this->assertStringContainsString('CALLS=1', $outO);
        [$chkO, $chkOOut] = self::runShell([PHP_BINARY, self::binPath(), 'check', $objOut, '--no-full-scans']);
        $this->assertSame(1, $chkO, $chkOOut);
        $this->assertStringContainsString('incomplete', $chkOOut);
    }

    public function testMysqlExplainPreservesApplicationShowWarnings(): void
    {
        if (!getenv('ZENDTOP_TEST_MYSQL_DSN') || !\extension_loaded('pdo_mysql')) {
            $this->markTestSkipped('Requires pdo_mysql and ZENDTOP_TEST_MYSQL_DSN');
        }

        $script = $this->tmpDir().'/mysql_warnings.php';
        $out = $this->tmpDir().'/mysql_warnings.ztp';
        file_put_contents($script, <<<'PHP'
<?php
$db = new PDO(
    (string) getenv('ZENDTOP_TEST_MYSQL_DSN'),
    (string) (getenv('ZENDTOP_TEST_MYSQL_USER') ?: 'root'),
    (string) (getenv('ZENDTOP_TEST_MYSQL_PASSWORD') ?: ''),
);
$results = [];
foreach (['SELECT 42', "SELECT CAST('wrong' AS UNSIGNED)", "SELECT CAST('wrong' AS UNSIGNED)"] as $query) {
    $db->query($query)->fetchAll();
    $results[] = $db->query('SHOW WARNINGS')->fetchAll(PDO::FETCH_COLUMN, 1);
}
$db->beginTransaction();
$db->query('SELECT 1')->fetchAll();
$db->commit();
$results[] = $db->query('SHOW WARNINGS')->fetchAll(PDO::FETCH_COLUMN, 1);
echo 'WARNINGS=', json_encode($results);
exit(0);
PHP);

        [$rc, $stdout, $err] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $out, '--', PHP_BINARY, $script,
        ]);
        $this->assertSame(0, $rc, $err);
        $this->assertStringContainsString('WARNINGS=[[],[1292],[1292],[]]', $stdout);

        $profile = ProfileLoader::loadFile($out);
        $this->assertCount(2, $profile->sqlPlans);
        foreach ($profile->sqlEvents as $ev) {
            $this->assertNotNull($ev->startNs);
            $this->assertLessThanOrEqual($profile->wallNs, $ev->startNs + $ev->ns);
        }

        [$chkRc, $chkOut] = self::runShell([PHP_BINARY, self::binPath(), 'check', $out, '--no-full-scans']);
        $this->assertSame(0, $chkRc, $chkOut);
    }

    public function testSqlite3AuthorizerIsNotInvokedTwiceByAutomaticExplain(): void
    {
        if (!\class_exists(\SQLite3::class)) {
            $this->markTestSkipped('SQLite3 extension not available');
        }

        $script = $this->tmpDir().'/sqlite3_authorizer.php';
        $out = $this->tmpDir().'/sqlite3_authorizer.ztp';
        file_put_contents($script, <<<'PHP'
<?php
$db = new SQLite3(':memory:');
$db->exec('CREATE TABLE orders (id INTEGER)');
$db->exec('INSERT INTO orders VALUES (1)');

$audit = new SQLite3(':memory:');
$audit->exec('CREATE TABLE reads (n INTEGER)');

$db->setAuthorizer(static function (int $action, ?string $table) use ($audit): int {
    if ($action === SQLite3::READ && $table === 'orders') {
        $audit->exec('INSERT INTO reads VALUES (1)');
    }
    return SQLite3::OK;
});

$v1 = $db->querySingle('SELECT id FROM orders');
$r1 = $db->query('SELECT id FROM orders');
$r1->fetchArray();
$r1->finalize();
$st = $db->prepare('SELECT id FROM orders');
$r2 = $st->execute();
$r2->fetchArray();
$r2->finalize();
$st->close();

echo 'READS='.$audit->querySingle('SELECT count(*) FROM reads')."\n";

// Clearing the authorizer must restore automatic EXPLAIN on subsequent reads.
$db->setAuthorizer(null);
$v2 = $db->querySingle('SELECT id FROM orders WHERE id = 1');
echo "AFTER_CLEAR={$v1},{$v2}\n";

// Re-enabling authorizer and reopening must clear tracked authorizer state.
$db->setAuthorizer(static fn (): int => SQLite3::OK);
$db->close();
$db->open(':memory:');
$db->exec('CREATE TABLE reopened (id INTEGER PRIMARY KEY)');
$db->exec('INSERT INTO reopened VALUES (7)');
$v3 = $db->querySingle('SELECT id FROM reopened WHERE id = 7');
echo "REOPENED={$v3}\n";
PHP);

        [$rc, $stdout, $err] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $out, '--', PHP_BINARY, $script,
        ]);
        $this->assertSame(0, $rc, $err);
        $this->assertStringContainsString("READS=3\n", $stdout);
        $this->assertStringContainsString("AFTER_CLEAR=1,1\n", $stdout);
        $this->assertStringContainsString("REOPENED=7\n", $stdout);

        $profile = ProfileLoader::loadFile($out);
        $plansBySql = [];
        foreach ($profile->sqlEvents as $ev) {
            if (str_starts_with($ev->sql, 'SELECT ')) {
                $plansBySql[$ev->sql] = $ev->planId;
            }
        }
        $this->assertTrue(\array_key_exists('SELECT id FROM orders', $plansBySql));
        $this->assertNull($plansBySql['SELECT id FROM orders']);
        $this->assertNotNull($plansBySql['SELECT id FROM orders WHERE id = 1'] ?? null);
        $this->assertNotNull($plansBySql['SELECT id FROM reopened WHERE id = 7'] ?? null);

        // Unplanned authorizer-protected read must fail --no-full-scans honestly as incomplete with reason.
        [$chkRc, $chkOut] = self::runShell([PHP_BINARY, self::binPath(), 'check', $out, '--no-full-scans']);
        $this->assertSame(1, $chkRc, $chkOut);
        $this->assertStringContainsString('incomplete', $chkOut);
        $this->assertStringContainsString('SELECT id FROM orders', $chkOut);
    }

    public function testExplainPartialIndexIsOrderIndependent(): void
    {
        $script = $this->tmpDir().'/partial_orders.php';
        file_put_contents($script, <<<'PHP'
<?php
$db = new PDO('sqlite::memory:');
$db->exec("CREATE TABLE orders(user_id INT, status TEXT);
CREATE INDEX open_orders ON orders(user_id) WHERE status='open';
INSERT INTO orders VALUES (42,'open'), (42,'closed')");
$q = $db->prepare("SELECT * FROM orders WHERE user_id=42 AND status=?");
foreach (array_slice($argv, 1) as $status) {
    $q->execute([$status]);
    $q->fetchAll();
}
PHP);

        foreach (['open_first' => ['open', 'closed'], 'closed_first' => ['closed', 'open']] as $label => $order) {
            $out = $this->tmpDir()."/{$label}.ztp";
            [$rc, , $err] = self::runShell([
                PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $out, '--', PHP_BINARY, $script, $order[0], $order[1],
            ]);
            $this->assertSame(0, $rc, $err);
            $this->assertCount(2, ProfileLoader::loadFile($out)->sqlPlans, $label);

            [$chkRc, $chkOut] = self::runShell([PHP_BINARY, self::binPath(), 'check', $out, '--no-full-scans']);
            $this->assertSame(1, $chkRc, "{$label}: {$chkOut}");
            $this->assertStringContainsString('[SCAN] full table scan on orders', $chkOut);
        }

        // Integer partial-index predicates (bindValue PARAM_INT and inline literals) must also catch scans regardless of order.
        $litScript = $this->tmpDir().'/partial_inline.php';
        $litOut = $this->tmpDir().'/partial_inline.ztp';
        file_put_contents($litScript, <<<'PHP'
<?php
$db = new PDO('sqlite::memory:');
$db->exec("CREATE TABLE flags(id INT, active INT);
CREATE INDEX active_flags ON flags(id) WHERE active=1;
INSERT INTO flags VALUES (1,1), (2,0)");
$q = $db->prepare('SELECT * FROM flags WHERE id=1 AND active=?');
$q->bindValue(1, 1, PDO::PARAM_INT);
$q->execute();
$q->fetchAll();
$q->bindValue(1, 0, PDO::PARAM_INT);
$q->execute();
$q->fetchAll();
PHP);
        [$rcL, , $errL] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $litOut, '--', PHP_BINARY, $litScript]);
        $this->assertSame(0, $rcL, $errL);
        $this->assertCount(2, ProfileLoader::loadFile($litOut)->sqlPlans);
        [$chkL, $chkLOut] = self::runShell([PHP_BINARY, self::binPath(), 'check', $litOut, '--no-full-scans']);
        $this->assertSame(1, $chkL, $chkLOut);
    }

    public function testExplainAndCheckHandleLeadingUtf8Bom(): void
    {
        $script = $this->tmpDir().'/bom_sql.php';
        file_put_contents($script, <<<'PHP'
<?php
$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE orders(id INTEGER PRIMARY KEY, name TEXT)');
$db->exec("INSERT INTO orders VALUES (1,'sample')");
echo $db->query("\xEF\xBB\xBFSELECT id FROM orders WHERE name='sample'")->fetchColumn(), "\n";
PHP);

        $bomOut = $this->tmpDir().'/bom.ztp';
        [$rc, $stdout, $err] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $bomOut, '--', PHP_BINARY, $script]);
        $this->assertSame(0, $rc, $err);
        $this->assertStringContainsString("1\n", $stdout);

        [$chkRc, $chkOut] = self::runShell([PHP_BINARY, self::binPath(), 'check', $bomOut, '--no-full-scans']);
        $this->assertSame(1, $chkRc, $chkOut);
        $this->assertStringContainsString('[SCAN] full table scan on orders', $chkOut);

        $noExpOut = $this->tmpDir().'/bom_noexp.ztp';
        [$rcNoExp, , $errNoExp] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--no-explain', '-o', $noExpOut, '--', PHP_BINARY, $script]);
        $this->assertSame(0, $rcNoExp, $errNoExp);
        [$chkNoExp, $chkNoExpOut] = self::runShell([PHP_BINARY, self::binPath(), 'check', $noExpOut, '--no-full-scans']);
        $this->assertSame(1, $chkNoExp, $chkNoExpOut);
        $this->assertStringContainsString('incomplete', $chkNoExpOut);
    }

    public function testDistinctConnectionsDoNotTriggerDuplicateReadAdvice(): void
    {
        $multiScript = $this->tmpDir().'/multi_tenants.php';
        $multiOut = $this->tmpDir().'/multi_tenants.ztp';
        file_put_contents($multiScript, <<<'PHP'
<?php
$dbs = [];
foreach (range(1, 6) as $id) {
    $db = new PDO('sqlite::memory:');
    $db->exec("CREATE TABLE settings(name TEXT); INSERT INTO settings VALUES ('store$id')");
    $dbs[] = $db;
}
foreach ($dbs as $db) {
    $db->query('select name from settings limit 1')->fetchColumn();
}
PHP);
        [$rc, , $err] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $multiOut, '--', PHP_BINARY, $multiScript]);
        $this->assertSame(0, $rc, $err);
        $prof = ProfileLoader::loadFile($multiOut);
        $this->assertSame(0, $prof->nPlusOneCount());
        foreach ($prof->sqlGroups() as $g) {
            $this->assertNotSame('dup', $g->severity);
            $this->assertNotSame('n+1', $g->severity);
            $this->assertFalse($g->identicalRaw);
        }
        foreach ($prof->diagnostics() as $d) {
            $this->assertNotSame('DUP', $d->badge);
            $this->assertNotSame('XDUP', $d->badge);
        }

        // Prepared statements with --no-explain must still keep per-connection identity.
        $prepScript = $this->tmpDir().'/multi_tenants_prep.php';
        $prepOut = $this->tmpDir().'/multi_tenants_prep.ztp';
        file_put_contents($prepScript, <<<'PHP'
<?php
$stmts = [];
foreach (range(1, 6) as $id) {
    $db = new PDO('sqlite::memory:');
    $db->exec("CREATE TABLE settings(name TEXT); INSERT INTO settings VALUES ('store$id')");
    $stmts[] = $db->prepare('select name from settings limit 1');
}
foreach ($stmts as $st) {
    $st->execute();
    $st->fetchColumn();
}
PHP);
        [$rcP, , $errP] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--no-explain', '-o', $prepOut, '--', PHP_BINARY, $prepScript]);
        $this->assertSame(0, $rcP, $errP);
        $prepProf = ProfileLoader::loadFile($prepOut);
        foreach ($prepProf->sqlGroups() as $g) {
            $this->assertNotSame('dup', $g->severity);
            $this->assertNotSame('n+1', $g->severity);
        }

        // Six identical reads on one connection must still flag duplicate-read caching advice.
        $singleScript = $this->tmpDir().'/single_tenant.php';
        $singleOut = $this->tmpDir().'/single_tenant.ztp';
        file_put_contents($singleScript, <<<'PHP'
<?php
$db = new PDO('sqlite::memory:');
$db->exec("CREATE TABLE settings(name TEXT); INSERT INTO settings VALUES ('store1')");
for ($i = 0; $i < 6; ++$i) {
    $db->query('select name from settings limit 1')->fetchColumn();
}
PHP);
        [$rcS, , $errS] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $singleOut, '--', PHP_BINARY, $singleScript]);
        $this->assertSame(0, $rcS, $errS);
        $singleProf = ProfileLoader::loadFile($singleOut);
        $dupDiags = array_values(array_filter($singleProf->diagnostics(), static fn ($d): bool => 'DUP' === $d->badge));
        $this->assertCount(1, $dupDiags);
    }

    public function testReusedPdoStatementExecuteReplacesBoundParamsForExplain(): void
    {
        $dir = $this->tmpDir().'/stmt_reuse';
        mkdir($dir, 0700, true);
        $script = $dir.'/jobs.php';
        file_put_contents($script, <<<'PHP'
<?php
$db = new PDO('sqlite::memory:');
$db->exec("CREATE TABLE products (sku TEXT COLLATE NOCASE);
CREATE INDEX by_sku ON products(sku);
INSERT INTO products VALUES ('A123'), ('A233'), ('B123')");
$st = $db->prepare('SELECT sku FROM products WHERE sku LIKE ?');
$st->bindValue(1, 'A%');
for ($i = 1; $i <= 4; $i++) {
    zendtop_start("job{$i}");
    if ($i === 2) {
        $st->execute(['%123']);
    } else {
        $st->execute();
    }
    $st->fetchAll(PDO::FETCH_COLUMN);
    zendtop_stop($argv[1]."/job{$i}.ztp");
}
// Also verify idle execute($params) updates persisted binds for the next capture.
$st->execute(['A%']);
$st->fetchAll(PDO::FETCH_COLUMN);
zendtop_start('job5');
$st->execute();
$st->fetchAll(PDO::FETCH_COLUMN);
zendtop_stop($argv[1].'/job5.ztp');
PHP);

        [$rc, , $err] = self::runShell([
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"',
            '-d', 'zendtop.worker=1', '-d', 'zendtop.explain=1',
            '-d', 'zendtop.output_dir="'.$dir.'"',
            $script, $dir,
        ]);
        $this->assertSame(0, $rc, $err);

        foreach ([1 => 0, 2 => 1, 3 => 1, 4 => 1, 5 => 0] as $job => $expectedRc) {
            [$chkRc, $chkOut] = self::runShell([PHP_BINARY, self::binPath(), 'check', "{$dir}/job{$job}.ztp", '--no-full-scans']);
            $this->assertSame($expectedRc, $chkRc, "job{$job}: {$chkOut}");
        }
    }

    public function testPdoSqlInitiatedTransactionMarksHttpCalls(): void
    {
        $port = self::allocateFreePort();
        $srvScript = $this->tmpDir().'/tx_http_srv.php';
        file_put_contents($srvScript, "<?php echo 'ok';\n");
        $nullDev = self::nullDevice();
        $proc = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", $srvScript],
            [0 => ['file', $nullDev, 'r'], 1 => ['file', $nullDev, 'w'], 2 => ['file', $nullDev, 'w']],
            $pipes,
        );

        try {
            $this->assertTrue(self::waitForPort($port));
            $script = $this->tmpDir().'/tx_sql_http.php';
            $out = $this->tmpDir().'/tx_sql_http.ztp';
            file_put_contents($script, <<<PHP
<?php
\$pdo = new PDO('sqlite::memory:');
\$pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY)');
zendtop_start('order');
\$pdo->exec('BEGIN DEFERRED TRANSACTION');
\$pdo->exec('INSERT INTO orders DEFAULT VALUES');
file_get_contents('http://127.0.0.1:{$port}/inside');
\$pdo->exec('COMMIT');
file_get_contents('http://127.0.0.1:{$port}/outside');
zendtop_stop(\$argv[1]);
PHP);
            [$rc, , $err] = self::runShell([
                PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.worker=1', $script, $out,
            ]);
            $this->assertSame(0, $rc, $err);

            $prof = ProfileLoader::loadFile($out);
            $this->assertCount(2, $prof->httpEvents);
            $this->assertTrue($prof->httpEvents[0]->inPdoTx);
            $this->assertFalse($prof->httpEvents[1]->inPdoTx);
        } finally {
            self::terminateProcess($proc);
        }
    }

    public function testFailedPdoExecuteWithArrayStillUpdatesPersistedExplainParams(): void
    {
        $dir = $this->tmpDir().'/stmt_lock_retry';
        mkdir($dir, 0700, true);
        $script = $dir.'/retry.php';
        file_put_contents($script, <<<'PHP'
<?php
$f = $argv[1].'/retry.sqlite';
$db = new PDO("sqlite:$f");
$db->setAttribute(PDO::ATTR_TIMEOUT, 0);
$writer = new PDO("sqlite:$f");
$db->exec("CREATE TABLE products(sku TEXT COLLATE NOCASE);
CREATE INDEX by_sku ON products(sku);
INSERT INTO products VALUES ('A123'), ('A233'), ('B123')");
$st = $db->prepare('SELECT sku FROM products WHERE sku LIKE ?');
for ($i = 1; $i <= 4; $i++) {
    if ($i === 2) {
        $writer->exec('BEGIN EXCLUSIVE');
    }
    zendtop_start("job{$i}");
    try {
        if ($i === 1) {
            $st->execute(['A%']);
        } elseif ($i === 3) {
            $st->execute();
        } else {
            $st->execute(['%123']);
        }
        $st->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException) {
    }
    zendtop_stop($argv[1]."/j{$i}.ztp");
    if ($i === 2) {
        $writer->exec('ROLLBACK');
    }
}
// Also verify idle failed execute(['A%']) updates persisted params for subsequent execute().
$writer->exec('BEGIN EXCLUSIVE');
try {
    $st->execute(['A%']);
} catch (PDOException) {
}
$writer->exec('ROLLBACK');
zendtop_start('job5');
$st->execute();
$st->fetchAll(PDO::FETCH_COLUMN);
zendtop_stop($argv[1].'/j5.ztp');
PHP);

        [$rc, , $err] = self::runShell([
            PHP_BINARY, '-d', 'extension="'.self::extPath().'"',
            '-d', 'zendtop.worker=1', '-d', 'zendtop.explain=1',
            '-d', 'zendtop.output_dir="'.$dir.'"',
            $script, $dir,
        ]);
        $this->assertSame(0, $rc, $err);

        foreach ([1 => 0, 3 => 1, 4 => 1, 5 => 0] as $job => $expectedRc) {
            [$chkRc, $chkOut] = self::runShell([PHP_BINARY, self::binPath(), 'check', "{$dir}/j{$job}.ztp", '--no-full-scans']);
            $this->assertSame($expectedRc, $chkRc, "j{$job}: {$chkOut}");
        }
    }

    public function testSqliteSavepointAndReleaseTrackPdoTransactionsAndExplainDeferral(): void
    {
        $port = self::allocateFreePort();
        $srvScript = $this->tmpDir().'/sp_http_srv.php';
        file_put_contents($srvScript, "<?php echo 'ok';\n");
        $nullDev = self::nullDevice();
        $proc = proc_open(
            [PHP_BINARY, '-S', "127.0.0.1:{$port}", $srvScript],
            [0 => ['file', $nullDev, 'r'], 1 => ['file', $nullDev, 'w'], 2 => ['file', $nullDev, 'w']],
            $pipes,
        );

        try {
            $this->assertTrue(self::waitForPort($port));
            $script = $this->tmpDir().'/sp_tx.php';
            $out = $this->tmpDir().'/sp_tx.ztp';
            file_put_contents($script, <<<PHP
<?php
\$pdo = new PDO('sqlite::memory:');
\$pdo->exec('CREATE TABLE orders (id INTEGER PRIMARY KEY, sku TEXT)');
\$pdo->exec('SAVEPOINT ship');
\$pdo->exec("INSERT INTO orders VALUES (1, 'A')");
\$pdo->exec('SAVEPOINT inner_sp');
\$pdo->exec('RELEASE inner_sp');
// Outer savepoint is still open.
file_get_contents('http://127.0.0.1:{$port}/inside');
\$pdo->query('SELECT * FROM orders WHERE sku = "A"')->fetchAll();
\$pdo->exec('RELEASE ship');
// Outer savepoint is now committed and closed.
file_get_contents('http://127.0.0.1:{$port}/outside');
PHP);
            [$rc, , $err] = self::runShell([
                PHP_BINARY, '-d', 'extension="'.self::extPath().'"', '-d', 'zendtop.explain=1', '-d', 'zendtop.output="'.$out.'"', $script,
            ]);
            $this->assertSame(0, $rc, $err);

            $prof = ProfileLoader::loadFile($out);
            $this->assertCount(2, $prof->httpEvents);
            $this->assertTrue($prof->httpEvents[0]->inPdoTx);
            $this->assertFalse($prof->httpEvents[1]->inPdoTx);

            // Deferred EXPLAIN inside SAVEPOINT drained cleanly upon outermost RELEASE.
            [$chkRc, $chkOut] = self::runShell([PHP_BINARY, self::binPath(), 'check', $out, '--no-full-scans']);
            $this->assertSame(1, $chkRc, $chkOut);
            $this->assertStringContainsString('[SCAN] full table scan on orders', $chkOut);
        } finally {
            self::terminateProcess($proc);
        }
    }
}
