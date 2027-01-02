<?php
/**
 * Halaman Bayar Angsuran Pinjaman - Admin Koperasi Gatra Teknika
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/helper.php';
require_admin();

$canEditSp = can_edit('transaksi_sp');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_can_edit('transaksi_sp', 'angsuran.php');
}

$currentUser = current_user();

// 1. Handle Input Pembayaran Angsuran
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'bayar_angsuran') {
    $pinjaman_id = (int)$_POST['pinjaman_id'];
    $angsuran_ke = (int)$_POST['angsuran_ke'];

    // Bersihkan format nominal rupiah jika mengandung Rp atau titik ribuan
    $rawPokok = str_replace(['Rp', '.', ' '], '', $_POST['angsuran_pokok'] ?? '0');
    $rawPokok = str_replace(',', '.', $rawPokok);
    $angsuran_pokok = (float)$rawPokok;

    $rawBunga = str_replace(['Rp', '.', ' '], '', $_POST['angsuran_bunga'] ?? '0');
    $rawBunga = str_replace(',', '.', $rawBunga);
    $angsuran_bunga = (float)$rawBunga;

    $rawBayar = str_replace(['Rp', '.', ' '], '', $_POST['jumlah_bayar'] ?? '0');
    $rawBayar = str_replace(',', '.', $rawBayar);
    $jumlah_bayar = (float)$rawBayar;

    // Jika jumlah_bayar belum terisi, otomatis jumlahkan pokok + bunga
    if ($jumlah_bayar <= 0) {
        $jumlah_bayar = $angsuran_pokok + $angsuran_bunga;
    }

    $denda = 0; // Denda ditiadakan sesuai instruksi
    $tanggal_bayar = parse_dmy_to_ymd($_POST['tanggal_bayar'] ?? '');
    reject_if_period_locked($tanggal_bayar, 'angsuran.php');
    $keterangan = trim($_POST['keterangan'] ?? '');
    $petugas = $currentUser['nama_lengkap'];

    if ($pinjaman_id > 0 && $jumlah_bayar > 0) {
        $urutanInput = get_next_urutan_input($db);
        $stmt = $db->prepare("INSERT INTO angsuran (pinjaman_id, angsuran_ke, jumlah_bayar, angsuran_pokok, angsuran_bunga, denda, tanggal_bayar, petugas, keterangan, urutan_input) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
        $stmt->execute([$pinjaman_id, $angsuran_ke, $jumlah_bayar, $angsuran_pokok, $angsuran_bunga, $denda, $tanggal_bayar, $petugas, $keterangan, $urutanInput]);

        // Cek apakah pinjaman sudah lunas berdasarkan pokok terbayar >= plafon
        $stmtCheck = $db->prepare("
            SELECT p.jumlah_pinjaman, COALESCE(SUM(a.angsuran_pokok), 0) AS pokok_dibayar
            FROM pinjaman p
            LEFT JOIN angsuran a ON p.id = a.pinjaman_id
            WHERE p.id = ?
            GROUP BY p.id
        ");
        $stmtCheck->execute([$pinjaman_id]);
        $checkData = $stmtCheck->fetch();

        if ($checkData && (float)$checkData['pokok_dibayar'] >= (float)$checkData['jumlah_pinjaman'] - 0.5) {
            $db->prepare("UPDATE pinjaman SET status = 'lunas' WHERE id = ?")->execute([$pinjaman_id]);
            set_flash('success', "Pembayaran angsuran ke-$angsuran_ke berhasil disimpan. Pinjaman dinyatakan LUNAS!");
        } else {
            set_flash('success', "Pembayaran angsuran ke-$angsuran_ke sebesar " . rupiah($jumlah_bayar) . " berhasil dicatat.");
        }
    } else {
        set_flash('error', 'Silakan pilih pinjaman dan periksa nominal pembayaran.');
    }
    redirect('angsuran.php');
}

// 2. Handle Edit Pembayaran Angsuran
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit_angsuran') {
    $angsuran_id = (int)($_POST['angsuran_id'] ?? 0);
    $new_pinjaman_id = (int)($_POST['pinjaman_id'] ?? 0);
    $angsuran_ke = (int)($_POST['angsuran_ke'] ?? 1);

    $rawPokok = str_replace(['Rp', '.', ' '], '', $_POST['angsuran_pokok'] ?? '0');
    $rawPokok = str_replace(',', '.', $rawPokok);
    $angsuran_pokok = (float)$rawPokok;

    $rawBunga = str_replace(['Rp', '.', ' '], '', $_POST['angsuran_bunga'] ?? '0');
    $rawBunga = str_replace(',', '.', $rawBunga);
    $angsuran_bunga = (float)$rawBunga;

    $rawBayar = str_replace(['Rp', '.', ' '], '', $_POST['jumlah_bayar'] ?? '0');
    $rawBayar = str_replace(',', '.', $rawBayar);
    $jumlah_bayar = (float)$rawBayar;
    if ($jumlah_bayar <= 0) {
        $jumlah_bayar = $angsuran_pokok + $angsuran_bunga;
    }

    $tanggal_bayar = parse_dmy_to_ymd($_POST['tanggal_bayar'] ?? '');
    $keterangan = trim($_POST['keterangan'] ?? '');

    if ($angsuran_id > 0 && $jumlah_bayar > 0) {
        $stmtCek = $db->prepare("SELECT pinjaman_id, tanggal_bayar FROM angsuran WHERE id = ?");
        $stmtCek->execute([$angsuran_id]);
        $oldRow = $stmtCek->fetch(PDO::FETCH_ASSOC);
        reject_if_period_locked([$oldRow['tanggal_bayar'] ?? '', $tanggal_bayar], 'angsuran.php');
        $oldPinjId = (int)($oldRow['pinjaman_id'] ?? 0);
        $targetPinjId = ($new_pinjaman_id > 0) ? $new_pinjaman_id : $oldPinjId;

        $stmt = $db->prepare("UPDATE angsuran SET 
            pinjaman_id = ?,
            angsuran_ke = ?, 
            jumlah_bayar = ?, 
            angsuran_pokok = ?, 
            angsuran_bunga = ?, 
            tanggal_bayar = ?, 
            keterangan = ? 
            WHERE id = ?");
        $stmt->execute([
            $targetPinjId,
            $angsuran_ke,
            $jumlah_bayar,
            $angsuran_pokok,
            $angsuran_bunga,
            $tanggal_bayar,
            $keterangan,
            $angsuran_id
        ]);

        // Cek ulang status lunas / berjalan untuk pinjaman lama maupun baru
        foreach (array_unique(array_filter([$oldPinjId, $targetPinjId])) as $chkPinjId) {
            $stmtCheck = $db->prepare("
                SELECT p.jumlah_pinjaman, COALESCE(SUM(a.angsuran_pokok), 0) AS pokok_dibayar
                FROM pinjaman p
                LEFT JOIN angsuran a ON p.id = a.pinjaman_id
                WHERE p.id = ?
                GROUP BY p.id
            ");
            $stmtCheck->execute([$chkPinjId]);
            $checkData = $stmtCheck->fetch();

            if ($checkData && (float)$checkData['pokok_dibayar'] >= (float)$checkData['jumlah_pinjaman'] - 0.5) {
                $db->prepare("UPDATE pinjaman SET status = 'lunas' WHERE id = ?")->execute([$chkPinjId]);
            } else {
                $db->prepare("UPDATE pinjaman SET status = 'berjalan' WHERE id = ?")->execute([$chkPinjId]);
            }
        }

        set_flash('success', "Data pembayaran angsuran ke-$angsuran_ke berhasil diperbarui.");
    } else {
        set_flash('error', 'Data angsuran tidak valid atau nominal belum diisi.');
    }
    redirect('angsuran.php');
}

// 3. Handle Hapus Pembayaran Angsuran
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'hapus_angsuran') {
    $angsuranId = (int)($_POST['angsuran_id'] ?? 0);
    if ($angsuranId > 0) {
        $stmtCek = $db->prepare("SELECT pinjaman_id, tanggal_bayar FROM angsuran WHERE id = ?");
        $stmtCek->execute([$angsuranId]);
        $oldRow = $stmtCek->fetch(PDO::FETCH_ASSOC);
        if ($oldRow) {
            reject_if_period_locked($oldRow['tanggal_bayar'], 'angsuran.php');
        }
        $pinjId = $oldRow['pinjaman_id'] ?? null;

        $db->prepare("DELETE FROM angsuran WHERE id = ?")->execute([$angsuranId]);

        // Cek kembali status pinjaman jika sebelumnya lunas
        if ($pinjId) {
            $stmtCheck = $db->prepare("
                SELECT p.jumlah_pinjaman, COALESCE(SUM(a.angsuran_pokok), 0) AS pokok_dibayar
                FROM pinjaman p
                LEFT JOIN angsuran a ON p.id = a.pinjaman_id
                WHERE p.id = ?
                GROUP BY p.id
            ");
            $stmtCheck->execute([$pinjId]);
            $checkData = $stmtCheck->fetch();
            if ($checkData && (float)$checkData['pokok_dibayar'] < (float)$checkData['jumlah_pinjaman'] - 0.5) {
                $db->prepare("UPDATE pinjaman SET status = 'berjalan' WHERE id = ?")->execute([$pinjId]);
            }
        }
        set_flash('success', 'Catatan pembayaran angsuran berhasil dihapus dan status tagihan telah disesuaikan.');
    } else {
        set_flash('error', 'ID angsuran tidak valid.');
    }
    redirect('angsuran.php');
}

// Ambil daftar pinjaman berjalan untuk form
$pinjamanBerjalan = $db->query("
    SELECT p.*, a.nama as nama_anggota, a.no_anggota,
           COALESCE(SUM(ag.jumlah_bayar), 0) as total_dibayar,
           COALESCE(SUM(ag.angsuran_pokok), 0) as pokok_dibayar,
           COUNT(ag.id) as kali_angsuran
    FROM pinjaman p
    JOIN anggota a ON p.anggota_id = a.id
    LEFT JOIN angsuran ag ON p.id = ag.pinjaman_id
    WHERE p.status = 'berjalan'
    GROUP BY p.id
    ORDER BY p.id DESC
")->fetchAll();

// Ambil daftar seluruh pinjaman untuk opsi ubah pinjaman pada modal edit angsuran
$semuaPinjamanAngsuran = $db->query("
    SELECT p.*, a.nama as nama_anggota, a.no_anggota
    FROM pinjaman p
    JOIN anggota a ON p.anggota_id = a.id
    ORDER BY p.id DESC
")->fetchAll();

// Jika ada parameter GET pinjaman_id
$selectedPinjamanId = (int)($_GET['pinjaman_id'] ?? 0);
$selectedPinjaman = null;
if ($selectedPinjamanId > 0) {
    foreach ($pinjamanBerjalan as $pb) {
        if ($pb['id'] === $selectedPinjamanId) {
            $selectedPinjaman = $pb;
            break;
        }
    }
}

// Filter Bulan & Tahun (Default = Tahun Buku Aktif, persist di Cookie + Session — tahan ganti halaman & logout)
$tahunBukuAktif = get_tahun_buku_aktif();
$bulanShortMap = [1=>'Jan',2=>'Feb',3=>'Mar',4=>'Apr',5=>'Mei',6=>'Jun',7=>'Jul',8=>'Ags',9=>'Sep',10=>'Okt',11=>'Nov',12=>'Des'];

if (isset($_GET['reset_filter'])) {
    clear_period_filter('angsuran');
    redirect('angsuran.php');
}
if (isset($_GET['filter_bulan']) || isset($_GET['filter_tahun'])) {
    $rawBlnIn = $_GET['filter_bulan'] ?? '';
    save_period_filter('angsuran', [
        'bulan' => is_array($rawBlnIn) ? implode(',', $rawBlnIn) : (string)$rawBlnIn,
        'tahun' => $_GET['filter_tahun'] ?? (string)$tahunBukuAktif
    ]);
} else {
    $savedAngsFlt = get_saved_period_filter('angsuran');
    if (empty($savedAngsFlt)) {
        $oldAngsFlt = get_saved_period_filter('angsuran_tahun');
        if (!empty($oldAngsFlt)) $savedAngsFlt = ['bulan' => '', 'tahun' => $oldAngsFlt['tahun'] ?? (string)$tahunBukuAktif];
    }
    if (!empty($savedAngsFlt)) {
        $_GET['filter_bulan'] = $savedAngsFlt['bulan'] ?? '';
        $_GET['filter_tahun'] = $savedAngsFlt['tahun'] ?? (string)$tahunBukuAktif;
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

$availYearsAngs = [$tahunBukuAktif => true, (int)date('Y') => true];
foreach ($db->query("SELECT DISTINCT SUBSTR(CAST(tanggal_bayar AS CHAR(10)), 1, 4) FROM angsuran")->fetchAll(PDO::FETCH_COLUMN) as $ya) {
    $yi = (int)$ya;
    if ($yi >= 2000 && $yi <= 2100) $availYearsAngs[$yi] = true;
}
krsort($availYearsAngs);

// Riwayat Angsuran sesuai filter bulan & tahun
if ($filterTahun !== 'semua') {
    $stmtListAngs = $db->prepare("
        SELECT a.*, p.no_pinjaman, p.anggota_id, ag.nama as nama_anggota, ag.no_anggota, p.lama_bulan
        FROM angsuran a
        JOIN pinjaman p ON a.pinjaman_id = p.id
        JOIN anggota ag ON p.anggota_id = ag.id
        WHERE a.tanggal_bayar BETWEEN ? AND ?
        ORDER BY a.tanggal_bayar DESC, a.id DESC
    ");
    $stmtListAngs->execute([sprintf('%04d-01-01', $filterTahun), sprintf('%04d-12-31', $filterTahun)]);
    $rawAngsuran = $stmtListAngs->fetchAll();
} else {
    $rawAngsuran = $db->query("
        SELECT a.*, p.no_pinjaman, p.anggota_id, ag.nama as nama_anggota, ag.no_anggota, p.lama_bulan
        FROM angsuran a
        JOIN pinjaman p ON a.pinjaman_id = p.id
        JOIN anggota ag ON p.anggota_id = ag.id
        ORDER BY a.tanggal_bayar DESC, a.id DESC
    ")->fetchAll();
}
if (!empty($filterBulanArr)) {
    $listAngsuran = array_values(array_filter($rawAngsuran, function($r) use ($filterBulanArr) {
        return in_array((int)date('n', strtotime($r['tanggal_bayar'])), $filterBulanArr, true);
    }));
} else {
    $listAngsuran = $rawAngsuran;
}

$pageTitle = 'Pembayaran Angsuran';
$pageSubtitle = 'Input pembayaran angsuran pinjaman anggota dan pelunasan';
$activePage = 'angsuran';

require_once __DIR__ . '/header.php';
?>

<style>
.pinjaman-option {
  padding: 10px 14px;
  cursor: pointer;
  border-bottom: 1px solid #f1f5f9;
  transition: background-color 0.15s ease;
}
.pinjaman-option:hover {
  background-color: #f1f5f9;
}
.pinjaman-option.is-selected {
  background-color: var(--primary-light);
  border-left: 3px solid var(--primary);
}
.loan-modal-row-clickable {
  cursor: pointer;
  transition: background-color 0.15s ease;
}
.loan-modal-row-clickable:hover {
  background-color: #f1f5f9 !important;
}
.loan-modal-row-clickable:hover td {
  background-color: #f1f5f9 !important;
}
#tableAngsuran {
  width: 100%;
  table-layout: fixed;
  font-size: 0.75rem;
}
#tableAngsuran th,
#tableAngsuran td {
  padding: 5px 5px !important;
  vertical-align: middle;
}
#tableAngsuran td.col-ellipsis {
  max-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
</style>

<!-- Riwayat Pembayaran Angsuran + Form Pembayaran Inline (Identik dengan Kas SP) -->
<div class="card" style="margin-bottom: 0; overflow: visible;">
  <div class="pot-header-bar no-print">
    <div class="pot-header-left">
      <div>
        <h3 style="margin: 0; font-size: 1.02rem;">Riwayat Pembayaran Angsuran Masuk</h3>
        <p style="margin: 2px 0 0 0; font-size: 0.78rem; color: var(--text-muted);">Menampilkan <strong id="angsuranVisibleCount"><?= count($listAngsuran) ?></strong><span id="angsuranTotalSuffix"></span> transaksi (<?= htmlspecialchars($activeFilterLabel) ?>)</p>
      </div>
      <div class="pot-header-actions">
        <input type="text" id="angsuranQuickSearch" class="form-control" style="width: 220px; height: 32px; padding: 4px 10px; font-size: 0.8rem;" placeholder="Cari angsuran / keterangan...">
      </div>
    </div>

    <form method="GET" action="angsuran.php" id="formAngsuranFilter" style="margin: 0; flex-shrink: 0;">
      <input type="hidden" name="filter_bulan" id="hidAngsuranFilterBulan" value="<?= htmlspecialchars(implode(',', $filterBulanArr)) ?>">
      <div class="pot-filter-grid">
        <div>
          <div class="pot-filter-group-title">Bulan</div>
          <div class="pot-pill-grid-6">
            <?php for ($m = 1; $m <= 12; $m++):
              $isBlnOn = in_array($m, $filterBulanArr, true);
            ?>
              <button type="button" class="pot-pill-btn <?= $isBlnOn ? 'active' : '' ?>" onclick="toggleAngsuranBulan(<?= $m ?>, this)">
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
              <?php foreach (array_keys($availYearsAngs) as $yOpt): ?>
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
  window.toggleAngsuranBulan = function(blnNum, btnEl) {
    const hid = document.getElementById('hidAngsuranFilterBulan');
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

  <?php if ($canEditSp): ?>
  <!-- Form Pembayaran Angsuran di Luar Modal (Lebar Pilih Pinjaman Berjalan sejajar kanan kolom Anggota/Nama) -->
  <div id="angsInlineFormWrap" style="padding: 10px 16px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
    <form method="POST" action="angsuran.php" id="formBayarAngsuran">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="bayar_angsuran">
      <input type="hidden" name="pinjaman_id" id="hidden_pinjaman_id" value="<?= $selectedPinjamanId ?>">
      <input type="hidden" name="angsuran_ke" id="hidden_angs_ke" value="<?= $selectedPinjaman ? ((int)$selectedPinjaman['kali_angsuran'] + 1) : 1 ?>">

      <div id="pilihPinjamanColAlign" class="form-group" style="position: relative; z-index: 100; margin-bottom: 0; width: calc(216px + 20%); max-width: 100%;">
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 5px;">
          <label class="form-label" style="margin-bottom: 0;">Pilih Pinjaman Berjalan *</label>
          <button type="button" class="btn btn-outline btn-sm" style="font-size: 0.74rem; padding: 2px 8px; color: var(--primary); border-color: var(--primary-border); background: #ecfdf5;" onclick="openModal('modalPilihPinjaman')">
            <svg width="12" height="12" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
            Cari dari Tabel
          </button>
        </div>

        <div id="pinjamanDropdownTrigger" class="form-control" style="cursor: pointer; display: flex; align-items: center; justify-content: space-between; min-height: 38px; padding: 6px 12px; background: #fff; user-select: none;">
          <span id="pinjamanTriggerText" style="white-space: nowrap; overflow: hidden; text-overflow: ellipsis; <?= $selectedPinjaman ? 'font-weight: 600; color: var(--secondary);' : 'color: var(--text-muted);' ?>">
            <?php if ($selectedPinjaman): 
              $sisaSelPokok = (float)$selectedPinjaman['jumlah_pinjaman'] - (float)$selectedPinjaman['pokok_dibayar'];
            ?>
              <?= htmlspecialchars($selectedPinjaman['no_pinjaman']) ?> - <?= htmlspecialchars($selectedPinjaman['nama_anggota']) ?> (Sisa: <?= rupiah($sisaSelPokok) ?>)
            <?php else: ?>
              -- Klik untuk Memilih Pinjaman --
            <?php endif; ?>
          </span>
          <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="color: var(--text-muted); flex-shrink: 0; margin-left: 8px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
        </div>

        <div id="pinjamanDropdownMenu" style="display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1.5px solid var(--border-color); border-radius: var(--radius-sm); box-shadow: 0 14px 35px -5px rgba(0,0,0,0.18); z-index: 2000; overflow: hidden;">
          <div style="padding: 8px 10px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
            <div style="position: relative; display: flex; align-items: center;">
              <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="position: absolute; left: 10px; color: var(--text-muted); pointer-events: none;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
              <input type="text" id="pinjamanSearchInput" class="form-control form-control-sm" placeholder="Ketik nama anggota atau no. pinjaman..." style="padding-left: 32px; font-size: 0.84rem;" autocomplete="off">
            </div>
          </div>

          <div id="pinjamanOptionsList" style="max-height: 260px; overflow-y: auto;"></div>
        </div>
      </div>

      <!-- Detail Input Pembayaran (Identik dengan Modal Angsuran Laporan Kas SP, otomatis tampil saat pinjaman dipilih) -->
      <?php
        $selPlafon = $selectedPinjaman ? rupiah($selectedPinjaman['jumlah_pinjaman']) : 'Rp 0';
        $selTenor = $selectedPinjaman ? ($selectedPinjaman['kali_angsuran'] . ' / ' . $selectedPinjaman['lama_bulan'] . ' Bulan') : '-';
        $selSisa = $selectedPinjaman ? rupiah((float)$selectedPinjaman['jumlah_pinjaman'] - (float)$selectedPinjaman['pokok_dibayar']) : 'Rp 0';
        $selKeLbl = $selectedPinjaman ? ('Angsuran ke-' . ($selectedPinjaman['kali_angsuran'] + 1) . ' dari ' . $selectedPinjaman['lama_bulan']) : '';
        $selPokokVal = $selectedPinjaman ? ('Rp ' . number_format($selectedPinjaman['angsuran_pokok'], 0, ',', '.')) : '';
        $selBungaVal = $selectedPinjaman ? ('Rp ' . number_format($selectedPinjaman['angsuran_bunga'], 0, ',', '.')) : '';
        $selTotalVal = $selectedPinjaman ? ('Rp ' . number_format(round($selectedPinjaman['total_angsuran_bulanan']), 0, ',', '.')) : '';
      ?>
      <div id="angsInlineDetailFields" style="display: <?= $selectedPinjaman ? 'block' : 'none' ?>; margin-top: 10px; background: #ffffff; border: 1px solid var(--border-color); border-radius: var(--radius-sm); padding: 12px 14px;">
        <div style="background-color: var(--primary-light); border: 1px solid var(--primary-border); border-radius: var(--radius-sm); padding: 8px 12px; margin-bottom: 10px; font-size: 0.8rem;">
          <div style="display: flex; justify-content: space-between; flex-wrap: wrap; gap: 6px;">
            <span>Plafon: <strong id="detAngsPlafon"><?= $selPlafon ?></strong></span>
            <span>Tenor: <strong id="detAngsTenor"><?= $selTenor ?></strong></span>
            <span>Sisa Pokok: <strong id="detAngsSisaPokok" class="text-red"><?= $selSisa ?></strong></span>
          </div>
        </div>

        <div class="modal-grid-2-fixed">
          <div class="form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 4px;">Angsuran Ke-</label>
            <input type="text" id="display_angs_ke" class="form-control" value="<?= htmlspecialchars($selKeLbl) ?>" readonly style="background-color: #f8fafc; font-weight: 700; padding: 7px 10px;">
          </div>
          <div class="form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 4px;">Keterangan</label>
            <input type="text" name="keterangan" class="form-control" placeholder="Masukkan keterangan..." style="padding: 7px 10px;">
          </div>
        </div>

        <div class="modal-grid-2-fixed">
          <div class="form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 4px;">Angsuran Pokok (Rp) *</label>
            <input type="text" name="angsuran_pokok" id="input_angsuran_pokok" class="form-control" value="<?= $selPokokVal ?>" oninput="hitungTotalAngsuran(this)" style="font-weight: 700; color: var(--secondary); padding: 7px 10px;" required>
          </div>
          <div class="form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 4px;">Angsuran Bunga (Rp) *</label>
            <input type="text" name="angsuran_bunga" id="input_angsuran_bunga" class="form-control" value="<?= $selBungaVal ?>" oninput="hitungTotalAngsuran(this)" style="font-weight: 700; color: var(--secondary); padding: 7px 10px;" required>
          </div>
        </div>

        <div class="modal-grid-2-fixed">
          <div class="form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 4px;">Total Pembayaran (Rp) *</label>
            <input type="text" name="jumlah_bayar" id="input_jumlah_bayar" class="form-control" value="<?= $selTotalVal ?>" readonly style="font-weight: 800; font-size: 0.96rem; color: var(--primary-dark); background-color: #ecfdf5; border-color: #a7f3d0; padding: 7px 10px;" required>
          </div>
          <div class="form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 4px;">Tanggal Bayar *</label>
            <div class="input-date-dmy" style="position: relative; display: flex; align-items: center;">
              <input type="text" name="tanggal_bayar" class="form-control date-dmy-input" value="<?= date('d/m/Y') ?>" placeholder="dd/mm/yyyy" maxlength="10" oninput="formatDmyInput(this)" required style="padding: 7px 36px 7px 10px; font-weight: 600;">
              <button type="button" class="btn-date-picker" tabindex="-1" onclick="triggerDatePicker(this)" style="position: absolute; right: 4px; background: none; border: none; padding: 4px 6px; cursor: pointer; color: var(--text-muted); display: flex; align-items: center;" title="Buka Kalender">
                <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
              </button>
              <input type="date" class="native-date-hidden" tabindex="-1" value="<?= date('Y-m-d') ?>" onchange="syncNativeToDmy(this)" style="position: absolute; right: 0; bottom: 0; width: 0; height: 0; opacity: 0; border: none; pointer-events: none;">
            </div>
          </div>
        </div>

        <div style="display: flex; justify-content: flex-end; gap: 8px; padding-top: 4px;">
          <button type="button" class="btn btn-secondary btn-sm" onclick="clearPinjamanSelection()">Batal</button>
          <button type="submit" class="btn btn-primary btn-sm" id="btnSubmitInlineAngsuran">
            <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
            Proses Pembayaran Angsuran
          </button>
        </div>
      </div>
    </form>
  </div>
  <?php endif; ?>

  <div class="table-freeze-container" id="angsuranFreezeContainer" style="overflow-x: hidden;">
    <table class="table table-cv" id="tableAngsuran">
      <thead>
        <tr>
          <th class="th-excel-filter" data-excel-col="tgl_bayar" data-excel-label="Tgl Bayar" style="width: 106px;">
            <div class="th-excel-wrap"><span>Tgl Bayar</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="no_pinjaman" data-excel-label="No. Pinjaman" style="width: 126px;">
            <div class="th-excel-wrap"><span>No. Pinjaman</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="anggota" data-excel-label="Anggota" style="width: 20%;">
            <div class="th-excel-wrap"><span>Anggota</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="ke" data-excel-label="Ke" style="width: 58px; text-align: center;">
            <div class="th-excel-wrap center"><span>Ke</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="pokok" data-excel-label="Pokok" style="width: 12%; text-align: right;">
            <div class="th-excel-wrap right"><span>Pokok</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="jasa" data-excel-label="Bunga" style="width: 11%; text-align: right;">
            <div class="th-excel-wrap right"><span>Bunga</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="keterangan" data-excel-label="Keterangan">
            <div class="th-excel-wrap"><span>Keterangan</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <?php if ($canEditSp): ?>
          <th style="width: 68px; text-align: center;">Aksi</th>
          <?php endif; ?>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($listAngsuran)): ?>
          <tr><td colspan="<?= $canEditSp ? 8 : 7 ?>" style="text-align:center; padding:32px; color:var(--text-subtle);">Belum ada pembayaran angsuran tercatat.</td></tr>
        <?php else: ?>
          <tr id="angsuranFilterEmptyRow" style="display: none;">
            <td colspan="<?= $canEditSp ? 8 : 7 ?>" style="text-align:center; padding:28px; color:var(--text-subtle);">Tidak ada angsuran yang cocok dengan filter / pencarian.</td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Modal Pilih Pinjaman Berjalan (Pencarian Tabel Luas & Nyaman) -->
<div class="modal-overlay" id="modalPilihPinjaman">
  <div class="modal-card" style="max-width: 920px; width: 95%;">
    <div class="modal-header">
      <div style="display: flex; align-items: center; gap: 10px;">
        <span style="display: flex; align-items: center; justify-content: center; width: 34px; height: 34px; border-radius: 50%; background: #ecfdf5; color: var(--primary);">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/></svg>
        </span>
        <div>
          <h3 style="margin: 0; font-size: 1.1rem; color: var(--secondary);">Pilih Pinjaman Berjalan</h3>
          <small style="color: var(--text-muted);">Klik pada baris manapun untuk memilih pinjaman yang akan dibayarkan angsurannya</small>
        </div>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalPilihPinjaman')">&times;</button>
    </div>
    <div class="modal-body" style="padding: 16px 20px;">
      <div style="margin-bottom: 14px;">
        <input type="text" class="form-control" placeholder="Ketik nama anggota, no. pinjaman, atau no. anggota..." data-table-search="tablePilihPinjamanModal" autofocus style="padding: 9px 14px; font-size: 0.9rem;">
      </div>
      <div class="table-freeze-container" style="max-height: 420px; overflow-y: auto; overflow-x: hidden; border: 1px solid var(--border-color); border-radius: var(--radius-sm);">
        <table class="table" id="tablePilihPinjamanModal" style="width: 100%; margin-bottom: 0;">
          <thead>
            <tr>
              <th style="width: 130px;">No. Pinjaman</th>
              <th>Anggota</th>
              <th style="width: 180px; text-align: right;">Plafon & Tenor</th>
              <th style="width: 170px; text-align: right;">Cicilan / Bln</th>
              <th style="width: 140px; text-align: right;">Sisa Pokok</th>
              <th style="width: 100px; text-align: center;">Status</th>
            </tr>
          </thead>
          <tbody>
            <?php if (empty($pinjamanBerjalan)): ?>
              <tr><td colspan="6" style="text-align: center; padding: 28px; color: var(--text-subtle);">Tidak ada pinjaman berjalan yang aktif.</td></tr>
            <?php else: ?>
              <?php foreach ($pinjamanBerjalan as $pb): 
                $sisaPokokPB = (float)$pb['jumlah_pinjaman'] - (float)$pb['pokok_dibayar'];
                $angsuranKe = (int)$pb['kali_angsuran'] + 1;
              ?>
                <tr class="loan-modal-row-clickable" onclick="window.location.href='angsuran.php?pinjaman_id=<?= $pb['id'] ?>'" title="Klik untuk memilih pinjaman <?= htmlspecialchars($pb['no_pinjaman']) ?> - <?= htmlspecialchars($pb['nama_anggota']) ?>">
                  <td><strong><?= htmlspecialchars($pb['no_pinjaman']) ?></strong></td>
                  <td>
                    <div style="font-weight: 700; color: var(--secondary);"><?= htmlspecialchars($pb['nama_anggota']) ?></div>
                    <small style="color: var(--text-muted);"><?= htmlspecialchars($pb['no_anggota']) ?></small>
                  </td>
                  <td class="table-amount">
                    <div><?= nominal($pb['jumlah_pinjaman']) ?></div>
                    <small style="color: var(--text-muted); display: block; text-align: right;"><?= $pb['lama_bulan'] ?> Bulan (<?= $pb['bunga_persen'] ?>%/bln)</small>
                  </td>
                  <td class="table-amount" style="white-space: nowrap;">
                    <div class="text-blue" style="font-weight: 700;"><?= nominal($pb['total_angsuran_bulanan']) ?></div>
                    <div style="font-size: 0.74rem; color: var(--text-muted); margin-top: 2px; line-height: 1.35; text-align: right;">
                      Pokok: <strong><?= nominal($pb['angsuran_pokok']) ?></strong><br>
                      Bunga: <strong><?= nominal($pb['angsuran_bunga']) ?></strong>
                    </div>
                  </td>
                  <td class="table-amount text-red" style="font-weight: 700; text-align: right;">
                    <?= nominal($sisaPokokPB) ?>
                  </td>
                  <td style="text-align: center;">
                    <span class="badge badge-info" style="font-size: 0.85rem; font-weight: 700; padding: 4px 8px;">
                      <?= $angsuranKe ?>/<?= $pb['lama_bulan'] ?>
                    </span>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endif; ?>
          </tbody>
        </table>
      </div>
    </div>
    <div class="modal-footer" style="padding: 12px 20px;">
      <button type="button" class="btn btn-secondary" onclick="closeModal('modalPilihPinjaman')">Tutup</button>
    </div>
  </div>
</div>

<!-- Modal Edit Angsuran -->
<div class="modal-overlay" id="modalEditAngsuran">
  <div class="modal-card" style="max-width: 540px;">
    <div class="modal-header">
      <div style="display: flex; align-items: center; gap: 8px;">
        <span style="display: flex; align-items: center; justify-content: center; width: 32px; height: 32px; border-radius: 50%; background: #ecfdf5; color: var(--primary);">
          <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
        </span>
        <h3 style="margin: 0;">Edit Pembayaran Angsuran</h3>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalEditAngsuran')">&times;</button>
    </div>
    <form method="POST" action="angsuran.php">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="edit_angsuran">
      <input type="hidden" name="angsuran_id" id="edit_angsuran_id">
      <input type="hidden" name="pinjaman_id" id="edit_angsuran_pinjaman_id" required>
      <div class="modal-body">
        
        <!-- Pilih / Ubah Pinjaman & Anggota (Searchable) -->
        <div class="form-group" style="position: relative;">
          <label class="form-label">Pilih / Ubah Data Pinjaman & Anggota *</label>
          <div id="editAngsPinjTrigger" class="form-control" style="cursor: pointer; display: flex; align-items: center; justify-content: space-between; min-height: 42px; padding: 8px 12px; background: #fff; user-select: none;">
            <span id="editAngsPinjTriggerText" style="color: var(--secondary); font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">-- Pilih Pinjaman Anggota --</span>
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="color: var(--text-muted); flex-shrink: 0; margin-left: 8px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
          </div>
          <div id="editAngsPinjMenu" style="display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1px solid var(--border-color); border-radius: var(--radius-sm); box-shadow: 0 10px 25px -5px rgba(0,0,0,0.12); z-index: 1050; overflow: hidden;">
            <div style="padding: 10px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
              <input type="text" id="editAngsPinjSearch" class="form-control form-control-sm" placeholder="Ketik no. pinjaman atau nama anggota..." autocomplete="off">
            </div>
            <div id="editAngsPinjList" style="max-height: 220px; overflow-y: auto;"></div>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Angsuran Ke- *</label>
            <input type="number" id="edit_angsuran_ke" name="angsuran_ke" class="form-control" min="1" max="120" required style="font-weight: 700;">
          </div>
          <div class="form-col form-group">
            <label class="form-label">Tanggal Bayar *</label>
            <div class="input-date-dmy" style="position: relative; display: flex; align-items: center;">
              <input type="text" id="edit_tanggal_bayar" name="tanggal_bayar" class="form-control date-dmy-input" placeholder="dd/mm/yyyy" maxlength="10" oninput="formatDmyInput(this)" required style="padding-right: 40px; font-weight: 600;">
              <button type="button" class="btn-date-picker" tabindex="-1" onclick="triggerDatePicker(this)" style="position: absolute; right: 4px; background: none; border: none; padding: 6px 8px; cursor: pointer; color: var(--text-muted); display: flex; align-items: center;" title="Buka Kalender">
                <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
              </button>
              <input type="date" id="edit_tanggal_bayar_native" class="native-date-hidden" tabindex="-1" onchange="syncNativeToDmy(this)" style="position: absolute; right: 0; bottom: 0; width: 0; height: 0; opacity: 0; border: none; pointer-events: none;">
            </div>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 4px;">Angsuran Pokok (Rp) *</label>
            <input type="text" id="edit_angsuran_pokok" name="angsuran_pokok" class="form-control" placeholder="Rp 0" oninput="formatRupiahInput(this); hitungTotalEditAngsuran();" required style="font-weight: 700;">
          </div>
          <div class="form-col form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 4px;">Angsuran Bunga (Rp) *</label>
            <input type="text" id="edit_angsuran_bunga" name="angsuran_bunga" class="form-control" placeholder="Rp 0" oninput="formatRupiahInput(this); hitungTotalEditAngsuran();" required style="font-weight: 700;">
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 4px;">Total Pembayaran (Rp) *</label>
            <input type="text" id="edit_jumlah_bayar" name="jumlah_bayar" class="form-control" placeholder="Rp 0" oninput="formatRupiahInput(this)" required readonly style="font-weight: 700; color: var(--primary); background: #f8fafc;">
          </div>
          <div class="form-col form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 4px;">Keterangan</label>
            <input type="text" name="keterangan" id="edit_keterangan" class="form-control" placeholder="Isi keterangan (opsional)...">
          </div>
        </div>

      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalEditAngsuran')">Batal</button>
        <button type="submit" class="btn btn-primary">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
          Simpan Perubahan
        </button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Konfirmasi Hapus Angsuran (Rapi & Modern) -->
<div class="modal-overlay" id="modalHapusAngsuran">
  <div class="modal-card" style="max-width: 460px;">
    <div class="modal-header">
      <div style="display: flex; align-items: center; gap: 10px;">
        <span style="display: flex; align-items: center; justify-content: center; width: 34px; height: 34px; border-radius: 50%; background: #fee2e2; color: var(--danger);">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
        </span>
        <h3 style="margin: 0; color: var(--danger); font-size: 1.1rem;">Hapus Pembayaran Angsuran</h3>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalHapusAngsuran')">&times;</button>
    </div>
    <form method="POST" action="angsuran.php">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="hapus_angsuran">
      <input type="hidden" name="angsuran_id" id="hapus_angsuran_id">
      <div class="modal-body">
        <p style="font-size: 0.95rem; color: var(--secondary); margin-bottom: 12px; line-height: 1.5;">
          Yakin ingin menghapus pembayaran angsuran ke-<strong id="hapus_angsuran_ke"></strong> sebesar <strong id="hapus_angsuran_nominal" style="color: var(--danger);"></strong> untuk pinjaman <strong id="hapus_angsuran_pinjaman"></strong>?
        </p>
        <div style="background-color: #fff7ed; border: 1px solid #ffedd5; border-radius: var(--radius-sm); padding: 12px; font-size: 0.82rem; color: #9a3412; line-height: 1.5;">
          ℹ️ Saldo sisa kewajiban pinjaman anggota akan otomatis dikembalikan / disesuaikan.
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalHapusAngsuran')">Batal</button>
        <button type="submit" class="btn btn-danger">
          <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
          Ya, Hapus Angsuran
        </button>
      </div>
    </form>
  </div>
</div>

<script>
// Format Otomatis Input Rupiah dengan Rp dan Titik Pemisah Ribuan
function formatRupiahInput(input) {
  let val = input.value.replace(/[^0-9]/g, '');
  if (val === '') {
    input.value = '';
    return;
  }
  let numberString = val.toString();
  let sisa = numberString.length % 3;
  let rupiah = numberString.substr(0, sisa);
  let ribuan = numberString.substr(sisa).match(/\d{3}/g);

  if (ribuan) {
    let separator = sisa ? '.' : '';
    rupiah += separator + ribuan.join('.');
  }
  input.value = 'Rp ' + rupiah;
}

// Hitung Otomatis Total Pembayaran Angsuran = Pokok + Bunga
function hitungTotalAngsuran(el) {
  if (el) formatRupiahInput(el);

  const parseVal = (id) => {
    const input = document.getElementById(id);
    if (!input) return 0;
    const clean = input.value.replace(/[^0-9]/g, '');
    return clean ? parseInt(clean, 10) : 0;
  };

  const pokok = parseVal('input_angsuran_pokok');
  const bunga = parseVal('input_angsuran_bunga');
  const total = pokok + bunga;

  const totalInput = document.getElementById('input_jumlah_bayar');
  if (totalInput) {
    let s = total.toString();
    let sisa = s.length % 3;
    let r = s.substr(0, sisa);
    let ribuan = s.substr(sisa).match(/\d{3}/g);
    if (ribuan) {
      let sep = sisa ? '.' : '';
      r += sep + ribuan.join('.');
    }
    totalInput.value = 'Rp ' + r;
  }
}

const ANGS_PINJ_BERJALAN = <?= json_encode(array_map(function($pb) {
  $sisa = (float)$pb['jumlah_pinjaman'] - (float)$pb['pokok_dibayar'];
  return [
    'id' => (int)$pb['id'],
    'no' => $pb['no_pinjaman'],
    'nama' => $pb['nama_anggota'],
    'no_ag' => $pb['no_anggota'],
    'plafon' => (float)$pb['jumlah_pinjaman'],
    'tenor' => (int)$pb['lama_bulan'],
    'terbayar' => (int)$pb['kali_angsuran'],
    'next_ke' => (int)$pb['kali_angsuran'] + 1,
    'sisa' => $sisa,
    'pokok' => round((float)$pb['angsuran_pokok']),
    'bunga' => round((float)$pb['angsuran_bunga']),
    'cicilan' => round((float)$pb['total_angsuran_bulanan'])
  ];
}, $pinjamanBerjalan), JSON_UNESCAPED_UNICODE) ?>;

const ANGS_SEMUA_PINJ = <?= json_encode(array_map(fn($p) => [
  'id' => (int)$p['id'],
  'no' => $p['no_pinjaman'],
  'nama' => $p['nama_anggota'],
  'no_ag' => $p['no_anggota'],
  'status' => $p['status'],
  'plafon' => round((float)$p['jumlah_pinjaman']),
  'cicilan' => round((float)$p['total_angsuran_bulanan'])
], $semuaPinjamanAngsuran), JSON_UNESCAPED_UNICODE) ?>;

const _fmtRpAngs = (n) => {
  const v = Math.round(Number(n) || 0);
  return (v < 0 ? '-Rp ' : 'Rp ') + Math.abs(v).toLocaleString('id-ID');
};
const _fmtNomAngs = (n) => Math.round(Number(n) || 0).toLocaleString('id-ID');

let pinjBerjalanDD = null;
let editAngsPinjDD = null;

window.selectPinjamanInline = function(it) {
  const hid = document.getElementById('hidden_pinjaman_id');
  const txt = document.getElementById('pinjamanTriggerText');
  const detail = document.getElementById('angsInlineDetailFields');
  if (it && it.id) {
    hid.value = it.id;
    txt.innerHTML = '<strong>' + it.no + '</strong> - ' + it.nama + ' (Sisa: ' + _fmtRpAngs(it.sisa) + ')';
    txt.style.color = 'var(--secondary)';
    document.getElementById('hidden_angs_ke').value = it.next_ke;
    document.getElementById('display_angs_ke').value = 'Angsuran ke-' + it.next_ke + ' dari ' + it.tenor;
    document.getElementById('detAngsPlafon').textContent = _fmtRpAngs(it.plafon);
    document.getElementById('detAngsTenor').textContent = it.terbayar + ' / ' + it.tenor + ' Bulan';
    document.getElementById('detAngsSisaPokok').textContent = _fmtRpAngs(it.sisa);
    document.getElementById('input_angsuran_pokok').value = _fmtRpAngs(it.pokok);
    document.getElementById('input_angsuran_bunga').value = _fmtRpAngs(it.bunga);
    hitungTotalAngsuran();
    if (detail) detail.style.display = 'block';
    if (pinjBerjalanDD) pinjBerjalanDD.setSelected(it.id);
  } else {
    hid.value = '';
    txt.textContent = '-- Klik untuk Memilih Pinjaman --';
    txt.style.color = 'var(--text-muted)';
    if (detail) detail.style.display = 'none';
    if (pinjBerjalanDD) pinjBerjalanDD.setSelected('');
  }
};

window.clearPinjamanSelection = function() {
  window.selectPinjamanInline(null);
};

// Interaktivitas Dropdown Dinamis Pinjaman Berjalan & Edit Angsuran + Event Delegation Tabel
document.addEventListener('DOMContentLoaded', function() {
  if (typeof initDynamicSearchDropdown === 'function') {
    pinjBerjalanDD = initDynamicSearchDropdown({
      triggerId: 'pinjamanDropdownTrigger',
      menuId: 'pinjamanDropdownMenu',
      searchId: 'pinjamanSearchInput',
      listId: 'pinjamanOptionsList',
      itemClass: 'pinjaman-option',
      initialId: <?= (int)$selectedPinjamanId ?>,
      clearLabel: '&larr; Batalkan Pilihan Pinjaman',
      emptyText: 'Tidak ada pinjaman berjalan yang cocok dengan pencarian.',
      items: ANGS_PINJ_BERJALAN,
      searchKey: it => it.no + ' ' + it.nama + ' ' + it.no_ag,
      renderItem: (it, esc) => `
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
          <span style="font-weight:700;color:var(--secondary);font-size:0.86rem;">${esc(it.no)} - ${esc(it.nama)}</span>
          <span class="badge badge-info" style="font-size:0.72rem;font-weight:700;white-space:nowrap;">${it.next_ke}/${it.tenor}</span>
        </div>
        <div style="display:flex;justify-content:space-between;font-size:0.75rem;color:var(--text-muted);margin-top:3px;">
          <span>No. Angg: <strong>${esc(it.no_ag)}</strong> &bull; Plafon: ${_fmtRpAngs(it.plafon)}</span>
          <span>Sisa Pokok: <strong style="color:#dc2626;">${_fmtRpAngs(it.sisa)}</strong></span>
        </div>
        <div style="display:flex;justify-content:space-between;font-size:0.74rem;color:var(--primary);margin-top:2px;">
          <span>Cicilan: <strong>${_fmtRpAngs(it.cicilan)}</strong> / bln</span>
          <span style="color:var(--text-subtle);">Pokok: ${_fmtNomAngs(it.pokok)} | Bunga: ${_fmtNomAngs(it.bunga)}</span>
        </div>`,
      onPick: (it) => window.selectPinjamanInline(it)
    });

    editAngsPinjDD = initDynamicSearchDropdown({
      triggerId: 'editAngsPinjTrigger',
      menuId: 'editAngsPinjMenu',
      searchId: 'editAngsPinjSearch',
      listId: 'editAngsPinjList',
      itemClass: 'edit-angs-pinj-opt',
      emptyText: 'Tidak ada pinjaman yang cocok.',
      items: ANGS_SEMUA_PINJ,
      searchKey: it => it.no + ' ' + it.nama + ' ' + it.no_ag,
      renderItem: (it, esc) => `
        <div style="display:flex;justify-content:space-between;align-items:center;">
          <span style="font-weight:700;color:var(--secondary);font-size:0.88rem;">${esc(it.no)} - ${esc(it.nama)}</span>
          <span class="badge ${it.status === 'lunas' ? 'badge-success' : 'badge-info'}" style="font-size:0.72rem;">${esc(it.status.charAt(0).toUpperCase() + it.status.slice(1))}</span>
        </div>
        <div style="font-size:0.75rem;color:var(--text-muted);margin-top:2px;">
          No. Angg: ${esc(it.no_ag)} &bull; Plafon: ${_fmtRpAngs(it.plafon)} &bull; Cicilan: ${_fmtRpAngs(it.cicilan)}/bln
        </div>`,
      onPick: (it) => {
        if (!it) return;
        document.getElementById('edit_angsuran_pinjaman_id').value = it.id;
        document.getElementById('editAngsPinjTriggerText').innerHTML = '<strong>' + it.no + '</strong> - ' + it.nama;
      }
    });
  }

  const modalSearchInput = document.querySelector('input[data-table-search="tablePilihPinjamanModal"]');
  if (modalSearchInput && typeof initSearchDropdownKeyNav === 'function') {
    initSearchDropdownKeyNav({
      input: modalSearchInput,
      list: document.querySelector('#tablePilihPinjamanModal tbody'),
      itemSelector: 'tr.loan-modal-row-clickable',
      onEscape: () => { closeModal('modalPilihPinjaman'); }
    });
  }

  // Klik baris di modalPilihPinjaman langsung pilih tanpa reload
  const pbMap = new Map(ANGS_PINJ_BERJALAN.map(x => [String(x.id), x]));
  document.querySelectorAll('#tablePilihPinjamanModal tbody tr.loan-modal-row-clickable').forEach(tr => {
    const oc = tr.getAttribute('onclick') || '';
    const m = oc.match(/pinjaman_id=(\d+)/);
    if (m) {
      const pid = m[1];
      tr.removeAttribute('onclick');
      tr.addEventListener('click', function() {
        const it = pbMap.get(pid);
        if (it) window.selectPinjamanInline(it);
        closeModal('modalPilihPinjaman');
      });
    }
  });

  // Event delegation tunggal untuk tombol Edit & Hapus di tabel 2.000+ baris
  const tbodyAngs = document.querySelector('#tableAngsuran tbody');
  if (tbodyAngs) {
    tbodyAngs.addEventListener('click', function(e) {
      const btn = e.target.closest('button[data-act]');
      if (!btn) return;
      const tr = btn.closest('tr[data-id]');
      if (!tr) return;
      const id = parseInt(tr.getAttribute('data-id'), 10);
      const act = btn.getAttribute('data-act');
      if (act === 'edit') {
        fetch('ajax_detail.php?type=edit_angsuran&id=' + id)
          .then(r => r.json())
          .then(d => { if (d && !d.error) openEditAngsuran(d); else showAppAlert(d?.error || 'Gagal memuat data angsuran.'); })
          .catch(() => showAppAlert('Gagal memuat data angsuran.'));
      } else if (act === 'del') {
        const noP = tr.getAttribute('data-no_pinjaman') || '';
        const ke = tr.getAttribute('data-ke') || '1';
        const tot = parseFloat(tr.getAttribute('data-total')) || 0;
        openHapusAngsuran(id, noP, ke, _fmtRpAngs(tot));
      }
    });
  }
});

function openEditAngsuran(d) {
  document.getElementById('edit_angsuran_id').value = d.id;
  document.getElementById('edit_angsuran_pinjaman_id').value = d.pinjaman_id;
  document.getElementById('editAngsPinjTriggerText').innerHTML = '<strong>' + d.no_pinjaman + '</strong> - ' + d.nama_anggota;
  if (editAngsPinjDD) editAngsPinjDD.setSelected(d.pinjaman_id);
  document.getElementById('edit_angsuran_ke').value = d.angsuran_ke;
  document.getElementById('edit_angsuran_pokok').value = 'Rp ' + d.angsuran_pokok_formatted;
  document.getElementById('edit_angsuran_bunga').value = 'Rp ' + d.angsuran_bunga_formatted;
  document.getElementById('edit_jumlah_bayar').value = 'Rp ' + d.jumlah_bayar_formatted;
  document.getElementById('edit_tanggal_bayar').value = d.tanggal_bayar;
  if (d.tanggal_bayar_ymd) {
    document.getElementById('edit_tanggal_bayar_native').value = d.tanggal_bayar_ymd;
  }
  
  const inpKet = document.getElementById('edit_keterangan');
  if (inpKet) {
    inpKet.value = (d.keterangan && d.keterangan.toLowerCase() !== 'langsung') ? d.keterangan : '';
  }

  openModal('modalEditAngsuran');
}

// Hitung Otomatis Total Pembayaran pada Modal Edit (Pokok + Bunga)
function hitungTotalEditAngsuran() {
  let elPokok = document.getElementById('edit_angsuran_pokok');
  let elBunga = document.getElementById('edit_angsuran_bunga');
  let elTotal = document.getElementById('edit_jumlah_bayar');
  if (!elPokok || !elBunga || !elTotal) return;

  let pokok = parseFloat(elPokok.value.replace(/[^0-9]/g, '')) || 0;
  let bunga = parseFloat(elBunga.value.replace(/[^0-9]/g, '')) || 0;
  let total = pokok + bunga;

  elTotal.value = 'Rp ' + total.toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
}

// Buka Modal Hapus Angsuran Modern
function openHapusAngsuran(id, noPinj, angsKe, nominal) {
  document.getElementById('hapus_angsuran_id').value = id;
  document.getElementById('hapus_angsuran_pinjaman').textContent = noPinj;
  document.getElementById('hapus_angsuran_ke').textContent = angsKe;
  document.getElementById('hapus_angsuran_nominal').textContent = nominal;
  openModal('modalHapusAngsuran');
}

<?php
$angsCompactRows = [];
foreach ($listAngsuran as $a) {
    $resAg = resolve_anggota_by_date($a['anggota_id'] ?? 0, $a['tanggal_bayar'] ?? '', $a['nama_anggota'] ?? '', $a['no_anggota'] ?? '');
    $kRaw = trim($a['keterangan'] ?? '');
    $kFlt = ($kRaw !== '' && strcasecmp($kRaw, 'Langsung') !== 0) ? $kRaw : '-';
    $angsCompactRows[] = [
        'id' => (int)$a['id'],
        't'  => date('d/m/Y', strtotime($a['tanggal_bayar'])),
        'y'  => $a['tanggal_bayar'],
        'np' => $a['no_pinjaman'],
        'nm' => $resAg['nama'],
        'ke' => (int)$a['angsuran_ke'],
        'tn' => (int)$a['lama_bulan'],
        'pk' => round((float)$a['angsuran_pokok']),
        'bg' => round((float)$a['angsuran_bunga']),
        'tt' => round((float)$a['jumlah_bayar']),
        'k'  => $kFlt
    ];
}
?>
const ANGS_TABLE_DATA = <?= json_encode($angsCompactRows, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
const ANGS_CAN_EDIT = <?= $canEditSp ? 'true' : 'false' ?>;

document.addEventListener('DOMContentLoaded', function() {
  // Sinkronkan lebar kotak "Pilih Pinjaman Berjalan *" agar tepat sampai tepi kanan kolom Anggota (Nama)
  function syncPilihPinjamanWidth() {
    const box = document.getElementById('pilihPinjamanColAlign');
    const wrap = document.getElementById('angsInlineFormWrap');
    const tbl = document.getElementById('tableAngsuran');
    if (!box || !wrap || !tbl) return;
    if (window.innerWidth <= 768) {
      box.style.width = '100%';
      return;
    }
    const thNama = tbl.querySelector('thead th[data-excel-col="anggota"]');
    if (!thNama) return;
    const thRect = thNama.getBoundingClientRect();
    const boxRect = box.getBoundingClientRect();
    const targetW = Math.round(thRect.right - boxRect.left);
    if (targetW >= 240) {
      box.style.width = targetW + 'px';
    }
  }
  syncPilihPinjamanWidth();
  setTimeout(syncPilihPinjamanWidth, 120);
  window.addEventListener('resize', syncPilihPinjamanWidth);
  const tblAngsForAlign = document.getElementById('tableAngsuran');
  if (tblAngsForAlign) tblAngsForAlign.addEventListener('table:colresize', syncPilihPinjamanWidth);

  if (typeof initExcelTableFilter === 'function' && ANGS_TABLE_DATA.length) {
    const escH = s => String(s == null ? '' : s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    const fmtN = n => Math.round(Number(n) || 0).toLocaleString('id-ID');
    initExcelTableFilter({
      tableId: 'tableAngsuran',
      data: ANGS_TABLE_DATA,
      chunkSize: 120,
      emptyRowId: 'angsuranFilterEmptyRow',
      quickSearchId: 'angsuranQuickSearch',
      visibleCountId: 'angsuranVisibleCount',
      totalSuffixId: 'angsuranTotalSuffix',
      freezeContainerId: 'angsuranFreezeContainer',
      columns: {
        tgl_bayar: { label: 'Tgl Bayar', type: 'date' },
        no_pinjaman: { label: 'No. Pinjaman', type: 'text' },
        anggota: { label: 'Anggota', type: 'text' },
        ke: { label: 'Ke', type: 'number' },
        pokok: { label: 'Pokok', type: 'number' },
        jasa: { label: 'Bunga', type: 'number' },
        keterangan: { label: 'Keterangan', type: 'text' }
      },
      getColVal: (r, col) => col === 'tgl_bayar' ? r.t : (col === 'no_pinjaman' ? r.np : (col === 'anggota' ? r.nm : (col === 'ke' ? String(r.ke) : (col === 'pokok' ? String(r.pk) : (col === 'jasa' ? String(r.bg) : r.k))))),
      getDateYmd: (r) => r.y,
      getSearchText: (r) => `${r.t} ${r.np} ${r.nm} ${r.ke}/${r.tn} ${r.pk} ${r.bg} ${r.k}`,
      renderRow: (r) => {
        let ketHtml;
        if (r.k === 'Tunai') ketHtml = '<span class="badge badge-success fw-7" style="font-size:.7rem">Tunai</span>';
        else if (r.k === 'TF') ketHtml = '<span class="badge badge-info fw-7" style="font-size:.7rem">TF</span>';
        else if (r.k === 'Gaji') ketHtml = '<span class="badge fw-7" style="font-size:.7rem;background:#8b5cf6;color:#fff">Gaji</span>';
        else if (r.k === 'TPP') ketHtml = '<span class="badge badge-warning fw-7" style="font-size:.7rem">TPP</span>';
        else if (r.k !== '-') ketHtml = `<span class="c-sec" style="font-size:.75rem;font-weight:500">${escH(r.k)}</span>`;
        else ketHtml = '<span style="color:var(--text-subtle)">-</span>';
        const actTd = ANGS_CAN_EDIT
          ? '<td class="tc nw"><div class="act-grp-xs"><button type="button" class="btn btn-outline btn-sm btn-act-edit" data-act="edit" title="Edit Angsuran"><svg class="ico-xs"><use href="#i-edit"/></svg></button><button type="button" class="btn btn-outline btn-sm btn-act-del" data-act="del" title="Hapus Angsuran"><svg class="ico-xs"><use href="#i-del"/></svg></button></div></td>'
          : '';
        return `<tr data-excel-row data-id="${r.id}" data-total="${r.tt}" data-tgl_bayar="${r.t}" data-tgl_bayar-ymd="${r.y}" data-no_pinjaman="${escH(r.np)}" data-anggota="${escH(r.nm)}" data-ke="${r.ke}" data-pokok="${r.pk}" data-jasa="${r.bg}" data-keterangan="${escH(r.k)}"><td class="nw">${r.t}</td><td class="nw"><strong>${escH(r.np)}</strong></td><td class="col-ellipsis" title="${escH(r.nm)}">${escH(r.nm)}</td><td class="tc nw"><span class="badge badge-info" style="font-size:.7rem;padding:2px 5px">${r.ke}/${r.tn}</span></td><td class="table-amount nw">${fmtN(r.pk)}</td><td class="table-amount nw">${fmtN(r.bg)}</td><td class="col-ellipsis" title="${escH(r.k)}">${ketHtml}</td>${actTd}</tr>`;
      }
    });
  }
});

<?php if (isset($_GET['edit_id']) && (int)$_GET['edit_id'] > 0):
  $autoEditRow = $db->prepare("
      SELECT a.*, p.no_pinjaman, ag.nama AS nama_anggota
      FROM angsuran a
      JOIN pinjaman p ON p.id = a.pinjaman_id
      JOIN anggota ag ON ag.id = p.anggota_id
      WHERE a.id = ?
  ");
  $autoEditRow->execute([(int)$_GET['edit_id']]);
  $ae = $autoEditRow->fetch(PDO::FETCH_ASSOC);
  if ($ae):
    $aeJson = [
        'id' => (int)$ae['id'],
        'pinjaman_id' => (int)$ae['pinjaman_id'],
        'no_pinjaman' => $ae['no_pinjaman'],
        'nama_anggota' => $ae['nama_anggota'],
        'angsuran_ke' => (int)$ae['angsuran_ke'],
        'angsuran_pokok_formatted' => nominal($ae['angsuran_pokok']),
        'angsuran_bunga_formatted' => nominal($ae['angsuran_bunga']),
        'jumlah_bayar_formatted' => nominal($ae['jumlah_bayar']),
        'tanggal_bayar' => date('d/m/Y', strtotime($ae['tanggal_bayar'])),
        'tanggal_bayar_ymd' => $ae['tanggal_bayar'],
        'keterangan' => $ae['keterangan'] ?? ''
    ];
?>
document.addEventListener('DOMContentLoaded', function() {
  openEditAngsuran(<?= json_encode($aeJson, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>);
});
<?php endif; endif; ?>
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
