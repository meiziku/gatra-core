package id.web.gatrateknika.admin;

import android.annotation.SuppressLint;
import android.app.DownloadManager;
import android.content.Context;
import android.content.Intent;
import android.graphics.Bitmap;
import android.net.Uri;
import android.os.Bundle;
import android.os.Environment;
import android.os.Handler;
import android.os.Looper;
import android.print.PrintAttributes;
import android.print.PrintDocumentAdapter;
import android.print.PrintManager;
import android.view.View;
import android.webkit.CookieManager;
import android.webkit.JavascriptInterface;
import android.webkit.URLUtil;
import android.webkit.ValueCallback;
import android.webkit.WebChromeClient;
import android.webkit.WebResourceError;
import android.webkit.WebResourceRequest;
import android.webkit.WebSettings;
import android.webkit.WebView;
import android.webkit.WebViewClient;
import android.widget.ImageButton;
import android.widget.LinearLayout;
import android.widget.TextView;
import android.widget.Toast;

import androidx.activity.OnBackPressedCallback;
import androidx.activity.result.ActivityResultLauncher;
import androidx.activity.result.contract.ActivityResultContracts;
import androidx.appcompat.app.AppCompatActivity;
import androidx.core.view.GravityCompat;
import androidx.drawerlayout.widget.DrawerLayout;
import androidx.swiperefreshlayout.widget.SwipeRefreshLayout;

import com.google.android.material.bottomnavigation.BottomNavigationView;
import com.google.android.material.button.MaterialButton;
import com.google.android.material.dialog.MaterialAlertDialogBuilder;
import com.google.android.material.navigation.NavigationView;
import com.google.android.material.progressindicator.LinearProgressIndicator;

import java.util.concurrent.ExecutorService;
import java.util.concurrent.Executors;

/**
 * Halaman Utama Panel Admin (Gatra Admin).
 * - Navigation Drawer lengkap (seluruh 18 menu Admin) + Bottom Nav 5 akses cepat
 * - Auto re-login senyap bila sesi PHP habis (tidak pernah logout otomatis)
 * - Mendukung Upload File (impor Excel Potongan / restore backup), Download Excel/Backup, & Cetak PDF
 * - Memblokir akses ke /anggota/
 */
public class MainActivity extends AppCompatActivity {

    private SecureSessionStore sessionStore;
    private DrawerLayout drawerLayout;
    private NavigationView navigationView;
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
    private long lastBackPressMs = 0L;

    private ValueCallback<Uri[]> fileUploadCallback = null;
    private ActivityResultLauncher<Intent> fileChooserLauncher;

