<?php

declare(strict_types=1);

namespace ZendTop\Profile;

use ZendTop\Format;
use ZendTop\Sql\QueryNormalizer;
use ZendTop\Sql\SqlPlan;
use ZendTop\Sql\UrlNormalizer;

class Profile
{
    /** @var list<SqlGroup>|null */
    private ?array $sqlGroups = null;

    /** @var list<HttpGroup>|null */
    private ?array $httpGroups = null;

    /** @var list<RedisGroup>|null */
    private ?array $redisGroups = null;

    private ?int $httpWallNs = null;

    /** @var list<HttpChain>|null */
    private ?array $httpChains = null;

    /** @var list<Diagnostic>|null */
    private ?array $diagnostics = null;

    /** @var array<string, string>|null */
    private ?array $sqlGroupDtorNotes = null;

    /** @var array<string, string>|null */
    private ?array $redisGroupDtorNotes = null;

    /**
     * @param array<int, FunctionStat> $funcs
     * @param array<int, CallNode>     $nodes
     * @param list<CallNode>           $roots
     * @param list<SqlEvent>           $sqlEvents
     * @param list<string>             $extraInternals
     * @param list<HttpEvent>          $httpEvents
     * @param array<int, WorkerDtorCall> $workerDtorCalls
     * @param list<RedisEvent>         $redisEvents
     * @param list<array{class: string, delta: int, live: int}>                     $workerGrownClasses
     * @param array<string, int>                                                    $workerTopClasses
     * @param list<array{file: string, line: int, func: string, samples: int, ns: int}> $lineSamples
     * @param array<int, SqlPlan>                                                       $sqlPlans
     */
    public function __construct(
        public readonly string $sourcePath,
        public readonly string $phpVersion,
        public readonly string $sapi,
        public readonly string $script,
        public readonly int $startedAt,
        public readonly int $wallNs,
        public readonly int $peakMemBytes,
        public readonly int $totalCalls,
        public readonly int $totalSql,
        public readonly int $totalSqlNs,
        public readonly int $sqlDropped,
        public readonly array $funcs,
        public readonly array $nodes,
        public readonly array $roots,
        public readonly array $sqlEvents,
        public readonly string $httpMethod = '',
        public readonly string $httpUri = '',
        public readonly int $httpStatus = 0,
        public readonly int $processes = 1,
        public readonly string $internalsMode = 'default',
        public readonly array $extraInternals = [],
        public readonly int $cpuNs = 0,
        public readonly int $gcRuns = 0,
        public readonly int $gcCollected = 0,
        public readonly int $gcNs = 0,
        public readonly int $gcFreedBytes = 0,
        public readonly int $compileCount = 0,
        public readonly int $compileNs = 0,
        public readonly int $totalHttp = 0,
        public readonly int $totalHttpNs = 0,
        public readonly int $httpDropped = 0,
        public readonly array $httpEvents = [],
        public readonly string $app = '',
        public readonly int $nodesDropped = 0,
        public readonly int $sessionCalls = 0,
        public readonly int $sessionNs = 0,
        public readonly string $sessionCaller = '',
        public readonly string $sessionFile = '',
        public readonly int $sessionLine = 0,
        public readonly string $label = '',
        public readonly int $sessionMaxNs = 0,
        public readonly int $sessionNodeId = -1,
        public readonly string $peakMemMode = 'exact',
        public readonly bool $sqlRedacted = false,
        public readonly bool $pdoTransactions = false,
        public readonly int $workerCapture = 0,
        public readonly int $workerDtorLive = 0,
        public readonly int $workerDtorSkipped = 0,
        public readonly bool $workerDtorPartial = false,
        public readonly array $workerDtorCalls = [],
        public readonly int $totalRedis = 0,
        public readonly int $totalRedisNs = 0,
        public readonly int $redisDropped = 0,
        public readonly array $redisEvents = [],
        public readonly bool $redisTracked = false,
        public readonly ?int $workerStartMemBytes = null,
        public readonly ?int $workerEndMemBytes = null,
        public readonly ?int $workerRetainedBytes = null,
        public readonly ?int $workerGcRootsDelta = null,
        public readonly ?int $workerLiveObjectsDelta = null,
        public readonly bool $workerObjectsTruncated = false,
        public readonly array $workerGrownClasses = [],
        public readonly ?int $workerPid = null,
        public readonly ?int $workerLiveObjectsStart = null,
        public readonly ?int $workerLiveObjectsEnd = null,
        public readonly ?int $workerGcRunsStart = null,
        public readonly ?int $workerGcRunsEnd = null,
        public readonly array $workerTopClasses = [],
        public readonly ?int $workerStartGcRoots = null,
        public readonly ?int $workerEndGcRoots = null,
        public readonly int $sampleIntervalMs = 0,
        public readonly bool $sampleOnly = false,
        public readonly int $sampleCount = 0,
        public readonly int $sampleDropped = 0,
        public readonly array $lineSamples = [],
        public readonly array $sqlPlans = [],
        public readonly bool $partialSampleOnly = false,
        public readonly bool $compileTracked = false,
    ) {}

