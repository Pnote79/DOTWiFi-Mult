<?php
/**
 * ==========================================================================
 * socks_proxy.php — Remote Web Client (PPPoE & Static/AP) via MikroTik SOCKS5
 * Path            : simple/app/admin/mikrotik/socks_proxy.php
 * Route           : /simple/rpc/socks-proxy
 *
 * Fitur:
 *  - ?action=status          -> JSON status SOCKS5 di MikroTik aktif
 *  - POST action=enable      -> Aktifkan SOCKS5 v5 di MikroTik + batasi access list
 *  - ?ip=X.X.X.X&port=80&path=/ -> Reverse-proxy HTTP/HTTPS ke ONT/AP client
 *                                  melalui SOCKS5 proxy MikroTik.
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
    $rc   = socksRouterCfg();
    $host = $rc['host'];
    $port = 1080;
    $user = '';
    $pass = '';
    $enabled = false;
    $version = '5';
    $authMethod = 'none';
    $source = 'default';

    // Override opsional dari tabel app_settings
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
                    $host = $v;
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
        // abaikan jika tabel belum ada
    }

    if ($queryRouter && $rc['host'] !== '' && $rc['user'] !== '' && $rc['pass'] !== '') {
        $api = new RouterosAPI();
        $api->debug = false;
        $api->port = $rc['port'];
        $api->timeout = 3;
        $api->attempts = 1;
        if ($api->connect($rc['host'], $rc['user'], $rc['pass'])) {
            try {
                $res = $api->comm('/ip/socks/print');
                if (is_array($res) && !empty($res[0])) {
                    $s = $res[0];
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
                // abaikan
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

/**
 * Tampilkan halaman error HTML yang rapi.
 */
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

