<?php
/**
 * Helper Functions untuk Koperasi Gatra Teknika
 */

if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

/**
 * Membersihkan string nominal Rupiah (mis. "Rp 1.500.000") menjadi float
 */
function parse_nominal($val) {
    $raw = str_replace(['Rp', 'rp', '.', ' ', "\xc2\xa0"], '', (string)($val ?? '0'));
    $raw = str_replace(',', '.', $raw);
    return (float)$raw;
}

/**
 * Generate / ambil CSRF token sesi saat ini
 */
function csrf_token() {
    if (empty($_SESSION['_csrf_token'])) {
        $_SESSION['_csrf_token'] = bin2hex(random_bytes(32));
    }
    return $_SESSION['_csrf_token'];
}

/**
 * Render input hidden CSRF untuk form POST
 */
function csrf_field() {
    return '<input type="hidden" name="_csrf_token" value="' . htmlspecialchars(csrf_token(), ENT_QUOTES, 'UTF-8') . '">';
}

/**
 * Verifikasi CSRF token dari request POST
 */
function verify_csrf_token($token = null) {
    if ($token === null) {
        $token = $_POST['_csrf_token'] ?? ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    }
    if (empty($_SESSION['_csrf_token']) || !is_string($token) || $token === '') {
        return false;
    }
    return hash_equals($_SESSION['_csrf_token'], $token);
}

/**
 * Tolak request POST jika CSRF token tidak valid
 */
function enforce_csrf_on_post() {
    if ($_SERVER['REQUEST_METHOD'] === 'POST' && !verify_csrf_token()) {
        set_flash('error', 'Sesi keamanan (CSRF) tidak valid atau kedaluwarsa. Silakan muat ulang halaman dan coba lagi.');
        $fallback = $_SERVER['REQUEST_URI'] ?? base_url('index.php');
        redirect($fallback);
    }
}

/**
 * Format angka ke format Rupiah (Menjamin 1 baris tidak pernah terputus 2 baris)
 * Angka negatif tampil seragam "-Rp 500.000"
 */
function rupiah($angka) {
    if ($angka === null || $angka === '') return "Rp\xc2\xa00";
    $val = (float)$angka;
    if ($val < 0) {
        return "-Rp\xc2\xa0" . number_format(abs($val), 0, ',', '.');
    }
    return "Rp\xc2\xa0" . number_format($val, 0, ',', '.');
}

/**
 * Normalisasi status/pekerjaan anggota menjadi 3 nilai baku: ASN, PW, atau NON
 */
function normalize_pekerjaan($raw) {
    $v = strtoupper(trim((string)($raw ?? '')));
    if ($v === 'ASN') return 'ASN';
    if ($v === 'PW') return 'PW';
    return 'NON';
}

function badge_pekerjaan_class($raw) {
    $pk = normalize_pekerjaan($raw);
    if ($pk === 'ASN') return 'badge-info';
    if ($pk === 'PW') return 'badge-warning';
    return 'badge-neutral';
}

/**
 * Label resmi jenis simpanan (selalu gunakan "Manasuka" untuk sukarela)
 */
function label_jenis_simpanan($jenis) {
    $j = strtolower(trim((string)$jenis));
    if ($j === 'sukarela' || $j === 'manasuka') return 'Manasuka';
    if ($j === 'pokok') return 'Pokok';
    if ($j === 'wajib') return 'Wajib';
    return ucfirst($j);
}

/**
 * Ambil data identitas koperasi dari Pengaturan (untuk Print Header & Tahun Buku)
 */
function get_koperasi_info() {
    static $cached = null;
    if ($cached !== null) return $cached;
    $defaults = [
        'tahun_buku'     => date('Y'),
        'nama_koperasi'  => 'Koperasi Simpan Pinjam Gatra Teknika',
        'alamat'         => 'Jl. By Pass Sunyaragi No. 45, Cirebon, Jawa Barat 45132',
        'telepon'        => '(0231) 482910',
        'email'          => 'kontak@gatrateknika.co.id',
        'ketua'          => '',
        'sekretaris'     => '',
        'bendahara'      => '',
        'pengelola_sp'   => '',
        'pengelola_toko' => '',
    ];
    $raw = get_setting('data_koperasi');
    $arr = $raw ? json_decode($raw, true) : [];
    if (!is_array($arr)) $arr = [];
    $cached = array_merge($defaults, array_filter($arr, fn($v) => $v !== null && $v !== ''));
    $cached['nama'] = $cached['nama_koperasi'];
    $cached['telp'] = $cached['telepon'];
    return $cached;
}

/**
 * Klausa ORDER BY seragam untuk daftar anggota (Direktori & Laporan):
 * - Urut Nama A-Z
 * - Anggota baru masuk di tahun buku aktif ATAU sudah keluar tapi masih punya sisa utang -> paling bawah
 */
function get_anggota_order_sql($tahunBuku, $alias = 'a') {
    $yr = (int)$tahunBuku;
    $a = preg_replace('/[^a-zA-Z0-9_]/', '', $alias);
    $utangExpr = "(COALESCE((SELECT SUM(p_ord.jumlah_pinjaman) FROM pinjaman p_ord WHERE p_ord.anggota_id = {$a}.id AND p_ord.status IN ('berjalan','lunas')), 0) - COALESCE((SELECT SUM(ag_ord.angsuran_pokok) FROM angsuran ag_ord JOIN pinjaman p_ord2 ON ag_ord.pinjaman_id = p_ord2.id WHERE p_ord2.anggota_id = {$a}.id), 0))";
    return "CASE
        WHEN SUBSTR(COALESCE(CAST({$a}.tanggal_bergabung AS CHAR(10)), ''), 1, 4) >= '{$yr}' THEN 1
        WHEN {$a}.status = 'nonaktif' AND {$utangExpr} > 0 THEN 1
        ELSE 0
    END ASC, LOWER({$a}.nama) ASC, {$a}.id ASC";
}

/**
 * Format angka nominal tanpa prefix 'Rp' untuk tabel (pemisah ribuan titik, rata kanan)
 */
function nominal($angka, $dashIfZero = false) {
    if ($angka === null || $angka === '') return $dashIfZero ? '-' : '0';
    $val = (float)$angka;
    if ($dashIfZero && abs($val) < 0.0001) return '-';
    return number_format($val, 0, ',', '.');
}

/**
 * Mengembalikan nama bulan dalam bahasa Indonesia (1 = Januari ... 12 = Desember)
 */
function nama_bulan($bln) {
    $bulan = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember'
    ];
    return $bulan[(int)$bln] ?? '';
}

/**
 * Alias format_rupiah untuk kompatibilitas
 */
function format_rupiah($angka) {
    return rupiah($angka);
}

/**
 * Konversi tanggal format DD/MM/YYYY atau YYYY-MM-DD ke YYYY-MM-DD standar database
 */
function parse_dmy_to_ymd($dateStr) {
    if (!$dateStr) return date('Y-m-d');
    $clean = trim($dateStr);
    // Jika format DD/MM/YYYY atau DD-MM-YYYY
    if (preg_match('/^(\d{1,2})[\/\-](\d{1,2})[\/\-](\d{4})$/', $clean, $m)) {
        return sprintf('%04d-%02d-%02d', $m[3], $m[2], $m[1]);
    }
    // Jika format YYYY-MM-DD
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $clean)) {
        return $clean;
    }
    return date('Y-m-d');
}

/**
 * Format tanggal standar database ke format DD/MM/YYYY
 */
