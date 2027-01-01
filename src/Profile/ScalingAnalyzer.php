<?php

declare(strict_types=1);

namespace ZendTop\Profile;

use ZendTop\Format;

/**
 * Empirically classifies how deterministic runtime metrics (SQL, HTTP, Redis,
 * function calls, and Zend allocator bytes) scale across 2+ increasing input sizes.
 *
 * Uses consecutive marginal slopes (dy/dn) when 3+ sizes are given so constant
 * PHP/framework startup overhead cancels out cleanly. Never assigns complexity
 * orders from noisy wall-clock timings or incomplete captures.
 */
class ScalingAnalyzer
{
    public const ORDER_CONSTANT = 'O(1)';
    public const ORDER_SUBLINEAR = 'sublinear';
    public const ORDER_LINEAR = 'O(N)';
    public const ORDER_QUADRATIC = 'O(N^2)';
    public const ORDER_SUPERQUADRATIC = '> O(N^2)';
    public const ORDER_GROWING = 'growing';
    public const ORDER_IRREGULAR = 'irregular';
    public const ORDER_INCOMPLETE = 'incomplete';

    protected const MIN_SQL_SIGNAL = 5;
    protected const MIN_HTTP_SIGNAL = 3;
    protected const MIN_REDIS_SIGNAL = 5;
    protected const MIN_CALL_SIGNAL = 20;
    protected const MIN_MEM_SIGNAL = 131_072; // 128 KB

