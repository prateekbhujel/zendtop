<?php

declare(strict_types=1);

namespace ZendTop\Profile;

use ZendTop\Export\MarkdownDiffExporter;
use ZendTop\Format;
use ZendTop\Sql\QueryNormalizer;
use ZendTop\Sql\UrlNormalizer;

final class ProfileChecker
{
    /**
     * Evaluates performance budgets against a single profile or regressions against a baseline.
     *
     * @param array{
     *     no_n1?: bool,
     *     no_http_loops?: bool,
     *     no_full_scans?: bool,
     *     max_sql?: int,
     *     max_http?: int,
     *     max_mem_bytes?: int,
     *     max_wall_ns?: int,
     *     no_new_n1?: bool,
     *     no_new_http_loops?: bool,
     *     max_sql_delta?: array{kind: 'abs', value: int}|array{kind: 'pct', value: float},
     *     max_http_delta?: array{kind: 'abs', value: int}|array{kind: 'pct', value: float},
     *     max_mem_delta?: array{kind: 'abs', value: int}|array{kind: 'pct', value: float},
     *     max_wall_delta?: array{kind: 'abs', value: int}|array{kind: 'pct', value: float},
     *     exclude_files?: list<string>,
     *     only_under?: list<string>,
     *     filter_cwd?: string,
     *     verbose?: bool,
     * } $rules
     *
     * @return array{
     *     passed: bool,
     *     checks: list<array{name: string, passed: bool, actual: string, limit: string}>,
     *     notes: list<string>,
     *     offenders: list<string>,
     * }
     */
    public static function evaluate(Profile $target, array $rules, ?Profile $baseline = null): array
    {
        $checks = [];
        $offenders = [];
        $notes = [];
        $excludeFiles = array_values(array_filter($rules['exclude_files'] ?? [], static fn (string $v): bool => '' !== trim($v)));
        $onlyUnder = array_values(array_filter($rules['only_under'] ?? [], static fn (string $v): bool => '' !== trim($v)));
        $hasFileFilter = [] !== $excludeFiles || [] !== $onlyUnder;
        $filterCwd = isset($rules['filter_cwd']) && '' !== $rules['filter_cwd'] ? $rules['filter_cwd'] : (getcwd() ?: null);

        $filteredSql = [];
        $filteredHttp = [];
        $filteredSqlGroups = [];
        $filteredHttpGroups = [];

        foreach (['target' => $target, 'baseline' => $baseline] as $side => $profile) {
            if (null === $profile) {
                continue;
            }
            if ($profile->wallNs <= 0 && $profile->peakMemBytes <= 0 && !$profile->nodes && !$profile->sqlEvents && !$profile->httpEvents && !$profile->redisEvents) {
                throw new \RuntimeException(sprintf('Empty %s profile "%s".', $side, $profile->sourcePath));
            }
            if ($hasFileFilter) {
                $keptSql = array_values(array_filter(
                    $profile->sqlEvents,
                    static fn (SqlEvent $ev): bool => self::matchesFileFilter($ev->file, $excludeFiles, $onlyUnder, $filterCwd),
                ));
                $keptHttp = array_values(array_filter(
                    $profile->httpEvents,
                    static fn (HttpEvent $ev): bool => self::matchesFileFilter($ev->file, $excludeFiles, $onlyUnder, $filterCwd),
                ));
                $filteredSql[$side] = $keptSql;
                $filteredHttp[$side] = $keptHttp;
                $filteredSqlGroups[$side] = QueryNormalizer::analyze($keptSql, sqlPlans: $profile->sqlPlans);
                $filteredHttpGroups[$side] = UrlNormalizer::analyze($keptHttp);

                $droppedSqlByFilter = \count($profile->sqlEvents) - \count($keptSql);
                $droppedHttpByFilter = \count($profile->httpEvents) - \count($keptHttp);
                if ($droppedSqlByFilter > 0 || $droppedHttpByFilter > 0) {
                    $excludedParts = [];
                    if ($droppedSqlByFilter > 0) {
                        $excludedParts[] = sprintf('%d SQL', $droppedSqlByFilter);
                    }
                    if ($droppedHttpByFilter > 0) {
                        $excludedParts[] = sprintf('%d HTTP', $droppedHttpByFilter);
                    }
                    $notes[] = sprintf(
                        'File filter excluded %s %s on %s profile.',
                        implode(' and ', $excludedParts),
                        1 === ($droppedSqlByFilter + $droppedHttpByFilter) ? 'event' : 'events',
                        $side,
                    );
                }
            } else {
                $filteredSql[$side] = $profile->sqlEvents;
                $filteredHttp[$side] = $profile->httpEvents;
                $filteredSqlGroups[$side] = $profile->sqlGroups();
                $filteredHttpGroups[$side] = $profile->httpGroups();
            }
            if ($profile->sqlDropped || $profile->httpDropped || $profile->redisDropped || $profile->nodesDropped) {
                $redisPart = $profile->redisDropped ? sprintf(', %d Redis', $profile->redisDropped) : '';
                $notes[] = sprintf(
                    'Partial capture on %s profile: dropped %d SQL, %d HTTP%s, and %d call nodes.',
                    $side,
                    $profile->sqlDropped,
                    $profile->httpDropped,
                    $redisPart,
                    $profile->nodesDropped,
                );
            }
            if ('sampled' === $profile->peakMemMode && (isset($rules['max_mem_bytes']) || isset($rules['max_mem_delta']))) {
                $notes[] = sprintf(
                    'Peak memory on %s profile was sampled at call boundaries (worker mode); short allocations can be missed.',
                    $side,
                );
            }
            if ($profile->hasUntracedProcesses() && (
                !empty($rules['no_n1']) || !empty($rules['no_new_n1'])
                || !empty($rules['no_http_loops']) || !empty($rules['no_new_http_loops'])
                || !empty($rules['no_full_scans'])
                || isset($rules['max_sql']) || isset($rules['max_sql_delta'])
                || isset($rules['max_http']) || isset($rules['max_http_delta'])
            )) {
                $notes[] = $profile->sampleOnly
                    ? sprintf(
                        'Sample-only capture on %s profile does not trace SQL, HTTP, or Redis calls; run without --sample-only for I/O checks.',
                        $side,
                    )
                    : sprintf(
                        'Mixed capture on %s profile includes sample-only processes that did not trace SQL, HTTP, or Redis calls; run without --sample-only for I/O checks.',
                        $side,
                    );
            }
        }

        foreach (['no_n1' => 'no_new_n1', 'no_http_loops' => 'no_new_http_loops'] as $absolute => $delta) {
            $compare = null !== $baseline && !empty($rules[$delta]);
            if (empty($rules[$absolute]) && !$compare) {
                continue;
            }

            $sql = 'no_n1' === $absolute;
            $name = $sql ? 'SQL N+1' : 'HTTP loops';
            $groups = self::loopsFromGroups($sql ? $filteredSqlGroups['target'] : $filteredHttpGroups['target'], $sql);
            $partial = self::incomplete($target, $sql);
            if (!empty($rules[$absolute])) {
                $checks[] = self::loopCheck($name, \count($groups), $partial);
            }
            if ($compare) {
                $baseGroups = self::loopsFromGroups($sql ? $filteredSqlGroups['baseline'] : $filteredHttpGroups['baseline'], $sql);
                $new = self::newLoops($groups, $baseGroups, $target, $baseline);
                $checks[] = self::loopCheck($name.' delta', \count($new), $partial || self::incomplete($baseline, $sql), true);
                if (empty($rules[$absolute])) {
                    $groups = $new;
                }
            }
            $verbose = !empty($rules['verbose']);
            foreach (\array_slice($groups, 0, 5) as $group) {
                $node = $target->resolveEventNode($group->nodeId, $group->caller);
                $path = $target->callPathForNode($node);
                $via = \count($path) > 1 ? ' ('.implode(' -> ', \array_slice($path, -3)).')' : '';
                $rawSubject = $group instanceof SqlGroup ? $group->normalizedSql : $group->normalizedUrl;
                $offenders[] = sprintf(
                    '[%s] %dx (%s) at %s%s: %s',
                    $sql ? 'N+1' : 'HTTP LOOP',
                    $group->count,
                    Format::ns($group instanceof SqlGroup ? $group->totalNs : $group->wallNs()),
                    $group->tableLocation(),
                    $via,
                    self::formatSqlSnippet($rawSubject, $verbose),
                );
            }
        }

        // A dropped node or sample-only mode skips driver hooks, even if no event drops were counted.
        $missingIo = $target->nodesDropped > 0 || $target->hasUntracedProcesses();
        $missingSql = $missingIo || ($hasFileFilter && ($target->sqlDropped > 0 || $target->totalSql !== \count($target->sqlEvents)));
        $missingHttp = $missingIo || ($hasFileFilter && ($target->httpDropped > 0 || $target->totalHttp !== \count($target->httpEvents)));
        $targetSql = $hasFileFilter ? \count($filteredSql['target']) : ($target->totalSql + $target->sqlDropped);
        $targetHttp = $hasFileFilter ? \count($filteredHttp['target']) : ($target->totalHttp + $target->httpDropped);

        if (!empty($rules['no_full_scans'])) {
            $missingRead = self::findMissingReadPlan($filteredSql['target'], $target->sqlPlans);
            $truncatedPlan = self::findTruncatedPlan($filteredSql['target'], $target->sqlPlans);
            $scanPartial = $missingIo || $target->sqlDropped > 0
                || $target->totalSql !== \count($target->sqlEvents)
                || null !== $missingRead
                || null !== $truncatedPlan;
            if (null !== $missingRead) {
                $notes[] = self::describeMissingReadPlan($target, $missingRead);
            }
            if (null !== $truncatedPlan) {
                $notes[] = self::describeTruncatedPlan($truncatedPlan);
            }
            if ($target->totalSql !== \count($target->sqlEvents) && 0 === $target->sqlDropped && !$missingIo) {
                $notes[] = sprintf(
                    'SQL full scans check saw %d recorded SQL events out of %d total.',
                    \count($target->sqlEvents),
                    $target->totalSql,
                );
            }
            $scanGroups = [];
            foreach ($filteredSqlGroups['target'] as $g) {
                if ($g->hasActionablePlan() && null !== $g->plan && ($g->plan->hasFullScan() || $g->plan->hasSubqueryProblem())) {
                    $scanGroups[] = $g;
                }
            }
            $checks[] = [
                'name' => 'SQL full scans',
                'passed' => !$scanPartial && [] === $scanGroups,
                'actual' => $scanPartial ? 'incomplete' : (0 === \count($scanGroups) ? '0' : (string) \count($scanGroups)),
                'limit' => '0',
            ];
            $verbose = !empty($rules['verbose']);
            foreach (\array_slice($scanGroups, 0, 5) as $g) {
                $entry = sprintf(
                    '[%s] %s at %s: %s',
                    $g->plan?->primaryBadge() ?? 'SCAN',
                    $g->plan?->headline() ?? 'full table scan',
                    $g->tableLocation(),
                    self::formatSqlSnippet($g->normalizedSql, $verbose),
                );
                $step = $g->plan?->offendingStep();
                if (null !== $step) {
                    $entry .= "\nPlan: ".$step;
                }
                $offenders[] = $entry;
            }
        }

        if (isset($rules['max_sql'])) {
            $ok = $targetSql <= $rules['max_sql'];
            $checks[] = [
                'name' => 'SQL queries',
                'passed' => !$missingSql && $ok,
                'actual' => $missingSql ? 'incomplete' : Format::count($targetSql),
                'limit' => '<= '.Format::count($rules['max_sql']),
            ];
        }

        if (isset($rules['max_http'])) {
            $ok = $targetHttp <= $rules['max_http'];
            $checks[] = [
                'name' => 'HTTP calls',
                'passed' => !$missingHttp && $ok,
                'actual' => $missingHttp ? 'incomplete' : Format::count($targetHttp),
                'limit' => '<= '.Format::count($rules['max_http']),
            ];
        }

        if (isset($rules['max_mem_bytes'])) {
            $sampled = 'sampled' === $target->peakMemMode;
            $ok = !$sampled && $target->peakMemBytes <= $rules['max_mem_bytes'];
            $actual = Format::bytes($target->peakMemBytes);
            $limit = Format::bytes($rules['max_mem_bytes']);
            if ($sampled) {
                $actual .= ' (sampled)';
            } elseif (!$ok && $actual === $limit) {
                $actual .= sprintf(' (+%s)', Format::bytes($target->peakMemBytes - $rules['max_mem_bytes']));
            }
            $checks[] = [
                'name' => 'Peak memory',
                'passed' => $ok,
                'actual' => $actual,
                'limit' => '<= '.$limit,
            ];
        }

        if (isset($rules['max_wall_ns'])) {
            $ok = $target->wallNs <= $rules['max_wall_ns'];
            $actual = Format::ns($target->wallNs);
            $limit = Format::ns($rules['max_wall_ns']);
            if (!$ok && $actual === $limit) {
                $actual .= sprintf(' (+%s)', Format::ns($target->wallNs - $rules['max_wall_ns']));
            }
            $checks[] = [
                'name' => 'Wall time',
                'passed' => $ok,
                'actual' => $actual,
                'limit' => '<= '.$limit,
            ];
        }

        if (null !== $baseline) {
            $baseMissingIo = $baseline->nodesDropped > 0 || $baseline->hasUntracedProcesses();
            $baseMissingSql = $baseMissingIo || ($hasFileFilter && ($baseline->sqlDropped > 0 || $baseline->totalSql !== \count($baseline->sqlEvents)));
            $baseMissingHttp = $baseMissingIo || ($hasFileFilter && ($baseline->httpDropped > 0 || $baseline->totalHttp !== \count($baseline->httpEvents)));
            $baseSql = $hasFileFilter ? \count($filteredSql['baseline']) : ($baseline->totalSql + $baseline->sqlDropped);
            $baseHttp = $hasFileFilter ? \count($filteredHttp['baseline']) : ($baseline->totalHttp + $baseline->httpDropped);

            if (isset($rules['max_sql_delta'])) {
                $checks[] = self::evalDelta(
                    'SQL queries delta',
                    $baseSql,
                    $targetSql,
                    $rules['max_sql_delta'],
                    static fn (int $v): string => Format::count($v),
                    static fn (int $d): string => ($d > 0 ? '+' : '').Format::count($d),
                    $missingSql || $baseMissingSql,
                );
            }

            if (isset($rules['max_http_delta'])) {
                $checks[] = self::evalDelta(
                    'HTTP calls delta',
                    $baseHttp,
                    $targetHttp,
                    $rules['max_http_delta'],
                    static fn (int $v): string => Format::count($v),
                    static fn (int $d): string => ($d > 0 ? '+' : '').Format::count($d),
                    $missingHttp || $baseMissingHttp,
                );
            }

            if (isset($rules['max_mem_delta'])) {
                $checks[] = self::evalDelta(
                    'Peak memory delta',
                    $baseline->peakMemBytes,
                    $target->peakMemBytes,
                    $rules['max_mem_delta'],
                    static fn (int $v): string => Format::bytes($v),
                    static fn (int $d): string => Format::signedBytes($d),
                    'sampled' === $target->peakMemMode || 'sampled' === $baseline->peakMemMode,
                    'sampled',
                );
            }

            if (isset($rules['max_wall_delta'])) {
                $checks[] = self::evalDelta(
                    'Wall time delta',
                    $baseline->wallNs,
                    $target->wallNs,
                    $rules['max_wall_delta'],
                    static fn (int $v): string => Format::ns($v),
                    static fn (int $d): string => ($d > 0 ? '+' : '').Format::ns($d),
                );
            }
        }

        $passed = true;
        foreach ($checks as $c) {
            if (!$c['passed']) {
                $passed = false;
                break;
            }
        }

        return [
            'passed' => $passed,
            'checks' => $checks,
            'notes' => $notes,
            'offenders' => $offenders,
        ];
    }

