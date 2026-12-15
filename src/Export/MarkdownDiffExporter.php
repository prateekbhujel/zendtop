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
            'Compared `%s` vs `%s` on PHP %s (**%.2fx** wall speedup).',
            $b->displayScript(),
            $a->displayScript(),
            $a->phpVersion,
            $diff->wallSpeedup(),
        );
        $lines[] = '';
        $lines[] = '| Metric | Before | After | Delta |';
        $lines[] = '| :--- | ---: | ---: | ---: |';
        $lines[] = sprintf('| Wall Time | %s | %s | **%s** |', Format::ns($b->wallNs), Format::ns($a->wallNs), Format::deltaPct($b->wallNs, $a->wallNs));
        $lines[] = sprintf('| Peak Memory | %s | %s | **%s** |', Format::bytes($b->peakMemBytes), Format::bytes($a->peakMemBytes), Format::deltaPct($b->peakMemBytes, $a->peakMemBytes));
        $lines[] = sprintf('| Function Calls | %s | %s | **%s** |', Format::count($b->totalCalls), Format::count($a->totalCalls), Format::deltaPct($b->totalCalls, $a->totalCalls));
        $lines[] = sprintf('| SQL Queries | %s | %s | **%s** |', Format::count($b->totalSql), Format::count($a->totalSql), Format::deltaPct($b->totalSql, $a->totalSql));
        $lines[] = sprintf('| SQL Time | %s | %s | **%s** |', Format::ns($b->totalSqlNs), Format::ns($a->totalSqlNs), Format::deltaPct($b->totalSqlNs, $a->totalSqlNs));
        $lines[] = sprintf('| N+1 Patterns | %d | %d | **%+d** |', $b->nPlusOneCount(), $a->nPlusOneCount(), $a->nPlusOneCount() - $b->nPlusOneCount());
        $lines[] = '';
        $lines[] = '#### Top Function Self-Time Deltas';
        $lines[] = '';
        $lines[] = '| Function | Calls (Before -> After) | Self Time (Before -> After) | Delta |';
        $lines[] = '| :--- | ---: | ---: | ---: |';

        foreach (\array_slice($diff->functions, 0, $topFunctions) as $fn) {
            if (0 === $fn->beforeSelfNs && 0 === $fn->afterSelfNs) {
                continue;
            }
            $lines[] = sprintf(
                '| `%s` | %s -> %s | %s -> %s | %s |',
                str_replace('|', '\\|', $fn->name),
                Format::count($fn->beforeCalls),
                Format::count($fn->afterCalls),
                Format::ns($fn->beforeSelfNs),
                Format::ns($fn->afterSelfNs),
                Format::ns($fn->selfDeltaNs()),
            );
        }

        return implode("\n", $lines)."\n";
    }
}
