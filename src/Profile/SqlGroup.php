<?php

declare(strict_types=1);

namespace ZendTop\Profile;

final readonly class SqlGroup
{
    public const SEVERITY_OK = 'ok';
    public const SEVERITY_DUP = 'dup';
    public const SEVERITY_SLOW = 'slow';
    public const SEVERITY_N_PLUS_ONE = 'n+1';

    public function __construct(
        public string $normalizedSql,
        public string $sampleSql,
        public string $caller,
        public string $file,
        public int $line,
        public int $count,
        public int $totalNs,
        public int $maxNs,
        public int $totalAlloc,
        public string $severity,
    ) {}

    public function avgNs(): int
    {
        return $this->count > 0 ? intdiv($this->totalNs, $this->count) : 0;
    }

    public function shortCallsite(): string
    {
        $loc = '' !== $this->file ? basename($this->file).($this->line > 0 ? ':'.$this->line : '') : '';

        return '' !== $loc ? "{$this->caller} ({$loc})" : $this->caller;
    }
}
