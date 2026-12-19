<?php
declare(strict_types=1);

/**
 * ============================================================================
 *  BOOTSTRAP v3.1 — single entry untuk admin.php + actions/*.php
 * ----------------------------------------------------------------------------
 *  Yang diperbaiki dibanding versi lama:
 *   1. Konstanta didefinisikan SEBELUM helper dimuat (helper tidak lagi menebak).
 *   2. Session di-ensure sekali, idempoten, tahan "headers already sent".
 *   3. Satu sumber kebenaran CSRF: fungsi csrf_token()/csrf_ok() milik helper.
 *      $_SESSION['csrf'] TIDAK diisi manual lagi (dulu bentrok 2 tempat).
 *   4. Fingerprint UA+IP → session dibuang bila berubah, bukan silent fail.
 *   5. ensure_schema() dibungkus try/catch → DB rusak ≠ halaman putih.
 *   6. Setuju: is_file() sebelum setiap require, pesan error menyebut path.
 *   7. Error handler mengirim flash + log, bukan fatal telanjang.
 *   8. Helper menyediakan action_guard()/action_ok()/action_fail() untuk actions/.
 *   9. Tidak ada output sekecil apa pun di bootstrap (kritis untuk header & redirect).
 * ============================================================================
 */

if (defined('ADMIN_BOOTSTRAPPED')) {
    return;
}
define('ADMIN_BOOTSTRAPPED', true);
define('ADMIN_BOOT_VERSION', '3.1');

/* ============================================================ 0. PATHS ====== */

define('APP_ROOT',   dirname(__DIR__));                       // .../public_html
define('INC_DIR',    APP_ROOT . '/includes');
define('ACTION_DIR', APP_ROOT . '/actions');
define('VIEW_DIR',   APP_ROOT . '/views');
define('DB_DIR',     APP_ROOT . '/db');

if (!defined('ADMIN_VIEW_DIR')) {
    define('ADMIN_VIEW_DIR', VIEW_DIR);       // dibaca render() di helper
}

/* ============================================ 1. ERROR / REPORTING ======== */

error_reporting(E_ALL);
ini_set('display_errors', PHP_SAPI === 'cli' ? '1' : '0');
ini_set('log_errors', '1');
ini_set('error_log', getenv('ADMIN_ERROR_LOG') ?: null);      // biarkan default php.ini

mb_internal_encoding('UTF-8');
if (!ini_get('mbstring.func_overload')) {
    /* noop — hanya pengingat agar tidak mengaktifkannya */
}
date_default_timezone_set(getenv('APP_TZ') ?: 'Asia/Jakarta');

// Jangan pernah bocorkan stack trace ke browser.
set_exception_handler(static function (Throwable $e): void {
    error_log(sprintf(
        '[admin:fatal] %s:%d %s%s%s',
        $e->getFile(), $e->getLine(), $e->getMessage(), "\n", $e->getTraceAsString()
    ));
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: text/html; charset=utf-8');
    }
    $hint = defined('ADMIN_DEBUG') && ADMIN_DEBUG
        ? '<pre>' . htmlspecialchars($e->getMessage() . "\n" . $e->getTraceAsString(), ENT_QUOTES) . '</pre>'
        : '<p>Terjadi kesalahan pada server. Cek <code>php-error.log</code>.</p>';
    echo '<!doctype html><meta charset="utf-8"><title>500</title>'
       . '<div style="font-family:sans-serif;margin:40px"><h2>Internal Server Error</h2>'
       . $hint . '<p><a href="' . htmlspecialchars(basename($_SERVER['SCRIPT_NAME'] ?? 'admin.php'), ENT_QUOTES)
       . '">Kembali</a></p></div>';
});

register_shutdown_function(static function (): void {
    $err = error_get_last();
    if (!$err || !in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        return;
    }
    error_log(sprintf('[admin:shutdown] %s @ %s:%d', $err['message'], $err['file'], $err['line']));
    if (!headers_sent()) {
        http_response_code(500);
    }
    if (PHP_SAPI !== 'cli') {
        echo '<!doctype html><meta charset="utf-8"><div style="font-family:sans-serif;margin:40px">'
           . '<h2>Fatal error</h2><p>Mohon hubungi administrator.</p></div>';
    }
});

/* ================================================= 2. KONSTANTA (PRE-HELPER) */
/* WAJIB sebelum helper dimuat. Helper memakai if(!defined(...)) sehingga
   konstanta di SINI selalu menang atas default helper.                      */

