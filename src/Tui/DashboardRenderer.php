<?php

declare(strict_types=1);

namespace ZendTop\Tui;

use ZendTop\Format;
use ZendTop\Profile\CallNode;
use ZendTop\Profile\Diagnostic;
use ZendTop\Profile\FunctionStat;
use ZendTop\Profile\SourceSnippet;
use ZendTop\Profile\SqlGroup;

final class DashboardRenderer
{
    public static function renderFrame(AppState $state, int $cols, int $rows, bool $clearScreen = false): string
    {
        $cols = max(1, $cols);
        $rows = max(1, $rows);

        $out = "\e[?2026h".($clearScreen ? "\e[2J" : '')."\e[H".Ansi::style(Theme::TEXT, Theme::BG);
        if ($cols < 80 || $rows < 22) {
            return $out.self::renderTooSmall($cols, $rows)."\e[J".Ansi::RESET."\e[?2026l";
        }

        $lines = [];

        // Row 1: Unified top navigation bar
        $lines[] = self::renderTopBar($state, $cols);

        // Body with 1-cell left & right canvas margins for clean breathing room
        $bodyHeight = $rows - 2; // 1 top bar + 1 bottom bar
        $innerCols = $cols - 2;
        $margin = Ansi::bgRgb(Theme::BG).' '.Ansi::RESET;

        $bodyLines = match ($state->tab) {
            AppState::TAB_FLAME => self::renderFlamegraph($state, $innerCols, $bodyHeight),
            AppState::TAB_SQL => self::renderSql($state, $innerCols, $bodyHeight),
            AppState::TAB_DIFF => self::renderDiff($state, $innerCols, $bodyHeight),
            default => self::renderOverview($state, $innerCols, $bodyHeight),
        };

        for ($i = 0; $i < $bodyHeight; $i++) {
            $row = $bodyLines[$i] ?? '';
            $lines[] = $margin.Ansi::fitAnsi($row, $innerCols, Theme::BG).$margin;
        }

        // Last row: Context-sensitive footer bar
        $lines[] = self::renderFooter($state, $cols);

        foreach ($lines as $idx => $line) {
            $rowNum = $idx + 1;
            $out .= "\e[{$rowNum};1H".$line.Ansi::bgRgb(Theme::BG)."\e[K";
        }

        return $out.Ansi::bgRgb(Theme::BG)."\e[J".Ansi::RESET."\e[?2026l";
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
                $text = str_repeat(' ', $pad).Ansi::style(Theme::AMBER, Theme::BG, true).$t;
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
        $n1 = $p->nPlusOneCount();

        $left = Ansi::style(Theme::BRAND, $bg, true).' ◆ zendtop '
            .Ansi::style(Theme::BORDER, $bg).'│ ';

        $tabs = [
            AppState::TAB_OVERVIEW => ['1', 'Overview', null],
            AppState::TAB_FLAME => ['2', 'Flamegraph', null],
            AppState::TAB_SQL => ['3', 'SQL', $n1 > 0 ? (string) $n1 : null],
        ];
        if (null !== $state->diff) {
            $tabs[AppState::TAB_DIFF] = ['4', 'Diff', null];
        }

        foreach ($tabs as $id => [$num, $label, $badge]) {
            $active = ($state->tab === $id);
            if ($active) {
                $tabBg = Theme::SELECT_BG;
                $left .= Ansi::style(Theme::ACCENT, $tabBg, true).' ● '
                    .Ansi::style(Theme::TEXT_BRIGHT, $tabBg, true).$label.' ';
                if (null !== $badge) {
                    $left .= Ansi::style(Theme::PILL_RED_FG, Theme::PILL_RED_BG, true).' '.$badge.' ';
                    $left .= Ansi::bgRgb($tabBg).' ';
                }
                $left .= Ansi::bgRgb($bg).' ';
            } else {
                $left .= Ansi::style(Theme::SUBTLE, $bg).' '.$num.' '
                    .Ansi::style(Theme::MUTED, $bg).$label;
                if (null !== $badge) {
                    $left .= ' '.Ansi::style(Theme::RED, $bg, true).'('.$badge.')';
                }
                $left .= Ansi::style(Theme::MUTED, $bg).'  ';
            }
        }

        $searchPart = '' !== $state->searchQuery
            ? Ansi::style(Theme::ACCENT, Theme::PILL_BLUE_BG, true).' /'.Format::truncate($state->searchQuery, 14).' '.Ansi::bgRgb($bg).' '
            : '';

        $script = $p->displayScript();
        $meta = ' · PHP '.$p->phpVersion.' · '.$state->backendName;
        $right = $searchPart.Ansi::style(Theme::TEXT, $bg).$script.Ansi::style(Theme::MUTED, $bg).$meta.' ';

        $leftLen = Ansi::visibleLen($left);
        $rightLen = Ansi::visibleLen($right);

        if ($leftLen + $rightLen + 1 > $cols) {
            $right = $searchPart.Ansi::style(Theme::TEXT, $bg).$script.Ansi::style(Theme::MUTED, $bg).' · PHP '.$p->phpVersion.' ';
            $rightLen = Ansi::visibleLen($right);
        }
        if ($leftLen + $rightLen + 1 > $cols) {
            $right = $searchPart.Ansi::style(Theme::TEXT, $bg).$script.' ';
            $rightLen = Ansi::visibleLen($right);
        }

        $gap = max(1, $cols - $leftLen - $rightLen);

        return Ansi::fitAnsi($left.Ansi::bgRgb($bg).str_repeat(' ', $gap).$right, $cols, $bg);
    }

