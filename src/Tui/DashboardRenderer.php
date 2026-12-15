<?php

declare(strict_types=1);

namespace ZendTop\Tui;

use ZendTop\Format;
use ZendTop\Profile\SqlGroup;

final class DashboardRenderer
{
    public static function renderFrame(AppState $state, int $cols, int $rows): string
    {
        $cols = max(60, $cols);
        $rows = max(18, $rows);

        $out = "\e[H".Ansi::bg(13, 17, 23).Ansi::fg(230, 237, 243);
        $lines = [];

        // Row 1: Top header bar
        $lines[] = self::renderHeader($state, $cols);
        // Row 2: Tab + KPI bar
        $lines[] = self::renderTabBar($state, $cols);
        // Row 3: Thin divider
        $lines[] = Ansi::fgBg(48, 54, 61, 13, 17, 23).str_repeat('─', $cols).Ansi::RESET;

        $bodyHeight = $rows - 5; // 3 header rows + 2 footer rows

        $bodyLines = match ($state->tab) {
            AppState::TAB_HOTSPOTS => self::renderHotspots($state, $cols, $bodyHeight),
            AppState::TAB_SQL => self::renderSql($state, $cols, $bodyHeight),
            AppState::TAB_DIFF => self::renderDiff($state, $cols, $bodyHeight),
            default => self::renderFlamegraph($state, $cols, $bodyHeight),
        };

        for ($i = 0; $i < $bodyHeight; $i++) {
            $lines[] = $bodyLines[$i] ?? self::blankLine($cols);
        }

        // Footer divider + status/keybinds
        $lines[] = Ansi::fgBg(48, 54, 61, 13, 17, 23).str_repeat('─', $cols).Ansi::RESET;
        $lines[] = self::renderFooter($state, $cols);

        foreach ($lines as $idx => $line) {
            $rowNum = $idx + 1;
            $out .= "\e[{$rowNum};1H".$line."\e[K";
        }

        return $out.Ansi::RESET;
    }

    private static function blankLine(int $cols): string
    {
        return Ansi::fgBg(201, 209, 217, 13, 17, 23).str_repeat(' ', $cols).Ansi::RESET;
    }

    private static function renderHeader(AppState $state, int $cols): string
    {
        $p = $state->profile;
        $brandText = ' ◆ zendtop ';
        $scriptText = ' '.$p->displayScript().' ';
        $phpText = 'PHP '.$p->phpVersion.' · '.$state->backendName.' ';

        $kpis = sprintf(
            'Wall %s │ Peak %s │ Calls %s │ SQL %d',
            Format::ns($p->wallNs),
            Format::bytes($p->peakMemBytes),
            Format::count($p->totalCalls),
            $p->totalSql,
        );

        $nPlusOne = $p->nPlusOneCount();
        $alertText = $nPlusOne > 0 ? " N+1:{$nPlusOne} " : '';
        $leftPlainLen = mb_strlen($brandText) + mb_strlen($scriptText) + mb_strlen($phpText);
        $rightPlainLen = mb_strlen($kpis) + 2 + ($nPlusOne > 0 ? mb_strlen($alertText) + 1 : 0);

        if ($leftPlainLen + $rightPlainLen + 1 > $cols) {
            $phpText = 'PHP '.$p->phpVersion.' ';
            $leftPlainLen = mb_strlen($brandText) + mb_strlen($scriptText) + mb_strlen($phpText);
        }

        $gap = max(1, $cols - $leftPlainLen - $rightPlainLen);

        $line = Ansi::BOLD.Ansi::fgBg(13, 17, 23, 255, 146, 51).$brandText.Ansi::RESET
            .Ansi::fgBg(240, 246, 252, 22, 27, 34).$scriptText
            .Ansi::fgBg(139, 148, 158, 22, 27, 34).$phpText
            .Ansi::bg(22, 27, 34).str_repeat(' ', $gap)
            .Ansi::fgBg(121, 192, 255, 22, 27, 34).' '.$kpis.' ';
        if ($nPlusOne > 0) {
            $line .= Ansi::BOLD.Ansi::fgBg(255, 255, 255, 218, 54, 51).$alertText.Ansi::bg(22, 27, 34).' ';
        }

        return $line.Ansi::RESET;
    }

