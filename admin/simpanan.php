<?php
/**
 * Halaman Input & Data Simpanan - Admin Koperasi Gatra Teknika
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/helper.php';
require_admin();

$canEditSp = can_edit('transaksi_sp');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_can_edit('transaksi_sp', 'simpanan.php');
}

$currentUser = current_user();

// 1. Handle Input Transaksi Simpanan Baru
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'tambah_simpanan') {
    $anggota_id = (int)$_POST['anggota_id'];
    $jenis_simpanan = $_POST['jenis_simpanan'] ?? 'wajib';
    $tipe_transaksi = $_POST['tipe_transaksi'] ?? 'setor';

    // Bersihkan nominal dari format Rp dan titik pemisah ribuan
    $rawNominal = str_replace(['Rp', '.', ' '], '', $_POST['nominal'] ?? '0');
    $rawNominal = str_replace(',', '.', $rawNominal);
    $nominal = (float)$rawNominal;

    // Tanggal dengan format dd/mm/yyyy
    $tanggal = parse_dmy_to_ymd($_POST['tanggal'] ?? '');
    reject_if_period_locked($tanggal, 'simpanan.php');
    $keterangan = trim($_POST['keterangan'] ?? '');
    $petugas = $currentUser['nama_lengkap'];

    if ($anggota_id > 0 && $nominal > 0) {
        $urutanInput = get_next_urutan_input($db);
        $stmt = $db->prepare("INSERT INTO simpanan (anggota_id, jenis_simpanan, tipe_transaksi, nominal, tanggal, keterangan, petugas, urutan_input) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$anggota_id, $jenis_simpanan, $tipe_transaksi, $nominal, $tanggal, $keterangan, $petugas, $urutanInput]);
        set_flash('success', 'Transaksi simpanan sebesar <strong>' . rupiah($nominal) . '</strong> berhasil disimpan!');
    } else {
        set_flash('error', 'Silakan pilih anggota dan masukkan nominal yang valid.');
    }
    redirect('simpanan.php');
}

// 2. Handle Edit Transaksi Simpanan
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit_simpanan') {
    $simpanan_id = (int)($_POST['simpanan_id'] ?? 0);
    $anggota_id = (int)($_POST['anggota_id'] ?? 0);
    $jenis_simpanan = $_POST['jenis_simpanan'] ?? 'wajib';
    $isPotMode = (($_POST['is_potongan_mode'] ?? '0') === '1');
    $tipe_transaksi = $isPotMode ? 'setor' : ($_POST['tipe_transaksi'] ?? 'setor');

    // Bersihkan nominal dari format Rp dan titik pemisah ribuan
    $rawNominal = str_replace(['Rp', '.', ' '], '', $_POST['nominal'] ?? '0');
    $rawNominal = str_replace(',', '.', $rawNominal);
    $nominal = (float)$rawNominal;

    $tanggal = parse_dmy_to_ymd($_POST['tanggal'] ?? '');
    if ($isPotMode) {
        $potMetode = (strtoupper(trim($_POST['pot_metode'] ?? '')) === 'TPP') ? 'TPP' : 'Gaji';
        $potBulan = max(1, min(12, (int)($_POST['pot_bulan'] ?? date('n'))));
        $potTahun = (int)($_POST['pot_tahun'] ?? date('Y'));
        if ($potTahun < 1900 || $potTahun > 2100) $potTahun = (int)date('Y');
        $keterangan = $potMetode . ' - ' . nama_bulan($potBulan) . ' ' . $potTahun;
    } else {
        $keterangan = trim($_POST['keterangan'] ?? '');
    }

    if ($simpanan_id > 0 && $anggota_id > 0 && $nominal > 0) {
        $stOldTgl = $db->prepare("SELECT tanggal FROM simpanan WHERE id = ?");
        $stOldTgl->execute([$simpanan_id]);
        reject_if_period_locked([$stOldTgl->fetchColumn(), $tanggal], 'simpanan.php');
        $stmt = $db->prepare("UPDATE simpanan SET anggota_id = ?, jenis_simpanan = ?, tipe_transaksi = ?, nominal = ?, tanggal = ?, keterangan = ? WHERE id = ?");
        $stmt->execute([$anggota_id, $jenis_simpanan, $tipe_transaksi, $nominal, $tanggal, $keterangan, $simpanan_id]);
        set_flash('success', 'Transaksi simpanan sebesar <strong>' . rupiah($nominal) . '</strong> berhasil diperbarui.');
    } else {
        set_flash('error', 'Data simpanan tidak valid atau nominal belum diisi.');
    }
    header('Location: simpanan.php');
    exit;
}

// 3. Handle Hapus Transaksi Simpanan
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'hapus_simpanan') {
    $simpananId = (int)($_POST['simpanan_id'] ?? 0);
    if ($simpananId > 0) {
        $stOldTgl = $db->prepare("SELECT tanggal FROM simpanan WHERE id = ?");
        $stOldTgl->execute([$simpananId]);
        reject_if_period_locked($stOldTgl->fetchColumn(), 'simpanan.php');
        $db->prepare("DELETE FROM simpanan WHERE id = ?")->execute([$simpananId]);
        set_flash('success', 'Catatan transaksi simpanan berhasil dihapus.');
    } else {
        set_flash('error', 'ID simpanan tidak valid.');
    }
    redirect('simpanan.php');
}

// Ambil daftar seluruh anggota untuk dropdown modal (kecualikan yang sudah dihapus di tahun aktif)
$daftarAnggota = $db->query("SELECT id, no_anggota, nama FROM anggota WHERE status = 'aktif' AND deleted_at IS NULL ORDER BY nama ASC")->fetchAll();
$semuaAnggota = $db->query("SELECT id, no_anggota, nama FROM anggota WHERE deleted_at IS NULL ORDER BY nama ASC")->fetchAll();

// Filter Bulan & Tahun (Default = Tahun Buku Aktif, persist di Cookie + Session — tahan ganti halaman & logout)
$tahunBukuAktif = get_tahun_buku_aktif();
$bulanShortMap = [1=>'Jan',2=>'Feb',3=>'Mar',4=>'Apr',5=>'Mei',6=>'Jun',7=>'Jul',8=>'Ags',9=>'Sep',10=>'Okt',11=>'Nov',12=>'Des'];

if (isset($_GET['reset_filter'])) {
    clear_period_filter('simpanan');
    redirect('simpanan.php');
}
if (isset($_GET['filter_bulan']) || isset($_GET['filter_tahun'])) {
    $rawBlnIn = $_GET['filter_bulan'] ?? '';
    save_period_filter('simpanan', [
        'bulan' => is_array($rawBlnIn) ? implode(',', $rawBlnIn) : (string)$rawBlnIn,
        'tahun' => $_GET['filter_tahun'] ?? (string)$tahunBukuAktif
    ]);
} else {
    $savedSimpFlt = get_saved_period_filter('simpanan');
    if (empty($savedSimpFlt)) {
        $oldSimpFlt = get_saved_period_filter('simpanan_tahun');
        if (!empty($oldSimpFlt)) $savedSimpFlt = ['bulan' => '', 'tahun' => $oldSimpFlt['tahun'] ?? (string)$tahunBukuAktif];
    }
    if (!empty($savedSimpFlt)) {
        $_GET['filter_bulan'] = $savedSimpFlt['bulan'] ?? '';
        $_GET['filter_tahun'] = $savedSimpFlt['tahun'] ?? (string)$tahunBukuAktif;
    }
}

$filterBulanArr = [];
if (isset($_GET['filter_bulan'])) {
    $rawBln = $_GET['filter_bulan'];
    if (is_array($rawBln)) {
        foreach ($rawBln as $bItem) {
            if (is_numeric($bItem) && (int)$bItem >= 1 && (int)$bItem <= 12) $filterBulanArr[] = (int)$bItem;
        }
    } elseif ($rawBln !== 'semua' && $rawBln !== '') {
        foreach (explode(',', (string)$rawBln) as $bItem) {
            if (is_numeric(trim($bItem)) && (int)$bItem >= 1 && (int)$bItem <= 12) $filterBulanArr[] = (int)$bItem;
        }
    }
}
$filterBulanArr = array_values(array_unique($filterBulanArr));
sort($filterBulanArr);

$filterTahunRaw = $_GET['filter_tahun'] ?? (string)$tahunBukuAktif;
$filterTahun = ($filterTahunRaw !== 'semua' && is_numeric($filterTahunRaw)) ? (int)$filterTahunRaw : 'semua';

$activeFilterLabel = (empty($filterBulanArr) ? 'Semua Bulan' : implode(', ', array_map(fn($m) => $bulanShortMap[$m], $filterBulanArr)))
    . ' • ' . ($filterTahun === 'semua' ? 'Semua Tahun' : (string)$filterTahun);

$availYearsSimp = [$tahunBukuAktif => true, (int)date('Y') => true];
foreach ($db->query("SELECT DISTINCT SUBSTR(CAST(tanggal AS CHAR(10)), 1, 4) FROM simpanan")->fetchAll(PDO::FETCH_COLUMN) as $ys) {
    $yi = (int)$ys;
    if ($yi >= 2000 && $yi <= 2100) $availYearsSimp[$yi] = true;
}
krsort($availYearsSimp);

// Ambil list transaksi simpanan sesuai filter bulan & tahun
if ($filterTahun !== 'semua') {
    $stmtListSimp = $db->prepare("
        SELECT s.*, a.nama as nama_anggota, a.no_anggota 
        FROM simpanan s
        JOIN anggota a ON s.anggota_id = a.id
        WHERE s.tanggal BETWEEN ? AND ?
        ORDER BY s.tanggal DESC, s.id DESC
    ");
    $stmtListSimp->execute([sprintf('%04d-01-01', $filterTahun), sprintf('%04d-12-31', $filterTahun)]);
    $rawSimpanan = $stmtListSimp->fetchAll();
} else {
    $rawSimpanan = $db->query("
        SELECT s.*, a.nama as nama_anggota, a.no_anggota 
        FROM simpanan s
        JOIN anggota a ON s.anggota_id = a.id
        ORDER BY s.tanggal DESC, s.id DESC
    ")->fetchAll();
}

if (!empty($filterBulanArr)) {
    $listSimpanan = array_values(array_filter($rawSimpanan, function($r) use ($filterBulanArr) {
        return in_array((int)date('n', strtotime($r['tanggal'])), $filterBulanArr, true);
    }));
} else {
    $listSimpanan = $rawSimpanan;
}

$pageTitle = 'Simpanan Anggota';
$pageSubtitle = 'Input transaksi dan kelola data simpanan pokok, wajib, dan manasuka';
$activePage = 'simpanan';

require_once __DIR__ . '/header.php';
?>

<style>
#tableSimpanan {
  width: 100%;
  table-layout: fixed;
  font-size: 0.75rem;
}
#tableSimpanan th,
#tableSimpanan td {
  padding: 5px 6px !important;
  vertical-align: middle;
}
#tableSimpanan td.col-ellipsis {
  max-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
#tableSimpanan .badge {
  font-size: 0.69rem;
  padding: 2px 6px;
}
</style>

<!-- Main Table Card -->
<div class="card">
  <div class="pot-header-bar no-print">
    <div class="pot-header-left">
      <div>
        <h3 style="margin: 0; font-size: 1.02rem;">Daftar Riwayat Simpanan Anggota</h3>
        <p style="margin: 2px 0 0 0; font-size: 0.78rem; color: var(--text-muted);">Menampilkan <strong id="simpananVisibleCount"><?= count($listSimpanan) ?></strong><span id="simpananTotalSuffix"></span> transaksi (<?= htmlspecialchars($activeFilterLabel) ?>)</p>
      </div>
      <div class="pot-header-actions">
        <input type="text" id="simpananQuickSearch" class="form-control" style="width: 210px; height: 32px; padding: 4px 10px; font-size: 0.8rem;" placeholder="Cari nama, jenis, keterangan...">
        <?php if ($canEditSp): ?>
        <button type="button" class="btn btn-primary" onclick="openModal('modalTambahSimpanan')">
          <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
          Input Simpanan
        </button>
        <?php endif; ?>
      </div>
    </div>

    <form method="GET" action="simpanan.php" id="formSimpananFilter" style="margin: 0; flex-shrink: 0;">
      <input type="hidden" name="filter_bulan" id="hidSimpananFilterBulan" value="<?= htmlspecialchars(implode(',', $filterBulanArr)) ?>">
      <div class="pot-filter-grid">
        <div>
          <div class="pot-filter-group-title">Bulan</div>
          <div class="pot-pill-grid-6">
            <?php for ($m = 1; $m <= 12; $m++):
              $isBlnOn = in_array($m, $filterBulanArr, true);
            ?>
              <button type="button" class="pot-pill-btn <?= $isBlnOn ? 'active' : '' ?>" onclick="toggleSimpananBulan(<?= $m ?>, this)">
                <?= $bulanShortMap[$m] ?>
              </button>
            <?php endfor; ?>
          </div>
        </div>
        <div>
          <div class="pot-filter-group-title">Tahun</div>
          <div class="pot-pill-col">
            <select name="filter_tahun" class="form-select" style="min-width: 88px; height: 26px; font-size: 0.76rem; padding: 2px 24px 2px 8px; border-radius: 6px; font-weight: 600;">
              <option value="semua" <?= $filterTahun === 'semua' ? 'selected' : '' ?>>Semua</option>
              <?php foreach (array_keys($availYearsSimp) as $yOpt): ?>
                <option value="<?= (int)$yOpt ?>" <?= ($filterTahun === (int)$yOpt) ? 'selected' : '' ?>><?= (int)$yOpt ?></option>
              <?php endforeach; ?>
            </select>
            <button type="submit" class="pot-pill-btn" style="color: #ffffff; border-color: #059669; background: #059669; font-weight: 700;">Oke</button>
          </div>
        </div>
      </div>
    </form>
  </div>

  <script>
  window.toggleSimpananBulan = function(blnNum, btnEl) {
    const hid = document.getElementById('hidSimpananFilterBulan');
    const cur = hid.value ? hid.value.split(',').filter(Boolean).map(Number) : [];
    const idx = cur.indexOf(blnNum);
    if (idx >= 0) {
      cur.splice(idx, 1);
      if (btnEl) btnEl.classList.remove('active');
    } else {
      cur.push(blnNum);
      if (btnEl) btnEl.classList.add('active');
    }
    cur.sort((a, b) => a - b);
    hid.value = cur.join(',');
  };
  </script>

  <div class="table-freeze-container" id="simpananFreezeContainer" style="overflow-x: hidden;">
    <table class="table table-cv" id="tableSimpanan">
      <thead>
        <tr>
          <th class="th-excel-filter" data-excel-col="tanggal" data-excel-label="Tanggal" style="width: 100px;">
            <div class="th-excel-wrap"><span>Tanggal</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg class="excel-th-icon" width="11" height="11" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="nama" data-excel-label="Nama Anggota" style="width: 23%;">
            <div class="th-excel-wrap"><span>Nama Anggota</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg class="excel-th-icon" width="11" height="11" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="jenis" data-excel-label="Jenis" style="width: 100px;">
            <div class="th-excel-wrap"><span>Jenis</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg class="excel-th-icon" width="11" height="11" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="tipe" data-excel-label="Tipe" style="width: 82px;">
            <div class="th-excel-wrap"><span>Tipe</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg class="excel-th-icon" width="11" height="11" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="nominal" data-excel-label="Nominal" style="width: 112px; text-align: right;">
            <div class="th-excel-wrap right"><span>Nominal</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg class="excel-th-icon" width="11" height="11" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="keterangan" data-excel-label="Keterangan">
            <div class="th-excel-wrap"><span>Keterangan</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg class="excel-th-icon" width="11" height="11" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <?php if ($canEditSp): ?>
          <th style="width: 68px; text-align: center;">Aksi</th>
          <?php endif; ?>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($listSimpanan)): ?>
          <tr><td colspan="<?= $canEditSp ? 7 : 6 ?>" style="text-align:center; padding:32px; color:var(--text-subtle);">Belum ada catatan transaksi simpanan.</td></tr>
        <?php else: ?>
          <tr id="simpananFilterEmptyRow" style="display: none;">
            <td colspan="<?= $canEditSp ? 7 : 6 ?>" style="text-align:center; padding:28px; color:var(--text-subtle);">Tidak ada transaksi yang cocok dengan filter / pencarian.</td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Modal Input Transaksi Simpanan -->
<div class="modal-overlay" id="modalTambahSimpanan">
  <div class="modal-card">
    <div class="modal-header">
      <h3>Input Transaksi Simpanan Baru</h3>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalTambahSimpanan')">&times;</button>
    </div>
    <form method="POST" action="simpanan.php">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="tambah_simpanan">
      <div class="modal-body">
        
        <!-- Dropdown Pilih Anggota dengan Fitur Pencarian -->
        <div class="form-group" style="position: relative;">
          <label class="form-label">Pilih Anggota Koperasi *</label>
          <input type="hidden" name="anggota_id" id="hidden_anggota_simpanan_id" required>

          <div id="simpananAnggotaTrigger" class="form-control" style="cursor: pointer; display: flex; align-items: center; justify-content: space-between; min-height: 42px; padding: 8px 12px; background: #fff; user-select: none;">
            <span id="simpananAnggotaTriggerText" style="color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">
              -- Cari & Pilih Anggota --
            </span>
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="color: var(--text-muted); flex-shrink: 0; margin-left: 8px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
          </div>

          <div id="simpananAnggotaMenu" style="display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1px solid var(--border-color); border-radius: var(--radius-sm); box-shadow: 0 10px 25px -5px rgba(0,0,0,0.1), 0 8px 10px -6px rgba(0,0,0,0.1); z-index: 1050; overflow: hidden;">
            <div style="padding: 10px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
              <div style="position: relative; display: flex; align-items: center;">
                <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="position: absolute; left: 10px; color: var(--text-muted); pointer-events: none;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                <input type="text" id="simpananAnggotaSearch" class="form-control form-control-sm" placeholder="Ketik nama atau nomor anggota..." style="padding-left: 32px; font-size: 0.84rem;" autocomplete="off">
              </div>
            </div>

            <div id="simpananAnggotaList" style="max-height: 220px; overflow-y: auto;"></div>
          </div>
        </div>

        <!-- Jenis Simpanan (Radio Button Horizontal) -->
        <div class="form-group">
          <label class="form-label" style="font-weight: 600; display: block; margin-bottom: 6px;">Jenis Simpanan *</label>
          <div class="radio-pill-group">
            <label class="radio-pill-box">
              <input type="radio" name="jenis_simpanan" value="wajib" checked>
              <span class="radio-pill-text">Simpanan Wajib (Bulanan)</span>
            </label>
            <label class="radio-pill-box">
              <input type="radio" name="jenis_simpanan" value="sukarela">
              <span class="radio-pill-text">Simpanan Manasuka</span>
            </label>
            <label class="radio-pill-box">
              <input type="radio" name="jenis_simpanan" value="pokok">
              <span class="radio-pill-text">Simpanan Pokok (Awal Masuk)</span>
            </label>
          </div>
        </div>

        <!-- Tipe Transaksi (Radio Button Horizontal) -->
        <div class="form-group">
          <label class="form-label" style="font-weight: 600; display: block; margin-bottom: 6px;">Tipe Transaksi *</label>
          <div class="radio-pill-group">
            <label class="radio-pill-box radio-pill-green">
              <input type="radio" name="tipe_transaksi" value="setor" checked>
              <span class="radio-pill-text">+ Setor Simpanan</span>
            </label>
            <label class="radio-pill-box radio-pill-red">
              <input type="radio" name="tipe_transaksi" value="tarik">
              <span class="radio-pill-text">- Penarikan Dana</span>
            </label>
          </div>
        </div>

        <div class="form-row">
          <!-- Nominal dengan Rp dan Titik Pemisah Ribuan -->
          <div class="form-col form-group">
            <label class="form-label">Nominal (Rp) *</label>
            <input type="text" name="nominal" id="input_nominal_simpanan" class="form-control" placeholder="Contoh: Rp 100.000" oninput="formatRupiahInput(this)" required style="font-weight: 700; color: var(--secondary);">
          </div>

          <!-- Tanggal Format dd/mm/yyyy dengan Pemilih Kalender -->
          <div class="form-col form-group">
            <label class="form-label">Tanggal Transaksi *</label>
            <div class="input-date-dmy" style="position: relative; display: flex; align-items: center;">
              <input type="text" name="tanggal" class="form-control date-dmy-input" value="<?= date('d/m/Y') ?>" placeholder="dd/mm/yyyy" maxlength="10" oninput="formatDmyInput(this)" required style="padding-right: 40px; font-weight: 600;">
              <button type="button" class="btn-date-picker" tabindex="-1" onclick="triggerDatePicker(this)" style="position: absolute; right: 4px; background: none; border: none; padding: 6px 8px; cursor: pointer; color: var(--text-muted); display: flex; align-items: center;" title="Buka Kalender">
                <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
              </button>
              <input type="date" class="native-date-hidden" tabindex="-1" value="<?= date('Y-m-d') ?>" onchange="syncNativeToDmy(this)" style="position: absolute; right: 0; bottom: 0; width: 0; height: 0; opacity: 0; border: none; pointer-events: none;">
            </div>
          </div>
        </div>

        <!-- Keterangan -->
        <div class="form-group">
          <label class="form-label">Keterangan</label>
          <input type="text" name="keterangan" class="form-control" placeholder="Masukkan keterangan...">
        </div>

      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalTambahSimpanan')">Batal</button>
        <button type="submit" class="btn btn-primary">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
          Simpan Transaksi
        </button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Edit Transaksi Simpanan (Dinamis: Form Potongan vs Form Kas SP) -->
<div class="modal-overlay" id="modalEditSimpanan">
  <div class="modal-card">
    <div class="modal-header">
      <div style="display: flex; align-items: center; gap: 8px;">
        <span style="display: flex; align-items: center; justify-content: center; width: 32px; height: 32px; border-radius: 50%; background: #ecfdf5; color: var(--primary);">
          <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
        </span>
        <h3 id="edit_simpanan_modal_title" style="margin: 0;">Edit Transaksi Simpanan</h3>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalEditSimpanan')">&times;</button>
    </div>
    <form method="POST" action="simpanan.php">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="edit_simpanan">
      <input type="hidden" name="simpanan_id" id="edit_simpanan_id">
      <input type="hidden" name="anggota_id" id="edit_simpanan_anggota_id" required>
      <input type="hidden" name="is_potongan_mode" id="edit_simpanan_is_potongan" value="0">
      <div class="modal-body">
        
        <!-- Pilih / Ubah Anggota Koperasi (Searchable + Keyboard Arrow & Enter) -->
        <div class="form-group" style="position: relative;">
          <label class="form-label">Pilih / Ubah Anggota Koperasi *</label>
          <div id="editSimpananAnggotaTrigger" class="form-control" style="cursor: pointer; display: flex; align-items: center; justify-content: space-between; min-height: 42px; padding: 8px 12px; background: #fff; user-select: none;">
            <span id="editSimpananAnggotaTriggerText" style="color: var(--secondary); font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">
              -- Cari & Pilih Anggota --
            </span>
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="color: var(--text-muted); flex-shrink: 0; margin-left: 8px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
          </div>

          <div id="editSimpananAnggotaMenu" style="display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1px solid var(--border-color); border-radius: var(--radius-sm); box-shadow: 0 10px 25px -5px rgba(0,0,0,0.12); z-index: 1050; overflow: hidden;">
            <div style="padding: 10px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
              <div style="position: relative; display: flex; align-items: center;">
                <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="position: absolute; left: 10px; color: var(--text-muted); pointer-events: none;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                <input type="text" id="editSimpananAnggotaSearch" class="form-control form-control-sm" placeholder="Ketik nama atau nomor anggota..." style="padding-left: 32px; font-size: 0.84rem;" autocomplete="off">
              </div>
            </div>
            <div id="editSimpananAnggotaList" style="max-height: 220px; overflow-y: auto;"></div>
          </div>
        </div>

        <!-- Jenis Simpanan (Radio Horizontal) -->
        <div class="form-group">
          <label class="form-label" style="font-weight: 600; display: block; margin-bottom: 6px;">Jenis Simpanan *</label>
          <div class="radio-pill-group">
            <label class="radio-pill-box">
              <input type="radio" name="jenis_simpanan" value="wajib" id="edit_js_wajib">
              <span class="radio-pill-text">Simpanan Wajib (Bulanan)</span>
            </label>
            <label class="radio-pill-box">
              <input type="radio" name="jenis_simpanan" value="sukarela" id="edit_js_sukarela">
              <span class="radio-pill-text">Simpanan Manasuka</span>
            </label>
            <label class="radio-pill-box">
              <input type="radio" name="jenis_simpanan" value="pokok" id="edit_js_pokok">
              <span class="radio-pill-text">Simpanan Pokok (Awal Masuk)</span>
            </label>
          </div>
        </div>

        <!-- Tipe Transaksi (Hanya tampil pada mode Kas SP) -->
        <div class="form-group" id="edit_simpanan_tipe_group">
          <label class="form-label" style="font-weight: 600; display: block; margin-bottom: 6px;">Tipe Transaksi *</label>
          <div class="radio-pill-group">
            <label class="radio-pill-box radio-pill-green">
              <input type="radio" name="tipe_transaksi" value="setor" id="edit_tt_setor">
              <span class="radio-pill-text">+ Setor Simpanan</span>
            </label>
            <label class="radio-pill-box radio-pill-red">
              <input type="radio" name="tipe_transaksi" value="tarik" id="edit_tt_tarik">
              <span class="radio-pill-text">- Penarikan Dana</span>
            </label>
          </div>
        </div>

        <div class="form-row">
          <!-- Nominal dengan Rp dan Titik Pemisah Ribuan -->
          <div class="form-col form-group">
            <label class="form-label">Nominal (Rp) *</label>
            <input type="text" name="nominal" id="edit_simpanan_nominal" class="form-control" placeholder="Contoh: Rp 100.000" oninput="formatRupiahInput(this)" required style="font-weight: 700; color: var(--secondary);">
          </div>

          <!-- Tanggal Format dd/mm/yyyy dengan Pemilih Kalender -->
          <div class="form-col form-group">
            <label class="form-label">Tanggal Transaksi *</label>
            <div class="input-date-dmy" style="position: relative; display: flex; align-items: center;">
              <input type="text" name="tanggal" id="edit_simpanan_tanggal" class="form-control date-dmy-input" placeholder="dd/mm/yyyy" maxlength="10" oninput="formatDmyInput(this)" required style="padding-right: 40px; font-weight: 600;">
              <button type="button" class="btn-date-picker" tabindex="-1" onclick="triggerDatePicker(this)" style="position: absolute; right: 4px; background: none; border: none; padding: 6px 8px; cursor: pointer; color: var(--text-muted); display: flex; align-items: center;" title="Buka Kalender">
                <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
              </button>
              <input type="date" id="edit_simpanan_native_date" class="native-date-hidden" tabindex="-1" onchange="syncNativeToDmy(this)" style="position: absolute; right: 0; bottom: 0; width: 0; height: 0; opacity: 0; border: none; pointer-events: none;">
            </div>
          </div>
        </div>

        <!-- Keterangan (Mode Kas SP) -->
        <div class="form-group" id="edit_simpanan_ket_sp_group">
          <label class="form-label">Keterangan</label>
          <input type="text" name="keterangan" id="edit_simpanan_keterangan" class="form-control" placeholder="Masukkan keterangan...">
        </div>

        <!-- Keterangan (Mode Potongan: Gaji / TPP + Bulan & Tahun) -->
        <div id="edit_simpanan_potongan_block" style="display: none;">
          <div class="form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 6px;">Keterangan *</label>
            <div class="radio-pill-group">
              <label class="radio-pill-box">
                <input type="radio" name="pot_metode" value="Gaji" id="edit_simp_pot_gaji" checked>
                <span class="radio-pill-text">Gaji</span>
              </label>
              <label class="radio-pill-box">
                <input type="radio" name="pot_metode" value="TPP" id="edit_simp_pot_tpp">
                <span class="radio-pill-text">TPP</span>
              </label>
            </div>
          </div>
          <div class="form-row">
            <div class="form-col form-group" style="margin-bottom: 4px;">
              <label class="form-label">Bulan (1–12) *</label>
              <input type="number" name="pot_bulan" id="edit_simp_pot_bulan" class="form-control" min="1" max="12" value="<?= (int)date('n') ?>">
            </div>
            <div class="form-col form-group" style="margin-bottom: 4px;">
              <label class="form-label">Tahun *</label>
              <input type="number" name="pot_tahun" id="edit_simp_pot_tahun" class="form-control" min="2000" max="2100" value="<?= (int)date('Y') ?>">
            </div>
          </div>
        </div>

      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalEditSimpanan')">Batal</button>
        <button type="submit" class="btn btn-primary">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
          Simpan Perubahan
        </button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Konfirmasi Hapus Transaksi Simpanan (Rapi & Modern) -->
<div class="modal-overlay" id="modalHapusSimpanan">
  <div class="modal-card" style="max-width: 460px;">
    <div class="modal-header">
      <div style="display: flex; align-items: center; gap: 10px;">
        <span style="display: flex; align-items: center; justify-content: center; width: 34px; height: 34px; border-radius: 50%; background: #fee2e2; color: var(--danger);">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
        </span>
        <h3 style="margin: 0; color: var(--danger); font-size: 1.1rem;">Hapus Transaksi Simpanan</h3>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalHapusSimpanan')">&times;</button>
    </div>
    <form method="POST" action="simpanan.php">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="hapus_simpanan">
      <input type="hidden" name="simpanan_id" id="hapus_simpanan_id">
      <div class="modal-body">
        <p style="font-size: 0.95rem; color: var(--secondary); margin-bottom: 12px; line-height: 1.5;">
          Yakin ingin menghapus transaksi simpanan <strong id="hapus_simpanan_nominal" style="color: var(--danger);"></strong> milik <strong id="hapus_simpanan_nama"></strong>?
        </p>
        <div style="background-color: #fff7ed; border: 1px solid #ffedd5; border-radius: var(--radius-sm); padding: 12px; font-size: 0.82rem; color: #9a3412; line-height: 1.5;">
          ℹ️ Saldo anggota dan rekap kas terkait akan otomatis disesuaikan secara real-time.
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalHapusSimpanan')">Batal</button>
        <button type="submit" class="btn btn-danger">
          <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
          Ya, Hapus Transaksi
        </button>
      </div>
    </form>
  </div>
</div>

<style>
/* Styling Radio Pill Horizontal yang Rapi */
.radio-pill-group {
  display: flex;
  flex-wrap: wrap;
  gap: 8px;
  align-items: center;
  margin-top: 4px;
}
.radio-pill-box {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  padding: 7px 12px;
  background: #ffffff;
  border: 1.5px solid var(--border-color);
  border-radius: var(--radius-sm);
  cursor: pointer;
  user-select: none;
  transition: all 0.15s ease;
  font-size: 0.84rem;
  font-weight: 500;
  color: var(--secondary);
}
.radio-pill-box:hover {
  border-color: var(--primary);
  background: #f8fafc;
}
.radio-pill-box input[type="radio"] {
  width: 15px;
  height: 15px;
  cursor: pointer;
  accent-color: var(--primary);
  margin: 0;
}
.radio-pill-box:has(input[type="radio"]:checked) {
  border-color: var(--primary);
  background: #ecfdf5;
  color: #065f46;
  font-weight: 700;
  box-shadow: 0 1px 3px rgba(5, 150, 105, 0.15);
}
.radio-pill-box.radio-pill-red:has(input[type="radio"]:checked) {
  border-color: #ef4444;
  background: #fef2f2;
  color: #991b1b;
  box-shadow: 0 1px 3px rgba(239, 68, 68, 0.15);
}
.radio-pill-box.radio-pill-red input[type="radio"] {
  accent-color: #ef4444;
}
</style>

