/**
 * Koperasi Gatra Mandiri - Interactive JavaScript
 */

// Modal Helper Functions (Available immediately globally)
window.openModal = function (modalId) {
  const modal = document.getElementById(modalId);
  if (modal) {
    modal.classList.add('active');
    document.body.style.overflow = 'hidden';
  }
};

window.closeModal = function (modalId) {
  const modal = document.getElementById(modalId);
  if (modal) {
    modal.classList.remove('active');
    document.body.style.overflow = '';
  }
};

// Global click to close modal on backdrop click
document.addEventListener('click', function (e) {
  if (e.target && (e.target.classList.contains('modal-overlay') || e.target.classList.contains('modal'))) {
    e.target.classList.remove('active');
    document.body.style.overflow = '';
  }
});

document.addEventListener('DOMContentLoaded', function () {
  // 1. Sidebar Autohide (Hover pada Desktop & Toggle Klik)
  const mobileToggle = document.getElementById('mobileMenuToggle');
  const sidebar = document.getElementById('sidebar');

  if (sidebar) {
    let hideTimer = null;

    const showSidebar = () => {
      if (hideTimer) {
        clearTimeout(hideTimer);
        hideTimer = null;
      }
      sidebar.classList.add('is-hovered');
    };

    const scheduleHideSidebar = () => {
      if (hideTimer) clearTimeout(hideTimer);
      hideTimer = setTimeout(() => {
        sidebar.classList.remove('is-hovered');
        if (window.innerWidth > 992) {
          sidebar.classList.remove('open');
        }
      }, 160);
    };

    sidebar.addEventListener('mouseenter', showSidebar);
    sidebar.addEventListener('mouseleave', scheduleHideSidebar);

    // Deteksi sorot kursor ke tepi paling kiri layar (<= 14px)
    document.addEventListener('mousemove', function (e) {
      if (window.innerWidth > 992 && e.clientX <= 14) {
        showSidebar();
      }
    });

    if (mobileToggle) {
      mobileToggle.addEventListener('mouseenter', function () {
        if (window.innerWidth > 992) showSidebar();
      });
      mobileToggle.addEventListener('mouseleave', function () {
        if (window.innerWidth > 992) scheduleHideSidebar();
      });
      mobileToggle.addEventListener('click', function (e) {
        e.stopPropagation();
        sidebar.classList.toggle('open');
      });
    }

    // Tutup ketika klik di luar sidebar
    document.addEventListener('click', function (e) {
      if (!sidebar.contains(e.target) && (!mobileToggle || !mobileToggle.contains(e.target))) {
        sidebar.classList.remove('open');
        sidebar.classList.remove('is-hovered');
      }
    });
  }

  // 3. Table Live Search Filter
  const tableSearchInputs = document.querySelectorAll('[data-table-search]');
  tableSearchInputs.forEach(input => {
    input.addEventListener('input', function () {
      const targetTableId = this.getAttribute('data-table-search');
      const table = document.getElementById(targetTableId);
      if (!table) return;

      const term = this.value.toLowerCase();
      const rows = table.querySelectorAll('tbody tr');

      rows.forEach(row => {
        const text = row.textContent.toLowerCase();
        row.style.display = text.includes(term) ? '' : 'none';
      });
    });
  });

  // 4. Kalkulator Pinjaman (Simulasi Real-time)
  const loanAmountInput = document.getElementById('calc_jumlah_pinjaman');
  const loanTenorSelect = document.getElementById('calc_tenor');
  const loanInterestInput = document.getElementById('calc_bunga');

  function updateLoanSimulation() {
    if (!loanAmountInput || !loanTenorSelect) return;

    const parseAngka = (val) => {
      if (!val) return 0;
      const clean = val.toString().replace(/[^0-9]/g, '');
      const num = parseFloat(clean);
      return isNaN(num) ? 0 : num;
    };

    const amount = parseAngka(loanAmountInput.value);
    const months = parseInt(loanTenorSelect.value) || 12;
    const rawRate = loanInterestInput ? loanInterestInput.value.toString().replace(',', '.') : '0.8';
    const interestRate = parseFloat(rawRate) || 0.8;

    const principalPerMonth = amount / months;
    const interestPerMonth = amount * (interestRate / 100);
    const totalPerMonth = principalPerMonth + interestPerMonth;
    const grandTotal = totalPerMonth * months;

    const elPokok = document.getElementById('sim_pokok_bulan');
    const elBunga = document.getElementById('sim_bunga_bulan');
    const elTotalBulan = document.getElementById('sim_total_bulan');
    const elGrandTotal = document.getElementById('sim_total_kembali');

    const formatRp = (val) => 'Rp ' + Math.round(val).toLocaleString('id-ID');

    if (elPokok) elPokok.textContent = formatRp(principalPerMonth);
    if (elBunga) elBunga.textContent = formatRp(interestPerMonth);
    if (elTotalBulan) elTotalBulan.textContent = formatRp(totalPerMonth);
    if (elGrandTotal) elGrandTotal.textContent = formatRp(grandTotal);

    // Update hidden inputs if in a form
    const inputAngsuranPokok = document.getElementById('input_angsuran_pokok');
    const inputAngsuranBunga = document.getElementById('input_angsuran_bunga');
    const inputTotalBulanan = document.getElementById('input_total_bulanan');
    const inputTotalHarusDibayar = document.getElementById('input_total_harus_dibayar');

    if (inputAngsuranPokok) inputAngsuranPokok.value = Math.round(principalPerMonth);
    if (inputAngsuranBunga) inputAngsuranBunga.value = Math.round(interestPerMonth);
    if (inputTotalBulanan) inputTotalBulanan.value = Math.round(totalPerMonth);
    if (inputTotalHarusDibayar) inputTotalHarusDibayar.value = Math.round(grandTotal);
  }

  if (loanAmountInput && loanTenorSelect) {
    loanAmountInput.addEventListener('input', updateLoanSimulation);
    loanTenorSelect.addEventListener('input', updateLoanSimulation);
    loanTenorSelect.addEventListener('change', updateLoanSimulation);
    if (loanInterestInput) loanInterestInput.addEventListener('input', updateLoanSimulation);
    updateLoanSimulation();
  }

  // Helper Global Format Rupiah Input (nominal positif)
  window.formatRupiahInput = function(input) {
    let val = input.value.replace(/[^0-9]/g, '');
    if (val === '') {
      input.value = '';
      return;
    }
    let sisa = val.length % 3;
    let rupiah = val.substr(0, sisa);
    let ribuan = val.substr(sisa).match(/\d{3}/g);
    if (ribuan) {
      let separator = sisa ? '.' : '';
      rupiah += separator + ribuan.join('.');
    }
    input.value = 'Rp ' + rupiah;
  };

  // Helper Global Format Rupiah Bertanda (bisa negatif untuk pengembalian kelebihan bayar)
  window.formatSignedRupiahInput = function(input) {
    const raw = (input.value || '').toString();
    const isNeg = raw.indexOf('-') !== -1;
    const digits = raw.replace(/[^0-9]/g, '');
    if (digits === '') {
      input.value = isNeg ? '-' : '';
      return;
    }
    const cleanNum = String(parseInt(digits, 10) || 0);
    const sisa = cleanNum.length % 3;
    let rupiah = cleanNum.substr(0, sisa);
    const ribuan = cleanNum.substr(sisa).match(/\d{3}/g);
    if (ribuan) {
      const separator = sisa ? '.' : '';
      rupiah += separator + ribuan.join('.');
    }
    input.value = (isNeg ? '-Rp ' : 'Rp ') + rupiah;
  };

  window.parseSignedRupiah = function(val) {
    if (val === null || val === undefined) return 0;
    const raw = val.toString();
    const isNeg = raw.indexOf('-') !== -1;
    const digits = raw.replace(/[^0-9]/g, '');
    if (!digits) return 0;
    const n = parseInt(digits, 10) || 0;
    return isNeg ? -n : n;
  };

  // Helper Global Format Tanggal DD/MM/YYYY (jaga posisi kursor saat edit di tengah)
  window.formatDmyInput = function(input) {
    const raw = input.value;
    const selStart = typeof input.selectionStart === 'number' ? input.selectionStart : raw.length;
    const digitsBeforeCursor = raw.slice(0, selStart).replace(/[^0-9]/g, '').length;

    let v = raw.replace(/[^0-9]/g, '');
    if (v.length > 8) v = v.substr(0, 8);
    let out = '';
    if (v.length > 4) {
      out = v.substr(0, 2) + '/' + v.substr(2, 2) + '/' + v.substr(4);
    } else if (v.length > 2) {
      out = v.substr(0, 2) + '/' + v.substr(2);
    } else {
      out = v;
    }

    if (input.value !== out) {
      input.value = out;
      if (typeof input.setSelectionRange === 'function') {
        let newPos = digitsBeforeCursor;
        if (digitsBeforeCursor > 2) newPos += 1;
        if (digitsBeforeCursor > 4) newPos += 1;
        newPos = Math.min(newPos, out.length);
        input.setSelectionRange(newPos, newPos);
      }
    }
  };

  // Helper Trigger Calendar Picker
  window.triggerDatePicker = function(btn) {
    const container = btn.closest('.input-date-dmy');
    if (!container) return;
    const nativePicker = container.querySelector('.native-date-hidden');
    if (nativePicker) {
      if (typeof nativePicker.showPicker === 'function') {
        nativePicker.showPicker();
      } else {
        nativePicker.focus();
        nativePicker.click();
      }
    }
  };

  // Helper Sync Native Datepicker to DD/MM/YYYY
  window.syncNativeToDmy = function(picker) {
    const container = picker.closest('.input-date-dmy');
    if (!container) return;
    const dmyInput = container.querySelector('.date-dmy-input');
    if (dmyInput && picker.value) {
      const parts = picker.value.split('-');
      if (parts.length === 3) {
        dmyInput.value = parts[2] + '/' + parts[1] + '/' + parts[0];
      }
    }
  };

  // 5. Quick Fill Demo Login Form
  window.fillDemoLogin = function (username, password) {
    const userField = document.getElementById('username');
    const passField = document.getElementById('password');
    if (userField && passField) {
      userField.value = username;
      passField.value = password;
      userField.focus();
    }
  };

  // 6. Print Trigger Helper
  window.printPage = function () {
    window.print();
  };

  // 7. Enforce Tab Navigation to Skip Calendar Icon Button
  function enforceDatepickerTabindex() {
    document.querySelectorAll('.btn-date-picker').forEach(btn => {
      btn.setAttribute('tabindex', '-1');
    });
    document.querySelectorAll('.native-date-hidden').forEach(picker => {
      picker.setAttribute('tabindex', '-1');
    });
  }
  enforceDatepickerTabindex();

  // 8. Reusable Keyboard Arrow and Enter Navigation for Searchable Dropdowns
  window.initSearchDropdownKeyNav = function(options) {
    const input = (typeof options.input === 'string') ? document.querySelector(options.input) : options.input;
    if (!input) return;
    input.dataset.keynav = '1';

    let activeIdx = -1;

    function getVisibleItems() {
      if (typeof options.getItems === 'function') {
        return options.getItems();
      }
      const list = (typeof options.list === 'string') ? document.querySelector(options.list) : options.list;
      if (!list) return [];
      return Array.from(list.querySelectorAll(options.itemSelector || '.dropdown-item'))
        .filter(el => {
          if (el.style.display === 'none') return false;
          if (el.classList.contains('is-empty-notice') || (el.id && el.id.toLowerCase().includes('empty'))) return false;
          let p = el.parentElement;
          if (p && p.style && p.style.display === 'none') return false;
          return true;
        });
    }

    function highlight(items, index) {
      items.forEach((item, i) => {
        if (i === index) {
          item.classList.add('dropdown-item-active');
          item.scrollIntoView({ block: 'nearest' });
        } else {
          item.classList.remove('dropdown-item-active');
        }
      });
    }

    input.addEventListener('keydown', function(e) {
      const items = getVisibleItems();
      if (!items.length) return;

      if (e.key === 'ArrowDown') {
        e.preventDefault();
        activeIdx = (activeIdx + 1) % items.length;
        highlight(items, activeIdx);
      } else if (e.key === 'ArrowUp') {
        e.preventDefault();
        activeIdx = (activeIdx - 1 + items.length) % items.length;
        highlight(items, activeIdx);
      } else if (e.key === 'Enter') {
        e.preventDefault();
        if (activeIdx >= 0 && activeIdx < items.length) {
          if (typeof options.onSelect === 'function') {
            options.onSelect(items[activeIdx]);
          } else {
            items[activeIdx].click();
          }
        } else if (items.length > 0) {
          if (typeof options.onSelect === 'function') {
            options.onSelect(items[0]);
          } else {
            items[0].click();
          }
        }
        activeIdx = -1;
        highlight(items, -1);
      } else if (e.key === 'Escape') {
        activeIdx = -1;
        highlight(items, -1);
        if (typeof options.onEscape === 'function') {
          options.onEscape();
        }
      }
    });

    input.addEventListener('input', function() {
      activeIdx = -1;
      const items = getVisibleItems();
      highlight(items, -1);
    });
  };
});

