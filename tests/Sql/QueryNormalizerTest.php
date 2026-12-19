<?php

declare(strict_types=1);

namespace ZendTop\Tests\Sql;

use ZendTop\Profile\SqlEvent;
use ZendTop\Profile\SqlGroup;
use ZendTop\Sql\QueryNormalizer;
use ZendTop\Tests\TestCase;

final class QueryNormalizerTest extends TestCase
{
    public function testNormalizesWhitespaceLiteralsAndInLists(): void
    {
        $sql = "SELECT   * FROM users WHERE id = 42 AND email = 'a@b.com' AND status IN (1, 2, 3, 4)";
        $this->assertSame(
            'SELECT * FROM users WHERE id = ? AND email = ? AND status IN (?)',
            QueryNormalizer::normalize($sql),
        );
    }

    public function testSortsNPlusOneGroupsFirstWithExactCount(): void
    {
        $groups = QueryNormalizer::analyze([
            new SqlEvent('SELECT * FROM p WHERE id = 1', 1000, 0, 'Repo::get', 'Repo.php', 10),
            new SqlEvent('SELECT * FROM p WHERE id = 2', 1200, 0, 'Repo::get', 'Repo.php', 10),
            new SqlEvent('SELECT * FROM p WHERE id = 3', 1100, 0, 'Repo::get', 'Repo.php', 10),
            new SqlEvent('SELECT * FROM p WHERE id = 4', 1000, 0, 'Repo::get', 'Repo.php', 10),
            new SqlEvent('SELECT * FROM p WHERE id = 5', 1300, 0, 'Repo::get', 'Repo.php', 10),
            new SqlEvent('SELECT COUNT(*) FROM p', 500, 0, 'Repo::count', 'Repo.php', 20),
        ]);

        $this->assertCount(2, $groups);
        $this->assertSame(SqlGroup::SEVERITY_N_PLUS_ONE, $groups[0]->severity);
        $this->assertSame(5, $groups[0]->count);
    }

    public function testSkipsNPlusOneAndDupFlagsOnControlStatementsWhilePreservingSlow(): void
    {
        $events = [];
        for ($i = 0; $i < 15; $i++) {
            $events[] = new SqlEvent('BEGIN IMMEDIATE', 5_000, 0, '{main:wp-cron.php}', '/wp-cron.php', 10);
            $events[] = new SqlEvent('COMMIT', 10_000, 0, '{main:wp-cron.php}', '/wp-cron.php', 11);
            $events[] = new SqlEvent('PRAGMA foreign_keys = ON', 3_000, 0, '{main:wp-cron.php}', '/wp-cron.php', 12);
            $events[] = new SqlEvent("SELECT * FROM wp_postmeta WHERE post_id = {$i}", 20_000, 64, 'loadMeta', '/plugin.php', 20);
        }
        $events[] = new SqlEvent('COMMIT', 15_000_000, 0, '{main:slow.php}', '/slow.php', 5);

        $byKey = [];
        foreach (QueryNormalizer::analyze($events) as $g) {
            $byKey[$g->normalizedSql.'|'.$g->caller] = $g->severity;
        }

        $this->assertSame(SqlGroup::SEVERITY_N_PLUS_ONE, $byKey['SELECT * FROM wp_postmeta WHERE post_id = ?|loadMeta'] ?? null);
        $this->assertSame(SqlGroup::SEVERITY_OK, $byKey['BEGIN IMMEDIATE|{main:wp-cron.php}'] ?? null);
        $this->assertSame(SqlGroup::SEVERITY_OK, $byKey['COMMIT|{main:wp-cron.php}'] ?? null);
        $this->assertSame(SqlGroup::SEVERITY_OK, $byKey['PRAGMA foreign_keys = ON|{main:wp-cron.php}'] ?? null);
        $this->assertSame(SqlGroup::SEVERITY_SLOW, $byKey['COMMIT|{main:slow.php}'] ?? null);
    }
}
