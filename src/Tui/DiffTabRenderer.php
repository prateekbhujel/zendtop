<?php

declare(strict_types=1);

namespace ZendTop\Tui;

use ZendTop\Format;

/**
 * Renders the before/after comparison tab in the terminal dashboard.
 */
class DiffTabRenderer
{
    /** @return list<string> */
    public static function render(AppState $state, int $cols, int $height): array
    {
        $diff = $state->diff;
        if (null === $diff) {
            return [
                Ansi::style(Theme::MUTED, Theme::BG).'Run `zendtop diff before.ztp after.ztp` to compare.',
            ];
        }

        $b = $diff->before;
        $a = $diff->after;
        $speedup = $diff->wallSpeedup();
        $faster = $a->wallNs < $b->wallNs;
        $bN1 = $b->nPlusOneCount() + $b->httpNPlusOneCount() + $b->redisLoopCount();
        $aN1 = $a->nPlusOneCount() + $a->httpNPlusOneCount() + $a->redisLoopCount();

        $wallColor = $a->wallNs === $b->wallNs ? Theme::TEXT : ($faster ? Theme::GREEN : Theme::RED);
        $speedStr = match (true) {
            $a->wallNs === $b->wallNs => 'unchanged',
            $b->wallNs <= 0 => 'new',
            $a->wallNs <= 0 => '-100.0%',
            default => sprintf('%.2fx %s (%s)', $faster ? $speedup : 1.0 / $speedup, $faster ? 'faster' : 'slower', Format::deltaPct($b->wallNs, $a->wallNs)),
        };
        $stripItems = [
            Ansi::style(Theme::MUTED, Theme::BG).'wall '.Ansi::style($wallColor, Theme::BG, true).Format::ns($b->wallNs).' → '.Format::ns($a->wallNs).' '.$speedStr,
            Ansi::style(Theme::MUTED, Theme::BG).'loops '.Ansi::style($aN1 <= $bN1 ? Theme::GREEN : Theme::RED, Theme::BG, true)."{$bN1} → {$aN1}",
            Ansi::style(Theme::MUTED, Theme::BG).'sql '.Ansi::style($a->totalSql <= $b->totalSql ? Theme::GREEN : Theme::RED, Theme::BG, true).DashboardRenderer::compactCount($b->totalSql).' → '.DashboardRenderer::compactCount($a->totalSql),
            Ansi::style(Theme::MUTED, Theme::BG).'peak '.Ansi::style($a->peakMemBytes <= $b->peakMemBytes ? Theme::GREEN : Theme::RED, Theme::BG).DashboardRenderer::compactBytes($b->peakMemBytes).' → '.DashboardRenderer::compactBytes($a->peakMemBytes),
        ];

        $sep = Ansi::style(Theme::BORDER, Theme::BG).' · ';
        $strip = '';
        $used = 0;
        foreach ($stripItems as $idx => $item) {
            $len = Ansi::visibleLen($item) + ($idx > 0 ? 3 : 0);
            if ($used + $len > $cols) {
                break;
            }
            $strip .= ($idx > 0 ? $sep : '').$item;
            $used += $len;
        }

        $lines = [Ansi::fitAnsi($strip, $cols, Theme::BG)];
        if ($b->compileTracked || $a->compileTracked) {
            $beforeExec = $b->execNs();
            $afterExec = $a->execNs();
            $timing = Ansi::style(Theme::MUTED).'Exec '.Ansi::style(Theme::TEXT_BRIGHT)
                .(null === $beforeExec ? 'n/a' : Format::ns($beforeExec)).' → '.(null === $afterExec ? 'n/a' : Format::ns($afterExec))
                .$sep.Ansi::style(Theme::MUTED).'Compile '.Ansi::style(Theme::TEXT)
                .($b->compileTracked ? Format::ns($b->compileNs) : 'n/a').' → '.($a->compileTracked ? Format::ns($a->compileNs) : 'n/a');
            $lines[] = Ansi::fitAnsi($timing, $cols);
        } elseif (null === $diff->tracingNote) {
            $lines[] = UiBox::rule($cols);
        }
        if (null !== $diff->tracingNote) {
            $lines[] = Ansi::fitAnsi(Ansi::style(Theme::AMBER, Theme::BG).$diff->tracingNote, $cols, Theme::BG);
        }

        // Compact comparison bars
        $lines[] = UiBox::sectionHeader(
            sprintf('Before vs After · %s → %s', $b->displayScript(), $a->displayScript()),
            $cols,
            null,
            Theme::TEXT_BRIGHT,
        );

        $barW = min(34, max(10, intdiv($cols - 48, 2)));
        $metrics = [
            ['Wall Time', $b->wallNs, $a->wallNs, Format::ns($b->wallNs), Format::ns($a->wallNs)],
            ['Peak Memory', $b->peakMemBytes, $a->peakMemBytes, Format::bytes($b->peakMemBytes), Format::bytes($a->peakMemBytes)],
            ['Calls', $b->totalCalls, $a->totalCalls, Format::count($b->totalCalls), Format::count($a->totalCalls)],
        ];
        if ($b->totalSql > 0 || $a->totalSql > 0) {
            $metrics[] = ['SQL Queries', $b->totalSql, $a->totalSql, Format::count($b->totalSql), Format::count($a->totalSql)];
            $metrics[] = ['SQL Time', $b->totalSqlNs, $a->totalSqlNs, Format::ns($b->totalSqlNs), Format::ns($a->totalSqlNs)];
        }
        if ($b->gcRuns > 0 || $a->gcRuns > 0) {
            $metrics[] = ['GC Runs', $b->gcRuns, $a->gcRuns, Format::count($b->gcRuns), Format::count($a->gcRuns)];
            $metrics[] = ['GC Time', $b->gcNs, $a->gcNs, Format::ns($b->gcNs), Format::ns($a->gcNs)];
        }
        if ($b->totalHttp > 0 || $a->totalHttp > 0) {
            $metrics[] = ['HTTP Calls', $b->totalHttp, $a->totalHttp, Format::count($b->totalHttp), Format::count($a->totalHttp)];
            $metrics[] = ['HTTP Time', $b->httpWallNs(), $a->httpWallNs(), Format::ns($b->httpWallNs()), Format::ns($a->httpWallNs())];
        }
        if ($b->totalRedis > 0 || $a->totalRedis > 0) {
            $metrics[] = ['Redis Calls', $b->totalRedis, $a->totalRedis, Format::count($b->totalRedis), Format::count($a->totalRedis)];
            $metrics[] = ['Redis Time', $b->totalRedisNs, $a->totalRedisNs, Format::ns($b->totalRedisNs), Format::ns($a->totalRedisNs)];
        }

        foreach ($metrics as [$label, $bv, $av, $bStr, $aStr]) {
            $maxV = max(1, $bv, $av);
            $comparable = 'Calls' !== $label || null === $diff->tracingNote;
            $color = $comparable ? ($av <= $bv ? Theme::GREEN : Theme::RED) : Theme::MUTED;
            $delta = $comparable ? Format::deltaPct($bv, $av) : 'n/a';

            $lines[] = Ansi::style(Theme::MUTED, Theme::BG).Ansi::pad($label, 13)
                .Ansi::style(Theme::TEXT, Theme::BG).sprintf('%9s ', $bStr)
                .Ansi::slimBar($bv / $maxV, $barW, Theme::SUBTLE, Theme::BG).'  '
                .Ansi::style(Theme::TEXT_BRIGHT, Theme::BG).sprintf('%9s ', $aStr)
                .Ansi::slimBar($av / $maxV, $barW, $color, Theme::BG).' '
                .Ansi::style($color, Theme::BG, true).sprintf('%8s', $delta);
        }

        $lines[] = UiBox::rule($cols);

        $query = strtolower($state->searchQuery);
        $changes = $diff->workChanges;
        if ('' !== $query) {
            $changes = array_values(array_filter($changes, static fn (array $change): bool => str_contains(strtolower($change['label']), $query)));
        }
        $visible = min(3, \count($changes), max(0, $height - \count($lines) - 4));
        for ($i = 0; $i < $visible; $i++) {
            $change = $changes[$i];
            $more = $i === $visible - 1 && \count($changes) > $visible ? '  +'.(\count($changes) - $visible).' more' : '';
            $calls = Format::count($change['before']).' → '.Format::count($change['after']);
            $labelW = min(36, $cols - 15 - Format::strLen($calls.$more));
            $lines[] = Ansi::style(Theme::MUTED, Theme::BG).Ansi::pad(0 === $i ? 'Changed calls' : '', 15)
                .Ansi::style(Theme::TEXT_BRIGHT, Theme::BG).Ansi::pad(Format::truncate($change['label'], $labelW - 1), $labelW)
                .Ansi::style(Theme::BRAND, Theme::BG, true).$calls
                .Ansi::style(Theme::MUTED, Theme::BG).$more;
        }

        // Function deltas table
        $tableH = max(4, $height - \count($lines));
        $listH = max(2, $tableH - 2);

        $fns = $diff->functions;
        if ('' !== $query) {
            $fns = array_values(array_filter(
                $fns,
                static fn ($fn): bool => str_contains(strtolower($fn->name), $query),
            ));
        }

        $count = \count($fns);
        $state->diffCursor = $count > 0 ? max(0, min($state->diffCursor, $count - 1)) : 0;
        $state->diffScroll = max(0, min($state->diffScroll, max(0, $count - $listH)));
        if ($state->diffCursor < $state->diffScroll) {
            $state->diffScroll = $state->diffCursor;
        } elseif ($state->diffCursor >= $state->diffScroll + $listH) {
            $state->diffScroll = $state->diffCursor - $listH + 1;
        }

        $lines[] = UiBox::sectionHeader(
            'Function Deltas (by |Self Δ|)',
            $cols,
            sprintf('%d functions', $count),
            Theme::TEXT_BRIGHT,
        );

        $compactDiff = $cols < 92;
        $callsW = 13;
        $befW = $compactDiff ? 8 : 10;
        $aftW = $compactDiff ? 8 : 10;
        $selfW = $compactDiff ? 9 : 11;
        $allocW = $compactDiff ? 8 : 11;
        $nameW = max(14, $cols - 2 - $callsW - $befW - $aftW - $selfW - $allocW - 5);

        $lines[] = Ansi::style(Theme::SUBTLE, Theme::BG, true)
            .'  '.Ansi::pad('Function', $nameW)
            .' '.sprintf('%'.$callsW.'s', 'Calls')
            .' '.sprintf('%'.$befW.'s', 'Before')
            .' '.sprintf('%'.$aftW.'s', 'After')
            .' '.Ansi::padLeft('Self Δ', $selfW)
            .' '.Ansi::padLeft('Alloc Δ', $allocW);

        for ($i = 0; $i < $listH; $i++) {
            $idx = $state->diffScroll + $i;
            if (!isset($fns[$idx])) {
                $lines[] = '';
                continue;
            }
            $fn = $fns[$idx];
            $sel = ($idx === $state->diffCursor);
            $rowBg = $sel ? Theme::SELECT_BG : Theme::BG;
            $gutter = $sel ? Ansi::style(Theme::CRIMSON, $rowBg, true).'▌' : Ansi::bgRgb($rowBg).' ';

            $dNs = $fn->selfDeltaNs();
            $dAlloc = $fn->allocDelta();
            $deltaColor = $dNs < -5_000 ? Theme::GREEN : ($dNs > 5_000 ? Theme::RED : ($sel ? Theme::TEXT : Theme::MUTED));
            $allocColor = $dAlloc < -1024 ? Theme::GREEN : ($dAlloc > 1024 ? Theme::RED : ($sel ? Theme::TEXT : Theme::MUTED));
            $callsStr = DashboardRenderer::compactCount($fn->beforeCalls).'→'.DashboardRenderer::compactCount($fn->afterCalls);
            $allocStr = $compactDiff
                ? DashboardRenderer::compactSignedBytes($dAlloc)
                : Format::signedBytes($dAlloc);

            $lines[] = $gutter.' '
                .Ansi::style($sel ? Theme::TEXT_BRIGHT : Theme::TEXT, $rowBg, $sel).Ansi::pad(Format::shortName($fn->name, $nameW), $nameW)
                .' '.Ansi::style($sel ? Theme::TEXT : Theme::SUBTLE, $rowBg).Ansi::padLeft($callsStr, $callsW)
                .' '.Ansi::style($sel ? Theme::TEXT : Theme::MUTED, $rowBg).sprintf('%'.$befW.'s', Format::ns($fn->beforeSelfNs))
                .' '.Ansi::style($sel ? Theme::TEXT_BRIGHT : Theme::TEXT, $rowBg).sprintf('%'.$aftW.'s', Format::ns($fn->afterSelfNs))
                .' '.Ansi::style($deltaColor, $rowBg, $sel || abs($dNs) >= 500_000).sprintf('%'.$selfW.'s', ($dNs > 0 ? '+' : '').Format::ns($dNs))
                .' '.Ansi::style($allocColor, $rowBg).sprintf('%'.$allocW.'s', $allocStr);
        }

        return $lines;
    }
}
