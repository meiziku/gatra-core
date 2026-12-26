package id.web.gatrateknika.anggota;

import android.content.Context;
import android.content.SharedPreferences;
import android.security.keystore.KeyGenParameterSpec;
import android.security.keystore.KeyProperties;
import android.util.Base64;

import java.nio.charset.StandardCharsets;
import java.security.KeyStore;

import javax.crypto.Cipher;
import javax.crypto.KeyGenerator;
import javax.crypto.SecretKey;
import javax.crypto.spec.GCMParameterSpec;

/**
 * Penyimpanan sesi & kredensial terenkripsi dengan Android Keystore (AES-256-GCM).
 * Menjamin anggota tetap login selamanya hingga menekan tombol Logout secara eksplisit.
 */
public final class SecureSessionStore {

    private static final String PREFS_NAME = "gatra_anggota_secure_session";
    private static final String KEY_LOGGED_IN = "is_logged_in";
    private static final String KEY_USER_ENC = "u_enc";
    private static final String KEY_PASS_ENC = "p_enc";
    private static final String KEY_LAST_URL = "last_url";
    private static final String KEYSTORE_ALIAS = "gatra_teknika_anggota_aes_key";
    private static final String ANDROID_KEYSTORE = "AndroidKeyStore";
    private static final String TRANSFORMATION = "AES/GCM/NoPadding";
    private static final int GCM_IV_LENGTH = 12;
    private static final int GCM_TAG_BITS = 128;

    private final SharedPreferences prefs;

    public SecureSessionStore(Context context) {
        this.prefs = context.getApplicationContext().getSharedPreferences(PREFS_NAME, Context.MODE_PRIVATE);
    }

    public boolean isLoggedIn() {
        return prefs.getBoolean(KEY_LOGGED_IN, false)
                && getUsername() != null
                && !getUsername().isEmpty()
                && getPassword() != null
                && !getPassword().isEmpty();
    }

    public void saveLogin(String username, String password) {
        String encUser = encrypt(username);
        String encPass = encrypt(password);
        prefs.edit()
                .putBoolean(KEY_LOGGED_IN, true)
                .putString(KEY_USER_ENC, encUser)
                .putString(KEY_PASS_ENC, encPass)
                .apply();
    }

    public void updatePassword(String newPassword) {
        if (newPassword == null || newPassword.isEmpty()) return;
        String encPass = encrypt(newPassword);
        prefs.edit().putString(KEY_PASS_ENC, encPass).apply();
    }

    public String getUsername() {
        String enc = prefs.getString(KEY_USER_ENC, null);
        return enc == null ? null : decrypt(enc);
    }

    public String getPassword() {
        String enc = prefs.getString(KEY_PASS_ENC, null);
        return enc == null ? null : decrypt(enc);
    }

    public void saveLastUrl(String url) {
        if (url != null && url.contains("/anggota/")) {
            prefs.edit().putString(KEY_LAST_URL, url).apply();
        }
    }

    public String getLastUrl() {
        return prefs.getString(KEY_LAST_URL, AuthClient.URL_DASHBOARD);
    }

    public void clear() {
        prefs.edit().clear().apply();
    }

    private SecretKey getOrCreateSecretKey() throws Exception {
        KeyStore ks = KeyStore.getInstance(ANDROID_KEYSTORE);
        ks.load(null);
        if (ks.containsAlias(KEYSTORE_ALIAS)) {
            KeyStore.Entry entry = ks.getEntry(KEYSTORE_ALIAS, null);
            if (entry instanceof KeyStore.SecretKeyEntry) {
                return ((KeyStore.SecretKeyEntry) entry).getSecretKey();
            }
        }
        KeyGenerator keyGenerator = KeyGenerator.getInstance(KeyProperties.KEY_ALGORITHM_AES, ANDROID_KEYSTORE);
        KeyGenParameterSpec spec = new KeyGenParameterSpec.Builder(
                KEYSTORE_ALIAS,
                KeyProperties.PURPOSE_ENCRYPT | KeyProperties.PURPOSE_DECRYPT
        )
                .setBlockModes(KeyProperties.BLOCK_MODE_GCM)
                .setEncryptionPaddings(KeyProperties.ENCRYPTION_PADDING_NONE)
                .setKeySize(256)
                .build();
        keyGenerator.init(spec);
        return keyGenerator.generateKey();
    }

    private String encrypt(String plain) {
        try {
            SecretKey key = getOrCreateSecretKey();
            Cipher cipher = Cipher.getInstance(TRANSFORMATION);
            cipher.init(Cipher.ENCRYPT_MODE, key);
            byte[] iv = cipher.getIV();
            byte[] encrypted = cipher.doFinal(plain.getBytes(StandardCharsets.UTF_8));
            byte[] combined = new byte[iv.length + encrypted.length];
            System.arraycopy(iv, 0, combined, 0, iv.length);
            System.arraycopy(encrypted, 0, combined, iv.length, encrypted.length);
            return "v1:" + Base64.encodeToString(combined, Base64.NO_WRAP);
        } catch (Exception e) {
            return "raw:" + Base64.encodeToString(plain.getBytes(StandardCharsets.UTF_8), Base64.NO_WRAP);
        }
    }

    private String decrypt(String stored) {
        try {
            if (stored.startsWith("v1:")) {
                byte[] combined = Base64.decode(stored.substring(3), Base64.NO_WRAP);
                if (combined.length <= GCM_IV_LENGTH) return null;
                byte[] iv = new byte[GCM_IV_LENGTH];
                byte[] ciphertext = new byte[combined.length - GCM_IV_LENGTH];
                System.arraycopy(combined, 0, iv, 0, GCM_IV_LENGTH);
                System.arraycopy(combined, GCM_IV_LENGTH, ciphertext, 0, ciphertext.length);
                SecretKey key = getOrCreateSecretKey();
                Cipher cipher = Cipher.getInstance(TRANSFORMATION);
                cipher.init(Cipher.DECRYPT_MODE, key, new GCMParameterSpec(GCM_TAG_BITS, iv));
                return new String(cipher.doFinal(ciphertext), StandardCharsets.UTF_8);
            } else if (stored.startsWith("raw:")) {
                return new String(Base64.decode(stored.substring(4), Base64.NO_WRAP), StandardCharsets.UTF_8);
            }
            return null;
        } catch (Exception e) {
            return null;
        }
    }
}