/** Skema seller. Ganti ke 'seller' + kolom lama HANYA bila DB Anda begitu. */
if (!defined('SELLER_TABLE'))      define('SELLER_TABLE',      'users');
if (!defined('SELLER_ID_COL'))     define('SELLER_ID_COL',     'id');
if (!defined('SELLER_VIEW'))       define('SELLER_VIEW',       'users');
if (!defined('SELLER_ROLE'))       define('SELLER_ROLE',       'seller');
if (!defined('SELLER_ROLE_COL'))   define('SELLER_ROLE_COL',   'role');

/** Kolom yang ditampilkan/ditulis untuk seller — harus cocok tabel nyata. */
if (!defined('SELLER_FIELDS')) {
    define('SELLER_FIELDS', 'id,username,phone,telegram,chat_id,balance,is_active,created_at');
}

if (!defined('GENERIC_TABLES'))    define('GENERIC_TABLES',    'app_settings,mikrotik_devices,profiles');
if (!defined('PROTECTED_COLS'))    define('PROTECTED_COLS',    'id,created_at,updated_at,role');
if (!defined('PASSWORD_COLS'))     define('PASSWORD_COLS',     'password,new_password,pass,password_hash');
if (!defined('MIN_PASSWORD_LEN'))  define('MIN_PASSWORD_LEN',  8);
if (!defined('TELEGRAM_SETTING_PREFIX')) define('TELEGRAM_SETTING_PREFIX', 'tg_');

/** Nama field penanda aksi. Dispatcher & semua form pakai nama yang sama. */
if (!defined('ACTION_FIELD'))      define('ACTION_FIELD',      'action');
if (!defined('FORM_FIELD'))        define('FORM_FIELD',        '_form');     // legacy fallback
if (!defined('CSRF_FIELD'))        define('CSRF_FIELD',        'csrf');

/** Tabel mana yang TIDAK boleh lewat CRUD generik (punya action sendiri). */
if (!defined('NON_GENERIC_TABLES')) {
    define('NON_GENERIC_TABLES', 'users,seller,profiles');
}

/* ==================================================== 3. LOAD DEPENDENCIES == */

$bootTried = [];

/** Require sekali dengan pesan error yang jelas. */
function boot_require(string $path, bool $optional = false): bool
{
    global $bootTried;
    $bootTried[] = $path;
    if (is_file($path)) {
        require_once $path;
        return true;
    }
    if ($optional) {
        return false;
    }
    if (!headers_sent()) {
        http_response_code(500);
    }
    exit('<!doctype html><meta charset="utf-8"><div style="font-family:sans-serif;margin:40px">'
       . '<h2>Bootstrap gagal</h2><p>File wajib tidak ditemukan: <code>'
       . htmlspecialchars($path, ENT_QUOTES) . '</code></p>'
       . '<p>Yang dicoba: <code>' . htmlspecialchars(implode(' | ', $bootTried), ENT_QUOTES) . '</code></p></div>');
}

// (a) fungsi hash asli seller (opsional, helper punya fallback)
boot_require(APP_ROOT . '/seller_functions.php', true);
boot_require(INC_DIR . '/seller_functions.php',  true);

// (b) koneksi DB — cari beberapa lokasi
foreach ([DB_DIR . '/db.php', APP_ROOT . '/db.php', APP_ROOT . '/../db/db.php'] as $p) {
    if (is_file($p)) {
        require_once $p;
        break;
    }
}

// (c) helper utama — nama file fleksibel (helpers.php atau db_helper.php)
$helperFound = false;
foreach ([INC_DIR . '/helpers.php', INC_DIR . '/admin_helper.php', DB_DIR . '/db_helper.php'] as $p) {
    if (is_file($p)) {
        require_once $p;
        $helperFound = true;
        break;
    }
}
if (!$helperFound) {
    exit('<!doctype html><meta charset="utf-8"><div style="font-family:sans-serif;margin:40px">'
       . '<h2>Helper tidak ditemukan</h2><p>Cari di: <code>'
       . htmlspecialchars(implode(' | ', $bootTried), ENT_QUOTES) . '</code></p></div>');
}

