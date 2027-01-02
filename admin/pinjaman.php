<?php
/**
 * Halaman Pinjaman Anggota - Admin Koperasi Gatra Teknika
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/helper.php';
require_once __DIR__ . '/../config/xlsx_helper.php';
require_admin();

$canEditSp = can_edit('transaksi_sp');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_can_edit('transaksi_sp', 'pinjaman.php');
}

$currentUser = current_user();

// 1. Handle Input Pinjaman Baru
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'tambah_pinjaman') {
    $anggota_id = (int)$_POST['anggota_id'];

    // Bersihkan nominal plafon pinjaman jika ada Rp dan titik ribuan
    $rawJumlah = str_replace(['Rp', '.', ' '], '', $_POST['jumlah_pinjaman'] ?? '0');
    $rawJumlah = str_replace(',', '.', $rawJumlah);
    $jumlah_pinjaman = (float)$rawJumlah;

    // Tenor manual dalam bulan
    $lama_bulan = (int)$_POST['lama_bulan'];

    // Bunga default 0.8%
    $rawBunga = str_replace(',', '.', $_POST['bunga_persen'] ?? '0.8');
    $bunga_persen = (float)$rawBunga;
    if ($bunga_persen <= 0) $bunga_persen = 0.8;

    // Asuransi pinjaman (opsional)
    $rawAsuransi = str_replace(['Rp', '.', ' '], '', $_POST['asuransi'] ?? '0');
    $rawAsuransi = str_replace(',', '.', $rawAsuransi);
    $asuransi = (float)$rawAsuransi;

    // Tanggal pengajuan dengan format dd/mm/yyyy
    $tanggal_pengajuan = parse_dmy_to_ymd($_POST['tanggal_pengajuan'] ?? '');
    reject_if_period_locked($tanggal_pengajuan, 'pinjaman.php');
    $keterangan = trim($_POST['keterangan'] ?? '');

    // Perhitungan pinjaman flat
    $angsuran_pokok = ($lama_bulan > 0) ? ($jumlah_pinjaman / $lama_bulan) : 0;
    $angsuran_bunga = $jumlah_pinjaman * ($bunga_persen / 100);
    $total_angsuran_bulanan = $angsuran_pokok + $angsuran_bunga;
    $total_harus_dibayar = $total_angsuran_bulanan * $lama_bulan;

    // Generate No. Pinjaman unik: PINJ-{YY}-{NNN} (reset per tahun 2 digit)
    $yyPinj = date('y', strtotime($tanggal_pengajuan));
    $prefixPinj = "PINJ-{$yyPinj}-";
    $maxSeq = 0;
    $stmtSeqP = $db->prepare("SELECT no_pinjaman FROM pinjaman WHERE no_pinjaman LIKE ?");
    $stmtSeqP->execute([$prefixPinj . '%']);
    foreach ($stmtSeqP->fetchAll(PDO::FETCH_COLUMN) as $np) {
        if (preg_match('/^PINJ-\d{2}-(\d+)$/', $np, $mp)) {
            $nVal = (int)$mp[1];
            if ($nVal > $maxSeq) $maxSeq = $nVal;
        }
    }
    $count = $maxSeq + 1;
    $stmtPinjEx = $db->prepare("SELECT 1 FROM pinjaman WHERE no_pinjaman = ?");
    while (true) {
        $no_pinjaman = $prefixPinj . str_pad($count, 3, '0', STR_PAD_LEFT);
        $stmtPinjEx->execute([$no_pinjaman]);
        if (!$stmtPinjEx->fetchColumn()) break;
        $count++;
    }

    if ($anggota_id > 0 && $jumlah_pinjaman > 0 && $lama_bulan > 0) {
        $stmt = $db->prepare("INSERT INTO pinjaman 
            (no_pinjaman, anggota_id, jumlah_pinjaman, bunga_persen, lama_bulan, angsuran_pokok, angsuran_bunga, total_angsuran_bulanan, total_harus_dibayar, tanggal_pengajuan, tanggal_pencairan, status, keterangan, asuransi) 
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'berjalan', ?, ?)");
        
        $stmt->execute([
            $no_pinjaman,
            $anggota_id,
            $jumlah_pinjaman,
            $bunga_persen,
            $lama_bulan,
            $angsuran_pokok,
            $angsuran_bunga,
            $total_angsuran_bulanan,
            $total_harus_dibayar,
            $tanggal_pengajuan,
            $tanggal_pengajuan, // pencairan langsung
            $keterangan,
            $asuransi
        ]);

        set_flash('success', "Pinjaman $no_pinjaman sebesar " . rupiah($jumlah_pinjaman) . " berhasil diterbitkan!");
    } else {
        set_flash('error', 'Silakan lengkapi data pinjaman dengan benar.');
    }
    redirect('pinjaman.php');
}

// 2a. Handle Edit Angsuran langsung dari Detail Portofolio Pinjaman
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit_angsuran_detail') {
    $angsuran_id = (int)($_POST['angsuran_id'] ?? 0);
    $new_pinjaman_id = (int)($_POST['pinjaman_id'] ?? 0);
    $angsuran_ke = max(1, (int)($_POST['angsuran_ke'] ?? 1));
    $angsuran_pokok = parse_nominal($_POST['angsuran_pokok'] ?? '0');
    $angsuran_bunga = parse_nominal($_POST['angsuran_bunga'] ?? '0');
    $jumlah_bayar = $angsuran_pokok + $angsuran_bunga;
    $tanggal_bayar = parse_dmy_to_ymd($_POST['tanggal_bayar'] ?? '');
    if (($_POST['is_potongan_mode'] ?? '0') === '1') {
        $potMetode = (strtoupper(trim($_POST['pot_metode'] ?? '')) === 'TPP') ? 'TPP' : 'Gaji';
        $potBulan = max(1, min(12, (int)($_POST['pot_bulan'] ?? date('n'))));
        $potTahun = (int)($_POST['pot_tahun'] ?? date('Y'));
        if ($potTahun < 1900 || $potTahun > 2100) $potTahun = (int)date('Y');
        $keterangan = $potMetode . ' - ' . nama_bulan($potBulan) . ' ' . $potTahun;
    } else {
        $keterangan = trim($_POST['keterangan'] ?? '');
    }

    if ($angsuran_id > 0 && $new_pinjaman_id > 0) {
        $stmtOld = $db->prepare("SELECT pinjaman_id, tanggal_bayar FROM angsuran WHERE id = ?");
        $stmtOld->execute([$angsuran_id]);
        $oldAngsRow = $stmtOld->fetch(PDO::FETCH_ASSOC);
        reject_if_period_locked([$oldAngsRow['tanggal_bayar'] ?? '', $tanggal_bayar], 'pinjaman.php');
        $old_pinjaman_id = (int)($oldAngsRow['pinjaman_id'] ?? 0);

        $db->prepare("
            UPDATE angsuran
            SET pinjaman_id = ?, angsuran_ke = ?, jumlah_bayar = ?, angsuran_pokok = ?, angsuran_bunga = ?, tanggal_bayar = ?, keterangan = ?
            WHERE id = ?
        ")->execute([$new_pinjaman_id, $angsuran_ke, $jumlah_bayar, $angsuran_pokok, $angsuran_bunga, $tanggal_bayar, $keterangan, $angsuran_id]);

        foreach (array_unique(array_filter([$old_pinjaman_id, $new_pinjaman_id])) as $pId) {
            $plaf = (float)$db->query("SELECT jumlah_pinjaman FROM pinjaman WHERE id = $pId")->fetchColumn();
            $paid = (float)$db->query("SELECT COALESCE(SUM(angsuran_pokok),0) FROM angsuran WHERE pinjaman_id = $pId")->fetchColumn();
            $db->prepare("UPDATE pinjaman SET status = ? WHERE id = ?")->execute([($paid >= $plaf ? 'lunas' : 'berjalan'), $pId]);
        }
        set_flash('success', "Angsuran ke-{$angsuran_ke} berhasil diperbarui dan status pinjaman disesuaikan.");
    }
    redirect('pinjaman.php');
}

// 2b. Handle Hapus Angsuran dari Detail Portofolio Pinjaman
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'hapus_angsuran_detail') {
    $angsuran_id = (int)($_POST['angsuran_id'] ?? 0);
    if ($angsuran_id > 0) {
        $stmtGet = $db->prepare("SELECT pinjaman_id, tanggal_bayar FROM angsuran WHERE id = ?");
        $stmtGet->execute([$angsuran_id]);
        $angRow = $stmtGet->fetch(PDO::FETCH_ASSOC);
        if ($angRow) {
            reject_if_period_locked($angRow['tanggal_bayar'], 'pinjaman.php');
        }
        $pId = (int)($angRow['pinjaman_id'] ?? 0);
        if ($pId > 0) {
            $db->prepare("DELETE FROM angsuran WHERE id = ?")->execute([$angsuran_id]);
            $plaf = (float)$db->query("SELECT jumlah_pinjaman FROM pinjaman WHERE id = $pId")->fetchColumn();
            $paid = (float)$db->query("SELECT COALESCE(SUM(angsuran_pokok),0) FROM angsuran WHERE pinjaman_id = $pId")->fetchColumn();
            $db->prepare("UPDATE pinjaman SET status = ? WHERE id = ?")->execute([($paid >= $plaf ? 'lunas' : 'berjalan'), $pId]);
            set_flash('success', 'Riwayat angsuran berhasil dihapus dan status pinjaman diperbarui.');
        }
    }
    redirect('pinjaman.php');
}

// 2. Handle Edit Data Pinjaman
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit_pinjaman') {
    $pinjaman_id = (int)($_POST['pinjaman_id'] ?? 0);
    $anggota_id = (int)($_POST['anggota_id'] ?? 0);

    // Bersihkan nominal plafon pinjaman jika ada Rp dan titik ribuan
    $rawJumlah = str_replace(['Rp', '.', ' '], '', $_POST['jumlah_pinjaman'] ?? '0');
    $rawJumlah = str_replace(',', '.', $rawJumlah);
    $jumlah_pinjaman = (float)$rawJumlah;

    $lama_bulan = (int)$_POST['lama_bulan'];

    $rawBunga = str_replace(',', '.', $_POST['bunga_persen'] ?? '0.8');
    $bunga_persen = (float)$rawBunga;
    if ($bunga_persen <= 0) $bunga_persen = 0.8;

    $rawAsuransi = str_replace(['Rp', '.', ' '], '', $_POST['asuransi'] ?? '0');
    $rawAsuransi = str_replace(',', '.', $rawAsuransi);
    $asuransi = (float)$rawAsuransi;

    $tanggal_pengajuan = parse_dmy_to_ymd($_POST['tanggal_pengajuan'] ?? '');
    $tanggal_pencairan = parse_dmy_to_ymd($_POST['tanggal_pencairan'] ?? $tanggal_pengajuan);
    $status = in_array($_POST['status'] ?? '', ['berjalan', 'lunas']) ? $_POST['status'] : 'berjalan';
    $keterangan = trim($_POST['keterangan'] ?? '');

    // Perhitungan pinjaman flat ulang
    $angsuran_pokok = ($lama_bulan > 0) ? ($jumlah_pinjaman / $lama_bulan) : 0;
    $angsuran_bunga = $jumlah_pinjaman * ($bunga_persen / 100);
    $total_angsuran_bulanan = $angsuran_pokok + $angsuran_bunga;
    $total_harus_dibayar = $total_angsuran_bulanan * $lama_bulan;

    if ($pinjaman_id > 0 && $anggota_id > 0 && $jumlah_pinjaman > 0 && $lama_bulan > 0) {
        $stOldP = $db->prepare("SELECT COALESCE(tanggal_pencairan, tanggal_pengajuan) FROM pinjaman WHERE id = ?");
        $stOldP->execute([$pinjaman_id]);
        reject_if_period_locked([$stOldP->fetchColumn(), $tanggal_pencairan], 'pinjaman.php');
        $stmt = $db->prepare("UPDATE pinjaman SET 
            anggota_id = ?,
            jumlah_pinjaman = ?, 
            bunga_persen = ?, 
            lama_bulan = ?, 
            angsuran_pokok = ?, 
            angsuran_bunga = ?, 
            total_angsuran_bulanan = ?, 
            total_harus_dibayar = ?, 
            tanggal_pengajuan = ?, 
            tanggal_pencairan = ?, 
            status = ?, 
            keterangan = ?, 
            asuransi = ? 
            WHERE id = ?");
        $stmt->execute([
            $anggota_id,
            $jumlah_pinjaman,
            $bunga_persen,
            $lama_bulan,
            $angsuran_pokok,
            $angsuran_bunga,
            $total_angsuran_bulanan,
            $total_harus_dibayar,
            $tanggal_pengajuan,
            $tanggal_pencairan,
            $status,
            $keterangan,
            $asuransi,
            $pinjaman_id
        ]);
        set_flash('success', 'Data pinjaman berhasil diperbarui.');
    } else {
        set_flash('error', 'Data pinjaman tidak valid atau belum lengkap.');
    }
    redirect('pinjaman.php');
}

// 3. Handle Hapus Pinjaman
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'hapus_pinjaman') {
    $pinjamanId = (int)($_POST['pinjaman_id'] ?? 0);
    if ($pinjamanId > 0) {
        $stOldP = $db->prepare("SELECT COALESCE(tanggal_pencairan, tanggal_pengajuan) FROM pinjaman WHERE id = ?");
        $stOldP->execute([$pinjamanId]);
        reject_if_period_locked($stOldP->fetchColumn(), 'pinjaman.php');
        $db->prepare("DELETE FROM angsuran WHERE pinjaman_id = ?")->execute([$pinjamanId]);
        $db->prepare("DELETE FROM pinjaman WHERE id = ?")->execute([$pinjamanId]);
        set_flash('success', 'Data pinjaman dan seluruh riwayat pembayarannya berhasil dihapus.');
    } else {
        set_flash('error', 'ID pinjaman tidak valid.');
    }
    redirect('pinjaman.php');
}

// Ambil daftar seluruh anggota (kecualikan yang sudah dihapus di tahun aktif)
$daftarAnggota = $db->query("SELECT id, no_anggota, nama, tanggal_lahir FROM anggota WHERE status = 'aktif' AND deleted_at IS NULL ORDER BY nama ASC")->fetchAll();
$semuaAnggotaPinj = $db->query("SELECT id, no_anggota, nama, tanggal_lahir FROM anggota WHERE deleted_at IS NULL ORDER BY nama ASC")->fetchAll();

// Filter & Sort Portofolio Pinjaman
$filterStatus = $_GET['status'] ?? 'semua';
if (!in_array($filterStatus, ['semua', 'berjalan', 'lunas'])) {
    $filterStatus = 'semua';
}
$sortBy = $_GET['sort'] ?? 'id';
if (!in_array($sortBy, ['id', 'no_pinjaman', 'tanggal', 'nama'])) {
    $sortBy = 'id';
}
$sortDir = strtolower($_GET['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
$dirSql = strtoupper($sortDir);

$orderMapPinj = [
    'no_pinjaman' => "p.no_pinjaman $dirSql, p.id DESC",
    'tanggal'     => "COALESCE(p.tanggal_pencairan, p.tanggal_pengajuan) $dirSql, p.id DESC",
    'nama'        => "a.nama $dirSql, p.id DESC",
    'id'          => "p.id DESC",
];
$orderByPinjSql = $orderMapPinj[$sortBy];

// Filter Bulan & Tahun (default Semua Tahun agar kontrak aktif tahun sebelumnya tetap tampil)
$tahunBukuAktif = get_tahun_buku_aktif();
$bulanShortMap = [1=>'Jan',2=>'Feb',3=>'Mar',4=>'Apr',5=>'Mei',6=>'Jun',7=>'Jul',8=>'Ags',9=>'Sep',10=>'Okt',11=>'Nov',12=>'Des'];

if (isset($_GET['reset_filter'])) {
    clear_period_filter('pinjaman');
    redirect('pinjaman.php');
}
if (isset($_GET['filter_bulan']) || isset($_GET['filter_tahun'])) {
    $rawBlnIn = $_GET['filter_bulan'] ?? '';
    save_period_filter('pinjaman', [
        'bulan' => is_array($rawBlnIn) ? implode(',', $rawBlnIn) : (string)$rawBlnIn,
        'tahun' => $_GET['filter_tahun'] ?? 'semua'
    ]);
} else {
    $savedPinjFlt = get_saved_period_filter('pinjaman');
    if (!empty($savedPinjFlt)) {
        $_GET['filter_bulan'] = $savedPinjFlt['bulan'] ?? '';
        $_GET['filter_tahun'] = $savedPinjFlt['tahun'] ?? 'semua';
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

$filterTahunRaw = $_GET['filter_tahun'] ?? 'semua';
$filterTahun = ($filterTahunRaw !== 'semua' && is_numeric($filterTahunRaw)) ? (int)$filterTahunRaw : 'semua';

$activeFilterLabel = (empty($filterBulanArr) ? 'Semua Bulan' : implode(', ', array_map(fn($m) => $bulanShortMap[$m], $filterBulanArr)))
    . ' • ' . ($filterTahun === 'semua' ? 'Semua Tahun' : (string)$filterTahun);

$availYearsPinj = [$tahunBukuAktif => true, (int)date('Y') => true];

// Ambil list seluruh pinjaman beserta akumulasi angsuran terbayar
$allPinjaman = $db->query("
    SELECT p.*, a.nama as nama_anggota, a.no_anggota,
            COALESCE(SUM(ag.jumlah_bayar), 0) as total_dibayar,
            COALESCE(SUM(ag.angsuran_pokok), 0) as pokok_dibayar,
            COUNT(ag.id) as kali_angsuran
    FROM pinjaman p
    JOIN anggota a ON p.anggota_id = a.id
    LEFT JOIN angsuran ag ON p.id = ag.pinjaman_id
    GROUP BY p.id
    ORDER BY $orderByPinjSql
")->fetchAll();

// Terapkan filter status & periode (bulan/tahun pencairan)
$listPinjaman = [];
foreach ($allPinjaman as $pRow) {
    $tglRef = $pRow['tanggal_pencairan'] ?: $pRow['tanggal_pengajuan'];
    $tsRef = $tglRef ? strtotime($tglRef) : false;
    if ($tsRef) {
        $yrP = (int)date('Y', $tsRef);
        if ($yrP >= 2000 && $yrP <= 2100) $availYearsPinj[$yrP] = true;
    }
    if ($filterTahun !== 'semua' && (!$tsRef || (int)date('Y', $tsRef) !== $filterTahun)) continue;
    if (!empty($filterBulanArr) && (!$tsRef || !in_array((int)date('n', $tsRef), $filterBulanArr, true))) continue;

    $sisaP = (float)$pRow['jumlah_pinjaman'] - (float)$pRow['pokok_dibayar'];
    $isLun = ($sisaP <= 0) || ($pRow['status'] === 'lunas');
    if ($filterStatus === 'lunas' && !$isLun) continue;
    if ($filterStatus === 'berjalan' && $isLun) continue;
    $resAgPinj = resolve_anggota_by_date($pRow['anggota_id'] ?? 0, $tglRef ?? '', $pRow['nama_anggota'] ?? '', $pRow['no_anggota'] ?? '');
    $pRow['nama_anggota'] = $resAgPinj['nama'];
    $pRow['no_anggota'] = $resAgPinj['no_anggota'];
    $listPinjaman[] = $pRow;
}
krsort($availYearsPinj);

// Handle Export Excel (.xlsx)
if (isset($_GET['export']) && in_array($_GET['export'], ['xlsx', 'csv'])) {
    $rowsExcel = [
        ['No. Pinjaman', 'No. Anggota', 'Nama Anggota', 'Tgl Pencairan', 'Plafon Pinjaman (Rp)', 'Tenor (Bulan)', 'Bunga (%/bln)', 'Cicilan/Bulan (Rp)', 'Total Dibayar (Rp)', 'Sisa Pinjaman (Rp)', 'Status']
    ];
    foreach ($listPinjaman as $p) {
        $sisaPokok = (float)$p['jumlah_pinjaman'] - (float)$p['pokok_dibayar'];
        $isLunas = ($sisaPokok <= 0) || ($p['status'] === 'lunas');
        $rowsExcel[] = [
            $p['no_pinjaman'],
            $p['no_anggota'],
            $p['nama_anggota'],
            date('d/m/Y', strtotime($p['tanggal_pencairan'] ?? $p['tanggal_pengajuan'])),
            (float)$p['jumlah_pinjaman'],
            (int)$p['lama_bulan'],
            (float)$p['bunga_persen'],
            (float)$p['total_angsuran_bulanan'],
            (float)$p['total_dibayar'],
            $sisaPokok,
            $isLunas ? 'Lunas' : 'Berjalan'
        ];
    }
    $colWidths = [18, 15, 28, 15, 20, 14, 14, 18, 18, 18, 12];
    $xlsxBin = xlsx_generate_binary($rowsExcel, $colWidths);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="Data_Portofolio_Pinjaman_' . date('Ymd_His') . '.xlsx"');
    header('Content-Length: ' . strlen($xlsxBin));
    header('Cache-Control: max-age=0');
    echo $xlsxBin;
    exit;
}

function pinj_sort_url($col, $currentSort, $currentDir, $currentStatus) {
    $nextDir = ($currentSort === $col && $currentDir === 'asc') ? 'desc' : 'asc';
    return 'pinjaman.php?' . http_build_query([
        'status' => $currentStatus,
        'sort' => $col,
        'dir' => $nextDir,
    ]);
}
function pinj_sort_icon($col, $currentSort, $currentDir) {
    if ($currentSort !== $col) return '<span style="opacity:0.4; font-size:0.75rem;">&#8645;</span>';
    return $currentDir === 'asc' ? '<span style="color:var(--primary); font-size:0.8rem;">&#9650;</span>' : '<span style="color:var(--primary); font-size:0.8rem;">&#9660;</span>';
}

// Detail rincian angsuran pinjaman kini dimuat on-demand via admin/ajax_detail.php?type=pinjaman&id=...
// (menghilangkan ~834 KB inline JSON dari setiap page load)

$pageTitle = 'Pinjaman Anggota';
$pageSubtitle = 'Input pinjaman baru dan pantau status sisa pinjaman berjalan';
$activePage = 'pinjaman';

require_once __DIR__ . '/header.php';
?>

<style>
.loan-row-clickable {
  transition: background-color 0.15s ease;
}
.loan-row-clickable:hover {
  background-color: #f1f5f9 !important;
}
.th-sort-link {
  color: inherit;
  text-decoration: none;
  display: inline-flex;
  align-items: center;
  gap: 4px;
}
.th-sort-link:hover {
  color: var(--primary);
}
#tablePinjaman {
  width: 100%;
  table-layout: fixed;
  font-size: 0.74rem;
}
#tablePinjaman th,
#tablePinjaman td {
  padding: 5px 5px !important;
  vertical-align: middle;
}
#tablePinjaman td.col-nama-pinj {
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
</style>

<!-- Print-Only Header Resmi -->
<?php $koperasiPinj = get_koperasi_info(); ?>
<div class="print-header">
  <h2><?= htmlspecialchars($koperasiPinj['nama_koperasi']) ?></h2>
  <p><?= htmlspecialchars($koperasiPinj['alamat']) ?><?= !empty($koperasiPinj['telepon']) ? ' &bull; Telp: ' . htmlspecialchars($koperasiPinj['telepon']) : '' ?></p>
  <p>Data Portofolio Pinjaman Anggota &bull; Dicetak: <?= date('d/m/Y H:i') ?></p>
</div>

<!-- Action Bar -->
<div class="card" style="margin-bottom: 24px;">
  <div class="pot-header-bar no-print">
    <div class="pot-header-left">
      <div>
        <h3 style="margin: 0; font-size: 1.02rem;">Data Portofolio Pinjaman</h3>
        <p style="margin: 2px 0 0 0; font-size: 0.78rem; color: var(--text-muted);">Menampilkan <strong id="pinjamanVisibleCount"><?= count($listPinjaman) ?></strong><span id="pinjamanTotalSuffix"></span> pinjaman (<?= htmlspecialchars($activeFilterLabel) ?>)</p>
      </div>
      <div class="pot-header-actions">
        <input type="text" id="pinjamanQuickSearch" class="form-control" style="width: 210px; height: 32px; padding: 4px 10px; font-size: 0.8rem;" placeholder="Cari nomor/nama...">
        <a href="pinjaman.php?filter_bulan=<?= urlencode(implode(',', $filterBulanArr)) ?>&filter_tahun=<?= urlencode($filterTahun === 'semua' ? 'semua' : (string)$filterTahun) ?>&export=xlsx" class="btn btn-secondary" style="border: 1px solid #cbd5e1; background: #ffffff;">
          <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
          Excel
        </a>
        <button type="button" class="btn btn-secondary" onclick="window.print()" style="border: 1px solid #cbd5e1; background: #ffffff;">
          <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
          Cetak
        </button>
        <?php if ($canEditSp): ?>
        <button type="button" class="btn btn-primary" onclick="openModal('modalTambahPinjaman'); updateLoanEstimasi();">
          <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
          Input Pinjaman Baru
        </button>
        <?php endif; ?>
      </div>
    </div>

    <form method="GET" action="pinjaman.php" id="formPinjamanFilter" style="margin: 0; flex-shrink: 0;">
      <input type="hidden" name="filter_bulan" id="hidPinjamanFilterBulan" value="<?= htmlspecialchars(implode(',', $filterBulanArr)) ?>">
      <div class="pot-filter-grid">
        <div>
          <div class="pot-filter-group-title">Bulan</div>
          <div class="pot-pill-grid-6">
            <?php for ($m = 1; $m <= 12; $m++):
              $isBlnOn = in_array($m, $filterBulanArr, true);
            ?>
              <button type="button" class="pot-pill-btn <?= $isBlnOn ? 'active' : '' ?>" onclick="togglePinjamanBulan(<?= $m ?>, this)">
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
              <?php foreach (array_keys($availYearsPinj) as $yr): ?>
                <option value="<?= (int)$yr ?>" <?= ($filterTahun === (int)$yr) ? 'selected' : '' ?>><?= (int)$yr ?></option>
              <?php endforeach; ?>
            </select>
            <button type="submit" class="pot-pill-btn" style="color: #ffffff; border-color: #059669; background: #059669; font-weight: 700;">Oke</button>
          </div>
        </div>
      </div>
    </form>
  </div>

  <script>
  window.togglePinjamanBulan = function(blnNum, btnEl) {
    const hid = document.getElementById('hidPinjamanFilterBulan');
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

  <div class="table-freeze-container" id="pinjamanFreezeContainer" style="overflow-x: hidden;">
    <table class="table" id="tablePinjaman">
      <thead>
        <tr>
          <th class="th-excel-filter" data-excel-col="no_pinjaman" data-excel-label="No. Pinjaman" style="width: 112px; line-height: 1.2;">
            <div class="th-excel-wrap"><span>No.<br>Pinjaman</span><button type="button" class="excel-th-btn no-print" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="nama" data-excel-label="Nama Anggota" style="width: 19%; line-height: 1.2;">
            <div class="th-excel-wrap"><span>Nama<br>Anggota</span><button type="button" class="excel-th-btn no-print" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="tgl_cair" data-excel-label="Tgl Cair" style="width: 82px; line-height: 1.2;">
            <div class="th-excel-wrap"><span>Tgl<br>Cair</span><button type="button" class="excel-th-btn no-print" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="plafon" data-excel-label="Plafon Pinjaman" style="width: 12%; text-align: right; line-height: 1.2;">
            <div class="th-excel-wrap right"><span>Plafon<br>Pinjaman</span><button type="button" class="excel-th-btn no-print" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th style="width: 12%; line-height: 1.2;">Tenor /<br>Bunga</th>
          <th style="width: 14%; text-align: right; line-height: 1.2;">Cicilan /<br>Bulan</th>
          <th class="th-excel-filter" data-excel-col="sisa" data-excel-label="Sisa Pinjaman" style="width: 12%; text-align: right; line-height: 1.2;">
            <div class="th-excel-wrap right"><span>Sisa<br>Pinjaman</span><button type="button" class="excel-th-btn no-print" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="status" data-excel-label="Status" style="width: 74px; text-align: center; line-height: 1.2;">
            <div class="th-excel-wrap center"><span>Status</span><button type="button" class="excel-th-btn no-print" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <?php if ($canEditSp): ?>
          <th class="no-print" style="width: 108px; text-align: center; line-height: 1.2;">Aksi</th>
          <?php endif; ?>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($listPinjaman)): ?>
          <tr><td colspan="<?= $canEditSp ? 9 : 8 ?>" style="text-align:center; padding:32px; color:var(--text-subtle);">Belum ada pinjaman yang terdaftar.</td></tr>
        <?php else: ?>
          <tr id="pinjamanFilterEmptyRow" style="display: none;">
            <td colspan="<?= $canEditSp ? 9 : 8 ?>" style="text-align:center; padding:28px; color:var(--text-subtle);">Tidak ada pinjaman yang cocok dengan filter / pencarian.</td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Modal Detail Rincian Pembayaran Pinjaman -->
<div class="modal-overlay" id="modalDetailPinjaman">
  <div class="modal-card" style="max-width: 960px; width: min(96vw, 960px);">
    <div class="modal-header" style="border-bottom: 1px solid var(--border-color); padding: 14px 18px;">
      <div style="display: flex; align-items: center; gap: 10px;">
        <div style="width: 38px; height: 38px; border-radius: 8px; background: #ecfdf5; color: var(--primary); display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
          <svg width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12h6m-6 4h6m2 5H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
        </div>
        <div>
          <h3 style="margin: 0; font-size: 1.15rem; font-weight: 700; color: var(--secondary);">Detail Portofolio Pinjaman</h3>
          <div style="font-size: 0.82rem; color: var(--text-muted); margin-top: 2px;">
            <span id="det_no_pinjaman" class="badge badge-info" style="font-weight: 700; font-size: 0.78rem;">-</span> &bull; 
            Peminjam: <strong id="det_nama_anggota" style="color: var(--secondary);">-</strong> (<span id="det_no_anggota">-</span>)
          </div>
        </div>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalDetailPinjaman')">&times;</button>
    </div>
    
    <div class="modal-body" style="padding: 14px 18px; max-height: calc(88vh - 120px); overflow-y: auto; overflow-x: hidden;">
      <!-- 3 Kartu Metrik Ringkasan Pinjaman -->
      <div style="display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: 10px; margin-bottom: 14px;">
        <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: var(--radius-sm); padding: 10px 12px; min-width: 0;">
          <div style="font-size: 0.7rem; text-transform: uppercase; letter-spacing: 0.4px; font-weight: 600; color: var(--text-muted);">Plafon Pokok</div>
          <div id="det_plafon" style="font-size: 1.05rem; font-weight: 800; color: var(--secondary); margin-top: 3px; white-space: nowrap;">Rp 0</div>
          <div style="font-size: 0.7rem; color: var(--text-subtle); margin-top: 2px;">Pencairan: <span id="det_tgl_cair">-</span></div>
        </div>
        <div style="background: #ecfdf5; border: 1px solid #bbf7d0; border-radius: var(--radius-sm); padding: 10px 12px; min-width: 0;">
          <div style="font-size: 0.7rem; text-transform: uppercase; letter-spacing: 0.4px; font-weight: 600; color: #166534;">Pokok Terbayar</div>
          <div id="det_pokok_terbayar" style="font-size: 1.05rem; font-weight: 800; color: #15803d; margin-top: 3px; white-space: nowrap;">Rp 0</div>
          <div style="font-size: 0.7rem; color: #166534; margin-top: 2px;">Terbayar <strong id="det_kali_angsuran">0</strong>x dari <span id="det_tenor_bln">0 Bulan</span></div>
        </div>
        <div style="background: #fef2f2; border: 1px solid #fecaca; border-radius: var(--radius-sm); padding: 10px 12px; min-width: 0;">
          <div style="font-size: 0.7rem; text-transform: uppercase; letter-spacing: 0.4px; font-weight: 600; color: #991b1b;">Sisa Pokok Pinjaman</div>
          <div id="det_sisa_pokok" style="font-size: 1.05rem; font-weight: 800; color: #b91c1c; margin-top: 3px; white-space: nowrap;">Rp 0</div>
          <div style="font-size: 0.7rem; margin-top: 2px;">Status: <span id="det_status_badge" class="badge badge-warning">-</span></div>
        </div>
      </div>

      <!-- Informasi Skema Angsuran & Ketentuan -->
      <div style="background: #f8fafc; border: 1px solid var(--border-color); border-radius: var(--radius-sm); padding: 14px 16px; margin-bottom: 20px;">
        <div style="font-weight: 700; color: var(--secondary); font-size: 0.88rem; margin-bottom: 12px; display: flex; align-items: center; gap: 6px;">
          <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
          Skema Cicilan & Biaya
        </div>
        <div style="display: grid; grid-template-columns: repeat(2, 1fr); gap: 10px 20px; font-size: 0.84rem;">
          <div>
            <span style="color: var(--text-muted); display: block; font-size: 0.76rem;">Tenor & Suku Bunga</span>
            <strong id="det_tenor_bunga" style="color: var(--secondary);">-</strong>
          </div>
          <div>
            <span style="color: var(--text-muted); display: block; font-size: 0.76rem;">Total Cicilan Bulanan</span>
            <strong id="det_cicilan_bulanan" style="color: var(--primary); font-size: 0.95rem;">-</strong>
          </div>
          <div>
            <span style="color: var(--text-muted); display: block; font-size: 0.76rem;">Rincian Cicilan (Pokok + Bunga)</span>
            <span id="det_rincian_angsuran_bln" style="font-weight: 600; color: var(--secondary);">-</span>
          </div>
          <div>
            <span style="color: var(--text-muted); display: block; font-size: 0.76rem;">Total Kewajiban Pelunasan</span>
            <span id="det_total_kewajiban" style="font-weight: 600; color: var(--secondary);">-</span>
          </div>
          <div>
            <span style="color: var(--text-muted); display: block; font-size: 0.76rem;">Biaya Asuransi</span>
            <span id="det_asuransi" style="font-weight: 600; color: var(--secondary);">-</span>
          </div>
          <div>
            <span style="color: var(--text-muted); display: block; font-size: 0.76rem;">Keterangan</span>
            <span id="det_keterangan" style="color: var(--text-main);">-</span>
          </div>
        </div>
      </div>

      <!-- Riwayat Angsuran Terdaftar -->
      <div>
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
          <div style="font-weight: 700; color: var(--secondary); font-size: 0.88rem; display: flex; align-items: center; gap: 6px;">
            <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            Riwayat Pembayaran Angsuran
          </div>
          <span id="det_riwayat_count" class="badge badge-info" style="font-weight: 600; font-size: 0.75rem;">0 Pembayaran</span>
        </div>

        <div class="table-freeze-container" style="max-height: 260px; overflow-y: auto; overflow-x: hidden; border: 1px solid var(--border-color); border-radius: var(--radius-sm);">
          <table class="table" style="width: 100%; table-layout: fixed; margin-bottom: 0; font-size: 0.74rem;">
            <thead style="position: sticky; top: 0; z-index: 2; background: #f8fafc;">
              <tr>
                <th style="width: 44px; text-align: center; padding: 6px 3px;">Ke</th>
                <th style="width: 82px; padding: 6px 4px;">Tgl</th>
                <th style="width: 17%; text-align: right; padding: 6px 5px;">Pokok</th>
                <th style="width: 15%; text-align: right; padding: 6px 5px;">Bunga</th>
                <th style="width: 18%; text-align: right; padding: 6px 5px;">Sisa</th>
                <th style="width: 19%; padding: 6px 5px;">Keterangan</th>
                <?php if ($canEditSp): ?>
                <th style="width: 64px; text-align: center; padding: 6px 3px;">Aksi</th>
                <?php endif; ?>
              </tr>
            </thead>
            <tbody id="det_riwayat_tbody">
              <!-- Diisi oleh JS openDetailPinjaman -->
            </tbody>
          </table>
        </div>
        <form method="POST" action="pinjaman.php" id="formHapusAngsDetail" style="display: none;">
          <?= csrf_field() ?>
          <input type="hidden" name="action" value="hapus_angsuran_detail">
          <input type="hidden" name="angsuran_id" id="hapus_angs_detail_id">
        </form>
      </div>
    </div>

    <div class="modal-footer" style="padding: 14px 24px; border-top: 1px solid var(--border-color); display: flex; justify-content: space-between; align-items: center;">
      <button type="button" class="btn btn-outline" onclick="closeModal('modalDetailPinjaman')">Tutup</button>
      <div id="det_action_buttons">
        <!-- Tombol Aksi Dinamis -->
      </div>
    </div>
  </div>
</div>

<!-- Modal Edit Angsuran Inline (Dinamis: Form Potongan vs Form Kas SP) -->
<div class="modal-overlay" id="modalEditAngsuranDetail" style="z-index: 1100;">
  <div class="modal-card" style="max-width: 540px;">
    <div class="modal-header">
      <div style="display: flex; align-items: center; gap: 8px;">
        <span style="display: flex; align-items: center; justify-content: center; width: 32px; height: 32px; border-radius: 50%; background: #ecfdf5; color: var(--primary);">
          <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
        </span>
        <h3 id="ead_modal_title" style="margin: 0;">Edit Pembayaran Angsuran</h3>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalEditAngsuranDetail')">&times;</button>
    </div>
    <form method="POST" action="pinjaman.php">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="edit_angsuran_detail">
      <input type="hidden" name="angsuran_id" id="ead_id">
      <input type="hidden" name="pinjaman_id" id="ead_pinjaman_id" required>
      <input type="hidden" name="is_potongan_mode" id="ead_is_potongan" value="0">
      <div class="modal-body" style="padding: 16px 20px;">
        <div class="form-group" style="position: relative; margin-bottom: 10px;">
          <label class="form-label" style="margin-bottom: 4px;">Pilih / Ubah Data Pinjaman & Anggota *</label>
          <div id="eadPinjTrigger" class="form-control" style="cursor: pointer; display: flex; align-items: center; justify-content: space-between; min-height: 40px; padding: 7px 12px; background: #fff; user-select: none;">
            <span id="eadPinjTriggerText" style="color: var(--secondary); font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">-- Pilih Pinjaman Anggota --</span>
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="color: var(--text-muted); flex-shrink: 0; margin-left: 8px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
          </div>
          <div id="eadPinjMenu" style="display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1px solid var(--border-color); border-radius: var(--radius-sm); box-shadow: 0 10px 25px -5px rgba(0,0,0,0.12); z-index: 1200; overflow: hidden;">
            <div style="padding: 8px 10px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
              <input type="text" id="eadPinjSearch" class="form-control form-control-sm" placeholder="Ketik no. pinjaman atau nama anggota..." autocomplete="off">
            </div>
            <div id="eadPinjList" style="max-height: 220px; overflow-y: auto;"></div>
          </div>
        </div>

        <!-- Baris 2: Angsuran Ke + (Tanggal Bayar jika Potongan | Keterangan jika Kas SP) -->
        <div class="form-row">
          <div class="form-col form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 4px;">Angsuran Ke- *</label>
            <input type="number" name="angsuran_ke" id="ead_ke" class="form-control" min="1" required style="font-weight: 700;">
          </div>
          <div class="form-col form-group" id="ead_col_ket_sp" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 4px;">Keterangan</label>
            <input type="text" name="keterangan" id="ead_ket" class="form-control" placeholder="Masukkan keterangan...">
          </div>
          <div class="form-col form-group" id="ead_col_tgl_pot_slot" style="margin-bottom: 10px; display: none;"></div>
        </div>

        <!-- Baris 3: Angsuran Pokok + Angsuran Bunga -->
        <div class="form-row">
          <div class="form-col form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 4px;">Angsuran Pokok (Rp) *</label>
            <input type="text" name="angsuran_pokok" id="ead_pokok" class="form-control" oninput="formatRupiahInput(this); hitungTotalEad();" required style="font-weight: 700;">
          </div>
          <div class="form-col form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 4px;">Angsuran Bunga (Rp) *</label>
            <input type="text" name="angsuran_bunga" id="ead_bunga" class="form-control" oninput="formatRupiahInput(this); hitungTotalEad();" required style="font-weight: 700;">
          </div>
        </div>

        <!-- Baris 4: Total Pembayaran + (Tanggal Bayar jika Kas SP; full-width jika Potongan) -->
        <div class="form-row" id="ead_row_total_tgl">
          <div class="form-col form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 4px;">Total Pembayaran (Rp) *</label>
            <input type="text" id="ead_total" class="form-control" readonly style="font-weight: 800; color: #059669; background: #ecfdf5; border-color: #a7f3d0;">
          </div>
          <div class="form-col form-group" id="ead_col_tgl_sp_slot" style="margin-bottom: 10px;">
            <div id="ead_tgl_field_wrap">
              <label class="form-label" style="margin-bottom: 4px;">Tanggal Bayar *</label>
              <div class="input-date-dmy" style="position: relative; display: flex; align-items: center;">
                <input type="text" name="tanggal_bayar" id="ead_tgl" class="form-control date-dmy-input" placeholder="dd/mm/yyyy" maxlength="10" oninput="formatDmyInput(this)" required style="padding-right: 40px; font-weight: 600;">
                <button type="button" class="btn-date-picker" tabindex="-1" onclick="triggerDatePicker(this)" style="position: absolute; right: 4px; background: none; border: none; padding: 6px 8px; cursor: pointer; color: var(--text-muted);" title="Buka Kalender">
                  <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                </button>
                <input type="date" id="ead_tgl_native" class="native-date-hidden" tabindex="-1" onchange="syncNativeToDmy(this)" style="position: absolute; right: 0; bottom: 0; width: 0; height: 0; opacity: 0; border: none; pointer-events: none;">
              </div>
            </div>
          </div>
        </div>

        <!-- Blok Khusus Mode Potongan: Keterangan (Gaji/TPP) + Bulan & Tahun -->
        <div id="ead_potongan_block" style="display: none;">
          <div class="form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 6px;">Keterangan *</label>
            <div class="radio-pill-group">
              <label class="radio-pill-box">
                <input type="radio" name="pot_metode" value="Gaji" id="ead_pot_gaji" checked>
                <span class="radio-pill-text">Gaji</span>
              </label>
              <label class="radio-pill-box">
                <input type="radio" name="pot_metode" value="TPP" id="ead_pot_tpp">
                <span class="radio-pill-text">TPP</span>
              </label>
            </div>
          </div>
          <div class="form-row">
            <div class="form-col form-group" style="margin-bottom: 4px;">
              <label class="form-label" style="margin-bottom: 4px;">Bulan (1–12) *</label>
              <input type="number" name="pot_bulan" id="ead_pot_bulan" class="form-control" min="1" max="12" value="<?= (int)date('n') ?>">
            </div>
            <div class="form-col form-group" style="margin-bottom: 4px;">
              <label class="form-label" style="margin-bottom: 4px;">Tahun *</label>
              <input type="number" name="pot_tahun" id="ead_pot_tahun" class="form-control" min="2000" max="2100" value="<?= (int)date('Y') ?>">
            </div>
          </div>
        </div>
      </div>
      <div class="modal-footer" style="padding: 12px 20px;">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalEditAngsuranDetail')">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Perubahan</button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Input Pinjaman Baru (Identik dengan Laporan Kas SP) -->
<div class="modal-overlay" id="modalTambahPinjaman">
  <div class="modal-card modal-compact-kas" style="max-width: 600px;">
    <div class="modal-header" style="padding: 13px 20px;">
      <h3>Penerbitan Pinjaman Baru</h3>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalTambahPinjaman')">&times;</button>
    </div>
    <form method="POST" action="pinjaman.php">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="tambah_pinjaman">
      <div class="modal-body" style="padding: 14px 20px; max-height: 82vh;">
        
        <div class="form-group" style="position: relative; margin-bottom: 10px;">
          <label class="form-label" style="margin-bottom: 4px;">Pilih Anggota Peminjam *</label>
          <input type="hidden" name="anggota_id" id="hidden_anggota_id" required>

          <div id="anggotaDropdownTrigger" class="form-control" style="cursor: pointer; display: flex; align-items: center; justify-content: space-between; min-height: 36px; padding: 6px 12px; background: #fff; user-select: none;">
            <span id="anggotaTriggerText" style="color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">
              -- Cari & Pilih Anggota Peminjam --
            </span>
            <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="color: var(--text-muted); flex-shrink: 0; margin-left: 8px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
          </div>

          <div id="anggotaDropdownMenu" style="display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1px solid var(--border-color); border-radius: var(--radius-sm); box-shadow: 0 10px 25px -5px rgba(0,0,0,0.12); z-index: 1050; overflow: hidden;">
            <div style="padding: 8px 10px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
              <div style="position: relative; display: flex; align-items: center;">
                <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="position: absolute; left: 10px; color: var(--text-muted); pointer-events: none;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                <input type="text" id="anggotaSearchInput" class="form-control form-control-sm" placeholder="Ketik nama atau nomor anggota..." style="padding-left: 32px; font-size: 0.84rem;" autocomplete="off">
              </div>
            </div>

            <div id="anggotaOptionsList" style="max-height: 200px; overflow-y: auto;"></div>
          </div>
        </div>

        <div class="modal-grid-2-fixed">
          <div class="form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 4px;">Jumlah / Plafon Pinjaman (Rp) *</label>
            <input type="text" id="calc_jumlah_pinjaman" name="jumlah_pinjaman" class="form-control" value="Rp 5.000.000" oninput="formatRupiahInput(this); autoHitungAsuransiPinj(false); updateLoanEstimasi();" required style="font-weight: 700; color: var(--secondary); padding: 7px 10px;">
          </div>
          <div class="form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 4px;">Asuransi Pinjaman (Rp)</label>
            <input type="text" id="calc_asuransi" name="asuransi" class="form-control" value="Rp 0" oninput="pinjAsuransiManual = true; formatRupiahInput(this); updateLoanEstimasi();" style="font-weight: 700; color: var(--secondary); padding: 7px 10px;">
            <small id="pinj_asuransi_hint" style="display: block; font-size: 0.7rem; color: var(--text-muted); margin-top: 2px;">Otomatis sesuai usia &amp; tenor (dapat diubah manual)</small>
          </div>
        </div>

        <div class="modal-grid-2-fixed">
          <div class="form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 4px;">Jangka Waktu (Tenor) *</label>
            <div style="position: relative; display: flex; align-items: center;">
              <input type="number" id="calc_tenor" name="lama_bulan" class="form-control" value="12" min="1" max="120" oninput="autoHitungAsuransiPinj(false); updateLoanEstimasi();" onchange="autoHitungAsuransiPinj(false); updateLoanEstimasi();" required style="padding: 7px 56px 7px 10px; font-weight: 700;">
              <span style="position: absolute; right: 10px; font-size: 0.8rem; font-weight: 600; color: var(--text-muted); pointer-events: none;">Bulan</span>
            </div>
          </div>
          <div class="form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 4px;">Bunga Pinjaman (% / Bulan) *</label>
            <div style="display: flex; align-items: center; gap: 6px;">
              <input type="number" id="calc_bunga" name="bunga_persen" class="form-control" value="0.8" step="0.1" readonly oninput="updateLoanEstimasi();" required style="font-weight: 700; padding: 7px 10px; background: #f1f5f9; color: #475569;">
              <button type="button" id="btnUnlockPinjBunga" class="btn btn-secondary btn-sm" onclick="toggleUnlockPinjBunga('calc_bunga', this)" title="Buka kunci agar bisa mengubah bunga" style="padding: 7px 9px; white-space: nowrap; flex-shrink: 0; font-size: 0.74rem;">
                🔒 Buka
              </button>
            </div>
          </div>
        </div>

        <div class="modal-grid-2-fixed">
          <div class="form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 4px;">Tanggal Pencairan *</label>
            <div class="input-date-dmy" style="position: relative; display: flex; align-items: center;">
              <input type="text" name="tanggal_pengajuan" class="form-control date-dmy-input" value="<?= date('d/m/Y') ?>" placeholder="dd/mm/yyyy" maxlength="10" oninput="formatDmyInput(this)" required style="padding: 7px 36px 7px 10px; font-weight: 600;">
              <button type="button" class="btn-date-picker" tabindex="-1" onclick="triggerDatePicker(this)" style="position: absolute; right: 4px; background: none; border: none; padding: 4px 6px; cursor: pointer; color: var(--text-muted); display: flex; align-items: center;" title="Buka Kalender">
                <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
              </button>
              <input type="date" class="native-date-hidden" tabindex="-1" value="<?= date('Y-m-d') ?>" onchange="syncNativeToDmy(this)" style="position: absolute; right: 0; bottom: 0; width: 0; height: 0; opacity: 0; border: none; pointer-events: none;">
            </div>
          </div>
          <div class="form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 4px;">Keterangan</label>
            <input type="text" name="keterangan" class="form-control" placeholder="Masukkan keterangan..." style="padding: 7px 10px;">
          </div>
        </div>

        <div style="background-color: var(--bg-subtle); border: 1px solid var(--border-color); border-radius: var(--radius-sm); padding: 10px 14px; margin-bottom: 0;">
          <h4 style="font-size:0.74rem; font-weight:700; color:var(--secondary); margin-bottom:6px; text-transform:uppercase;">
            Rincian Estimasi Cicilan Bulanan:
          </h4>
          <div style="display:grid; grid-template-columns: repeat(2, 1fr); gap: 5px 12px; font-size: 0.8rem;">
            <div>Pokok / Bulan: <strong id="sim_pokok_bulan" class="text-blue">Rp 0</strong></div>
            <div>Bunga / Bulan: <strong id="sim_bunga_bulan" class="text-blue">Rp 0</strong></div>
            <div>Biaya Asuransi: <strong id="sim_asuransi" class="text-green">Rp 0</strong></div>
            <div>Tenor Pinjaman: <strong id="sim_tenor" class="text-secondary">12 Bulan</strong></div>
            <div style="border-top: 1px solid var(--border-color); padding-top: 6px;">
              Cicilan / Bulan: <strong id="sim_total_bulan" style="font-size:0.92rem; color:var(--primary);">Rp 0</strong>
            </div>
            <div style="border-top: 1px solid var(--border-color); padding-top: 6px; font-size: 0.78rem; color: var(--text-muted);">
              Total Kembali: <span id="sim_total_kembali" style="font-weight:700; color:var(--secondary);">Rp 0</span>
            </div>
          </div>
        </div>

      </div>
      <div class="modal-footer" style="padding: 11px 20px;">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalTambahPinjaman')">Batal</button>
        <button type="submit" class="btn btn-primary">
          <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
          Terbitkan Pinjaman
        </button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Edit Data Pinjaman -->
<div class="modal-overlay" id="modalEditPinjaman">
  <div class="modal-card" style="max-width: 620px;">
    <div class="modal-header">
      <div style="display: flex; align-items: center; gap: 8px;">
        <span style="display: flex; align-items: center; justify-content: center; width: 32px; height: 32px; border-radius: 50%; background: #ecfdf5; color: var(--primary);">
          <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
        </span>
        <h3 style="margin: 0;">Edit Data Pinjaman</h3>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalEditPinjaman')">&times;</button>
    </div>
    <form method="POST" action="pinjaman.php">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="edit_pinjaman">
      <input type="hidden" name="pinjaman_id" id="edit_pinjaman_id">
      <input type="hidden" name="anggota_id" id="edit_pinjaman_anggota_id" required>
      <div class="modal-body">
        
        <!-- Pilih / Ubah Anggota Peminjam (Searchable) -->
        <div class="form-group" style="position: relative;">
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
            <label class="form-label" style="margin-bottom: 0;">Pilih / Ubah Anggota Peminjam *</label>
            <span id="edit_display_no_pinjaman" class="badge badge-info" style="font-size: 0.8rem; font-weight: 700;">-</span>
          </div>
          <div id="editPinjAnggotaTrigger" class="form-control" style="cursor: pointer; display: flex; align-items: center; justify-content: space-between; min-height: 42px; padding: 8px 12px; background: #fff; user-select: none;">
            <span id="editPinjAnggotaTriggerText" style="color: var(--secondary); font-weight: 600; white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">-- Pilih Anggota Peminjam --</span>
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="color: var(--text-muted); flex-shrink: 0; margin-left: 8px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
          </div>
          <div id="editPinjAnggotaMenu" style="display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1px solid var(--border-color); border-radius: var(--radius-sm); box-shadow: 0 10px 25px -5px rgba(0,0,0,0.12); z-index: 1050; overflow: hidden;">
            <div style="padding: 10px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
              <input type="text" id="editPinjAnggotaSearch" class="form-control form-control-sm" placeholder="Ketik nama atau nomor anggota..." autocomplete="off">
            </div>
            <div id="editPinjAnggotaList" style="max-height: 220px; overflow-y: auto;"></div>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Jumlah / Plafon Pinjaman (Rp) *</label>
            <input type="text" id="edit_jumlah_pinjaman" name="jumlah_pinjaman" class="form-control" placeholder="Contoh: Rp 10.000.000" oninput="formatRupiahInput(this); updateEditLoanEstimasi();" required style="font-weight: 700; color: var(--secondary);">
          </div>

          <div class="form-col form-group">
            <label class="form-label">Jangka Waktu (Tenor) *</label>
            <div style="position: relative; display: flex; align-items: center;">
              <input type="number" id="edit_tenor" name="lama_bulan" class="form-control" min="1" max="120" oninput="updateEditLoanEstimasi();" onchange="updateEditLoanEstimasi();" required style="padding-right: 60px; font-weight: 700;">
              <span style="position: absolute; right: 12px; font-weight: 600; color: var(--text-muted); pointer-events: none;">Bulan</span>
            </div>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Bunga Pinjaman (%) *</label>
            <div style="position: relative; display: flex; align-items: center;">
              <input type="text" id="edit_bunga" name="bunga_persen" class="form-control" oninput="updateEditLoanEstimasi();" required style="padding-right: 70px; font-weight: 700;">
              <span style="position: absolute; right: 12px; font-size: 0.8rem; font-weight: 600; color: var(--text-muted); pointer-events: none;">% / bln</span>
            </div>
          </div>

          <div class="form-col form-group">
            <label class="form-label">Biaya Asuransi (Rp)</label>
            <input type="text" id="edit_asuransi" name="asuransi" class="form-control" placeholder="Contoh: Rp 50.000" oninput="formatRupiahInput(this)" style="font-weight: 600;">
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Tanggal Pencairan *</label>
            <div class="input-date-dmy" style="position: relative; display: flex; align-items: center;">
              <input type="text" id="edit_tanggal_pengajuan" name="tanggal_pengajuan" class="form-control date-dmy-input" placeholder="dd/mm/yyyy" maxlength="10" oninput="formatDmyInput(this)" required style="padding-right: 40px; font-weight: 600;">
              <button type="button" class="btn-date-picker" tabindex="-1" onclick="triggerDatePicker(this)" style="position: absolute; right: 4px; background: none; border: none; padding: 6px 8px; cursor: pointer; color: var(--text-muted); display: flex; align-items: center;" title="Buka Kalender">
                <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
              </button>
              <input type="date" id="edit_tanggal_pengajuan_native" class="native-date-hidden" tabindex="-1" onchange="syncNativeToDmy(this)" style="position: absolute; right: 0; bottom: 0; width: 0; height: 0; opacity: 0; border: none; pointer-events: none;">
            </div>
          </div>

          <div class="form-col form-group">
            <label class="form-label">Status Pinjaman *</label>
            <select name="status" id="edit_status" class="form-select" required>
              <option value="berjalan">Berjalan (Aktif)</option>
              <option value="lunas">Lunas</option>
            </select>
          </div>
        </div>

        <!-- Box Simulasi Kalkulasi Otomatis -->
        <div style="background-color: #f0fdf4; border: 1px solid #bbf7d0; border-radius: var(--radius-sm); padding: 14px 16px; margin-bottom: 16px; font-size: 0.85rem;">
          <div style="font-weight: 700; color: #166534; margin-bottom: 8px;">Simulasi Kewajiban Angsuran:</div>
          <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px;">
            <div>Angsuran Pokok / bln: <strong id="edit_sim_pokok" style="color: var(--secondary);">Rp 0</strong></div>
            <div>Bunga / bln: <strong id="edit_sim_bunga" style="color: var(--secondary);">Rp 0</strong></div>
            <div>Total Tagihan / bln: <strong id="edit_sim_total_bln" style="color: var(--primary);">Rp 0</strong></div>
            <div>Total Harus Dibayar: <strong id="edit_sim_total_akhir" style="color: #1e40af;">Rp 0</strong></div>
          </div>
        </div>

        <div class="form-group" style="margin-bottom: 0;">
          <label class="form-label">Keterangan</label>
          <input type="text" id="edit_keterangan" name="keterangan" class="form-control" placeholder="Masukkan keterangan...">
        </div>

      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalEditPinjaman')">Batal</button>
        <button type="submit" class="btn btn-primary">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
          Simpan Perubahan
        </button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Hapus Pinjaman Modern -->
<div class="modal-overlay" id="modalHapusPinjaman">
  <div class="modal-card" style="max-width: 460px;">
    <div class="modal-header">
      <div style="display: flex; align-items: center; gap: 10px;">
        <span style="display: flex; align-items: center; justify-content: center; width: 34px; height: 34px; border-radius: 50%; background: #fee2e2; color: var(--danger);">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
        </span>
        <h3 style="margin: 0; color: var(--danger); font-size: 1.1rem;">Hapus Data Pinjaman</h3>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalHapusPinjaman')">&times;</button>
    </div>
    <form method="POST" action="pinjaman.php">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="hapus_pinjaman">
      <input type="hidden" name="pinjaman_id" id="hapus_pinjaman_id">
      <div class="modal-body">
        <p style="font-size: 0.95rem; color: var(--secondary); margin-bottom: 12px; line-height: 1.5;">
          Yakin ingin menghapus pinjaman <strong id="hapus_pinjaman_no"></strong> atas nama <strong id="hapus_pinjaman_nama"></strong>?
        </p>
        <div style="background-color: #fee2e2; border: 1px solid #fecaca; border-radius: var(--radius-sm); padding: 12px; font-size: 0.82rem; color: #991b1b; line-height: 1.5;">
          ⚠️ <strong>Peringatan:</strong> Seluruh riwayat pembayaran angsuran untuk pinjaman ini juga akan dihapus secara permanen.
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalHapusPinjaman')">Batal</button>
        <button type="submit" class="btn btn-danger">
          <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
          Ya, Hapus Pinjaman
        </button>
      </div>
    </form>
  </div>
</div>

<script>
// Fungsi Real-time Kalkulasi Estimasi Cicilan Pinjaman
window.updateLoanEstimasi = function() {
  const amountInput = document.getElementById('calc_jumlah_pinjaman');
  const tenorInput = document.getElementById('calc_tenor');
  const interestInput = document.getElementById('calc_bunga');
  const asuransiInput = document.getElementById('calc_asuransi');

  if (!amountInput || !tenorInput) return;

  const rawAmount = amountInput.value.replace(/[^0-9]/g, '');
  const amount = parseFloat(rawAmount) || 0;

  const months = parseInt(tenorInput.value) || 0;

  const rawRate = interestInput ? interestInput.value.toString().replace(',', '.') : '0.8';
  const rate = parseFloat(rawRate) || 0;

  const rawAsuransi = asuransiInput ? asuransiInput.value.replace(/[^0-9]/g, '') : '0';
  const asuransi = parseFloat(rawAsuransi) || 0;

  const pokokBulan = months > 0 ? (amount / months) : 0;
  const bungaBulan = amount * (rate / 100);
  const totalBulan = pokokBulan + bungaBulan;
  const totalPengembalian = totalBulan * months;

  const formatRp = (val) => 'Rp ' + Math.round(val).toLocaleString('id-ID');

  const elPokok = document.getElementById('sim_pokok_bulan');
  const elBunga = document.getElementById('sim_bunga_bulan');
  const elAsuransi = document.getElementById('sim_asuransi');
  const elTenor = document.getElementById('sim_tenor');
  const elTotal = document.getElementById('sim_total_bulan');
  const elKembali = document.getElementById('sim_total_kembali');

  if (elPokok) elPokok.textContent = formatRp(pokokBulan);
  if (elBunga) elBunga.textContent = formatRp(bungaBulan);
  if (elAsuransi) elAsuransi.textContent = formatRp(asuransi);
  if (elTenor) elTenor.textContent = (months > 0 ? months : 0) + ' Bulan';
  if (elTotal) elTotal.textContent = formatRp(totalBulan);
  if (elKembali) elKembali.textContent = formatRp(totalPengembalian);
};

const PINJ_ANGGOTA_AKTIF = <?= json_encode(array_map(fn($a) => ['id'=>(int)$a['id'],'no'=>$a['no_anggota'],'nama'=>$a['nama'],'dob'=>$a['tanggal_lahir'] ?? ''], $daftarAnggota), JSON_UNESCAPED_UNICODE) ?>;
const PINJ_TARIF_ASURANSI = <?= json_encode(get_tarif_asuransi(), JSON_UNESCAPED_UNICODE) ?>;
let pinjSelectedDob = '';
let pinjAsuransiManual = false;

window.toggleUnlockPinjBunga = function(inputId, btn) {
  const inp = document.getElementById(inputId);
  if (!inp) return;
  const isLocked = inp.hasAttribute('readonly');
  if (isLocked) {
    inp.removeAttribute('readonly');
    inp.style.background = '#ffffff';
    inp.style.color = 'var(--secondary)';
    inp.focus();
    inp.select();
    if (btn) btn.innerHTML = '🔓 Kunci';
  } else {
    inp.setAttribute('readonly', 'readonly');
    inp.style.background = '#f1f5f9';
    inp.style.color = '#475569';
    if (btn) btn.innerHTML = '🔒 Buka';
  }
};

function hitungUsiaDariDobPinj(dobStr) {
  if (!dobStr) return null;
  const d = new Date(dobStr + 'T00:00:00');
  if (isNaN(d.getTime())) return null;
  const now = new Date();
  let age = now.getFullYear() - d.getFullYear();
  const m = now.getMonth() - d.getMonth();
  if (m < 0 || (m === 0 && now.getDate() < d.getDate())) age--;
  return Math.max(0, age);
}

window.autoHitungAsuransiPinj = function(forceAuto) {
  if (forceAuto) pinjAsuransiManual = false;
  if (pinjAsuransiManual) return;
  const asurInp = document.getElementById('calc_asuransi');
  const hintEl = document.getElementById('pinj_asuransi_hint');
  if (!asurInp) return;

  const plafon = parseFloat((document.getElementById('calc_jumlah_pinjaman')?.value || '').replace(/[^0-9]/g, '')) || 0;
  const tenor = parseInt(document.getElementById('calc_tenor')?.value || '0', 10) || 0;
  const usia = hitungUsiaDariDobPinj(pinjSelectedDob);

  if (usia === null) {
    if (hintEl) hintEl.textContent = pinjSelectedDob === '' && document.getElementById('hidden_anggota_id')?.value
      ? 'Tanggal lahir anggota belum diisi — silakan isi asuransi manual'
      : 'Otomatis sesuai usia & tenor (dapat diubah manual)';
    return;
  }
  if (plafon <= 0 || tenor <= 0 || !PINJ_TARIF_ASURANSI.length) return;

  const sem = Math.max(1, Math.min(6, Math.ceil(tenor / 6)));
  let row = PINJ_TARIF_ASURANSI.find(r => usia >= Number(r.usia_min) && (r.usia_max === null || r.usia_max === '' || usia <= Number(r.usia_max)));
  if (!row) row = (usia < Number(PINJ_TARIF_ASURANSI[0].usia_min)) ? PINJ_TARIF_ASURANSI[0] : PINJ_TARIF_ASURANSI[PINJ_TARIF_ASURANSI.length - 1];
  const persen = parseFloat((row.sem && (row.sem[sem] ?? row.sem[String(sem)])) || 0);
  const nomAsur = Math.round(plafon * (persen / 100));
  asurInp.value = 'Rp ' + nomAsur.toLocaleString('id-ID');
  if (hintEl) {
    hintEl.innerHTML = 'Otomatis: Usia <strong>' + usia + ' thn</strong> &bull; Sem. ' + sem + ' &bull; Tarif <strong>' + persen.toString().replace('.', ',') + '%</strong>';
  }
};
const PINJ_SEMUA_ANGGOTA = <?= json_encode(array_map(fn($a) => ['id'=>(int)$a['id'],'no'=>$a['no_anggota'],'nama'=>$a['nama']], $semuaAnggotaPinj), JSON_UNESCAPED_UNICODE) ?>;
const PINJ_ALL_CONTRACTS = <?= json_encode(array_map(fn($p) => [
  'id'=>(int)$p['id'], 'no'=>$p['no_pinjaman'], 'nama'=>$p['nama_anggota'],
  'no_ag'=>$p['no_anggota'] ?? '-', 'status'=>$p['status'],
  'plafon'=>round((float)$p['jumlah_pinjaman']), 'cicilan'=>round((float)$p['total_angsuran_bulanan'])
], $listPinjaman), JSON_UNESCAPED_UNICODE) ?>;
let editPinjAnggotaDD = null;
let eadPinjDD = null;

document.addEventListener('DOMContentLoaded', function() {
  // Jalankan kalkulasi awal saat dokumen siap
  updateLoanEstimasi();

  const amountInput = document.getElementById('calc_jumlah_pinjaman');
  const tenorInput = document.getElementById('calc_tenor');
  const interestInput = document.getElementById('calc_bunga');
  const asuransiInput = document.getElementById('calc_asuransi');

  if (amountInput) amountInput.addEventListener('input', updateLoanEstimasi);
  if (tenorInput) {
    tenorInput.addEventListener('input', updateLoanEstimasi);
    tenorInput.addEventListener('change', updateLoanEstimasi);
  }
  if (interestInput) interestInput.addEventListener('input', updateLoanEstimasi);
  if (asuransiInput) asuransiInput.addEventListener('input', updateLoanEstimasi);

  const renderAgPinj = (it, esc) => `<div style="font-weight:700;color:var(--secondary);font-size:0.86rem;">${esc(it.nama)}</div><div style="font-size:0.74rem;color:var(--text-muted);margin-top:1px;">No. Anggota: <strong style="color:var(--primary);">${esc(it.no)}</strong></div>`;
  const fmtRpPinj = (n) => 'Rp ' + Math.round(Number(n) || 0).toLocaleString('id-ID');

  if (typeof initDynamicSearchDropdown === 'function') {
    initDynamicSearchDropdown({
      triggerId: 'anggotaDropdownTrigger',
      menuId: 'anggotaDropdownMenu',
      searchId: 'anggotaSearchInput',
      listId: 'anggotaOptionsList',
      itemClass: 'anggota-option',
      clearLabel: '-- Batalkan Pilihan --',
      emptyText: 'Tidak ada anggota yang cocok.',
      items: PINJ_ANGGOTA_AKTIF,
      renderItem: renderAgPinj,
      onPick: (it) => {
        const hid = document.getElementById('hidden_anggota_id');
        const txt = document.getElementById('anggotaTriggerText');
        if (it) {
          hid.value = it.id;
          pinjSelectedDob = it.dob || '';
          txt.innerHTML = '<strong>' + it.no + '</strong> - ' + it.nama;
          txt.style.color = 'var(--secondary)';
          autoHitungAsuransiPinj(true);
          updateLoanEstimasi();
        } else {
          hid.value = '';
          pinjSelectedDob = '';
          txt.textContent = '-- Cari & Pilih Anggota Peminjam --';
          txt.style.color = 'var(--text-muted)';
          autoHitungAsuransiPinj(true);
          updateLoanEstimasi();
        }
      }
    });

    editPinjAnggotaDD = initDynamicSearchDropdown({
      triggerId: 'editPinjAnggotaTrigger',
      menuId: 'editPinjAnggotaMenu',
      searchId: 'editPinjAnggotaSearch',
      listId: 'editPinjAnggotaList',
      itemClass: 'edit-pinj-anggota-opt',
      emptyText: 'Tidak ada anggota yang cocok.',
      items: PINJ_SEMUA_ANGGOTA,
      renderItem: renderAgPinj,
      onPick: (it) => {
        if (!it) return;
        document.getElementById('edit_pinjaman_anggota_id').value = it.id;
        document.getElementById('editPinjAnggotaTriggerText').innerHTML = '<strong>' + it.no + '</strong> - ' + it.nama;
      }
    });

    eadPinjDD = initDynamicSearchDropdown({
      triggerId: 'eadPinjTrigger',
      menuId: 'eadPinjMenu',
      searchId: 'eadPinjSearch',
      listId: 'eadPinjList',
      itemClass: 'ead-pinj-opt',
      emptyText: 'Tidak ada pinjaman yang cocok.',
      items: PINJ_ALL_CONTRACTS,
      searchKey: it => it.no + ' ' + it.nama + ' ' + it.no_ag,
      renderItem: (it, esc) => `
        <div style="display:flex;justify-content:space-between;align-items:center;">
          <span style="font-weight:700;color:var(--secondary);font-size:0.86rem;">${esc(it.no)} - ${esc(it.nama)}</span>
          <span class="badge ${it.status === 'lunas' ? 'badge-success' : 'badge-info'}" style="font-size:0.7rem;">${esc(it.status.charAt(0).toUpperCase() + it.status.slice(1))}</span>
        </div>
        <div style="font-size:0.74rem;color:var(--text-muted);margin-top:2px;">
          No. Angg: ${esc(it.no_ag)} &bull; Plafon: ${fmtRpPinj(it.plafon)} &bull; Cicilan: ${fmtRpPinj(it.cicilan)}/bln
        </div>`,
      onPick: (it) => {
        if (!it) return;
        document.getElementById('ead_pinjaman_id').value = it.id;
        document.getElementById('eadPinjTriggerText').innerHTML = '<strong>' + it.no + '</strong> - ' + it.nama;
      }
    });
  }

  // Pemicu buka modal otomatis jika URL parameter ?action=tambah
  <?php if (isset($_GET['action']) && $_GET['action'] === 'tambah'): ?>
    openModal('modalTambahPinjaman');
  <?php endif; ?>
});

// Kalkulasi Real-time Estimasi pada Modal Edit Pinjaman
window.updateEditLoanEstimasi = function() {
  const amountInput = document.getElementById('edit_jumlah_pinjaman');
  const tenorInput = document.getElementById('edit_tenor');
  const interestInput = document.getElementById('edit_bunga');

  if (!amountInput || !tenorInput) return;

  const rawAmount = amountInput.value.replace(/[^0-9]/g, '');
  const amount = parseFloat(rawAmount) || 0;
  const months = parseInt(tenorInput.value) || 0;
  const rawRate = interestInput ? interestInput.value.toString().replace(',', '.') : '0.8';
  const rate = parseFloat(rawRate) || 0;

  const pokokBulan = months > 0 ? (amount / months) : 0;
  const bungaBulan = amount * (rate / 100);
  const totalBulan = pokokBulan + bungaBulan;
  const totalAkhir = totalBulan * months;

  const formatRp = (val) => 'Rp ' + Math.round(val).toLocaleString('id-ID');

  const elPokok = document.getElementById('edit_sim_pokok');
  const elBunga = document.getElementById('edit_sim_bunga');
  const elTotalBln = document.getElementById('edit_sim_total_bln');
  const elTotalAkhir = document.getElementById('edit_sim_total_akhir');

  if (elPokok) elPokok.textContent = formatRp(pokokBulan);
  if (elBunga) elBunga.textContent = formatRp(bungaBulan);
  if (elTotalBln) elTotalBln.textContent = formatRp(totalBulan);
  if (elTotalAkhir) elTotalAkhir.textContent = formatRp(totalAkhir);
};

// Buka Modal Edit Pinjaman dengan Data Terpilih
function openEditPinjaman(d) {
  document.getElementById('edit_pinjaman_id').value = d.id;
  document.getElementById('edit_pinjaman_anggota_id').value = d.anggota_id;
  document.getElementById('editPinjAnggotaTriggerText').innerHTML = '<strong>' + d.no_anggota + '</strong> - ' + d.nama_anggota;
  document.getElementById('edit_display_no_pinjaman').textContent = d.no_pinjaman;

  document.getElementById('edit_jumlah_pinjaman').value = 'Rp ' + d.jumlah_formatted;
  document.getElementById('edit_tenor').value = d.lama_bulan;
  document.getElementById('edit_bunga').value = d.bunga_persen;
  document.getElementById('edit_asuransi').value = (d.asuransi > 0) ? 'Rp ' + d.asuransi_formatted : '';

  document.getElementById('edit_tanggal_pengajuan').value = d.tanggal_pencairan || d.tanggal_pengajuan;
  if (d.tanggal_pencairan_ymd || d.tanggal_pengajuan_ymd) {
    document.getElementById('edit_tanggal_pengajuan_native').value = d.tanggal_pencairan_ymd || d.tanggal_pengajuan_ymd;
  }

  document.getElementById('edit_status').value = d.status || 'berjalan';
  document.getElementById('edit_keterangan').value = d.keterangan || '';

  updateEditLoanEstimasi();
  openModal('modalEditPinjaman');
}

// Buka Modal Hapus Pinjaman (Modern in-App)
function openHapusPinjaman(id, noPinj, nama) {
  document.getElementById('hapus_pinjaman_id').value = id;
  document.getElementById('hapus_pinjaman_no').textContent = noPinj;
  document.getElementById('hapus_pinjaman_nama').textContent = nama;
  openModal('modalHapusPinjaman');
}

// Cache client-side untuk Detail Pinjaman (diisi on-demand via AJAX, 0 KB saat page load!)
const loanDataStore = {};

function openDetailPinjaman(id) {
  if (loanDataStore[id]) {
    renderDetailPinjamanModal(loanDataStore[id]);
    return;
  }
  const tbody = document.getElementById('det_riwayat_tbody');
  if (tbody) tbody.innerHTML = '<tr><td colspan="7" style="text-align:center;padding:24px;color:var(--text-muted);">Memuat rincian pinjaman...</td></tr>';
  openModal('modalDetailPinjaman');
  fetch('ajax_detail.php?type=pinjaman&id=' + encodeURIComponent(id))
    .then(r => r.json())
    .then(d => {
      if (!d || d.error) {
        closeModal('modalDetailPinjaman');
        showAppAlert(d?.error || 'Gagal memuat detail pinjaman.');
        return;
      }
      loanDataStore[id] = d;
      renderDetailPinjamanModal(d);
    })
    .catch(() => {
      closeModal('modalDetailPinjaman');
      showAppAlert('Gagal memuat detail pinjaman.');
    });
}

function renderDetailPinjamanModal(d) {
  if (!d) return;

  document.getElementById('det_no_pinjaman').textContent = d.no_pinjaman;
  document.getElementById('det_nama_anggota').textContent = d.nama_anggota;
  document.getElementById('det_no_anggota').textContent = d.no_anggota;

  document.getElementById('det_plafon').textContent = d.jumlah_pinjaman;
  document.getElementById('det_tgl_cair').textContent = d.tanggal_pencairan;
  document.getElementById('det_pokok_terbayar').textContent = d.pokok_dibayar;
  document.getElementById('det_kali_angsuran').textContent = d.kali_angsuran;
  document.getElementById('det_tenor_bln').textContent = d.lama_bulan;
  document.getElementById('det_sisa_pokok').textContent = d.sisa_pokok;

  // Status Badge
  const statusBadge = document.getElementById('det_status_badge');
  if (d.is_lunas) {
    statusBadge.className = 'badge badge-success';
    statusBadge.textContent = 'LUNAS';
  } else if (d.status === 'macet') {
    statusBadge.className = 'badge badge-danger';
    statusBadge.textContent = 'MACET';
  } else {
    statusBadge.className = 'badge badge-warning';
    statusBadge.textContent = 'BERJALAN';
  }

  // Breakdown Info
  document.getElementById('det_tenor_bunga').textContent = d.lama_bulan + ' (' + d.bunga_persen + ')';
  document.getElementById('det_cicilan_bulanan').textContent = d.total_angsuran_bulanan;
  document.getElementById('det_rincian_angsuran_bln').textContent = 'Pokok: ' + d.angsuran_pokok + ' | Bunga: ' + d.angsuran_bunga;
  document.getElementById('det_total_kewajiban').textContent = d.total_harus_dibayar;
  document.getElementById('det_asuransi').textContent = d.asuransi;
  document.getElementById('det_keterangan').textContent = d.keterangan;

  // Riwayat Pembayaran Table
  const tbody = document.getElementById('det_riwayat_tbody');
  const countBadge = document.getElementById('det_riwayat_count');
  tbody.innerHTML = '';

  const CAN_EDIT_SP_PINJ = <?= $canEditSp ? 'true' : 'false' ?>;
  if (d.riwayat && d.riwayat.length > 0) {
    countBadge.textContent = d.riwayat.length + ' Pembayaran';
    d.riwayat.forEach((item, idx) => {
      const tr = document.createElement('tr');
      const safeKet = String(item.keterangan || '-').replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
      const sisaColor = item.sisa_raw < 0 ? 'color: #dc2626;' : (item.sisa_raw === 0 ? 'color: #059669;' : 'color: #b45309;');
      const aksiTd = CAN_EDIT_SP_PINJ ? `
        <td style="text-align: center; padding: 4px 3px; white-space: nowrap;">
          <div style="display: inline-flex; gap: 3px;">
            <button type="button" class="btn btn-secondary btn-sm" style="padding: 3px 5px;" title="Edit Angsuran" onclick="bukaEditAngsuranDetail(${d.id}, ${idx})">
              <svg width="12" height="12" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15.232 5.232l3.536 3.536m-2.036-5.036a2.5 2.5 0 113.536 3.536L6.5 21.036H3v-3.572L16.732 3.732z"/></svg>
            </button>
            <button type="button" class="btn btn-secondary btn-sm" style="padding: 3px 5px; color: #ef4444;" title="Hapus Angsuran" onclick="hapusAngsuranDariDetail(${item.id}, ${item.ke}, '${String(item.total).replace(/'/g, "\\'")}')">
              <svg width="12" height="12" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
            </button>
          </div>
        </td>` : '';
      tr.innerHTML = `
        <td style="text-align: center; padding: 5px 3px;"><span class="badge badge-info" style="font-weight: 700; font-size: 0.7rem; padding: 2px 5px;">#${item.ke}</span></td>
        <td style="white-space: nowrap; padding: 5px 4px;">${item.tanggal}</td>
        <td style="text-align: right; font-weight: 600; white-space: nowrap; padding: 5px 5px;" class="text-green">${item.pokok}</td>
        <td style="text-align: right; font-weight: 600; white-space: nowrap; padding: 5px 5px;" class="text-blue">${item.bunga}</td>
        <td style="text-align: right; font-weight: 700; white-space: nowrap; padding: 5px 5px; ${sisaColor}">${item.sisa}</td>
        <td style="font-size: 0.72rem; color: var(--text-muted); padding: 5px 5px; max-width: 0; overflow: hidden; text-overflow: ellipsis; white-space: nowrap;" title="${safeKet}">${safeKet}</td>
        ${aksiTd}
      `;
      tbody.appendChild(tr);
    });
  } else {
    countBadge.textContent = '0 Pembayaran';
    tbody.innerHTML = '<tr><td colspan="' + (CAN_EDIT_SP_PINJ ? 7 : 6) + '" style="text-align: center; padding: 24px; color: var(--text-subtle);">Belum ada riwayat pembayaran angsuran untuk pinjaman ini.</td></tr>';
  }

  window.bukaEditAngsuranDetail = function(pinjId, idx) {
    const loan = loanDataStore[pinjId];
    if (!loan || !loan.riwayat || !loan.riwayat[idx]) return;
    const it = loan.riwayat[idx];
    document.getElementById('ead_id').value = it.id;
    document.getElementById('ead_pinjaman_id').value = it.pinjaman_id;
    const trigTxt = document.getElementById('eadPinjTriggerText');
    if (trigTxt) {
      trigTxt.innerHTML = '<strong>' + loan.no_pinjaman + '</strong> - ' + loan.nama_anggota;
    }
    if (eadPinjDD) eadPinjDD.setSelected(it.pinjaman_id);
    document.getElementById('ead_ke').value = it.ke;
    document.getElementById('ead_tgl').value = it.tanggal;
    document.getElementById('ead_tgl_native').value = it.tanggal_ymd || '';
    document.getElementById('ead_pokok').value = 'Rp ' + Math.round(it.pokok_raw).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
    document.getElementById('ead_bunga').value = 'Rp ' + Math.round(it.bunga_raw).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');

    // Deteksi apakah berasal dari Potongan (Gaji / TPP) atau dari Kas SP / Pinjaman
    const ketRaw = String(it.keterangan_raw || '').trim();
    const isPot = /\b(gaji|tpp)\b/i.test(ketRaw);
    document.getElementById('ead_is_potongan').value = isPot ? '1' : '0';
    document.getElementById('ead_modal_title').textContent = isPot ? 'Edit Potongan Angsuran Pinjaman' : 'Edit Pembayaran Angsuran';

    const tglWrap = document.getElementById('ead_tgl_field_wrap');
    const slotPot = document.getElementById('ead_col_tgl_pot_slot');
    const slotSp  = document.getElementById('ead_col_tgl_sp_slot');
    const colKetSp = document.getElementById('ead_col_ket_sp');
    const potBlock = document.getElementById('ead_potongan_block');

    if (isPot) {
      if (slotPot && tglWrap) { slotPot.appendChild(tglWrap); slotPot.style.display = ''; }
      if (slotSp) slotSp.style.display = 'none';
      if (colKetSp) colKetSp.style.display = 'none';
      if (potBlock) potBlock.style.display = '';

      const metode = /tpp/i.test(ketRaw) ? 'TPP' : 'Gaji';
      document.getElementById('ead_pot_gaji').checked = (metode !== 'TPP');
      document.getElementById('ead_pot_tpp').checked = (metode === 'TPP');
      const blnMap = {januari:1,februari:2,maret:3,april:4,mei:5,juni:6,juli:7,agustus:8,september:9,oktober:10,november:11,desember:12};
      let bln = it.tanggal_ymd ? parseInt(it.tanggal_ymd.slice(5, 7), 10) : (new Date().getMonth() + 1);
      let thn = it.tanggal_ymd ? parseInt(it.tanggal_ymd.slice(0, 4), 10) : new Date().getFullYear();
      const m = ketRaw.match(/(januari|februari|maret|april|mei|juni|juli|agustus|september|oktober|november|desember)\s+(\d{4})/i);
      if (m) { bln = blnMap[m[1].toLowerCase()] || bln; thn = parseInt(m[2], 10) || thn; }
      document.getElementById('ead_pot_bulan').value = bln;
      document.getElementById('ead_pot_tahun').value = thn;
      document.getElementById('ead_pot_bulan').required = true;
      document.getElementById('ead_pot_tahun').required = true;
    } else {
      if (slotSp && tglWrap) { slotSp.appendChild(tglWrap); slotSp.style.display = ''; }
      if (slotPot) slotPot.style.display = 'none';
      if (colKetSp) colKetSp.style.display = '';
      if (potBlock) potBlock.style.display = 'none';
      document.getElementById('ead_pot_bulan').required = false;
      document.getElementById('ead_pot_tahun').required = false;
      document.getElementById('ead_ket').value = (ketRaw && ketRaw.toLowerCase() !== 'langsung') ? ketRaw : '';
    }

    hitungTotalEad();
    openModal('modalEditAngsuranDetail');
  };

  window.hitungTotalEad = function() {
    const p = parseFloat((document.getElementById('ead_pokok').value || '').replace(/[^0-9]/g, '')) || 0;
    const b = parseFloat((document.getElementById('ead_bunga').value || '').replace(/[^0-9]/g, '')) || 0;
    document.getElementById('ead_total').value = 'Rp ' + (p + b).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
  };

  window.hapusAngsuranDariDetail = function(id, ke, total) {
    showAppConfirm('Hapus pembayaran angsuran ke-' + ke + ' sebesar Rp ' + total + '?', function() {
      document.getElementById('hapus_angs_detail_id').value = id;
      document.getElementById('formHapusAngsDetail').submit();
    }, 'Hapus Angsuran', 'Ya, Hapus');
  };

  // Tombol Aksi Dinamis
  const actContainer = document.getElementById('det_action_buttons');
  if (!d.is_lunas && CAN_EDIT_SP_PINJ) {
    actContainer.innerHTML = `
      <a href="angsuran.php?pinjaman_id=${d.id}" class="btn btn-primary" style="padding: 7px 16px; font-size: 0.85rem; text-decoration: none; display: inline-flex; align-items: center; gap: 6px;">
        <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"/></svg>
        Bayar Angsuran Pinjaman Ini
      </a>
    `;
  } else if (d.is_lunas) {
    actContainer.innerHTML = `
      <span class="badge badge-success" style="padding: 6px 12px; font-size: 0.82rem;">Pinjaman Sudah Lunas</span>
    `;
  } else {
    actContainer.innerHTML = '';
  }

  openModal('modalDetailPinjaman');
}

<?php
$pinjTableRows = [];
foreach ($listPinjaman as $p) {
    $sisaPokok = (float)$p['jumlah_pinjaman'] - (float)$p['pokok_dibayar'];
    $isLunas = ($sisaPokok <= 0) || ($p['status'] === 'lunas');
    $tglCairYmd = $p['tanggal_pencairan'] ?? $p['tanggal_pengajuan'];
    $pinjTableRows[] = [
        'id'   => (int)$p['id'],
        'aid'  => (int)$p['anggota_id'],
        'np'   => $p['no_pinjaman'],
        'nm'   => $p['nama_anggota'],
        'na'   => $p['no_anggota'] ?? '-',
        'tc'   => date('d/m/Y', strtotime($tglCairYmd)),
        'tcy'  => $tglCairYmd,
        'tp'   => date('d/m/Y', strtotime($p['tanggal_pengajuan'])),
        'tpy'  => $p['tanggal_pengajuan'],
        'pl'   => round((float)$p['jumlah_pinjaman']),
        'lb'   => (int)$p['lama_bulan'],
        'bp'   => (float)$p['bunga_persen'],
        'as'   => round((float)$p['asuransi']),
        'cc'   => round((float)$p['total_angsuran_bulanan']),
        'ap'   => round((float)$p['angsuran_pokok']),
        'ab'   => round((float)$p['angsuran_bunga']),
        'ss'   => round($sisaPokok),
        'st'   => $p['status'],
        'ln'   => $isLunas ? 1 : 0,
        'sl'   => $isLunas ? 'Lunas' : 'Berjalan',
        'kt'   => $p['keterangan'] ?? ''
    ];
}
?>
const PINJ_TABLE_DATA = <?= json_encode($pinjTableRows, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
const PINJ_TABLE_MAP = new Map(PINJ_TABLE_DATA.map(r => [r.id, r]));
const PINJ_CAN_EDIT = <?= $canEditSp ? 'true' : 'false' ?>;

window.openEditPinjamanById = function(id) {
  const r = PINJ_TABLE_MAP.get(id);
  if (!r) return;
  const fmtN = n => Math.round(Number(n) || 0).toLocaleString('id-ID');
  openEditPinjaman({
    id: r.id, anggota_id: r.aid, no_pinjaman: r.np, nama_anggota: r.nm, no_anggota: r.na,
    jumlah_pinjaman: r.pl, jumlah_formatted: fmtN(r.pl), lama_bulan: r.lb, bunga_persen: r.bp,
    asuransi: r.as, asuransi_formatted: fmtN(r.as),
    tanggal_pengajuan: r.tp, tanggal_pengajuan_ymd: r.tpy,
    tanggal_pencairan: r.tc, tanggal_pencairan_ymd: r.tcy,
    status: r.st, keterangan: r.kt
  });
};

document.addEventListener('DOMContentLoaded', function() {
  if (typeof initExcelTableFilter === 'function' && PINJ_TABLE_DATA.length) {
    const escH = s => String(s == null ? '' : s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    const fmtN = n => Math.round(Number(n) || 0).toLocaleString('id-ID');
    initExcelTableFilter({
      tableId: 'tablePinjaman',
      data: PINJ_TABLE_DATA,
      chunkSize: 100,
      emptyRowId: 'pinjamanFilterEmptyRow',
      quickSearchId: 'pinjamanQuickSearch',
      visibleCountId: 'pinjamanVisibleCount',
      totalSuffixId: 'pinjamanTotalSuffix',
      freezeContainerId: 'pinjamanFreezeContainer',
      columns: {
        no_pinjaman: { label: 'No. Pinjaman', type: 'text' },
        nama: { label: 'Nama Anggota', type: 'text' },
        tgl_cair: { label: 'Tgl Cair', type: 'date' },
        plafon: { label: 'Plafon Pinjaman', type: 'number' },
        sisa: { label: 'Sisa Pinjaman', type: 'number' },
        status: { label: 'Status', type: 'text' }
      },
      getColVal: (r, col) => col === 'no_pinjaman' ? r.np : (col === 'nama' ? r.nm : (col === 'tgl_cair' ? r.tc : (col === 'plafon' ? String(r.pl) : (col === 'sisa' ? String(r.ss) : r.sl)))),
      getDateYmd: (r) => r.tcy,
      getSearchText: (r) => `${r.np} ${r.nm} ${r.na} ${r.tc} ${r.pl} ${r.ss} ${r.sl} ${r.kt}`,
      renderRow: (r) => {
        const asurHtml = r.as > 0 ? `<div style="font-size:0.68rem;color:#15803d;font-weight:600;">Asur: ${fmtN(r.as)}</div>` : '';
        const sisaCls = r.ss < 0 ? 'text-red' : (r.ln ? 'text-green' : 'text-red');
        const stBadge = r.ln ? '<span class="badge badge-success" style="font-size:0.7rem;padding:2px 6px;">Lunas</span>' : '<span class="badge badge-warning" style="font-size:0.7rem;padding:2px 6px;">Berjalan</span>';
        let actTd = '';
        if (PINJ_CAN_EDIT) {
          const bayarBtn = !r.ln ? `<a href="angsuran.php?pinjaman_id=${r.id}" class="btn btn-secondary btn-sm" style="padding:3px 6px;font-size:0.72rem;" title="Catat Angsuran" onclick="event.stopPropagation();">Bayar</a>` : '';
          actTd = `<td class="no-print" style="white-space:nowrap;text-align:center;"><div style="display:inline-flex;gap:3px;align-items:center;justify-content:center;">${bayarBtn}<button type="button" class="btn btn-outline btn-sm btn-act-edit" onclick="event.stopPropagation();openEditPinjamanById(${r.id})" title="Edit Pinjaman"><svg class="ico"><use href="#i-edit"/></svg></button><button type="button" class="btn btn-outline btn-sm btn-act-del" onclick="event.stopPropagation();openHapusPinjaman(${r.id},'${escH(r.np).replace(/'/g,"\\'")}','${escH(r.nm).replace(/'/g,"\\'")}')" title="Hapus Pinjaman"><svg class="ico"><use href="#i-del"/></svg></button></div></td>`;
        }
        return `<tr class="loan-row-clickable" data-excel-row onclick="openDetailPinjaman(${r.id})" style="cursor:pointer;" title="Klik baris untuk melihat detail rincian pembayaran pinjaman ${escH(r.np)}"><td style="white-space:nowrap;"><span class="badge badge-info" style="font-weight:700;font-size:0.72rem;padding:2px 5px;cursor:pointer;">${escH(r.np)}</span></td><td class="col-nama-pinj" style="font-weight:600;color:var(--secondary);" title="${escH(r.nm)}">${escH(r.nm)}</td><td style="white-space:nowrap;">${r.tc}</td><td class="table-amount" style="white-space:nowrap;">${fmtN(r.pl)}</td><td style="white-space:nowrap;"><div><strong>${r.lb} Bln</strong> <small style="color:var(--text-muted);">(${r.bp}%)</small></div>${asurHtml}</td><td class="table-amount" style="white-space:nowrap;"><div class="text-blue" style="font-weight:700;">${fmtN(r.cc)}</div><small style="color:var(--text-muted);font-size:0.68rem;display:block;line-height:1.25;text-align:right;">P: ${fmtN(r.ap)} | B: ${fmtN(r.ab)}</small></td><td class="table-amount ${sisaCls}" style="white-space:nowrap;font-weight:700;">${fmtN(r.ss)}</td><td style="text-align:center;">${stBadge}</td>${actTd}</tr>`;
      }
    });
  }
});
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
