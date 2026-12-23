<?php

declare(strict_types=1);

namespace ZendTop\Tui;

use ZendTop\Format;
use ZendTop\Profile\CallNode;
use ZendTop\Profile\Diagnostic;
use ZendTop\Profile\FunctionStat;
use ZendTop\Profile\HttpGroup;
use ZendTop\Profile\Profile;
use ZendTop\Profile\RedisGroup;
use ZendTop\Profile\SourceSnippet;
use ZendTop\Profile\SqlGroup;

final class DashboardRenderer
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
            AppState::TAB_SQL => self::renderIo($state, $innerCols, $bodyHeight),
            AppState::TAB_DIFF => self::renderDiff($state, $innerCols, $bodyHeight),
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
    private static function computeFlameGeometry(AppState $state, int $innerCols, int $bodyHeight): array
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
                $text = str_repeat(' ', $pad).Ansi::style(Theme::BRAND, Theme::BG, true).$t;
            } elseif ($r === $mid + 1) {
                $t = Format::truncate($msg2, $cols);
                $pad = max(0, intdiv($cols - Format::strLen($t), 2));
                $text = str_repeat(' ', $pad).Ansi::style(Theme::MUTED, Theme::BG).$t;
            }
            $out .= "\e[{$r};1H".Ansi::fitAnsi($text, $cols, Theme::BG)."\e[K";
        }

        return $out;
    }

    private static function renderTopBar(AppState $state, int $cols): string
    {
        $bg = Theme::BAR_BG;
        $p = $state->profile;
        $ioAlerts = $p->nPlusOneCount() + $p->httpNPlusOneCount() + $p->redisLoopCount();
        $ioLabel = ($p->totalHttp > 0 || $p->totalRedis > 0) ? 'I/O' : 'SQL';

        $left = Ansi::style(Theme::BRAND, $bg, true).' zendtop '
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
                $left .= Ansi::style(Theme::BRAND, $bg, true).'▸ '
                    .Ansi::style(Theme::TEXT_BRIGHT, $bg, true).$num.' '.$label;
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
            ? Ansi::style(Theme::BRAND, $bg, true).'/'.Format::truncate($state->searchQuery, 14).Ansi::style(Theme::MUTED, $bg).' · '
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
    private static function renderAnatomyStrip(Profile $p, int $cols): string
    {
        $barW = $cols >= 104 ? 16 : 10;
        $bar = self::renderAnatomyBar($p, $barW);

        $n1 = $p->nPlusOneCount() + $p->httpNPlusOneCount() + $p->redisLoopCount();
        $cmpSignificant = $p->compileCount > 0 && ($p->compileNs / max(1, $p->durationNs())) >= 0.05;

        $items = [];
        $items[] = Ansi::style(Theme::MUTED, Theme::BG).'wall '.Ansi::style($p->wallNs >= 50_000_000 ? Theme::AMBER : Theme::TEXT_BRIGHT, Theme::BG, true).Format::ns($p->wallNs);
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
        $items[] = Ansi::style(Theme::MUTED, Theme::BG).'peak '.Ansi::style(Theme::TEXT, Theme::BG).self::compactBytes($p->peakMemBytes);
        if ($p->cpuNs > 0) {
            $items[] = Ansi::style(Theme::MUTED, Theme::BG).'cpu '.Ansi::style(Theme::TEXT, Theme::BG).Format::ns($p->cpuNs);
        }
        if ($p->compileCount > 0 && !$cmpSignificant) {
            $items[] = Ansi::style(Theme::MUTED, Theme::BG).'cmp '.Ansi::style(Theme::AMBER, Theme::BG).Format::ns($p->compileNs)
                .Ansi::style(Theme::MUTED, Theme::BG).' ('.$p->compileCount.')';
        }
        $items[] = Ansi::style(Theme::MUTED, Theme::BG).self::compactCount($p->totalCalls).' calls';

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

    private static function renderAnatomyBar(Profile $p, int $width): string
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
            ['ns' => $phpNs, 'rgb' => Theme::BRAND],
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
                $out .= Ansi::style($seg['rgb'], Theme::BG).str_repeat('█', $cells[$i]);
            }
        }

        return $out.Ansi::RESET;
    }

    /** @return list<string> */
    private static function renderOverview(AppState $state, int $cols, int $height): array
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
                $gutter = $sel ? Ansi::style(Theme::BRAND, $rowBg, true).'▌' : Ansi::bgRgb($rowBg).' ';
                $badgeColor = self::diagColor($d->kind);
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
            $gutter = $sel ? Ansi::style(Theme::BRAND, $rowBg, true).'▌' : Ansi::bgRgb($rowBg).' ';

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
    private static function renderOverviewInspector(
        AppState $state,
        ?Diagnostic $diag,
        ?FunctionStat $func,
        int $width,
        int $height,
    ): array {
        $rows = [];
        $compactH = $height <= 20;

        if (null !== $diag) {
            $badgeColor = self::diagColor($diag->kind);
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
                $rows[] = UiBox::sectionHeader('Source', $width, $diag->shortLocation());
                $hotBg = Theme::RED === $badgeColor ? Theme::HOT_LINE_BG : Theme::HOT_LINE_AMBER_BG;
                $srcRowsLimit = min($srcAvail - 1, $compactH ? 6 : 11);
                $rows = array_merge($rows, self::renderSourceBlock($diag->file, $diag->line, $width, $srcRowsLimit, $hotBg));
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
            $rows[] = Ansi::style(Theme::MUTED, Theme::BG).Format::truncate($func->shortLocation().'  ·  '.Format::count($func->calls).' calls', $width);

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
    private static function renderFlamegraph(AppState $state, int $cols, int $height): array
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
                    $bg = Theme::BRAND;
                    $fg = Theme::BG;
                } elseif ($isMatch) {
                    $bg = Theme::TEAL;
                    $fg = Theme::BG;
                } else {
                    $bg = Ansi::flameColor($span->node->func->name, $state->metricMode, $span->node->func->internal, $isVendor);
                    $fg = $isVendor ? [184, 184, 188] : Theme::TEXT_BRIGHT;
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
    private static function renderFlameDetailPanel(AppState $state, ?CallNode $node, int $width, int $height): array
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
        $rows[] = Ansi::style(Theme::BRAND, Theme::BG, true).'▸ '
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
    private static function renderFlameSourcePanel(AppState $state, ?CallNode $node, int $width, int $height): array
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

    /** @return list<string> */
    private static function renderIo(AppState $state, int $cols, int $height): array
    {
        $p = $state->profile;
        $query = strtolower($state->searchQuery);

        /** @var list<array{kind: 'sql', group: SqlGroup}|array{kind: 'http', group: HttpGroup}> $entries */
        $entries = [];
        foreach ($p->sqlGroups() as $g) {
            if ('' !== $query
                && !str_contains(strtolower($g->normalizedSql), $query)
                && !str_contains(strtolower($g->driver), $query)
                && !($g->async && str_contains('async send', $query))
                && !str_contains(strtolower($g->caller), $query)
                && !str_contains(strtolower($g->displayCaller()), $query)
                && !str_contains(strtolower($g->tableLocation()), $query)
            ) {
                continue;
            }
            $entries[] = ['kind' => 'sql', 'group' => $g];
        }
        foreach ($p->httpGroups() as $hg) {
            if ('' !== $query
                && !str_contains(strtolower($hg->normalizedUrl), $query)
                && !str_contains(strtolower($hg->caller), $query)
                && !str_contains(strtolower($hg->tableLocation()), $query)
            ) {
                continue;
            }
            $entries[] = ['kind' => 'http', 'group' => $hg];
        }
        foreach ($p->redisGroups() as $rg) {
            if ('' !== $query
                && !str_contains(strtolower($rg->summaryLabel()), $query)
                && !str_contains(strtolower($rg->caller), $query)
                && !str_contains(strtolower($rg->tableLocation()), $query)
            ) {
                continue;
            }
            $entries[] = ['kind' => 'redis', 'group' => $rg];
        }

        $lines = [
            self::renderAnatomyStrip($p, $cols),
            UiBox::rule($cols),
        ];

        $wsH = max(12, $height - 2);
        $topH = max(5, min(13, (int) round($wsH * 0.44), max(5, $wsH - 7)));
        $bottomH = max(6, $wsH - $topH - 1); // 1 row for horizontal divider

        $count = \count($entries);
        $listH = max(2, $topH - 2); // 1 header + 1 col header
        $state->sqlCursor = $count > 0 ? max(0, min($state->sqlCursor, $count - 1)) : 0;
        $state->sqlScroll = max(0, min($state->sqlScroll, max(0, $count - $listH)));
        if ($state->sqlCursor < $state->sqlScroll) {
            $state->sqlScroll = $state->sqlCursor;
        } elseif ($state->sqlCursor >= $state->sqlScroll + $listH) {
            $state->sqlScroll = $state->sqlCursor - $listH + 1;
        }

        $n1 = $p->nPlusOneCount() + $p->httpNPlusOneCount() + $p->redisLoopCount();
        $rightStatus = Ansi::style($n1 > 0 ? Theme::RED : Theme::GREEN, Theme::BG, $n1 > 0).self::loopLabel($p, $n1);

        $ioParts = [];
        if ($p->totalSql > 0) {
            $ioParts[] = sprintf('%d sql (%s)', $p->totalSql, Format::ns($p->totalSqlNs));
        }
        if ($p->totalHttp > 0) {
            $ioParts[] = sprintf('%d http (%s)', $p->totalHttp, Format::ns($p->httpWallNs()));
        }
        if ($p->totalRedis > 0) {
            $ioParts[] = sprintf('%d redis (%s)', $p->totalRedis, Format::ns($p->totalRedisNs));
        }
        if (\count($ioParts) > 1) {
            $headerTitle = 'I/O · '.implode(' · ', $ioParts);
        } elseif ($p->totalRedis > 0) {
            $headerTitle = sprintf(
                'Redis · %d groups · %s calls · %s',
                \count($p->redisGroups()),
                Format::count($p->totalRedis),
                Format::ns($p->totalRedisNs),
            );
        } elseif ($p->totalHttp > 0) {
            $headerTitle = sprintf(
                'Outgoing HTTP · %d endpoints · %d reqs · %s',
                \count($p->httpGroups()),
                $p->totalHttp,
                Format::ns($p->httpWallNs()),
            );
        } else {
            $headerTitle = sprintf(
                'SQL Queries · %d unique · %s total · %s',
                \count($p->sqlGroups()),
                Format::count($p->totalSql),
                Format::ns($p->totalSqlNs),
            );
        }

        $lines[] = UiBox::sectionHeader($headerTitle, $cols, null, Theme::TEXT_BRIGHT, $rightStatus);

        $showAvg = $cols >= 94;
        $locW = $showAvg ? min(26, max(18, intdiv($cols, 5))) : min(20, max(15, intdiv($cols, 4)));
        $fixedW = 2 + 4 + 1 + 6 + 1 + 9 + ($showAvg ? 1 + 9 : 0) + 1 + 6 + 1 + $locW + 1;
        $stmtW = max(14, $cols - $fixedW);
        $duration = max(1, $p->durationNs());

        $lines[] = Ansi::style(Theme::SUBTLE, Theme::BG, true)
            .'  '.Ansi::pad('Flag', 4)
            .' '.sprintf('%6s', 'Count')
            .' '.sprintf('%9s', 'Total')
            .($showAvg ? ' '.sprintf('%9s', 'Avg') : '')
            .' '.sprintf('%6s', 'Share')
            .' '.Ansi::pad('Location', $locW)
            .' '.Ansi::pad(($p->totalHttp > 0 || $p->totalRedis > 0) ? 'Query / Operation' : 'Normalized SQL', $stmtW);

        if (0 === $count) {
            $lines[] = '  '.Ansi::style(Theme::MUTED, Theme::BG).('' === $query ? 'No SQL, HTTP, or Redis calls captured.' : 'No matches.');
            for ($i = 1; $i < $listH; $i++) {
                $lines[] = '';
            }
        } else {
            for ($i = 0; $i < $listH; $i++) {
                $idx = $state->sqlScroll + $i;
                if (!isset($entries[$idx])) {
                    $lines[] = '';
                    continue;
                }
                $entry = $entries[$idx];
                $sel = ($idx === $state->sqlCursor);
                $rowBg = $sel ? Theme::SELECT_BG : Theme::BG;
                $gutter = $sel ? Ansi::style(Theme::BRAND, $rowBg, true).'▌' : Ansi::bgRgb($rowBg).' ';
                $textColor = $sel ? Theme::TEXT_BRIGHT : Theme::TEXT;
                $secColor = $sel ? Theme::TEXT : Theme::MUTED;

                if ('sql' === $entry['kind']) {
                    /** @var SqlGroup $g */
                    $g = $entry['group'];
                    [$flag, $flagColor] = match (true) {
                        SqlGroup::SEVERITY_N_PLUS_ONE === $g->severity && $g->identicalRaw => ['DUP ', Theme::RED],
                        SqlGroup::SEVERITY_N_PLUS_ONE === $g->severity => ['N+1 ', Theme::RED],
                        SqlGroup::SEVERITY_SLOW === $g->severity => ['SLOW', Theme::AMBER],
                        SqlGroup::SEVERITY_DUP === $g->severity => ['DUP ', Theme::PURPLE],
                        default => ['OK  ', Theme::GREEN],
                    };
                    $isHot = SqlGroup::SEVERITY_N_PLUS_ONE === $g->severity;
                    $locColor = $sel ? Theme::TEXT_BRIGHT : Theme::TEAL;
                    $cnt = $g->count;
                    $totNs = $g->totalNs;
                    $avgNs = $g->avgNs();
                    $locStr = $g->tableLocation();
                    $stmtStr = ($g->async ? 'async ' : '').$g->normalizedSql;
                } elseif ('http' === $entry['kind']) {
                    /** @var HttpGroup $hg */
                    $hg = $entry['group'];
                    [$flag, $flagColor] = match ($hg->severity) {
                        HttpGroup::SEVERITY_N_PLUS_ONE => ['LOOP', Theme::RED],
                        HttpGroup::SEVERITY_SLOW => ['SLOW', Theme::AMBER],
                        default => ['HTTP', Theme::HTTP],
                    };
                    $isHot = HttpGroup::SEVERITY_N_PLUS_ONE === $hg->severity;
                    $locColor = $sel ? Theme::TEXT_BRIGHT : Theme::HTTP;
                    $cnt = $hg->count;
                    $totNs = $hg->wallNs();
                    $avgNs = $hg->avgNs();
                    $locStr = $hg->tableLocation();
                    $stmtStr = $hg->normalizedUrl;
                } else {
                    /** @var RedisGroup $rg */
                    $rg = $entry['group'];
                    [$flag, $flagColor] = match (true) {
                        RedisGroup::SEVERITY_LOOP === $rg->severity => ['LOOP', Theme::RED],
                        RedisGroup::SEVERITY_FAIL === $rg->severity => ['FAIL', Theme::RED],
                        RedisGroup::SEVERITY_SLOW === $rg->severity => ['SLOW', Theme::AMBER],
                        'pipeline' === $rg->mode => ['PIPE', Theme::GREEN],
                        'multi' === $rg->mode => ['MLTI', Theme::PURPLE],
                        default => ['RDS ', Theme::AMBER],
                    };
                    $isHot = RedisGroup::SEVERITY_LOOP === $rg->severity || RedisGroup::SEVERITY_FAIL === $rg->severity;
                    $locColor = $sel ? Theme::TEXT_BRIGHT : Theme::AMBER;
                    $cnt = $rg->count;
                    $totNs = $rg->totalNs;
                    $avgNs = $rg->avgNs();
                    $locStr = $rg->tableLocation();
                    $stmtStr = $rg->summaryLabel();
                }

                $lines[] = $gutter.' '
                    .Ansi::style($flagColor, $rowBg, true).$flag
                    .' '.Ansi::style($isHot ? Theme::RED : $textColor, $rowBg, $sel || $isHot).sprintf('%5dx', $cnt)
                    .' '.Ansi::style($textColor, $rowBg, $sel).sprintf('%9s', Format::ns($totNs))
                    .($showAvg ? ' '.Ansi::style($secColor, $rowBg).sprintf('%9s', Format::ns($avgNs)) : '')
                    .' '.Ansi::style($secColor, $rowBg).sprintf('%6s', Format::pct($totNs, $duration))
                    .' '.Ansi::style($locColor, $rowBg).Ansi::pad(Format::truncate($locStr, $locW), $locW)
                    .' '.Ansi::style($sel ? Theme::TEXT_BRIGHT : Theme::MUTED, $rowBg).Ansi::pad(Format::truncate($stmtStr, $stmtW), $stmtW);
            }
        }

        $lines[] = UiBox::rule($cols);

        $leftW = min($cols - 31, max(40, (int) round(($cols - 3) * 0.55)));
        $rightW = $cols - 3 - $leftW;
        $selected = $entries[$state->sqlCursor] ?? null;

        if (null === $selected) {
            return array_merge($lines, UiBox::vsplit(
                [UiBox::sectionHeader('Details', $leftW)],
                $leftW,
                [UiBox::sectionHeader('Source', $rightW)],
                $rightW,
                $bottomH,
            ));
        }

        $compactBottom = $bottomH <= 11;
        if ('sql' === $selected['kind']) {
            /** @var SqlGroup $g */
            $g = $selected['group'];
            $srcFile = $g->sourceFile();
            $srcLine = $g->sourceLine();
            $locTag = '' !== $srcFile ? basename($srcFile).($srcLine > 0 ? ':'.$srcLine : '') : $g->displayCaller();
            $pattern = match (true) {
                SqlGroup::SEVERITY_N_PLUS_ONE === $g->severity && $g->identicalRaw => sprintf('identical query repeated %dx', $g->count),
                SqlGroup::SEVERITY_N_PLUS_ONE === $g->severity => sprintf('N+1 loop (%dx from same callsite)', $g->count),
                SqlGroup::SEVERITY_DUP === $g->severity => sprintf('duplicate (%dx)', $g->count),
                SqlGroup::SEVERITY_SLOW === $g->severity => 'slow (>10ms)',
                default => 'ok',
            };

            $title = '' !== $g->driver ? 'SQL · '.$g->driver : 'SQL Details';
            if ($g->async) {
                $title .= ' · async send';
            }
            $detailRows = [
                UiBox::sectionHeader($title, $leftW, Format::truncate($locTag, max(8, $leftW - Format::strLen($title) - 4)), Theme::TEXT_BRIGHT),
            ];
            $detailRows = array_merge($detailRows, self::renderMetricGrid([
                [$g->async ? 'Sends' : 'Executions', Format::count($g->count).'x'],
                [$g->async ? 'Total send' : 'Total SQL', Format::ns($g->totalNs).' ('.Format::pct($g->totalNs, $duration).')'],
                [$g->async ? 'Avg send' : 'Avg Query', Format::ns($g->avgNs())],
                [$g->async ? 'Max send' : 'Max Query', Format::ns($g->maxNs)],
            ], $leftW, $compactBottom));
            $detailRows[] = Ansi::style(Theme::MUTED, Theme::BG).'Caller   '
                .Ansi::style(Theme::TEAL, Theme::BG, true).Format::truncate($g->displayCaller(), max(10, $leftW - 9));
            $detailRows[] = Ansi::style(Theme::MUTED, Theme::BG).'Pattern  '
                .Ansi::style(SqlGroup::SEVERITY_N_PLUS_ONE === $g->severity ? Theme::RED : Theme::TEXT, Theme::BG).Format::truncate($pattern, max(10, $leftW - 9));
            $dtorNote = $p->sqlGroupDtorSummary($g);
            if (null !== $dtorNote) {
                $dtorW = max(10, $leftW - 9);
                $dtorLines = Ansi::wrapText($dtorNote, $dtorW, $compactBottom ? 1 : 2);
                foreach ($dtorLines as $idx => $dl) {
                    $prefix = 0 === $idx ? 'Destruct ' : '         ';
                    $detailRows[] = Ansi::style(Theme::MUTED, Theme::BG).$prefix
                        .Ansi::style(Theme::AMBER, Theme::BG).Format::truncate($dl, $dtorW);
                }
            }

            if (!$compactBottom && \count($detailRows) + 3 <= $bottomH) {
                $detailRows[] = '';
            }
            $sqlBudget = max(1, $bottomH - \count($detailRows) - 1);
            $detailRows[] = UiBox::sectionHeader('Normalized SQL', $leftW);
            foreach (Ansi::wrapText($g->normalizedSql, $leftW, $sqlBudget) as $sqlLine) {
                $detailRows[] = Syntax::sqlLine($sqlLine, Theme::BG);
            }

            $srcRows = array_merge(
                [UiBox::sectionHeader('Source', $rightW, $locTag)],
                self::renderSourceBlock(
                    $srcFile,
                    $srcLine,
                    $rightW,
                    max(1, $bottomH - 1),
                    SqlGroup::SEVERITY_N_PLUS_ONE === $g->severity ? Theme::HOT_LINE_BG : Theme::HOT_LINE_AMBER_BG,
                ),
            );
        } elseif ('http' === $selected['kind']) {
            /** @var HttpGroup $hg */
            $hg = $selected['group'];
            $locTag = $hg->tableLocation();
            $pattern = match ($hg->severity) {
                HttpGroup::SEVERITY_N_PLUS_ONE => sprintf('HTTP loop (%dx)', $hg->count),
                HttpGroup::SEVERITY_SLOW => 'slow HTTP (>100ms)',
                default => 'ok',
            };

            $detailRows = [
                UiBox::sectionHeader('HTTP Details', $leftW, $locTag, Theme::TEXT_BRIGHT),
            ];
            $detailRows = array_merge($detailRows, self::renderMetricGrid([
                ['Requests', Format::count($hg->count).'x'],
                ['HTTP time', Format::ns($hg->wallNs()).' ('.Format::pct($hg->wallNs(), $duration).')'],
                ['Avg Req', Format::ns($hg->avgNs())],
                ['Max Req', Format::ns($hg->maxNs)],
            ], $leftW, $compactBottom));
            $detailRows[] = Ansi::style(Theme::MUTED, Theme::BG).'Caller   '
                .Ansi::style(Theme::HTTP, Theme::BG, true).Format::truncate($hg->displayCaller(), max(10, $leftW - 9));
            $detailRows[] = Ansi::style(Theme::MUTED, Theme::BG).'Pattern  '
                .Ansi::style(HttpGroup::SEVERITY_N_PLUS_ONE === $hg->severity ? Theme::RED : Theme::TEXT, Theme::BG).Format::truncate($pattern, max(10, $leftW - 9));

            if (!$compactBottom && \count($detailRows) + 3 <= $bottomH) {
                $detailRows[] = '';
            }
            $urlBudget = max(1, $bottomH - \count($detailRows) - 1);
            $detailRows[] = UiBox::sectionHeader('Endpoint', $leftW);
            foreach (Ansi::wrapText($hg->normalizedUrl, $leftW, $urlBudget) as $uLine) {
                $detailRows[] = Ansi::style(Theme::HTTP, Theme::BG).$uLine;
            }

            $srcRows = array_merge(
                [UiBox::sectionHeader('Source', $rightW, $locTag)],
                self::renderSourceBlock(
                    $hg->file,
                    $hg->line,
                    $rightW,
                    max(1, $bottomH - 1),
                    HttpGroup::SEVERITY_N_PLUS_ONE === $hg->severity ? Theme::HOT_LINE_BG : Theme::HOT_LINE_AMBER_BG,
                ),
            );
        } else {
            /** @var RedisGroup $rg */
            $rg = $selected['group'];
            $locTag = $rg->tableLocation();
            $pattern = match (true) {
                RedisGroup::SEVERITY_LOOP === $rg->severity => sprintf('direct Redis loop (%dx)', $rg->count),
                $rg->discarded => 'discarded batch',
                $rg->failed => 'failed execution',
                RedisGroup::SEVERITY_SLOW === $rg->severity => 'slow Redis (>10ms)',
                'pipeline' === $rg->mode => 'pipelined batch',
                'multi' === $rg->mode => 'MULTI/EXEC transaction',
                default => 'direct command',
            };

            $title = 'Redis · '.$rg->mode;
            $detailRows = [
                UiBox::sectionHeader($title, $leftW, Format::truncate($locTag, max(8, $leftW - Format::strLen($title) - 4)), Theme::TEXT_BRIGHT),
            ];
            $detailRows = array_merge($detailRows, self::renderMetricGrid([
                ['Calls', Format::count($rg->count).'x ('.Format::count($rg->totalCmds).' cmds)'],
                ['Client', Format::ns($rg->totalNs).' ('.Format::pct($rg->totalNs, $duration).')'],
                ['Keys', Format::count($rg->totalKeys)],
                ['Avg / Max', Format::ns($rg->avgNs()).' / '.Format::ns($rg->maxNs)],
            ], $leftW, $compactBottom));
            $detailRows[] = Ansi::style(Theme::MUTED, Theme::BG).'Caller   '
                .Ansi::style(Theme::AMBER, Theme::BG, true).Format::truncate($rg->displayCaller(), max(10, $leftW - 9));
            $detailRows[] = Ansi::style(Theme::MUTED, Theme::BG).'Pattern  '
                .Ansi::style(RedisGroup::SEVERITY_LOOP === $rg->severity || RedisGroup::SEVERITY_FAIL === $rg->severity ? Theme::RED : Theme::TEXT, Theme::BG).Format::truncate($pattern, max(10, $leftW - 9));
            $dtorNote = $p->redisGroupDtorSummary($rg);
            if (null !== $dtorNote) {
                $dtorW = max(10, $leftW - 9);
                $dtorLines = Ansi::wrapText($dtorNote, $dtorW, $compactBottom ? 1 : 2);
                foreach ($dtorLines as $idx => $dl) {
                    $prefix = 0 === $idx ? 'Destruct ' : '         ';
                    $detailRows[] = Ansi::style(Theme::MUTED, Theme::BG).$prefix
                        .Ansi::style(Theme::AMBER, Theme::BG).Format::truncate($dl, $dtorW);
                }
            }

            if (!$compactBottom && \count($detailRows) + 3 <= $bottomH) {
                $detailRows[] = '';
            }
            $opBudget = max(1, $bottomH - \count($detailRows) - 1);
            $detailRows[] = UiBox::sectionHeader('Operation', $leftW);
            foreach (Ansi::wrapText($rg->summaryLabel(), $leftW, $opBudget) as $opLine) {
                $detailRows[] = Ansi::style(Theme::AMBER, Theme::BG).$opLine;
            }

            $srcRows = array_merge(
                [UiBox::sectionHeader('Source', $rightW, $locTag)],
                self::renderSourceBlock(
                    $rg->file,
                    $rg->line,
                    $rightW,
                    max(1, $bottomH - 1),
                    RedisGroup::SEVERITY_LOOP === $rg->severity || RedisGroup::SEVERITY_FAIL === $rg->severity ? Theme::HOT_LINE_BG : Theme::HOT_LINE_AMBER_BG,
                ),
            );
        }

        return array_merge($lines, UiBox::vsplit($detailRows, $leftW, $srcRows, $rightW, $bottomH));
    }

    /** @return list<string> */
    private static function renderDiff(AppState $state, int $cols, int $height): array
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
            Ansi::style(Theme::MUTED, Theme::BG).'sql '.Ansi::style($a->totalSql <= $b->totalSql ? Theme::GREEN : Theme::RED, Theme::BG, true).self::compactCount($b->totalSql).' → '.self::compactCount($a->totalSql),
            Ansi::style(Theme::MUTED, Theme::BG).'peak '.Ansi::style($a->peakMemBytes <= $b->peakMemBytes ? Theme::GREEN : Theme::RED, Theme::BG).self::compactBytes($b->peakMemBytes).' → '.self::compactBytes($a->peakMemBytes),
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

        $lines = [
            Ansi::fitAnsi($strip, $cols, Theme::BG),
            null === $diff->tracingNote
                ? UiBox::rule($cols)
                : Ansi::fitAnsi(Ansi::style(Theme::AMBER, Theme::BG).$diff->tracingNote, $cols, Theme::BG),
        ];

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
            $gutter = $sel ? Ansi::style(Theme::BRAND, $rowBg, true).'▌' : Ansi::bgRgb($rowBg).' ';

            $dNs = $fn->selfDeltaNs();
            $dAlloc = $fn->allocDelta();
            $deltaColor = $dNs < -5_000 ? Theme::GREEN : ($dNs > 5_000 ? Theme::RED : ($sel ? Theme::TEXT : Theme::MUTED));
            $allocColor = $dAlloc < -1024 ? Theme::GREEN : ($dAlloc > 1024 ? Theme::RED : ($sel ? Theme::TEXT : Theme::MUTED));
            $callsStr = self::compactCount($fn->beforeCalls).'→'.self::compactCount($fn->afterCalls);
            $allocStr = $compactDiff
                ? self::compactSignedBytes($dAlloc)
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

    private static function renderFooter(AppState $state, int $cols): string
    {
        $bg = Theme::BAR_BG;

        if ($state->searching) {
            $line = Ansi::style(Theme::BRAND, $bg, true).' / '
                .Ansi::style(Theme::TEXT_BRIGHT, $bg).$state->searchQuery
                .Ansi::style(Theme::BRAND, $bg).'▌'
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
    private static function renderMetricGrid(array $pairs, int $width, bool $compactRows = false): array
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
    private static function renderSourceBlock(string $file, int $line, int $width, int $maxRows, array $highlightBg): array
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
            $bg = $isHot ? $highlightBg : Theme::BG;
            $marker = $isHot ? Ansi::style(Theme::BRAND, $bg, true).'▸' : Ansi::bgRgb($bg).' ';
            $lnStr = sprintf('%4d', $entry['line']);
            $code = Format::truncate($entry['code'], $codeW);

            $rows[] = $marker
                .Ansi::style($isHot ? Theme::TEXT_BRIGHT : Theme::SUBTLE, $bg, $isHot).$lnStr
                .Ansi::style(Theme::BORDER, $bg).' │ '
                .Syntax::phpLine($code, $bg);
        }

        return $rows;
    }

    private static function renderScaleRuler(int $width): string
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

    private static function renderFlameLegend(bool $isMem, int $width): string
    {
        $items = $isMem
            ? [
                [[116, 78, 156], 'alloc'],
                [[58, 58, 64], 'vendor'],
                [[42, 108, 104], 'sql'],
                [[120, 82, 148], 'gc'],
                [Theme::BRAND, 'selected'],
            ]
            : [
                [[156, 84, 46], 'app'],
                [[58, 58, 64], 'vendor'],
                [[42, 108, 104], 'sql'],
                [[56, 98, 134], 'http'],
                [[120, 82, 148], 'gc'],
                [[142, 112, 48], 'cmp'],
                [[56, 78, 110], 'php'],
            ];

        $out = '';
        foreach ($items as [$rgb, $lbl]) {
            $out .= Ansi::style($rgb, Theme::BG).'■ '.Ansi::style(Theme::MUTED, Theme::BG).$lbl.'  ';
        }

        return Ansi::fitAnsi($out, $width, Theme::BG);
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function diagColor(string $kind): array
    {
        return match ($kind) {
            Diagnostic::KIND_N_PLUS_ONE, Diagnostic::KIND_SQL_DUP, Diagnostic::KIND_TX_HTTP => Theme::RED,
            Diagnostic::KIND_SQL_SLOW => Theme::TEAL,
            Diagnostic::KIND_HTTP, Diagnostic::KIND_HTTP_SEQ => Theme::HTTP,
            Diagnostic::KIND_REDIS, Diagnostic::KIND_SESSION, Diagnostic::KIND_COMPILE => Theme::AMBER,
            Diagnostic::KIND_GC, Diagnostic::KIND_MEMORY => Theme::PURPLE,
            default => Theme::BRAND,
        };
    }

    private static function funcSortMetric(FunctionStat $f, string $sortBy): int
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

    private static function tableSymbol(string $name, int $max): string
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

    private static function compactCount(int $n): string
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

    private static function loopLabel(Profile $p, int $count): string
    {
        return $count.' '.(($p->totalHttp > 0 || $p->totalRedis > 0) ? (1 === $count ? 'loop' : 'loops') : 'N+1');
    }

    private static function compactBytes(int $b): string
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

    private static function compactSignedBytes(int $b): string
    {
        if (0 === $b) {
            return '0B';
        }

        return ($b > 0 ? '+' : '').self::compactBytes($b);
    }
}
