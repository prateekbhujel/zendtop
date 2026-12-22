<?php

declare(strict_types=1);

namespace ZendTop\Tui;

final class ChoiceOption
{
    public function __construct(
        public readonly string $key,
        public readonly string $label,
        public readonly string $detail,
        public readonly mixed $value,
    ) {}
}
