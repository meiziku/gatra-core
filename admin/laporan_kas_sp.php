<?php
require_once '../config/database.php';
require_once '../config/helper.php';

require_admin();

$canEditSp = can_edit('transaksi_sp');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_can_edit('transaksi_sp', 'laporan_kas_sp.php');
}

$pageTitle = 'Laporan Kas SP';
$pageSubtitle = 'Buku kas konsolidasi arus kas masuk dan kas keluar dari seluruh transaksi keuangan SP';
$activePage = 'laporan_kas_sp';

$currentUser = current_user();
$driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);
$isSqlite = ($driver === 'sqlite');

// Ambil Tahun Buku Default dari Pengaturan Koperasi
$rawKoperasi = get_setting('data_koperasi');
$koperasiData = $rawKoperasi ? json_decode($rawKoperasi, true) : [];
$tahunBukuDefault = !empty($koperasiData['tahun_buku']) ? (int)$koperasiData['tahun_buku'] : (int)date('Y');
$bulanShortMap = [1=>'Jan',2=>'Feb',3=>'Mar',4=>'Apr',5=>'Mei',6=>'Jun',7=>'Jul',8=>'Ags',9=>'Sep',10=>'Okt',11=>'Nov',12=>'Des'];

// Persistensi Filter Bulan & Tahun di Cookie (1 tahun) + PHP Session (tahan ganti halaman, selesai input, & logout)
if (isset($_GET['reset_filter'])) {
    clear_period_filter('kas_sp');
    redirect('laporan_kas_sp.php');
}
if (isset($_GET['filter_bulan']) || isset($_GET['filter_tahun'])) {
    $rawBlnIn = $_GET['filter_bulan'] ?? '';
    save_period_filter('kas_sp', [
        'bulan' => is_array($rawBlnIn) ? implode(',', $rawBlnIn) : (string)$rawBlnIn,
        'tahun' => $_GET['filter_tahun'] ?? (string)$tahunBukuDefault
    ]);
} else {
    $savedSpFlt = get_saved_period_filter('kas_sp');
    if (!empty($savedSpFlt)) {
        $_GET['filter_bulan'] = $savedSpFlt['bulan'] ?? '';
        $_GET['filter_tahun'] = $savedSpFlt['tahun'] ?? (string)$tahunBukuDefault;
    }
}

// Filter Parameters: Bulan (Multi-select) & Tahun (Default langsung terisi)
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

$filterTahunRaw = $_GET['filter_tahun'] ?? (string)$tahunBukuDefault;
$filterTahun = ($filterTahunRaw !== 'semua' && is_numeric($filterTahunRaw))
    ? (int)$filterTahunRaw
    : 'semua';

if ($filterTahun !== 'semua') {
    if (!empty($filterBulanArr)) {
        $minB = min($filterBulanArr);
        $maxB = max($filterBulanArr);
        $tglMulai = sprintf('%04d-%02d-01', $filterTahun, $minB);
        $tglSelesai = date('Y-m-t', strtotime(sprintf('%04d-%02d-01', $filterTahun, $maxB)));
    } else {
        $tglMulai = sprintf('%04d-01-01', $filterTahun);
        $tglSelesai = sprintf('%04d-12-31', $filterTahun);
    }
} else {
    $tglMulai = '2000-01-01';
    $tglSelesai = '2099-12-31';
}

$filterLabelParts = [];
$filterLabelParts[] = empty($filterBulanArr)
    ? 'Semua Bulan'
    : implode(', ', array_map(fn($m) => $bulanShortMap[$m], $filterBulanArr));
$filterLabelParts[] = ($filterTahun === 'semua') ? 'Semua Tahun' : (string)$filterTahun;
$activeFilterLabel = implode(' • ', $filterLabelParts);
$isFilterActive = (!empty($filterBulanArr) || $filterTahun !== $tahunBukuDefault);

$returnQuery = http_build_query([
    'filter_bulan' => implode(',', $filterBulanArr),
    'filter_tahun' => ($filterTahun === 'semua' ? 'semua' : $filterTahun)
]);
$returnUrl = 'laporan_kas_sp.php' . ($returnQuery ? '?' . $returnQuery : '');

function format_kas_sp_nominal_in_text($text) {
    $str = (string)$text;
    // Format angka pada label Pokok:, Bunga:, Jasa: dengan pemisah ribuan titik tanpa desimal (termasuk negatif)
    return preg_replace_callback('/\b(Pokok|Bunga|Jasa)\s*:\s*(-?[0-9]+(?:[.,][0-9]+)?)/i', function($m) {
        $rawNum = str_replace(',', '.', $m[2]);
        $val = (float)$rawNum;
        return $m[1] . ': ' . number_format($val, 0, ',', '.');
    }, $str);
}

function clean_kas_sp_ket_after_badge($ketRaw, $badgeText) {
    $ketClean = format_kas_sp_nominal_in_text(trim((string)$ketRaw));
    if ($badgeText !== '') {
        $pattern = '/^(?:' . preg_quote($badgeText, '/') . '\s*(?:[-–—:]\s*)?)+/i';
        $ketClean = trim(preg_replace($pattern, '', $ketClean));
    }
    // Hilangkan kata "Langsung" dari keterangan (baik di awal, akhir setelah '-', maupun berdiri sendiri)
    $ketClean = preg_replace('/^(?:Langsung\s*(?:[-–—:]\s*)?)+/i', '', $ketClean);
    $ketClean = preg_replace('/(?:\s*[-–—:]\s*Langsung)+$/i', '', $ketClean);
    $ketClean = preg_replace('/^\s*Langsung\s*$/i', '', $ketClean);
    return trim($ketClean);
}