    /**
     * @param list<array{n: int, profile: Profile}> $runs
     * @return array<string, mixed>
     */
    public static function analyze(array $runs): array
    {
        if (\count($runs) < 2) {
            throw new \InvalidArgumentException('Scaling analysis requires at least 2 profiles at different input sizes.');
        }

        usort($runs, static fn (array $a, array $b): int => $a['n'] <=> $b['n']);

        $sizes = [];
        $profiles = [];
        foreach ($runs as $r) {
            if ($r['n'] <= 0) {
                throw new \InvalidArgumentException('Input sizes must be positive integers.');
            }
            if ([] !== $sizes && $r['n'] === $sizes[\count($sizes) - 1]) {
                throw new \InvalidArgumentException("Duplicate input size N={$r['n']}.");
            }
            $sizes[] = $r['n'];
            $profiles[] = $r['profile'];
        }

        if ($sizes[\count($sizes) - 1] < $sizes[0] * 2) {
            throw new \InvalidArgumentException('Largest input size must be at least 2x the smallest size.');
        }

        $warnings = [];
        $sqlIncomplete = false;
        $httpIncomplete = false;
        $redisIncomplete = false;
        $nodesIncomplete = false;
        $memSampled = false;
        $internalsModes = [];

        foreach ($runs as $r) {
            $p = $r['profile'];
            $internalsModes[$p->internalsMode] = true;
            if ($p->sqlDropped > 0) {
                $sqlIncomplete = true;
                $warnings[] = "N={$r['n']} dropped {$p->sqlDropped} SQL events.";
            }
            if ($p->httpDropped > 0) {
                $httpIncomplete = true;
                $warnings[] = "N={$r['n']} dropped {$p->httpDropped} HTTP events.";
            }
            if ($p->redisDropped > 0) {
                $redisIncomplete = true;
                $warnings[] = "N={$r['n']} dropped {$p->redisDropped} Redis events.";
            }
            if ($p->nodesDropped > 0) {
                $nodesIncomplete = true;
                $warnings[] = "N={$r['n']} dropped {$p->nodesDropped} call nodes.";
            }
            if ('sampled' === $p->peakMemMode) {
                $memSampled = true;
                $warnings[] = "N={$r['n']} used sampled worker peak memory.";
            }
            if ($p->hasUntracedProcesses()) {
                $sqlIncomplete = true;
                $httpIncomplete = true;
                $redisIncomplete = true;
                $nodesIncomplete = true;
                $warnings[] = $p->sampleOnly
                    ? "N={$r['n']} used sample-only mode (SQL, HTTP, Redis, and call counts are not traced)."
                    : "N={$r['n']} included sample-only processes (SQL, HTTP, Redis, and call counts are incomplete).";
            }
        }
        if (\count($internalsModes) > 1) {
            $warnings[] = 'Internal tracing settings differed across runs ('.implode(', ', array_keys($internalsModes)).').';
        }

        $totals = [
            'sql' => $sqlIncomplete
                ? self::incompleteSeries($sizes, array_map(static fn (Profile $p): int => $p->totalSql, $profiles), 'count')
                : self::classifySeries($sizes, array_map(static fn (Profile $p): int => $p->totalSql, $profiles), 'count', self::MIN_SQL_SIGNAL),
            'http' => $httpIncomplete
                ? self::incompleteSeries($sizes, array_map(static fn (Profile $p): int => $p->totalHttp, $profiles), 'count')
                : self::classifySeries($sizes, array_map(static fn (Profile $p): int => $p->totalHttp, $profiles), 'count', self::MIN_HTTP_SIGNAL),
            'redis' => $redisIncomplete
                ? self::incompleteSeries($sizes, array_map(static fn (Profile $p): int => $p->totalRedis, $profiles), 'count')
                : self::classifySeries($sizes, array_map(static fn (Profile $p): int => $p->totalRedis, $profiles), 'count', self::MIN_REDIS_SIGNAL),
            'calls' => $nodesIncomplete
                ? self::incompleteSeries($sizes, array_map(static fn (Profile $p): int => $p->totalCalls, $profiles), 'count')
                : self::classifySeries($sizes, array_map(static fn (Profile $p): int => $p->totalCalls, $profiles), 'count', self::MIN_CALL_SIGNAL),
            'peakMem' => $memSampled
                ? self::incompleteSeries($sizes, array_map(static fn (Profile $p): int => $p->peakMemBytes, $profiles), 'bytes')
                : self::classifySeries($sizes, array_map(static fn (Profile $p): int => $p->peakMemBytes, $profiles), 'bytes', self::MIN_MEM_SIGNAL),
            'wallNs' => [
                'order' => 'timing',
                'unit' => 'ns',
                'values' => array_map(static fn (Profile $p): int => $p->wallNs, $profiles),
                'exponent' => null,
                'perItem' => null,
                'projectedAt' => null,
                'projectedValue' => null,
            ],
        ];

        $sqlHotspots = $sqlIncomplete ? [] : self::analyzeSqlSites($sizes, $profiles);
        $httpHotspots = $httpIncomplete ? [] : self::analyzeHttpSites($sizes, $profiles);
        $redisHotspots = $redisIncomplete ? [] : self::analyzeRedisSites($sizes, $profiles);
        $functionHotspots = $nodesIncomplete ? [] : self::analyzeFunctions($sizes, $profiles);

        if (self::ORDER_CONSTANT === $totals['peakMem']['order'] && ($totals['peakMem']['values'][0] ?? 0) >= 2_097_152) {
            foreach ($functionHotspots as $fh) {
                if ('alloc' === $fh['metric']) {
                    $warnings[] = 'Peak memory stayed flat inside the initial heap baseline while function allocations grew; test larger N to observe peak RAM growth.';
                    break;
                }
            }
        }

        return [
            'script' => $profiles[\count($profiles) - 1]->displayScript(),
            'sizes' => $sizes,
            'warnings' => $warnings,
            'totals' => $totals,
            'sqlHotspots' => $sqlHotspots,
            'httpHotspots' => $httpHotspots,
            'redisHotspots' => $redisHotspots,
            'functionHotspots' => $functionHotspots,
        ];
    }

