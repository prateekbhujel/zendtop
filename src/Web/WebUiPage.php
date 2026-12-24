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
    public static function render(string $modeTitle, string $targetLabel, ?string $appUrl = null, string $nonce = ''): string
    {
        $sharedCss = HtmlFlamegraphExporter::sharedCss();
        $sharedJs = HtmlFlamegraphExporter::sharedReportJs();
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
<link rel="icon" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 24 24'%3E%3Crect width='24' height='24' rx='5' fill='%23141415'/%3E%3Crect x='4' y='5' width='7' height='3.5' rx='1' fill='%23eba365'/%3E%3Crect x='4' y='10.25' width='11.5' height='3.5' rx='1' fill='%23eba365'/%3E%3Crect x='4' y='15.5' width='16' height='3.5' rx='1' fill='%23eba365'/%3E%3C/svg%3E">
<title>{{TITLE}}</title>
<style>
{{SHARED_CSS}}
  .shell-bar {
    position:sticky; top:0; z-index:20;
    background:var(--panel); border-bottom:1px solid var(--border);
    padding:10px 18px; display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:8px 14px;
    min-height:52px;
  }
  .shell-left { display:flex; flex:1; align-items:center; gap:8px 12px; min-width:0; }
  .shell-right { display:flex; flex-wrap:wrap; align-items:center; gap:8px; }
  .live-pill {
    display:inline-flex; align-items:center; gap:5px;
    font:600 11px/1 var(--font-mono); color:var(--green);
    background:var(--green-soft); border-radius:999px; padding:4px 9px; white-space:nowrap;
  }
  .live-pill.paused { color:var(--ochre); background:var(--ochre-soft); }
  .target-label { overflow:hidden; text-overflow:ellipsis; white-space:nowrap; color:var(--muted); font-size:12px; font-family:var(--font-mono); overflow-wrap:anywhere; }
  .shell-left .brand { white-space:nowrap; display:flex; align-items:center; gap:9px; }
  .shell-left .brand::before {
    content:""; width:19px; height:16px;
    background:linear-gradient(currentColor 0 0) left top / 44% 25%,
               linear-gradient(currentColor 0 0) left center / 72% 25%,
               linear-gradient(currentColor 0 0) left bottom / 100% 25%;
    background-repeat:no-repeat;
  }
  .app-link {
    color:var(--copper); font:600 12px/1.2 var(--font-sans); text-decoration:none;
    background:var(--copper-soft); border:1px solid var(--copper-border); border-radius:var(--radius-sm); padding:6px 11px;
  }
  .app-link:hover, .app-link:focus-visible { border-color:var(--copper); color:var(--fg-bright); }
  .workspace {
    display:grid; grid-template-columns:clamp(288px, 24vw, 360px) minmax(0, 1fr);
    min-height:calc(100vh - 52px); max-width:1760px; margin:0 auto;
  }
  .sidebar {
    position:sticky; top:52px; height:calc(100vh - 52px);
    border-right:1px solid var(--border); background:var(--panel);
    padding:16px 12px; display:flex; flex-direction:column; gap:10px; overflow:auto; min-width:0;
  }
  .sidebar-head {
    padding:0 5px;
    display:flex; align-items:center; justify-content:space-between; gap:8px;
    font-size:11px; font-weight:700; color:var(--muted); text-transform:uppercase; letter-spacing:0.06em;
  }
  .count-pill {
    font-family:var(--font-mono); font-size:11px; font-weight:600; color:var(--fg-bright);
    background:var(--surface); border:1px solid var(--border); border-radius:999px; padding:1px 8px;
  }
  .app-filters { display:flex; flex-wrap:wrap; gap:6px; max-height:120px; overflow:auto; flex:none; }
  .app-btn { padding:5px 9px; overflow-wrap:anywhere; }
  .pin-card {
    background:var(--surface); border:1px solid var(--border-strong); border-left:3px solid var(--copper);
    border-radius:var(--radius); padding:10px 12px; font-size:12px; display:flex; flex-direction:column; gap:6px;
  }
  .pin-title { color:var(--fg-bright); font-weight:600; font-family:var(--font-mono); font-size:12px; overflow-wrap:anywhere; }
  .pin-meta { color:var(--muted); font-size:11px; font-family:var(--font-mono); }
  .pin-actions { display:flex; flex-wrap:wrap; gap:6px; margin-top:2px; }
  .pin-actions button { padding:4px 9px; font-size:11px; }
  .req-list {
    list-style:none; overflow-y:auto; flex:1 1 auto; min-height:114px;
    overflow-anchor:none; overscroll-behavior:contain;
  }
  .req-list:empty { display:none; }
  .req-list li + li { border-top:1px solid var(--border); }
  .req-item:focus-visible { outline-offset:-2px; }
  .req-item .flag { flex:none; }
  .req-item .req-duration { color:var(--fg); }
  .req-status { color:var(--green); font-weight:500; }
  .req-status.warn { color:var(--ochre); }
  .req-status.error { color:var(--red); }
  .req-row-top, .req-row-bot { width:100%; }
  .req-item.is-selected .req-title { color:var(--copper); }
  .req-tags { min-width:0; overflow-wrap:anywhere; }
  .req-item.is-selected .req-status { color:inherit; }
  .req-item {
    width:100%; text-align:left; background:transparent; border:1px solid transparent;
    border-radius:var(--radius-sm); padding:11px 10px; display:flex; flex-direction:column; gap:6px;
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
  .main-pane { padding:20px clamp(18px, 2.2vw, 36px) 44px; min-width:0; }
  .detail-bar {
    display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:10px 14px;
    margin-bottom:18px;
  }
  .detail-title { flex:1 1 180px; min-width:0; }
  .detail-title .script { display:block; font-size:21px; line-height:1.3; letter-spacing:-0.025em; }
  .detail-title .php-ver { display:block; margin-top:4px; }
  .detail-actions #btn-pin { border-color:var(--copper-border); color:var(--copper); background:var(--copper-soft); }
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
    .sidebar { position:static; height:auto; padding:12px; gap:6px; border-right:0; border-bottom:1px solid var(--border); }
    .req-list { flex:auto; min-height:0; max-height:166px; }
    .req-item { padding:8px 10px; gap:4px; }
    .shell-bar { position:static; }
    .main-pane { padding:14px 12px 32px; }
  }
  @media (max-width:680px) {
    .shell-bar { padding:10px 12px; }
    .shell-left, .shell-right { flex:1 0 100%; max-width:100%; }
    .shell-right { gap:6px; }
    .shell-right > * { flex:auto; text-align:center; padding:9px 7px; }
    .req-list { max-height:104px; }
    .detail-title .script { font-size:18px; }
    .detail-bar { gap:8px; margin-bottom:12px; }
    .pin-actions button { padding:8px; }
    .detail-actions button { padding:9px 10px; }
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
      <h2>No requests yet</h2>
    </div>
  </aside>

  <main class="main-pane" aria-label="Request detail">
    <div id="detail-bar" class="detail-bar" hidden>
      <div class="detail-title">
        <h1 id="detail-label" class="script"></h1>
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
      <div class="empty-state">Open a page in the app or select a saved request.</div>
    </div>
  </main>
</div>

<script nonce="{{NONCE}}">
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
    pollSeq: 0,
    fetching: false,
    pinning: false,
    total: 0,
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
      const lbl = (r.httpLoops > 0 || r.redisLoops > 0) ? `${loops} loop${loops === 1 ? '' : 's'}` : `${loops} N+1`;
      return `<span class="flag flag-n1">${lbl}</span>`;
    }
    if (r.txHttpCount > 0) return `<span class="flag flag-n1">TX(${r.txHttpCount})</span>`;
    if (r.hasSessionFinding) return `<span class="flag flag-slow">SESS</span>`;
    if (r.gcNs >= 5000000) return `<span class="flag flag-dup">GC</span>`;
    if (r.totalHttp > 0) return `<span class="flag flag-http">HTTP(${r.totalHttp})</span>`;
    if (r.totalRedis > 0) return `<span class="flag flag-slow">RDS(${r.totalRedis})</span>`;
    return '';
  }

  function renderAppFilters() {
    if (!state.apps.length) {
      appFiltersEl.hidden = true;
      appFiltersEl.innerHTML = '';
      return;
    }
    appFiltersEl.hidden = false;
    const focused = appFiltersEl.contains(document.activeElement) ? document.activeElement.dataset.app : null;
    const totalAll = state.total;
    const items = [`<button type="button" class="app-btn ${state.appFilter === null ? 'active' : ''}" data-app="" aria-pressed="${state.appFilter === null ? 'true' : 'false'}">All (${totalAll})</button>`];
    for (const a of state.apps) {
      const act = state.appFilter === a.name;
      items.push(`<button type="button" class="app-btn ${act ? 'active' : ''}" data-app="${esc(a.name)}" aria-pressed="${act ? 'true' : 'false'}">${esc(a.name)} (${a.count})</button>`);
    }
    appFiltersEl.innerHTML = items.join('');
    appFiltersEl.querySelectorAll('.app-btn').forEach(btn => {
      if (btn.dataset.app === focused) btn.focus({ preventScroll: true });
      btn.addEventListener('click', () => {
        const val = btn.dataset.app || null;
        if (val === state.appFilter) return;
        state.appFilter = val;
        state.hasPolledOnce = false;
        reqListEl.scrollTop = 0;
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
      + `<button type="button" id="pin-compare-btn" ${state.selectedId ? '' : 'disabled'}>Compare</button>`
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
    const hasSelected = state.requests.some(r => r.id === state.selectedId);
    const hasPin = Boolean(state.pinned);
    const compare = document.getElementById('pin-compare-btn');
    if (compare) compare.disabled = !hasSelected;
    btnPin.hidden = state.viewMode !== 'single';
    btnPin.disabled = !hasSelected || state.pinning || state.pinned?.captureId === state.selectedId;
    btnPin.textContent = state.pinned?.captureId === state.selectedId ? 'Pinned' : 'Pin as baseline';
    btnCompare.hidden = !hasPin || !hasSelected || state.viewMode === 'compare';
    btnSingle.hidden = state.viewMode === 'single' || !hasSelected;
  }

  function syncListTabStop(preferred = null) {
    const buttons = Array.from(reqListEl.querySelectorAll('.req-item'));
    if (!buttons.length) return;
    const stop = preferred && reqListEl.contains(preferred)
      ? preferred
      : buttons.find(b => b.dataset.id === state.selectedId) || buttons[0];
    buttons.forEach(btn => {
      btn.tabIndex = btn === stop ? 0 : -1;
    });
  }

  function renderRequestList() {
    const prevScrollTop = reqListEl.scrollTop;
    const top = reqListEl.getBoundingClientRect().top;
    const rows = Array.from(reqListEl.querySelectorAll('.req-item'));
    const anchor = prevScrollTop > 0 && rows.find(b => b.getBoundingClientRect().bottom > top);
    const offset = anchor ? anchor.getBoundingClientRect().top - top : 0;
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
      const statusClass = r.status >= 500 ? 'error' : r.status >= 400 ? 'warn' : '';
      const status = r.isHttp && r.status ? `<span class="req-status ${statusClass}">${r.status}</span> ` : '';
      return `<li><button type="button" class="req-item${sel ? ' is-selected' : ''}${isPin ? ' is-pinned' : ''}${isNew ? ' is-new' : ''}" role="option" aria-selected="${sel ? 'true' : 'false'}" data-id="${esc(r.id)}" data-idx="${idx}">`
        + `<div class="req-row-top">`
        + `<span class="req-title" title="${esc(label)}">${status}${esc(label)}</span>`
        + issueBadge(r)
        + `</div>`
        + `<div class="req-row-bot">`
        + `<span class="req-tags"><span>${fmtTime(r.startedAt)}</span>${r.app ? `<span class="app-tag">${esc(r.app)}</span>` : ''}${isPin ? `<span class="pin-tag">baseline</span>` : ''}</span>`
        + `<span><b class="req-duration">${fmtNs(r.wallNs)}</b> &middot; ${r.totalSql} SQL</span>`
        + `</div>`
        + `</button></li>`;
    }).join('');
    reqListEl.innerHTML = html;

    const buttons = Array.from(reqListEl.querySelectorAll('.req-item'));
    // A full list can prepend and evict at once without changing scrollHeight.
    const sameRow = anchor && buttons.find(b => b.dataset.id === anchor.dataset.id);
    if (sameRow) {
      reqListEl.scrollTop += sameRow.getBoundingClientRect().top - reqListEl.getBoundingClientRect().top - offset;
    } else {
      reqListEl.scrollTop = prevScrollTop;
    }
    const initialStop = buttons.find(b => b.dataset.id === (focusedId || state.selectedId)) || buttons[0];
    syncListTabStop(initialStop);
    buttons.forEach((btn, idx) => {
      btn.addEventListener('focus', () => syncListTabStop(btn));
      btn.addEventListener('click', () => selectCapture(btn.dataset.id));
      btn.addEventListener('keydown', e => {
        if (e.altKey || e.ctrlKey || e.metaKey) return;
        if (e.key === 'Home' || e.key === 'End') {
          e.preventDefault();
          buttons[e.key === 'Home' ? 0 : buttons.length - 1].focus();
        } else if (e.key === 'ArrowDown' || e.key === 'j') {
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
      const restored = buttons.find(b => b.dataset.id === focusedId)
        || buttons[Math.min(Number(activeBtn.dataset.idx), buttons.length - 1)];
      if (restored) restored.focus({ preventScroll: true });
    }
    state.freshIds = new Set();
  }

  function clearReport() {
    ++state.loadSeq;
    state.mountedReport?.destroy();
    state.mountedReport = null;
    state.selectedId = null;
    state.viewMode = 'single';
    detailBarEl.hidden = true;
    detailRootEl.replaceChildren();
    updateSelectionState();
    updateDetailButtons();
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
    if (!reqListEl.contains(document.activeElement)) {
      syncListTabStop();
    }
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
        clearReport();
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
      if (token === state.loadSeq) {
        clearReport();
        setBanner('Failed to load capture details.');
      }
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
        if (res.status === 404) {
          state.pinned = null;
          renderPinCard();
          renderRequestList();
        }
        clearReport();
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
      if (token === state.loadSeq) {
        clearReport();
        setBanner('Failed to load pinned baseline.');
      }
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
        clearReport();
        setBanner(body.error || 'Unable to compare against pinned baseline.');
        return;
      }
      detailBarEl.hidden = false;
      detailLabelEl.textContent = `${body.baseline.display} → ${body.target.display}`;
      detailSubEl.textContent = [body.baseline, body.target].map(r => [r.app, fmtTime(r.startedAt), `#${r.seq}`].filter(Boolean).join(' · ')).join(' → ');
      mountReport(body.report);
      updateDetailButtons();
    } catch {
      if (token === state.loadSeq) {
        clearReport();
        setBanner('Failed to load comparison.');
      }
    }
  }

  async function pinCapture(id) {
    if (!id || state.pinning || state.pinned?.captureId === id) return;
    state.pinning = true;
    updateDetailButtons();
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
      if (state.pinned) releasePin(state.pinned.pinId);
      state.pinned = { pinId: body.pinId, captureId: id, baseline: body.baseline };
      renderPinCard(true);
      renderRequestList();
      if (state.viewMode === 'compare') loadComparison(state.selectedId);
      if (state.viewMode === 'pinned') loadPinnedDetail();
    } catch {
      setBanner('Failed to pin baseline.');
    } finally {
      state.pinning = false;
      updateDetailButtons();
    }
  }

  function clearPin() {
    if (!state.pinned) return;
    releasePin(state.pinned.pinId);
    state.pinned = null;
    renderPinCard();
    renderRequestList();
    if (state.viewMode !== 'single') {
      state.viewMode = 'single';
      if (state.requests.some(r => r.id === state.selectedId)) selectCapture(state.selectedId);
      else clearReport();
    }
  }

  async function releasePin(oldPin) {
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

  function showConnection(connected) {
    livePillEl.textContent = !state.polling ? '○ paused' : connected ? '● live' : '○ offline';
    livePillEl.classList.toggle('paused', !state.polling || !connected);
  }

  async function pollRequests(forceRender = false) {
    if (state.fetching && !forceRender) return;
    const seq = ++state.pollSeq;
    state.fetching = true;
    try {
      const qs = state.appFilter ? `?app=${encodeURIComponent(state.appFilter)}` : '';
      const res = await fetch(`/api/requests${qs}`, { cache: 'no-store' });
      if (!res.ok) throw new Error();
      const data = await res.json();
      if (seq !== state.pollSeq) return;
      showConnection(true);
      const incoming = data.requests || [];
      const switching = !state.hasPolledOnce;
      const previous = new Set(state.requests.map(r => r.id));
      state.freshIds = new Set(switching ? [] : incoming.filter(r => !previous.has(r.id)).map(r => r.id));
      state.hasPolledOnce = true;
      state.total = data.total;
      state.apps = data.apps || [];
      state.requests = incoming;

      const sig = JSON.stringify([state.appFilter, state.total, state.apps, incoming.map(r => [r.id, r.duplicateSecond])]);
      if (!forceRender && sig === state.listSignature) return;
      state.listSignature = sig;
      renderAppFilters();
      renderRequestList();
      updateDetailButtons();

      if (state.viewMode === 'pinned') return;
      if (incoming.some(r => r.id === state.selectedId)) return;
      if (state.selectedId !== null && !switching) {
        setBanner('This capture is no longer in the list. The report is a snapshot.');
        return;
      }
      if (incoming.length) {
        const preferred = incoming.find(r => r.uri !== '/favicon.ico') || incoming[0];
        selectCapture(preferred.id);
      } else if (switching) {
        clearReport();
        setBanner('');
      }
    } catch {
      if (seq === state.pollSeq) showConnection(false);
    } finally {
      if (seq === state.pollSeq) state.fetching = false;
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
    ++state.pollSeq;
    state.fetching = false;
    showConnection(true);
    if (state.polling) pollRequests(true);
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
            '{{NONCE}}' => htmlspecialchars($nonce, \ENT_QUOTES, 'UTF-8'),
            '{{MODE}}' => $modeEsc,
            '{{TARGET_SPAN}}' => $targetSpanHtml,
            '{{APP_LINK}}' => $appLinkHtml,
            '{{SHARED_CSS}}' => $sharedCss,
            '{{SHARED_JS}}' => $sharedJs,
        ]);
    }
}