/* ==========================================================================
   DIALOG MODERN: appConfirm() / alert() / form[data-confirm]
   ========================================================================== */
(function () {
  const ICONS = {
    danger: '<svg width="32" height="32" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>',
    warning: '<svg width="32" height="32" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01M10.29 3.86L1.82 18a2 2 0 001.71 3h16.94a2 2 0 001.71-3L13.71 3.86a2 2 0 00-3.42 0z"/></svg>',
    info: '<svg width="32" height="32" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>'
  };

  let overlay = null;
  let resolver = null;
  let lastFocus = null;

  function build() {
    if (overlay) return overlay;
    overlay = document.createElement('div');
    overlay.className = 'modal-overlay app-dialog-overlay';
    overlay.innerHTML =
      '<div class="modal-card app-dialog" role="dialog" aria-modal="true">' +
        '<div class="app-dialog-icon"></div>' +
        '<h3 class="app-dialog-title"></h3>' +
        '<p class="app-dialog-message"></p>' +
        '<div class="app-dialog-actions">' +
          '<button type="button" class="btn btn-secondary" data-act="cancel">Batal</button>' +
          '<button type="button" class="btn btn-primary" data-act="ok">OK</button>' +
        '</div>' +
      '</div>';
    document.body.appendChild(overlay);

    overlay.addEventListener('click', function (e) {
      if (e.target === overlay) { e.stopPropagation(); finish(false); }
      const act = e.target.closest('[data-act]');
      if (act) finish(act.getAttribute('data-act') === 'ok');
    });
    document.addEventListener('keydown', function (e) {
      if (!overlay.classList.contains('active')) return;
      if (e.key === 'Escape') { e.preventDefault(); finish(false); }
      else if (e.key === 'Enter') {
        e.preventDefault();
        const t = e.target && e.target.closest ? e.target.closest('[data-act]') : null;
        finish(!(t && t.getAttribute('data-act') === 'cancel'));
      }
    }, true);
    return overlay;
  }

  function finish(result) {
    if (!overlay || !overlay.classList.contains('active')) return;
    overlay.classList.remove('active');
    if (!document.querySelector('.modal-overlay.active')) document.body.style.overflow = '';
    const r = resolver; resolver = null;
    if (lastFocus && lastFocus.focus) { try { lastFocus.focus(); } catch (e) {} }
    if (r) r(result);
  }

  function show(opts) {
    build();
    const type = opts.type || 'info';
    const icon = overlay.querySelector('.app-dialog-icon');
    icon.className = 'app-dialog-icon ' + type;
    icon.innerHTML = ICONS[type] || ICONS.info;
    overlay.querySelector('.app-dialog-title').textContent = opts.title || '';
    overlay.querySelector('.app-dialog-message').textContent = opts.message || '';
    const cancel = overlay.querySelector('[data-act="cancel"]');
    const ok = overlay.querySelector('[data-act="ok"]');
    cancel.style.display = opts.showCancel === false ? 'none' : '';
    cancel.textContent = opts.cancelText || 'Batal';
    ok.textContent = opts.okText || 'OK';
    ok.className = 'btn ' + (type === 'danger' ? 'btn-danger' : 'btn-primary');
    lastFocus = document.activeElement;
    overlay.classList.add('active');
    document.body.style.overflow = 'hidden';
    setTimeout(function () { ok.focus(); }, 30);
    return new Promise(function (resolve) { resolver = resolve; });
  }

  window.appConfirm = function (opts) {
    return show(Object.assign({ type: 'danger', title: 'Yakin ingin melanjutkan?', okText: 'Ya, Lanjutkan', cancelText: 'Batal' }, opts || {}));
  };

  // Ganti alert() bawaan browser dengan dialog yang rapi
  window.alert = function (msg) {
    show({ type: 'warning', title: 'Perhatian', message: String(msg == null ? '' : msg), okText: 'Mengerti', showCancel: false });
  };

  // <form data-confirm="Pesan..." data-confirm-title="Judul" data-confirm-ok="Ya, Hapus">
  document.addEventListener('submit', function (e) {
    const form = e.target;
    if (!form || !form.matches || !form.matches('form[data-confirm]')) return;
    if (form.__confirmed) return;
    e.preventDefault();
    window.appConfirm({
      type: form.getAttribute('data-confirm-type') || 'danger',
      title: form.getAttribute('data-confirm-title') || 'Konfirmasi Hapus',
      message: form.getAttribute('data-confirm'),
      okText: form.getAttribute('data-confirm-ok') || 'Ya, Hapus'
    }).then(function (yes) {
      if (yes) {
        form.__confirmed = true;
        HTMLFormElement.prototype.submit.call(form);
      }
    });
  }, true);
})();

