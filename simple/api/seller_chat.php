<?php
/**
 * ==========================================================================
 * seller_chat.php — API Chat & Broadcast Admin ↔ Seller / Teknisi
 * Path            : simple/api/seller_chat.php (Route: /simple/rpc/seller-chat)
 * ==========================================================================
 */

declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/connect.php';
require_once __DIR__ . '/../../db/routers.php';
require_once __DIR__ . '/../../db/seller_chat.php';

session_ensure();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'admin') {
    http_response_code(401);
    echo json_encode(['ok' => false, 'message' => 'Unauthorized']);
    exit;
}

$pdo = routerEnsureSchema(db());
$activeRouterId = defined('ROUTER_ID') && (int) ROUTER_ID > 0
    ? (int) ROUTER_ID
    : (int) ($_SESSION['active_router_id'] ?? $_SESSION['assigned_router_id'] ?? 1);
if ($activeRouterId <= 0) {
    $activeRouterId = 1;
}

$adminId   = (int) ($_SESSION['user_id'] ?? 0);
$adminName = (string) ($_SESSION['username'] ?? 'Admin');

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$jsonIn = null;
if ($method === 'POST') {
    $raw = (string) file_get_contents('php://input');
    if ($raw !== '') {
        $dec = json_decode($raw, true);
        if (is_array($dec)) {
            $jsonIn = $dec;
        }
    }
}
$in     = is_array($jsonIn) ? array_merge($_POST, $jsonIn) : $_POST;
$action = trim((string) ($_GET['action'] ?? $in['action'] ?? 'inbox'));

try {
    if ($method === 'GET') {
        if ($action === 'inbox') {
            $data = sellerChatAdminInbox($activeRouterId);
            echo json_encode(['ok' => true] + $data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
        if ($action === 'thread') {
            $sellerId = (int) ($_GET['seller_id'] ?? 0);
            if ($sellerId <= 0) {
                http_response_code(400);
                echo json_encode(['ok' => false, 'message' => 'Seller tidak valid.']);
                exit;
            }
            $msgs = sellerChatAdminThread($activeRouterId, $sellerId, true, 100);
            echo json_encode(['ok' => true, 'messages' => $msgs], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            exit;
        }
        http_response_code(400);
        echo json_encode(['ok' => false, 'message' => 'Aksi GET tidak dikenal.']);
        exit;
    }

    if ($method !== 'POST') {
        http_response_code(405);
        echo json_encode(['ok' => false, 'message' => 'Method not allowed']);
        exit;
    }

    $csrf = (string) ($in['csrf_token'] ?? $in['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    $sessCsrf = (string) ($_SESSION['seller_csrf'] ?? '');
    if ($sessCsrf === '' || $csrf === '' || !hash_equals($sessCsrf, $csrf)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Token keamanan tidak valid. Muat ulang halaman.']);
        exit;
    }

    if ($action === 'reply') {
        $sellerId = (int) ($in['seller_id'] ?? 0);
        $message  = trim((string) ($in['message'] ?? ''));
        if ($sellerId <= 0 || $message === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'message' => 'Pilih seller dan isi pesan terlebih dahulu.']);
            exit;
        }
        $id = sellerChatSend($activeRouterId, $sellerId, $adminId, 'admin', $adminName, $message);
        $msgs = sellerChatAdminThread($activeRouterId, $sellerId, true, 100);
        echo json_encode(['ok' => true, 'id' => $id, 'messages' => $msgs], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    if ($action === 'broadcast') {
        $targetRole = trim((string) ($in['target_role'] ?? 'seller'));
        $message    = trim((string) ($in['message'] ?? ''));
        if ($message === '') {
            http_response_code(400);
            echo json_encode(['ok' => false, 'message' => 'Isi pesan broadcast tidak boleh kosong.']);
            exit;
        }
        $id = sellerChatBroadcast($activeRouterId, $adminId, $adminName, $targetRole, $message);
        $inbox = sellerChatAdminInbox($activeRouterId);
        echo json_encode([
            'ok'         => true,
            'id'         => $id,
            'message'    => 'Broadcast berhasil dikirim!',
            'broadcasts' => $inbox['broadcasts'],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'Aksi POST tidak dikenal.']);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
}
