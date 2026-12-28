/**
 * Koperasi Gatra Teknika - Interactive JavaScript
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
    const stillOpen = document.querySelector('.modal-overlay.active, .modal.active');
    if (!stillOpen) {
      document.body.style.overflow = '';
    }
  }
};

// Klik di sembarang tempat (backdrop) TIDAK menutup modal agar input transaksi tidak hilang tidak sengaja.
// Tekan tombol ESC untuk menutup modal paling atas yang sedang aktif.
document.addEventListener('keydown', function (e) {
  if (e.key !== 'Escape') return;
  // Jika ada dropdown pencarian terbuka di dalam modal, tutup dropdown dulu sebelum modal
  const openDd = Array.from(document.querySelectorAll('.custom-search-dropdown-menu, [id$="DropdownMenu"], [id$="Menu"]'))
    .find(el => el.style && el.style.display === 'block');
  if (openDd) {
    openDd.style.display = 'none';
    return;
  }
  const activeModals = Array.from(document.querySelectorAll('.modal-overlay.active, .modal.active'));
  if (activeModals.length > 0) {
    // Tutup modal dengan z-index tertinggi (atau yang terakhir di DOM)
    activeModals.sort((a, b) => (parseInt(getComputedStyle(a).zIndex) || 1000) - (parseInt(getComputedStyle(b).zIndex) || 1000));
    const topModal = activeModals[activeModals.length - 1];
    topModal.classList.remove('active');
    if (activeModals.length <= 1) {
      document.body.style.overflow = '';
    }
  }
});

// Helper Global Format Rupiah Input (top-level agar tersedia sebelum DOMContentLoaded halaman)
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

// Helper Global Format Tanggal DD/MM/YYYY
window.formatDmyInput = function(input) {
  let v = input.value.replace(/[^0-9]/g, '');
  if (v.length > 8) v = v.substr(0, 8);
  let out = '';
  if (v.length > 4) {
    out = v.substr(0, 2) + '/' + v.substr(2, 2) + '/' + v.substr(4);
  } else if (v.length > 2) {
    out = v.substr(0, 2) + '/' + v.substr(2);
  } else {
    out = v;
  }
  input.value = out;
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
      dmyInput.dispatchEvent(new Event('change', { bubbles: true }));
    }
  }
};

window.printPage = function () {
  window.print();
};

// Reusable Keyboard Arrow and Enter Navigation for Searchable Dropdowns (top-level)
window.initSearchDropdownKeyNav = function(options) {
  const input = (typeof options.input === 'string') ? document.querySelector(options.input) : options.input;
  if (!input) return;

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
    if (e.key === 'Escape') {
      activeIdx = -1;
      highlight(items, -1);
      if (typeof options.onEscape === 'function') {
        e.stopPropagation();
        options.onEscape();
      }
      return;
    }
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
      const chosen = (activeIdx >= 0 && activeIdx < items.length) ? items[activeIdx] : items[0];
      if (chosen) {
        if (typeof options.onSelect === 'function') {
          options.onSelect(chosen);
        } else {
          chosen.click();
        }
      }
      activeIdx = -1;
      highlight(items, -1);
    }
  });

  input.addEventListener('input', function() {
    activeIdx = -1;
    const items = getVisibleItems();
    highlight(items, -1);
  });
};

// Reusable Dynamic Searchable Dropdown (top-level agar tersedia sebelum DOMContentLoaded halaman!)
window.initDynamicSearchDropdown = function(cfg) {
  const trigger = document.getElementById(cfg.triggerId);
  const menu = document.getElementById(cfg.menuId);
  const searchInput = document.getElementById(cfg.searchId);
  const list = document.getElementById(cfg.listId);
  if (!trigger || !menu || !list) return null;

  const items = Array.isArray(cfg.items) ? cfg.items : [];
  const maxRender = cfg.maxRender || 80;
  const itemClass = cfg.itemClass || 'dyn-dd-item';
  let selectedId = cfg.initialId ? String(cfg.initialId) : '';
  let rendered = false;

  function esc(s) {
    return String(s == null ? '' : s)
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;');
  }

  function render(kwRaw) {
    const kw = String(kwRaw || '').trim().toLowerCase();
    let html = '';
    if (cfg.clearLabel && kw === '') {
      html += `<div class="${itemClass}" data-dyn-id="" style="padding:8px 14px;cursor:pointer;color:var(--text-muted);font-size:0.84rem;border-bottom:1px solid #f1f5f9;">${cfg.clearLabel}</div>`;
    }
    let shown = 0;
    let totalMatch = 0;
    for (let i = 0; i < items.length; i++) {
      const it = items[i];
      const key = it._k || (it._k = String(cfg.searchKey ? cfg.searchKey(it) : ((it.no || '') + ' ' + (it.nama || ''))).toLowerCase());
      if (kw !== '' && !key.includes(kw)) continue;
      totalMatch++;
      if (shown < maxRender) {
        const idStr = String(it.id);
        const selCls = (selectedId !== '' && idStr === selectedId) ? ' is-selected' : '';
        html += `<div class="${itemClass}${selCls}" data-dyn-id="${esc(idStr)}" data-dyn-idx="${i}" style="padding:8px 14px;border-bottom:1px solid #f1f5f9;cursor:pointer;">${cfg.renderItem(it, esc)}</div>`;
        shown++;
      }
    }
    if (totalMatch === 0) {
      html += `<div class="is-empty-notice" style="padding:16px;text-align:center;color:var(--text-muted);font-size:0.84rem;">${esc(cfg.emptyText || 'Tidak ada data yang cocok.')}</div>`;
    } else if (totalMatch > maxRender) {
      html += `<div class="is-empty-notice" style="padding:8px 14px;text-align:center;color:var(--text-subtle);font-size:0.75rem;background:#f8fafc;">Menampilkan ${maxRender} dari ${totalMatch} hasil. Ketik lebih spesifik untuk menyaring...</div>`;
    }
    list.innerHTML = html;
    rendered = true;
  }

  function openMenu() {
    menu.style.display = 'block';
    if (searchInput) searchInput.value = '';
    render('');
    if (searchInput) setTimeout(() => searchInput.focus(), 25);
  }

  trigger.setAttribute('tabindex', trigger.getAttribute('tabindex') || '0');
  trigger.addEventListener('click', function(e) {
    e.stopPropagation();
    if (menu.style.display === 'block') {
      menu.style.display = 'none';
    } else {
      openMenu();
    }
  });
  trigger.addEventListener('keydown', function(e) {
    if (e.key === 'Enter' || e.key === ' ' || e.key === 'ArrowDown') {
      e.preventDefault();
      openMenu();
    }
  });

  if (searchInput) {
    let tmr = null;
    searchInput.addEventListener('click', e => e.stopPropagation());
    searchInput.addEventListener('keydown', e => { if (e.key === 'Enter') e.preventDefault(); });
    searchInput.addEventListener('input', function() {
      const v = this.value;
      clearTimeout(tmr);
      tmr = setTimeout(() => render(v), 40);
    });
    window.initSearchDropdownKeyNav({
      input: searchInput,
      list: list,
      itemSelector: '.' + itemClass,
      onEscape: () => { menu.style.display = 'none'; trigger.focus(); }
    });
  }

  list.addEventListener('click', function(e) {
    const el = e.target.closest('.' + itemClass);
    if (!el || !list.contains(el)) return;
    e.stopPropagation();
    const idStr = el.getAttribute('data-dyn-id') || '';
    const idx = el.getAttribute('data-dyn-idx');
    const item = (idx !== null && idx !== '') ? items[parseInt(idx, 10)] : null;
    selectedId = idStr;
    menu.style.display = 'none';
    if (typeof cfg.onPick === 'function') cfg.onPick(item, idStr);
  });

  document.addEventListener('click', function(e) {
    if (menu.style.display === 'block' && !trigger.contains(e.target) && !menu.contains(e.target)) {
      menu.style.display = 'none';
    }
  });

  return {
    setSelected(id) { selectedId = id ? String(id) : ''; },
    open() { openMenu(); },
    close() { menu.style.display = 'none'; },
    refresh() { if (rendered) render(searchInput ? searchInput.value : ''); }
  };
};

// Modern In-App Alert & Confirm Modal (top-level)
function ensureAppDialogModal() {
  let overlay = document.getElementById('appSharedDialogOverlay');
  if (overlay) return overlay;
  overlay = document.createElement('div');
  overlay.id = 'appSharedDialogOverlay';
  overlay.className = 'modal-overlay';
  overlay.style.zIndex = '9999';
  overlay.innerHTML = `
    <div class="modal-card" style="max-width: 430px;">
      <div class="modal-header">
        <div style="display: flex; align-items: center; gap: 10px;">
          <span id="appDialogIcon" style="display:flex; align-items:center; justify-content:center; width:34px; height:34px; border-radius:50%; background:#fef2f2; color:#dc2626; flex-shrink:0;">
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
          </span>
          <h3 id="appDialogTitle" style="margin: 0; font-size: 1.02rem;">Konfirmasi</h3>
        </div>
        <button type="button" class="modal-close-btn" id="appDialogCloseBtn">&times;</button>
      </div>
      <div class="modal-body" style="padding: 18px 20px;">
        <p id="appDialogMessage" style="margin: 0; font-size: 0.9rem; color: var(--secondary); line-height: 1.55;"></p>
      </div>
      <div class="modal-footer" style="padding: 12px 20px; gap: 8px;">
        <button type="button" class="btn btn-secondary" id="appDialogCancelBtn">Batal</button>
        <button type="button" class="btn btn-danger" id="appDialogOkBtn">Ya, Lanjutkan</button>
      </div>
    </div>
  `;
  document.body.appendChild(overlay);
  return overlay;
}

window.showAppAlert = function(message, title) {
  const overlay = ensureAppDialogModal();
  const elTitle = overlay.querySelector('#appDialogTitle');
  const elMsg = overlay.querySelector('#appDialogMessage');
  const elIcon = overlay.querySelector('#appDialogIcon');
  const btnCancel = overlay.querySelector('#appDialogCancelBtn');
  const btnOk = overlay.querySelector('#appDialogOkBtn');
  const btnClose = overlay.querySelector('#appDialogCloseBtn');

  elTitle.textContent = title || 'Perhatian';
  elMsg.textContent = message || '';
  elIcon.style.background = '#fffbeb';
  elIcon.style.color = '#d97706';
  btnCancel.style.display = 'none';
  btnOk.className = 'btn btn-primary';
  btnOk.textContent = 'Oke';

  const close = () => { overlay.classList.remove('active'); if (!document.querySelector('.modal-overlay.active')) document.body.style.overflow = ''; };
  btnOk.onclick = close;
  btnClose.onclick = close;
  overlay.classList.add('active');
  document.body.style.overflow = 'hidden';
};

window.showAppConfirm = function(message, onConfirm, title, okLabel) {
  const overlay = ensureAppDialogModal();
  const elTitle = overlay.querySelector('#appDialogTitle');
  const elMsg = overlay.querySelector('#appDialogMessage');
  const elIcon = overlay.querySelector('#appDialogIcon');
  const btnCancel = overlay.querySelector('#appDialogCancelBtn');
  const btnOk = overlay.querySelector('#appDialogOkBtn');
  const btnClose = overlay.querySelector('#appDialogCloseBtn');

  elTitle.textContent = title || 'Konfirmasi Hapus';
  elMsg.textContent = message || 'Apakah Anda yakin?';
  elIcon.style.background = '#fef2f2';
  elIcon.style.color = '#dc2626';
  btnCancel.style.display = '';
  btnOk.className = 'btn btn-danger';
  btnOk.textContent = okLabel || 'Ya, Hapus';

  const close = () => { overlay.classList.remove('active'); if (!document.querySelector('.modal-overlay.active')) document.body.style.overflow = ''; };
  btnCancel.onclick = close;
  btnClose.onclick = close;
  btnOk.onclick = () => {
    close();
    if (typeof onConfirm === 'function') onConfirm();
  };
  overlay.classList.add('active');
  document.body.style.overflow = 'hidden';
};

document.addEventListener('DOMContentLoaded', function () {
  // 1. Mobile Sidebar Toggle
  const mobileToggle = document.getElementById('mobileMenuToggle');
  const sidebar = document.getElementById('sidebar');

  if (mobileToggle && sidebar) {
    mobileToggle.addEventListener('click', function () {
      sidebar.classList.toggle('open');
    });

    // Close when clicking outside
    document.addEventListener('click', function (e) {
      if (!sidebar.contains(e.target) && !mobileToggle.contains(e.target) && sidebar.classList.contains('open')) {
        sidebar.classList.remove('open');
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

  // 5. Auto-attach CSRF Token untuk form POST yang dibuat secara dinamis
  const csrfMeta = document.querySelector('meta[name="csrf-token"]');
  if (csrfMeta && csrfMeta.content) {
    document.querySelectorAll('form[method="POST"], form[method="post"]').forEach(f => {
      if (!f.querySelector('input[name="_csrf_token"]')) {
        const inp = document.createElement('input');
        inp.type = 'hidden';
        inp.name = '_csrf_token';
        inp.value = csrfMeta.content;
        f.appendChild(inp);
      }
    });
  }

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

  // 7B. Enter = Submit, Shift+Enter = Baris Baru pada textarea Keterangan di dalam modal transaksi
  document.querySelectorAll('.modal-overlay form textarea[name="keterangan"]').forEach(ta => {
    const frm = ta.closest('form');
    if (!frm || ta.dataset.gatraEnterBound) return;
    ta.dataset.gatraEnterBound = '1';
    ta.addEventListener('keydown', function(e) {
      if (e.key === 'Enter' && !e.shiftKey) {
        e.preventDefault();
        if (typeof frm.requestSubmit === 'function') frm.requestSubmit();
        else frm.submit();
      }
    });
  });

  // 10. Persistensi Pencarian [data-table-search] & Posisi Scroll Tabel (reset hanya saat logout)
  const pageStateKey = (window.location.pathname || '') + (function() {
    const p = new URLSearchParams(window.location.search);
    return p.has('tab') ? ('?tab=' + p.get('tab')) : '';
  })();

  // Restore & persist [data-table-search]
  document.querySelectorAll('[data-table-search]').forEach(inp => {
    const targetId = inp.getAttribute('data-table-search') || '';
    if (!targetId || inp.closest('.modal-overlay')) return;
    const sKey = 'gatra_search_' + pageStateKey + '_' + targetId;
    try {
      const saved = localStorage.getItem(sKey);
      if (saved !== null && saved !== '') {
        inp.value = saved;
        inp.dispatchEvent(new Event('input', { bubbles: true }));
      }
    } catch (e) {}
    inp.addEventListener('input', function() {
      try {
        if (this.value === '') localStorage.removeItem(sKey);
        else localStorage.setItem(sKey, this.value);
      } catch (e) {}
    });
  });

  // Persist & restore scroll tabel (.table-freeze-container) & window scrollY
  const scrollKey = 'gatra_scroll_' + pageStateKey;
  function savePageScroll() {
    try {
      const containers = Array.from(document.querySelectorAll('.table-freeze-container')).filter(c => !c.closest('.modal-overlay'));
      const data = {
        winY: window.scrollY || 0,
        boxes: containers.map(c => ({ id: c.id || '', top: c.scrollTop, left: c.scrollLeft }))
      };
      localStorage.setItem(scrollKey, JSON.stringify(data));
    } catch (e) {}
  }

  let scrollTimer = null;
  function scheduleSaveScroll() {
    if (scrollTimer) return;
    scrollTimer = setTimeout(() => { scrollTimer = null; savePageScroll(); }, 150);
  }
  window.addEventListener('scroll', scheduleSaveScroll, { passive: true });
  document.querySelectorAll('.table-freeze-container').forEach(c => {
    if (!c.closest('.modal-overlay')) {
      c.addEventListener('scroll', scheduleSaveScroll, { passive: true });
    }
  });
  document.addEventListener('submit', savePageScroll, true);
  window.addEventListener('beforeunload', savePageScroll);

  // Restore scroll setelah layout & filter selesai
  requestAnimationFrame(() => {
    setTimeout(() => {
      try {
        const raw = localStorage.getItem(scrollKey);
        if (!raw) return;
        const data = JSON.parse(raw);
        if (!data) return;
        const containers = Array.from(document.querySelectorAll('.table-freeze-container')).filter(c => !c.closest('.modal-overlay'));
        if (Array.isArray(data.boxes)) {
          data.boxes.forEach((b, idx) => {
            const target = (b.id && document.getElementById(b.id)) || containers[idx];
            if (target) {
              if (b.top > 0) target.scrollTop = b.top;
              if (b.left > 0) target.scrollLeft = b.left;
            }
          });
        }
        if (data.winY > 0) window.scrollTo(0, data.winY);
      } catch (e) {}
    }, 60);
  });

  // 11. Hapus state pencarian/scroll saat klik Logout (filter bulan & tahun disimpan permanen di cookie)
  document.querySelectorAll('a[href*="logout.php"]').forEach(link => {
    link.addEventListener('click', function() {
      try {
        Object.keys(localStorage).forEach(k => {
          if (k.startsWith('gatra_')) localStorage.removeItem(k);
        });
      } catch (e) {}
    });
  });
});