function tgl_dmy($tanggal) {
    if (!$tanggal || $tanggal == '0000-00-00') return '';
    return date('d/m/Y', strtotime($tanggal));
}

/**
 * Data Matriks Resmi Simpanan Pendidikan Koperasi Gatra Teknika
 * Target Dana vs Tenor (12, 24, 36, 48, 60, 72 Bulan)
 */
function get_matriks_simpanan_pendidikan() {
    return [
        1000000  => [72 => 11000,  60 => 13800,  48 => 18000,  36 => 24900,  24 => 38800,   12 => 80500],
        2000000  => [72 => 22000,  60 => 27500,  48 => 35900,  36 => 49800,  24 => 77500,   12 => 160900],
        3000000  => [72 => 33000,  60 => 41300,  48 => 53800,  36 => 74600,  24 => 116300,  12 => 241300],
        4000000  => [72 => 43900,  60 => 55000,  48 => 71700,  36 => 99500,  24 => 155000,  12 => 321700],
        5000000  => [72 => 54900,  60 => 68800,  48 => 89600,  36 => 124400, 24 => 193800,  12 => 402100],
        6000000  => [72 => 65900,  60 => 82500,  48 => 107500, 36 => 149200, 24 => 232500,  12 => 482500],
        7000000  => [72 => 76900,  60 => 96300,  48 => 125500, 36 => 174100, 24 => 271300,  12 => 563000],
        8000000  => [72 => 87800,  60 => 110000, 48 => 143400, 36 => 198900, 24 => 310000,  12 => 643400],
        9000000  => [72 => 98800,  60 => 123800, 48 => 161300, 36 => 223800, 24 => 348800,  12 => 723800],
        10000000 => [72 => 109800, 60 => 137500, 48 => 179200, 36 => 248700, 24 => 387500,  12 => 804200],
        15000000 => [72 => 164600, 60 => 206300, 48 => 268800, 36 => 373000, 24 => 581300,  12 => 1206300],
        20000000 => [72 => 219500, 60 => 275000, 48 => 358400, 36 => 497300, 24 => 775000,  12 => 1608400],
        25000000 => [72 => 274400, 60 => 343800, 48 => 448000, 36 => 621600, 24 => 968800,  12 => 2010500],
        30000000 => [72 => 329200, 60 => 412500, 48 => 537500, 36 => 745900, 24 => 1162500, 12 => 2412500],
        40000000 => [72 => 438900, 60 => 550000, 48 => 716700, 36 => 994500, 24 => 1550000, 12 => 3216700],
        50000000 => [72 => 548700, 60 => 687500, 48 => 895900, 36 => 1243100, 24 => 1937500, 12 => 4020900],
    ];
}

/**
 * Mengambil nominal setoran bulanan simpanan pendidikan berdasarkan target dana dan tenor bulan
 */
function get_setoran_simpanan_pendidikan($targetDana, $tenorBulan) {
    $matriks = get_matriks_simpanan_pendidikan();
    $target = (int)$targetDana;
    $tenor = (int)$tenorBulan;
    if (isset($matriks[$target][$tenor])) {
        return $matriks[$target][$tenor];
    }
    return 0;
}

/**
 * Format tanggal ke format Indonesia (contoh: 28 Oktober 2026)
 */
function tgl_indo($tanggal, $cetak_hari = false) {
    if (!$tanggal || $tanggal == '0000-00-00') return '-';
    
    $hari = array ( 1 => 'Senin',
        'Selasa',
        'Rabu',
        'Kamis',
        'Jumat',
        'Sabtu',
        'Minggu'
    );
    
    $bulan = array (1 => 'Januari',
        'Februari',
        'Maret',
        'April',
        'Mei',
        'Juni',
        'Juli',
        'Agustus',
        'September',
        'Oktober',
        'November',
        'Desember'
    );
    
    $split    = explode('-', date('Y-m-d', strtotime($tanggal)));
    $tgl_indo = (int)$split[2] . ' ' . $bulan[(int)$split[1]] . ' ' . $split[0];
    
    if ($cetak_hari) {
        $num = date('N', strtotime($tanggal));
        return $hari[$num] . ', ' . $tgl_indo;
    }
    return $tgl_indo;
}

/**
 * Mendapatkan base URL otomatis
 */
function base_url($path = '') {
    // Deteksi HTTPS
    $is_https = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') || (isset($_SERVER['SERVER_PORT']) && $_SERVER['SERVER_PORT'] == 443);
    $protocol = $is_https ? "https://" : "http://";
    $host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : 'localhost';
    
    // Hitung direktori dasar relatif terhadap script
    $script_dir = dirname($_SERVER['SCRIPT_NAME']);
    // Normalize slashes
    $script_dir = str_replace('\\', '/', $script_dir);
    
    // Jika berada di dalam folder admin atau anggota, naik ke root
    if (strpos($script_dir, '/admin') !== false) {
        $root_dir = preg_replace('/\/admin.*$/', '', $script_dir);
    } elseif (strpos($script_dir, '/anggota') !== false) {
        $root_dir = preg_replace('/\/anggota.*$/', '', $script_dir);
    } else {
        $root_dir = rtrim($script_dir, '/');
    }
    
    $base = $protocol . $host . ($root_dir === '/' || $root_dir === '' ? '' : $root_dir);
    return rtrim($base, '/') . '/' . ltrim($path, '/');
}

/**
 * Redirect aman dengan deteksi headers_sent dan fallback HTML/JS
 */
function redirect($url) {
    if (!headers_sent()) {
        header('Location: ' . $url);
        exit;
    }
    echo '<script type="text/javascript">window.location.href=' . json_encode($url) . ';</script>';
    echo '<noscript><meta http-equiv="refresh" content="0;url=' . htmlspecialchars($url) . '"></noscript>';
    exit;
}

/**
 * Cek status login
 */
function is_logged_in() {
    return isset($_SESSION['user_id']) && !empty($_SESSION['user_id']);
}

/**
 * Ambil data user yang sedang login
 */
function current_user() {
    if (!is_logged_in()) return null;
    return [
        'id' => $_SESSION['user_id'],
        'username' => $_SESSION['username'],
        'nama_lengkap' => $_SESSION['nama_lengkap'],
        'role' => $_SESSION['role'],
        'anggota_id' => $_SESSION['anggota_id'] ?? null,
        'no_anggota' => $_SESSION['no_anggota'] ?? null
    ];
}

/**
 * Batasi akses hanya untuk user yang sudah login
 */
function require_login() {
    if (!is_logged_in()) {
        set_flash('error', 'Silakan login terlebih dahulu untuk mengakses halaman ini.');
        redirect(base_url('login.php'));
    }
}

/**
 * Daftar role yang memiliki akses ke Panel Admin (bisa melihat seluruh halaman admin)
 */
function admin_roles_list() {
    return ['admin', 'super_admin', 'bendahara', 'bendahara_sp', 'pengurus'];
}

/**
 * Cek apakah role termasuk golongan Admin / Pengurus (bukan anggota biasa)
 */
function is_admin_role($role = null) {
    $r = $role !== null ? $role : ($_SESSION['role'] ?? '');
    return in_array($r, admin_roles_list(), true);
}

/**
 * Normalisasi role legacy 'admin' -> 'super_admin'
 */
function normalize_admin_role($role = null) {
    $r = $role !== null ? $role : ($_SESSION['role'] ?? '');
    if ($r === 'admin') return 'super_admin';
    return $r;
}

/**
 * Label tampilan untuk level role admin
 */
