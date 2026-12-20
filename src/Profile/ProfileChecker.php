<?php

declare(strict_types=1);

namespace ZendTop\Profile;

use ZendTop\Export\MarkdownDiffExporter;
use ZendTop\Format;

final class ProfileChecker
{
    /**
     * Evaluates performance budgets against a single profile or regressions against a baseline.
     *
     * @param array{
     *     no_n1?: bool,
     *     no_http_loops?: bool,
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

        $dropped = $target->sqlDropped + $target->httpDropped + $target->nodesDropped;
        if ($dropped > 0) {
            $notes[] = sprintf(
                'Partial capture on target profile: dropped %d SQL, %d HTTP, and %d call nodes.',
                $target->sqlDropped,
                $target->httpDropped,
                $target->nodesDropped,
            );
        }
        if (null !== $baseline) {
            $baseDropped = $baseline->sqlDropped + $baseline->httpDropped + $baseline->nodesDropped;
            if ($baseDropped > 0) {
                $notes[] = sprintf(
                    'Partial capture on baseline profile: dropped %d SQL, %d HTTP, and %d call nodes.',
                    $baseline->sqlDropped,
                    $baseline->httpDropped,
                    $baseline->nodesDropped,
                );
            }
        }

        if (!empty($rules['no_n1'])) {
            $n1 = $target->nPlusOneCount();
            $ok = 0 === $n1;
            $checks[] = [
                'name' => 'SQL N+1',
                'passed' => $ok,
                'actual' => (string) $n1,
                'limit' => '0',
            ];
            if (!$ok) {
                $offenders = array_merge($offenders, self::describeSqlN1($target));
            }
        }

        if (!empty($rules['no_http_loops'])) {
            $loops = $target->httpNPlusOneCount();
            $ok = 0 === $loops;
            $checks[] = [
                'name' => 'HTTP loops',
                'passed' => $ok,
                'actual' => (string) $loops,
                'limit' => '0',
            ];
            if (!$ok) {
                $offenders = array_merge($offenders, self::describeHttpLoops($target));
            }
        }

        $targetSql = $target->totalSql + $target->sqlDropped;
        $targetHttp = $target->totalHttp + $target->httpDropped;

        if (isset($rules['max_sql'])) {
            $ok = $targetSql <= $rules['max_sql'];
            $checks[] = [
                'name' => 'SQL queries',
                'passed' => $ok,
                'actual' => Format::count($targetSql),
                'limit' => '<= '.Format::count($rules['max_sql']),
            ];
        }

        if (isset($rules['max_http'])) {
            $ok = $targetHttp <= $rules['max_http'];
            $checks[] = [
                'name' => 'HTTP calls',
                'passed' => $ok,
                'actual' => Format::count($targetHttp),
                'limit' => '<= '.Format::count($rules['max_http']),
            ];
        }

        if (isset($rules['max_mem_bytes'])) {
            $ok = $target->peakMemBytes <= $rules['max_mem_bytes'];
            $checks[] = [
                'name' => 'Peak memory',
                'passed' => $ok,
                'actual' => Format::bytes($target->peakMemBytes),
                'limit' => '<= '.Format::bytes($rules['max_mem_bytes']),
            ];
        }

        if (isset($rules['max_wall_ns'])) {
            $ok = $target->wallNs <= $rules['max_wall_ns'];
            $checks[] = [
                'name' => 'Wall time',
                'passed' => $ok,
                'actual' => Format::ns($target->wallNs),
                'limit' => '<= '.Format::ns($rules['max_wall_ns']),
            ];
        }

        if (null !== $baseline) {
            $baseSql = $baseline->totalSql + $baseline->sqlDropped;
            $baseHttp = $baseline->totalHttp + $baseline->httpDropped;

            if (!empty($rules['no_new_n1'])) {
                $b = $baseline->nPlusOneCount();
                $a = $target->nPlusOneCount();
                $d = $a - $b;
                $ok = $a <= $b;
                $checks[] = [
                    'name' => 'SQL N+1 delta',
                    'passed' => $ok,
                    'actual' => sprintf('%d -> %d (%s)', $b, $a, ($d > 0 ? '+' : '').$d),
                    'limit' => '<= +0',
                ];
                if (!$ok && empty($rules['no_n1'])) {
                    $offenders = array_merge($offenders, self::describeSqlN1($target, $baseline));
                }
            }

            if (!empty($rules['no_new_http_loops'])) {
                $b = $baseline->httpNPlusOneCount();
                $a = $target->httpNPlusOneCount();
                $d = $a - $b;
                $ok = $a <= $b;
                $checks[] = [
                    'name' => 'HTTP loops delta',
                    'passed' => $ok,
                    'actual' => sprintf('%d -> %d (%s)', $b, $a, ($d > 0 ? '+' : '').$d),
                    'limit' => '<= +0',
                ];
                if (!$ok && empty($rules['no_http_loops'])) {
                    $offenders = array_merge($offenders, self::describeHttpLoops($target, $baseline));
                }
            }

            if (isset($rules['max_sql_delta'])) {
                $checks[] = self::evalDelta(
                    'SQL queries delta',
                    $baseSql,
                    $targetSql,
                    $rules['max_sql_delta'],
                    static fn (int $v): string => Format::count($v),
                    static fn (int $d): string => ($d > 0 ? '+' : '').Format::count($d),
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
                $lines[] = '  - '.$line;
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
                $lines[] = '- '.MarkdownDiffExporter::inlineCode($line);
            }
        }

        return implode("\n", $lines)."\n";
    }

    public static function parseNonNegativeInt(string $raw): ?int
    {
        $raw = trim($raw);
        if (1 !== preg_match('/^\d+$/', $raw)) {
            return null;
        }
        $val = filter_var($raw, \FILTER_VALIDATE_INT);

        return false !== $val && $val >= 0 ? $val : null;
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
    ): array {
        $delta = $after - $before;
        if ('pct' === $spec['kind']) {
            $allowed = $before > 0 ? ($before * ($spec['value'] / 100.0)) : 0.0;
            $ok = $delta <= $allowed + 1e-9;
            $limit = sprintf('<= +%s%%', rtrim(rtrim(sprintf('%.2f', $spec['value']), '0'), '.'));
            $actual = sprintf('%s -> %s (%s)', $fmtVal($before), $fmtVal($after), Format::deltaPct($before, $after));
        } else {
            $max = $spec['value'];
            $ok = $delta <= $max;
            $limit = '<= +'.$fmtVal($max);
            $actual = sprintf('%s -> %s (%s)', $fmtVal($before), $fmtVal($after), $fmtDelta($delta));
        }

        return [
            'name' => $name,
            'passed' => $ok,
            'actual' => $actual,
            'limit' => $limit,
        ];
    }

    /** @return list<string> */
    private static function describeSqlN1(Profile $p, ?Profile $baseline = null): array
    {
        $baseItems = [];
        if (null !== $baseline) {
            foreach ($baseline->sqlGroups() as $bg) {
                if (SqlGroup::SEVERITY_N_PLUS_ONE === $bg->severity && !$bg->identicalRaw) {
                    $baseItems[] = [$bg->normalizedSql, $bg->tableLocation()];
                }
            }
        }

        $targetItems = [];
        foreach ($p->sqlGroups() as $g) {
            if (SqlGroup::SEVERITY_N_PLUS_ONE === $g->severity && !$g->identicalRaw) {
                $targetItems[] = [
                    $g->normalizedSql,
                    $g->tableLocation(),
                    sprintf(
                        '[N+1] %dx (%s) at %s: %s',
                        $g->count,
                        Format::ns($g->totalNs),
                        $g->tableLocation(),
                        Format::truncate($g->normalizedSql, 80),
                    ),
                ];
            }
        }

        return self::filterNewOffenders($targetItems, $baseItems, null !== $baseline);
    }

