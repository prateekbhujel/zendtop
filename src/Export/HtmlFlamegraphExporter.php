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

class HtmlFlamegraphExporter
{
    protected const MAX_WATERFALL_EVENTS = 250;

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
                'plan' => $g->plan?->toArray($g->hasActionablePlan()),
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
                'timedOut' => $rg->timedOut,
                'failed' => $rg->failed,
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
                $suffix = $ev->failed ? ' [FAILED]' : ($ev->timedOut ? ' [TIMEOUT]' : '');
                $label = 'direct' === $ev->mode
                    ? ($ev->keys > 0 ? sprintf('%s%s (%d %s)', $ev->cmd, $suffix, $ev->keys, 1 === $ev->keys ? 'key' : 'keys') : $ev->cmd.$suffix)
                    : sprintf('%s%s (%d cmds, %d keys)', $ev->cmd, $suffix, $ev->cmds, $ev->keys);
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
                'beforeExecNs' => $b->execNs(),
                'afterExecNs' => $a->execNs(),
                'beforeCompileNs' => $b->compileTracked ? $b->compileNs : null,
                'afterCompileNs' => $a->compileTracked ? $a->compileNs : null,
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
                'beforeSqlPlanIssues' => $b->sqlPlanIssueCount(),
                'afterSqlPlanIssues' => $a->sqlPlanIssueCount(),
                'workChanges' => $diff->workChanges,
                'functions' => $fnDeltas,
            ];
        }

        $txHttpEvents = $profile->transactionHttpEvents();

        $xdupCount = 0;
        $diagnostics = [];
        foreach ($profile->diagnostics(false) as $d) {
            if ('XDUP' === $d->badge) {
                $xdupCount++;
            }
            $mode = \ZendTop\Profile\Diagnostic::KIND_MEMORY === $d->kind ? 'memory' : 'time';
            $nodeId = $d->nodeId;
            if (null === $nodeId && null !== $d->funcId) {
                $hottest = $profile->hottestNodeForFunc($d->funcId, $mode);
                if (null !== $hottest) {
                    $nodeId = $hottest->id;
                }
            }
            $appNodeId = $d->appNodeId;
            if (null === $appNodeId && null !== $d->appFuncId && $d->appFuncId !== $d->funcId) {
                $appHottest = $profile->hottestNodeForFunc($d->appFuncId, $mode);
                if (null !== $appHottest) {
                    $appNodeId = $appHottest->id;
                }
            }
            if ($appNodeId === $nodeId) {
                $appNodeId = null;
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
                'plan' => $d->sqlPlan?->toArray($d->sqlPlan->hasIssues()),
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

        $lineSamples = [];
        foreach (\array_slice($profile->lineSamples, 0, 128) as $ls) {
            $lineSamples[] = [
                'loc' => self::location($ls['file'], $ls['line'], ''),
                'line' => $ls['line'],
                'func' => Format::cleanFuncName($ls['func']),
                'samples' => $ls['samples'],
                'ns' => $ls['ns'],
            ];
        }

        $samplingMeta = $profile->sampleIntervalMs > 0 ? [
            'intervalMs' => $profile->sampleIntervalMs,
            'sampleOnly' => $profile->sampleOnly,
            'samples' => $profile->sampleCount,
            'dropped' => $profile->sampleDropped,
        ] : null;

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
                'sqlXdup' => $xdupCount,
                'sqlPlanIssues' => $profile->sqlPlanIssueCount(),
                'sqlFullScans' => $profile->sqlFullScanCount(),
                'httpLoops' => $profile->httpNPlusOneCount(),
                'redisLoops' => $profile->redisLoopCount(),
                'dropped' => $profile->sqlDropped + $profile->httpDropped + $profile->redisDropped + $profile->nodesDropped,
                'nodesDropped' => $profile->nodesDropped,
                'timelineTotal' => \count($events),
                'workerMemory' => $workerMemory,
                'sampling' => $samplingMeta,
            ],
            'nodes' => $nodes,
            'classes' => self::buildClasses($profile),
            'lineSamples' => $lineSamples,
            'diagnostics' => $diagnostics,
            'sql' => $sqlGroups,
            'http' => $httpGroups,
            'redis' => $redisGroups,
            'httpChains' => $httpChains,
            'timeline' => $timeline,
            'diff' => $diffData,
        ];
    }

    protected static function caller(Profile $profile, int $nodeId, string $name): ?CallNode
    {
        $node = $profile->resolveEventNode($nodeId, $name);

        return $node?->func->name === $name ? $node : null;
    }

    protected static function location(string $file, int $line, string $fallback): string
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

    /** @var array<string, string> */
    protected static array $assetCache = [];

    /**
     * Return the shared stylesheet used by offline HTML reports and the local web UI.
     */
    public static function sharedCss(): string
    {
        return self::loadAsset('report.css')."\n".self::loadAsset('ink.css');
    }

    /**
     * Return the shared interactive report script used by offline HTML reports and the local web UI.
     */
    public static function sharedReportJs(): string
    {
        return self::loadAsset('report.js');
    }

    /**
     * Load and memoize a static report asset file from disk.
     */
    protected static function loadAsset(string $name): string
    {
        if (isset(self::$assetCache[$name])) {
            return self::$assetCache[$name];
        }
        $path = __DIR__.'/assets/'.$name;
        $contents = @file_get_contents($path);
        if (false === $contents) {
            throw new \RuntimeException("Unable to read zendtop report asset: {$path}");
        }

        return self::$assetCache[$name] = rtrim($contents, "\r\n");
    }

    public static function export(Profile $profile, ?ProfileDiff $diff = null): string
    {
        $viewModel = self::buildViewModel($profile, $diff);
        $payload = json_encode(
            $viewModel,
            \JSON_THROW_ON_ERROR | \JSON_HEX_TAG | \JSON_HEX_AMP | \JSON_INVALID_UTF8_SUBSTITUTE,
        );

        $nPlusOne = $profile->nPlusOneCount();
        $sqlPlanIssues = $profile->sqlPlanIssueCount();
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
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64'%3E%3Crect x='2' y='2' width='60' height='60' rx='12' fill='%230d0e11' stroke='%23262830' stroke-width='2'/%3E%3Crect x='12' y='14' width='40' height='9' rx='2' fill='%23fa304b'/%3E%3Crect x='12' y='27' width='28' height='9' rx='2' fill='%23e05b38'/%3E%3Crect x='43' y='27' width='9' height='9' rx='2' fill='%232d3039'/%3E%3Crect x='12' y='40' width='18' height='9' rx='2' fill='%23d98236'/%3E%3Crect x='33' y='40' width='11' height='9' rx='2' fill='%232d3039'/%3E%3C/svg%3E">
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
    <span class="brand">zend<span class="brand-accent">top</span></span>
    <span class="script">{{SCRIPT}}</span>
{{SAMPLE_BADGE}}
    <span class="php-ver">PHP {{PHP_VER}}</span>
  </div>
  <noscript><div class="stats">
    <span>wall <b>{{WALL}}</b></span>
{{CPU_STAT}}
    <span>peak <b>{{PEAK}}</b></span>
    <span>{{CALLS_LABEL}} <b>{{CALLS}}</b></span>
{{SQL_STAT}}
{{HTTP_STAT}}
{{REDIS_STAT}}
{{SESSION_STAT}}
{{GC_STAT}}
{{COMPILE_STAT}}
{{N_PLUS_ONE_STAT}}
{{SQL_PLAN_STAT}}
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
            '{{SAMPLE_BADGE}}' => $profile->sampleIntervalMs > 0
                ? '    <span class="php-ver">'.htmlspecialchars(($profile->sampleOnly ? 'sample-only ' : 'sampled ').$profile->sampleIntervalMs.'ms', \ENT_QUOTES, 'UTF-8').'</span>'
                : '',
            '{{PHP_VER}}' => htmlspecialchars($profile->phpVersion, \ENT_QUOTES, 'UTF-8'),
            '{{WALL}}' => htmlspecialchars(Format::ns($profile->wallNs), \ENT_QUOTES, 'UTF-8'),
            '{{CPU_STAT}}' => $profile->cpuNs > 0 ? '<span>cpu <b>'.htmlspecialchars(Format::ns($profile->cpuNs), \ENT_QUOTES, 'UTF-8').'</b></span>' : '',
            '{{PEAK}}' => htmlspecialchars(Format::bytes($profile->peakMemBytes), \ENT_QUOTES, 'UTF-8'),
            '{{CALLS_LABEL}}' => $profile->sampleOnly ? 'samples' : 'calls',
            '{{CALLS}}' => htmlspecialchars(Format::count($profile->sampleOnly ? $profile->sampleCount : $profile->totalCalls), \ENT_QUOTES, 'UTF-8'),
            '{{SQL_STAT}}' => $profile->totalSql > 0 ? '<span>sql <b>'.$profile->totalSql.'</b> ('.htmlspecialchars(Format::ns($profile->totalSqlNs), \ENT_QUOTES, 'UTF-8').')</span>' : '',
            '{{HTTP_STAT}}' => $profile->totalHttp > 0 ? '<span>http <b>'.$profile->totalHttp.'</b> ('.htmlspecialchars(Format::ns($profile->httpWallNs()), \ENT_QUOTES, 'UTF-8').')</span>' : '',
            '{{REDIS_STAT}}' => $profile->totalRedis > 0 ? '<span>redis <b>'.$profile->totalRedis.'</b> ('.htmlspecialchars(Format::ns($profile->totalRedisNs), \ENT_QUOTES, 'UTF-8').')</span>' : '',
            '{{SESSION_STAT}}' => $profile->sessionNs >= 10_000_000 ? '<span>session <b>'.htmlspecialchars(Format::ns($profile->sessionNs), \ENT_QUOTES, 'UTF-8').'</b></span>' : '',
            '{{GC_STAT}}' => $profile->gcRuns > 0 ? '<span>gc <b>'.$profile->gcRuns.'x</b> ('.htmlspecialchars(Format::ns($profile->gcNs), \ENT_QUOTES, 'UTF-8').')</span>' : '',
            '{{COMPILE_STAT}}' => $profile->compileCount > 0 ? '<span>compile <b>'.$profile->compileCount.'</b> ('.htmlspecialchars(Format::ns($profile->compileNs), \ENT_QUOTES, 'UTF-8').')</span>' : '',
            '{{N_PLUS_ONE_STAT}}' => $nPlusOne > 0 ? "<span class=\"stat-red\">{$nPlusOne} N+1</span>" : '',
            '{{SQL_PLAN_STAT}}' => $sqlPlanIssues > 0 ? "<span class=\"stat-red\">{$sqlPlanIssues} SQL ".(1 === $sqlPlanIssues ? 'plan' : 'plans').'</span>' : '',
            '{{LOOPS}}' => $httpLoops > 0 ? '<span class="stat-red">'.$httpLoops.' HTTP '.(1 === $httpLoops ? 'loop' : 'loops').'</span>' : '',
            '{{REDIS_LOOPS}}' => $redisLoops > 0 ? '<span class="stat-red">'.$redisLoops.' Redis '.(1 === $redisLoops ? 'loop' : 'loops').'</span>' : '',
            '{{DROPPED}}' => $dropped > 0 ? '<span class="stat-red">Dropped '.$dropped.' events</span>' : '',
            '{{PAYLOAD}}' => $payload,
        ]);
    }
}
