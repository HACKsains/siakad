<?php
// ==============================================================================
// GUARDIAN DOME — LAYER PERLINDUNGAN (Bypass otomatis untuk CLI, API & Webhook)
// ==============================================================================
$__siakadScript = str_replace('\\', '/', (string)($_SERVER['SCRIPT_NAME'] ?? $_SERVER['PHP_SELF'] ?? ''));
$__isApiOrWorker = (strpos($__siakadScript, '/api/') !== false || strpos($__siakadScript, '/workers/') !== false);
if (php_sapi_name() !== 'cli' && !$__isApiOrWorker && (!defined('ILMUNA_SKIP_GD_WAF_INTERSTITIAL') || !ILMUNA_SKIP_GD_WAF_INTERSTITIAL)) {
    $gd_waf_candidates = [
        '/home/uofruaju/guardian-dome/guardian-dome-waf.php',
        'C:/laragon/Guardian Dome/guardian-dome-waf.php',
        'C:/laragon/guardian-dome/guardian-dome-waf.php',
        dirname(dirname(__DIR__)) . '/Guardian Dome/guardian-dome-waf.php',
    ];
    foreach ($gd_waf_candidates as $gd_waf) {
        if ($gd_waf && file_exists($gd_waf)) {
            require_once $gd_waf;
            break;
        }
    }
}

/**
 * ==============================================================================
 * ILMUNA SIAKAD — SENTRALISASI KONFIGURASI SISTEM (SINGLE SOURCE OF TRUTH)
 * ==============================================================================
 * Database Mandiri : uofruaju_siakad_ilmuna (MySQL InnoDB, utf8mb4)
 * Tema Resmi       : 100% Identik Ilmuna Learn — Lumina Gold & Nusantara Touch
 * Integrasi        : Margo One SSO + Ilmuna Learn LMS (Signed HMAC-SHA256 API)
 * ==============================================================================
 */

date_default_timezone_set('Asia/Jakarta');

// PHP 7.4+ polyfills
if (!function_exists('str_starts_with')) {
    function str_starts_with($haystack, $needle) {
        return (string)$needle !== '' && strncmp((string)$haystack, (string)$needle, strlen((string)$needle)) === 0;
    }
}
if (!function_exists('str_ends_with')) {
    function str_ends_with($haystack, $needle) {
        $n = (string)$needle;
        return $n === '' || substr((string)$haystack, -strlen($n)) === $n;
    }
}
if (!function_exists('str_contains')) {
    function str_contains($haystack, $needle) {
        return (string)$needle !== '' && strpos((string)$haystack, (string)$needle) !== false;
    }
}