<script>
const SIMP_ANGGOTA_AKTIF = <?= json_encode(array_map(fn($a) => ['id'=>(int)$a['id'],'no'=>$a['no_anggota'],'nama'=>$a['nama']], $daftarAnggota), JSON_UNESCAPED_UNICODE) ?>;
const SIMP_SEMUA_ANGGOTA = <?= json_encode(array_map(fn($a) => ['id'=>(int)$a['id'],'no'=>$a['no_anggota'],'nama'=>$a['nama']], $semuaAnggota), JSON_UNESCAPED_UNICODE) ?>;
let editSimpAnggotaDD = null;

document.addEventListener('DOMContentLoaded', function() {
  const renderAnggotaOpt = (it, esc) => `<div style="font-weight:700;color:var(--secondary);font-size:0.88rem;">${esc(it.nama)}</div><div style="font-size:0.75rem;color:var(--text-muted);margin-top:2px;">No. Anggota: <strong style="color:var(--primary);">${esc(it.no)}</strong></div>`;

  if (typeof initDynamicSearchDropdown === 'function') {
    initDynamicSearchDropdown({
      triggerId: 'simpananAnggotaTrigger',
      menuId: 'simpananAnggotaMenu',
      searchId: 'simpananAnggotaSearch',
      listId: 'simpananAnggotaList',
      itemClass: 'simpanan-anggota-opt',
      clearLabel: '-- Batalkan Pilihan --',
      emptyText: 'Tidak ada anggota yang cocok dengan pencarian.',
      items: SIMP_ANGGOTA_AKTIF,
      renderItem: renderAnggotaOpt,
      onPick: (it) => {
        const hid = document.getElementById('hidden_anggota_simpanan_id');
        const txt = document.getElementById('simpananAnggotaTriggerText');
        if (it) {
          hid.value = it.id;
          txt.innerHTML = '<strong>' + it.no + '</strong> - ' + it.nama;
          txt.style.color = 'var(--secondary)';
        } else {
          hid.value = '';
          txt.textContent = '-- Cari & Pilih Anggota --';
          txt.style.color = 'var(--text-muted)';
        }
      }
    });

    editSimpAnggotaDD = initDynamicSearchDropdown({
      triggerId: 'editSimpananAnggotaTrigger',
      menuId: 'editSimpananAnggotaMenu',
      searchId: 'editSimpananAnggotaSearch',
      listId: 'editSimpananAnggotaList',
      itemClass: 'edit-simpanan-anggota-opt',
      emptyText: 'Tidak ada anggota yang cocok dengan pencarian.',
      items: SIMP_SEMUA_ANGGOTA,
      renderItem: renderAnggotaOpt,
      onPick: (it) => {
        if (!it) return;
        document.getElementById('edit_simpanan_anggota_id').value = it.id;
        document.getElementById('editSimpananAnggotaTriggerText').innerHTML = '<strong>' + it.no + '</strong> - ' + it.nama;
      }
    });
  }

  // Event delegation tunggal untuk aksi Edit & Hapus di 3.700+ baris
  const tbodySimp = document.querySelector('#tableSimpanan tbody');
  if (tbodySimp) {
    tbodySimp.addEventListener('click', function(e) {
      const btn = e.target.closest('button[data-act]');
      if (!btn) return;
      const tr = btn.closest('tr[data-id]');
      if (!tr) return;
      const id = parseInt(tr.getAttribute('data-id'), 10);
      const act = btn.getAttribute('data-act');
      if (act === 'edit') {
        fetch('ajax_detail.php?type=edit_simpanan&id=' + id)
          .then(r => r.json())
          .then(d => { if (d && !d.error) openEditSimpanan(d); else showAppAlert(d?.error || 'Gagal memuat data simpanan.'); })
          .catch(() => showAppAlert('Gagal memuat data simpanan.'));
      } else if (act === 'del') {
        const nama = tr.getAttribute('data-nama') || '';
        const nom = parseFloat(tr.getAttribute('data-nominal')) || 0;
        const rp = (nom < 0 ? '-Rp ' : 'Rp ') + Math.round(Math.abs(nom)).toLocaleString('id-ID');
        openHapusSimpanan(id, nama, rp);
      }
    });
  }

  <?php if ($canEditSp && isset($_GET['action']) && $_GET['action'] === 'tambah'): ?>
    openModal('modalTambahSimpanan');
  <?php endif; ?>
});

