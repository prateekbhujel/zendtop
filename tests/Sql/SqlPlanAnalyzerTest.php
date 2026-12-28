<?php

declare(strict_types=1);

namespace ZendTop\Tests\Sql;

use ZendTop\Profile\SqlEvent;
use ZendTop\Profile\SqlGroup;
use ZendTop\Sql\QueryNormalizer;
use ZendTop\Sql\SqlPlan;
use ZendTop\Sql\SqlPlanAnalyzer;
use ZendTop\Tests\TestCase;

final class SqlPlanAnalyzerTest extends TestCase
{
    public function testParsesSqliteCorrelatedSubqueryScanningInnerTable(): void
    {
        $plan = SqlPlanAnalyzer::parse([
            'driver' => 'sqlite',
            'steps' => [
                ['id' => 2, 'parent' => 0, 'detail' => 'SCAN orders'],
                ['id' => 5, 'parent' => 0, 'detail' => 'CORRELATED SCALAR SUBQUERY 1'],
                ['id' => 9, 'parent' => 5, 'detail' => 'SCAN order_items'],
            ],
        ]);

        $this->assertNotNull($plan);
        $this->assertSame('sqlite', $plan->driver);
        $this->assertTrue($plan->hasCorrelatedSubquery);
        $this->assertTrue($plan->hasSubqueryProblem());
        $this->assertTrue($plan->hasFullScan());
        $this->assertSame('SUBQ', $plan->primaryBadge());
        $this->assertSame(['order_items'], $plan->subqueryTables);
        $this->assertSame(['orders', 'order_items'], $plan->scannedTables);
        $this->assertStringContainsString('correlated subquery scanning order_items', $plan->headline());
        $this->assertSame([
            'SCAN orders',
            'CORRELATED SCALAR SUBQUERY 1',
            '  SCAN order_items',
        ], $plan->steps);
        $this->assertTrue($plan->isActionable('SELECT o.id, (SELECT SUM(i.qty) FROM order_items i WHERE i.order_id = o.id) FROM orders o', 1, 500_000));
    }

    public function testParsesSqliteAutoIndexAndFilesortAndIndexedCleanQuery(): void
    {
        $autoPlan = SqlPlanAnalyzer::parse([
            'driver' => 'sqlite',
            'steps' => [
                ['id' => 2, 'parent' => 0, 'detail' => 'SCAN orders'],
                ['id' => 5, 'parent' => 0, 'detail' => 'SEARCH order_items USING AUTOMATIC COVERING INDEX (order_id=?)'],
                ['id' => 9, 'parent' => 0, 'detail' => 'USE TEMP B-TREE FOR ORDER BY'],
            ],
        ]);
        $this->assertNotNull($autoPlan);
        $this->assertContains(SqlPlan::ISSUE_AUTO_INDEX, $autoPlan->issues);
        $this->assertContains(SqlPlan::ISSUE_FILESORT, $autoPlan->issues);
        $this->assertSame(['order_items(order_id=?)'], $autoPlan->autoIndexes);
        $this->assertSame('SCAN', $autoPlan->primaryBadge());
        $this->assertStringContainsString('auto-index built on order_items(order_id=?)', $autoPlan->headline());

        $cleanPlan = SqlPlanAnalyzer::parse([
            'driver' => 'sqlite',
            'steps' => [
                ['id' => 3, 'parent' => 0, 'detail' => 'SEARCH users USING INDEX idx_users_email (email=?)'],
            ],
        ]);
        $this->assertNotNull($cleanPlan);
        $this->assertFalse($cleanPlan->hasIssues());
        $this->assertSame('OK', $cleanPlan->primaryBadge());
        $this->assertSame('indexed (idx_users_email)', $cleanPlan->headline());
        $this->assertFalse($cleanPlan->isActionable('SELECT * FROM users WHERE email = ?', 10, 50_000_000));
    }

