<?php

declare(strict_types=1);

namespace ZendTop\Terminal;

/**
 * Native Windows console driver (cmd.exe, PowerShell, Windows Terminal).
 * Uses PHP's built-in sapi_windows_vt100_support() for TrueColor ANSI rendering
 * and ext-ffi (msvcrt.dll _kbhit/_getch) for non-blocking raw keypresses when available.
 */
final class WindowsTerminalDriver implements TerminalDriver
{
    private ?\FFI $msvcrt = null;

    public function __construct()
    {
        if (\extension_loaded('ffi') && class_exists(\FFI::class)) {
            try {
                $this->msvcrt = \FFI::cdef('int _kbhit(void); int _getch(void);', 'msvcrt.dll');
            } catch (\Throwable) {
                $this->msvcrt = null;
            }
        }
    }

    public function backendName(): string
    {
        return null !== $this->msvcrt ? 'windows-con (ffi)' : 'windows-con';
    }

    public function enter(): void
    {
        if (\function_exists('sapi_windows_vt100_support')) {
            @sapi_windows_vt100_support(\STDOUT, true);
        }
        fwrite(\STDOUT, "\e[?1049h\e[?25l\e[2J\e[H");
        fflush(\STDOUT);
    }

    public function leave(): void
    {
        fwrite(\STDOUT, "\e[0m\e[?25h\e[?1049l");
        fflush(\STDOUT);
    }

    public function size(): array
    {
        $out = @shell_exec('mode con 2>NUL');
        if (\is_string($out)) {
            $parsed = self::parseModeConSize($out);
            if (null !== $parsed) {
                return $parsed;
            }
        }

        $cols = (int) (getenv('COLUMNS') ?: 120);
        $rows = (int) (getenv('LINES') ?: 34);

        return ['cols' => max(40, $cols), 'rows' => max(16, $rows)];
    }

    /** @return array{cols: int, rows: int}|null */
    public static function parseModeConSize(string $output): ?array
    {
        if (preg_match('/Lines:\s*(\d+).*?Columns:\s*(\d+)/is', $output, $m)) {
            return ['cols' => max(40, (int) $m[2]), 'rows' => max(16, (int) $m[1])];
        }
        if (preg_match('/Columns:\s*(\d+).*?Lines:\s*(\d+)/is', $output, $m)) {
            return ['cols' => max(40, (int) $m[1]), 'rows' => max(16, (int) $m[2])];
        }

        return null;
    }

    public function supportsTrueColor(): bool
    {
        return '' !== (string) getenv('WT_SESSION')
            || 'truecolor' === strtolower((string) getenv('COLORTERM'))
            || '24bit' === strtolower((string) getenv('COLORTERM'))
            || \function_exists('sapi_windows_vt100_support');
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
        if (null !== $this->msvcrt) {
            $deadline = hrtime(true) + (int) ($timeoutSec * 1_000_000_000);
            while (hrtime(true) < $deadline) {
                if (0 !== $this->msvcrt->_kbhit()) {
                    $ch = $this->msvcrt->_getch();
                    if (0 === $ch || 224 === $ch) {
                        $ext = $this->msvcrt->_getch();

                        return match ($ext) {
                            72 => 'up',
                            80 => 'down',
                            75 => 'left',
                            77 => 'right',
                            73 => 'pageup',
                            81 => 'pagedown',
                            default => null,
                        };
                    }

                    return match ($ch) {
                        13, 10 => 'enter',
                        8 => 'backspace',
                        27 => 'escape',
                        9 => 'tab',
                        3 => "\x03",
                        default => \chr($ch & 0xFF),
                    };
                }
                usleep(5_000);
            }

            return null;
        }

        // Fallback when ext-ffi is not enabled: read single char from STDIN
        $ch = @fgetc(\STDIN);
        if (false === $ch) {
            usleep((int) ($timeoutSec * 1_000_000));

            return null;
        }

        return match ($ch) {
            "\r", "\n" => 'enter',
            "\x7f", "\x08" => 'backspace',
            "\e" => 'escape',
            "\t" => 'tab',
            default => $ch,
        };
    }
}