    /** @return list<string> */
    private static function renderOverview(AppState $state, int $cols, int $height): array
    {
        $p = $state->profile;
        $totalWall = max(1, $p->wallNs);
        $sqlPct = ($p->totalSqlNs / $totalWall) * 100.0;
        $phpPct = max(0.0, 100.0 - $sqlPct);
        $n1 = $p->nPlusOneCount();
        $diagnostics = $p->diagnostics();

        // 1. Top KPI strip (4 rounded cards, height 4)
        $cardWidths = UiBox::splitWidths($cols, 4, 1);
        $narrowCards = $cardWidths[0] <= 21;
        $wallColor = $p->wallNs >= 20_000_000 ? Theme::AMBER : Theme::TEXT_BRIGHT;
        $diagColor = $n1 > 0 ? Theme::RED : ([] !== $diagnostics ? Theme::AMBER : Theme::GREEN);
        $diagHeadline = $n1 > 0
            ? sprintf('%d N+1 %s', $n1, 1 === $n1 ? 'loop' : 'loops')
            : ([] !== $diagnostics ? sprintf('%d %s', \count($diagnostics), 1 === \count($diagnostics) ? 'finding' : 'findings') : 'All clear');
        $diagSub = [] !== $diagnostics
            ? ($narrowCards ? sprintf('%d · Enter open', \count($diagnostics)) : sprintf('%d found · Enter open', \count($diagnostics)))
            : 'No issues found';

        $wallSub = $narrowCards
            ? sprintf('%.0f%% PHP %.0f%% SQL', $phpPct, $sqlPct)
            : sprintf('%.0f%% PHP · %.0f%% SQL', $phpPct, $sqlPct);
        $memSub = $narrowCards
            ? sprintf('%s · %s', self::compactBytes($p->totalMetric('memory')), self::compactCount($p->totalCalls))
            : sprintf('%s · %s calls', self::compactBytes($p->totalMetric('memory')), self::compactCount($p->totalCalls));
        $sqlSub = $narrowCards
            ? sprintf('%s · %d uniq', Format::ns($p->totalSqlNs), \count($p->sqlGroups()))
            : sprintf('%s · %d unique', Format::ns($p->totalSqlNs), \count($p->sqlGroups()));

        $cards = [
            self::kpiCard('Wall Time', Format::ns($p->wallNs), $wallSub, $wallColor, $cardWidths[0]),
            self::kpiCard('Peak Memory', Format::bytes($p->peakMemBytes), $memSub, Theme::PURPLE, $cardWidths[1]),
            self::kpiCard('SQL Queries', sprintf('%s queries', Format::count($p->totalSql)), $sqlSub, Theme::TEAL, $cardWidths[2]),
            self::kpiCard('Diagnostics', $diagHeadline, $diagSub, $diagColor, $cardWidths[3], $n1 > 0 ? [95, 42, 48] : Theme::BORDER),
        ];
        $lines = UiBox::hstack($cards, 1);

        // 2. Main Split Workspace
        $mainHeight = max(10, $height - 4);
        $leftW = min($cols - 33, max(42, (int) round(($cols - 1) * 0.55)));
        $rightW = $cols - 1 - $leftW;

        // Build filtered functions list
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

        // Unified cursor: 0..(diagCount-1) in Diagnostics, then diagCount.. in Top Functions
        $diagList = '' === $query ? $diagnostics : [];
        $diagCount = \count($diagList);
        $totalItems = $diagCount + \count($funcs);
        $state->overviewCursor = $totalItems > 0 ? max(0, min($state->overviewCursor, $totalItems - 1)) : 0;

        $selectedDiag = $state->overviewCursor < $diagCount ? $diagList[$state->overviewCursor] : null;
        $selectedFuncIdx = null === $selectedDiag ? ($state->overviewCursor - $diagCount) : -1;
        $selectedFunc = $selectedFuncIdx >= 0 ? ($funcs[$selectedFuncIdx] ?? null) : null;

        // Left Top: Diagnostics box (compact, exact fit)
        $leftPanels = [];
        $diagBoxH = $diagCount > 0 ? min(8, $diagCount + 2, max(4, $mainHeight - 6)) : 0;
        if ($diagBoxH > 0) {
            $diagInnerW = $leftW - 2;
            $diagRows = [];
            foreach ($diagList as $idx => $d) {
                $sel = ($idx === $state->overviewCursor);
                $rowBg = $sel ? Theme::SELECT_BG : Theme::BG;
                $gutter = $sel ? Ansi::style(Theme::ACCENT, $rowBg, true).'┃' : Ansi::style(Theme::BG, $rowBg).' ';
                [$pillFg, $pillBg] = self::diagPillColors($d->kind);
                $pill = Ansi::style($pillFg, $pillBg, true).' '.Ansi::pad($d->badge, 3).' '.Ansi::bgRgb($rowBg);
                $impactW = min(16, max(10, Format::strLen($d->impact) + 1));
                $titleW = max(10, $diagInnerW - 1 - 1 - 5 - 1 - $impactW - 1);
                $titleColor = $sel ? Theme::TEXT_BRIGHT : Theme::TEXT;
                $impactColor = match ($d->kind) {
                    Diagnostic::KIND_N_PLUS_ONE => Theme::RED,
                    Diagnostic::KIND_MEMORY => Theme::PURPLE,
                    default => Theme::AMBER,
                };
                $diagRows[] = $gutter.' '.$pill.' '
                    .Ansi::style($titleColor, $rowBg, $sel).Ansi::pad(Format::truncate($d->title, $titleW), $titleW)
                    .' '.Ansi::style($impactColor, $rowBg, true).sprintf('%'.$impactW.'s', Format::truncate($d->impact, $impactW));
            }
            $leftPanels = UiBox::render(
                sprintf('Diagnostics (%d)', $diagCount),
                $diagRows,
                $leftW,
                $diagBoxH,
                null !== $selectedDiag ? Theme::BORDER_ACTIVE : Theme::BORDER,
                'Enter to open',
                Theme::BG,
                $n1 > 0 ? Theme::RED : Theme::AMBER,
            );
        }

        // Left Bottom: Top Functions box
        $funcBoxH = max(5, $mainHeight - $diagBoxH);
        $funcInnerW = $leftW - 2;
        $listRowsH = max(1, $funcBoxH - 3); // 2 border + 1 header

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

        $barW = $funcInnerW >= 48 ? ($funcInnerW >= 62 ? 8 : 5) : 0;
        $callsW = $funcInnerW >= 48 ? 6 : 5;
        $selfW = 8;
        $memW = 7;
        $fixedCols = 2 + 1 + $callsW + 1 + $selfW + ($barW > 0 ? 1 + $barW : 0) + 1 + $memW;
        $nameW = max(10, $funcInnerW - $fixedCols);

        $funcRows = [];
        $funcRows[] = Ansi::style(Theme::MUTED, Theme::BG, true)
            .'  '.Ansi::pad('Function', $nameW)
            .' '.sprintf('%'.$callsW.'s', 'Calls')
            .' '.sprintf('%'.$selfW.'s', 'Self')
            .($barW > 0 ? ' '.Ansi::pad('Share', $barW) : '')
            .' '.sprintf('%'.$memW.'s', 'Mem');

        $maxMetric = 1;
        foreach ($funcs as $f) {
            $v = self::funcSortMetric($f, $state->sortBy);
            if ($v > $maxMetric) {
                $maxMetric = $v;
            }
        }

        for ($i = 0; $i < $listRowsH; $i++) {
            $idx = $state->overviewFuncScroll + $i;
            if (!isset($funcs[$idx])) {
                $funcRows[] = '';
                continue;
            }
            $f = $funcs[$idx];
            $sel = ($idx === $selectedFuncIdx);
            $rowBg = $sel ? Theme::SELECT_BG : Theme::BG;
            $gutter = $sel ? Ansi::style(Theme::ACCENT, $rowBg, true).'┃' : Ansi::bgRgb($rowBg).' ';

            $metricVal = self::funcSortMetric($f, $state->sortBy);
            $ratio = $metricVal / $maxMetric;
            $isMemSort = str_contains($state->sortBy, 'alloc');
            $barColor = $isMemSort ? Theme::PURPLE : ($f->selfNs / $totalWall >= 0.20 ? Theme::RED : ($f->internal ? Theme::ACCENT : Theme::AMBER));

            $nameDisplay = str_starts_with($f->name, '{main:') ? '{main}' : $f->name;
            $nameColor = $sel ? Theme::TEXT_BRIGHT : ($f->internal ? Theme::MUTED : Theme::TEXT);

            $funcRows[] = $gutter.' '
                .Ansi::style($nameColor, $rowBg, $sel).Ansi::pad(Format::truncate($nameDisplay, $nameW), $nameW)
                .' '.Ansi::style($sel ? Theme::TEXT : Theme::MUTED, $rowBg).sprintf('%'.$callsW.'s', self::compactCount($f->calls))
                .' '.Ansi::style($f->selfNs / $totalWall >= 0.20 ? Theme::RED : ($sel ? Theme::TEXT_BRIGHT : Theme::TEXT), $rowBg, $sel).sprintf('%'.$selfW.'s', Format::ns($f->selfNs))
                .($barW > 0 ? ' '.Ansi::slimBar($ratio, $barW, $barColor, $rowBg) : '')
                .' '.Ansi::style($f->inclAlloc >= 1024 * 1024 ? Theme::PURPLE : ($sel ? Theme::TEXT : Theme::MUTED), $rowBg).sprintf('%'.$memW.'s', self::compactBytes($f->inclAlloc));
        }

        $funcPanel = UiBox::render(
            'Top Functions',
            $funcRows,
            $leftW,
            $funcBoxH,
            null !== $selectedFunc ? Theme::BORDER_ACTIVE : Theme::BORDER,
            ($state->hideVendor ? '[v] App Only · ' : '').'[s] '.$state->sortLabel(),
        );

        $leftCol = array_merge($leftPanels, $funcPanel);

        // Right Column: Live Inspector + PHP Source Preview
        $rightCol = self::renderOverviewInspector($state, $selectedDiag, $selectedFunc, $rightW, $mainHeight);

        return array_merge($lines, UiBox::hstack([$leftCol, $rightCol], 1));
    }

