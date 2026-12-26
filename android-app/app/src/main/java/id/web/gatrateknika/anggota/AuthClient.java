package id.web.gatrateknika.anggota;

import android.text.Html;
import android.webkit.CookieManager;

import java.io.BufferedReader;
import java.io.InputStream;
import java.io.InputStreamReader;
import java.io.OutputStream;
import java.net.HttpURLConnection;
import java.net.URL;
import java.net.URLEncoder;
import java.nio.charset.StandardCharsets;
import java.util.ArrayList;
import java.util.LinkedHashMap;
import java.util.List;
import java.util.Map;
import java.util.regex.Matcher;
import java.util.regex.Pattern;

/**
 * Klien autentikasi HTTPS ke https://gatrateknika.web.id/login.php.
 * Memastikan HANYA akun dengan role 'anggota' yang dapat masuk ke aplikasi Android.
 * Akun admin/pengurus otomatis diblokir dan sesi servernya langsung ditutup.
 */
public final class AuthClient {

    public static final String BASE_URL = "https://gatrateknika.web.id";
    public static final String URL_LOGIN = BASE_URL + "/login.php";
    public static final String URL_LOGOUT = BASE_URL + "/logout.php";
    public static final String URL_DASHBOARD = BASE_URL + "/anggota/index.php";
    public static final String URL_SIMPANAN = BASE_URL + "/anggota/simpanan.php";
    public static final String URL_PENDIDIKAN = BASE_URL + "/anggota/simpanan_pendidikan.php";
    public static final String URL_PINJAMAN = BASE_URL + "/anggota/pinjaman.php";
    public static final String URL_PROFIL = BASE_URL + "/anggota/profil.php";

    public static final String APP_USER_AGENT_SUFFIX = " GatraTeknikaApp/1.0";
    private static final String HTTP_USER_AGENT = "Mozilla/5.0 (Linux; Android 13) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Mobile Safari/537.36" + APP_USER_AGENT_SUFFIX;

    public enum Status {
        SUCCESS,
        ADMIN_BLOCKED,
        INVALID_CREDENTIALS,
        NETWORK_ERROR
    }

    public static final class Result {
        public final Status status;
        public final String message;
        public final List<String> setCookieHeaders;

        public Result(Status status, String message, List<String> setCookieHeaders) {
            this.status = status;
            this.message = message;
            this.setCookieHeaders = setCookieHeaders;
        }
    }

    private static final Pattern CSRF_PATTERN_1 = Pattern.compile(
            "<input[^>]*name=[\"']_csrf_token[\"'][^>]*value=[\"']([^\"']+)[\"']",
            Pattern.CASE_INSENSITIVE
    );
    private static final Pattern CSRF_PATTERN_2 = Pattern.compile(
            "<input[^>]*value=[\"']([^\"']+)[\"'][^>]*name=[\"']_csrf_token[\"']",
            Pattern.CASE_INSENSITIVE
    );
    private static final Pattern ALERT_PATTERN = Pattern.compile(
            "<div[^>]*class=[\"'][^\"']*alert-content[^\"']*[\"'][^>]*>(.*?)</div>",
            Pattern.CASE_INSENSITIVE | Pattern.DOTALL
    );

    public static Result loginAnggota(String username, String password) {
        try {
            Map<String, String> cookieMap = new LinkedHashMap<>();
            List<String> rawSetCookies = new ArrayList<>();

            // Step 1: GET /login.php untuk ambil PHPSESSID & CSRF token fresh
            HttpURLConnection getConn = openConn(URL_LOGIN, "GET", null);
            getConn.setInstanceFollowRedirects(true);
            int getCode = getConn.getResponseCode();
            collectCookies(getConn, cookieMap, rawSetCookies);
            String loginHtml = readBody(getConn, getCode >= 400);
            getConn.disconnect();

            if (getCode >= 500) {
                return new Result(Status.NETWORK_ERROR, "Server sedang mengalami gangguan (HTTP " + getCode + ").", null);
            }

            String csrfToken = extractCsrf(loginHtml);

            // Step 2: POST /login.php tanpa auto-redirect agar bisa deteksi /anggota/ vs /admin/
            StringBuilder formBody = new StringBuilder();
            if (csrfToken != null && !csrfToken.isEmpty()) {
                formBody.append("_csrf_token=").append(URLEncoder.encode(csrfToken, "UTF-8")).append("&");
            }
            formBody.append("username=").append(URLEncoder.encode(username, "UTF-8"))
                    .append("&password=").append(URLEncoder.encode(password, "UTF-8"));
            byte[] postBytes = formBody.toString().getBytes(StandardCharsets.UTF_8);

            HttpURLConnection postConn = openConn(URL_LOGIN, "POST", buildCookieHeader(cookieMap));
            postConn.setInstanceFollowRedirects(false);
            postConn.setDoOutput(true);
            postConn.setRequestProperty("Content-Type", "application/x-www-form-urlencoded; charset=UTF-8");
            postConn.setRequestProperty("Origin", BASE_URL);
            postConn.setRequestProperty("Referer", URL_LOGIN);
            postConn.setFixedLengthStreamingMode(postBytes.length);

            try (OutputStream os = postConn.getOutputStream()) {
                os.write(postBytes);
            }

            int postCode = postConn.getResponseCode();
            collectCookies(postConn, cookieMap, rawSetCookies);
            String location = postConn.getHeaderField("Location");
            String postHtml = (postCode == 200) ? readBody(postConn, false) : "";
            postConn.disconnect();

            if (postCode >= 300 && postCode < 400 && location != null) {
                String locLower = location.toLowerCase();
                if (locLower.contains("/admin")) {
                    // Blokir akun admin/pengurus & hancurkan sesi servernya
                    logoutServerSilent(buildCookieHeader(cookieMap));
                    return new Result(
                            Status.ADMIN_BLOCKED,
                            "Aplikasi ini khusus untuk Anggota Koperasi. Akun Admin/Pengurus silakan masuk melalui browser.",
                            null
                    );
                }
                if (locLower.contains("/anggota")) {
                    // Susun daftar Set-Cookie final untuk disinkronkan ke WebView CookieManager
                    List<String> finalCookies = new ArrayList<>();
                    for (Map.Entry<String, String> entry : cookieMap.entrySet()) {
                        finalCookies.add(entry.getKey() + "=" + entry.getValue() + "; Path=/; Secure; HttpOnly");
                    }
                    return new Result(Status.SUCCESS, "Login berhasil.", finalCookies);
                }
            }

            // Gagal login (HTTP 200 kembali ke form login)
            String serverErr = extractAlertMessage(postHtml);
            if (serverErr == null || serverErr.isEmpty()) {
                serverErr = "Username atau kata sandi tidak cocok. Silakan coba lagi.";
            }
            return new Result(Status.INVALID_CREDENTIALS, serverErr, null);

        } catch (Exception e) {
            return new Result(
                    Status.NETWORK_ERROR,
                    "Gagal terhubung ke server gatrateknika.web.id. Periksa koneksi internet Anda.",
                    null
            );
        }
    }

