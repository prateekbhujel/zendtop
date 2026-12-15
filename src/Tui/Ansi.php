<?php

declare(strict_types=1);

namespace ZendTop\Tui;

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

    public static function fgBg(int $fr, int $fg, int $fb, int $br, int $bg, int $bb): string
    {
        return "\e[38;2;{$fr};{$fg};{$fb};48;2;{$br};{$bg};{$bb}m";
    }

    /**
     * Warm flame palette for time mode, violet/cyan palette for memory mode, teal for SQL/PDO frames.
     *
     * @return array{0: int, 1: int, 2: int}
     */
    public static function flameColor(string $funcName, string $mode, bool $isInternal): array
    {
        $h = abs(crc32($funcName));

        if (str_starts_with($funcName, 'PDO') || str_contains($funcName, 'Query') || str_contains($funcName, 'Repository')) {
            $palette = [
                [20, 148, 136],
                [13, 128, 140],
                [24, 162, 150],
                [15, 118, 110],
            ];

            return $palette[$h % \count($palette)];
        }

        if ('memory' === $mode) {
            $palette = [
                [124, 58, 237],
                [139, 92, 246],
                [109, 40, 217],
                [168, 85, 247],
                [99, 102, 241],
            ];

            return $palette[$h % \count($palette)];
        }

        if ($isInternal) {
            $palette = [
                [59, 130, 246],
                [37, 99, 235],
                [79, 70, 229],
            ];

            return $palette[$h % \count($palette)];
        }

        $palette = [
            [217, 70, 56],
            [228, 92, 47],
            [234, 118, 42],
            [214, 62, 74],
            [202, 82, 42],
            [230, 138, 46],
        ];

        return $palette[$h % \count($palette)];
    }

    public static function pad(string $text, int $width): string
    {
        $len = mb_strlen($text);
        if ($len >= $width) {
            return mb_substr($text, 0, $width);
        }

        return $text.str_repeat(' ', $width - $len);
    }

    public static function bar(float $ratio, int $width): string
    {
        $ratio = max(0.0, min(1.0, $ratio));
        $filled = (int) round($ratio * $width);

        return str_repeat('█', $filled).str_repeat('░', max(0, $width - $filled));
    }
}
