<?php
/**
 * Dashboard Portal Anggota - Koperasi Gatra Teknika
 */
$pageTitle = 'Dashboard Anggota';
$pageSubtitle = 'Informasi kartu anggota, saldo simpanan, dan sisa pinjaman Anda';
$activePage = 'dashboard';

require_once __DIR__ . '/header.php';

$anggotaId = $memberProfile['id'];

// 1. Hitung Rincian Simpanan Anggota
$simpananPokok = $db->query("SELECT SUM(CASE WHEN tipe_transaksi='setor' THEN nominal ELSE -nominal END) FROM simpanan WHERE anggota_id = $anggotaId AND jenis_simpanan='pokok'")->fetchColumn() ?: 0;
$simpananWajib = $db->query("SELECT SUM(CASE WHEN tipe_transaksi='setor' THEN nominal ELSE -nominal END) FROM simpanan WHERE anggota_id = $anggotaId AND jenis_simpanan='wajib'")->fetchColumn() ?: 0;
$simpananSukarela = $db->query("SELECT SUM(CASE WHEN tipe_transaksi='setor' THEN nominal ELSE -nominal END) FROM simpanan WHERE anggota_id = $anggotaId AND jenis_simpanan IN ('sukarela', 'manasuka')")->fetchColumn() ?: 0;
$totalSimpanan = $simpananPokok + $simpananWajib + $simpananSukarela;