    private static function renderTabBar(AppState $state, int $cols): string
    {
        $nPlusOne = $state->profile->nPlusOneCount();
        $sqlLabel = $nPlusOne > 0 ? "3 SQL & N+1 ({$nPlusOne})" : '3 SQL & N+1';

        $tabs = [
            AppState::TAB_FLAME => '1 Flamegraph',
            AppState::TAB_HOTSPOTS => '2 Hotspots',
            AppState::TAB_SQL => $sqlLabel,
        ];
        if (null !== $state->diff) {
            $tabs[AppState::TAB_DIFF] = '4 Diff';
        }

        $bar = Ansi::bg(13, 17, 23).' ';
        $used = 1;
        foreach ($tabs as $id => $label) {
            $pill = " {$label} ";
            $used += mb_strlen($pill) + 1;
            if ($state->tab === $id) {
                $bar .= Ansi::BOLD.Ansi::fgBg(255, 255, 255, 47, 129, 247).$pill.Ansi::RESET.Ansi::bg(13, 17, 23).' ';
            } else {
                $bar .= Ansi::fgBg(139, 148, 158, 22, 27, 34).$pill.Ansi::RESET.Ansi::bg(13, 17, 23).' ';
            }
        }

        $modeBadge = 'memory' === $state->metricMode ? ' MODE: MEMORY ' : ' MODE: TIME ';
        $modeColor = 'memory' === $state->metricMode
            ? Ansi::BOLD.Ansi::fgBg(255, 255, 255, 137, 87, 229)
            : Ansi::BOLD.Ansi::fgBg(13, 17, 23, 245, 158, 11);

        $searchPill = '' !== $state->searchQuery ? " /{$state->searchQuery} " : '';
        $rightLen = mb_strlen($modeBadge) + 1 + ('' !== $searchPill ? mb_strlen($searchPill) + 1 : 0);
        $gap = max(1, $cols - $used - $rightLen);

        $bar .= str_repeat(' ', $gap);
        if ('' !== $searchPill) {
            $bar .= Ansi::BOLD.Ansi::fgBg(13, 17, 23, 56, 189, 248).$searchPill.Ansi::RESET.Ansi::bg(13, 17, 23).' ';
        }
        $bar .= $modeColor.$modeBadge.Ansi::RESET.Ansi::bg(13, 17, 23).' '.Ansi::RESET;

        return $bar;
    }

