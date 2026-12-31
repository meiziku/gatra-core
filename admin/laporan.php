<?php
/**
 * Portal Laporan Keuangan Koperasi Simpan Pinjam Gatra Teknika
 * 
 * 6 Tab Laporan Utama:
 * 1. Laporan Simpanan Wajib
 * 2. Laporan Simpanan Manasuka
 * 3. Laporan Hasil Usaha (Laba / Rugi) - Kolom bulanan Jan - Des & Total
 * 4. Neraca - Kategori dari tab=neraca, isi dari transaksi
 * 5. Rekap SHU - Rincian hak SHU per anggota (Pokok, Wajib, Pinjaman, Bunga Manasuka 3%/thn)
 * 6. Laporan Pembagian SHU - Alokasi pos AD/ART dari tab=shu dikali SHU Tahun Berjalan
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/helper.php';

require_admin();

$currentUser = current_user();
$activePage = 'laporan';

// =========================================================================
// 1. PARAMETER TAB & FILTER PERIODE
// =========================================================================
$validTabs = [
    'simpanan_wajib'      => 'Laporan Simpanan Wajib',
    'simpanan_manasuka'   => 'Laporan Simpanan Manasuka',
    'laporan_hasil_usaha' => 'Laporan Hasil Usaha',
    'neraca'              => 'Neraca',
    'rekap_shu'           => 'Rekap SHU',
    'pembagian_shu'       => 'Perubahan Ekuitas'
];

$rawTab = $_GET['tab'] ?? 'simpanan_wajib';
if ($rawTab === 'simpanan') $rawTab = 'simpanan_wajib';
if ($rawTab === 'kas') $rawTab = 'laporan_hasil_usaha';

$tab = array_key_exists($rawTab, $validTabs) ? $rawTab : 'simpanan_wajib';
$pageTitle = $validTabs[$tab];
$pageSubtitle = 'Laporan keuangan dan pertanggungjawaban operasional koperasi';

// Periode tanggal & Tahun Pembukuan (Default dari Tahun Buku Aktif di Pengaturan, persist di sesi)
$tahunBukuAktif = get_tahun_buku_aktif();
$tutupBukuMap = get_tutup_buku_records();

if (isset($_GET['tahun']) && is_numeric($_GET['tahun'])) {
    $tahunSelected = (int)$_GET['tahun'];
    if ($tahunSelected >= 2020 && $tahunSelected <= 2100) {
        $_SESSION['gatra_filters']['laporan_tahun'] = $tahunSelected;
    }
} elseif (!empty($_GET['tgl_mulai'])) {
    $tahunFromTgl = (int)date('Y', strtotime(parse_dmy_to_ymd($_GET['tgl_mulai'])));
    if ($tahunFromTgl >= 2020 && $tahunFromTgl <= 2100) {
        $_SESSION['gatra_filters']['laporan_tahun'] = $tahunFromTgl;
    }
}

$tahunBuku = (int)($_SESSION['gatra_filters']['laporan_tahun'] ?? $tahunBukuAktif);
$tglMulai = !empty($_GET['tgl_mulai']) ? parse_dmy_to_ymd($_GET['tgl_mulai']) : sprintf('%04d-01-01', $tahunBuku);
$tglSelesai = !empty($_GET['tgl_selesai']) ? parse_dmy_to_ymd($_GET['tgl_selesai']) : sprintf('%04d-12-31', $tahunBuku);
$tahunBuku = (int)date('Y', strtotime($tglMulai));

// Daftar tahun buku yang tersedia untuk pemilih arsip laporan
$availYrSet = [$tahunBukuAktif => true, $tahunBuku => true];
foreach (array_keys($tutupBukuMap) as $cy) {
    $availYrSet[(int)$cy] = true;
}
try {
    foreach ($db->query("SELECT DISTINCT SUBSTR(CAST(tanggal AS CHAR(10)), 1, 4) FROM simpanan WHERE tanggal >= '2026-01-01' UNION SELECT DISTINCT SUBSTR(CAST(tanggal AS CHAR(10)), 1, 4) FROM buku_kas WHERE tanggal >= '2026-01-01'")->fetchAll(PDO::FETCH_COLUMN) as $yRow) {
        $yi = (int)$yRow;
        if ($yi >= 2020 && $yi <= 2100) $availYrSet[$yi] = true;
    }
} catch (Exception $e) {}
$availableReportYears = array_keys($availYrSet);
rsort($availableReportYears);

// Render HTML pemilih Tahun Buku yang ringkas (pakai tombol OK, tanpa tombol reset)
ob_start();
?>
<form method="GET" action="laporan.php" class="no-print" style="display:inline-flex;align-items:center;gap:4px;margin:0;">
  <input type="hidden" name="tab" value="<?= htmlspecialchars($tab) ?>">
  <select name="tahun" class="form-control" title="Pilih Tahun Buku Laporan" style="width:auto;padding:5px 8px;font-size:0.78rem;font-weight:700;height:auto;border:1px solid #cbd5e1;background:#fff;">
    <?php foreach ($availableReportYears as $yrOpt): ?>
      <option value="<?= (int)$yrOpt ?>" <?= ((int)$yrOpt === $tahunBuku) ? 'selected' : '' ?>>
        <?= (int)$yrOpt ?><?= isset($tutupBukuMap[$yrOpt]) ? ' (Ditutup)' : ((int)$yrOpt === $tahunBukuAktif ? ' (Aktif)' : '') ?>
      </option>
    <?php endforeach; ?>
  </select>
  <button type="submit" class="btn btn-primary btn-sm" style="padding:5px 9px;font-size:0.76rem;font-weight:700;">OK</button>
</form>
<?php
$tahunSwitcherHtml = trim(ob_get_clean());

$monthNames = [
    1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr', 5 => 'Mei', 6 => 'Jun',
    7 => 'Jul', 8 => 'Ags', 9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des'
];

// Helper: Hitung bunga manasuka 3%/tahun dihitung harian sesuai lama saldo mengendap
if (!function_exists('hitung_bunga_manasuka_harian')) {
    function hitung_bunga_manasuka_harian($db, $anggotaId, $startDate, $endDate, $rateTahunan = 0.03) {
        // 1. Saldo awal sebelum startDate
        $stmtAwal = $db->prepare("
            SELECT COALESCE(SUM(CASE WHEN tipe_transaksi='setor' THEN nominal ELSE -nominal END), 0) 
            FROM simpanan 
            WHERE anggota_id = ? AND jenis_simpanan IN ('sukarela', 'manasuka') AND tanggal < ?
        ");
        $stmtAwal->execute([$anggotaId, $startDate]);
        $currentBalance = (float)$stmtAwal->fetchColumn();

        // 2. Transaksi sukarela/manasuka selama rentang
        $stmtMutasi = $db->prepare("
            SELECT tanggal, tipe_transaksi, nominal 
            FROM simpanan 
            WHERE anggota_id = ? AND jenis_simpanan IN ('sukarela', 'manasuka') AND tanggal BETWEEN ? AND ?
            ORDER BY tanggal ASC, id ASC
        ");
        $stmtMutasi->execute([$anggotaId, $startDate, $endDate]);
        $mutasiRows = $stmtMutasi->fetchAll(PDO::FETCH_ASSOC);

        $tglCurrent = new DateTime($startDate);
        $tglEnd = new DateTime($endDate);
        $totalBunga = 0.0;
        $dailyRate = $rateTahunan / 365.0;

        foreach ($mutasiRows as $mut) {
            $tglMut = new DateTime($mut['tanggal']);
            if ($tglMut > $tglCurrent) {
                $diffDays = $tglCurrent->diff($tglMut)->days;
                if ($currentBalance > 0 && $diffDays > 0) {
                    $totalBunga += $currentBalance * $dailyRate * $diffDays;
                }
                $tglCurrent = clone $tglMut;
            }
            if ($mut['tipe_transaksi'] === 'setor') {
                $currentBalance += (float)$mut['nominal'];
            } else {
                $currentBalance -= (float)$mut['nominal'];
            }
        }

        // Sisa hari hingga akhir periode (inklusif)
        if ($tglEnd >= $tglCurrent) {
            $diffDays = $tglCurrent->diff($tglEnd)->days + 1;
            if ($currentBalance > 0 && $diffDays > 0) {
                $totalBunga += $currentBalance * $dailyRate * $diffDays;
            }
        }

        return $totalBunga;
    }
}

// =========================================================================
// 2. DATA LOAD & KALKULASI BERDASARKAN TAB AKTIF
// =========================================================================

// A. SIMPANAN WAJIB
$dataSimpananWajib = [];
$totWajibAwal = 0; $totWajibSetor = 0; $totWajibTarik = 0; $totWajibAkhir = 0;
$totWajibBln = array_fill(1, 12, 0);
if ($tab === 'simpanan_wajib') {
    $stmtSW = $db->prepare("
        SELECT a.id, a.no_anggota, a.nama, a.pekerjaan, a.no_telp,
               COALESCE(SUM(CASE WHEN s.jenis_simpanan = 'wajib' AND s.tanggal < ? AND s.tipe_transaksi = 'setor' THEN s.nominal
                                 WHEN s.jenis_simpanan = 'wajib' AND s.tanggal < ? AND s.tipe_transaksi = 'tarik' THEN -s.nominal
                                 ELSE 0 END), 0) AS saldo_awal,
               COALESCE(SUM(CASE WHEN s.jenis_simpanan = 'wajib' AND s.tanggal BETWEEN ? AND ? AND s.tipe_transaksi = 'setor' THEN s.nominal
                                 ELSE 0 END), 0) AS setor_periode,
               COALESCE(SUM(CASE WHEN s.jenis_simpanan = 'wajib' AND s.tanggal BETWEEN ? AND ? AND s.tipe_transaksi = 'tarik' THEN s.nominal
                                 ELSE 0 END), 0) AS tarik_periode
        FROM anggota a
        LEFT JOIN simpanan s ON a.id = s.anggota_id AND s.jenis_simpanan = 'wajib'
        GROUP BY a.id
        ORDER BY " . get_anggota_order_sql($tahunBuku, 'a') . "
    ");
    $stmtSW->execute([$tglMulai, $tglMulai, $tglMulai, $tglSelesai, $tglMulai, $tglSelesai]);
    $dataSimpananWajib = $stmtSW->fetchAll(PDO::FETCH_ASSOC);

    // Ambil mutasi bulanan Jan-Des tahun buku untuk Simpanan Wajib
    $swMonthlyMap = [];
    $stmtSWM = $db->prepare("
        SELECT anggota_id, tanggal, tipe_transaksi, nominal
        FROM simpanan
        WHERE jenis_simpanan = 'wajib' AND tanggal BETWEEN ? AND ?
    ");
    $stmtSWM->execute(["$tahunBuku-01-01", "$tahunBuku-12-31"]);
    while ($mRow = $stmtSWM->fetch(PDO::FETCH_ASSOC)) {
        $m = (int)date('n', strtotime($mRow['tanggal']));
        $aid = (int)$mRow['anggota_id'];
        $val = ($mRow['tipe_transaksi'] === 'setor') ? (float)$mRow['nominal'] : -(float)$mRow['nominal'];
        if (!isset($swMonthlyMap[$aid])) $swMonthlyMap[$aid] = array_fill(1, 12, 0);
        $swMonthlyMap[$aid][$m] += $val;
    }

    foreach ($dataSimpananWajib as &$sw) {
        $sw['bln'] = $swMonthlyMap[(int)$sw['id']] ?? array_fill(1, 12, 0);
        for ($m = 1; $m <= 12; $m++) {
            $totWajibBln[$m] += $sw['bln'][$m];
        }
        $sw['saldo_akhir'] = $sw['saldo_awal'] + $sw['setor_periode'] - $sw['tarik_periode'];
        $totWajibAwal += $sw['saldo_awal'];
        $totWajibSetor += $sw['setor_periode'];
        $totWajibTarik += $sw['tarik_periode'];
        $totWajibAkhir += $sw['saldo_akhir'];
    }
    unset($sw);
}

// B. SIMPANAN MANASUKA (SUKARELA)
$dataSimpananManasuka = [];
$totManasukaAwal = 0; $totManasukaSetor = 0; $totManasukaTarik = 0; $totManasukaAkhir = 0;
$totManasukaBln = array_fill(1, 12, 0);
if ($tab === 'simpanan_manasuka') {
    $stmtSM = $db->prepare("
        SELECT a.id, a.no_anggota, a.nama, a.pekerjaan, a.no_telp,
               COALESCE(SUM(CASE WHEN s.jenis_simpanan IN ('sukarela', 'manasuka') AND s.tanggal < ? AND s.tipe_transaksi = 'setor' THEN s.nominal
                                 WHEN s.jenis_simpanan IN ('sukarela', 'manasuka') AND s.tanggal < ? AND s.tipe_transaksi = 'tarik' THEN -s.nominal
                                 ELSE 0 END), 0) AS saldo_awal,
               COALESCE(SUM(CASE WHEN s.jenis_simpanan IN ('sukarela', 'manasuka') AND s.tanggal BETWEEN ? AND ? AND s.tipe_transaksi = 'setor' THEN s.nominal
                                 ELSE 0 END), 0) AS setor_periode,
               COALESCE(SUM(CASE WHEN s.jenis_simpanan IN ('sukarela', 'manasuka') AND s.tanggal BETWEEN ? AND ? AND s.tipe_transaksi = 'tarik' THEN s.nominal
                                 ELSE 0 END), 0) AS tarik_periode
        FROM anggota a
        LEFT JOIN simpanan s ON a.id = s.anggota_id AND s.jenis_simpanan IN ('sukarela', 'manasuka')
        GROUP BY a.id
        ORDER BY " . get_anggota_order_sql($tahunBuku, 'a') . "
    ");
    $stmtSM->execute([$tglMulai, $tglMulai, $tglMulai, $tglSelesai, $tglMulai, $tglSelesai]);
    $dataSimpananManasuka = $stmtSM->fetchAll(PDO::FETCH_ASSOC);

    // Ambil mutasi bulanan Jan-Des tahun buku untuk Simpanan Manasuka
    $smMonthlyMap = [];
    $stmtSMM = $db->prepare("
        SELECT anggota_id, tanggal, tipe_transaksi, nominal
        FROM simpanan
        WHERE jenis_simpanan IN ('sukarela', 'manasuka') AND tanggal BETWEEN ? AND ?
    ");
    $stmtSMM->execute(["$tahunBuku-01-01", "$tahunBuku-12-31"]);
    while ($mRow = $stmtSMM->fetch(PDO::FETCH_ASSOC)) {
        $m = (int)date('n', strtotime($mRow['tanggal']));
        $aid = (int)$mRow['anggota_id'];
        $val = ($mRow['tipe_transaksi'] === 'setor') ? (float)$mRow['nominal'] : -(float)$mRow['nominal'];
        if (!isset($smMonthlyMap[$aid])) $smMonthlyMap[$aid] = array_fill(1, 12, 0);
        $smMonthlyMap[$aid][$m] += $val;
    }

    foreach ($dataSimpananManasuka as &$sm) {
        $sm['bln'] = $smMonthlyMap[(int)$sm['id']] ?? array_fill(1, 12, 0);
        for ($m = 1; $m <= 12; $m++) {
            $totManasukaBln[$m] += $sm['bln'][$m];
        }
        $sm['saldo_akhir'] = $sm['saldo_awal'] + $sm['setor_periode'] - $sm['tarik_periode'];
        $totManasukaAwal += $sm['saldo_awal'];
        $totManasukaSetor += $sm['setor_periode'];
        $totManasukaTarik += $sm['tarik_periode'];
        $totManasukaAkhir += $sm['saldo_akhir'];
    }
    unset($sm);
}

// Detail mutasi simpanan anggota kini dimuat on-demand via admin/ajax_detail.php?type=simpanan_anggota

// C. LAPORAN HASIL USAHA (LABA / RUGI) - HANYA DIHITUNG UNTUK TAB YANG MEMBUTUHKAN
$listPendapatanBulanan = [];
$subtotalPendBln = array_fill(1, 12, 0.0);
$totalHasilPendapatan = 0;
$listPengeluaranBulanan = [];
$subtotalBebanBln = array_fill(1, 12, 0.0);
$totalHasilPengeluaran = 0;
$shuBulanan = array_fill(1, 12, 0.0);
$shuTahunBerjalan = 0;
$marginShu = 0;

if (in_array($tab, ['laporan_hasil_usaha', 'neraca', 'rekap_shu', 'pembagian_shu'], true)) {
$defaultLr = [
    'pendapatan' => [
        ['kode' => 'A.1', 'nama' => 'Pendapatan Bunga Pinjaman'],
        ['kode' => 'A.2', 'nama' => 'Pendapatan Penjualan Produk'],
        ['kode' => 'A.3', 'nama' => 'Pendapatan Penjualan Jasa'],
        ['kode' => 'A.4', 'nama' => 'Pendapatan Bunga Bank'],
        ['kode' => 'A.5', 'nama' => 'Pendapatan Lain-Lain'],
    ],
    'pengeluaran' => [
        ['kode' => 'B.1', 'nama' => 'Jasa Simpanan Manasuka'],
        ['kode' => 'B.2', 'nama' => 'Jasa Bank'],
        ['kode' => 'B.3', 'nama' => 'Beban Asuransi'],
        ['kode' => 'B.4', 'nama' => 'Beban Audit'],
        ['kode' => 'B.5', 'nama' => 'Beban Pajak'],
        ['kode' => 'B.6', 'nama' => 'Beban Rapat'],
        ['kode' => 'B.7', 'nama' => 'Beban Perjalanan Dinas'],
        ['kode' => 'B.8', 'nama' => 'Beban Pelatihan'],
        ['kode' => 'B.9', 'nama' => 'Beban Honor Pengurus'],
        ['kode' => 'B.10', 'nama' => 'Beban Organisasi'],
        ['kode' => 'B.11', 'nama' => 'Beban Gaji Karyawan'],
        ['kode' => 'B.12', 'nama' => 'Beban Konsumsi'],
        ['kode' => 'B.13', 'nama' => 'Beban ATK'],
        ['kode' => 'B.14', 'nama' => 'Beban Listrik, Telepon dan Air'],
        ['kode' => 'B.15', 'nama' => 'Beban Internet'],
        ['kode' => 'B.16', 'nama' => 'Beban Ongkos Kirim'],
        ['kode' => 'B.17', 'nama' => 'Beban Perbaikan dan Pemeliharaan'],
        ['kode' => 'B.18', 'nama' => 'Beban Operasional'],
        ['kode' => 'B.19', 'nama' => 'Beban Sewa'],
        ['kode' => 'B.20', 'nama' => 'Beban Pembelian Aset'],
        ['kode' => 'B.21', 'nama' => 'Beban Penyusutan Inventaris'],
    ]
];
$rawLr = get_setting('akun_labarugi');
$lrConfig = $rawLr ? json_decode($rawLr, true) : $defaultLr;
if (!is_array($lrConfig) || empty($lrConfig)) $lrConfig = $defaultLr;

// Agregasi bunga angsuran per bulan langsung di SQL (rincian transaksi dimuat on-demand via AJAX)
$stmtAngsuranTahun = $db->prepare("
    SELECT SUBSTR(CAST(tanggal_bayar AS CHAR(10)), 6, 2) AS bln, COALESCE(SUM(angsuran_bunga), 0) AS total_bunga
    FROM angsuran
    WHERE tanggal_bayar BETWEEN ? AND ?
    GROUP BY SUBSTR(CAST(tanggal_bayar AS CHAR(10)), 6, 2)
");
$stmtAngsuranTahun->execute(["$tahunBuku-01-01", "$tahunBuku-12-31"]);

$bungaAngsuranPerBulan = array_fill(1, 12, 0.0);
foreach ($stmtAngsuranTahun->fetchAll(PDO::FETCH_ASSOC) as $ra) {
    $m = (int)$ra['bln'];
    if ($m >= 1 && $m <= 12) {
        $bungaAngsuranPerBulan[$m] += (float)$ra['total_bunga'];
    }
}

$stmtBKTahun = $db->prepare("
    SELECT tanggal, kategori, kas_masuk, kas_keluar
    FROM buku_kas
    WHERE tanggal BETWEEN ? AND ?
");
$stmtBKTahun->execute(["$tahunBuku-01-01", "$tahunBuku-12-31"]);
$rowsBKTahun = $stmtBKTahun->fetchAll(PDO::FETCH_ASSOC);

// Hitung data Pendapatan Bulanan
$listPendapatanBulanan = [];
$subtotalPendBln = array_fill(1, 12, 0.0);
$totalHasilPendapatan = 0;

foreach ($lrConfig['pendapatan'] ?? [] as $p) {
    $kode = trim($p['kode'] ?? '');
    $nama = trim($p['nama'] ?? '');
    if ($kode === '' && $nama === '') continue;

    $blnData = array_fill(1, 12, 0.0);

    // Jika Pendapatan Bunga Pinjaman (A.1), akumulasikan angsuran bunga
    if ($kode === 'A.1' || stripos($nama, 'bunga pinjaman') !== false) {
        for ($m = 1; $m <= 12; $m++) {
            $blnData[$m] += $bungaAngsuranPerBulan[$m];
        }
    }

    // Ambil dari buku_kas
    foreach ($rowsBKTahun as $bk) {
        $kat = $bk['kategori'];
        if ((strpos($kat, "[$kode]") !== false) || (stripos($kat, $nama) !== false)) {
            $m = (int)substr($bk['tanggal'], 5, 2);
            if ($m >= 1 && $m <= 12) {
                $blnData[$m] += (float)$bk['kas_masuk'];
            }
        }
    }

    $totAkun = array_sum($blnData);
    for ($m = 1; $m <= 12; $m++) {
        $subtotalPendBln[$m] += $blnData[$m];
    }
    $totalHasilPendapatan += $totAkun;

    $listPendapatanBulanan[] = [
        'kode'  => $kode,
        'nama'  => $nama,
        'bln'   => $blnData,
        'total' => $totAkun
    ];
}

// Hitung data Beban Bulanan
$listPengeluaranBulanan = [];
$subtotalBebanBln = array_fill(1, 12, 0.0);
$totalHasilPengeluaran = 0;

foreach ($lrConfig['pengeluaran'] ?? [] as $p) {
    $kode = trim($p['kode'] ?? '');
    $nama = trim($p['nama'] ?? '');
    if ($kode === '' && $nama === '') continue;

    $blnData = array_fill(1, 12, 0.0);

    foreach ($rowsBKTahun as $bk) {
        $kat = $bk['kategori'];
        if ((strpos($kat, "[$kode]") !== false) || (stripos($kat, $nama) !== false)) {
            $m = (int)substr($bk['tanggal'], 5, 2);
            if ($m >= 1 && $m <= 12) {
                $blnData[$m] += (float)$bk['kas_keluar'];
            }
        }
    }

    $totAkun = array_sum($blnData);
    for ($m = 1; $m <= 12; $m++) {
        $subtotalBebanBln[$m] += $blnData[$m];
    }
    $totalHasilPengeluaran += $totAkun;

    $listPengeluaranBulanan[] = [
        'kode'  => $kode,
        'nama'  => $nama,
        'bln'   => $blnData,
        'total' => $totAkun
    ];
}

$shuBulanan = array_fill(1, 12, 0.0);
for ($m = 1; $m <= 12; $m++) {
    $shuBulanan[$m] = $subtotalPendBln[$m] - $subtotalBebanBln[$m];
}
$shuTahunBerjalan = $totalHasilPendapatan - $totalHasilPengeluaran;
$marginShu = $totalHasilPendapatan > 0 ? ($shuTahunBerjalan / $totalHasilPendapatan) * 100 : 0;
} // End if tab needs LHU

// D. NERACA SALDO BERJALAN (HANYA DIHITUNG SAAT TAB NERACA AKTIF & MEMAKAI PREPARED STATEMENT)
$neracaCalculated = [];
$totalAktivaNeraca = 0;
$totalPasivaNeraca = 0;
$selisihNeraca = 0;
$isNeracaBalance = true;

if ($tab === 'neraca') {
$defaultNeraca = [
    'A1' => [
        'nama_kategori' => 'A.1. Aset Lancar',
        'items' => [
            ['kode' => 'A.1.1', 'nama' => 'Kas Simpan Pinjam', 'saldo' => 0, 'is_kontra' => false],
            ['kode' => 'A.1.2', 'nama' => 'Kas Pusat', 'saldo' => 0, 'is_kontra' => false],
            ['kode' => 'A.1.3', 'nama' => 'Kas Bank', 'saldo' => 0, 'is_kontra' => false],
            ['kode' => 'A.1.4', 'nama' => 'Kas Toko', 'saldo' => 0, 'is_kontra' => false],
            ['kode' => 'A.1.5', 'nama' => 'Piutang Pinjaman Anggota', 'saldo' => 0, 'is_kontra' => false],
        ]
    ],
    'A2' => [
        'nama_kategori' => 'A.2. Aset Tetap',
        'items' => [
            ['kode' => 'A.2.1', 'nama' => 'Inventaris', 'saldo' => 0, 'is_kontra' => false],
            ['kode' => 'A.2.2', 'nama' => 'Akumulasi Penyusutan Inventaris', 'saldo' => 0, 'is_kontra' => true],
        ]
    ],
    'B1' => [
        'nama_kategori' => 'B.1. Kewajiban Lancar',
        'items' => [
            ['kode' => 'B.1.1', 'nama' => 'Beban yang akan dibayar', 'saldo' => 0, 'is_kontra' => false],
            ['kode' => 'B.1.2', 'nama' => 'Manasuka', 'saldo' => 0, 'is_kontra' => false],
            ['kode' => 'B.1.3', 'nama' => 'Simpanan Pendidikan', 'saldo' => 0, 'is_kontra' => false],
            ['kode' => 'B.1.4', 'nama' => 'Jasa Simpanan Pendidikan', 'saldo' => 0, 'is_kontra' => false],
        ]
    ],
    'B2' => [
        'nama_kategori' => 'B.2. Dana',
        'items' => [
            ['kode' => 'B.2.1', 'nama' => 'Pendidikan', 'saldo' => 0, 'is_kontra' => false],
            ['kode' => 'B.2.2', 'nama' => 'Pengurus', 'saldo' => 0, 'is_kontra' => false],
            ['kode' => 'B.2.3', 'nama' => 'Kesejahteraan Pegawai', 'saldo' => 0, 'is_kontra' => false],
            ['kode' => 'B.2.4', 'nama' => 'Sosial', 'saldo' => 0, 'is_kontra' => false],
            ['kode' => 'B.2.5', 'nama' => 'Pemdaker', 'saldo' => 0, 'is_kontra' => false],
        ]
    ],
    'B3' => [
        'nama_kategori' => 'B.3. Ekuitas/Modal',
        'items' => [
            ['kode' => 'B.3.1', 'nama' => 'Simpanan Pokok', 'saldo' => 0, 'is_kontra' => false],
            ['kode' => 'B.3.2', 'nama' => 'Simpanan Wajib', 'saldo' => 0, 'is_kontra' => false],
            ['kode' => 'B.3.3', 'nama' => 'Cadangan Modal', 'saldo' => 0, 'is_kontra' => false],
            ['kode' => 'B.3.4', 'nama' => 'Dana Asuransi', 'saldo' => 0, 'is_kontra' => false],
            ['kode' => 'B.3.5', 'nama' => 'Seragam', 'saldo' => 0, 'is_kontra' => false],
        ]
    ],
    'B4' => [
        'nama_kategori' => 'B.4. SHU',
        'items' => [
            ['kode' => 'B.4.1', 'nama' => 'SHU Tahun Sebelumnya', 'saldo' => 0, 'is_kontra' => false],
            ['kode' => 'B.4.2', 'nama' => 'SHU Tahun Berjalan', 'saldo' => 0, 'is_kontra' => false],
        ]
    ]
];
$rawNeraca = get_setting('neraca_saldo');
$neracaConfig = $rawNeraca ? json_decode($rawNeraca, true) : $defaultNeraca;
if (!is_array($neracaConfig) || empty($neracaConfig)) $neracaConfig = $defaultNeraca;

// Pre-aggregate simpanan, pinjaman, angsuran, simpanan pendidikan & buku_kas (Prepared Statements)
$stmtNerSimp = $db->prepare("SELECT jenis_simpanan, COALESCE(SUM(CASE WHEN tipe_transaksi='setor' THEN nominal ELSE -nominal END), 0) AS net_val FROM simpanan WHERE tanggal <= ? GROUP BY jenis_simpanan");
$stmtNerSimp->execute([$tglSelesai]);
$nerSimpMap = ['pokok' => 0.0, 'wajib' => 0.0, 'manasuka' => 0.0, 'all' => 0.0];
foreach ($stmtNerSimp->fetchAll(PDO::FETCH_ASSOC) as $ns) {
    $v = (float)$ns['net_val'];
    $nerSimpMap['all'] += $v;
    if ($ns['jenis_simpanan'] === 'pokok') $nerSimpMap['pokok'] += $v;
    elseif ($ns['jenis_simpanan'] === 'wajib') $nerSimpMap['wajib'] += $v;
    elseif (in_array($ns['jenis_simpanan'], ['sukarela', 'manasuka'], true)) $nerSimpMap['manasuka'] += $v;
}

$stmtNerSpDetail = $db->prepare("
    SELECT simpanan_pendidikan_id,
           COALESCE(SUM(CASE WHEN nominal > 0 THEN nominal ELSE 0 END), 0) AS pos_val,
           COALESCE(SUM(CASE WHEN nominal < 0 THEN ABS(nominal) ELSE 0 END), 0) AS neg_val
    FROM simpanan_pendidikan_setoran
    WHERE tanggal_bayar <= ?
    GROUP BY simpanan_pendidikan_id
");
$stmtNerSpDetail->execute([$tglSelesai]);
$nerTotalSp = 0.0;        // Arus kas bersih (pos - neg) untuk A.1.1 Kas SP
$nerTotalSpPokok = 0.0;   // Sisa pokok Simpanan Pendidikan (B.1.3)
$nerTotalSpJasaOut = 0.0; // Porsi jasa yang dibayarkan saat pencairan > pokok terkumpul (mengurangi B.1.4)
foreach ($stmtNerSpDetail->fetchAll(PDO::FETCH_ASSOC) as $spd) {
    $posSp = (float)$spd['pos_val'];
    $negSp = (float)$spd['neg_val'];
    $nerTotalSp += ($posSp - $negSp);
    $nerTotalSpPokok += max(0.0, $posSp - $negSp);
    $nerTotalSpJasaOut += max(0.0, $negSp - $posSp);
}

$stmtNerPinj = $db->prepare("SELECT COALESCE(SUM(jumlah_pinjaman), 0) AS tot_cair, COALESCE(SUM(asuransi), 0) AS tot_asur FROM pinjaman WHERE tanggal_pencairan <= ? AND status IN ('berjalan', 'lunas')");
$stmtNerPinj->execute([$tglSelesai]);
$nerPinjRow = $stmtNerPinj->fetch(PDO::FETCH_ASSOC);
$nerTotalCair = (float)($nerPinjRow['tot_cair'] ?? 0);
$nerTotalAsuransi = (float)($nerPinjRow['tot_asur'] ?? 0);

$stmtNerAngs = $db->prepare("SELECT COALESCE(SUM(jumlah_bayar), 0) AS tot_bayar, COALESCE(SUM(angsuran_pokok), 0) AS tot_pokok FROM angsuran WHERE tanggal_bayar <= ?");
$stmtNerAngs->execute([$tglSelesai]);
$nerAngsRow = $stmtNerAngs->fetch(PDO::FETCH_ASSOC);
$nerTotalAngsBayar = (float)($nerAngsRow['tot_bayar'] ?? 0);
$nerTotalAngsPokok = (float)($nerAngsRow['tot_pokok'] ?? 0);

$stmtNerBkTipe = $db->prepare("SELECT tipe_kas, COALESCE(SUM(kas_masuk - kas_keluar), 0) AS net_val FROM buku_kas WHERE tanggal <= ? GROUP BY tipe_kas");
$stmtNerBkTipe->execute([$tglSelesai]);
$nerBkTipeMap = [];
foreach ($stmtNerBkTipe->fetchAll(PDO::FETCH_ASSOC) as $nb) {
    $nerBkTipeMap[$nb['tipe_kas']] = (float)$nb['net_val'];
}

$stmtBkKatNet = $db->prepare("SELECT COALESCE(SUM(kas_masuk - kas_keluar), 0) FROM buku_kas WHERE (kategori LIKE ? OR kategori LIKE ?) AND tanggal <= ?");
$stmtBkKatNetTahun = $db->prepare("SELECT COALESCE(SUM(kas_masuk - kas_keluar), 0) FROM buku_kas WHERE (kategori LIKE ? OR kategori LIKE ?) AND tanggal BETWEEN ? AND ?");
$stmtBkKatKontra = $db->prepare("SELECT COALESCE(SUM(kas_masuk - kas_keluar), 0) FROM buku_kas WHERE (kategori LIKE ? OR kategori = ?) AND tanggal <= ?");
$stmtBkKatAT = $db->prepare("SELECT COALESCE(SUM(kas_keluar - kas_masuk), 0) FROM buku_kas WHERE (kategori LIKE ? OR kategori = ?) AND tanggal <= ?");
$shuPindahanSebelum = get_shu_pindahan_sebelum($tahunBuku);
$penyusutanPindahanSebelum = get_penyusutan_pindahan_sebelum($tahunBuku);

foreach ($neracaConfig as $grpKey => $grp) {
    $grpItems = [];
    $grpSubtotal = 0;

    foreach ($grp['items'] ?? [] as $item) {
        $kode = trim($item['kode'] ?? '');
        $nama = trim($item['nama'] ?? '');
        $namaLower = strtolower($nama);
        $saldoAwal = (float)($item['saldo'] ?? 0);
        $isKontra = !empty($item['is_kontra']);
        $saldoReal = $saldoAwal;
        $likeKode = "%[{$kode}]%";
        $likeNama = "%{$nama}%";

        if ($grpKey === 'A1') {
            if ($kode === 'A.1.1' || strpos($namaLower, 'simpan pinjam') !== false || strpos($namaLower, 'kas sp') !== false) {
                $mutasiSP = $nerSimpMap['all'] + $nerTotalSp - $nerTotalCair + $nerTotalAngsBayar + $nerTotalAsuransi + ($nerBkTipeMap['kas_sp'] ?? 0.0);
                $saldoReal = $saldoAwal + $mutasiSP;
            } elseif ($kode === 'A.1.2' || strpos($namaLower, 'pusat') !== false || strpos($namaLower, 'kas umum') !== false) {
                $saldoReal = $saldoAwal + ($nerBkTipeMap['kas_umum'] ?? 0.0);
            } elseif ($kode === 'A.1.3' || strpos($namaLower, 'bank') !== false) {
                $saldoReal = $saldoAwal + ($nerBkTipeMap['kas_bank'] ?? 0.0);
            } elseif ($kode === 'A.1.4' || strpos($namaLower, 'toko') !== false) {
                $saldoReal = $saldoAwal + ($nerBkTipeMap['kas_toko'] ?? 0.0);
            } elseif ($kode === 'A.1.5' || strpos($namaLower, 'piutang') !== false) {
                $saldoReal = $saldoAwal + max(0, $nerTotalCair - $nerTotalAngsPokok);
            } else {
                $stmtBkKatNet->execute([$likeKode, $likeNama, $tglSelesai]);
                $saldoReal = $saldoAwal + (float)$stmtBkKatNet->fetchColumn();
            }
        } elseif ($grpKey === 'A2') {
            if ($isKontra) {
                $stmtBkKatKontra->execute([$likeKode, $nama, $tglSelesai]);
                $saldoReal = abs($saldoAwal) + (float)$stmtBkKatKontra->fetchColumn() - $penyusutanPindahanSebelum;
            } else {
                $stmtBkKatAT->execute([$likeKode, $nama, $tglSelesai]);
                $saldoReal = $saldoAwal + (float)$stmtBkKatAT->fetchColumn() - $penyusutanPindahanSebelum;
            }
        } elseif ($grpKey === 'B1') {
            if (strpos($namaLower, 'manasuka') !== false || strpos($namaLower, 'sukarela') !== false) {
                $saldoReal = $saldoAwal + $nerSimpMap['manasuka'];
            } elseif ($kode === 'B.1.4' || strpos($namaLower, 'jasa simpanan pendidikan') !== false) {
                $stmtBkKatNet->execute([$likeKode, $likeNama, $tglSelesai]);
                $saldoReal = $saldoAwal + (float)$stmtBkKatNet->fetchColumn() - $nerTotalSpJasaOut;
            } elseif ($kode === 'B.1.3' || strpos($namaLower, 'pendidikan') !== false) {
                $saldoReal = $saldoAwal + $nerTotalSpPokok;
            } else {
                $stmtBkKatNet->execute([$likeKode, $likeNama, $tglSelesai]);
                $saldoReal = $saldoAwal + (float)$stmtBkKatNet->fetchColumn();
            }
        } elseif ($grpKey === 'B2') {
            $stmtBkKatNet->execute([$likeKode, $likeNama, $tglSelesai]);
            $saldoReal = $saldoAwal + (float)$stmtBkKatNet->fetchColumn();
        } elseif ($grpKey === 'B3') {
            if (strpos($namaLower, 'simpanan pokok') !== false) {
                $saldoReal = $saldoAwal + $nerSimpMap['pokok'];
            } elseif (strpos($namaLower, 'simpanan wajib') !== false) {
                $saldoReal = $saldoAwal + $nerSimpMap['wajib'];
            } elseif ($kode === 'B.3.4' || strpos($namaLower, 'asuransi') !== false) {
                $stmtBkKatNet->execute([$likeKode, $likeNama, $tglSelesai]);
                $saldoReal = $saldoAwal + $nerTotalAsuransi + (float)$stmtBkKatNet->fetchColumn();
            } else {
                $stmtBkKatNet->execute([$likeKode, $likeNama, $tglSelesai]);
                $saldoReal = $saldoAwal + (float)$stmtBkKatNet->fetchColumn();
            }
        } elseif ($grpKey === 'B4') {
            if ($kode === 'B.4.2' || strpos($namaLower, 'tahun berjalan') !== false) {
                $stmtBkKatNetTahun->execute(['%[B.4.2]%', '%Tahun Berjalan%', "$tahunBuku-01-01", $tglSelesai]);
                $saldoReal = $saldoAwal + $shuTahunBerjalan + (float)$stmtBkKatNetTahun->fetchColumn();
            } else {
                $stmtBkKatNet->execute(['%[B.4.1]%', '%Tahun Sebelumnya%', $tglSelesai]);
                $saldoReal = $saldoAwal + $shuPindahanSebelum + (float)$stmtBkKatNet->fetchColumn();
            }
        }

        $grpItems[] = [
            'kode'      => $kode,
            'nama'      => $nama,
            'saldo'     => $saldoReal,
            'is_kontra' => $isKontra
        ];

        if ($grpKey === 'A1') {
            $totalAktivaNeraca += $saldoReal;
            $grpSubtotal += $saldoReal;
        } elseif ($grpKey === 'A2') {
            if ($isKontra) {
                $totalAktivaNeraca -= $saldoReal;
                $grpSubtotal -= $saldoReal;
            } else {
                $totalAktivaNeraca += $saldoReal;
                $grpSubtotal += $saldoReal;
            }
        } else {
            $totalPasivaNeraca += $saldoReal;
            $grpSubtotal += $saldoReal;
        }
    }

    $neracaCalculated[$grpKey] = [
        'nama_kategori' => $grp['nama_kategori'] ?? $grpKey,
        'subtotal'      => $grpSubtotal,
        'items'         => $grpItems
    ];
}

$selisihNeraca = abs($totalAktivaNeraca - $totalPasivaNeraca);
$isNeracaBalance = ($selisihNeraca < 1.0);
} // End if tab === neraca

// E. PENGATURAN PEMBAGIAN SHU RESMI (AD/ART)
$shuPembagianCalculated = [];
$totalAlokasiShuRp = 0;
$totalPersenShu = 0;
$alokasiJasaModalRp = 0;
$alokasiJasaUsahaRp = 0;
$dasarShuBagi = max(0, $shuTahunBerjalan);

if (in_array($tab, ['rekap_shu', 'pembagian_shu'], true)) {
$defaultShu = [
    ['id' => 1, 'nama' => 'Jasa Modal (Simpanan) Anggota', 'persen' => 25.00, 'locked' => true],
    ['id' => 2, 'nama' => 'Jasa Usaha Anggota - Simpan Pinjam', 'persen' => 25.00, 'locked' => true],
    ['id' => 3, 'nama' => 'Dana Cadangan', 'persen' => 20.00, 'locked' => true],
    ['id' => 4, 'nama' => 'Dana Pemdaker', 'persen' => 5.00, 'locked' => false],
    ['id' => 5, 'nama' => 'Dana Pengurus', 'persen' => 10.00, 'locked' => false],
    ['id' => 6, 'nama' => 'Dana Kesejahteraan Pegawai', 'persen' => 5.00, 'locked' => false],
    ['id' => 7, 'nama' => 'Dana Pendidikan', 'persen' => 5.00, 'locked' => false],
    ['id' => 8, 'nama' => 'Dana Sosial', 'persen' => 5.00, 'locked' => false],
];
$rawShu = get_setting('pembagian_shu');
$shuListConfig = $rawShu ? json_decode($rawShu, true) : $defaultShu;
if (!is_array($shuListConfig) || empty($shuListConfig)) $shuListConfig = $defaultShu;

foreach ($shuListConfig as $pos) {
    $persen = (float)($pos['persen'] ?? 0);
    $nominalAlokasi = ($persen / 100) * $dasarShuBagi;
    $totalAlokasiShuRp += $nominalAlokasi;
    $totalPersenShu += $persen;

    if ($pos['id'] == 1) $alokasiJasaModalRp = $nominalAlokasi;
    if ($pos['id'] == 2) $alokasiJasaUsahaRp = $nominalAlokasi;

    $shuPembagianCalculated[] = [
        'id'      => $pos['id'] ?? 0,
        'nama'    => $pos['nama'] ?? '',
        'persen'  => $persen,
        'nominal' => $nominalAlokasi
    ];
}
} // End if tab needs pembagian_shu

// E2. PERUBAHAN EKUITAS / MUTASI POS NERACA (SELURUH AKTIVA & PASIVA)
$ekuitasGroups = [];
$totEkAktiva = ['awal' => 0.0, 'tambah' => 0.0, 'kurang' => 0.0, 'akhir' => 0.0];
$totEkPasiva = ['awal' => 0.0, 'tambah' => 0.0, 'kurang' => 0.0, 'akhir' => 0.0];

if ($tab === 'pembagian_shu') {
    $tglAwalEk = sprintf('%04d-01-01', $tahunBuku);
    $rawNerEk = get_setting('neraca_saldo');
    $nerEkCfg = $rawNerEk ? json_decode($rawNerEk, true) : [];
    if (!is_array($nerEkCfg) || empty($nerEkCfg)) {
        $nerEkCfg = [
            'A1' => [
                'nama_kategori' => 'A.1. Aset Lancar',
                'items' => [
                    ['kode' => 'A.1.1', 'nama' => 'Kas Simpan Pinjam', 'saldo' => 0, 'is_kontra' => false],
                    ['kode' => 'A.1.2', 'nama' => 'Kas Pusat', 'saldo' => 0, 'is_kontra' => false],
                    ['kode' => 'A.1.3', 'nama' => 'Kas Bank', 'saldo' => 0, 'is_kontra' => false],
                    ['kode' => 'A.1.4', 'nama' => 'Kas Toko', 'saldo' => 0, 'is_kontra' => false],
                    ['kode' => 'A.1.5', 'nama' => 'Piutang Pinjaman Anggota', 'saldo' => 0, 'is_kontra' => false],
                ]
            ],
            'A2' => [
                'nama_kategori' => 'A.2. Aset Tetap',
                'items' => [
                    ['kode' => 'A.2.1', 'nama' => 'Inventaris', 'saldo' => 0, 'is_kontra' => false],
                    ['kode' => 'A.2.2', 'nama' => 'Akumulasi Penyusutan Inventaris', 'saldo' => 0, 'is_kontra' => true],
                ]
            ],
            'B1' => [
                'nama_kategori' => 'B.1. Kewajiban Lancar',
                'items' => [
                    ['kode' => 'B.1.1', 'nama' => 'Beban yang akan dibayar', 'saldo' => 0, 'is_kontra' => false],
                    ['kode' => 'B.1.2', 'nama' => 'Manasuka', 'saldo' => 0, 'is_kontra' => false],
                    ['kode' => 'B.1.3', 'nama' => 'Simpanan Pendidikan', 'saldo' => 0, 'is_kontra' => false],
                    ['kode' => 'B.1.4', 'nama' => 'Jasa Simpanan Pendidikan', 'saldo' => 0, 'is_kontra' => false],
                ]
            ],
            'B2' => [
                'nama_kategori' => 'B.2. Dana',
                'items' => [
                    ['kode' => 'B.2.1', 'nama' => 'Pendidikan', 'saldo' => 0, 'is_kontra' => false],
                    ['kode' => 'B.2.2', 'nama' => 'Pengurus', 'saldo' => 0, 'is_kontra' => false],
                    ['kode' => 'B.2.3', 'nama' => 'Kesejahteraan Pegawai', 'saldo' => 0, 'is_kontra' => false],
                    ['kode' => 'B.2.4', 'nama' => 'Sosial', 'saldo' => 0, 'is_kontra' => false],
                    ['kode' => 'B.2.5', 'nama' => 'Pemdaker', 'saldo' => 0, 'is_kontra' => false],
                ]
            ],
            'B3' => [
                'nama_kategori' => 'B.3. Ekuitas/Modal',
                'items' => [
                    ['kode' => 'B.3.1', 'nama' => 'Simpanan Pokok', 'saldo' => 0, 'is_kontra' => false],
                    ['kode' => 'B.3.2', 'nama' => 'Simpanan Wajib', 'saldo' => 0, 'is_kontra' => false],
                    ['kode' => 'B.3.3', 'nama' => 'Cadangan Modal', 'saldo' => 0, 'is_kontra' => false],
                    ['kode' => 'B.3.4', 'nama' => 'Dana Asuransi', 'saldo' => 0, 'is_kontra' => false],
                    ['kode' => 'B.3.5', 'nama' => 'Seragam', 'saldo' => 0, 'is_kontra' => false],
                ]
            ],
            'B4' => [
                'nama_kategori' => 'B.4. SHU',
                'items' => [
                    ['kode' => 'B.4.1', 'nama' => 'SHU Tahun Sebelumnya', 'saldo' => 0, 'is_kontra' => false],
                    ['kode' => 'B.4.2', 'nama' => 'SHU Tahun Berjalan', 'saldo' => 0, 'is_kontra' => false],
                ]
            ]
        ];
    }

    // 1. Simpanan (Pokok, Wajib, Manasuka): Awal, Tambah (setor), Kurang (tarik)
    $stEkSimp = $db->prepare("
        SELECT jenis_simpanan,
               COALESCE(SUM(CASE WHEN tanggal < ? THEN (CASE WHEN tipe_transaksi='setor' THEN nominal ELSE -nominal END) ELSE 0 END), 0) AS awal_val,
               COALESCE(SUM(CASE WHEN tanggal BETWEEN ? AND ? AND tipe_transaksi='setor' THEN nominal ELSE 0 END), 0) AS tambah_val,
               COALESCE(SUM(CASE WHEN tanggal BETWEEN ? AND ? AND tipe_transaksi='tarik' THEN nominal ELSE 0 END), 0) AS kurang_val
        FROM simpanan
        WHERE tanggal <= ?
        GROUP BY jenis_simpanan
    ");
    $stEkSimp->execute([$tglAwalEk, $tglAwalEk, $tglSelesai, $tglAwalEk, $tglSelesai, $tglSelesai]);
    $ekSimp = [
        'pokok'    => ['a'=>0.0,'t'=>0.0,'k'=>0.0],
        'wajib'    => ['a'=>0.0,'t'=>0.0,'k'=>0.0],
        'manasuka' => ['a'=>0.0,'t'=>0.0,'k'=>0.0],
        'all'      => ['a'=>0.0,'t'=>0.0,'k'=>0.0]
    ];
    foreach ($stEkSimp->fetchAll(PDO::FETCH_ASSOC) as $es) {
        $a = (float)$es['awal_val']; $t = (float)$es['tambah_val']; $k = (float)$es['kurang_val'];
        $ekSimp['all']['a'] += $a; $ekSimp['all']['t'] += $t; $ekSimp['all']['k'] += $k;
        $j = $es['jenis_simpanan'];
        if ($j === 'pokok' || $j === 'wajib') {
            $ekSimp[$j]['a'] += $a; $ekSimp[$j]['t'] += $t; $ekSimp[$j]['k'] += $k;
        } elseif (in_array($j, ['sukarela', 'manasuka'], true)) {
            $ekSimp['manasuka']['a'] += $a; $ekSimp['manasuka']['t'] += $t; $ekSimp['manasuka']['k'] += $k;
        }
    }

    // 2. Simpanan Pendidikan (dipisah pokok vs porsi jasa, serta arus kas SP)
    $stEkSpAll = $db->prepare("
        SELECT simpanan_pendidikan_id,
               COALESCE(SUM(CASE WHEN tanggal_bayar < ? AND nominal > 0 THEN nominal ELSE 0 END), 0) AS pos_awal,
               COALESCE(SUM(CASE WHEN tanggal_bayar < ? AND nominal < 0 THEN ABS(nominal) ELSE 0 END), 0) AS neg_awal,
               COALESCE(SUM(CASE WHEN tanggal_bayar BETWEEN ? AND ? AND nominal > 0 THEN nominal ELSE 0 END), 0) AS pos_thn,
               COALESCE(SUM(CASE WHEN tanggal_bayar BETWEEN ? AND ? AND nominal < 0 THEN ABS(nominal) ELSE 0 END), 0) AS neg_thn
        FROM simpanan_pendidikan_setoran
        WHERE tanggal_bayar <= ?
        GROUP BY simpanan_pendidikan_id
    ");
    $stEkSpAll->execute([$tglAwalEk, $tglAwalEk, $tglAwalEk, $tglSelesai, $tglAwalEk, $tglSelesai, $tglSelesai]);
    $ekSpKas = ['a' => 0.0, 't' => 0.0, 'k' => 0.0];
    $ekSpPokok = ['a' => 0.0, 't' => 0.0, 'k' => 0.0];
    $ekSpJasaOut = ['a' => 0.0, 'k' => 0.0];
    foreach ($stEkSpAll->fetchAll(PDO::FETCH_ASSOC) as $spd) {
        $pa = (float)$spd['pos_awal']; $na = (float)$spd['neg_awal'];
        $pt = (float)$spd['pos_thn'];  $nt = (float)$spd['neg_thn'];
        $ekSpKas['a'] += ($pa - $na);
        $ekSpKas['t'] += $pt;
        $ekSpKas['k'] += $nt;

        $pokokAwalRec = max(0.0, $pa - $na);
        $jasaOutAwalRec = max(0.0, $na - $pa);
        $pokokAkhirRec = max(0.0, ($pa + $pt) - ($na + $nt));
        $jasaOutAkhirRec = max(0.0, ($na + $nt) - ($pa + $pt));

        $ekSpPokok['a'] += $pokokAwalRec;
        $ekSpPokok['t'] += $pt;
        $ekSpPokok['k'] += max(0.0, ($pokokAwalRec + $pt) - $pokokAkhirRec);
        $ekSpJasaOut['a'] += $jasaOutAwalRec;
        $ekSpJasaOut['k'] += max(0.0, $jasaOutAkhirRec - $jasaOutAwalRec);
    }

    // 3. Pinjaman & Asuransi
    $stEkPinj = $db->prepare("
        SELECT COALESCE(SUM(CASE WHEN tanggal_pencairan < ? THEN jumlah_pinjaman ELSE 0 END), 0) AS cair_awal,
               COALESCE(SUM(CASE WHEN tanggal_pencairan BETWEEN ? AND ? THEN jumlah_pinjaman ELSE 0 END), 0) AS cair_thn,
               COALESCE(SUM(CASE WHEN tanggal_pencairan < ? THEN asuransi ELSE 0 END), 0) AS asur_awal,
               COALESCE(SUM(CASE WHEN tanggal_pencairan BETWEEN ? AND ? THEN asuransi ELSE 0 END), 0) AS asur_thn
        FROM pinjaman
        WHERE tanggal_pencairan <= ? AND status IN ('berjalan', 'lunas')
    ");
    $stEkPinj->execute([$tglAwalEk, $tglAwalEk, $tglSelesai, $tglAwalEk, $tglAwalEk, $tglSelesai, $tglSelesai]);
    $ekPinjRow = $stEkPinj->fetch(PDO::FETCH_ASSOC);
    $ekCairAwal = (float)($ekPinjRow['cair_awal'] ?? 0);
    $ekCairThn  = (float)($ekPinjRow['cair_thn'] ?? 0);
    $ekAsurAwal = (float)($ekPinjRow['asur_awal'] ?? 0);
    $ekAsurThn  = (float)($ekPinjRow['asur_thn'] ?? 0);

    // 4. Angsuran (total bayar untuk Kas SP, pokok untuk Piutang)
    $stEkAngs = $db->prepare("
        SELECT COALESCE(SUM(CASE WHEN tanggal_bayar < ? THEN jumlah_bayar ELSE 0 END), 0) AS bayar_awal,
               COALESCE(SUM(CASE WHEN tanggal_bayar BETWEEN ? AND ? AND jumlah_bayar > 0 THEN jumlah_bayar ELSE 0 END), 0) AS bayar_in,
               COALESCE(SUM(CASE WHEN tanggal_bayar BETWEEN ? AND ? AND jumlah_bayar < 0 THEN ABS(jumlah_bayar) ELSE 0 END), 0) AS bayar_out,
               COALESCE(SUM(CASE WHEN tanggal_bayar < ? THEN angsuran_pokok ELSE 0 END), 0) AS pokok_awal,
               COALESCE(SUM(CASE WHEN tanggal_bayar BETWEEN ? AND ? AND angsuran_pokok > 0 THEN angsuran_pokok ELSE 0 END), 0) AS pokok_in,
               COALESCE(SUM(CASE WHEN tanggal_bayar BETWEEN ? AND ? AND angsuran_pokok < 0 THEN ABS(angsuran_pokok) ELSE 0 END), 0) AS pokok_out
        FROM angsuran
        WHERE tanggal_bayar <= ?
    ");
    $stEkAngs->execute([$tglAwalEk, $tglAwalEk, $tglSelesai, $tglAwalEk, $tglSelesai, $tglAwalEk, $tglAwalEk, $tglSelesai, $tglAwalEk, $tglSelesai, $tglSelesai]);
    $ekAngsRow = $stEkAngs->fetch(PDO::FETCH_ASSOC);

    // 5. Buku Kas per tipe_kas
    $stEkBkTipe = $db->prepare("
        SELECT tipe_kas,
               COALESCE(SUM(CASE WHEN tanggal < ? THEN (kas_masuk - kas_keluar) ELSE 0 END), 0) AS awal_val,
               COALESCE(SUM(CASE WHEN tanggal BETWEEN ? AND ? THEN kas_masuk ELSE 0 END), 0) AS masuk_val,
               COALESCE(SUM(CASE WHEN tanggal BETWEEN ? AND ? THEN kas_keluar ELSE 0 END), 0) AS keluar_val
        FROM buku_kas
        WHERE tanggal <= ?
        GROUP BY tipe_kas
    ");
    $stEkBkTipe->execute([$tglAwalEk, $tglAwalEk, $tglSelesai, $tglAwalEk, $tglSelesai, $tglSelesai]);
    $ekBkTipe = [];
    foreach ($stEkBkTipe->fetchAll(PDO::FETCH_ASSOC) as $ebt) {
        $ekBkTipe[$ebt['tipe_kas']] = [
            'a' => (float)$ebt['awal_val'],
            't' => (float)$ebt['masuk_val'],
            'k' => (float)$ebt['keluar_val']
        ];
    }

    // 6. Buku Kas per kategori
    $stEkBk = $db->prepare("
        SELECT COALESCE(SUM(CASE WHEN tanggal < ? THEN (kas_masuk - kas_keluar) ELSE 0 END), 0) AS awal_val,
               COALESCE(SUM(CASE WHEN tanggal BETWEEN ? AND ? THEN kas_masuk ELSE 0 END), 0) AS masuk_val,
               COALESCE(SUM(CASE WHEN tanggal BETWEEN ? AND ? THEN kas_keluar ELSE 0 END), 0) AS keluar_val
        FROM buku_kas
        WHERE (kategori LIKE ? OR kategori LIKE ?) AND tanggal <= ?
    ");
    $stEkBkExact = $db->prepare("
        SELECT COALESCE(SUM(CASE WHEN tanggal < ? THEN (kas_masuk - kas_keluar) ELSE 0 END), 0) AS awal_val,
               COALESCE(SUM(CASE WHEN tanggal BETWEEN ? AND ? THEN kas_masuk ELSE 0 END), 0) AS masuk_val,
               COALESCE(SUM(CASE WHEN tanggal BETWEEN ? AND ? THEN kas_keluar ELSE 0 END), 0) AS keluar_val
        FROM buku_kas
        WHERE (kategori LIKE ? OR kategori = ?) AND tanggal <= ?
    ");
    $shuPindahanEk = get_shu_pindahan_sebelum($tahunBuku);
    $penyusutanPindahanEk = get_penyusutan_pindahan_sebelum($tahunBuku);

    foreach (['A1', 'A2', 'B1', 'B2', 'B3', 'B4'] as $gk) {
        if (empty($nerEkCfg[$gk]['items'])) continue;
        $grpRows = [];
        $grpSub = ['awal' => 0.0, 'tambah' => 0.0, 'kurang' => 0.0, 'akhir' => 0.0];

        foreach ($nerEkCfg[$gk]['items'] as $it) {
            $kode = trim($it['kode'] ?? '');
            $nama = trim($it['nama'] ?? '');
            $namaLow = strtolower($nama);
            $sAwalCfg = (float)($it['saldo'] ?? 0);
            $isKontra = !empty($it['is_kontra']);
            $likeKode = "%[{$kode}]%";
            $likeNama = "%{$nama}%";

            $awal = $sAwalCfg;
            $tambah = 0.0;
            $kurang = 0.0;

            if ($gk === 'A1') {
                if ($kode === 'A.1.1' || strpos($namaLow, 'simpan pinjam') !== false || strpos($namaLow, 'kas sp') !== false) {
                    $bkSp = $ekBkTipe['kas_sp'] ?? ['a'=>0.0,'t'=>0.0,'k'=>0.0];
                    $awal += $ekSimp['all']['a'] + $ekSpKas['a'] - $ekCairAwal + (float)($ekAngsRow['bayar_awal'] ?? 0) + $ekAsurAwal + $bkSp['a'];
                    $tambah += $ekSimp['all']['t'] + $ekSpKas['t'] + (float)($ekAngsRow['bayar_in'] ?? 0) + $ekAsurThn + $bkSp['t'];
                    $kurang += $ekSimp['all']['k'] + $ekSpKas['k'] + $ekCairThn + (float)($ekAngsRow['bayar_out'] ?? 0) + $bkSp['k'];
                } elseif ($kode === 'A.1.2' || strpos($namaLow, 'pusat') !== false || strpos($namaLow, 'kas umum') !== false) {
                    $bk = $ekBkTipe['kas_umum'] ?? ['a'=>0.0,'t'=>0.0,'k'=>0.0];
                    $awal += $bk['a']; $tambah += $bk['t']; $kurang += $bk['k'];
                } elseif ($kode === 'A.1.3' || strpos($namaLow, 'bank') !== false) {
                    $bk = $ekBkTipe['kas_bank'] ?? ['a'=>0.0,'t'=>0.0,'k'=>0.0];
                    $awal += $bk['a']; $tambah += $bk['t']; $kurang += $bk['k'];
                } elseif ($kode === 'A.1.4' || strpos($namaLow, 'toko') !== false) {
                    $bk = $ekBkTipe['kas_toko'] ?? ['a'=>0.0,'t'=>0.0,'k'=>0.0];
                    $awal += $bk['a']; $tambah += $bk['t']; $kurang += $bk['k'];
                } elseif ($kode === 'A.1.5' || strpos($namaLow, 'piutang') !== false) {
                    $awal += max(0.0, $ekCairAwal - (float)($ekAngsRow['pokok_awal'] ?? 0));
                    $tambah += $ekCairThn + (float)($ekAngsRow['pokok_out'] ?? 0);
                    $kurang += (float)($ekAngsRow['pokok_in'] ?? 0);
                } else {
                    $stEkBk->execute([$tglAwalEk, $tglAwalEk, $tglSelesai, $tglAwalEk, $tglSelesai, $likeKode, $likeNama, $tglSelesai]);
                    $bkr = $stEkBk->fetch(PDO::FETCH_ASSOC);
                    $awal += (float)($bkr['awal_val'] ?? 0);
                    $tambah += (float)($bkr['masuk_val'] ?? 0);
                    $kurang += (float)($bkr['keluar_val'] ?? 0);
                }
            } elseif ($gk === 'A2') {
                $stEkBkExact->execute([$tglAwalEk, $tglAwalEk, $tglSelesai, $tglAwalEk, $tglSelesai, $likeKode, $nama, $tglSelesai]);
                $bkr = $stEkBkExact->fetch(PDO::FETCH_ASSOC);
                if ($isKontra) {
                    // A.2.2 Akumulasi Penyusutan: Kas Masuk = tambah penyusutan, Kas Keluar = kurangi penyusutan
                    $awal = abs($sAwalCfg) + (float)($bkr['awal_val'] ?? 0) - $penyusutanPindahanEk;
                    $tambah = (float)($bkr['masuk_val'] ?? 0);
                    $kurang = (float)($bkr['keluar_val'] ?? 0);
                } else {
                    // A.2.1 Inventaris: Kas Keluar = beli/tambah aset, Kas Masuk = jual/kurangi aset
                    $awal = $sAwalCfg - (float)($bkr['awal_val'] ?? 0) - $penyusutanPindahanEk;
                    $tambah = (float)($bkr['keluar_val'] ?? 0);
                    $kurang = (float)($bkr['masuk_val'] ?? 0);
                }
            } elseif ($gk === 'B1') {
                if (strpos($namaLow, 'manasuka') !== false || strpos($namaLow, 'sukarela') !== false) {
                    $awal += $ekSimp['manasuka']['a'];
                    $tambah += $ekSimp['manasuka']['t'];
                    $kurang += $ekSimp['manasuka']['k'];
                } elseif ($kode === 'B.1.4' || strpos($namaLow, 'jasa simpanan pendidikan') !== false) {
                    $stEkBk->execute([$tglAwalEk, $tglAwalEk, $tglSelesai, $tglAwalEk, $tglSelesai, $likeKode, $likeNama, $tglSelesai]);
                    $bkr = $stEkBk->fetch(PDO::FETCH_ASSOC);
                    $awal += (float)($bkr['awal_val'] ?? 0) - $ekSpJasaOut['a'];
                    $tambah += (float)($bkr['masuk_val'] ?? 0);
                    $kurang += (float)($bkr['keluar_val'] ?? 0) + $ekSpJasaOut['k'];
                } elseif ($kode === 'B.1.3' || strpos($namaLow, 'pendidikan') !== false) {
                    $awal += $ekSpPokok['a'];
                    $tambah += $ekSpPokok['t'];
                    $kurang += $ekSpPokok['k'];
                } else {
                    $stEkBk->execute([$tglAwalEk, $tglAwalEk, $tglSelesai, $tglAwalEk, $tglSelesai, $likeKode, $likeNama, $tglSelesai]);
                    $bkr = $stEkBk->fetch(PDO::FETCH_ASSOC);
                    $awal += (float)($bkr['awal_val'] ?? 0);
                    $tambah += (float)($bkr['masuk_val'] ?? 0);
                    $kurang += (float)($bkr['keluar_val'] ?? 0);
                }
            } elseif ($gk === 'B2') {
                $stEkBk->execute([$tglAwalEk, $tglAwalEk, $tglSelesai, $tglAwalEk, $tglSelesai, $likeKode, $likeNama, $tglSelesai]);
                $bkr = $stEkBk->fetch(PDO::FETCH_ASSOC);
                $awal += (float)($bkr['awal_val'] ?? 0);
                $tambah += (float)($bkr['masuk_val'] ?? 0);
                $kurang += (float)($bkr['keluar_val'] ?? 0);
            } elseif ($gk === 'B3') {
                if (strpos($namaLow, 'simpanan pokok') !== false) {
                    $awal += $ekSimp['pokok']['a'];
                    $tambah += $ekSimp['pokok']['t'];
                    $kurang += $ekSimp['pokok']['k'];
                } elseif (strpos($namaLow, 'simpanan wajib') !== false) {
                    $awal += $ekSimp['wajib']['a'];
                    $tambah += $ekSimp['wajib']['t'];
                    $kurang += $ekSimp['wajib']['k'];
                } elseif ($kode === 'B.3.4' || strpos($namaLow, 'asuransi') !== false) {
                    $stEkBk->execute([$tglAwalEk, $tglAwalEk, $tglSelesai, $tglAwalEk, $tglSelesai, $likeKode, $likeNama, $tglSelesai]);
                    $bkr = $stEkBk->fetch(PDO::FETCH_ASSOC);
                    $awal += $ekAsurAwal + (float)($bkr['awal_val'] ?? 0);
                    $tambah += $ekAsurThn + (float)($bkr['masuk_val'] ?? 0);
                    $kurang += (float)($bkr['keluar_val'] ?? 0);
                } else {
                    $stEkBk->execute([$tglAwalEk, $tglAwalEk, $tglSelesai, $tglAwalEk, $tglSelesai, $likeKode, $likeNama, $tglSelesai]);
                    $bkr = $stEkBk->fetch(PDO::FETCH_ASSOC);
                    $awal += (float)($bkr['awal_val'] ?? 0);
                    $tambah += (float)($bkr['masuk_val'] ?? 0);
                    $kurang += (float)($bkr['keluar_val'] ?? 0);
                }
            } else { // B4
                if ($kode === 'B.4.2' || strpos($namaLow, 'tahun berjalan') !== false) {
                    $stEkBk->execute([$tglAwalEk, $tglAwalEk, $tglSelesai, $tglAwalEk, $tglSelesai, '%[B.4.2]%', '%Tahun Berjalan%', $tglSelesai]);
                    $bkr = $stEkBk->fetch(PDO::FETCH_ASSOC);
                    $awal = $sAwalCfg;
                    $tambah = max(0.0, $shuTahunBerjalan) + (float)($bkr['masuk_val'] ?? 0);
                    $kurang = max(0.0, -$shuTahunBerjalan) + (float)($bkr['keluar_val'] ?? 0);
                } else {
                    $stEkBk->execute([$tglAwalEk, $tglAwalEk, $tglSelesai, $tglAwalEk, $tglSelesai, '%[B.4.1]%', '%Tahun Sebelumnya%', $tglSelesai]);
                    $bkr = $stEkBk->fetch(PDO::FETCH_ASSOC);
                    $awal += $shuPindahanEk + (float)($bkr['awal_val'] ?? 0);
                    $tambah += (float)($bkr['masuk_val'] ?? 0);
                    $kurang += (float)($bkr['keluar_val'] ?? 0);
                }
            }

            $akhir = $awal + $tambah - $kurang;
            $grpRows[] = [
                'kode'      => $kode,
                'nama'      => $nama,
                'is_kontra' => $isKontra,
                'awal'      => $awal,
                'tambah'    => $tambah,
                'kurang'    => $kurang,
                'akhir'     => $akhir
            ];

            $sign = $isKontra ? -1.0 : 1.0;
            $grpSub['awal']   += $sign * $awal;
            $grpSub['tambah'] += $isKontra ? $kurang : $tambah;
            $grpSub['kurang'] += $isKontra ? $tambah : $kurang;
            $grpSub['akhir']  += $sign * $akhir;
        }

        $side = ($gk === 'A1' || $gk === 'A2') ? 'aktiva' : 'pasiva';
        $ekuitasGroups[$gk] = [
            'side'          => $side,
            'nama_kategori' => $nerEkCfg[$gk]['nama_kategori'] ?? $gk,
            'items'         => $grpRows,
            'subtotal'      => $grpSub
        ];

        if ($side === 'aktiva') {
            $totEkAktiva['awal']   += $grpSub['awal'];
            $totEkAktiva['tambah'] += $grpSub['tambah'];
            $totEkAktiva['kurang'] += $grpSub['kurang'];
            $totEkAktiva['akhir']  += $grpSub['akhir'];
        } else {
            $totEkPasiva['awal']   += $grpSub['awal'];
            $totEkPasiva['tambah'] += $grpSub['tambah'];
            $totEkPasiva['kurang'] += $grpSub['kurang'];
            $totEkPasiva['akhir']  += $grpSub['akhir'];
        }
    }
}

// F. REKAP SHU PER ANGGOTA (OPTIMASI BATCH QUERY - TANPA N+1 QUERY)
$dataRekapShuAnggota = [];
$totAllSP = 0; $totAllSHUSP = 0;
$totAllSW = 0; $totAllSHUSW = 0;
$totAllSM = 0;
$totAllSPend = 0;
$totAllAngsuranPokok = 0;
$totAllSisaPinjaman = 0;
$totAllJP = 0; $totAllSHUJP = 0;
$totAllBungaManasuka = 0;
$totAllSHUAnggota = 0;

if ($tab === 'rekap_shu') {
    // 0. Preload daftar anggota + identifikasi anggota yang sudah keluar (tidak berhak SHU & bunga manasuka)
    $anggotaList = $db->query("SELECT a.id, a.no_anggota, a.nama, a.pekerjaan, a.status, a.tanggal_keluar FROM anggota a ORDER BY " . get_anggota_order_sql($tahunBuku, 'a'))->fetchAll(PDO::FETCH_ASSOC);
    $keluarIds = [];
    foreach ($anggotaList as $agChk) {
        $stAg = strtolower(trim((string)($agChk['status'] ?? 'aktif')));
        $tglKel = trim((string)($agChk['tanggal_keluar'] ?? ''));
        if ($stAg !== 'aktif' || ($tglKel !== '' && $tglKel <= $tglSelesai)) {
            $keluarIds[(int)$agChk['id']] = true;
        }
    }

    // 1. Batch Simpanan per anggota (Pokok, Wajib, Manasuka) s/d $tglSelesai
    $stmtBatchSimp = $db->prepare("
        SELECT anggota_id, jenis_simpanan,
               COALESCE(SUM(CASE WHEN tipe_transaksi='setor' THEN nominal ELSE -nominal END), 0) AS net_val
        FROM simpanan
        WHERE tanggal <= ?
        GROUP BY anggota_id, jenis_simpanan
    ");
    $stmtBatchSimp->execute([$tglSelesai]);
    $spByAg = []; $swByAg = []; $smByAg = [];
    $totPokokAll = 0.0; $totWajibAll = 0.0;
    foreach ($stmtBatchSimp->fetchAll(PDO::FETCH_ASSOC) as $bs) {
        $aid = (int)$bs['anggota_id'];
        $val = (float)$bs['net_val'];
        $isKel = !empty($keluarIds[$aid]);
        if ($bs['jenis_simpanan'] === 'pokok') {
            $spByAg[$aid] = ($spByAg[$aid] ?? 0.0) + $val;
            if (!$isKel) $totPokokAll += $val;
        } elseif ($bs['jenis_simpanan'] === 'wajib') {
            $swByAg[$aid] = ($swByAg[$aid] ?? 0.0) + $val;
            if (!$isKel) $totWajibAll += $val;
        } elseif (in_array($bs['jenis_simpanan'], ['sukarela', 'manasuka'], true)) {
            $smByAg[$aid] = ($smByAg[$aid] ?? 0.0) + $val;
        }
    }
    $totPokokWajibAll = $totPokokAll + $totWajibAll;

    // 2. Batch Simpanan Pendidikan per anggota s/d $tglSelesai
    $stmtBatchSp = $db->prepare("
        SELECT sp.anggota_id, COALESCE(SUM(sps.nominal), 0) AS net_val
        FROM simpanan_pendidikan_setoran sps
        JOIN simpanan_pendidikan sp ON sps.simpanan_pendidikan_id = sp.id
        WHERE sps.tanggal_bayar <= ?
        GROUP BY sp.anggota_id
    ");
    $stmtBatchSp->execute([$tglSelesai]);
    $sPendByAg = [];
    foreach ($stmtBatchSp->fetchAll(PDO::FETCH_ASSOC) as $bsp) {
        $sPendByAg[(int)$bsp['anggota_id']] = (float)$bsp['net_val'];
    }

    // 3. Batch Pinjaman Cair per anggota s/d $tglSelesai
    $stmtBatchPinj = $db->prepare("
        SELECT anggota_id, COALESCE(SUM(jumlah_pinjaman), 0) AS tot_cair
        FROM pinjaman
        WHERE tanggal_pencairan <= ? AND status IN ('berjalan', 'lunas')
        GROUP BY anggota_id
    ");
    $stmtBatchPinj->execute([$tglSelesai]);
    $cairByAg = [];
    foreach ($stmtBatchPinj->fetchAll(PDO::FETCH_ASSOC) as $bp) {
        $cairByAg[(int)$bp['anggota_id']] = (float)$bp['tot_cair'];
    }

    // 4. Batch Angsuran Pokok (kumulatif s/d akhir periode untuk Sisa Pinjaman) & Bunga Pinjaman (khusus Tahun Buku aktif untuk SHU Jasa Usaha)
    $stmtBatchAngs = $db->prepare("
        SELECT p.anggota_id,
               COALESCE(SUM(ag.angsuran_pokok), 0) AS tot_pokok,
               COALESCE(SUM(CASE WHEN ag.tanggal_bayar BETWEEN ? AND ? THEN ag.angsuran_bunga ELSE 0 END), 0) AS tot_bunga
        FROM angsuran ag
        JOIN pinjaman p ON ag.pinjaman_id = p.id
        WHERE ag.tanggal_bayar <= ?
        GROUP BY p.anggota_id
    ");
    $stmtBatchAngs->execute(["$tahunBuku-01-01", $tglSelesai, $tglSelesai]);
    $angsPokokByAg = []; $jpByAg = [];
    $totBungaPinjamanAll = 0.0;
    foreach ($stmtBatchAngs->fetchAll(PDO::FETCH_ASSOC) as $ba) {
        $aid = (int)$ba['anggota_id'];
        $angsPokokByAg[$aid] = (float)$ba['tot_pokok'];
        $bungaVal = (float)$ba['tot_bunga'];
        $jpByAg[$aid] = $bungaVal;
        if (empty($keluarIds[$aid])) {
            $totBungaPinjamanAll += $bungaVal;
        }
    }

    // 5. Batch Preload Saldo Awal & Mutasi Manasuka (untuk hitung bunga harian 3%/thn di memori)
    $startBunga = "$tahunBuku-01-01";
    $endBunga = "$tahunBuku-12-31";
    $stmtManAwal = $db->prepare("
        SELECT anggota_id,
               COALESCE(SUM(CASE WHEN tipe_transaksi='setor' THEN nominal ELSE -nominal END), 0) AS saldo_awal
        FROM simpanan
        WHERE jenis_simpanan IN ('sukarela', 'manasuka') AND tanggal < ?
        GROUP BY anggota_id
    ");
    $stmtManAwal->execute([$startBunga]);
    $manAwalByAg = [];
    foreach ($stmtManAwal->fetchAll(PDO::FETCH_ASSOC) as $ma) {
        $manAwalByAg[(int)$ma['anggota_id']] = (float)$ma['saldo_awal'];
    }

    $stmtManMut = $db->prepare("
        SELECT anggota_id, tanggal, tipe_transaksi, nominal
        FROM simpanan
        WHERE jenis_simpanan IN ('sukarela', 'manasuka') AND tanggal BETWEEN ? AND ?
        ORDER BY anggota_id ASC, tanggal ASC, id ASC
    ");
    $stmtManMut->execute([$startBunga, $endBunga]);
    $manMutByAg = [];
    foreach ($stmtManMut->fetchAll(PDO::FETCH_ASSOC) as $mm) {
        $manMutByAg[(int)$mm['anggota_id']][] = $mm;
    }

    $dailyRate = 0.03 / 365.0;
    $tsStartBunga = new DateTime($startBunga);
    $tsEndBunga = new DateTime($endBunga);

    // 6. Rakit hasil di memori (0 query di dalam loop!)
    foreach ($anggotaList as $a) {
        $aid = (int)$a['id'];
        $isKeluar = !empty($keluarIds[$aid]);
        $sp = $spByAg[$aid] ?? 0.0;
        $sw = $swByAg[$aid] ?? 0.0;
        $sm = $smByAg[$aid] ?? 0.0;
        $sPend = $sPendByAg[$aid] ?? 0.0;
        $totAngsuranPokok = $angsPokokByAg[$aid] ?? 0.0;
        $totCairAnggota = $cairByAg[$aid] ?? 0.0;
        $sisaPinjaman = $totCairAnggota - $totAngsuranPokok;
        $jp = $jpByAg[$aid] ?? 0.0;

        if ($isKeluar) {
            // Anggota yang sudah keluar tidak dihitung SHU Pokok, SHU Wajib, SHU Pinjaman, maupun Bunga Manasuka
            $shuSP = 0.0;
            $shuSW = 0.0;
            $shuJP = 0.0;
            $bungaManasuka = 0.0;
        } else {
            // SHU Simpanan Pokok, Wajib & Jasa Pinjaman
            $shuSP = ($totPokokWajibAll > 0) ? ($sp * $alokasiJasaModalRp / $totPokokWajibAll) : 0;
            $shuSW = ($totPokokWajibAll > 0) ? ($sw * $alokasiJasaModalRp / $totPokokWajibAll) : 0;
            $shuJP = ($totBungaPinjamanAll > 0) ? ($jp * $alokasiJasaUsahaRp / $totBungaPinjamanAll) : 0;

            // Bunga Manasuka = 3%/tahun dihitung harian (in-memory, identik dengan rumus sebelumnya)
            $currentBalance = $manAwalByAg[$aid] ?? 0.0;
            $tglCurrent = clone $tsStartBunga;
            $bungaManasuka = 0.0;
            foreach ($manMutByAg[$aid] ?? [] as $mut) {
                $tglMut = new DateTime($mut['tanggal']);
                if ($tglMut > $tglCurrent) {
                    $diffDays = $tglCurrent->diff($tglMut)->days;
                    if ($currentBalance > 0 && $diffDays > 0) {
                        $bungaManasuka += $currentBalance * $dailyRate * $diffDays;
                    }
                    $tglCurrent = clone $tglMut;
                }
                if ($mut['tipe_transaksi'] === 'setor') {
                    $currentBalance += (float)$mut['nominal'];
                } else {
                    $currentBalance -= (float)$mut['nominal'];
                }
            }
            if ($tsEndBunga >= $tglCurrent) {
                $diffDays = $tglCurrent->diff($tsEndBunga)->days + 1;
                if ($currentBalance > 0 && $diffDays > 0) {
                    $bungaManasuka += $currentBalance * $dailyRate * $diffDays;
                }
            }
        }

        // Total SHU Diterima Anggota
        $totalDiterima = $shuSP + $shuSW + $shuJP + $bungaManasuka;

        $dataRekapShuAnggota[] = [
            'id'                 => $aid,
            'no_anggota'         => $a['no_anggota'],
            'nama'               => $a['nama'],
            'pekerjaan'          => $a['pekerjaan'],
            'sp'                 => $sp,
            'shu_sp'             => $shuSP,
            'sw'                 => $sw,
            'shu_sw'             => $shuSW,
            'sm'                 => $sm,
            's_pend'             => $sPend,
            'tot_angsuran_pokok' => $totAngsuranPokok,
            'sisa_pinjaman'      => $sisaPinjaman,
            'jp'                 => $jp,
            'shu_jp'             => $shuJP,
            'bunga_manasuka'     => $bungaManasuka,
            'total_diterima'     => $totalDiterima
        ];

        $totAllSP += $sp;
        $totAllSHUSP += $shuSP;
        $totAllSW += $sw;
        $totAllSHUSW += $shuSW;
        $totAllSM += $sm;
        $totAllSPend += $sPend;
        $totAllAngsuranPokok += $totAngsuranPokok;
        $totAllSisaPinjaman += $sisaPinjaman;
        $totAllJP += $jp;
        $totAllSHUJP += $shuJP;
        $totAllBungaManasuka += $bungaManasuka;
        $totAllSHUAnggota += $totalDiterima;
    }
}

// =========================================================================
// 3. EXPORT EXCEL (CSV) PER TAB
// =========================================================================
if (isset($_GET['export']) && in_array($_GET['export'], ['xlsx', 'csv'], true)) {
    require_once __DIR__ . '/../config/xlsx_helper.php';
    $metaLines = [
        'KOPERASI SIMPAN PINJAM GATRA TEKNIKA — ' . strtoupper($validTabs[$tab]),
        'Periode: ' . tgl_dmy($tglMulai) . ' s/d ' . tgl_dmy($tglSelesai) . ' (Tahun ' . $tahunBuku . ')  |  Tanggal Unduh: ' . tgl_indo(date('Y-m-d'), true)
    ];
    $headers = [];
    $rows = [];
    $opts = ['sheetName' => $validTabs[$tab], 'orientation' => 'landscape', 'centerCols' => [0]];

    if ($tab === 'simpanan_wajib') {
        $headers = ['No', 'Status', 'Nama Anggota', 'Saldo Awal'];
        for ($m = 1; $m <= 12; $m++) $headers[] = $monthNames[$m];
        $headers[] = 'Setoran Periode';
        $headers[] = 'Saldo Akhir';
        $opts['centerCols'] = [0, 1];
        $no = 1;
        foreach ($dataSimpananWajib as $r) {
            $stSingkat = normalize_pekerjaan($r['pekerjaan'] ?? '');
            $rowX = [$no++, $stSingkat, $r['nama'], (float)$r['saldo_awal']];
            for ($m = 1; $m <= 12; $m++) $rowX[] = (float)$r['bln'][$m];
            $rowX[] = (float)$r['setor_periode'];
            $rowX[] = (float)$r['saldo_akhir'];
            $rows[] = $rowX;
        }
        $totX = ['TOTAL KESELURUHAN', '', '', (float)$totWajibAwal];
        for ($m = 1; $m <= 12; $m++) $totX[] = (float)$totWajibBln[$m];
        $totX[] = (float)$totWajibSetor;
        $totX[] = (float)$totWajibAkhir;
        $rows[] = ['_type' => 'total', 'cells' => $totX];
    } elseif ($tab === 'simpanan_manasuka') {
        $headers = ['No', 'Status', 'Nama Anggota', 'Saldo Awal'];
        for ($m = 1; $m <= 12; $m++) $headers[] = $monthNames[$m];
        $headers[] = 'Setoran Periode';
        $headers[] = 'Saldo Akhir';
        $opts['centerCols'] = [0, 1];
        $no = 1;
        foreach ($dataSimpananManasuka as $r) {
            $stSingkat = normalize_pekerjaan($r['pekerjaan'] ?? '');
            $rowX = [$no++, $stSingkat, $r['nama'], (float)$r['saldo_awal']];
            for ($m = 1; $m <= 12; $m++) $rowX[] = (float)$r['bln'][$m];
            $rowX[] = (float)$r['setor_periode'];
            $rowX[] = (float)$r['saldo_akhir'];
            $rows[] = $rowX;
        }
        $totX = ['TOTAL KESELURUHAN', '', '', (float)$totManasukaAwal];
        for ($m = 1; $m <= 12; $m++) $totX[] = (float)$totManasukaBln[$m];
        $totX[] = (float)$totManasukaSetor;
        $totX[] = (float)$totManasukaAkhir;
        $rows[] = ['_type' => 'total', 'cells' => $totX];
    } elseif ($tab === 'laporan_hasil_usaha') {
        $headers = ['Kode', 'Nama Rekening Pendapatan & Beban'];
        for ($m = 1; $m <= 12; $m++) $headers[] = $monthNames[$m];
        $headers[] = 'Total (Rp)';
        $rows[] = ['_type' => 'section', 'cells' => ['I.', 'PENDAPATAN USAHA']];
        foreach ($listPendapatanBulanan as $p) {
            $rowX = [$p['kode'], $p['nama']];
            for ($m = 1; $m <= 12; $m++) $rowX[] = (float)$p['bln'][$m];
            $rowX[] = (float)$p['total'];
            $rows[] = $rowX;
        }
        $rowSubPend = ['', 'TOTAL PENDAPATAN USAHA'];
        for ($m = 1; $m <= 12; $m++) $rowSubPend[] = (float)$subtotalPendBln[$m];
        $rowSubPend[] = (float)$totalHasilPendapatan;
        $rows[] = ['_type' => 'subtotal', 'cells' => $rowSubPend];
        $rows[] = ['_type' => 'blank'];

        $rows[] = ['_type' => 'section', 'cells' => ['II.', 'BEBAN OPERASIONAL']];
        foreach ($listPengeluaranBulanan as $p) {
            $rowX = [$p['kode'], $p['nama']];
            for ($m = 1; $m <= 12; $m++) $rowX[] = (float)$p['bln'][$m];
            $rowX[] = (float)$p['total'];
            $rows[] = $rowX;
        }
        $rowSubBeban = ['', 'TOTAL BEBAN OPERASIONAL'];
        for ($m = 1; $m <= 12; $m++) $rowSubBeban[] = (float)$subtotalBebanBln[$m];
        $rowSubBeban[] = (float)$totalHasilPengeluaran;
        $rows[] = ['_type' => 'subtotal', 'cells' => $rowSubBeban];
        $rows[] = ['_type' => 'blank'];

        $rowSHU = ['', 'SISA HASIL USAHA (SHU) BULANAN'];
        for ($m = 1; $m <= 12; $m++) $rowSHU[] = (float)$shuBulanan[$m];
        $rowSHU[] = (float)$shuTahunBerjalan;
        $rows[] = ['_type' => 'total', 'cells' => $rowSHU];
    } elseif ($tab === 'neraca') {
        $headers = ['Kode', 'Akun Neraca', 'Saldo (Rp)'];
        $opts['orientation'] = 'portrait';
        foreach ($neracaCalculated as $gk => $g) {
            $rows[] = ['_type' => 'subtotal', 'cells' => [$gk, $g['nama_kategori'], (float)$g['subtotal']]];
            foreach ($g['items'] as $it) {
                $rows[] = [$it['kode'], '  ' . $it['nama'] . ($it['is_kontra'] ? ' (Kontra)' : ''), (float)$it['saldo']];
            }
        }
        $rows[] = ['_type' => 'blank'];
        $rows[] = ['_type' => 'total', 'cells' => ['', 'TOTAL AKTIVA', (float)$totalAktivaNeraca]];
        $rows[] = ['_type' => 'total', 'cells' => ['', 'TOTAL PASIVA', (float)$totalPasivaNeraca]];
        $rows[] = ['_type' => 'subtotal', 'cells' => ['', 'STATUS NERACA', $isNeracaBalance ? 'SEIMBANG (BALANCE)' : 'SELISIH: ' . rupiah($selisihNeraca)]];
    } elseif ($tab === 'rekap_shu') {
        $headers = ['No', 'Status', 'Nama Anggota', 'Simp. Pokok', 'Simp. Wajib', 'Simp. Manasuka', 'Simp. Pendidikan', 'Angsuran Pokok', 'Sisa Pinjaman', 'Jasa Pinjaman', 'SHU Pokok', 'SHU Wajib', 'SHU Pinjaman', 'Bunga Manasuka', 'Total Diterima'];
        $opts['centerCols'] = [0, 1];
        $no = 1;
        foreach ($dataRekapShuAnggota as $r) {
            $stSingkat = normalize_pekerjaan($r['pekerjaan'] ?? '');
            $rows[] = [
                $no++,
                $stSingkat,
                $r['nama'],
                (float)$r['sp'],
                (float)$r['sw'],
                (float)$r['sm'],
                (float)$r['s_pend'],
                (float)$r['tot_angsuran_pokok'],
                (float)$r['sisa_pinjaman'],
                (float)$r['jp'],
                (float)round($r['shu_sp']),
                (float)round($r['shu_sw']),
                (float)round($r['shu_jp']),
                (float)round($r['bunga_manasuka']),
                (float)round($r['total_diterima'])
            ];
        }
        $rows[] = ['_type' => 'total', 'cells' => [
            'TOTAL', '', '',
            (float)$totAllSP,
            (float)$totAllSW,
            (float)$totAllSM,
            (float)$totAllSPend,
            (float)$totAllAngsuranPokok,
            (float)$totAllSisaPinjaman,
            (float)$totAllJP,
            (float)round($totAllSHUSP),
            (float)round($totAllSHUSW),
            (float)round($totAllSHUJP),
            (float)round($totAllBungaManasuka),
            (float)round($totAllSHUAnggota)
        ]];
    } elseif ($tab === 'pembagian_shu') {
        $headers = ['Kode', 'Rekening Aktiva / Pasiva / Pos SHU', 'Saldo Awal', 'Penambahan', 'Pengurangan', 'Saldo Akhir'];
        $opts['orientation'] = 'landscape';
        $opts['centerCols'] = [0];
        $rows[] = ['_type' => 'section', 'label' => 'LAPORAN PERUBAHAN EKUITAS (AKTIVA) - TAHUN BUKU ' . $tahunBuku];
        foreach (['A1', 'A2'] as $gk) {
            if (empty($ekuitasGroups[$gk])) continue;
            $rows[] = ['_type' => 'subtotal', 'cells' => ['', strtoupper($ekuitasGroups[$gk]['nama_kategori']), (float)round($ekuitasGroups[$gk]['subtotal']['awal']), (float)round($ekuitasGroups[$gk]['subtotal']['tambah']), (float)round($ekuitasGroups[$gk]['subtotal']['kurang']), (float)round($ekuitasGroups[$gk]['subtotal']['akhir'])]];
            foreach ($ekuitasGroups[$gk]['items'] as $ek) {
                $rows[] = [$ek['kode'], '  ' . $ek['nama'] . ($ek['is_kontra'] ? ' (Kontra)' : ''), (float)round($ek['awal']), (float)round($ek['tambah']), (float)round($ek['kurang']), (float)round($ek['akhir'])];
            }
        }
        $rows[] = ['_type' => 'total', 'cells' => ['', 'TOTAL AKTIVA', (float)round($totEkAktiva['awal']), (float)round($totEkAktiva['tambah']), (float)round($totEkAktiva['kurang']), (float)round($totEkAktiva['akhir'])]];
        $rows[] = ['_type' => 'blank'];
        $rows[] = ['_type' => 'section', 'label' => 'LAPORAN PERUBAHAN EKUITAS (PASIVA) - TAHUN BUKU ' . $tahunBuku];
        foreach (['B1', 'B2', 'B3', 'B4'] as $gk) {
            if (empty($ekuitasGroups[$gk])) continue;
            $rows[] = ['_type' => 'subtotal', 'cells' => ['', strtoupper($ekuitasGroups[$gk]['nama_kategori']), (float)round($ekuitasGroups[$gk]['subtotal']['awal']), (float)round($ekuitasGroups[$gk]['subtotal']['tambah']), (float)round($ekuitasGroups[$gk]['subtotal']['kurang']), (float)round($ekuitasGroups[$gk]['subtotal']['akhir'])]];
            foreach ($ekuitasGroups[$gk]['items'] as $ek) {
                $rows[] = [$ek['kode'], '  ' . $ek['nama'], (float)round($ek['awal']), (float)round($ek['tambah']), (float)round($ek['kurang']), (float)round($ek['akhir'])];
            }
        }
        $rows[] = ['_type' => 'total', 'cells' => ['', 'TOTAL PASIVA', (float)round($totEkPasiva['awal']), (float)round($totEkPasiva['tambah']), (float)round($totEkPasiva['kurang']), (float)round($totEkPasiva['akhir'])]];
        $rows[] = ['_type' => 'blank'];
        $rows[] = ['_type' => 'section', 'label' => 'ALOKASI POS PEMBAGIAN SHU RESMI (SESUAI AD/ART)'];
        $no = 1;
        foreach ($shuPembagianCalculated as $pos) {
            $rows[] = [$no++, $pos['nama'], '', number_format($pos['persen'], 2, ',', '.') . '%', '', (float)round($pos['nominal'])];
        }
        $rows[] = ['_type' => 'total', 'cells' => ['', 'TOTAL PEMBAGIAN SHU', '', number_format($totalPersenShu, 2, ',', '.') . '%', '', (float)round($totalAlokasiShuRp)]];
    }

    xlsx_send_download('Laporan_' . ucfirst($tab) . '_' . date('Ymd_His') . '.xlsx', $metaLines, $headers, $rows, $opts);
}

$pageSelf = 'laporan.php';
$csvUrl = "laporan.php?tab=" . urlencode($tab) . "&tahun=" . (int)$tahunBuku . "&tgl_mulai=" . urlencode($tglMulai) . "&tgl_selesai=" . urlencode($tglSelesai) . "&export=xlsx";

$activePage = 'laporan';
$activeTab = $tab;
$autoHideSidebar = in_array($tab, ['simpanan_wajib', 'simpanan_manasuka'], true);
include __DIR__ . '/header.php';
?>

<!-- Print-Only Header Resmi Koperasi (Tanpa Kolom Tanda Tangan) -->
<?php $isPortraitPrint = in_array($tab, ['neraca', 'pembagian_shu'], true); ?>
<style>
@media print {
  @page { size: A4 <?= $isPortraitPrint ? 'portrait' : 'landscape' ?>; margin: <?= $isPortraitPrint ? '10mm' : '7mm' ?>; }
  <?php if (in_array($tab, ['simpanan_wajib', 'simpanan_manasuka', 'laporan_hasil_usaha', 'rekap_shu'], true)): ?>
  .table, .table th, .table td { font-size: 6.5pt !important; padding: 2px 3px !important; }
  <?php endif; ?>
}
</style>
<?php $kopInfo = get_koperasi_info(); ?>
<div class="print-header">
  <h2 style="font-size: 1.4rem; font-weight: 800; margin-bottom: 2px;"><?= strtoupper(htmlspecialchars($kopInfo['nama'])) ?></h2>
  <p style="font-size: 0.88rem; margin-bottom: 4px;"><?= htmlspecialchars($kopInfo['alamat']) ?><?= !empty($kopInfo['telp']) ? ' &bull; Telp: ' . htmlspecialchars($kopInfo['telp']) : '' ?></p>
  <div style="border-bottom: 2px solid #0f172a; margin: 12px 0;"></div>
  <p style="font-size: 1.05rem; font-weight: 800; text-transform: uppercase; margin: 4px 0;">
    <?= strtoupper($pageTitle) ?>
  </p>
  <p style="font-size: 0.85rem; color: #334155;">
    Periode Pembukuan: <strong><?= tgl_dmy($tglMulai) ?></strong> s/d <strong><?= tgl_dmy($tglSelesai) ?></strong> &bull; Tahun Buku <strong><?= $tahunBuku ?></strong> &bull; Dicetak: <?= tgl_indo(date('Y-m-d'), true) ?>
  </p>
</div>

<style>
.simpanan-row-clickable {
  cursor: pointer;
  transition: background-color 0.15s ease;
}
.simpanan-row-clickable:hover {
  background-color: #f1f5f9 !important;
}
.simpanan-row-clickable:hover td {
  background-color: #f1f5f9 !important;
}
.lr-row-clickable {
  cursor: pointer;
  transition: background-color 0.15s ease;
}
.lr-row-clickable:hover {
  background-color: #f1f5f9 !important;
}
.lr-row-clickable:hover td {
  background-color: #f1f5f9 !important;
}
/* Compact Header Overrides untuk Tabel Matriks Laporan (menggunakan shared excel-filter.js) */
.table-compact-grid th.th-excel-filter {
  border-right: 1px solid #cbd5e1;
  padding: 5px 5px !important;
  font-size: 0.72rem;
  line-height: 1.2;
  vertical-align: middle;
}
.table-compact-grid .th-excel-wrap {
  gap: 3px;
}
.table-compact-grid .th-excel-label {
  display: inline-block;
  line-height: 1.2;
}
.table-compact-grid .excel-th-btn {
  width: 16px;
  height: 16px;
  border-radius: 3px;
}
.table-compact-grid td {
  padding: 5px 5px !important;
  font-size: 0.74rem;
  white-space: nowrap;
}