// Session bootstrap aman (terisolasi dari session Learn & SSO dengan nama cookie khusus)
if (!$__isApiOrWorker && session_status() === PHP_SESSION_NONE && !headers_sent() && php_sapi_name() !== 'cli') {
    $isHttpsSess = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
        || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
    session_name('ILMUNA_SIAKAD_SID');
    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => $isHttpsSess,
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

// Izinkan Kamera (QR Kiosk), Geolocation (GPS) & WebUSB (ACS ACR122U RFID)
if (!headers_sent() && php_sapi_name() !== 'cli') {
    header('Permissions-Policy: geolocation=(self), camera=(self), usb=(self), microphone=()');
}

// Override lokal opsional (gitignored)
if (file_exists(__DIR__ . '/config.local.php')) {
    require_once __DIR__ . '/config.local.php';
}

// ==============================================================================
// IDENTITAS APLIKASI & AUTO-DETEKSI BASE_URL / BASE_PATH
// ==============================================================================
if (!defined('APP_NAME'))    define('APP_NAME', 'Ilmuna SIAKAD');
if (!defined('APP_TAGLINE')) define('APP_TAGLINE', 'Administrasi Akademik, Absensi Harian & Pembayaran GSM');
if (!defined('APP_VERSION')) define('APP_VERSION', '1.0.0');
if (!defined('APP_DOMAIN'))  define('APP_DOMAIN', 'siakad.ilmuna.my.id');
if (!defined('APP_KEY'))     define('APP_KEY', 'ilmuna_siakad_app_key_2026_lumina_gold');
if (!defined('BASE_PATH'))   define('BASE_PATH', __DIR__);

if (!defined('BASE_URL')) {
    if (php_sapi_name() === 'cli') {
        define('BASE_URL', 'http://localhost/siakad');
    } else {
        $isHttpsUrl = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
            || (isset($_SERVER['SERVER_PORT']) && (int)$_SERVER['SERVER_PORT'] === 443)
            || (isset($_SERVER['HTTP_X_FORWARDED_PROTO']) && strtolower((string)$_SERVER['HTTP_X_FORWARDED_PROTO']) === 'https');
        $protocol  = $isHttpsUrl ? 'https://' : 'http://';
        $host      = $_SERVER['HTTP_HOST'] ?? 'localhost';
        $scriptDir = str_replace('\\', '/', dirname($_SERVER['SCRIPT_NAME'] ?? ''));
        $basePath  = preg_replace('#/(dashboard(?:/.*)?|api(?:/.*)?|workers(?:/.*)?|includes(?:/.*)?|sdk(?:/.*)?)$#', '', $scriptDir);
        $basePath  = rtrim((string)$basePath, '/');
        if ($basePath === '.' || $basePath === './') {
            $basePath = '';
        }
        define('BASE_URL', $protocol . $host . $basePath);
    }
}

// ==============================================================================
// DATABASE MANDIRI SIAKAD (Production: uofruaju_siakad | Local Fallback: uofruaju_siakad / uofruaju_siakad_ilmuna)
// ==============================================================================
if (!defined('DB_TYPE'))    define('DB_TYPE', 'mysql');
if (!defined('DB_HOST'))    define('DB_HOST', 'localhost');
if (!defined('DB_PORT'))    define('DB_PORT', '3306');
if (!defined('DB_NAME'))    define('DB_NAME', 'uofruaju_siakad');
if (!defined('DB_USER'))    define('DB_USER', 'uofruaju_siakad');
if (!defined('DB_PASS'))    define('DB_PASS', 'Ilmuna28@');
if (!defined('DB_CHARSET')) define('DB_CHARSET', 'utf8mb4');

// ==============================================================================
// INTEGRASI ILMUNA LEARN (LMS) — SINGLE SOURCE OF TRUTH MASTER DATA & NILAI
// ==============================================================================
if (!defined('LEARN_BASE_URL')) {
    $__host = strtolower((string)($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $__isLocal = (php_sapi_name() === 'cli' || strpos($__host, 'localhost') !== false || strpos($__host, '127.0.0.1') !== false);
    define('LEARN_BASE_URL', $__isLocal ? 'http://localhost/learn' : 'https://learn.ilmuna.my.id');
}
if (!defined('LEARN_API_SYNC_URL'))     define('LEARN_API_SYNC_URL', rtrim(LEARN_BASE_URL, '/') . '/api/siakad-sync.php');
if (!defined('LEARN_SYNC_PUBLIC_KEY'))  define('LEARN_SYNC_PUBLIC_KEY', 'pk_siakad_sync_9a4f2c8e1b6d3f7a0e5c8b2d4f6a1e3c');
if (!defined('LEARN_SYNC_PRIVATE_KEY')) define('LEARN_SYNC_PRIVATE_KEY', 'sk_siakad_sync_7e2a9c4f1d8b5e3a6f0c9d2e4b7a1f8c3e6d9a2b5c8f1e4a7d0b3c6f9e2a5d8b');
if (!defined('LEARN_DB_NAME'))          define('LEARN_DB_NAME', 'uofruaju_learn_ilmuna');
if (!defined('LEARN_DB_USER'))          define('LEARN_DB_USER', 'uofruaju_Learn_Ilmuna');
if (!defined('LEARN_DB_PASS'))          define('LEARN_DB_PASS', 'Ilmuna28@');

// ==============================================================================
// INTEGRASI MARGO ONE SSO (OAUTH 2.0 + PKCE + RS256 + GLOBAL SLO)
// ==============================================================================
if (!defined('ILMUNA_SSO_ENABLED'))         define('ILMUNA_SSO_ENABLED', true);
if (!defined('ILMUNA_SSO_ENFORCED')) {
    $__ssoHost = strtolower((string)(parse_url(BASE_URL, PHP_URL_HOST) ?: 'localhost'));
    define('ILMUNA_SSO_ENFORCED', !in_array($__ssoHost, ['localhost', '127.0.0.1'], true));
}
if (!defined('ILMUNA_SSO_URL'))             define('ILMUNA_SSO_URL', 'https://margo-one.ilmuna.my.id');
if (!defined('ILMUNA_SSO_PUBLIC_KEY'))      define('ILMUNA_SSO_PUBLIC_KEY', 'pk_sso_c0d50b030150d57bdd4e03c7edb5b07c');
if (!defined('ILMUNA_SSO_PRIVATE_KEY'))     define('ILMUNA_SSO_PRIVATE_KEY', 'sk_sso_b586434283c56ef08f17593797116bf87308ae684b00fd68443965bac960a15c');
if (!defined('ILMUNA_SSO_SIG_MODE'))        define('ILMUNA_SSO_SIG_MODE', 'HMAC-SHA256');
if (!defined('ILMUNA_SSO_RSA_PRIVATE_PEM')) define('ILMUNA_SSO_RSA_PRIVATE_PEM', '');

function siakad_get_sso_config(?PDO $pdo = null): array {
    $pub  = ILMUNA_SSO_PUBLIC_KEY;
    $priv = ILMUNA_SSO_PRIVATE_KEY;
    $url  = ILMUNA_SSO_URL;
    $mode = ILMUNA_SSO_SIG_MODE;
    try {
        if ($pdo === null && function_exists('getDBConnection')) {
            $pdo = getDBConnection();
        }
        if ($pdo) {
            $dbPub  = trim((string)siakad_get_setting($pdo, 'sso_public_key', ''));
            $dbPriv = trim((string)siakad_get_setting($pdo, 'sso_private_key', ''));
            $dbUrl  = trim((string)siakad_get_setting($pdo, 'sso_url', ''));
            if ($dbPub !== '')  $pub  = $dbPub;
            if ($dbPriv !== '') $priv = $dbPriv;
            if ($dbUrl !== '')  $url  = $dbUrl;
        }
    } catch (Throwable $e) {}
    return [
        'sso_url'         => $url,
        'public_key'      => $pub,
        'private_key'     => $priv,
        'sig_mode'        => $mode,
        'rsa_private_pem' => ILMUNA_SSO_RSA_PRIVATE_PEM,
    ];
}

// ==============================================================================
// PENGATURAN PAYMENT GATEWAY & REKENING GSM (DISIMPAN DI CONFIG, BUKAN DATABASE)
// Catatan: Untuk Production key (Mid-server-* / Mid-client-*), isi di config.local.php
//          (file gitignored) agar tidak terblokir oleh GitHub Secret Scanning.
// ==============================================================================
if (!defined('PG_ENABLED'))        define('PG_ENABLED', true);
if (!defined('PG_PROVIDER'))       define('PG_PROVIDER', 'midtrans'); // midtrans | xendit | tripay | duitku
if (!defined('PG_MODE'))           define('PG_MODE', 'sandbox');      // sandbox | production
if (!defined('PG_MERCHANT_ID'))    define('PG_MERCHANT_ID', '');
if (!defined('PG_CLIENT_KEY'))     define('PG_CLIENT_KEY', '');
if (!defined('PG_SERVER_KEY'))     define('PG_SERVER_KEY', '');       // Kosongkan di Sandbox untuk Simulator Built-in
if (!defined('PG_WEBHOOK_SECRET')) define('PG_WEBHOOK_SECRET', '');
if (!defined('GSM_BANK_INFO'))     define('GSM_BANK_INFO', 'BSI 7123456789 a.n. Bendahara GSM Ilmuna');

function siakad_gsm_bank_info(): string {
    return defined('GSM_BANK_INFO') && trim((string)GSM_BANK_INFO) !== ''
        ? trim((string)GSM_BANK_INFO)
        : 'BSI / Pembayaran Online Web SIAKAD';
}

// ==============================================================================
// NOTIFIKASI GMAIL OTOMATIS (GOOGLE APPS SCRIPT RELAY + FALLBACK SMTP CPANEL)
// ==============================================================================
if (!defined('ILMUNA_GOOGLE_RELAY_URL'))         define('ILMUNA_GOOGLE_RELAY_URL', 'https://script.google.com/macros/s/AKfycbyfBUsTy6pTx-738xeXs_-MahXE_xAP3DOqfVNEfBE0TBgIjKPPlQ2z7FZHXsoR_i0Cwg/exec');
if (!defined('ILMUNA_GOOGLE_RELAY_TOKEN'))       define('ILMUNA_GOOGLE_RELAY_TOKEN', '1LmuN@28');
if (!defined('ILMUNA_GOOGLE_RELAY_PUBLIC_KEY'))  define('ILMUNA_GOOGLE_RELAY_PUBLIC_KEY', 'pk_ilmuna_7c7cbb2a802e0bce86aa7c682859e9ce');
if (!defined('ILMUNA_GOOGLE_RELAY_PRIVATE_KEY')) define('ILMUNA_GOOGLE_RELAY_PRIVATE_KEY', 'sk_ilmuna_8d5e0907150fb0054ce9be16fcde014c464ca4cbb28482ecbfd16cea0835c957');
if (!defined('ILMUNA_GOOGLE_RELAY_BACKUP_URLS')) define('ILMUNA_GOOGLE_RELAY_BACKUP_URLS', []);

if (!defined('ILMUNA_SMTP_HOST'))      define('ILMUNA_SMTP_HOST', 'mail.ilmuna.my.id');
if (!defined('ILMUNA_SMTP_PORT'))      define('ILMUNA_SMTP_PORT', 465);
if (!defined('ILMUNA_SMTP_SECURE'))    define('ILMUNA_SMTP_SECURE', 'ssl');
if (!defined('ILMUNA_SMTP_USER'))      define('ILMUNA_SMTP_USER', 'noreply@ilmuna.my.id');
if (!defined('ILMUNA_SMTP_PASS'))      define('ILMUNA_SMTP_PASS', 'Ilmuna28@');
if (!defined('ILMUNA_SMTP_FROM'))      define('ILMUNA_SMTP_FROM', 'noreply@ilmuna.my.id');
if (!defined('ILMUNA_SMTP_FROM_NAME')) define('ILMUNA_SMTP_FROM_NAME', 'Ilmuna SIAKAD — GSM & Akademik');
if (!defined('ILMUNA_SMTP_ENABLED'))   define('ILMUNA_SMTP_ENABLED', true);

// ==============================================================================
// CENTRALIZED UI TEMPLATES, FAVICON, PWA & ICONIFY SOLAR ICONS
// ==============================================================================
define('APP_FAVICON_FILE', '/assets/images/logo.ico');
define('APP_FAVICON', BASE_URL . APP_FAVICON_FILE);
define('ICONIFY_CDN_URL', 'https://code.iconify.design/iconify-icon/2.1.0/iconify-icon.min.js');
define('ICONIFY_OFFICIAL_SET', 'solar');

define('INCLUDES_PATH', BASE_PATH . '/includes');
define('TEMPLATE_MODAL_PATH', BASE_PATH . '/includes/modal-template.php');
define('TEMPLATE_CALENDAR_PATH', BASE_PATH . '/includes/calendar-template.php');
define('TEMPLATE_TABLE_PATH', BASE_PATH . '/includes/table-template.php');
define('ALERT_JS_PATH', BASE_PATH . '/assets/js/alert.js');

function getFaviconUrl() {
    $relativePath = defined('APP_FAVICON_FILE') ? APP_FAVICON_FILE : '/assets/images/logo.ico';
    $absolutePath = BASE_PATH . $relativePath;
    $version = file_exists($absolutePath) ? filemtime($absolutePath) : APP_VERSION;
    return BASE_URL . $relativePath . '?v=' . $version;
}

function renderPwaHead() {
    $base = BASE_URL;
    $root = BASE_PATH;
    $ver = function ($rel) use ($root) {
        $f = $root . $rel;
        return file_exists($f) ? filemtime($f) : APP_VERSION;
    };
    $e = function ($s) { return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); };
    $out = '    <!-- PWA Ilmuna SIAKAD -->' . "\n"
         . '    <link rel="manifest" href="' . $e($base . '/manifest.json?v=' . $ver('/manifest.json')) . '">' . "\n"
         . '    <meta name="theme-color" content="#0D7A87">' . "\n"
         . '    <meta name="mobile-web-app-capable" content="yes">' . "\n"
         . '    <meta name="apple-mobile-web-app-capable" content="yes">' . "\n"
         . '    <meta name="apple-mobile-web-app-title" content="' . $e(APP_NAME) . '">' . "\n";
    if (file_exists($root . '/assets/pwa/apple-touch-icon.png')) {
        $out .= '    <link rel="apple-touch-icon" sizes="180x180" href="' . $e($base . '/assets/pwa/apple-touch-icon.png') . '">' . "\n";
    }
    if (file_exists($root . '/assets/js/pwa.js')) {
        $out .= '    <script src="' . $e($base . '/assets/js/pwa.js?v=' . $ver('/assets/js/pwa.js')) . '" data-base="' . $e($base) . '" defer></script>';
    }
    return $out;
}

function renderFavicon() {
    $url = htmlspecialchars(getFaviconUrl(), ENT_QUOTES, 'UTF-8');
    return '    <link rel="icon" type="image/x-icon" href="' . $url . '">' . "\n"
         . '    <link rel="shortcut icon" type="image/x-icon" href="' . $url . '">' . "\n"
         . renderPwaHead();
}

function renderIconifyScript() {
    return '    <script src="' . ICONIFY_CDN_URL . '" defer></script>';
}

function loadCentralTemplates(array $templates = ['modal', 'calendar', 'table']) {
    foreach ($templates as $tpl) {
        switch (strtolower(trim((string)$tpl))) {
            case 'modal':
                if (file_exists(TEMPLATE_MODAL_PATH)) require_once TEMPLATE_MODAL_PATH;
                break;
            case 'calendar':
            case 'kalender':
                if (file_exists(TEMPLATE_CALENDAR_PATH)) require_once TEMPLATE_CALENDAR_PATH;
                break;
            case 'table':
            case 'tabel':
                if (file_exists(TEMPLATE_TABLE_PATH)) require_once TEMPLATE_TABLE_PATH;
                break;
        }
    }
}

// ==============================================================================
// HELPER GLOBAL SIAKAD (SETTINGS, SEKOLAH, RUPIAH, TANGGAL, MEDIA, JSON)
// ==============================================================================
require_once __DIR__ . '/database.php';

function siakad_get_setting(PDO $pdo, string $key, $default = '') {
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        try {
            $rows = $pdo->query("SELECT setting_key, setting_value FROM siakad_settings")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $cache[(string)$r['setting_key']] = $r['setting_value'];
            }
        } catch (Throwable $e) {
            $cache = [];
        }
    }
    return array_key_exists($key, $cache) && $cache[$key] !== null ? $cache[$key] : $default;
}

