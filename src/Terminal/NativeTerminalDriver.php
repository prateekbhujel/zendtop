<?php

declare(strict_types=1);

namespace ZendTop\Terminal;

use Io\Terminal\Key;
use Io\Terminal\ModeToken;
use Io\Terminal\Terminal;
use ZendTop\Format;

final class NativeTerminalDriver implements TerminalDriver
{
    private Terminal $term;
    private ?ModeToken $mode = null;

    public function __construct()
    {
        $this->term = Terminal::open();
    }

    public static function isAvailable(): bool
    {
        return \extension_loaded('terminal') && class_exists(Terminal::class);
    }

    public function backendName(): string
    {
        return 'ext-terminal';
    }

    private bool $altScreen = true;

    public function enter(bool $inline = false): void
    {
        $this->altScreen = !$inline;
        $this->term->enableAnsi();
        $mode = $this->term->enableRawMode();
        if ($mode instanceof ModeToken) {
            $this->mode = $mode;
        }
        $this->term->write($inline ? "\e[?25l" : "\e[?1049h\e[?25l\e[2J\e[H");
    }

    public function leave(): void
    {
        $this->term->write($this->altScreen ? "\e[0m\e[?25h\e[?1049l" : "\e[0m\e[?25h");
        if (null !== $this->mode) {
            $this->term->restoreMode($this->mode);
            $this->mode = null;
        }
    }

    public function size(): array
    {
        $size = $this->term->getSize();
        if (false === $size) {
            return ['cols' => 120, 'rows' => 36];
        }

        return ['cols' => max(1, $size->cols), 'rows' => max(1, $size->rows)];
    }

    public function supportsTrueColor(): bool
    {
        if ('Apple_Terminal' === (string) getenv('TERM_PROGRAM')) {
            return false;
        }

        return $this->term->supportsTrueColor();
    }

    public function write(string $data): void
    {
        $this->term->write($data);
    }

    public function setTitle(string $title): void
    {
        $this->term->setTitle(Format::sanitizeText($title));
    }

    public function readKey(float $timeoutSec = 0.05): ?string
    {
        $key = $this->term->readKey($timeoutSec);
        if (false === $key) {
            return null;
        }

        if ($key instanceof Key) {
            return match ($key) {
                Key::Up => 'up',
                Key::Down => 'down',
                Key::Left => 'left',
                Key::Right => 'right',
                Key::Enter => 'enter',
                Key::Backspace => 'backspace',
                Key::Escape => 'escape',
                Key::Tab => 'tab',
                Key::Resize => 'resize',
                Key::PageUp => 'pageup',
                Key::PageDown => 'pagedown',
                Key::Home => 'home',
                Key::End => 'end',
                default => null,
            };
        }

        return \is_string($key) && '' !== $key ? $key : null;
    }
}
