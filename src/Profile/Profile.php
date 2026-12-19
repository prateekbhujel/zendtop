<?php

declare(strict_types=1);

namespace ZendTop\Profile;

use ZendTop\Format;
use ZendTop\Sql\QueryNormalizer;

final class Profile
{
    /** @var list<SqlGroup>|null */
    private ?array $sqlGroups = null;

    /** @var list<Diagnostic>|null */
    private ?array $diagnostics = null;

    /**
     * @param array<int, FunctionStat> $funcs
     * @param array<int, CallNode>     $nodes
     * @param list<CallNode>           $roots
     * @param list<SqlEvent>           $sqlEvents
     * @param list<string>             $extraInternals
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
    ) {}

    public function totalMetric(string $mode): int
    {
        $sum = 0;
        foreach ($this->roots as $root) {
            $sum += $root->metric($mode);
        }

        return $sum > 0 ? $sum : ('memory' === $mode ? $this->peakMemBytes : $this->wallNs);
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

    public function nPlusOneCount(): int
    {
        $n = 0;
        foreach ($this->sqlGroups() as $g) {
            if (SqlGroup::SEVERITY_N_PLUS_ONE === $g->severity) {
                $n++;
            }
        }

        return $n;
    }

    public function hottestNodeForFunc(int $funcId): ?CallNode
    {
        $best = null;
        foreach ($this->nodes as $node) {
            if ($node->funcId === $funcId && (null === $best || $node->inclNs > $best->inclNs)) {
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
            $name = str_starts_with($cur->func->name, '{main:') ? '{main}' : $cur->func->name;
            $chain[] = $name;
            $cur = $cur->parentId >= 0 ? ($this->nodes[$cur->parentId] ?? null) : null;
        }

        return array_reverse($chain);
    }

    /**
     * Synthesizes top actionable findings (N+1 queries, slow SQL, memory spikes, CPU hotspots).
     *
     * @return list<Diagnostic>
     */
    public function diagnostics(): array
    {
        if (null !== $this->diagnostics) {
            return $this->diagnostics;
        }

        $out = [];
        $totalWall = max(1, $this->wallNs);
        $totalAlloc = max(1, $this->totalMetric('memory'));
        $coveredCallers = [];

        // 1. N+1 and slow SQL findings
        foreach ($this->sqlGroups() as $idx => $g) {
            if (SqlGroup::SEVERITY_N_PLUS_ONE !== $g->severity && SqlGroup::SEVERITY_SLOW !== $g->severity) {
                continue;
            }
            $isN1 = SqlGroup::SEVERITY_N_PLUS_ONE === $g->severity;
            $coveredCallers[$g->caller] = true;
            $displayCaller = $g->displayCaller();
            $node = $this->hottestNodeByName($g->caller);

            $out[] = new Diagnostic(
                kind: $isN1 ? Diagnostic::KIND_N_PLUS_ONE : Diagnostic::KIND_SQL_SLOW,
                badge: $isN1 ? 'N+1' : 'SQL',
                title: $displayCaller,
                impact: sprintf('%dx · %s', $g->count, Format::ns($g->totalNs)),
                summary: $isN1
                    ? sprintf('%dx (%s wall) at %s', $g->count, Format::pct($g->totalNs, $totalWall), $g->shortCallsite())
                    : sprintf('Max %s at %s', Format::ns($g->maxNs), $g->shortCallsite()),
                advice: $isN1
                    ? sprintf('Executed %dx in %s. Batch with IN (?) or eager-load.', $g->count, $displayCaller)
                    : 'Query >10ms. Check indexes and EXPLAIN.',
                file: $g->sourceFile(),
                line: $g->sourceLine(),
                metrics: [
                    'Executions' => Format::count($g->count).'x',
                    'Total SQL' => Format::ns($g->totalNs).' ('.Format::pct($g->totalNs, $totalWall).')',
                    'Avg Query' => Format::ns($g->avgNs()),
                    'Max Query' => Format::ns($g->maxNs),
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

        // 2. Top userland memory allocator (selfAlloc >= 512 KB or >= 25% of total alloc)
        foreach ($this->sortedFuncs('self_alloc') as $f) {
            if ($f->internal || str_starts_with($f->name, '{main')) {
                continue;
            }
            if ($f->selfAlloc < 512 * 1024 && ($f->selfAlloc / $totalAlloc) < 0.25) {
                break;
            }
            $node = $this->hottestNodeForFunc($f->id);
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_MEMORY,
                badge: 'MEM',
                title: $f->name,
                impact: Format::bytes($f->selfAlloc).' self',
                summary: sprintf('Allocates %s (%s of heap) across %s calls', Format::bytes($f->selfAlloc), Format::pct($f->selfAlloc, $totalAlloc), Format::count($f->calls)),
                advice: sprintf('%s allocates %s self (%s incl). Stream or reuse buffers.', $f->name, Format::bytes($f->selfAlloc), Format::bytes($f->inclAlloc)),
                file: $f->file,
                line: $f->line,
                metrics: [
                    'Self Alloc' => Format::bytes($f->selfAlloc).' ('.Format::pct($f->selfAlloc, $totalAlloc).')',
                    'Incl Alloc' => Format::bytes($f->inclAlloc),
                    'Self / Incl' => Format::ns($f->selfNs).' / '.Format::ns($f->inclNs),
                    'Calls' => Format::count($f->calls),
                ],
                callPath: $this->callPathForNode($node),
                funcId: $f->id,
            );
            break;
        }

        // 3. Top non-SQL CPU hotspot (userland or expensive internal)
        $cpuDenom = $this->processes > 1 ? max(1, $this->totalMetric('time')) : $totalWall;
        foreach ($this->sortedFuncs('self_ns') as $f) {
            if (str_starts_with($f->name, '{main')) {
                continue;
            }
            if (str_starts_with($f->name, 'PDO')
                || str_starts_with($f->name, 'mysqli')
                || str_starts_with($f->name, 'SQLite3')
                || str_starts_with($f->name, 'pg_query')
                || isset($coveredCallers[$f->name])
            ) {
                continue;
            }
            if (($f->selfNs / $cpuDenom) < 0.03) {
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
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_CPU,
                badge: 'CPU',
                title: $f->name,
                impact: Format::ns($f->selfNs).' self',
                summary: sprintf('%s of %s across %s calls', Format::pct($f->selfNs, $cpuDenom), $this->processes > 1 ? 'total time' : 'wall time', Format::count($f->calls)),
                advice: sprintf('%s spends %s self across %s calls (%s avg).', $f->name, Format::ns($f->selfNs), Format::count($f->calls), Format::ns(intdiv($f->selfNs, max(1, $f->calls)))),
                file: $f->file,
                line: $f->line,
                metrics: [
                    'Self Time' => Format::ns($f->selfNs).' ('.Format::pct($f->selfNs, $cpuDenom).')',
                    'Incl Time' => Format::ns($f->inclNs).' ('.Format::pct($f->inclNs, $cpuDenom).')',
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
        if ('' !== $this->httpMethod && '' !== $this->httpUri) {
            return $this->httpMethod.' '.$this->httpUri;
        }

        return '' !== $this->script ? basename($this->script) : basename($this->sourcePath);
    }

    public function isHttp(): bool
    {
        return '' !== $this->httpMethod && '' !== $this->httpUri;
    }
}
