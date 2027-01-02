<?php
/**
 * Backend API Asisten AI Gatra Teknika
 * Fitur:
 *  1. Audit Kesalahan Database Otomatis (Hybrid: Rule Engine SQL + Analisa Gemini AI)
 *  2. Tanya Data Bebas Read-Only (Ringkasan + Safe SELECT-only SQL)
 *  3. Bantu Input Transaksi (Teks / Daftar WA / Foto Nota) -> Draft Preview -> Konfirmasi Admin -> Commit
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/helper.php';

header('Content-Type: application/json; charset=utf-8');

if (!is_logged_in() || !is_admin_role()) {
    http_response_code(403);
    echo json_encode(['ok' => false, 'error' => 'Akses ditolak. Khusus Administrator.']);
    exit;
}

// Validasi CSRF untuk semua permintaan POST
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $hdrToken = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ($_POST['_csrf_token'] ?? '');
    if (!hash_equals(csrf_token(), (string)$hdrToken)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Token keamanan (CSRF) tidak valid. Silakan muat ulang halaman.']);
        exit;
    }
}

$rawBody = file_get_contents('php://input');
$payload = json_decode($rawBody, true);
if (!is_array($payload)) $payload = $_POST;

$action = trim((string)($payload['action'] ?? $_GET['action'] ?? ''));

function ai_get_config() {
    $raw = get_setting('ai_config');
    $cfg = $raw ? json_decode($raw, true) : [];
    if (!is_array($cfg)) $cfg = [];
    $envKey = getenv('GEMINI_API_KEY') ?: '';
    return [
        'enabled' => array_key_exists('enabled', $cfg) ? !empty($cfg['enabled']) : true,
        'api_key' => trim((string)($cfg['api_key'] ?? '')) !== '' ? trim((string)$cfg['api_key']) : trim((string)$envKey),
        'model'   => trim((string)($cfg['model'] ?? '')) !== '' ? trim((string)$cfg['model']) : 'gemini-3.5-flash-lite',
    ];
}

function ai_list_gemini_models($apiKey) {
    if ($apiKey === '') {
        return ['ok' => false, 'error' => 'Masukkan API Key Gemini terlebih dahulu.'];
    }
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'Ekstensi PHP cURL belum aktif di server.'];
    }
    $url = 'https://generativelanguage.googleapis.com/v1beta/models?pageSize=100&key=' . rawurlencode($apiKey);
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_CONNECTTIMEOUT => 10,
    ]);
    $resp = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($resp === false) {
        return ['ok' => false, 'error' => 'Gagal menghubungi Gemini API: ' . $curlErr];
    }
    $json = json_decode($resp, true);
    if ($httpCode < 200 || $httpCode >= 300) {
        $msg = $json['error']['message'] ?? ('HTTP ' . $httpCode);
        return ['ok' => false, 'error' => 'Gemini API error: ' . $msg];
    }
    $models = [];
    foreach ($json['models'] ?? [] as $m) {
        $methods = $m['supportedGenerationMethods'] ?? [];
        if (!in_array('generateContent', $methods, true)) continue;
        $rawName = (string)($m['name'] ?? '');
        $id = preg_replace('#^models/#', '', $rawName);
        if ($id === '' || stripos($id, 'embedding') !== false || stripos($id, 'imagen') !== false || stripos($id, 'veo') !== false) continue;
        $models[] = [
            'id'           => $id,
            'display_name' => (string)($m['displayName'] ?? $id),
        ];
    }
    // Urutkan agar model flash terbaru tampil paling atas
    usort($models, function($a, $b) {
        $score = function($id) {
            $s = 0;
            if (stripos($id, 'gemini-') === 0) $s += 100;
            if (stripos($id, 'flash') !== false) $s += 30;
            if (stripos($id, 'exp') !== false || stripos($id, 'preview') !== false) $s -= 10;
            if (preg_match('/gemini-(\d+(?:\.\d+)?)/i', $id, $mm)) $s += (float)$mm[1] * 10;
            return $s;
        };
        return $score($b['id']) <=> $score($a['id']);
    });
    return ['ok' => true, 'models' => $models];
}

function ai_call_gemini($apiKey, $model, $systemInstruction, $contents, $expectJson = false, $allowFallback = true) {
    if ($apiKey === '') {
        return ['ok' => false, 'error' => 'API Key Gemini belum diatur. Silakan masukkan Gemini API Key di Pengaturan → Asisten AI.'];
    }
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'error' => 'Ekstensi PHP cURL belum aktif di server.'];
    }

    $model = preg_replace('#^models/#', '', trim((string)$model));
    $url = 'https://generativelanguage.googleapis.com/v1beta/models/' . rawurlencode($model) . ':generateContent?key=' . rawurlencode($apiKey);
    $body = [
        'systemInstruction' => [
            'parts' => [['text' => $systemInstruction]]
        ],
        'contents' => $contents,
        'generationConfig' => [
            'temperature' => 0.2,
            'maxOutputTokens' => 2500
        ]
    ];
    if ($expectJson) {
        $body['generationConfig']['responseMimeType'] = 'application/json';
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST           => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
        CURLOPT_POSTFIELDS     => json_encode($body, JSON_UNESCAPED_UNICODE),
        CURLOPT_TIMEOUT        => 45,
        CURLOPT_CONNECTTIMEOUT => 12,
    ]);
    $resp = curl_exec($ch);
    $httpCode = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if ($resp === false) {
        return ['ok' => false, 'error' => 'Gagal menghubungi Gemini API: ' . $curlErr];
    }

    $json = json_decode($resp, true);
    if ($httpCode < 200 || $httpCode >= 300) {
        $msg = $json['error']['message'] ?? ('HTTP ' . $httpCode);
        // Auto-fallback jika Google menyarankan model pengganti yang aktif
        if ($allowFallback && preg_match('#use\s+models/([a-zA-Z0-9._-]+)#i', (string)$msg, $mSug)) {
            $suggested = trim($mSug[1]);
            if ($suggested !== '' && $suggested !== $model) {
                $retry = ai_call_gemini($apiKey, $suggested, $systemInstruction, $contents, $expectJson, false);
                if (!empty($retry['ok'])) {
                    $retry['used_model'] = $suggested;
                    return $retry;
                }
            }
        }
        return ['ok' => false, 'error' => 'Gemini API error: ' . $msg];
    }

    $text = '';
    foreach ($json['candidates'][0]['content']['parts'] ?? [] as $part) {
        if (isset($part['text'])) $text .= $part['text'];
    }
    if (trim($text) === '') {
        return ['ok' => false, 'error' => 'Gemini tidak mengembalikan jawaban.'];
    }
    return ['ok' => true, 'text' => trim($text), 'used_model' => $model];
}

/**
 * Mesin Audit Integritas Database Real-Time (7 Pemeriksaan Akuntansi & Relasi)
 */
