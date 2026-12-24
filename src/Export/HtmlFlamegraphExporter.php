<?php

declare(strict_types=1);

namespace ZendTop\Export;

use ZendTop\Format;
use ZendTop\Profile\CallNode;
use ZendTop\Profile\HttpEvent;
use ZendTop\Profile\Profile;
use ZendTop\Profile\ProfileDiff;
use ZendTop\Profile\RedisEvent;
use ZendTop\Profile\SqlEvent;
use ZendTop\Sql\QueryNormalizer;
use ZendTop\Sql\UrlNormalizer;

final class HtmlFlamegraphExporter
{
    private const MAX_WATERFALL_EVENTS = 250;

    /**
     * Builds the sanitized view model shared by offline HTML exports and the local web UI.
     * Omits raw SQL literals, raw URLs/credentials, Redis keys/values, source code, and absolute paths.
     *
     * @return array<string, mixed>
     */
    public static function buildViewModel(Profile $profile, ?ProfileDiff $diff = null): array
    {
        // Emit flat nodes (constant JSON depth = 3) so arbitrarily deep recursion (300+ / 5000+)
        // never hits PHP's json_encode depth limit or PHP/JS call-stack recursion limits.
        $funcMeta = [];
        $nodes = [];
        foreach ($profile->nodes as $n) {
            $fid = $n->funcId;
            if (!isset($funcMeta[$fid])) {
                $f = $n->func;
                $funcMeta[$fid] = [
                    'name' => Format::cleanFuncName($f->name),
                    'short' => Format::shortName($f->name, 42),
                    'loc' => self::location($f->file, $f->line, '[internal]'),
                    'internal' => $f->internal,
                    'vendor' => $f->isVendorOrCore(),
                ];
            }
            $fm = $funcMeta[$fid];
            $nodes[] = [
                'id' => $n->id,
                'parent' => $n->parentId,
                'name' => $fm['name'],
                'short' => $fm['short'],
                'loc' => $fm['loc'],
                'internal' => $fm['internal'],
                'vendor' => $fm['vendor'],
                'calls' => $n->calls,
                'selfNs' => $n->selfNs,
                'inclNs' => $n->inclNs,
                'selfAlloc' => $n->selfAlloc,
                'inclAlloc' => $n->inclAlloc,
                'selfNet' => $n->selfNetAlloc,
            ];
        }

        // Omit raw SQL samples; emit normalized SQL and sanitized HTTP URLs only.
        $sqlGroups = [];
        foreach ($profile->sqlGroups() as $g) {
            $resolved = self::caller($profile, $g->nodeId, $g->caller);
            $sqlGroups[] = [
                'severity' => $g->severity,
                'identical' => $g->identicalRaw,
                'driver' => $g->driver,
                'async' => $g->async,
                'count' => $g->count,
                'totalNs' => $g->totalNs,
                'avgNs' => $g->avgNs(),
                'maxNs' => $g->maxNs,
                'loc' => self::location($g->file, $g->line, $g->caller),
                'caller' => Format::cleanFuncName($g->caller),
                'nodeId' => null !== $resolved ? $resolved->id : null,
                'callPath' => null !== $resolved ? $profile->callPathForNode($resolved) : [],
                'sql' => $g->normalizedSql,
                'dtorNote' => $profile->sqlGroupDtorSummary($g),
            ];
        }

        $httpGroups = [];
        foreach ($profile->httpGroups() as $hg) {
            $resolved = self::caller($profile, $hg->nodeId, $hg->caller);
            $httpGroups[] = [
                'severity' => $hg->severity,
                'inPdoTx' => $hg->inPdoTxCount,
                'count' => $hg->count,
                'wallNs' => $hg->wallNs(),
                'avgNs' => $hg->avgNs(),
                'maxNs' => $hg->maxNs,
                'loc' => self::location($hg->file, $hg->line, $hg->caller),
                'caller' => $hg->displayCaller(),
                'nodeId' => null !== $resolved ? $resolved->id : null,
                'callPath' => null !== $resolved ? $profile->callPathForNode($resolved) : [],
                'url' => $hg->normalizedUrl,
            ];
        }

        $redisGroups = [];
        foreach ($profile->redisGroups() as $rg) {
            $resolved = self::caller($profile, $rg->nodeId, $rg->caller);
            $redisGroups[] = [
                'severity' => $rg->severity,
                'mode' => $rg->mode,
                'count' => $rg->count,
                'cmds' => $rg->totalCmds,
                'keys' => $rg->totalKeys,
                'totalNs' => $rg->totalNs,
                'avgNs' => $rg->avgNs(),
                'maxNs' => $rg->maxNs,
                'loc' => self::location($rg->file, $rg->line, $rg->caller),
                'caller' => $rg->displayCaller(),
                'nodeId' => null !== $resolved ? $resolved->id : null,
                'callPath' => null !== $resolved ? $profile->callPathForNode($resolved) : [],
                'label' => $rg->summaryLabel(),
                'dtorNote' => $profile->redisGroupDtorSummary($rg),
            ];
        }

        $httpChains = [];
        foreach ($profile->httpChains() as $chain) {
            $saveable = $chain->saveableNs();
            if ($saveable < 2_000_000) {
                continue;
            }
            $httpChains[] = [
                'count' => $chain->count,
                'totalNs' => $chain->totalNs,
                'longestNs' => $chain->longestNs,
                'saveableNs' => $saveable,
                'loc' => self::location($chain->file, $chain->line, $chain->caller),
                'endpoints' => $chain->endpoints,
            ];
        }

        // Older captures have no offsets. Only format rows the viewer can display.
        $events = [];
        $startKeys = [];
        $negDurKeys = [];
        $orderKeys = [];
        $order = 0;
        foreach ($profile->sqlEvents as $ev) {
            if (null === $ev->startNs) {
                continue;
            }
            $events[] = $ev;
            $startKeys[] = $ev->startNs;
            $negDurKeys[] = -$ev->ns;
            $orderKeys[] = $order++;
        }
        foreach ($profile->httpEvents as $ev) {
            if (null === $ev->startNs) {
                continue;
            }
            $events[] = $ev;
            $startKeys[] = $ev->startNs;
            $negDurKeys[] = -$ev->ns;
            $orderKeys[] = $order++;
        }
        foreach ($profile->redisEvents as $ev) {
            if (null === $ev->startNs) {
                continue;
            }
            $events[] = $ev;
            $startKeys[] = $ev->startNs;
            $negDurKeys[] = -$ev->ns;
            $orderKeys[] = $order++;
        }
        if (\count($events) > 1) {
            array_multisort(
                $startKeys, \SORT_ASC, \SORT_NUMERIC,
                $negDurKeys, \SORT_ASC, \SORT_NUMERIC,
                $orderKeys, \SORT_ASC, \SORT_NUMERIC,
                $events,
            );
        }

        $timeline = [];
        foreach (\array_slice($events, 0, self::MAX_WATERFALL_EVENTS) as $ev) {
            if ($ev instanceof SqlEvent) {
                $label = QueryNormalizer::normalize($ev->sql, $ev->driver);
                $kind = 'sql';
            } elseif ($ev instanceof RedisEvent) {
                $label = 'direct' === $ev->mode
                    ? ($ev->keys > 0 ? sprintf('%s (%d keys)', $ev->cmd, $ev->keys) : $ev->cmd)
                    : sprintf('%s (%d cmds, %d keys)', $ev->cmd, $ev->cmds, $ev->keys);
                $kind = 'redis';
            } else {
                $label = UrlNormalizer::normalize($ev->url);
                $kind = 'http';
            }
            $resolved = self::caller($profile, $ev->nodeId, $ev->caller);
            $timeline[] = [
                'kind' => $kind,
                'inPdoTx' => $ev instanceof HttpEvent && $ev->inPdoTx,
                'startNs' => max(0, $ev->startNs),
                'ns' => max(0, $ev->ns),
                'label' => $label,
                'loc' => self::location($ev->file, $ev->line, $ev->caller),
                'nodeId' => null !== $resolved ? $resolved->id : null,
            ];
        }

        $diffData = null;
        if (null !== $diff) {
            $b = $diff->before;
            $a = $diff->after;
            $fnDeltas = [];
            foreach (\array_slice($diff->functions, 0, 25) as $fd) {
                $fnDeltas[] = [
                    'name' => Format::cleanFuncName($fd->name),
                    'beforeCalls' => $fd->beforeCalls,
                    'afterCalls' => $fd->afterCalls,
                    'beforeSelfNs' => $fd->beforeSelfNs,
                    'afterSelfNs' => $fd->afterSelfNs,
                    'selfDeltaNs' => $fd->selfDeltaNs(),
                ];
            }
            $diffData = [
                'beforeScript' => $b->reportScript(),
                'afterScript' => $a->reportScript(),
                'tracingNote' => $diff->tracingNote,
                'beforeWallNs' => $b->wallNs,
                'afterWallNs' => $a->wallNs,
                'beforePeakMem' => $b->peakMemBytes,
                'afterPeakMem' => $a->peakMemBytes,
                'beforeSql' => $b->totalSql,
                'afterSql' => $a->totalSql,
                'beforeSqlNs' => $b->totalSqlNs,
                'afterSqlNs' => $a->totalSqlNs,
                'beforeHttp' => $b->totalHttp,
                'afterHttp' => $a->totalHttp,
                'beforeHttpWallNs' => $b->httpWallNs(),
                'afterHttpWallNs' => $a->httpWallNs(),
                'beforeRedis' => $b->totalRedis,
                'afterRedis' => $a->totalRedis,
                'beforeRedisNs' => $b->totalRedisNs,
                'afterRedisNs' => $a->totalRedisNs,
                'beforeN1' => $b->nPlusOneCount(),
                'afterN1' => $a->nPlusOneCount(),
                'workChanges' => $diff->workChanges,
                'functions' => $fnDeltas,
            ];
        }

        $txHttpEvents = $profile->transactionHttpEvents();

        $diagnostics = [];
        foreach ($profile->diagnostics(false) as $d) {
            $mode = \ZendTop\Profile\Diagnostic::KIND_MEMORY === $d->kind ? 'memory' : 'time';
            $nodeId = null;
            if (null !== $d->funcId) {
                $hottest = $profile->hottestNodeForFunc($d->funcId, $mode);
                if (null !== $hottest) {
                    $nodeId = $hottest->id;
                }
            }
            $appNodeId = null;
            if (null !== $d->appFuncId && $d->appFuncId !== $d->funcId) {
                $appHottest = $profile->hottestNodeForFunc($d->appFuncId, $mode);
                if (null !== $appHottest) {
                    $appNodeId = $appHottest->id;
                }
            }
            $diagnostics[] = [
                'kind' => $d->kind,
                'badge' => $d->badge,
                'title' => Format::cleanFuncName($d->title),
                'impact' => $d->impact,
                'summary' => $d->summary,
                'advice' => $d->advice,
                'loc' => self::location($d->file, $d->line, ''),
                'metrics' => $d->metrics,
                'callPath' => $d->callPath,
                'sql' => $d->sqlQuery,
                'nodeId' => $nodeId,
                'appNodeId' => $appNodeId,
                'appCaller' => $d->metrics['App caller'] ?? null,
            ];
        }

        $workerMemory = null;
        if (null !== $profile->workerRetainedBytes) {
            $workerMemory = [
                'startBytes' => $profile->workerStartMemBytes ?? 0,
                'endBytes' => $profile->workerEndMemBytes ?? 0,
                'retainedBytes' => $profile->workerRetainedBytes,
                'gcRootsDelta' => $profile->workerGcRootsDelta ?? 0,
                'liveObjectsDelta' => $profile->workerLiveObjectsDelta ?? 0,
                'truncated' => $profile->workerObjectsTruncated,
                'grownClasses' => $profile->workerGrownClasses,
            ];
        }

        return [
            'meta' => [
                'script' => $profile->reportScript(),
                'php' => $profile->phpVersion,
                'app' => Format::reportLabel($profile->app),
                'wallNs' => $profile->wallNs,
                'durationNs' => $profile->durationNs(),
                'cpuNs' => $profile->cpuNs,
                'peakMem' => $profile->peakMemBytes,
                'peakMemNote' => 'sampled' === $profile->peakMemMode ? ' (approx)' : '',
                'calls' => $profile->totalCalls,
                'sql' => $profile->totalSql,
                'sqlNs' => $profile->totalSqlNs,
                'http' => $profile->totalHttp,
                'httpNs' => $profile->totalHttpNs,
                'httpWallNs' => $profile->httpWallNs(),
                'redis' => $profile->totalRedis,
                'redisNs' => $profile->totalRedisNs,
                'txHttp' => \count($txHttpEvents),
                'txHttpWallNs' => $profile->transactionHttpWallNs(),
                'txLabel' => $profile->transactionDriverLabel(),
                'sessionCalls' => $profile->sessionCalls,
                'sessionNs' => $profile->sessionNs,
                'sessionFinding' => $profile->hasSessionFinding(),
                'gcRuns' => $profile->gcRuns,
                'gcNs' => $profile->gcNs,
                'gcCollected' => $profile->gcCollected,
                'gcFreed' => $profile->gcFreedBytes,
                'compileCount' => $profile->compileCount,
                'compileNs' => $profile->compileNs,
                'nPlusOne' => $profile->nPlusOneCount(),
                'httpLoops' => $profile->httpNPlusOneCount(),
                'redisLoops' => $profile->redisLoopCount(),
                'dropped' => $profile->sqlDropped + $profile->httpDropped + $profile->redisDropped + $profile->nodesDropped,
                'nodesDropped' => $profile->nodesDropped,
                'timelineTotal' => \count($events),
                'workerMemory' => $workerMemory,
            ],
            'nodes' => $nodes,
            'classes' => self::buildClasses($profile),
            'diagnostics' => $diagnostics,
            'sql' => $sqlGroups,
            'http' => $httpGroups,
            'redis' => $redisGroups,
            'httpChains' => $httpChains,
            'timeline' => $timeline,
            'diff' => $diffData,
        ];
    }

