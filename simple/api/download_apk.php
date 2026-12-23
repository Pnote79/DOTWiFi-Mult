<?php
/**
 * ==========================================================================
 * download_apk.php — Unduh File APK Aplikasi Android DOiTWiFi
 * Path             : simple/api/download_apk.php (Route: /simple/download-apk)
 * ==========================================================================
 */

declare(strict_types=1);

$rootDir = dirname(__DIR__, 2);
$candidates = [
    $rootDir . '/android-mobile/app/build/outputs/apk/release/app-release.apk',
    $rootDir . '/android-mobile/app/build/outputs/apk/debug/app-debug.apk',
    $rootDir . '/storage/doitwifi-mobile.apk',
];

$apkPath = null;
foreach ($candidates as $p) {
    if (is_file($p) && is_readable($p) && filesize($p) > 0) {
        $apkPath = $p;
        break;
    }
}

if ($apkPath === null) {
    http_response_code(404);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'File APK belum tersedia di server.';
    exit;
}

$size = (int) filesize($apkPath);
header('Content-Description: File Transfer');
header('Content-Type: application/vnd.android.package-archive');
header('Content-Disposition: attachment; filename="DOiTWiFi-Mobile.apk"');
header('Content-Transfer-Encoding: binary');
header('Expires: 0');
header('Cache-Control: must-revalidate');
header('Pragma: public');
header('Content-Length: ' . $size);

if (ob_get_level() > 0) {
    @ob_end_clean();
}
readfile($apkPath);
exit;