function siakad_get_all_settings(PDO $pdo): array {
    $out = [];
    try {
        $rows = $pdo->query("SELECT setting_key, setting_value FROM siakad_settings")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $out[(string)$r['setting_key']] = (string)($r['setting_value'] ?? '');
        }
    } catch (Throwable $e) {}
    return $out;
}

function siakad_set_setting(PDO $pdo, string $key, $value): bool {
    $st = $pdo->prepare("
        INSERT INTO siakad_settings (setting_key, setting_value)
        VALUES (:k_ins, :v_ins)
        ON DUPLICATE KEY UPDATE setting_value = :v_upd
    ");
    return $st->execute([
        'k_ins' => $key,
        'v_ins' => (string)$value,
        'v_upd' => (string)$value,
    ]);
}

function siakad_get_sekolah(PDO $pdo): array {
    static $sekolah = null;
    if ($sekolah !== null) {
        return $sekolah;
    }
    try {
        $row = $pdo->query("SELECT * FROM siakad_sekolah ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
        if ($row && trim((string)($row['nama_sekolah'] ?? '')) !== '' && $row['nama_sekolah'] !== 'Ilmuna Academy') {
            $sekolah = $row;
            return $sekolah;
        }
        // Jika belum disinkronkan (masih default), coba baca langsung dari identitas_sekolah di Ilmuna Learn
        if (function_exists('getLearnDBConnection')) {
            $lpdo = getLearnDBConnection();
            if ($lpdo) {
                $lRow = $lpdo->query("SELECT id AS learn_sekolah_id, nama_sekolah, npsn, alamat, logo_sekolah, nama_kepala_sekolah, nip_kepala_sekolah, tahun_pelajaran_aktif, semester_aktif FROM identitas_sekolah ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                if ($lRow && trim((string)($lRow['nama_sekolah'] ?? '')) !== '') {
                    $sekolah = array_merge($row ?: [], $lRow);
                    return $sekolah;
                }
            }
        }
        if ($row) {
            $sekolah = $row;
            return $sekolah;
        }
    } catch (Throwable $e) {}
    $sekolah = [
        'id'                    => 1,
        'learn_sekolah_id'      => 1,
        'nama_sekolah'          => 'Ilmuna Academy',
        'npsn'                  => '-',
        'alamat'                => '-',
        'logo_sekolah'          => null,
        'nama_kepala_sekolah'   => '-',
        'nip_kepala_sekolah'    => '-',
        'tahun_pelajaran_aktif' => '2026/2027',
        'semester_aktif'        => 'Ganjil',
    ];
    return $sekolah;
}

function siakad_format_rupiah($amount): string {
    return 'Rp ' . number_format((float)$amount, 0, ',', '.');
}

function siakad_bulan_indo(int $bulan): string {
    $map = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];
    return $map[$bulan] ?? (string)$bulan;
}

function siakad_bulan_singkat(int $bulan): string {
    $map = [
        1 => 'Jan', 2 => 'Feb', 3 => 'Mar', 4 => 'Apr',
        5 => 'Mei', 6 => 'Jun', 7 => 'Jul', 8 => 'Agu',
        9 => 'Sep', 10 => 'Okt', 11 => 'Nov', 12 => 'Des',
    ];
    return $map[$bulan] ?? (string)$bulan;
}

function siakad_tanggal_indo(?string $dateStr, bool $withTime = false): string {
    if (!$dateStr || $dateStr === '0000-00-00' || $dateStr === '0000-00-00 00:00:00') {
        return '-';
    }
    $ts = strtotime($dateStr);
    if (!$ts) return (string)$dateStr;
    $out = date('d', $ts) . ' ' . siakad_bulan_indo((int)date('n', $ts)) . ' ' . date('Y', $ts);
    if ($withTime) {
        $out .= ' ' . date('H:i', $ts) . ' WIB';
    }
    return $out;
}

/**
 * Daftar 12 bulan berurutan dalam satu Tahun Pelajaran (Juli -> Juni)
 */
function siakad_tahun_pelajaran_months(string $tahunPelajaran): array {
    $startYear = (int)date('Y');
    if (preg_match('/(\d{4})\s*\/\s*(\d{4})/', $tahunPelajaran, $m)) {
        $startYear = (int)$m[1];
        $endYear   = (int)$m[2];
    } else {
        $endYear = $startYear + 1;
    }
    $months = [];
    for ($b = 7; $b <= 12; $b++) {
        $months[] = ['bulan' => $b, 'tahun' => $startYear, 'nama' => siakad_bulan_indo($b), 'singkat' => siakad_bulan_singkat($b)];
    }
    for ($b = 1; $b <= 6; $b++) {
        $months[] = ['bulan' => $b, 'tahun' => $endYear, 'nama' => siakad_bulan_indo($b), 'singkat' => siakad_bulan_singkat($b)];
    }
    return $months;
}

/**
 * Hitung Tahun Pelajaran berikutnya (misal "2026/2027" -> "2027/2028")
 */
function siakad_next_tahun_pelajaran(string $tahunPelajaran): string {
    if (preg_match('/(\d{4})\s*\/\s*(\d{4})/', $tahunPelajaran, $m)) {
        $y1 = (int)$m[1] + 1;
        $y2 = (int)$m[2] + 1;
        return "{$y1}/{$y2}";
    }
    $y = (int)date('Y');
    return ($y + 1) . '/' . ($y + 2);
}

/**
 * Resolusi Tahun Pelajaran & Semester berdasarkan tanggal kalender (Juli-Des = Ganjil Y/Y+1, Jan-Jun = Genap Y-1/Y)
 * Contoh: 30 Juni 2027 -> 2026/2027 (Genap), besoknya 1 Juli 2027 -> otomatis 2027/2028 (Ganjil)
 */
function siakad_resolve_tp_from_date(?string $dateStr = null): array {
    $ts = $dateStr ? strtotime($dateStr) : time();
    if (!$ts) $ts = time();
    $yr = (int)date('Y', $ts);
    $mo = (int)date('n', $ts);
    if ($mo >= 7) {
        $startYear = $yr;
        $endYear   = $yr + 1;
        $semester  = 'Ganjil';
    } else {
        $startYear = $yr - 1;
        $endYear   = $yr;
        $semester  = 'Genap';
    }
    return [
        'tp'         => "{$startYear}/{$endYear}",
        'semester'   => $semester,
        'start_year' => $startYear,
        'end_year'   => $endYear,
        'year'       => $yr,
        'month'      => $mo,
        'ym'         => ($yr * 100) + $mo,
    ];
}

function ilmuna_resolve_media_url($rawPath): string {
    $s = trim((string)$rawPath);
    if ($s === '') return '';
    if (strpos($s, 'data:image/') === 0) {
        return $s;
    }

    $learnBase = rtrim((string)(defined('LEARN_BASE_URL') ? LEARN_BASE_URL : ''), '/');
    $learnDir  = dirname(BASE_PATH) . '/learn';

    // Jika tersimpan sebagai URL penuh namun mengarah ke /uploads/ lokal Learn, normalisasi ke LEARN_BASE_URL aktif
    if (preg_match('#^https?://#i', $s)) {
        if (preg_match('#/(uploads/[A-Za-z0-9_./\-]+)$#i', $s, $m)) {
            $relU = ltrim($m[1], '/');
            if (file_exists(BASE_PATH . '/' . $relU)) {
                return rtrim(BASE_URL, '/') . '/' . $relU;
            }
            if ($learnBase !== '' && (is_dir($learnDir) ? file_exists($learnDir . '/' . $relU) : true)) {
                return $learnBase . '/' . $relU;
            }
        }
        return $s;
    }

    $rel = ltrim(str_replace('\\', '/', $s), '/');
    if ($rel === '') return '';

    // 1. Cek file fisik lokal di SIAKAD (misal uploads/gsm_bukti/...)
    if (file_exists(BASE_PATH . '/' . $rel)) {
        return rtrim(BASE_URL, '/') . '/' . $rel;
    }

    // 2. Cek file fisik di direktori Ilmuna Learn (untuk foto siswa, avatar akun, logo sekolah)
    if (strpos($rel, '/') === false) {
        // Nama file legacy tanpa folder (contoh 'farhan.jpg'): cek di folder foto siswa/profil Learn
        foreach (['uploads/students/', 'uploads/siswa/', 'uploads/profiles/', 'uploads/teachers/'] as $sub) {
            if (is_dir($learnDir) && file_exists($learnDir . '/' . $sub . $rel)) {
                return $learnBase . '/' . $sub . $rel;
            }
        }
        return '';
    }

    if (is_dir($learnDir)) {
        if (file_exists($learnDir . '/' . $rel)) {
            return $learnBase . '/' . $rel;
        }
        return '';
    }

    // Mode production terpisah (docroot Learn berbeda): arahkan path upload Learn ke LEARN_BASE_URL
    if (preg_match('#^uploads/(students|siswa|profiles|teachers|school)/#i', $rel)) {
        return $learnBase . '/' . $rel;
    }
    return rtrim(BASE_URL, '/') . '/' . $rel;
}

function siakad_json(array $payload, int $statusCode = 200): void {
    if (!headers_sent()) {
        http_response_code($statusCode);
        header('Content-Type: application/json; charset=UTF-8');
        header('Cache-Control: no-store, no-cache, must-revalidate');
    }
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function siakad_is_ajax(): bool {
    return (!empty($_SERVER['HTTP_X_REQUESTED_WITH']) && strtolower((string)$_SERVER['HTTP_X_REQUESTED_WITH']) === 'xmlhttprequest')
        || (isset($_POST['ajax']) && $_POST['ajax'] === '1')
        || (isset($_GET['ajax']) && $_GET['ajax'] === '1');
}

function siakad_e($val): string {
    return htmlspecialchars((string)$val, ENT_QUOTES, 'UTF-8');
}
