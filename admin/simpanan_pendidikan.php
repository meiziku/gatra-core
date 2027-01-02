<?php
require_once '../config/database.php';
require_once '../config/helper.php';
require_once '../config/xlsx_helper.php';

require_admin();

$canEditSp = can_edit('transaksi_sp');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_can_edit('transaksi_sp', 'simpanan_pendidikan.php');
}

$pageTitle = 'Simpanan Pendidikan';
$pageSubtitle = 'Pengelolaan kepesertaan dan setoran simpanan berjangka pendidikan anggota';
$activePage = 'simpanan_pendidikan';

$matriks = get_matriks_simpanan_pendidikan();

// Pastikan kolom status di MySQL mendukung 'lunas'
if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
    try {
        $colInfo = $db->query("SHOW COLUMNS FROM simpanan_pendidikan LIKE 'status'")->fetch(PDO::FETCH_ASSOC);
        if ($colInfo && strpos($colInfo['Type'], "'lunas'") === false) {
            $db->exec("ALTER TABLE simpanan_pendidikan MODIFY COLUMN status ENUM('aktif', 'lunas', 'selesai', 'batal') DEFAULT 'aktif'");
        }
    } catch (Exception $e) {
        // Abaikan jika tidak memiliki izin ALTER
    }
}
$kolomTenor = [
    ['tahun' => 6, 'bulan' => 72],
    ['tahun' => 5, 'bulan' => 60],
    ['tahun' => 4, 'bulan' => 48],
    ['tahun' => 3, 'bulan' => 36],
    ['tahun' => 2, 'bulan' => 24],
    ['tahun' => 1, 'bulan' => 12]
];

