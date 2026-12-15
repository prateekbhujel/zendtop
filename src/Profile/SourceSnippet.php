<?php

declare(strict_types=1);

namespace ZendTop\Profile;

final class SourceSnippet
{
    /** @var array<string, list<string>|null> */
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
            $text = str_replace("\t", '    ', rtrim($allLines[$ln - 1], "\r\n"));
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
        if (\array_key_exists($file, self::$fileCache)) {
            return self::$fileCache[$file];
        }

        if (!is_file($file) || !is_readable($file) || (int) filesize($file) > 2_000_000) {
            return self::$fileCache[$file] = null;
        }

        $lines = file($file);

        return self::$fileCache[$file] = false === $lines ? null : array_values($lines);
    }
}
