<?php

declare(strict_types=1);

namespace ZendTop\Profile;

final readonly class HttpEvent
{
    public function __construct(
        public string $url,
        public int $ns,
        public int $alloc,
        public string $caller,
        public string $file,
        public int $line,
        public ?int $startNs = null,
    ) {}
}