    public function testParsesMysqlCorrelatedSubqueryMaterializedSubqueryAndFullIndexScan(): void
    {
        $corrJson = json_encode([
            'query_block' => [
                'select_id' => 1,
                'cost_info' => ['query_cost' => '52.25'],
                'table' => [
                    'table_name' => 'orders',
                    'access_type' => 'ALL',
                    'rows_examined_per_scan' => 500,
                ],
                'select_list_subqueries' => [[
                    'dependent' => true,
                    'cacheable' => false,
                    'query_block' => [
                        'select_id' => 2,
                        'table' => [
                            'table_name' => 'order_items',
                            'access_type' => 'ALL',
                            'rows_examined_per_scan' => 2000,
                            'attached_condition' => '(`order_items`.`order_id` = `orders`.`id`)',
                        ],
                    ],
                ]],
            ],
        ], \JSON_THROW_ON_ERROR);

        $plan = SqlPlanAnalyzer::parse(['driver' => 'mysql', 'json' => $corrJson]);
        $this->assertNotNull($plan);
        $this->assertTrue($plan->hasCorrelatedSubquery);
        $this->assertSame('SUBQ', $plan->primaryBadge());
        $this->assertSame(['order_items'], $plan->subqueryTables);
        $this->assertSame(2000, $plan->estRows);
        $this->assertSame(52.25, $plan->cost);

        $matJson = json_encode([
            'query_block' => [
                'select_id' => 1,
                'nested_loop' => [
                    [
                        'table' => [
                            'table_name' => '<subquery2>',
                            'access_type' => 'ALL',
                            'materialized_from_subquery' => [
                                'using_temporary_table' => true,
                                'query_block' => [
                                    'select_id' => 2,
                                    'table' => [
                                        'table_name' => 'items',
                                        'access_type' => 'ALL',
                                        'rows_examined_per_scan' => 1500,
                                    ],
                                ],
                            ],
                        ],
                    ],
                    [
                        'table' => [
                            'table_name' => 'orders',
                            'access_type' => 'eq_ref',
                            'key' => 'PRIMARY',
                            'rows_examined_per_scan' => 1,
                        ],
                    ],
                ],
            ],
        ], \JSON_THROW_ON_ERROR);

        $matPlan = SqlPlanAnalyzer::parse(['driver' => 'mysql', 'json' => $matJson]);
        $this->assertNotNull($matPlan);
        $this->assertContains(SqlPlan::ISSUE_SUBQUERY_SCAN, $matPlan->issues);
        $this->assertContains(SqlPlan::ISSUE_TEMP_TABLE, $matPlan->issues);
        $this->assertSame(['items'], $matPlan->subqueryTables);
        $this->assertSame('SUBQ', $matPlan->primaryBadge());

        $funcIndexDefeatJson = json_encode([
            'query_block' => [
                'select_id' => 1,
                'table' => [
                    'table_name' => 'users',
                    'access_type' => 'index',
                    'key' => 'idx_email',
                    'rows_examined_per_scan' => 10,
                    'attached_condition' => '(lower(`users`.`email`) = ?)',
                ],
            ],
        ], \JSON_THROW_ON_ERROR);
        $idxPlan = SqlPlanAnalyzer::parse(['driver' => 'mysql', 'json' => $funcIndexDefeatJson]);
        $this->assertNotNull($idxPlan);
        $this->assertTrue($idxPlan->hasUnindexableFilter);
        $this->assertContains(SqlPlan::ISSUE_FULL_INDEX_SCAN, $idxPlan->issues);
        $this->assertTrue($idxPlan->isActionable('SELECT id FROM users WHERE LOWER(email) = ?', 1, 200_000));
    }

    public function testParsesPgsqlSubplanAndAvoidsSmallTableFalsePositives(): void
    {
        $pgCorrelated = json_encode([[
            'Plan' => [
                'Node Type' => 'Seq Scan',
                'Relation Name' => 'orders',
                'Alias' => 'o',
                'Plan Rows' => 500,
                'Total Cost' => 4520.5,
                'Plans' => [[
                    'Node Type' => 'Aggregate',
                    'Parent Relationship' => 'SubPlan',
                    'Subplan Name' => 'SubPlan 1',
                    'Plan Rows' => 1,
                    'Plans' => [[
                        'Node Type' => 'Seq Scan',
                        'Relation Name' => 'order_items',
                        'Alias' => 'i',
                        'Plan Rows' => 10,
                        'Filter' => '(order_id = o.id)',
                    ]],
                ]],
            ],
        ]], \JSON_THROW_ON_ERROR);

        $plan = SqlPlanAnalyzer::parse(['driver' => 'pgsql', 'json' => $pgCorrelated]);
        $this->assertNotNull($plan);
        $this->assertTrue($plan->hasCorrelatedSubquery);
        $this->assertSame(['order_items'], $plan->subqueryTables);
        $this->assertSame('SUBQ', $plan->primaryBadge());
        $this->assertTrue($plan->isActionable('SELECT o.id, (SELECT SUM(i.qty) FROM order_items i WHERE i.order_id = o.id) FROM orders o', 1, 500_000));

        // Tiny PG table with normal equality filter: Postgres picks Seq Scan even with an index; do not false-alarm.
        $pgTiny = json_encode([[
            'Plan' => [
                'Node Type' => 'Seq Scan',
                'Relation Name' => 'settings',
                'Plan Rows' => 1,
                'Total Cost' => 1.05,
                'Filter' => '(key = ?)',
            ],
        ]], \JSON_THROW_ON_ERROR);
        $tinyPlan = SqlPlanAnalyzer::parse(['driver' => 'pgsql', 'json' => $pgTiny]);
        $this->assertNotNull($tinyPlan);
        $this->assertFalse($tinyPlan->isActionable('SELECT * FROM settings WHERE key = ?', 1, 100_000));

        // Same tiny PG table, but with LOWER(email) defeating the index -> actionable!
        $pgLower = json_encode([[
            'Plan' => [
                'Node Type' => 'Seq Scan',
                'Relation Name' => 'users',
                'Plan Rows' => 1,
                'Total Cost' => 1.25,
                'Filter' => '(lower(email) = ?)',
            ],
        ]], \JSON_THROW_ON_ERROR);
        $lowerPlan = SqlPlanAnalyzer::parse(['driver' => 'pgsql', 'json' => $pgLower]);
        $this->assertNotNull($lowerPlan);
        $this->assertTrue($lowerPlan->hasUnindexableFilter);
        $this->assertTrue($lowerPlan->isActionable('SELECT * FROM users WHERE LOWER(email) = ?', 1, 100_000));
    }

