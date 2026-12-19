<?php

declare(strict_types=1);

namespace ZendTop\Sql;

use ZendTop\Profile\SqlEvent;
use ZendTop\Profile\SqlGroup;

final class QueryNormalizer
{
    public static function normalize(string $sql): string
    {
        // Single-pass SQL lexer: preserve double-quoted ("table") and backtick (`table`) identifiers,
        // replace single-quoted string literals (including E'...', N'...', X'...', B'...'),
        // hex literals (0x...), and standalone numeric literals with ?.
        $pattern = '/"(?:""|[^"])*"|`(?:``|[^`])*`|\b[eEnNxXbB]\'(?:\\\\.|\'\'|[^\'])*\'|\'(?:\\\\.|\'\'|[^\'])*\'|\b0[xX][0-9a-fA-F]+\b|\b\d+(?:\.\d+)?(?:[eE][+-]?\d+)?\b|\s+/';

        $s = preg_replace_callback($pattern, static function (array $m): string {
            $tok = $m[0];
            $first = $tok[0];
            if ('"' === $first || '`' === $first) {
                return $tok;
            }
            if ('' === trim($tok)) {
                return ' ';
            }

            return '?';
        }, trim($sql)) ?? trim($sql);

        $s = trim($s);
        // Collapse IN (?, ?, ...) lists into IN (?)
        $s = preg_replace('/\bIN\s*\(\s*-?\?(?:\s*,\s*-?\?)*\s*\)/i', 'IN (?)', $s) ?? $s;
        // Collapse VALUES (?, ...), (?, ...) multi-row inserts
        $s = preg_replace('/\bVALUES\s*(\(\s*-?\?(?:\s*,\s*-?\?)*\s*\))(?:\s*,\s*\(\s*-?\?(?:\s*,\s*-?\?)*\s*\))+/i', 'VALUES $1, ...', $s) ?? $s;

        return $s;
    }

    public static function isControlStatement(string $normalizedSql): bool
    {
        return 1 === preg_match(
            '/^(?:BEGIN(?:\s+(?:DEFERRED|IMMEDIATE|EXCLUSIVE|WORK|TRANSACTION))?|\bSTART\s+TRANSACTION|COMMIT(?:\s+(?:WORK|TRANSACTION))?|ROLLBACK(?:\s+(?:WORK|TRANSACTION|TO\b.*))?|SAVEPOINT\b.*|RELEASE(?:\s+SAVEPOINT)?\b.*|SET\b.*|PRAGMA\b.*|USE\b.*|DEALLOCATE\b.*|PREPARE\b.*)$/i',
            trim($normalizedSql),
        );
    }

    /**
     * @param list<SqlEvent> $events
     * @return list<SqlGroup>
     */
    public static function analyze(array $events, int $nPlusOneThreshold = 5, int $slowQueryNs = 10_000_000): array
    {
        /** @var array<string, array{normalized: string, sample: string, caller: string, file: string, line: int, count: int, totalNs: int, maxNs: int, totalAlloc: int}> $buckets */
        $buckets = [];

        foreach ($events as $ev) {
            $norm = self::normalize($ev->sql);
            $key = $norm."\0".$ev->caller."\0".$ev->file."\0".$ev->line;

            if (!isset($buckets[$key])) {
                $buckets[$key] = [
                    'normalized' => $norm,
                    'sample' => trim(preg_replace('/\s+/', ' ', $ev->sql) ?? $ev->sql),
                    'caller' => $ev->caller,
                    'file' => $ev->file,
                    'line' => $ev->line,
                    'count' => 0,
                    'totalNs' => 0,
                    'maxNs' => 0,
                    'totalAlloc' => 0,
                ];
            }

            $buckets[$key]['count']++;
            $buckets[$key]['totalNs'] += $ev->ns;
            if ($ev->ns > $buckets[$key]['maxNs']) {
                $buckets[$key]['maxNs'] = $ev->ns;
            }
            $buckets[$key]['totalAlloc'] += $ev->alloc;
        }

        $groups = [];
        foreach ($buckets as $b) {
            $isControl = self::isControlStatement($b['normalized']);
            if (!$isControl && $b['count'] >= $nPlusOneThreshold) {
                $severity = SqlGroup::SEVERITY_N_PLUS_ONE;
            } elseif ($b['maxNs'] >= $slowQueryNs) {
                $severity = SqlGroup::SEVERITY_SLOW;
            } elseif (!$isControl && $b['count'] >= 2) {
                $severity = SqlGroup::SEVERITY_DUP;
            } else {
                $severity = SqlGroup::SEVERITY_OK;
            }

            $groups[] = new SqlGroup(
                normalizedSql: $b['normalized'],
                sampleSql: $b['sample'],
                caller: $b['caller'],
                file: $b['file'],
                line: $b['line'],
                count: $b['count'],
                totalNs: $b['totalNs'],
                maxNs: $b['maxNs'],
                totalAlloc: $b['totalAlloc'],
                severity: $severity,
            );
        }

        usort($groups, static function (SqlGroup $a, SqlGroup $b): int {
            $rank = static fn (string $s): int => match ($s) {
                SqlGroup::SEVERITY_N_PLUS_ONE => 0,
                SqlGroup::SEVERITY_SLOW => 1,
                SqlGroup::SEVERITY_DUP => 2,
                default => 3,
            };

            return ($rank($a->severity) <=> $rank($b->severity))
                ?: ($b->totalNs <=> $a->totalNs)
                ?: ($b->count <=> $a->count);
        });

        return $groups;
    }
}