    public function hasUntracedProcesses(): bool
    {
        return $this->sampleOnly || $this->partialSampleOnly;
    }

    public function hasSessionFinding(): bool
    {
        return $this->sessionCalls > 0 && $this->sessionNs >= 10_000_000
            && ($this->sessionNs >= 50_000_000 || $this->sessionNs / max(1, $this->durationNs()) >= 0.05);
    }


    public function hasCompleteWorkerDtors(): bool
    {
        return $this->workerCapture > 0
            && !$this->workerDtorPartial
            && 1 === $this->processes
            && 0 === $this->nodesDropped
            && 0 === $this->sqlDropped
            && 0 === $this->redisDropped;
    }

    public function crossCaptureDtorSqlCount(): int
    {
        if (!$this->hasCompleteWorkerDtors() || [] === $this->workerDtorCalls) {
            return 0;
        }
        $count = 0;
        foreach ($this->sqlEvents as $ev) {
            if ($ev->dtorCall <= 0) {
                continue;
            }
            $call = $this->workerDtorCalls[$ev->dtorCall] ?? null;
            if (null !== $call && null !== $call->firstCtorCapture && $call->firstCtorCapture < $this->workerCapture) {
                $count++;
            }
        }

        return $count;
    }

    public function sqlGroupDtorSummary(SqlGroup $group): ?string
    {
        if (!$this->hasCompleteWorkerDtors() || [] === $this->workerDtorCalls) {
            return null;
        }
        if (null === $this->sqlGroupDtorNotes) {
            $this->sqlGroupDtorNotes = $this->buildSqlGroupDtorNotes();
        }
        $key = $group->driver."\0".($group->async ? '1' : '0')."\0".$group->normalizedSql."\0".$group->caller."\0".$group->file."\0".$group->line;

        return $this->sqlGroupDtorNotes[$key] ?? null;
    }

    public function redisGroupDtorSummary(RedisGroup $group): ?string
    {
        if (!$this->hasCompleteWorkerDtors() || [] === $this->workerDtorCalls) {
            return null;
        }
        if (null === $this->redisGroupDtorNotes) {
            $this->redisGroupDtorNotes = $this->buildRedisGroupDtorNotes();
        }
        $key = RedisGroup::bucketKey($group->mode, $group->cmd, $group->ops, $group->discarded, $group->failed, $group->timedOut, $group->caller, $group->file, $group->line);

        return $this->redisGroupDtorNotes[$key] ?? null;
    }

    /** @return array<string, string> */
    protected function buildRedisGroupDtorNotes(): array
    {
        /** @var array<string, array{total: int, inDtor: int, funcs: array<string, true>, origins: array<string, int>}> $buckets */
        $buckets = [];
        foreach ($this->redisEvents as $ev) {
            $key = RedisGroup::bucketKey($ev->mode, $ev->cmd, $ev->ops, $ev->discarded, $ev->failed, $ev->timedOut, $ev->caller, $ev->file, $ev->line);
            if (!isset($buckets[$key])) {
                $buckets[$key] = ['total' => 0, 'inDtor' => 0, 'funcs' => [], 'origins' => []];
            }
            $buckets[$key]['total']++;
            if ($ev->dtorCall <= 0) {
                continue;
            }
            $call = $this->workerDtorCalls[$ev->dtorCall] ?? null;
            if (null === $call) {
                continue;
            }
            $buckets[$key]['inDtor']++;
            $fn = isset($this->nodes[$call->nodeId])
                ? Format::cleanFuncName($this->nodes[$call->nodeId]->func->name)
                : '__destruct';
            $buckets[$key]['funcs'][$fn] = true;
            $originKey = null === $call->firstCtorCapture ? 'none' : (string) $call->firstCtorCapture;
            $buckets[$key]['origins'][$originKey] = ($buckets[$key]['origins'][$originKey] ?? 0) + 1;
        }

        return $this->formatDtorBucketNotes($buckets);
    }

