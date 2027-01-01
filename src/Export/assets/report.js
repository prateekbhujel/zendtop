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
      if (dimVendor && node.vendor) return document.documentElement.getAttribute('data-theme') === 'light' ? '#ccc8c2' : '#2f303c';
      if (mode === 'memory') return ['#6c4894','#764e9e','#62448a','#7c5498'][h%4];
      if (node.internal) return ['#364c6b','#304563','#3d5272'][h%3];
      return ['#9c5633','#914d36','#a36032','#894f39','#965835'][h%5];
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
      + `<div class="zt-tab-panel zt-lines-wrap" data-tab="lines" role="tabpanel" hidden></div>`
      + `<div class="zt-tab-panel zt-waterfall-wrap" data-tab="waterfall" role="tabpanel" hidden></div>`;

    const tabButtons = Array.from(container.querySelectorAll('.nav-pill'));
    const tabPanels = Array.from(container.querySelectorAll('.zt-tab-panel'));
    const requestedTab = data.diff ? 'diff' : (opts.tab || 'flame');
    let activeTab = tabButtons.some(b => b.dataset.tab === requestedTab) ? requestedTab : (tabButtons[0] ? tabButtons[0].dataset.tab : 'flame');
    let lastWidth = 0;

    function notifyPrefs() {
      if (typeof opts.onPrefsChange === 'function') {
        opts.onPrefsChange({
          tab: activeTab === 'diff' ? (opts.tab || 'flame') : activeTab,
          mode,
          dimVendor,
          appOnlyClasses,
          classSort,
        });
      }
    }

    function setActiveTab(tabId, focusTab = false, persist = true) {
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
      if (persist) notifyPrefs();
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
    const linesEl = container.querySelector('.zt-lines-wrap');
    const wfEl = container.querySelector('.zt-waterfall-wrap');
    let classSort = opts.classSort || 'selfNs';
    let classLimit = 15;
    let appOnlyClasses = opts.appOnlyClasses === true;
    const expandedClasses = new Set();
    let searchTimer = null;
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
      const countLbl = (m.sampling && m.sampling.sampleOnly) ? 'Samples' : 'Calls';
      detailsEl.innerHTML =
        `<b>${esc(n.name)}</b> (${esc(n.loc)}) &middot; Total <b>${fmtNs(n.inclNs)}</b> &middot; Self <b>${fmtNs(n.selfNs)}</b> &middot; Alloc <b>${fmtB(n.inclAlloc)}</b> &middot; Net <b>${fmtSignedB(n.selfNet)}</b> &middot; ${countLbl} <b>${n.calls}</b>`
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
        if (focusChart) {
          const toolbar = container.querySelector('.toolbar');
          if (toolbar && toolbar.scrollIntoView) {
            requestAnimationFrame(() => toolbar.scrollIntoView({ block: 'start' }));
          }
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
        { key:'PHP', ns:phpNs, color:'var(--ink-red)' },
        { key:`SQL (${m.sql ?? 0})`, ns:sqlNs, color:'var(--teal)' },
        { key:`HTTP (${m.http ?? 0})`, ns:httpWall, color:'var(--http)' },
        { key:`Redis (${m.redis ?? 0})`, ns:redisNs, color:'var(--ember)' },
        { key:`GC (${m.gcRuns ?? 0})`, ns:gcNs, color:'var(--plum)' },
        { key:`Compile (${m.compileCount ?? 0})`, ns:compileNs, color:'var(--ochre)' },
      ].filter(s => s.ns > 0);
      const bar = segs.map(s => `<div style="width:${(s.ns/denom*100).toFixed(2)}%;background-color:${s.color}" title="${esc(s.key)}: ${fmtNs(s.ns)}"></div>`).join('');
      const legend = segs.map(s => `<span><i class="dot" style="background:${s.color}"></i>${esc(s.key)} <b>${fmtNs(s.ns)}</b><span class="share"> (${(s.ns/denom*100).toFixed(1)}%)</span></span>`).join('');
      anatomyEl.innerHTML = `<div class="anatomy-bar">${bar}</div><div class="anatomy-legend">${legend}</div>`;
    }

    function renderFindings() {
      const chips = [];
      for (const g of (data.sql || [])) {
        if (g.severity === 'ok' && !g.dtorNote) continue;
        const planBadge = g.plan && g.plan.badge ? g.plan.badge : 'PLAN';
        const tag = (g.severity === 'n+1' && g.identical) ? 'DUP' : (g.severity === 'plan' ? planBadge : g.severity.toUpperCase());
        const cls = (g.severity === 'n+1' || (g.severity === 'plan' && (planBadge === 'SUBQ' || planBadge === 'SCAN'))) ? 'flag-n1'
          : (g.severity === 'slow' || g.severity === 'plan') ? 'flag-slow'
          : 'flag-dup';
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
        if ((g.severity === 'ok' || g.severity === 'timeout') && !g.dtorNote) continue;
        const tag = g.severity === 'loop' ? 'LOOP' : g.severity === 'fail' ? 'FAIL' : g.severity === 'timeout' ? 'WAIT' : 'SLOW';
        const cls = (g.severity === 'loop' || g.severity === 'fail') ? 'flag-n1' : g.severity === 'timeout' ? 'flag-ok' : 'flag-slow';
        chips.push({ tag, cls, count: `${g.count}x`, loc: g.loc, caller: g.caller, nodeId: g.nodeId, context: `Redis ${tag} ${g.count}x` });
        if (chips.length >= 6) break;
      }
      for (const d of (data.diagnostics || [])) {
        if (d.badge !== 'XDUP') continue;
        chips.push({ tag: 'XDUP', cls: 'flag-dup', count: d.impact || '', loc: d.loc, caller: d.title, nodeId: d.nodeId, context: `SQL XDUP ${d.impact || ''}`.trim() });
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

      if (!rects.length) {
        const emptyMsg = (m.sampling && m.sampling.sampleOnly && !(m.sampling.samples > 0))
          ? `Request finished in ${fmtNs(m.wallNs || 0)}, shorter than the ${m.sampling.intervalMs}ms sample interval. Try --sample-ms=1 or capture without --sample-only for short requests.`
          : (mode === 'memory' ? 'No memory allocations recorded in this view.' : 'No call frames recorded in this capture.');
        chartEl.innerHTML = `<div style="padding:18px 12px;color:var(--muted);font-size:12px">${esc(emptyMsg)}</div>`;
        return;
      }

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
          + `<div class="wf-track"><div class="wf-bar" style="left:${left.toFixed(2)}%;width:${width.toFixed(2)}%;background-color:${color}"></div></div>`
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
      const rows = [];
      for (const [label, before, after] of [
        ['Wall time', d.beforeWallNs, d.afterWallNs],
        ['Exec time', d.beforeExecNs, d.afterExecNs],
        ['Compile time', d.beforeCompileNs, d.afterCompileNs],
      ]) {
        if (before != null && after != null) {
          rows.push([label, fmtNs(before), fmtNs(after), deltaPct(before, after), after - before]);
        }
      }
      rows.push(
        ['Peak RAM', fmtB(d.beforePeakMem), fmtB(d.afterPeakMem), deltaPct(d.beforePeakMem, d.afterPeakMem), d.afterPeakMem - d.beforePeakMem],
        ['SQL queries', `${d.beforeSql} (${fmtNs(d.beforeSqlNs)})`, `${d.afterSql} (${fmtNs(d.afterSqlNs)})`, `${d.afterSql - d.beforeSql >= 0 ? '+' : ''}${d.afterSql - d.beforeSql}`, d.afterSql - d.beforeSql],
        ['SQL N+1', String(d.beforeN1), String(d.afterN1), `${d.afterN1 - d.beforeN1 >= 0 ? '+' : ''}${d.afterN1 - d.beforeN1}`, d.afterN1 - d.beforeN1],
      );
      if ((d.beforeSqlPlanIssues || 0) > 0 || (d.afterSqlPlanIssues || 0) > 0) {
        const bp = d.beforeSqlPlanIssues || 0;
        const ap = d.afterSqlPlanIssues || 0;
        rows.push(['SQL plan issues', String(bp), String(ap), `${ap - bp >= 0 ? '+' : ''}${ap - bp}`, ap - bp]);
      }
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
          `<tr><td class="diff-metric">${esc(f.name)}</td><td class="num" data-label="calls">${f.beforeCalls}&nbsp;&rarr;&nbsp;${f.afterCalls}</td><td class="num" data-label="self">${fmtNs(f.beforeSelfNs)}&nbsp;&rarr;&nbsp;${fmtNs(f.afterSelfNs)}</td><td class="num${deltaCls(f.selfDeltaNs)}" data-label="delta"><b>${f.selfDeltaNs >= 0 ? '+' : ''}${fmtNs(f.selfDeltaNs)}</b></td></tr>`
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
      const badgeCls = (k, badge) => (k === 'n+1' || k === 'tx_http' || k === 'retention' || (k === 'sql_plan' && (badge === 'SUBQ' || badge === 'SCAN'))) ? 'flag-n1'
        : (k === 'sql_dup' || k === 'gc') ? 'flag-dup'
        : (k === 'http' || k === 'http_seq') ? 'flag-http'
        : (k === 'sql_slow' || k === 'sql_plan' || k === 'redis' || k === 'session' || k === 'compile') ? 'flag-slow'
        : 'flag-ok';
      const cards = diags.map((d, idx) => {
        const metricsHtml = Object.entries(d.metrics || {})
          .map(([k, v]) => `<span>${esc(k)}: <b>${esc(v)}</b></span>`)
          .join('');
        const sqlHtml = d.sql ? `<div class="diag-sql">${esc(d.sql)}</div>` : '';
        const planBad = d.plan && (d.plan.badge === 'SUBQ' || d.plan.badge === 'SCAN');
        const planHtml = (d.plan && d.plan.steps && d.plan.steps.length)
          ? `<div class="diag-plan"><div class="diag-plan-head${d.plan.actionable ? (planBad ? ' is-bad' : ' is-warn') : ' is-ok'}"><span>Query plan (${esc(d.plan.driver || 'sql')})</span><span>${esc(d.plan.headline || '')}</span></div><pre class="plan-tree">${esc(d.plan.steps.join('\n'))}</pre></div>`
          : '';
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
        const bCls = badgeCls(d.kind, d.badge);
        return `<article class="diag-card${bCls === 'flag-n1' ? ' is-bad' : ''}">`
          + `<div class="diag-head"><div class="diag-left"><span class="flag ${bCls}">${esc(d.badge)}</span><span class="diag-title">${esc(d.title)}</span></div><span class="diag-impact">${esc(d.impact)}</span></div>`
          + `<div class="diag-advice">${esc(d.advice)}</div>`
          + `<div class="diag-meta">${metricsHtml}</div>`
          + sqlHtml
          + planHtml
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
          const planBadge = g.plan && g.plan.badge ? g.plan.badge : 'PLAN';
          const label = (g.severity === 'n+1' && g.identical) ? 'DUP' : (g.severity === 'plan' ? planBadge : g.severity.toUpperCase());
          const cls = (g.severity === 'n+1' || (g.severity === 'plan' && (planBadge === 'SUBQ' || planBadge === 'SCAN'))) ? 'flag-n1'
            : (g.severity === 'slow' || g.severity === 'plan') ? 'flag-slow'
            : g.severity === 'dup' ? 'flag-dup'
            : 'flag-ok';
          const prefix = (g.driver ? `[${g.driver}${g.async ? ' async' : ''}] ` : (g.async ? '[async] ' : ''));
          const dtorHtml = g.dtorNote ? `<div style="margin-top:2px;font-size:11px;color:var(--ochre)">${esc(g.dtorNote)}</div>` : '';
          let planHtml = '';
          if (g.plan) {
            const pCls = g.plan.actionable
              ? ((planBadge === 'SUBQ' || planBadge === 'SCAN') ? 'is-bad' : 'is-warn')
              : ((g.plan.indexesUsed && g.plan.indexesUsed.length) ? 'is-ok' : 'is-neutral');
            const steps = (g.plan.steps && g.plan.steps.length) ? `<pre class="plan-tree">${esc(g.plan.steps.join('\n'))}</pre>` : '';
            planHtml = steps
              ? `<details class="sql-plan ${pCls}"><summary><span class="plan-dot"></span>${esc(g.plan.headline || 'plan')}</summary>${steps}</details>`
              : `<div class="sql-plan-inline ${pCls}"><span class="plan-dot"></span>${esc(g.plan.headline || 'plan')}</div>`;
          }
          const linked = g.nodeId !== null && g.nodeId !== undefined;
          const callerLine = g.caller ? `<span class="caller-hint">${esc(g.caller)}</span>` : '';
          return `<tr class="io-row" data-kind="sql" data-idx="${idx}">`
            + `<td><span class="flag ${cls}">${esc(label)}</span></td>`
            + `<td class="num">${g.count}x</td>`
            + `<td class="num">${fmtNs(g.totalNs)}</td>`
            + `<td class="num col-avg">${fmtNs(g.avgNs)}</td>`
            + `<td class="loc"><button type="button" class="caller-btn ${linked ? '' : 'unlinked'}" data-kind="sql" data-idx="${idx}" title="${esc(g.caller)}">${esc(g.loc)}</button>${callerLine}</td>`
            + `<td class="stmt">${esc(prefix + g.sql)}${planHtml}${dtorHtml}</td></tr>`;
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
          const tag = g.severity === 'loop' ? 'LOOP' : g.severity === 'fail' ? 'FAIL' : g.severity === 'timeout' ? 'WAIT' : g.severity === 'slow' ? 'SLOW' : g.mode === 'pipeline' ? 'PIPE' : g.mode === 'multi' ? 'MLTI' : 'OK';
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
        row.addEventListener('click', e => {
          if (e.target && e.target.closest && e.target.closest('.sql-plan')) return;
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
      const limit = Math.min(classLimit, sorted.length);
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

      const remaining = sorted.length - limit;
      const moreStep = Math.min(100, remaining);
      const moreBtn = remaining > 0
        ? `<div class="class-more" style="display:flex;gap:8px;flex-wrap:wrap">`
          + (remaining > moreStep ? `<button type="button" class="btn-classes-step">Show ${moreStep} more (${remaining} left)</button>` : '')
          + `<button type="button" class="btn-classes-more">Show all ${sorted.length} groups</button>`
          + `</div>`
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
          notifyPrefs();
          renderClasses();
          classesEl.querySelector('.cls-filter')?.focus({ preventScroll: true });
        });
      }
      classesEl.querySelectorAll('.cls-sort').forEach(btn => {
        btn.setAttribute('aria-pressed', btn.dataset.sort === classSort);
        btn.addEventListener('click', () => {
          classSort = btn.dataset.sort;
          notifyPrefs();
          renderClasses();
          classesEl.querySelector('.cls-sort.active').focus({ preventScroll: true });
        });
      });
      const stepBtn = classesEl.querySelector('.btn-classes-step');
      if (stepBtn) {
        stepBtn.addEventListener('click', () => {
          classLimit = Math.min(sorted.length, limit + 100);
          renderClasses();
          classesEl.querySelectorAll('summary')[limit]?.focus({ preventScroll: true });
        });
      }
      const more = classesEl.querySelector('.btn-classes-more');
      if (more) {
        more.addEventListener('click', () => {
          classLimit = sorted.length;
          renderClasses();
          classesEl.querySelectorAll('summary')[limit]?.focus({ preventScroll: true });
        });
      }
    }

    btnTime.addEventListener('click', () => {
      mode = 'time';
      btnTime.classList.add('active');
      btnMem.classList.remove('active');
      notifyPrefs();
      renderChart();
    });
    btnMem.addEventListener('click', () => {
      mode = 'memory';
      btnMem.classList.add('active');
      btnTime.classList.remove('active');
      notifyPrefs();
      renderChart();
    });
    btnVendor.addEventListener('click', () => {
      dimVendor = !dimVendor;
      btnVendor.setAttribute('aria-pressed', dimVendor);
      notifyPrefs();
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
      if (searchTimer) clearTimeout(searchTimer);
      if (!query.trim()) {
        renderChart();
        return;
      }
      searchTimer = setTimeout(() => {
        searchTimer = null;
        renderChart();
      }, nodes.length > 500 ? 80 : 0);
    });
    searchInput.addEventListener('keydown', e => {
      if (e.key === 'Enter') {
        if (searchTimer) {
          clearTimeout(searchTimer);
          searchTimer = null;
          computeMatches();
        }
        if (matches.length) {
          e.preventDefault();
          const step = e.shiftKey ? -1 : selectedNodeId === matches[matchIndex]?.id ? 1 : 0;
          jumpToMatch(matchIndex + step, false);
        }
      } else if (e.key === 'Escape' && query) {
        e.preventDefault();
        if (searchTimer) {
          clearTimeout(searchTimer);
          searchTimer = null;
        }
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

    function renderLineSamples() {
      const lines = data.lineSamples || [];
      if (!lines.length) {
        linesEl.innerHTML = '';
        return;
      }
      const totalNs = Math.max(1, lines.reduce((s, l) => s + Math.max(0, l.ns), 0));
      const sm = m.sampling || {};
      const metaLabel = sm.intervalMs
        ? `${sm.sampleOnly ? 'Sample-only' : 'Line sampling'} · ${sm.intervalMs}ms · ${sm.samples || 0} samples`
        : `${lines.length} hot lines`;
      const rows = lines.map(l => {
        const pct = ((Math.max(0, l.ns) / totalNs) * 100).toFixed(1) + '%';
        return `<tr>`
          + `<td class="num">${esc(pct)}</td>`
          + `<td class="num">${esc(fmtNs(l.ns))}</td>`
          + `<td class="num">${l.samples}</td>`
          + `<td class="loc">${esc(l.loc)}</td>`
          + `<td class="stmt">${esc(l.func)}</td>`
          + `</tr>`;
      }).join('');
      linesEl.innerHTML =
        `<div class="section-title"><span>Hot Lines (${lines.length})</span><span class="sec-meta">${esc(metaLabel)}</span></div>`
        + `<table class="io-table"><thead><tr><th class="num">Share</th><th class="num">Est. Time</th><th class="num">Samples</th><th>Location</th><th>Function</th></tr></thead><tbody>${rows}</tbody></table>`;
    }

    renderDiff();
    renderAnatomy();
    renderFindings();
    renderDiagnosticsTab();
    renderIoTables();
    renderClasses();
    renderLineSamples();
    renderWaterfall();
    setActiveTab(activeTab, false, false);

    return {
      rerender: () => renderChart(),
      destroy: () => {
        if (searchTimer) clearTimeout(searchTimer);
        window.removeEventListener('resize', onResize);
      },
      selectTabByIndex: idx => {
        const btn = tabButtons[idx];
        if (btn) setActiveTab(btn.dataset.tab, false);
      },
      focusSearch: () => {
        if (activeTab !== 'flame') setActiveTab('flame', false);
        searchInput?.focus();
        searchInput?.select();
      },
      isZoomed: () => zoomStack.length > 0,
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
    if ((m.sqlPlanIssues || 0) > 0) issueParts.push(`${m.sqlPlanIssues} SQL plan${m.sqlPlanIssues === 1 ? '' : 's'}`);
    if ((m.httpLoops || 0) > 0) issueParts.push(`${m.httpLoops} HTTP loop`);
    if ((m.redisLoops || 0) > 0) issueParts.push(`${m.redisLoops} Redis loop`);
    if ((m.txHttp || 0) > 0) issueParts.push(`${m.txHttp} HTTP in TX`);
    const duplicates = data.sql.filter(g => g.severity === 'dup' || (g.severity === 'n+1' && g.identical)).length;
    const xdup = (data.diagnostics || []).filter(d => d.badge === 'XDUP').length;
    const slow = [data.sql, data.http, data.redis].reduce((n, groups) => n + groups.filter(g => g.severity === 'slow').length, 0);
    const failed = data.redis.filter(g => g.severity === 'fail').length;
    if (duplicates) issueParts.push(`${duplicates} DUP`);
    if (xdup) issueParts.push(`${xdup} XDUP`);
    if (slow) issueParts.push(`${slow} slow`);
    if (failed) issueParts.push(`${failed} failed`);
    if (m.sessionFinding) issueParts.push(`Session ${fmtNs(m.sessionNs)}`);
    const findingVal = issueParts[0] || (m.dropped ? 'Partial' : 'None');
    const findingSub = m.dropped ? `Dropped ${m.dropped} events` : issueParts.slice(1).join(' · ');
    const findingCls = issueParts.length || m.dropped ? ' is-alert' : '';
    let workerHtml = '';
    if (m.workerMemory) {
      const wm = m.workerMemory;
      const objSign = wm.liveObjectsDelta > 0 ? '+' : '';
      const gcSign = wm.gcRootsDelta > 0 ? '+' : '';
      const alertCls = (wm.retainedBytes >= 65536 || wm.liveObjectsDelta >= 10 || (wm.grownClasses || []).some(g => g.delta >= 10)) ? ' is-alert' : '';
      const subParts = [`${objSign}${wm.liveObjectsDelta} objs`, `GC roots ${gcSign}${wm.gcRootsDelta}`];
      if (wm.truncated) subParts.push('truncated');
      workerHtml = `<div class="kpi-card${alertCls}"><span class="kpi-label">Worker heap</span><span class="kpi-val">${esc(fmtSignedB(wm.retainedBytes))}</span><span class="kpi-sub">${esc(subParts.join(' · '))}</span></div>`;
    }
    const peakSub = (m.sampling && m.sampling.sampleOnly)
      ? `${(m.sampling.samples || 0).toLocaleString("en-US")} samples (${m.sampling.intervalMs}ms)`
      : `${(m.calls || 0).toLocaleString("en-US")} calls`;
    return `<div class="kpi-grid">`
      + `<div class="kpi-card"><span class="kpi-label">Wall time</span><span class="kpi-val">${esc(fmtNs(m.wallNs || 0))}</span><span class="kpi-sub">${(m.cpuNs || 0) > 0 ? 'CPU ' + esc(fmtNs(m.cpuNs)) : 'Elapsed request'}</span></div>`
      + `<div class="kpi-card"><span class="kpi-label">Peak memory</span><span class="kpi-val">${esc(fmtB(m.peakMem || 0))}${m.peakMemNote ? esc(m.peakMemNote) : ''}</span><span class="kpi-sub">${esc(peakSub)}</span></div>`
      + `<div class="kpi-card"><span class="kpi-label">I/O</span><span class="kpi-val">${esc(ioMain)}</span><span class="kpi-sub">${ioTime > 0 ? esc(fmtNs(ioTime)) + ' total I/O' : 'No recorded I/O'}</span></div>`
      + `<div class="kpi-card${findingCls}"><span class="kpi-label">I/O warnings</span><span class="kpi-val">${esc(findingVal)}</span><span class="kpi-sub">${esc(findingSub)}</span></div>`
      + workerHtml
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
    if ((data.lineSamples || []).length > 0) pills.push({ tab: 'lines', label: 'Lines', count: data.lineSamples.length });
    if ((data.timeline || []).length > 0) pills.push({ tab: 'waterfall', label: 'Waterfall', count: data.meta.timelineTotal });
    return `<nav class="section-nav" role="tablist" aria-label="Report sections">`
      + pills.map((p, i) => `<button type="button" role="tab" class="nav-pill" data-tab="${p.tab}" aria-selected="${i === 0 ? 'true' : 'false'}" tabindex="${i === 0 ? '0' : '-1'}">${esc(p.label)}${p.count ? `<span class="nav-count">${p.count}</span>` : ''}</button>`).join('')
      + `</nav>`;
  }

  function buildHeaderHtml(m) {
    const sampleBadge = m.sampling && m.sampling.intervalMs
      ? `<span class="php-ver">${esc((m.sampling.sampleOnly ? 'sample-only ' : 'sampled ') + m.sampling.intervalMs + 'ms')}</span>`
      : '';
    return `<header class="zt-header"><div class="brand-row"><span class="script">${esc(m.script || '')}</span>`
      + (m.app ? `<span class="php-ver">${esc(m.app)}</span>` : '')
      + sampleBadge
      + `<span class="php-ver">PHP ${esc(m.php || '')}</span></div></header>`;
  }

  return { esc, fmtNs, fmtB, fmtSignedB, mount };
})();
