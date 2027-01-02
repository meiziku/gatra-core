<?php
/**
 * Manajemen Data Anggota - Admin Koperasi Gatra Teknika
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/helper.php';
require_admin();

$canEditAnggota = can_edit('anggota');
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    require_can_edit('anggota', 'anggota.php');
}

$currentUser = current_user();

// 1. Handle Tambah Anggota Baru
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'tambah_anggota') {
    $nama = trim($_POST['nama'] ?? '');
    $nik = trim($_POST['nik'] ?? '');
    $no_telp = trim($_POST['no_telp'] ?? '');
    $alamat = trim($_POST['alamat'] ?? '');
    $pekerjaan = normalize_pekerjaan($_POST['pekerjaan'] ?? '');
    $tanggal_bergabung = !empty($_POST['tanggal_bergabung']) ? $_POST['tanggal_bergabung'] : date('Y-m-d');
    $tanggal_lahir = !empty($_POST['tanggal_lahir']) ? trim($_POST['tanggal_lahir']) : null;
    
    // Akun Login Default
    $username = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', explode(' ', $nama)[0])) . rand(10, 99);
    $password_raw = 'anggota123';
    $password_hash = password_hash($password_raw, PASSWORD_DEFAULT);

    if (!empty($nama)) {
        // Generate No. Anggota baru: GT{NNN} melanjutkan nomor GT terbesar (tidak mengisi nomor kosong yang keluar)
        $maxGt = 0;
        foreach ($db->query("SELECT no_anggota FROM anggota WHERE no_anggota LIKE 'GT%'")->fetchAll(PDO::FETCH_COLUMN) as $na) {
            if (preg_match('/^GT(\d+)$/i', trim((string)$na), $mGt)) {
                $numGt = (int)$mGt[1];
                if ($numGt > $maxGt) $maxGt = $numGt;
            }
        }
        $nextGt = $maxGt + 1;
        $no_anggota = 'GT' . str_pad($nextGt, 3, '0', STR_PAD_LEFT);

        // 1. Buat User Login
        $stmtUser = $db->prepare("INSERT INTO users (username, password, role, nama_lengkap) VALUES (?, ?, 'anggota', ?)");
        $stmtUser->execute([$username, $password_hash, $nama]);
        $userId = ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql')
            ? $db->lastInsertId('users_id_seq')
            : $db->lastInsertId();

        // 2. Buat Record Anggota
        $stmtAnggota = $db->prepare("INSERT INTO anggota (user_id, no_anggota, nama, nik, alamat, no_telp, pekerjaan, tanggal_bergabung, tanggal_lahir, status) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, 'aktif')");
        $stmtAnggota->execute([$userId, $no_anggota, $nama, $nik, $alamat, $no_telp, $pekerjaan, $tanggal_bergabung, $tanggal_lahir]);

        set_flash('success', "Anggota baru <strong>$nama ($no_anggota)</strong> berhasil didaftarkan! Pekerjaan: <strong>$pekerjaan</strong>, Username: <strong>$username</strong>, Password Default: <strong>$password_raw</strong>");
        redirect('anggota.php');
    } else {
        set_flash('error', 'Nama anggota wajib diisi.');
        redirect('anggota.php');
    }
}

// 2. Handle Edit Anggota
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'edit_anggota') {
    $anggotaId = (int)($_POST['anggota_id'] ?? 0);
    $nama = trim($_POST['nama'] ?? '');
    $nik = trim($_POST['nik'] ?? '');
    $no_telp = trim($_POST['no_telp'] ?? '');
    $alamat = trim($_POST['alamat'] ?? '');
    $pekerjaan = normalize_pekerjaan($_POST['pekerjaan'] ?? '');
    $tanggal_bergabung = !empty($_POST['tanggal_bergabung']) ? $_POST['tanggal_bergabung'] : date('Y-m-d');
    $tanggal_lahir = !empty($_POST['tanggal_lahir']) ? trim($_POST['tanggal_lahir']) : null;
    $status = ($_POST['status'] ?? 'aktif') === 'nonaktif' ? 'nonaktif' : 'aktif';
    $tanggal_keluar = ($status === 'nonaktif') ? (!empty($_POST['tanggal_keluar']) ? $_POST['tanggal_keluar'] : date('Y-m-d')) : null;

    if ($anggotaId > 0 && !empty($nama)) {
        $stmt = $db->prepare("UPDATE anggota SET nama = ?, nik = ?, no_telp = ?, alamat = ?, pekerjaan = ?, tanggal_bergabung = ?, tanggal_lahir = ?, status = ?, tanggal_keluar = ? WHERE id = ?");
        $stmt->execute([$nama, $nik, $no_telp, $alamat, $pekerjaan, $tanggal_bergabung, $tanggal_lahir, $status, $tanggal_keluar, $anggotaId]);

        // Sinkronkan nama di tabel users
        $stmtUser = $db->prepare("SELECT user_id FROM anggota WHERE id = ?");
        $stmtUser->execute([$anggotaId]);
        $uId = $stmtUser->fetchColumn();
        if ($uId) {
            $db->prepare("UPDATE users SET nama_lengkap = ? WHERE id = ?")->execute([$nama, $uId]);
        }

        set_flash('success', "Data anggota <strong>$nama</strong> berhasil diperbarui.");
    } else {
        set_flash('error', 'Data tidak valid atau nama anggota kosong.');
    }
    redirect('anggota.php');
}

// 3. Handle Reset Password ke Default (anggota123)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'reset_password') {
    $anggotaId = (int)($_POST['anggota_id'] ?? 0);
    
    $stmt = $db->prepare("SELECT a.id, a.nama, a.user_id, u.username FROM anggota a LEFT JOIN users u ON a.user_id = u.id WHERE a.id = ?");
    $stmt->execute([$anggotaId]);
    $ag = $stmt->fetch();

    if ($ag) {
        $defaultPass = 'anggota123';
        $hashed = password_hash($defaultPass, PASSWORD_DEFAULT);

        if (!empty($ag['user_id'])) {
            $db->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([$hashed, $ag['user_id']]);
        } else {
            // Jika belum punya akun user, buatkan akun baru
            $username = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', explode(' ', $ag['nama'])[0])) . rand(10, 99);
            $stmtNewUser = $db->prepare("INSERT INTO users (username, password, role, nama_lengkap) VALUES (?, ?, 'anggota', ?)");
            $stmtNewUser->execute([$username, $hashed, $ag['nama']]);
            $newUid = ($db->getAttribute(PDO::ATTR_DRIVER_NAME) === 'pgsql')
                ? $db->lastInsertId('users_id_seq')
                : $db->lastInsertId();
            $db->prepare("UPDATE anggota SET user_id = ? WHERE id = ?")->execute([$newUid, $anggotaId]);
            $ag['username'] = $username;
        }

        set_flash('success', "Kata sandi untuk <strong>" . htmlspecialchars($ag['nama']) . "</strong> (Username: <strong>" . htmlspecialchars($ag['username']) . "</strong>) berhasil direset ke default: <code>$defaultPass</code>");
    } else {
        set_flash('error', 'Anggota tidak ditemukan.');
    }
    redirect('anggota.php');
}

// 4. Handle Ubah Status Aktif / Tidak Aktif (Toggle)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'toggle_status') {
    $anggotaId = (int)($_POST['anggota_id'] ?? 0);
    $targetStatus = ($_POST['target_status'] ?? '') === 'nonaktif' ? 'nonaktif' : 'aktif';
    $tanggalKeluar = ($targetStatus === 'nonaktif') ? (!empty($_POST['tanggal_keluar']) ? $_POST['tanggal_keluar'] : date('Y-m-d')) : null;

    $stmt = $db->prepare("SELECT nama FROM anggota WHERE id = ?");
    $stmt->execute([$anggotaId]);
    $nama = $stmt->fetchColumn();

    if ($nama) {
        $db->prepare("UPDATE anggota SET status = ?, tanggal_keluar = ? WHERE id = ?")->execute([$targetStatus, $tanggalKeluar, $anggotaId]);
        $statusText = $targetStatus === 'aktif' ? '<span class="text-green">Aktif</span>' : '<span class="text-red">Tidak Aktif</span>';
        set_flash('success', "Status anggota <strong>" . htmlspecialchars($nama) . "</strong> berhasil diubah menjadi: $statusText");
    } else {
        set_flash('error', 'Anggota tidak ditemukan.');
    }
    redirect('anggota.php');
}

// 5. Handle Hapus Anggota (Cascade Clean & Safe)
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action']) && $_POST['action'] === 'hapus_anggota') {
    $anggotaId = (int)($_POST['anggota_id'] ?? 0);

    // Cek apakah ada pinjaman berjalan
    $stmtCek = $db->prepare("SELECT COUNT(*) FROM pinjaman WHERE anggota_id = ? AND status = 'berjalan'");
    $stmtCek->execute([$anggotaId]);
    $hasActiveLoan = $stmtCek->fetchColumn() > 0;

    if ($hasActiveLoan) {
        set_flash('error', 'Anggota tidak dapat dihapus karena masih memiliki pinjaman yang sedang berjalan. Lunaskan pinjaman terlebih dahulu.');
    } else {
        $stmtAg = $db->prepare("SELECT user_id, nama FROM anggota WHERE id = ?");
        $stmtAg->execute([$anggotaId]);
        $ag = $stmtAg->fetch();

        if ($ag) {
            // Cek apakah anggota ini memiliki riwayat di tahun buku yang sudah ditutup / masuk arsip snapshot
            $hasClosedArchive = false;
            $lockedUntil = get_locked_until_date();
            $tutupRecs = get_tutup_buku_records();
            foreach ($tutupRecs as $cy => $rec) {
                $sMap = get_anggota_snapshot_map($cy);
                if ($sMap !== null && isset($sMap[$anggotaId])) {
                    $hasClosedArchive = true;
                    break;
                }
            }
            if (!$hasClosedArchive && $lockedUntil) {
                $chk1 = $db->prepare("SELECT 1 FROM simpanan WHERE anggota_id = ? AND tanggal <= ? LIMIT 1");
                $chk1->execute([$anggotaId, $lockedUntil]);
                $chk2 = $db->prepare("SELECT 1 FROM pinjaman WHERE anggota_id = ? AND COALESCE(tanggal_pencairan, tanggal_pengajuan) <= ? LIMIT 1");
                $chk2->execute([$anggotaId, $lockedUntil]);
                $chk3 = $db->prepare("SELECT 1 FROM simpanan_pendidikan WHERE anggota_id = ? AND tanggal_mulai <= ? LIMIT 1");
                $chk3->execute([$anggotaId, $lockedUntil]);
                if ($chk1->fetchColumn() || $chk2->fetchColumn() || $chk3->fetchColumn()) {
                    $hasClosedArchive = true;
                }
            }

            if ($hasClosedArchive) {
                // Soft-delete: hapus dari daftar anggota aktif & hapus akun login,
                // TETAP simpan baris & transaksi historis tahun buku tertutup agar laporan tahun lama 100% utuh!
                $db->prepare("UPDATE anggota SET status = 'nonaktif', user_id = NULL, deleted_at = ? WHERE id = ?")
                   ->execute([date('Y-m-d H:i:s'), $anggotaId]);
                if (!empty($ag['user_id'])) {
                    $db->prepare("DELETE FROM users WHERE id = ?")->execute([$ag['user_id']]);
                }
                set_flash('success', "Anggota <strong>" . htmlspecialchars($ag['nama']) . "</strong> dihapus dari daftar aktif. Arsip nama & seluruh transaksi tahun buku sebelumnya yang sudah ditutup tetap tersimpan utuh.");
            } else {
                // Tidak ada arsip tahun buku tertutup: bersihkan permanen seperti biasa
                $stmtSp = $db->prepare("SELECT id FROM simpanan_pendidikan WHERE anggota_id = ?");
                $stmtSp->execute([$anggotaId]);
                $spIds = $stmtSp->fetchAll(PDO::FETCH_COLUMN);
                if (!empty($spIds)) {
                    $inQuery = implode(',', array_map('intval', $spIds));
                    $db->exec("DELETE FROM simpanan_pendidikan_setoran WHERE simpanan_pendidikan_id IN ($inQuery)");
                    $db->prepare("DELETE FROM simpanan_pendidikan WHERE anggota_id = ?")->execute([$anggotaId]);
                }

                $stmtP = $db->prepare("SELECT id FROM pinjaman WHERE anggota_id = ?");
                $stmtP->execute([$anggotaId]);
                $pIds = $stmtP->fetchAll(PDO::FETCH_COLUMN);
                if (!empty($pIds)) {
                    $inQueryP = implode(',', array_map('intval', $pIds));
                    $db->exec("DELETE FROM angsuran WHERE pinjaman_id IN ($inQueryP)");
                    $db->prepare("DELETE FROM pinjaman WHERE anggota_id = ?")->execute([$anggotaId]);
                }

                $db->prepare("DELETE FROM simpanan WHERE anggota_id = ?")->execute([$anggotaId]);
                $db->prepare("DELETE FROM anggota WHERE id = ?")->execute([$anggotaId]);
                if (!empty($ag['user_id'])) {
                    $db->prepare("DELETE FROM users WHERE id = ?")->execute([$ag['user_id']]);
                }

                set_flash('success', "Data anggota <strong>" . htmlspecialchars($ag['nama']) . "</strong> dan seluruh arsip riwayatnya berhasil dihapus dari sistem.");
            }
        } else {
            set_flash('error', 'Data anggota tidak ditemukan.');
        }
    }
    redirect('anggota.php');
}

// Ambil tahun buku aktif untuk default urutan (anggota baru di tahun buku & yang sudah keluar tapi masih punya utang tampil paling bawah)
$kopSetting = get_koperasi_info();
$tahunBukuAktif = (string)($kopSetting['tahun_buku'] ?? date('Y'));
$orderSqlAnggota = get_anggota_order_sql($tahunBukuAktif, 'a');

$listAnggota = $db->query("
    SELECT a.*, u.username
    FROM anggota a
    LEFT JOIN users u ON a.user_id = u.id
    WHERE a.deleted_at IS NULL
    ORDER BY $orderSqlAnggota
")->fetchAll();

$pageTitle = 'Data Anggota';
$pageSubtitle = 'Kelola data identitas anggota, status keanggotaan, dan akun akses';
$activePage = 'anggota';

require_once __DIR__ . '/header.php';
?>

<style>
#tableAnggota {
  width: 100%;
  font-size: 0.78rem;
}
#tableAnggota th,
#tableAnggota td {
  padding: 5px 8px !important;
  vertical-align: middle;
  line-height: 1.25;
}
#tableAnggota .btn-icon {
  width: 26px;
  height: 26px;
  min-width: 26px;
}
#tableAnggota .btn-icon svg {
  width: 13px;
  height: 13px;
}
#tableAnggota .badge {
  font-size: 0.7rem !important;
  padding: 2px 7px;
}
</style>

<div class="card">
  <div class="card-header" style="flex-wrap: wrap; gap: 10px; padding: 14px 18px;">
    <div>
      <h3 style="margin-bottom: 2px;">Direktori Anggota Koperasi</h3>
      <p style="font-size: 0.78rem; color: var(--text-muted); margin: 0;">Menampilkan <strong id="anggotaVisibleCount"><?= count($listAnggota) ?></strong><span id="anggotaTotalSuffix"></span> Anggota</p>
    </div>
    
    <div class="card-header-actions" style="flex-wrap: wrap; gap: 8px;">
      <!-- Live Search Filter -->
      <input type="text" id="anggotaQuickSearch" class="form-control" style="width: 220px; padding: 6px 12px; font-size: 0.82rem;" placeholder="Cari nama, NIK, No. Anggota...">
      
      <?php if ($canEditAnggota): ?>
      <!-- Tombol Tambah Anggota -->
      <button type="button" class="btn btn-primary btn-sm" style="padding: 7px 14px; font-size: 0.82rem;" onclick="openModal('modalTambahAnggota')">
        <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M18 9v3m0 0v3m0-3h3m-3 0h-3m-2-5a4 4 0 11-8 0 4 4 0 018 0zM3 20a6 6 0 0112 0v1H3v-1z"/></svg>
        Tambah Anggota Baru
      </button>
      <?php endif; ?>
    </div>
  </div>

  <!-- Container Freeze Header saat Scroll ke Bawah -->
  <div class="table-freeze-container" id="anggotaFreezeContainer">
    <table class="table table-cv" id="tableAnggota">
      <thead>
        <tr>
          <th class="th-excel-filter" data-excel-col="no_anggota" data-excel-label="No. Anggota" style="white-space: nowrap;">
            <div class="th-excel-wrap"><span>No. Anggota</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg class="excel-th-icon" width="11" height="11" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th class="th-excel-filter" data-excel-col="nama" data-excel-label="Nama">
            <div class="th-excel-wrap"><span>Nama</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg class="excel-th-icon" width="11" height="11" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th>NIK</th>
          <th style="white-space: nowrap;">Tgl Lahir</th>
          <th class="th-excel-filter" data-excel-col="pekerjaan" data-excel-label="Pekerjaan" style="white-space: nowrap;">
            <div class="th-excel-wrap"><span>Pekerjaan</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg class="excel-th-icon" width="11" height="11" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th>Kontak</th>
          <th>Alamat</th>
          <th class="th-excel-filter" data-excel-col="tgl_bergabung" data-excel-label="Tgl Bergabung" style="white-space: nowrap;">
            <div class="th-excel-wrap"><span>Tgl Bergabung</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg class="excel-th-icon" width="11" height="11" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <th>Username</th>
          <th class="th-excel-filter" data-excel-col="status" data-excel-label="Status" style="white-space: nowrap;">
            <div class="th-excel-wrap"><span>Status</span><button type="button" class="excel-th-btn" title="Sort & Filter"><svg class="excel-th-icon" width="11" height="11" viewBox="0 0 16 16" fill="currentColor"><path d="M3.2 5.5L8 10.8l4.8-5.3H3.2z"/></svg></button></div>
          </th>
          <?php if ($canEditAnggota): ?>
          <th style="text-align: center; white-space: nowrap;">Aksi</th>
          <?php endif; ?>
        </tr>
      </thead>
      <tbody>
        <?php if (empty($listAnggota)): ?>
          <tr><td colspan="<?= $canEditAnggota ? 11 : 10 ?>" style="text-align:center; padding:32px; color:var(--text-subtle);">Belum ada data anggota.</td></tr>
        <?php else: ?>
          <?php foreach ($listAnggota as $ag):
            $stLabel = ($ag['status'] === 'aktif') ? 'Aktif' : 'Tidak Aktif';
            $pkLabel = normalize_pekerjaan($ag['pekerjaan'] ?? '');
            $tglDmy = date('d/m/Y', strtotime($ag['tanggal_bergabung']));
          ?>
            <tr data-excel-row data-id="<?= (int)$ag['id'] ?>"
                data-no_anggota="<?= htmlspecialchars($ag['no_anggota']) ?>"
                data-nama="<?= htmlspecialchars($ag['nama']) ?>"
                data-pekerjaan="<?= htmlspecialchars($pkLabel) ?>"
                data-tgl_bergabung="<?= htmlspecialchars($tglDmy) ?>"
                data-tgl_bergabung-ymd="<?= htmlspecialchars($ag['tanggal_bergabung']) ?>"
                data-status="<?= htmlspecialchars($stLabel) ?>">
              <td class="nw"><span class="badge badge-info"><?= htmlspecialchars($ag['no_anggota']) ?></span></td>
              <td class="fw-7 c-sec nw"><?= htmlspecialchars($ag['nama']) ?></td>
              <td class="nw" style="font-family:monospace;font-size:.76rem"><?= htmlspecialchars($ag['nik'] ?: '-') ?></td>
              <td class="nw" style="font-size:.76rem"><?= !empty($ag['tanggal_lahir']) ? date('d/m/Y', strtotime($ag['tanggal_lahir'])) : '<span style="color:var(--text-subtle)">-</span>' ?></td>
              <td class="nw"><span class="badge <?= badge_pekerjaan_class($pkLabel) ?>"><?= htmlspecialchars($pkLabel) ?></span></td>
              <td class="nw"><?= htmlspecialchars($ag['no_telp'] ?: '-') ?></td>
              <td class="nw c-mut" style="font-size:.75rem;max-width:180px;overflow:hidden;text-overflow:ellipsis" title="<?= htmlspecialchars($ag['alamat'] ?: '-') ?>"><?= htmlspecialchars($ag['alamat'] ?: '-') ?></td>
              <td class="nw"><?= $tglDmy ?></td>
              <td class="nw"><span style="font-family:monospace;font-size:.76rem;background:#f1f5f9;padding:1px 5px;border-radius:4px"><?= htmlspecialchars($ag['username'] ?: '-') ?></span></td>
              <td class="nw">
                <?php if ($ag['status'] === 'aktif'): ?>
                  <span class="badge badge-success"><svg class="ico-dot"><use href="#i-dot"/></svg> Aktif</span>
                <?php else: ?>
                  <span class="badge badge-danger" title="Keluar: <?= !empty($ag['tanggal_keluar']) ? tgl_indo($ag['tanggal_keluar']) : '-' ?>"><svg class="ico-dot"><use href="#i-dot"/></svg> Tidak Aktif</span>
                  <?php if (!empty($ag['tanggal_keluar'])): ?><span style="color:#dc2626;font-size:.68rem;font-weight:700;margin-left:3px"><?= date('d/m/y', strtotime($ag['tanggal_keluar'])) ?></span><?php endif; ?>
                <?php endif; ?>
              </td>
              <?php if ($canEditAnggota): ?>
              <td class="nw tc">
                <div class="act-grp">
                  <button type="button" class="btn btn-secondary btn-icon" data-act="edit" title="Edit Profil Anggota"><svg class="ico"><use href="#i-pencil"/></svg></button>
                  <button type="button" class="btn btn-secondary btn-icon" data-act="reset" title="Reset Kata Sandi ke Default (anggota123)"><svg class="ico"><use href="#i-key"/></svg></button>
                  <?php if ($ag['status'] === 'aktif'): ?>
                    <button type="button" class="btn btn-warning btn-icon" data-act="nonaktif" title="Ubah Status Menjadi Tidak Aktif"><svg class="ico"><use href="#i-ban"/></svg></button>
                  <?php else: ?>
                    <button type="button" class="btn btn-outline-primary btn-icon" data-act="aktif" title="Aktifkan Kembali Keanggotaan"><svg class="ico"><use href="#i-check"/></svg></button>
                  <?php endif; ?>
                  <button type="button" class="btn btn-danger btn-icon" data-act="hapus" title="Hapus Data Anggota"><svg class="ico"><use href="#i-del"/></svg></button>
                </div>
              </td>
              <?php endif; ?>
            </tr>
          <?php endforeach; ?>
          <tr id="anggotaFilterEmptyRow" style="display: none;">
            <td colspan="<?= $canEditAnggota ? 11 : 10 ?>" style="text-align:center; padding:28px; color:var(--text-subtle);">Tidak ada anggota yang cocok dengan filter / pencarian.</td>
          </tr>
        <?php endif; ?>
      </tbody>
    </table>
  </div>
</div>

<!-- Modal Tambah Anggota Baru -->
<div class="modal-overlay" id="modalTambahAnggota">
  <div class="modal-card" style="max-width: 580px;">
    <div class="modal-header">
      <h3>Pendaftaran Anggota Koperasi Baru</h3>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalTambahAnggota')">&times;</button>
    </div>
    <form method="POST" action="anggota.php">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="tambah_anggota">
      <div class="modal-body">
        
        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Nama Lengkap *</label>
            <input type="text" name="nama" class="form-control" placeholder="Contoh: Ahmad Fauzi" required>
          </div>
          <div class="form-col form-group">
            <label class="form-label">NIK (Nomor Induk Kependudukan)</label>
            <input type="text" name="nik" class="form-control" placeholder="16 digit NIK">
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">No. Telepon / WhatsApp</label>
            <input type="text" name="no_telp" class="form-control" placeholder="Contoh: 08123456789">
          </div>
          <div class="form-col form-group">
            <!-- Kolom pekerjaan berbentuk dropdown (ASN, PW, atau NON) -->
            <label class="form-label">Pekerjaan *</label>
            <select name="pekerjaan" class="form-control" required>
              <option value="ASN">ASN</option>
              <option value="PW">PW</option>
              <option value="NON" selected>NON</option>
            </select>
          </div>
        </div>

        <div class="form-group">
          <label class="form-label">Alamat Lengkap</label>
          <textarea name="alamat" class="form-control" rows="2" placeholder="Nama jalan, RT/RW, kelurahan, kota"></textarea>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">Tanggal Lahir</label>
            <input type="date" name="tanggal_lahir" class="form-control">
          </div>
          <div class="form-col form-group">
            <label class="form-label">Tanggal Bergabung *</label>
            <input type="date" name="tanggal_bergabung" class="form-control" value="<?= date('Y-m-d') ?>" required>
          </div>
        </div>

        <div style="background-color: var(--bg-subtle); border: 1px dashed var(--border-color); border-radius: var(--radius-sm); padding: 12px; font-size: 0.8rem; color: var(--text-muted);">
          ℹ️ Sistem akan membuatkan akun login anggota secara otomatis dengan kata sandi default: <code>anggota123</code>.
        </div>

      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalTambahAnggota')">Batal</button>
        <button type="submit" class="btn btn-primary">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
          Daftarkan Anggota
        </button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Edit Anggota -->
<div class="modal-overlay" id="modalEditAnggota">
  <div class="modal-card" style="max-width: 580px;">
    <div class="modal-header">
      <h3>Edit Data Anggota</h3>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalEditAnggota')">&times;</button>
    </div>
    <form method="POST" action="anggota.php">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="edit_anggota">
      <input type="hidden" name="anggota_id" id="edit_anggota_id">
      <div class="modal-body">
        
        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">No. Anggota</label>
            <input type="text" id="edit_no_anggota" class="form-control" readonly style="background:#f1f5f9; cursor:not-allowed;">
          </div>
          <div class="form-col form-group">
            <label class="form-label">Nama Lengkap *</label>
            <input type="text" name="nama" id="edit_nama" class="form-control" required>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">NIK</label>
            <input type="text" name="nik" id="edit_nik" class="form-control" placeholder="16 digit NIK">
          </div>
          <div class="form-col form-group">
            <label class="form-label">Pekerjaan *</label>
            <select name="pekerjaan" id="edit_pekerjaan" class="form-control" required>
              <option value="ASN">ASN</option>
              <option value="PW">PW</option>
              <option value="NON">NON</option>
            </select>
          </div>
        </div>

        <div class="form-row">
          <div class="form-col form-group">
            <label class="form-label">No. Telepon / WhatsApp</label>
            <input type="text" name="no_telp" id="edit_no_telp" class="form-control">
          </div>
          <div class="form-col form-group">
            <label class="form-label">Tanggal Lahir</label>
            <input type="date" name="tanggal_lahir" id="edit_tanggal_lahir" class="form-control">
          </div>
        </div>

        <div class="form-group">
          <label class="form-label">Tanggal Bergabung *</label>
          <input type="date" name="tanggal_bergabung" id="edit_tanggal_bergabung" class="form-control" required>
        </div>

        <div class="form-group">
          <label class="form-label">Alamat Lengkap</label>
          <textarea name="alamat" id="edit_alamat" class="form-control" rows="2"></textarea>
        </div>

        <div class="form-row" style="background:var(--bg-subtle); padding:14px; border-radius:var(--radius-sm); border:1px solid var(--border-color);">
          <div class="form-col form-group" style="margin-bottom:0;">
            <label class="form-label">Status Keanggotaan *</label>
            <select name="status" id="edit_status" class="form-control" onchange="toggleTanggalKeluar(this.value)">
              <option value="aktif">Aktif</option>
              <option value="nonaktif">Tidak Aktif</option>
            </select>
          </div>
          <div class="form-col form-group" id="group_tanggal_keluar" style="margin-bottom:0; display:none;">
            <label class="form-label" style="color:#dc2626; font-weight:700;">Tanggal Keluar *</label>
            <input type="date" name="tanggal_keluar" id="edit_tanggal_keluar" class="form-control">
            <div class="form-text" style="color:#dc2626;">Ditampilkan teks warna merah pada direktori.</div>
          </div>
        </div>

      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalEditAnggota')">Batal</button>
        <button type="submit" class="btn btn-primary">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
          Simpan Perubahan
        </button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Nonaktifkan Anggota -->
<div class="modal-overlay" id="modalNonaktifAnggota">
  <div class="modal-card" style="max-width: 440px;">
    <div class="modal-header">
      <h3>Nonaktifkan Anggota</h3>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalNonaktifAnggota')">&times;</button>
    </div>
    <form method="POST" action="anggota.php">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="toggle_status">
      <input type="hidden" name="target_status" value="nonaktif">
      <input type="hidden" name="anggota_id" id="nonaktif_anggota_id">
      <div class="modal-body">
        <p style="font-size: 0.9rem; color: var(--secondary); margin-bottom: 12px;">
          Anda akan mengubah status keanggotaan <strong id="nonaktif_nama_anggota"></strong> menjadi <span class="badge badge-danger">Tidak Aktif</span>.
        </p>
        <div class="form-group" style="margin-top: 14px;">
          <label class="form-label" style="color:#dc2626; font-weight:700;">Tanggal Keluar *</label>
          <input type="date" name="tanggal_keluar" id="nonaktif_tanggal_keluar" class="form-control" value="<?= date('Y-m-d') ?>" required>
          <div class="form-text" style="color:#dc2626;">Informasi tanggal keluar ini akan ditampilkan dengan tulisan warna merah di direktori anggota.</div>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalNonaktifAnggota')">Batal</button>
        <button type="submit" class="btn btn-danger">
          Konfirmasi Nonaktifkan
        </button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Reset Password (Putih di Tengah) -->
<div class="modal-overlay" id="modalResetPassword">
  <div class="modal-card" style="max-width: 460px;">
    <div class="modal-header">
      <div style="display: flex; align-items: center; gap: 10px;">
        <span style="display: flex; align-items: center; justify-content: center; width: 34px; height: 34px; border-radius: 50%; background: #eff6ff; color: var(--accent);">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M15 7a2 2 0 012 2m4 0a6 6 0 01-7.743 5.743L11 17H9v2H7v2H4a1 1 0 01-1-1v-2.586a1 1 0 01.293-.707l5.964-5.964A6 6 0 1121 9z"/></svg>
        </span>
        <h3 style="margin: 0;">Reset Kata Sandi</h3>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalResetPassword')">&times;</button>
    </div>
    <form method="POST" action="anggota.php">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="reset_password">
      <input type="hidden" name="anggota_id" id="reset_anggota_id">
      <div class="modal-body">
        <p style="font-size: 0.95rem; color: var(--secondary); margin-bottom: 14px; line-height: 1.5;">
          Kembalikan kata sandi akun <strong id="reset_nama_anggota"></strong> menjadi default?
        </p>
        <div style="background-color: var(--bg-subtle); border: 1px dashed var(--border-color); border-radius: var(--radius-sm); padding: 14px; font-size: 0.85rem; color: var(--text-muted);">
          <div style="margin-bottom: 6px;">Kata sandi baru akan diatur ke default:</div>
          <code style="font-size: 1rem; color: var(--primary); font-weight: 700; background: #fff; padding: 4px 10px; border-radius: 4px; border: 1px solid var(--border-color); display: inline-block;">anggota123</code>
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalResetPassword')">Batal</button>
        <button type="submit" class="btn btn-primary">
          <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
          Konfirmasi Reset
        </button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Hapus Anggota (Putih di Tengah) -->
<div class="modal-overlay" id="modalHapusAnggota">
  <div class="modal-card" style="max-width: 460px;">
    <div class="modal-header">
      <div style="display: flex; align-items: center; gap: 10px;">
        <span style="display: flex; align-items: center; justify-content: center; width: 34px; height: 34px; border-radius: 50%; background: #fee2e2; color: var(--danger);">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
        </span>
        <h3 style="margin: 0; color: var(--danger);">Hapus Data Anggota</h3>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalHapusAnggota')">&times;</button>
    </div>
    <form method="POST" action="anggota.php">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="hapus_anggota">
      <input type="hidden" name="anggota_id" id="hapus_anggota_id">
      <div class="modal-body">
        <p style="font-size: 0.95rem; color: var(--secondary); margin-bottom: 12px; line-height: 1.5;">
          Apakah Anda yakin ingin menghapus data anggota <strong id="hapus_nama_anggota"></strong>?
        </p>
        <div style="background-color: #fee2e2; border: 1px solid #fecaca; border-radius: var(--radius-sm); padding: 12px; font-size: 0.82rem; color: #991b1b; line-height: 1.5;">
          ⚠️ <strong>Peringatan:</strong> Tindakan ini permanen. Akun login dan data keanggotaan terkait akan dihapus dari sistem.
        </div>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalHapusAnggota')">Batal</button>
        <button type="submit" class="btn btn-danger">
          <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M19 7l-.867 12.142A2 2 0 0116.138 21H7.862a2 2 0 01-1.995-1.858L5 7m5 4v6m4-6v6m1-10V4a1 1 0 00-1-1h-4a1 1 0 00-1 1v3M4 7h16"/></svg>
          Ya, Hapus Anggota
        </button>
      </div>
    </form>
  </div>
</div>

<!-- Modal Aktifkan Kembali Anggota (Putih di Tengah) -->
<div class="modal-overlay" id="modalAktifkanAnggota">
  <div class="modal-card" style="max-width: 440px;">
    <div class="modal-header">
      <div style="display: flex; align-items: center; gap: 10px;">
        <span style="display: flex; align-items: center; justify-content: center; width: 34px; height: 34px; border-radius: 50%; background: #ecfdf5; color: var(--primary);">
          <svg width="18" height="18" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M9 12l2 2 4-4m6 2a9 9 0 11-18 0 9 9 0 0118 0z"/></svg>
        </span>
        <h3 style="margin: 0;">Aktifkan Keanggotaan</h3>
      </div>
      <button type="button" class="modal-close-btn" onclick="closeModal('modalAktifkanAnggota')">&times;</button>
    </div>
    <form method="POST" action="anggota.php">
      <?= csrf_field() ?>
      <input type="hidden" name="action" value="toggle_status">
      <input type="hidden" name="target_status" value="aktif">
      <input type="hidden" name="anggota_id" id="aktifkan_anggota_id">
      <div class="modal-body">
        <p style="font-size: 0.95rem; color: var(--secondary); margin-bottom: 8px;">
          Aktifkan kembali status keanggotaan <strong id="aktifkan_nama_anggota"></strong>?
        </p>
        <p style="font-size: 0.82rem; color: var(--text-muted); margin: 0;">
          Status akan diubah kembali menjadi <span class="badge badge-success">Aktif</span> dan catatan tanggal keluar akan dibersihkan.
        </p>
      </div>
      <div class="modal-footer">
        <button type="button" class="btn btn-secondary" onclick="closeModal('modalAktifkanAnggota')">Batal</button>
        <button type="submit" class="btn btn-primary">
          <svg width="16" height="16" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7"/></svg>
          Aktifkan Keanggotaan
        </button>
      </div>
    </form>
  </div>
</div>

<script>
function openEditModal(ag) {
  document.getElementById('edit_anggota_id').value = ag.id;
  document.getElementById('edit_no_anggota').value = ag.no_anggota;
  document.getElementById('edit_nama').value = ag.nama;
  document.getElementById('edit_nik').value = ag.nik || '';
  document.getElementById('edit_no_telp').value = ag.no_telp || '';
  
  // Pekerjaan ASN / PW / NON
  const selPekerjaan = document.getElementById('edit_pekerjaan');
  const pkNorm = (ag.pekerjaan || '').toUpperCase().trim();
  selPekerjaan.value = (pkNorm === 'ASN' || pkNorm === 'PW') ? pkNorm : 'NON';
  
  document.getElementById('edit_alamat').value = ag.alamat || '';
  document.getElementById('edit_tanggal_lahir').value = ag.tanggal_lahir || '';
  document.getElementById('edit_tanggal_bergabung').value = ag.tanggal_bergabung;
  
  const statusSel = document.getElementById('edit_status');
  statusSel.value = ag.status || 'aktif';
  
  const tglKeluarInput = document.getElementById('edit_tanggal_keluar');
  tglKeluarInput.value = ag.tanggal_keluar || '<?= date('Y-m-d') ?>';
  toggleTanggalKeluar(statusSel.value);
  
  openModal('modalEditAnggota');
}

function toggleTanggalKeluar(status) {
  const grp = document.getElementById('group_tanggal_keluar');
  const inp = document.getElementById('edit_tanggal_keluar');
  if (status === 'nonaktif') {
    grp.style.display = 'block';
    inp.required = true;
  } else {
    grp.style.display = 'none';
    inp.required = false;
  }
}

function openNonaktifModal(id, nama) {
  document.getElementById('nonaktif_anggota_id').value = id;
  document.getElementById('nonaktif_nama_anggota').textContent = nama;
  document.getElementById('nonaktif_tanggal_keluar').value = '<?= date('Y-m-d') ?>';
  openModal('modalNonaktifAnggota');
}

function openResetModal(id, nama) {
  document.getElementById('reset_anggota_id').value = id;
  document.getElementById('reset_nama_anggota').textContent = nama;
  openModal('modalResetPassword');
}

function openHapusModal(id, nama) {
  document.getElementById('hapus_anggota_id').value = id;
  document.getElementById('hapus_nama_anggota').textContent = nama;
  openModal('modalHapusAnggota');
}

function openAktifkanModal(id, nama) {
  document.getElementById('aktifkan_anggota_id').value = id;
  document.getElementById('aktifkan_nama_anggota').textContent = nama;
  openModal('modalAktifkanAnggota');
}

document.addEventListener('DOMContentLoaded', function() {
  const tbodyAg = document.querySelector('#tableAnggota tbody');
  if (tbodyAg) {
    tbodyAg.addEventListener('click', function(e) {
      const btn = e.target.closest('button[data-act]');
      if (!btn) return;
      const tr = btn.closest('tr[data-id]');
      if (!tr) return;
      const id = parseInt(tr.getAttribute('data-id'), 10);
      const nama = tr.getAttribute('data-nama') || '';
      const act = btn.getAttribute('data-act');
      if (act === 'edit') {
        fetch('ajax_detail.php?type=edit_anggota&id=' + id)
          .then(r => r.json())
          .then(d => { if (d && !d.error) openEditModal(d); else showAppAlert(d?.error || 'Gagal memuat data anggota.'); })
          .catch(() => showAppAlert('Gagal memuat data anggota.'));
      } else if (act === 'reset') openResetModal(id, nama);
      else if (act === 'nonaktif') openNonaktifModal(id, nama);
      else if (act === 'aktif') openAktifkanModal(id, nama);
      else if (act === 'hapus') openHapusModal(id, nama);
    });
  }
  if (typeof initExcelTableFilter === 'function') {
    initExcelTableFilter({
      tableId: 'tableAnggota',
      rowSelector: 'tr[data-excel-row]',
      emptyRowId: 'anggotaFilterEmptyRow',
      quickSearchId: 'anggotaQuickSearch',
      visibleCountId: 'anggotaVisibleCount',
      totalSuffixId: 'anggotaTotalSuffix',
      freezeContainerId: 'anggotaFreezeContainer',
      columns: {
        no_anggota: { label: 'No. Anggota', type: 'text' },
        nama: { label: 'Nama', type: 'text' },
        pekerjaan: { label: 'Pekerjaan', type: 'text' },
        tgl_bergabung: { label: 'Tgl Bergabung', type: 'date' },
        status: { label: 'Status', type: 'text' }
      }
    });
  }
});
</script>

<?php require_once __DIR__ . '/footer.php'; ?>
