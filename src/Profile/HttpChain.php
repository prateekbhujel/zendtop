<?php

declare(strict_types=1);

namespace ZendTop\Profile;

use ZendTop\Format;

final readonly class HttpChain
{
    /**
     * @param list<string> $endpoints Unique normalized endpoints in call order
     */
    public function __construct(
        public int $count,
        public int $startNs,
        public int $endNs,
        public int $totalNs,
        public int $longestNs,
        public array $endpoints,
        public string $caller,
        public string $file,
        public int $line,
    ) {}

    public function saveableNs(): int
    {
        return max(0, $this->totalNs - $this->longestNs);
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
}