// 2. Ambil Pinjaman Berjalan Anggota
$stmtPinj = $db->prepare("
    SELECT p.*,
           COALESCE(SUM(a.jumlah_bayar), 0) as total_dibayar,
           COALESCE(SUM(a.angsuran_pokok), 0) as pokok_dibayar,
           COUNT(a.id) as angsuran_terbayar
    FROM pinjaman p
    LEFT JOIN angsuran a ON p.id = a.pinjaman_id
    WHERE p.anggota_id = ? AND p.status = 'berjalan'
    GROUP BY p.id
    LIMIT 1
");
$stmtPinj->execute([$anggotaId]);
$pinjamanAktif = $stmtPinj->fetch();

$sisaPinjaman = 0;
$angsuranBulanan = 0;
$progressPersen = 0;

if ($pinjamanAktif) {
    $sisaPinjaman = (float)$pinjamanAktif['jumlah_pinjaman'] - (float)$pinjamanAktif['pokok_dibayar'];
    $angsuranBulanan = $pinjamanAktif['total_angsuran_bulanan'];
    if ($pinjamanAktif['jumlah_pinjaman'] > 0) {
        $progressPersen = min(100, max(0, round(($pinjamanAktif['pokok_dibayar'] / $pinjamanAktif['jumlah_pinjaman']) * 100)));
    }
}

// 2B. Hitung SHU (Pokok, Wajib, Pinjaman, Total) & Jasa Manasuka (100% identik dengan Rekap SHU Admin)
$tahunBuku = get_tahun_buku_aktif();
$startY = sprintf('%04d-01-01', $tahunBuku);
$endY   = sprintf('%04d-12-31', $tahunBuku);

$ringkasanShu = hitung_ringkasan_tutup_buku($db, $tahunBuku);
$dasarShuBagi = max(0.0, (float)($ringkasanShu['shu_tahun_berjalan'] ?? 0));

$defaultShuCfg = [
    ['id' => 1, 'persen' => 25.00],
    ['id' => 2, 'persen' => 25.00],
];
$rawShuCfg = get_setting('pembagian_shu');
$shuCfgList = $rawShuCfg ? json_decode($rawShuCfg, true) : $defaultShuCfg;
if (!is_array($shuCfgList) || empty($shuCfgList)) $shuCfgList = $defaultShuCfg;

$alokasiJasaModalRp = 0.0;
$alokasiJasaUsahaRp = 0.0;
foreach ($shuCfgList as $pos) {
    $persen = (float)($pos['persen'] ?? 0);
    if (($pos['id'] ?? 0) == 1) $alokasiJasaModalRp = ($persen / 100) * $dasarShuBagi;
    if (($pos['id'] ?? 0) == 2) $alokasiJasaUsahaRp = ($persen / 100) * $dasarShuBagi;
}

$isMemberKeluar = (strtolower(trim((string)($memberProfile['status'] ?? 'aktif'))) !== 'aktif')
    || (!empty($memberProfile['tanggal_keluar']) && $memberProfile['tanggal_keluar'] <= $endY);

if ($isMemberKeluar) {
    $shuPokok = 0.0;
    $shuWajib = 0.0;
    $shuPinjaman = 0.0;
    $shuTotal = 0.0;
    $jasaManasuka = 0.0;
} else {
    // Total Pokok & Wajib seluruh anggota aktif s/d $endY dan milik anggota ini
    $stTotPW = $db->prepare("
        SELECT COALESCE(SUM(CASE WHEN s.tipe_transaksi='setor' THEN s.nominal ELSE -s.nominal END), 0)
        FROM simpanan s
        JOIN anggota a ON s.anggota_id = a.id
        WHERE s.jenis_simpanan IN ('pokok','wajib') AND s.tanggal <= ?
          AND LOWER(COALESCE(a.status, 'aktif')) = 'aktif'
          AND (a.tanggal_keluar IS NULL OR a.tanggal_keluar = '' OR a.tanggal_keluar > ?)
    ");
    $stTotPW->execute([$endY, $endY]);
    $totPokokWajibAll = (float)$stTotPW->fetchColumn();

    $stMySimpEnd = $db->prepare("SELECT jenis_simpanan, COALESCE(SUM(CASE WHEN tipe_transaksi='setor' THEN nominal ELSE -nominal END), 0) AS net_v FROM simpanan WHERE anggota_id = ? AND tanggal <= ? GROUP BY jenis_simpanan");
    $stMySimpEnd->execute([$anggotaId, $endY]);
    $mySpEnd = 0.0; $mySwEnd = 0.0;
    foreach ($stMySimpEnd->fetchAll(PDO::FETCH_ASSOC) as $ms) {
        if ($ms['jenis_simpanan'] === 'pokok') $mySpEnd += (float)$ms['net_v'];
        elseif ($ms['jenis_simpanan'] === 'wajib') $mySwEnd += (float)$ms['net_v'];
    }

    // Total Bunga Pinjaman seluruh anggota aktif & milik anggota ini pada Tahun Buku aktif
    $stTotBunga = $db->prepare("
        SELECT COALESCE(SUM(ag.angsuran_bunga), 0)
        FROM angsuran ag
        JOIN pinjaman p ON ag.pinjaman_id = p.id
        JOIN anggota a ON p.anggota_id = a.id
        WHERE ag.tanggal_bayar BETWEEN ? AND ?
          AND LOWER(COALESCE(a.status, 'aktif')) = 'aktif'
          AND (a.tanggal_keluar IS NULL OR a.tanggal_keluar = '' OR a.tanggal_keluar > ?)
    ");
    $stTotBunga->execute([$startY, $endY, $endY]);
    $totBungaPinjamanAll = (float)$stTotBunga->fetchColumn();

    $stMyBunga = $db->prepare("SELECT COALESCE(SUM(ag.angsuran_bunga), 0) FROM angsuran ag JOIN pinjaman p ON ag.pinjaman_id = p.id WHERE p.anggota_id = ? AND ag.tanggal_bayar BETWEEN ? AND ?");
    $stMyBunga->execute([$anggotaId, $startY, $endY]);
    $myBungaPinj = (float)$stMyBunga->fetchColumn();

    $shuPokok    = ($totPokokWajibAll > 0) ? ($mySpEnd * $alokasiJasaModalRp / $totPokokWajibAll) : 0.0;
    $shuWajib    = ($totPokokWajibAll > 0) ? ($mySwEnd * $alokasiJasaModalRp / $totPokokWajibAll) : 0.0;
    $shuPinjaman = ($totBungaPinjamanAll > 0) ? ($myBungaPinj * $alokasiJasaUsahaRp / $totBungaPinjamanAll) : 0.0;
    $shuTotal    = $shuPokok + $shuWajib + $shuPinjaman;

    // Jasa Manasuka (3%/tahun dihitung harian sesuai lama saldo mengendap, identik Rekap SHU)
    $stManAwal = $db->prepare("SELECT COALESCE(SUM(CASE WHEN tipe_transaksi='setor' THEN nominal ELSE -nominal END), 0) FROM simpanan WHERE anggota_id = ? AND jenis_simpanan IN ('sukarela','manasuka') AND tanggal < ?");
    $stManAwal->execute([$anggotaId, $startY]);
    $curBalMan = (float)$stManAwal->fetchColumn();

    $stManMut = $db->prepare("SELECT tanggal, tipe_transaksi, nominal FROM simpanan WHERE anggota_id = ? AND jenis_simpanan IN ('sukarela','manasuka') AND tanggal BETWEEN ? AND ? ORDER BY tanggal ASC, id ASC");
    $stManMut->execute([$anggotaId, $startY, $endY]);
    $dailyRate = 0.03 / 365.0;
    $tsCur = new DateTime($startY);
    $tsEnd = new DateTime($endY);
    $jasaManasuka = 0.0;
    foreach ($stManMut->fetchAll(PDO::FETCH_ASSOC) as $mm) {
        $tsMut = new DateTime($mm['tanggal']);
        if ($tsMut > $tsCur) {
            $diffDays = $tsCur->diff($tsMut)->days;
            if ($curBalMan > 0 && $diffDays > 0) {
                $jasaManasuka += $curBalMan * $dailyRate * $diffDays;
            }
            $tsCur = clone $tsMut;
        }
        $curBalMan += ($mm['tipe_transaksi'] === 'setor') ? (float)$mm['nominal'] : -(float)$mm['nominal'];
    }
    if ($tsEnd >= $tsCur) {
        $diffDays = $tsCur->diff($tsEnd)->days + 1;
        if ($curBalMan > 0 && $diffDays > 0) {
            $jasaManasuka += $curBalMan * $dailyRate * $diffDays;
        }
    }
}

// 3. Mutasi Terkini Anggota (5 Transaksi Simpanan Terakhir)
$stmtMutasi = $db->prepare("
    SELECT * FROM simpanan 
    WHERE anggota_id = ? 
    ORDER BY tanggal DESC, id DESC LIMIT 5
");
$stmtMutasi->execute([$anggotaId]);
$mutasiTerbaru = $stmtMutasi->fetchAll();
?>

<!-- Top Overview: Kartu Anggota & Highlight Keuangan -->
<div class="member-hero-grid">
  
  <!-- Digital Membership Card -->
  <div class="member-card-gold" style="margin-bottom:0; display:flex; flex-direction:column; justify-content:space-between;">
    <div>
      <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:20px;">
        <div style="display:flex; align-items:center; gap:8px;">
          <img src="../assets/img/logo.png" alt="Logo" style="width:24px; height:24px; object-fit:contain; filter:brightness(0) invert(1);">
          <div style="font-weight:800; font-size:1.05rem; letter-spacing:0.03em;">GATRA TEKNIKA</div>
        </div>
        <span class="badge" style="background:rgba(255,255,255,0.2); color:#fff; border:1px solid rgba(255,255,255,0.3); font-size:0.7rem;">KARTU ANGGOTA</span>
      </div>
      <div class="card-chip"></div>
      <div class="card-number"><?= htmlspecialchars($memberProfile['no_anggota']) ?></div>
    </div>

    <div class="card-holder">
      <div>
        <div style="font-size:0.7rem; opacity:0.8; text-transform:uppercase;">Nama Anggota</div>
        <div class="card-holder-name"><?= htmlspecialchars($memberProfile['nama']) ?></div>
      </div>
      <div style="text-align:right;">
        <div class="card-holder-since">Terdaftar Sejak</div>
        <div style="font-weight:700; font-size:0.85rem;"><?= date('m/Y', strtotime($memberProfile['tanggal_bergabung'])) ?></div>
      </div>
    </div>
  </div>

  <!-- Ringkasan Cepat 2 Kartu Besar -->
  <div style="display: flex; flex-direction: column; gap: 16px; justify-content: center;">
    
    <!-- Total Simpanan Card -->
    <div class="card" style="margin-bottom: 0; border-left: 5px solid var(--primary);">
      <div class="card-body member-hero-card-body">
        <div style="min-width: 0; flex: 1;">
          <div style="font-size: 0.8rem; font-weight: 700; color: var(--text-muted); text-transform: uppercase;">
            Total Sisa Simpanan Anda
          </div>
          <div class="member-hero-amount text-green">
            <?= rupiah($totalSimpanan) ?>
          </div>
          <div style="font-size: 0.78rem; color: var(--text-subtle); margin-top: 4px;">
            Akumulasi Pokok, Wajib, dan Manasuka yang aman tersimpan.
          </div>
        </div>
        <a href="simpanan.php" class="btn btn-outline-primary btn-sm" style="flex-shrink: 0; white-space: nowrap;">
          Rincian &rarr;
        </a>
      </div>
    </div>

    <!-- Sisa Pinjaman Card -->
    <div class="card" style="margin-bottom: 0; border-left: 5px solid <?= $pinjamanAktif ? 'var(--danger)' : 'var(--success)' ?>;">
      <div class="card-body member-hero-card-body">
        <div style="min-width: 0; flex: 1;">
          <div style="font-size: 0.8rem; font-weight: 700; color: var(--text-muted); text-transform: uppercase;">
            Sisa Kewajiban Pinjaman
          </div>
          <?php if ($pinjamanAktif): ?>
            <div class="member-hero-amount text-red">
              <?= rupiah($sisaPinjaman) ?>
            </div>
            <div style="font-size: 0.78rem; color: var(--danger); margin-top: 4px;">
              Tagihan Angsuran: <strong><?= rupiah($angsuranBulanan) ?></strong> / bulan
            </div>
          <?php else: ?>
            <div class="member-hero-amount text-green" style="font-size: 1.45rem;">
              Bebas Pinjaman 🎉
            </div>
            <div style="font-size: 0.78rem; color: var(--text-muted); margin-top: 4px;">
              Anda tidak memiliki pinjaman aktif saat ini.
            </div>
          <?php endif; ?>
        </div>
        <a href="pinjaman.php" class="btn btn-secondary btn-sm" style="flex-shrink: 0; white-space: nowrap;">
          <?= $pinjamanAktif ? 'Jadwal Tagihan &rarr;' : 'Riwayat Pinjaman &rarr;' ?>
        </a>
      </div>
    </div>

  </div>
</div>

<!-- Rincian 3 Jenis Simpanan -->
<div class="stats-row-3">
  <div class="stat-card">
    <div>
      <div class="stat-title">Simpanan Pokok</div>
      <div class="stat-value text-green"><?= rupiah($simpananPokok) ?></div>
      <div class="stat-hint">Setoran awal keanggotaan</div>
    </div>
    <div class="stat-icon green">
      <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
    </div>
  </div>

  <div class="stat-card">
    <div>
      <div class="stat-title">Simpanan Wajib</div>
      <div class="stat-value text-blue"><?= rupiah($simpananWajib) ?></div>
      <div class="stat-hint">Iuran bulanan anggota</div>
    </div>
    <div class="stat-icon blue">
      <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
    </div>
  </div>

  <div class="stat-card">
    <div>
      <div class="stat-title">Simpanan Manasuka</div>
      <div class="stat-value text-green"><?= rupiah($simpananSukarela) ?></div>
      <div class="stat-hint">Tabungan dapat ditarik</div>
    </div>
    <div class="stat-icon amber">
      <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
    </div>
  </div>
</div>

<!-- Rincian Estimasi SHU & Jasa Manasuka (Sinkron Rekap SHU) -->
<style>
.member-shu-grid {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: 12px;
}
.member-shu-box {
  background: #f8fafc;
  border: 1px solid #e2e8f0;
  border-radius: 10px;
  padding: 12px 14px;
}
.member-shu-box.primary {
  background: #ecfdf5;
  border-color: #a7f3d0;
}
.member-shu-box.amber {
  background: #fffbeb;
  border-color: #fde68a;
}
.member-shu-lbl {
  font-size: 0.72rem;
  font-weight: 700;
  color: #64748b;
  text-transform: uppercase;
  letter-spacing: 0.03em;
}
.member-shu-val {
  font-size: 1.08rem;
  font-weight: 800;
  color: #0f172a;
  margin-top: 4px;
  white-space: nowrap;
}
.member-shu-sub {
  font-size: 0.7rem;
  color: #64748b;
  margin-top: 2px;
}
@media (max-width: 1100px) {
  .member-shu-grid { grid-template-columns: repeat(3, minmax(0, 1fr)); }
}
@media (max-width: 640px) {
  .member-shu-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
}
</style>
<div class="card" style="margin-bottom: 20px;">
  <div class="card-header" style="padding: 12px 18px;">
    <div>
      <h3 style="margin: 0; font-size: 0.96rem; font-weight: 800;">Estimasi Hak SHU &amp; Jasa Manasuka (Tahun Buku <?= $tahunBuku ?>)</h3>
      <p style="margin: 2px 0 0; font-size: 0.76rem; color: var(--text-muted);">
        Dihitung otomatis dari Rekap SHU koperasi tahun berjalan &bull; SHU Total = SHU Pokok + SHU Wajib + SHU Pinjaman
      </p>
    </div>
  </div>
  <div class="card-body" style="padding: 14px 18px;">
    <div class="member-shu-grid">
      <div class="member-shu-box primary">
        <div class="member-shu-lbl" style="color: #047857;">SHU Total</div>
        <div class="member-shu-val" style="color: #047857;"><?= rupiah($shuTotal) ?></div>
        <div class="member-shu-sub">Pokok + Wajib + Pinjaman</div>
      </div>
      <div class="member-shu-box">
        <div class="member-shu-lbl">SHU Pokok</div>
        <div class="member-shu-val"><?= rupiah($shuPokok) ?></div>
        <div class="member-shu-sub">Dari Simpanan Pokok</div>
      </div>
      <div class="member-shu-box">
        <div class="member-shu-lbl">SHU Wajib</div>
        <div class="member-shu-val" style="color: #1d4ed8;"><?= rupiah($shuWajib) ?></div>
        <div class="member-shu-sub">Dari Simpanan Wajib</div>
      </div>
      <div class="member-shu-box">
        <div class="member-shu-lbl">SHU Pinjaman</div>
        <div class="member-shu-val" style="color: #7c3aed;"><?= rupiah($shuPinjaman) ?></div>
        <div class="member-shu-sub">Dari Jasa Pinjaman <?= $tahunBuku ?></div>
      </div>
      <div class="member-shu-box amber">
        <div class="member-shu-lbl" style="color: #b45309;">Jasa Manasuka</div>
        <div class="member-shu-val" style="color: #b45309;"><?= rupiah($jasaManasuka) ?></div>
        <div class="member-shu-sub">Jasa 3% / tahun (harian)</div>
      </div>
    </div>
  </div>
</div>

<!-- Informasi Pinjaman Berjalan & Mutasi Terkini -->
<div class="member-split-2">
  
  <!-- Status Pinjaman Aktif -->
  <div class="card" style="margin-bottom:0;">
    <div class="card-header">
      <h3>Status Pinjaman Aktif</h3>
      <a href="pinjaman.php" class="btn btn-secondary btn-sm">Lihat Detail</a>
    </div>
    <div class="card-body">
      <?php if ($pinjamanAktif): ?>
        <div style="display:flex; justify-content:space-between; align-items:center; margin-bottom:14px;">
          <div>
            <span style="font-size:0.75rem; color:var(--text-subtle);">Nomor Kontrak:</span>
            <div style="font-weight:700; color:var(--secondary);"><?= htmlspecialchars($pinjamanAktif['no_pinjaman']) ?></div>
          </div>
          <span class="badge badge-warning">Berjalan</span>
        </div>

        <div style="background-color:var(--bg-subtle); border-radius:var(--radius-sm); padding:16px; margin-bottom:16px;">
          <div style="display:grid; grid-template-columns:1fr 1fr; gap:12px; font-size:0.85rem;">
            <div>
              <span style="color:var(--text-muted);">Plafon Pinjaman:</span>
              <div style="font-weight:700;"><?= rupiah($pinjamanAktif['jumlah_pinjaman']) ?></div>
            </div>
            <div>
              <span style="color:var(--text-muted);">Jangka Waktu:</span>
              <div style="font-weight:700;"><?= $pinjamanAktif['lama_bulan'] ?> Bulan</div>
            </div>
            <div>
              <span style="color:var(--text-muted);">Total Terbayar:</span>
              <div style="font-weight:700; color:var(--primary);"><?= rupiah($pinjamanAktif['total_dibayar']) ?></div>
            </div>
            <div>
              <span style="color:var(--text-muted);">Sisa Kewajiban:</span>
              <div style="font-weight:700; color:var(--danger);"><?= rupiah($sisaPinjaman) ?></div>
            </div>
          </div>
        </div>

        <div>
          <div style="display:flex; justify-content:space-between; font-size:0.8rem; margin-bottom:6px;">
            <span>Kemajuan Pembayaran Angsuran:</span>
            <strong><?= $pinjamanAktif['angsuran_terbayar'] ?> dari <?= $pinjamanAktif['lama_bulan'] ?> Bulan (<?= $progressPersen ?>%)</strong>
          </div>
          <div style="background:#e2e8f0; height:8px; border-radius:4px; overflow:hidden;">
            <div style="background:var(--primary); height:100%; width: <?= $progressPersen ?>%;"></div>
          </div>
        </div>
      <?php else: ?>
        <div style="text-align:center; padding:32px 16px; color:var(--text-muted);">
          <div style="font-size:2.5rem; margin-bottom:8px;">✅</div>
          <div style="font-weight:700; color:var(--secondary); margin-bottom:4px;">Tidak Ada Pinjaman Berjalan</div>
          <p style="font-size:0.85rem; margin-bottom:0;">Anda tidak memiliki tanggungan pinjaman saat ini.</p>
        </div>
      <?php endif; ?>
    </div>
  </div>

  <!-- Mutasi Simpanan Terkini -->
  <div class="card" style="margin-bottom:0;">
    <div class="card-header">
      <h3>Mutasi Simpanan Terakhir</h3>
      <a href="simpanan.php" class="btn btn-secondary btn-sm">Buku Simpanan</a>
    </div>
    <div class="table-responsive member-mutasi-recent-wrap">
      <table class="table member-mutasi-recent-table">
        <thead>
          <tr>
            <th>Tanggal</th>
            <th>Jenis</th>
            <th style="text-align:right;">Nominal</th>
            <th>Keterangan</th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($mutasiTerbaru)): ?>
            <tr><td colspan="4" style="text-align:center; padding:24px; color:var(--text-subtle);">Belum ada mutasi simpanan.</td></tr>
          <?php else: ?>
            <?php foreach ($mutasiTerbaru as $m): ?>
              <tr>
                <td style="white-space:nowrap;">
                  <span class="d-desktop-inline"><?= date('d/m/Y', strtotime($m['tanggal'])) ?></span>
                  <span class="d-mobile-inline"><?= date('d/m/y', strtotime($m['tanggal'])) ?></span>
                </td>
                <td>
                  <span class="badge badge-info"><?= htmlspecialchars(label_jenis_simpanan($m['jenis_simpanan'])) ?></span>
                </td>
                <td class="table-amount <?= $m['tipe_transaksi'] === 'setor' ? 'text-green' : 'text-red' ?>">
                  <?= $m['tipe_transaksi'] === 'setor' ? '+' : '-' ?><?= nominal($m['nominal']) ?>
                </td>
                <td class="col-ket"><small style="color:var(--text-muted);"><?= htmlspecialchars($m['keterangan'] ?? '-') ?></small></td>
              </tr>
            <?php endforeach; ?>
          <?php endif; ?>
        </tbody>
      </table>
    </div>
  </div>

</div>

<?php require_once __DIR__ . '/footer.php'; ?>
