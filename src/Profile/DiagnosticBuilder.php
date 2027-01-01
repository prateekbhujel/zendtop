<?php

declare(strict_types=1);

namespace ZendTop\Profile;

use ZendTop\Format;
use ZendTop\Sql\QueryNormalizer;

/**
 * Derives proof-backed runtime findings (SQL, HTTP, Redis, GC, compile, retention, memory, CPU) from a profile.
 */
class DiagnosticBuilder
{
    /**
     * Build ordered runtime diagnostics for a captured profile.
     *
     * @return list<Diagnostic>
     */
    public static function build(Profile $profile, bool $resolveTemplates = true): array
    {

        $out = [];
        $duration = max(1, $profile->durationNs());
        $timeLabel = $profile->processes > 1 ? 'total time' : 'wall time';
        $totalAlloc = max(1, $profile->totalMetric('memory'));
        $coveredCallers = [];

        // 1. SQL N+1, slow SQL, and actionable SQL query plans (subquery scans, full table scans, filesorts)
        $emittedSqlGroups = [];
        foreach ($profile->sqlGroups() as $idx => $g) {
            if (SqlGroup::SEVERITY_N_PLUS_ONE !== $g->severity && SqlGroup::SEVERITY_SLOW !== $g->severity) {
                continue;
            }
            $emittedSqlGroups[$idx] = true;
            $isN1 = SqlGroup::SEVERITY_N_PLUS_ONE === $g->severity;
            $isPrepared = QueryNormalizer::hasPlaceholders($g->sampleSql);
            $coveredCallers[$g->caller] = true;
            $displayCaller = $resolveTemplates ? $g->displayCaller() : Format::cleanFuncName($g->caller);
            $locStr = $resolveTemplates
                ? $g->tableLocation()
                : ('' !== $g->file ? basename(str_replace('\\', '/', $g->file)).($g->line > 0 ? ':'.$g->line : '') : $displayCaller);
            $fileStr = $resolveTemplates ? $g->sourceFile() : $g->file;
            $lineNum = $resolveTemplates ? $g->sourceLine() : $g->line;
            $node = $profile->resolveEventNode($g->nodeId, $g->caller);
            $loopParent = $isN1 && !$g->identicalRaw ? self::loopParentForNode($profile, $node, $g->count) : null;
            $interveningWrite = $isN1 && $g->identicalRaw ? self::sqlGroupHasInterveningWrite($profile, $g) : null;
            $cacheSafeRead = $isN1 && $g->identicalRaw && self::isPureCacheableSelect($g->sampleSql, $g->driver);
            $plan = $g->hasActionablePlan() ? $g->plan : null;

            $patternLabel = match (true) {
                $g->identicalRaw && !$cacheSafeRead => 'identical SQL (stateful or locking)',
                $g->identicalRaw && false === $interveningWrite => 'identical SQL (0 writes in between)',
                $g->identicalRaw && true === $interveningWrite => 'identical SQL (writes occurred in between)',
                $g->identicalRaw => 'identical SQL',
                $isPrepared => 'prepared (values not inspected)',
                $g->count > 1 => 'varying SQL',
                default => 'single query',
            };

            if ($isN1 && $g->identicalRaw && !$cacheSafeRead) {
                $advice = sprintf(
                    'Identical query ran %dx at %s, but it uses locking or stateful SQL that may not be safe to cache.',
                    $g->count,
                    $locStr,
                );
            } elseif ($isN1 && $g->identicalRaw && false === $interveningWrite) {
                $advice = sprintf(
                    'Identical query ran %dx at %s with zero writes in between. Caching the result in request memory avoids %d redundant queries.',
                    $g->count,
                    $locStr,
                    $g->count - 1,
                );
            } elseif ($isN1 && $g->identicalRaw) {
                $advice = sprintf('Same query %dx at %s.', $g->count, $locStr);
            } elseif ($isN1 && null !== $loopParent) {
                $parentName = Format::cleanFuncName($loopParent->func->name);
                $advice = sprintf(
                    '%s (%dx) called %s %dx at %s (%s total, %s avg). If rows can be loaded upfront, batch IDs with IN (...) or eager-load before the loop.',
                    $parentName,
                    $loopParent->calls,
                    $displayCaller,
                    $g->count,
                    $locStr,
                    Format::ns($g->totalNs),
                    Format::ns($g->avgNs()),
                );
            } elseif ($isN1) {
                $advice = $isPrepared
                    ? sprintf('Prepared query ran %dx from %s (%s total, %s avg; bound values not inspected).', $g->count, $displayCaller, Format::ns($g->totalNs), Format::ns($g->avgNs()))
                    : sprintf('Executed %dx from %s (%s total, %s avg).', $g->count, $displayCaller, Format::ns($g->totalNs), Format::ns($g->avgNs()));
            } else {
                $advice = sprintf('Max %s at %s (%s total).', Format::ns($g->maxNs), $locStr, Format::ns($g->totalNs));
            }

            if (null !== $plan) {
                $advice .= ' Query plan: '.$plan->headline().'.';
            }

            $metrics = [
                $g->async ? 'Sends' : 'Executions' => Format::count($g->count).'x',
                $g->async ? 'Total send' : 'Total SQL' => Format::ns($g->totalNs).' ('.Format::pct($g->totalNs, $duration).')',
                'Avg / Max' => Format::ns($g->avgNs()).' / '.Format::ns($g->maxNs),
                'Pattern' => $patternLabel,
            ];
            if (null !== $plan) {
                $metrics['Query plan'] = $plan->headline();
            }
            if (null !== $loopParent) {
                $metrics['Loop caller'] = Format::cleanFuncName($loopParent->func->name).' ('.$loopParent->calls.'x)';
            }
            $appCaller = self::attachAppCaller($profile, $metrics, $advice, $node);

            $out[] = new Diagnostic(
                kind: $isN1 ? ($g->identicalRaw ? Diagnostic::KIND_SQL_DUP : Diagnostic::KIND_N_PLUS_ONE) : Diagnostic::KIND_SQL_SLOW,
                badge: $isN1 ? ($g->identicalRaw ? 'DUP' : 'N+1') : 'SQL',
                title: $displayCaller,
                impact: sprintf('%dx · %s', $g->count, Format::ns($g->totalNs)),
                summary: $isN1
                    ? sprintf(
                        '%dx %s (%s of %s)',
                        $g->count,
                        $g->identicalRaw ? 'identical SQL' : ($isPrepared ? 'suspected N+1 (prepared)' : 'SQL loop'),
                        Format::pct($g->totalNs, $duration),
                        $timeLabel,
                    )
                    : (null !== $plan ? sprintf('Slow SQL max %s · %s', Format::ns($g->maxNs), $plan->headline()) : sprintf('Slow SQL max %s', Format::ns($g->maxNs))),
                advice: $advice,
                file: $fileStr,
                line: $lineNum,
                metrics: $metrics,
                callPath: $profile->callPathForNode($node),
                sqlQuery: $g->normalizedSql,
                sqlGroupIndex: $idx,
                funcId: $node?->funcId,
                appFuncId: $appCaller?->funcId,
                nodeId: $node?->id,
                appNodeId: $appCaller?->id,
                sqlPlan: $g->plan,
            );

            if (\count($out) >= 3) {
                break;
            }
        }

        // 1b. Actionable SQL query plan findings (correlated subqueries, subquery/full table scans, auto-index, filesort)
        $planDiagCount = 0;
        foreach ($profile->sqlGroups() as $idx => $g) {
            if (isset($emittedSqlGroups[$idx]) || !$g->hasActionablePlan() || null === $g->plan) {
                continue;
            }
            $plan = $g->plan;
            $coveredCallers[$g->caller] = true;
            $displayCaller = $resolveTemplates ? $g->displayCaller() : Format::cleanFuncName($g->caller);
            $locStr = $resolveTemplates
                ? $g->tableLocation()
                : ('' !== $g->file ? basename(str_replace('\\', '/', $g->file)).($g->line > 0 ? ':'.$g->line : '') : $displayCaller);
            $fileStr = $resolveTemplates ? $g->sourceFile() : $g->file;
            $lineNum = $resolveTemplates ? $g->sourceLine() : $g->line;
            $node = $profile->resolveEventNode($g->nodeId, $g->caller);

            $advice = $plan->advice($locStr);
            $metrics = [
                'Driver' => $plan->driver,
                'Plan' => $plan->headline(),
                'Executions' => Format::count($g->count).'x ('.Format::ns($g->totalNs).')',
            ];
            if (null !== $plan->estRows) {
                $metrics['Est. rows'] = Format::count($plan->estRows);
            }
            if (null !== $plan->cost) {
                $metrics['Planner cost'] = sprintf('%.2f', $plan->cost);
            }
            $appCaller = self::attachAppCaller($profile, $metrics, $advice, $node);

            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_SQL_PLAN,
                badge: $plan->primaryBadge(),
                title: $displayCaller,
                impact: null !== $plan->estRows
                    ? sprintf('%s · est %s rows', $plan->primaryBadge(), Format::count($plan->estRows))
                    : sprintf('%dx · %s', $g->count, Format::ns($g->totalNs)),
                summary: ucfirst($plan->headline()),
                advice: $advice,
                file: $fileStr,
                line: $lineNum,
                metrics: $metrics,
                callPath: $profile->callPathForNode($node),
                sqlQuery: $g->normalizedSql,
                sqlGroupIndex: $idx,
                funcId: $node?->funcId,
                appFuncId: $appCaller?->funcId,
                nodeId: $node?->id,
                appNodeId: $appCaller?->id,
                sqlPlan: $plan,
            );
            $planDiagCount++;
            if ($planDiagCount >= 3) {
                break;
            }
        }