/* Laporan Simpanan Wajib & Manasuka: Full Screen Fit 100% tanpa scroll samping + Split Freeze Nama */
.simpanan-rekap-table {
  width: 100%;
  border-collapse: separate;
  border-spacing: 0;
}
@media (min-width: 1280px) {
  .simpanan-rekap-table {
    min-width: 0 !important;
    width: 100% !important;
  }
  .simpanan-rekap-table th.th-excel-filter {
    padding: 4px 2px !important;
    font-size: 0.69rem !important;
    letter-spacing: 0;
  }
  .simpanan-rekap-table th.th-excel-filter .th-excel-wrap {
    gap: 2px;
  }
  .simpanan-rekap-table th.th-excel-filter .excel-th-btn {
    width: 13px !important;
    height: 13px !important;
  }
  .simpanan-rekap-table th.th-excel-filter .excel-th-btn svg {
    width: 8px !important;
    height: 8px !important;
  }
  .simpanan-rekap-table td {
    padding: 4px 2px !important;
    font-size: 0.76rem !important;
  }
  .simpanan-rekap-table td.table-amount,
  .simpanan-rekap-table tfoot td {
    font-size: 0.75rem !important;
    padding: 4px 2px !important;
  }
  .simpanan-rekap-table td.col-freeze-nama {
    max-width: 165px;
    overflow: hidden;
    text-overflow: ellipsis;
  }
  .simpanan-rekap-table .badge {
    font-size: 0.65rem !important;
    padding: 1px 4px !important;
  }
}
@media (min-width: 1600px) {
  .simpanan-rekap-table th.th-excel-filter {
    padding: 5px 3px !important;
    font-size: 0.74rem !important;
  }
  .simpanan-rekap-table td {
    padding: 5px 3px !important;
    font-size: 0.84rem !important;
  }
  .simpanan-rekap-table td.table-amount,
  .simpanan-rekap-table tfoot td {
    font-size: 0.83rem !important;
    padding: 5px 3px !important;
  }
  .simpanan-rekap-table td.col-freeze-nama {
    max-width: 210px;
  }
  .simpanan-rekap-table .badge {
    font-size: 0.7rem !important;
    padding: 2px 5px !important;
  }
}
@media (max-width: 1279px) {
  .simpanan-rekap-table {
    min-width: 1080px !important;
  }
  .simpanan-rekap-table thead th.col-freeze-nama,
  #tableRekapShu thead th.col-freeze-nama {
    position: sticky !important;
    left: 0 !important;
    z-index: 40 !important;
    background-color: #f8fafc !important;
    box-shadow: 3px 0 6px -2px rgba(15, 23, 42, 0.14), inset 0 -1px 0 var(--border-color) !important;
  }
  .simpanan-rekap-table tbody td.col-freeze-nama,
  #tableRekapShu tbody td.col-freeze-nama {
    position: sticky !important;
    left: 0 !important;
    z-index: 6 !important;
    background-color: #ffffff !important;
    box-shadow: 3px 0 6px -2px rgba(15, 23, 42, 0.14);
    max-width: 155px;
    overflow: hidden;
    text-overflow: ellipsis;
  }
  .simpanan-rekap-table tbody tr:hover td.col-freeze-nama,
  #tableRekapShu tbody tr:hover td.col-freeze-nama {
    background-color: #f1f5f9 !important;
  }
}

