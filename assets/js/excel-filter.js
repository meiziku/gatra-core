/**
 * Reusable Excel-Style Table AutoFilter, Sort & Client-Side Pagination
 * Koperasi Simpan Pinjam Gatra Teknika
 */
(function () {
  let sharedPopover = null;
  let activeInstance = null;

  const ICON_CARET = '<svg class="excel-th-icon" width="11" height="11" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg>';
  const ICON_SORT_ASC = '<svg class="excel-th-icon" width="12" height="12" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M8 13V3m0 0L4.5 6.5M8 3l3.5 3.5"/></svg>';
  const ICON_SORT_DESC = '<svg class="excel-th-icon" width="12" height="12" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M8 3v10m0 0l-3.5-3.5M8 13l3.5-3.5"/></svg>';
  const ICON_FUNNEL = '<svg class="excel-th-icon" width="12" height="12" viewBox="0 0 16 16" fill="currentColor"><path d="M1.5 2.5A.5.5 0 012 2h12a.5.5 0 01.39.812L9.5 8.925V13.5a.5.5 0 01-.724.447l-2-1A.5.5 0 016.5 12.5V8.925L1.61 2.812A.5.5 0 011.5 2.5z"/></svg>';

  function ensurePopover() {
    if (sharedPopover) return sharedPopover;
    const el = document.createElement('div');
    el.id = 'sharedExcelFilterPopover';
    el.className = 'excel-filter-popover no-print';
    el.setAttribute('role', 'dialog');
    el.setAttribute('aria-label', 'Sort dan Filter Kolom');
    el.innerHTML = `
      <div class="excel-pop-section">
        <button type="button" class="excel-pop-action" data-ex-act="sort-asc">
          <span class="excel-sort-badge" data-ex-el="badge-asc">A↓Z</span>
          <span data-ex-el="lbl-asc">Urutkan A ke Z</span>
        </button>
        <button type="button" class="excel-pop-action" data-ex-act="sort-desc">
          <span class="excel-sort-badge" data-ex-el="badge-desc">Z↓A</span>
          <span data-ex-el="lbl-desc">Urutkan Z ke A</span>
        </button>
      </div>
      <div class="excel-pop-section">
        <button type="button" class="excel-pop-action" data-ex-act="clear-col" disabled>
          <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="flex-shrink:0; color:#dc2626;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 13l5 5m0-5l-5 5"/></svg>
          <span data-ex-el="lbl-clear">Hapus Filter</span>
        </button>
      </div>
      <div class="excel-pop-body">
        <div class="excel-search-box">
          <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
          <input type="text" data-ex-el="search" placeholder="Cari..." autocomplete="off">
        </div>
        <div class="excel-value-box">
          <label class="excel-chk-row excel-chk-all">
            <input type="checkbox" data-ex-el="select-all" checked>
            <span class="excel-chk-label" data-ex-el="lbl-select-all">(Pilih Semua)</span>
          </label>
          <div data-ex-el="list"></div>
        </div>
        <div data-ex-el="no-match" style="display:none; padding: 10px 4px 2px; text-align:center; font-size:0.78rem; color:#94a3b8;">
          Tidak ada item yang cocok.
        </div>
      </div>
      <div class="excel-pop-footer">
        <button type="button" class="btn btn-secondary btn-sm" data-ex-act="cancel" style="padding: 5px 14px; font-size: 0.8rem;">Batal</button>
        <button type="button" class="btn btn-primary btn-sm" data-ex-act="apply" style="padding: 5px 18px; font-size: 0.8rem;">OK</button>
      </div>
    `;
    document.body.appendChild(el);
    sharedPopover = el;

    el.querySelector('[data-ex-act="sort-asc"]').addEventListener('click', () => {
      if (activeInstance) activeInstance._onSort('asc');
    });
    el.querySelector('[data-ex-act="sort-desc"]').addEventListener('click', () => {
      if (activeInstance) activeInstance._onSort('desc');
    });
    el.querySelector('[data-ex-act="clear-col"]').addEventListener('click', () => {
      if (activeInstance) activeInstance._onClearCol();
    });
    el.querySelector('[data-ex-act="apply"]').addEventListener('click', () => {
      if (activeInstance) activeInstance._onApply();
    });
    el.querySelector('[data-ex-act="cancel"]').addEventListener('click', () => {
      if (activeInstance) activeInstance._close();
    });
    el.querySelector('[data-ex-el="search"]').addEventListener('input', function () {
      const val = this.value;
      clearTimeout(el._popSearchTimer);
      el._popSearchTimer = setTimeout(() => {
        if (activeInstance) activeInstance._onSearchInput(val);
      }, 75);
    });
    el.querySelector('[data-ex-el="search"]').addEventListener('keydown', function (e) {
      if (!activeInstance) return;
      if (e.key === 'Enter') {
        e.preventDefault();
        const btn = el.querySelector('[data-ex-act="apply"]');
        if (!btn.disabled) btn.click();
      } else if (e.key === 'Escape') {
        e.preventDefault();
        activeInstance._close();
      }
    });
    el.querySelector('[data-ex-el="select-all"]').addEventListener('change', function () {
      if (activeInstance) activeInstance._onSelectAll(this.checked);
    });

    document.addEventListener('click', function (e) {
      if (!sharedPopover || !sharedPopover.classList.contains('open') || !activeInstance) return;
      if (!sharedPopover.contains(e.target) && (!activeInstance._openTh || !activeInstance._openTh.contains(e.target))) {
        activeInstance._close();
      }
    });
    window.addEventListener('resize', function () {
      if (sharedPopover && sharedPopover.classList.contains('open') && activeInstance && activeInstance._openTh) {
        activeInstance._position(activeInstance._openTh);
      }
    });

    return sharedPopover;
  }

  window.initExcelTableFilter = function (cfg) {
    const table = document.getElementById(cfg.tableId);
    if (!table) return null;

    const popover = ensurePopover();
    const tbody = table.querySelector('tbody');
    const isVirtual = Array.isArray(cfg.data) && typeof cfg.renderRow === 'function';
    const dataItems = isVirtual ? cfg.data : null;
    const allRows = isVirtual ? [] : Array.from(tbody.querySelectorAll(cfg.rowSelector || 'tr[data-excel-row]'));
    const totalRowsCount = isVirtual ? dataItems.length : allRows.length;
    if (isVirtual) {
      dataItems.forEach((it, idx) => { it._origIdx = idx; });
    } else {
      allRows.forEach((r, idx) => { r._origIdx = idx; });
    }

    const emptyRow = cfg.emptyRowId ? document.getElementById(cfg.emptyRowId) : null;
    const quickSearchInput = cfg.quickSearchId ? document.getElementById(cfg.quickSearchId) : null;
    const btnResetTable = cfg.resetBtnId ? document.getElementById(cfg.resetBtnId) : null;
    const elVisibleCount = cfg.visibleCountId ? document.getElementById(cfg.visibleCountId) : null;
    const elTotalSuffix = cfg.totalSuffixId ? document.getElementById(cfg.totalSuffixId) : null;
    const freezeContainer = cfg.freezeContainerId ? document.getElementById(cfg.freezeContainerId) : null;
    const paginationEl = cfg.paginationId ? document.getElementById(cfg.paginationId) : null;

    const chunkSize = cfg.chunkSize || 120;
    let virtualMatched = [];
    let virtualRendered = 0;
    let virtualSentinel = null;

    const colKeys = Object.keys(cfg.columns || {});
    const exfStorageKey = 'gatra_exf_' + (window.location.pathname || '') + '_' + cfg.tableId;
    const state = {
      activeFilters: {},
      sortCol: null,
      sortDir: 'asc',
      quickSearch: '',
      pageSize: 0,
      currentPage: 1
    };
    colKeys.forEach(k => { state.activeFilters[k] = null; });

    function saveExcelState() {
      try {
        const serFilters = {};
        colKeys.forEach(k => {
          serFilters[k] = state.activeFilters[k] ? Array.from(state.activeFilters[k]) : null;
        });
        localStorage.setItem(exfStorageKey, JSON.stringify({
          activeFilters: serFilters,
          sortCol: state.sortCol,
          sortDir: state.sortDir,
          quickSearch: state.quickSearch
        }));
      } catch (e) {}
    }

    function restoreExcelState() {
      try {
        const raw = localStorage.getItem(exfStorageKey);
        if (!raw) return false;
        const saved = JSON.parse(raw);
        if (!saved || typeof saved !== 'object') return false;
        let restored = false;
        if (saved.activeFilters && typeof saved.activeFilters === 'object') {
          colKeys.forEach(k => {
            if (Array.isArray(saved.activeFilters[k])) {
              state.activeFilters[k] = new Set(saved.activeFilters[k]);
              restored = true;
            }
          });
        }
        if (saved.sortCol && colKeys.includes(saved.sortCol)) {
          state.sortCol = saved.sortCol;
          state.sortDir = saved.sortDir === 'desc' ? 'desc' : 'asc';
          restored = true;
        }
        if (typeof saved.quickSearch === 'string' && saved.quickSearch !== '') {
          state.quickSearch = saved.quickSearch;
          if (quickSearchInput) quickSearchInput.value = saved.quickSearch;
          restored = true;
        }
        return restored;
      } catch (e) { return false; }
    }

    let openCol = null;
    let openTh = null;
    let candidateItems = [];
    let tempChecked = new Set();
    let initialCheckedSnapshot = new Set();
    let hadSearchTyping = false;

    function formatNumericLabel(rawVal) {
      if (rawVal === '') return '(Kosong)';
      const n = parseFloat(rawVal);
      if (isNaN(n)) return rawVal;
      return Math.round(n).toLocaleString('id-ID');
    }

    function itemMatchesSearch(it, kw) {
      if (kw === '') return true;
      const lbl = (it.label || it.val || '').toLowerCase();
      const raw = (it.val || '').toLowerCase();
      return lbl.includes(kw) || raw.includes(kw);
    }

    function getRowVal(row, col) {
      if (isVirtual) {
        if (typeof cfg.getColVal === 'function') return String(cfg.getColVal(row, col) ?? '');
        return String(row[col] ?? '');
      }
      return row.getAttribute('data-' + col) || '';
    }

    function getDateSortVal(row, col) {
      if (isVirtual) {
        if (typeof cfg.getDateYmd === 'function') return String(cfg.getDateYmd(row, col) ?? '');
        return String(row[col + '_ymd'] ?? row.ymd ?? getRowVal(row, col));
      }
      return row.getAttribute('data-' + col + '-ymd') || getRowVal(row, col);
    }

    function rowPassesFilters(row, ignoreCol) {
      if (state.quickSearch !== '') {
        let txt;
        if (isVirtual) {
          if (row._cachedSearchText === undefined) {
            row._cachedSearchText = (typeof cfg.getSearchText === 'function'
              ? String(cfg.getSearchText(row) || '')
              : Object.values(row).join(' ')
            ).toLowerCase();
          }
          txt = row._cachedSearchText;
        } else {
          txt = (row._cachedSearchText || (row._cachedSearchText = row.textContent.toLowerCase()));
        }
        if (!txt.includes(state.quickSearch)) return false;
      }
      for (const col of colKeys) {
        if (col === ignoreCol) continue;
        const allowed = state.activeFilters[col];
        if (allowed !== null && !allowed.has(getRowVal(row, col))) return false;
      }
      return true;
    }

    function compareRows(a, b, col, dir) {
      const mult = (dir === 'desc') ? -1 : 1;
      if (!col) return (a._origIdx - b._origIdx) * mult;
      const meta = cfg.columns[col] || {};
      if (meta.type === 'number') {
        const nA = parseFloat(getRowVal(a, col)) || 0;
        const nB = parseFloat(getRowVal(b, col)) || 0;
        return (nA - nB) * mult;
      }
      if (meta.type === 'date') {
        const dA = getDateSortVal(a, col);
        const dB = getDateSortVal(b, col);
        if (dA !== dB) return dA.localeCompare(dB) * mult;
        return (a._origIdx - b._origIdx) * mult;
      }
      const cmp = getRowVal(a, col).localeCompare(getRowVal(b, col), 'id', { numeric: true, sensitivity: 'base' });
      return cmp !== 0 ? cmp * mult : a._origIdx - b._origIdx;
    }

    function clearVirtualRows() {
      const prefixSel = cfg.keepPrefixSelector || '.exf-keep-row';
      Array.from(tbody.children).forEach(tr => {
        if (tr === emptyRow) return;
        if (tr.matches && tr.matches(prefixSel)) return;
        tr.remove();
      });
      virtualRendered = 0;
    }

    function appendVirtualChunk(countToRender) {
      if (!isVirtual || virtualRendered >= virtualMatched.length) return;
      const end = Math.min(virtualMatched.length, virtualRendered + countToRender);
      let html = '';
      for (let i = virtualRendered; i < end; i++) {
        html += cfg.renderRow(virtualMatched[i], i);
      }
      if (emptyRow && emptyRow.parentNode === tbody) {
        emptyRow.insertAdjacentHTML('beforebegin', html);
      } else {
        tbody.insertAdjacentHTML('beforeend', html);
      }
      virtualRendered = end;
    }

    function renderAllVirtualRemaining() {
      if (!isVirtual || virtualRendered >= virtualMatched.length) return;
      appendVirtualChunk(virtualMatched.length - virtualRendered);
    }

    function maybeLoadMoreOnScroll() {
      if (!isVirtual || virtualRendered >= virtualMatched.length) return;
      if (freezeContainer) {
        if (freezeContainer.scrollTop + freezeContainer.clientHeight >= freezeContainer.scrollHeight - 650) {
          appendVirtualChunk(chunkSize);
        }
      } else {
        const rect = table.getBoundingClientRect();
        if (rect.bottom <= window.innerHeight + 650) {
          appendVirtualChunk(chunkSize);
        }
      }
    }

    function updateHeaderIndicators() {
      let anyActive = (state.sortCol !== null) || (state.quickSearch !== '');
      table.querySelectorAll('th.th-excel-filter').forEach(th => {
        const col = th.getAttribute('data-excel-col');
        const isFiltered = state.activeFilters[col] !== null;
        const isSorted = state.sortCol === col;
        if (isFiltered) anyActive = true;
        th.classList.toggle('is-filtered', isFiltered);
        th.classList.toggle('is-sorted', isSorted);
        const btn = th.querySelector('.excel-th-btn');
        if (btn) {
          btn.innerHTML = isFiltered ? ICON_FUNNEL : (isSorted ? (state.sortDir === 'desc' ? ICON_SORT_DESC : ICON_SORT_ASC) : ICON_CARET);
        }
      });
      if (btnResetTable) {
        btnResetTable.style.display = anyActive ? 'inline-flex' : 'none';
      }
    }

    function renderPagination(matchedCount) {
      if (!paginationEl) return;
      // Pagination dinonaktifkan: selalu tampilkan seluruh data sesuai filter
      paginationEl.style.display = 'none';
      paginationEl.innerHTML = '';
    }

    function applyTableState(shouldReorderDom, resetPage, shouldSave = true) {
      if (isVirtual) {
        if (resetPage) state.currentPage = 1;
        if (shouldReorderDom || state.sortCol !== null) {
          const sortCol = state.sortCol || cfg.defaultSortCol || null;
          const sortDir = state.sortCol ? state.sortDir : 'asc';
          dataItems.sort((a, b) => compareRows(a, b, sortCol, sortDir));
        }
        virtualMatched = [];
        for (let i = 0; i < dataItems.length; i++) {
          if (rowPassesFilters(dataItems[i], null)) {
            virtualMatched.push(dataItems[i]);
          }
        }
        const matchedCount = virtualMatched.length;
        clearVirtualRows();
        appendVirtualChunk(chunkSize);
        if (freezeContainer && resetPage) freezeContainer.scrollTop = 0;

        if (emptyRow) emptyRow.style.display = (matchedCount === 0) ? '' : 'none';
        if (elVisibleCount) elVisibleCount.textContent = matchedCount;
        if (elTotalSuffix) elTotalSuffix.textContent = (matchedCount !== totalRowsCount) ? (' dari ' + totalRowsCount) : '';

        renderPagination(matchedCount);
        updateHeaderIndicators();
        if (shouldSave) saveExcelState();
        return;
      }

      if (totalRowsCount === 0) {
        if (paginationEl) paginationEl.style.display = 'none';
        return;
      }
      if (resetPage) state.currentPage = 1;

      if (shouldReorderDom) {
        const sortCol = state.sortCol || cfg.defaultSortCol || null;
        const sortDir = state.sortCol ? state.sortDir : 'asc';
        allRows.sort((a, b) => compareRows(a, b, sortCol, sortDir));
        const frag = document.createDocumentFragment();
        allRows.forEach(r => frag.appendChild(r));
        if (emptyRow) frag.appendChild(emptyRow);
        tbody.appendChild(frag);
      }

      const matched = [];
      allRows.forEach(row => {
        if (rowPassesFilters(row, null)) {
          matched.push(row);
        } else {
          row.style.display = 'none';
        }
      });

      const matchedCount = matched.length;
      if (paginationEl && state.pageSize > 0) {
        const totalPages = Math.max(1, Math.ceil(matchedCount / state.pageSize));
        if (state.currentPage > totalPages) state.currentPage = totalPages;
        const start = (state.currentPage - 1) * state.pageSize;
        const end = start + state.pageSize;
        for (let i = 0; i < matchedCount; i++) {
          matched[i].style.display = (i >= start && i < end) ? '' : 'none';
        }
      } else {
        for (let i = 0; i < matchedCount; i++) {
          matched[i].style.display = '';
          if (typeof cfg.autoNumberCol === 'number' && matched[i].children[cfg.autoNumberCol]) {
            matched[i].children[cfg.autoNumberCol].textContent = i + 1;
          }
        }
      }

      if (emptyRow) emptyRow.style.display = (matchedCount === 0) ? '' : 'none';
      if (elVisibleCount) elVisibleCount.textContent = matchedCount;
      if (elTotalSuffix) elTotalSuffix.textContent = (matchedCount !== totalRowsCount) ? (' dari ' + totalRowsCount) : '';

      renderPagination(matchedCount);
      updateHeaderIndicators();
      if (shouldSave) saveExcelState();
    }

    const instance = {
      get _openTh() { return openTh; },
      _position(th) {
        const rect = th.getBoundingClientRect();
        let left = rect.left;
        if (left + 275 > window.innerWidth - 12) left = Math.max(12, window.innerWidth - 287);
        let top = rect.bottom + 4;
        const popH = popover.offsetHeight || 370;
        if (top + popH > window.innerHeight - 12 && rect.top > popH + 12) top = rect.top - popH - 4;
        popover.style.left = left + 'px';
        popover.style.top = top + 'px';
      },
      _close() {
        popover.classList.remove('open');
        openCol = null;
        openTh = null;
        if (activeInstance === instance) activeInstance = null;
      },
      _updateSelectAll() {
        const searchInput = popover.querySelector('[data-ex-el="search"]');
        const chkSelectAll = popover.querySelector('[data-ex-el="select-all"]');
        const lblSelectAll = popover.querySelector('[data-ex-el="lbl-select-all"]');
        const btnApply = popover.querySelector('[data-ex-act="apply"]');
        const kw = searchInput.value.trim().toLowerCase();
        const visibleItems = kw === '' ? candidateItems : candidateItems.filter(it => itemMatchesSearch(it, kw));
        let checkedVisible = 0;
        visibleItems.forEach(it => { if (tempChecked.has(it.val)) checkedVisible++; });
        lblSelectAll.textContent = kw === '' ? '(Pilih Semua)' : '(Pilih Semua Hasil Pencarian)';
        chkSelectAll.checked = visibleItems.length > 0 && checkedVisible === visibleItems.length;
        chkSelectAll.indeterminate = checkedVisible > 0 && checkedVisible < visibleItems.length;
        btnApply.disabled = (tempChecked.size === 0);
      },
      _renderList() {
        const searchInput = popover.querySelector('[data-ex-el="search"]');
        const listEl = popover.querySelector('[data-ex-el="list"]');
        const noMatch = popover.querySelector('[data-ex-el="no-match"]');
        const kw = searchInput.value.trim().toLowerCase();
        const visibleItems = kw === '' ? candidateItems : candidateItems.filter(it => itemMatchesSearch(it, kw));
        listEl.innerHTML = '';
        if (visibleItems.length === 0) {
          noMatch.style.display = 'block';
        } else {
          noMatch.style.display = 'none';
          const frag = document.createDocumentFragment();
          visibleItems.forEach(it => {
            const lbl = document.createElement('label');
            lbl.className = 'excel-chk-row';
            const chk = document.createElement('input');
            chk.type = 'checkbox';
            chk.checked = tempChecked.has(it.val);
            chk.addEventListener('change', function () {
              if (this.checked) tempChecked.add(it.val); else tempChecked.delete(it.val);
              instance._updateSelectAll();
            });
            const spanTxt = document.createElement('span');
            spanTxt.className = 'excel-chk-label';
            spanTxt.textContent = it.label !== undefined ? it.label : (it.val === '' ? '(Kosong)' : it.val);
            spanTxt.title = spanTxt.textContent;
            const spanCnt = document.createElement('span');
            spanCnt.className = 'excel-chk-count';
            spanCnt.textContent = '(' + it.count + ')';
            lbl.appendChild(chk);
            lbl.appendChild(spanTxt);
            lbl.appendChild(spanCnt);
            frag.appendChild(lbl);
          });
          listEl.appendChild(frag);
        }
        instance._updateSelectAll();
      },
      _onSort(dir) {
        if (!openCol) return;
        state.sortCol = openCol;
        state.sortDir = dir;
        applyTableState(true, true);
        instance._close();
      },
      _onClearCol() {
        if (!openCol) return;
        state.activeFilters[openCol] = null;
        applyTableState(false, true);
        instance._close();
      },
      _onSearchInput(val) {
        const kw = val.trim().toLowerCase();
        if (kw !== '') {
          hadSearchTyping = true;
          tempChecked = new Set(candidateItems.filter(it => itemMatchesSearch(it, kw)).map(it => it.val));
        } else if (hadSearchTyping) {
          tempChecked = new Set(initialCheckedSnapshot);
          hadSearchTyping = false;
        }
        instance._renderList();
      },
      _onSelectAll(checked) {
        const kw = popover.querySelector('[data-ex-el="search"]').value.trim().toLowerCase();
        const target = kw === '' ? candidateItems : candidateItems.filter(it => itemMatchesSearch(it, kw));
        target.forEach(it => { if (checked) tempChecked.add(it.val); else tempChecked.delete(it.val); });
        instance._renderList();
      },
      _onApply() {
        if (!openCol || tempChecked.size === 0) return;
        const kw = popover.querySelector('[data-ex-el="search"]').value.trim();
        state.activeFilters[openCol] = (tempChecked.size === candidateItems.length && kw === '') ? null : new Set(tempChecked);
        applyTableState(false, true);
        instance._close();
      },
      resetAll() {
        colKeys.forEach(k => { state.activeFilters[k] = null; });
        state.sortCol = null;
        state.sortDir = 'asc';
        state.quickSearch = '';
        if (quickSearchInput) quickSearchInput.value = '';
        instance._close();
        applyTableState(true, true);
      }
    };

    function openPopoverForHeader(th) {
      if (totalRowsCount === 0) return;
      const col = th.getAttribute('data-excel-col');
      if (activeInstance === instance && openCol === col && popover.classList.contains('open')) {
        instance._close();
        return;
      }
      activeInstance = instance;
      openCol = col;
      openTh = th;
      const meta = cfg.columns[col] || { label: col, type: 'text' };

      popover.querySelector('[data-ex-el="badge-asc"]').textContent = meta.ascBadge || (meta.type === 'number' ? '1↓9' : 'A↓Z');
      popover.querySelector('[data-ex-el="badge-desc"]').textContent = meta.descBadge || (meta.type === 'number' ? '9↓1' : 'Z↓A');
      popover.querySelector('[data-ex-el="lbl-asc"]').textContent = meta.ascLabel || (meta.type === 'date' ? 'Urutkan Terlama ke Terbaru' : (meta.type === 'number' ? 'Urutkan Terkecil ke Terbesar' : 'Urutkan A ke Z'));
      popover.querySelector('[data-ex-el="lbl-desc"]').textContent = meta.descLabel || (meta.type === 'date' ? 'Urutkan Terbaru ke Terlama' : (meta.type === 'number' ? 'Urutkan Terbesar ke Terkecil' : 'Urutkan Z ke A'));
      popover.querySelector('[data-ex-act="sort-asc"]').classList.toggle('active', state.sortCol === col && state.sortDir === 'asc');
      popover.querySelector('[data-ex-act="sort-desc"]').classList.toggle('active', state.sortCol === col && state.sortDir === 'desc');

      const curFilter = state.activeFilters[col];
      popover.querySelector('[data-ex-el="lbl-clear"]').textContent = 'Hapus Filter dari "' + meta.label + '"';
      popover.querySelector('[data-ex-act="clear-col"]').disabled = (curFilter === null);

      const mapCounts = new Map();
      const mapSortVal = new Map();
      const sourceList = isVirtual ? dataItems : allRows;
      sourceList.forEach(row => {
        if (!rowPassesFilters(row, col)) return;
        const v = getRowVal(row, col);
        mapCounts.set(v, (mapCounts.get(v) || 0) + 1);
        if (!mapSortVal.has(v)) {
          if (meta.type === 'number') mapSortVal.set(v, parseFloat(v) || 0);
          else if (meta.type === 'date') mapSortVal.set(v, getDateSortVal(row, col));
          else mapSortVal.set(v, v);
        }
      });
      if (curFilter !== null) {
        curFilter.forEach(v => {
          if (!mapCounts.has(v)) {
            mapCounts.set(v, 0);
            mapSortVal.set(v, meta.type === 'number' ? (parseFloat(v) || 0) : v);
          }
        });
      }

      candidateItems = Array.from(mapCounts.entries()).map(([val, count]) => ({
        val,
        label: meta.type === 'number' ? formatNumericLabel(val) : (val === '' ? '(Kosong)' : val),
        count,
        sortVal: mapSortVal.get(val)
      }));
      candidateItems.sort((a, b) => {
        if (meta.type === 'number') return a.sortVal - b.sortVal;
        if (meta.type === 'date') return String(a.sortVal).localeCompare(String(b.sortVal));
        return a.val.localeCompare(b.val, 'id', { numeric: true, sensitivity: 'base' });
      });

      tempChecked = curFilter === null
        ? new Set(candidateItems.map(it => it.val))
        : new Set(candidateItems.filter(it => curFilter.has(it.val)).map(it => it.val));
      initialCheckedSnapshot = new Set(tempChecked);
      hadSearchTyping = false;

      const searchInput = popover.querySelector('[data-ex-el="search"]');
      searchInput.value = '';
      searchInput.placeholder = 'Cari ' + meta.label + '...';
      instance._renderList();

      popover.classList.add('open');
      instance._position(th);
      setTimeout(() => searchInput.focus(), 30);
    }

    table.querySelectorAll('th.th-excel-filter').forEach(th => {
      th.addEventListener('click', function (e) {
        e.stopPropagation();
        openPopoverForHeader(this);
      });
    });

    if (freezeContainer) {
      freezeContainer.addEventListener('scroll', function () {
        if (activeInstance === instance && popover.classList.contains('open') && openTh) {
          instance._position(openTh);
        }
        maybeLoadMoreOnScroll();
      }, { passive: true });
    }
    if (isVirtual) {
      window.addEventListener('scroll', maybeLoadMoreOnScroll, { passive: true });
      window.addEventListener('beforeprint', renderAllVirtualRemaining);
    }

    if (quickSearchInput) {
      let qsTimer = null;
      quickSearchInput.addEventListener('input', function () {
        const val = this.value.trim().toLowerCase();
        clearTimeout(qsTimer);
        qsTimer = setTimeout(() => {
          state.quickSearch = val;
          applyTableState(false, true, true);
        }, 120);
      });
    }

    // Pulihkan state sort/filter/pencarian dari localStorage (hilang hanya saat logout)
    const hadSavedState = restoreExcelState();
    if (isVirtual) {
      applyTableState(hadSavedState && state.sortCol !== null, false, false);
    } else if (hadSavedState) {
      applyTableState(state.sortCol !== null, false, false);
    } else if (paginationEl) {
      paginationEl.style.display = 'none';
    }

    instance.renderAll = renderAllVirtualRemaining;
    return instance;
  };
})();
