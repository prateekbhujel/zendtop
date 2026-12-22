<?php

declare(strict_types=1);

namespace ZendTop\Profile;

use ZendTop\Format;

final readonly class HttpGroup
{
    public const SEVERITY_OK = 'ok';
    public const SEVERITY_SLOW = 'slow';
    public const SEVERITY_N_PLUS_ONE = 'n+1';

    public function __construct(
        public string $normalizedUrl,
        public string $sampleUrl,
        public string $caller,
        public string $file,
        public int $line,
        public int $count,
        public int $totalNs,
        public int $maxNs,
        public int $totalAlloc,
        public string $severity,
        public int $overlapNs = 0,
        public int $nodeId = -1,
        public int $inPdoTxCount = 0,
    ) {}

    public function wallNs(): int
    {
        return $this->totalNs - $this->overlapNs;
    }

    public function avgNs(): int
    {
        return $this->count > 0 ? intdiv($this->totalNs, $this->count) : 0;
    }

    public function displayCaller(): string
    {
        return Format::cleanFuncName($this->caller);
    }

    public function tableLocation(): string
    {
        if ('' !== $this->file) {
            return basename($this->file).($this->line > 0 ? ':'.$this->line : '');
        }

        return Format::cleanFuncName($this->caller);
    }

    public function shortCallsite(): string
    {
        $loc = '' !== $this->file ? basename($this->file).($this->line > 0 ? ':'.$this->line : '') : '';

        return '' !== $loc ? "{$this->caller} ({$loc})" : $this->caller;
    }
}
