<?php

declare(strict_types=1);

namespace ZendTop\Web;

use ZendTop\Export\HtmlFlamegraphExporter;

/**
 * Renders the self-contained local browser UI shell for `zendtop serve` and `zendtop watch`.
 * Reuses HtmlFlamegraphExporter's CSS and report renderer with zero third-party assets.
 */
final class WebUiPage
{
    public static function render(string $modeTitle, string $targetLabel, ?string $appUrl = null): string
    {
        $sharedCss = HtmlFlamegraphExporter::sharedCss();
        $sharedJs = HtmlFlamegraphExporter::sharedReportJs();
        $configJson = json_encode([
            'mode' => $modeTitle,
            'target' => $targetLabel,
            'appUrl' => $appUrl,
        ], \JSON_THROW_ON_ERROR | \JSON_HEX_TAG | \JSON_HEX_AMP | \JSON_INVALID_UTF8_SUBSTITUTE);

        $title = htmlspecialchars('zendtop '.$modeTitle.' · '.$targetLabel, \ENT_QUOTES, 'UTF-8');
        $modeEsc = htmlspecialchars($modeTitle, \ENT_QUOTES, 'UTF-8');
        $targetSpanHtml = ($appUrl !== $targetLabel && '' !== $targetLabel)
            ? '<span class="target-label">'.htmlspecialchars($targetLabel, \ENT_QUOTES, 'UTF-8').'</span>'
            : '';
        $appLinkHtml = null !== $appUrl && '' !== $appUrl
            ? '<a class="app-link" href="'.htmlspecialchars($appUrl, \ENT_QUOTES, 'UTF-8').'" target="_blank" rel="noopener noreferrer">Open app &#8599;</a>'
            : '';

        $template = <<<'HTML'
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>{{TITLE}}</title>
<style>
{{SHARED_CSS}}
  .shell-bar {
    position:sticky; top:0; z-index:20;
    background:var(--panel); border-bottom:1px solid var(--border);
    padding:10px 18px; display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:8px 14px;
    min-height:52px;
  }
  .shell-left { display:flex; flex-wrap:wrap; align-items:center; gap:8px 12px; min-width:0; }
  .shell-right { display:flex; flex-wrap:wrap; align-items:center; gap:8px; }
  .live-pill {
    display:inline-flex; align-items:center; gap:5px;
    font:600 11px/1 var(--font-mono); color:var(--green);
    background:var(--green-soft); border-radius:999px; padding:4px 9px; white-space:nowrap;
  }
  .live-pill.paused { color:var(--ochre); background:var(--ochre-soft); }
  .target-label { color:var(--muted); font-size:12px; font-family:var(--font-mono); overflow-wrap:anywhere; }
  .app-link {
    color:var(--copper); font:600 12px/1.2 var(--font-sans); text-decoration:none;
    background:var(--copper-soft); border:1px solid var(--copper-border); border-radius:var(--radius-sm); padding:6px 11px;
  }
  .app-link:hover, .app-link:focus-visible { border-color:var(--copper); color:var(--fg-bright); outline:none; }
  .workspace {
    display:grid; grid-template-columns:348px minmax(0, 1fr);
    min-height:calc(100vh - 52px); max-width:1760px; margin:0 auto;
  }
  .sidebar {
    position:sticky; top:52px; height:calc(100vh - 52px);
    border-right:1px solid var(--border); background:var(--panel);
    padding:14px; display:flex; flex-direction:column; gap:12px; min-width:0;
  }
  .sidebar-head {
    display:flex; align-items:center; justify-content:space-between; gap:8px;
    font-size:11px; font-weight:700; color:var(--muted); text-transform:uppercase; letter-spacing:0.06em;
  }
  .count-pill {
    font-family:var(--font-mono); font-size:11px; font-weight:600; color:var(--fg-bright);
    background:var(--surface); border:1px solid var(--border); border-radius:999px; padding:1px 8px;
  }
  .app-filters { display:flex; flex-wrap:wrap; gap:6px; }
  .app-btn { padding:4px 9px; font-size:11px; border-radius:999px; }
  .pin-card {
    background:var(--surface); border:1px solid var(--border-strong); border-left:3px solid var(--copper);
    border-radius:var(--radius); padding:10px 12px; font-size:12px; display:flex; flex-direction:column; gap:6px;
  }
  .pin-title { color:var(--fg-bright); font-weight:600; font-family:var(--font-mono); font-size:12px; overflow-wrap:anywhere; }
  .pin-meta { color:var(--muted); font-size:11px; font-family:var(--font-mono); }
  .pin-actions { display:flex; flex-wrap:wrap; gap:6px; margin-top:2px; }
  .pin-actions button { padding:4px 9px; font-size:11px; }
  .req-list {
    list-style:none; display:flex; flex-direction:column; gap:7px;
    overflow-y:auto; flex:1 1 auto; min-height:0; padding-right:2px;
  }
  .req-item {
    width:100%; text-align:left; background:var(--bg); border:1px solid var(--border);
    border-radius:var(--radius); padding:10px 12px; display:flex; flex-direction:column; gap:6px;
    transition:border-color 120ms ease, background 120ms ease;
  }
  .req-item:hover { border-color:var(--border-strong); background:var(--surface); }
  .req-item.is-selected {
    border-color:var(--copper-border); background:var(--copper-soft);
    box-shadow:inset 3px 0 0 var(--copper);
  }
  .req-item.is-pinned { border-left:3px solid var(--ochre); }
  @keyframes zt-flash-copper {
    0% { background:rgba(224, 142, 74, 0.24); border-color:var(--copper); }
    100% { background:var(--bg); }
  }
  @keyframes zt-flash-baseline {
    0% { background:rgba(223, 178, 91, 0.22); border-color:var(--copper); }
    100% { background:var(--surface); }
  }
  .req-item.is-new { animation:zt-flash-copper 700ms ease-out 1; }
  .pin-card.is-updated { animation:zt-flash-baseline 700ms ease-out 1; }
  @media (prefers-reduced-motion: reduce) {
    .req-item.is-new, .pin-card.is-updated { animation:none !important; }
  }
  .req-row-top { display:flex; align-items:center; justify-content:space-between; gap:8px; min-width:0; }
  .req-title {
    color:var(--fg-bright); font-weight:600; font-size:12px; font-family:var(--font-mono);
    overflow:hidden; text-overflow:ellipsis; white-space:nowrap;
  }
  .req-row-bot {
    display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between;
    gap:4px 8px; font-size:11px; color:var(--muted); font-family:var(--font-mono);
  }
  .req-tags { display:flex; flex-wrap:wrap; align-items:center; gap:6px; }
  .app-tag { color:var(--teal); font-weight:600; background:var(--teal-soft); padding:1px 6px; border-radius:4px; }
  .pin-tag { color:var(--ochre); font-weight:600; background:var(--ochre-soft); padding:1px 6px; border-radius:4px; }
  .main-pane { padding:18px 24px 40px; min-width:0; }
  .detail-bar {
    display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:10px 14px;
    margin-bottom:14px; padding:12px 16px;
    background:var(--panel); border:1px solid var(--border); border-radius:var(--radius);
  }
  .detail-title { display:flex; flex-wrap:wrap; align-items:center; gap:6px 10px; min-width:0; }
  .detail-actions { display:flex; flex-wrap:wrap; gap:8px; }
  .banner {
    margin-bottom:12px; padding:10px 14px; border-radius:var(--radius); font-size:12px;
    background:var(--ochre-soft); border:1px solid rgba(223,178,91,0.3); color:var(--ochre);
  }
  .empty-state {
    background:var(--panel); border:1px solid var(--border); border-radius:var(--radius);
    padding:28px 20px; color:var(--muted); font-size:13px; text-align:left;
  }
  .empty-state h2 { font-size:14px; font-weight:600; color:var(--fg-bright); margin-bottom:6px; }
  @media (max-width:960px) {
    .workspace { grid-template-columns:1fr; }
    .sidebar { position:static; height:auto; border-right:0; border-bottom:1px solid var(--border); }
    .req-list { max-height:260px; }
    .main-pane { padding:14px 12px 32px; }
  }
  @media (max-width:680px) {
    .shell-bar { position:static; padding:8px 12px; }
    .req-title { white-space:normal; overflow-wrap:anywhere; }
  }
</style>
</head>
<body>
<header class="shell-bar">
  <div class="shell-left">
    <span class="brand">zendtop {{MODE}}</span>
    <span id="live-pill" class="live-pill">&#9679; live</span>
    {{TARGET_SPAN}}
  </div>
  <div class="shell-right">
    {{APP_LINK}}
    <button id="btn-poll" type="button" aria-pressed="true">Pause</button>
    <button id="btn-refresh" type="button">Refresh</button>
    <button id="btn-theme" type="button">Light / Dark</button>
  </div>
</header>

<div class="workspace">
  <aside class="sidebar" aria-label="Recent requests">
    <div class="sidebar-head">
      <span>Recent Requests</span>
      <span id="req-count" class="count-pill">0</span>
    </div>
    <div id="app-filters" class="app-filters" role="group" aria-label="Filter by app" hidden></div>
    <div id="pin-card" class="pin-card" hidden></div>
    <ul id="req-list" class="req-list" role="listbox" aria-label="Captured requests"></ul>
    <div id="sidebar-empty" class="empty-state">
      <h2>Waiting for requests</h2>
      <p>Send a request to your app or wait for a new <code>.ztp</code> capture.</p>
    </div>
  </aside>

  <main class="main-pane" aria-label="Request detail">
    <div id="detail-bar" class="detail-bar" hidden>
      <div class="detail-title">
        <span id="detail-label" class="script"></span>
        <span id="detail-sub" class="php-ver"></span>
      </div>
      <div class="detail-actions">
        <button id="btn-pin" type="button">Pin as baseline</button>
        <button id="btn-compare" type="button" class="primary" hidden>Compare with baseline</button>
        <button id="btn-single" type="button" hidden>View single</button>
      </div>
    </div>
    <div id="status-banner" class="banner" role="status" aria-live="polite" hidden></div>
    <div id="detail-root">
      <div class="empty-state">
        <h2>Select a request</h2>
        <p>Choose any captured request on the left to inspect its flamegraph, SQL callers, and before/after diffs.</p>
      </div>
    </div>
  </main>
</div>

<script>
const CONFIG = {{CONFIG}};
if (window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches) {
  document.documentElement.setAttribute('data-theme', 'light');
}
{{SHARED_JS}}
(function () {
  const { esc, fmtNs, fmtB } = window.ZendTopReport;

  const state = {
    requests: [],
    apps: [],
    appFilter: null,
    selectedId: null,
    pinned: null, // { pinId, captureId, baseline }
    viewMode: 'single', // 'single' | 'compare' | 'pinned'
    polling: true,
    mountedReport: null,
    loadSeq: 0,
    listSignature: '',
    knownIds: new Set(),
    hasPolledOnce: false,
    freshIds: new Set(),
  };

  const reqCountEl = document.getElementById('req-count');
  const appFiltersEl = document.getElementById('app-filters');
  const pinCardEl = document.getElementById('pin-card');
  const reqListEl = document.getElementById('req-list');
  const sidebarEmptyEl = document.getElementById('sidebar-empty');
  const detailBarEl = document.getElementById('detail-bar');
  const detailLabelEl = document.getElementById('detail-label');
  const detailSubEl = document.getElementById('detail-sub');
  const btnPin = document.getElementById('btn-pin');
  const btnCompare = document.getElementById('btn-compare');
  const btnSingle = document.getElementById('btn-single');
  const statusBannerEl = document.getElementById('status-banner');
  const detailRootEl = document.getElementById('detail-root');
  const livePillEl = document.getElementById('live-pill');
  const btnPoll = document.getElementById('btn-poll');
  const btnRefresh = document.getElementById('btn-refresh');
  const btnTheme = document.getElementById('btn-theme');

  function setBanner(msg) {
    if (!msg) {
      statusBannerEl.hidden = true;
      statusBannerEl.textContent = '';
      return;
    }
    statusBannerEl.hidden = false;
    statusBannerEl.textContent = msg;
  }

  function fmtTime(ts) {
    if (!ts) return '--:--:--';
    const d = new Date(ts * 1000);
    return [d.getHours(), d.getMinutes(), d.getSeconds()].map(v => String(v).padStart(2, '0')).join(':');
  }

  function issueBadge(r) {
    const loops = (r.nPlusOneCount || 0) + (r.httpLoops || 0) + (r.redisLoops || 0);
    if (loops > 0) {
      const lbl = (r.httpLoops > 0 || r.redisLoops > 0) ? `Loop(${loops})` : `N+1(${loops})`;
      return `<span class="flag flag-n1">${lbl}</span>`;
    }
    if (r.txHttpCount > 0) return `<span class="flag flag-n1">TX(${r.txHttpCount})</span>`;
    if (r.hasSessionFinding) return `<span class="flag flag-slow">SESS</span>`;
    if (r.gcNs >= 5000000) return `<span class="flag flag-dup">GC</span>`;
    if (r.totalHttp > 0) return `<span class="flag flag-http">HTTP(${r.totalHttp})</span>`;
    if (r.totalRedis > 0) return `<span class="flag flag-slow">RDS(${r.totalRedis})</span>`;
    return `<span class="flag flag-ok">OK</span>`;
  }

  function renderAppFilters() {
    if (!state.apps.length) {
      appFiltersEl.hidden = true;
      appFiltersEl.innerHTML = '';
      return;
    }
    appFiltersEl.hidden = false;
    const totalAll = state.apps.reduce((s, a) => s + a.count, 0);
    const items = [`<button type="button" class="app-btn ${state.appFilter === null ? 'active' : ''}" data-app="" aria-pressed="${state.appFilter === null ? 'true' : 'false'}">All (${totalAll})</button>`];
    for (const a of state.apps) {
      const act = state.appFilter === a.name;
      items.push(`<button type="button" class="app-btn ${act ? 'active' : ''}" data-app="${esc(a.name)}" aria-pressed="${act ? 'true' : 'false'}">${esc(a.name)} (${a.count})</button>`);
    }
    appFiltersEl.innerHTML = items.join('');
    appFiltersEl.querySelectorAll('.app-btn').forEach(btn => {
      btn.addEventListener('click', () => {
        const val = btn.dataset.app || null;
        state.appFilter = val;
        pollRequests(true);
      });
    });
  }

  function renderPinCard(highlight = false) {
    if (!state.pinned) {
      pinCardEl.hidden = true;
      pinCardEl.innerHTML = '';
      pinCardEl.classList.remove('is-updated');
      updateDetailButtons();
      return;
    }
    const b = state.pinned.baseline;
    pinCardEl.hidden = false;
    pinCardEl.innerHTML =
      `<div class="pin-title">Baseline: ${esc(b.display)}</div>`
      + `<div class="pin-meta">${b.app ? `[${esc(b.app)}] &middot; ` : ''}${fmtNs(b.wallNs)} &middot; ${b.totalSql} SQL &middot; ${fmtB(b.peakMemBytes)}</div>`
      + `<div class="pin-actions">`
      + `<button type="button" id="pin-compare-btn" ${state.selectedId ? '' : 'disabled'}>Compare selected</button>`
      + `<button type="button" id="pin-view-btn">View baseline</button>`
      + `<button type="button" id="pin-clear-btn">Clear</button>`
      + `</div>`;
    if (highlight) {
      pinCardEl.classList.remove('is-updated');
      void pinCardEl.offsetWidth;
      pinCardEl.classList.add('is-updated');
    }
    document.getElementById('pin-compare-btn').addEventListener('click', () => {
      if (state.selectedId) loadComparison(state.selectedId);
    });
    document.getElementById('pin-view-btn').addEventListener('click', () => loadPinnedDetail());
    document.getElementById('pin-clear-btn').addEventListener('click', () => clearPin());
    updateDetailButtons();
  }

  function updateDetailButtons() {
    const hasSelected = Boolean(state.selectedId);
    const hasPin = Boolean(state.pinned);
    btnPin.disabled = !hasSelected;
    btnCompare.hidden = !hasPin || !hasSelected || state.viewMode === 'compare';
    btnSingle.hidden = state.viewMode === 'single' || !hasSelected;
  }

  function renderRequestList() {
    const prevScrollTop = reqListEl.scrollTop;
    const prevScrollHeight = reqListEl.scrollHeight;
    const activeBtn = document.activeElement && document.activeElement.closest ? document.activeElement.closest('.req-item') : null;
    const focusedId = activeBtn ? activeBtn.dataset.id : null;

    reqCountEl.textContent = String(state.requests.length);
    sidebarEmptyEl.hidden = state.requests.length > 0;
    const pinnedCaptureId = state.pinned ? state.pinned.captureId : null;
    const html = state.requests.map((r, idx) => {
      const sel = r.id === state.selectedId;
      const isPin = r.id === pinnedCaptureId;
      const isNew = state.freshIds.has(r.id);
      const label = r.duplicateSecond ? `#${r.seq} ${r.display}` : r.display;
      const statusText = r.isHttp ? `${r.status} ` : '';
      return `<li><button type="button" class="req-item${sel ? ' is-selected' : ''}${isPin ? ' is-pinned' : ''}${isNew ? ' is-new' : ''}" role="option" aria-selected="${sel ? 'true' : 'false'}" data-id="${esc(r.id)}" data-idx="${idx}">`
        + `<div class="req-row-top">`
        + `<span class="req-title" title="${esc(label)}">${esc(statusText + label)}</span>`
        + issueBadge(r)
        + `</div>`
        + `<div class="req-row-bot">`
        + `<span class="req-tags"><span>${fmtTime(r.startedAt)}</span>${r.app ? `<span class="app-tag">${esc(r.app)}</span>` : ''}${isPin ? `<span class="pin-tag">baseline</span>` : ''}</span>`
        + `<span><b>${fmtNs(r.wallNs)}</b> &middot; ${r.totalSql} SQL</span>`
        + `</div>`
        + `</button></li>`;
    }).join('');
    reqListEl.innerHTML = html;

    if (prevScrollTop > 0) {
      const deltaH = Math.max(0, reqListEl.scrollHeight - prevScrollHeight);
      reqListEl.scrollTop = prevScrollTop + deltaH;
    } else {
      reqListEl.scrollTop = 0;
    }

    const buttons = Array.from(reqListEl.querySelectorAll('.req-item'));
    buttons.forEach((btn, idx) => {
      btn.addEventListener('click', () => selectCapture(btn.dataset.id));
      btn.addEventListener('keydown', e => {
        if (e.key === 'ArrowDown' || e.key === 'j') {
          e.preventDefault();
          const next = buttons[Math.min(buttons.length - 1, idx + 1)];
          if (next) next.focus();
        } else if (e.key === 'ArrowUp' || e.key === 'k') {
          e.preventDefault();
          const prev = buttons[Math.max(0, idx - 1)];
          if (prev) prev.focus();
        } else if (e.key === 'b') {
          e.preventDefault();
          pinCapture(btn.dataset.id);
        } else if (e.key === 'd' && state.pinned) {
          e.preventDefault();
          loadComparison(btn.dataset.id);
        }
      });
    });

    if (focusedId) {
      const restored = buttons.find(b => b.dataset.id === focusedId);
      if (restored) restored.focus({ preventScroll: true });
    }
    state.freshIds = new Set();
  }

  function mountReport(reportData) {
    if (state.mountedReport) {
      state.mountedReport.destroy();
      state.mountedReport = null;
    }
    state.mountedReport = window.ZendTopReport.mount(detailRootEl, reportData, {
      showThemeButton: false,
      showHeader: false,
    });
  }

  function updateSelectionState() {
    const pinnedCaptureId = state.pinned ? state.pinned.captureId : null;
    reqListEl.querySelectorAll('.req-item').forEach(btn => {
      const sel = btn.dataset.id === state.selectedId;
      btn.classList.toggle('is-selected', sel);
      btn.setAttribute('aria-selected', sel ? 'true' : 'false');
      btn.classList.toggle('is-pinned', btn.dataset.id === pinnedCaptureId);
    });
  }

  async function selectCapture(id) {
    state.selectedId = id;
    if (state.viewMode === 'compare' && state.pinned) {
      await loadComparison(id);
      return;
    }
    state.viewMode = 'single';
    updateSelectionState();
    updateDetailButtons();
    const token = ++state.loadSeq;
    setBanner('');
    try {
      const res = await fetch(`/api/capture/${encodeURIComponent(id)}`, { cache: 'no-store' });
      const body = await res.json();
      if (token !== state.loadSeq) return;
      if (!res.ok) {
        setBanner(body.error || 'Capture is no longer available on disk.');
        return;
      }
      const cap = body.capture;
      const phpVer = body.report && body.report.meta && body.report.meta.php ? `PHP ${body.report.meta.php}` : '';
      detailBarEl.hidden = false;
      detailLabelEl.textContent = cap.display;
      detailSubEl.textContent = [cap.app ? cap.app : '', phpVer, fmtTime(cap.startedAt), `#${cap.seq}`].filter(Boolean).join(' · ');
      mountReport(body.report);
      updateDetailButtons();
    } catch {
      if (token === state.loadSeq) setBanner('Failed to load capture details.');
    }
  }

  async function loadPinnedDetail() {
    if (!state.pinned) return;
    state.viewMode = 'pinned';
    updateDetailButtons();
    const token = ++state.loadSeq;
    setBanner('');
    try {
      const res = await fetch(`/api/pin/${encodeURIComponent(state.pinned.pinId)}`, { cache: 'no-store' });
      const body = await res.json();
      if (token !== state.loadSeq) return;
      if (!res.ok) {
        setBanner(body.error || 'Pinned baseline is unavailable.');
        return;
      }
      const cap = body.capture;
      detailBarEl.hidden = false;
      detailLabelEl.textContent = `Baseline: ${cap.display}`;
      detailSubEl.textContent = [cap.app ? `[${cap.app}]` : '', fmtTime(cap.startedAt), 'pinned snapshot'].filter(Boolean).join(' · ');
      mountReport(body.report);
      updateDetailButtons();
    } catch {
      if (token === state.loadSeq) setBanner('Failed to load pinned baseline.');
    }
  }

  async function loadComparison(targetId) {
    if (!state.pinned || !targetId) return;
    state.selectedId = targetId;
    state.viewMode = 'compare';
    updateSelectionState();
    updateDetailButtons();
    const token = ++state.loadSeq;
    setBanner('');
    try {
      const url = `/api/compare?pin=${encodeURIComponent(state.pinned.pinId)}&target=${encodeURIComponent(targetId)}`;
      const res = await fetch(url, { cache: 'no-store' });
      const body = await res.json();
      if (token !== state.loadSeq) return;
      if (!res.ok) {
        setBanner(body.error || 'Unable to compare against pinned baseline.');
        return;
      }
      detailBarEl.hidden = false;
      detailLabelEl.textContent = `${body.baseline.display} → ${body.target.display}`;
      detailSubEl.textContent = 'before / after comparison';
      mountReport(body.report);
      updateDetailButtons();
    } catch {
      if (token === state.loadSeq) setBanner('Failed to load comparison.');
    }
  }

  async function pinCapture(id) {
    if (!id) return;
    setBanner('');
    try {
      const res = await fetch('/api/pin', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-ZendTop-UI': '1' },
        body: JSON.stringify({ id }),
      });
      const body = await res.json();
      if (!res.ok) {
        setBanner(body.error || 'Unable to pin baseline.');
        return;
      }
      state.pinned = { pinId: body.pinId, captureId: id, baseline: body.baseline };
      renderPinCard(true);
      renderRequestList();
    } catch {
      setBanner('Failed to pin baseline.');
    }
  }

  async function clearPin() {
    if (!state.pinned) return;
    const oldPin = state.pinned.pinId;
    state.pinned = null;
    renderPinCard();
    renderRequestList();
    if (state.viewMode !== 'single' && state.selectedId) {
      state.viewMode = 'single';
      selectCapture(state.selectedId);
    }
    try {
      await fetch('/api/unpin', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-ZendTop-UI': '1' },
        body: JSON.stringify({ pinId: oldPin }),
      });
    } catch {
      // Best-effort cleanup
    }
  }

  async function pollRequests(forceRender = false) {
    try {
      const qs = state.appFilter ? `?app=${encodeURIComponent(state.appFilter)}` : '';
      const res = await fetch(`/api/requests${qs}`, { cache: 'no-store' });
      if (!res.ok) return;
      const data = await res.json();
      const incoming = data.requests || [];
      const fresh = new Set();
      if (state.hasPolledOnce) {
        for (const r of incoming) {
          if (!state.knownIds.has(r.id)) fresh.add(r.id);
        }
      }
      for (const r of incoming) state.knownIds.add(r.id);
      state.hasPolledOnce = true;
      state.freshIds = fresh;
      state.apps = data.apps || [];
      state.requests = incoming;

      const sig = JSON.stringify([state.appFilter, state.apps, state.requests.map(r => [r.id, r.seq, r.duplicateSecond])]);
      if (forceRender || sig !== state.listSignature) {
        state.listSignature = sig;
        renderAppFilters();
        renderRequestList();
      }

      // Auto-select the first meaningful request only when nothing is selected yet.
      if (state.selectedId === null && state.requests.length > 0) {
        const preferred = state.requests.find(r => r.uri !== '/favicon.ico') || state.requests[0];
        await selectCapture(preferred.id);
      } else if (state.selectedId !== null && state.viewMode !== 'pinned') {
        const stillPresent = state.requests.some(r => r.id === state.selectedId);
        if (!stillPresent && state.appFilter === null) {
          setBanner('Selected capture was replaced or removed on disk. Select a capture from the list or inspect the pinned baseline.');
        }
      }
    } catch {
      // Keep current view intact on transient poll hiccup.
    }
  }

  btnPin.addEventListener('click', () => { if (state.selectedId) pinCapture(state.selectedId); });
  btnCompare.addEventListener('click', () => { if (state.selectedId) loadComparison(state.selectedId); });
  btnSingle.addEventListener('click', () => {
    state.viewMode = 'single';
    if (state.selectedId) selectCapture(state.selectedId);
  });
  btnRefresh.addEventListener('click', () => pollRequests(true));
  btnPoll.addEventListener('click', () => {
    state.polling = !state.polling;
    btnPoll.textContent = state.polling ? 'Pause' : 'Resume';
    btnPoll.setAttribute('aria-pressed', state.polling ? 'true' : 'false');
    livePillEl.textContent = state.polling ? '● live' : '○ paused';
    livePillEl.classList.toggle('paused', !state.polling);
  });
  btnTheme.addEventListener('click', () => {
    const cur = document.documentElement.getAttribute('data-theme');
    document.documentElement.setAttribute('data-theme', cur === 'light' ? 'dark' : 'light');
    if (state.mountedReport) state.mountedReport.rerender();
  });

  pollRequests(true);
  setInterval(() => {
    if (state.polling) pollRequests(false);
  }, 1000);
})();
</script>
</body>
</html>
HTML;

        return strtr($template, [
            '{{TITLE}}' => $title,
            '{{MODE}}' => $modeEsc,
            '{{TARGET_SPAN}}' => $targetSpanHtml,
            '{{APP_LINK}}' => $appLinkHtml,
            '{{SHARED_CSS}}' => $sharedCss,
            '{{SHARED_JS}}' => $sharedJs,
            '{{CONFIG}}' => $configJson,
        ]);
    }
}
