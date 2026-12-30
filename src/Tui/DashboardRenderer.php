<?php

declare(strict_types=1);

namespace ZendTop\Tui;

use ZendTop\Format;
use ZendTop\Profile\CallNode;
use ZendTop\Profile\Diagnostic;
use ZendTop\Profile\FunctionStat;
use ZendTop\Profile\Profile;
use ZendTop\Profile\SourceSnippet;

class DashboardRenderer
{
    public static function tooSmall(int $cols, int $rows): bool
    {
        return $cols < 80 || $rows < 22;
    }

    public static function renderFrame(AppState $state, int $cols, int $rows, bool $clearScreen = false): string
    {
        $cols = max(1, $cols);
        $rows = max(1, $rows);

        $out = "\e[?2026h".($clearScreen ? "\e[2J" : '')."\e[H".Ansi::style(Theme::TEXT, Theme::BG);
        if (self::tooSmall($cols, $rows)) {
            return $out.self::renderTooSmall($cols, $rows)."\e[J".Ansi::RESET."\e[?2026l";
        }

        $lines = [];
        $lines[] = self::renderTopBar($state, $cols);

        $bodyHeight = $rows - 2;
        $innerCols = $cols - 2;
        $margin = Ansi::bgRgb(Theme::BG).' '.Ansi::RESET;

        $bodyLines = match ($state->tab) {
            AppState::TAB_FLAME => self::renderFlamegraph($state, $innerCols, $bodyHeight),
            AppState::TAB_SQL => IoTabRenderer::render($state, $innerCols, $bodyHeight),
            AppState::TAB_DIFF => DiffTabRenderer::render($state, $innerCols, $bodyHeight),
            default => self::renderOverview($state, $innerCols, $bodyHeight),
        };

        for ($i = 0; $i < $bodyHeight; $i++) {
            $row = $bodyLines[$i] ?? '';
            $lines[] = $margin.Ansi::fitAnsi($row, $innerCols, Theme::BG).$margin;
        }

        $lines[] = self::renderFooter($state, $cols);

        foreach ($lines as $idx => $line) {
            $rowNum = $idx + 1;
            $out .= "\e[{$rowNum};1H".$line.Ansi::bgRgb(Theme::BG)."\e[K";
        }

        return $out.Ansi::bgRgb(Theme::BG)."\e[J".Ansi::RESET."\e[?2026l";
    }

    /**
     * Shared flamegraph layout builder so keyboard navigation and rendering stay aligned.
     *
     * @return array<int, list<FlameSpan>>
     */
    public static function flameLayout(AppState $state, int $cols, int $rows): array
    {
        $innerCols = max(78, $cols - 2);
        $bodyHeight = max(20, $rows - 2);
        [$layout] = self::computeFlameGeometry($state, $innerCols, $bodyHeight);

        return $layout;
    }

    /**
     * @return array{0: array<int, list<FlameSpan>>, 1: int, 2: int}
     */
    protected static function computeFlameGeometry(AppState $state, int $innerCols, int $bodyHeight): array
    {
        $wsH = max(12, $bodyHeight - 2);
        $maxCapTopH = max(7, (int) round($wsH * 0.56));
        $spanAreaW = max(20, $innerCols);
        $probeRows = FlamegraphLayout::build($state->activeRoots(), $state->metricMode, $spanAreaW, max(3, $maxCapTopH - 4));
        $actualLevels = [] === $probeRows ? 1 : (max(array_keys($probeRows)) + 1);
        $topH = min($maxCapTopH, max(6, $actualLevels + 4), max(6, $wsH - 7));
        $maxFlameRows = max(2, $topH - 4);
        $rows = \array_slice($probeRows, 0, $maxFlameRows, true);

        return [$rows, $topH, $maxFlameRows];
    }

    public static function renderTooSmall(int $cols, int $rows): string
    {
        $msg1 = 'zendtop: terminal too small ('.$cols.'x'.$rows.')';
        $msg2 = 'Resize to at least 80x22 · press q to quit';
        $mid = max(1, intdiv($rows, 2));
        $out = '';
        for ($r = 1; $r <= $rows; $r++) {
            $text = '';
            if ($r === $mid) {
                $t = Format::truncate($msg1, $cols);
                $pad = max(0, intdiv($cols - Format::strLen($t), 2));
                $text = str_repeat(' ', $pad).Ansi::style(Theme::CRIMSON, Theme::BG, true).$t;
            } elseif ($r === $mid + 1) {
                $t = Format::truncate($msg2, $cols);
                $pad = max(0, intdiv($cols - Format::strLen($t), 2));
                $text = str_repeat(' ', $pad).Ansi::style(Theme::MUTED, Theme::BG).$t;
            }
            $out .= "\e[{$r};1H".Ansi::fitAnsi($text, $cols, Theme::BG)."\e[K";
        }

        return $out;
    }

    protected static function renderTopBar(AppState $state, int $cols): string
    {
        $bg = Theme::BAR_BG;
        $p = $state->profile;
        $planOnly = 0;
        foreach ($p->sqlGroups() as $sg) {
            if (\ZendTop\Profile\SqlGroup::SEVERITY_PLAN === $sg->severity) {
                $planOnly++;
            }
        }
        $ioAlerts = $p->nPlusOneCount() + $p->httpNPlusOneCount() + $p->redisLoopCount() + $planOnly;
        $ioLabel = ($p->totalHttp > 0 || $p->totalRedis > 0) ? 'I/O' : 'SQL';

        $left = ' '.Ansi::brand($bg).' '
            .Ansi::style(Theme::BORDER, $bg).'│ ';

        $tabs = [
            AppState::TAB_OVERVIEW => ['1', 'Overview', null],
            AppState::TAB_FLAME => ['2', 'Flame', null],
            AppState::TAB_SQL => ['3', $ioLabel, $ioAlerts > 0 ? (string) $ioAlerts : null],
        ];
        if (null !== $state->diff) {
            $tabs[AppState::TAB_DIFF] = ['4', 'Diff', null];
        }

        foreach ($tabs as $id => [$num, $label, $badge]) {
            $active = ($state->tab === $id);
            if ($active) {
                $left .= Ansi::style(Theme::CRIMSON, $bg, true).'▸ '
                    .Ansi::UNDERLINE.$num.' '.$label.Ansi::RESET;
                if (null !== $badge) {
                    $left .= ' '.Ansi::style(Theme::RED, $bg, true).'('.$badge.')';
                }
                $left .= Ansi::bgRgb($bg).'   ';
            } else {
                $left .= Ansi::style(Theme::SUBTLE, $bg).$num.' '
                    .Ansi::style(Theme::MUTED, $bg).$label;
                if (null !== $badge) {
                    $left .= ' '.Ansi::style(Theme::RED, $bg).'('.$badge.')';
                }
                $left .= Ansi::bgRgb($bg).'   ';
            }
        }

        $searchPart = '' !== $state->searchQuery
            ? Ansi::style(Theme::CRIMSON, $bg, true).'/'.Format::truncate($state->searchQuery, 14).Ansi::style(Theme::MUTED, $bg).' · '
            : '';

        $script = $p->displayScript();
        $right = $searchPart.Ansi::style(Theme::TEXT, $bg).$script.Ansi::style(Theme::MUTED, $bg).' · PHP '.$p->phpVersion.' ';

        $leftLen = Ansi::visibleLen($left);
        $rightLen = Ansi::visibleLen($right);
        if ($leftLen + $rightLen + 1 > $cols) {
            $right = $searchPart.Ansi::style(Theme::TEXT, $bg).Format::truncate($script, max(10, $cols - $leftLen - 4)).' ';
            $rightLen = Ansi::visibleLen($right);
        }

        $gap = max(1, $cols - $leftLen - $rightLen);

        return Ansi::fitAnsi($left.Ansi::bgRgb($bg).str_repeat(' ', $gap).$right, $cols, $bg);
    }