    public function testHandlesMalformedAndEmptyPlansAndPromotesSqlGroupSeverity(): void
    {
        $this->assertNull(SqlPlanAnalyzer::parse(['driver' => 'unknown']));
        $this->assertNull(SqlPlanAnalyzer::parse(['driver' => 'sqlite', 'steps' => []]));
        $this->assertNull(SqlPlanAnalyzer::parse(['driver' => 'mysql', 'json' => '{broken']));
        $this->assertNull(SqlPlanAnalyzer::parse(['driver' => 'pgsql', 'json' => '[]']));

        $plan = SqlPlanAnalyzer::parse([
            'driver' => 'sqlite',
            'steps' => [
                ['id' => 2, 'parent' => 0, 'detail' => 'SCAN order_items'],
            ],
        ]);
        $this->assertNotNull($plan);

        $events = [
            new SqlEvent('SELECT * FROM order_items WHERE order_id = 42', 150_000, 0, 'OrderRepo::items', 'OrderRepo.php', 22, driver: 'sqlite', planId: 0),
        ];
        $groups = QueryNormalizer::analyze($events, sqlPlans: [0 => $plan]);
        $this->assertCount(1, $groups);
        $this->assertSame(SqlGroup::SEVERITY_PLAN, $groups[0]->severity);
        $this->assertTrue($groups[0]->hasActionablePlan());
        $this->assertSame('SCAN', $groups[0]->plan?->primaryBadge());
    }

