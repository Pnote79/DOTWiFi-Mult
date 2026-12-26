<?php
/**
 * ==========================================================================
 * socks_proxy.php — Remote Web Client (PPPoE & Static/AP) via MikroTik SOCKS5
 * Path            : simple/app/admin/mikrotik/socks_proxy.php
 * Route (bersih)  : /simple/socks/{ip}/{port}/{path...}
 * Route (API)     : /simple/rpc/socks-proxy?action=status|enable
 *
 * Menggunakan path-based URL agar router/ONT (ZTE F670L, Huawei, Tenda,
 * TP-Link, Totolink, dll.) dapat menjalankan link relatif, AJAX, XHR,
 * CSS, gambar, dan query string secara natural tanpa rusak/404.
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

if (($_SESSION['role'] ?? '') !== 'admin') {
    http_response_code(403);
    if (($_GET['action'] ?? $_POST['action'] ?? '') !== '') {
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'msg' => 'Unauthorized'], JSON_UNESCAPED_UNICODE);
    } else {
        echo '403 Forbidden — Hanya admin yang dapat menggunakan Remote SOCKS5.';
    }
    exit;
}

/**
 * Ambil konfigurasi router aktif.
 *
 * @return array{host:string,user:string,pass:string,port:int}
 */
function socksRouterCfg(): array
{
    return [
        'host' => (defined('ROUTER_HOST') && trim((string) ROUTER_HOST) !== '')
            ? trim((string) ROUTER_HOST)
            : trim((string) ($_SESSION['router_ip'] ?? '')),
        'user' => (defined('ROUTER_USER') && (string) ROUTER_USER !== '')
            ? (string) ROUTER_USER
            : (string) ($_SESSION['router_user'] ?? ''),
        'pass' => (defined('ROUTER_PASS') && (string) ROUTER_PASS !== '')
            ? (string) ROUTER_PASS
            : (string) ($_SESSION['router_pass'] ?? ''),
        'port' => (defined('ROUTER_PORT') && (int) ROUTER_PORT > 0)
            ? (int) ROUTER_PORT
            : ((int) ($_SESSION['router_port'] ?? 8728) ?: 8728),
    ];
}

/**
 * Baca setting SOCKS5 opsional dari app_settings / RouterOS API.
 *
 * @return array{host:string,port:int,enabled:bool,version:string,auth_method:string,user:string,pass:string,source:string}
 */
function socksGetConfig(bool $queryRouter = true): array
{
    $rc         = socksRouterCfg();
    $host       = $rc['host'];
    $port       = 1080;
    $user       = '';
    $pass       = '';
    $enabled    = false;
    $version    = '5';
    $authMethod = 'none';
    $source     = 'default';

    try {
        $rows = db()->query(
            "SELECT \"key\", value FROM app_settings WHERE \"key\" IN ('socks_host','socks_port','socks_user','socks_pass')"
        );
        if ($rows) {
            foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $k = (string) ($r['key'] ?? '');
                $v = trim((string) ($r['value'] ?? ''));
                if ($v === '') {
                    continue;
                }
                if ($k === 'socks_host') {
                    $host   = $v;
                    $source = 'app_settings';
                } elseif ($k === 'socks_port' && (int) $v > 0 && (int) $v <= 65535) {
                    $port = (int) $v;
                } elseif ($k === 'socks_user') {
                    $user = $v;
                } elseif ($k === 'socks_pass') {
                    $pass = $v;
                }
            }
        }
    } catch (Throwable) {
    }

    if ($queryRouter && $rc['host'] !== '' && $rc['user'] !== '' && $rc['pass'] !== '') {
        $api           = new RouterosAPI();
        $api->debug    = false;
        $api->port     = $rc['port'];
        $api->timeout  = 3;
        $api->attempts = 1;
        if ($api->connect($rc['host'], $rc['user'], $rc['pass'])) {
            try {
                $res = $api->comm('/ip/socks/print');
                if (is_array($res) && !empty($res[0])) {
                    $s          = $res[0];
                    $enabled    = strtolower((string) ($s['enabled'] ?? 'false')) === 'true';
                    $version    = (string) ($s['version'] ?? '4');
                    $authMethod = (string) ($s['auth-method'] ?? 'none');
                    $rPort      = (int) ($s['port'] ?? 0);
                    if ($rPort > 0 && $rPort <= 65535) {
                        $port = $rPort;
                    }
                    $source = 'mikrotik';
                }
            } catch (Throwable) {
            } finally {
                $api->disconnect();
            }
        }
    }

    return [
        'host'        => $host,
        'port'        => $port,
        'enabled'     => $enabled,
        'version'     => $version,
        'auth_method' => $authMethod,
        'user'        => $user,
        'pass'        => $pass,
        'source'      => $source,
    ];
}

