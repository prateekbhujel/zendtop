<?php

declare(strict_types=1);

namespace ZendTop\Profile;

final readonly class SqlEvent
{
    public function __construct(
        public string $sql,
        public int $ns,
        public int $alloc,
        public string $caller,
        public string $file,
        public int $line,
        public ?int $startNs = null,
        public string $driver = '',
        public bool $async = false,
        public int $nodeId = -1,
        public ?int $process = 0,
        public int $dtorCall = 0,
        public ?int $planId = null,
        public int $connId = 0,
    ) {}

    public function shortCallsite(): string
    {
        $loc = '' !== $this->file ? basename($this->file).($this->line > 0 ? ':'.$this->line : '') : '';

        return '' !== $loc ? "{$this->caller} ({$loc})" : $this->caller;
    }
}
