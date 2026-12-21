<?php
require_once '../config/database.php';
require_once '../config/helper.php';

require_admin();

$pageTitle = 'Laporan Kas SP';
$pageSubtitle = 'Buku kas konsolidasi arus kas masuk dan kas keluar dari seluruh transaksi keuangan SP';
$activePage = 'laporan_kas_sp';

$currentUser = current_user();
$driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
$isSqlite = ($driver === 'sqlite');

// Filter Parameters
$tglMulaiRaw = $_GET['tgl_mulai'] ?? date('Y-01-01');
$tglSelesaiRaw = $_GET['tgl_selesai'] ?? date('Y-12-31');
$tglMulai = parse_dmy_to_ymd($tglMulaiRaw);
$tglSelesai = parse_dmy_to_ymd($tglSelesaiRaw);

$filterModul = $_GET['modul'] ?? 'semua'; // semua, potongan, simpanan, simpanan_pendidikan, pinjaman, angsuran, mutasi
$filterArus = $_GET['arus'] ?? 'semua'; // semua, masuk, keluar
$filterMetode = $_GET['metode'] ?? 'semua'; // semua, Langsung, TF, Gaji, TPP

$returnQuery = http_build_query([
    'tgl_mulai'   => $tglMulaiRaw,
    'tgl_selesai' => $tglSelesaiRaw,
    'modul'       => $filterModul,
    'arus'        => $filterArus,
    'metode'      => $filterMetode
]);
$returnUrl = 'laporan_kas_sp.php' . ($returnQuery ? '?' . $returnQuery : '');

function parse_kas_sp_nominal($val) {
    $raw = str_replace(['Rp', '.', ' ', "\xc2\xa0"], '', $val ?? '0');
    $raw = str_replace(',', '.', $raw);
    return (float)$raw;
}

// =========================================================================
// HANDLE POST INPUT TRANSAKSI LANGSUNG DARI LAPORAN KAS SP
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $action = $_POST['action'];
    $petugas = $currentUser['nama_lengkap'] ?? 'Admin';
    $redirectTarget = !empty($_POST['return_url']) ? $_POST['return_url'] : $returnUrl;

    // 1. Input Simpanan Anggota (Setor / Tarik)
    if ($action === 'tambah_simpanan') {
        $anggota_id = (int)($_POST['anggota_id'] ?? 0);
        $jenis_simpanan = $_POST['jenis_simpanan'] ?? 'wajib';
        if (!in_array($jenis_simpanan, ['pokok', 'wajib', 'sukarela'])) $jenis_simpanan = 'wajib';
        $tipe_transaksi = ($_POST['tipe_transaksi'] ?? 'setor') === 'tarik' ? 'tarik' : 'setor';
        $nominal = parse_kas_sp_nominal($_POST['nominal'] ?? '0');
        $tanggal = parse_dmy_to_ymd($_POST['tanggal'] ?? '');
        $keterangan = trim($_POST['keterangan'] ?? '');

        if ($anggota_id > 0 && $nominal > 0) {
            $stmt = $db->prepare("INSERT INTO simpanan (anggota_id, jenis_simpanan, tipe_transaksi, nominal, tanggal, keterangan, petugas) VALUES (?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$anggota_id, $jenis_simpanan, $tipe_transaksi, $nominal, $tanggal, $keterangan, $petugas]);
            set_flash('success', 'Transaksi simpanan sebesar <strong>' . rupiah($nominal) . '</strong> berhasil disimpan!');
        } else {
            set_flash('error', 'Silakan pilih anggota dan masukkan nominal simpanan yang valid.');
        }
        redirect($redirectTarget);
    }

    // 2. Input Setoran / Pengembalian Simpanan Pendidikan
    if ($action === 'bayar_setoran_sp') {
        $spId = (int)($_POST['simpanan_pendidikan_id'] ?? 0);
        $nominal = parse_kas_sp_nominal($_POST['nominal'] ?? '0');
        $tglBayar = parse_dmy_to_ymd($_POST['tanggal_bayar'] ?? '');
        $keterangan = trim($_POST['keterangan'] ?? 'Langsung');
        $catatan = trim($_POST['catatan'] ?? '');

        if ($spId > 0 && $nominal != 0) {
            $stmtSp = $db->prepare("SELECT * FROM simpanan_pendidikan WHERE id = ?");
            $stmtSp->execute([$spId]);
            $sp = $stmtSp->fetch(PDO::FETCH_ASSOC);

            if ($sp) {
                if ($nominal < 0) {
                    $catatanFinal = $catatan !== '' ? $catatan : 'Pengembalian Simpanan Pendidikan';
                    $stmtIns = $db->prepare("INSERT INTO simpanan_pendidikan_setoran (simpanan_pendidikan_id, setoran_ke, nominal, tanggal_bayar, keterangan, petugas, catatan) VALUES (?, 0, ?, ?, ?, ?, ?)");
                    $stmtIns->execute([$spId, $nominal, $tglBayar, $keterangan, $petugas, $catatanFinal]);
                    $db->prepare("UPDATE simpanan_pendidikan SET status = 'selesai' WHERE id = ?")->execute([$spId]);
                    set_flash('success', "Pengembalian / penarikan Simpanan Pendidikan sebesar <strong>" . rupiah(abs($nominal)) . "</strong> untuk rekening {$sp['no_rekening']} berhasil dicatat (Status: Selesai).");
                } else {
                    $stmtCek = $db->prepare("SELECT COUNT(*) FROM simpanan_pendidikan_setoran WHERE simpanan_pendidikan_id = ? AND nominal > 0");
                    $stmtCek->execute([$spId]);
                    $setoranKe = (int)$stmtCek->fetchColumn() + 1;

                    $stmtIns = $db->prepare("INSERT INTO simpanan_pendidikan_setoran (simpanan_pendidikan_id, setoran_ke, nominal, tanggal_bayar, keterangan, petugas, catatan) VALUES (?, ?, ?, ?, ?, ?, ?)");
                    $stmtIns->execute([$spId, $setoranKe, $nominal, $tglBayar, $keterangan, $petugas, $catatan]);

                    if ($setoranKe >= (int)$sp['tenor_bulan']) {
                        $db->prepare("UPDATE simpanan_pendidikan SET status = 'lunas' WHERE id = ?")->execute([$spId]);
                        set_flash('success', "Setoran ke-{$setoranKe} berhasil dicatat! Rekening {$sp['no_rekening']} telah mencapai tenor (Status: Lunas - siap diambil).");
                    } else {
                        set_flash('success', "Setoran ke-{$setoranKe} sebesar <strong>" . rupiah($nominal) . "</strong> untuk rekening {$sp['no_rekening']} berhasil dicatat.");
                    }
                }
            } else {
                set_flash('error', 'Rekening simpanan pendidikan tidak ditemukan.');
            }
        } else {
            set_flash('error', 'Pilih rekening simpanan pendidikan dan masukkan nominal transaksi yang valid (positif untuk setoran, negatif untuk pengambilan).');
        }
        redirect($redirectTarget);
    }

    // 3. Input Simpanan Pendidikan Baru (Pendaftaran Peserta)
    if ($action === 'daftar_peserta_sp') {
        $anggotaId = (int)($_POST['anggota_id'] ?? 0);
        $targetDana = (float)($_POST['target_dana'] ?? 0);
        $tenorBulan = (int)($_POST['tenor_bulan'] ?? 0);
        $tglMulaiSp = parse_dmy_to_ymd($_POST['tanggal_mulai'] ?? date('d/m/Y'));
        $keterangan = trim($_POST['keterangan'] ?? '');

        $setoranBulanan = get_setoran_simpanan_pendidikan($targetDana, $tenorBulan);
        if ($anggotaId > 0 && $targetDana > 0 && $tenorBulan > 0 && $setoranBulanan > 0) {
            $tglJatuhTempo = date('Y-m-d', strtotime("+{$tenorBulan} month", strtotime($tglMulaiSp)));
            $year = date('Y', strtotime($tglMulaiSp));
            $prefix = "SP-PEND-{$year}-";
            $stmtCount = $db->prepare("SELECT COUNT(*) FROM simpanan_pendidikan WHERE no_rekening LIKE ?");
            $stmtCount->execute([$prefix . '%']);
            $nextNum = (int)$stmtCount->fetchColumn() + 1;
            $stmtExists = $db->prepare("SELECT 1 FROM simpanan_pendidikan WHERE no_rekening = ?");
            while (true) {
                $noRekening = $prefix . str_pad($nextNum, 3, '0', STR_PAD_LEFT);
                $stmtExists->execute([$noRekening]);
                if (!$stmtExists->fetchColumn()) break;
                $nextNum++;
            }

            $stmtIns = $db->prepare("INSERT INTO simpanan_pendidikan (no_rekening, anggota_id, target_dana, tenor_bulan, setoran_bulanan, tanggal_mulai, tanggal_jatuh_tempo, status, keterangan) VALUES (?, ?, ?, ?, ?, ?, ?, 'aktif', ?)");
            $stmtIns->execute([$noRekening, $anggotaId, $targetDana, $tenorBulan, $setoranBulanan, $tglMulaiSp, $tglJatuhTempo, $keterangan]);
            set_flash('success', "Pendaftaran Simpanan Pendidikan baru berhasil dibuat dengan No. Rekening <strong>{$noRekening}</strong> (Target: " . rupiah($targetDana) . ", Setoran: " . rupiah($setoranBulanan) . "/bln).");
        } else {
            set_flash('error', 'Harap pilih anggota serta kombinasi target dana dan tenor simpanan pendidikan yang valid.');
        }
        redirect($redirectTarget);
    }

    // 4. Input Pinjaman Baru
    if ($action === 'tambah_pinjaman') {
        $anggota_id = (int)($_POST['anggota_id'] ?? 0);
        $jumlah_pinjaman = parse_kas_sp_nominal($_POST['jumlah_pinjaman'] ?? '0');
        $lama_bulan = (int)($_POST['lama_bulan'] ?? 0);
        $rawBunga = str_replace(',', '.', $_POST['bunga_persen'] ?? '0.8');
        $bunga_persen = (float)$rawBunga;
        if ($bunga_persen <= 0) $bunga_persen = 0.8;
        $asuransi = parse_kas_sp_nominal($_POST['asuransi'] ?? '0');
        $tanggal_pengajuan = parse_dmy_to_ymd($_POST['tanggal_pengajuan'] ?? '');
        $keterangan = trim($_POST['keterangan'] ?? '');

        if ($anggota_id > 0 && $jumlah_pinjaman > 0 && $lama_bulan > 0) {
            $angsuran_pokok = $jumlah_pinjaman / $lama_bulan;
            $angsuran_bunga = $jumlah_pinjaman * ($bunga_persen / 100);
            $total_angsuran_bulanan = $angsuran_pokok + $angsuran_bunga;
            $total_harus_dibayar = $total_angsuran_bulanan * $lama_bulan;

            $nextPinj = (int)$db->query("SELECT COUNT(*) FROM pinjaman")->fetchColumn() + 1;
            $stmtPinjExists = $db->prepare("SELECT 1 FROM pinjaman WHERE no_pinjaman = ?");
            while (true) {
                $no_pinjaman = 'PINJ-' . date('Y', strtotime($tanggal_pengajuan)) . '-' . str_pad($nextPinj, 3, '0', STR_PAD_LEFT);
                $stmtPinjExists->execute([$no_pinjaman]);
                if (!$stmtPinjExists->fetchColumn()) break;
                $nextPinj++;
            }

            $stmt = $db->prepare("INSERT INTO pinjaman (no_pinjaman, anggota_id, jumlah_pinjaman, bunga_persen, lama_bulan, angsuran_pokok, angsuran_bunga, total_angsuran_bulanan, total_harus_dibayar, tanggal_pengajuan, tanggal_pencairan, status, keterangan, asuransi) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'berjalan', ?, ?)");
            $stmt->execute([$no_pinjaman, $anggota_id, $jumlah_pinjaman, $bunga_persen, $lama_bulan, $angsuran_pokok, $angsuran_bunga, $total_angsuran_bulanan, $total_harus_dibayar, $tanggal_pengajuan, $tanggal_pengajuan, $keterangan, $asuransi]);
            set_flash('success', "Pinjaman <strong>{$no_pinjaman}</strong> sebesar " . rupiah($jumlah_pinjaman) . " berhasil diterbitkan!");
        } else {
            set_flash('error', 'Silakan lengkapi anggota, plafon, dan tenor pinjaman dengan benar.');
        }
        redirect($redirectTarget);
    }

    // 5. Input Pembayaran Angsuran Pinjaman
    if ($action === 'bayar_angsuran') {
        $pinjaman_id = (int)($_POST['pinjaman_id'] ?? 0);
        $angsuran_ke = (int)($_POST['angsuran_ke'] ?? 1);
        $angsuran_pokok = parse_kas_sp_nominal($_POST['angsuran_pokok'] ?? '0');
        $angsuran_bunga = parse_kas_sp_nominal($_POST['angsuran_bunga'] ?? '0');
        $jumlah_bayar = parse_kas_sp_nominal($_POST['jumlah_bayar'] ?? '0');
        if ($jumlah_bayar <= 0) $jumlah_bayar = $angsuran_pokok + $angsuran_bunga;
        $tanggal_bayar = parse_dmy_to_ymd($_POST['tanggal_bayar'] ?? '');
        $keterangan = trim($_POST['keterangan'] ?? '');

        if ($pinjaman_id > 0 && $jumlah_bayar > 0) {
            $stmt = $db->prepare("INSERT INTO angsuran (pinjaman_id, angsuran_ke, jumlah_bayar, angsuran_pokok, angsuran_bunga, denda, tanggal_bayar, petugas, keterangan) VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?)");
            $stmt->execute([$pinjaman_id, $angsuran_ke, $jumlah_bayar, $angsuran_pokok, $angsuran_bunga, $tanggal_bayar, $petugas, $keterangan]);

            $stmtCheck = $db->prepare("SELECT p.total_harus_dibayar, COALESCE(SUM(a.jumlah_bayar), 0) AS total_dibayar FROM pinjaman p LEFT JOIN angsuran a ON p.id = a.pinjaman_id WHERE p.id = ? GROUP BY p.id");
            $stmtCheck->execute([$pinjaman_id]);
            $checkData = $stmtCheck->fetch();

            if ($checkData && (float)$checkData['total_dibayar'] >= (float)$checkData['total_harus_dibayar']) {
                $db->prepare("UPDATE pinjaman SET status = 'lunas' WHERE id = ?")->execute([$pinjaman_id]);
                set_flash('success', "Pembayaran angsuran ke-{$angsuran_ke} berhasil disimpan. Pinjaman dinyatakan LUNAS!");
            } else {
                set_flash('success', "Pembayaran angsuran ke-{$angsuran_ke} sebesar <strong>" . rupiah($jumlah_bayar) . "</strong> berhasil dicatat.");
            }
        } else {
            set_flash('error', 'Silakan pilih pinjaman berjalan dan periksa nominal pembayaran.');
        }
        redirect($redirectTarget);
    }
}

