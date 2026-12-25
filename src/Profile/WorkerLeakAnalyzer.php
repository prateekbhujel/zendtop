<?php

declare(strict_types=1);

namespace ZendTop\Profile;

/**
 * Proves or rules out real memory leaks across sequential captures of a long-lived PHP worker.
 *
 * Groups captures by worker PID, skips Job #1 warmup, tracks cumulative PHP cyclic GC runs
 * (`gc_runs_start` / `gc_runs_end`), and promotes a finding to `proven_leak` only when heap
 * or per-class live object counts strictly survive a real cyclic garbage collection pass.
 */
class WorkerLeakAnalyzer
{
    public const VERDICT_PROVEN_LEAK = 'proven_leak';
    public const VERDICT_LIKELY_LEAK = 'likely_leak';
    public const VERDICT_GC_COLLECTED = 'gc_collected';
    public const VERDICT_WARMUP_ONLY = 'warmup_only';
    public const VERDICT_STABLE = 'stable';
    public const VERDICT_INSUFFICIENT = 'insufficient_data';

    protected const MIN_HEAP_GROWTH = 65_536;        // 64 KB
    protected const MIN_PROVEN_HEAP = 131_072;       // 128 KB
    protected const MIN_CLASS_GROWTH = 10;
    protected const MIN_PROVEN_CLASS_GROWTH = 20;

    /**
     * Analyze a collection of worker profiles grouped by worker process.
     *
     * @param list<Profile> $profiles
     * @return array{workers: list<array<string, mixed>>, skipped: int, hasProvenLeak: bool, hasLikelyLeak: bool}
     */
    public static function analyze(array $profiles): array
    {
        /** @var array<string, list<Profile>> $groups */
        $groups = [];
        $skipped = 0;

        foreach ($profiles as $p) {
            if (1 !== $p->processes || null === $p->workerEndMemBytes || $p->workerCapture <= 0) {
                $skipped++;
                continue;
            }
            $pidKey = (string) ($p->workerPid ?? 0);
            $key = $pidKey."\0".$p->script."\0".$p->app;
            $groups[$key][] = $p;
        }

        $workers = [];
        $hasProven = false;
        $hasLikely = false;

        foreach ($groups as $list) {
            $res = self::analyzeWorker($list);
            if (self::VERDICT_PROVEN_LEAK === $res['verdict']) {
                $hasProven = true;
            } elseif (self::VERDICT_LIKELY_LEAK === $res['verdict']) {
                $hasLikely = true;
            }
            $workers[] = $res;
        }

        usort($workers, static fn (array $a, array $b): int => (self::verdictRank($b['verdict']) <=> self::verdictRank($a['verdict']))
            ?: ($b['heapPerJob'] <=> $a['heapPerJob'])
            ?: ($a['pid'] <=> $b['pid']));

        return [
            'workers' => $workers,
            'skipped' => $skipped,
            'hasProvenLeak' => $hasProven,
            'hasLikelyLeak' => $hasLikely,
        ];
    }