/* Laporan Hasil Usaha: Sticky Kode & Uraian Solid tanpa Tabrakan saat Scroll Samping */
.lhu-table {
  border-collapse: separate;
  border-spacing: 0;
  min-width: 1280px;
  font-size: 0.8rem;
}
.lhu-table .lhu-col-kode {
  position: sticky !important;
  left: 0 !important;
  width: 62px;
  min-width: 62px;
  max-width: 62px;
  box-sizing: border-box;
  background-color: #ffffff;
  z-index: 6;
}
.lhu-table .lhu-col-nama {
  position: sticky !important;
  left: 62px !important;
  width: 225px;
  min-width: 210px;
  max-width: 240px;
  box-sizing: border-box;
  background-color: #ffffff;
  z-index: 6;
  box-shadow: 3px 0 6px -2px rgba(15, 23, 42, 0.14);
}
.lhu-table thead th.lhu-col-kode,
.lhu-table thead th.lhu-col-nama {
  z-index: 45 !important;
  background-color: #f8fafc !important;
}
.lhu-table tbody tr.lhu-sec td {
  background-color: #f1f5f9 !important;
}
.lhu-table tbody tr.lhu-sub-in td {
  background-color: #ecfdf5 !important;
}
.lhu-table tbody tr.lhu-sub-out td {
  background-color: #fef2f2 !important;
}
.lhu-table tfoot tr.lhu-total td {
  position: sticky !important;
  bottom: 0 !important;
  z-index: 25 !important;
  background-color: #eff6ff !important;
  border-top: 2px solid #93c5fd !important;
  box-shadow: 0 -2px 6px rgba(15, 23, 42, 0.08) !important;
}
.lhu-table tfoot tr.lhu-total td.lhu-col-kode {
  left: 0 !important;
  z-index: 38 !important;
}
.lhu-table tfoot tr.lhu-total td.lhu-col-nama {
  left: 62px !important;
  z-index: 38 !important;
  box-shadow: 3px 0 6px -2px rgba(15, 23, 42, 0.14), 0 -2px 6px rgba(15, 23, 42, 0.08) !important;
}
.lhu-table tfoot tr.lhu-total td.lhu-total-grand {
  background-color: #dbeafe !important;
}
.lhu-table tbody tr.lr-row-clickable:hover td {
  background-color: #f1f5f9 !important;
}

