<?php

declare(strict_types=1);

namespace ZendTop\Tui;

use ZendTop\Format;

final class Ansi
{
    public const RESET = "\e[0m";
    public const BOLD = "\e[1m";
    public const DIM = "\e[2m";

    public static function fg(int $r, int $g, int $b): string
    {
        return "\e[38;2;{$r};{$g};{$b}m";
    }

    public static function bg(int $r, int $g, int $b): string
    {
        return "\e[48;2;{$r};{$g};{$b}m";
    }

    /** @param array{0: int, 1: int, 2: int} $rgb */
    public static function fgRgb(array $rgb): string
    {
        return "\e[38;2;{$rgb[0]};{$rgb[1]};{$rgb[2]}m";
    }

    /** @param array{0: int, 1: int, 2: int} $rgb */
    public static function bgRgb(array $rgb): string
    {
        return "\e[48;2;{$rgb[0]};{$rgb[1]};{$rgb[2]}m";
    }

    public static function fgBg(int $fr, int $fg, int $fb, int $br, int $bg, int $bb): string
    {
        return "\e[38;2;{$fr};{$fg};{$fb};48;2;{$br};{$bg};{$bb}m";
    }

    /**
     * @param array{0: int, 1: int, 2: int} $fg
     * @param array{0: int, 1: int, 2: int} $bg
     */
    public static function style(array $fg, array $bg, bool $bold = false): string
    {
        return ($bold ? self::BOLD : '')."\e[38;2;{$fg[0]};{$fg[1]};{$fg[2]};48;2;{$bg[0]};{$bg[1]};{$bg[2]}m";
    }

    /**
     * Muted, cohesive flamegraph palette with legible contrast.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    public static function flameColor(string $funcName, string $mode, bool $isInternal): array
    {
        $h = abs(crc32($funcName));

        if (str_starts_with($funcName, 'PDO') || str_contains($funcName, 'Query') || str_contains($funcName, 'Repository') || str_contains($funcName, 'Database')) {
            $palette = [
                [22, 125, 118],
                [20, 108, 120],
                [28, 138, 128],
                [18, 98, 104],
            ];

            return $palette[$h % \count($palette)];
        }

        if ('memory' === $mode) {
            $palette = [
                [108, 66, 186],
                [124, 78, 202],
                [92, 62, 168],
                [138, 86, 194],
                [88, 82, 188],
            ];

            return $palette[$h % \count($palette)];
        }

        if ($isInternal) {
            $palette = [
                [52, 98, 174],
                [46, 86, 156],
                [64, 92, 168],
            ];

            return $palette[$h % \count($palette)];
        }

        $palette = [
            [186, 78, 62],
            [196, 98, 56],
            [174, 72, 74],
            [194, 116, 52],
            [168, 82, 54],
            [184, 104, 62],
        ];

        return $palette[$h % \count($palette)];
    }

    public static function strip(string $s): string
    {
        return preg_replace('/\e\[[0-9;]*m/', '', $s) ?? $s;
    }

    public static function visibleLen(string $s): int
    {
        return Format::strLen(self::strip($s));
    }

    public static function pad(string $text, int $width): string
    {
        if ($width <= 0) {
            return '';
        }
        $len = Format::strLen($text);
        if ($len >= $width) {
            return Format::strSub($text, 0, $width);
        }

        return $text.str_repeat(' ', $width - $len);
    }

    /**
     * Clips ANSI-formatted text to $maxCols visible cells without cutting escape sequences.
     */
    public static function clipAnsi(string $text, int $maxCols): string
    {
        if ($maxCols <= 0) {
            return '';
        }

        $out = '';
        $vis = 0;
        $len = \strlen($text);
        $i = 0;

        while ($i < $len) {
            if ("\e" === $text[$i] && $i + 1 < $len && '[' === $text[$i + 1]) {
                $j = $i + 2;
                while ($j < $len && 'm' !== $text[$j]) {
                    $j++;
                }
                if ($j < $len) {
                    $out .= substr($text, $i, $j - $i + 1);
                    $i = $j + 1;
                    continue;
                }
            }

            if ($vis >= $maxCols) {
                break;
            }

            $ord = \ord($text[$i]);
            $charLen = 1;
            if (($ord & 0xE0) === 0xC0) {
                $charLen = 2;
            } elseif (($ord & 0xF0) === 0xE0) {
                $charLen = 3;
            } elseif (($ord & 0xF8) === 0xF0) {
                $charLen = 4;
            }

            $out .= substr($text, $i, $charLen);
            $vis++;
            $i += $charLen;
        }

        return $out;
    }

