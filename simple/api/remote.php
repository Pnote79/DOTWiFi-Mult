<?php
/**
 * ==========================================================================
 * remote.php — Authenticated In-App Reverse Proxy untuk Remote Web Client/ONT
 * Path       : simple/api/remote.php
 * Route      : GET/POST /simple/rpc/remote
 *
 * Memungkinkan Admin membuka Web UI perangkat lokal/VPN (ONT, Router, AP)
 * langsung di dalam aplikasi meskipun panel diakses dari internet (HTTPS).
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

// Tutup session lock lebih awal agar iframe + aset paralel tidak saling memblokir
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$target = trim((string) ($_GET['target'] ?? $_POST['__proxy_target'] ?? ''));
$target = preg_replace('#^https?://#i', '', $target) ?? $target;
$target = trim(explode('/', $target, 2)[0]);

$scheme = strtolower(trim((string) ($_GET['scheme'] ?? 'http')));
if (!in_array($scheme, ['http', 'https'], true)) {
    $scheme = 'http';
}

$port = (int) ($_GET['port'] ?? 0);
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

$path = (string) ($_GET['path'] ?? '/');
if ($path === '' || $path[0] !== '/') {
    $path = '/' . ltrim($path, '/');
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
        // 127.0.0.0/8 atau 169.254.0.0/16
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

$proxyBase = (defined('URL_REMOTE_PROXY') ? URL_REMOTE_PROXY : '/simple/rpc/remote');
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

// Cookie jar sementara per target agar login sesi ONT/router tetap tersimpan
$cookieDir = sys_get_temp_dir() . '/doit_remote_cookies';
if (!is_dir($cookieDir)) {
    @mkdir($cookieDir, 0700, true);
}
$cookieFile = $cookieDir . '/' . hash('sha256', $target . ':' . $port) . '.txt';

$execCurl = static function (string $url) use ($method, $rawInput, $reqHeaders, $cookieFile): array {
    $respHeaders = [];
    $ch = curl_init($url);
    $opts = [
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

    if ($method === 'POST') {
        $opts[CURLOPT_POST]       = true;
        $opts[CURLOPT_POSTFIELDS] = ($rawInput !== false && $rawInput !== '') ? $rawInput : http_build_query($_POST);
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

// Fallback otomatis HTTP <-> HTTPS jika port 80/443 gagal atau kosong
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
http_response_code($status);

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
        $baseDir = rtrim(dirname(parse_url($path, PHP_URL_PATH) ?: '/'), '/');
        $newPath = str_starts_with($loc, '/') ? $loc : (($baseDir === '' ? '' : $baseDir) . '/' . $loc);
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
$resolveRel  = static function (string $ref) use ($curDir, $target, $port, $buildProxyUrl): string {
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
if (str_contains($ctype, 'text/html') || ($ctype === '' && str_contains(strtolower(substr($body, 0, 500)), '<html'))) {
    // Hapus meta CSP / X-Frame-Options jika disisipkan via <meta>
    $body = preg_replace('/<meta[^>]+http-equiv=["\']?(?:Content-Security-Policy|X-Frame-Options)["\']?[^>]*>/i', '', $body) ?? $body;

    $body = preg_replace_callback(
        '/\b(href|src|action)\s*=\s*([\'"])([^\'"]+)\2/i',
        static function (array $m) use ($resolveRel): string {
            return $m[1] . '=' . $m[2] . $resolveRel($m[3]) . $m[2];
        },
        $body
    ) ?? $body;

    $body = preg_replace_callback('/url\(\s*([\'"]?)([^\'")]+)\1\s*\)/i', static function (array $m) use ($resolveRel): string {
        return 'url(' . $m[1] . $resolveRel($m[2]) . $m[1] . ')';
    }, $body) ?? $body;

    // Interceptor ringan agar fetch() / XMLHttpRequest di UI ONT/Router tetap melewati proxy
    $proxyCfgJson = json_encode([
        'base'   => $proxyBase,
        'target' => $target,
        'port'   => $port,
        'scheme' => $scheme,
        'dir'    => $curDir === '' ? '/' : ($curDir . '/'),
    ], JSON_UNESCAPED_SLASHES);

    $injectJs = '<script>(function(){var C=' . $proxyCfgJson . ';'
        . 'function rw(u){if(!u||typeof u!=="string")return u;'
        . 'if(/^(data:|blob:|javascript:|#)/i.test(u))return u;'
        . 'if(u.indexOf(C.base)!==-1)return u;'
        . 'var p=u;if(/^https?:\\/\\//i.test(u)){try{var x=new URL(u);if(x.hostname!==C.target)return u;p=x.pathname+x.search;}catch(e){return u;}}'
        . 'else if(u.charAt(0)!=="/"){p=C.dir+u.replace(/^\\.\\//,"");}'
        . 'return C.base+"?target="+encodeURIComponent(C.target)+"&port="+C.port+"&scheme="+C.scheme+"&path="+encodeURIComponent(p);}'
        . 'if(window.fetch){var of=window.fetch;window.fetch=function(i,o){if(typeof i==="string")i=rw(i);return of.call(this,i,o);};}'
        . 'if(window.XMLHttpRequest){var ox=XMLHttpRequest.prototype.open;XMLHttpRequest.prototype.open=function(m,u){arguments[1]=rw(u);return ox.apply(this,arguments);};}'
        . '})();</script>';

    if (preg_match('/<head[^>]*>/i', $body)) {
        $body = preg_replace('/(<head[^>]*>)/i', '$1' . $injectJs, $body, 1) ?? ($injectJs . $body);
    } else {
        $body = $injectJs . $body;
    }
}

echo $body;
