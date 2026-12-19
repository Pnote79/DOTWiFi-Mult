<?php
/**
 * ==========================================================================
 * acs.php — GenieACS / TR-069 CPE Management
 * Path    : simple/app/admin/mikrotik/acs.php
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';
require_once __DIR__ . '/../../../../db/acs_servers.php';

session_ensure();

if (($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ' . URL_LOGIN);
    exit;
}

function acsEsc(string|int|float|null $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

/**
 * Ambil nilai nested dari array JSON GenieACS secara aman.
 */
function acsGet(array $arr, array $path, mixed $default = null): mixed
{
    $cur = $arr;
    foreach ($path as $seg) {
        if (!is_array($cur) || !array_key_exists($seg, $cur)) {
            return $default;
        }
        $cur = $cur[$seg];
    }
    return $cur;
}

/**
 * Normalisasi URL GenieACS NBI:
 * - "http://10.0.0.2:7557/devices" -> base "http://10.0.0.2:7557", devices ".../devices"
 * - "http://10.0.0.2:7557"         -> base "http://10.0.0.2:7557", devices ".../devices"
 */
function normalizeAcsUrl(string $raw): array
{
    $url = trim($raw);
    if ($url === '') {
        return ['base' => '', 'devices' => ''];
    }
    if (!preg_match('#^https?://#i', $url)) {
        $url = 'http://' . $url;
    }
    $url = rtrim($url, '/');
    if (preg_match('#/devices$#i', $url)) {
        $base    = preg_replace('#/devices$#i', '', $url) ?? $url;
        $devices = $url;
    } else {
        $base    = $url;
        $devices = $url . '/devices';
    }
    return ['base' => rtrim($base, '/'), 'devices' => $devices];
}

function acsHttpRequest(string $url, string $method = 'GET', ?array $jsonBody = null, int $timeout = 8, array $auth = []): array
{
    $authHeaders = [];
    $tok  = trim((string) ($auth['api_token'] ?? ''));
    $usr  = trim((string) ($auth['username'] ?? ''));
    $pwd  = (string) ($auth['password'] ?? '');
    if ($tok !== '') {
        $authHeaders[] = 'Authorization: Bearer ' . $tok;
    } elseif ($usr !== '') {
        $authHeaders[] = 'Authorization: Basic ' . base64_encode($usr . ':' . $pwd);
    }

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        $headers = array_merge(['Accept: application/json'], $authHeaders);
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
        ];
        if ($method === 'POST') {
            $opts[CURLOPT_POST] = true;
            $payload = json_encode($jsonBody ?? [], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            $opts[CURLOPT_POSTFIELDS] = $payload !== false ? $payload : '{}';
            $headers[] = 'Content-Type: application/json';
        }
        $opts[CURLOPT_HTTPHEADER] = $headers;
        curl_setopt_array($ch, $opts);

        $body = curl_exec($ch);
        $err  = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false) {
            return ['ok' => false, 'code' => 0, 'body' => '', 'error' => $err ?: 'Koneksi ACS gagal'];
        }
        return ['ok' => ($code >= 200 && $code < 300), 'code' => $code, 'body' => (string) $body, 'error' => $code >= 400 ? "HTTP {$code}" : ''];
    }

    $hdrStr = "Accept: application/json\r\n"
        . ($method === 'POST' ? "Content-Type: application/json\r\n" : '')
        . ($authHeaders ? (implode("\r\n", $authHeaders) . "\r\n") : '');
    $ctxOpts = [
        'http' => [
            'method'        => $method,
            'timeout'       => $timeout,
            'ignore_errors' => true,
            'header'        => $hdrStr,
            'content'       => $method === 'POST' ? (string) json_encode($jsonBody ?? []) : '',
        ],
        'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
    ];
    $body = @file_get_contents($url, false, stream_context_create($ctxOpts));
    if ($body === false) {
        return ['ok' => false, 'code' => 0, 'body' => '', 'error' => 'Gagal menghubungi server ACS'];
    }
    $code = 200;
    if (!empty($http_response_header[0]) && preg_match('/\s(\d{3})\s/', $http_response_header[0], $m)) {
        $code = (int) $m[1];
    }
    return ['ok' => ($code >= 200 && $code < 300), 'code' => $code, 'body' => (string) $body, 'error' => $code >= 400 ? "HTTP {$code}" : ''];
}

function formatAgo(int $timestamp, int $now): string
{
    if ($timestamp <= 0) {
        return 'Belum pernah';
    }
    $diff = max(0, $now - $timestamp);
    if ($diff < 60) {
        return $diff . ' dtk lalu';
    }
    if ($diff < 3600) {
        return floor($diff / 60) . ' mnt lalu';
    }
    if ($diff < 86400) {
        return floor($diff / 3600) . ' jam lalu';
    }
    return floor($diff / 86400) . ' hari lalu';
}

function parseRxPower(mixed $raw): ?float
{
    if ($raw === null || $raw === '' || $raw === '-') {
        return null;
    }
    $str = trim((string) $raw);
    if (!preg_match('/-?\d+(?:[.,]\d+)?/', $str, $m)) {
        return null;
    }
    $val = (float) str_replace(',', '.', $m[0]);
    if ($val === 0.0) {
        return null;
    }
    // Beberapa ONT melapor dalam satuan 0.01 dBm (mis. -2145 -> -21.45)
    if ($val < -100.0) {
        $val = round($val / 100.0, 2);
    }
    return round($val, 2);
}

/* ==========================================================================
 * ALTERNATIF ACS: GPON OLT OPTICAL MODULE INFORMATION (WEB API /setModules & /getModules)
 * ========================================================================== */

function oltNormalizeBaseUrl(string $baseUrl): string
{
    $raw = trim($baseUrl);
    if ($raw === '') {
        return '';
    }
    if (!preg_match('#^https?://#i', $raw)) {
        $raw = 'http://' . $raw;
    }
    $parts = parse_url($raw);
    if (!is_array($parts) || empty($parts['host'])) {
        return rtrim($raw, '/');
    }
    $scheme = strtolower((string) ($parts['scheme'] ?? 'http'));
    $host   = (string) $parts['host'];
    $port   = isset($parts['port']) ? ':' . (int) $parts['port'] : '';
    return $scheme . '://' . $host . $port;
}

/**
 * @param array<string, string> $cookies
 */
