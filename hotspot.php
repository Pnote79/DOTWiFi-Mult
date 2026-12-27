<?php
declare(strict_types=1);
ini_set('display_errors', '0');
error_reporting(E_ALL);
date_default_timezone_set('Asia/Jakarta');

// Header CORS harus dikirim di setiap respons
header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

// Jawab preflight request (OPTIONS) dari browser
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

require_once __DIR__ . '/shop/logic.php';

$action = (string) ($_GET['action'] ?? 'login');

/* Baca body JSON atau form */
function readInput(): array
{
    $in = json_decode(file_get_contents('php://input') ?: '[]', true);
    return is_array($in) ? $in : $_POST;
}

/* ============================================================
 * action=paket -> daftar paket hotspot untuk tab Beli Paket
 * ============================================================ */
if ($action === 'paket') {
    jsonResponse(['ok' => true, 'paket' => getPaketList('hotspot')]);
}

/* ============================================================
 * action=check -> cek status voucher (tab Cek Voucher)
 * ============================================================ */
if ($action === 'check') {
    $code = trim((string) (readInput()['q'] ?? $_GET['q'] ?? ''));
    if ($code === '') {
        jsonResponse(['ok' => false, 'message' => 'Masukkan kode voucher.'], 400);
    }
    try {
        $v = withRouterLock(static fn() => findVoucher($code));
        if ($v === null) {
            jsonResponse(['ok' => false, 'message' => 'Voucher tidak ditemukan.'], 404);
        }
        jsonResponse([
            'ok'           => true,
            'code'         => $v['name'],
            'paket'        => $v['paket'],
            'status'       => $v['status_label'],
            'aktif_sampai' => $v['aktif_at'],
        ]);
    } catch (Throwable $e) {
        error_log('hotspot check: ' . $e->getMessage());
        jsonResponse(['ok' => false, 'message' => 'Gagal membaca router.'], 500);
    }
}

/* ============================================================
 * action=buy -> buat QRIS untuk paket hotspot
 * ============================================================ */
if ($action === 'buy') {
    $in      = readInput();
    $nama    = trim((string) ($in['nama'] ?? ''));
    $wa      = normalizeWa((string) ($in['wa'] ?? ''));
    $paketId = (int) ($in['paket'] ?? 0);

    if ($nama === '' || strlen($wa) < 8) {
        jsonResponse(['ok' => false, 'message' => 'Nama dan No. WA wajib diisi dengan benar.'], 400);
    }

    $item = getPaketById($paketId);
    if ($item === null) {
        jsonResponse(['ok' => false, 'message' => 'Paket tidak valid.'], 400);
    }
    $item = paketView($item);
    if ($item['type'] !== 'hotspot') {
        jsonResponse(['ok' => false, 'message' => 'Paket tidak tersedia.'], 400);
    }

    $total = (int) $item['amount'];
    if ($total < 1000) {
        jsonResponse(['ok' => false, 'message' => 'Harga paket tidak valid.'], 400);
    }

    $gw = makeGateway();
    if ($gw === null) {
        jsonResponse(['ok' => false, 'message' => 'Pembayaran otomatis belum aktif.'], 503);
    }

    try {
        $orderId = 'BUY-' . $wa . '-' . bin2hex(random_bytes(5));
        $ttl     = (int) (defined('PAY_QR_TTL') ? PAY_QR_TTL : 900);

        // Kirim nominal dasar; gateway menghitung nominal unik sekali sesuai kategori voucher.
        $qr          = $gw->createQris($orderId, $total, $nama, $ttl, 'voucher');
        $chargeTotal = (int) ($qr['amount'] ?? 0);
        if ($chargeTotal <= 0) {
            throw new RuntimeException('Nominal QRIS tidak valid.');
        }

        $qrString = (string) ($qr['qr_string'] ?? '');
        $qrImage  = (string) ($qr['qr_image'] ?? '');
        if ($qrString === '' && $qrImage === '') {
            throw new RuntimeException('Gateway tidak mengembalikan QRIS.');
        }
        $expiredAt = (string) ($qr['expired_at'] ?? date('c', time() + $ttl));

        orderCreate([
            'order_id'    => $orderId,
            'kind'        => 'buy',
            'queue_id'    => '',
            'target'      => '',
            'client_id'   => '',
            'client_name' => $nama,
            'nowa'        => $wa,
            'price'       => (string) $total,
            'paket_id'    => (string) $paketId,
            'jenis'       => 'hotspot',
            'total'       => $chargeTotal,
            'due_date'    => '',
            'status'      => 'pending',
            'gateway'     => $gw->name(),
            'qr_string'   => $qrString,
            'qr_image'    => $qrImage,
            'expires_at'  => $expiredAt,
            'router_id'   => defined('ROUTER_ID') ? (int) ROUTER_ID : 0,
            'router_slug' => defined('ROUTER_SLUG') ? (string) ROUTER_SLUG : '',
        ]);

        jsonResponse([
            'ok'         => true,
            'order_id'   => $orderId,
            'total'      => $chargeTotal,
            'qr_string'  => $qrString,
            'qr_image'   => $qrImage,
            'expired_at' => $expiredAt,
        ]);
    } catch (Throwable $e) {
        error_log('hotspot buy: ' . $e->getMessage());
        jsonResponse(['ok' => false, 'message' => 'Gagal membuat QRIS.'], 500);
    }
}

