<?php

declare(strict_types=1);

namespace ZendTop\Profile;

use ZendTop\Sql\QueryNormalizer;

final class Profile
{
    /** @var list<SqlGroup>|null */
    private ?array $sqlGroups = null;

    /**
     * @param array<int, FunctionStat> $funcs
     * @param array<int, CallNode>     $nodes
     * @param list<CallNode>           $roots
     * @param list<SqlEvent>           $sqlEvents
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

    public function displayScript(): string
    {
        return '' !== $this->script ? basename($this->script) : basename($this->sourcePath);
    }
}
