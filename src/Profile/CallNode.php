<?php

declare(strict_types=1);

namespace ZendTop\Profile;

final class CallNode
{
    /** @var list<self> */
    public array $children = [];

    public function __construct(
        public readonly int $id,
        public readonly int $parentId,
        public readonly int $funcId,
        public readonly FunctionStat $func,
        public readonly int $calls,
        public readonly int $selfNs,
        public readonly int $inclNs,
        public readonly int $selfAlloc,
        public readonly int $inclAlloc,
        public readonly int $selfNetAlloc = 0,
        public readonly int $inclNetAlloc = 0,
    ) {}

    public function metric(string $mode): int
    {
        return 'memory' === $mode ? $this->inclAlloc : $this->inclNs;
    }

    public function selfMetric(string $mode): int
    {
        return 'memory' === $mode ? $this->selfAlloc : $this->selfNs;
    }
}
