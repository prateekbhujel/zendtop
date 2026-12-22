<?php

declare(strict_types=1);

namespace ZendTop\Terminal;

interface TerminalDriver
{
    public function backendName(): string;

    public function enter(bool $inline = false): void;

    public function leave(): void;

    /** @return array{cols: int, rows: int} */
    public function size(): array;

    public function supportsTrueColor(): bool;

    public function write(string $data): void;

    public function setTitle(string $title): void;

    /**
     * Returns normalized key token: 'up','down','left','right','enter','backspace','escape','tab','resize','pageup','pagedown', single printable char, or null on timeout.
     */
    public function readKey(float $timeoutSec = 0.05): ?string;
}
