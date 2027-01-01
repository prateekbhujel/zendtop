<?php

declare(strict_types=1);

namespace ZendTop\Tests\Profile;

use ZendTop\Profile\ProfileLoader;
use ZendTop\Tests\TestCase;

final class CrossCallsiteSqlTest extends TestCase
{
    private const READ = 'SELECT name FROM tenants WHERE id = 42';

    public function testSummaryFindsOneReadFromThreeFilesWithoutChangingTheQueryGroups(): void
    {
        $path = $this->tmpDir().'/tenant.ztp';
        $events = [];
        foreach (['BindTenant.php' => 42, 'HandleInertia.php' => 58, 'AccountsController.php' => 31] as $file => $line) {
            $events[] = ['sql' => self::READ, 'file' => '/app/'.$file, 'line' => $line, 'driver' => 'sqlite'];
        }
        file_put_contents($path, json_encode(['version' => 1, 'sql' => $events], \JSON_THROW_ON_ERROR));

        [$code, $output, $err] = self::runShell([PHP_BINARY, self::binPath(), 'view', '--summary', $path]);
        $this->assertSame(0, $code, $err);
        $this->assertStringContainsString('[XDUP] 3x across 3 callsites', $output);
        $this->assertStringContainsString('BindTenant.php:42, HandleInertia.php:58, AccountsController.php:31', $output);
        $this->assertStringNotContainsString('id = 42', $output);
        $this->assertStringNotContainsString('/app/', $output);

        $profile = ProfileLoader::loadFile($path);
        $this->assertCount(3, $profile->sqlGroups());
        $this->assertSame(0, $profile->nPlusOneCount());
        $this->assertSame('XDUP', $profile->diagnostics(false)[0]->badge);

        [$code, $output, $err] = self::runShell([PHP_BINARY, self::binPath(), 'view', '--tab=sql', $path]);
        $this->assertSame(0, $code, $err);
        $this->assertStringContainsString('[XDUP] 3x across 3 callsites', $output);
    }

    public function testInterveningWritesDoNotPromptCachingAndLabelsStaySafe(): void
    {
        $read = "SELECT\nid FROM tenants WHERE name = 'private-name' /* \e[91mnote */";
        $matches = self::duplicates([
            ['sql' => $read, 'file' => "C:\\app\\\e[91mTenant.php", 'line' => 7],
            ['sql' => 'UPDATE tenants SET active = 1', 'file' => 'Save.php', 'line' => 10],
            ['sql' => $read, 'file' => "/app/Other\nTenant.php", 'line' => 15],
        ]);
        $this->assertCount(1, $matches);
        $this->assertSame('Tenant.php:7, Other Tenant.php:15', $matches[0]->advice);
        $this->assertSame('SELECT id FROM tenants WHERE name = ?', $matches[0]->sqlQuery);
        $this->assertSame('2x across 2 callsites', $matches[0]->summary);
    }

    public function testOnlyComparableReadsAtDistinctLocationsMatch(): void
    {
        $a = ['file' => 'orders.php', 'line' => 4, 'sql' => self::READ, 'driver' => 'sqlite'];
        $b = ['line' => 7] + $a;
        $this->assertCount(1, self::duplicates([$a, $b]));
        $this->assertCount(0, self::duplicates([$a, $a]));
        $this->assertCount(0, self::duplicates([$a, ['driver' => 'mysql'] + $b]));
        $this->assertCount(0, self::duplicates([$a, ['process' => 1] + $b]));
        $this->assertCount(0, self::duplicates([$a, $b], ['processes' => 2]));
        $this->assertCount(0, self::duplicates([$a, ['async' => true] + $b]));
        $this->assertCount(0, self::duplicates([$a, ['file' => ''] + $b]));
        $this->assertCount(0, self::duplicates([$a, ['line' => 0] + $b]));
        $this->assertCount(0, self::duplicates([$a, $b], ['sql_redacted' => true]));
        $this->assertCount(0, self::duplicates([$a, ['sql' => 'SELECT name FROM tenants WHERE id = 43'] + $b]));
        foreach (['DELETE FROM tenants', 'SELECT * FROM tenants FOR UPDATE', 'SELECT * FROM tenants WHERE id = ?', 'SELECT * FROM tenants WHERE id = :id', 'SELECT * FROM tenants ... [truncated]'] as $sql) {
            $this->assertCount(0, self::duplicates([['sql' => $sql] + $a, ['sql' => $sql] + $b]), $sql);
        }
    }

    public function testSummaryBoundsRepeatedReadsAndListsDistinctSitesOnce(): void
    {
        $events = [];
        for ($n = 1; $n <= 6; ++$n) {
            foreach ([1, 1, 2, 3, 4, 5] as $line) {
                $events[] = ['file' => 'orders.php', 'line' => $line, 'sql' => 'SELECT id FROM tenant_'.$n];
            }
        }
        $duplicates = self::duplicates($events);
        $this->assertCount(3, $duplicates);
        $this->assertSame('6x across 5 callsites', $duplicates[0]->summary);
        $this->assertStringContainsString('orders.php:1, orders.php:2, orders.php:3, +2 more', $duplicates[0]->advice);
    }

    public function testDistinctConnectionsDoNotMatchCrossCallsiteReadsAndCountMatches(): void
    {
        $a = ['file' => 'orders.php', 'line' => 4, 'sql' => self::READ, 'driver' => 'sqlite', 'conn' => 1];
        $bSameConn = ['line' => 7, 'conn' => 1] + $a;
        $bOtherConn = ['line' => 7, 'conn' => 2] + $a;

        $this->assertCount(0, self::duplicates([$a, $bOtherConn]));
        $this->assertCount(1, self::duplicates([$a, $bSameConn]));

        $prof = ProfileLoader::fromJson(json_encode(['version' => 1, 'sql' => [$a, $bSameConn]], \JSON_THROW_ON_ERROR));
        $this->assertSame(1, $prof->crossCallsiteSqlDuplicateCount());

        // Leading UTF-8 BOM reads must still be recognized as pure cacheable SELECTs.
        $bomA = ['sql' => "\xEF\xBB\xBF".self::READ] + $a;
        $bomB = ['sql' => "\xEF\xBB\xBF".self::READ] + $bSameConn;
        $this->assertCount(1, self::duplicates([$bomA, $bomB]));
    }

    /** @return list<\ZendTop\Profile\Diagnostic> */
    private static function duplicates(array $events, array $meta = []): array
    {
        $profile = ProfileLoader::fromJson(json_encode(['version' => 1, 'meta' => $meta, 'sql' => $events], \JSON_THROW_ON_ERROR));

        return array_values(array_filter($profile->diagnostics(), static fn ($d) => 'XDUP' === $d->badge));
    }
}