/* ==========================================================================
   NAVIGASI KEYBOARD (panah atas/bawah + Enter) UNTUK SEMUA PENCARIAN NAMA / REKENING
   Fallback otomatis untuk input yang belum memakai initSearchDropdownKeyNav
   ========================================================================== */
(function () {
  function isVisible(el) {
    return !!(el.offsetWidth || el.offsetHeight || el.getClientRects().length) && el.style.display !== 'none';
  }

  function getItems(input) {
    if (input.hasAttribute('data-table-search')) {
      const tbl = document.getElementById(input.getAttribute('data-table-search'));
      if (!tbl) return [];
      return Array.from(tbl.querySelectorAll('tbody tr')).filter(function (tr) {
        return tr.hasAttribute('onclick') && isVisible(tr);
      });
    }
    const container = input.closest('[id$="Menu"], [id*="Dropdown"], .custom-search-dropdown-menu') ||
      (input.parentElement && input.parentElement.parentElement && input.parentElement.parentElement.parentElement);
    if (!container) return [];
    const all = Array.from(container.querySelectorAll('[data-text], [class*="-opt"], [class*="opt-"]'))
      .filter(function (el) {
        if (el === input || el.contains(input)) return false;
        if (el.classList.contains('is-empty-notice')) return false;
        if (el.id && /empty/i.test(el.id)) return false;
        if (el.tagName === 'INPUT' || el.tagName === 'SVG' || el.tagName === 'svg') return false;
        return isVisible(el);
      });
    return all.filter(function (el) {
      return !all.some(function (o) { return o !== el && o.contains(el); });
    });
  }

  function highlight(items, idx) {
    document.querySelectorAll('.dropdown-item-active').forEach(function (el) { el.classList.remove('dropdown-item-active'); });
    if (idx >= 0 && items[idx]) {
      items[idx].classList.add('dropdown-item-active');
      items[idx].scrollIntoView({ block: 'nearest' });
    }
  }

  document.addEventListener('keydown', function (e) {
    if (e.key !== 'ArrowDown' && e.key !== 'ArrowUp' && e.key !== 'Enter') return;
    const input = e.target;
    if (!input || input.tagName !== 'INPUT' || input.dataset.keynav === '1') return;
    const isTableSearch = input.hasAttribute('data-table-search');
    if (!isTableSearch && !/search/i.test(input.id || '')) return;

    const items = getItems(input);
    if (!items.length) return;

    let idx = typeof input._knIdx === 'number' ? input._knIdx : -1;
    if (idx >= items.length) idx = -1;

    if (e.key === 'ArrowDown') {
      e.preventDefault();
      idx = (idx + 1) % items.length;
    } else if (e.key === 'ArrowUp') {
      e.preventDefault();
      idx = (idx - 1 + items.length) % items.length;
    } else if (e.key === 'Enter') {
      e.preventDefault();
      let target = idx >= 0 ? items[idx] : null;
      if (!target && !isTableSearch) {
        target = items.find(function (el) { return el.getAttribute('data-id') !== ''; }) || items[0];
      }
      if (target) {
        input._knIdx = -1;
        highlight(items, -1);
        target.click();
      }
      return;
    }
    input._knIdx = idx;
    highlight(items, idx);
  });

  document.addEventListener('input', function (e) {
    const input = e.target;
    if (input && input.tagName === 'INPUT' && (input.hasAttribute('data-table-search') || /search/i.test(input.id || ''))) {
      input._knIdx = -1;
      highlight([], -1);
    }
  });
})();