    private static function caller(Profile $profile, int $nodeId, string $name): ?CallNode
    {
        $node = $profile->resolveEventNode($nodeId, $name);

        return $node?->func->name === $name ? $node : null;
    }

    private static function location(string $file, int $line, string $fallback): string
    {
        if ('' === $file) {
            return Format::cleanFuncName($fallback);
        }

        return basename(str_replace('\\', '/', $file)).($line > 0 ? ':'.$line : '');
    }

    /**
     * Groups methods by fully qualified class name, summing additive self time and signed net memory only.
     * Plain functions, standalone closures, anonymous classes, and engine frames keep explicit buckets without invented owners.
     *
     * @return list<array<string, mixed>>
     */
    public static function buildClasses(Profile $profile): array
    {
        $nodeCounts = [];
        $hottestNode = [];
        foreach ($profile->nodes as $n) {
            $fid = $n->funcId;
            $nodeCounts[$fid] = ($nodeCounts[$fid] ?? 0) + 1;
            if (!isset($hottestNode[$fid]) || $n->selfNs > $hottestNode[$fid]->selfNs) {
                $hottestNode[$fid] = $n;
            }
        }

        /** @var array<string, array{name: string, kind: string, selfNs: int, selfNet: int, calls: int, vendor: bool, app: bool, methods: list<array<string, mixed>>}> $groups */
        $groups = [];
        $anonymous = [];
        foreach ($profile->funcs as $f) {
            $clean = Format::cleanFuncName($f->name);
            if ($f->isEngineSynthetic() || '{main}' === $clean) {
                $owner = '{runtime / scripts}';
                $kind = 'runtime';
                $method = $clean;
            } elseif (str_contains($clean, '@anonymous')) {
                $sep = strpos($clean, '::');
                $owner = false !== $sep ? substr($clean, 0, $sep) : $clean;
                $method = false !== $sep ? substr($clean, $sep + 2) : $clean;
                $kind = 'anonymous';
            } elseif (str_starts_with($clean, '{closure') || str_contains($clean, '\\{closure')) {
                $owner = '(closures)';
                $kind = 'closure';
                $method = $clean;
            } elseif (false !== ($sep = strpos($clean, '::'))) {
                $owner = substr($clean, 0, $sep);
                $method = substr($clean, $sep + 2);
                $kind = 'class';
            } else {
                $owner = '(functions)';
                $kind = 'function';
                $method = $clean;
            }

            // Two anonymous classes can share the same visible basename and line.
            $identity = 'anonymous' === $kind ? explode('::', $f->name, 2)[0] : $owner;
            $key = $kind."\0".$identity;
            if (!isset($groups[$key])) {
                if ('anonymous' === $kind) {
                    $ordinal = $anonymous[$owner] = ($anonymous[$owner] ?? 0) + 1;
                    if ($ordinal > 1) {
                        $owner .= ' #'.$ordinal;
                    }
                }
                $groups[$key] = [
                    'name' => $owner,
                    'kind' => $kind,
                    'selfNs' => 0,
                    'selfNet' => 0,
                    'calls' => 0,
                    'vendor' => true,
                    'app' => false,
                    'methods' => [],
                ];
            }

            $groups[$key]['selfNs'] += $f->selfNs;
            $groups[$key]['selfNet'] += $f->selfNetAlloc;
            $groups[$key]['calls'] += $f->calls;
            $groups[$key]['vendor'] = $groups[$key]['vendor'] && $f->isVendorOrCore();
            $groups[$key]['app'] = $groups[$key]['app'] || (!$f->internal && !$f->isVendorOrCore() && !$f->isEngineSynthetic() && 'runtime' !== $kind);
            $groups[$key]['methods'][] = [
                'name' => $method,
                'fullName' => $clean,
                'loc' => self::location($f->file, $f->line, '[internal]'),
                'calls' => $f->calls,
                'selfNs' => $f->selfNs,
                'selfNet' => $f->selfNetAlloc,
                'nodeId' => isset($hottestNode[$f->id]) ? $hottestNode[$f->id]->id : null,
                'nodeCount' => $nodeCounts[$f->id] ?? 0,
                'internal' => $f->internal,
            ];
        }

        $out = array_values($groups);
        foreach ($out as &$g) {
            usort($g['methods'], static fn (array $a, array $b): int => ($b['selfNs'] <=> $a['selfNs'])
                ?: (abs($b['selfNet']) <=> abs($a['selfNet']))
                ?: ($b['calls'] <=> $a['calls'])
                ?: strcmp($a['name'], $b['name']));
        }
        unset($g);

        usort($out, static fn (array $a, array $b): int => ($b['selfNs'] <=> $a['selfNs'])
            ?: (abs($b['selfNet']) <=> abs($a['selfNet']))
            ?: strcmp($a['name'], $b['name']));

        return $out;
    }

