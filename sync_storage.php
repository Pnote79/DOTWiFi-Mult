<?php
declare(strict_types=1);

/**
 * sync_storage.php — Runner Server-Side Auto-Upload Privat Folder storage/
 *
 * Hanya memantau & mengunggah isi folder storage/ saat terdeteksi ada perubahan,
 * terenkripsi AES-256-GCM ke target privat (tersembunyi dari publik).
 *
 * Cara jalan di SERVER (bukan file .bat):
 *   1) Crontab Server (tiap 2 menit):
 *      */2 * * * * /usr/bin/php /path/to/DOiTWIFi/sync_storage.php
 *   2) Watcher Daemon Server (background, cek tiap 30 detik):
 *      php /path/to/DOiTWIFi/sync_storage.php --watch
 *   3) MikroTik Scheduler / Server HTTP Trigger (pakai kunci rahasia):
 *      https://domain-anda.com/sync_storage.php?key=KUNCI_RAHASIA
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');
set_time_limit(180);
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/config/router-config.php';
require_once __DIR__ . '/config/router-api.php';
require_once __DIR__ . '/db/storage_sync.php';

$isCli = (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg');
$cfg   = storageSyncGetConfig();

if (!$isCli) {
    $sentKey  = trim((string) ($_GET['key'] ?? $_POST['key'] ?? $_SERVER['HTTP_X_SYNC_KEY'] ?? ''));
    $validKey = trim((string) ($cfg['sync_cron_key'] ?? ''));

    // Sembunyikan sepenuhnya dari publik: kembalikan 404 jika tanpa kunci rahasia yang sah
    if ($validKey === '' || $sentKey === '' || !hash_equals($validKey, $sentKey)) {
        http_response_code(404);
        exit;
    }

    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

    $force = ((string) ($_GET['force'] ?? $_POST['force'] ?? '0') === '1');
    try {
        $res = storageSyncRunIfChanged('server_http', $force);
        echo json_encode([
            'ok'       => (bool) ($res['ok'] ?? false),
            'changed'  => (bool) ($res['changed'] ?? false),
            'uploaded' => (bool) ($res['uploaded'] ?? false),
            'reason'   => (string) ($res['reason'] ?? ''),
            'hash'     => (string) ($res['hash'] ?? ''),
            'message'  => (string) ($res['message'] ?? ''),
            'time'     => date('Y-m-d H:i:s') . ' WIB',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $e) {
        error_log('[sync_storage] ' . $e->getMessage());
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    }
    exit;
}

/* ---------- MODE CLI SERVER (CRON ATAU --watch DAEMON) ---------- */
$args  = $argv ?? [];
$watch = in_array('--watch', $args, true);
$force = in_array('--force', $args, true);

if ($watch) {
    set_time_limit(0);
    $sleepSec = 30;
    foreach ($args as $a) {
        if (str_starts_with((string) $a, '--interval=')) {
            $sleepSec = max(10, (int) substr((string) $a, 11));
        }
    }
    fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . " WIB] DOiTWiFi Storage Watcher aktif (interval {$sleepSec}s)...\n");
    while (true) {
        try {
            $res = storageSyncRunIfChanged('server_watch', false);
            if (!empty($res['changed'])) {
                fwrite(STDOUT, '[' . date('Y-m-d H:i:s') . ' WIB] ' . json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
            }
        } catch (Throwable $e) {
            fwrite(STDERR, '[' . date('Y-m-d H:i:s') . ' WIB] ERROR: ' . $e->getMessage() . "\n");
        }
        sleep($sleepSec);
    }
}

try {
    $res = storageSyncRunIfChanged('server_cron', $force);
    echo json_encode($res, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'Storage Sync Error: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
