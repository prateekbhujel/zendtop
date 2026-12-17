<?php

declare(strict_types=1);

namespace ZendTop\Export;

use ZendTop\Format;
use ZendTop\Profile\Profile;

final class HtmlFlamegraphExporter
{
    public static function export(Profile $profile): string
    {
        // Emit flat nodes (constant JSON depth = 3) so arbitrarily deep recursion (300+ / 5000+)
        // never hits PHP's json_encode depth limit or PHP/JS call-stack recursion limits.
        $nodes = [];
        foreach ($profile->nodes as $n) {
            $nodes[] = [
                'id' => $n->id,
                'parent' => $n->parentId,
                'name' => $n->func->name,
                'loc' => $n->func->shortLocation(),
                'internal' => $n->func->internal,
                'calls' => $n->calls,
                'selfNs' => $n->selfNs,
                'inclNs' => $n->inclNs,
                'selfAlloc' => $n->selfAlloc,
                'inclAlloc' => $n->inclAlloc,
            ];
        }

        // Only export normalized SQL (never raw SQL literals such as emails, tokens, or passwords).
        $sqlGroups = [];
        foreach ($profile->sqlGroups() as $g) {
            $sqlGroups[] = [
                'severity' => $g->severity,
                'count' => $g->count,
                'totalNs' => $g->totalNs,
                'avgNs' => $g->avgNs(),
                'callsite' => $g->shortCallsite(),
                'sql' => $g->normalizedSql,
            ];
        }

        $payload = json_encode([
            'meta' => [
                'script' => $profile->displayScript(),
                'php' => $profile->phpVersion,
                'wallNs' => $profile->wallNs,
                'peakMem' => $profile->peakMemBytes,
                'calls' => $profile->totalCalls,
                'sql' => $profile->totalSql,
                'sqlNs' => $profile->totalSqlNs,
                'nPlusOne' => $profile->nPlusOneCount(),
            ],
            'nodes' => $nodes,
            'sql' => $sqlGroups,
        ], \JSON_THROW_ON_ERROR | \JSON_HEX_TAG | \JSON_HEX_AMP | \JSON_INVALID_UTF8_SUBSTITUTE);

        $nPlusOne = $profile->nPlusOneCount();
        $template = <<<'HTML'
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{{TITLE}}</title>
<style>
  :root { --bg:#0d1117; --panel:#161b22; --border:#30363d; --fg:#e6edf3; --muted:#8b949e; --accent:#ff9233; --red:#da3633; --teal:#2dd4bf; }
  * { box-sizing:border-box; margin:0; padding:0; }
  body { background:var(--bg); color:var(--fg); font:13px/1.45 ui-monospace, SFMono-Regular, Menlo, Monaco, monospace; padding:18px; }
  header { display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:12px; background:var(--panel); border:1px solid var(--border); border-radius:10px; padding:12px 16px; margin-bottom:14px; }
  .brand { font-weight:700; color:var(--accent); font-size:15px; }
  .kpis { display:flex; flex-wrap:wrap; gap:14px; color:var(--muted); }
  .kpis b { color:var(--fg); }
  .badge-red { background:var(--red); color:#fff; padding:2px 8px; border-radius:999px; font-weight:700; }
  .toolbar { display:flex; flex-wrap:wrap; gap:8px; margin-bottom:12px; align-items:center; }
  button, input { background:var(--panel); color:var(--fg); border:1px solid var(--border); border-radius:6px; padding:6px 10px; font:inherit; }
  button { cursor:pointer; }
  button.active { background:#2f81f7; border-color:#2f81f7; color:#fff; font-weight:700; }
  input { min-width:240px; }
  #chart { background:var(--panel); border:1px solid var(--border); border-radius:10px; padding:12px; overflow-x:auto; min-height:260px; }
  #details { margin-top:10px; background:var(--panel); border:1px solid var(--border); border-radius:8px; padding:10px 14px; color:var(--muted); }
  #details b { color:#facc15; }
  table { width:100%; border-collapse:collapse; margin-top:14px; background:var(--panel); border:1px solid var(--border); border-radius:10px; overflow:hidden; }
  th, td { text-align:left; padding:8px 10px; border-bottom:1px solid var(--border); }
  th { color:var(--teal); background:#11161d; }
  .sev-n\+1 { background:var(--red); color:#fff; padding:2px 6px; border-radius:4px; font-weight:700; }
  .sev-dup { background:#facc15; color:#111; padding:2px 6px; border-radius:4px; font-weight:700; }
  .sev-slow { background:#f59e0b; color:#111; padding:2px 6px; border-radius:4px; font-weight:700; }
  .sev-ok { background:#163026; color:#34d399; padding:2px 6px; border-radius:4px; }
  .frame { cursor:pointer; }
  .frame:hover rect { stroke:#facc15; stroke-width:1.5; }
</style>
</head>
<body>
<header>
  <div><span class="brand">⚡ zendtop</span> &nbsp; <span>{{TITLE}}</span></div>
  <div class="kpis">
    <span>Wall <b>{{WALL}}</b></span>
    <span>Peak <b>{{PEAK}}</b></span>
    <span>Calls <b>{{CALLS}}</b></span>
    <span>SQL <b>{{SQL_COUNT}}</b></span>
    {{N_PLUS_ONE_BADGE}}
  </div>
</header>
<div class="toolbar">
  <button id="btn-time" class="active">Time Flamegraph</button>
  <button id="btn-mem">Memory Flamegraph</button>
  <button id="btn-reset">Reset Zoom</button>
  <input id="search" type="search" placeholder="Filter function name...">
</div>
<div id="chart"></div>
<div id="details">Hover or click any frame to zoom.</div>
<div id="sql-wrap"></div>
<script>
const DATA = {{PAYLOAD}};
const esc = s => String(s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;').replace(/'/g,'&#39;');
const byId = new Map();
const ROOTS = [];
for (const n of DATA.nodes) {
  n.children = [];
  byId.set(n.id, n);
}
for (const n of DATA.nodes) {
  if (n.parent >= 0 && byId.has(n.parent)) {
    byId.get(n.parent).children.push(n);
  } else {
    ROOTS.push(n);
  }
}
let mode = 'time', zoomNode = null, query = '';
const fmtNs = n => n >= 1e9 ? (n/1e9).toFixed(2)+'s' : n >= 1e6 ? (n/1e6).toFixed(2)+'ms' : n >= 1e3 ? (n/1e3).toFixed(1)+'us' : n+'ns';
const fmtB = b => b >= 1048576 ? (b/1048576).toFixed(2)+' MB' : b >= 1024 ? (b/1024).toFixed(1)+' KB' : b+' B';
const metric = n => mode === 'memory' ? n.inclAlloc : n.inclNs;
function colorFor(name, internal) {
  let h = 0; for (let i = 0; i < name.length; i++) h = ((h << 5) - h + name.charCodeAt(i)) | 0;
  h = Math.abs(h);
  if (name.startsWith('PDO') || name.startsWith('mysqli') || name.includes('Repository')) return ['#149488','#0d808c','#18a296'][h%3];
  if (mode === 'memory') return ['#7c3aed','#8b5cf6','#6d28d9','#a855f7'][h%4];
  if (internal) return ['#3b82f6','#2563eb','#4f46e5'][h%3];
  return ['#d94638','#e45c2f','#ea762a','#d63e4a','#ca522a','#e68a2e'][h%6];
}
function render() {
  const roots = zoomNode ? [zoomNode] : ROOTS;
  const total = roots.reduce((s, r) => s + metric(r), 0) || 1;
  const W = Math.max(960, document.getElementById('chart').clientWidth - 26);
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
  const H = (maxD + 1) * (rowH + gap) + 12;
  const q = query.toLowerCase();
  const svgParts = [`<svg width="${W}" height="${H}" xmlns="http://www.w3.org/2000/svg">`];
  rects.forEach((r, idx) => {
    const y = r.depth * (rowH + gap) + 4;
    const hit = q && r.node.name.toLowerCase().includes(q);
    const fill = hit ? '#38bdf8' : colorFor(r.node.name, r.node.internal);
    const fg = hit ? '#0d1117' : '#ffffff';
    const pct = ((metric(r.node) / total) * 100).toFixed(1) + '%';
    const label = r.w > 48 ? `${r.node.name} (${pct})` : '';
    svgParts.push(`<g class="frame" data-i="${idx}"><rect x="${r.x.toFixed(1)}" y="${y}" width="${Math.max(1,r.w-1).toFixed(1)}" height="${rowH}" rx="3" fill="${fill}"/><clipPath id="c${idx}"><rect x="${r.x.toFixed(1)}" y="${y}" width="${Math.max(1,r.w-6).toFixed(1)}" height="${rowH}"/></clipPath><text x="${(r.x+5).toFixed(1)}" y="${y+15}" fill="${fg}" font-size="11" clip-path="url(#c${idx})">${esc(label)}</text></g>`);
  });
  svgParts.push('</svg>');
  const chart = document.getElementById('chart');
  chart.innerHTML = svgParts.join('');
  chart.querySelectorAll('.frame').forEach(el => {
    const item = rects[Number(el.dataset.i)];
    el.addEventListener('mouseenter', () => {
      const n = item.node;
      document.getElementById('details').innerHTML = `<b>${esc(n.name)}</b> (${esc(n.loc)}) &nbsp;|&nbsp; Incl: <b>${fmtNs(n.inclNs)}</b> &nbsp;|&nbsp; Self: <b>${fmtNs(n.selfNs)}</b> &nbsp;|&nbsp; Incl Mem: <b>${fmtB(n.inclAlloc)}</b> &nbsp;|&nbsp; Calls: <b>${n.calls}</b>`;
    });
    el.addEventListener('click', () => { zoomNode = item.node; render(); });
  });
}
function renderSql() {
  if (!DATA.sql.length) return;
  const rows = DATA.sql.map(g => `<tr><td><span class="sev-${esc(g.severity)}">${esc(g.severity.toUpperCase())}</span></td><td>${g.count}x</td><td>${fmtNs(g.totalNs)}</td><td>${fmtNs(g.avgNs)}</td><td>${esc(g.callsite)}</td><td>${esc(g.sql)}</td></tr>`).join('');
  document.getElementById('sql-wrap').innerHTML = `<table><thead><tr><th>Status</th><th>Count</th><th>Total</th><th>Avg</th><th>Callsite</th><th>Normalized SQL</th></tr></thead><tbody>${rows}</tbody></table>`;
}
document.getElementById('btn-time').onclick = () => { mode='time'; document.getElementById('btn-time').classList.add('active'); document.getElementById('btn-mem').classList.remove('active'); render(); };
document.getElementById('btn-mem').onclick = () => { mode='memory'; document.getElementById('btn-mem').classList.add('active'); document.getElementById('btn-time').classList.remove('active'); render(); };
document.getElementById('btn-reset').onclick = () => { zoomNode=null; render(); };
document.getElementById('search').oninput = e => { query=e.target.value; render(); };
render(); renderSql();
</script>
</body>
</html>
HTML;

        return strtr($template, [
            '{{TITLE}}' => htmlspecialchars('zendtop · '.$profile->displayScript(), \ENT_QUOTES, 'UTF-8'),
            '{{WALL}}' => htmlspecialchars(Format::ns($profile->wallNs), \ENT_QUOTES, 'UTF-8'),
            '{{PEAK}}' => htmlspecialchars(Format::bytes($profile->peakMemBytes), \ENT_QUOTES, 'UTF-8'),
            '{{CALLS}}' => htmlspecialchars(Format::count($profile->totalCalls), \ENT_QUOTES, 'UTF-8'),
            '{{SQL_COUNT}}' => (string) $profile->totalSql,
            '{{N_PLUS_ONE_BADGE}}' => $nPlusOne > 0 ? "<span class=\"badge-red\">N+1: {$nPlusOne}</span>" : '',
            '{{PAYLOAD}}' => $payload,
        ]);
    }
}