    /** @return list<string> */
    private static function renderFlamegraph(AppState $state, int $cols, int $height): array
    {
        $lines = [];
        $innerWidth = max(20, $cols - 2);
        $inspectorRows = 4;
        $chartHeight = max(4, $height - $inspectorRows);

        $roots = $state->activeRoots();
        $rows = FlamegraphLayout::build($roots, $state->metricMode, $innerWidth, $chartHeight);

        $maxDepth = [] === $rows ? 0 : max(array_keys($rows));
        $state->flameDepth = max(0, min($state->flameDepth, $maxDepth));
        $activeRow = $rows[$state->flameDepth] ?? [];
        $state->flameIndex = [] === $activeRow ? 0 : max(0, min($state->flameIndex, \count($activeRow) - 1));
        $selectedSpan = $activeRow[$state->flameIndex] ?? null;

        // Breadcrumb line
        $crumbs = ['root'];
        foreach ($state->zoomStack as $z) {
            $crumbs[] = $z->func->name;
        }
        $crumbText = ' Zoom: '.implode(' › ', $crumbs);
        $lines[] = Ansi::fgBg(139, 148, 158, 13, 17, 23).Ansi::pad(Format::truncate($crumbText, $cols), $cols).Ansi::RESET;

        $query = strtolower($state->searchQuery);

        for ($d = 0; $d < $chartHeight - 1; $d++) {
            $spans = $rows[$d] ?? [];
            $line = Ansi::bg(13, 17, 23).' ';
            $cursor = 0;

            foreach ($spans as $idx => $span) {
                if ($span->x > $cursor) {
                    $line .= Ansi::bg(13, 17, 23).str_repeat(' ', $span->x - $cursor);
                    $cursor = $span->x;
                }

                $isSelected = ($d === $state->flameDepth && $idx === $state->flameIndex);
                $isMatch = '' !== $query && str_contains(strtolower($span->node->func->name), $query);

                if ($isSelected) {
                    $bg = [250, 204, 21];
                    $fg = [13, 17, 23];
                } elseif ($isMatch) {
                    $bg = [56, 189, 248];
                    $fg = [13, 17, 23];
                } else {
                    $bg = Ansi::flameColor($span->node->func->name, $state->metricMode, $span->node->func->internal);
                    $fg = [255, 255, 255];
                }

                $w = $span->width;
                if ($w >= 4) {
                    $label = $span->node->func->name.' ('.sprintf('%.0f%%', $span->ratio * 100).')';
                    if (mb_strlen($label) > $w - 1) {
                        $label = Format::truncate($span->node->func->name, $w - 1);
                    }
                    $cell = ' '.Ansi::pad($label, $w - 1);
                } elseif ($w >= 2) {
                    $cell = Ansi::pad($span->node->func->name, $w);
                } else {
                    $cell = '▏';
                }

                $style = ($isSelected ? Ansi::BOLD : '').Ansi::fgBg($fg[0], $fg[1], $fg[2], $bg[0], $bg[1], $bg[2]);
                $line .= $style.$cell.Ansi::RESET;
                $cursor += $w;
            }

            if ($cursor < $innerWidth) {
                $line .= Ansi::bg(13, 17, 23).str_repeat(' ', $innerWidth - $cursor);
            }
            $line .= Ansi::bg(13, 17, 23).' '.Ansi::RESET;
            $lines[] = $line;
        }

        // Inspector box at bottom
        $lines[] = Ansi::fgBg(48, 54, 61, 13, 17, 23).str_repeat('─', $cols).Ansi::RESET;
        if (null !== $selectedSpan) {
            $n = $selectedSpan->node;
            $totalM = $state->profile->totalMetric($state->metricMode);
            $row1 = sprintf(
                ' ▶ %s  (%s)',
                $n->func->name,
                $n->func->shortLocation(),
            );
            $row2 = sprintf(
                '   Incl: %s (%s)  │  Self: %s (%s)  │  Incl Alloc: %s  │  Self Alloc: %s  │  Calls: %s',
                Format::ns($n->inclNs),
                Format::pct($n->inclNs, $state->profile->totalMetric('time')),
                Format::ns($n->selfNs),
                Format::pct($n->selfNs, $state->profile->totalMetric('time')),
                Format::bytes($n->inclAlloc),
                Format::bytes($n->selfAlloc),
                Format::count($n->calls),
            );
            $lines[] = Ansi::BOLD.Ansi::fgBg(250, 204, 21, 22, 27, 34).Ansi::pad(Format::truncate($row1, $cols), $cols).Ansi::RESET;
            $lines[] = Ansi::fgBg(201, 209, 217, 22, 27, 34).Ansi::pad(Format::truncate($row2, $cols), $cols).Ansi::RESET;
            unset($totalM);
        } else {
            $lines[] = Ansi::fgBg(139, 148, 158, 22, 27, 34).Ansi::pad(' No frames captured for current metric.', $cols).Ansi::RESET;
            $lines[] = self::blankLine($cols);
        }

        return $lines;
    }