    /** @return list<string> */
    private static function renderOverviewInspector(
        AppState $state,
        ?Diagnostic $diag,
        ?FunctionStat $func,
        int $width,
        int $height,
    ): array {
        $innerW = $width - 2;
        $innerH = $height - 2;
        $rows = [];

        if (null !== $diag) {
            $compactH = $innerH <= 18;
            [$pFg, $pBg] = self::diagPillColors($diag->kind);
            $rows[] = ' '.Ansi::pill($diag->badge, $pFg, $pBg).Ansi::bgRgb(Theme::BG).' '
                .Ansi::style(Theme::TEXT_BRIGHT, Theme::BG, true).Format::truncate($diag->title, max(8, $innerW - 9));
            if (!$compactH) {
                $rows[] = '';
            }

            // Metrics grid (2-col on wide, compact 2-line paired summary on short+narrow screens)
            $pairs = [];
            foreach ($diag->metrics as $k => $v) {
                $pairs[] = [$k, $v];
            }
            $rows = array_merge($rows, self::renderMetricGrid($pairs, $innerW, $compactH));
            if (!$compactH) {
                $rows[] = '';
            }

            // Build footer sections with budgets guaranteed to fit strictly inside $innerH
            $sqlMaxLines = $compactH ? 2 : 3;
            $recMaxLines = $compactH ? 2 : 3;
            $footerLines = [];
            if (null !== $diag->sqlQuery) {
                $footerLines[] = UiBox::sectionDivider('Normalized SQL', $innerW);
                foreach (Ansi::wrapText($diag->sqlQuery, $innerW - 2, $sqlMaxLines) as $sqlLine) {
                    $footerLines[] = ' '.Syntax::sqlLine($sqlLine, Theme::BG);
                }
            } elseif ([] !== $diag->callPath) {
                $footerLines[] = UiBox::sectionDivider('Call Path', $innerW);
                $footerLines[] = ' '.Ansi::style(Theme::MUTED, Theme::BG).Format::truncate(implode(' › ', $diag->callPath), $innerW - 2);
            }
            $footerLines[] = UiBox::sectionDivider('Recommendation', $innerW);
            $adviceColor = Diagnostic::KIND_N_PLUS_ONE === $diag->kind ? Theme::AMBER : Theme::TEAL;
            foreach (Ansi::wrapText($diag->advice, $innerW - 2, $recMaxLines) as $aLine) {
                $footerLines[] = ' '.Ansi::style($adviceColor, Theme::BG).$aLine;
            }

            $srcAvail = $innerH - \count($rows) - \count($footerLines);
            if ($srcAvail >= 2) {
                $rows[] = UiBox::sectionDivider('Source · '.$diag->shortLocation(), $innerW);
                $rows = array_merge($rows, self::renderSourceBlock($diag->file, $diag->line, $innerW, $srcAvail - 1, Diagnostic::KIND_N_PLUS_ONE === $diag->kind ? Theme::HOT_LINE_BG : Theme::HOT_LINE_AMBER_BG));
            }
            $rows = array_merge($rows, $footerLines);

            return UiBox::render('Inspector', $rows, $width, $height, Theme::BORDER, $diag->shortLocation());
        }

        if (null !== $func) {
            $compactH = $innerH <= 18;
            $p = $state->profile;
            $totalWall = max(1, $p->wallNs);
            $node = $p->hottestNodeForFunc($func->id);
            $callPath = $p->callPathForNode($node);
            $badge = $func->internal ? 'PHP' : 'FN';
            $bFg = $func->internal ? Theme::PILL_BLUE_FG : Theme::PILL_TEAL_FG;
            $bBg = $func->internal ? Theme::PILL_BLUE_BG : Theme::PILL_TEAL_BG;

            $displayName = str_starts_with($func->name, '{main:') ? '{main}' : $func->name;
            $rows[] = ' '.Ansi::pill($badge, $bFg, $bBg).Ansi::bgRgb(Theme::BG).' '
                .Ansi::style(Theme::TEXT_BRIGHT, Theme::BG, true).Format::truncate($displayName, max(8, $innerW - 8));
            if (!$compactH) {
                $rows[] = '';
            }

            $rows = array_merge($rows, self::renderMetricGrid([
                ['Self Time', Format::ns($func->selfNs).' ('.Format::pct($func->selfNs, $totalWall).')'],
                ['Incl Time', Format::ns($func->inclNs).' ('.Format::pct($func->inclNs, $totalWall).')'],
                ['Self Mem', Format::bytes($func->selfAlloc)],
                ['Incl Mem', Format::bytes($func->inclAlloc)],
            ], $innerW, $compactH));
            if (!$compactH) {
                $rows[] = '';
            }

            // If internal function, show parent caller's source!
            $srcFile = $func->file;
            $srcLine = $func->line;
            $srcTitle = $func->shortLocation();
            if (($func->internal || '' === $srcFile) && null !== $node && $node->parentId >= 0) {
                $parent = $p->nodes[$node->parentId] ?? null;
                if (null !== $parent && '' !== $parent->func->file) {
                    $srcFile = $parent->func->file;
                    $srcLine = $parent->func->line;
                    $srcTitle = 'Caller · '.$parent->func->shortLocation();
                }
            }

            $footerLines = [];
            if ([] !== $callPath) {
                $footerLines[] = UiBox::sectionDivider('Call Path', $innerW);
                $maxPathFrames = $compactH ? 3 : 4;
                $shown = \array_slice($callPath, -$maxPathFrames);
                foreach ($shown as $depth => $frameName) {
                    $indent = str_repeat('  ', $depth);
                    $prefix = 0 === $depth ? '● ' : '└─ ';
                    $isLast = ($depth === \count($shown) - 1);
                    $footerLines[] = ' '.Ansi::style($isLast ? Theme::ACCENT : Theme::MUTED, Theme::BG, $isLast)
                        .Format::truncate($indent.$prefix.$frameName, $innerW - 2);
                }
            }

            $srcAvail = $innerH - \count($rows) - \count($footerLines);
            if ($srcAvail >= 2) {
                $rows[] = UiBox::sectionDivider('Source · '.$srcTitle, $innerW);
                $rows = array_merge($rows, self::renderSourceBlock($srcFile, $srcLine, $innerW, $srcAvail - 1, Theme::HOT_LINE_AMBER_BG));
            }
            $rows = array_merge($rows, $footerLines);

            return UiBox::render('Inspector', $rows, $width, $height, Theme::BORDER, $func->shortLocation());
        }

        $rows[] = Ansi::style(Theme::MUTED, Theme::BG).' No matching functions for current filter.';

        return UiBox::render('Inspector', $rows, $width, $height, Theme::BORDER);
    }

