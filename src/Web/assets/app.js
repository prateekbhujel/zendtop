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
    reportPrefs: {
      tab: 'flame',
      mode: 'time',
      dimVendor: true,
      appOnlyClasses: false,
      classSort: 'selfNs',
    },
  };

  try {
    const savedTheme = window.localStorage.getItem('zendtop-theme');
    if (savedTheme === 'light' || savedTheme === 'dark') {
      document.documentElement.setAttribute('data-theme', savedTheme);
    }
  } catch {}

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
    if (r.totalSql > 0) parts.push(`${r.totalSql}\u00a0SQL`);
    if (r.totalHttp > 0) parts.push(`${r.totalHttp}\u00a0HTTP`);
    if (r.totalRedis > 0) parts.push(`${r.totalRedis}\u00a0Redis`);
    return parts.length ? parts.join(' · ') : '0';
  }

  function issueBadge(r) {
    const badges = [];
    const loops = (r.nPlusOneCount || 0) + (r.httpLoops || 0) + (r.redisLoops || 0);
    if (loops > 0) {
      const lbl = (r.httpLoops > 0 || r.redisLoops > 0) ? `${loops} loop${loops === 1 ? '' : 's'}` : `${loops} N+1`;
      badges.push(`<span class="flag flag-n1">${lbl}</span>`);
    }
    if (r.isHttp && r.status >= 500) badges.push(`<span class="flag flag-n1">HTTP ${r.status}</span>`);
    if (r.txHttpCount > 0) badges.push(`<span class="flag flag-n1">TX(${r.txHttpCount})</span>`);
    if (r.sqlPlanIssues > 0) {
      const planCls = (r.sqlFullScans || 0) > 0 ? 'flag-n1' : 'flag-slow';
      badges.push(`<span class="flag ${planCls}">${r.sqlPlanIssues} plan${r.sqlPlanIssues === 1 ? '' : 's'}</span>`);
    }
    if (r.sqlXdupCount > 0) {
      badges.push(`<span class="flag flag-dup">${r.sqlXdupCount > 1 ? `${r.sqlXdupCount} ` : ''}XDUP</span>`);
    }
    if (badges.length) return badges.join(' ');
    if (r.isHttp && r.status >= 400) return `<span class="flag flag-slow">HTTP ${r.status}</span>`;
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
    const viewingPin = state.view === 'detail' && state.viewMode === 'pinned';
    for (const el of strips) {
      const isDetailStrip = el === pinStripDetailEl;
      const viewBtnHtml = (isDetailStrip && viewingPin)
        ? `<button type="button" class="pin-view-btn" disabled>Viewing baseline</button>`
        : `<button type="button" class="pin-view-btn">View baseline</button>`;
      el.hidden = false;
      el.innerHTML =
        `<div class="pin-info">`
        + `<span class="pin-label">Baseline</span>`
        + `<span class="pin-title">${esc(b.display)}</span>`
        + `<span class="pin-meta">${b.app ? `[${esc(b.app)}] &middot; ` : ''}${fmtNs(b.wallNs)} &middot; ${b.totalSql} SQL &middot; ${fmtB(b.peakMemBytes)}</span>`
        + `</div>`
        + `<div class="pin-actions">`
        + viewBtnHtml
        + `<button type="button" class="pin-clear-btn">Clear</button>`
        + `</div>`;
      if (highlight) {
        el.classList.remove('is-updated');
        void el.offsetWidth;
        el.classList.add('is-updated');
      }
      const viewBtn = el.querySelector('.pin-view-btn');
      if (viewBtn && !viewBtn.disabled) {
        viewBtn.addEventListener('click', () => loadPinnedDetail());
      }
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
    const viewingPin = state.viewMode === 'pinned' && Boolean(state.pinned);
    const trunc = s => s.length > 38 ? s.slice(0, 37) + '…' : s;
    reqSwitcherEl.innerHTML = state.requests.map(r => {
      const label = `${r.isHttp && r.status ? r.status + ' ' : ''}${r.duplicateSecond ? '#' + r.seq + ' ' : ''}${trunc(r.display)} (${fmtNs(r.wallNs)})`;
      const isSelected = !viewingPin && r.id === state.selectedId;
      return `<option value="${esc(r.id)}" ${isSelected ? 'selected' : ''}>${esc(label)}</option>`;
    }).join('');
    if (viewingPin) {
      const b = state.pinned.baseline;
      reqSwitcherEl.insertAdjacentHTML('afterbegin', `<option value="" selected>Baseline: ${esc(trunc(b.display))} (${fmtNs(b.wallNs)})</option>`);
    } else if (state.selectedId && !state.requests.some(r => r.id === state.selectedId)) {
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
    const maxWallNs = state.requests.reduce((max, r) => Math.max(max, r.wallNs), 1);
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
        + `<td class="num col-wall req-wall"><span class="wall-reading">`
        + `<span class="ink-meter" aria-hidden="true" style="--share:${(100 * r.wallNs / maxWallNs).toFixed(2)}%"></span>`
        + `${fmtNs(r.wallNs)}</span></td>`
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
      tab: state.reportPrefs.tab,
      mode: state.reportPrefs.mode,
      dimVendor: state.reportPrefs.dimVendor,
      appOnlyClasses: state.reportPrefs.appOnlyClasses,
      classSort: state.reportPrefs.classSort,
      onPrefsChange: prefs => {
        state.reportPrefs = Object.assign({}, state.reportPrefs, prefs);
      },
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
    btnPoll.setAttribute('aria-pressed', state.polling ? 'false' : 'true');
    ++state.pollSeq;
    state.fetching = false;
    showConnection(true);
    if (state.polling) pollRequests(true);
  });
  btnTheme.addEventListener('click', () => {
    const cur = document.documentElement.getAttribute('data-theme');
    const next = cur === 'light' ? 'dark' : 'light';
    document.documentElement.setAttribute('data-theme', next);
    try { window.localStorage.setItem('zendtop-theme', next); } catch {}
    if (state.mountedReport) state.mountedReport.rerender();
  });

  document.addEventListener('keydown', e => {
    if (e.metaKey || e.ctrlKey || e.altKey) return;
    const tag = (document.activeElement && document.activeElement.tagName) || '';
    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT') return;

    if (state.view === 'detail' && state.mountedReport) {
      if (e.key >= '1' && e.key <= '6') {
        e.preventDefault();
        state.mountedReport.selectTabByIndex(Number(e.key) - 1);
      } else if (e.key === '/') {
        e.preventDefault();
        state.mountedReport.focusSearch();
      } else if (e.key === '[' || e.key === ']') {
        if (state.requests.length > 1) {
          const curIdx = state.requests.findIndex(r => r.id === state.selectedId);
          if (curIdx >= 0) {
            const nextIdx = e.key === '['
              ? (curIdx - 1 + state.requests.length) % state.requests.length
              : (curIdx + 1) % state.requests.length;
            const nextReq = state.requests[nextIdx];
            if (nextReq) {
              e.preventDefault();
              if (state.viewMode === 'compare' && state.pinned && nextReq.id !== state.pinned.captureId) {
                loadComparison(nextReq.id);
              } else {
                selectCapture(nextReq.id);
              }
            }
          }
        }
      } else if (e.key === 'p' && state.viewMode === 'single' && state.selectedId && !btnPin.disabled) {
        e.preventDefault();
        pinCapture(state.selectedId);
      } else if (e.key === 'Escape' && !state.mountedReport.isZoomed()) {
        e.preventDefault();
        setView('list');
      }
    }
  });

  pollRequests(true);
  setInterval(() => {
    if (state.polling) pollRequests(false);
  }, 1000);
})();