    /**
     * Classifies a deterministic non-negative integer series measured at strictly increasing sizes.
     *
     * @param list<int> $sizes
     * @param list<int> $values
     * @return array{order: string, unit: string, values: list<int>, exponent: ?float, perItem: ?float, projectedAt: ?int, projectedValue: ?int}
     */
    public static function classifySeries(array $sizes, array $values, string $unit, int $minSignal): array
    {
        $k = \count($sizes);
        $first = $values[0];
        $last = $values[$k - 1];
        $delta = $last - $first;
        $min = min($values);
        $max = max($values);
        $spread = $max - $min;

        if ($max <= 0 || 0 === $spread) {
            return self::result(self::ORDER_CONSTANT, $unit, $values, 0.0, 0.0, null, null);
        }

        // Small variation across the entire series below noise floor.
        if ($spread < $minSignal && ($min <= 0 || ($max / max(1, $min)) < 1.25)) {
            return self::result(self::ORDER_CONSTANT, $unit, $values, 0.0, null, null, null);
        }

        // Check monotonicity (allow 5% jitter on allocator bytes, strict on integer counts).
        $dropTol = 'bytes' === $unit ? 0.95 : 1.0;
        for ($i = 1; $i < $k; $i++) {
            if ($values[$i] < $values[$i - 1] * $dropTol) {
                return self::result(self::ORDER_IRREGULAR, $unit, $values, null, null, null, null);
            }
        }

        if ($delta <= 0 || $delta < $minSignal) {
            return self::result(self::ORDER_CONSTANT, $unit, $values, 0.0, null, null, null);
        }

        $projN = self::projectionTarget($sizes[$k - 1]);

        if (2 === $k) {
            $nRatio = $sizes[1] / $sizes[0];
            if ($first <= 0) {
                $rate = $delta / ($sizes[1] - $sizes[0]);

                return self::result(self::ORDER_GROWING, $unit, $values, null, round($rate, 3), null, null);
            }
            $yRatio = $last / $first;
            if ($yRatio < 1.2) {
                return self::result(self::ORDER_CONSTANT, $unit, $values, 0.0, null, null, null);
            }
            $alpha = log($yRatio) / log($nRatio);
            $rate = $delta / ($sizes[1] - $sizes[0]);
            if ($alpha >= 2.55 && $last >= max(25, $minSignal)) {
                return self::result(self::ORDER_SUPERQUADRATIC, $unit, $values, round($alpha, 2), null, null, null);
            }
            if ($alpha >= 1.70 && $last >= max(25, $minSignal)) {
                return self::result(self::ORDER_QUADRATIC, $unit, $values, round($alpha, 2), null, null, null);
            }
            if ($alpha >= 0.75) {
                $proj = $alpha <= 1.12 ? (int) round($first + $rate * ($projN - $sizes[0])) : null;

                return self::result(self::ORDER_LINEAR, $unit, $values, round($alpha, 2), round($rate, 3), null !== $proj ? $projN : null, null !== $proj ? max($last, $proj) : null);
            }
            if ($alpha >= 0.25) {
                return self::result(self::ORDER_SUBLINEAR, $unit, $values, round($alpha, 2), null, null, null);
            }

            return self::result(self::ORDER_CONSTANT, $unit, $values, round($alpha, 2), null, null, null);
        }

        // 3+ sizes: use consecutive marginal slopes (dy/dn) so constant startup overhead C cancels out.
        $rates = [];
        $mids = [];
        $positiveSteps = 0;
        for ($i = 1; $i < $k; $i++) {
            $dn = $sizes[$i] - $sizes[$i - 1];
            $dy = max(0, $values[$i] - $values[$i - 1]);
            $rates[] = $dy / $dn;
            $mids[] = ($sizes[$i] + $sizes[$i - 1]) / 2.0;
            if ($dy > 0) {
                $positiveSteps++;
            }
        }

        // If only one interval moved (e.g. step jump then flat), check whether it flattened out.
        if ($rates[\count($rates) - 1] <= 0.0) {
            return self::result(self::ORDER_CONSTANT, $unit, $values, 0.0, 0.0, null, null);
        }
        if ($positiveSteps < \count($rates)) {
            // Earlier steps were zero, later step grew (threshold/chunk effect).
            if ($rates[0] <= 0.0) {
                $rate = $rates[\count($rates) - 1];

                return self::result(self::ORDER_GROWING, $unit, $values, null, round($rate, 3), null, null);
            }
        }

        $rFirst = $rates[0];
        $rLast = $rates[\count($rates) - 1];
        $mRatio = $mids[\count($mids) - 1] / $mids[0];
        $beta = ($rFirst > 0.0 && $rLast > 0.0 && $mRatio > 1.0)
            ? log($rLast / $rFirst) / log($mRatio)
            : 0.0;
        $orderExp = 1.0 + $beta;

        // Superquadratic (cubic/exponential): marginal rate explodes faster than N^2.
        if ($orderExp >= 2.55 && $rLast >= $rFirst * 1.5 && $last >= max(25, $minSignal)) {
            return self::result(
                self::ORDER_SUPERQUADRATIC,
                $unit,
                $values,
                round($orderExp, 2),
                null,
                null,
                null,
            );
        }

        // Check quadratic: marginal rate itself must grow significantly across steps.
        if ($orderExp >= 1.65 && $rLast >= $rFirst * 1.25 && $last >= max(25, $minSignal)) {
            $quad = self::fitQuadratic($sizes, $values);
            $projVal = null !== $quad ? (int) round(max($last, $quad['c'] + $quad['b'] * $projN * $projN)) : null;

            return self::result(
                self::ORDER_QUADRATIC,
                $unit,
                $values,
                round($orderExp, 2),
                null,
                null !== $projVal ? $projN : null,
                $projVal,
            );
        }

        // Rising marginal slope (e.g. N log N or small-coefficient N^2): do not emit an overconfident linear projection.
        if ($orderExp >= 1.15 && $rLast > $rFirst * 1.25) {
            return self::result(
                self::ORDER_GROWING,
                $unit,
                $values,
                round($orderExp, 2),
                null,
                null,
                null,
            );
        }

        // Check linear: only extrapolate when the marginal slope is genuinely flat.
        if ($orderExp >= 0.70) {
            $minR = min($rates);
            $maxR = max($rates);
            $avgRate = $delta / ($sizes[$k - 1] - $sizes[0]);
            $tightFit = $orderExp <= 1.12 && $minR > 0.0 && ($maxR / $minR) <= 1.35;
            $projVal = $tightFit ? (int) round(max($last, $last + $avgRate * ($projN - $sizes[$k - 1]))) : null;

            return self::result(
                self::ORDER_LINEAR,
                $unit,
                $values,
                round($orderExp, 2),
                round($avgRate, 3),
                null !== $projVal ? $projN : null,
                $projVal,
            );
        }

        if ($orderExp >= 0.20) {
            return self::result(self::ORDER_SUBLINEAR, $unit, $values, round($orderExp, 2), null, null, null);
        }

        return self::result(self::ORDER_CONSTANT, $unit, $values, round(max(0.0, $orderExp), 2), null, null, null);
    }