    /**
     * @param array<string, array{total: int, inDtor: int, funcs: array<string, true>, origins: array<string, int>}> $buckets
     * @return array<string, string>
     */
    protected function formatDtorBucketNotes(array $buckets): array
    {
        $notes = [];
        foreach ($buckets as $key => $b) {
            if (0 === $b['inDtor']) {
                continue;
            }
            $dtorName = 1 === \count($b['funcs']) ? array_key_first($b['funcs']).'()' : '__destruct()';
            $countPrefix = $b['inDtor'] === $b['total']
                ? Format::count($b['inDtor'])
                : Format::count($b['inDtor']).' of '.Format::count($b['total']);

            if (1 === \count($b['origins'])) {
                $originKey = (string) array_key_first($b['origins']);
                if ('none' === $originKey) {
                    $originText = 'constructor not observed in an active capture';
                } elseif ((int) $originKey === $this->workerCapture) {
                    $originText = 'constructor observed in this capture';
                } else {
                    $originText = 'constructor observed in capture #'.$originKey;
                }
            } else {
                uksort($b['origins'], static function (string $x, string $y): int {
                    if ('none' === $x) {
                        return 1;
                    }
                    if ('none' === $y) {
                        return -1;
                    }

                    return (int) $x <=> (int) $y;
                });
                $parts = [];
                foreach ($b['origins'] as $originKey => $n) {
                    if ('none' === $originKey) {
                        $parts[] = Format::count($n).' unobserved';
                    } elseif ((int) $originKey === $this->workerCapture) {
                        $parts[] = Format::count($n).' from this capture';
                    } else {
                        $parts[] = Format::count($n).' from capture #'.$originKey;
                    }
                }
                $originText = implode(', ', $parts);
            }

            $notes[$key] = "{$countPrefix} during {$dtorName} · {$originText}";
        }

        return $notes;
    }

    /** @return array<string, string> */
    protected function buildSqlGroupDtorNotes(): array
    {
        /** @var array<string, array{total: int, inDtor: int, funcs: array<string, true>, origins: array<string, int>}> $buckets */
        $buckets = [];

        foreach ($this->sqlEvents as $ev) {
            $norm = QueryNormalizer::normalize($ev->sql, $ev->driver);
            $key = $ev->driver."\0".($ev->async ? '1' : '0')."\0".$norm."\0".$ev->caller."\0".$ev->file."\0".$ev->line;

            if (!isset($buckets[$key])) {
                $buckets[$key] = ['total' => 0, 'inDtor' => 0, 'funcs' => [], 'origins' => []];
            }
            $buckets[$key]['total']++;
            if ($ev->dtorCall <= 0) {
                continue;
            }
            $call = $this->workerDtorCalls[$ev->dtorCall] ?? null;
            if (null === $call) {
                continue;
            }
            $buckets[$key]['inDtor']++;
            $fn = isset($this->nodes[$call->nodeId])
                ? Format::cleanFuncName($this->nodes[$call->nodeId]->func->name)
                : '__destruct';
            $buckets[$key]['funcs'][$fn] = true;
            $originKey = null === $call->firstCtorCapture ? 'none' : (string) $call->firstCtorCapture;
            $buckets[$key]['origins'][$originKey] = ($buckets[$key]['origins'][$originKey] ?? 0) + 1;
        }

        return $this->formatDtorBucketNotes($buckets);
    }

    public function totalMetric(string $mode): int
    {
        $sum = 0;
        foreach ($this->roots as $root) {
            $sum += $root->metric($mode);
        }

        return $sum > 0 ? $sum : ('memory' === $mode ? $this->peakMemBytes : $this->wallNs);
    }

    /** Time base for aggregate percentages. Child processes can run concurrently. */
    public function durationNs(): int
    {
        return $this->processes > 1 ? $this->totalMetric('time') : $this->wallNs;
    }

    /** Compile frames can be dropped, and merged compile times can overlap. */
    public function execNs(): ?int
    {
        if (!$this->compileTracked || $this->processes > 1 || $this->nodesDropped > 0
            || $this->compileNs < 0 || $this->compileNs > $this->wallNs) {
            return null;
        }

        return $this->wallNs - $this->compileNs;
    }

