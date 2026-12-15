<?php

declare(strict_types=1);

namespace ZendTop\Terminal;

final class PosixTerminalDriver implements TerminalDriver
{
    private ?string $savedStty = null;

    public function backendName(): string
    {
        return 'posix-tty (fallback)';
    }

    public function enter(): void
    {
        $saved = @shell_exec('stty -g < /dev/tty 2>/dev/null');
        if (\is_string($saved) && '' !== trim($saved)) {
            $this->savedStty = trim($saved);
            @shell_exec('stty -icanon -echo min 0 time 0 < /dev/tty 2>/dev/null');
        }
        stream_set_blocking(\STDIN, false);
        fwrite(\STDOUT, "\e[?1049h\e[?25l\e[2J\e[H");
        fflush(\STDOUT);
    }

    public function leave(): void
    {
        fwrite(\STDOUT, "\e[0m\e[?25h\e[?1049l");
        fflush(\STDOUT);
        if (null !== $this->savedStty) {
            @shell_exec('stty '.escapeshellarg($this->savedStty).' < /dev/tty 2>/dev/null');
            $this->savedStty = null;
        }
    }

    public function size(): array
    {
        $out = @shell_exec('stty size < /dev/tty 2>/dev/null');
        if (\is_string($out) && preg_match('/^(\d+)\s+(\d+)/', trim($out), $m)) {
            return ['cols' => max(40, (int) $m[2]), 'rows' => max(16, (int) $m[1])];
        }
        $cols = (int) (getenv('COLUMNS') ?: 120);
        $rows = (int) (getenv('LINES') ?: 36);

        return ['cols' => max(40, $cols), 'rows' => max(16, $rows)];
    }

    public function supportsTrueColor(): bool
    {
        $ct = strtolower((string) getenv('COLORTERM'));

        return str_contains($ct, 'truecolor') || str_contains($ct, '24bit');
    }

    public function write(string $data): void
    {
        fwrite(\STDOUT, $data);
        fflush(\STDOUT);
    }

    public function setTitle(string $title): void
    {
        fwrite(\STDOUT, "\e]0;{$title}\x07");
        fflush(\STDOUT);
    }

    public function readKey(float $timeoutSec = 0.05): ?string
    {
        $read = [\STDIN];
        $write = null;
        $except = null;
        $sec = (int) floor($timeoutSec);
        $usec = (int) (($timeoutSec - $sec) * 1_000_000);

        $ready = @stream_select($read, $write, $except, $sec, $usec);
        if (!$ready) {
            return null;
        }

        $buf = fread(\STDIN, 16);
        if (false === $buf || '' === $buf) {
            return null;
        }

        return match ($buf) {
            "\e[A", "\eOA" => 'up',
            "\e[B", "\eOB" => 'down',
            "\e[C", "\eOC" => 'right',
            "\e[D", "\eOD" => 'left',
            "\e[5~" => 'pageup',
            "\e[6~" => 'pagedown',
            "\r", "\n" => 'enter',
            "\x7f", "\x08" => 'backspace',
            "\e" => 'escape',
            "\t" => 'tab',
            default => $buf[0],
        };
    }
}