function run_database_audit($db, $tahun) {
    $tahun = (int)$tahun;
    $tglMulai = sprintf('%04d-01-01', $tahun);
    $tglSelesai = sprintf('%04d-12-31', $tahun);
    $issues = [];

    // 1. Cek Keseimbangan Neraca
    $ring = hitung_ringkasan_tutup_buku($db, $tahun);
    if (!$ring['is_balance']) {
        $issues[] = [
            'severity' => 'critical',
            'category' => 'Neraca Tidak Seimbang',
            'count'    => 1,
            'summary'  => "Neraca Tahun {$tahun} berselisih " . rupiah($ring['selisih']) . " (Aktiva: " . rupiah($ring['total_aktiva']) . " vs Pasiva: " . rupiah($ring['total_pasiva']) . ").",
            'samples'  => [[
                'aktiva' => round($ring['total_aktiva']),
                'pasiva' => round($ring['total_pasiva']),
                'selisih' => round($ring['selisih'])
            ]]
        ];
    }

    // 2. Cek Pasangan Mutasi Antar Kas (MT-...)
    $mutRows = $db->query("
        SELECT no_bukti,
               COUNT(*) AS jml_baris,
               COALESCE(SUM(kas_masuk), 0) AS tot_masuk,
               COALESCE(SUM(kas_keluar), 0) AS tot_keluar,
               MIN(tanggal) AS tgl
        FROM buku_kas
        WHERE no_bukti LIKE 'MT-%' OR no_bukti LIKE 'MUT-%' OR kategori LIKE '%[Mutasi]%'
        GROUP BY no_bukti
        HAVING COUNT(*) < 2 OR ABS(COALESCE(SUM(kas_masuk), 0) - COALESCE(SUM(kas_keluar), 0)) > 1
        ORDER BY tgl DESC
        LIMIT 20
    ")->fetchAll(PDO::FETCH_ASSOC);
    if (!empty($mutRows)) {
        $issues[] = [
            'severity' => 'critical',
            'category' => 'Mutasi Antar Kas Tidak Berpasangan / Timpang',
            'count'    => count($mutRows),
            'summary'  => count($mutRows) . " nomor bukti mutasi tidak memiliki pasangan seimbang (Masuk ≠ Keluar).",
            'samples'  => array_slice($mutRows, 0, 8)
        ];
    }

    // 3. Cek Status Pinjaman Tidak Sinkron & Kelebihan Bayar
    $loanAnom = $db->query("
        SELECT p.id, p.no_pinjaman, a.nama, p.jumlah_pinjaman, p.status,
               COALESCE(SUM(ag.angsuran_pokok), 0) AS pokok_bayar,
               (p.jumlah_pinjaman - COALESCE(SUM(ag.angsuran_pokok), 0)) AS sisa
        FROM pinjaman p
        LEFT JOIN anggota a ON p.anggota_id = a.id
        LEFT JOIN angsuran ag ON ag.pinjaman_id = p.id
        WHERE p.status IN ('berjalan', 'lunas')
        GROUP BY p.id, p.no_pinjaman, a.nama, p.jumlah_pinjaman, p.status
        HAVING (p.jumlah_pinjaman - COALESCE(SUM(ag.angsuran_pokok), 0)) < -1
            OR ((p.jumlah_pinjaman - COALESCE(SUM(ag.angsuran_pokok), 0)) <= 0.5 AND p.status != 'lunas')
            OR ((p.jumlah_pinjaman - COALESCE(SUM(ag.angsuran_pokok), 0)) > 0.5 AND p.status = 'lunas')
        ORDER BY sisa ASC
        LIMIT 25
    ")->fetchAll(PDO::FETCH_ASSOC);
    if (!empty($loanAnom)) {
        $overpaid = array_filter($loanAnom, fn($r) => (float)$r['sisa'] < -1);
        $unsynced = array_filter($loanAnom, fn($r) => (float)$r['sisa'] >= -1);
        if (!empty($overpaid)) {
            $issues[] = [
                'severity' => 'critical',
                'category' => 'Pinjaman Kelebihan Bayar (Sisa Negatif)',
                'count'    => count($overpaid),
                'summary'  => count($overpaid) . " kontrak pinjaman memiliki total angsuran pokok melebihi plafon (kemungkinan salah nomor kontrak).",
                'samples'  => array_slice(array_values($overpaid), 0, 8)
            ];
        }
        if (!empty($unsynced)) {
            $issues[] = [
                'severity' => 'warning',
                'category' => 'Status Kontrak Pinjaman Belum Sinkron',
                'count'    => count($unsynced),
                'summary'  => count($unsynced) . " kontrak pinjaman berstatus Berjalan padahal sudah Lunas (atau sebaliknya).",
                'samples'  => array_slice(array_values($unsynced), 0, 8)
            ];
        }
    }

    // 4. Cek Angsuran Sebelum Tanggal Pencairan Pinjaman
    $angsBefore = $db->query("
        SELECT ag.id, p.no_pinjaman, a.nama, p.tanggal_pencairan, ag.tanggal_bayar, ag.jumlah_bayar
        FROM angsuran ag
        JOIN pinjaman p ON ag.pinjaman_id = p.id
        LEFT JOIN anggota a ON p.anggota_id = a.id
        WHERE p.tanggal_pencairan IS NOT NULL AND p.tanggal_pencairan != ''
          AND ag.tanggal_bayar < p.tanggal_pencairan
        ORDER BY ag.tanggal_bayar DESC
        LIMIT 15
    ")->fetchAll(PDO::FETCH_ASSOC);
    if (!empty($angsBefore)) {
        $issues[] = [
            'severity' => 'warning',
            'category' => 'Angsuran Sebelum Tanggal Pencairan',
            'count'    => count($angsBefore),
            'summary'  => count($angsBefore) . " pembayaran angsuran tercatat sebelum tanggal pencairan kontrak pinjamannya (indikasi salah kontrak).",
            'samples'  => array_slice($angsBefore, 0, 8)
        ];
    }

    // 5. Cek Simpanan Pendidikan: Setoran Melebihi Tenor atau Ganda di 1 Bulan pada Anggota Multi-Rekening
    $spOver = $db->query("
        SELECT sp.no_rekening, a.nama, sp.tenor_bulan,
               SUM(CASE WHEN sps.nominal > 0 THEN 1 ELSE 0 END) AS jml_setor
        FROM simpanan_pendidikan sp
        LEFT JOIN anggota a ON sp.anggota_id = a.id
        LEFT JOIN simpanan_pendidikan_setoran sps ON sps.simpanan_pendidikan_id = sp.id
        GROUP BY sp.id, sp.no_rekening, a.nama, sp.tenor_bulan
        HAVING SUM(CASE WHEN sps.nominal > 0 THEN 1 ELSE 0 END) > sp.tenor_bulan
        LIMIT 15
    ")->fetchAll(PDO::FETCH_ASSOC);
    if (!empty($spOver)) {
        $issues[] = [
            'severity' => 'warning',
            'category' => 'Setoran Simpanan Pendidikan Melebihi Tenor',
            'count'    => count($spOver),
            'summary'  => count($spOver) . " rekening Simpanan Pendidikan memiliki jumlah setoran melebihi tenor (kemungkinan salah masuk nomor rekening).",
            'samples'  => array_slice($spOver, 0, 8)
        ];
    }

    // 6. Cek Potensi Duplikat Transaksi di Tahun Aktif (Simpanan & Buku Kas)
    $stDupSimp = $db->prepare("
        SELECT a.nama, s.tanggal, s.jenis_simpanan, s.tipe_transaksi, s.nominal, COUNT(*) AS jml
        FROM simpanan s
        LEFT JOIN anggota a ON s.anggota_id = a.id
        WHERE s.tanggal BETWEEN ? AND ?
        GROUP BY s.anggota_id, a.nama, s.tanggal, s.jenis_simpanan, s.tipe_transaksi, s.nominal, COALESCE(s.keterangan, '')
        HAVING COUNT(*) > 1
        ORDER BY s.tanggal DESC
        LIMIT 15
    ");
    $stDupSimp->execute([$tglMulai, $tglSelesai]);
    $dupSimp = $stDupSimp->fetchAll(PDO::FETCH_ASSOC);
    if (!empty($dupSimp)) {
        $issues[] = [
            'severity' => 'warning',
            'category' => 'Potensi Transaksi Simpanan Duplikat',
            'count'    => count($dupSimp),
            'summary'  => count($dupSimp) . " kelompok transaksi simpanan tahun {$tahun} memiliki anggota, tanggal, jenis, nominal, dan keterangan yang identik.",
            'samples'  => array_slice($dupSimp, 0, 8)
        ];
    }

    // 7. Cek Transaksi Simpanan/Pinjaman Baru Setelah Tanggal Keluar Anggota
    $postExit = $db->query("
        SELECT a.no_anggota, a.nama, a.tanggal_keluar, s.tanggal AS tgl_transaksi, s.jenis_simpanan, s.tipe_transaksi, s.nominal
        FROM simpanan s
        JOIN anggota a ON s.anggota_id = a.id
        WHERE LOWER(COALESCE(a.status, 'aktif')) != 'aktif'
          AND a.tanggal_keluar IS NOT NULL AND a.tanggal_keluar != ''
          AND s.tanggal > a.tanggal_keluar
        ORDER BY s.tanggal DESC
        LIMIT 15
    ")->fetchAll(PDO::FETCH_ASSOC);
    if (!empty($postExit)) {
        $issues[] = [
            'severity' => 'warning',
            'category' => 'Transaksi Simpanan Setelah Tanggal Keluar',
            'count'    => count($postExit),
            'summary'  => count($postExit) . " transaksi simpanan tercatat setelah tanggal keluar anggota.",
            'samples'  => array_slice($postExit, 0, 8)
        ];
    }

    return [
        'tahun'        => $tahun,
        'checked_at'   => date('d/m/Y H:i:s'),
        'neraca'       => [
            'aktiva'   => round($ring['total_aktiva']),
            'pasiva'   => round($ring['total_pasiva']),
            'selisih'  => round($ring['selisih']),
            'balance'  => $ring['is_balance'],
            'shu'      => round($ring['shu_tahun_berjalan']),
        ],
        'total_issues' => count($issues),
        'issues'       => $issues
    ];
}

/**
 * Validasi ketat SQL Read-Only (HANYA SELECT, 0 mutasi, 0 stacked query)
 */
function execute_safe_readonly_sql($db, $sql) {
    $clean = trim((string)$sql);
    $clean = preg_replace('/^```(?:sql)?\s*|\s*```$/i', '', $clean);
    $clean = rtrim(trim($clean), ';');

    if (!preg_match('/^SELECT\s+/i', $clean)) {
        return ['ok' => false, 'error' => 'Hanya query SELECT yang diizinkan.'];
    }
    if (strpos($clean, ';') !== false) {
        return ['ok' => false, 'error' => 'Stacked query tidak diizinkan.'];
    }
    $forbidden = '/\b(INSERT|UPDATE|DELETE|DROP|ALTER|CREATE|REPLACE|TRUNCATE|ATTACH|DETACH|PRAGMA|GRANT|REVOKE|EXEC|EXECUTE|CALL|LOAD_FILE|OUTFILE|DUMPFILE)\b/i';
    if (preg_match($forbidden, $clean)) {
        return ['ok' => false, 'error' => 'Kata kunci SQL tidak diizinkan pada mode baca.'];
    }
    if (!preg_match('/\bLIMIT\s+\d+/i', $clean)) {
        $clean .= ' LIMIT 50';
    }

    try {
        $stmt = $db->query($clean);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        return ['ok' => true, 'rows' => array_slice($rows, 0, 50), 'row_count' => count($rows)];
    } catch (Exception $e) {
        return ['ok' => false, 'error' => 'SQL Error: ' . $e->getMessage()];
    }
}

/**
 * Cari kandidat anggota, pinjaman aktif, & simpanan pendidikan aktif dari teks user
 */
function build_relevant_db_context($db, $userText, $tahunBuku) {
    $ring = hitung_ringkasan_tutup_buku($db, $tahunBuku);
    $jmlAktif = (int)$db->query("SELECT COUNT(*) FROM anggota WHERE LOWER(COALESCE(status,'aktif')) = 'aktif'")->fetchColumn();
    $jmlPinjAktif = (int)$db->query("SELECT COUNT(*) FROM pinjaman WHERE status = 'berjalan'")->fetchColumn();

    // Kumpulkan kata unik >= 3 huruf dari pesan user untuk mencari anggota terkait
    $words = preg_split('/[^a-zA-Z0-9]+/', (string)$userText, -1, PREG_SPLIT_NO_EMPTY);
    $stop = ['yang','dan','dari','untuk','pada','dengan','atau','tolong','input','catat','simpanan','wajib','pokok','manasuka','pendidikan','pinjaman','angsuran','bunga','jasa','kas','umum','bank','toko','bulan','tahun','tanggal','tgl','hari','ini','berapa','siapa','saja','cek','periksa','total','saldo','data','anggota','bayar','setor','tarik','masuk','keluar','ribu','juta'];
    $kwList = [];
    foreach ($words as $w) {
        $lw = strtolower($w);
        if (strlen($lw) >= 3 && !in_array($lw, $stop, true)) {
            $kwList[$lw] = true;
        }
    }
    $kwList = array_slice(array_keys($kwList), 0, 12);

    $matchedAnggota = [];
    if (!empty($kwList)) {
        $conds = [];
        $params = [];
        foreach ($kwList as $kw) {
            $conds[] = "(LOWER(nama) LIKE ? OR LOWER(no_anggota) LIKE ?)";
            $params[] = "%{$kw}%";
            $params[] = "%{$kw}%";
        }
        $stM = $db->prepare("SELECT id, no_anggota, nama, pekerjaan, status FROM anggota WHERE " . implode(' OR ', $conds) . " ORDER BY status ASC, nama ASC LIMIT 20");
        $stM->execute($params);
        $matchedAnggota = $stM->fetchAll(PDO::FETCH_ASSOC);
    }

    // Jika ada anggota cocok, ikutkan kontrak pinjaman berjalan & simpanan pendidikan aktif mereka
    $matchedLoans = [];
    $matchedSp = [];
    if (!empty($matchedAnggota)) {
        $aIds = array_map(fn($a) => (int)$a['id'], $matchedAnggota);
        $in = implode(',', $aIds);
        $matchedLoans = $db->query("
            SELECT p.id AS pinjaman_id, p.no_pinjaman, p.anggota_id, a.nama, p.jumlah_pinjaman,
                   p.lama_bulan, p.angsuran_pokok, p.angsuran_bunga, p.status,
                   COUNT(ag.id) AS terbayar_ke,
                   (p.jumlah_pinjaman - COALESCE(SUM(ag.angsuran_pokok), 0)) AS sisa_pokok
            FROM pinjaman p
            JOIN anggota a ON p.anggota_id = a.id
            LEFT JOIN angsuran ag ON ag.pinjaman_id = p.id
            WHERE p.anggota_id IN ($in) AND p.status = 'berjalan'
            GROUP BY p.id, p.no_pinjaman, p.anggota_id, a.nama, p.jumlah_pinjaman, p.lama_bulan, p.angsuran_pokok, p.angsuran_bunga, p.status
            LIMIT 20
        ")->fetchAll(PDO::FETCH_ASSOC);

        $matchedSp = $db->query("
            SELECT sp.id AS simpanan_pendidikan_id, sp.no_rekening, sp.anggota_id, a.nama,
                   sp.setoran_bulanan, sp.tenor_bulan, sp.status,
                   COALESCE(SUM(CASE WHEN sps.nominal > 0 THEN 1 ELSE 0 END), 0) AS setor_ke
            FROM simpanan_pendidikan sp
            JOIN anggota a ON sp.anggota_id = a.id
            LEFT JOIN simpanan_pendidikan_setoran sps ON sps.simpanan_pendidikan_id = sp.id
            WHERE sp.anggota_id IN ($in) AND sp.status = 'aktif'
            GROUP BY sp.id, sp.no_rekening, sp.anggota_id, a.nama, sp.setoran_bulanan, sp.tenor_bulan, sp.status
            LIMIT 20
        ")->fetchAll(PDO::FETCH_ASSOC);
    }

    // Daftar kategori buku kas yang sah
    $katFlat = [];
    foreach (get_kategori_kas_grouped() as $grp => $items) {
        foreach ($items as $it) {
            $katFlat[] = $it['val'];
        }
    }

    return [
        'tanggal_hari_ini' => date('Y-m-d'),
        'tahun_buku_aktif' => $tahunBuku,
        'driver_sql'       => $db->getAttribute(PDO::ATTR_DRIVER_NAME),
        'ringkasan' => [
            'anggota_aktif'      => $jmlAktif,
            'pinjaman_berjalan'  => $jmlPinjAktif,
            'total_aktiva'       => round($ring['total_aktiva']),
            'total_pasiva'       => round($ring['total_pasiva']),
            'selisih_neraca'     => round($ring['selisih']),
            'pendapatan_tahun'   => round($ring['total_pendapatan']),
            'pengeluaran_tahun'  => round($ring['total_pengeluaran']),
            'shu_tahun_berjalan' => round($ring['shu_tahun_berjalan']),
        ],
        'anggota_cocok'        => $matchedAnggota,
        'pinjaman_aktif_cocok' => $matchedLoans,
        'pendidikan_aktif_cocok' => $matchedSp,
        'kategori_buku_kas'    => $katFlat,
    ];
}

// =========================================================================
// ROUTER AKSI
// =========================================================================

// 1A. DAFTAR MODEL AKTIF LANGSUNG DARI GEMINI API
if ($action === 'list_models') {
    $cfg = ai_get_config();
    $testKey = trim((string)($payload['api_key'] ?? '')) !== '' ? trim((string)$payload['api_key']) : $cfg['api_key'];
    echo json_encode(ai_list_gemini_models($testKey), JSON_UNESCAPED_UNICODE);
    exit;
}

// 1. TEST KONEKSI GEMINI (dari Pengaturan)
if ($action === 'test_connection') {
    $cfg = ai_get_config();
    $testKey = trim((string)($payload['api_key'] ?? '')) !== '' ? trim((string)$payload['api_key']) : $cfg['api_key'];
    $testModel = trim((string)($payload['model'] ?? '')) !== '' ? trim((string)$payload['model']) : $cfg['model'];
    $res = ai_call_gemini(
        $testKey,
        $testModel,
        'Balas singkat dalam 1 kalimat bahasa Indonesia bahwa koneksi Asisten AI Gatra Teknika berhasil.',
        [['role' => 'user', 'parts' => [['text' => 'Tes koneksi']]]],
        false
    );
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
    exit;
}

// 2. AUDIT DATABASE OTOMATIS (SQL Engine + Penjelasan Gemini jika API Key tersedia)
if ($action === 'audit') {
    $tahun = (int)($payload['tahun'] ?? get_tahun_buku_aktif());
    $audit = run_database_audit($db, $tahun);
    $cfg = ai_get_config();
    $aiSummary = '';

    if ($cfg['enabled'] && $cfg['api_key'] !== '') {
        $sys = "Anda adalah auditor keuangan koperasi simpan pinjam Gatra Teknika. "
             . "Berikan ringkasan eksekutif singkat (maksimal 5 poin, bahasa Indonesia yang jelas & praktis) berdasarkan hasil scan audit SQL berikut. "
             . "Jika total_issues = 0, ucapkan bahwa database sehat & Neraca seimbang. Jika ada temuan, jelaskan prioritas dan langkah perbaikan konkret di aplikasi.";
        $aiRes = ai_call_gemini(
            $cfg['api_key'],
            $cfg['model'],
            $sys,
            [['role' => 'user', 'parts' => [['text' => json_encode($audit, JSON_UNESCAPED_UNICODE)]]]],
            false
        );
        if ($aiRes['ok']) {
            $aiSummary = $aiRes['text'];
        }
    }

    echo json_encode([
        'ok'         => true,
        'audit'      => $audit,
        'ai_summary' => $aiSummary,
        'has_ai'     => ($cfg['enabled'] && $cfg['api_key'] !== '')
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// 3. CHAT: TANYA DATA BEBAS + BANTU INPUT TRANSAKSI (TEKS / FOTO NOTA)
if ($action === 'chat') {
    $cfg = ai_get_config();
    if (!$cfg['enabled']) {
        echo json_encode(['ok' => false, 'error' => 'Asisten AI sedang dinonaktifkan di Pengaturan.']);
        exit;
    }
    if ($cfg['api_key'] === '') {
        echo json_encode(['ok' => false, 'error' => 'API Key Gemini belum diisi. Buka Pengaturan → Asisten AI untuk memasukkan Gemini API Key (gratis dari Google AI Studio).']);
        exit;
    }

    $message = trim((string)($payload['message'] ?? ''));
    $imageB64 = trim((string)($payload['image_base64'] ?? ''));
    $imageMime = trim((string)($payload['image_mime'] ?? 'image/jpeg'));
    $history = is_array($payload['history'] ?? null) ? array_slice($payload['history'], -6) : [];

    if ($message === '' && $imageB64 === '') {
        echo json_encode(['ok' => false, 'error' => 'Silakan ketik pertanyaan/instruksi atau lampirkan foto nota.']);
        exit;
    }

    $tahunBuku = get_tahun_buku_aktif();
    $ctx = build_relevant_db_context($db, $message, $tahunBuku);

    $schemaInfo = "Skema tabel DB ({$ctx['driver_sql']}):\n"
        . "- anggota(id, no_anggota, nama, nik, pekerjaan['ASN'|'PW'|'NON'], tanggal_bergabung, tanggal_keluar, tanggal_lahir, status['aktif'|'nonaktif'])\n"
        . "- simpanan(id, anggota_id, jenis_simpanan['pokok'|'wajib'|'sukarela'], tipe_transaksi['setor'|'tarik'], nominal, tanggal, keterangan)\n"
        . "- simpanan_pendidikan(id, no_rekening, anggota_id, target_dana, tenor_bulan, setoran_bulanan, tanggal_mulai, status)\n"
        . "- simpanan_pendidikan_setoran(id, simpanan_pendidikan_id, setoran_ke, nominal, tanggal_bayar, keterangan)\n"
        . "- pinjaman(id, no_pinjaman, anggota_id, jumlah_pinjaman, bunga_persen, lama_bulan, angsuran_pokok, angsuran_bunga, total_angsuran_bulanan, tanggal_pencairan, status['berjalan'|'lunas'], asuransi)\n"
        . "- angsuran(id, pinjaman_id, angsuran_ke, jumlah_bayar, angsuran_pokok, angsuran_bunga, tanggal_bayar, keterangan)\n"
        . "- buku_kas(id, tipe_kas['kas_umum'|'kas_bank'|'kas_toko'|'kas_sp'], tanggal, no_bukti, keterangan, kategori, jenis_transaksi['masuk'|'keluar'], kas_masuk, kas_keluar)";

    $systemPrompt = "Anda adalah Asisten AI Koperasi Simpan Pinjam Gatra Teknika.\n"
        . "Tugas Anda: (1) menjawab pertanyaan data keuangan/anggota secara akurat, (2) menganalisa masalah/selisih, dan (3) membantu menyusun DRAFT transaksi dari teks/nota agar admin tinggal klik Setujui & Simpan.\n\n"
        . $schemaInfo . "\n\n"
        . "KONTEKS LIVE DATABASE:\n" . json_encode($ctx, JSON_UNESCAPED_UNICODE) . "\n\n"
        . "ATURAN WAJIB BALASAN JSON (JANGAN keluar dari format JSON ini):\n"
        . "{\n"
        . "  \"reply\": \"Jawaban ringkas dalam bahasa Indonesia (boleh pakai bullet/angka).\",\n"
        . "  \"sql_query\": null atau string SELECT read-only jika Anda butuh data tambahan dari DB untuk menjawab pertanyaan (maks 1 query SELECT, tanpa titik koma),\n"
        . "  \"draft_transactions\": [] atau array objek draft jika user meminta mencatat/input transaksi atau mengirim foto nota.\n"
        . "}\n\n"
        . "FORMAT SETIAP OBJEK DI draft_transactions:\n"
        . "1) Simpanan (Pokok/Wajib/Manasuka): {\"type\":\"simpanan\",\"anggota_id\":INT,\"nama_anggota\":\"...\",\"jenis_simpanan\":\"pokok|wajib|sukarela\",\"tipe_transaksi\":\"setor|tarik\",\"nominal\":NUMBER,\"tanggal\":\"YYYY-MM-DD\",\"keterangan\":\"...\"}\n"
        . "2) Angsuran Pinjaman: {\"type\":\"angsuran\",\"pinjaman_id\":INT,\"no_pinjaman\":\"...\",\"nama_anggota\":\"...\",\"angsuran_ke\":INT,\"angsuran_pokok\":NUMBER,\"angsuran_bunga\":NUMBER,\"tanggal_bayar\":\"YYYY-MM-DD\",\"keterangan\":\"...\"}\n"
        . "3) Setoran Simpanan Pendidikan: {\"type\":\"simpanan_pendidikan_setoran\",\"simpanan_pendidikan_id\":INT,\"no_rekening\":\"...\",\"nama_anggota\":\"...\",\"setoran_ke\":INT,\"nominal\":NUMBER,\"tanggal_bayar\":\"YYYY-MM-DD\",\"keterangan\":\"...\"}\n"
        . "4) Buku Kas (Kas Umum/Bank/Toko): {\"type\":\"kas_umum|kas_bank|kas_toko\",\"jenis_transaksi\":\"masuk|keluar\",\"kategori\":\"Pilih persis dari kategori_buku_kas\",\"nominal\":NUMBER,\"tanggal\":\"YYYY-MM-DD\",\"keterangan\":\"...\"}\n\n"
        . "PENTING:\n"
        . "- Istilah sukarela di tampilan selalu sebut 'Manasuka', tapi nilai jenis_simpanan tetap 'sukarela'.\n"
        . "- Gunakan tanggal_hari_ini jika tanggal tidak disebut user.\n"
        . "- Jika anggota/kontrak belum ada di anggota_cocok, JANGAN mengarang ID! Isi sql_query untuk mencarinya atau minta klarifikasi ke user.\n"
        . "- Jika user hanya bertanya data dan butuh daftar/angka yang belum ada di ringkasan, isi sql_query dengan SELECT yang valid dan biarkan reply kosong sementara.";

    $contents = [];
    foreach ($history as $h) {
        $r = ($h['role'] ?? '') === 'model' ? 'model' : 'user';
        $t = trim((string)($h['text'] ?? ''));
        if ($t !== '') {
            $contents[] = ['role' => $r, 'parts' => [['text' => $t]]];
        }
    }

    $userParts = [];
    if ($message !== '') {
        $userParts[] = ['text' => $message];
    } else {
        $userParts[] = ['text' => 'Tolong baca nota/gambar ini dan buatkan draft transaksi koperasi yang sesuai.'];
    }
    if ($imageB64 !== '') {
        // Bersihkan prefix data:image/...;base64, jika ada
        if (preg_match('/^data:([^;]+);base64,(.+)$/', $imageB64, $im)) {
            $imageMime = $im[1];
            $imageB64 = $im[2];
        }
        $userParts[] = ['inlineData' => ['mimeType' => $imageMime, 'data' => $imageB64]];
    }
    $contents[] = ['role' => 'user', 'parts' => $userParts];

    $res1 = ai_call_gemini($cfg['api_key'], $cfg['model'], $systemPrompt, $contents, true);
    if (!$res1['ok']) {
        echo json_encode($res1, JSON_UNESCAPED_UNICODE);
        exit;
    }

    $parsed = json_decode($res1['text'], true);
    if (!is_array($parsed)) {
        $parsed = ['reply' => $res1['text'], 'sql_query' => null, 'draft_transactions' => []];
    }

    // Jika Gemini meminta query read-only tambahan, jalankan & kirim balik untuk jawaban final
    $ranSql = null;
    if (!empty($parsed['sql_query']) && is_string($parsed['sql_query'])) {
        $sqlRes = execute_safe_readonly_sql($db, $parsed['sql_query']);
        $ranSql = $parsed['sql_query'];
        $contents[] = ['role' => 'model', 'parts' => [['text' => $res1['text']]]];
        $contents[] = ['role' => 'user', 'parts' => [[
            'text' => "HASIL QUERY SQL READ-ONLY:\n" . json_encode($sqlRes, JSON_UNESCAPED_UNICODE)
                . "\nSekarang berikan jawaban akhir JSON (sql_query harus null) berdasarkan data nyata tersebut."
        ]]];
        $res2 = ai_call_gemini($cfg['api_key'], $cfg['model'], $systemPrompt, $contents, true);
        if ($res2['ok']) {
            $parsed2 = json_decode($res2['text'], true);
            if (is_array($parsed2)) {
                $parsed = $parsed2;
            } else {
                $parsed['reply'] = $res2['text'];
            }
        }
    }

    // Validasi & perkaya draft_transactions dari DB nyata + cek RBAC & Kunci Periode
    $drafts = [];
    foreach ($parsed['draft_transactions'] ?? [] as $d) {
        if (!is_array($d) || empty($d['type'])) continue;
        $t = (string)$d['type'];
        $item = $d;
        $item['can_save'] = true;
        $item['warnings'] = [];

        if (in_array($t, ['simpanan', 'angsuran', 'simpanan_pendidikan_setoran'], true)) {
            if (!can_edit('sp')) {
                $item['can_save'] = false;
                $item['warnings'][] = 'Role Anda (' . admin_role_label() . ') tidak memiliki izin edit Transaksi Keuangan SP.';
            }
        } elseif (in_array($t, ['kas_umum', 'kas_bank', 'kas_toko'], true)) {
            if (!can_edit('buku_kas')) {
                $item['can_save'] = false;
                $item['warnings'][] = 'Role Anda (' . admin_role_label() . ') tidak memiliki izin edit Buku Kas & Bank.';
            }
        } else {
            continue;
        }

        $tglCheck = $item['tanggal'] ?? ($item['tanggal_bayar'] ?? date('Y-m-d'));
        $lockErr = get_period_lock_error($tglCheck);
        if ($lockErr !== null) {
            $item['can_save'] = false;
            $item['warnings'][] = $lockErr;
        }

        // Validasi ID di DB
        if ($t === 'simpanan') {
            $aid = (int)($item['anggota_id'] ?? 0);
            $ag = $aid > 0 ? $db->query("SELECT id, no_anggota, nama FROM anggota WHERE id = $aid")->fetch(PDO::FETCH_ASSOC) : null;
            if (!$ag) {
                $item['can_save'] = false;
                $item['warnings'][] = 'Anggota belum ditemukan di database.';
            } else {
                $item['nama_anggota'] = $ag['nama'] . ' (' . $ag['no_anggota'] . ')';
            }
        } elseif ($t === 'angsuran') {
            $pid = (int)($item['pinjaman_id'] ?? 0);
            $pj = $pid > 0 ? $db->query("SELECT p.id, p.no_pinjaman, a.nama FROM pinjaman p JOIN anggota a ON p.anggota_id=a.id WHERE p.id = $pid")->fetch(PDO::FETCH_ASSOC) : null;
            if (!$pj) {
                $item['can_save'] = false;
                $item['warnings'][] = 'Kontrak pinjaman belum ditemukan di database.';
            } else {
                $item['no_pinjaman'] = $pj['no_pinjaman'];
                $item['nama_anggota'] = $pj['nama'];
            }
        } elseif ($t === 'simpanan_pendidikan_setoran') {
            $spid = (int)($item['simpanan_pendidikan_id'] ?? 0);
            $sp = $spid > 0 ? $db->query("SELECT sp.id, sp.no_rekening, a.nama FROM simpanan_pendidikan sp JOIN anggota a ON sp.anggota_id=a.id WHERE sp.id = $spid")->fetch(PDO::FETCH_ASSOC) : null;
            if (!$sp) {
                $item['can_save'] = false;
                $item['warnings'][] = 'Rekening Simpanan Pendidikan belum ditemukan di database.';
            } else {
                $item['no_rekening'] = $sp['no_rekening'];
                $item['nama_anggota'] = $sp['nama'];
            }
        }

        $drafts[] = $item;
    }

    echo json_encode([
        'ok'                 => true,
        'reply'              => trim((string)($parsed['reply'] ?? '')),
        'draft_transactions' => $drafts,
        'used_sql'           => $ranSql !== null
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

// 4. COMMIT DRAFT TRANSAKSI YANG DISETUJUI ADMIN
if ($action === 'commit_draft') {
    $items = $payload['draft_transactions'] ?? [];
    if (!is_array($items) || empty($items)) {
        echo json_encode(['ok' => false, 'error' => 'Tidak ada draft transaksi untuk disimpan.']);
        exit;
    }

    $currentUser = current_user();
    $petugas = $currentUser['nama_lengkap'] ?? 'Admin';
    $savedCount = 0;
    $savedLabels = [];

    try {
        $db->beginTransaction();

        foreach ($items as $idx => $d) {
            $t = (string)($d['type'] ?? '');
            if (in_array($t, ['simpanan', 'angsuran', 'simpanan_pendidikan_setoran'], true) && !can_edit('sp')) {
                throw new Exception("Tidak memiliki izin menyimpan transaksi SP pada baris #" . ($idx + 1));
            }
            if (in_array($t, ['kas_umum', 'kas_bank', 'kas_toko'], true) && !can_edit('buku_kas')) {
                throw new Exception("Tidak memiliki izin menyimpan Buku Kas pada baris #" . ($idx + 1));
            }

            if ($t === 'simpanan') {
                $aid = (int)($d['anggota_id'] ?? 0);
                $js = strtolower(trim((string)($d['jenis_simpanan'] ?? 'wajib')));
                if ($js === 'manasuka') $js = 'sukarela';
                if (!in_array($js, ['pokok', 'wajib', 'sukarela'], true)) $js = 'wajib';
                $tt = strtolower(trim((string)($d['tipe_transaksi'] ?? 'setor'))) === 'tarik' ? 'tarik' : 'setor';
                $nom = (float)($d['nominal'] ?? 0);
                $tgl = parse_dmy_to_ymd($d['tanggal'] ?? date('Y-m-d'));
                $ket = trim((string)($d['keterangan'] ?? ''));

                if ($aid <= 0 || $nom <= 0) throw new Exception("Data simpanan baris #" . ($idx + 1) . " tidak valid.");
                $lockErr = get_period_lock_error($tgl);
                if ($lockErr !== null) throw new Exception($lockErr);

                $seq = get_next_urutan_input($db);
                $db->prepare("INSERT INTO simpanan (anggota_id, jenis_simpanan, tipe_transaksi, nominal, tanggal, keterangan, petugas, urutan_input) VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
                   ->execute([$aid, $js, $tt, $nom, $tgl, $ket, $petugas, $seq]);
                $savedCount++;
                $savedLabels[] = ucfirst($tt) . ' ' . label_jenis_simpanan($js) . ' ' . rupiah($nom);
            } elseif ($t === 'angsuran') {
                $pid = (int)($d['pinjaman_id'] ?? 0);
                $ke = max(1, (int)($d['angsuran_ke'] ?? 1));
                $pokok = (float)($d['angsuran_pokok'] ?? 0);
                $bunga = (float)($d['angsuran_bunga'] ?? 0);
                $total = $pokok + $bunga;
                $tgl = parse_dmy_to_ymd($d['tanggal_bayar'] ?? ($d['tanggal'] ?? date('Y-m-d')));
                $ket = trim((string)($d['keterangan'] ?? ''));

                if ($pid <= 0 || $total <= 0) throw new Exception("Data angsuran baris #" . ($idx + 1) . " tidak valid.");
                $lockErr = get_period_lock_error($tgl);
                if ($lockErr !== null) throw new Exception($lockErr);

                $seq = get_next_urutan_input($db);
                $db->prepare("INSERT INTO angsuran (pinjaman_id, angsuran_ke, jumlah_bayar, angsuran_pokok, angsuran_bunga, tanggal_bayar, petugas, keterangan, urutan_input) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
                   ->execute([$pid, $ke, $total, $pokok, $bunga, $tgl, $petugas, $ket, $seq]);

                // Sinkronkan status pinjaman (lunas / berjalan)
                $plaf = (float)$db->query("SELECT jumlah_pinjaman FROM pinjaman WHERE id = $pid")->fetchColumn();
                $paid = (float)$db->query("SELECT COALESCE(SUM(angsuran_pokok), 0) FROM angsuran WHERE pinjaman_id = $pid")->fetchColumn();
                $db->prepare("UPDATE pinjaman SET status = ? WHERE id = ?")->execute([($paid >= $plaf - 0.5 ? 'lunas' : 'berjalan'), $pid]);

                $savedCount++;
                $savedLabels[] = "Angsuran ke-{$ke} " . rupiah($total);
            } elseif ($t === 'simpanan_pendidikan_setoran') {
                $spid = (int)($d['simpanan_pendidikan_id'] ?? 0);
                $ke = max(1, (int)($d['setoran_ke'] ?? 1));
                $nom = (float)($d['nominal'] ?? 0);
                $tgl = parse_dmy_to_ymd($d['tanggal_bayar'] ?? ($d['tanggal'] ?? date('Y-m-d')));
                $ket = trim((string)($d['keterangan'] ?? ''));

                if ($spid <= 0 || $nom <= 0) throw new Exception("Data setoran pendidikan baris #" . ($idx + 1) . " tidak valid.");
                $lockErr = get_period_lock_error($tgl);
                if ($lockErr !== null) throw new Exception($lockErr);

                $seq = get_next_urutan_input($db);
                $db->prepare("INSERT INTO simpanan_pendidikan_setoran (simpanan_pendidikan_id, setoran_ke, nominal, tanggal_bayar, keterangan, petugas, urutan_input) VALUES (?, ?, ?, ?, ?, ?, ?)")
                   ->execute([$spid, $ke, $nom, $tgl, $ket, $petugas, $seq]);
                $savedCount++;
                $savedLabels[] = "Setoran Pendidikan ke-{$ke} " . rupiah($nom);
            } elseif (in_array($t, ['kas_umum', 'kas_bank', 'kas_toko'], true)) {
                $jt = strtolower(trim((string)($d['jenis_transaksi'] ?? 'keluar'))) === 'masuk' ? 'masuk' : 'keluar';
                $kat = trim((string)($d['kategori'] ?? ''));
                $nom = (float)($d['nominal'] ?? 0);
                $tgl = parse_dmy_to_ymd($d['tanggal'] ?? date('Y-m-d'));
                $ket = trim((string)($d['keterangan'] ?? ''));

                if ($kat === '' || $nom <= 0) throw new Exception("Data Buku Kas baris #" . ($idx + 1) . " tidak valid.");
                $lockErr = get_period_lock_error($tgl);
                if ($lockErr !== null) throw new Exception($lockErr);

                $prefixMap = [
                    'kas_umum' => ['masuk' => 'UM', 'keluar' => 'UK'],
                    'kas_bank' => ['masuk' => 'BM', 'keluar' => 'BK'],
                    'kas_toko' => ['masuk' => 'TM', 'keluar' => 'TK'],
                ];
                $pref = $prefixMap[$t][$jt];
                $yy = date('y', strtotime($tgl));
                $mm = date('m', strtotime($tgl));
                $pat = "{$pref}{$yy}-{$mm}-";
                $stCnt = $db->prepare("SELECT COUNT(*) FROM buku_kas WHERE tipe_kas = ? AND no_bukti LIKE ?");
                $stCnt->execute([$t, $pat . '%']);
                $noBukti = $pat . str_pad((int)$stCnt->fetchColumn() + 1, 3, '0', STR_PAD_LEFT);

                $db->prepare("INSERT INTO buku_kas (tipe_kas, tanggal, no_bukti, keterangan, kategori, jenis_transaksi, kas_masuk, kas_keluar, petugas) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")
                   ->execute([$t, $tgl, $noBukti, $ket, $kat, $jt, ($jt === 'masuk' ? $nom : 0), ($jt === 'keluar' ? $nom : 0), $petugas]);
                $savedCount++;
                $savedLabels[] = strtoupper(str_replace('_', ' ', $t)) . " ({$noBukti}) " . rupiah($nom);
            } else {
                throw new Exception("Tipe transaksi tidak dikenali: {$t}");
            }
        }

        $db->commit();
        echo json_encode([
            'ok'      => true,
            'saved'   => $savedCount,
            'message' => "Berhasil menyimpan {$savedCount} transaksi: " . implode(', ', $savedLabels) . "."
        ], JSON_UNESCAPED_UNICODE);
    } catch (Exception $e) {
        if ($db->inTransaction()) $db->rollBack();
        echo json_encode(['ok' => false, 'error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

echo json_encode(['ok' => false, 'error' => 'Aksi tidak dikenal.']);