    /**
     * One-line Request Anatomy bar showing proportional time breakdown (PHP, SQL, HTTP, GC, Compile)
     * plus compact core numbers, replacing 4-row KPI cards.
     */
    public static function renderAnatomyStrip(Profile $p, int $cols): string
    {
        $barW = $cols >= 104 ? 16 : 10;
        $bar = self::renderAnatomyBar($p, $barW);

        $n1 = $p->nPlusOneCount() + $p->httpNPlusOneCount() + $p->redisLoopCount();
        $cmpSignificant = $p->compileCount > 0 && ($p->compileNs / max(1, $p->durationNs())) >= 0.05;

        $items = [];
        $items[] = Ansi::style(Theme::MUTED, Theme::BG).'wall '.Ansi::style($p->wallNs >= 50_000_000 ? Theme::AMBER : Theme::TEXT_BRIGHT, Theme::BG, true).Format::ns($p->wallNs);
        $execNs = $p->execNs();
        if (null !== $execNs && $cmpSignificant) {
            $items[] = Ansi::style(Theme::MUTED, Theme::BG).'exec '.Ansi::style(Theme::TEXT_BRIGHT, Theme::BG).Format::ns($execNs);
        }
        if ($p->sqlDropped || $p->httpDropped || $p->redisDropped) {
            $items[] = Ansi::style(Theme::AMBER, Theme::BG, true).self::compactCount($p->sqlDropped + $p->httpDropped + $p->redisDropped).' dropped';
        }
        if ($p->processes > 1) {
            $items[] = Ansi::style(Theme::MUTED, Theme::BG).$p->processes.' procs';
        }

        if ($p->totalSql > 0) {
            $items[] = Ansi::style(Theme::MUTED, Theme::BG).'sql '.Ansi::style(Theme::TEAL, Theme::BG, true).Format::ns($p->totalSqlNs)
                .Ansi::style(Theme::MUTED, Theme::BG).' ('.self::compactCount($p->totalSql).')';
        }
        if ($p->totalHttp > 0) {
            $items[] = Ansi::style(Theme::MUTED, Theme::BG).'http '.Ansi::style(Theme::HTTP, Theme::BG, true).Format::ns($p->httpWallNs())
                .Ansi::style(Theme::MUTED, Theme::BG).' ('.self::compactCount($p->totalHttp).')';
        }
        if ($p->totalRedis > 0) {
            $items[] = Ansi::style(Theme::MUTED, Theme::BG).'redis '.Ansi::style(Theme::AMBER, Theme::BG, true).Format::ns($p->totalRedisNs)
                .Ansi::style(Theme::MUTED, Theme::BG).' ('.self::compactCount($p->totalRedis).')';
        }
        if ($p->sessionNs >= 10_000_000) {
            $items[] = Ansi::style(Theme::MUTED, Theme::BG).'sess '.Ansi::style(Theme::AMBER, Theme::BG, true).Format::ns($p->sessionNs);
        }
        if ($p->gcRuns > 0) {
            $items[] = Ansi::style(Theme::MUTED, Theme::BG).'gc '.Ansi::style(Theme::PURPLE, Theme::BG, true).Format::ns($p->gcNs)
                .Ansi::style(Theme::MUTED, Theme::BG).' ('.$p->gcRuns.')';
        }
        if ($cmpSignificant) {
            $items[] = Ansi::style(Theme::MUTED, Theme::BG).'cmp '.Ansi::style(Theme::AMBER, Theme::BG).Format::ns($p->compileNs)
                .Ansi::style(Theme::MUTED, Theme::BG).' ('.$p->compileCount.')';
        }
        if ($n1 > 0) {
            $items[] = Ansi::style(Theme::RED, Theme::BG, true).self::loopLabel($p, $n1);
        }
        $planIssues = $p->sqlPlanIssueCount();
        if ($planIssues > 0) {
            $planRgb = $p->sqlFullScanCount() > 0 ? Theme::RED : Theme::AMBER;
            $items[] = Ansi::style($planRgb, Theme::BG, true).$planIssues.($planIssues === 1 ? ' plan' : ' plans');
        }
        $items[] = Ansi::style(Theme::MUTED, Theme::BG).'peak '.Ansi::style(Theme::TEXT, Theme::BG).self::compactBytes($p->peakMemBytes);
        if ($p->cpuNs > 0) {
            $items[] = Ansi::style(Theme::MUTED, Theme::BG).'cpu '.Ansi::style(Theme::TEXT, Theme::BG).Format::ns($p->cpuNs);
        }
        if ($p->compileCount > 0 && !$cmpSignificant) {
            $items[] = Ansi::style(Theme::MUTED, Theme::BG).'cmp '.Ansi::style(Theme::AMBER, Theme::BG).Format::ns($p->compileNs)
                .Ansi::style(Theme::MUTED, Theme::BG).' ('.$p->compileCount.')';
        }
        if ($p->sampleIntervalMs > 0) {
            $items[] = Ansi::style(Theme::MUTED, Theme::BG).($p->sampleOnly ? 'sample-only ' : 'sampled ')
                .Ansi::style(Theme::TEXT, Theme::BG).$p->sampleIntervalMs.'ms';
        }
        $items[] = Ansi::style(Theme::MUTED, Theme::BG).self::compactCount($p->sampleOnly ? $p->sampleCount : $p->totalCalls).($p->sampleOnly ? ' samples' : ' calls');

        $sep = Ansi::style(Theme::BORDER, Theme::BG).' · ';
        $sepLen = 3;

        $line = $bar.Ansi::bgRgb(Theme::BG).'  ';
        $used = $barW + 2;
        $first = true;
        foreach ($items as $item) {
            $itemLen = Ansi::visibleLen($item);
            $addLen = ($first ? 0 : $sepLen) + $itemLen;
            if ($used + $addLen > $cols) {
                continue;
            }
            $line .= ($first ? '' : $sep).$item;
            $used += $addLen;
            $first = false;
        }

        return Ansi::fitAnsi($line, $cols, Theme::BG);
    }