@media print {
  .excel-th-btn, .excel-filter-popover {
    display: none !important;
  }
}
</style>

<!-- ========================================================================= -->
<!-- TAB 1: LAPORAN SIMPANAN WAJIB                                             -->
<!-- ========================================================================= -->
<?php if ($tab === 'simpanan_wajib'): ?>
  <div class="stats-row-4">
    <div class="stat-card">
      <div>
        <div class="stat-title">Saldo Awal Simpanan Wajib</div>
        <div class="stat-value text-blue"><?= rupiah($totWajibAwal) ?></div>
        <div class="stat-hint">Sebelum <?= tgl_dmy($tglMulai) ?></div>
      </div>
    </div>
    <div class="stat-card">
      <div>
        <div class="stat-title">Setoran Periode Ini</div>
        <div class="stat-value text-green">+ <?= rupiah($totWajibSetor) ?></div>
        <div class="stat-hint">Penerimaan simpanan wajib</div>
      </div>
    </div>
    <div class="stat-card">
      <div>
        <div class="stat-title">Penarikan Periode Ini</div>
        <div class="stat-value text-red">- <?= rupiah($totWajibTarik) ?></div>
        <div class="stat-hint">Penarikan anggota keluar</div>
      </div>
    </div>
    <div class="stat-card">
      <div>
        <div class="stat-title">Saldo Akhir Simpanan Wajib</div>
        <div class="stat-value text-blue" style="font-weight: 800;"><?= rupiah($totWajibAkhir) ?></div>
        <div class="stat-hint">Posisi per <?= tgl_dmy($tglSelesai) ?></div>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-header no-print" style="flex-wrap: wrap; gap: 10px; padding: 12px 16px;">
      <div>
        <h3 style="margin: 0; font-weight: 800;">Daftar Rekap Simpanan Wajib per Anggota</h3>
        <p style="margin: 2px 0 0 0; font-size: 0.8rem; color: var(--text-muted);">
          Total <strong><?= count($dataSimpananWajib) ?></strong> anggota koperasi terdaftar
        </p>
      </div>
      <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
        <input type="text" id="swQuickSearch" class="form-control" style="width: 200px; padding: 6px 10px; font-size: 0.82rem;" placeholder="Cari nama, status...">
        <?= $tahunSwitcherHtml ?>
        <a href="<?= $csvUrl ?>" class="btn btn-secondary btn-sm" style="border: 1px solid #cbd5e1; background: #ffffff; padding: 6px 11px; font-size: 0.8rem; display: inline-flex; align-items: center; gap: 5px; white-space: nowrap;">
          <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
          Excel
        </a>
        <button type="button" class="btn btn-secondary btn-sm" onclick="window.print()" style="border: 1px solid #cbd5e1; background: #ffffff; padding: 6px 11px; font-size: 0.8rem; display: inline-flex; align-items: center; gap: 5px; white-space: nowrap;">
          <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
          Cetak
        </button>
      </div>
    </div>

    <div class="table-freeze-container" style="overflow-x: auto; max-width: 100%;">
      <table class="table table-compact-grid simpanan-rekap-table" id="tableSimpananWajib">
        <thead>
          <tr style="background: #f8fafc; border-bottom: 2px solid #cbd5e1;">
            <th class="th-excel-filter" data-excel-col="c0" data-excel-label="No" style="width: 34px; text-align: center;">
              <div class="th-excel-wrap center"><span class="th-excel-label">No</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
            <th class="th-excel-filter" data-excel-col="c1" data-excel-label="Status" style="width: 48px; text-align: center;">
              <div class="th-excel-wrap center"><span class="th-excel-label">Status</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
            <th class="th-excel-filter col-freeze-nama" data-excel-col="c2" data-excel-label="Nama Anggota" style="min-width: 135px;">
              <div class="th-excel-wrap"><span class="th-excel-label">Nama<br>Anggota</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
            <th class="th-excel-filter" data-excel-col="c3" data-excel-label="Saldo Awal" style="text-align: right;">
              <div class="th-excel-wrap right"><span class="th-excel-label">Saldo<br>Awal</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
            <?php for ($m = 1; $m <= 12; $m++): ?>
              <th class="th-excel-filter" data-excel-col="c<?= 3 + $m ?>" data-excel-label="<?= $monthNames[$m] ?>" style="text-align: right;">
                <div class="th-excel-wrap right"><span class="th-excel-label"><?= $monthNames[$m] ?></span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
              </th>
            <?php endfor; ?>
            <th class="th-excel-filter" data-excel-col="c16" data-excel-label="Setoran Periode" style="text-align: right;">
              <div class="th-excel-wrap right"><span class="th-excel-label">Setoran<br>Periode</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
            <th class="th-excel-filter" data-excel-col="c17" data-excel-label="Saldo Akhir" style="text-align: right; background: #eff6ff;">
              <div class="th-excel-wrap right"><span class="th-excel-label">Saldo<br>Akhir</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($dataSimpananWajib)): ?>
            <tr><td colspan="18" style="text-align:center; padding: 36px; color: var(--text-subtle);">Belum ada data simpanan wajib anggota.</td></tr>
          <?php else: ?>
            <?php $no = 1; foreach ($dataSimpananWajib as $sw):
              $stBadgeSw = normalize_pekerjaan($sw['pekerjaan'] ?? '');
              $stClsSw = badge_pekerjaan_class($stBadgeSw);
              $rowNo = $no++;
            ?>
              <tr class="simpanan-row-clickable" data-excel-row
                  data-c0="<?= $rowNo ?>"
                  data-c1="<?= $stBadgeSw ?>"
                  data-c2="<?= htmlspecialchars($sw['nama']) ?>"
                  data-c3="<?= round((float)$sw['saldo_awal']) ?>"
                  <?php for ($m = 1; $m <= 12; $m++): ?>data-c<?= 3 + $m ?>="<?= round((float)$sw['bln'][$m]) ?>" <?php endfor; ?>
                  data-c16="<?= round((float)$sw['setor_periode']) ?>"
                  data-c17="<?= round((float)$sw['saldo_akhir']) ?>"
                  onclick="openDetailSimpanan('wajib_<?= $sw['id'] ?>')" style="cursor: pointer;" title="Klik untuk melihat detail pembayaran simpanan wajib <?= htmlspecialchars($sw['nama']) ?> tahun <?= $tahunBuku ?>">
                <td style="text-align: center;"><?= $rowNo ?></td>
                <td style="text-align: center;">
                  <span class="badge <?= $stClsSw ?>" style="font-size: 0.66rem; padding: 2px 5px; font-weight: 700;"><?= $stBadgeSw ?></span>
                </td>
                <td class="col-freeze-nama" style="font-weight: 600; color: var(--text-main);" title="<?= htmlspecialchars($sw['nama']) ?>"><?= htmlspecialchars($sw['nama']) ?></td>
                <td class="table-amount"><?= nominal($sw['saldo_awal']) ?></td>
                <?php for ($m = 1; $m <= 12; $m++): $mv = (float)$sw['bln'][$m]; ?>
                  <td class="table-amount <?= $mv > 0 ? 'text-green' : ($mv < 0 ? 'text-red' : '') ?>"><?= $mv != 0 ? number_format($mv, 0, ',', '.') : '0' ?></td>
                <?php endfor; ?>
                <td class="table-amount <?= $sw['setor_periode'] > 0 ? 'text-green' : '' ?>" style="font-weight: 600;">
                  <?= $sw['setor_periode'] > 0 ? nominal($sw['setor_periode']) : '0' ?>
                </td>
                <td class="table-amount text-blue" style="font-weight: 800; background: #f8fafc;">
                  <?= nominal($sw['saldo_akhir']) ?>
                </td>
              </tr>
            <?php endforeach; ?>
            <tr id="swFilterEmptyRow" style="display: none;">
              <td colspan="18" style="text-align:center; padding: 28px; color: var(--text-subtle);">Tidak ada data yang cocok dengan filter / pencarian.</td>
            </tr>
          <?php endif; ?>
        </tbody>
        <tfoot>
          <tr style="background: #f1f5f9; font-weight: 800; border-top: 2px solid #cbd5e1;">
            <td colspan="3" style="padding: 8px 6px; text-transform: uppercase;">TOTAL SIMPANAN WAJIB</td>
            <td class="table-amount"><?= nominal($totWajibAwal) ?></td>
            <?php for ($m = 1; $m <= 12; $m++): ?>
              <td class="table-amount"><?= $totWajibBln[$m] != 0 ? number_format($totWajibBln[$m], 0, ',', '.') : '0' ?></td>
            <?php endfor; ?>
            <td class="table-amount text-green"><?= nominal($totWajibSetor) ?></td>
            <td class="table-amount text-blue" style="background: #dbeafe;"><?= nominal($totWajibAkhir) ?></td>
          </tr>
        </tfoot>
      </table>
    </div>
  </div>

