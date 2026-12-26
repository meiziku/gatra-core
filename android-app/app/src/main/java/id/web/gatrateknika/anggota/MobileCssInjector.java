package id.web.gatrateknika.anggota;

import android.webkit.WebView;

/**
 * Menyuntikkan CSS mobile responsif khusus layar Android + bridge cetak + sinkronisasi ubah password
 * agar seluruh halaman anggota (baik versi live saat ini maupun versi terbaru) tampil rapi seperti aplikasi native.
 */
public final class MobileCssInjector {

    private static final String MOBILE_CSS =
            "body.android-app .sidebar, body.android-app .sidebar-overlay, body.android-app .top-navbar { display: none !important; }" +
            "body.android-app .main-wrapper { margin-left: 0 !important; width: 100% !important; min-height: 100vh !important; }" +
            "body.android-app .content-body { padding: 12px 12px 24px 12px !important; max-width: 100vw !important; overflow-x: hidden !important; box-sizing: border-box !important; }" +
            "body.android-app * { -webkit-tap-highlight-color: rgba(5, 150, 105, 0.14); }" +
            "body.android-app .card { border-radius: 12px !important; margin-bottom: 12px !important; }" +
            "body.android-app .card-header { padding: 12px 14px !important; gap: 8px !important; flex-wrap: wrap !important; }" +
            "body.android-app .card-header h3 { font-size: 0.94rem !important; }" +
            "body.android-app .card-body { padding: 12px 14px !important; }" +
            "body.android-app .member-hero-grid, body.android-app .member-split-2 { display: grid !important; grid-template-columns: 1fr !important; gap: 12px !important; margin-bottom: 12px !important; }" +
            "body.android-app .member-card-gold { padding: 18px !important; border-radius: 14px !important; }" +
            "body.android-app .stats-row-3, body.android-app .stats-row-4, body.android-app .stats-grid { display: grid !important; grid-template-columns: repeat(2, minmax(0, 1fr)) !important; gap: 8px !important; margin-bottom: 12px !important; }" +
            "body.android-app .stats-row-3 > .stat-card:last-child { grid-column: 1 / -1 !important; }" +
            "body.android-app .stats-row-3 .stat-card, body.android-app .stats-row-4 .stat-card, body.android-app .stats-grid .stat-card { padding: 10px 12px !important; }" +
            "body.android-app .stats-row-3 .stat-title, body.android-app .stats-row-4 .stat-title, body.android-app .stats-grid .stat-title { font-size: 0.7rem !important; }" +
            "body.android-app .stats-row-3 .stat-value, body.android-app .stats-row-4 .stat-value, body.android-app .stats-grid .stat-value { font-size: 0.98rem !important; }" +
            "body.android-app .stats-row-3 .stat-hint, body.android-app .stats-row-4 .stat-hint { display: block !important; font-size: 0.66rem !important; }" +
            "body.android-app .member-shu-grid { display: grid !important; grid-template-columns: repeat(2, minmax(0, 1fr)) !important; gap: 8px !important; }" +
            "body.android-app .member-shu-box.primary { grid-column: 1 / -1 !important; }" +
            "body.android-app .member-shu-box { padding: 10px 12px !important; }" +
            "body.android-app .member-shu-val { font-size: 0.98rem !important; }" +
            "body.android-app .member-table-wrap, body.android-app .table-responsive { overflow-x: auto !important; -webkit-overflow-scrolling: touch !important; padding: 8px 10px !important; max-width: 100% !important; }" +
            "body.android-app .member-compact-table { font-size: 0.74rem !important; }" +
            "body.android-app .member-compact-table th, body.android-app .member-compact-table td { padding: 5px 7px !important; }" +
            "body.android-app .member-collapse-toggle { padding: 10px 12px !important; font-size: 0.78rem !important; flex-wrap: wrap !important; }" +
            "body.android-app .form-control, body.android-app input, body.android-app select, body.android-app textarea { font-size: 16px !important; }" +
            "body.android-app .btn { min-height: 36px; }";

    public static void inject(WebView webView) {
        if (webView == null) return;
        String escapedCss = MOBILE_CSS.replace("\\", "\\\\").replace("'", "\\'");
        String js = "(function(){" +
                "try{" +
                "if(document.body){ document.body.classList.add('android-app'); }" +
                "if(!document.getElementById('gatra-android-mobile-css')){" +
                "  var st=document.createElement('style');" +
                "  st.id='gatra-android-mobile-css';" +
                "  st.type='text/css';" +
                "  st.appendChild(document.createTextNode('" + escapedCss + "'));" +
                "  (document.head||document.documentElement).appendChild(st);" +
                "}" +
                "window.print = function(){ if(window.AndroidBridge && AndroidBridge.printPage){ AndroidBridge.printPage(); } };" +
                // Deteksi form ubah password di profil.php agar sesi auto-login ikut terupdate
                "var pwdForms = document.querySelectorAll('form');" +
                "pwdForms.forEach(function(f){" +
                "  var act = f.querySelector('input[name=\"action\"][value=\"ubah_password\"]');" +
                "  if(act && !f.dataset.gatraHooked){" +
                "    f.dataset.gatraHooked='1';" +
                "    f.addEventListener('submit', function(){" +
                "      var np = f.querySelector('input[name=\"password_baru\"]');" +
                "      var kp = f.querySelector('input[name=\"password_konfirmasi\"]');" +
                "      if(np && kp && np.value && np.value === kp.value && np.value.length >= 6 && window.AndroidBridge){" +
                "        AndroidBridge.onPendingPasswordChange(np.value);" +
                "      }" +
                "    });" +
                "  }" +
                "});" +
                // Konfirmasi jika alert-success setelah ubah password muncul
                "var okAlert = document.querySelector('.alert-success');" +
                "if(okAlert && okAlert.textContent && okAlert.textContent.toLowerCase().indexOf('password') !== -1 && window.AndroidBridge){" +
                "  AndroidBridge.onPasswordChangeConfirmed();" +
                "}" +
                "}catch(e){}" +
                "})();";
        webView.evaluateJavascript(js, null);
    }
}
