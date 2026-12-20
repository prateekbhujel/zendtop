<?php

declare(strict_types=1);

namespace ZendTop\Profile;

use ZendTop\Format;

final class SourceSnippet
{
    private const MAX_CACHE_ENTRIES = 64;

    /** @var array<string, array{mtime: int, size: int, lines: list<string>|null}> */
    private static array $fileCache = [];

    /**
     * Reads up to $radius lines before and after $targetLine, dedenting shared whitespace.
     *
     * @return list<array{line: int, code: string, highlight: bool}>
     */
    public static function read(string $file, int $targetLine, int $before = 3, int $after = 5): array
    {
        if ('' === $file || $targetLine <= 0) {
            return [];
        }

        $allLines = self::loadLines($file);
        if (null === $allLines || [] === $allLines) {
            return [];
        }

        $total = \count($allLines);
        $start = max(1, $targetLine - $before);
        $end = min($total, $targetLine + $after);

        $raw = [];
        $minIndent = PHP_INT_MAX;
        for ($ln = $start; $ln <= $end; $ln++) {
            $text = Format::sanitizeText(str_replace("\t", '    ', rtrim($allLines[$ln - 1], "\r\n")));
            if ('' !== trim($text)) {
                $indent = \strlen($text) - \strlen(ltrim($text, ' '));
                if ($indent < $minIndent) {
                    $minIndent = $indent;
                }
            }
            $raw[] = ['line' => $ln, 'code' => $text, 'highlight' => $ln === $targetLine];
        }

        if (PHP_INT_MAX === $minIndent) {
            $minIndent = 0;
        }

        if ($minIndent > 0) {
            foreach ($raw as &$entry) {
                if ('' !== $entry['code']) {
                    $entry['code'] = substr($entry['code'], min($minIndent, \strlen($entry['code'])));
                }
            }
            unset($entry);
        }

        return $raw;
    }

    /** @return list<string>|null */
    private static function loadLines(string $file): ?array
    {
        clearstatcache(true, $file);
        if (!is_file($file) || !is_readable($file)) {
            unset(self::$fileCache[$file]);

            return null;
        }

        $size = (int) filesize($file);
        if ($size > 2_000_000) {
            unset(self::$fileCache[$file]);

            return null;
        }

        $mtime = (int) (filemtime($file) ?: 0);
        if (isset(self::$fileCache[$file])
            && self::$fileCache[$file]['mtime'] === $mtime
            && self::$fileCache[$file]['size'] === $size
        ) {
            return self::$fileCache[$file]['lines'];
        }

        if (\count(self::$fileCache) >= self::MAX_CACHE_ENTRIES && !isset(self::$fileCache[$file])) {
            array_shift(self::$fileCache);
        }

        $lines = file($file);
        $entry = [
            'mtime' => $mtime,
            'size' => $size,
            'lines' => false === $lines ? null : array_values($lines),
        ];
        self::$fileCache[$file] = $entry;

        return $entry['lines'];
    }
}