    /** Merge overlapping HTTP intervals within each process, just like durationNs(). */
    public function httpWallNs(): int
    {
        return $this->httpWallNs ??= max(0, $this->totalHttpNs - HttpEvent::overlapNs($this->httpEvents));
    }

    /** @return list<HttpEvent> */
    public function transactionHttpEvents(): array
    {
        return array_values(array_filter(
            $this->httpEvents,
            static fn (HttpEvent $ev): bool => $ev->inPdoTx,
        ));
    }

    public function transactionDriverLabel(): string
    {
        $drivers = [];
        foreach ($this->transactionHttpEvents() as $ev) {
            $d = '' !== $ev->txDriver ? $ev->txDriver : 'pdo';
            $drivers[$d] = true;
        }
        if (1 === \count($drivers)) {
            $only = (string) array_key_first($drivers);

            return match ($only) {
                'pdo' => 'PDO',
                'mysqli' => 'mysqli',
                'pgsql' => 'pgsql',
                default => 'DB',
            };
        }

        return [] === $drivers ? 'PDO' : 'DB';
    }

    public function transactionHttpWallNs(): int
    {
        $events = $this->transactionHttpEvents();
        if ([] === $events) {
            return 0;
        }
        $sum = 0;
        foreach ($events as $ev) {
            $sum += $ev->ns;
        }

        return max(0, $sum - HttpEvent::overlapNs($events));
    }

    /**
     * @return list<FunctionStat>
     */
    public function sortedFuncs(string $sortBy = 'self_ns'): array
    {
        $list = array_values($this->funcs);

        usort($list, static fn (FunctionStat $a, FunctionStat $b): int => match ($sortBy) {
            'incl_ns' => ($b->inclNs <=> $a->inclNs) ?: ($b->selfNs <=> $a->selfNs),
            'self_alloc' => ($b->selfAlloc <=> $a->selfAlloc) ?: ($b->inclAlloc <=> $a->inclAlloc),
            'incl_alloc' => ($b->inclAlloc <=> $a->inclAlloc) ?: ($b->selfAlloc <=> $a->selfAlloc),
            'self_net' => ($b->selfNetAlloc <=> $a->selfNetAlloc) ?: ($b->selfAlloc <=> $a->selfAlloc),
            'calls' => ($b->calls <=> $a->calls) ?: ($b->selfNs <=> $a->selfNs),
            default => ($b->selfNs <=> $a->selfNs) ?: ($b->inclNs <=> $a->inclNs),
        });

        return $list;
    }

    /**
     * @return list<SqlGroup>
     */
    public function sqlGroups(): array
    {
        return $this->sqlGroups ??= QueryNormalizer::analyze($this->sqlEvents, sqlPlans: $this->sqlPlans);
    }

    public function sqlPlanIssueCount(): int
    {
        $n = 0;
        foreach ($this->sqlGroups() as $g) {
            if ($g->hasActionablePlan()) {
                $n++;
            }
        }

        return $n;
    }

    public function sqlFullScanCount(): int
    {
        $n = 0;
        foreach ($this->sqlGroups() as $g) {
            if ($g->hasActionablePlan() && null !== $g->plan && ($g->plan->hasFullScan() || $g->plan->hasSubqueryProblem())) {
                $n++;
            }
        }

        return $n;
    }

    /**
     * @return list<HttpGroup>
     */
    public function httpGroups(): array
    {
        return $this->httpGroups ??= UrlNormalizer::analyze($this->httpEvents);
    }

    /**
     * @return list<RedisGroup>
     */
    public function redisGroups(): array
    {
        return $this->redisGroups ??= RedisGroup::analyze($this->redisEvents);
    }

    /**
     * @return list<HttpChain>
     */
    public function httpChains(): array
    {
        if ($this->processes > 1) {
            return [];
        }

        return $this->httpChains ??= UrlNormalizer::sequentialChains($this->httpEvents);
    }

    public function nPlusOneCount(): int
    {
        $n = 0;
        foreach ($this->sqlGroups() as $g) {
            if (SqlGroup::SEVERITY_N_PLUS_ONE === $g->severity && !$g->identicalRaw) {
                $n++;
            }
        }

        return $n;
    }

    public function crossCallsiteSqlDuplicateCount(): int
    {
        return \count(DiagnosticBuilder::crossCallsiteReads($this));
    }