// Handle POST actions
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // 1. Pendaftaran Peserta Baru
    if ($action === 'daftar_peserta') {
        $anggotaId = (int)($_POST['anggota_id'] ?? 0);
        $targetDana = (float)($_POST['target_dana'] ?? 0);
        $tenorBulan = (int)($_POST['tenor_bulan'] ?? 0);
        $tglMulai = parse_dmy_to_ymd($_POST['tanggal_mulai'] ?? date('d/m/Y'));
        reject_if_period_locked($tglMulai, 'simpanan_pendidikan.php');
        $keterangan = trim($_POST['keterangan'] ?? '');

        if (!$anggotaId || !$targetDana || !$tenorBulan) {
            set_flash('error', 'Harap lengkapi semua kolom wajib pendaftaran simpanan pendidikan.');
            redirect('simpanan_pendidikan.php');
        }

        // Hitung setoran bulanan resmi berdasarkan matriks
        $setoranBulanan = get_setoran_simpanan_pendidikan($targetDana, $tenorBulan);
        if ($setoranBulanan <= 0) {
            set_flash('error', 'Kombinasi target dana dan jangka waktu tidak valid.');
            redirect('simpanan_pendidikan.php');
        }

        // Hitung tanggal jatuh tempo
        $tglJatuhTempo = date('Y-m-d', strtotime("+$tenorBulan month", strtotime($tglMulai)));

        // Generate No. Rekening Unik: PEND-{YY}-{NN} (reset per tahun 2 digit)
        $yy = date('y', strtotime($tglMulai));
        $prefix = "PEND-{$yy}-";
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
        $stmtSpEx = $db->prepare("SELECT 1 FROM simpanan_pendidikan WHERE no_rekening = ?");
        while (true) {
            $noRekening = $prefix . str_pad($nextNum, 2, '0', STR_PAD_LEFT);
            $stmtSpEx->execute([$noRekening]);
            if (!$stmtSpEx->fetchColumn()) break;
            $nextNum++;
        }

        try {
            $stmtIns = $db->prepare("INSERT INTO simpanan_pendidikan 
                (no_rekening, anggota_id, target_dana, tenor_bulan, setoran_bulanan, tanggal_mulai, tanggal_jatuh_tempo, status, keterangan) 
                VALUES (?, ?, ?, ?, ?, ?, ?, 'aktif', ?)");
            $stmtIns->execute([
                $noRekening,
                $anggotaId,
                $targetDana,
                $tenorBulan,
                $setoranBulanan,
                $tglMulai,
                $tglJatuhTempo,
                $keterangan
            ]);

            set_flash('success', "Pendaftaran Simpanan Pendidikan berhasil dibuat dengan No. Rekening {$noRekening} (Target: " . rupiah($targetDana) . ", Setoran: " . rupiah($setoranBulanan) . "/bln).");
        } catch (Exception $e) {
            set_flash('error', 'Gagal mendaftarkan simpanan pendidikan: ' . $e->getMessage());
        }

        redirect('simpanan_pendidikan.php');
    }

    // 2. Input Setoran / Penarikan Bulanan (Identik dengan Laporan Kas SP)
    if ($action === 'bayar_setoran') {
        $spId = (int)($_POST['simpanan_pendidikan_id'] ?? 0);
        $rawNomStr = trim($_POST['nominal'] ?? '0');
        $isNeg = str_starts_with($rawNomStr, '-');
        $nominalAbs = (float)preg_replace('/[^0-9]/', '', $rawNomStr);
        $nominal = $isNeg ? -$nominalAbs : $nominalAbs;
        $tglBayar = parse_dmy_to_ymd($_POST['tanggal_bayar'] ?? date('d/m/Y'));
        reject_if_period_locked($tglBayar, 'simpanan_pendidikan.php');
        $keterangan = trim($_POST['keterangan'] ?? '');
        $catatan = trim($_POST['catatan'] ?? '');
        $petugas = current_user()['nama_lengkap'] ?? 'Admin';

        if (!$spId || $nominal == 0) {
            set_flash('error', 'Pilih rekening simpanan pendidikan dan masukkan nominal yang valid.');
            redirect('simpanan_pendidikan.php');
        }

        // Ambil data rekening SP
        $stmtSp = $db->prepare("SELECT * FROM simpanan_pendidikan WHERE id = ?");
        $stmtSp->execute([$spId]);
        $sp = $stmtSp->fetch(PDO::FETCH_ASSOC);

        if (!$sp) {
            set_flash('error', 'Data rekening simpanan pendidikan tidak ditemukan.');
            redirect('simpanan_pendidikan.php');
        }

        try {
            $urutanInput = get_next_urutan_input($db);
            if ($nominal < 0) {
                $stSumSp = $db->prepare("SELECT COALESCE(SUM(CASE WHEN nominal > 0 THEN nominal ELSE 0 END), 0) AS pos_v, COALESCE(SUM(CASE WHEN nominal < 0 THEN ABS(nominal) ELSE 0 END), 0) AS neg_v FROM simpanan_pendidikan_setoran WHERE simpanan_pendidikan_id = ?");
                $stSumSp->execute([$spId]);
                $sumSpRow = $stSumSp->fetch(PDO::FETCH_ASSOC);
                $terkumpulSp = (float)($sumSpRow['pos_v'] ?? 0);
                $keluarTotal = (float)($sumSpRow['neg_v'] ?? 0) + abs($nominal);
                $adaJasaLebih = ($keluarTotal > $terkumpulSp + 0.5);
                $statusBaru = $adaJasaLebih ? 'selesai' : 'batal';

                $catatanFinal = $catatan !== '' ? $catatan : ($keterangan !== '' ? $keterangan : 'Pengembalian Simpanan Pendidikan');
                $stmtIns = $db->prepare("INSERT INTO simpanan_pendidikan_setoran 
                    (simpanan_pendidikan_id, setoran_ke, nominal, tanggal_bayar, keterangan, petugas, catatan, urutan_input) 
                    VALUES (?, 0, ?, ?, ?, ?, ?, ?)");
                $stmtIns->execute([$spId, $nominal, $tglBayar, $keterangan, $petugas, $catatanFinal, $urutanInput]);
                $db->prepare("UPDATE simpanan_pendidikan SET status = ? WHERE id = ?")->execute([$statusBaru, $spId]);
                if ($adaJasaLebih) {
                    $porsiJasa = $keluarTotal - $terkumpulSp;
                    set_flash('success', "Pengembalian Simpanan Pendidikan rekening {$sp['no_rekening']} sebesar " . rupiah(abs($nominal)) . " berhasil dicatat (Pokok B.1.3: " . rupiah($terkumpulSp) . ", Jasa B.1.4: " . rupiah($porsiJasa) . " • Status: Selesai).");
                } else {
                    set_flash('success', "Pengembalian Simpanan Pendidikan rekening {$sp['no_rekening']} sebesar " . rupiah(abs($nominal)) . " berhasil dicatat (Pokok B.1.3 tanpa jasa • Status: Batal).");
                }
            } else {
                $stmtCekSetor = $db->prepare("SELECT COUNT(*) FROM simpanan_pendidikan_setoran WHERE simpanan_pendidikan_id = ? AND nominal > 0");
                $stmtCekSetor->execute([$spId]);
                $setoranKe = $stmtCekSetor->fetchColumn() + 1;

                $stmtInsSetor = $db->prepare("INSERT INTO simpanan_pendidikan_setoran 
                    (simpanan_pendidikan_id, setoran_ke, nominal, tanggal_bayar, keterangan, petugas, catatan, urutan_input) 
                    VALUES (?, ?, ?, ?, ?, ?, ?, ?)");
                $stmtInsSetor->execute([
                    $spId,
                    $setoranKe,
                    $nominal,
                    $tglBayar,
                    $keterangan,
                    $petugas,
                    $catatan,
                    $urutanInput
                ]);

                if ($setoranKe >= $sp['tenor_bulan']) {
                    $db->prepare("UPDATE simpanan_pendidikan SET status = 'lunas' WHERE id = ?")->execute([$spId]);
                    set_flash('success', "Setoran ke-{$setoranKe} berhasil dicatat! Rekening {$sp['no_rekening']} telah mencapai target tenor (Status: Lunas - siap diambil).");
                } else {
                    set_flash('success', "Setoran ke-{$setoranKe} sebesar " . rupiah($nominal) . " untuk rekening {$sp['no_rekening']} berhasil dicatat.");
                }
            }
        } catch (Exception $e) {
            set_flash('error', 'Gagal mencatat setoran: ' . $e->getMessage());
        }

        redirect('simpanan_pendidikan.php');
    }

    // 3. Pengembalian Simpanan Pendidikan (Masuk ke Laporan Kas SP & Neraca)
    if ($action === 'pengembalian_simpanan') {
        $spId = (int)($_POST['id'] ?? 0);
        $nominalRaw = preg_replace('/[^0-9]/', '', $_POST['nominal'] ?? '0');
        $nominal = (float)$nominalRaw;
        $tglKembali = parse_dmy_to_ymd($_POST['tanggal_kembali'] ?? date('d/m/Y'));
        reject_if_period_locked($tglKembali, 'simpanan_pendidikan.php');
        $keterangan = trim($_POST['keterangan'] ?? 'Tunai');
        $catatan = trim($_POST['catatan'] ?? '');
        $petugas = current_user()['nama_lengkap'] ?? 'Admin';

        if ($spId <= 0 || $nominal <= 0) {
            set_flash('error', 'Masukkan nominal pengembalian simpanan yang valid.');
            redirect('simpanan_pendidikan.php');
        }

        $stmtSp = $db->prepare("SELECT * FROM simpanan_pendidikan WHERE id = ?");
        $stmtSp->execute([$spId]);
        $sp = $stmtSp->fetch(PDO::FETCH_ASSOC);

        if (!$sp) {
            set_flash('error', 'Data rekening simpanan pendidikan tidak ditemukan.');
            redirect('simpanan_pendidikan.php');
        }

        try {
            $stSumSp = $db->prepare("SELECT COALESCE(SUM(CASE WHEN nominal > 0 THEN nominal ELSE 0 END), 0) AS pos_v, COALESCE(SUM(CASE WHEN nominal < 0 THEN ABS(nominal) ELSE 0 END), 0) AS neg_v FROM simpanan_pendidikan_setoran WHERE simpanan_pendidikan_id = ?");
            $stSumSp->execute([$spId]);
            $sumSpRow = $stSumSp->fetch(PDO::FETCH_ASSOC);
            $terkumpulSp = (float)($sumSpRow['pos_v'] ?? 0);
            $keluarTotal = (float)($sumSpRow['neg_v'] ?? 0) + $nominal;
            $adaJasaLebih = ($keluarTotal > $terkumpulSp + 0.5);
            $statusBaru = $adaJasaLebih ? 'selesai' : 'batal';

            $catatanFinal = $catatan !== '' ? $catatan : 'Pengembalian Simpanan Pendidikan';
            $urutanInput = get_next_urutan_input($db);
            $stmtIns = $db->prepare("INSERT INTO simpanan_pendidikan_setoran 
                (simpanan_pendidikan_id, setoran_ke, nominal, tanggal_bayar, keterangan, petugas, catatan, urutan_input) 
                VALUES (?, 0, ?, ?, ?, ?, ?, ?)");
            $stmtIns->execute([
                $spId,
                -$nominal,
                $tglKembali,
                $keterangan,
                $petugas,
                $catatanFinal,
                $urutanInput
            ]);

            $db->prepare("UPDATE simpanan_pendidikan SET status = ? WHERE id = ?")->execute([$statusBaru, $spId]);
            if ($adaJasaLebih) {
                $porsiJasa = $keluarTotal - $terkumpulSp;
                set_flash('success', "Pengembalian Simpanan Pendidikan rekening {$sp['no_rekening']} sebesar " . rupiah($nominal) . " berhasil dicatat ke Kas SP & Neraca (Pokok B.1.3: " . rupiah($terkumpulSp) . ", Jasa B.1.4: " . rupiah($porsiJasa) . " • Status: Selesai).");
            } else {
                set_flash('success', "Pengembalian Simpanan Pendidikan rekening {$sp['no_rekening']} sebesar " . rupiah($nominal) . " berhasil dicatat ke Kas SP & Neraca (Pokok B.1.3 tanpa jasa • Status: Batal).");
            }
        } catch (Exception $e) {
            set_flash('error', 'Gagal mencatat pengembalian simpanan: ' . $e->getMessage());
        }
        redirect('simpanan_pendidikan.php');
    }

    // 4. Hapus Transaksi Setoran
    if ($action === 'hapus_setoran') {
        $setoranId = (int)($_POST['setoran_id'] ?? 0);
        $stOldSetor = $db->prepare("SELECT simpanan_pendidikan_id, tanggal_bayar FROM simpanan_pendidikan_setoran WHERE id = ?");
        $stOldSetor->execute([$setoranId]);
        $oldSetorRow = $stOldSetor->fetch(PDO::FETCH_ASSOC);
        if ($oldSetorRow) {
            reject_if_period_locked($oldSetorRow['tanggal_bayar'], 'simpanan_pendidikan.php');
        }
        try {
            $oldSpId = (int)($oldSetorRow['simpanan_pendidikan_id'] ?? 0);

            $stmtDel = $db->prepare("DELETE FROM simpanan_pendidikan_setoran WHERE id = ?");
            $stmtDel->execute([$setoranId]);

            if ($oldSpId > 0) {
                $stmtSp = $db->prepare("SELECT tenor_bulan, status FROM simpanan_pendidikan WHERE id = ?");
                $stmtSp->execute([$oldSpId]);
                $spRow = $stmtSp->fetch(PDO::FETCH_ASSOC);
                if ($spRow) {
                    $stmtAgg = $db->prepare("SELECT COALESCE(SUM(CASE WHEN nominal > 0 THEN 1 ELSE 0 END),0) AS cnt_pos, COALESCE(SUM(CASE WHEN nominal > 0 THEN nominal ELSE 0 END),0) AS sum_pos, COALESCE(SUM(CASE WHEN nominal < 0 THEN ABS(nominal) ELSE 0 END),0) AS sum_neg FROM simpanan_pendidikan_setoran WHERE simpanan_pendidikan_id = ?");
                    $stmtAgg->execute([$oldSpId]);
                    $aggSp = $stmtAgg->fetch(PDO::FETCH_ASSOC);
                    $hasReturn = ((float)$aggSp['sum_neg']) > 0;
                    $cnt = (int)$aggSp['cnt_pos'];
                    $newSt = $hasReturn ? (((float)$aggSp['sum_neg'] > (float)$aggSp['sum_pos'] + 0.5) ? 'selesai' : 'batal') : (($cnt >= (int)$spRow['tenor_bulan']) ? 'lunas' : 'aktif');
                    $db->prepare("UPDATE simpanan_pendidikan SET status = ? WHERE id = ?")->execute([$newSt, $oldSpId]);
                }
            }
            set_flash('success', 'Transaksi setoran simpanan pendidikan berhasil dihapus.');
        } catch (Exception $e) {
            set_flash('error', 'Gagal menghapus setoran: ' . $e->getMessage());
        }
        redirect('simpanan_pendidikan.php');
    }

    // 5. Edit Rekening Simpanan Pendidikan (Termasuk Ubah Anggota)
    if ($action === 'edit_peserta') {
        $spId = (int)($_POST['sp_id'] ?? 0);
        $anggotaId = (int)($_POST['anggota_id'] ?? 0);
        $targetDana = (float)($_POST['target_dana'] ?? 0);
        $tenorBulan = (int)($_POST['tenor_bulan'] ?? 0);
        $tglMulai = parse_dmy_to_ymd($_POST['tanggal_mulai'] ?? date('d/m/Y'));
        $status = in_array($_POST['status'] ?? '', ['aktif', 'lunas', 'selesai', 'batal']) ? $_POST['status'] : 'aktif';
        $keterangan = trim($_POST['keterangan'] ?? '');

        $setoranBulanan = get_setoran_simpanan_pendidikan($targetDana, $tenorBulan);
        if ($spId > 0 && $anggotaId > 0 && $setoranBulanan > 0) {
            $tglJatuhTempo = date('Y-m-d', strtotime("+{$tenorBulan} month", strtotime($tglMulai)));
            $stmtUp = $db->prepare("UPDATE simpanan_pendidikan SET anggota_id = ?, target_dana = ?, tenor_bulan = ?, setoran_bulanan = ?, tanggal_mulai = ?, tanggal_jatuh_tempo = ?, status = ?, keterangan = ? WHERE id = ?");
            $stmtUp->execute([$anggotaId, $targetDana, $tenorBulan, $setoranBulanan, $tglMulai, $tglJatuhTempo, $status, $keterangan, $spId]);
            set_flash('success', 'Data rekening Simpanan Pendidikan berhasil diperbarui.');
        } else {
            set_flash('error', 'Data rekening simpanan pendidikan tidak valid.');
        }
        redirect('simpanan_pendidikan.php');
    }

    // 6. Edit Transaksi Setoran Simpanan Pendidikan (Termasuk Ubah Rekening / Anggota)
    if ($action === 'edit_setoran') {
        $setoranId = (int)($_POST['setoran_id'] ?? 0);
        $newSpId = (int)($_POST['simpanan_pendidikan_id'] ?? 0);
        $setoranKe = max(1, (int)($_POST['setoran_ke'] ?? 1));
        $nominalRaw = preg_replace('/[^0-9]/', '', $_POST['nominal'] ?? '0');
        $nominal = (float)$nominalRaw;
        $tglBayar = parse_dmy_to_ymd($_POST['tanggal_bayar'] ?? date('d/m/Y'));
        $keterangan = trim($_POST['keterangan'] ?? 'Langsung');
        $catatan = trim($_POST['catatan'] ?? '');

        if ($setoranId > 0 && $newSpId > 0 && $nominal > 0) {
            $stmtOld = $db->prepare("SELECT simpanan_pendidikan_id, tanggal_bayar FROM simpanan_pendidikan_setoran WHERE id = ?");
            $stmtOld->execute([$setoranId]);
            $oldSetor = $stmtOld->fetch(PDO::FETCH_ASSOC);
            reject_if_period_locked([$oldSetor['tanggal_bayar'] ?? '', $tglBayar], 'simpanan_pendidikan.php');
            $oldSpId = (int)($oldSetor['simpanan_pendidikan_id'] ?? 0);

            $stmtUp = $db->prepare("UPDATE simpanan_pendidikan_setoran SET simpanan_pendidikan_id = ?, setoran_ke = ?, nominal = ?, tanggal_bayar = ?, keterangan = ?, catatan = ? WHERE id = ?");
            $stmtUp->execute([$newSpId, $setoranKe, $nominal, $tglBayar, $keterangan, $catatan, $setoranId]);

            foreach (array_unique(array_filter([$oldSpId, $newSpId])) as $chkSpId) {
                $stmtSp = $db->prepare("SELECT tenor_bulan, status FROM simpanan_pendidikan WHERE id = ?");
                $stmtSp->execute([$chkSpId]);
                $spRow = $stmtSp->fetch(PDO::FETCH_ASSOC);
                if ($spRow && $spRow['status'] !== 'batal') {
                    $stmtNeg = $db->prepare("SELECT COUNT(*) FROM simpanan_pendidikan_setoran WHERE simpanan_pendidikan_id = ? AND nominal < 0");
                    $stmtNeg->execute([$chkSpId]);
                    $hasReturn = (int)$stmtNeg->fetchColumn() > 0;
                    $stmtCnt = $db->prepare("SELECT COUNT(*) FROM simpanan_pendidikan_setoran WHERE simpanan_pendidikan_id = ? AND nominal > 0");
                    $stmtCnt->execute([$chkSpId]);
                    $cnt = (int)$stmtCnt->fetchColumn();
                    $newSt = $hasReturn ? 'selesai' : (($cnt >= (int)$spRow['tenor_bulan']) ? 'lunas' : 'aktif');
                    $db->prepare("UPDATE simpanan_pendidikan SET status = ? WHERE id = ?")->execute([$newSt, $chkSpId]);
                }
            }
            set_flash('success', 'Data setoran Simpanan Pendidikan berhasil diperbarui.');
        } else {
            set_flash('error', 'Data setoran tidak valid atau nominal belum diisi.');
        }
        redirect('simpanan_pendidikan.php');
    }
}

// Ambil daftar anggota aktif untuk dropdown pendaftaran & semua anggota untuk edit (kecualikan yang sudah dihapus di tahun aktif)
$stmtAnggota = $db->query("SELECT id, no_anggota, nama, pekerjaan, no_telp FROM anggota WHERE status = 'aktif' AND deleted_at IS NULL ORDER BY nama ASC");
$listAnggota = $stmtAnggota->fetchAll(PDO::FETCH_ASSOC);
$semuaAnggotaSp = $db->query("SELECT id, no_anggota, nama, pekerjaan FROM anggota WHERE deleted_at IS NULL ORDER BY nama ASC")->fetchAll(PDO::FETCH_ASSOC);

// Filter & Sort Daftar Rekening Simpanan Pendidikan
$filterStatus = $_GET['status'] ?? 'semua';
if (!in_array($filterStatus, ['semua', 'aktif', 'lunas', 'selesai', 'batal'])) {
    $filterStatus = 'semua';
}
$sortBy = $_GET['sort'] ?? 'id';
if (!in_array($sortBy, ['id', 'no_rekening', 'tanggal', 'nama'])) {
    $sortBy = 'id';
}
$sortDir = strtolower($_GET['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';
$dirSql = strtoupper($sortDir);

$orderMap = [
    'no_rekening' => "sp.no_rekening $dirSql, sp.id DESC",
    'tanggal'     => "sp.tanggal_mulai $dirSql, sp.id DESC",
    'nama'        => "a.nama $dirSql, sp.id DESC",
    'id'          => "sp.id DESC",
];
$orderBySql = $orderMap[$sortBy];

$whereSql = '';
$whereParams = [];
if ($filterStatus !== 'semua') {
    $whereSql = "WHERE sp.status = ?";
    $whereParams[] = $filterStatus;
}

// Ambil Tahun Buku Aktif untuk perhitungan informasi Jasa Simpanan Pendidikan tahun berjalan
$tahunBukuAktif = get_tahun_buku_aktif();
$tglMulaiTb = sprintf('%04d-01-01', $tahunBukuAktif);
$tglSelesaiTb = sprintf('%04d-12-31', $tahunBukuAktif);
$bulanShortMap = [1=>'Jan',2=>'Feb',3=>'Mar',4=>'Apr',5=>'Mei',6=>'Jun',7=>'Jul',8=>'Ags',9=>'Sep',10=>'Okt',11=>'Nov',12=>'Des'];

// Helper parse bulan CSV
$parseBulanParam = function($raw) {
    $out = [];
    if (is_array($raw)) {
        foreach ($raw as $v) { if (is_numeric($v) && (int)$v >= 1 && (int)$v <= 12) $out[] = (int)$v; }
    } elseif ($raw !== 'semua' && $raw !== '' && $raw !== null) {
        foreach (explode(',', (string)$raw) as $v) { if (is_numeric(trim($v)) && (int)$v >= 1 && (int)$v <= 12) $out[] = (int)$v; }
    }
    $out = array_values(array_unique($out));
    sort($out);
    return $out;
};

// Filter Bulan & Tahun 1: Daftar Rekening Simpanan Pendidikan (default Semua Tahun agar kontrak aktif tahun lalu tetap tampil)
if (isset($_GET['rek_bulan']) || isset($_GET['rek_tahun'])) {
    $rawRekBln = $_GET['rek_bulan'] ?? '';
    save_period_filter('sp_rekening', [
        'bulan' => is_array($rawRekBln) ? implode(',', $rawRekBln) : (string)$rawRekBln,
        'tahun' => $_GET['rek_tahun'] ?? 'semua'
    ]);
} else {
    $savedRekFlt = get_saved_period_filter('sp_rekening');
    if (!empty($savedRekFlt)) {
        $_GET['rek_bulan'] = $savedRekFlt['bulan'] ?? '';
        $_GET['rek_tahun'] = $savedRekFlt['tahun'] ?? 'semua';
    }
}
$rekBulanArr = $parseBulanParam($_GET['rek_bulan'] ?? '');
$rekTahunRaw = $_GET['rek_tahun'] ?? 'semua';
$rekTahun = ($rekTahunRaw !== 'semua' && is_numeric($rekTahunRaw)) ? (int)$rekTahunRaw : 'semua';
$rekFilterLabel = (empty($rekBulanArr) ? 'Semua Bulan' : implode(', ', array_map(fn($m) => $bulanShortMap[$m], $rekBulanArr)))
    . ' • ' . ($rekTahun === 'semua' ? 'Semua Tahun' : (string)$rekTahun);

$availYearsRek = [$tahunBukuAktif => true, (int)date('Y') => true];
foreach ($db->query("SELECT DISTINCT SUBSTR(CAST(tanggal_mulai AS CHAR(10)), 1, 4) FROM simpanan_pendidikan")->fetchAll(PDO::FETCH_COLUMN) as $yr) {
    $yi = (int)$yr;
    if ($yi >= 2000 && $yi <= 2100) $availYearsRek[$yi] = true;
}
krsort($availYearsRek);

// Filter Bulan & Tahun 2: Riwayat Setoran Simpanan Pendidikan (default Tahun Buku Aktif)
if (isset($_GET['setor_bulan']) || isset($_GET['setor_tahun'])) {
    $rawSetorBln = $_GET['setor_bulan'] ?? '';
    save_period_filter('sp_setoran', [
        'bulan' => is_array($rawSetorBln) ? implode(',', $rawSetorBln) : (string)$rawSetorBln,
        'tahun' => $_GET['setor_tahun'] ?? (string)$tahunBukuAktif
    ]);
} else {
    $savedSetorFlt = get_saved_period_filter('sp_setoran');
    if (!empty($savedSetorFlt)) {
        $_GET['setor_bulan'] = $savedSetorFlt['bulan'] ?? '';
        $_GET['setor_tahun'] = $savedSetorFlt['tahun'] ?? (string)$tahunBukuAktif;
    }
}
$setorBulanArr = $parseBulanParam($_GET['setor_bulan'] ?? '');
$setorTahunRaw = $_GET['setor_tahun'] ?? (string)$tahunBukuAktif;
$setorTahun = ($setorTahunRaw !== 'semua' && is_numeric($setorTahunRaw)) ? (int)$setorTahunRaw : 'semua';
$setorFilterLabel = (empty($setorBulanArr) ? 'Semua Bulan' : implode(', ', array_map(fn($m) => $bulanShortMap[$m], $setorBulanArr)))
    . ' • ' . ($setorTahun === 'semua' ? 'Semua Tahun' : (string)$setorTahun);

$availYearsSetor = [$tahunBukuAktif => true, (int)date('Y') => true];
foreach ($db->query("SELECT DISTINCT SUBSTR(CAST(tanggal_bayar AS CHAR(10)), 1, 4) FROM simpanan_pendidikan_setoran")->fetchAll(PDO::FETCH_COLUMN) as $ys) {
    $yi = (int)$ys;
    if ($yi >= 2000 && $yi <= 2100) $availYearsSetor[$yi] = true;
}
krsort($availYearsSetor);

// Ambil daftar rekening simpanan pendidikan beserta agregat setorannya
$sqlSp = "SELECT sp.*, a.nama as nama_anggota, a.no_anggota, a.no_telp,
                 COALESCE(SUM(CASE WHEN sps.nominal > 0 THEN 1 ELSE 0 END), 0) as total_setoran_kali,
                 COALESCE(SUM(CASE WHEN sps.nominal > 0 THEN sps.nominal ELSE 0 END), 0) as total_setoran_nominal,
                 COALESCE(SUM(CASE WHEN sps.nominal < 0 THEN ABS(sps.nominal) ELSE 0 END), 0) as total_pengembalian_nominal,
                 COALESCE(SUM(CASE WHEN sps.nominal > 0 AND sps.tanggal_bayar < ? THEN 1 ELSE 0 END), 0) as setoran_kali_sebelum_tb,
                 COALESCE(SUM(CASE WHEN sps.nominal > 0 AND sps.tanggal_bayar BETWEEN ? AND ? THEN 1 ELSE 0 END), 0) as setoran_kali_tb
          FROM simpanan_pendidikan sp
          JOIN anggota a ON sp.anggota_id = a.id
          LEFT JOIN simpanan_pendidikan_setoran sps ON sp.id = sps.simpanan_pendidikan_id
          $whereSql
          GROUP BY sp.id
          ORDER BY $orderBySql";
$stmtSpList = $db->prepare($sqlSp);
$stmtSpList->execute(array_merge([$tglMulaiTb, $tglMulaiTb, $tglSelesaiTb], $whereParams));
$allSpRows = $stmtSpList->fetchAll(PDO::FETCH_ASSOC);

// Terapkan filter bulan/tahun untuk Daftar Rekening (berdasarkan tanggal_mulai) + resolusi arsip nama anggota
$listSp = [];
foreach ($allSpRows as $rSp) {
    $tsMulai = !empty($rSp['tanggal_mulai']) ? strtotime($rSp['tanggal_mulai']) : false;
    if ($rekTahun !== 'semua' && (!$tsMulai || (int)date('Y', $tsMulai) !== $rekTahun)) continue;
    if (!empty($rekBulanArr) && (!$tsMulai || !in_array((int)date('n', $tsMulai), $rekBulanArr, true))) continue;
    $resAgSp = resolve_anggota_by_date($rSp['anggota_id'] ?? 0, $rSp['tanggal_mulai'] ?? '', $rSp['nama_anggota'] ?? '', $rSp['no_anggota'] ?? '');
    $rSp['nama_anggota'] = $resAgSp['nama'];
    $rSp['no_anggota'] = $resAgSp['no_anggota'];
    $listSp[] = $rSp;
}

// Hitung Jasa Simpanan Pendidikan Tahun Buku Aktif (proporsional per jumlah setoran di tahun buku berjalan)
// Otomatis kembali 0 saat Tahun Buku berganti setelah Tutup Buku
$totalJasaTahunBuku = 0.0;
foreach ($listSp as &$spRow) {
    $tenor = (int)$spRow['tenor_bulan'];
    $totalJasaKontrak = max(0.0, (float)$spRow['target_dana'] - ((float)$spRow['setoran_bulanan'] * $tenor));
    if ($spRow['status'] === 'batal' || $tenor <= 0 || $totalJasaKontrak <= 0) {
        $kaliHitungTb = 0;
        $jasaTb = 0.0;
    } else {
        $sisaTenorTb = max(0, $tenor - (int)$spRow['setoran_kali_sebelum_tb']);
        $kaliHitungTb = min((int)$spRow['setoran_kali_tb'], $sisaTenorTb);
        $jasaTb = ($kaliHitungTb > 0) ? round(($kaliHitungTb / $tenor) * $totalJasaKontrak) : 0.0;
    }
    $spRow['total_jasa_kontrak'] = $totalJasaKontrak;
    $spRow['setoran_kali_hitung_tb'] = $kaliHitungTb;
    $spRow['jasa_tahun_ini'] = $jasaTb;
    $totalJasaTahunBuku += $jasaTb;
}
unset($spRow);

// Export Excel (.xlsx) untuk Daftar Rekening Simpanan Pendidikan
if (isset($_GET['export']) && in_array($_GET['export'], ['xlsx', 'csv'])) {
    $rowsExcel = [
        ['No. Rekening', 'Tgl Mulai', 'No. Anggota', 'Nama Anggota', 'Target Dana (Rp)', 'Tenor (Bulan)', 'Setoran/Bln (Rp)', 'Setoran Masuk (Kali)', 'Total Masuk (Rp)', 'Jasa ' . $tahunBukuAktif . ' (Rp)', 'Jatuh Tempo', 'Status']
    ];
    foreach ($listSp as $row) {
        $rowsExcel[] = [
            $row['no_rekening'],
            tgl_dmy($row['tanggal_mulai']),
            $row['no_anggota'],
            $row['nama_anggota'],
            (float)$row['target_dana'],
            (int)$row['tenor_bulan'],
            (float)$row['setoran_bulanan'],
            (int)$row['total_setoran_kali'],
            (float)$row['total_setoran_nominal'],
            (float)$row['jasa_tahun_ini'],
            tgl_dmy($row['tanggal_jatuh_tempo']),
            ucfirst($row['status'])
        ];
    }
    $colWidths = [18, 14, 15, 28, 18, 14, 18, 18, 18, 16, 14, 14];
    $xlsxBin = xlsx_generate_binary($rowsExcel, $colWidths);
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/vnd.openxmlformats-officedocument.spreadsheetml.sheet');
    header('Content-Disposition: attachment; filename="Daftar_Simpanan_Pendidikan_' . date('Ymd_His') . '.xlsx"');
    header('Content-Length: ' . strlen($xlsxBin));
    header('Cache-Control: max-age=0');
    echo $xlsxBin;
    exit;
}

// Ambil seluruh riwayat setoran & pengembalian per rekening untuk Kartu Simpanan
$allSetoranRows = $db->query("SELECT * FROM simpanan_pendidikan_setoran ORDER BY tanggal_bayar DESC, id DESC")->fetchAll(PDO::FETCH_ASSOC);
$setoranBySp = [];
foreach ($allSetoranRows as $sr) {
    $setoranBySp[$sr['simpanan_pendidikan_id']][] = [
        'id' => (int)$sr['id'],
        'setoran_ke' => (int)$sr['setoran_ke'],
        'nominal' => (float)$sr['nominal'],
        'tanggal_bayar' => tgl_dmy($sr['tanggal_bayar']),
        'keterangan' => $sr['keterangan'] ?? '-',
        'catatan' => $sr['catatan'] ?? '-',
        'petugas' => $sr['petugas'] ?? '-',
    ];
}
$spDetailsMap = [];
foreach ($listSp as $spRowItem) {
    $spRowItem['tanggal_mulai_dmy'] = tgl_dmy($spRowItem['tanggal_mulai']);
    $spRowItem['tanggal_jatuh_tempo_dmy'] = tgl_dmy($spRowItem['tanggal_jatuh_tempo']);
    $spRowItem['riwayat_setoran'] = $setoranBySp[$spRowItem['id']] ?? [];
    $spDetailsMap[$spRowItem['id']] = $spRowItem;
}

function sp_sort_url($col, $currentSort, $currentDir, $currentStatus) {
    $nextDir = ($currentSort === $col && $currentDir === 'asc') ? 'desc' : 'asc';
    return 'simpanan_pendidikan.php?' . http_build_query([
        'status' => $currentStatus,
        'sort' => $col,
        'dir' => $nextDir,
    ]);
}
function sp_sort_icon($col, $currentSort, $currentDir) {
    if ($currentSort !== $col) return '<span style="opacity:0.4; font-size:0.75rem;">&#8645;</span>';
    return $currentDir === 'asc' ? '<span style="color:var(--primary); font-size:0.8rem;">&#9650;</span>' : '<span style="color:var(--primary); font-size:0.8rem;">&#9660;</span>';
}

// Ambil riwayat setoran masuk sesuai filter bulan & tahun
if ($setorTahun !== 'semua') {
    $stmtSetor = $db->prepare("SELECT sps.*, sp.no_rekening, sp.anggota_id, sp.target_dana, sp.tenor_bulan, sp.setoran_bulanan,
                      a.nama as nama_anggota, a.no_anggota
               FROM simpanan_pendidikan_setoran sps
               JOIN simpanan_pendidikan sp ON sps.simpanan_pendidikan_id = sp.id
               JOIN anggota a ON sp.anggota_id = a.id
               WHERE sps.tanggal_bayar BETWEEN ? AND ?
               ORDER BY sps.tanggal_bayar DESC, sps.id DESC");
    $stmtSetor->execute([sprintf('%04d-01-01', $setorTahun), sprintf('%04d-12-31', $setorTahun)]);
    $rawSetoran = $stmtSetor->fetchAll(PDO::FETCH_ASSOC);
} else {
    $rawSetoran = $db->query("SELECT sps.*, sp.no_rekening, sp.anggota_id, sp.target_dana, sp.tenor_bulan, sp.setoran_bulanan,
                      a.nama as nama_anggota, a.no_anggota
               FROM simpanan_pendidikan_setoran sps
               JOIN simpanan_pendidikan sp ON sps.simpanan_pendidikan_id = sp.id
               JOIN anggota a ON sp.anggota_id = a.id
               ORDER BY sps.tanggal_bayar DESC, sps.id DESC")->fetchAll(PDO::FETCH_ASSOC);
}
$listSetoran = [];
foreach ($rawSetoran as $rSt) {
    if (!empty($setorBulanArr) && !in_array((int)date('n', strtotime($rSt['tanggal_bayar'])), $setorBulanArr, true)) continue;
    $resAgSt = resolve_anggota_by_date($rSt['anggota_id'] ?? 0, $rSt['tanggal_bayar'] ?? '', $rSt['nama_anggota'] ?? '', $rSt['no_anggota'] ?? '');
    $rSt['nama_anggota'] = $resAgSt['nama'];
    $rSt['no_anggota'] = $resAgSt['no_anggota'];
    $listSetoran[] = $rSt;
}

$koperasiInfo = get_koperasi_info();

// Preset target & tenor dari URL jika diarahkan dari tabel matriks
$presetTarget = (int)($_GET['daftar_target'] ?? 0);
$presetTenor = (int)($_GET['daftar_tenor'] ?? 0);
$autoOpenDaftar = ($presetTarget > 0 && $presetTenor > 0) || (isset($_GET['action']) && $_GET['action'] === 'baru');

include 'header.php';
?>

<!-- Stat Cards (1 Baris ke Samping Full & Split) -->
<style>
.sp-row-clickable {
  transition: background-color 0.15s ease;
}
.sp-row-clickable:hover {
  background-color: #f1f5f9 !important;
}
.sp-toolbar-single {
  display: flex;
  align-items: center;
  gap: 5px;
  flex-wrap: nowrap;
  width: 100%;
  margin-top: 8px;
}
.sp-toolbar-single .form-control {
  flex: 1 1 130px;
  min-width: 100px;
  max-width: 240px;
  height: 30px;
  padding: 4px 8px;
  font-size: 0.76rem;
}
.sp-toolbar-single .btn {
  padding: 5px 8px;
  font-size: 0.74rem;
  gap: 4px;
  white-space: nowrap;
  flex-shrink: 0;
  height: 30px;
}
.sp-toolbar-single .btn svg {
  width: 13px;
  height: 13px;
}
@media (max-width: 1050px) {
  .sp-toolbar-single {
    gap: 4px;
  }
  .sp-toolbar-single .form-control {
    flex: 1 1 85px;
    min-width: 75px;
    font-size: 0.7rem;
    padding: 3px 6px;
    height: 27px;
  }
  .sp-toolbar-single .btn {
    padding: 4px 6px;
    font-size: 0.68rem;
    gap: 3px;
    height: 27px;
  }
  .sp-toolbar-single .btn svg {
    width: 11px;
    height: 11px;
  }
}
#tableSimpananPendidikan {
  width: 100%;
  table-layout: fixed;
  font-size: 0.73rem;
}
#tableSimpananPendidikan th,
#tableSimpananPendidikan td {
  padding: 5px 4px !important;
  vertical-align: middle;
}
#tableSimpananPendidikan td.col-ellipsis {
  max-width: 0;
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}
#tableSimpananPendidikan .badge {
  font-size: 0.67rem;
  padding: 2px 5px;
}
#tableSimpananPendidikan .btn-icon {
  width: 24px;
  height: 24px;
  min-width: 24px;
}
#tableSimpananPendidikan .btn-icon svg,
#tableSetoranPendidikan .btn-icon svg,
#tableSetoranPendidikan .btn-act-edit svg {
  width: 12px;
  height: 12px;
}
#tableSetoranPendidikan {
  width: 100%;
  font-size: 0.73rem;
}
#tableSetoranPendidikan th,
#tableSetoranPendidikan td {
  padding: 5px 6px !important;
  vertical-align: middle;
  line-height: 1.25;
}
#tableSetoranPendidikan .badge {
  font-size: 0.67rem;
  padding: 2px 5px;
}
#tableSetoranPendidikan .btn-icon,
#tableSetoranPendidikan .btn-act-edit {
  width: 24px !important;
  height: 24px !important;
  min-width: 24px !important;
  padding: 0 !important;
}
</style>

