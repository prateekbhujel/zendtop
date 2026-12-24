<?php

declare(strict_types=1);

namespace ZendTop\Profile;

final readonly class WorkerDtorCall
{
    public function __construct(
        public int $id,
        public int $nodeId,
        public ?int $firstCtorCapture,
    ) {}
}
