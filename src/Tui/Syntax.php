<?php

declare(strict_types=1);

namespace ZendTop\Tui;

final class Syntax
{
    private const PHP_KEYWORDS = [
        'function' => true, 'return' => true, 'foreach' => true, 'for' => true,
        'if' => true, 'else' => true, 'elseif' => true, 'new' => true,
        'public' => true, 'private' => true, 'protected' => true, 'static' => true,
        'final' => true, 'readonly' => true, 'class' => true, 'as' => true,
        'try' => true, 'catch' => true, 'throw' => true, 'match' => true,
        'array' => true, 'int' => true, 'string' => true, 'bool' => true, 'void' => true,
        'null' => true, 'true' => true, 'false' => true, 'use' => true, 'echo' => true,
    ];

    private const SQL_KEYWORDS = [
        'SELECT' => true, 'FROM' => true, 'WHERE' => true, 'AND' => true, 'OR' => true,
        'IN' => true, 'ORDER' => true, 'BY' => true, 'GROUP' => true, 'LIMIT' => true,
        'INSERT' => true, 'INTO' => true, 'VALUES' => true, 'UPDATE' => true, 'SET' => true,
        'DELETE' => true, 'CREATE' => true, 'TABLE' => true, 'PRIMARY' => true, 'KEY' => true,
        'JOIN' => true, 'LEFT' => true, 'INNER' => true, 'ON' => true, 'AS' => true,
        'INTEGER' => true, 'TEXT' => true, 'COUNT' => true,
    ];

    /**
     * Lightweight, fast PHP syntax coloring for TUI source snippets.
     *
     * @param array{0: int, 1: int, 2: int} $bg
     */
    public static function phpLine(string $code, array $bg): string
    {
        $trimmed = ltrim($code);
        if (str_starts_with($trimmed, '//') || str_starts_with($trimmed, '#') || str_starts_with($trimmed, '/*') || str_starts_with($trimmed, '*')) {
            return Ansi::style(Theme::MUTED, $bg).$code;
        }

        $pattern = '/(\'(?:\\\\.|[^\'])*\'|"(?:\\\\.|[^"])*"|\$[A-Za-z_]\w*|\b\d+(?:\.\d+)?\b|\b[A-Za-z_]\w*\b|\/\/.*$)/';
        $parts = preg_split($pattern, $code, -1, \PREG_SPLIT_DELIM_CAPTURE | \PREG_SPLIT_NO_EMPTY);
        if (false === $parts) {
            return Ansi::style(Theme::TEXT, $bg).$code;
        }

        $out = '';
        foreach ($parts as $tok) {
            if (str_starts_with($tok, '//')) {
                $out .= Ansi::style(Theme::MUTED, $bg).$tok;
            } elseif (str_starts_with($tok, "'") || str_starts_with($tok, '"')) {
                $out .= Ansi::style([165, 214, 167], $bg).$tok;
            } elseif (str_starts_with($tok, '$')) {
                $out .= Ansi::style([121, 192, 255], $bg).$tok;
            } elseif ($tok[0] >= '0' && $tok[0] <= '9') {
                $out .= Ansi::style(Theme::AMBER, $bg).$tok;
            } elseif (isset(self::PHP_KEYWORDS[$tok])) {
                $out .= Ansi::style(Theme::PURPLE, $bg).$tok;
            } else {
                $out .= Ansi::style(Theme::TEXT, $bg).$tok;
            }
        }

        return $out;
    }

    /**
     * Lightweight SQL syntax coloring for TUI SQL inspector.
     *
     * @param array{0: int, 1: int, 2: int} $bg
     */
    public static function sqlLine(string $sql, array $bg): string
    {
        $parts = preg_split('/(\?|\b[A-Za-z_]\w*\b|\'(?:\\\\.|[^\'])*\')/', $sql, -1, \PREG_SPLIT_DELIM_CAPTURE | \PREG_SPLIT_NO_EMPTY);
        if (false === $parts) {
            return Ansi::style(Theme::TEXT, $bg).$sql;
        }

        $out = '';
        foreach ($parts as $tok) {
            if ('?' === $tok) {
                $out .= Ansi::style(Theme::AMBER, $bg, true).$tok;
            } elseif (str_starts_with($tok, "'")) {
                $out .= Ansi::style([165, 214, 167], $bg).$tok;
            } elseif (isset(self::SQL_KEYWORDS[strtoupper($tok)])) {
                $out .= Ansi::style(Theme::ACCENT, $bg, true).$tok;
            } else {
                $out .= Ansi::style(Theme::TEXT, $bg).$tok;
            }
        }

        return $out;
    }
}
