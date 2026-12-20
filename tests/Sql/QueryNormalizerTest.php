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

    public function testDistinguishesIdenticalLiteralQueriesFromPreparedAndVaryingLoops(): void
    {
        $events = [];
        for ($i = 1; $i <= 6; $i++) {
            $events[] = new SqlEvent("SELECT * FROM wp_options WHERE option_name = 'siteurl'", 5_000, 0, 'getOption', '/opt.php', 10);
            $events[] = new SqlEvent('SELECT * FROM order_items WHERE order_id = ?', 5_000, 0, 'findItems', '/repo.php', 20);
            $events[] = new SqlEvent("SELECT * FROM users WHERE id = {$i}", 5_000, 0, 'findUser', '/user.php', 30);
        }

        $byCaller = [];
        foreach (QueryNormalizer::analyze($events) as $g) {
            $byCaller[$g->caller] = $g;
        }

        $this->assertTrue($byCaller['getOption']->identicalRaw);
        $this->assertFalse($byCaller['findItems']->identicalRaw);
        $this->assertFalse($byCaller['findUser']->identicalRaw);
    }

    public function testIgnoresTransactionTerminatorsAndModes(): void
    {
        foreach (['BEGIN IMMEDIATE TRANSACTION;', 'COMMIT;', 'ROLLBACK TRANSACTION ;', 'START TRANSACTION;'] as $sql) {
            $events = array_fill(0, 5, new SqlEvent($sql, 100, 0, 'save', 'Repo.php', 10));
            $this->assertSame(SqlGroup::SEVERITY_OK, QueryNormalizer::analyze($events)[0]->severity, $sql);
        }
        $this->assertFalse(QueryNormalizer::isControlStatement('COMMIT; SELECT ?'));
    }

    public function testRecognizesBoundParametersOutsideQuotedTextAndComments(): void
    {
        foreach (['$1::integer', '@name', '$name', ':name', '?1'] as $param) {
            $sql = 'SELECT * FROM items WHERE id = '.$param;
            $events = array_fill(0, 5, new SqlEvent($sql, 100, 0, 'find', 'Repo.php', 10));
            $this->assertFalse(QueryNormalizer::analyze($events)[0]->identicalRaw, $sql);
        }
        $this->assertSame('SELECT $1::integer', QueryNormalizer::normalize('SELECT $1::integer'));
        $this->assertFalse(QueryNormalizer::hasPlaceholders('SELECT "?", 42::int, \'$1 :test\' /* ? */ -- @a'));
        $this->assertTrue(QueryNormalizer::hasPlaceholders("SELECT -- ?\n :name"));
    }

    public function testLongValuesAndClippedStatementsStayNormalized(): void
    {
        $long = str_repeat('x', 13_000);
        $this->assertSame('SELECT ?, ?', QueryNormalizer::normalize("SELECT '$long', 1"));
        $this->assertSame('SELECT ?', QueryNormalizer::normalize("SELECT '$long"));
        $this->assertSame("SELECT ?", QueryNormalizer::normalize("SELECT 'it''s a test'"));
        $this->assertTrue(QueryNormalizer::hasPlaceholders("SELECT '$long', :id"));
    }

    public function testCommentsDoNotTurnTransactionControlsIntoDuplicates(): void
    {
        foreach (['/* db */ BEGIN;', 'COMMIT; -- saved', "/* one\n two */ ROLLBACK;"] as $sql) {
            $events = array_fill(0, 6, new SqlEvent($sql, 100, 0, 'save', 'db.php', 15));
            $this->assertSame(SqlGroup::SEVERITY_OK, QueryNormalizer::analyze($events)[0]->severity);
        }
        $this->assertSame('SELECT ? FROM t', QueryNormalizer::normalize("SELECT '--' /* note */ FROM t"));
    }

    public function testPreservesWhitespaceWithinLiteralValues(): void
    {
        $events = [
            new SqlEvent("SELECT 'New York'", 100, 0, 'find', 'Repo.php', 10),
            new SqlEvent("SELECT   'New York'", 100, 0, 'find', 'Repo.php', 10),
        ];
        $this->assertTrue(QueryNormalizer::analyze($events)[0]->identicalRaw);
        $events[] = new SqlEvent("SELECT 'New  York'", 100, 0, 'find', 'Repo.php', 10);
        $this->assertFalse(QueryNormalizer::analyze($events)[0]->identicalRaw);
    }
}
