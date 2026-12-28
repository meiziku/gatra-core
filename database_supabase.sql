-- ============================================================
-- Skema PostgreSQL (Supabase) + Keamanan RLS untuk KSP Gatra Teknika (gatra-core)
-- Jalankan langsung di Supabase Dashboard -> SQL Editor -> New query
-- ============================================================

-- 1. Tabel Users
CREATE TABLE IF NOT EXISTS users (
  id SERIAL PRIMARY KEY,
  username VARCHAR(50) UNIQUE NOT NULL,
  password VARCHAR(255) NOT NULL,
  role VARCHAR(30) NOT NULL DEFAULT 'anggota',
  nama_lengkap VARCHAR(100) NOT NULL,
  created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP
);

-- 2. Tabel Anggota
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
  status VARCHAR(20) DEFAULT 'aktif' CHECK (status IN ('aktif', 'nonaktif'))
);

-- 3. Tabel Simpanan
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

-- 4. Tabel Pinjaman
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

-- 5. Tabel Angsuran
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

-- 6. Tabel Simpanan Pendidikan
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

-- 7. Tabel Setoran Simpanan Pendidikan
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

-- 8. Tabel Pengaturan Sistem
CREATE TABLE IF NOT EXISTS pengaturan (
  kunci VARCHAR(100) PRIMARY KEY,
  nilai TEXT
);

-- 9. Tabel Buku Kas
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

-- 10. Tabel Tutup Buku Tahunan
CREATE TABLE IF NOT EXISTS tutup_buku_tahunan (
  tahun INT PRIMARY KEY,
  shu_dipindahkan NUMERIC(15,2) NOT NULL DEFAULT 0,
  total_aktiva NUMERIC(15,2) NOT NULL DEFAULT 0,
  total_pasiva NUMERIC(15,2) NOT NULL DEFAULT 0,
  is_locked SMALLINT NOT NULL DEFAULT 1,
  tanggal_tutup TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
  petugas VARCHAR(100) NULL,
  catatan TEXT NULL
);

-- Index Performa
CREATE INDEX IF NOT EXISTS idx_simpanan_ag_jenis_tgl ON simpanan (anggota_id, jenis_simpanan, tanggal);
CREATE INDEX IF NOT EXISTS idx_simpanan_tgl ON simpanan (tanggal);
CREATE INDEX IF NOT EXISTS idx_simpanan_created ON simpanan (created_at);
CREATE INDEX IF NOT EXISTS idx_simpanan_tipe ON simpanan (tipe_transaksi);
CREATE INDEX IF NOT EXISTS idx_pinjaman_ag_status_tgl ON pinjaman (anggota_id, status, tanggal_pencairan);
CREATE INDEX IF NOT EXISTS idx_pinjaman_created ON pinjaman (created_at);
CREATE INDEX IF NOT EXISTS idx_angsuran_pinj_tgl ON angsuran (pinjaman_id, tanggal_bayar);
CREATE INDEX IF NOT EXISTS idx_angsuran_tgl ON angsuran (tanggal_bayar);
CREATE INDEX IF NOT EXISTS idx_angsuran_created ON angsuran (created_at);
CREATE INDEX IF NOT EXISTS idx_sp_anggota_status ON simpanan_pendidikan (anggota_id, status);
CREATE INDEX IF NOT EXISTS idx_sps_sp_tgl ON simpanan_pendidikan_setoran (simpanan_pendidikan_id, tanggal_bayar);
CREATE INDEX IF NOT EXISTS idx_sps_tgl ON simpanan_pendidikan_setoran (tanggal_bayar);
CREATE INDEX IF NOT EXISTS idx_sps_created ON simpanan_pendidikan_setoran (created_at);
CREATE INDEX IF NOT EXISTS idx_buku_kas_tipe_tgl ON buku_kas (tipe_kas, tanggal);
CREATE INDEX IF NOT EXISTS idx_buku_kas_bukti ON buku_kas (no_bukti);

-- Data Awal: Akun Super Admin (Password default: admin123 — WAJIB diganti setelah login pertama!)
INSERT INTO users (username, password, role, nama_lengkap)
VALUES ('admin', '$2y$10$p0b3h3tGZ9YqX93.lZtP8e5mYm.C4G9P/Z0c1C7NqLzXF4fCiq40W', 'super_admin', 'Administrator Utama')
ON CONFLICT (username) DO NOTHING;

-- Tandai versi skema agar auto-installer sinkron
INSERT INTO pengaturan (kunci, nilai) VALUES ('db_schema_version', '6')
ON CONFLICT (kunci) DO UPDATE SET nilai = EXCLUDED.nilai;

-- ============================================================
-- Keamanan: Aktifkan Row Level Security (RLS) pada semua tabel
-- Menutup akses REST API publik (anon), sementara koneksi PHP (role postgres) tetap berjalan normal
-- ============================================================
ALTER TABLE users ENABLE ROW LEVEL SECURITY;
ALTER TABLE anggota ENABLE ROW LEVEL SECURITY;
ALTER TABLE simpanan ENABLE ROW LEVEL SECURITY;
ALTER TABLE pinjaman ENABLE ROW LEVEL SECURITY;
ALTER TABLE angsuran ENABLE ROW LEVEL SECURITY;
ALTER TABLE simpanan_pendidikan ENABLE ROW LEVEL SECURITY;
ALTER TABLE simpanan_pendidikan_setoran ENABLE ROW LEVEL SECURITY;
ALTER TABLE pengaturan ENABLE ROW LEVEL SECURITY;
ALTER TABLE buku_kas ENABLE ROW LEVEL SECURITY;
ALTER TABLE tutup_buku_tahunan ENABLE ROW LEVEL SECURITY;
