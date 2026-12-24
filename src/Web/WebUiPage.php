<?php

declare(strict_types=1);

namespace ZendTop\Web;

use ZendTop\Export\HtmlFlamegraphExporter;

/**
 * Renders the self-contained local browser UI shell for `zendtop serve` and `zendtop watch`.
 * Uses a full-width Requests table + full-width Detail view (no permanent sidebar) with zero third-party assets.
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
  }
  .shell-inner {
    max-width:1440px; margin:0 auto; padding:10px clamp(16px, 2.4vw, 32px);
    display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:8px 14px;
    min-height:52px;
  }
  .shell-left { display:flex; flex:1; align-items:center; gap:8px 12px; min-width:0; }
  .shell-right { display:flex; flex-wrap:wrap; align-items:center; gap:8px; }
  .brand-btn {
    background:transparent; border:0; padding:2px 0;
    color:var(--copper); font:700 15px/1.2 var(--font-mono); letter-spacing:-0.01em;
    white-space:nowrap; display:inline-flex; align-items:center; gap:9px;
  }
  .brand-btn:hover, .brand-btn:focus-visible { color:var(--copper); opacity:0.9; }
  .brand-btn::before {
    content:""; width:19px; height:16px; flex:none;
    background:linear-gradient(currentColor 0 0) left top / 44% 25%,
               linear-gradient(currentColor 0 0) left center / 72% 25%,
               linear-gradient(currentColor 0 0) left bottom / 100% 25%;
    background-repeat:no-repeat;
  }
  .live-pill {
    display:inline-flex; align-items:center; gap:5px;
    font:600 11px/1 var(--font-mono); color:var(--green);
    background:var(--green-soft); border-radius:999px; padding:4px 9px; white-space:nowrap;
  }
  .live-pill.paused { color:var(--ochre); background:var(--ochre-soft); }
  .target-label {
    overflow:hidden; text-overflow:ellipsis; white-space:nowrap;
    color:var(--muted); font-size:12px; font-family:var(--font-mono);
  }
  .app-link {
    color:var(--copper); font:600 12px/1.2 var(--font-sans); text-decoration:none;
    background:var(--copper-soft); border:1px solid var(--copper-border); border-radius:var(--radius-sm); padding:6px 11px;
  }
  .app-link:hover, .app-link:focus-visible { border-color:var(--copper); color:var(--fg-bright); }
  .page-wrap {
    max-width:1440px; margin:0 auto; padding:22px clamp(16px, 2.4vw, 32px) 48px; min-width:0;
  }
  .list-head {
    display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:10px 16px;
    margin-bottom:14px;
  }
  .list-head-left { display:flex; align-items:center; gap:10px; }
  .list-head h1 { font-size:19px; font-weight:600; color:var(--fg-bright); letter-spacing:-0.02em; }
  .count-pill {
    font-family:var(--font-mono); font-size:11px; font-weight:600; color:var(--fg-bright);
    background:var(--surface); border:1px solid var(--border); border-radius:999px; padding:2px 8px;
  }
  .app-filters { display:flex; flex-wrap:wrap; gap:6px; }
  .app-btn { padding:5px 10px; font-size:12px; }
  .pin-strip {
    background:var(--panel); border:1px solid var(--border-strong); border-left:3px solid var(--copper);
    border-radius:var(--radius); padding:10px 14px; margin-bottom:14px;
    display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:8px 14px;
  }
  .pin-info { display:flex; flex-wrap:wrap; align-items:baseline; gap:4px 10px; min-width:0; }
  .pin-label { color:var(--copper); font:600 11px/1.2 var(--font-mono); text-transform:uppercase; letter-spacing:0.04em; }
  .pin-title { color:var(--fg-bright); font:600 13px/1.3 var(--font-mono); overflow-wrap:anywhere; }
  .pin-meta { color:var(--muted); font:12px/1.3 var(--font-mono); }
  .pin-actions { display:flex; flex-wrap:wrap; gap:6px; }
  .pin-actions button { padding:5px 10px; font-size:12px; }
  .req-table-wrap { overflow-x:auto; }
  table.req-table { width:100%; }
  table.req-table th.col-act, table.req-table td.col-act { text-align:right; white-space:nowrap; }
  table.req-table tr.req-row { cursor:pointer; transition:background 100ms ease; }
  table.req-table tr.req-row:hover { background:var(--surface); }
  table.req-table tr.req-row.is-pinned td:first-child { box-shadow:inset 3px 0 0 var(--ochre); }
  table.req-table tr.req-row.is-selected { background:var(--copper-soft); }
  table.req-table td.col-time { color:var(--muted); font-family:var(--font-mono); white-space:nowrap; font-size:12px; }
  table.req-table td.col-req { min-width:220px; }
  .req-open {
    background:transparent; border:0; padding:0; text-align:left; max-width:100%;
    color:var(--fg-bright); font:600 13px/1.35 var(--font-mono); overflow-wrap:anywhere;
    display:inline-flex; flex-wrap:wrap; align-items:baseline; gap:6px;
  }
  .req-open:hover, .req-open:focus-visible { color:var(--copper); }
  .req-status { color:var(--green); font-weight:600; }
  .req-status.warn { color:var(--ochre); }
  .req-status.error { color:var(--red); }
  .req-seq { color:var(--muted); font-weight:500; font-size:11px; }
  .app-tag { color:var(--teal); font:600 11px/1.2 var(--font-mono); background:var(--teal-soft); padding:2px 6px; border-radius:4px; }
  .pin-tag { color:var(--ochre); font:600 11px/1.2 var(--font-mono); background:var(--ochre-soft); padding:2px 6px; border-radius:4px; }
  .req-wall { color:var(--fg-bright); font-weight:600; }
  .req-io { color:var(--muted); }
  .row-actions { display:inline-flex; gap:6px; justify-content:flex-end; }
  .row-actions button { padding:4px 9px; font-size:11px; }
  .row-actions button.is-compare { border-color:var(--copper-border); color:var(--copper); background:var(--copper-soft); }
  .row-actions button.is-compare:hover { border-color:var(--copper); color:var(--fg-bright); }
  @keyframes zt-flash-copper {
    0% { background:rgba(224, 142, 74, 0.24); }
  }
  @keyframes zt-flash-baseline {
    0% { background:rgba(223, 178, 91, 0.22); border-color:var(--copper); }
    100% { background:var(--panel); }
  }
  tr.req-row.is-new { animation:zt-flash-copper 700ms ease-out 1; }
  .pin-strip.is-updated { animation:zt-flash-baseline 700ms ease-out 1; }
  @media (prefers-reduced-motion: reduce) {
    tr.req-row.is-new, .pin-strip.is-updated { animation:none !important; }
  }
  .detail-top {
    display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:10px 14px;
    margin-bottom:16px;
  }
  .detail-nav { display:flex; flex-wrap:wrap; align-items:center; gap:8px 12px; min-width:0; }
  .back-btn {
    display:inline-flex; align-items:center; gap:7px;
    background:var(--panel); border:1px solid var(--border-strong); color:var(--fg-bright);
    padding:6px 11px; font-weight:600;
  }
  .back-btn:hover { border-color:var(--copper); color:var(--copper); }
  .back-btn.has-new .count-pill { color:var(--copper); border-color:var(--copper-border); background:var(--copper-soft); }
  .req-switcher {
    max-width:340px; min-width:160px; background:var(--panel); color:var(--fg);
    border:1px solid var(--border-strong); border-radius:var(--radius-sm);
    padding:6px 10px; font:500 12px/1.2 var(--font-mono);
  }
  .detail-bar {
    display:flex; flex-wrap:wrap; align-items:center; justify-content:space-between; gap:10px 16px;
    margin-bottom:16px;
  }
  .detail-title { flex:1 1 220px; min-width:0; }
  .detail-title .script { display:block; font-size:22px; line-height:1.25; letter-spacing:-0.025em; }
  .detail-title .php-ver { display:block; margin-top:4px; }
  .detail-actions { display:flex; flex-wrap:wrap; gap:8px; }
  .detail-actions #btn-pin { border-color:var(--copper-border); color:var(--copper); background:var(--copper-soft); }
  .banner {
    margin-bottom:14px; padding:10px 14px; border-radius:var(--radius); font-size:12px;
    background:var(--ochre-soft); border:1px solid rgba(223,178,91,0.3); color:var(--ochre);
  }
  .empty-state {
    background:var(--panel); border:1px solid var(--border); border-radius:var(--radius);
    padding:28px 20px; color:var(--muted); font-size:13px;
  }
  .empty-state h2 { font-size:14px; font-weight:600; color:var(--fg-bright); margin-bottom:6px; }
  @media (max-width:960px) {
    .shell-bar { position:static; }
  }
  @media (max-width:720px) {
    .shell-inner { padding:10px 12px; }
    .shell-left, .shell-right { flex:1 0 100%; max-width:100%; }
    .shell-right { gap:6px; }
    .shell-right > * { flex:auto; text-align:center; padding:8px 7px; }
    .page-wrap { padding:14px 12px 36px; }
    table.req-table, table.req-table tbody { display:block; }
    table.req-table thead { display:none; }
    table.req-table tr.req-row {
      display:flex; flex-wrap:wrap; align-items:center; gap:4px 12px;
      padding:10px 12px; border-bottom:1px solid var(--border);
    }
    table.req-table tbody tr.req-row:last-child { border-bottom:0; }
    table.req-table tr.req-row.is-pinned { box-shadow:inset 3px 0 0 var(--ochre); }
    table.req-table tr.req-row.is-pinned td:first-child { box-shadow:none; }
    table.req-table td { border:0; padding:0; }
    table.req-table td.col-req { order:1; flex:1 1 65%; min-width:0; }
    table.req-table td.col-warn { order:2; margin-left:auto; }
    table.req-table td.col-time { order:3; }
    table.req-table td.col-wall { order:4; }
    table.req-table td.col-mem { order:5; color:var(--muted); }
    table.req-table td.col-io { order:6; }
    table.req-table td.col-act { order:7; width:100%; text-align:left; margin-top:4px; }
    .req-switcher { max-width:100%; width:100%; }
    .detail-title .script { font-size:18px; }
    .detail-actions button, .pin-actions button { padding:8px 10px; }
  }
</style>
</head>
<body>
<header class="shell-bar">
  <div class="shell-inner">
    <div class="shell-left">
      <button id="btn-brand" type="button" class="brand-btn">zendtop {{MODE}}</button>
      <span id="live-pill" class="live-pill">&#9679; live</span>
      {{TARGET_SPAN}}
    </div>
    <div class="shell-right">
      {{APP_LINK}}
      <button id="btn-poll" type="button" aria-pressed="true">Pause</button>
      <button id="btn-refresh" type="button">Refresh</button>
      <button id="btn-theme" type="button">Light / Dark</button>
    </div>
  </div>
</header>

<main class="page-wrap">
  <section id="view-list" aria-label="Recent Requests">
    <div class="list-head">
      <div class="list-head-left">
        <h1>Recent Requests</h1>
        <span id="req-count" class="count-pill">0</span>
      </div>
      <div id="app-filters" class="app-filters" role="group" aria-label="Filter by app" hidden></div>
    </div>

    <div id="pin-strip-list" class="pin-strip" hidden></div>
    <div id="list-banner" class="banner" role="status" aria-live="polite" hidden></div>

    <div id="req-table-wrap" class="req-table-wrap" hidden>
      <table class="req-table">
        <thead>
          <tr>
            <th>Time</th>
            <th>Request</th>
            <th class="num">Wall</th>
            <th class="num">Memory</th>
            <th class="num">I/O</th>
            <th>Warnings</th>
            <th class="col-act">Actions</th>
          </tr>
        </thead>
        <tbody id="req-tbody"></tbody>
      </table>
    </div>

    <div id="list-empty" class="empty-state">
      <h2>No requests yet</h2>
      <p>Open a page in your app or wait for a new <code>.ztp</code> capture.</p>
    </div>
  </section>

  <section id="view-detail" aria-label="Request detail" hidden>
    <div class="detail-top">
      <div class="detail-nav">
        <button id="btn-back" type="button" class="back-btn">&larr; Requests <span id="back-count" class="count-pill">0</span></button>
        <select id="req-switcher" class="req-switcher" aria-label="Switch request" hidden></select>
      </div>
      <div class="detail-actions">
        <button id="btn-pin" type="button">Pin as baseline</button>
        <button id="btn-compare" type="button" class="primary" hidden>Compare with baseline</button>
        <button id="btn-single" type="button" hidden>View single</button>
      </div>
    </div>

    <div id="pin-strip-detail" class="pin-strip" hidden></div>

    <div id="detail-bar" class="detail-bar" hidden>
      <div class="detail-title">
        <h1 id="detail-label" class="script"></h1>
        <span id="detail-sub" class="php-ver"></span>
      </div>
    </div>

    <div id="status-banner" class="banner" role="status" aria-live="polite" hidden></div>
    <div id="detail-root"></div>
  </section>
</main>

<script nonce="{{NONCE}}">
if (window.matchMedia && window.matchMedia('(prefers-color-scheme: light)').matches) {
  document.documentElement.setAttribute('data-theme', 'light');
}
{{SHARED_JS}}
(function () {
  const { esc, fmtNs, fmtB } = window.ZendTopReport;

  const state = {
    view: 'list', // 'list' | 'detail'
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
    unseenInDetail: false,
  };

  const viewListEl = document.getElementById('view-list');
  const viewDetailEl = document.getElementById('view-detail');
  const reqCountEl = document.getElementById('req-count');
  const backCountEl = document.getElementById('back-count');
  const btnBrand = document.getElementById('btn-brand');
  const btnBack = document.getElementById('btn-back');
  const reqSwitcherEl = document.getElementById('req-switcher');
  const appFiltersEl = document.getElementById('app-filters');
  const pinStripListEl = document.getElementById('pin-strip-list');
  const pinStripDetailEl = document.getElementById('pin-strip-detail');
  const listBannerEl = document.getElementById('list-banner');
  const reqTableWrapEl = document.getElementById('req-table-wrap');
  const reqTbodyEl = document.getElementById('req-tbody');
  const listEmptyEl = document.getElementById('list-empty');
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
    const el = state.view === 'detail' ? statusBannerEl : listBannerEl;
    const other = state.view === 'detail' ? listBannerEl : statusBannerEl;
    other.hidden = true;
    other.textContent = '';
    if (!msg) {
      el.hidden = true;
      el.textContent = '';
      return;
    }
    el.hidden = false;
    el.textContent = msg;
  }

  function fmtTime(ts) {
    if (!ts) return '--:--:--';
    const d = new Date(ts * 1000);
    return [d.getHours(), d.getMinutes(), d.getSeconds()].map(v => String(v).padStart(2, '0')).join(':');
  }

  function fmtIoSummary(r) {
    const parts = [];
    if (r.totalSql > 0) parts.push(`${r.totalSql} SQL`);
    if (r.totalHttp > 0) parts.push(`${r.totalHttp} HTTP`);
    if (r.totalRedis > 0) parts.push(`${r.totalRedis} Redis`);
    return parts.length ? parts.join(' · ') : '0';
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
    return `<span class="flag flag-ok">OK</span>`;
  }

  function setView(view) {
    state.view = view;
    viewListEl.hidden = view !== 'list';
    viewDetailEl.hidden = view !== 'detail';
    if (view === 'list') {
      state.unseenInDetail = false;
      btnBack.classList.remove('has-new');
      renderPinStrips(false);
      renderRequestTable();
      const targetBtn = reqTbodyEl.querySelector(`.req-open[data-id="${CSS.escape(state.selectedId || '')}"]`)
        || reqTbodyEl.querySelector('.req-open[tabindex="0"]');
      if (targetBtn) targetBtn.focus({ preventScroll: true });
    } else {
      renderPinStrips(false);
      renderSwitcher();
      window.scrollTo(0, 0);
    }
  }

  function renderAppFilters() {
    if (!state.apps.length) {
      appFiltersEl.hidden = true;
      appFiltersEl.innerHTML = '';
      return;
    }
    appFiltersEl.hidden = false;
    const focused = appFiltersEl.contains(document.activeElement) ? document.activeElement.dataset.app : null;
    const items = [`<button type="button" class="app-btn ${state.appFilter === null ? 'active' : ''}" data-app="" aria-pressed="${state.appFilter === null ? 'true' : 'false'}">All (${state.total})</button>`];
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
        pollRequests(true);
      });
    });
  }

  function renderPinStrips(highlight = false) {
    const strips = [pinStripListEl, pinStripDetailEl];
    if (!state.pinned) {
      for (const el of strips) {
        el.hidden = true;
        el.innerHTML = '';
        el.classList.remove('is-updated');
      }
      updateDetailButtons();
      return;
    }
    const b = state.pinned.baseline;
    const html =
      `<div class="pin-info">`
      + `<span class="pin-label">Baseline</span>`
      + `<span class="pin-title">${esc(b.display)}</span>`
      + `<span class="pin-meta">${b.app ? `[${esc(b.app)}] &middot; ` : ''}${fmtNs(b.wallNs)} &middot; ${b.totalSql} SQL &middot; ${fmtB(b.peakMemBytes)}</span>`
      + `</div>`
      + `<div class="pin-actions">`
      + `<button type="button" class="pin-view-btn">View baseline</button>`
      + `<button type="button" class="pin-clear-btn">Clear</button>`
      + `</div>`;
    for (const el of strips) {
      el.hidden = false;
      el.innerHTML = html;
      if (highlight) {
        el.classList.remove('is-updated');
        void el.offsetWidth;
        el.classList.add('is-updated');
      }
      el.querySelector('.pin-view-btn').addEventListener('click', () => loadPinnedDetail());
      el.querySelector('.pin-clear-btn').addEventListener('click', () => clearPin());
    }
    updateDetailButtons();
  }

  function renderSwitcher() {
    if (!state.requests.length) {
      reqSwitcherEl.hidden = true;
      reqSwitcherEl.innerHTML = '';
      return;
    }
    reqSwitcherEl.hidden = false;
    reqSwitcherEl.innerHTML = state.requests.map(r => {
      const label = `${r.isHttp && r.status ? r.status + ' ' : ''}${r.duplicateSecond ? '#' + r.seq + ' ' : ''}${r.display} (${fmtNs(r.wallNs)})`;
      return `<option value="${esc(r.id)}" ${r.id === state.selectedId ? 'selected' : ''}>${esc(label)}</option>`;
    }).join('');
    if (state.selectedId && !state.requests.some(r => r.id === state.selectedId)) {
      reqSwitcherEl.insertAdjacentHTML('afterbegin', `<option value="" selected>Snapshot (removed from list)</option>`);
    }
  }

  function updateDetailButtons() {
    const hasSelected = state.requests.some(r => r.id === state.selectedId);
    const hasPin = Boolean(state.pinned);
    btnPin.hidden = state.viewMode !== 'single';
    btnPin.disabled = !hasSelected || state.pinning || state.pinned?.captureId === state.selectedId;
    btnPin.textContent = state.pinned?.captureId === state.selectedId ? 'Pinned' : 'Pin as baseline';
    btnCompare.hidden = !hasPin || !hasSelected || state.viewMode === 'compare';
    btnSingle.hidden = state.viewMode === 'single' || !hasSelected;
  }

  function syncTableTabStop(preferred = null) {
    const buttons = Array.from(reqTbodyEl.querySelectorAll('.req-open'));
    if (!buttons.length) return;
    const stop = preferred && reqTbodyEl.contains(preferred)
      ? preferred
      : buttons.find(b => b.dataset.id === state.selectedId) || buttons[0];
    buttons.forEach(btn => {
      btn.tabIndex = btn === stop ? 0 : -1;
    });
  }

  function renderRequestTable() {
    const activeOpen = document.activeElement && document.activeElement.closest ? document.activeElement.closest('.req-open') : null;
    const focusedId = activeOpen ? activeOpen.dataset.id : null;
    const focusedIdx = activeOpen ? Number(activeOpen.dataset.idx) : 0;

    reqCountEl.textContent = String(state.requests.length);
    backCountEl.textContent = String(state.requests.length);
    listEmptyEl.hidden = state.requests.length > 0;
    reqTableWrapEl.hidden = state.requests.length === 0;

    const pinnedCaptureId = state.pinned ? state.pinned.captureId : null;
    reqTbodyEl.innerHTML = state.requests.map((r, idx) => {
      const sel = r.id === state.selectedId;
      const isPin = r.id === pinnedCaptureId;
      const isNew = state.freshIds.has(r.id);
      const statusClass = r.status >= 500 ? 'error' : r.status >= 400 ? 'warn' : '';
      const status = r.isHttp && r.status ? `<span class="req-status ${statusClass}">${r.status}</span>` : '';
      const seqTag = r.duplicateSecond ? `<span class="req-seq">#${r.seq}</span>` : '';
      const appTag = r.app ? `<span class="app-tag">${esc(r.app)}</span>` : '';
      const pinTag = isPin ? `<span class="pin-tag">baseline</span>` : '';
      const cmpBtn = state.pinned && !isPin
        ? `<button type="button" class="row-cmp-btn is-compare" data-id="${esc(r.id)}">Compare</button>`
        : '';
      return `<tr class="req-row${sel ? ' is-selected' : ''}${isPin ? ' is-pinned' : ''}${isNew ? ' is-new' : ''}" data-id="${esc(r.id)}">`
        + `<td class="col-time">${fmtTime(r.startedAt)}</td>`
        + `<td class="col-req"><button type="button" class="req-open" data-id="${esc(r.id)}" data-idx="${idx}">${status}${seqTag}<span>${esc(r.display)}</span>${appTag}${pinTag}</button></td>`
        + `<td class="num col-wall req-wall">${fmtNs(r.wallNs)}</td>`
        + `<td class="num col-mem">${fmtB(r.peakMemBytes)}</td>`
        + `<td class="num col-io req-io">${esc(fmtIoSummary(r))}</td>`
        + `<td class="col-warn">${issueBadge(r)}</td>`
        + `<td class="col-act"><span class="row-actions">${cmpBtn}<button type="button" class="row-pin-btn" data-id="${esc(r.id)}" ${isPin || state.pinning ? 'disabled' : ''}>${isPin ? 'Pinned' : 'Pin'}</button></span></td>`
        + `</tr>`;
    }).join('');

    const openButtons = Array.from(reqTbodyEl.querySelectorAll('.req-open'));
    const initialStop = openButtons.find(b => b.dataset.id === (focusedId || state.selectedId)) || openButtons[0];
    syncTableTabStop(initialStop);

    openButtons.forEach((btn, idx) => {
      btn.addEventListener('focus', () => syncTableTabStop(btn));
      btn.addEventListener('click', e => {
        e.stopPropagation();
        selectCapture(btn.dataset.id);
      });
      btn.addEventListener('keydown', e => {
        if (e.altKey || e.ctrlKey || e.metaKey) return;
        if (e.key === 'Home' || e.key === 'End') {
          e.preventDefault();
          openButtons[e.key === 'Home' ? 0 : openButtons.length - 1].focus();
        } else if (e.key === 'ArrowDown' || e.key === 'j') {
          e.preventDefault();
          openButtons[Math.min(openButtons.length - 1, idx + 1)]?.focus();
        } else if (e.key === 'ArrowUp' || e.key === 'k') {
          e.preventDefault();
          openButtons[Math.max(0, idx - 1)]?.focus();
        } else if (e.key === 'b') {
          e.preventDefault();
          pinCapture(btn.dataset.id);
        } else if (e.key === 'd' && state.pinned) {
          e.preventDefault();
          loadComparison(btn.dataset.id);
        }
      });
    });

    reqTbodyEl.querySelectorAll('.req-row').forEach(row => {
      row.addEventListener('click', e => {
        if (e.target.closest('button')) return;
        const sel = window.getSelection ? window.getSelection() : null;
        if (sel && String(sel).trim().length > 0) return;
        selectCapture(row.dataset.id);
      });
    });

    reqTbodyEl.querySelectorAll('.row-pin-btn').forEach(btn => {
      btn.addEventListener('click', e => {
        e.stopPropagation();
        pinCapture(btn.dataset.id);
      });
    });
    reqTbodyEl.querySelectorAll('.row-cmp-btn').forEach(btn => {
      btn.addEventListener('click', e => {
        e.stopPropagation();
        loadComparison(btn.dataset.id);
      });
    });

    if (focusedId && state.view === 'list') {
      const restored = openButtons.find(b => b.dataset.id === focusedId)
        || openButtons[Math.min(focusedIdx, openButtons.length - 1)];
      if (restored) restored.focus({ preventScroll: true });
    }
    state.freshIds = new Set();
  }

  function clearReport() {
    ++state.loadSeq;
    state.mountedReport?.destroy();
    state.mountedReport = null;
    state.viewMode = 'single';
    detailBarEl.hidden = true;
    detailRootEl.replaceChildren();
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

  async function selectCapture(id) {
    state.selectedId = id;
    state.viewMode = 'single';
    setView('detail');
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
      renderSwitcher();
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
    setView('detail');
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
          renderPinStrips();
          renderRequestTable();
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
    setView('detail');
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
      renderSwitcher();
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
      renderPinStrips(true);
      renderRequestTable();
      if (state.view === 'detail' && state.viewMode === 'compare') loadComparison(state.selectedId);
      if (state.view === 'detail' && state.viewMode === 'pinned') loadPinnedDetail();
    } catch {
      setBanner('Failed to pin baseline.');
    } finally {
      state.pinning = false;
      updateDetailButtons();
      if (state.view === 'list') renderRequestTable();
    }
  }

  function clearPin() {
    if (!state.pinned) return;
    releasePin(state.pinned.pinId);
    state.pinned = null;
    renderPinStrips();
    renderRequestTable();
    if (state.view === 'detail' && state.viewMode !== 'single') {
      state.viewMode = 'single';
      if (state.requests.some(r => r.id === state.selectedId)) selectCapture(state.selectedId);
      else setView('list');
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
      const arrived = switching ? [] : incoming.filter(r => !previous.has(r.id)).map(r => r.id);
      state.freshIds = new Set(arrived);
      if (state.view === 'detail' && arrived.length) {
        state.unseenInDetail = true;
        btnBack.classList.add('has-new');
      }
      state.hasPolledOnce = true;
      state.total = data.total;
      state.apps = data.apps || [];
      state.requests = incoming;

      const sig = JSON.stringify([state.appFilter, state.total, state.apps, incoming.map(r => [r.id, r.duplicateSecond])]);
      if (!forceRender && sig === state.listSignature) return;
      state.listSignature = sig;
      renderAppFilters();
      renderRequestTable();
      renderSwitcher();
      updateDetailButtons();

      if (state.view === 'detail' && state.viewMode !== 'pinned' && state.selectedId !== null) {
        if (!incoming.some(r => r.id === state.selectedId)) {
          setBanner('This capture is no longer in the list. The report is a snapshot.');
        }
      }
    } catch {
      if (seq === state.pollSeq) showConnection(false);
    } finally {
      if (seq === state.pollSeq) state.fetching = false;
    }
  }

  btnBrand.addEventListener('click', () => {
    if (state.view !== 'list') setView('list');
  });
  btnBack.addEventListener('click', () => setView('list'));
  reqSwitcherEl.addEventListener('change', () => {
    const id = reqSwitcherEl.value;
    if (!id) return;
    if (state.viewMode === 'compare' && state.pinned) loadComparison(id);
    else selectCapture(id);
  });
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