    public function httpNPlusOneCount(): int
    {
        $n = 0;
        foreach ($this->httpGroups() as $g) {
            if (HttpGroup::SEVERITY_N_PLUS_ONE === $g->severity) {
                $n++;
            }
        }

        return $n;
    }

    public function redisLoopCount(): int
    {
        $n = 0;
        foreach ($this->redisGroups() as $g) {
            if (RedisGroup::SEVERITY_LOOP === $g->severity) {
                $n++;
            }
        }

        return $n;
    }

    public function hottestNodeForFunc(int $funcId, string $metric = 'time'): ?CallNode
    {
        $best = null;
        foreach ($this->nodes as $node) {
            if ($node->funcId === $funcId && (null === $best || $node->metric($metric) > $best->metric($metric))) {
                $best = $node;
            }
        }

        return $best;
    }

    public function hottestNodeByName(string $name): ?CallNode
    {
        $best = null;
        foreach ($this->nodes as $node) {
            if ($node->func->name === $name && (null === $best || $node->inclNs > $best->inclNs)) {
                $best = $node;
            }
        }

        return $best;
    }

    public function resolveEventNode(int $nodeId, string $caller): ?CallNode
    {
        if ($nodeId >= 0) {
            return $this->nodes[$nodeId] ?? null;
        }
        if ($this->nodesDropped > 0) {
            return null;
        }
        $matches = [];
        foreach ($this->nodes as $node) {
            if ($node->func->name === $caller) {
                $matches[] = $node;
            }
        }
        if (1 === \count($matches)) {
            return $matches[0];
        }

        return null;
    }

    /**
     * @return list<string>
     */
    public function callPathForNode(?CallNode $node): array
    {
        if (null === $node) {
            return [];
        }

        $chain = [];
        $seen = [];
        $cur = $node;
        while (null !== $cur && !isset($seen[$cur->id])) {
            $seen[$cur->id] = true;
            $chain[] = Format::cleanFuncName($cur->func->name);
            $cur = $cur->parentId >= 0 ? ($this->nodes[$cur->parentId] ?? null) : null;
        }

        return array_reverse($chain);
    }

    /**
     * Walk up the call tree from a vendor, internal, or synthetic frame to find
     * the nearest application frame that triggered it.
     */
    public function nearestAppCaller(?CallNode $node): ?CallNode
    {
        if (null === $node) {
            return null;
        }
        if (!$node->func->isVendorOrCore() && !$node->func->isFrameworkCache() && !$node->func->internal && !$node->func->isEngineSynthetic()) {
            return null;
        }

        $seen = [$node->id => true];
        $cur = $node->parentId >= 0 ? ($this->nodes[$node->parentId] ?? null) : null;
        $mainFallback = null;

        while (null !== $cur && !isset($seen[$cur->id])) {
            $seen[$cur->id] = true;
            $f = $cur->func;
            if (!$f->isVendorOrCore() && !$f->isFrameworkCache() && !$f->internal && !$f->isEngineSynthetic() && '' !== $f->file) {
                if (!str_starts_with($f->name, '{main')) {
                    return $cur;
                }
                $mainFallback ??= $cur;
            }
            $cur = $cur->parentId >= 0 ? ($this->nodes[$cur->parentId] ?? null) : null;
        }

        return $mainFallback;
    }


    /**
     * Build ordered runtime findings for this profile.
     *
     * @return list<Diagnostic>
     */
    public function diagnostics(bool $resolveTemplates = true): array
    {
        if ($resolveTemplates && null !== $this->diagnostics) {
            return $this->diagnostics;
        }

        $out = DiagnosticBuilder::build($this, $resolveTemplates);
        if ($resolveTemplates) {
            $this->diagnostics = $out;
        }

        return $out;
    }

    public function displayScript(): string
    {
        if ('' !== $this->label) {
            return $this->label;
        }
        if ('' !== $this->httpMethod && '' !== $this->httpUri) {
            return $this->httpMethod.' '.$this->httpUri;
        }

        return '' !== $this->script ? basename($this->script) : Format::sanitizeText(basename($this->sourcePath));
    }

    /** The browser and saved reports may be opened on a different OS. */
    public function reportScript(): string
    {
        if ('' !== $this->label) {
            return Format::reportLabel($this->label);
        }

        return $this->isHttp() ? $this->displayScript() : basename(str_replace('\\', '/', $this->displayScript()));
    }

    public function isHttp(): bool
    {
        return '' !== $this->httpMethod && '' !== $this->httpUri;
    }
}
