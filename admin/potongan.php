<?php
/**
 * Halaman Potongan Kas SP (Potongan Gaji & TPP dari Bendahara Tempat Kerja)
 * Menginput transaksi Kas SP (Simpanan, Simpanan Pendidikan, dan Angsuran Pinjaman)
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/helper.php';
require_admin();

$currentUser = current_user();

// Ambil Tahun Buku dari Pengaturan Data Koperasi
$rawKoperasi = get_setting('data_koperasi');
$koperasiData = $rawKoperasi ? json_decode($rawKoperasi, true) : [];
$tahunBukuDefault = !empty($koperasiData['tahun_buku']) ? (int)$koperasiData['tahun_buku'] : (int)date('Y');
$bulanDefault = (int)date('n');

/**
 * Helper membersihkan input nominal rupiah menjadi float
 */
function parse_potongan_nominal($val) {
    $raw = str_replace(['Rp', '.', ' ', "\xc2\xa0"], '', $val ?? '0');
    $raw = str_replace(',', '.', $raw);
    return (float)$raw;
}

/**
 * Helper menyusun string keterangan potongan: "Gaji - Bulan Tahun" atau "TPP - Bulan Tahun"
 */
function format_potongan_keterangan($metodeRaw, $bulanRaw, $tahunRaw, $fallbackTahun) {
    $metode = (strtoupper(trim($metodeRaw ?? '')) === 'TPP') ? 'TPP' : 'Gaji';
    $bulan = (int)$bulanRaw;
    if ($bulan < 1 || $bulan > 12) {
        $bulan = (int)date('n');
    }
    $tahun = (int)$tahunRaw;
    if ($tahun < 1900 || $tahun > 2100) {
        $tahun = (int)$fallbackTahun;
    }
    return $metode . ' - ' . nama_bulan($bulan) . ' ' . $tahun;
}

/**
 * Helper mem-parsing string keterangan dari DB untuk tampilan & form edit
 */
function parse_potongan_keterangan($ketRaw, $fallbackDate) {
    $ketRaw = trim($ketRaw ?? '');
    $metode = (stripos($ketRaw, 'tpp') !== false) ? 'TPP' : 'Gaji';
    $bulan = (int)date('n', strtotime($fallbackDate));
    $tahun = (int)date('Y', strtotime($fallbackDate));
    $periodeLabel = '';

    $bulanMap = [
        'januari' => 1, 'februari' => 2, 'maret' => 3, 'april' => 4,
        'mei' => 5, 'juni' => 6, 'juli' => 7, 'agustus' => 8,
        'september' => 9, 'oktober' => 10, 'november' => 11, 'desember' => 12
    ];
    if (preg_match('/(Januari|Februari|Maret|April|Mei|Juni|Juli|Agustus|September|Oktober|November|Desember)\s+(\d{4})/i', $ketRaw, $m)) {
        $bName = strtolower($m[1]);
        if (isset($bulanMap[$bName])) {
            $bulan = $bulanMap[$bName];
        }
        $tahun = (int)$m[2];
        $periodeLabel = ucfirst($bName) . ' ' . $tahun;
    }

    return [
        'metode'        => $metode,
        'bulan'         => $bulan,
        'tahun'         => $tahun,
        'periode_label' => $periodeLabel
    ];
}

