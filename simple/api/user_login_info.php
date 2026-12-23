<?php
/**
 * ==========================================================================
 * user_login_info.php — API Detail Login Perangkat (HP/PC), IP & Lokasi User/Seller/Admin
 * Path                : simple/api/user_login_info.php (Route: /simple/rpc/user-login-info)
 * ==========================================================================
 */

declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/connect.php';
require_once __DIR__ . '/../../db/routers.php';
require_once __DIR__ . '/../../db/login_tracker.php';

session_ensure();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'admin') {
    http_response_code(401);
    echo json_encode(['ok' => false, 'message' => 'Unauthorized']);
    exit;
}

$userId = (int) ($_GET['user_id'] ?? 0);
if ($userId <= 0) {
    http_response_code(400);
    echo json_encode(['ok' => false, 'message' => 'ID user tidak valid.']);
    exit;
}

try {
    routerEnsureSchema(db());
    $detail = loginTrackerUserDetail($userId, 10);
    if ($detail === null) {
        http_response_code(404);
        echo json_encode(['ok' => false, 'message' => 'Akun tidak ditemukan.']);
        exit;
    }

    $isSuperAdmin = routerIsCurrentUserSuperAdmin();
    $activeRid    = defined('ROUTER_ID') && (int) ROUTER_ID > 0
        ? (int) ROUTER_ID
        : (int) ($_SESSION['active_router_id'] ?? $_SESSION['assigned_router_id'] ?? 1);
    $targetRid    = (int) ($detail['user']['router_id'] ?? 0);

    // Admin biasa hanya boleh melihat akun yang berada di router miliknya (atau dirinya sendiri)
    if (!$isSuperAdmin && $userId !== (int) ($_SESSION['user_id'] ?? 0) && $targetRid !== $activeRid) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Akses ditolak untuk router lain.']);
        exit;
    }

    echo json_encode([
        'ok'          => true,
        'user'        => $detail['user'],
        'login_count' => $detail['login_count'],
        'latest'      => $detail['latest'],
        'history'     => $detail['history'],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
}