    /**
     * @param array{passed: bool, checks: list<array{name: string, passed: bool, actual: string, limit: string}>, notes: list<string>, offenders: list<string>} $result
     */
    public static function formatText(Profile $target, array $result, ?Profile $baseline = null): string
    {
        $status = $result['passed'] ? 'PASS' : 'FAIL';
        $header = null !== $baseline
            ? sprintf('zendtop check [%s] - %s vs %s', $status, $baseline->displayScript(), $target->displayScript())
            : sprintf('zendtop check [%s] - %s', $status, $target->displayScript());

        $lines = [$header];
        foreach ($result['notes'] as $note) {
            $lines[] = '  Note: '.$note;
        }
        foreach ($result['checks'] as $c) {
            $lines[] = sprintf(
                '  [%s] %-18s %-28s (limit %s)',
                $c['passed'] ? 'PASS' : 'FAIL',
                $c['name'],
                $c['actual'],
                $c['limit'],
            );
        }
        if ([] !== $result['offenders']) {
            $lines[] = '';
            $lines[] = 'Offending callsites:';
            foreach ($result['offenders'] as $line) {
                $parts = explode("\n", $line);
                $lines[] = '  - '.$parts[0];
                for ($i = 1, $n = \count($parts); $i < $n; $i++) {
                    $lines[] = '    '.$parts[$i];
                }
            }
        }

        return implode("\n", $lines)."\n";
    }

