package id.web.gatrateknika.anggota;

import android.content.Intent;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.view.View;
import android.view.inputmethod.EditorInfo;
import android.widget.ProgressBar;
import android.widget.TextView;

import androidx.appcompat.app.AppCompatActivity;

import com.google.android.material.button.MaterialButton;
import com.google.android.material.textfield.TextInputEditText;

import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/**
 * Layar Login Khusus Anggota.
 * Jika anggota sudah pernah login dan belum logout, otomatis langsung masuk ke MainActivity.
 */
public class LoginActivity extends AppCompatActivity {

    public static final String EXTRA_MESSAGE = "extra_message";

    private SecureSessionStore sessionStore;
    private TextInputEditText etUsername;
    private TextInputEditText etPassword;
    private MaterialButton btnLogin;
    private ProgressBar pbLogin;
    private TextView tvError;

    private final ExecutorService executor = Executors.newSingleThreadExecutor();
    private final Handler mainHandler = new Handler(Looper.getMainLooper());
    private boolean isSubmitting = false;

    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);

        sessionStore = new SecureSessionStore(this);

        // Jika masih login (belum klik logout), langsung masuk tanpa layar login
        if (sessionStore.isLoggedIn()) {
            openMainActivity();
            return;
        }

        setContentView(R.layout.activity_login);

        etUsername = findViewById(R.id.etUsername);
        etPassword = findViewById(R.id.etPassword);
        btnLogin = findViewById(R.id.btnLogin);
        pbLogin = findViewById(R.id.pbLogin);
        tvError = findViewById(R.id.tvError);

        String extraMsg = getIntent().getStringExtra(EXTRA_MESSAGE);
        if (extraMsg != null && !extraMsg.isEmpty()) {
            showError(extraMsg);
        }

        btnLogin.setOnClickListener(v -> attemptLogin());
        etPassword.setOnEditorActionListener((v, actionId, event) -> {
            if (actionId == EditorInfo.IME_ACTION_DONE) {
                attemptLogin();
                return true;
            }
            return false;
        });
    }

    private void attemptLogin() {
        if (isSubmitting) return;

        String username = etUsername.getText() != null ? etUsername.getText().toString().trim() : "";
        String password = etPassword.getText() != null ? etPassword.getText().toString().trim() : "";

        if (username.isEmpty() || password.isEmpty()) {
            showError("Silakan isi Username / ID Anggota dan Kata Sandi Anda.");
            return;
        }

        hideError();
        setLoading(true);

        executor.execute(() -> {
            AuthClient.Result res = AuthClient.loginAnggota(username, password);
            mainHandler.post(() -> {
                setLoading(false);
                if (res.status == AuthClient.Status.SUCCESS) {
                    AuthClient.syncCookiesToWebView(res.setCookieHeaders);
                    sessionStore.saveLogin(username, password);
                    sessionStore.saveLastUrl(AuthClient.URL_DASHBOARD);
                    openMainActivity();
                } else {
                    showError(res.message);
                }
            });
        });
    }

    private void openMainActivity() {
        Intent intent = new Intent(this, MainActivity.class);
        intent.setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TASK);
        startActivity(intent);
        finish();
    }

    private void setLoading(boolean loading) {
        isSubmitting = loading;
        btnLogin.setEnabled(!loading);
        btnLogin.setText(loading ? "" : "Masuk");
        pbLogin.setVisibility(loading ? View.VISIBLE : View.GONE);
        etUsername.setEnabled(!loading);
        etPassword.setEnabled(!loading);
    }

    private void showError(String message) {
        tvError.setText(message);
        tvError.setVisibility(View.VISIBLE);
    }

    private void hideError() {
        tvError.setVisibility(View.GONE);
    }

    @Override
    protected void onDestroy() {
        super.onDestroy();
        executor.shutdownNow();
    }
}