function socksRenderError(int $code, string $title, string $detail, string $targetIp = ''): never
{
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    $escTitle  = htmlspecialchars($title, ENT_QUOTES, 'UTF-8');
    $escDetail = htmlspecialchars($detail, ENT_QUOTES, 'UTF-8');
    $escIp     = htmlspecialchars($targetIp, ENT_QUOTES, 'UTF-8');
    $directBtn = ($targetIp !== '' && filter_var($targetIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4))
        ? '<a href="http://' . $escIp . '" target="_blank" rel="noopener noreferrer" style="display:inline-block;padding:8px 14px;border-radius:8px;background:#334155;color:#f8fafc;text-decoration:none;font-weight:600;margin-left:8px;">Buka Langsung http://' . $escIp . '</a>'
        : '';
    echo '<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
       . '<title>' . $escTitle . '</title></head>'
       . '<body style="margin:0;min-height:100vh;display:grid;place-items:center;background:#0f172a;color:#e2e8f0;font-family:system-ui,sans-serif;padding:20px;">'
       . '<div style="max-width:520px;background:#1e293b;border:1px solid #334155;border-radius:14px;padding:24px;box-shadow:0 20px 50px rgba(0,0,0,.4);">'
       . '<h2 style="margin:0 0 8px;color:#f8fafc;">🔌 ' . $escTitle . '</h2>'
       . '<p style="margin:0 0 18px;color:#cbd5e1;line-height:1.5;font-size:14px;">' . $escDetail . '</p>'
       . '<div>'
       . '<a href="javascript:location.reload()" style="display:inline-block;padding:8px 14px;border-radius:8px;background:#2563eb;color:#fff;text-decoration:none;font-weight:600;">Coba Lagi</a>'
       . $directBtn
       . '</div></div></body></html>';
    exit;
}

/* ---------- ENDPOINT JSON: STATUS & ENABLE ---------- */
$action = strtolower(trim((string) ($_GET['action'] ?? $_POST['action'] ?? '')));