    /** @return list<string> */
    private static function renderFlamegraph(AppState $state, int $cols, int $height): array
    {
        $chartInnerW = $cols - 2;
        $spanAreaW = $chartInnerW - 2;
        $maxCapTopH = max(10, (int) round($height * 0.56));
        $roots = $state->activeRoots();
        $probeRows = FlamegraphLayout::build($roots, $state->metricMode, $spanAreaW, max(4, $maxCapTopH - 5));
        $actualLevels = [] === $probeRows ? 1 : (max(array_keys($probeRows)) + 1);

        // Adapt flamegraph box height tightly to call depth without ever overflowing $height
        $topPad = $height <= 23 ? 4 : 5;
        $topH = min($maxCapTopH, max(6, $actualLevels + $topPad), max(6, $height - 9));
        $bottomH = max(6, $height - $topH);

        $chartInnerH = $topH - 2;
        $maxFlameRows = max(2, $chartInnerH - 2); // reserve 1 ruler + 1 legend
        $rows = \array_slice($probeRows, 0, $maxFlameRows, true);

        $maxDepth = [] === $rows ? 0 : max(array_keys($rows));
        $state->flameDepth = max(0, min($state->flameDepth, $maxDepth));
        $activeRow = $rows[$state->flameDepth] ?? [];
        $state->flameIndex = [] === $activeRow ? 0 : max(0, min($state->flameIndex, \count($activeRow) - 1));
        $selectedSpan = $activeRow[$state->flameIndex] ?? null;

        // Breadcrumb title + segmented mode toggle in top border
        $crumbs = ['root'];
        foreach ($state->zoomStack as $z) {
            $crumbs[] = str_starts_with($z->func->name, '{main:') ? '{main}' : $z->func->name;
        }
        $title = 'Flamegraph · '.implode(' › ', $crumbs);

        $isMem = 'memory' === $state->metricMode;
        $modeToggle = Ansi::style(Theme::MUTED, Theme::BG).'[m] '
            .Ansi::style(!$isMem ? Theme::AMBER : Theme::SUBTLE, Theme::BG, !$isMem).(!$isMem ? '● Time' : '○ Time')
            .Ansi::style(Theme::SUBTLE, Theme::BG).'  '
            .Ansi::style($isMem ? Theme::PURPLE : Theme::SUBTLE, Theme::BG, $isMem).($isMem ? '● Memory' : '○ Memory');

        $query = strtolower($state->searchQuery);
        $flameLines = [];

        for ($d = 0; $d < $maxFlameRows; $d++) {
            $spans = $rows[$d] ?? [];
            if ([] === $spans) {
                $flameLines[] = '';
                continue;
            }

            $line = Ansi::bgRgb(Theme::BG).' ';
            $cursor = 0;
            $spanCount = \count($spans);

            foreach ($spans as $idx => $span) {
                if ($span->x > $cursor) {
                    $line .= Ansi::bgRgb(Theme::BG).str_repeat(' ', $span->x - $cursor);
                    $cursor = $span->x;
                }

                $isSelected = ($d === $state->flameDepth && $idx === $state->flameIndex);
                $isMatch = '' !== $query && str_contains(strtolower($span->node->func->name), $query);

                // Leave 1-cell crisp dark gap between adjacent siblings when span width >= 4
                $hasNextAdjacent = isset($spans[$idx + 1]) && ($spans[$idx + 1]->x === $span->x + $span->width);
                $gapAfter = ($hasNextAdjacent && $span->width >= 4) ? 1 : 0;
                $drawW = max(1, $span->width - $gapAfter);

                if ($isSelected) {
                    $bg = Theme::AMBER;
                    $fg = Theme::BG;
                } elseif ($isMatch) {
                    $bg = Theme::ACCENT;
                    $fg = Theme::BG;
                } else {
                    $bg = Ansi::flameColor($span->node->func->name, $state->metricMode, $span->node->func->internal);
                    $fg = Theme::TEXT_BRIGHT;
                }

                $shortName = str_starts_with($span->node->func->name, '{main:') ? '{main}' : $span->node->func->name;
                if ($drawW >= 5) {
                    $pct = sprintf(' %.0f%%', $span->ratio * 100);
                    $avail = $drawW - 2;
                    if (Format::strLen($shortName) + Format::strLen($pct) <= $avail) {
                        $label = $shortName.$pct;
                    } else {
                        $label = Format::truncate($shortName, $avail);
                    }
                    $cell = ' '.Ansi::pad($label, $drawW - 1);
                } elseif ($drawW >= 2) {
                    $cell = Ansi::pad(Format::truncate($shortName, $drawW), $drawW);
                } else {
                    $cell = '▏';
                }

                $line .= Ansi::style($fg, $bg, $isSelected).$cell.Ansi::RESET;
                if ($gapAfter > 0) {
                    $line .= Ansi::bgRgb(Theme::BG).' ';
                }
                $cursor += $span->width;
            }

            if ($cursor < $spanAreaW) {
                $line .= Ansi::bgRgb(Theme::BG).str_repeat(' ', $spanAreaW - $cursor);
            }
            $flameLines[] = $line;
        }

        // Pad to place scale ruler + legend neatly anchored at the bottom of the flamegraph box
        while (\count($flameLines) < $chartInnerH - 2) {
            $flameLines[] = '';
        }

        $flameLines[] = ' '.self::renderScaleRuler($spanAreaW);
        $flameLines[] = ' '.self::renderFlameLegend($isMem, $spanAreaW);

        $topPanel = UiBox::render(
            $title,
            $flameLines,
            $cols,
            $topH,
            Theme::BORDER_ACTIVE,
            null,
            Theme::BG,
            Theme::TEXT_BRIGHT,
            $modeToggle,
        );

        // Bottom Split: Selected Frame & Direct Children (Left) + Live Source (Right)
        $leftW = min($cols - 33, max(42, (int) round(($cols - 1) * 0.55)));
        $rightW = $cols - 1 - $leftW;

        $bottomLeft = self::renderFlameDetailPanel($state, $selectedSpan?->node, $leftW, $bottomH);
        $bottomRight = self::renderFlameSourcePanel($state, $selectedSpan?->node, $rightW, $bottomH);

        return array_merge($topPanel, UiBox::hstack([$bottomLeft, $bottomRight], 1));
    }

    /** @return list<string> */
    private static function renderFlameDetailPanel(AppState $state, ?CallNode $node, int $width, int $height): array
    {
        $innerW = $width - 2;
        $innerH = $height - 2;
        $rows = [];

        if (null === $node) {
            $rows[] = Ansi::style(Theme::MUTED, Theme::BG).' No frames captured for current metric.';

            return UiBox::render('Selected Frame', $rows, $width, $height);
        }

        $p = $state->profile;
        $totalTime = max(1, $p->totalMetric('time'));
        $totalMem = max(1, $p->totalMetric('memory'));
        $name = str_starts_with($node->func->name, '{main:') ? '{main}' : $node->func->name;

        $rows[] = ' '.Ansi::style(Theme::AMBER, Theme::BG, true).'▸ '
            .Ansi::style(Theme::TEXT_BRIGHT, Theme::BG, true).Format::truncate($name, max(10, $innerW - 4));

        $rows = array_merge($rows, self::renderMetricGrid([
            ['Incl Time', Format::ns($node->inclNs).' ('.Format::pct($node->inclNs, $totalTime).')'],
            ['Self Time', Format::ns($node->selfNs).' ('.Format::pct($node->selfNs, $totalTime).')'],
            ['Incl Mem', Format::bytes($node->inclAlloc).' ('.Format::pct($node->inclAlloc, $totalMem).')'],
            ['Calls', Format::count($node->calls).' · Self '.Format::bytes($node->selfAlloc)],
        ], $innerW, $innerH <= 11));

        $children = $node->children;
        usort($children, static fn (CallNode $a, CallNode $b): int => $b->metric($state->metricMode) <=> $a->metric($state->metricMode));

        $callPath = $p->callPathForNode($node);
        $compactPath = $innerH <= 11;
        $pathSectionRows = [] !== $callPath ? min($compactPath ? 2 : 4, \count($callPath)) + ($compactPath ? 1 : 2) : 0;

        $rows[] = UiBox::sectionDivider(sprintf('Direct Children (%d)', \count($children)), $innerW);

        $childBudget = max(1, $innerH - \count($rows) - $pathSectionRows);
        if ([] === $children) {
            $rows[] = ' '.Ansi::style(Theme::MUTED, Theme::BG).'Leaf frame (no child function calls).';
        } else {
            $parentM = max(1, $node->metric($state->metricMode));
            $barW = $innerW >= 50 ? 10 : 6;
            $valW = 8;
            $pctW = 5;
            $cNameW = max(10, $innerW - 1 - 1 - $barW - 1 - $valW - 1 - $pctW);
            $isMem = 'memory' === $state->metricMode;

            foreach (\array_slice($children, 0, $childBudget) as $child) {
                $cm = max(0, $child->metric($state->metricMode));
                $ratio = $cm / $parentM;
                $cName = str_starts_with($child->func->name, '{main:') ? '{main}' : $child->func->name;
                $barRgb = $isMem ? Theme::PURPLE : (str_starts_with($cName, 'PDO') || str_starts_with($cName, 'mysqli') || str_contains($cName, 'Repository') ? Theme::TEAL : Theme::AMBER);
                $valStr = $isMem ? self::compactBytes($child->inclAlloc) : Format::ns($child->inclNs);

                $rows[] = ' '
                    .Ansi::style(Theme::TEXT, Theme::BG).Ansi::pad(Format::truncate($cName, $cNameW), $cNameW)
                    .' '.Ansi::slimBar($ratio, $barW, $barRgb, Theme::BG)
                    .' '.Ansi::style(Theme::TEXT_BRIGHT, Theme::BG).sprintf('%'.$valW.'s', $valStr)
                    .' '.Ansi::style(Theme::MUTED, Theme::BG).sprintf('%'.$pctW.'s', sprintf('%.0f%%', $ratio * 100));
            }
        }

        if ([] !== $callPath && \count($rows) + 2 <= $innerH) {
            if (!$compactPath && \count($rows) + 3 <= $innerH) {
                $rows[] = '';
            }
            $rows[] = UiBox::sectionDivider('Call Path', $innerW);
            $shown = \array_slice($callPath, -min($compactPath ? 2 : 4, max(1, $innerH - \count($rows))));
            foreach ($shown as $depth => $frameName) {
                $indent = str_repeat('  ', $depth);
                $prefix = 0 === $depth ? '● ' : '└─ ';
                $isLast = ($depth === \count($shown) - 1);
                $rows[] = ' '.Ansi::style($isLast ? Theme::AMBER : Theme::MUTED, Theme::BG, $isLast)
                    .Format::truncate($indent.$prefix.$frameName, $innerW - 2);
            }
        }

        return UiBox::render('Selected Frame', $rows, $width, $height, Theme::BORDER, $node->func->shortLocation());
    }

