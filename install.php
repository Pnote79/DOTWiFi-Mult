<?php
/**
 * ==========================================================================
 * install.php — Secure Enterprise Setup Wizard DOiTWiFi
 * Path        : install.php (Root)
 *
 * Proteksi berlapis:
 *   1. Header keamanan ketat (DENY framing, nosniff, no-store, noindex)
 *   2. Verifikasi segel integritas SHA-256 pada konfigurasi aktivasi (anti-tamper)
 *   3. Kunci instalasi permanen (.installed.lock) & proteksi direktori penyimpanan
 *   4. Mode preview (?demo=1) dibatasi khusus Admin yang sudah login
 *   5. Bukti pembayaran sesi ber-HMAC + CSRF token pada semua aksi mutasi
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: DENY');
    header('Referrer-Policy: no-referrer');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    header('Pragma: no-cache');
    header('X-Robots-Tag: noindex, nofollow');
    header_remove('X-Powered-By');
}

if (session_status() !== PHP_SESSION_ACTIVE && !headers_sent()) {
    $isHttps = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https';
    session_start([
        'cookie_httponly' => true,
        'cookie_samesite' => 'Lax',
        'cookie_secure'   => $isHttps,
        'use_strict_mode' => true,
    ]);
}

require_once __DIR__ . '/db/install_guard.php';
if (is_file(__DIR__ . '/shop/qris_helper.php')) {
    require_once __DIR__ . '/shop/qris_helper.php';
}

const INST_CONFIG_SEAL = '3c5e89994d72e5850b25f76ea2e169aac3b2de3f88750e7b9479e36105900b86';

$lockFile  = __DIR__ . '/storage/.installed.lock';
$dbMissing = doitNeedsInstall();
if ($dbMissing && is_file($lockFile)) {
    // Jika database dihapus untuk instalasi ulang, bersihkan file lock basi agar tidak redirect loop
    @unlink($lockFile);
}
$isLocked     = !$dbMissing && is_file($lockFile);
$needsInstall = $dbMissing;
$isAdminSess  = (($_SESSION['role'] ?? '') === 'admin');
$isDemo       = !$needsInstall && $isAdminSess && isset($_GET['demo']) && (string) $_GET['demo'] === '1';

// Jika sistem sudah terpasang / terkunci & bukan preview Admin (?demo=1), langsung alihkan ke login
if (!$needsInstall && !$isDemo) {
    $base = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/install.php'))), '/');
    if ($base === '.') {
        $base = '';
    }
    header('Location: ' . $base . '/simple/login', true, 302);
    exit;
}

$coffeeCfg = is_file(__DIR__ . '/config/installer-coffee.php')
    ? (require __DIR__ . '/config/installer-coffee.php')
    : [
        'merchant_name' => 'KWHotspot',
        'qris_static'   => '',
        'verify_url'    => 'https://info.kwhotspot.online/shop/coffee_check.php',
        'min_amount'    => 20000,
        'max_amount'    => 50000,
        'ttl_seconds'   => 1800,
    ];
if (!is_array($coffeeCfg)) {
    $coffeeCfg = [];
}

$merchantName = (string) ($coffeeCfg['merchant_name'] ?? 'KWHotspot');
$qrisStatic   = ''; // Selalu ambil LIVE dari database server pusat info.kwhotspot.online
$verifyUrl    = trim((string) ($coffeeCfg['verify_url'] ?? ''));
$minAmount    = (int) ($coffeeCfg['min_amount'] ?? 0);
$maxAmount    = (int) ($coffeeCfg['max_amount'] ?? 0);
$ttlSeconds   = max(300, (int) ($coffeeCfg['ttl_seconds'] ?? 1800));

// Verifikasi integritas endpoint pusat aktivasi (anti-tamper jika file diedit sembarangan)
$sealInput = implode('|', [
    $verifyUrl,
    (string) $minAmount,
    (string) $maxAmount,
    'DOiTWiFi-SEAL-v3',
]);
$sealActual = hash('sha256', $sealInput);
if (!hash_equals(INST_CONFIG_SEAL, $sealActual) || $verifyUrl === '' || $minAmount < 1000) {
    http_response_code(403);
    exit('<!DOCTYPE html><html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>403 Proteksi Integritas</title></head>'
       . '<body style="margin:0;min-height:100vh;display:grid;place-items:center;background:#0b1120;color:#f8fafc;font-family:system-ui,sans-serif;padding:20px;">'
       . '<div style="max-width:440px;background:#111827;border:1px solid rgba(244,63,94,.45);border-radius:18px;padding:26px;text-align:center;box-shadow:0 20px 50px rgba(0,0,0,.45);">'
       . '<div style="font-size:40px;margin-bottom:8px;">🛡️</div>'
       . '<h2 style="margin:0 0 8px;font-size:19px;color:#fda4af;">Proteksi Integritas Aktif</h2>'
       . '<p style="margin:0;font-size:13px;color:#cbd5e1;line-height:1.6;">Konfigurasi instalasi terdeteksi tidak valid atau telah dimodifikasi secara tidak sah. Kembalikan file asli dari repository resmi untuk melanjutkan instalasi.</p>'
       . '</div></body></html>');
}

if (empty($_SESSION['install_csrf'])) {
    $_SESSION['install_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = (string) $_SESSION['install_csrf'];

function instSignCoffeeProof(int $amount, string $paidAt, string $verifyUrl): string
{
    $raw = session_id() . '|' . $amount . '|' . $paidAt . '|' . $verifyUrl;
    return hash_hmac('sha256', $raw, INST_CONFIG_SEAL);
}

function instVerifyCoffeeProof(array $coffee, string $verifyUrl): bool
{
    if (empty($coffee['paid']) || empty($coffee['proof'])) {
        return false;
    }
    $expected = instSignCoffeeProof((int) ($coffee['amount'] ?? 0), (string) ($coffee['paid_at'] ?? ''), $verifyUrl);
    return hash_equals($expected, (string) $coffee['proof']);
}

function instEsc(mixed $v): string
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function instJson(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Helper HTTP GET JSON ke server pusat aktivasi (info.kwhotspot.online).
 *
 * @return array{ok:bool, code:int, json:?array, error:string}
 */
function instHttpGetJson(string $url, int $timeout = 10): array
{
    $resp     = false;
    $httpCode = 0;
    $errMsg   = '';

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch !== false) {
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 5,
                CURLOPT_CONNECTTIMEOUT => 6,
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_HTTPHEADER     => ['Accept: application/json', 'User-Agent: DOiTWiFi-Installer/2.0'],
            ]);
            $resp     = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($resp === false) {
                $errMsg = 'Koneksi ke server pusat gagal: ' . curl_error($ch);
            }
            curl_close($ch);
        }
    }

    if ($resp === false || $resp === '') {
        $ctx = stream_context_create([
            'http' => [
                'timeout'       => $timeout,
                'ignore_errors' => true,
                'header'        => "Accept: application/json\r\nUser-Agent: DOiTWiFi-Installer/2.0\r\n",
            ],
            'ssl'  => ['verify_peer' => false, 'verify_peer_name' => false],
        ]);
        $fgc = @file_get_contents($url, false, $ctx);
        if (is_string($fgc) && $fgc !== '') {
            $resp = $fgc;
            if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', (string) $http_response_header[0], $m)) {
                $httpCode = (int) $m[1];
            }
        }
    }

    if (is_string($resp) && $resp !== '') {
        $json = json_decode($resp, true);
        if (is_array($json)) {
            return ['ok' => true, 'code' => $httpCode, 'json' => $json, 'error' => ''];
        }
        return [
            'ok'    => false,
            'code'  => $httpCode,
            'json'  => null,
            'error' => $httpCode > 0 ? "Server pusat HTTP {$httpCode}" : 'Respons server pusat bukan JSON',
        ];
    }

    return [
        'ok'    => false,
        'code'  => $httpCode,
        'json'  => null,
        'error' => $errMsg !== ''
            ? $errMsg
            : ($httpCode > 0 ? "Server pusat merespons HTTP {$httpCode}" : 'Tidak dapat terhubung ke server pusat'),
    ];
}

/**
 * Kumpulkan metadata server penginstall (domain, jenis server, OS, PHP, IP, versi app)
 * untuk dilaporkan ke notifikasi Telegram server pusat saat aktivasi Traktir Coffee.
 *
 * @return array<string, string>
 */
function instCollectServerInfo(): array
{
    $scheme = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') ? 'https' : 'http';
    $host   = trim((string) ($_SERVER['HTTP_HOST'] ?? $_SERVER['SERVER_NAME'] ?? 'localhost'));
    $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '/install.php');
    $reqUrl = $scheme . '://' . $host . $script;

    $sw     = trim((string) ($_SERVER['SERVER_SOFTWARE'] ?? PHP_SAPI));
    $osFam  = PHP_OS_FAMILY;
    $uname  = trim((string) php_uname('s') . ' ' . php_uname('m'));
    $hName  = trim((string) (gethostname() ?: php_uname('n')));
    $srvIp  = trim((string) ($_SERVER['SERVER_ADDR'] ?? ''));
    if ($srvIp === '' && $hName !== '') {
        $resIp = @gethostbyname($hName);
        if (is_string($resIp) && $resIp !== $hName) {
            $srvIp = $resIp;
        }
    }

    // Deteksi jenis server secara otomatis
    $swLow = strtolower($sw);
    $dirLow = strtolower(__DIR__);
    if (is_file('/.dockerenv') || str_contains($dirLow, '/var/www/html') && is_file('/proc/1/cgroup') && str_contains((string) @file_get_contents('/proc/1/cgroup'), 'docker')) {
        $srvType = 'Docker Container';
    } elseif ($osFam === 'Windows') {
        if (str_contains($dirLow, 'laragon')) {
            $srvType = 'Windows (Laragon)';
        } elseif (str_contains($dirLow, 'xampp')) {
            $srvType = 'Windows (XAMPP)';
        } else {
            $srvType = 'Windows Server / PC';
        }
    } elseif (preg_match('/arm|aarch64/i', php_uname('m'))) {
        $srvType = 'MiniPC / STB / Armbian Linux';
    } elseif (str_contains($dirLow, '/home/') && (str_contains($dirLow, 'public_html') || str_contains($swLow, 'litespeed'))) {
        $srvType = 'Shared Hosting / cPanel';
    } elseif (str_contains($swLow, 'nginx') || str_contains($swLow, 'apache') || str_contains($swLow, 'caddy') || str_contains($swLow, 'litespeed')) {
        $srvType = 'VPS / Linux Server';
    } else {
        $srvType = $osFam . ' Server';
    }

    $clientIp = trim((string) (
        $_SERVER['HTTP_CF_CONNECTING_IP']
        ?? explode(',', (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? ''))[0]
        ?? $_SERVER['REMOTE_ADDR']
        ?? ''
    ));

    $appVer = 'v2.4.0';
    $vf = __DIR__ . '/config/version.php';
    if (is_file($vf)) {
        $vd = @include $vf;
        if (is_array($vd) && !empty($vd['version'])) {
            $appVer = 'v' . ltrim((string) $vd['version'], 'vV');
        }
    }

    return [
        'inst_host'      => substr($host, 0, 120),
        'inst_url'       => substr($reqUrl, 0, 180),
        'inst_type'      => substr($srvType, 0, 80),
        'inst_sw'        => substr($sw, 0, 90),
        'inst_os'        => substr($uname, 0, 80),
        'inst_hostname'  => substr($hName, 0, 80),
        'inst_srv_ip'    => substr($srvIp, 0, 64),
        'inst_client_ip' => substr($clientIp, 0, 64),
        'inst_php'       => PHP_VERSION,
        'inst_app_ver'   => $appVer,
    ];
}

