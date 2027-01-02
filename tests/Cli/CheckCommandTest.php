<?php

declare(strict_types=1);

namespace ZendTop\Tests\Cli;

use ZendTop\Profile\ProfileChecker;
use ZendTop\Tests\TestCase;

final class CheckCommandTest extends TestCase
{
    public function testUnitAndDeltaParsersHandleValidAndInvalidInputs(): void
    {
        $this->assertSame(0, ProfileChecker::parseNonNegativeInt('0'));
        $this->assertSame(42, ProfileChecker::parseNonNegativeInt('42'));
        $this->assertNull(ProfileChecker::parseNonNegativeInt('-1'));
        $this->assertNull(ProfileChecker::parseNonNegativeInt('1.5'));
        $this->assertNull(ProfileChecker::parseNonNegativeInt('10x'));

        $this->assertSame(512, ProfileChecker::parseBytes('512'));
        $this->assertSame(512 * 1024, ProfileChecker::parseBytes('512K'));
        $this->assertSame(64 * 1024 * 1024, ProfileChecker::parseBytes('64M'));
        $this->assertSame((int) round(1.5 * 1024 * 1024 * 1024), ProfileChecker::parseBytes('1.5GB'));
        $this->assertNull(ProfileChecker::parseBytes('-5M'));
        $this->assertNull(ProfileChecker::parseBytes('64TB'));
        $this->assertNull(ProfileChecker::parseBytes('8589934592G'));

        $this->assertSame(500, ProfileChecker::parseDurationNs('500ns'));
        $this->assertSame(250_000, ProfileChecker::parseDurationNs('250us'));
        $this->assertSame(200_000_000, ProfileChecker::parseDurationNs('200ms'));
        $this->assertSame(1_500_000_000, ProfileChecker::parseDurationNs('1.5s'));
        $this->assertNull(ProfileChecker::parseDurationNs('200'));
        $this->assertNull(ProfileChecker::parseDurationNs('-10ms'));
        $this->assertNull(ProfileChecker::parseDurationNs('9223372036854775808ns'));

        $this->assertSame(['kind' => 'pct', 'value' => 15.0], ProfileChecker::parseDelta('15%', ProfileChecker::parseNonNegativeInt(...)));
        $this->assertSame(['kind' => 'abs', 'value' => 5_242_880], ProfileChecker::parseDelta('5M', ProfileChecker::parseBytes(...)));
        $this->assertNull(ProfileChecker::parseDelta('-5%', ProfileChecker::parseNonNegativeInt(...)));
        $this->assertNull(ProfileChecker::parseDelta('2000000%', ProfileChecker::parseNonNegativeInt(...)));
        $this->assertNull(ProfileChecker::parseDelta(str_repeat('9', 400).'%', ProfileChecker::parseNonNegativeInt(...)));
        $this->assertNull(ProfileChecker::parseDelta('bad', ProfileChecker::parseDurationNs(...)));
    }