function admin_role_label($role = null) {
    $r = normalize_admin_role($role);
    $map = [
        'super_admin'  => 'Super Admin',
        'bendahara'    => 'Bendahara',
        'bendahara_sp' => 'Bendahara SP',
        'pengurus'     => 'Pengurus',
        'anggota'      => 'Anggota',
    ];
    return $map[$r] ?? ucfirst($r);
}

/**
 * Cek hak akses input / edit / hapus berdasarkan bagian menu:
 * - 'anggota'      : Super Admin, Bendahara, Bendahara SP (Pengurus view-only)
 * - 'transaksi_sp' : Super Admin, Bendahara SP (Bendahara & Pengurus view-only)
 * - 'buku_kas'     : Super Admin, Bendahara (Bendahara SP & Pengurus view-only)
 * - 'pengaturan'   : Super Admin saja (lainnya view-only)
 */
function can_edit($section) {
    $r = normalize_admin_role();
    if ($r === 'super_admin') return true;
    if ($r === 'pengurus') return false;
    switch ($section) {
        case 'anggota':
            return in_array($r, ['bendahara', 'bendahara_sp'], true);
        case 'transaksi_sp':
            return ($r === 'bendahara_sp');
        case 'buku_kas':
            return ($r === 'bendahara');
        case 'pengaturan':
            return false;
        default:
            return false;
    }
}

/**
 * Paksa hak akses edit di sisi server (tolak POST/mutasi yang tidak berwenang)
 */
function require_can_edit($section, $redirectUrl = null) {
    if (!can_edit($section)) {
        set_flash('error', 'Akses ditolak: Level akun Anda (' . admin_role_label() . ') hanya memiliki izin melihat pada bagian ini.');
        $target = $redirectUrl ?: ($_SERVER['PHP_SELF'] ?? 'index.php');
        redirect($target);
    }
}

/**
 * Batasi akses khusus Admin (semua level: Super Admin, Bendahara, Bendahara SP, Pengurus)
 */
function require_admin() {
    global $db;
    require_login();
    // Sinkronkan role terbaru dari database (1x per request) agar perubahan level oleh Super Admin langsung berlaku
    static $roleSynced = false;
    if (!$roleSynced && isset($db) && !empty($_SESSION['user_id'])) {
        $roleSynced = true;
        try {
            $stR = $db->prepare("SELECT role, nama_lengkap, username FROM users WHERE id = ? LIMIT 1");
            $stR->execute([$_SESSION['user_id']]);
            $uFresh = $stR->fetch();
            if (!$uFresh) {
                session_destroy();
                session_start();
                set_flash('error', 'Akun Anda tidak lagi aktif. Silakan login kembali.');
                redirect(base_url('login.php'));
            }
            $_SESSION['role'] = $uFresh['role'];
            $_SESSION['nama_lengkap'] = $uFresh['nama_lengkap'];
            $_SESSION['username'] = $uFresh['username'];
        } catch (Exception $e) {}
    }
    if (!is_admin_role($_SESSION['role'] ?? '')) {
        set_flash('error', 'Akses ditolak. Halaman ini khusus untuk Administrator Koperasi.');
        redirect(base_url('anggota/index.php'));
    }
    enforce_csrf_on_post();
}

/**
 * Batasi akses khusus Anggota
 */
function require_anggota() {
    require_login();
    if ($_SESSION['role'] !== 'anggota') {
        // Admin boleh melihat atau diarahkan ke dashboard admin
        redirect(base_url('admin/index.php'));
    }
    enforce_csrf_on_post();
}

/**
 * Set flash message (notifikasi pesan sukses/error)
 */
function set_flash($type, $message) {
    $_SESSION['flash'] = [
        'type' => $type, // 'success', 'error', 'warning', 'info'
        'message' => $message
    ];
}

/**
 * Ambil dan bersihkan flash message
 */
function get_flash() {
    if (isset($_SESSION['flash'])) {
        $flash = $_SESSION['flash'];
        unset($_SESSION['flash']);
        return $flash;
    }
    return null;
}

/**
 * Render notifikasi flash jika ada
 */
function render_flash() {
    $flash = get_flash();
    if (!$flash) return '';
    
    $type_class = [
        'success' => 'alert-success',
        'error'   => 'alert-danger',
        'warning' => 'alert-warning',
        'info'    => 'alert-info'
    ][$flash['type']] ?? 'alert-info';
    
    $icon = [
        'success' => '<svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>',
        'error'   => '<svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M6 18L18 6M6 6l12 12"/></svg>',
        'warning' => '<svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z"/></svg>',
        'info'    => '<svg width="20" height="20" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M13 16h-1v-4h-1m1-4h.01M21 12a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>'
    ][$flash['type']] ?? '';
    
    return '<div class="alert ' . $type_class . '">
        <span class="alert-icon">' . $icon . '</span>
        <div class="alert-content">' . strip_tags($flash['message'], '<strong><b><em><i><u><code><span><small><br>') . '</div>
        <button type="button" class="alert-close" onclick="this.parentElement.remove()">&times;</button>
    </div>';
}

/**
 * Mengambil nilai pengaturan sistem dari database
 */
function get_setting($key, $default = null) {
    global $db;
    try {
        $stmt = $db->prepare("SELECT nilai FROM pengaturan WHERE kunci = ? LIMIT 1");
        $stmt->execute([$key]);
        $val = $stmt->fetchColumn();
        return ($val !== false && $val !== null) ? $val : $default;
    } catch (Exception $e) {
        return $default;
    }
}

/**
 * Menyimpan / memperbarui nilai pengaturan sistem
 */
function set_setting($key, $value) {
    global $db;
    try {
        if ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
            $stmt = $db->prepare("INSERT INTO pengaturan (kunci, nilai) VALUES (?, ?) ON CONFLICT (kunci) DO UPDATE SET nilai = EXCLUDED.nilai");
        } else {
            $stmt = $db->prepare("REPLACE INTO pengaturan (kunci, nilai) VALUES (?, ?)");
        }
        return $stmt->execute([$key, $value]);
    } catch (Exception $e) {
        return false;
    }
}

/**
 * Mengambil daftar opsi kategori rekening terstruktur dari Neraca & Laba/Rugi
 */
function get_kategori_kas_grouped() {
    $rawNeraca = get_setting('neraca_saldo');
    $neraca = $rawNeraca ? json_decode($rawNeraca, true) : [];

    $rawLr = get_setting('akun_labarugi');
    $lr = $rawLr ? json_decode($rawLr, true) : [];

    $grouped = [];

    // 1. Group Laba/Rugi: Pendapatan
    $pendapatan = $lr['pendapatan'] ?? [];
    if (!empty($pendapatan)) {
        $grouped['Laba/Rugi - Pendapatan'] = [];
        foreach ($pendapatan as $p) {
            $kode = trim($p['kode'] ?? '');
            $nama = trim($p['nama'] ?? '');
            if ($nama === '') continue;
            $val = ($kode !== '' ? "[$kode] " : '') . $nama;
            $grouped['Laba/Rugi - Pendapatan'][] = [
                'val'  => $val,
                'kode' => $kode,
                'nama' => $nama,
                'arus' => 'masuk'
            ];
        }
    }

    // 2. Group Laba/Rugi: Beban & Pengeluaran
    $pengeluaran = $lr['pengeluaran'] ?? [];
    if (!empty($pengeluaran)) {
        $grouped['Laba/Rugi - Beban & Pengeluaran'] = [];
        foreach ($pengeluaran as $p) {
            $kode = trim($p['kode'] ?? '');
            $nama = trim($p['nama'] ?? '');
            if ($nama === '') continue;
            $val = ($kode !== '' ? "[$kode] " : '') . $nama;
            $grouped['Laba/Rugi - Beban & Pengeluaran'][] = [
                'val'  => $val,
                'kode' => $kode,
                'nama' => $nama,
                'arus' => 'keluar'
            ];
        }
    }

    // 3. Group Neraca: Aset, Kewajiban, Dana, Ekuitas, SHU
    if (!empty($neraca) && is_array($neraca)) {
        foreach ($neraca as $catKey => $cat) {
            $catTitle = 'Neraca - ' . ($cat['nama_kategori'] ?? $catKey);
            $grouped[$catTitle] = [];
            foreach ($cat['items'] ?? [] as $it) {
                $kode = trim($it['kode'] ?? '');
                $nama = trim($it['nama'] ?? '');
                if ($nama === '') continue;
                $val = ($kode !== '' ? "[$kode] " : '') . $nama;
                $grouped[$catTitle][] = [
                    'val'  => $val,
                    'kode' => $kode,
                    'nama' => $nama,
                    'arus' => 'fleksibel'
                ];
            }
        }
    }

    return $grouped;
}