if ($action === 'status' && !defined('SOCKS_PROXY_IP')) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate');
    $cfg = socksGetConfig(true);
    echo json_encode([
        'ok'          => true,
        'host'        => $cfg['host'],
        'port'        => $cfg['port'],
        'enabled'     => $cfg['enabled'],
        'version'     => $cfg['version'],
        'auth_method' => $cfg['auth_method'],
        'source'      => $cfg['source'],
    ], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($action === 'enable' && $_SERVER['REQUEST_METHOD'] === 'POST' && !defined('SOCKS_PROXY_IP')) {
    header('Content-Type: application/json; charset=utf-8');
    $rc = socksRouterCfg();
    if ($rc['host'] === '' || $rc['user'] === '' || $rc['pass'] === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'msg' => 'Konfigurasi router MikroTik belum lengkap.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    $port = (int) ($_POST['port'] ?? 1080);
    if ($port <= 0 || $port > 65535) {
        $port = 1080;
    }

    $api           = new RouterosAPI();
    $api->debug    = false;
    $api->port     = $rc['port'];
    $api->timeout  = 5;
    $api->attempts = 1;
    if (!$api->connect($rc['host'], $rc['user'], $rc['pass'])) {
        http_response_code(502);
        echo json_encode(['ok' => false, 'msg' => 'Gagal konek ke API MikroTik ' . $rc['host']], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        $api->comm('/ip/socks/set', [
            'enabled' => 'yes',
            'port'    => (string) $port,
            'version' => '5',
        ]);

        $existingAccess = $api->comm('/ip/socks/access/print');
        $hasAllow       = false;
        if (is_array($existingAccess)) {
            foreach ($existingAccess as $a) {
                if (($a['comment'] ?? '') === 'DOITWIFI-SOCKS5') {
                    $hasAllow = true;
                    break;
                }
            }
        }
        if (!$hasAllow) {
            foreach (['127.0.0.1/32', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'] as $cidr) {
                $api->comm('/ip/socks/access/add', [
                    'src-address' => $cidr,
                    'action'      => 'allow',
                    'comment'     => 'DOITWIFI-SOCKS5',
                ]);
            }
            $api->comm('/ip/socks/access/add', [
                'action'  => 'deny',
                'comment' => 'DOITWIFI-SOCKS5',
            ]);
        }

        echo json_encode([
            'ok'      => true,
            'msg'     => 'SOCKS5 proxy diaktifkan di ' . $rc['host'] . ':' . $port,
            'host'    => $rc['host'],
            'port'    => $port,
            'version' => '5',
            'enabled' => true,
        ], JSON_UNESCAPED_UNICODE);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'msg' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
    } finally {
        $api->disconnect();
    }
    exit;
}

/* ---------- PARSE TARGET (PATH-BASED UTAMA, QUERY ?ip= REDIRECT KE PATH-BASED) ---------- */
$baseUrl = defined('BASE_URL') ? rtrim((string) BASE_URL, '/') : '/simple';

if (!defined('SOCKS_PROXY_IP')) {
    $qIp = trim((string) ($_GET['ip'] ?? ''));
    if ($qIp === '' || filter_var($qIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
        socksRenderError(400, 'IP Client Tidak Valid', 'Parameter IP client PPPoE/Static tidak valid atau kosong.');
    }
    $qPort = (int) ($_GET['port'] ?? 80);
    if ($qPort <= 0 || $qPort > 65535) {
        $qPort = 80;
    }
    $qPath = ltrim((string) ($_GET['path'] ?? ''), '/');
    header('Location: ' . $baseUrl . '/socks/' . $qIp . '/' . $qPort . '/' . $qPath);
    exit;
}

$targetIp   = SOCKS_PROXY_IP;
$targetPort = (SOCKS_PROXY_PORT > 0 && SOCKS_PROXY_PORT <= 65535) ? SOCKS_PROXY_PORT : 80;
$scheme     = ($targetPort === 443) ? 'https' : 'http';
$path       = SOCKS_PROXY_PATH !== '' ? SOCKS_PROXY_PATH : '/';

if (filter_var($targetIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
    socksRenderError(400, 'IP Client Tidak Valid', 'IP client PPPoE/Static tidak valid.');
}

// Ambil query string asli langsung dari REQUEST_URI (pertahankan urutan & karakter khusus ZTE/Tenda)
$rawQuery = (string) (parse_url((string) ($_SERVER['REQUEST_URI'] ?? ''), PHP_URL_QUERY) ?? '');
if ($rawQuery !== '') {
    $path .= '?' . $rawQuery;
}

$mountPrefix = $baseUrl . '/socks/' . $targetIp . '/' . $targetPort;

// Konfigurasi SOCKS5 MikroTik aktif
$socksCfg  = socksGetConfig(false);
$socksHost = $socksCfg['host'];
$socksPort = $socksCfg['port'];

if ($socksHost === '') {
    socksRenderError(500, 'Host Router Tidak Ditemukan', 'Konfigurasi router MikroTik aktif belum diatur.', $targetIp);
}
if (!function_exists('curl_init')) {
    socksRenderError(500, 'Ekstensi cURL Tidak Aktif', 'PHP memerlukan ekstensi cURL untuk menjalankan Remote SOCKS5 Proxy.', $targetIp);
}

$portPart  = (($scheme === 'http' && $targetPort === 80) || ($scheme === 'https' && $targetPort === 443))
    ? ''
    : (':' . $targetPort);
$targetOrigin = $scheme . '://' . $targetIp . $portPart;
$targetUrl    = $targetOrigin . $path;

$ch     = curl_init($targetUrl);
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

$reqHeaders = [
    'Host: ' . $targetIp . $portPart,
    'Connection: close',
    'Referer: ' . $targetOrigin . '/',
    'Origin: ' . $targetOrigin,
];
if (!empty($_SERVER['CONTENT_TYPE'])) {
    $reqHeaders[] = 'Content-Type: ' . $_SERVER['CONTENT_TYPE'];
} elseif (!empty($_SERVER['HTTP_CONTENT_TYPE'])) {
    $reqHeaders[] = 'Content-Type: ' . $_SERVER['HTTP_CONTENT_TYPE'];
}
if (!empty($_SERVER['HTTP_ACCEPT'])) {
    $reqHeaders[] = 'Accept: ' . $_SERVER['HTTP_ACCEPT'];
}
if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
    $reqHeaders[] = 'X-Requested-With: ' . $_SERVER['HTTP_X_REQUESTED_WITH'];
}
if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
    $reqHeaders[] = 'Authorization: ' . $_SERVER['HTTP_AUTHORIZATION'];
}

$curlOpts = [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HEADER         => true,
    CURLOPT_FOLLOWLOCATION => false,
    CURLOPT_CONNECTTIMEOUT => 6,
    CURLOPT_TIMEOUT        => 20,
    CURLOPT_SSL_VERIFYPEER => false,
    CURLOPT_SSL_VERIFYHOST => 0,
    CURLOPT_PROXY          => $socksHost . ':' . $socksPort,
    CURLOPT_PROXYTYPE      => defined('CURLPROXY_SOCKS5_HOSTNAME') ? CURLPROXY_SOCKS5_HOSTNAME : CURLPROXY_SOCKS5,
    CURLOPT_HTTPHEADER     => $reqHeaders,
    CURLOPT_CUSTOMREQUEST  => $method,
];

if ($socksCfg['user'] !== '' || $socksCfg['pass'] !== '') {
    $curlOpts[CURLOPT_PROXYUSERPWD] = $socksCfg['user'] . ':' . $socksCfg['pass'];
}

// Teruskan cookie login router (abaikan PHPSESSID milik panel)
if (!empty($_SERVER['HTTP_COOKIE'])) {
    $fwdCookies = [];
    foreach (explode(';', (string) $_SERVER['HTTP_COOKIE']) as $pair) {
        $pair = trim($pair);
        if ($pair === '' || stripos($pair, 'PHPSESSID=') === 0) {
            continue;
        }
        $fwdCookies[] = $pair;
    }
    if ($fwdCookies !== []) {
        $curlOpts[CURLOPT_COOKIE] = implode('; ', $fwdCookies);
    }
}

if (in_array($method, ['POST', 'PUT', 'PATCH'], true)) {
    $body = file_get_contents('php://input');
    if ($body !== false && $body !== '') {
        $curlOpts[CURLOPT_POSTFIELDS] = $body;
    } elseif (!empty($_POST)) {
        $curlOpts[CURLOPT_POSTFIELDS] = http_build_query($_POST);
    }
}

curl_setopt_array($ch, $curlOpts);
$rawResp = curl_exec($ch);

if ($rawResp === false) {
    $err = curl_error($ch);
    curl_close($ch);
    socksRenderError(
        502,
        'Gagal Terhubung via SOCKS5 Proxy',
        "Tidak dapat mengakses {$targetUrl} melalui SOCKS5 MikroTik ({$socksHost}:{$socksPort}). Detail: {$err}.",
        $targetIp
    );
}

$httpCode    = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$headerSize  = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
$contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
curl_close($ch);

$rawHeaders = substr((string) $rawResp, 0, $headerSize);
$respBody   = substr((string) $rawResp, $headerSize);

/**
 * Rewrite HANYA URL absolut ke root (`/foo`) atau ke origin target (`http://TARGET_IP/...`).
 * URL relatif (`css/app.css`, `goform/getStatus`, `getpage.gch?pid=...`) DIBIARKAN utuh
 * karena browser otomatis me-resolve relatif terhadap `/simple/socks/{ip}/{port}/`.
 */
$rewriteUrl = static function (string $u) use ($mountPrefix, $targetIp, $baseUrl): string {
    $t = trim($u);
    if ($t === '' || str_starts_with($t, $mountPrefix) || str_starts_with($t, $baseUrl . '/socks/')) {
        return $u;
    }
    if (preg_match('#^https?://' . preg_quote($targetIp, '#') . '(?::\d+)?(/.*)?$#i', $t, $m)) {
        return $mountPrefix . ($m[1] ?? '/');
    }
    if (str_starts_with($t, '/') && !str_starts_with($t, '//')) {
        return $mountPrefix . $t;
    }
    return $u;
};

http_response_code($httpCode > 0 ? $httpCode : 200);

foreach (preg_split('/\r?\n/', $rawHeaders) ?: [] as $line) {
    $line = trim($line);
    if ($line === '' || !str_contains($line, ':')) {
        continue;
    }
    [$hk, $hv] = array_map('trim', explode(':', $line, 2));
    $hkl = strtolower($hk);
    if (in_array($hkl, ['transfer-encoding', 'content-length', 'content-encoding', 'x-frame-options', 'content-security-policy'], true)) {
        continue;
    }
    if ($hkl === 'location') {
        header('Location: ' . $rewriteUrl($hv));
        continue;
    }
    if ($hkl === 'set-cookie') {
        $cookieVal = preg_replace('/;\s*domain=[^;]*/i', '', $hv) ?? $hv;
        $cookieVal = preg_replace('/;\s*path=[^;]*/i', '; path=' . $mountPrefix . '/', $cookieVal) ?? $cookieVal;
        if (stripos($cookieVal, '; path=') === false) {
            $cookieVal .= '; path=' . $mountPrefix . '/';
        }
        $cookieVal = preg_replace('/;\s*secure\b/i', '', $cookieVal) ?? $cookieVal;
        header($hk . ': ' . $cookieVal, false);
        continue;
    }
    if (in_array($hkl, ['content-type', 'cache-control', 'pragma', 'www-authenticate'], true)) {
        header($hk . ': ' . $hv);
    }
}

// Rewrite CSS url('/...') -> url('/simple/socks/{ip}/{port}/...')
if (stripos($contentType, 'text/css') !== false) {
    $respBody = (string) preg_replace(
        '/url\(\s*([\'"]?)\/(?!\/)/i',
        'url($1' . $mountPrefix . '/',
        $respBody
    );
}

// Rewrite HTML (hanya root-absolute path `/...` dan injeksi interceptor ringan untuk fetch/XHR)
if (stripos($contentType, 'text/html') !== false) {
    // 1. Quoted root-absolute HTML attributes (hindari merusak relative path & JS concat)
    $respBody = (string) preg_replace_callback(
        '/\b(href|src|action)=([\'"])(\/(?!\/)[^\'"]*)\2/i',
        static fn(array $m): string => $m[1] . '=' . $m[2] . $rewriteUrl($m[3]) . $m[2],
        $respBody
    );
    // 2. Origin-absolute URLs http://TARGET_IP/...
    $respBody = (string) preg_replace(
        '#https?://' . preg_quote($targetIp, '#') . '(?::' . $targetPort . ')?/#i',
        $mountPrefix . '/',
        $respBody
    );
    // 3. <meta http-equiv="refresh" content="0;url=/...">
    $respBody = (string) preg_replace_callback(
        '/(content=[\'"]\s*\d+\s*;\s*url=)(\/(?!\/)[^\'"]+)([\'"])/i',
        static fn(array $m): string => $m[1] . $rewriteUrl($m[2]) . $m[3],
        $respBody
    );

    // 4. Interceptor JS ringan HANYA untuk root-absolute path (`/...`) pada fetch() dan XHR
    $prefixJs = json_encode($mountPrefix, JSON_UNESCAPED_SLASHES);
    $ipJs     = json_encode($targetIp, JSON_UNESCAPED_SLASHES);
    $inject   = '<script>(function(){'
        . 'var P=' . $prefixJs . ',IP=' . $ipJs . ';'
        . 'function rw(u){'
        .   'if(!u||typeof u!=="string")return u;'
        .   'var s=u.trim();'
        .   'if(s.indexOf(P)===0)return u;'
        .   'if(s.charAt(0)==="/"&&s.charAt(1)!=="/")return P+s;'
        .   'try{if(/^https?:\/\//i.test(s)){var p=new URL(s);if(p.hostname===IP)return P+p.pathname+p.search+p.hash;}}catch(e){}'
        .   'return u;'
        . '}'
        . 'if(window.fetch){var _f=window.fetch;window.fetch=function(i,o){if(typeof i==="string")i=rw(i);else if(i&&i.url)i=new Request(rw(i.url),i);return _f.call(this,i,o);};}'
        . 'var _o=XMLHttpRequest.prototype.open;XMLHttpRequest.prototype.open=function(m,u){var a=Array.prototype.slice.call(arguments);a[1]=rw(u);return _o.apply(this,a);};'
        . '})();</script>';

    if (stripos($respBody, '<head') !== false) {
        $respBody = (string) preg_replace('/(<head\b[^>]*>)/i', '$1' . $inject, $respBody, 1);
    } else {
        $respBody = $inject . $respBody;
    }
}

echo $respBody;
