<?php
/**
 * generate.php — Endpoint AJAX & handler generate voucher langsung
 * menggunakan saldo seller (SQLite users.balance + MikroTik RouterOS API).
 *
 * Actions (POST/GET):
 *   - POST action=generate (default) : generate 1..20 voucher & potong saldo seller
 *   - GET  action=state              : ambil saldo, stats, riwayat voucher, tagihan & notifikasi terbaru
 *   - GET  action=mt_vouchers        : riwayat voucher live dari MikroTik
 *   - GET/POST action=bill_search    : cek tagihan bulanan pelanggan (Simple Queue MikroTik)
 *   - POST action=bill_pay           : bayar tagihan bulanan potong saldo seller & terbitkan kwitansi
 *   - POST action=mark_read          : tandai notifikasi topup sudah dibaca
 *   - GET  action=topup_qris_status  : cek status real-time top up saldo via QRIS
 *   - POST action=topup_qris         : buat tagihan QRIS top up saldo seller otomatis
 *   - POST action=deposit            : catat permintaan deposit ke Dashboard Admin & kirim notif Telegram
 *   - POST action=update_profile     : ubah No. WA / password seller
 */

declare(strict_types=1);

// Tangkap semua fatal error & uncaught exception agar selalu mengembalikan JSON informatif
set_exception_handler(static function (Throwable $e): void {
    error_log(sprintf('[seller/generate] %s @ %s:%d', $e->getMessage(), $e->getFile(), $e->getLine()));
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode([
        'ok'      => false,
        'message' => 'Server Error: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
});

register_shutdown_function(static function (): void {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        error_log(sprintf('[seller/generate shutdown] %s @ %s:%d', $err['message'], $err['file'], $err['line']));
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'ok'      => false,
            'message' => 'Fatal Error: ' . $err['message'] . ' (' . basename((string) $err['file']) . ':' . $err['line'] . ')',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
});

require_once __DIR__ . '/../admin/dashboard/mikrotik_helper.php';
require_once __DIR__ . '/_bootstrap.php';
require_once __DIR__ . '/../../../db/agenda.php';
require_once __DIR__ . '/../admin/income/_helpers.php';

$seller = sellerRequireAuth(true);
$pdo    = db();
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
$action = trim((string) ($_GET['action'] ?? $_POST['action'] ?? ''));

$rawBody = file_get_contents('php://input') ?: '';
$jsonIn  = json_decode($rawBody, true);
$in      = is_array($jsonIn) ? array_merge($_POST, $jsonIn) : $_POST;

if ($action === '' && isset($in['action'])) {
    $action = trim((string) $in['action']);
}
if ($action === '') {
    $action = ($method === 'GET') ? 'state' : 'generate';
}

/* ============================================================================
 * 1. GET state — refresh saldo, stats, voucher terbaru, & notifikasi topup
 * ============================================================================ */
if ($action === 'state') {
    $uid      = (int) $seller['id'];
    $stats    = sellerGetStats($pdo, $uid);
    $logs     = sellerGetRecentVouchers($pdo, $uid, 40);
    $topups   = sellerGetTopupLogs($pdo, $uid, 15);
    $billings = sellerGetRecentBillings($pdo, $uid, 30);
    $unread   = count(array_filter($topups, static fn($r) => (int) ($r['is_read'] ?? 1) === 0));
    $chatRid  = max(1, (int) ($seller['router_id'] ?? (defined('ROUTER_ID') ? ROUTER_ID : 1)));
    $chatUnr  = 0;
    try {
        require_once dirname(__DIR__, 3) . '/db/seller_chat.php';
        $chatUnr = sellerChatUnreadForSeller($chatRid, $uid);
    } catch (Throwable) {
        $chatUnr = 0;
    }

    sellerJsonOut([
        'ok'          => true,
        'balance'     => (int) $seller['balance'],
        'username'    => (string) $seller['username'],
        'phone'       => (string) ($seller['phone'] ?? ''),
        'stats'       => $stats,
        'vouchers'    => $logs,
        'topups'      => $topups,
        'billings'    => $billings,
        'unread'      => $unread,
        'chat_unread' => $chatUnr,
        'brand'       => sellerBrandName(),
        'dns'         => sellerHotspotDns(),
        'voucher_tpl' => sellerVoucherTemplateConfig(),
    ]);
}

/* ============================================================================
 * 1a. GET chat_list — ambil chat seller <-> admin & pengumuman broadcast admin
 * ============================================================================ */
if ($action === 'chat_list') {
    require_once dirname(__DIR__, 3) . '/db/seller_chat.php';
    $chatRid  = max(1, (int) ($seller['router_id'] ?? (defined('ROUTER_ID') ? ROUTER_ID : 1)));
    $markRead = !empty($_GET['mark_read']);
    $chatData = sellerChatForSeller($chatRid, (int) $seller['id'], $markRead, 80);
    sellerJsonOut(['ok' => true] + $chatData);
}

/* ============================================================================
 * 1b. GET mt_vouchers — riwayat voucher live dari MikroTik (/ip/hotspot/user & /system/script)
 * ============================================================================ */
if ($action === 'mt_vouchers') {
    $mt = sellerFetchMikrotikVouchers($pdo, (string) $seller['username']);
    sellerJsonOut([
        'ok'       => $mt['ok'],
        'source'   => $mt['source'],
        'message'  => $mt['error'] ?? '',
        'seller'   => (string) $seller['username'],
        'counts'   => $mt['counts'],
        'vouchers' => $mt['vouchers'],
    ], $mt['ok'] ? 200 : 502);
}

/* ============================================================================
 * 1c. GET/POST bill_search — Cek Tagihan Bulanan Pelanggan dari Simple Queue MikroTik
 * ============================================================================ */
if ($action === 'bill_search') {
    $q = trim((string) ($_GET['q'] ?? $in['q'] ?? ''));
    if ($q === '') {
        sellerJsonOut(['ok' => false, 'message' => 'Masukkan ID pelanggan, nama, No. WA, atau IP.'], 400);
    }

    $qLower   = strtolower($q);
    $qDigits  = preg_replace('/\D+/', '', $q) ?? '';
    $qWa      = normalizeWaDigits($q);
    $qMaxDig  = max(3, billingIdLength());
    $qSuffix  = ($qDigits !== '' && strlen($qDigits) <= $qMaxDig)
        ? billingFormatCustomerId($qDigits)
        : '';

    $defaultParent = getDefaultQueueParentFromDb();

    try {
        $allQueues = withRouterLock(static function (): array {
            $res = api('/queue/simple/print', [
                '=.proplist=.id,name,parent,target,max-limit,comment,bytes',
            ]);
            return is_array($res) ? $res : [];
        });
    } catch (Throwable $e) {
        error_log('seller bill_search router error: ' . $e->getMessage());
        sellerJsonOut([
            'ok'      => false,
            'message' => 'Gagal membaca tagihan dari MikroTik: ' . $e->getMessage(),
        ], 502);
    }

    $matches = [];
    foreach ($allQueues as $row) {
        $qId     = getQueryValue($row, '.id');
        $qName   = getQueryValue($row, 'name');
        $qParent = getQueryValue($row, 'parent');
        $qTarget = getQueryValue($row, 'target');
        $qCmt    = getQueryValue($row, 'comment');
        $qMax    = formatMaxLimit(getQueryValue($row, 'max-limit'));

        if ($qId === '' || $qName === '') {
            continue;
        }
        if ($defaultParent !== '' && $qParent !== $defaultParent) {
            continue;
        }

        $parsed = parseQueueComment($qCmt);
        if ($parsed === null) {
            continue;
        }

        $host        = getQueueHost($qTarget);
        $custId      = sellerIpSuffix($host);
        $displayName = sellerCleanCustomerName($qName);
        $phoneRaw    = (string) ($parsed['phone'] ?? '');
        $phoneNorm   = normalizeWaDigits($phoneRaw);

        $score = 0;
        if ($qSuffix !== '' && $custId !== '' && $custId === $qSuffix) {
            $score = 100;
        } elseif ($host !== '' && strtolower($host) === $qLower) {
            $score = 95;
        } elseif ($qWa !== '' && $phoneNorm !== '' && ($phoneNorm === $qWa || str_ends_with($phoneNorm, $qDigits))) {
            $score = 90;
        } elseif (str_contains(strtolower($qName), $qLower) || str_contains(strtolower($displayName), $qLower)) {
            $score = 70;
        } elseif ($host !== '' && str_contains(strtolower($host), $qLower)) {
            $score = 60;
        } elseif ($qDigits !== '' && strlen($qDigits) >= 4 && $phoneRaw !== '' && str_contains(preg_replace('/\D+/', '', $phoneRaw) ?? '', $qDigits)) {
            $score = 55;
        }

        if ($score === 0) {
            continue;
        }

        $status    = (string) $parsed['status'];
        $isPaid    = $status === 'l';
        $priceRp   = max(0, (int) $parsed['field1']) * 1000;
        $amountRp  = max(0, queueIncomeAmount($parsed));
        $dueDate   = (string) ($parsed['date'] ?? '');
        $statusLbl = match ($status) {
            'l'     => 'LUNAS',
            'i'     => 'ISOLIR',
            default => 'BELUM BAYAR',
        };

        $invMeta = buildRowInvoiceMeta([
            'name'   => $qName,
            'host'   => $host,
            'target' => $qTarget,
            'phone'  => $phoneRaw,
            'date'   => $dueDate,
            'amount' => $isPaid ? $priceRp : $amountRp,
            'paid'   => $isPaid,
            'status' => $status,
            'seller' => (string) $seller['username'],
        ]);

        $matches[] = [
            '_score'       => $score,
            'queue_id'     => $qId,
            'queue_name'   => $qName,
            'display_name' => $displayName,
            'customer_id'  => $custId,
            'host'         => $host,
            'target'       => $qTarget,
            'parent'       => $qParent,
            'max_limit'    => $qMax,
            'phone'        => $phoneRaw,
            'price_rp'     => $priceRp,
            'amount_rp'    => $amountRp,
            'due_date'     => $dueDate,
            'status'       => $status,
            'status_label' => $statusLbl,
            'paid'         => $isPaid,
            'invoice_url'  => $invMeta['view_url'],
            'invoice_pdf'  => $invMeta['pdf_dl_url'],
            'wa_digits'    => $invMeta['wa_digits'],
            'wa_msg'       => $invMeta['wa_msg'],
        ];
    }

    usort($matches, static function (array $a, array $b): int {
        if ($a['_score'] !== $b['_score']) {
            return $b['_score'] <=> $a['_score'];
        }
        if ($a['paid'] !== $b['paid']) {
            return $a['paid'] <=> $b['paid']; // belum bayar dulu
        }
        return strcmp((string) $a['queue_name'], (string) $b['queue_name']);
    });

    $matches = array_slice($matches, 0, 15);
    foreach ($matches as &$m) {
        unset($m['_score']);
    }
    unset($m);

    sellerJsonOut([
        'ok'      => true,
        'query'   => $q,
        'count'   => count($matches),
        'items'   => $matches,
        'balance' => (int) $seller['balance'],
    ]);
}

/* ============================================================================
 * 1d. GET topup_qris_status — Cek status pembayaran QRIS Top Up Saldo Seller
 * ============================================================================ */
if ($action === 'topup_qris_status') {
    $orderId = trim((string) ($_GET['order_id'] ?? $in['order_id'] ?? ''));
    if ($orderId === '') {
        sellerJsonOut(['ok' => false, 'message' => 'Order ID tidak valid.'], 400);
    }

    require_once __DIR__ . '/../../../shop/store.php';
    $order = orderFindById($orderId);
    if (
        $order === null
        || strtolower((string) ($order['kind'] ?? '')) !== 'topup'
        || (int) ($order['client_id'] ?? 0) !== (int) $seller['id']
    ) {
        sellerJsonOut(['ok' => false, 'message' => 'Order top up tidak ditemukan.'], 404);
    }

    $status    = strtolower(trim((string) ($order['status'] ?? 'pending')));
    $expiresAt = trim((string) ($order['expires_at'] ?? ''));
    $remainSec = $expiresAt !== '' ? max(0, (int) strtotime($expiresAt) - time()) : 0;

    if ($status === 'pending' && $expiresAt !== '' && $remainSec <= 0) {
        $status = 'expired';
        try {
            orderUpdate($orderId, ['status' => 'expired']);
        } catch (Throwable) {
        }
    }

    $uid = (int) $seller['id'];
    $resp = [
        'ok'             => true,
        'order_id'       => $orderId,
        'status'         => $status,
        'base_amount'    => (int) preg_replace('/\D+/', '', (string) ($order['price'] ?? '0')),
        'total'          => (int) ($order['total'] ?? 0),
        'paid_amount'    => (int) ($order['paid_amount'] ?? 0),
        'paid_at'        => (string) ($order['paid_at'] ?? ''),
        'expires_at'     => $expiresAt,
        'remain_seconds' => $remainSec,
    ];

    if ($status === 'paid') {
        $stBal = $pdo->prepare('SELECT balance FROM users WHERE id = :id LIMIT 1');
        $stBal->execute([':id' => $uid]);
        $freshBal = (int) $stBal->fetchColumn();
        $topups   = sellerGetTopupLogs($pdo, $uid, 15);
        $resp['balance'] = $freshBal;
        $resp['stats']   = sellerGetStats($pdo, $uid);
        $resp['topups']  = $topups;
        $resp['unread']  = count(array_filter($topups, static fn($r) => (int) ($r['is_read'] ?? 1) === 0));
    }

    sellerJsonOut($resp);
}

if ($method !== 'POST') {
    sellerJsonOut(['ok' => false, 'message' => 'Metode tidak diizinkan.'], 405);
}

$csrf = (string) ($in['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
if (!sellerVerifyCsrf($csrf)) {
    sellerJsonOut(['ok' => false, 'message' => 'Token keamanan kedaluwarsa. Muat ulang halaman.'], 403);
}

/* ============================================================================
 * 2. POST mark_read — tandai notifikasi topup dibaca
 * ============================================================================ */
if ($action === 'mark_read') {
    try {
        $st = $pdo->prepare('UPDATE topup_logs SET is_read = 1 WHERE user_id = :uid AND is_read = 0');
        $st->execute([':uid' => (int) $seller['id']]);
    } catch (Throwable $e) {
        // abaikan bila tabel belum punya data
    }
    sellerJsonOut(['ok' => true]);
}

/* ============================================================================
 * 2b. POST chat_send & chat_read — kirim pesan ke Admin / tandai dibaca
 * ============================================================================ */
if ($action === 'chat_send') {
    require_once dirname(__DIR__, 3) . '/db/seller_chat.php';
    $msg = trim((string) ($in['message'] ?? ''));
    if ($msg === '') {
        sellerJsonOut(['ok' => false, 'message' => 'Pesan tidak boleh kosong.'], 400);
    }
    $chatRid = max(1, (int) ($seller['router_id'] ?? (defined('ROUTER_ID') ? ROUTER_ID : 1)));
    sellerChatSend($chatRid, (int) $seller['id'], (int) $seller['id'], 'seller', (string) $seller['username'], $msg);
    $chatData = sellerChatForSeller($chatRid, (int) $seller['id'], true, 80);
    sellerJsonOut(['ok' => true] + $chatData);
}

if ($action === 'chat_read') {
    require_once dirname(__DIR__, 3) . '/db/seller_chat.php';
    $chatRid  = max(1, (int) ($seller['router_id'] ?? (defined('ROUTER_ID') ? ROUTER_ID : 1)));
    $chatData = sellerChatForSeller($chatRid, (int) $seller['id'], true, 80);
    sellerJsonOut(['ok' => true] + $chatData);
}

/* ============================================================================
 * 3. POST update_profile — ubah No. WA & password seller
 * ============================================================================ */
if ($action === 'update_profile') {
    $phone   = trim((string) ($in['phone'] ?? ''));
    $newPass = (string) ($in['password'] ?? '');

    if ($newPass !== '' && strlen($newPass) < 6) {
        sellerJsonOut(['ok' => false, 'message' => 'Password baru minimal 6 karakter.'], 400);
    }

    try {
        if ($newPass !== '') {
            $st = $pdo->prepare('UPDATE users SET phone = :p, password_hash = :h WHERE id = :id');
            $st->execute([
                ':p'  => $phone,
                ':h'  => password_hash($newPass, PASSWORD_BCRYPT),
                ':id' => (int) $seller['id'],
            ]);
        } else {
            $st = $pdo->prepare('UPDATE users SET phone = :p WHERE id = :id');
            $st->execute([
                ':p'  => $phone,
                ':id' => (int) $seller['id'],
            ]);
        }
        sellerJsonOut(['ok' => true, 'message' => 'Profil berhasil diperbarui.', 'phone' => $phone]);
    } catch (Throwable $e) {
        error_log('seller update_profile: ' . $e->getMessage());
        sellerJsonOut(['ok' => false, 'message' => 'Gagal memperbarui profil.'], 500);
    }
}

/* ============================================================================
 * 3b. POST bill_pay — Bayar Tagihan Bulanan dengan Potong Saldo Seller + Kwitansi
 * ============================================================================ */
if ($action === 'bill_pay') {
    $queueId = trim((string) ($in['queue_id'] ?? ''));
    if ($queueId === '') {
        sellerJsonOut(['ok' => false, 'message' => 'ID Queue tagihan tidak valid.'], 400);
    }

    // 1. Baca data tagihan terbaru dari MikroTik
    try {
        $queue = withRouterLock(static function () use ($queueId): ?array {
            $res = api('/queue/simple/print', ['?.id=' . $queueId]);
            if (is_array($res) && !empty($res[0]['.id'])) {
                return $res[0];
            }
            return null;
        });
    } catch (Throwable $e) {
        error_log('seller bill_pay lookup error: ' . $e->getMessage());
        sellerJsonOut(['ok' => false, 'message' => 'Gagal menghubungi router MikroTik: ' . $e->getMessage()], 502);
    }

    if ($queue === null) {
        sellerJsonOut(['ok' => false, 'message' => 'Data tagihan pelanggan tidak ditemukan di router.'], 404);
    }

    $comment = getQueryValue($queue, 'comment');
    $parsed  = parseQueueComment($comment);
    if ($parsed === null) {
        sellerJsonOut(['ok' => false, 'message' => 'Format data tagihan queue tidak valid.'], 400);
    }
    if ($parsed['status'] === 'l') {
        sellerJsonOut(['ok' => false, 'message' => 'Tagihan pelanggan ini sudah berstatus LUNAS.'], 409);
    }

    $queueName  = getQueryValue($queue, 'name');
    $target     = getQueryValue($queue, 'target');
    $host       = getQueueHost($target);
    $amount     = queueIncomeAmount($parsed);
    $phoneRaw   = (string) ($parsed['phone'] ?? '');
    $oldDueDate = (string) ($parsed['date'] ?? '');

    if ($queueName === '' || $amount <= 0) {
        sellerJsonOut(['ok' => false, 'message' => 'Nominal tagihan tidak valid.'], 400);
    }

    // 2. Potong saldo seller secara atomik di SQLite terlebih dahulu
    $userId     = (int) $seller['id'];
    $sellerName = (string) $seller['username'];
    $balBefore  = 0;
    $balAfter   = 0;

    try {
        $pdo->exec('BEGIN IMMEDIATE');
        $stBal = $pdo->prepare('SELECT balance FROM users WHERE id = :id LIMIT 1');
        $stBal->execute([':id' => $userId]);
        $balBefore = (int) $stBal->fetchColumn();

        if ($balBefore < $amount) {
            $pdo->exec('ROLLBACK');
            sellerJsonOut([
                'ok'      => false,
                'code'    => 'insufficient_balance',
                'message' => sprintf(
                    'Saldo tidak cukup! Saldo Anda Rp %s, tagihan %s sebesar Rp %s.',
                    number_format($balBefore, 0, ',', '.'),
                    $queueName,
                    number_format($amount, 0, ',', '.')
                ),
                'balance' => $balBefore,
                'needed'  => $amount,
            ], 400);
        }

        $balAfter = $balBefore - $amount;
        $pdo->prepare('UPDATE users SET balance = :b WHERE id = :id')
            ->execute([':b' => $balAfter, ':id' => $userId]);
        $pdo->exec('COMMIT');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->exec('ROLLBACK');
        }
        error_log('seller bill_pay deduct error: ' . $e->getMessage());
        sellerJsonOut(['ok' => false, 'message' => 'Gagal memproses pemotongan saldo.'], 500);
    }

    // 3. Lunasi tagihan di MikroTik (sama persis dengan pembayaran admin: +30 hari, status l, hapus isolir, catat script income)
    $today       = date('Y-m-d');
    $nowStr      = date('Y-m-d H:i:s');
    $nextDueDate = date('Y-m-d', strtotime('+30 days'));
    $removedIso  = 0;

    try {
        withRouterLock(static function () use (
            $queue,
            $queueName,
            $host,
            $target,
            $comment,
            $parsed,
            $amount,
            $today,
            $nextDueDate,
            $sellerName,
            &$removedIso
        ): void {
            $scriptName    = 'PPPoE|' . $queueName . '|' . $amount . '|' . $today;
            $scriptComment = 'DoITWifi source=seller seller=' . $sellerName . ' paid own=' . $today;

            $resScript = api('/system/script/add', [
                '=name=' . $scriptName,
                '=comment=' . $scriptComment,
                '=source=:log info "Queue paid via seller ' . $sellerName . '";',
            ]);
            assertMikrotikOk($resScript, 'Gagal mencatat transaksi pembayaran di MikroTik.');

            $addressLists = api('/ip/firewall/address-list/print');
            if (is_array($addressLists)) {
                foreach ($addressLists as $addressItem) {
                    $addressComment = getQueryValue($addressItem, 'comment');
                    $address        = getQueryValue($addressItem, 'address');
                    if ($addressComment !== $queueName && $address !== $host && $address !== $target) {
                        continue;
                    }
                    $addressId = getQueryValue($addressItem, '.id');
                    if ($addressId !== '') {
                        api('/ip/firewall/address-list/remove', ['=.id=' . $addressId]);
                        $removedIso++;
                    }
                }
            }

            $commentFields = array_map('trim', explode('|', $comment));
            while (count($commentFields) < 4) {
                $commentFields[] = '';
            }
            $commentFields[1] = (string) $parsed['field1'];
            $commentFields[2] = $nextDueDate;
            $commentFields[3] = 'l';

            $resSet = api('/queue/simple/set', [
                '=.id=' . (string) $queue['.id'],
                '=comment=' . implode(' | ', $commentFields),
            ]);
            assertMikrotikOk($resSet, 'Gagal memperbarui status lunas pada queue.');
        });
    } catch (Throwable $e) {
        // Refund saldo bila proses MikroTik gagal
        try {
            $pdo->exec('BEGIN IMMEDIATE');
            $pdo->prepare('UPDATE users SET balance = balance + :amt WHERE id = :id')
                ->execute([':amt' => $amount, ':id' => $userId]);
            $pdo->exec('COMMIT');
        } catch (Throwable $re) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            error_log('seller bill_pay refund failed: ' . $re->getMessage());
        }
        error_log('seller bill_pay router error: ' . $e->getMessage());
        sellerJsonOut([
            'ok'      => false,
            'message' => 'Gagal melunasi tagihan di MikroTik (' . $e->getMessage() . '). Saldo telah dikembalikan.',
            'balance' => $balBefore,
        ], 502);
    }

    // 4. Bangun Kwitansi terpusat (pakai prefix & tema dari invoice.php) & simpan ke seller_billing_logs
    if (!function_exists('invoiceLoadTemplateSettings')) {
        if (!defined('INVOICE_LIB_ONLY')) {
            define('INVOICE_LIB_ONLY', true);
        }
        require_once __DIR__ . '/../admin/income/invoice.php';
    }
    $invTpl      = invoiceLoadTemplateSettings();
    $paidPrefix  = $invTpl['inv_prefix_paid'] ?: 'KWT';
    $receiptNo   = $paidPrefix . '-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(2)));
    $customerId  = sellerIpSuffix($host);
    $displayName = sellerCleanCustomerName($queueName);

    $invMeta = buildRowInvoiceMeta([
        'no'     => $receiptNo,
        'name'   => $queueName,
        'host'   => $host,
        'target' => $target,
        'phone'  => $phoneRaw,
        'date'   => $nextDueDate,
        'amount' => $amount,
        'paid'   => true,
        'status' => 'l',
        'seller' => $sellerName,
        'issued' => substr($nowStr, 0, 16),
    ]);

    try {
        $pdo->prepare(
            "INSERT INTO seller_billing_logs
                (receipt_no, user_id, seller_name, queue_id, customer_name, customer_id,
                 target_ip, phone, amount, due_date_old, due_date_new,
                 balance_before, balance_after, invoice_url, invoice_pdf, created_at)
             VALUES
                (:rno, :uid, :sname, :qid, :cname, :cid,
                 :tip, :phone, :amt, :dold, :dnew,
                 :bbef, :baft, :iurl, :ipdf, :cat)"
        )->execute([
            ':rno'   => $receiptNo,
            ':uid'   => $userId,
            ':sname' => $sellerName,
            ':qid'   => $queueId,
            ':cname' => $queueName,
            ':cid'   => $customerId,
            ':tip'   => $host ?: $target,
            ':phone' => $phoneRaw,
            ':amt'   => $amount,
            ':dold'  => $oldDueDate,
            ':dnew'  => $nextDueDate,
            ':bbef'  => $balBefore,
            ':baft'  => $balAfter,
            ':iurl'  => $invMeta['view_url'],
            ':ipdf'  => $invMeta['pdf_dl_url'],
            ':cat'   => $nowStr,
        ]);
    } catch (Throwable $e) {
        error_log('seller bill_pay log insert error: ' . $e->getMessage());
    }

    // Kirim notifikasi ringan ke Telegram Admin (opsional, tidak menggagalkan transaksi)
    try {
        $tgConf = tg_load_config($pdo);
        if ($tgConf['token'] !== '' && $tgConf['chat_id'] !== '') {
            $tgMsg = "🧾 <b>PEMBAYARAN TAGIHAN VIA SELLER</b>\n\n"
                . "No. Kwitansi: <code>" . htmlspecialchars($receiptNo, ENT_QUOTES, 'UTF-8') . "</code>\n"
                . "Pelanggan: <b>" . htmlspecialchars($queueName, ENT_QUOTES, 'UTF-8') . "</b>\n"
                . "Nominal: <b>Rp " . number_format($amount, 0, ',', '.') . "</b>\n"
                . "Jatuh Tempo Baru: <code>" . htmlspecialchars($nextDueDate, ENT_QUOTES, 'UTF-8') . "</code>\n"
                . "Seller: <b>" . htmlspecialchars($sellerName, ENT_QUOTES, 'UTF-8') . "</b> (Sisa saldo: Rp " . number_format($balAfter, 0, ',', '.') . ")\n"
                . "Waktu: <code>{$nowStr}</code>";
            tg_send_message($tgConf['token'], $tgConf['chat_id'], $tgMsg, [], $tgConf['api_url']);
        }
    } catch (Throwable) {
        // abaikan jika Telegram gagal
    }

    $brand = sellerBrandName();
    $mtDns = sellerHotspotDns();
    $waReceiptMsg = "*KWITANSI PEMBAYARAN LUNAS - {$brand}*\n"
        . "No. Kwitansi: {$receiptNo}\n"
        . "Pelanggan: {$displayName}" . ($customerId !== '' ? " (ID: {$customerId})" : '') . "\n"
        . "Nominal: *Rp " . number_format($amount, 0, ',', '.') . "*\n"
        . "Status: *LUNAS*\n"
        . "Jatuh Tempo Baru: {$nextDueDate}\n"
        . "Loket / Seller: {$sellerName}\n"
        . "Waktu Bayar: {$nowStr}\n\n"
        . "Terima kasih atas pembayaran Anda. Layanan internet aktif.";

    sellerJsonOut([
        'ok'             => true,
        'message'        => sprintf('Tagihan %s (Rp %s) berhasil dibayar! Kwitansi terbit.', $displayName, number_format($amount, 0, ',', '.')),
        'balance_before' => $balBefore,
        'balance_after'  => $balAfter,
        'removed_isolir' => $removedIso,
        'receipt'        => [
            'receipt_no'     => $receiptNo,
            'queue_id'       => $queueId,
            'customer_name'  => $queueName,
            'display_name'   => $displayName,
            'customer_id'    => $customerId,
            'target_ip'      => $host ?: $target,
            'phone'          => $phoneRaw,
            'amount'         => $amount,
            'price_rp'       => max(0, (int) $parsed['field1']) * 1000,
            'paid'           => true,
            'due_date_old'   => $oldDueDate,
            'due_date_new'   => $nextDueDate,
            'seller_name'    => $sellerName,
            'brand'          => $brand,
            'mt_dns'         => $mtDns,
            'created_at'     => $nowStr,
            'balance_before' => $balBefore,
            'balance_after'  => $balAfter,
            'invoice_url'    => $invMeta['view_url'],
            'invoice_pdf'    => $invMeta['pdf_dl_url'],
            'wa_digits'      => $invMeta['wa_digits'],
            'wa_msg'         => $waReceiptMsg,
        ],
        'billings'       => sellerGetRecentBillings($pdo, $userId, 30),
    ]);
}

/* ============================================================================
 * 4a. POST topup_qris — Buat QRIS Otomatis untuk Top Up Saldo Seller
 * ============================================================================ */
if ($action === 'topup_qris') {
    $amount = (int) preg_replace('/\D+/', '', (string) ($in['amount'] ?? '0'));
    if ($amount < 10000) {
        sellerJsonOut(['ok' => false, 'message' => 'Minimal Top Up QRIS adalah Rp 10.000.'], 400);
    }
    if ($amount > 10000000) {
        sellerJsonOut(['ok' => false, 'message' => 'Maksimal Top Up QRIS per transaksi Rp 10.000.000.'], 400);
    }

    require_once __DIR__ . '/../../../shop/store.php';
    require_once __DIR__ . '/../../../shop/gateway.php';
    require_once __DIR__ . '/../../../shop/telegram.php';

    $gw = makeGateway();
    if ($gw === null) {
        sellerJsonOut([
            'ok'      => false,
            'message' => 'Gateway QRIS belum aktif atau QRIS statis belum dikonfigurasi oleh Admin.',
        ], 503);
    }

    $uid        = (int) $seller['id'];
    $uname      = (string) $seller['username'];
    $phone      = (string) ($seller['phone'] ?? '');
    $routerId   = defined('ROUTER_ID') && (int) ROUTER_ID > 0
        ? (int) ROUTER_ID
        : (int) ($_SESSION['active_router_id'] ?? $_SESSION['assigned_router_id'] ?? 1);
    $routerSlug = defined('ROUTER_SLUG') ? trim((string) ROUTER_SLUG) : '';
    $ttl        = 900;

    try {
        // Batalkan order topup pending lama milik seller ini agar tidak menumpuk
        $ordPdo = getDbConnection();
        $stOld  = $ordPdo->prepare("SELECT order_id, tg_pending_msgs FROM orders WHERE kind = 'topup' AND client_id = :cid AND LOWER(status) = 'pending'");
        $stOld->execute([':cid' => (string) $uid]);
        foreach ($stOld->fetchAll(PDO::FETCH_ASSOC) as $oldRow) {
            $oldId = (string) ($oldRow['order_id'] ?? '');
            if ($oldId !== '') {
                orderUpdate($oldId, ['status' => 'expired']);
                if (!empty($oldRow['tg_pending_msgs'])) {
                    shopTgDeletePendingOrderMessages($oldRow);
                }
            }
        }

        $orderId = 'TOP-' . date('YmdHis') . '-' . strtoupper(substr(bin2hex(random_bytes(3)), 0, 6));
        $qr      = $gw->createQris($orderId, $amount, 'Top Up ' . $uname, $ttl, 'topup');

        orderCreate([
            'order_id'    => $orderId,
            'kind'        => 'topup',
            'jenis'       => 'seller_topup',
            'client_id'   => (string) $uid,
            'client_name' => $uname,
            'nowa'        => $phone,
            'price'       => (string) $amount,
            'total'       => (int) $qr['amount'],
            'status'      => 'pending',
            'gateway'     => $gw->name(),
            'qr_string'   => (string) $qr['qr_string'],
            'qr_image'    => (string) $qr['qr_image'],
            'expires_at'  => (string) $qr['expired_at'],
            'router_id'   => $routerId,
            'router_slug' => $routerSlug,
        ]);

        sellerJsonOut([
            'ok'          => true,
            'order_id'    => $orderId,
            'base_amount' => $amount,
            'total'       => (int) $qr['amount'],
            'merchant'    => (string) ($qr['merchant'] ?? sellerBrandName()),
            'qr_image'    => (string) $qr['qr_image'],
            'qr_string'   => (string) $qr['qr_string'],
            'expires_at'  => (string) $qr['expired_at'],
            'ttl_seconds' => $ttl,
            'instructions'=> (string) ($qr['instructions'] ?? ''),
        ]);
    } catch (Throwable $e) {
        error_log('[seller topup_qris] ' . $e->getMessage());
        sellerJsonOut([
            'ok'      => false,
            'message' => 'Gagal membuat QRIS: ' . $e->getMessage(),
        ], 500);
    }
}

/* ============================================================================
 * 4. POST deposit — catat ke Dashboard Admin (agenda_tickets) + kirim notif Telegram
 * ============================================================================ */
if ($action === 'deposit') {
    $amount = (int) preg_replace('/\D+/', '', (string) ($in['amount'] ?? '0'));
    $note   = trim((string) ($in['message'] ?? ''));

    if ($amount < 10000) {
        sellerJsonOut(['ok' => false, 'message' => 'Minimal permintaan deposit adalah Rp 10.000.'], 400);
    }

    $uname = (string) $seller['username'];
    $phone = (string) ($seller['phone'] ?? '');

    // 1. Catat langsung ke Dashboard Admin (tabel agenda_tickets, type='deposit')
    $ticketId = 0;
    $ticketNo = '';
    $routerId = 0;
    try {
        $depTicket = agendaCreateTicket([
            'type'           => 'deposit',
            'customer_name'  => $uname,
            'phone'          => $phone,
            'address'        => 'Saldo saat ini: Rp ' . number_format((int) ($seller['balance'] ?? 0), 0, ',', '.'),
            'package_name'   => 'Deposit Saldo Seller',
            'package_amount' => $amount,
            'description'    => $note !== '' ? $note : 'Permintaan deposit saldo via Panel Seller',
            'schedule_date'  => date('Y-m-d'),
            'source'         => 'seller_web',
        ]);
        $ticketId = (int) ($depTicket['id'] ?? 0);
        $ticketNo = (string) ($depTicket['ticket_no'] ?? '');
        $routerId = (int) ($depTicket['router_id'] ?? 0);
    } catch (Throwable $e) {
        error_log('seller deposit agenda error: ' . $e->getMessage());
        sellerJsonOut([
            'ok'      => false,
            'message' => 'Gagal mencatat permintaan deposit di Dashboard Admin: ' . $e->getMessage(),
        ], 500);
    }

    // 2. Kirim notifikasi ke Telegram Admin (jika dikonfigurasi)
    $tgSent = false;
    $tgWarn = '';
    try {
        $tgConf = tg_load_config($pdo, $routerId > 0 ? $routerId : null);
        $token  = $tgConf['token'];
        $chatId = $tgConf['chat_id'];

        if ($token !== '' && $chatId !== '') {
            $accCb = $ticketId > 0 ? "acc_dep_{$ticketId}" : "acc_web_{$uname}_{$amount}";
            $rejCb = $ticketId > 0 ? "rej_dep_{$ticketId}" : "rej_web_{$uname}";
            $text  = "📥 <b>REQ DEPOSIT SELLER (WEB)</b>\n\n"
                   . ($ticketNo !== '' ? "🎫 Tiket: <code>" . htmlspecialchars($ticketNo, ENT_QUOTES, 'UTF-8') . "</code>\n" : '')
                   . "👤 Seller: <b>" . htmlspecialchars($uname, ENT_QUOTES, 'UTF-8') . "</b>\n"
                   . "💰 Nominal: <b>Rp " . number_format($amount, 0, ',', '.') . "</b>\n"
                   . "📝 Pesan: <i>" . htmlspecialchars($note !== '' ? $note : '-', ENT_QUOTES, 'UTF-8') . "</i>\n"
                   . "⏳ Status: <b>Menunggu ACC</b>\n"
                   . "🕒 Waktu: <code>" . date('Y-m-d H:i:s') . "</code>";

            $send = tg_send_message($token, $chatId, $text, [
                'reply_markup' => [
                    'inline_keyboard' => [[
                        ['text' => '✅ ACC', 'callback_data' => $accCb],
                        ['text' => '❌ Tolak', 'callback_data' => $rejCb],
                    ]],
                ],
            ], $tgConf['api_url'], 86400, 'deposit_request', $routerId);

            if (!empty($send['ok'])) {
                $tgSent = true;
                if ($ticketId > 0 && !empty($send['messages']) && is_array($send['messages'])) {
                    agendaSetTicketTgMessages($ticketId, $send['messages']);
                }
            } else {
                $tgWarn = (string) ($send['msg'] ?? 'Telegram gagal kirim');
                error_log('seller deposit telegram error: ' . $tgWarn);
            }
        } else {
            $tgWarn = 'Bot Telegram belum dikonfigurasi';
        }
    } catch (Throwable $e) {
        $tgWarn = $e->getMessage();
        error_log('seller deposit telegram exception: ' . $tgWarn);
    }

    $msgOut = sprintf(
        'Permintaan deposit Rp %s (%s) sudah tercatat di Dashboard Admin%s.',
        number_format($amount, 0, ',', '.'),
        $ticketNo !== '' ? $ticketNo : 'DEPOSIT',
        $tgSent ? ' & terkirim ke Telegram Admin' : ''
    );

    sellerJsonOut([
        'ok'        => true,
        'ticket_no' => $ticketNo,
        'tg_sent'   => $tgSent,
        'tg_note'   => $tgWarn,
        'message'   => $msgOut,
    ]);
}

/* ============================================================================
 * 5. POST generate — GENERATE VOUCHER LANGSUNG DENGAN SALDO SELLER
 * ============================================================================ */
if ($action !== 'generate') {
    sellerJsonOut(['ok' => false, 'message' => 'Aksi tidak dikenal.'], 400);
}

$profileId = (int) ($in['profile_id'] ?? $in['paket_id'] ?? 0);
$qty       = (int) ($in['quantity'] ?? $in['qty'] ?? 1);
$qty       = max(1, min(20, $qty));

if ($profileId <= 0) {
    sellerJsonOut(['ok' => false, 'message' => 'Pilih paket voucher terlebih dahulu.'], 400);
}

$packages = sellerGetPackages($pdo);
$pkg      = null;
foreach ($packages as $p) {
    if ($p['id'] === $profileId) {
        $pkg = $p;
        break;
    }
}

if ($pkg === null) {
    sellerJsonOut(['ok' => false, 'message' => 'Paket voucher tidak ditemukan.'], 404);
}

$unitSell   = (int) $pkg['amount'];
$unitCost   = (int) $pkg['cost'];
$unitProfit = (int) $pkg['profit'];

if ($unitSell <= 0 || $unitCost <= 0) {
    sellerJsonOut(['ok' => false, 'message' => 'Harga paket belum dikonfigurasi dengan benar.'], 400);
}

$totalCostNeeded = $unitCost * $qty;

$userId = (int) $seller['id'];
$stBal  = $pdo->prepare('SELECT balance FROM users WHERE id = :id LIMIT 1');
$stBal->execute([':id' => $userId]);
$curBal = (int) $stBal->fetchColumn();

if ($curBal < $totalCostNeeded) {
    sellerJsonOut([
        'ok'      => false,
        'code'    => 'insufficient_balance',
        'message' => sprintf(
            'Saldo tidak cukup! Saldo Anda Rp %s, dibutuhkan Rp %s untuk %d voucher %s.',
            number_format($curBal, 0, ',', '.'),
            number_format($totalCostNeeded, 0, ',', '.'),
            $qty,
            $pkg['name']
        ),
        'balance' => $curBal,
        'needed'  => $totalCostNeeded,
    ], 400);
}

/** Generate kode voucher acak yang mudah dibaca (tanpa O/0/I/1). */
function sellerRandomCode(int $length, string $prefix = ''): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $max      = strlen($alphabet) - 1;
    $code     = '';
    for ($i = 0; $i < $length; $i++) {
        $code .= $alphabet[random_int(0, $max)];
    }
    return strtoupper($prefix . $code);
}

$generatedCodes = [];
$routerError    = null;
$sellerName     = (string) $seller['username'];
$dateTag        = date('Y-m-d H:i');
$limitBytesVal  = (int) $pkg['limit_bytes'];
$codeLen        = (int) $pkg['length'];
$codePrefix     = preg_replace('/[^A-Za-z0-9]/', '', (string) $pkg['comment_prefix']) ?? '';
if (strlen($codePrefix) > 3) {
    $codePrefix = '';
}

try {
    withRouterLock(function () use (
        $qty,
        $codeLen,
        $codePrefix,
        $pkg,
        $limitBytesVal,
        $sellerName,
        $unitSell,
        $dateTag,
        &$generatedCodes
    ): void {
        for ($i = 0; $i < $qty; $i++) {
            $vc = '';
            for ($attempt = 0; $attempt < 30; $attempt++) {
                $cand = sellerRandomCode($codeLen, $codePrefix);
                if (in_array($cand, $generatedCodes, true)) {
                    continue;
                }
                $exists = api('/ip/hotspot/user/print', ['?name=' . $cand]);
                if (empty($exists)) {
                    $vc = $cand;
                    break;
                }
            }

            if ($vc === '') {
                throw new RuntimeException('Gagal menghasilkan kode voucher unik.');
            }

            $args = [
                '=name=' . $vc,
                '=password=' . $vc,
                '=profile=' . $pkg['profile'],
                '=comment=' . sprintf('vc-sel|%s|%d|%s', $sellerName, $unitSell, $dateTag),
            ];

            if ($limitBytesVal > 0) {
                $args[] = '=limit-bytes-total=' . (string) ($limitBytesVal * 1024 * 1024 * 1024);
            }

            api('/ip/hotspot/user/add', $args);
            $generatedCodes[] = $vc;
        }
    });
} catch (Throwable $e) {
    $routerError = $e->getMessage();
    error_log('seller generate router error: ' . $routerError);
}

$createdCount = count($generatedCodes);
if ($createdCount === 0) {
    sellerJsonOut([
        'ok'      => false,
        'message' => 'Gagal membuat voucher di MikroTik: ' . ($routerError ?: 'Router tidak merespons.'),
        'balance' => $curBal,
    ], 502);
}

/* Potong saldo seller secara atomik sesuai jumlah voucher yang berhasil dibuat */
$actualOmset  = $unitSell * $createdCount;
$actualCost   = $unitCost * $createdCount;
$actualProfit = $unitProfit * $createdCount;

try {
    $pdo->exec('BEGIN IMMEDIATE');

    $stFresh = $pdo->prepare('SELECT balance FROM users WHERE id = :id LIMIT 1');
    $stFresh->execute([':id' => $userId]);
    $balBefore = (int) $stFresh->fetchColumn();
    $balAfter  = max(0, $balBefore - $actualCost);

    $pdo->prepare('UPDATE users SET balance = :bal WHERE id = :id')
        ->execute([':bal' => $balAfter, ':id' => $userId]);

    $stLog = $pdo->prepare(
        "INSERT INTO seller_voucher_logs
            (user_id, seller_name, profile_id, profile_name, profile_code, voucher_code,
             sell_price, cost_price, profit, balance_before, balance_after, limit_bytes, validity, created_at)
         VALUES
            (:uid, :sname, :pid, :pname, :pcode, :vcode,
             :sell, :cost, :profit, :bbef, :baft, :lbytes, :val, :cat)"
    );

    $nowStr    = date('Y-m-d H:i:s');
    $runningBal = $balBefore;
    foreach ($generatedCodes as $vc) {
        $stepBefore = $runningBal;
        $stepAfter  = max(0, $runningBal - $unitCost);
        $runningBal = $stepAfter;

        $stLog->execute([
            ':uid'    => $userId,
            ':sname'  => $sellerName,
            ':pid'    => $pkg['id'],
            ':pname'  => $pkg['name'],
            ':pcode'  => $pkg['profile'],
            ':vcode'  => $vc,
            ':sell'   => $unitSell,
            ':cost'   => $unitCost,
            ':profit' => $unitProfit,
            ':bbef'   => $stepBefore,
            ':baft'   => $stepAfter,
            ':lbytes' => $limitBytesVal,
            ':val'    => $pkg['validity'],
            ':cat'    => $nowStr,
        ]);
    }

    $pdo->exec('COMMIT');

    sellerJsonOut([
        'ok'             => true,
        'message'        => sprintf(
            '%d voucher %s berhasil dibuat! Saldo terpotong Rp %s.',
            $createdCount,
            $pkg['name'],
            number_format($actualCost, 0, ',', '.')
        ),
        'warning'        => $routerError !== null ? ('Sebagian voucher gagal: ' . $routerError) : null,
        'codes'          => $generatedCodes,
        'count'          => $createdCount,
        'package'        => $pkg,
        'total_sell'     => $actualOmset,
        'total_cost'     => $actualCost,
        'total_profit'   => $actualProfit,
        'balance_before' => $balBefore,
        'balance_after'  => $balAfter,
        'brand'          => sellerBrandName(),
        'dns'            => sellerHotspotDns(),
        'created_at'     => $nowStr,
        'stats'          => sellerGetStats($pdo, $userId),
        'vouchers'       => sellerGetRecentVouchers($pdo, $userId, 40),
    ]);
} catch (Throwable $e) {
    if ($pdo->inTransaction()) {
        $pdo->exec('ROLLBACK');
    }
    error_log('seller generate db error: ' . $e->getMessage());
    sellerJsonOut([
        'ok'      => false,
        'message' => 'Terjadi kesalahan saat menyimpan riwayat voucher.',
    ], 500);
}
