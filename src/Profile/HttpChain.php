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
        public bool $singleCallsite = true,
    ) {}

    public function startsAt(HttpGroup $group): bool
    {
        return $this->endpoints[0] === $group->normalizedUrl
            && $this->caller === $group->caller
            && $this->file === $group->file
            && $this->line === $group->line;
    }

    public function covers(HttpGroup $group): bool
    {
        return $this->singleCallsite && 1 === \count($this->endpoints)
            && $this->count === $group->count && $this->startsAt($group);
    }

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