    protected static function renderAnatomyBar(Profile $p, int $width): string
    {
        $sqlNs = max(0, $p->totalSqlNs);
        $httpNs = $p->httpWallNs();
        $redisNs = max(0, $p->totalRedisNs);
        $gcNs = max(0, $p->gcNs);
        $cmpNs = max(0, $p->compileNs);
        $subTotal = $sqlNs + $httpNs + $redisNs + $gcNs + $cmpNs;
        $phpNs = max(0, $p->durationNs() - $subTotal);
        $denom = max(1, $phpNs + $subTotal);

        $segments = [
            ['ns' => $phpNs, 'rgb' => Theme::CRIMSON],
            ['ns' => $sqlNs, 'rgb' => Theme::TEAL],
            ['ns' => $httpNs, 'rgb' => Theme::HTTP],
            ['ns' => $redisNs, 'rgb' => Theme::AMBER],
            ['ns' => $gcNs, 'rgb' => Theme::PURPLE],
            ['ns' => $cmpNs, 'rgb' => Theme::AMBER],
        ];

        $cells = [];
        $sumCells = 0;
        $largestIdx = 0;
        $largestNs = -1;
        foreach ($segments as $i => $seg) {
            if ($seg['ns'] > $largestNs) {
                $largestNs = $seg['ns'];
                $largestIdx = $i;
            }
            $ratio = $seg['ns'] / $denom;
            $c = (int) round($ratio * $width);
            if ($seg['ns'] > 0 && $ratio >= 0.02 && 0 === $c) {
                $c = 1;
            }
            $cells[$i] = $c;
            $sumCells += $c;
        }

        // Normalize rounding remainder onto largest bucket
        $diff = $width - $sumCells;
        if (0 !== $diff) {
            $cells[$largestIdx] = max(0, $cells[$largestIdx] + $diff);
            // If still over budget (many small 1-cell buckets), trim from largest non-zero buckets
            $sumCells = array_sum($cells);
            while ($sumCells > $width) {
                $maxI = array_keys($cells, max($cells), true)[0];
                if ($cells[$maxI] <= 0) {
                    break;
                }
                $cells[$maxI]--;
                $sumCells--;
            }
            while ($sumCells < $width) {
                $cells[$largestIdx]++;
                $sumCells++;
            }
        }

        $out = '';
        foreach ($segments as $i => $seg) {
            if ($cells[$i] > 0) {
                $out .= Ansi::style($seg['rgb'], Theme::BG).str_repeat('▓', $cells[$i]);
            }
        }

        return $out.Ansi::RESET;
    }

    /** @return list<string> */
    protected static function renderOverview(AppState $state, int $cols, int $height): array
    {
        $p = $state->profile;
        $duration = max(1, $p->durationNs());
        $diagnostics = $p->diagnostics();

        $lines = [
            self::renderAnatomyStrip($p, $cols),
            UiBox::rule($cols),
        ];

        $mainHeight = max(10, $height - 2);
        $leftW = min($cols - 31, max(40, (int) round(($cols - 3) * 0.55)));
        $rightW = $cols - 3 - $leftW;

        $funcs = $p->sortedFuncs($state->sortBy);
        if ($state->hideVendor) {
            $funcs = array_values(array_filter(
                $funcs,
                static fn (FunctionStat $f): bool => !$f->isVendorOrCore(),
            ));
        }
        $query = strtolower($state->searchQuery);
        if ('' !== $query) {
            $funcs = array_values(array_filter(
                $funcs,
                static fn (FunctionStat $f): bool => str_contains(strtolower($f->name), $query) || str_contains(strtolower($f->file), $query),
            ));
        }

        $diagList = '' === $query ? $diagnostics : [];
        $diagCount = \count($diagList);
        $totalItems = $diagCount + \count($funcs);
        $state->overviewCursor = $totalItems > 0 ? max(0, min($state->overviewCursor, $totalItems - 1)) : 0;

        $selectedDiag = $state->overviewCursor < $diagCount ? $diagList[$state->overviewCursor] : null;
        $selectedFuncIdx = null === $selectedDiag ? ($state->overviewCursor - $diagCount) : -1;
        $selectedFunc = $selectedFuncIdx >= 0 ? ($funcs[$selectedFuncIdx] ?? null) : null;

        // Left column: Findings (if any) + Functions
        $leftRows = [];
        if ($diagCount > 0) {
            $leftRows[] = UiBox::sectionHeader(
                sprintf('Findings (%d)', $diagCount),
                $leftW,
                'enter open',
                null !== $selectedDiag ? Theme::TEXT_BRIGHT : Theme::MUTED,
            );
            foreach ($diagList as $idx => $d) {
                $sel = ($idx === $state->overviewCursor);
                $rowBg = $sel ? Theme::SELECT_BG : Theme::BG;
                $gutter = $sel ? Ansi::style(Theme::CRIMSON, $rowBg, true).'▌' : Ansi::bgRgb($rowBg).' ';
                $badgeColor = self::diagColor($d->kind, $d->badge);
                $badge = Ansi::style($badgeColor, $rowBg, true).Ansi::pad($d->badge, 4);
                $impactW = min(15, max(9, Format::strLen($d->impact)));
                $titleW = max(10, $leftW - 1 - 1 - 4 - 1 - $impactW - 1);
                $titleStr = self::tableSymbol($d->title, $titleW);

                $leftRows[] = $gutter.' '.$badge.' '
                    .Ansi::style($sel ? Theme::TEXT_BRIGHT : Theme::TEXT, $rowBg, $sel).Ansi::pad($titleStr, $titleW)
                    .' '.Ansi::style($badgeColor, $rowBg, $sel).Ansi::padLeft($d->impact, $impactW);
            }
            if ($mainHeight >= 15) {
                $leftRows[] = '';
            }
        }

        // Functions table
        $funcAvail = max(3, $mainHeight - \count($leftRows));
        $listRowsH = max(1, $funcAvail - 2); // 1 section header + 1 col header

        $funcCount = \count($funcs);
        $maxFuncScroll = max(0, $funcCount - $listRowsH);
        $state->overviewFuncScroll = max(0, min($state->overviewFuncScroll, $maxFuncScroll));
        if ($selectedFuncIdx >= 0) {
            if ($selectedFuncIdx < $state->overviewFuncScroll) {
                $state->overviewFuncScroll = $selectedFuncIdx;
            } elseif ($selectedFuncIdx >= $state->overviewFuncScroll + $listRowsH) {
                $state->overviewFuncScroll = $selectedFuncIdx - $listRowsH + 1;
            }
        }

        $rightMeta = ($state->hideVendor ? '[v] app · ' : '').'[s] '.$state->sortLabel();
        $leftRows[] = UiBox::sectionHeader(
            'Functions',
            $leftW,
            $rightMeta,
            null !== $selectedFunc ? Theme::TEXT_BRIGHT : Theme::MUTED,
        );

        $barW = $leftW >= 54 ? ($leftW >= 66 ? 7 : 5) : 0;
        $callsW = 6;
        $timeW = 8;
        $memW = 7;
        $fixedCols = 2 + 1 + $callsW + 1 + $timeW + ($barW > 0 ? 1 + $barW : 0) + 1 + $memW;
        $nameW = max(10, $leftW - $fixedCols);

        $timeHeader = 'incl_ns' === $state->sortBy ? 'Incl' : 'Self';
        $memHeader = match ($state->sortBy) {
            'self_net' => 'Net',
            'self_alloc' => 'SelfM',
            default => 'Mem',
        };

        $leftRows[] = Ansi::style(Theme::SUBTLE, Theme::BG, true)
            .'  '.Ansi::pad('Function', $nameW)
            .' '.sprintf('%'.$callsW.'s', 'Calls')
            .' '.sprintf('%'.$timeW.'s', $timeHeader)
            .($barW > 0 ? ' '.Ansi::pad('Share', $barW) : '')
            .' '.sprintf('%'.$memW.'s', $memHeader);

        $maxMetric = 1;
        foreach ($funcs as $f) {
            $v = abs(self::funcSortMetric($f, $state->sortBy));
            if ($v > $maxMetric) {
                $maxMetric = $v;
            }
        }

        $isMemSort = 'memory' === $state->sortMetric();

        for ($i = 0; $i < $listRowsH; $i++) {
            $idx = $state->overviewFuncScroll + $i;
            if (!isset($funcs[$idx])) {
                $leftRows[] = '';
                continue;
            }
            $f = $funcs[$idx];
            $sel = ($idx === $selectedFuncIdx);
            $rowBg = $sel ? Theme::SELECT_BG : Theme::BG;
            $gutter = $sel ? Ansi::style(Theme::CRIMSON, $rowBg, true).'▌' : Ansi::bgRgb($rowBg).' ';

            $metricVal = abs(self::funcSortMetric($f, $state->sortBy));
            $ratio = $metricVal / $maxMetric;
            $barColor = match (true) {
                $isMemSort => Theme::PURPLE,
                '{gc}' === $f->name => Theme::PURPLE,
                '{compile}' === $f->name => Theme::AMBER,
                $f->selfNs / $duration >= 0.20 => Theme::RED,
                $f->isVendorOrCore() || $f->internal => Theme::SUBTLE,
                default => Theme::BRAND,
            };

            $nameDisplay = self::tableSymbol($f->name, $nameW);
            $nameColor = match (true) {
                $sel => Theme::TEXT_BRIGHT,
                '{gc}' === $f->name => Theme::PURPLE,
                '{compile}' === $f->name => Theme::AMBER,
                $f->isVendorOrCore() || $f->internal => Theme::MUTED,
                default => Theme::TEXT,
            };

            $timeVal = 'incl_ns' === $state->sortBy ? $f->inclNs : $f->selfNs;
            $timeColor = $timeVal / $duration >= 0.20 ? Theme::RED : ($sel ? Theme::TEXT_BRIGHT : Theme::TEXT);

            if ('self_net' === $state->sortBy) {
                $memStr = self::compactSignedBytes($f->selfNetAlloc);
                $memColor = $f->selfNetAlloc >= 256 * 1024 ? Theme::PURPLE : ($f->selfNetAlloc < -256 * 1024 ? Theme::GREEN : ($sel ? Theme::TEXT : Theme::MUTED));
            } elseif ('self_alloc' === $state->sortBy) {
                $memStr = self::compactBytes($f->selfAlloc);
                $memColor = $f->selfAlloc >= 512 * 1024 ? Theme::PURPLE : ($sel ? Theme::TEXT : Theme::MUTED);
            } else {
                $memStr = self::compactBytes($f->inclAlloc);
                $memColor = $f->inclAlloc >= 1024 * 1024 ? Theme::PURPLE : ($sel ? Theme::TEXT : Theme::MUTED);
            }

            $leftRows[] = $gutter.' '
                .Ansi::style($nameColor, $rowBg, $sel).Ansi::pad($nameDisplay, $nameW)
                .' '.Ansi::style($sel ? Theme::TEXT : Theme::SUBTLE, $rowBg).sprintf('%'.$callsW.'s', self::compactCount($f->calls))
                .' '.Ansi::style($timeColor, $rowBg, $sel).sprintf('%'.$timeW.'s', Format::ns($timeVal))
                .($barW > 0 ? ' '.Ansi::slimBar($ratio, $barW, $barColor, $rowBg) : '')
                .' '.Ansi::style($memColor, $rowBg).sprintf('%'.$memW.'s', $memStr);
        }

        // Right column: Inspector
        $rightRows = self::renderOverviewInspector($state, $selectedDiag, $selectedFunc, $rightW, $mainHeight);

        return array_merge($lines, UiBox::vsplit($leftRows, $leftW, $rightRows, $rightW, $mainHeight));
    }

