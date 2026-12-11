<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

// Header keamanan standar untuk halaman portal tagihan & voucher
if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header_remove('X-Powered-By');
}

$rootDir = dirname(__DIR__);

require_once $rootDir . '/db/install_guard.php';
if (doitNeedsInstall()) {
    $sn = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/Tagihan/index.php'));
    $td = rtrim(str_replace('\\', '/', dirname($sn)), '/');
    $rp = rtrim(str_replace('\\', '/', dirname($td)), '/');
    if ($rp === '.' || $rp === '\\') {
        $rp = '';
    }
    doitRedirectToInstaller($rp);
}

require_once $rootDir . '/shop/logic.php';

if (defined('APP_DEBUG') && APP_DEBUG && empty($_GET['action'])) {
    ini_set('display_errors', '1');
}

/* 1) Endpoint AJAX — berhenti di dalam jsonResponse() */
if (!empty($_GET['action'])) {
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    routeAjax();
}

/* 2) Data untuk view frontend (asset cache-busting berdasarkan filemtime, bukan time()) */
if (extension_loaded('zlib') && !ini_get('zlib.output_compression') && !headers_sent()) {
    ob_start('ob_gzhandler');
}

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache, must-revalidate');

$viewPath = is_file($rootDir . '/views/index.html')
    ? $rootDir . '/views/index.html'
    : $rootDir . '/index.html';

$assetVer = (string) (@filemtime($viewPath) ?: 1);

$scriptName = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/Tagihan/index.php'));
$tagihanDir = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
$rootParent = rtrim(str_replace('\\', '/', dirname($tagihanDir)), '/');
if ($rootParent === '.' || $rootParent === '\\') {
    $rootParent = '';
}
$baseHref = $rootParent . '/';

$portalApiEndpoint = $scriptName;
if (!empty($_GET['r'])) {
    $portalApiEndpoint .= '?r=' . rawurlencode(trim((string) $_GET['r']));
} elseif (!empty($_GET['router'])) {
    $portalApiEndpoint .= '?router=' . (int) $_GET['router'];
}
$appConfig = buildClientAppConfig($portalApiEndpoint);
$baseTag   = '<base href="' . htmlspecialchars($baseHref, ENT_QUOTES, 'UTF-8') . '">';
$configScript = '<script>window.APP_CONFIG = '
    . json_encode($appConfig, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG)
    . ';</script>';

/* 3) Render view frontend */

$html = file_get_contents($viewPath);
if ($html === false) {
    http_response_code(500);
    exit('Template index.html tidak ditemukan.');
}

// Sisipkan <base href="..."> tepat setelah <head> agar seluruh aset & tautan relatif mengarah ke root
if (str_contains($html, '<head>')) {
    $html = str_replace('<head>', "<head>\n" . $baseTag, $html);
}

if (str_contains($html, '{{APP_CONFIG}}')) {
    $html = str_replace('{{APP_CONFIG}}', $configScript, $html);
} elseif (str_contains($html, '</head>')) {
    $html = str_replace('</head>', $configScript . "\n</head>", $html);
} else {
    $html = $configScript . "\n" . $html;
}

echo str_replace('{{APP_VER}}', $assetVer, $html);
