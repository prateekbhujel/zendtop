<?php

declare(strict_types=1);

namespace ZendTop\Profile;

use ZendTop\Format;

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

    public function displayCaller(): string
    {
        if (str_starts_with($this->caller, '{main:')) {
            $blade = Format::bladeViewPath($this->file);
            if (null !== $blade) {
                return $blade;
            }
        }

        return $this->caller;
    }

    public function shortCallsite(): string
    {
        if (str_starts_with($this->caller, '{main:')) {
            $blade = Format::bladeViewPath($this->file);
            if (null !== $blade) {
                return $this->line > 0 ? "{$blade} (compiled:{$this->line})" : $blade;
            }
        }

        $loc = '' !== $this->file ? basename($this->file).($this->line > 0 ? ':'.$this->line : '') : '';

        return '' !== $loc ? "{$this->caller} ({$loc})" : $this->caller;
    }
}
