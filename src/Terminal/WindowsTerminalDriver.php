<?php

declare(strict_types=1);

namespace ZendTop\Terminal;

use ZendTop\Format;

/**
 * Fallback Windows console driver when neither ext-terminal nor zendtop native TTY is loaded.
 * Uses sapi_windows_vt100_support() for TrueColor ANSI and ext-ffi (msvcrt/kernel32) when enabled.
 */
final class WindowsTerminalDriver implements TerminalDriver
{
    private ?\FFI $msvcrt = null;
    private ?\FFI $kernel32 = null;
    private int $origOutCp = 0;
    private string $line = '';
    private string $pendingBytes = '';
    /** @var array{cols: int, rows: int}|null */
    private ?array $cachedSize = null;
    private float $lastSizeCheck = 0.0;

    public function __construct()
    {
        if (\extension_loaded('ffi') && class_exists(\FFI::class)) {
            try {
                $this->msvcrt = \FFI::cdef('int _kbhit(void); int _getch(void);', 'msvcrt.dll');
                $this->kernel32 = \FFI::cdef(
                    'typedef struct { short X; short Y; } COORD;'
                    .'typedef struct { short Left; short Top; short Right; short Bottom; } SMALL_RECT;'
                    .'typedef struct { COORD dwSize; COORD dwCursorPosition; unsigned short wAttributes; SMALL_RECT srWindow; COORD dwMaximumWindowSize; } CONSOLE_SCREEN_BUFFER_INFO;'
                    .'void* GetStdHandle(unsigned long nStdHandle);'
                    .'int GetConsoleScreenBufferInfo(void* hConsoleOutput, CONSOLE_SCREEN_BUFFER_INFO* lpConsoleScreenBufferInfo);'
                    .'unsigned int GetConsoleOutputCP(void);'
                    .'int SetConsoleOutputCP(unsigned int wCodePageID);',
                    'kernel32.dll',
                );
            } catch (\Throwable) {
                $this->msvcrt = null;
                $this->kernel32 = null;
            }
        }
    }

    public function backendName(): string
    {
        return null !== $this->msvcrt ? 'windows-con (ffi)' : 'windows-con';
    }

    private bool $altScreen = true;

    public function enter(bool $inline = false): void
    {
        $this->altScreen = !$inline;
        $this->pendingBytes = '';
        if (\function_exists('sapi_windows_vt100_support')) {
            @sapi_windows_vt100_support(\STDOUT, true);
        }
        if (null !== $this->kernel32) {
            try {
                $this->origOutCp = (int) $this->kernel32->GetConsoleOutputCP();
                $this->kernel32->SetConsoleOutputCP(65001);
            } catch (\Throwable) {
            }
        }
        fwrite(\STDOUT, $inline ? "\e[?25l" : "\e[?1049h\e[?25l\e[2J\e[H");
        fflush(\STDOUT);
    }

    public function leave(): void
    {
        $this->line = '';
        $this->pendingBytes = '';
        fwrite(\STDOUT, $this->altScreen ? "\e[0m\e[?25h\e[?1049l" : "\e[0m\e[?25h");
        fflush(\STDOUT);
        if (null !== $this->kernel32 && $this->origOutCp > 0) {
            try {
                $this->kernel32->SetConsoleOutputCP($this->origOutCp);
            } catch (\Throwable) {
            }
        }
    }

    public function size(): array
    {
        if (null !== $this->kernel32) {
            try {
                $hOut = $this->kernel32->GetStdHandle(0xFFFFFFF5); // STD_OUTPUT_HANDLE (-11)
                $csbi = $this->kernel32->new('CONSOLE_SCREEN_BUFFER_INFO');
                if (0 !== $this->kernel32->GetConsoleScreenBufferInfo($hOut, \FFI::addr($csbi))) {
                    $cols = (int) ($csbi->srWindow->Right - $csbi->srWindow->Left + 1);
                    $rows = (int) ($csbi->srWindow->Bottom - $csbi->srWindow->Top + 1);
                    if ($cols > 0 && $rows > 0) {
                        return $this->cachedSize = ['cols' => $cols, 'rows' => $rows];
                    }
                }
            } catch (\Throwable) {
            }
        }

        $now = microtime(true);
        if (null !== $this->cachedSize && ($now - $this->lastSizeCheck) < 1.0) {
            return $this->cachedSize;
        }
        $this->lastSizeCheck = $now;

        $out = \function_exists('shell_exec') ? @shell_exec('mode con 2>NUL') : null;
        if (\is_string($out)) {
            $parsed = self::parseModeConSize($out);
            if (null !== $parsed) {
                return $this->cachedSize = $parsed;
            }
        }

        $cols = (int) (getenv('COLUMNS') ?: 120);
        $rows = (int) (getenv('LINES') ?: 34);

        return $this->cachedSize = ['cols' => max(1, $cols), 'rows' => max(1, $rows)];
    }

    /** @return array{cols: int, rows: int}|null */
    public static function parseModeConSize(string $output): ?array
    {
        $cols = null;
        $rows = null;
        if (preg_match('/Lines:\s*(\d+).*?Columns:\s*(\d+)/is', $output, $m)) {
            $rows = (int) $m[1];
            $cols = (int) $m[2];
        } elseif (preg_match('/Columns:\s*(\d+).*?Lines:\s*(\d+)/is', $output, $m)) {
            $cols = (int) $m[1];
            $rows = (int) $m[2];
        }
        if (null === $cols || null === $rows) {
            return null;
        }
        // Classic Windows cmd/PowerShell reports scrollback buffer lines (e.g. 9001) instead of viewport height
        if ($rows > 200) {
            $rows = 30;
        }

        return ['cols' => max(1, $cols), 'rows' => max(1, $rows)];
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
        $clean = Format::sanitizeText($title);
        fwrite(\STDOUT, "\e]0;{$clean}\x07");
        fflush(\STDOUT);
    }