    /**
     * @param array{passed: bool, checks: list<array{name: string, passed: bool, actual: string, limit: string}>, notes: list<string>, offenders: list<string>} $result
     */
    public static function formatMarkdown(Profile $target, array $result, ?Profile $baseline = null): string
    {
        $status = $result['passed'] ? 'PASS' : 'FAIL';
        $lines = [
            "### zendtop check: {$status}",
            '',
            null !== $baseline
                ? sprintf('Compared %s vs %s on PHP %s.', MarkdownDiffExporter::inlineCode($baseline->displayScript()), MarkdownDiffExporter::inlineCode($target->displayScript()), Format::sanitizeText($target->phpVersion))
                : sprintf('Checked %s on PHP %s.', MarkdownDiffExporter::inlineCode($target->displayScript()), Format::sanitizeText($target->phpVersion)),
            '',
        ];

        foreach ($result['notes'] as $note) {
            $lines[] = '> '.$note;
            $lines[] = '';
        }

        $lines[] = '| Status | Check | Actual | Limit |';
        $lines[] = '| :--- | :--- | ---: | ---: |';
        foreach ($result['checks'] as $c) {
            $lines[] = sprintf(
                '| **%s** | %s | %s | %s |',
                $c['passed'] ? 'PASS' : 'FAIL',
                $c['name'],
                $c['actual'],
                $c['limit'],
            );
        }

        if ([] !== $result['offenders']) {
            $lines[] = '';
            $lines[] = '#### Offending callsites';
            $lines[] = '';
            foreach ($result['offenders'] as $line) {
                $parts = explode("\n", $line);
                $lines[] = '- '.MarkdownDiffExporter::inlineCode($parts[0]);
                for ($i = 1, $n = \count($parts); $i < $n; $i++) {
                    $lines[] = '  - '.MarkdownDiffExporter::inlineCode($parts[$i]);
                }
            }
        }

        return implode("\n", $lines)."\n";
    }

