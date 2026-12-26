package id.web.gatrateknika.anggota;

import android.annotation.SuppressLint;
import android.content.Context;
import android.content.Intent;
import android.graphics.Bitmap;
import android.net.Uri;
import android.os.Bundle;
import android.os.Handler;
import android.os.Looper;
import android.print.PrintAttributes;
import android.print.PrintDocumentAdapter;
import android.print.PrintManager;
import android.view.View;
import android.webkit.CookieManager;
import android.webkit.JavascriptInterface;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebResourceResponse;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.ImageButton;
import android.widget.LinearLayout;
import android.widget.TextView;
import android.widget.Toast;

import androidx.activity.OnBackPressedCallback;
import androidx.appcompat.app.AppCompatActivity;
import androidx.swiperefreshlayout.widget.SwipeRefreshLayout;

import com.google.android.material.bottomnavigation.BottomNavigationView;
import com.google.android.material.button.MaterialButton;
import com.google.android.material.dialog.MaterialAlertDialogBuilder;
import com.google.android.material.progressindicator.LinearProgressIndicator;

import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/**
 * Halaman Utama Portal Anggota dalam aplikasi Android.
 * - Navigasi bawah 5 tab (Beranda, Simpanan, Pendidikan, Pinjaman, Profil)
 * - Auto re-login senyap bila sesi PHP di server habis sehingga tidak pernah logout otomatis
 * - Logout hanya terjadi bila anggota menekan tombol Logout & mengonfirmasi
 * - Memblokir akses ke /admin/
 */
public class MainActivity extends AppCompatActivity {

    private SecureSessionStore sessionStore;
    private WebView webView;
    private SwipeRefreshLayout swipeRefresh;
    private LinearProgressIndicator progressBar;
    private TextView tvToolbarTitle;
    private BottomNavigationView bottomNav;
    private LinearLayout overlayLoading;
    private TextView tvLoadingText;
    private LinearLayout overlayError;
    private TextView tvOfflineMsg;

    private final ExecutorService executor = Executors.newSingleThreadExecutor();
    private final Handler mainHandler = new Handler(Looper.getMainLooper());

    private boolean isReAuthenticating = false;
    private boolean isProgrammaticNavSelection = false;
    private String pendingTargetUrl = AuthClient.URL_DASHBOARD;
    private String pendingNewPassword = null;
    private long lastBackPressMs = 0L;

