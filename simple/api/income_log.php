<?php
declare(strict_types=1);

/**
 * income_log.php — Endpoint ringkas pencatatan aktivasi voucher dari MikroTik on-login.
 * Contoh panggil dari RouterOS:
 *   /tool fetch url="https://HOST/simple/api/income_log.php?k=TOKEN&u=$user&p=1500&r=2000&pr=1-HARI&c=$comment&d=$date&t=$time&rid=1" keep-result=no
 */

header('Content-Type: application/json; charset=UTF-8');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../config/router-config.php';
require_once __DIR__ . '/../../db/income_logs.php';

try {
    $expected = incomeLogIngestToken();
    $token    = trim((string) ($_REQUEST['k'] ?? ''));

    if ($token === '' || !hash_equals($expected, $token)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'error' => 'forbidden']);
        exit;
    }

    $username = trim((string) ($_REQUEST['u'] ?? ''));
    $amount   = max(0, (int) preg_replace('/[^\d]/', '', (string) ($_REQUEST['p'] ?? '0')));
    $retail   = max(0, (int) preg_replace('/[^\d]/', '', (string) ($_REQUEST['r'] ?? '0')));
    $profile  = trim((string) ($_REQUEST['pr'] ?? ''));
    $comment  = trim((string) ($_REQUEST['c'] ?? ''));
    $saleDate = incomeLogNormalizeDate((string) ($_REQUEST['d'] ?? '')) ?? date('Y-m-d');
    $saleTime = trim((string) ($_REQUEST['t'] ?? date('H:i:s')));
    $routerId = max(0, (int) ($_REQUEST['rid'] ?? (defined('ROUTER_ID') ? (int) ROUTER_ID : 0)));

    if ($username === '' || $amount <= 0) {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'invalid_payload']);
        exit;
    }

    $meta   = incomeLogParseSellerFromComment($comment);
    $seller = trim((string) ($_REQUEST['s'] ?? '')) ?: $meta['seller'];
    if ($retail <= 0 && $meta['retail'] > 0) {
        $retail = $meta['retail'];
    }

    $inserted = incomeLogUpsert([
        'router_id' => $routerId,
        'type'      => 'voucher',
        'sale_date' => $saleDate,
        'sale_time' => $saleTime,
        'username'  => $username,
        'amount'    => $amount,
        'retail'    => $retail,
        'seller'    => $seller,
        'profile'   => $profile,
    ]);

    echo json_encode(['ok' => true, 'inserted' => $inserted]);
} catch (Throwable $e) {
    error_log('income_log API error: ' . $e->getMessage());
    http_response_code(500);
    echo json_encode(['ok' => false, 'error' => 'server_error']);
}