// (d) kompatibilitas: bila helpers.php lama mendefinisikan url()/h() dsb.,
//     helper baru mungkin menabraknya. Deteksi & laporkan, jangan fatal diam-diam.
foreach (['h', 'url', 'q_str', 'p_str', 'render', 'csrf_field', 'csrf_ok', 'fetch_rows', 'delete_row'] as $fn) {
    if (!function_exists($fn)) {
        error_log('[bootstrap] fungsi diharapkan helper tidak ada: ' . $fn);
    }
}

/* ======================================================== 4. SESSION ======== */

/**
 * Idempoten + aman dipanggil berulang dari helper maupun action.
 * Mengembalikan true bila session aktif.
 */
function admin_session(): bool
{
    if (session_status() === PHP_SESSION_ACTIVE) {
        return true;
    }
    if (headers_sent($file, $line)) {
        error_log("[bootstrap] session_start dilewati — output dimulai di {$file}:{$line}");
        return false;
    }

    // Nama session hanya boleh diset sebelum start.
    if (session_name() !== 'DBEDITORSESSID') {
        session_name('DBEDITORSESSID');
    }

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'domain'   => '',
        'secure'   => !empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off',
        'httponly' => true,
        'samesite' => 'Lax',
    ]);

    // INI via array + langsung: use_strict_mode menolak session ID dari luar.
    ini_set('session.use_strict_mode', '1');
    ini_set('session.use_only_cookies', '1');
    ini_set('session.sid_length', '48');
    ini_set('session.sid_bits_per_character', '6');
    ini_set('session.gc_maxlifetime', '7200');

    if (@session_start() === false) {
        error_log('[bootstrap] session_start() gagal (permission / save_path?)');
        return false;
    }

    // Rotasi ID 1x per login-ish, bukan tiap request.
    if (empty($_SESSION['_init'])) {
        session_regenerate_id(true);
        $_SESSION['_init'] = time();
        $_SESSION['_fp']   = admin_fingerprint();
    }

    return true;
}

function admin_fingerprint(): string
{
    return hash('sha256',
        ($_SERVER['HTTP_USER_AGENT'] ?? '') . '|' .
        ($_SERVER['REMOTE_ADDR'] ?? '') . '|' .
        ($_SERVER['SERVER_PORT'] ?? '80')
    );
}

/** Buang session kalau fingerprint berubah (proxy/CGNAT pindah IP). */
function admin_session_guard(): void
{
    if (!admin_session()) {
        return;
    }
    if (($_SESSION['_fp'] ?? '') !== admin_fingerprint()) {
        error_log('[bootstrap] fingerprint session berubah — session dibuang');
        $_SESSION = [];
        session_regenerate_id(true);
        $_SESSION['_init'] = time();
        $_SESSION['_fp']   = admin_fingerprint();
        unset($_SESSION['csrf']);                 // paksa token baru
    }

    // Idle timeout 2 jam.
    $last = (int) ($_SESSION['_ts'] ?? 0);
    if ($last > 0 && (time() - $last) > 7200) {
        $_SESSION = [];
        unset($_SESSION['csrf']);
        flash('error', 'Sesi berakhir karena tidak aktif. Silakan ulangi.');
    }
    $_SESSION['_ts'] = time();
}

admin_session_guard();

/* ============================================= 5. CSRF (satu sumber saja) === */

/**
 * Token diambil DARI HELPER. Jangan pernah menulis $_SESSION['csrf'] manual —
 * itulah penyebab csrf_ok() false padahal csrf_field() terisi.
 */
function admin_csrf(): string
{
    return function_exists('csrf_token') ? csrf_token() : (string) ($_SESSION['csrf'] ?? '');
}

/** Valid POST aksi. Boleh menerima sumber array (untuk JSON body). */
function admin_csrf_ok(?array $src = null): bool
{
    if (function_exists('csrf_ok')) {
        return csrf_ok($src);
    }
    $token = (string) ($_SESSION['csrf'] ?? '');
    $sent  = (string) (($src ?? $_POST)[CSRF_FIELD] ?? '');
    return $token !== '' && strlen($token) >= 32 && hash_equals($token, $sent);
}

/** Header X-CSRF-Token untuk fetch() / AJAX. */
function admin_csrf_from_request(): string
{
    $hdr = $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '';
    return is_string($hdr) ? $hdr : '';
}

/* ==================================================== 6. SECURITY HEADERS === */

if (!headers_sent()) {
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: same-origin');
    header('Cache-Control: no-store, max-age=0');
    header('X-XSS-Protection: 0');                    // digantikan CSP; matikan yg usang
    if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
        header('Strict-Transport-Security: max-age=31536000');
    }
}

