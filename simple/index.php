<?php
/**
 * ==========================================================================
 * simple/index.php — Front Controller Tunggal untuk Panel Admin & Seller
 *
 * Menyembunyikan struktur folder internal (/simple/app/...) dan memetakan
 * URL bersih (/simple/login, /simple/seller, /simple/admin/pppoe, dst).
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

// Kompresi GZIP otomatis agar seluruh halaman & API panel muat 70-85% lebih ringan
if (extension_loaded('zlib') && !ini_get('zlib.output_compression') && !headers_sent()) {
    ob_start('ob_gzhandler');
}

define('DOIT_ROUTER', true);

// Hitung BASE_URL langsung dari SCRIPT_NAME agar tahan symlink & variasi DOCUMENT_ROOT
if (!defined('BASE_URL')) {
    $scriptDir = str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/simple/index.php')));
    define('BASE_URL', rtrim($scriptDir, '/'));
}

// Header keamanan standar backend
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header('X-Robots-Tag: noindex, nofollow');
    header_remove('X-Powered-By');
}

require_once __DIR__ . '/includes/routes.php';
require_once __DIR__ . '/../db/install_guard.php';
if (doitNeedsInstall()) {
    doitRedirectToInstaller(defined('ROOT_URL') ? (string) ROOT_URL : '');
}
require_once __DIR__ . '/includes/helpers.php';

session_ensure();

/* ---------- EKSTRAK ROUTE BERSIH ---------- */
$route = '';
if (isset($_GET['r']) && is_string($_GET['r'])) {
    $route = trim($_GET['r'], "/ \t\n\r");
} else {
    $reqPath = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH) ?? '/');
    $base    = rtrim(BASE_URL, '/');
    if ($base !== '' && str_starts_with($reqPath, $base)) {
        $reqPath = substr($reqPath, strlen($base));
    }
    $reqPath = preg_replace('#^/index\.php#i', '', $reqPath) ?? $reqPath;
    $route   = trim($reqPath, '/');
}

/* ---------- DEFAULT ROOT /simple/ ---------- */
if ($route === '') {
    $role = (string) ($_SESSION['role'] ?? '');
    if ($role === 'admin') {
        header('Location: ' . URL_HOME);
        exit;
    }
    if ($role === 'seller') {
        header('Location: ' . URL_VOUCHER_GENERATE);
        exit;
    }
    if ($role === 'teknisi') {
        header('Location: ' . URL_TEKNISI);
        exit;
    }
    $route = 'login';
}

/* ---------- PATH-BASED SOCKS5 REMOTE PROXY (/simple/socks/{ip}/{port}/{path...}) ---------- */
if (preg_match('#^socks/(\d{1,3}(?:\.\d{1,3}){3})(?:/(\d{1,5}))?(?:/(.*))?$#', $route, $sm)) {
    $role = (string) ($_SESSION['role'] ?? '');
    if ($role !== 'admin') {
        header('Location: ' . URL_LOGIN);
        exit;
    }
    define('SOCKS_PROXY_IP', $sm[1]);
    define('SOCKS_PROXY_PORT', (isset($sm[2]) && $sm[2] !== '') ? (int) $sm[2] : 80);
    define('SOCKS_PROXY_PATH', '/' . ($sm[3] ?? ''));
    require __DIR__ . '/app/admin/mikrotik/socks_proxy.php';
    exit;
}

/* ---------- COCOKKAN DENGAN WHITELIST ROUTE ---------- */
$routes = panelRoutes();
if (!isset($routes[$route])) {
    http_response_code(404);
    header('Content-Type: text/html; charset=utf-8');
    exit('<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><title>404 Not Found</title></head>'
       . '<body style="margin:0;min-height:100vh;display:grid;place-items:center;background:#0f172a;color:#cbd5e1;font-family:system-ui,sans-serif;">'
       . '<div style="text-align:center"><h1 style="margin:0;font-size:3rem;color:#f8fafc;">404</h1>'
       . '<p style="margin:.5rem 0 0;color:#94a3b8;">Halaman tidak ditemukan.</p>'
       . '<p style="margin:1rem 0 0"><a href="' . htmlspecialchars(URL_LOGIN, ENT_QUOTES, 'UTF-8') . '" style="color:#38bdf8;text-decoration:none;font-weight:700;">← Ke Halaman Login</a></p>'
       . '</div></body></html>');
}

$entry  = $routes[$route];
$auth   = $entry['auth'] ?? 'admin';
$isJson = !empty($entry['json']);
$role   = (string) ($_SESSION['role'] ?? '');

/* ---------- PENJAGA ROLE TERPUSAT ---------- */
if ($auth === 'admin' && $role !== 'admin') {
    if ($isJson) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'error' => 'Unauthorized'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    header('Location: ' . URL_LOGIN);
    exit;
}

if ($auth === 'seller' && !in_array($role, ['seller', 'admin'], true)) {
    if ($isJson) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'message' => 'Sesi login berakhir. Silakan login kembali.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    header('Location: ' . URL_LOGIN);
    exit;
}

if ($auth === 'teknisi' && !in_array($role, ['teknisi', 'admin'], true)) {
    if ($isJson) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'message' => 'Akses khusus Teknisi/Admin. Silakan login kembali.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    header('Location: ' . URL_LOGIN);
    exit;
}

/* ---------- KOMPRESI GZIP UNTUK HALAMAN HTML ---------- */
if (!$isJson && $route !== 'invoice' && extension_loaded('zlib') && !ini_get('zlib.output_compression')) {
    ob_start('ob_gzhandler');
}

$targetFile = __DIR__ . '/' . ltrim($entry['file'], '/');
if (!is_file($targetFile)) {
    http_response_code(404);
    exit('Target modul tidak ditemukan.');
}

require $targetFile;
