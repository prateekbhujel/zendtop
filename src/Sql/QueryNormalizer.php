<?php

declare(strict_types=1);

namespace ZendTop\Sql;

use ZendTop\Format;
use ZendTop\Profile\SqlEvent;
use ZendTop\Profile\SqlGroup;

class QueryNormalizer
{
    // A backslash before a quote can either terminate or escape it, depending on
    // connection settings. Suppress the tail when the boundary is ambiguous.
    protected const QUOTED = <<<'REGEX'
        (?<![\w$])(?<tag>\$(?:[a-zA-Z_]\w*)?\$)[\s\S]*?(?:\k<tag>|\z)|"(?:\\"[\s\S]*|\\[\s\S]|""|[^"\\]++)*+(?:"|\\?\z)|`(?:``|[^`]++)*+`|(?:\b[eEnNxXbB])?'(?:\\'[\s\S]*|\\[\s\S]|''|[^'\\]++)*+(?:'|\\?\z)
        REGEX;

    protected const SQLITE_QUOTED = <<<'REGEX'
        "(?:""|[^"]++)*+(?:"|\z)|`(?:``|[^`]++)*+`|(?:\b[xX])?'(?:''|[^']++)*+(?:'|\z)
        REGEX;

    protected const COMMENT = '/\*(?!\!)[\s\S]*?(?:\*/|\z)|--[^\r\n]*';

    protected const MAX_ANALYSIS_CACHE = 512;
    protected const MAX_CACHED_VALUE_BYTES = 4096;

    /** @var array<string, string> */
    protected static array $normalizePatterns = [];

    /** @var array<string, string> */
    protected static array $normalizedCache = [];

    /**
     * Normalize SQL literals, comments, and repeated value lists for grouping.
     */
    public static function normalize(string $sql, string $driver = ''): string
    {
        // Double quotes can enclose values on MySQL and SQLite. Keep SQLite table
        // names for grouping and write diffs, but suppress ambiguous expressions.
        $driverKey = 'sqlite' === $driver || 'pgsql' === $driver ? $driver : '';
        // Hash the raw SQL so static cache keys never pin large SQL payloads or PII in RAM.
        $cacheKey = hash('xxh128', $driverKey."\0".$sql, true).\strlen($sql);
        if (isset(self::$normalizedCache[$cacheKey])) {
            return self::$normalizedCache[$cacheKey];
        }

        if (!isset(self::$normalizePatterns[$driverKey])) {
            $quoted = 'sqlite' === $driverKey ? self::SQLITE_QUOTED : self::QUOTED;
            $table = 'pgsql' !== $driverKey ? '(?i:\b(?<keyword>FROM|JOIN|INTO|UPDATE|TABLE))\s+("[a-zA-Z_]\w*")|' : '';
            $comment = 'pgsql' !== $driverKey && 'sqlite' !== $driverKey ? '#[^\r\n]*|' : '';
            self::$normalizePatterns[$driverKey] = '~'.$table.$quoted.'|'.$comment.self::COMMENT.'|\b0[xX][0-9a-fA-F]+\b|(?<![$?])\b\d+(?:\.\d+)?(?:[eE][+-]?\d+)?\b|[\t\n\r\f\v]+| {2,}~';
        }
        $pattern = self::$normalizePatterns[$driverKey];

        $trimmedSql = str_starts_with($sql, "\xEF\xBB\xBF") ? substr($sql, 3) : $sql;

        $s = preg_replace_callback($pattern, static function (array $m) use ($driver): string {
            $tok = $m[0];
            $first = $tok[0];
            if (isset($m['keyword']) && '' !== $m['keyword']) {
                return $m['keyword'].' '.$m[2];
            }
            if ('"' === $first && ('pgsql' !== $driver || str_contains($tok, '\\"'))) {
                return '?';
            }
            if ('"' === $first || '`' === $first) {
                return $tok;
            }
            if ('/' === $first || '-' === $first || '#' === $first || ' ' === $first || '' === trim($tok)) {
                return ' ';
            }

            return '?';
        }, trim($trimmedSql)) ?? '[unparsed SQL]';

        $s = trim(preg_replace('~(?:'.self::QUOTED.')(*SKIP)(*F)| {2,}~', ' ', $s) ?? $s);
        // Collapse IN (?, ?, ...) lists into IN (?)
        $s = preg_replace('/\bIN\s*\(\s*-?\?(?:\s*,\s*-?\?)*\s*\)/i', 'IN (?)', $s) ?? $s;
        // Collapse VALUES (?, ...), (?, ...) multi-row inserts
        $s = preg_replace('/\bVALUES\s*(\(\s*-?\?(?:\s*,\s*-?\?)*\s*\))(?:\s*,\s*\(\s*-?\?(?:\s*,\s*-?\?)*\s*\))+/i', 'VALUES $1, ...', $s) ?? $s;

        $normalized = Format::sanitizeText($s);
        if (\strlen($normalized) <= self::MAX_CACHED_VALUE_BYTES) {
            if (\count(self::$normalizedCache) >= self::MAX_ANALYSIS_CACHE) {
                self::$normalizedCache = [];
            }
            self::$normalizedCache[$cacheKey] = $normalized;
        }

        return $normalized;
    }

    public static function isControlStatement(string $normalizedSql): bool
    {
        return 1 === preg_match(
            '/^(?:BEGIN(?:\s+(?:DEFERRED|IMMEDIATE|EXCLUSIVE))?(?:\s+(?:WORK|TRANSACTION))?|\bSTART\s+TRANSACTION|COMMIT(?:\s+(?:WORK|TRANSACTION))?|ROLLBACK(?:\s+(?:WORK|TRANSACTION|TO\b.*))?|SAVEPOINT\b.*|RELEASE(?:\s+SAVEPOINT)?\b.*|SET\b.*|PRAGMA\b.*|USE\b.*|DEALLOCATE\b.*|PREPARE\b.*)\s*;?$/i',
            trim($normalizedSql),
        );
    }

    public static function hasPlaceholders(string $rawSql): bool
    {
        // Skip comments, quoted identifiers and values. A PostgreSQL ::cast is not a parameter.
        $pattern = '~(?:'.self::QUOTED.'|'.self::COMMENT.')(*SKIP)(*F)|\?|(?<![:@\w])[:@$]\w+~s';

        return 1 === preg_match($pattern, $rawSql);
    }

    /**
     * @param list<SqlEvent>       $events
     * @param array<int, SqlPlan>  $sqlPlans
     * @return list<SqlGroup>
     */
    public static function analyze(array $events, int $nPlusOneThreshold = 5, int $slowQueryNs = 10_000_000, array $sqlPlans = []): array
    {
        /** @var array<string, array{normalized: string, sample: string, caller: string, file: string, line: int, driver: string, async: bool, count: int, totalNs: int, maxNs: int, totalAlloc: int, perProc: array<string, array{count: int, sample: string, identical: bool}>, nodeNs: array<int, int>, planId: ?int, planSample: ?string}> $buckets */
        $buckets = [];
        /** @var array<string, string> $collapsedCache */
        $collapsedCache = [];
        $collapsePattern = '~(?:'.self::QUOTED.')(*SKIP)(*F)|[\t\n\r\f\v]+| {2,}~';

        foreach ($events as $ev) {
            $norm = self::normalize($ev->sql, $ev->driver);

            $rawKey = hash('xxh128', $ev->sql, true).\strlen($ev->sql);
            $rawCollapsed = $collapsedCache[$rawKey] ?? null;
            if (null === $rawCollapsed) {
                $cleanRaw = str_starts_with($ev->sql, "\xEF\xBB\xBF") ? substr($ev->sql, 3) : $ev->sql;
                $rawCollapsed = trim(preg_replace($collapsePattern, ' ', $cleanRaw) ?? $cleanRaw);
                if (\count($collapsedCache) < self::MAX_ANALYSIS_CACHE && \strlen($rawCollapsed) <= self::MAX_CACHED_VALUE_BYTES) {
                    $collapsedCache[$rawKey] = $rawCollapsed;
                }
            }
            $key = $ev->driver."\0".($ev->async ? '1' : '0')."\0".$norm."\0".$ev->caller."\0".$ev->file."\0".$ev->line;

            if (!isset($buckets[$key])) {
                $buckets[$key] = [
                    'normalized' => $norm,
                    'sample' => $rawCollapsed,
                    'caller' => $ev->caller,
                    'file' => $ev->file,
                    'line' => $ev->line,
                    'driver' => $ev->driver,
                    'async' => $ev->async,
                    'count' => 0,
                    'totalNs' => 0,
                    'maxNs' => 0,
                    'totalAlloc' => 0,
                    'perProc' => [],
                    'nodeNs' => [],
                    'planId' => null,
                    'planSample' => null,
                ];
            }
            if (null !== $ev->planId && isset($sqlPlans[$ev->planId])) {
                $curPlanId = $buckets[$key]['planId'];
                if (null === $curPlanId
                    || $sqlPlans[$ev->planId]->severityRank() > $sqlPlans[$curPlanId]->severityRank()
                ) {
                    $buckets[$key]['planId'] = $ev->planId;
                    $buckets[$key]['planSample'] = $rawCollapsed;
                }
            }

            // A second worker or a separate DB connection (e.g. multi-tenant DBs) must not
            // collapse into a duplicate-read or N+1 recommendation.
            if (null !== $ev->process) {
                $scopeKey = $ev->process."\0".$ev->connId;
                $proc = $buckets[$key]['perProc'][$scopeKey] ?? [
                    'count' => 0, 'sample' => $rawCollapsed, 'identical' => !self::hasPlaceholders($ev->sql),
                ];
                ++$proc['count'];
                if ($proc['sample'] !== $rawCollapsed) {
                    $proc['identical'] = false;
                }
                $buckets[$key]['perProc'][$scopeKey] = $proc;
            }
            if ($ev->nodeId >= 0) {
                $buckets[$key]['nodeNs'][$ev->nodeId] = ($buckets[$key]['nodeNs'][$ev->nodeId] ?? 0) + max(1, $ev->ns);
            }
            $buckets[$key]['count']++;
            $buckets[$key]['totalNs'] += $ev->ns;
            if ($ev->ns > $buckets[$key]['maxNs']) {
                $buckets[$key]['maxNs'] = $ev->ns;
            }
            $buckets[$key]['totalAlloc'] += $ev->alloc;
        }

        $groups = [];
        foreach ($buckets as $b) {
            $isControl = self::isControlStatement($b['normalized']);
            $maxPerProc = 0;
            $maxVarying = 0;
            foreach ($b['perProc'] as $proc) {
                $maxPerProc = max($maxPerProc, $proc['count']);
                if (!$proc['identical'] && $proc['count'] > $maxVarying) {
                    $maxVarying = $proc['count'];
                    $b['sample'] = $proc['sample'];
                }
            }
            $identicalRaw = !$isControl && $maxPerProc >= 2 && $maxVarying < min($nPlusOneThreshold, $maxPerProc);

            $plan = null !== $b['planId'] ? ($sqlPlans[$b['planId']] ?? null) : null;
            $planSample = $b['planSample'] ?? $b['sample'];
            $actionablePlan = null !== $plan && $plan->isActionable($planSample, $b['count'], $b['maxNs']);
            if ($actionablePlan && null !== $b['planSample']) {
                $b['sample'] = $b['planSample'];
            }

            if (!$isControl && $maxPerProc >= $nPlusOneThreshold) {
                $severity = SqlGroup::SEVERITY_N_PLUS_ONE;
            } elseif (!$b['async'] && $b['maxNs'] >= $slowQueryNs) {
                $severity = SqlGroup::SEVERITY_SLOW;
            } elseif ($actionablePlan) {
                $severity = SqlGroup::SEVERITY_PLAN;
            } elseif (!$isControl && $maxPerProc >= 2) {
                $severity = SqlGroup::SEVERITY_DUP;
            } else {
                $severity = SqlGroup::SEVERITY_OK;
            }

            $nodeId = -1;
            if ([] !== $b['nodeNs']) {
                arsort($b['nodeNs'], \SORT_NUMERIC);
                $nodeId = (int) array_key_first($b['nodeNs']);
            }

            $groups[] = new SqlGroup(
                normalizedSql: $b['normalized'],
                sampleSql: $b['sample'],
                caller: $b['caller'],
                file: $b['file'],
                line: $b['line'],
                count: $b['count'],
                totalNs: $b['totalNs'],
                maxNs: $b['maxNs'],
                totalAlloc: $b['totalAlloc'],
                severity: $severity,
                identicalRaw: $identicalRaw,
                driver: $b['driver'],
                async: $b['async'],
                nodeId: $nodeId,
                plan: $plan,
            );
        }

        usort($groups, static function (SqlGroup $a, SqlGroup $b): int {
            $rank = static fn (string $s): int => match ($s) {
                SqlGroup::SEVERITY_N_PLUS_ONE => 0,
                SqlGroup::SEVERITY_SLOW => 1,
                SqlGroup::SEVERITY_PLAN => 2,
                SqlGroup::SEVERITY_DUP => 3,
                default => 4,
            };

            return ($rank($a->severity) <=> $rank($b->severity))
                ?: ($b->totalNs <=> $a->totalNs)
                ?: ($b->count <=> $a->count);
        });

        return $groups;
    }
}