/* =========================================== 7. NORMALISASI REQUEST ======== */

/** Method override untuk form HTML (browser cuma bisa GET/POST). */
function admin_method(): string
{
    $m = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    if ($m === 'POST') {
        $ov = strtoupper(trim((string) ($_POST['_method'] ?? '')));
        if (in_array($ov, ['PUT', 'PATCH', 'DELETE'], true)) {
            return $ov;
        }
    }
    return $m;
}

/** Ambil nama aksi dari berbagai kemungkinan nama field. */
function admin_action(?array $src = null): string
{
    $src = $src ?? $_POST;
    foreach ([ACTION_FIELD, FORM_FIELD, 'do', 'cmd'] as $k) {
        $v = $src[$k] ?? null;
        if (is_scalar($v) && trim((string) $v) !== '') {
            return strtolower(trim((string) $v));
        }
    }
    // fallback: tombol submit bernama action_xxx
    foreach ($src as $k => $v) {
        if (is_string($k) && strncmp($k, 'action_', 7) === 0) {
            return strtolower(substr($k, 7));
        }
    }
    return '';
}

/** Semua input POST sebagai string bersih (array → ''). */
function admin_post(string $key, string $default = ''): string
{
    $v = $_POST[$key] ?? $default;
    return is_array($v) ? $default : trim((string) $v);
}

function admin_post_int(string $key, int $default = 0): int
{
    $v = $_POST[$key] ?? null;
    return is_scalar($v) && preg_match('/^-?\d+$/', (string) $v) ? (int) $v : $default;
}

/* ================================================ 8. ACCESS CONTROL ========= */

/**
 * Prioritas tertinggi: ADMIN_ALLOW_NO_LOGIN=1 dari environment.
 * Ini yang dipakai untuk CEK ACTION — bebas IP, bebas file.
 *   php -S 0.0.0.0:8080            → default PROTECTED (aman)
 *   ADMIN_ALLOW_NO_LOGIN=1 php -S 0.0.0.0:8080   → action bisa dites
 *   docker run -e ADMIN_ALLOW_NO_LOGIN=1 ...     → sama
 */
if (!defined('ADMIN_DEV_MODE')) {
    $envNoLogin = getenv('ADMIN_ALLOW_NO_LOGIN');
    define(
        'ADMIN_DEV_MODE',
        $envNoLogin === '1' || $envNoLogin === 'true' || is_file(APP_ROOT . '/dev.lock')
    );
}

/**
 * Apakah bypass boleh berlaku?
 *  - ADMIN_ALLOW_NO_LOGIN=1           → selalu (sengaja, untuk debugging)
 *  - dev.lock                         → hanya dari loopback
 */
function admin_is_local(): bool
{
    if (PHP_SAPI === 'cli') {
        return true;
    }
    $ip = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
    if ($ip === '') {
        return true;                       // CLI server / unix socket
    }
    if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
        && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false) {
        return false;
    }
    return !filter_var($ip, FILTER_VALIDATE_IP,
        FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_PUB_RANGE);   // loopback + private LAN
}

function admin_dev_allowed(): bool
{
    if (!ADMIN_DEV_MODE) {
        return false;
    }
    $forced = getenv('ADMIN_ALLOW_NO_LOGIN');
    return ($forced === '1' || $forced === 'true') || admin_is_local();
}

if (!function_exists('admin_is_logged_in')) {
    function admin_is_logged_in(): bool
    {
        if (admin_dev_allowed()) {
            $_SESSION['is_admin']   = true;
            $_SESSION['admin_id']   = 1;
            $_SESSION['admin_name'] = 'DEV (tanpa login)';
            return true;
        }
        return !empty($_SESSION['is_admin']);
    }
}

if (!function_exists('current_admin_id')) {
    function current_admin_id(): int
    {
        return (int) ($_SESSION['admin_id'] ?? 0);
    }
}

