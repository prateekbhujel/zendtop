<?php

declare(strict_types=1);

namespace ZendTop\Profile;

final readonly class RedisEvent
{
    public function __construct(
        public string $cmd,
        public string $mode,
        public int $cmds,
        public int $keys,
        public int $ns,
        public int $alloc,
        public string $caller,
        public string $file,
        public int $line,
        public ?int $startNs = null,
        public string $ops = '',
        public bool $discarded = false,
        public bool $failed = false,
        public string $txDriver = '',
        public int $nodeId = -1,
        public ?int $process = 0,
        public int $dtorCall = 0,
        public bool $timedOut = false,
    ) {}
}
