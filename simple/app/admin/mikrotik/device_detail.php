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

/* ---------- CEK DATA ONT VIA GENIEACS / TR-069 (JIKA TERKONFIGURASI) ---------- */
$isOnt   = false;
$acsOk   = false;
$acsMsg  = 'GenieACS belum dikonfigurasi.';
$ontData = [
    'model'     => '',
    'serial'    => '',
    'vendor'    => '',
    'rx_power'  => '',
    'tx_power'  => '',
    'temp'      => '',
    'ssid'      => $savedSsid,
    'wifi_pass' => $savedWPass,
    'uptime'    => '',
];

$acsUrl  = '';
$acsAuth = [];
$acsCfgFile = __DIR__ . '/../../../../db/acs_servers.php';
if (is_file($acsCfgFile)) {
    require_once $acsCfgFile;
    try {
        $activeSrv = function_exists('acsServersGetActive') ? acsServersGetActive() : null;
        if (is_array($activeSrv) && strtolower((string) ($activeSrv['server_type'] ?? 'genieacs')) === 'genieacs') {
            $acsUrl  = rtrim(trim((string) ($activeSrv['url'] ?? '')), '/');
            $acsAuth = $activeSrv;
        } elseif (function_exists('acsServersList')) {
            foreach (acsServersList() as $srv) {
                if (strtolower((string) ($srv['server_type'] ?? 'genieacs')) === 'genieacs' && trim((string) ($srv['url'] ?? '')) !== '') {
                    $acsUrl  = rtrim(trim((string) $srv['url']), '/');
                    $acsAuth = $srv;
                    break;
                }
            }
        }
    } catch (Throwable) {
        // fallback ke app_settings
    }
}
if ($acsUrl === '') {
    try {
        $qAcs = $pdo->query("SELECT value FROM app_settings WHERE \"key\" IN ('acs_url','genieacs_url') AND value != '' LIMIT 1");
        if ($qAcs) {
            $acsUrl = rtrim(trim((string) $qAcs->fetchColumn()), '/');
        }
    } catch (Throwable) {
        $acsUrl = '';
    }
}

