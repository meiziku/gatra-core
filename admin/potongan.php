<?php
/**
 * Halaman Potongan Kas SP (Potongan Gaji & TPP dari Bendahara Tempat Kerja)
 * Menginput transaksi Kas SP (Simpanan, Simpanan Pendidikan, dan Angsuran Pinjaman)
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/helper.php';
require_once __DIR__ . '/../config/xlsx_helper.php';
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
 * Helper parsing nominal dari sel Excel (mendukung angka mentah Excel maupun format ribuan Indonesia)
 */
function parse_excel_number($val) {
    if ($val === null || $val === '') return 0.0;
    $str = trim((string)$val);
    if ($str === '' || $str === '-') return 0.0;
    // Jika langsung numerik (mis. 100000 atau 200000.00 dari sel numerik Excel)
    if (is_numeric($str)) {
        return (float)$str;
    }
    // Format teks Indonesia mis. "Rp 200.000,00" atau "1.000.000"
    $clean = str_replace(['Rp', 'rp', ' ', "\xc2\xa0"], '', $str);
    if (strpos($clean, '.') !== false && strpos($clean, ',') !== false) {
        $clean = str_replace('.', '', $clean);
        $clean = str_replace(',', '.', $clean);
    } elseif (preg_match('/^\d{1,3}(\.\d{3})+$/', $clean)) {
        $clean = str_replace('.', '', $clean);
    } elseif (strpos($clean, ',') !== false && strpos($clean, '.') === false) {
        $clean = str_replace(',', '.', $clean);
    }
    $clean = preg_replace('/[^0-9.\-]/', '', $clean);
    return is_numeric($clean) ? (float)$clean : 0.0;
}

/**
 * Helper parsing tanggal dari sel Excel (Excel serial date number, dd/mm/yyyy, atau yyyy-mm-dd)
 */
function parse_excel_date($val) {
    $str = trim((string)($val ?? ''));
    if ($str === '') return date('Y-m-d');
    if (is_numeric($str)) {
        $num = (float)$str;
        if ($num >= 20000 && $num <= 90000) {
            return gmdate('Y-m-d', (int)round(($num - 25569) * 86400));
        }
    }
    return parse_dmy_to_ymd($str);
}

/**
 * Normalisasi nama anggota (menghilangkan gelar akademik & tanda baca agar pencocokan Excel akurat)
 */
function normalize_nama_anggota($name) {
    $s = trim((string)$name);
    // Hilangkan gelar di belakang koma pertama (mis. ", S.Pd", ", Hj.Dr,S.Pd., M.M")
    if (($commaPos = strpos($s, ',')) !== false) {
        $s = substr($s, 0, $commaPos);
    }
    // Hilangkan gelar awalan umum
    $s = preg_replace('/\b(prof|drs|dra|dr|ir|hj|h|kh|ust|ny|tn)\b\.?/i', ' ', $s);
    // Hilangkan karakter non-alfanumerik
    $s = preg_replace('/[^a-zA-Z0-9\s]/', ' ', $s);
    $s = preg_replace('/\s+/', ' ', $s);
    return strtolower(trim($s));
}

/**
 * Cocokkan nama/no_anggota dari Excel ke daftar anggota di database
 */
function match_anggota_excel($excelName, array $anggotaIndex) {
    $raw = strtolower(trim((string)$excelName));
    if ($raw === '') return null;

    // 1. Cocok persis pada no_anggota atau nama
    if (isset($anggotaIndex['exact'][$raw])) {
        return $anggotaIndex['exact'][$raw];
    }

    // 2. Cocok pada nama ternormalisasi (tanpa gelar)
    $norm = normalize_nama_anggota($excelName);
    if ($norm !== '' && isset($anggotaIndex['norm'][$norm])) {
        return $anggotaIndex['norm'][$norm];
    }

    // 3. Cocok parsial unik (mis. singkatan "MUH." vs "MUHAMMAD" atau nama depan)
    if ($norm !== '' && strlen($norm) >= 4) {
        $matches = [];
        foreach ($anggotaIndex['norm'] as $dbNorm => $ag) {
            if ($dbNorm !== '' && (strpos($dbNorm, $norm) === 0 || strpos($norm, $dbNorm) === 0)) {
                $matches[$ag['id']] = $ag;
            }
        }
        if (count($matches) === 1) {
            return reset($matches);
        }
    }

    return null;
}