    public static function parseNonNegativeInt(string $raw): ?int
    {
        $raw = trim($raw);
        if (1 !== preg_match('/^\d+$/D', $raw)) {
            return null;
        }
        $trimmed = ltrim($raw, '0');
        if ('' === $trimmed) {
            return 0;
        }
        $max = (string) \PHP_INT_MAX;
        if (\strlen($trimmed) > \strlen($max) || (\strlen($trimmed) === \strlen($max) && strcmp($trimmed, $max) > 0)) {
            return null;
        }

        return (int) $trimmed;
    }

    public static function parseBytes(string $raw): ?int
    {
        $raw = trim($raw);
        if (1 !== preg_match('/^(\d+(?:\.\d+)?)\s*(b|k|kb|kib|m|mb|mib|g|gb|gib)?$/i', $raw, $m)) {
            return null;
        }
        $num = (float) $m[1];
        $unit = strtolower($m[2] ?? 'b');
        $mult = match ($unit) {
            'b' => 1.0,
            'k', 'kb', 'kib' => 1024.0,
            'm', 'mb', 'mib' => 1024.0 * 1024.0,
            'g', 'gb', 'gib' => 1024.0 * 1024.0 * 1024.0,
            default => 1.0,
        };
        $bytes = $num * $mult;
        if (!is_finite($bytes) || $bytes >= (float) \PHP_INT_MAX) {
            return null;
        }

        return (int) round($bytes);
    }

    public static function parseDurationNs(string $raw): ?int
    {
        $raw = trim($raw);
        if (1 !== preg_match('/^(\d+(?:\.\d+)?)\s*(ns|us|ms|s)$/i', $raw, $m)) {
            return null;
        }
        $num = (float) $m[1];
        $mult = match (strtolower($m[2])) {
            'ns' => 1.0,
            'us' => 1_000.0,
            'ms' => 1_000_000.0,
            's' => 1_000_000_000.0,
            default => 1.0,
        };
        $ns = $num * $mult;
        if (!is_finite($ns) || $ns >= (float) \PHP_INT_MAX) {
            return null;
        }

        return (int) round($ns);
    }

    /**
     * @param callable(string): ?int $absParser
     * @return array{kind: 'abs', value: int}|array{kind: 'pct', value: float}|null
     */
    public static function parseDelta(string $raw, callable $absParser): ?array
    {
        $raw = trim($raw);
        if (str_ends_with($raw, '%')) {
            $numStr = trim(substr($raw, 0, -1));
            if (1 !== preg_match('/^\d+(?:\.\d+)?$/', $numStr)) {
                return null;
            }
            $pct = (float) $numStr;
            if (!is_finite($pct) || $pct > 1_000_000.0) {
                return null;
            }

            return ['kind' => 'pct', 'value' => $pct];
        }

        $abs = $absParser($raw);
        if (null === $abs) {
            return null;
        }

        return ['kind' => 'abs', 'value' => $abs];
    }

