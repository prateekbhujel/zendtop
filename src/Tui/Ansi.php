<?php

declare(strict_types=1);

namespace ZendTop\Tui;

use ZendTop\Format;

final class Ansi
{
    public const RESET = "\e[0m";
    public const BOLD = "\e[1m";
    public const DIM = "\e[2m";
    public const UNDERLINE = "\e[4m";
    public const REVERSE = "\e[7m";

    private static bool $trueColor = true;

    /** @var array<int, int> */
    private static array $color256Cache = [];

    public static function setTrueColor(bool $enabled): void
    {
        self::$trueColor = $enabled;
    }

    /**
     * Maps an RGB triple to its closest xterm 256-color palette index (16-255)
     * for terminals without 24-bit TrueColor support (e.g. macOS Terminal.app).
     */
    public static function rgbTo256(int $r, int $g, int $b): int
    {
        $key = ($r << 16) | ($g << 8) | $b;
        if (isset(self::$color256Cache[$key])) {
            return self::$color256Cache[$key];
        }

        static $levels = [0, 95, 135, 175, 215, 255];
        $ri = self::nearestLevel($r, $levels);
        $gi = self::nearestLevel($g, $levels);
        $bi = self::nearestLevel($b, $levels);
        $cubeIdx = 16 + (36 * $ri) + (6 * $gi) + $bi;
        $dr = $r - $levels[$ri];
        $dg = $g - $levels[$gi];
        $db = $b - $levels[$bi];
        $cubeDist = ($dr * $dr) + ($dg * $dg) + ($db * $db);

        $grayAvg = (int) round(($r + $g + $b) / 3);
        $grayStep = max(0, min(23, (int) round(($grayAvg - 8) / 10)));
        $grayVal = 8 + ($grayStep * 10);
        $gr = $r - $grayVal;
        $gg = $g - $grayVal;
        $gb = $b - $grayVal;
        $grayDist = ($gr * $gr) + ($gg * $gg) + ($gb * $gb);

        return self::$color256Cache[$key] = ($grayDist < $cubeDist) ? (232 + $grayStep) : $cubeIdx;
    }

    /** @param list<int> $levels */
    private static function nearestLevel(int $v, array $levels): int
    {
        $best = 0;
        $bestDist = 1000;
        foreach ($levels as $idx => $lv) {
            $d = abs($v - $lv);
            if ($d < $bestDist) {
                $bestDist = $d;
                $best = $idx;
            }
        }

        return $best;
    }

    public static function fg(int $r, int $g, int $b): string
    {
        if (!self::$trueColor) {
            return "\e[38;5;".self::rgbTo256($r, $g, $b).'m';
        }

        return "\e[38;2;{$r};{$g};{$b}m";
    }

    public static function bg(int $r, int $g, int $b): string
    {
        if (!self::$trueColor) {
            return "\e[48;5;".self::rgbTo256($r, $g, $b).'m';
        }

        return "\e[48;2;{$r};{$g};{$b}m";
    }

    /** @param array{0: int, 1: int, 2: int}|null $rgb */
    public static function fgRgb(?array $rgb): string
    {
        if (null === $rgb) {
            return "\e[22;39m";
        }
        if ($rgb[0] < 0) {
            return "\e[1;39m";
        }

        return self::fg($rgb[0], $rgb[1], $rgb[2]);
    }

    /** @param array{0: int, 1: int, 2: int}|null $rgb */
    public static function bgRgb(?array $rgb): string
    {
        if (null === $rgb) {
            return "\e[49m";
        }

        return self::bg($rgb[0], $rgb[1], $rgb[2]);
    }

    /**
     * @param array{0: int, 1: int, 2: int}|null $fg
     * @param array{0: int, 1: int, 2: int}|null $bg
     */
    public static function style(?array $fg, ?array $bg = null, bool $bold = false): string
    {
        $isBrightDefault = null !== $fg && $fg[0] < 0;
        $weight = ($bold || $isBrightDefault) ? '1' : '22';

        if (null === $fg || $isBrightDefault) {
            $fgPart = '39';
        } elseif (!self::$trueColor) {
            $fgPart = '38;5;'.self::rgbTo256($fg[0], $fg[1], $fg[2]);
        } else {
            $fgPart = "38;2;{$fg[0]};{$fg[1]};{$fg[2]}";
        }

        if (null === $bg) {
            $bgPart = '49';
        } elseif (!self::$trueColor) {
            $bgPart = '48;5;'.self::rgbTo256($bg[0], $bg[1], $bg[2]);
        } else {
            $bgPart = "48;2;{$bg[0]};{$bg[1]};{$bg[2]}";
        }

        return "\e[{$weight};{$fgPart};{$bgPart}m";
    }