    /** @return list<string> */
    private static function renderHotspots(AppState $state, int $cols, int $height): array
    {
        $funcs = $state->profile->sortedFuncs($state->sortBy);
        $query = strtolower($state->searchQuery);
        if ('' !== $query) {
            $funcs = array_values(array_filter(
                $funcs,
                static fn ($f): bool => str_contains(strtolower($f->name), $query) || str_contains(strtolower($f->file), $query),
            ));
        }

        $count = \count($funcs);
        $listHeight = max(3, $height - 2);
        $state->hotspotCursor = $count > 0 ? max(0, min($state->hotspotCursor, $count - 1)) : 0;
        if ($state->hotspotCursor < $state->hotspotScroll) {
            $state->hotspotScroll = $state->hotspotCursor;
        } elseif ($state->hotspotCursor >= $state->hotspotScroll + $listHeight) {
            $state->hotspotScroll = $state->hotspotCursor - $listHeight + 1;
        }

        $barW = 12;
        $numCols = 9 + 10 + 10 + 11 + 11 + $barW + 8;
        $locW = min(24, max(12, intdiv($cols - $numCols, 3)));
        $nameW = max(16, $cols - $numCols - $locW);

        $sortTag = static fn (string $k, string $label): string => $state->sortBy === $k ? $label.'▼' : $label;

        $header = sprintf(
            ' %s %s %9s %10s %-'.$barW.'s %10s %11s %11s',
            Ansi::pad('Function', $nameW),
            Ansi::pad('Location', $locW),
            $sortTag('calls', 'Calls'),
            $sortTag('self_ns', 'Self'),
            'Share',
            $sortTag('incl_ns', 'Incl'),
            $sortTag('self_alloc', 'Self Mem'),
            $sortTag('incl_alloc', 'Incl Mem'),
        );

        $lines = [];
        $lines[] = Ansi::BOLD.Ansi::fgBg(121, 192, 255, 22, 27, 34).Ansi::pad($header, $cols).Ansi::RESET;
        $lines[] = Ansi::fgBg(48, 54, 61, 13, 17, 23).str_repeat('─', $cols).Ansi::RESET;

        $totalTime = max(1, $state->profile->totalMetric('time'));
        $maxSelf = 1;
        foreach ($funcs as $f) {
            if ($f->selfNs > $maxSelf) {
                $maxSelf = $f->selfNs;
            }
        }

        for ($i = 0; $i < $listHeight; $i++) {
            $idx = $state->hotspotScroll + $i;
            if (!isset($funcs[$idx])) {
                $lines[] = self::blankLine($cols);
                continue;
            }
            $f = $funcs[$idx];
            $selected = ($idx === $state->hotspotCursor);
            $ratio = $f->selfNs / $totalTime;
            $bar = Ansi::bar($f->selfNs / $maxSelf, $barW);

            $rowText = sprintf(
                ' %s %s %9s %10s %s %10s %11s %11s',
                Ansi::pad(Format::truncate($f->name, $nameW), $nameW),
                Ansi::pad(Format::truncate($f->shortLocation(), $locW), $locW),
                Format::count($f->calls),
                Format::ns($f->selfNs),
                $bar,
                Format::ns($f->inclNs),
                Format::bytes($f->selfAlloc),
                Format::bytes($f->inclAlloc),
            );

            if ($selected) {
                $lines[] = Ansi::BOLD.Ansi::fgBg(13, 17, 23, 250, 204, 21).Ansi::pad($rowText, $cols).Ansi::RESET;
            } else {
                $fg = $ratio >= 0.20 ? [255, 135, 110] : ($f->internal ? [121, 192, 255] : [230, 237, 243]);
                $bg = 0 === $i % 2 ? [13, 17, 23] : [18, 23, 31];
                $lines[] = Ansi::fgBg($fg[0], $fg[1], $fg[2], $bg[0], $bg[1], $bg[2]).Ansi::pad($rowText, $cols).Ansi::RESET;
            }
        }

        return $lines;
    }