    /**
     * @param array{kind: 'abs', value: int}|array{kind: 'pct', value: float} $spec
     * @param callable(int): string                                           $fmtVal
     * @param callable(int): string                                           $fmtDelta
     * @return array{name: string, passed: bool, actual: string, limit: string}
     */
    private static function evalDelta(
        string $name,
        int $before,
        int $after,
        array $spec,
        callable $fmtVal,
        callable $fmtDelta,
        bool $incomplete = false,
        string $incompleteLabel = 'incomplete',
    ): array {
        $delta = $after - $before;
        if ('pct' === $spec['kind']) {
            $allowed = $before > 0 ? ($before * ($spec['value'] / 100.0)) : 0.0;
            $ok = $delta <= $allowed + 1e-9;
            $limit = sprintf('<= +%s%%', rtrim(rtrim(sprintf('%.2f', $spec['value']), '0'), '.'));
            $pct = Format::deltaPct($before, $after);
            if (!$ok && $before > 0 && (float) $pct <= round($spec['value'], 2)) {
                $pct .= sprintf(', +%s over', $fmtVal($delta - (int) floor($allowed + 1e-9)));
            }
            $actual = sprintf('%s -> %s (%s)', $fmtVal($before), $fmtVal($after), $pct);
        } else {
            $max = $spec['value'];
            $ok = $delta <= $max;
            $limit = '<= +'.$fmtVal($max);
            $fmtD = $fmtDelta($delta);
            if (!$ok && $fmtD === '+'.$fmtVal($max)) {
                $fmtD .= sprintf(' (+%s over)', $fmtVal($delta - $max));
            }
            $actual = sprintf('%s -> %s (%s)', $fmtVal($before), $fmtVal($after), $fmtD);
        }

        return [
            'name' => $name,
            'passed' => !$incomplete && $ok,
            'actual' => $incomplete ? $incompleteLabel : $actual,
            'limit' => $limit,
        ];
    }

    /**
     * @param list<SqlEvent>              $events
     * @param array<int, \ZendTop\Sql\SqlPlan> $sqlPlans
     * @return array{count: int, first: SqlEvent}|null
     */
    private static function findMissingReadPlan(array $events, array $sqlPlans): ?array
    {
        // One group can mix indexed lookups with reads that reached the plan cap.
        $count = 0;
        $first = null;
        foreach ($events as $event) {
            if (null !== $event->planId && isset($sqlPlans[$event->planId])) {
                continue;
            }
            $sql = QueryNormalizer::normalize($event->sql, $event->driver);
            if (1 === preg_match('/^\s*(?:SELECT|WITH)\b/i', $sql)) {
                $count++;
                $first ??= $event;
            }
        }

        return null !== $first ? ['count' => $count, 'first' => $first] : null;
    }

    /**
     * @param list<SqlEvent>              $events
     * @param array<int, \ZendTop\Sql\SqlPlan> $sqlPlans
     * @return array{count: int, first: SqlEvent}|null
     */
    private static function findTruncatedPlan(array $events, array $sqlPlans): ?array
    {
        $count = 0;
        $first = null;
        foreach ($events as $event) {
            if (null === $event->planId) {
                continue;
            }
            $plan = $sqlPlans[$event->planId] ?? null;
            if (null !== $plan && $plan->truncated) {
                $count++;
                $first ??= $event;
            }
        }

        return null !== $first ? ['count' => $count, 'first' => $first] : null;
    }

    /**
     * @param array{count: int, first: SqlEvent} $info
     */
    private static function describeMissingReadPlan(Profile $profile, array $info): string
    {
        $count = $info['count'];
        $first = $info['first'];
        $planCount = \count($profile->sqlPlans);
        if (\strlen($first->sql) > 8192) {
            $reason = 'query exceeded 8 KB EXPLAIN limit';
        } elseif ($planCount >= 32) {
            $reason = '32-plan capture cap reached';
        } elseif (0 === $planCount) {
            $reason = 'no EXPLAIN plans captured (run without --no-explain or check driver/authorizer)';
        } else {
            $reason = 'EXPLAIN skipped or failed for query (e.g. opaque parameter, authorizer, or unsupported read)';
        }

        return sprintf(
            'SQL full scans check missed EXPLAIN %s for %d read %s (%s; first at %s: %s).',
            1 === $count ? 'plan' : 'plans',
            $count,
            1 === $count ? 'query' : 'queries',
            $reason,
            self::formatEventLocation($first),
            Format::truncate(Format::sanitizeText(QueryNormalizer::normalize($first->sql, $first->driver)), 80),
        );
    }

    /**
     * @param array{count: int, first: SqlEvent} $info
     */
    private static function describeTruncatedPlan(array $info): string
    {
        $count = $info['count'];
        $first = $info['first'];

        return sprintf(
            'SQL full scans check could not inspect %d %s with execution plans nested deeper than the analyzer limit (first at %s: %s).',
            $count,
            1 === $count ? 'query' : 'queries',
            self::formatEventLocation($first),
            Format::truncate(Format::sanitizeText(QueryNormalizer::normalize($first->sql, $first->driver)), 80),
        );
    }

