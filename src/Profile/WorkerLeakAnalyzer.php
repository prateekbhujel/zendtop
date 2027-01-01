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
    protected const TOP_CLASSES_CAP = 16;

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
        // Measure warmup across the Job #1 -> Job #2 start boundary so a transient buffer
        // freed right after zendtop_stop() does not look like permanent warmup retention.
        $warmupBytes = null;
        $jobs = $ordered;
        if (1 === $ordered[0]->workerCapture && $totalCaptures >= 3) {
            $job1Start = $ordered[0]->workerStartMemBytes;
            $job2Start = $ordered[1]->workerStartMemBytes;
            if (null !== $job1Start && null !== $job2Start) {
                $warmupBytes = $job2Start - $job1Start;
            } else {
                $warmupBytes = $ordered[0]->workerRetainedBytes ?? 0;
            }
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
        $firstEndBytes = $first->workerEndMemBytes ?? ($first->workerStartMemBytes ?? 0);
        $endBytes = $last->workerEndMemBytes ?? 0;
        $windowStartMem = $first->workerStartMemBytes ?? $firstEndBytes;
        $startBytes = $firstEndBytes;
        $netBytes = $endBytes - $startBytes;
        $heapPerJob = (int) round($netBytes / max(1, $jobCount - 1));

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

        // Case A: 2+ GC cycles observed -> compare post-GC floor across settled job boundaries.
        if (\count($postGcIndices) >= 2) {
            $gFirstIdx = $postGcIndices[0];
            $gLastIdx = $postGcIndices[\count($postGcIndices) - 1];
            $gFirst = $jobs[$gFirstIdx];
            $gLast = $jobs[$gLastIdx];
            $rawFloorDelta = ($gLast->workerEndMemBytes ?? 0) - ($gFirst->workerEndMemBytes ?? 0);

            // A temporary response allocated after GC and freed right after zendtop_stop()
            // disappears before the next job starts; compare settled post-GC floors too.
            $settledFloors = [];
            foreach ($postGcIndices as $pIdx) {
                $settledFloors[$pIdx] = self::settledPostGcFloor($jobs, $pIdx);
            }
            $settledFirst = $settledFloors[$gFirstIdx];
            $settledLast = $settledFloors[$gLastIdx];
            $settledDelta = $settledLast - $settledFirst;

            $anchorIdx = $gFirstIdx;
            $floorDeltaBytes = max($rawFloorDelta, $settledDelta);

            // If an early post-GC job held a large transient buffer until a later job cleared it,
            // check whether the post-GC settled floor climbed monotonically from its minimum onward.
            if ($floorDeltaBytes < self::MIN_HEAP_GROWTH && \count($postGcIndices) >= 3) {
                $minPos = 0;
                $minFloor = $settledFloors[$postGcIndices[0]];
                for ($pos = 1, $pCount = \count($postGcIndices); $pos < $pCount - 1; $pos++) {
                    $f = $settledFloors[$postGcIndices[$pos]];
                    if ($f < $minFloor) {
                        $minFloor = $f;
                        $minPos = $pos;
                    }
                }
                $suffixCount = \count($postGcIndices) - $minPos;
                if ($minPos > 0 && $suffixCount >= 3) {
                    $transitions = $suffixCount - 1;
                    $posSteps = 0;
                    for ($pos = $minPos + 1, $pCount = \count($postGcIndices); $pos < $pCount; $pos++) {
                        if ($settledFloors[$postGcIndices[$pos]] > $settledFloors[$postGcIndices[$pos - 1]]) {
                            $posSteps++;
                        }
                    }
                    $suffixDelta = $settledLast - $minFloor;
                    if ($posSteps >= (int) ceil($transitions * 0.75) && $suffixDelta >= self::MIN_PROVEN_HEAP) {
                        $anchorIdx = $postGcIndices[$minPos];
                        $floorDeltaBytes = $suffixDelta;
                    }
                }
            }

            $gAnchor = $jobs[$anchorIdx];
            $gcSpanJobs = max(1, $gLastIdx - $anchorIdx);

            $survivingClasses = self::classesSurvivingBetween($classSeries, $jobs, $anchorIdx, $gLastIdx, self::MIN_CLASS_GROWTH);
            if ($floorDeltaBytes >= self::MIN_HEAP_GROWTH || [] !== $survivingClasses) {
                $perJob = (int) round($floorDeltaBytes / $gcSpanJobs);
                $reportedStart = ($anchorIdx === $gFirstIdx && $settledDelta > $rawFloorDelta)
                    ? $settledFirst
                    : ($anchorIdx !== $gFirstIdx ? $settledFloors[$anchorIdx] : $startBytes);
                $reportedNet = $endBytes - $reportedStart;
                $reason = [] !== $survivingClasses
                    ? sprintf(
                        'Survived %d PHP GC runs: %s grew strictly between post-GC captures #%d and #%d (heap %s across GC floor).',
                        $gcRunsObserved,
                        self::formatClassSummary($survivingClasses),
                        $gAnchor->workerCapture,
                        $gLast->workerCapture,
                        self::signedBytes($floorDeltaBytes),
                    )
                    : sprintf(
                        'Survived %d PHP GC runs: post-GC heap floor rose by %s between captures #%d and #%d (no live object class growth; likely retained strings or arrays).',
                        $gcRunsObserved,
                        self::signedBytes($floorDeltaBytes),
                        $gAnchor->workerCapture,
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
                    startBytes: $reportedStart,
                    endBytes: $endBytes,
                    netBytes: $reportedNet,
                    heapPerJob: $perJob,
                    gcRunsObserved: $gcRunsObserved,
                    warmupBytes: $warmupBytes,
                    truncated: $truncated,
                    leakingClasses: $survivingClasses,
                );
            }

            // Early flat GC runs cannot rule out growth that starts after the last GC cycle.
            $tailFinding = self::evaluatePostGcTail(
                \array_slice($jobs, $gLastIdx + 1),
                $gLast->workerCapture,
                $pid,
                $script,
                $app,
                $totalCaptures,
                $jobCount,
                $captureRange,
                $startBytes,
                $endBytes,
                $netBytes,
                $gcRunsObserved,
                $warmupBytes,
                $truncated,
            );
            if (null !== $tailFinding) {
                return $tailFinding;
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
            $gFloor = self::settledPostGcFloor($jobs, $gIdx);
            $firstFloor = isset($jobs[1]) && null !== $jobs[1]->workerStartMemBytes
                ? min($firstEndBytes, $jobs[1]->workerStartMemBytes)
                : $firstEndBytes;
            $cumHeapAtGc = $gFloor - $windowStartMem;
            $gEndDelta = $gFloor - $firstFloor;
            $gStartDelta = (null !== $first->workerStartMemBytes && null !== $gJob->workerStartMemBytes)
                ? ($gJob->workerStartMemBytes - $first->workerStartMemBytes)
                : null;
            $crossJobAtGc = null !== $gStartDelta ? min($gStartDelta, $gEndDelta) : $gEndDelta;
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
                && $crossJobAtGc >= self::MIN_HEAP_GROWTH
                && $cumHeapAtGc > (int) ceil($maxBeforeOrAt * 1.5);

            if ([] !== $survivingClasses || $heapSurvivedGc) {
                $perJob = (int) round($crossJobAtGc / max(1, $gIdx));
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

            if ($cumHeapAtGc < self::MIN_HEAP_GROWTH || $crossJobAtGc < self::MIN_HEAP_GROWTH) {
                $tailFinding = self::evaluatePostGcTail(
                    \array_slice($jobs, $gIdx + 1),
                    $gJob->workerCapture,
                    $pid,
                    $script,
                    $app,
                    $totalCaptures,
                    $jobCount,
                    $captureRange,
                    $startBytes,
                    $endBytes,
                    $netBytes,
                    $gcRunsObserved,
                    $warmupBytes,
                    $truncated,
                );
                if (null !== $tailFinding) {
                    return $tailFinding;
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
                        'No leak: PHP GC ran in capture #%d and reclaimed prior growth (net %s after GC).',
                        $gJob->workerCapture,
                        self::signedBytes($crossJobAtGc),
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

        // Case C: No GC cycle occurred (or single GC inconclusive) -> check monotonic cross-job post-warmup growth.
        $monotonicFinding = self::evaluateMonotonicWindow(
            $jobs,
            null,
            $pid,
            $script,
            $app,
            $totalCaptures,
            $jobCount,
            $captureRange,
            $startBytes,
            $endBytes,
            $netBytes,
            $gcRunsObserved,
            $warmupBytes,
            $truncated,
        );
        if (null !== $monotonicFinding) {
            return $monotonicFinding;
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
     * Settled heap floor at a post-GC job boundary, ignoring transient buffers freed right after zendtop_stop().
     *
     * @param list<Profile> $jobs
     */
    protected static function settledPostGcFloor(array $jobs, int $idx): int
    {
        $end = $jobs[$idx]->workerEndMemBytes ?? 0;
        if (isset($jobs[$idx + 1]) && null !== $jobs[$idx + 1]->workerStartMemBytes) {
            return min($end, $jobs[$idx + 1]->workerStartMemBytes);
        }
        if (null !== $jobs[$idx]->workerStartMemBytes) {
            return min($end, $jobs[$idx]->workerStartMemBytes);
        }

        return $end;
    }

    /**
     * Evaluate sequential jobs after the last observed GC run so early flat collections
     * cannot hide memory retention that begins later in the worker's lifetime.
     *
     * @param list<Profile>       $tailJobs
     * @param array{0: int, 1: int} $captureRange
     * @return array<string, mixed>|null
     */
    protected static function evaluatePostGcTail(
        array $tailJobs,
        int $lastGcCapture,
        int $pid,
        string $script,
        string $app,
        int $totalCaptures,
        int $analyzedJobs,
        array $captureRange,
        int $startBytes,
        int $endBytes,
        int $netBytes,
        int $gcRunsObserved,
        ?int $warmupBytes,
        bool $truncated,
    ): ?array {
        return self::evaluateMonotonicWindow(
            $tailJobs,
            $lastGcCapture,
            $pid,
            $script,
            $app,
            $totalCaptures,
            $analyzedJobs,
            $captureRange,
            $startBytes,
            $endBytes,
            $netBytes,
            $gcRunsObserved,
            $warmupBytes,
            $truncated,
        );
    }

    /**
     * Evaluate a contiguous GC-free window of worker jobs for monotonic cross-job growth.
     *
     * Compares both start-to-start and end-to-end job boundaries so temporary per-job
     * buffers released between captures never masquerade as cumulative leaks.
     *
     * @param list<Profile>         $window
     * @param array{0: int, 1: int} $captureRange
     * @return array<string, mixed>|null
     */
    protected static function evaluateMonotonicWindow(
        array $window,
        ?int $afterGcCapture,
        int $pid,
        string $script,
        string $app,
        int $totalCaptures,
        int $analyzedJobs,
        array $captureRange,
        int $startBytes,
        int $endBytes,
        int $netBytes,
        int $gcRunsObserved,
        ?int $warmupBytes,
        bool $truncated,
    ): ?array {
        $wCount = \count($window);
        if ($wCount < 3) {
            return null;
        }

        $transitions = $wCount - 1;
        $minPositiveSteps = (int) ceil($transitions * 0.75);
        $positiveEndSteps = 0;
        $positiveStartSteps = 0;
        $startTransitions = 0;

        for ($i = 1; $i < $wCount; $i++) {
            if (($window[$i]->workerEndMemBytes ?? 0) > ($window[$i - 1]->workerEndMemBytes ?? 0)) {
                $positiveEndSteps++;
            }
            if (null !== $window[$i]->workerStartMemBytes && null !== $window[$i - 1]->workerStartMemBytes) {
                $startTransitions++;
                if ($window[$i]->workerStartMemBytes > $window[$i - 1]->workerStartMemBytes) {
                    $positiveStartSteps++;
                }
            }
        }

        $wFirst = $window[0];
        $wLast = $window[$wCount - 1];
        $endToEndDelta = ($wLast->workerEndMemBytes ?? 0) - ($wFirst->workerEndMemBytes ?? 0);
        $hasStarts = null !== $wFirst->workerStartMemBytes
            && null !== $wLast->workerStartMemBytes
            && $startTransitions === $transitions;
        $startToStartDelta = $hasStarts
            ? ($wLast->workerStartMemBytes - $wFirst->workerStartMemBytes)
            : null;
        $crossJobBytes = null !== $startToStartDelta
            ? min($startToStartDelta, $endToEndDelta)
            : $endToEndDelta;
        $crossJobPerJob = (int) round($crossJobBytes / $transitions);
        $estimatedWindowBytes = $crossJobPerJob * $wCount;

        $mostlyGrowingHeap = $positiveEndSteps >= $minPositiveSteps
            && (!$hasStarts || $positiveStartSteps >= $minPositiveSteps)
            && $crossJobBytes >= self::MIN_HEAP_GROWTH
            && max($crossJobBytes, $estimatedWindowBytes) >= self::MIN_PROVEN_HEAP;

        $windowSeries = self::buildClassSeries($window);
        $monotonicClasses = self::monotonicGrowingClasses($windowSeries, $window);

        if ([] === $monotonicClasses && !$mostlyGrowingHeap) {
            return null;
        }

        // If PHP's cyclic GC root buffer stayed empty/non-growing across monotonic heap growth,
        // no uncollected cyclic garbage exists (pure strong retention such as strings or non-cyclic arrays).
        $noPendingGcRoots = null !== $wFirst->workerStartGcRoots
            && null !== $wLast->workerEndGcRoots
            && $wLast->workerEndGcRoots <= $wFirst->workerStartGcRoots;

        $scopeText = null !== $afterGcCapture
            ? sprintf('%d jobs after last GC (capture #%d)', $wCount, $afterGcCapture)
            : sprintf('%d post-warmup jobs', $wCount);

        if ($noPendingGcRoots && $mostlyGrowingHeap) {
            $reason = [] !== $monotonicClasses
                ? sprintf(
                    'Monotonic cross-job growth across %s with zero added PHP GC roots (%s, heap %s, %s/job): strongly retained, not cyclic garbage.',
                    $scopeText,
                    self::formatClassSummary($monotonicClasses),
                    self::signedBytes($crossJobBytes),
                    self::signedBytes($crossJobPerJob),
                )
                : sprintf(
                    'Monotonic cross-job heap growth (%s across %s, %s/job) with zero added PHP GC roots: strongly retained strings or non-cyclic arrays.',
                    self::signedBytes($crossJobBytes),
                    $scopeText,
                    self::signedBytes($crossJobPerJob),
                );

            return self::workerResult(
                pid: $pid,
                script: $script,
                app: $app,
                totalCaptures: $totalCaptures,
                analyzedJobs: $analyzedJobs,
                captureRange: $captureRange,
                verdict: self::VERDICT_PROVEN_LEAK,
                reason: $reason,
                startBytes: $startBytes,
                endBytes: $endBytes,
                netBytes: $netBytes,
                heapPerJob: $crossJobPerJob,
                gcRunsObserved: $gcRunsObserved,
                warmupBytes: $warmupBytes,
                truncated: $truncated,
                leakingClasses: $monotonicClasses,
            );
        }

        $reason = [] !== $monotonicClasses
            ? sprintf(
                'Monotonic cross-job growth across %s (%s, heap %s), with no PHP GC run since then. Run more jobs or trigger gc_collect_cycles() to prove.',
                $scopeText,
                self::formatClassSummary($monotonicClasses),
                self::signedBytes($crossJobBytes),
            )
            : sprintf(
                'Monotonic cross-job heap growth (%s across %s, %s/job), with no PHP GC run since then. Run more jobs or trigger gc_collect_cycles() to prove.',
                self::signedBytes($crossJobBytes),
                $scopeText,
                self::signedBytes($crossJobPerJob),
            );

        return self::workerResult(
            pid: $pid,
            script: $script,
            app: $app,
            totalCaptures: $totalCaptures,
            analyzedJobs: $analyzedJobs,
            captureRange: $captureRange,
            verdict: self::VERDICT_LIKELY_LEAK,
            reason: $reason,
            startBytes: $startBytes,
            endBytes: $endBytes,
            netBytes: $netBytes,
            heapPerJob: $crossJobPerJob,
            gcRunsObserved: $gcRunsObserved,
            warmupBytes: $warmupBytes,
            truncated: $truncated,
            leakingClasses: $monotonicClasses,
        );
    }

    /**
     * Maximum live instance count a class omitted from workerTopClasses could have at the end
     * of a capture, or null when the object store snapshot itself was truncated.
     */
    protected static function omittedClassUpperBound(Profile $job): ?int
    {
        if ($job->workerObjectsTruncated) {
            return null;
        }
        if (\count($job->workerTopClasses) < self::TOP_CLASSES_CAP) {
            return 0;
        }
        $counts = array_values($job->workerTopClasses);
        rsort($counts, \SORT_NUMERIC);

        return $counts[self::TOP_CLASSES_CAP - 1];
    }

    /**
     * Build per-class live-count and per-job delta timelines across sequential worker jobs.
     *
     * @param list<Profile> $jobs
     * @return array<string, array{startLive: ?int, live: array<int, int>, deltas: array<int, int>}>
     */
    protected static function buildClassSeries(array $jobs): array
    {
        /** @var array<string, array{startLive: ?int, live: array<int, int>, deltas: array<int, int>}> $series */
        $series = [];
        $job0Upper = [] !== $jobs ? self::omittedClassUpperBound($jobs[0]) : 0;

        foreach ($jobs as $idx => $j) {
            $jobDeltas = [];
            foreach ($j->workerGrownClasses as $gc) {
                $cls = $gc['class'];
                $jobDeltas[$cls] = $gc['delta'];
                if (!isset($series[$cls])) {
                    $startLive = 0 === $idx ? max(0, $gc['live'] - $gc['delta']) : $job0Upper;
                    $series[$cls] = ['startLive' => $startLive, 'live' => [], 'deltas' => []];
                }
                $series[$cls]['live'][$idx] = $gc['live'];
                $series[$cls]['deltas'][$idx] = $gc['delta'];
            }
            foreach ($j->workerTopClasses as $cls => $live) {
                if (!isset($series[$cls])) {
                    $delta = $jobDeltas[$cls] ?? 0;
                    $startLive = 0 === $idx ? max(0, $live - $delta) : $job0Upper;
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
     * Uses the top-16 cutoff as an upper bound for classes omitted at $fromIdx so a class
     * entering top_classes after unrelated objects are freed cannot invent fake growth.
     *
     * @param array<string, array{startLive: ?int, live: array<int, int>, deltas: array<int, int>}> $series
     * @param list<Profile>                                                                         $jobs
     * @return list<array{class: string, growth: int, endLive: int, perJob: float}>
     */
    protected static function classesSurvivingBetween(array $series, array $jobs, int $fromIdx, int $toIdx, int $minGrowth): array
    {
        $span = max(1, $toIdx - $fromIdx);
        $fromUpper = self::omittedClassUpperBound($jobs[$fromIdx]);
        $out = [];
        foreach ($series as $cls => $data) {
            if (!isset($data['live'][$toIdx])) {
                continue;
            }
            $endLive = $data['live'][$toIdx];
            if (isset($data['live'][$fromIdx])) {
                $fromLive = $data['live'][$fromIdx];
            } elseif (null !== $fromUpper) {
                $fromLive = $fromUpper;
            } else {
                continue;
            }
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
     * @param array<string, array{startLive: ?int, live: array<int, int>, deltas: array<int, int>}> $series
     * @return list<array{class: string, growth: int, endLive: int, perJob: float}>
     */
    protected static function classesSurvivingSingleGc(array $series, int $gcIdx): array
    {
        if ($gcIdx < 1) {
            return [];
        }
        $out = [];
        foreach ($series as $cls => $data) {
            if (!isset($data['live'][$gcIdx]) || null === $data['startLive']) {
                continue;
            }
            $endLive = $data['live'][$gcIdx];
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
     * Find classes growing monotonically across job boundaries in a GC-free window.
     *
     * @param array<string, array{startLive: ?int, live: array<int, int>, deltas: array<int, int>}> $series
     * @param list<Profile>                                                                         $window
     * @return list<array{class: string, growth: int, endLive: int, perJob: float}>
     */
    protected static function monotonicGrowingClasses(array $series, array $window): array
    {
        $jobCount = \count($window);
        if ($jobCount < 3) {
            return [];
        }
        $transitions = $jobCount - 1;
        $minPositiveJobs = (int) ceil($jobCount * 0.75);
        $minPositiveSteps = (int) ceil($transitions * 0.75);
        $firstUpper = self::omittedClassUpperBound($window[0]);
        $out = [];
        foreach ($series as $cls => $data) {
            if (!isset($data['live'][$jobCount - 1]) || null === $data['startLive']) {
                continue;
            }
            $posJobs = 0;
            $posLiveSteps = 0;
            for ($i = 0; $i < $jobCount; $i++) {
                if (($data['deltas'][$i] ?? 0) > 0) {
                    $posJobs++;
                }
                if ($i > 0 && isset($data['live'][$i], $data['live'][$i - 1]) && $data['live'][$i] > $data['live'][$i - 1]) {
                    $posLiveSteps++;
                }
            }
            $endLive = $data['live'][$jobCount - 1];
            $firstEndLive = $data['live'][0] ?? $firstUpper;
            if (null === $firstEndLive) {
                continue;
            }
            $crossJobGrowth = $endLive - $firstEndLive;
            $growth = $endLive - $data['startLive'];
            if ($posJobs >= $minPositiveJobs
                && $posLiveSteps >= $minPositiveSteps
                && $crossJobGrowth >= self::MIN_CLASS_GROWTH
                && $growth >= self::MIN_PROVEN_CLASS_GROWTH
            ) {
                $out[] = [
                    'class' => $cls,
                    'growth' => $growth,
                    'endLive' => $endLive,
                    'perJob' => round($crossJobGrowth / $transitions, 2),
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