    /**
     * Analyze sequential captures from one worker process.
     *
     * @param list<Profile> $list
     * @return array<string, mixed>
     */
    protected static function analyzeWorker(array $list): array
    {
        // Deduplicate by capture sequence, keeping the newest file for any duplicate capture number.
        /** @var array<int, Profile> $byCapture */
        $byCapture = [];
        foreach ($list as $p) {
            $byCapture[$p->workerCapture] = $p;
        }
        ksort($byCapture, \SORT_NUMERIC);
        $ordered = array_values($byCapture);
        $firstRaw = $ordered[0];

        $pid = $firstRaw->workerPid ?? 0;
        $script = $firstRaw->displayScript();
        $app = $firstRaw->app;
        $totalCaptures = \count($ordered);

        // Skip Job #1 cold-boot warmup whenever we have post-warmup jobs to evaluate.
        $warmupBytes = null;
        $jobs = $ordered;
        if (1 === $ordered[0]->workerCapture && $totalCaptures >= 3) {
            $warmupBytes = $ordered[0]->workerRetainedBytes ?? 0;
            $jobs = \array_slice($ordered, 1);
        }

        $jobCount = \count($jobs);
        $captureRange = [$jobs[0]->workerCapture, $jobs[$jobCount - 1]->workerCapture];
        $truncated = false;
        foreach ($jobs as $j) {
            if ($j->workerObjectsTruncated) {
                $truncated = true;
            }
        }

        if ($jobCount < 2) {
            return self::workerResult(
                pid: $pid,
                script: $script,
                app: $app,
                totalCaptures: $totalCaptures,
                analyzedJobs: $jobCount,
                captureRange: $captureRange,
                verdict: self::VERDICT_INSUFFICIENT,
                reason: 'Need at least 3 sequential worker captures (1 warmup + 2 post-warmup jobs) to evaluate retention.',
                startBytes: $jobs[0]->workerStartMemBytes ?? 0,
                endBytes: $jobs[$jobCount - 1]->workerEndMemBytes ?? 0,
                netBytes: ($jobs[$jobCount - 1]->workerEndMemBytes ?? 0) - ($jobs[0]->workerStartMemBytes ?? 0),
                heapPerJob: 0,
                gcRunsObserved: 0,
                warmupBytes: $warmupBytes,
                truncated: $truncated,
                leakingClasses: [],
            );
        }

        $first = $jobs[0];
        $last = $jobs[$jobCount - 1];
        $startBytes = $first->workerStartMemBytes ?? 0;
        $endBytes = $last->workerEndMemBytes ?? 0;
        $netBytes = $endBytes - $startBytes;
        $heapPerJob = (int) round($netBytes / max(1, $jobCount));

        // Track every capture where PHP's cyclic garbage collector actually executed.
        $gcRunsStart = $first->workerGcRunsStart;
        $gcRunsEnd = $last->workerGcRunsEnd;
        $gcRunsObserved = (null !== $gcRunsStart && null !== $gcRunsEnd) ? max(0, $gcRunsEnd - $gcRunsStart) : 0;

        /** @var list<int> $postGcIndices */
        $postGcIndices = [];
        $prevGcRuns = $gcRunsStart;
        foreach ($jobs as $idx => $j) {
            $curGc = $j->workerGcRunsEnd;
            if (null !== $curGc && null !== $prevGcRuns && $curGc > $prevGcRuns) {
                $postGcIndices[] = $idx;
                $prevGcRuns = $curGc;
            } elseif (null !== $curGc && null === $prevGcRuns) {
                $prevGcRuns = $curGc;
            }
        }

        // Per-class start live counts (before job 0) and per-job deltas.
        $classSeries = self::buildClassSeries($jobs);

        // Compute max single-job retention to guard against same-job post-GC temporary allocations.
        $maxSingleJobBytes = 0;
        $positiveByteJobs = 0;
        foreach ($jobs as $j) {
            $ret = $j->workerRetainedBytes ?? 0;
            if ($ret > $maxSingleJobBytes) {
                $maxSingleJobBytes = $ret;
            }
            if ($ret > 0) {
                $positiveByteJobs++;
            }
        }

        // Case A: 2+ GC cycles observed -> compare earliest vs latest post-GC floor directly.
        if (\count($postGcIndices) >= 2) {
            $gFirstIdx = $postGcIndices[0];
            $gLastIdx = $postGcIndices[\count($postGcIndices) - 1];
            $gFirst = $jobs[$gFirstIdx];
            $gLast = $jobs[$gLastIdx];
            $floorDeltaBytes = ($gLast->workerEndMemBytes ?? 0) - ($gFirst->workerEndMemBytes ?? 0);
            $gcSpanJobs = max(1, $gLastIdx - $gFirstIdx);

            $survivingClasses = self::classesSurvivingBetween($classSeries, $gFirstIdx, $gLastIdx, self::MIN_CLASS_GROWTH);
            if ($floorDeltaBytes >= self::MIN_HEAP_GROWTH || [] !== $survivingClasses) {
                $perJob = (int) round($floorDeltaBytes / $gcSpanJobs);
                $reason = [] !== $survivingClasses
                    ? sprintf(
                        'Survived %d PHP GC runs: %s grew strictly between post-GC captures #%d and #%d (heap %s across GC floor).',
                        $gcRunsObserved,
                        self::formatClassSummary($survivingClasses),
                        $gFirst->workerCapture,
                        $gLast->workerCapture,
                        self::signedBytes($floorDeltaBytes),
                    )
                    : sprintf(
                        'Survived %d PHP GC runs: post-GC heap floor rose by %s between captures #%d and #%d (no live object class growth; likely retained strings or arrays).',
                        $gcRunsObserved,
                        self::signedBytes($floorDeltaBytes),
                        $gFirst->workerCapture,
                        $gLast->workerCapture,
                    );

                return self::workerResult(
                    pid: $pid,
                    script: $script,
                    app: $app,
                    totalCaptures: $totalCaptures,
                    analyzedJobs: $jobCount,
                    captureRange: $captureRange,
                    verdict: self::VERDICT_PROVEN_LEAK,
                    reason: $reason,
                    startBytes: $startBytes,
                    endBytes: $endBytes,
                    netBytes: $netBytes,
                    heapPerJob: $perJob,
                    gcRunsObserved: $gcRunsObserved,
                    warmupBytes: $warmupBytes,
                    truncated: $truncated,
                    leakingClasses: $survivingClasses,
                );
            }

            return self::workerResult(
                pid: $pid,
                script: $script,
                app: $app,
                totalCaptures: $totalCaptures,
                analyzedJobs: $jobCount,
                captureRange: $captureRange,
                verdict: self::VERDICT_GC_COLLECTED,
                reason: sprintf(
                    'No leak: PHP GC ran %d times across captures #%d..#%d and heap/object floors stayed flat (%s between post-GC points).',
                    $gcRunsObserved,
                    $captureRange[0],
                    $captureRange[1],
                    self::signedBytes($floorDeltaBytes),
                ),
                startBytes: $startBytes,
                endBytes: $endBytes,
                netBytes: $netBytes,
                heapPerJob: $heapPerJob,
                gcRunsObserved: $gcRunsObserved,
                warmupBytes: $warmupBytes,
                truncated: $truncated,
                leakingClasses: [],
            );
        }

        // Case B: 1 GC cycle observed -> prove retention only if cumulative post-GC growth exceeds 1.5x any single job.
        if (1 === \count($postGcIndices)) {
            $gIdx = $postGcIndices[0];
            $gJob = $jobs[$gIdx];
            $cumHeapAtGc = ($gJob->workerEndMemBytes ?? 0) - $startBytes;
            $maxBeforeOrAt = 0;
            for ($i = 0; $i <= $gIdx; $i++) {
                $ret = $jobs[$i]->workerRetainedBytes ?? 0;
                if ($ret > $maxBeforeOrAt) {
                    $maxBeforeOrAt = $ret;
                }
            }

            $survivingClasses = self::classesSurvivingSingleGc($classSeries, $gIdx);
            $heapSurvivedGc = $gIdx >= 1
                && $cumHeapAtGc >= self::MIN_PROVEN_HEAP
                && $cumHeapAtGc > (int) ceil($maxBeforeOrAt * 1.5);

            if ([] !== $survivingClasses || $heapSurvivedGc) {
                $perJob = (int) round($cumHeapAtGc / max(1, $gIdx + 1));
                $reason = [] !== $survivingClasses
                    ? sprintf(
                        'Survived PHP GC in capture #%d: %s accumulated across earlier jobs and remained live after GC (heap %s vs baseline).',
                        $gJob->workerCapture,
                        self::formatClassSummary($survivingClasses),
                        self::signedBytes($cumHeapAtGc),
                    )
                    : sprintf(
                        'Survived PHP GC in capture #%d: worker heap stayed %s above post-warmup baseline (exceeds single-job peak %s; likely retained strings or arrays).',
                        $gJob->workerCapture,
                        self::signedBytes($cumHeapAtGc),
                        self::signedBytes($maxBeforeOrAt),
                    );

                return self::workerResult(
                    pid: $pid,
                    script: $script,
                    app: $app,
                    totalCaptures: $totalCaptures,
                    analyzedJobs: $jobCount,
                    captureRange: $captureRange,
                    verdict: self::VERDICT_PROVEN_LEAK,
                    reason: $reason,
                    startBytes: $startBytes,
                    endBytes: $endBytes,
                    netBytes: $netBytes,
                    heapPerJob: $perJob,
                    gcRunsObserved: $gcRunsObserved,
                    warmupBytes: $warmupBytes,
                    truncated: $truncated,
                    leakingClasses: $survivingClasses,
                );
            }

            if ($cumHeapAtGc < self::MIN_HEAP_GROWTH) {
                return self::workerResult(
                    pid: $pid,
                    script: $script,
                    app: $app,
                    totalCaptures: $totalCaptures,
                    analyzedJobs: $jobCount,
                    captureRange: $captureRange,
                    verdict: self::VERDICT_GC_COLLECTED,
                    reason: sprintf(
                        'No leak: PHP GC ran in capture #%d and reclaimed prior growth (net %s after GC).',
                        $gJob->workerCapture,
                        self::signedBytes($cumHeapAtGc),
                    ),
                    startBytes: $startBytes,
                    endBytes: $endBytes,
                    netBytes: $netBytes,
                    heapPerJob: $heapPerJob,
                    gcRunsObserved: $gcRunsObserved,
                    warmupBytes: $warmupBytes,
                    truncated: $truncated,
                    leakingClasses: [],
                );
            }
        }

        // Case C: No GC cycle occurred (or single GC inconclusive) -> check monotonic post-warmup growth.
        $monotonicClasses = self::monotonicGrowingClasses($classSeries, $jobCount);
        $mostlyGrowingHeap = $jobCount >= 3
            && $positiveByteJobs >= (int) ceil($jobCount * 0.75)
            && $netBytes >= self::MIN_PROVEN_HEAP;

        // If PHP's cyclic GC root buffer stayed empty/non-growing across monotonic heap growth,
        // no uncollected cyclic garbage exists (pure strong retention such as strings or non-cyclic arrays).
        $noPendingGcRoots = null !== $first->workerStartGcRoots
            && null !== $last->workerEndGcRoots
            && $last->workerEndGcRoots <= $first->workerStartGcRoots;

        if ([] !== $monotonicClasses || $mostlyGrowingHeap) {
            if ($noPendingGcRoots && $mostlyGrowingHeap) {
                $reason = [] !== $monotonicClasses
                    ? sprintf(
                        'Monotonic growth across %d post-warmup jobs with zero added PHP GC roots (%s, heap %s, %s/job): strongly retained, not cyclic garbage.',
                        $jobCount,
                        self::formatClassSummary($monotonicClasses),
                        self::signedBytes($netBytes),
                        self::signedBytes($heapPerJob),
                    )
                    : sprintf(
                        'Monotonic heap growth (%s across %d post-warmup jobs, %s/job) with zero added PHP GC roots: strongly retained strings or non-cyclic arrays.',
                        self::signedBytes($netBytes),
                        $jobCount,
                        self::signedBytes($heapPerJob),
                    );

                return self::workerResult(
                    pid: $pid,
                    script: $script,
                    app: $app,
                    totalCaptures: $totalCaptures,
                    analyzedJobs: $jobCount,
                    captureRange: $captureRange,
                    verdict: self::VERDICT_PROVEN_LEAK,
                    reason: $reason,
                    startBytes: $startBytes,
                    endBytes: $endBytes,
                    netBytes: $netBytes,
                    heapPerJob: $heapPerJob,
                    gcRunsObserved: $gcRunsObserved,
                    warmupBytes: $warmupBytes,
                    truncated: $truncated,
                    leakingClasses: $monotonicClasses,
                );
            }

            $reason = [] !== $monotonicClasses
                ? sprintf(
                    'Monotonic growth across %d post-warmup jobs (%s, heap %s), but no PHP GC run occurred in this window. Run more jobs or trigger gc_collect_cycles() to prove.',
                    $jobCount,
                    self::formatClassSummary($monotonicClasses),
                    self::signedBytes($netBytes),
                )
                : sprintf(
                    'Monotonic heap growth (%s across %d post-warmup jobs, %s/job), but no PHP GC run occurred in this window. Run more jobs or trigger gc_collect_cycles() to prove.',
                    self::signedBytes($netBytes),
                    $jobCount,
                    self::signedBytes($heapPerJob),
                );

            return self::workerResult(
                pid: $pid,
                script: $script,
                app: $app,
                totalCaptures: $totalCaptures,
                analyzedJobs: $jobCount,
                captureRange: $captureRange,
                verdict: self::VERDICT_LIKELY_LEAK,
                reason: $reason,
                startBytes: $startBytes,
                endBytes: $endBytes,
                netBytes: $netBytes,
                heapPerJob: $heapPerJob,
                gcRunsObserved: $gcRunsObserved,
                warmupBytes: $warmupBytes,
                truncated: $truncated,
                leakingClasses: $monotonicClasses,
            );
        }

        if (null !== $warmupBytes && $warmupBytes >= self::MIN_HEAP_GROWTH) {
            return self::workerResult(
                pid: $pid,
                script: $script,
                app: $app,
                totalCaptures: $totalCaptures,
                analyzedJobs: $jobCount,
                captureRange: $captureRange,
                verdict: self::VERDICT_WARMUP_ONLY,
                reason: sprintf(
                    'No leak: Job #1 grew by %s (cold-boot warmup), then jobs #%d..#%d stayed flat (%s net).',
                    self::signedBytes($warmupBytes),
                    $captureRange[0],
                    $captureRange[1],
                    self::signedBytes($netBytes),
                ),
                startBytes: $startBytes,
                endBytes: $endBytes,
                netBytes: $netBytes,
                heapPerJob: $heapPerJob,
                gcRunsObserved: $gcRunsObserved,
                warmupBytes: $warmupBytes,
                truncated: $truncated,
                leakingClasses: [],
            );
        }

        return self::workerResult(
            pid: $pid,
            script: $script,
            app: $app,
            totalCaptures: $totalCaptures,
            analyzedJobs: $jobCount,
            captureRange: $captureRange,
            verdict: self::VERDICT_STABLE,
            reason: sprintf(
                'Stable worker heap across %d post-warmup jobs (%s net).',
                $jobCount,
                self::signedBytes($netBytes),
            ),
            startBytes: $startBytes,
            endBytes: $endBytes,
            netBytes: $netBytes,
            heapPerJob: $heapPerJob,
            gcRunsObserved: $gcRunsObserved,
            warmupBytes: $warmupBytes,
            truncated: $truncated,
            leakingClasses: [],
        );
    }