    public function testSingleProfileCheckPassesAndFailsWithOffendingCallsites(): void
    {
        $slow = $this->tmpDir().'/slow.ztp';
        $fast = $this->tmpDir().'/fast.ztp';

        [$c1] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $slow, '--',
            PHP_BINARY, self::rootDir().'/examples/demo_slow.php',
        ]);
        [$c2] = self::runShell([
            PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $fast, '--',
            PHP_BINARY, self::rootDir().'/examples/demo_fast.php',
        ]);
        $this->assertSame(0, $c1);
        $this->assertSame(0, $c2);

        // Slow demo has SQL N+1 and > 20 SQL queries -> check fails with exit 1 and offending callsite
        [$failCode, $failOut] = self::runShell([
            PHP_BINARY, self::binPath(), 'check', $slow, '--no-n1', '--max-sql=20',
        ]);
        $this->assertSame(1, $failCode);
        $this->assertStringContainsString('zendtop check [FAIL]', $failOut);
        $this->assertStringContainsString('[FAIL] SQL N+1', $failOut);
        $this->assertStringContainsString('[FAIL] SQL queries', $failOut);
        $this->assertStringContainsString('Offending callsites:', $failOut);
        $this->assertStringContainsString('demo_slow.php:', $failOut);

        // Fast demo has 0 N+1 and few queries -> check passes with exit 0
        [$passCode, $passOut] = self::runShell([
            PHP_BINARY, self::binPath(), 'check', $fast, '--no-n1', '--max-sql=20', '--max-mem=64M', '--max-wall=10s',
        ]);
        $this->assertSame(0, $passCode, $passOut);
        $this->assertStringContainsString('zendtop check [PASS]', $passOut);
        $this->assertStringContainsString('[PASS] SQL N+1', $passOut);

        // Baseline check: fast -> slow fails regressions; slow -> fast passes regressions
        [$regCode, $regMd] = self::runShell([
            PHP_BINARY, self::binPath(), 'check', $fast, $slow,
            '--no-new-n1', '--max-sql-delta=0', '--max-mem-delta=50%', '--markdown',
        ]);
        $this->assertSame(1, $regCode);
        $this->assertStringContainsString('### zendtop check: FAIL', $regMd);
        $this->assertStringContainsString('| **FAIL** | SQL N+1 delta |', $regMd);
        $this->assertStringContainsString('| **FAIL** | SQL queries delta |', $regMd);
        $this->assertStringContainsString('#### Offending callsites', $regMd);

        [$impCode, $impOut] = self::runShell([
            PHP_BINARY, self::binPath(), 'check', $slow, $fast,
            '--no-new-n1', '--max-sql-delta=0', '--max-wall-delta=50%',
        ]);
        $this->assertSame(0, $impCode, $impOut);
        $this->assertStringContainsString('zendtop check [PASS]', $impOut);
    }

    private function capture(string $name, array $sql = [], array $http = [], array $meta = [], array $plans = []): string
    {
        $path = $this->tmpDir().'/'.$name.'.ztp';
        file_put_contents($path, json_encode([
            'version' => 1, 'meta' => $meta + ['wall_ns' => 1000], 'sql' => $sql, 'http' => $http,
            'sql_plans' => $plans,
        ], \JSON_THROW_ON_ERROR));

        return $path;
    }

    public function testFullScanCheckNeedsAPlanForEveryReadInOneGroup(): void
    {
        $check = [PHP_BINARY, self::binPath(), 'check', '--no-full-scans'];
        $plans = [['driver' => 'sqlite', 'steps' => [['detail' => 'SEARCH orders USING INTEGER PRIMARY KEY (rowid=?)']]]];
        $lookup = ['driver' => 'sqlite', 'sql' => 'SELECT * FROM orders WHERE "id" = ?', 'plan' => 0];
        $write = ['driver' => 'sqlite', 'sql' => 'INSERT INTO orders (id) VALUES (?)'];
        $complete = $this->capture('complete', [$write, $lookup, $lookup], plans: $plans);
        [$code, $text] = self::runShell([...$check, $complete]);
        $this->assertSame(0, $code, $text);

        // After the plan cap, a different column can normalize into the same group as the indexed lookup.
        $unplanned = ['driver' => 'sqlite', 'sql' => '/* trace */ SELECT * FROM orders WHERE "email" = ?'];
        $partial = $this->capture('partial', [$lookup, $unplanned], plans: $plans);
        [$code, $text] = self::runShell([...$check, $partial]);
        $this->assertSame(1, $code, $text);
        $this->assertStringContainsString('incomplete', $text);
    }

    public function testFullScanCheckKeepsKnownScansWhenAnotherPlanCannotBeResolved(): void
    {
        $file = $this->capture('scanned', [
            ['sql' => 'SELECT * FROM orders WHERE email = ?', 'plan' => 0],
            ['sql' => 'WITH active AS (SELECT * FROM users) SELECT * FROM active', 'plan' => 1],
        ], plans: [['driver' => 'sqlite', 'steps' => [['detail' => 'SCAN orders']]]]);
        [$code, $text] = self::runShell([PHP_BINARY, self::binPath(), 'check', $file, '--no-full-scans']);
        $this->assertSame(1, $code, $text);
        $this->assertStringContainsString('incomplete', $text);
        $this->assertStringContainsString('[SCAN] full table scan on orders', $text);
    }

    public function testFullScanCheckFailsWhenSqlEventsAreMissing(): void
    {
        $check = [PHP_BINARY, self::binPath(), 'check', '--no-full-scans'];
        [$code, $out] = self::runShell([...$check, $this->capture('dropped', meta: ['sql_dropped' => 1])]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('incomplete', $out);
        [$code, $out] = self::runShell([...$check, $this->capture('missing', meta: ['total_sql' => 1])]);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('incomplete', $out);
    }

    public function testReplacingOneLoopWithAnotherFailsEvenWhenTheTotalFalls(): void
    {
        $sql = static fn (string $table, int $count): array => array_fill(0, $count, [
            'sql' => "SELECT * FROM {$table} WHERE id = ?", 'file' => 'db.php', 'line' => 10,
        ]);
        $http = static fn (string $path): array => array_fill(0, 3, [
            'url' => "https://api.test/{$path}/1", 'file' => 'sync.php', 'line' => 15,
        ]);
        $before = $this->capture('before', $sql('orders', 6), [...$http('users'), ...$http('products')]);
        $after = $this->capture('after', $sql('items', 600), $http('invoices'));

        [$code, $out] = self::runShell([PHP_BINARY, self::binPath(), 'check', $before, $after, '--no-new-n1', '--no-new-http-loops']);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('[FAIL] SQL N+1 delta', $out);
        $this->assertStringContainsString('[N+1] 600x', $out);
        $this->assertStringContainsString('[FAIL] HTTP loops delta', $out);
        $this->assertStringContainsString('/invoices/{id}', $out);
    }

    public function testLoopIdentitySurvivesCheckoutAndLineChangesButKeepsCallerAndDriver(): void
    {
        $capture = function (string $name, string $file, int $line, string $driver, string $caller): string {
            $site = ['file' => $file, 'line' => $line];

            return $this->capture($name,
                array_fill(0, 5, $site + ['sql' => 'SELECT * FROM orders WHERE id = ?', 'driver' => $driver, 'caller' => 'load']),
                array_fill(0, 3, $site + ['url' => "https://api.test/orders/{$line}", 'caller' => $caller]),
            );
        };
        $base = $capture('base', '/runner/a/src/Order.php', 5, 'mysqli', 'fetch');
        $moved = $capture('moved', 'C:\\build\\src\\Order.php', 80, 'mysqli', 'fetch');
        $changed = $capture('changed', '/runner/a/src/Order.php', 5, 'pgsql', 'sync');
        $check = [PHP_BINARY, self::binPath(), 'check', '--no-new-n1', '--no-new-http-loops', $base];

        [$pass, $out] = self::runShell([...$check, $moved]);
        $this->assertSame(0, $pass, $out);
        $this->assertStringNotContainsString('Offending callsites', $out);
        [$fail, $out] = self::runShell([...$check, $changed]);
        $this->assertSame(1, $fail, $out);
        $this->assertStringContainsString('[FAIL] SQL N+1 delta', $out);
        $this->assertStringContainsString('[FAIL] HTTP loops delta', $out);
    }

    public function testIncompleteCaptureOnlyFailsChecksThatNeedTheMissingEvents(): void
    {
        $full = $this->capture('full');
        $partial = $this->capture('partial', meta: ['sql_dropped' => 1, 'http_dropped' => 2]);
        $nodes = $this->capture('nodes', meta: ['nodes_dropped' => 1]);
        $check = [PHP_BINARY, self::binPath(), 'check'];

        [$fail, $out] = self::runShell([...$check, $partial, '--no-n1', '--no-http-loops', '--max-sql=1', '--max-http=2']);
        $this->assertSame(1, $fail, $out);
        $this->assertStringContainsString('[FAIL] SQL N+1', $out);
        $this->assertStringContainsString('[FAIL] HTTP loops', $out);
        $this->assertStringContainsString('incomplete', $out);
        $this->assertStringContainsString('[PASS] SQL queries', $out);
        $this->assertStringContainsString('[PASS] HTTP calls', $out);

        [$fail, $out] = self::runShell([...$check, $partial, $full, '--no-new-n1', '--no-new-http-loops']);
        $this->assertSame(1, $fail, $out);
        $this->assertStringContainsString('[FAIL] SQL N+1 delta', $out);
        $this->assertStringContainsString('[FAIL] HTTP loops delta', $out);

        [$fail, $out] = self::runShell([...$check, $full, $nodes, '--max-sql=0', '--max-http=0', '--max-sql-delta=0', '--max-http-delta=0', '--max-wall=1s']);
        $this->assertSame(1, $fail, $out);
        $this->assertSame(4, substr_count($out, '  [FAIL]'));
        $this->assertStringContainsString('[PASS] Wall time', $out);
    }

    public function testCheckRejectsEmptyProfilesOnEitherSide(): void
    {
        $empty = $this->tmpDir().'/empty.ztp';
        file_put_contents($empty, '{"version":1}');
        $full = $this->capture('full');
        [$target] = self::runShell([PHP_BINARY, self::binPath(), 'check', $empty, '--max-sql=0']);
        [$baseline] = self::runShell([PHP_BINARY, self::binPath(), 'check', $empty, $full, '--no-new-n1']);
        $this->assertSame(2, $target);
        $this->assertSame(2, $baseline);
    }

    public function testCheckRejectsInvalidFlagsMissingRulesAndSanitizesMarkdown(): void
    {
        $profPath = $this->tmpDir().'/edge.ztp';
        file_put_contents($profPath, json_encode([
            'version' => 1,
            'meta' => [
                'php_version' => '8.4.0',
                'label' => "GET /orders`bad\n|pipe\e]52;c;xx\x07",
                'wall_ns' => 10_000_000,
                'peak_mem_bytes' => 2 * 1024 * 1024,
                'total_sql' => 3,
                'sql_dropped' => 1,
                'total_http' => 4,
                'total_http_ns' => 40_000_000,
            ],
            'funcs' => [],
            'nodes' => [],
            'sql' => [],
            'http' => [
                ['url' => 'https://api.test/v1/items/1', 'start_ns' => 0, 'ns' => 10_000_000, 'caller' => 'sync', 'file' => 'sync.php', 'line' => 9],
                ['url' => 'https://api.test/v1/items/2', 'start_ns' => 10_000_000, 'ns' => 10_000_000, 'caller' => 'sync', 'file' => 'sync.php', 'line' => 9],
                ['url' => 'https://api.test/v1/items/3', 'start_ns' => 20_000_000, 'ns' => 10_000_000, 'caller' => 'sync', 'file' => 'sync.php', 'line' => 9],
                ['url' => 'https://api.test/v1/items/4', 'start_ns' => 30_000_000, 'ns' => 10_000_000, 'caller' => 'sync', 'file' => 'sync.php', 'line' => 9],
            ],
        ], \JSON_THROW_ON_ERROR));

        // --help exits 0
        [$rcHelp, $outHelp] = self::runShell([PHP_BINARY, self::binPath(), 'check', '--help']);
        $this->assertSame(0, $rcHelp);
        $this->assertStringContainsString('zendtop check pr.ztp', $outHelp);

        // Missing or unreadable profile -> exit 2 (distinct from budget failure exit 1)
        [$rcMissing, , $errMissing] = self::runShell([PHP_BINARY, self::binPath(), 'check', $this->tmpDir().'/missing.ztp', '--no-n1']);
        $this->assertSame(2, $rcMissing);
        $this->assertStringContainsString('does not exist', $errMissing);

        // 0 checks -> exit 2
        [$rc0, , $err0] = self::runShell([PHP_BINARY, self::binPath(), 'check', $profPath]);
        $this->assertSame(2, $rc0);
        $this->assertStringContainsString('at least one check', $err0);

        // Unknown flag -> exit 2 (never silent pass on typo)
        [$rcBad, , $errBad] = self::runShell([PHP_BINARY, self::binPath(), 'check', $profPath, '--no-n+1']);
        $this->assertSame(2, $rcBad);
        $this->assertStringContainsString('Unknown option: --no-n+1', $errBad);

        // Delta check with only 1 profile -> exit 2
        [$rcDelta, , $errDelta] = self::runShell([PHP_BINARY, self::binPath(), 'check', $profPath, '--max-sql-delta=0']);
        $this->assertSame(2, $rcDelta);
        $this->assertStringContainsString('require two profile files', $errDelta);

        // Two profiles without a baseline delta rule -> exit 2 (never silently skip first profile)
        [$rcTwoNoBase, , $errTwoNoBase] = self::runShell([PHP_BINARY, self::binPath(), 'check', $profPath, $profPath, '--no-n1']);
        $this->assertSame(2, $rcTwoNoBase);
        $this->assertStringContainsString('require a baseline rule', $errTwoNoBase);

        // Dropped SQL events are counted toward --max-sql (3 recorded + 1 dropped = 4 > 3)
        [$rcDropSql, $outDropSql] = self::runShell([PHP_BINARY, self::binPath(), 'check', $profPath, '--max-sql=3']);
        $this->assertSame(1, $rcDropSql);
        $this->assertStringContainsString('[FAIL] SQL queries', $outDropSql);
        $this->assertStringContainsString('4', $outDropSql);

        // HTTP loop + dropped-event warning + sanitized Markdown label
        [$rcHttp, $md] = self::runShell([
            PHP_BINARY, self::binPath(), 'check', $profPath, '--no-http-loops', '--max-http=2', '--markdown',
        ]);
        $this->assertSame(1, $rcHttp);
        $this->assertStringContainsString('Partial capture on target profile: dropped 1 SQL', $md);
        $this->assertStringContainsString('| **FAIL** | HTTP loops |', $md);
        $this->assertStringContainsString('| **FAIL** | HTTP calls |', $md);
        $this->assertStringContainsString('[HTTP LOOP] 4x', $md);
        $this->assertStringNotContainsString("\e", $md);
        $this->assertStringNotContainsString("\x07", $md);
        $this->assertStringContainsString("`GET /orders'bad |pipe`", $md);

        // Baseline HTTP loop delta and 0% growth against 0 baseline
        $zeroHttpPath = $this->tmpDir().'/zero_http.ztp';
        file_put_contents($zeroHttpPath, json_encode([
            'version' => 1,
            'meta' => ['wall_ns' => 5_000_000, 'peak_mem_bytes' => 1024 * 1024, 'total_sql' => 0, 'total_http' => 0],
            'funcs' => [],
            'nodes' => [],
            'sql' => [],
            'http' => [],
        ], \JSON_THROW_ON_ERROR));

        [$rcNewLoop, $outNewLoop] = self::runShell([
            PHP_BINARY, self::binPath(), 'check', $zeroHttpPath, $profPath,
            '--no-new-http-loops', '--max-http-delta=10%', '--max-mem-delta=500K', '--max-wall-delta=2ms',
        ]);
        $this->assertSame(1, $rcNewLoop);
        $this->assertStringContainsString('[FAIL] HTTP loops delta', $outNewLoop);
        $this->assertStringContainsString('[FAIL] HTTP calls delta', $outNewLoop);
        $this->assertStringContainsString('[FAIL] Peak memory delta', $outNewLoop);
        $this->assertStringContainsString('[FAIL] Wall time delta', $outNewLoop);

        // --no-new-n1 highlights only the newly introduced N+1 callsite even when an existing N+1 shifts lines
        $oldQ = static fn (int $line) => static fn (int $i): array => [
            'sql' => "SELECT * FROM legacy WHERE id = {$i}", 'ns' => 1000, 'caller' => 'oldFn', 'file' => 'old.php', 'line' => $line,
        ];
        $newQ = static fn (int $i): array => [
            'sql' => "SELECT * FROM fresh WHERE id = {$i}", 'ns' => 1000, 'caller' => 'newFn', 'file' => 'new.php', 'line' => 12,
        ];
        $baseN1 = $this->tmpDir().'/base_n1.ztp';
        $prN1 = $this->tmpDir().'/pr_n1.ztp';
        $prDupFileN1 = $this->tmpDir().'/pr_dup_n1.ztp';
        $legacyRows = array_map($oldQ(5), range(1, 5));
        $shiftedLegacyRows = array_map($oldQ(9), range(1, 5));
        $secondSameFileRows = array_map($oldQ(40), range(1, 5));
        $freshRows = array_map($newQ, range(1, 5));
        file_put_contents($baseN1, json_encode(['version' => 1, 'meta' => ['wall_ns' => 1000, 'total_sql' => 5], 'sql' => $legacyRows], \JSON_THROW_ON_ERROR));
        file_put_contents($prN1, json_encode(['version' => 1, 'meta' => ['wall_ns' => 1000, 'total_sql' => 10], 'sql' => [...$shiftedLegacyRows, ...$freshRows]], \JSON_THROW_ON_ERROR));
        file_put_contents($prDupFileN1, json_encode(['version' => 1, 'meta' => ['wall_ns' => 1000, 'total_sql' => 10], 'sql' => [...$legacyRows, ...$secondSameFileRows]], \JSON_THROW_ON_ERROR));

        [$rcOnlyNew, $outOnlyNew] = self::runShell([
            PHP_BINARY, self::binPath(), 'check', $baseN1, $prN1, '--no-new-n1',
        ]);
        $this->assertSame(1, $rcOnlyNew);
        $this->assertStringContainsString('new.php:12', $outOnlyNew);
        $this->assertStringNotContainsString('old.php:9', $outOnlyNew);

        [$rcDupFile, $outDupFile] = self::runShell([
            PHP_BINARY, self::binPath(), 'check', $baseN1, $prDupFileN1, '--no-new-n1',
        ]);
        $this->assertSame(1, $rcDupFile);
        $this->assertStringContainsString('old.php:40', $outDupFile);
        $this->assertStringNotContainsString('old.php:5', $outDupFile);

        // Dropped SQL events also count in baseline --max-sql-delta
        $droppedTarget = $this->tmpDir().'/dropped_target.ztp';
        file_put_contents($droppedTarget, json_encode([
            'version' => 1,
            'meta' => ['wall_ns' => 1000, 'total_sql' => 5, 'sql_dropped' => 2],
            'sql' => $legacyRows,
        ], \JSON_THROW_ON_ERROR));
        [$rcDropDelta, $outDropDelta] = self::runShell([
            PHP_BINARY, self::binPath(), 'check', $baseN1, $droppedTarget, '--max-sql-delta=0',
        ]);
        $this->assertSame(1, $rcDropDelta);
        $this->assertStringContainsString('5 -> 7 (+2)', $outDropDelta);

        // Empty profile with no meta must exit 2 rather than passing budgets
        $emptyProfile = $this->tmpDir().'/empty.ztp';
        file_put_contents($emptyProfile, '{"version":1}');
        [$rcEmpty, , $errEmpty] = self::runShell([
            PHP_BINARY, self::binPath(), 'check', $emptyProfile, '--max-mem=1B', '--no-n1',
        ]);
        $this->assertSame(2, $rcEmpty);
        $this->assertStringContainsString('Empty target profile', $errEmpty);

        // Replaced N+1 (1 -> 1 count, different query/location) must fail --no-new-n1
        $replacedN1 = $this->tmpDir().'/replaced_n1.ztp';
        file_put_contents($replacedN1, json_encode([
            'version' => 1,
            'meta' => ['wall_ns' => 1000, 'total_sql' => 5],
            'sql' => $freshRows,
        ], \JSON_THROW_ON_ERROR));
        [$rcReplaced, $outReplaced] = self::runShell([
            PHP_BINARY, self::binPath(), 'check', $baseN1, $replacedN1, '--no-new-n1',
        ]);
        $this->assertSame(1, $rcReplaced, $outReplaced);
        $this->assertStringContainsString('new.php:12', $outReplaced);

        // Rounded wall/memory failures show exact excess instead of "200.00ms (limit <= 200.00ms)"
        $tightProfile = $this->tmpDir().'/tight.ztp';
        file_put_contents($tightProfile, json_encode([
            'version' => 1,
            'meta' => ['wall_ns' => 200_004_000, 'peak_mem_bytes' => 1_048_704, 'total_sql' => 0, 'total_http' => 0],
        ], \JSON_THROW_ON_ERROR));
        [$rcTight, $outTight] = self::runShell([
            PHP_BINARY, self::binPath(), 'check', $tightProfile, '--max-wall=200ms', '--max-mem=1M',
        ]);
        $this->assertSame(1, $rcTight, $outTight);
        $this->assertStringContainsString('200.00ms (+4.0us)', $outTight);
        $this->assertStringContainsString('1.00 MB (+128 B)', $outTight);
    }

    public function testOnlyAProcessWithEnoughCallsAndVaryingValuesCountsAsAnN1(): void
    {
        $same = array_fill(0, 5, ['sql' => 'SELECT 1', 'process' => 0]);
        $varying = array_map(static fn (int $i) => ['sql' => "SELECT {$i}", 'process' => 1], range(2, 6));
        $short = $this->capture('short', [...$same, ...array_slice($varying, 0, 4)], [], ['processes' => 2]);
        $full = $this->capture('full', [...$same, ...$varying], [], ['processes' => 2]);
        $check = [PHP_BINARY, self::binPath(), 'check', '--no-n1'];
        [$code, $text] = self::runShell([...$check, $short]);
        $this->assertSame(0, $code, $text);
        [$code, $text] = self::runShell([...$check, $full]);
        $this->assertSame(1, $code, $text);
        $this->assertStringContainsString('[N+1]', $text);
    }

    public function testLegacyMergedLoopsWithoutProcessIdsAreInconclusive(): void
    {
        $file = $this->capture('legacy',
            array_fill(0, 5, ['sql' => 'SELECT ?']),
            array_fill(0, 3, ['url' => 'https://example.test/']),
            ['processes' => 5],
        );
        [$code, $text] = self::runShell([PHP_BINARY, self::binPath(), 'check', $file, '--no-n1', '--no-http-loops', '--max-sql=5']);
        $this->assertSame(1, $code, $text);
        $this->assertSame(2, substr_count($text, 'incomplete'));
        $this->assertStringContainsString('[PASS] SQL queries', $text);
        $this->assertStringNotContainsString('Offending callsites', $text);
    }

    public function testRoundedPercentFailureIncludesExcess(): void
    {
        $before = $this->capture('base', [], [], ['wall_ns' => 200_000_000]);
        $after = $this->capture('after', [], [], ['wall_ns' => 210_000_001]);
        [$code, $out] = self::runShell([PHP_BINARY, self::binPath(), 'check', $before, $after, '--max-wall-delta=5%']);
        $this->assertSame(1, $code, $out);
        $this->assertStringContainsString('+5.0%, +1ns over', $out);
    }

    public function testMergedMultiProcessProfilesDoNotTriggerFalseLoops(): void
    {
        $files = [];
        for ($i = 1; $i <= 5; $i++) {
            $path = $this->tmpDir()."/proc_{$i}.ztp";
            file_put_contents($path, json_encode([
                'version' => 1,
                'meta' => ['wall_ns' => 1_000_000, 'total_sql' => 1, 'total_http' => 1],
                'funcs' => [['id' => 0, 'name' => 'worker', 'file' => 'worker.php', 'line' => 10]],
                'nodes' => [['id' => 0, 'fn' => 0, 'p' => -1, 'calls' => 1, 'incl' => 1_000_000, 'self' => 1_000_000]],
                'sql' => [['sql' => "SELECT * FROM jobs WHERE id = {$i}", 'ns' => 500_000, 'caller' => 'worker', 'file' => 'worker.php', 'line' => 12, 'node' => 0]],
                'http' => [['url' => "https://api.example/jobs/{$i}", 'start_ns' => 0, 'ns' => 500_000, 'caller' => 'worker', 'file' => 'worker.php', 'line' => 13, 'node' => 0]],
            ], \JSON_THROW_ON_ERROR));
            $files[] = $path;
        }

        $merged = $this->tmpDir().'/merged_procs.ztp';
        \ZendTop\Profile\ProfileLoader::mergeFilesToFile($files, $merged);

        [$rc, $out] = self::runShell([
            PHP_BINARY, self::binPath(), 'check', $merged, '--no-n1', '--no-http-loops',
        ]);
        $this->assertSame(0, $rc, $out);
        $this->assertStringContainsString('[PASS] SQL N+1', $out);
        $this->assertStringContainsString('[PASS] HTTP loops', $out);
    }

    public function testMixedSampleOnlyChildFailsIoChecksAndSuppressesFakeDiffDrops(): void
    {
        $script = $this->tmpDir().'/mixed_child.php';
        file_put_contents($script, <<<'PHP'
<?php
if ($argc > 1) {
    $cmd = [PHP_BINARY, '-d', "zendtop.sample_only=$argv[1]", __FILE__];
    exit(proc_close(proc_open($cmd, [STDIN, STDOUT, STDERR], $pipes)));
}
usleep(15000);
$db = new PDO('sqlite::memory:');
$db->exec('CREATE TABLE orders(id INTEGER PRIMARY KEY)');
for ($i = 1; $i <= 20; ++$i) {
    $db->exec("INSERT INTO orders VALUES ($i)");
}
echo $db->query('SELECT COUNT(*) FROM orders')->fetchColumn(), " rows\n";
PHP);

        $tracedPath = $this->tmpDir().'/traced.ztp';
        $mixedPath = $this->tmpDir().'/mixed.ztp';
        [$rc1, , $err1] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $tracedPath, '--', PHP_BINARY, $script, '0']);
        [$rc2, $sum2, $err2] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $mixedPath, '--', PHP_BINARY, $script, '1']);
        $this->assertSame(0, $rc1, $err1);
        $this->assertSame(0, $rc2, $err2);
        $this->assertStringContainsString('sample-only', $sum2);

        $traced = \ZendTop\Profile\ProfileLoader::loadFile($tracedPath);
        $mixed = \ZendTop\Profile\ProfileLoader::loadFile($mixedPath);
        $this->assertFalse($traced->hasUntracedProcesses());
        $this->assertFalse($mixed->sampleOnly);
        $this->assertTrue($mixed->partialSampleOnly);
        $this->assertTrue($mixed->hasUntracedProcesses());

        // Re-merging an already-mixed profile must preserve partialSampleOnly.
        $remergedPath = $this->tmpDir().'/remerged.ztp';
        $this->assertSame(4, \ZendTop\Profile\ProfileLoader::mergeFilesToFile([$tracedPath, $mixedPath], $remergedPath));
        $remerged = \ZendTop\Profile\ProfileLoader::loadFile($remergedPath);
        $this->assertFalse($remerged->sampleOnly);
        $this->assertTrue($remerged->partialSampleOnly);

        // Mixed capture must fail SQL/N+1/full-scan/delta checks as incomplete, while wall-time-only check passes.
        [$chkRc, $chkOut] = self::runShell([
            PHP_BINARY, self::binPath(), 'check', $mixedPath, '--max-sql=0', '--no-n1', '--no-full-scans',
        ]);
        $this->assertSame(1, $chkRc, $chkOut);
        $this->assertSame(3, substr_count($chkOut, 'incomplete'));

        [$wallRc, $wallOut] = self::runShell([
            PHP_BINARY, self::binPath(), 'check', $mixedPath, '--max-wall=10s',
        ]);
        $this->assertSame(0, $wallRc, $wallOut);

        [$deltaRc, $deltaOut] = self::runShell([
            PHP_BINARY, self::binPath(), 'check', $tracedPath, $mixedPath, '--max-sql-delta=0', '--no-new-n1',
        ]);
        $this->assertSame(1, $deltaRc, $deltaOut);
        $this->assertSame(2, substr_count($deltaOut, 'incomplete'));

        // Diff must warn and never report fake SQL write disappearance.
        [$diffRc, $diffMd, $diffErr] = self::runShell([
            PHP_BINARY, self::binPath(), 'diff', $tracedPath, $mixedPath, '--markdown',
        ]);
        $this->assertSame(0, $diffRc, $diffErr);
        $this->assertStringContainsString('sample-only processes', $diffMd);
        $this->assertStringNotContainsString('INSERT orders', $diffMd);
        $this->assertStringContainsString('| SQL Queries | 22 | 0 | n/a |', $diffMd);

        // ScalingAnalyzer must also mark mixed captures incomplete.
        $scale = \ZendTop\Profile\ScalingAnalyzer::analyze([
            ['n' => 10, 'profile' => $traced],
            ['n' => 50, 'profile' => $mixed],
        ]);
        $this->assertSame(\ZendTop\Profile\ScalingAnalyzer::ORDER_INCOMPLETE, $scale['totals']['sql']['order']);
        $this->assertSame(\ZendTop\Profile\ScalingAnalyzer::ORDER_INCOMPLETE, $scale['totals']['calls']['order']);
    }

    public function testFullScanIncompleteReportsExactCauseAndFirstQuery(): void
    {
        // 1. No plans captured at all
        $noPlans = $this->capture('no_plans', [
            ['driver' => 'pgsql', 'sql' => 'SELECT * FROM invoices WHERE tenant_id = 1', 'file' => '/app/Billing.php', 'line' => 42],
        ]);
        [$rc1, $out1] = self::runShell([PHP_BINARY, self::binPath(), 'check', $noPlans, '--no-full-scans']);
        $this->assertSame(1, $rc1, $out1);
        $this->assertSame(1, substr_count($out1, 'incomplete'));
        $this->assertStringContainsString('no EXPLAIN plans captured', $out1);
        $this->assertStringContainsString('Billing.php:42', $out1);
        $this->assertStringContainsString('SELECT * FROM invoices WHERE tenant_id = ?', $out1);

        // 2. 32-plan capture cap reached
        $plans32 = array_fill(0, 32, ['driver' => 'sqlite', 'steps' => [['detail' => 'SEARCH t USING INTEGER PRIMARY KEY (rowid=?)']]]);
        $capped = $this->capture('capped_plans', [
            ['driver' => 'sqlite', 'sql' => 'SELECT * FROM t WHERE id = 1', 'plan' => 0, 'file' => '/app/Repo.php', 'line' => 10],
            ['driver' => 'sqlite', 'sql' => 'SELECT * FROM overflow_tbl WHERE code = \'x\'', 'file' => '/app/Repo.php', 'line' => 88],
        ], plans: $plans32);
        [$rc2, $out2] = self::runShell([PHP_BINARY, self::binPath(), 'check', $capped, '--no-full-scans']);
        $this->assertSame(1, $rc2, $out2);
        $this->assertSame(1, substr_count($out2, 'incomplete'));
        $this->assertStringContainsString('32-plan capture cap reached', $out2);
        $this->assertStringContainsString('Repo.php:88', $out2);
        $this->assertStringContainsString('SELECT * FROM overflow_tbl WHERE code = ?', $out2);

        // 3. Truncated PostgreSQL plan nested deeper than 20 levels must fail closed as incomplete
        $deepNode = ['Node Type' => 'Seq Scan', 'Relation Name' => 'payments', 'Plan Rows' => 1_000_000];
        for ($i = 0; $i < 21; $i++) {
            $deepNode = ['Node Type' => 'Result', 'Plan Rows' => 1, 'Plans' => [$deepNode]];
        }
        $deepPlan = [['driver' => 'pgsql', 'json' => json_encode([['Plan' => $deepNode]], \JSON_THROW_ON_ERROR)]];
        $deepCapture = $this->capture('deep_pg', [
            ['driver' => 'pgsql', 'sql' => 'SELECT (SELECT sum(id) FROM payments WHERE id = 42)', 'plan' => 0, 'file' => '/app/Depth.php', 'line' => 8],
        ], plans: $deepPlan);
        [$rc3, $out3] = self::runShell([PHP_BINARY, self::binPath(), 'check', $deepCapture, '--no-full-scans']);
        $this->assertSame(1, $rc3, $out3);
        $this->assertSame(1, substr_count($out3, 'incomplete'));
        $this->assertStringContainsString('nested deeper than the analyzer limit', $out3);
        $this->assertStringContainsString('Depth.php:8', $out3);
        $this->assertStringContainsString('SELECT (SELECT sum(id) FROM payments WHERE id = ?)', $out3);
    }

    public function testCheckCollapsesMultilineSqlShowsExplainStepAndSupportsVerboseAndJson(): void
    {
        $multilineSql = "SELECT\n  o.id,\n  o.customer_id,\n  o.reference_code,\n  o.status,\n  o.currency_code,\n  o.subtotal_cents,\n  o.tax_cents,\n  o.total_cents\nFROM orders o\nWHERE LOWER(o.email) = 'alice@example.com'\nORDER BY o.created_at DESC";
        $pgPlan = json_encode([[
            'Plan' => [
                'Node Type' => 'Sort',
                'Sort Key' => ['o.created_at DESC'],
                'Plan Rows' => 1240,
                'Total Cost' => 310.5,
                'Plans' => [[
                    'Node Type' => 'Seq Scan',
                    'Relation Name' => 'orders',
                    'Alias' => 'o',
                    'Plan Rows' => 1240,
                    'Filter' => '(lower(email) = ?)',
                ]],
            ],
        ]], \JSON_THROW_ON_ERROR);

        $file = $this->capture('multiline_scan', [
            ['driver' => 'pgsql', 'sql' => $multilineSql, 'plan' => 0, 'file' => '/app/OrderRepo.php', 'line' => 112],
        ], plans: [['driver' => 'pgsql', 'json' => $pgPlan]]);

        // Default text output collapses newlines, keeps >80 chars, and includes the offending EXPLAIN step.
        [$rc, $out] = self::runShell([PHP_BINARY, self::binPath(), 'check', $file, '--no-full-scans']);
        $this->assertSame(1, $rc, $out);
        $this->assertStringContainsString('FROM orders o WHERE LOWER(o.email) = ?', $out);
        $this->assertStringContainsString('Plan: Seq Scan on orders o (est. 1,240 rows), Filter: (lower(email) = ?)', $out);

        // --verbose prints the full normalized SQL without truncation.
        [$rcV, $outV] = self::runShell([PHP_BINARY, self::binPath(), 'check', $file, '--no-full-scans', '--verbose']);
        $this->assertSame(1, $rcV, $outV);
        $this->assertStringContainsString('ORDER BY o.created_at DESC', $outV);

        // --markdown renders both offender line and Plan sub-bullet cleanly.
        [$rcMd, $outMd] = self::runShell([PHP_BINARY, self::binPath(), 'check', $file, '--no-full-scans', '--markdown']);
        $this->assertSame(1, $rcMd, $outMd);
        $this->assertStringContainsString('  - `Plan: Seq Scan on orders o (est. 1,240 rows), Filter: (lower(email) = ?)`', $outMd);

        // --json outputs structured check results with exact exit code 1.
        [$rcJson, $outJson] = self::runShell([PHP_BINARY, self::binPath(), 'check', $file, '--no-full-scans', '--json']);
        $this->assertSame(1, $rcJson, $outJson);
        $parsed = json_decode($outJson, true, 512, \JSON_THROW_ON_ERROR);
        $this->assertFalse($parsed['passed']);
        $this->assertSame('SQL full scans', $parsed['checks'][0]['name']);
        $this->assertCount(1, $parsed['offenders']);
        $this->assertStringContainsString('Plan: Seq Scan on orders o', $parsed['offenders'][0]);
    }

    public function testExcludeFileAndOnlyUnderFilterHarnessEventsAcrossChecksAndConfig(): void
    {
        $plans = [
            ['driver' => 'sqlite', 'steps' => [['detail' => 'SEARCH orders USING INTEGER PRIMARY KEY (rowid=?)']]],
            ['driver' => 'sqlite', 'steps' => [['detail' => 'SCAN users']]],
        ];

        $harnessFile = '/proj/scripts/hit_route.php';
        $controllerFile = '/proj/app/Http/Controllers/OrderController.php';
        $vendorAppFile = '/proj/vendor/pkg/app/Helper.php';

        $sql = [
            // Setup queries from harness: full scan + unplanned read + N+1 loop.
            ['driver' => 'sqlite', 'sql' => 'SELECT * FROM users WHERE email = \'a@b.test\'', 'plan' => 1, 'file' => $harnessFile, 'line' => 36, 'caller' => '{main:hit_route.php}'],
            ['driver' => 'sqlite', 'sql' => 'SELECT * FROM sessions WHERE token = \'abc\'', 'file' => $harnessFile, 'line' => 37, 'caller' => '{main:hit_route.php}'],
        ];
        for ($i = 1; $i <= 5; $i++) {
            $sql[] = ['driver' => 'sqlite', 'sql' => "SELECT * FROM seed_items WHERE id = {$i}", 'plan' => 0, 'file' => $harnessFile, 'line' => 40, 'caller' => '{main:hit_route.php}'];
        }
        // Real route queries: 2 clean indexed reads.
        $sql[] = ['driver' => 'sqlite', 'sql' => 'SELECT * FROM orders WHERE id = 1', 'plan' => 0, 'file' => $controllerFile, 'line' => 24, 'caller' => 'OrderController::index'];
        $sql[] = ['driver' => 'sqlite', 'sql' => 'SELECT * FROM orders WHERE id = 2', 'plan' => 0, 'file' => $controllerFile, 'line' => 25, 'caller' => 'OrderController::index'];
        // Vendor path containing "/app/" must NOT be included by relative --only-under=app.
        $sql[] = ['driver' => 'sqlite', 'sql' => 'SELECT * FROM users WHERE name = \'v\'', 'plan' => 1, 'file' => $vendorAppFile, 'line' => 10, 'caller' => 'Pkg::boot'];

        $http = [
            ['url' => 'https://auth.internal/login', 'ns' => 5_000_000, 'file' => $harnessFile, 'line' => 38, 'caller' => '{main:hit_route.php}'],
            ['url' => 'https://auth.internal/login', 'ns' => 5_000_000, 'file' => $harnessFile, 'line' => 38, 'caller' => '{main:hit_route.php}'],
            ['url' => 'https://auth.internal/login', 'ns' => 5_000_000, 'file' => $harnessFile, 'line' => 38, 'caller' => '{main:hit_route.php}'],
            ['url' => 'https://api.stripe.com/v1/charges', 'ns' => 5_000_000, 'file' => $controllerFile, 'line' => 30, 'caller' => 'OrderController::index'],
        ];

        $pr = $this->capture('harness_pr', $sql, $http, plans: $plans);

        // Without filters: fails budgets, N+1, HTTP loops, and full scans.
        [$rawRc] = self::runShell([
            PHP_BINARY, self::binPath(), 'check', $pr,
            '--no-n1', '--no-full-scans', '--no-http-loops', '--max-sql=2', '--max-http=1',
        ]);
        $this->assertSame(1, $rawRc);

        // Excluding harness + vendor passes all checks cleanly and records filter note.
        [$exRc, $exOut] = self::runShell([
            PHP_BINARY, self::binPath(), 'check', $pr,
            '--no-n1', '--no-full-scans', '--no-http-loops', '--max-sql=2', '--max-http=1',
            '--exclude-file=hit_route.php',
            '--exclude-file=**/vendor/**',
        ]);
        $this->assertSame(0, $exRc, $exOut);
        $this->assertStringContainsString('zendtop check [PASS]', $exOut);
        $this->assertStringContainsString('File filter excluded 8 SQL and 3 HTTP events on target profile.', $exOut);

        // --only-under=app keeps only controller events and excludes both harness and vendor/pkg/app.
        [$onlyRc, $onlyOut] = self::runShell([
            PHP_BINARY, self::binPath(), 'check', $pr,
            '--no-n1', '--no-full-scans', '--no-http-loops', '--max-sql=2', '--max-http=1',
            '--only-under=app',
        ]);
        $this->assertSame(0, $onlyRc, $onlyOut);
        $this->assertStringContainsString('zendtop check [PASS]', $onlyOut);

        // Baseline delta applies the same filter to both profiles.
        $base = $this->capture('harness_base', [
            ['driver' => 'sqlite', 'sql' => 'SELECT * FROM orders WHERE id = 1', 'plan' => 0, 'file' => $controllerFile, 'line' => 24, 'caller' => 'OrderController::index'],
            ['driver' => 'sqlite', 'sql' => 'SELECT * FROM orders WHERE id = 2', 'plan' => 0, 'file' => $controllerFile, 'line' => 25, 'caller' => 'OrderController::index'],
        ], [
            ['url' => 'https://api.stripe.com/v1/charges', 'ns' => 5_000_000, 'file' => $controllerFile, 'line' => 30, 'caller' => 'OrderController::index'],
        ], plans: $plans);

        [$deltaRc, $deltaOut] = self::runShell([
            PHP_BINARY, self::binPath(), 'check', $base, $pr,
            '--no-new-n1', '--no-new-http-loops', '--max-sql-delta=0', '--max-http-delta=0',
            '--only-under=app',
        ]);
        $this->assertSame(0, $deltaRc, $deltaOut);

        // Fail closed when SQL events were dropped even with a file filter active.
        $dropped = $this->capture('harness_dropped', [
            ['driver' => 'sqlite', 'sql' => 'SELECT * FROM orders WHERE id = 1', 'plan' => 0, 'file' => $controllerFile, 'line' => 24],
        ], [], ['total_sql' => 1, 'sql_dropped' => 2], $plans);
        [$dropRc, $dropOut] = self::runShell([
            PHP_BINARY, self::binPath(), 'check', $dropped, '--max-sql=5', '--only-under=app',
        ]);
        $this->assertSame(1, $dropRc, $dropOut);
        $this->assertStringContainsString('incomplete', $dropOut);

        // zendtop.json supports exclude_files and only_under, and CLI filter works with zendtop.json budgets.
        $cfgDir = $this->tmpDir().'/filter-cfg';
        mkdir($cfgDir, 0777, true);
        file_put_contents($cfgDir.'/zendtop.json', json_encode([
            'check' => [
                'no_n1' => true,
                'no_full_scans' => true,
                'max_sql' => 2,
                'exclude_files' => ['scripts/hit_*.php', '**/vendor/**'],
            ],
        ], \JSON_THROW_ON_ERROR));

        [$cfgRc, $cfgOut] = self::runShell([PHP_BINARY, self::binPath(), 'check', $pr], cwd: $cfgDir);
        $this->assertSame(0, $cfgRc, $cfgOut);

        // Local directory --only-under resolves real paths and excludes local vendor/pkg/app.
        $localProj = $this->tmpDir().'/local-proj';
        mkdir($localProj.'/app/Http', 0777, true);
        mkdir($localProj.'/vendor/pkg/app', 0777, true);
        file_put_contents($localProj.'/app/Http/Ctrl.php', '<?php');
        file_put_contents($localProj.'/vendor/pkg/app/Helper.php', '<?php');
        $this->assertTrue(ProfileChecker::matchesFileFilter($localProj.'/app/Http/Ctrl.php', [], ['app'], $localProj));
        $this->assertFalse(ProfileChecker::matchesFileFilter($localProj.'/vendor/pkg/app/Helper.php', [], ['app'], $localProj));
        $this->assertFalse(ProfileChecker::matchesFileFilter('', [], ['app'], $localProj));
        $this->assertTrue(ProfileChecker::matchesFileFilter('/proj/app/Order.php', ['hit_route.php'], [], $localProj));
        $this->assertFalse(ProfileChecker::matchesFileFilter('/proj/scripts/hit_route.php', ['*hit_*'], [], $localProj));

        // Invalid empty filter flag exits 2.
        [$badRc] = self::runShell([PHP_BINARY, self::binPath(), 'check', $pr, '--max-sql=5', '--exclude-file=']);
        $this->assertSame(2, $badRc);

        // Filter-only zendtop.json without any budget rule exits 2.
        $badCfgDir = $this->tmpDir().'/filter-only-cfg';
        mkdir($badCfgDir, 0777, true);
        file_put_contents($badCfgDir.'/zendtop.json', json_encode([
            'check' => ['only_under' => 'app'],
        ], \JSON_THROW_ON_ERROR));
        [$badCfgRc, , $badCfgErr] = self::runShell([PHP_BINARY, self::binPath(), 'check', $pr], cwd: $badCfgDir);
        $this->assertSame(2, $badCfgRc);
        $this->assertStringContainsString('at least one budget rule', $badCfgErr);
    }

    public function testOnlyUnderMatchesForeignCheckoutsEvenWhenLocalFolderExists(): void
    {
        $root = $this->tmpDir().'/ci-checkouts';
        mkdir($root.'/base/app', 0777, true);
        mkdir($root.'/branch/app', 0777, true);
        mkdir($root.'/ci/app', 0777, true);

        file_put_contents($root.'/base/app/orders.php', '<?php $db = new PDO("sqlite::memory:"); $db->query("SELECT 1");');
        file_put_contents($root.'/branch/app/orders.php', '<?php $db = new PDO("sqlite::memory:"); $db->query("SELECT 1"); $db->query("SELECT 2");');

        $before = $root.'/before.ztp';
        $after = $root.'/after.ztp';
        [$r1, , $e1] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $before, '--', PHP_BINARY, 'app/orders.php'], cwd: $root.'/base');
        [$r2, , $e2] = self::runShell([PHP_BINARY, self::binPath(), 'run', '--summary', '-o', $after, '--', PHP_BINARY, 'app/orders.php'], cwd: $root.'/branch');
        $this->assertSame(0, $r1, $e1);
        $this->assertSame(0, $r2, $e2);

        // From a fresh directory that happens to contain an app/ folder.
        [$rcCi, $outCi] = self::runShell([
            PHP_BINARY, self::binPath(), 'check', $before, $after, '--max-sql-delta=0', '--only-under=app',
        ], cwd: $root.'/ci');
        $this->assertSame(1, $rcCi, $outCi);
        $this->assertStringContainsString('1 -> 2 (+1)', $outCi);

        // From the base checkout itself (where base files are inside cwd, branch files are outside cwd).
        [$rcBase, $outBase] = self::runShell([
            PHP_BINARY, self::binPath(), 'check', $before, $after, '--max-sql-delta=0', '--only-under=app',
        ], cwd: $root.'/base');
        $this->assertSame(1, $rcBase, $outBase);
        $this->assertStringContainsString('1 -> 2 (+1)', $outBase);

        // Foreign vendor paths containing /app/ must still stay excluded.
        $this->assertFalse(ProfileChecker::matchesFileFilter($root.'/branch/vendor/pkg/app/Helper.php', [], ['app'], $root.'/ci'));
        // Local files inside cwd but outside cwd/app must still stay excluded.
        $this->assertFalse(ProfileChecker::matchesFileFilter($root.'/ci/other/app/Fake.php', [], ['app'], $root.'/ci'));
    }

    public function testLoopIdentityDistinguishesSameBasenameAcrossDirectories(): void
    {
        $sqlSite = static fn (string $file, int $line): array => array_map(
            static fn (int $i): array => [
                'sql' => "SELECT * FROM products WHERE id = {$i}",
                'driver' => 'sqlite',
                'caller' => '{main:web.php}',
                'file' => $file,
                'line' => $line,
            ],
            range(1, 5),
        );
        $httpSite = static fn (string $file, int $line): array => array_map(
            static fn (int $i): array => [
                'url' => "http://127.0.0.1:8000/products/{$i}",
                'caller' => '{main:web.php}',
                'file' => $file,
                'line' => $line,
            ],
            range(1, 4),
        );

        // Moving a loop from orders/web.php to billing/web.php must be flagged as a new loop.
        $before = $this->capture(
            'orders_before',
            $sqlSite('/runner/a/orders/web.php', 3),
            $httpSite('/runner/a/orders/web.php', 4),
            ['script' => '/runner/a/public/index.php'],
        );
        $movedToBilling = $this->capture(
            'billing_after',
            $sqlSite('/runner/a/billing/web.php', 3),
            $httpSite('/runner/a/billing/web.php', 4),
            ['script' => '/runner/a/public/index.php'],
        );
        $sameModuleDifferentCheckout = $this->capture(
            'orders_other_checkout',
            $sqlSite('C:\\work\\orders\\web.php', 12),
            $httpSite('C:\\work\\orders\\web.php', 14),
            ['script' => 'C:\\work\\public\\index.php'],
        );

        $check = [PHP_BINARY, self::binPath(), 'check', '--no-new-n1', '--no-new-http-loops', $before];
        [$failRc, $failOut] = self::runShell([...$check, $movedToBilling]);
        $this->assertSame(1, $failRc, $failOut);
        $this->assertStringContainsString('[FAIL] SQL N+1 delta', $failOut);
        $this->assertStringContainsString('[FAIL] HTTP loops delta', $failOut);

        [$passRc, $passOut] = self::runShell([...$check, $sameModuleDifferentCheckout]);
        $this->assertSame(0, $passRc, $passOut);
    }
}
