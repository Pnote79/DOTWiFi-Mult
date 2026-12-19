<?php
/**
 * ==========================================================================
 * botpoll.php — Telegram Bot Runner (Mode 2: CLI Long-Polling + SQLite)
 * Path    : simple/app/admin/bot/botpoll.php
 * Jalankan: php simple/app/admin/bot/botpoll.php
 * Opsi    : --no-delete-webhook  (jangan hapus webhook otomatis saat start)
 * ==========================================================================
 */

declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'Forbidden: jalankan botpoll.php hanya melalui CLI (php simple/app/admin/bot/botpoll.php).';
    exit;
}

error_reporting(E_ALL);
ini_set('display_errors', '1');
date_default_timezone_set('Asia/Jakarta');
set_time_limit(0);
ini_set('memory_limit', '256M');
gc_enable();

require_once __DIR__ . '/_handler.php';

$args            = $argv ?? [];
$noDeleteWebhook = in_array('--no-delete-webhook', $args, true);

$pdo = db();
$cfg = botLoadConfig($pdo);

if ($cfg['token'] === '') {
    fwrite(STDERR, "[ERROR] Bot Token Telegram belum diisi di database (app_settings / Settings Admin).\n");
    exit(1);
}

// Telegram tidak mengizinkan getUpdates saat Webhook masih aktif
if (!$noDeleteWebhook) {
    $del = botRequest('deleteWebhook', ['drop_pending_updates' => 'false'], $cfg, 15);
    if (!empty($del['ok'])) {
        botSettingSet($pdo, 'telegram_bot_mode', 'polling');
        echo "[INFO] Webhook dinonaktifkan otomatis — beralih ke mode Long-Polling.\n";
    }
}

echo "🚀 {$cfg['brand']} Bot Aktif (Mode: Long-Polling CLI + SQLite)...\n";
echo "   Tekan Ctrl+C untuk berhenti.\n";

$running = true;
if (function_exists('pcntl_signal')) {
    pcntl_async_signals(true);
    pcntl_signal(SIGINT, static function () use (&$running): void {
        echo "\n[INFO] Menghentikan bot...\n";
        $running = false;
    });
    pcntl_signal(SIGTERM, static function () use (&$running): void {
        echo "\n[INFO] Menghentikan bot...\n";
        $running = false;
    });
}

$offset         = 0;
$lastConfigLoad = time();

while ($running) {
    // Segarkan konfigurasi SQLite tiap 60 detik (token/router baru langsung berlaku tanpa restart)
    if (time() - $lastConfigLoad >= 60) {
        $cfg            = botLoadConfig($pdo);
        $lastConfigLoad = time();
        if ($cfg['token'] === '') {
            fwrite(STDERR, "[WARN] Bot Token kosong di database, menunggu 10 detik...\n");
            sleep(10);
            continue;
        }
    }

    // Auto-hapus pesan hasil voucher (30 menit) & notifikasi (24 jam) secara berkala
    if (function_exists('tgRunAutoCleanup')) {
        $cleanRes = tgRunAutoCleanup($pdo, 40, false, $cfg['token'], $cfg['api_url']);
        if (!empty($cleanRes['deleted'])) {
            echo '[' . date('H:i:s') . "] Auto-cleanup menghapus {$cleanRes['deleted']} pesan Telegram.\n";
        }
    }

    $updates = botRequest('getUpdates', [
        'offset'          => $offset,
        'timeout'         => 30,
        'allowed_updates' => json_encode(['message', 'callback_query']),
    ], $cfg, 45);

    if (empty($updates['ok'])) {
        $desc = (string) ($updates['description'] ?? 'Koneksi bermasalah');
        fwrite(STDERR, '[' . date('H:i:s') . "] getUpdates error: {$desc}\n");
        sleep(3);
        continue;
    }

    $results = $updates['result'] ?? [];
    if (!is_array($results) || empty($results)) {
        continue;
    }

    foreach ($results as $upd) {
        if (!is_array($upd) || !isset($upd['update_id'])) {
            continue;
        }
        $offset = ((int) $upd['update_id']) + 1;

        try {
            botProcessUpdate($upd, $pdo, $cfg);
        } catch (Throwable $e) {
            fwrite(STDERR, '[' . date('H:i:s') . '] Handler error: ' . $e->getMessage() . "\n");
            error_log('[bot-poll] handler error: ' . $e->getMessage());
        }
    }
}

echo "[INFO] Bot berhenti dengan aman.\n";