    /** @return list<string> */
    protected static function renderOverviewInspector(
        AppState $state,
        ?Diagnostic $diag,
        ?FunctionStat $func,
        int $width,
        int $height,
    ): array {
        $rows = [];
        $compactH = $height <= 20;

        if (null !== $diag) {
            $badgeColor = self::diagColor($diag->kind, $diag->badge);
            $titleBudget = max(8, $width - Format::strLen($diag->badge) - 3);
            $cleanTitle = Format::shortName($diag->title, $titleBudget);
            $rows[] = Ansi::style($badgeColor, Theme::BG, true).$diag->badge
                .Ansi::style(Theme::BORDER, Theme::BG).' · '
                .Ansi::style(Theme::TEXT_BRIGHT, Theme::BG, true).$cleanTitle;
            $rows[] = Ansi::style(Theme::MUTED, Theme::BG).Format::truncate($diag->shortLocation().' · '.$diag->summary, $width);

            if (!$compactH) {
                $rows[] = '';
            }

            $pairs = [];
            foreach ($diag->metrics as $k => $v) {
                $pairs[] = [$k, $v];
            }
            $rows = array_merge($rows, self::renderMetricGrid($pairs, $width, $compactH));

            $footerLines = [];
            if (null !== $diag->sqlPlan && [] !== $diag->sqlPlan->steps) {
                if (!$compactH) {
                    $footerLines[] = '';
                }
                $footerLines[] = UiBox::sectionHeader('Query Plan', $width, $diag->sqlPlan->driver);
                foreach (\array_slice($diag->sqlPlan->steps, 0, $compactH ? 2 : 3) as $step) {
                    $stepHot = str_contains($step, 'SCAN') || str_contains($step, 'Seq Scan') || str_contains($step, 'ALL ') || str_contains($step, 'SubPlan') || str_contains($step, 'CORRELATED');
                    $footerLines[] = Ansi::style($stepHot ? Theme::RED : Theme::AMBER, Theme::BG, $stepHot).Format::truncate($step, $width);
                }
            }
            if (null !== $diag->sqlQuery) {
                if (!$compactH) {
                    $footerLines[] = '';
                }
                $footerLines[] = UiBox::sectionHeader('Normalized SQL', $width);
                foreach (Ansi::wrapText($diag->sqlQuery, $width, $compactH ? 2 : 3) as $sqlLine) {
                    $footerLines[] = Syntax::sqlLine($sqlLine, Theme::BG);
                }
            } elseif (Diagnostic::KIND_HTTP_SEQ === $diag->kind && [] !== $diag->endpoints) {
                if (!$compactH) {
                    $footerLines[] = '';
                }
                $footerLines[] = UiBox::sectionHeader('Sequential Endpoints', $width);
                foreach (\array_slice($diag->endpoints, 0, $compactH ? 2 : 4) as $eIdx => $ep) {
                    $footerLines[] = Ansi::style(Theme::SUBTLE, Theme::BG).($eIdx + 1).'. '
                        .Ansi::style(Theme::HTTP, Theme::BG).Format::truncate($ep, max(8, $width - 3));
                }
            } elseif (Diagnostic::KIND_HTTP === $diag->kind) {
                if (!$compactH) {
                    $footerLines[] = '';
                }
                $footerLines[] = UiBox::sectionHeader('Endpoint', $width);
                foreach (Ansi::wrapText($diag->title, $width, 2) as $uLine) {
                    $footerLines[] = Ansi::style(Theme::HTTP, Theme::BG).$uLine;
                }
            }
            if ([] !== $diag->callPath && !$compactH) {
                $footerLines[] = '';
                $footerLines[] = UiBox::sectionHeader('Call Path', $width);
                $shown = \array_slice($diag->callPath, -3);
                foreach ($shown as $dIdx => $frameName) {
                    $prefix = str_repeat('  ', $dIdx).(0 === $dIdx ? '' : '└ ');
                    $isLast = ($dIdx === \count($shown) - 1);
                    $footerLines[] = Ansi::style($isLast ? Theme::BRAND : Theme::MUTED, Theme::BG, $isLast)
                        .$prefix.Format::shortName($frameName, max(8, $width - Format::strLen($prefix)));
                }
            }

            $srcAvail = $height - \count($rows) - \count($footerLines) - ($compactH ? 0 : 1);
            if ($srcAvail >= 2) {
                if (!$compactH) {
                    $rows[] = '';
                }
                $diagSrcLine = $diag->line;
                $diagSrcTitle = $diag->shortLocation();
                if (Diagnostic::KIND_CPU === $diag->kind && '' !== $diag->file && [] !== $state->profile->lineSamples) {
                    foreach ($state->profile->lineSamples as $ls) {
                        if ($ls['file'] === $diag->file && $ls['func'] === $diag->title && $ls['line'] > 0) {
                            $diagSrcLine = $ls['line'];
                            $diagSrcTitle = basename(str_replace('\\', '/', $diag->file)).':'.$diagSrcLine.' · hot ('.$ls['samples'].'x)';
                            break;
                        }
                    }
                }
                $rows[] = UiBox::sectionHeader('Source', $width, $diagSrcTitle);
                $hotBg = Theme::RED === $badgeColor ? Theme::HOT_LINE_BG : Theme::HOT_LINE_AMBER_BG;
                $srcRowsLimit = min($srcAvail - 1, $compactH ? 6 : 11);
                $rows = array_merge($rows, self::renderSourceBlock($diag->file, $diagSrcLine, $width, $srcRowsLimit, $hotBg));
            }

            return array_merge($rows, $footerLines);
        }

        if (null !== $func) {
            $p = $state->profile;
            $duration = max(1, $p->durationNs());
            $node = $p->hottestNodeForFunc($func->id, $state->sortMetric());
            $callPath = $p->callPathForNode($node);

            [$tag, $tagColor] = match (true) {
                '{gc}' === $func->name => ['GC', Theme::PURPLE],
                '{compile}' === $func->name => ['CMP', Theme::AMBER],
                $func->internal => ['PHP', Theme::SUBTLE],
                $func->isVendorOrCore() => ['VEN', Theme::SUBTLE],
                default => ['APP', Theme::BRAND],
            };

            $titleBudget = max(8, $width - Format::strLen($tag) - 3);
            $cleanName = Format::shortName($func->name, $titleBudget);
            $rows[] = Ansi::style($tagColor, Theme::BG, true).$tag
                .Ansi::style(Theme::BORDER, Theme::BG).' · '
                .Ansi::style(Theme::TEXT_BRIGHT, Theme::BG, true).$cleanName;
            $countUnit = $p->sampleOnly ? (1 === $func->calls ? ' sample' : ' samples') : ' calls';
            $rows[] = Ansi::style(Theme::MUTED, Theme::BG).Format::truncate($func->shortLocation().'  ·  '.Format::count($func->calls).$countUnit, $width);

            if (!$compactH) {
                $rows[] = '';
            }

            $rows = array_merge($rows, self::renderMetricGrid([
                ['Self Time', Format::ns($func->selfNs).' ('.Format::pct($func->selfNs, $duration).')'],
                ['Incl Time', Format::ns($func->inclNs).' ('.Format::pct($func->inclNs, $duration).')'],
                ['Self Alloc', Format::bytes($func->selfAlloc)],
                ['Net Mem', Format::signedBytes($func->selfNetAlloc)],
            ], $width, $compactH));

            $srcFile = $func->file;
            $srcLine = $func->line;
            $srcTitle = $func->shortLocation();
            if (!$func->internal && '' !== $srcFile && [] !== $p->lineSamples) {
                foreach ($p->lineSamples as $ls) {
                    if ($ls['file'] === $srcFile && $ls['func'] === $func->name && $ls['line'] > 0) {
                        $srcLine = $ls['line'];
                        $srcTitle = basename(str_replace('\\', '/', $srcFile)).':'.$srcLine.' · hot ('.$ls['samples'].'x)';
                        break;
                    }
                }
            }
            if (($func->internal || '' === $srcFile) && null !== $node && $node->parentId >= 0) {
                $parent = $p->nodes[$node->parentId] ?? null;
                if (null !== $parent && '' !== $parent->func->file) {
                    $srcFile = $parent->func->file;
                    $srcLine = $parent->func->line;
                    $srcTitle = 'caller · '.$parent->func->shortLocation();
                }
            }

            $footerLines = [];
            if ([] !== $callPath) {
                if (!$compactH) {
                    $footerLines[] = '';
                }
                $footerLines[] = UiBox::sectionHeader('Call Path', $width);
                $shown = \array_slice($callPath, -($compactH ? 3 : 4));
                foreach ($shown as $dIdx => $frameName) {
                    $prefix = str_repeat('  ', $dIdx).(0 === $dIdx ? '' : '└ ');
                    $isLast = ($dIdx === \count($shown) - 1);
                    $footerLines[] = Ansi::style($isLast ? Theme::BRAND : Theme::MUTED, Theme::BG, $isLast)
                        .$prefix.Format::shortName($frameName, max(8, $width - Format::strLen($prefix)));
                }
            }

            $srcAvail = $height - \count($rows) - \count($footerLines) - ($compactH ? 0 : 1);
            if ($srcAvail >= 2) {
                if (!$compactH) {
                    $rows[] = '';
                }
                $rows[] = UiBox::sectionHeader('Source', $width, $srcTitle);
                $srcRowsLimit = min($srcAvail - 1, $compactH ? 6 : 11);
                $rows = array_merge($rows, self::renderSourceBlock($srcFile, $srcLine, $width, $srcRowsLimit, Theme::HOT_LINE_AMBER_BG));
            }

            return array_merge($rows, $footerLines);
        }

        $rows[] = Ansi::style(Theme::MUTED, Theme::BG).'No matches.';

        return $rows;
    }