    public static function sharedCss(): string
    {
        return <<<'CSS'
  :root {
    --bg:#141415; --panel:#1b1b1d; --surface:#242426; --surface-hover:#2b2b2e;
    --border:rgba(255,255,255,0.08); --border-strong:rgba(255,255,255,0.15);
    --fg:#e6e4de; --fg-bright:#f7f5f0; --muted:#aaa8a1; --subtle:#93918b;
    --copper:#eba365; --copper-fg:#12110f; --copper-soft:rgba(224,142,74,0.14); --copper-border:rgba(224,142,74,0.45);
    --teal:#5cb5ae; --teal-soft:rgba(92,181,174,0.13);
    --http:#6ea8d6; --http-soft:rgba(110,168,214,0.13);
    --plum:#b58fd1; --plum-soft:rgba(181,143,209,0.13);
    --ochre:#dfb25b; --ochre-soft:rgba(223,178,91,0.14);
    --red:#ec6e68; --red-soft:rgba(236,110,104,0.14);
    --green:#72c488; --green-soft:rgba(114,196,136,0.14);
    --vendor:#35353d;
    --font-sans:-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Inter, system-ui, sans-serif;
    --font-mono:ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    --radius:8px; --radius-sm:6px;
  }
  [data-theme="light"] {
    --bg:#f8f7f3; --panel:#ffffff; --surface:#f0eee7; --surface-hover:#e8e5dc;
    --border:rgba(20,18,14,0.09); --border-strong:rgba(20,18,14,0.18);
    --fg:#262420; --fg-bright:#12110f; --muted:#68645c; --subtle:#706d67;
    --copper:#a54d17; --copper-fg:#ffffff; --copper-soft:rgba(184,92,34,0.11); --copper-border:rgba(184,92,34,0.42);
    --teal:#166d67; --teal-soft:rgba(31,122,115,0.11);
    --http:#266594; --http-soft:rgba(38,101,148,0.11);
    --plum:#764694; --plum-soft:rgba(118,70,148,0.11);
    --ochre:#996c16; --ochre-soft:rgba(153,108,22,0.11);
    --red:#b4312b; --red-soft:rgba(198,59,53,0.11);
    --green:#267841; --green-soft:rgba(38,120,65,0.11);
    --vendor:#d8d5cc;
  }
  * { box-sizing:border-box; margin:0; padding:0; }
  [hidden] { display:none !important; }
  body {
    background:var(--bg); color:var(--fg);
    font:13px/1.5 var(--font-sans);
    -webkit-font-smoothing:antialiased;
  }
  code, pre, .mono, td.num, th.num, td.loc, td.loc-http, .wf-dur, .wf-loc, .class-metric, .class-method-loc {
    font-family:var(--font-mono); font-variant-numeric:tabular-nums;
  }
  .zt-header {
    display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between;
    gap:10px 18px; padding-bottom:14px; margin-bottom:14px; border-bottom:1px solid var(--border);
  }
  .brand-row { display:flex; flex-wrap:wrap; align-items:center; gap:8px 10px; max-width:100%; }
  .brand { font-weight:700; color:var(--copper); font-size:15px; letter-spacing:-0.01em; font-family:var(--font-mono); }
  .script { color:var(--fg-bright); font-weight:600; font-size:15px; letter-spacing:-0.01em; overflow-wrap:anywhere; }
  .php-ver { color:var(--muted); font:12px/1.4 var(--font-mono); overflow-wrap:anywhere; }
  .stats { display:flex; flex-wrap:wrap; gap:6px 12px; font-size:12px; color:var(--muted); align-items:center; }
  .stats b { color:var(--fg-bright); font-weight:600; font-family:var(--font-mono); }
  .stat-red {
    color:var(--red); font-weight:600; background:var(--red-soft);
    border-radius:999px; padding:2px 8px; font-size:11px; font-family:var(--font-mono);
  }
  .kpi-grid {
    display:grid; grid-template-columns:repeat(4, minmax(0, 1fr));
    border-top:1px solid var(--border-strong); padding:15px 0;
  }
  .kpi-card { padding:0 18px; display:flex; flex-direction:column; gap:4px; min-width:0; }
  .kpi-card:first-child { padding-left:0; }
  .kpi-card + .kpi-card { border-left:1px solid var(--border-strong); }
  .kpi-label { font-size:12px; font-weight:500; color:var(--muted); }
  .kpi-val { font:600 21px/1.2 var(--font-mono); letter-spacing:-0.04em; color:var(--fg-bright); overflow-wrap:anywhere; }
  .kpi-card.is-alert .kpi-val { color:var(--red); }
  .kpi-sub { font:11px/1.5 var(--font-mono); color:var(--muted); overflow-wrap:anywhere; }
  .anatomy { margin:0 0 14px; }
  .anatomy-bar { display:flex; height:7px; border-radius:3px; overflow:hidden; background:var(--surface); gap:2px; }
  .anatomy-legend { display:flex; flex-wrap:wrap; gap:8px 16px; margin-top:8px; font-size:12px; color:var(--muted); }
  .anatomy-legend b { color:var(--fg-bright); font-family:var(--font-mono); font-weight:600; }
  .dot { display:inline-block; width:8px; height:8px; border-radius:999px; margin-right:6px; vertical-align:middle; }
  .findings-bar { display:flex; flex-wrap:wrap; gap:6px; margin:0 0 14px; align-items:center; }
  .finding-chip {
    display:inline-flex; align-items:center; gap:7px;
    background:var(--panel); color:var(--fg); border:1px solid var(--border-strong);
    border-radius:var(--radius-sm); padding:6px 11px; font:12px/1.2 var(--font-mono); cursor:pointer;
    max-width:100%; text-align:left; overflow-wrap:anywhere; transition:border-color 120ms ease, background 120ms ease;
  }
  .finding-chip:hover, .finding-chip:focus-visible { border-color:var(--copper); background:var(--surface); }
  .finding-chip.unlinked { opacity:0.8; border-style:dashed; }
  .section-nav {
    display:flex; flex-wrap:wrap; gap:2px 18px; margin:0 0 16px;
    border-top:1px solid var(--border); border-bottom:1px solid var(--border);
  }
  .nav-pill {
    background:transparent; color:var(--muted); border:0; border-radius:0;
    padding:10px 2px; font:600 13px/1.3 var(--font-sans);
  }
  .nav-pill .nav-count { color:var(--muted); font:11px var(--font-mono); margin-left:5px; }
  .nav-pill:hover, .nav-pill:focus-visible { color:var(--fg-bright); }
  .nav-pill.is-active { color:var(--copper); box-shadow:inset 0 -2px var(--copper); }
  .nav-pill.is-active .nav-count { color:var(--copper); }
  .zt-tab-panel > .section-title:first-child { margin-top:4px; }
  .toolbar {
    display:flex; flex-wrap:wrap; gap:8px; align-items:center;
    padding:12px 14px; background:var(--panel); border:1px solid var(--border);
    border-radius:var(--radius) var(--radius) 0 0; scroll-margin-top:68px;
  }
  .btn-vendor[aria-pressed="true"]::before { content:"✓ "; color:var(--copper); }
  .btn-seg { display:inline-flex; background:var(--bg); border:1px solid var(--border); border-radius:var(--radius-sm); padding:2px; gap:2px; }
  .btn-seg button { border:0; background:transparent; border-radius:4px; padding:5px 10px; }
  .btn-seg button:hover { background:var(--surface); color:var(--fg-bright); }
  .btn-seg button.active { background:var(--copper); color:var(--copper-fg); font-weight:600; }
  button, input, select {
    background:var(--surface); color:var(--fg); border:1px solid var(--border-strong);
    border-radius:var(--radius-sm); padding:6px 11px; font:500 12px/1.2 var(--font-sans);
    transition:border-color 120ms ease, background 120ms ease, color 120ms ease;
  }
  button { cursor:pointer; touch-action:manipulation; }
  button:enabled:hover { border-color:var(--copper); color:var(--fg-bright); }
  button:focus-visible, input:focus-visible, select:focus-visible, summary:focus-visible {
    outline:2px solid var(--copper); outline-offset:2px;
  }
  button.active, button.active:hover { background:var(--copper); border-color:var(--copper); color:var(--copper-fg); font-weight:600; }
  button.primary { background:var(--copper); border-color:var(--copper); color:var(--copper-fg); font-weight:600; }
  button.primary:hover { filter:brightness(1.06); color:var(--copper-fg); }
  button:disabled { opacity:0.42; cursor:default; border-color:var(--border); }
  input[type="search"] {
    min-width:210px; background:var(--bg); border:1px solid var(--border-strong);
    font-family:var(--font-mono); color:var(--fg-bright);
  }
  input[type="search"]::placeholder { color:var(--subtle); font-family:var(--font-sans); }
  .search-group { display:flex; flex-wrap:wrap; align-items:center; gap:6px; margin-left:auto; min-width:0; }
  .search-group input { flex:auto; min-width:0; }
  .search-group button { padding:6px 8px; }
  .search-status { font-size:11px; color:var(--muted); font-family:var(--font-mono); white-space:nowrap; }
  .spacer { flex:1; }
  .crumbs {
    display:flex; gap:5px; align-items:center; overflow:auto; color:var(--muted);
    background:var(--panel); border-inline:1px solid var(--border); font-size:12px;
  }
  .crumbs:not(:empty) { padding:10px 12px 0; }
  .crumb-btn {
    white-space:nowrap; background:var(--surface); border:1px solid var(--border); padding:3px 8px;
    color:var(--copper); font:500 11px/1.2 var(--font-mono); border-radius:4px;
  }
  .crumb-btn:hover, .crumb-btn:focus-visible { border-color:var(--copper); background:var(--copper-soft); color:var(--fg-bright); }
  .zt-chart {
    background:var(--panel); border-inline:1px solid var(--border);
    padding:12px; overflow:auto; max-height:62vh; scroll-margin-top:68px;
  }
  .zt-chart svg { display:block; max-width:100%; }
  .zt-details {
    background:var(--panel); border:1px solid var(--border);
    border-radius:0 0 var(--radius) var(--radius); padding:11px 14px;
    color:var(--muted); font-size:12px; overflow-wrap:anywhere; scroll-margin-top:68px;
  }
  .zt-details b { color:var(--fg-bright); font-family:var(--font-mono); font-weight:600; }
  .zt-details .notice-warn { color:var(--ochre); font-weight:600; }
  .section-title {
    margin:24px 0 10px; font-size:15px; font-weight:700; color:var(--fg-bright);
    letter-spacing:0.01em; padding-bottom:6px; border-bottom:1px solid var(--border);
    display:flex; flex-wrap:wrap; justify-content:space-between; align-items:baseline; gap:4px 12px;
    scroll-margin-top:68px;
  }
  .section-title .sec-meta { font-size:11px; font-weight:500; color:var(--muted); font-family:var(--font-mono); }
  .wf-wrap {
    background:var(--panel); border:1px solid var(--border); border-radius:var(--radius);
    padding:8px 12px; max-height:340px; overflow-y:auto;
  }
  .wf-row { display:grid; grid-template-columns:56px 150px 1fr 74px; gap:10px; align-items:center; padding:6px 2px; font-size:12px; border-bottom:1px solid var(--border); }
  .wf-row:last-child { border-bottom:none; }
  .wf-track { position:relative; height:10px; background:var(--surface); border-radius:999px; overflow:hidden; }
  .wf-bar { position:absolute; top:0; bottom:0; min-width:3px; border-radius:999px; }
  .wf-loc { color:var(--muted); overflow:hidden; text-overflow:ellipsis; white-space:nowrap; font-size:11px; }
  .wf-dur { text-align:right; color:var(--fg-bright); font-size:11px; }
  .wf-label { padding:6px 4px 10px; color:var(--muted); font-family:var(--font-mono); font-size:11px; overflow-wrap:anywhere; display:flex; flex-wrap:wrap; gap:6px 10px; align-items:center; }
  table { width:100%; border-collapse:separate; border-spacing:0; background:var(--panel); border:1px solid var(--border); border-radius:var(--radius); overflow:hidden; font-size:12px; }
  th, td { text-align:left; padding:9px 12px; border-bottom:1px solid var(--border); vertical-align:top; }
  tbody tr:last-child td { border-bottom:0; }
  th { color:var(--muted); background:var(--surface); font-weight:600; font-size:11px; text-transform:uppercase; letter-spacing:0.04em; }
  td.num, th.num { text-align:right; white-space:nowrap; }
  td.loc { color:var(--teal); white-space:nowrap; font-size:12px; }
  td.loc-http { color:var(--http); white-space:nowrap; font-size:12px; }
  td.stmt { word-break:break-word; color:var(--fg); font-family:var(--font-mono); font-size:12px; line-height:1.45; }
  .io-row { cursor:pointer; transition:background 100ms ease; }
  .io-row:hover { background:var(--surface); }
  .caller-btn {
    background:transparent; border:0; padding:0; color:inherit; font:500 12px/1.3 var(--font-mono);
    text-align:left; text-decoration:underline; text-decoration-style:dotted; text-underline-offset:3px;
  }
  .caller-btn:hover, .caller-btn:focus-visible { color:var(--copper); text-decoration-style:solid; }
  .caller-btn.unlinked { text-decoration:none; opacity:0.75; }
  .caller-hint { display:block; max-width:30ch; white-space:normal; overflow-wrap:anywhere; font-size:11px; color:var(--muted); margin-top:2px; font-family:var(--font-mono); }
  .flag {
    display:inline-block; font:700 10px/1.2 var(--font-mono); letter-spacing:0.03em;
    padding:2px 6px; border-radius:4px; white-space:nowrap;
  }
  .flag-n1 { color:var(--red); background:var(--red-soft); }
  .flag-slow { color:var(--ochre); background:var(--ochre-soft); }
  .flag-dup { color:var(--plum); background:var(--plum-soft); }
  .flag-ok { color:var(--green); background:var(--green-soft); }
  .flag-http { color:var(--http); background:var(--http-soft); }
  .zt-diff-wrap, .zt-io-wrap, .zt-classes-wrap, .zt-waterfall-wrap { scroll-margin-top:68px; }
  .zt-io-wrap, .zt-diff-wrap { overflow-x:auto; }
  .diff-metric, .work-changes code, .section-title { overflow-wrap:anywhere; }
  .diff-table .diff-metric { min-width:0; word-break:break-word; }
  .caller-btn { max-width:100%; overflow-wrap:anywhere; white-space:normal; }
  .section-title + table { margin-bottom:4px; }
  .toolbar, .zt-io-wrap, .zt-classes-wrap, .zt-waterfall-wrap, .zt-diff-wrap { outline-offset:3px; }
  button, a, summary { -webkit-tap-highlight-color:var(--copper-soft); }
  .delta-good { color:var(--green); }
  .delta-bad { color:var(--red); }
  .frame, summary { cursor:pointer; }
  .frame rect { transition:opacity 100ms ease; }
  .frame:hover rect { stroke:var(--copper); stroke-width:1.5; }
  .frame:focus, .frame:focus-visible { outline:none; }
  .frame:focus rect, .frame:focus-visible rect { stroke:var(--fg-bright); stroke-width:2; }
  .frame.is-selected rect { stroke:var(--copper); stroke-width:2; }
  .class-controls { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:8px 12px; margin-bottom:10px; font-size:12px; color:var(--muted); }
  .class-actions { display:flex; flex-wrap:wrap; align-items:center; gap:8px; }
  .class-sort-group { display:inline-flex; background:var(--panel); border:1px solid var(--border); border-radius:var(--radius-sm); padding:2px; gap:2px; }
  .class-sort-group button { border:0; background:transparent; padding:4px 9px; font-size:11px; border-radius:4px; }
  .class-sort-group button.active { background:var(--copper); color:var(--copper-fg); font-weight:600; }
  .cls-filter { padding:5px 10px; font-size:11px; border-radius:var(--radius-sm); }
  .cls-filter.active { background:var(--copper-soft); border-color:var(--copper-border); color:var(--fg-bright); font-weight:600; }
  .class-empty { padding:16px 14px; font-size:12px; color:var(--muted); }
  .class-list { background:var(--panel); border:1px solid var(--border); border-radius:var(--radius); overflow:hidden; }
  .class-columns { color:var(--muted); background:var(--surface); font-weight:600; text-align:right; }
  .class-columns span:first-child { text-align:left; }
  .class-item { border-bottom:1px solid var(--border); }
  .class-item:last-child { border-bottom:0; }
  .class-summary, .class-columns {
    display:grid; grid-template-columns:minmax(0, 1fr) 72px 132px 104px; gap:10px; align-items:center;
    padding:10px 14px; font-size:12px; list-style:none; transition:background 100ms ease;
  }
  .class-summary::-webkit-details-marker { display:none; }
  .class-item .class-summary:hover { background:var(--surface); }
  .class-chev {
    display:inline-block; width:14px; color:var(--subtle); font-size:10px;
    transition:transform 120ms ease;
  }
  .class-item[open] > .class-summary { background:var(--copper-soft); }
  .class-time { position:relative; }
  .class-time::after { content:""; position:absolute; height:2px; background:var(--copper); bottom:-4px; right:0; width:var(--share); }
  .class-item[open] .class-chev { transform:rotate(90deg); color:var(--copper); }
  .class-name { color:var(--fg-bright); font-weight:600; font-family:var(--font-mono); overflow-wrap:anywhere; display:flex; align-items:baseline; gap:6px; flex-wrap:wrap; }
  .class-name .class-meta { color:var(--muted); font-family:var(--font-sans); font-weight:500; font-size:11px; }
  .class-item.is-vendor .class-name { color:var(--muted); font-weight:500; }
  .class-metric { text-align:right; white-space:nowrap; font-size:12px; }
  .class-methods { padding:4px 14px 10px 32px; background:var(--bg); border-top:1px solid var(--border); }
  .class-method-row {
    display:grid; grid-template-columns:minmax(0, 1fr) minmax(95px, 26%) 72px 132px 104px; gap:6px 10px;
    align-items:baseline; padding:7px 0; font-size:12px; border-bottom:1px solid var(--border);
  }
  .class-method-row:last-child { border-bottom:0; }
  .class-method-name { color:var(--fg-bright); font-family:var(--font-mono); overflow-wrap:anywhere; }
  .class-method-loc { color:var(--teal); overflow-wrap:anywhere; }
  .class-more { margin-top:10px; }
  .work-changes { list-style:none; display:flex; flex-direction:column; gap:6px; margin:0 0 14px; }
  .work-changes li {
    background:var(--panel); border:1px solid var(--border); border-radius:var(--radius-sm);
    padding:7px 11px; font-size:12px; display:flex; justify-content:space-between; gap:10px; align-items:center;
  }
  .diag-list { display:flex; flex-direction:column; gap:10px; }
  .diag-card {
    background:var(--panel); border:1px solid var(--border); border-radius:var(--radius);
    padding:12px 14px; display:flex; flex-direction:column; gap:7px;
  }
  .diag-head { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:6px 12px; }
  .diag-left { display:flex; flex-wrap:wrap; align-items:center; gap:8px; min-width:0; }
  .diag-title { color:var(--fg-bright); font:600 13px/1.3 var(--font-mono); overflow-wrap:anywhere; }
  .diag-impact { color:var(--copper); font:600 12px/1.2 var(--font-mono); white-space:nowrap; }
  .diag-advice { color:var(--fg); font-size:13px; line-height:1.45; }
  .diag-meta { display:flex; flex-wrap:wrap; gap:6px 14px; font:11px/1.4 var(--font-mono); color:var(--muted); }
  .diag-meta b { color:var(--fg-bright); font-weight:600; }
  .diag-sql {
    background:var(--bg); border:1px solid var(--border); border-radius:var(--radius-sm);
    padding:7px 10px; font:12px/1.4 var(--font-mono); color:var(--fg); overflow-wrap:anywhere;
  }
  .diag-foot { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:8px; font:11px/1.3 var(--font-mono); color:var(--muted); }
  .diag-actions { display:inline-flex; flex-wrap:wrap; gap:6px; align-items:center; }
  .diag-jump-app { border-color:var(--copper-border); color:var(--copper); }
  @media (max-width:760px) {
    .kpi-grid { grid-template-columns:repeat(2, minmax(0, 1fr)); gap:12px 0; padding:12px 0; }
    .kpi-card { padding:0 12px; gap:2px; }
    .kpi-card:nth-child(odd) { padding-left:0; border:0; }
    .kpi-val { font-size:18px; }
    .nav-pill { font-size:12px; }
    .nav-pill .nav-count { display:none; }
    .section-nav { justify-content:space-between; gap:0 10px; margin-bottom:12px; }
    .anatomy-legend { gap:3px 12px; font-size:11px; }
    .anatomy-legend .share { display:none; }
    .finding-chip { flex-wrap:wrap; font-size:11px; padding:8px; gap:5px; }
    .toolbar { gap:6px; padding:10px; }
    .toolbar button, .class-sort-group button { font-size:12px; padding:8px 7px; }
    .search-group { flex:1 0 100%; }
    .search-group input[type="search"] { flex-basis:100%; font-size:16px; width:100%; }
    .search-status { margin-right:auto; }
    .zt-chart { padding:9px; }
    .caller-hint { max-width:100%; }
    .class-time::after { display:none; }
    .wf-row { min-height:36px; }
    .caller-btn { padding:5px 0; }
  }
  @media (max-width:680px) {
    .wf-row { grid-template-columns:46px minmax(0, 1fr) minmax(56px, 1fr) 62px; gap:6px; }
    .wf-wrap { padding:6px 8px; }
    table, tbody { display:block; }
    thead { display:none; }
    tr { display:flex; flex-wrap:wrap; padding:8px 10px; border-bottom:1px solid var(--border); gap:2px 8px; }
    tbody tr:last-child { border-bottom:0; }
    td { border:0; padding:2px 0; }
    table.io-table td.col-avg::before { content:"avg "; color:var(--muted); font-family:var(--font-sans); }
    table.diff-table td.diff-metric { width:100%; font-weight:600; color:var(--fg-bright); overflow-wrap:anywhere; margin-bottom:2px; }
    table.diff-table td[data-label] { min-width:0; white-space:normal; overflow-wrap:anywhere; text-align:left; }
    table.diff-table td[data-label]::before { content:attr(data-label) " "; display:block; color:var(--muted); font:500 11px/1.5 var(--font-sans); }
    .diff-table tr { display:grid; grid-template-columns:1fr 1fr minmax(72px, 0.8fr); gap:0 10px; }
    .diff-table .diff-metric { grid-column:1 / -1; }
    td.loc, td.loc-http, td.stmt { white-space:normal; overflow-wrap:anywhere; width:100%; }
    .class-summary { display:flex; flex-wrap:wrap; gap:4px 12px; padding:9px 10px; }
    .class-columns { display:none; }
    .class-name { width:100%; }
    .class-methods { padding:4px 10px 8px 16px; }
    .class-method-row { display:flex; flex-wrap:wrap; gap:3px 10px; }
    .class-method-name, .class-method-loc { width:100%; }
    .spacer { display:none; }
  }
  @media (prefers-reduced-motion: reduce) {
    *, *::before, *::after { animation:none !important; transition:none !important; scroll-behavior:auto !important; }
  }
CSS;
    }

