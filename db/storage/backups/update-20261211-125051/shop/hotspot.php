<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept');
if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

ini_set('display_errors', '1');
error_reporting(E_ALL);

require_once __DIR__ . '/../config/router-config.php';
require_once __DIR__ . '/../config/router-api.php';
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/gateway.php';
require_once __DIR__ . '/settle.php';

/* ============================================================
 * HELPER UMUM
 * ============================================================ */

function jsonResponse(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function readJsonBody(): array
{
    $in = json_decode(file_get_contents('php://input') ?: '[]', true);
    return is_array($in) ? $in : [];
}

function normalizeWa(string $value): string
{
    $digits = preg_replace('/\D+/', '', $value) ?? '';
    if (str_starts_with($digits, '62')) return substr($digits, 2);
    if (str_starts_with($digits, '0'))  return substr($digits, 1);
    return $digits;
}

function paketView(array $p): array
{
    return [
        'id'       => (int) ($p['id'] ?? 0),
        'name'     => (string) ($p['name'] ?? $p['nama'] ?? '-'),
        'amount'   => (int) ($p['amount'] ?? $p['price'] ?? $p['harga'] ?? 0),
        'validity' => (string) ($p['validity'] ?? $p['masa_aktif'] ?? ''),
        'profile'  => (string) ($p['profile'] ?? $p['name'] ?? ''),
        'type'     => (string) ($p['type'] ?? ''),
    ];
}

/** Nominal QRIS unik (fallback bila qris_helper belum dimuat). */
if (!function_exists('uniqueQrisAmount')) {
    function uniqueQrisAmount(int $base): int
    {
        return $base + random_int(1, 999);
    }
}

function qrisEnabled(): bool
{
    if (defined('QRIS_AUTO_ENABLED') && !QRIS_AUTO_ENABLED) {
        return false;
    }
    return function_exists('makeGateway') && makeGateway() !== null;
}

/* ============================================================
 * DATA UNTUK HALAMAN
 * ============================================================ */

function buildAppConfig(): array
{
    $qrisActive   = qrisEnabled();
    $paketHotspot = array_values(array_map('paketView', getPaketFromDb('hotspot') ?: []));
    $mtDnsRaw     = defined('MT_DNS') ? trim((string) MT_DNS) : '';
    $mtDnsHost    = rtrim(trim((string) (preg_replace('#^https?://#i', '', $mtDnsRaw) ?? $mtDnsRaw)), '/');
    if ($mtDnsHost === '') {
        $mtDnsHost = 'hotspot.local';
    }

    return [
        'api_url'       => $_SERVER['PHP_SELF'] ?? 'logic.php',
        'qris'          => $qrisActive,
        'poll_ms'       => (int) (defined('PAY_POLL_MS') ? PAY_POLL_MS : 3000),
        'mt_dns'        => $mtDnsHost,
        'hotspot_login' => 'http://' . $mtDnsHost . '/login',
        'entry_order'   => isset($_GET['order']) ? trim((string) $_GET['order']) : '',
        'paket'         => ['hotspot' => $paketHotspot],
        'debug'         => defined('APP_DEBUG') && APP_DEBUG,
    ];
}

function renderLoginPage(): void
{
    $assetVer = (string) (@filemtime(__DIR__ . '/../assets/frontend/js/portal.js') ?: 1);
    $html     = file_get_contents(__DIR__ . '/login.html');
    if ($html === false) {
        http_response_code(500);
        exit('login.html tidak ditemukan.');
    }

    $cfg    = json_encode(buildAppConfig(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG);
    $inject = '<script>window.APP_CONFIG = ' . $cfg . ';</script>';

    // Sisipkan config sebelum script portal.js
    $html = str_replace('<script src="/assets/app.js', $inject . "\n<script src=\"/assets/frontend/js/portal.js", $html);
    $html = str_replace('href="/assets/styles.css', 'href="/assets/frontend/css/portal.css', $html);
    $html = str_replace('{{APP_VER}}', $assetVer, $html);

    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo $html;
    exit;
}

/* ============================================================
 * AKSI AJAX
 * ============================================================ */

function handlePaket(): void
{
    $rows = getPaketFromDb('hotspot');
    jsonResponse([
        'ok'    => true,
        'paket' => array_values(array_map('paketView', is_array($rows) ? $rows : [])),
    ]);
}

function handleBuy(): void
{
    try {
        $in      = readJsonBody();
        $nama    = trim((string) ($in['nama'] ?? ''));
        $wa      = normalizeWa((string) ($in['wa'] ?? ''));
        $paketId = (int) ($in['paket'] ?? 0);

        if ($nama === '' || strlen($wa) < 8) {
            jsonResponse(['ok' => false, 'message' => 'Nama dan No. WA wajib diisi dengan benar.'], 400);
        }

        $row = getPaketById($paketId);
        if ($row === null) {
            jsonResponse(['ok' => false, 'message' => 'Paket tidak valid.'], 400);
        }
        $item = paketView($row);
        if ($item['amount'] < 1000) {
            jsonResponse(['ok' => false, 'message' => 'Harga paket tidak valid.'], 400);
        }

        $gw = makeGateway();
        if ($gw === null) {
            jsonResponse(['ok' => false, 'message' => 'Pembayaran otomatis belum diaktifkan.'], 503);
        }

        // Tambah random suffix agar order_id tidak bentrok dalam satu detik
        $orderId = 'BUY-' . $wa . '-' . time() . '-' . bin2hex(random_bytes(3));
        $ttl     = (int) (defined('PAY_QR_TTL') ? PAY_QR_TTL : 900);

        // Kirim nominal dasar; gateway menghitung nominal unik sekali agar cocok dengan webhook.
        $qr          = $gw->createQris($orderId, $item['amount'], $nama, $ttl);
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
            'client_name' => $nama,
            'nowa'        => $wa,
            'paket_id'    => (string) $paketId,
            'jenis'       => 'hotspot',
            'price'       => (string) $item['amount'],
            'total'       => $chargeTotal,
            'status'      => 'pending',
            'gateway'     => $gw->name(),
            'qr_string'   => $qrString,
            'qr_image'    => $qrImage,
            'expires_at'  => $expiredAt,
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
        error_log('logic buy: ' . $e->getMessage());
        $debug = defined('APP_DEBUG') && APP_DEBUG;
        jsonResponse(['ok' => false, 'message' => $debug ? $e->getMessage() : 'Gagal membuat QRIS.'], 500);
    }
}

function handleStatus(): void
{
    $orderId = trim((string) ($_GET['order_id'] ?? ''));
    $order   = $orderId !== '' ? orderFindById($orderId) : null;

    if ($order === null) {
        jsonResponse(['error' => true, 'message' => 'Order tidak ditemukan.'], 404);
    }

    if ($order['status'] === 'pending') {
        $expTs = strtotime((string) ($order['expires_at'] ?? ''));
        if ($expTs !== false && $expTs < time()) {
            orderUpdate($orderId, ['status' => 'expired', 'error' => 'qr_expired']);
            $order = orderFindById($orderId);
        }
    }

    // Fallback: cek gateway bila webhook belum masuk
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
            error_log('logic status gateway: ' . $e->getMessage());
        }
    }

    $paid = ($order['status'] ?? '') === 'paid';
    jsonResponse([
        'order_id'   => $order['order_id'],
        'status'     => $order['status'],
        'paid'       => $paid,
        'voucher'    => $paid ? (($order['voucher'] ?? '') ?: null) : null,
        'total'      => (int) $order['total'],
        'expires_at' => $order['expires_at'],
    ]);
}