    private static function formatSqlSnippet(string $sql, bool $verbose): string
    {
        $clean = trim((string) preg_replace('/\s+/', ' ', Format::sanitizeText($sql)));

        return $verbose ? $clean : Format::truncate($clean, 160);
    }

    private static function formatEventLocation(SqlEvent $event): string
    {
        if ('' !== $event->file && $event->line > 0) {
            return Format::sanitizeText(basename($event->file)).':'.$event->line;
        }
        if ('' !== $event->caller) {
            return Format::sanitizeText($event->caller);
        }

        return 'unknown';
    }

    private static function incomplete(Profile $p, bool $sql): bool
    {
        $events = $sql ? $p->sqlEvents : $p->httpEvents;

        return $p->hasUntracedProcesses()
            || $p->nodesDropped > 0
            || ($sql ? $p->sqlDropped : $p->httpDropped) > 0
            || ($sql ? $p->totalSql : $p->totalHttp) !== \count($events)
            || ($p->processes > 1 && \in_array(null, array_column($events, 'process'), true));
    }

    /** @return array{name: string, passed: bool, actual: string, limit: string} */
    private static function loopCheck(string $name, int $count, bool $partial, bool $new = false): array
    {
        return [
            'name' => $name,
            'passed' => !$partial && 0 === $count,
            'actual' => $partial ? 'incomplete' : $count.($new ? ' new' : ''),
            'limit' => '0',
        ];
    }

    /**
     * @param list<SqlGroup|HttpGroup> $groups
     * @return array<int, SqlGroup|HttpGroup>
     */
    private static function loopsFromGroups(array $groups, bool $sql): array
    {
        return $sql
            ? array_filter($groups, static fn (SqlGroup|HttpGroup $g) => $g instanceof SqlGroup && SqlGroup::SEVERITY_N_PLUS_ONE === $g->severity && !$g->identicalRaw)
            : array_filter($groups, static fn (SqlGroup|HttpGroup $g) => $g instanceof HttpGroup && HttpGroup::SEVERITY_N_PLUS_ONE === $g->severity);
    }

