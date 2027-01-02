<?php
/**
 * ==========================================================================
 * hotspot/bundle.php — Generator Paket Lengkap Hotspot MikroTik (.zip) per Router/Brand
 * URL : /hotspot/bundle.php?r=<slug>
 *
 * Fitur:
 *   - Membungkus seluruh template hotspot/ (login.html, status.html, logout.html,
 *     alogin.html, expired.html, invalid.html, not-allowed.html, harga-voucher.html,
 *     error.html, redirect.html, rlogin.html, radvert.html, md5.js, errors-indo.txt,
 *     css/, font/, img/, js/app.js, xml/) ke dalam 1 file ZIP siap upload ke MikroTik.
 *   - Otomatis mengganti Brand 2 warna, MT DNS, WA Admin, Link Portal Tagihan, dan
 *     API QRIS (?r=<slug>) sesuai router yang dipilih.
 *   - Mengabaikan file berat/tidak terpakai (jquery.js, PrayTimes.js, tv.html, KWH.png,
 *     ganteng.jpg, file .php) agar hemat ruang flash MikroTik.
 *   - Menggunakan ZipArchive jika tersedia, atau pure-PHP ZIP builder sebagai fallback.
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../db/routers.php';

$router = routerResolveActive();
$slug   = trim((string) ($router['slug'] ?? ''));
$rid    = (int) ($router['id'] ?? 0);

$brandRaw = trim((string) ($router['hotspot_dns'] ?: ($router['name'] ?: 'KWH@otspot')));
if (str_contains($brandRaw, '@')) {
    [$b1, $b2] = array_map('trim', explode('@', $brandRaw, 2));
} elseif (str_contains($brandRaw, ' ')) {
    [$b1, $b2] = array_map('trim', explode(' ', $brandRaw, 2));
    $b2 = $b2 !== '' ? (' ' . $b2) : '';
} elseif (strlen($brandRaw) > 3) {
    $b1 = substr($brandRaw, 0, 3);
    $b2 = substr($brandRaw, 3);
} else {
    $b1 = $brandRaw ?: 'DOiT';
    $b2 = '';
}
$brandPlain = trim($b1 . $b2) ?: 'DOiTWiFi';
$mtDns      = trim((string) ($router['mt_dns'] ?? '')) ?: 'hotspot.local';

$scheme = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') ? 'https' : 'http';
$host   = trim((string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
$hsDir  = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/hotspot/bundle.php'))), '/');
$rootDirUrl = rtrim(str_replace('\\', '/', dirname($hsDir)), '/');
if ($rootDirUrl === '.' || $rootDirUrl === '/') {
    $rootDirUrl = '';
}
$baseOrigin = $scheme . '://' . $host . $rootDirUrl;

$qsRouter  = $slug !== '' ? ('r=' . rawurlencode($slug)) : ($rid > 0 ? ('router=' . $rid) : '');
$apiBase   = $baseOrigin . '/shop/api.php' . ($qsRouter !== '' ? ('?' . $qsRouter) : '');
$portalUrl = $baseOrigin . '/Tagihan/index.php' . ($qsRouter !== '' ? ('?' . $qsRouter) : '');
$apkUrl    = $baseOrigin . '/Pelanggan/download_apk.php';

$waDigits = preg_replace('/\D+/', '', (string) ($router['wa_admin'] ?? '')) ?? '';
if ($waDigits === '') {
    $waDigits = '6288216096137';
} elseif (str_starts_with($waDigits, '0')) {
    $waDigits = '62' . substr($waDigits, 1);
}
$waDisplay = str_starts_with($waDigits, '62') ? ('0' . substr($waDigits, 2)) : $waDigits;

$safeSlug = preg_replace('/[^a-z0-9_-]+/i', '-', $slug !== '' ? $slug : strtolower($brandPlain)) ?? 'hotspot';
$safeSlug = trim($safeSlug, '-') ?: 'hotspot';

$esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

$replacements = [
    '{{BRAND_A}}'      => $esc($b1),
    '{{BRAND_B}}'      => $esc($b2),
    '{{BRAND_PLAIN}}'  => $esc($brandPlain),
    '{{ROUTER_SLUG}}'  => $esc($slug),
    '{{MT_DNS}}'       => $esc($mtDns),
    '{{API_ENDPOINT}}' => $apiBase,
    '{{PORTAL_URL}}'   => $portalUrl,
    '{{APK_URL}}'      => $apkUrl,
    '{{WA_DIGITS}}'    => $waDigits,
    '{{WA_DISPLAY}}'   => $esc($waDisplay),
];

// Daftar file template hotspot yang disertakan ke dalam ZIP (hemat flash MikroTik)
$includeFiles = [
    'login.html',
    'status.html',
    'logout.html',
    'alogin.html',
    'expired.html',
    'invalid.html',
    'not-allowed.html',
    'harga-voucher.html',
    'error.html',
    'errors-indo.txt',
    'redirect.html',
    'rlogin.html',
    'radvert.html',
    'md5.js',
    'favicon.png',
    'css/app.css',
    'css/style.css',
    'font/montserrat-regular-webfont.woff',
    'font/montserrat-regular-webfont.woff2',
    'img/bg1.jpg',
    'img/shocked.png',
    'img/stop.png',
    'img/thinking.png',
    'img/user.png',
    'js/app.js',
    'xml/alogin.html',
    'xml/error.html',
    'xml/flogout.html',
    'xml/login.html',
    'xml/logout.html',
    'xml/rlogin.html',
    'xml/WISPAccessGatewayParam.xsd',
];

$entries = [];
$baseDir = __DIR__;

foreach ($includeFiles as $rel) {
    $full = $baseDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
    if (!is_file($full) || !is_readable($full)) {
        continue;
    }
    $content = (string) file_get_contents($full);
    if (str_ends_with(strtolower($rel), '.html')) {
        $content = strtr($content, $replacements);
    }
    $entries[$rel] = $content;
}

// Tambah panduan singkat upload + Walled Garden
$hostOnly = preg_replace('/:\d+$/', '', $host) ?? $host;
$entries['CARA-UPLOAD.txt'] = implode("\r\n", [
    '============================================================',
    'PAKET HOTSPOT MIKROTIK — ' . $brandPlain,
    '============================================================',
    'Router / Slug : ' . ($router['name'] ?? $brandPlain) . ' (' . $safeSlug . ')',
    'MT DNS        : ' . $mtDns,
    'API QRIS      : ' . $apiBase,
    'Portal Tagihan: ' . $portalUrl,
    'WhatsApp Admin: ' . $waDisplay,
    '',
    '1. UPLOAD KE MIKROTIK:',
    '   - Ekstrak isi ZIP ini ke folder hotspot/ pada MikroTik (WinBox -> Files).',
    '   - Pastikan IP -> Hotspot -> Server Profiles -> HTML Directory mengarah ke folder tersebut.',
    '',
    '2. WAJIB ATUR WALLED GARDEN (agar beli voucher QRIS jalan sebelum login):',
    '   Jalankan di Terminal MikroTik:',
    '   /ip hotspot walled-garden add dst-host="' . $hostOnly . '" action=allow comment="DOiTWiFi Billing"',
    '   /ip hotspot walled-garden add dst-host="api.qrserver.com" action=allow comment="DOiTWiFi QRIS"',
    '============================================================',
]);

/**
 * Pure-PHP ZIP builder (store/uncompressed) — fallback jika ekstensi ZipArchive tidak aktif.
 * @param array<string,string> $files
 */
