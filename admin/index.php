<?php
/**
 * Dashboard Admin - Koperasi Gatra Teknika
 * Tampilan Eksekutif: 4 KPI Utama, Tren Simpanan vs Pinjaman, Komposisi Simpanan,
 * Tren Bulanan Pendapatan vs Pengeluaran, Struktur Pendapatan & Pengeluaran, Transaksi Terbaru
 */
$pageTitle = 'Dashboard Ringkasan';
$pageSubtitle = 'Ringkasan operasional dan status keuangan koperasi';
$activePage = 'dashboard';

require_once __DIR__ . '/header.php';

$tahunBuku = get_tahun_buku_aktif();
$startY = sprintf('%04d-01-01', $tahunBuku);
$endY   = sprintf('%04d-12-31', $tahunBuku);
$bulanShort = [1=>'Jan',2=>'Feb',3=>'Mar',4=>'Apr',5=>'Mei',6=>'Jun',7=>'Jul',8=>'Ags',9=>'Sep',10=>'Okt',11=>'Nov',12=>'Des'];

// =========================================================================
// 1. KPI 1: TOTAL ANGGOTA (+ BARU / - KELUAR TAHUN BUKU)
// =========================================================================
$aggStats = $db->prepare("
    SELECT
        SUM(CASE WHEN status = 'aktif' THEN 1 ELSE 0 END) AS aktif,
        SUM(CASE WHEN tanggal_bergabung BETWEEN ? AND ? THEN 1 ELSE 0 END) AS baru,
        SUM(CASE WHEN status != 'aktif' AND tanggal_keluar BETWEEN ? AND ? THEN 1 ELSE 0 END) AS keluar_tgl,
        SUM(CASE WHEN status != 'aktif' THEN 1 ELSE 0 END) AS keluar_all
    FROM anggota
");
$aggStats->execute([$startY, $endY, $startY, $endY]);
$aggRow = $aggStats->fetch(PDO::FETCH_ASSOC);
$totalAnggota  = (int)($aggRow['aktif'] ?? 0);
$anggotaBaru   = (int)($aggRow['baru'] ?? 0);
$anggotaKeluar = (int)($aggRow['keluar_tgl'] ?? 0);
if ($anggotaKeluar === 0 && (int)($aggRow['keluar_all'] ?? 0) > 0) {
    $anggotaKeluar = (int)$aggRow['keluar_all'];
}
$netAnggota = $anggotaBaru - $anggotaKeluar;

// =========================================================================
// 2. KPI 2 & KOMPOSISI SIMPANAN (POKOK, WAJIB, MANASUKA, PENDIDIKAN)
// =========================================================================
$stSimpComp = $db->prepare("
    SELECT jenis_simpanan,
           COALESCE(SUM(CASE WHEN tipe_transaksi = 'setor' THEN nominal ELSE -nominal END), 0) AS net_val
    FROM simpanan
    WHERE tanggal <= ?
    GROUP BY jenis_simpanan
");
$stSimpComp->execute([$endY]);
$simpPokok = 0.0; $simpWajib = 0.0; $simpManasuka = 0.0;
foreach ($stSimpComp->fetchAll(PDO::FETCH_ASSOC) as $sc) {
    $v = (float)$sc['net_val'];
    if ($sc['jenis_simpanan'] === 'pokok') $simpPokok += $v;
    elseif ($sc['jenis_simpanan'] === 'wajib') $simpWajib += $v;
    elseif (in_array($sc['jenis_simpanan'], ['sukarela', 'manasuka'], true)) $simpManasuka += $v;
}
$stSpTot = $db->prepare("SELECT COALESCE(SUM(nominal), 0) FROM simpanan_pendidikan_setoran WHERE tanggal_bayar <= ?");
$stSpTot->execute([$endY]);
$simpPendidikan = (float)$stSpTot->fetchColumn();
$totalSimpanan = $simpPokok + $simpWajib + $simpManasuka + $simpPendidikan;

// =========================================================================
// 3. KPI 3: PINJAMAN AKTIF (PIUTANG SISA POKOK & JUMLAH PEMINJAM AKTIF)
// =========================================================================
$stCairAll = $db->prepare("SELECT COALESCE(SUM(jumlah_pinjaman), 0) FROM pinjaman WHERE COALESCE(tanggal_pencairan, tanggal_pengajuan) <= ? AND status IN ('berjalan','lunas')");
$stCairAll->execute([$endY]);
$totCairAll = (float)$stCairAll->fetchColumn();

$stPokokBayarAll = $db->prepare("SELECT COALESCE(SUM(angsuran_pokok), 0) FROM angsuran WHERE tanggal_bayar <= ?");
$stPokokBayarAll->execute([$endY]);
$totPokokBayarAll = (float)$stPokokBayarAll->fetchColumn();
$sisaPinjamanAktif = max(0.0, $totCairAll - $totPokokBayarAll);

$peminjamAktif = (int)$db->query("SELECT COUNT(DISTINCT anggota_id) FROM pinjaman WHERE status = 'berjalan'")->fetchColumn();

// =========================================================================
// 4. TREN KUMULATIF SIMPANAN VS PINJAMAN (JAN - DES TAHUN BUKU)
// =========================================================================
// Saldo awal sebelum 1 Jan tahunBuku
$stSimpAwal = $db->prepare("SELECT COALESCE(SUM(CASE WHEN tipe_transaksi='setor' THEN nominal ELSE -nominal END), 0) FROM simpanan WHERE tanggal < ?");
$stSimpAwal->execute([$startY]);
$stSpAwal = $db->prepare("SELECT COALESCE(SUM(nominal), 0) FROM simpanan_pendidikan_setoran WHERE tanggal_bayar < ?");
$stSpAwal->execute([$startY]);
$runSimp = (float)$stSimpAwal->fetchColumn() + (float)$stSpAwal->fetchColumn();

$stCairAwal = $db->prepare("SELECT COALESCE(SUM(jumlah_pinjaman), 0) FROM pinjaman WHERE COALESCE(tanggal_pencairan, tanggal_pengajuan) < ? AND status IN ('berjalan','lunas')");
$stCairAwal->execute([$startY]);
$stAngsAwal = $db->prepare("SELECT COALESCE(SUM(angsuran_pokok), 0) FROM angsuran WHERE tanggal_bayar < ?");
$stAngsAwal->execute([$startY]);
$runPinj = (float)$stCairAwal->fetchColumn() - (float)$stAngsAwal->fetchColumn();

$simpDeltaBln = array_fill(1, 12, 0.0);
$stSimpM = $db->prepare("SELECT SUBSTR(CAST(tanggal AS CHAR(10)), 6, 2) AS bln, COALESCE(SUM(CASE WHEN tipe_transaksi='setor' THEN nominal ELSE -nominal END), 0) AS net FROM simpanan WHERE tanggal BETWEEN ? AND ? GROUP BY SUBSTR(CAST(tanggal AS CHAR(10)), 6, 2)");
$stSimpM->execute([$startY, $endY]);
foreach ($stSimpM->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $m = (int)$r['bln']; if ($m >= 1 && $m <= 12) $simpDeltaBln[$m] += (float)$r['net'];
}
$stSpM = $db->prepare("SELECT SUBSTR(CAST(tanggal_bayar AS CHAR(10)), 6, 2) AS bln, COALESCE(SUM(nominal), 0) AS net FROM simpanan_pendidikan_setoran WHERE tanggal_bayar BETWEEN ? AND ? GROUP BY SUBSTR(CAST(tanggal_bayar AS CHAR(10)), 6, 2)");
$stSpM->execute([$startY, $endY]);
foreach ($stSpM->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $m = (int)$r['bln']; if ($m >= 1 && $m <= 12) $simpDeltaBln[$m] += (float)$r['net'];
}

$pinjDeltaBln = array_fill(1, 12, 0.0);
$stCairM = $db->prepare("SELECT SUBSTR(CAST(COALESCE(tanggal_pencairan, tanggal_pengajuan) AS CHAR(10)), 6, 2) AS bln, COALESCE(SUM(jumlah_pinjaman), 0) AS val FROM pinjaman WHERE COALESCE(tanggal_pencairan, tanggal_pengajuan) BETWEEN ? AND ? AND status IN ('berjalan','lunas') GROUP BY SUBSTR(CAST(COALESCE(tanggal_pencairan, tanggal_pengajuan) AS CHAR(10)), 6, 2)");
$stCairM->execute([$startY, $endY]);
foreach ($stCairM->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $m = (int)$r['bln']; if ($m >= 1 && $m <= 12) $pinjDeltaBln[$m] += (float)$r['val'];
}
$stAngsM = $db->prepare("SELECT SUBSTR(CAST(tanggal_bayar AS CHAR(10)), 6, 2) AS bln, COALESCE(SUM(angsuran_pokok), 0) AS val FROM angsuran WHERE tanggal_bayar BETWEEN ? AND ? GROUP BY SUBSTR(CAST(tanggal_bayar AS CHAR(10)), 6, 2)");
$stAngsM->execute([$startY, $endY]);
foreach ($stAngsM->fetchAll(PDO::FETCH_ASSOC) as $r) {
    $m = (int)$r['bln']; if ($m >= 1 && $m <= 12) $pinjDeltaBln[$m] -= (float)$r['val'];
}

$trenSimpanan = [];
$trenPinjaman = [];
for ($m = 1; $m <= 12; $m++) {
    $runSimp += $simpDeltaBln[$m];
    $runPinj += $pinjDeltaBln[$m];
    $trenSimpanan[$m] = max(0.0, $runSimp);
    $trenPinjaman[$m] = max(0.0, $runPinj);
}

// =========================================================================
// 5. KPI 4 (SHU) + TREN PENDAPATAN VS PENGELUARAN + STRUKTUR (IDENTIK LHU)
// =========================================================================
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

$bungaPerBulan = array_fill(1, 12, 0.0);
$stBungaM = $db->prepare("SELECT SUBSTR(CAST(tanggal_bayar AS CHAR(10)), 6, 2) AS bln, COALESCE(SUM(angsuran_bunga), 0) AS val FROM angsuran WHERE tanggal_bayar BETWEEN ? AND ? GROUP BY SUBSTR(CAST(tanggal_bayar AS CHAR(10)), 6, 2)");
$stBungaM->execute([$startY, $endY]);
foreach ($stBungaM->fetchAll(PDO::FETCH_ASSOC) as $rb) {
    $m = (int)$rb['bln']; if ($m >= 1 && $m <= 12) $bungaPerBulan[$m] += (float)$rb['val'];
}

$stBkY = $db->prepare("SELECT tanggal, kategori, kas_masuk, kas_keluar FROM buku_kas WHERE tanggal BETWEEN ? AND ?");
$stBkY->execute([$startY, $endY]);
$rowsBkY = $stBkY->fetchAll(PDO::FETCH_ASSOC);

$pendBln = array_fill(1, 12, 0.0);
$bebanBln = array_fill(1, 12, 0.0);
$strukturPend = [];
$strukturBeban = [];

foreach ($lrConfig['pendapatan'] ?? [] as $p) {
    $kode = trim($p['kode'] ?? '');
    $nama = trim($p['nama'] ?? '');
    if ($kode === '' && $nama === '') continue;
    $tot = 0.0;
    if ($kode === 'A.1' || stripos($nama, 'bunga pinjaman') !== false) {
        for ($m = 1; $m <= 12; $m++) {
            $pendBln[$m] += $bungaPerBulan[$m];
            $tot += $bungaPerBulan[$m];
        }
    }
    foreach ($rowsBkY as $bk) {
        if ((strpos($bk['kategori'], "[$kode]") !== false) || (stripos($bk['kategori'], $nama) !== false)) {
            $m = (int)substr($bk['tanggal'], 5, 2);
            $val = (float)$bk['kas_masuk'];
            if ($m >= 1 && $m <= 12) $pendBln[$m] += $val;
            $tot += $val;
        }
    }
    $cleanNama = preg_replace('/^Pendapatan\s+/i', '', $nama);
    $strukturPend[] = ['nama' => $cleanNama, 'total' => $tot];
}

foreach ($lrConfig['pengeluaran'] ?? [] as $p) {
    $kode = trim($p['kode'] ?? '');
    $nama = trim($p['nama'] ?? '');
    if ($kode === '' && $nama === '') continue;
    $tot = 0.0;
    foreach ($rowsBkY as $bk) {
        if ((strpos($bk['kategori'], "[$kode]") !== false) || (stripos($bk['kategori'], $nama) !== false)) {
            $m = (int)substr($bk['tanggal'], 5, 2);
            $val = (float)$bk['kas_keluar'];
            if ($m >= 1 && $m <= 12) $bebanBln[$m] += $val;
            $tot += $val;
        }
    }
    if ($tot > 0) {
        $strukturBeban[] = ['nama' => $nama, 'total' => $tot];
    }
}

$totalPendapatan = array_sum($pendBln);
$totalPengeluaran = array_sum($bebanBln);
$shuTahunBerjalan = $totalPendapatan - $totalPengeluaran;

// Ringkas Struktur Pendapatan (urut terbesar, tampilkan max 4)
usort($strukturPend, fn($a, $b) => $b['total'] <=> $a['total']);
$pendChartItems = [];
$pendOthers = 0.0;
foreach ($strukturPend as $idx => $it) {
    if ($it['total'] <= 0 && count($pendChartItems) >= 3) continue;
    if (count($pendChartItems) < 3) {
        $pendChartItems[] = $it;
    } else {
        $pendOthers += $it['total'];
    }
}
if ($pendOthers > 0) {
    $pendChartItems[] = ['nama' => 'Lain-Lain', 'total' => $pendOthers];
}

// Ringkas Struktur Pengeluaran (Top 4 + Beban Operasional & Lainnya)
usort($strukturBeban, fn($a, $b) => $b['total'] <=> $a['total']);
$bebanChartItems = [];
$bebanOthers = 0.0;
foreach ($strukturBeban as $idx => $it) {
    if ($idx < 4) {
        $bebanChartItems[] = $it;
    } else {
        $bebanOthers += $it['total'];
    }
}
if ($bebanOthers > 0) {
    $bebanChartItems[] = ['nama' => 'Beban Operasional & Lainnya', 'total' => $bebanOthers];
}

// =========================================================================
// 5B. RINGKASAN NERACA, PINJAMAN MACET, & SIMPANAN PENDIDIKAN MACET
// =========================================================================
$neracaDash = hitung_ringkasan_tutup_buku($db, $tahunBuku);

// Cutoff tanggal acuan deteksi macet (akhir tahun buku atau hari ini, mana yang lebih kecil)
$todayYmd = min(date('Y-m-d'), $endY);
$tsRef = strtotime($todayYmd);
$ymRef = ((int)date('Y', $tsRef)) * 12 + (int)date('n', $tsRef);

// Pinjaman Macet: anggota aktif, status berjalan, sisa pokok > 0, tidak ada bayar >= 2 bulan terakhir atau lewat jatuh tempo
$rowsPinjAktif = $db->query("
    SELECT p.id, p.no_pinjaman, p.jumlah_pinjaman, p.lama_bulan,
           COALESCE(p.tanggal_pencairan, p.tanggal_pengajuan) AS tgl_cair,
           a.nama AS nama_anggota, a.no_anggota,
           COALESCE(SUM(ag.angsuran_pokok), 0) AS pokok_dibayar,
           MAX(ag.tanggal_bayar) AS last_bayar
    FROM pinjaman p
    JOIN anggota a ON p.anggota_id = a.id
    LEFT JOIN angsuran ag ON p.id = ag.pinjaman_id AND ag.jumlah_bayar > 0
    WHERE p.status = 'berjalan' AND a.status = 'aktif'
    GROUP BY p.id
    ORDER BY a.nama ASC
")->fetchAll(PDO::FETCH_ASSOC);

$pinjamanMacet = [];
$totalSisaMacet = 0.0;
foreach ($rowsPinjAktif as $rp) {
    $sisa = (float)$rp['jumlah_pinjaman'] - (float)$rp['pokok_dibayar'];
    if ($sisa <= 0.5) continue;
    $lastTgl = !empty($rp['last_bayar']) ? $rp['last_bayar'] : $rp['tgl_cair'];
    $tsLast = strtotime($lastTgl ?: $todayYmd);
    $diffBln = $ymRef - (((int)date('Y', $tsLast)) * 12 + (int)date('n', $tsLast));
    $jtYmd = (!empty($rp['tgl_cair']) && (int)$rp['lama_bulan'] > 0)
        ? date('Y-m-d', strtotime('+' . (int)$rp['lama_bulan'] . ' month', strtotime($rp['tgl_cair'])))
        : null;
    $isLewatJt = ($jtYmd !== null && $todayYmd > $jtYmd);

    if ($diffBln >= 2 || $isLewatJt) {
        $alasan = empty($rp['last_bayar'])
            ? "Belum bayar ({$diffBln} bln)"
            : ($isLewatJt ? "Lewat jatuh tempo" : "Tunggak {$diffBln} bln");
        $pinjamanMacet[] = [
            'no_pinjaman' => $rp['no_pinjaman'],
            'nama'        => $rp['nama_anggota'],
            'no_anggota'  => $rp['no_anggota'],
            'sisa'        => $sisa,
            'diff_bln'    => $diffBln,
            'alasan'      => $alasan
        ];
        $totalSisaMacet += $sisa;
    }
}
usort($pinjamanMacet, fn($a, $b) => ($b['diff_bln'] <=> $a['diff_bln']) ?: ($b['sisa'] <=> $a['sisa']));

// Simpanan Pendidikan Macet: anggota aktif, status aktif, belum mencapai tenor, tidak setor >= 2 bln atau tertinggal >= 2 bln dari jadwal
$rowsSpAktif = $db->query("
    SELECT sp.id, sp.no_rekening, sp.tenor_bulan, sp.setoran_bulanan, sp.tanggal_mulai,
           a.nama AS nama_anggota, a.no_anggota,
           COALESCE(SUM(CASE WHEN sps.nominal > 0 THEN 1 ELSE 0 END), 0) AS kali_setor,
           MAX(CASE WHEN sps.nominal > 0 THEN sps.tanggal_bayar ELSE NULL END) AS last_setor
    FROM simpanan_pendidikan sp
    JOIN anggota a ON sp.anggota_id = a.id
    LEFT JOIN simpanan_pendidikan_setoran sps ON sp.id = sps.simpanan_pendidikan_id
    WHERE sp.status = 'aktif' AND a.status = 'aktif'
    GROUP BY sp.id
    ORDER BY a.nama ASC
")->fetchAll(PDO::FETCH_ASSOC);

$spMacet = [];
foreach ($rowsSpAktif as $rs) {
    $tenor = (int)$rs['tenor_bulan'];
    $kali  = (int)$rs['kali_setor'];
    if ($tenor > 0 && $kali >= $tenor) continue;

    $tsMulai = strtotime($rs['tanggal_mulai'] ?: $todayYmd);
    $blnSeharusnya = max(0, $ymRef - (((int)date('Y', $tsMulai)) * 12 + (int)date('n', $tsMulai)) + 1);
    $blnSeharusnya = min($tenor, $blnSeharusnya);
    $tertinggal = max(0, $blnSeharusnya - $kali);

    $lastTgl = !empty($rs['last_setor']) ? $rs['last_setor'] : $rs['tanggal_mulai'];
    $tsLast = strtotime($lastTgl ?: $todayYmd);
    $gapBln = $ymRef - (((int)date('Y', $tsLast)) * 12 + (int)date('n', $tsLast));

    if ($gapBln >= 2 || $tertinggal >= 2) {
        $alasan = ($tertinggal >= 2) ? "Tertinggal {$tertinggal} bln" : "Vakum {$gapBln} bln";
        $spMacet[] = [
            'no_rekening' => $rs['no_rekening'],
            'nama'        => $rs['nama_anggota'],
            'no_anggota'  => $rs['no_anggota'],
            'progres'     => "{$kali}/{$tenor} bln",
            'setoran'     => (float)$rs['setoran_bulanan'],
            'tertinggal'  => max($tertinggal, $gapBln),
            'alasan'      => $alasan
        ];
    }
}
usort($spMacet, fn($a, $b) => $b['tertinggal'] <=> $a['tertinggal']);

// =========================================================================
// 6. TRANSAKSI TERBARU (10 TRANSAKSI TERKINI LINTAS MODUL)
// =========================================================================
$isSqliteDash = ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'sqlite');
$sqlJenisSimp = "CASE
    WHEN LOWER(s.jenis_simpanan) IN ('sukarela','manasuka') THEN (CASE WHEN s.tipe_transaksi='tarik' THEN 'Tarik Simpanan Manasuka' ELSE 'Simpanan Manasuka' END)
    WHEN LOWER(s.jenis_simpanan) = 'pokok' THEN (CASE WHEN s.tipe_transaksi='tarik' THEN 'Tarik Simpanan Pokok' ELSE 'Simpanan Pokok' END)
    ELSE (CASE WHEN s.tipe_transaksi='tarik' THEN 'Tarik Simpanan Wajib' ELSE 'Simpanan Wajib' END)
END";
$recentTx = $db->query("
    SELECT * FROM (
        SELECT * FROM (
            SELECT s.tanggal AS tgl, s.created_at AS waktu, a.nama AS nama, a.no_anggota AS no_anggota,
                   $sqlJenisSimp AS jenis, s.nominal AS nominal, s.tipe_transaksi AS arah
            FROM simpanan s
            LEFT JOIN anggota a ON s.anggota_id = a.id
            ORDER BY s.tanggal DESC, s.id DESC
            LIMIT 12
        )
        UNION ALL
        SELECT * FROM (
            SELECT sps.tanggal_bayar AS tgl, sps.created_at AS waktu, a.nama AS nama, a.no_anggota AS no_anggota,
                   CASE WHEN sps.nominal < 0 THEN 'Pengembalian Simp. Pendidikan' ELSE 'Simpanan Pendidikan' END AS jenis,
                   ABS(sps.nominal) AS nominal,
                   CASE WHEN sps.nominal < 0 THEN 'keluar' ELSE 'masuk' END AS arah
            FROM simpanan_pendidikan_setoran sps
            LEFT JOIN simpanan_pendidikan sp ON sps.simpanan_pendidikan_id = sp.id
            LEFT JOIN anggota a ON sp.anggota_id = a.id
            ORDER BY sps.tanggal_bayar DESC, sps.id DESC
            LIMIT 12
        )
        UNION ALL
        SELECT * FROM (
            SELECT COALESCE(p.tanggal_pencairan, p.tanggal_pengajuan) AS tgl, p.created_at AS waktu,
                   a.nama AS nama, a.no_anggota AS no_anggota,
                   'Pencairan Pinjaman' AS jenis, p.jumlah_pinjaman AS nominal, 'keluar' AS arah
            FROM pinjaman p
            LEFT JOIN anggota a ON p.anggota_id = a.id
            ORDER BY COALESCE(p.tanggal_pencairan, p.tanggal_pengajuan) DESC, p.id DESC
            LIMIT 12
        )
        UNION ALL
        SELECT * FROM (
            SELECT ag.tanggal_bayar AS tgl, ag.created_at AS waktu, a.nama AS nama, a.no_anggota AS no_anggota,
                   'Angsuran Pinjaman' AS jenis, ag.jumlah_bayar AS nominal, 'masuk' AS arah
            FROM angsuran ag
            LEFT JOIN pinjaman p ON ag.pinjaman_id = p.id
            LEFT JOIN anggota a ON p.anggota_id = a.id
            ORDER BY ag.tanggal_bayar DESC, ag.id DESC
            LIMIT 12
        )
    ) t
    ORDER BY tgl DESC, waktu DESC
    LIMIT 10
")->fetchAll(PDO::FETCH_ASSOC);

// =========================================================================
// HELPER SVG CHART RINGAN (ZERO CDN, INSTANT RENDER)
// =========================================================================
function fmt_compact_rp($val) {
    $abs = abs($val);
    if ($abs >= 1000000000) return 'Rp ' . number_format($val / 1000000000, 2, ',', '.') . ' M';
    if ($abs >= 1000000)    return 'Rp ' . number_format($val / 1000000, 1, ',', '.') . ' Jt';
    return 'Rp ' . number_format($val, 0, ',', '.');
}

function render_svg_donut($slices, $size = 136, $stroke = 22, $centerTop = '', $centerVal = '') {
    $cx = $size / 2;
    $cy = $size / 2;
    $r  = ($size - $stroke) / 2;
    $circ = 2 * M_PI * $r;
    $total = array_sum(array_column($slices, 'val'));
    $html = '<svg width="' . $size . '" height="' . $size . '" viewBox="0 0 ' . $size . ' ' . $size . '" style="flex-shrink:0;overflow:visible;">';
    $html .= '<circle cx="' . $cx . '" cy="' . $cy . '" r="' . $r . '" fill="none" stroke="#f1f5f9" stroke-width="' . $stroke . '"/>';
    if ($total > 0) {
        $offset = 0.0;
        foreach ($slices as $sl) {
            $v = max(0.0, (float)$sl['val']);
            if ($v <= 0) continue;
            $frac = $v / $total;
            $len = $frac * $circ;
            $gap = (count(array_filter($slices, fn($x) => $x['val'] > 0)) > 1) ? min(1.8, $len * 0.15) : 0;
            $dash = max(0.5, $len - $gap);
            $html .= '<circle cx="' . $cx . '" cy="' . $cy . '" r="' . $r . '" fill="none" stroke="' . $sl['color'] . '" stroke-width="' . $stroke . '" stroke-dasharray="' . round($dash, 2) . ' ' . round($circ, 2) . '" stroke-dashoffset="' . round(-$offset, 2) . '" transform="rotate(-90 ' . $cx . ' ' . $cy . ')"><title>' . htmlspecialchars($sl['label'] . ': ' . rupiah($v) . ' (' . number_format($frac * 100, 2, ',', '.') . '%)') . '</title></circle>';
            $offset += $len;
        }
    }
    if ($centerTop !== '' || $centerVal !== '') {
        $html .= '<text x="' . $cx . '" y="' . ($cy - 6) . '" text-anchor="middle" fill="#64748b" font-size="11" font-weight="600">' . htmlspecialchars($centerTop) . '</text>';
        $html .= '<text x="' . $cx . '" y="' . ($cy + 13) . '" text-anchor="middle" fill="#0f172a" font-size="13.5" font-weight="800">' . htmlspecialchars($centerVal) . '</text>';
    }
    $html .= '</svg>';
    return $html;
}

// Komposisi Simpanan Donut Data
$kompSimp = [
    ['label' => 'Simpanan Wajib',      'val' => max(0, $simpWajib),      'color' => '#f59e0b'],
    ['label' => 'Simpanan Manasuka',   'val' => max(0, $simpManasuka),   'color' => '#10b981'],
    ['label' => 'Simpanan Pendidikan', 'val' => max(0, $simpPendidikan), 'color' => '#8b5cf6'],
    ['label' => 'Simpanan Pokok',      'val' => max(0, $simpPokok),      'color' => '#3b82f6'],
];
$pendColors  = ['#10b981', '#3b82f6', '#f59e0b', '#8b5cf6'];
$bebanColors = ['#ef4444', '#fb923c', '#f59e0b', '#6366f1', '#94a3b8'];

$pendDonut = [];
foreach ($pendChartItems as $i => $it) {
    $pendDonut[] = ['label' => $it['nama'], 'val' => max(0, $it['total']), 'color' => $pendColors[$i % count($pendColors)]];
}
$bebanDonut = [];
foreach ($bebanChartItems as $i => $it) {
    $bebanDonut[] = ['label' => $it['nama'], 'val' => max(0, $it['total']), 'color' => $bebanColors[$i % count($bebanColors)]];
}

// Koordinat Chart 1: Tren Simpanan vs Pinjaman (SVG 760 x 210)
$c1W = 760; $c1H = 210; $c1PadL = 18; $c1PadR = 18; $c1PadT = 22; $c1PadB = 28;
$c1PlotW = $c1W - $c1PadL - $c1PadR;
$c1PlotH = $c1H - $c1PadT - $c1PadB;
$c1Max = max(1.0, max($trenSimpanan), max($trenPinjaman)) * 1.12;
$c1PtsSimp = []; $c1PtsPinj = [];
for ($m = 1; $m <= 12; $m++) {
    $x = $c1PadL + (($m - 1) / 11) * $c1PlotW;
    $yS = $c1PadT + $c1PlotH - ($trenSimpanan[$m] / $c1Max) * $c1PlotH;
    $yP = $c1PadT + $c1PlotH - ($trenPinjaman[$m] / $c1Max) * $c1PlotH;
    $c1PtsSimp[$m] = [round($x, 1), round($yS, 1)];
    $c1PtsPinj[$m] = [round($x, 1), round($yP, 1)];
}
$c1LineSimp = implode(' ', array_map(fn($pt) => "{$pt[0]},{$pt[1]}", $c1PtsSimp));
$c1LinePinj = implode(' ', array_map(fn($pt) => "{$pt[0]},{$pt[1]}", $c1PtsPinj));
$c1BaseY = $c1PadT + $c1PlotH;
$c1AreaSimp = "{$c1PtsSimp[1][0]},{$c1BaseY} {$c1LineSimp} {$c1PtsSimp[12][0]},{$c1BaseY}";
$c1AreaPinj = "{$c1PtsPinj[1][0]},{$c1BaseY} {$c1LinePinj} {$c1PtsPinj[12][0]},{$c1BaseY}";

// Koordinat Chart 2: Tren Bulanan Pendapatan vs Pengeluaran (SVG 760 x 240)
$c2W = 760; $c2H = 240; $c2PadL = 26; $c2PadR = 26; $c2PadT = 26; $c2PadB = 26;
$c2PlotW = $c2W - $c2PadL - $c2PadR;
$c2PlotH = $c2H - $c2PadT - $c2PadB;
$c2Max = max(1.0, max($pendBln), max($bebanBln)) * 1.18;
$c2BaseY = $c2PadT + $c2PlotH;
$c2PtsPend = [];
for ($m = 1; $m <= 12; $m++) {
    $x = $c2PadL + (($m - 1) / 11) * $c2PlotW;
    $y = $c2BaseY - (max(0.0, $pendBln[$m]) / $c2Max) * $c2PlotH;
    $c2PtsPend[$m] = [round($x, 1), round($y, 1)];
}
$c2LinePend = implode(' ', array_map(fn($pt) => "{$pt[0]},{$pt[1]}", $c2PtsPend));
$c2AreaPend = "{$c2PtsPend[1][0]},{$c2BaseY} {$c2LinePend} {$c2PtsPend[12][0]},{$c2BaseY}";
?>

<style>
.dash-kpi-grid {
  display: grid;
  grid-template-columns: repeat(4, minmax(0, 1fr));
  gap: 14px;
  margin-bottom: 16px;
}
.dash-kpi-card {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  padding: 15px 16px;
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
  display: flex;
  flex-direction: column;
  justify-content: space-between;
  min-width: 0;
}
.dash-kpi-top {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  margin-bottom: 8px;
}
.dash-kpi-label {
  font-size: 0.78rem;
  font-weight: 700;
  color: #475569;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.dash-kpi-right {
  display: inline-flex;
  align-items: center;
  gap: 6px;
  flex-shrink: 0;
}
.dash-kpi-pill {
  font-size: 0.7rem;
  font-weight: 700;
  padding: 2px 7px;
  border-radius: 999px;
  background: #ecfdf5;
  color: #059669;
  white-space: nowrap;
}
.dash-kpi-pill.neg { background: #fef2f2; color: #dc2626; }
.dash-kpi-icon {
  width: 32px;
  height: 32px;
  border-radius: 8px;
  display: inline-flex;
  align-items: center;
  justify-content: center;
  flex-shrink: 0;
}
.dash-kpi-icon.green  { background: #ecfdf5; color: #059669; }
.dash-kpi-icon.teal   { background: #f0f9ff; color: #0284c7; }
.dash-kpi-icon.indigo { background: #eef2ff; color: #4f46e5; }
.dash-kpi-icon.amber  { background: #fffbeb; color: #d97706; }
.dash-kpi-val {
  font-size: 1.3rem;
  font-weight: 800;
  color: #0f172a;
  letter-spacing: -0.02em;
  line-height: 1.2;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
.dash-kpi-sub {
  margin-top: 6px;
  font-size: 0.75rem;
  color: #64748b;
  font-weight: 500;
}

.dash-row-main {
  display: grid;
  grid-template-columns: minmax(0, 1.95fr) minmax(0, 1fr);
  gap: 16px;
  margin-bottom: 16px;
  align-items: stretch;
}
.dash-row-3 {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  gap: 16px;
  margin-bottom: 16px;
  align-items: stretch;
}
.dash-mini-scroll {
  max-height: 230px;
  overflow-y: auto;
  margin: 0 -4px;
  padding: 0 4px;
}
.dash-mini-item {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 7px 0;
  border-bottom: 1px solid #f1f5f9;
  font-size: 0.76rem;
}
.dash-mini-item:last-child { border-bottom: none; }
.dash-ner-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  padding: 4px 0;
  font-size: 0.76rem;
  color: #334155;
}
.dash-ner-tot {
  display: flex;
  align-items: center;
  justify-content: space-between;
  padding: 6px 8px;
  margin: 4px 0 8px;
  border-radius: 6px;
  background: #f8fafc;
  font-size: 0.78rem;
  font-weight: 800;
  color: #0f172a;
}
.dash-panel {
  background: #ffffff;
  border: 1px solid #e2e8f0;
  border-radius: 12px;
  padding: 16px 18px;
  box-shadow: 0 1px 2px rgba(15, 23, 42, 0.04);
  display: flex;
  flex-direction: column;
  min-width: 0;
}
.dash-panel-head {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 10px;
  margin-bottom: 10px;
  flex-wrap: wrap;
}
.dash-panel-title {
  margin: 0;
  font-size: 0.94rem;
  font-weight: 800;
  color: #0f172a;
}
.dash-legend {
  display: inline-flex;
  align-items: center;
  gap: 12px;
  font-size: 0.74rem;
  font-weight: 600;
  color: #475569;
}
.dash-legend-item {
  display: inline-flex;
  align-items: center;
  gap: 5px;
}
.dash-dot {
  width: 8px;
  height: 8px;
  border-radius: 50%;
  display: inline-block;
  flex-shrink: 0;
}
.dash-donut-wrap {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 14px;
  flex: 1;
}
.dash-donut-list {
  flex: 1;
  min-width: 0;
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.dash-donut-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 8px;
  font-size: 0.77rem;
}
.dash-donut-lbl {
  display: flex;
  align-items: center;
  gap: 6px;
  color: #334155;
  font-weight: 600;
  min-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.dash-donut-vals {
  display: inline-flex;
  align-items: center;
  gap: 8px;
  flex-shrink: 0;
  white-space: nowrap;
}
.dash-donut-rp {
  font-weight: 700;
  color: #0f172a;
  font-size: 0.75rem;
}
.dash-donut-pct {
  font-weight: 700;
  font-size: 0.74rem;
  min-width: 42px;
  text-align: right;
}
.dash-stack-right {
  display: flex;
  flex-direction: column;
  gap: 14px;
  min-width: 0;
}
.dash-chart-box {
  position: relative;
  width: 100%;
  flex: 1;
}
.dash-chart-svg {
  width: 100%;
  height: auto;
  display: block;
}
.dash-tooltip {
  position: fixed;
  z-index: 9999;
  pointer-events: none;
  background: rgba(15, 23, 42, 0.94);
  color: #fff;
  padding: 7px 11px;
  border-radius: 8px;
  font-size: 0.75rem;
  line-height: 1.45;
  box-shadow: 0 10px 25px rgba(0, 0, 0, 0.22);
  display: none;
  white-space: nowrap;
}
.dash-tx-table {
  width: 100%;
  border-collapse: collapse;
  font-size: 0.81rem;
}
.dash-tx-table th {
  text-align: left;
  padding: 9px 12px;
  font-size: 0.74rem;
  font-weight: 700;
  color: #64748b;
  background: #f8fafc;
  border-top: 1px solid #e2e8f0;
  border-bottom: 1px solid #e2e8f0;
}
.dash-tx-table td {
  padding: 9px 12px;
  border-bottom: 1px solid #f1f5f9;
  color: #1e293b;
  vertical-align: middle;
}
.dash-tx-table tr:last-child td { border-bottom: none; }
.dash-tx-table tbody tr:hover { background: #f8fafc; }
.dash-status-pill {
  display: inline-block;
  padding: 2px 10px;
  border-radius: 999px;
  font-size: 0.72rem;
  font-weight: 700;
  background: #dcfce7;
  color: #15803d;
}

@media (max-width: 1120px) {
  .dash-kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); }
  .dash-row-main { grid-template-columns: 1fr; }
  .dash-row-3 { grid-template-columns: 1fr; }
}
@media (max-width: 600px) {
  .dash-kpi-grid { grid-template-columns: 1fr; }
  .dash-donut-wrap { flex-direction: column; align-items: flex-start; }
}
</style>

<!-- 1. ROW 1: 4 KPI CARDS -->
<div class="dash-kpi-grid">
  <!-- KPI 1: Total Anggota -->
  <div class="dash-kpi-card">
    <div class="dash-kpi-top">
      <span class="dash-kpi-label">Total Anggota</span>
      <div class="dash-kpi-right">
        <span class="dash-kpi-pill <?= $netAnggota < 0 ? 'neg' : '' ?>">
          <?= $netAnggota >= 0 ? '↗ +' . $netAnggota : '↘ ' . $netAnggota ?>
        </span>
        <span class="dash-kpi-icon green">
          <svg width="17" height="17" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 20h5v-2a3 3 0 00-5.356-1.857M17 20H7m10 0v-2c0-.656-.126-1.283-.356-1.857M7 20H2v-2a3 3 0 015.356-1.857M7 20v-2c0-.656.126-1.283.356-1.857m0 0a5.002 5.002 0 019.288 0M15 7a3 3 0 11-6 0 3 3 0 016 0z"/></svg>
        </span>
      </div>
    </div>
    <div class="dash-kpi-val"><?= number_format($totalAnggota, 0, ',', '.') ?> Anggota</div>
    <div class="dash-kpi-sub">
      <span style="color:#059669;font-weight:700;">+<?= $anggotaBaru ?> Baru</span>
      &nbsp;&middot;&nbsp;
      <span style="color:#ef4444;font-weight:700;">-<?= $anggotaKeluar ?> Keluar</span>
    </div>
  </div>

  <!-- KPI 2: Total Simpanan -->
  <div class="dash-kpi-card">
    <div class="dash-kpi-top">
      <span class="dash-kpi-label">Total Simpanan</span>
      <span class="dash-kpi-icon teal">
        <svg width="17" height="17" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"/></svg>
      </span>
    </div>
    <div class="dash-kpi-val"><?= rupiah($totalSimpanan) ?></div>
    <div class="dash-kpi-sub">Pokok, Wajib, Manasuka &amp; Pendidikan</div>
  </div>

  <!-- KPI 3: Pinjaman Aktif -->
  <div class="dash-kpi-card">
    <div class="dash-kpi-top">
      <span class="dash-kpi-label">Pinjaman Aktif</span>
      <span class="dash-kpi-icon indigo">
        <svg width="17" height="17" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"/></svg>
      </span>
    </div>
    <div class="dash-kpi-val"><?= rupiah($sisaPinjamanAktif) ?></div>
    <div class="dash-kpi-sub"><?= number_format($peminjamAktif, 0, ',', '.') ?> peminjam aktif</div>
  </div>

  <!-- KPI 4: Sisa Hasil Usaha (SHU) -->
  <div class="dash-kpi-card">
    <div class="dash-kpi-top">
      <span class="dash-kpi-label">Sisa Hasil Usaha (SHU)</span>
      <span class="dash-kpi-icon amber">
        <svg width="17" height="17" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 19v-6a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2a2 2 0 002-2zm0 0V9a2 2 0 012-2h2a2 2 0 012 2v10m-6 0a2 2 0 002 2h2a2 2 0 002-2m0 0V5a2 2 0 012-2h2a2 2 0 012 2v14a2 2 0 01-2 2h-2a2 2 0 01-2-2z"/></svg>
      </span>
    </div>
    <div class="dash-kpi-val"><?= rupiah($shuTahunBerjalan) ?></div>
    <div class="dash-kpi-sub">Tahun berjalan <?= $tahunBuku ?></div>
  </div>
</div>

<!-- 2. ROW 2: TREN SIMPANAN VS PINJAMAN + KOMPOSISI SIMPANAN -->
<div class="dash-row-main">
  <!-- Kiri: Tren Simpanan vs Pinjaman -->
  <div class="dash-panel">
    <div class="dash-panel-head">
      <h3 class="dash-panel-title">Tren Simpanan vs Pinjaman (<?= $tahunBuku ?>)</h3>
      <div class="dash-legend">
        <span class="dash-legend-item"><span class="dash-dot" style="background:#10b981;"></span>Simpanan</span>
        <span class="dash-legend-item"><span class="dash-dot" style="background:#3b82f6;"></span>Pinjaman</span>
      </div>
    </div>
    <div class="dash-chart-box">
      <svg class="dash-chart-svg" viewBox="0 0 <?= $c1W ?> <?= $c1H ?>" preserveAspectRatio="xMidYMid meet">
        <defs>
          <linearGradient id="gradSimp" x1="0" y1="0" x2="0" y2="1">
            <stop offset="0%" stop-color="#10b981" stop-opacity="0.18"/>
            <stop offset="100%" stop-color="#10b981" stop-opacity="0.01"/>
          </linearGradient>
          <linearGradient id="gradPinj" x1="0" y1="0" x2="0" y2="1">
            <stop offset="0%" stop-color="#3b82f6" stop-opacity="0.16"/>
            <stop offset="100%" stop-color="#3b82f6" stop-opacity="0.01"/>
          </linearGradient>
        </defs>
        <?php for ($g = 0; $g <= 4; $g++): $gy = round($c1PadT + ($c1PlotH / 4) * $g, 1); ?>
          <line x1="<?= $c1PadL ?>" y1="<?= $gy ?>" x2="<?= $c1W - $c1PadR ?>" y2="<?= $gy ?>" stroke="#f1f5f9" stroke-width="1"/>
        <?php endfor; ?>
        <polygon points="<?= $c1AreaSimp ?>" fill="url(#gradSimp)"/>
        <polygon points="<?= $c1AreaPinj ?>" fill="url(#gradPinj)"/>
        <polyline points="<?= $c1LineSimp ?>" fill="none" stroke="#10b981" stroke-width="2.2" stroke-linejoin="round"/>
        <polyline points="<?= $c1LinePinj ?>" fill="none" stroke="#3b82f6" stroke-width="2.2" stroke-linejoin="round"/>
        <?php for ($m = 1; $m <= 12; $m++):
          [$xs, $ys] = $c1PtsSimp[$m];
          [$xp, $yp] = $c1PtsPinj[$m];
          $tip = "<strong>{$bulanShort[$m]} {$tahunBuku}</strong><br>Simpanan: " . rupiah($trenSimpanan[$m]) . "<br>Pinjaman: " . rupiah($trenPinjaman[$m]);
        ?>
          <circle cx="<?= $xs ?>" cy="<?= $ys ?>" r="3.8" fill="#10b981" stroke="#fff" stroke-width="1.5" class="dash-tip-target" data-tip="<?= htmlspecialchars($tip, ENT_QUOTES) ?>"/>
          <circle cx="<?= $xp ?>" cy="<?= $yp ?>" r="3.8" fill="#3b82f6" stroke="#fff" stroke-width="1.5" class="dash-tip-target" data-tip="<?= htmlspecialchars($tip, ENT_QUOTES) ?>"/>
          <text x="<?= $xs ?>" y="<?= $c1H - 6 ?>" text-anchor="middle" fill="#64748b" font-size="10.5" font-weight="600"><?= $bulanShort[$m] ?></text>
        <?php endfor; ?>
      </svg>
    </div>
  </div>

  <!-- Kanan: Komposisi Simpanan -->
  <div class="dash-panel">
    <div class="dash-panel-head">
      <h3 class="dash-panel-title">Komposisi Simpanan</h3>
    </div>
    <div class="dash-donut-wrap">
      <?= render_svg_donut($kompSimp, 146, 24, 'Total', fmt_compact_rp($totalSimpanan)) ?>
      <div class="dash-donut-list">
        <?php foreach ($kompSimp as $ks):
          $pct = ($totalSimpanan > 0) ? ($ks['val'] / $totalSimpanan) * 100 : 0;
        ?>
          <div class="dash-donut-row">
            <span class="dash-donut-lbl" title="<?= htmlspecialchars($ks['label'] . ': ' . rupiah($ks['val'])) ?>">
              <span class="dash-dot" style="background:<?= $ks['color'] ?>;"></span>
              <?= htmlspecialchars($ks['label']) ?>
            </span>
            <span class="dash-donut-vals">
              <span class="dash-donut-rp"><?= rupiah($ks['val']) ?></span>
              <span class="dash-donut-pct" style="color:<?= $ks['color'] ?>;"><?= number_format($pct, 1, ',', '.') ?>%</span>
            </span>
          </div>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
</div>

<!-- 3. ROW 3: TREN BULANAN PENDAPATAN VS PENGELUARAN + STRUKTUR PENDAPATAN & PENGELUARAN -->
<div class="dash-row-main">
  <!-- Kiri: Tren Bulanan Pendapatan vs Pengeluaran -->
  <div class="dash-panel">
    <div class="dash-panel-head">
      <h3 class="dash-panel-title">Tren Bulanan Pendapatan vs Pengeluaran (Jan - Des <?= $tahunBuku ?>)</h3>
      <div class="dash-legend">
        <span class="dash-legend-item"><span class="dash-dot" style="background:#10b981;"></span>Pendapatan</span>
        <span class="dash-legend-item"><span class="dash-dot" style="background:#fb7185;"></span>Pengeluaran</span>
      </div>
    </div>
    <div class="dash-chart-box">
      <svg class="dash-chart-svg" viewBox="0 0 <?= $c2W ?> <?= $c2H ?>" preserveAspectRatio="xMidYMid meet">
        <defs>
          <linearGradient id="gradPend" x1="0" y1="0" x2="0" y2="1">
            <stop offset="0%" stop-color="#10b981" stop-opacity="0.18"/>
            <stop offset="100%" stop-color="#10b981" stop-opacity="0.01"/>
          </linearGradient>
        </defs>
        <?php for ($g = 0; $g <= 4; $g++): $gy = round($c2PadT + ($c2PlotH / 4) * $g, 1); ?>
          <line x1="<?= $c2PadL ?>" y1="<?= $gy ?>" x2="<?= $c2W - $c2PadR ?>" y2="<?= $gy ?>" stroke="#f1f5f9" stroke-width="1"/>
        <?php endfor; ?>

        <!-- Area & Garis Pendapatan -->
        <polygon points="<?= $c2AreaPend ?>" fill="url(#gradPend)"/>
        <polyline points="<?= $c2LinePend ?>" fill="none" stroke="#10b981" stroke-width="2" stroke-linejoin="round"/>

        <!-- Batang Pengeluaran + Label + Titik Pendapatan -->
        <?php
          $barW = 28;
          for ($m = 1; $m <= 12; $m++):
            [$xp, $yp] = $c2PtsPend[$m];
            $bVal = max(0.0, $bebanBln[$m]);
            $pVal = max(0.0, $pendBln[$m]);
            $barH = ($bVal > 0) ? max(4.0, ($bVal / $c2Max) * $c2PlotH) : 0.0;
            $barY = round($c2BaseY - $barH, 1);
            $barX = round($xp - ($barW / 2), 1);
            $shuM = $pVal - $bVal;
            $tip = "<strong>{$bulanShort[$m]} {$tahunBuku}</strong><br>Pendapatan: " . rupiah($pVal) . "<br>Pengeluaran: " . rupiah($bVal) . "<br>SHU: " . rupiah($shuM);
        ?>
          <?php if ($barH > 0): ?>
            <rect x="<?= $barX ?>" y="<?= $barY ?>" width="<?= $barW ?>" height="<?= round($barH, 1) ?>" rx="4" fill="#fb7185" opacity="0.92" class="dash-tip-target" data-tip="<?= htmlspecialchars($tip, ENT_QUOTES) ?>"/>
            <text x="<?= $xp ?>" y="<?= $barY - 4 ?>" text-anchor="middle" fill="#475569" font-size="8.2" font-weight="700"><?= number_format($bVal, 0, ',', '.') ?></text>
          <?php endif; ?>
          <circle cx="<?= $xp ?>" cy="<?= $yp ?>" r="3.6" fill="#10b981" stroke="#fff" stroke-width="1.5" class="dash-tip-target" data-tip="<?= htmlspecialchars($tip, ENT_QUOTES) ?>"/>
          <?php if ($pVal > 0): ?>
            <text x="<?= $xp ?>" y="<?= max(12, $yp - 8) ?>" text-anchor="middle" fill="#0f172a" font-size="8.3" font-weight="700"><?= number_format($pVal, 0, ',', '.') ?></text>
          <?php endif; ?>
          <text x="<?= $xp ?>" y="<?= $c2H - 6 ?>" text-anchor="middle" fill="#64748b" font-size="10.2" font-weight="600"><?= $bulanShort[$m] ?></text>
        <?php endfor; ?>
      </svg>
    </div>
  </div>

  <!-- Kanan: Stacked Struktur Pendapatan + Struktur Pengeluaran -->
  <div class="dash-stack-right">
    <!-- Struktur Pendapatan -->
    <div class="dash-panel" style="padding: 13px 16px;">
      <div class="dash-panel-head" style="margin-bottom: 8px;">
        <h3 class="dash-panel-title" style="font-size: 0.88rem;">Struktur Pendapatan</h3>
      </div>
      <div class="dash-donut-wrap" style="gap: 12px;">
        <?= render_svg_donut($pendDonut, 76, 15) ?>
        <div class="dash-donut-list" style="gap: 5px;">
          <?php foreach ($pendDonut as $pd):
            $pct = ($totalPendapatan > 0) ? ($pd['val'] / $totalPendapatan) * 100 : 0;
          ?>
            <div class="dash-donut-row" style="font-size: 0.74rem;">
              <span class="dash-donut-lbl" title="<?= htmlspecialchars($pd['label']) ?>">
                <span class="dash-dot" style="background:<?= $pd['color'] ?>;"></span>
                <?= htmlspecialchars($pd['label']) ?>
              </span>
              <span class="dash-donut-vals">
                <span class="dash-donut-rp"><?= rupiah($pd['val']) ?></span>
                <span class="dash-donut-pct" style="color:<?= $pd['color'] ?>;"><?= number_format($pct, 2, ',', '.') ?>%</span>
              </span>
            </div>
          <?php endforeach; ?>
        </div>
      </div>
    </div>

    <!-- Struktur Pengeluaran -->
    <div class="dash-panel" style="padding: 13px 16px; flex: 1;">
      <div class="dash-panel-head" style="margin-bottom: 8px;">
        <h3 class="dash-panel-title" style="font-size: 0.88rem;">Struktur Pengeluaran</h3>
      </div>
      <div class="dash-donut-wrap" style="gap: 12px;">
        <?= render_svg_donut($bebanDonut, 76, 15) ?>
        <div class="dash-donut-list" style="gap: 5px;">
          <?php if (empty($bebanDonut)): ?>
            <div style="font-size:0.78rem;color:#94a3b8;">Belum ada beban tercatat di tahun <?= $tahunBuku ?>.</div>
          <?php else: ?>
            <?php foreach ($bebanDonut as $bd):
              $pct = ($totalPengeluaran > 0) ? ($bd['val'] / $totalPengeluaran) * 100 : 0;
            ?>
              <div class="dash-donut-row" style="font-size: 0.74rem;">
                <span class="dash-donut-lbl" title="<?= htmlspecialchars($bd['label']) ?>">
                  <span class="dash-dot" style="background:<?= $bd['color'] ?>;"></span>
                  <?= htmlspecialchars($bd['label']) ?>
                </span>
                <span class="dash-donut-vals">
                  <span class="dash-donut-rp"><?= rupiah($bd['val']) ?></span>
                  <span class="dash-donut-pct" style="color:<?= $bd['color'] ?>;"><?= number_format($pct, 2, ',', '.') ?>%</span>
                </span>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>
        </div>
      </div>
    </div>
  </div>
</div>

<!-- 3B. ROW 3B: 3 KOLOM (NERACA, PINJAMAN MACET, SIMPANAN PENDIDIKAN MACET) -->
<div class="dash-row-3">
  <!-- Kolom 1: Ringkasan Neraca -->
  <div class="dash-panel" style="padding: 14px 16px;">
    <div class="dash-panel-head" style="margin-bottom: 8px;">
      <div style="display:flex;align-items:center;gap:6px;">
        <h3 class="dash-panel-title" style="font-size: 0.88rem;">Neraca (<?= $tahunBuku ?>)</h3>
        <span class="badge <?= $neracaDash['is_balance'] ? 'badge-success' : 'badge-danger' ?>" style="font-size:0.68rem;padding:2px 7px;">
          <?= $neracaDash['is_balance'] ? 'SEIMBANG' : 'SELISIH' ?>
        </span>
      </div>
      <a href="laporan.php?tab=neraca" style="font-size:0.75rem;font-weight:700;color:#059669;text-decoration:none;">Detail &rarr;</a>
    </div>
    <?php $gt = $neracaDash['group_totals'] ?? ['A1'=>0,'A2'=>0,'B1'=>0,'B2'=>0,'B3'=>0,'B4'=>0]; ?>
    <div style="flex:1;">
      <div class="dash-ner-row"><span>A.1 Aset Lancar</span><strong><?= rupiah($gt['A1']) ?></strong></div>
      <div class="dash-ner-row"><span>A.2 Aset Tetap (Neto)</span><strong><?= rupiah($gt['A2']) ?></strong></div>
      <div class="dash-ner-tot" style="background:#ecfdf5;color:#065f46;">
        <span>Total Aktiva</span><span><?= rupiah($neracaDash['total_aktiva']) ?></span>
      </div>
      <div class="dash-ner-row"><span>B.1 Kewajiban Lancar</span><strong><?= rupiah($gt['B1']) ?></strong></div>
      <div class="dash-ner-row"><span>B.2 Dana</span><strong><?= rupiah($gt['B2']) ?></strong></div>
      <div class="dash-ner-row"><span>B.3 Ekuitas / Modal</span><strong><?= rupiah($gt['B3']) ?></strong></div>
      <div class="dash-ner-row"><span>B.4 SHU</span><strong><?= rupiah($gt['B4']) ?></strong></div>
      <div class="dash-ner-tot" style="background:#eff6ff;color:#1e40af;margin-bottom:0;">
        <span>Total Pasiva</span><span><?= rupiah($neracaDash['total_pasiva']) ?></span>
      </div>
    </div>
  </div>

  <!-- Kolom 2: Pinjaman Macet -->
  <div class="dash-panel" style="padding: 14px 16px;">
    <div class="dash-panel-head" style="margin-bottom: 8px;">
      <div style="display:flex;align-items:center;gap:6px;">
        <h3 class="dash-panel-title" style="font-size: 0.88rem;">Pinjaman Macet</h3>
        <span class="badge <?= count($pinjamanMacet) > 0 ? 'badge-danger' : 'badge-success' ?>" style="font-size:0.68rem;padding:2px 7px;">
          <?= count($pinjamanMacet) ?> Kontrak
        </span>
      </div>
      <a href="pinjaman.php?status=berjalan" style="font-size:0.75rem;font-weight:700;color:#059669;text-decoration:none;">Lihat &rarr;</a>
    </div>
    <?php if (empty($pinjamanMacet)): ?>
      <div style="flex:1;display:flex;align-items:center;justify-content:center;text-align:center;color:#059669;font-size:0.8rem;font-weight:600;padding:24px 8px;">
        Tidak ada pinjaman macet (&ge; 2 bln).
      </div>
    <?php else: ?>
      <div style="font-size:0.73rem;color:#64748b;margin-bottom:6px;">
        Total sisa pokok macet: <strong style="color:#dc2626;"><?= rupiah($totalSisaMacet) ?></strong>
      </div>
      <div class="dash-mini-scroll">
        <?php foreach ($pinjamanMacet as $pm): ?>
          <div class="dash-mini-item">
            <div style="min-width:0;">
              <div style="font-weight:700;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;" title="<?= htmlspecialchars($pm['nama']) ?>"><?= htmlspecialchars($pm['nama']) ?></div>
              <div style="font-size:0.7rem;color:#64748b;"><?= htmlspecialchars($pm['no_pinjaman']) ?> &middot; <span style="color:#dc2626;font-weight:600;"><?= htmlspecialchars($pm['alasan']) ?></span></div>
            </div>
            <div style="text-align:right;font-weight:700;color:#dc2626;white-space:nowrap;">
              <?= nominal($pm['sisa']) ?>
            </div>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>

  <!-- Kolom 3: Simpanan Pendidikan Macet -->
  <div class="dash-panel" style="padding: 14px 16px;">
    <div class="dash-panel-head" style="margin-bottom: 8px;">
      <div style="display:flex;align-items:center;gap:6px;">
        <h3 class="dash-panel-title" style="font-size: 0.88rem;">Simp. Pendidikan Macet</h3>
        <span class="badge <?= count($spMacet) > 0 ? 'badge-warning' : 'badge-success' ?>" style="font-size:0.68rem;padding:2px 7px;">
          <?= count($spMacet) ?> Rekening
        </span>
      </div>
      <a href="simpanan_pendidikan.php" style="font-size:0.75rem;font-weight:700;color:#059669;text-decoration:none;">Lihat &rarr;</a>
    </div>
    <?php if (empty($spMacet)): ?>
      <div style="flex:1;display:flex;align-items:center;justify-content:center;text-align:center;color:#059669;font-size:0.8rem;font-weight:600;padding:24px 8px;">
        Seluruh rekening simpanan pendidikan lancar.
      </div>
    <?php else: ?>
      <div class="dash-mini-scroll">
        <?php foreach ($spMacet as $sm): ?>
          <div class="dash-mini-item">
            <div style="min-width:0;">
              <div style="font-weight:700;color:#0f172a;white-space:nowrap;overflow:hidden;text-overflow:ellipsis;" title="<?= htmlspecialchars($sm['nama']) ?>"><?= htmlspecialchars($sm['nama']) ?></div>
              <div style="font-size:0.7rem;color:#64748b;"><?= htmlspecialchars($sm['no_rekening']) ?> &middot; <?= htmlspecialchars($sm['progres']) ?></div>
            </div>
            <span class="badge badge-warning" style="font-size:0.68rem;white-space:nowrap;"><?= htmlspecialchars($sm['alasan']) ?></span>
          </div>
        <?php endforeach; ?>
      </div>
    <?php endif; ?>
  </div>
</div>

<!-- 4. ROW 4: TRANSAKSI TERBARU -->
<div class="dash-panel" style="padding: 0; overflow: hidden;">
  <div class="dash-panel-head" style="padding: 14px 18px; margin-bottom: 0;">
    <h3 class="dash-panel-title">Transaksi Terbaru</h3>
    <a href="laporan_kas_sp.php" style="font-size: 0.8rem; font-weight: 700; color: #059669; text-decoration: none;">Lihat Semua &rarr;</a>
  </div>
  <div class="table-responsive">
    <table class="dash-tx-table">
      <thead>
        <tr>
          <th style="width: 120px;">Tanggal</th>
          <th>Nama Anggota</th>
          <th style="width: 120px;">ID Anggota</th>
          <th>Jenis Transaksi</th>
          <th style="text-align: right; width: 150px;">Jumlah</th>
          <th style="text-align: center; width: 100px;">Status</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($recentTx)): ?>
          <tr><td colspan="6" style="text-align:center;color:#94a3b8;padding:24px;">Belum ada transaksi tercatat.</td></tr>
        <?php else: ?>
          <?php foreach ($recentTx as $tx):
            $tsTgl = strtotime($tx['tgl'] ?? date('Y-m-d'));
            $tglLbl = date('d', $tsTgl) . ' ' . ($bulanShort[(int)date('n', $tsTgl)] ?? '') . ' ' . date('Y', $tsTgl);
          ?>
            <tr>
              <td style="white-space: nowrap; color: #475569;"><?= $tglLbl ?></td>
              <td style="font-weight: 600; color: #0f172a;"><?= htmlspecialchars($tx['nama'] ?: '-') ?></td>
              <td style="font-weight: 600; color: #475569; white-space: nowrap;"><?= htmlspecialchars($tx['no_anggota'] ?: '-') ?></td>
              <td><?= htmlspecialchars($tx['jenis']) ?></td>
              <td style="text-align: right; font-weight: 700; white-space: nowrap;"><?= rupiah($tx['nominal']) ?></td>
              <td style="text-align: center;"><span class="dash-status-pill">Selesai</span></td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<div id="dashTooltip" class="dash-tooltip"></div>
<script>
document.addEventListener('DOMContentLoaded', function() {
  const tip = document.getElementById('dashTooltip');
  if (!tip) return;
  document.querySelectorAll('.dash-tip-target').forEach(el => {
    el.style.cursor = 'pointer';
    el.addEventListener('mouseenter', function(e) {
      tip.innerHTML = this.getAttribute('data-tip') || '';
      tip.style.display = 'block';
    });
    el.addEventListener('mousemove', function(e) {
      const x = Math.min(window.innerWidth - tip.offsetWidth - 12, e.clientX + 12);
      const y = Math.max(12, e.clientY - tip.offsetHeight - 12);
      tip.style.left = x + 'px';
      tip.style.top  = y + 'px';
    });
    el.addEventListener('mouseleave', function() {
      tip.style.display = 'none';
    });
  });
});
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
