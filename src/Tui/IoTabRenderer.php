<?php

declare(strict_types=1);

namespace ZendTop\Tui;

use ZendTop\Format;
use ZendTop\Profile\HttpGroup;
use ZendTop\Profile\RedisGroup;
use ZendTop\Profile\SqlGroup;

/**
 * Renders the interactive SQL, HTTP, and Redis I/O tab in the terminal dashboard.
 */
class IoTabRenderer
{
    /** @return list<string> */
    public static function render(AppState $state, int $cols, int $height): array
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
                && !(null !== $g->plan && (
                    str_contains(strtolower($g->plan->headline()), $query)
                    || str_contains(strtolower(implode(' ', $g->plan->steps)), $query)
                ))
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
            DashboardRenderer::renderAnatomyStrip($p, $cols),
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
        $rightStatus = Ansi::style($n1 > 0 ? Theme::RED : Theme::GREEN, Theme::BG, $n1 > 0).DashboardRenderer::loopLabel($p, $n1);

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
                $gutter = $sel ? Ansi::style(Theme::CRIMSON, $rowBg, true).'▌' : Ansi::bgRgb($rowBg).' ';
                $textColor = $sel ? Theme::TEXT_BRIGHT : Theme::TEXT;
                $secColor = $sel ? Theme::TEXT : Theme::MUTED;

                if ('sql' === $entry['kind']) {
                    /** @var SqlGroup $g */
                    $g = $entry['group'];
                    $planBadge = $g->plan?->primaryBadge() ?? 'PLAN';
                    $isHotPlan = 'SUBQ' === $planBadge || 'SCAN' === $planBadge;
                    [$flag, $flagColor] = match (true) {
                        SqlGroup::SEVERITY_N_PLUS_ONE === $g->severity && $g->identicalRaw => ['DUP ', Theme::RED],
                        SqlGroup::SEVERITY_N_PLUS_ONE === $g->severity => ['N+1 ', Theme::RED],
                        SqlGroup::SEVERITY_SLOW === $g->severity => ['SLOW', Theme::AMBER],
                        SqlGroup::SEVERITY_DUP === $g->severity => ['DUP ', Theme::PURPLE],
                        SqlGroup::SEVERITY_PLAN === $g->severity => [str_pad($planBadge, 4), $isHotPlan ? Theme::RED : Theme::AMBER],
                        default => ['OK  ', Theme::GREEN],
                    };
                    $isHot = SqlGroup::SEVERITY_N_PLUS_ONE === $g->severity
                        || (SqlGroup::SEVERITY_PLAN === $g->severity && $isHotPlan);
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
                        RedisGroup::SEVERITY_TIMEOUT === $rg->severity => ['WAIT', Theme::TEAL],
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
                SqlGroup::SEVERITY_PLAN === $g->severity => $g->plan?->headline() ?? 'query plan issue',
                default => 'ok',
            };

            $title = '' !== $g->driver ? 'SQL · '.$g->driver : 'SQL Details';
            if ($g->async) {
                $title .= ' · async send';
            }
            $detailRows = [
                UiBox::sectionHeader($title, $leftW, Format::truncate($locTag, max(8, $leftW - Format::strLen($title) - 4)), Theme::TEXT_BRIGHT),
            ];
            $detailRows = array_merge($detailRows, DashboardRenderer::renderMetricGrid([
                [$g->async ? 'Sends' : 'Executions', Format::count($g->count).'x'],
                [$g->async ? 'Total send' : 'Total SQL', Format::ns($g->totalNs).' ('.Format::pct($g->totalNs, $duration).')'],
                [$g->async ? 'Avg send' : 'Avg Query', Format::ns($g->avgNs())],
                [$g->async ? 'Max send' : 'Max Query', Format::ns($g->maxNs)],
            ], $leftW, $compactBottom));
            $detailRows[] = Ansi::style(Theme::MUTED, Theme::BG).'Caller   '
                .Ansi::style(Theme::TEAL, Theme::BG, true).Format::truncate($g->displayCaller(), max(10, $leftW - 9));
            $detailRows[] = Ansi::style(Theme::MUTED, Theme::BG).'Pattern  '
                .Ansi::style(SqlGroup::SEVERITY_N_PLUS_ONE === $g->severity ? Theme::RED : (SqlGroup::SEVERITY_PLAN === $g->severity ? Theme::AMBER : Theme::TEXT), Theme::BG).Format::truncate($pattern, max(10, $leftW - 9));
            if (null !== $g->plan) {
                $planColor = ($g->plan->hasSubqueryProblem() || $g->plan->hasFullScan())
                    ? Theme::RED
                    : ($g->hasActionablePlan() ? Theme::AMBER : Theme::GREEN);
                $detailRows[] = Ansi::style(Theme::MUTED, Theme::BG).'Plan     '
                    .Ansi::style($planColor, Theme::BG, $g->hasActionablePlan()).Format::truncate($g->plan->headline(), max(10, $leftW - 9));
            }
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

            if (null !== $g->plan && [] !== $g->plan->steps && !$compactBottom) {
                $remaining = $bottomH - \count($detailRows);
                $planStepsBudget = min(\count($g->plan->steps), max(0, $remaining - 4));
                if ($planStepsBudget >= 1) {
                    $detailRows[] = UiBox::sectionHeader('Query Plan', $leftW, $g->plan->driver);
                    foreach (\array_slice($g->plan->steps, 0, $planStepsBudget) as $step) {
                        $stepHot = str_contains($step, 'SCAN') || str_contains($step, 'Seq Scan') || str_contains($step, 'ALL ') || str_contains($step, 'SubPlan') || str_contains($step, 'CORRELATED');
                        $detailRows[] = Ansi::style($stepHot ? Theme::RED : Theme::MUTED, Theme::BG, $stepHot).Format::truncate($step, $leftW);
                    }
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
                DashboardRenderer::renderSourceBlock(
                    $srcFile,
                    $srcLine,
                    $rightW,
                    max(1, $bottomH - 1),
                    (SqlGroup::SEVERITY_N_PLUS_ONE === $g->severity || (null !== $g->plan && ($g->plan->hasFullScan() || $g->plan->hasSubqueryProblem())))
                        ? Theme::HOT_LINE_BG
                        : Theme::HOT_LINE_AMBER_BG,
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
            $detailRows = array_merge($detailRows, DashboardRenderer::renderMetricGrid([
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
                DashboardRenderer::renderSourceBlock(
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
                $rg->timedOut => 'blocking read timeout (no messages)',
                RedisGroup::SEVERITY_SLOW === $rg->severity => 'slow Redis (>10ms)',
                'pipeline' === $rg->mode => 'pipelined batch',
                'multi' === $rg->mode => 'MULTI/EXEC transaction',
                default => 'direct command',
            };

            $title = 'Redis · '.$rg->mode;
            $detailRows = [
                UiBox::sectionHeader($title, $leftW, Format::truncate($locTag, max(8, $leftW - Format::strLen($title) - 4)), Theme::TEXT_BRIGHT),
            ];
            $detailRows = array_merge($detailRows, DashboardRenderer::renderMetricGrid([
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
                DashboardRenderer::renderSourceBlock(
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

}
