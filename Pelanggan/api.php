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
    require_once $rootDir . '/db/billing_settings.php';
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
                $code   = (string) $found['code'];
                $hintIp = (string) ($found['detected']['ip'] ?? '');
                $dash   = withRouterLock(static fn() => pelangganBuildDashboard($code, $hintIp));
                if ($dash !== null) {
                    $_SESSION['pelanggan_code'] = $code;
                    $autoSource = (string) ($found['source'] ?? 'ip-binding');
                    pelangganJson([
                        'ok'        => true,
                        'auto'      => true,
                        'found'     => true,
                        'source'    => $autoSource,
                        'matched'   => (string) ($found['matched'] ?? ''),
                        'code'      => $code,
                        'detected'  => $found['detected'] ?? [],
                        'message'   => $autoSource === 'simple-queue'
                            ? 'Tagihan pelanggan bulanan terdeteksi otomatis.'
                            : 'Kode voucher terdeteksi otomatis.',
                        'pelanggan' => $dash,
                    ]);
                }
            }

            pelangganJson([
                'ok'       => false,
                'auto'     => true,
                'found'    => false,
                'detected' => $found['detected'] ?? [],
                'message'  => 'Kode voucher belum terdeteksi otomatis.',
            ]);
            break;

        case 'login':
            if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
                pelangganJson(['ok' => false, 'message' => 'Gunakan metode POST.'], 405);
            }
            $body = pelangganReadBody();
            $code = trim((string) ($body['code'] ?? $body['voucher'] ?? ''));
            if ($code === '') {
                pelangganJson(['ok' => false, 'message' => 'Kode voucher, nama, ID, atau No WA wajib diisi.'], 400);
            }
            if (strlen($code) < 1 || strlen($code) > 64 || !preg_match('/^[A-Za-z0-9._\-\s+]+$/', $code)) {
                pelangganJson(['ok' => false, 'message' => 'Format input tidak valid.'], 400);
            }

            $data = withRouterLock(static fn() => pelangganBuildDashboard($code));

            if ($data !== null) {
                $_SESSION['pelanggan_code'] = $code;
                pelangganJson([
                    'ok'        => true,
                    'mode'      => (string) ($data['source'] ?? 'hotspot-user'),
                    'message'   => ($data['source'] ?? '') === 'simple-queue'
                        ? 'Data tagihan pelanggan ditemukan.'
                        : 'Voucher ditemukan.',
                    'pelanggan' => $data,
                ]);
            }

            pelangganJson([
                'ok'      => false,
                'message' => 'Kode voucher atau data tagihan pelanggan tidak ditemukan.',
            ], 404);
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
            $code = pelangganSessionCode();
            $body = pelangganReadBody();
            $hintIp = trim((string) ($body['ip'] ?? $_GET['ip'] ?? ''));
            $removeBinding = !isset($body['remove_binding']) || !empty($body['remove_binding']);

            $cleanup = null;
            $isVoucher = false;
            if ($code !== '' && $removeBinding) {
                try {
                    $dash = withRouterLock(static fn() => pelangganBuildDashboard($code, $hintIp));
                    $src = (string) ($dash['source'] ?? '');
                    if ($src !== '' && $src !== 'simple-queue') {
                        $isVoucher = true;
                        $cleanup = withRouterLock(static fn() => pelangganLogoutVoucherDevice($code, $hintIp));
                    }
                } catch (Throwable $e) {
                    error_log('pelanggan logout cleanup: ' . $e->getMessage());
                }
            }

            unset($_SESSION['pelanggan_code']);

            if ($isVoucher && is_array($cleanup)) {
                $parts = [];
                if (($cleanup['removed_bindings'] ?? 0) > 0) {
                    $parts[] = $cleanup['removed_bindings'] . ' IP-Binding';
                }
                if (($cleanup['removed_active'] ?? 0) > 0) {
                    $parts[] = $cleanup['removed_active'] . ' sesi aktif';
                }
                if (($cleanup['removed_hosts'] ?? 0) > 0) {
                    $parts[] = $cleanup['removed_hosts'] . ' host';
                }
                if (!empty($cleanup['cleared_user_mac'])) {
                    $parts[] = 'MAC user';
                }
                $msg = $parts !== []
                    ? ('Berhasil logout & menghapus ' . implode(', ', $parts) . ' dari router.')
                    : 'Berhasil logout.';
                pelangganJson([
                    'ok'      => true,
                    'message' => $msg,
                    'cleanup' => $cleanup,
                ]);
            }

            pelangganJson(['ok' => true, 'message' => 'Berhasil keluar.']);
            break;

        case 'packages':
            $all = !empty($_GET['all']);
            $sessCode = pelangganSessionCode();
            if ($sessCode !== '' && !$all) {
                $dash = withRouterLock(static fn() => pelangganBuildDashboard($sessCode));
                if ($dash !== null && ($dash['source'] ?? '') === 'simple-queue' && !empty($dash['tagihan']['found'])) {
                    $tg = $dash['tagihan'];
                    $amt = (int) ($tg['amount_rp'] ?? 0);
                    $pkgName = trim((string) ($tg['paket'] ?? 'Bulanan'));
                    $out = [];
                    if ($amt >= 1000) {
                        $out[] = [
                            'id'             => 0,
                            'type'           => 'member',
                            'name'           => $pkgName,
                            'profile'        => trim((string) ($tg['paket_raw'] ?? '')),
                            'validity'       => '1 Bulan',
                            'duration_secs'  => 30 * 86400,
                            'duration_label' => 'Perpanjang 1 Bulan',
                            'amount'         => $amt,
                            'limit_bytes'    => '',
                        ];
                    }
                    // Sertakan juga paket member lain dari DB jika berbeda nominal
                    foreach (getPaketFromDb('member') as $mp) {
                        $mAmt = (int) ($mp['amount'] ?? 0);
                        if ($mAmt < 1000 || $mAmt === $amt) {
                            continue;
                        }
                        $out[] = [
                            'id'             => (int) ($mp['id'] ?? 0),
                            'type'           => 'member',
                            'name'           => trim((string) ($mp['name'] ?? $mp['profile'] ?? ($mAmt / 1000 . 'K'))),
                            'profile'        => trim((string) ($mp['profile'] ?? '')),
                            'validity'       => trim((string) ($mp['validity'] ?? '1 Bulan')) ?: '1 Bulan',
                            'duration_secs'  => 30 * 86400,
                            'duration_label' => 'Perpanjang 1 Bulan',
                            'amount'         => $mAmt,
                            'limit_bytes'    => '',
                        ];
                    }
                    usort($out, static fn($a, $b) => $a['amount'] <=> $b['amount']);
                    pelangganJson([
                        'ok'       => true,
                        'mode'     => 'bulanan',
                        'packages' => $out,
                    ]);
                }
            }
            pelangganJson([
                'ok'       => true,
                'mode'     => 'hotspot',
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

            $dash = withRouterLock(static fn() => pelangganBuildDashboard($code));
            $isMonthly = ($dash !== null && ($dash['source'] ?? '') === 'simple-queue' && !empty($dash['tagihan']['found']));

            if ($isMonthly) {
                $tg = $dash['tagihan'];
                // Pelanggan bulanan: nominal selalu sesuai paket tagihan sendiri (tanpa pilihan)
                $baseAmount = (int) ($tg['amount_rp'] ?? 0);
                $pkgName    = trim((string) ($tg['paket'] ?? 'Bulanan'));
                $priceRaw   = trim((string) ($tg['paket_raw'] ?? '')) ?: (string) (int) round($baseAmount / 1000);
                if ($baseAmount < 1000) {
                    pelangganJson(['ok' => false, 'message' => 'Nominal tagihan tidak valid.'], 400);
                }

                $gateway = makeGateway();
                if ($gateway === null) {
                    pelangganJson(['ok' => false, 'message' => 'Pembayaran QRIS otomatis belum diaktifkan.'], 503);
                }

                $custId  = trim((string) ($tg['customer_id'] ?? ''));
                $orderId = 'INV-' . preg_replace('/[^A-Za-z0-9]/', '', $custId !== '' ? $custId : $code) . '-' . bin2hex(random_bytes(4));
                $ttl     = (int) (defined('PAY_QR_TTL') ? PAY_QR_TTL : 900);

                $qr = $gateway->createQris($orderId, $baseAmount, $custId !== '' ? $custId : $code, $ttl, 'invoice');
                $chargeTotal = (int) ($qr['amount'] ?? 0);
                if ($chargeTotal <= 0) {
                    throw new RuntimeException('Nominal QRIS tidak valid.');
                }

                $qrString  = (string) ($qr['qr_string'] ?? '');
                $qrImage   = (string) ($qr['qr_image'] ?? '');
                $expiredAt = (string) ($qr['expired_at'] ?? date('c', time() + $ttl));

                orderCreate([
                    'order_id'    => $orderId,
                    'kind'        => 'invoice',
                    'queue_id'    => (string) ($tg['queue_id'] ?? ''),
                    'target'      => (string) ($tg['target'] ?? ''),
                    'client_id'   => $custId !== '' ? $custId : $code,
                    'client_name' => (string) ($tg['clean_name'] ?? $code),
                    'nowa'        => (string) ($tg['nowa'] ?? trim((string) ($body['wa'] ?? ''))),
                    'price'       => $priceRaw,
                    'paket_id'    => (string) $paketId,
                    'jenis'       => 'bulanan',
                    'total'       => $chargeTotal,
                    'due_date'    => (string) ($tg['due_date'] ?? ''),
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
                    'package_name'   => $pkgName,
                    'duration_label' => '1 Bulan',
                    'base_amount'    => $baseAmount,
                    'total'          => $chargeTotal,
                    'qr_string'      => $qrString,
                    'qr_image'       => $qrImage,
                    'expired_at'     => $expiredAt,
                    'gateway'        => $gateway->name(),
                ]);
            }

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

        case 'router_info':
            $code = pelangganRequireLogin();
            $dash = withRouterLock(static fn() => pelangganBuildDashboard($code));
            if ($dash === null) {
                pelangganJson(['ok' => false, 'message' => 'Data pelanggan tidak ditemukan.'], 404);
            }
            $targetIp  = trim((string) (($dash['tagihan']['ip'] ?? '') ?: ($dash['ip'] ?? '')));
            if ($targetIp === '-') {
                $targetIp = '';
            }
            $pppoeNames = withRouterLock(static fn() => pelangganResolvePppoeNames($targetIp));
            $fallbackName = trim((string) ($dash['tagihan']['name'] ?? $code));
            if ($fallbackName !== '' && !in_array($fallbackName, $pppoeNames, true)) {
                $pppoeNames[] = $fallbackName;
            }
            $nameHint = trim((string) ($dash['tagihan']['clean_name'] ?? $code));

            $ont = pelangganAcsFindOnt($targetIp, $pppoeNames, $nameHint);
            if (!empty($ont['is_ont']) && is_array($ont['router'])) {
                unset($ont['router']['device_id']);
            }
            pelangganJson($ont);
            break;

        case 'set_wifi':
            if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
                pelangganJson(['ok' => false, 'message' => 'Gunakan metode POST.'], 405);
            }
            $code = pelangganRequireLogin();
            $body = pelangganReadBody();
            $newSsid = trim((string) ($body['ssid'] ?? ''));
            $newPass = trim((string) ($body['wifi_pass'] ?? ''));

            $dash = withRouterLock(static fn() => pelangganBuildDashboard($code));
            if ($dash === null) {
                pelangganJson(['ok' => false, 'message' => 'Data pelanggan tidak ditemukan.'], 404);
            }
            $targetIp = trim((string) (($dash['tagihan']['ip'] ?? '') ?: ($dash['ip'] ?? '')));
            if ($targetIp === '-') {
                $targetIp = '';
            }
            $pppoeNames = withRouterLock(static fn() => pelangganResolvePppoeNames($targetIp));
            $fallbackName = trim((string) ($dash['tagihan']['name'] ?? $code));
            if ($fallbackName !== '' && !in_array($fallbackName, $pppoeNames, true)) {
                $pppoeNames[] = $fallbackName;
            }
            $nameHint = trim((string) ($dash['tagihan']['clean_name'] ?? $code));

            $ont = pelangganAcsFindOnt($targetIp, $pppoeNames, $nameHint);
            if (empty($ont['is_ont']) || empty($ont['router']['device_id'])) {
                pelangganJson(['ok' => false, 'message' => 'Router ONT tidak ditemukan di ACS.'], 404);
            }

            $res = pelangganAcsSetWifi((string) $ont['router']['device_id'], $newSsid, $newPass);
            pelangganJson($res);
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

            // Ambil info perangkat (ARP host name) dan lokasi (host server)
            $deviceInfo = withRouterLock(static fn() => pelangganDetectClientNetwork(''));

            $deviceName = '';
            $location   = '';
            if (!empty($deviceInfo['arp_hostname'])) {
                $deviceName = $deviceInfo['arp_hostname'];
            }
            if (!empty($deviceInfo['server'])) {
                $location = $deviceInfo['server'];
            }

            pelangganJson([
                'ok'        => true,
                'message'   => sprintf(
                    'Berhasil! Masa aktif ditambah %s (berlaku hingga %s WIB).',
                    $result['added_label'],
                    date('d M Y, H:i', $result['expiry_ts'])
                ),
                'redeem'    => $result,
                'pelanggan' => $fresh,
                'device'    => $deviceName,
                'location'  => $location,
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