        foreach (self::crossCallsiteReads($profile) as $read) {
            $out[] = $read;
        }

        // 2. Outgoing HTTP calls inside an open DB transaction
        $txHttp = $profile->transactionHttpEvents();
        if ([] !== $txHttp) {
            $txCount = \count($txHttp);
            $txWallNs = $profile->transactionHttpWallNs();
            $txDrvLabel = $profile->transactionDriverLabel();
            $hottestTx = $txHttp[0];
            foreach ($txHttp as $ev) {
                if ($ev->ns > $hottestTx->ns) {
                    $hottestTx = $ev;
                }
            }
            $txNode = $profile->resolveEventNode($hottestTx->nodeId, $hottestTx->caller);
            $txCaller = Format::cleanFuncName($hottestTx->caller);
            $txGroupIdx = null;
            foreach ($profile->httpGroups() as $idx => $hg) {
                if ($hg->inPdoTxCount > 0) {
                    $txGroupIdx = $idx;
                    break;
                }
            }
            $txAdvice = sprintf('%s ran %d HTTP %s (%s) inside an open %s transaction. Move external I/O outside if it does not require the transaction.', $txCaller, $txCount, 1 === $txCount ? 'call' : 'calls', Format::ns($txWallNs), $txDrvLabel);
            $txMetrics = [
                'HTTP in TX' => Format::count($txCount).'x',
                'HTTP time' => Format::ns($txWallNs).' ('.Format::pct($txWallNs, $duration).')',
                'Slowest call' => Format::ns($hottestTx->ns),
                'Caller' => $txCaller,
            ];
            $txApp = self::attachAppCaller($profile, $txMetrics, $txAdvice, $txNode);
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_TX_HTTP,
                badge: 'TX',
                title: sprintf('%d HTTP %s in %s transaction', $txCount, 1 === $txCount ? 'call' : 'calls', $txDrvLabel),
                impact: Format::ns($txWallNs),
                summary: sprintf('%s of external HTTP work while a %s transaction was open', Format::ns($txWallNs), $txDrvLabel),
                advice: $txAdvice,
                file: $hottestTx->file,
                line: $hottestTx->line,
                metrics: $txMetrics,
                callPath: $profile->callPathForNode($txNode),
                funcId: $txNode?->funcId,
                httpGroupIndex: $txGroupIdx,
                appFuncId: $txApp?->funcId,
                nodeId: $txNode?->id,
                appNodeId: $txApp?->id,
            );
        }

        // 3. Outgoing HTTP loops or slow HTTP calls
        $coveredChain = null;
        foreach ($profile->httpGroups() as $idx => $hg) {
            if (HttpGroup::SEVERITY_N_PLUS_ONE !== $hg->severity && HttpGroup::SEVERITY_SLOW !== $hg->severity) {
                continue;
            }
            $coveredCallers[$hg->caller] = true;
            $node = $profile->resolveEventNode($hg->nodeId, $hg->caller);
            $isLoop = HttpGroup::SEVERITY_N_PLUS_ONE === $hg->severity;
            $parallel = $hg->overlapNs > 0 || $hg->totalNs > $duration;
            $elapsed = Format::ns($hg->wallNs());
            $httpCaller = $resolveTemplates ? $hg->displayCaller() : Format::cleanFuncName($hg->caller);
            $metrics = [
                'Requests' => Format::count($hg->count).'x',
                'Total HTTP' => $elapsed.' ('.($parallel ? 'parallel' : Format::pct($hg->wallNs(), $duration)).')',
                'Avg / Max' => Format::ns($hg->avgNs()).' / '.Format::ns($hg->maxNs),
                'Caller' => $httpCaller,
            ];
            if ($isLoop && $hg->totalNs > $hg->maxNs) {
                foreach ($profile->httpChains() as $chain) {
                    if ($chain->covers($hg)) {
                        $coveredChain = $chain;
                        $metrics['Sequential'] = Format::ns($chain->totalNs).' (longest '.Format::ns($chain->longestNs).')';
                        break;
                    }
                }
            }
            $httpAdvice = sprintf('%dx %s from %s (%s elapsed, %s avg).', $hg->count, $hg->normalizedUrl, $httpCaller, $elapsed, Format::ns($hg->avgNs()));
            $httpApp = self::attachAppCaller($profile, $metrics, $httpAdvice, $node);
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_HTTP,
                badge: 'HTTP',
                title: $hg->normalizedUrl,
                impact: sprintf('%dx · %s', $hg->count, $elapsed),
                summary: $isLoop
                    ? ($parallel
                        ? sprintf('%d HTTP calls (%s cumulative)', $hg->count, Format::ns($hg->totalNs))
                        : sprintf('%d HTTP calls (%s of %s)', $hg->count, Format::pct($hg->totalNs, $duration), $timeLabel))
                    : sprintf('Slow HTTP %s', Format::ns($hg->maxNs)),
                advice: $httpAdvice,
                file: $hg->file,
                line: $hg->line,
                metrics: $metrics,
                callPath: $profile->callPathForNode($node),
                funcId: $node?->funcId,
                httpGroupIndex: $idx,
                appFuncId: $httpApp?->funcId,
                nodeId: $node?->id,
                appNodeId: $httpApp?->id,
            );
            break;
        }

        // 3b. Sequential outgoing HTTP calls (report observed sequential time without assuming independence)
        foreach ($profile->httpChains() as $chain) {
            $saveable = $chain->saveableNs();
            if ($saveable < 2_000_000) {
                continue;
            }
            if ($chain === $coveredChain) {
                continue;
            }
            $coveredCallers[$chain->caller] = true;
            $groupIdx = null;
            $groupNodeId = -1;
            foreach ($profile->httpGroups() as $idx => $hg) {
                if ($chain->startsAt($hg)) {
                    $groupIdx = $idx;
                    $groupNodeId = $hg->nodeId;
                    break;
                }
            }
            $node = $profile->resolveEventNode($groupNodeId, $chain->caller);
            $seqAdvice = sprintf('%d back-to-back HTTP calls took %s (longest %s). Parallelizing only helps if requests are independent.', $chain->count, Format::ns($chain->totalNs), Format::ns($chain->longestNs));
            $seqMetrics = [
                'Calls' => Format::count($chain->count).' back-to-back',
                'Sequential' => Format::ns($chain->totalNs).' ('.Format::pct($chain->totalNs, $duration).')',
                'Longest call' => Format::ns($chain->longestNs),
                'Rest of chain' => Format::ns($saveable),
            ];
            $seqApp = self::attachAppCaller($profile, $seqMetrics, $seqAdvice, $node);
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_HTTP_SEQ,
                badge: 'SEQ',
                title: sprintf('%d sequential HTTP calls', $chain->count),
                impact: Format::ns($chain->totalNs).' seq',
                summary: sprintf('%s sequential across %d calls (longest %s, %s of %s)', Format::ns($chain->totalNs), $chain->count, Format::ns($chain->longestNs), Format::pct($chain->totalNs, $duration), $timeLabel),
                advice: $seqAdvice,
                file: $chain->file,
                line: $chain->line,
                metrics: $seqMetrics,
                callPath: $profile->callPathForNode($node),
                funcId: $node?->funcId,
                httpGroupIndex: $groupIdx,
                endpoints: $chain->endpoints,
                appFuncId: $seqApp?->funcId,
                nodeId: $node?->id,
                appNodeId: $seqApp?->id,
            );
            break;
        }

        // 3c. Redis direct loops, failed/discarded batches, or slow Redis calls
        foreach ($profile->redisGroups() as $idx => $rg) {
            if (RedisGroup::SEVERITY_OK === $rg->severity || RedisGroup::SEVERITY_TIMEOUT === $rg->severity) {
                continue;
            }
            $coveredCallers[$rg->caller] = true;
            $node = $profile->resolveEventNode($rg->nodeId, $rg->caller);
            $isLoop = RedisGroup::SEVERITY_LOOP === $rg->severity;
            $isFail = RedisGroup::SEVERITY_FAIL === $rg->severity;
            $redisCaller = $resolveTemplates ? $rg->displayCaller() : Format::cleanFuncName($rg->caller);
            $redisLoc = $resolveTemplates
                ? $rg->tableLocation()
                : ('' !== $rg->file ? basename(str_replace('\\', '/', $rg->file)).($rg->line > 0 ? ':'.$rg->line : '') : $redisCaller);
            $redisAdvice = match (true) {
                $isLoop => sprintf('%s called direct Redis %s %dx (%s client time). Consider batching with MGET/MSET or pipeline().', $redisCaller, $rg->cmd, $rg->count, Format::ns($rg->totalNs)),
                $rg->discarded => sprintf('%s queued %d commands and discarded the %s batch.', $redisCaller, $rg->totalCmds, $rg->mode),
                $isFail => sprintf('%s failed Redis %s at %s.', $redisCaller, $rg->cmd, $redisLoc),
                default => sprintf('Slowest Redis %s took %s at %s.', $rg->cmd, Format::ns($rg->maxNs), $redisLoc),
            };
            $redisMetrics = [
                'Calls' => Format::count($rg->count).'x',
                'Commands' => Format::count($rg->totalCmds),
                'Keys' => Format::count($rg->totalKeys),
                'Client time' => Format::ns($rg->totalNs).' ('.Format::pct($rg->totalNs, $duration).')',
            ];
            $redisApp = self::attachAppCaller($profile, $redisMetrics, $redisAdvice, $node);
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_REDIS,
                badge: 'RDS',
                title: $rg->summaryLabel(),
                impact: sprintf('%dx · %s', $rg->count, Format::ns($rg->totalNs)),
                summary: match (true) {
                    $isLoop => sprintf('%dx direct Redis %s (%s of %s)', $rg->count, $rg->cmd, Format::pct($rg->totalNs, $duration), $timeLabel),
                    $rg->discarded => sprintf('Discarded Redis %s (%d queued %s)', strtoupper($rg->mode), $rg->totalCmds, 1 === $rg->totalCmds ? 'cmd' : 'cmds'),
                    $isFail => sprintf('Failed Redis %s (%s)', $rg->cmd, Format::ns($rg->totalNs)),
                    default => sprintf('Slow Redis %s max %s', $rg->cmd, Format::ns($rg->maxNs)),
                },
                advice: $redisAdvice,
                file: $rg->file,
                line: $rg->line,
                metrics: $redisMetrics,
                callPath: $profile->callPathForNode($node),
                funcId: $node?->funcId,
                redisGroupIndex: $idx,
                appFuncId: $redisApp?->funcId,
                nodeId: $node?->id,
                appNodeId: $redisApp?->id,
            );
            break;
        }

        // session_start() includes handler I/O and decoding as well as any lock wait.
        $hasSessionDiag = $profile->hasSessionFinding();
        if ($hasSessionDiag) {
            $sessNode = $profile->nodes[$profile->sessionNodeId] ?? $profile->hottestNodeByName('session_start');
            $parentNode = (null !== $sessNode && $sessNode->parentId >= 0) ? ($profile->nodes[$sessNode->parentId] ?? null) : null;
            $callerName = '' !== $profile->sessionCaller
                ? Format::cleanFuncName($profile->sessionCaller)
                : (null !== $parentNode ? Format::cleanFuncName($parentNode->func->name) : 'session_start');
            $sessFile = '' !== $profile->sessionFile ? $profile->sessionFile : ($parentNode?->func->file ?? '');
            $sessLine = $profile->sessionLine > 0 ? $profile->sessionLine : ($parentNode?->func->line ?? 0);
            if ('' !== $profile->sessionCaller) {
                $coveredCallers[$profile->sessionCaller] = true;
            }
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_SESSION,
                badge: 'SESS',
                title: 'session_start()',
                impact: Format::ns($profile->sessionNs),
                summary: 'Slowest call in '.$callerName,
                advice: 'Check the session handler. If requests share a lock, call session_write_close() earlier.',
                file: $sessFile,
                line: $sessLine,
                metrics: [
                    'Total' => Format::ns($profile->sessionNs).' ('.Format::pct($profile->sessionNs, $duration).')',
                    'Slowest' => $profile->sessionMaxNs > 0 ? Format::ns($profile->sessionMaxNs) : 'n/a',
                    'Calls' => Format::count($profile->sessionCalls),
                    'Caller' => $callerName,
                ],
                callPath: $profile->callPathForNode($sessNode),
                funcId: $sessNode?->funcId,
                nodeId: $sessNode?->id,
            );
        }

        // 3. Cyclic GC pause finding
        if ($profile->gcRuns > 0 && ($profile->gcNs >= 2_000_000 || ($profile->gcNs / $duration) >= 0.05 || $profile->gcRuns >= 3)) {
            $gcNode = $profile->hottestNodeByName('{gc}');
            $parentNode = (null !== $gcNode && $gcNode->parentId >= 0) ? ($profile->nodes[$gcNode->parentId] ?? null) : null;
            $triggerName = null !== $parentNode ? Format::cleanFuncName($parentNode->func->name) : '{gc}';
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_GC,
                badge: 'GC',
                title: $triggerName,
                impact: sprintf('%dx · %s', $profile->gcRuns, Format::ns($profile->gcNs)),
                summary: sprintf('%d GC %s (%s of %s, %s collected)', $profile->gcRuns, 1 === $profile->gcRuns ? 'run' : 'runs', Format::pct($profile->gcNs, $duration), $timeLabel, Format::count($profile->gcCollected)),
                advice: sprintf('GC freed %s in total.', Format::bytes($profile->gcFreedBytes)),
                file: $parentNode?->func->file ?? '',
                line: $parentNode?->func->line ?? 0,
                metrics: [
                    'GC Runs' => Format::count($profile->gcRuns),
                    'GC Pause' => Format::ns($profile->gcNs).' ('.Format::pct($profile->gcNs, $duration).')',
                    'Collected' => Format::count($profile->gcCollected),
                    'Freed' => Format::bytes($profile->gcFreedBytes),
                ],
                callPath: $profile->callPathForNode($gcNode),
                funcId: $gcNode?->funcId,
                nodeId: $gcNode?->id,
            );
        }

        // 4. PHP file compilation
        if ($profile->compileCount >= 10 && $profile->compileNs >= 2_000_000 && ($profile->compileNs / $duration) >= 0.05) {
            $cmpNode = $profile->hottestNodeByName('{compile}');
            $parentNode = (null !== $cmpNode && $cmpNode->parentId >= 0) ? ($profile->nodes[$cmpNode->parentId] ?? null) : null;
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_COMPILE,
                badge: 'CMP',
                title: sprintf('%d PHP files compiled', $profile->compileCount),
                impact: Format::ns($profile->compileNs),
                summary: sprintf('Compilation took %s of %s', Format::pct($profile->compileNs, $duration), $timeLabel),
                advice: sprintf('%d files compiled in %s.', $profile->compileCount, Format::ns($profile->compileNs)),
                file: $parentNode?->func->file ?? '',
                line: $parentNode?->func->line ?? 0,
                metrics: [
                    'Compiled' => Format::count($profile->compileCount).' files',
                    'Compile Time' => Format::ns($profile->compileNs).' ('.Format::pct($profile->compileNs, $duration).')',
                    'Avg / File' => Format::ns(intdiv($profile->compileNs, max(1, $profile->compileCount))),
                ],
                callPath: $profile->callPathForNode($cmpNode),
                funcId: $cmpNode?->funcId,
                nodeId: $cmpNode?->id,
            );
        }

        // 4b. Worker cross-job heap and live object retention (measured outside functions at job start/end)
        $maxClassGrowth = 0;
        foreach ($profile->workerGrownClasses as $gc) {
            if ($gc['delta'] > $maxClassGrowth) {
                $maxClassGrowth = $gc['delta'];
            }
        }
        $objDelta = $profile->workerLiveObjectsDelta ?? 0;
        $gcRootsDelta = $profile->workerGcRootsDelta ?? 0;
        if (1 === $profile->processes
            && null !== $profile->workerRetainedBytes
            && ($profile->workerRetainedBytes >= 65_536 || $objDelta >= 10 || $maxClassGrowth >= 10)
        ) {
            $retStr = Format::signedBytes($profile->workerRetainedBytes);
            $topClasses = [];
            foreach (\array_slice($profile->workerGrownClasses, 0, 3) as $gc) {
                $topClasses[] = sprintf('%s +%d (%d live)', $gc['class'], $gc['delta'], $gc['live']);
            }
            $truncNote = $profile->workerObjectsTruncated ? ' (object scan truncated)' : '';
            if ($profile->workerRetainedBytes < 65_536 && $maxClassGrowth >= 10 && [] !== $topClasses) {
                $retAdvice = sprintf(
                    '%s grew while overall worker heap changed by %s (GC likely freed unrelated memory during this job)%s. Compare multiple jobs to verify retention.',
                    implode(', ', $topClasses),
                    $retStr,
                    $truncNote,
                );
            } elseif ([] !== $topClasses) {
                $retAdvice = sprintf(
                    'Worker heap grew by %s and %+d live objects on this job (%s)%s. Single-job growth can reflect warmup, uncollected cycles, or retained references; compare multiple jobs to verify.',
                    $retStr,
                    $objDelta,
                    implode(', ', $topClasses),
                    $truncNote,
                );
            } elseif ($objDelta > 0 || $profile->workerObjectsTruncated) {
                $retAdvice = sprintf(
                    'Worker heap grew by %s and %+d live objects on this job%s. Class breakdown was incomplete due to scan limits; compare multiple jobs to verify retention.',
                    $retStr,
                    $objDelta,
                    $truncNote,
                );
            } else {
                $retAdvice = sprintf(
                    'Worker heap grew by %s on this job with no live object growth (likely strings or arrays). Compare multiple jobs to verify retention.',
                    $retStr,
                );
            }
            $retMetrics = [
                'Start -> End' => Format::bytes($profile->workerStartMemBytes ?? 0).' -> '.Format::bytes($profile->workerEndMemBytes ?? 0),
                'Retained' => $retStr,
                'Live Objects' => sprintf('%+d', $objDelta),
                'GC Roots' => sprintf('%+d', $gcRootsDelta),
            ];
            if ([] !== $topClasses) {
                $retMetrics['Grown Classes'] = implode(', ', $topClasses);
            }
            $impactStr = $profile->workerRetainedBytes < 65_536 && [] !== $profile->workerGrownClasses
                ? sprintf('+%d objs · %s', $profile->workerGrownClasses[0]['delta'], $retStr)
                : $retStr.($objDelta > 0 ? sprintf(' · +%d objs', $objDelta) : '');
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_RETENTION,
                badge: 'RET',
                title: [] !== $profile->workerGrownClasses ? $profile->workerGrownClasses[0]['class'] : 'Worker heap retention',
                impact: $impactStr,
                summary: [] !== $topClasses
                    ? sprintf('%s retained, %s', $retStr, $topClasses[0])
                    : sprintf('%s retained across job', $retStr),
                advice: $retAdvice,
                file: '',
                line: 0,
                metrics: $retMetrics,
                callPath: [],
            );
        }

        // 5. Top userland memory allocator (prefers high net memory during call when >= 512 KB)
        $memPick = null;
        foreach ($profile->sortedFuncs('self_net') as $f) {
            if ($f->internal || str_starts_with($f->name, '{main')) {
                continue;
            }
            if ($f->selfNetAlloc >= 512 * 1024) {
                $memPick = $f;
            }
            break;
        }
        if (null === $memPick) {
            foreach ($profile->sortedFuncs('self_alloc') as $f) {
                if ($f->internal || str_starts_with($f->name, '{main')) {
                    continue;
                }
                if ($f->selfAlloc >= 512 * 1024 || ($f->selfAlloc / $totalAlloc) >= 0.25) {
                    $memPick = $f;
                }
                break;
            }
        }
        if (null !== $memPick) {
            $node = $profile->hottestNodeForFunc($memPick->id, 'memory');
            $netStr = Format::signedBytes($memPick->selfNetAlloc);
            $memAdvice = sprintf('%s allocated %s self (%s net during call, %s incl).', Format::cleanFuncName($memPick->name), Format::bytes($memPick->selfAlloc), $netStr, Format::bytes($memPick->inclAlloc));
            $memMetrics = [
                'Self Alloc' => Format::bytes($memPick->selfAlloc).' ('.Format::pct($memPick->selfAlloc, $totalAlloc).')',
                'Self Net' => $netStr,
                'Incl Alloc' => Format::bytes($memPick->inclAlloc),
                'Calls' => Format::count($memPick->calls),
            ];
            $memApp = self::attachAppCaller($profile, $memMetrics, $memAdvice, $node);
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_MEMORY,
                badge: 'MEM',
                title: Format::cleanFuncName($memPick->name),
                impact: $memPick->selfNetAlloc >= 512 * 1024
                    ? $netStr.' net'
                    : Format::bytes($memPick->selfAlloc).' alloc',
                summary: sprintf('%s allocated, %s net', Format::bytes($memPick->selfAlloc), $netStr),
                advice: $memAdvice,
                file: $memPick->file,
                line: $memPick->line,
                metrics: $memMetrics,
                callPath: $profile->callPathForNode($node),
                funcId: $memPick->id,
                appFuncId: $memApp?->funcId,
                nodeId: $node?->id,
                appNodeId: $memApp?->id,
            );
        }

        // 6. Function self time includes waits. CPU time is measured per request.
        foreach ($profile->sortedFuncs('self_ns') as $f) {
            if (str_starts_with($f->name, '{main') || $f->isEngineSynthetic()) {
                continue;
            }
            if (str_starts_with($f->name, 'PDO')
                || str_starts_with($f->name, 'mysqli')
                || str_starts_with($f->name, 'SQLite3')
                || str_starts_with($f->name, 'pg_')
                || str_starts_with($f->name, 'curl_')
                || str_starts_with($f->name, 'Redis::')
                || str_starts_with($f->name, 'RedisCluster::')
                || ($hasSessionDiag && 'session_start' === $f->name)
                || isset($coveredCallers[$f->name])
            ) {
                continue;
            }
            if (($f->selfNs / $duration) < 0.03) {
                break;
            }
            $already = false;
            foreach ($out as $existing) {
                if ($existing->funcId === $f->id) {
                    $already = true;
                    break;
                }
            }
            if ($already) {
                continue;
            }
            $node = $profile->hottestNodeForFunc($f->id);
            $cleanName = Format::cleanFuncName($f->name);
            $cpuAdvice = sprintf('%s averaged %s self per call.', $cleanName, Format::ns(intdiv($f->selfNs, max(1, $f->calls))));
            $cpuMetrics = [
                'Self Time' => Format::ns($f->selfNs).' ('.Format::pct($f->selfNs, $duration).')',
                'Incl Time' => Format::ns($f->inclNs).' ('.Format::pct($f->inclNs, $duration).')',
                'Self Alloc' => Format::bytes($f->selfAlloc),
                'Calls' => Format::count($f->calls),
            ];
            $cpuApp = self::attachAppCaller($profile, $cpuMetrics, $cpuAdvice, $node);
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_CPU,
                badge: 'SELF',
                title: $cleanName,
                impact: Format::ns($f->selfNs).' self',
                summary: sprintf('%s of %s across %s %s', Format::pct($f->selfNs, $duration), $timeLabel, Format::count($f->calls), 1 === $f->calls ? 'call' : 'calls'),
                advice: $cpuAdvice,
                file: $f->file,
                line: $f->line,
                metrics: $cpuMetrics,
                callPath: $profile->callPathForNode($node),
                funcId: $f->id,
                appFuncId: $cpuApp?->funcId,
                nodeId: $node?->id,
                appNodeId: $cpuApp?->id,
            );
            break;
        }

        return $out;
    }


    /**
     * Attach the nearest application caller to a vendor or internal finding
     * without leaking full local directory paths in browser reports.
     *
     * @param array<string, string> $metrics
     */
    protected static function attachAppCaller(Profile $profile, array &$metrics, string &$advice, ?CallNode $node): ?CallNode
    {
        $app = $profile->nearestAppCaller($node);
        if (null === $app) {
            return null;
        }

        $appName = Format::cleanFuncName($app->func->name);
        $appLoc = '' !== $app->func->file
            ? basename(str_replace('\\', '/', $app->func->file)).($app->func->line > 0 ? ':'.$app->func->line : '')
            : '';
        $label = '' !== $appLoc ? "{$appName} ({$appLoc})" : $appName;
        $metrics['App caller'] = $label;

        if (!str_contains($advice, $appName)) {
            $advice .= " Triggered by {$label}.";
        } elseif ('' !== $appLoc && !str_contains($advice, $appLoc)) {
            $advice .= " App source: {$appLoc}.";
        }

        return $app;
    }

    /**
     * Walks up the verified call tree to find the nearest enclosing caller invoked fewer times than the loop.
     */
    protected static function loopParentForNode(Profile $profile, ?CallNode $node, int $repeatCount): ?CallNode
    {
        if (null === $node || $repeatCount < 2) {
            return null;
        }
        $seen = [$node->id => true];
        $cur = $node->parentId >= 0 ? ($profile->nodes[$node->parentId] ?? null) : null;
        while (null !== $cur && !isset($seen[$cur->id])) {
            $seen[$cur->id] = true;
            if (!$cur->func->internal && !$cur->func->isEngineSynthetic() && !str_starts_with($cur->func->name, '{main') && $cur->calls < $repeatCount) {
                return $cur;
            }
            $cur = $cur->parentId >= 0 ? ($profile->nodes[$cur->parentId] ?? null) : null;
        }

        return null;
    }

    /**
     * Compare exact reads separately from the normalized per-callsite groups used for N+1 checks.
     *
     * @return list<Diagnostic>
     */
    public static function crossCallsiteReads(Profile $profile): array
    {
        if ($profile->sqlRedacted || \count($profile->sqlGroups()) < 2) {
            return [];
        }

        // Keep only the first event per statement until a second location appears.
        $first = $counts = $sites = [];
        foreach ($profile->sqlEvents as $event) {
            if (null === $event->process || '' === $event->file || $event->line <= 0) {
                continue;
            }
            $key = $event->process."\0".$event->connId."\0".$event->driver."\0".($event->async ? '1' : '0').hash('xxh128', $event->sql, true);
            if (3 === \count($sites) && !isset($sites[$key])) {
                continue;
            }
            if (!isset($first[$key])) {
                $first[$key] = $event;
                continue;
            }
            $initial = $first[$key];
            if (false === $initial || $initial->sql !== $event->sql) {
                continue;
            }
            $counts[$key] = ($counts[$key] ?? 1) + 1;
            if ($initial->file === $event->file && $initial->line === $event->line) {
                continue;
            }
            if (!isset($sites[$key]) && (str_ends_with($event->sql, '[truncated]')
                || QueryNormalizer::hasPlaceholders($event->sql)
                || !self::isPureCacheableSelect($event->sql, $event->driver))) {
                $first[$key] = false;
                continue;
            }
            $sites[$key][$event->file.':'.$event->line] = $event;
        }

        $out = [];
        foreach ($sites as $key => $others) {
            $event = $first[$key];
            $locations = [];
            foreach ([$event, ...\array_slice($others, 0, 2)] as $site) {
                $file = basename(str_replace('\\', '/', $site->file));
                $locations[] = Format::truncateLocation($file.':'.$site->line, 32);
            }
            $count = 1 + \count($others);
            if ($count > 3) {
                $locations[] = '+'.($count - 3).' more';
            }
            $node = $profile->resolveEventNode($event->nodeId, $event->caller);
            $out[] = new Diagnostic(
                kind: Diagnostic::KIND_SQL_DUP,
                badge: 'XDUP',
                title: 'Repeated SQL read',
                impact: $counts[$key].'x',
                summary: sprintf('%dx across %d callsites', $counts[$key], $count),
                advice: implode(', ', $locations),
                file: $event->file,
                line: $event->line,
                metrics: ['Executions' => (string) $counts[$key], 'Callsites' => (string) $count],
                callPath: $profile->callPathForNode($node),
                sqlQuery: QueryNormalizer::normalize($event->sql, $event->driver),
                funcId: $node?->funcId,
                nodeId: $node?->id,
            );
        }

        return $out;
    }

    /**
     * Strip SQL comments, quoted strings, and quoted identifiers conservatively.
     *
     * Returns null when backslash-quote escapes make string boundaries ambiguous across dialects.
     */
    protected static function stripSqlCommentsAndStrings(string $sql, string $driver = ''): ?string
    {
        if (str_starts_with($sql, "\xEF\xBB\xBF")) {
            $sql = substr($sql, 3);
        }
        if (str_contains($sql, "\\'") || str_contains($sql, '\\"')) {
            return null;
        }
        $commentHash = 'pgsql' !== $driver && 'sqlite' !== $driver ? '|#[^\r\n]*' : '';
        $pattern = '~(?<![\w$])(?<tag>\$(?:[a-zA-Z_]\w*)?\$)[\s\S]*?(?:\k<tag>|\z)|/\*[\s\S]*?\*/|--[^\r\n]*'.$commentHash.'|`(?:``|[^`]++)*+`|\'(?:\'\'|[^\'\\\\]++)*+\'|"(?:""|[^"\\\\]++)*+"~';
        $stripped = preg_replace($pattern, ' ', $sql);
        if (null === $stripped) {
            return null;
        }
        // Unclosed quote or ambiguous tail: bail out conservatively instead of trusting partial strips.
        if (str_contains($stripped, "'") || str_contains($stripped, '"') || str_contains($stripped, '`') || str_contains($stripped, '/*')) {
            return null;
        }

        return trim($stripped);
    }

    /**
     * Determine whether an SQL statement is strictly a single read-only query.
     */
    protected static function isReadOnlySql(string $rawSql, string $driver = ''): bool
    {
        $clean = self::stripSqlCommentsAndStrings($rawSql, $driver);
        if (null === $clean || '' === $clean) {
            return false;
        }
        $trimmed = rtrim($clean, "; \t\n\r\f\v");
        // Multi-statement SQL (e.g. `SELECT 1; DELETE FROM t`) is never assumed read-only.
        if ('' === $trimmed || str_contains($trimmed, ';')) {
            return false;
        }
        if (1 === preg_match('/^PRAGMA\b/i', $trimmed)) {
            return !str_contains($trimmed, '=');
        }
        if (1 === preg_match('/\bINTO\b/i', $trimmed)) {
            return false;
        }
        if (1 === preg_match('/^WITH\b/i', $trimmed)) {
            return 1 !== preg_match('/\b(?:INSERT|UPDATE|DELETE|MERGE|REPLACE|CREATE|ALTER|DROP|TRUNCATE|CALL|DO)\b/i', $trimmed);
        }

        return 1 === preg_match('/^(?:SELECT|SHOW|EXPLAIN|DESCRIBE|DESC)\b/i', $trimmed);
    }

    /**
     * Determine whether a SELECT query is free of row locks, writes, and stateful/time calls.
     */
    protected static function isPureCacheableSelect(string $rawSql, string $driver = ''): bool
    {
        if (!self::isReadOnlySql($rawSql, $driver)) {
            return false;
        }
        $clean = self::stripSqlCommentsAndStrings($rawSql, $driver);
        if (null === $clean || '' === $clean) {
            return false;
        }
        if (1 !== preg_match('/^(?:SELECT|WITH)\b/i', $clean)) {
            return false;
        }
        if (1 === preg_match('/\bFOR\s+(?:UPDATE|SHARE|NO\s+KEY\s+UPDATE|KEY\s+SHARE)\b|\bLOCK\s+IN\s+SHARE\s+MODE\b/i', $clean)) {
            return false;
        }
        if (1 === preg_match('/\b(?:CURRENT_TIMESTAMP|CURRENT_DATE|CURRENT_TIME|LOCALTIME|LOCALTIMESTAMP|SYSDATE)\b/i', $clean)) {
            return false;
        }

        return 1 !== preg_match(
            '/\b(?:nextval|setval|currval|lastval|last_insert_id|found_rows|row_count|rand|random|uuid|uuid_short|gen_random_uuid|now|clock_timestamp|statement_timestamp|sleep|pg_sleep|pg_advisory_lock|pg_try_advisory_lock|get_lock|release_lock|set_config)\s*\(/i',
            $clean,
        );
    }

    /**
     * Checks whether any non-read SQL statement executed between the first and last occurrence
     * of an identical raw SQL group. Returns null when captures are incomplete or merged.
     */
    protected static function sqlGroupHasInterveningWrite(Profile $profile, SqlGroup $g): ?bool
    {
        if (1 !== $profile->processes || $profile->sqlDropped > 0 || !$g->identicalRaw || $g->count < 2) {
            return null;
        }
        $first = null;
        $last = null;
        foreach ($profile->sqlEvents as $idx => $ev) {
            if ($ev->driver === $g->driver
                && $ev->async === $g->async
                && $ev->caller === $g->caller
                && $ev->file === $g->file
                && $ev->line === $g->line
                && QueryNormalizer::normalize($ev->sql, $ev->driver) === $g->normalizedSql
            ) {
                if (null === $first) {
                    $first = $idx;
                }
                $last = $idx;
            }
        }
        if (null === $first || null === $last || $last <= $first) {
            return null;
        }
        for ($i = $first + 1; $i < $last; $i++) {
            if (!self::isReadOnlySql($profile->sqlEvents[$i]->sql, $profile->sqlEvents[$i]->driver)) {
                return true;
            }
        }

        return false;
    }

}