    /** @return list<string> */
    private static function describeHttpLoops(Profile $p, ?Profile $baseline = null): array
    {
        $baseItems = [];
        if (null !== $baseline) {
            foreach ($baseline->httpGroups() as $bg) {
                if (HttpGroup::SEVERITY_N_PLUS_ONE === $bg->severity) {
                    $baseItems[] = [$bg->normalizedUrl, $bg->tableLocation()];
                }
            }
        }

        $targetItems = [];
        foreach ($p->httpGroups() as $hg) {
            if (HttpGroup::SEVERITY_N_PLUS_ONE === $hg->severity) {
                $targetItems[] = [
                    $hg->normalizedUrl,
                    $hg->tableLocation(),
                    sprintf(
                        '[HTTP LOOP] %dx (%s) at %s: %s',
                        $hg->count,
                        Format::ns($hg->wallNs()),
                        $hg->tableLocation(),
                        Format::truncate($hg->normalizedUrl, 80),
                    ),
                ];
            }
        }

        return self::filterNewOffenders($targetItems, $baseItems, null !== $baseline);
    }

    /**
     * @param list<array{0: string, 1: string, 2: string}> $targets
     * @param list<array{0: string, 1: string}>            $baselines
     * @return list<string>
     */
    private static function filterNewOffenders(array $targets, array $baselines, bool $hasBaseline): array
    {
        $all = array_slice(array_column($targets, 2), 0, 5);
        if (!$hasBaseline) {
            return $all;
        }

        /** @var array<string, int> $exactPool */
        $exactPool = [];
        /** @var array<string, int> $originPool */
        $originPool = [];
        foreach ($baselines as [$sig, $loc]) {
            $ek = $sig."\0".$loc;
            $exactPool[$ek] = ($exactPool[$ek] ?? 0) + 1;
            $ok = $sig."\0".self::stripLocationLine($loc);
            $originPool[$ok] = ($originPool[$ok] ?? 0) + 1;
        }

        $unmatched = [];
        foreach ($targets as $item) {
            [$sig, $loc] = $item;
            $ek = $sig."\0".$loc;
            if (($exactPool[$ek] ?? 0) > 0) {
                $exactPool[$ek]--;
                $ok = $sig."\0".self::stripLocationLine($loc);
                if (($originPool[$ok] ?? 0) > 0) {
                    $originPool[$ok]--;
                }
                continue;
            }
            $unmatched[] = $item;
        }

        $onlyNew = [];
        foreach ($unmatched as [$sig, $loc, $line]) {
            $ok = $sig."\0".self::stripLocationLine($loc);
            if (($originPool[$ok] ?? 0) > 0) {
                $originPool[$ok]--;
                continue;
            }
            $onlyNew[] = $line;
            if (\count($onlyNew) >= 5) {
                break;
            }
        }

        return [] !== $onlyNew ? $onlyNew : $all;
    }

    private static function stripLocationLine(string $loc): string
    {
        return preg_replace('/:\d+$/', '', $loc) ?? $loc;
    }
}
