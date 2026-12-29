<?php

declare(strict_types=1);

namespace ZendTop\Terminal;

use ZendTop\Format;

final class PosixTerminalDriver implements TerminalDriver
{
    private ?string $savedStty = null;
    private string $sttyTarget = '<&0';
    private string $inBuf = '';
    private bool $eof = false;
    /** @var array{cols: int, rows: int}|null */
    private ?array $cachedSize = null;
    private float $lastSizeCheck = 0.0;

    public function backendName(): string
    {
        return 'posix-tty';
    }

    private bool $altScreen = true;

    public function enter(bool $inline = false): void
    {
        $this->altScreen = !$inline;
        $this->eof = false;
        $saved = \function_exists('shell_exec') ? @shell_exec('stty -g <&0 2>/dev/null') : null;
        if (\is_string($saved) && '' !== trim($saved)) {
            $this->sttyTarget = '<&0';
            $this->savedStty = trim($saved);
        } elseif (\function_exists('shell_exec')) {
            $saved = @shell_exec('stty -g < /dev/tty 2>/dev/null');
            if (\is_string($saved) && '' !== trim($saved)) {
                $this->sttyTarget = '< /dev/tty';
                $this->savedStty = trim($saved);
            }
        }

        if (null !== $this->savedStty) {
            @shell_exec('stty -icanon -echo -isig min 0 time 0 '.$this->sttyTarget.' 2>/dev/null');
        }
        fwrite(\STDOUT, $inline ? "\e[?25l" : "\e[?1049h\e[?25l\e[2J\e[H");
        fflush(\STDOUT);
    }

    public function leave(): void
    {
        fwrite(\STDOUT, $this->altScreen ? "\e[0m\e[?25h\e[?1049l" : "\e[0m\e[?25h");
        fflush(\STDOUT);
        if (null !== $this->savedStty) {
            @shell_exec('stty '.escapeshellarg($this->savedStty).' '.$this->sttyTarget.' 2>/dev/null');
            $this->savedStty = null;
        }
        $this->inBuf = '';
        $this->eof = false;
    }

    public function size(): array
    {
        $now = microtime(true);
        if (null !== $this->cachedSize && ($now - $this->lastSizeCheck) < 0.30) {
            return $this->cachedSize;
        }
        $this->lastSizeCheck = $now;

        $out = \function_exists('shell_exec') ? @shell_exec('stty size '.$this->sttyTarget.' 2>/dev/null') : null;
        if ((!\is_string($out) || '' === trim($out)) && '<&0' !== $this->sttyTarget) {
            $out = @shell_exec('stty size <&0 2>/dev/null');
        }
        if (\is_string($out) && preg_match('/^(\d+)\s+(\d+)/', trim($out), $m)) {
            return $this->cachedSize = ['cols' => max(1, (int) $m[2]), 'rows' => max(1, (int) $m[1])];
        }
        $cols = (int) (getenv('COLUMNS') ?: 120);
        $rows = (int) (getenv('LINES') ?: 36);

        return $this->cachedSize = ['cols' => max(1, $cols), 'rows' => max(1, $rows)];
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
        $clean = Format::sanitizeText($title);
        fwrite(\STDOUT, "\e]0;{$clean}\x07");
        fflush(\STDOUT);
    }

    public function readKey(float $timeoutSec = 0.05): ?string
    {
        if ('' === $this->inBuf) {
            if ($this->eof) {
                return "\x03";
            }
            $this->fillBuffer($timeoutSec);
            if ('' === $this->inBuf && $this->eof) {
                return "\x03";
            }
        }

        while ('' !== $this->inBuf) {
            $b = $this->inBuf[0];

            if ("\e" === $b) {
                if (1 === \strlen($this->inBuf)) {
                    $this->fillBuffer(0.015);
                }
                if (1 === \strlen($this->inBuf)) {
                    $this->inBuf = '';

                    return 'escape';
                }
                $b1 = $this->inBuf[1];
                if ('[' === $b1) {
                    if (\strlen($this->inBuf) < 3) {
                        $this->fillBuffer(0.015);
                    }
                    $len = \strlen($this->inBuf);
                    $end = 2;
                    while ($end < $len && (\ord($this->inBuf[$end]) < 0x40 || \ord($this->inBuf[$end]) > 0x7E)) {
                        $end++;
                    }
                    if ($end < $len) {
                        $seq = substr($this->inBuf, 0, $end + 1);
                        $this->inBuf = substr($this->inBuf, $end + 1);
                        $mapped = match ($seq) {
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
                        if (null !== $mapped) {
                            return $mapped;
                        }
                        continue;
                    }
                } elseif ('O' === $b1) {
                    if (\strlen($this->inBuf) < 3) {
                        $this->fillBuffer(0.015);
                    }
                    if (\strlen($this->inBuf) >= 3) {
                        $seq = substr($this->inBuf, 0, 3);
                        $this->inBuf = substr($this->inBuf, 3);
                        $mapped = match ($seq) {
                            "\eOA" => 'up',
                            "\eOB" => 'down',
                            "\eOC" => 'right',
                            "\eOD" => 'left',
                            "\eOH" => 'home',
                            "\eOF" => 'end',
                            default => null,
                        };
                        if (null !== $mapped) {
                            return $mapped;
                        }
                        continue;
                    }
                }
                $this->inBuf = substr($this->inBuf, 1);

                return 'escape';
            }

            if (\ord($b) >= 0xc2) {
                $length = \ord($b) < 0xe0 ? 2 : (\ord($b) < 0xf0 ? 3 : 4);
                while (\strlen($this->inBuf) < $length) {
                    if (!$this->fillBuffer(0.015)) {
                        break;
                    }
                }
                $char = substr($this->inBuf, 0, $length);
                if (1 === preg_match('/^.$/usD', $char)) {
                    $this->inBuf = substr($this->inBuf, $length);

                    return $char;
                }
            }
            $this->inBuf = substr($this->inBuf, 1);

            return match ($b) {
                "\r", "\n" => 'enter',
                "\x7f", "\x08" => 'backspace',
                "\t" => 'tab',
                default => $b,
            };
        }

        return null;
    }

    private function fillBuffer(float $timeoutSec): bool
    {
        $read = [\STDIN];
        $write = null;
        $except = null;
        $sec = (int) floor(max(0.0, $timeoutSec));
        $usec = (int) ((max(0.0, $timeoutSec) - $sec) * 1_000_000);

        $ready = @stream_select($read, $write, $except, $sec, $usec);
        if (!$ready) {
            return false;
        }

        $chunk = fread(\STDIN, 64);
        if (\is_string($chunk) && '' !== $chunk) {
            $this->eof = false;
            $this->inBuf .= $chunk;

            return true;
        }
        if (false === $chunk || feof(\STDIN)) {
            $this->eof = true;
        }

        return false;
    }
}