// Helper parse_nominal() tersedia di config/helper.php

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
        $nominal = parse_nominal($_POST['nominal'] ?? '0');
        $tanggal = parse_dmy_to_ymd($_POST['tanggal'] ?? '');
        reject_if_period_locked($tanggal, $redirectTarget);
        $keterangan = trim($_POST['keterangan'] ?? '');

        if ($anggota_id > 0 && $nominal > 0) {
            $urutanInput = get_next_urutan_input($db);
            $stmt = $db->prepare("INSERT INTO simpanan (anggota_id, jenis_simpanan, tipe_transaksi, nominal, tanggal, keterangan, petugas, urutan_input) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([$anggota_id, $jenis_simpanan, $tipe_transaksi, $nominal, $tanggal, $keterangan, $petugas, $urutanInput]);
            set_flash('success', 'Transaksi simpanan sebesar <strong>' . rupiah($nominal) . '</strong> berhasil disimpan!');
        } else {
            set_flash('error', 'Silakan pilih anggota dan masukkan nominal simpanan yang valid.');
        }
        redirect($redirectTarget);
    }

    // 2. Input Setoran / Pengembalian Simpanan Pendidikan
    if ($action === 'bayar_setoran_sp') {
        $spId = (int)($_POST['simpanan_pendidikan_id'] ?? 0);
        $nominal = parse_nominal($_POST['nominal'] ?? '0');
        $tglBayar = parse_dmy_to_ymd($_POST['tanggal_bayar'] ?? '');
        reject_if_period_locked($tglBayar, $redirectTarget);
        $keterangan = trim($_POST['keterangan'] ?? 'Langsung');
        $catatan = trim($_POST['catatan'] ?? '');

        if ($spId > 0 && $nominal != 0) {
            $stmtSp = $db->prepare("SELECT * FROM simpanan_pendidikan WHERE id = ?");
            $stmtSp->execute([$spId]);
            $sp = $stmtSp->fetch(PDO::FETCH_ASSOC);

            if ($sp) {
                $urutanInput = get_next_urutan_input($db);
                if ($nominal < 0) {
                    $stSumSp = $db->prepare("SELECT COALESCE(SUM(CASE WHEN nominal > 0 THEN nominal ELSE 0 END), 0) AS pos_v, COALESCE(SUM(CASE WHEN nominal < 0 THEN ABS(nominal) ELSE 0 END), 0) AS neg_v FROM simpanan_pendidikan_setoran WHERE simpanan_pendidikan_id = ?");
                    $stSumSp->execute([$spId]);
                    $sumSpRow = $stSumSp->fetch(PDO::FETCH_ASSOC);
                    $terkumpulSp = (float)($sumSpRow['pos_v'] ?? 0);
                    $keluarTotal = (float)($sumSpRow['neg_v'] ?? 0) + abs($nominal);
                    $adaJasaLebih = ($keluarTotal > $terkumpulSp + 0.5);
                    $statusBaru = $adaJasaLebih ? 'selesai' : 'batal';

                    $catatanFinal = $catatan !== '' ? $catatan : 'Pengembalian Simpanan Pendidikan';
                    $stmtIns = $db->prepare("INSERT INTO simpanan_pendidikan_setoran (simpanan_pendidikan_id, setoran_ke, nominal, tanggal_bayar, keterangan, petugas, catatan, urutan_input) VALUES (?, 0, ?, ?, ?, ?, ?, ?)");
                    $stmtIns->execute([$spId, $nominal, $tglBayar, $keterangan, $petugas, $catatanFinal, $urutanInput]);
                    $db->prepare("UPDATE simpanan_pendidikan SET status = ? WHERE id = ?")->execute([$statusBaru, $spId]);
                    if ($adaJasaLebih) {
                        $porsiJasa = $keluarTotal - $terkumpulSp;
                        set_flash('success', "Pengembalian Simpanan Pendidikan sebesar <strong>" . rupiah(abs($nominal)) . "</strong> untuk rekening {$sp['no_rekening']} berhasil dicatat (Pokok B.1.3: " . rupiah($terkumpulSp) . ", Jasa B.1.4: " . rupiah($porsiJasa) . " • Status: Selesai).");
                    } else {
                        set_flash('success', "Pengembalian Simpanan Pendidikan sebesar <strong>" . rupiah(abs($nominal)) . "</strong> untuk rekening {$sp['no_rekening']} berhasil dicatat (Pokok B.1.3 tanpa jasa • Status: Batal).");
                    }
                } else {
                    $stmtCek = $db->prepare("SELECT COUNT(*) FROM simpanan_pendidikan_setoran WHERE simpanan_pendidikan_id = ? AND nominal > 0");
                    $stmtCek->execute([$spId]);
                    $setoranKe = (int)$stmtCek->fetchColumn() + 1;

                    $stmtIns = $db->prepare("INSERT INTO simpanan_pendidikan_setoran (simpanan_pendidikan_id, setoran_ke, nominal, tanggal_bayar, keterangan, petugas, catatan, urutan_input) VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                    $stmtIns->execute([$spId, $setoranKe, $nominal, $tglBayar, $keterangan, $petugas, $catatan, $urutanInput]);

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
        reject_if_period_locked($tglMulaiSp, $redirectTarget);
        $keterangan = trim($_POST['keterangan'] ?? '');

        $setoranBulanan = get_setoran_simpanan_pendidikan($targetDana, $tenorBulan);
        if ($anggotaId > 0 && $targetDana > 0 && $tenorBulan > 0 && $setoranBulanan > 0) {
            $tglJatuhTempo = date('Y-m-d', strtotime("+{$tenorBulan} month", strtotime($tglMulaiSp)));
            $yySp = date('y', strtotime($tglMulaiSp));
            $prefix = "PEND-{$yySp}-";
            $maxSp = 0;
            $stmtSpSeq = $db->prepare("SELECT no_rekening FROM simpanan_pendidikan WHERE no_rekening LIKE ?");
            $stmtSpSeq->execute([$prefix . '%']);
            foreach ($stmtSpSeq->fetchAll(PDO::FETCH_COLUMN) as $nr) {
                if (preg_match('/^PEND-\d{2}-(\d+)$/', $nr, $msp)) {
                    $nVal = (int)$msp[1];
                    if ($nVal > $maxSp) $maxSp = $nVal;
                }
            }
            $nextNum = $maxSp + 1;
            $stmtExists = $db->prepare("SELECT 1 FROM simpanan_pendidikan WHERE no_rekening = ?");
            while (true) {
                $noRekening = $prefix . str_pad($nextNum, 2, '0', STR_PAD_LEFT);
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
        $jumlah_pinjaman = parse_nominal($_POST['jumlah_pinjaman'] ?? '0');
        $lama_bulan = (int)($_POST['lama_bulan'] ?? 0);
        $rawBunga = str_replace(',', '.', $_POST['bunga_persen'] ?? '0.8');
        $bunga_persen = (float)$rawBunga;
        if ($bunga_persen <= 0) $bunga_persen = 0.8;
        $asuransi = parse_nominal($_POST['asuransi'] ?? '0');
        $tanggal_pengajuan = parse_dmy_to_ymd($_POST['tanggal_pengajuan'] ?? '');
        reject_if_period_locked($tanggal_pengajuan, $redirectTarget);
        $keterangan = trim($_POST['keterangan'] ?? '');

        if ($anggota_id > 0 && $jumlah_pinjaman > 0 && $lama_bulan > 0) {
            $angsuran_pokok = $jumlah_pinjaman / $lama_bulan;
            $angsuran_bunga = $jumlah_pinjaman * ($bunga_persen / 100);
            $total_angsuran_bulanan = $angsuran_pokok + $angsuran_bunga;
            $total_harus_dibayar = $total_angsuran_bulanan * $lama_bulan;

            $yyPinj = date('y', strtotime($tanggal_pengajuan));
            $prefixPinj = "PINJ-{$yyPinj}-";
            $maxPinj = 0;
            $stmtSeqP = $db->prepare("SELECT no_pinjaman FROM pinjaman WHERE no_pinjaman LIKE ?");
            $stmtSeqP->execute([$prefixPinj . '%']);
            foreach ($stmtSeqP->fetchAll(PDO::FETCH_COLUMN) as $np) {
                if (preg_match('/^PINJ-\d{2}-(\d+)$/', $np, $mp)) {
                    $nVal = (int)$mp[1];
                    if ($nVal > $maxPinj) $maxPinj = $nVal;
                }
            }
            $nextPinj = $maxPinj + 1;
            $stmtPinjExists = $db->prepare("SELECT 1 FROM pinjaman WHERE no_pinjaman = ?");
            while (true) {
                $no_pinjaman = $prefixPinj . str_pad($nextPinj, 3, '0', STR_PAD_LEFT);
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
        $angsuran_pokok = parse_nominal($_POST['angsuran_pokok'] ?? '0');
        $angsuran_bunga = parse_nominal($_POST['angsuran_bunga'] ?? '0');
        $jumlah_bayar = parse_nominal($_POST['jumlah_bayar'] ?? '0');
        if ($jumlah_bayar <= 0) $jumlah_bayar = $angsuran_pokok + $angsuran_bunga;
        $tanggal_bayar = parse_dmy_to_ymd($_POST['tanggal_bayar'] ?? '');
        reject_if_period_locked($tanggal_bayar, $redirectTarget);
        $keterangan = trim($_POST['keterangan'] ?? '');

        if ($pinjaman_id > 0 && $jumlah_bayar > 0) {
            $urutanInput = get_next_urutan_input($db);
            $stmt = $db->prepare("INSERT INTO angsuran (pinjaman_id, angsuran_ke, jumlah_bayar, angsuran_pokok, angsuran_bunga, denda, tanggal_bayar, petugas, keterangan, urutan_input) VALUES (?, ?, ?, ?, ?, 0, ?, ?, ?, ?)");
            $stmt->execute([$pinjaman_id, $angsuran_ke, $jumlah_bayar, $angsuran_pokok, $angsuran_bunga, $tanggal_bayar, $petugas, $keterangan, $urutanInput]);

            $stmtCheck = $db->prepare("SELECT p.jumlah_pinjaman, COALESCE(SUM(a.angsuran_pokok), 0) AS pokok_dibayar FROM pinjaman p LEFT JOIN angsuran a ON p.id = a.pinjaman_id WHERE p.id = ? GROUP BY p.id");
            $stmtCheck->execute([$pinjaman_id]);
            $checkData = $stmtCheck->fetch();

            if ($checkData && (float)$checkData['pokok_dibayar'] >= (float)$checkData['jumlah_pinjaman'] - 0.5) {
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
    // 7. Hapus Transaksi langsung dari Laporan Kas SP
    if ($action === 'hapus_transaksi_sp') {
        $modulHapus = $_POST['modul'] ?? '';
        $refId = (int)($_POST['ref_id'] ?? 0);
        if ($refId > 0) {
            if ($modulHapus === 'simpanan') {
                $stT = $db->prepare("SELECT tanggal FROM simpanan WHERE id = ?");
                $stT->execute([$refId]);
                reject_if_period_locked($stT->fetchColumn(), $redirectTarget);
                $db->prepare("DELETE FROM simpanan WHERE id = ?")->execute([$refId]);
                set_flash('success', 'Transaksi simpanan berhasil dihapus.');
            } elseif ($modulHapus === 'simpanan_pendidikan') {
                $stT = $db->prepare("SELECT tanggal_bayar FROM simpanan_pendidikan_setoran WHERE id = ?");
                $stT->execute([$refId]);
                reject_if_period_locked($stT->fetchColumn(), $redirectTarget);
                $db->prepare("DELETE FROM simpanan_pendidikan_setoran WHERE id = ?")->execute([$refId]);
                set_flash('success', 'Setoran simpanan pendidikan berhasil dihapus.');
            } elseif ($modulHapus === 'angsuran') {
                $stmtGet = $db->prepare("SELECT pinjaman_id, tanggal_bayar FROM angsuran WHERE id = ?");
                $stmtGet->execute([$refId]);
                $angR = $stmtGet->fetch(PDO::FETCH_ASSOC);
                if ($angR) reject_if_period_locked($angR['tanggal_bayar'], $redirectTarget);
                $pId = (int)($angR['pinjaman_id'] ?? 0);
                $db->prepare("DELETE FROM angsuran WHERE id = ?")->execute([$refId]);
                if ($pId > 0) {
                    $plaf = (float)$db->query("SELECT jumlah_pinjaman FROM pinjaman WHERE id = $pId")->fetchColumn();
                    $paid = (float)$db->query("SELECT COALESCE(SUM(angsuran_pokok),0) FROM angsuran WHERE pinjaman_id = $pId")->fetchColumn();
                    $db->prepare("UPDATE pinjaman SET status = ? WHERE id = ?")->execute([($paid >= $plaf - 0.5 ? 'lunas' : 'berjalan'), $pId]);
                }
                set_flash('success', 'Pembayaran angsuran berhasil dihapus.');
            } elseif ($modulHapus === 'pinjaman') {
                $stT = $db->prepare("SELECT COALESCE(tanggal_pencairan, tanggal_pengajuan) FROM pinjaman WHERE id = ?");
                $stT->execute([$refId]);
                reject_if_period_locked($stT->fetchColumn(), $redirectTarget);
                $db->prepare("DELETE FROM pinjaman WHERE id = ?")->execute([$refId]);
                set_flash('success', 'Data pinjaman berhasil dihapus.');
            } elseif ($modulHapus === 'mutasi') {
                $stT = $db->prepare("SELECT no_bukti, tanggal FROM buku_kas WHERE id = ?");
                $stT->execute([$refId]);
                $bkR = $stT->fetch(PDO::FETCH_ASSOC);
                if ($bkR) reject_if_period_locked($bkR['tanggal'], $redirectTarget);
                $nb = $bkR['no_bukti'] ?? '';
                if ($nb && (strpos($nb, 'MT-') === 0 || strpos($nb, 'MUT-') === 0)) {
                    $db->prepare("DELETE FROM buku_kas WHERE no_bukti = ?")->execute([$nb]);
                } else {
                    $db->prepare("DELETE FROM buku_kas WHERE id = ?")->execute([$refId]);
                }
                set_flash('success', 'Transaksi mutasi kas berhasil dihapus.');
            }
        }
        redirect($redirectTarget);
    }

    // 6. Mutasi Kas Antar Unit dari Kas SP
    if ($action === 'mutasi_kas') {
        $tanggalRaw = $_POST['tanggal'] ?? date('d/m/Y');
        $tanggal = parse_dmy_to_ymd($tanggalRaw);
        reject_if_period_locked($tanggal, $redirectTarget);
        $arahMutasi = ($_POST['arah_mutasi'] ?? 'keluar') === 'masuk' ? 'masuk' : 'keluar';
        $kasTerkait = trim($_POST['kas_terkait'] ?? '');
        $noBukti = trim($_POST['no_bukti'] ?? '');
        $keteranganUser = trim($_POST['keterangan'] ?? '');

        $validTerkait = [
            'kas_umum' => 'Kas Umum',
            'kas_bank' => 'Kas Bank',
            'kas_toko' => 'Kas Toko'
        ];

        if (!array_key_exists($kasTerkait, $validTerkait)) {
            set_flash('error', 'Pilih unit kas tujuan/sumber yang valid.');
            redirect($redirectTarget);
        }

        $nominal = parse_nominal($_POST['nominal'] ?? '0');
        if ($nominal <= 0) {
            set_flash('error', 'Nominal mutasi kas harus lebih besar dari Rp 0.');
            redirect($redirectTarget);
        }

        $namaTerkait = $validTerkait[$kasTerkait];
        $mmyy = date('my', strtotime($tanggal));

        if ($noBukti === '') {
            $stCntMut = $db->prepare("SELECT COUNT(DISTINCT no_bukti) FROM buku_kas WHERE no_bukti LIKE ?");
            $stCntMut->execute(["MT-{$mmyy}-%"]);
            $countMut = (int)$stCntMut->fetchColumn() + 1;
            $noBukti = "MT-{$mmyy}-" . str_pad($countMut, 2, '0', STR_PAD_LEFT);
        }

        try {
            $db->beginTransaction();

            if ($arahMutasi === 'keluar') {
                $ketSp = "Mutasi kas keluar ke {$namaTerkait}" . ($keteranganUser !== '' ? " - {$keteranganUser}" : "");
                $katSp = "[Mutasi] Pengeluaran Kas ke {$namaTerkait}";
                $stmt1 = $db->prepare("INSERT INTO buku_kas (tipe_kas, tanggal, no_bukti, keterangan, kategori, jenis_transaksi, kas_masuk, kas_keluar, petugas) VALUES ('kas_sp', ?, ?, ?, ?, 'keluar', 0, ?, ?)");
                $stmt1->execute([$tanggal, $noBukti, $ketSp, $katSp, $nominal, $petugas]);

                $ketLain = "Penerimaan mutasi kas dari Kas SP" . ($keteranganUser !== '' ? " - {$keteranganUser}" : "");
                $katLain = "[Mutasi] Penerimaan Kas dari Kas SP";
                $stmt2 = $db->prepare("INSERT INTO buku_kas (tipe_kas, tanggal, no_bukti, keterangan, kategori, jenis_transaksi, kas_masuk, kas_keluar, petugas) VALUES (?, ?, ?, ?, ?, 'masuk', ?, 0, ?)");
                $stmt2->execute([$kasTerkait, $tanggal, $noBukti, $ketLain, $katLain, $nominal, $petugas]);

                $msg = "Mutasi kas keluar ke <strong>{$namaTerkait}</strong> sebesar " . rupiah($nominal) . " berhasil disimpan dan otomatis dicatat sebagai kas masuk di {$namaTerkait}.";
            } else {
                $ketSp = "Penerimaan mutasi kas dari {$namaTerkait}" . ($keteranganUser !== '' ? " - {$keteranganUser}" : "");
                $katSp = "[Mutasi] Penerimaan Kas dari {$namaTerkait}";
                $stmt1 = $db->prepare("INSERT INTO buku_kas (tipe_kas, tanggal, no_bukti, keterangan, kategori, jenis_transaksi, kas_masuk, kas_keluar, petugas) VALUES ('kas_sp', ?, ?, ?, ?, 'masuk', ?, 0, ?)");
                $stmt1->execute([$tanggal, $noBukti, $ketSp, $katSp, $nominal, $petugas]);

                $ketLain = "Mutasi pengeluaran kas ke Kas SP" . ($keteranganUser !== '' ? " - {$keteranganUser}" : "");
                $katLain = "[Mutasi] Pengeluaran Kas ke Kas SP";
                $stmt2 = $db->prepare("INSERT INTO buku_kas (tipe_kas, tanggal, no_bukti, keterangan, kategori, jenis_transaksi, kas_masuk, kas_keluar, petugas) VALUES (?, ?, ?, ?, ?, 'keluar', 0, ?, ?)");
                $stmt2->execute([$kasTerkait, $tanggal, $noBukti, $ketLain, $katLain, $nominal, $petugas]);

                $msg = "Mutasi penerimaan kas dari <strong>{$namaTerkait}</strong> sebesar " . rupiah($nominal) . " berhasil disimpan dan otomatis dicatat sebagai kas keluar di {$namaTerkait}.";
            }

            $db->commit();
            set_flash('success', $msg);
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            set_flash('error', 'Gagal memproses mutasi kas: ' . $e->getMessage());
        }
        redirect($redirectTarget);
    }
}

$mmyyMut = date('my');
$stMutSp = $db->prepare("SELECT COUNT(DISTINCT no_bukti) FROM buku_kas WHERE no_bukti LIKE ?");
$stMutSp->execute(["MT-{$mmyyMut}-%"]);
$nextNumMutSp = (int)$stMutSp->fetchColumn() + 1;
$rekomNoBuktiMutSp = "MT-{$mmyyMut}-" . str_pad($nextNumMutSp, 2, '0', STR_PAD_LEFT);
$daftarAnggota = $db->query("SELECT id, no_anggota, nama, pekerjaan, tanggal_lahir FROM anggota WHERE status = 'aktif' AND deleted_at IS NULL ORDER BY nama ASC")->fetchAll(PDO::FETCH_ASSOC);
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
    $cJenisSimp = "s.jenis_simpanan";
    $cSpBln = "'Pendidikan ' || sps.setoran_ke || '/' || COALESCE(sp.tenor_bulan, 0)";
    $cSpKet = "sps.keterangan || CASE WHEN sps.catatan != '' AND sps.catatan IS NOT NULL THEN ' - ' || sps.catatan ELSE '' END";
    $cPinjKet = "'Pencairan Pinjaman Tenor ' || p.lama_bulan || ' Bln' || CASE WHEN p.keterangan != '' AND p.keterangan IS NOT NULL THEN ' - ' || p.keterangan ELSE '' END";
    $cAngsJenis = "'Angsuran ' || ag.angsuran_ke || '/' || COALESCE(p.lama_bulan, 0)";
    $cAngsKet = "ag.keterangan || ' (Pokok: ' || ROUND(ag.angsuran_pokok) || ', Bunga: ' || ROUND(ag.angsuran_bunga) || ')'";
} else {
    $cSimp = "CONCAT('SIMP-', s.id)";
    $cJenisSimp = "s.jenis_simpanan";
    $cSpBln = "CONCAT('Pendidikan ', sps.setoran_ke, '/', COALESCE(sp.tenor_bulan, 0))";
    $cSpKet = "CONCAT(sps.keterangan, IF(sps.catatan != '' AND sps.catatan IS NOT NULL, CONCAT(' - ', sps.catatan), ''))";
    $cPinjKet = "CONCAT('Pencairan Pinjaman Tenor ', p.lama_bulan, ' Bln', IF(p.keterangan != '' AND p.keterangan IS NOT NULL, CONCAT(' - ', p.keterangan), ''))";
    $cAngsJenis = "CONCAT('Angsuran ', ag.angsuran_ke, '/', COALESCE(p.lama_bulan, 0))";
    $cAngsKet = "CONCAT(ag.keterangan, ' (Pokok: ', ROUND(ag.angsuran_pokok), ', Bunga: ', ROUND(ag.angsuran_bunga), ')')";
}

// Master Unified SP Query (subquery reusable untuk agregasi saldo awal & filter periode di SQL)
$masterUnionSql = "
    -- 1. Transaksi Simpanan Anggota (Pokok, Wajib, Manasuka)
    SELECT 
        s.id as ref_id,
        s.tanggal as tanggal,
        s.created_at as created_at,
        $cSimp as no_transaksi,
        CASE 
            WHEN s.jenis_simpanan = 'pokok' THEN 'Pokok'
            WHEN s.jenis_simpanan = 'wajib' THEN 'Wajib'
            WHEN s.jenis_simpanan IN ('sukarela', 'manasuka') THEN 'Manasuka'
            ELSE $cJenisSimp
        END as jenis_transaksi,
        'simpanan' as modul,
        s.jenis_simpanan as sub_jenis,
        s.anggota_id as anggota_id,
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
        sps.id as ref_id,
        sps.tanggal_bayar as tanggal,
        sps.created_at as created_at,
        COALESCE(sp.no_rekening, 'SP-PEND') as no_transaksi,
        CASE WHEN sps.nominal < 0 THEN 'Pendidikan' ELSE $cSpBln END as jenis_transaksi,
        'simpanan_pendidikan' as modul,
        'pendidikan' as sub_jenis,
        COALESCE(sp.anggota_id, 0) as anggota_id,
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
        p.id as ref_id,
        COALESCE(p.tanggal_pencairan, p.tanggal_pengajuan) as tanggal,
        p.created_at as created_at,
        p.no_pinjaman as no_transaksi,
        'Pinjaman' as jenis_transaksi,
        'pinjaman' as modul,
        'pencairan' as sub_jenis,
        p.anggota_id as anggota_id,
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
        p.id as ref_id,
        COALESCE(p.tanggal_pencairan, p.tanggal_pengajuan) as tanggal,
        p.created_at as created_at,
        p.no_pinjaman as no_transaksi,
        'Asuransi' as jenis_transaksi,
        'pinjaman' as modul,
        'asuransi' as sub_jenis,
        p.anggota_id as anggota_id,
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
        ag.id as ref_id,
        ag.tanggal_bayar as tanggal,
        ag.created_at as created_at,
        COALESCE(p.no_pinjaman, 'PINJ') as no_transaksi,
        $cAngsJenis as jenis_transaksi,
        'angsuran' as modul,
        'angsuran' as sub_jenis,
        COALESCE(p.anggota_id, 0) as anggota_id,
        COALESCE(a.nama, 'Anggota Non-Aktif / Terhapus') as nama_anggota,
        COALESCE(a.no_anggota, '-') as no_anggota,
        ag.keterangan as metode_raw,
        $cAngsKet as metode_ket,
        ag.petugas as petugas,
        CASE WHEN ag.jumlah_bayar >= 0 THEN ag.jumlah_bayar ELSE 0 END as kas_masuk,
        CASE WHEN ag.jumlah_bayar < 0 THEN ABS(ag.jumlah_bayar) ELSE 0 END as kas_keluar
    FROM angsuran ag
    LEFT JOIN pinjaman p ON ag.pinjaman_id = p.id
    LEFT JOIN anggota a ON p.anggota_id = a.id

    UNION ALL

    -- 6. Transaksi Mutasi Antar Kas Masuk/Keluar SP
    SELECT 
        bk.id as ref_id,
        bk.tanggal as tanggal,
        bk.created_at as created_at,
        bk.no_bukti as no_transaksi,
        'Mutasi' as jenis_transaksi,
        'mutasi' as modul,
        'mutasi' as sub_jenis,
        0 as anggota_id,
        'Kas Koperasi' as nama_anggota,
        'KAS-SP' as no_anggota,
        'Mutasi' as metode_raw,
        bk.keterangan as metode_ket,
        bk.petugas as petugas,
        bk.kas_masuk as kas_masuk,
        bk.kas_keluar as kas_keluar
    FROM buku_kas bk
    WHERE bk.tipe_kas = 'kas_sp'
";

// 1. Hitung Saldo Awal Periode & Saldo Total Sepanjang Waktu langsung di SQL (0 hydrasi baris di luar periode!)
$stSaldoSp = $db->prepare("
    SELECT
        COALESCE(SUM(CASE WHEN tanggal < ? THEN kas_masuk - kas_keluar ELSE 0 END), 0) AS saldo_awal,
        COALESCE(SUM(kas_masuk), 0) AS all_masuk,
        COALESCE(SUM(kas_keluar), 0) AS all_keluar
    FROM ($masterUnionSql) m_sum
");
$stSaldoSp->execute([$tglMulai]);
$saldoSumRow = $stSaldoSp->fetch(PDO::FETCH_ASSOC);
$saldoAwalPeriode = (float)($saldoSumRow['saldo_awal'] ?? 0);
$allTimeMasuk = (float)($saldoSumRow['all_masuk'] ?? 0);
$allTimeKeluar = (float)($saldoSumRow['all_keluar'] ?? 0);

// 2. Kumpulkan daftar tahun tersedia secara cepat di SQL
$availableYears = [$tahunBukuDefault => true, (int)date('Y') => true];
$yrRowsSp = $db->query("
    SELECT DISTINCT SUBSTR(CAST(tanggal AS CHAR(10)), 1, 4) FROM simpanan
    UNION SELECT DISTINCT SUBSTR(CAST(tanggal_bayar AS CHAR(10)), 1, 4) FROM simpanan_pendidikan_setoran
    UNION SELECT DISTINCT SUBSTR(CAST(COALESCE(tanggal_pencairan, tanggal_pengajuan) AS CHAR(10)), 1, 4) FROM pinjaman
    UNION SELECT DISTINCT SUBSTR(CAST(tanggal_bayar AS CHAR(10)), 1, 4) FROM angsuran
    UNION SELECT DISTINCT SUBSTR(CAST(tanggal AS CHAR(10)), 1, 4) FROM buku_kas WHERE tipe_kas = 'kas_sp'
")->fetchAll(PDO::FETCH_COLUMN);
foreach ($yrRowsSp as $yrStr) {
    $y = (int)$yrStr;
    if ($y >= 2000 && $y <= 2100) $availableYears[$y] = true;
}
krsort($availableYears);

// 3. Ambil HANYA baris transaksi dalam rentang periode aktif (hemat CPU & memori!)
$stRowsSp = $db->prepare("SELECT * FROM ($masterUnionSql) m_per WHERE tanggal BETWEEN ? AND ? ORDER BY tanggal ASC, created_at ASC");
$stRowsSp->execute([$tglMulai, $tglSelesai]);
$allRowsRaw = $stRowsSp->fetchAll(PDO::FETCH_ASSOC);

// Konsolidasi Transaksi Potongan (Gaji / TPP) berdasarkan Keterangan yang Sama
// (Rincian per anggota tidak lagi di-dump 710 KB ke HTML — dimuat on-demand via ajax_detail.php!)
$processedRows = [];
$groupPotongan = [];

foreach ($allRowsRaw as $r) {
    $tgl = $r['tanggal'];
    $modul = $r['modul'];
    $masuk = (float)$r['kas_masuk'];
    $rawKet = trim($r['metode_raw'] ?? '');
    $ketLower = strtolower($rawKet);

    $isEligibleModul = in_array($modul, ['simpanan', 'simpanan_pendidikan', 'angsuran']);
    $isPotongan = $isEligibleModul && $masuk > 0 && (strpos($ketLower, 'gaji') !== false || strpos($ketLower, 'tpp') !== false);

    if ($isPotongan) {
        $sumberDana = (strpos($ketLower, 'tpp') !== false) ? 'tpp' : 'gaji';
        $bulanTahun = '';
        if (preg_match('/(januari|februari|maret|april|mei|juni|juli|agustus|september|oktober|november|desember)\s*(\d{4})?/i', $rawKet, $mBt)) {
            $bulanTahun = strtolower($mBt[1]) . ' ' . ($mBt[2] ?? date('Y', strtotime($tgl)));
        }
        $btKey = ($bulanTahun !== '' ? $bulanTahun : $ketLower);
        $groupKey = $tgl . '|' . $sumberDana . '|' . $btKey;
        if (!isset($groupPotongan[$groupKey])) {
            $groupPotongan[$groupKey] = [
                'tanggal'    => $tgl,
                'sumber'     => $sumberDana,
                'bt'         => $btKey,
                'created_at' => $r['created_at'] ?? ($tgl . ' 00:00:00'),
                'ket_asli'   => $rawKet,
                'kas_masuk'  => 0,
                'count'      => 0,
                'breakdown'  => [
                    'simpanan' => 0,
                    'simpanan_pendidikan' => 0,
                    'angsuran' => 0
                ]
            ];
        } else {
            if (strlen($rawKet) > strlen($groupPotongan[$groupKey]['ket_asli'])) {
                $groupPotongan[$groupKey]['ket_asli'] = $rawKet;
            }
            if (strcmp($tgl, $groupPotongan[$groupKey]['tanggal']) < 0) {
                $groupPotongan[$groupKey]['tanggal'] = $tgl;
                $groupPotongan[$groupKey]['created_at'] = $r['created_at'] ?? ($tgl . ' 00:00:00');
            }
        }

        $groupPotongan[$groupKey]['kas_masuk'] += $masuk;
        $groupPotongan[$groupKey]['count']++;
        $groupPotongan[$groupKey]['breakdown'][$modul] += $masuk;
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

// Tambahkan setiap kelompok potongan sebagai satu baris ringkasan di Laporan Kas SP: PT-{YY}-{NN}
$potSeqByYear = [];
foreach ($groupPotongan as $grp) {
    $tglAwal = $grp['tanggal'];
    $yyPot = date('y', strtotime($tglAwal));
    $potSeqByYear[$yyPot] = ($potSeqByYear[$yyPot] ?? 0) + 1;
    $noBuktiPot = "PT-{$yyPot}-" . str_pad($potSeqByYear[$yyPot], 2, '0', STR_PAD_LEFT);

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
        'pot_tgl'         => $tglAwal,
        'pot_sumber'      => $grp['sumber'],
        'pot_bt'          => $grp['bt'],
        'breakdown'       => $grp['breakdown']
    ];
}

// Urutkan kembali seluruh baris berdasarkan tanggal ASC, created_at ASC
usort($processedRows, function($a, $b) {
    $cmp = strcmp($a['tanggal'], $b['tanggal']);
    if ($cmp !== 0) return $cmp;
    return strcmp($a['created_at'] ?? '', $b['created_at'] ?? '');
});

$allRows = $processedRows;

// Filter bulan non-kontigu (jika multi-bulan terpilih) & hitung running saldo
$filteredData = [];
$totalMasukPeriode = 0;
$totalKeluarPeriode = 0;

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

    $rowYear = (int)date('Y', strtotime($tgl));
    $rowMonth = (int)date('n', strtotime($tgl));

    if ($filterTahun !== 'semua' && $rowYear !== $filterTahun) {
        continue;
    }
    if (!empty($filterBulanArr) && !in_array($rowMonth, $filterBulanArr, true)) {
        continue;
    }

    if (!empty($r['anggota_id'])) {
        $resAgSpRow = resolve_anggota_by_date($r['anggota_id'], $tgl, $r['nama_anggota'] ?? '', $r['no_anggota'] ?? '');
        $r['nama_anggota'] = $resAgSpRow['nama'];
        $r['no_anggota'] = $resAgSpRow['no_anggota'];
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

$saldoAkhirPeriode = $saldoAwalPeriode + $totalMasukPeriode - $totalKeluarPeriode;
$saldoKasSpSaatIni = $allTimeMasuk - $allTimeKeluar;

// Handle Export Excel (.xlsx)
if (isset($_GET['export']) && in_array($_GET['export'], ['xlsx', 'csv'], true)) {
    require_once __DIR__ . '/../config/xlsx_helper.php';
    $metaLines = [
        'LAPORAN BUKU KAS TRANSAKSI KEUANGAN SP - KOPERASI SIMPAN PINJAM GATRA TEKNIKA',
        'Periode: ' . tgl_dmy($tglMulai) . ' s/d ' . tgl_dmy($tglSelesai) . '  |  Tanggal Unduh: ' . tgl_indo(date('Y-m-d'), true)
    ];
    $headers = ['No', 'Tanggal', 'No. Bukti', 'Transaksi', 'Anggota', 'Keterangan', 'Masuk', 'Keluar', 'Saldo'];
    $rows = [];
    if ($saldoAwalPeriode != 0) {
        $rows[] = [
            '_type' => 'subtotal',
            'cells' => ['', tgl_dmy($tglMulai), 'SALDO-AWAL', '', '', 'Saldo Kas SP sebelum periode ' . tgl_dmy($tglMulai), '', '', (float)$saldoAwalPeriode]
        ];
    }
    $no = 1;
    foreach ($filteredData as $item) {
        $km = (float)$item['kas_masuk'];
        $kk = (float)$item['kas_keluar'];
        $rows[] = [
            $no++,
            tgl_dmy($item['tanggal']),
            $item['no_transaksi'],
            $item['jenis_transaksi'],
            $item['nama_anggota'],
            format_kas_sp_nominal_in_text($item['metode_ket']),
            $km > 0 ? $km : '',
            $kk > 0 ? $kk : '',
            (float)$item['saldo_kumulatif']
        ];
    }
    $rows[] = [
        '_type' => 'total',
        'cells' => ['', '', '', 'TOTAL PERIODE', '', '', (float)$totalMasukPeriode, (float)$totalKeluarPeriode, (float)$saldoAkhirPeriode]
    ];
    xlsx_send_download(
        'Laporan_Kas_SP_' . date('Ymd_His') . '.xlsx',
        $metaLines,
        $headers,
        $rows,
        ['sheetName' => 'Laporan Kas SP', 'orientation' => 'landscape', 'centerCols' => [0, 1, 2]]
    );
}

$singleScrollPage = true;
include 'header.php';
?>

<!-- Print-Only Header Resmi Koperasi -->
<?php $kopInfo = get_koperasi_info(); ?>
<div class="print-header">
  <h2 style="font-size: 1.4rem; font-weight: 800; margin-bottom: 2px;"><?= strtoupper(htmlspecialchars($kopInfo['nama'])) ?></h2>
  <p style="font-size: 0.88rem; margin-bottom: 4px;"><?= htmlspecialchars($kopInfo['alamat']) ?><?= !empty($kopInfo['telp']) ? ' &bull; Telp: ' . htmlspecialchars($kopInfo['telp']) : '' ?></p>
  <div style="border-bottom: 2px solid #0f172a; margin: 12px 0;"></div>
  <p style="font-size: 1.05rem; font-weight: 800; text-transform: uppercase; margin: 4px 0;">BUKU LAPORAN KAS TRANSAKSI KEUANGAN SP</p>
  <p style="font-size: 0.85rem; color: #334155;">
    Periode Pembukuan: <strong><?= htmlspecialchars($activeFilterLabel) ?></strong> &bull; Dicetak: <?= tgl_indo(date('Y-m-d'), true) ?>
  </p>
</div>

<!-- Main Table: Buku Kas Transaksi Keuangan SP -->
<div class="card">
  <div class="pot-header-bar no-print">
    <div class="pot-header-left">
      <div>
        <h3 style="margin: 0; font-size: 1.02rem;">Buku Kas Transaksi Keuangan SP</h3>
        <p style="margin: 2px 0 0 0; font-size: 0.78rem; color: var(--text-muted);">
          Menampilkan <strong id="kasSpVisibleCount"><?= count($filteredData) ?></strong><span id="kasSpTotalCountSuffix"></span> transaksi (<?= htmlspecialchars($activeFilterLabel) ?>)
        </p>
      </div>
      <div class="pot-header-actions">
        <input type="text" id="kasSpQuickSearch" class="form-control" style="width: 180px; height: 32px; padding: 4px 10px; font-size: 0.8rem;" placeholder="Cari nama, no bukti, ket...">
        <?php if ($canEditSp): ?>
        <button type="button" class="btn btn-secondary" onclick="bukaModalMutasiKasSp()" style="border: 1px solid #0284c7; background: #f0f9ff; color: #0284c7; font-weight: 700;">
          <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4"/></svg>
          Mutasi
        </button>
        <button type="button" class="btn btn-primary" onclick="openModal('modalKasSimpanan')">
          <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
          Simpanan
        </button>
        <button type="button" class="btn btn-secondary" style="border: 1px solid #bfdbfe; background: #eff6ff; color: #1e40af;" onclick="openModal('modalKasSetoranPendidikan')">
          <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
          Pendidikan
        </button>
        <button type="button" class="btn btn-secondary" style="border: 1px solid #99f6e4; background: #f0fdfa; color: #0f766e;" onclick="openModal('modalKasDaftarPendidikan'); updateKasSpDaftarKalkulasi();">
          <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
          Pend. Baru
        </button>
        <button type="button" class="btn btn-secondary" style="border: 1px solid #fde68a; background: #fffbeb; color: #92400e;" onclick="openModal('modalKasPinjamanBaru'); updateKasLoanEstimasi();">
          <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
          Pinjaman
        </button>
        <button type="button" class="btn btn-secondary" style="border: 1px solid #ddd6fe; background: #f5f3ff; color: #5b21b6;" onclick="openModal('modalKasBayarAngsuran')">
          <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
          Angsuran
        </button>
        <?php endif; ?>
        <a href="laporan_kas_sp.php?filter_bulan=<?= urlencode(implode(',', $filterBulanArr)) ?>&filter_tahun=<?= urlencode($filterTahun === 'semua' ? 'semua' : (string)$filterTahun) ?>&export=xlsx"
           class="btn btn-secondary" style="border: 1px solid #cbd5e1; background: #ffffff;" title="Unduh Excel (.xlsx)">
          <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
          Excel
        </a>
        <button type="button" class="btn btn-secondary" onclick="window.print()" style="border: 1px solid #cbd5e1; background: #ffffff;" title="Cetak / Simpan PDF">
          <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
          Cetak
        </button>
      </div>
    </div>

    <form method="GET" action="laporan_kas_sp.php" id="formKasSpFilter" style="margin: 0; flex-shrink: 0;">
      <input type="hidden" name="filter_bulan" id="hidKasSpFilterBulan" value="<?= htmlspecialchars(implode(',', $filterBulanArr)) ?>">
      <div class="pot-filter-grid">
        <div>
          <div class="pot-filter-group-title">Bulan</div>
          <div class="pot-pill-grid-6">
            <?php for ($m = 1; $m <= 12; $m++):
              $isBlnOn = in_array($m, $filterBulanArr, true);
            ?>
              <button type="button" class="pot-pill-btn <?= $isBlnOn ? 'active' : '' ?>" onclick="toggleKasSpBulan(<?= $m ?>, this)">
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
              <?php foreach (array_keys($availableYears) as $yr): ?>
                <option value="<?= $yr ?>" <?= ($filterTahun === (int)$yr) ? 'selected' : '' ?>><?= $yr ?></option>
              <?php endforeach; ?>
            </select>
            <button type="submit" class="pot-pill-btn" style="color: #ffffff; border-color: #059669; background: #059669; font-weight: 700;">Oke</button>
          </div>
        </div>
      </div>
    </form>
  </div>

  <script>
  // Filter periode kini dipersistensikan di PHP Session (tanpa double-reload!)
  window.toggleKasSpBulan = function(blnNum, btnEl) {
    const hid = document.getElementById('hidKasSpFilterBulan');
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

  <div class="table-freeze-container" id="kasSpFreezeContainer">
    <table class="table table-kas-fit table-cv" id="tableKasSp">
      <thead>
        <tr>
          <th class="th-excel-filter" data-excel-col="tanggal" data-excel-label="Tanggal" style="width: 1%; white-space: nowrap;">
            <div class="th-excel-wrap">
              <span>Tanggal</span>
              <button type="button" class="excel-th-btn no-print" title="Sort & Filter Tanggal" aria-label="Sort & Filter Tanggal">
                <svg class="excel-th-icon" width="11" height="11" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg>
              </button>
            </div>
          </th>
          <th style="width: 1%; white-space: nowrap;">No. Bukti</th>
          <th class="th-excel-filter" data-excel-col="sumber" data-excel-label="Transaksi" style="width: 14%;">
            <div class="th-excel-wrap">
              <span>Transaksi</span>
              <button type="button" class="excel-th-btn no-print" title="Sort & Filter Transaksi" aria-label="Sort & Filter Transaksi">
                <svg class="excel-th-icon" width="11" height="11" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg>
              </button>
            </div>
          </th>
          <th class="th-excel-filter" data-excel-col="nama" data-excel-label="Anggota" style="width: 18%;">
            <div class="th-excel-wrap">
              <span>Anggota</span>
              <button type="button" class="excel-th-btn no-print" title="Sort & Filter Anggota" aria-label="Sort & Filter Anggota">
                <svg class="excel-th-icon" width="11" height="11" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg>
              </button>
            </div>
          </th>
          <th style="width: 22%;">Keterangan</th>
          <th style="text-align: right; width: 1%; white-space: nowrap;">Masuk</th>
          <th style="text-align: right; width: 1%; white-space: nowrap;">Keluar</th>
          <th style="text-align: right; width: 1%; white-space: nowrap;">Saldo</th>
          <?php if ($canEditSp): ?>
          <th class="no-print" style="text-align: center; width: 62px; white-space: nowrap;">Aksi</th>
          <?php endif; ?>
        </tr>
      </thead>
      <tbody>
        <!-- Baris Saldo Awal Periode -->
        <tr class="exf-keep-row" style="background-color: #f8fafc; font-weight: 700; border-bottom: 2px solid #e2e8f0;">
          <td style="white-space: nowrap;"><?= tgl_dmy($tglMulai) ?></td>
          <td style="white-space: nowrap;"><span class="badge badge-neutral" style="font-size:0.75rem;">SALDO-AWAL</span></td>
          <td colspan="3" style="color: var(--secondary);">
            <em>Saldo Kas SP sebelum periode <?= tgl_dmy($tglMulai) ?></em>
          </td>
          <td class="table-amount"></td>
          <td class="table-amount"></td>
          <td class="table-amount text-blue" style="font-weight: 800; font-size: 0.95rem;">
            <?= nominal($saldoAwalPeriode) ?>
          </td>
          <?php if ($canEditSp): ?>
          <td class="no-print"></td>
          <?php endif; ?>
        </tr>

        <?php if (empty($filteredData)): ?>
          <tr>
            <td colspan="<?= $canEditSp ? 9 : 8 ?>" style="text-align: center; padding: 36px; color: var(--text-subtle);">
              Tidak ada catatan transaksi keuangan SP yang cocok dengan filter pada periode ini.
            </td>
          </tr>
        <?php else: ?>
          <tr id="kasSpFilterEmptyRow" style="display: none;">
            <td colspan="<?= $canEditSp ? 9 : 8 ?>" style="text-align: center; padding: 28px; color: var(--text-subtle);">
              Tidak ada transaksi yang cocok dengan filter / pencarian tabel.
            </td>
          </tr>
        <?php endif; ?>
      </tbody>

      <!-- Footer Akumulasi Periode -->
      <tfoot>
        <tr style="background: #f1f5f9; font-weight: 800; border-top: 2px solid #cbd5e1;">
          <td colspan="5" style="padding: 14px 18px; text-transform: uppercase;">
            TOTAL ARUS KAS PERIODE INI (<?= htmlspecialchars($activeFilterLabel) ?>)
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
          <?php if ($canEditSp): ?>
          <td class="no-print"></td>
          <?php endif; ?>
        </tr>
      </tfoot>
    </table>
  </div>

  <form method="POST" action="laporan_kas_sp.php" id="formHapusTxKasSp" style="display: none;">
    <?= csrf_field() ?>
    <input type="hidden" name="action" value="hapus_transaksi_sp">
    <input type="hidden" name="modul" id="hapus_tx_sp_modul">
    <input type="hidden" name="ref_id" id="hapus_tx_sp_ref_id">
  </form>
  <script>
  window.hapusTransaksiKasSp = function(modul, refId, label) {
    showAppConfirm('Apakah Anda yakin ingin menghapus transaksi: ' + label + '?', function() {
      document.getElementById('hapus_tx_sp_modul').value = modul;
      document.getElementById('hapus_tx_sp_ref_id').value = refId;
      document.getElementById('formHapusTxKasSp').submit();
    }, 'Hapus Transaksi Kas SP', 'Ya, Hapus');
  };
  </script>
  <div id="kasSpPaginationBar" class="table-pagination-bar no-print" style="display: none;"></div>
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
              <th style="text-align: right; width: 135px;">Nominal</th>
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
// Cache client-side untuk Rincian Potongan Kas SP (dimuat on-demand via AJAX, hemat ~710 KB JSON!)
const potonganDetailCache = {};

function openRincianPotonganKasSpBtn(btn) {
  const tgl = btn.getAttribute('data-tgl') || '';
  const sumber = btn.getAttribute('data-sumber') || 'gaji';
  const bt = btn.getAttribute('data-bt') || '';
  const bukti = btn.getAttribute('data-bukti') || '-';
  const ket = btn.getAttribute('data-ket') || '';
  const cacheKey = tgl + '|' + sumber + '|' + bt;

  if (potonganDetailCache[cacheKey]) {
    renderRincianPotonganModal(potonganDetailCache[cacheKey]);
    return;
  }

  document.getElementById('rincian_pot_nobukti').textContent = bukti;
  document.getElementById('rincian_pot_tgl').textContent = tgl;
  document.getElementById('rincian_pot_ket').textContent = ket;
  document.getElementById('rincian_pot_total').textContent = 'Memuat...';
  document.getElementById('rincian_pot_count').textContent = '...';
  document.getElementById('rincian_pot_tbody').innerHTML = '<tr><td colspan="6" style="text-align:center;padding:24px;color:var(--text-muted);">Memuat rincian transaksi potongan...</td></tr>';
  openModal('modalRincianPotonganKasSp');

  const qs = new URLSearchParams({ type: 'potongan_batch', tgl, sumber, bt, no_bukti: bukti, ket });
  fetch('ajax_detail.php?' + qs.toString())
    .then(r => r.json())
    .then(data => {
      if (!data || data.error) {
        document.getElementById('rincian_pot_tbody').innerHTML = '<tr><td colspan="6" style="text-align:center;padding:24px;color:var(--danger);">Gagal memuat rincian.</td></tr>';
        return;
      }
      potonganDetailCache[cacheKey] = data;
      renderRincianPotonganModal(data);
    })
    .catch(() => {
      document.getElementById('rincian_pot_tbody').innerHTML = '<tr><td colspan="6" style="text-align:center;padding:24px;color:var(--danger);">Gagal memuat rincian.</td></tr>';
    });
}

function renderRincianPotonganModal(data) {
  if (!data) return;

  document.getElementById('rincian_pot_nobukti').textContent = data.no_bukti;
  document.getElementById('rincian_pot_tgl').textContent = data.tanggal;
  document.getElementById('rincian_pot_ket').textContent = data.keterangan;
  document.getElementById('rincian_pot_total').textContent = data.total;
  document.getElementById('rincian_pot_count').textContent = (data.items ? data.items.length : 0) + ' Transaksi';

  const tbody = document.getElementById('rincian_pot_tbody');
  tbody.innerHTML = '';

  if (data.items && data.items.length > 0) {
    const frag = document.createDocumentFragment();
    data.items.forEach((it, idx) => {
      const tr = document.createElement('tr');
      const tdNo = document.createElement('td'); tdNo.style.textAlign = 'center'; tdNo.textContent = idx + 1;
      const tdTgl = document.createElement('td'); tdTgl.style.whiteSpace = 'nowrap'; tdTgl.textContent = it.tanggal;
      const tdJenis = document.createElement('td');
      const strongRef = document.createElement('strong'); strongRef.style.fontSize = '0.82rem'; strongRef.textContent = it.no_transaksi;
      const divJns = document.createElement('div'); divJns.style.fontSize = '0.74rem'; divJns.style.color = 'var(--text-muted)'; divJns.textContent = it.jenis_transaksi;
      tdJenis.appendChild(strongRef); tdJenis.appendChild(divJns);
      const tdAnggota = document.createElement('td');
      const strongNama = document.createElement('strong'); strongNama.textContent = it.nama_anggota;
      tdAnggota.appendChild(strongNama);
      const tdKet = document.createElement('td'); tdKet.style.fontSize = '0.8rem'; tdKet.style.color = 'var(--text-muted)'; tdKet.textContent = it.keterangan;
      const tdNom = document.createElement('td'); tdNom.className = 'table-amount text-green'; tdNom.style.fontWeight = '700'; tdNom.textContent = it.nominal;
      tr.appendChild(tdNo); tr.appendChild(tdTgl); tr.appendChild(tdJenis); tr.appendChild(tdAnggota); tr.appendChild(tdKet); tr.appendChild(tdNom);
      frag.appendChild(tr);
    });
    tbody.appendChild(frag);
  } else {
    tbody.innerHTML = '<tr><td colspan="6" style="text-align:center; padding:24px; color:var(--text-subtle);">Tidak ada rincian transaksi.</td></tr>';
  }

  openModal('modalRincianPotonganKasSp');
}

document.addEventListener('DOMContentLoaded', function() {
  const tbodyKasSp = document.querySelector('#tableKasSp tbody');
  if (tbodyKasSp) {
    tbodyKasSp.addEventListener('click', function(e) {
      const rincianBtn = e.target.closest('button.btn-rincian-pot');
      if (rincianBtn) {
        openRincianPotonganKasSpBtn(rincianBtn);
        return;
      }
      const delBtn = e.target.closest('button[data-del-id]');
      if (delBtn) {
        hapusTransaksiKasSp(delBtn.getAttribute('data-del-mod'), parseInt(delBtn.getAttribute('data-del-id'), 10), delBtn.getAttribute('data-del-lbl'));
      }
    });
  }
});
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
      <?= csrf_field() ?>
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
            <div id="kasSimpAnggotaList" style="max-height: 220px; overflow-y: auto;"></div>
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
              <span class="radio-pill-text">Simpanan Manasuka</span>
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
          <label class="form-label">Keterangan</label>
          <input type="text" name="keterangan" class="form-control" placeholder="Masukkan keterangan...">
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
      <?= csrf_field() ?>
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
            <div id="kasSpSetorList" style="max-height: 230px; overflow-y: auto;"></div>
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

        <div class="form-group">
          <label class="form-label">Keterangan</label>
          <input type="text" name="keterangan" class="form-control" placeholder="Masukkan keterangan...">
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
      <?= csrf_field() ?>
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
            <div id="kasSpDaftarList" style="max-height: 220px; overflow-y: auto;"></div>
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
            <label class="form-label">Keterangan</label>
            <input type="text" name="keterangan" class="form-control" placeholder="Masukkan keterangan...">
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
  <div class="modal-card modal-compact-kas" style="max-width: 600px;">
    <div class="modal-header" style="padding: 13px 20px;">
      <h3>Penerbitan Pinjaman Baru</h3>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalKasPinjamanBaru')">&times;</button>
    </div>
    <form method="POST" action="laporan_kas_sp.php" id="formKasPinjamanBaru">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="tambah_pinjaman">
      <input type="hidden" name="return_url" value="<?= htmlspecialchars($returnUrl) ?>">
      <div class="modal-body" style="padding: 14px 20px; max-height: 82vh;">
        <div class="form-group" style="position: relative; margin-bottom: 10px;">
          <label class="form-label" style="margin-bottom: 4px;">Pilih Anggota Peminjam *</label>
          <input type="hidden" name="anggota_id" id="hidden_kas_pinj_anggota_id" required>
          <div id="kasPinjAnggotaTrigger" class="form-control" style="cursor: pointer; display: flex; align-items: center; justify-content: space-between; min-height: 36px; padding: 6px 12px; background: #fff; user-select: none;">
            <span id="kasPinjAnggotaTriggerText" style="color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">-- Cari & Pilih Anggota Peminjam --</span>
            <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="color: var(--text-muted); flex-shrink: 0; margin-left: 8px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
          </div>
          <div id="kasPinjAnggotaMenu" style="display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1px solid var(--border-color); border-radius: var(--radius-sm); box-shadow: 0 10px 25px -5px rgba(0,0,0,0.12); z-index: 1050; overflow: hidden;">
            <div style="padding: 8px 10px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
              <div style="position: relative; display: flex; align-items: center;">
                <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="position: absolute; left: 10px; color: var(--text-muted); pointer-events: none;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                <input type="text" id="kasPinjAnggotaSearch" class="form-control form-control-sm" placeholder="Ketik nama atau nomor anggota..." style="padding-left: 32px; font-size: 0.84rem;" autocomplete="off">
              </div>
            </div>
            <div id="kasPinjAnggotaList" style="max-height: 200px; overflow-y: auto;"></div>
          </div>
        </div>

        <div class="modal-grid-2-fixed">
          <div class="form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 4px;">Jumlah / Plafon Pinjaman (Rp) *</label>
            <input type="text" id="kas_calc_jumlah" name="jumlah_pinjaman" class="form-control" value="Rp 5.000.000" oninput="formatRupiahInput(this); autoHitungAsuransiKas(false); updateKasLoanEstimasi();" required style="font-weight: 700; color: var(--secondary); padding: 7px 10px;">
          </div>
          <div class="form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 4px;">Asuransi Pinjaman (Rp)</label>
            <input type="text" id="kas_calc_asuransi" name="asuransi" class="form-control" value="Rp 0" oninput="kasAsuransiManual = true; formatRupiahInput(this); updateKasLoanEstimasi();" style="font-weight: 700; color: var(--secondary); padding: 7px 10px;">
            <small id="kas_asuransi_hint" style="display: block; font-size: 0.7rem; color: var(--text-muted); margin-top: 2px;">Otomatis sesuai usia &amp; tenor (dapat diubah manual)</small>
          </div>
        </div>

        <div class="modal-grid-2-fixed">
          <div class="form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 4px;">Jangka Waktu (Tenor) *</label>
            <div style="position: relative; display: flex; align-items: center;">
              <input type="number" id="kas_calc_tenor" name="lama_bulan" class="form-control" value="12" min="1" max="120" oninput="autoHitungAsuransiKas(false); updateKasLoanEstimasi();" onchange="autoHitungAsuransiKas(false); updateKasLoanEstimasi();" required style="padding: 7px 56px 7px 10px; font-weight: 700;">
              <span style="position: absolute; right: 10px; font-size: 0.8rem; font-weight: 600; color: var(--text-muted); pointer-events: none;">Bulan</span>
            </div>
          </div>
          <div class="form-group" style="margin-bottom: 10px;">
            <label class="form-label" style="margin-bottom: 4px;">Bunga Pinjaman (% / Bulan) *</label>
            <div style="display: flex; align-items: center; gap: 6px;">
              <input type="number" id="kas_calc_bunga" name="bunga_persen" class="form-control" value="0.8" step="0.1" readonly oninput="updateKasLoanEstimasi();" required style="font-weight: 700; padding: 7px 10px; background: #f1f5f9; color: #475569;">
              <button type="button" id="btnUnlockKasBunga" class="btn btn-secondary btn-sm" onclick="toggleUnlockBunga('kas_calc_bunga', this)" title="Buka kunci agar bisa mengubah bunga" style="padding: 7px 9px; white-space: nowrap; flex-shrink: 0; font-size: 0.74rem;">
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
          <h4 style="font-size:0.74rem; font-weight:700; color:var(--secondary); margin-bottom:6px; text-transform:uppercase;">Rincian Estimasi Cicilan Bulanan:</h4>
          <div style="display:grid; grid-template-columns: repeat(2, 1fr); gap: 5px 12px; font-size: 0.8rem;">
            <div>Pokok / Bulan: <strong id="kas_sim_pokok" class="text-blue">Rp 0</strong></div>
            <div>Bunga / Bulan: <strong id="kas_sim_bunga" class="text-blue">Rp 0</strong></div>
            <div>Biaya Asuransi: <strong id="kas_sim_asuransi" class="text-green">Rp 0</strong></div>
            <div>Tenor Pinjaman: <strong id="kas_sim_tenor" class="text-secondary">12 Bulan</strong></div>
            <div style="border-top: 1px solid var(--border-color); padding-top: 6px;">
              Cicilan / Bulan: <strong id="kas_sim_total_bulan" style="font-size:0.92rem; color:var(--primary);">Rp 0</strong>
            </div>
            <div style="border-top: 1px solid var(--border-color); padding-top: 6px; font-size: 0.78rem; color: var(--text-muted);">
              Total Kembali: <span id="kas_sim_total_kembali" style="font-weight:700; color:var(--secondary);">Rp 0</span>
            </div>
          </div>
        </div>
      </div>
      <div class="modal-footer" style="padding: 11px 20px;">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalKasPinjamanBaru')">Batal</button>
        <button type="submit" class="btn btn-primary">
          <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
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
  <div class="modal-card modal-compact-kas" style="max-width: 580px;">
    <div class="modal-header" style="padding: 13px 20px;">
      <div>
        <h3 style="margin: 0;">Form Pembayaran Angsuran</h3>
        <p style="margin: 2px 0 0 0; font-size: 0.78rem; color: var(--text-muted);">Input pembayaran angsuran pinjaman berjalan anggota</p>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalKasBayarAngsuran')">&times;</button>
    </div>
    <form method="POST" action="laporan_kas_sp.php" id="formKasBayarAngsuran">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="bayar_angsuran">
      <input type="hidden" name="return_url" value="<?= htmlspecialchars($returnUrl) ?>">
      <input type="hidden" name="pinjaman_id" id="hidden_kas_angs_pinj_id" required>
      <input type="hidden" name="angsuran_ke" id="hidden_kas_angs_ke" value="1">
      <div class="modal-body" style="padding: 14px 20px; max-height: 82vh;">
        <div class="form-group" style="position: relative; z-index: 100; margin-bottom: 10px;">
          <label class="form-label" style="margin-bottom: 4px;">Pilih Pinjaman Berjalan *</label>
          <div id="kasAngsPinjTrigger" class="form-control" style="cursor: pointer; display: flex; align-items: center; justify-content: space-between; min-height: 36px; padding: 6px 12px; background: #fff; user-select: none;">
            <span id="kasAngsPinjTriggerText" style="color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">-- Klik untuk Memilih Pinjaman --</span>
            <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="color: var(--text-muted); flex-shrink: 0; margin-left: 8px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
          </div>
          <div id="kasAngsPinjMenu" style="display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1.5px solid var(--border-color); border-radius: var(--radius-sm); box-shadow: 0 14px 35px -5px rgba(0,0,0,0.18); z-index: 2000; overflow: hidden;">
            <div style="padding: 8px 10px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
              <div style="position: relative; display: flex; align-items: center;">
                <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="position: absolute; left: 10px; color: var(--text-muted); pointer-events: none;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                <input type="text" id="kasAngsPinjSearch" class="form-control form-control-sm" placeholder="Ketik nama anggota atau no. pinjaman..." style="padding-left: 32px; font-size: 0.84rem;" autocomplete="off">
              </div>
            </div>
            <div id="kasAngsPinjList" style="max-height: 240px; overflow-y: auto;"></div>
          </div>
        </div>

        <div id="kasAngsPlaceholder" style="background-color: #f8fafc; padding: 14px; text-align: center; border-radius: var(--radius-sm); color: var(--text-muted); font-size: 0.84rem;">
          Pilih atau cari salah satu pinjaman berjalan di atas untuk memuat rincian tagihan dan memproses pembayaran angsuran.
        </div>

        <div id="kasAngsDetailFields" style="display: none;">
          <div style="background-color: var(--primary-light); border: 1px solid var(--primary-border); border-radius: var(--radius-sm); padding: 9px 12px; margin-bottom: 10px; font-size: 0.8rem;">
            <div style="display: flex; justify-content: space-between; flex-wrap: wrap; gap: 6px;">
              <span>Plafon: <strong id="detKasAngsPlafon">Rp 0</strong></span>
              <span>Tenor: <strong id="detKasAngsTenor">-</strong></span>
              <span>Sisa Pokok: <strong id="detKasAngsSisaPokok" class="text-red">Rp 0</strong></span>
            </div>
          </div>

          <div class="modal-grid-2-fixed">
            <div class="form-group" style="margin-bottom: 10px;">
              <label class="form-label" style="margin-bottom: 4px;">Angsuran Ke-</label>
              <input type="text" id="display_kas_angs_ke" class="form-control" readonly style="background-color: #f8fafc; font-weight: 700; padding: 7px 10px;">
            </div>
            <div class="form-group" style="margin-bottom: 10px;">
              <label class="form-label" style="margin-bottom: 4px;">Keterangan</label>
              <input type="text" name="keterangan" class="form-control" placeholder="Masukkan keterangan..." style="padding: 7px 10px;">
            </div>
          </div>

          <div class="modal-grid-2-fixed">
            <div class="form-group" style="margin-bottom: 10px;">
              <label class="form-label" style="margin-bottom: 4px;">Angsuran Pokok (Rp) *</label>
              <input type="text" name="angsuran_pokok" id="kas_angs_pokok" class="form-control" oninput="hitungTotalKasAngsuran(this)" style="font-weight: 700; color: var(--secondary); padding: 7px 10px;" required>
            </div>
            <div class="form-group" style="margin-bottom: 10px;">
              <label class="form-label" style="margin-bottom: 4px;">Angsuran Bunga (Rp) *</label>
              <input type="text" name="angsuran_bunga" id="kas_angs_bunga" class="form-control" oninput="hitungTotalKasAngsuran(this)" style="font-weight: 700; color: var(--secondary); padding: 7px 10px;" required>
            </div>
          </div>

          <div class="modal-grid-2-fixed">
            <div class="form-group" style="margin-bottom: 0;">
              <label class="form-label" style="margin-bottom: 4px;">Total Pembayaran (Rp) *</label>
              <input type="text" name="jumlah_bayar" id="kas_angs_total" class="form-control" readonly style="font-weight: 800; font-size: 0.98rem; color: var(--primary-dark); background-color: #ecfdf5; border-color: #a7f3d0; padding: 7px 10px;" required>
            </div>
            <div class="form-group" style="margin-bottom: 0;">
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
        </div>
      </div>
      <div class="modal-footer" style="padding: 11px 20px;">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalKasBayarAngsuran')">Batal</button>
        <button type="submit" class="btn btn-primary" id="btnSubmitKasAngsuran" disabled>
          <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
          Proses Pembayaran Angsuran
        </button>
      </div>
    </form>
  </div>
</div>

<style>
.modal-grid-2-fixed {
  display: grid;
  grid-template-columns: 1fr 1fr;
  gap: 10px;
}
@media (max-width: 520px) {
  .modal-grid-2-fixed {
    grid-template-columns: 1fr;
    gap: 0;
  }
}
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
  const n = Math.round(Number(num) || 0);
  if (n < 0) return '-Rp ' + Math.abs(n).toLocaleString('id-ID');
  return 'Rp ' + n.toLocaleString('id-ID');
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

const KAS_ANGGOTA_AKTIF = <?= json_encode(array_map(fn($a) => ['id'=>(int)$a['id'],'no'=>$a['no_anggota'],'nama'=>$a['nama'],'pk'=>$a['pekerjaan'] ?? 'Anggota','dob'=>$a['tanggal_lahir'] ?? ''], $daftarAnggota), JSON_UNESCAPED_UNICODE) ?>;
const KAS_TARIF_ASURANSI = <?= json_encode(get_tarif_asuransi(), JSON_UNESCAPED_UNICODE) ?>;
let kasSelectedPinjDob = '';
let kasAsuransiManual = false;

window.toggleUnlockBunga = function(inputId, btn) {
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

function hitungUsiaDariDobKas(dobStr) {
  if (!dobStr) return null;
  const d = new Date(dobStr + 'T00:00:00');
  if (isNaN(d.getTime())) return null;
  const now = new Date();
  let age = now.getFullYear() - d.getFullYear();
  const m = now.getMonth() - d.getMonth();
  if (m < 0 || (m === 0 && now.getDate() < d.getDate())) age--;
  return Math.max(0, age);
}

window.autoHitungAsuransiKas = function(forceAuto) {
  if (forceAuto) kasAsuransiManual = false;
  if (kasAsuransiManual) return;
  const asurInp = document.getElementById('kas_calc_asuransi');
  const hintEl = document.getElementById('kas_asuransi_hint');
  if (!asurInp) return;

  const plafon = parseFloat((document.getElementById('kas_calc_jumlah')?.value || '').replace(/[^0-9]/g, '')) || 0;
  const tenor = parseInt(document.getElementById('kas_calc_tenor')?.value || '0', 10) || 0;
  const usia = hitungUsiaDariDobKas(kasSelectedPinjDob);

  if (usia === null) {
    if (hintEl) hintEl.textContent = kasSelectedPinjDob === '' && document.getElementById('hidden_kas_pinj_anggota_id')?.value
      ? 'Tanggal lahir anggota belum diisi — silakan isi asuransi manual'
      : 'Otomatis sesuai usia & tenor (dapat diubah manual)';
    return;
  }
  if (plafon <= 0 || tenor <= 0 || !KAS_TARIF_ASURANSI.length) return;

  const sem = Math.max(1, Math.min(6, Math.ceil(tenor / 6)));
  let row = KAS_TARIF_ASURANSI.find(r => usia >= Number(r.usia_min) && (r.usia_max === null || r.usia_max === '' || usia <= Number(r.usia_max)));
  if (!row) row = (usia < Number(KAS_TARIF_ASURANSI[0].usia_min)) ? KAS_TARIF_ASURANSI[0] : KAS_TARIF_ASURANSI[KAS_TARIF_ASURANSI.length - 1];
  const persen = parseFloat((row.sem && (row.sem[sem] ?? row.sem[String(sem)])) || 0);
  const nomAsur = Math.round(plafon * (persen / 100));
  asurInp.value = formatRpKas(nomAsur);
  if (hintEl) {
    hintEl.innerHTML = 'Otomatis: Usia <strong>' + usia + ' thn</strong> &bull; Sem. ' + sem + ' &bull; Tarif <strong>' + persen.toString().replace('.', ',') + '%</strong>';
  }
};
const KAS_SP_AKTIF = <?= json_encode(array_map(function($sp) {
  $isKomplit = ($sp['status'] === 'lunas') || ((int)$sp['total_setoran_kali'] >= (int)$sp['tenor_bulan']);
  return [
    'id'=>(int)$sp['id'],'rek'=>$sp['no_rekening'],'nama'=>$sp['nama_anggota'],'no'=>$sp['no_anggota'],
    'target'=>(float)$sp['target_dana'],'tenor'=>(int)$sp['tenor_bulan'],'setoran'=>(float)$sp['setoran_bulanan'],
    'kali'=>(int)$sp['total_setoran_kali'],'ke'=>(int)$sp['total_setoran_kali']+1,'komplit'=>$isKomplit
  ];
}, $daftarSpAktif), JSON_UNESCAPED_UNICODE) ?>;
const KAS_PINJ_BERJALAN = <?= json_encode(array_map(fn($pb) => [
  'id'=>(int)$pb['id'],'no'=>$pb['no_pinjaman'],'nama'=>$pb['nama_anggota'],'no_ag'=>$pb['no_anggota'],
  'plafon'=>(float)$pb['jumlah_pinjaman'],'tenor'=>(int)$pb['lama_bulan'],'terbayar'=>(int)$pb['kali_angsuran'],
  'next_ke'=>(int)$pb['kali_angsuran']+1,'sisa'=>(float)$pb['jumlah_pinjaman']-(float)$pb['pokok_dibayar'],
  'pokok'=>round((float)$pb['angsuran_pokok']),'bunga'=>round((float)$pb['angsuran_bunga']),'cicilan'=>round((float)$pb['total_angsuran_bulanan'])
], $pinjamanBerjalan), JSON_UNESCAPED_UNICODE) ?>;

function formatNomKas(n) { return Math.round(Number(n) || 0).toLocaleString('id-ID'); }

document.addEventListener('DOMContentLoaded', function() {
  updateKasSpDaftarKalkulasi();
  updateKasLoanEstimasi();

  if (typeof initDynamicSearchDropdown === 'function') {
    const renderAgKas = (it, esc) => `<div style="font-weight:700;color:var(--secondary);font-size:0.86rem;">${esc(it.nama)}</div><div style="font-size:0.74rem;color:var(--text-muted);margin-top:1px;">No. Anggota: <strong style="color:var(--primary);">${esc(it.no)}</strong></div>`;

    // 1. Simpanan Anggota
    initDynamicSearchDropdown({
      triggerId: 'kasSimpAnggotaTrigger', menuId: 'kasSimpAnggotaMenu', searchId: 'kasSimpAnggotaSearch', listId: 'kasSimpAnggotaList',
      itemClass: 'kas-simp-anggota-opt', clearLabel: '-- Batalkan Pilihan --', emptyText: 'Tidak ada anggota yang cocok.',
      items: KAS_ANGGOTA_AKTIF, renderItem: renderAgKas,
      onPick: (it) => {
        const hid = document.getElementById('hidden_kas_simp_anggota_id');
        const txt = document.getElementById('kasSimpAnggotaTriggerText');
        if (it) { hid.value = it.id; txt.innerHTML = '<strong>' + it.no + '</strong> - ' + it.nama; txt.style.color = 'var(--secondary)'; }
        else { hid.value = ''; txt.textContent = '-- Cari & Pilih Anggota --'; txt.style.color = 'var(--text-muted)'; }
      }
    });

    // 2. Setoran Simpanan Pendidikan
    initDynamicSearchDropdown({
      triggerId: 'kasSpSetorTrigger', menuId: 'kasSpSetorMenu', searchId: 'kasSpSetorSearch', listId: 'kasSpSetorList',
      itemClass: 'kas-sp-setor-opt', clearLabel: '-- Batalkan Pilihan --', emptyText: 'Tidak ada rekening aktif yang cocok.',
      items: KAS_SP_AKTIF, searchKey: it => it.rek + ' ' + it.nama + ' ' + it.no,
      renderItem: (it, esc) => `
        <div style="display:flex;justify-content:space-between;align-items:center;">
          <span style="font-weight:700;color:var(--secondary);font-size:0.88rem;">${esc(it.rek)} - ${esc(it.nama)}</span>
          ${it.komplit
            ? `<span class="badge badge-warning" style="font-size:0.74rem;font-weight:700;">Lunas (${it.kali}/${it.tenor})</span>`
            : `<span class="badge badge-info" style="font-size:0.74rem;font-weight:700;">ke-${it.ke}/${it.tenor}</span>`}
        </div>
        <div style="font-size:0.75rem;color:var(--text-muted);margin-top:2px;">
          ${it.komplit
            ? `Target Simpanan: <strong style="color:#b45309;">${formatRpKas(it.target)}</strong> (Siap Diambil)`
            : `Setoran: <strong style="color:var(--primary);">${formatRpKas(it.setoran)}/bln</strong>`}
        </div>`,
      onPick: (it) => {
        const hid = document.getElementById('hidden_kas_sp_setor_id');
        const txt = document.getElementById('kasSpSetorTriggerText');
        const box = document.getElementById('boxInfoKasSpSetor');
        const nom = document.getElementById('inputKasSpSetorNominal');
        if (it) {
          hid.value = it.id;
          txt.innerHTML = '<strong>' + it.rek + '</strong> - ' + it.nama + (it.komplit ? ' (Lunas ' + it.kali + '/' + it.tenor + ')' : ' (Ke-' + it.ke + '/' + it.tenor + ')');
          txt.style.color = 'var(--secondary)';
          document.getElementById('infoKasSpTarget').textContent = formatRpKas(it.target);
          document.getElementById('infoKasSpTenor').textContent = it.tenor + ' Bulan';
          if (it.komplit) {
            document.getElementById('infoKasSpBulanKe').innerHTML = '<span style="color:#b45309;">Sudah Komplit (' + it.kali + '/' + it.tenor + ' Bln) &mdash; Pengembalian Simpanan</span>';
            nom.value = formatRpKasSigned(-Number(it.target)); nom.style.color = '#dc2626';
          } else {
            document.getElementById('infoKasSpBulanKe').textContent = 'Bulan ke-' + it.ke + ' dari ' + it.tenor;
            nom.value = formatRpKas(it.setoran); nom.style.color = '#047857';
          }
          box.style.display = 'block';
        } else {
          hid.value = ''; txt.textContent = '-- Pilih Rekening Anggota --'; txt.style.color = 'var(--text-muted)';
          box.style.display = 'none'; nom.value = '';
        }
      }
    });

    // 3. Pendaftaran Simpanan Pendidikan Baru
    initDynamicSearchDropdown({
      triggerId: 'kasSpDaftarTrigger', menuId: 'kasSpDaftarMenu', searchId: 'kasSpDaftarSearch', listId: 'kasSpDaftarList',
      itemClass: 'kas-sp-daftar-opt', clearLabel: '-- Batalkan Pilihan --', emptyText: 'Tidak ada anggota yang cocok.',
      items: KAS_ANGGOTA_AKTIF,
      renderItem: (it, esc) => `<div style="font-weight:700;color:var(--secondary);font-size:0.88rem;">${esc(it.nama)}</div><div style="font-size:0.75rem;color:var(--text-muted);margin-top:2px;">No: <strong style="color:var(--primary);">${esc(it.no)}</strong> &bull; ${esc(it.pk)}</div>`,
      onPick: (it) => {
        const hid = document.getElementById('hidden_kas_sp_daftar_anggota_id');
        const txt = document.getElementById('kasSpDaftarTriggerText');
        if (it) { hid.value = it.id; txt.innerHTML = '<strong>' + it.nama + '</strong> (' + it.no + ')'; txt.style.color = 'var(--secondary)'; }
        else { hid.value = ''; txt.textContent = '-- Cari / Pilih Anggota --'; txt.style.color = 'var(--text-muted)'; }
      }
    });

    // 4. Pinjaman Baru
    initDynamicSearchDropdown({
      triggerId: 'kasPinjAnggotaTrigger', menuId: 'kasPinjAnggotaMenu', searchId: 'kasPinjAnggotaSearch', listId: 'kasPinjAnggotaList',
      itemClass: 'kas-pinj-anggota-opt', clearLabel: '-- Batalkan Pilihan --', emptyText: 'Tidak ada anggota yang cocok.',
      items: KAS_ANGGOTA_AKTIF, renderItem: renderAgKas,
      onPick: (it) => {
        const hid = document.getElementById('hidden_kas_pinj_anggota_id');
        const txt = document.getElementById('kasPinjAnggotaTriggerText');
        if (it) {
          hid.value = it.id;
          kasSelectedPinjDob = it.dob || '';
          txt.innerHTML = '<strong>' + it.no + '</strong> - ' + it.nama;
          txt.style.color = 'var(--secondary)';
          autoHitungAsuransiKas(true);
          updateKasLoanEstimasi();
        } else {
          hid.value = '';
          kasSelectedPinjDob = '';
          txt.textContent = '-- Cari & Pilih Anggota Peminjam --';
          txt.style.color = 'var(--text-muted)';
          autoHitungAsuransiKas(true);
          updateKasLoanEstimasi();
        }
      }
    });

    // 5. Bayar Angsuran
    initDynamicSearchDropdown({
      triggerId: 'kasAngsPinjTrigger', menuId: 'kasAngsPinjMenu', searchId: 'kasAngsPinjSearch', listId: 'kasAngsPinjList',
      itemClass: 'kas-angs-pinj-opt', clearLabel: '&larr; Batalkan Pilihan Pinjaman', emptyText: 'Tidak ada pinjaman berjalan yang cocok.',
      items: KAS_PINJ_BERJALAN, searchKey: it => it.no + ' ' + it.nama + ' ' + it.no_ag,
      renderItem: (it, esc) => `
        <div style="display:flex;justify-content:space-between;align-items:center;gap:8px;">
          <span style="font-weight:700;color:var(--secondary);font-size:0.86rem;">${esc(it.no)} - ${esc(it.nama)}</span>
          <span class="badge badge-info" style="font-size:0.72rem;font-weight:700;white-space:nowrap;">${it.next_ke}/${it.tenor}</span>
        </div>
        <div style="display:flex;justify-content:space-between;font-size:0.75rem;color:var(--text-muted);margin-top:3px;">
          <span>No. Angg: <strong>${esc(it.no_ag)}</strong> &bull; Plafon: ${formatRpKas(it.plafon)}</span>
          <span>Sisa Pokok: <strong style="color:#dc2626;">${formatRpKas(it.sisa)}</strong></span>
        </div>
        <div style="display:flex;justify-content:space-between;font-size:0.74rem;color:var(--primary);margin-top:2px;">
          <span>Cicilan: <strong>${formatRpKas(it.cicilan)}</strong> / bln</span>
          <span style="color:var(--text-subtle);">Pokok: ${formatNomKas(it.pokok)} | Bunga: ${formatNomKas(it.bunga)}</span>
        </div>`,
      onPick: (it) => {
        const hid = document.getElementById('hidden_kas_angs_pinj_id');
        const hidKe = document.getElementById('hidden_kas_angs_ke');
        const txt = document.getElementById('kasAngsPinjTriggerText');
        const ph = document.getElementById('kasAngsPlaceholder');
        const fields = document.getElementById('kasAngsDetailFields');
        const btn = document.getElementById('btnSubmitKasAngsuran');
        if (it) {
          hid.value = it.id; hidKe.value = it.next_ke;
          txt.innerHTML = '<strong>' + it.no + '</strong> - ' + it.nama + ' (Sisa Pokok: ' + formatRpKas(it.sisa) + ')';
          txt.style.color = 'var(--secondary)';
          document.getElementById('detKasAngsPlafon').textContent = formatRpKas(it.plafon);
          document.getElementById('detKasAngsTenor').textContent = it.tenor + ' Bulan (Terbayar: ' + it.terbayar + 'x)';
          document.getElementById('detKasAngsSisaPokok').textContent = formatRpKas(it.sisa);
          document.getElementById('display_kas_angs_ke').value = 'Bulan ke-' + it.next_ke + ' dari ' + it.tenor + ' bulan';
          document.getElementById('kas_angs_pokok').value = formatRpKas(it.pokok);
          document.getElementById('kas_angs_bunga').value = formatRpKas(it.bunga);
          hitungTotalKasAngsuran();
          ph.style.display = 'none'; fields.style.display = 'block'; btn.disabled = false;
        } else {
          hid.value = ''; txt.textContent = '-- Klik untuk Memilih Pinjaman --'; txt.style.color = 'var(--text-muted)';
          ph.style.display = 'block'; fields.style.display = 'none'; btn.disabled = true;
        }
      }
    });
  }

  // Validasi wajib pilih anggota/rekening/pinjaman sebelum submit
  document.getElementById('formKasSimpanan')?.addEventListener('submit', function(e) {
    if (!document.getElementById('hidden_kas_simp_anggota_id').value) {
      e.preventDefault();
      showAppAlert('Silakan pilih anggota koperasi terlebih dahulu.');
      document.getElementById('kasSimpAnggotaTrigger').click();
    }
  });
  document.getElementById('formKasSetoranPendidikan')?.addEventListener('submit', function(e) {
    if (!document.getElementById('hidden_kas_sp_setor_id').value) {
      e.preventDefault();
      showAppAlert('Silakan pilih rekening simpanan pendidikan terlebih dahulu.');
      document.getElementById('kasSpSetorTrigger').click();
    }
  });
  document.getElementById('formKasDaftarPendidikan')?.addEventListener('submit', function(e) {
    if (!document.getElementById('hidden_kas_sp_daftar_anggota_id').value) {
      e.preventDefault();
      showAppAlert('Silakan pilih anggota terlebih dahulu.');
      document.getElementById('kasSpDaftarTrigger').click();
    }
  });
  document.getElementById('formKasPinjamanBaru')?.addEventListener('submit', function(e) {
    if (!document.getElementById('hidden_kas_pinj_anggota_id').value) {
      e.preventDefault();
      showAppAlert('Silakan pilih anggota peminjam terlebih dahulu.');
      document.getElementById('kasPinjAnggotaTrigger').click();
    }
  });
  document.getElementById('formKasBayarAngsuran')?.addEventListener('submit', function(e) {
    if (!document.getElementById('hidden_kas_angs_pinj_id').value) {
      e.preventDefault();
      showAppAlert('Silakan pilih pinjaman berjalan terlebih dahulu.');
      document.getElementById('kasAngsPinjTrigger').click();
    }
  });
});

// Excel-Style Sort, AutoFilter & Render Bertahap berbasis JSON ringkas
<?php
$kasSpCompact = [];
foreach ($filteredData as $row) {
    $masuk = round((float)$row['kas_masuk']);
    $keluar = round((float)$row['kas_keluar']);
    $bc = 'badge-neutral';
    if ($row['modul'] === 'potongan') $bc = 'badge-purple';
    elseif ($row['modul'] === 'simpanan') $bc = ($keluar > 0) ? 'badge-danger' : 'badge-success';
    elseif ($row['modul'] === 'simpanan_pendidikan') $bc = ($keluar > 0) ? 'badge-danger' : 'badge-purple';
    elseif ($row['modul'] === 'pinjaman') $bc = ($row['sub_jenis'] === 'asuransi') ? 'badge-info' : 'badge-warning';
    elseif ($row['modul'] === 'angsuran') $bc = ($keluar > 0) ? 'badge-danger' : 'badge-info';
    elseif ($row['modul'] === 'mutasi') $bc = 'badge-warning';

    $sfv = match($row['modul']) {
        'mutasi' => 'Mutasi',
        'angsuran' => 'Angsuran',
        'simpanan_pendidikan' => 'Pendidikan',
        default => $row['jenis_transaksi']
    };
    $metode = trim($row['metode_raw'] ?? '');
    $bt = '';
    if ($row['modul'] !== 'potongan') {
        if ($metode === 'TF' || stripos($metode, 'TF') !== false) $bt = 'TF';
        elseif ($metode === 'Gaji' || stripos($metode, 'Gaji') !== false) $bt = 'Gaji';
        elseif ($metode === 'TPP' || stripos($metode, 'TPP') !== false) $bt = 'TPP';
    }
    $kc = ($row['modul'] === 'potongan')
        ? format_kas_sp_nominal_in_text($row['metode_ket'])
        : clean_kas_sp_ket_after_badge($row['metode_ket'] ?? '', $bt);

    $item = [
        't'  => tgl_dmy($row['tanggal']),
        'y'  => $row['tanggal'],
        'nt' => $row['no_transaksi'],
        'j'  => $row['jenis_transaksi'],
        'bc' => $bc,
        'sf' => $sfv,
        'm'  => $row['modul'],
        'nm' => $row['nama_anggota'],
        'bt' => $bt,
        'kc' => $kc,
        'in' => $masuk,
        'out'=> $keluar,
        'sl' => round((float)$row['saldo_kumulatif']),
        'rf' => (int)($row['ref_id'] ?? 0)
    ];
    if ($row['modul'] === 'potongan' && !empty($row['pot_tgl'])) {
        $item['pt'] = $row['pot_tgl'];
        $item['ps'] = $row['pot_sumber'];
        $item['pb'] = $row['pot_bt'];
        $item['pk'] = $row['metode_ket'];
        $item['na'] = $row['no_anggota'] ?? '';
        $item['tp'] = (stripos($metode, 'tpp') !== false) ? 1 : 0;
    }
    $kasSpCompact[] = $item;
}
?>
const KAS_SP_TABLE_DATA = <?= json_encode($kasSpCompact, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
const KAS_SP_CAN_EDIT = <?= $canEditSp ? 'true' : 'false' ?>;

document.addEventListener('DOMContentLoaded', function() {
  if (typeof initExcelTableFilter !== 'function' || !KAS_SP_TABLE_DATA.length) return;
  const escH = s => String(s == null ? '' : s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
  const fmtN = n => Math.round(Number(n) || 0).toLocaleString('id-ID');

  const kasSpExcel = initExcelTableFilter({
    tableId: 'tableKasSp',
    data: KAS_SP_TABLE_DATA,
    chunkSize: 120,
    keepPrefixSelector: '.exf-keep-row',
    emptyRowId: 'kasSpFilterEmptyRow',
    quickSearchId: 'kasSpQuickSearch',
    resetBtnId: 'btnResetExcelKasSp',
    visibleCountId: 'kasSpVisibleCount',
    totalSuffixId: 'kasSpTotalCountSuffix',
    freezeContainerId: 'kasSpFreezeContainer',
    paginationId: 'kasSpPaginationBar',
    columns: {
      tanggal: { label: 'Tanggal', type: 'date' },
      sumber:  { label: 'Transaksi', type: 'text' },
      nama:    { label: 'Anggota', type: 'text' }
    },
    getColVal: (r, col) => col === 'tanggal' ? r.t : (col === 'sumber' ? r.sf : r.nm),
    getDateYmd: (r) => r.y,
    getSearchText: (r) => `${r.t} ${r.nt} ${r.j} ${r.sf} ${r.nm} ${r.bt} ${r.kc} ${r.in || ''} ${r.out || ''}`,
    renderRow: (r) => {
      let namaHtml;
      if (r.m === 'potongan' && r.pt) {
        namaHtml = `<button type="button" class="btn btn-outline btn-sm btn-rincian-pot" data-tgl="${escH(r.pt)}" data-sumber="${escH(r.ps)}" data-bt="${escH(r.pb)}" data-bukti="${escH(r.nt)}" data-ket="${escH(r.pk)}" style="padding:4px 10px;font-size:.8rem;font-weight:700;color:#1e40af;border-color:#bfdbfe;background:#eff6ff;display:inline-flex;align-items:center;gap:5px" title="Klik untuk melihat rincian anggota &amp; transaksi (${escH(r.na)})"><svg class="ico"><use href="#i-eye"/></svg> Lihat Rincian</button>`;
      } else {
        namaHtml = `<strong class="fw-6">${escH(r.nm)}</strong>`;
      }

      let ketHtml;
      if (r.m === 'potongan') {
        ketHtml = `<span class="badge fw-7" style="font-size:.78rem;padding:3px 9px;background:${r.tp ? '#fef3c7' : '#f3e8ff'};color:${r.tp ? '#92400e' : '#6b21a8'}">${escH(r.kc)}</span>`;
      } else {
        let bHtml = '';
        if (r.bt === 'TF') bHtml = '<span class="badge badge-info" style="font-size:.7rem;padding:2px 6px">TF</span>';
        else if (r.bt === 'Gaji') bHtml = '<span class="badge badge-warning" style="font-size:.7rem;padding:2px 6px">Gaji</span>';
        else if (r.bt === 'TPP') bHtml = '<span class="badge" style="font-size:.7rem;padding:2px 6px;background:#f3e8ff;color:#7e22ce">TPP</span>';
        ketHtml = bHtml + (r.kc ? `<span style="color:var(--text-main)${r.bt ? ';margin-left:4px' : ''}">${escH(r.kc)}</span>` : '');
      }

      let actTd = '';
      if (KAS_SP_CAN_EDIT) {
        if (r.m !== 'potongan' && r.rf > 0) {
          const editUrl = r.m === 'simpanan' ? ('simpanan.php?edit_id=' + r.rf)
            : (r.m === 'angsuran' ? ('angsuran.php?edit_id=' + r.rf)
            : (r.m === 'simpanan_pendidikan' ? 'simpanan_pendidikan.php'
            : (r.m === 'pinjaman' ? 'pinjaman.php'
            : (r.m === 'mutasi' ? 'kas_umum.php' : 'laporan_kas_sp.php'))));
          actTd = `<td class="no-print tc nw"><div class="act-grp-xs"><a href="${editUrl}" class="btn btn-secondary btn-sm btn-act-sec" title="Edit Transaksi"><svg class="ico-xs"><use href="#i-pencil"/></svg></a><button type="button" class="btn btn-secondary btn-sm btn-act-sec-del" data-del-mod="${r.m}" data-del-id="${r.rf}" data-del-lbl="${escH(r.j + ' - ' + r.nm)}" title="Hapus Transaksi"><svg class="ico-xs"><use href="#i-del"/></svg></button></div></td>`;
        } else {
          actTd = '<td class="no-print tc nw"></td>';
        }
      }

      return `<tr class="kas-sp-data-row" data-tanggal="${r.t}" data-tanggal-ymd="${r.y}" data-sumber="${escH(r.sf)}" data-nama="${escH(r.nm)}"><td class="nw">${r.t}</td><td class="nw"><strong class="c-sec nw">${escH(r.nt)}</strong></td><td><span class="badge ${r.bc} fw-7">${escH(r.j)}</span></td><td>${namaHtml}</td><td><div>${ketHtml}</div></td><td class="table-amount fw-7 nw ${r.in > 0 ? 'text-green' : ''}">${r.in > 0 ? fmtN(r.in) : ''}</td><td class="table-amount fw-7 nw ${r.out > 0 ? 'text-red' : ''}">${r.out > 0 ? fmtN(r.out) : ''}</td><td class="table-amount fw-8 c-sec nw">${fmtN(r.sl)}</td>${actTd}</tr>`;
    }
  });
  window.resetAllKasSpExcelFilters = function() {
    if (kasSpExcel) kasSpExcel.resetAll();
  };
});
</script>

<!-- MODAL: MUTASI ANTAR KAS DARI KAS SP -->
<div class="modal-overlay" id="modalMutasiKasSp">
  <div class="modal-card" style="max-width: 580px;">
    <div class="modal-header">
      <h3 style="margin: 0; font-weight: 800; color: var(--secondary);">
        🔁 Mutasi Antar Kas Koperasi (Kas SP)
      </h3>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalMutasiKasSp')">&times;</button>
    </div>

    <form method="POST" action="laporan_kas_sp.php" id="formMutasiKasSp">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="mutasi_kas">
      <input type="hidden" name="return_url" value="<?= htmlspecialchars($returnUrl) ?>">

      <div class="modal-body" style="padding: 20px 24px;">
        <div style="background: #f0f9ff; border: 1px solid #bae6fd; border-radius: 8px; padding: 12px 14px; margin-bottom: 16px; font-size: 0.85rem; color: #0369a1; line-height: 1.5;">
          <strong>ℹ Info Mutasi Otomatis:</strong> Setiap mutasi antar kas yang dicatat di sini akan otomatis membuat catatan berpasangan di unit kas tujuan/sumber secara seimbang (double-entry).
        </div>

        <div class="form-group">
          <label class="form-label">Arah Aliran Mutasi *</label>
          <div style="display: flex; flex-direction: column; gap: 8px; margin-top: 4px;">
            <label style="display: flex; align-items: center; gap: 10px; cursor: pointer; padding: 10px 14px; border: 1px solid #cbd5e1; border-radius: 8px; background: #fff;">
              <input type="radio" name="arah_mutasi" value="keluar" checked onchange="updateMutasiKasSpPreview()">
              <div>
                <strong style="color: #dc2626;">Kas Keluar dari Kas SP &rarr; Masuk ke Unit Kas Terkait</strong>
                <div style="font-size: 0.78rem; color: var(--text-muted);">Saldo Kas SP berkurang, Kas tujuan bertambah</div>
              </div>
            </label>
            <label style="display: flex; align-items: center; gap: 10px; cursor: pointer; padding: 10px 14px; border: 1px solid #cbd5e1; border-radius: 8px; background: #fff;">
              <input type="radio" name="arah_mutasi" value="masuk" onchange="updateMutasiKasSpPreview()">
              <div>
                <strong style="color: #16a34a;">Kas Masuk ke Kas SP &larr; Diambil dari Unit Kas Terkait</strong>
                <div style="font-size: 0.78rem; color: var(--text-muted);">Saldo Kas SP bertambah, Kas sumber berkurang</div>
              </div>
            </label>
          </div>
        </div>

        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px;">
          <div class="form-group">
            <label class="form-label">Unit Kas Terkait *</label>
            <select name="kas_terkait" id="mutasi_sp_kas_terkait" class="form-select" required onchange="updateMutasiKasSpPreview()" style="font-weight: 600;">
              <option value="kas_umum">Kas Umum</option>
              <option value="kas_bank">Kas Bank</option>
              <option value="kas_toko">Kas Toko</option>
            </select>
          </div>

          <div class="form-group">
            <label class="form-label">No. Bukti Mutasi *</label>
            <input type="text" name="no_bukti" id="inputNoBuktiMutSp" class="form-control" value="<?= htmlspecialchars($rekomNoBuktiMutSp) ?>" required>
          </div>
        </div>

        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px;">
          <div class="form-group">
            <label class="form-label">Tanggal Transaksi *</label>
            <div class="input-date-dmy" style="position: relative; display: flex; align-items: center;">
              <input type="text" name="tanggal" class="form-control date-dmy-input" value="<?= date('d/m/Y') ?>" placeholder="dd/mm/yyyy" maxlength="10" oninput="formatDmyInput(this)" required>
              <button type="button" class="btn-date-picker" tabindex="-1" onclick="triggerDatePicker(this)" style="position: absolute; right: 2px; background: none; border: none; padding: 6px 8px; cursor: pointer; color: var(--text-muted);" title="Buka Kalender">
                <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
              </button>
              <input type="date" class="native-date-hidden" tabindex="-1" value="<?= date('Y-m-d') ?>" onchange="syncNativeToDmy(this)" style="position: absolute; right: 0; bottom: 0; width: 0; height: 0; opacity: 0; border: none; pointer-events: none;">
            </div>
          </div>

          <div class="form-group">
            <label class="form-label">Nominal Mutasi (Rp) *</label>
            <input type="text" name="nominal" id="mutasi_sp_nominal" class="form-control" placeholder="Rp 0" required oninput="formatRupiahInput(this); updateMutasiKasSpPreview();" style="font-size: 1.05rem; font-weight: 700;">
          </div>
        </div>

        <div class="form-group" style="margin-bottom: 8px;">
          <label class="form-label">Keterangan</label>
          <input type="text" name="keterangan" class="form-control" placeholder="Masukkan keterangan...">
        </div>

        <div style="background: #f8fafc; border: 1px dashed #cbd5e1; border-radius: 8px; padding: 12px; font-size: 0.82rem; color: #334155;">
          <strong>Simulasi Pembukuan Berpasangan:</strong>
          <div id="mutasiKasSpPreviewText" style="margin-top: 4px; line-height: 1.4;"></div>
        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalMutasiKasSp')">Batal</button>
        <button type="submit" class="btn btn-primary" style="background: #0284c7; border-color: #0284c7;">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4"/></svg>
          Proses Mutasi Kas
        </button>
      </div>
    </form>
  </div>
</div>

<script>
const rekomMutSp = <?= json_encode($rekomNoBuktiMutSp) ?>;
function bukaModalMutasiKasSp() {
  const form = document.getElementById('formMutasiKasSp');
  if (form) form.reset();
  const inp = document.getElementById('inputNoBuktiMutSp');
  if (inp) inp.value = rekomMutSp;
  updateMutasiKasSpPreview();
  openModal('modalMutasiKasSp');
}
function updateMutasiKasSpPreview() {
  const arahEl = document.querySelector('#formMutasiKasSp input[name="arah_mutasi"]:checked');
  const arah = arahEl ? arahEl.value : 'keluar';
  const sel = document.getElementById('mutasi_sp_kas_terkait');
  const namaTerkait = sel ? sel.options[sel.selectedIndex].text : 'Unit Kas Terkait';
  const nomEl = document.getElementById('mutasi_sp_nominal');
  const nom = (nomEl && nomEl.value && nomEl.value.trim() !== '') ? nomEl.value : 'Rp 0';
  const div = document.getElementById('mutasiKasSpPreviewText');
  if (!div) return;
  if (arah === 'keluar') {
    div.innerHTML = `<div style="color:#dc2626;">&bull; <strong>Kas SP:</strong> Kas Keluar sebesar <strong>${nom}</strong></div><div style="color:#16a34a;margin-top:2px;">&bull; <strong>${namaTerkait}:</strong> Kas Masuk sebesar <strong>${nom}</strong> (Otomatis tercatat)</div>`;
  } else {
    div.innerHTML = `<div style="color:#16a34a;">&bull; <strong>Kas SP:</strong> Kas Masuk sebesar <strong>${nom}</strong></div><div style="color:#dc2626;margin-top:2px;">&bull; <strong>${namaTerkait}:</strong> Kas Keluar sebesar <strong>${nom}</strong> (Otomatis tercatat)</div>`;
  }
}
</script>

<?php include 'footer.php'; ?>

