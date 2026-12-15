<?php

declare(strict_types=1);

namespace ZendTop\Tui;

use ZendTop\Profile\CallNode;

final readonly class FlameSpan
{
    public function __construct(
        public CallNode $node,
        public int $depth,
        public int $x,
        public int $width,
        public float $ratio,
    ) {}
}