    /**
     * Build per-class live-count and per-job delta timelines across sequential worker jobs.
     *
     * @param list<Profile> $jobs
     * @return array<string, array{startLive: int, live: array<int, int>, deltas: array<int, int>}>
     */
    protected static function buildClassSeries(array $jobs): array
    {
        /** @var array<string, array{startLive: int, live: array<int, int>, deltas: array<int, int>}> $series */
        $series = [];

        foreach ($jobs as $idx => $j) {
            $jobDeltas = [];
            foreach ($j->workerGrownClasses as $gc) {
                $cls = $gc['class'];
                $jobDeltas[$cls] = $gc['delta'];
                if (!isset($series[$cls])) {
                    $startLive = 0 === $idx ? max(0, $gc['live'] - $gc['delta']) : 0;
                    $series[$cls] = ['startLive' => $startLive, 'live' => [], 'deltas' => []];
                }
                $series[$cls]['live'][$idx] = $gc['live'];
                $series[$cls]['deltas'][$idx] = $gc['delta'];
            }
            foreach ($j->workerTopClasses as $cls => $live) {
                if (!isset($series[$cls])) {
                    $delta = $jobDeltas[$cls] ?? 0;
                    $startLive = 0 === $idx ? max(0, $live - $delta) : 0;
                    $series[$cls] = ['startLive' => $startLive, 'live' => [], 'deltas' => []];
                }
                $series[$cls]['live'][$idx] = max($series[$cls]['live'][$idx] ?? 0, $live);
            }
        }

        return $series;
    }

