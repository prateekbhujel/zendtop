<?php

declare(strict_types=1);

namespace ZendTop\Terminal;

use ZendTop\Format;

/**
 * Built-in native C terminal driver backed by ext/zendtop (zendtop_tty_*).
 * Provides zero-fork ioctl/Win32 viewport sizing, UTF-8 CP65001 console setup,
 * non-blocking raw keypresses, and instant SIGWINCH / WINDOW_BUFFER_SIZE_EVENT resizes.
 */
final class ZendTopTerminalDriver implements TerminalDriver
{
    public static function isAvailable(): bool
    {
        return \function_exists('zendtop_tty_enter')
            && \function_exists('zendtop_tty_leave')
            && \function_exists('zendtop_tty_size')
            && \function_exists('zendtop_tty_read_key');
    }

    public function backendName(): string
    {
        return 'Windows' === \PHP_OS_FAMILY ? 'zendtop-win32' : 'zendtop-tty';
    }

    private bool $altScreen = true;

    public function enter(bool $inline = false): void
    {
        $this->altScreen = !$inline;
        $supportsInline = (new \ReflectionFunction('zendtop_tty_enter'))->getNumberOfParameters() >= 1;
        $ok = $supportsInline ? \zendtop_tty_enter($inline) : \zendtop_tty_enter();
        if (!$ok) {
            fwrite(\STDOUT, $inline ? "\e[?25l" : "\e[?1049h\e[?25l\e[2J\e[H");
            fflush(\STDOUT);
        }
    }

    public function leave(): void
    {
        \zendtop_tty_leave();
        if (!$this->altScreen) {
            fwrite(\STDOUT, "\e[0m\e[?25h");
            fflush(\STDOUT);
        }
    }

    public function size(): array
    {
        $size = \zendtop_tty_size();
        if (\is_array($size) && isset($size['cols'], $size['rows']) && $size['cols'] > 0 && $size['rows'] > 0) {
            return ['cols' => (int) $size['cols'], 'rows' => (int) $size['rows']];
        }

        $cols = (int) (getenv('COLUMNS') ?: 120);
        $rows = (int) (getenv('LINES') ?: 34);

        return ['cols' => max(20, $cols), 'rows' => max(8, $rows)];
    }

    public function supportsTrueColor(): bool
    {
        if ('Windows' === \PHP_OS_FAMILY) {
            return true;
        }
        $ct = strtolower((string) getenv('COLORTERM'));
        if (str_contains($ct, 'truecolor') || str_contains($ct, '24bit')) {
            return true;
        }
        $tp = (string) getenv('TERM_PROGRAM');
        if ('Apple_Terminal' === $tp) {
            return false;
        }

        return \in_array($tp, ['iTerm.app', 'WezTerm', 'ghostty', 'vscode', 'Hyper', 'WarpTerminal', 'Alacritty', 'kitty'], true);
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
        $ms = max(0, (int) round($timeoutSec * 1000));

        return \zendtop_tty_read_key($ms);
    }
}
