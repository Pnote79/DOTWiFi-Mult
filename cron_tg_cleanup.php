<?php
declare(strict_types=1);

/**
 * cron_tg_cleanup.php — Runner Auto-Delete Pesan & Notifikasi Telegram
 *
 * Aturan TTL:
 *   - Hasil Voucher Bot (selain menu utama home) : 30 menit
 *   - Semua Notifikasi Telegram                  : 24 jam
 *   - Kecuali: Pembelian Voucher Sukses & Traktir Coffee Sukses
 *
 * Cara pakai:
 *   1) Crontab Linux/Docker/cPanel (tiap 5 menit):
 *      *\/5 * * * * /usr/bin/php /path/to/DOiTWIFi/cron_tg_cleanup.php
 *   2) MikroTik Scheduler / HTTP Cron:
 *      https://domain-anda.com/cron_tg_cleanup.php?key=KUNCI_CRON
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');
set_time_limit(60);
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/db/tg_cleanup.php';

$isCli = (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg');

if (!$isCli) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

    $sentKey  = trim((string) ($_GET['key'] ?? $_POST['key'] ?? $_SERVER['HTTP_X_CRON_KEY'] ?? ''));
    $validKey = '';
    try {
        $pdo = db();
        $st  = $pdo->query("SELECT \"key\", \"value\" FROM app_settings WHERE \"key\" IN ('backup_cron_key', 'telegram_webhook_secret')");
        $map = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $map[(string) $r['key']] = trim((string) $r['value']);
        }
        $validKey = $map['backup_cron_key'] ?? $map['telegram_webhook_secret'] ?? '';
    } catch (Throwable) {
        $validKey = '';
    }

    if ($validKey === '' || $sentKey === '' || !hash_equals($validKey, $sentKey)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Akses ditolak: kunci cron tidak valid.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

try {
    $out = tgRunAutoCleanup(db(), 100, true);
    $out['ok']   = true;
    $out['time'] = date('Y-m-d H:i:s') . ' WIB';
    echo json_encode($out, ($isCli ? JSON_PRETTY_PRINT : 0) | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ($isCli ? PHP_EOL : '');
} catch (Throwable $e) {
    error_log('[cron_tg_cleanup] ' . $e->getMessage());
    if (!$isCli) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    } else {
        fwrite(STDERR, 'TG Cleanup error: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
}