    /** @return list<string> */
    private static function renderSql(AppState $state, int $cols, int $height): array
    {
        $groups = $state->profile->sqlGroups();
        $query = strtolower($state->searchQuery);
        if ('' !== $query) {
            $groups = array_values(array_filter(
                $groups,
                static fn (SqlGroup $g): bool => str_contains(strtolower($g->normalizedSql), $query) || str_contains(strtolower($g->caller), $query),
            ));
        }

        $count = \count($groups);
        $inspectorHeight = 5;
        $listHeight = max(3, $height - $inspectorHeight - 2);
        $state->sqlCursor = $count > 0 ? max(0, min($state->sqlCursor, $count - 1)) : 0;
        if ($state->sqlCursor < $state->sqlScroll) {
            $state->sqlScroll = $state->sqlCursor;
        } elseif ($state->sqlCursor >= $state->sqlScroll + $listHeight) {
            $state->sqlScroll = $state->sqlCursor - $listHeight + 1;
        }

        $callsiteW = min(32, max(16, intdiv($cols, 4)));
        $sqlW = max(20, $cols - 7 - 7 - 10 - 10 - $callsiteW - 7);

        $header = sprintf(
            ' %-6s %6s %9s %9s %s %s',
            'Status',
            'Count',
            'Total',
            'Avg',
            Ansi::pad('Callsite', $callsiteW),
            Ansi::pad('Normalized SQL', $sqlW),
        );

        $lines = [];
        $lines[] = Ansi::BOLD.Ansi::fgBg(45, 212, 191, 22, 27, 34).Ansi::pad($header, $cols).Ansi::RESET;
        $lines[] = Ansi::fgBg(48, 54, 61, 13, 17, 23).str_repeat('─', $cols).Ansi::RESET;

        if (0 === $count) {
            $lines[] = Ansi::fgBg(139, 148, 158, 13, 17, 23).Ansi::pad(' No PDO SQL queries captured in this profile.', $cols).Ansi::RESET;
            while (\count($lines) < $height) {
                $lines[] = self::blankLine($cols);
            }

            return $lines;
        }

        for ($i = 0; $i < $listHeight; $i++) {
            $idx = $state->sqlScroll + $i;
            if (!isset($groups[$idx])) {
                $lines[] = self::blankLine($cols);
                continue;
            }
            $g = $groups[$idx];
            $selected = ($idx === $state->sqlCursor);

            [$badgeLabel, $badgeAnsi] = match ($g->severity) {
                SqlGroup::SEVERITY_N_PLUS_ONE => [' N+1  ', Ansi::BOLD.Ansi::fgBg(255, 255, 255, 218, 54, 51)],
                SqlGroup::SEVERITY_SLOW => [' SLOW ', Ansi::BOLD.Ansi::fgBg(13, 17, 23, 245, 158, 11)],
                SqlGroup::SEVERITY_DUP => [' DUP  ', Ansi::BOLD.Ansi::fgBg(13, 17, 23, 250, 204, 21)],
                default => ['  OK  ', Ansi::fgBg(52, 211, 153, 22, 48, 38)],
            };

            $rest = sprintf(
                ' %5dx %9s %9s %s %s',
                $g->count,
                Format::ns($g->totalNs),
                Format::ns($g->avgNs()),
                Ansi::pad(Format::truncate($g->shortCallsite(), $callsiteW), $callsiteW),
                Ansi::pad(Format::truncate($g->normalizedSql, $sqlW), $sqlW),
            );

            if ($selected) {
                $lines[] = Ansi::BOLD.Ansi::fgBg(13, 17, 23, 250, 204, 21).Ansi::pad(' '.$badgeLabel.$rest, $cols).Ansi::RESET;
            } else {
                $bg = 0 === $i % 2 ? [13, 17, 23] : [18, 23, 31];
                $padRest = Ansi::pad($rest, max(0, $cols - 1 - mb_strlen($badgeLabel)));
                $lines[] = Ansi::bg($bg[0], $bg[1], $bg[2]).' '.$badgeAnsi.$badgeLabel.Ansi::RESET.Ansi::fgBg(230, 237, 243, $bg[0], $bg[1], $bg[2]).$padRest.Ansi::RESET;
            }
        }

        $sel = $groups[$state->sqlCursor];
        $lines[] = Ansi::fgBg(48, 54, 61, 13, 17, 23).str_repeat('─', $cols).Ansi::RESET;
        $lines[] = Ansi::BOLD.Ansi::fgBg(45, 212, 191, 22, 27, 34).Ansi::pad(Format::truncate(' Query: '.$sel->normalizedSql, $cols), $cols).Ansi::RESET;
        $lines[] = Ansi::fgBg(201, 209, 217, 22, 27, 34).Ansi::pad(Format::truncate(' Callsite: '.$sel->shortCallsite().' │ Count: '.$sel->count.'x │ Total: '.Format::ns($sel->totalNs).' ('.Format::pct($sel->totalNs, max(1, $state->profile->wallNs)).') │ Max: '.Format::ns($sel->maxNs), $cols), $cols).Ansi::RESET;

        $hint = match ($sel->severity) {
            SqlGroup::SEVERITY_N_PLUS_ONE => sprintf(' [!] N+1 detected: executed %dx from %s — batch with WHERE id IN (...) or eager-load.', $sel->count, $sel->caller),
            SqlGroup::SEVERITY_DUP => sprintf(' [!] Duplicate query executed %dx — consider caching or reusing the result.', $sel->count),
            SqlGroup::SEVERITY_SLOW => ' [!] Slow query (>10ms) — inspect EXPLAIN plan and indexes.',
            default => ' [✓] Healthy query execution.',
        };
        $hintColor = SqlGroup::SEVERITY_N_PLUS_ONE === $sel->severity
            ? Ansi::BOLD.Ansi::fgBg(255, 135, 110, 22, 27, 34)
            : Ansi::fgBg(52, 211, 153, 22, 27, 34);
        $lines[] = $hintColor.Ansi::pad(Format::truncate($hint, $cols), $cols).Ansi::RESET;
        $lines[] = Ansi::fgBg(139, 148, 158, 22, 27, 34).Ansi::pad(Format::truncate(' Sample: '.$sel->sampleSql, $cols), $cols).Ansi::RESET;

        return $lines;
    }

