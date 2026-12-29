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
        if (null !== $this->fallback) {
            return $this->fallback->backendName();
        }

        return 'Windows' === \PHP_OS_FAMILY ? 'zendtop-win32' : 'zendtop-tty';
    }

    private ?TerminalDriver $fallback = null;

    public function enter(bool $inline = false): void
    {
        // Older extensions always switch to the alternate screen, hiding prompt receipts.
        $legacy = 0 === (new \ReflectionFunction('zendtop_tty_enter'))->getNumberOfParameters();
        if ($legacy ? (!$inline && \zendtop_tty_enter()) : \zendtop_tty_enter($inline)) {
            return;
        }

        $this->fallback = 'Windows' === \PHP_OS_FAMILY ? new WindowsTerminalDriver() : new PosixTerminalDriver();
        $this->fallback->enter($inline);
    }

    public function leave(): void
    {
        if (null !== $this->fallback) {
            $this->fallback->leave();
            $this->fallback = null;

            return;
        }
        \zendtop_tty_leave();
    }

    public function size(): array
    {
        if (null !== $this->fallback) {
            return $this->fallback->size();
        }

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
        if (null !== $this->fallback) {
            return $this->fallback->supportsTrueColor();
        }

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
        if (null !== $this->fallback) {
            $this->fallback->write($data);

            return;
        }

        fwrite(\STDOUT, $data);
        fflush(\STDOUT);
    }

    public function setTitle(string $title): void
    {
        if (null !== $this->fallback) {
            $this->fallback->setTitle($title);

            return;
        }

        $clean = Format::sanitizeText($title);
        fwrite(\STDOUT, "\e]0;{$clean}\x07");
        fflush(\STDOUT);
    }

    public function readKey(float $timeoutSec = 0.05): ?string
    {
        if (null !== $this->fallback) {
            return $this->fallback->readKey($timeoutSec);
        }
        $ms = max(0, (int) round($timeoutSec * 1000));

        return \zendtop_tty_read_key($ms);
    }
}
