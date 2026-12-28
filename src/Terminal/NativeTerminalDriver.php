<?php

declare(strict_types=1);

namespace ZendTop\Terminal;

use Io\Terminal\Key;
use Io\Terminal\ModeToken;
use Io\Terminal\Terminal;
use Time\Duration;
use ZendTop\Format;

final class NativeTerminalDriver implements TerminalDriver
{
    private Terminal $term;
    private bool $fromStdio;
    private bool $altScreen = true;
    private ?ModeToken $mode = null;

    public function __construct()
    {
        // The core API does not include the standalone extension's output helpers.
        $this->fromStdio = method_exists(Terminal::class, 'fromStdio');
        $this->term = $this->fromStdio ? Terminal::fromStdio() : Terminal::open();
    }

    public static function isAvailable(): bool
    {
        if (!class_exists(Terminal::class, false)) {
            return false;
        }
        if (method_exists(Terminal::class, 'fromStdio')) {
            return class_exists(Duration::class, false) && method_exists(Duration::class, 'fromMicroseconds');
        }

        return method_exists(Terminal::class, 'open');
    }

    public function backendName(): string
    {
        return $this->fromStdio ? 'Io\\Terminal' : 'ext-terminal';
    }

    public function enter(bool $inline = false): void
    {
        $this->altScreen = !$inline;
        if (!$this->fromStdio) {
            $this->term->enableAnsi();
        } elseif (\function_exists('sapi_windows_vt100_support')) {
            @sapi_windows_vt100_support(\STDOUT, true);
        }
        $mode = $this->term->enableRawMode();
        if ($mode instanceof ModeToken) {
            $this->mode = $mode;
        }
        $this->write($inline ? "\e[?25l" : "\e[?1049h\e[?25l\e[2J\e[H");
    }

    public function leave(): void
    {
        $this->write($this->altScreen ? "\e[0m\e[?25h\e[?1049l" : "\e[0m\e[?25h");
        if (null !== $this->mode) {
            $this->term->restoreMode($this->mode);
            $this->mode = null;
        }
    }

    public function size(): array
    {
        $size = $this->fromStdio ? $this->term->getDimensions() : $this->term->getSize();
        if (null === $size || false === $size) {
            return ['cols' => 120, 'rows' => 36];
        }

        return ['cols' => max(1, $size->columns ?? $size->cols), 'rows' => max(1, $size->rows)];
    }

    public function supportsTrueColor(): bool
    {
        if ('Apple_Terminal' === (string) getenv('TERM_PROGRAM')) {
            return false;
        }

        if ($this->fromStdio) {
            return 'Windows' === \PHP_OS_FAMILY || \in_array(strtolower((string) getenv('COLORTERM')), ['truecolor', '24bit'], true);
        }

        return $this->term->supportsTrueColor();
    }

    public function write(string $data): void
    {
        if ($this->fromStdio) {
            fwrite(\STDOUT, $data);
            fflush(\STDOUT);
        } else {
            $this->term->write($data);
        }
    }

    public function setTitle(string $title): void
    {
        $title = Format::sanitizeText($title);
        if ($this->fromStdio) {
            $this->write("\e]0;{$title}\x07");
        } else {
            $this->term->setTitle($title);
        }
    }

    public function readKey(float $timeoutSec = 0.05): ?string
    {
        try {
            $key = $this->term->readKey($this->fromStdio
                ? Duration::fromMicroseconds((int) round(max(0, $timeoutSec) * 1_000_000))
                : $timeoutSec);
        } catch (\Io\Terminal\EofException) {
            return "\x03";
        }
        if ($key instanceof Key) {
            return match ($key->name) {
                'Up', 'Down', 'Left', 'Right', 'Enter', 'Backspace', 'Escape', 'Tab',
                'Resize', 'PageUp', 'PageDown', 'Home', 'End', 'Delete' => strtolower($key->name),
                'ShiftTab' => 'backtab',
                default => null,
            };
        }

        return \is_string($key) && '' !== $key ? $key : null;
    }
}
