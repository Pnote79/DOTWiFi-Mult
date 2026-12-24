<?php
/**
 * ==========================================================================
 * device_detail.php — Endpoint JSON Detail PPPoE/Static + ONT/WiFi + Kredensial Router
 * Path              : simple/app/admin/mikrotik/device_detail.php
 * Route             : /simple/rpc/device-detail
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';
require_once __DIR__ . '/../../../includes/routeros_api.class.php';

session_ensure();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

if (($_SESSION['role'] ?? '') !== 'admin') {
    http_response_code(403);
    echo json_encode(['ok' => false, 'msg' => 'Unauthorized'], JSON_UNESCAPED_UNICODE);
    exit;
}

$pdo = db();
$pdo->exec(
    'CREATE TABLE IF NOT EXISTS device_creds (
        id          INTEGER PRIMARY KEY AUTOINCREMENT,
        dev_key     TEXT NOT NULL UNIQUE,
        dev_type    TEXT NOT NULL DEFAULT \'pppoe\',
        dev_name    TEXT NOT NULL DEFAULT \'\',
        router_name TEXT NOT NULL DEFAULT \'\',
        router_user TEXT NOT NULL DEFAULT \'admin\',
        router_pass TEXT NOT NULL DEFAULT \'admin\',
        ssid        TEXT NOT NULL DEFAULT \'\',
        wifi_pass   TEXT NOT NULL DEFAULT \'\',
        updated_at  DATETIME DEFAULT (datetime(\'now\', \'+7 hours\'))
    )'
);

$action = trim((string) ($_POST['action'] ?? $_GET['action'] ?? 'get'));
$type   = strtolower(trim((string) ($_POST['type'] ?? $_GET['type'] ?? 'pppoe')));
if (!in_array($type, ['pppoe', 'static'], true)) {
    $type = 'pppoe';
}
$name = trim((string) ($_POST['name'] ?? $_GET['name'] ?? ''));
$ip   = trim((string) ($_POST['ip'] ?? $_GET['ip'] ?? ''));

if ($name === '' && $ip === '') {
    echo json_encode(['ok' => false, 'msg' => 'Nama perangkat atau IP wajib diisi.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$devKey = $type . ':' . strtolower($name !== '' ? $name : $ip);

/* ---------- SIMPAN KREDENSIAL ROUTER MANUAL KE DB ---------- */
if ($action === 'save_creds' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $rUser = trim((string) ($_POST['router_user'] ?? 'admin'));
    $rPass = trim((string) ($_POST['router_pass'] ?? 'admin'));
    $rName = trim((string) ($_POST['router_name'] ?? ''));
    $ssid  = trim((string) ($_POST['ssid'] ?? ''));
    $wPass = trim((string) ($_POST['wifi_pass'] ?? ''));

    if ($rUser === '') $rUser = 'admin';
    if ($rPass === '') $rPass = 'admin';

    $st = $pdo->prepare(
        'INSERT INTO device_creds (dev_key, dev_type, dev_name, router_name, router_user, router_pass, ssid, wifi_pass, updated_at)
         VALUES (:k, :t, :n, :rn, :ru, :rp, :s, :wp, datetime(\'now\', \'+7 hours\'))
         ON CONFLICT(dev_key) DO UPDATE SET
            router_name = excluded.router_name,
            router_user = excluded.router_user,
            router_pass = excluded.router_pass,
            ssid        = excluded.ssid,
            wifi_pass   = excluded.wifi_pass,
            updated_at  = datetime(\'now\', \'+7 hours\')'
    );
    $st->execute([
        ':k'  => $devKey,
        ':t'  => $type,
        ':n'  => $name,
        ':rn' => $rName,
        ':ru' => $rUser,
        ':rp' => $rPass,
        ':s'  => $ssid,
        ':wp' => $wPass,
    ]);

    echo json_encode([
        'ok'          => true,
        'msg'         => 'Data kredensial & WiFi berhasil disimpan ke database.',
        'router_name' => $rName,
        'router_user' => $rUser,
        'router_pass' => $rPass,
        'ssid'        => $ssid,
        'wifi_pass'   => $wPass,
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------- BACA KREDENSIAL DARI DB (DEFAULT admin / admin) ---------- */
$credRow = null;
try {
    $st = $pdo->prepare('SELECT * FROM device_creds WHERE dev_key = :k LIMIT 1');
    $st->execute([':k' => $devKey]);
    $credRow = $st->fetch(PDO::FETCH_ASSOC) ?: null;
} catch (Throwable) {
    $credRow = null;
}

$routerUser = $credRow ? (string) ($credRow['router_user'] ?: 'admin') : 'admin';
$routerPass = $credRow ? (string) ($credRow['router_pass'] ?: 'admin') : 'admin';
$routerName = $credRow ? (string) ($credRow['router_name'] ?? '') : '';
$savedSsid  = $credRow ? (string) ($credRow['ssid'] ?? '') : '';
$savedWPass = $credRow ? (string) ($credRow['wifi_pass'] ?? '') : '';
$credSource = $credRow ? 'database' : 'default';

/* ---------- AMBIL DETAIL PPPOE DARI MIKROTIK ---------- */
$pppoeUser = $type === 'pppoe' ? $name : '';
$pppoePass = '';
$profile   = '';
$comment   = '';

if ($type === 'pppoe' && $name !== '') {
    $host = (defined('ROUTER_HOST') && trim((string) ROUTER_HOST) !== '') ? trim((string) ROUTER_HOST) : trim((string) ($_SESSION['router_ip'] ?? ''));
    $user = (defined('ROUTER_USER') && (string) ROUTER_USER !== '') ? (string) ROUTER_USER : (string) ($_SESSION['router_user'] ?? '');
    $pass = (defined('ROUTER_PASS') && (string) ROUTER_PASS !== '') ? (string) ROUTER_PASS : (string) ($_SESSION['router_pass'] ?? '');
    $port = (defined('ROUTER_PORT') && (int) ROUTER_PORT > 0) ? (int) ROUTER_PORT : (int) ($_SESSION['router_port'] ?? 8728);

    if ($host !== '' && $user !== '' && $pass !== '') {
        $api           = new RouterosAPI();
        $api->debug    = false;
        $api->port     = $port;
        $api->timeout  = 4;
        $api->attempts = 1;
        if ($api->connect($host, $user, $pass)) {
            try {
                $secrets = $api->comm('/ppp/secret/print', [
                    '?name'     => $name,
                    '.proplist' => 'name,password,profile,remote-address,comment,disabled',
                ]);
                if (is_array($secrets) && !empty($secrets[0])) {
                    $s = $secrets[0];
                    $pppoeUser = (string) ($s['name'] ?? $name);
                    $pppoePass = (string) ($s['password'] ?? '');
                    $profile   = (string) ($s['profile'] ?? '');
                    $comment   = (string) ($s['comment'] ?? '');
                    if ($ip === '' || $ip === '-') {
                        $ip = (string) ($s['remote-address'] ?? '');
                    }
                }
            } catch (Throwable) {
            } finally {
                $api->disconnect();
            }
        }
    }
}

/* ---------- CEK DATA ONT VIA GENIEACS (JIKA TERKONFIGURASI) ---------- */
$isOnt   = false;
$acsOk   = false;
$acsMsg  = 'GenieACS belum dikonfigurasi.';
$ontData = [
    'model'    => '',
    'serial'   => '',
    'vendor'   => '',
    'rx_power' => '',
    'tx_power' => '',
    'temp'     => '',
    'ssid'     => $savedSsid,
    'wifi_pass'=> $savedWPass,
    'uptime'   => '',
];

$acsUrl = '';
try {
    $qAcs = $pdo->query("SELECT value FROM app_settings WHERE \"key\" IN ('acs_url','genieacs_url') AND value != '' LIMIT 1");
    if ($qAcs) {
        $acsUrl = rtrim(trim((string) $qAcs->fetchColumn()), '/');
    }
} catch (Throwable) {
    $acsUrl = '';
}

if ($acsUrl !== '' && function_exists('curl_init')) {
    $queryArr = [];
    if ($pppoeUser !== '') {
        $queryArr[] = ['VirtualParameters.pppoeUsername' => $pppoeUser];
        $queryArr[] = ['VirtualParameters.pppoeUsername2' => $pppoeUser];
    }
    if ($ip !== '' && $ip !== '-') {
        $queryArr[] = ['VirtualParameters.pppoeIP' => $ip];
    }
    if (!empty($queryArr)) {
        $qJson = json_encode(['$or' => $queryArr], JSON_UNESCAPED_SLASHES);
        $ch    = curl_init($acsUrl . '/devices/?query=' . rawurlencode((string) $qJson));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 4,
            CURLOPT_CONNECTTIMEOUT => 2,
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        $resp = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($resp !== false && $code >= 200 && $code < 300) {
            $arr = json_decode((string) $resp, true);
            if (is_array($arr) && !empty($arr[0])) {
                $dev   = $arr[0];
                $isOnt = true;
                $acsOk = true;
                $acsMsg = 'Data ONT diambil dari GenieACS.';
                $vp = $dev['VirtualParameters'] ?? [];
                $getVp = static function (array $src, string $k): string {
                    if (!isset($src[$k])) return '';
                    return is_array($src[$k]) ? (string) ($src[$k]['_value'] ?? '') : (string) $src[$k];
                };
                $ontData['model']    = (string) ($dev['_deviceId']['_ProductClass'] ?? '');
                $ontData['serial']   = (string) ($dev['_deviceId']['_SerialNumber'] ?? '');
                $ontData['vendor']   = (string) ($dev['_deviceId']['_Manufacturer'] ?? '');
                $ontData['rx_power'] = $getVp($vp, 'RXPower') ?: $getVp($vp, 'rxPower');
                $ontData['tx_power'] = $getVp($vp, 'TXPower') ?: $getVp($vp, 'txPower');
                $ontData['temp']     = $getVp($vp, 'gettemp') ?: $getVp($vp, 'temperature');
                $ontData['uptime']   = $getVp($vp, 'getdeviceuptime') ?: $getVp($vp, 'uptime');
                $acsSsid = $getVp($vp, 'SSID') ?: $getVp($vp, 'ssid');
                $acsPass = $getVp($vp, 'WIFIPass') ?: $getVp($vp, 'wifiPassword');
                if ($acsSsid !== '') $ontData['ssid'] = $acsSsid;
                if ($acsPass !== '') $ontData['wifi_pass'] = $acsPass;
                if ($routerName === '' && $ontData['model'] !== '') {
                    $routerName = trim($ontData['vendor'] . ' ' . $ontData['model']);
                }
            } else {
                $acsMsg = 'ONT tidak ditemukan di GenieACS untuk perangkat ini.';
            }
        } else {
            $acsMsg = 'Tidak dapat terhubung ke GenieACS (HTTP ' . $code . ').';
        }
    }
}

echo json_encode([
    'ok'          => true,
    'type'        => $type,
    'name'        => $name,
    'ip'          => $ip,
    'pppoe_user'  => $pppoeUser,
    'pppoe_pass'  => $pppoePass,
    'profile'     => $profile,
    'comment'     => $comment,
    'router_name' => $routerName !== '' ? $routerName : ($name !== '' ? $name : 'Router Client'),
    'router_user' => $routerUser,
    'router_pass' => $routerPass,
    'cred_source' => $credSource,
    'is_ont'      => $isOnt,
    'acs_ok'      => $acsOk,
    'acs_msg'     => $acsMsg,
    'ont'         => $ontData,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
