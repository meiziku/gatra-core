<?php
/**
 * Halaman Profil & Keamanan Akun Anggota - Koperasi Gatra Teknika
 */
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../config/helper.php';
require_anggota();

$currentUser = current_user();
$stmtAg = $db->prepare("SELECT * FROM anggota WHERE user_id = ? OR id = ? LIMIT 1");
$stmtAg->execute([$currentUser['id'], $currentUser['anggota_id'] ?? 0]);
$memberProfile = $stmtAg->fetch();

if (!$memberProfile) {
    die("Data profil anggota tidak ditemukan. Hubungi pengurus koperasi.");
}

// Handle POST: Update Data Profil atau Ubah Password
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['action'])) {
    $act = $_POST['action'];

    if ($act === 'update_profil' || $act === 'update_kontak') {
        $nik = trim($_POST['nik'] ?? '');
        $tglLahir = trim($_POST['tanggal_lahir'] ?? '');
        $tglGabung = trim($_POST['tanggal_bergabung'] ?? '');
        $noTelp = trim($_POST['no_telp'] ?? '');
        $alamat = trim($_POST['alamat'] ?? '');

        if ($tglLahir !== '') {
            $dtL = DateTime::createFromFormat('Y-m-d', $tglLahir);
            if (!$dtL || $dtL->format('Y-m-d') !== $tglLahir) {
                set_flash('error', 'Format tanggal lahir tidak valid.');
                redirect('profil.php');
            }
        } else {
            $tglLahir = null;
        }

        if ($tglGabung !== '') {
            $dt = DateTime::createFromFormat('Y-m-d', $tglGabung);
            if (!$dt || $dt->format('Y-m-d') !== $tglGabung) {
                set_flash('error', 'Format tanggal bergabung tidak valid.');
                redirect('profil.php');
            }
        } else {
            $tglGabung = $memberProfile['tanggal_bergabung'] ?: null;
        }

        $db->prepare("UPDATE anggota SET nik = ?, tanggal_lahir = ?, tanggal_bergabung = ?, no_telp = ?, alamat = ? WHERE id = ?")
           ->execute([$nik, $tglLahir, $tglGabung, $noTelp, $alamat, $memberProfile['id']]);
        set_flash('success', 'Data profil Anda berhasil diperbarui.');
        redirect('profil.php');
    }

    if ($act === 'ubah_password') {
        $passLama = $_POST['password_lama'] ?? '';
        $passBaru = $_POST['password_baru'] ?? '';
        $passKonf = $_POST['password_konfirmasi'] ?? '';

        $stU = $db->prepare("SELECT id, password FROM users WHERE id = ? LIMIT 1");
        $stU->execute([$currentUser['id']]);
        $uRow = $stU->fetch();

        if (!$uRow || !password_verify($passLama, $uRow['password'])) {
            set_flash('error', 'Password lama tidak sesuai.');
        } elseif (strlen($passBaru) < 6) {
            set_flash('error', 'Password baru minimal terdiri dari 6 karakter.');
        } elseif ($passBaru !== $passKonf) {
            set_flash('error', 'Konfirmasi password baru tidak cocok.');
        } else {
            $newHash = password_hash($passBaru, PASSWORD_DEFAULT);
            $db->prepare("UPDATE users SET password = ? WHERE id = ?")->execute([$newHash, $uRow['id']]);
            set_flash('success', 'Password akun Anda berhasil diperbarui.');
        }
        redirect('profil.php');
    }
}

// Buat inisial nama untuk avatar profil (maks. 2 huruf)
$namaParts = preg_split('/\s+/', trim((string)$memberProfile['nama'])) ?: [];
$initials = '';
foreach (array_slice($namaParts, 0, 2) as $part) {
    if ($part !== '') {
        $initials .= strtoupper(substr($part, 0, 1));
    }
}
if ($initials === '') {
    $initials = 'A';
}
$isAktif = ($memberProfile['status'] ?? '') === 'aktif';