function oltHttpPostJson(string $url, array $payload, string $token = '', int $timeout = 8, array $cookies = []): array
{
    if (!function_exists('curl_init')) {
        return ['ok' => false, 'code' => 0, 'data' => [], 'headers' => [], 'cookies' => [], 'error' => 'cURL tidak tersedia'];
    }
    $jsonBody    = (string) json_encode($payload, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    $respHeaders = [];
    $respCookies = [];
    $headers     = [
        'Content-Type: application/x-www-form-urlencoded;charset=utf-8',
        'Accept: application/json, text/plain, */*',
    ];
    if ($token !== '') {
        $headers[] = 'token: ' . $token;
    }
    if (!empty($cookies)) {
        $cookiePairs = [];
        foreach ($cookies as $ck => $cv) {
            if ($ck !== '' && $cv !== '') {
                $cookiePairs[] = $ck . '=' . $cv;
            }
        }
        if (!empty($cookiePairs)) {
            $headers[] = 'Cookie: ' . implode('; ', $cookiePairs);
        }
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_POST           => true,
        CURLOPT_POSTFIELDS     => $jsonBody,
        CURLOPT_HTTPHEADER     => $headers,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_TIMEOUT        => $timeout,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_HEADERFUNCTION => static function ($chObj, string $line) use (&$respHeaders, &$respCookies): int {
            $parts = explode(':', $line, 2);
            if (count($parts) === 2) {
                $hName = strtolower(trim($parts[0]));
                $hVal  = trim($parts[1]);
                if ($hName === 'set-cookie') {
                    $firstSeg = trim(explode(';', $hVal, 2)[0]);
                    $kv = explode('=', $firstSeg, 2);
                    if (count($kv) === 2 && trim($kv[0]) !== '') {
                        $respCookies[trim($kv[0])] = trim($kv[1]);
                    }
                } else {
                    $respHeaders[$hName] = $hVal;
                }
            }
            return strlen($line);
        },
    ]);

    $body = curl_exec($ch);
    $err  = curl_error($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if ($body === false) {
        return ['ok' => false, 'code' => 0, 'data' => [], 'headers' => $respHeaders, 'cookies' => $respCookies, 'error' => $err ?: 'Koneksi OLT gagal'];
    }
    if (in_array($code, [301, 302, 303, 307, 308], true)) {
        $loc = (string) ($respHeaders['location'] ?? '');
        $msg = stripos($loc, 'login') !== false
            ? "Sesi/token OLT ditolak atau kedaluwarsa (HTTP {$code} redirect ke login)"
            : "OLT mengalihkan koneksi ke {$loc} (HTTP {$code})";
        return ['ok' => false, 'code' => $code, 'data' => [], 'headers' => $respHeaders, 'cookies' => $respCookies, 'error' => $msg];
    }
    $decoded = json_decode((string) $body, true);
    return [
        'ok'      => ($code >= 200 && $code < 300) && is_array($decoded),
        'code'    => $code,
        'data'    => is_array($decoded) ? $decoded : [],
        'headers' => $respHeaders,
        'cookies' => $respCookies,
        'error'   => is_array($decoded) ? '' : "Respon OLT bukan JSON (HTTP {$code})",
    ];
}

function oltErrorText(int $code): string
{
    return match ($code) {
        6       => 'Username / password salah (errorCode 6)',
        14      => 'Password OLT salah (errorCode 14)',
        15      => 'Sesi login OLT penuh / maks 10 koneksi (errorCode 15)',
        16      => 'Token OLT tidak valid (errorCode 16)',
        22      => 'ONT tidak merespons (errorCode 22)',
        default => "OLT errorCode {$code}",
    };
}

function oltLoginToken(string $baseUrl, string $user, string $pass): array
{
    $base = oltNormalizeBaseUrl($baseUrl);
    if ($base === '') {
        return ['ok' => false, 'base' => '', 'token' => '', 'cookies' => [], 'error' => 'URL OLT kosong'];
    }

    $usr = $user !== '' ? $user : 'admin';
    $pwd = $pass !== '' ? $pass : 'admin';

    // GPON OLT Web API menggunakan md5("an3400" + password)
    $candidates = [
        md5('an3400' . $pwd),
        md5($pwd),
        $pwd,
    ];

    $lastErr = 'Login OLT gagal';
    foreach ($candidates as $hashPwd) {
        $res = oltHttpPostJson($base . '/setModules', [
            'login' => ['username' => $usr, 'password' => $hashPwd],
        ], '', 6);

        if (!$res['ok']) {
            $lastErr = $res['error'] ?: 'Gagal terhubung ke OLT';
            break;
        }
        $ec = (int) ($res['data']['errorCode'] ?? -1);
        if ($ec === 0) {
            $cookies = is_array($res['cookies'] ?? null) ? $res['cookies'] : [];
            $tok = trim((string) ($res['headers']['token'] ?? $cookies['token'] ?? ''));
            if ($tok !== '') {
                $cookies['token'] = $tok;
            }
            if (!isset($cookies['username'])) {
                $cookies['username'] = $usr;
            }
            if ($tok === '' && empty($cookies)) {
                return ['ok' => false, 'base' => $base, 'token' => '', 'cookies' => [], 'error' => 'OLT tidak mengembalikan token/cookie sesi'];
            }
            return ['ok' => true, 'base' => $base, 'token' => $tok, 'cookies' => $cookies, 'error' => ''];
        }
        $lastErr = oltErrorText($ec);
        if ($ec !== 14 && $ec !== 6) {
            break;
        }
    }

    return ['ok' => false, 'base' => $base, 'token' => '', 'cookies' => [], 'error' => $lastErr];
}

/**
 * @param array<string, string> $cookies
 */
function oltLogoutToken(string $base, string $token, array $cookies = []): void
{
    if ($base === '' || ($token === '' && empty($cookies))) {
        return;
    }
    oltHttpPostJson($base . '/setModules', ['logout' => ''], $token, 3, $cookies);
}

/**
 * Ambil peta PPPoE aktif & secret dari MikroTik untuk mencocokkan IP & PPPoE pada ONT OLT.
 *
 * @return array{by_key: array<string, array{user: string, ip: string, active: bool}>, list: array<int, array{user: string, comment: string, ip: string, active: bool}>}
 */
function acsFetchMikrotikPppoeMap(): array
{
    $empty = ['by_key' => [], 'list' => []];
    $host = (defined('ROUTER_HOST') && trim((string) ROUTER_HOST) !== '') ? trim((string) ROUTER_HOST) : trim((string) ($_SESSION['router_ip'] ?? ''));
    $user = (defined('ROUTER_USER') && (string) ROUTER_USER !== '') ? (string) ROUTER_USER : (string) ($_SESSION['router_user'] ?? '');
    $pass = (defined('ROUTER_PASS') && (string) ROUTER_PASS !== '') ? (string) ROUTER_PASS : (string) ($_SESSION['router_pass'] ?? '');
    $port = (defined('ROUTER_PORT') && (int) ROUTER_PORT > 0) ? (int) ROUTER_PORT : (int) ($_SESSION['router_port'] ?? 8728);

    if ($host === '' || $user === '' || $pass === '' || !class_exists('RouterosAPI')) {
        return $empty;
    }

    try {
        $api = new RouterosAPI();
        $api->debug    = false;
        $api->port     = $port > 0 ? $port : 8728;
        $api->timeout  = 3;
        $api->attempts = 1;
        if (!$api->connect($host, $user, $pass)) {
            return $empty;
        }
        $actives = $api->comm('/ppp/active/print', ['.proplist' => 'name,address,caller-id']);
        $secrets = $api->comm('/ppp/secret/print', ['.proplist' => 'name,comment,remote-address']);
        $api->disconnect();
    } catch (Throwable) {
        return $empty;
    }

    $activeMap = [];
    if (is_array($actives)) {
        foreach ($actives as $a) {
            if (!is_array($a) || empty($a['name'])) continue;
            $u = trim((string) $a['name']);
            $activeMap[strtolower($u)] = trim((string) ($a['address'] ?? ''));
        }
    }

    $byKey = [];
    $list  = [];
    $seen  = [];
    if (is_array($secrets)) {
        foreach ($secrets as $s) {
            if (!is_array($s) || empty($s['name'])) continue;
            $u   = trim((string) $s['name']);
            $uk  = strtolower($u);
            $cmt = trim((string) ($s['comment'] ?? ''));
            $isAct = array_key_exists($uk, $activeMap);
            $ip    = $isAct ? $activeMap[$uk] : trim((string) ($s['remote-address'] ?? ''));
            $entry = ['user' => $u, 'comment' => $cmt, 'ip' => $ip, 'active' => $isAct];
            $byKey[$uk] = $entry;
            if ($cmt !== '') {
                $byKey[strtolower($cmt)] = $entry;
            }
            $list[] = $entry;
            $seen[$uk] = true;
        }
    }
    foreach ($activeMap as $uk => $ip) {
        if (!isset($seen[$uk])) {
            $entry = ['user' => $uk, 'comment' => '', 'ip' => $ip, 'active' => true];
            $byKey[$uk] = $entry;
            $list[] = $entry;
        }
    }
    return ['by_key' => $byKey, 'list' => $list];
}

function acsMatchPppoeForOnt(array $pppoeMap, string $ontName, string $sn): ?array
{
    $byKey = $pppoeMap['by_key'] ?? [];
    $list  = $pppoeMap['list'] ?? [];
    foreach ([$ontName, $sn] as $cand) {
        $k = strtolower(trim($cand));
        if ($k !== '' && isset($byKey[$k])) {
            return $byKey[$k];
        }
    }
    $needle = strtolower(trim($ontName));
    if (strlen($needle) >= 4) {
        foreach ($list as $item) {
            $u = strtolower($item['user']);
            $c = strtolower($item['comment']);
            if ($u !== '' && (str_contains($needle, $u) || str_contains($u, $needle))) {
                return $item;
            }
            if ($c !== '' && (str_contains($needle, $c) || str_contains($c, $needle))) {
                return $item;
            }
        }
    }
    return null;
}

/**
 * Ambil detail WAN (IP & PPPoE) dan SSID Wi-Fi satu ONT dari GPON OLT.
 *
 * @return array{ok: bool, wan: array<int, array<string, mixed>>, ssids: array<int, array<string, mixed>>, error: string}
 */
function oltFetchOntDetail(string $baseUrl, string $user, string $pass, string $ontPath): array
{
    if (!preg_match('/^(\d+)\/(\d+):(\d+)$/', trim($ontPath), $m)) {
        return ['ok' => false, 'wan' => [], 'ssids' => [], 'error' => 'Format Port ONT tidak valid'];
    }
    $login = oltLoginToken($baseUrl, $user, $pass);
    if (!$login['ok']) {
        return ['ok' => false, 'wan' => [], 'ssids' => [], 'error' => $login['error']];
    }

    $base    = $login['base'];
    $token   = $login['token'];
    $cookies = is_array($login['cookies'] ?? null) ? $login['cookies'] : [];
    $params  = [
        'slotNumber'          => (int) $m[1],
        'ponPort'             => (int) $m[2],
        'authorizationNumber' => (int) $m[3],
    ];

    $wanList  = [];
    $ssidList = [];
    try {
        $wRes = oltHttpPostJson($base . '/getModules', ['wanConfig' => $params], $token, 10, $cookies);
        if ($wRes['ok'] && isset($wRes['data']['wanConfig']['list']) && is_array($wRes['data']['wanConfig']['list'])) {
            foreach ($wRes['data']['wanConfig']['list'] as $w) {
                if (!is_array($w)) continue;
                $wanList[] = [
                    'id'       => $w['id'] ?? '',
                    'mode'     => ((int) ($w['dspMode'] ?? 0) === 2) ? 'PPPoE' : (((int) ($w['connectMode'] ?? 0) === 0) ? 'Bridge' : 'IPoE/DHCP'),
                    'username' => trim((string) ($w['username'] ?? ($w['userName'] ?? ''))),
                    'ip'       => trim((string) ($w['ipAddress'] ?? ($w['ip'] ?? ''))),
                    'vlan'     => ((int) ($w['vlanId'] ?? 65535) === 65535) ? '' : (string) $w['vlanId'],
                    'status'   => trim((string) ($w['wanStatus'] ?? ($w['status'] ?? ''))),
                ];
            }
        }
        $sRes = oltHttpPostJson($base . '/getModules', ['ssidConfig' => $params], $token, 10, $cookies);
        if ($sRes['ok'] && isset($sRes['data']['ssidConfig']) && is_array($sRes['data']['ssidConfig'])) {
            $rawSsids = is_array($sRes['data']['ssidConfig']['list'] ?? null)
                ? $sRes['data']['ssidConfig']['list']
                : $sRes['data']['ssidConfig'];
            foreach ($rawSsids as $s) {
                if (!is_array($s)) continue;
                $name = trim((string) ($s['name'] ?? ($s['ssid'] ?? ($s['ssidName'] ?? ''))));
                if ($name === '') continue;
                $idx  = (int) ($s['index'] ?? 0);
                $band = $idx >= 5 ? '5G' : '2.4G';
                $ssidList[] = [
                    'band'   => $band,
                    'index'  => $idx,
                    'name'   => $name,
                    'enable' => (int) ($s['enable'] ?? ($s['ssidEnable'] ?? 1)) === 1,
                ];
            }
        }
    } finally {
        oltLogoutToken($base, $token, $cookies);
    }

    return ['ok' => true, 'wan' => $wanList, 'ssids' => $ssidList, 'error' => ''];
}

/**
 * Ambil seluruh ONT dari ONT List (ontStatusInfo) + Optical Module (onuLightInfo) GPON OLT.
 *
 * @return array{ok: bool, total: int, devices: array<int, array<string, mixed>>, error: string}
 */
function oltFetchOpticalDevices(string $baseUrl, string $user, string $pass): array
{
    $login = oltLoginToken($baseUrl, $user, $pass);
    if (!$login['ok']) {
        return ['ok' => false, 'total' => 0, 'devices' => [], 'error' => $login['error']];
    }

    $base       = $login['base'];
    $token      = $login['token'];
    $cookies    = is_array($login['cookies'] ?? null) ? $login['cookies'] : [];
    $statusRows = [];
    $lightRows  = [];
    $total      = 0;

    try {
        // 1) Ambil daftar lengkap ONT (Online & Offline) dari ontStatusInfo
        $stTotal = 0;
        for ($page = 1; $page <= 10; $page++) {
            $stRes = oltHttpPostJson($base . '/getModules', [
                'ontStatusInfo' => [
                    'slotNumber' => 1,
                    'ponPort'    => 0,
                    'sn'         => '',
                    'ontName'    => '',
                    'pageNum'    => $page,
                    'pageCount'  => 128,
                    'sortProp'   => '',
                    'sortType'   => '',
                ],
            ], $token, 10, $cookies);
            if (!$stRes['ok'] || !isset($stRes['data']['ontStatusInfo']) || !is_array($stRes['data']['ontStatusInfo'])) {
                break;
            }
            $stBlock = $stRes['data']['ontStatusInfo'];
            $stList  = is_array($stBlock['list'] ?? null) ? $stBlock['list'] : [];
            $stTotal = max($stTotal, (int) ($stBlock['total'] ?? count($stList)));
            foreach ($stList as $item) {
                if (is_array($item)) {
                    $statusRows[] = $item;
                }
            }
            if (count($stList) < 128 || count($statusRows) >= $stTotal) {
                break;
            }
        }

        // 2) Ambil Optical Module Information (onuLightInfo) untuk RX/TX/Suhu/Jarak
        for ($page = 1; $page <= 10; $page++) {
            $res = oltHttpPostJson($base . '/getModules', [
                'onuLightInfo' => [
                    'slotNumber' => 1,
                    'ponPort'    => 0,
                    'sn'         => '',
                    'ontName'    => '',
                    'pageNum'    => $page,
                    'pageCount'  => 128,
                    'sortProp'   => '',
                    'sortType'   => '',
                ],
            ], $token, 10, $cookies);

            if (!$res['ok']) {
                if (!empty($statusRows)) {
                    break;
                }
                return ['ok' => false, 'total' => 0, 'devices' => [], 'error' => $res['error']];
            }
            $ec            = (int) ($res['data']['errorCode'] ?? 0);
            $hasLightBlock = isset($res['data']['onuLightInfo']) && is_array($res['data']['onuLightInfo']);
            $block         = $hasLightBlock ? $res['data']['onuLightInfo'] : [];
            $list          = is_array($block['list'] ?? null) ? $block['list'] : [];

            if ($page === 1 && empty($list) && empty($statusRows)) {
                if ($ec !== 0) {
                    return ['ok' => false, 'total' => 0, 'devices' => [], 'error' => oltErrorText($ec)];
                }
                if (!$hasLightBlock) {
                    $keys = implode(', ', array_keys($res['data']));
                    return ['ok' => false, 'total' => 0, 'devices' => [], 'error' => 'Respon OLT tidak berisi onuLightInfo (keys: ' . ($keys !== '' ? $keys : 'kosong') . ')'];
                }
            }
            if ($ec !== 0 && empty($list)) {
                break;
            }
            $total = max($total, (int) ($block['total'] ?? count($list)));
            foreach ($list as $item) {
                if (is_array($item)) {
                    $lightRows[] = $item;
                }
            }
            if (count($list) < 128 || count($lightRows) >= $total) {
                break;
            }
        }
    } finally {
        oltLogoutToken($base, $token, $cookies);
    }

    // Index onuLightInfo berdasarkan ont & sn
    $lightByOnt = [];
    $lightBySn  = [];
    foreach ($lightRows as $lr) {
        $lOnt = trim((string) ($lr['ont'] ?? ''));
        $lSn  = strtoupper(trim((string) ($lr['sn'] ?? '')));
        if ($lOnt !== '') $lightByOnt[$lOnt] = $lr;
        if ($lSn !== '')  $lightBySn[$lSn]   = $lr;
    }

    // Gabungkan ontStatusInfo + onuLightInfo (agar ONT offline tetap muncul!)
    $merged = [];
    $seenKey = [];
    foreach ($statusRows as $sr) {
        $sOnt = trim((string) ($sr['ont'] ?? ''));
        $sSn  = strtoupper(trim((string) ($sr['sn'] ?? '')));
        $lr   = ($sOnt !== '' && isset($lightByOnt[$sOnt]))
            ? $lightByOnt[$sOnt]
            : (($sSn !== '' && isset($lightBySn[$sSn])) ? $lightBySn[$sSn] : []);
        $row = array_merge($sr, $lr);
        $merged[] = $row;
        if ($sOnt !== '') $seenKey['ont:' . $sOnt] = true;
        if ($sSn !== '')  $seenKey['sn:' . $sSn]   = true;
    }
    foreach ($lightRows as $lr) {
        $lOnt = trim((string) ($lr['ont'] ?? ''));
        $lSn  = strtoupper(trim((string) ($lr['sn'] ?? '')));
        if (($lOnt !== '' && isset($seenKey['ont:' . $lOnt])) || ($lSn !== '' && isset($seenKey['sn:' . $lSn]))) {
            continue;
        }
        $merged[] = $lr;
    }

    $pppoeMap = acsFetchMikrotikPppoeMap();
    $now      = time();
    $devices  = [];
    foreach ($merged as $item) {
        $ont     = trim((string) ($item['ont'] ?? ''));
        if ($ont === '' && isset($item['slotNumber'], $item['ponPort'], $item['authorizationNumber'])) {
            $ont = $item['slotNumber'] . '/' . $item['ponPort'] . ':' . $item['authorizationNumber'];
        }
        $sn      = trim((string) ($item['sn'] ?? ''));
        $ontName = trim((string) ($item['ontName'] ?? ''));
        $model   = trim((string) ($item['model'] ?? ($item['ontType'] ?? '-')));
        $rxRaw   = trim((string) ($item['receivePower'] ?? ($item['rxPower'] ?? '')));
        $txRaw   = trim((string) ($item['sendPower'] ?? ($item['txPower'] ?? '')));
        $rtt     = trim((string) ($item['rtt'] ?? ''));
        $tempRaw = trim((string) ($item['temperature'] ?? ''));
        $phase   = trim((string) ($item['phaseState'] ?? ''));
        $deregReason = trim((string) ($item['deregisterReason'] ?? ''));
        $deregTime   = trim((string) ($item['deregisterTime'] ?? ''));

        $rxVal   = ($rxRaw === '' || $rxRaw === '0.00' || $rxRaw === '-') ? null : parseRxPower($rxRaw);
        $txVal   = ($txRaw === '' || $txRaw === '0.00' || $txRaw === '-') ? null : parseRxPower($txRaw);
        if ($phase !== '') {
            $pLow = strtolower($phase);
            $isOn = in_array($pLow, ['working', 'online', 'up', 'normal'], true) || ($rxVal !== null || $txVal !== null);
        } else {
            $isOn = $rxVal !== null || $txVal !== null;
        }
        $isBadRx = $rxVal !== null && $rxVal <= -27.0;
        $isWarn  = $rxVal !== null && $rxVal > -27.0 && $rxVal <= -24.0;

        $rxPct = 0;
        if ($rxVal !== null) {
            $clamped = max(-30.0, min(-14.0, $rxVal));
            $rxPct   = (int) round((($clamped + 30.0) / 16.0) * 92 + 8);
        }

        $pppoeMatch = acsMatchPppoeForOnt($pppoeMap, $ontName, $sn);
        $ipAddr     = ($pppoeMatch !== null && $pppoeMatch['ip'] !== '') ? $pppoeMatch['ip'] : '-';
        $pppoeUser  = ($pppoeMatch !== null) ? $pppoeMatch['user'] : '';

        $temp = ($tempRaw !== '' && $tempRaw !== '0.00') ? $tempRaw : '';
        $ponLabel = $ont !== '' ? ('PON ' . preg_replace('/^\d+\//', '', $ont)) : '-';
        $descParts = [];
        if ($ontName !== '') {
            $descParts[] = $ontName;
        }
        if ($txVal !== null) {
            $descParts[] = 'TX ' . number_format($txVal, 2) . ' dBm';
        }
        if ($rtt !== '' && $rtt !== '0') {
            $descParts[] = $rtt . 'm';
        }
        if (!$isOn && $deregReason !== '') {
            $descParts[] = $deregReason;
        }

        $lastFmt = $ont !== '' ? ('ONT ' . $ont) : '-';
        if (!$isOn && $deregTime !== '') {
            $lastFmt .= ' · ' . $deregTime;
        }

        $devices[] = [
            'id'         => $ont !== '' ? ($ont . '|' . $sn) : $sn,
            'ont_path'   => $ont,
            'serial'     => $sn !== '' ? $sn : '-',
            'vendor'     => $ponLabel,
            'model'      => $model !== '' ? $model : '-',
            'ip'         => $ipAddr,
            'pppoe_user' => $pppoeUser,
            'ssid'       => $descParts !== [] ? implode(' · ', $descParts) : '-',
            'rx'         => $rxVal,
            'rx_pct'     => $rxPct,
            'is_bad_rx'  => $isBadRx,
            'is_warn_rx' => $isWarn,
            'temp'       => $temp,
            'is_online'  => $isOn,
            'last_ts'    => $isOn ? $now : 0,
            'last_ago'   => $isOn ? 'OLT Live' : ($phase !== '' ? ucfirst($phase) : 'LOS / Offline'),
            'last_fmt'   => $lastFmt,
        ];
    }

    return ['ok' => true, 'total' => count($devices), 'devices' => $devices, 'error' => ''];
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken      = (string) $_SESSION['csrf_token'];
$successMessage = null;
$errorMessage   = null;

/* ---------- AJAX DETAIL WAN / PPPoE / SSID ONT OLT ---------- */
if (isset($_POST['ajax']) && $_POST['ajax'] === 'olt_ont_detail') {
    header('Content-Type: application/json; charset=utf-8');
    $postedToken = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrfToken, $postedToken)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Token keamanan tidak valid.']);
        exit;
    }
    $ontPath = trim((string) ($_POST['ont_path'] ?? ''));
    $srv     = acsServersGetActive();
    if (!is_array($srv) || strtolower((string) ($srv['server_type'] ?? '')) !== 'olt') {
        echo json_encode(['ok' => false, 'message' => 'Server aktif bukan GPON OLT.']);
        exit;
    }
    $res = oltFetchOntDetail(
        (string) ($srv['url'] ?? ''),
        (string) ($srv['username'] ?? 'admin'),
        (string) ($srv['password'] ?? 'admin'),
        $ontPath
    );
    echo json_encode($res, JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------- AJAX TES KONEKSI SERVER ACS ---------- */
if (isset($_POST['ajax']) && $_POST['ajax'] === 'test_acs_server') {
    header('Content-Type: application/json; charset=utf-8');
    $postedToken = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrfToken, $postedToken)) {
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Token keamanan tidak valid.']);
        exit;
    }
    $srvId   = max(0, (int) ($_POST['server_id'] ?? 0));
    $srvType = strtolower(trim((string) ($_POST['server_type'] ?? '')));
    $urlIn   = trim((string) ($_POST['url'] ?? ''));
    $auth    = [
        'username'  => trim((string) ($_POST['username'] ?? '')),
        'password'  => (string) ($_POST['password'] ?? ''),
        'api_token' => trim((string) ($_POST['api_token'] ?? '')),
    ];
    if ($srvId > 0) {
        $srvRow = acsServersFind($srvId);
        if ($srvRow !== null) {
            if ($srvType === '') $srvType = strtolower((string) ($srvRow['server_type'] ?? 'genieacs'));
            if ($urlIn === '') $urlIn = (string) $srvRow['url'];
            if ($auth['username'] === '') $auth['username'] = (string) ($srvRow['username'] ?? '');
            if ($auth['password'] === '') $auth['password'] = (string) ($srvRow['password'] ?? '');
            if ($auth['api_token'] === '') $auth['api_token'] = (string) ($srvRow['api_token'] ?? '');
        }
    }
    if ($srvType === 'olt') {
        $t0 = microtime(true);
        $login = oltLoginToken($urlIn, $auth['username'], $auth['password']);
        $ms = (int) round((microtime(true) - $t0) * 1000);
        if (!$login['ok']) {
            echo json_encode(['ok' => false, 'message' => "{$login['error']} ({$ms} ms)"], JSON_UNESCAPED_UNICODE);
            exit;
        }
        $cntInfo = 0;
        $qCookies = is_array($login['cookies'] ?? null) ? $login['cookies'] : [];
        try {
            $qRes = oltHttpPostJson($login['base'] . '/getModules', [
                'onuLightInfo' => ['slotNumber' => 1, 'ponPort' => 0, 'sn' => '', 'ontName' => '', 'pageNum' => 1, 'pageCount' => 1, 'sortProp' => '', 'sortType' => ''],
            ], $login['token'], 6, $qCookies);
            if (!$qRes['ok']) {
                echo json_encode(['ok' => false, 'message' => ($qRes['error'] ?: 'Gagal membaca Optical Module OLT') . " ({$ms} ms)"], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $qEc = (int) ($qRes['data']['errorCode'] ?? 0);
            if ($qEc !== 0 && !isset($qRes['data']['onuLightInfo'])) {
                echo json_encode(['ok' => false, 'message' => oltErrorText($qEc) . " ({$ms} ms)"], JSON_UNESCAPED_UNICODE);
                exit;
            }
            $cntInfo = (int) ($qRes['data']['onuLightInfo']['total'] ?? 0);
        } finally {
            oltLogoutToken($login['base'], $login['token'], $qCookies);
        }
        echo json_encode([
            'ok'      => true,
            'message' => "Terhubung ke OLT Optical Module ({$ms} ms · {$cntInfo} ONT terbaca)",
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $ep = normalizeAcsUrl($urlIn);
    if ($ep['devices'] === '') {
        echo json_encode(['ok' => false, 'message' => 'URL Server ACS belum diisi.']);
        exit;
    }
    $t0  = microtime(true);
    $res = acsHttpRequest($ep['devices'] . '?limit=1&projection=_id', 'GET', null, 6, $auth);
    $ms  = (int) round((microtime(true) - $t0) * 1000);
    if ($res['ok']) {
        $arr = json_decode($res['body'], true);
        if (is_array($arr)) {
            echo json_encode([
                'ok'      => true,
                'message' => "Terhubung ke GenieACS ({$ms} ms · HTTP {$res['code']})",
            ], JSON_UNESCAPED_UNICODE);
            exit;
        }
        echo json_encode([
            'ok'      => false,
            'message' => "Server merespons HTTP {$res['code']} ({$ms} ms) tetapi bukan JSON GenieACS NBI (cek port 7557).",
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
    echo json_encode([
        'ok'      => false,
        'message' => 'Gagal terhubung (' . ($res['error'] ?: 'timeout') . ", {$ms} ms).",
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

/* ---------- AKSI POST: KELOLA SERVER ACS & PERINTAH CPE ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string) ($_POST['csrf_token'] ?? '');
    $action      = trim((string) ($_POST['action'] ?? ''));

    if (!hash_equals($csrfToken, $postedToken)) {
        $errorMessage = 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.';
    } elseif ($action === 'save_acs_server') {
        try {
            acsServersSave([
                'id'          => (int) ($_POST['server_id'] ?? 0),
                'server_type' => (string) ($_POST['server_type'] ?? 'genieacs'),
                'name'        => (string) ($_POST['server_name'] ?? ''),
                'url'        => (string) ($_POST['server_url'] ?? ''),
                'username'   => (string) ($_POST['server_user'] ?? ''),
                'password'   => (string) ($_POST['server_pass'] ?? ''),
                'api_token'  => (string) ($_POST['server_token'] ?? ''),
                'notes'      => (string) ($_POST['server_notes'] ?? ''),
                'is_active'  => !empty($_POST['server_active']),
                'clear_auth' => !empty($_POST['clear_auth']),
            ]);
            $successMessage = ((int) ($_POST['server_id'] ?? 0) > 0)
                ? 'Server ACS berhasil diperbarui.'
                : 'Server ACS baru berhasil ditambahkan.';
        } catch (Throwable $e) {
            $errorMessage = $e->getMessage();
        }
    } elseif ($action === 'activate_acs_server') {
        try {
            $srv = acsServersSetActive((int) ($_POST['server_id'] ?? 0));
            $successMessage = 'Server ACS aktif diganti ke "' . $srv['name'] . '".';
        } catch (Throwable $e) {
            $errorMessage = $e->getMessage();
        }
    } elseif ($action === 'delete_acs_server') {
        try {
            acsServersDelete((int) ($_POST['server_id'] ?? 0));
            $successMessage = 'Server ACS berhasil dihapus.';
        } catch (Throwable $e) {
            $errorMessage = $e->getMessage();
        }
    }
}

$acsServers   = acsServersList();
$activeAcs    = acsServersGetActive();
$activeType   = is_array($activeAcs) ? strtolower(trim((string) ($activeAcs['server_type'] ?? 'genieacs'))) : 'genieacs';
if (!in_array($activeType, ['genieacs', 'olt'], true)) {
    $activeType = 'genieacs';
}
$isOltMode    = ($activeType === 'olt');
$acsAuth      = is_array($activeAcs) ? [
    'username'  => (string) ($activeAcs['username'] ?? ''),
    'password'  => (string) ($activeAcs['password'] ?? ''),
    'api_token' => (string) ($activeAcs['api_token'] ?? ''),
] : [];

$rawAcsUrl = is_array($activeAcs) ? trim((string) ($activeAcs['url'] ?? '')) : '';
if ($rawAcsUrl === '' && defined('ACS_URL')) {
    $rawAcsUrl = trim((string) ACS_URL);
}
if ($rawAcsUrl === '' && function_exists('setting')) {
    $rawAcsUrl = trim((string) setting('acs_url', ''));
}
$acsEndpoints = normalizeAcsUrl($rawAcsUrl);

$initialFilter = strtolower(trim((string) ($_GET['filter'] ?? 'all')));
if (!in_array($initialFilter, ['all', 'online', 'offline', 'lowrx'], true)) {
    $initialFilter = 'all';
}

/* ---------- AKSI POST GENIEACS (SUMMON / REBOOT / UBAH SSID) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string) ($_POST['csrf_token'] ?? '');
    $action      = trim((string) ($_POST['action'] ?? ''));

    if (in_array($action, ['summon', 'reboot', 'set_wifi'], true)) {
        if (!hash_equals($csrfToken, $postedToken)) {
            $errorMessage = 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.';
        } elseif ($isOltMode) {
            $deviceId = trim((string) ($_POST['device_id'] ?? ''));
            if ($action === 'summon' && str_contains($deviceId, '|')) {
                [$ontPath, $sn] = explode('|', $deviceId, 2);
                if (preg_match('/^(\d+)\/(\d+):(\d+)$/', trim($ontPath), $m)) {
                    $login = oltLoginToken($rawAcsUrl, $acsAuth['username'] ?? 'admin', $acsAuth['password'] ?? 'admin');
                    if (!$login['ok']) {
                        $errorMessage = $login['error'];
                    } else {
                        $refCookies = is_array($login['cookies'] ?? null) ? $login['cookies'] : [];
                        try {
                            $refRes = oltHttpPostJson($login['base'] . '/getModules', [
                                'refreshLightInfo' => [
                                    'slotNumber'          => (int) $m[1],
                                    'ponPort'             => (int) $m[2],
                                    'authorizationNumber' => (int) $m[3],
                                    'sn'                  => trim($sn),
                                ],
                            ], $login['token'], 10, $refCookies);
                            $info = $refRes['data']['refreshLightInfo'] ?? null;
                            if (is_array($info)) {
                                $rxTxt = (string) ($info['receivePower'] ?? '-');
                                $txTxt = (string) ($info['sendPower'] ?? '-');
                                $successMessage = "Refresh Optical {$sn} (ONT {$ontPath}) berhasil: RX {$rxTxt} dBm · TX {$txTxt} dBm.";
                            } else {
                                $errorMessage = $refRes['error'] ?: 'Gagal refresh data optical dari OLT.';
                            }
                        } finally {
                            oltLogoutToken($login['base'], $login['token'], $refCookies);
                        }
                    }
                } else {
                    $errorMessage = 'Format ID ONT tidak valid.';
                }
            } else {
                $errorMessage = 'Aksi Reboot/Wi-Fi hanya tersedia pada server GenieACS (TR-069).';
            }
        } elseif ($acsEndpoints['base'] === '') {
            $errorMessage = 'URL Server ACS belum dikonfigurasi. Klik "+ Server ACS" untuk menambahkan.';
        } else {
            $deviceId = trim((string) ($_POST['device_id'] ?? ''));
            if ($deviceId === '') {
                $errorMessage = 'ID perangkat CPE tidak valid.';
            } else {
                $taskUrl = $acsEndpoints['base'] . '/devices/' . rawurlencode($deviceId) . '/tasks?connection_request';
                $payload = null;
                $okLabel = '';

                if ($action === 'summon') {
                    $payload = ['name' => 'refreshObject', 'objectName' => ''];
                    $okLabel = "Perintah Summon/Refresh dikirim ke {$deviceId}.";
                } elseif ($action === 'reboot') {
                    $payload = ['name' => 'reboot'];
                    $okLabel = "Perintah Reboot dikirim ke {$deviceId}.";
                } elseif ($action === 'set_wifi') {
                    $newSsid = trim((string) ($_POST['ssid'] ?? ''));
                    $newPass = trim((string) ($_POST['wifi_pass'] ?? ''));
                    if ($newSsid === '') {
                        $errorMessage = 'Nama SSID Wi-Fi tidak boleh kosong.';
                    } elseif ($newPass !== '' && strlen($newPass) < 8) {
                        $errorMessage = 'Password Wi-Fi minimal 8 karakter (atau kosongkan jika tidak diubah).';
                    } else {
                        $params = [
                            ['InternetGatewayDevice.LANDevice.1.WLANConfiguration.1.SSID', $newSsid, 'xsd:string'],
                        ];
                        if ($newPass !== '') {
                            $params[] = ['InternetGatewayDevice.LANDevice.1.WLANConfiguration.1.PreSharedKey.1.KeyPassphrase', $newPass, 'xsd:string'];
                            $params[] = ['InternetGatewayDevice.LANDevice.1.WLANConfiguration.1.KeyPassphrase', $newPass, 'xsd:string'];
                        }
                        $payload = [
                            'name'            => 'setParameterValues',
                            'parameterValues' => $params,
                        ];
                        $okLabel = "Pembaruan Wi-Fi ({$newSsid}) dikirim ke {$deviceId}.";
                    }
                }

                if ($payload !== null) {
                    $resp = acsHttpRequest($taskUrl, 'POST', $payload, 8, $acsAuth);
                    if ($resp['ok'] || $resp['code'] === 202) {
                        $successMessage = $okLabel . ($resp['code'] === 202 ? ' (Antrean: CPE sedang offline/sibuk)' : '');
                    } else {
                        $errorMessage = 'Gagal mengirim perintah ke ACS: ' . ($resp['error'] ?: 'HTTP ' . $resp['code']);
                    }
                }
            }
        }
    }
}

/* ---------- AMBIL DAFTAR PERANGKAT DARI GENIEACS ---------- */
$devices = [];
$stats   = [
    'total'   => 0,
    'online'  => 0,
    'offline' => 0,
    'low_rx'  => 0,
];

if ($isOltMode) {
    if ($rawAcsUrl === '') {
        $errorMessage = $errorMessage ?? 'URL OLT belum dikonfigurasi.';
    } else {
        $oltRes = oltFetchOpticalDevices($rawAcsUrl, $acsAuth['username'] ?? 'admin', $acsAuth['password'] ?? 'admin');
        if (!$oltRes['ok']) {
            $errorMessage = $errorMessage ?? ('Koneksi ke OLT gagal: ' . $oltRes['error']);
        } else {
            $devices = $oltRes['devices'];
            foreach ($devices as $od) {
                $stats['total']++;
                if (!empty($od['is_online'])) {
                    $stats['online']++;
                } else {
                    $stats['offline']++;
                }
                if (!empty($od['is_bad_rx'])) {
                    $stats['low_rx']++;
                }
            }
        }
    }
} elseif ($acsEndpoints['devices'] === '') {
    $errorMessage = $errorMessage ?? 'Server GenieACS belum ditambahkan. Klik tombol "➕ Server ACS" di kanan atas untuk menambahkan server.';
} else {
    $projection = implode(',', [
        '_id',
        '_deviceId',
        '_productClass',
        '_lastInform',
        'VirtualParameters.get_active_ip',
        'VirtualParameters.rx_power',
        'VirtualParameters.temp',
        'InternetGatewayDevice.LANDevice.1.WLANConfiguration.1.SSID',
        'InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANPPPConnection.1.ExternalIPAddress',
        'InternetGatewayDevice.WANDevice.1.WANConnectionDevice.1.WANIPConnection.1.ExternalIPAddress',
        'InternetGatewayDevice.WANDevice.1.X_GponInterafceConfig.RXPower',
        'Device.WiFi.SSID.1.SSID',
    ]);

    $queryUrl = $acsEndpoints['devices'] . '?projection=' . urlencode($projection);
    $res      = acsHttpRequest($queryUrl, 'GET', null, 8, $acsAuth);

    if (!$res['ok']) {
        $errorMessage = $errorMessage ?? ('Koneksi ke GenieACS gagal (' . ($res['error'] ?: 'timeout') . '). URL: ' . $acsEndpoints['devices']);
    } else {
        $decoded = json_decode($res['body'], true);
        if (!is_array($decoded)) {
            $errorMessage = $errorMessage ?? 'Respon GenieACS tidak berupa JSON valid.';
        } else {
            $now = time();
            foreach ($decoded as $d) {
                if (!is_array($d)) {
                    continue;
                }
                $id     = trim((string) ($d['_id'] ?? ''));
                $serial = trim((string) acsGet($d, ['_deviceId', '_SerialNumber'], $id));
                $vendor = trim((string) acsGet($d, ['_deviceId', '_Manufacturer'], ''));
                $model  = trim((string) (acsGet($d, ['_deviceId', '_ProductClass']) ?? ($d['_productClass'] ?? '-')));

                $ip = trim((string) (
                    acsGet($d, ['VirtualParameters', 'get_active_ip', '_value'])
                    ?? acsGet($d, ['InternetGatewayDevice', 'WANDevice', '1', 'WANConnectionDevice', '1', 'WANPPPConnection', '1', 'ExternalIPAddress', '_value'])
                    ?? acsGet($d, ['InternetGatewayDevice', 'WANDevice', '1', 'WANConnectionDevice', '1', 'WANIPConnection', '1', 'ExternalIPAddress', '_value'])
                    ?? '-'
                ));
                if ($ip === '') {
                    $ip = '-';
                }

                $ssid = trim((string) (
                    acsGet($d, ['InternetGatewayDevice', 'LANDevice', '1', 'WLANConfiguration', '1', 'SSID', '_value'])
                    ?? acsGet($d, ['Device', 'WiFi', 'SSID', '1', 'SSID', '_value'])
                    ?? '-'
                ));
                if ($ssid === '') {
                    $ssid = '-';
                }

                $rxRaw = acsGet($d, ['VirtualParameters', 'rx_power', '_value'])
                    ?? acsGet($d, ['InternetGatewayDevice', 'WANDevice', '1', 'X_GponInterafceConfig', 'RXPower', '_value']);
                $rxVal = parseRxPower($rxRaw);

                $tempRaw = acsGet($d, ['VirtualParameters', 'temp', '_value']);
                $temp    = ($tempRaw !== null && $tempRaw !== '') ? trim((string) $tempRaw) : '';

                $lastInformRaw = (string) ($d['_lastInform'] ?? '');
                $lastInformTs  = $lastInformRaw !== '' ? (int) strtotime($lastInformRaw) : 0;
                $isOnline      = $lastInformTs > 0 && ($now - $lastInformTs) < 300;
                $isBadRx       = $rxVal !== null && $rxVal <= -27.0;
                $isWarnRx      = $rxVal !== null && $rxVal > -27.0 && $rxVal <= -24.0;

                // Persentase bar sinyal optik (-14 dBm = 100%, -30 dBm = 8%)
                $rxPct = 0;
                if ($rxVal !== null) {
                    $clamped = max(-30.0, min(-14.0, $rxVal));
                    $rxPct   = (int) round((($clamped + 30.0) / 16.0) * 92 + 8);
                }

                $stats['total']++;
                if ($isOnline) {
                    $stats['online']++;
                } else {
                    $stats['offline']++;
                }
                if ($isBadRx) {
                    $stats['low_rx']++;
                }

                $devices[] = [
                    'id'          => $id !== '' ? $id : $serial,
                    'serial'      => $serial !== '' ? $serial : '-',
                    'vendor'      => $vendor,
                    'model'       => $model !== '' ? $model : '-',
                    'ip'          => $ip,
                    'ssid'        => $ssid,
                    'rx'          => $rxVal,
                    'rx_pct'      => $rxPct,
                    'is_bad_rx'   => $isBadRx,
                    'is_warn_rx'  => $isWarnRx,
                    'temp'        => $temp,
                    'is_online'   => $isOnline,
                    'last_ts'     => $lastInformTs,
                    'last_ago'    => formatAgo($lastInformTs, $now),
                    'last_fmt'    => $lastInformTs > 0 ? date('d M H:i', $lastInformTs) : '-',
                ];
            }
        }
    }
}

// Urutkan: Bad RX paling atas -> Offline -> Online normal
usort($devices, static function (array $a, array $b): int {
    $scoreA = ($a['is_bad_rx'] ? 0 : (!$a['is_online'] ? 1 : 2));
    $scoreB = ($b['is_bad_rx'] ? 0 : (!$b['is_online'] ? 1 : 2));
    if ($scoreA !== $scoreB) {
        return $scoreA <=> $scoreB;
    }
    return strcasecmp($a['serial'], $b['serial']);
});

$onlinePct = $stats['total'] > 0 ? round(($stats['online'] / $stats['total']) * 100) : 0;

$pageTitle = 'ACS / CPE Management';
$bodyClass = 'light';

$pageCss = 'css/mikrotik-acs.css';
include __DIR__ . '/../../../partials/layout.php';
?>

<header class="mk-topbar">
    <div class="mk-title-group">
        <h1>🛰️ ACS / CPE Manager</h1>
        <button type="button" class="mk-router-chip" onclick="openAcsServersModal()" title="Klik untuk ganti / tambah Server ACS / OLT" style="cursor:pointer;border:1px solid rgba(59,130,246,.35);">
            <?= $isOltMode ? '🔆' : '🔗' ?> <?= acsEsc(is_array($activeAcs) ? ($activeAcs['name'] . ' · ' . $acsEndpoints['base']) : ($acsEndpoints['base'] ?: 'Belum Ada Server ACS')) ?> ▾
        </button>
    </div>
    <div class="mk-nav-pills">
        <button type="button" class="mk-pill" onclick="openAcsServersModal(true)" style="background:#2563eb;color:#fff;border-color:#2563eb;">➕ Server ACS (<?= count($acsServers) ?>)</button>
        <a href="<?= acsEsc(URL_PPPOE) ?>" class="mk-pill">🌐 PPPoE</a>
        <a href="<?= acsEsc(URL_STATIC_AP) ?>" class="mk-pill">📡 Static / AP</a>
        <a href="<?= acsEsc(URL_ACS) ?>" class="mk-pill active">🛰️ ACS</a>
        <button type="button" class="mk-pill" onclick="location.reload()">🔄 Refresh</button>
    </div>
</header>

<div class="mk-wrap">
    <?php if (count($acsServers) > 1): ?>
        <div class="d-flex flex-wrap align-items-center mb-3" style="gap:6px;">
            <span style="font-size:12px;font-weight:800;color:var(--mk-muted);">🛰️ Server ACS:</span>
            <?php foreach ($acsServers as $srv):
                $isAct = ((int) ($srv['is_active'] ?? 0)) === 1;
            ?>
                <form method="post" class="d-inline">
                    <input type="hidden" name="csrf_token" value="<?= acsEsc($csrfToken) ?>">
                    <input type="hidden" name="action" value="activate_acs_server">
                    <input type="hidden" name="server_id" value="<?= (int) $srv['id'] ?>">
                    <button type="submit" class="mk-pill <?= $isAct ? 'active' : '' ?>" title="<?= acsEsc((string) $srv['url']) ?>">
                        <?= $isAct ? '● ' : '' ?><?= acsEsc((string) $srv['name']) ?>
                    </button>
                </form>
            <?php endforeach; ?>
        </div>
    <?php endif; ?>

    <?php if ($successMessage !== null): ?>
        <div class="mk-alert success" role="alert">
            <span>✅ <?= acsEsc($successMessage) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($errorMessage !== null): ?>
        <div class="mk-alert error" role="alert">
            <span>⚠️ <?= acsEsc($errorMessage) ?></span>
            <button type="button" class="mk-pill" onclick="openAcsServersModal(true)">➕ Kelola Server ACS</button>
        </div>
    <?php endif; ?>

    <!-- 4 KARTU RINGKASAN (KLIK UNTUK FILTER) -->
    <section class="kpi-grid">
        <button type="button" class="kpi-card c-all" onclick="setAcsFilter('all')">
            <div class="kpi-lbl">Total CPE</div>
            <div class="kpi-val"><?= $stats['total'] ?></div>
            <div class="kpi-sub">Perangkat terdaftar di ACS</div>
        </button>

        <button type="button" class="kpi-card c-online" onclick="setAcsFilter('online')">
            <div class="kpi-lbl">Online</div>
            <div class="kpi-val"><?= $stats['online'] ?></div>
            <div class="kpi-sub"><?= $onlinePct ?>% inform &lt; 5 mnt</div>
            <div class="health-bar"><div class="health-fill" style="width:<?= $onlinePct ?>%"></div></div>
        </button>

        <button type="button" class="kpi-card c-off" onclick="setAcsFilter('offline')">
            <div class="kpi-lbl">Offline</div>
            <div class="kpi-val"><?= $stats['offline'] ?></div>
            <div class="kpi-sub">Tidak ada inform terbaru</div>
        </button>

        <button type="button" class="kpi-card c-rx" onclick="setAcsFilter('lowrx')">
            <div class="kpi-lbl">Bad RX (&le; -27 dBm)</div>
            <div class="kpi-val"><?= $stats['low_rx'] ?></div>
            <div class="kpi-sub"><?= $stats['low_rx'] > 0 ? 'Redaman tinggi, cek FO' : 'Semua redaman aman' ?></div>
        </button>
    </section>

    <!-- PANEL DAFTAR CPE -->
    <section class="mk-panel">
        <div class="mk-toolbar">
            <input type="search" id="q" class="mk-input" placeholder="🔍 Cari Serial Number, model ONT, SSID Wi-Fi, atau IP..." autocomplete="off">

            <div class="mk-nav-pills">
                <button type="button" class="mk-pill <?= $initialFilter === 'all' ? 'active' : '' ?>" data-st="all">Semua (<?= $stats['total'] ?>)</button>
                <button type="button" class="mk-pill <?= $initialFilter === 'online' ? 'active' : '' ?>" data-st="online">Online (<?= $stats['online'] ?>)</button>
                <button type="button" class="mk-pill <?= $initialFilter === 'offline' ? 'active' : '' ?>" data-st="offline">Offline (<?= $stats['offline'] ?>)</button>
                <button type="button" class="mk-pill <?= $initialFilter === 'lowrx' ? 'active' : '' ?>" data-st="lowrx">Bad RX (<?= $stats['low_rx'] ?>)</button>
            </div>
        </div>

        <div class="mk-table-wrap">
            <table class="mk-table">
                <thead>
                    <tr>
                        <th>Perangkat / SN</th>
                        <th>Status</th>
                        <th><?= $isOltMode ? 'IP & PPPoE' : 'IP Address' ?></th>
                        <th><?= $isOltMode ? 'Deskripsi / TX / SSID' : 'Wi-Fi SSID' ?></th>
                        <th>Optical RX</th>
                        <th><?= $isOltMode ? 'Port ONT' : 'Last Inform' ?></th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($devices as $d):
                        $hasIp     = $d['ip'] !== '-' && filter_var($d['ip'], FILTER_VALIDATE_IP) !== false;
                        $pppoeUser = trim((string) ($d['pppoe_user'] ?? ''));
                        $ontPath   = trim((string) ($d['ont_path'] ?? ''));
                        $rxClass   = $d['rx'] === null ? 'na' : ($d['is_bad_rx'] ? 'bad' : ($d['is_warn_rx'] ? 'warn' : 'good'));
                    ?>
                        <tr class="acs-row <?= $d['is_bad_rx'] ? 'row-badrx' : '' ?>"
                            data-online="<?= $d['is_online'] ? 'yes' : 'no' ?>"
                            data-lowrx="<?= $d['is_bad_rx'] ? 'yes' : 'no' ?>"
                            data-search="<?= acsEsc(strtolower($d['id'] . ' ' . $d['serial'] . ' ' . $d['vendor'] . ' ' . $d['model'] . ' ' . $d['ip'] . ' ' . $pppoeUser . ' ' . $d['ssid'])) ?>">
                            <td>
                                <span class="sn-code"><?= acsEsc($d['serial']) ?></span>
                                <span class="u-meta">
                                    <?= acsEsc(trim($d['vendor'] . ' ' . $d['model'])) ?>
                                    <?= $d['temp'] !== '' ? ' · 🌡 ' . acsEsc($d['temp']) . '°C' : '' ?>
                                </span>
                            </td>
                            <td>
                                <?php if ($d['is_online']): ?>
                                    <span class="st-pill online"><span class="dot-live"></span> Online</span>
                                <?php else: ?>
                                    <span class="st-pill offline"><span class="dot-live"></span> Offline</span>
                                <?php endif; ?>
                            </td>
                            <td class="olt-ip-cell">
                                <?php if ($hasIp): ?>
                                    <a class="ip-chip" href="http://<?= acsEsc($d['ip']) ?>" target="_blank" rel="noopener noreferrer" title="Buka Web ONT">
                                        <?= acsEsc($d['ip']) ?> ↗
                                    </a>
                                <?php else: ?>
                                    <span style="color:var(--mk-muted);"><?= acsEsc($d['ip']) ?></span>
                                <?php endif; ?>
                                <?php if ($pppoeUser !== ''): ?>
                                    <span class="u-meta">👤 <?= acsEsc($pppoeUser) ?></span>
                                <?php endif; ?>
                                <span class="u-meta olt-live-wan"></span>
                            </td>
                            <td class="olt-ssid-cell">
                                <span class="ssid-chip"><?= $isOltMode ? '📌 ' : '📶 ' ?><?= acsEsc($d['ssid']) ?></span>
                                <span class="u-meta olt-live-ssid"></span>
                            </td>
                            <td>
                                <div class="rx-box">
                                    <?php if ($d['rx'] !== null): ?>
                                        <span class="rx-val <?= $rxClass ?>"><?= number_format($d['rx'], 2) ?> dBm</span>
                                        <div class="rx-track"><div class="rx-bar <?= $rxClass ?>" style="width:<?= $d['rx_pct'] ?>%"></div></div>
                                    <?php else: ?>
                                        <span class="rx-val na">-</span>
                                    <?php endif; ?>
                                </div>
                            </td>
                            <td style="white-space:nowrap;">
                                <span style="font-weight:700;font-size:.8rem;display:block;"><?= acsEsc($d['last_ago']) ?></span>
                                <span class="u-meta"><?= acsEsc($d['last_fmt']) ?></span>
                            </td>
                            <td>
                                <div class="act-row">
                                    <form method="post" class="act-form"
                                          data-title="Summon / Refresh CPE?"
                                          data-text="Kirim permintaan refresh data terbaru ke <?= acsEsc($d['serial']) ?>?"
                                          data-confirm="Ya, Refresh"
                                          data-color="#2563eb">
                                        <input type="hidden" name="csrf_token" value="<?= acsEsc($csrfToken) ?>">
                                        <input type="hidden" name="action" value="summon">
                                        <input type="hidden" name="device_id" value="<?= acsEsc($d['id']) ?>">
                                        <button type="submit" class="btn-act btn-sum" title="Refresh parameter CPE">🔄</button>
                                    </form>

                                    <?php if ($isOltMode && $ontPath !== ''): ?>
                                        <button type="button" class="btn-act btn-wifi"
                                                onclick="loadOltOntDetail(this, '<?= acsEsc($ontPath) ?>', '<?= acsEsc($d['serial']) ?>')"
                                                title="Ambil detail IP, PPPoE & SSID dari OLT">
                                            📶 WAN/SSID
                                        </button>
                                    <?php elseif (!$isOltMode): ?>
                                        <button type="button" class="btn-act btn-wifi"
                                                onclick="openWifiModal('<?= acsEsc($d['id']) ?>', '<?= acsEsc($d['serial']) ?>', '<?= acsEsc($d['ssid'] !== '-' ? $d['ssid'] : '') ?>')"
                                                title="Ubah SSID / Password Wi-Fi">
                                            📶 Wi-Fi
                                        </button>

                                        <form method="post" class="act-form"
                                              data-title="Reboot ONT / CPE?"
                                              data-text="Perangkat <?= acsEsc($d['serial']) ?> akan restart dan koneksi pelanggan terputus ~1-2 menit."
                                              data-confirm="Ya, Reboot"
                                              data-color="#e11d48">
                                            <input type="hidden" name="csrf_token" value="<?= acsEsc($csrfToken) ?>">
                                            <input type="hidden" name="action" value="reboot">
                                            <input type="hidden" name="device_id" value="<?= acsEsc($d['id']) ?>">
                                            <button type="submit" class="btn-act btn-reb" title="Reboot CPE">⏻</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <tr id="emptyRow" style="<?= count($devices) > 0 ? 'display:none;' : '' ?>">
                        <td colspan="7" class="empty-cell">
                            <?= $errorMessage !== null ? 'Data CPE belum tersedia. Periksa koneksi server ACS.' : 'Tidak ada perangkat CPE yang sesuai filter.' ?>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="mk-foot">
            <span id="visibleInfo">Menampilkan <?= count($devices) ?> dari <?= $stats['total'] ?> perangkat</span>
            <span>Terakhir dimuat: <?= date('H:i:s') ?> WIB</span>
        </div>
    </section>
</div>

<!-- MODAL UBAH WIFI CPE -->
<div class="modal fade" id="wifiModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <form method="post" class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" style="font-weight:800;font-size:1rem;">📶 Ubah Wi-Fi CPE</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Tutup" style="color:var(--mk-muted);">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= acsEsc($csrfToken) ?>">
                <input type="hidden" name="action" value="set_wifi">
                <input type="hidden" name="device_id" id="wfDeviceId">

                <div class="form-group">
                    <label style="font-size:.78rem;font-weight:700;color:var(--mk-muted);">PERANGKAT</label>
                    <div id="wfDeviceLabel" style="font-family:monospace;font-weight:800;font-size:.9rem;"></div>
                </div>
                <div class="form-group">
                    <label for="wfSsid" style="font-size:.82rem;font-weight:700;">Nama SSID Baru</label>
                    <input type="text" class="form-control" name="ssid" id="wfSsid" required maxlength="32" placeholder="Contoh: DOiTWiFi-Rumah">
                </div>
                <div class="form-group mb-0">
                    <label for="wfPass" style="font-size:.82rem;font-weight:700;">Password Wi-Fi Baru <small style="color:var(--mk-muted);">(opsional, min 8 karakter)</small></label>
                    <input type="text" class="form-control" name="wifi_pass" id="wfPass" minlength="8" maxlength="63" placeholder="Kosongkan jika tidak mengubah password">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-sm btn-secondary" data-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-sm btn-primary" style="font-weight:700;">💾 Kirim ke CPE</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL KELOLA & TAMBAH SERVER ACS -->
<div class="modal fade" id="acsServersModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered" role="document">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" style="font-weight:800;font-size:1rem;">🛰️ Kelola Server ACS (GenieACS / TR-069)</h5>
                <button type="button" class="close" data-dismiss="modal" aria-label="Tutup" style="color:var(--mk-muted);">
                    <span aria-hidden="true">&times;</span>
                </button>
            </div>
            <div class="modal-body">
                <!-- DAFTAR SERVER ACS TERSIMPAN -->
                <div class="mb-3">
                    <div class="d-flex align-items-center justify-content-between mb-2">
                        <strong style="font-size:.82rem;text-transform:uppercase;color:var(--mk-muted);">Daftar Server Tersimpan (<?= count($acsServers) ?>)</strong>
                        <button type="button" class="btn btn-xs btn-outline-primary" style="font-size:12px;font-weight:700;padding:3px 10px;" onclick="resetAcsServerForm()">➕ Form Tambah Baru</button>
                    </div>
                    <?php if (empty($acsServers)): ?>
                        <div class="p-3 text-center rounded" style="border:1px dashed #cbd5e1;font-size:.82rem;color:var(--mk-muted);">
                            Belum ada Server ACS tersimpan. Tambahkan server GenieACS pertama Anda di form bawah.
                        </div>
                    <?php else: ?>
                        <div class="list-group">
                            <?php foreach ($acsServers as $srv):
                                $isAct   = ((int) ($srv['is_active'] ?? 0)) === 1;
                                $srvType = strtolower((string) ($srv['server_type'] ?? 'genieacs'));
                                $hasAuth = trim((string) ($srv['username'] ?? '')) !== '' || trim((string) ($srv['api_token'] ?? '')) !== '';
                            ?>
                                <div class="list-group-item d-flex flex-wrap align-items-center justify-content-between" style="gap:8px;background:transparent;border-color:rgba(148,163,184,.25);">
                                    <div>
                                        <div style="font-weight:800;font-size:.88rem;">
                                            <?= acsEsc((string) $srv['name']) ?>
                                            <span class="badge <?= $srvType === 'olt' ? 'badge-warning' : 'badge-primary' ?> ml-1"><?= $srvType === 'olt' ? 'OLT Optical' : 'GenieACS' ?></span>
                                            <?php if ($isAct): ?>
                                                <span class="badge badge-success ml-1">AKTIF</span>
                                            <?php endif; ?>
                                            <?php if ($hasAuth): ?>
                                                <span class="badge badge-info ml-1">🔒 Auth</span>
                                            <?php endif; ?>
                                        </div>
                                        <div style="font-family:monospace;font-size:.76rem;color:var(--mk-muted);"><?= acsEsc((string) $srv['url']) ?></div>
                                        <?php if (trim((string) ($srv['notes'] ?? '')) !== ''): ?>
                                            <div style="font-size:.74rem;color:var(--mk-muted);"><?= acsEsc((string) $srv['notes']) ?></div>
                                        <?php endif; ?>
                                    </div>
                                    <div class="d-flex flex-wrap" style="gap:5px;">
                                        <?php if (!$isAct): ?>
                                            <form method="post" class="d-inline">
                                                <input type="hidden" name="csrf_token" value="<?= acsEsc($csrfToken) ?>">
                                                <input type="hidden" name="action" value="activate_acs_server">
                                                <input type="hidden" name="server_id" value="<?= (int) $srv['id'] ?>">
                                                <button type="submit" class="btn btn-sm btn-success" style="font-size:11.5px;font-weight:700;">⚡ Pakai</button>
                                            </form>
                                        <?php endif; ?>
                                        <button type="button" class="btn btn-sm btn-outline-info" style="font-size:11.5px;font-weight:700;"
                                                onclick="testAcsServer(<?= (int) $srv['id'] ?>, this)">🔌 Tes</button>
                                        <button type="button" class="btn btn-sm btn-outline-primary" style="font-size:11.5px;font-weight:700;"
                                                onclick="editAcsServer(<?= (int) $srv['id'] ?>, '<?= acsEsc((string) $srv['name']) ?>', '<?= acsEsc((string) $srv['url']) ?>', '<?= acsEsc((string) ($srv['username'] ?? '')) ?>', '<?= acsEsc((string) ($srv['notes'] ?? '')) ?>', <?= $isAct ? 'true' : 'false' ?>, '<?= acsEsc($srvType) ?>')">✏️ Edit</button>
                                        <form method="post" class="d-inline" onsubmit="return confirm('Hapus Server ACS ini?')">
                                            <input type="hidden" name="csrf_token" value="<?= acsEsc($csrfToken) ?>">
                                            <input type="hidden" name="action" value="delete_acs_server">
                                            <input type="hidden" name="server_id" value="<?= (int) $srv['id'] ?>">
                                            <button type="submit" class="btn btn-sm btn-outline-danger" style="font-size:11.5px;font-weight:700;">🗑️</button>
                                        </form>
                                    </div>
                                </div>
                            <?php endforeach; ?>
                        </div>
                    <?php endif; ?>
                </div>

                <!-- FORM TAMBAH / EDIT SERVER ACS -->
                <form method="post" id="acsServerForm" class="p-3 rounded" style="border:1px solid rgba(148,163,184,.3);">
                    <input type="hidden" name="csrf_token" value="<?= acsEsc($csrfToken) ?>">
                    <input type="hidden" name="action" value="save_acs_server">
                    <input type="hidden" name="server_id" id="acsSrvId" value="0">

                    <div class="d-flex align-items-center justify-content-between mb-2">
                        <strong id="acsFormHeading" style="font-size:.88rem;">➕ Tambah Server ACS Baru</strong>
                        <span id="acsTestResult" style="font-size:.76rem;font-weight:700;"></span>
                    </div>

                    <div class="form-row">
                        <div class="form-group col-md-4 mb-2">
                            <label for="acsSrvType" style="font-size:.78rem;font-weight:700;">Jenis Sumber</label>
                            <select class="form-control form-control-sm" name="server_type" id="acsSrvType">
                                <option value="genieacs">🛰️ GenieACS (TR-069)</option>
                                <option value="olt">🔆 OLT Optical Module (GPON Web)</option>
                            </select>
                        </div>
                        <div class="form-group col-md-4 mb-2">
                            <label for="acsSrvName" style="font-size:.78rem;font-weight:700;">Nama Server</label>
                            <input type="text" class="form-control form-control-sm" name="server_name" id="acsSrvName" required placeholder="Contoh: OLT Pusat / GenieACS">
                        </div>
                        <div class="form-group col-md-4 mb-2">
                            <label for="acsSrvUrl" style="font-size:.78rem;font-weight:700;">URL Server / IP OLT</label>
                            <input type="text" class="form-control form-control-sm" name="server_url" id="acsSrvUrl" required placeholder="http://192.168.12.254 atau :7557">
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group col-md-4 mb-2">
                            <label for="acsSrvUser" style="font-size:.76rem;font-weight:700;">Username Basic Auth <small class="text-muted">(opsional)</small></label>
                            <input type="text" class="form-control form-control-sm" name="server_user" id="acsSrvUser" placeholder="Kosongkan jika tanpa auth">
                        </div>
                        <div class="form-group col-md-4 mb-2">
                            <label for="acsSrvPass" style="font-size:.76rem;font-weight:700;">Password Auth <small class="text-muted">(opsional)</small></label>
                            <input type="password" class="form-control form-control-sm" name="server_pass" id="acsSrvPass" placeholder="Kosongkan jika tetap/tanpa">
                        </div>
                        <div class="form-group col-md-4 mb-2">
                            <label for="acsSrvToken" style="font-size:.76rem;font-weight:700;">Bearer Token <small class="text-muted">(opsional)</small></label>
                            <input type="password" class="form-control form-control-sm" name="server_token" id="acsSrvToken" placeholder="Opsional jika pakai proxy token">
                        </div>
                    </div>

                    <div class="form-group mb-2">
                        <label for="acsSrvNotes" style="font-size:.76rem;font-weight:700;">Catatan / Lokasi POP <small class="text-muted">(opsional)</small></label>
                        <input type="text" class="form-control form-control-sm" name="server_notes" id="acsSrvNotes" placeholder="Contoh: Server OLT ZTE C320 · Port NBI 7557">
                    </div>

                    <div class="d-flex flex-wrap align-items-center justify-content-between mt-3" style="gap:8px;">
                        <div class="custom-control custom-checkbox">
                            <input type="checkbox" class="custom-control-input" id="acsSrvActive" name="server_active" value="1" checked>
                            <label class="custom-control-label" for="acsSrvActive" style="font-size:.8rem;font-weight:700;">Jadikan server ACS aktif sekarang</label>
                        </div>
                        <div class="d-flex" style="gap:6px;">
                            <button type="button" class="btn btn-sm btn-outline-info" style="font-weight:700;" onclick="testAcsForm(this)">🔌 Tes Koneksi</button>
                            <button type="submit" class="btn btn-sm btn-primary" style="font-weight:700;">💾 Simpan Server ACS</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    </div>
</div>

</div><!-- /#main-content -->

<script>window.MK_ACS_CFG = { initialFilter: <?= json_encode($initialFilter) ?>, csrfToken: <?= json_encode($csrfToken) ?>, acsUrl: <?= json_encode(URL_ACS) ?> };</script>
<script>
(function () {
    'use strict';

    let activeFilter = (window.MK_ACS_CFG && window.MK_ACS_CFG.initialFilter) || 'all';
    const searchEl   = document.getElementById('q');
    const rows       = Array.from(document.querySelectorAll('.acs-row'));
    const emptyRow   = document.getElementById('emptyRow');
    const infoEl     = document.getElementById('visibleInfo');

    function showModalSafe(id) {
        if (typeof $ !== 'undefined' && $.fn && $.fn.modal) {
            $('#' + id).modal('show');
            return;
        }
        const el = document.getElementById(id);
        if (!el) return;
        el.style.display = 'block';
        el.classList.add('show');
        el.setAttribute('aria-hidden', 'false');
        el.querySelectorAll('[data-dismiss="modal"]').forEach(btn => {
            btn.onclick = function () {
                el.style.display = 'none';
                el.classList.remove('show');
                el.setAttribute('aria-hidden', 'true');
            };
        });
    }

    function applyTheme(mode) {
        const dark = mode === 'dark';
        document.body.classList.toggle('light', !dark);
        const btn = document.getElementById('btn-theme');
        if (btn) btn.textContent = dark ? '☀️ Terang' : '🌙 Gelap';
    }
    window.toggleMkTheme = function () {
        const next = document.body.classList.contains('light') ? 'dark' : 'light';
        localStorage.setItem('theme', next);
        applyTheme(next);
    };

    window.openWifiModal = function (id, serial, ssid) {
        document.getElementById('wfDeviceId').value = id;
        document.getElementById('wfDeviceLabel').textContent = serial || id;
        document.getElementById('wfSsid').value = ssid || '';
        document.getElementById('wfPass').value = '';
        showModalSafe('wifiModal');
    };

    window.resetAcsServerForm = function () {
        const set = (id, v) => { const el = document.getElementById(id); if (el) el.value = v; };
        set('acsSrvId', '0');
        set('acsSrvType', 'genieacs');
        set('acsSrvName', '');
        set('acsSrvUrl', '');
        set('acsSrvUser', '');
        set('acsSrvPass', '');
        set('acsSrvToken', '');
        set('acsSrvNotes', '');
        const act = document.getElementById('acsSrvActive');
        if (act) act.checked = true;
        const hd = document.getElementById('acsFormHeading');
        if (hd) hd.textContent = '➕ Tambah Server ACS Baru';
        const tr = document.getElementById('acsTestResult');
        if (tr) tr.textContent = '';
    };

    window.openAcsServersModal = function (resetForm) {
        if (resetForm) window.resetAcsServerForm();
        showModalSafe('acsServersModal');
    };

    window.editAcsServer = function (id, name, url, user, notes, isActive, serverType) {
        const set = (elId, v) => { const el = document.getElementById(elId); if (el) el.value = v; };
        set('acsSrvId', String(id));
        set('acsSrvType', serverType || 'genieacs');
        set('acsSrvName', name || '');
        set('acsSrvUrl', url || '');
        set('acsSrvUser', user || '');
        set('acsSrvPass', '');
        set('acsSrvToken', '');
        set('acsSrvNotes', notes || '');
        const act = document.getElementById('acsSrvActive');
        if (act) act.checked = !!isActive;
        const hd = document.getElementById('acsFormHeading');
        if (hd) hd.textContent = '✏️ Edit Server ACS #' + id;
        const tr = document.getElementById('acsTestResult');
        if (tr) tr.textContent = '';
        document.getElementById('acsSrvName')?.focus();
    };

    async function runAcsTest(payload, btn) {
        const cfg = window.MK_ACS_CFG || {};
        const tr  = document.getElementById('acsTestResult');
        const oldTxt = btn ? btn.textContent : '';
        if (btn) { btn.disabled = true; btn.textContent = '⏳...'; }
        if (tr)  { tr.style.color = '#64748b'; tr.textContent = 'Menguji koneksi server...'; }
        try {
            const fd = new FormData();
            fd.append('ajax', 'test_acs_server');
            fd.append('csrf_token', cfg.csrfToken || '');
            Object.entries(payload).forEach(([k, v]) => fd.append(k, String(v ?? '')));
            const res = await fetch(cfg.acsUrl || window.location.pathname, {
                method: 'POST',
                body: fd,
                cache: 'no-store',
                credentials: 'same-origin'
            });
            const data = await res.json();
            if (tr) {
                tr.style.color = data.ok ? '#16a34a' : '#dc2626';
                tr.textContent = (data.ok ? '✅ ' : '❌ ') + (data.message || '');
            }
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    toast: true,
                    position: 'top-end',
                    icon: data.ok ? 'success' : 'error',
                    title: data.message || (data.ok ? 'Terhubung' : 'Gagal terhubung'),
                    showConfirmButton: false,
                    timer: 3200
                });
            }
        } catch (err) {
            if (tr) { tr.style.color = '#dc2626'; tr.textContent = '❌ Gagal menghubungi endpoint tes.'; }
        } finally {
            if (btn) { btn.disabled = false; btn.textContent = oldTxt; }
        }
    }

    window.testAcsServer = function (id, btn) {
        runAcsTest({ server_id: id }, btn);
    };

    window.testAcsForm = function (btn) {
        runAcsTest({
            server_id:   document.getElementById('acsSrvId')?.value || '0',
            server_type: document.getElementById('acsSrvType')?.value || 'genieacs',
            url:         document.getElementById('acsSrvUrl')?.value || '',
            username:    document.getElementById('acsSrvUser')?.value || '',
            password:    document.getElementById('acsSrvPass')?.value || '',
            api_token:   document.getElementById('acsSrvToken')?.value || ''
        }, btn);
    };

    window.loadOltOntDetail = async function (btn, ontPath, serial) {
        const cfg = window.MK_ACS_CFG || {};
        const oldTxt = btn ? btn.textContent : '';
        if (btn) { btn.disabled = true; btn.textContent = '⏳...'; }
        try {
            const fd = new FormData();
            fd.append('ajax', 'olt_ont_detail');
            fd.append('csrf_token', cfg.csrfToken || '');
            fd.append('ont_path', ontPath || '');
            const res = await fetch(cfg.acsUrl || window.location.pathname, {
                method: 'POST',
                body: fd,
                cache: 'no-store',
                credentials: 'same-origin'
            });
            const data = await res.json();
            if (!data.ok) {
                if (typeof Swal !== 'undefined') {
                    Swal.fire({ icon: 'error', title: 'Gagal Memuat Detail', text: data.error || data.message || 'Error' });
                } else {
                    alert(data.error || data.message || 'Gagal memuat detail ONT');
                }
                return;
            }
            const wanArr  = Array.isArray(data.wan) ? data.wan : [];
            const ssidArr = Array.isArray(data.ssids) ? data.ssids : [];
            const row = btn ? btn.closest('tr') : null;
            if (row) {
                const wanEl = row.querySelector('.olt-live-wan');
                if (wanEl) {
                    const wanTxt = wanArr.map(w => [w.mode, w.username ? ('👤 ' + w.username) : '', w.ip ? ('IP ' + w.ip) : ''].filter(Boolean).join(' · ')).filter(Boolean).join(' | ');
                    wanEl.textContent = wanTxt || 'WAN: tidak ada data';
                }
                const ssidEl = row.querySelector('.olt-live-ssid');
                if (ssidEl) {
                    const ssidTxt = ssidArr.map(s => '📶 ' + s.band + ': ' + s.name).join(' · ');
                    ssidEl.textContent = ssidTxt || 'SSID: tidak ada data';
                }
            }
            const esc = (s) => String(s ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
            const wanHtml = wanArr.length
                ? wanArr.map(w => `<div>• <b>${esc(w.mode)}</b>${w.vlan ? ' (VLAN ' + esc(w.vlan) + ')' : ''}: ${w.username ? 'PPPoE <code>' + esc(w.username) + '</code> ' : ''}${w.ip ? 'IP <code>' + esc(w.ip) + '</code>' : ''} ${w.status ? '[' + esc(w.status) + ']' : ''}</div>`).join('')
                : '<div>Tidak ada konfigurasi WAN terbaca.</div>';
            const ssidHtml = ssidArr.length
                ? ssidArr.map(s => `<div>• <b>${esc(s.band)}</b>: <code>${esc(s.name)}</code> (${s.enable ? 'Aktif' : 'Nonaktif'})</div>`).join('')
                : '<div>Tidak ada SSID terbaca.</div>';
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    title: 'Detail ONT ' + (serial || ontPath),
                    html: `<div style="text-align:left;font-size:.9rem;"><b>WAN / PPPoE / IP:</b>${wanHtml}<br><b>Wi-Fi SSID:</b>${ssidHtml}</div>`,
                    icon: 'info'
                });
            }
        } catch (err) {
            if (typeof Swal !== 'undefined') {
                Swal.fire({ icon: 'error', title: 'Error', text: 'Gagal menghubungi endpoint detail ONT.' });
            }
        } finally {
            if (btn) { btn.disabled = false; btn.textContent = oldTxt; }
        }
    };

    window.setAcsFilter = function (st) {
        activeFilter = st;
        document.querySelectorAll('[data-st]').forEach(b =>
            b.classList.toggle('active', b.dataset.st === st)
        );
        applyFilters();
    };

    function applyFilters() {
        const q = (searchEl?.value || '').trim().toLowerCase();
        let visible = 0;

        rows.forEach(row => {
            let okS = true;
            if (activeFilter === 'online')  okS = row.dataset.online === 'yes';
            if (activeFilter === 'offline') okS = row.dataset.online === 'no';
            if (activeFilter === 'lowrx')   okS = row.dataset.lowrx === 'yes';
            const okQ = !q || (row.dataset.search || '').includes(q);
            const show = okS && okQ;
            row.hidden = !show;
            if (show) visible++;
        });

        if (emptyRow) emptyRow.style.display = visible === 0 ? '' : 'none';
        if (infoEl) infoEl.textContent = `Menampilkan ${visible} dari ${rows.length} perangkat`;
    }

    document.querySelectorAll('[data-st]').forEach(b =>
        b.addEventListener('click', () => window.setAcsFilter(b.dataset.st))
    );
    searchEl?.addEventListener('input', applyFilters);

    document.querySelectorAll('.act-form').forEach(form => {
        form.addEventListener('submit', e => {
            if (form.dataset.ok === '1') return;
            e.preventDefault();
            const title = form.dataset.title || 'Konfirmasi';
            const text  = form.dataset.text || 'Lanjutkan aksi ini?';
            const btn   = form.dataset.confirm || 'Ya';
            const color = form.dataset.color || '#2563eb';
            if (typeof Swal !== 'undefined') {
                Swal.fire({
                    title,
                    text,
                    icon: 'question',
                    showCancelButton: true,
                    confirmButtonColor: color,
                    confirmButtonText: btn,
                    cancelButtonText: 'Batal'
                }).then(r => {
                    if (r.isConfirmed) {
                        form.dataset.ok = '1';
                        form.submit();
                    }
                });
            } else if (confirm(text)) {
                form.dataset.ok = '1';
                form.submit();
            }
        });
    });

    applyFilters();
})();
</script>
</body>
</html>