    /**
     * Restrained flamegraph palette: warm copper for userland app code, dimmed charcoal-slate
     * for vendor/wp-includes, verdigris for SQL/HTTP I/O, plum for {gc}, ochre for {compile}.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    public static function flameColor(string $funcName, string $mode, bool $isInternal, bool $isVendor = false): array
    {
        if ('{gc}' === $funcName) {
            return [120, 82, 148];
        }
        if ('{compile}' === $funcName) {
            return [142, 112, 48];
        }

        $h = abs(crc32($funcName));

        if (str_starts_with($funcName, 'curl_')
            || 'file_get_contents' === $funcName
        ) {
            $palette = [
                [56, 98, 134],
                [50, 90, 126],
            ];

            return $palette[$h % \count($palette)];
        }

        if (str_starts_with($funcName, 'PDO')
            || str_starts_with($funcName, 'mysqli')
            || str_starts_with($funcName, 'SQLite3')
            || str_starts_with($funcName, 'pg_query')
        ) {
            $palette = [
                [42, 108, 104],
                [38, 98, 102],
                [48, 114, 108],
            ];

            return $palette[$h % \count($palette)];
        }

        if ($isVendor) {
            $palette = [
                [47, 48, 60],
                [54, 55, 68],
                [42, 43, 54],
            ];

            return $palette[$h % \count($palette)];
        }

        if ('memory' === $mode) {
            $palette = [
                [108, 72, 148],
                [118, 78, 158],
                [98, 68, 138],
                [124, 84, 152],
            ];

            return $palette[$h % \count($palette)];
        }

        if ($isInternal) {
            $palette = [
                [54, 76, 107],
                [48, 69, 99],
                [61, 82, 114],
            ];

            return $palette[$h % \count($palette)];
        }

        $palette = [
            [156, 86, 51],
            [145, 77, 54],
            [163, 96, 50],
            [137, 79, 57],
            [150, 88, 53],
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

    public static function padLeft(string $text, int $width): string
    {
        $text = Format::truncate($text, $width);

        return str_repeat(' ', $width - Format::strLen($text)).$text;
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
     * @param array{0: int, 1: int, 2: int}|null $bg
     */
    public static function fitAnsi(string $ansiText, int $width, ?array $bg = Theme::BG): string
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
     * Render `zend` + crimson ink-stamped `top` using SGR reverse video so
     * transparent dark, light, and 256-color terminals need no solid RGB fill.
     *
     * @param array{0: int, 1: int, 2: int}|null $bg
     */
    public static function brand(?array $bg = Theme::BAR_BG): string
    {
        return self::style(Theme::TEXT_BRIGHT, $bg, true).'zend'
            .self::style(Theme::CRIMSON, $bg, true).self::REVERSE.'top'.self::RESET
            .self::bgRgb($bg);
    }

    /**
     * Stippled fill and diagonal track keep proportions visible without color.
     *
     * @param array{0: int, 1: int, 2: int}      $fillRgb
     * @param array{0: int, 1: int, 2: int}|null $bg
     */
    public static function slimBar(float $ratio, int $width, array $fillRgb, ?array $bg = Theme::BG): string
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
            $out .= self::style($fillRgb, $bg).str_repeat('▓', $filled);
        }
        if ($empty > 0) {
            $out .= self::style(Theme::BORDER, $bg).self::DIM.str_repeat('╱', $empty).self::RESET;
        }

        return $out;
    }

    public static function bar(float $ratio, int $width): string
    {
        $ratio = max(0.0, min(1.0, $ratio));
        $filled = (int) round($ratio * $width);

        return str_repeat('█', $filled).str_repeat('░', max(0, $width - $filled));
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
            if ('' !== $current && Format::strLen($current) + 1 + Format::strLen($w) > $width) {
                $lines[] = $current;
                if (\count($lines) >= $maxLines) {
                    return $lines;
                }
                $current = '';
            }
            // Long endpoints can occupy several rows without spaces.
            while (Format::strLen($w) > $width) {
                if (\count($lines) + 1 >= $maxLines) {
                    $lines[] = Format::truncate($w, $width);

                    return $lines;
                }
                $lines[] = Format::strSub($w, 0, $width);
                $w = Format::strSub($w, $width);
            }
            $current .= ('' === $current ? '' : ' ').$w;
        }

        if ('' !== $current && \count($lines) < $maxLines) {
            $lines[] = $current;
        }

        return $lines;
    }
}