    /** @return list<string> */
    private static function renderDiff(AppState $state, int $cols, int $height): array
    {
        $diff = $state->diff;
        if (null === $diff) {
            return [Ansi::fgBg(139, 148, 158, 13, 17, 23).Ansi::pad(' Open with `zendtop diff before.ztp after.ztp` to compare two profiles.', $cols).Ansi::RESET];
        }

        $b = $diff->before;
        $a = $diff->after;
        $speedup = $diff->wallSpeedup();

        $lines = [];
        $headline = sprintf(
            ' ◆ %.2fx %s  │  %s  vs  %s  │  Wall %s -> %s (%s)  │  SQL %d -> %d',
            $speedup >= 1.0 ? $speedup : (1.0 / max(0.0001, $speedup)),
            $speedup >= 1.0 ? 'FASTER' : 'SLOWER',
            $b->displayScript(),
            $a->displayScript(),
            Format::ns($b->wallNs),
            Format::ns($a->wallNs),
            Format::deltaPct($b->wallNs, $a->wallNs),
            $b->totalSql,
            $a->totalSql,
        );
        $headColor = $speedup >= 1.0
            ? Ansi::BOLD.Ansi::fgBg(13, 17, 23, 52, 211, 153)
            : Ansi::BOLD.Ansi::fgBg(255, 255, 255, 218, 54, 51);
        $lines[] = $headColor.Ansi::pad(Format::truncate($headline, $cols), $cols).Ansi::RESET;

        $metrics = [
            ['Wall Time', $b->wallNs, $a->wallNs, Format::ns($b->wallNs), Format::ns($a->wallNs)],
            ['Peak Memory', $b->peakMemBytes, $a->peakMemBytes, Format::bytes($b->peakMemBytes), Format::bytes($a->peakMemBytes)],
            ['Function Calls', $b->totalCalls, $a->totalCalls, Format::count($b->totalCalls), Format::count($a->totalCalls)],
            ['SQL Queries', $b->totalSql, $a->totalSql, Format::count($b->totalSql), Format::count($a->totalSql)],
            ['SQL Time', $b->totalSqlNs, $a->totalSqlNs, Format::ns($b->totalSqlNs), Format::ns($a->totalSqlNs)],
        ];

        $barW = min(28, max(10, intdiv($cols - 62, 2)));
        foreach ($metrics as [$label, $bv, $av, $bStr, $aStr]) {
            $maxV = max(1, $bv, $av);
            $bBar = Ansi::bar($bv / $maxV, $barW);
            $aBar = Ansi::bar($av / $maxV, $barW);
            $delta = Format::deltaPct($bv, $av);
            $good = $av <= $bv;
            $deltaAnsi = $good ? Ansi::BOLD.Ansi::fg(52, 211, 153) : Ansi::BOLD.Ansi::fg(248, 113, 113);

            $line = Ansi::bg(13, 17, 23)
                .Ansi::fg(201, 209, 217).' '.Ansi::pad($label, 15)
                .Ansi::fg(248, 113, 113).sprintf('%10s ', $bStr).$bBar.'  '
                .Ansi::fg(52, 211, 153).sprintf('%10s ', $aStr).$aBar.'  '
                .$deltaAnsi.sprintf('%8s', $delta)
                .Ansi::RESET;
            $lines[] = $line;
        }

        $lines[] = Ansi::fgBg(48, 54, 61, 13, 17, 23).str_repeat('─', $cols).Ansi::RESET;

        $nameW = max(18, $cols - 64);
        $hdr = sprintf(
            ' %s %14s %11s %11s %11s %10s',
            Ansi::pad('Function (sorted by |Self Δ|)', $nameW),
            'Calls',
            'Before',
            'After',
            'Self Δ',
            'Alloc Δ',
        );
        $lines[] = Ansi::BOLD.Ansi::fgBg(121, 192, 255, 22, 27, 34).Ansi::pad($hdr, $cols).Ansi::RESET;

        $listHeight = max(2, $height - \count($lines));
        $fns = $diff->functions;
        $count = \count($fns);
        $state->diffCursor = $count > 0 ? max(0, min($state->diffCursor, $count - 1)) : 0;
        if ($state->diffCursor < $state->diffScroll) {
            $state->diffScroll = $state->diffCursor;
        } elseif ($state->diffCursor >= $state->diffScroll + $listHeight) {
            $state->diffScroll = $state->diffCursor - $listHeight + 1;
        }

        for ($i = 0; $i < $listHeight; $i++) {
            $idx = $state->diffScroll + $i;
            if (!isset($fns[$idx])) {
                $lines[] = self::blankLine($cols);
                continue;
            }
            $fn = $fns[$idx];
            $dNs = $fn->selfDeltaNs();
            $callsStr = $fn->beforeCalls.'→'.$fn->afterCalls;
            $row = sprintf(
                ' %s %14s %11s %11s %11s %10s',
                Ansi::pad(Format::truncate($fn->name, $nameW), $nameW),
                $callsStr,
                Format::ns($fn->beforeSelfNs),
                Format::ns($fn->afterSelfNs),
                ($dNs > 0 ? '+' : '').Format::ns($dNs),
                ($fn->allocDelta() > 0 ? '+' : '').Format::bytes($fn->allocDelta()),
            );

            if ($idx === $state->diffCursor) {
                $lines[] = Ansi::BOLD.Ansi::fgBg(13, 17, 23, 250, 204, 21).Ansi::pad($row, $cols).Ansi::RESET;
            } else {
                $fg = $dNs < 0 ? [52, 211, 153] : ($dNs > 0 ? [248, 113, 113] : [201, 209, 217]);
                $bg = 0 === $i % 2 ? [13, 17, 23] : [18, 23, 31];
                $lines[] = Ansi::fgBg($fg[0], $fg[1], $fg[2], $bg[0], $bg[1], $bg[2]).Ansi::pad($row, $cols).Ansi::RESET;
            }
        }

        return $lines;
    }

    private static function renderFooter(AppState $state, int $cols): string
    {
        if ($state->searching) {
            $text = ' Search: /'.$state->searchQuery.'▌  (Enter to apply, Esc to cancel)';

            return Ansi::BOLD.Ansi::fgBg(13, 17, 23, 56, 189, 248).Ansi::pad(Format::truncate($text, $cols), $cols).Ansi::RESET;
        }

        if (null !== $state->flashMessage) {
            return Ansi::BOLD.Ansi::fgBg(13, 17, 23, 52, 211, 153).Ansi::pad(Format::truncate(' '.$state->flashMessage, $cols), $cols).Ansi::RESET;
        }

        $help = ' [1-4] Tabs  [↑↓←→/hjkl] Move  [Enter] Zoom  [Esc] Reset  [m] Time/Mem  [s] Sort  [/] Search  [e] HTML  [q] Quit';

        return Ansi::fgBg(139, 148, 158, 22, 27, 34).Ansi::pad(Format::truncate($help, $cols), $cols).Ansi::RESET;
    }
}