    public function readKey(float $timeoutSec = 0.05): ?string
    {
        if (null !== $this->msvcrt) {
            $fillMore = function (int $waitMs): void {
                $waitDeadline = hrtime(true) + ($waitMs * 1_000_000);
                while (hrtime(true) < $waitDeadline) {
                    if (0 !== $this->msvcrt->_kbhit()) {
                        $next = $this->msvcrt->_getch();
                        if (0 !== $next && 224 !== $next) {
                            $this->pendingBytes .= \chr($next & 0xFF);
                        }

                        return;
                    }
                    usleep(1_000);
                }
            };

            $deadline = hrtime(true) + (int) ($timeoutSec * 1_000_000_000);
            for (;;) {
                while ('' !== $this->pendingBytes) {
                    if ("\e" === $this->pendingBytes[0]) {
                        $decoded = self::decodeVtEscape($this->pendingBytes, $fillMore);
                        if (null !== $decoded) {
                            return $decoded;
                        }
                        continue;
                    }
                    $byte = \ord($this->pendingBytes[0]);
                    $this->pendingBytes = substr($this->pendingBytes, 1);

                    return match ($byte) {
                        13, 10 => 'enter',
                        8, 127 => 'backspace',
                        9 => 'tab',
                        3 => "\x03",
                        default => \chr($byte),
                    };
                }

                if (0 !== $this->msvcrt->_kbhit()) {
                    $ch = $this->msvcrt->_getch();
                    if (0 === $ch || 224 === $ch) {
                        $ext = $this->msvcrt->_getch();

                        return match ($ext) {
                            72 => 'up',
                            80 => 'down',
                            75 => 'left',
                            77 => 'right',
                            71 => 'home',
                            79 => 'end',
                            73 => 'pageup',
                            81 => 'pagedown',
                            83 => 'delete',
                            default => null,
                        };
                    }

                    if (27 === $ch) {
                        $this->pendingBytes .= "\e";
                        continue;
                    }

                    return match ($ch) {
                        13, 10 => 'enter',
                        8, 127 => 'backspace',
                        9 => 'tab',
                        3 => "\x03",
                        default => \chr($ch & 0xFF),
                    };
                }

                if (hrtime(true) >= $deadline) {
                    return null;
                }
                usleep(5_000);
            }
        }

        // Cooked input is delivered one line at a time. Leave the next line for the next prompt.
        if ('' === $this->line) {
            $line = fgets(\STDIN);
            if (false === $line) {
                return "\x03";
            }
            $this->line = str_replace("\r\n", "\n", $line);
        }
        $ch = preg_match('/^./us', $this->line, $match) ? $match[0] : $this->line[0];
        $this->line = substr($this->line, \strlen($ch));

        return match ($ch) {
            "\r", "\n" => 'enter',
            "\x7f", "\x08" => 'backspace',
            "\e" => 'escape',
            "\t" => 'tab',
            default => $ch,
        };
    }

    /**
     * Decodes a VT escape sequence at the front of $buf, preserving non-sequence follow-up bytes.
     *
     * @param callable(int): void $fillMore
     */
    public static function decodeVtEscape(string &$buf, callable $fillMore): ?string
    {
        if ('' === $buf || "\e" !== $buf[0]) {
            return null;
        }

        if (1 === \strlen($buf)) {
            $fillMore(15);
        }
        if (1 === \strlen($buf)) {
            $buf = '';

            return 'escape';
        }

        $b1 = $buf[1];
        if ('[' === $b1) {
            $end = 2;
            while ($end < 34) {
                while ($end >= \strlen($buf)) {
                    $before = \strlen($buf);
                    $fillMore(15);
                    if (\strlen($buf) === $before) {
                        break 2;
                    }
                }
                $ord = \ord($buf[$end]);
                if ($ord >= 0x40 && $ord <= 0x7E) {
                    $seq = substr($buf, 0, $end + 1);
                    $buf = substr($buf, $end + 1);

                    return match ($seq) {
                        "\e[A" => 'up',
                        "\e[B" => 'down',
                        "\e[C" => 'right',
                        "\e[D" => 'left',
                        "\e[H", "\e[1~", "\e[7~" => 'home',
                        "\e[F", "\e[4~", "\e[8~" => 'end',
                        "\e[5~" => 'pageup',
                        "\e[6~" => 'pagedown',
                        "\e[3~" => 'delete',
                        "\e[Z" => 'backtab',
                        default => null,
                    };
                }
                if ($ord < 0x20 || $ord > 0x3F) {
                    break;
                }
                $end++;
            }

            $buf = substr($buf, 1);

            return 'escape';
        }

        if ('O' === $b1) {
            if (\strlen($buf) < 3) {
                $fillMore(15);
            }
            if (\strlen($buf) >= 3) {
                $seq = substr($buf, 0, 3);
                $buf = substr($buf, 3);

                return match ($seq) {
                    "\eOA" => 'up',
                    "\eOB" => 'down',
                    "\eOC" => 'right',
                    "\eOD" => 'left',
                    "\eOH" => 'home',
                    "\eOF" => 'end',
                    default => null,
                };
            }
        }

        $buf = substr($buf, 1);

        return 'escape';
    }
}
