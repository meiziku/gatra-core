<?php
/**
 * Endpoint AJAX On-Demand untuk Modal Detail & Edit Baris
 * Memangkas ribuan KB inline JSON & atribut onclick di halaman tabel Admin
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/helper.php';

if (ob_get_level()) {
    ob_end_clean();
}

// Cek otorisasi admin (kembalikan 401 JSON jika sesi habis)
if (!is_logged_in() || !is_admin_role($_SESSION['role'] ?? '')) {
    http_response_code(401);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(['error' => 'Sesi admin telah berakhir. Silakan login kembali.']);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, private');

$type = trim($_GET['type'] ?? '');

function ajax_parse_potongan_ket($ketRaw, $fallbackDate) {
    $ketRaw = trim($ketRaw ?? '');
    $metode = (stripos($ketRaw, 'tpp') !== false) ? 'TPP' : 'Gaji';
    $bulan = (int)date('n', strtotime($fallbackDate));
    $tahun = (int)date('Y', strtotime($fallbackDate));
    $bulanMap = [
        'januari' => 1, 'februari' => 2, 'maret' => 3, 'april' => 4,
        'mei' => 5, 'juni' => 6, 'juli' => 7, 'agustus' => 8,
        'september' => 9, 'oktober' => 10, 'november' => 11, 'desember' => 12
    ];
    if (preg_match('/(Januari|Februari|Maret|April|Mei|Juni|Juli|Agustus|September|Oktober|November|Desember)\s+(\d{4})/i', $ketRaw, $m)) {
        $bName = strtolower($m[1]);
        if (isset($bulanMap[$bName])) $bulan = $bulanMap[$bName];
        $tahun = (int)$m[2];
    }
    return ['metode' => $metode, 'bulan' => $bulan, 'tahun' => $tahun];
}

function ajax_fmt_nominal_in_text($text) {
    return preg_replace_callback('/\b(Pokok|Bunga|Jasa)\s*:\s*(-?[0-9]+(?:[.,][0-9]+)?)/i', function($m) {
        $val = (float)str_replace(',', '.', $m[2]);
        return $m[1] . ': ' . number_format($val, 0, ',', '.');
    }, (string)$text);
}

try {
    // =========================================================================
    // 1. EDIT ANGGOTA
    // =========================================================================
    if ($type === 'edit_anggota') {
        $id = (int)($_GET['id'] ?? 0);
        $stmt = $db->prepare("SELECT a.*, u.username FROM anggota a LEFT JOIN users u ON a.user_id = u.id WHERE a.id = ? LIMIT 1");
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$row) { http_response_code(404); echo json_encode(['error' => 'Anggota tidak ditemukan']); exit; }
        echo json_encode($row, JSON_UNESCAPED_UNICODE);
        exit;
    }

    // =========================================================================
    // 2. EDIT SIMPANAN
    // =========================================================================
    if ($type === 'edit_simpanan') {
        $id = (int)($_GET['id'] ?? 0);
        $stmt = $db->prepare("
            SELECT s.*, a.nama AS nama_anggota, a.no_anggota
            FROM simpanan s
            JOIN anggota a ON s.anggota_id = a.id
            WHERE s.id = ? LIMIT 1
        ");
        $stmt->execute([$id]);
        $s = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$s) { http_response_code(404); echo json_encode(['error' => 'Transaksi simpanan tidak ditemukan']); exit; }
        echo json_encode([
            'id'                => (int)$s['id'],
            'anggota_id'        => (int)$s['anggota_id'],
            'nama_anggota'      => $s['nama_anggota'],
            'no_anggota'        => $s['no_anggota'],
            'jenis_simpanan'    => $s['jenis_simpanan'],
            'tipe_transaksi'    => $s['tipe_transaksi'],
            'nominal'           => (float)$s['nominal'],
            'nominal_formatted' => number_format((float)$s['nominal'], 0, ',', '.'),
            'tanggal'           => date('d/m/Y', strtotime($s['tanggal'])),
            'tanggal_ymd'       => $s['tanggal'],
            'keterangan'        => $s['keterangan'] ?? ''
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // =========================================================================
    // 3. EDIT ANGSURAN
    // =========================================================================
    if ($type === 'edit_angsuran') {
        $id = (int)($_GET['id'] ?? 0);
        $stmt = $db->prepare("
            SELECT a.*, p.no_pinjaman, p.lama_bulan, ag.nama AS nama_anggota, ag.no_anggota
            FROM angsuran a
            JOIN pinjaman p ON a.pinjaman_id = p.id
            JOIN anggota ag ON p.anggota_id = ag.id
            WHERE a.id = ? LIMIT 1
        ");
        $stmt->execute([$id]);
        $a = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$a) { http_response_code(404); echo json_encode(['error' => 'Transaksi angsuran tidak ditemukan']); exit; }
        echo json_encode([
            'id'                       => (int)$a['id'],
            'pinjaman_id'              => (int)$a['pinjaman_id'],
            'no_pinjaman'              => $a['no_pinjaman'],
            'nama_anggota'             => $a['nama_anggota'],
            'no_anggota'               => $a['no_anggota'],
            'angsuran_ke'              => (int)$a['angsuran_ke'],
            'lama_bulan'               => (int)$a['lama_bulan'],
            'angsuran_pokok'           => (float)$a['angsuran_pokok'],
            'angsuran_pokok_formatted' => number_format((float)$a['angsuran_pokok'], 0, ',', '.'),
            'angsuran_bunga'           => (float)$a['angsuran_bunga'],
            'angsuran_bunga_formatted' => number_format((float)$a['angsuran_bunga'], 0, ',', '.'),
            'jumlah_bayar'             => (float)$a['jumlah_bayar'],
            'jumlah_bayar_formatted'   => number_format((float)$a['jumlah_bayar'], 0, ',', '.'),
            'tanggal_bayar'            => date('d/m/Y', strtotime($a['tanggal_bayar'])),
            'tanggal_bayar_ymd'        => $a['tanggal_bayar'],
            'keterangan'               => $a['keterangan'] ?? ''
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // =========================================================================
    // 4. EDIT POTONGAN (simpanan / simpanan_pendidikan / angsuran)
    // =========================================================================
    if ($type === 'edit_potongan') {
        $modul = $_GET['modul'] ?? '';
        $id = (int)($_GET['id'] ?? 0);

        if ($modul === 'simpanan') {
            $stmt = $db->prepare("
                SELECT s.*, a.nama AS nama_anggota, a.no_anggota
                FROM simpanan s JOIN anggota a ON s.anggota_id = a.id
                WHERE s.id = ? LIMIT 1
            ");
            $stmt->execute([$id]);
            $s = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$s) { http_response_code(404); echo json_encode(['error' => 'Data tidak ditemukan']); exit; }
            $pk = ajax_parse_potongan_ket($s['keterangan'] ?? '', $s['tanggal']);
            $nom = (float)$s['nominal'];
            echo json_encode([
                'modul'                  => 'simpanan',
                'id'                     => (int)$s['id'],
                'anggota_id'             => (int)$s['anggota_id'],
                'simpanan_pendidikan_id' => 0,
                'setoran_ke'             => 1,
                'pinjaman_id'            => 0,
                'nama_anggota'           => $s['nama_anggota'],
                'no_anggota'             => $s['no_anggota'],
                'jenis'                  => label_jenis_simpanan($s['jenis_simpanan']),
                'jenis_simpanan'         => $s['jenis_simpanan'],
                'angsuran_ke'            => 1,
                'lama_bulan'             => 0,
                'nominal'                => $nom,
                'nominal_formatted'      => number_format($nom, 0, ',', '.'),
                'pokok_formatted'        => '0',
                'jasa_formatted'         => '0',
                'tanggal_dmy'            => tgl_dmy($s['tanggal']),
                'tanggal_ymd'            => $s['tanggal'],
                'metode'                 => $pk['metode'],
                'bulan'                  => $pk['bulan'],
                'tahun'                  => $pk['tahun'],
                'catatan'                => ''
            ], JSON_UNESCAPED_UNICODE);
            exit;
        } elseif ($modul === 'simpanan_pendidikan') {
            $stmt = $db->prepare("
                SELECT sps.*, sp.no_rekening, sp.tenor_bulan, sp.anggota_id, a.nama AS nama_anggota, a.no_anggota
                FROM simpanan_pendidikan_setoran sps
                JOIN simpanan_pendidikan sp ON sps.simpanan_pendidikan_id = sp.id
                JOIN anggota a ON sp.anggota_id = a.id
                WHERE sps.id = ? LIMIT 1
            ");
            $stmt->execute([$id]);
            $sp = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$sp) { http_response_code(404); echo json_encode(['error' => 'Data tidak ditemukan']); exit; }
            $pk = ajax_parse_potongan_ket($sp['keterangan'] ?? '', $sp['tanggal_bayar']);
            $nom = (float)$sp['nominal'];
            echo json_encode([
                'modul'                  => 'simpanan_pendidikan',
                'id'                     => (int)$sp['id'],
                'anggota_id'             => (int)$sp['anggota_id'],
                'simpanan_pendidikan_id' => (int)$sp['simpanan_pendidikan_id'],
                'setoran_ke'             => (int)$sp['setoran_ke'],
                'pinjaman_id'            => 0,
                'nama_anggota'           => $sp['nama_anggota'],
                'no_anggota'             => $sp['no_anggota'],
                'jenis'                  => $sp['no_rekening'],
                'jenis_simpanan'         => '',
                'angsuran_ke'            => 1,
                'lama_bulan'             => (int)$sp['tenor_bulan'],
                'nominal'                => $nom,
                'nominal_formatted'      => number_format($nom, 0, ',', '.'),
                'pokok_formatted'        => '0',
                'jasa_formatted'         => '0',
                'tanggal_dmy'            => tgl_dmy($sp['tanggal_bayar']),
                'tanggal_ymd'            => $sp['tanggal_bayar'],
                'metode'                 => $pk['metode'],
                'bulan'                  => $pk['bulan'],
                'tahun'                  => $pk['tahun'],
                'catatan'                => $sp['catatan'] ?? ''
            ], JSON_UNESCAPED_UNICODE);
            exit;
        } elseif ($modul === 'angsuran') {
            $stmt = $db->prepare("
                SELECT ag.*, p.no_pinjaman, p.lama_bulan, p.anggota_id, a.nama AS nama_anggota, a.no_anggota
                FROM angsuran ag
                JOIN pinjaman p ON ag.pinjaman_id = p.id
                JOIN anggota a ON p.anggota_id = a.id
                WHERE ag.id = ? LIMIT 1
            ");
            $stmt->execute([$id]);
            $ag = $stmt->fetch(PDO::FETCH_ASSOC);
            if (!$ag) { http_response_code(404); echo json_encode(['error' => 'Data tidak ditemukan']); exit; }
            $pk = ajax_parse_potongan_ket($ag['keterangan'] ?? '', $ag['tanggal_bayar']);
            $nom = (float)$ag['jumlah_bayar'];
            echo json_encode([
                'modul'                  => 'angsuran',
                'id'                     => (int)$ag['id'],
                'anggota_id'             => (int)$ag['anggota_id'],
                'simpanan_pendidikan_id' => 0,
                'setoran_ke'             => 1,
                'pinjaman_id'            => (int)$ag['pinjaman_id'],
                'nama_anggota'           => $ag['nama_anggota'],
                'no_anggota'             => $ag['no_anggota'],
                'jenis'                  => $ag['no_pinjaman'],
                'jenis_simpanan'         => '',
                'angsuran_ke'            => (int)$ag['angsuran_ke'],
                'lama_bulan'             => (int)$ag['lama_bulan'],
                'nominal'                => $nom,
                'nominal_formatted'      => number_format($nom, 0, ',', '.'),
                'pokok_formatted'        => number_format((float)$ag['angsuran_pokok'], 0, ',', '.'),
                'jasa_formatted'         => number_format((float)$ag['angsuran_bunga'], 0, ',', '.'),
                'tanggal_dmy'            => tgl_dmy($ag['tanggal_bayar']),
                'tanggal_ymd'            => $ag['tanggal_bayar'],
                'metode'                 => $pk['metode'],
                'bulan'                  => $pk['bulan'],
                'tahun'                  => $pk['tahun'],
                'catatan'                => ''
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
        http_response_code(400);
        echo json_encode(['error' => 'Modul tidak dikenali']);
        exit;
    }

    // =========================================================================
    // 5. DETAIL PINJAMAN (Modal Detail Portofolio Pinjaman di admin/pinjaman.php)
    // =========================================================================
    if ($type === 'pinjaman') {
        $id = (int)($_GET['id'] ?? 0);
        $stmt = $db->prepare("
            SELECT p.*, a.nama AS nama_anggota, a.no_anggota,
                   COALESCE(SUM(ag.jumlah_bayar), 0) AS total_dibayar,
                   COALESCE(SUM(ag.angsuran_pokok), 0) AS pokok_dibayar,
                   COUNT(ag.id) AS kali_angsuran
            FROM pinjaman p
            JOIN anggota a ON p.anggota_id = a.id
            LEFT JOIN angsuran ag ON p.id = ag.pinjaman_id
            WHERE p.id = ?
            GROUP BY p.id
            LIMIT 1
        ");
        $stmt->execute([$id]);
        $p = $stmt->fetch(PDO::FETCH_ASSOC);
        if (!$p) { http_response_code(404); echo json_encode(['error' => 'Pinjaman tidak ditemukan']); exit; }

        $stmtR = $db->prepare("SELECT * FROM angsuran WHERE pinjaman_id = ? ORDER BY angsuran_ke ASC, tanggal_bayar ASC, id ASC");
        $stmtR->execute([$id]);
        $riwayat = $stmtR->fetchAll(PDO::FETCH_ASSOC);

        $sisaP = (float)$p['jumlah_pinjaman'] - (float)$p['pokok_dibayar'];
        $sisaT = (float)$p['total_harus_dibayar'] - (float)$p['total_dibayar'];
        $isLun = ($sisaP <= 0) || ($p['status'] === 'lunas');

        $sisaRun = (float)$p['jumlah_pinjaman'];
        $outRiwayat = [];
        foreach ($riwayat as $a) {
            $sisaRun -= (float)$a['angsuran_pokok'];
            $outRiwayat[] = [
                'id'             => (int)$a['id'],
                'pinjaman_id'    => (int)$a['pinjaman_id'],
                'ke'             => (int)$a['angsuran_ke'],
                'tanggal'        => date('d/m/Y', strtotime($a['tanggal_bayar'])),
                'tanggal_ymd'    => $a['tanggal_bayar'],
                'pokok'          => nominal($a['angsuran_pokok']),
                'pokok_raw'      => (float)$a['angsuran_pokok'],
                'bunga'          => nominal($a['angsuran_bunga']),
                'bunga_raw'      => (float)$a['angsuran_bunga'],
                'total'          => nominal($a['jumlah_bayar']),
                'sisa'           => nominal($sisaRun),
                'sisa_raw'       => $sisaRun,
                'keterangan'     => !empty($a['keterangan']) ? $a['keterangan'] : '-',
                'keterangan_raw' => (string)($a['keterangan'] ?? ''),
                'petugas'        => !empty($a['petugas']) ? $a['petugas'] : '-'
            ];
        }

        echo json_encode([
            'id'                     => (int)$p['id'],
            'no_pinjaman'            => $p['no_pinjaman'],
            'nama_anggota'           => $p['nama_anggota'],
            'no_anggota'             => $p['no_anggota'] ?? '-',
            'jumlah_pinjaman'        => rupiah($p['jumlah_pinjaman']),
            'lama_bulan'             => (int)$p['lama_bulan'] . ' Bulan',
            'bunga_persen'           => $p['bunga_persen'] . '% / bln',
            'asuransi'               => ((float)$p['asuransi'] > 0) ? rupiah($p['asuransi']) : '-',
            'angsuran_pokok'         => rupiah($p['angsuran_pokok']),
            'angsuran_bunga'         => rupiah($p['angsuran_bunga']),
            'total_angsuran_bulanan' => rupiah($p['total_angsuran_bulanan']),
            'total_harus_dibayar'    => rupiah($p['total_harus_dibayar']),
            'total_dibayar'          => rupiah($p['total_dibayar']),
            'pokok_dibayar'          => rupiah($p['pokok_dibayar']),
            'sisa_pokok'             => rupiah($sisaP),
            'sisa_pokok_raw'         => $sisaP,
            'sisa_tagihan'           => rupiah($sisaT),
            'kali_angsuran'          => (int)$p['kali_angsuran'],
            'tanggal_pencairan'      => date('d/m/Y', strtotime($p['tanggal_pencairan'] ?? $p['tanggal_pengajuan'])),
            'status'                 => $p['status'],
            'is_lunas'               => $isLun,
            'keterangan'             => !empty($p['keterangan']) ? $p['keterangan'] : '-',
            'riwayat'                => $outRiwayat
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // =========================================================================
    // 6. RINCIAN BATCH POTONGAN DI LAPORAN KAS SP
    // =========================================================================
    if ($type === 'potongan_batch') {
        $tgl = trim($_GET['tgl'] ?? '');
        $sumber = strtolower(trim($_GET['sumber'] ?? 'gaji'));
        $btTarget = strtolower(trim($_GET['bt'] ?? ''));
        $noBukti = trim($_GET['no_bukti'] ?? '-');
        $ketLabel = trim($_GET['ket'] ?? '');

        if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $tgl)) {
            http_response_code(400);
            echo json_encode(['error' => 'Tanggal tidak valid']);
            exit;
        }

        $matchKet = function($rawKet) use ($tgl, $sumber, $btTarget) {
            $kl = strtolower(trim((string)$rawKet));
            if (strpos($kl, 'gaji') === false && strpos($kl, 'tpp') === false) return false;
            $sd = (strpos($kl, 'tpp') !== false) ? 'tpp' : 'gaji';
            if ($sd !== $sumber) return false;
            $bt = '';
            if (preg_match('/(januari|februari|maret|april|mei|juni|juli|agustus|september|oktober|november|desember)\s*(\d{4})?/i', $rawKet, $mBt)) {
                $bt = strtolower($mBt[1]) . ' ' . ($mBt[2] ?? date('Y', strtotime($tgl)));
            }
            $cmp = ($bt !== '') ? $bt : $kl;
            return $cmp === $btTarget;
        };

        $items = [];
        $total = 0.0;

        // 1. Simpanan
        $st1 = $db->prepare("
            SELECT s.id, s.tanggal, s.jenis_simpanan, s.nominal, s.keterangan, a.nama AS nama_anggota
            FROM simpanan s JOIN anggota a ON s.anggota_id = a.id
            WHERE s.tanggal = ? AND s.tipe_transaksi = 'setor' AND s.nominal > 0
              AND (LOWER(COALESCE(s.keterangan,'')) LIKE '%gaji%' OR LOWER(COALESCE(s.keterangan,'')) LIKE '%tpp%')
            ORDER BY s.id ASC
        ");
        $st1->execute([$tgl]);
        foreach ($st1->fetchAll(PDO::FETCH_ASSOC) as $s) {
            if (!$matchKet($s['keterangan'])) continue;
            $nom = (float)$s['nominal'];
            $total += $nom;
            $items[] = [
                'tanggal'         => tgl_dmy($s['tanggal']),
                'no_transaksi'    => 'SIMP-' . str_pad($s['id'], 4, '0', STR_PAD_LEFT),
                'jenis_transaksi' => label_jenis_simpanan($s['jenis_simpanan']),
                'nama_anggota'    => $s['nama_anggota'],
                'nominal'         => nominal($nom),
                'keterangan'      => ajax_fmt_nominal_in_text($s['keterangan'] ?? '')
            ];
        }

        // 2. Simpanan Pendidikan
        $st2 = $db->prepare("
            SELECT sps.id, sps.tanggal_bayar, sps.setoran_ke, sps.nominal, sps.keterangan, sps.catatan,
                   sp.no_rekening, sp.tenor_bulan, a.nama AS nama_anggota
            FROM simpanan_pendidikan_setoran sps
            JOIN simpanan_pendidikan sp ON sps.simpanan_pendidikan_id = sp.id
            JOIN anggota a ON sp.anggota_id = a.id
            WHERE sps.tanggal_bayar = ? AND sps.nominal > 0
              AND (LOWER(COALESCE(sps.keterangan,'')) LIKE '%gaji%' OR LOWER(COALESCE(sps.keterangan,'')) LIKE '%tpp%')
            ORDER BY sps.id ASC
        ");
        $st2->execute([$tgl]);
        foreach ($st2->fetchAll(PDO::FETCH_ASSOC) as $sp) {
            if (!$matchKet($sp['keterangan'])) continue;
            $nom = (float)$sp['nominal'];
            $total += $nom;
            $ketFull = trim($sp['keterangan'] . (!empty($sp['catatan']) ? ' - ' . $sp['catatan'] : ''));
            $items[] = [
                'tanggal'         => tgl_dmy($sp['tanggal_bayar']),
                'no_transaksi'    => $sp['no_rekening'],
                'jenis_transaksi' => 'Pendidikan ' . (int)$sp['setoran_ke'] . '/' . (int)$sp['tenor_bulan'],
                'nama_anggota'    => $sp['nama_anggota'],
                'nominal'         => nominal($nom),
                'keterangan'      => ajax_fmt_nominal_in_text($ketFull)
            ];
        }

        // 3. Angsuran
        $st3 = $db->prepare("
            SELECT ag.id, ag.tanggal_bayar, ag.angsuran_ke, ag.jumlah_bayar, ag.angsuran_pokok, ag.angsuran_bunga, ag.keterangan,
                   p.no_pinjaman, p.lama_bulan, a.nama AS nama_anggota
            FROM angsuran ag
            JOIN pinjaman p ON ag.pinjaman_id = p.id
            JOIN anggota a ON p.anggota_id = a.id
            WHERE ag.tanggal_bayar = ? AND ag.jumlah_bayar > 0
              AND (LOWER(COALESCE(ag.keterangan,'')) LIKE '%gaji%' OR LOWER(COALESCE(ag.keterangan,'')) LIKE '%tpp%')
            ORDER BY ag.id ASC
        ");
        $st3->execute([$tgl]);
        foreach ($st3->fetchAll(PDO::FETCH_ASSOC) as $ag) {
            if (!$matchKet($ag['keterangan'])) continue;
            $nom = (float)$ag['jumlah_bayar'];
            $total += $nom;
            $ketFull = trim(($ag['keterangan'] ?: '') . ' (Pokok: ' . nominal($ag['angsuran_pokok']) . ', Bunga: ' . nominal($ag['angsuran_bunga']) . ')');
            $items[] = [
                'tanggal'         => tgl_dmy($ag['tanggal_bayar']),
                'no_transaksi'    => $ag['no_pinjaman'],
                'jenis_transaksi' => 'Angsuran ' . (int)$ag['angsuran_ke'] . '/' . (int)$ag['lama_bulan'],
                'nama_anggota'    => $ag['nama_anggota'],
                'nominal'         => nominal($nom),
                'keterangan'      => ajax_fmt_nominal_in_text($ketFull)
            ];
        }

        echo json_encode([
            'no_bukti'   => $noBukti,
            'tanggal'    => tgl_dmy($tgl),
            'keterangan' => $ketLabel,
            'total'      => rupiah($total),
            'items'      => $items
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // =========================================================================
    // 7. DETAIL SIMPANAN ANGGOTA (Modal di admin/laporan.php tab Wajib/Manasuka)
    // =========================================================================
    if ($type === 'simpanan_anggota') {
        $jenis = ($_GET['jenis'] ?? '') === 'manasuka' ? 'manasuka' : 'wajib';
        $aggId = (int)($_GET['anggota_id'] ?? 0);
        $tglMulai = parse_dmy_to_ymd($_GET['tgl_mulai'] ?? date('Y-01-01'));
        $tglSelesai = parse_dmy_to_ymd($_GET['tgl_selesai'] ?? date('Y-12-31'));

        $stA = $db->prepare("SELECT id, no_anggota, nama, pekerjaan FROM anggota WHERE id = ? LIMIT 1");
        $stA->execute([$aggId]);
        $ag = $stA->fetch(PDO::FETCH_ASSOC);
        $yrDet = (int)substr((string)$tglMulai, 0, 4);
        $snapAgDet = get_anggota_snapshot_map($yrDet);
        if ($snapAgDet !== null && isset($snapAgDet[$aggId])) {
            $ag = [
                'id' => $aggId,
                'no_anggota' => $snapAgDet[$aggId]['no_anggota'] ?? ($ag['no_anggota'] ?? ''),
                'nama' => $snapAgDet[$aggId]['nama'] ?? ($ag['nama'] ?? ''),
                'pekerjaan' => $snapAgDet[$aggId]['pekerjaan'] ?? ($ag['pekerjaan'] ?? ''),
            ];
        }
        if (!$ag) { http_response_code(404); echo json_encode(['error' => 'Anggota tidak ditemukan']); exit; }

        $jenisCond = ($jenis === 'wajib') ? "jenis_simpanan = 'wajib'" : "jenis_simpanan IN ('sukarela', 'manasuka')";
        $stSum = $db->prepare("
            SELECT
                COALESCE(SUM(CASE WHEN tanggal < ? AND tipe_transaksi = 'setor' THEN nominal
                                  WHEN tanggal < ? AND tipe_transaksi = 'tarik' THEN -nominal ELSE 0 END), 0) AS saldo_awal,
                COALESCE(SUM(CASE WHEN tanggal BETWEEN ? AND ? AND tipe_transaksi = 'setor' THEN nominal ELSE 0 END), 0) AS setor,
                COALESCE(SUM(CASE WHEN tanggal BETWEEN ? AND ? AND tipe_transaksi = 'tarik' THEN nominal ELSE 0 END), 0) AS tarik
            FROM simpanan
            WHERE anggota_id = ? AND $jenisCond
        ");
        $stSum->execute([$tglMulai, $tglMulai, $tglMulai, $tglSelesai, $tglMulai, $tglSelesai, $aggId]);
        $sum = $stSum->fetch(PDO::FETCH_ASSOC);
        $saldoAwal = (float)($sum['saldo_awal'] ?? 0);
        $setor = (float)($sum['setor'] ?? 0);
        $tarik = (float)($sum['tarik'] ?? 0);
        $saldoAkhir = $saldoAwal + $setor - $tarik;

        $stTx = $db->prepare("
            SELECT tanggal, tipe_transaksi, nominal, keterangan, petugas
            FROM simpanan
            WHERE anggota_id = ? AND $jenisCond AND tanggal BETWEEN ? AND ?
            ORDER BY tanggal ASC, id ASC
        ");
        $stTx->execute([$aggId, $tglMulai, $tglSelesai]);
        $txList = [];
        foreach ($stTx->fetchAll(PDO::FETCH_ASSOC) as $sr) {
            $txList[] = [
                'tanggal'    => date('d/m/Y', strtotime($sr['tanggal'])),
                'tipe'       => $sr['tipe_transaksi'],
                'nominal'    => nominal($sr['nominal']),
                'keterangan' => !empty($sr['keterangan']) ? $sr['keterangan'] : '-',
                'petugas'    => !empty($sr['petugas']) ? $sr['petugas'] : '-'
            ];
        }

        echo json_encode([
            'id'          => $aggId,
            'nama'        => $ag['nama'],
            'no_anggota'  => $ag['no_anggota'],
            'pekerjaan'   => $ag['pekerjaan'] ?: '-',
            'jenis_label' => ($jenis === 'wajib') ? 'Simpanan Wajib' : 'Simpanan Manasuka',
            'saldo_awal'  => rupiah($saldoAwal),
            'setor'       => rupiah($setor),
            'tarik'       => rupiah($tarik),
            'saldo_akhir' => rupiah($saldoAkhir),
            'transaksi'   => $txList
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    // =========================================================================
    // 8. DETAIL AKUN LAPORAN HASIL USAHA (Modal di admin/laporan.php tab LHU)
    // =========================================================================
    if ($type === 'labarugi') {
        $kode = trim($_GET['kode'] ?? '');
        $tahun = (int)($_GET['tahun'] ?? date('Y'));
        if ($kode === '') { http_response_code(400); echo json_encode(['error' => 'Kode akun kosong']); exit; }

        $snapLrDet = get_tahun_snapshot($tahun, 'labarugi');
        $rawLr = get_setting('akun_labarugi');
        $lrConfig = $snapLrDet ?: ($rawLr ? json_decode($rawLr, true) : []);
        if (!is_array($lrConfig) || empty($lrConfig)) {
            $lrConfig = [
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
                ],
            ];
        }
        $nama = $kode;
        $jenis = 'Pendapatan';
        foreach (($lrConfig['pendapatan'] ?? []) as $p) {
            if (trim($p['kode'] ?? '') === $kode) { $nama = trim($p['nama'] ?? $kode); $jenis = 'Pendapatan'; break; }
        }
        foreach (($lrConfig['pengeluaran'] ?? []) as $p) {
            if (trim($p['kode'] ?? '') === $kode) { $nama = trim($p['nama'] ?? $kode); $jenis = 'Beban Operasional & Usaha'; break; }
        }

        $startY = sprintf('%04d-01-01', $tahun);
        $endY = sprintf('%04d-12-31', $tahun);
        $txItems = [];
        $total = 0.0;

        if ($jenis === 'Pendapatan' && ($kode === 'A.1' || stripos($nama, 'bunga pinjaman') !== false)) {
            $stA = $db->prepare("
                SELECT a.tanggal_bayar, a.angsuran_bunga, a.angsuran_ke, p.no_pinjaman,
                       ag.nama AS nama_anggota, ag.no_anggota, a.keterangan
                FROM angsuran a
                JOIN pinjaman p ON a.pinjaman_id = p.id
                JOIN anggota ag ON p.anggota_id = ag.id
                WHERE a.tanggal_bayar BETWEEN ? AND ? AND a.angsuran_bunga != 0
                ORDER BY a.tanggal_bayar ASC, a.id ASC
            ");
            $stA->execute([$startY, $endY]);
            foreach ($stA->fetchAll(PDO::FETCH_ASSOC) as $ra) {
                $val = (float)$ra['angsuran_bunga'];
                $total += $val;
                $txItems[] = [
                    'tanggal'     => date('d/m/Y', strtotime($ra['tanggal_bayar'])),
                    'sumber'      => 'Angsuran SP',
                    'no_bukti'    => $ra['no_pinjaman'] . ' (Ke-' . $ra['angsuran_ke'] . ')',
                    'keterangan'  => $ra['nama_anggota'] . ' (' . $ra['no_anggota'] . ')' . ($ra['keterangan'] ? ' - ' . $ra['keterangan'] : ''),
                    'nominal'     => nominal($val),
                    'nominal_raw' => $val
                ];
            }
        }

        $stBk = $db->prepare("
            SELECT tipe_kas, tanggal, no_bukti, keterangan, kategori, kas_masuk, kas_keluar
            FROM buku_kas
            WHERE tanggal BETWEEN ? AND ?
              AND (kategori LIKE ? OR LOWER(kategori) LIKE ?)
            ORDER BY tanggal ASC, id ASC
        ");
        $stBk->execute([$startY, $endY, "%[$kode]%", '%' . strtolower($nama) . '%']);
        foreach ($stBk->fetchAll(PDO::FETCH_ASSOC) as $bk) {
            $val = ($jenis === 'Pendapatan') ? (float)$bk['kas_masuk'] : (float)$bk['kas_keluar'];
            if ($val == 0) continue;
            $total += $val;
            $sumber = match($bk['tipe_kas']) {
                'kas_umum' => 'Kas Umum',
                'kas_bank' => 'Kas Bank',
                'kas_toko' => 'Kas Toko',
                'kas_sp'   => 'Kas SP',
                default    => 'Buku Kas'
            };
            $txItems[] = [
                'tanggal'     => date('d/m/Y', strtotime($bk['tanggal'])),
                'sumber'      => $sumber,
                'no_bukti'    => $bk['no_bukti'] ?: '-',
                'keterangan'  => $bk['keterangan'] ?: '-',
                'nominal'     => nominal($val),
                'nominal_raw' => $val
            ];
        }

        echo json_encode([
            'kode'      => $kode,
            'nama'      => $nama,
            'jenis'     => $jenis,
            'total'     => rupiah($total),
            'transaksi' => $txItems
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }

    http_response_code(400);
    echo json_encode(['error' => 'Tipe permintaan tidak dikenal']);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => 'Gagal memuat rincian data.']);
}