    /**
     * Pads or clips an ANSI string to exact $width visible cells using $bg for trailing fill.
     *
     * @param array{0: int, 1: int, 2: int} $bg
     */
    public static function fitAnsi(string $ansiText, int $width, array $bg = Theme::SURFACE): string
    {
        if ($width <= 0) {
            return '';
        }

        $vis = self::visibleLen($ansiText);
        if ($vis > $width) {
            return self::clipAnsi($ansiText, $width).self::RESET;
        }
        if ($vis < $width) {
            return $ansiText.self::bgRgb($bg).str_repeat(' ', $width - $vis).self::RESET;
        }

        return $ansiText.self::RESET;
    }

    /**
     * Sleek thin horizontal progress bar using `━` filled + `─` track.
     *
     * @param array{0: int, 1: int, 2: int} $fillRgb
     * @param array{0: int, 1: int, 2: int} $bg
     */
    public static function slimBar(float $ratio, int $width, array $fillRgb, array $bg = Theme::SURFACE): string
    {
        $width = max(1, $width);
        $ratio = max(0.0, min(1.0, $ratio));
        $filled = (int) round($ratio * $width);
        if ($ratio > 0.02 && 0 === $filled) {
            $filled = 1;
        }
        $empty = max(0, $width - $filled);

        $out = '';
        if ($filled > 0) {
            $out .= self::style($fillRgb, $bg).str_repeat('━', $filled);
        }
        if ($empty > 0) {
            $out .= self::style(Theme::BORDER, $bg).str_repeat('─', $empty);
        }

        return $out;
    }

    /**
     * Legacy block bar retained for backwards compatibility.
     */
    public static function bar(float $ratio, int $width): string
    {
        $ratio = max(0.0, min(1.0, $ratio));
        $filled = (int) round($ratio * $width);

        return str_repeat('█', $filled).str_repeat('░', max(0, $width - $filled));
    }

    /**
     * Subtle dark pill badge (` N+1 `, ` MEM `, ` CPU `, ` OK `).
     *
     * @param array{0: int, 1: int, 2: int} $fg
     * @param array{0: int, 1: int, 2: int} $bg
     */
    public static function pill(string $label, array $fg, array $bg): string
    {
        return self::style($fg, $bg, true).' '.$label.' '.self::RESET;
    }

    /** @return list<string> */
    public static function wrapText(string $text, int $width, int $maxLines = 4): array
    {
        if ($width <= 4 || '' === trim($text)) {
            return [];
        }

        $words = preg_split('/\s+/', trim($text)) ?: [];
        $lines = [];
        $current = '';

        foreach ($words as $w) {
            if ('' === $current) {
                $current = Format::strLen($w) > $width ? Format::strSub($w, 0, $width - 1).'…' : $w;
            } elseif (Format::strLen($current) + 1 + Format::strLen($w) <= $width) {
                $current .= ' '.$w;
            } else {
                $lines[] = $current;
                if (\count($lines) >= $maxLines) {
                    return $lines;
                }
                $current = Format::strLen($w) > $width ? Format::strSub($w, 0, $width - 1).'…' : $w;
            }
        }

        if ('' !== $current && \count($lines) < $maxLines) {
            $lines[] = $current;
        }

        return $lines;
    }
}
