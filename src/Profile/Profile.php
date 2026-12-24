<?php

declare(strict_types=1);

namespace ZendTop\Profile;

use ZendTop\Format;
use ZendTop\Sql\QueryNormalizer;
use ZendTop\Sql\UrlNormalizer;

final class Profile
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
     * @param list<array{class: string, delta: int, live: int}> $workerGrownClasses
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
    ) {}

    public function hasSessionFinding(): bool
    {
        return $this->sessionCalls > 0 && $this->sessionNs >= 10_000_000
            && ($this->sessionNs >= 50_000_000 || $this->sessionNs / max(1, $this->durationNs()) >= 0.05);
    }

    /**
     * Walks up the verified call tree to find the nearest enclosing caller invoked fewer times than the loop.
     */
    private function loopParentForNode(?CallNode $node, int $repeatCount): ?CallNode
    {
        if (null === $node || $repeatCount < 2) {
            return null;
        }
        $seen = [$node->id => true];
        $cur = $node->parentId >= 0 ? ($this->nodes[$node->parentId] ?? null) : null;
        while (null !== $cur && !isset($seen[$cur->id])) {
            $seen[$cur->id] = true;
            if (!$cur->func->internal && !$cur->func->isEngineSynthetic() && !str_starts_with($cur->func->name, '{main') && $cur->calls < $repeatCount) {
                return $cur;
            }
            $cur = $cur->parentId >= 0 ? ($this->nodes[$cur->parentId] ?? null) : null;
        }

        return null;
    }

    /**
     * Checks whether any non-read SQL statement executed between the first and last occurrence
     * of an identical raw SQL group. Returns null when captures are incomplete or merged.
     */
    private function sqlGroupHasInterveningWrite(SqlGroup $g): ?bool
    {
        if (1 !== $this->processes || $this->sqlDropped > 0 || !$g->identicalRaw || $g->count < 2) {
            return null;
        }
        $first = null;
        $last = null;
        foreach ($this->sqlEvents as $idx => $ev) {
            if ($ev->driver === $g->driver
                && $ev->async === $g->async
                && $ev->caller === $g->caller
                && $ev->file === $g->file
                && $ev->line === $g->line
                && QueryNormalizer::normalize($ev->sql, $ev->driver) === $g->normalizedSql
            ) {
                if (null === $first) {
                    $first = $idx;
                }
                $last = $idx;
            }
        }
        if (null === $first || null === $last || $last <= $first) {
            return null;
        }
        for ($i = $first + 1; $i < $last; $i++) {
            $sql = ltrim($this->sqlEvents[$i]->sql);
            if (!preg_match('/^(?:SELECT|WITH|SHOW|EXPLAIN|DESCRIBE|DESC|PRAGMA)\b/i', $sql)) {
                return true;
            }
        }

        return false;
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
        $key = $group->mode."\0".$group->cmd."\0".$group->ops."\0".($group->discarded ? '1' : '0')."\0".($group->failed ? '1' : '0')."\0".$group->caller."\0".$group->file."\0".$group->line;

        return $this->redisGroupDtorNotes[$key] ?? null;
    }

    /** @return array<string, string> */
    private function buildRedisGroupDtorNotes(): array
    {
        /** @var array<string, array{total: int, inDtor: int, funcs: array<string, true>, origins: array<string, int>}> $buckets */
        $buckets = [];
        foreach ($this->redisEvents as $ev) {
            $key = $ev->mode."\0".$ev->cmd."\0".$ev->ops."\0".($ev->discarded ? '1' : '0')."\0".($ev->failed ? '1' : '0')."\0".$ev->caller."\0".$ev->file."\0".$ev->line;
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
    private function formatDtorBucketNotes(array $buckets): array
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
        return $this->sqlGroups ??= QueryNormalizer::analyze($this->sqlEvents);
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
        if (!$node->func->isVendorOrCore() && !$node->func->internal && !$node->func->isEngineSynthetic()) {
            return null;
        }

        $seen = [$node->id => true];
        $cur = $node->parentId >= 0 ? ($this->nodes[$node->parentId] ?? null) : null;
        $mainFallback = null;

        while (null !== $cur && !isset($seen[$cur->id])) {
            $seen[$cur->id] = true;
            $f = $cur->func;
            if (!$f->isVendorOrCore() && !$f->internal && !$f->isEngineSynthetic() && '' !== $f->file) {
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
     * Attach the nearest application caller to a vendor or internal finding
     * without leaking full local directory paths in browser reports.
     *
     * @param array<string, string> $metrics
     */
    protected function attachAppCaller(array &$metrics, string &$advice, ?CallNode $node): ?CallNode
    {
        $app = $this->nearestAppCaller($node);
        if (null === $app) {
            return null;
        }

        $appName = Format::cleanFuncName($app->func->name);
        $appLoc = '' !== $app->func->file
            ? basename(str_replace('\\', '/', $app->func->file)).($app->func->line > 0 ? ':'.$app->func->line : '')
            : '';
        $label = '' !== $appLoc ? "{$appName} ({$appLoc})" : $appName;
        $metrics['App caller'] = $label;

        if (!str_contains($advice, $appName)) {
            $advice .= " Triggered by {$label}.";
        } elseif ('' !== $appLoc && !str_contains($advice, $appLoc)) {
            $advice .= " App source: {$appLoc}.";
        }

        return $app;
    }

    /**
     * @return list<Diagnostic>
     */
    public function diagnostics(bool $resolveTemplates = true): array
    {
        if ($resolveTemplates && null !== $this->diagnostics) {
            return $this->diagnostics;
        }

        $out = [];
        $duration = max(1, $this->durationNs());
        $timeLabel = $this->processes > 1 ? 'total time' : 'wall time';
        $totalAlloc = max(1, $this->totalMetric('memory'));
        $coveredCallers = [];

        // 1. SQL N+1 and slow SQL
        foreach ($this->sqlGroups() as $idx => $g) {
            if (SqlGroup::SEVERITY_N_PLUS_ONE !== $g->severity && SqlGroup::SEVERITY_SLOW !== $g->severity) {
                continue;
            }
            $isN1 = SqlGroup::SEVERITY_N_PLUS_ONE === $g->severity;
            $isPrepared = QueryNormalizer::hasPlaceholders($g->sampleSql);
            $coveredCallers[$g->caller] = true;
            $displayCaller = $resolveTemplates ? $g->displayCaller() : Format::cleanFuncName($g->caller);
            $locStr = $resolveTemplates
                ? $g->tableLocation()
                : ('' !== $g->file ? basename(str_replace('\\', '/', $g->file)).($g->line > 0 ? ':'.$g->line : '') : $displayCaller);
            $fileStr = $resolveTemplates ? $g->sourceFile() : $g->file;
            $lineNum = $resolveTemplates ? $g->sourceLine() : $g->line;
            $node = $this->resolveEventNode($g->nodeId, $g->caller);
            $loopParent = $isN1 && !$g->identicalRaw ? $this->loopParentForNode($node, $g->count) : null;
            $interveningWrite = $isN1 && $g->identicalRaw ? $this->sqlGroupHasInterveningWrite($g) : null;

            $patternLabel = match (true) {
                $g->identicalRaw && false === $interveningWrite => 'identical SQL (0 writes in between)',
                $g->identicalRaw && true === $interveningWrite => 'identical SQL (writes occurred in between)',
                $g->identicalRaw => 'identical SQL',
                $isPrepared => 'prepared (values not inspected)',
                $g->count > 1 => 'varying SQL',
                default => 'single query',
            };

            if ($isN1 && $g->identicalRaw && false === $interveningWrite) {
                $advice = sprintf(
                    'Identical query ran %dx at %s with zero writes in between. Caching the result in request memory avoids %d redundant queries.',
                    $g->count,
                    $locStr,
                    $g->count - 1,
                );
            } elseif ($isN1 && $g->identicalRaw) {
                $advice = sprintf('Same query %dx at %s.', $g->count, $locStr);
            } elseif ($isN1 && null !== $loopParent) {
                $parentName = Format::cleanFuncName($loopParent->func->name);
                $advice = sprintf(
                    '%s (%dx) called %s %dx at %s (%s total, %s avg). If rows can be loaded upfront, batch IDs with IN (...) or eager-load before the loop.',
                    $parentName,
                    $loopParent->calls,
                    $displayCaller,
                    $g->count,
                    $locStr,
                    Format::ns($g->totalNs),
                    Format::ns($g->avgNs()),
                );
            } elseif ($isN1) {
                $advice = $isPrepared
                    ? sprintf('Prepared query ran %dx from %s (%s total, %s avg; bound values not inspected).', $g->count, $displayCaller, Format::ns($g->totalNs), Format::ns($g->avgNs()))
                    : sprintf('Executed %dx from %s (%s total, %s avg).', $g->count, $displayCaller, Format::ns($g->totalNs), Format::ns($g->avgNs()));
            } else {
                $advice = sprintf('Max %s at %s (%s total).', Format::ns($g->maxNs), $locStr, Format::ns($g->totalNs));
            }

            $metrics = [
                $g->async ? 'Sends' : 'Executions' => Format::count($g->count).'x',
                $g->async ? 'Total send' : 'Total SQL' => Format::ns($g->totalNs).' ('.Format::pct($g->totalNs, $duration).')',
                'Avg / Max' => Format::ns($g->avgNs()).' / '.Format::ns($g->maxNs),
                'Pattern' => $patternLabel,
            ];
            if (null !== $loopParent) {
                $metrics['Loop caller'] = Format::cleanFuncName($loopParent->func->name).' ('.$loopParent->calls.'x)';
            }
            $appCaller = $this->attachAppCaller($metrics, $advice, $node);

            $out[] = new Diagnostic(
                kind: $isN1 ? ($g->identicalRaw ? Diagnostic::KIND_SQL_DUP : Diagnostic::KIND_N_PLUS_ONE) : Diagnostic::KIND_SQL_SLOW,
                badge: $isN1 ? ($g->identicalRaw ? 'DUP' : 'N+1') : 'SQL',
                title: $displayCaller,
                impact: sprintf('%dx · %s', $g->count, Format::ns($g->totalNs)),
                summary: $isN1
                    ? sprintf(
                        '%dx %s (%s of %s)',
                        $g->count,
                        $g->identicalRaw ? 'identical SQL' : ($isPrepared ? 'suspected N+1 (prepared)' : 'SQL loop'),
                        Format::pct($g->totalNs, $duration),
                        $timeLabel,
                    )
                    : sprintf('Slow SQL max %s', Format::ns($g->maxNs)),
                advice: $advice,
                file: $fileStr,
                line: $lineNum,
                metrics: $metrics,
                callPath: $this->callPathForNode($node),
                sqlQuery: $g->normalizedSql,
                sqlGroupIndex: $idx,
                funcId: $node?->funcId,
                appFuncId: $appCaller?->funcId,
            );

            if (\count($out) >= 3) {
                break;
            }
        }

        // 2. Outgoing HTTP calls inside an open DB transaction
        $txHttp = $this->transactionHttpEvents();
        if ([] !== $txHttp) {
            $txCount = \count($txHttp);
            $txWallNs = $this->transactionHttpWallNs();
            $txDrvLabel = $this->transactionDriverLabel();
            $hottestTx = $txHttp[0];
            foreach ($txHttp as $ev) {
                if ($ev->ns > $hottestTx->ns) {
                    $hottestTx = $ev;
                }
            }
            $txNode = $this->resolveEventNode($hottestTx->nodeId, $hottestTx->caller);
            $txCaller = Format::cleanFuncName($hottestTx->caller);
            $txGroupIdx = null;
            foreach ($this->httpGroups() as $idx => $hg) {
                if ($hg->inPdoTxCount > 0) {
                    $txGroupIdx = $idx;
                    break;
                }
            }
            $txAdvice = sprintf('%s ran %d HTTP %s (%s) inside an open %s transaction. Move external I/O outside if it does not require the transaction.', $txCaller, $txCount, 1 === $txCount ? 'call' : 'calls', Format::ns($txWallNs), $txDrvLabel);
            $txMetrics = [
                'HTTP in TX' => Format::count($txCount).'x',
                'HTTP time' => Format::ns($txWallNs).' ('.Format::pct($txWallNs, $duration).')',
                'Slowest call' => Format::ns($hottestTx->ns),
                'Caller' => $txCaller,
            ];
            $txApp = $this->attachAppCaller($txMetrics, $txAdvice, $txNode);
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_TX_HTTP,
                badge: 'TX',
                title: sprintf('%d HTTP %s in %s transaction', $txCount, 1 === $txCount ? 'call' : 'calls', $txDrvLabel),
                impact: Format::ns($txWallNs),
                summary: sprintf('%s of external HTTP work while a %s transaction was open', Format::ns($txWallNs), $txDrvLabel),
                advice: $txAdvice,
                file: $hottestTx->file,
                line: $hottestTx->line,
                metrics: $txMetrics,
                callPath: $this->callPathForNode($txNode),
                funcId: $txNode?->funcId,
                httpGroupIndex: $txGroupIdx,
                appFuncId: $txApp?->funcId,
            );
        }

        // 3. Outgoing HTTP loops or slow HTTP calls
        $coveredChain = null;
        foreach ($this->httpGroups() as $idx => $hg) {
            if (HttpGroup::SEVERITY_N_PLUS_ONE !== $hg->severity && HttpGroup::SEVERITY_SLOW !== $hg->severity) {
                continue;
            }
            $coveredCallers[$hg->caller] = true;
            $node = $this->resolveEventNode($hg->nodeId, $hg->caller);
            $isLoop = HttpGroup::SEVERITY_N_PLUS_ONE === $hg->severity;
            $parallel = $hg->overlapNs > 0 || $hg->totalNs > $duration;
            $elapsed = Format::ns($hg->wallNs());
            $httpCaller = $resolveTemplates ? $hg->displayCaller() : Format::cleanFuncName($hg->caller);
            $metrics = [
                'Requests' => Format::count($hg->count).'x',
                'Total HTTP' => $elapsed.' ('.($parallel ? 'parallel' : Format::pct($hg->wallNs(), $duration)).')',
                'Avg / Max' => Format::ns($hg->avgNs()).' / '.Format::ns($hg->maxNs),
                'Caller' => $httpCaller,
            ];
            if ($isLoop && $hg->totalNs > $hg->maxNs) {
                foreach ($this->httpChains() as $chain) {
                    if ($chain->covers($hg)) {
                        $coveredChain = $chain;
                        $metrics['Sequential'] = Format::ns($chain->totalNs).' (longest '.Format::ns($chain->longestNs).')';
                        break;
                    }
                }
            }
            $httpAdvice = sprintf('%dx %s from %s (%s elapsed, %s avg).', $hg->count, $hg->normalizedUrl, $httpCaller, $elapsed, Format::ns($hg->avgNs()));
            $httpApp = $this->attachAppCaller($metrics, $httpAdvice, $node);
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_HTTP,
                badge: 'HTTP',
                title: $hg->normalizedUrl,
                impact: sprintf('%dx · %s', $hg->count, $elapsed),
                summary: $isLoop
                    ? ($parallel
                        ? sprintf('%d HTTP calls (%s cumulative)', $hg->count, Format::ns($hg->totalNs))
                        : sprintf('%d HTTP calls (%s of %s)', $hg->count, Format::pct($hg->totalNs, $duration), $timeLabel))
                    : sprintf('Slow HTTP %s', Format::ns($hg->maxNs)),
                advice: $httpAdvice,
                file: $hg->file,
                line: $hg->line,
                metrics: $metrics,
                callPath: $this->callPathForNode($node),
                funcId: $node?->funcId,
                httpGroupIndex: $idx,
                appFuncId: $httpApp?->funcId,
            );
            break;
        }

        // 3b. Sequential outgoing HTTP calls (report observed sequential time without assuming independence)
        foreach ($this->httpChains() as $chain) {
            $saveable = $chain->saveableNs();
            if ($saveable < 2_000_000) {
                continue;
            }
            if ($chain === $coveredChain) {
                continue;
            }
            $coveredCallers[$chain->caller] = true;
            $groupIdx = null;
            $groupNodeId = -1;
            foreach ($this->httpGroups() as $idx => $hg) {
                if ($chain->startsAt($hg)) {
                    $groupIdx = $idx;
                    $groupNodeId = $hg->nodeId;
                    break;
                }
            }
            $node = $this->resolveEventNode($groupNodeId, $chain->caller);
            $seqAdvice = sprintf('%d back-to-back HTTP calls took %s (longest %s). Parallelizing only helps if requests are independent.', $chain->count, Format::ns($chain->totalNs), Format::ns($chain->longestNs));
            $seqMetrics = [
                'Calls' => Format::count($chain->count).' back-to-back',
                'Sequential' => Format::ns($chain->totalNs).' ('.Format::pct($chain->totalNs, $duration).')',
                'Longest call' => Format::ns($chain->longestNs),
                'Rest of chain' => Format::ns($saveable),
            ];
            $seqApp = $this->attachAppCaller($seqMetrics, $seqAdvice, $node);
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_HTTP_SEQ,
                badge: 'SEQ',
                title: sprintf('%d sequential HTTP calls', $chain->count),
                impact: Format::ns($chain->totalNs).' seq',
                summary: sprintf('%s sequential across %d calls (longest %s, %s of %s)', Format::ns($chain->totalNs), $chain->count, Format::ns($chain->longestNs), Format::pct($chain->totalNs, $duration), $timeLabel),
                advice: $seqAdvice,
                file: $chain->file,
                line: $chain->line,
                metrics: $seqMetrics,
                callPath: $this->callPathForNode($node),
                funcId: $node?->funcId,
                httpGroupIndex: $groupIdx,
                endpoints: $chain->endpoints,
                appFuncId: $seqApp?->funcId,
            );
            break;
        }

        // 3c. Redis direct loops, failed/discarded batches, or slow Redis calls
        foreach ($this->redisGroups() as $idx => $rg) {
            if (RedisGroup::SEVERITY_OK === $rg->severity) {
                continue;
            }
            $coveredCallers[$rg->caller] = true;
            $node = $this->resolveEventNode($rg->nodeId, $rg->caller);
            $isLoop = RedisGroup::SEVERITY_LOOP === $rg->severity;
            $isFail = RedisGroup::SEVERITY_FAIL === $rg->severity;
            $redisCaller = $resolveTemplates ? $rg->displayCaller() : Format::cleanFuncName($rg->caller);
            $redisLoc = $resolveTemplates
                ? $rg->tableLocation()
                : ('' !== $rg->file ? basename(str_replace('\\', '/', $rg->file)).($rg->line > 0 ? ':'.$rg->line : '') : $redisCaller);
            $redisAdvice = match (true) {
                $isLoop => sprintf('%s called direct Redis %s %dx (%s client time). Consider batching with MGET/MSET or pipeline().', $redisCaller, $rg->cmd, $rg->count, Format::ns($rg->totalNs)),
                $rg->discarded => sprintf('%s queued %d commands and discarded the %s batch.', $redisCaller, $rg->totalCmds, $rg->mode),
                $isFail => sprintf('%s failed Redis %s at %s.', $redisCaller, $rg->cmd, $redisLoc),
                default => sprintf('Slowest Redis %s took %s at %s.', $rg->cmd, Format::ns($rg->maxNs), $redisLoc),
            };
            $redisMetrics = [
                'Calls' => Format::count($rg->count).'x',
                'Commands' => Format::count($rg->totalCmds),
                'Keys' => Format::count($rg->totalKeys),
                'Client time' => Format::ns($rg->totalNs).' ('.Format::pct($rg->totalNs, $duration).')',
            ];
            $redisApp = $this->attachAppCaller($redisMetrics, $redisAdvice, $node);
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_REDIS,
                badge: 'RDS',
                title: $rg->summaryLabel(),
                impact: sprintf('%dx · %s', $rg->count, Format::ns($rg->totalNs)),
                summary: match (true) {
                    $isLoop => sprintf('%dx direct Redis %s (%s of %s)', $rg->count, $rg->cmd, Format::pct($rg->totalNs, $duration), $timeLabel),
                    $rg->discarded => sprintf('Discarded Redis %s (%d queued %s)', strtoupper($rg->mode), $rg->totalCmds, 1 === $rg->totalCmds ? 'cmd' : 'cmds'),
                    $isFail => sprintf('Failed Redis %s (%s)', $rg->cmd, Format::ns($rg->totalNs)),
                    default => sprintf('Slow Redis %s max %s', $rg->cmd, Format::ns($rg->maxNs)),
                },
                advice: $redisAdvice,
                file: $rg->file,
                line: $rg->line,
                metrics: $redisMetrics,
                callPath: $this->callPathForNode($node),
                funcId: $node?->funcId,
                redisGroupIndex: $idx,
                appFuncId: $redisApp?->funcId,
            );
            break;
        }

        // session_start() includes handler I/O and decoding as well as any lock wait.
        $hasSessionDiag = $this->hasSessionFinding();
        if ($hasSessionDiag) {
            $sessNode = $this->nodes[$this->sessionNodeId] ?? $this->hottestNodeByName('session_start');
            $parentNode = (null !== $sessNode && $sessNode->parentId >= 0) ? ($this->nodes[$sessNode->parentId] ?? null) : null;
            $callerName = '' !== $this->sessionCaller
                ? Format::cleanFuncName($this->sessionCaller)
                : (null !== $parentNode ? Format::cleanFuncName($parentNode->func->name) : 'session_start');
            $sessFile = '' !== $this->sessionFile ? $this->sessionFile : ($parentNode?->func->file ?? '');
            $sessLine = $this->sessionLine > 0 ? $this->sessionLine : ($parentNode?->func->line ?? 0);
            if ('' !== $this->sessionCaller) {
                $coveredCallers[$this->sessionCaller] = true;
            }
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_SESSION,
                badge: 'SESS',
                title: 'session_start()',
                impact: Format::ns($this->sessionNs),
                summary: 'Slowest call in '.$callerName,
                advice: 'Check the session handler. If requests share a lock, call session_write_close() earlier.',
                file: $sessFile,
                line: $sessLine,
                metrics: [
                    'Total' => Format::ns($this->sessionNs).' ('.Format::pct($this->sessionNs, $duration).')',
                    'Slowest' => $this->sessionMaxNs > 0 ? Format::ns($this->sessionMaxNs) : 'n/a',
                    'Calls' => Format::count($this->sessionCalls),
                    'Caller' => $callerName,
                ],
                callPath: $this->callPathForNode($sessNode),
                funcId: $sessNode?->funcId,
            );
        }

        // 3. Cyclic GC pause finding
        if ($this->gcRuns > 0 && ($this->gcNs >= 2_000_000 || ($this->gcNs / $duration) >= 0.05 || $this->gcRuns >= 3)) {
            $gcNode = $this->hottestNodeByName('{gc}');
            $parentNode = (null !== $gcNode && $gcNode->parentId >= 0) ? ($this->nodes[$gcNode->parentId] ?? null) : null;
            $triggerName = null !== $parentNode ? Format::cleanFuncName($parentNode->func->name) : '{gc}';
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_GC,
                badge: 'GC',
                title: $triggerName,
                impact: sprintf('%dx · %s', $this->gcRuns, Format::ns($this->gcNs)),
                summary: sprintf('%d GC %s (%s of %s, %s collected)', $this->gcRuns, 1 === $this->gcRuns ? 'run' : 'runs', Format::pct($this->gcNs, $duration), $timeLabel, Format::count($this->gcCollected)),
                advice: sprintf('GC freed %s in total.', Format::bytes($this->gcFreedBytes)),
                file: $parentNode?->func->file ?? '',
                line: $parentNode?->func->line ?? 0,
                metrics: [
                    'GC Runs' => Format::count($this->gcRuns),
                    'GC Pause' => Format::ns($this->gcNs).' ('.Format::pct($this->gcNs, $duration).')',
                    'Collected' => Format::count($this->gcCollected),
                    'Freed' => Format::bytes($this->gcFreedBytes),
                ],
                callPath: $this->callPathForNode($gcNode),
                funcId: $gcNode?->funcId,
            );
        }

        // 4. PHP file compilation
        if ($this->compileCount >= 10 && $this->compileNs >= 2_000_000 && ($this->compileNs / $duration) >= 0.05) {
            $cmpNode = $this->hottestNodeByName('{compile}');
            $parentNode = (null !== $cmpNode && $cmpNode->parentId >= 0) ? ($this->nodes[$cmpNode->parentId] ?? null) : null;
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_COMPILE,
                badge: 'CMP',
                title: sprintf('%d PHP files compiled', $this->compileCount),
                impact: Format::ns($this->compileNs),
                summary: sprintf('Compilation took %s of %s', Format::pct($this->compileNs, $duration), $timeLabel),
                advice: sprintf('%d files compiled in %s.', $this->compileCount, Format::ns($this->compileNs)),
                file: $parentNode?->func->file ?? '',
                line: $parentNode?->func->line ?? 0,
                metrics: [
                    'Compiled' => Format::count($this->compileCount).' files',
                    'Compile Time' => Format::ns($this->compileNs).' ('.Format::pct($this->compileNs, $duration).')',
                    'Avg / File' => Format::ns(intdiv($this->compileNs, max(1, $this->compileCount))),
                ],
                callPath: $this->callPathForNode($cmpNode),
                funcId: $cmpNode?->funcId,
            );
        }

        // 4b. Worker cross-job heap and live object retention (measured outside functions at job start/end)
        if (1 === $this->processes
            && null !== $this->workerRetainedBytes
            && ($this->workerRetainedBytes >= 65_536 || ($this->workerLiveObjectsDelta ?? 0) >= 10)
        ) {
            $retStr = Format::signedBytes($this->workerRetainedBytes);
            $objDelta = $this->workerLiveObjectsDelta ?? 0;
            $topClasses = [];
            foreach (\array_slice($this->workerGrownClasses, 0, 3) as $gc) {
                $topClasses[] = sprintf('%s +%d (%d live)', $gc['class'], $gc['delta'], $gc['live']);
            }
            $truncNote = $this->workerObjectsTruncated ? ' (object scan truncated)' : '';
            if ([] !== $topClasses) {
                $retAdvice = sprintf(
                    'Worker heap retained %s and %+d live objects across this job (%s)%s. Check static properties, registries, or listeners holding references across jobs.',
                    $retStr,
                    $objDelta,
                    implode(', ', $topClasses),
                    $truncNote,
                );
            } else {
                $retAdvice = sprintf(
                    'Worker heap retained %s across this job with no live object growth%s (likely strings or arrays retained in static properties or globals).',
                    $retStr,
                    $truncNote,
                );
            }
            $retMetrics = [
                'Start -> End' => Format::bytes($this->workerStartMemBytes ?? 0).' -> '.Format::bytes($this->workerEndMemBytes ?? 0),
                'Retained' => $retStr,
                'Live Objects' => sprintf('%+d', $objDelta),
                'GC Roots' => sprintf('%+d', $this->workerGcRootsDelta ?? 0),
            ];
            if ([] !== $topClasses) {
                $retMetrics['Grown Classes'] = implode(', ', $topClasses);
            }
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_RETENTION,
                badge: 'RET',
                title: [] !== $this->workerGrownClasses ? $this->workerGrownClasses[0]['class'] : 'Worker heap retention',
                impact: $retStr.($objDelta > 0 ? sprintf(' · +%d objs', $objDelta) : ''),
                summary: [] !== $topClasses
                    ? sprintf('%s retained, %s', $retStr, $topClasses[0])
                    : sprintf('%s retained across job', $retStr),
                advice: $retAdvice,
                file: '',
                line: 0,
                metrics: $retMetrics,
                callPath: [],
            );
        }

        // 5. Top userland memory allocator (prefers high net memory during call when >= 512 KB)
        $memPick = null;
        foreach ($this->sortedFuncs('self_net') as $f) {
            if ($f->internal || str_starts_with($f->name, '{main')) {
                continue;
            }
            if ($f->selfNetAlloc >= 512 * 1024) {
                $memPick = $f;
            }
            break;
        }
        if (null === $memPick) {
            foreach ($this->sortedFuncs('self_alloc') as $f) {
                if ($f->internal || str_starts_with($f->name, '{main')) {
                    continue;
                }
                if ($f->selfAlloc >= 512 * 1024 || ($f->selfAlloc / $totalAlloc) >= 0.25) {
                    $memPick = $f;
                }
                break;
            }
        }
        if (null !== $memPick) {
            $node = $this->hottestNodeForFunc($memPick->id, 'memory');
            $netStr = Format::signedBytes($memPick->selfNetAlloc);
            $memAdvice = sprintf('%s allocated %s self (%s net during call, %s incl).', Format::cleanFuncName($memPick->name), Format::bytes($memPick->selfAlloc), $netStr, Format::bytes($memPick->inclAlloc));
            $memMetrics = [
                'Self Alloc' => Format::bytes($memPick->selfAlloc).' ('.Format::pct($memPick->selfAlloc, $totalAlloc).')',
                'Self Net' => $netStr,
                'Incl Alloc' => Format::bytes($memPick->inclAlloc),
                'Calls' => Format::count($memPick->calls),
            ];
            $memApp = $this->attachAppCaller($memMetrics, $memAdvice, $node);
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_MEMORY,
                badge: 'MEM',
                title: Format::cleanFuncName($memPick->name),
                impact: $memPick->selfNetAlloc >= 512 * 1024
                    ? $netStr.' net'
                    : Format::bytes($memPick->selfAlloc).' alloc',
                summary: sprintf('%s allocated, %s net', Format::bytes($memPick->selfAlloc), $netStr),
                advice: $memAdvice,
                file: $memPick->file,
                line: $memPick->line,
                metrics: $memMetrics,
                callPath: $this->callPathForNode($node),
                funcId: $memPick->id,
                appFuncId: $memApp?->funcId,
            );
        }

        // 6. Function self time includes waits. CPU time is measured per request.
        foreach ($this->sortedFuncs('self_ns') as $f) {
            if (str_starts_with($f->name, '{main') || $f->isEngineSynthetic()) {
                continue;
            }
            if (str_starts_with($f->name, 'PDO')
                || str_starts_with($f->name, 'mysqli')
                || str_starts_with($f->name, 'SQLite3')
                || str_starts_with($f->name, 'pg_')
                || str_starts_with($f->name, 'curl_')
                || str_starts_with($f->name, 'Redis::')
                || str_starts_with($f->name, 'RedisCluster::')
                || ($hasSessionDiag && 'session_start' === $f->name)
                || isset($coveredCallers[$f->name])
            ) {
                continue;
            }
            if (($f->selfNs / $duration) < 0.03) {
                break;
            }
            $already = false;
            foreach ($out as $existing) {
                if ($existing->funcId === $f->id) {
                    $already = true;
                    break;
                }
            }
            if ($already) {
                continue;
            }
            $node = $this->hottestNodeForFunc($f->id);
            $cleanName = Format::cleanFuncName($f->name);
            $cpuAdvice = sprintf('%s averaged %s self per call.', $cleanName, Format::ns(intdiv($f->selfNs, max(1, $f->calls))));
            $cpuMetrics = [
                'Self Time' => Format::ns($f->selfNs).' ('.Format::pct($f->selfNs, $duration).')',
                'Incl Time' => Format::ns($f->inclNs).' ('.Format::pct($f->inclNs, $duration).')',
                'Self Alloc' => Format::bytes($f->selfAlloc),
                'Calls' => Format::count($f->calls),
            ];
            $cpuApp = $this->attachAppCaller($cpuMetrics, $cpuAdvice, $node);
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_CPU,
                badge: 'SELF',
                title: $cleanName,
                impact: Format::ns($f->selfNs).' self',
                summary: sprintf('%s of %s across %s %s', Format::pct($f->selfNs, $duration), $timeLabel, Format::count($f->calls), 1 === $f->calls ? 'call' : 'calls'),
                advice: $cpuAdvice,
                file: $f->file,
                line: $f->line,
                metrics: $cpuMetrics,
                callPath: $this->callPathForNode($node),
                funcId: $f->id,
                appFuncId: $cpuApp?->funcId,
            );
            break;
        }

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