    @SuppressLint("SetJavaScriptEnabled")
    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);

        sessionStore = new SecureSessionStore(this);
        if (!sessionStore.isLoggedIn()) {
            goToLogin(null);
            return;
        }

        setContentView(R.layout.activity_main);

        webView = findViewById(R.id.webView);
        swipeRefresh = findViewById(R.id.swipeRefresh);
        progressBar = findViewById(R.id.progressBar);
        tvToolbarTitle = findViewById(R.id.tvToolbarTitle);
        bottomNav = findViewById(R.id.bottomNav);
        overlayLoading = findViewById(R.id.overlayLoading);
        tvLoadingText = findViewById(R.id.tvLoadingText);
        overlayError = findViewById(R.id.overlayError);
        tvOfflineMsg = findViewById(R.id.tvOfflineMsg);

        ImageButton btnRefresh = findViewById(R.id.btnRefresh);
        ImageButton btnLogout = findViewById(R.id.btnLogout);
        MaterialButton btnRetry = findViewById(R.id.btnRetry);

        setupWebView();
        setupBottomNavigation();

        swipeRefresh.setColorSchemeResources(R.color.primary, R.color.primary_dark);
        swipeRefresh.setOnRefreshListener(() -> {
            hideError();
            webView.reload();
        });

        btnRefresh.setOnClickListener(v -> {
            hideError();
            webView.reload();
        });

        btnLogout.setOnClickListener(v -> showLogoutDialog());

        btnRetry.setOnClickListener(v -> {
            hideError();
            String urlToLoad = pendingTargetUrl != null ? pendingTargetUrl : AuthClient.URL_DASHBOARD;
            webView.loadUrl(urlToLoad);
        });

        getOnBackPressedDispatcher().addCallback(this, new OnBackPressedCallback(true) {
            @Override
            public void handleOnBackPressed() {
                if (webView.canGoBack()) {
                    String currentUrl = webView.getUrl();
                    if (currentUrl != null && !currentUrl.endsWith("/anggota/index.php")) {
                        webView.goBack();
                        return;
                    }
                }
                if (bottomNav.getSelectedItemId() != R.id.nav_beranda) {
                    bottomNav.setSelectedItemId(R.id.nav_beranda);
                    return;
                }
                long now = System.currentTimeMillis();
                if (now - lastBackPressMs < 2000L) {
                    finish();
                } else {
                    lastBackPressMs = now;
                    Toast.makeText(MainActivity.this, "Tekan sekali lagi untuk menutup aplikasi", Toast.LENGTH_SHORT).show();
                }
            }
        });

        // Buka halaman terakhir (atau Dashboard) dan jaga sesi tetap aktif
        String startUrl = sessionStore.getLastUrl();
        if (startUrl == null || !startUrl.contains("/anggota/")) {
            startUrl = AuthClient.URL_DASHBOARD;
        }
        pendingTargetUrl = startUrl;
        syncNavHighlightForUrl(startUrl);
        webView.loadUrl(startUrl);
    }

    @SuppressLint("SetJavaScriptEnabled")
    private void setupWebView() {
        CookieManager cookieManager = CookieManager.getInstance();
        cookieManager.setAcceptCookie(true);
        cookieManager.setAcceptThirdPartyCookies(webView, true);

        WebSettings settings = webView.getSettings();
        settings.setJavaScriptEnabled(true);
        settings.setDomStorageEnabled(true);
        settings.setDatabaseEnabled(true);
        settings.setUseWideViewPort(true);
        settings.setLoadWithOverviewMode(true);
        settings.setSupportZoom(false);
        settings.setBuiltInZoomControls(false);
        settings.setDisplayZoomControls(false);
        settings.setTextZoom(100);
        settings.setCacheMode(WebSettings.LOAD_DEFAULT);
        settings.setMixedContentMode(WebSettings.MIXED_CONTENT_NEVER_ALLOW);

        String defaultUa = settings.getUserAgentString();
        if (defaultUa != null && !defaultUa.contains("GatraTeknikaApp")) {
            settings.setUserAgentString(defaultUa + AuthClient.APP_USER_AGENT_SUFFIX);
        }

        webView.addJavascriptInterface(new AndroidBridge(), "AndroidBridge");

        webView.setWebChromeClient(new WebChromeClient() {
            @Override
            public void onProgressChanged(WebView view, int newProgress) {
                if (newProgress < 100) {
                    progressBar.setVisibility(View.VISIBLE);
                    progressBar.setProgress(newProgress);
                } else {
                    progressBar.setVisibility(View.GONE);
                }
            }
        });

        webView.setWebViewClient(new WebViewClient() {
            @Override
            public boolean shouldOverrideUrlLoading(WebView view, WebResourceRequest request) {
                Uri uri = request.getUrl();
                if (uri == null) return false;
                String url = uri.toString();
                String lower = url.toLowerCase();

                // Tautan eksternal (WhatsApp, telepon, email, domain lain)
                String host = uri.getHost() != null ? uri.getHost().toLowerCase() : "";
                if (!host.endsWith("gatrateknika.web.id")) {
                    try {
                        startActivity(new Intent(Intent.ACTION_VIEW, uri));
                    } catch (Exception ignored) {
                    }
                    return true;
                }

                // Klik logout dari halaman web -> konfirmasi logout native
                if (lower.contains("logout.php")) {
                    showLogoutDialog();
                    return true;
                }

                // Blokir akses ke area admin di dalam aplikasi anggota
                if (lower.contains("/admin/") || lower.endsWith("/admin")) {
                    Toast.makeText(MainActivity.this, "Halaman Admin tidak tersedia di aplikasi Anggota.", Toast.LENGTH_SHORT).show();
                    view.loadUrl(AuthClient.URL_DASHBOARD);
                    return true;
                }

                // Jika server mengarahkan ke login.php karena sesi PHP habis -> silent re-login otomatis
                if (lower.contains("login.php")) {
                    triggerSilentReLogin(pendingTargetUrl);
                    return true;
                }

                if (lower.contains("/anggota/")) {
                    pendingTargetUrl = url;
                    sessionStore.saveLastUrl(url);
                    syncNavHighlightForUrl(url);
                }
                return false;
            }

            @Override
            public void onPageStarted(WebView view, String url, Bitmap favicon) {
                super.onPageStarted(view, url, favicon);
                if (url == null) return;
                String lower = url.toLowerCase();

                if (lower.contains("login.php") && sessionStore.isLoggedIn()) {
                    view.stopLoading();
                    triggerSilentReLogin(pendingTargetUrl);
                    return;
                }
                if (lower.contains("/admin/")) {
                    view.stopLoading();
                    view.loadUrl(AuthClient.URL_DASHBOARD);
                    return;
                }
                if (lower.contains("/anggota/")) {
                    pendingTargetUrl = url;
                    sessionStore.saveLastUrl(url);
                    syncNavHighlightForUrl(url);
                }
            }

            @Override
            public void onPageCommitVisible(WebView view, String url) {
                super.onPageCommitVisible(view, url);
                MobileCssInjector.inject(view);
            }

            @Override
            public void onPageFinished(WebView view, String url) {
                super.onPageFinished(view, url);
                swipeRefresh.setRefreshing(false);
                CookieManager.getInstance().flush();

                if (url != null && url.toLowerCase().contains("login.php") && sessionStore.isLoggedIn()) {
                    triggerSilentReLogin(pendingTargetUrl);
                    return;
                }

                MobileCssInjector.inject(view);
                hideLoadingOverlay();
            }

            @Override
            public void onReceivedError(WebView view, WebResourceRequest request, WebResourceError error) {
                super.onReceivedError(view, request, error);
                if (request != null && request.isForMainFrame()) {
                    swipeRefresh.setRefreshing(false);
                    hideLoadingOverlay();
                    showError("Gagal memuat halaman. Pastikan koneksi internet Anda aktif lalu tekan Coba Lagi.");
                }
            }

            @Override
            public void onReceivedHttpError(WebView view, WebResourceRequest request, WebResourceResponse errorResponse) {
                super.onReceivedHttpError(view, request, errorResponse);
                if (request != null && request.isForMainFrame() && errorResponse != null && errorResponse.getStatusCode() == 404) {
                    String reqUrl = request.getUrl() != null ? request.getUrl().toString().toLowerCase() : "";
                    if (reqUrl.contains("profil.php")) {
                        Toast.makeText(MainActivity.this, "Halaman Profil belum tersedia di server.", Toast.LENGTH_LONG).show();
                        bottomNav.setSelectedItemId(R.id.nav_beranda);
                    }
                }
            }
        });
    }

    private void setupBottomNavigation() {
        bottomNav.setOnItemSelectedListener(item -> {
            if (isProgrammaticNavSelection) return true;
            hideError();
            int id = item.getItemId();
            String url;
            if (id == R.id.nav_beranda) {
                url = AuthClient.URL_DASHBOARD;
                tvToolbarTitle.setText("Dashboard Anggota");
            } else if (id == R.id.nav_simpanan) {
                url = AuthClient.URL_SIMPANAN;
                tvToolbarTitle.setText("Simpanan");
            } else if (id == R.id.nav_pendidikan) {
                url = AuthClient.URL_PENDIDIKAN;
                tvToolbarTitle.setText("Simpanan Pendidikan");
            } else if (id == R.id.nav_pinjaman) {
                url = AuthClient.URL_PINJAMAN;
                tvToolbarTitle.setText("Pinjaman");
            } else if (id == R.id.nav_profil) {
                url = AuthClient.URL_PROFIL;
                tvToolbarTitle.setText("Profil Anggota");
            } else {
                return false;
            }
            pendingTargetUrl = url;
            sessionStore.saveLastUrl(url);
            webView.loadUrl(url);
            return true;
        });
    }

    private void syncNavHighlightForUrl(String url) {
        if (url == null) return;
        String lower = url.toLowerCase();
        int targetItem = R.id.nav_beranda;
        String title = "Dashboard Anggota";

        if (lower.contains("simpanan_pendidikan.php")) {
            targetItem = R.id.nav_pendidikan;
            title = "Simpanan Pendidikan";
        } else if (lower.contains("simpanan.php")) {
            targetItem = R.id.nav_simpanan;
            title = "Simpanan";
        } else if (lower.contains("pinjaman.php")) {
            targetItem = R.id.nav_pinjaman;
            title = "Pinjaman";
        } else if (lower.contains("profil.php")) {
            targetItem = R.id.nav_profil;
            title = "Profil Anggota";
        }

        tvToolbarTitle.setText(title);
        if (bottomNav.getSelectedItemId() != targetItem) {
            isProgrammaticNavSelection = true;
            bottomNav.setSelectedItemId(targetItem);
            isProgrammaticNavSelection = false;
        }
    }

    private void triggerSilentReLogin(String targetUrlAfterLogin) {
        if (isReAuthenticating) return;
        String username = sessionStore.getUsername();
        String password = sessionStore.getPassword();
        if (username == null || password == null) {
            performFullLogout("Sesi akun perlu dimuat ulang. Silakan masuk kembali.");
            return;
        }

        isReAuthenticating = true;
        showLoadingOverlay("Memperbarui sesi anggota secara otomatis...");

        final String destination = (targetUrlAfterLogin != null && targetUrlAfterLogin.contains("/anggota/"))
                ? targetUrlAfterLogin
                : AuthClient.URL_DASHBOARD;

        executor.execute(() -> {
            AuthClient.Result res = AuthClient.loginAnggota(username, password);
            mainHandler.post(() -> {
                isReAuthenticating = false;
                if (res.status == AuthClient.Status.SUCCESS) {
                    AuthClient.syncCookiesToWebView(res.setCookieHeaders);
                    hideError();
                    webView.loadUrl(destination);
                } else if (res.status == AuthClient.Status.NETWORK_ERROR) {
                    // Jangan logout jika hanya gangguan sinyal/internet!
                    hideLoadingOverlay();
                    showError(res.message);
                } else {
                    // Password diubah dari luar atau akun bukan anggota lagi
                    performFullLogout("Kata sandi berubah atau akses akun diperbarui. Silakan masuk kembali.");
                }
            });
        });
    }

    private void showLogoutDialog() {
        new MaterialAlertDialogBuilder(this)
                .setTitle("Keluar dari Akun?")
                .setMessage("Apakah Anda yakin ingin keluar (logout) dari aplikasi Gatra Teknika?")
                .setNegativeButton("Batal", null)
                .setPositiveButton("Ya, Keluar", (dialog, which) -> performFullLogout(null))
                .show();
    }

    private void performFullLogout(String messageForLoginScreen) {
        showLoadingOverlay("Keluar dari akun...");
        String currentCookie = CookieManager.getInstance().getCookie(AuthClient.BASE_URL);
        sessionStore.clear();

        CookieManager cm = CookieManager.getInstance();
        cm.removeAllCookies(null);
        cm.flush();
        webView.clearCache(true);
        webView.clearHistory();

        executor.execute(() -> {
            AuthClient.logoutServerSilent(currentCookie);
            mainHandler.post(() -> goToLogin(messageForLoginScreen));
        });
    }

    private void goToLogin(String message) {
        Intent intent = new Intent(this, LoginActivity.class);
        if (message != null && !message.isEmpty()) {
            intent.putExtra(LoginActivity.EXTRA_MESSAGE, message);
        }
        intent.setFlags(Intent.FLAG_ACTIVITY_NEW_TASK | Intent.FLAG_ACTIVITY_CLEAR_TASK);
        startActivity(intent);
        finish();
    }

    private void showLoadingOverlay(String text) {
        tvLoadingText.setText(text);
        overlayLoading.setVisibility(View.VISIBLE);
    }

    private void hideLoadingOverlay() {
        overlayLoading.setVisibility(View.GONE);
    }

    private void showError(String message) {
        tvOfflineMsg.setText(message);
        overlayError.setVisibility(View.VISIBLE);
    }

    private void hideError() {
        overlayError.setVisibility(View.GONE);
    }

    private class AndroidBridge {
        @JavascriptInterface
        public void printPage() {
            mainHandler.post(() -> {
                PrintManager printManager = (PrintManager) getSystemService(Context.PRINT_SERVICE);
                if (printManager == null) return;
                String jobName = "Gatra Teknika - " + tvToolbarTitle.getText();
                PrintDocumentAdapter adapter = webView.createPrintDocumentAdapter(jobName);
                printManager.print(jobName, adapter, new PrintAttributes.Builder().build());
            });
        }

        @JavascriptInterface
        public void onPendingPasswordChange(String newPwd) {
            pendingNewPassword = newPwd;
        }

        @JavascriptInterface
        public void onPasswordChangeConfirmed() {
            if (pendingNewPassword != null && !pendingNewPassword.isEmpty()) {
                sessionStore.updatePassword(pendingNewPassword);
                pendingNewPassword = null;
            }
        }
    }

    @Override
    protected void onPause() {
        super.onPause();
        CookieManager.getInstance().flush();
    }

    @Override
    protected void onDestroy() {
        super.onDestroy();
        executor.shutdownNow();
    }
}