    /** @return list<string> */
    protected static function renderFlamegraph(AppState $state, int $cols, int $height): array
    {
        $p = $state->profile;
        $lines = [
            self::renderAnatomyStrip($p, $cols),
            UiBox::rule($cols),
        ];

        $wsH = max(12, $height - 2);
        [$rows, $topH, $maxFlameRows] = self::computeFlameGeometry($state, $cols, $height);
        $bottomH = max(6, $wsH - $topH);

        $maxDepth = [] === $rows ? 0 : max(array_keys($rows));
        $state->flameDepth = max(0, min($state->flameDepth, $maxDepth));
        $activeRow = $rows[$state->flameDepth] ?? [];
        $state->flameIndex = [] === $activeRow ? 0 : max(0, min($state->flameIndex, \count($activeRow) - 1));
        $selectedSpan = $activeRow[$state->flameIndex] ?? null;

        $crumbs = ['root'];
        foreach ($state->zoomStack as $z) {
            $crumbs[] = Format::shortName($z->func->name, 24);
        }
        $isMem = 'memory' === $state->metricMode;
        $modeToggle = Ansi::style(Theme::SUBTLE, Theme::BG).'[m] '
            .Ansi::style(!$isMem ? Theme::BRAND : Theme::SUBTLE, Theme::BG, !$isMem).'time'
            .Ansi::style(Theme::BORDER, Theme::BG).' / '
            .Ansi::style($isMem ? Theme::PURPLE : Theme::SUBTLE, Theme::BG, $isMem).'mem';

        $lines[] = UiBox::sectionHeader(
            'Flamegraph · '.implode(' › ', $crumbs),
            $cols,
            null,
            Theme::TEXT_BRIGHT,
            $modeToggle,
        );

        $query = strtolower($state->searchQuery);
        $flameLines = [];
        for ($d = 0; $d < $maxFlameRows; $d++) {
            $spans = $rows[$d] ?? [];
            if ([] === $spans) {
                $flameLines[] = '';
                continue;
            }

            $line = '';
            $cursor = 0;
            foreach ($spans as $idx => $span) {
                if ($span->x > $cursor) {
                    $line .= Ansi::bgRgb(Theme::BG).str_repeat(' ', $span->x - $cursor);
                    $cursor = $span->x;
                }

                $isSelected = ($d === $state->flameDepth && $idx === $state->flameIndex);
                $isMatch = '' !== $query && str_contains(strtolower($span->node->func->name), $query);
                $isVendor = $span->node->func->isVendorOrCore();

                $hasNextAdjacent = isset($spans[$idx + 1]) && ($spans[$idx + 1]->x === $span->x + $span->width);
                $gapAfter = ($hasNextAdjacent && $span->width >= 4) ? 1 : 0;
                $drawW = max(1, $span->width - $gapAfter);

                if ($isSelected) {
                    $bg = Theme::CRIMSON;
                    $fg = Theme::BAR_ALERT_TEXT;
                } elseif ($isMatch) {
                    $bg = Theme::TEAL;
                    $fg = Theme::BAR_ALERT_TEXT;
                } else {
                    $bg = Ansi::flameColor($span->node->func->name, $state->metricMode, $span->node->func->internal, $isVendor);
                    $fg = $isVendor ? Theme::BAR_VENDOR_TEXT : Theme::BAR_TEXT;
                }

                $pct = sprintf(' %.0f%%', $span->ratio * 100);
                if ($drawW >= 5) {
                    $avail = $drawW - 2;
                    $clean = Format::shortName($span->node->func->name, $avail);
                    if (Format::strLen($clean) + Format::strLen($pct) <= $avail) {
                        $label = $clean.$pct;
                    } else {
                        $label = $clean;
                    }
                    $cell = ' '.Ansi::pad($label, $drawW - 1);
                } elseif ($drawW >= 2) {
                    $cell = Ansi::pad(Format::shortName($span->node->func->name, $drawW), $drawW);
                } else {
                    $cell = '▏';
                }

                $line .= Ansi::style($fg, $bg, $isSelected).$cell.Ansi::RESET;
                if ($gapAfter > 0) {
                    $line .= Ansi::bgRgb(Theme::BG).' ';
                }
                $cursor += $span->width;
            }

            if ($cursor < $cols) {
                $line .= Ansi::bgRgb(Theme::BG).str_repeat(' ', $cols - $cursor);
            }
            $flameLines[] = $line;
        }

        while (\count($flameLines) < $maxFlameRows) {
            $flameLines[] = '';
        }

        $lines = array_merge($lines, $flameLines);
        $lines[] = self::renderScaleRuler($cols);
        $lines[] = self::renderFlameLegend($isMem, $cols);
        $lines[] = UiBox::rule($cols);

        $leftW = min($cols - 31, max(40, (int) round(($cols - 3) * 0.55)));
        $rightW = $cols - 3 - $leftW;

        $bottomLeft = self::renderFlameDetailPanel($state, $selectedSpan?->node, $leftW, $bottomH);
        $bottomRight = self::renderFlameSourcePanel($state, $selectedSpan?->node, $rightW, $bottomH);

        return array_merge($lines, UiBox::vsplit($bottomLeft, $leftW, $bottomRight, $rightW, $bottomH));
    }