    /**
     * Returns whether an event's source file passes optional only-under and exclude-file filters.
     *
     * @param list<string> $excludeFiles
     * @param list<string> $onlyUnder
     */
    public static function matchesFileFilter(string $eventFile, array $excludeFiles, array $onlyUnder, ?string $cwd = null): bool
    {
        $normFile = self::normalizePath($eventFile);
        $realFile = '' !== $eventFile ? @realpath($eventFile) : false;
        $fileCandidates = '' !== $normFile ? [$normFile] : [];
        if (\is_string($realFile) && '' !== $realFile) {
            $normReal = self::normalizePath($realFile);
            if (!\in_array($normReal, $fileCandidates, true)) {
                $fileCandidates[] = $normReal;
            }
        }

        $baseCwd = null !== $cwd && '' !== $cwd ? self::normalizePath($cwd) : null;
        $realCwd = null !== $cwd && '' !== $cwd ? @realpath($cwd) : false;
        $cwdCandidates = null !== $baseCwd ? [rtrim($baseCwd, '/')] : [];
        if (\is_string($realCwd) && '' !== $realCwd) {
            $normRealCwd = rtrim(self::normalizePath($realCwd), '/');
            if (!\in_array($normRealCwd, $cwdCandidates, true)) {
                $cwdCandidates[] = $normRealCwd;
            }
        }

        $ci = 'Windows' === \PHP_OS_FAMILY;
        $startsWith = static fn (string $haystack, string $prefix): bool => $ci
            ? str_starts_with(strtolower($haystack), strtolower($prefix))
            : str_starts_with($haystack, $prefix);
        $endsWith = static fn (string $haystack, string $suffix): bool => $ci
            ? str_ends_with(strtolower($haystack), strtolower($suffix))
            : str_ends_with($haystack, $suffix);
        $equals = static fn (string $a, string $b): bool => $ci ? 0 === strcasecmp($a, $b) : $a === $b;

        if ([] !== $onlyUnder) {
            if ([] === $fileCandidates) {
                return false;
            }
            $fileInCwd = false;
            foreach ($fileCandidates as $cand) {
                foreach ($cwdCandidates as $cw) {
                    if ($startsWith($cand, $cw.'/')) {
                        $fileInCwd = true;
                        break 2;
                    }
                }
            }
            $matchedDir = false;
            foreach ($onlyUnder as $rawDir) {
                $dir = rtrim(self::normalizePath(trim($rawDir)), '/');
                if ('' === $dir) {
                    continue;
                }
                $isAbs = self::isAbsolutePath($dir);
                if ($isAbs) {
                    $prefixes = [$dir.'/'];
                    $realDir = @realpath($rawDir);
                    if (\is_string($realDir) && '' !== $realDir) {
                        $prefixes[] = rtrim(self::normalizePath($realDir), '/').'/';
                    }
                    foreach ($fileCandidates as $cand) {
                        foreach ($prefixes as $prefix) {
                            if ($startsWith($cand, $prefix)) {
                                $matchedDir = true;
                                break 3;
                            }
                        }
                    }
                    continue;
                }

                $rel = ltrim(preg_replace('#^(?:\./)+#', '', $dir) ?? $dir, '/');
                if ('' === $rel) {
                    continue;
                }
                $localAbs = null !== $baseCwd ? rtrim($baseCwd, '/').'/'.$rel : null;
                if (null !== $localAbs && is_dir($localAbs)) {
                    $prefixes = [$localAbs.'/'];
                    $realDir = @realpath($localAbs);
                    if (\is_string($realDir) && '' !== $realDir) {
                        $prefixes[] = rtrim(self::normalizePath($realDir), '/').'/';
                    }
                    foreach ($fileCandidates as $cand) {
                        foreach ($prefixes as $prefix) {
                            if ($startsWith($cand, $prefix)) {
                                $matchedDir = true;
                                break 3;
                            }
                        }
                    }
                    if ($fileInCwd) {
                        continue;
                    }
                }

                $allowsVendor = str_contains(strtolower($rel), 'vendor');
                foreach ($fileCandidates as $cand) {
                    $lc = strtolower($cand);
                    if (!$allowsVendor && (str_contains($lc, '/vendor/') || str_starts_with($lc, 'vendor/'))) {
                        continue;
                    }
                    $hay = '/'.ltrim($cand, '/');
                    $needle = '/'.$rel.'/';
                    if ($ci ? str_contains(strtolower($hay), strtolower($needle)) : str_contains($hay, $needle)) {
                        $matchedDir = true;
                        break 2;
                    }
                }
            }
            if (!$matchedDir) {
                return false;
            }
        }

        if ([] !== $excludeFiles && [] !== $fileCandidates) {
            $relCandidates = [];
            foreach ($fileCandidates as $cand) {
                foreach ($cwdCandidates as $cw) {
                    if ($startsWith($cand, $cw.'/')) {
                        $relCandidates[] = substr($cand, \strlen($cw) + 1);
                    }
                }
            }

            foreach ($excludeFiles as $rawPat) {
                $pat = self::normalizePath(trim($rawPat));
                $pat = preg_replace('#^(?:\./)+#', '', $pat) ?? $pat;
                if ('' === $pat) {
                    continue;
                }
                $hasWildcard = str_contains($pat, '*') || str_contains($pat, '?');
                if ($hasWildcard) {
                    $regex = self::globToRegex($pat, $ci);
                    $hasSlash = str_contains($pat, '/');
                    foreach ($fileCandidates as $cand) {
                        if (1 === preg_match($regex, $cand)) {
                            return false;
                        }
                        if (!$hasSlash && 1 === preg_match($regex, basename($cand))) {
                            return false;
                        }
                    }
                    if ($hasSlash) {
                        foreach ($relCandidates as $relCand) {
                            if (1 === preg_match($regex, $relCand)) {
                                return false;
                            }
                        }
                        if (!self::isAbsolutePath($pat)) {
                            $suffixRegex = self::globToRegex('**/'.$pat, $ci);
                            foreach ($fileCandidates as $cand) {
                                if (1 === preg_match($suffixRegex, $cand)) {
                                    return false;
                                }
                            }
                        }
                    }
                    continue;
                }

                $exactTargets = [$pat];
                if (self::isAbsolutePath($pat)) {
                    $realPat = @realpath($rawPat);
                    if (\is_string($realPat) && '' !== $realPat) {
                        $exactTargets[] = self::normalizePath($realPat);
                    }
                    foreach ($fileCandidates as $cand) {
                        foreach ($exactTargets as $target) {
                            if ($equals($cand, $target)) {
                                return false;
                            }
                        }
                    }
                    continue;
                }

                if (null !== $baseCwd) {
                    $resolved = rtrim($baseCwd, '/').'/'.$pat;
                    if (is_file($resolved)) {
                        $exactTargets[] = $resolved;
                        $realPat = @realpath($resolved);
                        if (\is_string($realPat) && '' !== $realPat) {
                            $exactTargets[] = self::normalizePath($realPat);
                        }
                    }
                }
                foreach ($fileCandidates as $cand) {
                    foreach ($exactTargets as $target) {
                        if ($equals($cand, $target)) {
                            return false;
                        }
                    }
                    if ($endsWith($cand, '/'.$pat)) {
                        return false;
                    }
                }
            }
        }

        return true;
    }

    private static function normalizePath(string $path): string
    {
        $norm = str_replace('\\', '/', $path);
        $norm = preg_replace('#/{2,}#', '/', $norm) ?? $norm;

        return $norm;
    }

    private static function isAbsolutePath(string $normPath): bool
    {
        return str_starts_with($normPath, '/') || 1 === preg_match('/^[A-Za-z]:\//', $normPath);
    }

    private static function globToRegex(string $pattern, bool $caseInsensitive): string
    {
        $len = \strlen($pattern);
        $rx = '^';
        for ($i = 0; $i < $len; $i++) {
            $ch = $pattern[$i];
            if ('*' === $ch) {
                if (($i + 1) < $len && '*' === $pattern[$i + 1]) {
                    if (($i + 2) < $len && '/' === $pattern[$i + 2]) {
                        $rx .= '(?:.*/)?';
                        $i += 2;
                    } else {
                        $rx .= '.*';
                        $i++;
                    }
                } else {
                    $rx .= '[^/]*';
                }
            } elseif ('?' === $ch) {
                $rx .= '[^/]';
            } else {
                $rx .= preg_quote($ch, '#');
            }
        }

        return '#'.$rx.'$#'.($caseInsensitive ? 'i' : '');
    }