if ($action === 'status') {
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

if ($action === 'enable' && $_SERVER['REQUEST_METHOD'] === 'POST') {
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

    $api = new RouterosAPI();
    $api->debug = false;
    $api->port = $rc['port'];
    $api->timeout = 5;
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

        // Pastikan access list dibatasi ke subnet internal saja (aman dari penyalahgunaan luar)
        $existingAccess = $api->comm('/ip/socks/access/print');
        $hasAllow = false;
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

/* ---------- REVERSE PROXY HTTP/HTTPS VIA MIKROTIK SOCKS5 ---------- */
$targetIp = trim((string) ($_GET['ip'] ?? ''));
if ($targetIp === '' && !empty($_SESSION['socks_target']['ip'])) {
    $targetIp = (string) $_SESSION['socks_target']['ip'];
}
if ($targetIp === '' || filter_var($targetIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
    socksRenderError(400, 'IP Client Tidak Valid', 'Parameter IP client PPPoE/Static tidak valid atau kosong.');
}

$targetPort = (int) ($_GET['port'] ?? ($_SESSION['socks_target']['port'] ?? 80));
if ($targetPort <= 0 || $targetPort > 65535) {
    $targetPort = 80;
}

$scheme = strtolower(trim((string) ($_GET['scheme'] ?? ($_SESSION['socks_target']['scheme'] ?? ($targetPort === 443 ? 'https' : 'http')))));
if (!in_array($scheme, ['http', 'https'], true)) {
    $scheme = 'http';
}

// Simpan target aktif di session agar navigasi/API lanjutan tetap mengenal target IP
$_SESSION['socks_target'] = [
    'ip'     => $targetIp,
    'port'   => $targetPort,
    'scheme' => $scheme,
];

$path = (string) ($_GET['path'] ?? '/');
if ($path === '' || $path[0] !== '/') {
    $path = '/' . ltrim($path, '/');
}

// Teruskan query string tambahan (selain parameter kontrol proxy) ke perangkat client
$extraQuery = $_GET;
unset($extraQuery['ip'], $extraQuery['port'], $extraQuery['scheme'], $extraQuery['path'], $extraQuery['r'], $extraQuery['action']);
if ($extraQuery !== [] && !str_contains($path, '?')) {
    $path .= '?' . http_build_query($extraQuery);
}

// Ambil konfigurasi SOCKS5 dari MikroTik aktif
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
$targetUrl = $scheme . '://' . $targetIp . $portPart . $path;

$ch = curl_init($targetUrl);
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

$reqHeaders = [
    'Host: ' . $targetIp . $portPart,
    'Connection: close',
];
if (!empty($_SERVER['HTTP_CONTENT_TYPE'])) {
    $reqHeaders[] = 'Content-Type: ' . $_SERVER['HTTP_CONTENT_TYPE'];
}
if (!empty($_SERVER['HTTP_ACCEPT'])) {
    $reqHeaders[] = 'Accept: ' . $_SERVER['HTTP_ACCEPT'];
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

if ($method === 'POST' || $method === 'PUT' || $method === 'PATCH') {
    $body = file_get_contents('php://input');
    if ($body !== false && $body !== '') {
        $curlOpts[CURLOPT_POSTFIELDS] = $body;
    } elseif (!empty($_POST)) {
        $curlOpts[CURLOPT_POSTFIELDS] = http_build_query($_POST);
    }
}

// Teruskan Cookie login browser ke perangkat client (skip PHPSESSID milik panel)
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

// Teruskan Referer & Authorization (Basic Auth ONT/Router) bila ada
if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
    $reqHeaders[] = 'Authorization: ' . $_SERVER['HTTP_AUTHORIZATION'];
}
$reqHeaders[] = 'Referer: ' . $scheme . '://' . $targetIp . $portPart . '/';
$curlOpts[CURLOPT_HTTPHEADER] = $reqHeaders;

curl_setopt_array($ch, $curlOpts);
$rawResp = curl_exec($ch);

if ($rawResp === false) {
    $err = curl_error($ch);
    curl_close($ch);
    socksRenderError(
        502,
        'Gagal Terhubung via SOCKS5 Proxy',
        "Tidak dapat mengakses {$targetUrl} melalui SOCKS5 MikroTik ({$socksHost}:{$socksPort}). Detail: {$err}. Pastikan SOCKS5 v5 sudah aktif di menu IP -> Socks MikroTik.",
        $targetIp
    );
}

$httpCode   = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
$headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
$contentType = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
curl_close($ch);

$rawHeaders = substr((string) $rawResp, 0, $headerSize);
$respBody   = substr((string) $rawResp, $headerSize);

$proxyBase = (defined('URL_API_SOCKS_PROXY') ? URL_API_SOCKS_PROXY : (BASE_URL . '/rpc/socks-proxy'));

$buildProxyUrl = static function (string $relOrAbs) use ($proxyBase, $targetIp, $targetPort, $scheme, $path): string {
    $u = trim($relOrAbs);
    if ($u === '' || str_starts_with($u, '#') || str_starts_with($u, 'javascript:') || str_starts_with($u, 'data:') || str_starts_with($u, 'mailto:')) {
        return $relOrAbs;
    }
    if (str_starts_with($u, 'http://') || str_starts_with($u, 'https://')) {
        $p = parse_url($u);
        if (!$p || ($p['host'] ?? '') !== $targetIp) {
            return $relOrAbs;
        }
        $newScheme = $p['scheme'] ?? $scheme;
        $newPort   = (int) ($p['port'] ?? ($newScheme === 'https' ? 443 : 80));
        $newPath   = ($p['path'] ?? '/') . (isset($p['query']) ? ('?' . $p['query']) : '');
        return $proxyBase . '?' . http_build_query([
            'ip'     => $targetIp,
            'port'   => $newPort,
            'scheme' => $newScheme,
            'path'   => $newPath,
        ]);
    }
    if (str_starts_with($u, '//')) {
        return $relOrAbs;
    }
    if (str_starts_with($u, '/')) {
        $newPath = $u;
    } else {
        $dir = rtrim(str_replace('\\', '/', dirname(explode('?', $path, 2)[0])), '/');
        $newPath = ($dir !== '' ? $dir : '') . '/' . $u;
    }
    return $proxyBase . '?' . http_build_query([
        'ip'     => $targetIp,
        'port'   => $targetPort,
        'scheme' => $scheme,
        'path'   => $newPath,
    ]);
};

http_response_code($httpCode > 0 ? $httpCode : 200);

// Teruskan header aman + rewrite Location redirect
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
        header('Location: ' . $buildProxyUrl($hv));
        continue;
    }
    if ($hkl === 'set-cookie') {
        $cookieVal = preg_replace('/;\s*domain=[^;]*/i', '', $hv) ?? $hv;
        $cookieVal = preg_replace('/;\s*path=[^;]*/i', '; path=/', $cookieVal) ?? $cookieVal;
        $cookieVal = preg_replace('/;\s*secure\b/i', '', $cookieVal) ?? $cookieVal;
        header($hk . ': ' . $cookieVal, false);
        continue;
    }
    if (in_array($hkl, ['content-type', 'cache-control', 'pragma', 'www-authenticate'], true)) {
        header($hk . ': ' . $hv);
    }
}

// Rewrite URL pada CSS agar gambar/font background tetap lewat SOCKS5 proxy
if (stripos($contentType, 'text/css') !== false) {
    $respBody = (string) preg_replace_callback(
        '/url\(\s*([\'"]?)([^\'")]+)\1\s*\)/i',
        static fn(array $m): string => 'url(' . $m[1] . $buildProxyUrl($m[2]) . $m[1] . ')',
        $respBody
    );
}

// Rewrite URL pada HTML + injeksi interceptor fetch/XHR/form/link agar navigasi setelah login tidak 404
if (stripos($contentType, 'text/html') !== false) {
    // 1. Rewrite quoted attributes: href, src, action, data-url
    $respBody = (string) preg_replace_callback(
        '/\b(href|src|action|data-url)=([\'"])([^\'"]+)\2/i',
        static fn(array $m): string => $m[1] . '=' . $m[2] . $buildProxyUrl($m[3]) . $m[2],
        $respBody
    );
    // 2. Rewrite unquoted attributes: href=/foo, src=/bar, action=/login.cgi
    $respBody = (string) preg_replace_callback(
        '/\b(href|src|action)=([^\s"\'=<>`]+)/i',
        static function (array $m) use ($buildProxyUrl): string {
            if (str_contains($m[2], '/socks-proxy?')) {
                return $m[0];
            }
            return $m[1] . '="' . $buildProxyUrl($m[2]) . '"';
        },
        $respBody
    );
    // 3. Rewrite <meta http-equiv="refresh" content="0;url=/...">
    $respBody = (string) preg_replace_callback(
        '/(content=[\'"]\s*\d+\s*;\s*url=)([^\'"]+)([\'"])/i',
        static fn(array $m): string => $m[1] . $buildProxyUrl($m[2]) . $m[3],
        $respBody
    );
    // 4. Rewrite CSS inline url(...)
    $respBody = (string) preg_replace_callback(
        '/url\(\s*([\'"]?)([^\'")]+)\1\s*\)/i',
        static fn(array $m): string => 'url(' . $m[1] . $buildProxyUrl($m[2]) . $m[1] . ')',
        $respBody
    );

    // 5. Injeksikan interceptor JS ringan untuk fetch(), XHR, dan submit form dinamis
    $proxyCfgJson = json_encode([
        'base'   => $proxyBase,
        'ip'     => $targetIp,
        'port'   => $targetPort,
        'scheme' => $scheme,
        'curPath'=> explode('?', $path, 2)[0],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

    $injectScript = '<script>(function(){'
        . 'var C=' . $proxyCfgJson . ';'
        . 'function wrap(u){'
        .   'if(!u||typeof u!=="string")return u;'
        .   'u=u.trim();'
        .   'if(/^(#|javascript:|data:|mailto:|blob:)/i.test(u)||u.indexOf(C.base+"?")===0)return u;'
        .   'if(/^https?:\/\//i.test(u)){'
        .     'try{var p=new URL(u);if(p.hostname!==C.ip&&p.origin!==location.origin)return u;'
        .     'var sc=p.protocol.replace(":","")||C.scheme;'
        .     'var pt=p.port||(sc==="https"?443:80);'
        .     'return C.base+"?ip="+encodeURIComponent(C.ip)+"&port="+encodeURIComponent(pt)+"&scheme="+encodeURIComponent(sc)+"&path="+encodeURIComponent(p.pathname+p.search);'
        .     '}catch(e){return u;}'
        .   '}'
        .   'var np=u.charAt(0)==="/"?u:(C.curPath.replace(/\/[^\/]*$/,"/")+u);'
        .   'return C.base+"?ip="+encodeURIComponent(C.ip)+"&port="+encodeURIComponent(C.port)+"&scheme="+encodeURIComponent(C.scheme)+"&path="+encodeURIComponent(np);'
        . '}'
        . 'if(window.fetch){var _f=window.fetch;window.fetch=function(i,o){if(typeof i==="string")i=wrap(i);else if(i&&i.url)i=new Request(wrap(i.url),i);return _f.call(this,i,o);};}'
        . 'var _o=XMLHttpRequest.prototype.open;XMLHttpRequest.prototype.open=function(m,u){var a=Array.prototype.slice.call(arguments);a[1]=wrap(u);return _o.apply(this,a);};'
        . 'document.addEventListener("submit",function(e){var f=e.target;if(f&&f.tagName==="FORM"){var act=f.getAttribute("action")||C.curPath;if(act.indexOf(C.base+"?")!==0){f.setAttribute("action",wrap(act));}}},true);'
        . 'document.addEventListener("click",function(e){var el=e.target;while(el&&el.tagName!=="A")el=el.parentElement;if(el&&el.getAttribute("href")){var h=el.getAttribute("href");var w=wrap(h);if(w!==h)el.setAttribute("href",w);}},true);'
        . '})();</script>';

    if (stripos($respBody, '<head') !== false) {
        $respBody = (string) preg_replace('/(<head\b[^>]*>)/i', '$1' . $injectScript, $respBody, 1);
    } else {
        $respBody = $injectScript . $respBody;
    }
}

echo $respBody;
