<?php

declare(strict_types=1);

namespace ZendTop\Tui;

use ZendTop\Format;

final class UiBox
{
    /**
     * Full-width hairline horizontal divider (`─`).
     *
     * @param array{0: int, 1: int, 2: int} $bg
     */
    public static function rule(int $width, array $bg = Theme::BG): string
    {
        return Ansi::style(Theme::BORDER, $bg).str_repeat('─', max(1, $width)).Ansi::RESET;
    }

    /**
     * Frameless section header: `TITLE ───────────────────────── right`
     *
     * @param array{0: int, 1: int, 2: int} $titleRgb
     * @param array{0: int, 1: int, 2: int} $bg
     */
    public static function sectionHeader(
        string $title,
        int $width,
        ?string $right = null,
        array $titleRgb = Theme::MUTED,
        ?string $rightAnsi = null,
        array $bg = Theme::BG,
    ): string {
        $width = max(8, $width);
        $rule = Ansi::style(Theme::BORDER, $bg);

        $rightPlainLen = null !== $rightAnsi
            ? Ansi::visibleLen($rightAnsi)
            : (null !== $right && '' !== $right ? Format::strLen($right) : 0);

        $maxTitleW = max(4, $width - ($rightPlainLen > 0 ? $rightPlainLen + 4 : 2));
        $clipped = Format::truncate($title, $maxTitleW);
        $out = Ansi::style($titleRgb, $bg, true).$clipped;
        $used = Format::strLen($clipped);

        $rightBlock = '';
        $rightBlockLen = 0;
        if (null !== $rightAnsi && $rightPlainLen > 0 && $used + $rightPlainLen + 3 <= $width) {
            $rightBlock = Ansi::bgRgb($bg).' '.$rightAnsi;
            $rightBlockLen = $rightPlainLen + 1;
        } elseif (null !== $right && '' !== $right && $used + $rightPlainLen + 3 <= $width) {
            $rightBlock = Ansi::style(Theme::MUTED, $bg).' '.$right;
            $rightBlockLen = $rightPlainLen + 1;
        }

        $tail = $width - $used - $rightBlockLen;
        if ($tail >= 2) {
            $out .= Ansi::bgRgb($bg).' '.$rule.str_repeat('─', $tail - 1);
        } elseif (1 === $tail) {
            $out .= Ansi::bgRgb($bg).' ';
        }

        return Ansi::fitAnsi($out.$rightBlock, $width, $bg);
    }

    /**
     * Side-by-side split joined by a single vertical hairline (` │ `).
     *
     * @param list<string> $leftLines
     * @param list<string> $rightLines
     * @return list<string>
     */
    public static function vsplit(array $leftLines, int $leftW, array $rightLines, int $rightW, int $height): array
    {
        $sep = Ansi::style(Theme::BORDER, Theme::BG).' │ '.Ansi::RESET;
        $out = [];
        for ($i = 0; $i < $height; $i++) {
            $l = Ansi::fitAnsi($leftLines[$i] ?? '', $leftW, Theme::BG);
            $r = Ansi::fitAnsi($rightLines[$i] ?? '', $rightW, Theme::BG);
            $out[] = $l.$sep.$r;
        }

        return $out;
    }

    /**
     * Pads or truncates $lines to exact $height rows of exact $width columns.
     *
     * @param list<string> $lines
     * @return list<string>
     */
    public static function padRows(array $lines, int $width, int $height): array
    {
        $out = [];
        for ($i = 0; $i < $height; $i++) {
            $out[] = Ansi::fitAnsi($lines[$i] ?? '', $width, Theme::BG);
        }

        return $out;
    }
}