/* ==========================================================================
   FILTER KOLOM HEADER TABEL (TANPA SORT) + POPOVER BULAN/TAHUN
   ========================================================================== */
window.initColumnFilterTable = function (cfg) {
  const table = document.getElementById(cfg.tableId);
  if (!table) return;
  const tbody = table.querySelector('tbody');
  if (!tbody) return;

  const allRows = Array.from(tbody.querySelectorAll(cfg.rowSelector || 'tr[data-filter-row]'));
  const emptyRow = cfg.emptyRowId ? document.getElementById(cfg.emptyRowId) : null;
  const activeFilters = {};
  Object.keys(cfg.cols || {}).forEach(k => { activeFilters[k] = null; });

  const ICON_CARET = '<svg class="excel-th-icon" width="11" height="11" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg>';
  const ICON_FUNNEL = '<svg class="excel-th-icon" width="11" height="11" viewBox="0 0 16 16" fill="currentColor"><path d="M1.5 2h13l-5 6.2V14l-3-1.5V8.2L1.5 2z"/></svg>';

  // Popover untuk filter kolom checkbox (tanpa sort)
  const pop = document.createElement('div');
  pop.className = 'excel-filter-popover';
  pop.innerHTML =
    '<div class="excel-pop-section">' +
      '<button type="button" class="excel-pop-action" data-cf="clear" disabled>' +
        '<svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="flex-shrink:0; color:#dc2626;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 13l5 5m0-5l-5 5"/></svg>' +
        '<span data-cf="clearLbl">Hapus Filter</span>' +
      '</button>' +
    '</div>' +
    '<div class="excel-pop-body">' +
      '<div class="excel-search-box">' +
        '<svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>' +
        '<input type="text" data-cf="search" placeholder="Cari..." autocomplete="off">' +
      '</div>' +
      '<div class="excel-value-box">' +
        '<label class="excel-chk-row excel-chk-all">' +
          '<input type="checkbox" data-cf="selectAll" checked>' +
          '<span class="excel-chk-label" data-cf="selectAllLbl">(Pilih Semua)</span>' +
        '</label>' +
        '<div data-cf="list"></div>' +
      '</div>' +
      '<div data-cf="noMatch" style="display:none; padding: 10px 4px 2px; text-align:center; font-size:0.78rem; color:#94a3b8;">Tidak ada item yang cocok.</div>' +
    '</div>' +
    '<div class="excel-pop-footer">' +
      '<button type="button" class="btn btn-secondary btn-sm" data-cf="cancel" style="padding: 5px 14px; font-size: 0.8rem;">Batal</button>' +
      '<button type="button" class="btn btn-primary btn-sm" data-cf="apply" style="padding: 5px 18px; font-size: 0.8rem;">OK</button>' +
    '</div>';
  document.body.appendChild(pop);

  const btnClear = pop.querySelector('[data-cf="clear"]');
  const lblClear = pop.querySelector('[data-cf="clearLbl"]');
  const searchInp = pop.querySelector('[data-cf="search"]');
  const chkAll = pop.querySelector('[data-cf="selectAll"]');
  const lblAll = pop.querySelector('[data-cf="selectAllLbl"]');
  const listEl = pop.querySelector('[data-cf="list"]');
  const noMatch = pop.querySelector('[data-cf="noMatch"]');
  const btnCancel = pop.querySelector('[data-cf="cancel"]');
  const btnApply = pop.querySelector('[data-cf="apply"]');

  // Popover untuk filter Bulan & Tahun pada kolom Tanggal
  let periodPop = null;
  if (cfg.periodConfig) {
    const pc = cfg.periodConfig;
    periodPop = document.createElement('div');
    periodPop.className = 'excel-filter-popover';
    periodPop.style.width = '290px';
    const yearsHtml = (pc.years || []).map(y =>
      '<button type="button" class="period-pill-btn' + (String(pc.selectedYear) === String(y) ? ' active' : '') + '" data-py="' + y + '">' + y + '</button>'
    ).join('') + '<button type="button" class="period-pill-btn' + (String(pc.selectedYear) === 'semua' ? ' active' : '') + '" data-py="semua">Semua</button>';
    const months = pc.monthNames || ['Januari','Februari','Maret','April','Mei','Juni','Juli','Agustus','September','Oktober','November','Desember'];
    const monthsHtml = months.map((m, idx) =>
      '<button type="button" class="period-pill-btn' + (String(pc.selectedMonth) === String(idx + 1) ? ' active' : '') + '" data-pm="' + (idx + 1) + '">' + m.slice(0, 3) + '</button>'
    ).join('');
    periodPop.innerHTML =
      '<div class="excel-pop-body" style="padding: 12px;">' +
        '<div style="font-size:0.75rem; font-weight:800; color:#475569; text-transform:uppercase;">Tahun</div>' +
        '<div class="period-pop-grid" data-pp="years" style="margin-bottom:10px;">' + yearsHtml + '</div>' +
        '<div style="font-size:0.75rem; font-weight:800; color:#475569; text-transform:uppercase;">Bulan</div>' +
        '<div class="period-pop-grid" data-pp="months">' + monthsHtml + '</div>' +
        '<button type="button" class="period-pill-btn' + (String(pc.selectedMonth) === 'semua' ? ' active' : '') + '" data-pm="semua" style="width:100%; margin-top:6px;">Semua Bulan</button>' +
      '</div>' +
      '<div class="excel-pop-footer">' +
        '<button type="button" class="btn btn-secondary btn-sm" data-pp="cancel" style="padding: 5px 14px; font-size: 0.8rem;">Batal</button>' +
        '<button type="button" class="btn btn-primary btn-sm" data-pp="apply" style="padding: 5px 18px; font-size: 0.8rem;">Tampilkan</button>' +
      '</div>';
    document.body.appendChild(periodPop);

    let selY = String(pc.selectedYear);
    let selM = String(pc.selectedMonth);
    periodPop.querySelectorAll('[data-py]').forEach(b => b.addEventListener('click', () => {
      selY = b.getAttribute('data-py');
      periodPop.querySelectorAll('[data-py]').forEach(x => x.classList.toggle('active', x === b));
    }));
    periodPop.querySelectorAll('[data-pm]').forEach(b => b.addEventListener('click', () => {
      selM = b.getAttribute('data-pm');
      periodPop.querySelectorAll('[data-pm]').forEach(x => x.classList.toggle('active', x === b));
    }));
    periodPop.querySelector('[data-pp="cancel"]').addEventListener('click', () => periodPop.classList.remove('open'));
    periodPop.querySelector('[data-pp="apply"]').addEventListener('click', () => {
      window.location.href = pc.baseUrl + '?tahun=' + encodeURIComponent(selY) + '&bulan=' + encodeURIComponent(selM);
    });
  }

  let openCol = null;
  let candidateItems = [];
  let tempChecked = new Set();

  function getRowVal(row, col) {
    return row.getAttribute('data-filter-' + col) || '';
  }

  function rowPasses(row, excludeCol) {
    for (const col of Object.keys(activeFilters)) {
      if (col === excludeCol) continue;
      const f = activeFilters[col];
      if (f !== null && !f.has(getRowVal(row, col))) return false;
    }
    return true;
  }

  function applyFilters() {
    let visible = 0;
    allRows.forEach(r => {
      const ok = rowPasses(r, null);
      r.style.display = ok ? '' : 'none';
      if (ok) visible++;
    });
    if (emptyRow) emptyRow.style.display = (visible === 0) ? '' : 'none';
    table.querySelectorAll('th.th-excel-filter[data-excel-col]').forEach(th => {
      const c = th.getAttribute('data-excel-col');
      if (c === cfg.periodCol) return;
      const isF = activeFilters[c] !== null;
      th.classList.toggle('is-filtered', isF);
      const btn = th.querySelector('.excel-th-btn');
      if (btn) btn.innerHTML = isF ? ICON_FUNNEL : ICON_CARET;
    });
    if (typeof cfg.onFilterChange === 'function') cfg.onFilterChange(visible, allRows.length);
  }

  function placePopover(el, th) {
    const rect = th.getBoundingClientRect();
    const w = el.offsetWidth || 280;
    let left = rect.left;
    if (left + w > window.innerWidth - 12) left = Math.max(12, window.innerWidth - w - 12);
    let top = rect.bottom + 4;
    const h = el.offsetHeight || 340;
    if (top + h > window.innerHeight - 12 && rect.top > h + 12) top = rect.top - h - 4;
    el.style.left = left + 'px';
    el.style.top = top + 'px';
  }

  function updateSelectAll() {
    const kw = searchInp.value.trim().toLowerCase();
    const vis = kw === '' ? candidateItems : candidateItems.filter(it => it.val.toLowerCase().includes(kw));
    let cnt = 0;
    vis.forEach(it => { if (tempChecked.has(it.val)) cnt++; });
    lblAll.textContent = kw === '' ? '(Pilih Semua)' : '(Pilih Semua Hasil Pencarian)';
    chkAll.checked = vis.length > 0 && cnt === vis.length;
    chkAll.indeterminate = cnt > 0 && cnt < vis.length;
    btnApply.disabled = (tempChecked.size === 0);
  }

  function renderList() {
    const kw = searchInp.value.trim().toLowerCase();
    const vis = kw === '' ? candidateItems : candidateItems.filter(it => it.val.toLowerCase().includes(kw));
    listEl.innerHTML = '';
    noMatch.style.display = vis.length === 0 ? 'block' : 'none';
    const frag = document.createDocumentFragment();
    vis.forEach(it => {
      const lbl = document.createElement('label');
      lbl.className = 'excel-chk-row';
      const chk = document.createElement('input');
      chk.type = 'checkbox';
      chk.checked = tempChecked.has(it.val);
      chk.addEventListener('change', () => {
        if (chk.checked) tempChecked.add(it.val); else tempChecked.delete(it.val);
        updateSelectAll();
      });
      const sTxt = document.createElement('span');
      sTxt.className = 'excel-chk-label';
      sTxt.textContent = it.val === '' ? '(Kosong)' : it.val;
      const sCnt = document.createElement('span');
      sCnt.className = 'excel-chk-count';
      sCnt.textContent = '(' + it.count + ')';
      lbl.appendChild(chk); lbl.appendChild(sTxt); lbl.appendChild(sCnt);
      frag.appendChild(lbl);
    });
    listEl.appendChild(frag);
    updateSelectAll();
  }

  table.querySelectorAll('th.th-excel-filter').forEach(th => {
    th.addEventListener('click', e => {
      e.stopPropagation();
      const col = th.getAttribute('data-excel-col');
      if (col === cfg.periodCol && periodPop) {
        pop.classList.remove('open');
        openCol = null;
        const wasOpen = periodPop.classList.contains('open');
        periodPop.classList.toggle('open', !wasOpen);
        if (!wasOpen) placePopover(periodPop, th);
        return;
      }
      if (periodPop) periodPop.classList.remove('open');
      if (openCol === col && pop.classList.contains('open')) {
        pop.classList.remove('open'); openCol = null; return;
      }
      openCol = col;
      const meta = (cfg.cols && cfg.cols[col]) || { label: col };
      lblClear.textContent = 'Hapus Filter "' + meta.label + '"';
      btnClear.disabled = (activeFilters[col] === null);

      const mapCounts = new Map();
      allRows.forEach(r => {
        if (!rowPasses(r, col)) return;
        const v = getRowVal(r, col);
        mapCounts.set(v, (mapCounts.get(v) || 0) + 1);
      });
      candidateItems = Array.from(mapCounts.entries())
        .map(([val, count]) => ({ val, count }))
        .sort((a, b) => a.val.localeCompare(b.val, 'id', { sensitivity: 'base' }));

      tempChecked = activeFilters[col] === null
        ? new Set(candidateItems.map(it => it.val))
        : new Set(Array.from(activeFilters[col]).filter(v => mapCounts.has(v)));
      searchInp.value = '';
      renderList();
      pop.classList.add('open');
      placePopover(pop, th);
      setTimeout(() => searchInp.focus(), 40);
    });
  });

  searchInp.addEventListener('input', renderList);
  chkAll.addEventListener('change', () => {
    const kw = searchInp.value.trim().toLowerCase();
    const vis = kw === '' ? candidateItems : candidateItems.filter(it => it.val.toLowerCase().includes(kw));
    vis.forEach(it => { if (chkAll.checked) tempChecked.add(it.val); else tempChecked.delete(it.val); });
    renderList();
  });
  btnClear.addEventListener('click', () => {
    if (openCol) activeFilters[openCol] = null;
    pop.classList.remove('open'); openCol = null;
    applyFilters();
  });
  btnCancel.addEventListener('click', () => { pop.classList.remove('open'); openCol = null; });
  btnApply.addEventListener('click', () => {
    if (!openCol) return;
    activeFilters[openCol] = (tempChecked.size === candidateItems.length) ? null : new Set(tempChecked);
    pop.classList.remove('open'); openCol = null;
    applyFilters();
  });
  document.addEventListener('click', e => {
    if (pop.classList.contains('open') && !pop.contains(e.target) && !e.target.closest('th.th-excel-filter')) {
      pop.classList.remove('open'); openCol = null;
    }
    if (periodPop && periodPop.classList.contains('open') && !periodPop.contains(e.target) && !e.target.closest('th.th-excel-filter')) {
      periodPop.classList.remove('open');
    }
  });
};