<!-- Print-Only Header Resmi -->
<div class="print-header">
  <h2><?= htmlspecialchars($koperasiInfo['nama_koperasi']) ?></h2>
  <p><?= htmlspecialchars($koperasiInfo['alamat']) ?><?= !empty($koperasiInfo['telepon']) ? ' &bull; Telp: ' . htmlspecialchars($koperasiInfo['telepon']) : '' ?></p>
  <p>Daftar Rekening Simpanan Pendidikan Anggota &bull; Dicetak: <?= date('d/m/Y H:i') ?></p>
</div>

<!-- Main Table Card: Daftar Anggota Terdaftar -->
<div class="card" style="margin-bottom: 24px;">
  <div class="pot-header-bar no-print">
    <div class="pot-header-left">
      <div>
        <h3 style="margin: 0; font-weight: 800; font-size: 1rem;">Daftar Rekening Simpanan Pendidikan</h3>
        <p style="margin: 2px 0 0 0; font-size: 0.76rem; color: var(--text-muted);">
          Menampilkan <strong id="spRekVisibleCount"><?= count($listSp) ?></strong><span id="spRekTotalSuffix"></span> rekening (<?= htmlspecialchars($rekFilterLabel) ?>) &bull; Klik baris untuk Kartu Simpanan
        </p>
      </div>
      <div class="sp-toolbar-single" style="margin-top: 0;">
        <input type="text" id="spRekQuickSearch" class="form-control" placeholder="Cari nama, no rekening...">
        <a href="simpanan_pendidikan.php?rek_bulan=<?= urlencode(implode(',', $rekBulanArr)) ?>&rek_tahun=<?= urlencode($rekTahun === 'semua' ? 'semua' : (string)$rekTahun) ?>&export=xlsx" class="btn btn-secondary" title="Unduh Excel">
          <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M4 16v1a3 3 0 003 3h10a3 3 0 003-3v-1m-4-4l-4 4m0 0l-4-4m4 4V4"/></svg>
          Excel
        </a>
        <button type="button" class="btn btn-secondary" onclick="window.print()" title="Cetak / PDF">
          <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
          Cetak
        </button>
        <button type="button" class="btn btn-secondary" onclick="openModal('modalLihatMatriks')" style="border: 1px solid #bfdbfe; background: #eff6ff; color: #1e40af;" title="Tabel Matriks & Simulasi">
          <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M3 14h18m-9-4v8m-7 4h14a2 2 0 002-2V6a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
          Matriks
        </button>
        <?php if ($canEditSp): ?>
        <button type="button" class="btn btn-secondary" onclick="openModal('modalInputSetoran')" style="border: 1px solid #a7f3d0; background: #ecfdf5; color: #047857;">
          <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
          Setoran
        </button>
        <button type="button" class="btn btn-primary" onclick="openModal('modalDaftarPeserta'); updateDaftarKalkulasi();">
          <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
          Pend. Baru
        </button>
        <?php endif; ?>
      </div>
    </div>

    <form method="GET" action="simpanan_pendidikan.php" id="formSpRekFilter" style="margin: 0; flex-shrink: 0;">
      <input type="hidden" name="rek_bulan" id="hidSpRekFilterBulan" value="<?= htmlspecialchars(implode(',', $rekBulanArr)) ?>">
      <div class="pot-filter-grid">
        <div>
          <div class="pot-filter-group-title">Bulan</div>
          <div class="pot-pill-grid-6">
            <?php for ($m = 1; $m <= 12; $m++):
              $isBlnOn = in_array($m, $rekBulanArr, true);
            ?>
              <button type="button" class="pot-pill-btn <?= $isBlnOn ? 'active' : '' ?>" onclick="toggleSpFilterBulan('hidSpRekFilterBulan', <?= $m ?>, this)">
                <?= $bulanShortMap[$m] ?>
              </button>
            <?php endfor; ?>
          </div>
        </div>
        <div>
          <div class="pot-filter-group-title">Tahun</div>
          <div class="pot-pill-col">
            <select name="rek_tahun" class="form-select" style="min-width: 88px; height: 26px; font-size: 0.76rem; padding: 2px 24px 2px 8px; border-radius: 6px; font-weight: 600;">
              <option value="semua" <?= $rekTahun === 'semua' ? 'selected' : '' ?>>Semua</option>
              <?php foreach (array_keys($availYearsRek) as $yr): ?>
                <option value="<?= (int)$yr ?>" <?= ($rekTahun === (int)$yr) ? 'selected' : '' ?>><?= (int)$yr ?></option>
              <?php endforeach; ?>
            </select>
            <button type="submit" class="pot-pill-btn" style="color: #ffffff; border-color: #059669; background: #059669; font-weight: 700;">Oke</button>
          </div>
        </div>
      </div>
    </form>
  </div>

  <script>
  window.toggleSpFilterBulan = function(hidId, blnNum, btnEl) {
    const hid = document.getElementById(hidId);
    if (!hid) return;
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

  <div class="table-freeze-container" id="spRekFreezeContainer" style="overflow-x: hidden;">
    <table class="table" id="tableSimpananPendidikan">
      <thead>
        <tr>
          <th class="th-excel-filter" data-excel-col="tgl_mulai" data-excel-label="Tgl Mulai" style="width: 80px; line-height: 1.2;">
            <div class="th-excel-wrap"><span>Tgl<br>Mulai</span><button type="button" class="excel-th-btn no-print" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="no_rekening" data-excel-label="No. Rekening" style="width: 92px; line-height: 1.2;">
            <div class="th-excel-wrap"><span>No.<br>Rekening</span><button type="button" class="excel-th-btn no-print" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="nama" data-excel-label="Nama Anggota" style="width: 17%; line-height: 1.2;">
            <div class="th-excel-wrap"><span>Nama<br>Anggota</span><button type="button" class="excel-th-btn no-print" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="target" data-excel-label="Target Dana" style="width: 10%; text-align: right; line-height: 1.2;">
            <div class="th-excel-wrap right"><span>Target<br>Dana</span><button type="button" class="excel-th-btn no-print" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="setoran" data-excel-label="Setoran/Bln" style="width: 9%; text-align: right; line-height: 1.2;">
            <div class="th-excel-wrap right"><span>Setoran<br>/ Bln</span><button type="button" class="excel-th-btn no-print" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th style="width: 14%; line-height: 1.2;">Progres<br>Tabungan</th>
          <th class="th-excel-filter" data-excel-col="jasa_tb" data-excel-label="Jasa <?= $tahunBukuAktif ?>" style="width: 9%; text-align: right; line-height: 1.2;">
            <div class="th-excel-wrap right"><span>Jasa<br><?= $tahunBukuAktif ?></span><button type="button" class="excel-th-btn no-print" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="jatuh_tempo" data-excel-label="Jatuh Tempo" style="width: 80px; line-height: 1.2;">
            <div class="th-excel-wrap"><span>Jatuh<br>Tempo</span><button type="button" class="excel-th-btn no-print" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="status" data-excel-label="Status" style="width: 76px; line-height: 1.2;">
            <div class="th-excel-wrap"><span>Status</span><button type="button" class="excel-th-btn no-print" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <?php if ($canEditSp): ?>
          <th class="no-print" style="text-align: center; width: 78px; line-height: 1.2;">Aksi</th>
          <?php endif; ?>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($listSp)): ?>
          <tr>
            <td colspan="<?= $canEditSp ? 10 : 9 ?>" style="text-align:center; padding: 36px; color: var(--text-subtle);">
              Belum ada data rekening simpanan pendidikan.
              <?php if ($canEditSp): ?>
              <br>
              <button type="button" class="btn btn-primary no-print" onclick="openModal('modalDaftarPeserta')" style="margin-top: 10px;">
                + Daftarkan Anggota Sekarang
              </button>
              <?php endif; ?>
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($listSp as $item): 
            $progressPersen = $item['tenor_bulan'] > 0 ? min(100, round(($item['total_setoran_kali'] / $item['tenor_bulan']) * 100)) : 0;
            $statusBadgeClass = [
                'aktif' => 'badge-info',
                'lunas' => 'badge-warning',
                'selesai' => 'badge-success',
                'batal' => 'badge-danger'
            ][$item['status']] ?? 'badge-secondary';
            $statusLabel = [
                'aktif' => 'Aktif',
                'lunas' => 'Lunas',
                'selesai' => 'Selesai',
                'batal' => 'Batal'
            ][$item['status']] ?? ucfirst($item['status']);
            $tglJatuhTempoCalc = (!empty($item['tanggal_mulai']) && (int)$item['tenor_bulan'] > 0)
                ? date('Y-m-d', strtotime('+' . (int)$item['tenor_bulan'] . ' month', strtotime($item['tanggal_mulai'])))
                : $item['tanggal_jatuh_tempo'];
            $tglMulaiDmy = tgl_dmy($item['tanggal_mulai']);
            $tglJtDmy = tgl_dmy($tglJatuhTempoCalc);
          ?>
            <tr class="sp-row-clickable"
                data-excel-row
                data-tgl_mulai="<?= htmlspecialchars($tglMulaiDmy) ?>"
                data-tgl_mulai-ymd="<?= htmlspecialchars($item['tanggal_mulai']) ?>"
                data-no_rekening="<?= htmlspecialchars($item['no_rekening']) ?>"
                data-nama="<?= htmlspecialchars($item['nama_anggota']) ?>"
                data-target="<?= (float)$item['target_dana'] ?>"
                data-setoran="<?= (float)$item['setoran_bulanan'] ?>"
                data-jasa_tb="<?= (float)$item['jasa_tahun_ini'] ?>"
                data-jatuh_tempo="<?= htmlspecialchars($tglJtDmy) ?>"
                data-jatuh_tempo-ymd="<?= htmlspecialchars($tglJatuhTempoCalc) ?>"
                data-status="<?= htmlspecialchars($statusLabel) ?>"
                onclick="lihatDetailSp(<?= (int)$item['id'] ?>)" style="cursor: pointer;" title="Klik baris untuk melihat Kartu Simpanan & Riwayat Pembayaran">
              <td style="white-space: nowrap;">
                <?= $tglMulaiDmy ?>
              </td>
              <td style="white-space: nowrap; overflow: hidden; text-overflow: ellipsis;" title="<?= htmlspecialchars($item['no_rekening']) ?>">
                <strong style="color: var(--secondary);"><?= htmlspecialchars($item['no_rekening']) ?></strong>
              </td>
              <td class="col-ellipsis" title="<?= htmlspecialchars($item['nama_anggota']) ?>">
                <strong><?= htmlspecialchars($item['nama_anggota']) ?></strong>
              </td>
              <td class="table-amount" style="font-weight: 800; color: #047857; white-space: nowrap;">
                <?= nominal($item['target_dana']) ?>
              </td>
              <td class="table-amount" style="font-weight: 700; white-space: nowrap;">
                <?= nominal($item['setoran_bulanan']) ?>
              </td>
              <td>
                <div style="display: flex; justify-content: space-between; font-size: 0.69rem; margin-bottom: 2px; gap: 3px;">
                  <span style="white-space: nowrap;"><strong><?= $item['total_setoran_kali'] ?></strong>/<?= $item['tenor_bulan'] ?></span>
                  <span style="font-weight: 700; color: var(--primary); white-space: nowrap;"><?= nominal($item['total_setoran_nominal']) ?></span>
                </div>
                <div style="background: #e2e8f0; height: 6px; border-radius: 4px; overflow: hidden;">
                  <div style="background: <?= $progressPersen >= 100 ? '#10b981' : '#3b82f6' ?>; width: <?= $progressPersen ?>%; height: 100%;"></div>
                </div>
              </td>
              <td class="table-amount" style="font-weight: 700; color: #b45309; white-space: nowrap;"
                  title="<?= (int)$item['setoran_kali_hitung_tb'] ?>/<?= (int)$item['tenor_bulan'] ?> bln (tahun <?= $tahunBukuAktif ?>) × <?= rupiah($item['total_jasa_kontrak']) ?>">
                <?= nominal($item['jasa_tahun_ini']) ?>
              </td>
              <td style="white-space: nowrap;">
                <?= $tglJtDmy ?>
              </td>
              <td style="white-space: nowrap;">
                <span class="badge <?= $statusBadgeClass ?>">
                  <?= htmlspecialchars($statusLabel) ?>
                </span>
              </td>
              <?php if ($canEditSp): ?>
              <td class="no-print" style="text-align: center; white-space: nowrap;">
                <div style="display: inline-flex; gap: 3px; align-items: center;">
                  <?php if ($item['status'] === 'aktif'): ?>
                    <button type="button" class="btn btn-secondary btn-icon" style="color: #047857; background: #ecfdf5; border-color: #a7f3d0;" 
                            onclick="event.stopPropagation(); bukaModalBayarLangsung(<?= $item['id'] ?>)" title="Bayar Setoran Bulanan">
                      <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
                    </button>
                  <?php endif; ?>

                  <button type="button" class="btn btn-secondary btn-icon" style="color: var(--primary); background: #ecfdf5; border-color: #a7f3d0;"
                          onclick='event.stopPropagation(); openEditRekeningSp(<?= json_encode([
                            "id" => $item["id"],
                            "no_rekening" => $item["no_rekening"],
                            "anggota_id" => $item["anggota_id"],
                            "nama_anggota" => $item["nama_anggota"],
                            "no_anggota" => $item["no_anggota"],
                            "target_dana" => (int)$item["target_dana"],
                            "tenor_bulan" => (int)$item["tenor_bulan"],
                            "tanggal_mulai" => tgl_dmy($item["tanggal_mulai"]),
                            "tanggal_mulai_ymd" => $item["tanggal_mulai"],
                            "status" => $item["status"],
                            "keterangan" => $item["keterangan"] ?? ""
                          ], JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'
                          title="Edit Rekening / Anggota">
                    <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M11 5H6a2 2 0 00-2 2v11a2 2 0 002 2h11a2 2 0 002-2v-5m-1.414-9.414a2 2 0 112.828 2.828L11.828 15H9v-2.828l8.586-8.586z"/></svg>
                  </button>

                  <?php if ($item['status'] !== 'selesai' && $item['status'] !== 'batal'): ?>
                    <button type="button" class="btn btn-secondary btn-icon" style="color: #b45309; background: #fef3c7; border-color: #fcd34d;" 
                            onclick="event.stopPropagation(); bukaModalPengembalian(<?= (int)$item['id'] ?>)" title="Pengembalian Simpanan">
                      <svg fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h10a8 8 0 018 8v2M3 10l6 6m-6-6l6-6"/></svg>
                    </button>
                  <?php endif; ?>
                </div>
              </td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
          <tr id="spRekFilterEmptyRow" style="display: none;">
            <td colspan="<?= $canEditSp ? 10 : 9 ?>" style="text-align:center; padding:28px; color:var(--text-subtle);">Tidak ada rekening yang cocok dengan filter / pencarian.</td>
          </tr>
        <?php endif; ?>
      </tbody>
      <?php if (!empty($listSp)): ?>
      <tfoot>
        <tr style="background: #f8fafc; font-weight: 800; border-top: 2px solid #cbd5e1;">
          <td colspan="6" style="text-align: right; color: var(--secondary); padding: 8px 6px !important;">
            TOTAL JASA SIMPANAN PENDIDIKAN TAHUN BUKU <?= $tahunBukuAktif ?>
          </td>
          <td class="table-amount" style="color: #b45309; white-space: nowrap; padding: 8px 6px !important;">
            <?= nominal($totalJasaTahunBuku) ?>
          </td>
          <td colspan="<?= $canEditSp ? 3 : 2 ?>"></td>
        </tr>
      </tfoot>
      <?php endif; ?>
    </table>
  </div>