<!-- ========================================================================= -->
<!-- TAB 2: LAPORAN SIMPANAN MANASUKA (SUKARELA)                              -->
<!-- ========================================================================= -->
<?php elseif ($tab === 'simpanan_manasuka'): ?>
  <div class="stats-row-4">
    <div class="stat-card">
      <div>
        <div class="stat-title">Saldo Awal Manasuka</div>
        <div class="stat-value text-blue"><?= rupiah($totManasukaAwal) ?></div>
        <div class="stat-hint">Sebelum <?= tgl_dmy($tglMulai) ?></div>
      </div>
    </div>
    <div class="stat-card">
      <div>
        <div class="stat-title">Setoran Periode Ini</div>
        <div class="stat-value text-green">+ <?= rupiah($totManasukaSetor) ?></div>
        <div class="stat-hint">Tabungan manasuka masuk</div>
      </div>
    </div>
    <div class="stat-card">
      <div>
        <div class="stat-title">Penarikan Periode Ini</div>
        <div class="stat-value text-red">- <?= rupiah($totManasukaTarik) ?></div>
        <div class="stat-hint">Pengambilan manasuka</div>
      </div>
    </div>
    <div class="stat-card">
      <div>
        <div class="stat-title">Saldo Akhir Manasuka</div>
        <div class="stat-value text-blue" style="font-weight: 800;"><?= rupiah($totManasukaAkhir) ?></div>
        <div class="stat-hint">Kewajiban lancar koperasi</div>
      </div>
    </div>
  </div>

  <div class="card">
    <div class="card-header no-print" style="flex-wrap: wrap; gap: 10px; padding: 12px 16px;">
      <div>
        <h3 style="margin: 0; font-weight: 800;">Daftar Rekap Simpanan Manasuka per Anggota</h3>
        <p style="margin: 2px 0 0 0; font-size: 0.8rem; color: var(--text-muted);">
          Total <strong><?= count($dataSimpananManasuka) ?></strong> anggota terdaftar
        </p>
      </div>
      <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
        <input type="text" id="smQuickSearch" class="form-control" style="width: 200px; padding: 6px 10px; font-size: 0.82rem;" placeholder="Cari nama, status...">
        <?= $tahunSwitcherHtml ?>
        <a href="<?= $csvUrl ?>" class="btn btn-secondary btn-sm" style="border: 1px solid #cbd5e1; background: #ffffff; padding: 6px 11px; font-size: 0.8rem; display: inline-flex; align-items: center; gap: 5px; white-space: nowrap;">
          <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
          Excel
        </a>
        <button type="button" class="btn btn-secondary btn-sm" onclick="window.print()" style="border: 1px solid #cbd5e1; background: #ffffff; padding: 6px 11px; font-size: 0.8rem; display: inline-flex; align-items: center; gap: 5px; white-space: nowrap;">
          <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
          Cetak
        </button>
      </div>
    </div>

    <div class="table-freeze-container" style="overflow-x: auto; max-width: 100%;">
      <table class="table table-compact-grid simpanan-rekap-table" id="tableSimpananManasuka">
        <thead>
          <tr style="background: #f8fafc; border-bottom: 2px solid #cbd5e1;">
            <th class="th-excel-filter" data-excel-col="c0" data-excel-label="No" style="width: 34px; text-align: center;">
              <div class="th-excel-wrap center"><span class="th-excel-label">No</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
            <th class="th-excel-filter" data-excel-col="c1" data-excel-label="Status" style="width: 48px; text-align: center;">
              <div class="th-excel-wrap center"><span class="th-excel-label">Status</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
            <th class="th-excel-filter col-freeze-nama" data-excel-col="c2" data-excel-label="Nama Anggota" style="min-width: 135px;">
              <div class="th-excel-wrap"><span class="th-excel-label">Nama<br>Anggota</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
            <th class="th-excel-filter" data-excel-col="c3" data-excel-label="Saldo Awal" style="text-align: right;">
              <div class="th-excel-wrap right"><span class="th-excel-label">Saldo<br>Awal</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
            <?php for ($m = 1; $m <= 12; $m++): ?>
              <th class="th-excel-filter" data-excel-col="c<?= 3 + $m ?>" data-excel-label="<?= $monthNames[$m] ?>" style="text-align: right;">
                <div class="th-excel-wrap right"><span class="th-excel-label"><?= $monthNames[$m] ?></span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
              </th>
            <?php endfor; ?>
            <th class="th-excel-filter" data-excel-col="c16" data-excel-label="Setoran Periode" style="text-align: right;">
              <div class="th-excel-wrap right"><span class="th-excel-label">Setoran<br>Periode</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
            <th class="th-excel-filter" data-excel-col="c17" data-excel-label="Saldo Akhir" style="text-align: right; background: #eff6ff;">
              <div class="th-excel-wrap right"><span class="th-excel-label">Saldo<br>Akhir</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($dataSimpananManasuka)): ?>
            <tr><td colspan="18" style="text-align:center; padding: 36px; color: var(--text-subtle);">Belum ada data simpanan manasuka anggota.</td></tr>
          <?php else: ?>
            <?php $no = 1; foreach ($dataSimpananManasuka as $sm):
              $stBadgeSm = normalize_pekerjaan($sm['pekerjaan'] ?? '');
              $stClsSm = badge_pekerjaan_class($stBadgeSm);
              $rowNoSm = $no++;
            ?>
              <tr class="simpanan-row-clickable" data-excel-row
                  data-c0="<?= $rowNoSm ?>"
                  data-c1="<?= $stBadgeSm ?>"
                  data-c2="<?= htmlspecialchars($sm['nama']) ?>"
                  data-c3="<?= round((float)$sm['saldo_awal']) ?>"
                  <?php for ($m = 1; $m <= 12; $m++): ?>data-c<?= 3 + $m ?>="<?= round((float)$sm['bln'][$m]) ?>" <?php endfor; ?>
                  data-c16="<?= round((float)$sm['setor_periode']) ?>"
                  data-c17="<?= round((float)$sm['saldo_akhir']) ?>"
                  onclick="openDetailSimpanan('manasuka_<?= $sm['id'] ?>')" style="cursor: pointer;" title="Klik untuk melihat detail pembayaran simpanan manasuka <?= htmlspecialchars($sm['nama']) ?> tahun <?= $tahunBuku ?>">
                <td style="text-align: center;"><?= $rowNoSm ?></td>
                <td style="text-align: center;">
                  <span class="badge <?= $stClsSm ?>" style="font-size: 0.66rem; padding: 2px 5px; font-weight: 700;"><?= $stBadgeSm ?></span>
                </td>
                <td class="col-freeze-nama" style="font-weight: 600; color: var(--text-main);" title="<?= htmlspecialchars($sm['nama']) ?>"><?= htmlspecialchars($sm['nama']) ?></td>
                <td class="table-amount"><?= nominal($sm['saldo_awal']) ?></td>
                <?php for ($m = 1; $m <= 12; $m++): $mv = (float)$sm['bln'][$m]; ?>
                  <td class="table-amount <?= $mv > 0 ? 'text-green' : ($mv < 0 ? 'text-red' : '') ?>"><?= $mv != 0 ? number_format($mv, 0, ',', '.') : '0' ?></td>
                <?php endfor; ?>
                <td class="table-amount <?= $sm['setor_periode'] > 0 ? 'text-green' : '' ?>" style="font-weight: 600;">
                  <?= $sm['setor_periode'] > 0 ? nominal($sm['setor_periode']) : '0' ?>
                </td>
                <td class="table-amount text-blue" style="font-weight: 800; background: #f8fafc;">
                  <?= nominal($sm['saldo_akhir']) ?>
                </td>
              </tr>
            <?php endforeach; ?>
            <tr id="smFilterEmptyRow" style="display: none;">
              <td colspan="18" style="text-align:center; padding: 28px; color: var(--text-subtle);">Tidak ada data yang cocok dengan filter / pencarian.</td>
            </tr>
          <?php endif; ?>
        </tbody>
        <tfoot>
          <tr style="background: #f1f5f9; font-weight: 800; border-top: 2px solid #cbd5e1;">
            <td colspan="3" style="padding: 8px 6px; text-transform: uppercase;">TOTAL SIMPANAN MANASUKA</td>
            <td class="table-amount"><?= nominal($totManasukaAwal) ?></td>
            <?php for ($m = 1; $m <= 12; $m++): ?>
              <td class="table-amount"><?= $totManasukaBln[$m] != 0 ? number_format($totManasukaBln[$m], 0, ',', '.') : '0' ?></td>
            <?php endfor; ?>
            <td class="table-amount text-green"><?= nominal($totManasukaSetor) ?></td>
            <td class="table-amount text-blue" style="background: #dbeafe;"><?= nominal($totManasukaAkhir) ?></td>
          </tr>
        </tfoot>
      </table>
    </div>
  </div>