    /**
     * Find classes whose live count strictly grew between two post-GC captures.
     *
     * @param array<string, array{startLive: int, live: array<int, int>, deltas: array<int, int>}> $series
     * @return list<array{class: string, growth: int, endLive: int, perJob: float}>
     */
    protected static function classesSurvivingBetween(array $series, int $fromIdx, int $toIdx, int $minGrowth): array
    {
        $span = max(1, $toIdx - $fromIdx);
        $out = [];
        foreach ($series as $cls => $data) {
            $endLive = $data['live'][$toIdx] ?? 0;
            $fromLive = $data['live'][$fromIdx] ?? 0;
            $growth = $endLive - $fromLive;
            if ($growth >= $minGrowth) {
                $out[] = [
                    'class' => $cls,
                    'growth' => $growth,
                    'endLive' => $endLive,
                    'perJob' => round($growth / $span, 2),
                ];
            }
        }
        usort($out, static fn (array $a, array $b): int => ($b['growth'] <=> $a['growth']) ?: strcmp($a['class'], $b['class']));

        return \array_slice($out, 0, 8);
    }

    /**
     * Find classes that survived a single GC run with growth exceeding 1.5x any single job's delta.
     *
     * @param array<string, array{startLive: int, live: array<int, int>, deltas: array<int, int>}> $series
     * @return list<array{class: string, growth: int, endLive: int, perJob: float}>
     */
    protected static function classesSurvivingSingleGc(array $series, int $gcIdx): array
    {
        if ($gcIdx < 1) {
            return [];
        }
        $out = [];
        foreach ($series as $cls => $data) {
            $endLive = $data['live'][$gcIdx] ?? 0;
            $growth = $endLive - $data['startLive'];
            $maxJobDelta = 0;
            for ($i = 0; $i <= $gcIdx; $i++) {
                $d = $data['deltas'][$i] ?? 0;
                if ($d > $maxJobDelta) {
                    $maxJobDelta = $d;
                }
            }
            if ($growth >= self::MIN_PROVEN_CLASS_GROWTH
                && $maxJobDelta > 0
                && $growth > (int) ceil($maxJobDelta * 1.5)
            ) {
                $out[] = [
                    'class' => $cls,
                    'growth' => $growth,
                    'endLive' => $endLive,
                    'perJob' => round($growth / ($gcIdx + 1), 2),
                ];
            }
        }
        usort($out, static fn (array $a, array $b): int => ($b['growth'] <=> $a['growth']) ?: strcmp($a['class'], $b['class']));

        return \array_slice($out, 0, 8);
    }

