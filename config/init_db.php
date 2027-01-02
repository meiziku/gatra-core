<?php
/**
 * Database Auto-Initializer & Seeder
 * Mendukung PostgreSQL (Supabase), MySQL, dan SQLite secara transparan
 */

define('GATRA_SCHEMA_VERSION', '9');

/**
 * Helper upsert tabel pengaturan lintas driver (PostgreSQL, MySQL, SQLite)
 */
function db_upsert_pengaturan($pdo, $kunci, $nilai) {
    if ($pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql') {
        $stmt = $pdo->prepare("INSERT INTO pengaturan (kunci, nilai) VALUES (?, ?) ON CONFLICT (kunci) DO UPDATE SET nilai = EXCLUDED.nilai");
    } else {
        $stmt = $pdo->prepare("REPLACE INTO pengaturan (kunci, nilai) VALUES (?, ?)");
    }
    return $stmt->execute([$kunci, $nilai]);
}

function initialize_database($pdo) {
    // Fast path: jika sesi sudah memverifikasi versi skema saat ini, 0 query!
    if (isset($_SESSION['gatra_schema_ver']) && $_SESSION['gatra_schema_ver'] === GATRA_SCHEMA_VERSION) {
        return;
    }
    // Cek cepat versi skema (1 query ringan saja di awal sesi)
    try {
        $ver = $pdo->query("SELECT nilai FROM pengaturan WHERE kunci = 'db_schema_version' LIMIT 1")->fetchColumn();
        if ($ver === GATRA_SCHEMA_VERSION) {
            $_SESSION['gatra_schema_ver'] = GATRA_SCHEMA_VERSION;
            return;
        }
    } catch (Exception $e) {
        // Lanjutkan pemeriksaan/migrasi
    }

    // Cek apakah tabel 'users' sudah ada
    try {
        $checkStmt = $pdo->query("SELECT 1 FROM users LIMIT 1");
        $hasUsersTable = ($checkStmt !== false);
        if ($checkStmt) {
            $checkStmt->closeCursor();
        }
        if ($hasUsersTable) {
            $drv = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

            // Pastikan kolom tanggal_keluar dan tanggal_lahir sudah ada di tabel anggota
            try {
                if ($drv === 'pgsql') {
                    $pdo->exec("ALTER TABLE anggota ADD COLUMN IF NOT EXISTS tanggal_keluar DATE NULL");
                } else {
                    $pdo->exec("ALTER TABLE anggota ADD COLUMN tanggal_keluar DATE NULL");
                }
            } catch (Exception $e) {}
            try {
                if ($drv === 'pgsql') {
                    $pdo->exec("ALTER TABLE anggota ADD COLUMN IF NOT EXISTS tanggal_lahir DATE NULL");
                } else {
                    $pdo->exec("ALTER TABLE anggota ADD COLUMN tanggal_lahir DATE NULL");
                }
            } catch (Exception $e) {}
            try {
                if ($drv === 'pgsql') {
                    $pdo->exec("ALTER TABLE anggota ADD COLUMN IF NOT EXISTS deleted_at VARCHAR(30) NULL");
                } else {
                    $pdo->exec("ALTER TABLE anggota ADD COLUMN deleted_at VARCHAR(30) NULL");
                }
            } catch (Exception $e) {}

            // Pastikan kolom asuransi sudah ada di tabel pinjaman
            try {
                if ($drv === 'pgsql') {
                    $pdo->exec("ALTER TABLE pinjaman ADD COLUMN IF NOT EXISTS asuransi NUMERIC(15,2) DEFAULT 0");
                } else {
                    $pdo->exec("ALTER TABLE pinjaman ADD COLUMN asuransi DECIMAL(15,2) DEFAULT 0");
                }
            } catch (Exception $e) {}

            // Pastikan kolom role pada tabel users mendukung multi-level admin (super_admin, bendahara, bendahara_sp, pengurus)
            if ($drv === 'mysql') {
                try {
                    $pdo->exec("ALTER TABLE `users` MODIFY COLUMN `role` VARCHAR(30) NOT NULL");
                } catch (Exception $e) {}
            }
            try {
                $pdo->exec("UPDATE users SET role = 'super_admin' WHERE role = 'admin'");
            } catch (Exception $e) {}

            // Pastikan tabel pengaturan tersedia dan terisi
            ensure_pengaturan_table($pdo);

            // Pastikan tabel simpanan pendidikan tersedia (dan ENUM MySQL mendukung 'lunas')
            ensure_simpanan_pendidikan_tables($pdo);

            // Pastikan kolom urutan_input tersedia dan terisi pada tabel transaksi SP
            ensure_urutan_input_columns($pdo);

            // Pastikan tabel buku kas (Kas Umum, Kas Bank, Kas Toko, Kas SP) tersedia
            ensure_buku_kas_table($pdo);

            // Pastikan tabel tutup buku tahunan tersedia
            ensure_tutup_buku_table($pdo);

            // Pastikan seluruh index performa tersedia
            ensure_performance_indexes($pdo);

            // Tandai skema sudah mutakhir
            try {
                db_upsert_pengaturan($pdo, 'db_schema_version', GATRA_SCHEMA_VERSION);
                $_SESSION['gatra_schema_ver'] = GATRA_SCHEMA_VERSION;
            } catch (Exception $e) {}

            return; // Database sudah terinisialisasi & dimigrasi
        }
    } catch (Exception $e) {
        // Tabel belum ada, lanjutkan instalasi
    }

    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

    if ($driver === 'sqlite') {
        // SQL Schema untuk SQLite
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS users (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                username VARCHAR(50) UNIQUE NOT NULL,
                password VARCHAR(255) NOT NULL,
                role VARCHAR(20) NOT NULL,
                nama_lengkap VARCHAR(100) NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE IF NOT EXISTS anggota (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id INTEGER,
                no_anggota VARCHAR(30) UNIQUE NOT NULL,
                nama VARCHAR(100) NOT NULL,
                nik VARCHAR(30),
                alamat TEXT,
                no_telp VARCHAR(30),
                pekerjaan VARCHAR(100),
                tanggal_bergabung DATE,
                tanggal_keluar DATE NULL,
                tanggal_lahir DATE NULL,
                status VARCHAR(20) DEFAULT 'aktif',
                FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE SET NULL
            );

            CREATE TABLE IF NOT EXISTS simpanan (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                anggota_id INTEGER NOT NULL,
                jenis_simpanan VARCHAR(30) NOT NULL, -- pokok, wajib, sukarela
                tipe_transaksi VARCHAR(20) NOT NULL, -- setor, tarik
                nominal DECIMAL(15,2) NOT NULL,
                tanggal DATE NOT NULL,
                keterangan VARCHAR(255),
                petugas VARCHAR(100),
                urutan_input BIGINT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (anggota_id) REFERENCES anggota(id) ON DELETE CASCADE
            );

            CREATE TABLE IF NOT EXISTS pinjaman (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                no_pinjaman VARCHAR(40) UNIQUE NOT NULL,
                anggota_id INTEGER NOT NULL,
                jumlah_pinjaman DECIMAL(15,2) NOT NULL,
                bunga_persen DECIMAL(5,2) NOT NULL DEFAULT 1.0, -- misal 1% per bulan
                lama_bulan INTEGER NOT NULL, -- tenor
                angsuran_pokok DECIMAL(15,2) NOT NULL,
                angsuran_bunga DECIMAL(15,2) NOT NULL,
                total_angsuran_bulanan DECIMAL(15,2) NOT NULL,
                total_harus_dibayar DECIMAL(15,2) NOT NULL,
                tanggal_pengajuan DATE NOT NULL,
                tanggal_pencairan DATE,
                status VARCHAR(20) DEFAULT 'berjalan', -- menunggu, disetujui, ditolak, berjalan, lunas
                keterangan TEXT,
                asuransi DECIMAL(15,2) DEFAULT 0,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (anggota_id) REFERENCES anggota(id) ON DELETE CASCADE
            );

            CREATE TABLE IF NOT EXISTS angsuran (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                pinjaman_id INTEGER NOT NULL,
                angsuran_ke INTEGER NOT NULL,
                jumlah_bayar DECIMAL(15,2) NOT NULL,
                angsuran_pokok DECIMAL(15,2) NOT NULL,
                angsuran_bunga DECIMAL(15,2) NOT NULL,
                denda DECIMAL(15,2) DEFAULT 0,
                tanggal_bayar DATE NOT NULL,
                petugas VARCHAR(100),
                keterangan VARCHAR(255),
                urutan_input BIGINT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (pinjaman_id) REFERENCES pinjaman(id) ON DELETE CASCADE
            );
        ");
    } elseif ($driver === 'pgsql') {
        // SQL Schema untuk PostgreSQL (Supabase)
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS users (
                id SERIAL PRIMARY KEY,
                username VARCHAR(50) UNIQUE NOT NULL,
                password VARCHAR(255) NOT NULL,
                role VARCHAR(30) NOT NULL DEFAULT 'anggota',
                nama_lengkap VARCHAR(100) NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE IF NOT EXISTS anggota (
                id SERIAL PRIMARY KEY,
                user_id INT NULL REFERENCES users(id) ON DELETE SET NULL,
                no_anggota VARCHAR(30) UNIQUE NOT NULL,
                nama VARCHAR(100) NOT NULL,
                nik VARCHAR(30) NULL,
                alamat TEXT NULL,
                no_telp VARCHAR(30) NULL,
                pekerjaan VARCHAR(100) NULL,
                tanggal_bergabung DATE NOT NULL,
                tanggal_keluar DATE NULL,
                tanggal_lahir DATE NULL,
                status VARCHAR(20) DEFAULT 'aktif' CHECK (status IN ('aktif', 'nonaktif'))
            );

            CREATE TABLE IF NOT EXISTS simpanan (
                id SERIAL PRIMARY KEY,
                anggota_id INT NOT NULL REFERENCES anggota(id) ON DELETE CASCADE,
                jenis_simpanan VARCHAR(30) NOT NULL CHECK (jenis_simpanan IN ('pokok', 'wajib', 'sukarela')),
                tipe_transaksi VARCHAR(20) NOT NULL DEFAULT 'setor' CHECK (tipe_transaksi IN ('setor', 'tarik')),
                nominal NUMERIC(15,2) NOT NULL,
                tanggal DATE NOT NULL,
                keterangan VARCHAR(255) NULL,
                petugas VARCHAR(100) NULL,
                urutan_input BIGINT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE IF NOT EXISTS pinjaman (
                id SERIAL PRIMARY KEY,
                no_pinjaman VARCHAR(40) UNIQUE NOT NULL,
                anggota_id INT NOT NULL REFERENCES anggota(id) ON DELETE CASCADE,
                jumlah_pinjaman NUMERIC(15,2) NOT NULL,
                bunga_persen NUMERIC(5,2) NOT NULL DEFAULT 1.0,
                lama_bulan INT NOT NULL,
                angsuran_pokok NUMERIC(15,2) NOT NULL,
                angsuran_bunga NUMERIC(15,2) NOT NULL,
                total_angsuran_bulanan NUMERIC(15,2) NOT NULL,
                total_harus_dibayar NUMERIC(15,2) NOT NULL,
                tanggal_pengajuan DATE NOT NULL,
                tanggal_pencairan DATE NULL,
                status VARCHAR(20) DEFAULT 'berjalan' CHECK (status IN ('menunggu', 'disetujui', 'ditolak', 'berjalan', 'lunas')),
                keterangan TEXT NULL,
                asuransi NUMERIC(15,2) DEFAULT 0,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            );

            CREATE TABLE IF NOT EXISTS angsuran (
                id SERIAL PRIMARY KEY,
                pinjaman_id INT NOT NULL REFERENCES pinjaman(id) ON DELETE CASCADE,
                angsuran_ke INT NOT NULL,
                jumlah_bayar NUMERIC(15,2) NOT NULL,
                angsuran_pokok NUMERIC(15,2) NOT NULL,
                angsuran_bunga NUMERIC(15,2) NOT NULL,
                denda NUMERIC(15,2) DEFAULT 0,
                tanggal_bayar DATE NOT NULL,
                petugas VARCHAR(100) NULL,
                keterangan VARCHAR(255) NULL,
                urutan_input BIGINT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
            );
        ");
    } else {
        // Schema untuk MySQL / MariaDB (Rumahweb cPanel)
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS `users` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `username` VARCHAR(50) UNIQUE NOT NULL,
                `password` VARCHAR(255) NOT NULL,
                `role` VARCHAR(30) NOT NULL,
                `nama_lengkap` VARCHAR(100) NOT NULL,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

            CREATE TABLE IF NOT EXISTS `anggota` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `user_id` INT NULL,
                `no_anggota` VARCHAR(30) UNIQUE NOT NULL,
                `nama` VARCHAR(100) NOT NULL,
                `nik` VARCHAR(30) NULL,
                `alamat` TEXT NULL,
                `no_telp` VARCHAR(30) NULL,
                `pekerjaan` VARCHAR(100) NULL,
                `tanggal_bergabung` DATE NOT NULL,
                `tanggal_keluar` DATE NULL,
                `tanggal_lahir` DATE NULL,
                `status` ENUM('aktif', 'nonaktif') DEFAULT 'aktif',
                FOREIGN KEY (`user_id`) REFERENCES `users`(`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

            CREATE TABLE IF NOT EXISTS `simpanan` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `anggota_id` INT NOT NULL,
                `jenis_simpanan` ENUM('pokok', 'wajib', 'sukarela') NOT NULL,
                `tipe_transaksi` ENUM('setor', 'tarik') NOT NULL DEFAULT 'setor',
                `nominal` DECIMAL(15,2) NOT NULL,
                `tanggal` DATE NOT NULL,
                `keterangan` VARCHAR(255) NULL,
                `petugas` VARCHAR(100) NULL,
                `urutan_input` BIGINT NULL,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (`anggota_id`) REFERENCES `anggota`(`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

            CREATE TABLE IF NOT EXISTS `pinjaman` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `no_pinjaman` VARCHAR(40) UNIQUE NOT NULL,
                `anggota_id` INT NOT NULL,
                `jumlah_pinjaman` DECIMAL(15,2) NOT NULL,
                `bunga_persen` DECIMAL(5,2) NOT NULL DEFAULT 1.0,
                `lama_bulan` INT NOT NULL,
                `angsuran_pokok` DECIMAL(15,2) NOT NULL,
                `angsuran_bunga` DECIMAL(15,2) NOT NULL,
                `total_angsuran_bulanan` DECIMAL(15,2) NOT NULL,
                `total_harus_dibayar` DECIMAL(15,2) NOT NULL,
                `tanggal_pengajuan` DATE NOT NULL,
                `tanggal_pencairan` DATE NULL,
                `status` ENUM('menunggu', 'disetujui', 'ditolak', 'berjalan', 'lunas') DEFAULT 'berjalan',
                `keterangan` TEXT NULL,
                `asuransi` DECIMAL(15,2) DEFAULT 0,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (`anggota_id`) REFERENCES `anggota`(`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

            CREATE TABLE IF NOT EXISTS `angsuran` (
                `id` INT AUTO_INCREMENT PRIMARY KEY,
                `pinjaman_id` INT NOT NULL,
                `angsuran_ke` INT NOT NULL,
                `jumlah_bayar` DECIMAL(15,2) NOT NULL,
                `angsuran_pokok` DECIMAL(15,2) NOT NULL,
                `angsuran_bunga` DECIMAL(15,2) NOT NULL,
                `denda` DECIMAL(15,2) DEFAULT 0,
                `tanggal_bayar` DATE NOT NULL,
                `petugas` VARCHAR(100) NULL,
                `keterangan` VARCHAR(255) NULL,
                `urutan_input` BIGINT NULL,
                `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (`pinjaman_id`) REFERENCES `pinjaman`(`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
        ");
    }

    // Seed Data Awal
    seed_initial_data($pdo);
    ensure_pengaturan_table($pdo);
    ensure_simpanan_pendidikan_tables($pdo);
    ensure_urutan_input_columns($pdo);
    ensure_buku_kas_table($pdo);
    ensure_tutup_buku_table($pdo);
    ensure_performance_indexes($pdo);
    try {
        db_upsert_pengaturan($pdo, 'db_schema_version', GATRA_SCHEMA_VERSION);
    } catch (Exception $e) {}
}

function seed_initial_data($pdo) {
    // 1. Akun Admin Utama
    $passAdmin = password_hash('admin123', PASSWORD_DEFAULT);
    $stmt = $pdo->prepare("INSERT INTO users (username, password, role, nama_lengkap) VALUES (?, ?, 'super_admin', ?)");
    $stmt->execute(['admin', $passAdmin, 'Administrator Utama']);

    // Pastikan tabel pengaturan diinisialisasi
    ensure_pengaturan_table($pdo);
}

/**
 * Memastikan tabel pengaturan tersedia beserta data default koperasi dan pembagian SHU
 */
function ensure_pengaturan_table($pdo) {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

    try {
        if ($driver === 'sqlite' || $driver === 'pgsql') {
            $pdo->exec("CREATE TABLE IF NOT EXISTS pengaturan (kunci VARCHAR(100) PRIMARY KEY, nilai TEXT);");
        } else {
            $pdo->exec("CREATE TABLE IF NOT EXISTS `pengaturan` (`kunci` VARCHAR(100) PRIMARY KEY, `nilai` TEXT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;");
        }

        // 1. Data Koperasi Default
        $stmtCekData = $pdo->prepare("SELECT 1 FROM pengaturan WHERE kunci = 'data_koperasi' LIMIT 1");
        $stmtCekData->execute();
        if (!$stmtCekData->fetchColumn()) {
            $defaultData = json_encode([
                'tahun_buku'     => date('Y'),
                'nama_koperasi'  => 'Koperasi Simpan Pinjam Gatra Teknika',
                'alamat'         => 'Jl. By Pass Sunyaragi No. 45, Cirebon, Jawa Barat 45132',
                'telepon'        => '(0231) 482910 / 0812-3456-7890',
                'email'          => 'kontak@gatrateknika.co.id',
                'ketua'          => 'Drs. H. Mulyadi, M.M.',
                'sekretaris'     => 'Ratna Dewi, S.E.',
                'bendahara'      => 'Arief Budiman, S.Ak.',
                'pengelola_sp'   => 'Bambang Irawan',
                'pengelola_toko' => 'Dewi Lestari'
            ], JSON_UNESCAPED_UNICODE);

            db_upsert_pengaturan($pdo, 'data_koperasi', $defaultData);
        }

        // 2. Data Pembagian SHU Default
        $stmtCekShu = $pdo->prepare("SELECT 1 FROM pengaturan WHERE kunci = 'pembagian_shu' LIMIT 1");
        $stmtCekShu->execute();
        if (!$stmtCekShu->fetchColumn()) {
            $defaultShu = json_encode([
                ['id' => 1, 'nama' => 'Jasa Modal (Simpanan) Anggota', 'persen' => 25.00, 'locked' => true],
                ['id' => 2, 'nama' => 'Jasa Usaha Anggota - Simpan Pinjam', 'persen' => 25.00, 'locked' => true],
                ['id' => 3, 'nama' => 'Dana Cadangan', 'persen' => 20.00, 'locked' => true],
                ['id' => 4, 'nama' => 'Dana Pemdaker', 'persen' => 5.00, 'locked' => false],
                ['id' => 5, 'nama' => 'Dana Pengurus', 'persen' => 10.00, 'locked' => false],
                ['id' => 6, 'nama' => 'Dana Kesejahteraan Pegawai', 'persen' => 5.00, 'locked' => false],
                ['id' => 7, 'nama' => 'Dana Pendidikan', 'persen' => 5.00, 'locked' => false],
                ['id' => 8, 'nama' => 'Dana Sosial', 'persen' => 5.00, 'locked' => false],
            ], JSON_UNESCAPED_UNICODE);

            db_upsert_pengaturan($pdo, 'pembagian_shu', $defaultShu);
        }

        // 3. Data Rekening & Saldo Awal Neraca Default
        $stmtCekNeraca = $pdo->prepare("SELECT 1 FROM pengaturan WHERE kunci = 'neraca_saldo' LIMIT 1");
        $stmtCekNeraca->execute();
        if (!$stmtCekNeraca->fetchColumn()) {
            $defaultNeraca = [
                'A1' => [
                    'nama_kategori' => 'A.1. Aset Lancar',
                    'items' => [
                        ['kode' => 'A.1.1', 'nama' => 'Kas Simpan Pinjam', 'saldo' => 0],
                        ['kode' => 'A.1.2', 'nama' => 'Kas Pusat', 'saldo' => 0],
                        ['kode' => 'A.1.3', 'nama' => 'Kas Bank', 'saldo' => 0],
                        ['kode' => 'A.1.4', 'nama' => 'Kas Toko', 'saldo' => 0],
                        ['kode' => 'A.1.5', 'nama' => 'Piutang Pinjaman Anggota', 'saldo' => 0],
                    ]
                ],
                'A2' => [
                    'nama_kategori' => 'A.2. Aset Tetap',
                    'items' => [
                        ['kode' => 'A.2.1', 'nama' => 'Inventaris', 'saldo' => 0],
                        ['kode' => 'A.2.2', 'nama' => 'Akumulasi Penyusutan Inventaris', 'saldo' => 0, 'is_kontra' => true],
                    ]
                ],
                'B1' => [
                    'nama_kategori' => 'B.1. Kewajiban Lancar',
                    'items' => [
                        ['kode' => 'B.1.1', 'nama' => 'Beban yang akan dibayar', 'saldo' => 0],
                        ['kode' => 'B.1.2', 'nama' => 'Manasuka', 'saldo' => 0],
                        ['kode' => 'B.1.3', 'nama' => 'Simpanan Pendidikan', 'saldo' => 0],
                        ['kode' => 'B.1.4', 'nama' => 'Jasa Simpanan Pendidikan', 'saldo' => 0],
                    ]
                ],
                'B2' => [
                    'nama_kategori' => 'B.2. Dana',
                    'items' => [
                        ['kode' => 'B.2.1', 'nama' => 'Pendidikan', 'saldo' => 0],
                        ['kode' => 'B.2.2', 'nama' => 'Pengurus', 'saldo' => 0],
                        ['kode' => 'B.2.3', 'nama' => 'Kesejahteraan Pegawai', 'saldo' => 0],
                        ['kode' => 'B.2.4', 'nama' => 'Sosial', 'saldo' => 0],
                        ['kode' => 'B.2.5', 'nama' => 'Pemdaker', 'saldo' => 0],
                    ]
                ],
                'B3' => [
                    'nama_kategori' => 'B.3. Ekuitas/Modal',
                    'items' => [
                        ['kode' => 'B.3.1', 'nama' => 'Simpanan Pokok', 'saldo' => 0],
                        ['kode' => 'B.3.2', 'nama' => 'Simpanan Wajib', 'saldo' => 0],
                        ['kode' => 'B.3.3', 'nama' => 'Cadangan Modal', 'saldo' => 0],
                        ['kode' => 'B.3.4', 'nama' => 'Dana Asuransi', 'saldo' => 0],
                        ['kode' => 'B.3.5', 'nama' => 'Seragam', 'saldo' => 0],
                    ]
                ],
                'B4' => [
                    'nama_kategori' => 'B.4. SHU',
                    'items' => [
                        ['kode' => 'B.4.1', 'nama' => 'SHU Tahun Sebelumnya', 'saldo' => 0],
                        ['kode' => 'B.4.2', 'nama' => 'SHU Tahun Berjalan', 'saldo' => 0],
                    ]
                ]
            ];
            db_upsert_pengaturan($pdo, 'neraca_saldo', json_encode($defaultNeraca, JSON_UNESCAPED_UNICODE));
        }

        // 4. Data Rekening Pendapatan & Pengeluaran (Laba/Rugi) Default
        $stmtCekLr = $pdo->prepare("SELECT 1 FROM pengaturan WHERE kunci = 'akun_labarugi' LIMIT 1");
        $stmtCekLr->execute();
        if (!$stmtCekLr->fetchColumn()) {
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
            db_upsert_pengaturan($pdo, 'akun_labarugi', json_encode($defaultLr, JSON_UNESCAPED_UNICODE));
        }
    } catch (Exception $e) {}
}

/**
 * Memastikan tabel simpanan pendidikan dan setoran tersedia
 */
function ensure_simpanan_pendidikan_tables($pdo) {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

    try {
        if ($driver === 'sqlite') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS simpanan_pendidikan (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    no_rekening VARCHAR(40) UNIQUE NOT NULL,
                    anggota_id INTEGER NOT NULL,
                    target_dana DECIMAL(15,2) NOT NULL,
                    tenor_bulan INTEGER NOT NULL,
                    setoran_bulanan DECIMAL(15,2) NOT NULL,
                    tanggal_mulai DATE NOT NULL,
                    tanggal_jatuh_tempo DATE,
                    status VARCHAR(20) DEFAULT 'aktif',
                    keterangan TEXT,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (anggota_id) REFERENCES anggota(id) ON DELETE CASCADE
                );

                CREATE TABLE IF NOT EXISTS simpanan_pendidikan_setoran (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    simpanan_pendidikan_id INTEGER NOT NULL,
                    setoran_ke INTEGER NOT NULL,
                    nominal DECIMAL(15,2) NOT NULL,
                    tanggal_bayar DATE NOT NULL,
                    keterangan VARCHAR(50) DEFAULT 'Langsung',
                    petugas VARCHAR(100),
                    catatan VARCHAR(255),
                    urutan_input BIGINT NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (simpanan_pendidikan_id) REFERENCES simpanan_pendidikan(id) ON DELETE CASCADE
                );
            ");
        } elseif ($driver === 'pgsql') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS simpanan_pendidikan (
                    id SERIAL PRIMARY KEY,
                    no_rekening VARCHAR(40) UNIQUE NOT NULL,
                    anggota_id INT NOT NULL REFERENCES anggota(id) ON DELETE CASCADE,
                    target_dana NUMERIC(15,2) NOT NULL,
                    tenor_bulan INT NOT NULL,
                    setoran_bulanan NUMERIC(15,2) NOT NULL,
                    tanggal_mulai DATE NOT NULL,
                    tanggal_jatuh_tempo DATE NULL,
                    status VARCHAR(20) DEFAULT 'aktif' CHECK (status IN ('aktif', 'lunas', 'selesai', 'batal')),
                    keterangan TEXT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                );

                CREATE TABLE IF NOT EXISTS simpanan_pendidikan_setoran (
                    id SERIAL PRIMARY KEY,
                    simpanan_pendidikan_id INT NOT NULL REFERENCES simpanan_pendidikan(id) ON DELETE CASCADE,
                    setoran_ke INT NOT NULL,
                    nominal NUMERIC(15,2) NOT NULL,
                    tanggal_bayar DATE NOT NULL,
                    keterangan VARCHAR(50) DEFAULT 'Langsung',
                    petugas VARCHAR(100) NULL,
                    catatan VARCHAR(255) NULL,
                    urutan_input BIGINT NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                );
            ");
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `simpanan_pendidikan` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `no_rekening` VARCHAR(40) UNIQUE NOT NULL,
                    `anggota_id` INT NOT NULL,
                    `target_dana` DECIMAL(15,2) NOT NULL,
                    `tenor_bulan` INT NOT NULL,
                    `setoran_bulanan` DECIMAL(15,2) NOT NULL,
                    `tanggal_mulai` DATE NOT NULL,
                    `tanggal_jatuh_tempo` DATE NULL,
                    `status` ENUM('aktif', 'lunas', 'selesai', 'batal') DEFAULT 'aktif',
                    `keterangan` TEXT NULL,
                    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (`anggota_id`) REFERENCES `anggota`(`id`) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

                CREATE TABLE IF NOT EXISTS `simpanan_pendidikan_setoran` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `simpanan_pendidikan_id` INT NOT NULL,
                    `setoran_ke` INT NOT NULL,
                    `nominal` DECIMAL(15,2) NOT NULL,
                    `tanggal_bayar` DATE NOT NULL,
                    `keterangan` VARCHAR(50) DEFAULT 'Langsung',
                    `petugas` VARCHAR(100) NULL,
                    `catatan` VARCHAR(255) NULL,
                    `urutan_input` BIGINT NULL,
                    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    FOREIGN KEY (`simpanan_pendidikan_id`) REFERENCES `simpanan_pendidikan`(`id`) ON DELETE CASCADE
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
            ");
        }
        if ($driver === 'mysql') {
            try {
                $pdo->exec("ALTER TABLE `simpanan_pendidikan` MODIFY COLUMN `status` ENUM('aktif', 'lunas', 'selesai', 'batal') DEFAULT 'aktif'");
            } catch (Exception $e) {}
        }
    } catch (Exception $e) {}
}

/**
 * Memastikan seluruh index performa pada tabel transaksi tersedia
 */
function ensure_performance_indexes($pdo) {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $indexes = [
        ['idx_simpanan_ag_jenis_tgl', 'simpanan', 'anggota_id, jenis_simpanan, tanggal'],
        ['idx_simpanan_tgl', 'simpanan', 'tanggal'],
        ['idx_pinjaman_ag_status_tgl', 'pinjaman', 'anggota_id, status, tanggal_pencairan'],
        ['idx_angsuran_pinj_tgl', 'angsuran', 'pinjaman_id, tanggal_bayar'],
        ['idx_angsuran_tgl', 'angsuran', 'tanggal_bayar'],
        ['idx_sp_anggota_status', 'simpanan_pendidikan', 'anggota_id, status'],
        ['idx_sps_sp_tgl', 'simpanan_pendidikan_setoran', 'simpanan_pendidikan_id, tanggal_bayar'],
        ['idx_sps_tgl', 'simpanan_pendidikan_setoran', 'tanggal_bayar'],
        ['idx_sps_created', 'simpanan_pendidikan_setoran', 'created_at'],
        ['idx_simpanan_created', 'simpanan', 'created_at'],
        ['idx_simpanan_tipe', 'simpanan', 'tipe_transaksi'],
        ['idx_angsuran_created', 'angsuran', 'created_at'],
        ['idx_pinjaman_created', 'pinjaman', 'created_at'],
        ['idx_buku_kas_tipe_tgl', 'buku_kas', 'tipe_kas, tanggal'],
        ['idx_buku_kas_bukti', 'buku_kas', 'no_bukti']
    ];

    // Hapus index duplikat lama pada buku_kas jika ada (identik dengan idx_buku_kas_tipe_tgl)
    if ($driver === 'sqlite') {
        try { $pdo->exec("DROP INDEX IF EXISTS idx_buku_kas_tipe"); } catch (Exception $e) {}
    }

    foreach ($indexes as [$name, $table, $cols]) {
        try {
            if ($driver === 'sqlite' || $driver === 'pgsql') {
                $pdo->exec("CREATE INDEX IF NOT EXISTS {$name} ON {$table} ({$cols})");
            } else {
                $pdo->exec("CREATE INDEX `{$name}` ON `{$table}` ({$cols})");
            }
        } catch (Exception $e) {
            // Index sudah ada
        }
    }
}

/**
 * Memastikan tabel buku kas (Kas Umum, Kas Bank, Kas Toko) tersedia
 */
function ensure_buku_kas_table($pdo) {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);

    try {
        if ($driver === 'sqlite') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS buku_kas (
                    id INTEGER PRIMARY KEY AUTOINCREMENT,
                    tipe_kas VARCHAR(30) NOT NULL, -- 'kas_umum', 'kas_bank', 'kas_toko'
                    tanggal DATE NOT NULL,
                    no_bukti VARCHAR(50) NOT NULL,
                    keterangan TEXT NOT NULL,
                    kategori VARCHAR(150) NOT NULL,
                    jenis_transaksi VARCHAR(20) NOT NULL, -- 'masuk', 'keluar'
                    kas_masuk DECIMAL(15,2) DEFAULT 0,
                    kas_keluar DECIMAL(15,2) DEFAULT 0,
                    petugas VARCHAR(100) NULL,
                    created_at DATETIME DEFAULT CURRENT_TIMESTAMP
                );
                CREATE INDEX IF NOT EXISTS idx_buku_kas_tipe_tgl ON buku_kas(tipe_kas, tanggal);
            ");
        } elseif ($driver === 'pgsql') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS buku_kas (
                    id SERIAL PRIMARY KEY,
                    tipe_kas VARCHAR(30) NOT NULL,
                    tanggal DATE NOT NULL,
                    no_bukti VARCHAR(50) NOT NULL,
                    keterangan TEXT NOT NULL,
                    kategori VARCHAR(150) NOT NULL,
                    jenis_transaksi VARCHAR(20) NOT NULL,
                    kas_masuk NUMERIC(15,2) DEFAULT 0,
                    kas_keluar NUMERIC(15,2) DEFAULT 0,
                    petugas VARCHAR(100) NULL,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
                );
                CREATE INDEX IF NOT EXISTS idx_buku_kas_tipe_tgl ON buku_kas(tipe_kas, tanggal);
                CREATE INDEX IF NOT EXISTS idx_buku_kas_bukti ON buku_kas(no_bukti);
            ");
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `buku_kas` (
                    `id` INT AUTO_INCREMENT PRIMARY KEY,
                    `tipe_kas` VARCHAR(30) NOT NULL,
                    `tanggal` DATE NOT NULL,
                    `no_bukti` VARCHAR(50) NOT NULL,
                    `keterangan` TEXT NOT NULL,
                    `kategori` VARCHAR(150) NOT NULL,
                    `jenis_transaksi` VARCHAR(20) NOT NULL,
                    `kas_masuk` DECIMAL(15,2) DEFAULT 0,
                    `kas_keluar` DECIMAL(15,2) DEFAULT 0,
                    `petugas` VARCHAR(100) NULL,
                    `created_at` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    INDEX `idx_buku_kas_tipe` (`tipe_kas`, `tanggal`),
                    INDEX `idx_buku_kas_bukti` (`no_bukti`)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
            ");
        }
    } catch (Exception $e) {}
}

/**
 * Memastikan tabel tutup_buku_tahunan tersedia untuk arsip tutup buku & kunci periode
 */
function ensure_tutup_buku_table($pdo) {
    $driver = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    try {
        if ($driver === 'sqlite') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS tutup_buku_tahunan (
                    tahun INTEGER PRIMARY KEY,
                    shu_dipindahkan DECIMAL(15,2) NOT NULL DEFAULT 0,
                    penyusutan_dipindahkan DECIMAL(15,2) NOT NULL DEFAULT 0,
                    total_aktiva DECIMAL(15,2) NOT NULL DEFAULT 0,
                    total_pasiva DECIMAL(15,2) NOT NULL DEFAULT 0,
                    is_locked INTEGER NOT NULL DEFAULT 1,
                    tanggal_tutup DATETIME DEFAULT CURRENT_TIMESTAMP,
                    petugas VARCHAR(100) NULL,
                    catatan TEXT NULL
                );
            ");
        } elseif ($driver === 'pgsql') {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS tutup_buku_tahunan (
                    tahun INT PRIMARY KEY,
                    shu_dipindahkan NUMERIC(15,2) NOT NULL DEFAULT 0,
                    penyusutan_dipindahkan NUMERIC(15,2) NOT NULL DEFAULT 0,
                    total_aktiva NUMERIC(15,2) NOT NULL DEFAULT 0,
                    total_pasiva NUMERIC(15,2) NOT NULL DEFAULT 0,
                    is_locked SMALLINT NOT NULL DEFAULT 1,
                    tanggal_tutup TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                    petugas VARCHAR(100) NULL,
                    catatan TEXT NULL
                );
            ");
        } else {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS `tutup_buku_tahunan` (
                    `tahun` INT PRIMARY KEY,
                    `shu_dipindahkan` DECIMAL(15,2) NOT NULL DEFAULT 0,
                    `penyusutan_dipindahkan` DECIMAL(15,2) NOT NULL DEFAULT 0,
                    `total_aktiva` DECIMAL(15,2) NOT NULL DEFAULT 0,
                    `total_pasiva` DECIMAL(15,2) NOT NULL DEFAULT 0,
                    `is_locked` TINYINT(1) NOT NULL DEFAULT 1,
                    `tanggal_tutup` DATETIME DEFAULT CURRENT_TIMESTAMP,
                    `petugas` VARCHAR(100) NULL,
                    `catatan` TEXT NULL
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
            ");
        }
        // Migrasi kolom penyusutan_dipindahkan & arsip snapshot tahun buku untuk database lama
        try {
            if ($driver === 'pgsql') {
                $pdo->exec("ALTER TABLE tutup_buku_tahunan ADD COLUMN IF NOT EXISTS penyusutan_dipindahkan NUMERIC(15,2) NOT NULL DEFAULT 0");
            } else {
                $pdo->exec("ALTER TABLE tutup_buku_tahunan ADD COLUMN penyusutan_dipindahkan DECIMAL(15,2) NOT NULL DEFAULT 0");
            }
        } catch (Exception $e2) {}
        foreach (['snapshot_anggota', 'snapshot_shu', 'snapshot_neraca', 'snapshot_labarugi'] as $snapCol) {
            try {
                if ($driver === 'pgsql') {
                    $pdo->exec("ALTER TABLE tutup_buku_tahunan ADD COLUMN IF NOT EXISTS {$snapCol} TEXT NULL");
                } elseif ($driver === 'mysql') {
                    $pdo->exec("ALTER TABLE `tutup_buku_tahunan` ADD COLUMN `{$snapCol}` LONGTEXT NULL");
                } else {
                    $pdo->exec("ALTER TABLE tutup_buku_tahunan ADD COLUMN {$snapCol} TEXT NULL");
                }
            } catch (Exception $e3) {}
        }
    } catch (Exception $e) {}
}

/**
 * Memastikan kolom urutan_input tersedia pada simpanan, simpanan_pendidikan_setoran, dan angsuran
 * serta melakukan backfill urutan kronologis bagi data lama yang masih NULL.
 */
function ensure_urutan_input_columns($pdo) {
    try {
        $pdo->query("SELECT urutan_input FROM simpanan LIMIT 1");
        $pdo->query("SELECT urutan_input FROM simpanan_pendidikan_setoran LIMIT 1");
        $pdo->query("SELECT urutan_input FROM angsuran LIMIT 1");
    } catch (Exception $e) {
        try { $pdo->exec("ALTER TABLE simpanan ADD COLUMN urutan_input BIGINT NULL"); } catch (Exception $e2) {}
        try { $pdo->exec("ALTER TABLE simpanan_pendidikan_setoran ADD COLUMN urutan_input BIGINT NULL"); } catch (Exception $e2) {}
        try { $pdo->exec("ALTER TABLE angsuran ADD COLUMN urutan_input BIGINT NULL"); } catch (Exception $e2) {}
    }

    try {
        $hasNull = false;
        if ($pdo->query("SELECT 1 FROM simpanan WHERE urutan_input IS NULL LIMIT 1")->fetchColumn()) {
            $hasNull = true;
        } elseif ($pdo->query("SELECT 1 FROM simpanan_pendidikan_setoran WHERE urutan_input IS NULL LIMIT 1")->fetchColumn()) {
            $hasNull = true;
        } elseif ($pdo->query("SELECT 1 FROM angsuran WHERE urutan_input IS NULL LIMIT 1")->fetchColumn()) {
            $hasNull = true;
        }

        if (!$hasNull) {
            return;
        }

        $m1 = (int)$pdo->query("SELECT COALESCE(MAX(urutan_input), 0) FROM simpanan")->fetchColumn();
        $m2 = (int)$pdo->query("SELECT COALESCE(MAX(urutan_input), 0) FROM simpanan_pendidikan_setoran")->fetchColumn();
        $m3 = (int)$pdo->query("SELECT COALESCE(MAX(urutan_input), 0) FROM angsuran")->fetchColumn();
        $seq = max($m1, $m2, $m3);

        $pending = [];
        $personFirstOrder = [];
        $personCounter = 0;

        $rows1 = $pdo->query("SELECT id, anggota_id, tanggal, COALESCE(keterangan, '') AS ket, COALESCE(created_at, '') AS created_at FROM simpanan WHERE urutan_input IS NULL ORDER BY id ASC")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows1 as $r) {
            $batchKey = $r['created_at'] . '|' . $r['tanggal'] . '|' . $r['ket'] . '|' . $r['anggota_id'];
            if (!isset($personFirstOrder[$batchKey])) {
                $personFirstOrder[$batchKey] = ++$personCounter;
            }
            $pending[] = [
                'table'      => 'simpanan',
                'id'         => (int)$r['id'],
                'created_at' => $r['created_at'] !== '' ? $r['created_at'] : ($r['tanggal'] . ' 00:00:00'),
                'tanggal'    => $r['tanggal'],
                'person_seq' => $personFirstOrder[$batchKey],
                'tbl_order'  => 1
            ];
        }

        $rows2 = $pdo->query("SELECT sps.id, COALESCE(sp.anggota_id, 0) AS anggota_id, sps.tanggal_bayar AS tanggal, COALESCE(sps.keterangan, '') AS ket, COALESCE(sps.created_at, '') AS created_at FROM simpanan_pendidikan_setoran sps LEFT JOIN simpanan_pendidikan sp ON sps.simpanan_pendidikan_id = sp.id WHERE sps.urutan_input IS NULL ORDER BY sps.id ASC")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows2 as $r) {
            $batchKey = $r['created_at'] . '|' . $r['tanggal'] . '|' . $r['ket'] . '|' . $r['anggota_id'];
            if (!isset($personFirstOrder[$batchKey])) {
                $personFirstOrder[$batchKey] = ++$personCounter;
            }
            $pending[] = [
                'table'      => 'simpanan_pendidikan_setoran',
                'id'         => (int)$r['id'],
                'created_at' => $r['created_at'] !== '' ? $r['created_at'] : ($r['tanggal'] . ' 00:00:00'),
                'tanggal'    => $r['tanggal'],
                'person_seq' => $personFirstOrder[$batchKey],
                'tbl_order'  => 2
            ];
        }

        $rows3 = $pdo->query("SELECT ag.id, COALESCE(p.anggota_id, 0) AS anggota_id, ag.tanggal_bayar AS tanggal, COALESCE(ag.keterangan, '') AS ket, COALESCE(ag.created_at, '') AS created_at FROM angsuran ag LEFT JOIN pinjaman p ON ag.pinjaman_id = p.id WHERE ag.urutan_input IS NULL ORDER BY ag.id ASC")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows3 as $r) {
            $batchKey = $r['created_at'] . '|' . $r['tanggal'] . '|' . $r['ket'] . '|' . $r['anggota_id'];
            if (!isset($personFirstOrder[$batchKey])) {
                $personFirstOrder[$batchKey] = ++$personCounter;
            }
            $pending[] = [
                'table'      => 'angsuran',
                'id'         => (int)$r['id'],
                'created_at' => $r['created_at'] !== '' ? $r['created_at'] : ($r['tanggal'] . ' 00:00:00'),
                'tanggal'    => $r['tanggal'],
                'person_seq' => $personFirstOrder[$batchKey],
                'tbl_order'  => 3
            ];
        }

        usort($pending, function($a, $b) {
            $cmpCreated = strcmp($a['created_at'], $b['created_at']);
            if ($cmpCreated !== 0) return $cmpCreated;
            $cmpTgl = strcmp($a['tanggal'], $b['tanggal']);
            if ($cmpTgl !== 0) return $cmpTgl;
            if ($a['person_seq'] !== $b['person_seq']) return $a['person_seq'] <=> $b['person_seq'];
            if ($a['tbl_order'] !== $b['tbl_order']) return $a['tbl_order'] <=> $b['tbl_order'];
            return $a['id'] <=> $b['id'];
        });

        $ownTx = !$pdo->inTransaction();
        if ($ownTx) {
            $pdo->beginTransaction();
        }

        $upSimp = $pdo->prepare("UPDATE simpanan SET urutan_input = ? WHERE id = ?");
        $upPend = $pdo->prepare("UPDATE simpanan_pendidikan_setoran SET urutan_input = ? WHERE id = ?");
        $upAngs = $pdo->prepare("UPDATE angsuran SET urutan_input = ? WHERE id = ?");

        foreach ($pending as $item) {
            $seq++;
            if ($item['table'] === 'simpanan') {
                $upSimp->execute([$seq, $item['id']]);
            } elseif ($item['table'] === 'simpanan_pendidikan_setoran') {
                $upPend->execute([$seq, $item['id']]);
            } else {
                $upAngs->execute([$seq, $item['id']]);
            }
        }

        if ($ownTx) {
            $pdo->commit();
        }
    } catch (Exception $e) {
        if ($pdo->inTransaction()) {
            try { $pdo->rollBack(); } catch (Exception $e2) {}
        }
    }
}
