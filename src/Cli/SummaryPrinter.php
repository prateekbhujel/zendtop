<?php

declare(strict_types=1);

namespace ZendTop\Cli;

use ZendTop\Format;
use ZendTop\Profile\Diagnostic;
use ZendTop\Profile\HttpGroup;
use ZendTop\Profile\Profile;
use ZendTop\Profile\RedisGroup;
use ZendTop\Profile\SqlGroup;

/**
 * Formats compact, agent-friendly plain-text summaries for captured profiles.
 */
class SummaryPrinter
{
    public static function print(Profile $p, ?string $savedPath = null, bool $appOnly = false): void
    {
        fwrite(\STDOUT, sprintf(
            "zendtop summary - %s (PHP %s)\n",
            $p->displayScript(),
            $p->phpVersion,
        ));
        $parts = [
            'Wall: '.Format::ns($p->wallNs),
        ];
        if ($p->cpuNs > 0) {
            $parts[] = 'CPU: '.Format::ns($p->cpuNs);
        }
        $parts[] = 'Peak RAM: '.Format::bytes($p->peakMemBytes).('sampled' === $p->peakMemMode ? ' (sampled)' : '');
        if (!$p->sampleOnly) {
            $parts[] = 'Calls: '.Format::count($p->totalCalls);
        }
        if ($p->totalSql > 0) {
            $parts[] = sprintf('SQL: %d (%s)', $p->totalSql, Format::ns($p->totalSqlNs));
        }
        if ($p->nPlusOneCount() > 0) {
            $parts[] = 'N+1: '.$p->nPlusOneCount();
        }
        if ($p->sqlPlanIssueCount() > 0) {
            $parts[] = 'SQL plans: '.$p->sqlPlanIssueCount();
        }
        if ($p->totalHttp > 0) {
            $parts[] = sprintf('HTTP: %d (%s)', $p->totalHttp, Format::ns($p->httpWallNs()));
        }
        if ($p->totalRedis > 0) {
            $parts[] = sprintf('Redis: %d (%s)', $p->totalRedis, Format::ns($p->totalRedisNs));
        }
        $txHttp = $p->transactionHttpEvents();
        if ([] !== $txHttp) {
            $parts[] = sprintf('TX HTTP: %d (%s)', \count($txHttp), Format::ns($p->transactionHttpWallNs()));
        }
        if ($p->sessionNs >= 10_000_000) {
            $parts[] = 'Session: '.Format::ns($p->sessionNs);
        }
        if ($p->gcRuns > 0) {
            $parts[] = sprintf('GC: %d (%s, %s collected)', $p->gcRuns, Format::ns($p->gcNs), Format::count($p->gcCollected));
        }
        if ($p->compileCount > 0) {
            $parts[] = sprintf('Compile: %d (%s)', $p->compileCount, Format::ns($p->compileNs));
        }
        if ($p->sampleIntervalMs > 0) {
            $parts[] = sprintf(
                '%s: %dms (%s samples)',
                $p->sampleOnly ? 'Sample-only' : 'Line sampling',
                $p->sampleIntervalMs,
                Format::count($p->sampleCount),
            );
        }
        if ('' !== $p->app) {
            $parts[] = 'App: '.$p->app;
        }
        if ($p->processes > 1) {
            $parts[] = 'Procs: '.$p->processes;
        }
        fwrite(\STDOUT, '  '.implode(' | ', $parts)."\n");
        if ($p->partialSampleOnly) {
            fwrite(\STDOUT, "  Partial capture. At least one process ran in sample-only mode (SQL, HTTP, Redis, and call counts are incomplete).\n");
        }
        if ($p->sqlDropped || $p->httpDropped || $p->redisDropped || $p->nodesDropped) {
            $suffix = $p->nodesDropped ? " and {$p->nodesDropped} call nodes" : '';
            if ($p->redisDropped > 0) {
                fwrite(\STDOUT, "  Partial capture. Dropped {$p->sqlDropped} SQL, {$p->httpDropped} HTTP, and {$p->redisDropped} Redis events{$suffix}.\n");
            } else {
                fwrite(\STDOUT, "  Partial capture. Dropped {$p->sqlDropped} SQL and {$p->httpDropped} HTTP events{$suffix}.\n");
            }
        }

        if (!$p->sampleOnly) {
            $internalsNote = match ($p->internalsMode) {
                'all' => 'all',
                'custom' => 'default + '.implode(', ', $p->extraInternals).' (untracked roll into caller)',
                default => 'default (untracked roll into caller self time)',
            };
            fwrite(\STDOUT, "  Internals: {$internalsNote}\n");
        }

        $shownSql = 0;
        $overflowSql = 0;
        foreach ($p->sqlGroups() as $g) {
            $dtorNote = $p->sqlGroupDtorSummary($g);
            $hasPlan = $g->hasActionablePlan();
            if (SqlGroup::SEVERITY_OK === $g->severity && null === $dtorNote && !$hasPlan) {
                continue;
            }
            if ($shownSql >= 5) {
                $overflowSql++;
                continue;
            }
            $shownSql++;
            $planBadge = str_pad($g->plan?->primaryBadge() ?? 'PLAN', 4);
            $tag = match ($g->severity) {
                SqlGroup::SEVERITY_N_PLUS_ONE => $g->identicalRaw ? '[DUP!]' : '[N+1 ]',
                SqlGroup::SEVERITY_SLOW => '[SLOW]',
                SqlGroup::SEVERITY_DUP => '[DUP ]',
                SqlGroup::SEVERITY_PLAN => "[{$planBadge}]",
                default => '[SQL ]',
            };
            $sqlLabel = ($g->async ? 'async ' : '').$g->normalizedSql;
            if ('' !== $g->driver) {
                $sqlLabel = '['.$g->driver.'] '.$sqlLabel;
            }
            fwrite(\STDOUT, sprintf(
                "  %s %4dx %8s  %-24s  %s\n",
                $tag,
                $g->count,
                Format::ns($g->totalNs),
                Format::truncateLocation($g->tableLocation(), 24),
                Format::truncate($sqlLabel, 72),
            ));
            if ($hasPlan && null !== $g->plan) {
                fwrite(\STDOUT, "         └─ Plan: {$g->plan->headline()}\n");
            }
            if (null !== $dtorNote) {
                fwrite(\STDOUT, "         └─ {$dtorNote}\n");
            }
        }
        if ($overflowSql > 0) {
            fwrite(\STDOUT, sprintf(
                "  ... and %d more SQL %s (run zendtop view --tab=sql or zendtop check)\n",
                $overflowSql,
                1 === $overflowSql ? 'finding' : 'findings',
            ));
        }

        $shownHttp = 0;
        $overflowHttp = 0;
        foreach ($p->httpGroups() as $hg) {
            if (HttpGroup::SEVERITY_OK === $hg->severity) {
                continue;
            }
            if ($shownHttp >= 3) {
                $overflowHttp++;
                continue;
            }
            $shownHttp++;
            $tag = HttpGroup::SEVERITY_N_PLUS_ONE === $hg->severity ? '[LOOP]' : '[SLOW]';
            fwrite(\STDOUT, sprintf(
                "  %s %4dx %8s  %-24s  %s\n",
                $tag,
                $hg->count,
                Format::ns($hg->wallNs()),
                Format::truncateLocation($hg->tableLocation(), 24),
                Format::truncate($hg->normalizedUrl, 72),
            ));
        }
        if ($overflowHttp > 0) {
            fwrite(\STDOUT, sprintf(
                "  ... and %d more HTTP %s (run zendtop view --tab=sql or zendtop check)\n",
                $overflowHttp,
                1 === $overflowHttp ? 'finding' : 'findings',
            ));
        }
        foreach (\array_slice($p->httpChains(), 0, 2) as $chain) {
            if ($chain->saveableNs() < 2_000_000) {
                continue;
            }
            fwrite(\STDOUT, sprintf(
                "  [SEQ ] %4dx %8s  %-24s  longest %s\n",
                $chain->count,
                Format::ns($chain->totalNs),
                Format::truncateLocation($chain->tableLocation(), 24),
                Format::ns($chain->longestNs),
            ));
        }

        $shownRedis = 0;
        $overflowRedis = 0;
        foreach ($p->redisGroups() as $rg) {
            $dtorNote = $p->redisGroupDtorSummary($rg);
            if (RedisGroup::SEVERITY_OK === $rg->severity && 'direct' === $rg->mode && null === $dtorNote) {
                continue;
            }
            if ($shownRedis >= 4) {
                $overflowRedis++;
                continue;
            }
            $shownRedis++;
            $tag = match (true) {
                RedisGroup::SEVERITY_LOOP === $rg->severity => '[LOOP]',
                RedisGroup::SEVERITY_FAIL === $rg->severity => '[FAIL]',
                RedisGroup::SEVERITY_SLOW === $rg->severity => '[SLOW]',
                'pipeline' === $rg->mode => '[PIPE]',
                'multi' === $rg->mode => '[MLTI]',
                default => '[RDS ]',
            };
            fwrite(\STDOUT, sprintf(
                "  %s %4dx %8s  %-24s  %s\n",
                $tag,
                $rg->count,
                Format::ns($rg->totalNs),
                Format::truncateLocation($rg->tableLocation(), 24),
                Format::truncate($rg->summaryLabel(), 72),
            ));
            if (null !== $dtorNote) {
                fwrite(\STDOUT, "         └─ {$dtorNote}\n");
            }
        }
        if ($overflowRedis > 0) {
            fwrite(\STDOUT, sprintf(
                "  ... and %d more Redis %s (run zendtop view --tab=sql)\n",
                $overflowRedis,
                1 === $overflowRedis ? 'finding' : 'findings',
            ));
        }

        foreach ($p->diagnostics() as $diag) {
            if (Diagnostic::KIND_RETENTION === $diag->kind) {
                fwrite(\STDOUT, sprintf(
                    "  [RET ] %8s  %-24s  %s\n",
                    Format::signedBytes($p->workerRetainedBytes ?? 0),
                    Format::truncate($diag->title, 24),
                    $diag->summary,
                ));
                break;
            }
        }
        foreach ($p->diagnostics() as $diag) {
            if (Diagnostic::KIND_TX_HTTP === $diag->kind) {
                fwrite(\STDOUT, sprintf(
                    "  [TX  ] %8s  %-24s  %s\n",
                    $diag->impact,
                    Format::truncateLocation($diag->shortLocation(), 24),
                    $diag->summary,
                ));
                break;
            }
        }
        foreach ($p->diagnostics() as $diag) {
            if (Diagnostic::KIND_SESSION === $diag->kind) {
                fwrite(\STDOUT, sprintf(
                    "  [SESS] %8s  %-24s  %s\n",
                    $p->sessionMaxNs > 0 ? 'max '.Format::ns($p->sessionMaxNs) : 'total '.Format::ns($p->sessionNs),
                    Format::truncateLocation($diag->shortLocation(), 24),
                    $diag->advice,
                ));
                break;
            }
        }

        $sortedFuncs = $p->sortedFuncs('self_ns');
        $hotFuncs = self::selectHotFunctions($p, $sortedFuncs, 3, $appOnly);
        $totalTime = $p->totalMetric('time');
        $hasVendorHot = false;
        $shownIds = [];
        foreach ($hotFuncs as $f) {
            $shownIds[$f->id] = true;
            if ($f->isVendorOrCore() || $f->isFrameworkCache()) {
                $hasVendorHot = true;
            }
            self::writeHotLine($p, $f, $totalTime, '[HOT ]');
        }

        // When vendor/framework frames crowd [HOT ], surface top userland app hotspots separately.
        if (!$appOnly && $hasVendorHot) {
            $appFuncs = self::selectHotFunctions($p, $sortedFuncs, 3, true, $shownIds);
            foreach ($appFuncs as $f) {
                self::writeHotLine($p, $f, $totalTime, '[APP ]');
            }
        }

        if ($p->sampleIntervalMs > 0 && 0 === $p->sampleCount) {
            fwrite(\STDOUT, sprintf(
                "  Note: request finished in %s, shorter than the %dms sample interval (try --sample-ms=1 or run without --sample-only).\n",
                Format::ns($p->wallNs),
                $p->sampleIntervalMs,
            ));
        }

        if ([] !== $p->lineSamples) {
            $lineTotalNs = max(1, array_sum(array_column($p->lineSamples, 'ns')));
            foreach (\array_slice($p->lineSamples, 0, 5) as $ls) {
                $loc = basename(str_replace('\\', '/', $ls['file'])).($ls['line'] > 0 ? ':'.$ls['line'] : '');
                fwrite(\STDOUT, sprintf(
                    "  [LINE] %5s %8s  %-24s  %s (%d %s)\n",
                    Format::pct($ls['ns'], $lineTotalNs),
                    Format::ns($ls['ns']),
                    Format::truncateLocation($loc, 24),
                    Format::shortName($ls['func'], 40),
                    $ls['samples'],
                    1 === $ls['samples'] ? 'sample' : 'samples',
                ));
            }
        }

        if (null !== $savedPath && '' !== $savedPath) {
            fwrite(\STDOUT, "  Profile: {$savedPath}\n");
        }
    }