    /** @return list<string> */
    protected static function renderFlameDetailPanel(AppState $state, ?CallNode $node, int $width, int $height): array
    {
        if (null === $node) {
            return [Ansi::style(Theme::MUTED, Theme::BG).'No frames.'];
        }

        $p = $state->profile;
        $totalTime = max(1, $p->totalMetric('time'));
        $totalMem = max(1, $p->totalMetric('memory'));
        $cleanName = Format::cleanFuncName($node->func->name);

        $rows = [];
        $rows[] = UiBox::sectionHeader('Frame', $width, $node->func->shortLocation(), Theme::TEXT_BRIGHT);
        $rows[] = Ansi::style(Theme::CRIMSON, Theme::BG, true).'▸ '
            .Ansi::style(Theme::TEXT_BRIGHT, Theme::BG, true).Format::truncate($cleanName, max(10, $width - 2));

        $compact = $height <= 10;
        $rows = array_merge($rows, self::renderMetricGrid([
            ['Incl Time', Format::ns($node->inclNs).' ('.Format::pct($node->inclNs, $totalTime).')'],
            ['Self Time', Format::ns($node->selfNs).' ('.Format::pct($node->selfNs, $totalTime).')'],
            ['Incl Mem', Format::bytes($node->inclAlloc).' ('.Format::pct($node->inclAlloc, $totalMem).')'],
            ['Net / Calls', Format::signedBytes($node->selfNetAlloc).' · '.Format::count($node->calls).'x'],
        ], $width, $compact));

        $children = $node->children;
        usort($children, static fn (CallNode $a, CallNode $b): int => $b->metric($state->metricMode) <=> $a->metric($state->metricMode));

        $callPath = $p->callPathForNode($node);
        $pathRowsNeeded = [] !== $callPath && $height >= 12 ? min(3, \count($callPath)) + 1 : 0;

        $rows[] = UiBox::sectionHeader(sprintf('Children (%d)', \count($children)), $width);
        $childBudget = max(1, $height - \count($rows) - $pathRowsNeeded);

        if ([] === $children) {
            $rows[] = Ansi::style(Theme::MUTED, Theme::BG).'Leaf frame.';
        } else {
            $parentM = max(1, $node->metric($state->metricMode));
            $barW = $width >= 48 ? 8 : 5;
            $valW = 8;
            $pctW = 5;
            $cNameW = max(10, $width - 1 - $barW - 1 - $valW - 1 - $pctW);
            $isMem = 'memory' === $state->metricMode;

            foreach (\array_slice($children, 0, $childBudget) as $child) {
                $cm = max(0, $child->metric($state->metricMode));
                $ratio = $cm / $parentM;
                $cName = Format::shortName($child->func->name, $cNameW);
                $barRgb = match (true) {
                    $isMem => Theme::PURPLE,
                    '{gc}' === $child->func->name => Theme::PURPLE,
                    '{compile}' === $child->func->name => Theme::AMBER,
                    str_starts_with($child->func->name, 'PDO') || str_starts_with($child->func->name, 'mysqli') => Theme::TEAL,
                    str_starts_with($child->func->name, 'curl_') => Theme::HTTP,
                    $child->func->isVendorOrCore() => Theme::SUBTLE,
                    default => Theme::BRAND,
                };
                $valStr = $isMem ? self::compactBytes($child->inclAlloc) : Format::ns($child->inclNs);

                $rows[] = Ansi::style($child->func->isVendorOrCore() ? Theme::MUTED : Theme::TEXT, Theme::BG).Ansi::pad($cName, $cNameW)
                    .' '.Ansi::slimBar($ratio, $barW, $barRgb, Theme::BG)
                    .' '.Ansi::style(Theme::TEXT_BRIGHT, Theme::BG).sprintf('%'.$valW.'s', $valStr)
                    .' '.Ansi::style(Theme::SUBTLE, Theme::BG).sprintf('%'.$pctW.'s', sprintf('%.0f%%', $ratio * 100));
            }
        }

        if ([] !== $callPath && \count($rows) + 2 <= $height) {
            $rows[] = UiBox::sectionHeader('Call Path', $width);
            $shown = \array_slice($callPath, -min(3, max(1, $height - \count($rows))));
            foreach ($shown as $dIdx => $frameName) {
                $prefix = str_repeat('  ', $dIdx).(0 === $dIdx ? '' : '└ ');
                $isLast = ($dIdx === \count($shown) - 1);
                $rows[] = Ansi::style($isLast ? Theme::BRAND : Theme::MUTED, Theme::BG, $isLast)
                    .$prefix.Format::shortName($frameName, max(8, $width - Format::strLen($prefix)));
            }
        }

        return $rows;
    }