    /**
     * Find classes growing monotonically across post-warmup jobs when no GC run occurred yet.
     *
     * @param array<string, array{startLive: int, live: array<int, int>, deltas: array<int, int>}> $series
     * @return list<array{class: string, growth: int, endLive: int, perJob: float}>
     */
    protected static function monotonicGrowingClasses(array $series, int $jobCount): array
    {
        if ($jobCount < 3) {
            return [];
        }
        $minPositiveJobs = (int) ceil($jobCount * 0.75);
        $out = [];
        foreach ($series as $cls => $data) {
            $posJobs = 0;
            for ($i = 0; $i < $jobCount; $i++) {
                if (($data['deltas'][$i] ?? 0) > 0) {
                    $posJobs++;
                }
            }
            $endLive = $data['live'][$jobCount - 1] ?? 0;
            $growth = $endLive - $data['startLive'];
            if ($posJobs >= $minPositiveJobs && $growth >= self::MIN_PROVEN_CLASS_GROWTH) {
                $out[] = [
                    'class' => $cls,
                    'growth' => $growth,
                    'endLive' => $endLive,
                    'perJob' => round($growth / $jobCount, 2),
                ];
            }
        }
        usort($out, static fn (array $a, array $b): int => ($b['growth'] <=> $a['growth']) ?: strcmp($a['class'], $b['class']));

        return \array_slice($out, 0, 8);
    }

