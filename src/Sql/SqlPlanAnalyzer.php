<?php

declare(strict_types=1);

namespace ZendTop\Sql;

use ZendTop\Format;

/**
 * Parses raw EXPLAIN output from SQLite, MySQL, and PostgreSQL into structured SqlPlan models.
 */
class SqlPlanAnalyzer
{
    /**
     * @param array<string, mixed> $raw
     */
    public static function parse(array $raw): ?SqlPlan
    {
        $driver = strtolower(trim((string) ($raw['driver'] ?? '')));

        if ('sqlite' === $driver && \is_array($raw['steps'] ?? null)) {
            return self::parseSqlite($raw['steps']);
        }
        if ('mysql' === $driver && \is_string($raw['json'] ?? null)) {
            return self::parseMysql($raw['json']);
        }
        if ('pgsql' === $driver && \is_string($raw['json'] ?? null)) {
            return self::parsePgsql($raw['json']);
        }

        return null;
    }

    /**
     * @param array<int, mixed> $rawSteps
     */
    protected static function parseSqlite(array $rawSteps): ?SqlPlan
    {
        /** @var list<array{id: int, parent: int, detail: string}> $rows */
        $rows = [];
        $byId = [];
        foreach ($rawSteps as $r) {
            if (!\is_array($r) || !\is_string($r['detail'] ?? null)) {
                continue;
            }
            $id = (int) ($r['id'] ?? 0);
            $parent = (int) ($r['parent'] ?? 0);
            $detail = Format::sanitizeText($r['detail']);
            if ('' === $detail) {
                continue;
            }
            $entry = ['id' => $id, 'parent' => $parent, 'detail' => $detail];
            $rows[] = $entry;
            if ($id > 0) {
                $byId[$id] = $entry;
            }
        }
        if ([] === $rows) {
            return null;
        }

        $issues = [];
        $scannedTables = [];
        $subqueryTables = [];
        $autoIndexes = [];
        $indexesUsed = [];
        $steps = [];
        $hasCorrelated = false;
        $hasFilesort = false;
        $hasTempTable = false;

        foreach ($rows as $row) {
            $depth = 0;
            $inSubquery = false;
            $inCorrelated = false;
            $curParent = $row['parent'];
            $seen = [];
            while ($curParent > 0 && isset($byId[$curParent]) && !isset($seen[$curParent]) && $depth < 12) {
                $seen[$curParent] = true;
                $anc = strtoupper($byId[$curParent]['detail']);
                if (str_contains($anc, 'CORRELATED')) {
                    $inCorrelated = true;
                    $inSubquery = true;
                } elseif (str_contains($anc, 'SUBQUERY')) {
                    $inSubquery = true;
                }
                $depth++;
                $curParent = $byId[$curParent]['parent'];
            }

            $detail = $row['detail'];
            $upper = strtoupper($detail);
            $steps[] = str_repeat('  ', $depth).$detail;

            if (str_contains($upper, 'CORRELATED') && str_contains($upper, 'SUBQUERY')) {
                $hasCorrelated = true;
                $issues[SqlPlan::ISSUE_CORRELATED_SUBQUERY] = true;
            }

            if (preg_match('/USING\s+AUTOMATIC\s+(?:PARTIAL\s+)?(?:COVERING\s+)?INDEX\s*\(([^)]+)\)/i', $detail, $am)) {
                $tbl = '';
                if (preg_match('/^(?:SEARCH|SCAN)\s+(?:TABLE\s+)?([^\s(]+)/i', $detail, $tm)) {
                    $tbl = $tm[1];
                }
                $label = '' !== $tbl ? "{$tbl}({$am[1]})" : $am[1];
                $autoIndexes[$label] = true;
                $issues[SqlPlan::ISSUE_AUTO_INDEX] = true;
            } elseif (preg_match('/^SCAN\s+(?:TABLE\s+)?([^\s(]+)(?:\s+AS\s+([^\s(]+))?/i', $detail, $m)) {
                $tbl = $m[1];
                $upperTbl = strtoupper($tbl);
                if (!\in_array($upperTbl, ['CONSTANT', 'SUBQUERY', 'CTE'], true)) {
                    if (str_contains($upper, 'USING COVERING INDEX') || str_contains($upper, 'USING INDEX')) {
                        $issues[SqlPlan::ISSUE_FULL_INDEX_SCAN] = true;
                        if (preg_match('/USING\s+(?:COVERING\s+)?INDEX\s+([^\s(]+)/i', $detail, $im)) {
                            $indexesUsed[$im[1]] = true;
                        }
                    } else {
                        $scannedTables[$tbl] = true;
                        $issues[SqlPlan::ISSUE_FULL_SCAN] = true;
                        if ($inSubquery) {
                            $subqueryTables[$tbl] = true;
                            $issues[SqlPlan::ISSUE_SUBQUERY_SCAN] = true;
                        }
                        if ($inCorrelated) {
                            $hasCorrelated = true;
                            $issues[SqlPlan::ISSUE_CORRELATED_SUBQUERY] = true;
                        }
                    }
                }
            } elseif (preg_match('/^SEARCH\s+/i', $detail)) {
                if (preg_match('/USING\s+(?:COVERING\s+)?INDEX\s+([^\s(]+)/i', $detail, $im)) {
                    $indexesUsed[$im[1]] = true;
                } elseif (str_contains($upper, 'INTEGER PRIMARY KEY') || str_contains($upper, 'PRIMARY KEY')) {
                    $indexesUsed['PRIMARY'] = true;
                }
            }

            if (str_contains($upper, 'USE TEMP B-TREE FOR ORDER BY')) {
                $hasFilesort = true;
                $issues[SqlPlan::ISSUE_FILESORT] = true;
            } elseif (str_contains($upper, 'USE TEMP B-TREE FOR')) {
                $hasTempTable = true;
                $issues[SqlPlan::ISSUE_TEMP_TABLE] = true;
            }
        }

        return new SqlPlan(
            driver: 'sqlite',
            issues: self::orderIssues(array_keys($issues)),
            scannedTables: array_keys($scannedTables),
            subqueryTables: array_keys($subqueryTables),
            autoIndexes: array_keys($autoIndexes),
            indexesUsed: array_keys($indexesUsed),
            estRows: null,
            cost: null,
            steps: $steps,
            hasCorrelatedSubquery: $hasCorrelated,
            hasFilesort: $hasFilesort,
            hasTempTable: $hasTempTable,
        );
    }

