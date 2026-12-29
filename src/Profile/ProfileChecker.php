<?php

declare(strict_types=1);

namespace ZendTop\Profile;

use ZendTop\Export\MarkdownDiffExporter;
use ZendTop\Format;
use ZendTop\Sql\QueryNormalizer;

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

        foreach (['target' => $target, 'baseline' => $baseline] as $side => $profile) {
            if (null === $profile) {
                continue;
            }
            if ($profile->wallNs <= 0 && $profile->peakMemBytes <= 0 && !$profile->nodes && !$profile->sqlEvents && !$profile->httpEvents && !$profile->redisEvents) {
                throw new \RuntimeException(sprintf('Empty %s profile "%s".', $side, $profile->sourcePath));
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
            $groups = self::loops($target, $sql);
            $partial = self::incomplete($target, $sql);
            if (!empty($rules[$absolute])) {
                $checks[] = self::loopCheck($name, \count($groups), $partial);
            }
            if ($compare) {
                $new = self::newLoops($groups, self::loops($baseline, $sql));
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
        $targetSql = $target->totalSql + $target->sqlDropped;
        $targetHttp = $target->totalHttp + $target->httpDropped;

        if (!empty($rules['no_full_scans'])) {
            $missingRead = self::findMissingReadPlan($target);
            $truncatedPlan = self::findTruncatedPlan($target);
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
            foreach ($target->sqlGroups() as $g) {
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
                'passed' => !$missingIo && $ok,
                'actual' => $missingIo ? 'incomplete' : Format::count($targetSql),
                'limit' => '<= '.Format::count($rules['max_sql']),
            ];
        }

        if (isset($rules['max_http'])) {
            $ok = $targetHttp <= $rules['max_http'];
            $checks[] = [
                'name' => 'HTTP calls',
                'passed' => !$missingIo && $ok,
                'actual' => $missingIo ? 'incomplete' : Format::count($targetHttp),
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
            $baseSql = $baseline->totalSql + $baseline->sqlDropped;
            $baseHttp = $baseline->totalHttp + $baseline->httpDropped;

            if (isset($rules['max_sql_delta'])) {
                $checks[] = self::evalDelta(
                    'SQL queries delta',
                    $baseSql,
                    $targetSql,
                    $rules['max_sql_delta'],
                    static fn (int $v): string => Format::count($v),
                    static fn (int $d): string => ($d > 0 ? '+' : '').Format::count($d),
                    $missingIo || $baseline->nodesDropped > 0 || $baseline->hasUntracedProcesses(),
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
                    $missingIo || $baseline->nodesDropped > 0 || $baseline->hasUntracedProcesses(),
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
     * @return array{count: int, first: SqlEvent}|null
     */
    private static function findMissingReadPlan(Profile $profile): ?array
    {
        // One group can mix indexed lookups with reads that reached the plan cap.
        $count = 0;
        $first = null;
        foreach ($profile->sqlEvents as $event) {
            if (null !== $event->planId && isset($profile->sqlPlans[$event->planId])) {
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
     * @return array{count: int, first: SqlEvent}|null
     */
    private static function findTruncatedPlan(Profile $profile): ?array
    {
        $count = 0;
        $first = null;
        foreach ($profile->sqlEvents as $event) {
            if (null === $event->planId) {
                continue;
            }
            $plan = $profile->sqlPlans[$event->planId] ?? null;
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

    /** @return array<int, SqlGroup|HttpGroup> */
    private static function loops(Profile $profile, bool $sql): array
    {
        return $sql
            ? array_filter($profile->sqlGroups(), static fn (SqlGroup $g) => SqlGroup::SEVERITY_N_PLUS_ONE === $g->severity && !$g->identicalRaw)
            : array_filter($profile->httpGroups(), static fn (HttpGroup $g) => HttpGroup::SEVERITY_N_PLUS_ONE === $g->severity);
    }

    /**
     * @param array<int, SqlGroup|HttpGroup> $target
     * @param array<int, SqlGroup|HttpGroup> $baseline
     * @return array<int, SqlGroup|HttpGroup>
     */
    private static function newLoops(array $target, array $baseline): array
    {
        // Match exact lines first. Each remaining baseline site can explain one line move.
        $lines = $remaining = [];
        foreach ($baseline as $group) {
            $key = self::origin($group);
            $lines[$key][$group->line] = ($lines[$key][$group->line] ?? 0) + 1;
            $remaining[$key] = ($remaining[$key] ?? 0) + 1;
        }
        foreach ($target as $i => $group) {
            $key = self::origin($group);
            if (($lines[$key][$group->line] ?? 0) > 0) {
                --$lines[$key][$group->line];
                --$remaining[$key];
                unset($target[$i]);
            }
        }
        foreach ($target as $i => $group) {
            $key = self::origin($group);
            if (($remaining[$key] ?? 0) > 0) {
                --$remaining[$key];
                unset($target[$i]);
            }
        }

        return $target;
    }

    private static function origin(SqlGroup|HttpGroup $group): string
    {
        $pattern = $group instanceof SqlGroup ? $group->driver."\0".$group->normalizedSql : $group->normalizedUrl;
        $caller = $group->displayCaller();
        // PHP 8.4+ embeds the declaration line in a closure name.
        $caller = preg_replace('/:\d+(?=\})/', '', $caller) ?? $caller;
        $file = basename(str_replace('\\', '/', $group->file));

        return $pattern."\0".$caller."\0".$file;
    }
}
