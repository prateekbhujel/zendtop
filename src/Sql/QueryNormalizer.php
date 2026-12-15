<?php

declare(strict_types=1);

namespace ZendTop\Sql;

use ZendTop\Profile\SqlEvent;
use ZendTop\Profile\SqlGroup;

final class QueryNormalizer
{
    public static function normalize(string $sql): string
    {
        $s = trim(preg_replace('/\s+/', ' ', $sql) ?? $sql);
        // Replace single-quoted and double-quoted string literals
        $s = preg_replace("/'(?:\\\\.|''|[^'])*'/", '?', $s) ?? $s;
        $s = preg_replace('/"(?:\\\\.|""|[^"])*"/', '?', $s) ?? $s;
        // Replace numeric literals (not part of identifiers)
        $s = preg_replace('/\b\d+(?:\.\d+)?\b/', '?', $s) ?? $s;
        // Collapse IN (?, ?, ...) lists into IN (?)
        $s = preg_replace('/\bIN\s*\(\s*\?(?:\s*,\s*\?)*\s*\)/i', 'IN (?)', $s) ?? $s;
        // Collapse VALUES (?, ...), (?, ...) multi-row inserts
        $s = preg_replace('/\bVALUES\s*(\(\s*\?(?:\s*,\s*\?)*\s*\))(?:\s*,\s*\(\s*\?(?:\s*,\s*\?)*\s*\))+/i', 'VALUES $1, ...', $s) ?? $s;

        return $s;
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
            if ($b['count'] >= $nPlusOneThreshold) {
                $severity = SqlGroup::SEVERITY_N_PLUS_ONE;
            } elseif ($b['maxNs'] >= $slowQueryNs) {
                $severity = SqlGroup::SEVERITY_SLOW;
            } elseif ($b['count'] >= 2) {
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