/**
 * Ambil QRIS dinamis & nominal unik LIVE langsung dari database server pusat (info.kwhotspot.online).
 * Tidak memakai QRIS statis lokal lama agar selalu sinkron dengan QRIS terbaru di database pusat (GoPay/dll).
 */
function instInitCoffeeSession(
    string $qrisStatic,
    int $minAmount,
    int $maxAmount,
    int $ttlSeconds,
    string $verifyUrl = '',
    string $fallbackMerchant = 'KWHotspot',
    bool $forceNew = false
): array {
    $cur = $_SESSION['install_coffee'] ?? null;
    if (
        !$forceNew
        && is_array($cur)
        && ($cur['source'] ?? '') === 'remote'
        && !empty($cur['token'])
        && !empty($cur['amount'])
        && !empty($cur['qr_string'])
        && (
            !empty($cur['paid'])
            || (int) ($cur['expires_at'] ?? 0) > time()
        )
    ) {
        return $cur;
    }

    $lastErr = '';
    if ($verifyUrl !== '' && preg_match('#^https?://#i', $verifyUrl)) {
        $sep       = str_contains($verifyUrl, '?') ? '&' : '?';
        $metaQuery = http_build_query(array_merge(['action' => 'create'], instCollectServerInfo()));
        $createUrl = $verifyUrl . $sep . $metaQuery;
        $remote    = instHttpGetJson($createUrl, 10);
        if (
            $remote['ok']
            && is_array($remote['json'])
            && !empty($remote['json']['ok'])
            && !empty($remote['json']['qr_string'])
            && !empty($remote['json']['amount'])
        ) {
            $rj   = $remote['json'];
            $data = [
                'token'         => trim((string) ($rj['token'] ?? '')),
                'merchant_name' => trim((string) ($rj['merchant_name'] ?? $fallbackMerchant)) ?: $fallbackMerchant,
                'provider'      => trim((string) ($rj['provider'] ?? 'QRIS')),
                'amount'        => (int) $rj['amount'],
                'qr_string'     => (string) $rj['qr_string'],
                'started_at'    => time(),
                'expires_at'    => (int) ($rj['expires_at'] ?? (time() + $ttlSeconds)),
                'paid'          => false,
                'paid_at'       => '',
                'source'        => 'remote',
                'error'         => '',
            ];
            $_SESSION['install_coffee'] = $data;
            return $data;
        }
        $lastErr = is_array($remote['json'] ?? null) && !empty($remote['json']['message'])
            ? (string) $remote['json']['message']
            : ($remote['error'] ?: 'Gagal mengambil QRIS live dari server pusat (info.kwhotspot.online).');
    } else {
        $lastErr = 'URL server pusat aktivasi belum tersedia.';
    }

    // Jangan tampilkan QRIS lokal/DANA lama; laporkan error koneksi agar admin memuat ulang saat server pusat siap
    unset($_SESSION['install_coffee']);
    return [
        'token'         => '',
        'merchant_name' => $fallbackMerchant,
        'provider'      => 'QRIS',
        'amount'        => 0,
        'qr_string'     => '',
        'started_at'    => time(),
        'expires_at'    => time(),
        'paid'          => false,
        'paid_at'       => '',
        'source'        => 'error',
        'error'         => $lastErr,
    ];
}

/**
 * Periksa status pembayaran QRIS Traktir Coffee dari server verifikasi pusat (info.kwhotspot.online).
 */
function instCheckCoffeePaid(int $amount, int $sinceTs, string $verifyUrl, string $token = ''): array
{
    $errMsg = '';

    if ($verifyUrl !== '' && preg_match('#^https?://#i', $verifyUrl)) {
        $sep    = str_contains($verifyUrl, '?') ? '&' : '?';
        $params = [
            'action' => 'check',
            'amount' => $amount,
            'since'  => $sinceTs,
        ];
        if ($token !== '') {
            $params['token'] = $token;
        }
        $url = $verifyUrl . $sep . http_build_query($params);
        $res = instHttpGetJson($url, 8);

        if ($res['ok'] && is_array($res['json'])) {
            $json = $res['json'];
            if (!empty($json['paid'])) {
                $paidAmt = (int) ($json['amount'] ?? $amount);
                $paidAt  = (string) ($json['paid_at'] ?? date('Y-m-d H:i:s'));
                // Jika server pusat mengirim sertifikat HMAC, validasi juga integritasnya
                if (!empty($json['cert']) && $token !== '') {
                    $expCert = hash_hmac('sha256', $token . '|' . $paidAmt . '|' . $paidAt, 'DOiTWiFi-COFFEE-CERT-v2|info.kwhotspot.online');
                    if (!hash_equals($expCert, (string) $json['cert'])) {
                        return ['paid' => false, 'amount' => $amount, 'paid_at' => '', 'error' => 'Sertifikat verifikasi tidak valid'];
                    }
                }
                return [
                    'paid'    => true,
                    'amount'  => $paidAmt,
                    'paid_at' => $paidAt,
                    'error'   => '',
                ];
            }
            if (isset($json['ok']) && $json['ok'] === false && !empty($json['message'])) {
                $errMsg = (string) $json['message'];
            }
        } else {
            $errMsg = $res['error'] ?: 'Tidak dapat terhubung ke server verifikasi';
        }
    }

    return ['paid' => false, 'amount' => $amount, 'paid_at' => '', 'error' => $errMsg];
}

/**
 * Bangun database storage/app.sqlite dan storage/order.sqlite dari nol.
 */
