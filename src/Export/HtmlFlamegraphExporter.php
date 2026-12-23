<?php

declare(strict_types=1);

namespace ZendTop\Export;

use ZendTop\Format;
use ZendTop\Profile\HttpEvent;
use ZendTop\Profile\Profile;
use ZendTop\Profile\ProfileDiff;
use ZendTop\Profile\RedisEvent;
use ZendTop\Profile\SqlEvent;
use ZendTop\Sql\QueryNormalizer;

final class HtmlFlamegraphExporter
{
    private const MAX_WATERFALL_EVENTS = 250;

    public static function export(Profile $profile, ?ProfileDiff $diff = null): string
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
                    'loc' => $f->shortLocation(),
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
            $sqlGroups[] = [
                'severity' => $g->severity,
                'identical' => $g->identicalRaw,
                'driver' => $g->driver,
                'async' => $g->async,
                'count' => $g->count,
                'totalNs' => $g->totalNs,
                'avgNs' => $g->avgNs(),
                'maxNs' => $g->maxNs,
                'loc' => $g->tableLocation(),
                'caller' => $g->displayCaller(),
                'sql' => $g->normalizedSql,
                'dtorNote' => $profile->sqlGroupDtorSummary($g),
            ];
        }

        $httpGroups = [];
        foreach ($profile->httpGroups() as $hg) {
            $httpGroups[] = [
                'severity' => $hg->severity,
                'inPdoTx' => $hg->inPdoTxCount,
                'count' => $hg->count,
                'wallNs' => $hg->wallNs(),
                'avgNs' => $hg->avgNs(),
                'maxNs' => $hg->maxNs,
                'loc' => $hg->tableLocation(),
                'caller' => $hg->displayCaller(),
                'url' => $hg->normalizedUrl,
            ];
        }

        $redisGroups = [];
        foreach ($profile->redisGroups() as $rg) {
            $redisGroups[] = [
                'severity' => $rg->severity,
                'mode' => $rg->mode,
                'count' => $rg->count,
                'cmds' => $rg->totalCmds,
                'keys' => $rg->totalKeys,
                'totalNs' => $rg->totalNs,
                'avgNs' => $rg->avgNs(),
                'maxNs' => $rg->maxNs,
                'loc' => $rg->tableLocation(),
                'caller' => $rg->displayCaller(),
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
                'loc' => $chain->tableLocation(),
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
        $sqlNormCache = [];
        foreach (\array_slice($events, 0, self::MAX_WATERFALL_EVENTS) as $ev) {
            if ($ev instanceof SqlEvent) {
                $nk = $ev->driver."\0".$ev->sql;
                $label = $sqlNormCache[$nk] ??= QueryNormalizer::normalize($ev->sql, $ev->driver);
                $kind = 'sql';
            } elseif ($ev instanceof RedisEvent) {
                $label = 'direct' === $ev->mode
                    ? ($ev->keys > 0 ? sprintf('%s (%d keys)', $ev->cmd, $ev->keys) : $ev->cmd)
                    : sprintf('%s (%d cmds, %d keys)', $ev->cmd, $ev->cmds, $ev->keys);
                $kind = 'redis';
            } else {
                $label = $ev->url;
                $kind = 'http';
            }
            $timeline[] = [
                'kind' => $kind,
                'inPdoTx' => $ev instanceof HttpEvent && $ev->inPdoTx,
                'startNs' => max(0, $ev->startNs),
                'ns' => max(0, $ev->ns),
                'label' => $label,
                'loc' => '' !== $ev->file ? basename($ev->file).($ev->line > 0 ? ':'.$ev->line : '') : Format::cleanFuncName($ev->caller),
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
                'beforeScript' => $b->displayScript(),
                'afterScript' => $a->displayScript(),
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
        $payload = json_encode([
            'meta' => [
                'script' => $profile->displayScript(),
                'php' => $profile->phpVersion,
                'wallNs' => $profile->wallNs,
                'durationNs' => $profile->durationNs(),
                'cpuNs' => $profile->cpuNs,
                'peakMem' => $profile->peakMemBytes,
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
                'gcRuns' => $profile->gcRuns,
                'gcNs' => $profile->gcNs,
                'gcCollected' => $profile->gcCollected,
                'gcFreed' => $profile->gcFreedBytes,
                'compileCount' => $profile->compileCount,
                'compileNs' => $profile->compileNs,
                'timelineTotal' => \count($events),
            ],
            'nodes' => $nodes,
            'sql' => $sqlGroups,
            'http' => $httpGroups,
            'redis' => $redisGroups,
            'httpChains' => $httpChains,
            'timeline' => $timeline,
            'diff' => $diffData,
        ], \JSON_THROW_ON_ERROR | \JSON_HEX_TAG | \JSON_HEX_AMP | \JSON_INVALID_UTF8_SUBSTITUTE);

        $nPlusOne = $profile->nPlusOneCount();
        $httpLoops = $profile->httpNPlusOneCount();
        $dropped = $profile->sqlDropped + $profile->httpDropped + $profile->redisDropped + $profile->nodesDropped;
        $template = <<<'HTML'
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{{TITLE}}</title>
<style>
  :root {
    --bg:#131315; --panel:#1a1a1d; --surface:#222226; --border:#333339;
    --fg:#e4e2dc; --fg-bright:#f5f3ed; --muted:#94928c; --subtle:#6a6864;
    --copper:#e08e4a; --teal:#60aea8; --http:#74a4ca; --plum:#ae88c8;
    --ochre:#d6aa56; --red:#de625c; --green:#74b884; --vendor:#3d3d43;
  }
  [data-theme="light"] {
    --bg:#f6f5f0; --panel:#ffffff; --surface:#efede6; --border:#dcd9cf;
    --fg:#242320; --fg-bright:#12110f; --muted:#68655e; --subtle:#939087;
    --copper:#b85c22; --teal:#247872; --http:#2b6896; --plum:#784a96;
    --ochre:#966d18; --red:#c43c36; --green:#2e7d46; --vendor:#d8d5cc;
  }
  * { box-sizing:border-box; margin:0; padding:0; }
  body {
    background:var(--bg); color:var(--fg);
    font:13px/1.5 ui-monospace, SFMono-Regular, Menlo, Monaco, Consolas, monospace;
    padding:16px 20px 32px; max-width:1440px; margin:0 auto;
  }
  header {
    display:flex; flex-wrap:wrap; align-items:baseline; justify-content:space-between;
    gap:10px 18px; padding-bottom:10px; border-bottom:1px solid var(--border);
  }
  .brand-row { display:flex; flex-wrap:wrap; align-items:baseline; gap:4px 10px; max-width:100%; }
  .brand { font-weight:700; color:var(--copper); font-size:14px; letter-spacing:0.02em; }
  .script { color:var(--fg-bright); font-weight:600; }
  .php-ver { color:var(--muted); font-size:12px; }
  .stats { display:flex; flex-wrap:wrap; gap:6px 14px; font-size:12px; color:var(--muted); }
  .stats b { color:var(--fg-bright); font-weight:600; }
  .stat-red { color:var(--red); font-weight:700; }
  .anatomy { margin:12px 0 14px; }
  .anatomy-bar { display:flex; height:8px; border-radius:2px; overflow:hidden; background:var(--surface); gap:1px; }
  .anatomy-legend { display:flex; flex-wrap:wrap; gap:8px 16px; margin-top:6px; font-size:12px; color:var(--muted); }
  .dot { display:inline-block; width:8px; height:8px; border-radius:1px; margin-right:5px; vertical-align:middle; }
  .toolbar { display:flex; flex-wrap:wrap; gap:8px; margin-bottom:10px; align-items:center; }
  button, input {
    background:var(--panel); color:var(--fg); border:1px solid var(--border);
    border-radius:4px; padding:5px 10px; font:inherit; font-size:12px;
  }
  button { cursor:pointer; }
  button:hover { border-color:var(--copper); }
  button.active { background:var(--copper); border-color:var(--copper); color:#131315; font-weight:700; }
  input { min-width:220px; }
  .spacer { flex:1; }
  .crumbs { font-size:12px; color:var(--muted); margin-bottom:8px; }
  .crumbs a { color:var(--copper); text-decoration:none; cursor:pointer; }
  .crumbs a:hover { text-decoration:underline; }
  #chart {
    background:var(--panel); border:1px solid var(--border); border-radius:4px;
    padding:10px; overflow-x:auto; min-height:220px;
  }
  #details {
    margin-top:8px; background:var(--panel); border:1px solid var(--border);
    border-radius:4px; padding:8px 12px; color:var(--muted); font-size:12px;
  }
  #details b { color:var(--fg-bright); }
  .section-title {
    margin:20px 0 8px; font-size:12px; font-weight:700; color:var(--muted);
    text-transform:uppercase; letter-spacing:0.06em;
    border-bottom:1px solid var(--border); padding-bottom:4px;
    display:flex; justify-content:space-between;
  }
  .wf-wrap {
    background:var(--panel); border:1px solid var(--border); border-radius:4px;
    padding:10px 12px; max-height:320px; overflow-y:auto;
  }
  .wf-row { display:grid; grid-template-columns:56px 140px 1fr 70px; gap:8px; align-items:center; padding:3px 0; font-size:12px; border-bottom:1px solid var(--surface); }
  .wf-row:last-child { border-bottom:none; }
  .wf-track { position:relative; height:12px; background:var(--surface); border-radius:2px; overflow:hidden; }
  .wf-bar { position:absolute; top:1px; bottom:1px; min-width:2px; border-radius:1px; }
  .wf-loc { color:var(--muted); overflow:hidden; text-overflow:ellipsis; white-space:nowrap; }
  .wf-dur { text-align:right; color:var(--fg); }
  table { width:100%; border-collapse:collapse; background:var(--panel); border:1px solid var(--border); border-radius:4px; overflow:hidden; font-size:12px; }
  th, td { text-align:left; padding:7px 10px; border-bottom:1px solid var(--border); vertical-align:top; }
  th { color:var(--muted); background:var(--surface); font-weight:600; }
  td.num, th.num { text-align:right; white-space:nowrap; }
  td.loc { color:var(--teal); white-space:nowrap; }
  td.loc-http { color:var(--http); white-space:nowrap; }
  td.stmt { word-break:break-word; color:var(--fg); }
  .flag { font-weight:700; white-space:nowrap; }
  .flag-n1 { color:var(--red); }
  .flag-slow { color:var(--ochre); }
  .flag-dup { color:var(--plum); }
  .flag-ok { color:var(--green); }
  .flag-http { color:var(--http); }
  .frame, summary { cursor:pointer; }
  .script, .crumbs, #details, .wf-label { overflow-wrap:anywhere; }
  .wf-label { padding:4px 0 8px; color:var(--muted); }
  #io-wrap { overflow-x:auto; }
  .section-title { flex-wrap:wrap; gap:4px 12px; }
  @media (max-width:680px) {
    body { padding:12px; }
    .wf-row { grid-template-columns:34px minmax(0, 1fr) minmax(60px, 1fr) 62px; gap:5px; }
    .wf-wrap { padding:6px; }
    thead { display:none; }
    tr { display:flex; flex-wrap:wrap; padding:6px; border-bottom:1px solid var(--border); }
    td { border:0; padding:2px 5px; }
    td:nth-child(4)::before { content:"avg "; color:var(--muted); }
    td.loc, td.loc-http, td.stmt { white-space:normal; overflow-wrap:anywhere; width:100%; }
    input { min-width:0; flex:1 1 140px; }
    .spacer { display:none; }
  }
  .frame { cursor:pointer; }
  .frame:hover rect { stroke:var(--copper); stroke-width:1.4; }
</style>
</head>
<body>
<header>
  <div class="brand-row">
    <span class="brand">zendtop</span>
    <span class="script">{{SCRIPT}}</span>
    <span class="php-ver">PHP {{PHP_VER}}</span>
  </div>
  <div class="stats">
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
{{DROPPED}}
  </div>
</header>

<div id="diff-wrap"></div>
<div class="anatomy" id="anatomy"></div>

<div class="toolbar">
  <button id="btn-time" class="active">Time Flamegraph</button>
  <button id="btn-mem">Memory Flamegraph</button>
  <button id="btn-vendor" class="active">Dim vendor</button>
  <button id="btn-reset">Reset Zoom</button>
  <input id="search" type="search" aria-label="Find a function" placeholder="Find a function">
  <span class="spacer"></span>
  <button id="btn-theme">Light / Dark</button>
</div>

<div class="crumbs" id="crumbs"></div>
<div id="chart"></div>
<div id="details">Hover for details. Click to zoom.</div>
<div id="waterfall-wrap"></div>
<div id="io-wrap"></div>

<script>
const DATA = {{PAYLOAD}};
const esc = s => String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
const byId = new Map();
const ROOTS = [];
for (const n of DATA.nodes) { n.children = []; byId.set(n.id, n); }
for (const n of DATA.nodes) {
  if (n.parent >= 0 && byId.has(n.parent)) byId.get(n.parent).children.push(n);
  else ROOTS.push(n);
}

let mode = 'time', dimVendor = true, zoomStack = [], query = '';
if (window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches) {
  document.documentElement.setAttribute('data-theme', 'light');
}

const fmtNs = n => {
  const a = Math.abs(n), s = n < 0 ? '-' : '';
  return a >= 1e9 ? s+(a/1e9).toFixed(2)+'s' : a >= 1e6 ? s+(a/1e6).toFixed(2)+'ms' : a >= 1e3 ? s+(a/1e3).toFixed(1)+'us' : s+a+'ns';
};
const fmtB = b => {
  const a = Math.abs(b), s = b < 0 ? '-' : '';
  return a >= 1048576 ? s+(a/1048576).toFixed(2)+' MB' : a >= 1024 ? s+(a/1024).toFixed(1)+' KB' : s+a+' B';
};
const fmtSignedB = b => b === 0 ? '0 B' : (b > 0 ? '+' : '') + fmtB(b);
const metric = n => mode === 'memory' ? Math.max(0, n.inclAlloc) : Math.max(0, n.inclNs);

function renderAnatomy() {
  const m = DATA.meta;
  const httpWall = m.httpWallNs ?? m.httpNs;
  const redisNs = m.redisNs ?? 0;
  const sub = m.sqlNs + httpWall + redisNs + m.gcNs + m.compileNs;
  const phpNs = Math.max(0, m.durationNs - sub);
  const denom = Math.max(1, phpNs + sub);
  const segs = [
    { key:'App / PHP', ns:phpNs, color:'var(--copper)' },
    { key:`SQL (${m.sql})`, ns:m.sqlNs, color:'var(--teal)' },
    { key:`HTTP (${m.http})`, ns:httpWall, color:'var(--http)' },
    { key:`Redis (${m.redis ?? 0})`, ns:redisNs, color:'var(--ochre)' },
    { key:`GC (${m.gcRuns})`, ns:m.gcNs, color:'var(--plum)' },
    { key:`Compile (${m.compileCount})`, ns:m.compileNs, color:'var(--ochre)' },
  ].filter(s => s.ns > 0);
  const bar = segs.map(s => `<div style="width:${(s.ns/denom*100).toFixed(2)}%;background:${s.color}" title="${esc(s.key)}: ${fmtNs(s.ns)}"></div>`).join('');
  const legend = segs.map(s => `<span><i class="dot" style="background:${s.color}"></i>${esc(s.key)} <b>${fmtNs(s.ns)}</b> (${(s.ns/denom*100).toFixed(1)}%)</span>`).join('');
  document.getElementById('anatomy').innerHTML = `<div class="anatomy-bar">${bar}</div><div class="anatomy-legend">${legend}</div>`;
}

function colorFor(node) {
  const name = node.name;
  if (name === '{gc}') return '#785294';
  if (name === '{compile}' || name === 'session_start' || name === 'session_write_close') return '#8e7030';
  let h = 0; for (let i = 0; i < name.length; i++) h = ((h << 5) - h + name.charCodeAt(i)) | 0;
  h = Math.abs(h);
  if (name.startsWith('curl_') || name === 'file_get_contents' || name === 'fopen') return ['#386286','#325a7e'][h%2];
  if (name.startsWith('Redis::') || name.startsWith('RedisCluster::')) return ['#8e7030','#7e642a'][h%2];
  if (name.startsWith('PDO') || name.startsWith('mysqli') || name.startsWith('SQLite3') || name.startsWith('pg_')) return ['#2a6c68','#266266','#30726c'][h%3];
  if (dimVendor && node.vendor) return document.documentElement.getAttribute('data-theme') === 'light' ? '#c8c4ba' : '#3a3a40';
  if (mode === 'memory') return ['#6c4894','#764e9e','#62448a','#7c5498'][h%4];
  if (node.internal) return ['#384e6e','#324866','#3e5272'][h%3];
  return ['#9c542e','#924a32','#a25e2c','#8a4e34','#965830'][h%5];
}

function renderCrumbs() {
  const el = document.getElementById('crumbs');
  const items = [`<a data-idx="-1">root</a>`];
  zoomStack.forEach((n, i) => items.push(`<a data-idx="${i}">${esc(n.short)}</a>`));
  el.innerHTML = items.join(' &rsaquo; ');
  el.querySelectorAll('a').forEach(a => {
    a.onclick = () => {
      const idx = Number(a.dataset.idx);
      zoomStack = idx < 0 ? [] : zoomStack.slice(0, idx + 1);
      render();
    };
  });
}

function render() {
  renderCrumbs();
  const zoomNode = zoomStack.length ? zoomStack[zoomStack.length - 1] : null;
  const roots = zoomNode ? [zoomNode] : ROOTS;
  const total = roots.reduce((s, r) => s + metric(r), 0) || 1;
  const W = Math.max(300, document.getElementById('chart').clientWidth - 22);
  const rowH = 22, gap = 2;
  const rects = [];
  let maxD = 0;
  const stack = [];
  const sortedRoots = [...roots].sort((a,b) => metric(b) - metric(a));
  let rx = 0;
  const rootJobs = [];
  for (const r of sortedRoots) {
    const rw = (metric(r) / total) * W;
    if (rw >= 1.5) rootJobs.push({node: r, depth: 0, x: rx, w: rw});
    rx += rw;
  }
  for (let i = rootJobs.length - 1; i >= 0; i--) stack.push(rootJobs[i]);
  while (stack.length > 0) {
    const item = stack.pop();
    const {node, depth, x, w} = item;
    if (w < 1.5) continue;
    if (depth > maxD) maxD = depth;
    rects.push(item);
    if (!node.children.length) continue;
    const m = metric(node);
    const children = [...node.children].sort((a,b) => metric(b) - metric(a));
    const denom = Math.max(m, children.reduce((s, c) => s + metric(c), 0)) || 1;
    let cx = x;
    const childJobs = [];
    for (const c of children) {
      const cw = (metric(c) / denom) * w;
      if (cw >= 1.5) childJobs.push({node: c, depth: depth + 1, x: cx, w: cw});
      cx += cw;
    }
    for (let i = childJobs.length - 1; i >= 0; i--) stack.push(childJobs[i]);
  }
  const H = (maxD + 1) * (rowH + gap) + 10;
  const q = query.toLowerCase();
  const isLight = document.documentElement.getAttribute('data-theme') === 'light';
  const svgParts = [`<svg width="${W}" height="${H}" xmlns="http://www.w3.org/2000/svg">`];
  rects.forEach((r, idx) => {
    const y = r.depth * (rowH + gap) + 3;
    const hit = q && r.node.name.toLowerCase().includes(q);
    const fill = hit ? '#60aea8' : colorFor(r.node);
    const isDimmedVendor = !hit && dimVendor && r.node.vendor;
    const fg = hit ? '#131315' : (isDimmedVendor ? (isLight ? '#3a3832' : '#b8b8bc') : '#f6f4ee');
    const pct = ((metric(r.node) / total) * 100).toFixed(1) + '%';
    const label = r.w > 44 ? `${r.node.short} (${pct})` : '';
    svgParts.push(`<g class="frame" data-i="${idx}"><rect x="${r.x.toFixed(1)}" y="${y}" width="${Math.max(1,r.w-1).toFixed(1)}" height="${rowH}" rx="2" fill="${fill}"/><clipPath id="c${idx}"><rect x="${r.x.toFixed(1)}" y="${y}" width="${Math.max(1,r.w-6).toFixed(1)}" height="${rowH}"/></clipPath><text x="${(r.x+5).toFixed(1)}" y="${y+15}" fill="${fg}" font-size="11" clip-path="url(#c${idx})">${esc(label)}</text></g>`);
  });
  svgParts.push('</svg>');
  const chart = document.getElementById('chart');
  chart.innerHTML = rects.length ? svgParts.join('') : (mode === 'memory' ? 'No allocations in this view.' : 'No timed calls.');
  chart.querySelectorAll('.frame').forEach(el => {
    const item = rects[Number(el.dataset.i)];
    el.addEventListener('mouseenter', () => {
      const n = item.node;
      document.getElementById('details').innerHTML =
        `<b>${esc(n.name)}</b> (${esc(n.loc)}) &middot; Incl <b>${fmtNs(n.inclNs)}</b> &middot; Self <b>${fmtNs(n.selfNs)}</b> &middot; Alloc <b>${fmtB(n.inclAlloc)}</b> &middot; Net <b>${fmtSignedB(n.selfNet)}</b> &middot; Calls <b>${n.calls}</b>`;
    });
    el.addEventListener('click', () => { if (item.node !== zoomNode) { zoomStack.push(item.node); render(); } });
  });
}

function renderWaterfall() {
  if (!DATA.timeline.length) return;
  const wall = Math.max(1, DATA.meta.wallNs);
  const rows = DATA.timeline.map(ev => {
    const left = Math.min(99.5, (ev.startNs / wall) * 100);
    const width = Math.max(0.4, Math.min(100 - left, (ev.ns / wall) * 100));
    const color = ev.kind === 'http' ? 'var(--http)' : ev.kind === 'redis' ? 'var(--ochre)' : 'var(--teal)';
    const cls = ev.kind === 'http' ? 'flag-http' : ev.kind === 'redis' ? 'flag-slow' : 'flag-ok';
    return `<details><summary class="wf-row" title="${esc(ev.label)}">`
      + `<span class="flag ${cls}">${ev.kind.toUpperCase()}</span>`
      + `<span class="wf-loc">${esc(ev.loc)}</span>`
      + `<div class="wf-track"><div class="wf-bar" style="left:${left.toFixed(2)}%;width:${width.toFixed(2)}%;background:${color}"></div></div>`
      + `<span class="wf-dur">${fmtNs(ev.ns)}</span></summary>`
      + `<div class="wf-label">+${fmtNs(ev.startNs)} · ${esc(ev.label)}</div></details>`;
  }).join('');
  const note = DATA.meta.timelineTotal > DATA.timeline.length ? `<span>First ${DATA.timeline.length} of ${DATA.meta.timelineTotal}</span>` : `<span>0ms &rarr; ${fmtNs(wall)}</span>`;
  const txHint = DATA.meta.txHttp
    ? `<div style="margin-bottom:8px;font-size:12px;color:var(--red)"><b>${DATA.meta.txHttp} HTTP ${DATA.meta.txHttp === 1 ? 'call' : 'calls'}</b> ran inside an open ${esc(DATA.meta.txLabel || 'PDO')} transaction (${fmtNs(DATA.meta.txHttpWallNs)}).</div>`
    : '';
  const seqHint = DATA.httpChains.length
    ? `<div style="margin-bottom:8px;font-size:12px;color:var(--http)">${DATA.httpChains[0].count} sequential HTTP calls (${esc(DATA.httpChains[0].loc)}): <b>${fmtNs(DATA.httpChains[0].totalNs)}</b> total (longest single call <b>${fmtNs(DATA.httpChains[0].longestNs)}</b>)</div>`
    : '';
  document.getElementById('waterfall-wrap').innerHTML = `<div class="section-title"><span>I/O Waterfall</span>${note}</div>${txHint}${seqHint}<div class="wf-wrap">${rows}</div>`;
}

function renderDiff() {
  const d = DATA.diff;
  if (!d) return;
  const deltaPct = (b, a) => b === 0 ? (a === 0 ? '0.0%' : 'new') : ((a - b) / Math.abs(b) * 100).toFixed(1) + '%';
  const rows = [
    ['Wall time', fmtNs(d.beforeWallNs), fmtNs(d.afterWallNs), deltaPct(d.beforeWallNs, d.afterWallNs)],
    ['Peak RAM', fmtB(d.beforePeakMem), fmtB(d.afterPeakMem), deltaPct(d.beforePeakMem, d.afterPeakMem)],
    ['SQL queries', `${d.beforeSql} (${fmtNs(d.beforeSqlNs)})`, `${d.afterSql} (${fmtNs(d.afterSqlNs)})`, `${d.afterSql - d.beforeSql >= 0 ? '+' : ''}${d.afterSql - d.beforeSql}`],
    ['SQL N+1', String(d.beforeN1), String(d.afterN1), `${d.afterN1 - d.beforeN1 >= 0 ? '+' : ''}${d.afterN1 - d.beforeN1}`],
  ];
  if (d.beforeHttp || d.afterHttp) {
    rows.push(['HTTP calls', `${d.beforeHttp} (${fmtNs(d.beforeHttpWallNs)})`, `${d.afterHttp} (${fmtNs(d.afterHttpWallNs)})`, `${d.afterHttp - d.beforeHttp >= 0 ? '+' : ''}${d.afterHttp - d.beforeHttp}`]);
  }
  if (d.beforeRedis || d.afterRedis) {
    rows.push(['Redis calls', `${d.beforeRedis} (${fmtNs(d.beforeRedisNs)})`, `${d.afterRedis} (${fmtNs(d.afterRedisNs)})`, `${d.afterRedis - d.beforeRedis >= 0 ? '+' : ''}${d.afterRedis - d.beforeRedis}`]);
  }
  const summaryRows = rows.map(r => `<tr><td>${esc(r[0])}</td><td class="num">${esc(r[1])}</td><td class="num">${esc(r[2])}</td><td class="num"><b>${esc(r[3])}</b></td></tr>`).join('');
  let extra = '';
  if (d.tracingNote) {
    extra += `<div style="margin:6px 0;color:var(--ochre);font-size:12px">${esc(d.tracingNote)}</div>`;
  }
  if (d.workChanges && d.workChanges.length) {
    const items = d.workChanges.slice(0, 12).map(c => `<li><code>${esc(c.label)}</code>: <b>${c.before} &rarr; ${c.after}</b></li>`).join('');
    extra += `<div class="section-title"><span>Observed Call Changes</span><span>${d.workChanges.length}</span></div><ul style="margin:0 0 12px 18px;font-size:12px">${items}</ul>`;
  }
  if (d.functions && d.functions.length) {
    const fRows = d.functions.map(f => `<tr><td>${esc(f.name)}</td><td class="num">${f.beforeCalls} &rarr; ${f.afterCalls}</td><td class="num">${fmtNs(f.beforeSelfNs)} &rarr; ${fmtNs(f.afterSelfNs)}</td><td class="num"><b>${f.selfDeltaNs >= 0 ? '+' : ''}${fmtNs(f.selfDeltaNs)}</b></td></tr>`).join('');
    extra += `<div class="section-title"><span>Top Function Deltas</span></div><table><thead><tr><th>Function</th><th class="num">Calls</th><th class="num">Self Time</th><th class="num">Delta</th></tr></thead><tbody>${fRows}</tbody></table>`;
  }
  document.getElementById('diff-wrap').innerHTML =
    `<div class="section-title"><span>Comparison: ${esc(d.beforeScript)} &rarr; ${esc(d.afterScript)}</span></div>`
    + `<table><thead><tr><th>Metric</th><th class="num">Before</th><th class="num">After</th><th class="num">Delta</th></tr></thead><tbody>${summaryRows}</tbody></table>`
    + extra;
}

function renderIoTables() {
  let html = '';
  if (DATA.sql.length) {
    const rows = DATA.sql.map(g => {
      const label = (g.severity === 'n+1' && g.identical) ? 'DUP' : g.severity.toUpperCase();
      const cls = g.severity === 'n+1' ? 'flag-n1' : g.severity === 'slow' ? 'flag-slow' : g.severity === 'dup' ? 'flag-dup' : 'flag-ok';
      const prefix = (g.driver ? `[${g.driver}${g.async ? ' async' : ''}] ` : (g.async ? '[async] ' : ''));
      const dtorHtml = g.dtorNote ? `<div style="margin-top:2px;font-size:11px;color:var(--ochre)">${esc(g.dtorNote)}</div>` : '';
      return `<tr><td class="flag ${cls}">${esc(label)}</td><td class="num">${g.count}x</td><td class="num">${fmtNs(g.totalNs)}</td><td class="num">${fmtNs(g.avgNs)}</td><td class="loc" title="${esc(g.caller)}">${esc(g.loc)}</td><td class="stmt">${esc(prefix + g.sql)}${dtorHtml}</td></tr>`;
    }).join('');
    html += `<div class="section-title"><span>SQL Queries (${DATA.sql.length} unique)</span><span>${DATA.meta.sql} total &middot; ${fmtNs(DATA.meta.sqlNs)}</span></div>`
      + `<table><thead><tr><th>Flag</th><th class="num">Count</th><th class="num">Total</th><th class="num">Avg</th><th>Location</th><th>Normalized SQL</th></tr></thead><tbody>${rows}</tbody></table>`;
  }
  if (DATA.http.length) {
    const rows = DATA.http.map(g => {
      const cls = g.inPdoTx ? 'flag-n1' : g.severity === 'n+1' ? 'flag-n1' : g.severity === 'slow' ? 'flag-slow' : 'flag-http';
      const tag = g.inPdoTx ? 'TX' : g.severity === 'n+1' ? 'LOOP' : g.severity === 'slow' ? 'SLOW' : 'OK';
      return `<tr><td class="flag ${cls}">${tag}</td><td class="num">${g.count}x</td><td class="num">${fmtNs(g.wallNs)}</td><td class="num">${fmtNs(g.avgNs)}</td><td class="loc-http" title="${esc(g.caller)}">${esc(g.loc)}</td><td class="stmt">${esc(g.url)}</td></tr>`;
    }).join('');
    html += `<div class="section-title"><span>Outgoing HTTP (${DATA.http.length} endpoints)</span><span>${DATA.meta.http} reqs &middot; ${fmtNs(DATA.meta.httpWallNs)}</span></div>`
      + `<table><thead><tr><th>Flag</th><th class="num">Count</th><th class="num">Elapsed</th><th class="num">Avg</th><th>Location</th><th>Endpoint (sanitized)</th></tr></thead><tbody>${rows}</tbody></table>`;
  }
  if (DATA.redis && DATA.redis.length) {
    const rows = DATA.redis.map(g => {
      const cls = g.severity === 'loop' || g.severity === 'fail' ? 'flag-n1' : g.severity === 'slow' ? 'flag-slow' : 'flag-ok';
      const tag = g.severity === 'loop' ? 'LOOP' : g.severity === 'fail' ? 'FAIL' : g.severity === 'slow' ? 'SLOW' : g.mode === 'pipeline' ? 'PIPE' : g.mode === 'multi' ? 'MLTI' : 'OK';
      const dtorHtml = g.dtorNote ? `<div style="margin-top:2px;font-size:11px;color:var(--ochre)">${esc(g.dtorNote)}</div>` : '';
      return `<tr><td class="flag ${cls}">${tag}</td><td class="num">${g.count}x</td><td class="num">${fmtNs(g.totalNs)}</td><td class="num">${fmtNs(g.avgNs)}</td><td class="loc" title="${esc(g.caller)}">${esc(g.loc)}</td><td class="stmt">${esc(g.label)}${dtorHtml}</td></tr>`;
    }).join('');
    html += `<div class="section-title"><span>Redis (${DATA.redis.length} groups)</span><span>${DATA.meta.redis} calls &middot; ${fmtNs(DATA.meta.redisNs)}</span></div>`
      + `<table><thead><tr><th>Flag</th><th class="num">Count</th><th class="num">Client</th><th class="num">Avg</th><th>Location</th><th>Operation (keys/values omitted)</th></tr></thead><tbody>${rows}</tbody></table>`;
  }
  document.getElementById('io-wrap').innerHTML = html;
}

document.getElementById('btn-time').onclick = () => { mode='time'; document.getElementById('btn-time').classList.add('active'); document.getElementById('btn-mem').classList.remove('active'); render(); };
document.getElementById('btn-mem').onclick = () => { mode='memory'; document.getElementById('btn-mem').classList.add('active'); document.getElementById('btn-time').classList.remove('active'); render(); };
document.getElementById('btn-vendor').onclick = e => { dimVendor = !dimVendor; e.target.classList.toggle('active', dimVendor); render(); };
document.getElementById('btn-reset').onclick = () => { zoomStack = []; render(); };
document.getElementById('search').oninput = e => { query = e.target.value; render(); };
document.getElementById('btn-theme').onclick = () => {
  const cur = document.documentElement.getAttribute('data-theme');
  document.documentElement.setAttribute('data-theme', cur === 'light' ? 'dark' : 'light');
  render();
};
window.addEventListener('resize', render);
renderDiff(); renderAnatomy(); render(); renderWaterfall(); renderIoTables();
</script>
</body>
</html>
HTML;

        return strtr($template, [
            '{{TITLE}}' => htmlspecialchars(null !== $diff ? 'zendtop diff · '.$diff->before->displayScript().' -> '.$diff->after->displayScript() : 'zendtop · '.$profile->displayScript(), \ENT_QUOTES, 'UTF-8'),
            '{{SCRIPT}}' => htmlspecialchars($profile->displayScript(), \ENT_QUOTES, 'UTF-8'),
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
            '{{DROPPED}}' => $dropped > 0 ? '<span class="stat-red">Dropped '.$dropped.' events</span>' : '',
            '{{PAYLOAD}}' => $payload,
        ]);
    }
}
