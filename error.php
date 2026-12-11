<?php
/**
 * ==========================================================================
 * error.php — Generator Dinamis MikroTik Web Proxy error.html per Router/Brand
 * URL       : /error.php?r=<slug>          (tampil / preview langsung)
 * Download  : /error.php?r=<slug>&dl=1     (unduh file error.html siap upload ke MikroTik)
 *
 * Catatan MikroTik Web Proxy:
 *   - Ukuran file dijaga sangat ringkas (< 3 KB) agar tidak ditolak buffer Web Proxy.
 *   - Bebas karakter '$' (0 karakter dollar) agar tidak bentrok dengan parser variabel MikroTik.
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/db/routers.php';

$router = routerResolveActive();
$slug   = trim((string) ($router['slug'] ?? ''));
$rid    = (int) ($router['id'] ?? 0);

$brandRaw = trim((string) ($router['hotspot_dns'] ?: ($router['name'] ?: 'KWH@otspot')));
if (str_contains($brandRaw, '@')) {
    [$b1, $b2] = array_map('trim', explode('@', $brandRaw, 2));
} elseif (strlen($brandRaw) > 3) {
    $b1 = substr($brandRaw, 0, 3);
    $b2 = substr($brandRaw, 3);
} else {
    $b1 = $brandRaw ?: 'DOiT';
    $b2 = '';
}
$brandPlain = trim($b1 . $b2) ?: 'DOiTWiFi';

$scheme = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') ? 'https' : 'http';
$host = trim((string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
$dir  = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/error.php'))), '/');
if ($dir === '.' || $dir === '/') {
    $dir = '';
}

$portalUrl = $scheme . '://' . $host . $dir . '/Tagihan/index.php';
if ($slug !== '') {
    $portalUrl .= '?r=' . rawurlencode($slug);
} elseif ($rid > 0) {
    $portalUrl .= '?router=' . $rid;
}

$waDigits = preg_replace('/\D+/', '', (string) ($router['wa_admin'] ?? '')) ?? '';
if ($waDigits === '') {
    $waDigits = '6288216096137';
} elseif (str_starts_with($waDigits, '0')) {
    $waDigits = '62' . substr($waDigits, 1);
}

$esc = static fn(string $v): string => str_replace('$', '', htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'));
$jsUrl = str_replace(['\\', "'", '$'], ['\\\\', "\\'", ''], $portalUrl);

$html = "<!DOCTYPE html>\n"
    . "<html lang=\"id\">\n"
    . "<head>\n"
    . "<meta charset=\"UTF-8\">\n"
    . "<meta name=\"viewport\" content=\"width=device-width,initial-scale=1,viewport-fit=cover\">\n"
    . "<meta http-equiv=\"refresh\" content=\"0;url=" . $esc($portalUrl) . "\">\n"
    . "<title>" . $esc($brandPlain) . " - Portal Tagihan &amp; Layanan</title>\n"
    . "<style>\n"
    . "*{box-sizing:border-box}\n"
    . "body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;padding:18px;background:linear-gradient(160deg,#0f172a,#1e293b);font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif;color:#0f172a}\n"
    . ".card{width:100%;max-width:390px;background:#fff;border-radius:18px;overflow:hidden;box-shadow:0 20px 45px rgba(0,0,0,.35);text-align:center}\n"
    . ".hd{background:linear-gradient(135deg,#0f172a,#1e293b);padding:18px 20px;border-bottom:4px solid #2563eb;color:#fff}\n"
    . ".brand{font-size:22px;font-weight:900;letter-spacing:.2px}\n"
    . ".brand .a{color:#ef4444}\n"
    . ".brand .b{color:#fff}\n"
    . ".sub{font-size:12px;color:#cbd5e1;margin-top:3px}\n"
    . ".bd{padding:22px 20px 24px}\n"
    . ".sp{width:34px;height:34px;margin:0 auto 12px;border:3px solid #e2e8f0;border-top-color:#2563eb;border-radius:50%;animation:r .8s linear infinite}\n"
    . "@keyframes r{to{transform:rotate(360deg)}}\n"
    . "h1{margin:0 0 6px;font-size:17px;font-weight:800;color:#0f172a}\n"
    . "p{margin:0 0 16px;font-size:13px;color:#475569;line-height:1.5}\n"
    . ".btn{display:block;width:100%;padding:12px 14px;border-radius:11px;text-decoration:none;font-size:14px;font-weight:800;margin-bottom:9px}\n"
    . ".btn-p{background:linear-gradient(135deg,#2563eb,#0ea5e9);color:#fff}\n"
    . ".btn-w{background:#ecfdf5;color:#047857;border:1px solid #a7f3d0;margin-bottom:0}\n"
    . "</style>\n"
    . "<script>\n"
    . "(function(){\n"
    . "  var u='" . $jsUrl . "';\n"
    . "  try{window.location.replace(u);}catch(e){window.location.href=u;}\n"
    . "})();\n"
    . "</script>\n"
    . "</head>\n"
    . "<body>\n"
    . "<div class=\"card\">\n"
    . "  <div class=\"hd\">\n"
    . "    <div class=\"brand\"><span class=\"a\">" . $esc($b1) . "</span><span class=\"b\">" . $esc($b2) . "</span></div>\n"
    . "    <div class=\"sub\">Portal Tagihan &amp; Layanan Wi-Fi</div>\n"
    . "  </div>\n"
    . "  <div class=\"bd\">\n"
    . "    <div class=\"sp\"></div>\n"
    . "    <h1>Mengalihkan ke Portal Tagihan...</h1>\n"
    . "    <p>Jika halaman tidak berpindah otomatis, silakan tekan tombol di bawah untuk melihat status tagihan, pembayaran QRIS, atau beli voucher Wi-Fi.</p>\n"
    . "    <a class=\"btn btn-p\" href=\"" . $esc($portalUrl) . "\">Buka Portal Tagihan &amp; Voucher</a>\n"
    . "    <a class=\"btn btn-w\" href=\"https://wa.me/" . $esc($waDigits) . "\">Hubungi Admin via WhatsApp</a>\n"
    . "  </div>\n"
    . "</div>\n"
    . "</body>\n"
    . "</html>\n";

header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
if (!empty($_GET['dl'])) {
    header('Content-Disposition: attachment; filename="error.html"');
}
echo $html;