</div>

<!-- Riwayat Setoran Simpanan Pendidikan Masuk -->
<div class="card no-print" id="cardRiwayatSetoranSp">
  <div class="pot-header-bar">
    <div class="pot-header-left">
      <div>
        <h3 style="margin: 0; font-weight: 800; font-size: 1rem;">Riwayat Setoran Simpanan Pendidikan</h3>
        <p style="margin: 2px 0 0 0; font-size: 0.76rem; color: var(--text-muted);">
          Menampilkan <strong id="spSetorVisibleCount"><?= count($listSetoran) ?></strong><span id="spSetorTotalSuffix"></span> transaksi (<?= htmlspecialchars($setorFilterLabel) ?>)
        </p>
      </div>
      <div class="pot-header-actions">
        <input type="text" id="spSetorQuickSearch" class="form-control" style="width: 220px; height: 32px; padding: 4px 10px; font-size: 0.8rem;" placeholder="Cari bukti / nama / keterangan...">
      </div>
    </div>

    <form method="GET" action="simpanan_pendidikan.php#cardRiwayatSetoranSp" id="formSpSetorFilter" style="margin: 0; flex-shrink: 0;">
      <input type="hidden" name="setor_bulan" id="hidSpSetorFilterBulan" value="<?= htmlspecialchars(implode(',', $setorBulanArr)) ?>">
      <div class="pot-filter-grid">
        <div>
          <div class="pot-filter-group-title">Bulan</div>
          <div class="pot-pill-grid-6">
            <?php for ($m = 1; $m <= 12; $m++):
              $isBlnOn = in_array($m, $setorBulanArr, true);
            ?>
              <button type="button" class="pot-pill-btn <?= $isBlnOn ? 'active' : '' ?>" onclick="toggleSpFilterBulan('hidSpSetorFilterBulan', <?= $m ?>, this)">
                <?= $bulanShortMap[$m] ?>
              </button>
            <?php endfor; ?>
          </div>
        </div>
        <div>
          <div class="pot-filter-group-title">Tahun</div>
          <div class="pot-pill-col">
            <select name="setor_tahun" class="form-select" style="min-width: 88px; height: 26px; font-size: 0.76rem; padding: 2px 24px 2px 8px; border-radius: 6px; font-weight: 600;">
              <option value="semua" <?= $setorTahun === 'semua' ? 'selected' : '' ?>>Semua</option>
              <?php foreach (array_keys($availYearsSetor) as $ys): ?>
                <option value="<?= (int)$ys ?>" <?= ($setorTahun === (int)$ys) ? 'selected' : '' ?>><?= (int)$ys ?></option>
              <?php endforeach; ?>
            </select>
            <button type="submit" class="pot-pill-btn" style="color: #ffffff; border-color: #059669; background: #059669; font-weight: 700;">Oke</button>
          </div>
        </div>
      </div>
    </form>
  </div>

  <div class="table-freeze-container" id="spSetorFreezeContainer">
    <table class="table table-cv" id="tableSetoranPendidikan">
      <thead>
        <tr>
          <th class="th-excel-filter" data-excel-col="tgl_bayar" data-excel-label="Tanggal Bayar" style="white-space: nowrap;">
            <div class="th-excel-wrap"><span>Tanggal Bayar</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="no_rekening" data-excel-label="No. Rekening" style="white-space: nowrap;">
            <div class="th-excel-wrap"><span>No. Rekening</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="nama" data-excel-label="Nama Anggota">
            <div class="th-excel-wrap"><span>Nama Anggota</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="setoran_ke" data-excel-label="Setoran Ke" style="white-space: nowrap;">
            <div class="th-excel-wrap"><span>Setoran Ke</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="nominal" data-excel-label="Nominal Setoran" style="text-align: right; white-space: nowrap;">
            <div class="th-excel-wrap right"><span>Nominal Setoran</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="keterangan" data-excel-label="Keterangan">
            <div class="th-excel-wrap"><span>Keterangan</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg class="excel-th-icon" width="10" height="10" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th>Petugas</th>
          <?php if ($canEditSp): ?>
          <th style="text-align: center; width: 72px;">Aksi</th>
          <?php endif; ?>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($listSetoran)): ?>
          <tr><td colspan="<?= $canEditSp ? 8 : 7 ?>" style="text-align:center; padding: 32px; color: var(--text-subtle);">Belum ada riwayat setoran simpanan pendidikan.</td></tr>
        <?php else: ?>
          <tr id="spSetorFilterEmptyRow" style="display: none;">
            <td colspan="<?= $canEditSp ? 8 : 7 ?>" style="text-align:center; padding:28px; color:var(--text-subtle);">Tidak ada setoran yang cocok dengan filter / pencarian.</td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL: PENDAFTARAN ANGGOTA SIMPANAN PENDIDIKAN BARU                       -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="modalDaftarPeserta">
  <div class="modal-card" style="max-width: 680px;">
    <div class="modal-header">
      <div>
        <h3 style="margin: 0;">Pendaftaran Simpanan Pendidikan Baru</h3>
        <p style="margin: 2px 0 0 0; font-size: 0.82rem; color: var(--text-muted);">
          Khusus anggota terdaftar &bull; Setoran wajib bulanan terikat matriks resmi
        </p>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalDaftarPeserta')">&times;</button>
    </div>

    <form action="simpanan_pendidikan.php" method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="daftar_peserta">

      <div class="modal-body">
        <!-- Searchable Anggota Selector -->
        <div class="form-group">
          <label class="form-label">Pilih Anggota *</label>
          <input type="hidden" name="anggota_id" id="hidden_sp_anggota_id" required>

          <div class="searchable-dropdown" id="spAnggotaDropdown" style="position: relative;">
            <div class="dropdown-trigger form-control" id="spAnggotaTrigger" style="display: flex; justify-content: space-between; align-items: center; cursor: pointer; background: #fff;">
              <span id="spAnggotaSelectedText" style="color: var(--text-muted);">-- Cari / Pilih Anggota --</span>
              <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
            </div>

            <div class="dropdown-menu-custom" id="spAnggotaMenu" style="display: none; position: absolute; top: 100%; left: 0; right: 0; background: #fff; border: 1px solid var(--border-color); border-radius: 8px; box-shadow: var(--shadow-lg); z-index: 1050; margin-top: 4px; max-height: 280px; overflow-y: auto;">
              <div style="padding: 8px; border-bottom: 1px solid var(--border-color); position: sticky; top: 0; background: #fff;">
                <input type="text" id="spAnggotaSearch" class="form-control" placeholder="Ketik nama atau No. Anggota..." style="font-size: 0.85rem; padding: 6px 10px;">
              </div>
              <div id="spAnggotaList">
                <?php foreach ($listAnggota as $a): ?>
                  <div class="dropdown-item-custom sp-anggota-opt" 
                       data-id="<?= $a['id'] ?>" 
                       data-nama="<?= htmlspecialchars($a['nama']) ?>" 
                       data-no="<?= htmlspecialchars($a['no_anggota']) ?>"
                       style="padding: 9px 12px; cursor: pointer; border-bottom: 1px solid #f1f5f9; transition: background 0.15s ease;">
                    <div style="font-weight: 600; color: var(--text-main); font-size: 0.9rem;"><?= htmlspecialchars($a['nama']) ?></div>
                    <div style="font-size: 0.78rem; color: var(--text-muted); display: flex; gap: 8px;">
                      <span>No: <strong><?= htmlspecialchars($a['no_anggota']) ?></strong></span>
                      <span>&bull;</span>
                      <span><?= htmlspecialchars($a['pekerjaan'] ?? 'Anggota') ?></span>
                    </div>
                  </div>
                <?php endforeach; ?>
                <div id="spAnggotaEmpty" style="display: none; padding: 16px; text-align: center; color: var(--text-muted); font-size: 0.82rem;">
                  Tidak ada anggota yang cocok dengan pencarian.
                </div>
              </div>
            </div>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Target Dana yang Diterima *</label>
            <select name="target_dana" id="formDaftarTarget" class="form-select" onchange="updateDaftarKalkulasi()" required style="font-weight: 700; color: #047857;">
              <?php foreach ($matriks as $target => $v): ?>
                <option value="<?= $target ?>" <?= ($presetTarget == $target || (!$presetTarget && $target == 10000000)) ? 'selected' : '' ?>>
                  <?= rupiah($target) ?>
                </option>
              <?php endforeach; ?>
            </select>
          </div>

          <div class="form-col form-group">
            <label class="form-label">Jangka Waktu (Tenor) *</label>
            <select name="tenor_bulan" id="formDaftarTenor" class="form-select" onchange="updateDaftarKalkulasi()" required style="font-weight: 700;">
              <option value="12" <?= $presetTenor == 12 ? 'selected' : '' ?>>1 Tahun (12 Bulan)</option>
              <option value="24" <?= $presetTenor == 24 ? 'selected' : '' ?>>2 Tahun (24 Bulan)</option>
              <option value="36" <?= ($presetTenor == 36 || (!$presetTenor && 36)) ? 'selected' : '' ?>>3 Tahun (36 Bulan)</option>
              <option value="48" <?= $presetTenor == 48 ? 'selected' : '' ?>>4 Tahun (48 Bulan)</option>
              <option value="60" <?= $presetTenor == 60 ? 'selected' : '' ?>>5 Tahun (60 Bulan)</option>
              <option value="72" <?= $presetTenor == 72 ? 'selected' : '' ?>>6 Tahun (72 Bulan)</option>
            </select>
          </div>
        </div>

        <!-- Rincian Setoran Bulanan Otomatis -->
        <div style="background: #f0fdf4; border: 1px solid #bbf7d0; border-radius: 8px; padding: 14px 16px; margin-bottom: 16px;">
          <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 8px;">
            <span style="font-size: 0.85rem; font-weight: 700; color: #166534;">Setoran Wajib Bulanan (Resmi):</span>
            <span id="daftarSetoranPreview" style="font-size: 1.25rem; font-weight: 800; color: #047857;">Rp 0 / bln</span>
          </div>
          <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 8px; font-size: 0.8rem; color: #15803d; border-top: 1px dashed #bbf7d0; padding-top: 8px;">
            <div>Total Simpanan Disetor: <strong id="daftarTotalDisetor">Rp 0</strong></div>
            <div style="text-align: right;">Keuntungan/Bonus: <strong id="daftarKeuntungan" style="color: #1d4ed8;">Rp 0</strong></div>
          </div>
        </div>

        <div class="form-row">
          <!-- Tanggal Mulai dd/mm/yyyy -->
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
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalDaftarPeserta')">Batal</button>
        <button type="submit" class="btn btn-primary">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
          Daftarkan Peserta
        </button>
      </div>
    </form>
  </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL: INPUT SETORAN SIMPANAN PENDIDIKAN (Identik Laporan Kas SP)          -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="modalInputSetoran">
  <div class="modal-card" style="max-width: 580px;">
    <div class="modal-header">
      <div>
        <h3 style="margin: 0;">Form Setoran Simpanan Pendidikan</h3>
        <p style="margin: 2px 0 0 0; font-size: 0.82rem; color: var(--text-muted);">
          Pencatatan setoran bulanan anggota untuk simpanan pendidikan
        </p>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalInputSetoran')">&times;</button>
    </div>

    <form action="simpanan_pendidikan.php" method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="bayar_setoran">

      <div class="modal-body">
        <div class="form-group" style="position: relative;">
          <label class="form-label">Pilih Rekening Simpanan Pendidikan *</label>
          <input type="hidden" name="simpanan_pendidikan_id" id="selectRekeningSp" required>
          <div id="spSetorTrigger" class="form-control" style="cursor: pointer; display: flex; align-items: center; justify-content: space-between; min-height: 42px; padding: 8px 12px; background: #fff; user-select: none;">
            <span id="spSetorTriggerText" style="color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis;">-- Pilih Rekening Anggota --</span>
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="color: var(--text-muted); flex-shrink: 0; margin-left: 8px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
          </div>
          <div id="spSetorMenu" style="display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1px solid var(--border-color); border-radius: var(--radius-sm); box-shadow: 0 10px 25px -5px rgba(0,0,0,0.12); z-index: 1050; overflow: hidden;">
            <div style="padding: 10px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
              <div style="position: relative; display: flex; align-items: center;">
                <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="position: absolute; left: 10px; color: var(--text-muted); pointer-events: none;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                <input type="text" id="spSetorSearch" class="form-control form-control-sm" placeholder="Ketik no. rekening atau nama anggota..." style="padding-left: 32px; font-size: 0.84rem;" autocomplete="off">
              </div>
            </div>
            <div id="spSetorList" style="max-height: 230px; overflow-y: auto;">
              <div class="sp-setor-opt" data-id="" data-text="" style="padding: 10px 14px; cursor: pointer; color: var(--text-muted); font-size: 0.85rem; border-bottom: 1px solid #f1f5f9;">-- Batalkan Pilihan --</div>
              <?php foreach ($listSp as $sp):
                if (!in_array($sp['status'], ['aktif', 'lunas'], true)) continue;
                $sKey = strtolower($sp['no_rekening'] . ' ' . $sp['nama_anggota'] . ' ' . $sp['no_anggota']);
                $isKomplit = ($sp['status'] === 'lunas') || ((int)$sp['total_setoran_kali'] >= (int)$sp['tenor_bulan']);
              ?>
                <div class="sp-setor-opt"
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
              <div id="spSetorEmpty" class="is-empty-notice" style="display: none; padding: 16px; text-align: center; color: var(--text-muted); font-size: 0.82rem;">Tidak ada rekening aktif yang cocok.</div>
            </div>
          </div>
        </div>

        <div id="boxInfoRekening" style="display: none; background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 8px; padding: 12px 14px; margin-bottom: 16px; font-size: 0.85rem;">
          <div style="display: flex; justify-content: space-between; margin-bottom: 4px;">
            <span style="color: #1e40af;">Target Dana: <strong id="infoSpTarget">Rp 0</strong></span>
            <span style="color: #1e40af;">Tenor: <strong id="infoSpTenor">0 Bulan</strong></span>
          </div>
          <div style="color: #1e3a8a;">
            Pembayaran untuk: <strong id="infoSpBulanKe" style="color: #047857;">Bulan ke-X</strong>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Nominal Setoran / Penarikan (Rp) *</label>
            <input type="text" name="nominal" id="inputSetoranNominal" class="form-control" placeholder="Contoh: Rp 248.700 atau -Rp 1.200.000" oninput="formatRupiahSignedSp(this)" required style="font-weight: 700; color: #047857;">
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
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalInputSetoran')">Batal</button>
        <button type="submit" class="btn btn-primary">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
          Proses Setoran
        </button>
      </div>
    </form>
  </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL: DETAIL / KARTU RIWAYAT SIMPANAN PENDIDIKAN                          -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="modalDetailSp">
  <div class="modal-card" style="max-width: 780px;">
    <div class="modal-header">
      <div>
        <h3 id="detTitleRekening" style="margin: 0;">Kartu Simpanan Pendidikan</h3>
        <p style="margin: 2px 0 0 0; font-size: 0.82rem; color: var(--text-muted);" id="detSubtitleAnggota">
          Informasi buku rekening tabungan berjangka pendidikan anggota
        </p>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalDetailSp')">&times;</button>
    </div>

    <div class="modal-body" id="detContentBody">
      <div style="text-align: center; padding: 24px;">Memuat data...</div>
    </div>

    <div class="modal-footer">
      <button type="button" class="btn btn-secondary" onclick="closeModal('modalDetailSp')">Tutup</button>
      <button type="button" class="btn btn-primary" onclick="window.print()">
        <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
        Cetak
      </button>
    </div>
  </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL: PENGEMBALIAN SIMPANAN PENDIDIKAN                                    -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="modalPengembalianSp">
  <div class="modal-card" style="max-width: 500px;">
    <div class="modal-header">
      <div>
        <h3 style="margin: 0;">Pengembalian Simpanan Pendidikan</h3>
        <p style="margin: 2px 0 0 0; font-size: 0.82rem; color: var(--text-muted);">Pencatatan pencairan / pengembalian dana ke anggota (masuk Laporan Kas SP &amp; Neraca)</p>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalPengembalianSp')">&times;</button>
    </div>

    <form action="simpanan_pendidikan.php" method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="pengembalian_simpanan">
      <input type="hidden" name="id" id="pengembalianSpId">

      <div class="modal-body">
        <div style="background: #fef3c7; border: 1px solid #fcd34d; border-radius: 8px; padding: 12px 14px; margin-bottom: 16px; font-size: 0.86rem;">
          <div style="font-weight: 700; color: #92400e;" id="pengembalianSpInfo">-</div>
          <div style="color: #78350f; margin-top: 4px;">
            Target Simpanan: <strong id="pengembalianSpTarget">Rp 0</strong> &bull;
            Terkumpul: <strong id="pengembalianSpTerkumpul">Rp 0</strong>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Nominal Dikembalikan (Rp) *</label>
            <input type="text" name="nominal" id="pengembalianSpNominal" class="form-control" oninput="formatRupiahInput(this)" required style="font-weight: 800; color: #b45309;">
            <small class="form-text text-muted">Default sesuai target simpanan, dapat diubah manual.</small>
          </div>
          <div class="form-col form-group">
            <label class="form-label">Tanggal Pengembalian *</label>
            <div class="input-date-dmy" style="position: relative; display: flex; align-items: center;">
              <input type="text" name="tanggal_kembali" class="form-control date-dmy-input" value="<?= date('d/m/Y') ?>" placeholder="dd/mm/yyyy" maxlength="10" oninput="formatDmyInput(this)" required style="padding-right: 40px; font-weight: 600;">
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
          <input type="hidden" name="catatan" value="">
        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalPengembalianSp')">Batal</button>
        <button type="submit" class="btn btn-primary" style="background: #d97706; border-color: #d97706;">Konfirmasi Pengembalian</button>
      </div>
    </form>
  </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL: EDIT REKENING SIMPANAN PENDIDIKAN                                   -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="modalEditRekeningSp">
  <div class="modal-card" style="max-width: 640px;">
    <div class="modal-header">
      <div>
        <h3 style="margin: 0;">Edit Rekening Simpanan Pendidikan</h3>
        <small id="edit_sp_rek_badge" style="color: var(--primary); font-weight: 700;">-</small>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalEditRekeningSp')">&times;</button>
    </div>
    <form action="simpanan_pendidikan.php" method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="edit_peserta">
      <input type="hidden" name="sp_id" id="edit_sp_id">
      <input type="hidden" name="anggota_id" id="edit_sp_anggota_id" required>
      <div class="modal-body">
        <div class="form-group" style="position: relative;">
          <label class="form-label">Pilih / Ubah Anggota Pemilik Rekening *</label>
          <div id="editSpAnggotaTrigger" class="form-control" style="cursor: pointer; display: flex; justify-content: space-between; align-items: center; background: #fff;">
            <span id="editSpAnggotaTriggerText" style="font-weight: 600; color: var(--secondary);">-- Pilih Anggota --</span>
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
          </div>
          <div id="editSpAnggotaMenu" style="display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1px solid var(--border-color); border-radius: 8px; box-shadow: var(--shadow-lg); z-index: 1050; overflow: hidden;">
            <div style="padding: 8px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
              <input type="text" id="editSpAnggotaSearch" class="form-control form-control-sm" placeholder="Ketik nama atau No. Anggota..." autocomplete="off">
            </div>
            <div id="editSpAnggotaList" style="max-height: 220px; overflow-y: auto;">
              <?php foreach ($semuaAnggotaSp as $a):
                $sKey = strtolower($a['no_anggota'] . ' ' . $a['nama']);
              ?>
                <div class="edit-sp-anggota-opt" data-id="<?= $a['id'] ?>" data-nama="<?= htmlspecialchars($a['nama']) ?>" data-no="<?= htmlspecialchars($a['no_anggota']) ?>" data-text="<?= htmlspecialchars($sKey) ?>" style="padding: 9px 12px; cursor: pointer; border-bottom: 1px solid #f1f5f9;">
                  <div style="font-weight: 700; color: var(--secondary); font-size: 0.88rem;"><?= htmlspecialchars($a['nama']) ?></div>
                  <div style="font-size: 0.76rem; color: var(--text-muted);">No: <strong style="color: var(--primary);"><?= htmlspecialchars($a['no_anggota']) ?></strong></div>
                </div>
              <?php endforeach; ?>
              <div id="editSpAnggotaEmpty" class="is-empty-notice" style="display: none; padding: 14px; text-align: center; color: var(--text-muted); font-size: 0.82rem;">Tidak ada anggota yang cocok.</div>
            </div>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Target Dana yang Diterima *</label>
            <select name="target_dana" id="edit_sp_target" class="form-select" required style="font-weight: 700; color: #047857;">
              <?php foreach ($matriks as $target => $v): ?>
                <option value="<?= $target ?>"><?= rupiah($target) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div class="form-col form-group">
            <label class="form-label">Jangka Waktu (Tenor) *</label>
            <select name="tenor_bulan" id="edit_sp_tenor" class="form-select" required style="font-weight: 700;">
              <option value="12">1 Tahun (12 Bulan)</option>
              <option value="24">2 Tahun (24 Bulan)</option>
              <option value="36">3 Tahun (36 Bulan)</option>
              <option value="48">4 Tahun (48 Bulan)</option>
              <option value="60">5 Tahun (60 Bulan)</option>
              <option value="72">6 Tahun (72 Bulan)</option>
            </select>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Tanggal Mulai Simpanan *</label>
            <div class="input-date-dmy" style="position: relative; display: flex; align-items: center;">
              <input type="text" name="tanggal_mulai" id="edit_sp_tgl_mulai" class="form-control date-dmy-input" placeholder="dd/mm/yyyy" maxlength="10" oninput="formatDmyInput(this)" required style="padding-right: 40px; font-weight: 600;">
              <button type="button" class="btn-date-picker" tabindex="-1" onclick="triggerDatePicker(this)" style="position: absolute; right: 4px; background: none; border: none; padding: 6px 8px; cursor: pointer; color: var(--text-muted); display: flex; align-items: center;" title="Buka Kalender">
                <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
              </button>
              <input type="date" id="edit_sp_tgl_mulai_native" class="native-date-hidden" tabindex="-1" onchange="syncNativeToDmy(this)" style="position: absolute; right: 0; bottom: 0; width: 0; height: 0; opacity: 0; border: none; pointer-events: none;">
            </div>
          </div>
          <div class="form-col form-group">
            <label class="form-label">Status Rekening *</label>
            <select name="status" id="edit_sp_status" class="form-select" required>
              <option value="aktif">Aktif (Masih Berjalan)</option>
              <option value="lunas">Lunas (Belum Diambil)</option>
              <option value="selesai">Selesai (Sudah Diambil)</option>
              <option value="batal">Batal</option>
            </select>
          </div>
        </div>

        <div class="form-group">
          <label class="form-label">Keterangan</label>
          <input type="text" name="keterangan" id="edit_sp_keterangan" class="form-control" placeholder="Masukkan keterangan...">
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalEditRekeningSp')">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Perubahan</button>
      </div>
    </form>
  </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL: EDIT SETORAN SIMPANAN PENDIDIKAN                                    -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="modalEditSetoranSp">
  <div class="modal-card" style="max-width: 580px;">
    <div class="modal-header">
      <h3 style="margin: 0;">Edit Setoran Simpanan Pendidikan</h3>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalEditSetoranSp')">&times;</button>
    </div>
    <form action="simpanan_pendidikan.php" method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="edit_setoran">
      <input type="hidden" name="setoran_id" id="edit_setor_sp_id">
      <input type="hidden" name="simpanan_pendidikan_id" id="edit_setor_sp_rek_id" required>
      <div class="modal-body">
        <div class="form-group" style="position: relative;">
          <label class="form-label">Pilih / Ubah Rekening Simpanan Pendidikan *</label>
          <div id="editSetorRekTrigger" class="form-control" style="cursor: pointer; display: flex; justify-content: space-between; align-items: center; background: #fff;">
            <span id="editSetorRekTriggerText" style="font-weight: 600; color: var(--secondary);">-- Pilih Rekening --</span>
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
          </div>
          <div id="editSetorRekMenu" style="display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1px solid var(--border-color); border-radius: 8px; box-shadow: var(--shadow-lg); z-index: 1050; overflow: hidden;">
            <div style="padding: 8px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
              <input type="text" id="editSetorRekSearch" class="form-control form-control-sm" placeholder="Ketik no. rekening atau nama anggota..." autocomplete="off">
            </div>
            <div id="editSetorRekList" style="max-height: 220px; overflow-y: auto;">
              <?php foreach ($listSp as $sp):
                $sKey = strtolower($sp['no_rekening'] . ' ' . $sp['nama_anggota'] . ' ' . $sp['no_anggota']);
              ?>
                <div class="edit-setor-rek-opt" data-id="<?= $sp['id'] ?>" data-rekening="<?= htmlspecialchars($sp['no_rekening']) ?>" data-nama="<?= htmlspecialchars($sp['nama_anggota']) ?>" data-text="<?= htmlspecialchars($sKey) ?>" style="padding: 9px 12px; cursor: pointer; border-bottom: 1px solid #f1f5f9;">
                  <div style="font-weight: 700; color: var(--secondary); font-size: 0.88rem;"><?= htmlspecialchars($sp['no_rekening']) ?> - <?= htmlspecialchars($sp['nama_anggota']) ?></div>
                  <div style="font-size: 0.75rem; color: var(--text-muted);">No. Angg: <?= htmlspecialchars($sp['no_anggota']) ?> &bull; Setoran: <?= rupiah($sp['setoran_bulanan']) ?>/bln</div>
                </div>
              <?php endforeach; ?>
              <div id="editSetorRekEmpty" class="is-empty-notice" style="display: none; padding: 14px; text-align: center; color: var(--text-muted); font-size: 0.82rem;">Tidak ada rekening yang cocok.</div>
            </div>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Setoran Ke- *</label>
            <input type="number" name="setoran_ke" id="edit_setor_sp_ke" class="form-control" min="1" max="120" required style="font-weight: 700;">
          </div>
          <div class="form-col form-group">
            <label class="form-label">Nominal Setoran (Rp) *</label>
            <input type="text" name="nominal" id="edit_setor_sp_nominal" class="form-control" oninput="formatRupiahInput(this)" required style="font-weight: 700; color: #047857;">
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Tanggal Bayar *</label>
            <div class="input-date-dmy" style="position: relative; display: flex; align-items: center;">
              <input type="text" name="tanggal_bayar" id="edit_setor_sp_tgl" class="form-control date-dmy-input" placeholder="dd/mm/yyyy" maxlength="10" oninput="formatDmyInput(this)" required style="padding-right: 40px; font-weight: 600;">
              <button type="button" class="btn-date-picker" tabindex="-1" onclick="triggerDatePicker(this)" style="position: absolute; right: 4px; background: none; border: none; padding: 6px 8px; cursor: pointer; color: var(--text-muted); display: flex; align-items: center;" title="Buka Kalender">
                <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
              </button>
              <input type="date" id="edit_setor_sp_native" class="native-date-hidden" tabindex="-1" onchange="syncNativeToDmy(this)" style="position: absolute; right: 0; bottom: 0; width: 0; height: 0; opacity: 0; border: none; pointer-events: none;">
            </div>
          </div>
          <div class="form-col form-group">
            <label class="form-label">Keterangan</label>
            <input type="text" name="keterangan" id="edit_setor_sp_ket" class="form-control" placeholder="Masukkan keterangan...">
            <input type="hidden" name="catatan" id="edit_setor_sp_catatan" value="">
          </div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalEditSetoranSp')">Batal</button>
        <button type="submit" class="btn btn-primary">Simpan Perubahan</button>
      </div>
    </form>
  </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL: KONFIRMASI HAPUS SETORAN                                            -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="modalHapusSetoranSp">
  <div class="modal-card" style="max-width: 440px;">
    <div class="modal-header">
      <h3 style="color: #dc2626; margin: 0;">Hapus Transaksi Setoran</h3>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalHapusSetoranSp')">&times;</button>
    </div>

    <form action="simpanan_pendidikan.php" method="POST">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="hapus_setoran">
      <input type="hidden" name="setoran_id" id="hapusSetoranId">

      <div class="modal-body">
        <p style="font-size: 0.9rem; color: var(--text-main); margin-bottom: 12px;">
          Apakah Anda yakin ingin membatalkan dan menghapus setoran sebesar <strong id="hapusSetoranNominal">Rp 0</strong> untuk rekening <strong id="hapusSetoranRekening">-</strong>?
        </p>
        <div style="font-size: 0.8rem; color: #dc2626; background: #fee2e2; padding: 10px; border-radius: 6px;">
          Perhatian: Tindakan ini akan mengurangi akumulasi saldo simpanan pada rekening terkait.
        </div>
      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalHapusSetoranSp')">Batal</button>
        <button type="submit" class="btn btn-danger" style="background: #dc2626; border-color: #dc2626; color: #fff;">Konfirmasi Hapus</button>
      </div>
    </form>
  </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL: LIHAT TABEL MATRIKS & SIMULASI CEPAT                                -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="modalLihatMatriks">
  <div class="modal-card" style="max-width: 960px; max-height: 92vh;">
    <div class="modal-header">
      <div>
        <h3 style="margin: 0; color: #1e40af; display: flex; align-items: center; gap: 8px;">
          <svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M3 10h18M3 14h18m-9-4v8m-7 4h14a2 2 0 002-2V6a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
          Tabel Matriks Resmi & Simulasi Simpanan Pendidikan
        </h3>
        <p style="margin: 2px 0 0 0; font-size: 0.82rem; color: var(--text-muted);">
          16 Pilihan Target Dana (1jt s/d 50jt) &bull; Tenor 1 s/d 6 Tahun (12 s/d 72 Bulan)
        </p>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalLihatMatriks')">&times;</button>
    </div>

    <div class="modal-body" style="padding: 16px;">
      <!-- Quick Simulator Inside Modal -->
      <div style="background: #eff6ff; border: 1px solid #bfdbfe; border-radius: 8px; padding: 14px; margin-bottom: 16px;">
        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(190px, 1fr)); gap: 12px; align-items: end;">
          <div>
            <label style="font-size: 0.8rem; font-weight: 700; color: #1e3a8a; display: block; margin-bottom: 4px;">Pilih Target Dana:</label>
            <select id="modalSimTarget" class="form-select" onchange="modalHitungSimulasi()" style="font-weight: 700; padding: 6px 10px; font-size: 0.88rem;">
              <?php foreach ($matriks as $target => $v): ?>
                <option value="<?= $target ?>" <?= $target == 10000000 ? 'selected' : '' ?>><?= rupiah($target) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div>
            <label style="font-size: 0.8rem; font-weight: 700; color: #1e3a8a; display: block; margin-bottom: 4px;">Pilih Tenor:</label>
            <select id="modalSimTenor" class="form-select" onchange="modalHitungSimulasi()" style="font-weight: 700; padding: 6px 10px; font-size: 0.88rem;">
              <option value="12">1 Tahun (12 Bulan)</option>
              <option value="24">2 Tahun (24 Bulan)</option>
              <option value="36" selected>3 Tahun (36 Bulan)</option>
              <option value="48">4 Tahun (48 Bulan)</option>
              <option value="60">5 Tahun (60 Bulan)</option>
              <option value="72">6 Tahun (72 Bulan)</option>
            </select>
          </div>
          <div>
            <label style="font-size: 0.8rem; font-weight: 700; color: #1e3a8a; display: block; margin-bottom: 4px;">Setoran Bulanan:</label>
            <div id="modalSimSetoran" style="font-size: 1.15rem; font-weight: 800; color: #047857; background: #fff; padding: 6px 12px; border-radius: 6px; border: 1px solid #a7f3d0;">
              Rp 248.700 / bln
            </div>
          </div>
          <div>
            <button type="button" class="btn btn-primary" onclick="modalPilihPaketIni()" style="width: 100%; padding: 8px 12px; font-size: 0.84rem;">
              Gunakan Paket Ini &rarr;
            </button>
          </div>
        </div>
      </div>

      <!-- Matrix Table Scrollable -->
      <div class="table-freeze-container" style="max-height: 520px;">
        <table class="matrix-table" style="width: 100%; border-collapse: separate; border-spacing: 0; font-family: 'Plus Jakarta Sans', sans-serif;">
          <thead>
            <tr style="background-color: #f8fafc;">
              <th style="border: 1.5px solid #0f172a; padding: 8px 12px; font-size: 0.9rem; font-weight: 800; text-align: left; position: sticky; top: 0; z-index: 25; background-color: #f8fafc;">Tahun</th>
              <?php foreach ($kolomTenor as $col): ?>
                <th style="border: 1.5px solid #0f172a; padding: 8px 12px; font-size: 0.95rem; font-weight: 800; text-align: right; position: sticky; top: 0; z-index: 25; background-color: #f8fafc;"><?= $col['tahun'] ?></th>
              <?php endforeach; ?>
            </tr>
            <tr style="background-color: #f1f5f9;">
              <th style="border: 1.5px solid #0f172a; padding: 8px 12px; font-size: 0.9rem; font-weight: 800; text-align: left; position: sticky; top: 38px; z-index: 25; background-color: #f1f5f9;">Bulan</th>
              <?php foreach ($kolomTenor as $col): ?>
                <th style="border: 1.5px solid #0f172a; padding: 8px 12px; font-size: 0.95rem; font-weight: 800; text-align: right; position: sticky; top: 38px; z-index: 25; background-color: #f1f5f9;"><?= $col['bulan'] ?></th>
              <?php endforeach; ?>
            </tr>
          </thead>
          <tbody>
            <?php foreach ($matriks as $target => $barisTenor): ?>
              <tr style="border: 1px solid #0f172a;">
                <td style="border: 1px solid #0f172a; padding: 7px 12px; font-weight: 800; font-size: 0.9rem; text-align: right; background: #fff;">
                  <?= number_format($target, 0, ',', '.') ?>
                </td>
                <?php foreach ($kolomTenor as $col): 
                  $tenorBulan = $col['bulan'];
                  $nominal = $barisTenor[$tenorBulan] ?? 0;
                ?>
                  <td class="modal-matrix-cell" 
                      data-target="<?= $target ?>" 
                      data-tenor="<?= $tenorBulan ?>" 
                      onclick="modalPilihCell(<?= $target ?>, <?= $tenorBulan ?>)"
                      style="border: 1px solid #0f172a; padding: 7px 12px; font-size: 0.88rem; text-align: right; font-weight: 600; cursor: pointer;">
                    <?= number_format($nominal, 0, ',', '.') ?>
                  </td>
                <?php endforeach; ?>
              </tr>
            <?php endforeach; ?>
          </tbody>
        </table>
      </div>
    </div>

    <div class="modal-footer" style="justify-content: space-between;">
      <a href="simpanan_pendidikan_tabel.php" class="btn btn-secondary" style="color: #1e40af;">
        <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H6a2 2 0 00-2 2v10a2 2 0 002 2h10a2 2 0 002-2v-4M14 4h6m0 0v6m0-6L10 14"/></svg>
        Buka Halaman Penuh Matriks
      </a>
      <button type="button" class="btn btn-primary" onclick="closeModal('modalLihatMatriks')">Tutup</button>
    </div>
  </div>