    public static void syncCookiesToWebView(List<String> cookies) {
        if (cookies == null || cookies.isEmpty()) return;
        CookieManager cm = CookieManager.getInstance();
        cm.setAcceptCookie(true);
        for (String c : cookies) {
            cm.setCookie(BASE_URL, c);
        }
        cm.flush();
    }

    public static void logoutServerSilent(String cookieHeader) {
        try {
            HttpURLConnection conn = openConn(URL_LOGOUT, "GET", cookieHeader);
            conn.setInstanceFollowRedirects(false);
            conn.getResponseCode();
            conn.disconnect();
        } catch (Exception ignored) {
        }
    }

    private static HttpURLConnection openConn(String urlStr, String method, String cookieHeader) throws Exception {
        URL url = new URL(urlStr);
        HttpURLConnection conn = (HttpURLConnection) url.openConnection();
        conn.setRequestMethod(method);
        conn.setConnectTimeout(15000);
        conn.setReadTimeout(20000);
        conn.setRequestProperty("User-Agent", HTTP_USER_AGENT);
        conn.setRequestProperty("Accept", "text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8");
        conn.setRequestProperty("Accept-Language", "id-ID,id;q=0.9,en;q=0.8");
        if (cookieHeader != null && !cookieHeader.isEmpty()) {
            conn.setRequestProperty("Cookie", cookieHeader);
        }
        return conn;
    }

    private static void collectCookies(HttpURLConnection conn, Map<String, String> cookieMap, List<String> rawList) {
        Map<String, List<String>> headers = conn.getHeaderFields();
        if (headers == null) return;
        for (Map.Entry<String, List<String>> entry : headers.entrySet()) {
            if (entry.getKey() != null && entry.getKey().equalsIgnoreCase("Set-Cookie")) {
                for (String headerVal : entry.getValue()) {
                    if (headerVal == null) continue;
                    rawList.add(headerVal);
                    String firstPart = headerVal.split(";", 2)[0].trim();
                    int eq = firstPart.indexOf('=');
                    if (eq > 0) {
                        String k = firstPart.substring(0, eq).trim();
                        String v = firstPart.substring(eq + 1).trim();
                        cookieMap.put(k, v);
                    }
                }
            }
        }
    }

    private static String buildCookieHeader(Map<String, String> cookieMap) {
        StringBuilder sb = new StringBuilder();
        for (Map.Entry<String, String> e : cookieMap.entrySet()) {
            if (sb.length() > 0) sb.append("; ");
            sb.append(e.getKey()).append("=").append(e.getValue());
        }
        return sb.toString();
    }

    private static String readBody(HttpURLConnection conn, boolean isError) {
        try (InputStream is = isError ? conn.getErrorStream() : conn.getInputStream()) {
            if (is == null) return "";
            BufferedReader br = new BufferedReader(new InputStreamReader(is, StandardCharsets.UTF_8));
            StringBuilder sb = new StringBuilder();
            String line;
            while ((line = br.readLine()) != null) {
                sb.append(line).append('\n');
            }
            return sb.toString();
        } catch (Exception e) {
            return "";
        }
    }

    private static String extractCsrf(String html) {
        if (html == null) return null;
        Matcher m1 = CSRF_PATTERN_1.matcher(html);
        if (m1.find()) return m1.group(1);
        Matcher m2 = CSRF_PATTERN_2.matcher(html);
        if (m2.find()) return m2.group(1);
        return null;
    }

    private static String extractAlertMessage(String html) {
        if (html == null) return null;
        Matcher m = ALERT_PATTERN.matcher(html);
        if (m.find()) {
            String raw = m.group(1);
            if (raw != null) {
                return Html.fromHtml(raw, Html.FROM_HTML_MODE_LEGACY).toString().trim();
            }
        }
        return null;
    }
}