    /** @return list<string> */
    private static function renderFlameSourcePanel(AppState $state, ?CallNode $node, int $width, int $height): array
    {
        $innerW = $width - 2;
        $innerH = $height - 2;

        if (null === $node) {
            return UiBox::render('Source', [], $width, $height);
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

        $rows = self::renderSourceBlock($srcFile, $srcLine, $innerW, $innerH, Theme::HOT_LINE_AMBER_BG);

        return UiBox::render($title, $rows, $width, $height, Theme::BORDER, $right);
    }

    /** @return list<string> */
    private static function renderSql(AppState $state, int $cols, int $height): array
    {
        $p = $state->profile;
        $groups = $p->sqlGroups();
        $query = strtolower($state->searchQuery);
        if ('' !== $query) {
            $groups = array_values(array_filter(
                $groups,
                static fn (SqlGroup $g): bool => str_contains(strtolower($g->normalizedSql), $query)
                    || str_contains(strtolower($g->caller), $query)
                    || str_contains(strtolower($g->displayCaller()), $query),
            ));
        }

        $count = \count($groups);
        $topH = max(6, min(14, (int) round($height * 0.45), max(6, $height - 8)));
        $bottomH = max(6, $height - $topH);

        $listH = max(2, $topH - 3);
        $state->sqlCursor = $count > 0 ? max(0, min($state->sqlCursor, $count - 1)) : 0;
        $state->sqlScroll = max(0, min($state->sqlScroll, max(0, $count - $listH)));
        if ($state->sqlCursor < $state->sqlScroll) {
            $state->sqlScroll = $state->sqlCursor;
        } elseif ($state->sqlCursor >= $state->sqlScroll + $listH) {
            $state->sqlScroll = $state->sqlCursor - $listH + 1;
        }

        $innerW = $cols - 2;
        $showAvg = $innerW >= 96;
        $callsiteW = $showAvg ? min(34, max(20, intdiv($innerW, 4))) : min(22, max(16, intdiv($innerW, 4)));
        $fixedW = 2 + 6 + 1 + 6 + 1 + 9 + ($showAvg ? 1 + 9 : 0) + 1 + 6 + 1 + $callsiteW + 1;
        $sqlW = max(16, $innerW - $fixedW);
        $totalWall = max(1, $p->wallNs);

        $tableRows = [];
        $tableRows[] = Ansi::style(Theme::MUTED, Theme::BG, true)
            .'  '.Ansi::pad('Status', 6)
            .' '.sprintf('%6s', 'Count')
            .' '.sprintf('%9s', 'Total')
            .($showAvg ? ' '.sprintf('%9s', 'Avg') : '')
            .' '.sprintf('%6s', 'Share')
            .' '.Ansi::pad('Callsite', $callsiteW)
            .' '.Ansi::pad('Normalized SQL', $sqlW);

        if (0 === $count) {
            $tableRows[] = ' '.Ansi::style(Theme::MUTED, Theme::BG).'No PDO or mysqli SQL queries captured in this profile.';
        } else {
            for ($i = 0; $i < $listH; $i++) {
                $idx = $state->sqlScroll + $i;
                if (!isset($groups[$idx])) {
                    $tableRows[] = '';
                    continue;
                }
                $g = $groups[$idx];
                $sel = ($idx === $state->sqlCursor);
                $rowBg = $sel ? Theme::SELECT_BG : Theme::BG;
                $gutter = $sel ? Ansi::style(Theme::ACCENT, $rowBg, true).'┃' : Ansi::bgRgb($rowBg).' ';

                [$label, $pFg, $pBg] = match ($g->severity) {
                    SqlGroup::SEVERITY_N_PLUS_ONE => ['N+1 ', Theme::PILL_RED_FG, Theme::PILL_RED_BG],
                    SqlGroup::SEVERITY_SLOW => ['SLOW', Theme::PILL_AMBER_FG, Theme::PILL_AMBER_BG],
                    SqlGroup::SEVERITY_DUP => ['DUP ', Theme::PILL_PURPLE_FG, Theme::PILL_PURPLE_BG],
                    default => [' OK ', Theme::PILL_GREEN_FG, Theme::PILL_GREEN_BG],
                };

                $pill = Ansi::style($pFg, $pBg, true).' '.$label.' '.Ansi::bgRgb($rowBg);
                $cntColor = SqlGroup::SEVERITY_N_PLUS_ONE === $g->severity ? Theme::RED : ($sel ? Theme::TEXT_BRIGHT : Theme::TEXT);
                $textColor = $sel ? Theme::TEXT_BRIGHT : Theme::TEXT;
                $secColor = $sel ? Theme::TEXT : Theme::MUTED;

                $tableRows[] = $gutter.' '.$pill
                    .' '.Ansi::style($cntColor, $rowBg, $sel || SqlGroup::SEVERITY_N_PLUS_ONE === $g->severity).sprintf('%5dx', $g->count)
                    .' '.Ansi::style($textColor, $rowBg, $sel).sprintf('%9s', Format::ns($g->totalNs))
                    .($showAvg ? ' '.Ansi::style($secColor, $rowBg).sprintf('%9s', Format::ns($g->avgNs())) : '')
                    .' '.Ansi::style($secColor, $rowBg).sprintf('%6s', Format::pct($g->totalNs, $totalWall))
                    .' '.Ansi::style($sel ? Theme::TEXT_BRIGHT : Theme::TEAL, $rowBg).Ansi::pad(Format::truncate($g->shortCallsite(), $callsiteW), $callsiteW)
                    .' '.Ansi::style($sel ? Theme::TEXT_BRIGHT : Theme::MUTED, $rowBg).Ansi::pad(Format::truncate($g->normalizedSql, $sqlW), $sqlW);
            }
        }

        $n1 = $p->nPlusOneCount();
        $rightBadge = $n1 > 0
            ? Ansi::style(Theme::PILL_RED_FG, Theme::PILL_RED_BG, true)." {$n1} N+1 detected ".Ansi::RESET
            : Ansi::style(Theme::PILL_GREEN_FG, Theme::PILL_GREEN_BG, true).' 0 N+1 '.Ansi::RESET;

        $topPanel = UiBox::render(
            sprintf('SQL Queries (%d unique · %s total · %s)', \count($p->sqlGroups()), Format::count($p->totalSql), Format::ns($p->totalSqlNs)),
            $tableRows,
            $cols,
            $topH,
            Theme::BORDER_ACTIVE,
            null,
            Theme::BG,
            Theme::TEAL,
            $rightBadge,
        );

        // Bottom Split: Query Details & Fix (Left) + Callsite PHP Source (Right)
        $leftW = min($cols - 33, max(42, (int) round(($cols - 1) * 0.55)));
        $rightW = $cols - 1 - $leftW;
        $selGroup = $groups[$state->sqlCursor] ?? null;

        if (null === $selGroup) {
            return array_merge($topPanel, UiBox::hstack([
                UiBox::render('Query Details', [], $leftW, $bottomH),
                UiBox::render('Callsite Source', [], $rightW, $bottomH),
            ], 1));
        }

        $lInnerW = $leftW - 2;
        $lInnerH = $bottomH - 2;
        $compactSql = $lInnerH <= 11;
        $srcFile = $selGroup->sourceFile();
        $srcLine = $selGroup->sourceLine();
        $dispCaller = $selGroup->displayCaller();
        $locTag = '' !== $srcFile
            ? basename($srcFile).($srcLine > 0 ? ':'.$srcLine : '')
            : $dispCaller;

        $detailRows = self::renderMetricGrid([
            ['Executions', Format::count($selGroup->count).'x'],
            ['Total Time', Format::ns($selGroup->totalNs).' ('.Format::pct($selGroup->totalNs, $totalWall).')'],
            ['Avg Query', Format::ns($selGroup->avgNs())],
            ['Max Query', Format::ns($selGroup->maxNs)],
        ], $lInnerW, $compactSql);
        $detailRows[] = ' '.Ansi::style(Theme::MUTED, Theme::BG).'Caller  '
            .Ansi::style(Theme::TEAL, Theme::BG, true).Format::truncate($dispCaller, max(10, $lInnerW - 10));

        if (!$compactSql) {
            $detailRows[] = '';
        }
        $hint = match ($selGroup->severity) {
            SqlGroup::SEVERITY_N_PLUS_ONE => sprintf('N+1 loop: executed %dx from %s. Batch with WHERE ... IN (?) or eager-load outside the loop.', $selGroup->count, $dispCaller),
            SqlGroup::SEVERITY_DUP => sprintf('Duplicate query executed %dx from the same callsite. Memoize or reuse the result.', $selGroup->count),
            SqlGroup::SEVERITY_SLOW => 'Single query exceeded 10ms. Inspect EXPLAIN plan and ensure indexed columns.',
            default => 'No N+1 or slow-query issue detected.',
        };
        $hintColor = SqlGroup::SEVERITY_N_PLUS_ONE === $selGroup->severity ? Theme::RED : (SqlGroup::SEVERITY_OK === $selGroup->severity ? Theme::GREEN : Theme::AMBER);

        $remLines = max(4, $lInnerH - \count($detailRows));
        $diagLinesBudget = $compactSql ? 2 : 3;
        $sqlLinesBudget = max(1, min($compactSql ? 2 : 4, $remLines - $diagLinesBudget - ($compactSql ? 2 : 3)));
        $diagWrapped = Ansi::wrapText($hint, $lInnerW - 2, max(1, $remLines - $sqlLinesBudget - ($compactSql ? 2 : 3)));

        $detailRows[] = UiBox::sectionDivider('Normalized SQL', $lInnerW);
        foreach (Ansi::wrapText($selGroup->normalizedSql, $lInnerW - 2, $sqlLinesBudget) as $sqlLine) {
            $detailRows[] = ' '.Syntax::sqlLine($sqlLine, Theme::BG);
        }

        if (!$compactSql && \count($detailRows) + 2 + \count($diagWrapped) <= $lInnerH) {
            $detailRows[] = '';
        }
        $detailRows[] = UiBox::sectionDivider('Diagnosis', $lInnerW);
        foreach ($diagWrapped as $hLine) {
            $detailRows[] = ' '.Ansi::style($hintColor, Theme::BG).$hLine;
        }

        $leftPanel = UiBox::render('Query Details', $detailRows, $leftW, $bottomH, Theme::BORDER, $locTag);

        $srcRows = self::renderSourceBlock(
            $srcFile,
            $srcLine,
            $rightW - 2,
            $bottomH - 2,
            SqlGroup::SEVERITY_N_PLUS_ONE === $selGroup->severity ? Theme::HOT_LINE_BG : Theme::HOT_LINE_AMBER_BG,
        );
        $rightPanel = UiBox::render('Callsite Source', $srcRows, $rightW, $bottomH, Theme::BORDER, $locTag);

        return array_merge($topPanel, UiBox::hstack([$leftPanel, $rightPanel], 1));
    }

    /** @return list<string> */
    private static function renderDiff(AppState $state, int $cols, int $height): array
    {
        $diff = $state->diff;
        if (null === $diff) {
            return UiBox::render(
                'Performance Diff',
                [' '.Ansi::style(Theme::MUTED, Theme::BG).'Run `zendtop diff before.ztp after.ztp` to compare two profiles side by side.'],
                $cols,
                $height,
            );
        }

        $b = $diff->before;
        $a = $diff->after;
        $speedup = $diff->wallSpeedup();
        $faster = $speedup >= 1.0;

        // 1. Top 4 Delta KPI Cards (height 4)
        $cw = UiBox::splitWidths($cols, 4, 1);
        $wallSub = sprintf('%.2fx %s (%s)', $faster ? $speedup : (1.0 / max(0.0001, $speedup)), $faster ? 'faster' : 'slower', Format::deltaPct($b->wallNs, $a->wallNs));
        $memDelta = $a->peakMemBytes - $b->peakMemBytes;
        $sqlDelta = $a->totalSql - $b->totalSql;
        $bN1 = $b->nPlusOneCount();
        $aN1 = $a->nPlusOneCount();

        $cards = [
            self::kpiCard('Wall Time', Format::ns($b->wallNs).' → '.Format::ns($a->wallNs), $wallSub, $faster ? Theme::GREEN : Theme::RED, $cw[0], $faster ? [36, 92, 54] : [95, 42, 48]),
            self::kpiCard('Peak Memory', Format::bytes($b->peakMemBytes).' → '.Format::bytes($a->peakMemBytes), sprintf('%s (%s)', ($memDelta > 0 ? '+' : '').Format::bytes($memDelta), Format::deltaPct($b->peakMemBytes, $a->peakMemBytes)), $memDelta <= 0 ? Theme::GREEN : Theme::RED, $cw[1]),
            self::kpiCard('SQL Queries', Format::count($b->totalSql).' → '.Format::count($a->totalSql), sprintf('%+d queries (%s)', $sqlDelta, Format::deltaPct($b->totalSql, $a->totalSql)), $sqlDelta <= 0 ? Theme::GREEN : Theme::RED, $cw[2]),
            self::kpiCard('N+1 Patterns', "{$bN1} → {$aN1}", 0 === $aN1 && $bN1 > 0 ? 'All N+1 loops resolved' : sprintf('%+d N+1 patterns', $aN1 - $bN1), $aN1 <= $bN1 ? Theme::GREEN : Theme::RED, $cw[3]),
        ];
        $lines = UiBox::hstack($cards, 1);

        // 2. Compact Visual Comparison Box (height 7: 5 metric rows + 2 border)
        $barBoxInnerW = $cols - 2;
        $barW = min(38, max(12, intdiv($barBoxInnerW - 50, 2)));
        $metrics = [
            ['Wall Time', $b->wallNs, $a->wallNs, Format::ns($b->wallNs), Format::ns($a->wallNs)],
            ['Peak Memory', $b->peakMemBytes, $a->peakMemBytes, Format::bytes($b->peakMemBytes), Format::bytes($a->peakMemBytes)],
            ['Function Calls', $b->totalCalls, $a->totalCalls, Format::count($b->totalCalls), Format::count($a->totalCalls)],
            ['SQL Queries', $b->totalSql, $a->totalSql, Format::count($b->totalSql), Format::count($a->totalSql)],
            ['SQL Time', $b->totalSqlNs, $a->totalSqlNs, Format::ns($b->totalSqlNs), Format::ns($a->totalSqlNs)],
        ];

        $cmpRows = [];
        foreach ($metrics as [$label, $bv, $av, $bStr, $aStr]) {
            $maxV = max(1, $bv, $av);
            $good = $av <= $bv;
            $delta = Format::deltaPct($bv, $av);

            $cmpRows[] = ' '.Ansi::style(Theme::MUTED, Theme::BG).Ansi::pad($label, 15)
                .Ansi::style(Theme::TEXT, Theme::BG).sprintf('%9s ', $bStr)
                .Ansi::slimBar($bv / $maxV, $barW, [214, 96, 92], Theme::BG).'   '
                .Ansi::style(Theme::TEXT_BRIGHT, Theme::BG).sprintf('%9s ', $aStr)
                .Ansi::slimBar($av / $maxV, $barW, $good ? Theme::GREEN : Theme::RED, Theme::BG).'  '
                .Ansi::style($good ? Theme::GREEN : Theme::RED, Theme::BG, true).sprintf('%8s', $delta);
        }

        $lines = array_merge($lines, UiBox::render(
            sprintf('Before vs After · %s → %s', $b->displayScript(), $a->displayScript()),
            $cmpRows,
            $cols,
            7,
            Theme::BORDER,
            'before (coral) vs after (green)',
        ));

        // 3. Function Deltas Table (remaining height)
        $tableH = max(6, $height - \count($lines));
        $listH = max(2, $tableH - 3);
        $innerW = $cols - 2;

        $fns = $diff->functions;
        $query = strtolower($state->searchQuery);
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

        $compactDiff = $innerW < 92;
        $callsW = $compactDiff ? 9 : 13;
        $befW = $compactDiff ? 8 : 10;
        $aftW = $compactDiff ? 8 : 10;
        $selfW = $compactDiff ? 9 : 11;
        $allocW = $compactDiff ? 8 : 11;
        $nameW = max(14, $innerW - 2 - $callsW - $befW - $aftW - $selfW - $allocW - 5);

        $fnRows = [];
        $fnRows[] = Ansi::style(Theme::MUTED, Theme::BG, true)
            .'  '.Ansi::pad('Function', $nameW)
            .' '.sprintf('%'.$callsW.'s', 'Calls')
            .' '.sprintf('%'.$befW.'s', 'Before')
            .' '.sprintf('%'.$aftW.'s', 'After')
            .' '.sprintf('%'.$selfW.'s', 'Self Δ')
            .' '.sprintf('%'.$allocW.'s', 'Alloc Δ');

        for ($i = 0; $i < $listH; $i++) {
            $idx = $state->diffScroll + $i;
            if (!isset($fns[$idx])) {
                $fnRows[] = '';
                continue;
            }
            $fn = $fns[$idx];
            $sel = ($idx === $state->diffCursor);
            $rowBg = $sel ? Theme::SELECT_BG : Theme::BG;
            $gutter = $sel ? Ansi::style(Theme::ACCENT, $rowBg, true).'┃' : Ansi::bgRgb($rowBg).' ';

            $dNs = $fn->selfDeltaNs();
            $dAlloc = $fn->allocDelta();
            $deltaColor = $dNs < -5_000 ? Theme::GREEN : ($dNs > 5_000 ? Theme::RED : ($sel ? Theme::TEXT : Theme::MUTED));
            $allocColor = $dAlloc < -1024 ? Theme::GREEN : ($dAlloc > 1024 ? Theme::RED : ($sel ? Theme::TEXT : Theme::MUTED));
            $callsStr = self::compactCount($fn->beforeCalls).'→'.self::compactCount($fn->afterCalls);
            $allocStr = $compactDiff
                ? ($dAlloc > 0 ? '+' : '').self::compactBytes($dAlloc)
                : ($dAlloc > 0 ? '+' : '').Format::bytes($dAlloc);

            $fnRows[] = $gutter.' '
                .Ansi::style($sel ? Theme::TEXT_BRIGHT : Theme::TEXT, $rowBg, $sel).Ansi::pad(Format::truncate($fn->name, $nameW), $nameW)
                .' '.Ansi::style($sel ? Theme::TEXT : Theme::MUTED, $rowBg).sprintf('%'.$callsW.'s', Format::truncate($callsStr, $callsW))
                .' '.Ansi::style($sel ? Theme::TEXT : Theme::MUTED, $rowBg).sprintf('%'.$befW.'s', Format::ns($fn->beforeSelfNs))
                .' '.Ansi::style($sel ? Theme::TEXT_BRIGHT : Theme::TEXT, $rowBg).sprintf('%'.$aftW.'s', Format::ns($fn->afterSelfNs))
                .' '.Ansi::style($deltaColor, $rowBg, $sel || abs($dNs) >= 500_000).sprintf('%'.$selfW.'s', ($dNs > 0 ? '+' : '').Format::ns($dNs))
                .' '.Ansi::style($allocColor, $rowBg).sprintf('%'.$allocW.'s', $allocStr);
        }

        return array_merge($lines, UiBox::render(
            'Function Deltas (sorted by |Self Δ|)',
            $fnRows,
            $cols,
            $tableH,
            Theme::BORDER_ACTIVE,
            sprintf('%d functions', $count),
        ));
    }

    private static function renderFooter(AppState $state, int $cols): string
    {
        $bg = Theme::BAR_BG;

        if ($state->searching) {
            $line = Ansi::style(Theme::ACCENT, $bg, true).' / '
                .Ansi::style(Theme::TEXT_BRIGHT, $bg).$state->searchQuery
                .Ansi::style(Theme::ACCENT, $bg).'▌'
                .Ansi::style(Theme::MUTED, $bg).'   Enter apply · Esc clear';

            return Ansi::fitAnsi($line, $cols, $bg);
        }

        if (null !== $state->flashMessage) {
            $line = Ansi::style(Theme::GREEN, $bg, true).' ✓ '
                .Ansi::style(Theme::TEXT_BRIGHT, $bg).$state->flashMessage;

            return Ansi::fitAnsi($line, $cols, $bg);
        }

        $compact = $cols < 104;
        $items = match ($state->tab) {
            AppState::TAB_FLAME => $compact ? [
                ['1-4', 'Tabs'],
                ['↑↓←→', 'Move'],
                ['↵', 'Zoom'],
                ['Bksp', 'Out'],
                ['m', 'memory' === $state->metricMode ? 'Mem' : 'Time'],
                ['/', 'Find'],
                ['e', 'HTML'],
                ['q', 'Quit'],
            ] : [
                ['1-4', 'Views'],
                ['↑↓←→', 'Navigate'],
                ['Enter', 'Zoom'],
                ['Bksp', 'Out'],
                ['Esc', 'Reset'],
                ['m', 'memory' === $state->metricMode ? 'Mode: Mem' : 'Mode: Time'],
                ['/', 'Search'],
                ['e', 'HTML'],
                ['q', 'Quit'],
            ],
            AppState::TAB_SQL => $compact ? [
                ['1-4', 'Tabs'],
                ['↑↓', 'Select'],
                ['/', 'Find'],
                ['e', 'HTML'],
                ['q', 'Quit'],
            ] : [
                ['1-4', 'Views'],
                ['↑↓', 'Select Query'],
                ['/', 'Filter'],
                ['e', 'Export HTML'],
                ['q', 'Quit'],
            ],
            AppState::TAB_DIFF => $compact ? [
                ['1-4', 'Tabs'],
                ['↑↓', 'Scroll'],
                ['/', 'Find'],
                ['q', 'Quit'],
            ] : [
                ['1-4', 'Views'],
                ['↑↓', 'Scroll Deltas'],
                ['/', 'Filter'],
                ['q', 'Quit'],
            ],
            default => $compact ? [
                ['1-4', 'Tabs'],
                ['↑↓', 'Move'],
                ['↵', 'Open'],
                ['s', 'Sort'],
                ['v', $state->hideVendor ? 'App' : 'Vendor'],
                ['/', 'Find'],
                ['e', 'HTML'],
                ['q', 'Quit'],
            ] : [
                ['1-4', 'Views'],
                ['↑↓', 'Navigate'],
                ['Enter', 'Inspect'],
                ['s', 'Sort: '.$state->sortLabel()],
                ['v', $state->hideVendor ? 'App Only' : 'Vendor'],
                ['/', 'Filter'],
                ['e', 'HTML'],
                ['q', 'Quit'],
            ],
        };

        // Render items while always preserving the final `q Quit` badge on narrow widths
        $quitItem = array_pop($items);
        $quitChip = Ansi::style(Theme::TEXT_BRIGHT, Theme::SELECT_BG, true).' '.$quitItem[0].' '
            .Ansi::style(Theme::MUTED, $bg).' '.$quitItem[1].' ';
        $quitLen = Ansi::visibleLen($quitChip);
        $sepStr = $compact ? ' ' : '  ';
        $sepLen = \strlen($sepStr);

        $line = Ansi::bgRgb($bg).' ';
        $used = 1;
        foreach ($items as [$key, $label]) {
            $chip = Ansi::style(Theme::TEXT_BRIGHT, Theme::SELECT_BG, true).' '.$key.' '
                .Ansi::style(Theme::MUTED, $bg).' '.$label.$sepStr;
            $chipLen = Format::strLen($key) + 2 + 1 + Format::strLen($label) + $sepLen;
            if ($used + $chipLen + $quitLen > $cols) {
                break;
            }
            $line .= $chip;
            $used += $chipLen;
        }
        $line .= $quitChip;

        return Ansi::fitAnsi($line, $cols, $bg);
    }

    /**
     * @param array{0: int, 1: int, 2: int} $valueRgb
     * @param array{0: int, 1: int, 2: int} $borderRgb
     * @return list<string>
     */
    private static function kpiCard(string $title, string $value, string $sub, array $valueRgb, int $width, array $borderRgb = Theme::BORDER): array
    {
        $innerW = $width - 2;
        $body = [
            ' '.Ansi::style($valueRgb, Theme::BG, true).Format::truncate($value, max(6, $innerW - 2)),
            ' '.Ansi::style(Theme::MUTED, Theme::BG).Format::truncate($sub, max(6, $innerW - 2)),
        ];

        return UiBox::render($title, $body, $width, 4, $borderRgb, null, Theme::BG, Theme::MUTED);
    }

    /**
     * @param list<array{0: string, 1: string}> $pairs
     * @return list<string>
     */
    private static function renderMetricGrid(array $pairs, int $innerW, bool $compactRows = false): array
    {
        $rows = [];
        if ($innerW < 48) {
            if ($compactRows && \count($pairs) >= 4) {
                for ($i = 0, $n = \count($pairs); $i < $n; $i += 2) {
                    $a = $pairs[$i];
                    $b = $pairs[$i + 1] ?? null;
                    $shortA = preg_replace('/\s+(Time|Query|Mem)$/', '', $a[0]) ?? $a[0];
                    $partA = Ansi::style(Theme::MUTED, Theme::BG).$shortA.' '.Ansi::style(Theme::TEXT_BRIGHT, Theme::BG, true).$a[1];
                    if (null !== $b) {
                        $shortB = preg_replace('/\s+(Time|Query|Mem)$/', '', $b[0]) ?? $b[0];
                        $partB = Ansi::style(Theme::MUTED, Theme::BG).' · '.$shortB.' '.Ansi::style(Theme::TEXT_BRIGHT, Theme::BG, true).$b[1];
                        $line = ' '.$partA.$partB;
                        if (Ansi::visibleLen($line) <= $innerW) {
                            $rows[] = $line;
                            continue;
                        }
                    }
                    $rows[] = ' '.Ansi::style(Theme::MUTED, Theme::BG).Ansi::pad($a[0], 10).' '
                        .Ansi::style(Theme::TEXT_BRIGHT, Theme::BG, true).Format::truncate($a[1], max(6, $innerW - 13));
                    if (null !== $b) {
                        $rows[] = ' '.Ansi::style(Theme::MUTED, Theme::BG).Ansi::pad($b[0], 10).' '
                            .Ansi::style(Theme::TEXT_BRIGHT, Theme::BG, true).Format::truncate($b[1], max(6, $innerW - 13));
                    }
                }

                return $rows;
            }

            foreach ($pairs as [$label, $val]) {
                $rows[] = ' '.Ansi::style(Theme::MUTED, Theme::BG).Ansi::pad($label, 11).' '
                    .Ansi::style(Theme::TEXT_BRIGHT, Theme::BG, true).Format::truncate($val, max(6, $innerW - 14));
            }

            return $rows;
        }

        $leftW = max(22, intdiv($innerW - 1, 2));
        $rightW = max(22, $innerW - $leftW - 1);
        for ($i = 0, $n = \count($pairs); $i < $n; $i += 2) {
            $left = $pairs[$i];
            $right = $pairs[$i + 1] ?? null;

            $lLblW = min(10, max(Format::strLen($left[0]), 8));
            $lLabel = Ansi::pad($left[0], $lLblW).' ';
            $lVal = Format::truncate($left[1], max(6, $leftW - $lLblW - 2));
            $cellL = Ansi::fitAnsi(
                ' '.Ansi::style(Theme::MUTED, Theme::BG).$lLabel.Ansi::style(Theme::TEXT_BRIGHT, Theme::BG, true).$lVal,
                $leftW,
                Theme::BG,
            );

            if (null !== $right) {
                $rLblW = min(10, max(Format::strLen($right[0]), 8));
                $rLabel = Ansi::pad($right[0], $rLblW).' ';
                $rVal = Format::truncate($right[1], max(6, $rightW - $rLblW - 2));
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
    private static function renderSourceBlock(string $file, int $line, int $innerW, int $maxRows, array $highlightBg): array
    {
        $maxRows = max(1, $maxRows);
        $before = $maxRows <= 1 ? 0 : max(1, intdiv($maxRows - 1, 2));
        $after = max(0, $maxRows - 1 - $before);
        $snippet = SourceSnippet::read($file, $line, $before, $after);

        if ([] === $snippet) {
            $msg = '' === $file ? 'Internal PHP function (no PHP source file).' : 'Source file not available on local disk.';

            return [' '.Ansi::style(Theme::MUTED, Theme::BG).Format::truncate($msg, $innerW - 2)];
        }

        $rows = [];
        $codeW = max(10, $innerW - 9);
        foreach (\array_slice($snippet, 0, $maxRows) as $entry) {
            $isHot = $entry['highlight'];
            $bg = $isHot ? $highlightBg : Theme::BG;
            $marker = $isHot ? Ansi::style(Theme::RED, $bg, true).'▸' : Ansi::bgRgb($bg).' ';
            $lnStr = sprintf('%4d', $entry['line']);
            $code = Format::truncate($entry['code'], $codeW);

            $rows[] = $marker
                .Ansi::style($isHot ? Theme::AMBER : Theme::SUBTLE, $bg, $isHot).$lnStr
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
                [[124, 78, 202], 'Memory Alloc'],
                [[22, 125, 118], 'SQL / PDO'],
                [Theme::AMBER, 'Selected'],
            ]
            : [
                [[196, 98, 56], 'App PHP'],
                [[22, 125, 118], 'SQL / PDO'],
                [[52, 98, 174], 'PHP Internal'],
                [Theme::AMBER, 'Selected'],
            ];

        $out = '';
        foreach ($items as [$rgb, $lbl]) {
            $out .= Ansi::style($rgb, Theme::BG).'■ '.Ansi::style(Theme::MUTED, Theme::BG).$lbl.'   ';
        }

        return Ansi::fitAnsi($out, $width, Theme::BG);
    }

    /** @return array{0: array{0: int, 1: int, 2: int}, 1: array{0: int, 1: int, 2: int}} */
    private static function diagPillColors(string $kind): array
    {
        return match ($kind) {
            Diagnostic::KIND_N_PLUS_ONE => [Theme::PILL_RED_FG, Theme::PILL_RED_BG],
            Diagnostic::KIND_MEMORY => [Theme::PILL_PURPLE_FG, Theme::PILL_PURPLE_BG],
            Diagnostic::KIND_SQL_SLOW => [Theme::PILL_TEAL_FG, Theme::PILL_TEAL_BG],
            default => [Theme::PILL_AMBER_FG, Theme::PILL_AMBER_BG],
        };
    }

    private static function funcSortMetric(FunctionStat $f, string $sortBy): int
    {
        return match ($sortBy) {
            'incl_ns' => $f->inclNs,
            'self_alloc' => $f->selfAlloc,
            'incl_alloc' => $f->inclAlloc,
            'calls' => $f->calls,
            default => $f->selfNs,
        };
    }

    private static function compactCount(int $n): string
    {
        if ($n >= 1_000_000) {
            return sprintf('%.1fM', $n / 1_000_000);
        }
        if ($n >= 10_000) {
            return sprintf('%.1fk', $n / 1_000);
        }

        return (string) $n;
    }

    private static function compactBytes(int $b): string
    {
        $abs = abs($b);
        $sign = $b < 0 ? '-' : '';
        if ($abs >= 1024 * 1024) {
            return sprintf('%s%.2fM', $sign, $abs / (1024 * 1024));
        }
        if ($abs >= 1024) {
            return sprintf('%s%.0fK', $sign, $abs / 1024);
        }

        return $sign.$abs.'B';
    }
}