// Buka Modal Edit Simpanan dengan Isi Data Terpilih
function openEditSimpanan(d) {
  document.getElementById('edit_simpanan_id').value = d.id;
  document.getElementById('edit_simpanan_anggota_id').value = d.anggota_id;
  const editTxt = document.getElementById('editSimpananAnggotaTriggerText');
  if (editTxt) {
    editTxt.innerHTML = '<strong>' + d.no_anggota + '</strong> - ' + d.nama_anggota;
  }
  if (editSimpAnggotaDD) editSimpAnggotaDD.setSelected(d.anggota_id);
  
  // Set Jenis Simpanan
  const jsRadios = document.querySelectorAll('input[name="jenis_simpanan"][id^="edit_js_"]');
  jsRadios.forEach(r => { r.checked = (r.value === d.jenis_simpanan); });
  
  // Set Tipe Transaksi
  const ttRadios = document.querySelectorAll('input[name="tipe_transaksi"][id^="edit_tt_"]');
  ttRadios.forEach(r => { r.checked = (r.value === d.tipe_transaksi); });
  
  // Set Nominal
  document.getElementById('edit_simpanan_nominal').value = 'Rp ' + d.nominal_formatted;
  
  // Set Tanggal
  document.getElementById('edit_simpanan_tanggal').value = d.tanggal;
  if (d.tanggal_ymd) {
    document.getElementById('edit_simpanan_native_date').value = d.tanggal_ymd;
  }
  
  // Deteksi apakah berasal dari Potongan (Gaji / TPP) atau Kas SP
  const ketRaw = String(d.keterangan || '').trim();
  const isPot = (d.tipe_transaksi === 'setor') && /\b(gaji|tpp)\b/i.test(ketRaw);
  document.getElementById('edit_simpanan_is_potongan').value = isPot ? '1' : '0';
  document.getElementById('edit_simpanan_modal_title').textContent = isPot ? 'Edit Potongan Simpanan Anggota' : 'Edit Transaksi Simpanan';
  document.getElementById('edit_simpanan_tipe_group').style.display = isPot ? 'none' : '';
  document.getElementById('edit_simpanan_ket_sp_group').style.display = isPot ? 'none' : '';
  document.getElementById('edit_simpanan_potongan_block').style.display = isPot ? '' : 'none';

  const inpBulan = document.getElementById('edit_simp_pot_bulan');
  const inpTahun = document.getElementById('edit_simp_pot_tahun');
  if (isPot) {
    const metode = /tpp/i.test(ketRaw) ? 'TPP' : 'Gaji';
    document.getElementById('edit_simp_pot_gaji').checked = (metode !== 'TPP');
    document.getElementById('edit_simp_pot_tpp').checked = (metode === 'TPP');
    const blnMap = {januari:1,februari:2,maret:3,april:4,mei:5,juni:6,juli:7,agustus:8,september:9,oktober:10,november:11,desember:12};
    let bln = d.tanggal_ymd ? parseInt(d.tanggal_ymd.slice(5, 7), 10) : (new Date().getMonth() + 1);
    let thn = d.tanggal_ymd ? parseInt(d.tanggal_ymd.slice(0, 4), 10) : new Date().getFullYear();
    const m = ketRaw.match(/(januari|februari|maret|april|mei|juni|juli|agustus|september|oktober|november|desember)\s+(\d{4})/i);
    if (m) { bln = blnMap[m[1].toLowerCase()] || bln; thn = parseInt(m[2], 10) || thn; }
    inpBulan.value = bln;
    inpTahun.value = thn;
    inpBulan.required = true;
    inpTahun.required = true;
  } else {
    inpBulan.required = false;
    inpTahun.required = false;
    const editKet = document.getElementById('edit_simpanan_keterangan');
    if (editKet) {
      editKet.value = (ketRaw && ketRaw.toLowerCase() !== 'langsung') ? ketRaw : '';
    }
  }
  
  openModal('modalEditSimpanan');
}