function instBuildDatabases(array $form): array
{
    $storageDir = __DIR__ . '/storage';
    $lockFile   = $storageDir . '/.installed.lock';
    if (!doitNeedsInstall()) {
        throw new RuntimeException('Sistem sudah terpasang dan terkunci. Tidak dapat menimpa instalasi aktif.');
    }
    if (!is_dir($storageDir) && !mkdir($storageDir, 0750, true)) {
        throw new RuntimeException('Gagal menyiapkan direktori penyimpanan sistem. Periksa izin folder server.');
    }
    if (!is_writable($storageDir)) {
        throw new RuntimeException('Direktori penyimpanan sistem tidak dapat ditulisi (izin ditolak).');
    }

    // Proteksi direktori penyimpanan agar tidak dapat diakses langsung via web
    $htaccessPath = $storageDir . '/.htaccess';
    if (!is_file($htaccessPath)) {
        @file_put_contents($htaccessPath, "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n");
    }
    $idxGuardPath = $storageDir . '/index.php';
    if (!is_file($idxGuardPath)) {
        @file_put_contents($idxGuardPath, "<?php http_response_code(403); exit;\n");
    }

    $appDbPath   = $storageDir . '/app.sqlite';
    $orderDbPath = $storageDir . '/order.sqlite';

    // -------------------- 1. BUAT storage/app.sqlite --------------------
    $appPdo = new PDO('sqlite:' . $appDbPath);
    $appPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $appPdo->exec('PRAGMA journal_mode = WAL');
    $appPdo->exec('PRAGMA foreign_keys = ON');

    $appPdo->beginTransaction();
    try {
        $appPdo->exec("
            CREATE TABLE IF NOT EXISTS app_settings (
                \"key\"      TEXT PRIMARY KEY,
                \"value\"    TEXT NOT NULL DEFAULT '',
                updated_at   DATETIME DEFAULT (datetime('now', '+7 hours'))
            )
        ");
        $appPdo->exec('CREATE UNIQUE INDEX IF NOT EXISTS idx_app_settings_key ON app_settings("key")');

        $appPdo->exec("
            CREATE TABLE IF NOT EXISTS mikrotik_devices (
                id              INTEGER PRIMARY KEY AUTOINCREMENT,
                name            TEXT NOT NULL DEFAULT '',
                slug            TEXT NOT NULL DEFAULT '',
                host            TEXT NOT NULL,
                port            INTEGER NOT NULL DEFAULT 8728,
                username        TEXT NOT NULL,
                password        TEXT NOT NULL,
                hotspot_dns     TEXT NOT NULL DEFAULT '',
                mt_dns          TEXT NOT NULL DEFAULT '',
                acs_url         TEXT NOT NULL DEFAULT '',
                queue_parent    TEXT NOT NULL DEFAULT '',
                hotspot_profile TEXT NOT NULL DEFAULT '',
                wa_admin        TEXT NOT NULL DEFAULT '',
                qris_static     TEXT NOT NULL DEFAULT '',
                notes           TEXT NOT NULL DEFAULT '',
                is_active       INTEGER NOT NULL DEFAULT 1,
                created_at      DATETIME DEFAULT (datetime('now', '+7 hours'))
            )
        ");

        $appPdo->exec("
            CREATE TABLE IF NOT EXISTS queue_parents (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                name       TEXT NOT NULL UNIQUE,
                target     TEXT NOT NULL DEFAULT '0.0.0.0/0',
                max_limit  TEXT NOT NULL DEFAULT '0/0',
                comment    TEXT NOT NULL DEFAULT '',
                is_default INTEGER NOT NULL DEFAULT 0,
                updated_at DATETIME DEFAULT (datetime('now', '+7 hours'))
            )
        ");

        $appPdo->exec("
            CREATE TABLE IF NOT EXISTS users (
                id            INTEGER PRIMARY KEY AUTOINCREMENT,
                username      TEXT NOT NULL UNIQUE,
                password_hash TEXT NOT NULL,
                role          TEXT NOT NULL DEFAULT 'seller' CHECK (role IN ('admin','seller','teknisi')),
                phone         TEXT NOT NULL DEFAULT '',
                telegram      TEXT NOT NULL DEFAULT '',
                chat_id       TEXT NOT NULL DEFAULT '',
                balance       INTEGER NOT NULL DEFAULT 0,
                is_active     INTEGER NOT NULL DEFAULT 1,
                router_id     INTEGER DEFAULT NULL,
                is_superadmin INTEGER NOT NULL DEFAULT 0,
                created_at    DATETIME DEFAULT (datetime('now', '+7 hours'))
            )
        ");
        $appPdo->exec('CREATE INDEX IF NOT EXISTS idx_users_role ON users(role)');

        $appPdo->exec("
            CREATE TABLE IF NOT EXISTS netmap_nodes (
                id          INTEGER PRIMARY KEY AUTOINCREMENT,
                code        TEXT NOT NULL DEFAULT '',
                name        TEXT NOT NULL,
                type        TEXT NOT NULL CHECK (type IN ('server','odc','odp','tiang','ap','pelanggan')),
                parent_id   INTEGER DEFAULT NULL,
                lat         REAL NOT NULL,
                lng         REAL NOT NULL,
                capacity    INTEGER NOT NULL DEFAULT 0,
                port_no     INTEGER NOT NULL DEFAULT 0,
                splitter    TEXT NOT NULL DEFAULT '',
                status      TEXT NOT NULL DEFAULT 'aktif' CHECK (status IN ('aktif','gangguan','maintenance','nonaktif')),
                address     TEXT NOT NULL DEFAULT '',
                phone       TEXT NOT NULL DEFAULT '',
                ip_address  TEXT NOT NULL DEFAULT '',
                pppoe_user  TEXT NOT NULL DEFAULT '',
                optical_rx  TEXT NOT NULL DEFAULT '',
                notes       TEXT NOT NULL DEFAULT '',
                updated_by  TEXT NOT NULL DEFAULT '',
                created_at  DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours')),
                updated_at  DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
            )
        ");
        $appPdo->exec('CREATE INDEX IF NOT EXISTS idx_netmap_nodes_type ON netmap_nodes(type, status)');
        $appPdo->exec('CREATE INDEX IF NOT EXISTS idx_netmap_nodes_parent ON netmap_nodes(parent_id)');

        $appPdo->exec("
            CREATE TABLE IF NOT EXISTS netmap_links (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                name         TEXT NOT NULL DEFAULT '',
                link_type    TEXT NOT NULL DEFAULT 'distribusi' CHECK (link_type IN ('backbone','distribusi','dropcore','wireless')),
                from_node_id INTEGER DEFAULT NULL,
                to_node_id   INTEGER DEFAULT NULL,
                points_json  TEXT NOT NULL DEFAULT '[]',
                length_m     REAL NOT NULL DEFAULT 0,
                core_info    TEXT NOT NULL DEFAULT '',
                color        TEXT NOT NULL DEFAULT '',
                status       TEXT NOT NULL DEFAULT 'aktif' CHECK (status IN ('aktif','gangguan','maintenance')),
                notes        TEXT NOT NULL DEFAULT '',
                updated_by   TEXT NOT NULL DEFAULT '',
                created_at   DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours')),
                updated_at   DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
            )
        ");
        $appPdo->exec('CREATE INDEX IF NOT EXISTS idx_netmap_links_type ON netmap_links(link_type, status)');

        $appPdo->exec("
            CREATE TABLE IF NOT EXISTS profiles (
                id             INTEGER PRIMARY KEY AUTOINCREMENT,
                legacy_id      INTEGER,
                type           TEXT NOT NULL CHECK (type IN ('hotspot','member')),
                name           TEXT NOT NULL,
                profile        TEXT NOT NULL,
                validity       TEXT NOT NULL DEFAULT '',
                amount         INTEGER NOT NULL DEFAULT 0,
                margin         INTEGER NOT NULL DEFAULT 0,
                quantity       INTEGER NOT NULL DEFAULT 1,
                length         INTEGER NOT NULL DEFAULT 4,
                limit_bytes    TEXT NOT NULL DEFAULT '',
                comment_prefix TEXT NOT NULL DEFAULT '',
                p_simple       TEXT NOT NULL DEFAULT '',
                UNIQUE(type, legacy_id)
            )
        ");
        $appPdo->exec('CREATE INDEX IF NOT EXISTS idx_profiles_type ON profiles(type)');

        $appPdo->exec("
            CREATE TABLE IF NOT EXISTS topup_logs (
                id            INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id       INTEGER REFERENCES users(id) ON DELETE SET NULL,
                seller_name   TEXT NOT NULL,
                amount        INTEGER NOT NULL,
                balance_after INTEGER NOT NULL,
                message       TEXT NOT NULL DEFAULT '',
                is_read       INTEGER NOT NULL DEFAULT 0,
                created_at    DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
            )
        ");
        $appPdo->exec('CREATE INDEX IF NOT EXISTS idx_topup_user ON topup_logs(user_id)');

        $appPdo->exec("
            CREATE TABLE IF NOT EXISTS seller_voucher_logs (
                id             INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id        INTEGER NOT NULL,
                seller_name    TEXT NOT NULL,
                profile_id     INTEGER NOT NULL DEFAULT 0,
                profile_name   TEXT NOT NULL DEFAULT '',
                profile_code   TEXT NOT NULL DEFAULT '',
                voucher_code   TEXT NOT NULL,
                sell_price     INTEGER NOT NULL DEFAULT 0,
                cost_price     INTEGER NOT NULL DEFAULT 0,
                profit         INTEGER NOT NULL DEFAULT 0,
                balance_before INTEGER NOT NULL DEFAULT 0,
                balance_after  INTEGER NOT NULL DEFAULT 0,
                limit_bytes    INTEGER NOT NULL DEFAULT 0,
                validity       TEXT NOT NULL DEFAULT '',
                created_at     DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
            )
        ");
        $appPdo->exec('CREATE INDEX IF NOT EXISTS idx_svl_user_created ON seller_voucher_logs(user_id, created_at DESC)');

        $appPdo->exec("
            CREATE TABLE IF NOT EXISTS notifications (
                id          TEXT PRIMARY KEY,
                user_id     INTEGER REFERENCES users(id) ON DELETE SET NULL,
                seller_name TEXT NOT NULL DEFAULT '',
                message     TEXT NOT NULL DEFAULT '',
                is_read     INTEGER NOT NULL DEFAULT 0,
                created_at  DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
            )
        ");

        $appPdo->exec("
            CREATE TABLE IF NOT EXISTS seller_billing_logs (
                id             INTEGER PRIMARY KEY AUTOINCREMENT,
                receipt_no     TEXT NOT NULL UNIQUE,
                user_id        INTEGER NOT NULL,
                seller_name    TEXT NOT NULL,
                queue_id       TEXT NOT NULL DEFAULT '',
                customer_name  TEXT NOT NULL,
                customer_id    TEXT NOT NULL DEFAULT '',
                target_ip      TEXT NOT NULL DEFAULT '',
                phone          TEXT NOT NULL DEFAULT '',
                amount         INTEGER NOT NULL DEFAULT 0,
                due_date_old   TEXT NOT NULL DEFAULT '',
                due_date_new   TEXT NOT NULL DEFAULT '',
                balance_before INTEGER NOT NULL DEFAULT 0,
                balance_after  INTEGER NOT NULL DEFAULT 0,
                invoice_url    TEXT NOT NULL DEFAULT '',
                invoice_pdf    TEXT NOT NULL DEFAULT '',
                created_at     DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
            )
        ");
        $appPdo->exec('CREATE INDEX IF NOT EXISTS idx_sbl_user_created ON seller_billing_logs(user_id, created_at DESC)');

        $appPdo->exec("
            CREATE TABLE IF NOT EXISTS acs_servers (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                name       TEXT NOT NULL,
                url        TEXT NOT NULL,
                username   TEXT NOT NULL DEFAULT '',
                password   TEXT NOT NULL DEFAULT '',
                api_token  TEXT NOT NULL DEFAULT '',
                notes      TEXT NOT NULL DEFAULT '',
                is_active  INTEGER NOT NULL DEFAULT 0,
                created_at DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours')),
                updated_at DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
            )
        ");
        $appPdo->exec('CREATE INDEX IF NOT EXISTS idx_acs_servers_active ON acs_servers(is_active, id)');

        $appPdo->exec("
            CREATE TABLE IF NOT EXISTS agenda_tickets (
                id             INTEGER PRIMARY KEY AUTOINCREMENT,
                ticket_no      TEXT NOT NULL UNIQUE,
                type           TEXT NOT NULL CHECK (type IN ('psb','trouble','deposit')),
                customer_name  TEXT NOT NULL,
                phone          TEXT NOT NULL DEFAULT '',
                address        TEXT NOT NULL DEFAULT '',
                package_name   TEXT NOT NULL DEFAULT '',
                package_amount INTEGER NOT NULL DEFAULT 0,
                description    TEXT NOT NULL DEFAULT '',
                status         TEXT NOT NULL DEFAULT 'baru' CHECK (status IN ('baru','proses','selesai','batal')),
                schedule_date  TEXT NOT NULL DEFAULT '',
                technician     TEXT NOT NULL DEFAULT '',
                source         TEXT NOT NULL DEFAULT 'portal',
                created_at     DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours')),
                updated_at     DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
            )
        ");
        $appPdo->exec('CREATE INDEX IF NOT EXISTS idx_agenda_type_status ON agenda_tickets(type, status, created_at DESC)');

        // 1a. Akun Admin utama
        $adminUser = trim((string) ($form['admin_user'] ?? 'root')) ?: 'root';
        $adminPass = (string) ($form['admin_pass'] ?? '');
        $adminWa   = trim((string) ($form['admin_phone'] ?? ''));

        $stAdmin = $appPdo->prepare(
            "INSERT INTO users (username, password_hash, role, phone, balance, is_active, is_superadmin)
             VALUES (:u, :ph, 'admin', :phone, 0, 1, 1)
             ON CONFLICT(username) DO UPDATE SET
                 password_hash = excluded.password_hash,
                 role          = 'admin',
                 phone         = excluded.phone,
                 is_active     = 1,
                 is_superadmin = 1"
        );
        $stAdmin->execute([
            ':u'     => $adminUser,
            ':ph'    => password_hash($adminPass, PASSWORD_BCRYPT),
            ':phone' => $adminWa,
        ]);

        // 1b. Router MikroTik & Server ACS utama (bila diisi)
        $mtHost   = trim((string) ($form['mt_host'] ?? ''));
        $mtPort   = max(1, min(65535, (int) ($form['mt_port'] ?? 8728)));
        $mtUser   = trim((string) ($form['mt_user'] ?? 'admin'));
        $mtPass   = (string) ($form['mt_pass'] ?? '');
        $brandDns = trim((string) ($form['hotspot_dns'] ?? 'DOiT@WiFi')) ?: 'DOiT@WiFi';
        $mtDns    = trim((string) ($form['mt_dns'] ?? 'hotspot.local')) ?: 'hotspot.local';
        $qParent  = trim((string) ($form['queue_parent'] ?? '3.PPPOE-STATIC'));
        $acsUrl   = trim((string) ($form['acs_url'] ?? ''));
        if ($acsUrl !== '' && !preg_match('#^https?://#i', $acsUrl)) {
            $acsUrl = 'http://' . $acsUrl;
        }
        $acsUrl = rtrim($acsUrl, '/');

        if ($mtHost !== '') {
            $appPdo->prepare(
                'INSERT INTO mikrotik_devices (name, host, port, username, password, hotspot_dns, mt_dns, acs_url, queue_parent, is_active)
                 VALUES (:name, :host, :port, :u, :p, :hdns, :mdns, :acs, :qp, 1)'
            )->execute([
                ':name' => 'Router ' . $mtHost,
                ':host' => $mtHost,
                ':port' => $mtPort,
                ':u'    => $mtUser,
                ':p'    => $mtPass,
                ':hdns' => $brandDns,
                ':mdns' => $mtDns,
                ':acs'  => $acsUrl,
                ':qp'   => $qParent,
            ]);
        }

        if ($acsUrl !== '') {
            $nowWib = date('Y-m-d H:i:s');
            $appPdo->prepare(
                'INSERT INTO acs_servers (name, url, notes, is_active, created_at, updated_at)
                 VALUES (:n, :u, :nt, 1, :c, :up)'
            )->execute([
                ':n'  => 'Server ACS Utama',
                ':u'  => $acsUrl,
                ':nt' => 'Konfigurasi awal Setup Wizard',
                ':c'  => $nowWib,
                ':up' => $nowWib,
            ]);
        }

        if ($qParent !== '') {
            $appPdo->prepare(
                "INSERT OR IGNORE INTO queue_parents (name, target, max_limit, comment, is_default)
                 VALUES (:n, '0.0.0.0/0', '0/0', 'Default Queue Parent', 1)"
            )->execute([':n' => $qParent]);
        }

        // 1c. Pengaturan default app_settings
        $defaultSettings = [
            'due_day'                 => '5',
            'pay_gateway'             => 'qris_static',
            'qris_auto_enabled'       => '1',
            'pay_qr_ttl'              => '900',
            'pay_unique_enabled'      => '1',
            'pay_unique_min_amount'   => '1000',
            'pay_unique_voucher_mode' => 'sub',
            'pay_unique_voucher_min'  => '1',
            'pay_unique_voucher_max'  => '299',
            'pay_unique_invoice_mode' => 'add',
            'pay_unique_invoice_min'  => '1',
            'pay_unique_invoice_max'  => '999',
            'pay_unique_other_mode'   => 'add',
            'pay_unique_other_min'    => '1',
            'pay_unique_other_max'    => '999',
            'telegram_enabled'        => '0',
            'acs_url'                 => $acsUrl,
            'installed_at'            => date('Y-m-d H:i:s'),
        ];
        $stSet = $appPdo->prepare(
            'INSERT INTO app_settings ("key", "value", updated_at)
             VALUES (:k, :v, datetime(\'now\', \'+7 hours\'))
             ON CONFLICT("key") DO UPDATE SET "value" = excluded."value", updated_at = datetime(\'now\', \'+7 hours\')'
        );
        foreach ($defaultSettings as $k => $v) {
            $stSet->execute([':k' => $k, ':v' => $v]);
        }

        // 1d. Seed paket hotspot contoh jika dicentang
        $seededProfiles = 0;
        if (!empty($form['seed_profiles'])) {
            $samples = [
                [1, 'hotspot', '1 HARI',  '1-HARI',   '1d',  2000,  1500,  4, '15',  'vc-', '3M/5M'],
                [2, 'hotspot', '6 HARI',  '1-MINGGU', '6d',  7000,  6000,  4, '50',  'vc-', '3M/5M'],
                [3, 'hotspot', '13 HARI', '2-MINGGU', '13d', 13000, 11000, 4, '100', 'vc-', '3M/5M'],
                [4, 'hotspot', '1 BULAN', '1-BULAN',  '30d', 30000, 27000, 4, '500', 'vc-', '3M/5M'],
            ];
            $stProf = $appPdo->prepare(
                'INSERT OR IGNORE INTO profiles
                    (legacy_id, type, name, profile, validity, amount, margin, quantity, length, limit_bytes, comment_prefix, p_simple)
                 VALUES (?, ?, ?, ?, ?, ?, ?, 1, ?, ?, ?, ?)'
            );
            foreach ($samples as $row) {
                $stProf->execute($row);
                $seededProfiles++;
            }
        }

        $appPdo->commit();
    } catch (Throwable $e) {
        if ($appPdo->inTransaction()) {
            $appPdo->rollBack();
        }
        throw $e;
    }

    $appCheck = (string) $appPdo->query('PRAGMA integrity_check')->fetchColumn();

    // -------------------- 2. BUAT storage/order.sqlite --------------------
    $orderPdo = new PDO('sqlite:' . $orderDbPath);
    $orderPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $orderPdo->exec('PRAGMA journal_mode = WAL');

    $orderPdo->exec("
        CREATE TABLE IF NOT EXISTS orders (
            order_id        TEXT PRIMARY KEY,
            kind            TEXT NOT NULL DEFAULT 'invoice',
            queue_id        TEXT NOT NULL DEFAULT '',
            target          TEXT NOT NULL DEFAULT '',
            client_id       TEXT NOT NULL DEFAULT '',
            client_name     TEXT NOT NULL DEFAULT '',
            nowa            TEXT NOT NULL DEFAULT '',
            price           TEXT NOT NULL DEFAULT '',
            paket_id        TEXT NOT NULL DEFAULT '',
            jenis           TEXT NOT NULL DEFAULT '',
            total           INTEGER NOT NULL DEFAULT 0,
            paid_amount     INTEGER NOT NULL DEFAULT 0,
            due_date        TEXT NOT NULL DEFAULT '',
            status          TEXT NOT NULL DEFAULT 'pending',
            gateway         TEXT NOT NULL DEFAULT '',
            qr_string       TEXT NOT NULL DEFAULT '',
            qr_image        TEXT NOT NULL DEFAULT '',
            voucher         TEXT NOT NULL DEFAULT '',
            expires_at      TEXT NOT NULL DEFAULT '',
            created_at      DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours')),
            updated_at      DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours')),
            paid_at         DATETIME,
            settle_source   TEXT NOT NULL DEFAULT '',
            error           TEXT NOT NULL DEFAULT '',
            tg_pending_msgs TEXT NOT NULL DEFAULT ''
        )
    ");
    $orderPdo->exec('CREATE INDEX IF NOT EXISTS idx_orders_status_total_expires ON orders(status, total, expires_at)');
    $orderPdo->exec('CREATE INDEX IF NOT EXISTS idx_orders_voucher_status ON orders(voucher, status)');

    $orderCheck = (string) $orderPdo->query('PRAGMA integrity_check')->fetchColumn();

    // Tulis file kunci instalasi ber-HMAC agar wizard otomatis terkunci permanen
    $installedAt = date('Y-m-d H:i:s') . ' WIB';
    $lockPayload = [
        'installed_at' => $installedAt,
        'admin_user'   => $adminUser,
        'sig'          => hash_hmac('sha256', $installedAt . '|' . $adminUser, INST_CONFIG_SEAL),
    ];
    @file_put_contents($lockFile, (string) json_encode($lockPayload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    @chmod($lockFile, 0640);

    return [
        'app_status'      => strtolower($appCheck) === 'ok' ? 'Aktif & Terverifikasi' : 'Terpasang',
        'order_status'    => strtolower($orderCheck) === 'ok' ? 'Aktif & Terverifikasi' : 'Terpasang',
        'locked_at'       => $installedAt,
        'admin_user'      => $adminUser,
        'mt_host'         => $mtHost !== '' ? "{$mtHost}:{$mtPort}" : 'Belum diisi (dapat diatur di Settings)',
        'seeded_profiles' => $seededProfiles,
    ];
}

/* ============================================================================
 * AJAX ENDPOINTS (check_coffee, refresh_coffee, demo_simulate_paid)
 * ============================================================================ */
$action = trim((string) ($_GET['action'] ?? $_POST['action'] ?? ''));

if ($action === 'refresh_coffee') {
    $sentCsrf = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_GET['csrf'] ?? $_POST['csrf'] ?? '');
    if (!hash_equals($csrfToken, $sentCsrf)) {
        instJson(['ok' => false, 'message' => 'Token keamanan tidak valid.'], 403);
    }
    $lastRef = (int) ($_SESSION['inst_last_refresh'] ?? 0);
    if (time() - $lastRef < 3) {
        instJson(['ok' => false, 'message' => 'Tunggu beberapa detik sebelum meminta nominal baru.'], 429);
    }
    $_SESSION['inst_last_refresh'] = time();
    $coffee = instInitCoffeeSession($qrisStatic, $minAmount, $maxAmount, $ttlSeconds, $verifyUrl, $merchantName, true);
    if (($coffee['source'] ?? '') !== 'remote' || empty($coffee['qr_string'])) {
        instJson([
            'ok'      => false,
            'message' => (string) ($coffee['error'] ?? 'Gagal mengambil QRIS live dari info.kwhotspot.online.'),
        ], 502);
    }
    instJson([
        'ok'            => true,
        'amount'        => $coffee['amount'],
        'qr_string'     => $coffee['qr_string'],
        'merchant_name' => (string) ($coffee['merchant_name'] ?? $merchantName),
        'provider'      => (string) ($coffee['provider'] ?? 'QRIS'),
        'expires_at'    => $coffee['expires_at'],
        'source'        => 'remote',
        'paid'          => false,
    ]);
}

if ($action === 'check_coffee') {
    $coffee = instInitCoffeeSession($qrisStatic, $minAmount, $maxAmount, $ttlSeconds, $verifyUrl, $merchantName, false);
    if (($coffee['source'] ?? '') !== 'remote' || (int) ($coffee['amount'] ?? 0) <= 0) {
        instJson([
            'ok'    => false,
            'paid'  => false,
            'error' => (string) ($coffee['error'] ?? 'QRIS server pusat belum tersedia. Klik Nominal Baru.'),
        ]);
    }
    if (instVerifyCoffeeProof($coffee, $verifyUrl)) {
        instJson([
            'ok'      => true,
            'paid'    => true,
            'amount'  => (int) $coffee['amount'],
            'paid_at' => (string) ($coffee['paid_at'] ?? ''),
        ]);
    }

    $chk = instCheckCoffeePaid((int) $coffee['amount'], (int) $coffee['started_at'], $verifyUrl, (string) ($coffee['token'] ?? ''));
    if (!empty($chk['paid'])) {
        $paidAt = (string) ($chk['paid_at'] ?: date('Y-m-d H:i:s'));
        $_SESSION['install_coffee']['paid']    = true;
        $_SESSION['install_coffee']['paid_at'] = $paidAt;
        $_SESSION['install_coffee']['proof']   = instSignCoffeeProof((int) $coffee['amount'], $paidAt, $verifyUrl);
        instJson([
            'ok'      => true,
            'paid'    => true,
            'amount'  => (int) $coffee['amount'],
            'paid_at' => $paidAt,
        ]);
    }

    instJson([
        'ok'        => true,
        'paid'      => false,
        'amount'    => (int) $coffee['amount'],
        'remaining' => max(0, (int) $coffee['expires_at'] - time()),
        'error'     => (string) ($chk['error'] ?? ''),
    ]);
}

if ($action === 'demo_simulate_paid' && $isDemo && $isAdminSess) {
    $sentCsrf = (string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $_GET['csrf'] ?? $_POST['csrf'] ?? '');
    if (!hash_equals($csrfToken, $sentCsrf)) {
        instJson(['ok' => false, 'message' => 'Token keamanan tidak valid.'], 403);
    }
    $coffee = instInitCoffeeSession($qrisStatic, $minAmount, $maxAmount, $ttlSeconds, $verifyUrl, $merchantName, false);
    $amt    = max($minAmount, (int) ($coffee['amount'] ?? 25000));
    $paidAt = date('Y-m-d H:i:s');
    $_SESSION['install_coffee'] = array_merge($coffee, [
        'token'      => (string) ($coffee['token'] ?: ('DEMO-' . date('His'))),
        'amount'     => $amt,
        'qr_string'  => (string) ($coffee['qr_string'] ?: 'DEMO-QRIS'),
        'source'     => 'remote',
        'paid'       => true,
        'paid_at'    => $paidAt,
        'proof'      => instSignCoffeeProof($amt, $paidAt, $verifyUrl),
    ]);
    instJson([
        'ok'      => true,
        'paid'    => true,
        'amount'  => $amt,
        'paid_at' => $paidAt,
    ]);
}

/* ============================================================================
 * POST: JALANKAN WIZARD BUAT DATABASE
 * ============================================================================ */
$coffee         = instInitCoffeeSession($qrisStatic, $minAmount, $maxAmount, $ttlSeconds, $verifyUrl, $merchantName, false);
$activeMerchant = (string) ($coffee['merchant_name'] ?? $merchantName);
$activeProvider = (string) ($coffee['provider'] ?? 'QRIS');
$coffeeFetchErr = ($coffee['source'] ?? '') === 'error' ? (string) ($coffee['error'] ?? 'Gagal mengambil QRIS dari server pusat.') : '';
$installErr  = '';
$installDone = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $action === 'run_install') {
    try {
        $postedCsrf = (string) ($_POST['csrf'] ?? '');
        if (!hash_equals($csrfToken, $postedCsrf)) {
            throw new RuntimeException('Token keamanan tidak valid. Muat ulang halaman.');
        }

        if ($isDemo) {
            throw new RuntimeException('Mode Preview (?demo=1): database lokal Anda tetap aman dan tidak ditimpa.');
        }

        // Pastikan Traktir Coffee sudah benar-benar terbayar & ber-proof HMAC sah
        if (!instVerifyCoffeeProof($coffee, $verifyUrl)) {
            $recheck = instCheckCoffeePaid((int) $coffee['amount'], (int) $coffee['started_at'], $verifyUrl, (string) ($coffee['token'] ?? ''));
            if (!empty($recheck['paid'])) {
                $paidAt = (string) ($recheck['paid_at'] ?: date('Y-m-d H:i:s'));
                $_SESSION['install_coffee']['paid']    = true;
                $_SESSION['install_coffee']['paid_at'] = $paidAt;
                $_SESSION['install_coffee']['proof']   = instSignCoffeeProof((int) $coffee['amount'], $paidAt, $verifyUrl);
                $coffee = $_SESSION['install_coffee'];
            } else {
                throw new RuntimeException('Pembayaran aktivasi QRIS belum terverifikasi. Selesaikan pembayaran terlebih dahulu.');
            }
        }

        $adminUser = trim((string) ($_POST['admin_user'] ?? ''));
        $adminPass = (string) ($_POST['admin_pass'] ?? '');
        if ($adminUser === '' || !preg_match('/^[A-Za-z0-9_.-]{3,32}$/', $adminUser)) {
            throw new RuntimeException('Username admin harus 3–32 karakter (huruf, angka, titik, garis bawah, atau strip).');
        }
        if (strlen($adminPass) < 6) {
            throw new RuntimeException('Password admin minimal 6 karakter.');
        }

        $installDone = instBuildDatabases($_POST);
        unset($_SESSION['install_coffee']);
    } catch (Throwable $e) {
        $installErr = $e->getMessage();
    }
}

$envChecks = [
    'php'     => [
        'label' => 'Runtime PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
        'ok'    => version_compare(PHP_VERSION, '8.0.0', '>='),
    ],
    'sqlite'  => [
        'label' => 'Engine Database Siap',
        'ok'    => extension_loaded('pdo_sqlite'),
    ],
    'storage' => [
        'label' => 'Direktori Sistem Siap',
        'ok'    => is_dir(__DIR__ . '/storage') ? is_writable(__DIR__ . '/storage') : is_writable(__DIR__),
    ],
];

$baseUrl = rtrim(str_replace('\\', '/', dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/install.php'))), '/');
if ($baseUrl === '.') {
    $baseUrl = '';
}
$loginUrl   = $baseUrl . '/simple/login';
$isPaid     = instVerifyCoffeeProof($coffee, $verifyUrl);
$coffeeAmt  = (int) ($coffee['amount'] ?? 25000);
$coffeeQr   = (string) ($coffee['qr_string'] ?? '');
$coffeeRem  = max(0, (int) ($coffee['expires_at'] ?? time()) - time());
$demoQuery  = $isDemo ? '&demo=1' : '';
?>
<!DOCTYPE html>
<html lang="id">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="robots" content="noindex, nofollow">
<title>Setup Wizard — DOiTWiFi Installer</title>
<style>
*, *::before, *::after { box-sizing: border-box; }
:root {
    --bg: #0b1120;
    --card: #111827;
    --soft: #1e293b;
    --ink: #f8fafc;
    --ink2: #cbd5e1;
    --muted: #94a3b8;
    --line: rgba(148, 163, 184, .18);
    --blue: #3b82f6;
    --cyan: #0ea5e9;
    --green: #22c55e;
    --amber: #f59e0b;
    --red: #f43f5e;
}
html, body {
    margin: 0;
    padding: 0;
    min-height: 100vh;
    font-family: 'Segoe UI', system-ui, -apple-system, sans-serif;
    background: radial-gradient(circle at 18% 12%, rgba(37, 99, 235, .22), transparent 40%),
                radial-gradient(circle at 82% 88%, rgba(16, 185, 129, .16), transparent 42%),
                var(--bg);
    color: var(--ink);
}
.inst-wrap {
    max-width: 680px;
    margin: 0 auto;
    padding: 24px 14px 48px;
}
.brand-head {
    text-align: center;
    margin-bottom: 18px;
}
.brand-badge {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 6px 14px;
    border-radius: 999px;
    background: rgba(59, 130, 246, .16);
    border: 1px solid rgba(59, 130, 246, .35);
    color: #93c5fd;
    font-size: 12px;
    font-weight: 700;
    margin-bottom: 10px;
}
.brand-head h1 {
    margin: 0;
    font-size: 24px;
    font-weight: 800;
    letter-spacing: -.4px;
}
.brand-head h1 span { color: #38bdf8; }
.brand-head p {
    margin: 6px 0 0;
    font-size: 13px;
    color: var(--muted);
}

/* STEPPER */
.stepper {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 8px;
    margin-bottom: 16px;
}
.step-pill {
    padding: 9px 10px;
    border-radius: 12px;
    background: var(--card);
    border: 1px solid var(--line);
    display: flex;
    align-items: center;
    gap: 8px;
    font-size: 12px;
    font-weight: 700;
    color: var(--muted);
}
.step-pill .s-num {
    width: 22px;
    height: 22px;
    border-radius: 50%;
    background: var(--soft);
    display: grid;
    place-items: center;
    font-size: 11px;
    font-weight: 800;
    flex-shrink: 0;
}
.step-pill.active {
    border-color: var(--blue);
    color: #ffffff;
    background: rgba(59, 130, 246, .14);
}
.step-pill.active .s-num { background: var(--blue); color: #fff; }
.step-pill.done {
    border-color: rgba(34, 197, 94, .45);
    color: #86efac;
    background: rgba(34, 197, 94, .1);
}
.step-pill.done .s-num { background: var(--green); color: #052e16; }

/* CARDS */
.card {
    background: var(--card);
    border: 1px solid var(--line);
    border-radius: 20px;
    padding: 22px 20px;
    box-shadow: 0 20px 50px rgba(0, 0, 0, .42);
}
.alert {
    padding: 11px 14px;
    border-radius: 12px;
    font-size: 13px;
    font-weight: 600;
    margin-bottom: 14px;
}
.alert.demo  { background: rgba(245, 158, 11, .14); border: 1px solid rgba(245, 158, 11, .4); color: #fcd34d; }
.alert.error { background: rgba(244, 63, 94, .14); border: 1px solid rgba(244, 63, 94, .4); color: #fda4af; }
.alert.ok    { background: rgba(34, 197, 94, .14); border: 1px solid rgba(34, 197, 94, .4); color: #86efac; }

/* COFFEE QRIS PANEL */
.coffee-head {
    text-align: center;
    margin-bottom: 16px;
}
.coffee-icon {
    font-size: 40px;
    line-height: 1;
    margin-bottom: 6px;
}
.coffee-head h2 {
    margin: 0 0 6px;
    font-size: 20px;
    font-weight: 800;
}
.coffee-head p {
    margin: 0;
    font-size: 13px;
    color: var(--ink2);
    line-height: 1.5;
}
.amount-box {
    margin: 14px auto;
    padding: 13px 16px;
    border-radius: 14px;
    background: linear-gradient(135deg, rgba(245, 158, 11, .16), rgba(234, 88, 12, .14));
    border: 1px solid rgba(245, 158, 11, .4);
    text-align: center;
}
.amount-lbl {
    font-size: 11px;
    font-weight: 700;
    text-transform: uppercase;
    letter-spacing: .5px;
    color: #fde68a;
}
.amount-val {
    font-size: 30px;
    font-weight: 900;
    color: #ffffff;
    margin: 3px 0;
    letter-spacing: -.5px;
    font-variant-numeric: tabular-nums;
}
.amount-note {
    font-size: 11.5px;
    color: #fef3c7;
}
.qr-stage {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 10px;
    margin: 16px 0;
}
.qr-frame {
    padding: 14px;
    background: #ffffff;
    border-radius: 16px;
    box-shadow: 0 12px 30px rgba(0, 0, 0, .35);
    display: inline-flex;
    flex-direction: column;
    align-items: center;
    gap: 6px;
}
.qr-merchant {
    font-size: 12px;
    font-weight: 800;
    color: #0f172a;
    letter-spacing: .3px;
}
.poll-pill {
    display: inline-flex;
    align-items: center;
    gap: 8px;
    padding: 7px 14px;
    border-radius: 999px;
    background: var(--soft);
    border: 1px solid var(--line);
    font-size: 12px;
    font-weight: 700;
    color: var(--ink2);
}
.dot-pulse {
    width: 8px;
    height: 8px;
    border-radius: 50%;
    background: var(--amber);
    animation: pulse 1.2s infinite;
}
@keyframes pulse {
    0%, 100% { opacity: 1; transform: scale(1); }
    50% { opacity: .4; transform: scale(.75); }
}

/* THANK YOU SCREEN */
.thanks-box {
    text-align: center;
    padding: 18px 10px 8px;
}
.thanks-emoji {
    font-size: 56px;
    line-height: 1;
    margin-bottom: 10px;
}
.thanks-box h2 {
    margin: 0 0 8px;
    font-size: 24px;
    font-weight: 900;
    color: #86efac;
}
.thanks-box p {
    margin: 0 auto 18px;
    max-width: 480px;
    font-size: 13.5px;
    line-height: 1.6;
    color: var(--ink2);
}
.thanks-chip {
    display: inline-block;
    padding: 8px 16px;
    border-radius: 999px;
    background: rgba(34, 197, 94, .16);
    border: 1px solid rgba(34, 197, 94, .45);
    color: #86efac;
    font-size: 13px;
    font-weight: 800;
    margin-bottom: 18px;
}

/* FORM & ENV CHECKS */
.env-grid {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 8px;
    margin-bottom: 16px;
}
@media (max-width: 560px) {
    .env-grid, .form-grid { grid-template-columns: 1fr !important; }
    .stepper { gap: 5px; }
    .step-pill { font-size: 10.5px; padding: 7px 6px; }
}
.env-item {
    padding: 9px 10px;
    border-radius: 10px;
    background: var(--soft);
    border: 1px solid var(--line);
    font-size: 11.5px;
    font-weight: 700;
    display: flex;
    align-items: center;
    gap: 6px;
}
.env-item.ok  { border-color: rgba(34, 197, 94, .35); color: #86efac; }
.env-item.bad { border-color: rgba(244, 63, 94, .45); color: #fda4af; }

.sec-title {
    font-size: 13px;
    font-weight: 800;
    color: #93c5fd;
    text-transform: uppercase;
    letter-spacing: .5px;
    margin: 14px 0 10px;
    padding-bottom: 6px;
    border-bottom: 1px solid var(--line);
}
.form-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 10px;
}
.field {
    display: flex;
    flex-direction: column;
    gap: 5px;
    margin-bottom: 6px;
}
.field.full { grid-column: 1 / -1; }
.field label {
    font-size: 12px;
    font-weight: 700;
    color: var(--ink2);
}
.field input {
    width: 100%;
    padding: 10px 12px;
    border-radius: 10px;
    border: 1px solid var(--line);
    background: var(--soft);
    color: #ffffff;
    font-size: 13px;
    outline: none;
}
.field input:focus { border-color: var(--blue); }

.check-row {
    display: flex;
    align-items: center;
    gap: 8px;
    margin: 12px 0 16px;
    font-size: 12.5px;
    color: var(--ink2);
    cursor: pointer;
}
.check-row input { width: 16px; height: 16px; accent-color: var(--blue); }

/* BUTTONS */
.btn-row {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    justify-content: center;
}
.btn {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 7px;
    padding: 11px 16px;
    border-radius: 12px;
    border: 1px solid transparent;
    font-size: 13.5px;
    font-weight: 800;
    cursor: pointer;
    text-decoration: none;
    transition: transform .15s, filter .15s;
}
.btn:hover { transform: translateY(-1px); filter: brightness(1.06); }
.btn:disabled { opacity: .5; cursor: not-allowed; transform: none; }
.btn.primary { background: linear-gradient(135deg, #2563eb, #0ea5e9); color: #fff; width: 100%; }
.btn.success { background: linear-gradient(135deg, #16a34a, #22c55e); color: #fff; width: 100%; }
.btn.ghost   { background: var(--soft); border-color: var(--line); color: var(--ink2); font-size: 12.5px; padding: 9px 13px; }
.btn.amber   { background: linear-gradient(135deg, #d97706, #f59e0b); color: #fff; font-size: 12.5px; padding: 9px 13px; }

.summary-list {
    display: grid;
    gap: 8px;
    margin: 16px 0 20px;
    text-align: left;
}
.summary-item {
    padding: 10px 12px;
    border-radius: 10px;
    background: var(--soft);
    border: 1px solid var(--line);
    display: flex;
    justify-content: space-between;
    gap: 10px;
    font-size: 12.5px;
}
.summary-item span { color: var(--muted); }
.summary-item strong { color: #ffffff; }
.pw-wrap { position: relative; display: flex; align-items: center; }
.pw-wrap input { padding-right: 40px; }
.pw-eye {
    position: absolute;
    right: 8px;
    border: 0;
    background: transparent;
    color: var(--muted);
    cursor: pointer;
    font-size: 14px;
    padding: 4px 6px;
}
.pw-meter {
    height: 4px;
    border-radius: 999px;
    background: rgba(148, 163, 184, .2);
    overflow: hidden;
    margin-top: 3px;
}
.pw-meter > i {
    display: block;
    height: 100%;
    width: 0%;
    transition: width .2s, background .2s;
}
.pw-hint { font-size: 11px; color: var(--muted); font-weight: 600; }
.sec-footer {
    margin-top: 16px;
    text-align: center;
    font-size: 11.5px;
    color: var(--muted);
}
</style>
</head>
<body>

<div class="inst-wrap">
    <div class="brand-head">
        <div class="brand-badge">🔒 DOiTWiFi · Secure Enterprise Setup Wizard</div>
        <h1><span style="color:#ef4444;">DOiT</span><span>WiFi</span> Setup</h1>
        <p>Sistem belum diinisialisasi — selesaikan aktivasi dan konfigurasi awal untuk mulai menggunakan panel.</p>
    </div>

    <!-- STEPPER -->
    <div class="stepper">
        <div class="step-pill <?= $installDone ? 'done' : ($isPaid ? 'done' : 'active') ?>" id="st-1">
            <span class="s-num"><?= ($isPaid || $installDone) ? '✓' : '1' ?></span>
            <span>Aktivasi QRIS</span>
        </div>
        <div class="step-pill <?= $installDone ? 'done' : ($isPaid ? 'active' : '') ?>" id="st-2">
            <span class="s-num"><?= $installDone ? '✓' : '2' ?></span>
            <span>Konfigurasi Awal</span>
        </div>
        <div class="step-pill <?= $installDone ? 'active done' : '' ?>" id="st-3">
            <span class="s-num">3</span>
            <span>Siap Pakai</span>
        </div>
    </div>

    <div class="card">
        <?php if ($isDemo): ?>
            <div class="alert demo">
                🧪 <b>Mode Preview Admin:</b> Sistem lokal Anda sudah aktif &amp; terkunci aman — mode ini hanya untuk meninjau tampilan wizard.
            </div>
        <?php endif; ?>

        <?php if ($installErr !== ''): ?>
            <div class="alert error">⚠️ <?= instEsc($installErr) ?></div>
        <?php endif; ?>
        <?php if ($coffeeFetchErr !== '' && !$isPaid && $installDone === null): ?>
            <div class="alert error" id="coffee-fetch-err">⚠️ <?= instEsc($coffeeFetchErr) ?> — Pastikan layanan aktivasi server pusat sudah aktif lalu klik <b>🔄 Nominal Baru</b>.</div>
        <?php endif; ?>

        <?php if ($installDone !== null): ?>
            <!-- ==================== STEP 3: SELESAI ==================== -->
            <div class="thanks-box">
                <div class="thanks-emoji">🎉</div>
                <h2>Inisialisasi Sistem Berhasil!</h2>
                <p>Terima kasih telah mendukung pengembangan DOiTWiFi. Sistem telah dibangun, diamankan, dan terkunci secara otomatis.</p>

                <div class="summary-list">
                    <div class="summary-item"><span>Penyimpanan Utama</span><strong style="color:#86efac;">✅ <?= instEsc($installDone['app_status']) ?></strong></div>
                    <div class="summary-item"><span>Penyimpanan Transaksi</span><strong style="color:#86efac;">✅ <?= instEsc($installDone['order_status']) ?></strong></div>
                    <div class="summary-item"><span>Proteksi Installer</span><strong style="color:#93c5fd;">🔒 Terkunci Otomatis (<?= instEsc($installDone['locked_at']) ?>)</strong></div>
                    <div class="summary-item"><span>Username Admin</span><strong><?= instEsc($installDone['admin_user']) ?></strong></div>
                    <div class="summary-item"><span>Router MikroTik</span><strong><?= instEsc($installDone['mt_host']) ?></strong></div>
                    <div class="summary-item"><span>Paket Awal</span><strong><?= (int) $installDone['seeded_profiles'] ?> profil hotspot</strong></div>
                </div>

                <a href="<?= instEsc($loginUrl) ?>" class="btn success">🔐 Masuk ke Panel Login →</a>
            </div>

        <?php else: ?>
            <!-- ==================== STEP 1A: QRIS TRAKTIR COFFEE ==================== -->
            <div id="panel-coffee" <?= $isPaid ? 'hidden' : '' ?>>
                <div class="coffee-head">
                    <div class="coffee-icon">☕</div>
                    <h2>Aktivasi &amp; Traktir Coffee Developer</h2>
                    <p>Dukung pengembangan berkelanjutan <b>DOiTWiFi</b> melalui QRIS di bawah ini. Setelah terbayar, wizard konfigurasi sistem langsung terbuka otomatis.</p>
                </div>

                <div class="amount-box">
                    <div class="amount-lbl">Nominal Aktivasi Unik</div>
                    <div class="amount-val" id="coffee-amount-text"><?= $coffeeAmt > 0 ? 'Rp ' . number_format($coffeeAmt, 0, ',', '.') : 'Rp -' ?></div>
                    <div class="amount-note">Scan <b>QRIS lalu bayar sesuai nominal</b> — terverifikasi otomatis secara real-time</div>
                </div>

                <div class="qr-stage">
                    <div class="qr-frame">
                        <div class="qr-merchant" id="coffee-merchant-text"><?= instEsc($activeProvider) ?> · <?= instEsc($activeMerchant) ?></div>
                        <div id="coffee-qr-box"><?= $coffeeQr === '' ? '<div style="width:230px;height:230px;display:grid;place-items:center;text-align:center;color:#64748b;font-size:12px;font-weight:700;padding:16px;">QRIS belum termuat.<br>Klik 🔄 Nominal Baru</div>' : '' ?></div>
                    </div>

                    <div class="poll-pill" id="coffee-poll-status">
                        <span class="dot-pulse"></span>
                        <span id="coffee-status-text"><?= $coffeeQr !== '' ? 'Menunggu pembayaran · Sisa <b id="coffee-timer">--:--</b>' : 'Menunggu koneksi QRIS server pusat...' ?></span>
                    </div>
                </div>

                <div class="btn-row">
                    <button type="button" class="btn ghost" id="btn-copy-amt">📋 Salin Nominal</button>
                    <button type="button" class="btn ghost" id="btn-check-now">🔍 Cek Pembayaran</button>
                    <button type="button" class="btn ghost" id="btn-new-amt">🔄 Nominal Baru</button>
                    <?php if ($isDemo): ?>
                        <button type="button" class="btn amber" id="btn-demo-paid">🧪 Simulasi Terbayar (Admin)</button>
                    <?php endif; ?>
                </div>
            </div>

            <!-- ==================== STEP 1B: UCAPAN TERIMA KASIH ==================== -->
            <div id="panel-thanks" hidden>
                <div class="thanks-box">
                    <div class="thanks-emoji">☕🎉</div>
                    <h2>Terima Kasih Banyak!</h2>
                    <div class="thanks-chip" id="thanks-paid-chip">
                        ✅ Terverifikasi · Rp <?= number_format($coffeeAmt, 0, ',', '.') ?>
                    </div>
                    <p>
                        Pembayaran aktivasi Anda telah terverifikasi otomatis oleh server.
                        Semoga <b>DOiTWiFi</b> membawa berkah dan kelancaran usaha Wi-Fi Anda.
                    </p>
                    <button type="button" class="btn success" id="btn-goto-wizard">
                        🚀 Lanjut ke Konfigurasi Sistem →
                    </button>
                </div>
            </div>

            <!-- ==================== STEP 2: KONFIGURASI SISTEM ==================== -->
            <div id="panel-wizard" <?= $isPaid ? '' : 'hidden' ?>>
                <div class="alert ok">
                    ☕ <b>Aktivasi terverifikasi!</b> Pembayaran Rp <span id="wiz-paid-amt"><?= number_format($coffeeAmt, 0, ',', '.') ?></span> diterima. Lengkapi akun admin dan pengaturan awal di bawah ini.
                </div>

                <div class="env-grid">
                    <?php foreach ($envChecks as $chk): ?>
                        <div class="env-item <?= $chk['ok'] ? 'ok' : 'bad' ?>">
                            <span><?= $chk['ok'] ? '✅' : '❌' ?></span>
                            <span><?= instEsc($chk['label']) ?></span>
                        </div>
                    <?php endforeach; ?>
                </div>

                <form method="post" action="install.php<?= $isDemo ? '?demo=1' : '' ?>" id="inst-form" autocomplete="off">
                    <input type="hidden" name="csrf" value="<?= instEsc($csrfToken) ?>">
                    <input type="hidden" name="action" value="run_install">

                    <div class="sec-title">1. Akun Administrator Utama</div>
                    <div class="form-grid">
                        <div class="field">
                            <label for="admin_user">Username Admin</label>
                            <input id="admin_user" name="admin_user" type="text" value="<?= instEsc($_POST['admin_user'] ?? 'admin') ?>" required>
                        </div>
                        <div class="field">
                            <label for="admin_pass">Password Admin (min. 6 karakter)</label>
                            <div class="pw-wrap">
                                <input id="admin_pass" name="admin_pass" type="password" placeholder="Buat password kuat" minlength="6" required>
                                <button type="button" class="pw-eye" id="btn-eye-admin" title="Lihat/Sembunyikan">👁️</button>
                            </div>
                            <div class="pw-meter"><i id="pw-bar"></i></div>
                            <span class="pw-hint" id="pw-hint">Gunakan kombinasi huruf &amp; angka</span>
                        </div>
                        <div class="field full">
                            <label for="admin_phone">No. WhatsApp Admin (Opsional)</label>
                            <input id="admin_phone" name="admin_phone" type="tel" value="<?= instEsc($_POST['admin_phone'] ?? '') ?>" placeholder="08xxxxxxxxxx">
                        </div>
                    </div>

                    <div class="sec-title">2. Koneksi Router MikroTik (Opsional — Dapat Diatur Nanti)</div>
                    <div class="form-grid">
                        <div class="field">
                            <label for="mt_host">IP / Host MikroTik</label>
                            <input id="mt_host" name="mt_host" type="text" value="<?= instEsc($_POST['mt_host'] ?? '') ?>" placeholder="Contoh: 192.168.88.1">
                        </div>
                        <div class="field">
                            <label for="mt_port">Port API</label>
                            <input id="mt_port" name="mt_port" type="number" value="<?= instEsc($_POST['mt_port'] ?? '8728') ?>">
                        </div>
                        <div class="field">
                            <label for="mt_user">Username MikroTik</label>
                            <input id="mt_user" name="mt_user" type="text" value="<?= instEsc($_POST['mt_user'] ?? 'admin') ?>">
                        </div>
                        <div class="field">
                            <label for="mt_pass">Password MikroTik</label>
                            <div class="pw-wrap">
                                <input id="mt_pass" name="mt_pass" type="password" value="<?= instEsc($_POST['mt_pass'] ?? '') ?>" placeholder="Password API MikroTik">
                                <button type="button" class="pw-eye" id="btn-eye-mt" title="Lihat/Sembunyikan">👁️</button>
                            </div>
                        </div>
                        <div class="field">
                            <label for="hotspot_dns">Nama Brand (pakai @ untuk 2 warna)</label>
                            <input id="hotspot_dns" name="hotspot_dns" type="text" value="<?= instEsc($_POST['hotspot_dns'] ?? 'DOiT@WiFi') ?>">
                        </div>
                        <div class="field">
                            <label for="mt_dns">DNS Login Hotspot</label>
                            <input id="mt_dns" name="mt_dns" type="text" value="<?= instEsc($_POST['mt_dns'] ?? 'hotspot.local') ?>">
                        </div>
                        <div class="field">
                            <label for="queue_parent">Queue Parent Default</label>
                            <input id="queue_parent" name="queue_parent" type="text" value="<?= instEsc($_POST['queue_parent'] ?? '3.PPPOE-STATIC') ?>">
                        </div>
                        <div class="field">
                            <label for="acs_url">URL Server ACS / GenieACS (Opsional)</label>
                            <input id="acs_url" name="acs_url" type="text" value="<?= instEsc($_POST['acs_url'] ?? '') ?>" placeholder="Contoh: http://192.168.88.2:7557">
                        </div>
                    </div>

                    <label class="check-row">
                        <input type="checkbox" name="seed_profiles" value="1" checked>
                        <span>Sertakan 4 paket contoh hotspot awal (1 HARI, 6 HARI, 13 HARI, 1 BULAN)</span>
                    </label>

                    <button type="submit" class="btn primary" id="btn-run-install">
                        🚀 Inisialisasi &amp; Kunci Sistem Sekarang
                    </button>
                </form>
            </div>
        <?php endif; ?>
    </div>
    <div class="sec-footer">🛡️ Dilindungi Segel Integritas SHA-256 · Instalasi otomatis terkunci setelah selesai</div>
</div>

<script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js"></script>
<script>
(function () {
    'use strict';

    const CFG = {
        amount:    <?= $coffeeAmt ?>,
        qrString:  <?= json_encode($coffeeQr, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>,
        remaining: <?= $coffeeRem ?>,
        isPaid:    <?= $isPaid ? 'true' : 'false' ?>,
        isDone:    <?= $installDone !== null ? 'true' : 'false' ?>,
        demoQuery: <?= json_encode($demoQuery) ?>,
        csrf:      <?= json_encode($csrfToken) ?>
    };

    // Proteksi ringan sisi browser (anti inspect/edit elemen sembarangan)
    document.addEventListener('contextmenu', (e) => { if (!e.target.closest('input,textarea')) e.preventDefault(); });
    document.addEventListener('keydown', (e) => {
        if (e.key === 'F12' || (e.ctrlKey && e.shiftKey && ['I','J','C'].includes(e.key.toUpperCase())) || (e.ctrlKey && e.key.toUpperCase() === 'U')) {
            e.preventDefault();
        }
    });

    if (CFG.isDone) return;

    const $ = (id) => document.getElementById(id);
    let pollTimer = null;
    let cdTimer   = null;

    function rp(n) {
        return 'Rp ' + Math.round(Number(n) || 0).toLocaleString('id-ID');
    }

    function renderQr(str) {
        const box = $('coffee-qr-box');
        if (!box || !str) return;
        box.innerHTML = '';
        if (typeof window.QRCode === 'function') {
            new window.QRCode(box, {
                text: str,
                width: 230,
                height: 230,
                colorDark: '#000000',
                colorLight: '#ffffff',
                correctLevel: window.QRCode.CorrectLevel.M
            });
        } else {
            const img = document.createElement('img');
            img.src = 'https://api.qrserver.com/v1/create-qr-code/?size=230x230&data=' + encodeURIComponent(str);
            img.width = 230;
            img.height = 230;
            box.appendChild(img);
        }
    }

    function updateTimer() {
        const el = $('coffee-timer');
        if (!el) return;
        if (CFG.remaining <= 0) {
            el.textContent = 'Kedaluwarsa';
            return;
        }
        const m = String(Math.floor(CFG.remaining / 60)).padStart(2, '0');
        const s = String(CFG.remaining % 60).padStart(2, '0');
        el.textContent = `${m}:${s}`;
        CFG.remaining--;
    }

    function showThanksScreen(amount) {
        clearInterval(pollTimer);
        clearInterval(cdTimer);
        CFG.isPaid = true;

        $('panel-coffee').hidden = true;
        $('panel-thanks').hidden = false;
        $('thanks-paid-chip').textContent = `✅ Terbayar · ${rp(amount)}`;
        if ($('wiz-paid-amt')) $('wiz-paid-amt').textContent = Math.round(Number(amount) || 0).toLocaleString('id-ID');

        const s1 = $('st-1');
        const s2 = $('st-2');
        if (s1) { s1.classList.remove('active'); s1.classList.add('done'); s1.querySelector('.s-num').textContent = '✓'; }
        if (s2) { s2.classList.add('active'); }
    }

    function startCoffeeTimers() {
        clearInterval(cdTimer);
        clearInterval(pollTimer);
        if (CFG.isPaid || !CFG.qrString || CFG.amount <= 0) return;
        const stText = $('coffee-status-text');
        if (stText && !$('coffee-timer')) {
            stText.innerHTML = 'Menunggu pembayaran · Sisa <b id="coffee-timer">--:--</b>';
        }
        updateTimer();
        cdTimer   = setInterval(updateTimer, 1000);
        pollTimer = setInterval(() => checkPayment(false), 4000);
    }

    async function checkPayment(manual = false) {
        if (CFG.isPaid) return;
        if (!CFG.qrString || CFG.amount <= 0) {
            if (manual && $('coffee-status-text')) {
                $('coffee-status-text').textContent = 'QRIS belum termuat — klik 🔄 Nominal Baru';
            }
            return;
        }
        const stText = $('coffee-status-text');
        if (manual && stText) stText.textContent = 'Memeriksa mutasi QRIS...';
        try {
            const res  = await fetch(`install.php?action=check_coffee${CFG.demoQuery}`, { cache: 'no-store' });
            const data = await res.json();
            if (data && data.paid) {
                showThanksScreen(data.amount || CFG.amount);
                return;
            }
            if (manual && stText) {
                const msg = (data && data.error) ? data.error : 'Belum terdeteksi';
                stText.textContent = '';
                stText.append(document.createTextNode(`${msg} · Sisa `));
                const b = document.createElement('b');
                b.id = 'coffee-timer';
                b.textContent = '--:--';
                stText.append(b);
                updateTimer();
            }
        } catch {
            if (manual && stText) {
                stText.innerHTML = 'Gagal cek koneksi · Sisa <b id="coffee-timer">--:--</b>';
            }
        }
    }

    $('btn-goto-wizard')?.addEventListener('click', () => {
        $('panel-thanks').hidden = true;
        $('panel-wizard').hidden = false;
        $('admin_pass')?.focus();
    });

    $('btn-copy-amt')?.addEventListener('click', async () => {
        try {
            await navigator.clipboard.writeText(String(CFG.amount));
            $('btn-copy-amt').textContent = '✅ Nominal Disalin';
            setTimeout(() => { $('btn-copy-amt').textContent = '📋 Salin Nominal'; }, 1800);
        } catch { /* ignore */ }
    });

    $('btn-check-now')?.addEventListener('click', () => checkPayment(true));

    $('btn-new-amt')?.addEventListener('click', async () => {
        const btn = $('btn-new-amt');
        if (btn) btn.disabled = true;
        try {
            const res  = await fetch(`install.php?action=refresh_coffee${CFG.demoQuery}`, {
                cache: 'no-store',
                headers: { 'X-CSRF-Token': CFG.csrf }
            });
            const data = await res.json();
            if (data && data.ok && data.qr_string) {
                CFG.amount    = data.amount;
                CFG.qrString  = data.qr_string;
                CFG.remaining = Math.max(60, (data.expires_at || 0) - Math.floor(Date.now() / 1000));
                $('coffee-amount-text').textContent = rp(CFG.amount);
                if (data.merchant_name && $('coffee-merchant-text')) {
                    $('coffee-merchant-text').textContent = (data.provider || 'QRIS') + ' · ' + data.merchant_name;
                }
                const errBanner = $('coffee-fetch-err');
                if (errBanner) errBanner.hidden = true;
                renderQr(CFG.qrString);
                startCoffeeTimers();
            } else if ($('coffee-status-text')) {
                $('coffee-status-text').textContent = (data && data.message) ? data.message : 'Gagal memuat QRIS dari server pusat';
            }
        } catch {
            if ($('coffee-status-text')) {
                $('coffee-status-text').textContent = 'Gagal terhubung ke server pusat';
            }
        } finally {
            if (btn) btn.disabled = false;
        }
    });

    $('btn-demo-paid')?.addEventListener('click', async () => {
        const res  = await fetch(`install.php?action=demo_simulate_paid${CFG.demoQuery}`, {
            cache: 'no-store',
            headers: { 'X-CSRF-Token': CFG.csrf }
        });
        const data = await res.json();
        if (data && data.paid) {
            showThanksScreen(data.amount || CFG.amount);
        }
    });

    // Toggle lihat/sembunyikan password + indikator kekuatan password
    const bindEye = (btnId, inpId) => {
        $(btnId)?.addEventListener('click', () => {
            const inp = $(inpId);
            if (!inp) return;
            inp.type = inp.type === 'password' ? 'text' : 'password';
        });
    };
    bindEye('btn-eye-admin', 'admin_pass');
    bindEye('btn-eye-mt', 'mt_pass');

    $('admin_pass')?.addEventListener('input', (e) => {
        const v = String(e.target.value || '');
        const bar = $('pw-bar');
        const hint = $('pw-hint');
        if (!bar || !hint) return;
        let score = 0;
        if (v.length >= 6) score++;
        if (v.length >= 10) score++;
        if (/[A-Z]/.test(v) && /[a-z]/.test(v)) score++;
        if (/\d/.test(v)) score++;
        if (/[^A-Za-z0-9]/.test(v)) score++;
        const widths = ['0%', '25%', '50%', '75%', '90%', '100%'];
        const colors = ['#64748b', '#ef4444', '#f59e0b', '#3b82f6', '#22c55e', '#16a34a'];
        const labels = ['Gunakan kombinasi huruf & angka', 'Terlalu lemah', 'Cukup — tambahkan angka/simbol', 'Bagus', 'Kuat', 'Sangat Kuat'];
        bar.style.width = widths[score];
        bar.style.background = colors[score];
        hint.textContent = labels[score];
        hint.style.color = colors[score];
    });

    $('inst-form')?.addEventListener('submit', () => {
        const btn = $('btn-run-install');
        if (btn) {
            btn.disabled = true;
            btn.textContent = '⏳ Menginisialisasi & Mengunci Sistem...';
        }
    });

    if (!CFG.isPaid && CFG.qrString && CFG.amount > 0) {
        renderQr(CFG.qrString);
        startCoffeeTimers();
    }
})();
</script>
</body>
</html>
