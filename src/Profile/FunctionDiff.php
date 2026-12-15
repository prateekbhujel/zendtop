<?php

declare(strict_types=1);

namespace ZendTop\Profile;

final readonly class FunctionDiff
{
    public function __construct(
        public string $name,
        public int $beforeCalls,
        public int $afterCalls,
        public int $beforeSelfNs,
        public int $afterSelfNs,
        public int $beforeInclNs,
        public int $afterInclNs,
        public int $beforeAlloc,
        public int $afterAlloc,
    ) {}

    public function selfDeltaNs(): int
    {
        return $this->afterSelfNs - $this->beforeSelfNs;
    }

    public function inclDeltaNs(): int
    {
        return $this->afterInclNs - $this->beforeInclNs;
    }

    public function allocDelta(): int
    {
        return $this->afterAlloc - $this->beforeAlloc;
    }
}
