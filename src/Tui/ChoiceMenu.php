<?php

declare(strict_types=1);

namespace ZendTop\Tui;

use ZendTop\Format;
use ZendTop\Terminal\TerminalDriver;

final class ChoiceMenu
{
    /**
     * @param list<ChoiceOption> $options
     */
    public function __construct(
        private readonly string $title,
        private readonly string $subtitle,
        private readonly array $options,
        private readonly string $footer = '',
    ) {}

    public function pick(TerminalDriver $driver): ?ChoiceOption
    {
        if ([] === $this->options) {
            return null;
        }

        Ansi::setTrueColor($driver->supportsTrueColor());
        $selected = 0;

        $driver->enter();
        try {
            $driver->setTitle('zendtop - '.$this->title);
            $size = $driver->size();
            $this->draw($driver, $size['cols'], $size['rows'], $selected);

            while (true) {
                $key = $driver->readKey(0.1);
                if (null === $key) {
                    continue;
                }
                if ('resize' === $key) {
                    $size = $driver->size();
                    $this->draw($driver, $size['cols'], $size['rows'], $selected);
                    continue;
                }

                $step = $this->handleKey($key, $selected);
                if ('select' === $step['action']) {
                    return $step['option'];
                }
                if ('cancel' === $step['action']) {
                    return null;
                }
                if ($step['selected'] !== $selected) {
                    $selected = $step['selected'];
                    $size = $driver->size();
                    $this->draw($driver, $size['cols'], $size['rows'], $selected);
                }
            }
        } finally {
            $driver->leave();
        }
    }

    /**
     * @return array{action: 'stay'|'select'|'cancel', selected: int, option: ?ChoiceOption}
     */
    public function handleKey(string $key, int $selected): array
    {
        $count = \count($this->options);
        if (0 === $count) {
            return ['action' => 'cancel', 'selected' => 0, 'option' => null];
        }
        $selected = max(0, min($count - 1, $selected));

        if ('escape' === $key || "\x03" === $key) {
            return ['action' => 'cancel', 'selected' => $selected, 'option' => null];
        }
        if ('up' === $key) {
            return ['action' => 'stay', 'selected' => ($selected - 1 + $count) % $count, 'option' => null];
        }
        if ('down' === $key) {
            return ['action' => 'stay', 'selected' => ($selected + 1) % $count, 'option' => null];
        }
        if ('enter' === $key || ' ' === $key) {
            return ['action' => 'select', 'selected' => $selected, 'option' => $this->options[$selected]];
        }

        // Direct hotkey match (A, B, C, ...) before j/k/q aliases
        $upper = strtoupper($key);
        foreach ($this->options as $idx => $opt) {
            if (strtoupper($opt->key) === $upper) {
                return ['action' => 'select', 'selected' => $idx, 'option' => $opt];
            }
        }

        if ('k' === $key) {
            return ['action' => 'stay', 'selected' => ($selected - 1 + $count) % $count, 'option' => null];
        }
        if ('j' === $key) {
            return ['action' => 'stay', 'selected' => ($selected + 1) % $count, 'option' => null];
        }

        // 'q' / 'Q' quits unless an option explicitly uses Q as its hotkey
        if ('Q' === $upper) {
            return ['action' => 'cancel', 'selected' => $selected, 'option' => null];
        }

        // Number fallback (1..9) selects by row index when not bound as a key
        if (1 === \strlen($key) && $key >= '1' && $key <= '9') {
            $numIdx = ((int) $key) - 1;
            if ($numIdx < $count) {
                return ['action' => 'select', 'selected' => $numIdx, 'option' => $this->options[$numIdx]];
            }
        }

        return ['action' => 'stay', 'selected' => $selected, 'option' => null];
    }