function handleWebhook(): void
{
    $raw  = file_get_contents('php://input') ?: '';
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        $data = $_POST;
    }

    // Wajib ada secret. Tanpa secret, webhook terbuka untuk siapa saja.
    if (!defined('WEBHOOK_SECRET') || WEBHOOK_SECRET === '') {
        error_log('webhook: WEBHOOK_SECRET belum diisi');
        jsonResponse(['ok' => false, 'message' => 'webhook not configured'], 503);
    }

    $sig  = (string) ($_SERVER['HTTP_X_SIGNATURE'] ?? $data['signature'] ?? '');
    $calc = hash_hmac('sha256', $raw ?: http_build_query($data), WEBHOOK_SECRET);
    if (!hash_equals($calc, $sig)) {
        error_log('webhook: signature tidak valid');
        jsonResponse(['ok' => false, 'message' => 'invalid signature'], 401);
    }

    $orderId = trim((string) ($data['order_id'] ?? $data['reference'] ?? ''));
    $status  = strtolower(trim((string) ($data['status'] ?? '')));
    $amount  = (int) preg_replace('/\D+/', '', (string) ($data['amount'] ?? '0'));

    if ($orderId === '') {
        jsonResponse(['ok' => false, 'message' => 'order_id kosong'], 400);
    }

    $order = orderFindById($orderId);
    if ($order === null) {
        jsonResponse(['ok' => false, 'message' => 'order tidak ditemukan'], 404);
    }
    if (($order['status'] ?? '') === 'paid') {
        jsonResponse(['ok' => true, 'message' => 'sudah diproses']);
    }

    if (in_array($status, ['paid', 'success', 'settlement', 'completed'], true)) {
        $res = settlePaid($order, $amount ?: (int) $order['total'], 'webhook');
        jsonResponse(['ok' => !empty($res['ok']), 'order_id' => $orderId]);
    }

    if (in_array($status, ['failed', 'expired', 'cancel'], true)) {
        orderUpdate($orderId, ['status' => 'failed', 'error' => 'webhook_' . $status]);
        jsonResponse(['ok' => true, 'order_id' => $orderId, 'status' => 'failed']);
    }

    jsonResponse(['ok' => true, 'message' => 'status diabaikan', 'status' => $status]);
}

/* ============================================================
 * ROUTER
 * ============================================================ */

switch ((string) ($_GET['action'] ?? '')) {
    case 'paket':   handlePaket();   break;
    case 'buy':     handleBuy();     break;
    case 'status':  handleStatus();  break;
    case 'webhook': handleWebhook(); break;
    default:        renderLoginPage(); break;
}