    /**
     * Fits y = c + b * N^2 using endpoints and validates intermediate points stay within 25% error.
     *
     * @param list<int> $sizes
     * @param list<int> $values
     * @return array{c: float, b: float}|null
     */
    protected static function fitQuadratic(array $sizes, array $values): ?array
    {
        $k = \count($sizes);
        $n0 = (float) $sizes[0];
        $nk = (float) $sizes[$k - 1];
        $denom = ($nk * $nk) - ($n0 * $n0);
        if ($denom <= 0.0) {
            return null;
        }
        $b = ($values[$k - 1] - $values[0]) / $denom;
        if ($b <= 0.0) {
            return null;
        }
        $c = $values[0] - $b * $n0 * $n0;
        for ($i = 1; $i < $k - 1; $i++) {
            $pred = $c + $b * $sizes[$i] * $sizes[$i];
            $err = abs($pred - $values[$i]) / max(1.0, (float) $values[$i]);
            if ($err > 0.30) {
                return null;
            }
        }

        return ['c' => $c, 'b' => $b];
    }

    protected static function projectionTarget(int $maxN): int
    {
        if ($maxN < 1_000) {
            return 10_000;
        }
        if ($maxN < 10_000) {
            return 100_000;
        }

        return $maxN * 10;
    }

    /**
     * @param list<int> $sizes
     * @param list<Profile> $profiles
     * @return list<array<string, mixed>>
     */
    protected static function analyzeSqlSites(array $sizes, array $profiles): array
    {
        $k = \count($profiles);
        /** @var array<string, array{driver: string, caller: string, loc: string, sql: string, counts: list<int>}> $map */
        $map = [];
        foreach ($profiles as $i => $p) {
            foreach ($p->sqlGroups() as $g) {
                $caller = Format::cleanFuncName($g->caller);
                $key = $g->driver."\0".$caller."\0".$g->normalizedSql;
                if (!isset($map[$key])) {
                    $map[$key] = [
                        'driver' => $g->driver,
                        'caller' => $caller,
                        'loc' => $g->tableLocation(),
                        'sql' => $g->normalizedSql,
                        'counts' => array_fill(0, $k, 0),
                    ];
                }
                $map[$key]['counts'][$i] += $g->count;
            }
        }

        $out = [];
        foreach ($map as $item) {
            $cls = self::classifySeries($sizes, $item['counts'], 'count', self::MIN_SQL_SIGNAL);
            if (!self::isGrowingOrder($cls['order'])) {
                continue;
            }
            $out[] = [
                'driver' => $item['driver'],
                'caller' => $item['caller'],
                'loc' => $item['loc'],
                'sql' => $item['sql'],
                'series' => $cls,
            ];
        }

        usort($out, self::hotspotCmp(...));

        return \array_slice($out, 0, 12);
    }