    /** @return list<string> */
    protected static function renderFlameSourcePanel(AppState $state, ?CallNode $node, int $width, int $height): array
    {
        if (null === $node) {
            return [UiBox::sectionHeader('Source', $width)];
        }

        $p = $state->profile;
        $srcFile = $node->func->file;
        $srcLine = $node->func->line;
        $title = 'Source';
        $right = $node->func->shortLocation();

        if (($node->func->internal || '' === $srcFile) && $node->parentId >= 0) {
            $parent = $p->nodes[$node->parentId] ?? null;
            if (null !== $parent && '' !== $parent->func->file) {
                $srcFile = $parent->func->file;
                $srcLine = $parent->func->line;
                $title = 'Caller Source';
                $right = $parent->func->shortLocation();
            }
        }

        return array_merge(
            [UiBox::sectionHeader($title, $width, $right)],
            self::renderSourceBlock($srcFile, $srcLine, $width, max(1, $height - 1), Theme::HOT_LINE_AMBER_BG),
        );
    }


    protected static function renderFooter(AppState $state, int $cols): string
    {
        $bg = Theme::BAR_BG;

        if ($state->searching) {
            $line = Ansi::style(Theme::CRIMSON, $bg, true).' / '
                .Ansi::style(Theme::TEXT_BRIGHT, $bg).$state->searchQuery
                .Ansi::style(Theme::CRIMSON, $bg).'▌'
                .Ansi::style(Theme::MUTED, $bg).'   enter apply · esc clear';

            return Ansi::fitAnsi($line, $cols, $bg);
        }

        if (null !== $state->flashMessage) {
            $line = Ansi::style(Theme::TEXT_BRIGHT, $bg).' '.$state->flashMessage;

            return Ansi::fitAnsi($line, $cols, $bg);
        }

        $tabs = [null === $state->diff ? '1-3' : '1-4', 'tabs'];
        $compact = $cols < 100;
        $items = match ($state->tab) {
            AppState::TAB_FLAME => $compact ? [
                $tabs,
                ['↑↓←→', 'move'],
                ['ret', 'zoom'],
                ['bksp', 'out'],
                ['m', 'memory' === $state->metricMode ? 'mem' : 'time'],
                ['/', 'find'],
                ['e', 'html'],
                ['q', 'quit'],
            ] : [
                $tabs,
                ['↑↓←→', 'navigate'],
                ['enter', 'zoom'],
                ['bksp', 'out'],
                ['esc', 'reset'],
                ['m', 'memory' === $state->metricMode ? 'mem' : 'time'],
                ['/', 'find'],
                ['e', 'html'],
                ['q', 'quit'],
            ],
            AppState::TAB_SQL => [
                $tabs,
                ['↑↓', 'select'],
                ['/', 'filter'],
                ['e', 'html'],
                ['q', 'quit'],
            ],
            AppState::TAB_DIFF => [
                $tabs,
                ['↑↓', 'scroll'],
                ['/', 'filter'],
                ['q', 'quit'],
            ],
            default => $compact ? [
                $tabs,
                ['↑↓', 'move'],
                ['ret', 'open'],
                ['s', 'sort'],
                ['v', $state->hideVendor ? 'app' : 'vendor'],
                ['/', 'find'],
                ['e', 'html'],
                ['q', 'quit'],
            ] : [
                $tabs,
                ['↑↓', 'move'],
                ['enter', 'open'],
                ['s', 'sort: '.strtolower($state->sortLabel())],
                ['v', $state->hideVendor ? 'app only' : 'vendor'],
                ['/', 'filter'],
                ['e', 'html'],
                ['q', 'quit'],
            ],
        };

        $quitItem = array_pop($items);
        $quitStr = Ansi::style(Theme::TEXT_BRIGHT, $bg, true).$quitItem[0]
            .Ansi::style(Theme::MUTED, $bg).' '.$quitItem[1].' ';
        $quitLen = Format::strLen($quitItem[0]) + 1 + Format::strLen($quitItem[1]) + 1;
        $sepStr = $compact ? '  ' : '   ';
        $sepLen = \strlen($sepStr);

        $line = Ansi::bgRgb($bg).' ';
        $used = 1;
        foreach ($items as [$key, $label]) {
            $piece = Ansi::style(Theme::TEXT_BRIGHT, $bg, true).$key
                .Ansi::style(Theme::MUTED, $bg).' '.$label.$sepStr;
            $pieceLen = Format::strLen($key) + 1 + Format::strLen($label) + $sepLen;
            if ($used + $pieceLen + $quitLen > $cols) {
                break;
            }
            $line .= $piece;
            $used += $pieceLen;
        }
        $line .= $quitStr;

        return Ansi::fitAnsi($line, $cols, $bg);
    }

    /**
     * @param list<array{0: string, 1: string}> $pairs
     * @return list<string>
     */
    public static function renderMetricGrid(array $pairs, int $width, bool $compactRows = false): array
    {
        $rows = [];
        if ($width < 46) {
            if ($compactRows && \count($pairs) >= 4) {
                for ($i = 0, $n = \count($pairs); $i < $n; $i += 2) {
                    $a = $pairs[$i];
                    $b = $pairs[$i + 1] ?? null;
                    $shortA = preg_replace('/\s+(Time|Query|Mem|SQL|HTTP)$/', '', $a[0]) ?? $a[0];
                    $partA = Ansi::style(Theme::MUTED, Theme::BG).$shortA.' '.Ansi::style(Theme::TEXT_BRIGHT, Theme::BG, true).$a[1];
                    if (null !== $b) {
                        $shortB = preg_replace('/\s+(Time|Query|Mem|SQL|HTTP)$/', '', $b[0]) ?? $b[0];
                        $partB = Ansi::style(Theme::BORDER, Theme::BG).' · '.Ansi::style(Theme::MUTED, Theme::BG).$shortB.' '.Ansi::style(Theme::TEXT_BRIGHT, Theme::BG, true).$b[1];
                        $line = $partA.$partB;
                        if (Ansi::visibleLen($line) <= $width) {
                            $rows[] = $line;
                            continue;
                        }
                    }
                    $rows[] = Ansi::style(Theme::MUTED, Theme::BG).Ansi::pad($a[0], 10).' '
                        .Ansi::style(Theme::TEXT_BRIGHT, Theme::BG, true).Format::truncate($a[1], max(6, $width - 11));
                    if (null !== $b) {
                        $rows[] = Ansi::style(Theme::MUTED, Theme::BG).Ansi::pad($b[0], 10).' '
                            .Ansi::style(Theme::TEXT_BRIGHT, Theme::BG, true).Format::truncate($b[1], max(6, $width - 11));
                    }
                }

                return $rows;
            }

            foreach ($pairs as [$label, $val]) {
                $rows[] = Ansi::style(Theme::MUTED, Theme::BG).Ansi::pad($label, 11).' '
                    .Ansi::style(Theme::TEXT_BRIGHT, Theme::BG, true).Format::truncate($val, max(6, $width - 12));
            }

            return $rows;
        }

        $leftW = max(22, intdiv($width - 1, 2));
        $rightW = max(22, $width - $leftW - 1);
        for ($i = 0, $n = \count($pairs); $i < $n; $i += 2) {
            $left = $pairs[$i];
            $right = $pairs[$i + 1] ?? null;

            $lLblW = min(11, max(Format::strLen($left[0]), 8));
            $lLabel = Ansi::pad($left[0], $lLblW).' ';
            $lVal = Format::truncate($left[1], max(6, $leftW - $lLblW - 1));
            $cellL = Ansi::fitAnsi(
                Ansi::style(Theme::MUTED, Theme::BG).$lLabel.Ansi::style(Theme::TEXT_BRIGHT, Theme::BG, true).$lVal,
                $leftW,
                Theme::BG,
            );

            if (null !== $right) {
                $rLblW = min(11, max(Format::strLen($right[0]), 8));
                $rLabel = Ansi::pad($right[0], $rLblW).' ';
                $rVal = Format::truncate($right[1], max(6, $rightW - $rLblW - 1));
                $cellR = Ansi::bgRgb(Theme::BG).' '.Ansi::style(Theme::MUTED, Theme::BG).$rLabel.Ansi::style(Theme::TEXT_BRIGHT, Theme::BG, true).$rVal;
                $rows[] = $cellL.$cellR;
            } else {
                $rows[] = $cellL;
            }
        }

        return $rows;
    }