// =========================================================================
// DOWNLOAD TEMPLATE EXCEL (.XLSX)
// =========================================================================
if (isset($_GET['download_template']) && $_GET['download_template'] === 'xlsx') {
    if (ob_get_level()) {
        ob_end_clean();
    }
    ini_set('display_errors', '0');

    $tglHariIni = date('d/m/Y');
    $rowsTemplate = [
        [
            'Tanggal',
            'Nama',
            'Simpanan Pokok',
            'Simpanan Wajib',
            'Simpanan Manasuka',
            'Simpanan Pendidikan',
            'Pokok Pinjaman',
            'Jasa Pinjaman',
            'Keterangan',
            'Bulan',
            'Tahun'
        ]
    ];

    $anggotaAktifTpl = $db->query("SELECT nama FROM anggota WHERE status = 'aktif' ORDER BY nama ASC")->fetchAll(PDO::FETCH_ASSOC);
    if (!empty($anggotaAktifTpl)) {
        foreach ($anggotaAktifTpl as $ag) {
            $rowsTemplate[] = [
                $tglHariIni,
                $ag['nama'],
                '',
                '',
                '',
                '',
                '',
                '',
                'Gaji',
                $bulanDefault,
                $tahunBukuDefault
            ];
        }
    } else {
        $rowsTemplate[] = [$tglHariIni, 'CONTOH ANGGOTA 1', 0, 100000, 500000, 0, 500000, 40000, 'Gaji', $bulanDefault, $tahunBukuDefault];
        $rowsTemplate[] = [$tglHariIni, 'CONTOH ANGGOTA 2', 0, 100000, 0, 248700, 0, 0, 'TPP', $bulanDefault, $tahunBukuDefault];
    }

    $colWidths = [14, 34, 18, 18, 20, 22, 18, 18, 14, 10, 10];
    $xlsxBin = xlsx_generate_binary($rowsTemplate, $colWidths);

    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="Template_Potongan_Kas_SP.xlsx"');
    header('Content-Length: ' . strlen($xlsxBin));
    header('Cache-Control: max-age=0');
    echo $xlsxBin;
    exit;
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
            $urutanInput = get_next_urutan_input($db);
            $stmt = $db->prepare("INSERT INTO simpanan (anggota_id, jenis_simpanan, tipe_transaksi, nominal, tanggal, keterangan, petugas, urutan_input) VALUES (?, ?, 'setor', ?, ?, ?, ?, ?)");
            $stmt->execute([$anggota_id, $jenis_simpanan, $nominal, $tanggal, $keterangan, $petugas, $urutanInput]);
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

                $urutanInput = get_next_urutan_input($db);
                $stmtInsSetor = $db->prepare("INSERT INTO simpanan_pendidikan_setoran (simpanan_pendidikan_id, setoran_ke, nominal, tanggal_bayar, keterangan, petugas, catatan, urutan_input) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                $stmtInsSetor->execute([$spId, $setoranKe, $nominal, $tglBayar, $keterangan, $petugas, $catatan, $urutanInput]);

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
            $urutanInput = get_next_urutan_input($db);
            $stmt = $db->prepare("INSERT INTO angsuran (pinjaman_id, angsuran_ke, jumlah_bayar, angsuran_pokok, angsuran_bunga, denda, tanggal_bayar, petugas, keterangan, urutan_input) VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?, ?)");
            $stmt->execute([$pinjaman_id, $angsuran_ke, $jumlah_bayar, $angsuran_pokok, $angsuran_bunga, $tanggal_bayar, $petugas, $keterangan, $urutanInput]);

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

        if ($id > 0 && $anggota_id > 0 && $nominal > 0) {
            $stmt = $db->prepare("UPDATE simpanan SET anggota_id = ?, jenis_simpanan = ?, tipe_transaksi = 'setor', nominal = ?, tanggal = ?, keterangan = ? WHERE id = ?");
            $stmt->execute([$anggota_id, $jenis_simpanan, $nominal, $tanggal, $keterangan, $id]);
            set_flash('success', 'Data potongan simpanan berhasil diperbarui.');
        } else {
            set_flash('error', 'Data potongan simpanan tidak valid.');
        }
        redirect('potongan.php');
    }

    // 5. Edit Potongan Simpanan Pendidikan
    if ($action === 'edit_potongan_pendidikan') {
        $id = (int)($_POST['setoran_id'] ?? 0);
        $newSpId = (int)($_POST['simpanan_pendidikan_id'] ?? 0);
        $setoranKe = max(1, (int)($_POST['setoran_ke'] ?? 1));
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
            $stmtOld = $db->prepare("SELECT simpanan_pendidikan_id FROM simpanan_pendidikan_setoran WHERE id = ?");
            $stmtOld->execute([$id]);
            $oldSpId = (int)$stmtOld->fetchColumn();
            $targetSpId = ($newSpId > 0) ? $newSpId : $oldSpId;

            $stmt = $db->prepare("UPDATE simpanan_pendidikan_setoran SET simpanan_pendidikan_id = ?, setoran_ke = ?, nominal = ?, tanggal_bayar = ?, keterangan = ?, catatan = ? WHERE id = ?");
            $stmt->execute([$targetSpId, $setoranKe, $nominal, $tglBayar, $keterangan, $catatan, $id]);

            foreach (array_unique(array_filter([$oldSpId, $targetSpId])) as $chkSpId) {
                $stmtSp = $db->prepare("SELECT tenor_bulan, status FROM simpanan_pendidikan WHERE id = ?");
                $stmtSp->execute([$chkSpId]);
                $spInfo = $stmtSp->fetch();
                if ($spInfo && $spInfo['status'] !== 'batal') {
                    $stmtCnt = $db->prepare("SELECT COUNT(*) FROM simpanan_pendidikan_setoran WHERE simpanan_pendidikan_id = ?");
                    $stmtCnt->execute([$chkSpId]);
                    $cnt = (int)$stmtCnt->fetchColumn();
                    $newSt = ($cnt >= (int)$spInfo['tenor_bulan']) ? 'selesai' : 'aktif';
                    $db->prepare("UPDATE simpanan_pendidikan SET status = ? WHERE id = ?")->execute([$newSt, $chkSpId]);
                }
            }
            set_flash('success', 'Data potongan simpanan pendidikan berhasil diperbarui.');
        } else {
            set_flash('error', 'Data potongan simpanan pendidikan tidak valid.');
        }
        redirect('potongan.php');
    }

    // 6. Edit Potongan Angsuran Pinjaman
    if ($action === 'edit_potongan_angsuran') {
        $id = (int)($_POST['angsuran_id'] ?? 0);
        $newPinjId = (int)($_POST['pinjaman_id'] ?? 0);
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
            $oldPinjId = (int)$stmtCek->fetchColumn();
            $targetPinjId = ($newPinjId > 0) ? $newPinjId : $oldPinjId;

            $stmt = $db->prepare("UPDATE angsuran SET pinjaman_id = ?, angsuran_ke = ?, jumlah_bayar = ?, angsuran_pokok = ?, angsuran_bunga = ?, tanggal_bayar = ?, keterangan = ? WHERE id = ?");
            $stmt->execute([$targetPinjId, $angsuran_ke, $jumlah_bayar, $angsuran_pokok, $angsuran_bunga, $tanggal_bayar, $keterangan, $id]);

            foreach (array_unique(array_filter([$oldPinjId, $targetPinjId])) as $chkPinjId) {
                $stmtCheck = $db->prepare("
                    SELECT p.total_harus_dibayar, COALESCE(SUM(a.jumlah_bayar), 0) as total_dibayar
                    FROM pinjaman p
                    LEFT JOIN angsuran a ON p.id = a.pinjaman_id
                    WHERE p.id = ?
                    GROUP BY p.id
                ");
                $stmtCheck->execute([$chkPinjId]);
                $checkData = $stmtCheck->fetch();
                if ($checkData && $checkData['total_dibayar'] >= $checkData['total_harus_dibayar']) {
                    $db->prepare("UPDATE pinjaman SET status = 'lunas' WHERE id = ?")->execute([$chkPinjId]);
                } else {
                    $db->prepare("UPDATE pinjaman SET status = 'berjalan' WHERE id = ?")->execute([$chkPinjId]);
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

    // 8. Import Massal dari File Excel (.xlsx / .csv)
    if ($action === 'import_potongan_excel') {
        if (!isset($_FILES['file_excel']) || $_FILES['file_excel']['error'] !== UPLOAD_ERR_OK) {
            set_flash('error', 'Silakan pilih file Excel (.xlsx) atau CSV (.csv) yang valid untuk diunggah.');
            redirect('potongan.php');
        }

        $tmpPath = $_FILES['file_excel']['tmp_name'];
        $origName = $_FILES['file_excel']['name'] ?? '';
        $ext = strtolower(pathinfo($origName, PATHINFO_EXTENSION));

        if (!in_array($ext, ['xlsx', 'csv'])) {
            set_flash('error', 'Format file tidak didukung. Gunakan file Excel (.xlsx) atau (.csv).');
            redirect('potongan.php');
        }

        $rawRows = ($ext === 'xlsx') ? xlsx_read_rows($tmpPath) : csv_read_rows($tmpPath);
        if (empty($rawRows)) {
            set_flash('error', 'File kosong atau tidak dapat dibaca. Pastikan menggunakan template Excel (.xlsx) resmi.');
            redirect('potongan.php');
        }

        // Default fallback Keterangan, Bulan, Tahun dari form modal jika kolom di Excel kosong
        $fallbackMetode = (strtoupper(trim($_POST['default_keterangan'] ?? 'Gaji')) === 'TPP') ? 'TPP' : 'Gaji';
        $fallbackBulan = max(1, min(12, (int)($_POST['default_bulan'] ?? $bulanDefault)));
        $fallbackTahun = (int)($_POST['default_tahun'] ?? $tahunBukuDefault);
        if ($fallbackTahun < 1900 || $fallbackTahun > 2100) $fallbackTahun = $tahunBukuDefault;

        // Bangun indeks seluruh anggota untuk pencocokan cepat & akurat (termasuk nama bergelar)
        $allAnggotaDb = $db->query("SELECT id, no_anggota, nama FROM anggota")->fetchAll(PDO::FETCH_ASSOC);
        $anggotaIndex = ['exact' => [], 'norm' => []];
        foreach ($allAnggotaDb as $ag) {
            $anggotaIndex['exact'][strtolower(trim($ag['nama']))] = $ag;
            $anggotaIndex['exact'][strtolower(trim($ag['no_anggota']))] = $ag;
            $normNama = normalize_nama_anggota($ag['nama']);
            if ($normNama !== '' && !isset($anggotaIndex['norm'][$normNama])) {
                $anggotaIndex['norm'][$normNama] = $ag;
            }
        }

        $stmtInsSimp = $db->prepare("INSERT INTO simpanan (anggota_id, jenis_simpanan, tipe_transaksi, nominal, tanggal, keterangan, petugas, urutan_input) VALUES (?, ?, 'setor', ?, ?, ?, ?, ?)");
        $stmtFindSp = $db->prepare("SELECT * FROM simpanan_pendidikan WHERE anggota_id = ? AND status = 'aktif' ORDER BY id ASC LIMIT 1");
        $stmtCountSp = $db->prepare("SELECT COUNT(*) FROM simpanan_pendidikan_setoran WHERE simpanan_pendidikan_id = ?");
        $stmtInsSp = $db->prepare("INSERT INTO simpanan_pendidikan_setoran (simpanan_pendidikan_id, setoran_ke, nominal, tanggal_bayar, keterangan, petugas, catatan, urutan_input) VALUES (?, ?, ?, ?, ?, ?, '', ?)");
        $stmtDoneSp = $db->prepare("UPDATE simpanan_pendidikan SET status = 'selesai' WHERE id = ?");

        $stmtFindPinj = $db->prepare("SELECT * FROM pinjaman WHERE anggota_id = ? AND status = 'berjalan' ORDER BY id ASC LIMIT 1");
        $stmtCountAngs = $db->prepare("SELECT COUNT(*) FROM angsuran WHERE pinjaman_id = ?");
        $stmtInsAngs = $db->prepare("INSERT INTO angsuran (pinjaman_id, angsuran_ke, jumlah_bayar, angsuran_pokok, angsuran_bunga, denda, tanggal_bayar, petugas, keterangan, urutan_input) VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?, ?)");
        $stmtCheckLunas = $db->prepare("SELECT p.total_harus_dibayar, COALESCE(SUM(a.jumlah_bayar), 0) AS total_dibayar FROM pinjaman p LEFT JOIN angsuran a ON p.id = a.pinjaman_id WHERE p.id = ? GROUP BY p.id");
        $stmtMarkLunas = $db->prepare("UPDATE pinjaman SET status = 'lunas' WHERE id = ?");

        $cntSimp = 0;
        $cntPend = 0;
        $cntAngs = 0;
        $processedRowCount = 0;
        $warnings = [];
        $firstImportedFilter = null;

        $db->beginTransaction();
        try {
            $nextUrutan = get_next_urutan_input($db);
            foreach ($rawRows as $idx => $cols) {
                $excelRowNum = $idx + 1;
                $colTgl  = trim((string)($cols[0] ?? ''));
                $colNama = trim((string)($cols[1] ?? ''));

                // Lewati baris kosong
                if ($colTgl === '' && $colNama === '') {
                    continue;
                }

                // Deteksi otomatis baris header pada baris 1 (mis. "Tanggal", "Nama")
                if ($idx === 0 && (stripos($colTgl, 'tanggal') !== false || stripos($colTgl, 'tgl') !== false || stripos($colNama, 'nama') !== false)) {
                    continue;
                }

                if ($colNama === '') {
                    continue;
                }

                $nomPokok    = parse_excel_number($cols[2] ?? '');
                $nomWajib    = parse_excel_number($cols[3] ?? '');
                $nomManasuka = parse_excel_number($cols[4] ?? '');
                $nomPend     = parse_excel_number($cols[5] ?? '');
                $nomPinjPkk  = parse_excel_number($cols[6] ?? '');
                $nomPinjJasa = parse_excel_number($cols[7] ?? '');

                // Jika semua kolom nominal 0 / kosong pada baris ini, lewati tanpa error
                if ($nomPokok <= 0 && $nomWajib <= 0 && $nomManasuka <= 0 && $nomPend <= 0 && $nomPinjPkk <= 0 && $nomPinjJasa <= 0) {
                    continue;
                }

                $anggota = match_anggota_excel($colNama, $anggotaIndex);
                if (!$anggota) {
                    $warnings[] = "Baris {$excelRowNum}: Anggota \"{$colNama}\" tidak ditemukan di Data Anggota.";
                    continue;
                }

                $tanggal = parse_excel_date($colTgl);
                $ketCol = trim((string)($cols[8] ?? ''));
                $blnCol = trim((string)($cols[9] ?? ''));
                $thnCol = trim((string)($cols[10] ?? ''));

                $metodeRow = ($ketCol !== '') ? ((stripos($ketCol, 'tpp') !== false) ? 'TPP' : 'Gaji') : $fallbackMetode;
                $bulanRow = ($blnCol !== '' && is_numeric($blnCol)) ? (int)$blnCol : $fallbackBulan;
                $tahunRow = ($thnCol !== '' && is_numeric($thnCol)) ? (int)$thnCol : $fallbackTahun;

                $keteranganDb = format_potongan_keterangan($metodeRow, $bulanRow, $tahunRow, $fallbackTahun);
                $anggotaId = (int)$anggota['id'];
                $rowInserted = false;

                if ($firstImportedFilter === null) {
                    $firstImportedFilter = ['metode' => $metodeRow, 'bulan' => max(1, min(12, $bulanRow)), 'tahun' => $tahunRow];
                }

                // Habiskan seluruh transaksi pada baris orang ini terlebih dahulu secara berurutan,
                // baru lanjut ke baris orang berikutnya.
                // 1. Simpanan Pokok
                if ($nomPokok > 0) {
                    $stmtInsSimp->execute([$anggotaId, 'pokok', $nomPokok, $tanggal, $keteranganDb, $petugas, $nextUrutan++]);
                    $cntSimp++;
                    $rowInserted = true;
                }
                // 2. Simpanan Wajib
                if ($nomWajib > 0) {
                    $stmtInsSimp->execute([$anggotaId, 'wajib', $nomWajib, $tanggal, $keteranganDb, $petugas, $nextUrutan++]);
                    $cntSimp++;
                    $rowInserted = true;
                }
                // 3. Simpanan Manasuka (sukarela)
                if ($nomManasuka > 0) {
                    $stmtInsSimp->execute([$anggotaId, 'sukarela', $nomManasuka, $tanggal, $keteranganDb, $petugas, $nextUrutan++]);
                    $cntSimp++;
                    $rowInserted = true;
                }
                // 4. Simpanan Pendidikan
                if ($nomPend > 0) {
                    $stmtFindSp->execute([$anggotaId]);
                    $spRek = $stmtFindSp->fetch(PDO::FETCH_ASSOC);
                    if ($spRek) {
                        $stmtCountSp->execute([$spRek['id']]);
                        $setorKe = (int)$stmtCountSp->fetchColumn() + 1;
                        $stmtInsSp->execute([$spRek['id'], $setorKe, $nomPend, $tanggal, $keteranganDb, $petugas, $nextUrutan++]);
                        if ($setorKe >= (int)$spRek['tenor_bulan']) {
                            $stmtDoneSp->execute([$spRek['id']]);
                        }
                        $cntPend++;
                        $rowInserted = true;
                    } else {
                        $warnings[] = "Baris {$excelRowNum} ({$anggota['nama']}): Tidak memiliki rekening Simpanan Pendidikan aktif untuk nominal " . rupiah($nomPend) . ".";
                    }
                }
                // 5. Angsuran Pinjaman (Pokok + Jasa)
                if ($nomPinjPkk > 0 || $nomPinjJasa > 0) {
                    $stmtFindPinj->execute([$anggotaId]);
                    $pinj = $stmtFindPinj->fetch(PDO::FETCH_ASSOC);
                    if ($pinj) {
                        $stmtCountAngs->execute([$pinj['id']]);
                        $angsKe = (int)$stmtCountAngs->fetchColumn() + 1;
                        $totBayar = $nomPinjPkk + $nomPinjJasa;
                        $stmtInsAngs->execute([$pinj['id'], $angsKe, $totBayar, $nomPinjPkk, $nomPinjJasa, $tanggal, $petugas, $keteranganDb, $nextUrutan++]);

                        $stmtCheckLunas->execute([$pinj['id']]);
                        $chk = $stmtCheckLunas->fetch(PDO::FETCH_ASSOC);
                        if ($chk && (float)$chk['total_dibayar'] >= (float)$chk['total_harus_dibayar']) {
                            $stmtMarkLunas->execute([$pinj['id']]);
                        }
                        $cntAngs++;
                        $rowInserted = true;
                    } else {
                        $warnings[] = "Baris {$excelRowNum} ({$anggota['nama']}): Tidak memiliki pinjaman berjalan untuk angsuran " . rupiah($nomPinjPkk + $nomPinjJasa) . ".";
                    }
                }

                if ($rowInserted) {
                    $processedRowCount++;
                }
            }

            $db->commit();
        } catch (Exception $e) {
            $db->rollBack();
            set_flash('error', 'Terjadi kesalahan saat mengimpor Excel: ' . htmlspecialchars($e->getMessage()));
            redirect('potongan.php');
        }

        $totalTx = $cntSimp + $cntPend + $cntAngs;
        if ($totalTx > 0) {
            $msg = "Import Excel berhasil! Tercatat <strong>{$totalTx} transaksi</strong> dari <strong>{$processedRowCount} baris anggota</strong> (Simpanan: <strong>{$cntSimp}</strong>, Simp. Pendidikan: <strong>{$cntPend}</strong>, Angsuran Pinjaman: <strong>{$cntAngs}</strong>).";
            if (!empty($warnings)) {
                $previewWarn = array_slice($warnings, 0, 5);
                $moreCnt = count($warnings) - count($previewWarn);
                $msg .= '<br><small>Catatan (' . count($warnings) . ' dilewati): ' . htmlspecialchars(implode(' | ', $previewWarn)) . ($moreCnt > 0 ? " (+{$moreCnt} lainnya)" : '') . '</small>';
            }
            set_flash('success', $msg);
        } else {
            $errMsg = 'Tidak ada transaksi yang berhasil diimpor dari file Excel.';
            if (!empty($warnings)) {
                $errMsg .= '<br><small>' . htmlspecialchars(implode(' | ', array_slice($warnings, 0, 5))) . '</small>';
            }
            set_flash('warning', $errMsg);
        }

        if ($firstImportedFilter !== null) {
            redirect('potongan.php?filter_metode=' . urlencode($firstImportedFilter['metode']) . '&filter_bulan=' . (int)$firstImportedFilter['bulan'] . '&filter_tahun=' . (int)$firstImportedFilter['tahun']);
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

// Daftar lengkap untuk modal Edit Potongan (termasuk yang nonaktif/selesai/lunas)
$semuaAnggotaPot = $db->query("SELECT id, no_anggota, nama FROM anggota ORDER BY nama ASC")->fetchAll();
$semuaSpPot = $db->query("
    SELECT sp.*, a.nama AS nama_anggota, a.no_anggota
    FROM simpanan_pendidikan sp
    JOIN anggota a ON sp.anggota_id = a.id
    ORDER BY a.nama ASC, sp.id DESC
")->fetchAll();
$semuaPinjPot = $db->query("
    SELECT p.*, a.nama AS nama_anggota, a.no_anggota
    FROM pinjaman p
    JOIN anggota a ON p.anggota_id = a.id
    ORDER BY a.nama ASC, p.id DESC
")->fetchAll();

// =========================================================================
// AMBIL DATA RIWAYAT POTONGAN (SIMPANAN + SIMP. PENDIDIKAN + ANGSURAN)
// =========================================================================
$rowsSimpanan = $db->query("
    SELECT s.*, a.nama AS nama_anggota, a.no_anggota, a.pekerjaan AS pekerjaan_anggota
    FROM simpanan s
    JOIN anggota a ON s.anggota_id = a.id
    WHERE s.tipe_transaksi = 'setor'
      AND (LOWER(COALESCE(s.keterangan, '')) LIKE '%gaji%' OR LOWER(COALESCE(s.keterangan, '')) LIKE '%tpp%')
    ORDER BY COALESCE(s.urutan_input, 0) ASC, s.id ASC
")->fetchAll();

$rowsPendidikan = $db->query("
    SELECT sps.*, sp.no_rekening, sp.tenor_bulan, sp.anggota_id,
           a.nama AS nama_anggota, a.no_anggota, a.pekerjaan AS pekerjaan_anggota
    FROM simpanan_pendidikan_setoran sps
    JOIN simpanan_pendidikan sp ON sps.simpanan_pendidikan_id = sp.id
    JOIN anggota a ON sp.anggota_id = a.id
    WHERE LOWER(COALESCE(sps.keterangan, '')) LIKE '%gaji%'
       OR LOWER(COALESCE(sps.keterangan, '')) LIKE '%tpp%'
    ORDER BY COALESCE(sps.urutan_input, 0) ASC, sps.id ASC
")->fetchAll();

$rowsAngsuran = $db->query("
    SELECT ag.*, p.no_pinjaman, p.lama_bulan, p.anggota_id,
           a.nama AS nama_anggota, a.no_anggota, a.pekerjaan AS pekerjaan_anggota
    FROM angsuran ag
    JOIN pinjaman p ON ag.pinjaman_id = p.id
    JOIN anggota a ON p.anggota_id = a.id
    WHERE LOWER(COALESCE(ag.keterangan, '')) LIKE '%gaji%'
       OR LOWER(COALESCE(ag.keterangan, '')) LIKE '%tpp%'
    ORDER BY COALESCE(ag.urutan_input, 0) ASC, ag.id ASC
")->fetchAll();

$allPotongan = [];

foreach ($rowsSimpanan as $s) {
    $nominalVal = (float)$s['nominal'];
    $jenisLabel = match($s['jenis_simpanan']) {
        'pokok' => 'Pokok',
        'wajib' => 'Wajib',
        'sukarela', 'manasuka' => 'Manasuka',
        default => ucfirst($s['jenis_simpanan'])
    };

    $parsedKet = parse_potongan_keterangan($s['keterangan'] ?? '', $s['tanggal']);

    $allPotongan[] = [
        'modul'          => 'simpanan',
        'id'             => (int)$s['id'],
        'urutan_input'   => (int)($s['urutan_input'] ?? 0),
        'anggota_id'     => (int)$s['anggota_id'],
        'tanggal'        => $s['tanggal'],
        'created_at'     => $s['created_at'] ?? ($s['tanggal'] . ' 00:00:00'),
        'jenis'          => $jenisLabel,
        'jenis_simpanan' => $s['jenis_simpanan'],
        'nama_anggota'   => $s['nama_anggota'],
        'no_anggota'     => $s['no_anggota'],
        'status_pegawai' => (strtoupper(trim($s['pekerjaan_anggota'] ?? '')) === 'ASN') ? 'ASN' : 'Non',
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
    $parsedKet = parse_potongan_keterangan($sp['keterangan'] ?? '', $sp['tanggal_bayar']);

    $allPotongan[] = [
        'modul'                  => 'simpanan_pendidikan',
        'id'                     => (int)$sp['id'],
        'urutan_input'           => (int)($sp['urutan_input'] ?? 0),
        'anggota_id'             => (int)$sp['anggota_id'],
        'simpanan_pendidikan_id' => (int)$sp['simpanan_pendidikan_id'],
        'tanggal'                => $sp['tanggal_bayar'],
        'created_at'     => $sp['created_at'] ?? ($sp['tanggal_bayar'] . ' 00:00:00'),
        'jenis'          => $sp['no_rekening'],
        'setoran_ke'     => (int)$sp['setoran_ke'],
        'tenor_bulan'    => (int)$sp['tenor_bulan'],
        'nama_anggota'   => $sp['nama_anggota'],
        'no_anggota'     => $sp['no_anggota'],
        'status_pegawai' => (strtoupper(trim($sp['pekerjaan_anggota'] ?? '')) === 'ASN') ? 'ASN' : 'Non',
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
    $parsedKet = parse_potongan_keterangan($ag['keterangan'] ?? '', $ag['tanggal_bayar']);

    $allPotongan[] = [
        'modul'          => 'angsuran',
        'id'             => (int)$ag['id'],
        'urutan_input'   => (int)($ag['urutan_input'] ?? 0),
        'anggota_id'     => (int)$ag['anggota_id'],
        'pinjaman_id'    => (int)$ag['pinjaman_id'],
        'tanggal'        => $ag['tanggal_bayar'],
        'created_at'     => $ag['created_at'] ?? ($ag['tanggal_bayar'] . ' 00:00:00'),
        'jenis'          => $ag['no_pinjaman'],
        'angsuran_ke'    => (int)$ag['angsuran_ke'],
        'lama_bulan'     => (int)$ag['lama_bulan'],
        'nama_anggota'   => $ag['nama_anggota'],
        'no_anggota'     => $ag['no_anggota'],
        'status_pegawai' => (strtoupper(trim($ag['pekerjaan_anggota'] ?? '')) === 'ASN') ? 'ASN' : 'Non',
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

// Urutkan berdasarkan urutan input transaksi (semakin baru semakin ke bawah)
usort($allPotongan, function($a, $b) {
    $ua = (int)($a['urutan_input'] ?? 0);
    $ub = (int)($b['urutan_input'] ?? 0);
    if ($ua > 0 && $ub > 0 && $ua !== $ub) {
        return $ua <=> $ub;
    }
    if ($ua !== $ub) {
        return ($ua === 0 ? PHP_INT_MAX : $ua) <=> ($ub === 0 ? PHP_INT_MAX : $ub);
    }
    $cmpCreated = strcmp($a['created_at'], $b['created_at']);
    if ($cmpCreated !== 0) return $cmpCreated;
    $cmpTgl = strcmp($a['tanggal'], $b['tanggal']);
    if ($cmpTgl !== 0) return $cmpTgl;
    return $a['id'] <=> $b['id'];
});

// Kumpulkan daftar Tahun & Kombinasi Keterangan/Bulan/Tahun yang tersedia untuk filter
$availableYears = [$tahunBukuDefault => true, (int)date('Y') => true];
$availableBatches = [];
foreach ($allPotongan as $item) {
    $availableYears[(int)$item['tahun']] = true;
    $batchKey = $item['metode'] . '|' . $item['bulan'] . '|' . $item['tahun'];
    if (!isset($availableBatches[$batchKey])) {
        $availableBatches[$batchKey] = [
            'metode' => $item['metode'],
            'bulan'  => (int)$item['bulan'],
            'tahun'  => (int)$item['tahun'],
            'label'  => $item['metode'] . ' - ' . nama_bulan($item['bulan']) . ' ' . $item['tahun'],
            'count'  => 0
        ];
    }
    $availableBatches[$batchKey]['count']++;
}
krsort($availableYears);
uasort($availableBatches, function($a, $b) {
    if ($a['tahun'] !== $b['tahun']) return $b['tahun'] <=> $a['tahun'];
    if ($a['bulan'] !== $b['bulan']) return $b['bulan'] <=> $a['bulan'];
    return strcmp($a['metode'], $b['metode']);
});

// Baca Filter GET: Keterangan (Gaji / TPP), Status (ASN / Non), Bulan (multi-select), Tahun
$filterMetode = $_GET['filter_metode'] ?? 'semua';
if (!in_array($filterMetode, ['semua', 'Gaji', 'TPP'])) {
    $filterMetode = 'semua';
}
$filterStatusPeg = $_GET['filter_status'] ?? 'semua';
if (!in_array($filterStatusPeg, ['semua', 'ASN', 'Non'])) {
    $filterStatusPeg = 'semua';
}
// Enforce constraints: TPP -> hanya ASN, Non -> hanya Gaji
if ($filterMetode === 'TPP' && $filterStatusPeg === 'Non') {
    $filterStatusPeg = 'ASN';
}

// Multi-select bulan: dukung array filter_bulan[] atau string tunggal/koma
$filterBulanArr = [];
if (isset($_GET['filter_bulan'])) {
    $rawBln = $_GET['filter_bulan'];
    if (is_array($rawBln)) {
        foreach ($rawBln as $bItem) {
            if (is_numeric($bItem) && (int)$bItem >= 1 && (int)$bItem <= 12) {
                $filterBulanArr[] = (int)$bItem;
            }
        }
    } elseif ($rawBln !== 'semua' && $rawBln !== '') {
        foreach (explode(',', (string)$rawBln) as $bItem) {
            if (is_numeric(trim($bItem)) && (int)$bItem >= 1 && (int)$bItem <= 12) {
                $filterBulanArr[] = (int)$bItem;
            }
        }
    }
}
$filterBulanArr = array_values(array_unique($filterBulanArr));
sort($filterBulanArr);
$filterBulan = (count($filterBulanArr) === 1) ? $filterBulanArr[0] : (empty($filterBulanArr) ? 'semua' : 'multi');

$filterTahunRaw = $_GET['filter_tahun'] ?? 'semua';
$filterTahun = ($filterTahunRaw !== 'semua' && is_numeric($filterTahunRaw))
    ? (int)$filterTahunRaw
    : 'semua';

// Terapkan Filter & Hitung Rincian Total Masing-Masing Jenis Potongan
$listPotongan = [];
$totalPotPokok = 0;
$totalPotWajib = 0;
$totalPotManasuka = 0;
$totalPotPendidikan = 0;
$totalPotAngsuran = 0;
$totalPotAngsuranPokok = 0;
$totalPotAngsuranJasa = 0;

$noUrutInput = 1;
foreach ($allPotongan as $row) {
    if ($filterMetode !== 'semua' && $row['metode'] !== $filterMetode) continue;
    if ($filterStatusPeg !== 'semua' && ($row['status_pegawai'] ?? 'Non') !== $filterStatusPeg) continue;
    if (!empty($filterBulanArr) && !in_array((int)$row['bulan'], $filterBulanArr, true)) continue;
    if ($filterTahun !== 'semua' && (int)$row['tahun'] !== $filterTahun) continue;

    $row['no_urut'] = $noUrutInput++;
    $listPotongan[] = $row;

    if ($row['modul'] === 'simpanan') {
        if ($row['jenis_simpanan'] === 'pokok') {
            $totalPotPokok += $row['nominal'];
        } elseif ($row['jenis_simpanan'] === 'wajib') {
            $totalPotWajib += $row['nominal'];
        } else {
            $totalPotManasuka += $row['nominal'];
        }
    } elseif ($row['modul'] === 'simpanan_pendidikan') {
        $totalPotPendidikan += $row['nominal'];
    } elseif ($row['modul'] === 'angsuran') {
        $totalPotAngsuran += $row['nominal'];
        $totalPotAngsuranPokok += $row['pokok'];
        $totalPotAngsuranJasa += $row['jasa'];
    }
}

$totalPotSimpanan = $totalPotPokok + $totalPotWajib + $totalPotManasuka;
$totalPotSemua = $totalPotSimpanan + $totalPotPendidikan + $totalPotAngsuran;

$bulanShortMap = [1=>'Jan',2=>'Feb',3=>'Mar',4=>'Apr',5=>'Mei',6=>'Jun',7=>'Jul',8=>'Ags',9=>'Sep',10=>'Okt',11=>'Nov',12=>'Des'];
$filterLabelParts = [];
$filterLabelParts[] = ($filterMetode === 'semua') ? 'Semua (Gaji & TPP)' : $filterMetode;
if ($filterStatusPeg !== 'semua') $filterLabelParts[] = $filterStatusPeg;
if (empty($filterBulanArr)) {
    $filterLabelParts[] = 'Semua Bulan';
} else {
    $filterLabelParts[] = implode(', ', array_map(fn($m) => $bulanShortMap[$m], $filterBulanArr));
}
$filterLabelParts[] = ($filterTahun === 'semua') ? 'Semua Tahun' : (string)$filterTahun;
$activeFilterLabel = implode(' • ', $filterLabelParts);
$isFilterActive = ($filterMetode !== 'semua' || $filterStatusPeg !== 'semua' || !empty($filterBulanArr) || $filterTahun !== 'semua');

$pageTitle = 'Potongan Gaji & TPP';
$pageSubtitle = 'Input transaksi Kas SP dari potongan langsung oleh bendahara tempat kerja';
$activePage = 'potongan';

require_once __DIR__ . '/header.php';
?>

<style>
.pot-filter-grid {
  display: grid;
  grid-template-columns: auto auto 1fr auto;
  gap: 24px;
  align-items: start;
}
.pot-filter-group-title {
  font-size: 0.78rem;
  font-weight: 700;
  color: #334155;
  margin-bottom: 10px;
}
.pot-pill-col {
  display: flex;
  flex-direction: column;
  gap: 8px;
}
.pot-pill-grid-6 {
  display: grid;
  grid-template-columns: repeat(6, minmax(46px, auto));
  gap: 8px;
}
.pot-pill-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  padding: 6px 14px;
  font-size: 0.82rem;
  font-weight: 600;
  border-radius: 8px;
  border: 1px solid #cbd5e1;
  background: #ffffff;
  color: #1e293b;
  cursor: pointer;
  transition: all 0.15s ease;
  user-select: none;
  min-width: 52px;
}
.pot-pill-btn:hover:not(:disabled) {
  border-color: #059669;
  color: #047857;
  background: #f0fdf4;
}
.pot-pill-btn.active {
  background: #059669;
  border-color: #059669;
  color: #ffffff;
  box-shadow: 0 2px 6px rgba(5, 150, 105, 0.25);
}
.pot-pill-btn:disabled {
  opacity: 0.4;
  cursor: not-allowed;
  background: #f1f5f9;
  color: #94a3b8;
  border-color: #e2e8f0;
}
@media (max-width: 900px) {
  .pot-filter-grid {
    grid-template-columns: 1fr 1fr;
  }
}
@media (max-width: 560px) {
  .pot-filter-grid {
    grid-template-columns: 1fr;
  }
}
</style>

<!-- Filter Pill Keterangan, Status, Bulan (Multi-Pilih) & Tahun -->
<div class="card" style="margin-bottom: 20px;">
  <div style="padding: 16px 22px;">
    <form method="GET" action="potongan.php" id="formPotonganFilter">
      <input type="hidden" name="filter_metode" id="hidFilterMetode" value="<?= htmlspecialchars($filterMetode) ?>">
      <input type="hidden" name="filter_status" id="hidFilterStatus" value="<?= htmlspecialchars($filterStatusPeg) ?>">
      <input type="hidden" name="filter_bulan" id="hidFilterBulan" value="<?= htmlspecialchars(implode(',', $filterBulanArr)) ?>">

      <div class="pot-filter-grid">
        <!-- Keterangan: Gaji / TPP -->
        <div>
          <div class="pot-filter-group-title">Keterangan</div>
          <div class="pot-pill-col">
            <button type="button" class="pot-pill-btn <?= $filterMetode === 'Gaji' ? 'active' : '' ?>" id="btnMetodeGaji" onclick="togglePotMetode('Gaji')">Gaji</button>
            <button type="button" class="pot-pill-btn <?= $filterMetode === 'TPP' ? 'active' : '' ?>" id="btnMetodeTPP" onclick="togglePotMetode('TPP')">TPP</button>
          </div>
        </div>

        <!-- Status: ASN / Non -->
        <div>
          <div class="pot-filter-group-title">Status</div>
          <div class="pot-pill-col">
            <button type="button" class="pot-pill-btn <?= $filterStatusPeg === 'ASN' ? 'active' : '' ?>" id="btnStatusASN" onclick="togglePotStatus('ASN')">ASN</button>
            <button type="button" class="pot-pill-btn <?= $filterStatusPeg === 'Non' ? 'active' : '' ?>" id="btnStatusNon" onclick="togglePotStatus('Non')">Non</button>
          </div>
        </div>

        <!-- Bulan: Jan..Jun / Jul..Des (Multi-select) -->
        <div>
          <div class="pot-filter-group-title">Bulan</div>
          <div class="pot-pill-grid-6">
            <?php for ($m = 1; $m <= 12; $m++):
              $isBlnOn = in_array($m, $filterBulanArr, true);
            ?>
              <button type="button" class="pot-pill-btn pot-btn-bulan <?= $isBlnOn ? 'active' : '' ?>" data-bulan="<?= $m ?>" onclick="togglePotBulan(<?= $m ?>, this)">
                <?= $bulanShortMap[$m] ?>
              </button>
            <?php endfor; ?>
          </div>
        </div>

        <!-- Tahun -->
        <div>
          <div class="pot-filter-group-title">Tahun</div>
          <select name="filter_tahun" class="form-select" style="min-width: 110px; font-size: 0.85rem; padding: 6px 12px; border-radius: 8px; font-weight: 600;" onchange="this.form.submit()">
            <option value="semua" <?= $filterTahun === 'semua' ? 'selected' : '' ?>>Semua</option>
            <?php foreach (array_keys($availableYears) as $yr): ?>
              <option value="<?= $yr ?>" <?= ($filterTahun === (int)$yr) ? 'selected' : '' ?>><?= $yr ?></option>
            <?php endforeach; ?>
          </select>
          <?php if ($isFilterActive): ?>
            <div style="margin-top: 8px;">
              <a href="potongan.php" class="btn btn-secondary btn-sm" style="width: 100%; font-size: 0.76rem; padding: 4px 10px; justify-content: center;">Reset</a>
            </div>
          <?php endif; ?>
        </div>
      </div>
    </form>
  </div>
</div>

<script>
(function() {
  const form = document.getElementById('formPotonganFilter');
  const hidMetode = document.getElementById('hidFilterMetode');
  const hidStatus = document.getElementById('hidFilterStatus');
  const hidBulan = document.getElementById('hidFilterBulan');
  const btnTPP = document.getElementById('btnMetodeTPP');
  const btnNon = document.getElementById('btnStatusNon');

  function syncConstraints() {
    if (!hidMetode || !hidStatus) return;
    if (hidMetode.value === 'TPP') {
      if (btnNon) btnNon.disabled = true;
      if (hidStatus.value === 'Non') hidStatus.value = 'ASN';
    } else if (btnNon) {
      btnNon.disabled = false;
    }
    if (hidStatus.value === 'Non') {
      if (btnTPP) btnTPP.disabled = true;
      if (hidMetode.value === 'TPP') hidMetode.value = 'Gaji';
    } else if (btnTPP) {
      btnTPP.disabled = false;
    }
  }
  syncConstraints();

  window.togglePotMetode = function(val) {
    if (hidMetode.value === val) {
      hidMetode.value = 'semua';
    } else {
      hidMetode.value = val;
      if (val === 'TPP') {
        hidStatus.value = 'ASN';
      }
    }
    form.submit();
  };

  window.togglePotStatus = function(val) {
    if (hidStatus.value === val) {
      hidStatus.value = 'semua';
    } else {
      hidStatus.value = val;
      if (val === 'Non') {
        hidMetode.value = 'Gaji';
      }
    }
    form.submit();
  };

  window.togglePotBulan = function(blnNum, btnEl) {
    const cur = hidBulan.value ? hidBulan.value.split(',').filter(Boolean).map(Number) : [];
    const idx = cur.indexOf(blnNum);
    if (idx >= 0) {
      cur.splice(idx, 1);
    } else {
      cur.push(blnNum);
    }
    cur.sort((a, b) => a - b);
    hidBulan.value = cur.join(',');
    form.submit();
  };
})();
</script>

<!-- Ringkasan Potongan Kas SP (Rincian Masing-Masing Jenis) -->
<style>
.stats-grid-potongan {
  display: grid;
  grid-template-columns: repeat(3, 1fr);
  gap: 16px;
  margin-bottom: 24px;
}
@media (max-width: 1024px) {
  .stats-grid-potongan {
    grid-template-columns: repeat(2, 1fr);
  }
}
@media (max-width: 600px) {
  .stats-grid-potongan {
    grid-template-columns: 1fr;
  }
}

/* Excel-Style Table Header Sort & AutoFilter */
.th-excel-filter {
  cursor: pointer;
  user-select: none;
  transition: background-color 0.15s ease;
}
.th-excel-filter:hover {
  background-color: #eef2f6 !important;
}
.th-excel-filter.is-filtered,
.th-excel-filter.is-sorted {
  background-color: #ecfdf5 !important;
  color: #065f46 !important;
}
.th-excel-wrap {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 6px;
  width: 100%;
}
.excel-th-btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 20px;
  height: 20px;
  padding: 0;
  flex-shrink: 0;
  border: 1px solid #cbd5e1;
  border-radius: 4px;
  background: linear-gradient(180deg, #ffffff 0%, #f1f5f9 100%);
  color: #475569;
  cursor: pointer;
  box-shadow: 0 1px 1px rgba(15, 23, 42, 0.05);
  transition: all 0.15s ease;
}
.th-excel-filter:hover .excel-th-btn {
  border-color: #94a3b8;
  color: #0f172a;
}
.th-excel-filter.is-filtered .excel-th-btn,
.th-excel-filter.is-sorted .excel-th-btn {
  border-color: #10b981;
  background: #d1fae5;
  color: #047857;
}

/* Popover Dropdown ala Excel AutoFilter */
.excel-filter-popover {
  position: fixed;
  z-index: 9999;
  width: 275px;
  background: #ffffff;
  border: 1px solid #cbd5e1;
  border-radius: 8px;
  box-shadow: 0 12px 28px rgba(15, 23, 42, 0.18), 0 2px 6px rgba(15, 23, 42, 0.08);
  font-size: 0.82rem;
  color: #1e293b;
  display: none;
  overflow: hidden;
}
.excel-filter-popover.open {
  display: block;
}
.excel-pop-section {
  padding: 6px;
  border-bottom: 1px solid #e2e8f0;
}
.excel-pop-action {
  display: flex;
  align-items: center;
  gap: 9px;
  width: 100%;
  padding: 7px 9px;
  border: none;
  border-radius: 5px;
  background: transparent;
  color: #1e293b;
  font-size: 0.82rem;
  font-weight: 500;
  text-align: left;
  cursor: pointer;
  transition: background-color 0.12s ease;
}
.excel-pop-action:hover:not(:disabled) {
  background-color: #f1f5f9;
}
.excel-pop-action.active {
  background-color: #ecfdf5;
  color: #047857;
  font-weight: 700;
}
.excel-pop-action:disabled {
  opacity: 0.45;
  cursor: not-allowed;
}
.excel-sort-badge {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 24px;
  height: 20px;
  border-radius: 4px;
  background: #f1f5f9;
  border: 1px solid #cbd5e1;
  font-size: 0.68rem;
  font-weight: 800;
  color: #0f172a;
  flex-shrink: 0;
  letter-spacing: -0.5px;
}
.excel-pop-action.active .excel-sort-badge {
  background: #d1fae5;
  border-color: #10b981;
  color: #047857;
}
.excel-pop-body {
  padding: 8px 10px;
}
.excel-search-box {
  position: relative;
  margin-bottom: 8px;
}
.excel-search-box input {
  width: 100%;
  padding: 6px 10px 6px 28px;
  font-size: 0.81rem;
  border: 1px solid #cbd5e1;
  border-radius: 5px;
  outline: none;
  background: #fff;
  color: #0f172a;
}
.excel-search-box input:focus {
  border-color: var(--primary);
  box-shadow: 0 0 0 2px rgba(16, 185, 129, 0.15);
}
.excel-search-box svg {
  position: absolute;
  left: 8px;
  top: 50%;
  transform: translateY(-50%);
  color: #94a3b8;
  pointer-events: none;
}
.excel-value-box {
  border: 1px solid #cbd5e1;
  border-radius: 5px;
  background: #ffffff;
  max-height: 205px;
  overflow-y: auto;
  padding: 4px 0;
}
.excel-chk-row {
  display: flex;
  align-items: center;
  gap: 8px;
  padding: 5px 10px;
  cursor: pointer;
  font-size: 0.81rem;
  color: #1e293b;
  user-select: none;
}
.excel-chk-row:hover {
  background-color: #f8fafc;
}
.excel-chk-all {
  font-weight: 700;
  border-bottom: 1px solid #f1f5f9;
  position: sticky;
  top: 0;
  background: #ffffff;
  z-index: 1;
}
.excel-chk-row input[type="checkbox"] {
  width: 15px;
  height: 15px;
  accent-color: #059669;
  cursor: pointer;
  flex-shrink: 0;
  margin: 0;
}
.excel-chk-label {
  flex: 1;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
.excel-chk-count {
  font-size: 0.72rem;
  color: #94a3b8;
  flex-shrink: 0;
}
.excel-pop-footer {
  display: flex;
  justify-content: flex-end;
  gap: 8px;
  padding: 8px 10px;
  background: #f8fafc;
  border-top: 1px solid #e2e8f0;
}
</style>
<div class="stats-grid-potongan">
  <div class="stat-card">
    <div>
      <div class="stat-title">Simpanan Pokok</div>
      <div class="stat-value text-green"><?= rupiah($totalPotPokok) ?></div>
      <div class="stat-hint">Total potongan simpanan pokok</div>
    </div>
    <div class="stat-icon green">
      <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
    </div>
  </div>

  <div class="stat-card">
    <div>
      <div class="stat-title">Simpanan Wajib</div>
      <div class="stat-value text-blue"><?= rupiah($totalPotWajib) ?></div>
      <div class="stat-hint">Total potongan simpanan wajib</div>
    </div>
    <div class="stat-icon blue">
      <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
    </div>
  </div>

  <div class="stat-card">
    <div>
      <div class="stat-title">Simpanan Manasuka</div>
      <div class="stat-value text-green"><?= rupiah($totalPotManasuka) ?></div>
      <div class="stat-hint">Total potongan simpanan manasuka</div>
    </div>
    <div class="stat-icon green">
      <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 7h8m0 0v8m0-8l-8 8-4-4-6 6"/></svg>
    </div>
  </div>

  <div class="stat-card">
    <div>
      <div class="stat-title">Simpanan Pendidikan</div>
      <div class="stat-value text-blue"><?= rupiah($totalPotPendidikan) ?></div>
      <div class="stat-hint">Setoran rekening berjangka</div>
    </div>
    <div class="stat-icon blue">
      <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 14l9-5-9-5-9 5 9 5zm0 0l6.16-3.422a12.083 12.083 0 01.665 6.479A11.952 11.952 0 0012 20.055a11.952 11.952 0 00-6.824-2.998 12.078 12.078 0 01.665-6.479L12 14zm-4 6v-7.5l4-2.222"/></svg>
    </div>
  </div>

  <div class="stat-card">
    <div>
      <div class="stat-title">Angsuran Pinjaman</div>
      <div class="stat-value text-green"><?= rupiah($totalPotAngsuran) ?></div>
      <div class="stat-hint">Pokok: <strong><?= nominal($totalPotAngsuranPokok) ?></strong> &bull; Jasa: <strong><?= nominal($totalPotAngsuranJasa) ?></strong></div>
    </div>
    <div class="stat-icon amber">
      <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M7 15h1m4 0h1m-7 4h12a3 3 0 003-3V8a3 3 0 00-3-3H6a3 3 0 00-3 3v8a3 3 0 003 3z"/></svg>
    </div>
  </div>

  <div class="stat-card" style="border: 1.5px solid #a7f3d0; background: #f0fdf4;">
    <div>
      <div class="stat-title" style="color: #065f46;">Total Potongan Kas SP</div>
      <div class="stat-value" style="color: #047857;"><?= rupiah($totalPotSemua) ?></div>
      <div class="stat-hint" style="color: #065f46;"><?= count($listPotongan) ?> transaksi &bull; <?= htmlspecialchars($activeFilterLabel) ?></div>
    </div>
    <div class="stat-icon green">
      <svg width="24" height="24" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 14l6-6m-5.5.5h.01m4.99 5h.01M19 21V5a2 2 0 00-2-2H7a2 2 0 00-2 2v16l3.5-2 3.5 2 3.5-2 3.5 2z"/></svg>
    </div>
  </div>
</div>

<!-- Main Table Card -->
<div class="card">
  <div class="card-header" style="flex-wrap: wrap; gap: 12px;">
    <div>
      <h3 style="margin: 0;">Daftar Riwayat Potongan Kas SP</h3>
      <p style="margin: 2px 0 0 0; font-size: 0.82rem; color: var(--text-muted);">
        Menampilkan <strong id="potonganVisibleCount"><?= count($listPotongan) ?></strong><span id="potonganTotalCountSuffix"></span> transaksi (<?= htmlspecialchars($activeFilterLabel) ?>)
      </p>
    </div>
    <div class="card-header-actions" style="flex-wrap: wrap; gap: 8px;">
      <button type="button" id="btnResetExcelTable" class="btn btn-secondary btn-sm" style="display: none; border: 1px solid #fca5a5; background: #fef2f2; color: #b91c1c; font-weight: 600; padding: 7px 11px;" onclick="resetAllPotonganExcelFilters()">
        Reset Sort/Filter Tabel
      </button>
      <input type="text" id="potonganQuickSearch" class="form-control" style="width: 210px; padding: 7px 12px; font-size: 0.85rem;" placeholder="Cari nama, jenis, keterangan...">
      <a href="potongan.php?download_template=xlsx" class="btn btn-secondary" style="border: 1px solid #cbd5e1; background: #ffffff; color: var(--secondary);" title="Unduh Template Excel (.xlsx)">
        <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
        Template Excel
      </a>
      <button type="button" class="btn btn-secondary" style="border: 1px solid #6ee7b7; background: #ecfdf5; color: #047857; font-weight: 700;" onclick="openModal('modalUploadExcelPotongan')">
        <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"/></svg>
        Upload Excel
      </button>
      <button type="button" class="btn btn-primary" onclick="openModal('modalPotonganSimpanan')">
        <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
        Input Simpanan
      </button>
      <button type="button" class="btn btn-secondary" style="border: 1px solid #bfdbfe; background: #eff6ff; color: #1e40af;" onclick="openModal('modalPotonganPendidikan')">
        <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
        Input Simp. Pendidikan
      </button>
      <button type="button" class="btn btn-secondary" style="border: 1px solid #ddd6fe; background: #f5f3ff; color: #5b21b6;" onclick="openModal('modalPotonganPinjaman')">
        <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
        Input Pembayaran Pinjaman
      </button>
    </div>
  </div>

  <div class="table-freeze-container" id="potonganFreezeContainer">
    <table class="table" id="tablePotongan">
      <thead>
        <tr>
          <th class="th-excel-filter" data-excel-col="no" data-excel-label="No." style="width: 72px;">
            <div class="th-excel-wrap">
              <span>No.</span>
              <button type="button" class="excel-th-btn" title="Sort & Filter No." aria-label="Sort & Filter No.">
                <svg class="excel-th-icon" width="11" height="11" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg>
              </button>
            </div>
          </th>
          <th class="th-excel-filter" data-excel-col="tanggal" data-excel-label="Tanggal" style="width: 120px;">
            <div class="th-excel-wrap">
              <span>Tanggal</span>
              <button type="button" class="excel-th-btn" title="Sort & Filter Tanggal" aria-label="Sort & Filter Tanggal">
                <svg class="excel-th-icon" width="11" height="11" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg>
              </button>
            </div>
          </th>
          <th style="width: 128px; white-space: nowrap;">ID Anggota</th>
          <th class="th-excel-filter" data-excel-col="nama" data-excel-label="Nama">
            <div class="th-excel-wrap">
              <span>Nama</span>
              <button type="button" class="excel-th-btn" title="Sort & Filter Nama" aria-label="Sort & Filter Nama">
                <svg class="excel-th-icon" width="11" height="11" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg>
              </button>
            </div>
          </th>
          <th class="th-excel-filter" data-excel-col="jenis" data-excel-label="Jenis" style="width: 175px;">
            <div class="th-excel-wrap">
              <span>Jenis</span>
              <button type="button" class="excel-th-btn" title="Sort & Filter Jenis" aria-label="Sort & Filter Jenis">
                <svg class="excel-th-icon" width="11" height="11" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg>
              </button>
            </div>
          </th>
          <th style="text-align: right; width: 175px;">Nominal (Rp)</th>
          <th style="width: 195px;">Keterangan</th>
          <th style="width: 90px; text-align: center;">Aksi</th>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($listPotongan)): ?>
          <tr><td colspan="8" style="text-align:center; padding:32px; color:var(--text-subtle);">Belum ada catatan transaksi potongan Gaji / TPP.</td></tr>
        <?php else: ?>
          <?php foreach ($listPotongan as $row): ?>
            <tr class="potongan-data-row"
                data-no="<?= (int)$row['no_urut'] ?>"
                data-tanggal="<?= htmlspecialchars(tgl_dmy($row['tanggal'])) ?>"
                data-tanggal-ymd="<?= htmlspecialchars($row['tanggal']) ?>"
                data-jenis="<?= htmlspecialchars($row['jenis']) ?>"
                data-nama="<?= htmlspecialchars($row['nama_anggota']) ?>">
              <td style="text-align: center; font-weight: 600; color: var(--text-muted); white-space: nowrap;"><?= (int)$row['no_urut'] ?></td>
              <td style="white-space: nowrap;"><?= tgl_dmy($row['tanggal']) ?></td>
              <td style="white-space: nowrap; font-weight: 600; color: var(--text-muted); font-size: 0.82rem;"><?= htmlspecialchars($row['no_anggota']) ?></td>
              <td style="font-weight: 600; color: var(--secondary);"><?= htmlspecialchars($row['nama_anggota']) ?></td>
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
                            "anggota_id" => $row["anggota_id"] ?? 0,
                            "simpanan_pendidikan_id" => $row["simpanan_pendidikan_id"] ?? 0,
                            "setoran_ke" => $row["setoran_ke"] ?? 1,
                            "pinjaman_id" => $row["pinjaman_id"] ?? 0,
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
          <tr id="potonganFilterEmptyRow" style="display: none;">
            <td colspan="7" style="text-align: center; padding: 28px; color: var(--text-subtle);">
              Tidak ada transaksi yang cocok dengan filter / pencarian tabel.
            </td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Popover Sort & Filter Tabel ala Microsoft Excel -->
<div id="excelFilterPopover" class="excel-filter-popover" role="dialog" aria-label="Sort dan Filter Kolom">
  <div class="excel-pop-section">
    <button type="button" class="excel-pop-action" id="btnExcelSortAsc">
      <span class="excel-sort-badge" id="badgeExcelSortAsc">A↓Z</span>
      <span id="lblExcelSortAsc">Urutkan A ke Z</span>
    </button>
    <button type="button" class="excel-pop-action" id="btnExcelSortDesc">
      <span class="excel-sort-badge" id="badgeExcelSortDesc">Z↓A</span>
      <span id="lblExcelSortDesc">Urutkan Z ke A</span>
    </button>
  </div>
  <div class="excel-pop-section">
    <button type="button" class="excel-pop-action" id="btnExcelClearCol" disabled>
      <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="flex-shrink:0; color:#dc2626;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 4a1 1 0 011-1h16a1 1 0 011 1v2.586a1 1 0 01-.293.707l-6.414 6.414a1 1 0 00-.293.707V17l-4 4v-6.586a1 1 0 00-.293-.707L3.293 7.293A1 1 0 013 6.586V4z"/><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 13l5 5m0-5l-5 5"/></svg>
      <span id="lblExcelClearCol">Hapus Filter</span>
    </button>
  </div>
  <div class="excel-pop-body">
    <div class="excel-search-box">
      <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
      <input type="text" id="excelFilterSearchInput" placeholder="Cari..." autocomplete="off">
    </div>
    <div class="excel-value-box" id="excelFilterValueBox">
      <label class="excel-chk-row excel-chk-all">
        <input type="checkbox" id="excelChkSelectAll" checked>
        <span class="excel-chk-label" id="excelChkSelectAllLabel">(Pilih Semua)</span>
      </label>
      <div id="excelFilterCheckboxList"></div>
    </div>
    <div id="excelFilterNoMatch" style="display:none; padding: 10px 4px 2px; text-align:center; font-size:0.78rem; color:#94a3b8;">
      Tidak ada item yang cocok.
    </div>
  </div>
  <div class="excel-pop-footer">
    <button type="button" class="btn btn-secondary btn-sm" id="btnExcelCancel" style="padding: 5px 14px; font-size: 0.8rem;">Batal</button>
    <button type="button" class="btn btn-primary btn-sm" id="btnExcelApply" style="padding: 5px 18px; font-size: 0.8rem;">OK</button>
  </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL UPLOAD EXCEL MASSAL POTONGAN KAS SP                                 -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="modalUploadExcelPotongan">
  <div class="modal-card" style="max-width: 640px;">
    <div class="modal-header">
      <div>
        <h3 style="margin: 0;">Upload File Excel Potongan Massal</h3>
        <p style="margin: 2px 0 0 0; font-size: 0.82rem; color: var(--text-muted);">
          Input seluruh potongan simpanan, simpanan pendidikan, dan angsuran pinjaman sekaligus
        </p>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalUploadExcelPotongan')">&times;</button>
    </div>
    <form method="POST" action="potongan.php" enctype="multipart/form-data">
      <input type="hidden" name="action" value="import_potongan_excel">
      <div class="modal-body">

        <div style="background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 8px; padding: 14px 16px; margin-bottom: 16px;">
          <div style="display: flex; justify-content: space-between; align-items: center; flex-wrap: wrap; gap: 10px; margin-bottom: 8px;">
            <strong style="color: #065f46; font-size: 0.88rem;">Format Kolom Excel (A s/d K):</strong>
            <a href="potongan.php?download_template=xlsx" class="btn btn-primary btn-sm" style="font-size: 0.78rem; padding: 5px 12px;">
              <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
              Unduh Template (.xlsx)
            </a>
          </div>
          <div style="font-size: 0.78rem; color: #166534; line-height: 1.55;">
            <code>A: Tanggal</code> &bull;
            <code>B: Nama</code> &bull;
            <code>C: Simp. Pokok</code> &bull;
            <code>D: Simp. Wajib</code> &bull;
            <code>E: Simp. Manasuka</code> &bull;
            <code>F: Simp. Pendidikan</code> &bull;
            <code>G: Pokok Pinjaman</code> &bull;
            <code>H: Jasa Pinjaman</code> &bull;
            <code>I: Keterangan (Gaji/TPP)</code> &bull;
            <code>J: Bulan (1-12)</code> &bull;
            <code>K: Tahun</code>
          </div>
          <div style="font-size: 0.76rem; color: #15803d; margin-top: 6px;">
            ℹ️ Nama anggota dengan gelar (mis. <em>S.Pd, M.Pd, Hj.</em>) otomatis dicocokkan ke Data Anggota. Kolom yang kosong / 0 dilewati otomatis.
          </div>
        </div>

        <div class="form-group">
          <label class="form-label">Pilih File Excel (.xlsx atau .csv) *</label>
          <input type="file" name="file_excel" class="form-control" accept=".xlsx,.csv" required style="padding: 9px 12px;">
        </div>

        <div style="background: #f8fafc; border: 1px dashed var(--border-color); border-radius: 8px; padding: 12px 14px; margin-top: 12px;">
          <div style="font-size: 0.8rem; font-weight: 700; color: var(--secondary); margin-bottom: 8px;">
            Default Cadangan (digunakan jika kolom I, J, atau K di Excel kosong):
          </div>
          <div class="form-row">
            <div class="form-col form-group" style="margin-bottom: 0;">
              <label class="form-label" style="font-size: 0.78rem;">Keterangan Default</label>
              <select name="default_keterangan" class="form-select" style="font-size: 0.84rem;">
                <option value="Gaji" selected>Gaji</option>
                <option value="TPP">TPP</option>
              </select>
            </div>
            <div class="form-col form-group" style="margin-bottom: 0;">
              <label class="form-label" style="font-size: 0.78rem;">Bulan (1-12)</label>
              <input type="number" name="default_bulan" class="form-control" min="1" max="12" value="<?= $bulanDefault ?>" style="font-size: 0.84rem; font-weight: 700;">
            </div>
            <div class="form-col form-group" style="margin-bottom: 0;">
              <label class="form-label" style="font-size: 0.78rem;">Tahun</label>
              <input type="number" name="default_tahun" class="form-control" min="2000" max="2099" value="<?= $tahunBukuDefault ?>" style="font-size: 0.84rem; font-weight: 700;">
            </div>
          </div>
        </div>

      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalUploadExcelPotongan')">Batal</button>
        <button type="submit" class="btn btn-primary">
          <svg width="17" height="17" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-8l-4-4m0 0L8 8m4-4v12"/></svg>
          Upload & Import Data
        </button>
      </div>
    </form>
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
      <input type="hidden" name="anggota_id" id="edit_pot_simp_anggota_id" required>
      <div class="modal-body">
        <div class="form-group" style="position: relative;">
          <label class="form-label">Pilih / Ubah Anggota Koperasi *</label>
          <div id="editPotSimpAnggotaTrigger" class="form-control" style="cursor: pointer; display: flex; justify-content: space-between; align-items: center; background: #fff;">
            <span id="editPotSimpAnggotaTriggerText" style="font-weight: 600; color: var(--secondary);">-- Pilih Anggota --</span>
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
          </div>
          <div id="editPotSimpAnggotaMenu" style="display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1px solid var(--border-color); border-radius: var(--radius-sm); box-shadow: 0 10px 25px -5px rgba(0,0,0,0.12); z-index: 1050; overflow: hidden;">
            <div style="padding: 8px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
              <input type="text" id="editPotSimpAnggotaSearch" class="form-control form-control-sm" placeholder="Ketik nama atau nomor anggota..." autocomplete="off">
            </div>
            <div id="editPotSimpAnggotaList" style="max-height: 210px; overflow-y: auto;">
              <?php foreach ($semuaAnggotaPot as $ag):
                $sKey = strtolower($ag['no_anggota'] . ' ' . $ag['nama']);
              ?>
                <div class="edit-pot-simp-anggota-opt" data-id="<?= $ag['id'] ?>" data-nama="<?= htmlspecialchars($ag['nama']) ?>" data-no="<?= htmlspecialchars($ag['no_anggota']) ?>" data-text="<?= htmlspecialchars($sKey) ?>" style="padding: 9px 12px; cursor: pointer; border-bottom: 1px solid #f1f5f9;">
                  <div style="font-weight: 700; color: var(--secondary); font-size: 0.88rem;"><?= htmlspecialchars($ag['nama']) ?></div>
                  <div style="font-size: 0.75rem; color: var(--text-muted);">No. Anggota: <strong style="color: var(--primary);"><?= htmlspecialchars($ag['no_anggota']) ?></strong></div>
                </div>
              <?php endforeach; ?>
              <div id="editPotSimpAnggotaEmpty" class="is-empty-notice" style="display: none; padding: 14px; text-align: center; color: var(--text-muted); font-size: 0.82rem;">Tidak ada anggota yang cocok.</div>
            </div>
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
      <input type="hidden" name="simpanan_pendidikan_id" id="edit_pot_pend_rek_id" required>
      <div class="modal-body">
        <div class="form-group" style="position: relative;">
          <label class="form-label">Pilih / Ubah Rekening Simpanan Pendidikan *</label>
          <div id="editPotPendRekTrigger" class="form-control" style="cursor: pointer; display: flex; justify-content: space-between; align-items: center; background: #fff;">
            <span id="editPotPendRekTriggerText" style="font-weight: 600; color: var(--secondary);">-- Pilih Rekening --</span>
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
          </div>
          <div id="editPotPendRekMenu" style="display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1px solid var(--border-color); border-radius: var(--radius-sm); box-shadow: 0 10px 25px -5px rgba(0,0,0,0.12); z-index: 1050; overflow: hidden;">
            <div style="padding: 8px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
              <input type="text" id="editPotPendRekSearch" class="form-control form-control-sm" placeholder="Ketik no. rekening atau nama anggota..." autocomplete="off">
            </div>
            <div id="editPotPendRekList" style="max-height: 210px; overflow-y: auto;">
              <?php foreach ($semuaSpPot as $sp):
                $sKey = strtolower($sp['no_rekening'] . ' ' . $sp['nama_anggota'] . ' ' . $sp['no_anggota']);
              ?>
                <div class="edit-pot-pend-rek-opt" data-id="<?= $sp['id'] ?>" data-rekening="<?= htmlspecialchars($sp['no_rekening']) ?>" data-nama="<?= htmlspecialchars($sp['nama_anggota']) ?>" data-text="<?= htmlspecialchars($sKey) ?>" style="padding: 9px 12px; cursor: pointer; border-bottom: 1px solid #f1f5f9;">
                  <div style="font-weight: 700; color: var(--secondary); font-size: 0.88rem;"><?= htmlspecialchars($sp['no_rekening']) ?> - <?= htmlspecialchars($sp['nama_anggota']) ?></div>
                  <div style="font-size: 0.75rem; color: var(--text-muted);">No. Angg: <?= htmlspecialchars($sp['no_anggota']) ?> &bull; Setoran: <?= rupiah($sp['setoran_bulanan']) ?>/bln</div>
                </div>
              <?php endforeach; ?>
              <div id="editPotPendRekEmpty" class="is-empty-notice" style="display: none; padding: 14px; text-align: center; color: var(--text-muted); font-size: 0.82rem;">Tidak ada rekening yang cocok.</div>
            </div>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group" style="max-width: 130px;">
            <label class="form-label">Setoran Ke- *</label>
            <input type="number" name="setoran_ke" id="edit_pot_pend_ke" class="form-control" min="1" max="120" required style="font-weight: 700;">
          </div>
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
      <input type="hidden" name="pinjaman_id" id="edit_pot_angs_pinj_id" required>
      <div class="modal-body">
        <div class="form-group" style="position: relative;">
          <label class="form-label">Pilih / Ubah Data Pinjaman & Anggota *</label>
          <div id="editPotAngsPinjTrigger" class="form-control" style="cursor: pointer; display: flex; justify-content: space-between; align-items: center; background: #fff;">
            <span id="editPotAngsPinjTriggerText" style="font-weight: 600; color: var(--secondary);">-- Pilih Pinjaman --</span>
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
          </div>
          <div id="editPotAngsPinjMenu" style="display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1px solid var(--border-color); border-radius: var(--radius-sm); box-shadow: 0 10px 25px -5px rgba(0,0,0,0.12); z-index: 1050; overflow: hidden;">
            <div style="padding: 8px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
              <input type="text" id="editPotAngsPinjSearch" class="form-control form-control-sm" placeholder="Ketik no. pinjaman atau nama anggota..." autocomplete="off">
            </div>
            <div id="editPotAngsPinjList" style="max-height: 210px; overflow-y: auto;">
              <?php foreach ($semuaPinjPot as $pj):
                $sKey = strtolower($pj['no_pinjaman'] . ' ' . $pj['nama_anggota'] . ' ' . $pj['no_anggota']);
              ?>
                <div class="edit-pot-angs-pinj-opt" data-id="<?= $pj['id'] ?>" data-no-pinjaman="<?= htmlspecialchars($pj['no_pinjaman']) ?>" data-nama="<?= htmlspecialchars($pj['nama_anggota']) ?>" data-text="<?= htmlspecialchars($sKey) ?>" style="padding: 9px 12px; cursor: pointer; border-bottom: 1px solid #f1f5f9;">
                  <div style="font-weight: 700; color: var(--secondary); font-size: 0.88rem;"><?= htmlspecialchars($pj['no_pinjaman']) ?> - <?= htmlspecialchars($pj['nama_anggota']) ?></div>
                  <div style="font-size: 0.75rem; color: var(--text-muted);">No. Angg: <?= htmlspecialchars($pj['no_anggota']) ?> &bull; Plafon: <?= rupiah($pj['jumlah_pinjaman']) ?></div>
                </div>
              <?php endforeach; ?>
              <div id="editPotAngsPinjEmpty" class="is-empty-notice" style="display: none; padding: 14px; text-align: center; color: var(--text-muted); font-size: 0.82rem;">Tidak ada pinjaman yang cocok.</div>
            </div>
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

  // 4. Dropdown Edit Potongan Simpanan (Ubah Anggota)
  setupSearchableDropdown({
    triggerId: 'editPotSimpAnggotaTrigger',
    menuId: 'editPotSimpAnggotaMenu',
    searchId: 'editPotSimpAnggotaSearch',
    listId: 'editPotSimpAnggotaList',
    emptyId: 'editPotSimpAnggotaEmpty',
    itemSelector: '.edit-pot-simp-anggota-opt',
    onPick: function(opt, id) {
      if (id) {
        document.getElementById('edit_pot_simp_anggota_id').value = id;
        document.getElementById('editPotSimpAnggotaTriggerText').innerHTML = '<strong>' + opt.getAttribute('data-no') + '</strong> - ' + opt.getAttribute('data-nama');
      }
    }
  });

  // 5. Dropdown Edit Potongan Simpanan Pendidikan (Ubah Rekening)
  setupSearchableDropdown({
    triggerId: 'editPotPendRekTrigger',
    menuId: 'editPotPendRekMenu',
    searchId: 'editPotPendRekSearch',
    listId: 'editPotPendRekList',
    emptyId: 'editPotPendRekEmpty',
    itemSelector: '.edit-pot-pend-rek-opt',
    onPick: function(opt, id) {
      if (id) {
        document.getElementById('edit_pot_pend_rek_id').value = id;
        document.getElementById('editPotPendRekTriggerText').innerHTML = '<strong>' + opt.getAttribute('data-rekening') + '</strong> - ' + opt.getAttribute('data-nama');
      }
    }
  });

  // 6. Dropdown Edit Potongan Angsuran (Ubah Pinjaman / Anggota)
  setupSearchableDropdown({
    triggerId: 'editPotAngsPinjTrigger',
    menuId: 'editPotAngsPinjMenu',
    searchId: 'editPotAngsPinjSearch',
    listId: 'editPotAngsPinjList',
    emptyId: 'editPotAngsPinjEmpty',
    itemSelector: '.edit-pot-angs-pinj-opt',
    onPick: function(opt, id) {
      if (id) {
        document.getElementById('edit_pot_angs_pinj_id').value = id;
        document.getElementById('editPotAngsPinjTriggerText').innerHTML = '<strong>' + opt.getAttribute('data-no-pinjaman') + '</strong> - ' + opt.getAttribute('data-nama');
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
    document.getElementById('edit_pot_simp_anggota_id').value = d.anggota_id;
    document.getElementById('editPotSimpAnggotaTriggerText').innerHTML = '<strong>' + d.no_anggota + '</strong> - ' + d.nama_anggota;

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
    document.getElementById('edit_pot_pend_rek_id').value = d.simpanan_pendidikan_id;
    document.getElementById('editPotPendRekTriggerText').innerHTML = '<strong>' + d.jenis + '</strong> - ' + d.nama_anggota;
    document.getElementById('edit_pot_pend_ke').value = d.setoran_ke || 1;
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
    document.getElementById('edit_pot_angs_pinj_id').value = d.pinjaman_id;
    document.getElementById('editPotAngsPinjTriggerText').innerHTML = '<strong>' + d.jenis + '</strong> - ' + d.nama_anggota;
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

// =========================================================================
// EXCEL-STYLE SORT & AUTOFILTER UNTUK TABEL RIWAYAT POTONGAN
// (Kolom: No., Tanggal, Jenis, Nama)
// =========================================================================
(function() {
  const table = document.getElementById('tablePotongan');
  const popover = document.getElementById('excelFilterPopover');
  if (!table || !popover) return;

  const tbody = table.querySelector('tbody');
  const allRows = Array.from(tbody.querySelectorAll('tr.potongan-data-row'));
  const totalRowsCount = allRows.length;
  const emptyRow = document.getElementById('potonganFilterEmptyRow');
  const quickSearchInput = document.getElementById('potonganQuickSearch');
  const btnResetTable = document.getElementById('btnResetExcelTable');
  const elVisibleCount = document.getElementById('potonganVisibleCount');
  const elTotalSuffix = document.getElementById('potonganTotalCountSuffix');
  const freezeContainer = document.getElementById('potonganFreezeContainer');

  const btnSortAsc = document.getElementById('btnExcelSortAsc');
  const btnSortDesc = document.getElementById('btnExcelSortDesc');
  const badgeSortAsc = document.getElementById('badgeExcelSortAsc');
  const badgeSortDesc = document.getElementById('badgeExcelSortDesc');
  const lblSortAsc = document.getElementById('lblExcelSortAsc');
  const lblSortDesc = document.getElementById('lblExcelSortDesc');
  const btnClearCol = document.getElementById('btnExcelClearCol');
  const lblClearCol = document.getElementById('lblExcelClearCol');
  const searchInput = document.getElementById('excelFilterSearchInput');
  const chkSelectAll = document.getElementById('excelChkSelectAll');
  const lblSelectAll = document.getElementById('excelChkSelectAllLabel');
  const checkboxList = document.getElementById('excelFilterCheckboxList');
  const noMatchNotice = document.getElementById('excelFilterNoMatch');
  const btnApply = document.getElementById('btnExcelApply');
  const btnCancel = document.getElementById('btnExcelCancel');

  const colMeta = {
    no: {
      label: 'No.',
      type: 'number',
      ascBadge: '1↓9',
      descBadge: '9↓1',
      ascLabel: 'Urutkan Terkecil ke Terbesar',
      descLabel: 'Urutkan Terbesar ke Terkecil'
    },
    tanggal: {
      label: 'Tanggal',
      type: 'date',
      ascBadge: 'A↓Z',
      descBadge: 'Z↓A',
      ascLabel: 'Urutkan Terlama ke Terbaru',
      descLabel: 'Urutkan Terbaru ke Terlama'
    },
    jenis: {
      label: 'Jenis',
      type: 'text',
      ascBadge: 'A↓Z',
      descBadge: 'Z↓A',
      ascLabel: 'Urutkan A ke Z',
      descLabel: 'Urutkan Z ke A'
    },
    nama: {
      label: 'Nama',
      type: 'text',
      ascBadge: 'A↓Z',
      descBadge: 'Z↓A',
      ascLabel: 'Urutkan A ke Z',
      descLabel: 'Urutkan Z ke A'
    }
  };

  // State aktif: activeFilters[col] = Set of allowed string values (null = tidak difilter)
  const state = {
    activeFilters: { no: null, tanggal: null, jenis: null, nama: null },
    sortCol: null,
    sortDir: 'asc',
    quickSearch: ''
  };

  // State sementara saat popover terbuka
  let openCol = null;
  let openTh = null;
  let candidateItems = []; // [{ val, sortVal, count }]
  let tempChecked = new Set();
  let initialCheckedSnapshot = new Set();
  let hadSearchTyping = false;

  const ICON_CARET = '<svg class="excel-th-icon" width="11" height="11" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg>';
  const ICON_SORT_ASC = '<svg class="excel-th-icon" width="12" height="12" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M8 13V3m0 0L4.5 6.5M8 3l3.5 3.5"/></svg>';
  const ICON_SORT_DESC = '<svg class="excel-th-icon" width="12" height="12" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path stroke-linecap="round" stroke-linejoin="round" d="M8 3v10m0 0l-3.5-3.5M8 13l3.5-3.5"/></svg>';
  const ICON_FUNNEL = '<svg class="excel-th-icon" width="12" height="12" viewBox="0 0 16 16" fill="currentColor"><path d="M1.5 2.5A.5.5 0 012 2h12a.5.5 0 01.39.812L9.5 8.925V13.5a.5.5 0 01-.724.447l-2-1A.5.5 0 016.5 12.5V8.925L1.61 2.812A.5.5 0 011.5 2.5z"/></svg>';

  function getRowVal(row, col) {
    return row.getAttribute('data-' + col) || '';
  }

  function rowPassesFilters(row, ignoreCol) {
    if (state.quickSearch !== '') {
      const txt = (row._cachedSearchText || (row._cachedSearchText = row.textContent.toLowerCase()));
      if (!txt.includes(state.quickSearch)) return false;
    }
    for (const col of ['no', 'tanggal', 'jenis', 'nama']) {
      if (col === ignoreCol) continue;
      const allowed = state.activeFilters[col];
      if (allowed !== null && !allowed.has(getRowVal(row, col))) {
        return false;
      }
    }
    return true;
  }

  function compareRows(a, b, col, dir) {
    const mult = (dir === 'desc') ? -1 : 1;
    const noA = parseInt(a.getAttribute('data-no'), 10) || 0;
    const noB = parseInt(b.getAttribute('data-no'), 10) || 0;

    if (!col || col === 'no') {
      return (noA - noB) * mult;
    }
    if (col === 'tanggal') {
      const dA = a.getAttribute('data-tanggal-ymd') || '';
      const dB = b.getAttribute('data-tanggal-ymd') || '';
      if (dA !== dB) return dA.localeCompare(dB) * mult;
      return (noA - noB) * mult;
    }
    const vA = getRowVal(a, col);
    const vB = getRowVal(b, col);
    const cmp = vA.localeCompare(vB, 'id', { numeric: true, sensitivity: 'base' });
    if (cmp !== 0) return cmp * mult;
    return noA - noB;
  }

  function updateHeaderIndicators() {
    let anyActive = (state.sortCol !== null) || (state.quickSearch !== '');
    table.querySelectorAll('th.th-excel-filter').forEach(th => {
      const col = th.getAttribute('data-excel-col');
      const isFiltered = state.activeFilters[col] !== null;
      const isSorted = state.sortCol === col;
      if (isFiltered) anyActive = true;

      th.classList.toggle('is-filtered', isFiltered);
      th.classList.toggle('is-sorted', isSorted);

      const btn = th.querySelector('.excel-th-btn');
      if (btn) {
        if (isFiltered) {
          btn.innerHTML = ICON_FUNNEL;
        } else if (isSorted) {
          btn.innerHTML = (state.sortDir === 'desc') ? ICON_SORT_DESC : ICON_SORT_ASC;
        } else {
          btn.innerHTML = ICON_CARET;
        }
      }
    });

    if (btnResetTable) {
      btnResetTable.style.display = anyActive ? 'inline-flex' : 'none';
    }
  }

  function applyTableState(shouldReorderDom) {
    if (totalRowsCount === 0) return;

    if (shouldReorderDom) {
      const sortCol = state.sortCol || 'no';
      const sortDir = state.sortCol ? state.sortDir : 'asc';
      allRows.sort((a, b) => compareRows(a, b, sortCol, sortDir));
      const frag = document.createDocumentFragment();
      allRows.forEach(r => frag.appendChild(r));
      if (emptyRow) frag.appendChild(emptyRow);
      tbody.appendChild(frag);
    }

    let visibleCount = 0;
    allRows.forEach(row => {
      const pass = rowPassesFilters(row, null);
      row.style.display = pass ? '' : 'none';
      if (pass) visibleCount++;
    });

    if (emptyRow) {
      emptyRow.style.display = (visibleCount === 0) ? '' : 'none';
    }
    if (elVisibleCount) {
      elVisibleCount.textContent = visibleCount;
    }
    if (elTotalSuffix) {
      elTotalSuffix.textContent = (visibleCount !== totalRowsCount) ? (' dari ' + totalRowsCount) : '';
    }

    updateHeaderIndicators();
  }

  function positionPopover(th) {
    const rect = th.getBoundingClientRect();
    const popWidth = 275;
    let left = rect.left;
    if (left + popWidth > window.innerWidth - 12) {
      left = Math.max(12, window.innerWidth - popWidth - 12);
    }
    let top = rect.bottom + 4;
    const popHeight = popover.offsetHeight || 370;
    if (top + popHeight > window.innerHeight - 12 && rect.top > popHeight + 12) {
      top = rect.top - popHeight - 4;
    }
    popover.style.left = left + 'px';
    popover.style.top = top + 'px';
  }

  function closePopover() {
    popover.classList.remove('open');
    openCol = null;
    openTh = null;
  }

  function updateSelectAllAndOkState() {
    const keyword = searchInput.value.trim().toLowerCase();
    const visibleItems = keyword === ''
      ? candidateItems
      : candidateItems.filter(it => it.val.toLowerCase().includes(keyword));

    let checkedVisible = 0;
    visibleItems.forEach(it => {
      if (tempChecked.has(it.val)) checkedVisible++;
    });

    lblSelectAll.textContent = keyword === '' ? '(Pilih Semua)' : '(Pilih Semua Hasil Pencarian)';
    if (visibleItems.length === 0) {
      chkSelectAll.checked = false;
      chkSelectAll.indeterminate = false;
    } else if (checkedVisible === visibleItems.length) {
      chkSelectAll.checked = true;
      chkSelectAll.indeterminate = false;
    } else if (checkedVisible === 0) {
      chkSelectAll.checked = false;
      chkSelectAll.indeterminate = false;
    } else {
      chkSelectAll.checked = false;
      chkSelectAll.indeterminate = true;
    }

    btnApply.disabled = (tempChecked.size === 0);
  }

  function renderCheckboxList() {
    const keyword = searchInput.value.trim().toLowerCase();
    const visibleItems = keyword === ''
      ? candidateItems
      : candidateItems.filter(it => it.val.toLowerCase().includes(keyword));

    checkboxList.innerHTML = '';
    if (visibleItems.length === 0) {
      noMatchNotice.style.display = 'block';
    } else {
      noMatchNotice.style.display = 'none';
      const frag = document.createDocumentFragment();
      visibleItems.forEach(it => {
        const lbl = document.createElement('label');
        lbl.className = 'excel-chk-row';

        const chk = document.createElement('input');
        chk.type = 'checkbox';
        chk.checked = tempChecked.has(it.val);
        chk.addEventListener('change', function() {
          if (this.checked) {
            tempChecked.add(it.val);
          } else {
            tempChecked.delete(it.val);
          }
          updateSelectAllAndOkState();
        });

        const spanTxt = document.createElement('span');
        spanTxt.className = 'excel-chk-label';
        spanTxt.textContent = it.val === '' ? '(Kosong)' : it.val;
        spanTxt.title = spanTxt.textContent;

        const spanCnt = document.createElement('span');
        spanCnt.className = 'excel-chk-count';
        spanCnt.textContent = '(' + it.count + ')';

        lbl.appendChild(chk);
        lbl.appendChild(spanTxt);
        lbl.appendChild(spanCnt);
        frag.appendChild(lbl);
      });
      checkboxList.appendChild(frag);
    }

    updateSelectAllAndOkState();
  }

  function openPopoverForHeader(th) {
    if (totalRowsCount === 0) return;
    const col = th.getAttribute('data-excel-col');
    if (openCol === col && popover.classList.contains('open')) {
      closePopover();
      return;
    }

    openCol = col;
    openTh = th;
    const meta = colMeta[col];

    // Update label & status sort
    badgeSortAsc.textContent = meta.ascBadge;
    badgeSortDesc.textContent = meta.descBadge;
    lblSortAsc.textContent = meta.ascLabel;
    lblSortDesc.textContent = meta.descLabel;
    btnSortAsc.classList.toggle('active', state.sortCol === col && state.sortDir === 'asc');
    btnSortDesc.classList.toggle('active', state.sortCol === col && state.sortDir === 'desc');

    // Update tombol hapus filter kolom
    const currentFilter = state.activeFilters[col];
    lblClearCol.textContent = 'Hapus Filter dari "' + meta.label + '"';
    btnClearCol.disabled = (currentFilter === null);

    // Kumpulkan nilai unik berdasarkan baris yang lolos filter kolom LAIN (persis seperti AutoFilter Excel)
    const mapCounts = new Map();
    const mapSortVal = new Map();
    allRows.forEach(row => {
      if (!rowPassesFilters(row, col)) return;
      const v = getRowVal(row, col);
      mapCounts.set(v, (mapCounts.get(v) || 0) + 1);
      if (!mapSortVal.has(v)) {
        if (col === 'no') {
          mapSortVal.set(v, parseInt(v, 10) || 0);
        } else if (col === 'tanggal') {
          mapSortVal.set(v, row.getAttribute('data-tanggal-ymd') || v);
        } else {
          mapSortVal.set(v, v);
        }
      }
    });

    // Pastikan nilai yang sedang tercentang sebelumnya tetap muncul walaupun count=0
    if (currentFilter !== null) {
      currentFilter.forEach(v => {
        if (!mapCounts.has(v)) {
          mapCounts.set(v, 0);
          mapSortVal.set(v, col === 'no' ? (parseInt(v, 10) || 0) : v);
        }
      });
    }

    candidateItems = Array.from(mapCounts.entries()).map(([val, count]) => ({
      val,
      count,
      sortVal: mapSortVal.get(val)
    }));

    candidateItems.sort((a, b) => {
      if (col === 'no') return a.sortVal - b.sortVal;
      if (col === 'tanggal') return String(a.sortVal).localeCompare(String(b.sortVal));
      return a.val.localeCompare(b.val, 'id', { numeric: true, sensitivity: 'base' });
    });

    if (currentFilter === null) {
      tempChecked = new Set(candidateItems.map(it => it.val));
    } else {
      tempChecked = new Set();
      candidateItems.forEach(it => {
        if (currentFilter.has(it.val)) tempChecked.add(it.val);
      });
    }
    initialCheckedSnapshot = new Set(tempChecked);
    hadSearchTyping = false;

    searchInput.value = '';
    searchInput.placeholder = 'Cari ' + meta.label + '...';
    renderCheckboxList();

    popover.classList.add('open');
    positionPopover(th);
    setTimeout(() => searchInput.focus(), 30);
  }

  // Event klik header kolom Excel
  table.querySelectorAll('th.th-excel-filter').forEach(th => {
    th.addEventListener('click', function(e) {
      e.stopPropagation();
      openPopoverForHeader(this);
    });
  });

  // Sort Ascending / Descending
  btnSortAsc.addEventListener('click', function() {
    if (!openCol) return;
    state.sortCol = openCol;
    state.sortDir = 'asc';
    applyTableState(true);
    closePopover();
  });

  btnSortDesc.addEventListener('click', function() {
    if (!openCol) return;
    state.sortCol = openCol;
    state.sortDir = 'desc';
    applyTableState(true);
    closePopover();
  });

  // Hapus Filter pada kolom ini
  btnClearCol.addEventListener('click', function() {
    if (!openCol) return;
    state.activeFilters[openCol] = null;
    applyTableState(false);
    closePopover();
  });

  // Pencarian cepat di dalam Popover Filter (gaya Excel: mengetik langsung mencentang hasil yang cocok)
  searchInput.addEventListener('input', function() {
    const kw = this.value.trim().toLowerCase();
    if (kw !== '') {
      hadSearchTyping = true;
      tempChecked = new Set(
        candidateItems.filter(it => it.val.toLowerCase().includes(kw)).map(it => it.val)
      );
    } else if (hadSearchTyping) {
      tempChecked = new Set(initialCheckedSnapshot);
      hadSearchTyping = false;
    }
    renderCheckboxList();
  });

  searchInput.addEventListener('keydown', function(e) {
    if (e.key === 'Enter') {
      e.preventDefault();
      if (!btnApply.disabled) btnApply.click();
    } else if (e.key === 'Escape') {
      e.preventDefault();
      closePopover();
    }
  });

  // Master checkbox (Pilih Semua / Pilih Semua Hasil Pencarian)
  chkSelectAll.addEventListener('change', function() {
    const kw = searchInput.value.trim().toLowerCase();
    const targetItems = kw === ''
      ? candidateItems
      : candidateItems.filter(it => it.val.toLowerCase().includes(kw));

    if (this.checked) {
      targetItems.forEach(it => tempChecked.add(it.val));
    } else {
      targetItems.forEach(it => tempChecked.delete(it.val));
    }
    renderCheckboxList();
  });

  // Tombol OK (Terapkan Filter)
  btnApply.addEventListener('click', function() {
    if (!openCol || tempChecked.size === 0) return;
    if (tempChecked.size === candidateItems.length && searchInput.value.trim() === '') {
      state.activeFilters[openCol] = null;
    } else {
      state.activeFilters[openCol] = new Set(tempChecked);
    }
    applyTableState(false);
    closePopover();
  });

  // Tombol Batal
  btnCancel.addEventListener('click', function() {
    closePopover();
  });

  // Klik di luar popover untuk menutup
  document.addEventListener('click', function(e) {
    if (!popover.classList.contains('open')) return;
    if (!popover.contains(e.target) && (!openTh || !openTh.contains(e.target))) {
      closePopover();
    }
  });

  // Reposisi / tutup saat scroll tabel atau resize layar
  if (freezeContainer) {
    freezeContainer.addEventListener('scroll', function() {
      if (popover.classList.contains('open') && openTh) {
        positionPopover(openTh);
      }
    });
  }
  window.addEventListener('resize', function() {
    if (popover.classList.contains('open') && openTh) {
      positionPopover(openTh);
    }
  });

  // Integrasi dengan kotak pencarian cepat di header tabel
  if (quickSearchInput) {
    quickSearchInput.addEventListener('input', function() {
      state.quickSearch = this.value.trim().toLowerCase();
      applyTableState(false);
    });
  }

  // Fungsi global untuk reset seluruh sort & filter tabel sekaligus
  window.resetAllPotonganExcelFilters = function() {
    state.activeFilters = { no: null, tanggal: null, jenis: null, nama: null };
    state.sortCol = null;
    state.sortDir = 'asc';
    state.quickSearch = '';
    if (quickSearchInput) quickSearchInput.value = '';
    closePopover();
    applyTableState(true);
  };
})();
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
