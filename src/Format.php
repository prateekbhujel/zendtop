<?php

declare(strict_types=1);

namespace ZendTop;

final class Format
{
    public static function ns(int|float $ns): string
    {
        $abs = abs((float) $ns);
        $sign = $ns < 0 ? '-' : '';

        if ($abs >= 1_000_000_000) {
            return sprintf('%s%.2fs', $sign, $abs / 1_000_000_000);
        }
        if ($abs >= 1_000_000) {
            return sprintf('%s%.2fms', $sign, $abs / 1_000_000);
        }
        if ($abs >= 1_000) {
            return sprintf('%s%.1fus', $sign, $abs / 1_000);
        }

        return sprintf('%s%dns', $sign, (int) round($abs));
    }

    public static function bytes(int|float $bytes): string
    {
        $abs = abs((float) $bytes);
        $sign = $bytes < 0 ? '-' : '';

        if ($abs >= 1024 * 1024 * 1024) {
            return sprintf('%s%.2f GB', $sign, $abs / (1024 * 1024 * 1024));
        }
        if ($abs >= 1024 * 1024) {
            return sprintf('%s%.2f MB', $sign, $abs / (1024 * 1024));
        }
        if ($abs >= 1024) {
            return sprintf('%s%.1f KB', $sign, $abs / 1024);
        }

        return sprintf('%s%d B', $sign, (int) round($abs));
    }

    public static function pct(int|float $part, int|float $total): string
    {
        if ($total <= 0) {
            return '0.0%';
        }

        return sprintf('%.1f%%', ($part / $total) * 100.0);
    }

    public static function deltaPct(int|float $before, int|float $after): string
    {
        if ($before == 0) {
            return $after == 0 ? '0.0%' : '+inf%';
        }
        $pct = (($after - $before) / abs((float) $before)) * 100.0;

        return sprintf('%+.1f%%', $pct);
    }

    public static function count(int $n): string
    {
        return number_format($n);
    }

    public static function strLen(string $s): int
    {
        if (\function_exists('mb_strlen')) {
            return mb_strlen($s, 'UTF-8');
        }
        $n = @preg_match_all('/./us', $s);

        return false !== $n ? $n : \strlen($s);
    }

    public static function strSub(string $s, int $start, ?int $length = null): string
    {
        if (\function_exists('mb_substr')) {
            return mb_substr($s, $start, $length, 'UTF-8');
        }
        $chars = @preg_split('//u', $s, -1, \PREG_SPLIT_NO_EMPTY);
        if (!\is_array($chars)) {
            return null === $length ? substr($s, $start) : substr($s, $start, $length);
        }

        return implode('', \array_slice($chars, $start, $length));
    }

    public static function truncate(string $s, int $max): string
    {
        if ($max <= 0) {
            return '';
        }
        if (self::strLen($s) <= $max) {
            return $s;
        }
        if ($max <= 1) {
            return self::strSub($s, 0, $max);
        }

        return self::strSub($s, 0, $max - 1).'…';
    }
}
