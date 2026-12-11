<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

/**
 * webhook.php — Penerima mutasi/payments dari payhook.freehost.id.
 */

require_once __DIR__ . '/../config/router-config.php';
require_once __DIR__ . '/../config/router-api.php';
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/settle.php';

header('Content-Type: application/json; charset=utf-8');

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode([
        'status' => false,
        'message' => 'Method not allowed',
    ]);
    exit;
}

$rawInput = file_get_contents('php://input') ?: '';

$data = json_decode($rawInput, true);

if (!is_array($data)) {
    parse_str(urldecode($rawInput), $form);
    $data = is_array($form) && $form !== [] ? $form : $_POST;
}

// -------------------------------------------------------------------------
// 1. Verifikasi webhook
// -------------------------------------------------------------------------

if (
    defined('PAYHOOK_WEBHOOK_SECRET') &&
    trim((string)PAYHOOK_WEBHOOK_SECRET) !== ''
) {
    $providedSignature = trim((string)(
        $_SERVER['HTTP_X_PAYHOOK_SIGNATURE'] ??
        $_SERVER['HTTP_X_SIGNATURE'] ??
        $_SERVER['HTTP_X_HUB_SIGNATURE'] ??
        $data['signature'] ??
        $data['hash'] ??
        ''
    ));

    $expected = hash_hmac(
        'sha256',
        $rawInput,
        (string)PAYHOOK_WEBHOOK_SECRET
    );

    $normalizedProvided = strtolower(
        preg_replace('/^sha256=/i', '', $providedSignature) ?? ''
    );

    if (
        $normalizedProvided === '' ||
        !hash_equals(
            strtolower($expected),
            $normalizedProvided
        )
    ) {
        error_log('PayHook webhook signature invalid.');

        http_response_code(401);
        echo json_encode([
            'status' => false,
            'message' => 'Invalid webhook signature',
        ]);
        exit;
    }
}

// -------------------------------------------------------------------------
// 2. Normalisasi payload
// -------------------------------------------------------------------------

$statusRaw = strtolower(trim((string)(
    $data['status'] ??
    $data['payment_status'] ??
    $data['state'] ??
    ''
)));

$ignoredStates = [
    'pending',
    'waiting',
    'in_progress',
    'failed',
    'cancel',
    'cancelled',
    'expired',
];

if (in_array($statusRaw, $ignoredStates, true)) {
    http_response_code(200);
    echo json_encode([
        'status' => true,
        'message' => 'Status diterima tetapi belum lunas.',
    ]);
    exit;
}

$isPaidState = in_array($statusRaw, [
    '',
    'success',
    'successful',
    'paid',
    'completed',
    'complete',
    'settlement',
], true);

if (!$isPaidState) {
    http_response_code(200);
    echo json_encode([
        'status' => true,
        'message' => 'Status tidak dikenali, diabaikan.',
    ]);
    exit;
}

$amountReceived = (int)preg_replace(
    '/\D+/',
    '',
    (string)(
        $data['amount'] ??
        $data['nominal'] ??
        $data['value'] ??
        $data['total_amount'] ??
        0
    )
);

if ($amountReceived <= 0) {
    http_response_code(400);
    echo json_encode([
        'status' => false,
        'message' => 'Nominal mutasi tidak valid.',
    ]);
    exit;
}

$orderIdHint = trim((string)(
    $data['order_id'] ??
    $data['merchant_ref'] ??
    $data['reference'] ??
    $data['external_reference'] ??
    ''
));

$description = (string)(
    $data['description'] ??
    $data['note'] ??
    $data['message'] ??
    ''
);

error_log(
    'PayHook incoming: amount=' . $amountReceived .
    ' order_hint=' . $orderIdHint .
    ' description=' . $description
);

// -------------------------------------------------------------------------
// 3. Cari order
// -------------------------------------------------------------------------

$order = null;

// Prioritas 1: order ID eksplisit dari payload.
if ($orderIdHint !== '') {
    $order = orderFindById($orderIdHint);
}

// Prioritas 2: order ID di dalam seluruh payload.
if ($order === null) {
    foreach ($data as $value) {
        if (
            is_string($value) &&
            preg_match(
                '/\b(?:KWH|BUY|TOP)-[A-Za-z0-9_-]+\b/',
                $value,
                $matches
            ) === 1
        ) {
            $order = orderFindById($matches[0]);

            if ($order !== null) {
                break;
            }
        }
    }
}

// Prioritas 3: pencocokan nominal unik.
if ($order === null) {
    $order = orderFindPendingByAmount($amountReceived);
}

if ($order === null) {
    // Cek apakah mutasi ini cocok dengan aktivasi QRIS Traktir Coffee di install.php
    try {
        if (!defined('COFFEE_LIB_ONLY')) {
            define('COFFEE_LIB_ONLY', true);
        }
        $coffeeLib = __DIR__ . '/coffee_check.php';
        if (is_file($coffeeLib)) {
            require_once $coffeeLib;
            if (function_exists('coffeeRecordIncomingPayment')) {
                $cof = coffeeRecordIncomingPayment($amountReceived, $description, $rawInput);
                if (!empty($cof['matched'])) {
                    http_response_code(200);
                    echo json_encode([
                        'status'  => true,
                        'message' => 'Pembayaran aktivasi Traktir Coffee diterima & terverifikasi.',
                        'token'   => $cof['token'],
                        'amount'  => $cof['amount'],
                    ]);
                    exit;
                }
            }
        }
    } catch (Throwable $e) {
        error_log('PayHook coffee check exception: ' . $e->getMessage());
    }

    error_log(
        'PayHook unmatched: ' . $amountReceived .
        ' payload=' . $rawInput
    );

    http_response_code(404);
    echo json_encode([
        'status' => false,
        'message' =>
            'Tidak ada transaksi pending dengan nominal tersebut.',
    ]);
    exit;
}

// -------------------------------------------------------------------------
// 4. Validasi nominal
// -------------------------------------------------------------------------

$orderTotal = (int)($order['total'] ?? 0);

if ($orderTotal !== $amountReceived) {
    error_log(sprintf(
        'PayHook amount mismatch: order=%s expected=%d received=%d',
        (string)$order['order_id'],
        $orderTotal,
        $amountReceived
    ));

    http_response_code(400);
    echo json_encode([
        'status' => false,
        'message' => 'Nominal tidak cocok dengan transaksi.',
    ]);
    exit;
}

// -------------------------------------------------------------------------
// 5. Settlement
// -------------------------------------------------------------------------

try {
    $result = settlePaid(
        $order,
        $amountReceived,
        'payhook-webhook'
    );

    if (!empty($result['ok'])) {
        http_response_code(200);
        echo json_encode([
            'status' => true,
            'message' => $result['already_paid'] ?? false
                ? 'Transaksi sudah pernah diproses.'
                : 'Mutasi cocok. Transaksi berhasil dilunasi.',
            'order_id' => $result['order_id'] ?? $order['order_id'],
            'voucher' => $result['voucher'] ?? null,
        ]);
        exit;
    }

    http_response_code(500);
    echo json_encode([
        'status' => false,
        'message' => $result['message'] ??
            'Gagal memproses settlement sistem.',
    ]);
} catch (Throwable $e) {
    error_log('PayHook settlement exception: ' . $e->getMessage());

    http_response_code(500);
    echo json_encode([
        'status' => false,
        'message' => 'Internal server error.',
    ]);
}