    /**
     * @param list<int> $sizes
     * @param list<Profile> $profiles
     * @return list<array<string, mixed>>
     */
    protected static function analyzeHttpSites(array $sizes, array $profiles): array
    {
        $k = \count($profiles);
        /** @var array<string, array{caller: string, loc: string, url: string, counts: list<int>}> $map */
        $map = [];
        foreach ($profiles as $i => $p) {
            foreach ($p->httpGroups() as $hg) {
                $caller = Format::cleanFuncName($hg->caller);
                $key = $caller."\0".$hg->normalizedUrl;
                if (!isset($map[$key])) {
                    $map[$key] = [
                        'caller' => $caller,
                        'loc' => $hg->tableLocation(),
                        'url' => $hg->normalizedUrl,
                        'counts' => array_fill(0, $k, 0),
                    ];
                }
                $map[$key]['counts'][$i] += $hg->count;
            }
        }

        $out = [];
        foreach ($map as $item) {
            $cls = self::classifySeries($sizes, $item['counts'], 'count', self::MIN_HTTP_SIGNAL);
            if (!self::isGrowingOrder($cls['order'])) {
                continue;
            }
            $out[] = [
                'caller' => $item['caller'],
                'loc' => $item['loc'],
                'url' => $item['url'],
                'series' => $cls,
            ];
        }

        usort($out, self::hotspotCmp(...));

        return \array_slice($out, 0, 10);
    }

    /**
     * @param list<int> $sizes
     * @param list<Profile> $profiles
     * @return list<array<string, mixed>>
     */
    protected static function analyzeRedisSites(array $sizes, array $profiles): array
    {
        $k = \count($profiles);
        /** @var array<string, array{caller: string, loc: string, label: string, counts: list<int>}> $map */
        $map = [];
        foreach ($profiles as $i => $p) {
            foreach ($p->redisGroups() as $rg) {
                $caller = Format::cleanFuncName($rg->caller);
                $key = $rg->mode."\0".$rg->cmd."\0".$caller;
                if (!isset($map[$key])) {
                    $map[$key] = [
                        'caller' => $caller,
                        'loc' => $rg->tableLocation(),
                        'label' => $rg->summaryLabel(),
                        'counts' => array_fill(0, $k, 0),
                    ];
                }
                $map[$key]['counts'][$i] += $rg->count;
            }
        }

        $out = [];
        foreach ($map as $item) {
            $cls = self::classifySeries($sizes, $item['counts'], 'count', self::MIN_REDIS_SIGNAL);
            if (!self::isGrowingOrder($cls['order'])) {
                continue;
            }
            $out[] = [
                'caller' => $item['caller'],
                'loc' => $item['loc'],
                'label' => $item['label'],
                'series' => $cls,
            ];
        }

        usort($out, self::hotspotCmp(...));

        return \array_slice($out, 0, 10);
    }

