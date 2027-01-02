/**
 * Widget Floating Chat Asisten AI Gatra Teknika
 * Fitur: Audit Database SQL+AI, Tanya Data Read-Only, & Bantu Input Transaksi (Teks/Foto Nota) dgn Konfirmasi
 */
(function () {
  if (document.getElementById('gatraAiFab')) return;

  const STORAGE_KEY = 'gatra_ai_chat_history_v1';
  const getCsrf = () => document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
  const esc = (s) => String(s == null ? '' : s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
  const fmtRp = (n) => 'Rp ' + Math.round(Number(n) || 0).toLocaleString('id-ID');

  function formatRichText(raw) {
    let html = esc(raw || '');
    html = html.replace(/\*\*(.+?)\*\*/g, '<strong>$1</strong>');
    html = html.replace(/`([^`]+)`/g, '<code style="background:#f1f5f9;padding:1px 4px;border-radius:4px;font-size:0.76rem;">$1</code>');
    html = html.replace(/\n/g, '<br>');
    return html;
  }

  // Mount DOM
  const root = document.createElement('div');
  root.className = 'gatra-ai-root no-print';
  root.innerHTML = `
    <button type="button" id="gatraAiFab" class="gatra-ai-fab" title="Asisten AI Gatra (Audit, Tanya Data, Bantu Input)" aria-label="Buka Asisten AI">
      <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24">
        <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9.663 17h4.673M12 3v1m6.364 1.636l-.707.707M21 12h-1M4 12H3m3.343-5.657l-.707-.707m2.828 9.9a5 5 0 117.072 0l-.548.547A3.374 3.374 0 0014 18.469V19a2 2 0 11-4 0v-.531c0-.895-.356-1.754-.988-2.386l-.548-.547z"/>
      </svg>
      <span class="gatra-ai-fab-label">AI</span>
    </button>

    <div id="gatraAiPanel" class="gatra-ai-panel" aria-hidden="true">
      <div class="gatra-ai-header">
        <div style="display:flex;align-items:center;gap:9px;min-width:0;">
          <div class="gatra-ai-avatar">AI</div>
          <div style="min-width:0;">
            <div style="font-weight:800;font-size:0.9rem;line-height:1.2;">Asisten AI Gatra</div>
            <div style="font-size:0.7rem;opacity:0.85;">Audit DB &bull; Tanya Data &bull; Bantu Input</div>
          </div>
        </div>
        <div style="display:flex;align-items:center;gap:4px;">
          <a href="pengaturan.php?tab=ai" class="gatra-ai-icon-btn" title="Pengaturan API Key AI">
            <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10.325 4.317c.426-1.756 2.924-1.756 3.35 0a1.724 1.724 0 002.573 1.066c1.543-.94 3.31.826 2.37 2.37a1.724 1.724 0 001.065 2.572c1.756.426 1.756 2.924 0 3.35a1.724 1.724 0 00-1.066 2.573c.94 1.543-.826 3.31-2.37 2.37a1.724 1.724 0 00-2.572 1.065c-.426 1.756-2.924 1.756-3.35 0a1.724 1.724 0 00-2.573-1.066c-1.543.94-3.31-.826-2.37-2.37a1.724 1.724 0 00-1.065-2.572c-1.756-.426-1.756-2.924 0-3.35a1.724 1.724 0 001.066-2.573c-.94-1.543.826-3.31 2.37-2.37.996.608 2.296.07 2.572-1.065z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
          </a>
          <button type="button" id="gatraAiClearBtn" class="gatra-ai-icon-btn" title="Bersihkan Riwayat Chat">
            <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
          </button>
          <button type="button" id="gatraAiCloseBtn" class="gatra-ai-icon-btn" title="Tutup">
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>
          </button>
        </div>
      </div>

      <div class="gatra-ai-quickbar">
        <button type="button" class="gatra-ai-chip" data-ai-quick="audit">Audit Database</button>
        <button type="button" class="gatra-ai-chip" data-ai-quick="summary">Ringkasan Keuangan</button>
        <button type="button" class="gatra-ai-chip" data-ai-quick="example_input">Contoh Input</button>
      </div>

      <div id="gatraAiMessages" class="gatra-ai-messages"></div>

      <div id="gatraAiImgPreview" class="gatra-ai-img-preview" style="display:none;">
        <img id="gatraAiImgThumb" src="" alt="Lampiran">
        <span id="gatraAiImgName" style="font-size:0.74rem;color:#334155;flex:1;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;"></span>
        <button type="button" id="gatraAiImgRemove" style="background:none;border:none;color:#dc2626;font-weight:800;cursor:pointer;font-size:1rem;">&times;</button>
      </div>

      <div class="gatra-ai-composer">
        <input type="file" id="gatraAiFileInput" accept="image/*" style="display:none;">
        <button type="button" id="gatraAiAttachBtn" class="gatra-ai-attach-btn" title="Lampirkan foto nota / struk">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.172 7l-6.586 6.586a2 2 0 102.828 2.828l6.414-6.586a4 4 0 00-5.656-5.656l-6.415 6.585a6 6 0 108.486 8.486L20.5 13"/></svg>
        </button>
        <textarea id="gatraAiInput" rows="1" placeholder="Tanya data, audit, atau ketik transaksi..."></textarea>
        <button type="button" id="gatraAiSendBtn" class="gatra-ai-send-btn" title="Kirim">
          <svg width="17" height="17" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 19l9 2-9-18-9 18 9-2zm0 0v-8"/></svg>
        </button>
      </div>
    </div>
  `;
  document.body.appendChild(root);

  const fab = document.getElementById('gatraAiFab');
  const panel = document.getElementById('gatraAiPanel');
  const msgBox = document.getElementById('gatraAiMessages');
  const inputEl = document.getElementById('gatraAiInput');
  const sendBtn = document.getElementById('gatraAiSendBtn');
  const fileInput = document.getElementById('gatraAiFileInput');
  const imgPreview = document.getElementById('gatraAiImgPreview');
  const imgThumb = document.getElementById('gatraAiImgThumb');
  const imgName = document.getElementById('gatraAiImgName');

  let pendingImageB64 = '';
  let pendingImageMime = 'image/jpeg';
  let isBusy = false;
  let chatHistory = [];

  function saveHistory() {
    try {
      sessionStorage.setItem(STORAGE_KEY, JSON.stringify(chatHistory.slice(-20)));
    } catch (e) {}
  }

  function loadHistory() {
    try {
      const raw = sessionStorage.getItem(STORAGE_KEY);
      if (raw) {
        const parsed = JSON.parse(raw);
        if (Array.isArray(parsed)) chatHistory = parsed;
      }
    } catch (e) {}
  }

  function scrollToBottom() {
    msgBox.scrollTop = msgBox.scrollHeight;
  }

  function renderWelcome() {
    msgBox.innerHTML = `
      <div class="gatra-ai-msg model">
        <div class="gatra-ai-bubble">
          Halo! Saya <strong>Asisten AI Gatra</strong>. Saya bisa membantu Anda:<br>
          &bull; <strong>Audit Database</strong> (cek selisih Neraca, mutasi timpang, salah kontrak, duplikat)<br>
          &bull; <strong>Tanya Data</strong> (mis. <em>"Siapa anggota dengan sisa pinjaman terbesar?"</em>)<br>
          &bull; <strong>Bantu Input</strong> lewat teks atau foto nota (tampil preview dulu sebelum disimpan).
        </div>
      </div>
    `;
  }

  function appendMessage(role, text, extraEl) {
    const wrap = document.createElement('div');
    wrap.className = 'gatra-ai-msg ' + role;
    const bubble = document.createElement('div');
    bubble.className = 'gatra-ai-bubble';
    if (text) bubble.innerHTML = formatRichText(text);
    if (extraEl) bubble.appendChild(extraEl);
    wrap.appendChild(bubble);
    msgBox.appendChild(wrap);
    scrollToBottom();
    return wrap;
  }

  function buildAuditCard(audit) {
    const box = document.createElement('div');
    box.className = 'gatra-ai-card';
    const balOk = audit.neraca && audit.neraca.balance;
    let html = `
      <div style="display:flex;justify-content:space-between;align-items:center;margin-bottom:8px;">
        <strong style="font-size:0.78rem;color:#0f172a;">Hasil Audit SQL (Tahun ${esc(audit.tahun)})</strong>
        <span class="badge ${audit.total_issues === 0 ? 'badge-success' : 'badge-danger'}" style="font-size:0.68rem;">
          ${audit.total_issues === 0 ? '0 Masalah' : audit.total_issues + ' Temuan'}
        </span>
      </div>
      <div style="font-size:0.73rem;color:#334155;background:#f8fafc;border:1px solid #e2e8f0;border-radius:6px;padding:6px 8px;margin-bottom:8px;">
        Aktiva: <strong>${fmtRp(audit.neraca.aktiva)}</strong> &bull; Pasiva: <strong>${fmtRp(audit.neraca.pasiva)}</strong><br>
        Status Neraca: <strong style="color:${balOk ? '#059669' : '#dc2626'}">${balOk ? 'SEIMBANG (Rp 0)' : 'SELISIH ' + fmtRp(audit.neraca.selisih)}</strong>
      </div>
    `;
    if (audit.issues && audit.issues.length) {
      audit.issues.forEach(iss => {
        const clr = iss.severity === 'critical' ? '#dc2626' : '#b45309';
        const bg = iss.severity === 'critical' ? '#fef2f2' : '#fffbeb';
        const bd = iss.severity === 'critical' ? '#fecaca' : '#fde68a';
        let sampleHtml = '';
        if (iss.samples && iss.samples.length) {
          sampleHtml = '<div style="margin-top:4px;font-size:0.69rem;color:#475569;">' +
            iss.samples.slice(0, 4).map(s => '&bull; ' + esc(Object.values(s).filter(v => v !== null && v !== '').join(' | '))).join('<br>') +
            '</div>';
        }
        html += `
          <div style="background:${bg};border:1px solid ${bd};border-radius:6px;padding:6px 8px;margin-bottom:6px;">
            <div style="font-weight:700;font-size:0.74rem;color:${clr};">${esc(iss.category)} (${iss.count})</div>
            <div style="font-size:0.72rem;color:#334155;margin-top:2px;">${esc(iss.summary)}</div>
            ${sampleHtml}
          </div>
        `;
      });
    } else {
      html += `<div style="font-size:0.74rem;color:#047857;font-weight:600;">Seluruh 7 pemeriksaan integritas database lolos tanpa temuan.</div>`;
    }
    box.innerHTML = html;
    return box;
  }

  function buildDraftCard(drafts) {
    const box = document.createElement('div');
    box.className = 'gatra-ai-card';
    const allValid = drafts.every(d => d.can_save !== false);

    let rowsHtml = drafts.map((d, i) => {
      let title = d.type;
      let detail = '';
      let nom = Number(d.nominal || 0);
      if (d.type === 'simpanan') {
        const jsLbl = (d.jenis_simpanan === 'sukarela' || d.jenis_simpanan === 'manasuka') ? 'Manasuka' : (d.jenis_simpanan || 'Wajib');
        title = (d.tipe_transaksi === 'tarik' ? 'Tarik ' : 'Setor ') + jsLbl;
        detail = `${d.nama_anggota || '-'} • ${d.tanggal || '-'}`;
      } else if (d.type === 'angsuran') {
        title = `Angsuran Ke-${d.angsuran_ke || 1}`;
        nom = (Number(d.angsuran_pokok || 0) + Number(d.angsuran_bunga || 0));
        detail = `${d.no_pinjaman || '-'} (${d.nama_anggota || '-'}) • Pokok ${fmtRp(d.angsuran_pokok)} + Bunga ${fmtRp(d.angsuran_bunga)} • ${d.tanggal_bayar || d.tanggal || '-'}`;
      } else if (d.type === 'simpanan_pendidikan_setoran') {
        title = `Setor Pendidikan Ke-${d.setoran_ke || 1}`;
        detail = `${d.no_rekening || '-'} (${d.nama_anggota || '-'}) • ${d.tanggal_bayar || d.tanggal || '-'}`;
      } else {
        title = `${d.type.replace('_', ' ').toUpperCase()} (${d.jenis_transaksi === 'masuk' ? 'Masuk' : 'Keluar'})`;
        detail = `${d.kategori || '-'} • ${d.tanggal || '-'}`;
      }
      const warnHtml = (d.warnings && d.warnings.length)
        ? `<div style="color:#dc2626;font-size:0.69rem;margin-top:2px;">⚠ ${d.warnings.map(esc).join('; ')}</div>`
        : '';
      return `
        <div style="border-bottom:1px dashed #e2e8f0;padding:6px 0;${i === drafts.length - 1 ? 'border-bottom:none;' : ''}">
          <div style="display:flex;justify-content:space-between;gap:6px;align-items:center;">
            <strong style="font-size:0.75rem;color:#0f172a;">${esc(title)}</strong>
            <strong style="font-size:0.76rem;color:#047857;white-space:nowrap;">${fmtRp(nom)}</strong>
          </div>
          <div style="font-size:0.71rem;color:#475569;margin-top:1px;">${esc(detail)}</div>
          ${d.keterangan ? `<div style="font-size:0.69rem;color:#64748b;">Ket: ${esc(d.keterangan)}</div>` : ''}
          ${warnHtml}
        </div>
      `;
    }).join('');

    box.innerHTML = `
      <div style="font-weight:800;font-size:0.77rem;color:#065f46;margin-bottom:4px;">Preview Draft Transaksi (${drafts.length} baris)</div>
      <div style="background:#f8fafc;border:1px solid #cbd5e1;border-radius:6px;padding:4px 8px;margin-bottom:8px;">${rowsHtml}</div>
      <div class="gatra-ai-draft-actions" style="display:flex;gap:6px;">
        <button type="button" class="btn btn-primary btn-sm gatra-ai-btn-commit" ${allValid ? '' : 'disabled'} style="flex:1;justify-content:center;font-size:0.75rem;padding:6px 10px;">Setujui &amp; Simpan</button>
        <button type="button" class="btn btn-secondary btn-sm gatra-ai-btn-cancel" style="font-size:0.75rem;padding:6px 10px;">Batal</button>
      </div>
      <div class="gatra-ai-draft-status" style="display:none;margin-top:6px;font-size:0.73rem;"></div>
    `;

    const btnCommit = box.querySelector('.gatra-ai-btn-commit');
    const btnCancel = box.querySelector('.gatra-ai-btn-cancel');
    const actionsDiv = box.querySelector('.gatra-ai-draft-actions');
    const statusDiv = box.querySelector('.gatra-ai-draft-status');

    btnCancel.addEventListener('click', () => {
      actionsDiv.style.display = 'none';
      statusDiv.style.display = 'block';
      statusDiv.style.color = '#64748b';
      statusDiv.textContent = 'Draft dibatalkan. Tidak ada data yang disimpan.';
    });

    btnCommit.addEventListener('click', async () => {
      btnCommit.disabled = true;
      btnCommit.textContent = 'Menyimpan...';
      try {
        const resp = await fetch('ai_assistant.php', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': getCsrf() },
          body: JSON.stringify({ action: 'commit_draft', draft_transactions: drafts })
        });
        const data = await resp.json();
        if (data.ok) {
          actionsDiv.style.display = 'none';
          statusDiv.style.display = 'block';
          statusDiv.style.color = '#047857';
          statusDiv.innerHTML = '<strong>Tersimpan!</strong> ' + esc(data.message) + ' <a href="javascript:location.reload()" style="color:#1d4ed8;text-decoration:underline;margin-left:4px;">Muat ulang halaman</a>';
        } else {
          btnCommit.disabled = false;
          btnCommit.textContent = 'Setujui & Simpan';
          statusDiv.style.display = 'block';
          statusDiv.style.color = '#dc2626';
          statusDiv.textContent = 'Gagal: ' + (data.error || 'Terjadi kesalahan');
        }
      } catch (e) {
        btnCommit.disabled = false;
        btnCommit.textContent = 'Setujui & Simpan';
        statusDiv.style.display = 'block';
        statusDiv.style.color = '#dc2626';
        statusDiv.textContent = 'Error jaringan: ' + e.message;
      }
    });

    return box;
  }

  async function runAudit() {
    if (isBusy) return;
    isBusy = true;
    appendMessage('user', 'Jalankan audit integritas database sekarang.');
    const loadingEl = appendMessage('model', 'Memindai integritas Neraca, Mutasi Kas, Pinjaman, Angsuran, & Simpanan...');
    try {
      const resp = await fetch('ai_assistant.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': getCsrf() },
        body: JSON.stringify({ action: 'audit' })
      });
      const data = await resp.json();
      loadingEl.remove();
      if (!data.ok) {
        appendMessage('model', 'Gagal menjalankan audit: ' + (data.error || 'Unknown error'));
      } else {
        const card = buildAuditCard(data.audit);
        const textSummary = data.ai_summary || (data.has_ai ? '' : '*(Tip: Isi Gemini API Key di Pengaturan → Asisten AI untuk mendapatkan ringkasan analisa & saran perbaikan otomatis.)*');
        appendMessage('model', textSummary, card);
      }
    } catch (e) {
      loadingEl.remove();
      appendMessage('model', 'Gagal menghubungi server: ' + e.message);
    } finally {
      isBusy = false;
    }
  }

  async function sendChat(customText) {
    if (isBusy) return;
    const text = (customText !== undefined ? customText : inputEl.value).trim();
    if (!text && !pendingImageB64) return;

    isBusy = true;
    sendBtn.disabled = true;
    const userDisplay = text + (pendingImageB64 ? (text ? '\n[Lampiran foto nota]' : '[Lampiran foto nota]') : '');
    appendMessage('user', userDisplay);
    chatHistory.push({ role: 'user', text: userDisplay });
    saveHistory();

    const imgData = pendingImageB64;
    const imgMime = pendingImageMime;
    inputEl.value = '';
    inputEl.style.height = 'auto';
    clearImage();

    const loadingEl = appendMessage('model', 'Sedang memproses...');
    try {
      const resp = await fetch('ai_assistant.php', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': getCsrf() },
        body: JSON.stringify({
          action: 'chat',
          message: text,
          image_base64: imgData,
          image_mime: imgMime,
          history: chatHistory.slice(-6)
        })
      });
      const data = await resp.json();
      loadingEl.remove();
      if (!data.ok) {
        appendMessage('model', '⚠ ' + (data.error || 'Gagal memproses permintaan.'));
      } else {
        const extra = (data.draft_transactions && data.draft_transactions.length)
          ? buildDraftCard(data.draft_transactions)
          : null;
        const replyTxt = data.reply || (extra ? 'Berikut draft transaksi yang saya siapkan. Silakan periksa sebelum menyimpan:' : 'Selesai.');
        appendMessage('model', replyTxt, extra);
        chatHistory.push({ role: 'model', text: replyTxt });
        saveHistory();
      }
    } catch (e) {
      loadingEl.remove();
      appendMessage('model', '⚠ Gagal terhubung ke server: ' + e.message);
    } finally {
      isBusy = false;
      sendBtn.disabled = false;
      inputEl.focus();
    }
  }

  function clearImage() {
    pendingImageB64 = '';
    fileInput.value = '';
    imgPreview.style.display = 'none';
    imgThumb.src = '';
  }

  // Event Listeners
  fab.addEventListener('click', () => {
    const open = !panel.classList.contains('open');
    panel.classList.toggle('open', open);
    panel.setAttribute('aria-hidden', open ? 'false' : 'true');
    if (open) setTimeout(() => inputEl.focus(), 60);
  });
  document.getElementById('gatraAiCloseBtn').addEventListener('click', () => {
    panel.classList.remove('open');
    panel.setAttribute('aria-hidden', 'true');
  });
  document.getElementById('gatraAiClearBtn').addEventListener('click', () => {
    chatHistory = [];
    saveHistory();
    renderWelcome();
  });
  document.getElementById('gatraAiAttachBtn').addEventListener('click', () => fileInput.click());
  document.getElementById('gatraAiImgRemove').addEventListener('click', clearImage);

  fileInput.addEventListener('change', function () {
    const file = this.files && this.files[0];
    if (!file) return;
    const reader = new FileReader();
    reader.onload = function (ev) {
      const img = new Image();
      img.onload = function () {
        // Resize otomatis max 1280px agar hemat kuota & cepat
        const maxSide = 1280;
        let w = img.width, h = img.height;
        if (w > maxSide || h > maxSide) {
          const ratio = Math.min(maxSide / w, maxSide / h);
          w = Math.round(w * ratio);
          h = Math.round(h * ratio);
        }
        const canvas = document.createElement('canvas');
        canvas.width = w; canvas.height = h;
        canvas.getContext('2d').drawImage(img, 0, 0, w, h);
        const dataUrl = canvas.toDataURL('image/jpeg', 0.82);
        pendingImageB64 = dataUrl;
        pendingImageMime = 'image/jpeg';
        imgThumb.src = dataUrl;
        imgName.textContent = file.name;
        imgPreview.style.display = 'flex';
      };
      img.src = ev.target.result;
    };
    reader.readAsDataURL(file);
  });

  sendBtn.addEventListener('click', () => sendChat());
  inputEl.addEventListener('keydown', (e) => {
    if (e.key === 'Enter' && !e.shiftKey) {
      e.preventDefault();
      sendChat();
    }
  });
  inputEl.addEventListener('input', function () {
    this.style.height = 'auto';
    this.style.height = Math.min(96, this.scrollHeight) + 'px';
  });

  root.querySelectorAll('.gatra-ai-chip').forEach(btn => {
    btn.addEventListener('click', () => {
      const q = btn.getAttribute('data-ai-quick');
      if (q === 'audit') runAudit();
      else if (q === 'summary') sendChat('Berikan ringkasan kondisi keuangan koperasi tahun buku aktif saat ini.');
      else if (q === 'example_input') {
        inputEl.value = 'Catat kas umum keluar beban konsumsi rapat 150000 hari ini';
        inputEl.focus();
      }
    });
  });

  // Restore history or show welcome
  loadHistory();
  if (chatHistory.length) {
    chatHistory.forEach(m => appendMessage(m.role, m.text));
  } else {
    renderWelcome();
  }
})();