<!-- ========================================================================= -->
<!-- TAB 3: LAPORAN HASIL USAHA (LABA / RUGI) - PER BULAN JANUARI - DESEMBER  -->
<!-- ========================================================================= -->
<?php elseif ($tab === 'laporan_hasil_usaha'): ?>
  <div class="stats-row-3">
    <div class="stat-card">
      <div>
        <div class="stat-title">Total Pendapatan Usaha (Tahun <?= $tahunBuku ?>)</div>
        <div class="stat-value text-green"><?= rupiah($totalHasilPendapatan) ?></div>
        <div class="stat-hint">Bunga SP + Penjualan + Jasa + Bank</div>
      </div>
      <div class="stat-icon green">
        <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
      </div>
    </div>
    <div class="stat-card">
      <div>
        <div class="stat-title">Total Beban Usaha (Tahun <?= $tahunBuku ?>)</div>
        <div class="stat-value text-red"><?= rupiah($totalHasilPengeluaran) ?></div>
        <div class="stat-hint">Beban operasional & belanja organisasi</div>
      </div>
      <div class="stat-icon red">
        <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M20 12H4"/></svg>
      </div>
    </div>
    <div class="stat-card">
      <div>
        <div class="stat-title">Sisa Hasil Usaha (SHU) Tahun <?= $tahunBuku ?></div>
        <div class="stat-value <?= $shuTahunBerjalan >= 0 ? 'text-green' : 'text-red' ?>" style="font-weight: 800; font-size: 1.6rem;">
          <?= rupiah($shuTahunBerjalan) ?>
        </div>
        <div class="stat-hint">Marjin Surplus: <strong><?= number_format($marginShu, 1, ',', '.') ?>%</strong></div>
      </div>
      <div class="stat-icon blue">
        <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
      </div>
    </div>
  </div>

  <div class="card" style="margin-bottom: 24px;">
    <div class="card-header" style="flex-wrap: wrap; gap: 10px; justify-content: space-between; align-items: center;">
      <div>
        <h3 style="margin: 0; font-weight: 800;">Laporan Perhitungan Hasil Usaha Bulanan (Tahun <?= $tahunBuku ?>)</h3>
        <p style="margin: 2px 0 0 0; font-size: 0.85rem; color: var(--text-muted);">
          Rincian pendapatan dan beban per bulan (Januari s/d Desember) dari input transaksi riil.
        </p>
      </div>
      <div class="no-print" style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
        <label style="display: inline-flex; align-items: center; gap: 8px; cursor: pointer; font-size: 0.84rem; font-weight: 600; color: var(--secondary); background: #f8fafc; border: 1px solid #cbd5e1; border-radius: 6px; padding: 6px 12px; user-select: none;">
          <input type="checkbox" id="chkHideEmptyLhu" onchange="toggleEmptyLhuRows(this.checked)" style="width: 15px; height: 15px; accent-color: var(--primary); cursor: pointer;">
          Sembunyikan Rekening Kosong
        </label>
        <?= $tahunSwitcherHtml ?>
        <a href="<?= $csvUrl ?>" class="btn btn-secondary btn-sm" style="border: 1px solid #cbd5e1; background: #ffffff; padding: 6px 12px; font-size: 0.82rem; display: inline-flex; align-items: center; gap: 5px; white-space: nowrap;">
          <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
          Excel
        </a>
        <button type="button" class="btn btn-secondary btn-sm" onclick="window.print()" style="border: 1px solid #cbd5e1; background: #ffffff; padding: 6px 12px; font-size: 0.82rem; display: inline-flex; align-items: center; gap: 5px; white-space: nowrap;">
          <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
          Cetak
        </button>
      </div>
    </div>

    <div class="table-freeze-container" style="overflow-x: auto; max-width: 100%;">
      <table class="table lhu-table">
        <thead>
          <tr style="background: #f8fafc; border-bottom: 2px solid #cbd5e1;">
            <th class="lhu-col-kode">Kode</th>
            <th class="lhu-col-nama">Uraian Rekening</th>
            <?php foreach ($monthNames as $mNum => $mLabel): ?>
              <th style="text-align: right; width: 85px; padding: 10px 8px;"><?= $mLabel ?></th>
            <?php endforeach; ?>
            <th style="text-align: right; width: 130px; background: #f1f5f9; font-weight: 800; padding: 10px 12px;">Total</th>
          </tr>
        </thead>
        <tbody>
          
          <!-- I. PENDAPATAN USAHA -->
          <tr class="lhu-sec" style="background: #f1f5f9; font-weight: 800;">
            <td class="lhu-col-kode">I</td>
            <td class="lhu-col-nama" style="color: var(--secondary);">I. PENDAPATAN USAHA</td>
            <td colspan="13"></td>
          </tr>
          <?php foreach ($listPendapatanBulanan as $p): ?>
            <tr class="lr-row-clickable <?= ((float)$p['total'] == 0) ? 'lr-row-empty' : '' ?>" onclick="openDetailLabaRugi('<?= $p['kode'] ?>')" style="cursor: pointer;" title="Klik untuk melihat rincian transaksi pendapatan <?= htmlspecialchars($p['nama']) ?> tahun <?= $tahunBuku ?>">
              <td class="lhu-col-kode">
                <span class="badge badge-success" style="font-size: 0.72rem;"><?= htmlspecialchars($p['kode']) ?></span>
              </td>
              <td class="lhu-col-nama" style="font-weight: 600; color: var(--text-main);">
                <?= htmlspecialchars($p['nama']) ?>
              </td>
              <?php for ($m = 1; $m <= 12; $m++): 
                $val = $p['bln'][$m];
              ?>
                <td class="table-amount <?= $val > 0 ? 'text-green' : ($val < 0 ? 'text-red' : '') ?>" style="padding: 8px 6px;">
                  <?= $val != 0 ? number_format($val, 0, ',', '.') : '0' ?>
                </td>
              <?php endfor; ?>
              <td class="table-amount text-green" style="font-weight: 800; background: #f8fafc; padding: 8px 12px;">
                <?= $p['total'] != 0 ? nominal($p['total']) : '0' ?>
              </td>
            </tr>
          <?php endforeach; ?>
          <tr class="lhu-sub-in" style="background: #ecfdf5; font-weight: 800; border-top: 1px solid #a7f3d0; border-bottom: 2px solid #a7f3d0;">
            <td class="lhu-col-kode"></td>
            <td class="lhu-col-nama" style="color: #065f46;">
              SUBTOTAL PENDAPATAN (A)
            </td>
            <?php for ($m = 1; $m <= 12; $m++): ?>
              <td class="table-amount text-green" style="font-weight: 700; padding: 10px 6px;">
                <?= $subtotalPendBln[$m] != 0 ? number_format($subtotalPendBln[$m], 0, ',', '.') : '0' ?>
              </td>
            <?php endfor; ?>
            <td class="table-amount text-green" style="font-size: 0.95rem; font-weight: 900; background: #d1fae5; padding: 10px 12px;">
              <?= nominal($totalHasilPendapatan) ?>
            </td>
          </tr>

          <!-- II. BEBAN OPERASIONAL -->
          <tr class="lhu-sec" style="background: #f1f5f9; font-weight: 800;">
            <td class="lhu-col-kode">II</td>
            <td class="lhu-col-nama" style="color: var(--secondary); padding-top: 14px;">II. BEBAN OPERASIONAL & USAHA</td>
            <td colspan="13"></td>
          </tr>
          <?php foreach ($listPengeluaranBulanan as $p): ?>
            <tr class="lr-row-clickable <?= ((float)$p['total'] == 0) ? 'lr-row-empty' : '' ?>" onclick="openDetailLabaRugi('<?= $p['kode'] ?>')" style="cursor: pointer;" title="Klik untuk melihat rincian transaksi beban <?= htmlspecialchars($p['nama']) ?> tahun <?= $tahunBuku ?>">
              <td class="lhu-col-kode">
                <span class="badge badge-danger" style="font-size: 0.72rem;"><?= htmlspecialchars($p['kode']) ?></span>
              </td>
              <td class="lhu-col-nama" style="font-weight: 500; color: var(--text-main);">
                <?= htmlspecialchars($p['nama']) ?>
              </td>
              <?php for ($m = 1; $m <= 12; $m++): 
                $val = $p['bln'][$m];
              ?>
                <td class="table-amount <?= $val > 0 ? 'text-red' : '' ?>" style="padding: 8px 6px;">
                  <?= $val != 0 ? number_format($val, 0, ',', '.') : '0' ?>
                </td>
              <?php endfor; ?>
              <td class="table-amount text-red" style="font-weight: 700; background: #f8fafc; padding: 8px 12px;">
                <?= $p['total'] != 0 ? nominal($p['total']) : '0' ?>
              </td>
            </tr>
          <?php endforeach; ?>
          <tr class="lhu-sub-out" style="background: #fef2f2; font-weight: 800; border-top: 1px solid #fecaca; border-bottom: 2px solid #fecaca;">
            <td class="lhu-col-kode"></td>
            <td class="lhu-col-nama" style="color: #991b1b;">
              SUBTOTAL BEBAN OPERASIONAL (B)
            </td>
            <?php for ($m = 1; $m <= 12; $m++): ?>
              <td class="table-amount text-red" style="font-weight: 700; padding: 10px 6px;">
                <?= $subtotalBebanBln[$m] != 0 ? number_format($subtotalBebanBln[$m], 0, ',', '.') : '0' ?>
              </td>
            <?php endfor; ?>
            <td class="table-amount text-red" style="font-size: 0.95rem; font-weight: 900; background: #fee2e2; padding: 10px 12px;">
              <?= nominal($totalHasilPengeluaran) ?>
            </td>
          </tr>

          <!-- III. SISA HASIL USAHA (SHU) - Freeze di Bawah Tabel -->
        </tbody>
        <tfoot>
          <tr class="lhu-total" style="background: #eff6ff; font-weight: 900; font-size: 0.88rem;">
            <td class="lhu-col-kode"></td>
            <td class="lhu-col-nama" style="color: #1e40af; padding: 12px 10px;">
              SISA HASIL USAHA (SHU) (A - B)
            </td>
            <?php for ($m = 1; $m <= 12; $m++): 
              $s = $shuBulanan[$m];
            ?>
              <td class="table-amount <?= $s >= 0 ? 'text-green' : 'text-red' ?>" style="font-weight: 800; padding: 12px 6px;">
                <?= $s != 0 ? number_format($s, 0, ',', '.') : '0' ?>
              </td>
            <?php endfor; ?>
            <td class="table-amount lhu-total-grand <?= $shuTahunBerjalan >= 0 ? 'text-green' : 'text-red' ?>" style="font-size: 1.02rem; font-weight: 900; padding: 12px 12px;">
              <?= nominal($shuTahunBerjalan) ?>
            </td>
          </tr>
        </tfoot>
      </table>
    </div>
  </div>

<!-- ========================================================================= -->
<!-- TAB 4: NERACA                                                             -->
<!-- ========================================================================= -->
<?php elseif ($tab === 'neraca'): ?>
  <style>
  .neraca-compact-wrap .table {
    width: 100%;
    table-layout: fixed;
  }
  .neraca-compact-wrap .table th,
  .neraca-compact-wrap .table td {
    padding: 5px 7px !important;
    font-size: 0.89rem !important;
    line-height: 1.28;
    vertical-align: middle;
  }
  .neraca-compact-wrap .table th {
    font-size: 0.78rem !important;
  }
  .neraca-compact-wrap .table td.table-amount {
    font-size: 0.91rem !important;
  }
  .neraca-compact-wrap .card-header {
    padding: 9px 14px !important;
  }
  .neraca-compact-wrap .card-header h3 {
    font-size: 0.96rem !important;
  }
  .neraca-compact-wrap .badge {
    font-size: 0.76rem !important;
    padding: 2px 6px !important;
  }
  .neraca-compact-wrap tfoot td {
    padding: 8px 9px !important;
    font-size: 0.96rem !important;
  }
  .neraca-compact-wrap tfoot td.table-amount {
    font-size: 1.04rem !important;
  }
  </style>
  <!-- Status Keseimbangan Neraca -->
  <div style="margin-bottom: 10px;">
    <?php if ($isNeracaBalance): ?>
      <div style="background: #ecfdf5; border: 1px solid #a7f3d0; border-radius: 8px; padding: 8px 14px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px;">
        <div style="display: flex; align-items: center; gap: 10px; color: #065f46; flex-wrap: wrap;">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
          <strong style="font-size: 0.86rem;">Status Neraca: SEIMBANG (BALANCE)</strong>
          <span style="font-size: 0.82rem; color: #047857;">Total Aktiva = Total Pasiva (<strong><?= rupiah($totalAktivaNeraca) ?></strong>)</span>
        </div>
        <div class="no-print" style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
          <?= $tahunSwitcherHtml ?>
          <a href="<?= $csvUrl ?>" class="btn btn-secondary btn-sm" style="border: 1px solid #cbd5e1; background: #ffffff; padding: 5px 10px; font-size: 0.78rem; display: inline-flex; align-items: center; gap: 5px; white-space: nowrap;">
            <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
            Excel
          </a>
          <button type="button" class="btn btn-secondary btn-sm" onclick="window.print()" style="border: 1px solid #cbd5e1; background: #ffffff; padding: 5px 10px; font-size: 0.78rem; display: inline-flex; align-items: center; gap: 5px; white-space: nowrap;">
            <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
            Cetak
          </button>
        </div>
      </div>
    <?php else: ?>
      <div style="background: #fffbeb; border: 1px solid #fde68a; border-radius: 8px; padding: 8px 14px; display: flex; align-items: center; justify-content: space-between; flex-wrap: wrap; gap: 8px;">
        <div style="display: flex; align-items: center; gap: 10px; color: #92400e; flex-wrap: wrap;">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>
          <strong style="font-size: 0.86rem;">Perhatian: Terdapat Selisih Neraca</strong>
          <span style="font-size: 0.82rem; color: #b45309; font-weight: 700;">Selisih: <?= rupiah($selisihNeraca) ?></span>
        </div>
        <div class="no-print" style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
          <?= $tahunSwitcherHtml ?>
          <a href="<?= $csvUrl ?>" class="btn btn-secondary btn-sm" style="border: 1px solid #cbd5e1; background: #ffffff; padding: 5px 10px; font-size: 0.78rem; display: inline-flex; align-items: center; gap: 5px; white-space: nowrap;">
            <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
            Excel
          </a>
          <button type="button" class="btn btn-secondary btn-sm" onclick="window.print()" style="border: 1px solid #cbd5e1; background: #ffffff; padding: 5px 10px; font-size: 0.78rem; display: inline-flex; align-items: center; gap: 5px; white-space: nowrap;">
            <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
            Cetak
          </button>
        </div>
      </div>
    <?php endif; ?>
  </div>

  <div class="row neraca-compact-wrap neraca-grid-2">
    
    <!-- SISI KIRI: AKTIVA / ASET -->
    <div class="card">
      <div class="card-header" style="background: #f8fafc;">
        <h3 style="margin: 0; font-weight: 800; color: var(--secondary);">AKTIVA (ASET KOPERASI)</h3>
        <span class="badge badge-info" style="font-size: 0.85rem; font-weight: 700;"><?= rupiah($totalAktivaNeraca) ?></span>
      </div>

      <div class="table-responsive">
        <table class="table">
          <thead>
            <tr>
              <th style="width: 58px;">Kode</th>
              <th>Nama Rekening</th>
              <th style="text-align: right; width: 128px;">Saldo</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach (['A1', 'A2'] as $k): 
              if (!isset($neracaCalculated[$k])) continue;
              $g = $neracaCalculated[$k];
            ?>
              <tr style="background: #f1f5f9; font-weight: 800;">
                <td colspan="2" style="color: var(--secondary);"><?= htmlspecialchars($g['nama_kategori']) ?></td>
                <td class="table-amount" style="font-weight: 800; color: var(--secondary);"><?= nominal($g['subtotal']) ?></td>
              </tr>
              <?php foreach ($g['items'] as $it): ?>
                <tr>
                  <td><span class="badge badge-neutral"><?= htmlspecialchars($it['kode']) ?></span></td>
                  <td>
                    <?= htmlspecialchars($it['nama']) ?>
                    <?php if ($it['is_kontra']): ?>
                      <span class="badge badge-danger" style="font-size: 0.65rem; margin-left: 4px;">Akun Kontra (-)</span>
                    <?php endif; ?>
                  </td>
                  <td class="table-amount <?= $it['is_kontra'] ? 'text-red' : '' ?>" style="font-weight: 600;">
                    <?= $it['is_kontra'] ? '(' . nominal(abs($it['saldo'])) . ')' : nominal($it['saldo']) ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endforeach; ?>
          </tbody>
          <tfoot>
            <tr style="background: #eff6ff; font-weight: 900; border-top: 2px solid #93c5fd;">
              <td colspan="2" style="padding: 14px 18px; color: #1e40af; font-size: 1rem;">TOTAL AKTIVA / ASET</td>
              <td class="table-amount text-blue" style="font-size: 1.15rem;"><?= nominal($totalAktivaNeraca) ?></td>
            </tr>
          </tfoot>
        </table>
      </div>
    </div>

    <!-- SISI KANAN: PASIVA (KEWAJIBAN, DANA, EKUITAS, SHU) -->
    <div class="card">
      <div class="card-header" style="background: #f8fafc;">
        <h3 style="margin: 0; font-weight: 800; color: var(--secondary);">PASIVA (KEWAJIBAN & EKUITAS)</h3>
        <span class="badge badge-info" style="font-size: 0.85rem; font-weight: 700;"><?= rupiah($totalPasivaNeraca) ?></span>
      </div>

      <div class="table-responsive">
        <table class="table">
          <thead>
            <tr>
              <th style="width: 58px;">Kode</th>
              <th>Nama Rekening</th>
              <th style="text-align: right; width: 128px;">Saldo</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach (['B1', 'B2', 'B3', 'B4'] as $k): 
              if (!isset($neracaCalculated[$k])) continue;
              $g = $neracaCalculated[$k];
            ?>
              <tr style="background: #f1f5f9; font-weight: 800;">
                <td colspan="2" style="color: var(--secondary);"><?= htmlspecialchars($g['nama_kategori']) ?></td>
                <td class="table-amount" style="font-weight: 800; color: var(--secondary);"><?= nominal($g['subtotal']) ?></td>
              </tr>
              <?php foreach ($g['items'] as $it): ?>
                <tr>
                  <td><span class="badge badge-neutral"><?= htmlspecialchars($it['kode']) ?></span></td>
                  <td>
                    <?= htmlspecialchars($it['nama']) ?>
                    <?php if ($it['kode'] === 'B.4.2'): ?>
                      <small style="color: var(--text-muted); display: block;">(Laporan Hasil Usaha + Mutasi Kas Berjalan)</small>
                    <?php endif; ?>
                  </td>
                  <td class="table-amount" style="font-weight: 600;">
                    <?= nominal($it['saldo']) ?>
                  </td>
                </tr>
              <?php endforeach; ?>
            <?php endforeach; ?>
          </tbody>
          <tfoot>
            <tr style="background: #eff6ff; font-weight: 900; border-top: 2px solid #93c5fd;">
              <td colspan="2" style="padding: 14px 18px; color: #1e40af; font-size: 1rem;">TOTAL PASIVA</td>
              <td class="table-amount text-blue" style="font-size: 1.15rem;"><?= nominal($totalPasivaNeraca) ?></td>
            </tr>
          </tfoot>
        </table>
      </div>
    </div>

  </div>