    /**
     * Format a compact summary of top leaking classes.
     *
     * @param list<array{class: string, growth: int, endLive: int, perJob: float}> $classes
     */
    protected static function formatClassSummary(array $classes): string
    {
        $parts = [];
        foreach (\array_slice($classes, 0, 3) as $c) {
            $parts[] = sprintf('%s +%d (%d live, +%.1f/job)', $c['class'], $c['growth'], $c['endLive'], $c['perJob']);
        }

        return implode(', ', $parts);
    }

    protected static function signedBytes(int $bytes): string
    {
        return \ZendTop\Format::signedBytes($bytes);
    }

    protected static function verdictRank(string $verdict): int
    {
        return match ($verdict) {
            self::VERDICT_PROVEN_LEAK => 5,
            self::VERDICT_LIKELY_LEAK => 4,
            self::VERDICT_GC_COLLECTED => 3,
            self::VERDICT_WARMUP_ONLY => 2,
            self::VERDICT_STABLE => 1,
            default => 0,
        };
    }

    /**
     * @param array{0: int, 1: int}                                               $captureRange
     * @param list<array{class: string, growth: int, endLive: int, perJob: float}> $leakingClasses
     * @return array<string, mixed>
     */
    protected static function workerResult(
        int $pid,
        string $script,
        string $app,
        int $totalCaptures,
        int $analyzedJobs,
        array $captureRange,
        string $verdict,
        string $reason,
        int $startBytes,
        int $endBytes,
        int $netBytes,
        int $heapPerJob,
        int $gcRunsObserved,
        ?int $warmupBytes,
        bool $truncated,
        array $leakingClasses,
    ): array {
        return [
            'pid' => $pid,
            'script' => $script,
            'app' => $app,
            'totalCaptures' => $totalCaptures,
            'analyzedJobs' => $analyzedJobs,
            'captureRange' => $captureRange,
            'verdict' => $verdict,
            'reason' => $reason,
            'startBytes' => $startBytes,
            'endBytes' => $endBytes,
            'netBytes' => $netBytes,
            'heapPerJob' => $heapPerJob,
            'gcRunsObserved' => $gcRunsObserved,
            'warmupBytes' => $warmupBytes,
            'truncated' => $truncated,
            'leakingClasses' => $leakingClasses,
        ];
    }
}
