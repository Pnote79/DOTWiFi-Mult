<?php
declare(strict_types=1);

// Matikan display error agar tidak merusak format JSON
ini_set('display_errors', '0');
error_reporting(E_ALL);
date_default_timezone_set('Asia/Jakarta');

// Set header JSON di awal
header('Content-Type: application/json; charset=utf-8');
header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Methods: GET, POST, OPTIONS");
header("Access-Control-Allow-Headers: Content-Type");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(200);
    exit;
}

try {
    // Sesuaikan path include ke logic.php Anda
    require_once __DIR__ . '/logic.php';
    require_once __DIR__ . '/store.php';

    $action = $_GET['action'] ?? '';
    if (in_array($action, ['pay', 'buy', 'status', 'refresh'], true) && function_exists('orderSweepExpired')) {
        orderSweepExpired(900);
    }

    switch ($action) {
        case 'config':
            handleConfig();
            break;

        case 'get_paket':
            $jenis = (string) ($_GET['jenis'] ?? 'hotspot');
            jsonResponse(getPaketList($jenis));
            break;

        case 'search':
            handleSearch();
            break;

        case 'pay':
            handlePay();
            break;

        case 'buy':
            handleBuy();
            break;

        case 'status':
            handleStatus();
            break;

        case 'refresh':
            handleRefresh();
            break;

        case 'ticket':
            handleTicket();
            break;

        default:
            jsonResponse(['ok' => false, 'message' => 'Endpoint action tidak valid.'], 400);
    }
} catch (Throwable $e) {
    // Tangkap semua error fatal dan kembalikan dalam bentuk JSON
    http_response_code(500);
    echo json_encode([
        'ok' => false,
        'error' => true,
        'message' => 'Server Error: ' . $e->getMessage()
    ], JSON_UNESCAPED_UNICODE);
}