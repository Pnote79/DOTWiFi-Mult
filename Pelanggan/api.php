<?php
declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);
date_default_timezone_set('Asia/Jakarta');

ob_start();

register_shutdown_function(static function (): void {
    $err = error_get_last();
    if ($err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'ok'      => false,
            'message' => 'Kesalahan server: ' . ($err['message'] ?? 'Fatal error') . ' (' . basename((string) ($err['file'] ?? '')) . ':' . (int) ($err['line'] ?? 0) . ')',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
});

if (session_status() === PHP_SESSION_NONE) {
    session_name('DOIT_PELANGGAN_SESS');
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'path'     => '/',
    ]);
    session_start();
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('X-Content-Type-Options: nosniff');

$rootDir = dirname(__DIR__);
try {
    require_once $rootDir . '/config/router-config.php';
    require_once $rootDir . '/config/router-api.php';
    require_once $rootDir . '/shop/store.php';
    require_once $rootDir . '/shop/gateway.php';
    require_once $rootDir . '/shop/settle.php';
    require_once __DIR__ . '/helpers.php';
} catch (Throwable $e) {
    while (ob_get_level() > 0) {
        @ob_end_clean();
    }
    http_response_code(500);
    echo json_encode([
        'ok'      => false,
        'message' => 'Gagal memuat modul: ' . $e->getMessage(),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

if (!function_exists('pelangganJson')) {
    function pelangganJson(array $data, int $status = 200): void
    {
        while (ob_get_level() > 0) {
            @ob_end_clean();
        }
        http_response_code($status);
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

if (!function_exists('pelangganReadBody')) {
    function pelangganReadBody(): array
    {
        $raw = file_get_contents('php://input') ?: '';
        $json = json_decode($raw, true);
        if (is_array($json)) {
            return $json;
        }
        return is_array($_POST) ? $_POST : [];
    }
}

if (!function_exists('pelangganSessionCode')) {
    function pelangganSessionCode(): string
    {
        return trim((string) ($_SESSION['pelanggan_code'] ?? ''));
    }
}

if (!function_exists('pelangganRequireLogin')) {
    function pelangganRequireLogin(): string
    {
        $code = pelangganSessionCode();
        if ($code === '') {
            pelangganJson(['ok' => false, 'message' => 'Silakan login dengan kode voucher terlebih dahulu.'], 401);
        }
        return $code;
    }
}

if (!function_exists('pelangganFormatBrand')) {
    function pelangganFormatBrand(): string
    {
        $raw = defined('HOTSPOT_DNS') && trim((string) HOTSPOT_DNS) !== ''
            ? trim((string) HOTSPOT_DNS)
            : (defined('ROUTER_NAME') && trim((string) ROUTER_NAME) !== '' ? trim((string) ROUTER_NAME) : 'DOiTWiFi');
        return str_replace('@', '', $raw) ?: 'DOiTWiFi';
    }
}

if (!function_exists('pelangganGetPackages')) {
    function pelangganGetPackages(bool $allTypes = false): array
    {
        $rows = $allTypes ? getPaketFromDb() : getPaketFromDb('hotspot');
        $out = [];
        foreach ($rows as $p) {
            $amt = (int) ($p['amount'] ?? 0);
            if ($amt < 1000) {
                continue;
            }
            $validity = trim((string) ($p['validity'] ?? ''));
            $secs = pelangganValidityToSeconds($validity);
            $out[] = [
                'id'             => (int) ($p['id'] ?? 0),
                'type'           => (string) ($p['type'] ?? 'hotspot'),
                'name'           => trim((string) ($p['name'] ?? $p['profile'] ?? '-')),
                'profile'        => trim((string) ($p['profile'] ?? '')),
                'validity'       => $validity,
                'duration_secs'  => $secs,
                'duration_label' => pelangganFormatDuration($secs),
                'amount'         => $amt,
                'limit_bytes'    => trim((string) ($p['limit_bytes'] ?? '')),
            ];
        }
        usort($out, static fn($a, $b) => $a['amount'] <=> $b['amount']);
        return $out;
    }
}

$action = strtolower(trim((string) ($_GET['action'] ?? '')));

try {
    if (in_array($action, ['extend_qris', 'order_status'], true) && function_exists('orderSweepExpired')) {
        orderSweepExpired(900);
    }

    switch ($action) {
        case 'config':
            $gatewayReady = makeGateway() !== null;
            $code = pelangganSessionCode();
            pelangganJson([
                'ok'          => true,
                'brand'       => pelangganFormatBrand(),
                'router_name' => defined('ROUTER_NAME') ? (string) ROUTER_NAME : '',
                'router_slug' => defined('ROUTER_SLUG') ? (string) ROUTER_SLUG : '',
                'wa_admin'    => defined('ROUTER_WA_ADMIN') ? (string) ROUTER_WA_ADMIN : '',
                'qris_ready'  => $gatewayReady,
                'logged_in'   => $code !== '',
                'code'        => $code,
            ]);
            break;

        case 'auto_login':
            $body = pelangganReadBody();
            $reqIp  = trim((string) ($body['ip'] ?? $_GET['ip'] ?? ''));
            $reqMac = strtoupper(trim((string) ($body['mac'] ?? $_GET['mac'] ?? '')));

            $found = withRouterLock(static fn() => pelangganFindBoundCodeByClient($reqIp, $reqMac));

            if (!empty($found['found']) && $found['code'] !== '') {
                $code = (string) $found['code'];
                $dash = withRouterLock(static fn() => pelangganBuildDashboard($code));
                if ($dash !== null) {
                    $_SESSION['pelanggan_code'] = $code;
                    pelangganJson([
                        'ok'        => true,
                        'auto'      => true,
                        'found'     => true,
                        'source'    => (string) ($found['source'] ?? 'ip-binding'),
                        'matched'   => (string) ($found['matched'] ?? ''),
                        'code'      => $code,
                        'detected'  => $found['detected'] ?? [],
                        'message'   => 'Kode voucher terdeteksi otomatis dari ' . strtoupper((string) ($found['matched'] ?: 'IP/MAC')) . ' yang sudah di-binding.',
                        'pelanggan' => $dash,
                    ]);
                }
            }

            pelangganJson([
                'ok'       => false,
                'auto'     => true,
                'found'    => false,
                'detected' => $found['detected'] ?? [],
                'message'  => 'Belum ada kode voucher yang ter-binding dengan IP/MAC perangkat ini.',
            ]);
            break;

        case 'login':
            if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
                pelangganJson(['ok' => false, 'message' => 'Gunakan metode POST.'], 405);
            }
            $body = pelangganReadBody();
            $code = trim((string) ($body['code'] ?? $body['voucher'] ?? ''));
            if ($code === '') {
                pelangganJson(['ok' => false, 'message' => 'Kode voucher wajib diisi.'], 400);
            }
            if (strlen($code) < 2 || strlen($code) > 48 || !preg_match('/^[A-Za-z0-9._-]+$/', $code)) {
                pelangganJson(['ok' => false, 'message' => 'Format kode voucher tidak valid.'], 400);
            }

            $hintIp   = trim((string) ($body['ip'] ?? ''));
            $hintMac  = strtoupper(trim((string) ($body['mac'] ?? '')));
            $autoBind = !array_key_exists('auto_bind', $body) || !empty($body['auto_bind']);

            $result = withRouterLock(static function () use ($code, $hintIp, $hintMac, $autoBind): array {
                $detected = pelangganDetectClientNetwork($hintIp);
                $useIp    = trim((string) ($detected['ip'] ?? ''));
                $useMac   = strtoupper(trim($hintMac !== '' ? $hintMac : (string) ($detected['mac'] ?? '')));
                $data     = pelangganBuildDashboard($code);
                $bind     = null;

                if ($autoBind && ($useIp !== '' || $useMac !== '')) {
                    try {
                        $bind = pelangganCreateBindingLogin($code, $useIp, $useMac);
                        $activated = !empty($bind['activation']['activated']);
                        if (!empty($bind['created']) || $activated || $data === null) {
                            $data = pelangganBuildDashboard($code);
                        }
                    } catch (Throwable) {
                        // Jika binding gagal (mis. validasi IP/MAC) tapi user ada di router, tetap izinkan login
                    }
                }

                return [
                    'detected' => $detected,
                    'data'     => $data,
                    'bind'     => $bind,
                ];
            });

            if ($result['data'] !== null) {
                $_SESSION['pelanggan_code'] = $code;
                $createdBind = !empty($result['bind']['created']);
                $activated   = !empty($result['bind']['activation']['activated']);
                $queued      = !empty($result['bind']['queue']['created']);
                $newDue      = (string) ($result['bind']['activation']['new_comment'] ?? '');
                $parts       = [];
                if ($createdBind) {
                    $parts[] = 'binding MAC (server=all, comment: ' . $code . ')';
                }
                if ($activated && $newDue !== '') {
                    $parts[] = 'masa aktif diset hingga ' . $newDue;
                }
                if ($queued) {
                    $parts[] = 'ditambahkan ke Simple Queue (parent: 4.HOTSPOT)';
                }
                $msg = $parts !== []
                    ? 'Login berhasil! Otomatis: ' . implode(', ', $parts) . '.'
                    : 'Login berhasil.';
                pelangganJson([
                    'ok'        => true,
                    'mode'      => ($createdBind || $activated || $queued) ? 'auto-binding' : (string) ($result['data']['source'] ?? 'hotspot-user'),
                    'message'   => $msg,
                    'binding'   => $result['bind'],
                    'pelanggan' => $result['data'],
                ]);
            }

            pelangganJson([
                'ok'           => false,
                'need_binding' => true,
                'code'         => $code,
                'detected'     => $result['detected'],
                'message'      => 'Kode voucher belum ditemukan di router dan IP/MAC belum terdeteksi. Silakan isi IP/MAC untuk auto-binding.',
            ]);
            break;

        case 'bind_login':
            if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
                pelangganJson(['ok' => false, 'message' => 'Gunakan metode POST.'], 405);
            }
            $body = pelangganReadBody();
            $code = trim((string) ($body['code'] ?? ''));
            $ip   = trim((string) ($body['ip'] ?? ''));
            $mac  = strtoupper(trim((string) ($body['mac'] ?? '')));

            if ($code === '') {
                pelangganJson(['ok' => false, 'message' => 'Kode voucher wajib diisi.'], 400);
            }

            $bind = withRouterLock(static fn() => pelangganCreateBindingLogin($code, $ip, $mac));
            $_SESSION['pelanggan_code'] = $code;
            $fresh = withRouterLock(static fn() => pelangganBuildDashboard($code));

            pelangganJson([
                'ok'        => true,
                'mode'      => 'auto-binding',
                'message'   => !empty($bind['created'])
                    ? 'Perangkat berhasil di-binding otomatis dan Anda sudah login!'
                    : 'Binding sudah terdaftar. Berhasil login!',
                'binding'   => $bind,
                'pelanggan' => $fresh,
            ]);
            break;

        case 'me':
            $code = pelangganRequireLogin();
            $data = withRouterLock(static fn() => pelangganBuildDashboard($code));
            if ($data === null) {
                unset($_SESSION['pelanggan_code']);
                pelangganJson([
                    'ok'      => false,
                    'expired' => true,
                    'message' => 'Data voucher tidak lagi ditemukan di router. Silakan login kembali.',
                ], 401);
            }
            pelangganJson([
                'ok'        => true,
                'pelanggan' => $data,
            ]);
            break;

        case 'logout':
            unset($_SESSION['pelanggan_code']);
            pelangganJson(['ok' => true, 'message' => 'Berhasil keluar.']);
            break;

        case 'packages':
            $all = !empty($_GET['all']);
            pelangganJson([
                'ok'       => true,
                'packages' => pelangganGetPackages($all),
            ]);
            break;

        case 'extend_qris':
            if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
                pelangganJson(['ok' => false, 'message' => 'Gunakan metode POST.'], 405);
            }
            $code = pelangganRequireLogin();
            $body = pelangganReadBody();
            $paketId = (int) ($body['paket_id'] ?? $body['paket'] ?? 0);

            $paket = getPaketById($paketId);
            if ($paket === null) {
                pelangganJson(['ok' => false, 'message' => 'Paket tidak ditemukan.'], 400);
            }

            $baseAmount = (int) ($paket['amount'] ?? 0);
            if ($baseAmount < 1000) {
                pelangganJson(['ok' => false, 'message' => 'Harga paket tidak valid.'], 400);
            }

            $gateway = makeGateway();
            if ($gateway === null) {
                pelangganJson(['ok' => false, 'message' => 'Pembayaran QRIS otomatis belum diaktifkan.'], 503);
            }

            $orderId = 'EXT-' . preg_replace('/[^A-Za-z0-9]/', '', $code) . '-' . bin2hex(random_bytes(4));
            $ttl     = (int) (defined('PAY_QR_TTL') ? PAY_QR_TTL : 900);

            $qr = $gateway->createQris($orderId, $baseAmount, $code, $ttl, 'voucher');
            $chargeTotal = (int) ($qr['amount'] ?? 0);
            if ($chargeTotal <= 0) {
                throw new RuntimeException('Nominal QRIS tidak valid.');
            }

            $qrString  = (string) ($qr['qr_string'] ?? '');
            $qrImage   = (string) ($qr['qr_image'] ?? '');
            $expiredAt = (string) ($qr['expired_at'] ?? date('c', time() + $ttl));
            $durSecs   = pelangganValidityToSeconds((string) ($paket['validity'] ?? ''));

            orderCreate([
                'order_id'    => $orderId,
                'kind'        => 'buy',
                'queue_id'    => '',
                'target'      => '',
                'client_id'   => $code,
                'client_name' => 'Perpanjang ' . $code,
                'nowa'        => trim((string) ($body['wa'] ?? '')),
                'price'       => (string) $baseAmount,
                'paket_id'    => (string) $paketId,
                'jenis'       => 'extend',
                'total'       => $chargeTotal,
                'due_date'    => '',
                'status'      => 'pending',
                'gateway'     => $gateway->name(),
                'qr_string'   => $qrString,
                'qr_image'    => $qrImage,
                'expires_at'  => $expiredAt,
                'router_id'   => defined('ROUTER_ID') ? (int) ROUTER_ID : 0,
                'router_slug' => defined('ROUTER_SLUG') ? (string) ROUTER_SLUG : '',
            ]);

            pelangganJson([
                'ok'             => true,
                'order_id'       => $orderId,
                'package_name'   => trim((string) ($paket['name'] ?? $paket['profile'] ?? '-')),
                'duration_label' => pelangganFormatDuration($durSecs),
                'base_amount'    => $baseAmount,
                'total'          => $chargeTotal,
                'qr_string'      => $qrString,
                'qr_image'       => $qrImage,
                'expired_at'     => $expiredAt,
                'gateway'        => $gateway->name(),
            ]);
            break;

        case 'order_status':
            $orderId = trim((string) ($_GET['order_id'] ?? ''));
            if ($orderId === '') {
                pelangganJson(['ok' => false, 'message' => 'order_id tidak valid.'], 400);
            }

            $order = orderFindById($orderId);
            if ($order === null) {
                pelangganJson(['ok' => false, 'message' => 'Order tidak ditemukan.'], 404);
            }

            if (($order['status'] ?? '') === 'pending') {
                $expiresTs = strtotime((string) ($order['expires_at'] ?? ''));
                if ($expiresTs !== false && $expiresTs < time()) {
                    orderUpdate($orderId, ['status' => 'expired', 'error' => 'qr_expired']);
                    $order = orderFindById($orderId);
                }
            }

            if (($order['status'] ?? '') === 'pending') {
                try {
                    $gateway = makeGateway();
                    if ($gateway !== null) {
                        $check = $gateway->queryStatus($orderId);
                        if (($check['status'] ?? '') === 'paid') {
                            $res = settlePaid($order, (int) ($check['amount'] ?? $order['total']), $gateway->name() . '-poll');
                            if (!empty($res['ok'])) {
                                $order = orderFindById($orderId);
                            }
                        } elseif (($check['status'] ?? '') === 'failed') {
                            orderUpdate($orderId, ['status' => 'failed', 'error' => 'gateway_expired']);
                            $order = orderFindById($orderId);
                        }
                    }
                } catch (Throwable $e) {
                    error_log('pelanggan order_status: ' . $e->getMessage());
                }
            }

            $isPaid = ($order['status'] ?? '') === 'paid';
            $pelanggan = null;
            if ($isPaid && pelangganSessionCode() !== '') {
                try {
                    $pelanggan = withRouterLock(static fn() => pelangganBuildDashboard(pelangganSessionCode()));
                } catch (Throwable) {
                    // abaikan
                }
            }

            pelangganJson([
                'ok'         => true,
                'order_id'   => (string) $order['order_id'],
                'status'     => (string) $order['status'],
                'paid'       => $isPaid,
                'total'      => (int) $order['total'],
                'expires_at' => (string) $order['expires_at'],
                'message'    => (string) ($order['error'] ?? ''),
                'pelanggan'  => $pelanggan,
            ]);
            break;

        case 'extend_voucher':
            if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
                pelangganJson(['ok' => false, 'message' => 'Gunakan metode POST.'], 405);
            }
            $code = pelangganRequireLogin();
            $body = pelangganReadBody();
            $sellerCode = trim((string) ($body['seller_code'] ?? $body['code'] ?? ''));

            if ($sellerCode === '') {
                pelangganJson(['ok' => false, 'message' => 'Masukkan kode voucher dari seller.'], 400);
            }

            $result = withRouterLock(static fn() => pelangganRedeemSellerVoucher($code, $sellerCode));
            $fresh  = withRouterLock(static fn() => pelangganBuildDashboard($code));

            pelangganJson([
                'ok'        => true,
                'message'   => sprintf(
                    'Berhasil! Masa aktif ditambah %s (berlaku hingga %s WIB).',
                    $result['added_label'],
                    date('d M Y, H:i', $result['expiry_ts'])
                ),
                'redeem'    => $result,
                'pelanggan' => $fresh,
            ]);
            break;

        default:
            pelangganJson(['ok' => false, 'message' => 'Action tidak valid.'], 400);
    }
} catch (Throwable $e) {
    $code = ($e instanceof InvalidArgumentException || $e instanceof RuntimeException) ? 400 : 500;
    pelangganJson([
        'ok'      => false,
        'message' => $e->getMessage(),
    ], $code);
}