    @SuppressLint("SetJavaScriptEnabled")
    @Override
    protected void onCreate(Bundle savedInstanceState) {
        super.onCreate(savedInstanceState);

        sessionStore = new SecureSessionStore(this);
        if (!sessionStore.isLoggedIn()) {
            goToLogin(null);
            return;
        }

        fileChooserLauncher = registerForActivityResult(
                new ActivityResultContracts.StartActivityForResult(),
                result -> {
                    if (fileUploadCallback == null) return;
                    Uri[] results = null;
                    if (result.getResultCode() == RESULT_OK && result.getData() != null) {
                        Intent data = result.getData();
                        if (data.getClipData() != null) {
                            int count = data.getClipData().getItemCount();
                            results = new Uri[count];
                            for (int i = 0; i < count; i++) {
                                results[i] = data.getClipData().getItemAt(i).getUri();
                            }
                        } else if (data.getData() != null) {
                            results = new Uri[]{data.getData()};
                        }
                    }
                    fileUploadCallback.onReceiveValue(results);
                    fileUploadCallback = null;
                }
        );

        setContentView(R.layout.activity_main);

        drawerLayout = findViewById(R.id.drawerLayout);
        navigationView = findViewById(R.id.navigationView);
        webView = findViewById(R.id.webView);
        swipeRefresh = findViewById(R.id.swipeRefresh);
        progressBar = findViewById(R.id.progressBar);
        tvToolbarTitle = findViewById(R.id.tvToolbarTitle);
        bottomNav = findViewById(R.id.bottomNav);
        overlayLoading = findViewById(R.id.overlayLoading);
        tvLoadingText = findViewById(R.id.tvLoadingText);
        overlayError = findViewById(R.id.overlayError);
        tvOfflineMsg = findViewById(R.id.tvOfflineMsg);

        ImageButton btnMenu = findViewById(R.id.btnMenu);
        ImageButton btnRefresh = findViewById(R.id.btnRefresh);
        ImageButton btnLogout = findViewById(R.id.btnLogout);
        MaterialButton btnRetry = findViewById(R.id.btnRetry);

        // Tampilkan username admin di header drawer
        View headerView = navigationView.getHeaderView(0);
        if (headerView != null) {
            TextView tvDrawerUser = headerView.findViewById(R.id.tvDrawerUser);
            String uname = sessionStore.getUsername();
            if (tvDrawerUser != null && uname != null && !uname.isEmpty()) {
                tvDrawerUser.setText("Akun: " + uname);
            }
        }

        setupWebView();
        setupDrawerNavigation();
        setupBottomNavigation();

        btnMenu.setOnClickListener(v -> drawerLayout.openDrawer(GravityCompat.START));

        swipeRefresh.setColorSchemeResources(R.color.accent, R.color.primary);
        swipeRefresh.setOnChildScrollUpCallback((parent, child) -> webView != null && webView.getScrollY() > 0);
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
                if (drawerLayout.isDrawerOpen(GravityCompat.START)) {
                    drawerLayout.closeDrawer(GravityCompat.START);
                    return;
                }
                if (webView.canGoBack()) {
                    String currentUrl = webView.getUrl();
                    if (currentUrl != null && !currentUrl.endsWith("/admin/index.php")) {
                        webView.goBack();
                        return;
                    }
                }
                long now = System.currentTimeMillis();
                if (now - lastBackPressMs < 2000L) {
                    finish();
                } else {
                    lastBackPressMs = now;
                    Toast.makeText(MainActivity.this, "Tekan sekali lagi untuk menutup Gatra Admin", Toast.LENGTH_SHORT).show();
                }
            }
        });

        // Buka halaman terakhir (atau Dashboard Admin)
        String startUrl = sessionStore.getLastUrl();
        if (startUrl == null || !startUrl.contains("/admin/")) {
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
        settings.setSupportZoom(true);
        settings.setBuiltInZoomControls(true);
        settings.setDisplayZoomControls(false);
        settings.setTextZoom(100);
        settings.setCacheMode(WebSettings.LOAD_DEFAULT);
        settings.setMixedContentMode(WebSettings.MIXED_CONTENT_NEVER_ALLOW);

        String defaultUa = settings.getUserAgentString();
        if (defaultUa != null && !defaultUa.contains("GatraAdminApp")) {
            settings.setUserAgentString(defaultUa + AuthClient.APP_USER_AGENT_SUFFIX);
        }

        webView.addJavascriptInterface(new AndroidBridge(), "AndroidBridge");

        // Dukungan unduh file (Excel .xlsx, Template, Backup .sqlite / .json)
        webView.setDownloadListener((url, userAgent, contentDisposition, mimeType, contentLength) -> {
            try {
                DownloadManager.Request req = new DownloadManager.Request(Uri.parse(url));
                String cookies = CookieManager.getInstance().getCookie(url);
                if (cookies != null && !cookies.isEmpty()) {
                    req.addRequestHeader("Cookie", cookies);
                }
                req.addRequestHeader("User-Agent", userAgent);
                String fileName = URLUtil.guessFileName(url, contentDisposition, mimeType);
                req.setTitle(fileName);
                req.setDescription("Mengunduh dari Gatra Admin...");
                req.setNotificationVisibility(DownloadManager.Request.VISIBILITY_VISIBLE_NOTIFY_COMPLETED);
                req.setDestinationInExternalPublicDir(Environment.DIRECTORY_DOWNLOADS, fileName);
                DownloadManager dm = (DownloadManager) getSystemService(DOWNLOAD_SERVICE);
                if (dm != null) {
                    dm.enqueue(req);
                    Toast.makeText(MainActivity.this, "Mengunduh: " + fileName, Toast.LENGTH_SHORT).show();
                }
            } catch (Exception e) {
                try {
                    startActivity(new Intent(Intent.ACTION_VIEW, Uri.parse(url)));
                } catch (Exception ignored) {
                }
            }
        });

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

            @Override
            public boolean onShowFileChooser(WebView webView, ValueCallback<Uri[]> filePathCallback, FileChooserParams fileChooserParams) {
                if (fileUploadCallback != null) {
                    fileUploadCallback.onReceiveValue(null);
                }
                fileUploadCallback = filePathCallback;
                try {
                    Intent intent = fileChooserParams.createIntent();
                    fileChooserLauncher.launch(intent);
                    return true;
                } catch (Exception e) {
                    fileUploadCallback = null;
                    Toast.makeText(MainActivity.this, "Gagal membuka pemilih file.", Toast.LENGTH_SHORT).show();
                    return false;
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

                String host = uri.getHost() != null ? uri.getHost().toLowerCase() : "";
                if (!host.endsWith("gatrateknika.web.id")) {
                    try {
                        startActivity(new Intent(Intent.ACTION_VIEW, uri));
                    } catch (Exception ignored) {
                    }
                    return true;
                }

                if (lower.contains("logout.php")) {
                    showLogoutDialog();
                    return true;
                }

                if (lower.contains("/anggota/") || lower.endsWith("/anggota")) {
                    Toast.makeText(MainActivity.this, "Halaman Anggota dibuka melalui aplikasi Gatra Teknika.", Toast.LENGTH_SHORT).show();
                    view.loadUrl(AuthClient.URL_DASHBOARD);
                    return true;
                }

                if (lower.contains("login.php")) {
                    triggerSilentReLogin(pendingTargetUrl);
                    return true;
                }

                if (lower.contains("/admin/") && !lower.contains("export=") && !lower.contains("download_")) {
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
                if (lower.contains("/anggota/")) {
                    view.stopLoading();
                    view.loadUrl(AuthClient.URL_DASHBOARD);
                    return;
                }
                if (lower.contains("/admin/")) {
                    pendingTargetUrl = url;
                    sessionStore.saveLastUrl(url);
                    syncNavHighlightForUrl(url);
                }
            }

            @Override
            public void onPageCommitVisible(WebView view, String url) {
                super.onPageCommitVisible(view, url);
                AdminMobileCssInjector.inject(view);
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

                AdminMobileCssInjector.inject(view);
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
        });
    }

    private void setupDrawerNavigation() {
        navigationView.setNavigationItemSelectedListener(item -> {
            drawerLayout.closeDrawer(GravityCompat.START);
            int id = item.getItemId();
            String url = null;
            if (id == R.id.dnav_dashboard) url = AuthClient.URL_DASHBOARD;
            else if (id == R.id.dnav_anggota) url = AuthClient.URL_ANGGOTA;
            else if (id == R.id.dnav_simpanan) url = AuthClient.URL_SIMPANAN;
            else if (id == R.id.dnav_pendidikan) url = AuthClient.URL_PENDIDIKAN;
            else if (id == R.id.dnav_pinjaman) url = AuthClient.URL_PINJAMAN;
            else if (id == R.id.dnav_angsuran) url = AuthClient.URL_ANGSURAN;
            else if (id == R.id.dnav_kas_sp) url = AuthClient.URL_KAS_SP;
            else if (id == R.id.dnav_potongan) url = AuthClient.URL_POTONGAN;
            else if (id == R.id.dnav_kas_umum) url = AuthClient.URL_KAS_UMUM;
            else if (id == R.id.dnav_kas_bank) url = AuthClient.URL_KAS_BANK;
            else if (id == R.id.dnav_kas_toko) url = AuthClient.URL_KAS_TOKO;
            else if (id == R.id.dnav_lap_wajib) url = AuthClient.URL_LAP_WAJIB;
            else if (id == R.id.dnav_lap_manasuka) url = AuthClient.URL_LAP_MANASUKA;
            else if (id == R.id.dnav_lap_lhu) url = AuthClient.URL_LAP_LHU;
            else if (id == R.id.dnav_lap_neraca) url = AuthClient.URL_LAP_NERACA;
            else if (id == R.id.dnav_lap_shu) url = AuthClient.URL_LAP_SHU;
            else if (id == R.id.dnav_lap_ekuitas) url = AuthClient.URL_LAP_EKUITAS;
            else if (id == R.id.dnav_pengaturan) url = AuthClient.URL_PENGATURAN;

            if (url != null) {
                navigateAdminTo(url);
                return true;
            }
            return false;
        });
    }

    private void setupBottomNavigation() {
        bottomNav.setOnItemSelectedListener(item -> {
            if (isProgrammaticNavSelection) return true;
            int id = item.getItemId();
            if (id == R.id.bnav_menu) {
                drawerLayout.openDrawer(GravityCompat.START);
                return false;
            }
            String url = null;
            if (id == R.id.bnav_dashboard) url = AuthClient.URL_DASHBOARD;
            else if (id == R.id.bnav_kas_sp) url = AuthClient.URL_KAS_SP;
            else if (id == R.id.bnav_kas_umum) url = AuthClient.URL_KAS_UMUM;
            else if (id == R.id.bnav_laporan) url = AuthClient.URL_LAP_NERACA;

            if (url != null) {
                navigateAdminTo(url);
                return true;
            }
            return false;
        });
    }

    private void navigateAdminTo(String url) {
        hideError();
        pendingTargetUrl = url;
        sessionStore.saveLastUrl(url);
        syncNavHighlightForUrl(url);
        webView.loadUrl(url);
    }

    private void syncNavHighlightForUrl(String url) {
        if (url == null) return;
        String lower = url.toLowerCase();
        String title = "Dashboard";
        int bottomId = R.id.bnav_dashboard;
        int drawerId = R.id.dnav_dashboard;

        if (lower.contains("anggota.php")) {
            title = "Data Anggota"; drawerId = R.id.dnav_anggota; bottomId = R.id.bnav_menu;
        } else if (lower.contains("simpanan_pendidikan.php")) {
            title = "Simpanan Pendidikan"; drawerId = R.id.dnav_pendidikan; bottomId = R.id.bnav_kas_sp;
        } else if (lower.contains("simpanan.php")) {
            title = "Simpanan Anggota"; drawerId = R.id.dnav_simpanan; bottomId = R.id.bnav_kas_sp;
        } else if (lower.contains("pinjaman.php")) {
            title = "Pinjaman Anggota"; drawerId = R.id.dnav_pinjaman; bottomId = R.id.bnav_kas_sp;
        } else if (lower.contains("angsuran.php")) {
            title = "Bayar Angsuran"; drawerId = R.id.dnav_angsuran; bottomId = R.id.bnav_kas_sp;
        } else if (lower.contains("laporan_kas_sp.php")) {
            title = "Laporan Kas SP"; drawerId = R.id.dnav_kas_sp; bottomId = R.id.bnav_kas_sp;
        } else if (lower.contains("potongan.php")) {
            title = "Potongan Gaji & TPP"; drawerId = R.id.dnav_potongan; bottomId = R.id.bnav_kas_sp;
        } else if (lower.contains("kas_umum.php")) {
            title = "Kas Umum"; drawerId = R.id.dnav_kas_umum; bottomId = R.id.bnav_kas_umum;
        } else if (lower.contains("kas_bank.php")) {
            title = "Kas Bank"; drawerId = R.id.dnav_kas_bank; bottomId = R.id.bnav_kas_umum;
        } else if (lower.contains("kas_toko.php")) {
            title = "Kas Toko"; drawerId = R.id.dnav_kas_toko; bottomId = R.id.bnav_kas_umum;
        } else if (lower.contains("laporan.php")) {
            bottomId = R.id.bnav_laporan;
            if (lower.contains("simpanan_manasuka")) { title = "Simpanan Manasuka"; drawerId = R.id.dnav_lap_manasuka; }
            else if (lower.contains("laporan_hasil_usaha")) { title = "Laporan Hasil Usaha"; drawerId = R.id.dnav_lap_lhu; }
            else if (lower.contains("neraca")) { title = "Neraca"; drawerId = R.id.dnav_lap_neraca; }
            else if (lower.contains("rekap_shu")) { title = "Rekap SHU"; drawerId = R.id.dnav_lap_shu; }
            else if (lower.contains("pembagian_shu")) { title = "Perubahan Ekuitas"; drawerId = R.id.dnav_lap_ekuitas; }
            else { title = "Simpanan Wajib"; drawerId = R.id.dnav_lap_wajib; }
        } else if (lower.contains("pengaturan.php")) {
            title = "Pengaturan"; drawerId = R.id.dnav_pengaturan; bottomId = R.id.bnav_menu;
        }

        tvToolbarTitle.setText(title);
        navigationView.setCheckedItem(drawerId);
        if (bottomNav.getSelectedItemId() != bottomId) {
            isProgrammaticNavSelection = true;
            bottomNav.setSelectedItemId(bottomId);
            isProgrammaticNavSelection = false;
        }
    }

    private void triggerSilentReLogin(String targetUrlAfterLogin) {
        if (isReAuthenticating) return;
        String username = sessionStore.getUsername();
        String password = sessionStore.getPassword();
        if (username == null || password == null) {
            performFullLogout("Sesi admin perlu dimuat ulang. Silakan masuk kembali.");
            return;
        }

        isReAuthenticating = true;
        showLoadingOverlay("Memperbarui sesi admin secara otomatis...");

        final String destination = (targetUrlAfterLogin != null && targetUrlAfterLogin.contains("/admin/"))
                ? targetUrlAfterLogin
                : AuthClient.URL_DASHBOARD;

        executor.execute(() -> {
            AuthClient.Result res = AuthClient.loginAdmin(username, password);
            mainHandler.post(() -> {
                isReAuthenticating = false;
                if (res.status == AuthClient.Status.SUCCESS) {
                    AuthClient.syncCookiesToWebView(res.setCookieHeaders);
                    hideError();
                    webView.loadUrl(destination);
                } else if (res.status == AuthClient.Status.NETWORK_ERROR) {
                    hideLoadingOverlay();
                    showError(res.message);
                } else {
                    performFullLogout("Kata sandi berubah atau akses admin diperbarui. Silakan masuk kembali.");
                }
            });
        });
    }

    private void showLogoutDialog() {
        new MaterialAlertDialogBuilder(this)
                .setTitle("Keluar dari Gatra Admin?")
                .setMessage("Apakah Anda yakin ingin keluar (logout) dari panel Admin Gatra Teknika?")
                .setNegativeButton("Batal", null)
                .setPositiveButton("Ya, Keluar", (dialog, which) -> performFullLogout(null))
                .show();
    }

    private void performFullLogout(String messageForLoginScreen) {
        showLoadingOverlay("Keluar dari sesi admin...");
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
                String jobName = "Gatra Admin - " + tvToolbarTitle.getText();
                PrintDocumentAdapter adapter = webView.createPrintDocumentAdapter(jobName);
                printManager.print(jobName, adapter, new PrintAttributes.Builder().build());
            });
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