// Buka Modal Hapus Simpanan (Rapi & Modern)
function openHapusSimpanan(id, nama, nominal) {
  document.getElementById('hapus_simpanan_id').value = id;
  document.getElementById('hapus_simpanan_nama').textContent = nama;
  document.getElementById('hapus_simpanan_nominal').textContent = nominal;
  openModal('modalHapusSimpanan');
}

<?php
$simpCompactRows = [];
foreach ($listSimpanan as $s) {
    $resAg = resolve_anggota_by_date($s['anggota_id'] ?? 0, $s['tanggal'] ?? '', $s['nama_anggota'] ?? '', $s['no_anggota'] ?? '');
    $jDisp = ($s['jenis_simpanan'] === 'sukarela' || $s['jenis_simpanan'] === 'manasuka') ? 'Manasuka' : ucfirst($s['jenis_simpanan']);
    $tDisp = ucfirst($s['tipe_transaksi']);
    $kRaw = trim($s['keterangan'] ?? '');
    $kFlt = ($kRaw !== '' && strcasecmp($kRaw, 'Langsung') !== 0) ? $kRaw : '-';
    $simpCompactRows[] = [
        'id' => (int)$s['id'],
        't'  => date('d/m/Y', strtotime($s['tanggal'])),
        'y'  => $s['tanggal'],
        'nm' => $resAg['nama'],
        'j'  => $jDisp,
        'tp' => $tDisp,
        'st' => ($s['tipe_transaksi'] === 'setor') ? 1 : 0,
        'n'  => round((float)$s['nominal']),
        'k'  => $kFlt
    ];
}
?>
const SIMP_TABLE_DATA = <?= json_encode($simpCompactRows, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
const SIMP_CAN_EDIT = <?= $canEditSp ? 'true' : 'false' ?>;

document.addEventListener('DOMContentLoaded', function() {
  if (typeof initExcelTableFilter === 'function' && SIMP_TABLE_DATA.length) {
    const escH = s => String(s == null ? '' : s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    const fmtN = n => Math.round(Number(n) || 0).toLocaleString('id-ID');
    initExcelTableFilter({
      tableId: 'tableSimpanan',
      data: SIMP_TABLE_DATA,
      chunkSize: 120,
      emptyRowId: 'simpananFilterEmptyRow',
      quickSearchId: 'simpananQuickSearch',
      visibleCountId: 'simpananVisibleCount',
      totalSuffixId: 'simpananTotalSuffix',
      freezeContainerId: 'simpananFreezeContainer',
      columns: {
        tanggal: { label: 'Tanggal', type: 'date' },
        nama: { label: 'Nama Anggota', type: 'text' },
        jenis: { label: 'Jenis', type: 'text' },
        tipe: { label: 'Tipe', type: 'text' },
        nominal: { label: 'Nominal', type: 'number' },
        keterangan: { label: 'Keterangan', type: 'text' }
      },
      getColVal: (r, col) => col === 'tanggal' ? r.t : (col === 'nama' ? r.nm : (col === 'jenis' ? r.j : (col === 'tipe' ? r.tp : (col === 'nominal' ? String(r.n) : r.k)))),
      getDateYmd: (r) => r.y,
      getSearchText: (r) => `${r.t} ${r.nm} ${r.j} ${r.tp} ${r.n} ${r.k}`,
      renderRow: (r) => {
        let ketHtml;
        if (r.k === 'TF') ketHtml = '<span class="badge badge-info fw-7">TF</span>';
        else if (r.k === 'Gaji') ketHtml = '<span class="badge fw-7" style="background:#8b5cf6;color:#fff">Gaji</span>';
        else if (r.k === 'TPP') ketHtml = '<span class="badge badge-warning fw-7">TPP</span>';
        else if (r.k !== '-') ketHtml = `<span class="c-mut">${escH(r.k)}</span>`;
        else ketHtml = '<span style="color:var(--text-subtle)">-</span>';
        const actTd = SIMP_CAN_EDIT
          ? '<td class="tc nw"><div class="act-grp-xs"><button type="button" class="btn btn-outline btn-sm btn-act-edit" data-act="edit" title="Edit Transaksi"><svg class="ico-xs"><use href="#i-edit"/></svg></button><button type="button" class="btn btn-outline btn-sm btn-act-del" data-act="del" title="Hapus Transaksi"><svg class="ico-xs"><use href="#i-del"/></svg></button></div></td>'
          : '';
        return `<tr data-excel-row data-id="${r.id}" data-tanggal="${r.t}" data-tanggal-ymd="${r.y}" data-nama="${escH(r.nm)}" data-jenis="${escH(r.j)}" data-tipe="${r.tp}" data-nominal="${r.n}" data-keterangan="${escH(r.k)}"><td class="nw">${r.t}</td><td class="col-ellipsis fw-6 c-sec" title="${escH(r.nm)}">${escH(r.nm)}</td><td class="nw"><span class="badge badge-info">${escH(r.j)}</span></td><td class="nw"><span class="badge ${r.st ? 'badge-success' : 'badge-danger'}">${r.tp}</span></td><td class="table-amount nw ${r.st ? 'text-green' : 'text-red'}">${r.st ? '+' : '-'} ${fmtN(r.n)}</td><td class="col-ellipsis" title="${escH(r.k)}">${ketHtml}</td>${actTd}</tr>`;
      }
    });
  }
});

<?php if (isset($_GET['edit_id']) && (int)$_GET['edit_id'] > 0):
  $autoEditSimp = $db->prepare("
      SELECT s.*, a.no_anggota, a.nama AS nama_anggota
      FROM simpanan s
      JOIN anggota a ON a.id = s.anggota_id
      WHERE s.id = ?
  ");
  $autoEditSimp->execute([(int)$_GET['edit_id']]);
  $se = $autoEditSimp->fetch(PDO::FETCH_ASSOC);
  if ($se):
    $seJson = [
        'id' => (int)$se['id'],
        'anggota_id' => (int)$se['anggota_id'],
        'no_anggota' => $se['no_anggota'],
        'nama_anggota' => $se['nama_anggota'],
        'jenis_simpanan' => $se['jenis_simpanan'],
        'tipe_transaksi' => $se['tipe_transaksi'],
        'nominal_formatted' => nominal($se['nominal']),
        'tanggal' => date('d/m/Y', strtotime($se['tanggal'])),
        'tanggal_ymd' => $se['tanggal'],
        'keterangan' => $se['keterangan'] ?? ''
    ];
?>
document.addEventListener('DOMContentLoaded', function() {
  openEditSimpanan(<?= json_encode($seJson, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>);
});
<?php endif; endif; ?>
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
