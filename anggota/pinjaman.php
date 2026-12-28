<?php
/**
 * Rincian Sisa Pinjaman & Riwayat Angsuran Anggota - Koperasi Gatra Teknika
 * Konsep kartu per kontrak + collapse riwayat angsuran (seragam dengan Simpanan Pendidikan)
 */
$pageTitle = 'Pinjaman';
$pageSubtitle = 'Rincian seluruh kontrak pinjaman, progres pelunasan, dan riwayat pembayaran angsuran Anda';
$activePage = 'pinjaman';

require_once __DIR__ . '/header.php';

$anggotaId = $memberProfile['id'];

// Ambil seluruh kontrak pinjaman milik anggota ini (terbaru di kiri, turun seperti huruf Z)
$stmtPinj = $db->prepare("
    SELECT p.*,
           COALESCE(SUM(a.jumlah_bayar), 0) as total_dibayar,
           COALESCE(SUM(a.angsuran_pokok), 0) as pokok_dibayar,
           COALESCE(SUM(a.angsuran_bunga), 0) as bunga_dibayar,
           COUNT(a.id) as angsuran_terbayar
    FROM pinjaman p
    LEFT JOIN angsuran a ON p.id = a.pinjaman_id
    WHERE p.anggota_id = ?
    GROUP BY p.id
    ORDER BY COALESCE(p.tanggal_pencairan, p.tanggal_pengajuan) DESC,
             p.id DESC
");
$stmtPinj->execute([$anggotaId]);
$pinjamanList = $stmtPinj->fetchAll(PDO::FETCH_ASSOC);

// Ambil seluruh riwayat angsuran & kelompokkan per pinjaman_id
$angsuranByPinj = [];
$totalSisaPokokAktif = 0.0;
$jumlahAktif = 0;

if (!empty($pinjamanList)) {
    $pinjIds = array_column($pinjamanList, 'id');
    $placeholders = implode(',', array_fill(0, count($pinjIds), '?'));
    $stmtAngs = $db->prepare("
        SELECT * FROM angsuran
        WHERE pinjaman_id IN ($placeholders)
        ORDER BY tanggal_bayar ASC, angsuran_ke ASC, id ASC
    ");
    $stmtAngs->execute($pinjIds);
    foreach ($stmtAngs->fetchAll(PDO::FETCH_ASSOC) as $ag) {
        $angsuranByPinj[(int)$ag['pinjaman_id']][] = $ag;
    }

    foreach ($pinjamanList as $pl) {
        $sisaP = (float)$pl['jumlah_pinjaman'] - (float)$pl['pokok_dibayar'];
        if ($pl['status'] === 'berjalan') {
            $jumlahAktif++;
            $totalSisaPokokAktif += $sisaP;
        }
    }
}
?>

<!-- Print Header -->
<?php $kopInfo = get_koperasi_info(); ?>
<div class="print-header">
  <h2 style="font-size: 1.4rem; font-weight:800;"><?= strtoupper(htmlspecialchars($kopInfo['nama'])) ?></h2>
  <p style="font-size: 0.85rem; margin-bottom: 4px;"><?= htmlspecialchars($kopInfo['alamat']) ?><?= !empty($kopInfo['telp']) ? ' &bull; Telp: ' . htmlspecialchars($kopInfo['telp']) : '' ?></p>
  <p style="font-size: 0.9rem; font-weight: 700;">RINCIAN KONTRAK &amp; RIWAYAT ANGSURAN PINJAMAN ANGGOTA</p>
  <div style="display: flex; justify-content: space-between; margin-top: 14px; font-size: 0.85rem; text-align: left;">
    <div>
      <div>No. Anggota : <strong><?= htmlspecialchars($memberProfile['no_anggota']) ?></strong></div>
      <div>Nama Anggota : <strong><?= htmlspecialchars($memberProfile['nama']) ?></strong></div>
    </div>
    <div>
      <div>Tanggal Cetak : <?= tgl_indo(date('Y-m-d'), true) ?></div>
      <div>Total Sisa Pokok Aktif : <strong class="text-red"><?= rupiah($totalSisaPokokAktif) ?></strong></div>
    </div>
  </div>
</div>

<?php if (empty($pinjamanList)): ?>
  <!-- State Jika Belum Pernah Memiliki Pinjaman -->
  <div class="card" style="text-align: center; padding: 48px 24px;">
    <div style="font-size: 3.5rem; margin-bottom: 12px;">🎉</div>
    <h2 style="font-size: 1.4rem; font-weight: 800; color: var(--secondary); margin-bottom: 8px;">
      Anda Bebas Tanggungan Pinjaman
    </h2>
    <p style="color: var(--text-muted); max-width: 480px; margin: 0 auto; font-size: 0.95rem;">
      Saat ini Anda tidak memiliki catatan kewajiban pinjaman di Koperasi Gatra Teknika.
    </p>
  </div>
<?php else: ?>
  <!-- Bar Ringkasan Singkat & Tombol Cetak -->
  <div class="card no-print" style="margin-bottom: 18px; padding: 12px 18px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 12px;">
    <div style="display: flex; align-items: center; gap: 18px; flex-wrap: wrap; font-size: 0.86rem;">
      <div>
        <span style="color: var(--text-muted);">Pinjaman Aktif:</span>
        <strong style="color: var(--secondary); margin-left: 4px;"><?= $jumlahAktif ?> Kontrak</strong>
      </div>
      <div>
        <span style="color: var(--text-muted);">Total Sisa Pokok Aktif:</span>
        <strong class="<?= $totalSisaPokokAktif > 0 ? 'text-red' : 'text-green' ?>" style="margin-left: 4px; font-size: 0.96rem;">
          <?= rupiah($totalSisaPokokAktif) ?>
        </strong>
      </div>
      <div>
        <span style="color: var(--text-muted);">Total Riwayat Kontrak:</span>
        <strong style="color: var(--secondary); margin-left: 4px;"><?= count($pinjamanList) ?> Kontrak</strong>
      </div>
    </div>
    <button type="button" class="btn btn-secondary btn-sm" onclick="window.print()">
      <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
      Cetak
    </button>
  </div>

  <div class="member-cards-grid-2">
  <?php foreach ($pinjamanList as $p):
    $plafon       = (float)$p['jumlah_pinjaman'];
    $pokokDibayar = (float)$p['pokok_dibayar'];
    $sisaPokok    = $plafon - $pokokDibayar;
    $isLunas      = ($p['status'] === 'lunas') || ($sisaPokok <= 0.5);
    $persen       = ($plafon > 0) ? min(100, max(0, round(($pokokDibayar / $plafon) * 100))) : 0;
    $tglCair      = $p['tanggal_pencairan'] ?: $p['tanggal_pengajuan'];
    $riwayatAngs  = $angsuranByPinj[(int)$p['id']] ?? [];
    $collapseId   = 'pinjCollapse_' . (int)$p['id'];

    $hdrBg        = $isLunas
        ? 'linear-gradient(135deg, #059669 0%, #047857 100%)'
        : 'linear-gradient(135deg, #1d4ed8 0%, #1e40af 100%)';
    $borderClr    = $isLunas ? '#a7f3d0' : '#bfdbfe';
    $statusBadgeC = $isLunas ? '#047857' : '#b45309';
    $statusTxt    = $isLunas ? 'LUNAS' : 'BERJALAN';
  ?>
    <div class="card member-product-card" style="border: 1px solid <?= $borderClr ?>;">
      <!-- Header Kartu Kontrak Pinjaman -->
      <div class="member-product-card-hdr" style="background: <?= $hdrBg ?>;">
        <div class="member-product-top-row">
          <div style="min-width: 0;">
            <span class="member-product-pill">Kontrak Pinjaman</span>
            <h2 class="member-product-code"><?= htmlspecialchars($p['no_pinjaman']) ?></h2>
            <p class="member-product-sub">
              Pencairan: <?= tgl_dmy($tglCair) ?>
            </p>
          </div>
          <div class="member-product-right">
            <div class="member-product-right-lbl">Sisa Pokok Pinjaman</div>
            <div class="member-product-right-val"><?= rupiah($sisaPokok) ?></div>
            <span class="member-product-status-pill" style="color: <?= $statusBadgeC ?>; background: <?= $isLunas ? '#ffffff' : '#fef3c7' ?>;">
              Status: <?= $statusTxt ?>
            </span>
          </div>
        </div>

        <div class="member-product-metrics-3 member-pinj-metrics-3">
          <div class="pinj-m-plafon">
            <div class="member-product-metric-lbl">Plafon Pinjaman:</div>
            <div class="member-product-metric-val"><?= rupiah($plafon) ?></div>
          </div>
          <div class="pinj-m-angsuran">
            <div class="member-product-metric-lbl">Angsuran/Bulan:</div>
            <div class="member-product-metric-val pinj-angsuran-oneline">Pokok <?= nominal($p['angsuran_pokok']) ?> + Jasa <?= nominal($p['angsuran_bunga']) ?></div>
          </div>
          <div class="pinj-m-tenor">
            <div class="member-product-metric-lbl">Tenor &amp; Jasa:</div>
            <div class="member-product-metric-val"><?= (int)$p['lama_bulan'] ?> Bulan (<?= rtrim(rtrim(number_format((float)$p['bunga_persen'], 2, ',', '.'), '0'), ',') ?>% / bln)</div>
          </div>
        </div>
      </div>

      <!-- Progres Pelunasan -->
      <div class="member-product-progress">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px; font-size: 0.82rem;">
          <span style="font-weight: 700; color: var(--secondary);">Progres:</span>
          <span style="font-weight: 800; color: #0f172a;"><?= $persen ?>% (<?= (int)$p['angsuran_terbayar'] ?>/<?= (int)$p['lama_bulan'] ?>)</span>
        </div>
        <div style="background: #e2e8f0; height: 7px; border-radius: 6px; overflow: hidden;">
          <div style="background: <?= $isLunas ? '#10b981' : '#3b82f6' ?>; width: <?= $persen ?>%; height: 100%; border-radius: 6px; transition: width 0.3s ease;"></div>
        </div>
      </div>

      <!-- Collapse Riwayat Angsuran (tanpa kolom Keterangan, fit header) -->
      <button type="button" class="member-collapse-toggle no-print" aria-expanded="false" onclick="toggleMemberCollapse('<?= $collapseId ?>', this)">
        <span style="display: inline-flex; align-items: center; gap: 7px;">
          <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="color: #64748b;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/></svg>
          Riwayat Angsuran
        </span>
        <span style="display: inline-flex; align-items: center; gap: 5px; font-size: 0.78rem; font-weight: 600; color: #64748b;">
          <span class="collapse-lbl-text">Lihat Detail</span>
          <svg class="member-collapse-chevron" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2.2" d="M19 9l-7 7-7-7"/></svg>
        </span>
      </button>
      <div id="<?= $collapseId ?>" class="member-collapse-body">
        <div class="member-table-wrap member-pinjaman-table-wrap">
          <table class="table member-compact-table member-fit-table member-pinjaman-table">
            <thead>
              <tr>
                <th style="text-align: center;">Ke</th>
                <th style="text-align: center;">Tanggal</th>
                <th style="text-align: right;">Pokok</th>
                <th style="text-align: right;">Jasa</th>
                <th style="text-align: right;">Sisa Pokok</th>
              </tr>
            </thead>
            <tbody>
              <?php if (empty($riwayatAngs)): ?>
                <tr><td colspan="5" style="text-align: center; padding: 16px; color: var(--text-subtle);">Belum ada riwayat pembayaran angsuran untuk kontrak ini.</td></tr>
              <?php else: ?>
                <?php
                  $sisaRun = $plafon;
                  foreach ($riwayatAngs as $ag):
                    $sisaRun -= (float)$ag['angsuran_pokok'];
                ?>
                  <tr>
                    <td style="text-align: center;"><span class="badge badge-info">#<?= (int)$ag['angsuran_ke'] ?></span></td>
                    <td style="text-align: center;">
                      <span class="d-desktop-inline"><?= tgl_dmy($ag['tanggal_bayar']) ?></span>
                      <span class="d-mobile-inline"><?= date('d/m/y', strtotime($ag['tanggal_bayar'])) ?></span>
                    </td>
                    <td class="table-amount" style="font-weight: 700;"><?= nominal($ag['angsuran_pokok']) ?></td>
                    <td class="table-amount"><?= nominal($ag['angsuran_bunga']) ?></td>
                    <td class="table-amount" style="font-weight: 700; color: <?= $sisaRun > 0 ? '#b45309' : '#047857' ?>;"><?= nominal($sisaRun) ?></td>
                  </tr>
                <?php endforeach; ?>
              <?php endif; ?>
            </tbody>
          </table>
        </div>
      </div>
    </div>
  <?php endforeach; ?>
  </div>
<?php endif; ?>

<!-- Kalkulator Simulasi Pinjaman Anggota -->
<?php
  $tarifAsuransiAngg = get_tarif_asuransi();
  $usiaAnggotaSaatIni = hitung_usia_tahun($memberProfile['tanggal_lahir'] ?? null);
?>
<div class="card no-print" style="margin-top: 4px; margin-bottom: 24px; border: 1px solid #bfdbfe; background: linear-gradient(180deg, #f8fafc 0%, #eff6ff 100%);">
  <div class="card-header" style="background: transparent; border-bottom: 1px solid #dbeafe;">
    <div>
      <h3 style="color: #1e40af; font-weight: 800; display: flex; align-items: center; gap: 8px; margin: 0;">
        <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 7h6m0 10v-3m-3 3h.01M9 17h.01M9 14h.01M12 14h.01M15 11h.01M12 11h.01M9 11h.01M7 21h10a2 2 0 002-2V5a2 2 0 00-2-2H7a2 2 0 00-2 2v14a2 2 0 002 2z"/></svg>
        Kalkulator Simulasi Pinjaman
      </h3>
      <p style="margin: 2px 0 0 0; font-size: 0.8rem; color: #475569;">
        Ketik besar pinjaman dan jangka waktu (tenor) untuk melihat estimasi angsuran pokok, jasa (0,8%/bln), dan biaya asuransi.
      </p>
    </div>
  </div>
  <div class="card-body">
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 12px; margin-bottom: 14px;">
      <div class="form-group" style="margin: 0;">
        <label class="form-label" style="font-weight: 700; color: #1e3a8a;">Besar Pinjaman (Rp)</label>
        <input type="text" id="mCalcPlafon" class="form-control" value="Rp 10.000.000" oninput="formatRupiahInput(this); hitungSimPinjAnggota();" style="font-weight: 800; border-color: #93c5fd;">
      </div>
      <div class="form-group" style="margin: 0;">
        <label class="form-label" style="font-weight: 700; color: #1e3a8a;">Tenor (Bulan)</label>
        <input type="number" id="mCalcTenor" class="form-control" value="12" min="1" max="60" oninput="hitungSimPinjAnggota();" onchange="hitungSimPinjAnggota();" style="font-weight: 800; border-color: #93c5fd;">
      </div>
      <div class="form-group" style="margin: 0;">
        <label class="form-label" style="font-weight: 700; color: #1e3a8a;">
          Usia (Tahun)
          <?php if ($usiaAnggotaSaatIni !== null): ?>
            <small style="font-weight: 600; color: #059669;">(otomatis dari profil)</small>
          <?php else: ?>
            <small style="font-weight: 500; color: #b45309;">(lengkapi tgl lahir di Profil)</small>
          <?php endif; ?>
        </label>
        <input type="number" id="mCalcUsia" class="form-control" value="<?= $usiaAnggotaSaatIni !== null ? (int)$usiaAnggotaSaatIni : '' ?>" min="17" max="90" placeholder="Contoh: 35" oninput="hitungSimPinjAnggota();" style="font-weight: 700; border-color: #93c5fd;">
      </div>
    </div>

    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(150px, 1fr)); gap: 10px;">
      <div style="background: #ffffff; border: 1px solid #dbeafe; border-radius: 10px; padding: 11px 13px;">
        <div style="font-size: 0.72rem; font-weight: 700; color: #64748b; text-transform: uppercase;">Angsuran Pokok / Bln</div>
        <div id="mSimPokok" style="font-size: 1.08rem; font-weight: 800; color: #0f172a; margin-top: 3px;">Rp 0</div>
      </div>
      <div style="background: #ffffff; border: 1px solid #dbeafe; border-radius: 10px; padding: 11px 13px;">
        <div style="font-size: 0.72rem; font-weight: 700; color: #64748b; text-transform: uppercase;">Jasa / Bln (0,8%)</div>
        <div id="mSimJasa" style="font-size: 1.08rem; font-weight: 800; color: #1d4ed8; margin-top: 3px;">Rp 0</div>
      </div>
      <div style="background: #ecfdf5; border: 1px solid #a7f3d0; border-radius: 10px; padding: 11px 13px;">
        <div style="font-size: 0.72rem; font-weight: 700; color: #047857; text-transform: uppercase;">Total Angsuran / Bln</div>
        <div id="mSimTotalBln" style="font-size: 1.1rem; font-weight: 900; color: #047857; margin-top: 3px;">Rp 0</div>
      </div>
      <div style="background: #fffbeb; border: 1px solid #fde68a; border-radius: 10px; padding: 11px 13px;">
        <div style="font-size: 0.72rem; font-weight: 700; color: #b45309; text-transform: uppercase;">Biaya Asuransi</div>
        <div id="mSimAsuransi" style="font-size: 1.08rem; font-weight: 800; color: #b45309; margin-top: 3px;">Rp 0</div>
        <div id="mSimAsuransiInfo" style="font-size: 0.69rem; color: #92400e; margin-top: 2px;">-</div>
      </div>
    </div>
  </div>
</div>

<script>
const MEMBER_TARIF_ASURANSI = <?= json_encode($tarifAsuransiAngg, JSON_UNESCAPED_UNICODE) ?>;

function formatRpMember(n) {
  return 'Rp ' + Math.round(Number(n) || 0).toLocaleString('id-ID');
}

function hitungSimPinjAnggota() {
  const plafonEl = document.getElementById('mCalcPlafon');
  const tenorEl  = document.getElementById('mCalcTenor');
  const usiaEl   = document.getElementById('mCalcUsia');
  if (!plafonEl || !tenorEl) return;

  const plafon = parseFloat((plafonEl.value || '').replace(/[^0-9]/g, '')) || 0;
  const tenor  = parseInt(tenorEl.value || '0', 10) || 0;
  const usiaRaw = usiaEl ? usiaEl.value.trim() : '';
  const usia   = usiaRaw !== '' ? parseInt(usiaRaw, 10) : null;

  const pokokBln = tenor > 0 ? (plafon / tenor) : 0;
  const jasaBln  = plafon * 0.008;
  const totalBln = pokokBln + jasaBln;

  document.getElementById('mSimPokok').textContent = formatRpMember(pokokBln);
  document.getElementById('mSimJasa').textContent = formatRpMember(jasaBln);
  document.getElementById('mSimTotalBln').textContent = formatRpMember(totalBln);

  const elAsur = document.getElementById('mSimAsuransi');
  const elInfo = document.getElementById('mSimAsuransiInfo');
  if (usia === null || isNaN(usia) || plafon <= 0 || tenor <= 0 || !MEMBER_TARIF_ASURANSI.length) {
    elAsur.textContent = usia === null ? 'Isi usia' : 'Rp 0';
    elInfo.textContent = usia === null ? 'Masukkan usia atau isi tgl lahir di Profil' : 'Masukkan pinjaman & tenor';
    return;
  }

  const sem = Math.max(1, Math.min(6, Math.ceil(tenor / 6)));
  let row = MEMBER_TARIF_ASURANSI.find(r => usia >= Number(r.usia_min) && (r.usia_max === null || r.usia_max === '' || usia <= Number(r.usia_max)));
  if (!row) row = (usia < Number(MEMBER_TARIF_ASURANSI[0].usia_min)) ? MEMBER_TARIF_ASURANSI[0] : MEMBER_TARIF_ASURANSI[MEMBER_TARIF_ASURANSI.length - 1];
  const persen = parseFloat((row.sem && (row.sem[sem] ?? row.sem[String(sem)])) || 0);
  const nomAsur = Math.round(plafon * (persen / 100));

  elAsur.textContent = formatRpMember(nomAsur);
  elInfo.textContent = 'Usia ' + usia + ' thn • Sem. ' + sem + ' • Tarif ' + persen.toString().replace('.', ',') + '%';
}

document.addEventListener('DOMContentLoaded', hitungSimPinjAnggota);

function toggleMemberCollapse(id, btn) {
  const el = document.getElementById(id);
  if (!el) return;
  const open = !el.classList.contains('is-open');
  el.classList.toggle('is-open', open);
  if (btn) {
    btn.setAttribute('aria-expanded', open ? 'true' : 'false');
    const lbl = btn.querySelector('.collapse-lbl-text');
    if (lbl) lbl.textContent = open ? 'Tutup Detail' : 'Lihat Detail';
  }
}
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