/**
 * Mengambil Saldo Awal Neraca untuk Akun Kas (Kas Umum, Kas Bank, Kas Toko)
 */
function get_saldo_awal_neraca_kas($tipeKas) {
    $rawNeraca = get_setting('neraca_saldo');
    if (!$rawNeraca) return 0;
    $neraca = json_decode($rawNeraca, true);
    if (!is_array($neraca)) return 0;

    $items = $neraca['A1']['items'] ?? [];
    foreach ($items as $it) {
        $kode = trim($it['kode'] ?? '');
        $nama = strtolower(trim($it['nama'] ?? ''));
        if (($tipeKas === 'kas_sp' || $tipeKas === 'sp') && ($kode === 'A.1.1' || strpos($nama, 'simpan pinjam') !== false || strpos($nama, 'kas sp') !== false)) {
            return (float)($it['saldo'] ?? 0);
        }
        if ($tipeKas === 'kas_umum' && ($kode === 'A.1.2' || strpos($nama, 'pusat') !== false || strpos($nama, 'umum') !== false)) {
            return (float)($it['saldo'] ?? 0);
        }
        if ($tipeKas === 'kas_bank' && ($kode === 'A.1.3' || strpos($nama, 'bank') !== false)) {
            return (float)($it['saldo'] ?? 0);
        }
        if ($tipeKas === 'kas_toko' && ($kode === 'A.1.4' || strpos($nama, 'toko') !== false)) {
            return (float)($it['saldo'] ?? 0);
        }
    }
    return 0;
}

/**
 * Mengambil nomor urutan_input berikutnya secara global lintas tabel simpanan, simpanan_pendidikan_setoran, dan angsuran
 */
function get_next_urutan_input($pdo = null) {
    global $db;
    $conn = $pdo ?: $db;
    $m1 = (int)$conn->query("SELECT COALESCE(MAX(urutan_input), 0) FROM simpanan")->fetchColumn();
    $m2 = (int)$conn->query("SELECT COALESCE(MAX(urutan_input), 0) FROM simpanan_pendidikan_setoran")->fetchColumn();
    $m3 = (int)$conn->query("SELECT COALESCE(MAX(urutan_input), 0) FROM angsuran")->fetchColumn();
    return max($m1, $m2, $m3) + 1;
}

/**
 * Mengambil Tahun Buku aktif dari pengaturan data_koperasi
 */
function get_tahun_buku_aktif($forceRefresh = false) {
    static $cache = null;
    if ($cache !== null && !$forceRefresh) {
        return $cache;
    }
    $raw = get_setting('data_koperasi');
    $kop = $raw ? json_decode($raw, true) : [];
    $cache = !empty($kop['tahun_buku']) ? (int)$kop['tahun_buku'] : (int)date('Y');
    return $cache;
}

/**
 * Mengambil seluruh catatan tutup_buku_tahunan (keyed by tahun DESC)
 */
function get_tutup_buku_records($forceRefresh = false) {
    global $db;
    static $cache = null;
    if ($cache !== null && !$forceRefresh) {
        return $cache;
    }
    $cache = [];
    if (!$db) return $cache;
    try {
        $rows = $db->query("SELECT * FROM tutup_buku_tahunan ORDER BY tahun DESC")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $cache[(int)$r['tahun']] = $r;
        }
    } catch (Exception $e) {
        $cache = [];
    }
    return $cache;
}

/**
 * Mengambil tanggal batas kunci periode tertinggi ('YYYY-12-31') dari tahun yang berstatus terkunci
 */
function get_locked_until_date($forceRefresh = false) {
    $records = get_tutup_buku_records($forceRefresh);
    $maxLockedYear = 0;
    foreach ($records as $thn => $r) {
        if (!empty($r['is_locked']) && (int)$thn > $maxLockedYear) {
            $maxLockedYear = (int)$thn;
        }
    }
    return $maxLockedYear > 0 ? sprintf('%04d-12-31', $maxLockedYear) : null;
}

/**
 * Cek apakah sebuah tanggal (YYYY-MM-DD atau dd/mm/yyyy) berada pada periode buku yang terkunci
 */
function is_period_locked($dateStr) {
    $lockedUntil = get_locked_until_date();
    if (!$lockedUntil || trim((string)$dateStr) === '') return false;
    $ymd = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string)$dateStr))
        ? trim((string)$dateStr)
        : parse_dmy_to_ymd($dateStr);
    return $ymd <= $lockedUntil;
}

/**
 * Mengembalikan pesan error kunci periode jika tanggal terkunci, atau null jika aman
 */
function get_period_lock_error($dateStr) {
    $lockedUntil = get_locked_until_date();
    if (!$lockedUntil || trim((string)$dateStr) === '') return null;
    $ymd = preg_match('/^\d{4}-\d{2}-\d{2}$/', trim((string)$dateStr))
        ? trim((string)$dateStr)
        : parse_dmy_to_ymd($dateStr);
    if ($ymd <= $lockedUntil) {
        $lockedYear = substr($lockedUntil, 0, 4);
        $tglFmt = tgl_dmy($ymd);
        return "Transaksi tanggal {$tglFmt} ditolak: Tahun Buku {$lockedYear} sudah ditutup & dikunci (≤ 31/12/{$lockedYear}). Jika perlu revisi audit, buka kunci sementara di Pengaturan → Tutup Buku Tahunan.";
    }
    return null;
}

/**
 * Tolak aksi POST (set flash error + redirect) jika salah satu tanggal berada dalam periode terkunci
 */
function reject_if_period_locked($dates, $redirectUrl) {
    $list = is_array($dates) ? $dates : [$dates];
    foreach ($list as $d) {
        $err = get_period_lock_error($d);
        if ($err !== null) {
            set_flash('error', $err);
            redirect($redirectUrl);
        }
    }
}

/**
 * Total SHU Tahun Sebelumnya yang dipindahkan dari tutup_buku_tahunan untuk tahun < $tahunBuku
 */
function get_shu_pindahan_sebelum($tahunBuku) {
    $records = get_tutup_buku_records();
    $total = 0.0;
    foreach ($records as $thn => $r) {
        if ((int)$thn < (int)$tahunBuku) {
            $total += (float)($r['shu_dipindahkan'] ?? 0);
        }
    }
    return $total;
}