function hsBuildRawZip(array $files): string
{
    $data     = '';
    $central  = '';
    $offset   = 0;
    $count    = 0;

    foreach ($files as $name => $content) {
        $name   = str_replace('\\', '/', $name);
        $len    = strlen($content);
        $crc    = crc32($content);
        $nLen   = strlen($name);

        $localHeader = "\x50\x4b\x03\x04"
            . pack('v', 20)     // version needed
            . pack('v', 0)      // flags
            . pack('v', 0)      // compression: store
            . pack('v', 0)      // mod time
            . pack('v', 0)      // mod date
            . pack('V', $crc)
            . pack('V', $len)
            . pack('V', $len)
            . pack('v', $nLen)
            . pack('v', 0)
            . $name;

        $data .= $localHeader . $content;

        $central .= "\x50\x4b\x01\x02"
            . pack('v', 20)     // version made by
            . pack('v', 20)     // version needed
            . pack('v', 0)      // flags
            . pack('v', 0)      // compression: store
            . pack('v', 0)      // mod time
            . pack('v', 0)      // mod date
            . pack('V', $crc)
            . pack('V', $len)
            . pack('V', $len)
            . pack('v', $nLen)
            . pack('v', 0)      // extra len
            . pack('v', 0)      // comment len
            . pack('v', 0)      // disk start
            . pack('v', 0)      // internal attr
            . pack('V', 0)      // external attr
            . pack('V', $offset)
            . $name;

        $offset += strlen($localHeader) + $len;
        $count++;
    }

    $eocd = "\x50\x4b\x05\x06"
        . pack('v', 0)
        . pack('v', 0)
        . pack('v', $count)
        . pack('v', $count)
        . pack('V', strlen($central))
        . pack('V', $offset)
        . pack('v', 0);

    return $data . $central . $eocd;
}

$zipFileName = 'hotspot-' . $safeSlug . '.zip';
$zipBinary   = '';

if (class_exists('ZipArchive')) {
    $tmp = tempnam(sys_get_temp_dir(), 'hs_zip_');
    if ($tmp !== false) {
        $za = new ZipArchive();
        if ($za->open($tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE) === true) {
            foreach ($entries as $rel => $content) {
                $za->addFromString($rel, $content);
            }
            $za->close();
            $zipBinary = (string) @file_get_contents($tmp);
        }
        @unlink($tmp);
    }
}

if ($zipBinary === '') {
    $zipBinary = hsBuildRawZip($entries);
}

header('Content-Type: application/zip');
header('Content-Disposition: attachment; filename="' . $zipFileName . '"');
header('Content-Length: ' . strlen($zipBinary));
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
echo $zipBinary;
exit;