$pageTitle = 'Profil Anggota';
$pageSubtitle = 'Informasi identitas keanggotaan, data pribadi, dan pengaturan password akun';
$activePage = 'profil';

require_once __DIR__ . '/header.php';
?>

<div class="member-split-2" style="align-items: flex-start;">
  <!-- KIRI: IDENTITAS & DATA PROFIL ANGGOTA -->
  <div class="card" style="margin-bottom: 0; overflow: hidden;">
    <!-- Hero Identitas ID & Nama -->
    <div style="position: relative; background: linear-gradient(135deg, #064e3b 0%, #059669 58%, #10b981 100%); color: #ffffff; padding: 22px 24px; overflow: hidden;">
      <div style="position: absolute; top: -36px; right: -28px; width: 136px; height: 136px; border-radius: 50%; background: rgba(255,255,255,0.09); pointer-events: none;"></div>
      <div style="position: absolute; bottom: -44px; right: 64px; width: 100px; height: 100px; border-radius: 50%; background: rgba(255,255,255,0.06); pointer-events: none;"></div>

      <div style="position: relative; display: flex; align-items: center; gap: 16px; flex-wrap: wrap;">
        <div style="width: 60px; height: 60px; border-radius: 16px; background: rgba(255,255,255,0.18); border: 1.5px solid rgba(255,255,255,0.38); backdrop-filter: blur(6px); display: flex; align-items: center; justify-content: center; font-size: 1.35rem; font-weight: 800; letter-spacing: 0.04em; color: #ffffff; box-shadow: 0 6px 16px rgba(0,0,0,0.14); flex-shrink: 0;">
          <?= htmlspecialchars($initials) ?>
        </div>

        <div style="flex: 1; min-width: 180px;">
          <div style="font-size: 0.7rem; font-weight: 700; text-transform: uppercase; letter-spacing: 0.1em; color: #a7f3d0; margin-bottom: 3px;">
            Anggota Koperasi Gatra Teknika
          </div>
          <h3 style="margin: 0 0 8px 0; font-size: 1.28rem; font-weight: 800; line-height: 1.2; color: #ffffff; letter-spacing: -0.01em;">
            <?= htmlspecialchars($memberProfile['nama']) ?>
          </h3>
          <div style="display: flex; align-items: center; gap: 8px; flex-wrap: wrap;">
            <span style="display: inline-flex; align-items: center; gap: 6px; padding: 4px 11px; border-radius: 999px; background: rgba(255,255,255,0.18); border: 1px solid rgba(255,255,255,0.28); font-size: 0.78rem; font-weight: 700; color: #ffffff;">
              <svg width="13" height="13" fill="none" stroke="currentColor" viewBox="0 0 24 24"><path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 6H5a2 2 0 00-2 2v9a2 2 0 002 2h14a2 2 0 002-2V8a2 2 0 00-2-2h-5m-4 0V5a2 2 0 114 0v1m-4 0a2 2 0 104 0m-5 8a2 2 0 100-4 2 2 0 000 4zm0 0c1.306 0 2.417.835 2.83 2M9 14a3.001 3.001 0 00-2.83 2M15 11h3m-3 4h2"/></svg>
              <span style="opacity: 0.85; font-weight: 600;">ID</span>
              <span style="font-family: ui-monospace, SFMono-Regular, Menlo, monospace; letter-spacing: 0.04em;"><?= htmlspecialchars($memberProfile['no_anggota']) ?></span>
            </span>

            <span style="display: inline-flex; align-items: center; gap: 5px; padding: 4px 10px; border-radius: 999px; background: <?= $isAktif ? 'rgba(236, 253, 245, 0.95)' : 'rgba(254, 242, 242, 0.95)' ?>; color: <?= $isAktif ? '#065f46' : '#991b1b' ?>; font-size: 0.72rem; font-weight: 800; text-transform: uppercase; letter-spacing: 0.04em;">
              <span style="width: 7px; height: 7px; border-radius: 50%; background: <?= $isAktif ? '#10b981' : '#ef4444' ?>;"></span>
              <?= htmlspecialchars($memberProfile['status']) ?>
            </span>
          </div>
        </div>
      </div>
    </div>

    <div class="card-body">
      <form method="POST" action="profil.php" autocomplete="off">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="update_profil">

        <div style="display: grid; grid-template-columns: repeat(auto-fit, minmax(170px, 1fr)); gap: 12px; margin-bottom: 12px;">
          <div class="form-group" style="margin-bottom: 0;">
            <label class="form-label">NIK</label>
            <input type="text" name="nik" class="form-control" inputmode="numeric" maxlength="20" value="<?= htmlspecialchars($memberProfile['nik'] ?? '') ?>" placeholder="Nomor Induk Kependudukan">
          </div>

          <div class="form-group" style="margin-bottom: 0;">
            <label class="form-label">Tanggal Lahir</label>
            <input type="date" name="tanggal_lahir" class="form-control" value="<?= htmlspecialchars($memberProfile['tanggal_lahir'] ?? '') ?>">
          </div>

          <div class="form-group" style="margin-bottom: 0;">
            <label class="form-label">Tanggal Bergabung</label>
            <input type="date" name="tanggal_bergabung" class="form-control" value="<?= htmlspecialchars($memberProfile['tanggal_bergabung'] ?? '') ?>">
          </div>
        </div>

        <div class="form-group" style="margin-bottom: 12px;">
          <label class="form-label">Nomor Telepon / WhatsApp</label>
          <input type="text" name="no_telp" class="form-control" value="<?= htmlspecialchars($memberProfile['no_telp'] ?? '') ?>" placeholder="Contoh: 081234567890">
        </div>

        <div class="form-group" style="margin-bottom: 16px;">
          <label class="form-label">Alamat</label>
          <textarea name="alamat" class="form-control" rows="2" placeholder="Alamat domisili saat ini"><?= htmlspecialchars($memberProfile['alamat'] ?? '') ?></textarea>
        </div>

        <button type="submit" class="btn btn-primary" style="font-weight: 700;">
          Simpan Perubahan Profil
        </button>
      </form>
    </div>
  </div>

  <!-- KANAN: UBAH PASSWORD -->
  <div class="card" style="margin-bottom: 0;">
    <div class="card-header">
      <div>
        <h3 style="margin: 0; font-weight: 800;">Keamanan &amp; Ubah Password</h3>
        <p style="margin: 2px 0 0; font-size: 0.78rem; color: var(--text-muted);">Ganti password akun secara berkala untuk menjaga keamanan data Anda</p>
      </div>
    </div>
    <div class="card-body">
      <form method="POST" action="profil.php" autocomplete="off">
        <?= csrf_field() ?>
        <input type="hidden" name="action" value="ubah_password">

        <div class="form-group" style="margin-bottom: 12px;">
          <label class="form-label">Password Lama *</label>
          <input type="password" name="password_lama" class="form-control" required placeholder="Masukkan password saat ini">
        </div>

        <div class="form-group" style="margin-bottom: 12px;">
          <label class="form-label">Password Baru *</label>
          <input type="password" name="password_baru" class="form-control" required minlength="6" placeholder="Minimal 6 karakter">
        </div>

        <div class="form-group" style="margin-bottom: 16px;">
          <label class="form-label">Konfirmasi Password Baru *</label>
          <input type="password" name="password_konfirmasi" class="form-control" required minlength="6" placeholder="Ulangi password baru">
        </div>

        <button type="submit" class="btn btn-primary" style="font-weight: 700;">
          Perbarui Password
        </button>
      </form>
    </div>
  </div>
</div>

<?php require_once __DIR__ . '/footer.php'; ?>