// =========================================================================
// HANDLE POST ACTIONS
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';
    $petugas = $currentUser['nama_lengkap'] ?? 'Admin';

    // 1. Tambah Potongan Simpanan (Semua Setor)
    if ($action === 'tambah_potongan_simpanan') {
        $anggota_id = (int)($_POST['anggota_id'] ?? 0);
        $jenis_simpanan = $_POST['jenis_simpanan'] ?? 'wajib';
        if (!in_array($jenis_simpanan, ['pokok', 'wajib', 'sukarela'])) {
            $jenis_simpanan = 'wajib';
        }
        $nominal = parse_potongan_nominal($_POST['nominal'] ?? '0');
        $tanggal = parse_dmy_to_ymd($_POST['tanggal'] ?? '');
        $keterangan = format_potongan_keterangan(
            $_POST['keterangan'] ?? 'Gaji',
            $_POST['bulan'] ?? $bulanDefault,
            $_POST['tahun'] ?? $tahunBukuDefault,
            $tahunBukuDefault
        );

        if ($anggota_id > 0 && $nominal > 0) {
            $stmt = $db->prepare("INSERT INTO simpanan (anggota_id, jenis_simpanan, tipe_transaksi, nominal, tanggal, keterangan, petugas) VALUES (?, ?, 'setor', ?, ?, ?, ?)");
            $stmt->execute([$anggota_id, $jenis_simpanan, $nominal, $tanggal, $keterangan, $petugas]);
            set_flash('success', 'Potongan simpanan sebesar <strong>' . rupiah($nominal) . '</strong> (' . htmlspecialchars($keterangan) . ') berhasil disimpan!');
        } else {
            set_flash('error', 'Silakan pilih anggota dan masukkan nominal potongan simpanan yang valid.');
        }
        redirect('potongan.php');
    }

    // 2. Tambah Potongan Simpanan Pendidikan
    if ($action === 'tambah_potongan_pendidikan') {
        $spId = (int)($_POST['simpanan_pendidikan_id'] ?? 0);
        $nominal = parse_potongan_nominal($_POST['nominal'] ?? '0');
        $tglBayar = parse_dmy_to_ymd($_POST['tanggal_bayar'] ?? '');
        $keterangan = format_potongan_keterangan(
            $_POST['keterangan'] ?? 'Gaji',
            $_POST['bulan'] ?? $bulanDefault,
            $_POST['tahun'] ?? $tahunBukuDefault,
            $tahunBukuDefault
        );
        $catatan = trim($_POST['catatan'] ?? '');

        if ($spId > 0 && $nominal > 0) {
            $stmtSp = $db->prepare("SELECT * FROM simpanan_pendidikan WHERE id = ?");
            $stmtSp->execute([$spId]);
            $sp = $stmtSp->fetch(PDO::FETCH_ASSOC);

            if ($sp) {
                $stmtCekSetor = $db->prepare("SELECT COUNT(*) FROM simpanan_pendidikan_setoran WHERE simpanan_pendidikan_id = ?");
                $stmtCekSetor->execute([$spId]);
                $setoranKe = (int)$stmtCekSetor->fetchColumn() + 1;

                $stmtInsSetor = $db->prepare("INSERT INTO simpanan_pendidikan_setoran (simpanan_pendidikan_id, setoran_ke, nominal, tanggal_bayar, keterangan, petugas, catatan) VALUES (?, ?, ?, ?, ?, ?, ?)");
                $stmtInsSetor->execute([$spId, $setoranKe, $nominal, $tglBayar, $keterangan, $petugas, $catatan]);

                if ($setoranKe >= (int)$sp['tenor_bulan']) {
                    $db->prepare("UPDATE simpanan_pendidikan SET status = 'selesai' WHERE id = ?")->execute([$spId]);
                    set_flash('success', "Potongan setoran ke-{$setoranKe} untuk rekening {$sp['no_rekening']} berhasil dicatat. Program simpanan pendidikan dinyatakan Selesai!");
                } else {
                    set_flash('success', "Potongan setoran ke-{$setoranKe} sebesar <strong>" . rupiah($nominal) . "</strong> untuk rekening {$sp['no_rekening']} (" . htmlspecialchars($keterangan) . ") berhasil dicatat.");
                }
            } else {
                set_flash('error', 'Rekening simpanan pendidikan tidak ditemukan.');
            }
        } else {
            set_flash('error', 'Silakan pilih rekening simpanan pendidikan dan masukkan nominal setoran yang valid.');
        }
        redirect('potongan.php');
    }

    // 3. Tambah Potongan Pembayaran Angsuran Pinjaman
    if ($action === 'tambah_potongan_angsuran') {
        $pinjaman_id = (int)($_POST['pinjaman_id'] ?? 0);
        $angsuran_ke = (int)($_POST['angsuran_ke'] ?? 1);
        $angsuran_pokok = parse_potongan_nominal($_POST['angsuran_pokok'] ?? '0');
        $angsuran_bunga = parse_potongan_nominal($_POST['angsuran_bunga'] ?? '0');
        $jumlah_bayar = parse_potongan_nominal($_POST['jumlah_bayar'] ?? '0');

        if ($jumlah_bayar <= 0) {
            $jumlah_bayar = $angsuran_pokok + $angsuran_bunga;
        }

        $tanggal_bayar = parse_dmy_to_ymd($_POST['tanggal_bayar'] ?? '');
        $keterangan = format_potongan_keterangan(
            $_POST['keterangan'] ?? 'Gaji',
            $_POST['bulan'] ?? $bulanDefault,
            $_POST['tahun'] ?? $tahunBukuDefault,
            $tahunBukuDefault
        );

        if ($pinjaman_id > 0 && $jumlah_bayar > 0) {
            $stmt = $db->prepare("INSERT INTO angsuran (pinjaman_id, angsuran_ke, jumlah_bayar, angsuran_pokok, angsuran_bunga, denda, tanggal_bayar, petugas, keterangan) VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?)");
            $stmt->execute([$pinjaman_id, $angsuran_ke, $jumlah_bayar, $angsuran_pokok, $angsuran_bunga, $tanggal_bayar, $petugas, $keterangan]);

            // Cek status pelunasan pinjaman
            $stmtCheck = $db->prepare("
                SELECT p.total_harus_dibayar, COALESCE(SUM(a.jumlah_bayar), 0) as total_dibayar
                FROM pinjaman p
                LEFT JOIN angsuran a ON p.id = a.pinjaman_id
                WHERE p.id = ?
                GROUP BY p.id
            ");
            $stmtCheck->execute([$pinjaman_id]);
            $checkData = $stmtCheck->fetch();

            if ($checkData && $checkData['total_dibayar'] >= $checkData['total_harus_dibayar']) {
                $db->prepare("UPDATE pinjaman SET status = 'lunas' WHERE id = ?")->execute([$pinjaman_id]);
                set_flash('success', "Potongan angsuran ke-{$angsuran_ke} berhasil disimpan. Pinjaman dinyatakan LUNAS!");
            } else {
                set_flash('success', "Potongan angsuran ke-{$angsuran_ke} sebesar <strong>" . rupiah($jumlah_bayar) . "</strong> (" . htmlspecialchars($keterangan) . ") berhasil dicatat.");
            }
        } else {
            set_flash('error', 'Silakan pilih pinjaman berjalan dan periksa nominal pembayaran.');
        }
        redirect('potongan.php');
    }

    // 4. Edit Potongan Simpanan
    if ($action === 'edit_potongan_simpanan') {
        $id = (int)($_POST['simpanan_id'] ?? 0);
        $jenis_simpanan = $_POST['jenis_simpanan'] ?? 'wajib';
        if (!in_array($jenis_simpanan, ['pokok', 'wajib', 'sukarela'])) {
            $jenis_simpanan = 'wajib';
        }
        $nominal = parse_potongan_nominal($_POST['nominal'] ?? '0');
        $tanggal = parse_dmy_to_ymd($_POST['tanggal'] ?? '');
        $keterangan = format_potongan_keterangan(
            $_POST['keterangan'] ?? 'Gaji',
            $_POST['bulan'] ?? $bulanDefault,
            $_POST['tahun'] ?? $tahunBukuDefault,
            $tahunBukuDefault
        );

        if ($id > 0 && $nominal > 0) {
            $stmt = $db->prepare("UPDATE simpanan SET jenis_simpanan = ?, tipe_transaksi = 'setor', nominal = ?, tanggal = ?, keterangan = ? WHERE id = ?");
            $stmt->execute([$jenis_simpanan, $nominal, $tanggal, $keterangan, $id]);
            set_flash('success', 'Data potongan simpanan berhasil diperbarui.');
        } else {
            set_flash('error', 'Data potongan simpanan tidak valid.');
        }
        redirect('potongan.php');
    }

    // 5. Edit Potongan Simpanan Pendidikan
    if ($action === 'edit_potongan_pendidikan') {
        $id = (int)($_POST['setoran_id'] ?? 0);
        $nominal = parse_potongan_nominal($_POST['nominal'] ?? '0');
        $tglBayar = parse_dmy_to_ymd($_POST['tanggal_bayar'] ?? '');
        $keterangan = format_potongan_keterangan(
            $_POST['keterangan'] ?? 'Gaji',
            $_POST['bulan'] ?? $bulanDefault,
            $_POST['tahun'] ?? $tahunBukuDefault,
            $tahunBukuDefault
        );
        $catatan = trim($_POST['catatan'] ?? '');

        if ($id > 0 && $nominal > 0) {
            $stmt = $db->prepare("UPDATE simpanan_pendidikan_setoran SET nominal = ?, tanggal_bayar = ?, keterangan = ?, catatan = ? WHERE id = ?");
            $stmt->execute([$nominal, $tglBayar, $keterangan, $catatan, $id]);
            set_flash('success', 'Data potongan simpanan pendidikan berhasil diperbarui.');
        } else {
            set_flash('error', 'Data potongan simpanan pendidikan tidak valid.');
        }
        redirect('potongan.php');
    }

    // 6. Edit Potongan Angsuran Pinjaman
    if ($action === 'edit_potongan_angsuran') {
        $id = (int)($_POST['angsuran_id'] ?? 0);
        $angsuran_ke = (int)($_POST['angsuran_ke'] ?? 1);
        $angsuran_pokok = parse_potongan_nominal($_POST['angsuran_pokok'] ?? '0');
        $angsuran_bunga = parse_potongan_nominal($_POST['angsuran_bunga'] ?? '0');
        $jumlah_bayar = parse_potongan_nominal($_POST['jumlah_bayar'] ?? '0');
        if ($jumlah_bayar <= 0) {
            $jumlah_bayar = $angsuran_pokok + $angsuran_bunga;
        }
        $tanggal_bayar = parse_dmy_to_ymd($_POST['tanggal_bayar'] ?? '');
        $keterangan = format_potongan_keterangan(
            $_POST['keterangan'] ?? 'Gaji',
            $_POST['bulan'] ?? $bulanDefault,
            $_POST['tahun'] ?? $tahunBukuDefault,
            $tahunBukuDefault
        );

        if ($id > 0 && $jumlah_bayar > 0) {
            $stmtCek = $db->prepare("SELECT pinjaman_id FROM angsuran WHERE id = ?");
            $stmtCek->execute([$id]);
            $pinjId = $stmtCek->fetchColumn();

            $stmt = $db->prepare("UPDATE angsuran SET angsuran_ke = ?, jumlah_bayar = ?, angsuran_pokok = ?, angsuran_bunga = ?, tanggal_bayar = ?, keterangan = ? WHERE id = ?");
            $stmt->execute([$angsuran_ke, $jumlah_bayar, $angsuran_pokok, $angsuran_bunga, $tanggal_bayar, $keterangan, $id]);

            if ($pinjId) {
                $stmtCheck = $db->prepare("
                    SELECT p.total_harus_dibayar, COALESCE(SUM(a.jumlah_bayar), 0) as total_dibayar
                    FROM pinjaman p
                    LEFT JOIN angsuran a ON p.id = a.pinjaman_id
                    WHERE p.id = ?
                    GROUP BY p.id
                ");
                $stmtCheck->execute([$pinjId]);
                $checkData = $stmtCheck->fetch();
                if ($checkData && $checkData['total_dibayar'] >= $checkData['total_harus_dibayar']) {
                    $db->prepare("UPDATE pinjaman SET status = 'lunas' WHERE id = ?")->execute([$pinjId]);
                } else {
                    $db->prepare("UPDATE pinjaman SET status = 'berjalan' WHERE id = ?")->execute([$pinjId]);
                }
            }
            set_flash('success', 'Data potongan angsuran berhasil diperbarui.');
        } else {
            set_flash('error', 'Data potongan angsuran tidak valid.');
        }
        redirect('potongan.php');
    }

    // 7. Hapus Potongan (Simpanan / Simpanan Pendidikan / Angsuran)
    if ($action === 'hapus_potongan') {
        $modul = $_POST['modul'] ?? '';
        $itemId = (int)($_POST['item_id'] ?? 0);

        if ($itemId > 0) {
            if ($modul === 'simpanan') {
                $db->prepare("DELETE FROM simpanan WHERE id = ?")->execute([$itemId]);
                set_flash('success', 'Transaksi potongan simpanan berhasil dihapus.');
            } elseif ($modul === 'simpanan_pendidikan') {
                $stmtCek = $db->prepare("SELECT simpanan_pendidikan_id FROM simpanan_pendidikan_setoran WHERE id = ?");
                $stmtCek->execute([$itemId]);
                $spId = $stmtCek->fetchColumn();

                $db->prepare("DELETE FROM simpanan_pendidikan_setoran WHERE id = ?")->execute([$itemId]);

                if ($spId) {
                    $stmtSp = $db->prepare("SELECT tenor_bulan, status FROM simpanan_pendidikan WHERE id = ?");
                    $stmtSp->execute([$spId]);
                    $spInfo = $stmtSp->fetch();
                    $stmtCount = $db->prepare("SELECT COUNT(*) FROM simpanan_pendidikan_setoran WHERE simpanan_pendidikan_id = ?");
                    $stmtCount->execute([$spId]);
                    $cnt = (int)$stmtCount->fetchColumn();
                    if ($spInfo && $spInfo['status'] === 'selesai' && $cnt < (int)$spInfo['tenor_bulan']) {
                        $db->prepare("UPDATE simpanan_pendidikan SET status = 'aktif' WHERE id = ?")->execute([$spId]);
                    }
                }
                set_flash('success', 'Transaksi potongan simpanan pendidikan berhasil dihapus.');
            } elseif ($modul === 'angsuran') {
                $stmtCek = $db->prepare("SELECT pinjaman_id FROM angsuran WHERE id = ?");
                $stmtCek->execute([$itemId]);
                $pinjId = $stmtCek->fetchColumn();

                $db->prepare("DELETE FROM angsuran WHERE id = ?")->execute([$itemId]);

                if ($pinjId) {
                    $stmtCheck = $db->prepare("
                        SELECT p.total_harus_dibayar, COALESCE(SUM(a.jumlah_bayar), 0) as total_dibayar
                        FROM pinjaman p
                        LEFT JOIN angsuran a ON p.id = a.pinjaman_id
                        WHERE p.id = ?
                        GROUP BY p.id
                    ");
                    $stmtCheck->execute([$pinjId]);
                    $checkData = $stmtCheck->fetch();
                    if ($checkData && $checkData['total_dibayar'] < $checkData['total_harus_dibayar']) {
                        $db->prepare("UPDATE pinjaman SET status = 'berjalan' WHERE id = ?")->execute([$pinjId]);
                    }
                }
                set_flash('success', 'Transaksi potongan angsuran berhasil dihapus dan saldo tagihan telah disesuaikan.');
            } else {
                set_flash('error', 'Modul transaksi tidak dikenal.');
            }
        } else {
            set_flash('error', 'ID transaksi tidak valid.');
        }
        redirect('potongan.php');
    }
}

// =========================================================================
// AMBIL DATA REFERENSI UNTUK FORM INPUT
// =========================================================================
// 1. Anggota aktif (untuk modal Potongan Simpanan)
$daftarAnggota = $db->query("SELECT id, no_anggota, nama FROM anggota WHERE status = 'aktif' ORDER BY nama ASC")->fetchAll();

// 2. Rekening Simpanan Pendidikan aktif (untuk modal Potongan Simpanan Pendidikan)
$daftarSpAktif = $db->query("
    SELECT sp.*, a.nama AS nama_anggota, a.no_anggota,
           COUNT(sps.id) AS total_setoran_kali
    FROM simpanan_pendidikan sp
    JOIN anggota a ON sp.anggota_id = a.id
    LEFT JOIN simpanan_pendidikan_setoran sps ON sp.id = sps.simpanan_pendidikan_id
    WHERE sp.status = 'aktif'
    GROUP BY sp.id
    ORDER BY a.nama ASC, sp.id DESC
")->fetchAll();

// 3. Pinjaman Berjalan (untuk modal Potongan Angsuran Pinjaman)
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
")->fetchAll();

// =========================================================================
// AMBIL DATA RIWAYAT POTONGAN (SIMPANAN + SIMP. PENDIDIKAN + ANGSURAN)
// =========================================================================
$rowsSimpanan = $db->query("
    SELECT s.*, a.nama AS nama_anggota, a.no_anggota
    FROM simpanan s
    JOIN anggota a ON s.anggota_id = a.id
    WHERE s.tipe_transaksi = 'setor'
      AND (LOWER(COALESCE(s.keterangan, '')) LIKE '%gaji%' OR LOWER(COALESCE(s.keterangan, '')) LIKE '%tpp%')
    ORDER BY s.tanggal DESC, s.id DESC
")->fetchAll();

$rowsPendidikan = $db->query("
    SELECT sps.*, sp.no_rekening, sp.tenor_bulan, sp.anggota_id,
           a.nama AS nama_anggota, a.no_anggota
    FROM simpanan_pendidikan_setoran sps
    JOIN simpanan_pendidikan sp ON sps.simpanan_pendidikan_id = sp.id
    JOIN anggota a ON sp.anggota_id = a.id
    WHERE LOWER(COALESCE(sps.keterangan, '')) LIKE '%gaji%'
       OR LOWER(COALESCE(sps.keterangan, '')) LIKE '%tpp%'
    ORDER BY sps.tanggal_bayar DESC, sps.id DESC
")->fetchAll();

$rowsAngsuran = $db->query("
    SELECT ag.*, p.no_pinjaman, p.lama_bulan, p.anggota_id,
           a.nama AS nama_anggota, a.no_anggota
    FROM angsuran ag
    JOIN pinjaman p ON ag.pinjaman_id = p.id
    JOIN anggota a ON p.anggota_id = a.id
    WHERE LOWER(COALESCE(ag.keterangan, '')) LIKE '%gaji%'
       OR LOWER(COALESCE(ag.keterangan, '')) LIKE '%tpp%'
    ORDER BY ag.tanggal_bayar DESC, ag.id DESC
")->fetchAll();

$listPotongan = [];
$totalPotSimpanan = 0;
$totalPotPendidikan = 0;
$totalPotAngsuran = 0;

foreach ($rowsSimpanan as $s) {
    $nominalVal = (float)$s['nominal'];
    $totalPotSimpanan += $nominalVal;

    $jenisLabel = match($s['jenis_simpanan']) {
        'pokok' => 'Pokok',
        'wajib' => 'Wajib',
        'sukarela', 'manasuka' => 'Manasuka',
        default => ucfirst($s['jenis_simpanan'])
    };

    $parsedKet = parse_potongan_keterangan($s['keterangan'] ?? '', $s['tanggal']);

    $listPotongan[] = [
        'modul'          => 'simpanan',
        'id'             => (int)$s['id'],
        'tanggal'        => $s['tanggal'],
        'created_at'     => $s['created_at'] ?? ($s['tanggal'] . ' 00:00:00'),
        'jenis'          => $jenisLabel,
        'jenis_simpanan' => $s['jenis_simpanan'],
        'nama_anggota'   => $s['nama_anggota'],
        'no_anggota'     => $s['no_anggota'],
        'nominal'        => $nominalVal,
        'pokok'          => 0,
        'jasa'           => 0,
        'keterangan_raw' => $s['keterangan'] ?? '',
        'metode'         => $parsedKet['metode'],
        'bulan'          => $parsedKet['bulan'],
        'tahun'          => $parsedKet['tahun'],
        'periode_label'  => $parsedKet['periode_label'],
        'catatan'        => ''
    ];
}

foreach ($rowsPendidikan as $sp) {
    $nominalVal = (float)$sp['nominal'];
    $totalPotPendidikan += $nominalVal;
    $parsedKet = parse_potongan_keterangan($sp['keterangan'] ?? '', $sp['tanggal_bayar']);

    $listPotongan[] = [
        'modul'          => 'simpanan_pendidikan',
        'id'             => (int)$sp['id'],
        'tanggal'        => $sp['tanggal_bayar'],
        'created_at'     => $sp['created_at'] ?? ($sp['tanggal_bayar'] . ' 00:00:00'),
        'jenis'          => $sp['no_rekening'],
        'setoran_ke'     => (int)$sp['setoran_ke'],
        'tenor_bulan'    => (int)$sp['tenor_bulan'],
        'nama_anggota'   => $sp['nama_anggota'],
        'no_anggota'     => $sp['no_anggota'],
        'nominal'        => $nominalVal,
        'pokok'          => 0,
        'jasa'           => 0,
        'keterangan_raw' => $sp['keterangan'] ?? '',
        'metode'         => $parsedKet['metode'],
        'bulan'          => $parsedKet['bulan'],
        'tahun'          => $parsedKet['tahun'],
        'periode_label'  => $parsedKet['periode_label'],
        'catatan'        => $sp['catatan'] ?? ''
    ];
}

foreach ($rowsAngsuran as $ag) {
    $nominalVal = (float)$ag['jumlah_bayar'];
    $totalPotAngsuran += $nominalVal;
    $parsedKet = parse_potongan_keterangan($ag['keterangan'] ?? '', $ag['tanggal_bayar']);

    $listPotongan[] = [
        'modul'          => 'angsuran',
        'id'             => (int)$ag['id'],
        'tanggal'        => $ag['tanggal_bayar'],
        'created_at'     => $ag['created_at'] ?? ($ag['tanggal_bayar'] . ' 00:00:00'),
        'jenis'          => $ag['no_pinjaman'],
        'angsuran_ke'    => (int)$ag['angsuran_ke'],
        'lama_bulan'     => (int)$ag['lama_bulan'],
        'nama_anggota'   => $ag['nama_anggota'],
        'no_anggota'     => $ag['no_anggota'],
        'nominal'        => $nominalVal,
        'pokok'          => (float)$ag['angsuran_pokok'],
        'jasa'           => (float)$ag['angsuran_bunga'],
        'keterangan_raw' => $ag['keterangan'] ?? '',
        'metode'         => $parsedKet['metode'],
        'bulan'          => $parsedKet['bulan'],
        'tahun'          => $parsedKet['tahun'],
        'periode_label'  => $parsedKet['periode_label'],
        'catatan'        => ''
    ];
}

// Urutkan terbaru di paling atas
usort($listPotongan, function($a, $b) {
    $cmpTgl = strcmp($b['tanggal'], $a['tanggal']);
    if ($cmpTgl !== 0) return $cmpTgl;
    $cmpCreated = strcmp($b['created_at'], $a['created_at']);
    if ($cmpCreated !== 0) return $cmpCreated;
    return $b['id'] <=> $a['id'];
});

$totalPotSemua = $totalPotSimpanan + $totalPotPendidikan + $totalPotAngsuran;

$pageTitle = 'Potongan Gaji & TPP';
$pageSubtitle = 'Input transaksi Kas SP dari potongan langsung oleh bendahara tempat kerja';
$activePage = 'potongan';

require_once __DIR__ . '/header.php';
?>

<!-- Ringkasan Potongan Kas SP -->
<div class="stats-grid">
  <div class="stat-card">
    <div>
      <div class="stat-title">Potongan Simpanan</div>
      <div class="stat-value text-green"><?= rupiah($totalPotSimpanan) ?></div>
      <div class="stat-hint">Pokok, Wajib, & Manasuka</div>
    </div>
    <div class="stat-icon green">
      <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 9V7a2 2 0 00-2-2H5a2 2 0 00-2 2v6a2 2 0 002 2h2m2 4h10a2 2 0 002-2v-6a2 2 0 00-2-2H9a2 2 0 00-2 2v6a2 2 0 002 2zm7-5a2 2 0 11-4 0 2 2 0 014 0z"/></svg>
    </div>
  </div>

  <div class="stat-card">
    <div>
      <div class="stat-title">Potongan Simp. Pendidikan</div>
      <div class="stat-value text-blue"><?= rupiah($totalPotPendidikan) ?></div>
      <div class="stat-hint">Setoran rekening berjangka</div>
    </div>
    <div class="stat-icon blue">
      <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 14l9-5-9-5-9 5 9 5zm0 0l6.16-3.422a12.083 12.083 0 01.665 6.479A11.952 11.952 0 0012 20.055a11.952 11.952 0 00-6.824-2.998 12.078 12.078 0 01.665-6.479L12 14zm-4 6v-7.5l4-2.222"/></svg>
    </div>
  </div>

  <div class="stat-card">
    <div>
      <div class="stat-title">Potongan Angsuran Pinjaman</div>
      <div class="stat-value text-green"><?= rupiah($totalPotAngsuran) ?></div>
      <div class="stat-hint">Total pokok & jasa masuk</div>
    </div>
    <div class="stat-icon amber">
      <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"/></svg>
    </div>
  </div>

  <div class="stat-card">
    <div>
      <div class="stat-title">Total Potongan Kas SP</div>
      <div class="stat-value"><?= rupiah($totalPotSemua) ?></div>
      <div class="stat-hint">Akumulasi potongan Gaji & TPP</div>
    </div>
    <div class="stat-icon green">
      <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 14l6-6m-5.5.5h.01m4.99 5h.01M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16l3.5-2 3.5 2 3.5-2 3.5 2z"/></svg>
    </div>
  </div>
</div>

<!-- Main Table Card -->
<div class="card">
  <div class="card-header" style="flex-wrap: wrap; gap: 12px;">
    <h3>Daftar Riwayat Potongan Kas SP</h3>
    <div class="card-header-actions" style="flex-wrap: wrap; gap: 8px;">
      <input type="text" class="form-control" style="width: 220px; padding: 7px 12px; font-size: 0.85rem;" placeholder="Cari nama, jenis, keterangan..." data-table-search="tablePotongan">
      <button type="button" class="btn btn-primary" onclick="openModal('modalPotonganSimpanan')">
        <svg width="17" height="17" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
        Input Simpanan
      </button>
      <button type="button" class="btn btn-secondary" style="border: 1px solid #bfdbfe; background: #eff6ff; color: #1e40af;" onclick="openModal('modalPotonganPendidikan')">
        <svg width="17" height="17" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
        Input Simp. Pendidikan
      </button>
      <button type="button" class="btn btn-secondary" style="border: 1px solid #ddd6fe; background: #f5f3ff; color: #5b21b6;" onclick="openModal('modalPotonganPinjaman')">
        <svg width="17" height="17" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
        Input Pembayaran Pinjaman
      </button>
    </div>
  </div>

  <div class="table-freeze-container">
    <table class="table" id="tablePotongan">
      <thead>
        <tr>
          <th style="width: 115px;">Tanggal</th>
          <th style="width: 170px;">Jenis</th>
          <th>Nama</th>
          <th style="text-align: right; width: 175px;">Nominal (Rp)</th>
          <th style="width: 200px;">Keterangan</th>
          <th style="width: 90px; text-align: center;">Aksi</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($listPotongan)): ?>
          <tr><td colspan="6" style="text-align:center; padding:32px; color:var(--text-subtle);">Belum ada catatan transaksi potongan Gaji / TPP.</td></tr>
        <?php else: ?>
          <?php foreach ($listPotongan as $row): ?>
            <tr>
              <td style="white-space: nowrap;"><?= tgl_dmy($row['tanggal']) ?></td>
              <td>
                <?php if ($row['modul'] === 'simpanan'): ?>
                  <span class="badge badge-info" style="font-weight: 700;"><?= htmlspecialchars($row['jenis']) ?></span>
                <?php elseif ($row['modul'] === 'simpanan_pendidikan'): ?>
                  <div style="font-weight: 700; color: #1e40af;"><?= htmlspecialchars($row['jenis']) ?></div>
                  <small style="color: var(--text-muted);">Setoran ke-<?= $row['setoran_ke'] ?>/<?= $row['tenor_bulan'] ?></small>
                <?php else: ?>
                  <div style="font-weight: 700; color: var(--secondary);"><?= htmlspecialchars($row['jenis']) ?></div>
                  <small style="color: var(--text-muted);">Angsuran ke-<?= $row['angsuran_ke'] ?>/<?= $row['lama_bulan'] ?></small>
                <?php endif; ?>
              </td>
              <td>
                <div style="font-weight: 600; color: var(--secondary);"><?= htmlspecialchars($row['nama_anggota']) ?></div>
                <small style="color: var(--text-muted);"><?= htmlspecialchars($row['no_anggota']) ?></small>
              </td>
              <?php if ($row['modul'] === 'angsuran'): ?>
                <td class="table-amount" style="white-space: nowrap;">
                  <div class="text-green" style="font-weight: 700;"><?= nominal($row['nominal']) ?></div>
                  <div style="font-size: 0.76rem; color: var(--text-muted); margin-top: 2px; line-height: 1.35;">
                    Pokok: <strong><?= nominal($row['pokok']) ?></strong>
                  </div>
                  <div style="font-size: 0.76rem; color: var(--text-muted); line-height: 1.35;">
                    Jasa: <strong><?= nominal($row['jasa']) ?></strong>
                  </div>
                </td>
              <?php else: ?>
                <td class="table-amount text-green" style="font-weight: 700; white-space: nowrap;">
                  <?= nominal($row['nominal']) ?>
                </td>
              <?php endif; ?>
              <td>
                <div style="display: flex; align-items: center; gap: 6px; flex-wrap: wrap;">
                  <?php if ($row['metode'] === 'TPP'): ?>
                    <span class="badge badge-warning" style="font-size:0.75rem; font-weight:700;">TPP</span>
                  <?php else: ?>
                    <span class="badge" style="font-size:0.75rem; font-weight:700; background-color:#8b5cf6; color:#fff;">Gaji</span>
                  <?php endif; ?>
                  <?php if ($row['periode_label'] !== ''): ?>
                    <span style="font-size: 0.82rem; color: var(--secondary); font-weight: 600;">
                      <?= htmlspecialchars($row['periode_label']) ?>
                    </span>
                  <?php endif; ?>
                </div>
                <?php if (!empty($row['catatan'])): ?>
                  <div style="font-size: 0.75rem; color: var(--text-muted); margin-top: 3px;"><?= htmlspecialchars($row['catatan']) ?></div>
                <?php endif; ?>
              </td>
              <td style="text-align: center; white-space: nowrap;">
                <div style="display: inline-flex; gap: 6px; align-items: center; justify-content: center;">
                  <button type="button" class="btn btn-outline btn-sm" style="color: var(--primary); border-color: #a7f3d0; padding: 4px 8px;"
                          onclick='openEditPotongan(<?= json_encode([
                            "modul" => $row["modul"],
                            "id" => $row["id"],
                            "nama_anggota" => $row["nama_anggota"],
                            "no_anggota" => $row["no_anggota"],
                            "jenis" => $row["jenis"],
                            "jenis_simpanan" => $row["jenis_simpanan"] ?? "",
                            "angsuran_ke" => $row["angsuran_ke"] ?? 1,
                            "lama_bulan" => $row["lama_bulan"] ?? 0,
                            "nominal" => $row["nominal"],
                            "nominal_formatted" => number_format($row["nominal"], 0, ",", "."),
                            "pokok_formatted" => number_format($row["pokok"], 0, ",", "."),
                            "jasa_formatted" => number_format($row["jasa"], 0, ",", "."),
                            "tanggal_dmy" => tgl_dmy($row["tanggal"]),
                            "tanggal_ymd" => $row["tanggal"],
                            "metode" => $row["metode"],
                            "bulan" => $row["bulan"],
                            "tahun" => $row["tahun"],
                            "catatan" => $row["catatan"] ?? ""
                          ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'
                          title="Edit Potongan">
                    <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                  </button>
                  <button type="button" class="btn btn-outline btn-sm" style="color: var(--danger); border-color: #fee2e2; padding: 4px 8px;"
                          onclick="openHapusPotongan('<?= $row['modul'] ?>', <?= $row['id'] ?>, '<?= htmlspecialchars(addslashes($row['nama_anggota'])) ?>', '<?= htmlspecialchars(addslashes($row['jenis'])) ?>', '<?= rupiah($row['nominal']) ?>')"
                          title="Hapus Potongan">
                    <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
                  </button>
                </div>
              </td>
            </tr>
          <?php endforeach; ?>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL 1: INPUT POTONGAN SIMPANAN (TANPA TIPE TRANSAKSI - OTOMATIS SETOR)   -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="modalPotonganSimpanan">
  <div class="modal-card">
    <div class="modal-header">
      <div>
        <h3 style="margin: 0;">Input Potongan Simpanan Baru</h3>
        <p style="margin: 2px 0 0 0; font-size: 0.82rem; color: var(--text-muted);">Setoran simpanan anggota melalui potongan Gaji / TPP bendahara</p>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalPotonganSimpanan')">&times;</button>
    </div>
    <form method="POST" action="potongan.php" id="formPotonganSimpanan">
      <input type="hidden" name="action" value="tambah_potongan_simpanan">
      <div class="modal-body">

        <!-- Pilih Anggota Koperasi (Searchable + Keyboard Arrow & Enter) -->
        <div class="form-group" style="position: relative;">
          <label class="form-label">Pilih Anggota Koperasi *</label>
          <input type="hidden" name="anggota_id" id="hidden_pot_simp_anggota_id" required>

          <div id="potSimpAnggotaTrigger" class="form-control" style="cursor: pointer; display: flex; align-items: center; justify-content: space-between; min-height: 42px; padding: 8px 12px; background: #fff; user-select: none;">
            <span id="potSimpAnggotaTriggerText" style="color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">
              -- Cari & Pilih Anggota --
            </span>
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="color: var(--text-muted); flex-shrink: 0; margin-left: 8px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
          </div>

          <div id="potSimpAnggotaMenu" style="display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1px solid var(--border-color); border-radius: var(--radius-sm); box-shadow: 0 10px 25px -5px rgba(0,0,0,0.12); z-index: 1050; overflow: hidden;">
            <div style="padding: 10px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
              <div style="position: relative; display: flex; align-items: center;">
                <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="position: absolute; left: 10px; color: var(--text-muted); pointer-events: none;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                <input type="text" id="potSimpAnggotaSearch" class="form-control form-control-sm" placeholder="Ketik nama atau nomor anggota..." style="padding-left: 32px; font-size: 0.84rem;" autocomplete="off">
              </div>
            </div>
            <div id="potSimpAnggotaList" style="max-height: 220px; overflow-y: auto;">
              <div class="pot-simp-anggota-opt" data-id="" data-text="" style="padding: 10px 14px; cursor: pointer; color: var(--text-muted); font-size: 0.85rem; border-bottom: 1px solid #f1f5f9;">
                -- Batalkan Pilihan --
              </div>
              <?php foreach ($daftarAnggota as $ag):
                $searchKey = strtolower($ag['no_anggota'] . ' ' . $ag['nama']);
              ?>
                <div class="pot-simp-anggota-opt"
                     data-id="<?= $ag['id'] ?>"
                     data-nama="<?= htmlspecialchars($ag['nama']) ?>"
                     data-no="<?= htmlspecialchars($ag['no_anggota']) ?>"
                     data-text="<?= htmlspecialchars($searchKey) ?>"
                     style="padding: 10px 14px; cursor: pointer; border-bottom: 1px solid #f1f5f9; transition: background 0.15s ease;">
                  <div style="font-weight: 700; color: var(--secondary); font-size: 0.88rem;"><?= htmlspecialchars($ag['nama']) ?></div>
                  <div style="font-size: 0.75rem; color: var(--text-muted); margin-top: 2px;">
                    No. Anggota: <strong style="color: var(--primary);"><?= htmlspecialchars($ag['no_anggota']) ?></strong>
                  </div>
                </div>
              <?php endforeach; ?>
              <div id="potSimpAnggotaEmpty" class="is-empty-notice" style="display: none; padding: 16px; text-align: center; color: var(--text-muted); font-size: 0.82rem;">
                Tidak ada anggota yang cocok dengan pencarian.
              </div>
            </div>
          </div>
        </div>

        <!-- Jenis Simpanan (Radio Pill Horizontal) -->
        <div class="form-group">
          <label class="form-label" style="font-weight: 600; display: block; margin-bottom: 6px;">Jenis Simpanan *</label>
          <div class="radio-pill-group">
            <label class="radio-pill-box">
              <input type="radio" name="jenis_simpanan" value="wajib" checked>
              <span class="radio-pill-text">Simpanan Wajib</span>
            </label>
            <label class="radio-pill-box">
              <input type="radio" name="jenis_simpanan" value="sukarela">
              <span class="radio-pill-text">Simpanan Manasuka</span>
            </label>
            <label class="radio-pill-box">
              <input type="radio" name="jenis_simpanan" value="pokok">
              <span class="radio-pill-text">Simpanan Pokok</span>
            </label>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Nominal (Rp) *</label>
            <input type="text" name="nominal" id="pot_simp_nominal" class="form-control" placeholder="Contoh: Rp 100.000" oninput="formatRupiahInput(this)" required style="font-weight: 700; color: var(--secondary);">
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

        <!-- Keterangan: Opsi Gaji atau TPP -->
        <div class="form-group">
          <label class="form-label" style="font-weight: 600; display: block; margin-bottom: 6px;">Keterangan *</label>
          <div class="radio-pill-group">
            <label class="radio-pill-box">
              <input type="radio" name="keterangan" value="Gaji" checked>
              <span class="radio-pill-text">Gaji</span>
            </label>
            <label class="radio-pill-box">
              <input type="radio" name="keterangan" value="TPP">
              <span class="radio-pill-text">TPP</span>
            </label>
          </div>
        </div>

        <!-- Bulan (1-12) & Tahun Manual -->
        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Bulan (1-12) *</label>
            <input type="number" name="bulan" class="form-control" min="1" max="12" value="<?= $bulanDefault ?>" placeholder="1 - 12" required style="font-weight: 700;">
          </div>
          <div class="form-col form-group">
            <label class="form-label">Tahun *</label>
            <input type="number" name="tahun" class="form-control" min="2000" max="2099" value="<?= $tahunBukuDefault ?>" placeholder="Contoh: <?= $tahunBukuDefault ?>" required style="font-weight: 700;">
          </div>
        </div>

      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalPotonganSimpanan')">Batal</button>
        <button type="submit" class="btn btn-primary">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
          Simpan Transaksi
        </button>
      </div>
    </form>
  </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL 2: INPUT POTONGAN SIMPANAN PENDIDIKAN                               -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="modalPotonganPendidikan">
  <div class="modal-card" style="max-width: 580px;">
    <div class="modal-header">
      <div>
        <h3 style="margin: 0;">Form Potongan Simpanan Pendidikan</h3>
        <p style="margin: 2px 0 0 0; font-size: 0.82rem; color: var(--text-muted);">Pencatatan setoran simpanan pendidikan melalui potongan Gaji / TPP</p>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalPotonganPendidikan')">&times;</button>
    </div>
    <form method="POST" action="potongan.php" id="formPotonganPendidikan">
      <input type="hidden" name="action" value="tambah_potongan_pendidikan">
      <div class="modal-body">

        <!-- Pilih Rekening Simpanan Pendidikan (Searchable + Keyboard Arrow & Enter) -->
        <div class="form-group" style="position: relative;">
          <label class="form-label">Pilih Rekening Simpanan Pendidikan *</label>
          <input type="hidden" name="simpanan_pendidikan_id" id="hidden_pot_pend_id" required>

          <div id="potPendRekTrigger" class="form-control" style="cursor: pointer; display: flex; align-items: center; justify-content: space-between; min-height: 42px; padding: 8px 12px; background: #fff; user-select: none;">
            <span id="potPendRekTriggerText" style="color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">
              -- Cari & Pilih Rekening Anggota --
            </span>
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="color: var(--text-muted); flex-shrink: 0; margin-left: 8px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
          </div>

          <div id="potPendRekMenu" style="display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1px solid var(--border-color); border-radius: var(--radius-sm); box-shadow: 0 10px 25px -5px rgba(0,0,0,0.12); z-index: 1050; overflow: hidden;">
            <div style="padding: 10px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
              <div style="position: relative; display: flex; align-items: center;">
                <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="position: absolute; left: 10px; color: var(--text-muted); pointer-events: none;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                <input type="text" id="potPendRekSearch" class="form-control form-control-sm" placeholder="Ketik no. rekening atau nama anggota..." style="padding-left: 32px; font-size: 0.84rem;" autocomplete="off">
              </div>
            </div>
            <div id="potPendRekList" style="max-height: 240px; overflow-y: auto;">
              <div class="pot-pend-rek-opt" data-id="" data-text="" style="padding: 10px 14px; cursor: pointer; color: var(--text-muted); font-size: 0.85rem; border-bottom: 1px solid #f1f5f9;">
                -- Batalkan Pilihan --
              </div>
              <?php foreach ($daftarSpAktif as $sp):
                $searchKey = strtolower($sp['no_rekening'] . ' ' . $sp['nama_anggota'] . ' ' . $sp['no_anggota']);
              ?>
                <div class="pot-pend-rek-opt"
                     data-id="<?= $sp['id'] ?>"
                     data-rekening="<?= htmlspecialchars($sp['no_rekening']) ?>"
                     data-nama="<?= htmlspecialchars($sp['nama_anggota']) ?>"
                     data-no="<?= htmlspecialchars($sp['no_anggota']) ?>"
                     data-target="<?= $sp['target_dana'] ?>"
                     data-tenor="<?= $sp['tenor_bulan'] ?>"
                     data-setoran="<?= $sp['setoran_bulanan'] ?>"
                     data-setoranke="<?= $sp['total_setoran_kali'] + 1 ?>"
                     data-text="<?= htmlspecialchars($searchKey) ?>"
                     style="padding: 10px 14px; cursor: pointer; border-bottom: 1px solid #f1f5f9; transition: background 0.15s ease;">
                  <div style="display: flex; justify-content: space-between; align-items: center;">
                    <span style="font-weight: 700; color: var(--secondary); font-size: 0.88rem;">
                      <?= htmlspecialchars($sp['no_rekening']) ?> - <?= htmlspecialchars($sp['nama_anggota']) ?>
                    </span>
                    <span class="badge badge-info" style="font-size: 0.74rem; font-weight: 700;">
                      ke-<?= $sp['total_setoran_kali'] + 1 ?>/<?= $sp['tenor_bulan'] ?>
                    </span>
                  </div>
                  <div style="font-size: 0.75rem; color: var(--text-muted); margin-top: 2px;">
                    No. Angg: <?= htmlspecialchars($sp['no_anggota']) ?> &bull; Setoran: <strong style="color: var(--primary);"><?= rupiah($sp['setoran_bulanan']) ?>/bln</strong>
                  </div>
                </div>
              <?php endforeach; ?>
              <div id="potPendRekEmpty" class="is-empty-notice" style="display: none; padding: 16px; text-align: center; color: var(--text-muted); font-size: 0.82rem;">
                Tidak ada rekening aktif yang cocok dengan pencarian.
              </div>
            </div>
          </div>
        </div>

        <div id="boxInfoPotPend" style="display: none; background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 8px; padding: 12px 14px; margin-bottom: 16px; font-size: 0.85rem;">
          <div style="display: flex; justify-content: space-between; margin-bottom: 4px;">
            <span style="color: #1e40af;">Target Dana: <strong id="infoPotPendTarget">Rp 0</strong></span>
            <span style="color: #1e40af;">Tenor: <strong id="infoPotPendTenor">0 Bulan</strong></span>
          </div>
          <div style="color: #1e3a8a;">
            Pembayaran untuk: <strong id="infoPotPendBulanKe" style="color: #047857;">Bulan ke-X</strong>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Nominal Setoran (Rp) *</label>
            <input type="text" name="nominal" id="pot_pend_nominal" class="form-control" placeholder="Contoh: Rp 248.700" oninput="formatRupiahInput(this)" required style="font-weight: 700; color: #047857;">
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

        <!-- Keterangan: Opsi Gaji atau TPP -->
        <div class="form-group">
          <label class="form-label" style="font-weight: 600; display: block; margin-bottom: 6px;">Keterangan *</label>
          <div class="radio-pill-group">
            <label class="radio-pill-box">
              <input type="radio" name="keterangan" value="Gaji" checked>
              <span class="radio-pill-text">Gaji</span>
            </label>
            <label class="radio-pill-box">
              <input type="radio" name="keterangan" value="TPP">
              <span class="radio-pill-text">TPP</span>
            </label>
          </div>
        </div>

        <!-- Bulan (1-12) & Tahun Manual -->
        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Bulan (1-12) *</label>
            <input type="number" name="bulan" class="form-control" min="1" max="12" value="<?= $bulanDefault ?>" placeholder="1 - 12" required style="font-weight: 700;">
          </div>
          <div class="form-col form-group">
            <label class="form-label">Tahun *</label>
            <input type="number" name="tahun" class="form-control" min="2000" max="2099" value="<?= $tahunBukuDefault ?>" placeholder="Contoh: <?= $tahunBukuDefault ?>" required style="font-weight: 700;">
          </div>
        </div>

        <div class="form-group">
          <label class="form-label">Catatan Tambahan (Opsional)</label>
          <input type="text" name="catatan" class="form-control" placeholder="Contoh: Daftar potongan kolektif bendahara">
        </div>

      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalPotonganPendidikan')">Batal</button>
        <button type="submit" class="btn btn-primary">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
          Proses Setoran
        </button>
      </div>
    </form>
  </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL 3: INPUT POTONGAN PEMBAYARAN PINJAMAN (ANGSURAN)                    -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="modalPotonganPinjaman">
  <div class="modal-card" style="max-width: 580px;">
    <div class="modal-header">
      <div>
        <h3 style="margin: 0;">Form Pembayaran Angsuran (Potongan)</h3>
        <p style="margin: 2px 0 0 0; font-size: 0.82rem; color: var(--text-muted);">Pembayaran angsuran pinjaman melalui potongan Gaji / TPP</p>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalPotonganPinjaman')">&times;</button>
    </div>
    <form method="POST" action="potongan.php" id="formPotonganPinjaman">
      <input type="hidden" name="action" value="tambah_potongan_angsuran">
      <input type="hidden" name="pinjaman_id" id="hidden_pot_pinj_id" required>
      <input type="hidden" name="angsuran_ke" id="hidden_pot_pinj_ke" value="1">
      <div class="modal-body">

        <!-- Pilih Pinjaman Berjalan (Searchable + Keyboard Arrow & Enter) -->
        <div class="form-group" style="position: relative; z-index: 100;">
          <label class="form-label">Pilih Pinjaman Berjalan *</label>

          <div id="potPinjTrigger" class="form-control" style="cursor: pointer; display: flex; align-items: center; justify-content: space-between; min-height: 42px; padding: 8px 12px; background: #fff; user-select: none;">
            <span id="potPinjTriggerText" style="color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">
              -- Klik untuk Memilih Pinjaman Berjalan --
            </span>
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="color: var(--text-muted); flex-shrink: 0; margin-left: 8px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
          </div>

          <div id="potPinjMenu" style="display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1.5px solid var(--border-color); border-radius: var(--radius-sm); box-shadow: 0 14px 35px -5px rgba(0,0,0,0.18); z-index: 2000; overflow: hidden;">
            <div style="padding: 10px 12px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
              <div style="position: relative; display: flex; align-items: center;">
                <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="position: absolute; left: 10px; color: var(--text-muted); pointer-events: none;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                <input type="text" id="potPinjSearch" class="form-control form-control-sm" placeholder="Ketik nama anggota atau no. pinjaman..." style="padding-left: 32px; font-size: 0.85rem;" autocomplete="off">
              </div>
            </div>
            <div id="potPinjList" style="max-height: 290px; overflow-y: auto;">
              <div class="pot-pinj-opt" data-id="" data-text="" style="padding: 10px 14px; cursor: pointer; color: var(--text-muted); font-size: 0.85rem; border-bottom: 1px solid #f1f5f9;">
                &larr; Batalkan Pilihan Pinjaman
              </div>
              <?php foreach ($pinjamanBerjalan as $pb):
                $sisaPokokItem = max(0, (float)$pb['jumlah_pinjaman'] - (float)$pb['pokok_dibayar']);
                $nextKe = (int)$pb['kali_angsuran'] + 1;
                $searchKeyword = strtolower($pb['no_pinjaman'] . ' ' . $pb['nama_anggota'] . ' ' . $pb['no_anggota']);
              ?>
                <div class="pot-pinj-opt"
                     data-id="<?= $pb['id'] ?>"
                     data-no-pinjaman="<?= htmlspecialchars($pb['no_pinjaman']) ?>"
                     data-nama="<?= htmlspecialchars($pb['nama_anggota']) ?>"
                     data-no-anggota="<?= htmlspecialchars($pb['no_anggota']) ?>"
                     data-plafon="<?= (float)$pb['jumlah_pinjaman'] ?>"
                     data-tenor="<?= (int)$pb['lama_bulan'] ?>"
                     data-terbayar="<?= (int)$pb['kali_angsuran'] ?>"
                     data-next-ke="<?= $nextKe ?>"
                     data-sisa-pokok="<?= $sisaPokokItem ?>"
                     data-pokok="<?= round((float)$pb['angsuran_pokok']) ?>"
                     data-bunga="<?= round((float)$pb['angsuran_bunga']) ?>"
                     data-text="<?= htmlspecialchars($searchKeyword) ?>"
                     style="padding: 10px 14px; border-bottom: 1px solid #f1f5f9; cursor: pointer;">
                  <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px;">
                    <span style="font-weight: 700; color: var(--secondary); font-size: 0.88rem;">
                      <?= htmlspecialchars($pb['no_pinjaman']) ?> - <?= htmlspecialchars($pb['nama_anggota']) ?>
                    </span>
                    <span class="badge badge-info" style="font-size: 0.75rem; font-weight: 700; white-space: nowrap;">
                      <?= $nextKe ?>/<?= $pb['lama_bulan'] ?>
                    </span>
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
              <div id="potPinjEmpty" class="is-empty-notice" style="display: none; padding: 20px; text-align: center; color: var(--text-muted); font-size: 0.85rem;">
                Tidak ada pinjaman berjalan yang cocok dengan pencarian.
              </div>
            </div>
          </div>
        </div>

        <!-- Detail & Input Angsuran (Muncul Setelah Pinjaman Dipilih) -->
        <div id="potPinjPlaceholder" style="background-color: #f8fafc; padding: 18px; text-align: center; border-radius: var(--radius-sm); color: var(--text-muted); font-size: 0.85rem; margin-bottom: 8px;">
          Pilih atau cari salah satu pinjaman berjalan di atas untuk memuat rincian pokok, jasa, dan memproses potongan angsuran.
        </div>

        <div id="potPinjDetailFields" style="display: none;">
          <div style="background-color: var(--primary-light); border: 1px solid var(--primary-border); border-radius: var(--radius-sm); padding: 12px 14px; margin-bottom: 14px; font-size: 0.84rem;">
            <div style="font-weight: 700; color: var(--primary-dark); margin-bottom: 4px;">Detail Pinjaman Terpilih:</div>
            <div style="display: flex; justify-content: space-between; flex-wrap: wrap; gap: 6px;">
              <span>Plafon: <strong id="detPotPinjPlafon">Rp 0</strong></span>
              <span>Tenor: <strong id="detPotPinjTenor">-</strong></span>
              <span>Sisa Pokok: <strong id="detPotPinjSisaPokok" class="text-red">Rp 0</strong></span>
            </div>
          </div>

          <div class="form-group">
            <label class="form-label">Angsuran Ke-</label>
            <input type="text" id="display_pot_pinj_ke" class="form-control" readonly style="background-color: #f8fafc; font-weight: 700;">
          </div>

          <div class="form-row">
            <div class="form-col form-group">
              <label class="form-label">Angsuran Pokok (Rp) *</label>
              <input type="text" name="angsuran_pokok" id="pot_pinj_pokok" class="form-control" oninput="hitungTotalPotPinjaman(this)" style="font-weight: 700; color: var(--secondary);" required>
            </div>
            <div class="form-col form-group">
              <label class="form-label">Angsuran Jasa / Bunga (Rp) *</label>
              <input type="text" name="angsuran_bunga" id="pot_pinj_bunga" class="form-control" oninput="hitungTotalPotPinjaman(this)" style="font-weight: 700; color: var(--secondary);" required>
            </div>
          </div>

          <div class="form-group">
            <label class="form-label">Total Pembayaran (Rp) *</label>
            <input type="text" name="jumlah_bayar" id="pot_pinj_total" class="form-control" readonly style="font-weight: 800; font-size: 1.05rem; color: var(--primary-dark); background-color: #ecfdf5; border-color: #a7f3d0;" required>
            <small style="color: var(--text-muted); font-size: 0.78rem;">Otomatis dihitung dari Angsuran Pokok + Jasa</small>
          </div>

          <div class="form-group">
            <label class="form-label">Tanggal Bayar *</label>
            <div class="input-date-dmy" style="position: relative; display: flex; align-items: center;">
              <input type="text" name="tanggal_bayar" class="form-control date-dmy-input" value="<?= date('d/m/Y') ?>" placeholder="dd/mm/yyyy" maxlength="10" oninput="formatDmyInput(this)" required style="padding-right: 40px; font-weight: 600;">
              <button type="button" class="btn-date-picker" tabindex="-1" onclick="triggerDatePicker(this)" style="position: absolute; right: 4px; background: none; border: none; padding: 6px 8px; cursor: pointer; color: var(--text-muted); display: flex; align-items: center;" title="Buka Kalender">
                <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
              </button>
              <input type="date" class="native-date-hidden" tabindex="-1" value="<?= date('Y-m-d') ?>" onchange="syncNativeToDmy(this)" style="position: absolute; right: 0; bottom: 0; width: 0; height: 0; opacity: 0; border: none; pointer-events: none;">
            </div>
          </div>

          <!-- Keterangan: Opsi Gaji atau TPP -->
          <div class="form-group">
            <label class="form-label" style="font-weight: 600; display: block; margin-bottom: 6px;">Keterangan *</label>
            <div class="radio-pill-group">
              <label class="radio-pill-box">
                <input type="radio" name="keterangan" value="Gaji" checked>
                <span class="radio-pill-text">Gaji</span>
              </label>
              <label class="radio-pill-box">
                <input type="radio" name="keterangan" value="TPP">
                <span class="radio-pill-text">TPP</span>
              </label>
            </div>
          </div>

          <!-- Bulan (1-12) & Tahun Manual -->
          <div class="form-row">
            <div class="form-col form-group">
              <label class="form-label">Bulan (1-12) *</label>
              <input type="number" name="bulan" class="form-control" min="1" max="12" value="<?= $bulanDefault ?>" placeholder="1 - 12" required style="font-weight: 700;">
            </div>
            <div class="form-col form-group">
              <label class="form-label">Tahun *</label>
              <input type="number" name="tahun" class="form-control" min="2000" max="2099" value="<?= $tahunBukuDefault ?>" placeholder="Contoh: <?= $tahunBukuDefault ?>" required style="font-weight: 700;">
            </div>
          </div>
        </div>

      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalPotonganPinjaman')">Batal</button>
        <button type="submit" class="btn btn-primary" id="btnSubmitPotPinjaman" disabled>
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
          Proses Pembayaran Angsuran
        </button>
      </div>
    </form>
  </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL EDIT: POTONGAN SIMPANAN                                             -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="modalEditPotSimpanan">
  <div class="modal-card">
    <div class="modal-header">
      <h3 style="margin: 0;">Edit Potongan Simpanan</h3>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalEditPotSimpanan')">&times;</button>
    </div>
    <form method="POST" action="potongan.php">
      <input type="hidden" name="action" value="edit_potongan_simpanan">
      <input type="hidden" name="simpanan_id" id="edit_pot_simp_id">
      <div class="modal-body">
        <div class="form-group">
          <label class="form-label">Anggota Koperasi</label>
          <div style="background: #f8fafc; border: 1.5px solid var(--border-color); border-radius: var(--radius-sm); padding: 10px 14px;">
            <div id="edit_pot_simp_nama" style="font-weight: 700; color: var(--secondary);">-</div>
            <div id="edit_pot_simp_no" style="font-size: 0.78rem; color: var(--text-muted);">-</div>
          </div>
        </div>

        <div class="form-group">
          <label class="form-label" style="font-weight: 600; display: block; margin-bottom: 6px;">Jenis Simpanan *</label>
          <div class="radio-pill-group">
            <label class="radio-pill-box">
              <input type="radio" name="jenis_simpanan" value="wajib" id="edit_pot_js_wajib">
              <span class="radio-pill-text">Simpanan Wajib</span>
            </label>
            <label class="radio-pill-box">
              <input type="radio" name="jenis_simpanan" value="sukarela" id="edit_pot_js_sukarela">
              <span class="radio-pill-text">Simpanan Manasuka</span>
            </label>
            <label class="radio-pill-box">
              <input type="radio" name="jenis_simpanan" value="pokok" id="edit_pot_js_pokok">
              <span class="radio-pill-text">Simpanan Pokok</span>
            </label>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Nominal (Rp) *</label>
            <input type="text" name="nominal" id="edit_pot_simp_nominal" class="form-control" oninput="formatRupiahInput(this)" required style="font-weight: 700;">
          </div>
          <div class="form-col form-group">
            <label class="form-label">Tanggal Transaksi *</label>
            <div class="input-date-dmy" style="position: relative; display: flex; align-items: center;">
              <input type="text" name="tanggal" id="edit_pot_simp_tgl" class="form-control date-dmy-input" placeholder="dd/mm/yyyy" maxlength="10" oninput="formatDmyInput(this)" required style="padding-right: 40px; font-weight: 600;">
              <button type="button" class="btn-date-picker" tabindex="-1" onclick="triggerDatePicker(this)" style="position: absolute; right: 4px; background: none; border: none; padding: 6px 8px; cursor: pointer; color: var(--text-muted); display: flex; align-items: center;" title="Buka Kalender">
                <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
              </button>
              <input type="date" id="edit_pot_simp_native" class="native-date-hidden" tabindex="-1" onchange="syncNativeToDmy(this)" style="position: absolute; right: 0; bottom: 0; width: 0; height: 0; opacity: 0; border: none; pointer-events: none;">
            </div>
          </div>
        </div>

        <div class="form-group">
          <label class="form-label" style="font-weight: 600; display: block; margin-bottom: 6px;">Keterangan *</label>
          <div class="radio-pill-group">
            <label class="radio-pill-box">
              <input type="radio" name="keterangan" value="Gaji" id="edit_pot_simp_ket_gaji">
              <span class="radio-pill-text">Gaji</span>
            </label>
            <label class="radio-pill-box">
              <input type="radio" name="keterangan" value="TPP" id="edit_pot_simp_ket_tpp">
              <span class="radio-pill-text">TPP</span>
            </label>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Bulan (1-12) *</label>
            <input type="number" name="bulan" id="edit_pot_simp_bulan" class="form-control" min="1" max="12" required style="font-weight: 700;">
          </div>
          <div class="form-col form-group">
            <label class="form-label">Tahun *</label>
            <input type="number" name="tahun" id="edit_pot_simp_tahun" class="form-control" min="2000" max="2099" required style="font-weight: 700;">
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalEditPotSimpanan')">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Perubahan</button>
      </div>
    </form>
  </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL EDIT: POTONGAN SIMPANAN PENDIDIKAN                                  -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="modalEditPotPendidikan">
  <div class="modal-card" style="max-width: 540px;">
    <div class="modal-header">
      <h3 style="margin: 0;">Edit Potongan Simpanan Pendidikan</h3>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalEditPotPendidikan')">&times;</button>
    </div>
    <form method="POST" action="potongan.php">
      <input type="hidden" name="action" value="edit_potongan_pendidikan">
      <input type="hidden" name="setoran_id" id="edit_pot_pend_id">
      <div class="modal-body">
        <div class="form-group">
          <label class="form-label">Rekening Simpanan Pendidikan</label>
          <div style="background: #f8fafc; border: 1.5px solid var(--border-color); border-radius: var(--radius-sm); padding: 10px 14px; display: flex; justify-content: space-between; align-items: center;">
            <div>
              <div id="edit_pot_pend_nama" style="font-weight: 700; color: var(--secondary);">-</div>
              <div id="edit_pot_pend_no" style="font-size: 0.78rem; color: var(--text-muted);">-</div>
            </div>
            <div id="edit_pot_pend_rek" class="badge badge-info" style="font-weight: 700;">-</div>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Nominal Setoran (Rp) *</label>
            <input type="text" name="nominal" id="edit_pot_pend_nominal" class="form-control" oninput="formatRupiahInput(this)" required style="font-weight: 700;">
          </div>
          <div class="form-col form-group">
            <label class="form-label">Tanggal Bayar *</label>
            <div class="input-date-dmy" style="position: relative; display: flex; align-items: center;">
              <input type="text" name="tanggal_bayar" id="edit_pot_pend_tgl" class="form-control date-dmy-input" placeholder="dd/mm/yyyy" maxlength="10" oninput="formatDmyInput(this)" required style="padding-right: 40px; font-weight: 600;">
              <button type="button" class="btn-date-picker" tabindex="-1" onclick="triggerDatePicker(this)" style="position: absolute; right: 4px; background: none; border: none; padding: 6px 8px; cursor: pointer; color: var(--text-muted); display: flex; align-items: center;" title="Buka Kalender">
                <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
              </button>
              <input type="date" id="edit_pot_pend_native" class="native-date-hidden" tabindex="-1" onchange="syncNativeToDmy(this)" style="position: absolute; right: 0; bottom: 0; width: 0; height: 0; opacity: 0; border: none; pointer-events: none;">
            </div>
          </div>
        </div>

        <div class="form-group">
          <label class="form-label" style="font-weight: 600; display: block; margin-bottom: 6px;">Keterangan *</label>
          <div class="radio-pill-group">
            <label class="radio-pill-box">
              <input type="radio" name="keterangan" value="Gaji" id="edit_pot_pend_ket_gaji">
              <span class="radio-pill-text">Gaji</span>
            </label>
            <label class="radio-pill-box">
              <input type="radio" name="keterangan" value="TPP" id="edit_pot_pend_ket_tpp">
              <span class="radio-pill-text">TPP</span>
            </label>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Bulan (1-12) *</label>
            <input type="number" name="bulan" id="edit_pot_pend_bulan" class="form-control" min="1" max="12" required style="font-weight: 700;">
          </div>
          <div class="form-col form-group">
            <label class="form-label">Tahun *</label>
            <input type="number" name="tahun" id="edit_pot_pend_tahun" class="form-control" min="2000" max="2099" required style="font-weight: 700;">
          </div>
        </div>

        <div class="form-group">
          <label class="form-label">Catatan Tambahan (Opsional)</label>
          <input type="text" name="catatan" id="edit_pot_pend_catatan" class="form-control">
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalEditPotPendidikan')">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Perubahan</button>
      </div>
    </form>
  </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL EDIT: POTONGAN ANGSURAN PINJAMAN                                    -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="modalEditPotAngsuran">
  <div class="modal-card" style="max-width: 540px;">
    <div class="modal-header">
      <h3 style="margin: 0;">Edit Potongan Angsuran Pinjaman</h3>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalEditPotAngsuran')">&times;</button>
    </div>
    <form method="POST" action="potongan.php">
      <input type="hidden" name="action" value="edit_potongan_angsuran">
      <input type="hidden" name="angsuran_id" id="edit_pot_angs_id">
      <div class="modal-body">
        <div class="form-group">
          <label class="form-label">Data Pinjaman</label>
          <div style="background: #f8fafc; border: 1.5px solid var(--border-color); border-radius: var(--radius-sm); padding: 10px 14px; display: flex; justify-content: space-between; align-items: center;">
            <div>
              <div id="edit_pot_angs_nama" style="font-weight: 700; color: var(--secondary);">-</div>
              <div id="edit_pot_angs_no" style="font-size: 0.78rem; color: var(--text-muted);">-</div>
            </div>
            <div id="edit_pot_angs_pinj" class="badge badge-info" style="font-weight: 700;">-</div>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Angsuran Ke- *</label>
            <input type="number" name="angsuran_ke" id="edit_pot_angs_ke" class="form-control" min="1" max="120" required style="font-weight: 700;">
          </div>
          <div class="form-col form-group">
            <label class="form-label">Tanggal Bayar *</label>
            <div class="input-date-dmy" style="position: relative; display: flex; align-items: center;">
              <input type="text" name="tanggal_bayar" id="edit_pot_angs_tgl" class="form-control date-dmy-input" placeholder="dd/mm/yyyy" maxlength="10" oninput="formatDmyInput(this)" required style="padding-right: 40px; font-weight: 600;">
              <button type="button" class="btn-date-picker" tabindex="-1" onclick="triggerDatePicker(this)" style="position: absolute; right: 4px; background: none; border: none; padding: 6px 8px; cursor: pointer; color: var(--text-muted); display: flex; align-items: center;" title="Buka Kalender">
                <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
              </button>
              <input type="date" id="edit_pot_angs_native" class="native-date-hidden" tabindex="-1" onchange="syncNativeToDmy(this)" style="position: absolute; right: 0; bottom: 0; width: 0; height: 0; opacity: 0; border: none; pointer-events: none;">
            </div>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Angsuran Pokok (Rp) *</label>
            <input type="text" name="angsuran_pokok" id="edit_pot_angs_pokok" class="form-control" oninput="formatRupiahInput(this); hitungTotalEditPotAngs();" required style="font-weight: 700;">
          </div>
          <div class="form-col form-group">
            <label class="form-label">Angsuran Jasa / Bunga (Rp) *</label>
            <input type="text" name="angsuran_bunga" id="edit_pot_angs_bunga" class="form-control" oninput="formatRupiahInput(this); hitungTotalEditPotAngs();" required style="font-weight: 700;">
          </div>
        </div>

        <div class="form-group">
          <label class="form-label">Total Pembayaran (Rp) *</label>
          <input type="text" name="jumlah_bayar" id="edit_pot_angs_total" class="form-control" readonly required style="font-weight: 700; color: var(--primary); background: #ecfdf5;">
        </div>

        <div class="form-group">
          <label class="form-label" style="font-weight: 600; display: block; margin-bottom: 6px;">Keterangan *</label>
          <div class="radio-pill-group">
            <label class="radio-pill-box">
              <input type="radio" name="keterangan" value="Gaji" id="edit_pot_angs_ket_gaji">
              <span class="radio-pill-text">Gaji</span>
            </label>
            <label class="radio-pill-box">
              <input type="radio" name="keterangan" value="TPP" id="edit_pot_angs_ket_tpp">
              <span class="radio-pill-text">TPP</span>
            </label>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Bulan (1-12) *</label>
            <input type="number" name="bulan" id="edit_pot_angs_bulan" class="form-control" min="1" max="12" required style="font-weight: 700;">
          </div>
          <div class="form-col form-group">
            <label class="form-label">Tahun *</label>
            <input type="number" name="tahun" id="edit_pot_angs_tahun" class="form-control" min="2000" max="2099" required style="font-weight: 700;">
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalEditPotAngsuran')">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Perubahan</button>
      </div>
    </form>
  </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL KONFIRMASI HAPUS POTONGAN                                           -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="modalHapusPotongan">
  <div class="modal-card" style="max-width: 460px;">
    <div class="modal-header">
      <div style="display: flex; align-items: center; gap: 10px;">
        <span style="display: flex; align-items: center; justify-content: center; width: 34px; height: 34px; border-radius: 50%; background: #fee2e2; color: var(--danger);">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
        </span>
        <h3 style="margin: 0; color: var(--danger); font-size: 1.1rem;">Hapus Transaksi Potongan</h3>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalHapusPotongan')">&times;</button>
    </div>
    <form method="POST" action="potongan.php">
      <input type="hidden" name="action" value="hapus_potongan">
      <input type="hidden" name="modul" id="hapus_pot_modul">
      <input type="hidden" name="item_id" id="hapus_pot_id">
      <div class="modal-body">
        <p style="font-size: 0.95rem; color: var(--secondary); margin-bottom: 12px; line-height: 1.5;">
          Yakin ingin menghapus potongan (<strong id="hapus_pot_jenis"></strong>) sebesar <strong id="hapus_pot_nominal" style="color: var(--danger);"></strong> milik <strong id="hapus_pot_nama"></strong>?
        </p>
        <div style="background-color: #fff7ed; border: 1px solid #ffedd5; border-radius: var(--radius-sm); padding: 12px; font-size: 0.82rem; color: #9a3412; line-height: 1.5;">
          ℹ️ Saldo anggota, sisa tagihan pinjaman, dan rekap Kas SP akan otomatis disesuaikan secara real-time.
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalHapusPotongan')">Batal</button>
        <button type="submit" class="btn btn-danger">
          <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
          Ya, Hapus Transaksi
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
  padding: 7px 14px;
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
</style>

<script>
function formatRpPot(num) {
  return 'Rp ' + Math.round(Number(num) || 0).toLocaleString('id-ID');
}

function setupSearchableDropdown(cfg) {
  const trigger = document.getElementById(cfg.triggerId);
  const menu = document.getElementById(cfg.menuId);
  const searchInput = document.getElementById(cfg.searchId);
  const list = document.getElementById(cfg.listId);
  const emptyNotice = document.getElementById(cfg.emptyId);
  const options = document.querySelectorAll('#' + cfg.listId + ' ' + cfg.itemSelector);

  if (!trigger || !menu || !list) return;

  function filterItems(keyword) {
    let visible = 0;
    options.forEach(opt => {
      const text = opt.getAttribute('data-text') || '';
      const id = opt.getAttribute('data-id');
      if (id === '') {
        opt.style.display = keyword === '' ? 'block' : 'none';
        return;
      }
      if (keyword === '' || text.includes(keyword)) {
        opt.style.display = 'block';
        visible++;
      } else {
        opt.style.display = 'none';
      }
    });
    if (emptyNotice) {
      emptyNotice.style.display = (visible === 0 && keyword !== '') ? 'block' : 'none';
    }
  }

  trigger.addEventListener('click', function(e) {
    e.stopPropagation();
    const isVisible = menu.style.display === 'block';
    if (isVisible) {
      menu.style.display = 'none';
    } else {
      menu.style.display = 'block';
      if (searchInput) {
        searchInput.value = '';
        filterItems('');
        setTimeout(() => searchInput.focus(), 50);
      }
    }
  });

  if (searchInput) {
    searchInput.addEventListener('click', e => e.stopPropagation());
    searchInput.addEventListener('keydown', function(e) {
      if (e.key === 'Enter') {
        e.preventDefault();
      }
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
      if (id) {
        this.classList.add('is-selected');
      }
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

function hitungTotalPotPinjaman(el) {
  if (el && typeof formatRupiahInput === 'function') {
    formatRupiahInput(el);
  }
  const parseClean = (id) => {
    const inp = document.getElementById(id);
    if (!inp) return 0;
    const digits = inp.value.replace(/[^0-9]/g, '');
    return digits ? parseInt(digits, 10) : 0;
  };
  const pokok = parseClean('pot_pinj_pokok');
  const bunga = parseClean('pot_pinj_bunga');
  const totalInp = document.getElementById('pot_pinj_total');
  if (totalInp) {
    totalInp.value = 'Rp ' + (pokok + bunga).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
  }
}

function hitungTotalEditPotAngs() {
  const elPokok = document.getElementById('edit_pot_angs_pokok');
  const elBunga = document.getElementById('edit_pot_angs_bunga');
  const elTotal = document.getElementById('edit_pot_angs_total');
  if (!elPokok || !elBunga || !elTotal) return;
  const pokok = parseInt(elPokok.value.replace(/[^0-9]/g, ''), 10) || 0;
  const bunga = parseInt(elBunga.value.replace(/[^0-9]/g, ''), 10) || 0;
  elTotal.value = 'Rp ' + (pokok + bunga).toString().replace(/\B(?=(\d{3})+(?!\d))/g, '.');
}

document.addEventListener('DOMContentLoaded', function() {
  // 1. Dropdown Anggota Potongan Simpanan
  setupSearchableDropdown({
    triggerId: 'potSimpAnggotaTrigger',
    menuId: 'potSimpAnggotaMenu',
    searchId: 'potSimpAnggotaSearch',
    listId: 'potSimpAnggotaList',
    emptyId: 'potSimpAnggotaEmpty',
    itemSelector: '.pot-simp-anggota-opt',
    onPick: function(opt, id) {
      const hidden = document.getElementById('hidden_pot_simp_anggota_id');
      const txt = document.getElementById('potSimpAnggotaTriggerText');
      if (id) {
        hidden.value = id;
        txt.innerHTML = '<strong>' + opt.getAttribute('data-no') + '</strong> - ' + opt.getAttribute('data-nama');
        txt.style.color = 'var(--secondary)';
      } else {
        hidden.value = '';
        txt.textContent = '-- Cari & Pilih Anggota --';
        txt.style.color = 'var(--text-muted)';
      }
    }
  });

  // 2. Dropdown Rekening Potongan Simpanan Pendidikan
  setupSearchableDropdown({
    triggerId: 'potPendRekTrigger',
    menuId: 'potPendRekMenu',
    searchId: 'potPendRekSearch',
    listId: 'potPendRekList',
    emptyId: 'potPendRekEmpty',
    itemSelector: '.pot-pend-rek-opt',
    onPick: function(opt, id) {
      const hidden = document.getElementById('hidden_pot_pend_id');
      const txt = document.getElementById('potPendRekTriggerText');
      const boxInfo = document.getElementById('boxInfoPotPend');
      const inpNom = document.getElementById('pot_pend_nominal');

      if (id) {
        hidden.value = id;
        const rek = opt.getAttribute('data-rekening');
        const nama = opt.getAttribute('data-nama');
        const target = opt.getAttribute('data-target');
        const tenor = opt.getAttribute('data-tenor');
        const setoran = opt.getAttribute('data-setoran');
        const setoranke = opt.getAttribute('data-setoranke');

        txt.innerHTML = '<strong>' + rek + '</strong> - ' + nama + ' (Ke-' + setoranke + '/' + tenor + ')';
        txt.style.color = 'var(--secondary)';

        document.getElementById('infoPotPendTarget').textContent = formatRpPot(target);
        document.getElementById('infoPotPendTenor').textContent = tenor + ' Bulan';
        document.getElementById('infoPotPendBulanKe').textContent = 'Bulan ke-' + setoranke + ' dari ' + tenor;
        boxInfo.style.display = 'block';
        inpNom.value = formatRpPot(setoran);
      } else {
        hidden.value = '';
        txt.textContent = '-- Cari & Pilih Rekening Anggota --';
        txt.style.color = 'var(--text-muted)';
        boxInfo.style.display = 'none';
        inpNom.value = '';
      }
    }
  });

  // 3. Dropdown Pinjaman Berjalan (Potongan Angsuran)
  setupSearchableDropdown({
    triggerId: 'potPinjTrigger',
    menuId: 'potPinjMenu',
    searchId: 'potPinjSearch',
    listId: 'potPinjList',
    emptyId: 'potPinjEmpty',
    itemSelector: '.pot-pinj-opt',
    onPick: function(opt, id) {
      const hidden = document.getElementById('hidden_pot_pinj_id');
      const hiddenKe = document.getElementById('hidden_pot_pinj_ke');
      const txt = document.getElementById('potPinjTriggerText');
      const placeholder = document.getElementById('potPinjPlaceholder');
      const fields = document.getElementById('potPinjDetailFields');
      const btnSubmit = document.getElementById('btnSubmitPotPinjaman');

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

        hidden.value = id;
        hiddenKe.value = nextKe;
        txt.innerHTML = '<strong>' + noPinj + '</strong> - ' + nama + ' (Sisa Pokok: ' + formatRpPot(sisaPokok) + ')';
        txt.style.color = 'var(--secondary)';

        document.getElementById('detPotPinjPlafon').textContent = formatRpPot(plafon);
        document.getElementById('detPotPinjTenor').textContent = tenor + ' Bulan (Terbayar: ' + terbayar + 'x)';
        document.getElementById('detPotPinjSisaPokok').textContent = formatRpPot(sisaPokok);
        document.getElementById('display_pot_pinj_ke').value = 'Bulan ke-' + nextKe + ' dari ' + tenor + ' bulan';

        document.getElementById('pot_pinj_pokok').value = formatRpPot(pokok);
        document.getElementById('pot_pinj_bunga').value = formatRpPot(bunga);
        hitungTotalPotPinjaman();

        placeholder.style.display = 'none';
        fields.style.display = 'block';
        btnSubmit.disabled = false;
      } else {
        hidden.value = '';
        txt.textContent = '-- Klik untuk Memilih Pinjaman Berjalan --';
        txt.style.color = 'var(--text-muted)';
        placeholder.style.display = 'block';
        fields.style.display = 'none';
        btnSubmit.disabled = true;
      }
    }
  });

  // Validasi wajib pilih anggota/rekening sebelum submit
  document.getElementById('formPotonganSimpanan')?.addEventListener('submit', function(e) {
    if (!document.getElementById('hidden_pot_simp_anggota_id').value) {
      e.preventDefault();
      alert('Silakan pilih anggota koperasi terlebih dahulu.');
      document.getElementById('potSimpAnggotaTrigger').click();
    }
  });
  document.getElementById('formPotonganPendidikan')?.addEventListener('submit', function(e) {
    if (!document.getElementById('hidden_pot_pend_id').value) {
      e.preventDefault();
      alert('Silakan pilih rekening simpanan pendidikan terlebih dahulu.');
      document.getElementById('potPendRekTrigger').click();
    }
  });
  document.getElementById('formPotonganPinjaman')?.addEventListener('submit', function(e) {
    if (!document.getElementById('hidden_pot_pinj_id').value) {
      e.preventDefault();
      alert('Silakan pilih pinjaman berjalan terlebih dahulu.');
      document.getElementById('potPinjTrigger').click();
    }
  });
});

function openEditPotongan(d) {
  if (d.modul === 'simpanan') {
    document.getElementById('edit_pot_simp_id').value = d.id;
    document.getElementById('edit_pot_simp_nama').textContent = d.nama_anggota;
    document.getElementById('edit_pot_simp_no').textContent = 'No. Anggota: ' + d.no_anggota;

    ['wajib', 'sukarela', 'pokok'].forEach(v => {
      const el = document.getElementById('edit_pot_js_' + v);
      if (el) el.checked = (d.jenis_simpanan === v);
    });

    document.getElementById('edit_pot_simp_nominal').value = 'Rp ' + d.nominal_formatted;
    document.getElementById('edit_pot_simp_tgl').value = d.tanggal_dmy;
    document.getElementById('edit_pot_simp_native').value = d.tanggal_ymd;
    document.getElementById('edit_pot_simp_ket_gaji').checked = (d.metode !== 'TPP');
    document.getElementById('edit_pot_simp_ket_tpp').checked = (d.metode === 'TPP');
    document.getElementById('edit_pot_simp_bulan').value = d.bulan;
    document.getElementById('edit_pot_simp_tahun').value = d.tahun;

    openModal('modalEditPotSimpanan');
  } else if (d.modul === 'simpanan_pendidikan') {
    document.getElementById('edit_pot_pend_id').value = d.id;
    document.getElementById('edit_pot_pend_nama').textContent = d.nama_anggota;
    document.getElementById('edit_pot_pend_no').textContent = 'No. Anggota: ' + d.no_anggota;
    document.getElementById('edit_pot_pend_rek').textContent = d.jenis;
    document.getElementById('edit_pot_pend_nominal').value = 'Rp ' + d.nominal_formatted;
    document.getElementById('edit_pot_pend_tgl').value = d.tanggal_dmy;
    document.getElementById('edit_pot_pend_native').value = d.tanggal_ymd;
    document.getElementById('edit_pot_pend_ket_gaji').checked = (d.metode !== 'TPP');
    document.getElementById('edit_pot_pend_ket_tpp').checked = (d.metode === 'TPP');
    document.getElementById('edit_pot_pend_bulan').value = d.bulan;
    document.getElementById('edit_pot_pend_tahun').value = d.tahun;
    document.getElementById('edit_pot_pend_catatan').value = d.catatan || '';

    openModal('modalEditPotPendidikan');
  } else if (d.modul === 'angsuran') {
    document.getElementById('edit_pot_angs_id').value = d.id;
    document.getElementById('edit_pot_angs_nama').textContent = d.nama_anggota;
    document.getElementById('edit_pot_angs_no').textContent = 'No. Anggota: ' + d.no_anggota;
    document.getElementById('edit_pot_angs_pinj').textContent = d.jenis;
    document.getElementById('edit_pot_angs_ke').value = d.angsuran_ke;
    document.getElementById('edit_pot_angs_tgl').value = d.tanggal_dmy;
    document.getElementById('edit_pot_angs_native').value = d.tanggal_ymd;
    document.getElementById('edit_pot_angs_pokok').value = 'Rp ' + d.pokok_formatted;
    document.getElementById('edit_pot_angs_bunga').value = 'Rp ' + d.jasa_formatted;
    document.getElementById('edit_pot_angs_total').value = 'Rp ' + d.nominal_formatted;
    document.getElementById('edit_pot_angs_ket_gaji').checked = (d.metode !== 'TPP');
    document.getElementById('edit_pot_angs_ket_tpp').checked = (d.metode === 'TPP');
    document.getElementById('edit_pot_angs_bulan').value = d.bulan;
    document.getElementById('edit_pot_angs_tahun').value = d.tahun;

    openModal('modalEditPotAngsuran');
  }
}

function openHapusPotongan(modul, id, nama, jenis, nominal) {
  document.getElementById('hapus_pot_modul').value = modul;
  document.getElementById('hapus_pot_id').value = id;
  document.getElementById('hapus_pot_nama').textContent = nama;
  document.getElementById('hapus_pot_jenis').textContent = jenis;
  document.getElementById('hapus_pot_nominal').textContent = nominal;
  openModal('modalHapusPotongan');
}
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