/** Hanya boleh dipanggil dari admin.php / actions/*.php. */
function admin_require_auth(): void
{
    if (admin_is_logged_in()) {
        return;
    }

    if (admin_method() === 'POST') {
        flash('error', 'Sesi berakhir — silakan login ulang.');
        redirect(url(['t' => q_str('t')]));
    }

    if (!headers_sent()) {
        http_response_code(401);
        header('Content-Type: text/html; charset=utf-8');
    }
    exit('<!doctype html><meta charset="utf-8"><title>401</title>'
       . '<div style="font-family:system-ui;margin:40px">'
       . '<h2>Akses ditolak</h2>'
       . '<p>Admin dilindungi login.</p>'
       . '<pre style="background:#f4f4f5;padding:12px;border-radius:8px;font-size:12px;line-height:1.7">'
       . 'ADMIN_DEV_MODE      : ' . (ADMIN_DEV_MODE ? 'true' : 'false') . "\n"
       . 'env NO_LOGIN        : ' . var_export(getenv('ADMIN_ALLOW_NO_LOGIN'), true) . "\n"
       . 'dev.lock exists     : ' . (is_file(APP_ROOT . '/dev.lock') ? 'yes' : 'NO')
       . '  (path: ' . APP_ROOT . '/dev.lock)' . "\n"
       . 'REMOTE_ADDR         : ' . htmlspecialchars((string) ($_SERVER['REMOTE_ADDR'] ?? '-'), ENT_QUOTES) . "\n"
       . 'admin_is_local()    : ' . (admin_is_local() ? 'true' : 'false') . "\n"
       . 'admin_dev_allowed() : ' . (admin_dev_allowed() ? 'true' : 'false') . "\n"
       . 'session active      : ' . (session_status() === PHP_SESSION_ACTIVE ? 'yes' : 'NO') . "\n"
       . '</pre>'
       . '<p>Jalankan untuk tes action:</p>'
       . '<pre style="background:#111;color:#0f0;padding:12px;border-radius:8px;font-size:12px">'
       . 'ADMIN_ALLOW_NO_LOGIN=1 php -S 0.0.0.0:8080</pre>'
       . '</div>');
}

// Guard otomatis kecuali halaman publik diberi flag.
if (empty($GLOBALS['__ADMIN_ALLOW_PUBLIC'])) {
    admin_require_auth();
}

function admin_dev_banner(): string
{
    if (!admin_dev_allowed()) {
        return '';
    }
    return '<div style="background:#b91c1c;color:#fff;padding:6px 14px;font:600 12px system-ui;'
         . 'display:flex;justify-content:space-between;gap:12px;flex-wrap:wrap">'
         . '<span>⚠ MODE DEV — LOGIN DIMATIKAN. Hapus sebelum online.</span>'
         . '<span>action: ' . htmlspecialchars((string) ($GLOBALS['__ADMIN_ACTION'] ?? '-'), ENT_QUOTES)
         . ' · method: ' . admin_method()
         . ' · csrf: ' . (strlen(admin_csrf()) >= 32 ? 'ok' : 'KOSONG')
         . ' · schema: ' . (!empty($GLOBALS['__ADMIN_SCHEMA_OK']) ? 'ok' : 'GAGAL')
         . '</span></div>';
}
/* ================================================ 9. SCHEMA (AMAN) ========== */

$GLOBALS['__ADMIN_SCHEMA_OK'] = false;

try {
    if (function_exists('ensure_schema') && function_exists('db')) {
        ensure_schema(db());
        $GLOBALS['__ADMIN_SCHEMA_OK'] = true;
    }
} catch (Throwable $e) {
    error_log('[bootstrap] ensure_schema gagal: ' . $e->getMessage());
    flash('error', 'Skema database belum siap: ' . $e->getMessage());
    // JANGAN exit — dashboard masih bisa tampil supaya user lihat errornya.
}

/* =============================================== 10. ACTION HELPERS ========= */