<!-- ========================================================================= -->
<!-- TAB 5: REKAP SHU - RINCIAN SHU HAK ANGGOTA (POKOK, WAJIB, PINJAMAN, BUNGA) -->
<!-- ========================================================================= -->
<?php elseif ($tab === 'rekap_shu'): ?>
  
  <!-- Stat Cards: Dasar Pembagian SHU & Bunga Manasuka (1 Baris Full & Split) -->
  <div class="stats-row-5">
    <div class="stat-card">
      <div>
        <div class="stat-title">SHU Bersih Tahun <?= $tahunBuku ?></div>
        <div class="stat-value text-green"><?= rupiah($dasarShuBagi) ?></div>
        <div class="stat-hint">Surplus Laporan Hasil Usaha</div>
      </div>
    </div>
    <div class="stat-card">
      <div>
        <div class="stat-title">Jasa Modal Simpanan (25%)</div>
        <div class="stat-value text-blue"><?= rupiah($alokasiJasaModalRp) ?></div>
        <div class="stat-hint">Alokasi SHU Pokok & Wajib</div>
      </div>
    </div>
    <div class="stat-card">
      <div>
        <div class="stat-title">Jasa Usaha Anggota (25%)</div>
        <div class="stat-value text-blue"><?= rupiah($alokasiJasaUsahaRp) ?></div>
        <div class="stat-hint">Alokasi SHU Bunga Pinjaman SP</div>
      </div>
    </div>
    <div class="stat-card">
      <div>
        <div class="stat-title">Bunga Simpanan Manasuka</div>
        <div class="stat-value text-green"><?= rupiah($totAllBungaManasuka) ?></div>
        <div class="stat-hint">3%/tahun (dihitung harian)</div>
      </div>
    </div>
    <div class="stat-card">
      <div>
        <div class="stat-title">Total Hak Seluruh Anggota</div>
        <div class="stat-value text-green" style="font-weight: 800;"><?= rupiah($totAllSHUAnggota) ?></div>
        <div class="stat-hint">SHU Jasa + Bunga Manasuka</div>
      </div>
    </div>
  </div>

  <!-- Petunjuk Rumus Perhitungan Resmi -->
  <div class="card no-print" style="margin-bottom: 20px; background: #f0fdf4; border: 1px solid #bbf7d0;">
    <div class="card-body" style="padding: 14px 20px; font-size: 0.82rem; color: #166534; line-height: 1.6;">
      <strong style="font-size: 0.88rem; display: block; margin-bottom: 4px;">📐 Ketentuan & Rumus Perhitungan SHU Hak Anggota:</strong>
      <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(280px, 1fr)); gap: 10px;">
        <div>&bull; <strong>SHU Simpanan Pokok:</strong> (Simp. Pokok Anggota / Total Pokok+Wajib Seluruh) &times; Jasa Modal Simpanan</div>
        <div>&bull; <strong>SHU Simpanan Wajib:</strong> (Simp. Wajib Anggota / Total Pokok+Wajib Seluruh) &times; Jasa Modal Simpanan</div>
        <div>&bull; <strong>SHU Bunga Pinjaman:</strong> (Bunga Pinjaman Anggota / Total Bunga Pinjaman Seluruh) &times; Jasa Usaha Simpan Pinjam</div>
        <div>&bull; <strong>Bunga Manasuka:</strong> 3% per tahun dihitung berdasarkan lama saldo mengendap secara harian</div>
      </div>
    </div>
  </div>

  <!-- Main Table: Rekapitulasi SHU Per Anggota -->
  <div class="card">
    <div class="card-header no-print" style="flex-wrap: wrap; gap: 12px;">
      <div>
        <h3 style="margin: 0; font-weight: 800;">Rekapitulasi Hak Sisa Hasil Usaha (SHU) per Anggota</h3>
        <p style="margin: 2px 0 0 0; font-size: 0.85rem; color: var(--text-muted);">
          Daftar alokasi SHU Simpanan Pokok, SHU Simpanan Wajib, SHU Bunga Pinjaman, dan Bunga Simpanan Manasuka.
        </p>
      </div>
      <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
        <span class="badge badge-info" style="font-size: 0.76rem; padding: 6px 10px; font-weight: 600;">
          💡 Klik judul kolom untuk mengurutkan (A-Z / 1-9)
        </span>
        <input type="text" id="rekapShuQuickSearch" class="form-control" style="width: 200px; padding: 7px 12px; font-size: 0.85rem;" placeholder="Cari nama, status...">
        <?= $tahunSwitcherHtml ?>
        <a href="<?= $csvUrl ?>" class="btn btn-secondary btn-sm" style="border: 1px solid #cbd5e1; background: #ffffff; padding: 7px 12px; font-size: 0.82rem; display: inline-flex; align-items: center; gap: 5px; white-space: nowrap;">
          <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
          Excel
        </a>
        <button type="button" class="btn btn-secondary btn-sm" onclick="window.print()" style="border: 1px solid #cbd5e1; background: #ffffff; padding: 7px 12px; font-size: 0.82rem; display: inline-flex; align-items: center; gap: 5px; white-space: nowrap;">
          <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
          Cetak
        </button>
      </div>
    </div>

    <style>
    /* Styling Header Spreadsheet Interaktif */
    #tableRekapShu th.th-sortable {
      cursor: pointer;
      user-select: none;
      position: relative;
      transition: background-color 0.15s ease, color 0.15s ease;
      border-right: 1px solid #cbd5e1;
      padding: 6px 6px !important;
      line-height: 1.2;
      font-size: 0.72rem;
      vertical-align: middle;
    }
    #tableRekapShu td {
      padding: 6px 6px !important;
      font-size: 0.76rem;
      white-space: nowrap;
    }
    #tableRekapShu .th-content {
      display: flex;
      align-items: center;
      gap: 3px;
      width: 100%;
    }
    #tableRekapShu .th-label {
      display: inline-block;
      line-height: 1.2;
    }
    #tableRekapShu .sort-icon {
      display: inline-flex;
      align-items: center;
      justify-content: center;
      width: 14px;
      height: 14px;
      font-size: 0.65rem;
      color: #94a3b8;
      border-radius: 3px;
      background: rgba(0,0,0,0.04);
      transition: all 0.15s ease;
      flex-shrink: 0;
    }
    .table th.th-sortable:hover {
      background-color: #e2e8f0 !important;
    }
    .th-sortable:hover .sort-icon {
      color: var(--secondary);
      background: rgba(0,0,0,0.08);
    }
    .th-sortable.sorted-asc {
      background-color: #e0f2fe !important;
      color: #0369a1 !important;
    }
    .th-sortable.sorted-asc .sort-icon {
      color: #0284c7;
      background: #bae6fd;
      font-weight: 900;
    }
    .th-sortable.sorted-desc {
      background-color: #e0f2fe !important;
      color: #0369a1 !important;
    }
    .th-sortable.sorted-desc .sort-icon {
      color: #0284c7;
      background: #bae6fd;
      font-weight: 900;
    }
    @media print {
      @page {
        size: landscape;
        margin: 8mm;
      }
      #tableRekapShu {
        min-width: 0 !important;
        width: 100% !important;
        font-size: 6.5pt !important;
      }
      #tableRekapShu th.th-sortable,
      #tableRekapShu td {
        padding: 3px 3px !important;
        font-size: 6.5pt !important;
        white-space: nowrap;
      }
      #tableRekapShu td.col-nama-rekap {
        white-space: normal !important;
      }
      #tableRekapShu .sort-icon {
        display: none !important;
      }
      .table-freeze-container {
        overflow: visible !important;
        max-height: none !important;
      }
    }
    </style>

    <div class="table-freeze-container" style="overflow-x: auto; max-width: 100%;">
      <table class="table table-compact-grid" id="tableRekapShu" style="min-width: 1120px; font-size: 0.76rem;">
        <thead>
          <tr style="background: #f8fafc; border-bottom: 2px solid #cbd5e1;">
            <th class="th-excel-filter" data-excel-col="c0" data-excel-label="No" style="width: 42px; text-align: center;">
              <div class="th-excel-wrap center"><span class="th-excel-label">No</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
            <th class="th-excel-filter" data-excel-col="c1" data-excel-label="Status" style="width: 68px; text-align: center;">
              <div class="th-excel-wrap center"><span class="th-excel-label">Status</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
            <th class="th-excel-filter col-freeze-nama" data-excel-col="c2" data-excel-label="Nama Anggota" style="min-width: 140px;">
              <div class="th-excel-wrap"><span class="th-excel-label">Nama<br>Anggota</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
            <th class="th-excel-filter" data-excel-col="c3" data-excel-label="Simp. Pokok" style="text-align: right;">
              <div class="th-excel-wrap right"><span class="th-excel-label">Simp.<br>Pokok</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
            <th class="th-excel-filter" data-excel-col="c4" data-excel-label="Simp. Wajib" style="text-align: right;">
              <div class="th-excel-wrap right"><span class="th-excel-label">Simp.<br>Wajib</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
            <th class="th-excel-filter" data-excel-col="c5" data-excel-label="Simp. Manasuka" style="text-align: right;">
              <div class="th-excel-wrap right"><span class="th-excel-label">Simp.<br>Manasuka</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
            <th class="th-excel-filter" data-excel-col="c6" data-excel-label="Simp. Pendidikan" style="text-align: right;">
              <div class="th-excel-wrap right"><span class="th-excel-label">Simp.<br>Pendidikan</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
            <th class="th-excel-filter" data-excel-col="c7" data-excel-label="Angsuran Pokok" style="text-align: right;">
              <div class="th-excel-wrap right"><span class="th-excel-label">Angsuran<br>Pokok</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
            <th class="th-excel-filter" data-excel-col="c8" data-excel-label="Sisa Pinjaman" style="text-align: right;">
              <div class="th-excel-wrap right"><span class="th-excel-label">Sisa<br>Pinjaman</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
            <th class="th-excel-filter" data-excel-col="c9" data-excel-label="Bunga Pinjaman" style="text-align: right;">
              <div class="th-excel-wrap right"><span class="th-excel-label">Bunga<br>Pinjaman</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
            <th class="th-excel-filter" data-excel-col="c10" data-excel-label="SHU Pokok" style="text-align: right; color: #1e40af; background: #eff6ff;">
              <div class="th-excel-wrap right"><span class="th-excel-label">SHU<br>Pokok</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
            <th class="th-excel-filter" data-excel-col="c11" data-excel-label="SHU Wajib" style="text-align: right; color: #1e40af; background: #eff6ff;">
              <div class="th-excel-wrap right"><span class="th-excel-label">SHU<br>Wajib</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
            <th class="th-excel-filter" data-excel-col="c12" data-excel-label="SHU Pinjaman" style="text-align: right; color: #1e40af; background: #eff6ff;">
              <div class="th-excel-wrap right"><span class="th-excel-label">SHU<br>Pinjaman</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
            <th class="th-excel-filter" data-excel-col="c13" data-excel-label="Bunga Manasuka" style="text-align: right; color: #047857; background: #ecfdf5;">
              <div class="th-excel-wrap right"><span class="th-excel-label">Bunga<br>Manasuka</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
            <th class="th-excel-filter" data-excel-col="c14" data-excel-label="Total Diterima" style="text-align: right; color: #15803d; font-weight: 800; background: #dcfce7;">
              <div class="th-excel-wrap right"><span class="th-excel-label">Total<br>Diterima</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
            </th>
          </tr>
        </thead>
        <tbody>
          <?php if (empty($dataRekapShuAnggota)): ?>
            <tr><td colspan="15" style="text-align:center; padding: 36px; color: var(--text-subtle);">Belum ada data transaksi anggota.</td></tr>
          <?php else: ?>
            <?php $no = 1; foreach ($dataRekapShuAnggota as $r):
              $stBadge = normalize_pekerjaan($r['pekerjaan'] ?? '');
              $stCls = badge_pekerjaan_class($stBadge);
              $rowNoShu = $no++;
            ?>
              <tr data-excel-row
                  data-c0="<?= $rowNoShu ?>"
                  data-c1="<?= $stBadge ?>"
                  data-c2="<?= htmlspecialchars($r['nama']) ?>"
                  data-c3="<?= round((float)$r['sp']) ?>"
                  data-c4="<?= round((float)$r['sw']) ?>"
                  data-c5="<?= round((float)$r['sm']) ?>"
                  data-c6="<?= round((float)$r['s_pend']) ?>"
                  data-c7="<?= round((float)$r['tot_angsuran_pokok']) ?>"
                  data-c8="<?= round((float)$r['sisa_pinjaman']) ?>"
                  data-c9="<?= round((float)$r['jp']) ?>"
                  data-c10="<?= round((float)$r['shu_sp']) ?>"
                  data-c11="<?= round((float)$r['shu_sw']) ?>"
                  data-c12="<?= round((float)$r['shu_jp']) ?>"
                  data-c13="<?= round((float)$r['bunga_manasuka']) ?>"
                  data-c14="<?= round((float)$r['total_diterima']) ?>">
                <td style="text-align: center;"><?= $rowNoShu ?></td>
                <td style="text-align: center;">
                  <span class="badge <?= $stCls ?>" style="font-size: 0.7rem; padding: 2px 6px; font-weight: 700;"><?= $stBadge ?></span>
                </td>
                <td class="col-nama-rekap col-freeze-nama" style="font-weight: 600; color: var(--text-main);" title="<?= htmlspecialchars($r['nama']) ?>"><?= htmlspecialchars($r['nama']) ?></td>
                <td class="table-amount"><?= nominal($r['sp']) ?></td>
                <td class="table-amount"><?= nominal($r['sw']) ?></td>
                <td class="table-amount"><?= nominal($r['sm']) ?></td>
                <td class="table-amount"><?= nominal($r['s_pend']) ?></td>
                <td class="table-amount"><?= nominal($r['tot_angsuran_pokok']) ?></td>
                <td class="table-amount"<?= $r['sisa_pinjaman'] < 0 ? ' style="color: #dc2626; font-weight: 700;"' : '' ?>><?= nominal($r['sisa_pinjaman']) ?></td>
                <td class="table-amount"><?= nominal($r['jp']) ?></td>
                <td class="table-amount text-blue" style="font-weight: 700; background: #f8fafc;"><?= nominal($r['shu_sp']) ?></td>
                <td class="table-amount text-blue" style="font-weight: 700; background: #f8fafc;"><?= nominal($r['shu_sw']) ?></td>
                <td class="table-amount text-blue" style="font-weight: 700; background: #f8fafc;"><?= nominal($r['shu_jp']) ?></td>
                <td class="table-amount text-green" style="font-weight: 600; background: #f0fdf4;"><?= nominal($r['bunga_manasuka']) ?></td>
                <td class="table-amount text-green" style="font-weight: 900; font-size: 0.85rem; background: #ecfdf5;">
                  <?= nominal($r['total_diterima']) ?>
                </td>
              </tr>
            <?php endforeach; ?>
            <tr id="rekapShuFilterEmptyRow" style="display: none;">
              <td colspan="15" style="text-align:center; padding: 28px; color: var(--text-subtle);">Tidak ada data yang cocok dengan filter / pencarian.</td>
            </tr>
          <?php endif; ?>
        </tbody>
        <tfoot>
          <tr style="background: #f1f5f9; font-weight: 900; border-top: 2px solid #cbd5e1; font-size: 0.76rem;">
            <td colspan="3" style="padding: 8px 6px; text-transform: uppercase;">TOTAL KESELURUHAN</td>
            <td class="table-amount"><?= nominal($totAllSP) ?></td>
            <td class="table-amount"><?= nominal($totAllSW) ?></td>
            <td class="table-amount"><?= nominal($totAllSM) ?></td>
            <td class="table-amount"><?= nominal($totAllSPend) ?></td>
            <td class="table-amount"><?= nominal($totAllAngsuranPokok) ?></td>
            <td class="table-amount"><?= nominal($totAllSisaPinjaman) ?></td>
            <td class="table-amount"><?= nominal($totAllJP) ?></td>
            <td class="table-amount text-blue" style="background: #dbeafe;"><?= nominal($totAllSHUSP) ?></td>
            <td class="table-amount text-blue" style="background: #dbeafe;"><?= nominal($totAllSHUSW) ?></td>
            <td class="table-amount text-blue" style="background: #dbeafe;"><?= nominal($totAllSHUJP) ?></td>
            <td class="table-amount text-green" style="background: #bbf7d0;"><?= nominal($totAllBungaManasuka) ?></td>
            <td class="table-amount text-green" style="font-size: 0.88rem; background: #86efac;"><?= nominal($totAllSHUAnggota) ?></td>
          </tr>
        </tfoot>
      </table>
    </div>
  </div>

<!-- ========================================================================= -->
<!-- TAB 6: PERUBAHAN EKUITAS & ALOKASI POS PEMBAGIAN SHU (SESUAI AD/ART)      -->
<!-- ========================================================================= -->
<?php elseif ($tab === 'pembagian_shu'): ?>
  <style>
  .pembagian-shu-compact .card-header { padding: 10px 14px !important; }
  .pembagian-shu-compact .table th,
  .pembagian-shu-compact .table td { padding: 5px 8px !important; font-size: 0.8rem !important; }
  .ekuitas-grid-table th,
  .ekuitas-grid-table td {
    padding: 5px 5px !important;
    font-size: 0.74rem !important;
    line-height: 1.25 !important;
    vertical-align: middle !important;
  }
  .ekuitas-grid-table th {
    font-size: 0.68rem !important;
    white-space: nowrap !important;
  }
  .ekuitas-grid-table td.table-amount {
    font-size: 0.73rem !important;
    white-space: nowrap !important;
  }
  .ekuitas-grid-table tfoot td {
    padding: 8px 6px !important;
    font-size: 0.76rem !important;
  }
  @media (max-width: 1450px) {
    .ekuitas-grid-table th,
    .ekuitas-grid-table td,
    .ekuitas-grid-table td.table-amount {
      padding: 4px 4px !important;
      font-size: 0.69rem !important;
    }
    .ekuitas-grid-table th { font-size: 0.63rem !important; }
  }
  </style>
  <div class="pembagian-shu-compact">

  <!-- Header Bar Perubahan Ekuitas -->
  <div class="card" style="margin-bottom: 12px;">
    <div class="card-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
      <div>
        <h3 style="margin: 0; font-weight: 800;">Laporan Perubahan Ekuitas (Tahun Buku <?= $tahunBuku ?>)</h3>
        <p style="margin: 2px 0 0 0; font-size: 0.8rem; color: var(--text-muted);">
          Rincian saldo awal, penambahan, pengurangan, dan saldo akhir seluruh rekening Aktiva &amp; Pasiva (sinkron dengan Neraca).
        </p>
      </div>
      <div class="no-print" style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
        <?= $tahunSwitcherHtml ?>
        <a href="<?= $csvUrl ?>" class="btn btn-secondary btn-sm" style="border: 1px solid #cbd5e1; background: #ffffff; padding: 6px 12px; font-size: 0.82rem; display: inline-flex; align-items: center; gap: 5px; white-space: nowrap;">
          <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
          Excel
        </a>
        <button type="button" class="btn btn-secondary btn-sm" onclick="window.print()" style="border: 1px solid #cbd5e1; background: #ffffff; padding: 6px 12px; font-size: 0.82rem; display: inline-flex; align-items: center; gap: 5px; white-space: nowrap;">
          <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
          Cetak
        </button>
      </div>
    </div>
  </div>

  <!-- Grid 2 Kolom seperti Neraca: Kiri AKTIVA, Kanan PASIVA (Split: Atas-Bawah) -->
  <div class="row neraca-grid-2" style="margin-bottom: 16px;">

    <!-- SISI KIRI: AKTIVA / ASET -->
    <div class="card" style="margin-bottom: 0;">
      <div class="card-header" style="background: #f8fafc;">
        <h3 style="margin: 0; font-weight: 800; color: var(--secondary); font-size: 0.92rem;">AKTIVA (ASET KOPERASI)</h3>
        <span class="badge badge-info" style="font-size: 0.8rem; font-weight: 700;"><?= rupiah($totEkAktiva['akhir']) ?></span>
      </div>
      <div class="table-responsive">
        <table class="table ekuitas-grid-table">
          <thead>
            <tr style="background: #f8fafc;">
              <th style="width: 44px; text-align: center;">Kode</th>
              <th>Nama Rekening</th>
              <th style="text-align: right;">Awal</th>
              <th style="text-align: right;">Tambah</th>
              <th style="text-align: right;">Kurang</th>
              <th style="text-align: right;">Akhir</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach (['A1', 'A2'] as $gk): if (empty($ekuitasGroups[$gk])) continue; $grp = $ekuitasGroups[$gk]; ?>
              <tr style="background: #f1f5f9; font-weight: 800;">
                <td colspan="2" style="color: var(--secondary);"><?= htmlspecialchars($grp['nama_kategori']) ?></td>
                <td class="table-amount" style="color: var(--secondary);"><?= nominal($grp['subtotal']['awal']) ?></td>
                <td class="table-amount text-green"><?= nominal($grp['subtotal']['tambah']) ?></td>
                <td class="table-amount text-red"><?= nominal($grp['subtotal']['kurang']) ?></td>
                <td class="table-amount text-blue" style="font-weight: 800;"><?= nominal($grp['subtotal']['akhir']) ?></td>
              </tr>
              <?php foreach ($grp['items'] as $ek): ?>
                <tr>
                  <td style="text-align: center;"><span class="badge badge-neutral" style="font-size: 0.64rem; padding: 1px 4px;"><?= htmlspecialchars($ek['kode']) ?></span></td>
                  <td style="color: var(--text-main);">
                    <?= htmlspecialchars($ek['nama']) ?>
                    <?php if ($ek['is_kontra']): ?>
                      <span class="badge badge-danger" style="font-size: 0.6rem; padding: 1px 4px; margin-left: 2px;">Kontra</span>
                    <?php endif; ?>
                  </td>
                  <td class="table-amount <?= $ek['is_kontra'] ? 'text-red' : '' ?>"><?= $ek['is_kontra'] ? '(' . nominal(abs($ek['awal'])) . ')' : nominal($ek['awal']) ?></td>
                  <td class="table-amount <?= $ek['tambah'] > 0 ? ($ek['is_kontra'] ? 'text-red' : 'text-green') : '' ?>"><?= nominal($ek['tambah']) ?></td>
                  <td class="table-amount <?= $ek['kurang'] > 0 ? ($ek['is_kontra'] ? 'text-green' : 'text-red') : '' ?>"><?= nominal($ek['kurang']) ?></td>
                  <td class="table-amount <?= $ek['is_kontra'] ? 'text-red' : '' ?>" style="font-weight: 700;"><?= $ek['is_kontra'] ? '(' . nominal(abs($ek['akhir'])) . ')' : nominal($ek['akhir']) ?></td>
                </tr>
              <?php endforeach; ?>
            <?php endforeach; ?>
          </tbody>
          <tfoot>
            <tr style="background: #eff6ff; font-weight: 900; border-top: 2px solid #93c5fd;">
              <td colspan="2" style="color: #1e40af;">TOTAL AKTIVA</td>
              <td class="table-amount" style="color: #1e40af;"><?= nominal($totEkAktiva['awal']) ?></td>
              <td class="table-amount text-green"><?= nominal($totEkAktiva['tambah']) ?></td>
              <td class="table-amount text-red"><?= nominal($totEkAktiva['kurang']) ?></td>
              <td class="table-amount text-blue" style="font-weight: 900;"><?= nominal($totEkAktiva['akhir']) ?></td>
            </tr>
          </tfoot>
        </table>
      </div>
    </div>

    <!-- SISI KANAN: PASIVA (KEWAJIBAN, DANA, EKUITAS, SHU) -->
    <div class="card" style="margin-bottom: 0;">
      <div class="card-header" style="background: #f8fafc;">
        <h3 style="margin: 0; font-weight: 800; color: var(--secondary); font-size: 0.92rem;">PASIVA (KEWAJIBAN &amp; EKUITAS)</h3>
        <span class="badge badge-info" style="font-size: 0.8rem; font-weight: 700;"><?= rupiah($totEkPasiva['akhir']) ?></span>
      </div>
      <div class="table-responsive">
        <table class="table ekuitas-grid-table">
          <thead>
            <tr style="background: #f8fafc;">
              <th style="width: 44px; text-align: center;">Kode</th>
              <th>Nama Rekening</th>
              <th style="text-align: right;">Awal</th>
              <th style="text-align: right;">Tambah</th>
              <th style="text-align: right;">Kurang</th>
              <th style="text-align: right;">Akhir</th>
            </tr>
          </thead>
          <tbody>
            <?php foreach (['B1', 'B2', 'B3', 'B4'] as $gk): if (empty($ekuitasGroups[$gk])) continue; $grp = $ekuitasGroups[$gk]; ?>
              <tr style="background: #f1f5f9; font-weight: 800;">
                <td colspan="2" style="color: var(--secondary);"><?= htmlspecialchars($grp['nama_kategori']) ?></td>
                <td class="table-amount" style="color: var(--secondary);"><?= nominal($grp['subtotal']['awal']) ?></td>
                <td class="table-amount text-green"><?= nominal($grp['subtotal']['tambah']) ?></td>
                <td class="table-amount text-red"><?= nominal($grp['subtotal']['kurang']) ?></td>
                <td class="table-amount text-blue" style="font-weight: 800;"><?= nominal($grp['subtotal']['akhir']) ?></td>
              </tr>
              <?php foreach ($grp['items'] as $ek): ?>
                <tr>
                  <td style="text-align: center;"><span class="badge badge-neutral" style="font-size: 0.64rem; padding: 1px 4px;"><?= htmlspecialchars($ek['kode']) ?></span></td>
                  <td style="color: var(--text-main);"><?= htmlspecialchars($ek['nama']) ?></td>
                  <td class="table-amount"><?= nominal($ek['awal']) ?></td>
                  <td class="table-amount <?= $ek['tambah'] > 0 ? 'text-green' : '' ?>"><?= nominal($ek['tambah']) ?></td>
                  <td class="table-amount <?= $ek['kurang'] > 0 ? 'text-red' : '' ?>"><?= nominal($ek['kurang']) ?></td>
                  <td class="table-amount" style="font-weight: 700;"><?= nominal($ek['akhir']) ?></td>
                </tr>
              <?php endforeach; ?>
            <?php endforeach; ?>
          </tbody>
          <tfoot>
            <tr style="background: #eff6ff; font-weight: 900; border-top: 2px solid #93c5fd;">
              <td colspan="2" style="color: #1e40af;">TOTAL PASIVA</td>
              <td class="table-amount" style="color: #1e40af;"><?= nominal($totEkPasiva['awal']) ?></td>
              <td class="table-amount text-green"><?= nominal($totEkPasiva['tambah']) ?></td>
              <td class="table-amount text-red"><?= nominal($totEkPasiva['kurang']) ?></td>
              <td class="table-amount text-blue" style="font-weight: 900;"><?= nominal($totEkPasiva['akhir']) ?></td>
            </tr>
          </tfoot>
        </table>
      </div>
    </div>

  </div>

  <!-- Tabel 2: Alokasi Pos Pembagian SHU Resmi (AD/ART) -->
  <div class="card" style="margin-bottom: 0;">
    <div class="card-header" style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
      <div>
        <h3 style="margin: 0; font-weight: 800;">Alokasi Pos Pembagian SHU Resmi (Sesuai AD/ART)</h3>
        <p style="margin: 2px 0 0 0; font-size: 0.83rem; color: var(--text-muted);">
          Persentase disinkronkan langsung dari <a href="pengaturan.php?tab=shu" target="_blank" style="color:var(--primary); text-decoration:underline;">Pengaturan Pembagian SHU</a>.
        </p>
      </div>
    </div>

    <div class="table-responsive">
      <table class="table">
        <thead>
          <tr style="background: #f8fafc;">
            <th style="width: 50px;">No</th>
            <th>Pos Pembagian SHU</th>
            <th style="text-align: right; width: 150px;">Persentase (%)</th>
            <th style="text-align: right; width: 220px;">Jumlah Alokasi</th>
          </tr>
        </thead>
        <tbody>
          <?php $no = 1; foreach ($shuPembagianCalculated as $pos): ?>
            <tr>
              <td><?= $no++ ?></td>
              <td style="font-weight: 600; color: var(--text-main);">
                <?= htmlspecialchars($pos['nama']) ?>
              </td>
              <td style="text-align: right; font-weight: 700; color: var(--secondary);">
                <?= number_format($pos['persen'], 2, ',', '.') ?>%
              </td>
              <td class="table-amount text-blue" style="font-weight: 700;">
                <?= nominal($pos['nominal']) ?>
              </td>
            </tr>
          <?php endforeach; ?>
        </tbody>
        <tfoot>
          <tr style="background: #eff6ff; font-weight: 900; border-top: 2px solid #93c5fd; font-size: 0.9rem;">
            <td colspan="2" style="padding: 8px 12px; color: #1e40af;">TOTAL PEMBAGIAN SHU (100%)</td>
            <td style="text-align: right; color: #1e40af; font-size: 0.95rem;"><?= number_format($totalPersenShu, 2, ',', '.') ?>%</td>
            <td class="table-amount text-green" style="font-size: 1rem;"><?= nominal($totalAlokasiShuRp) ?></td>
          </tr>
        </tfoot>
      </table>
    </div>
  </div>
  </div>