    /**
     * @param list<int> $sizes
     * @param list<Profile> $profiles
     * @return list<array<string, mixed>>
     */
    protected static function analyzeFunctions(array $sizes, array $profiles): array
    {
        $k = \count($profiles);
        /** @var array<string, array{name: string, loc: string, calls: list<int>, alloc: list<int>}> $map */
        $map = [];
        foreach ($profiles as $i => $p) {
            foreach ($p->funcs as $f) {
                if (str_starts_with($f->name, '{main') || $f->isEngineSynthetic()) {
                    continue;
                }
                $name = Format::cleanFuncName($f->name);
                if (!isset($map[$name])) {
                    $map[$name] = [
                        'name' => $name,
                        'loc' => $f->shortLocation(),
                        'calls' => array_fill(0, $k, 0),
                        'alloc' => array_fill(0, $k, 0),
                    ];
                }
                $map[$name]['calls'][$i] += $f->calls;
                $map[$name]['alloc'][$i] += max(0, $f->selfAlloc);
            }
        }

        $out = [];
        foreach ($map as $item) {
            $callCls = self::classifySeries($sizes, $item['calls'], 'count', self::MIN_CALL_SIGNAL);
            $allocCls = self::classifySeries($sizes, $item['alloc'], 'bytes', self::MIN_MEM_SIGNAL);

            $callRank = self::orderRank($callCls['order']);
            $allocRank = self::orderRank($allocCls['order']);

            // Surface all O(N^2)+ functions (calls or alloc), plus significant O(N)/growing allocators (>= 256 KB).
            if (self::isQuadraticOrWorse($allocCls['order'])) {
                $out[] = [
                    'name' => $item['name'],
                    'loc' => $item['loc'],
                    'metric' => 'alloc',
                    'series' => $allocCls,
                ];
            } elseif (self::isQuadraticOrWorse($callCls['order'])) {
                $out[] = [
                    'name' => $item['name'],
                    'loc' => $item['loc'],
                    'metric' => 'calls',
                    'series' => $callCls,
                ];
            } elseif ((self::ORDER_LINEAR === $allocCls['order'] || self::ORDER_GROWING === $allocCls['order']) && $item['alloc'][$k - 1] >= 262_144) {
                $out[] = [
                    'name' => $item['name'],
                    'loc' => $item['loc'],
                    'metric' => 'alloc',
                    'series' => $allocCls,
                ];
            } elseif ($callRank >= 2 && $item['calls'][$k - 1] >= $sizes[$k - 1] * 2) {
                $out[] = [
                    'name' => $item['name'],
                    'loc' => $item['loc'],
                    'metric' => 'calls',
                    'series' => $callCls,
                ];
            }
            unset($allocRank);
        }

        usort($out, self::hotspotCmp(...));

        return \array_slice($out, 0, 12);
    }

    /**
     * Determine whether an empirical complexity order is quadratic or worse.
     */
    public static function isQuadraticOrWorse(string $order): bool
    {
        return self::ORDER_QUADRATIC === $order || self::ORDER_SUPERQUADRATIC === $order;
    }

    /** @param array<string, mixed> $a @param array<string, mixed> $b */
    protected static function hotspotCmp(array $a, array $b): int
    {
        $ra = self::orderRank($a['series']['order']);
        $rb = self::orderRank($b['series']['order']);
        if ($ra !== $rb) {
            return $rb <=> $ra;
        }
        $va = $a['series']['values'];
        $vb = $b['series']['values'];

        return ($vb[\count($vb) - 1] ?? 0) <=> ($va[\count($va) - 1] ?? 0);
    }

    protected static function orderRank(string $order): int
    {
        return match ($order) {
            self::ORDER_SUPERQUADRATIC => 5,
            self::ORDER_QUADRATIC => 4,
            self::ORDER_LINEAR => 3,
            self::ORDER_GROWING => 2,
            self::ORDER_SUBLINEAR => 1,
            default => 0,
        };
    }

    protected static function isGrowingOrder(string $order): bool
    {
        return \in_array($order, [self::ORDER_SUPERQUADRATIC, self::ORDER_QUADRATIC, self::ORDER_LINEAR, self::ORDER_GROWING], true);
    }

    /**
     * @param list<int> $sizes
     * @param list<int> $values
     * @return array{order: string, unit: string, values: list<int>, exponent: ?float, perItem: ?float, projectedAt: ?int, projectedValue: ?int}
     */
    protected static function incompleteSeries(array $sizes, array $values, string $unit): array
    {
        unset($sizes);

        return self::result(self::ORDER_INCOMPLETE, $unit, $values, null, null, null, null);
    }

    /**
     * @param list<int> $values
     * @return array{order: string, unit: string, values: list<int>, exponent: ?float, perItem: ?float, projectedAt: ?int, projectedValue: ?int}
     */
    protected static function result(
        string $order,
        string $unit,
        array $values,
        ?float $exponent,
        ?float $perItem,
        ?int $projectedAt,
        ?int $projectedValue,
    ): array {
        return [
            'order' => $order,
            'unit' => $unit,
            'values' => $values,
            'exponent' => $exponent,
            'perItem' => $perItem,
            'projectedAt' => $projectedAt,
            'projectedValue' => $projectedValue,
        ];
    }
}