    /**
     * @param array{0: int, 1: int, 2: int} $highlightBg
     * @return list<string>
     */
    public static function renderSourceBlock(string $file, int $line, int $width, int $maxRows, array $highlightBg): array
    {
        $maxRows = max(1, $maxRows);
        $before = $maxRows <= 1 ? 0 : max(1, intdiv($maxRows - 1, 2));
        $after = max(0, $maxRows - 1 - $before);
        $snippet = SourceSnippet::read($file, $line, $before, $after);

        if ([] === $snippet) {
            $msg = '' === $file || '[internal]' === $file ? 'Internal PHP function.' : 'Source file not found.';

            return [Ansi::style(Theme::MUTED, Theme::BG).Format::truncate($msg, $width)];
        }

        $rows = [];
        $codeW = max(10, $width - 8);
        foreach (\array_slice($snippet, 0, $maxRows) as $entry) {
            $isHot = $entry['highlight'];
            $marker = $isHot ? Ansi::style($highlightBg, Theme::BG, true).'▸' : Ansi::bgRgb(Theme::BG).' ';
            $lnStr = sprintf('%4d', $entry['line']);
            $code = Format::truncate($entry['code'], $codeW);

            $rows[] = $marker
                .Ansi::style($isHot ? $highlightBg : Theme::SUBTLE, Theme::BG, $isHot).$lnStr
                .Ansi::style(Theme::BORDER, Theme::BG).' │ '
                .Syntax::phpLine($code, Theme::BG, $isHot);
        }

        return $rows;
    }

    protected static function renderScaleRuler(int $width): string
    {
        $marks = [0 => '0%', 25 => '25%', 50 => '50%', 75 => '75%', 100 => '100%'];
        $buf = array_fill(0, max(10, $width), '─');
        foreach ($marks as $pct => $lbl) {
            $lblLen = Format::strLen($lbl);
            $pos = (int) round(($pct / 100.0) * ($width - $lblLen));
            for ($k = 0; $k < $lblLen; $k++) {
                if (isset($buf[$pos + $k])) {
                    $buf[$pos + $k] = Format::strSub($lbl, $k, 1);
                }
            }
        }

        return Ansi::style(Theme::SUBTLE, Theme::BG).implode('', $buf);
    }

    protected static function renderFlameLegend(bool $isMem, int $width): string
    {
        $items = $isMem
            ? [
                [[116, 78, 156], 'alloc'],
                [[47, 48, 60], 'vendor'],
                [[42, 108, 104], 'sql'],
                [[120, 82, 148], 'gc'],
                [Theme::CRIMSON, 'selected'],
            ]
            : [
                [[156, 86, 51], 'app'],
                [[47, 48, 60], 'vendor'],
                [[42, 108, 104], 'sql'],
                [[56, 98, 134], 'http'],
                [[120, 82, 148], 'gc'],
                [[142, 112, 48], 'cmp'],
                [[54, 76, 107], 'php'],
                [Theme::CRIMSON, 'selected'],
            ];

        $out = '';
        foreach ($items as [$rgb, $lbl]) {
            $out .= Ansi::style($rgb, Theme::BG).'■ '.Ansi::style(Theme::MUTED, Theme::BG).$lbl.'  ';
        }

        return Ansi::fitAnsi($out, $width, Theme::BG);
    }

    /** @return array{0: int, 1: int, 2: int} */
    protected static function diagColor(string $kind, ?string $badge = null): array
    {
        return match ($kind) {
            Diagnostic::KIND_N_PLUS_ONE, Diagnostic::KIND_SQL_DUP, Diagnostic::KIND_TX_HTTP => Theme::RED,
            Diagnostic::KIND_SQL_PLAN => ('SUBQ' === $badge || 'SCAN' === $badge) ? Theme::RED : Theme::AMBER,
            Diagnostic::KIND_SQL_SLOW => Theme::TEAL,
            Diagnostic::KIND_HTTP, Diagnostic::KIND_HTTP_SEQ => Theme::HTTP,
            Diagnostic::KIND_REDIS, Diagnostic::KIND_SESSION, Diagnostic::KIND_COMPILE => Theme::AMBER,
            Diagnostic::KIND_GC, Diagnostic::KIND_MEMORY => Theme::PURPLE,
            default => Theme::BRAND,
        };
    }

    protected static function funcSortMetric(FunctionStat $f, string $sortBy): int
    {
        return match ($sortBy) {
            'incl_ns' => $f->inclNs,
            'self_alloc' => $f->selfAlloc,
            'incl_alloc' => $f->inclAlloc,
            'self_net' => $f->selfNetAlloc,
            'calls' => $f->calls,
            default => $f->selfNs,
        };
    }

    protected static function tableSymbol(string $name, int $max): string
    {
        $clean = Format::cleanFuncName($name);
        if (str_contains($clean, '\\') && !str_contains($clean, '://') && !str_contains($clean, ' ')) {
            $sep = strpos($clean, '::');
            if (false !== $sep) {
                $cls = substr($clean, 0, $sep);
                $lastNs = strrpos($cls, '\\');
                if (false !== $lastNs) {
                    $clean = substr($cls, $lastNs + 1).substr($clean, $sep);
                }
            } else {
                $lastNs = strrpos($clean, '\\');
                if (false !== $lastNs) {
                    $clean = substr($clean, $lastNs + 1);
                }
            }
        }

        return Format::shortName($clean, $max);
    }

    public static function compactCount(int $n): string
    {
        if ($n >= 999_950_000) {
            return sprintf('%.1fB', $n / 1_000_000_000);
        }
        if ($n >= 999_950) {
            return sprintf('%.1fM', $n / 1_000_000);
        }
        if ($n >= 10_000) {
            return sprintf('%.1fk', $n / 1_000);
        }

        return (string) $n;
    }

    public static function loopLabel(Profile $p, int $count): string
    {
        return $count.' '.(($p->totalHttp > 0 || $p->totalRedis > 0) ? (1 === $count ? 'loop' : 'loops') : 'N+1');
    }

    public static function compactBytes(int $b): string
    {
        $abs = abs($b);
        $sign = $b < 0 ? '-' : '';
        if ($abs >= 999.95 * 1024 ** 2) {
            return sprintf('%s%.1fG', $sign, $abs / (1024 ** 3));
        }
        if ($abs >= 1024 ** 2) {
            return sprintf('%s%.1fM', $sign, $abs / (1024 ** 2));
        }
        if ($abs >= 1024) {
            return sprintf('%s%.0fK', $sign, $abs / 1024);
        }

        return $sign.$abs.'B';
    }

    public static function compactSignedBytes(int $b): string
    {
        if (0 === $b) {
            return '0B';
        }

        return ($b > 0 ? '+' : '').self::compactBytes($b);
    }
}