<?php endif; ?>

<!-- Modal Detail Riwayat Simpanan Anggota -->
<div class="modal-overlay" id="modalDetailSimpananAnggota">
  <div class="modal-card" style="max-width: 840px; width: 95%;">
    <div class="modal-header" style="border-bottom: 1px solid var(--border-color); padding: 18px 24px;">
      <div style="display: flex; align-items: center; gap: 10px;">
        <div style="width: 38px; height: 38px; border-radius: 8px; background: #ecfdf5; color: var(--primary); display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
          <svg width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
        </div>
        <div>
          <h3 id="det_simp_title" style="margin: 0; font-size: 1.15rem; font-weight: 700; color: var(--secondary);">Detail Pembayaran Simpanan</h3>
          <div style="font-size: 0.82rem; color: var(--text-muted); margin-top: 2px;">
            Anggota: <strong id="det_simp_nama" style="color: var(--secondary);">-</strong> &bull; 
            No. Anggota: <span id="det_simp_no" class="badge badge-info" style="font-weight: 700; font-size: 0.78rem;">-</span> &bull; 
            Pekerjaan: <span id="det_simp_pekerjaan">-</span> &bull;
            Tahun Buku: <strong><?= $tahunBuku ?></strong>
          </div>
        </div>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalDetailSimpananAnggota')">&times;</button>
    </div>

    <div class="modal-body" style="padding: 20px 24px; max-height: calc(85vh - 130px); overflow-y: auto;">
      <!-- 4 Kartu Metrik Ringkasan Saldo -->
      <div class="modal-metrics-grid-4">
        <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: var(--radius-sm); padding: 12px 14px;">
          <div style="font-size: 0.72rem; text-transform: uppercase; font-weight: 600; color: var(--text-muted);">Saldo Awal</div>
          <div id="det_simp_saldo_awal" style="font-size: 1.15rem; font-weight: 800; color: var(--secondary); margin-top: 4px; white-space: nowrap;">Rp 0</div>
          <div style="font-size: 0.72rem; color: var(--text-subtle); margin-top: 2px;">Sebelum <?= tgl_dmy($tglMulai) ?></div>
        </div>
        <div style="background: #ecfdf5; border: 1px solid #bbf7d0; border-radius: var(--radius-sm); padding: 12px 14px;">
          <div style="font-size: 0.72rem; text-transform: uppercase; font-weight: 600; color: #166534;">Setoran Masuk</div>
          <div id="det_simp_setor" style="font-size: 1.15rem; font-weight: 800; color: #15803d; margin-top: 4px; white-space: nowrap;">Rp 0</div>
          <div style="font-size: 0.72rem; color: #166534; margin-top: 2px;">Tahun <?= $tahunBuku ?></div>
        </div>
        <div style="background: #fef2f2; border: 1px solid #fecaca; border-radius: var(--radius-sm); padding: 12px 14px;">
          <div style="font-size: 0.72rem; text-transform: uppercase; font-weight: 600; color: #991b1b;">Penarikan</div>
          <div id="det_simp_tarik" style="font-size: 1.15rem; font-weight: 800; color: #b91c1c; margin-top: 4px; white-space: nowrap;">Rp 0</div>
          <div style="font-size: 0.72rem; color: #991b1b; margin-top: 2px;">Tahun <?= $tahunBuku ?></div>
        </div>
        <div style="background: #eff6ff; border: 1px solid #bfdbfe; border-radius: var(--radius-sm); padding: 12px 14px;">
          <div style="font-size: 0.72rem; text-transform: uppercase; font-weight: 600; color: #1e40af;">Saldo Akhir</div>
          <div id="det_simp_saldo_akhir" style="font-size: 1.15rem; font-weight: 800; color: #1d4ed8; margin-top: 4px; white-space: nowrap;">Rp 0</div>
          <div style="font-size: 0.72rem; color: #1e40af; margin-top: 2px;">Per <?= tgl_dmy($tglSelesai) ?></div>
        </div>
      </div>

      <!-- Riwayat Transaksi -->
      <div>
        <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
          <div style="font-weight: 700; color: var(--secondary); font-size: 0.88rem; display: flex; align-items: center; gap: 6px;">
            <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8v4l3 3m6-3a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
            Rincian Pembayaran / Mutasi Transaksi (Tahun <?= $tahunBuku ?>)
          </div>
          <span id="det_simp_tx_count" class="badge badge-info" style="font-weight: 600; font-size: 0.75rem;">0 Transaksi</span>
        </div>

        <div class="table-freeze-container" style="max-height: 280px; border: 1px solid var(--border-color); border-radius: var(--radius-sm);">
          <table class="table" style="margin-bottom: 0; font-size: 0.83rem; width: 100%;">
            <thead style="position: sticky; top: 0; z-index: 2; background: #f8fafc;">
              <tr>
                <th style="width: 50px; text-align: center;">No</th>
                <th style="width: 120px;">Tanggal</th>
                <th style="width: 110px; text-align: center;">Tipe</th>
                <th style="text-align: right; width: 150px;">Nominal</th>
                <th>Keterangan</th>
                <th style="width: 130px;">Petugas</th>
              </tr>
            </thead>
            <tbody id="det_simp_tx_tbody">
              <!-- Rendered via JS -->
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <div class="modal-footer" style="padding: 14px 24px; border-top: 1px solid var(--border-color); display: flex; justify-content: space-between; align-items: center;">
      <button type="button" class="btn btn-outline" onclick="closeModal('modalDetailSimpananAnggota')">Tutup</button>
      <a id="det_simp_link_kelola" href="simpanan.php" class="btn btn-primary" style="padding: 7px 16px; font-size: 0.85rem; text-decoration: none; display: inline-flex; align-items: center; gap: 6px;">
        <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
        Kelola Simpanan Anggota
      </a>
    </div>
  </div>
</div>

<!-- Modal Detail Rincian Akun Laporan Hasil Usaha -->
<div class="modal-overlay" id="modalDetailLabaRugi">
  <div class="modal-card" style="max-width: 860px; width: 95%;">
    <div class="modal-header" style="border-bottom: 1px solid var(--border-color); padding: 18px 24px;">
      <div style="display: flex; align-items: center; gap: 10px;">
        <div style="width: 38px; height: 38px; border-radius: 8px; background: #eff6ff; color: #1e40af; display: flex; align-items: center; justify-content: center; flex-shrink: 0;">
          <svg width="22" height="22" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
        </div>
        <div>
          <div style="display: flex; align-items: center; gap: 8px;">
            <span id="det_lr_kode" class="badge badge-primary" style="font-weight: 700; font-size: 0.8rem;">-</span>
            <h3 id="det_lr_nama" style="margin: 0; font-size: 1.15rem; font-weight: 700; color: var(--secondary);">-</h3>
          </div>
          <div style="font-size: 0.82rem; color: var(--text-muted); margin-top: 2px;">
            Klasifikasi: <strong id="det_lr_jenis">-</strong> &bull; 
            Tahun Buku: <strong><?= $tahunBuku ?></strong> (Periode: <?= tgl_dmy($tglMulai) ?> s/d <?= tgl_dmy($tglSelesai) ?>)
          </div>
        </div>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalDetailLabaRugi')">&times;</button>
    </div>

    <div class="modal-body" style="padding: 20px 24px; max-height: calc(85vh - 130px); overflow-y: auto;">
      <!-- Kartu Total Realisasi Akun -->
      <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: var(--radius-sm); padding: 14px 18px; margin-bottom: 20px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
        <div>
          <div style="font-size: 0.75rem; text-transform: uppercase; font-weight: 600; color: var(--text-muted);">Total Realisasi Akun Tahun <?= $tahunBuku ?></div>
          <div id="det_lr_total" style="font-size: 1.4rem; font-weight: 800; margin-top: 2px; white-space: nowrap;">Rp 0</div>
        </div>
        <div style="text-align: right;">
          <span id="det_lr_tx_count" class="badge badge-info" style="font-weight: 600; font-size: 0.8rem; padding: 6px 12px;">0 Transaksi Riil</span>
        </div>
      </div>

      <!-- Tabel Transaksi Riil Pembentuk Akun -->
      <div>
        <div style="font-weight: 700; color: var(--secondary); font-size: 0.88rem; margin-bottom: 10px; display: flex; align-items: center; gap: 6px;">
          <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 5H7a2 2 0 00-2 2v12a2 2 0 002 2h10a2 2 0 002-2V7a2 2 0 00-2-2h-2M9 5a2 2 0 002 2h2a2 2 0 002-2M9 5a2 2 0 012-2h2a2 2 0 012 2"/></svg>
          Daftar Rincian Transaksi Pembentuk (Tahun <?= $tahunBuku ?>)
        </div>

        <div class="table-freeze-container" style="max-height: 320px; border: 1px solid var(--border-color); border-radius: var(--radius-sm);">
          <table class="table" style="margin-bottom: 0; font-size: 0.83rem; width: 100%;">
            <thead style="position: sticky; top: 0; z-index: 2; background: #f8fafc;">
              <tr>
                <th style="width: 50px; text-align: center;">No</th>
                <th style="width: 110px;">Tanggal</th>
                <th style="width: 140px;">Sumber / Kas</th>
                <th style="width: 150px;">No. Bukti / Ref</th>
                <th>Keterangan Transaksi</th>
                <th style="text-align: right; width: 150px;">Nominal</th>
              </tr>
            </thead>
            <tbody id="det_lr_tx_tbody">
              <!-- Rendered via JS -->
            </tbody>
          </table>
        </div>
      </div>
    </div>

    <div class="modal-footer" style="padding: 14px 24px; border-top: 1px solid var(--border-color); display: flex; justify-content: flex-end;">
      <button type="button" class="btn btn-outline" onclick="closeModal('modalDetailLabaRugi')">Tutup</button>
    </div>
  </div>
</div>

<script>
// Aktifkan Shared Excel AutoFilter + Sort untuk Simpanan Wajib, Manasuka & Rekap SHU
document.addEventListener('DOMContentLoaded', function() {
  if (typeof window.initExcelTableFilter !== 'function') return;

  const blnNames = ['Jan', 'Feb', 'Mar', 'Apr', 'Mei', 'Jun', 'Jul', 'Ags', 'Sep', 'Okt', 'Nov', 'Des'];
  function buildSimpananCols() {
    const cols = {
      c0: { label: 'No', type: 'number' },
      c1: { label: 'Status', type: 'text' },
      c2: { label: 'Nama Anggota', type: 'text' },
      c3: { label: 'Saldo Awal', type: 'number' }
    };
    blnNames.forEach((b, i) => { cols['c' + (4 + i)] = { label: b, type: 'number' }; });
    cols.c16 = { label: 'Setoran Periode', type: 'number' };
    cols.c17 = { label: 'Saldo Akhir', type: 'number' };
    return cols;
  }

  if (document.getElementById('tableSimpananWajib')) {
    window.initExcelTableFilter({
      tableId: 'tableSimpananWajib',
      rowSelector: 'tr[data-excel-row]',
      emptyRowId: 'swFilterEmptyRow',
      quickSearchId: 'swQuickSearch',
      autoNumberCol: 0,
      columns: buildSimpananCols()
    });
  }

  if (document.getElementById('tableSimpananManasuka')) {
    window.initExcelTableFilter({
      tableId: 'tableSimpananManasuka',
      rowSelector: 'tr[data-excel-row]',
      emptyRowId: 'smFilterEmptyRow',
      quickSearchId: 'smQuickSearch',
      autoNumberCol: 0,
      columns: buildSimpananCols()
    });
  }

  if (document.getElementById('tableRekapShu')) {
    window.initExcelTableFilter({
      tableId: 'tableRekapShu',
      rowSelector: 'tr[data-excel-row]',
      emptyRowId: 'rekapShuFilterEmptyRow',
      quickSearchId: 'rekapShuQuickSearch',
      autoNumberCol: 0,
      columns: {
        c0:  { label: 'No', type: 'number' },
        c1:  { label: 'Status', type: 'text' },
        c2:  { label: 'Nama Anggota', type: 'text' },
        c3:  { label: 'Simp. Pokok', type: 'number' },
        c4:  { label: 'Simp. Wajib', type: 'number' },
        c5:  { label: 'Simp. Manasuka', type: 'number' },
        c6:  { label: 'Simp. Pendidikan', type: 'number' },
        c7:  { label: 'Angsuran Pokok', type: 'number' },
        c8:  { label: 'Sisa Pinjaman', type: 'number' },
        c9:  { label: 'Bunga Pinjaman', type: 'number' },
        c10: { label: 'SHU Pokok', type: 'number' },
        c11: { label: 'SHU Wajib', type: 'number' },
        c12: { label: 'SHU Pinjaman', type: 'number' },
        c13: { label: 'Bunga Manasuka', type: 'number' },
        c14: { label: 'Total Diterima', type: 'number' }
      }
    });
  }
});

function toggleEmptyLhuRows(hide) {
  document.querySelectorAll('.lr-row-empty').forEach(tr => {
    tr.style.display = hide ? 'none' : '';
  });
}

// Cache on-demand untuk Modal Detail Simpanan & Laba Rugi (dimuat via AJAX saat diklik)
const LAPORAN_PERIODE = {
  tglMulai: <?= json_encode($tglMulai) ?>,
  tglSelesai: <?= json_encode($tglSelesai) ?>,
  tahun: <?= (int)$tahunBuku ?>
};
const simpananAnggotaCache = {};
const lrDetailCache = {};

function escLaporanHtml(str) {
  return String(str ?? '').replace(/[&<>"']/g, m => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[m]));
}

function renderDetailSimpanan(d) {
  document.getElementById('det_simp_title').textContent = 'Detail Pembayaran ' + d.jenis_label;
  document.getElementById('det_simp_nama').textContent = d.nama;
  document.getElementById('det_simp_no').textContent = d.no_anggota;
  document.getElementById('det_simp_pekerjaan').textContent = d.pekerjaan;

  document.getElementById('det_simp_saldo_awal').textContent = d.saldo_awal;
  document.getElementById('det_simp_setor').textContent = d.setor;
  document.getElementById('det_simp_tarik').textContent = d.tarik;
  document.getElementById('det_simp_saldo_akhir').textContent = d.saldo_akhir;

  const tbody = document.getElementById('det_simp_tx_tbody');
  const countBadge = document.getElementById('det_simp_tx_count');
  tbody.innerHTML = '';

  if (d.transaksi && d.transaksi.length > 0) {
    countBadge.textContent = d.transaksi.length + ' Transaksi';
    let html = '';
    d.transaksi.forEach((tx, idx) => {
      const isSetor = tx.tipe === 'setor';
      html += `<tr>
        <td style="text-align: center;">${idx + 1}</td>
        <td style="white-space: nowrap;">${escLaporanHtml(tx.tanggal)}</td>
        <td style="text-align: center;">
          <span class="badge ${isSetor ? 'badge-success' : 'badge-danger'}" style="font-size: 0.72rem; text-transform: uppercase;">
            ${escLaporanHtml(tx.tipe)}
          </span>
        </td>
        <td style="text-align: right; font-weight: 700; white-space: nowrap;" class="${isSetor ? 'text-green' : 'text-red'}">
          ${isSetor ? '+' : '-'} ${escLaporanHtml(tx.nominal)}
        </td>
        <td style="color: var(--text-main);">${escLaporanHtml(tx.keterangan)}</td>
        <td style="color: var(--text-muted); font-size: 0.78rem;">${escLaporanHtml(tx.petugas)}</td>
      </tr>`;
    });
    tbody.innerHTML = html;
  } else {
    countBadge.textContent = '0 Transaksi';
    tbody.innerHTML = '<tr><td colspan="6" style="text-align: center; padding: 24px; color: var(--text-subtle);">Belum ada catatan mutasi transaksi pada tahun buku ini.</td></tr>';
  }

  const linkKelola = document.getElementById('det_simp_link_kelola');
  if (linkKelola) {
    linkKelola.href = 'simpanan.php?cari=' + encodeURIComponent(d.no_anggota);
  }
}

function openDetailSimpanan(key) {
  if (simpananAnggotaCache[key]) {
    renderDetailSimpanan(simpananAnggotaCache[key]);
    openModal('modalDetailSimpananAnggota');
    return;
  }
  const parts = String(key).split('_');
  const jenis = parts[0] === 'manasuka' ? 'manasuka' : 'wajib';
  const aggId = parseInt(parts[1] || '0', 10);
  if (!aggId) return;

  document.getElementById('det_simp_title').textContent = 'Detail Pembayaran ' + (jenis === 'manasuka' ? 'Simpanan Manasuka' : 'Simpanan Wajib');
  document.getElementById('det_simp_nama').textContent = 'Memuat...';
  document.getElementById('det_simp_no').textContent = '-';
  document.getElementById('det_simp_pekerjaan').textContent = '-';
  document.getElementById('det_simp_saldo_awal').textContent = '...';
  document.getElementById('det_simp_setor').textContent = '...';
  document.getElementById('det_simp_tarik').textContent = '...';
  document.getElementById('det_simp_saldo_akhir').textContent = '...';
  document.getElementById('det_simp_tx_count').textContent = 'Memuat...';
  document.getElementById('det_simp_tx_tbody').innerHTML = '<tr><td colspan="6" style="text-align: center; padding: 24px; color: var(--text-subtle);">Memuat rincian transaksi...</td></tr>';
  openModal('modalDetailSimpananAnggota');

  const url = 'ajax_detail.php?type=simpanan_anggota&jenis=' + encodeURIComponent(jenis)
    + '&anggota_id=' + aggId
    + '&tgl_mulai=' + encodeURIComponent(LAPORAN_PERIODE.tglMulai)
    + '&tgl_selesai=' + encodeURIComponent(LAPORAN_PERIODE.tglSelesai);

  fetch(url, { credentials: 'same-origin' })
    .then(r => { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
    .then(d => {
      if (d.error) throw new Error(d.error);
      simpananAnggotaCache[key] = d;
      renderDetailSimpanan(d);
    })
    .catch(() => {
      document.getElementById('det_simp_tx_tbody').innerHTML = '<tr><td colspan="6" style="text-align: center; padding: 24px; color: var(--danger);">Gagal memuat rincian transaksi. Silakan coba lagi.</td></tr>';
    });
}

function renderDetailLabaRugi(d) {
  document.getElementById('det_lr_kode').textContent = d.kode;
  document.getElementById('det_lr_nama').textContent = d.nama;
  document.getElementById('det_lr_jenis').textContent = d.jenis;
  document.getElementById('det_lr_total').textContent = d.total;

  const isPendapatan = d.jenis === 'Pendapatan';
  const totalEl = document.getElementById('det_lr_total');
  if (totalEl) {
    totalEl.className = isPendapatan ? 'text-green' : 'text-red';
  }

  const tbody = document.getElementById('det_lr_tx_tbody');
  const countBadge = document.getElementById('det_lr_tx_count');
  tbody.innerHTML = '';

  if (d.transaksi && d.transaksi.length > 0) {
    countBadge.textContent = d.transaksi.length + ' Transaksi Riil';
    let html = '';
    d.transaksi.forEach((tx, idx) => {
      html += `<tr>
        <td style="text-align: center;">${idx + 1}</td>
        <td style="white-space: nowrap;">${escLaporanHtml(tx.tanggal)}</td>
        <td style="white-space: nowrap;"><span class="badge badge-info" style="font-size: 0.72rem;">${escLaporanHtml(tx.sumber)}</span></td>
        <td style="white-space: nowrap; font-weight: 600;">${escLaporanHtml(tx.no_bukti)}</td>
        <td style="color: var(--text-main);">${escLaporanHtml(tx.keterangan)}</td>
        <td style="text-align: right; font-weight: 700; white-space: nowrap;" class="${isPendapatan ? 'text-green' : 'text-red'}">
          ${escLaporanHtml(tx.nominal)}
        </td>
      </tr>`;
    });
    tbody.innerHTML = html;
  } else {
    countBadge.textContent = '0 Transaksi Riil';
    tbody.innerHTML = '<tr><td colspan="6" style="text-align: center; padding: 24px; color: var(--text-subtle);">Belum ada transaksi riil yang tercatat untuk akun ini pada tahun buku ini.</td></tr>';
  }
}

function openDetailLabaRugi(kode) {
  if (lrDetailCache[kode]) {
    renderDetailLabaRugi(lrDetailCache[kode]);
    openModal('modalDetailLabaRugi');
    return;
  }
  document.getElementById('det_lr_kode').textContent = kode;
  document.getElementById('det_lr_nama').textContent = 'Memuat rincian...';
  document.getElementById('det_lr_jenis').textContent = '-';
  document.getElementById('det_lr_total').textContent = '...';
  document.getElementById('det_lr_tx_count').textContent = 'Memuat...';
  document.getElementById('det_lr_tx_tbody').innerHTML = '<tr><td colspan="6" style="text-align: center; padding: 24px; color: var(--text-subtle);">Memuat transaksi riil...</td></tr>';
  openModal('modalDetailLabaRugi');

  const url = 'ajax_detail.php?type=labarugi&kode=' + encodeURIComponent(kode)
    + '&tahun=' + encodeURIComponent(LAPORAN_PERIODE.tahun);

  fetch(url, { credentials: 'same-origin' })
    .then(r => { if (!r.ok) throw new Error('HTTP ' + r.status); return r.json(); })
    .then(d => {
      if (d.error) throw new Error(d.error);
      lrDetailCache[kode] = d;
      renderDetailLabaRugi(d);
    })
    .catch(() => {
      document.getElementById('det_lr_tx_tbody').innerHTML = '<tr><td colspan="6" style="text-align: center; padding: 24px; color: var(--danger);">Gagal memuat rincian transaksi. Silakan coba lagi.</td></tr>';
    });
}
</script>

<?php include __DIR__ . '/footer.php'; ?>
