<?php
/**
 * ==========================================================================
 * remote.php — Authenticated In-App Reverse Proxy untuk Remote Web Client/ONT
 * Path       : simple/api/remote.php
 * Route      : GET/POST /simple/rpc/remote
 *
 * Mendukung:
 *   - Login cookie berbasis Set-Cookie maupun JavaScript document.cookie
 *   - HTTP Basic / Digest Auth (401) lewat form login in-app
 *   - Form POST & GET (termasuk form tanpa action)
 *   - Redirect 301/302/303/307/308 & <meta http-equiv="refresh">
 *   - Interceptor fetch(), XMLHttpRequest, dan <form> submit
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/connect.php';

session_ensure();

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'admin') {
    http_response_code(403);
    header('Content-Type: text/html; charset=utf-8');
    exit('<h3>403 Forbidden — Silakan login sebagai Admin.</h3>');
}

$target = trim((string) ($_GET['target'] ?? $_POST['__proxy_target'] ?? ''));
$target = preg_replace('#^https?://#i', '', $target) ?? $target;
$target = trim(explode('/', $target, 2)[0]);

$scheme = strtolower(trim((string) ($_GET['scheme'] ?? $_POST['__proxy_scheme'] ?? 'http')));
if (!in_array($scheme, ['http', 'https'], true)) {
    $scheme = 'http';
}

$port = (int) ($_GET['port'] ?? $_POST['__proxy_port'] ?? 0);
if (preg_match('/^\[?([^\]]+)\]?:(\d{1,5})$/', $target, $hm)) {
    $target = trim($hm[1]);
    if ($port <= 0) {
        $port = (int) $hm[2];
    }
}
if ($port <= 0 || $port > 65535) {
    $port = ($scheme === 'https') ? 443 : 80;
}
if ($port === 443) {
    $scheme = 'https';
}

$path = (string) ($_GET['path'] ?? $_POST['__proxy_path'] ?? '/');
if ($path === '' || $path[0] !== '/') {
    $path = '/' . ltrim($path, '/');
}

// Tangani submit form Basic/Digest Auth in-app jika ada
$authKey = 'remote_auth_' . hash('sha256', $target . ':' . $port);
if (isset($_POST['__proxy_basic_user'], $_POST['__proxy_basic_pass'])) {
    $_SESSION[$authKey] = [
        'user' => (string) $_POST['__proxy_basic_user'],
        'pass' => (string) $_POST['__proxy_basic_pass'],
    ];
    $redirQs = http_build_query([
        'target' => $target,
        'port'   => $port,
        'scheme' => $scheme,
        'path'   => $path,
    ]);
    $proxyBaseTmp = defined('URL_REMOTE_PROXY') ? URL_REMOTE_PROXY : '/simple/rpc/remote';
    session_write_close();
    header('Location: ' . $proxyBaseTmp . '?' . $redirQs);
    exit;
}
$savedBasicAuth = is_array($_SESSION[$authKey] ?? null) ? $_SESSION[$authKey] : null;

// Tutup session lock lebih awal agar iframe + aset paralel tidak saling memblokir
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

// Teruskan query string tambahan milik target (selain parameter kontrol proxy)
$extraQuery = $_GET;
unset($extraQuery['r'], $extraQuery['target'], $extraQuery['port'], $extraQuery['scheme'], $extraQuery['path']);
if ($extraQuery !== []) {
    $qs = http_build_query($extraQuery);
    $path .= (str_contains($path, '?') ? '&' : '?') . $qs;
}

$renderProxyError = static function (string $title, string $detail, string $targetHost, int $targetPort): void {
    if (!headers_sent()) {
        http_response_code(502);
        header('Content-Type: text/html; charset=utf-8');
    }
    $esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    echo '<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#0f172a;color:#e2e8f0;font-family:system-ui,-apple-system,sans-serif;padding:20px;}'
        . '.card{max-width:460px;width:100%;background:#1e293b;border:1px solid #334155;border-radius:16px;padding:22px;box-shadow:0 20px 45px rgba(0,0,0,.35);}'
        . 'h3{margin:0 0 8px;font-size:17px;color:#f8fafc;}p{margin:0 0 10px;font-size:13px;color:#94a3b8;line-height:1.5;}'
        . 'code{background:#0f172a;color:#38bdf8;padding:2px 6px;border-radius:6px;font-size:12px;}</style></head><body>'
        . '<div class="card"><h3>⚠️ ' . $esc($title) . '</h3>'
        . '<p>Target: <code>' . $esc($targetHost . ':' . $targetPort) . '</code></p>'
        . '<p>' . $esc($detail) . '</p>'
        . '<p style="font-size:12px;color:#64748b;">Pastikan perangkat client menyala, Web Management/HTTP aktif di ONT/router, dan server aplikasi terhubung ke jaringan/VPN MikroTik.</p>'
        . '</div></body></html>';
    exit;
};

// Validasi target untuk mencegah SSRF ke loopback / link-local metadata
if ($target === '' || preg_match('/[\s\x00-\x1f]/', $target)) {
    $renderProxyError('Alamat IP / Host Tidak Valid', 'Masukkan IP atau hostname perangkat yang valid.', $target, $port);
}

$isBlockedHost = false;
if (strcasecmp($target, 'localhost') === 0 || $target === '0.0.0.0') {
    $isBlockedHost = true;
} elseif (filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
    $long = ip2long($target);
    if ($long !== false) {
        if (($long & 0xFF000000) === 0x7F000000 || ($long & 0xFFFF0000) === 0xA9FE0000) {
            $isBlockedHost = true;
        }
    }
} elseif (filter_var($target, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6)) {
    if ($target === '::1' || str_starts_with(strtolower($target), 'fe80:')) {
        $isBlockedHost = true;
    }
}
if ($isBlockedHost) {
    $renderProxyError('Target Diblokir', 'Alamat loopback atau link-local tidak diizinkan.', $target, $port);
}

if (!function_exists('curl_init')) {
    $renderProxyError('Ekstensi cURL Tidak Aktif', 'PHP cURL diperlukan untuk fitur Remote Web Client.', $target, $port);
}

$proxyBase     = defined('URL_REMOTE_PROXY') ? URL_REMOTE_PROXY : '/simple/rpc/remote';
$buildProxyUrl = static function (string $relPath, string $useScheme = '') use ($proxyBase, $target, $port, $scheme): string {
    $sch = $useScheme !== '' ? $useScheme : $scheme;
    if ($relPath === '' || $relPath[0] !== '/') {
        $relPath = '/' . ltrim($relPath, '/');
    }
    return $proxyBase . '?' . http_build_query([
        'target' => $target,
        'port'   => $port,
        'scheme' => $sch,
        'path'   => $relPath,
    ]);
};

$targetUrl = $scheme . '://' . $target . ':' . $port . $path;
$method    = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$rawInput  = file_get_contents('php://input');

$reqHeaders = [];
if (!empty($_SERVER['CONTENT_TYPE'])) {
    $reqHeaders[] = 'Content-Type: ' . $_SERVER['CONTENT_TYPE'];
}
if (!empty($_SERVER['HTTP_ACCEPT'])) {
    $reqHeaders[] = 'Accept: ' . $_SERVER['HTTP_ACCEPT'];
}
if (!empty($_SERVER['HTTP_AUTHORIZATION'])) {
    $reqHeaders[] = 'Authorization: ' . $_SERVER['HTTP_AUTHORIZATION'];
}
if (!empty($_SERVER['HTTP_X_REQUESTED_WITH'])) {
    $reqHeaders[] = 'X-Requested-With: ' . $_SERVER['HTTP_X_REQUESTED_WITH'];
}
$reqHeaders[] = 'Referer: ' . $scheme . '://' . $target . ':' . $port . '/';
$reqHeaders[] = 'Origin: ' . $scheme . '://' . $target . ':' . $port;

// Teruskan cookie milik router dari browser (kecuali PHPSESSID milik panel)
$forwardCookies = [];
if (!empty($_SERVER['HTTP_COOKIE'])) {
    foreach (explode(';', (string) $_SERVER['HTTP_COOKIE']) as $pair) {
        $pair = trim($pair);
        if ($pair === '' || !str_contains($pair, '=')) {
            continue;
        }
        [$ck, $cv] = explode('=', $pair, 2);
        $ckTrim = trim($ck);
        if ($ckTrim === '' || strcasecmp($ckTrim, 'PHPSESSID') === 0) {
            continue;
        }
        $forwardCookies[] = $ckTrim . '=' . $cv;
    }
}

$cookieDir = sys_get_temp_dir() . '/doit_remote_cookies';
if (!is_dir($cookieDir)) {
    @mkdir($cookieDir, 0700, true);
}
$cookieFile = $cookieDir . '/' . hash('sha256', $target . ':' . $port) . '.txt';

$execCurl = static function (string $url) use ($method, $rawInput, $reqHeaders, $cookieFile, $forwardCookies, $savedBasicAuth): array {
    $respHeaders = [];
    $ch          = curl_init($url);
    $opts        = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 6,
        CURLOPT_TIMEOUT        => 20,
        CURLOPT_SSL_VERIFYPEER => false,
        CURLOPT_SSL_VERIFYHOST => 0,
        CURLOPT_HTTPHEADER     => $reqHeaders,
        CURLOPT_COOKIEJAR      => $cookieFile,
        CURLOPT_COOKIEFILE     => $cookieFile,
        CURLOPT_USERAGENT      => (string) ($_SERVER['HTTP_USER_AGENT'] ?? 'Mozilla/5.0 DOiTWiFi-Remote/1.0'),
        CURLOPT_ENCODING       => '',
        CURLOPT_HEADERFUNCTION => static function ($chObj, string $headerLine) use (&$respHeaders): int {
            $len   = strlen($headerLine);
            $parts = explode(':', $headerLine, 2);
            if (count($parts) === 2) {
                $name = strtolower(trim($parts[0]));
                $val  = trim($parts[1]);
                $respHeaders[$name][] = $val;
            }
            return $len;
        },
    ];

    if ($forwardCookies !== []) {
        $opts[CURLOPT_COOKIE] = implode('; ', $forwardCookies);
    }

    if ($savedBasicAuth !== null && $savedBasicAuth['user'] !== '') {
        $opts[CURLOPT_HTTPAUTH] = CURLAUTH_ANY;
        $opts[CURLOPT_USERPWD]  = $savedBasicAuth['user'] . ':' . $savedBasicAuth['pass'];
    }

    if ($method === 'POST') {
        $postBody = ($rawInput !== false && $rawInput !== '') ? $rawInput : '';
        if ($postBody === '' && !empty($_POST)) {
            $cleanPost = $_POST;
            unset($cleanPost['__proxy_target'], $cleanPost['__proxy_port'], $cleanPost['__proxy_scheme'], $cleanPost['__proxy_path']);
            $postBody = http_build_query($cleanPost);
        }
        $opts[CURLOPT_POST]       = true;
        $opts[CURLOPT_POSTFIELDS] = $postBody;
    } elseif ($method !== 'GET' && $method !== 'HEAD') {
        $opts[CURLOPT_CUSTOMREQUEST] = $method;
        if ($rawInput !== false && $rawInput !== '') {
            $opts[CURLOPT_POSTFIELDS] = $rawInput;
        }
    } elseif ($method === 'HEAD') {
        $opts[CURLOPT_NOBODY] = true;
    }

    curl_setopt_array($ch, $opts);
    $body   = curl_exec($ch);
    $errNo  = curl_errno($ch);
    $errStr = curl_error($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $ctype  = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
    curl_close($ch);

    return [
        'ok'      => $body !== false && $errNo === 0,
        'body'    => is_string($body) ? $body : '',
        'status'  => $status,
        'ctype'   => $ctype,
        'headers' => $respHeaders,
        'err'     => $errStr,
    ];
};

$res = $execCurl($targetUrl);

if (!$res['ok'] && $scheme === 'http' && $port === 80) {
    $httpsRes = $execCurl('https://' . $target . ':443' . $path);
    if ($httpsRes['ok']) {
        $res    = $httpsRes;
        $scheme = 'https';
        $port   = 443;
    }
}

if (!$res['ok']) {
    $renderProxyError(
        'Perangkat Tidak Dapat Dijangkau',
        'Koneksi ke perangkat gagal: ' . ($res['err'] ?: 'Timeout / Connection refused'),
        $target,
        $port
    );
}

$status = $res['status'] > 0 ? $res['status'] : 200;

// Tangani HTTP 401 Basic / Digest Auth dengan form login in-app
if ($status === 401 && !empty($res['headers']['www-authenticate'])) {
    $esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
    http_response_code(200);
    header('Content-Type: text/html; charset=utf-8');
    echo '<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<style>body{margin:0;min-height:100vh;display:grid;place-items:center;background:#0f172a;color:#e2e8f0;font-family:system-ui,-apple-system,sans-serif;padding:20px;}'
        . '.card{max-width:380px;width:100%;background:#1e293b;border:1px solid #334155;border-radius:16px;padding:22px;box-shadow:0 20px 45px rgba(0,0,0,.35);}'
        . 'h3{margin:0 0 6px;font-size:17px;color:#f8fafc;}p{margin:0 0 14px;font-size:12.5px;color:#94a3b8;}'
        . 'label{display:block;font-size:12px;font-weight:700;margin:0 0 4px;color:#cbd5e1;}'
        . 'input{width:100%;box-sizing:border-box;background:#0f172a;color:#f8fafc;border:1px solid #475569;border-radius:9px;padding:9px 11px;font-size:13px;margin-bottom:12px;}'
        . 'button{width:100%;background:#2563eb;color:#fff;border:0;border-radius:9px;padding:10px;font-size:13px;font-weight:700;cursor:pointer;}</style></head><body>'
        . '<div class="card"><h3>🔐 Login Perangkat (' . $esc($target . ':' . $port) . ')</h3>'
        . '<p>Perangkat ini memerlukan autentikasi HTTP Basic/Digest.</p>'
        . '<form method="post" action="' . $esc($buildProxyUrl($path)) . '">'
        . '<input type="hidden" name="__proxy_target" value="' . $esc($target) . '">'
        . '<input type="hidden" name="__proxy_port" value="' . (int) $port . '">'
        . '<input type="hidden" name="__proxy_scheme" value="' . $esc($scheme) . '">'
        . '<input type="hidden" name="__proxy_path" value="' . $esc($path) . '">'
        . '<label>Username</label><input type="text" name="__proxy_basic_user" required autofocus>'
        . '<label>Password</label><input type="password" name="__proxy_basic_pass" required>'
        . '<button type="submit">Masuk ke Perangkat</button>'
        . '</form></div></body></html>';
    exit;
}

http_response_code($status);

// Teruskan Set-Cookie router ke browser (tanpa PHPSESSID, hapus Domain/Secure/HttpOnly agar JS router tetap bisa membaca)
if (!empty($res['headers']['set-cookie'])) {
    foreach ($res['headers']['set-cookie'] as $sc) {
        $parts = explode(';', $sc);
        $kv    = trim(array_shift($parts) ?? '');
        if ($kv === '' || !str_contains($kv, '=')) {
            continue;
        }
        $ckName = trim(explode('=', $kv, 2)[0]);
        if ($ckName === '' || strcasecmp($ckName, 'PHPSESSID') === 0) {
            continue;
        }
        header('Set-Cookie: ' . $kv . '; Path=/', false);
    }
}

// Tangani redirect (301/302/303/307/308) agar tetap lewat proxy
if (!empty($res['headers']['location'][0])) {
    $loc = trim($res['headers']['location'][0]);
    if (preg_match('#^(https?)://([^/:]+)(?::(\d+))?(/.*)?$#i', $loc, $lm)) {
        $locHost = $lm[2];
        if (strcasecmp($locHost, $target) === 0) {
            $locPath = $lm[4] ?? '/';
            $locSch  = strtolower($lm[1]);
            header('Location: ' . $buildProxyUrl($locPath, $locSch));
            exit;
        }
    } else {
        $curPathOnly = parse_url($path, PHP_URL_PATH) ?: '/';
        $baseDir     = rtrim(str_replace('\\', '/', dirname($curPathOnly)), '/');
        if (str_starts_with($loc, '?')) {
            $newPath = $curPathOnly . $loc;
        } elseif (str_starts_with($loc, '/')) {
            $newPath = $loc;
        } else {
            $newPath = ($baseDir === '' ? '' : $baseDir) . '/' . ltrim($loc, './');
        }
        header('Location: ' . $buildProxyUrl($newPath));
        exit;
    }
}

// Teruskan header aman (hapus X-Frame-Options & CSP agar bisa tampil di iframe aplikasi)
$skipHeaders = [
    'transfer-encoding', 'content-length', 'content-encoding', 'connection',
    'x-frame-options', 'content-security-policy', 'content-security-policy-report-only',
    'strict-transport-security', 'set-cookie',
];
foreach ($res['headers'] as $hName => $vals) {
    if (in_array($hName, $skipHeaders, true)) {
        continue;
    }
    foreach ($vals as $v) {
        header($hName . ': ' . $v, false);
    }
}

$ctype = strtolower($res['ctype']);
$body  = $res['body'];

$curPathOnly = parse_url($path, PHP_URL_PATH) ?: '/';
$curDir      = rtrim(str_replace('\\', '/', dirname($curPathOnly)), '/');
$resolveRel  = static function (string $ref) use ($curPathOnly, $curDir, $target, $buildProxyUrl): string {
    $refTrim = trim($ref);
    if (
        $refTrim === ''
        || str_starts_with($refTrim, '#')
        || str_starts_with($refTrim, 'data:')
        || str_starts_with($refTrim, 'blob:')
        || str_starts_with($refTrim, 'javascript:')
        || str_starts_with($refTrim, 'mailto:')
    ) {
        return $ref;
    }
    if (preg_match('#^(https?)://([^/:]+)(?::(\d+))?(/.*)?$#i', $refTrim, $m)) {
        if (strcasecmp($m[2], $target) === 0) {
            return $buildProxyUrl($m[4] ?? '/', strtolower($m[1]));
        }
        return $ref;
    }
    if (str_starts_with($refTrim, '//')) {
        return $ref;
    }
    if (str_starts_with($refTrim, '?')) {
        return $buildProxyUrl($curPathOnly . $refTrim);
    }
    $resolved = str_starts_with($refTrim, '/')
        ? $refTrim
        : (($curDir === '' ? '' : $curDir) . '/' . ltrim($refTrim, './'));
    return $buildProxyUrl($resolved);
};

// Rewrite URL pada CSS
if (str_contains($ctype, 'text/css')) {
    $body = preg_replace_callback('/url\(\s*([\'"]?)([^\'")]+)\1\s*\)/i', static function (array $m) use ($resolveRel): string {
        return 'url(' . $m[1] . $resolveRel($m[2]) . $m[1] . ')';
    }, $body) ?? $body;
    echo $body;
    exit;
}

// Rewrite URL & sisipkan interceptor JS pada HTML
if (str_contains($ctype, 'text/html') || ($ctype === '' && preg_match('/<\s*(?:html|head|body|frameset|form|script)/i', substr($body, 0, 1000)))) {
    $body = preg_replace('/<meta[^>]+http-equiv=["\']?(?:Content-Security-Policy|X-Frame-Options)["\']?[^>]*>/i', '', $body) ?? $body;

    // Rewrite <meta http-equiv="refresh" content="0;url=...">
    $body = preg_replace_callback(
        '/(<meta[^>]+http-equiv=["\']?refresh["\']?[^>]*content=["\']?\d+\s*;\s*url=)([^"\'>\s]+)/i',
        static function (array $m) use ($resolveRel): string {
            return $m[1] . $resolveRel($m[2]);
        },
        $body
    ) ?? $body;

    // Rewrite href, src, action
    $body = preg_replace_callback(
        '/\b(href|src|action)\s*=\s*([\'"])([^\'"]+)\2/i',
        static function (array $m) use ($resolveRel): string {
            return $m[1] . '=' . $m[2] . $resolveRel($m[3]) . $m[2];
        },
        $body
    ) ?? $body;

    // Rewrite unquoted src/href/action (sering dipakai router lama)
    $body = preg_replace_callback(
        '/\b(href|src|action)\s*=\s*([^\s"\'=<>`]+)/i',
        static function (array $m) use ($resolveRel): string {
            if (str_starts_with($m[2], $GLOBALS['proxyBase'] ?? '/simple/rpc/remote')) {
                return $m[0];
            }
            return $m[1] . '="' . htmlspecialchars($resolveRel($m[2]), ENT_QUOTES, 'UTF-8') . '"';
        },
        $body
    ) ?? $body;

    $body = preg_replace_callback('/url\(\s*([\'"]?)([^\'")]+)\1\s*\)/i', static function (array $m) use ($resolveRel): string {
        return 'url(' . $m[1] . $resolveRel($m[2]) . $m[1] . ')';
    }, $body) ?? $body;

    // Interceptor fetch(), XMLHttpRequest, dan <form> submit (termasuk form GET & form tanpa action)
    $proxyCfgJson = json_encode([
        'base'   => $proxyBase,
        'target' => $target,
        'port'   => $port,
        'scheme' => $scheme,
        'dir'    => $curDir === '' ? '/' : ($curDir . '/'),
        'cur'    => $curPathOnly,
    ], JSON_UNESCAPED_SLASHES);

    $injectJs = '<script>(function(){var C=' . $proxyCfgJson . ';'
        . 'function rw(u){if(!u||typeof u!=="string")return u;'
        . 'if(/^(data:|blob:|javascript:|mailto:|#)/i.test(u))return u;'
        . 'if(u.indexOf(C.base)!==-1)return u;'
        . 'var p=u;if(/^https?:\\/\\//i.test(u)){try{var x=new URL(u);if(x.hostname!==C.target)return u;p=x.pathname+x.search;}catch(e){return u;}}'
        . 'else if(u.charAt(0)==="?"){p=C.cur+u;}'
        . 'else if(u.charAt(0)!=="/"){p=C.dir+u.replace(/^\\.\\//,"");}'
        . 'return C.base+"?target="+encodeURIComponent(C.target)+"&port="+C.port+"&scheme="+C.scheme+"&path="+encodeURIComponent(p);}'
        . 'if(window.fetch){var of=window.fetch;window.fetch=function(i,o){if(typeof i==="string"){i=rw(i);}else if(i&&typeof i==="object"&&i.url){try{i=new Request(rw(i.url),i);}catch(e){}}return of.call(this,i,o);};}'
        . 'if(window.XMLHttpRequest){var ox=XMLHttpRequest.prototype.open;XMLHttpRequest.prototype.open=function(m,u){arguments[1]=rw(u);return ox.apply(this,arguments);};}'
        . 'document.addEventListener("submit",function(ev){var f=ev.target;if(!f||f.tagName!=="FORM")return;'
        . 'var act=f.getAttribute("action")||C.cur;'
        . 'if(act.indexOf(C.base)===-1){act=rw(act);f.setAttribute("action",act);}'
        . 'var m=(f.getAttribute("method")||"GET").toUpperCase();'
        . 'if(m==="GET"){ev.preventDefault();var fd=new FormData(f);var qs=new URLSearchParams(fd).toString();'
        . 'var sep=act.indexOf("?")!==-1?"&":"?";window.location.href=act+(qs?(sep+qs):"");}'
        . '},true);'
        . '})();</script>';

    if (preg_match('/<head[^>]*>/i', $body)) {
        $body = preg_replace('/(<head[^>]*>)/i', '$1' . $injectJs, $body, 1) ?? ($injectJs . $body);
    } else {
        $body = $injectJs . $body;
    }
}

echo $body;