    public static function sharedReportJs(): string
    {
        return <<<'JS'
window.ZendTopReport = (function () {
  const esc = s => String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
  const fmtNs = n => {
    const a = Math.abs(n), s = n < 0 ? '-' : '';
    return a >= 1e9 ? s+(a/1e9).toFixed(2)+'s' : a >= 1e6 ? s+(a/1e6).toFixed(2)+'ms' : a >= 1e3 ? s+(a/1e3).toFixed(1)+'us' : s+a+'ns';
  };
  const fmtB = b => {
    const a = Math.abs(b), s = b < 0 ? '-' : '';
    return a >= 1048576 ? s+(a/1048576).toFixed(2)+' MB' : a >= 1024 ? s+(a/1024).toFixed(1)+' KB' : s+a+' B';
  };
  const fmtSignedB = b => b === 0 ? '0 B' : (b > 0 ? '+' : '') + fmtB(b);

  function mount(container, data, opts = {}) {
    const byId = new Map();
    const roots = [];
    const nodes = (data.nodes || []).map(n => Object.assign({}, n, { children: [] }));
    for (const n of nodes) byId.set(n.id, n);
    for (const n of nodes) {
      if (n.parent >= 0 && byId.has(n.parent)) byId.get(n.parent).children.push(n);
      else roots.push(n);
    }

    let mode = opts.mode || 'time';
    let dimVendor = opts.dimVendor !== false;
    let zoomStack = [];
    let query = '';
    let matches = [];
    let matchIndex = -1;
    let selectedNodeId = null;
    let lastSearch = null;

    const metric = n => mode === 'memory' ? Math.max(0, n.inclAlloc) : Math.max(0, n.inclNs);

    function buildPathToNode(nodeId) {
      const chain = [];
      const seen = new Set();
      let cur = byId.get(nodeId);
      while (cur && !seen.has(cur.id)) {
        seen.add(cur.id);
        chain.push(cur);
        cur = cur.parent >= 0 ? byId.get(cur.parent) : null;
      }
      chain.reverse();
      return chain;
    }

    function colorFor(node) {
      const name = node.name;
      if (name === '{gc}') return '#785294';
      if (name === '{compile}' || name === 'session_start' || name === 'session_write_close') return '#8e7030';
      let h = 0; for (let i = 0; i < name.length; i++) h = ((h << 5) - h + name.charCodeAt(i)) | 0;
      h = Math.abs(h);
      if (name.startsWith('curl_') || name === 'file_get_contents' || name === 'fopen' || name === 'readfile' || name === 'file' || name === 'copy' || name === 'get_headers') return ['#386286','#325a7e'][h%2];
      if (name.startsWith('Redis::') || name.startsWith('RedisCluster::')) return ['#8e7030','#7e642a'][h%2];
      if (name.startsWith('PDO') || name.startsWith('mysqli') || name.startsWith('SQLite3') || name.startsWith('pg_')) return ['#2a6c68','#266266','#30726c'][h%3];
      if (dimVendor && node.vendor) return document.documentElement.getAttribute('data-theme') === 'light' ? '#c8c4ba' : '#3a3a40';
      if (mode === 'memory') return ['#6c4894','#764e9e','#62448a','#7c5498'][h%4];
      if (node.internal) return ['#384e6e','#324866','#3e5272'][h%3];
      return ['#9c542e','#924a32','#a25e2c','#8a4e34','#965830'][h%5];
    }

    const showThemeButton = opts.showThemeButton !== false;
    const showHeader = opts.showHeader === true;

    const m = data.meta || {};
    const headerHtml = showHeader ? buildHeaderHtml(m) : '';
    const kpiHtml = buildKpiHtml(data);
    const navHtml = buildSectionNav(data);
    container.innerHTML =
      headerHtml
      + kpiHtml
      + `<div class="anatomy zt-anatomy"></div>`
      + navHtml
      + `<div class="zt-tab-panel zt-diff-wrap" data-tab="diff" role="tabpanel" hidden></div>`
      + `<div class="zt-tab-panel zt-flame-panel" data-tab="flame" role="tabpanel" hidden>`
      + `<div class="findings-bar zt-findings" aria-label="Top findings"></div>`
      + `<div class="toolbar">`
      + `<span class="btn-seg">`
      + `<button type="button" aria-label="Time Flamegraph" class="btn-time ${mode === 'time' ? 'active' : ''}">Time</button>`
      + `<button type="button" aria-label="Memory Flamegraph" class="btn-mem ${mode === 'memory' ? 'active' : ''}">Memory</button>`
      + `</span>`
      + `<button type="button" class="btn-vendor" aria-pressed="${dimVendor}">Dim vendor</button>`
      + `<button type="button" class="btn-reset" aria-label="Reset zoom">Reset</button>`
      + `<span class="search-group">`
      + `<input class="zt-search" type="search" aria-label="Find a function" placeholder="Find function or file">`
      + `<span class="search-status zt-search-status" aria-live="polite"></span>`
      + `<button type="button" class="btn-match-prev" aria-label="Previous match" hidden>Prev</button>`
      + `<button type="button" class="btn-match-next" aria-label="Next match" hidden>Next</button>`
      + `<button type="button" class="btn-match-jump" aria-label="Jump to match" hidden>Jump</button>`
      + `</span>`
      + (showThemeButton ? `<span class="spacer"></span><button type="button" class="btn-theme">Light / Dark</button>` : '')
      + `</div>`
      + `<div class="crumbs zt-crumbs" aria-label="Call path"></div>`
      + `<div class="zt-chart"></div>`
      + `<div class="zt-details" aria-live="polite">Select a frame to zoom in.</div>`
      + `</div>`
      + `<div class="zt-tab-panel zt-diag-wrap" data-tab="findings" role="tabpanel" hidden></div>`
      + `<div class="zt-tab-panel zt-io-wrap" data-tab="io" role="tabpanel" hidden></div>`
      + `<div class="zt-tab-panel zt-classes-wrap" data-tab="classes" role="tabpanel" hidden></div>`
      + `<div class="zt-tab-panel zt-waterfall-wrap" data-tab="waterfall" role="tabpanel" hidden></div>`;

    const tabButtons = Array.from(container.querySelectorAll('.nav-pill'));
    const tabPanels = Array.from(container.querySelectorAll('.zt-tab-panel'));
    let activeTab = data.diff ? 'diff' : 'flame';
    let lastWidth = 0;

    function setActiveTab(tabId, focusTab = false) {
      if (!tabButtons.some(b => b.dataset.tab === tabId)) {
        tabId = tabButtons[0] ? tabButtons[0].dataset.tab : 'flame';
      }
      activeTab = tabId;
      tabButtons.forEach(btn => {
        const isAct = btn.dataset.tab === tabId;
        btn.classList.toggle('is-active', isAct);
        btn.setAttribute('aria-selected', isAct ? 'true' : 'false');
        btn.tabIndex = isAct ? 0 : -1;
        if (isAct && focusTab) btn.focus({ preventScroll: true });
      });
      tabPanels.forEach(panel => {
        panel.hidden = panel.dataset.tab !== tabId;
      });
      if (tabId === 'flame') {
        lastWidth = chartEl.clientWidth;
        renderChart();
      }
    }

    tabButtons.forEach((pill, idx) => {
      pill.addEventListener('click', () => setActiveTab(pill.dataset.tab, false));
      pill.addEventListener('keydown', e => {
        if (e.key === 'ArrowRight') {
          e.preventDefault();
          const next = tabButtons[(idx + 1) % tabButtons.length];
          if (next) setActiveTab(next.dataset.tab, true);
        } else if (e.key === 'ArrowLeft') {
          e.preventDefault();
          const prev = tabButtons[(idx - 1 + tabButtons.length) % tabButtons.length];
          if (prev) setActiveTab(prev.dataset.tab, true);
        } else if (e.key === 'Home') {
          e.preventDefault();
          setActiveTab(tabButtons[0].dataset.tab, true);
        } else if (e.key === 'End') {
          e.preventDefault();
          setActiveTab(tabButtons[tabButtons.length - 1].dataset.tab, true);
        }
      });
    });

    const diffEl = container.querySelector('.zt-diff-wrap');
    const anatomyEl = container.querySelector('.zt-anatomy');
    const findingsEl = container.querySelector('.zt-findings');
    const crumbsEl = container.querySelector('.zt-crumbs');
    const chartEl = container.querySelector('.zt-chart');
    const detailsEl = container.querySelector('.zt-details');
    const diagEl = container.querySelector('.zt-diag-wrap');
    const ioEl = container.querySelector('.zt-io-wrap');
    const classesEl = container.querySelector('.zt-classes-wrap');
    const wfEl = container.querySelector('.zt-waterfall-wrap');
    let classSort = 'selfNs';
    let showAllClasses = false;
    let appOnlyClasses = false;
    const expandedClasses = new Set();
    const searchInput = container.querySelector('.zt-search');
    const searchStatusEl = container.querySelector('.zt-search-status');
    const btnPrev = container.querySelector('.btn-match-prev');
    const btnNext = container.querySelector('.btn-match-next');
    const btnJump = container.querySelector('.btn-match-jump');
    const btnTime = container.querySelector('.btn-time');
    const btnMem = container.querySelector('.btn-mem');
    const btnVendor = container.querySelector('.btn-vendor');
    const btnReset = container.querySelector('.btn-reset');
    const btnTheme = container.querySelector('.btn-theme');

    function showNodeDetails(n, extraHtml = '') {
      const path = buildPathToNode(n.id).slice(-5, -1).map(p => esc(p.short)).join(' &rsaquo; ');
      detailsEl.innerHTML =
        `<b>${esc(n.name)}</b> (${esc(n.loc)}) &middot; Total <b>${fmtNs(n.inclNs)}</b> &middot; Self <b>${fmtNs(n.selfNs)}</b> &middot; Alloc <b>${fmtB(n.inclAlloc)}</b> &middot; Net <b>${fmtSignedB(n.selfNet)}</b> &middot; Calls <b>${n.calls}</b>`
        + (path ? `<div style="margin-top:3px;font-size:11px;color:var(--muted)">${path}</div>` : '')
        + extraHtml;
    }

    function jumpToCaller(nodeId, loc, caller, contextLabel, focusChart = true) {
      if (activeTab !== 'flame') {
        setActiveTab('flame', false);
      }
      if (nodeId !== null && nodeId !== undefined && byId.has(nodeId)) {
        const path = buildPathToNode(nodeId);
        zoomStack = path;
        selectedNodeId = nodeId;
        renderChart(focusChart ? nodeId : null);
        const target = byId.get(nodeId);
        const extra = contextLabel
          ? `<div style="margin-top:3px;font-size:11px;color:var(--teal)">Jumped from ${esc(contextLabel)} (${esc(loc)})</div>`
          : '';
        showNodeDetails(target, extra);
        if (focusChart && chartEl.scrollIntoView) {
          container.querySelector('.toolbar').scrollIntoView({ block: 'start' });
        }
        return true;
      }
      selectedNodeId = null;
      const reason = (m.nodesDropped || 0) > 0
        ? 'capture dropped call nodes'
        : 'caller frame was missing or ambiguous in the call tree';
      detailsEl.innerHTML =
        `<span class="notice-warn">Caller frame unavailable</span> for <b>${esc(loc || caller || 'event')}</b>`
        + (caller ? ` (${esc(caller)})` : '')
        + ` &middot; ${esc(reason)}.`;
      if (focusChart && detailsEl.scrollIntoView) {
        detailsEl.scrollIntoView({ behavior: 'auto', block: 'nearest' });
      }
      return false;
    }

    function computeMatches() {
      const q = query.trim().toLowerCase();
      if (lastSearch === mode + ':' + q) return;
      lastSearch = mode + ':' + q;
      if (!q) {
        matches = [];
        matchIndex = -1;
        return;
      }
      matches = nodes.filter(n => n.name.toLowerCase().includes(q) || n.loc.toLowerCase().includes(q));
      matches.sort((a, b) => (metric(b) - metric(a)) || (a.id - b.id));
      if (!matches.length) {
        matchIndex = -1;
      } else if (matchIndex < 0 || matchIndex >= matches.length) {
        matchIndex = 0;
      }
    }

    function updateSearchControls(visibleHitCount) {
      const hasQuery = query.trim().length > 0;
      if (!hasQuery) {
        searchStatusEl.textContent = '';
        btnPrev.hidden = true;
        btnNext.hidden = true;
        btnJump.hidden = true;
        return;
      }
      if (!matches.length) {
        searchStatusEl.textContent = '0 matches';
        btnPrev.hidden = true;
        btnNext.hidden = true;
        btnJump.hidden = true;
        return;
      }
      const hiddenCount = Math.max(0, matches.length - visibleHitCount);
      const pos = matchIndex >= 0 ? `${matchIndex + 1}/${matches.length}` : `${matches.length}`;
      searchStatusEl.textContent = hiddenCount > 0
        ? `${pos} · ${visibleHitCount} visible`
        : `${pos} matches`;
      btnPrev.hidden = matches.length < 2;
      btnNext.hidden = matches.length < 2;
      btnJump.hidden = false;
    }

    function jumpToMatch(idx, focusFrame = true) {
      if (!matches.length) return;
      matchIndex = ((idx % matches.length) + matches.length) % matches.length;
      const target = matches[matchIndex];
      chartEl.scrollTop = 0;
      zoomStack = buildPathToNode(target.id);
      selectedNodeId = target.id;
      renderChart(focusFrame ? target.id : null);
      container.querySelector('.toolbar').scrollIntoView({ block: 'nearest' });
      showNodeDetails(target, `<div style="margin-top:3px;font-size:11px;color:var(--teal)">Search match ${matchIndex + 1} of ${matches.length}</div>`);
    }

    function renderAnatomy() {
      const httpWall = m.httpWallNs ?? m.httpNs ?? 0;
      const redisNs = m.redisNs ?? 0;
      const sqlNs = m.sqlNs ?? 0;
      const gcNs = m.gcNs ?? 0;
      const compileNs = m.compileNs ?? 0;
      const sub = sqlNs + httpWall + redisNs + gcNs + compileNs;
      const phpNs = Math.max(0, (m.durationNs ?? m.wallNs ?? 0) - sub);
      const denom = Math.max(1, phpNs + sub);
      const segs = [
        { key:'PHP', ns:phpNs, color:'var(--copper)' },
        { key:`SQL (${m.sql ?? 0})`, ns:sqlNs, color:'var(--teal)' },
        { key:`HTTP (${m.http ?? 0})`, ns:httpWall, color:'var(--http)' },
        { key:`Redis (${m.redis ?? 0})`, ns:redisNs, color:'var(--red)' },
        { key:`GC (${m.gcRuns ?? 0})`, ns:gcNs, color:'var(--plum)' },
        { key:`Compile (${m.compileCount ?? 0})`, ns:compileNs, color:'var(--ochre)' },
      ].filter(s => s.ns > 0);
      const bar = segs.map(s => `<div style="width:${(s.ns/denom*100).toFixed(2)}%;background:${s.color}" title="${esc(s.key)}: ${fmtNs(s.ns)}"></div>`).join('');
      const legend = segs.map(s => `<span><i class="dot" style="background:${s.color}"></i>${esc(s.key)} <b>${fmtNs(s.ns)}</b><span class="share"> (${(s.ns/denom*100).toFixed(1)}%)</span></span>`).join('');
      anatomyEl.innerHTML = `<div class="anatomy-bar">${bar}</div><div class="anatomy-legend">${legend}</div>`;
    }

    function renderFindings() {
      const chips = [];
      for (const g of (data.sql || [])) {
        if (g.severity === 'ok' && !g.dtorNote) continue;
        const tag = (g.severity === 'n+1' && g.identical) ? 'DUP' : g.severity.toUpperCase();
        const cls = g.severity === 'n+1' ? 'flag-n1' : g.severity === 'slow' ? 'flag-slow' : 'flag-dup';
        chips.push({ tag, cls, count: `${g.count}x`, loc: g.loc, caller: g.caller, nodeId: g.nodeId, context: `SQL ${tag} ${g.count}x` });
        if (chips.length >= 4) break;
      }
      for (const g of (data.http || [])) {
        if (g.severity === 'ok' && !g.inPdoTx) continue;
        const tag = g.inPdoTx ? 'TX' : g.severity === 'n+1' ? 'LOOP' : 'SLOW';
        const cls = (g.inPdoTx || g.severity === 'n+1') ? 'flag-n1' : 'flag-slow';
        chips.push({ tag, cls, count: `${g.count}x`, loc: g.loc, caller: g.caller, nodeId: g.nodeId, context: `HTTP ${tag} ${g.count}x` });
        if (chips.length >= 6) break;
      }
      for (const g of (data.redis || [])) {
        if (g.severity === 'ok' && !g.dtorNote) continue;
        const tag = g.severity === 'loop' ? 'LOOP' : g.severity === 'fail' ? 'FAIL' : 'SLOW';
        const cls = (g.severity === 'loop' || g.severity === 'fail') ? 'flag-n1' : 'flag-slow';
        chips.push({ tag, cls, count: `${g.count}x`, loc: g.loc, caller: g.caller, nodeId: g.nodeId, context: `Redis ${tag} ${g.count}x` });
        if (chips.length >= 6) break;
      }
      if (!chips.length) {
        findingsEl.innerHTML = '';
        findingsEl.hidden = true;
        return;
      }
      findingsEl.hidden = false;
      findingsEl.innerHTML = chips.map((c, idx) =>
        `<button type="button" class="finding-chip ${c.nodeId === null || c.nodeId === undefined ? 'unlinked' : ''}" data-fi="${idx}" title="${esc(c.caller)}">`
        + `<span class="flag ${c.cls}">${esc(c.tag)}</span>`
        + `<span>${esc(c.count)}</span>`
        + `<span style="color:var(--teal)">${esc(c.loc)}</span>`
        + `</button>`
      ).join('');
      findingsEl.querySelectorAll('.finding-chip').forEach(btn => {
        btn.addEventListener('click', () => {
          const c = chips[Number(btn.dataset.fi)];
          jumpToCaller(c.nodeId, c.loc, c.caller, c.context, true);
        });
      });
    }

    function renderCrumbs() {
      btnReset.disabled = zoomStack.length === 0;
      if (!zoomStack.length) {
        crumbsEl.replaceChildren();
        return;
      }
      const parts = [`<button type="button" class="crumb-btn" data-idx="-1">root</button>`];
      const start = Math.max(0, zoomStack.length - 10);
      if (start > 0) parts.push(`<button type="button" class="crumb-btn" data-idx="${start - 1}" aria-label="Earlier calls">…</button>`);
      zoomStack.slice(start).forEach((n, i) => {
        parts.push(`<span aria-hidden="true">&rsaquo;</span><button type="button" class="crumb-btn" data-idx="${i + start}">${esc(n.short)}</button>`);
      });
      crumbsEl.innerHTML = parts.join('');
      crumbsEl.scrollLeft = crumbsEl.scrollWidth;
      crumbsEl.querySelectorAll('.crumb-btn').forEach(btn => {
        btn.addEventListener('click', () => {
          const idx = Number(btn.dataset.idx);
          zoomStack = idx < 0 ? [] : zoomStack.slice(0, idx + 1);
          selectedNodeId = zoomStack.length ? zoomStack[zoomStack.length - 1].id : null;
          renderChart(selectedNodeId);
          if (selectedNodeId === null) resetDetails();
        });
      });
    }

    function renderChart(focusNodeId = null) {
      if (activeTab !== 'flame') return;
      const focused = chartEl.contains(document.activeElement) ? document.activeElement.dataset.nodeId : undefined;
      renderCrumbs();
      btnTime.setAttribute('aria-pressed', mode === 'time');
      btnMem.setAttribute('aria-pressed', mode === 'memory');
      computeMatches();
      const matchIdSet = new Set(matches.map(n => n.id));
      const zoomNode = zoomStack.length ? zoomStack[zoomStack.length - 1] : null;
      const activeRoots = zoomNode ? [zoomNode] : roots;
      const total = activeRoots.reduce((s, r) => s + metric(r), 0) || 1;
      const W = Math.max(1, chartEl.clientWidth - 2 * parseFloat(getComputedStyle(chartEl).paddingLeft));
      const rowH = window.matchMedia('(pointer: coarse)').matches ? 34 : 26, gap = 2;
      const rects = [];
      let maxD = 0;
      const stack = [];
      const sortedRoots = [...activeRoots].sort((a, b) => metric(b) - metric(a));
      let rx = 0;
      const rootJobs = [];
      for (const r of sortedRoots) {
        // Keep an explicitly selected call visible even with zero time or allocations.
        const rw = zoomNode ? W : (metric(r) / total) * W;
        if (rw >= 1.5) rootJobs.push({ node: r, depth: 0, x: rx, w: rw });
        rx += rw;
      }
      for (let i = rootJobs.length - 1; i >= 0; i--) stack.push(rootJobs[i]);
      const visibleIds = new Set();
      while (stack.length > 0) {
        const item = stack.pop();
        const { node, depth, x, w } = item;
        if (w < 1.5 || visibleIds.has(node.id)) continue;
        visibleIds.add(node.id);
        if (depth > maxD) maxD = depth;
        rects.push(item);
        if (!node.children.length) continue;
        const nm = metric(node);
        const children = [...node.children].sort((a, b) => metric(b) - metric(a));
        const denom = Math.max(nm, children.reduce((s, c) => s + metric(c), 0)) || 1;
        let cx = x;
        const childJobs = [];
        for (const c of children) {
          const cw = (metric(c) / denom) * w;
          if (cw >= 1.5) childJobs.push({ node: c, depth: depth + 1, x: cx, w: cw });
          cx += cw;
        }
        for (let i = childJobs.length - 1; i >= 0; i--) stack.push(childJobs[i]);
      }

      let visibleHitCount = 0;
      for (const id of matchIdSet) {
        if (visibleIds.has(id)) visibleHitCount++;
      }

      const ancestorWithHiddenMatch = new Set();
      if (matchIdSet.size > 0 && visibleHitCount < matchIdSet.size) {
        const visited = new Set();
        for (const n of matches) {
          if (visibleIds.has(n.id)) continue;
          let cur = n.parent >= 0 ? byId.get(n.parent) : null;
          while (cur && !visited.has(cur.id)) {
            visited.add(cur.id);
            if (visibleIds.has(cur.id)) {
              ancestorWithHiddenMatch.add(cur.id);
              break;
            }
            cur = cur.parent >= 0 ? byId.get(cur.parent) : null;
          }
        }
      }
      updateSearchControls(visibleHitCount);

      const H = (maxD + 1) * (rowH + gap) + 10;
      const isLight = document.documentElement.getAttribute('data-theme') === 'light';
      const svgParts = [`<svg width="${W}" height="${H}" role="group" aria-label="Flamegraph" xmlns="http://www.w3.org/2000/svg">`];
      rects.forEach((r, idx) => {
        const y = r.depth * (rowH + gap) + 3;
        const hit = matchIdSet.has(r.node.id);
        const isCurrentMatch = hit && matchIndex >= 0 && matches[matchIndex] && matches[matchIndex].id === r.node.id;
        const isSel = selectedNodeId === null ? isCurrentMatch : selectedNodeId === r.node.id;
        const fill = hit ? '#60aea8' : colorFor(r.node);
        const isDimmedVendor = !hit && dimVendor && r.node.vendor;
        const fg = hit ? '#131315' : (isDimmedVendor ? (isLight ? '#3a3832' : '#b8b8bc') : '#f6f4ee');
        const pct = ((metric(r.node) / total) * 100).toFixed(1) + '%';
        const space = Math.floor((r.w - 10) / 7.3);
        const full = `${r.node.short} (${pct})`;
        const label = space < 5 ? '' : full.length <= space ? full
          : r.node.short.length <= space ? r.node.short : r.node.short.slice(0, space - 1) + '…';
        const hiddenBar = ancestorWithHiddenMatch.has(r.node.id)
          ? `<rect x="${r.x.toFixed(1)}" y="${y + rowH - 3}" width="${Math.max(1, r.w - 1).toFixed(1)}" height="3" fill="#60aea8" pointer-events="none"/>`
          : '';
        const aria = `${r.node.name} (${r.node.loc}), inclusive ${fmtNs(r.node.inclNs)}, self ${fmtNs(r.node.selfNs)}, ${r.node.calls} calls`;
        const cls = `frame${isSel ? ' is-selected' : ''}${hit ? ' is-match' : ''}`;
        const clipId = `ztc-${r.node.id}-${idx}`;
        svgParts.push(
          `<g class="${cls}" tabindex="0" role="button" data-i="${idx}" data-node-id="${r.node.id}" aria-label="${esc(aria)}">`
          + `<rect x="${r.x.toFixed(1)}" y="${y}" width="${Math.max(1, r.w - 1).toFixed(1)}" height="${rowH}" rx="4" fill="${fill}"/>`
          + hiddenBar
          + `<clipPath id="${clipId}"><rect x="${r.x.toFixed(1)}" y="${y}" width="${Math.max(1, r.w - 8).toFixed(1)}" height="${rowH}"/></clipPath>`
          + `<text x="${(r.x + 6).toFixed(1)}" y="${y + rowH / 2 + 4}" fill="${fg}" font-size="12" font-family="ui-monospace, SFMono-Regular, Menlo, monospace" clip-path="url(#${clipId})">${esc(label)}</text>`
          + `</g>`
        );
      });
      svgParts.push('</svg>');
      chartEl.innerHTML = rects.length ? svgParts.join('') : (mode === 'memory' ? 'No allocations in this view.' : 'No timed calls.');

      const frameEls = Array.from(chartEl.querySelectorAll('.frame'));
      const elByNodeId = new Map();
      let tabStop = frameEls[0];
      frameEls.forEach(el => {
        const idx = Number(el.dataset.i);
        const item = rects[idx];
        elByNodeId.set(item.node.id, el);
        el.setAttribute('tabindex', el === tabStop ? '0' : '-1');

        const activate = () => {
          selectedNodeId = item.node.id;
          showNodeDetails(item.node);
          if (item.node !== zoomNode) {
            zoomStack = buildPathToNode(item.node.id);
            renderChart(item.node.id);
          }
        };

        el.addEventListener('mouseenter', () => showNodeDetails(item.node));
        el.addEventListener('focus', () => {
          tabStop.setAttribute('tabindex', '-1');
          tabStop = el;
          el.setAttribute('tabindex', '0');
          showNodeDetails(item.node);
        });
        el.addEventListener('click', activate);
        el.addEventListener('keydown', e => {
          if (e.key === 'Enter' || e.key === ' ') {
            e.preventDefault();
            activate();
          } else if (e.key === 'Escape') {
            e.preventDefault();
            if (zoomStack.length > 0) {
              zoomStack = zoomStack.slice(0, -1);
              selectedNodeId = zoomStack.length ? zoomStack[zoomStack.length - 1].id : null;
              renderChart(selectedNodeId);
              if (selectedNodeId === null) {
                const root = chartEl.querySelector('.frame');
                if (root) root.focus({ preventScroll: true });
                else resetDetails();
              }
            }
          } else if (e.key === 'ArrowRight') {
            e.preventDefault();
            frameEls[idx + 1]?.focus();
          } else if (e.key === 'ArrowLeft') {
            e.preventDefault();
            frameEls[idx - 1]?.focus();
          } else if (e.key === 'ArrowUp') {
            e.preventDefault();
            if (item.node.parent >= 0 && elByNodeId.has(item.node.parent)) {
              elByNodeId.get(item.node.parent).focus();
            }
          } else if (e.key === 'ArrowDown') {
            e.preventDefault();
            const child = rects[idx + 1];
            if (child && child.node.parent === item.node.id) frameEls[idx + 1].focus();
          }
        });
      });

      if (focusNodeId !== null) chartEl.scrollTop = 0;
      const focusId = focusNodeId ?? (focused === undefined ? null : Number(focused));
      if (focusId !== null && frameEls.length) {
        (elByNodeId.get(focusId) || frameEls[0]).focus({ preventScroll: true });
      }
    }

    function renderWaterfall() {
      const timeline = data.timeline || [];
      if (!timeline.length) {
        wfEl.innerHTML = '';
        return;
      }
      const wall = Math.max(1, m.wallNs || 1);
      const rows = timeline.map((ev, idx) => {
        const left = Math.min(99.5, (ev.startNs / wall) * 100);
        const width = Math.max(0.4, Math.min(100 - left, (ev.ns / wall) * 100));
        const color = ev.kind === 'http' ? 'var(--http)' : ev.kind === 'redis' ? 'var(--ochre)' : 'var(--teal)';
        const cls = ev.kind === 'http' ? 'flag-http' : ev.kind === 'redis' ? 'flag-slow' : 'flag-ok';
        const jumpBtn = ev.nodeId !== null && ev.nodeId !== undefined
          ? `<button type="button" class="wf-jump-btn" data-wi="${idx}">Show caller</button>`
          : '';
        return `<details><summary class="wf-row" title="${esc(ev.label)}">`
          + `<span class="flag ${cls}">${ev.kind.toUpperCase()}</span>`
          + `<span class="wf-loc">${esc(ev.loc)}</span>`
          + `<div class="wf-track"><div class="wf-bar" style="left:${left.toFixed(2)}%;width:${width.toFixed(2)}%;background:${color}"></div></div>`
          + `<span class="wf-dur">${fmtNs(ev.ns)}</span></summary>`
          + `<div class="wf-label"><span>+${fmtNs(ev.startNs)} &middot; ${esc(ev.label)}</span>${jumpBtn}</div></details>`;
      }).join('');
      const note = (m.timelineTotal || timeline.length) > timeline.length
        ? `<span class="sec-meta">First ${timeline.length} of ${m.timelineTotal}</span>`
        : `<span class="sec-meta">0ms &rarr; ${fmtNs(wall)}</span>`;
      const txHint = m.txHttp
        ? `<div style="margin-bottom:8px;font-size:12px;color:var(--red)"><b>${m.txHttp} HTTP ${m.txHttp === 1 ? 'call' : 'calls'}</b> ran inside an open ${esc(m.txLabel || 'PDO')} transaction (${fmtNs(m.txHttpWallNs || 0)}).</div>`
        : '';
      const chains = data.httpChains || [];
      const seqHint = chains.length
        ? `<div style="margin-bottom:8px;font-size:12px;color:var(--http)">${chains[0].count} sequential HTTP calls (${esc(chains[0].loc)}): <b>${fmtNs(chains[0].totalNs)}</b> total (longest single call <b>${fmtNs(chains[0].longestNs)}</b>)</div>`
        : '';
      wfEl.innerHTML = `<div class="section-title"><span>I/O Waterfall</span>${note}</div>${txHint}${seqHint}<div class="wf-wrap">${rows}</div>`;
      wfEl.querySelectorAll('.wf-jump-btn').forEach(btn => {
        btn.addEventListener('click', () => {
          const ev = timeline[Number(btn.dataset.wi)];
          jumpToCaller(ev.nodeId, ev.loc, ev.loc, ev.kind.toUpperCase(), true);
        });
      });
    }

    function renderDiff() {
      const d = data.diff;
      if (!d) {
        diffEl.innerHTML = '';
        return;
      }
      const deltaPct = (b, a) => b === 0 ? (a === 0 ? '0.0%' : 'new') : ((a - b) / Math.abs(b) * 100).toFixed(1) + '%';
      const deltaCls = diffVal => diffVal < 0 ? ' delta-good' : (diffVal > 0 ? ' delta-bad' : '');
      const rows = [
        ['Wall time', fmtNs(d.beforeWallNs), fmtNs(d.afterWallNs), deltaPct(d.beforeWallNs, d.afterWallNs), d.afterWallNs - d.beforeWallNs],
        ['Peak RAM', fmtB(d.beforePeakMem), fmtB(d.afterPeakMem), deltaPct(d.beforePeakMem, d.afterPeakMem), d.afterPeakMem - d.beforePeakMem],
        ['SQL queries', `${d.beforeSql} (${fmtNs(d.beforeSqlNs)})`, `${d.afterSql} (${fmtNs(d.afterSqlNs)})`, `${d.afterSql - d.beforeSql >= 0 ? '+' : ''}${d.afterSql - d.beforeSql}`, d.afterSql - d.beforeSql],
        ['SQL N+1', String(d.beforeN1), String(d.afterN1), `${d.afterN1 - d.beforeN1 >= 0 ? '+' : ''}${d.afterN1 - d.beforeN1}`, d.afterN1 - d.beforeN1],
      ];
      if (d.beforeHttp || d.afterHttp) {
        rows.push(['HTTP calls', `${d.beforeHttp} (${fmtNs(d.beforeHttpWallNs)})`, `${d.afterHttp} (${fmtNs(d.afterHttpWallNs)})`, `${d.afterHttp - d.beforeHttp >= 0 ? '+' : ''}${d.afterHttp - d.beforeHttp}`, d.afterHttp - d.beforeHttp]);
      }
      if (d.beforeRedis || d.afterRedis) {
        rows.push(['Redis calls', `${d.beforeRedis} (${fmtNs(d.beforeRedisNs)})`, `${d.afterRedis} (${fmtNs(d.afterRedisNs)})`, `${d.afterRedis - d.beforeRedis >= 0 ? '+' : ''}${d.afterRedis - d.beforeRedis}`, d.afterRedis - d.beforeRedis]);
      }
      const summaryRows = rows.map(r =>
        `<tr><td class="diff-metric">${esc(r[0])}</td><td class="num" data-label="before">${esc(r[1])}</td><td class="num" data-label="after">${esc(r[2])}</td><td class="num${deltaCls(r[4])}" data-label="delta"><b>${esc(r[3])}</b></td></tr>`
      ).join('');
      let extra = '';
      if (d.tracingNote) {
        extra += `<div style="margin:6px 0;color:var(--ochre);font-size:12px">${esc(d.tracingNote)}</div>`;
      }
      if (d.workChanges && d.workChanges.length) {
        const items = d.workChanges.slice(0, 12).map(c => `<li><code>${esc(c.label)}</code><b>${c.before} &rarr; ${c.after}</b></li>`).join('');
        extra += `<div class="section-title"><span>Observed Call Changes</span><span class="sec-meta">${d.workChanges.length}</span></div><ul class="work-changes">${items}</ul>`;
      }
      if (d.functions && d.functions.length) {
        const fRows = d.functions.map(f =>
          `<tr><td class="diff-metric">${esc(f.name)}</td><td class="num" data-label="calls">${f.beforeCalls} &rarr; ${f.afterCalls}</td><td class="num" data-label="self">${fmtNs(f.beforeSelfNs)} &rarr; ${fmtNs(f.afterSelfNs)}</td><td class="num${deltaCls(f.selfDeltaNs)}" data-label="delta"><b>${f.selfDeltaNs >= 0 ? '+' : ''}${fmtNs(f.selfDeltaNs)}</b></td></tr>`
        ).join('');
        extra += `<div class="section-title"><span>Top Function Deltas</span></div><table class="diff-table"><thead><tr><th>Function</th><th class="num">Calls</th><th class="num">Self Time</th><th class="num">Delta</th></tr></thead><tbody>${fRows}</tbody></table>`;
      }
      diffEl.innerHTML =
        `<div class="section-title"><span>Comparison: ${esc(d.beforeScript)} &rarr; ${esc(d.afterScript)}</span></div>`
        + `<table class="diff-table"><thead><tr><th>Metric</th><th class="num">Before</th><th class="num">After</th><th class="num">Delta</th></tr></thead><tbody>${summaryRows}</tbody></table>`
        + extra;
    }

    function renderDiagnosticsTab() {
      const diags = data.diagnostics || [];
      if (!diags.length) {
        diagEl.innerHTML = '';
        return;
      }
      const badgeCls = k => (k === 'n+1' || k === 'tx_http' || k === 'retention') ? 'flag-n1'
        : (k === 'sql_dup' || k === 'gc') ? 'flag-dup'
        : (k === 'http' || k === 'http_seq') ? 'flag-http'
        : (k === 'sql_slow' || k === 'redis' || k === 'session' || k === 'compile') ? 'flag-slow'
        : 'flag-ok';
      const cards = diags.map((d, idx) => {
        const metricsHtml = Object.entries(d.metrics || {})
          .map(([k, v]) => `<span>${esc(k)}: <b>${esc(v)}</b></span>`)
          .join('');
        const sqlHtml = d.sql ? `<div class="diag-sql">${esc(d.sql)}</div>` : '';
        const pathHtml = (d.callPath && d.callPath.length)
          ? `<span>${d.callPath.slice(-4).map(esc).join(' &rsaquo; ')}</span>`
          : (d.loc ? `<span>${esc(d.loc)}</span>` : '<span></span>');
        const jumpBtns = [];
        if (d.appNodeId !== null && d.appNodeId !== undefined && d.appNodeId !== d.nodeId) {
          jumpBtns.push(`<button type="button" class="diag-jump-btn diag-jump-app" data-di="${idx}" data-target="app">Jump to app caller</button>`);
        }
        if (d.nodeId !== null && d.nodeId !== undefined) {
          jumpBtns.push(`<button type="button" class="diag-jump-btn" data-di="${idx}" data-target="self">Show in flamegraph</button>`);
        }
        const jumpHtml = jumpBtns.length ? `<span class="diag-actions">${jumpBtns.join('')}</span>` : '';
        return `<article class="diag-card">`
          + `<div class="diag-head"><div class="diag-left"><span class="flag ${badgeCls(d.kind)}">${esc(d.badge)}</span><span class="diag-title">${esc(d.title)}</span></div><span class="diag-impact">${esc(d.impact)}</span></div>`
          + `<div class="diag-advice">${esc(d.advice)}</div>`
          + `<div class="diag-meta">${metricsHtml}</div>`
          + sqlHtml
          + `<div class="diag-foot">${pathHtml}${jumpHtml}</div>`
          + `</article>`;
      }).join('');
      diagEl.innerHTML = `<div class="section-title"><span>Findings (${diags.length})</span><span class="sec-meta">Measured runtime evidence</span></div><div class="diag-list">${cards}</div>`;
      diagEl.querySelectorAll('.diag-jump-btn').forEach(btn => {
        btn.addEventListener('click', () => {
          const d = diags[Number(btn.dataset.di)];
          if (!d) return;
          if (btn.dataset.target === 'app') {
            jumpToCaller(d.appNodeId, d.appCaller || d.title, d.appCaller || d.title, `${d.badge} app caller`, true);
          } else {
            jumpToCaller(d.nodeId, d.loc || d.title, d.title, `${d.badge} ${d.impact}`, true);
          }
        });
      });
    }

    function renderIoTables() {
      let html = '';
      const sql = data.sql || [];
      const http = data.http || [];
      const redis = data.redis || [];

      if (sql.length) {
        const rows = sql.map((g, idx) => {
          const label = (g.severity === 'n+1' && g.identical) ? 'DUP' : g.severity.toUpperCase();
          const cls = g.severity === 'n+1' ? 'flag-n1' : g.severity === 'slow' ? 'flag-slow' : g.severity === 'dup' ? 'flag-dup' : 'flag-ok';
          const prefix = (g.driver ? `[${g.driver}${g.async ? ' async' : ''}] ` : (g.async ? '[async] ' : ''));
          const dtorHtml = g.dtorNote ? `<div style="margin-top:2px;font-size:11px;color:var(--ochre)">${esc(g.dtorNote)}</div>` : '';
          const linked = g.nodeId !== null && g.nodeId !== undefined;
          const callerLine = g.caller ? `<span class="caller-hint">${esc(g.caller)}</span>` : '';
          return `<tr class="io-row" data-kind="sql" data-idx="${idx}">`
            + `<td><span class="flag ${cls}">${esc(label)}</span></td>`
            + `<td class="num">${g.count}x</td>`
            + `<td class="num">${fmtNs(g.totalNs)}</td>`
            + `<td class="num col-avg">${fmtNs(g.avgNs)}</td>`
            + `<td class="loc"><button type="button" class="caller-btn ${linked ? '' : 'unlinked'}" data-kind="sql" data-idx="${idx}" title="${esc(g.caller)}">${esc(g.loc)}</button>${callerLine}</td>`
            + `<td class="stmt">${esc(prefix + g.sql)}${dtorHtml}</td></tr>`;
        }).join('');
        html += `<div class="section-title"><span>SQL Queries (${sql.length} unique)</span><span class="sec-meta">${m.sql || 0} total &middot; ${fmtNs(m.sqlNs || 0)}</span></div>`
          + `<table class="io-table"><thead><tr><th>Flag</th><th class="num">Count</th><th class="num">Total</th><th class="num">Avg</th><th>Location</th><th>Normalized SQL</th></tr></thead><tbody>${rows}</tbody></table>`;
      }
      if (http.length) {
        const rows = http.map((g, idx) => {
          const cls = g.inPdoTx ? 'flag-n1' : g.severity === 'n+1' ? 'flag-n1' : g.severity === 'slow' ? 'flag-slow' : 'flag-http';
          const tag = g.inPdoTx ? 'TX' : g.severity === 'n+1' ? 'LOOP' : g.severity === 'slow' ? 'SLOW' : 'OK';
          const linked = g.nodeId !== null && g.nodeId !== undefined;
          const callerLine = g.caller ? `<span class="caller-hint">${esc(g.caller)}</span>` : '';
          return `<tr class="io-row" data-kind="http" data-idx="${idx}">`
            + `<td><span class="flag ${cls}">${tag}</span></td>`
            + `<td class="num">${g.count}x</td>`
            + `<td class="num">${fmtNs(g.wallNs)}</td>`
            + `<td class="num col-avg">${fmtNs(g.avgNs)}</td>`
            + `<td class="loc-http"><button type="button" class="caller-btn ${linked ? '' : 'unlinked'}" data-kind="http" data-idx="${idx}" title="${esc(g.caller)}">${esc(g.loc)}</button>${callerLine}</td>`
            + `<td class="stmt">${esc(g.url)}</td></tr>`;
        }).join('');
        html += `<div class="section-title"><span>Outgoing HTTP (${http.length} endpoints)</span><span class="sec-meta">${m.http || 0} reqs &middot; ${fmtNs(m.httpWallNs || 0)}</span></div>`
          + `<table class="io-table"><thead><tr><th>Flag</th><th class="num">Count</th><th class="num">Elapsed</th><th class="num">Avg</th><th>Location</th><th>Endpoint (sanitized)</th></tr></thead><tbody>${rows}</tbody></table>`;
      }
      if (redis.length) {
        const rows = redis.map((g, idx) => {
          const cls = g.severity === 'loop' || g.severity === 'fail' ? 'flag-n1' : g.severity === 'slow' ? 'flag-slow' : 'flag-ok';
          const tag = g.severity === 'loop' ? 'LOOP' : g.severity === 'fail' ? 'FAIL' : g.severity === 'slow' ? 'SLOW' : g.mode === 'pipeline' ? 'PIPE' : g.mode === 'multi' ? 'MLTI' : 'OK';
          const dtorHtml = g.dtorNote ? `<div style="margin-top:2px;font-size:11px;color:var(--ochre)">${esc(g.dtorNote)}</div>` : '';
          const linked = g.nodeId !== null && g.nodeId !== undefined;
          const callerLine = g.caller ? `<span class="caller-hint">${esc(g.caller)}</span>` : '';
          return `<tr class="io-row" data-kind="redis" data-idx="${idx}">`
            + `<td><span class="flag ${cls}">${tag}</span></td>`
            + `<td class="num">${g.count}x</td>`
            + `<td class="num">${fmtNs(g.totalNs)}</td>`
            + `<td class="num col-avg">${fmtNs(g.avgNs)}</td>`
            + `<td class="loc"><button type="button" class="caller-btn ${linked ? '' : 'unlinked'}" data-kind="redis" data-idx="${idx}" title="${esc(g.caller)}">${esc(g.loc)}</button>${callerLine}</td>`
            + `<td class="stmt">${esc(g.label)}${dtorHtml}</td></tr>`;
        }).join('');
        html += `<div class="section-title"><span>Redis (${redis.length} groups)</span><span class="sec-meta">${m.redis || 0} calls &middot; ${fmtNs(m.redisNs || 0)}</span></div>`
          + `<table class="io-table"><thead><tr><th>Flag</th><th class="num">Count</th><th class="num">Client</th><th class="num">Avg</th><th>Location</th><th>Operation (keys/values omitted)</th></tr></thead><tbody>${rows}</tbody></table>`;
      }
      ioEl.innerHTML = html;

      const handleIoActivate = (kind, idx) => {
        const list = kind === 'sql' ? sql : kind === 'http' ? http : redis;
        const g = list[idx];
        if (!g) return;
        jumpToCaller(g.nodeId, g.loc, g.caller, `${kind.toUpperCase()} (${g.count}x)`, true);
      };

      ioEl.querySelectorAll('.caller-btn').forEach(btn => {
        btn.addEventListener('click', e => {
          e.stopPropagation();
          handleIoActivate(btn.dataset.kind, Number(btn.dataset.idx));
        });
      });
      ioEl.querySelectorAll('.io-row').forEach(row => {
        row.addEventListener('click', () => {
          const sel = window.getSelection ? window.getSelection() : null;
          if (sel && String(sel).trim().length > 0) return;
          handleIoActivate(row.dataset.kind, Number(row.dataset.idx));
        });
      });
    }

    function renderMethods(el, g) {
      const list = el.querySelector('.class-methods');
      if (list.childElementCount) return;
      const methods = [...g.methods].sort((a, b) => classSort === 'selfNet'
        ? Math.abs(b.selfNet) - Math.abs(a.selfNet) : b[classSort] - a[classSort]);
      list.innerHTML = methods.map((mt, index) =>
        `<div class="class-method-row">`
        + `<span class="class-method-name">${esc(mt.name)}</span>`
        + `<span class="class-method-loc"><button type="button" class="caller-btn class-jump-btn ${mt.nodeId == null ? 'unlinked' : ''}" data-mi="${index}">${esc(mt.loc)}</button></span>`
        + `<span class="class-metric" style="color:var(--muted)">${mt.calls}x</span>`
        + `<span class="class-metric">${fmtNs(mt.selfNs)}</span>`
        + `<span class="class-metric" style="color:var(--muted)">${fmtSignedB(mt.selfNet)}</span>`
        + `</div>`
      ).join('');
      list.addEventListener('click', event => {
        const button = event.target.closest('.class-jump-btn');
        if (!button) return;
        const mt = methods[Number(button.dataset.mi)];
        const note = mt.nodeCount > 1 ? `${g.name} · hottest of ${mt.nodeCount} call sites by self time` : g.name;
        jumpToCaller(mt.nodeId, mt.loc, mt.fullName, note);
      });
    }

    function renderClasses() {
      const classes = data.classes || [];
      if (!classes.length) {
        classesEl.innerHTML = '';
        return;
      }
      const totalSelfNs = Math.max(1, classes.reduce((s, g) => s + Math.max(0, g.selfNs), 0));
      const appCount = classes.filter(g => g.app).length;
      const hasNonApp = appCount < classes.length;
      const filtered = appOnlyClasses ? classes.filter(g => g.app) : classes;
      const sorted = [...filtered].sort((a, b) => {
        if (classSort === 'selfNet') return (Math.abs(b.selfNet) - Math.abs(a.selfNet)) || (b.selfNs - a.selfNs);
        if (classSort === 'calls') return (b.calls - a.calls) || (b.selfNs - a.selfNs);
        return (b.selfNs - a.selfNs) || (Math.abs(b.selfNet) - Math.abs(a.selfNet));
      });
      const limit = showAllClasses ? sorted.length : Math.min(15, sorted.length);
      const visible = sorted.slice(0, limit);

      const rowsHtml = visible.length ? visible.map(g => {
        const pct = ((Math.max(0, g.selfNs) / totalSelfNs) * 100).toFixed(1) + '%';
        const unit = g.kind === 'function' ? ['func', 'funcs'] : g.kind === 'closure' ? ['closure', 'closures'] : g.kind === 'runtime' ? ['frame', 'frames'] : ['method', 'methods'];
        const methodWord = g.methods.length === 1 ? `1 ${unit[0]}` : `${g.methods.length} ${unit[1]}`;
        return `<details ${expandedClasses.has(g) ? 'open' : ''} class="class-item${dimVendor && g.vendor ? ' is-vendor' : ''}">`
          + `<summary class="class-summary">`
          + `<span class="class-name"><span class="class-chev" aria-hidden="true">&#9656;</span><span>${esc(g.name)}</span><span class="class-meta">${methodWord}</span></span>`
          + `<span class="class-metric" style="color:var(--muted)">${g.calls}x</span>`
          + `<span class="class-metric class-time" style="--share:${pct}" title="Summed self time">${fmtNs(g.selfNs)} <span style="color:var(--muted)">(${pct})</span></span>`
          + `<span class="class-metric" title="Signed net memory while inside these calls">${fmtSignedB(g.selfNet)}</span>`
          + `</summary>`
          + `<div class="class-methods"></div>`
          + `</details>`;
      }).join('') : `<div class="class-empty">No application classes or functions in this capture.</div>`;

      const moreBtn = sorted.length > limit
        ? `<div class="class-more"><button type="button" class="btn-classes-more">Show all ${sorted.length} groups</button></div>`
        : '';

      const titleCount = appOnlyClasses ? `${sorted.length} app of ${classes.length}` : `${sorted.length}`;
      const appFilterHtml = hasNonApp
        ? `<button type="button" class="cls-filter ${appOnlyClasses ? 'active' : ''}" aria-pressed="${appOnlyClasses}">App only (${appCount})</button>`
        : '';

      classesEl.innerHTML =
        `<div class="section-title"><span>Classes &amp; Scopes (${titleCount})</span><span class="sec-meta">${classSort === 'selfNet' ? 'Largest change first' : ''}</span></div>`
        + `<div class="class-controls">`
        + `<span>Net memory = allocations minus frees during the call.</span>`
        + `<span class="class-actions">${appFilterHtml}<span class="class-sort-group">`
        + `<button type="button" class="cls-sort ${classSort === 'selfNs' ? 'active' : ''}" data-sort="selfNs">Self time</button>`
        + `<button type="button" class="cls-sort ${classSort === 'selfNet' ? 'active' : ''}" data-sort="selfNet">Net memory</button>`
        + `<button type="button" class="cls-sort ${classSort === 'calls' ? 'active' : ''}" data-sort="calls">Calls</button>`
        + `</span></span></div>`
        + `<div class="class-list"><div class="class-columns"><span>Class or scope</span><span>Calls</span><span>Self time</span><span>Net memory</span></div>${rowsHtml}</div>${moreBtn}`;

      classesEl.querySelectorAll('.class-item').forEach((el, i) => {
        const group = visible[i];
        if (el.open) renderMethods(el, group);
        el.addEventListener('toggle', () => {
          if (el.open) {
            expandedClasses.add(group);
            renderMethods(el, group);
          } else {
            expandedClasses.delete(group);
          }
        });
      });
      const filterBtn = classesEl.querySelector('.cls-filter');
      if (filterBtn) {
        filterBtn.addEventListener('click', () => {
          appOnlyClasses = !appOnlyClasses;
          renderClasses();
          classesEl.querySelector('.cls-filter')?.focus({ preventScroll: true });
        });
      }
      classesEl.querySelectorAll('.cls-sort').forEach(btn => {
        btn.setAttribute('aria-pressed', btn.dataset.sort === classSort);
        btn.addEventListener('click', () => {
          classSort = btn.dataset.sort;
          renderClasses();
          classesEl.querySelector('.cls-sort.active').focus({ preventScroll: true });
        });
      });
      const more = classesEl.querySelector('.btn-classes-more');
      if (more) {
        more.addEventListener('click', () => {
          showAllClasses = true;
          renderClasses();
          classesEl.querySelectorAll('summary')[limit]?.focus();
        });
      }
    }

    btnTime.addEventListener('click', () => {
      mode = 'time';
      btnTime.classList.add('active');
      btnMem.classList.remove('active');
      renderChart();
    });
    btnMem.addEventListener('click', () => {
      mode = 'memory';
      btnMem.classList.add('active');
      btnTime.classList.remove('active');
      renderChart();
    });
    btnVendor.addEventListener('click', () => {
      dimVendor = !dimVendor;
      btnVendor.setAttribute('aria-pressed', dimVendor);
      renderChart();
      renderClasses();
    });
    function resetDetails() {
      detailsEl.textContent = 'Select a frame to zoom in.';
    }
    btnReset.addEventListener('click', () => {
      resetDetails();
      zoomStack = [];
      selectedNodeId = null;
      renderChart();
      chartEl.scrollTop = 0;
      (mode === 'memory' ? btnMem : btnTime).focus({ preventScroll: true });
    });
    searchInput.addEventListener('input', e => {
      query = e.target.value;
      matchIndex = 0;
      renderChart();
    });
    searchInput.addEventListener('keydown', e => {
      if (e.key === 'Enter' && matches.length) {
        e.preventDefault();
        const step = e.shiftKey ? -1 : selectedNodeId === matches[matchIndex]?.id ? 1 : 0;
        jumpToMatch(matchIndex + step, false);
      } else if (e.key === 'Escape' && query) {
        e.preventDefault();
        searchInput.value = '';
        query = '';
        matchIndex = -1;
        renderChart();
      }
    });
    btnPrev.addEventListener('click', () => jumpToMatch(matchIndex - 1, true));
    btnNext.addEventListener('click', () => jumpToMatch(matchIndex + 1, true));
    btnJump.addEventListener('click', () => jumpToMatch(matchIndex < 0 ? 0 : matchIndex, true));
    if (btnTheme) {
      btnTheme.addEventListener('click', () => {
        const cur = document.documentElement.getAttribute('data-theme');
        document.documentElement.setAttribute('data-theme', cur === 'light' ? 'dark' : 'light');
        renderChart();
      });
    }

    const onResize = () => {
      if (activeTab !== 'flame' || chartEl.clientWidth === lastWidth) return;
      lastWidth = chartEl.clientWidth;
      renderChart();
    };
    window.addEventListener('resize', onResize);

    renderDiff();
    renderAnatomy();
    renderFindings();
    renderDiagnosticsTab();
    renderIoTables();
    renderClasses();
    renderWaterfall();
    setActiveTab(activeTab, false);

    return {
      rerender: () => renderChart(),
      destroy: () => window.removeEventListener('resize', onResize),
    };
  }

  function buildKpiHtml(data) {
    const m = data.meta;
    const ioParts = [];
    if ((m.sql || 0) > 0) ioParts.push(`${m.sql} SQL`);
    if ((m.http || 0) > 0) ioParts.push(`${m.http} HTTP`);
    if ((m.redis || 0) > 0) ioParts.push(`${m.redis} Redis`);
    const ioMain = ioParts.length ? ioParts.join(' · ') : '0 calls';
    const ioTime = (m.sqlNs || 0) + (m.httpWallNs ?? m.httpNs ?? 0) + (m.redisNs || 0);
    const issueParts = [];
    if ((m.nPlusOne || 0) > 0) issueParts.push(`${m.nPlusOne} N+1`);
    if ((m.httpLoops || 0) > 0) issueParts.push(`${m.httpLoops} HTTP loop`);
    if ((m.redisLoops || 0) > 0) issueParts.push(`${m.redisLoops} Redis loop`);
    if ((m.txHttp || 0) > 0) issueParts.push(`${m.txHttp} HTTP in TX`);
    const duplicates = data.sql.filter(g => g.severity === 'dup' || (g.severity === 'n+1' && g.identical)).length;
    const slow = [data.sql, data.http, data.redis].reduce((n, groups) => n + groups.filter(g => g.severity === 'slow').length, 0);
    const failed = data.redis.filter(g => g.severity === 'fail').length;
    if (duplicates) issueParts.push(`${duplicates} DUP`);
    if (slow) issueParts.push(`${slow} slow`);
    if (failed) issueParts.push(`${failed} failed`);
    if (m.sessionFinding) issueParts.push(`Session ${fmtNs(m.sessionNs)}`);
    const findingVal = issueParts[0] || (m.dropped ? 'Partial' : 'None');
    const findingSub = m.dropped ? `Dropped ${m.dropped} events` : issueParts.slice(1).join(' · ');
    const findingCls = issueParts.length || m.dropped ? ' is-alert' : '';
    return `<div class="kpi-grid">`
      + `<div class="kpi-card"><span class="kpi-label">Wall time</span><span class="kpi-val">${esc(fmtNs(m.wallNs || 0))}</span><span class="kpi-sub">${(m.cpuNs || 0) > 0 ? 'CPU ' + esc(fmtNs(m.cpuNs)) : 'Elapsed request'}</span></div>`
      + `<div class="kpi-card"><span class="kpi-label">Peak memory</span><span class="kpi-val">${esc(fmtB(m.peakMem || 0))}${m.peakMemNote ? esc(m.peakMemNote) : ''}</span><span class="kpi-sub">${(m.calls || 0).toLocaleString("en-US")} calls</span></div>`
      + `<div class="kpi-card"><span class="kpi-label">I/O</span><span class="kpi-val">${esc(ioMain)}</span><span class="kpi-sub">${ioTime > 0 ? esc(fmtNs(ioTime)) + ' total I/O' : 'No recorded I/O'}</span></div>`
      + `<div class="kpi-card${findingCls}"><span class="kpi-label">I/O warnings</span><span class="kpi-val">${esc(findingVal)}</span><span class="kpi-sub">${esc(findingSub)}</span></div>`
      + `</div>`;
  }

  function buildSectionNav(data) {
    const pills = [];
    if (data.diff) pills.push({ tab: 'diff', label: 'Comparison' });
    pills.push({ tab: 'flame', label: 'Flamegraph' });
    if ((data.diagnostics || []).length > 0) pills.push({ tab: 'findings', label: 'Findings', count: data.diagnostics.length });
    const ioCount = (data.sql || []).length + (data.http || []).length + (data.redis || []).length;
    if (ioCount > 0) pills.push({ tab: 'io', label: 'I/O', count: ioCount });
    if ((data.classes || []).length > 0) pills.push({ tab: 'classes', label: 'Classes', count: data.classes.length });
    if ((data.timeline || []).length > 0) pills.push({ tab: 'waterfall', label: 'Waterfall', count: data.meta.timelineTotal });
    return `<nav class="section-nav" role="tablist" aria-label="Report sections">`
      + pills.map((p, i) => `<button type="button" role="tab" class="nav-pill" data-tab="${p.tab}" aria-selected="${i === 0 ? 'true' : 'false'}" tabindex="${i === 0 ? '0' : '-1'}">${esc(p.label)}${p.count ? `<span class="nav-count">${p.count}</span>` : ''}</button>`).join('')
      + `</nav>`;
  }

  function buildHeaderHtml(m) {
    return `<header class="zt-header"><div class="brand-row"><span class="script">${esc(m.script || '')}</span>`
      + (m.app ? `<span class="php-ver">${esc(m.app)}</span>` : '')
      + `<span class="php-ver">PHP ${esc(m.php || '')}</span></div></header>`;
  }

  return { esc, fmtNs, fmtB, fmtSignedB, mount };
})();
JS;
    }