    /**
     * @param list<\ZendTop\Profile\FunctionStat> $sortedFuncs
     * @param array<int, true>                    $excludeIds
     * @return list<\ZendTop\Profile\FunctionStat>
     */
    private static function selectHotFunctions(Profile $p, array $sortedFuncs, int $limit, bool $appOnly, array $excludeIds = []): array
    {
        $result = [];
        foreach ($sortedFuncs as $f) {
            if ($f->selfNs <= 0 || isset($excludeIds[$f->id])) {
                continue;
            }
            if ($f->isEngineSynthetic()) {
                continue;
            }
            if ($appOnly) {
                if ($f->internal || '' === $f->file || $f->isVendorOrCore() || $f->isFrameworkCache()) {
                    continue;
                }
            } elseif (!$p->sampleOnly && $f->internal && (
                str_starts_with($f->name, 'PDO')
                || str_starts_with($f->name, 'mysqli')
                || str_starts_with($f->name, 'SQLite3')
                || str_starts_with($f->name, 'pg_')
                || str_starts_with($f->name, 'curl_')
                || str_starts_with($f->name, 'Redis::')
                || str_starts_with($f->name, 'RedisCluster::')
            )) {
                continue;
            }
            $result[] = $f;
            if (\count($result) >= $limit) {
                break;
            }
        }
        if ([] === $result && !$appOnly) {
            foreach (\array_slice($sortedFuncs, 0, $limit) as $f) {
                if ($f->selfNs > 0 && !isset($excludeIds[$f->id])) {
                    $result[] = $f;
                }
            }
        }

        return $result;
    }

    private static function writeHotLine(Profile $p, \ZendTop\Profile\FunctionStat $f, int $totalTime, string $tag): void
    {
        if ($p->sampleOnly) {
            fwrite(\STDOUT, sprintf(
                "  %s %5s %8s  %-24s  %s (%s %s, %s incl)\n",
                $tag,
                Format::pct($f->selfNs, $totalTime),
                Format::ns($f->selfNs),
                Format::truncateLocation($f->shortLocation(), 24),
                Format::shortName($f->name, 40),
                Format::count($f->calls),
                1 === $f->calls ? 'sample' : 'samples',
                Format::ns($f->inclNs),
            ));
        } else {
            fwrite(\STDOUT, sprintf(
                "  %s %5s %8s  %-24s  %s (%sx, %s incl, %s)\n",
                $tag,
                Format::pct($f->selfNs, $totalTime),
                Format::ns($f->selfNs),
                Format::truncateLocation($f->shortLocation(), 24),
                Format::shortName($f->name, 40),
                Format::count($f->calls),
                Format::ns($f->inclNs),
                Format::bytes($f->inclAlloc),
            ));
        }
    }

}
