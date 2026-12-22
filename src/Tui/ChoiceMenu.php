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
        $drawnLines = 0;
        $result = null;

        $driver->enter(true);
        try {
            $size = $driver->size();
            $drawnLines = $this->drawInline($driver, $this->renderFrame($size['cols'], $size['rows'], $selected), $drawnLines);

            while (true) {
                $key = $driver->readKey(0.1);
                if (null === $key) {
                    continue;
                }
                if ('resize' === $key) {
                    $size = $driver->size();
                    $drawnLines = $this->drawInline($driver, $this->renderFrame($size['cols'], $size['rows'], $selected), $drawnLines);
                    continue;
                }

                $step = $this->handleKey($key, $selected);
                if ('select' === $step['action']) {
                    $result = $step['option'];
                    break;
                }
                if ('cancel' === $step['action']) {
                    break;
                }
                if ($step['selected'] !== $selected) {
                    $selected = $step['selected'];
                    $size = $driver->size();
                    $drawnLines = $this->drawInline($driver, $this->renderFrame($size['cols'], $size['rows'], $selected), $drawnLines);
                }
            }
        } finally {
            $receipt = null !== $result
                ? self::formatReceipt($this->subtitle, $result->label, true)
                : self::formatReceipt($this->subtitle, 'cancelled', false);
            $this->clearAndPrint($driver, $drawnLines, $receipt);
            $driver->leave();
        }

        return $result;
    }

    /**
     * Inline checkbox multi-select (Space or letter hotkey to toggle, Enter to confirm).
     *
     * @param list<int> $defaultChecked
     * @return list<ChoiceOption>|null
     */
    public function pickMany(TerminalDriver $driver, array $defaultChecked = []): ?array
    {
        if ([] === $this->options) {
            return null;
        }

        Ansi::setTrueColor($driver->supportsTrueColor());
        $selected = 0;
        /** @var array<int, bool> $checked */
        $checked = [];
        foreach ($defaultChecked as $idx) {
            if (isset($this->options[$idx])) {
                $checked[$idx] = true;
            }
        }

        $drawnLines = 0;
        /** @var list<ChoiceOption>|null $result */
        $result = null;

        $driver->enter(true);
        try {
            $size = $driver->size();
            $drawnLines = $this->drawInline($driver, $this->renderMultiFrame($size['cols'], $size['rows'], $selected, $checked), $drawnLines);

            while (true) {
                $key = $driver->readKey(0.1);
                if (null === $key) {
                    continue;
                }
                if ('resize' === $key) {
                    $size = $driver->size();
                    $drawnLines = $this->drawInline($driver, $this->renderMultiFrame($size['cols'], $size['rows'], $selected, $checked), $drawnLines);
                    continue;
                }

                $step = $this->handleMultiKey($key, $selected, $checked);
                if ('confirm' === $step['action']) {
                    $picked = [];
                    foreach ($this->options as $idx => $opt) {
                        if ($step['checked'][$idx] ?? false) {
                            $picked[] = $opt;
                        }
                    }
                    $result = $picked;
                    break;
                }
                if ('cancel' === $step['action']) {
                    break;
                }
                if ($step['selected'] !== $selected || $step['checked'] !== $checked) {
                    $selected = $step['selected'];
                    $checked = $step['checked'];
                    $size = $driver->size();
                    $drawnLines = $this->drawInline($driver, $this->renderMultiFrame($size['cols'], $size['rows'], $selected, $checked), $drawnLines);
                }
            }
        } finally {
            if (null !== $result) {
                $summary = [] !== $result
                    ? implode(', ', array_map(static fn (ChoiceOption $o): string => $o->label, $result))
                    : 'none';
                $receipt = self::formatReceipt($this->subtitle, $summary, true);
            } else {
                $receipt = self::formatReceipt($this->subtitle, 'cancelled', false);
            }
            $this->clearAndPrint($driver, $drawnLines, $receipt);
            $driver->leave();
        }

        return $result;
    }

    /**
     * Inline bordered text input with cursor navigation, default value, and Tab "Did you mean?" completion.
     *
     * @param list<string> $suggestions
     */
    public static function text(
        TerminalDriver $driver,
        string $question,
        string $placeholder = '',
        string $default = '',
        array $suggestions = [],
    ): ?string {
        Ansi::setTrueColor($driver->supportsTrueColor());
        $value = $default;
        $cursor = Format::strLen($value);
        $drawnLines = 0;
        $confirmed = null;

        $driver->enter(true);
        try {
            $size = $driver->size();
            $drawnLines = self::drawTextInline(
                $driver,
                self::renderTextFrame($question, $value, $cursor, $placeholder, $suggestions, $size['cols']),
                $drawnLines,
            );

            while (true) {
                $key = $driver->readKey(0.1);
                if (null === $key) {
                    continue;
                }
                if ('resize' === $key) {
                    $size = $driver->size();
                    $drawnLines = self::drawTextInline(
                        $driver,
                        self::renderTextFrame($question, $value, $cursor, $placeholder, $suggestions, $size['cols']),
                        $drawnLines,
                    );
                    continue;
                }

                $step = self::handleTextKey($key, $value, $cursor, $default, $suggestions);
                if ('confirm' === $step['action']) {
                    $confirmed = $step['value'];
                    break;
                }
                if ('cancel' === $step['action']) {
                    break;
                }
                if ($step['value'] !== $value || $step['cursor'] !== $cursor) {
                    $value = $step['value'];
                    $cursor = $step['cursor'];
                    $size = $driver->size();
                    $drawnLines = self::drawTextInline(
                        $driver,
                        self::renderTextFrame($question, $value, $cursor, $placeholder, $suggestions, $size['cols']),
                        $drawnLines,
                    );
                }
            }
        } finally {
            $receipt = null !== $confirmed
                ? self::formatReceipt($question, '' !== $confirmed ? $confirmed : '(empty)', true)
                : self::formatReceipt($question, 'cancelled', false);
            self::clearAndPrintStatic($driver, $drawnLines, $receipt);
            $driver->leave();
        }

        return $confirmed;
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

    /**
     * @param array<int, bool> $checked
     * @return array{action: 'stay'|'confirm'|'cancel', selected: int, checked: array<int, bool>}
     */
    public function handleMultiKey(string $key, int $selected, array $checked): array
    {
        $count = \count($this->options);
        if (0 === $count) {
            return ['action' => 'cancel', 'selected' => 0, 'checked' => $checked];
        }
        $selected = max(0, min($count - 1, $selected));

        if ('escape' === $key || "\x03" === $key) {
            return ['action' => 'cancel', 'selected' => $selected, 'checked' => $checked];
        }
        if ('enter' === $key) {
            return ['action' => 'confirm', 'selected' => $selected, 'checked' => $checked];
        }
        if ('up' === $key) {
            return ['action' => 'stay', 'selected' => ($selected - 1 + $count) % $count, 'checked' => $checked];
        }
        if ('down' === $key) {
            return ['action' => 'stay', 'selected' => ($selected + 1) % $count, 'checked' => $checked];
        }
        if (' ' === $key) {
            $checked[$selected] = !($checked[$selected] ?? false);

            return ['action' => 'stay', 'selected' => $selected, 'checked' => $checked];
        }

        $upper = strtoupper($key);
        foreach ($this->options as $idx => $opt) {
            if (strtoupper($opt->key) === $upper) {
                $checked[$idx] = !($checked[$idx] ?? false);

                return ['action' => 'stay', 'selected' => $idx, 'checked' => $checked];
            }
        }

        if ('k' === $key) {
            return ['action' => 'stay', 'selected' => ($selected - 1 + $count) % $count, 'checked' => $checked];
        }
        if ('j' === $key) {
            return ['action' => 'stay', 'selected' => ($selected + 1) % $count, 'checked' => $checked];
        }
        if ('Q' === $upper) {
            return ['action' => 'cancel', 'selected' => $selected, 'checked' => $checked];
        }

        if (1 === \strlen($key) && $key >= '1' && $key <= '9') {
            $numIdx = ((int) $key) - 1;
            if ($numIdx < $count) {
                $checked[$numIdx] = !($checked[$numIdx] ?? false);

                return ['action' => 'stay', 'selected' => $numIdx, 'checked' => $checked];
            }
        }

        return ['action' => 'stay', 'selected' => $selected, 'checked' => $checked];
    }

    /**
     * @param list<string> $suggestions
     * @return array{action: 'stay'|'confirm'|'cancel', value: string, cursor: int}
     */
    public static function handleTextKey(string $key, string $value, int $cursor, string $default = '', array $suggestions = []): array
    {
        $chars = self::splitChars($value);
        $len = \count($chars);
        $cursor = max(0, min($len, $cursor));

        if ('escape' === $key || "\x03" === $key) {
            return ['action' => 'cancel', 'value' => $value, 'cursor' => $cursor];
        }
        if ('enter' === $key) {
            $trimmed = trim($value);
            $final = '' === $trimmed ? $default : $trimmed;

            return ['action' => 'confirm', 'value' => $final, 'cursor' => Format::strLen($final)];
        }
        if ('tab' === $key) {
            $sug = self::findSuggestion($value, $suggestions);
            if (null !== $sug) {
                return ['action' => 'stay', 'value' => $sug, 'cursor' => Format::strLen($sug)];
            }

            return ['action' => 'stay', 'value' => $value, 'cursor' => $cursor];
        }
        if ('left' === $key) {
            return ['action' => 'stay', 'value' => $value, 'cursor' => max(0, $cursor - 1)];
        }
        if ('right' === $key) {
            if ($cursor === $len) {
                $sug = self::findSuggestion($value, $suggestions);
                if (null !== $sug && str_starts_with(strtolower($sug), strtolower($value)) && '' !== $value) {
                    return ['action' => 'stay', 'value' => $sug, 'cursor' => Format::strLen($sug)];
                }
            }

            return ['action' => 'stay', 'value' => $value, 'cursor' => min($len, $cursor + 1)];
        }
        if ('home' === $key) {
            return ['action' => 'stay', 'value' => $value, 'cursor' => 0];
        }
        if ('end' === $key) {
            return ['action' => 'stay', 'value' => $value, 'cursor' => $len];
        }
        if ('backspace' === $key) {
            if ($cursor > 0) {
                array_splice($chars, $cursor - 1, 1);

                return ['action' => 'stay', 'value' => implode('', $chars), 'cursor' => $cursor - 1];
            }

            return ['action' => 'stay', 'value' => $value, 'cursor' => 0];
        }
        if ('delete' === $key) {
            if ($cursor < $len) {
                array_splice($chars, $cursor, 1);

                return ['action' => 'stay', 'value' => implode('', $chars), 'cursor' => $cursor];
            }

            return ['action' => 'stay', 'value' => $value, 'cursor' => $cursor];
        }

        // Ignore named special keys and control characters
        if (\in_array($key, ['up', 'down', 'pageup', 'pagedown', 'backtab', 'resize'], true)) {
            return ['action' => 'stay', 'value' => $value, 'cursor' => $cursor];
        }
        if ('' === $key || (\strlen($key) === 1 && \ord($key) < 0x20)) {
            return ['action' => 'stay', 'value' => $value, 'cursor' => $cursor];
        }

        $insert = self::splitChars($key);
        array_splice($chars, $cursor, 0, $insert);

        return ['action' => 'stay', 'value' => implode('', $chars), 'cursor' => $cursor + \count($insert)];
    }

    /**
     * Find best matching suggestion for inline Tab completion / "Did you mean?" hint.
     *
     * @param list<string> $suggestions
     */
    public static function findSuggestion(string $input, array $suggestions): ?string
    {
        $needle = trim($input);
        if ('' === $needle || [] === $suggestions) {
            return null;
        }
        $lower = strtolower($needle);

        // 1. Exact case-insensitive match needs no suggestion
        foreach ($suggestions as $cand) {
            if (strtolower($cand) === $lower) {
                return null;
            }
        }

        // 2. Prefix match (highest priority)
        foreach ($suggestions as $cand) {
            if (str_starts_with(strtolower($cand), $lower)) {
                return $cand;
            }
        }

        // 3. Substring match
        foreach ($suggestions as $cand) {
            if (str_contains(strtolower($cand), $lower)) {
                return $cand;
            }
        }

        // 4. Typo match via Levenshtein distance <= 2 (on basename or full candidate)
        $best = null;
        $bestDist = 3;
        foreach ($suggestions as $cand) {
            $candLower = strtolower($cand);
            $baseLower = strtolower(basename($cand));
            $d = min(levenshtein($lower, $candLower), levenshtein($lower, $baseLower));
            if ($d < $bestDist) {
                $bestDist = $d;
                $best = $cand;
            }
        }

        return $best;
    }

    public function renderFrame(int $cols, int $rows, int $selected): string
    {
        $boxW = min(76, max(8, $cols - 2));
        $innerW = $boxW - 4;
        $count = \count($this->options);
        $selected = $count > 0 ? max(0, min($count - 1, $selected)) : 0;

        $maxVisible = max(1, min($count, $rows - 4));
        $start = 0;
        if ($count > $maxVisible && $selected >= $maxVisible) {
            $start = min($count - $maxVisible, $selected - $maxVisible + 1);
        }

        $maxLabelW = 0;
        foreach ($this->options as $opt) {
            $maxLabelW = max($maxLabelW, Format::strLen(Format::sanitizeText($opt->label)));
        }
        $labelColW = min(max(18, $maxLabelW + 2), max(18, intdiv($innerW, 2) + 4));

        $lines = [self::topBorder($this->subtitle, $this->title, $boxW)];

        $end = min($count, $start + $maxVisible);
        for ($i = $start; $i < $end; $i++) {
            $opt = $this->options[$i];
            $active = $i === $selected;
            $pointer = $active
                ? Ansi::fgRgb(Theme::BRAND).Ansi::BOLD.'› '.Ansi::RESET
                : '  ';
            $badge = Ansi::fgRgb($active ? Theme::BRAND : Theme::TEAL).Ansi::BOLD.'['.strtoupper(Format::sanitizeText($opt->key)).']'.Ansi::RESET;
            $labelText = Format::truncate(Format::sanitizeText($opt->label), $labelColW - 1);
            $pad = str_repeat(' ', max(1, $labelColW - Format::strLen($labelText)));
            $label = ($active ? Ansi::fgRgb(Theme::TEXT_BRIGHT).Ansi::BOLD : Ansi::fgRgb(Theme::TEXT)).' '.$labelText.Ansi::RESET.$pad;

            $detailBudget = max(0, $innerW - 6 - $labelColW);
            $detail = '';
            if ($detailBudget >= 6 && '' !== $opt->detail) {
                $detail = Ansi::fgRgb($active ? Theme::TEXT : Theme::MUTED).Format::truncate(Format::sanitizeText($opt->detail), $detailBudget).Ansi::RESET;
            }

            $lines[] = self::boxRow($pointer.$badge.$label.$detail, $boxW);
        }

        $lines[] = self::bottomBorder($boxW);

        $keys = array_map(static fn (ChoiceOption $o): string => strtoupper($o->key), $this->options);
        $keyHint = implode('/', $keys);
        $hint = '' !== $this->footer
            ? Format::sanitizeText($this->footer)
            : "↑/↓ move · {$keyHint} select · Enter confirm · Esc cancel";
        $lines[] = '  '.Ansi::fgRgb(Theme::MUTED).Format::truncate($hint, $boxW - 2).Ansi::RESET;

        return implode("\r\n", $lines);
    }

    /**
     * @param array<int, bool> $checked
     */
    public function renderMultiFrame(int $cols, int $rows, int $selected, array $checked): string
    {
        $boxW = min(76, max(8, $cols - 2));
        $innerW = $boxW - 4;
        $count = \count($this->options);
        $selected = $count > 0 ? max(0, min($count - 1, $selected)) : 0;

        $maxVisible = max(1, min($count, $rows - 4));
        $start = 0;
        if ($count > $maxVisible && $selected >= $maxVisible) {
            $start = min($count - $maxVisible, $selected - $maxVisible + 1);
        }

        $maxLabelW = 0;
        foreach ($this->options as $opt) {
            $maxLabelW = max($maxLabelW, Format::strLen(Format::sanitizeText($opt->label)));
        }
        $labelColW = min(max(18, $maxLabelW + 2), max(18, intdiv($innerW, 2) + 4));

        $lines = [self::topBorder($this->subtitle, $this->title, $boxW)];

        $end = min($count, $start + $maxVisible);
        for ($i = $start; $i < $end; $i++) {
            $opt = $this->options[$i];
            $active = $i === $selected;
            $isChecked = $checked[$i] ?? false;
            $pointer = $active
                ? Ansi::fgRgb(Theme::BRAND).Ansi::BOLD.'› '.Ansi::RESET
                : '  ';
            $keyLabel = Ansi::fgRgb(Theme::MUTED).strtoupper($opt->key).' '.Ansi::RESET;
            $box = $isChecked
                ? Ansi::fgRgb(Theme::GREEN).Ansi::BOLD.'[✓]'.Ansi::RESET
                : Ansi::fgRgb(Theme::SUBTLE).'[ ]'.Ansi::RESET;
            $labelText = Format::truncate(Format::sanitizeText($opt->label), $labelColW - 1);
            $pad = str_repeat(' ', max(1, $labelColW - Format::strLen($labelText)));
            $label = ($active ? Ansi::fgRgb(Theme::TEXT_BRIGHT).Ansi::BOLD : Ansi::fgRgb(Theme::TEXT)).' '.$labelText.Ansi::RESET.$pad;

            $detailBudget = max(0, $innerW - 8 - $labelColW);
            $detail = '';
            if ($detailBudget >= 6 && '' !== $opt->detail) {
                $detail = Ansi::fgRgb($active ? Theme::TEXT : Theme::MUTED).Format::truncate(Format::sanitizeText($opt->detail), $detailBudget).Ansi::RESET;
            }

            $lines[] = self::boxRow($pointer.$keyLabel.$box.$label.$detail, $boxW);
        }

        $lines[] = self::bottomBorder($boxW);
        $hint = '' !== $this->footer
            ? Format::sanitizeText($this->footer)
            : 'Space toggle · ↑/↓ move · Enter confirm · Esc cancel';
        $lines[] = '  '.Ansi::fgRgb(Theme::MUTED).Format::truncate($hint, $boxW - 2).Ansi::RESET;

        return implode("\r\n", $lines);
    }

    /**
     * @param list<string> $suggestions
     */
    public static function renderTextFrame(
        string $question,
        string $value,
        int $cursor,
        string $placeholder,
        array $suggestions,
        int $cols,
    ): string {
        $boxW = min(76, max(8, $cols - 2));
        $innerW = $boxW - 4;
        $suggestion = self::findSuggestion($value, $suggestions);

        $chars = self::splitChars($value);
        $len = \count($chars);
        $cursor = max(0, min($len, $cursor));

        if (0 === $len && '' !== $placeholder) {
            $field = "\e[7m \e[27m".Ansi::fgRgb(Theme::SUBTLE).Format::truncate(Format::sanitizeText($placeholder), max(1, $innerW - 1)).Ansi::RESET;
        } else {
            $viewStart = 0;
            $maxField = $innerW - 1;
            if ($cursor >= $maxField) {
                $viewStart = $cursor - $maxField + 1;
            }
            $slice = \array_slice($chars, $viewStart, $maxField);
            $relCursor = $cursor - $viewStart;
            $before = implode('', \array_slice($slice, 0, $relCursor));
            $at = $slice[$relCursor] ?? ' ';
            $after = implode('', \array_slice($slice, $relCursor + 1));
            $ghost = '';
            if ($cursor === $len && null !== $suggestion && str_starts_with(strtolower($suggestion), strtolower($value))) {
                $tailChars = self::splitChars(substr($suggestion, \strlen($value)));
                if ([] !== $tailChars) {
                    $at = $tailChars[0];
                    $tailRest = implode('', \array_slice($tailChars, 1));
                    $rem = max(0, $innerW - Format::strLen($before) - 1);
                    if ($rem > 0 && '' !== $tailRest) {
                        $ghost = Ansi::fgRgb(Theme::SUBTLE).Format::truncate(Format::sanitizeText($tailRest), $rem).Ansi::RESET;
                    }
                }
            }
            $field = Ansi::fgRgb(Theme::TEXT_BRIGHT).Format::sanitizeText($before).Ansi::RESET
                ."\e[7m".Format::sanitizeText($at)."\e[27m"
                .Ansi::fgRgb(Theme::TEXT_BRIGHT).Format::sanitizeText($after).Ansi::RESET
                .$ghost;
        }

        $lines = [
            self::topBorder($question, '', $boxW),
            self::boxRow($field, $boxW),
            self::bottomBorder($boxW),
        ];

        if (null !== $suggestion) {
            $hint = '  '.Ansi::fgRgb(Theme::TEAL).'Did you mean: '.Ansi::BOLD.Format::sanitizeText($suggestion).Ansi::RESET
                .Ansi::fgRgb(Theme::MUTED).'  (Tab accept · Enter confirm)'.Ansi::RESET;
        } else {
            $hint = '  '.Ansi::fgRgb(Theme::MUTED).'Type to edit · Enter confirm · Esc cancel'.Ansi::RESET;
        }
        $lines[] = Ansi::visibleLen($hint) > $boxW
            ? Ansi::fgRgb(Theme::MUTED).Format::truncate(Ansi::strip($hint), $boxW).Ansi::RESET
            : $hint;

        return implode("\r\n", $lines);
    }

    /**
     * Plain fallback line prompt when not using raw inline rendering.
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

    private static function topBorder(string $question, string $badge, int $boxW): string
    {
        $q = Format::truncate(Format::sanitizeText($question), max(1, $boxW - 5));
        $tag = '' !== $badge ? Format::sanitizeText($badge) : '';
        $border = Ansi::fgRgb(Theme::BORDER_ACTIVE);
        $head = $border.'╭ '.Ansi::RESET.Ansi::fgRgb(Theme::BRAND).Ansi::BOLD.$q.Ansi::RESET;
        $used = 2 + Format::strLen($q);

        $rightBlock = '';
        $rightLen = 0;
        if ('' !== $tag && $used + Format::strLen($tag) + 6 <= $boxW) {
            $rightBlock = ' '.Ansi::fgRgb(Theme::MUTED).$tag.Ansi::RESET.' ';
            $rightLen = Format::strLen($tag) + 2;
        }

        $dashes = max(1, $boxW - $used - $rightLen - 2);

        return $head.' '.$border.str_repeat('─', $dashes).Ansi::RESET.$rightBlock.$border.'╮'.Ansi::RESET;
    }

    private static function boxRow(string $content, int $boxW): string
    {
        $innerW = $boxW - 4;
        $vis = Ansi::visibleLen($content);
        if ($vis > $innerW) {
            $content = Format::truncate(Ansi::strip($content), $innerW);
            $vis = Format::strLen($content);
        }
        $pad = str_repeat(' ', max(0, $innerW - $vis));
        $border = Ansi::fgRgb(Theme::BORDER_ACTIVE);

        return $border.'│'.Ansi::RESET.' '.$content.$pad.' '.$border.'│'.Ansi::RESET;
    }

    private static function bottomBorder(int $boxW): string
    {
        return Ansi::fgRgb(Theme::BORDER_ACTIVE).'╰'.str_repeat('─', max(1, $boxW - 2)).'╯'.Ansi::RESET;
    }

    private static function formatReceipt(string $label, string $answer, bool $ok): string
    {
        $mark = $ok
            ? Ansi::fgRgb(Theme::GREEN).Ansi::BOLD.'✓'.Ansi::RESET
            : Ansi::fgRgb(Theme::SUBTLE).'×'.Ansi::RESET;
        $valColor = $ok ? Theme::TEXT_BRIGHT : Theme::MUTED;

        return '  '.$mark.' '.Ansi::fgRgb(Theme::MUTED).Format::sanitizeText($label).Ansi::RESET
            .'  '.Ansi::fgRgb($valColor).Format::sanitizeText($answer).Ansi::RESET;
    }

    private function drawInline(TerminalDriver $driver, string $frame, int $prevLines): int
    {
        return self::drawTextInline($driver, $frame, $prevLines);
    }

    private static function drawTextInline(TerminalDriver $driver, string $frame, int $prevLines): int
    {
        $clear = $prevLines > 0
            ? "\r".($prevLines > 1 ? "\e[".($prevLines - 1).'A' : '')."\e[J"
            : "\r\e[J";
        $driver->write("\e[?2026h".$clear.$frame."\e[?2026l");

        return substr_count($frame, "\n") + 1;
    }

    private function clearAndPrint(TerminalDriver $driver, int $prevLines, string $receipt): void
    {
        self::clearAndPrintStatic($driver, $prevLines, $receipt);
    }

    private static function clearAndPrintStatic(TerminalDriver $driver, int $prevLines, string $receipt): void
    {
        $clear = $prevLines > 0
            ? "\r".($prevLines > 1 ? "\e[".($prevLines - 1).'A' : '')."\e[J"
            : "\r\e[J";
        $driver->write($clear.$receipt."\r\n");
    }

    /** @return list<string> */
    private static function splitChars(string $s): array
    {
        if ('' === $s) {
            return [];
        }
        $parts = preg_split('//u', $s, -1, \PREG_SPLIT_NO_EMPTY);

        return false === $parts ? str_split($s) : $parts;
    }
}