    public static function export(Profile $profile, ?ProfileDiff $diff = null): string
    {
        $viewModel = self::buildViewModel($profile, $diff);
        $payload = json_encode(
            $viewModel,
            \JSON_THROW_ON_ERROR | \JSON_HEX_TAG | \JSON_HEX_AMP | \JSON_INVALID_UTF8_SUBSTITUTE,
        );

        $nPlusOne = $profile->nPlusOneCount();
        $httpLoops = $profile->httpNPlusOneCount();
        $redisLoops = $profile->redisLoopCount();
        $dropped = $profile->sqlDropped + $profile->httpDropped + $profile->redisDropped + $profile->nodesDropped;
        $sharedCss = self::sharedCss();
        $sharedJs = self::sharedReportJs();

        $template = <<<'HTML'
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{{TITLE}}</title>
<style>
{{SHARED_CSS}}
  body { padding:16px 20px 32px; max-width:1440px; margin:0 auto; }
  @media (max-width:680px) { body { padding:12px; } }
</style>
</head>
<body>
<header class="zt-header">
  <div class="brand-row">
    <span class="brand">zendtop</span>
    <span class="script">{{SCRIPT}}</span>
    <span class="php-ver">PHP {{PHP_VER}}</span>
  </div>
  <noscript><div class="stats">
    <span>wall <b>{{WALL}}</b></span>
{{CPU_STAT}}
    <span>peak <b>{{PEAK}}</b></span>
    <span>calls <b>{{CALLS}}</b></span>
{{SQL_STAT}}
{{HTTP_STAT}}
{{REDIS_STAT}}
{{SESSION_STAT}}
{{GC_STAT}}
{{COMPILE_STAT}}
{{N_PLUS_ONE_STAT}}
{{LOOPS}}
{{REDIS_LOOPS}}
{{DROPPED}}
  </div></noscript>
</header>

<div id="report-root"></div>

<script>
const DATA = {{PAYLOAD}};
if (window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches) {
  document.documentElement.setAttribute('data-theme', 'light');
}
{{SHARED_JS}}
window.ZendTopReport.mount(document.getElementById('report-root'), DATA, { showThemeButton: true, showHeader: false });
</script>
</body>
</html>
HTML;

        return strtr($template, [
            '{{TITLE}}' => htmlspecialchars(null !== $diff ? 'zendtop diff · '.$diff->before->reportScript().' -> '.$diff->after->reportScript() : 'zendtop · '.$profile->reportScript(), \ENT_QUOTES, 'UTF-8'),
            '{{SHARED_CSS}}' => $sharedCss,
            '{{SHARED_JS}}' => $sharedJs,
            '{{SCRIPT}}' => htmlspecialchars($profile->reportScript(), \ENT_QUOTES, 'UTF-8'),
            '{{PHP_VER}}' => htmlspecialchars($profile->phpVersion, \ENT_QUOTES, 'UTF-8'),
            '{{WALL}}' => htmlspecialchars(Format::ns($profile->wallNs), \ENT_QUOTES, 'UTF-8'),
            '{{CPU_STAT}}' => $profile->cpuNs > 0 ? '<span>cpu <b>'.htmlspecialchars(Format::ns($profile->cpuNs), \ENT_QUOTES, 'UTF-8').'</b></span>' : '',
            '{{PEAK}}' => htmlspecialchars(Format::bytes($profile->peakMemBytes), \ENT_QUOTES, 'UTF-8'),
            '{{CALLS}}' => htmlspecialchars(Format::count($profile->totalCalls), \ENT_QUOTES, 'UTF-8'),
            '{{SQL_STAT}}' => $profile->totalSql > 0 ? '<span>sql <b>'.$profile->totalSql.'</b> ('.htmlspecialchars(Format::ns($profile->totalSqlNs), \ENT_QUOTES, 'UTF-8').')</span>' : '',
            '{{HTTP_STAT}}' => $profile->totalHttp > 0 ? '<span>http <b>'.$profile->totalHttp.'</b> ('.htmlspecialchars(Format::ns($profile->httpWallNs()), \ENT_QUOTES, 'UTF-8').')</span>' : '',
            '{{REDIS_STAT}}' => $profile->totalRedis > 0 ? '<span>redis <b>'.$profile->totalRedis.'</b> ('.htmlspecialchars(Format::ns($profile->totalRedisNs), \ENT_QUOTES, 'UTF-8').')</span>' : '',
            '{{SESSION_STAT}}' => $profile->sessionNs >= 10_000_000 ? '<span>session <b>'.htmlspecialchars(Format::ns($profile->sessionNs), \ENT_QUOTES, 'UTF-8').'</b></span>' : '',
            '{{GC_STAT}}' => $profile->gcRuns > 0 ? '<span>gc <b>'.$profile->gcRuns.'x</b> ('.htmlspecialchars(Format::ns($profile->gcNs), \ENT_QUOTES, 'UTF-8').')</span>' : '',
            '{{COMPILE_STAT}}' => $profile->compileCount > 0 ? '<span>compile <b>'.$profile->compileCount.'</b> ('.htmlspecialchars(Format::ns($profile->compileNs), \ENT_QUOTES, 'UTF-8').')</span>' : '',
            '{{N_PLUS_ONE_STAT}}' => $nPlusOne > 0 ? "<span class=\"stat-red\">{$nPlusOne} N+1</span>" : '',
            '{{LOOPS}}' => $httpLoops > 0 ? '<span class="stat-red">'.$httpLoops.' HTTP '.(1 === $httpLoops ? 'loop' : 'loops').'</span>' : '',
            '{{REDIS_LOOPS}}' => $redisLoops > 0 ? '<span class="stat-red">'.$redisLoops.' Redis '.(1 === $redisLoops ? 'loop' : 'loops').'</span>' : '',
            '{{DROPPED}}' => $dropped > 0 ? '<span class="stat-red">Dropped '.$dropped.' events</span>' : '',
            '{{PAYLOAD}}' => $payload,
        ]);
    }
}
