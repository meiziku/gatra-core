package id.web.gatrateknika.admin;

import android.webkit.WebView;

/**
 * Menyuntikkan CSS mobile responsif khusus Panel Admin Android + bridge cetak
 * agar seluruh halaman Admin (Dashboard, Kas SP, Potongan, Buku Kas, Laporan, Neraca, Pengaturan)
 * tampil rapi, nyaman disentuh, dan bebas terpotong di layar HP.
 */
public final class AdminMobileCssInjector {

    private static final String ADMIN_MOBILE_CSS =
            "body.android-admin-app .sidebar, body.android-admin-app .sidebar-overlay, body.android-admin-app .top-navbar { display: none !important; }" +
            "body.android-admin-app .main-wrapper { margin-left: 0 !important; width: 100% !important; min-height: 100vh !important; }" +
            "body.android-admin-app .content-body { padding: 10px 10px 24px 10px !important; max-width: 100vw !important; overflow-x: hidden !important; box-sizing: border-box !important; }" +
            "body.android-admin-app * { -webkit-tap-highlight-color: rgba(5, 150, 105, 0.14); }" +
            "body.android-admin-app .card { border-radius: 12px !important; margin-bottom: 10px !important; }" +
            "body.android-admin-app .card-header { padding: 10px 12px !important; gap: 8px !important; flex-wrap: wrap !important; }" +
            "body.android-admin-app .card-header h3 { font-size: 0.92rem !important; }" +
            "body.android-admin-app .card-body { padding: 10px 12px !important; }" +
            "body.android-admin-app .stats-row-3, body.android-admin-app .stats-row-4, body.android-admin-app .stats-row-5, body.android-admin-app .stats-grid { display: grid !important; grid-template-columns: repeat(2, minmax(0, 1fr)) !important; gap: 8px !important; margin-bottom: 10px !important; }" +
            "body.android-admin-app .stats-row-3 > .stat-card:last-child, body.android-admin-app .stats-row-5 > .stat-card:last-child { grid-column: 1 / -1 !important; }" +
            "body.android-admin-app .stat-card { padding: 10px 11px !important; }" +
            "body.android-admin-app .stat-title { font-size: 0.68rem !important; }" +
            "body.android-admin-app .stat-value { font-size: 0.96rem !important; font-family: 'Plus Jakarta Sans', -apple-system, sans-serif !important; letter-spacing: -0.02em !important; }" +
            "body.android-admin-app .stat-hint { font-size: 0.64rem !important; display: block !important; }" +
            "body.android-admin-app .stat-icon { display: none !important; }" +
            "body.android-admin-app .dash-grid-2, body.android-admin-app .dash-grid-3, body.android-admin-app .neraca-grid-2, body.android-admin-app .shu-stats-grid-3 { display: grid !important; grid-template-columns: 1fr !important; gap: 10px !important; }" +
            "body.android-admin-app .pot-header-bar { flex-direction: column !important; align-items: stretch !important; padding: 10px 12px !important; gap: 10px !important; flex-wrap: wrap !important; }" +
            "body.android-admin-app .pot-header-bar > form { margin-left: 0 !important; width: 100% !important; }" +
            "body.android-admin-app .pot-header-actions { gap: 6px !important; flex-wrap: wrap !important; }" +
            "body.android-admin-app .pot-header-actions input.form-control { width: 100% !important; flex: 1 1 100% !important; height: 36px !important; font-size: 14px !important; }" +
            "body.android-admin-app .pot-header-actions .btn { padding: 6px 10px !important; font-size: 0.76rem !important; min-height: 34px !important; }" +
            "body.android-admin-app .pot-filter-grid, body.android-admin-app .pot-filter-grid.cols-4 { grid-template-columns: repeat(2, minmax(0, 1fr)) !important; gap: 8px !important; width: 100% !important; }" +
            "body.android-admin-app .pot-pill-grid-6 { grid-template-columns: repeat(6, minmax(0, 1fr)) !important; gap: 3px !important; }" +
            "body.android-admin-app .pot-pill-btn { min-width: 0 !important; padding: 0 5px !important; height: 28px !important; font-size: 0.72rem !important; }" +
            "body.android-admin-app .table-freeze-container { max-height: none !important; height: auto !important; min-height: 0 !important; overflow-y: visible !important; overflow-x: auto !important; -webkit-overflow-scrolling: touch !important; }" +
            "body.android-admin-app .table-responsive { overflow-x: auto !important; -webkit-overflow-scrolling: touch !important; max-width: 100% !important; }" +
            "body.android-admin-app .table th, body.android-admin-app .table td { padding: 6px 6px !important; font-size: 0.74rem !important; }" +
            "body.android-admin-app .table td.table-amount { font-size: 0.74rem !important; font-family: 'Plus Jakarta Sans', -apple-system, sans-serif !important; font-variant-numeric: tabular-nums !important; letter-spacing: -0.02em !important; }" +
            "body.android-admin-app .modal-overlay, body.android-admin-app .modal { padding: 8px !important; }" +
            "body.android-admin-app .modal-card, body.android-admin-app .modal-dialog { width: 96vw !important; max-width: 96vw !important; max-height: 90vh !important; border-radius: 14px !important; }" +
            "body.android-admin-app .modal-header { padding: 12px 14px !important; }" +
            "body.android-admin-app .modal-body { padding: 12px 14px !important; max-height: 72vh !important; }" +
            "body.android-admin-app .modal-footer { padding: 10px 14px !important; }" +
            "body.android-admin-app .form-row, body.android-admin-app .modal-grid-2-fixed { display: grid !important; grid-template-columns: 1fr !important; gap: 6px !important; }" +
            "body.android-admin-app .form-control, body.android-admin-app .form-select, body.android-admin-app input[type='text'], body.android-admin-app input[type='number'], body.android-admin-app input[type='date'], body.android-admin-app input[type='password'], body.android-admin-app select, body.android-admin-app textarea { font-size: 16px !important; }" +
            "body.android-admin-app .excel-filter-popover { max-width: 92vw !important; }";

    public static void inject(WebView webView) {
        if (webView == null) return;
        String escapedCss = ADMIN_MOBILE_CSS.replace("\\", "\\\\").replace("'", "\\'");
        String js = "(function(){" +
                "try{" +
                "if(document.body){ document.body.classList.add('android-admin-app'); }" +
                "if(!document.getElementById('gatra-android-admin-css')){" +
                "  var st=document.createElement('style');" +
                "  st.id='gatra-android-admin-css';" +
                "  st.type='text/css';" +
                "  st.appendChild(document.createTextNode('" + escapedCss + "'));" +
                "  (document.head||document.documentElement).appendChild(st);" +
                "}" +
                "window.print = function(){ if(window.AndroidBridge && AndroidBridge.printPage){ AndroidBridge.printPage(); } };" +
                "}catch(e){}" +
                "})();";
        webView.evaluateJavascript(js, null);
    }
}
