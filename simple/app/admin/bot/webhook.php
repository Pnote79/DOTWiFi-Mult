<?php
/**
 * ==========================================================================
 * webhook.php — Telegram Bot Endpoint (Mode 1: HTTPS Webhook)
 * Path    : simple/app/admin/bot/webhook.php
 * Route   : POST /simple/bot/webhook  (dikelola lewat simple/index.php)
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../../includes/route_guard.php';
require_once __DIR__ . '/_handler.php';

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'error' => 'Method Not Allowed']);
    exit;
}

try {
    $pdo = db();
    $cfg = botLoadConfig($pdo);

    if ($cfg['token'] === '') {
        http_response_code(503);
        echo json_encode(['ok' => false, 'error' => 'Bot token belum dikonfigurasi']);
        exit;
    }

    // Validasi header rahasia resmi Telegram (X-Telegram-Bot-Api-Secret-Token)
    $expectedSecret = (string) ($cfg['webhook_secret'] ?? '');
    $receivedSecret = (string) ($_SERVER['HTTP_X_TELEGRAM_BOT_API_SECRET_TOKEN'] ?? '');
    if ($receivedSecret === '' && function_exists('getallheaders')) {
        foreach (getallheaders() as $hKey => $hVal) {
            if (strcasecmp((string) $hKey, 'X-Telegram-Bot-Api-Secret-Token') === 0) {
                $receivedSecret = trim((string) $hVal);
                break;
            }
        }
    }
    if ($expectedSecret === '' || $receivedSecret === '' || !hash_equals($expectedSecret, $receivedSecret)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'Invalid secret token']);
        exit;
    }

    $rawBody = file_get_contents('php://input');
    $update  = is_string($rawBody) ? json_decode($rawBody, true) : null;

    if (!is_array($update) || !isset($update['update_id'])) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Payload update tidak valid']);
        exit;
    }

    botProcessUpdate($update, $pdo, $cfg);

    http_response_code(200);
    echo json_encode(['ok' => true]);
} catch (Throwable $e) {
    error_log('[bot-webhook] error: ' . $e->getMessage());
    // Tetap balas 200 setelah log agar Telegram tidak melakukan retry loop tak berujung
    http_response_code(200);
    echo json_encode(['ok' => true]);
}