</div>

<style>
.modal-matrix-cell:hover {
  background-color: #dbeafe !important;
  color: #1e40af !important;
  font-weight: 800 !important;
}
.modal-matrix-cell.active-cell {
  background-color: #bfdbfe !important;
  color: #1d4ed8 !important;
  font-weight: 800 !important;
  outline: 2px solid #2563eb;
}
</style>

<script>
// Immediate Safety Modal Helpers
if (typeof window.openModal !== 'function') {
  window.openModal = function (modalId) {
    const modal = document.getElementById(modalId);
    if (modal) {
      modal.classList.add('active');
      document.body.style.overflow = 'hidden';
    }
  };
}
if (typeof window.closeModal !== 'function') {
  window.closeModal = function (modalId) {
    const modal = document.getElementById(modalId);
    if (modal) {
      modal.classList.remove('active');
      document.body.style.overflow = '';
    }
  };
}

const matriksData = <?= json_encode($matriks) ?>;

function formatRpJs(num) {
  const n = Math.round(Number(num) || 0);
  return (n < 0 ? '-Rp ' : 'Rp ') + Math.abs(n).toLocaleString('id-ID');
}

// Update live estimation when selecting Target & Tenor in Pendaftaran Modal
function updateDaftarKalkulasi() {
  const target = parseInt(document.getElementById('formDaftarTarget').value) || 0;
  const tenor = parseInt(document.getElementById('formDaftarTenor').value) || 0;

  let setoran = 0;
  if (matriksData[target] && matriksData[target][tenor]) {
    setoran = matriksData[target][tenor];
  }

  const totalDisetor = setoran * tenor;
  const keuntungan = target - totalDisetor;

  document.getElementById('daftarSetoranPreview').innerText = formatRpJs(setoran) + ' / bln';
  document.getElementById('daftarTotalDisetor').innerText = formatRpJs(totalDisetor);
  
  if (keuntungan > 0) {
    const persen = ((keuntungan / totalDisetor) * 100).toFixed(2);
    document.getElementById('daftarKeuntungan').innerText = '+' + formatRpJs(keuntungan) + ' (' + persen + '%)';
  } else {
    document.getElementById('daftarKeuntungan').innerText = formatRpJs(0);
  }
}

