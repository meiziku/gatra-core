<?php
/**
 * Core Controller & View Buku Kas (Kas Umum, Kas Bank, Kas Toko)
 * Koperasi Simpan Pinjam Gatra Teknika
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/helper.php';

require_admin();

$canEditKas = can_edit('buku_kas');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_can_edit('buku_kas', basename($_SERVER['PHP_SELF'] ?? 'kas_umum.php'));
}

$currentUser = current_user();

// Validasi tipe kas
if (!isset($tipeKas) || !in_array($tipeKas, ['kas_umum', 'kas_bank', 'kas_toko'])) {
    $tipeKas = 'kas_umum';
    $pageTitle = 'Kas Umum';
    $pageSubtitle = 'Buku kas umum operasional koperasi';
    $activePage = 'kas_umum';
    $prefixBuktiM = 'UM';
    $prefixBuktiK = 'UK';
    $badgeKas = 'badge-success';
}

$pageSelf = basename($_SERVER['PHP_SELF']);

// =========================================================================
// 1. HANDLE POST ACTIONS (TAMBAH, EDIT, HAPUS)
// =========================================================================
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $action = $_POST['action'] ?? '';

    // TAMBAH TRANSAKSI
    if ($action === 'tambah_kas') {
        $tanggalRaw = $_POST['tanggal'] ?? date('d/m/Y');
        $tanggal = parse_dmy_to_ymd($tanggalRaw);
        reject_if_period_locked($tanggal, $pageSelf);
        $noBukti = trim($_POST['no_bukti'] ?? '');
        $jenisTransaksi = ($_POST['jenis_transaksi'] ?? 'masuk') === 'keluar' ? 'keluar' : 'masuk';
        $kategori = trim($_POST['kategori'] ?? '');
        $keterangan = trim($_POST['keterangan'] ?? '');

        // Bersihkan nominal Rupiah
        $nominal = parse_nominal($_POST['nominal'] ?? '0');

        if ($nominal <= 0) {
            set_flash('error', 'Nominal kas harus lebih besar dari Rp 0.');
            redirect($pageSelf);
        }

        if ($noBukti === '') {
            $prefix = ($jenisTransaksi === 'masuk') ? $prefixBuktiM : $prefixBuktiK;
            $yy = date('y', strtotime($tanggal));
            $mm = date('m', strtotime($tanggal));
            $pat = "{$prefix}{$yy}-{$mm}-";
            $stmtCntBukti = $db->prepare("SELECT COUNT(*) FROM buku_kas WHERE tipe_kas = ? AND no_bukti LIKE ?");
            $stmtCntBukti->execute([$tipeKas, $pat . '%']);
            $c = (int)$stmtCntBukti->fetchColumn() + 1;
            $noBukti = $pat . str_pad($c, 3, '0', STR_PAD_LEFT);
        }

        $kasMasuk = ($jenisTransaksi === 'masuk') ? $nominal : 0;
        $kasKeluar = ($jenisTransaksi === 'keluar') ? $nominal : 0;
        $petugas = $currentUser['nama_lengkap'] ?? 'Admin';

        try {
            $stmt = $db->prepare("INSERT INTO buku_kas 
                (tipe_kas, tanggal, no_bukti, keterangan, kategori, jenis_transaksi, kas_masuk, kas_keluar, petugas) 
                VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)");
            $stmt->execute([
                $tipeKas,
                $tanggal,
                $noBukti,
                $keterangan,
                $kategori,
                $jenisTransaksi,
                $kasMasuk,
                $kasKeluar,
                $petugas
            ]);

            set_flash('success', "Transaksi {$pageTitle} (No. Bukti: {$noBukti}) sebesar " . rupiah($nominal) . " berhasil disimpan.");
        } catch (Exception $e) {
            set_flash('error', 'Gagal menyimpan transaksi: ' . $e->getMessage());
        }

        redirect($pageSelf);
    }

    // EDIT TRANSAKSI
    if ($action === 'edit_kas') {
        $id = (int)($_POST['id'] ?? 0);
        $tanggalRaw = $_POST['tanggal'] ?? date('d/m/Y');
        $tanggal = parse_dmy_to_ymd($tanggalRaw);
        $noBukti = trim($_POST['no_bukti'] ?? '');
        $jenisTransaksi = ($_POST['jenis_transaksi'] ?? 'masuk') === 'keluar' ? 'keluar' : 'masuk';
        $kategori = trim($_POST['kategori'] ?? '');
        $keterangan = trim($_POST['keterangan'] ?? '');

        $nominal = parse_nominal($_POST['nominal'] ?? '0');

        if ($id <= 0 || $nominal <= 0) {
            set_flash('error', 'Data perubahan tidak valid.');
            redirect($pageSelf);
        }

        $kasMasuk = ($jenisTransaksi === 'masuk') ? $nominal : 0;
        $kasKeluar = ($jenisTransaksi === 'keluar') ? $nominal : 0;

        try {
            $db->beginTransaction();

            // Cek data transaksi sebelum diedit
            $stmtOld = $db->prepare("SELECT * FROM buku_kas WHERE id = ?");
            $stmtOld->execute([$id]);
            $oldRow = $stmtOld->fetch(PDO::FETCH_ASSOC);

            if (!$oldRow) {
                throw new Exception("Transaksi dengan ID {$id} tidak ditemukan.");
            }
            $lockErrOld = get_period_lock_error($oldRow['tanggal'] ?? '');
            if ($lockErrOld !== null) {
                throw new Exception($lockErrOld);
            }
            $lockErrNew = get_period_lock_error($tanggal);
            if ($lockErrNew !== null) {
                throw new Exception($lockErrNew);
            }

            $oldNoBukti = $oldRow['no_bukti'] ?? '';
            $isMutasi = (strpos($oldNoBukti, 'MT-') === 0 || strpos($oldNoBukti, 'MUT-') === 0 || strpos($noBukti, 'MT-') === 0 || strpos($noBukti, 'MUT-') === 0 || strpos($kategori, '[Mutasi]') !== false);

            // 1. Update baris transaksi yang sedang diedit
            $stmt = $db->prepare("UPDATE buku_kas SET 
                tanggal = ?, no_bukti = ?, keterangan = ?, kategori = ?, jenis_transaksi = ?, kas_masuk = ?, kas_keluar = ?
                WHERE id = ?");
            $stmt->execute([
                $tanggal,
                $noBukti,
                $keterangan,
                $kategori,
                $jenisTransaksi,
                $kasMasuk,
                $kasKeluar,
                $id
            ]);

            // 2. Jika mutasi kas, update juga transaksi pasangannya di unit kas lain
            if ($isMutasi && !empty($oldNoBukti)) {
                $stmtPaired = $db->prepare("SELECT * FROM buku_kas WHERE no_bukti = ? AND id != ? LIMIT 1");
                $stmtPaired->execute([$oldNoBukti, $id]);
                $pairedRow = $stmtPaired->fetch(PDO::FETCH_ASSOC);

                if ($pairedRow) {
                    $pairedId = $pairedRow['id'];
                    // Arah arus kebalikan dari sisi yang diedit
                    $pairedJenis = ($jenisTransaksi === 'keluar') ? 'masuk' : 'keluar';
                    $pairedMasuk = ($pairedJenis === 'masuk') ? $nominal : 0;
                    $pairedKeluar = ($pairedJenis === 'keluar') ? $nominal : 0;

                    // Keterangan pasangan disesuaikan jika user mengubah catatan
                    $pairedKet = $pairedRow['keterangan'];
                    if (strpos($keterangan, ' - ') !== false) {
                        $catatanBaru = substr($keterangan, strpos($keterangan, ' - ') + 3);
                        if (strpos($pairedKet, ' - ') !== false) {
                            $baseKet = substr($pairedKet, 0, strpos($pairedKet, ' - '));
                            $pairedKet = $baseKet . ' - ' . $catatanBaru;
                        } else {
                            $pairedKet = $pairedKet . ' - ' . $catatanBaru;
                        }
                    }

                    $stmtUpdatePaired = $db->prepare("UPDATE buku_kas SET 
                        tanggal = ?, no_bukti = ?, keterangan = ?, jenis_transaksi = ?, kas_masuk = ?, kas_keluar = ?
                        WHERE id = ?");
                    $stmtUpdatePaired->execute([
                        $tanggal,
                        $noBukti,
                        $pairedKet,
                        $pairedJenis,
                        $pairedMasuk,
                        $pairedKeluar,
                        $pairedId
                    ]);
                }
            }

            $db->commit();
            set_flash('success', "Transaksi (No. Bukti: {$noBukti}) berhasil diperbarui" . ($isMutasi ? " (sinkron di kedua rekening mutasi)" : "") . ".");
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            set_flash('error', 'Gagal memperbarui transaksi: ' . $e->getMessage());
        }

        redirect($pageSelf);
    }

    // MUTASI KAS ANTAR UNIT (SEMUA BUKU KAS: UMUM, BANK, TOKO)
    if ($action === 'mutasi_kas') {
        $tanggalRaw = $_POST['tanggal'] ?? date('d/m/Y');
        $tanggal = parse_dmy_to_ymd($tanggalRaw);
        reject_if_period_locked($tanggal, $pageSelf);
        $arahMutasi = ($_POST['arah_mutasi'] ?? 'keluar') === 'masuk' ? 'masuk' : 'keluar';
        $kasTerkait = trim($_POST['kas_terkait'] ?? '');
        $noBukti = trim($_POST['no_bukti'] ?? '');
        $keteranganUser = trim($_POST['keterangan'] ?? '');

        $allUnits = [
            'kas_umum' => 'Kas Umum',
            'kas_bank' => 'Kas Bank',
            'kas_toko' => 'Kas Toko',
            'kas_sp'   => 'Kas SP'
        ];
        $namaAsal = $allUnits[$tipeKas] ?? $pageTitle;

        if (!array_key_exists($kasTerkait, $allUnits) || $kasTerkait === $tipeKas) {
            set_flash('error', 'Pilih unit kas tujuan/sumber yang berbeda dan valid.');
            redirect($pageSelf);
        }

        $nominal = parse_nominal($_POST['nominal'] ?? '0');

        if ($nominal <= 0) {
            set_flash('error', 'Nominal mutasi kas harus lebih besar dari Rp 0.');
            redirect($pageSelf);
        }

        $namaTerkait = $allUnits[$kasTerkait];
        $mmyy = date('my', strtotime($tanggal));

        if ($noBukti === '') {
            $stCntMut = $db->prepare("SELECT COUNT(DISTINCT no_bukti) FROM buku_kas WHERE no_bukti LIKE ?");
            $stCntMut->execute(["MT-{$mmyy}-%"]);
            $countMut = (int)$stCntMut->fetchColumn() + 1;
            $noBukti = "MT-{$mmyy}-" . str_pad($countMut, 2, '0', STR_PAD_LEFT);
        }

        $petugas = $currentUser['nama_lengkap'] ?? 'Admin';

        try {
            $db->beginTransaction();

            if ($arahMutasi === 'keluar') {
                // 1. Kas Asal: Kas Keluar
                $ketAsal = "Mutasi kas keluar ke {$namaTerkait}" . ($keteranganUser !== '' ? " - {$keteranganUser}" : "");
                $katAsal = "[Mutasi] Pengeluaran Kas ke {$namaTerkait}";
                $stmt1 = $db->prepare("INSERT INTO buku_kas 
                    (tipe_kas, tanggal, no_bukti, keterangan, kategori, jenis_transaksi, kas_masuk, kas_keluar, petugas) 
                    VALUES (?, ?, ?, ?, ?, 'keluar', 0, ?, ?)");
                $stmt1->execute([$tipeKas, $tanggal, $noBukti, $ketAsal, $katAsal, $nominal, $petugas]);

                // 2. Kas Terkait: Kas Masuk
                $ketLain = "Penerimaan mutasi kas dari {$namaAsal}" . ($keteranganUser !== '' ? " - {$keteranganUser}" : "");
                $katLain = "[Mutasi] Penerimaan Kas dari {$namaAsal}";
                $stmt2 = $db->prepare("INSERT INTO buku_kas 
                    (tipe_kas, tanggal, no_bukti, keterangan, kategori, jenis_transaksi, kas_masuk, kas_keluar, petugas) 
                    VALUES (?, ?, ?, ?, ?, 'masuk', ?, 0, ?)");
                $stmt2->execute([$kasTerkait, $tanggal, $noBukti, $ketLain, $katLain, $nominal, $petugas]);

                $msg = "Mutasi kas keluar ke <strong>{$namaTerkait}</strong> sebesar " . rupiah($nominal) . " berhasil disimpan dan otomatis dicatat sebagai kas masuk di {$namaTerkait}.";
            } else {
                // 1. Kas Asal: Kas Masuk
                $ketAsal = "Penerimaan mutasi kas dari {$namaTerkait}" . ($keteranganUser !== '' ? " - {$keteranganUser}" : "");
                $katAsal = "[Mutasi] Penerimaan Kas dari {$namaTerkait}";
                $stmt1 = $db->prepare("INSERT INTO buku_kas 
                    (tipe_kas, tanggal, no_bukti, keterangan, kategori, jenis_transaksi, kas_masuk, kas_keluar, petugas) 
                    VALUES (?, ?, ?, ?, ?, 'masuk', ?, 0, ?)");
                $stmt1->execute([$tipeKas, $tanggal, $noBukti, $ketAsal, $katAsal, $nominal, $petugas]);

                // 2. Kas Terkait: Kas Keluar
                $ketLain = "Mutasi pengeluaran kas ke {$namaAsal}" . ($keteranganUser !== '' ? " - {$keteranganUser}" : "");
                $katLain = "[Mutasi] Pengeluaran Kas ke {$namaAsal}";
                $stmt2 = $db->prepare("INSERT INTO buku_kas 
                    (tipe_kas, tanggal, no_bukti, keterangan, kategori, jenis_transaksi, kas_masuk, kas_keluar, petugas) 
                    VALUES (?, ?, ?, ?, ?, 'keluar', 0, ?, ?)");
                $stmt2->execute([$kasTerkait, $tanggal, $noBukti, $ketLain, $katLain, $nominal, $petugas]);

                $msg = "Mutasi penerimaan kas dari <strong>{$namaTerkait}</strong> sebesar " . rupiah($nominal) . " berhasil disimpan dan otomatis dicatat sebagai kas keluar di {$namaTerkait}.";
            }

            $db->commit();
            set_flash('success', $msg);
        } catch (Exception $e) {
            if ($db->inTransaction()) $db->rollBack();
            set_flash('error', 'Gagal memproses mutasi kas: ' . $e->getMessage());
        }

        redirect($pageSelf);
    }

    // HAPUS TRANSAKSI
    if ($action === 'hapus_kas') {
        $id = (int)($_POST['id'] ?? 0);
        if ($id > 0) {
            $stmtCek = $db->prepare("SELECT no_bukti, tanggal FROM buku_kas WHERE id = ?");
            $stmtCek->execute([$id]);
            $bkDelRow = $stmtCek->fetch(PDO::FETCH_ASSOC);
            if ($bkDelRow) {
                reject_if_period_locked($bkDelRow['tanggal'], $pageSelf);
            }
            $noBkt = $bkDelRow['no_bukti'] ?? '';

            if ($noBkt && (strpos($noBkt, 'MT-') === 0 || strpos($noBkt, 'MUT-') === 0)) {
                // Hapus kedua sisi transaksi mutasi agar selalu seimbang
                $db->prepare("DELETE FROM buku_kas WHERE no_bukti = ?")->execute([$noBkt]);
                set_flash('success', "Transaksi mutasi ({$noBkt}) dan pasangannya di kas terkait berhasil dihapus.");
            } else {
                $db->prepare("DELETE FROM buku_kas WHERE id = ? AND tipe_kas = ?")->execute([$id, $tipeKas]);
                set_flash('success', 'Catatan transaksi buku kas berhasil dihapus.');
            }
        }
        redirect($pageSelf);
    }
}

// =========================================================================
// 2. FILTER PARAMETERS & PERIODE PEMBUKUAN (BULAN & TAHUN)
// =========================================================================
$rawKoperasi = get_setting('data_koperasi');
$koperasiData = $rawKoperasi ? json_decode($rawKoperasi, true) : [];
$tahunBukuDefault = !empty($koperasiData['tahun_buku']) ? (int)$koperasiData['tahun_buku'] : (int)date('Y');
$bulanShortMap = [1=>'Jan',2=>'Feb',3=>'Mar',4=>'Apr',5=>'Mei',6=>'Jun',7=>'Jul',8=>'Ags',9=>'Sep',10=>'Okt',11=>'Nov',12=>'Des'];

// Persistensi Filter di Cookie (1 tahun) + PHP Session — tetap bertahan meski ganti halaman, selesai input, maupun logout!
if (isset($_GET['reset_filter'])) {
    clear_period_filter($tipeKas);
    redirect($pageSelf);
}
if (isset($_GET['filter_bulan']) || isset($_GET['filter_tahun'])) {
    $rawBlnIn = $_GET['filter_bulan'] ?? '';
    save_period_filter($tipeKas, [
        'bulan' => is_array($rawBlnIn) ? implode(',', $rawBlnIn) : (string)$rawBlnIn,
        'tahun' => $_GET['filter_tahun'] ?? (string)$tahunBukuDefault
    ]);
} else {
    $savedFlt = get_saved_period_filter($tipeKas);
    if (!empty($savedFlt)) {
        $_GET['filter_bulan'] = $savedFlt['bulan'] ?? '';
        $_GET['filter_tahun'] = $savedFlt['tahun'] ?? (string)$tahunBukuDefault;
    }
}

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

// Kumpulkan daftar tahun tersedia dari database
$availableYears = [$tahunBukuDefault => true, (int)date('Y') => true];
$stmtYears = $db->prepare("SELECT DISTINCT tanggal FROM buku_kas WHERE tipe_kas = ?");
$stmtYears->execute([$tipeKas]);
foreach ($stmtYears->fetchAll(PDO::FETCH_COLUMN) as $tStr) {
    $yr = (int)date('Y', strtotime($tStr));
    if ($yr >= 2000 && $yr <= 2100) $availableYears[$yr] = true;
}
krsort($availableYears);

// =========================================================================
// 3. HITUNG SALDO AWAL (NERACA + TRANSAKSI SEBELUM TGL MULAI)
// =========================================================================
$saldoAwalNeraca = get_saldo_awal_neraca_kas($tipeKas);

$stmtPrev = $db->prepare("
    SELECT COALESCE(SUM(kas_masuk - kas_keluar), 0) 
    FROM buku_kas 
    WHERE tipe_kas = ? AND tanggal < ?
");
$stmtPrev->execute([$tipeKas, $tglMulai]);
$mutasiSebelumMulai = (float)$stmtPrev->fetchColumn();

$saldoAwalPeriode = $saldoAwalNeraca + $mutasiSebelumMulai;

// =========================================================================
// 4. AMBIL TRANSAKSI PERIODE INI
// =========================================================================
$sql = "SELECT * FROM buku_kas WHERE tipe_kas = ? AND tanggal BETWEEN ? AND ? ORDER BY tanggal ASC, id ASC";
$stmt = $db->prepare($sql);
$stmt->execute([$tipeKas, $tglMulai, $tglSelesai]);
$rawRows = $stmt->fetchAll(PDO::FETCH_ASSOC);

$filteredData = [];
$runningSaldo = $saldoAwalPeriode;
$totalMasukPeriode = 0;
$totalKeluarPeriode = 0;

foreach ($rawRows as $r) {
    if (!empty($filterBulanArr)) {
        $mNum = (int)date('n', strtotime($r['tanggal']));
        if (!in_array($mNum, $filterBulanArr, true)) {
            continue;
        }
    }
    $masuk = (float)$r['kas_masuk'];
    $keluar = (float)$r['kas_keluar'];
    $runningSaldo += ($masuk - $keluar);
    $r['saldo'] = $runningSaldo;

    $totalMasukPeriode += $masuk;
    $totalKeluarPeriode += $keluar;
    $filteredData[] = $r;
}

$saldoAkhirPeriode = $saldoAwalPeriode + $totalMasukPeriode - $totalKeluarPeriode;

// Hitung Saldo Keseluruhan Sepanjang Waktu
$stmtAll = $db->prepare("SELECT COALESCE(SUM(kas_masuk - kas_keluar), 0) FROM buku_kas WHERE tipe_kas = ?");
$stmtAll->execute([$tipeKas]);
$saldoFisikSaatIni = $saldoAwalNeraca + (float)$stmtAll->fetchColumn();

// Ambil Kategori Terstruktur dari Neraca & Laba Rugi
$kategoriGrouped = get_kategori_kas_grouped();

// No Bukti Rekomendasi Baru: {PREFIX}{YY}-{MM}-{NNN}
$yyNow = date('y');
$mmNow = date('m');
$patM = "{$prefixBuktiM}{$yyNow}-{$mmNow}-";
$patK = "{$prefixBuktiK}{$yyNow}-{$mmNow}-";
$stmtCountYM = $db->prepare("SELECT COUNT(*) FROM buku_kas WHERE tipe_kas = ? AND no_bukti LIKE ?");
$stmtCountYM->execute([$tipeKas, $patM . '%']);
$nextNumM = (int)$stmtCountYM->fetchColumn() + 1;
$stmtCountYM->execute([$tipeKas, $patK . '%']);
$nextNumK = (int)$stmtCountYM->fetchColumn() + 1;
$rekomNoBuktiMasuk = $patM . str_pad($nextNumM, 3, '0', STR_PAD_LEFT);
$rekomNoBuktiKeluar = $patK . str_pad($nextNumK, 3, '0', STR_PAD_LEFT);

// No Bukti Rekomendasi Mutasi: MT-{MMYY}-{NN}
$mmyyNow = date('my');
$stmtCountMut = $db->prepare("SELECT COUNT(DISTINCT no_bukti) FROM buku_kas WHERE no_bukti LIKE ?");
$stmtCountMut->execute(["MT-{$mmyyNow}-%"]);
$nextNumMut = (int)$stmtCountMut->fetchColumn() + 1;
$rekomNoBuktiMut = "MT-{$mmyyNow}-" . str_pad($nextNumMut, 2, '0', STR_PAD_LEFT);

// =========================================================================
// 5. EXPORT EXCEL (.XLSX)
// =========================================================================
if (isset($_GET['export']) && in_array($_GET['export'], ['xlsx', 'csv'], true)) {
    require_once __DIR__ . '/../config/xlsx_helper.php';
    $metaLines = [
        'BUKU ' . strtoupper($pageTitle) . ' - KOPERASI SIMPAN PINJAM GATRA TEKNIKA',
        'Periode: ' . tgl_dmy($tglMulai) . ' s/d ' . tgl_dmy($tglSelesai) . '  |  Tanggal Unduh: ' . tgl_indo(date('Y-m-d'), true)
    ];
    $headers = ['Tanggal', 'No. Bukti', 'Keterangan', 'Kategori', 'Kas Masuk', 'Kas Keluar', 'Saldo'];
    $rows = [];
    $rows[] = [
        '_type' => 'subtotal',
        'cells' => [tgl_dmy($tglMulai), 'SALDO-AWAL', 'Saldo Awal Periode', 'Saldo Awal', '', '', (float)$saldoAwalPeriode]
    ];
    foreach ($filteredData as $row) {
        $km = (float)$row['kas_masuk'];
        $kk = (float)$row['kas_keluar'];
        $rows[] = [
            tgl_dmy($row['tanggal']),
            $row['no_bukti'],
            $row['keterangan'],
            $row['kategori'],
            $km > 0 ? $km : '',
            $kk > 0 ? $kk : '',
            (float)$row['saldo']
        ];
    }
    $rows[] = [
        '_type' => 'total',
        'cells' => ['TOTAL MUTASI PERIODE', '', '', '', (float)$totalMasukPeriode, (float)$totalKeluarPeriode, (float)$saldoAkhirPeriode]
    ];
    xlsx_send_download(
        'Buku_' . ucfirst($tipeKas) . '_' . date('Ymd_His') . '.xlsx',
        $metaLines,
        $headers,
        $rows,
        ['sheetName' => $pageTitle, 'orientation' => 'landscape', 'centerCols' => [0, 1]]
    );
}

$singleScrollPage = true;
include __DIR__ . '/header.php';
?>

<!-- Print-Only Header Resmi Koperasi -->
<?php $kopInfo = get_koperasi_info(); ?>
<div class="print-header">
  <h2 style="font-size: 1.4rem; font-weight: 800; margin-bottom: 2px;"><?= strtoupper(htmlspecialchars($kopInfo['nama'])) ?></h2>
  <p style="font-size: 0.88rem; margin-bottom: 4px;"><?= htmlspecialchars($kopInfo['alamat']) ?><?= !empty($kopInfo['telp']) ? ' &bull; Telp: ' . htmlspecialchars($kopInfo['telp']) : '' ?></p>
  <div style="border-bottom: 2px solid #0f172a; margin: 12px 0;"></div>
  <p style="font-size: 1.05rem; font-weight: 800; text-transform: uppercase; margin: 4px 0;">
    BUKU LAPORAN <?= strtoupper($pageTitle) ?>
  </p>
  <p style="font-size: 0.85rem; color: #334155;">
    Periode Pembukuan: <strong><?= htmlspecialchars($activeFilterLabel) ?></strong> &bull; Dicetak: <?= tgl_indo(date('Y-m-d'), true) ?>
  </p>
</div>

<!-- Main Table Card: Buku Kas -->
<div class="card">
  <div class="pot-header-bar no-print">
    <div class="pot-header-left">
      <div>
        <h3 style="margin: 0; font-size: 1.02rem;">Daftar Transaksi <?= htmlspecialchars($pageTitle) ?></h3>
        <p style="margin: 2px 0 0 0; font-size: 0.78rem; color: var(--text-muted);">
          Menampilkan <strong id="kasBukuVisibleCount"><?= count($filteredData) ?></strong><span id="kasBukuTotalCountSuffix"></span> transaksi (<?= htmlspecialchars($activeFilterLabel) ?>)
        </p>
      </div>
      <div class="pot-header-actions">
        <input type="text" id="kasBukuQuickSearch" class="form-control" style="width: 180px; height: 32px; padding: 4px 10px; font-size: 0.8rem;" placeholder="Cari bukti, ket, kategori...">
        <?php if ($canEditKas): ?>
        <button type="button" class="btn btn-secondary" onclick="bukaModalMutasiKas()" style="border: 1px solid #0284c7; background: #f0f9ff; color: #0284c7; font-weight: 700;">
          <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4"/></svg>
          Mutasi
        </button>
        <button type="button" class="btn btn-primary" onclick="bukaModalTambahKas()">
          <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 4v16m8-8H4"/></svg>
          Input Transaksi
        </button>
        <?php endif; ?>
        <a href="<?= $pageSelf ?>?filter_bulan=<?= urlencode(implode(',', $filterBulanArr)) ?>&filter_tahun=<?= urlencode($filterTahun === 'semua' ? 'semua' : (string)$filterTahun) ?>&export=xlsx"
           class="btn btn-secondary" style="border: 1px solid #cbd5e1; background: #ffffff;" title="Unduh Excel (.xlsx)">
          <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 10v6m0 0l-3-3m3 3l3-3m2 8H7a2 2 0 01-2-2V5a2 2 0 012-2h5.586a1 1 0 01.707.293l5.414 5.414a1 1 0 01.293.707V19a2 2 0 01-2 2z"/></svg>
          Excel
        </a>
        <button type="button" class="btn btn-secondary" onclick="window.print()" style="border: 1px solid #cbd5e1; background: #ffffff;" title="Cetak / PDF">
          <svg width="14" height="14" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M17 17h2a2 2 0 002-2v-4a2 2 0 00-2-2H5a2 2 0 00-2 2v4a2 2 0 002 2h2m2 4h6a2 2 0 002-2v-4a2 2 0 00-2-2H9a2 2 0 00-2 2v4a2 2 0 002 2zm8-12V5a2 2 0 00-2-2H9a2 2 0 00-2 2v4h10z"/></svg>
          Cetak
        </button>
      </div>
    </div>

    <form method="GET" action="<?= $pageSelf ?>" id="formBukuKasFilter" style="margin: 0; flex-shrink: 0;">
      <input type="hidden" name="filter_bulan" id="hidBukuKasFilterBulan" value="<?= htmlspecialchars(implode(',', $filterBulanArr)) ?>">
      <div class="pot-filter-grid">
        <div>
          <div class="pot-filter-group-title">Bulan</div>
          <div class="pot-pill-grid-6">
            <?php for ($m = 1; $m <= 12; $m++):
              $isBlnOn = in_array($m, $filterBulanArr, true);
            ?>
              <button type="button" class="pot-pill-btn <?= $isBlnOn ? 'active' : '' ?>" onclick="toggleBukuKasBulan(<?= $m ?>, this)">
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
  window.toggleBukuKasBulan = function(blnNum, btnEl) {
    const hid = document.getElementById('hidBukuKasFilterBulan');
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

  <div class="table-freeze-container" id="kasBukuFreezeContainer">
    <table class="table table-kas-fit table-cv" id="tableBukuKas">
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
          <th style="width: 24%;">Keterangan</th>
          <th class="th-excel-filter" data-excel-col="kategori" data-excel-label="Kategori" style="width: 20%;">
            <div class="th-excel-wrap">
              <span>Kategori</span>
              <button type="button" class="excel-th-btn no-print" title="Sort & Filter Kategori" aria-label="Sort & Filter Kategori">
                <svg class="excel-th-icon" width="11" height="11" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg>
              </button>
            </div>
          </th>
          <th style="text-align: right; width: 1%; white-space: nowrap;">Masuk</th>
          <th style="text-align: right; width: 1%; white-space: nowrap;">Keluar</th>
          <th style="text-align: right; width: 1%; white-space: nowrap;">Saldo</th>
          <?php if ($canEditKas): ?>
          <th style="text-align: center; width: 1%; white-space: nowrap;" class="no-print">Aksi</th>
          <?php endif; ?>
        </tr>
      </thead>
      <tbody>
        <!-- Baris Saldo Awal Periode -->
        <tr style="background-color: #f8fafc; font-weight: 700; border-bottom: 2px solid #e2e8f0;">
          <td style="white-space: nowrap;"><?= tgl_dmy($tglMulai) ?></td>
          <td style="white-space: nowrap;"><span class="badge badge-neutral" style="font-size:0.75rem;">SALDO-AWAL</span></td>
          <td style="color: var(--secondary);">
            <em>Saldo awal <?= htmlspecialchars($pageTitle) ?> sebelum periode <?= tgl_dmy($tglMulai) ?></em>
          </td>
          <td><span class="badge badge-info" style="font-size:0.75rem;">Saldo Awal Neraca</span></td>
          <td class="table-amount"></td>
          <td class="table-amount"></td>
          <td class="table-amount text-blue" style="font-weight: 800; font-size: 0.95rem; white-space: nowrap;">
            <?= nominal($saldoAwalPeriode) ?>
          </td>
          <?php if ($canEditKas): ?>
          <td class="no-print" style="text-align: center; color: var(--text-muted);">-</td>
          <?php endif; ?>
        </tr>

        <?php if (empty($filteredData)): ?>
          <tr>
            <td colspan="<?= $canEditKas ? 8 : 7 ?>" style="text-align: center; padding: 36px; color: var(--text-subtle);">
              Belum ada catatan transaksi <?= htmlspecialchars($pageTitle) ?> pada periode ini.
            </td>
          </tr>
        <?php else: ?>
          <?php foreach ($filteredData as $row): 
            $masuk = (float)$row['kas_masuk'];
            $keluar = (float)$row['kas_keluar'];
            $isMutasiRow = (strpos($row['no_bukti'] ?? '', 'MT-') === 0 || strpos($row['no_bukti'] ?? '', 'MUT-') === 0 || stripos($row['kategori'] ?? '', '[Mutasi]') !== false || stripos($row['kategori'] ?? '', 'Mutasi') !== false);
            $katFilterVal = $isMutasiRow ? 'Mutasi' : $row['kategori'];
          ?>
            <tr class="buku-kas-data-row"
                data-tanggal="<?= htmlspecialchars(tgl_dmy($row['tanggal'])) ?>"
                data-tanggal-ymd="<?= htmlspecialchars($row['tanggal']) ?>"
                data-kategori="<?= htmlspecialchars($katFilterVal) ?>">
              <td style="white-space: nowrap;"><?= tgl_dmy($row['tanggal']) ?></td>
              <td style="white-space: nowrap;">
                <strong style="color: var(--secondary); white-space: nowrap;">
                  <?= htmlspecialchars($row['no_bukti']) ?>
                </strong>
              </td>
              <td>
                <div style="font-weight: 600; color: var(--text-main);">
                  <?= htmlspecialchars($row['keterangan']) ?>
                </div>
              </td>
              <td>
                <span class="badge <?= $masuk > 0 ? 'badge-success' : 'badge-neutral' ?>" style="font-weight: 600; white-space: normal; text-align: left; display: inline-block; line-height: 1.25;">
                  <?= htmlspecialchars($row['kategori']) ?>
                </span>
              </td>
              
              <!-- Kas Masuk -->
              <td class="table-amount <?= $masuk > 0 ? 'text-green' : '' ?>" style="font-weight: 700; white-space: nowrap;">
                <?= $masuk > 0 ? nominal($masuk) : '' ?>
              </td>

              <!-- Kas Keluar -->
              <td class="table-amount <?= $keluar > 0 ? 'text-red' : '' ?>" style="font-weight: 700; white-space: nowrap;">
                <?= $keluar > 0 ? nominal($keluar) : '' ?>
              </td>

              <!-- Saldo -->
              <td class="table-amount" style="font-weight: 800; color: var(--secondary); white-space: nowrap;">
                <?= nominal($row['saldo']) ?>
              </td>

              <?php if ($canEditKas): ?>
              <!-- Aksi -->
              <td class="no-print tc nw">
                <div class="act-grp">
                  <button type="button" class="btn btn-secondary btn-sm btn-act-sec" title="Edit Transaksi"
                          onclick='bukaModalEditKas(<?= json_encode($row, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_HEX_AMP) ?>)'><svg class="ico"><use href="#i-pencil"/></svg></button>
                  <button type="button" class="btn btn-secondary btn-sm btn-act-sec-del" title="Hapus Transaksi"
                          onclick="hapusTransaksiBukuKas(<?= (int)$row['id'] ?>, '<?= htmlspecialchars(addslashes($row['no_bukti'])) ?>')"><svg class="ico"><use href="#i-del"/></svg></button>
                </div>
              </td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
          <tr id="kasBukuFilterEmptyRow" style="display: none;">
            <td colspan="<?= $canEditKas ? 8 : 7 ?>" style="text-align: center; padding: 28px; color: var(--text-subtle);">
              Tidak ada transaksi yang cocok dengan filter / pencarian tabel.
            </td>
          </tr>
        <?php endif; ?>
      </tbody>

      <!-- Footer Akumulasi Periode -->
      <tfoot>
        <tr style="background: #f1f5f9; font-weight: 800; border-top: 2px solid #cbd5e1;">
          <td colspan="4" style="padding: 14px 18px; text-transform: uppercase;">
            TOTAL MUTASI PERIODE INI (<?= htmlspecialchars($activeFilterLabel) ?>)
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
          <?php if ($canEditKas): ?>
          <td class="no-print"></td>
          <?php endif; ?>
        </tr>
      </tfoot>
    </table>
  </div>
  <div id="kasBukuPaginationBar" class="table-pagination-bar no-print" style="display: none;"></div>
</div>

<form method="POST" action="<?= $pageSelf ?>" id="formHapusBukuKas" style="display:none;">
  <?= csrf_field() ?>
  <input type="hidden" name="action" value="hapus_kas">
  <input type="hidden" name="id" id="hapus_buku_kas_id">
</form>

<!-- ========================================================================= -->
<!-- MODAL: TAMBAH TRANSAKSI KAS                                              -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="modalTambahKas">
  <div class="modal-card" style="max-width: 580px;">
    <div class="modal-header">
      <h3 style="margin: 0; font-weight: 800; color: var(--secondary);">
        + Input Transaksi <?= htmlspecialchars($pageTitle) ?>
      </h3>
      <button type="button" class="modal-close" onclick="closeModal('modalTambahKas')">&times;</button>
    </div>

    <form method="POST" action="<?= $pageSelf ?>" id="formTambahKas">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="tambah_kas">

      <div class="modal-body" style="padding: 20px 24px;">
        
        <!-- Jenis Arus Kas -->
        <div class="form-group">
          <label class="form-label">Jenis Arus Transaksi *</label>
          <div style="display: flex; gap: 14px; margin-top: 4px;">
            <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; padding: 8px 16px; border: 1px solid #cbd5e1; border-radius: 8px; flex: 1;" id="lblArusMasuk">
              <input type="radio" name="jenis_transaksi" value="masuk" checked onchange="toggleArusTransaksi('masuk', 'tambah')">
              <strong class="text-green">🟢 Kas Masuk (Penerimaan)</strong>
            </label>
            <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; padding: 8px 16px; border: 1px solid #cbd5e1; border-radius: 8px; flex: 1;" id="lblArusKeluar">
              <input type="radio" name="jenis_transaksi" value="keluar" onchange="toggleArusTransaksi('keluar', 'tambah')">
              <strong class="text-red">🔴 Kas Keluar (Pengeluaran)</strong>
            </label>
          </div>
        </div>

        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px;">
          <!-- Tanggal -->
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

          <!-- No. Bukti -->
          <div class="form-group">
            <label class="form-label">No. Bukti / Referensi *</label>
            <input type="text" name="no_bukti" id="inputNoBuktiTambah" class="form-control" value="<?= htmlspecialchars($rekomNoBuktiMasuk) ?>" required>
          </div>
        </div>

        <!-- Kategori Rekening (Dengan Kolom Pencarian Cepat) -->
        <div class="form-group" style="position: relative;">
          <label class="form-label">Kategori Rekening (Neraca & Laba/Rugi) *</label>
          <input type="hidden" name="kategori" id="hidden_kategori_tambah" required>

          <!-- Trigger Box Dropdown Pencarian -->
          <div id="kategoriTriggerTambah" tabindex="0" class="form-control" style="cursor: pointer; display: flex; align-items: center; justify-content: space-between; min-height: 42px; padding: 8px 12px; background: #fff; user-select: none;">
            <span id="kategoriTriggerTextTambah" style="color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; font-size: 0.88rem;">
              -- Cari & Pilih Kategori Rekening --
            </span>
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="color: var(--text-muted); flex-shrink: 0; margin-left: 8px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
          </div>

          <!-- Dropdown Menu dengan Search Bar -->
          <div id="kategoriMenuTambah" class="custom-search-dropdown-menu" style="display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1px solid var(--border-color); border-radius: var(--radius-sm); box-shadow: 0 10px 25px -5px rgba(0,0,0,0.18), 0 8px 10px -6px rgba(0,0,0,0.1); z-index: 1060; overflow: hidden;">
            <div style="padding: 10px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
              <div style="position: relative; display: flex; align-items: center;">
                <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="position: absolute; left: 10px; color: var(--text-muted); pointer-events: none;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                <input type="text" id="kategoriSearchTambah" class="form-control form-control-sm" placeholder="Ketik kode atau nama rekening (misal: bunga, kas, atk, gaji)..." style="padding-left: 32px; font-size: 0.84rem;" autocomplete="off">
              </div>
            </div>

            <div id="kategoriListTambah" style="max-height: 240px; overflow-y: auto;">
              <?php foreach ($kategoriGrouped as $grpTitle => $items): ?>
                <?php if (!empty($items)): ?>
                  <div class="kategori-group" style="border-bottom: 1px solid #f1f5f9;">
                    <div style="padding: 6px 12px; background: #f8fafc; font-size: 0.73rem; font-weight: 800; text-transform: uppercase; color: #475569; letter-spacing: 0.5px; border-top: 1px solid #e2e8f0; border-bottom: 1px solid #e2e8f0;">
                      <?= htmlspecialchars($grpTitle) ?>
                    </div>
                    <?php foreach ($items as $it): 
                      $searchKey = strtolower($it['val'] . ' ' . $it['kode'] . ' ' . $it['nama']);
                    ?>
                      <div class="kategori-opt-item-tambah" 
                           data-val="<?= htmlspecialchars($it['val']) ?>"
                           data-arus="<?= $it['arus'] ?>"
                           data-text="<?= htmlspecialchars($searchKey) ?>"
                           style="padding: 9px 14px; cursor: pointer; border-bottom: 1px solid #f8fafc; font-size: 0.85rem; transition: background 0.15s ease;"
                           onmouseover="this.style.backgroundColor='#f1f5f9'"
                           onmouseout="this.style.backgroundColor='#ffffff'">
                        <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px;">
                          <span style="font-weight: 600; color: var(--secondary);">
                            <?= htmlspecialchars($it['val']) ?>
                          </span>
                          <span class="badge <?= $it['arus'] === 'masuk' ? 'badge-success' : ($it['arus'] === 'keluar' ? 'badge-danger' : 'badge-neutral') ?>" style="font-size: 0.68rem; padding: 2px 6px; flex-shrink: 0;">
                            <?= ucfirst($it['arus']) ?>
                          </span>
                        </div>
                      </div>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
              <?php endforeach; ?>

              <div id="kategoriEmptyNoticeTambah" style="display: none; padding: 18px; text-align: center; color: var(--text-muted); font-size: 0.82rem;">
                Tidak ada rekening yang cocok dengan kata kunci pencarian.
              </div>
            </div>
          </div>

          <small style="color: var(--text-muted); font-size: 0.75rem; display: block; margin-top: 4px;">
            Pilihan bersumber langsung dari <a href="pengaturan.php?tab=neraca" target="_blank" tabindex="-1" style="color:var(--primary); text-decoration:underline;">Tab Neraca</a> dan <a href="pengaturan.php?tab=labarugi" target="_blank" tabindex="-1" style="color:var(--primary); text-decoration:underline;">Tab Laba/Rugi</a>.
          </small>
        </div>

        <!-- Nominal -->
        <div class="form-group">
          <label class="form-label">Nominal (Rp) *</label>
          <input type="text" name="nominal" class="form-control" placeholder="Rp 0" required oninput="formatRupiahInput(this)" style="font-size: 1.1rem; font-weight: 700;">
        </div>

        <!-- Keterangan -->
        <div class="form-group" style="margin-bottom: 0;">
          <label class="form-label">Keterangan Transaksi *</label>
          <textarea name="keterangan" class="form-control" rows="3" placeholder="Contoh: Pembelian perlengkapan kantor, penerimaan omset harian..." required></textarea>
        </div>

      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalTambahKas')">Batal</button>
        <button type="submit" class="btn btn-primary">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
          Simpan Transaksi
        </button>
      </div>
    </form>
  </div>
</div>

<!-- ========================================================================= -->
<!-- MODAL: EDIT TRANSAKSI KAS                                                -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="modalEditKas">
  <div class="modal-card" style="max-width: 580px;">
    <div class="modal-header">
      <h3 style="margin: 0; font-weight: 800; color: var(--secondary);">
        Edit Transaksi <?= htmlspecialchars($pageTitle) ?>
      </h3>
      <button type="button" class="modal-close" onclick="closeModal('modalEditKas')">&times;</button>
    </div>

    <form method="POST" action="<?= $pageSelf ?>" id="formEditKas">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="edit_kas">
      <input type="hidden" name="id" id="edit_id" value="">

      <div class="modal-body" style="padding: 20px 24px;">
        
        <!-- Jenis Arus Kas -->
        <div class="form-group">
          <label class="form-label">Jenis Arus Transaksi *</label>
          <div style="display: flex; gap: 14px; margin-top: 4px;">
            <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; padding: 8px 16px; border: 1px solid #cbd5e1; border-radius: 8px; flex: 1;" id="lblEditMasuk">
              <input type="radio" name="jenis_transaksi" id="edit_arus_masuk" value="masuk">
              <strong class="text-green">🟢 Kas Masuk</strong>
            </label>
            <label style="display: flex; align-items: center; gap: 8px; cursor: pointer; padding: 8px 16px; border: 1px solid #cbd5e1; border-radius: 8px; flex: 1;" id="lblEditKeluar">
              <input type="radio" name="jenis_transaksi" id="edit_arus_keluar" value="keluar">
              <strong class="text-red">🔴 Kas Keluar</strong>
            </label>
          </div>
        </div>

        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px;">
          <!-- Tanggal -->
          <div class="form-group">
            <label class="form-label">Tanggal Transaksi *</label>
            <div class="input-date-dmy" style="position: relative; display: flex; align-items: center;">
              <input type="text" name="tanggal" id="edit_tanggal" class="form-control date-dmy-input" placeholder="dd/mm/yyyy" maxlength="10" oninput="formatDmyInput(this)" required>
              <button type="button" class="btn-date-picker" onclick="triggerDatePicker(this)" style="position: absolute; right: 2px; background: none; border: none; padding: 6px 8px; cursor: pointer; color: var(--text-muted);" title="Buka Kalender">
                <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7V3m8 4V3m-9 8h10M5 21h14a2 2 0 002-2V7a2 2 0 00-2-2H5a2 2 0 00-2 2v12a2 2 0 002 2z"/></svg>
              </button>
              <input type="date" class="native-date-hidden" id="edit_tanggal_native" onchange="syncNativeToDmy(this)" style="position: absolute; right: 0; bottom: 0; width: 0; height: 0; opacity: 0; border: none; pointer-events: none;">
            </div>
          </div>

          <!-- No. Bukti -->
          <div class="form-group">
            <label class="form-label">No. Bukti / Referensi *</label>
            <input type="text" name="no_bukti" id="edit_no_bukti" class="form-control" required>
          </div>
        </div>

        <!-- Kategori Rekening (Dengan Kolom Pencarian Cepat) -->
        <div class="form-group" style="position: relative;">
          <label class="form-label">Kategori Rekening (Neraca & Laba/Rugi) *</label>
          <input type="hidden" name="kategori" id="hidden_kategori_edit" required>

          <!-- Trigger Box Dropdown Pencarian Edit -->
          <div id="kategoriTriggerEdit" tabindex="0" class="form-control" style="cursor: pointer; display: flex; align-items: center; justify-content: space-between; min-height: 42px; padding: 8px 12px; background: #fff; user-select: none;">
            <span id="kategoriTriggerTextEdit" style="color: var(--text-muted); white-space: nowrap; overflow: hidden; text-overflow: ellipsis; font-size: 0.88rem;">
              -- Cari & Pilih Kategori Rekening --
            </span>
            <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="color: var(--text-muted); flex-shrink: 0; margin-left: 8px;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 9l-7 7-7-7"/></svg>
          </div>

          <!-- Dropdown Menu dengan Search Bar Edit -->
          <div id="kategoriMenuEdit" class="custom-search-dropdown-menu" style="display: none; position: absolute; top: calc(100% + 4px); left: 0; right: 0; background: #fff; border: 1px solid var(--border-color); border-radius: var(--radius-sm); box-shadow: 0 10px 25px -5px rgba(0,0,0,0.18), 0 8px 10px -6px rgba(0,0,0,0.1); z-index: 1060; overflow: hidden;">
            <div style="padding: 10px; border-bottom: 1px solid var(--border-color); background: #f8fafc;">
              <div style="position: relative; display: flex; align-items: center;">
                <svg width="15" height="15" fill="none" stroke="currentColor" viewBox="0 0 24 24" style="position: absolute; left: 10px; color: var(--text-muted); pointer-events: none;"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M21 21l-6-6m2-5a7 7 0 11-14 0 7 7 0 0114 0z"/></svg>
                <input type="text" id="kategoriSearchEdit" class="form-control form-control-sm" placeholder="Ketik kode atau nama rekening..." style="padding-left: 32px; font-size: 0.84rem;" autocomplete="off">
              </div>
            </div>

            <div id="kategoriListEdit" style="max-height: 240px; overflow-y: auto;">
              <?php foreach ($kategoriGrouped as $grpTitle => $items): ?>
                <?php if (!empty($items)): ?>
                  <div class="kategori-group" style="border-bottom: 1px solid #f1f5f9;">
                    <div style="padding: 6px 12px; background: #f8fafc; font-size: 0.73rem; font-weight: 800; text-transform: uppercase; color: #475569; letter-spacing: 0.5px; border-top: 1px solid #e2e8f0; border-bottom: 1px solid #e2e8f0;">
                      <?= htmlspecialchars($grpTitle) ?>
                    </div>
                    <?php foreach ($items as $it): 
                      $searchKey = strtolower($it['val'] . ' ' . $it['kode'] . ' ' . $it['nama']);
                    ?>
                      <div class="kategori-opt-item-edit" 
                           data-val="<?= htmlspecialchars($it['val']) ?>"
                           data-arus="<?= $it['arus'] ?>"
                           data-text="<?= htmlspecialchars($searchKey) ?>"
                           style="padding: 9px 14px; cursor: pointer; border-bottom: 1px solid #f8fafc; font-size: 0.85rem; transition: background 0.15s ease;"
                           onmouseover="this.style.backgroundColor='#f1f5f9'"
                           onmouseout="this.style.backgroundColor='#ffffff'">
                        <div style="display: flex; justify-content: space-between; align-items: center; gap: 8px;">
                          <span style="font-weight: 600; color: var(--secondary);">
                            <?= htmlspecialchars($it['val']) ?>
                          </span>
                          <span class="badge <?= $it['arus'] === 'masuk' ? 'badge-success' : ($it['arus'] === 'keluar' ? 'badge-danger' : 'badge-neutral') ?>" style="font-size: 0.68rem; padding: 2px 6px; flex-shrink: 0;">
                            <?= ucfirst($it['arus']) ?>
                          </span>
                        </div>
                      </div>
                    <?php endforeach; ?>
                  </div>
                <?php endif; ?>
              <?php endforeach; ?>

              <div id="kategoriEmptyNoticeEdit" style="display: none; padding: 18px; text-align: center; color: var(--text-muted); font-size: 0.82rem;">
                Tidak ada rekening yang cocok dengan kata kunci pencarian.
              </div>
            </div>
          </div>
        </div>

        <!-- Nominal -->
        <div class="form-group">
          <label class="form-label">Nominal (Rp) *</label>
          <input type="text" name="nominal" id="edit_nominal" class="form-control" placeholder="Rp 0" required oninput="formatRupiahInput(this)" style="font-size: 1.1rem; font-weight: 700;">
        </div>

        <!-- Keterangan -->
        <div class="form-group" style="margin-bottom: 0;">
          <label class="form-label">Keterangan Transaksi *</label>
          <textarea name="keterangan" id="edit_keterangan" class="form-control" rows="3" required></textarea>
        </div>

      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalEditKas')">Batal</button>
        <button type="submit" class="btn btn-primary">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
          Perbarui Transaksi
        </button>
      </div>
    </form>
  </div>
</div>

<?php
$mutasiTargetOptions = [
    'kas_umum' => 'Kas Umum',
    'kas_bank' => 'Kas Bank',
    'kas_toko' => 'Kas Toko',
    'kas_sp'   => 'Kas SP (Simpan Pinjam)'
];
unset($mutasiTargetOptions[$tipeKas]);
?>
<!-- ========================================================================= -->
<!-- MODAL: MUTASI ANTAR KAS                                                  -->
<!-- ========================================================================= -->
<div class="modal-overlay" id="modalMutasiKas">
  <div class="modal-card" style="max-width: 580px;">
    <div class="modal-header">
      <h3 style="margin: 0; font-weight: 800; color: var(--secondary);">
        🔁 Mutasi Antar Kas Koperasi (<?= htmlspecialchars($pageTitle) ?>)
      </h3>
      <button type="button" class="modal-close" onclick="closeModal('modalMutasiKas')">&times;</button>
    </div>

    <form method="POST" action="<?= $pageSelf ?>" id="formMutasiKas">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="mutasi_kas">

      <div class="modal-body" style="padding: 20px 24px;">
        <div style="background: #f0f9ff; border: 1px solid #bae6fd; border-radius: 8px; padding: 12px 14px; margin-bottom: 16px; font-size: 0.85rem; color: #0369a1; line-height: 1.5;">
          <strong>ℹ Info Mutasi Otomatis:</strong> Setiap mutasi antar kas yang dicatat di sini akan otomatis membuat catatan berpasangan di unit kas tujuan/sumber secara seimbang (double-entry).
        </div>

        <!-- Arah Mutasi -->
        <div class="form-group">
          <label class="form-label">Arah Aliran Mutasi *</label>
          <div style="display: flex; flex-direction: column; gap: 8px; margin-top: 4px;">
            <label style="display: flex; align-items: center; gap: 10px; cursor: pointer; padding: 10px 14px; border: 1px solid #cbd5e1; border-radius: 8px; background: #fff;" id="lblArahKeluar">
              <input type="radio" name="arah_mutasi" value="keluar" checked onchange="updateMutasiPreview()">
              <div>
                <strong style="color: #dc2626;">Kas Keluar dari <?= htmlspecialchars($pageTitle) ?> &rarr; Masuk ke Unit Kas Terkait</strong>
                <div style="font-size: 0.78rem; color: var(--text-muted);">Saldo <?= htmlspecialchars($pageTitle) ?> berkurang, Kas tujuan bertambah</div>
              </div>
            </label>
            <label style="display: flex; align-items: center; gap: 10px; cursor: pointer; padding: 10px 14px; border: 1px solid #cbd5e1; border-radius: 8px; background: #fff;" id="lblArahMasuk">
              <input type="radio" name="arah_mutasi" value="masuk" onchange="updateMutasiPreview()">
              <div>
                <strong style="color: #16a34a;">Kas Masuk ke <?= htmlspecialchars($pageTitle) ?> &larr; Diambil dari Unit Kas Terkait</strong>
                <div style="font-size: 0.78rem; color: var(--text-muted);">Saldo <?= htmlspecialchars($pageTitle) ?> bertambah, Kas sumber berkurang</div>
              </div>
            </label>
          </div>
        </div>

        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px;">
          <!-- Unit Kas Terkait -->
          <div class="form-group">
            <label class="form-label">Unit Kas Terkait *</label>
            <select name="kas_terkait" id="mutasi_kas_terkait" class="form-select" required onchange="updateMutasiPreview()" style="font-weight: 600;">
              <?php foreach ($mutasiTargetOptions as $tKey => $tLabel): ?>
                <option value="<?= htmlspecialchars($tKey) ?>"><?= htmlspecialchars($tLabel) ?></option>
              <?php endforeach; ?>
            </select>
          </div>

          <!-- No. Bukti -->
          <div class="form-group">
            <label class="form-label">No. Bukti Mutasi *</label>
            <input type="text" name="no_bukti" id="inputNoBuktiMut" class="form-control" value="<?= htmlspecialchars($rekomNoBuktiMut) ?>" required>
          </div>
        </div>

        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 14px;">
          <!-- Tanggal -->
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

          <!-- Nominal -->
          <div class="form-group">
            <label class="form-label">Nominal Mutasi (Rp) *</label>
            <input type="text" name="nominal" id="mutasi_nominal" class="form-control" placeholder="Rp 0" required oninput="formatRupiahInput(this); updateMutasiPreview();" style="font-size: 1.05rem; font-weight: 700;">
          </div>
        </div>

        <!-- Keterangan -->
        <div class="form-group" style="margin-bottom: 8px;">
          <label class="form-label">Keterangan</label>
          <input type="text" name="keterangan" id="mutasi_keterangan" class="form-control" placeholder="Contoh: Setor tunai ke rekening bank operasional, alokasi kas kasir toko..." oninput="updateMutasiPreview()">
        </div>

        <!-- Live Preview Efek Pembukuan -->
        <div id="mutasiPreviewBox" style="background: #f8fafc; border: 1px dashed #cbd5e1; border-radius: 8px; padding: 12px; font-size: 0.82rem; color: #334155;">
          <strong>Simulasi Pembukuan Berpasangan:</strong>
          <div id="mutasiPreviewText" style="margin-top: 4px; line-height: 1.4;"></div>
        </div>

      </div>

      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalMutasiKas')">Batal</button>
        <button type="submit" class="btn btn-primary" style="background: #0284c7; border-color: #0284c7;">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M8 7h12m0 0l-4-4m4 4l-4 4m0 6H4m0 0l4 4m-4-4l4-4"/></svg>
          Proses Mutasi Kas
        </button>
      </div>
    </form>
  </div>
</div>

<script>
const namaKasSaatIni = <?= json_encode($pageTitle) ?>;
const rekomMasuk = <?= json_encode($rekomNoBuktiMasuk) ?>;
const rekomKeluar = <?= json_encode($rekomNoBuktiKeluar) ?>;
const rekomMut = <?= json_encode($rekomNoBuktiMut) ?>;

function bukaModalMutasiKas() {
  const form = document.getElementById('formMutasiKas');
  if (form) form.reset();
  const inputBukti = document.getElementById('inputNoBuktiMut');
  if (inputBukti) inputBukti.value = rekomMut;
  updateMutasiPreview();
  openModal('modalMutasiKas');
}

function updateMutasiPreview() {
  const arahEl = document.querySelector('#formMutasiKas input[name="arah_mutasi"]:checked');
  const arah = arahEl ? arahEl.value : 'keluar';
  const selectTerkait = document.getElementById('mutasi_kas_terkait');
  const namaTerkait = selectTerkait ? selectTerkait.options[selectTerkait.selectedIndex].text : 'Unit Kas Terkait';
  const nomEl = document.getElementById('mutasi_nominal');
  const nom = (nomEl && nomEl.value && nomEl.value.trim() !== '') ? nomEl.value : 'Rp 0';
  const previewDiv = document.getElementById('mutasiPreviewText');

  if (!previewDiv) return;

  if (arah === 'keluar') {
    previewDiv.innerHTML = `
      <div style="color: #dc2626;">&bull; <strong>${namaKasSaatIni}:</strong> Kas Keluar sebesar <strong>${nom}</strong></div>
      <div style="color: #16a34a; margin-top: 2px;">&bull; <strong>${namaTerkait}:</strong> Kas Masuk sebesar <strong>${nom}</strong> (Otomatis tercatat)</div>
    `;
  } else {
    previewDiv.innerHTML = `
      <div style="color: #16a34a;">&bull; <strong>${namaKasSaatIni}:</strong> Kas Masuk sebesar <strong>${nom}</strong></div>
      <div style="color: #dc2626; margin-top: 2px;">&bull; <strong>${namaTerkait}:</strong> Kas Keluar sebesar <strong>${nom}</strong> (Otomatis tercatat)</div>
    `;
  }
}

function bukaModalTambahKas() {
  const form = document.getElementById('formTambahKas');
  if (form) form.reset();
  
  document.getElementById('hidden_kategori_tambah').value = '';
  const trigText = document.getElementById('kategoriTriggerTextTambah');
  if (trigText) {
    trigText.textContent = '-- Cari & Pilih Kategori Rekening --';
    trigText.style.color = 'var(--text-muted)';
    trigText.style.fontWeight = 'normal';
  }

  const radioMasuk = document.querySelector('#formTambahKas input[name="jenis_transaksi"][value="masuk"]');
  if (radioMasuk) radioMasuk.checked = true;
  toggleArusTransaksi('masuk', 'tambah');

  openModal('modalTambahKas');
}

function toggleArusTransaksi(arus, mode) {
  if (mode === 'tambah') {
    const inputBukti = document.getElementById('inputNoBuktiTambah');
    if (inputBukti) {
      if (arus === 'masuk') {
        inputBukti.value = rekomMasuk;
      } else {
        inputBukti.value = rekomKeluar;
      }
    }
  }
}

function setupSearchableDropdown(type) {
  const isTambah = (type === 'tambah');
  const trigger = document.getElementById(isTambah ? 'kategoriTriggerTambah' : 'kategoriTriggerEdit');
  const menu = document.getElementById(isTambah ? 'kategoriMenuTambah' : 'kategoriMenuEdit');
  const searchInput = document.getElementById(isTambah ? 'kategoriSearchTambah' : 'kategoriSearchEdit');
  const emptyNotice = document.getElementById(isTambah ? 'kategoriEmptyNoticeTambah' : 'kategoriEmptyNoticeEdit');
  const hiddenInput = document.getElementById(isTambah ? 'hidden_kategori_tambah' : 'hidden_kategori_edit');
  const triggerText = document.getElementById(isTambah ? 'kategoriTriggerTextTambah' : 'kategoriTriggerTextEdit');
  const itemClass = isTambah ? '.kategori-opt-item-tambah' : '.kategori-opt-item-edit';

  if (!trigger || !menu) return;

  function openKategoriMenu() {
    document.querySelectorAll('.custom-search-dropdown-menu').forEach(m => m.style.display = 'none');
    menu.style.display = 'block';
    if (searchInput) {
      searchInput.value = '';
      filterKategoriList('');
      setTimeout(() => searchInput.focus(), 20);
    }
  }

  trigger.setAttribute('tabindex', '0');
  let suppressFocusOpen = false;

  trigger.addEventListener('mousedown', function() {
    suppressFocusOpen = true;
    setTimeout(() => { suppressFocusOpen = false; }, 200);
  });

  trigger.addEventListener('click', function(e) {
    e.stopPropagation();
    const isVisible = (menu.style.display === 'block');
    if (isVisible) {
      menu.style.display = 'none';
    } else {
      openKategoriMenu();
    }
  });

  // Saat pindah fokus via Tab dari kolom No. Bukti ke kolom Rekening, langsung buka dropdown agar bisa pilih dengan panah
  trigger.addEventListener('focus', function() {
    if (!suppressFocusOpen && menu.style.display !== 'block') {
      openKategoriMenu();
    }
  });

  trigger.addEventListener('keydown', function(e) {
    if (e.key === 'ArrowDown' || e.key === 'ArrowUp' || e.key === ' ') {
      e.preventDefault();
      openKategoriMenu();
    } else if (e.key === 'Enter') {
      e.preventDefault();
      if (menu.style.display !== 'block') {
        const frm = trigger.closest('form');
        if (hiddenInput && hiddenInput.value && frm) {
          if (typeof frm.requestSubmit === 'function') frm.requestSubmit();
          else frm.submit();
        } else {
          openKategoriMenu();
        }
      }
    }
  });

  // Pastikan Tab dari No. Bukti langsung melompat ke kolom Rekening
  const buktiEl = isTambah ? document.getElementById('inputNoBuktiTambah') : document.getElementById('edit_no_bukti');
  if (buktiEl) {
    buktiEl.addEventListener('keydown', function(e) {
      if (e.key === 'Tab' && !e.shiftKey) {
        e.preventDefault();
        openKategoriMenu();
      }
    });
  }

  if (searchInput) {
    searchInput.addEventListener('click', function(e) { e.stopPropagation(); });
    searchInput.addEventListener('input', function() {
      filterKategoriList(this.value.trim().toLowerCase());
    });
    // Tab dari search rekening menutup menu dan lanjut ke Nominal
    searchInput.addEventListener('keydown', function(e) {
      if (e.key === 'Tab') {
        menu.style.display = 'none';
        if (!e.shiftKey) {
          const frm = searchInput.closest('form');
          const nomInp = frm ? frm.querySelector('input[name="nominal"]') : null;
          if (nomInp) {
            e.preventDefault();
            nomInp.focus();
          }
        }
      }
    });

    if (typeof initSearchDropdownKeyNav === 'function') {
      initSearchDropdownKeyNav({
        input: searchInput,
        list: menu,
        itemSelector: itemClass,
        onEscape: () => { menu.style.display = 'none'; suppressFocusOpen = true; trigger.focus(); setTimeout(() => { suppressFocusOpen = false; }, 100); }
      });
    }
  }

  // Enter di kolom Keterangan -> submit form; Shift+Enter -> baris baru
  const formEl = trigger.closest('form');
  if (formEl && !formEl.dataset.ketEnterBound) {
    formEl.dataset.ketEnterBound = '1';
    const ketArea = formEl.querySelector('textarea[name="keterangan"]');
    if (ketArea) {
      ketArea.addEventListener('keydown', function(e) {
        if (e.key === 'Enter' && !e.shiftKey) {
          e.preventDefault();
          if (typeof formEl.requestSubmit === 'function') formEl.requestSubmit();
          else formEl.submit();
        }
      });
    }
  }

  function filterKategoriList(keyword) {
    let totalVisible = 0;
    const groups = menu.querySelectorAll('.kategori-group');
    groups.forEach(grp => {
      let groupVisible = 0;
      const items = grp.querySelectorAll(itemClass);
      items.forEach(it => {
        const text = it.getAttribute('data-text') || '';
        if (keyword === '' || text.includes(keyword)) {
          it.style.display = 'block';
          groupVisible++;
          totalVisible++;
        } else {
          it.style.display = 'none';
        }
      });
      grp.style.display = (groupVisible > 0) ? 'block' : 'none';
    });

    if (emptyNotice) {
      emptyNotice.style.display = (totalVisible === 0) ? 'block' : 'none';
    }
  }

  const allItems = menu.querySelectorAll(itemClass);
  allItems.forEach(it => {
    it.addEventListener('click', function(e) {
      e.stopPropagation();
      const val = this.getAttribute('data-val');
      const arus = this.getAttribute('data-arus');

      if (hiddenInput) hiddenInput.value = val;
      if (triggerText) {
        triggerText.textContent = val;
        triggerText.style.color = 'var(--secondary)';
        triggerText.style.fontWeight = '700';
      }
      menu.style.display = 'none';

      // Auto check radio jika ada ketentuan arus kas
      if (isTambah) {
        if (arus === 'masuk') {
          const radio = document.querySelector('#formTambahKas input[name="jenis_transaksi"][value="masuk"]');
          if (radio) { radio.checked = true; toggleArusTransaksi('masuk', 'tambah'); }
        } else if (arus === 'keluar') {
          const radio = document.querySelector('#formTambahKas input[name="jenis_transaksi"][value="keluar"]');
          if (radio) { radio.checked = true; toggleArusTransaksi('keluar', 'tambah'); }
        }
      } else {
        if (arus === 'masuk') {
          const radio = document.getElementById('edit_arus_masuk');
          if (radio) radio.checked = true;
        } else if (arus === 'keluar') {
          const radio = document.getElementById('edit_arus_keluar');
          if (radio) radio.checked = true;
        }
      }

      // Setelah memilih rekening, langsung fokus ke kolom Nominal agar alur ketik cepat
      const parentForm = trigger.closest('form');
      const nominalInp = parentForm ? parentForm.querySelector('input[name="nominal"]') : null;
      if (nominalInp) {
        setTimeout(() => { nominalInp.focus(); nominalInp.select(); }, 20);
      }
    });
  });
}

document.addEventListener('DOMContentLoaded', function() {
  setupSearchableDropdown('tambah');
  setupSearchableDropdown('edit');

  // Tutup dropdown jika klik di luar
  document.addEventListener('click', function(e) {
    document.querySelectorAll('.custom-search-dropdown-menu').forEach(m => {
      m.style.display = 'none';
    });
  });

  // Validasi form tambah agar kategori wajib dipilih
  const formTambah = document.getElementById('formTambahKas');
  if (formTambah) {
    formTambah.addEventListener('submit', function(e) {
      const kat = document.getElementById('hidden_kategori_tambah').value.trim();
      if (!kat) {
        e.preventDefault();
        showAppAlert('Silakan cari dan pilih kategori rekening terlebih dahulu.');
        document.getElementById('kategoriTriggerTambah').click();
      }
    });
  }

  // Validasi form edit agar kategori wajib dipilih
  const formEdit = document.getElementById('formEditKas');
  if (formEdit) {
    formEdit.addEventListener('submit', function(e) {
      const kat = document.getElementById('hidden_kategori_edit').value.trim();
      if (!kat) {
        e.preventDefault();
        showAppAlert('Silakan cari dan pilih kategori rekening terlebih dahulu.');
        document.getElementById('kategoriTriggerEdit').click();
      }
    });
  }
});

function hapusTransaksiBukuKas(id, noBukti) {
  showAppConfirm('Apakah Anda yakin ingin menghapus transaksi bukti ' + noBukti + '?', function() {
    document.getElementById('hapus_buku_kas_id').value = id;
    document.getElementById('formHapusBukuKas').submit();
  }, 'Hapus Transaksi', 'Ya, Hapus');
}

function bukaModalEditKas(data) {
  document.getElementById('edit_id').value = data.id || '';
  
  // Format tanggal dd/mm/yyyy
  if (data.tanggal) {
    const parts = data.tanggal.split('-');
    if (parts.length === 3) {
      document.getElementById('edit_tanggal').value = parts[2] + '/' + parts[1] + '/' + parts[0];
      document.getElementById('edit_tanggal_native').value = data.tanggal;
    }
  }

  document.getElementById('edit_no_bukti').value = data.no_bukti || '';
  
  // Set kategori pada searchable dropdown edit
  const kat = data.kategori || '';
  document.getElementById('hidden_kategori_edit').value = kat;
  const trigText = document.getElementById('kategoriTriggerTextEdit');
  if (trigText) {
    trigText.textContent = kat ? kat : '-- Cari & Pilih Kategori Rekening --';
    trigText.style.color = kat ? 'var(--secondary)' : 'var(--text-muted)';
    trigText.style.fontWeight = kat ? '700' : 'normal';
  }

  document.getElementById('edit_keterangan').value = data.keterangan || '';

  const masuk = parseFloat(data.kas_masuk) || 0;
  const keluar = parseFloat(data.kas_keluar) || 0;
  const nominal = masuk > 0 ? masuk : keluar;
  
  document.getElementById('edit_nominal').value = 'Rp ' + Math.round(nominal).toLocaleString('id-ID');

  if (masuk > 0) {
    document.getElementById('edit_arus_masuk').checked = true;
  } else {
    document.getElementById('edit_arus_keluar').checked = true;
  }

  openModal('modalEditKas');
}

// Excel-Style Sort, AutoFilter & Pagination (assets/js/excel-filter.js)
document.addEventListener('DOMContentLoaded', function() {
  if (typeof initExcelTableFilter !== 'function') return;
  const bukuKasExcel = initExcelTableFilter({
    tableId: 'tableBukuKas',
    rowSelector: 'tr.buku-kas-data-row',
    emptyRowId: 'kasBukuFilterEmptyRow',
    quickSearchId: 'kasBukuQuickSearch',
    resetBtnId: 'btnResetExcelBukuKas',
    visibleCountId: 'kasBukuVisibleCount',
    totalSuffixId: 'kasBukuTotalCountSuffix',
    freezeContainerId: 'kasBukuFreezeContainer',
    paginationId: 'kasBukuPaginationBar',
    defaultPageSize: 100,
    columns: {
      tanggal:  { label: 'Tanggal', type: 'date' },
      kategori: { label: 'Kategori', type: 'text' }
    }
  });
  window.resetAllBukuKasExcelFilters = function() {
    if (bukuKasExcel) bukuKasExcel.resetAll();
  };
});
</script>

<?php include __DIR__ . '/footer.php'; ?>