/** Guard standar satu baris di kepala setiap actions/*.php */
function action_guard(bool $requireCsrf = true): void
{
    if (!in_array(admin_method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
        http_response_code(405);
        if (!headers_sent()) header('Allow: POST');
        exit('Method not allowed for this endpoint.');
    }

    if ($requireCsrf) {
        $ok = admin_csrf_ok();
        // Izinkan header untuk AJAX.
        if (!$ok && admin_csrf_from_request() !== '') {
            $src = $_POST;
            $src[CSRF_FIELD] = admin_csrf_from_request();
            $ok = admin_csrf_ok($src);
        }
        if (!$ok) {
            http_response_code(419);
            flash('error', 'Token keamanan (CSRF) tidak valid. Muat ulang halaman lalu coba lagi.');
            redirect(url(['t' => q_str('t')]));
        }
    }
}

/** Sukses: flash + redirect + exit. */
function action_ok(string $msg, string $to): never
{
    unset($_SESSION['old_input']);
    flash('success', $msg);
    redirect($to);
}

/** Gagal: simpan input utk refill form, flash, redirect, exit. */
function action_fail(Throwable|string $err, string $to): never
{
    $msg = $err instanceof Throwable ? $err->getMessage() : $err;
    if ($err instanceof Throwable) {
        error_log('[action] ' . $err->getMessage() . ' @ ' . $err->getFile() . ':' . $err->getLine());
    }
    flash('error', $msg);

    $keep = $_POST;
    foreach ([CSRF_FIELD, ACTION_FIELD, FORM_FIELD, 'save', 'submit'] as $drop) {
        unset($keep[$drop]);
    }
    $_SESSION['old_input'] = $keep;

    redirect($to);
}

/** Nilai awal form: POST lama > row database > kosong. */
function old_val(array $row, string $key, string $default = ''): string
{
    $old = $_SESSION['old_input'] ?? [];
    if (is_array($old) && array_key_exists($key, $old) && !is_array($old[$key])) {
        return (string) $old[$key];
    }
    if (array_key_exists($key, $row)) {
        return (string) $row[$key];
    }
    return $default;
}

function old_checked(array $row, string $key, bool $default = false): bool
{
    $old = $_SESSION['old_input'] ?? [];
    if (is_array($old) && array_key_exists($key, $old)) {
        return true;                            // key hadir = checkbox dicentang
    }
    if (array_key_exists($key, $row)) {
        return (string) $row[$key] === '1';
    }
    return $default;
}

/* ========================================== 11. UTILITAS KECIL LINTAS FILE = */

/** Deteksi kolom yang benar-benar ada (runtime-safe, cache per request). */
function cols_of(string $table): array
{
    static $cache = [];
    return $cache[$table] ?? ($cache[$table] = (function_exists('db_table_columns')
        ? (db_table_columns($table) ?? [])
        : []));
}

function pick_col(string $table, array $candidates): ?string
{
    $have = cols_of($table);
    foreach ($candidates as $c) {
        if (in_array($c, $have, true)) {
            return $c;
        }
    }
    return null;
}

function pw_col(string $table): ?string
{
    return pick_col($table, ['password_hash', 'password', 'pass']);
}

function chatid_col(string $table): ?string
{
    return pick_col($table, ['chat_id', 'telegram_chat_id']);
}

/** Peta [kolom=>label] difilter ke kolom yang ada. */
function columns_from_labels(string $table, array $labels): array
{
    $have = cols_of($table);
    $out  = [];
    foreach ($labels as $col => $label) {
        if (in_array($col, $have, true)) {
            $out[$col] = $label;
        }
    }
    return $out;
}

/** Apakah tabel ini boleh diedit lewat CRUD generik? */
function table_editable(string $table): bool
{
    if ($table === '' || safe_ident($table) === null) {
        return false;
    }
    $blocked = array_map('trim', explode(',', (string) NON_GENERIC_TABLES));
    if (in_array(strtolower($table), array_map('strtolower', $blocked), true)) {
        return false;
    }
    return function_exists('is_generic_table') ? is_generic_table($table) : true;
}

/** URL kembali ke list sebuah view, param form dibersihkan. */
function back_to_list(string $t): never
{
    redirect(url(['t' => $t, 'add' => null, 'edit' => null, 'pw' => null, 'saved' => null]));
}

/* ============================================== 12. STATE UNTUK DISPATCHER == */

$GLOBALS['__ADMIN_IS_POST']   = in_array(admin_method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true);
$GLOBALS['__ADMIN_ACTION']    = admin_action();
$GLOBALS['__ADMIN_TARGET_T']  = q_str('t') ?: 'dashboard';

/** Ringkasan debug — aktifkan sementara untuk memastikan action terbaca. */
if (defined('ADMIN_DEBUG') && ADMIN_DEBUG && PHP_SAPI === 'cli') {
    fwrite(STDERR, sprintf(
        "[bootstrap] method=%s action=%s t=%s csrf_len=%d schema_ok=%s session=%s\n",
        admin_method(), $GLOBALS['__ADMIN_ACTION'] ?: '-', $GLOBALS['__ADMIN_TARGET_T'],
        strlen(admin_csrf()), $GLOBALS['__ADMIN_SCHEMA_OK'] ? 'yes' : 'NO',
        session_status() === PHP_SESSION_ACTIVE ? 'active' : 'NONE'
    ));
}