    protected static function parseMysql(string $json): ?SqlPlan
    {
        $decoded = json_decode($json, true);
        if (!\is_array($decoded) || !\is_array($decoded['query_block'] ?? null)) {
            return null;
        }

        $ctx = [
            'issues' => [],
            'scannedTables' => [],
            'subqueryTables' => [],
            'indexesUsed' => [],
            'estRows' => null,
            'scannedRows' => null,
            'cost' => null,
            'steps' => [],
            'hasCorrelated' => false,
            'hasFilesort' => false,
            'hasTempTable' => false,
            'hasUnindexableFilter' => false,
            'truncated' => false,
        ];

        $rootCost = $decoded['query_block']['cost_info']['query_cost'] ?? null;
        if (is_numeric($rootCost)) {
            $ctx['cost'] = (float) $rootCost;
        }

        self::walkMysqlNode($decoded['query_block'], $ctx, 0, false, false);

        if ([] === $ctx['steps'] && \is_string($decoded['query_block']['message'] ?? null)) {
            $msg = trim(Format::sanitizeText($decoded['query_block']['message']));
            if ('' !== $msg) {
                $ctx['steps'][] = $msg;
            }
        }

        if ([] === $ctx['steps']) {
            return null;
        }

        return new SqlPlan(
            driver: 'mysql',
            issues: self::orderIssues(array_keys($ctx['issues'])),
            scannedTables: array_keys($ctx['scannedTables']),
            subqueryTables: array_keys($ctx['subqueryTables']),
            autoIndexes: [],
            indexesUsed: array_keys($ctx['indexesUsed']),
            estRows: $ctx['estRows'],
            cost: $ctx['cost'],
            steps: $ctx['steps'],
            hasCorrelatedSubquery: $ctx['hasCorrelated'],
            hasFilesort: $ctx['hasFilesort'],
            hasTempTable: $ctx['hasTempTable'],
            hasUnindexableFilter: $ctx['hasUnindexableFilter'],
            scannedRows: $ctx['scannedRows'],
            truncated: $ctx['truncated'],
        );
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $ctx
     */
    protected static function walkMysqlNode(array $node, array &$ctx, int $depth, bool $inSubquery, bool $isDependent): void
    {
        if ($depth > 16) {
            $ctx['truncated'] = true;

            return;
        }
        $indent = str_repeat('  ', $depth);

        if (!empty($node['using_filesort'])) {
            $ctx['hasFilesort'] = true;
            $ctx['issues'][SqlPlan::ISSUE_FILESORT] = true;
            $ctx['steps'][] = $indent.'using filesort';
        }
        if (!empty($node['using_temporary_table'])) {
            $ctx['hasTempTable'] = true;
            $ctx['issues'][SqlPlan::ISSUE_TEMP_TABLE] = true;
            $ctx['steps'][] = $indent.'using temporary table';
        }

        if (\is_array($node['table'] ?? null)) {
            self::inspectMysqlTable($node['table'], $ctx, $depth, $inSubquery, $isDependent);
        }

        if (\is_array($node['nested_loop'] ?? null)) {
            foreach ($node['nested_loop'] as $item) {
                if (\is_array($item)) {
                    self::walkMysqlNode($item, $ctx, $depth, $inSubquery, $isDependent);
                }
            }
        }

        foreach (['ordering_operation', 'grouping_operation', 'duplicates_removal', 'buffer_result', 'union_result'] as $wrapper) {
            if (\is_array($node[$wrapper] ?? null)) {
                self::walkMysqlNode($node[$wrapper], $ctx, $depth, $inSubquery, $isDependent);
            }
        }

        if (\is_array($node['query_specifications'] ?? null)) {
            foreach ($node['query_specifications'] as $spec) {
                if (\is_array($spec) && \is_array($spec['query_block'] ?? null)) {
                    self::walkMysqlNode($spec['query_block'], $ctx, $depth + 1, $inSubquery, $isDependent);
                }
            }
        }

        foreach (['select_list_subqueries', 'attached_subqueries', 'having_subqueries', 'optimized_away_subqueries', 'update_value_subqueries'] as $subKey) {
            if (!\is_array($node[$subKey] ?? null)) {
                continue;
            }
            foreach ($node[$subKey] as $sub) {
                if (!\is_array($sub)) {
                    continue;
                }
                $dep = !empty($sub['dependent']);
                if ($dep) {
                    $ctx['hasCorrelated'] = true;
                    $ctx['issues'][SqlPlan::ISSUE_CORRELATED_SUBQUERY] = true;
                }
                $label = $dep ? 'DEPENDENT SUBQUERY' : 'SUBQUERY';
                $ctx['steps'][] = $indent.$label;
                if (\is_array($sub['query_block'] ?? null)) {
                    self::walkMysqlNode($sub['query_block'], $ctx, $depth + 1, true, $dep || $isDependent);
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $t
     * @param array<string, mixed> $ctx
     */
    protected static function inspectMysqlTable(array $t, array &$ctx, int $depth, bool $inSubquery, bool $isDependent): void
    {
        $indent = str_repeat('  ', $depth);
        $table = Format::sanitizeText((string) ($t['table_name'] ?? ''));
        $access = Format::sanitizeText((string) ($t['access_type'] ?? ''));
        $key = Format::sanitizeText((string) ($t['key'] ?? ''));
        $rows = isset($t['rows_examined_per_scan']) && is_numeric($t['rows_examined_per_scan'])
            ? (int) $t['rows_examined_per_scan']
            : null;
        $cond = \is_string($t['attached_condition'] ?? null) ? Format::sanitizeText($t['attached_condition']) : '';
        $isInternalTemp = '' !== $table && str_starts_with($table, '<') && str_ends_with($table, '>');
        $isFullScan = !$isInternalTemp && '' !== $table && ('ALL' === strtoupper($access) || 'index' === strtolower($access));

        if (null !== $rows && !$isInternalTemp) {
            $ctx['estRows'] = null === $ctx['estRows'] ? $rows : max($ctx['estRows'], $rows);
            if ($isFullScan) {
                $ctx['scannedRows'] = null === $ctx['scannedRows'] ? $rows : max($ctx['scannedRows'], $rows);
            }
        }
        if ($isFullScan && '' !== $cond && self::isUnindexableFilter($cond)) {
            $ctx['hasUnindexableFilter'] = true;
        }

        if (!$isInternalTemp && '' !== $table) {
            $line = ($access !== '' ? strtoupper($access).' ' : '').$table;
            if ('' !== $key) {
                $line .= " using {$key}";
                $ctx['indexesUsed'][$key] = true;
            }
            if (null !== $rows) {
                $line .= ' (est. '.Format::count($rows).' rows)';
            }
            if ($isFullScan && '' !== $cond) {
                $line .= ', Filter: '.Format::truncate(trim((string) preg_replace('/\s+/', ' ', $cond)), 80);
            }
            $ctx['steps'][] = $indent.$line;

            if ('ALL' === strtoupper($access)) {
                $ctx['scannedTables'][$table] = true;
                $ctx['issues'][SqlPlan::ISSUE_FULL_SCAN] = true;
                if ($inSubquery) {
                    $ctx['subqueryTables'][$table] = true;
                    $ctx['issues'][SqlPlan::ISSUE_SUBQUERY_SCAN] = true;
                }
                if ($isDependent) {
                    $ctx['hasCorrelated'] = true;
                    $ctx['issues'][SqlPlan::ISSUE_CORRELATED_SUBQUERY] = true;
                }
            } elseif ('index' === strtolower($access)) {
                $ctx['issues'][SqlPlan::ISSUE_FULL_INDEX_SCAN] = true;
            }
        } elseif ($isInternalTemp && '' !== $table) {
            $ctx['steps'][] = $indent.($access !== '' ? strtoupper($access).' ' : '').$table;
        }

        if (!empty($t['using_filesort'])) {
            $ctx['hasFilesort'] = true;
            $ctx['issues'][SqlPlan::ISSUE_FILESORT] = true;
        }
        if (!empty($t['using_temporary_table'])) {
            $ctx['hasTempTable'] = true;
            $ctx['issues'][SqlPlan::ISSUE_TEMP_TABLE] = true;
        }

        if (\is_array($t['materialized_from_subquery'] ?? null)) {
            $mat = $t['materialized_from_subquery'];
            if (!empty($mat['using_temporary_table'])) {
                $ctx['hasTempTable'] = true;
                $ctx['issues'][SqlPlan::ISSUE_TEMP_TABLE] = true;
            }
            if (\is_array($mat['query_block'] ?? null)) {
                self::walkMysqlNode($mat['query_block'], $ctx, $depth + 1, true, $isDependent);
            }
        }

        if (\is_array($t['attached_subqueries'] ?? null)) {
            foreach ($t['attached_subqueries'] as $sub) {
                if (!\is_array($sub)) {
                    continue;
                }
                $dep = !empty($sub['dependent']);
                if ($dep) {
                    $ctx['hasCorrelated'] = true;
                    $ctx['issues'][SqlPlan::ISSUE_CORRELATED_SUBQUERY] = true;
                }
                $ctx['steps'][] = $indent.($dep ? 'DEPENDENT SUBQUERY' : 'SUBQUERY');
                if (\is_array($sub['query_block'] ?? null)) {
                    self::walkMysqlNode($sub['query_block'], $ctx, $depth + 1, true, $dep || $isDependent);
                }
            }
        }
    }

    protected static function parsePgsql(string $json): ?SqlPlan
    {
        $decoded = json_decode($json, true);
        if (!\is_array($decoded) || !\is_array($decoded[0]['Plan'] ?? null)) {
            return null;
        }

        $root = $decoded[0]['Plan'];
        $ctx = [
            'issues' => [],
            'scannedTables' => [],
            'subqueryTables' => [],
            'indexesUsed' => [],
            'estRows' => null,
            'scannedRows' => null,
            'cost' => isset($root['Total Cost']) && is_numeric($root['Total Cost']) ? (float) $root['Total Cost'] : null,
            'steps' => [],
            'hasCorrelated' => false,
            'hasFilesort' => false,
            'hasTempTable' => false,
            'hasUnindexableFilter' => false,
            'truncated' => false,
        ];

        self::walkPgsqlNode($root, $ctx, 0, false, false, false);

        if ([] === $ctx['steps']) {
            return null;
        }

        return new SqlPlan(
            driver: 'pgsql',
            issues: self::orderIssues(array_keys($ctx['issues'])),
            scannedTables: array_keys($ctx['scannedTables']),
            subqueryTables: array_keys($ctx['subqueryTables']),
            autoIndexes: [],
            indexesUsed: array_keys($ctx['indexesUsed']),
            estRows: $ctx['estRows'],
            cost: $ctx['cost'],
            steps: $ctx['steps'],
            hasCorrelatedSubquery: $ctx['hasCorrelated'],
            hasFilesort: $ctx['hasFilesort'],
            hasTempTable: $ctx['hasTempTable'],
            hasUnindexableFilter: $ctx['hasUnindexableFilter'],
            scannedRows: $ctx['scannedRows'],
            truncated: $ctx['truncated'],
        );
    }

    /**
     * @param array<string, mixed> $node
     * @param array<string, mixed> $ctx
     */
    protected static function walkPgsqlNode(
        array $node,
        array &$ctx,
        int $depth,
        bool $inSubquery,
        bool $isCorrelated,
        bool $inNestedLoop,
    ): void {
        if ($depth > 20) {
            $ctx['truncated'] = true;

            return;
        }
        $type = Format::sanitizeText((string) ($node['Node Type'] ?? ''));
        if ('' === $type) {
            return;
        }

        $rel = Format::sanitizeText((string) ($node['Relation Name'] ?? ''));
        $alias = Format::sanitizeText((string) ($node['Alias'] ?? ''));
        $index = Format::sanitizeText((string) ($node['Index Name'] ?? ''));
        $parentRel = Format::sanitizeText((string) ($node['Parent Relationship'] ?? ''));
        $subplanName = Format::sanitizeText((string) ($node['Subplan Name'] ?? ''));
        $rows = isset($node['Plan Rows']) && is_numeric($node['Plan Rows']) ? (int) $node['Plan Rows'] : null;
        $filter = \is_string($node['Filter'] ?? null) ? Format::sanitizeText($node['Filter']) : '';

        $nodeInSubquery = $inSubquery;
        $nodeCorrelated = $isCorrelated;
        if ('SubPlan' === $parentRel || ('' !== $subplanName && str_starts_with($subplanName, 'SubPlan'))) {
            $nodeInSubquery = true;
            $nodeCorrelated = true;
            $ctx['hasCorrelated'] = true;
            $ctx['issues'][SqlPlan::ISSUE_CORRELATED_SUBQUERY] = true;
        } elseif ('InitPlan' === $parentRel || ('' !== $subplanName && str_starts_with($subplanName, 'InitPlan'))) {
            $nodeInSubquery = true;
        }

        if (null !== $rows && '' !== $rel) {
            $ctx['estRows'] = null === $ctx['estRows'] ? $rows : max($ctx['estRows'], $rows);
        }

        $line = $type;
        if ('' !== $subplanName) {
            $line = "{$subplanName}: {$line}";
        }
        if ('' !== $rel) {
            $line .= ' on '.$rel.('' !== $alias && $alias !== $rel ? " {$alias}" : '');
        }
        if ('' !== $index) {
            $line .= " using {$index}";
            $ctx['indexesUsed'][$index] = true;
        }
        if (null !== $rows) {
            $line .= ' (est. '.Format::count($rows).' rows)';
        }
        if ('Seq Scan' === $type && '' !== $filter) {
            $line .= ', Filter: '.Format::truncate(trim((string) preg_replace('/\s+/', ' ', $filter)), 80);
        } elseif ('Sort' === $type && \is_array($node['Sort Key'] ?? null) && [] !== $node['Sort Key']) {
            $keys = array_map(static fn ($k): string => Format::sanitizeText((string) $k), $node['Sort Key']);
            $line .= ', Sort Key: '.Format::truncate(implode(', ', $keys), 80);
        }
        $ctx['steps'][] = str_repeat('  ', $depth).$line;

        if ('Seq Scan' === $type && '' !== $rel) {
            if (null !== $rows) {
                $ctx['scannedRows'] = null === $ctx['scannedRows'] ? $rows : max($ctx['scannedRows'], $rows);
            }
            if ('' !== $filter && self::isUnindexableFilter($filter)) {
                $ctx['hasUnindexableFilter'] = true;
            }
            $ctx['scannedTables'][$rel] = true;
            $ctx['issues'][SqlPlan::ISSUE_FULL_SCAN] = true;
            if ($nodeInSubquery) {
                $ctx['subqueryTables'][$rel] = true;
                $ctx['issues'][SqlPlan::ISSUE_SUBQUERY_SCAN] = true;
            }
            if ($nodeCorrelated) {
                $ctx['hasCorrelated'] = true;
                $ctx['issues'][SqlPlan::ISSUE_CORRELATED_SUBQUERY] = true;
            }
        } elseif ('Sort' === $type) {
            $ctx['hasFilesort'] = true;
            $ctx['issues'][SqlPlan::ISSUE_FILESORT] = true;
        } elseif ('Materialize' === $type && ($inNestedLoop || $nodeInSubquery)) {
            $ctx['hasTempTable'] = true;
            $ctx['issues'][SqlPlan::ISSUE_TEMP_TABLE] = true;
        }

        $nextLoop = $inNestedLoop || 'Nested Loop' === $type;
        if (\is_array($node['Plans'] ?? null)) {
            foreach ($node['Plans'] as $child) {
                if (\is_array($child)) {
                    self::walkPgsqlNode($child, $ctx, $depth + 1, $nodeInSubquery, $nodeCorrelated, $nextLoop);
                }
            }
        }
    }

    protected static function isUnindexableFilter(string $filter): bool
    {
        if (1 === preg_match('/(\blike\b|\bilike\b|~~\*?)/i', $filter)) {
            return true;
        }

        // Only flag functions that actually wrap a column reference (e.g. lower(email) = ?),
        // ignoring constant/session RHS expressions such as PostgreSQL RLS policies.
        if (preg_match_all('/\b(lower|upper|trim|ltrim|rtrim|substr|substring|date|year|month|coalesce|cast)\s*\(/i', $filter, $matches, \PREG_OFFSET_CAPTURE)) {
            foreach ($matches[0] as [$matchText, $offset]) {
                $openPos = $offset + \strlen($matchText) - 1;
                $args = self::extractBalancedParens($filter, $openPos);
                if (self::exprReferencesColumn($args)) {
                    return true;
                }
            }
        }

        return false;
    }

    private static function extractBalancedParens(string $sql, int $openPos): string
    {
        $len = \strlen($sql);
        $depth = 0;
        $quote = '';
        for ($i = $openPos; $i < $len; $i++) {
            $c = $sql[$i];
            if ('' !== $quote) {
                if ('\\' === $c && $i + 1 < $len) {
                    $i++;
                } elseif ($c === $quote) {
                    if ($i + 1 < $len && $sql[$i + 1] === $quote) {
                        $i++;
                    } else {
                        $quote = '';
                    }
                }
                continue;
            }
            if ("'" === $c || '"' === $c || '`' === $c) {
                $quote = $c;
                continue;
            }
            if ('(' === $c) {
                $depth++;
            } elseif (')' === $c) {
                $depth--;
                if (0 === $depth) {
                    return substr($sql, $openPos + 1, $i - $openPos - 1);
                }
            }
        }

        return substr($sql, $openPos + 1);
    }

    private static function exprReferencesColumn(string $expr): bool
    {
        // Strip typed/plain single-quoted string literals.
        $s = preg_replace("/(?:\b(?:date|time|timestamp|interval)\s+)?'(?:''|\\\\.|[^'\\\\])*'/i", ' ', $expr) ?? $expr;

        // Strip ::type casts and CAST(... AS type) targets.
        $typeSpec = '(?:character\s+varying|double\s+precision|bit\s+varying|(?:timestamp|time)(?:\s+(?:with|without)\s+time\s+zone)?|unsigned|signed|"[^"]+"|[a-z_][a-z0-9_]*)(?:\s*\([^)]*\))?(?:\s*\[\])?';
        $s = preg_replace('/::\s*(?:(?:[a-z_][a-z0-9_]*|"[^"]+")\.)?'.$typeSpec.'/i', ' ', $s) ?? $s;
        $s = preg_replace('/\bAS\s+(?:(?:[a-z_][a-z0-9_]*|"[^"]+")\.)?'.$typeSpec.'/i', ' ', $s) ?? $s;

        // Strip function call names (leaving their arguments to be inspected).
        $s = preg_replace('/\b(?:[a-z_][a-z0-9_]*\.)?[a-z_][a-z0-9_]*\s*(?=\()/i', ' ', $s) ?? $s;

        // Any remaining quoted identifier (e.g. `users`.`email`, "email") is a column reference.
        if (1 === preg_match('/`[^`]+`|"[^"]+"/', $s)) {
            return true;
        }

        if (!preg_match_all('/\b[a-z_][a-z0-9_]*\b/i', $s, $words)) {
            return false;
        }

        static $keywords = [
            'true' => true,
            'false' => true,
            'null' => true,
            'current_user' => true,
            'session_user' => true,
            'current_role' => true,
            'current_catalog' => true,
            'current_schema' => true,
            'current_date' => true,
            'current_time' => true,
            'current_timestamp' => true,
            'localtime' => true,
            'localtimestamp' => true,
            'user' => true,
            'and' => true,
            'or' => true,
            'not' => true,
            'is' => true,
            'in' => true,
            'from' => true,
            'for' => true,
            'both' => true,
            'leading' => true,
            'trailing' => true,
            'distinct' => true,
            'at' => true,
            'time' => true,
            'zone' => true,
            'case' => true,
            'when' => true,
            'then' => true,
            'else' => true,
            'end' => true,
            'escape' => true,
            'any' => true,
            'all' => true,
            'some' => true,
            'array' => true,
        ];

        foreach ($words[0] as $word) {
            if (!isset($keywords[strtolower($word)])) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<string> $issues
     * @return list<string>
     */
    protected static function orderIssues(array $issues): array
    {
        $priority = [
            SqlPlan::ISSUE_CORRELATED_SUBQUERY => 1,
            SqlPlan::ISSUE_SUBQUERY_SCAN => 2,
            SqlPlan::ISSUE_AUTO_INDEX => 3,
            SqlPlan::ISSUE_FULL_SCAN => 4,
            SqlPlan::ISSUE_FULL_INDEX_SCAN => 5,
            SqlPlan::ISSUE_FILESORT => 6,
            SqlPlan::ISSUE_TEMP_TABLE => 7,
        ];
        usort($issues, static fn (string $a, string $b): int => ($priority[$a] ?? 99) <=> ($priority[$b] ?? 99));

        return $issues;
    }
}