function formatRupiahSignedSp(el) {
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

function pickSpSetorOption(opt) {
  const hid = document.getElementById('selectRekeningSp');
  const txt = document.getElementById('spSetorTriggerText');
  const boxInfo = document.getElementById('boxInfoRekening');
  const inputNominal = document.getElementById('inputSetoranNominal');
  const id = opt ? opt.getAttribute('data-id') : '';

  if (id) {
    hid.value = id;
    txt.innerHTML = '<strong>' + opt.getAttribute('data-rekening') + '</strong> - ' + opt.getAttribute('data-nama');
    txt.style.color = 'var(--secondary)';
    const target = parseFloat(opt.getAttribute('data-target')) || 0;
    const tenor = opt.getAttribute('data-tenor');
    const setoran = parseFloat(opt.getAttribute('data-setoran')) || 0;
    const setoranke = opt.getAttribute('data-setoranke');
    const isKomplit = opt.getAttribute('data-komplit') === '1';

    document.getElementById('infoSpTarget').innerText = formatRpJs(target);
    document.getElementById('infoSpTenor').innerText = tenor + ' Bulan';
    const blnEl = document.getElementById('infoSpBulanKe');
    if (isKomplit) {
      blnEl.innerText = 'Lunas — Pengembalian / Pengambilan Simpanan';
      blnEl.style.color = '#b45309';
      inputNominal.value = '-Rp ' + Math.round(target).toLocaleString('id-ID');
      inputNominal.style.color = '#dc2626';
    } else {
      blnEl.innerText = 'Bulan ke-' + setoranke + ' dari ' + tenor;
      blnEl.style.color = '#047857';
      inputNominal.value = formatRpJs(setoran);
      inputNominal.style.color = '#047857';
    }
    boxInfo.style.display = 'block';
  } else {
    hid.value = '';
    txt.textContent = '-- Pilih Rekening Anggota --';
    txt.style.color = 'var(--text-muted)';
    boxInfo.style.display = 'none';
    inputNominal.value = '';
  }
}

// Buka modal bayar langsung untuk rekening tertentu
function bukaModalBayarLangsung(spId) {
  const targetId = String(typeof spId === 'object' ? spId.id : spId);
  const opt = document.querySelector('#spSetorList .sp-setor-opt[data-id="' + targetId + '"]');
  if (opt) {
    document.querySelectorAll('#spSetorList .sp-setor-opt').forEach(o => o.classList.remove('is-selected'));
    opt.classList.add('is-selected');
    pickSpSetorOption(opt);
  }
  openModal('modalInputSetoran');
}

const spDetailsMap = <?= json_encode($spDetailsMap, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>;

function escHtmlSp(str) {
  return String(str ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
}

// Buka modal pengembalian simpanan
function bukaModalPengembalian(spId) {
  const sp = spDetailsMap[spId];
  if (!sp) return;
  document.getElementById('pengembalianSpId').value = sp.id;
  document.getElementById('pengembalianSpInfo').innerText = sp.no_rekening + ' - ' + sp.nama_anggota + ' (' + sp.no_anggota + ')';
  document.getElementById('pengembalianSpTarget').innerText = formatRpJs(sp.target_dana);
  document.getElementById('pengembalianSpTerkumpul').innerText = formatRpJs(sp.total_setoran_nominal);
  document.getElementById('pengembalianSpNominal').value = formatRpJs(sp.target_dana);
  openModal('modalPengembalianSp');
}

// Konfirmasi hapus setoran
function konfirmasiHapusSetoran(id, noRekening, nominal) {
  document.getElementById('hapusSetoranId').value = id;
  document.getElementById('hapusSetoranRekening').innerText = noRekening;
  document.getElementById('hapusSetoranNominal').innerText = nominal;
  openModal('modalHapusSetoranSp');
}

// Lihat Detail / Kartu Simpanan Pendidikan
function lihatDetailSp(spIdOrEl) {
  let sp = null;
  if (typeof spIdOrEl === 'number' || typeof spIdOrEl === 'string') {
    sp = spDetailsMap[spIdOrEl];
  } else if (typeof spIdOrEl === 'object' && spIdOrEl !== null) {
    sp = spIdOrEl.dataset && spIdOrEl.dataset.sp ? JSON.parse(spIdOrEl.dataset.sp) : spIdOrEl;
  }
  if (!sp) return;

  document.getElementById('detTitleRekening').innerText = 'Kartu Simpanan: ' + sp.no_rekening;
  document.getElementById('detSubtitleAnggota').innerText = sp.nama_anggota + ' (' + sp.no_anggota + ')';

  const body = document.getElementById('detContentBody');
  const persen = sp.tenor_bulan > 0 ? Math.min(100, Math.round((sp.total_setoran_kali / sp.tenor_bulan) * 100)) : 0;
  const sisaBulan = Math.max(0, sp.tenor_bulan - sp.total_setoran_kali);
  const totalRencanaDisetor = sp.setoran_bulanan * sp.tenor_bulan;
  const estimasiBonus = sp.target_dana - totalRencanaDisetor;

  const riwayat = Array.isArray(sp.riwayat_setoran) ? sp.riwayat_setoran : [];
  let riwayatRowsHtml = '';
  if (riwayat.length === 0) {
    riwayatRowsHtml = '<tr><td colspan="5" style="text-align:center; padding: 16px; color: var(--text-muted);">Belum ada riwayat pembayaran simpanan.</td></tr>';
  } else {
    riwayatRowsHtml = riwayat.map(r => {
      const isReturn = Number(r.nominal) < 0;
      const keLabel = isReturn ? '<span class="badge badge-warning">Pengembalian</span>' : '<span class="badge badge-info">Ke-' + r.setoran_ke + '</span>';
      const nomLabel = isReturn
        ? '<span style="color: #dc2626; font-weight: 700;">-' + formatRpJs(Math.abs(r.nominal)) + '</span>'
        : '<span style="color: #047857; font-weight: 700;">' + formatRpJs(r.nominal) + '</span>';
      return `
        <tr>
          <td>${escHtmlSp(r.tanggal_bayar)}</td>
          <td>${keLabel}</td>
          <td style="text-align: right;">${nomLabel}</td>
          <td><span class="badge badge-secondary">${escHtmlSp(r.keterangan)}</span>${r.catatan && r.catatan !== '-' ? '<div style="font-size:0.75rem; color:var(--text-muted);">' + escHtmlSp(r.catatan) + '</div>' : ''}</td>
          <td style="font-size: 0.8rem; color: var(--text-muted);">${escHtmlSp(r.petugas)}</td>
        </tr>
      `;
    }).join('');
  }

  body.innerHTML = `
    <div style="background: linear-gradient(135deg, #059669 0%, #047857 100%); color: #fff; padding: 20px; border-radius: 12px; margin-bottom: 20px;">
      <div style="display: flex; justify-content: space-between; align-items: start; margin-bottom: 12px; flex-wrap: wrap; gap: 10px;">
        <div>
          <span style="font-size: 0.75rem; text-transform: uppercase; letter-spacing: 1px; opacity: 0.85;">No. Rekening Simpanan</span>
          <h2 style="margin: 2px 0 0 0; font-size: 1.4rem; font-weight: 800;">${escHtmlSp(sp.no_rekening)}</h2>
        </div>
        <div style="text-align: right;">
          <span style="font-size: 0.75rem; text-transform: uppercase; letter-spacing: 1px; opacity: 0.85;">Target Dana Diterima</span>
          <h2 style="margin: 2px 0 0 0; font-size: 1.4rem; font-weight: 800; color: #a7f3d0;">${formatRpJs(sp.target_dana)}</h2>
        </div>
      </div>

      <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(130px, 1fr)); gap: 12px; padding-top: 12px; border-top: 1px solid rgba(255,255,255,0.2); font-size: 0.85rem;">
        <div>
          <div style="opacity: 0.8; font-size: 0.75rem;">Nama Anggota:</div>
          <strong>${escHtmlSp(sp.nama_anggota)}</strong>
        </div>
        <div>
          <div style="opacity: 0.8; font-size: 0.75rem;">Setoran Bulanan:</div>
          <strong>${formatRpJs(sp.setoran_bulanan)} / bln</strong>
        </div>
        <div>
          <div style="opacity: 0.8; font-size: 0.75rem;">Tenor:</div>
          <strong>${sp.tenor_bulan} Bulan (${Math.round(sp.tenor_bulan/12)} Thn)</strong>
        </div>
        <div>
          <div style="opacity: 0.8; font-size: 0.75rem;">Jatuh Tempo:</div>
          <strong>${escHtmlSp(sp.tanggal_jatuh_tempo_dmy || sp.tanggal_jatuh_tempo || '-')}</strong>
        </div>
      </div>
    </div>

    <!-- Progress Card -->
    <div style="background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 10px; padding: 16px; margin-bottom: 20px;">
      <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 6px;">
        <span style="font-size: 0.9rem; font-weight: 700; color: var(--secondary);">Progres Tabungan Anggota:</span>
        <span style="font-size: 0.95rem; font-weight: 800; color: #047857;">${persen}% (${sp.total_setoran_kali} dari ${sp.tenor_bulan} Bulan)</span>
      </div>
      <div style="background: #e2e8f0; height: 10px; border-radius: 6px; overflow: hidden; margin-bottom: 12px;">
        <div style="background: ${persen >= 100 ? '#10b981' : '#3b82f6'}; width: ${persen}%; height: 100%; transition: width 0.3s ease;"></div>
      </div>
      <div style="display: grid; grid-template-columns: 1fr 1fr 1fr; gap: 10px; font-size: 0.85rem;">
        <div>Total Masuk: <strong style="color: #047857;">${formatRpJs(sp.total_setoran_nominal)}</strong></div>
        <div>Sisa Setoran: <strong>${sisaBulan} Bulan</strong></div>
        <div>Bonus/Keuntungan: <strong style="color: #1d4ed8;">+${formatRpJs(estimasiBonus)}</strong></div>
      </div>
    </div>

    <div style="font-size: 0.9rem; font-weight: 700; margin-bottom: 8px;">Keterangan / Catatan Pendaftaran:</div>
    <p style="font-size: 0.85rem; color: var(--text-muted); background: #fff; border: 1px solid #e2e8f0; padding: 10px 12px; border-radius: 6px; margin-bottom: 18px;">
      ${escHtmlSp(sp.keterangan || 'Tidak ada catatan pendaftaran.')}
    </p>

    <div style="font-size: 0.95rem; font-weight: 800; color: var(--secondary); margin-bottom: 8px;">Riwayat Pembayaran Simpanan</div>
    <div style="max-height: 260px; overflow-y: auto; border: 1px solid #e2e8f0; border-radius: 8px;">
      <table class="table" style="margin-bottom: 0; font-size: 0.84rem;">
        <thead>
          <tr>
            <th>Tanggal</th>
            <th>Setoran</th>
            <th style="text-align: right;">Nominal</th>
            <th>Metode / Catatan</th>
            <th>Petugas</th>
          </tr>
        </thead>
        <tbody>
          ${riwayatRowsHtml}
        </tbody>
      </table>
    </div>
  `;

  openModal('modalDetailSp');
}

// Simulasi di Modal Lihat Matriks
function modalHitungSimulasi() {
  const target = parseInt(document.getElementById('modalSimTarget').value) || 0;
  const tenor = parseInt(document.getElementById('modalSimTenor').value) || 0;
  let setoran = 0;
  if (matriksData[target] && matriksData[target][tenor]) {
    setoran = matriksData[target][tenor];
  }
  document.getElementById('modalSimSetoran').innerText = formatRpJs(setoran) + ' / bln';

  document.querySelectorAll('.modal-matrix-cell').forEach(cell => {
    if (parseInt(cell.dataset.target) === target && parseInt(cell.dataset.tenor) === tenor) {
      cell.classList.add('active-cell');
    } else {
      cell.classList.remove('active-cell');
    }
  });
}

function modalPilihCell(target, tenor) {
  document.getElementById('modalSimTarget').value = target;
  document.getElementById('modalSimTenor').value = tenor;
  modalHitungSimulasi();
}

function modalPilihPaketIni() {
  const target = document.getElementById('modalSimTarget').value;
  const tenor = document.getElementById('modalSimTenor').value;
  closeModal('modalLihatMatriks');

  document.getElementById('formDaftarTarget').value = target;
  document.getElementById('formDaftarTenor').value = tenor;
  updateDaftarKalkulasi();
  openModal('modalDaftarPeserta');
}

// Searchable Anggota Selector setup for Pendaftaran Modal
document.addEventListener('DOMContentLoaded', function() {
  updateDaftarKalkulasi();
  modalHitungSimulasi();

  const trigger = document.getElementById('spAnggotaTrigger');
  const menu = document.getElementById('spAnggotaMenu');
  const searchInput = document.getElementById('spAnggotaSearch');
  const emptyNotice = document.getElementById('spAnggotaEmpty');
  const options = document.querySelectorAll('#spAnggotaList .sp-anggota-opt');
  const hiddenId = document.getElementById('hidden_sp_anggota_id');
  const selectedText = document.getElementById('spAnggotaSelectedText');

  if (trigger && menu) {
    trigger.addEventListener('click', function(e) {
      e.stopPropagation();
      const isOpen = menu.style.display === 'block';
      menu.style.display = isOpen ? 'none' : 'block';
      if (!isOpen && searchInput) {
        setTimeout(() => searchInput.focus(), 50);
      }
    });

    if (searchInput) {
      searchInput.addEventListener('input', function() {
        const query = this.value.toLowerCase().trim();
        let matchedCount = 0;

        options.forEach(opt => {
          const nama = (opt.getAttribute('data-nama') || '').toLowerCase();
          const no = (opt.getAttribute('data-no') || '').toLowerCase();
          if (nama.includes(query) || no.includes(query)) {
            opt.style.display = 'block';
            matchedCount++;
          } else {
            opt.style.display = 'none';
          }
        });

        if (emptyNotice) {
          emptyNotice.style.display = matchedCount === 0 ? 'block' : 'none';
        }
      });

      if (typeof initSearchDropdownKeyNav === 'function') {
        initSearchDropdownKeyNav({
          input: searchInput,
          list: document.getElementById('spAnggotaList'),
          itemSelector: '.sp-anggota-opt',
          onEscape: () => { menu.style.display = 'none'; }
        });
      }
    }

    options.forEach(opt => {
      opt.addEventListener('click', function() {
        const id = this.getAttribute('data-id');
        const nama = this.getAttribute('data-nama');
        const no = this.getAttribute('data-no');

        hiddenId.value = id;
        selectedText.innerHTML = `<strong>${nama}</strong> <span style="font-size:0.8rem; color:var(--text-muted); font-weight:normal;">(${no})</span>`;
        selectedText.style.color = 'var(--text-main)';
        menu.style.display = 'none';
      });

      opt.addEventListener('mouseenter', function() {
        this.style.backgroundColor = '#f1f5f9';
      });
      opt.addEventListener('mouseleave', function() {
        this.style.backgroundColor = 'transparent';
      });
    });

    document.addEventListener('click', function(e) {
      if (!trigger.contains(e.target) && !menu.contains(e.target)) {
        menu.style.display = 'none';
      }
    });
  }

  <?php if ($autoOpenDaftar): ?>
    openModal('modalDaftarPeserta');
  <?php endif; ?>

  // Setup searchable dropdown helper for Edit Rekening & Edit Setoran
  function bindSpEditDropdown(cfg) {
    const trig = document.getElementById(cfg.triggerId);
    const menu = document.getElementById(cfg.menuId);
    const srch = document.getElementById(cfg.searchId);
    const list = document.getElementById(cfg.listId);
    const emp = document.getElementById(cfg.emptyId);
    const opts = document.querySelectorAll('#' + cfg.listId + ' ' + cfg.itemSelector);
    if (!trig || !menu || !list) return;

    function filter(kw) {
      let vis = 0;
      opts.forEach(o => {
        const t = o.getAttribute('data-text') || '';
        if (kw === '' || t.includes(kw)) { o.style.display = 'block'; vis++; }
        else { o.style.display = 'none'; }
      });
      if (emp) emp.style.display = (vis === 0 && kw !== '') ? 'block' : 'none';
    }

    trig.addEventListener('click', function(e) {
      e.stopPropagation();
      const open = menu.style.display === 'block';
      menu.style.display = open ? 'none' : 'block';
      if (!open && srch) { srch.value = ''; filter(''); setTimeout(() => srch.focus(), 50); }
    });
    if (srch) {
      srch.addEventListener('click', e => e.stopPropagation());
      srch.addEventListener('keydown', e => { if (e.key === 'Enter') e.preventDefault(); });
      srch.addEventListener('input', function() { filter(this.value.trim().toLowerCase()); });
      if (typeof initSearchDropdownKeyNav === 'function') {
        initSearchDropdownKeyNav({ input: srch, list: list, itemSelector: cfg.itemSelector, onEscape: () => { menu.style.display = 'none'; } });
      }
    }
    opts.forEach(o => {
      o.addEventListener('click', function() {
        opts.forEach(x => x.classList.remove('is-selected'));
        this.classList.add('is-selected');
        cfg.onPick(this);
        menu.style.display = 'none';
      });
    });
    document.addEventListener('click', function(e) {
      if (!trig.contains(e.target) && !menu.contains(e.target)) menu.style.display = 'none';
    });
  }

  bindSpEditDropdown({
    triggerId: 'editSpAnggotaTrigger',
    menuId: 'editSpAnggotaMenu',
    searchId: 'editSpAnggotaSearch',
    listId: 'editSpAnggotaList',
    emptyId: 'editSpAnggotaEmpty',
    itemSelector: '.edit-sp-anggota-opt',
    onPick: function(opt) {
      document.getElementById('edit_sp_anggota_id').value = opt.getAttribute('data-id');
      document.getElementById('editSpAnggotaTriggerText').innerHTML = '<strong>' + opt.getAttribute('data-nama') + '</strong> (' + opt.getAttribute('data-no') + ')';
    }
  });

  bindSpEditDropdown({
    triggerId: 'editSetorRekTrigger',
    menuId: 'editSetorRekMenu',
    searchId: 'editSetorRekSearch',
    listId: 'editSetorRekList',
    emptyId: 'editSetorRekEmpty',
    itemSelector: '.edit-setor-rek-opt',
    onPick: function(opt) {
      document.getElementById('edit_setor_sp_rek_id').value = opt.getAttribute('data-id');
      document.getElementById('editSetorRekTriggerText').innerHTML = '<strong>' + opt.getAttribute('data-rekening') + '</strong> - ' + opt.getAttribute('data-nama');
    }
  });

  bindSpEditDropdown({
    triggerId: 'spSetorTrigger',
    menuId: 'spSetorMenu',
    searchId: 'spSetorSearch',
    listId: 'spSetorList',
    emptyId: 'spSetorEmpty',
    itemSelector: '.sp-setor-opt',
    onPick: function(opt) {
      pickSpSetorOption(opt);
    }
  });

  if (typeof initExcelTableFilter === 'function') {
    initExcelTableFilter({
      tableId: 'tableSimpananPendidikan',
      rowSelector: 'tr[data-excel-row]',
      emptyRowId: 'spRekFilterEmptyRow',
      quickSearchId: 'spRekQuickSearch',
      visibleCountId: 'spRekVisibleCount',
      totalSuffixId: 'spRekTotalSuffix',
      freezeContainerId: 'spRekFreezeContainer',
      columns: {
        tgl_mulai: { label: 'Tgl Mulai', type: 'date' },
        no_rekening: { label: 'No. Rekening', type: 'text' },
        nama: { label: 'Nama Anggota', type: 'text' },
        target: { label: 'Target Dana', type: 'number' },
        setoran: { label: 'Setoran / Bln', type: 'number' },
        jasa_tb: { label: 'Jasa <?= $tahunBukuAktif ?>', type: 'number' },
        jatuh_tempo: { label: 'Jatuh Tempo', type: 'date' },
        status: { label: 'Status', type: 'text' }
      }
    });

<?php
$spSetorCompact = [];
foreach ($listSetoran as $setor) {
    $ketParts = array_filter([
        (strcasecmp(trim($setor['keterangan'] ?? ''), 'Langsung') !== 0 ? trim($setor['keterangan'] ?? '') : ''),
        trim($setor['catatan'] ?? '')
    ], fn($v) => $v !== '');
    $ketFull = implode(' - ', array_unique($ketParts));
    $spSetorCompact[] = [
        'id'  => (int)$setor['id'],
        'sid' => (int)$setor['simpanan_pendidikan_id'],
        't'   => tgl_dmy($setor['tanggal_bayar']),
        'y'   => $setor['tanggal_bayar'],
        'nr'  => $setor['no_rekening'],
        'nm'  => $setor['nama_anggota'],
        'na'  => $setor['no_anggota'],
        'ke'  => (int)$setor['setoran_ke'],
        'tn'  => (int)$setor['tenor_bulan'],
        'n'   => round((float)$setor['nominal']),
        'kf'  => $ketFull,
        'kd'  => $ketFull !== '' ? $ketFull : '-',
        'pt'  => $setor['petugas'] ?? 'Admin'
    ];
}
?>
    const SP_SETOR_DATA = <?= json_encode($spSetorCompact, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG) ?>;
    const SP_SETOR_MAP = new Map(SP_SETOR_DATA.map(r => [r.id, r]));
    const SP_CAN_EDIT = <?= $canEditSp ? 'true' : 'false' ?>;
    const escSpH = s => String(s == null ? '' : s).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;');
    const fmtSpN = n => { const v = Math.round(Number(n) || 0); return (v < 0 ? '-' : '') + Math.abs(v).toLocaleString('id-ID'); };

    window.openEditSetoranSpById = function(id) {
      const r = SP_SETOR_MAP.get(id);
      if (!r) return;
      openEditSetoranSp({
        id: r.id, simpanan_pendidikan_id: r.sid, no_rekening: r.nr, nama_anggota: r.nm, no_anggota: r.na,
        setoran_ke: r.ke, nominal_formatted: fmtSpN(r.n), tanggal_bayar: r.t, tanggal_bayar_ymd: r.y, keterangan: r.kf
      });
    };

    if (SP_SETOR_DATA.length) {
      initExcelTableFilter({
        tableId: 'tableSetoranPendidikan',
        data: SP_SETOR_DATA,
        chunkSize: 100,
        emptyRowId: 'spSetorFilterEmptyRow',
        quickSearchId: 'spSetorQuickSearch',
        visibleCountId: 'spSetorVisibleCount',
        totalSuffixId: 'spSetorTotalSuffix',
        freezeContainerId: 'spSetorFreezeContainer',
        columns: {
          tgl_bayar: { label: 'Tanggal Bayar', type: 'date' },
          no_rekening: { label: 'No. Rekening', type: 'text' },
          nama: { label: 'Nama Anggota', type: 'text' },
          setoran_ke: { label: 'Setoran Ke', type: 'number' },
          nominal: { label: 'Nominal Setoran', type: 'number' },
          keterangan: { label: 'Keterangan', type: 'text' }
        },
        getColVal: (r, col) => col === 'tgl_bayar' ? r.t : (col === 'no_rekening' ? r.nr : (col === 'nama' ? r.nm : (col === 'setoran_ke' ? String(r.ke) : (col === 'nominal' ? String(r.n) : r.kd)))),
        getDateYmd: (r) => r.y,
        getSearchText: (r) => `${r.t} ${r.nr} ${r.nm} ${r.ke} ${r.n} ${r.kd} ${r.pt}`,
        renderRow: (r) => {
          const isNeg = r.n < 0;
          const keLbl = isNeg ? 'Pengembalian' : `Bulan ke-${r.ke} / ${r.tn}`;
          const rpTxt = (isNeg ? '-Rp ' : 'Rp ') + Math.abs(r.n).toLocaleString('id-ID');
          const actTd = SP_CAN_EDIT
            ? `<td style="text-align:center;white-space:nowrap;"><div style="display:inline-flex;gap:3px;align-items:center;"><button type="button" class="btn btn-outline btn-sm btn-act-edit" onclick="openEditSetoranSpById(${r.id})" title="Edit Setoran / Rekening"><svg class="ico-xs"><use href="#i-edit"/></svg></button><button type="button" class="btn btn-danger btn-icon" style="width:24px;height:24px;min-width:24px;" onclick="konfirmasiHapusSetoran(${r.id},'${escSpH(r.nr).replace(/'/g,"\\'")}','${rpTxt}')" title="Hapus Setoran"><svg class="ico-xs"><use href="#i-del"/></svg></button></div></td>`
            : '';
          return `<tr data-excel-row><td style="white-space:nowrap;">${r.t}</td><td style="white-space:nowrap;"><strong>${escSpH(r.nr)}</strong></td><td>${escSpH(r.nm)}</td><td style="white-space:nowrap;"><span class="badge badge-info">${keLbl}</span></td><td class="table-amount" style="font-weight:800;color:${isNeg ? '#dc2626' : '#047857'};text-align:right;white-space:nowrap;">${fmtSpN(r.n)}</td><td><span style="font-size:0.73rem;color:var(--text-muted);">${escSpH(r.kd)}</span></td><td><small>${escSpH(r.pt)}</small></td>${actTd}</tr>`;
        }
      });
    }
  }
});

function openEditRekeningSp(d) {
  document.getElementById('edit_sp_id').value = d.id;
  document.getElementById('edit_sp_rek_badge').textContent = 'No. Rekening: ' + d.no_rekening;
  document.getElementById('edit_sp_anggota_id').value = d.anggota_id;
  document.getElementById('editSpAnggotaTriggerText').innerHTML = '<strong>' + d.nama_anggota + '</strong> (' + d.no_anggota + ')';
  document.getElementById('edit_sp_target').value = d.target_dana;
  document.getElementById('edit_sp_tenor').value = d.tenor_bulan;
  document.getElementById('edit_sp_tgl_mulai').value = d.tanggal_mulai;
  document.getElementById('edit_sp_tgl_mulai_native').value = d.tanggal_mulai_ymd;
  document.getElementById('edit_sp_status').value = d.status;
  document.getElementById('edit_sp_keterangan').value = d.keterangan || '';
  openModal('modalEditRekeningSp');
}

function openEditSetoranSp(d) {
  document.getElementById('edit_setor_sp_id').value = d.id;
  document.getElementById('edit_setor_sp_rek_id').value = d.simpanan_pendidikan_id;
  document.getElementById('editSetorRekTriggerText').innerHTML = '<strong>' + d.no_rekening + '</strong> - ' + d.nama_anggota;
  document.getElementById('edit_setor_sp_ke').value = d.setoran_ke;
  document.getElementById('edit_setor_sp_nominal').value = 'Rp ' + d.nominal_formatted;
  document.getElementById('edit_setor_sp_tgl').value = d.tanggal_bayar;
  document.getElementById('edit_setor_sp_native').value = d.tanggal_bayar_ymd;

  const inpKet = document.getElementById('edit_setor_sp_ket');
  if (inpKet) inpKet.value = d.keterangan || '';
  const inpCat = document.getElementById('edit_setor_sp_catatan');
  if (inpCat) inpCat.value = '';
  openModal('modalEditSetoranSp');
}
</script>

<?php include 'footer.php'; ?>
