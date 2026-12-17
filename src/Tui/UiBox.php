<?php

declare(strict_types=1);

namespace ZendTop\Tui;

use ZendTop\Format;

final class UiBox
{
    /**
     * Renders a rounded bordered panel of exact $width x $height cells.
     *
     * @param list<string>                  $bodyLines
     * @param array{0: int, 1: int, 2: int} $borderRgb
     * @param array{0: int, 1: int, 2: int} $bg
     * @param array{0: int, 1: int, 2: int} $titleRgb
     * @return list<string>
     */
    public static function render(
        string $title,
        array $bodyLines,
        int $width,
        int $height,
        array $borderRgb = Theme::BORDER,
        ?string $rightTitle = null,
        array $bg = Theme::BG,
        array $titleRgb = Theme::TEXT_BRIGHT,
        ?string $rightTitleAnsi = null,
    ): array {
        $width = max(12, $width);
        $height = max(3, $height);
        $innerW = $width - 2;
        $innerH = $height - 2;

        $border = Ansi::style($borderRgb, Theme::BG);
        $borderOnSurf = Ansi::style($borderRgb, $bg);

        // Top border: ╭─ Title ────────── RightTitle ─╮
        $top = $border.'╭─';
        $used = 2;

        $rightPlainLen = null !== $rightTitleAnsi
            ? Ansi::visibleLen($rightTitleAnsi)
            : (null !== $rightTitle ? Format::strLen($rightTitle) + 2 : 0);

        $maxTitleW = max(4, $width - 5 - ($rightPlainLen > 0 ? $rightPlainLen + 2 : 0));
        $clippedTitle = Format::truncate($title, $maxTitleW);

        if ('' !== $clippedTitle) {
            $top .= Ansi::style($titleRgb, Theme::BG, true).' '.$clippedTitle.' ';
            $used += Format::strLen($clippedTitle) + 2;
        }

        $rightBlock = '';
        $rightBlockLen = 0;
        if (null !== $rightTitleAnsi && $rightPlainLen + $used + 5 <= $width) {
            $rightBlock = ' '.$rightTitleAnsi.$border.' ─╮';
            $rightBlockLen = $rightPlainLen + 4;
        } elseif (null !== $rightTitle && '' !== $rightTitle && Format::strLen($rightTitle) + $used + 5 <= $width) {
            $rightBlock = Ansi::style(Theme::MUTED, Theme::BG).' '.$rightTitle.' '.$border.'─╮';
            $rightBlockLen = Format::strLen($rightTitle) + 4;
        } else {
            $rightBlock = $border.'╮';
            $rightBlockLen = 1;
        }

        $fillDashes = max(0, $width - $used - $rightBlockLen);
        $top .= $border.str_repeat('─', $fillDashes).$rightBlock.Ansi::RESET;

        $rows = [$top];

        for ($i = 0; $i < $innerH; $i++) {
            $content = $bodyLines[$i] ?? '';
            if ('' === $content) {
                $fitted = Ansi::bgRgb($bg).str_repeat(' ', $innerW);
            } else {
                $fitted = Ansi::fitAnsi($content, $innerW, $bg);
            }
            $rows[] = $borderOnSurf.'│'.$fitted.$borderOnSurf.'│'.Ansi::RESET;
        }

        $rows[] = $border.'╰'.str_repeat('─', $innerW).'╯'.Ansi::RESET;

        return $rows;
    }

    /**
     * Renders an internal section divider inside a box of inner width $innerW.
     *
     * @param array{0: int, 1: int, 2: int} $bg
     */
    public static function sectionDivider(string $label, int $innerW, array $bg = Theme::BG): string
    {
        $rule = Ansi::style(Theme::BORDER, $bg);
        $lbl = Format::truncate($label, max(4, $innerW - 6));
        $used = 2 + Format::strLen($lbl) + 2;
        $tail = max(0, $innerW - $used);

        return $rule.'──'.Ansi::style(Theme::MUTED, $bg, true).' '.$lbl.' '.$rule.str_repeat('─', $tail);
    }

    /**
     * Horizontally joins multiple equally-tall panel arrays with $gap canvas spaces between them.
     *
     * @param list<list<string>> $panels
     * @return list<string>
     */
    public static function hstack(array $panels, int $gap = 1): array
    {
        if ([] === $panels) {
            return [];
        }

        $height = max(array_map('count', $panels));
        $sep = $gap > 0 ? Ansi::bgRgb(Theme::BG).str_repeat(' ', $gap).Ansi::RESET : '';
        $out = [];

        for ($r = 0; $r < $height; $r++) {
            $parts = [];
            foreach ($panels as $p) {
                $parts[] = $p[$r] ?? '';
            }
            $out[] = implode($sep, $parts);
        }

        return $out;
    }

    /**
     * Splits $totalWidth into $n column widths separated by $gap cells.
     *
     * @return list<int>
     */
    public static function splitWidths(int $totalWidth, int $n, int $gap = 1): array
    {
        $usable = max($n, $totalWidth - $gap * ($n - 1));
        $base = intdiv($usable, $n);
        $rem = $usable - ($base * $n);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = $base + ($i < $rem ? 1 : 0);
        }

        return $out;
    }
}
