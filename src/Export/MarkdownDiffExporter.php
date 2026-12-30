<?php

declare(strict_types=1);

namespace ZendTop\Export;

use ZendTop\Format;
use ZendTop\Profile\ProfileDiff;

final class MarkdownDiffExporter
{
    public static function export(ProfileDiff $diff, int $topFunctions = 12): string
    {
        $b = $diff->before;
        $a = $diff->after;

        $lines = [];
        $lines[] = '### zendtop Performance Diff';
        $lines[] = '';
        $lines[] = sprintf(
            'Compared %s vs %s on PHP %s (**%.2fx** wall speedup).',
            self::inlineCode($b->displayScript()),
            self::inlineCode($a->displayScript()),
            Format::sanitizeText($a->phpVersion),
            $diff->wallSpeedup(),
        );
        $lines[] = '';
        if (null !== $diff->tracingNote) {
            $lines[] = $diff->tracingNote;
            $lines[] = '';
        }
        $beforeDropped = $b->sqlDropped + $b->httpDropped + $b->redisDropped + $b->nodesDropped;
        $afterDropped = $a->sqlDropped + $a->httpDropped + $a->redisDropped + $a->nodesDropped;
        if ($beforeDropped || $afterDropped) {
            $lines[] = "Partial capture. Dropped events before and after were {$beforeDropped} and {$afterDropped}.";
            $lines[] = '';
        }
        $lines[] = '| Metric | Before | After | Delta |';
        $lines[] = '| :--- | ---: | ---: | ---: |';
        $lines[] = sprintf('| Wall Time | %s | %s | **%s** |', Format::ns($b->wallNs), Format::ns($a->wallNs), Format::deltaPct($b->wallNs, $a->wallNs));
        $beforeExec = $b->execNs();
        $afterExec = $a->execNs();
        if (null !== $beforeExec && null !== $afterExec) {
            $lines[] = sprintf('| Exec Time | %s | %s | **%s** |', Format::ns($beforeExec), Format::ns($afterExec), Format::deltaPct($beforeExec, $afterExec));
        }
        if ($b->compileCount > 0 || $a->compileCount > 0) {
            $lines[] = sprintf('| Compiled Files | %s | %s | %s |',
                $b->compileTracked ? sprintf('%d (%s)', $b->compileCount, Format::ns($b->compileNs)) : 'n/a',
                $a->compileTracked ? sprintf('%d (%s)', $a->compileCount, Format::ns($a->compileNs)) : 'n/a',
                $b->compileTracked && $a->compileTracked ? '**'.Format::deltaPct($b->compileNs, $a->compileNs).'**' : 'n/a',
            );
        }
        if ($b->cpuNs > 0 || $a->cpuNs > 0) {
            $lines[] = sprintf('| CPU Time | %s | %s | **%s** |', Format::ns($b->cpuNs), Format::ns($a->cpuNs), Format::deltaPct($b->cpuNs, $a->cpuNs));
        }
        $lines[] = sprintf('| Peak Memory | %s | %s | **%s** |', Format::bytes($b->peakMemBytes), Format::bytes($a->peakMemBytes), Format::deltaPct($b->peakMemBytes, $a->peakMemBytes));
        $ioUntraced = $b->hasUntracedProcesses() || $a->hasUntracedProcesses();
        $callDelta = null === $diff->tracingNote ? '**'.Format::deltaPct($b->totalCalls, $a->totalCalls).'**' : 'n/a';
        $lines[] = sprintf('| Function Calls | %s | %s | %s |', Format::count($b->totalCalls), Format::count($a->totalCalls), $callDelta);
        $lines[] = sprintf('| SQL Queries | %s | %s | %s |', Format::count($b->totalSql), Format::count($a->totalSql), $ioUntraced ? 'n/a' : '**'.Format::deltaPct($b->totalSql, $a->totalSql).'**');
        $lines[] = sprintf('| SQL Time | %s | %s | %s |', Format::ns($b->totalSqlNs), Format::ns($a->totalSqlNs), $ioUntraced ? 'n/a' : '**'.Format::deltaPct($b->totalSqlNs, $a->totalSqlNs).'**');
        $lines[] = sprintf('| N+1 Patterns | %d | %d | %s |', $b->nPlusOneCount(), $a->nPlusOneCount(), $ioUntraced ? 'n/a' : sprintf('**%+d**', $a->nPlusOneCount() - $b->nPlusOneCount()));
        if ($b->sqlPlanIssueCount() > 0 || $a->sqlPlanIssueCount() > 0) {
            $lines[] = sprintf('| SQL Plan Issues | %d | %d | %s |', $b->sqlPlanIssueCount(), $a->sqlPlanIssueCount(), $ioUntraced ? 'n/a' : sprintf('**%+d**', $a->sqlPlanIssueCount() - $b->sqlPlanIssueCount()));
        }
        if ($b->totalHttp > 0 || $a->totalHttp > 0) {
            $lines[] = sprintf('| HTTP Calls | %d (%s) | %d (%s) | %s |', $b->totalHttp, Format::ns($b->httpWallNs()), $a->totalHttp, Format::ns($a->httpWallNs()), $ioUntraced ? 'n/a' : '**'.Format::deltaPct($b->httpWallNs(), $a->httpWallNs()).'**');
        }
        if ($b->totalRedis > 0 || $a->totalRedis > 0) {
            $lines[] = sprintf('| Redis Calls | %d (%s) | %d (%s) | %s |', $b->totalRedis, Format::ns($b->totalRedisNs), $a->totalRedis, Format::ns($a->totalRedisNs), $ioUntraced ? 'n/a' : '**'.Format::deltaPct($b->totalRedisNs, $a->totalRedisNs).'**');
        }
        if ($b->gcRuns > 0 || $a->gcRuns > 0) {
            $lines[] = sprintf('| GC Pauses | %d (%s) | %d (%s) | **%s** |', $b->gcRuns, Format::ns($b->gcNs), $a->gcRuns, Format::ns($a->gcNs), Format::deltaPct($b->gcNs, $a->gcNs));
        }
        $lines[] = '';
        if ([] !== $diff->workChanges) {
            $lines[] = '#### Observed calls';
            $lines[] = '';
            foreach (\array_slice($diff->workChanges, 0, 12) as $change) {
                $lines[] = sprintf('- %s %s -> %s', self::inlineCode($change['label']), Format::count($change['before']), Format::count($change['after']));
            }
            if (\count($diff->workChanges) > 12) {
                $lines[] = sprintf('- %d more changes', \count($diff->workChanges) - 12);
            }
            $lines[] = '';
        }
        $lines[] = '#### Top Function Self-Time Deltas';
        $lines[] = '';
        $lines[] = '| Function | Calls (Before -> After) | Self Time (Before -> After) | Delta |';
        $lines[] = '| :--- | ---: | ---: | ---: |';

        foreach (\array_slice($diff->functions, 0, $topFunctions) as $fn) {
            if (0 === $fn->beforeSelfNs && 0 === $fn->afterSelfNs) {
                continue;
            }
            $lines[] = sprintf(
                '| %s | %s -> %s | %s -> %s | %s |',
                self::inlineCode(Format::cleanFuncName($fn->name), true),
                Format::count($fn->beforeCalls),
                Format::count($fn->afterCalls),
                Format::ns($fn->beforeSelfNs),
                Format::ns($fn->afterSelfNs),
                Format::ns($fn->selfDeltaNs()),
            );
        }

        return implode("\n", $lines)."\n";
    }

    public static function inlineCode(string $value, bool $escapePipe = false): string
    {
        $clean = str_replace('`', "'", Format::sanitizeText($value));
        if ($escapePipe) {
            $clean = str_replace('|', '\\|', $clean);
        }

        return '`'.$clean.'`';
    }
}
