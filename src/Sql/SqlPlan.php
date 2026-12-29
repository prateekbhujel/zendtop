<?php

declare(strict_types=1);

namespace ZendTop\Sql;

/**
 * Structured, PII-free representation of a SQL database execution plan.
 */
final readonly class SqlPlan
{
    public const ISSUE_CORRELATED_SUBQUERY = 'correlated_subquery';
    public const ISSUE_SUBQUERY_SCAN = 'subquery_scan';
    public const ISSUE_FULL_SCAN = 'full_scan';
    public const ISSUE_AUTO_INDEX = 'auto_index';
    public const ISSUE_FULL_INDEX_SCAN = 'full_index_scan';
    public const ISSUE_FILESORT = 'filesort';
    public const ISSUE_TEMP_TABLE = 'temp_table';

    /**
     * @param list<string> $issues
     * @param list<string> $scannedTables
     * @param list<string> $subqueryTables
     * @param list<string> $autoIndexes
     * @param list<string> $indexesUsed
     * @param list<string> $steps
     */
    public function __construct(
        public string $driver,
        public array $issues,
        public array $scannedTables,
        public array $subqueryTables,
        public array $autoIndexes,
        public array $indexesUsed,
        public ?int $estRows,
        public ?float $cost,
        public array $steps,
        public bool $hasCorrelatedSubquery = false,
        public bool $hasFilesort = false,
        public bool $hasTempTable = false,
        public bool $hasUnindexableFilter = false,
        public ?int $scannedRows = null,
        public bool $truncated = false,
    ) {}

    public function hasIssues(): bool
    {
        return [] !== $this->issues;
    }

    public function hasFullScan(): bool
    {
        return \in_array(self::ISSUE_FULL_SCAN, $this->issues, true)
            || \in_array(self::ISSUE_SUBQUERY_SCAN, $this->issues, true)
            || \in_array(self::ISSUE_FULL_INDEX_SCAN, $this->issues, true);
    }

    public function hasSubqueryProblem(): bool
    {
        return $this->hasCorrelatedSubquery
            || \in_array(self::ISSUE_SUBQUERY_SCAN, $this->issues, true);
    }

    /**
     * Determines whether this plan warrants surfacing as an actionable finding.
     * Avoids noisy alarms on unfiltered tiny table reads or Postgres small-table planner choices.
     */
    public function isActionable(string $sql, int $count, int $maxNs): bool
    {
        if ([] === $this->issues) {
            return false;
        }
        if ($this->hasCorrelatedSubquery
            || \in_array(self::ISSUE_SUBQUERY_SCAN, $this->issues, true)
            || \in_array(self::ISSUE_AUTO_INDEX, $this->issues, true)
        ) {
            return true;
        }

        $hasFilterOrJoin = 1 === preg_match('/\b(WHERE|JOIN|EXISTS)\b/i', $sql)
            || 1 === preg_match('/\bIN\s*\(/i', $sql);

        if ($this->hasFullScan() || \in_array(self::ISSUE_FULL_INDEX_SCAN, $this->issues, true)) {
            $scanRows = $this->scannedRows ?? $this->estRows;
            if ($this->hasUnindexableFilter) {
                return true;
            }
            if (!$hasFilterOrJoin) {
                return $maxNs >= 5_000_000 || ($scanRows !== null && $scanRows >= 500);
            }
            if ('sqlite' === $this->driver) {
                return true;
            }
            if ('mysql' === $this->driver) {
                return null === $scanRows || $scanRows >= 20 || $count >= 2 || $maxNs >= 5_000_000;
            }
            // PostgreSQL intentionally prefers Seq Scan on single-page (<~100 row) tables even when an index exists.
            if ('pgsql' === $this->driver) {
                return null === $scanRows || $maxNs >= 5_000_000 || $scanRows >= 100;
            }

            return true;
        }

        // Filesort or temp table alone: flag if repeated, slow, or non-trivial row estimate.
        if ($this->hasFilesort || $this->hasTempTable) {
            return $count >= 2 || $maxNs >= 5_000_000 || ($this->estRows !== null && $this->estRows >= 100);
        }

        return false;
    }

    public function primaryBadge(): string
    {
        if ($this->hasSubqueryProblem()) {
            return 'SUBQ';
        }
        if ($this->hasFullScan()
            || \in_array(self::ISSUE_AUTO_INDEX, $this->issues, true)
            || \in_array(self::ISSUE_FULL_INDEX_SCAN, $this->issues, true)
        ) {
            return 'SCAN';
        }
        if ($this->hasFilesort || $this->hasTempTable) {
            return 'SORT';
        }

        return 'OK';
    }

    public function severityRank(): int
    {
        return match ($this->primaryBadge()) {
            'SUBQ' => 3,
            'SCAN' => 2,
            'SORT' => 1,
            default => 0,
        };
    }

    public function headline(): string
    {
        $parts = [];
        if ($this->hasCorrelatedSubquery) {
            if ([] !== $this->subqueryTables) {
                $parts[] = 'correlated subquery scanning '.implode(', ', \array_slice($this->subqueryTables, 0, 3));
            } else {
                $parts[] = 'correlated subquery';
            }
        } elseif (\in_array(self::ISSUE_SUBQUERY_SCAN, $this->issues, true) && [] !== $this->subqueryTables) {
            $parts[] = 'subquery full scan on '.implode(', ', \array_slice($this->subqueryTables, 0, 3));
        }

        $outerScans = array_values(array_diff($this->scannedTables, $this->subqueryTables));
        if ([] !== $outerScans) {
            $parts[] = 'full table scan on '.implode(', ', \array_slice($outerScans, 0, 3));
        } elseif ([] === $parts && [] !== $this->scannedTables) {
            $parts[] = 'full table scan on '.implode(', ', \array_slice($this->scannedTables, 0, 3));
        }

        if ([] !== $this->autoIndexes) {
            $parts[] = 'auto-index built on '.implode(', ', \array_slice($this->autoIndexes, 0, 2));
        }
        if (\in_array(self::ISSUE_FULL_INDEX_SCAN, $this->issues, true) && [] === $parts) {
            $parts[] = 'full index scan'.([] !== $this->indexesUsed ? ' ('.$this->indexesUsed[0].')' : '');
        }
        if ($this->hasFilesort) {
            $parts[] = 'filesort';
        }
        if ($this->hasTempTable) {
            $parts[] = 'temp table';
        }

        if ([] !== $parts) {
            return implode(' + ', $parts);
        }

        if ([] !== $this->indexesUsed) {
            return 'indexed ('.implode(', ', \array_slice($this->indexesUsed, 0, 3)).')';
        }

        return 'ok';
    }

    /**
     * Returns the most relevant EXPLAIN step causing this plan's issue, trimmed of indentation.
     */
    public function offendingStep(): ?string
    {
        if ([] === $this->steps) {
            return null;
        }
        $patterns = [
            '/\b(?:Seq Scan|SubPlan|CORRELATED|AUTOMATIC)\b/i',
            '/^(?:SCAN|ALL)\s+/i',
            '/\b(?:Sort|Materialize|USE TEMP B-TREE|using filesort|using temporary)\b/i',
        ];
        foreach ($patterns as $pattern) {
            foreach ($this->steps as $step) {
                $trimmed = trim($step);
                if ('' !== $trimmed && 1 === preg_match($pattern, $trimmed)) {
                    return $trimmed;
                }
            }
        }

        $first = trim($this->steps[0]);

        return '' !== $first ? $first : null;
    }

    public function advice(string $location): string
    {
        if ($this->hasCorrelatedSubquery) {
            $tbl = [] !== $this->subqueryTables ? implode(', ', \array_slice($this->subqueryTables, 0, 3)) : 'the inner table';

            return sprintf(
                'Correlated subquery at %s re-runs per outer row%s. Rewrite as a JOIN or pre-aggregated CTE, and index the join/filter columns on %s.',
                $location,
                [] !== $this->subqueryTables ? ' and scans '.$tbl : '',
                $tbl,
            );
        }
        if (\in_array(self::ISSUE_SUBQUERY_SCAN, $this->issues, true)) {
            $tbl = [] !== $this->subqueryTables ? implode(', ', \array_slice($this->subqueryTables, 0, 3)) : 'the inner table';

            return sprintf(
                'Subquery at %s performs a full table scan on %s. Add an index on the subquery filter/join columns or rewrite as an indexed JOIN.',
                $location,
                $tbl,
            );
        }
        if ([] !== $this->autoIndexes) {
            return sprintf(
                'Database built a temporary automatic index (%s) at %s. Create a permanent index on those columns.',
                implode(', ', \array_slice($this->autoIndexes, 0, 2)),
                $location,
            );
        }
        if (\in_array(self::ISSUE_FULL_SCAN, $this->issues, true)) {
            $tbl = [] !== $this->scannedTables ? implode(', ', \array_slice($this->scannedTables, 0, 3)) : 'the table';
            if ($this->hasUnindexableFilter) {
                return sprintf(
                    'Full table scan on %s at %s caused by a non-sargable filter (function on column or leading wildcard LIKE). Use an expression/functional index, prefix search, or full-text index.',
                    $tbl,
                    $location,
                );
            }

            return sprintf(
                'Full table scan on %s at %s (no usable index for filter/join). Add an index matching the WHERE/JOIN columns.',
                $tbl,
                $location,
            );
        }
        if (\in_array(self::ISSUE_FULL_INDEX_SCAN, $this->issues, true)) {
            return sprintf(
                'Full index scan at %s scanned every index entry%s. Check for functions wrapping indexed columns or leading wildcards.',
                $location,
                $this->estRows !== null ? ' (est. '.$this->estRows.' rows)' : '',
            );
        }
        if ($this->hasFilesort) {
            return sprintf(
                'Unindexed sort (filesort / temp B-tree) at %s. Add a composite index covering both the WHERE filter and ORDER BY columns.',
                $location,
            );
        }

        return sprintf('Temporary table materialization at %s. Check GROUP BY / DISTINCT / subquery indexing.', $location);
    }

    /** @return array<string, mixed> */
    public function toArray(bool $actionable): array
    {
        return [
            'driver' => $this->driver,
            'badge' => $actionable ? $this->primaryBadge() : 'OK',
            'actionable' => $actionable,
            'headline' => $this->headline(),
            'issues' => $this->issues,
            'scannedTables' => $this->scannedTables,
            'subqueryTables' => $this->subqueryTables,
            'autoIndexes' => $this->autoIndexes,
            'indexesUsed' => $this->indexesUsed,
            'estRows' => $this->estRows,
            'scannedRows' => $this->scannedRows,
            'cost' => $this->cost,
            'steps' => $this->steps,
            'truncated' => $this->truncated,
        ];
    }
}