    public function renderFrame(int $cols, int $rows, int $selected): string
    {
        $cols = max(40, $cols);
        $rows = max(10, $rows);
        $count = \count($this->options);
        $selected = $count > 0 ? max(0, min($count - 1, $selected)) : 0;

        $lines = [];

        // Top bar
        $headerLeft = Ansi::style(Theme::BRAND, Theme::BAR_BG, true).' zendtop'
            .Ansi::style(Theme::SUBTLE, Theme::BAR_BG).'  │  '
            .Ansi::style(Theme::TEXT_BRIGHT, Theme::BAR_BG, true).Format::sanitizeText($this->title);
        $lines[] = Ansi::fitAnsi($headerLeft, $cols, Theme::BAR_BG);
        $lines[] = Ansi::fitAnsi('', $cols, Theme::BG);

        // Subtitle section rule
        $innerW = max(20, $cols - 4);
        $lines[] = Ansi::fitAnsi('  '.UiBox::sectionHeader(Format::sanitizeText($this->subtitle), $innerW, null, Theme::MUTED), $cols, Theme::BG);
        $lines[] = Ansi::fitAnsi('', $cols, Theme::BG);

        // Options list (scrollable if terminal is very short)
        $footerRows = '' !== $this->footer ? 3 : 2;
        $availRows = max(1, $rows - \count($lines) - $footerRows);
        $start = 0;
        if ($count > $availRows && $selected >= $availRows) {
            $start = min($count - $availRows, $selected - $availRows + 1);
        }

        $maxLabelW = 0;
        foreach ($this->options as $opt) {
            $maxLabelW = max($maxLabelW, Format::strLen(Format::sanitizeText($opt->label)));
        }
        $labelColW = min(max(18, $maxLabelW + 2), max(18, intdiv($innerW, 2)));

        $end = min($count, $start + $availRows);
        for ($i = $start; $i < $end; $i++) {
            $opt = $this->options[$i];
            $active = $i === $selected;
            $bg = $active ? Theme::SELECT_BG : Theme::BG;
            $pointer = $active
                ? Ansi::style(Theme::BRAND, $bg, true).'▸ '
                : Ansi::style(Theme::BG, $bg).'  ';
            $badge = Ansi::style($active ? Theme::BRAND : Theme::TEAL, $bg, true).'['.strtoupper(Format::sanitizeText($opt->key)).']';
            $labelText = Format::truncate(Format::sanitizeText($opt->label), $labelColW - 1);
            $pad = str_repeat(' ', max(1, $labelColW - Format::strLen($labelText)));
            $label = Ansi::style($active ? Theme::TEXT_BRIGHT : Theme::TEXT, $bg, $active).' '.$labelText.$pad;

            $detailBudget = max(0, $innerW - 7 - $labelColW);
            $detail = '';
            if ($detailBudget >= 8 && '' !== $opt->detail) {
                $detail = Ansi::style($active ? Theme::TEXT : Theme::MUTED, $bg).Format::truncate(Format::sanitizeText($opt->detail), $detailBudget);
            }

            $rowContent = '  '.$pointer.$badge.$label.$detail;
            $lines[] = Ansi::fitAnsi($rowContent, $cols, $bg);
        }

        // Fill blank space above footer
        $targetBeforeFooter = $rows - $footerRows;
        while (\count($lines) < $targetBeforeFooter) {
            $lines[] = Ansi::fitAnsi('', $cols, Theme::BG);
        }

        if ('' !== $this->footer) {
            $lines[] = Ansi::fitAnsi('  '.Ansi::style(Theme::SUBTLE, Theme::BG).Format::truncate(Format::sanitizeText($this->footer), $innerW), $cols, Theme::BG);
        }

        $keys = array_map(static fn (ChoiceOption $o): string => strtoupper($o->key), $this->options);
        $keyHint = \count($keys) > 1 ? $keys[0].'-'.$keys[\count($keys) - 1] : ($keys[0] ?? '');
        $hint = ' '
            .Ansi::style(Theme::BRAND, Theme::BAR_BG, true).$keyHint
            .Ansi::style(Theme::MUTED, Theme::BAR_BG).' select   '
            .Ansi::style(Theme::TEXT, Theme::BAR_BG, true).'↑/↓ + Enter'
            .Ansi::style(Theme::MUTED, Theme::BAR_BG).' pick   '
            .Ansi::style(Theme::TEXT, Theme::BAR_BG, true).'Esc/Q'
            .Ansi::style(Theme::MUTED, Theme::BAR_BG).' cancel';
        $lines[] = UiBox::rule($cols, Theme::BG);
        $lines[] = Ansi::fitAnsi($hint, $cols, Theme::BAR_BG);

        return implode("\r\n", \array_slice($lines, 0, $rows));
    }

    /**
     * Prompt for a line of text in normal cooked terminal mode (call only when not inside driver->enter()).
     */
    public static function promptLine(string $prompt, string $default = ''): ?string
    {
        $suffix = '' !== $default ? " [{$default}]" : '';
        fwrite(\STDOUT, "{$prompt}{$suffix}: ");
        fflush(\STDOUT);
        $line = fgets(\STDIN);
        if (false === $line) {
            return null;
        }
        $trimmed = trim($line, " \t\r\n");

        return '' === $trimmed ? $default : $trimmed;
    }

    private function draw(TerminalDriver $driver, int $cols, int $rows, int $selected): void
    {
        $frame = $this->renderFrame($cols, $rows, $selected);
        $driver->write("\e[?2026h\e[H".$frame."\e[?2026l");
    }
}
