<?php
/**
 * Konfigurasi Database Koperasi Gatra Teknika
 * Mendukung PostgreSQL (Supabase), MySQL/MariaDB (Hosting Rumahweb & Laragon), serta Auto-Fallback SQLite
 */

// Mulai sesi jika belum dimulai
if (session_status() === PHP_SESSION_NONE) {
    session_start();
}

// Aktifkan output buffering + kompresi Gzip (aman untuk redirect header & memangkas ukuran transfer ~85-95%)
if (!ob_get_level()) {
    $isDownloadReq = isset($_GET['export']) || isset($_GET['download_template'])
        || (isset($_GET['action']) && in_array($_GET['action'], ['download_sqlite', 'download_backup'], true));
    $canGzip = (PHP_SAPI !== 'cli')
        && !$isDownloadReq
        && function_exists('ob_gzhandler')
        && !ini_get('zlib.output_compression')
        && stripos($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '', 'gzip') !== false;
    if ($canGzip) {
        ob_start('ob_gzhandler');
    } else {
        ob_start();
    }
}

// Pengaturan Konfigurasi Database (membaca Environment Variables terlebih dahulu untuk Cloud/Docker/Supabase)
// Driver mode: 'pgsql' (Supabase), 'mysql' (Rumahweb/Laragon), 'sqlite', atau 'auto'
define('DB_DRIVER_MODE', getenv('DB_DRIVER') ?: 'auto');
define('DB_HOST', getenv('DB_HOST') ?: 'localhost');
define('DB_PORT', getenv('DB_PORT') ?: '6543');
define('DB_USER', getenv('DB_USER') ?: 'root');
define('DB_PASS', getenv('DB_PASS') !== false ? getenv('DB_PASS') : '');
define('DB_NAME', getenv('DB_NAME') ?: 'gatra_core');
define('DB_SSLMODE', getenv('DB_SSLMODE') ?: 'require');

$pdo = null;

function get_db_connection() {
    global $pdo;
    if ($pdo !== null) {
        return $pdo;
    }

    $driver_mode = strtolower(DB_DRIVER_MODE);
    $connected = false;
    $sqlitePath = __DIR__ . '/../data/koperasi.sqlite';
    $httpHost = strtolower($_SERVER['HTTP_HOST'] ?? 'localhost');
    $isLocalEnv = (PHP_SAPI === 'cli') || str_starts_with($httpHost, 'localhost') || str_starts_with($httpHost, '127.0.0.1');

    // Mode PostgreSQL (Supabase)
    if ($driver_mode === 'pgsql') {
        try {
            $dsn = "pgsql:host=" . DB_HOST . ";port=" . DB_PORT . ";dbname=" . DB_NAME . ";sslmode=" . DB_SSLMODE;
            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                // Wajib true saat menggunakan Supabase Transaction Pooler (port 6543)
                PDO::ATTR_EMULATE_PREPARES   => true,
            ];
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
            $connected = true;
        } catch (PDOException $e) {
            die("Gagal terkoneksi ke Database PostgreSQL (Supabase): " . $e->getMessage() .
                "<br><br>Pastikan Environment Variables (DB_HOST, DB_PORT, DB_NAME, DB_USER, DB_PASS) sudah benar dan ekstensi PHP pdo_pgsql aktif.");
        }
    }

    // Mode 'auto': di lingkungan lokal dengan file SQLite aktif, langsung gunakan SQLite tanpa membuang waktu koneksi MySQL gagal
    $tryMysql = !$connected && (($driver_mode === 'mysql') || ($driver_mode === 'auto' && !($isLocalEnv && file_exists($sqlitePath))));

    if ($tryMysql) {
        try {
            $dsn = "mysql:host=" . DB_HOST . ";dbname=" . DB_NAME . ";charset=utf8mb4";
            $options = [
                PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES   => false,
            ];
            $pdo = new PDO($dsn, DB_USER, DB_PASS, $options);
            $connected = true;
        } catch (PDOException $e) {
            // Jika mode paksa MySQL, lempar error
            if ($driver_mode === 'mysql') {
                die("Gagal terkoneksi ke Database MySQL Rumahweb/Laragon: " . $e->getMessage() . 
                    "<br><br>Pastikan database '" . DB_NAME . "' sudah dibuat dan kredensial di config/database.php sudah benar.");
            }
            // Jika mode 'auto', fallback ke SQLite agar aplikasi tetap langsung jalan
            $connected = false;
        }
    }

    // Fallback atau mode SQLite
    if (!$connected) {
        try {
            $dataDir = __DIR__ . '/../data';
            if (!is_dir($dataDir)) {
                mkdir($dataDir, 0777, true);
            }
            $dsn = "sqlite:" . $sqlitePath;
            $pdo = new PDO($dsn);
            $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

            // Aktifkan foreign keys dan optimasi performa SQLite (WAL + RAM cache + mmap)
            $pdo->exec("PRAGMA foreign_keys = ON;");
            $pdo->exec("PRAGMA journal_mode = WAL;");
            $pdo->exec("PRAGMA synchronous = NORMAL;");
            $pdo->exec("PRAGMA cache_size = -16000;");
            $pdo->exec("PRAGMA temp_store = MEMORY;");
            $pdo->exec("PRAGMA mmap_size = 67108864;");
            $pdo->exec("PRAGMA busy_timeout = 5000;");
        } catch (PDOException $e) {
            die("Gagal menginisialisasi Database SQLite: " . $e->getMessage());
        }
    }

    return $pdo;
}

// Inisialisasi koneksi
$db = get_db_connection();

// Jalankan auto installer / database seeder jika tabel belum ada
require_once __DIR__ . '/init_db.php';
initialize_database($db);
