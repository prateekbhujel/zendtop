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

    /** @var list<HttpChain>|null */
    private ?array $httpChains = null;

    /** @var list<Diagnostic>|null */
    private ?array $diagnostics = null;

    /**
     * @param array<int, FunctionStat> $funcs
     * @param array<int, CallNode>     $nodes
     * @param list<CallNode>           $roots
     * @param list<SqlEvent>           $sqlEvents
     * @param list<string>             $extraInternals
     * @param list<HttpEvent>          $httpEvents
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
    ) {}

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

    /** Wall-clock union of outgoing HTTP intervals (handles overlapping curl_multi calls). */
    public function httpWallNs(): int
    {
        if ($this->processes > 1 || [] === $this->httpEvents) {
            return max(0, $this->totalHttpNs);
        }

        $intervals = [];
        foreach ($this->httpEvents as $ev) {
            if (null === $ev->startNs) {
                return max(0, $this->totalHttpNs);
            }
            if ($ev->ns > 0) {
                $s = max(0, $ev->startNs);
                $intervals[] = [$s, $s + $ev->ns];
            }
        }
        if ([] === $intervals) {
            return max(0, $this->totalHttpNs);
        }

        usort($intervals, static fn (array $a, array $b): int => ($a[0] <=> $b[0]) ?: ($a[1] <=> $b[1]));
        $wall = 0;
        [$curStart, $curEnd] = $intervals[0];
        for ($i = 1, $n = \count($intervals); $i < $n; $i++) {
            [$s, $e] = $intervals[$i];
            if ($s <= $curEnd) {
                if ($e > $curEnd) {
                    $curEnd = $e;
                }
            } else {
                $wall += $curEnd - $curStart;
                $curStart = $s;
                $curEnd = $e;
            }
        }

        return $wall + ($curEnd - $curStart);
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
     * @return list<Diagnostic>
     */
    public function diagnostics(): array
    {
        if (null !== $this->diagnostics) {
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
            $coveredCallers[$g->caller] = true;
            $displayCaller = $g->displayCaller();
            $node = $this->hottestNodeByName($g->caller);

            $out[] = new Diagnostic(
                kind: $isN1 ? ($g->identicalRaw ? Diagnostic::KIND_SQL_DUP : Diagnostic::KIND_N_PLUS_ONE) : Diagnostic::KIND_SQL_SLOW,
                badge: $isN1 ? ($g->identicalRaw ? 'DUP' : 'N+1') : 'SQL',
                title: $displayCaller,
                impact: sprintf('%dx · %s', $g->count, Format::ns($g->totalNs)),
                summary: $isN1
                    ? sprintf('%dx %s (%s of %s)', $g->count, $g->identicalRaw ? 'identical SQL' : 'SQL loop', Format::pct($g->totalNs, $duration), $timeLabel)
                    : sprintf('Slow SQL max %s', Format::ns($g->maxNs)),
                advice: $isN1
                    ? ($g->identicalRaw
                        ? sprintf('Same query %dx at %s.', $g->count, $g->tableLocation())
                        : sprintf('Executed %dx from %s (%s total, %s avg).', $g->count, $displayCaller, Format::ns($g->totalNs), Format::ns($g->avgNs())))
                    : sprintf('Max %s at %s (%s total).', Format::ns($g->maxNs), $g->tableLocation(), Format::ns($g->totalNs)),
                file: $g->sourceFile(),
                line: $g->sourceLine(),
                metrics: [
                    'Executions' => Format::count($g->count).'x',
                    'Total SQL' => Format::ns($g->totalNs).' ('.Format::pct($g->totalNs, $duration).')',
                    'Avg / Max' => Format::ns($g->avgNs()).' / '.Format::ns($g->maxNs),
                    'Pattern' => match (true) {
                        $g->identicalRaw => 'identical SQL',
                        QueryNormalizer::hasPlaceholders($g->sampleSql) => 'parameterized',
                        $g->count > 1 => 'varying SQL',
                        default => 'single query',
                    },
                ],
                callPath: $this->callPathForNode($node),
                sqlQuery: $g->normalizedSql,
                sqlGroupIndex: $idx,
                funcId: $node?->funcId,
            );

            if (\count($out) >= 3) {
                break;
            }
        }

        // 2. Outgoing HTTP loops or slow HTTP calls
        $coveredChain = null;
        foreach ($this->httpGroups() as $idx => $hg) {
            if (HttpGroup::SEVERITY_N_PLUS_ONE !== $hg->severity && HttpGroup::SEVERITY_SLOW !== $hg->severity) {
                continue;
            }
            $coveredCallers[$hg->caller] = true;
            $node = $this->hottestNodeByName($hg->caller);
            $isLoop = HttpGroup::SEVERITY_N_PLUS_ONE === $hg->severity;
            $parallelCumulative = $hg->totalNs > $duration;
            $metrics = [
                'Requests' => Format::count($hg->count).'x',
                'Total HTTP' => $parallelCumulative
                    ? Format::ns($hg->totalNs).' (parallel)'
                    : Format::ns($hg->totalNs).' ('.Format::pct($hg->totalNs, $duration).')',
                'Avg / Max' => Format::ns($hg->avgNs()).' / '.Format::ns($hg->maxNs),
                'Caller' => $hg->displayCaller(),
            ];
            if ($isLoop && $hg->totalNs > $hg->maxNs) {
                foreach ($this->httpChains() as $chain) {
                    if ($chain->covers($hg)) {
                        $coveredChain = $chain;
                        $metrics['Parallel est'] = Format::ns($chain->longestNs).' (save ~'.Format::ns($chain->saveableNs()).')';
                        break;
                    }
                }
            }
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_HTTP,
                badge: 'HTTP',
                title: $hg->normalizedUrl,
                impact: sprintf('%dx · %s', $hg->count, Format::ns($hg->totalNs)),
                summary: $isLoop
                    ? ($parallelCumulative
                        ? sprintf('%d HTTP calls (%s cumulative)', $hg->count, Format::ns($hg->totalNs))
                        : sprintf('%d HTTP calls (%s of %s)', $hg->count, Format::pct($hg->totalNs, $duration), $timeLabel))
                    : sprintf('Slow HTTP %s', Format::ns($hg->maxNs)),
                advice: sprintf('%dx %s from %s (%s total, %s avg).', $hg->count, $hg->normalizedUrl, $hg->displayCaller(), Format::ns($hg->totalNs), Format::ns($hg->avgNs())),
                file: $hg->file,
                line: $hg->line,
                metrics: $metrics,
                callPath: $this->callPathForNode($node),
                funcId: $node?->funcId,
                httpGroupIndex: $idx,
            );
            break;
        }

        // 2b. Sequential outgoing HTTP calls that could run in parallel
        foreach ($this->httpChains() as $chain) {
            $saveable = $chain->saveableNs();
            if ($saveable < 2_000_000) {
                continue;
            }
            if ($chain === $coveredChain) {
                continue;
            }
            $coveredCallers[$chain->caller] = true;
            $node = $this->hottestNodeByName($chain->caller);
            $groupIdx = null;
            foreach ($this->httpGroups() as $idx => $hg) {
                if ($chain->startsAt($hg)) {
                    $groupIdx = $idx;
                    break;
                }
            }
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_HTTP_SEQ,
                badge: 'SEQ',
                title: sprintf('%d sequential HTTP calls', $chain->count),
                impact: 'save ~'.Format::ns($saveable),
                summary: sprintf('%s total -> ~%s in parallel (%s of %s)', Format::ns($chain->totalNs), Format::ns($chain->longestNs), Format::pct($saveable, $duration), $timeLabel),
                advice: sprintf('%d back-to-back HTTP calls took %s; in parallel ~%s (save ~%s).', $chain->count, Format::ns($chain->totalNs), Format::ns($chain->longestNs), Format::ns($saveable)),
                file: $chain->file,
                line: $chain->line,
                metrics: [
                    'Calls' => Format::count($chain->count).' back-to-back',
                    'Sequential' => Format::ns($chain->totalNs).' ('.Format::pct($chain->totalNs, $duration).')',
                    'Parallel est' => '~'.Format::ns($chain->longestNs),
                    'Potential save' => '~'.Format::ns($saveable),
                ],
                callPath: $this->callPathForNode($node),
                funcId: $node?->funcId,
                httpGroupIndex: $groupIdx,
                endpoints: $chain->endpoints,
            );
            break;
        }

        // 2c. Session lock wait (session_start blocking on concurrent session lock)
        $hasSessionDiag = false;
        if ($this->sessionCalls > 0
            && $this->sessionNs >= 10_000_000
            && (($this->sessionNs / $duration) >= 0.05 || $this->sessionNs >= 50_000_000)
        ) {
            $hasSessionDiag = true;
            $sessNode = $this->hottestNodeByName('session_start');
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
                title: 'session_start() lock wait',
                impact: Format::ns($this->sessionNs),
                summary: sprintf('Blocked %s (%s of %s) in %s', Format::ns($this->sessionNs), Format::pct($this->sessionNs, $duration), $timeLabel, $callerName),
                advice: sprintf("session_start() waited %s. Call session_write_close() early or pass ['read_and_close' => true] for read-only requests.", Format::ns($this->sessionNs)),
                file: $sessFile,
                line: $sessLine,
                metrics: [
                    'Session Wait' => Format::ns($this->sessionNs).' ('.Format::pct($this->sessionNs, $duration).')',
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

        // 5. Top userland memory allocator (prefers retained net memory when >= 512 KB)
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
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_MEMORY,
                badge: 'MEM',
                title: Format::cleanFuncName($memPick->name),
                impact: $memPick->selfNetAlloc >= 512 * 1024
                    ? $netStr.' net'
                    : Format::bytes($memPick->selfAlloc).' alloc',
                summary: sprintf('%s allocated, %s net', Format::bytes($memPick->selfAlloc), $netStr),
                advice: sprintf('%s allocated %s self (%s net retained, %s incl).', Format::cleanFuncName($memPick->name), Format::bytes($memPick->selfAlloc), $netStr, Format::bytes($memPick->inclAlloc)),
                file: $memPick->file,
                line: $memPick->line,
                metrics: [
                    'Self Alloc' => Format::bytes($memPick->selfAlloc).' ('.Format::pct($memPick->selfAlloc, $totalAlloc).')',
                    'Self Net' => $netStr,
                    'Incl Alloc' => Format::bytes($memPick->inclAlloc),
                    'Calls' => Format::count($memPick->calls),
                ],
                callPath: $this->callPathForNode($node),
                funcId: $memPick->id,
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
                || str_starts_with($f->name, 'pg_query')
                || str_starts_with($f->name, 'curl_')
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
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_CPU,
                badge: 'SELF',
                title: $cleanName,
                impact: Format::ns($f->selfNs).' self',
                summary: sprintf('%s of %s across %s %s', Format::pct($f->selfNs, $duration), $timeLabel, Format::count($f->calls), 1 === $f->calls ? 'call' : 'calls'),
                advice: sprintf('%s averaged %s self per call.', $cleanName, Format::ns(intdiv($f->selfNs, max(1, $f->calls)))),
                file: $f->file,
                line: $f->line,
                metrics: [
                    'Self Time' => Format::ns($f->selfNs).' ('.Format::pct($f->selfNs, $duration).')',
                    'Incl Time' => Format::ns($f->inclNs).' ('.Format::pct($f->inclNs, $duration).')',
                    'Self Alloc' => Format::bytes($f->selfAlloc),
                    'Calls' => Format::count($f->calls),
                ],
                callPath: $this->callPathForNode($node),
                funcId: $f->id,
            );
            break;
        }

        return $this->diagnostics = $out;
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

    public function isHttp(): bool
    {
        return '' !== $this->httpMethod && '' !== $this->httpUri;
    }
}