// Data referensi untuk ke-5 modal input transaksi
$daftarAnggota = $db->query("SELECT id, no_anggota, nama, pekerjaan FROM anggota WHERE status = 'aktif' ORDER BY nama ASC")->fetchAll(PDO::FETCH_ASSOC);
$daftarSpAktif = $db->query("
    SELECT sp.*, a.nama AS nama_anggota, a.no_anggota,
           COALESCE(SUM(CASE WHEN sps.nominal > 0 THEN 1 ELSE 0 END), 0) AS total_setoran_kali
    FROM simpanan_pendidikan sp
    JOIN anggota a ON sp.anggota_id = a.id
    LEFT JOIN simpanan_pendidikan_setoran sps ON sp.id = sps.simpanan_pendidikan_id
    WHERE sp.status IN ('aktif', 'lunas')
    GROUP BY sp.id
    ORDER BY a.nama ASC, sp.id DESC
")->fetchAll(PDO::FETCH_ASSOC);
$pinjamanBerjalan = $db->query("
    SELECT p.*, a.nama AS nama_anggota, a.no_anggota,
           COALESCE(SUM(ag.jumlah_bayar), 0) AS total_dibayar,
           COALESCE(SUM(ag.angsuran_pokok), 0) AS pokok_dibayar,
           COUNT(ag.id) AS kali_angsuran
    FROM pinjaman p
    JOIN anggota a ON p.anggota_id = a.id
    LEFT JOIN angsuran ag ON p.id = ag.pinjaman_id
    WHERE p.status = 'berjalan'
    GROUP BY p.id
    ORDER BY a.nama ASC, p.id DESC
")->fetchAll(PDO::FETCH_ASSOC);
$matriksSp = get_matriks_simpanan_pendidikan();

// String Concatenation Helpers for cross-database compatibility (SQLite & MySQL)
if ($isSqlite) {
    $cSimp = "'SIMP-' || s.id";
    $cJenisSimp = "'Simpanan ' || s.jenis_simpanan";
    $cSpBln = "'Simpanan Pendidikan (Bln ke-' || sps.setoran_ke || ')'";
    $cSpKet = "sps.keterangan || CASE WHEN sps.catatan != '' AND sps.catatan IS NOT NULL THEN ' - ' || sps.catatan ELSE '' END";
    $cPinjKet = "'Pencairan Pinjaman Tenor ' || p.lama_bulan || ' Bln' || CASE WHEN p.keterangan != '' AND p.keterangan IS NOT NULL THEN ' - ' || p.keterangan ELSE '' END";
    $cAngsJenis = "'Angsuran Pinjaman (Ke-' || ag.angsuran_ke || ')'";
    $cAngsKet = "ag.keterangan || ' (Pokok: ' || ROUND(ag.angsuran_pokok) || ', Bunga: ' || ROUND(ag.angsuran_bunga) || ')'";
} else {
    $cSimp = "CONCAT('SIMP-', s.id)";
    $cJenisSimp = "CONCAT('Simpanan ', s.jenis_simpanan)";
    $cSpBln = "CONCAT('Simpanan Pendidikan (Bln ke-', sps.setoran_ke, ')')";
    $cSpKet = "CONCAT(sps.keterangan, IF(sps.catatan != '' AND sps.catatan IS NOT NULL, CONCAT(' - ', sps.catatan), ''))";
    $cPinjKet = "CONCAT('Pencairan Pinjaman Tenor ', p.lama_bulan, ' Bln', IF(p.keterangan != '' AND p.keterangan IS NOT NULL, CONCAT(' - ', p.keterangan), ''))";
    $cAngsJenis = "CONCAT('Angsuran Pinjaman (Ke-', ag.angsuran_ke, ')')";
    $cAngsKet = "CONCAT(ag.keterangan, ' (Pokok: ', ROUND(ag.angsuran_pokok), ', Bunga: ', ROUND(ag.angsuran_bunga), ')')";
}

// Master Unified SP Query
$masterSql = "
    -- 1. Transaksi Simpanan Anggota (Pokok, Wajib, Sukarela)
    SELECT 
        s.tanggal as tanggal,
        s.created_at as created_at,
        $cSimp as no_transaksi,
        CASE 
            WHEN s.jenis_simpanan = 'pokok' THEN 'Simpanan Pokok'
            WHEN s.jenis_simpanan = 'wajib' THEN 'Simpanan Wajib'
            WHEN s.jenis_simpanan = 'sukarela' AND s.tipe_transaksi = 'setor' THEN 'Simpanan Sukarela'
            WHEN s.jenis_simpanan = 'sukarela' AND s.tipe_transaksi = 'tarik' THEN 'Penarikan Sukarela'
            ELSE $cJenisSimp
        END as jenis_transaksi,
        'simpanan' as modul,
        s.jenis_simpanan as sub_jenis,
        COALESCE(a.nama, 'Anggota Non-Aktif / Terhapus') as nama_anggota,
        COALESCE(a.no_anggota, '-') as no_anggota,
        s.keterangan as metode_raw,
        s.keterangan as metode_ket,
        s.petugas as petugas,
        CASE WHEN s.tipe_transaksi = 'setor' THEN s.nominal ELSE 0 END as kas_masuk,
        CASE WHEN s.tipe_transaksi = 'tarik' THEN s.nominal ELSE 0 END as kas_keluar
    FROM simpanan s
    LEFT JOIN anggota a ON s.anggota_id = a.id

    UNION ALL

    -- 2. Transaksi Simpanan Pendidikan
    SELECT 
        sps.tanggal_bayar as tanggal,
        sps.created_at as created_at,
        COALESCE(sp.no_rekening, 'SP-PEND') as no_transaksi,
        CASE WHEN sps.nominal < 0 THEN 'Pengembalian Simpanan Pendidikan' ELSE $cSpBln END as jenis_transaksi,
        'simpanan_pendidikan' as modul,
        'pendidikan' as sub_jenis,
        COALESCE(a.nama, 'Anggota Non-Aktif / Terhapus') as nama_anggota,
        COALESCE(a.no_anggota, '-') as no_anggota,
        sps.keterangan as metode_raw,
        $cSpKet as metode_ket,
        sps.petugas as petugas,
        CASE WHEN sps.nominal >= 0 THEN sps.nominal ELSE 0 END as kas_masuk,
        CASE WHEN sps.nominal < 0 THEN ABS(sps.nominal) ELSE 0 END as kas_keluar
    FROM simpanan_pendidikan_setoran sps
    LEFT JOIN simpanan_pendidikan sp ON sps.simpanan_pendidikan_id = sp.id
    LEFT JOIN anggota a ON sp.anggota_id = a.id

    UNION ALL

    -- 3. Transaksi Pencairan Pinjaman Anggota
    SELECT 
        COALESCE(p.tanggal_pencairan, p.tanggal_pengajuan) as tanggal,
        p.created_at as created_at,
        p.no_pinjaman as no_transaksi,
        'Pencairan Pinjaman' as jenis_transaksi,
        'pinjaman' as modul,
        'pencairan' as sub_jenis,
        COALESCE(a.nama, 'Anggota Non-Aktif / Terhapus') as nama_anggota,
        COALESCE(a.no_anggota, '-') as no_anggota,
        'Tunai' as metode_raw,
        $cPinjKet as metode_ket,
        'Admin' as petugas,
        0 as kas_masuk,
        p.jumlah_pinjaman as kas_keluar
    FROM pinjaman p
    LEFT JOIN anggota a ON p.anggota_id = a.id
    WHERE LOWER(COALESCE(p.status, 'berjalan')) IN ('berjalan', 'lunas', 'disetujui')

    UNION ALL

    -- 4. Transaksi Premi Asuransi Pinjaman (jika asuransi > 0)
    SELECT 
        COALESCE(p.tanggal_pencairan, p.tanggal_pengajuan) as tanggal,
        p.created_at as created_at,
        p.no_pinjaman as no_transaksi,
        'Premi Asuransi Pinjaman' as jenis_transaksi,
        'pinjaman' as modul,
        'asuransi' as sub_jenis,
        COALESCE(a.nama, 'Anggota Non-Aktif / Terhapus') as nama_anggota,
        COALESCE(a.no_anggota, '-') as no_anggota,
        'Kasir' as metode_raw,
        'Penerimaan Premi Asuransi Pinjaman Anggota' as metode_ket,
        'Admin' as petugas,
        p.asuransi as kas_masuk,
        0 as kas_keluar
    FROM pinjaman p
    LEFT JOIN anggota a ON p.anggota_id = a.id
    WHERE LOWER(COALESCE(p.status, 'berjalan')) IN ('berjalan', 'lunas', 'disetujui') AND p.asuransi > 0

    UNION ALL

    -- 5. Transaksi Pembayaran Angsuran Pinjaman
    SELECT 
        ag.tanggal_bayar as tanggal,
        ag.created_at as created_at,
        COALESCE(p.no_pinjaman, 'PINJ') as no_transaksi,
        $cAngsJenis as jenis_transaksi,
        'angsuran' as modul,
        'angsuran' as sub_jenis,
        COALESCE(a.nama, 'Anggota Non-Aktif / Terhapus') as nama_anggota,
        COALESCE(a.no_anggota, '-') as no_anggota,
        ag.keterangan as metode_raw,
        $cAngsKet as metode_ket,
        ag.petugas as petugas,
        ag.jumlah_bayar as kas_masuk,
        0 as kas_keluar
    FROM angsuran ag
    LEFT JOIN pinjaman p ON ag.pinjaman_id = p.id
    LEFT JOIN anggota a ON p.anggota_id = a.id

    UNION ALL

    -- 6. Transaksi Mutasi Antar Kas Masuk/Keluar SP
    SELECT 
        bk.tanggal as tanggal,
        bk.created_at as created_at,
        bk.no_bukti as no_transaksi,
        bk.kategori as jenis_transaksi,
        'mutasi' as modul,
        'mutasi' as sub_jenis,
        'Kas Koperasi' as nama_anggota,
        'KAS-SP' as no_anggota,
        'Mutasi' as metode_raw,
        bk.keterangan as metode_ket,
        bk.petugas as petugas,
        bk.kas_masuk as kas_masuk,
        bk.kas_keluar as kas_keluar
    FROM buku_kas bk
    WHERE bk.tipe_kas = 'kas_sp'

    ORDER BY tanggal ASC, created_at ASC
";

// Ambil Semua Transaksi SP
$allRowsRaw = $db->query($masterSql)->fetchAll(PDO::FETCH_ASSOC);

// Konsolidasi Transaksi Potongan (Gaji / TPP) berdasarkan Keterangan yang Sama
$processedRows = [];
$groupPotongan = [];
$potonganDetailStore = [];

foreach ($allRowsRaw as $r) {
    $tgl = $r['tanggal'];
    $modul = $r['modul'];
    $masuk = (float)$r['kas_masuk'];
    $rawKet = trim($r['metode_raw'] ?? '');
    $ketLower = strtolower($rawKet);

    $isEligibleModul = in_array($modul, ['simpanan', 'simpanan_pendidikan', 'angsuran']);
    $isPotongan = $isEligibleModul && $masuk > 0 && (strpos($ketLower, 'gaji') !== false || strpos($ketLower, 'tpp') !== false);

    if ($isPotongan) {
        $groupKey = $ketLower;
        if (!isset($groupPotongan[$groupKey])) {
            $groupPotongan[$groupKey] = [
                'tanggal'    => $tgl,
                'created_at' => $r['created_at'] ?? ($tgl . ' 00:00:00'),
                'ket_asli'   => $rawKet,
                'kas_masuk'  => 0,
                'count'      => 0,
                'breakdown'  => [
                    'simpanan' => 0,
                    'simpanan_pendidikan' => 0,
                    'angsuran' => 0
                ],
                'items'      => []
            ];
        } else {
            // Pastikan tanggal menggunakan tanggal awal input pertama
            if (strcmp($tgl, $groupPotongan[$groupKey]['tanggal']) < 0) {
                $groupPotongan[$groupKey]['tanggal'] = $tgl;
                $groupPotongan[$groupKey]['created_at'] = $r['created_at'] ?? ($tgl . ' 00:00:00');
            }
        }

        $groupPotongan[$groupKey]['kas_masuk'] += $masuk;
        $groupPotongan[$groupKey]['count']++;
        $groupPotongan[$groupKey]['breakdown'][$modul] += $masuk;
        $groupPotongan[$groupKey]['items'][] = [
            'tanggal'         => tgl_dmy($tgl),
            'no_transaksi'    => $r['no_transaksi'],
            'jenis_transaksi' => $r['jenis_transaksi'],
            'nama_anggota'    => $r['nama_anggota'],
            'no_anggota'      => $r['no_anggota'],
            'nominal'         => nominal($masuk),
            'keterangan'      => $r['metode_ket']
        ];
        continue;
    }

    $processedRows[] = $r;
}

// Urutkan kelompok potongan berdasarkan tanggal awal input pertama
uasort($groupPotongan, function($a, $b) {
    $cmp = strcmp($a['tanggal'], $b['tanggal']);
    if ($cmp !== 0) return $cmp;
    return strcmp($a['created_at'] ?? '', $b['created_at'] ?? '');
});

// Tambahkan setiap kelompok potongan sebagai satu baris ringkasan di Laporan Kas SP
$potSeq = 1;
foreach ($groupPotongan as $grp) {
    $tglAwal = $grp['tanggal'];
    $noBuktiPot = 'POT-' . date('Ymd', strtotime($tglAwal)) . '-' . str_pad($potSeq, 2, '0', STR_PAD_LEFT);
    $potKey = 'pot_' . $potSeq;
    $potSeq++;

    $processedRows[] = [
        'tanggal'         => $tglAwal,
        'created_at'      => $grp['created_at'],
        'no_transaksi'    => $noBuktiPot,
        'jenis_transaksi' => 'Potongan',
        'modul'           => 'potongan',
        'sub_jenis'       => 'potongan',
        'nama_anggota'    => 'Lihat Rincian',
        'no_anggota'      => $grp['count'] . ' transaksi',
        'metode_raw'      => $grp['ket_asli'],
        'metode_ket'      => $grp['ket_asli'],
        'petugas'         => 'Admin',
        'kas_masuk'       => $grp['kas_masuk'],
        'kas_keluar'      => 0,
        'potongan_key'    => $potKey,
        'breakdown'       => $grp['breakdown']
    ];

    $potonganDetailStore[$potKey] = [
        'no_bukti'   => $noBuktiPot,
        'tanggal'    => tgl_dmy($tglAwal),
        'keterangan' => $grp['ket_asli'],
        'total'      => rupiah($grp['kas_masuk']),
        'items'      => $grp['items']
    ];
}

// Urutkan kembali seluruh baris berdasarkan tanggal ASC, created_at ASC
usort($processedRows, function($a, $b) {
    $cmp = strcmp($a['tanggal'], $b['tanggal']);
    if ($cmp !== 0) return $cmp;
    return strcmp($a['created_at'] ?? '', $b['created_at'] ?? '');
});

$allRows = $processedRows;

// Hitung Saldo Awal Kas SP sebelum $tglMulai dari baris yang sudah dikonsolidasi
$saldoAwalPeriode = 0;
foreach ($allRows as $r) {
    if ($r['tanggal'] < $tglMulai) {
        $saldoAwalPeriode += ((float)$r['kas_masuk'] - (float)$r['kas_keluar']);
    }
}

// Filter data di level PHP sesuai parameter
$filteredData = [];
$totalMasukPeriode = 0;
$totalKeluarPeriode = 0;

// Breakdown Akumulasi Total Keseluruhan (Sepanjang Waktu)
$allTimeMasuk = 0;
$allTimeKeluar = 0;

// Breakdown Kategori Periode
$katMasukSimpanan = 0;
$katMasukPendidikan = 0;
$katMasukAngsuran = 0;
$katMasukAsuransi = 0;
$katKeluarPinjaman = 0;
$katKeluarTarikSimpanan = 0;

$runningSaldo = $saldoAwalPeriode;

foreach ($allRows as $r) {
    $tgl = $r['tanggal'];
    $masuk = (float)$r['kas_masuk'];
    $keluar = (float)$r['kas_keluar'];

    $allTimeMasuk += $masuk;
    $allTimeKeluar += $keluar;

    // Cek apakah masuk dalam filter tanggal
    if ($tgl >= $tglMulai && $tgl <= $tglSelesai) {
        // Cek filter Modul
        if ($filterModul !== 'semua' && $r['modul'] !== $filterModul) {
            continue;
        }

        // Cek filter Arus Kas
        if ($filterArus === 'masuk' && $masuk <= 0) continue;
        if ($filterArus === 'keluar' && $keluar <= 0) continue;

        // Cek filter Metode
        if ($filterMetode !== 'semua') {
            $metodeStr = strtoupper($r['metode_raw'] . ' ' . $r['metode_ket']);
            if (strpos($metodeStr, strtoupper($filterMetode)) === false) {
                continue;
            }
        }

        $runningSaldo += ($masuk - $keluar);
        $r['saldo_kumulatif'] = $runningSaldo;

        $totalMasukPeriode += $masuk;
        $totalKeluarPeriode += $keluar;

        // Breakdown stats
        if ($r['modul'] === 'potongan' && !empty($r['breakdown'])) {
            $katMasukSimpanan += (float)($r['breakdown']['simpanan'] ?? 0);
            $katMasukPendidikan += (float)($r['breakdown']['simpanan_pendidikan'] ?? 0);
            $katMasukAngsuran += (float)($r['breakdown']['angsuran'] ?? 0);
        }
        if ($r['modul'] === 'simpanan' && $masuk > 0) $katMasukSimpanan += $masuk;
        if ($r['modul'] === 'simpanan_pendidikan') {
            if ($masuk > 0) $katMasukPendidikan += $masuk;
            if ($keluar > 0) $katKeluarTarikSimpanan += $keluar;
        }
        if ($r['modul'] === 'angsuran') $katMasukAngsuran += $masuk;
        if ($r['sub_jenis'] === 'asuransi') $katMasukAsuransi += $masuk;
        if ($r['modul'] === 'pinjaman' && $keluar > 0) $katKeluarPinjaman += $keluar;
        if ($r['sub_jenis'] === 'sukarela' && $keluar > 0) $katKeluarTarikSimpanan += $keluar;

        $filteredData[] = $r;
    }
}

$saldoAkhirPeriode = $saldoAwalPeriode + $totalMasukPeriode - $totalKeluarPeriode;
$saldoKasSpSaatIni = $allTimeMasuk - $allTimeKeluar;

// Handle Export CSV
if (isset($_GET['export']) && $_GET['export'] === 'csv') {
    if (ob_get_level()) {
        ob_end_clean();
    }
    ini_set('display_errors', '0');
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename=Laporan_Kas_SP_' . date('Ymd_His') . '.csv');
    $out = fopen('php://output', 'w');
    fputs($out, "\xEF\xBB\xBF"); // BOM UTF-8
    fputcsv($out, ['LAPORAN BUKU KAS TRANSAKSI KEUANGAN SP - KOPERASI GATRA TEKNIKA'], ';', '"', '\\');
    fputcsv($out, ['Periode: ' . tgl_dmy($tglMulai) . ' s/d ' . tgl_dmy($tglSelesai)], ';', '"', '\\');
    fputcsv($out, ['Tanggal Unduh: ' . tgl_indo(date('Y-m-d'), true)], ';', '"', '\\');
    fputcsv($out, [], ';', '"', '\\');
    fputcsv($out, [
        'No',
        'Tanggal',
        'No. Referensi',
        'Sumber Transaksi',
        'No. Anggota',
        'Nama Anggota',
        'Metode & Keterangan',
        'Kas Masuk',
        'Kas Keluar',
        'Saldo Kas Kumulatif (Rp)'
    ], ';', '"', '\\');

    $no = 1;
    foreach ($filteredData as $item) {
        fputcsv($out, [
            $no++,
            tgl_dmy($item['tanggal']),
            $item['no_transaksi'],
            $item['jenis_transaksi'],
            $item['no_anggota'],
            $item['nama_anggota'],
            $item['metode_ket'],
            $item['kas_masuk'],
            $item['kas_keluar'],
            $item['saldo_kumulatif']
        ], ';', '"', '\\');
    }

    fputcsv($out, [], ';', '"', '\\');
    fputcsv($out, ['', '', '', 'TOTAL PERIODE', '', '', '', $totalMasukPeriode, $totalKeluarPeriode, $saldoAkhirPeriode], ';', '"', '\\');
    fclose($out);
    exit;
}

include 'header.php';
?>

<!-- Header Laporan & Action Buttons -->
<div class="row" style="margin-bottom: 24px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 14px;">
  <div>
    <h2 style="font-size: 1.45rem; font-weight: 800; color: var(--secondary); margin-bottom: 4px;">
      Laporan Kas Simpan Pinjam (Kas SP)
    </h2>
    <p style="color: var(--text-muted); font-size: 0.9rem; margin: 0;">
      Konsolidasi otomatis seluruh penerimaan & pengeluaran kas dari modul Transaksi Keuangan SP.
    </p>
  </div>
  <div style="display: flex; gap: 10px; flex-wrap: wrap;">
    <a href="laporan_kas_sp.php?tgl_mulai=<?= urlencode($tglMulai) ?>&tgl_selesai=<?= urlencode($tglSelesai) ?>&modul=<?= urlencode($filterModul) ?>&arus=<?= urlencode($filterArus) ?>&metode=<?= urlencode($filterMetode) ?>&export=csv" 
       class="btn btn-secondary" style="border: 1px solid #cbd5e1; background: #ffffff;">
      <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
      Unduh Excel (CSV)
    </a>
    <button type="button" class="btn btn-primary" onclick="window.print()">
      <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
      Cetak / Simpan PDF
    </button>
  </div>
</div>

<!-- Print-Only Header Resmi Koperasi -->
<div class="print-header">
  <h2 style="font-size: 1.4rem; font-weight: 800; margin-bottom: 2px;">KOPERASI SIMPAN PINJAM GATRA TEKNIKA</h2>
  <p style="font-size: 0.88rem; margin-bottom: 4px;">Jl. By Pass Sunyaragi No. 45, Cirebon, Jawa Barat &bull; Telp: (0231) 482910</p>
  <div style="border-bottom: 2px solid #0f172a; margin: 12px 0;"></div>
  <p style="font-size: 1.05rem; font-weight: 800; text-transform: uppercase; margin: 4px 0;">BUKU LAPORAN KAS TRANSAKSI KEUANGAN SP</p>
  <p style="font-size: 0.85rem; color: #334155;">
    Periode Pembukuan: <strong><?= tgl_dmy($tglMulai) ?></strong> s/d <strong><?= tgl_dmy($tglSelesai) ?></strong> &bull; Dicetak: <?= tgl_indo(date('Y-m-d'), true) ?>
  </p>
</div>

<!-- Card Filter Parameter (No-Print) -->
<div class="card no-print" style="margin-bottom: 14px;">
  <div class="card-header" style="padding: 14px 20px;">
    <h3 style="font-size: 1rem; font-weight: 700; margin: 0; display: flex; align-items: center; gap: 8px;">
      <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z"/></svg>
      Filter Parameter Kas SP
    </h3>
    <div style="display: flex; gap: 6px; flex-wrap: wrap;">
      <a href="laporan_kas_sp.php?tgl_mulai=<?= date('Y-m-01') ?>&tgl_selesai=<?= date('Y-m-t') ?>" class="btn btn-secondary btn-sm" style="font-size: 0.78rem;">Bulan Ini</a>
      <a href="laporan_kas_sp.php?tgl_mulai=<?= date('Y-01-01') ?>&tgl_selesai=<?= date('Y-12-31') ?>" class="btn btn-secondary btn-sm" style="font-size: 0.78rem;">Tahun <?= date('Y') ?></a>
      <a href="laporan_kas_sp.php?tgl_mulai=2020-01-01&tgl_selesai=<?= date('Y-12-31') ?>" class="btn btn-secondary btn-sm" style="font-size: 0.78rem;">Semua Waktu</a>
      <a href="laporan_kas_sp.php" class="btn btn-secondary btn-sm" style="font-size: 0.78rem;">Reset</a>
    </div>
  </div>

  <form method="GET" action="laporan_kas_sp.php" style="padding: 16px 20px;">
    <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(180px, 1fr)); gap: 14px; align-items: end;">
      
      <!-- Dari Tanggal -->
      <div class="form-group" style="margin: 0;">
        <label class="form-label" style="font-size: 0.8rem; margin-bottom: 4px;">Dari Tanggal:</label>
        <div class="input-date-dmy" style="position: relative; display: flex; align-items: center;">
          <input type="text" name="tgl_mulai" class="form-control date-dmy-input" value="<?= tgl_dmy($tglMulai) ?>" placeholder="dd/mm/yyyy" maxlength="10" oninput="formatDmyInput(this)" style="padding-right: 36px; font-size: 0.86rem;">
          <button type="button" class="btn-date-picker" tabindex="-1" onclick="triggerDatePicker(this)" style="position: absolute; right: 2px; background: none; border: none; padding: 6px 8px; cursor: pointer; color: var(--text-muted);" title="Buka Kalender">
            <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
          </button>
          <input type="date" class="native-date-hidden" tabindex="-1" value="<?= $tglMulai ?>" onchange="syncNativeToDmy(this)" style="position: absolute; right: 0; bottom: 0; width: 0; height: 0; opacity: 0; border: none; pointer-events: none;">
        </div>
      </div>

      <!-- Sampai Tanggal -->
      <div class="form-group" style="margin: 0;">
        <label class="form-label" style="font-size: 0.8rem; margin-bottom: 4px;">Sampai Tanggal:</label>
        <div class="input-date-dmy" style="position: relative; display: flex; align-items: center;">
          <input type="text" name="tgl_selesai" class="form-control date-dmy-input" value="<?= tgl_dmy($tglSelesai) ?>" placeholder="dd/mm/yyyy" maxlength="10" oninput="formatDmyInput(this)" style="padding-right: 36px; font-size: 0.86rem;">
          <button type="button" class="btn-date-picker" tabindex="-1" onclick="triggerDatePicker(this)" style="position: absolute; right: 2px; background: none; border: none; padding: 6px 8px; cursor: pointer; color: var(--text-muted);" title="Buka Kalender">
            <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
          </button>
          <input type="date" class="native-date-hidden" tabindex="-1" value="<?= $tglSelesai ?>" onchange="syncNativeToDmy(this)" style="position: absolute; right: 0; bottom: 0; width: 0; height: 0; opacity: 0; border: none; pointer-events: none;">
        </div>
      </div>

      <!-- Modul / Sumber -->
      <div class="form-group" style="margin: 0;">
        <label class="form-label" style="font-size: 0.8rem; margin-bottom: 4px;">Sumber Transaksi SP:</label>
        <select name="modul" class="form-select" style="font-size: 0.86rem; padding: 8px 12px;">
          <option value="semua" <?= $filterModul === 'semua' ? 'selected' : '' ?>>Semua Modul SP</option>
          <option value="potongan" <?= $filterModul === 'potongan' ? 'selected' : '' ?>>Potongan (Gaji & TPP)</option>
          <option value="simpanan" <?= $filterModul === 'simpanan' ? 'selected' : '' ?>>Simpanan Anggota</option>
          <option value="simpanan_pendidikan" <?= $filterModul === 'simpanan_pendidikan' ? 'selected' : '' ?>>Simpanan Pendidikan</option>
          <option value="pinjaman" <?= $filterModul === 'pinjaman' ? 'selected' : '' ?>>Pencairan Pinjaman</option>
          <option value="angsuran" <?= $filterModul === 'angsuran' ? 'selected' : '' ?>>Bayar Angsuran</option>
          <option value="mutasi" <?= $filterModul === 'mutasi' ? 'selected' : '' ?>>Mutasi Antar Kas</option>
        </select>
      </div>

      <!-- Arus Kas -->
      <div class="form-group" style="margin: 0;">
        <label class="form-label" style="font-size: 0.8rem; margin-bottom: 4px;">Arus Kas:</label>
        <select name="arus" class="form-select" style="font-size: 0.86rem; padding: 8px 12px;">
          <option value="semua" <?= $filterArus === 'semua' ? 'selected' : '' ?>>Semua (Masuk & Keluar)</option>
          <option value="masuk" <?= $filterArus === 'masuk' ? 'selected' : '' ?>>Kas Masuk Saja</option>
          <option value="keluar" <?= $filterArus === 'keluar' ? 'selected' : '' ?>>Kas Keluar Saja</option>
        </select>
      </div>

      <!-- Metode Pembayaran -->
      <div class="form-group" style="margin: 0;">
        <label class="form-label" style="font-size: 0.8rem; margin-bottom: 4px;">Metode Pembayaran:</label>
        <select name="metode" class="form-select" style="font-size: 0.86rem; padding: 8px 12px;">
          <option value="semua" <?= $filterMetode === 'semua' ? 'selected' : '' ?>>Semua Metode</option>
          <option value="Langsung" <?= $filterMetode === 'Langsung' ? 'selected' : '' ?>>Langsung / Tunai</option>
          <option value="TF" <?= $filterMetode === 'TF' ? 'selected' : '' ?>>TF (Transfer)</option>
          <option value="Gaji" <?= $filterMetode === 'Gaji' ? 'selected' : '' ?>>Gaji (Potong Gaji)</option>
          <option value="TPP" <?= $filterMetode === 'TPP' ? 'selected' : '' ?>>TPP (Potong TPP)</option>
        </select>
      </div>

      <!-- Tombol Submit Filter -->
      <div style="margin: 0;">
        <button type="submit" class="btn btn-primary" style="width: 100%; padding: 9px 16px; font-size: 0.88rem;">
          <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
          Terapkan Filter
        </button>
      </div>

    </div>
  </form>
</div>

<!-- Baris Tombol Input Cepat Transaksi SP (1 Baris di Bawah Filter) -->
<style>
.kas-sp-quick-actions {
  display: grid;
  grid-template-columns: repeat(5, minmax(0, 1fr));
  gap: 10px;
  margin-bottom: 20px;
}
.kas-sp-quick-actions .btn {
  width: 100%;
  justify-content: center;
  padding: 9px 10px;
  font-size: 0.81rem;
  font-weight: 700;
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}
@media (max-width: 1180px) {
  .kas-sp-quick-actions {
    grid-template-columns: repeat(auto-fit, minmax(195px, 1fr));
  }
}
</style>
<div class="kas-sp-quick-actions no-print">
  <button type="button" class="btn btn-primary" onclick="openModal('modalKasSimpanan')">
    <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="flex-shrink:0;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
    <span>Input Simpanan</span>
  </button>

  <button type="button" class="btn btn-secondary" style="border: 1px solid #bfdbfe; background: #eff6ff; color: #1e40af;" onclick="openModal('modalKasSetoranPendidikan')">
    <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="flex-shrink:0;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 8c-1.657 0-3 .895-3 2s1.343 2 3 2 3 .895 3 2-1.343 2-3 2m0-8c1.11 0 2.08.402 2.599 1M12 8V7m0 1v8m0 0v1m0-1c-1.11 0-2.08-.402-2.599-1M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
    <span>Input Simpanan Pendidikan</span>
  </button>

  <button type="button" class="btn btn-secondary" style="border: 1px solid #99f6e4; background: #f0fdfa; color: #0f766e;" onclick="openModal('modalKasDaftarPendidikan'); updateKasSpDaftarKalkulasi();">
    <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="flex-shrink:0;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 14l9-5-9-5-9 5 9 5zm0 0l6.16-3.422a12.083 12.083 0 01.665 6.479A11.952 11.952 0 0012 20.055a11.952 11.952 0 00-6.824-2.998 12.078 12.078 0 01.665-6.479L12 14z"/></svg>
    <span>Input Simpanan Pendidikan Baru</span>
  </button>

  <button type="button" class="btn btn-secondary" style="border: 1px solid #fde68a; background: #fffbeb; color: #92400e;" onclick="openModal('modalKasPinjamanBaru'); updateKasLoanEstimasi();">
    <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="flex-shrink:0;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
    <span>Input Pinjaman Baru</span>
  </button>

  <button type="button" class="btn btn-secondary" style="border: 1px solid #ddd6fe; background: #f5f3ff; color: #5b21b6;" onclick="openModal('modalKasBayarAngsuran')">
    <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="flex-shrink:0;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"/></svg>
    <span>Input Pembayaran Angsuran</span>
  </button>
</div>

<!-- Main Table: Buku Kas Transaksi Keuangan SP -->
<div class="card">
  <div class="card-header no-print" style="flex-wrap: wrap; gap: 12px;">
    <div>
      <h3 style="margin: 0; font-weight: 800;">Buku Kas Transaksi Keuangan SP</h3>
      <p style="margin: 2px 0 0 0; font-size: 0.85rem; color: var(--text-muted);">
        Menampilkan <strong><?= count($filteredData) ?></strong> transaksi pada periode terpilih
      </p>
    </div>
    <div class="card-header-actions">
      <input type="text" class="form-control" style="width: 250px; padding: 7px 12px; font-size: 0.85rem;" placeholder="Cari nama, no bukti, ket..." data-table-search="tableKasSp">
    </div>
  </div>

  <div class="table-freeze-container">
    <table class="table" id="tableKasSp">
      <thead>
        <tr>
          <th style="width: 105px;">Tanggal</th>
          <th style="width: 130px;">No. Bukti / Ref</th>
          <th>Sumber Transaksi</th>
          <th>Anggota</th>
          <th>Metode & Keterangan</th>
          <th style="text-align: right; width: 140px;">Kas Masuk (Rp)</th>
          <th style="text-align: right; width: 140px;">Kas Keluar (Rp)</th>
          <th style="text-align: right; width: 155px;">Saldo Kas (Rp)</th>
        </tr>
      </thead>
      <tbody>
        <!-- Baris Saldo Awal Periode -->
        <tr style="background-color: #f8fafc; font-weight: 700; border-bottom: 2px solid #e2e8f0;">
          <td><?= tgl_dmy($tglMulai) ?></td>
          <td><span class="badge badge-neutral" style="font-size:0.75rem;">SALDO-AWAL</span></td>
          <td colspan="3" style="color: var(--secondary);">
            <em>Saldo Kas SP sebelum periode <?= tgl_dmy($tglMulai) ?></em>
          </td>
          <td class="table-amount">-</td>
          <td class="table-amount">-</td>
          <td class="table-amount text-blue" style="font-weight: 800; font-size: 0.95rem;">
            <?= nominal($saldoAwalPeriode) ?>
          </td>
        </tr>

        <?php if (empty($filteredData)): ?>
          <tr>
            <td colspan="8" style="text-align: center; padding: 36px; color: var(--text-subtle);">
              Tidak ada catatan transaksi keuangan SP yang cocok dengan filter pada periode ini.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($filteredData as $row): 
            $masuk = (float)$row['kas_masuk'];
            $keluar = (float)$row['kas_keluar'];

            // Tentukan style badge berdasarkan sumber transaksi
            $badgeColor = 'badge-neutral';
            if ($row['modul'] === 'potongan') {
                $badgeColor = 'badge-purple';
            } elseif ($row['modul'] === 'simpanan') {
                $badgeColor = ($row['sub_jenis'] === 'sukarela' && $keluar > 0) ? 'badge-danger' : 'badge-success';
            } elseif ($row['modul'] === 'simpanan_pendidikan') {
                $badgeColor = 'badge-purple';
            } elseif ($row['modul'] === 'pinjaman') {
                $badgeColor = ($row['sub_jenis'] === 'asuransi') ? 'badge-info' : 'badge-warning';
            } elseif ($row['modul'] === 'angsuran') {
                $badgeColor = 'badge-info';
            } elseif ($row['modul'] === 'mutasi') {
                $badgeColor = 'badge-warning';
            }
          ?>
            <tr>
              <td><?= tgl_dmy($row['tanggal']) ?></td>
              <td>
                <strong style="color: var(--secondary); font-size: 0.85rem;"><?= htmlspecialchars($row['no_transaksi']) ?></strong>
              </td>
              <td>
                <span class="badge <?= $badgeColor ?>" style="font-size: 0.75rem; font-weight: 700;">
                  <?= htmlspecialchars($row['jenis_transaksi']) ?>
                </span>
              </td>
              <td>
                <?php if ($row['modul'] === 'potongan' && !empty($row['potongan_key'])): ?>
                  <button type="button"
                          onclick="openRincianPotonganKasSp('<?= htmlspecialchars($row['potongan_key']) ?>')"
                          class="btn btn-outline btn-sm"
                          style="padding: 4px 10px; font-size: 0.8rem; font-weight: 700; color: #1e40af; border-color: #bfdbfe; background: #eff6ff; display: inline-flex; align-items: center; gap: 5px;"
                          title="Klik untuk melihat rincian anggota & transaksi (<?= htmlspecialchars($row['no_anggota']) ?>)">
                    <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 12a3 3 0 11-6 0 3 3 0 016 0z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M2.458 12C3.732 7.943 7.523 5 12 5c4.478 0 8.268 2.943 9.542 7-1.274 4.057-5.064 7-9.542 7-4.477 0-8.268-2.943-9.542-7z"/></svg>
                    Lihat Rincian
                  </button>
                <?php else: ?>
                  <strong style="font-size: 0.88rem;"><?= htmlspecialchars($row['nama_anggota']) ?></strong>
                  <div style="font-size: 0.74rem; color: var(--text-muted);"><?= htmlspecialchars($row['no_anggota']) ?></div>
                <?php endif; ?>
              </td>
              <td>
                <div>
                  <?php if ($row['modul'] === 'potongan'): ?>
                    <?php
                      $metode = trim($row['metode_raw'] ?? '');
                      $isTpp = (stripos($metode, 'tpp') !== false);
                      $pillBg = $isTpp ? '#fef3c7' : '#f3e8ff';
                      $pillColor = $isTpp ? '#92400e' : '#6b21a8';
                    ?>
                    <span class="badge" style="font-size: 0.78rem; padding: 3px 9px; font-weight: 700; background: <?= $pillBg ?>; color: <?= $pillColor ?>;">
                      <?= htmlspecialchars($row['metode_ket']) ?>
                    </span>
                  <?php else: ?>
                    <?php 
                      $metode = trim($row['metode_raw'] ?? '');
                      $ketClean = trim($row['metode_ket'] ?? '');
                      $badgeText = '';
                      if ($metode === 'Langsung' || strpos($metode, 'Langsung') !== false):
                        $badgeText = 'Langsung'; ?>
                        <span class="badge badge-success" style="font-size: 0.7rem; padding: 2px 6px;">Langsung</span>
                    <?php elseif ($metode === 'TF' || strpos($metode, 'TF') !== false):
                        $badgeText = 'TF'; ?>
                        <span class="badge badge-info" style="font-size: 0.7rem; padding: 2px 6px;">TF</span>
                    <?php elseif ($metode === 'Gaji' || strpos($metode, 'Gaji') !== false):
                        $badgeText = 'Gaji'; ?>
                        <span class="badge badge-warning" style="font-size: 0.7rem; padding: 2px 6px;">Gaji</span>
                    <?php elseif ($metode === 'TPP' || strpos($metode, 'TPP') !== false):
                        $badgeText = 'TPP'; ?>
                        <span class="badge" style="font-size: 0.7rem; padding: 2px 6px; background:#f3e8ff; color:#7e22ce;">TPP</span>
                    <?php endif; ?>
                    <?php if ($ketClean !== '' && strcasecmp($ketClean, $badgeText) !== 0): ?>
                      <span style="font-size: 0.82rem; color: var(--text-main); margin-left: 4px;">
                        <?= htmlspecialchars($ketClean) ?>
                      </span>
                    <?php endif; ?>
                  <?php endif; ?>
                </div>
              </td>
              
              <!-- Kas Masuk -->
              <td class="table-amount <?= $masuk > 0 ? 'text-green' : '' ?>" style="font-weight: 700;">
                <?= $masuk > 0 ? nominal($masuk) : '-' ?>
              </td>

              <!-- Kas Keluar -->
              <td class="table-amount <?= $keluar > 0 ? 'text-red' : '' ?>" style="font-weight: 700;">
                <?= $keluar > 0 ? nominal($keluar) : '-' ?>
              </td>

              <!-- Saldo Kumulatif -->
              <td class="table-amount" style="font-weight: 800; color: var(--secondary);">
                <?= nominal($row['saldo_kumulatif']) ?>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>

      <!-- Footer Akumulasi Periode -->
      <tfoot>
        <tr style="background: #f1f5f9; font-weight: 800; border-top: 2px solid #cbd5e1;">
          <td colspan="5" style="padding: 14px 18px; text-transform: uppercase;">
            TOTAL ARUS KAS PERIODE INI (<?= tgl_dmy($tglMulai) ?> s/d <?= tgl_dmy($tglSelesai) ?>)
          </td>
          <td class="table-amount text-green" style="font-size: 0.98rem;">
            <?= nominal($totalMasukPeriode) ?>
          </td>
          <td class="table-amount text-red" style="font-size: 0.98rem;">
            <?= nominal($totalKeluarPeriode) ?>
          </td>
          <td class="table-amount text-blue" style="font-size: 1.05rem;">
            <?= nominal($saldoAkhirPeriode) ?>
          </td>
        </tr>
      </tfoot>
    </table>
  </div>
</div>

<!-- Modal Rincian Transaksi Potongan -->
<div class="modal-overlay" id="modalRincianPotonganKasSp">
  <div class="modal-card" style="max-width: 880px; width: 95%;">
    <div class="modal-header">
      <div>
        <h3 style="margin: 0;">Rincian Potongan Kas SP</h3>
        <div style="font-size: 0.82rem; color: var(--text-muted); margin-top: 2px;">
          No. Bukti: <strong id="rincian_pot_nobukti">-</strong> &bull;
          Tanggal Awal: <strong id="rincian_pot_tgl">-</strong> &bull;
          Keterangan: <strong id="rincian_pot_ket">-</strong>
        </div>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalRincianPotonganKasSp')">&times;</button>
    </div>
    <div class="modal-body" style="padding: 18px 22px;">
      <div style="background: #ecfdf5; border: 1px solid #bbf7d0; border-radius: 8px; padding: 12px 16px; margin-bottom: 16px; display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px;">
        <div>
          <div style="font-size: 0.74rem; text-transform: uppercase; font-weight: 700; color: #166534;">Total Potongan Masuk Kas SP</div>
          <div id="rincian_pot_total" style="font-size: 1.3rem; font-weight: 800; color: #047857;">Rp 0</div>
        </div>
        <span id="rincian_pot_count" class="badge badge-info" style="font-size: 0.8rem; font-weight: 700;">0 Transaksi</span>
      </div>

      <div class="table-freeze-container" style="max-height: 360px; border: 1px solid var(--border-color); border-radius: var(--radius-sm);">
        <table class="table" style="margin-bottom: 0; font-size: 0.84rem; width: 100%;">
          <thead>
            <tr>
              <th style="width: 45px; text-align: center;">No</th>
              <th style="width: 100px;">Tanggal</th>
              <th style="width: 145px;">No. Ref / Jenis</th>
              <th>Anggota</th>
              <th>Rincian</th>
              <th style="text-align: right; width: 135px;">Nominal (Rp)</th>
            </tr>
          </thead>
          <tbody id="rincian_pot_tbody"></tbody>
        </table>
      </div>
    </div>
    <div class="modal-footer" style="justify-content: space-between;">
      <a href="potongan.php" class="btn btn-secondary" style="color: #1e40af; border-color: #bfdbfe; background: #eff6ff;">
        Kelola di Halaman Potongan &rarr;
      </a>
      <button type="button" class="btn btn-primary" onclick="closeModal('modalRincianPotonganKasSp')">Tutup</button>
    </div>
  </div>
</div>

<script>
const potonganDetailStore = <?= json_encode($potonganDetailStore ?? [], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

function openRincianPotonganKasSp(key) {
  const data = potonganDetailStore[key];
  if (!data) return;

  document.getElementById('rincian_pot_nobukti').textContent = data.no_bukti;
  document.getElementById('rincian_pot_tgl').textContent = data.tanggal;
  document.getElementById('rincian_pot_ket').textContent = data.keterangan;
  document.getElementById('rincian_pot_total').textContent = data.total;
  document.getElementById('rincian_pot_count').textContent = (data.items ? data.items.length : 0) + ' Transaksi';

  const tbody = document.getElementById('rincian_pot_tbody');
  tbody.innerHTML = '';

  if (data.items && data.items.length > 0) {
    data.items.forEach((it, idx) => {
      const tr = document.createElement('tr');

      const tdNo = document.createElement('td');
      tdNo.style.textAlign = 'center';
      tdNo.textContent = idx + 1;

      const tdTgl = document.createElement('td');
      tdTgl.style.whiteSpace = 'nowrap';
      tdTgl.textContent = it.tanggal;

      const tdJenis = document.createElement('td');
      const strongRef = document.createElement('strong');
      strongRef.style.fontSize = '0.82rem';
      strongRef.textContent = it.no_transaksi;
      const divJns = document.createElement('div');
      divJns.style.fontSize = '0.74rem';
      divJns.style.color = 'var(--text-muted)';
      divJns.textContent = it.jenis_transaksi;
      tdJenis.appendChild(strongRef);
      tdJenis.appendChild(divJns);

      const tdAnggota = document.createElement('td');
      const strongNama = document.createElement('strong');
      strongNama.textContent = it.nama_anggota;
      const divNo = document.createElement('div');
      divNo.style.fontSize = '0.74rem';
      divNo.style.color = 'var(--text-muted)';
      divNo.textContent = it.no_anggota;
      tdAnggota.appendChild(strongNama);
      tdAnggota.appendChild(divNo);

      const tdKet = document.createElement('td');
      tdKet.style.fontSize = '0.8rem';
      tdKet.style.color = 'var(--text-muted)';
      tdKet.textContent = it.keterangan;

      const tdNom = document.createElement('td');
      tdNom.className = 'table-amount text-green';
      tdNom.style.fontWeight = '700';
      tdNom.textContent = it.nominal;

      tr.appendChild(tdNo);
      tr.appendChild(tdTgl);
      tr.appendChild(tdJenis);
      tr.appendChild(tdAnggota);
      tr.appendChild(tdKet);
      tr.appendChild(tdNom);
      tbody.appendChild(tr);
    });
  } else {
    tbody.innerHTML = '<tr><td colspan="6" style="text-align:center; padding:24px; color:var(--text-subtle);">Tidak ada rincian transaksi.</td></tr>';
  }

  openModal('modalRincianPotonganKasSp');
}
</script>

<!-- ========================================================================= -->
<!-- 1. MODAL INPUT SIMPANAN ANGGOTA                                           -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="modalKasSimpanan">
  <div class="modal-card">
    <div class="modal-header">
      <h3>Input Transaksi Simpanan Baru</h3>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalKasSimpanan')">&times;</button>
    </div>
    <form method="POST" action="laporan_kas_sp.php" id="formKasSimpanan">
      <input type="hidden" name="action" value="tambah_simpanan">
      <input type="hidden" name="return_url" value="<?= htmlspecialchars($returnUrl) ?>">
      <div class="modal-body">
        <div class="form-group" style="position: relative;">
          <label class="form-label">Pilih Anggota Koperasi *</label>
          <input type="hidden" name="anggota_id" id="hidden_kas_simp_anggota_id" required>
          <div id="kasSimpAnggotaTrigger" class="form-control" style="cursor: pointer; display: flex; align-items: center; justify-content: space-between; min-height: 42px; padding: 8px 12px; background: #fff; user-select: none;">
            <span id="kasSimpAnggotaTriggerText" style="color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">-- Cari & Pilih Anggota --</span>
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="color: var(--text-muted); flex-shrink: 0; margin-left: 8px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
          </div>
          <div id="kasSimpAnggotaMenu" style="display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1px solid var(--border-color); border-radius: var(--radius-sm); box-shadow: 0 10px 25px -5px rgba(0,0,0,0.12); z-index: 1050; overflow: hidden;">
            <div style="padding: 10px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
              <div style="position: relative; display: flex; align-items: center;">
                <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="position: absolute; left: 10px; color: var(--text-muted); pointer-events: none;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                <input type="text" id="kasSimpAnggotaSearch" class="form-control form-control-sm" placeholder="Ketik nama atau nomor anggota..." style="padding-left: 32px; font-size: 0.84rem;" autocomplete="off">
              </div>
            </div>
            <div id="kasSimpAnggotaList" style="max-height: 220px; overflow-y: auto;">
              <div class="kas-simp-anggota-opt" data-id="" data-text="" style="padding: 10px 14px; cursor: pointer; color: var(--text-muted); font-size: 0.85rem; border-bottom: 1px solid #f1f5f9;">-- Batalkan Pilihan --</div>
              <?php foreach ($daftarAnggota as $ag):
                $sKey = strtolower($ag['no_anggota'] . ' ' . $ag['nama']);
              ?>
                <div class="kas-simp-anggota-opt" data-id="<?= $ag['id'] ?>" data-nama="<?= htmlspecialchars($ag['nama']) ?>" data-no="<?= htmlspecialchars($ag['no_anggota']) ?>" data-text="<?= htmlspecialchars($sKey) ?>" style="padding: 10px 14px; cursor: pointer; border-bottom: 1px solid #f1f5f9;">
                  <div style="font-weight: 700; color: var(--secondary); font-size: 0.88rem;"><?= htmlspecialchars($ag['nama']) ?></div>
                  <div style="font-size: 0.75rem; color: var(--text-muted); margin-top: 2px;">No. Anggota: <strong style="color: var(--primary);"><?= htmlspecialchars($ag['no_anggota']) ?></strong></div>
                </div>
              <?php endforeach; ?>
              <div id="kasSimpAnggotaEmpty" class="is-empty-notice" style="display: none; padding: 16px; text-align: center; color: var(--text-muted); font-size: 0.82rem;">Tidak ada anggota yang cocok dengan pencarian.</div>
            </div>
          </div>
        </div>

        <div class="form-group">
          <label class="form-label" style="font-weight: 600; display: block; margin-bottom: 6px;">Jenis Simpanan *</label>
          <div class="radio-pill-group">
            <label class="radio-pill-box">
              <input type="radio" name="jenis_simpanan" value="wajib" checked>
              <span class="radio-pill-text">Simpanan Wajib (Bulanan)</span>
            </label>
            <label class="radio-pill-box">
              <input type="radio" name="jenis_simpanan" value="sukarela">
              <span class="radio-pill-text">Simpanan Sukarela</span>
            </label>
            <label class="radio-pill-box">
              <input type="radio" name="jenis_simpanan" value="pokok">
              <span class="radio-pill-text">Simpanan Pokok (Awal Masuk)</span>
            </label>
          </div>
        </div>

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
          <div class="form-col form-group">
            <label class="form-label">Nominal (Rp) *</label>
            <input type="text" name="nominal" class="form-control" placeholder="Contoh: Rp 100.000" oninput="formatRupiahInput(this)" required style="font-weight: 700; color: var(--secondary);">
          </div>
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

        <div class="form-group">
          <label class="form-label" style="font-weight: 600; display: block; margin-bottom: 6px;">Keterangan / Metode Transaksi</label>
          <div class="radio-pill-group">
            <label class="radio-pill-box">
              <input type="radio" name="keterangan" value="Langsung">
              <span class="radio-pill-text">Langsung</span>
            </label>
            <label class="radio-pill-box">
              <input type="radio" name="keterangan" value="TF">
              <span class="radio-pill-text">TF (Transfer)</span>
            </label>
            <label class="radio-pill-box">
              <input type="radio" name="keterangan" value="Gaji">
              <span class="radio-pill-text">Potong Gaji</span>
            </label>
            <label class="radio-pill-box">
              <input type="radio" name="keterangan" value="TPP">
              <span class="radio-pill-text">Potong TPP</span>
            </label>
            <label class="radio-pill-box">
              <input type="radio" name="keterangan" value="" checked>
              <span class="radio-pill-text" style="color: var(--text-muted);">- Kosong / Bebas -</span>
            </label>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalKasSimpanan')">Batal</button>
        <button type="submit" class="btn btn-primary">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
          Simpan Transaksi
        </button>
      </div>
    </form>
  </div>
</div>

<!-- ========================================================================= -->
<!-- 2. MODAL INPUT SETORAN SIMPANAN PENDIDIKAN                                -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="modalKasSetoranPendidikan">
  <div class="modal-card" style="max-width: 580px;">
    <div class="modal-header">
      <div>
        <h3 style="margin: 0;">Form Setoran Simpanan Pendidikan</h3>
        <p style="margin: 2px 0 0 0; font-size: 0.82rem; color: var(--text-muted);">Pencatatan setoran bulanan anggota untuk simpanan pendidikan</p>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalKasSetoranPendidikan')">&times;</button>
    </div>
    <form method="POST" action="laporan_kas_sp.php" id="formKasSetoranPendidikan">
      <input type="hidden" name="action" value="bayar_setoran_sp">
      <input type="hidden" name="return_url" value="<?= htmlspecialchars($returnUrl) ?>">
      <div class="modal-body">
        <div class="form-group" style="position: relative;">
          <label class="form-label">Pilih Rekening Simpanan Pendidikan *</label>
          <input type="hidden" name="simpanan_pendidikan_id" id="hidden_kas_sp_setor_id" required>
          <div id="kasSpSetorTrigger" class="form-control" style="cursor: pointer; display: flex; align-items: center; justify-content: space-between; min-height: 42px; padding: 8px 12px; background: #fff; user-select: none;">
            <span id="kasSpSetorTriggerText" style="color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">-- Pilih Rekening Anggota --</span>
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="color: var(--text-muted); flex-shrink: 0; margin-left: 8px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
          </div>
          <div id="kasSpSetorMenu" style="display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1px solid var(--border-color); border-radius: var(--radius-sm); box-shadow: 0 10px 25px -5px rgba(0,0,0,0.12); z-index: 1050; overflow: hidden;">
            <div style="padding: 10px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
              <div style="position: relative; display: flex; align-items: center;">
                <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="position: absolute; left: 10px; color: var(--text-muted); pointer-events: none;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                <input type="text" id="kasSpSetorSearch" class="form-control form-control-sm" placeholder="Ketik no. rekening atau nama anggota..." style="padding-left: 32px; font-size: 0.84rem;" autocomplete="off">
              </div>
            </div>
            <div id="kasSpSetorList" style="max-height: 230px; overflow-y: auto;">
              <div class="kas-sp-setor-opt" data-id="" data-text="" style="padding: 10px 14px; cursor: pointer; color: var(--text-muted); font-size: 0.85rem; border-bottom: 1px solid #f1f5f9;">-- Batalkan Pilihan --</div>
              <?php foreach ($daftarSpAktif as $sp):
                $sKey = strtolower($sp['no_rekening'] . ' ' . $sp['nama_anggota'] . ' ' . $sp['no_anggota']);
                $isKomplit = ($sp['status'] === 'lunas') || ((int)$sp['total_setoran_kali'] >= (int)$sp['tenor_bulan']);
              ?>
                <div class="kas-sp-setor-opt"
                     data-id="<?= $sp['id'] ?>"
                     data-rekening="<?= htmlspecialchars($sp['no_rekening']) ?>"
                     data-nama="<?= htmlspecialchars($sp['nama_anggota']) ?>"
                     data-target="<?= $sp['target_dana'] ?>"
                     data-tenor="<?= $sp['tenor_bulan'] ?>"
                     data-setoran="<?= $sp['setoran_bulanan'] ?>"
                     data-kali="<?= (int)$sp['total_setoran_kali'] ?>"
                     data-setoranke="<?= $sp['total_setoran_kali'] + 1 ?>"
                     data-komplit="<?= $isKomplit ? '1' : '0' ?>"
                     data-text="<?= htmlspecialchars($sKey) ?>"
                     style="padding: 10px 14px; cursor: pointer; border-bottom: 1px solid #f1f5f9;">
                  <div style="display: flex; justify-content: space-between; align-items: center;">
                    <span style="font-weight: 700; color: var(--secondary); font-size: 0.88rem;"><?= htmlspecialchars($sp['no_rekening']) ?> - <?= htmlspecialchars($sp['nama_anggota']) ?></span>
                    <?php if ($isKomplit): ?>
                      <span class="badge badge-warning" style="font-size: 0.74rem; font-weight: 700;">Lunas (<?= $sp['total_setoran_kali'] ?>/<?= $sp['tenor_bulan'] ?>)</span>
                    <?php else: ?>
                      <span class="badge badge-info" style="font-size: 0.74rem; font-weight: 700;">ke-<?= $sp['total_setoran_kali'] + 1 ?>/<?= $sp['tenor_bulan'] ?></span>
                    <?php endif; ?>
                  </div>
                  <div style="font-size: 0.75rem; color: var(--text-muted); margin-top: 2px;">
                    <?php if ($isKomplit): ?>
                      Target Simpanan: <strong style="color: #b45309;"><?= rupiah($sp['target_dana']) ?></strong> (Siap Diambil)
                    <?php else: ?>
                      Setoran: <strong style="color: var(--primary);"><?= rupiah($sp['setoran_bulanan']) ?>/bln</strong>
                    <?php endif; ?>
                  </div>
                </div>
              <?php endforeach; ?>
              <div id="kasSpSetorEmpty" class="is-empty-notice" style="display: none; padding: 16px; text-align: center; color: var(--text-muted); font-size: 0.82rem;">Tidak ada rekening aktif yang cocok.</div>
            </div>
          </div>
        </div>

        <div id="boxInfoKasSpSetor" style="display: none; background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 8px; padding: 12px 14px; margin-bottom: 16px; font-size: 0.85rem;">
          <div style="display: flex; justify-content: space-between; margin-bottom: 4px;">
            <span style="color: #1e40af;">Target Dana: <strong id="infoKasSpTarget">Rp 0</strong></span>
            <span style="color: #1e40af;">Tenor: <strong id="infoKasSpTenor">0 Bulan</strong></span>
          </div>
          <div style="color: #1e3a8a;">Pembayaran untuk: <strong id="infoKasSpBulanKe" style="color: #047857;">Bulan ke-X</strong></div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Nominal Setoran / Penarikan (Rp) *</label>
            <input type="text" name="nominal" id="inputKasSpSetorNominal" class="form-control" placeholder="Contoh: Rp 248.700 atau -Rp 1.200.000" oninput="formatRupiahSignedInput(this)" required style="font-weight: 700; color: #047857;">
            <small class="form-text text-muted">Gunakan tanda minus (<code>-</code>) jika simpanan diambil/dikembalikan.</small>
          </div>
          <div class="form-col form-group">
            <label class="form-label">Tanggal Bayar *</label>
            <div class="input-date-dmy" style="position: relative; display: flex; align-items: center;">
              <input type="text" name="tanggal_bayar" class="form-control date-dmy-input" value="<?= date('d/m/Y') ?>" placeholder="dd/mm/yyyy" maxlength="10" oninput="formatDmyInput(this)" required style="padding-right: 40px; font-weight: 600;">
              <button type="button" class="btn-date-picker" tabindex="-1" onclick="triggerDatePicker(this)" style="position: absolute; right: 4px; background: none; border: none; padding: 6px 8px; cursor: pointer; color: var(--text-muted); display: flex; align-items: center;" title="Buka Kalender">
                <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
              </button>
              <input type="date" class="native-date-hidden" tabindex="-1" value="<?= date('Y-m-d') ?>" onchange="syncNativeToDmy(this)" style="position: absolute; right: 0; bottom: 0; width: 0; height: 0; opacity: 0; border: none; pointer-events: none;">
            </div>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Keterangan Metode *</label>
            <select name="keterangan" class="form-select" required>
              <option value="Langsung">Langsung (Kasir Tunai)</option>
              <option value="TF">TF (Transfer Bank)</option>
              <option value="Gaji">Gaji (Potong Gaji)</option>
              <option value="TPP">TPP (Potong TPP)</option>
            </select>
          </div>
          <div class="form-col form-group">
            <label class="form-label">Catatan Tambahan (Opsional)</label>
            <input type="text" name="catatan" class="form-control" placeholder="Contoh: Bukti slip transfer BJB">
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalKasSetoranPendidikan')">Batal</button>
        <button type="submit" class="btn btn-primary">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
          Proses Setoran
        </button>
      </div>
    </form>
  </div>
</div>

<!-- ========================================================================= -->
<!-- 3. MODAL INPUT SIMPANAN PENDIDIKAN BARU (PENDAFTARAN PESERTA)             -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="modalKasDaftarPendidikan">
  <div class="modal-card" style="max-width: 660px;">
    <div class="modal-header">
      <div>
        <h3 style="margin: 0;">Pendaftaran Simpanan Pendidikan Baru</h3>
        <p style="margin: 2px 0 0 0; font-size: 0.82rem; color: var(--text-muted);">Khusus anggota terdaftar &bull; Setoran wajib bulanan terikat matriks resmi</p>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalKasDaftarPendidikan')">&times;</button>
    </div>
    <form method="POST" action="laporan_kas_sp.php" id="formKasDaftarPendidikan">
      <input type="hidden" name="action" value="daftar_peserta_sp">
      <input type="hidden" name="return_url" value="<?= htmlspecialchars($returnUrl) ?>">
      <div class="modal-body">
        <div class="form-group" style="position: relative;">
          <label class="form-label">Pilih Anggota *</label>
          <input type="hidden" name="anggota_id" id="hidden_kas_sp_daftar_anggota_id" required>
          <div id="kasSpDaftarTrigger" class="form-control" style="cursor: pointer; display: flex; align-items: center; justify-content: space-between; min-height: 42px; padding: 8px 12px; background: #fff; user-select: none;">
            <span id="kasSpDaftarTriggerText" style="color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">-- Cari / Pilih Anggota --</span>
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="color: var(--text-muted); flex-shrink: 0; margin-left: 8px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
          </div>
          <div id="kasSpDaftarMenu" style="display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1px solid var(--border-color); border-radius: var(--radius-sm); box-shadow: 0 10px 25px -5px rgba(0,0,0,0.12); z-index: 1050; overflow: hidden;">
            <div style="padding: 10px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
              <div style="position: relative; display: flex; align-items: center;">
                <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="position: absolute; left: 10px; color: var(--text-muted); pointer-events: none;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                <input type="text" id="kasSpDaftarSearch" class="form-control form-control-sm" placeholder="Ketik nama atau No. Anggota..." style="padding-left: 32px; font-size: 0.84rem;" autocomplete="off">
              </div>
            </div>
            <div id="kasSpDaftarList" style="max-height: 220px; overflow-y: auto;">
              <div class="kas-sp-daftar-opt" data-id="" data-text="" style="padding: 10px 14px; cursor: pointer; color: var(--text-muted); font-size: 0.85rem; border-bottom: 1px solid #f1f5f9;">-- Batalkan Pilihan --</div>
              <?php foreach ($daftarAnggota as $ag):
                $sKey = strtolower($ag['no_anggota'] . ' ' . $ag['nama']);
              ?>
                <div class="kas-sp-daftar-opt" data-id="<?= $ag['id'] ?>" data-nama="<?= htmlspecialchars($ag['nama']) ?>" data-no="<?= htmlspecialchars($ag['no_anggota']) ?>" data-text="<?= htmlspecialchars($sKey) ?>" style="padding: 10px 14px; cursor: pointer; border-bottom: 1px solid #f1f5f9;">
                  <div style="font-weight: 700; color: var(--secondary); font-size: 0.88rem;"><?= htmlspecialchars($ag['nama']) ?></div>
                  <div style="font-size: 0.75rem; color: var(--text-muted); margin-top: 2px;">No: <strong style="color: var(--primary);"><?= htmlspecialchars($ag['no_anggota']) ?></strong> &bull; <?= htmlspecialchars($ag['pekerjaan'] ?? 'Anggota') ?></div>
                </div>
              <?php endforeach; ?>
              <div id="kasSpDaftarEmpty" class="is-empty-notice" style="display: none; padding: 16px; text-align: center; color: var(--text-muted); font-size: 0.82rem;">Tidak ada anggota yang cocok.</div>
            </div>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Target Dana yang Diterima *</label>
            <select name="target_dana" id="kasSpDaftarTarget" class="form-select" onchange="updateKasSpDaftarKalkulasi()" required style="font-weight: 700; color: #047857;">
              <?php foreach ($matriksSp as $target => $v): ?>
                <option value="<?= $target ?>" <?= ($target == 10000000) ? 'selected' : '' ?>><?= rupiah($target) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-col form-group">
            <label class="form-label">Jangka Waktu (Tenor) *</label>
            <select name="tenor_bulan" id="kasSpDaftarTenor" class="form-select" onchange="updateKasSpDaftarKalkulasi()" required style="font-weight: 700;">
              <option value="12">1 Tahun (12 Bulan)</option>
              <option value="24">2 Tahun (24 Bulan)</option>
              <option value="36" selected>3 Tahun (36 Bulan)</option>
              <option value="48">4 Tahun (48 Bulan)</option>
              <option value="60">5 Tahun (60 Bulan)</option>
              <option value="72">6 Tahun (72 Bulan)</option>
            </select>
          </div>
        </div>

        <div style="background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 8px; padding: 14px 16px; margin-bottom: 16px;">
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
            <span style="font-size: 0.85rem; font-weight: 700; color: #166534;">Setoran Wajib Bulanan (Resmi):</span>
            <span id="kasSpDaftarSetoranPreview" style="font-size: 1.2rem; font-weight: 800; color: #047857;">Rp 0 / bln</span>
          </div>
          <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px; font-size: 0.8rem; color: #15803d; border-top: 1px dashed #bbf7d0; padding-top: 8px;">
            <div>Total Simpanan Disetor: <strong id="kasSpDaftarTotalDisetor">Rp 0</strong></div>
            <div style="text-align: right;">Keuntungan/Bonus: <strong id="kasSpDaftarKeuntungan" style="color: #1d4ed8;">Rp 0</strong></div>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Tanggal Mulai Simpanan *</label>
            <div class="input-date-dmy" style="position: relative; display: flex; align-items: center;">
              <input type="text" name="tanggal_mulai" class="form-control date-dmy-input" value="<?= date('d/m/Y') ?>" placeholder="dd/mm/yyyy" maxlength="10" oninput="formatDmyInput(this)" required style="padding-right: 40px; font-weight: 600;">
              <button type="button" class="btn-date-picker" tabindex="-1" onclick="triggerDatePicker(this)" style="position: absolute; right: 4px; background: none; border: none; padding: 6px 8px; cursor: pointer; color: var(--text-muted); display: flex; align-items: center;" title="Buka Kalender">
                <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
              </button>
              <input type="date" class="native-date-hidden" tabindex="-1" value="<?= date('Y-m-d') ?>" onchange="syncNativeToDmy(this)" style="position: absolute; right: 0; bottom: 0; width: 0; height: 0; opacity: 0; border: none; pointer-events: none;">
            </div>
          </div>
          <div class="form-col form-group">
            <label class="form-label">Tujuan / Keterangan (Opsional)</label>
            <input type="text" name="keterangan" class="form-control" placeholder="Contoh: Persiapan biaya masuk sekolah anak">
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalKasDaftarPendidikan')">Batal</button>
        <button type="submit" class="btn btn-primary">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
          Daftarkan Peserta
        </button>
      </div>
    </form>
  </div>
</div>

<!-- ========================================================================= -->
<!-- 4. MODAL INPUT PINJAMAN BARU                                              -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="modalKasPinjamanBaru">
  <div class="modal-card" style="max-width: 620px;">
    <div class="modal-header">
      <h3>Penerbitan Pinjaman Baru</h3>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalKasPinjamanBaru')">&times;</button>
    </div>
    <form method="POST" action="laporan_kas_sp.php" id="formKasPinjamanBaru">
      <input type="hidden" name="action" value="tambah_pinjaman">
      <input type="hidden" name="return_url" value="<?= htmlspecialchars($returnUrl) ?>">
      <div class="modal-body">
        <div class="form-group" style="position: relative;">
          <label class="form-label">Pilih Anggota Peminjam *</label>
          <input type="hidden" name="anggota_id" id="hidden_kas_pinj_anggota_id" required>
          <div id="kasPinjAnggotaTrigger" class="form-control" style="cursor: pointer; display: flex; align-items: center; justify-content: space-between; min-height: 42px; padding: 8px 12px; background: #fff; user-select: none;">
            <span id="kasPinjAnggotaTriggerText" style="color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">-- Cari & Pilih Anggota Peminjam --</span>
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="color: var(--text-muted); flex-shrink: 0; margin-left: 8px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
          </div>
          <div id="kasPinjAnggotaMenu" style="display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1px solid var(--border-color); border-radius: var(--radius-sm); box-shadow: 0 10px 25px -5px rgba(0,0,0,0.12); z-index: 1050; overflow: hidden;">
            <div style="padding: 10px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
              <div style="position: relative; display: flex; align-items: center;">
                <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="position: absolute; left: 10px; color: var(--text-muted); pointer-events: none;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                <input type="text" id="kasPinjAnggotaSearch" class="form-control form-control-sm" placeholder="Ketik nama atau nomor anggota..." style="padding-left: 32px; font-size: 0.84rem;" autocomplete="off">
              </div>
            </div>
            <div id="kasPinjAnggotaList" style="max-height: 220px; overflow-y: auto;">
              <div class="kas-pinj-anggota-opt" data-id="" data-text="" style="padding: 10px 14px; cursor: pointer; color: var(--text-muted); font-size: 0.85rem; border-bottom: 1px solid #f1f5f9;">-- Batalkan Pilihan --</div>
              <?php foreach ($daftarAnggota as $ag):
                $sKey = strtolower($ag['no_anggota'] . ' ' . $ag['nama']);
              ?>
                <div class="kas-pinj-anggota-opt" data-id="<?= $ag['id'] ?>" data-nama="<?= htmlspecialchars($ag['nama']) ?>" data-no="<?= htmlspecialchars($ag['no_anggota']) ?>" data-text="<?= htmlspecialchars($sKey) ?>" style="padding: 10px 14px; cursor: pointer; border-bottom: 1px solid #f1f5f9;">
                  <div style="font-weight: 700; color: var(--secondary); font-size: 0.88rem;"><?= htmlspecialchars($ag['nama']) ?></div>
                  <div style="font-size: 0.75rem; color: var(--text-muted); margin-top: 2px;">No. Anggota: <strong style="color: var(--primary);"><?= htmlspecialchars($ag['no_anggota']) ?></strong></div>
                </div>
              <?php endforeach; ?>
              <div id="kasPinjAnggotaEmpty" class="is-empty-notice" style="display: none; padding: 16px; text-align: center; color: var(--text-muted); font-size: 0.82rem;">Tidak ada anggota yang cocok.</div>
            </div>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Jumlah / Plafon Pinjaman (Rp) *</label>
            <input type="text" id="kas_calc_jumlah" name="jumlah_pinjaman" class="form-control" value="Rp 5.000.000" oninput="formatRupiahInput(this); updateKasLoanEstimasi();" required style="font-weight: 700; color: var(--secondary);">
          </div>
          <div class="form-col form-group">
            <label class="form-label">Jangka Waktu (Tenor) *</label>
            <div style="position: relative; display: flex; align-items: center;">
              <input type="number" id="kas_calc_tenor" name="lama_bulan" class="form-control" value="12" min="1" max="120" oninput="updateKasLoanEstimasi();" onchange="updateKasLoanEstimasi();" required style="padding-right: 60px; font-weight: 700;">
              <span style="position: absolute; right: 12px; font-weight: 600; color: var(--text-muted); pointer-events: none;">Bulan</span>
            </div>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Bunga Pinjaman (% / Bulan) *</label>
            <input type="number" id="kas_calc_bunga" name="bunga_persen" class="form-control" value="0.8" step="0.1" oninput="updateKasLoanEstimasi();" required style="font-weight: 700;">
          </div>
          <div class="form-col form-group">
            <label class="form-label">Asuransi Pinjaman (Rp)</label>
            <input type="text" id="kas_calc_asuransi" name="asuransi" class="form-control" value="Rp 0" oninput="formatRupiahInput(this); updateKasLoanEstimasi();" style="font-weight: 700; color: var(--secondary);">
          </div>
        </div>

        <div class="form-group">
          <label class="form-label">Tanggal Pencairan *</label>
          <div class="input-date-dmy" style="position: relative; display: flex; align-items: center;">
            <input type="text" name="tanggal_pengajuan" class="form-control date-dmy-input" value="<?= date('d/m/Y') ?>" placeholder="dd/mm/yyyy" maxlength="10" oninput="formatDmyInput(this)" required style="padding-right: 40px; font-weight: 600;">
            <button type="button" class="btn-date-picker" tabindex="-1" onclick="triggerDatePicker(this)" style="position: absolute; right: 4px; background: none; border: none; padding: 6px 8px; cursor: pointer; color: var(--text-muted); display: flex; align-items: center;" title="Buka Kalender">
              <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
            </button>
            <input type="date" class="native-date-hidden" tabindex="-1" value="<?= date('Y-m-d') ?>" onchange="syncNativeToDmy(this)" style="position: absolute; right: 0; bottom: 0; width: 0; height: 0; opacity: 0; border: none; pointer-events: none;">
          </div>
        </div>

        <div style="background-color: var(--bg-subtle); border: 1px solid var(--border-color); border-radius: var(--radius-sm); padding: 14px 16px; margin-bottom: 16px;">
          <h4 style="font-size:0.8rem; font-weight:700; color:var(--secondary); margin-bottom:8px; text-transform:uppercase;">Rincian Estimasi Cicilan Bulanan:</h4>
          <div style="display:grid; grid-template-columns: repeat(2, 1fr); gap: 8px; font-size: 0.84rem;">
            <div>Pokok / Bulan: <strong id="kas_sim_pokok" class="text-blue">Rp 0</strong></div>
            <div>Bunga / Bulan: <strong id="kas_sim_bunga" class="text-blue">Rp 0</strong></div>
            <div>Biaya Asuransi: <strong id="kas_sim_asuransi" class="text-green">Rp 0</strong></div>
            <div>Tenor Pinjaman: <strong id="kas_sim_tenor" class="text-secondary">12 Bulan</strong></div>
            <div style="grid-column: span 2; border-top: 1px solid var(--border-color); padding-top: 8px;">
              Cicilan Total Per Bulan: <strong id="kas_sim_total_bulan" style="font-size:1rem; color:var(--primary);">Rp 0</strong>
            </div>
            <div style="grid-column: span 2; font-size: 0.78rem; color: var(--text-muted);">
              Total Pengembalian: <span id="kas_sim_total_kembali" style="font-weight:700; color:var(--secondary);">Rp 0</span>
            </div>
          </div>
        </div>

        <div class="form-group">
          <label class="form-label">Keperluan Pinjaman</label>
          <input type="text" name="keterangan" class="form-control" placeholder="Contoh: Kebutuhan modal usaha atau pendidikan">
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalKasPinjamanBaru')">Batal</button>
        <button type="submit" class="btn btn-primary">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
          Terbitkan Pinjaman
        </button>
      </div>
    </form>
  </div>
</div>

<!-- ========================================================================= -->
<!-- 5. MODAL INPUT PEMBAYARAN ANGSURAN PINJAMAN                               -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="modalKasBayarAngsuran">
  <div class="modal-card" style="max-width: 580px;">
    <div class="modal-header">
      <div>
        <h3 style="margin: 0;">Form Pembayaran Angsuran</h3>
        <p style="margin: 2px 0 0 0; font-size: 0.82rem; color: var(--text-muted);">Input pembayaran angsuran pinjaman berjalan anggota</p>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalKasBayarAngsuran')">&times;</button>
    </div>
    <form method="POST" action="laporan_kas_sp.php" id="formKasBayarAngsuran">
      <input type="hidden" name="action" value="bayar_angsuran">
      <input type="hidden" name="return_url" value="<?= htmlspecialchars($returnUrl) ?>">
      <input type="hidden" name="pinjaman_id" id="hidden_kas_angs_pinj_id" required>
      <input type="hidden" name="angsuran_ke" id="hidden_kas_angs_ke" value="1">
      <div class="modal-body">
        <div class="form-group" style="position: relative; z-index: 100;">
          <label class="form-label">Pilih Pinjaman Berjalan *</label>
          <div id="kasAngsPinjTrigger" class="form-control" style="cursor: pointer; display: flex; align-items: center; justify-content: space-between; min-height: 42px; padding: 8px 12px; background: #fff; user-select: none;">
            <span id="kasAngsPinjTriggerText" style="color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">-- Klik untuk Memilih Pinjaman --</span>
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="color: var(--text-muted); flex-shrink: 0; margin-left: 8px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
          </div>
          <div id="kasAngsPinjMenu" style="display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1.5px solid var(--border-color); border-radius: var(--radius-sm); box-shadow: 0 14px 35px -5px rgba(0,0,0,0.18); z-index: 2000; overflow: hidden;">
            <div style="padding: 10px 12px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
              <div style="position: relative; display: flex; align-items: center;">
                <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="position: absolute; left: 10px; color: var(--text-muted); pointer-events: none;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                <input type="text" id="kasAngsPinjSearch" class="form-control form-control-sm" placeholder="Ketik nama anggota atau no. pinjaman..." style="padding-left: 32px; font-size: 0.85rem;" autocomplete="off">
              </div>
            </div>
            <div id="kasAngsPinjList" style="max-height: 290px; overflow-y: auto;">
              <div class="kas-angs-pinj-opt" data-id="" data-text="" style="padding: 10px 14px; cursor: pointer; color: var(--text-muted); font-size: 0.85rem; border-bottom: 1px solid #f1f5f9;">&larr; Batalkan Pilihan Pinjaman</div>
              <?php foreach ($pinjamanBerjalan as $pb):
                $sisaPokokItem = max(0, (float)$pb['jumlah_pinjaman'] - (float)$pb['pokok_dibayar']);
                $nextKe = (int)$pb['kali_angsuran'] + 1;
                $sKey = strtolower($pb['no_pinjaman'] . ' ' . $pb['nama_anggota'] . ' ' . $pb['no_anggota']);
              ?>
                <div class="kas-angs-pinj-opt"
                     data-id="<?= $pb['id'] ?>"
                     data-no-pinjaman="<?= htmlspecialchars($pb['no_pinjaman']) ?>"
                     data-nama="<?= htmlspecialchars($pb['nama_anggota']) ?>"
                     data-plafon="<?= (float)$pb['jumlah_pinjaman'] ?>"
                     data-tenor="<?= (int)$pb['lama_bulan'] ?>"
                     data-terbayar="<?= (int)$pb['kali_angsuran'] ?>"
                     data-next-ke="<?= $nextKe ?>"
                     data-sisa-pokok="<?= $sisaPokokItem ?>"
                     data-pokok="<?= round((float)$pb['angsuran_pokok']) ?>"
                     data-bunga="<?= round((float)$pb['angsuran_bunga']) ?>"
                     data-text="<?= htmlspecialchars($sKey) ?>"
                     style="padding: 10px 14px; border-bottom: 1px solid #f1f5f9; cursor: pointer;">
                  <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px;">
                    <span style="font-weight: 700; color: var(--secondary); font-size: 0.88rem;"><?= htmlspecialchars($pb['no_pinjaman']) ?> - <?= htmlspecialchars($pb['nama_anggota']) ?></span>
                    <span class="badge badge-info" style="font-size: 0.75rem; font-weight: 700; white-space: nowrap;"><?= $nextKe ?>/<?= $pb['lama_bulan'] ?></span>
                  </div>
                  <div style="display: flex; justify-content: space-between; font-size: 0.76rem; color: var(--text-muted); margin-top: 4px;">
                    <span>No. Angg: <strong><?= htmlspecialchars($pb['no_anggota']) ?></strong> &bull; Plafon: <?= rupiah($pb['jumlah_pinjaman']) ?></span>
                    <span>Sisa Pokok: <strong style="color: #dc2626;"><?= rupiah($sisaPokokItem) ?></strong></span>
                  </div>
                  <div style="display: flex; justify-content: space-between; font-size: 0.75rem; color: var(--primary); margin-top: 2px;">
                    <span>Cicilan: <strong><?= rupiah($pb['total_angsuran_bulanan']) ?></strong> / bln</span>
                    <span style="color: var(--text-subtle);">Pokok: <?= nominal($pb['angsuran_pokok']) ?> | Jasa: <?= nominal($pb['angsuran_bunga']) ?></span>
                  </div>
                </div>
              <?php endforeach; ?>
              <div id="kasAngsPinjEmpty" class="is-empty-notice" style="display: none; padding: 20px; text-align: center; color: var(--text-muted); font-size: 0.85rem;">Tidak ada pinjaman berjalan yang cocok.</div>
            </div>
          </div>
        </div>

        <div id="kasAngsPlaceholder" style="background-color: #f8fafc; padding: 18px; text-align: center; border-radius: var(--radius-sm); color: var(--text-muted); font-size: 0.85rem;">
          Pilih atau cari salah satu pinjaman berjalan di atas untuk memuat rincian tagihan dan memproses pembayaran angsuran.
        </div>

        <div id="kasAngsDetailFields" style="display: none;">
          <div style="background-color: var(--primary-light); border: 1px solid var(--primary-border); border-radius: var(--radius-sm); padding: 12px 14px; margin-bottom: 14px; font-size: 0.84rem;">
            <div style="font-weight: 700; color: var(--primary-dark); margin-bottom: 4px;">Detail Pinjaman Terpilih:</div>
            <div style="display: flex; justify-content: space-between; flex-wrap: wrap; gap: 6px;">
              <span>Plafon: <strong id="detKasAngsPlafon">Rp 0</strong></span>
              <span>Tenor: <strong id="detKasAngsTenor">-</strong></span>
              <span>Sisa Pokok: <strong id="detKasAngsSisaPokok" class="text-red">Rp 0</strong></span>
            </div>
          </div>

          <div class="form-group">
            <label class="form-label">Angsuran Ke-</label>
            <input type="text" id="display_kas_angs_ke" class="form-control" readonly style="background-color: #f8fafc; font-weight: 700;">
          </div>

          <div class="form-row">
            <div class="form-col form-group">
              <label class="form-label">Angsuran Pokok (Rp) *</label>
              <input type="text" name="angsuran_pokok" id="kas_angs_pokok" class="form-control" oninput="hitungTotalKasAngsuran(this)" style="font-weight: 700; color: var(--secondary);" required>
            </div>
            <div class="form-col form-group">
              <label class="form-label">Angsuran Bunga (Rp) *</label>
              <input type="text" name="angsuran_bunga" id="kas_angs_bunga" class="form-control" oninput="hitungTotalKasAngsuran(this)" style="font-weight: 700; color: var(--secondary);" required>
            </div>
          </div>

          <div class="form-group">
            <label class="form-label">Total Pembayaran (Rp) *</label>
            <input type="text" name="jumlah_bayar" id="kas_angs_total" class="form-control" readonly style="font-weight: 800; font-size: 1.05rem; color: var(--primary-dark); background-color: #ecfdf5; border-color: #a7f3d0;" required>
            <small style="color: var(--text-muted); font-size: 0.78rem;">Otomatis dihitung dari Angsuran Pokok + Bunga</small>
          </div>

          <div class="form-row">
            <div class="form-col form-group">
              <label class="form-label">Tanggal Bayar *</label>
              <div class="input-date-dmy" style="position: relative; display: flex; align-items: center;">
                <input type="text" name="tanggal_bayar" class="form-control date-dmy-input" value="<?= date('d/m/Y') ?>" placeholder="dd/mm/yyyy" maxlength="10" oninput="formatDmyInput(this)" required style="padding-right: 40px; font-weight: 600;">
                <button type="button" class="btn-date-picker" tabindex="-1" onclick="triggerDatePicker(this)" style="position: absolute; right: 4px; background: none; border: none; padding: 6px 8px; cursor: pointer; color: var(--text-muted); display: flex; align-items: center;" title="Buka Kalender">
                  <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
                </button>
                <input type="date" class="native-date-hidden" tabindex="-1" value="<?= date('Y-m-d') ?>" onchange="syncNativeToDmy(this)" style="position: absolute; right: 0; bottom: 0; width: 0; height: 0; opacity: 0; border: none; pointer-events: none;">
              </div>
            </div>
            <div class="form-col form-group">
              <label class="form-label">Keterangan</label>
              <select name="keterangan" class="form-select">
                <option value="">-- Pilih Keterangan (Opsional) --</option>
                <option value="Tunai">Tunai</option>
                <option value="TF">TF</option>
                <option value="Gaji">Gaji</option>
                <option value="TPP">TPP</option>
              </select>
            </div>
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalKasBayarAngsuran')">Batal</button>
        <button type="submit" class="btn btn-primary" id="btnSubmitKasAngsuran" disabled>
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
          Proses Pembayaran Angsuran
        </button>
      </div>
    </form>
  </div>
</div>

<style>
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
const matriksSpKas = <?= json_encode($matriksSp) ?>;

function formatRpKasSigned(num) {
  const n = Math.round(Number(num) || 0);
  if (n < 0) return '-Rp ' + Math.abs(n).toLocaleString('id-ID');
  return 'Rp ' + n.toLocaleString('id-ID');
}

function formatRupiahSignedInput(el) {
  const raw = String(el.value || '');
  const isNeg = raw.trim().startsWith('-');
  const digits = raw.replace(/[^0-9]/g, '');
  if (!digits) {
    el.value = isNeg ? '-' : '';
    el.style.color = isNeg ? '#dc2626' : '#047857';
    return;
  }
  const num = parseInt(digits, 10) || 0;
  el.value = (isNeg ? '-Rp ' : 'Rp ') + num.toLocaleString('id-ID');
  el.style.color = isNeg ? '#dc2626' : '#047857';
}

function formatRpKas(num) {
  return 'Rp ' + Math.round(Number(num) || 0).toLocaleString('id-ID');
}

function updateKasSpDaftarKalkulasi() {
  const targetEl = document.getElementById('kasSpDaftarTarget');
  const tenorEl = document.getElementById('kasSpDaftarTenor');
  if (!targetEl || !tenorEl) return;

  const target = parseInt(targetEl.value, 10) || 0;
  const tenor = parseInt(tenorEl.value, 10) || 0;
  let setoran = (matriksSpKas[target] && matriksSpKas[target][tenor]) ? matriksSpKas[target][tenor] : 0;

  const totalDisetor = setoran * tenor;
  const keuntungan = target - totalDisetor;

  document.getElementById('kasSpDaftarSetoranPreview').textContent = formatRpKas(setoran) + ' / bln';
  document.getElementById('kasSpDaftarTotalDisetor').textContent = formatRpKas(totalDisetor);
  if (keuntungan > 0 && totalDisetor > 0) {
    const persen = ((keuntungan / totalDisetor) * 100).toFixed(2);
    document.getElementById('kasSpDaftarKeuntungan').textContent = '+' + formatRpKas(keuntungan) + ' (' + persen + '%)';
  } else {
    document.getElementById('kasSpDaftarKeuntungan').textContent = formatRpKas(0);
  }
}

function updateKasLoanEstimasi() {
  const parseNum = (id) => {
    const el = document.getElementById(id);
    if (!el) return 0;
    const digits = el.value.toString().replace(/[^0-9]/g, '');
    return digits ? parseFloat(digits) : 0;
  };
  const amount = parseNum('kas_calc_jumlah');
  const tenor = parseInt(document.getElementById('kas_calc_tenor')?.value, 10) || 12;
  const rawRate = (document.getElementById('kas_calc_bunga')?.value || '0.8').toString().replace(',', '.');
  const rate = parseFloat(rawRate) || 0.8;
  const asuransi = parseNum('kas_calc_asuransi');

  const pokokBln = tenor > 0 ? (amount / tenor) : 0;
  const bungaBln = amount * (rate / 100);
  const totalBln = pokokBln + bungaBln;
  const grandTotal = totalBln * tenor;

  document.getElementById('kas_sim_pokok').textContent = formatRpKas(pokokBln);
  document.getElementById('kas_sim_bunga').textContent = formatRpKas(bungaBln);
  document.getElementById('kas_sim_asuransi').textContent = formatRpKas(asuransi);
  document.getElementById('kas_sim_tenor').textContent = tenor + ' Bulan';
  document.getElementById('kas_sim_total_bulan').textContent = formatRpKas(totalBln);
  document.getElementById('kas_sim_total_kembali').textContent = formatRpKas(grandTotal);
}

function hitungTotalKasAngsuran(el) {
  if (el && typeof formatRupiahInput === 'function') formatRupiahInput(el);
  const parseDigits = (id) => {
    const inp = document.getElementById(id);
    if (!inp) return 0;
    const d = inp.value.replace(/[^0-9]/g, '');
    return d ? parseInt(d, 10) : 0;
  };
  const total = parseDigits('kas_angs_pokok') + parseDigits('kas_angs_bunga');
  const totalInp = document.getElementById('kas_angs_total');
  if (totalInp) totalInp.value = formatRpKas(total);
}

function setupKasSearchDropdown(cfg) {
  const trigger = document.getElementById(cfg.triggerId);
  const menu = document.getElementById(cfg.menuId);
  const searchInput = document.getElementById(cfg.searchId);
  const list = document.getElementById(cfg.listId);
  const emptyNotice = document.getElementById(cfg.emptyId);
  const options = document.querySelectorAll('#' + cfg.listId + ' ' + cfg.itemSelector);
  if (!trigger || !menu || !list) return;

  function filterItems(kw) {
    let visible = 0;
    options.forEach(opt => {
      const text = opt.getAttribute('data-text') || '';
      const id = opt.getAttribute('data-id');
      if (id === '') {
        opt.style.display = kw === '' ? 'block' : 'none';
        return;
      }
      if (kw === '' || text.includes(kw)) {
        opt.style.display = 'block';
        visible++;
      } else {
        opt.style.display = 'none';
      }
    });
    if (emptyNotice) emptyNotice.style.display = (visible === 0 && kw !== '') ? 'block' : 'none';
  }

  trigger.addEventListener('click', function(e) {
    e.stopPropagation();
    const open = menu.style.display === 'block';
    menu.style.display = open ? 'none' : 'block';
    if (!open && searchInput) {
      searchInput.value = '';
      filterItems('');
      setTimeout(() => searchInput.focus(), 50);
    }
  });

  if (searchInput) {
    searchInput.addEventListener('click', e => e.stopPropagation());
    searchInput.addEventListener('keydown', function(e) {
      if (e.key === 'Enter') e.preventDefault();
    });
    searchInput.addEventListener('input', function() {
      filterItems(this.value.trim().toLowerCase());
    });
    if (typeof initSearchDropdownKeyNav === 'function') {
      initSearchDropdownKeyNav({
        input: searchInput,
        list: list,
        itemSelector: cfg.itemSelector,
        onEscape: () => { menu.style.display = 'none'; }
      });
    }
  }

  options.forEach(opt => {
    opt.addEventListener('click', function() {
      options.forEach(o => o.classList.remove('is-selected'));
      const id = this.getAttribute('data-id');
      if (id) this.classList.add('is-selected');
      cfg.onPick(this, id);
      menu.style.display = 'none';
    });
  });

  document.addEventListener('click', function(e) {
    if (!trigger.contains(e.target) && !menu.contains(e.target)) {
      menu.style.display = 'none';
    }
  });
}

document.addEventListener('DOMContentLoaded', function() {
  updateKasSpDaftarKalkulasi();
  updateKasLoanEstimasi();

  // 1. Simpanan Anggota
  setupKasSearchDropdown({
    triggerId: 'kasSimpAnggotaTrigger',
    menuId: 'kasSimpAnggotaMenu',
    searchId: 'kasSimpAnggotaSearch',
    listId: 'kasSimpAnggotaList',
    emptyId: 'kasSimpAnggotaEmpty',
    itemSelector: '.kas-simp-anggota-opt',
    onPick: function(opt, id) {
      const hid = document.getElementById('hidden_kas_simp_anggota_id');
      const txt = document.getElementById('kasSimpAnggotaTriggerText');
      if (id) {
        hid.value = id;
        txt.innerHTML = '<strong>' + opt.getAttribute('data-no') + '</strong> - ' + opt.getAttribute('data-nama');
        txt.style.color = 'var(--secondary)';
      } else {
        hid.value = '';
        txt.textContent = '-- Cari & Pilih Anggota --';
        txt.style.color = 'var(--text-muted)';
      }
    }
  });

  // 2. Setoran Simpanan Pendidikan
  setupKasSearchDropdown({
    triggerId: 'kasSpSetorTrigger',
    menuId: 'kasSpSetorMenu',
    searchId: 'kasSpSetorSearch',
    listId: 'kasSpSetorList',
    emptyId: 'kasSpSetorEmpty',
    itemSelector: '.kas-sp-setor-opt',
    onPick: function(opt, id) {
      const hid = document.getElementById('hidden_kas_sp_setor_id');
      const txt = document.getElementById('kasSpSetorTriggerText');
      const box = document.getElementById('boxInfoKasSpSetor');
      const nom = document.getElementById('inputKasSpSetorNominal');
      if (id) {
        hid.value = id;
        const rek = opt.getAttribute('data-rekening');
        const nama = opt.getAttribute('data-nama');
        const target = opt.getAttribute('data-target');
        const tenor = opt.getAttribute('data-tenor');
        const setoran = opt.getAttribute('data-setoran');
        const kali = opt.getAttribute('data-kali') || '0';
        const ke = opt.getAttribute('data-setoranke');
        const isKomplit = opt.getAttribute('data-komplit') === '1';
        txt.innerHTML = '<strong>' + rek + '</strong> - ' + nama + (isKomplit ? ' (Lunas ' + kali + '/' + tenor + ')' : ' (Ke-' + ke + '/' + tenor + ')');
        txt.style.color = 'var(--secondary)';
        document.getElementById('infoKasSpTarget').textContent = formatRpKas(target);
        document.getElementById('infoKasSpTenor').textContent = tenor + ' Bulan';
        if (isKomplit) {
          document.getElementById('infoKasSpBulanKe').innerHTML = '<span style="color:#b45309;">Sudah Komplit (' + kali + '/' + tenor + ' Bln) &mdash; Pengembalian Simpanan</span>';
          nom.value = formatRpKasSigned(-Number(target));
          nom.style.color = '#dc2626';
        } else {
          document.getElementById('infoKasSpBulanKe').textContent = 'Bulan ke-' + ke + ' dari ' + tenor;
          nom.value = formatRpKas(setoran);
          nom.style.color = '#047857';
        }
        box.style.display = 'block';
      } else {
        hid.value = '';
        txt.textContent = '-- Pilih Rekening Anggota --';
        txt.style.color = 'var(--text-muted)';
        box.style.display = 'none';
        nom.value = '';
      }
    }
  });

  // 3. Pendaftaran Simpanan Pendidikan Baru
  setupKasSearchDropdown({
    triggerId: 'kasSpDaftarTrigger',
    menuId: 'kasSpDaftarMenu',
    searchId: 'kasSpDaftarSearch',
    listId: 'kasSpDaftarList',
    emptyId: 'kasSpDaftarEmpty',
    itemSelector: '.kas-sp-daftar-opt',
    onPick: function(opt, id) {
      const hid = document.getElementById('hidden_kas_sp_daftar_anggota_id');
      const txt = document.getElementById('kasSpDaftarTriggerText');
      if (id) {
        hid.value = id;
        txt.innerHTML = '<strong>' + opt.getAttribute('data-nama') + '</strong> (' + opt.getAttribute('data-no') + ')';
        txt.style.color = 'var(--secondary)';
      } else {
        hid.value = '';
        txt.textContent = '-- Cari / Pilih Anggota --';
        txt.style.color = 'var(--text-muted)';
      }
    }
  });

  // 4. Pinjaman Baru
  setupKasSearchDropdown({
    triggerId: 'kasPinjAnggotaTrigger',
    menuId: 'kasPinjAnggotaMenu',
    searchId: 'kasPinjAnggotaSearch',
    listId: 'kasPinjAnggotaList',
    emptyId: 'kasPinjAnggotaEmpty',
    itemSelector: '.kas-pinj-anggota-opt',
    onPick: function(opt, id) {
      const hid = document.getElementById('hidden_kas_pinj_anggota_id');
      const txt = document.getElementById('kasPinjAnggotaTriggerText');
      if (id) {
        hid.value = id;
        txt.innerHTML = '<strong>' + opt.getAttribute('data-no') + '</strong> - ' + opt.getAttribute('data-nama');
        txt.style.color = 'var(--secondary)';
      } else {
        hid.value = '';
        txt.textContent = '-- Cari & Pilih Anggota Peminjam --';
        txt.style.color = 'var(--text-muted)';
      }
    }
  });

  // 5. Bayar Angsuran
  setupKasSearchDropdown({
    triggerId: 'kasAngsPinjTrigger',
    menuId: 'kasAngsPinjMenu',
    searchId: 'kasAngsPinjSearch',
    listId: 'kasAngsPinjList',
    emptyId: 'kasAngsPinjEmpty',
    itemSelector: '.kas-angs-pinj-opt',
    onPick: function(opt, id) {
      const hid = document.getElementById('hidden_kas_angs_pinj_id');
      const hidKe = document.getElementById('hidden_kas_angs_ke');
      const txt = document.getElementById('kasAngsPinjTriggerText');
      const ph = document.getElementById('kasAngsPlaceholder');
      const fields = document.getElementById('kasAngsDetailFields');
      const btn = document.getElementById('btnSubmitKasAngsuran');
      if (id) {
        const noPinj = opt.getAttribute('data-no-pinjaman');
        const nama = opt.getAttribute('data-nama');
        const plafon = opt.getAttribute('data-plafon');
        const tenor = opt.getAttribute('data-tenor');
        const terbayar = opt.getAttribute('data-terbayar');
        const nextKe = opt.getAttribute('data-next-ke');
        const sisaPokok = opt.getAttribute('data-sisa-pokok');
        const pokok = parseInt(opt.getAttribute('data-pokok'), 10) || 0;
        const bunga = parseInt(opt.getAttribute('data-bunga'), 10) || 0;

        hid.value = id;
        hidKe.value = nextKe;
        txt.innerHTML = '<strong>' + noPinj + '</strong> - ' + nama + ' (Sisa Pokok: ' + formatRpKas(sisaPokok) + ')';
        txt.style.color = 'var(--secondary)';

        document.getElementById('detKasAngsPlafon').textContent = formatRpKas(plafon);
        document.getElementById('detKasAngsTenor').textContent = tenor + ' Bulan (Terbayar: ' + terbayar + 'x)';
        document.getElementById('detKasAngsSisaPokok').textContent = formatRpKas(sisaPokok);
        document.getElementById('display_kas_angs_ke').value = 'Bulan ke-' + nextKe + ' dari ' + tenor + ' bulan';
        document.getElementById('kas_angs_pokok').value = formatRpKas(pokok);
        document.getElementById('kas_angs_bunga').value = formatRpKas(bunga);
        hitungTotalKasAngsuran();

        ph.style.display = 'none';
        fields.style.display = 'block';
        btn.disabled = false;
      } else {
        hid.value = '';
        txt.textContent = '-- Klik untuk Memilih Pinjaman --';
        txt.style.color = 'var(--text-muted)';
        ph.style.display = 'block';
        fields.style.display = 'none';
        btn.disabled = true;
      }
    }
  });

  // Validasi wajib pilih anggota/rekening/pinjaman sebelum submit
  document.getElementById('formKasSimpanan')?.addEventListener('submit', function(e) {
    if (!document.getElementById('hidden_kas_simp_anggota_id').value) {
      e.preventDefault();
      alert('Silakan pilih anggota koperasi terlebih dahulu.');
      document.getElementById('kasSimpAnggotaTrigger').click();
    }
  });
  document.getElementById('formKasSetoranPendidikan')?.addEventListener('submit', function(e) {
    if (!document.getElementById('hidden_kas_sp_setor_id').value) {
      e.preventDefault();
      alert('Silakan pilih rekening simpanan pendidikan terlebih dahulu.');
      document.getElementById('kasSpSetorTrigger').click();
    }
  });
  document.getElementById('formKasDaftarPendidikan')?.addEventListener('submit', function(e) {
    if (!document.getElementById('hidden_kas_sp_daftar_anggota_id').value) {
      e.preventDefault();
      alert('Silakan pilih anggota terlebih dahulu.');
      document.getElementById('kasSpDaftarTrigger').click();
    }
  });
  document.getElementById('formKasPinjamanBaru')?.addEventListener('submit', function(e) {
    if (!document.getElementById('hidden_kas_pinj_anggota_id').value) {
      e.preventDefault();
      alert('Silakan pilih anggota peminjam terlebih dahulu.');
      document.getElementById('kasPinjAnggotaTrigger').click();
    }
  });
  document.getElementById('formKasBayarAngsuran')?.addEventListener('submit', function(e) {
    if (!document.getElementById('hidden_kas_angs_pinj_id').value) {
      e.preventDefault();
      alert('Silakan pilih pinjaman berjalan terlebih dahulu.');
      document.getElementById('kasAngsPinjTrigger').click();
    }
  });
});
</script>

<?php include 'footer.php'; ?>

