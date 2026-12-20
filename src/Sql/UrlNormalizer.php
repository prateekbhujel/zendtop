<?php

declare(strict_types=1);

namespace ZendTop\Sql;

use ZendTop\Profile\HttpEvent;
use ZendTop\Profile\HttpGroup;

final class UrlNormalizer
{
    /**
     * Normalizes path segments containing numeric IDs, UUIDs, or long hex hashes
     * so repeated calls to `/v1/orders/101` and `/v1/orders/102` group together.
     */
    public static function normalize(string $url): string
    {
        $parts = parse_url($url);
        if (!\is_array($parts) || empty($parts['host'])) {
            return $url;
        }

        $scheme = strtolower($parts['scheme'] ?? 'http');
        $host = strtolower($parts['host']);
        $port = isset($parts['port']) ? ':'.$parts['port'] : '';
        $path = $parts['path'] ?? '/';

        $segments = explode('/', $path);
        foreach ($segments as &$seg) {
            if ('' === $seg) {
                continue;
            }
            if (1 === preg_match('/^\d+$/', $seg)) {
                $seg = '{id}';
            } elseif (1 === preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/i', $seg)) {
                $seg = '{uuid}';
            } elseif (1 === preg_match('/^[0-9a-f]{16,}$/i', $seg)) {
                $seg = '{hash}';
            }
        }
        unset($seg);

        return $scheme.'://'.$host.$port.implode('/', $segments);
    }

    /**
     * @param list<HttpEvent> $events
     * @return list<HttpGroup>
     */
    public static function analyze(array $events, int $loopThreshold = 3, int $slowNs = 100_000_000): array
    {
        /** @var array<string, array{normalized: string, sample: string, caller: string, file: string, line: int, count: int, totalNs: int, maxNs: int, totalAlloc: int}> $buckets */
        $buckets = [];

        foreach ($events as $ev) {
            $norm = self::normalize($ev->url);
            $key = $norm."\0".$ev->caller."\0".$ev->file."\0".$ev->line;

            if (!isset($buckets[$key])) {
                $buckets[$key] = [
                    'normalized' => $norm,
                    'sample' => $ev->url,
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
            if ($b['count'] >= $loopThreshold) {
                $severity = HttpGroup::SEVERITY_N_PLUS_ONE;
            } elseif ($b['maxNs'] >= $slowNs) {
                $severity = HttpGroup::SEVERITY_SLOW;
            } else {
                $severity = HttpGroup::SEVERITY_OK;
            }

            $groups[] = new HttpGroup(
                normalizedUrl: $b['normalized'],
                sampleUrl: $b['sample'],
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

        usort($groups, static function (HttpGroup $a, HttpGroup $b): int {
            $rank = static fn (string $s): int => match ($s) {
                HttpGroup::SEVERITY_N_PLUS_ONE => 0,
                HttpGroup::SEVERITY_SLOW => 1,
                default => 2,
            };

            return ($rank($a->severity) <=> $rank($b->severity))
                ?: ($b->totalNs <=> $a->totalNs)
                ?: ($b->count <=> $a->count);
        });

        return $groups;
    }
}