if ($acsUrl !== '' && function_exists('curl_init')) {
    if (!preg_match('#^https?://#i', $acsUrl)) {
        $acsUrl = 'http://' . $acsUrl;
    }
    $devicesUrl = preg_match('#/devices$#i', $acsUrl) ? $acsUrl : ($acsUrl . '/devices');

    $headers = ['Accept: application/json'];
    $tok = trim((string) ($acsAuth['api_token'] ?? ''));
    $usr = trim((string) ($acsAuth['username'] ?? ''));
    $pwd = (string) ($acsAuth['password'] ?? '');
    if ($tok !== '') {
        $headers[] = 'Authorization: Bearer ' . $tok;
    } elseif ($usr !== '') {
        $headers[] = 'Authorization: Basic ' . base64_encode($usr . ':' . $pwd);
    }

    $ch = curl_init($devicesUrl);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 5,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_HTTPHEADER     => $headers,
    ]);
    $resp = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    $getNested = static function (array $src, array $path): string {
        $cur = $src;
        foreach ($path as $seg) {
            if (!is_array($cur) || !array_key_exists($seg, $cur)) {
                return '';
            }
            $cur = $cur[$seg];
        }
        if (is_array($cur)) {
            return trim((string) ($cur['_value'] ?? ''));
        }
        return trim((string) $cur);
    };

    $firstNonEmpty = static function (array $dev, array $paths, array $skip = []) use ($getNested): string {
        $skipL = array_map('strtolower', $skip);
        foreach ($paths as $p) {
            $v = $getNested($dev, $p);
            if ($v !== '' && !in_array(strtolower($v), $skipL, true)) {
                return $v;
            }
        }
        return '';
    };

    if ($resp !== false && $code >= 200 && $code < 300) {
        $arr = json_decode((string) $resp, true);
        $dev = null;
        if (is_array($arr)) {
            $uLower = strtolower(trim($pppoeUser));
            $ipTrim = trim($ip);
            $cUpper = strtoupper($comment . ' ' . $name);

            foreach ($arr as $cand) {
                if (!is_array($cand)) {
                    continue;
                }
                // 1) Cocokkan username PPPoE
                if ($uLower !== '') {
                    $users = [
                        $getNested($cand, ['VirtualParameters', 'pppoeUsername']),
                        $getNested($cand, ['VirtualParameters', 'pppoeUsername2']),
                        $getNested($cand, ['InternetGatewayDevice', 'WANDevice', '1', 'WANConnectionDevice', '1', 'WANPPPConnection', '1', 'Username']),
                        $getNested($cand, ['InternetGatewayDevice', 'WANDevice', '1', 'WANConnectionDevice', '1', 'WANPPPConnection', '2', 'Username']),
                        $getNested($cand, ['InternetGatewayDevice', 'WANDevice', '1', 'WANConnectionDevice', '2', 'WANPPPConnection', '1', 'Username']),
                        $getNested($cand, ['InternetGatewayDevice', 'WANDevice', '1', 'WANConnectionDevice', '3', 'WANPPPConnection', '1', 'Username']),
                        $getNested($cand, ['InternetGatewayDevice', 'WANDevice', '1', 'WANConnectionDevice', '4', 'WANPPPConnection', '1', 'Username']),
                    ];
                    foreach ($users as $cu) {
                        if ($cu !== '' && strtolower($cu) === $uLower) {
                            $dev = $cand;
                            break 2;
                        }
                    }
                }
                // 2) Cocokkan IP aktif / remote IP
                if ($ipTrim !== '' && $ipTrim !== '-' && $ipTrim !== '0.0.0.0') {
                    $ips = [
                        $getNested($cand, ['VirtualParameters', 'get_active_ip']),
                        $getNested($cand, ['VirtualParameters', 'pppoeIP']),
                        trim((string) ($cand['_remoteIp'] ?? '')),
                        $getNested($cand, ['InternetGatewayDevice', 'WANDevice', '1', 'WANConnectionDevice', '1', 'WANPPPConnection', '1', 'ExternalIPAddress']),
                        $getNested($cand, ['InternetGatewayDevice', 'WANDevice', '1', 'WANConnectionDevice', '1', 'WANPPPConnection', '2', 'ExternalIPAddress']),
                        $getNested($cand, ['InternetGatewayDevice', 'WANDevice', '1', 'WANConnectionDevice', '1', 'WANIPConnection', '1', 'ExternalIPAddress']),
                        $getNested($cand, ['InternetGatewayDevice', 'WANDevice', '1', 'WANConnectionDevice', '1', 'WANIPConnection', '2', 'ExternalIPAddress']),
                    ];
                    foreach ($ips as $ci) {
                        if ($ci !== '' && $ci !== '0.0.0.0' && $ci === $ipTrim) {
                            $dev = $cand;
                            break 2;
                        }
                    }
                }
                // 3) Cocokkan serial number di comment / nama
                $sn = strtoupper($getNested($cand, ['_deviceId', '_SerialNumber']));
                if ($sn !== '' && strlen($sn) >= 6 && str_contains($cUpper, $sn)) {
                    $dev = $cand;
                    break;
                }
            }
        }

        if (is_array($dev)) {
            $isOnt  = true;
            $acsOk  = true;
            $acsMsg = 'Data ONT diambil dari ACS / TR-069.';

            $ontData['model']  = $getNested($dev, ['_deviceId', '_ProductClass']);
            $ontData['serial'] = $getNested($dev, ['_deviceId', '_SerialNumber']);
            $ontData['vendor'] = $getNested($dev, ['_deviceId', '_Manufacturer']);

            $rawRx = $firstNonEmpty($dev, [
                ['VirtualParameters', 'rx_power'],
                ['VirtualParameters', 'RXPower'],
                ['VirtualParameters', 'rxPower'],
                ['InternetGatewayDevice', 'WANDevice', '1', 'X_ZTE-COM_WANPONInterfaceConfig', 'RXPower'],
                ['InternetGatewayDevice', 'WANDevice', '1', 'X_CT-COM_GponInterfaceConfig', 'RXPower'],
                ['InternetGatewayDevice', 'WANDevice', '1', 'X_CT-COM_EponInterfaceConfig', 'RXPower'],
                ['InternetGatewayDevice', 'WANDevice', '1', 'X_ZTE-COM_GponInterfaceConfig', 'RXPower'],
                ['InternetGatewayDevice', 'WANDevice', '1', 'X_GponInterafceConfig', 'RXPower'],
                ['InternetGatewayDevice', 'WANDevice', '1', 'X_ZTE-COM_OpticalInfo', 'RxPower'],
                ['InternetGatewayDevice', 'WANDevice', '1', 'X_FH_GponInterfaceConfig', 'RXPower'],
                ['InternetGatewayDevice', 'WANDevice', '1', 'X_HW_GponInterfaceConfig', 'RXPower'],
            ], ['0', '-']);
            if ($rawRx !== '' && !str_contains(strtolower($rawRx), 'dbm')) {
                $rawRx .= ' dBm';
            }
            $ontData['rx_power'] = $rawRx;

            $ontData['tx_power'] = $firstNonEmpty($dev, [
                ['VirtualParameters', 'TXPower'],
                ['VirtualParameters', 'txPower'],
                ['InternetGatewayDevice', 'WANDevice', '1', 'X_ZTE-COM_WANPONInterfaceConfig', 'TXPower'],
                ['InternetGatewayDevice', 'WANDevice', '1', 'X_CT-COM_GponInterfaceConfig', 'TXPower'],
            ], ['0', '-']);

            $ontData['temp'] = $firstNonEmpty($dev, [
                ['VirtualParameters', 'temp'],
                ['VirtualParameters', 'gettemp'],
                ['VirtualParameters', 'temperature'],
                ['InternetGatewayDevice', 'WANDevice', '1', 'X_ZTE-COM_WANPONInterfaceConfig', 'TransceiverTemperature'],
                ['InternetGatewayDevice', 'WANDevice', '1', 'X_CT-COM_GponInterfaceConfig', 'TransceiverTemperature'],
            ], ['0', '-']);

            $ontData['uptime'] = $firstNonEmpty($dev, [
                ['VirtualParameters', 'getdeviceuptime'],
                ['VirtualParameters', 'uptime'],
            ]);

            $acsSsid = $firstNonEmpty($dev, [
                ['VirtualParameters', 'ssid'],
                ['VirtualParameters', 'SSID'],
                ['InternetGatewayDevice', 'LANDevice', '1', 'WLANConfiguration', '1', 'SSID'],
                ['InternetGatewayDevice', 'LANDevice', '1', 'WLANConfiguration', '5', 'SSID'],
                ['Device', 'WiFi', 'SSID', '1', 'SSID'],
            ]);
            $acsPass = $firstNonEmpty($dev, [
                ['VirtualParameters', 'wifi_pass'],
                ['VirtualParameters', 'WIFIPass'],
                ['VirtualParameters', 'wifiPassword'],
                ['InternetGatewayDevice', 'LANDevice', '1', 'WLANConfiguration', '1', 'PreSharedKey', '1', 'KeyPassphrase'],
                ['InternetGatewayDevice', 'LANDevice', '1', 'WLANConfiguration', '1', 'KeyPassphrase'],
                ['InternetGatewayDevice', 'LANDevice', '1', 'WLANConfiguration', '5', 'PreSharedKey', '1', 'KeyPassphrase'],
                ['Device', 'WiFi', 'AccessPoint', '1', 'Security', 'KeyPassphrase'],
            ]);
            if ($acsSsid !== '') {
                $ontData['ssid'] = $acsSsid;
            }
            if ($acsPass !== '') {
                $ontData['wifi_pass'] = $acsPass;
            }
            if ($routerName === '' && $ontData['model'] !== '') {
                $routerName = trim($ontData['vendor'] . ' ' . $ontData['model']);
            }
        } else {
            $acsMsg = 'ONT tidak ditemukan di ACS untuk IP/username ini.';
        }
    } else {
        $acsMsg = 'Tidak dapat terhubung ke ACS (HTTP ' . $code . ').';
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