/**
 * Total Akumulasi Penyusutan Inventaris (A.2.2) yang telah di-netting ke Inventaris (A.2.1) pada tutup buku tahun < $tahunBuku
 */
function get_penyusutan_pindahan_sebelum($tahunBuku) {
    $records = get_tutup_buku_records();
    $total = 0.0;
    foreach ($records as $thn => $r) {
        if ((int)$thn < (int)$tahunBuku) {
            $total += (float)($r['penyusutan_dipindahkan'] ?? 0);
        }
    }
    return $total;
}

/**
 * Mengambil arsip snapshot JSON dari tutup_buku_tahunan untuk tahun buku tertentu.
 * $field: 'anggota' | 'shu' | 'neraca' | 'labarugi'
 * Mengembalikan array hasil decode jika tersedia, atau null jika tahun belum ditutup / belum punya snapshot.
 */
function get_tahun_snapshot($tahun, $field) {
    static $decodedCache = [];
    $thn = (int)$tahun;
    $key = $thn . ':' . $field;
    if (array_key_exists($key, $decodedCache)) {
        return $decodedCache[$key];
    }
    $records = get_tutup_buku_records();
    $col = 'snapshot_' . $field;
    if (isset($records[$thn]) && !empty($records[$thn][$col])) {
        $parsed = json_decode($records[$thn][$col], true);
        if (is_array($parsed) && !empty($parsed)) {
            $decodedCache[$key] = $parsed;
            return $parsed;
        }
    }
    $decodedCache[$key] = null;
    return null;
}

/**
 * Mengembalikan map [anggota_id => data_anggota] dari snapshot tahun buku tertutup, atau null jika tahun aktif.
 */
function get_anggota_snapshot_map($tahun) {
    static $mapCache = [];
    $thn = (int)$tahun;
    if (array_key_exists($thn, $mapCache)) {
        return $mapCache[$thn];
    }
    $list = get_tahun_snapshot($thn, 'anggota');
    if (!is_array($list)) {
        $mapCache[$thn] = null;
        return null;
    }
    $map = [];
    foreach ($list as $row) {
        if (isset($row['id'])) {
            $map[(int)$row['id']] = $row;
        }
    }
    $mapCache[$thn] = $map;
    return $map;
}

/**
 * Resolusi nama & nomor anggota untuk sebuah transaksi berdasarkan tanggalnya.
 * Jika tanggal transaksi jatuh pada tahun buku yang sudah ditutup & memiliki snapshot_anggota,
 * maka nama/no_anggota/pekerjaan/status yang ditampilkan mengikuti arsip tahun buku tersebut
 * (tidak terpengaruh meski anggota diedit atau dihapus di tahun buku berikutnya).
 */
function resolve_anggota_by_date($anggotaId, $tanggalYmd, $fallbackNama, $fallbackNo = '') {
    $aid = (int)$anggotaId;
    if ($aid > 0 && !empty($tanggalYmd)) {
        $yr = (int)substr((string)$tanggalYmd, 0, 4);
        if ($yr >= 2000 && $yr <= 2100) {
            $snapMap = get_anggota_snapshot_map($yr);
            if ($snapMap !== null && isset($snapMap[$aid])) {
                return [
                    'nama'       => $snapMap[$aid]['nama'] ?? $fallbackNama,
                    'no_anggota' => $snapMap[$aid]['no_anggota'] ?? $fallbackNo,
                    'pekerjaan'  => $snapMap[$aid]['pekerjaan'] ?? '',
                    'status'     => $snapMap[$aid]['status'] ?? 'aktif',
                ];
            }
        }
    }
    return [
        'nama'       => $fallbackNama,
        'no_anggota' => $fallbackNo,
        'pekerjaan'  => '',
        'status'     => 'aktif',
    ];
}

/**
 * Menyusun 4 arsip snapshot (Anggota, Pembagian SHU, Kategori Neraca, Kategori Laba/Rugi)
 * pada saat proses Tutup Buku Tahunan atau Kunci Ulang.
 */