    /**
     * @param array<int, SqlGroup|HttpGroup> $target
     * @param array<int, SqlGroup|HttpGroup> $baseline
     * @return array<int, SqlGroup|HttpGroup>
     */
    private static function newLoops(array $target, array $baseline, Profile $targetProfile, Profile $baselineProfile): array
    {
        $targetRoot = self::inferProfileRoot($targetProfile);
        $baselineRoot = self::inferProfileRoot($baselineProfile);

        // Match exact lines first. Each remaining baseline site can explain one line move.
        $lines = $remaining = [];
        foreach ($baseline as $group) {
            $key = self::origin($group, $baselineRoot);
            $lines[$key][$group->line] = ($lines[$key][$group->line] ?? 0) + 1;
            $remaining[$key] = ($remaining[$key] ?? 0) + 1;
        }
        foreach ($target as $i => $group) {
            $key = self::origin($group, $targetRoot);
            if (($lines[$key][$group->line] ?? 0) > 0) {
                --$lines[$key][$group->line];
                --$remaining[$key];
                unset($target[$i]);
            }
        }
        foreach ($target as $i => $group) {
            $key = self::origin($group, $targetRoot);
            if (($remaining[$key] ?? 0) > 0) {
                --$remaining[$key];
                unset($target[$i]);
            }
        }

        return $target;
    }

    private static function origin(SqlGroup|HttpGroup $group, ?string $profileRoot = null): string
    {
        $pattern = $group instanceof SqlGroup ? $group->driver."\0".$group->normalizedSql : $group->normalizedUrl;
        $caller = $group->displayCaller();
        // PHP 8.4+ embeds the declaration line in a closure name.
        $caller = preg_replace('/:\d+(?=\})/', '', $caller) ?? $caller;
        $file = self::originFile($group->file, $profileRoot);

        return $pattern."\0".$caller."\0".$file;
    }

    private static function inferProfileRoot(Profile $profile): ?string
    {
        $entry = null;
        if ('' !== $profile->script) {
            $norm = self::normalizePath($profile->script);
            if (self::isAbsolutePath($norm)) {
                $entry = $norm;
            }
        }
        if (null === $entry) {
            foreach ($profile->funcs as $fn) {
                if ('' !== $fn->file && ('{main}' === $fn->name || str_starts_with($fn->name, '{main:'))) {
                    $norm = self::normalizePath($fn->file);
                    if (self::isAbsolutePath($norm)) {
                        $entry = $norm;
                        break;
                    }
                }
            }
        }
        if (null === $entry) {
            return null;
        }

        $root = self::parentDir($entry);
        if (null === $root) {
            return null;
        }

        if (\in_array(strtolower(basename($root)), ['public', 'web', 'www', 'htdocs', 'bin', 'scripts'], true)) {
            $parent = self::parentDir($root);
            if (null !== $parent && self::profileHasFilesUnderParent($profile, $parent, $root)) {
                $root = $parent;
            }
        }

        return $root;
    }

    private static function parentDir(string $normPath): ?string
    {
        $trimmed = rtrim($normPath, '/');
        $pos = strrpos($trimmed, '/');
        if (false === $pos || 0 === $pos) {
            return null;
        }
        $parent = substr($trimmed, 0, $pos);
        if ('' === $parent || 1 === preg_match('/^[A-Za-z]:$/', $parent)) {
            return null;
        }

        return $parent;
    }

    private static function profileHasFilesUnderParent(Profile $profile, string $parent, string $childDir): bool
    {
        $parentPrefix = $parent.'/';
        $childPrefix = $childDir.'/';
        $ci = 1 === preg_match('/^[A-Za-z]:\//', $parentPrefix);
        $starts = static fn (string $path, string $prefix): bool => $ci
            ? str_starts_with(strtolower($path), strtolower($prefix))
            : str_starts_with($path, $prefix);

        foreach ($profile->sqlEvents as $ev) {
            $p = self::normalizePath($ev->file);
            if ('' !== $p && $starts($p, $parentPrefix) && !$starts($p, $childPrefix)) {
                return true;
            }
        }
        foreach ($profile->httpEvents as $ev) {
            $p = self::normalizePath($ev->file);
            if ('' !== $p && $starts($p, $parentPrefix) && !$starts($p, $childPrefix)) {
                return true;
            }
        }
        foreach ($profile->funcs as $fn) {
            $p = self::normalizePath($fn->file);
            if ('' !== $p && $starts($p, $parentPrefix) && !$starts($p, $childPrefix)) {
                return true;
            }
        }

        return false;
    }

    private static function originFile(string $rawFile, ?string $profileRoot): string
    {
        $norm = self::normalizePath(trim($rawFile));
        if ('' === $norm) {
            return '';
        }
        if (!self::isAbsolutePath($norm)) {
            return ltrim(preg_replace('#^(?:\./)+#', '', $norm) ?? $norm, '/');
        }
        if (null !== $profileRoot) {
            $prefix = rtrim($profileRoot, '/').'/';
            $ci = 1 === preg_match('/^[A-Za-z]:\//', $prefix);
            if ($ci ? str_starts_with(strtolower($norm), strtolower($prefix)) : str_starts_with($norm, $prefix)) {
                return substr($norm, \strlen($prefix));
            }
        }

        $segments = array_values(array_filter(explode('/', $norm), static fn (string $s): bool => '' !== $s));
        if ([] !== $segments && 1 === preg_match('/^[A-Za-z]:$/', $segments[0])) {
            array_shift($segments);
        }
        $count = \count($segments);
        if ($count <= 2) {
            return implode('/', $segments);
        }

        static $anchors = [
            'packages' => true,
            'modules' => true,
            'bundles' => true,
            'app' => true,
            'src' => true,
            'lib' => true,
            'tests' => true,
            'public' => true,
            'vendor' => true,
        ];
        for ($i = 0; $i < $count - 1; $i++) {
            if (isset($anchors[strtolower($segments[$i])])) {
                return implode('/', \array_slice($segments, $i));
            }
        }

        return implode('/', \array_slice($segments, -2));
    }
}
