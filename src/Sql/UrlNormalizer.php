<?php

declare(strict_types=1);

namespace ZendTop\Sql;

use ZendTop\Format;
use ZendTop\Profile\HttpChain;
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
        $url = Format::sanitizeText($url);
        $parts = parse_url($url);
        if (!\is_array($parts) || empty($parts['host']) || str_contains($parts['host'], '\\')) {
            // A malformed or truncated authority may still contain credentials.
            return '[unknown URL]';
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
        /** @var array<string, array{normalized: string, sample: string, caller: string, file: string, line: int, events: list<HttpEvent>, totalNs: int, maxNs: int, totalAlloc: int, perProc: array<int, int>, nodeNs: array<int, int>, inPdoTxCount: int}> $buckets */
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
                    'events' => [],
                    'totalNs' => 0,
                    'maxNs' => 0,
                    'totalAlloc' => 0,
                    'perProc' => [],
                    'nodeNs' => [],
                    'inPdoTxCount' => 0,
                ];
            }

            if (null !== $ev->process) {
                $buckets[$key]['perProc'][$ev->process] = ($buckets[$key]['perProc'][$ev->process] ?? 0) + 1;
            }
            if ($ev->nodeId >= 0) {
                $buckets[$key]['nodeNs'][$ev->nodeId] = ($buckets[$key]['nodeNs'][$ev->nodeId] ?? 0) + max(1, $ev->ns);
            }
            if ($ev->inPdoTx) {
                $buckets[$key]['inPdoTxCount']++;
            }
            $buckets[$key]['events'][] = $ev;
            $buckets[$key]['totalNs'] += $ev->ns;
            if ($ev->ns > $buckets[$key]['maxNs']) {
                $buckets[$key]['maxNs'] = $ev->ns;
            }
            $buckets[$key]['totalAlloc'] += $ev->alloc;
        }

        $groups = [];
        foreach ($buckets as $b) {
            $count = \count($b['events']);
            $maxPerProc = [] !== $b['perProc'] ? max($b['perProc']) : 0;
            if ($maxPerProc >= $loopThreshold) {
                $severity = HttpGroup::SEVERITY_N_PLUS_ONE;
            } elseif ($b['maxNs'] >= $slowNs) {
                $severity = HttpGroup::SEVERITY_SLOW;
            } else {
                $severity = HttpGroup::SEVERITY_OK;
            }

            $nodeId = -1;
            if ([] !== $b['nodeNs']) {
                arsort($b['nodeNs'], \SORT_NUMERIC);
                $nodeId = (int) array_key_first($b['nodeNs']);
            }

            $groups[] = new HttpGroup(
                normalizedUrl: $b['normalized'],
                sampleUrl: $b['sample'],
                caller: $b['caller'],
                file: $b['file'],
                line: $b['line'],
                count: $count,
                totalNs: $b['totalNs'],
                maxNs: $b['maxNs'],
                totalAlloc: $b['totalAlloc'],
                severity: $severity,
                overlapNs: HttpEvent::overlapNs($b['events']),
                nodeId: $nodeId,
                inPdoTxCount: $b['inPdoTxCount'],
            );
        }

        usort($groups, static function (HttpGroup $a, HttpGroup $b): int {
            $rank = static fn (string $s): int => match ($s) {
                HttpGroup::SEVERITY_N_PLUS_ONE => 0,
                HttpGroup::SEVERITY_SLOW => 1,
                default => 2,
            };

            return ($rank($a->severity) <=> $rank($b->severity))
                ?: ($b->wallNs() <=> $a->wallNs())
                ?: ($b->count <=> $a->count);
        });

        return $groups;
    }

    /**
     * Detects chains of back-to-back non-overlapping outgoing HTTP calls that could run in parallel.
     * Legacy untimed events (startNs === null) are skipped.
     *
     * @param list<HttpEvent> $events
     * @return list<HttpChain>
     */
    public static function sequentialChains(array $events, int $maxGapNs = 10_000_000): array
    {
        $timed = array_values(array_filter(
            $events,
            static fn (HttpEvent $ev): bool => null !== $ev->startNs && $ev->ns > 0,
        ));
        if (\count($timed) < 2) {
            return [];
        }

        usort($timed, static fn (HttpEvent $a, HttpEvent $b): int => ($a->startNs <=> $b->startNs) ?: ($b->ns <=> $a->ns));

        $chains = [];
        /** @var list<HttpEvent> $current */
        $current = [$timed[0]];
        $chainEnd = $timed[0]->startNs + $timed[0]->ns;

        for ($i = 1, $n = \count($timed); $i < $n; $i++) {
            $ev = $timed[$i];
            $evStart = $ev->startNs;
            $evEnd = $evStart + $ev->ns;

            if ($evStart >= $chainEnd && ($evStart - $chainEnd) <= $maxGapNs) {
                $current[] = $ev;
                $chainEnd = $evEnd;
            } else {
                $built = self::buildChain($current);
                if (null !== $built) {
                    $chains[] = $built;
                }
                // A nested request cannot start a new chain at its parent's end time.
                $current = $evEnd < $chainEnd ? [] : [$ev];
                $chainEnd = max($chainEnd, $evEnd);
            }
        }

        $built = self::buildChain($current);
        if (null !== $built) {
            $chains[] = $built;
        }

        usort($chains, static fn (HttpChain $a, HttpChain $b): int => ($b->saveableNs() <=> $a->saveableNs())
            ?: ($b->totalNs <=> $a->totalNs));

        return $chains;
    }

    /**
     * @param list<HttpEvent> $events
     */
    private static function buildChain(array $events): ?HttpChain
    {
        if (\count($events) < 2) {
            return null;
        }

        $totalNs = 0;
        $longestNs = 0;
        $endpoints = [];
        $seen = [];
        $first = $events[0];
        $singleCallsite = true;
        foreach ($events as $ev) {
            if ($ev->caller !== $first->caller || $ev->file !== $first->file || $ev->line !== $first->line) {
                $singleCallsite = false;
            }
            $totalNs += $ev->ns;
            if ($ev->ns > $longestNs) {
                $longestNs = $ev->ns;
            }
            $norm = self::normalize($ev->url);
            if (!isset($seen[$norm])) {
                $seen[$norm] = true;
                $endpoints[] = $norm;
            }
        }

        if ($totalNs <= $longestNs) {
            return null;
        }

        $last = $events[\count($events) - 1];

        return new HttpChain(
            count: \count($events),
            startNs: (int) $first->startNs,
            endNs: (int) $last->startNs + $last->ns,
            totalNs: $totalNs,
            longestNs: $longestNs,
            endpoints: $endpoints,
            caller: $first->caller,
            file: $first->file,
            line: $first->line,
            singleCallsite: $singleCallsite,
        );
    }
}