    public function testPgsqlTinyTableJoinRlsFiltersAndRepeatedSinglePageScans(): void
    {
        // 1. Joining a 5000-row Index Scan with a 2-row Seq Scan must not inherit 5000 into scannedRows.
        $joinJson = json_encode([[
            'Plan' => [
                'Node Type' => 'Hash Join',
                'Plan Rows' => 5000,
                'Total Cost' => 142.0,
                'Plans' => [
                    [
                        'Node Type' => 'Index Scan',
                        'Relation Name' => 'orders',
                        'Index Name' => 'idx_orders_tenant_code',
                        'Plan Rows' => 5000,
                        'Filter' => '(lower(notes) = ?)',
                    ],
                    [
                        'Node Type' => 'Hash',
                        'Plan Rows' => 2,
                        'Plans' => [[
                            'Node Type' => 'Seq Scan',
                            'Relation Name' => 'tenants',
                            'Plan Rows' => 2,
                        ]],
                    ],
                ],
            ],
        ]], \JSON_THROW_ON_ERROR);
        $joinPlan = SqlPlanAnalyzer::parse(['driver' => 'pgsql', 'json' => $joinJson]);
        $this->assertNotNull($joinPlan);
        $this->assertSame(5000, $joinPlan->estRows);
        $this->assertSame(2, $joinPlan->scannedRows);
        $this->assertFalse($joinPlan->hasUnindexableFilter);
        $this->assertFalse($joinPlan->isActionable('SELECT o.id, t.name FROM orders o JOIN tenants t ON t.id = o.tenant_id WHERE o.code = ?', 5, 250_000));

        // 2. PostgreSQL RLS constant/GUC RHS expressions must not trigger hasUnindexableFilter,
        //    and repeated (<100 row) single-page Seq Scans must stay non-actionable unless slow or >=100 rows.
        $rlsFilters = [
            "(tenant_id = (COALESCE(NULLIF(current_setting('app.tenant_id'::text, true), ''::text), '0'::text))::bigint)",
            '(tenant_id = (COALESCE(NULLIF(current_setting(?::text, true), ?::text), ?::text))::bigint)',
            "((tenant_id = CAST(current_setting('app.tenant_id', true) AS bigint)) AND (status = COALESCE(?, 'active'::text)))",
            "(created_at >= CAST(? AS timestamp without time zone))",
        ];
        foreach ($rlsFilters as $filter) {
            $rlsJson = json_encode([[
                'Plan' => [
                    'Node Type' => 'Seq Scan',
                    'Relation Name' => 'tiny_settings',
                    'Plan Rows' => 2,
                    'Total Cost' => 1.05,
                    'Filter' => $filter,
                ],
            ]], \JSON_THROW_ON_ERROR);
            $rlsPlan = SqlPlanAnalyzer::parse(['driver' => 'pgsql', 'json' => $rlsJson]);
            $this->assertNotNull($rlsPlan, $filter);
            $this->assertFalse($rlsPlan->hasUnindexableFilter, "False positive on filter: {$filter}");
            $this->assertFalse($rlsPlan->isActionable('SELECT v FROM tiny_settings WHERE k = ?', 5, 200_000), $filter);
            $this->assertTrue($rlsPlan->isActionable('SELECT v FROM tiny_settings WHERE k = ?', 1, 5_000_000), $filter);
        }

        // 3. Real column-wrapping functions alongside an RLS predicate must still be flagged as unindexable.
        $badFilters = [
            "((tenant_id = (COALESCE(NULLIF(current_setting('app.tenant_id'::text, true), ''::text), '0'::text))::bigint) AND (lower(email) = ?::text))",
            '(COALESCE(status, ?::text) = ?::text)',
            '(CAST(user_id AS text) = ?::text)',
            '(year(date) = ?)',
        ];
        foreach ($badFilters as $filter) {
            $badJson = json_encode([[
                'Plan' => [
                    'Node Type' => 'Seq Scan',
                    'Relation Name' => 'users',
                    'Plan Rows' => 2,
                    'Total Cost' => 1.15,
                    'Filter' => $filter,
                ],
            ]], \JSON_THROW_ON_ERROR);
            $badPlan = SqlPlanAnalyzer::parse(['driver' => 'pgsql', 'json' => $badJson]);
            $this->assertNotNull($badPlan, $filter);
            $this->assertTrue($badPlan->hasUnindexableFilter, "Missed unindexable filter: {$filter}");
            $this->assertTrue($badPlan->isActionable('SELECT * FROM users WHERE LOWER(email) = ?', 1, 100_000), $filter);
        }
    }

    public function testTruncatedNestedPlansAreFlaggedForPgsqlAndMysql(): void
    {
        $buildPg = static function (int $nesting): string {
            $node = [
                'Node Type' => 'Seq Scan',
                'Relation Name' => 'payments',
                'Plan Rows' => 1_000_000,
            ];
            for ($i = 0; $i < $nesting; $i++) {
                $node = [
                    'Node Type' => 'Result',
                    'Plan Rows' => 1,
                    'Plans' => [$node],
                ];
            }

            return json_encode([['Plan' => $node]], \JSON_THROW_ON_ERROR);
        };

        $depth20 = SqlPlanAnalyzer::parse(['driver' => 'pgsql', 'json' => $buildPg(20)]);
        $this->assertNotNull($depth20);
        $this->assertFalse($depth20->truncated);
        $this->assertTrue($depth20->hasFullScan());

        $depth21 = SqlPlanAnalyzer::parse(['driver' => 'pgsql', 'json' => $buildPg(21)]);
        $this->assertNotNull($depth21);
        $this->assertTrue($depth21->truncated);

        $buildMysql = static function (int $nesting): string {
            $block = [
                'select_id' => $nesting + 1,
                'table' => [
                    'table_name' => 'payments',
                    'access_type' => 'ALL',
                    'rows_examined_per_scan' => 100_000,
                ],
            ];
            for ($i = $nesting; $i >= 1; $i--) {
                $block = [
                    'select_id' => $i,
                    'select_list_subqueries' => [['dependent' => false, 'query_block' => $block]],
                ];
            }

            return json_encode(['query_block' => $block], \JSON_THROW_ON_ERROR);
        };

        $mysql16 = SqlPlanAnalyzer::parse(['driver' => 'mysql', 'json' => $buildMysql(16)]);
        $this->assertNotNull($mysql16);
        $this->assertFalse($mysql16->truncated);
        $this->assertTrue($mysql16->hasFullScan());

        $mysql17 = SqlPlanAnalyzer::parse(['driver' => 'mysql', 'json' => $buildMysql(17)]);
        $this->assertNotNull($mysql17);
        $this->assertTrue($mysql17->truncated);
    }
}