function build_tutup_buku_snapshots($db) {
    // 1. Daftar Anggota aktif/terdaftar pada tahun buku ini (kecuali yg sudah soft-delete di tahun sebelumnya)
    try {
        $anggotaRows = $db->query("
            SELECT id, no_anggota, nama, nik, pekerjaan, no_telp, alamat, status,
                   tanggal_bergabung, tanggal_keluar, tanggal_lahir
            FROM anggota
            WHERE deleted_at IS NULL
            ORDER BY id ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Exception $e) {
        $anggotaRows = $db->query("
            SELECT id, no_anggota, nama, nik, pekerjaan, no_telp, alamat, status,
                   tanggal_bergabung, tanggal_keluar, tanggal_lahir
            FROM anggota
            ORDER BY id ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
    }

    // 2. Pengaturan Pembagian SHU
    $rawShu = get_setting('pembagian_shu');
    $shuData = $rawShu ? json_decode($rawShu, true) : null;
    if (!is_array($shuData) || empty($shuData)) {
        $shuData = [
            ['nama' => 'Jasa Modal Simpanan', 'persen' => 25.00, 'locked' => true],
            ['nama' => 'Jasa Usaha Anggota (Pinjaman SP)', 'persen' => 25.00, 'locked' => true],
            ['nama' => 'Cadangan Modal', 'persen' => 20.00, 'locked' => true],
            ['nama' => 'Dana Pengurus & Pengawas', 'persen' => 10.00, 'locked' => false],
            ['nama' => 'Dana Pegawai / Karyawan', 'persen' => 10.00, 'locked' => false],
            ['nama' => 'Dana Pendidikan', 'persen' => 5.00, 'locked' => false],
            ['nama' => 'Dana Sosial', 'persen' => 5.00, 'locked' => false],
        ];
    }

    // 3. Pengaturan Kategori & Saldo Awal Neraca
    $rawNeraca = get_setting('neraca_saldo');
    $neracaData = $rawNeraca ? json_decode($rawNeraca, true) : null;
    if (!is_array($neracaData) || empty($neracaData)) {
        $neracaData = [];
    }

    // 4. Pengaturan Kategori Laba / Rugi
    $rawLr = get_setting('akun_labarugi');
    $lrData = $rawLr ? json_decode($rawLr, true) : null;
    if (!is_array($lrData) || empty($lrData)) {
        $lrData = [];
    }

    return [
        'anggota'  => json_encode($anggotaRows, JSON_UNESCAPED_UNICODE),
        'shu'      => json_encode($shuData, JSON_UNESCAPED_UNICODE),
        'neraca'   => json_encode($neracaData, JSON_UNESCAPED_UNICODE),
        'labarugi' => json_encode($lrData, JSON_UNESCAPED_UNICODE),
        'count_anggota' => count($anggotaRows),
    ];
}

/**
 * Hitung ringkasan LHU, SHU Tahun Berjalan, Neraca (Aktiva/Pasiva/Selisih), dan status kontrak pinjaman untuk 1 tahun buku
 * Digunakan oleh fitur Tutup Buku Tahunan agar 100% konsisten dengan admin/laporan.php
 */
function hitung_ringkasan_tutup_buku($db, $tahun) {
    $tahun = (int)$tahun;
    $tglMulai = sprintf('%04d-01-01', $tahun);
    $tglSelesai = sprintf('%04d-12-31', $tahun);

    // 1. Konfigurasi LHU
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

    $stBunga = $db->prepare("SELECT COALESCE(SUM(angsuran_bunga), 0) FROM angsuran WHERE tanggal_bayar BETWEEN ? AND ?");
    $stBunga->execute([$tglMulai, $tglSelesai]);
    $totBungaTahun = (float)$stBunga->fetchColumn();

    $stBk = $db->prepare("SELECT kategori, kas_masuk, kas_keluar FROM buku_kas WHERE tanggal BETWEEN ? AND ?");
    $stBk->execute([$tglMulai, $tglSelesai]);
    $rowsBk = $stBk->fetchAll(PDO::FETCH_ASSOC);

    $totalPendapatan = 0.0;
    foreach ($lrConfig['pendapatan'] ?? [] as $p) {
        $kode = trim($p['kode'] ?? '');
        $nama = trim($p['nama'] ?? '');
        if ($kode === '' && $nama === '') continue;
        $tot = 0.0;
        if ($kode === 'A.1' || stripos($nama, 'bunga pinjaman') !== false) {
            $tot += $totBungaTahun;
        }
        foreach ($rowsBk as $bk) {
            if ((strpos($bk['kategori'], "[$kode]") !== false) || (stripos($bk['kategori'], $nama) !== false)) {
                $tot += (float)$bk['kas_masuk'];
            }
        }
        $totalPendapatan += $tot;
    }

    $totalPengeluaran = 0.0;
    foreach ($lrConfig['pengeluaran'] ?? [] as $p) {
        $kode = trim($p['kode'] ?? '');
        $nama = trim($p['nama'] ?? '');
        if ($kode === '' && $nama === '') continue;
        $tot = 0.0;
        foreach ($rowsBk as $bk) {
            if ((strpos($bk['kategori'], "[$kode]") !== false) || (stripos($bk['kategori'], $nama) !== false)) {
                $tot += (float)$bk['kas_keluar'];
            }
        }
        $totalPengeluaran += $tot;
    }
    $shuTahunBerjalan = $totalPendapatan - $totalPengeluaran;

    // 2. Neraca (identik dengan admin/laporan.php)
    $rawNeraca = get_setting('neraca_saldo');
    $neracaConfig = $rawNeraca ? json_decode($rawNeraca, true) : [];

    $stSimp = $db->prepare("SELECT jenis_simpanan, COALESCE(SUM(CASE WHEN tipe_transaksi='setor' THEN nominal ELSE -nominal END), 0) AS net_val FROM simpanan WHERE tanggal <= ? GROUP BY jenis_simpanan");
    $stSimp->execute([$tglSelesai]);
    $simpMap = ['pokok' => 0.0, 'wajib' => 0.0, 'manasuka' => 0.0, 'all' => 0.0];
    foreach ($stSimp->fetchAll(PDO::FETCH_ASSOC) as $ns) {
        $v = (float)$ns['net_val'];
        $simpMap['all'] += $v;
        if ($ns['jenis_simpanan'] === 'pokok') $simpMap['pokok'] += $v;
        elseif ($ns['jenis_simpanan'] === 'wajib') $simpMap['wajib'] += $v;
        elseif (in_array($ns['jenis_simpanan'], ['sukarela', 'manasuka'], true)) $simpMap['manasuka'] += $v;
    }

    $stSpDetail = $db->prepare("
        SELECT simpanan_pendidikan_id,
               COALESCE(SUM(CASE WHEN nominal > 0 THEN nominal ELSE 0 END), 0) AS pos_val,
               COALESCE(SUM(CASE WHEN nominal < 0 THEN ABS(nominal) ELSE 0 END), 0) AS neg_val
        FROM simpanan_pendidikan_setoran
        WHERE tanggal_bayar <= ?
        GROUP BY simpanan_pendidikan_id
    ");
    $stSpDetail->execute([$tglSelesai]);
    $totSp = 0.0;
    $totSpPokok = 0.0;
    $totSpJasaOut = 0.0;
    foreach ($stSpDetail->fetchAll(PDO::FETCH_ASSOC) as $spd) {
        $posSp = (float)$spd['pos_val'];
        $negSp = (float)$spd['neg_val'];
        $totSp += ($posSp - $negSp);
        $totSpPokok += max(0.0, $posSp - $negSp);
        $totSpJasaOut += max(0.0, $negSp - $posSp);
    }

    $stPinj = $db->prepare("SELECT COALESCE(SUM(jumlah_pinjaman), 0) AS tot_cair, COALESCE(SUM(asuransi), 0) AS tot_asur FROM pinjaman WHERE tanggal_pencairan <= ? AND status IN ('berjalan', 'lunas')");
    $stPinj->execute([$tglSelesai]);
    $pinjRow = $stPinj->fetch(PDO::FETCH_ASSOC);
    $totCair = (float)($pinjRow['tot_cair'] ?? 0);
    $totAsur = (float)($pinjRow['tot_asur'] ?? 0);

    $stAngs = $db->prepare("SELECT COALESCE(SUM(jumlah_bayar), 0) AS tot_bayar, COALESCE(SUM(angsuran_pokok), 0) AS tot_pokok FROM angsuran WHERE tanggal_bayar <= ?");
    $stAngs->execute([$tglSelesai]);
    $angsRow = $stAngs->fetch(PDO::FETCH_ASSOC);
    $totAngsBayar = (float)($angsRow['tot_bayar'] ?? 0);
    $totAngsPokok = (float)($angsRow['tot_pokok'] ?? 0);

    $stBkTipe = $db->prepare("SELECT tipe_kas, COALESCE(SUM(kas_masuk - kas_keluar), 0) AS net_val FROM buku_kas WHERE tanggal <= ? GROUP BY tipe_kas");
    $stBkTipe->execute([$tglSelesai]);
    $bkTipeMap = [];
    foreach ($stBkTipe->fetchAll(PDO::FETCH_ASSOC) as $nb) {
        $bkTipeMap[$nb['tipe_kas']] = (float)$nb['net_val'];
    }

    $stBkKatNet = $db->prepare("SELECT COALESCE(SUM(kas_masuk - kas_keluar), 0) FROM buku_kas WHERE (kategori LIKE ? OR kategori LIKE ?) AND tanggal <= ?");
    $stBkKatNetTahun = $db->prepare("SELECT COALESCE(SUM(kas_masuk - kas_keluar), 0) FROM buku_kas WHERE (kategori LIKE ? OR kategori LIKE ?) AND tanggal BETWEEN ? AND ?");
    $stBkKatKontra = $db->prepare("SELECT COALESCE(SUM(kas_masuk - kas_keluar), 0) FROM buku_kas WHERE (kategori LIKE ? OR kategori = ?) AND tanggal <= ?");
    $stBkKatAT = $db->prepare("SELECT COALESCE(SUM(kas_keluar - kas_masuk), 0) FROM buku_kas WHERE (kategori LIKE ? OR kategori = ?) AND tanggal <= ?");

    $shuPindahanSebelum = get_shu_pindahan_sebelum($tahun);
    $penyusutanPindahanSebelum = get_penyusutan_pindahan_sebelum($tahun);
    $totalAktiva = 0.0;
    $totalPasiva = 0.0;
    $saldoA21 = 0.0;
    $saldoA22 = 0.0;
    $saldoB41 = 0.0;
    $saldoB42 = 0.0;
    $groupTotals = ['A1' => 0.0, 'A2' => 0.0, 'B1' => 0.0, 'B2' => 0.0, 'B3' => 0.0, 'B4' => 0.0];

    foreach ($neracaConfig as $grpKey => $grp) {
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
                    $saldoReal = $saldoAwal + $simpMap['all'] + $totSp - $totCair + $totAngsBayar + $totAsur + ($bkTipeMap['kas_sp'] ?? 0.0);
                } elseif ($kode === 'A.1.2' || strpos($namaLower, 'pusat') !== false || strpos($namaLower, 'kas umum') !== false) {
                    $saldoReal = $saldoAwal + ($bkTipeMap['kas_umum'] ?? 0.0);
                } elseif ($kode === 'A.1.3' || strpos($namaLower, 'bank') !== false) {
                    $saldoReal = $saldoAwal + ($bkTipeMap['kas_bank'] ?? 0.0);
                } elseif ($kode === 'A.1.4' || strpos($namaLower, 'toko') !== false) {
                    $saldoReal = $saldoAwal + ($bkTipeMap['kas_toko'] ?? 0.0);
                } elseif ($kode === 'A.1.5' || strpos($namaLower, 'piutang') !== false) {
                    $saldoReal = $saldoAwal + max(0, $totCair - $totAngsPokok);
                } else {
                    $stBkKatNet->execute([$likeKode, $likeNama, $tglSelesai]);
                    $saldoReal = $saldoAwal + (float)$stBkKatNet->fetchColumn();
                }
            } elseif ($grpKey === 'A2') {
                if ($isKontra) {
                    $stBkKatKontra->execute([$likeKode, $nama, $tglSelesai]);
                    $saldoReal = abs($saldoAwal) + (float)$stBkKatKontra->fetchColumn() - $penyusutanPindahanSebelum;
                    $saldoA22 += $saldoReal;
                } else {
                    $stBkKatAT->execute([$likeKode, $nama, $tglSelesai]);
                    $saldoReal = $saldoAwal + (float)$stBkKatAT->fetchColumn() - $penyusutanPindahanSebelum;
                    $saldoA21 += $saldoReal;
                }
            } elseif ($grpKey === 'B1') {
                if (strpos($namaLower, 'manasuka') !== false || strpos($namaLower, 'sukarela') !== false) {
                    $saldoReal = $saldoAwal + $simpMap['manasuka'];
                } elseif ($kode === 'B.1.4' || strpos($namaLower, 'jasa simpanan pendidikan') !== false) {
                    $stBkKatNet->execute([$likeKode, $likeNama, $tglSelesai]);
                    $saldoReal = $saldoAwal + (float)$stBkKatNet->fetchColumn() - $totSpJasaOut;
                } elseif ($kode === 'B.1.3' || strpos($namaLower, 'pendidikan') !== false) {
                    $saldoReal = $saldoAwal + $totSpPokok;
                } else {
                    $stBkKatNet->execute([$likeKode, $likeNama, $tglSelesai]);
                    $saldoReal = $saldoAwal + (float)$stBkKatNet->fetchColumn();
                }
            } elseif ($grpKey === 'B2') {
                $stBkKatNet->execute([$likeKode, $likeNama, $tglSelesai]);
                $saldoReal = $saldoAwal + (float)$stBkKatNet->fetchColumn();
            } elseif ($grpKey === 'B3') {
                if (strpos($namaLower, 'simpanan pokok') !== false) {
                    $saldoReal = $saldoAwal + $simpMap['pokok'];
                } elseif (strpos($namaLower, 'simpanan wajib') !== false) {
                    $saldoReal = $saldoAwal + $simpMap['wajib'];
                } elseif ($kode === 'B.3.4' || strpos($namaLower, 'asuransi') !== false) {
                    $stBkKatNet->execute([$likeKode, $likeNama, $tglSelesai]);
                    $saldoReal = $saldoAwal + $totAsur + (float)$stBkKatNet->fetchColumn();
                } else {
                    $stBkKatNet->execute([$likeKode, $likeNama, $tglSelesai]);
                    $saldoReal = $saldoAwal + (float)$stBkKatNet->fetchColumn();
                }
            } elseif ($grpKey === 'B4') {
                if ($kode === 'B.4.2' || strpos($namaLower, 'tahun berjalan') !== false) {
                    $stBkKatNetTahun->execute(['%[B.4.2]%', '%Tahun Berjalan%', $tglMulai, $tglSelesai]);
                    $saldoReal = $saldoAwal + $shuTahunBerjalan + (float)$stBkKatNetTahun->fetchColumn();
                    $saldoB42 = $saldoReal;
                } else {
                    $stBkKatNet->execute(['%[B.4.1]%', '%Tahun Sebelumnya%', $tglSelesai]);
                    $saldoReal = $saldoAwal + $shuPindahanSebelum + (float)$stBkKatNet->fetchColumn();
                    $saldoB41 = $saldoReal;
                }
            }

            if ($grpKey === 'A1') {
                $totalAktiva += $saldoReal;
                $groupTotals['A1'] += $saldoReal;
            } elseif ($grpKey === 'A2') {
                $valA2 = $isKontra ? -$saldoReal : $saldoReal;
                $totalAktiva += $valA2;
                $groupTotals['A2'] += $valA2;
            } else {
                $totalPasiva += $saldoReal;
                if (isset($groupTotals[$grpKey])) $groupTotals[$grpKey] += $saldoReal;
            }
        }
    }

    // 3. Cek kontrak pinjaman yang statusnya tidak sinkron
    $unsyncedLoans = (int)$db->query("
        SELECT COUNT(*) FROM (
            SELECT p.id, p.jumlah_pinjaman, p.status, COALESCE(SUM(a.angsuran_pokok), 0) AS paid
            FROM pinjaman p
            LEFT JOIN angsuran a ON p.id = a.pinjaman_id
            WHERE COALESCE(p.tanggal_pencairan, p.tanggal_pengajuan) <= '{$tglSelesai}'
            GROUP BY p.id
            HAVING ((p.jumlah_pinjaman - paid) <= 0.5 AND p.status != 'lunas')
                OR ((p.jumlah_pinjaman - paid) > 0.5 AND p.status = 'lunas')
        ) t
    ")->fetchColumn();

    $selisih = abs($totalAktiva - $totalPasiva);
    return [
        'tahun'            => $tahun,
        'total_pendapatan' => $totalPendapatan,
        'total_pengeluaran'=> $totalPengeluaran,
        'shu_tahun_berjalan' => $shuTahunBerjalan,
        'shu_pindahan_sebelum' => $shuPindahanSebelum,
        'penyusutan_pindahan_sebelum' => $penyusutanPindahanSebelum,
        'saldo_a21'        => $saldoA21,
        'saldo_a22'        => $saldoA22,
        'saldo_b41'        => $saldoB41,
        'saldo_b42'        => $saldoB42,
        'total_aktiva'     => $totalAktiva,
        'total_pasiva'     => $totalPasiva,
        'group_totals'     => $groupTotals,
        'selisih'          => $selisih,
        'is_balance'       => ($selisih < 1.0),
        'unsynced_loans'   => $unsyncedLoans
    ];
}

// =========================================================================
// PERSISTENSI FILTER BULAN & TAHUN (COOKIE 1 TAHUN + SESSION - TAHAN LOGOUT)
// =========================================================================

function get_saved_period_filter($key) {
    $cookieName = 'gatra_flt_' . preg_replace('/[^a-zA-Z0-9_]/', '_', (string)$key);
    if (!empty($_SESSION['gatra_filters'][$key]) && is_array($_SESSION['gatra_filters'][$key])) {
        return $_SESSION['gatra_filters'][$key];
    }
    if (!empty($_COOKIE[$cookieName])) {
        $decoded = json_decode((string)$_COOKIE[$cookieName], true);
        if (is_array($decoded)) {
            $_SESSION['gatra_filters'][$key] = $decoded;
            return $decoded;
        }
    }
    return null;
}

function save_period_filter($key, array $data) {
    $cookieName = 'gatra_flt_' . preg_replace('/[^a-zA-Z0-9_]/', '_', (string)$key);
    $_SESSION['gatra_filters'][$key] = $data;
    $json = json_encode($data, JSON_UNESCAPED_UNICODE);
    $_COOKIE[$cookieName] = $json;
    if (!headers_sent()) {
        setcookie($cookieName, $json, [
            'expires'  => time() + (365 * 86400),
            'path'     => '/',
            'samesite' => 'Lax',
        ]);
    }
}

function clear_period_filter($key) {
    $cookieName = 'gatra_flt_' . preg_replace('/[^a-zA-Z0-9_]/', '_', (string)$key);
    unset($_SESSION['gatra_filters'][$key], $_COOKIE[$cookieName]);
    if (!headers_sent()) {
        setcookie($cookieName, '', [
            'expires'  => time() - 3600,
            'path'     => '/',
            'samesite' => 'Lax',
        ]);
    }
}

// =========================================================================
// SINKRONISASI KATEGORI REKENING PENGATURAN (LABA/RUGI & NERACA) -> BUKU KAS
// =========================================================================

function sync_buku_kas_kategori($db, array $oldItems, array $newItems) {
    $updated = 0;
    try {
        // Lindungi transaksi tahun buku yang sudah ditutup & dikunci agar kategori historisnya TIDAK berubah!
        $lockedUntil = get_locked_until_date();
        if ($lockedUntil) {
            $stUpdExact = $db->prepare("UPDATE buku_kas SET kategori = ? WHERE kategori = ? AND tanggal > ?");
            $stUpdCode  = $db->prepare("UPDATE buku_kas SET kategori = ? WHERE kategori LIKE ? AND kategori != ? AND tanggal > ?");
        } else {
            $stUpdExact = $db->prepare("UPDATE buku_kas SET kategori = ? WHERE kategori = ?");
            $stUpdCode  = $db->prepare("UPDATE buku_kas SET kategori = ? WHERE kategori LIKE ? AND kategori != ?");
        }

        // 1. Cocokkan berdasarkan indeks baris (jika kode berubah sekaligus nama berubah)
        foreach ($newItems as $idx => $nIt) {
            $nKode = trim($nIt['kode'] ?? '');
            $nNama = trim($nIt['nama'] ?? '');
            if ($nNama === '') continue;
            $newVal = ($nKode !== '' ? "[{$nKode}] " : '') . $nNama;

            if (isset($oldItems[$idx])) {
                $oKode = trim($oldItems[$idx]['kode'] ?? '');
                $oNama = trim($oldItems[$idx]['nama'] ?? '');
                if ($oNama !== '') {
                    $oldVal = ($oKode !== '' ? "[{$oKode}] " : '') . $oNama;
                    if ($oldVal !== $newVal) {
                        $lockedUntil ? $stUpdExact->execute([$newVal, $oldVal, $lockedUntil]) : $stUpdExact->execute([$newVal, $oldVal]);
                        $updated += $stUpdExact->rowCount();
                    }
                }
            }

            // 2. Cocokkan berdasarkan kode [KODE] agar semua transaksi berkode sama ikut terupdate namanya
            if ($nKode !== '') {
                $lockedUntil ? $stUpdCode->execute([$newVal, "[{$nKode}] %", $newVal, $lockedUntil]) : $stUpdCode->execute([$newVal, "[{$nKode}] %", $newVal]);
                $updated += $stUpdCode->rowCount();
            }
        }
    } catch (Exception $e) {}
    return $updated;
}

// =========================================================================
// TABEL TARIF ASURANSI JIWA PINJAMAN KOPERASI (EDITABLE DI PENGATURAN)
// =========================================================================

function get_default_tarif_asuransi() {
    return [
        ['usia_min' => 20, 'usia_max' => 30,   'sem' => [1 => 0.50, 2 => 0.55, 3 => 0.60, 4 => 0.65, 5 => 0.70, 6 => 0.75]],
        ['usia_min' => 31, 'usia_max' => 35,   'sem' => [1 => 0.55, 2 => 0.60, 3 => 0.65, 4 => 0.70, 5 => 0.75, 6 => 0.80]],
        ['usia_min' => 36, 'usia_max' => 40,   'sem' => [1 => 0.60, 2 => 0.65, 3 => 0.70, 4 => 0.75, 5 => 0.80, 6 => 0.85]],
        ['usia_min' => 41, 'usia_max' => 45,   'sem' => [1 => 0.65, 2 => 0.70, 3 => 0.75, 4 => 0.80, 5 => 0.85, 6 => 0.90]],
        ['usia_min' => 46, 'usia_max' => 50,   'sem' => [1 => 0.70, 2 => 0.75, 3 => 0.80, 4 => 0.85, 5 => 0.90, 6 => 0.95]],
        ['usia_min' => 51, 'usia_max' => 55,   'sem' => [1 => 0.75, 2 => 0.80, 3 => 0.85, 4 => 0.90, 5 => 0.95, 6 => 1.00]],
        ['usia_min' => 56, 'usia_max' => 60,   'sem' => [1 => 0.80, 2 => 0.85, 3 => 0.90, 4 => 0.95, 5 => 1.00, 6 => 1.05]],
        ['usia_min' => 61, 'usia_max' => null, 'sem' => [1 => 0.85, 2 => 0.90, 3 => 0.95, 4 => 1.00, 5 => 1.05, 6 => 1.10]],
    ];
}

function get_tarif_asuransi() {
    $raw = get_setting('tarif_asuransi');
    if ($raw) {
        $decoded = json_decode($raw, true);
        if (is_array($decoded) && !empty($decoded)) {
            return $decoded;
        }
    }
    return get_default_tarif_asuransi();
}

function hitung_usia_tahun($tanggalLahir, $refDate = null) {
    if (empty($tanggalLahir)) return null;
    try {
        $dob = new DateTime($tanggalLahir);
        $ref = $refDate ? new DateTime($refDate) : new DateTime();
        if ($dob > $ref) return 0;
        return (int)$dob->diff($ref)->y;
    } catch (Exception $e) {
        return null;
    }
}

function hitung_asuransi_pinjaman($plafon, $tenorBulan, $usia) {
    $plafon = (float)$plafon;
    $tenorBulan = (int)$tenorBulan;
    if ($plafon <= 0 || $tenorBulan <= 0 || $usia === null || $usia === '') {
        return ['nominal' => 0, 'persen' => 0, 'semester' => 0];
    }
    $usia = (int)$usia;
    $semester = max(1, min(6, (int)ceil($tenorBulan / 6)));
    $table = get_tarif_asuransi();
    $matchedRow = null;
    foreach ($table as $row) {
        $minU = (int)($row['usia_min'] ?? 0);
        $maxU = ($row['usia_max'] === null || $row['usia_max'] === '') ? 999 : (int)$row['usia_max'];
        if ($usia >= $minU && $usia <= $maxU) {
            $matchedRow = $row;
            break;
        }
    }
    if (!$matchedRow && !empty($table)) {
        $first = $table[0];
        $last = $table[count($table) - 1];
        $matchedRow = ($usia < (int)($first['usia_min'] ?? 20)) ? $first : $last;
    }
    $persen = (float)($matchedRow['sem'][$semester] ?? $matchedRow['sem'][(string)$semester] ?? 0);
    return [
        'nominal'  => round($plafon * ($persen / 100.0)),
        'persen'   => $persen,
        'semester' => $semester,
    ];
}