/* ============================================================
 * action=status -> polling pembayaran paket hotspot
 * ============================================================ */
if ($action === 'status') {
    $orderId = trim((string) ($_GET['order_id'] ?? ''));
    $order   = $orderId !== '' ? orderFindById($orderId) : null;
    if ($order === null) {
        jsonResponse(['ok' => false, 'message' => 'Order tidak ditemukan.'], 404);
    }

    if ($order['status'] === 'pending') {
        $exp = strtotime((string) ($order['expires_at'] ?? ''));
        if ($exp !== false && $exp < time()) {
            orderUpdate($orderId, ['status' => 'expired', 'error' => 'qr_expired']);
            $order = orderFindById($orderId);
        }
    }

    if ($order['status'] === 'pending') {
        try {
            if ($gw = makeGateway()) {
                $chk = $gw->queryStatus($orderId);
                if (($chk['status'] ?? '') === 'paid') {
                    settlePaid($order, (int) ($chk['amount'] ?? $order['total']), $gw->name() . '-poll');
                    $order = orderFindById($orderId);
                } elseif (($chk['status'] ?? '') === 'failed') {
                    orderUpdate($orderId, ['status' => 'failed', 'error' => 'gateway_expired']);
                    $order = orderFindById($orderId);
                }
            }
        } catch (Throwable $e) {
            error_log('hotspot status: ' . $e->getMessage());
        }
    }

    $paid = ($order['status'] ?? '') === 'paid';
    jsonResponse([
        'ok'         => true,
        'order_id'   => $order['order_id'],
        'status'     => $order['status'],
        'paid'       => $paid,
        'voucher'    => $paid ? (($order['voucher'] ?? '') ?: null) : null,
        'total'      => (int) $order['total'],
        'expires_at' => $order['expires_at'],
    ]);
}

/* ============================================================
 * action=login (default) -> verifikasi voucher lalu login hotspot
 * ============================================================ */
$in       = readInput();
$username = trim((string) ($in['username'] ?? ''));
$password = trim((string) ($in['password'] ?? ''));

if ($username === '') {
    jsonResponse(['ok' => false, 'message' => 'Kode voucher wajib diisi.'], 400);
}
if (strlen($username) > 64) {
    jsonResponse(['ok' => false, 'message' => 'Kode voucher terlalu panjang.'], 400);
}

try {
    $v = withRouterLock(static fn() => findVoucher($username));

    if ($v === null) {
        jsonResponse(['ok' => false, 'message' => 'Voucher tidak ditemukan.'], 404);
    }

    $mtDnsRaw  = defined('MT_DNS') ? trim((string) MT_DNS) : '';
    $mtDnsHost = rtrim(trim((string) (preg_replace('#^https?://#i', '', $mtDnsRaw) ?? $mtDnsRaw)), '/');
    if ($mtDnsHost === '') {
        $mtDnsHost = 'hotspot.local';
    }

    jsonResponse([
        'ok'           => true,
        'message'      => 'Voucher valid, menghubungkan ke internet...',
        'username'     => $v['name'],
        'password'     => $password !== '' ? $password : $v['name'],
        'paket'        => $v['paket'],
        'status'       => $v['status_label'],
        'aktif_sampai' => $v['aktif_at'],
        'mt_dns'       => $mtDnsHost,
        'hotspot_url'  => 'http://' . $mtDnsHost . '/login',
    ]);
} catch (Throwable $e) {
    error_log('hotspot login: ' . $e->getMessage());
    $debug = defined('APP_DEBUG') && APP_DEBUG;
    jsonResponse([
        'ok'      => false,
        'message' => $debug ? $e->getMessage() : 'Gagal menghubungi router. Coba lagi.',
    ], 500);
}