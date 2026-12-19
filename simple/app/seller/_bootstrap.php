<?php
/**
 * _bootstrap.php — Shared bootstrap, auth guard, DB helpers & schema
 * untuk seluruh halaman di simple/app/seller/.
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/connect.php';

session_ensure();

if (empty($_SESSION['seller_panel_csrf'])) {
    $_SESSION['seller_panel_csrf'] = bin2hex(random_bytes(32));
}

function sellerBaseUrl(): string
{
    return defined('BASE_URL') ? rtrim((string) BASE_URL, '/') : '';
}

function sellerEsc(string|int|float|null $val): string
{
    return htmlspecialchars((string) ($val ?? ''), ENT_QUOTES, 'UTF-8');
}

function sellerCsrfToken(): string
{
    return (string) ($_SESSION['seller_panel_csrf'] ?? '');
}

function sellerVerifyCsrf(string $sent): bool
{
    $tok = sellerCsrfToken();
    return $tok !== '' && $sent !== '' && hash_equals($tok, $sent);
}

function sellerJsonOut(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/**
 * Pastikan tabel log voucher seller tersedia di storage/app.sqlite.
 */
function sellerEnsureSchema(PDO $pdo): void
{
    try {
        $pdo->exec("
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

        $pdo->exec("
            CREATE INDEX IF NOT EXISTS idx_svl_user_created
            ON seller_voucher_logs(user_id, created_at DESC)
        ");

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS topup_logs (
                id            INTEGER PRIMARY KEY AUTOINCREMENT,
                user_id       INTEGER NOT NULL,
                seller_name   TEXT NOT NULL DEFAULT '',
                amount        INTEGER NOT NULL DEFAULT 0,
                balance_after INTEGER NOT NULL DEFAULT 0,
                message       TEXT NOT NULL DEFAULT '',
                is_read       INTEGER NOT NULL DEFAULT 0,
                created_at    DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
            )
        ");

        $pdo->exec("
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

        $pdo->exec("
            CREATE INDEX IF NOT EXISTS idx_sbl_user_created
            ON seller_billing_logs(user_id, created_at DESC)
        ");
    } catch (Throwable $e) {
        error_log('sellerEnsureSchema: ' . $e->getMessage());
    }
}

/**
 * Guard login untuk halaman HTML maupun endpoint JSON.
 * Mengizinkan role 'seller' maupun 'admin'.
 *
 * @return array<string, mixed> Data user aktif dari tabel users
 */
function sellerRequireAuth(bool $asJson = false): array
{
    $username = trim((string) ($_SESSION['username'] ?? $_SESSION['sell'] ?? ''));
    $role     = (string) ($_SESSION['role'] ?? '');

    if ($username === '' || !in_array($role, ['seller', 'admin'], true)) {
        if ($asJson) {
            sellerJsonOut(['ok' => false, 'message' => 'Sesi login berakhir. Silakan login kembali.'], 401);
        }
        header('Location: ' . URL_LOGIN);
        exit;
    }

    $pdo = db();
    sellerEnsureSchema($pdo);

    $userId = (int) ($_SESSION['user_id'] ?? 0);
    $user   = null;

    if ($userId > 0) {
        $st = $pdo->prepare('SELECT id, username, role, phone, telegram, chat_id, balance, is_active, created_at FROM users WHERE id = :id LIMIT 1');
        $st->execute([':id' => $userId]);
        $user = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    if ($user === null) {
        $st = $pdo->prepare('SELECT id, username, role, phone, telegram, chat_id, balance, is_active, created_at FROM users WHERE username = :u LIMIT 1');
        $st->execute([':u' => $username]);
        $user = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    if ($user === null || (int) ($user['is_active'] ?? 0) !== 1) {
        if ($asJson) {
            sellerJsonOut(['ok' => false, 'message' => 'Akun seller tidak aktif atau tidak ditemukan.'], 403);
        }
        header('Location: ' . URL_LOGIN . '?error=1');
        exit;
    }

    $_SESSION['user_id']  = (int) $user['id'];
    $_SESSION['username'] = (string) $user['username'];
    $_SESSION['sell']     = (string) $user['username'];
    $_SESSION['role']     = (string) $user['role'];

    return $user;
}

/**
 * Ambil daftar paket hotspot dari tabel profiles.
 */
function sellerGetPackages(PDO $pdo): array
{
    try {
        $rows = $pdo->query(
            "SELECT id, legacy_id, type, name, profile, validity, amount, margin,
                    quantity, length, limit_bytes, comment_prefix
             FROM profiles
             WHERE LOWER(COALESCE(type, 'hotspot')) = 'hotspot'
             ORDER BY amount ASC, name ASC"
        )->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        error_log('sellerGetPackages: ' . $e->getMessage());
        $rows = [];
    }

    return array_map(static function (array $r): array {
        $amount = max(0, (int) ($r['amount'] ?? 0));
        $margin = max(0, (int) ($r['margin'] ?? 0));
        $cost   = $margin > 0 ? $margin : $amount;
        $profit = max(0, $amount - $cost);
        $len    = (int) ($r['length'] ?? 6);
        if ($len < 4 || $len > 12) {
            $len = 6;
        }

        return [
            'id'             => (int) ($r['id'] ?? 0),
            'name'           => (string) ($r['name'] ?? $r['profile'] ?? '-'),
            'profile'        => (string) ($r['profile'] ?? $r['name'] ?? 'default'),
            'validity'       => (string) ($r['validity'] ?? ''),
            'amount'         => $amount,
            'cost'           => $cost,
            'profit'         => $profit,
            'limit_bytes'    => max(0, (int) ($r['limit_bytes'] ?? 0)),
            'length'         => $len,
            'comment_prefix' => trim((string) ($r['comment_prefix'] ?? '')),
        ];
    }, $rows);
}

/**
 * Statistik penjualan & profit seller (hari ini, bulan ini, 7 hari terakhir).
 */
function sellerGetStats(PDO $pdo, int $userId): array
{
    $today = date('Y-m-d');
    $month = date('Y-m');

    $stToday = $pdo->prepare(
        "SELECT COUNT(*) AS cnt,
                COALESCE(SUM(sell_price), 0) AS omset,
                COALESCE(SUM(cost_price), 0) AS modal,
                COALESCE(SUM(profit), 0) AS profit
         FROM seller_voucher_logs
         WHERE user_id = :uid AND substr(created_at, 1, 10) = :d"
    );
    $stToday->execute([':uid' => $userId, ':d' => $today]);
    $t = $stToday->fetch(PDO::FETCH_ASSOC) ?: [];

    $stMonth = $pdo->prepare(
        "SELECT COUNT(*) AS cnt,
                COALESCE(SUM(sell_price), 0) AS omset,
                COALESCE(SUM(cost_price), 0) AS modal,
                COALESCE(SUM(profit), 0) AS profit
         FROM seller_voucher_logs
         WHERE user_id = :uid AND substr(created_at, 1, 7) = :m"
    );
    $stMonth->execute([':uid' => $userId, ':m' => $month]);
    $m = $stMonth->fetch(PDO::FETCH_ASSOC) ?: [];

    // Grafik 7 hari terakhir
    $chartLabels = [];
    $chartOmset  = [];
    $chartProfit = [];
    $byDate      = [];

    $startDay = date('Y-m-d', strtotime('-6 days'));
    $stChart  = $pdo->prepare(
        "SELECT substr(created_at, 1, 10) AS dt,
                COALESCE(SUM(sell_price), 0) AS omset,
                COALESCE(SUM(profit), 0) AS profit
         FROM seller_voucher_logs
         WHERE user_id = :uid AND substr(created_at, 1, 10) >= :s
         GROUP BY dt"
    );
    $stChart->execute([':uid' => $userId, ':s' => $startDay]);
    foreach ($stChart->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $byDate[$row['dt']] = $row;
    }

    for ($i = 6; $i >= 0; $i--) {
        $dKey = date('Y-m-d', strtotime("-{$i} days"));
        $chartLabels[] = date('d M', strtotime($dKey));
        $chartOmset[]  = (int) ($byDate[$dKey]['omset'] ?? 0);
        $chartProfit[] = (int) ($byDate[$dKey]['profit'] ?? 0);
    }

    return [
        'today_count'  => (int) ($t['cnt'] ?? 0),
        'today_omset'  => (int) ($t['omset'] ?? 0),
        'today_modal'  => (int) ($t['modal'] ?? 0),
        'today_profit' => (int) ($t['profit'] ?? 0),
        'month_count'  => (int) ($m['cnt'] ?? 0),
        'month_omset'  => (int) ($m['omset'] ?? 0),
        'month_modal'  => (int) ($m['modal'] ?? 0),
        'month_profit' => (int) ($m['profit'] ?? 0),
        'chart_labels' => $chartLabels,
        'chart_omset'  => $chartOmset,
        'chart_profit' => $chartProfit,
    ];
}

/**
 * Riwayat voucher terbaru milik seller.
 */
function sellerGetRecentVouchers(PDO $pdo, int $userId, int $limit = 40): array
{
    $st = $pdo->prepare(
        "SELECT id, profile_name, profile_code, voucher_code, sell_price, cost_price,
                profit, balance_before, balance_after, limit_bytes, validity, created_at
         FROM seller_voucher_logs
         WHERE user_id = :uid
         ORDER BY id DESC
         LIMIT :lim"
    );
    $st->bindValue(':uid', $userId, PDO::PARAM_INT);
    $st->bindValue(':lim', $limit, PDO::PARAM_INT);
    $st->execute();
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

/**
 * Riwayat top up & notifikasi belum dibaca milik seller.
 */
function sellerGetTopupLogs(PDO $pdo, int $userId, int $limit = 20): array
{
    try {
        $st = $pdo->prepare(
            "SELECT id, amount, balance_after, message, is_read, created_at
             FROM topup_logs
             WHERE user_id = :uid
             ORDER BY id DESC
             LIMIT :lim"
        );
        $st->bindValue(':uid', $userId, PDO::PARAM_INT);
        $st->bindValue(':lim', $limit, PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

/**
 * Riwayat pembayaran tagihan bulanan milik seller (potong saldo).
 */
function sellerGetRecentBillings(PDO $pdo, int $userId, int $limit = 30): array
{
    try {
        $st = $pdo->prepare(
            "SELECT id, receipt_no, seller_name, queue_id, customer_name, customer_id,
                    target_ip, phone, amount, due_date_old, due_date_new,
                    balance_before, balance_after, invoice_url, invoice_pdf, created_at
             FROM seller_billing_logs
             WHERE user_id = :uid
             ORDER BY id DESC
             LIMIT :lim"
        );
        $st->bindValue(':uid', $userId, PDO::PARAM_INT);
        $st->bindValue(':lim', $limit, PDO::PARAM_INT);
        $st->execute();
        return $st->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        return [];
    }
}

function sellerCleanCustomerName(string $rawName): string
{
    $name = preg_replace('/@?(?:kwhotspot(?:\.net)?|kwmedia(?:\.id)?)/i', '', $rawName) ?? $rawName;
    $name = trim($name);
    return $name !== '' ? $name : trim($rawName);
}

function sellerIpSuffix(string $ip): string
{
    if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        return '';
    }
    $parts = explode('.', $ip);
    $last  = (int) end($parts);
    return str_pad((string) $last, 3, '0', STR_PAD_LEFT);
}

/**
 * Pecah HOTSPOT_DNS (mis. "KWH@otspot" atau "DOiT@WiFi") memakai '@' sebagai pemisah 2 warna tersembunyi.
 *
 * @return array{dn: string, ns: string, plain: string, raw: string}
 */
function sellerBrandParts(): array
{
    $raw = (defined('HOTSPOT_DNS') && trim((string) HOTSPOT_DNS) !== '')
        ? trim((string) HOTSPOT_DNS)
        : 'KWH@otspot';

    $dn = $raw;
    $ns = '';
    if (str_contains($raw, '@')) {
        [$a, $b] = array_map('trim', explode('@', $raw, 2));
        $dn = $a !== '' ? $a : 'DOiT';
        $ns = $b;
    } elseif (str_contains($raw, ' ')) {
        [$a, $b] = array_map('trim', explode(' ', $raw, 2));
        $dn = $a !== '' ? $a : $raw;
        $ns = $b !== '' ? (' ' . $b) : '';
    } elseif (str_contains($raw, '.')) {
        [$a, $b] = array_map('trim', explode('.', $raw, 2));
        $dn = $a !== '' ? $a : $raw;
        $ns = $b !== '' ? ('.' . $b) : '';
    } elseif (strlen($raw) > 3) {
        $dn = substr($raw, 0, 3);
        $ns = substr($raw, 3);
    }

    $plain = trim($dn . $ns);
    if ($plain === '') {
        $dn    = 'KWH';
        $ns    = 'otspot';
        $plain = 'KWHotspot';
    }

    return [
        'dn'    => $dn,
        'ns'    => $ns,
        'plain' => $plain,
        'raw'   => $raw,
    ];
}

function sellerBrandName(): string
{
    return sellerBrandParts()['plain'];
}

/**
 * Muat konfigurasi Tema & Tag Voucher Hotspot dari pengaturan terpusat invoice.php.
 *
 * @return array<string, mixed>
 */
function sellerVoucherTemplateConfig(): array
{
    if (!function_exists('invoiceLoadTemplateSettings') || !function_exists('invoiceThemePresets')) {
        if (!defined('INVOICE_LIB_ONLY')) {
            define('INVOICE_LIB_ONLY', true);
        }
        $invFile = __DIR__ . '/../admin/income/invoice.php';
        if (is_file($invFile)) {
            require_once $invFile;
        }
    }

    $tpl     = function_exists('invoiceLoadTemplateSettings') ? invoiceLoadTemplateSettings() : [];
    $presets = function_exists('invoiceThemePresets') ? invoiceThemePresets() : [];
    $key     = (string) ($tpl['vc_theme'] ?? 'navy');
    $theme   = $presets[$key] ?? ($presets['navy'] ?? [
        'hd_bg'         => 'linear-gradient(135deg, #0f172a 0%, #1e293b 100%)',
        'hd_text'       => '#ffffff',
        'hd_sub'        => '#cbd5e1',
        'brand_accent'  => '#ef4444',
        'paid_color'    => '#16a34a',
        'paid_soft'     => '#f0fdf4',
        'vc_accent'     => '#0f172a',
        'vc_soft'       => '#f1f5f9',
        'pdf_hd'        => '0.06 0.11 0.22',
        'pdf_hd_light'  => false,
        'pdf_paid'      => '0.09 0.64 0.29',
        'pdf_vc_accent' => '0.06 0.11 0.22',
        'pdf_vc_soft'   => '0.95 0.96 0.98',
    ]);

    return [
        'theme_key'      => $key,
        'theme'          => $theme,
        'subtitle'       => (string) ($tpl['vc_subtitle'] ?? 'Voucher Wi-Fi Hotspot'),
        'code_label'     => (string) ($tpl['vc_code_label'] ?? 'Kode Voucher'),
        'footer_tip'     => (string) ($tpl['vc_footer_tip'] ?? 'Login Hotspot: {dns}'),
        'thermal_footer' => (string) ($tpl['vc_thermal_footer'] ?? 'Terima kasih · Selamat berselancar'),
    ];
}

function sellerHotspotDns(): string
{
    if (defined('MT_DNS') && trim((string) MT_DNS) !== '') {
        $host = preg_replace('#^https?://#i', '', trim((string) MT_DNS)) ?? trim((string) MT_DNS);
        $host = rtrim(trim($host), '/');
        if ($host !== '') {
            return $host;
        }
    }
    return 'hotspot.local';
}

function sellerFmtBytes(int|float $bytes): string
{
    $b = max(0.0, (float) $bytes);
    if ($b >= 1073741824) {
        return number_format($b / 1073741824, 2, ',', '.') . ' GB';
    }
    if ($b >= 1048576) {
        return number_format($b / 1048576, 1, ',', '.') . ' MB';
    }
    if ($b >= 1024) {
        return number_format($b / 1024, 0, ',', '.') . ' KB';
    }
    return (int) $b . ' B';
}

function sellerIpInCidr(string $ip, string $cidr): bool
{
    if (!str_contains($cidr, '/')) {
        return false;
    }
    [$net, $maskBits] = explode('/', $cidr, 2);
    $ipLong  = ip2long($ip);
    $netLong = ip2long($net);
    $bits    = (int) $maskBits;
    if ($ipLong === false || $netLong === false || $bits < 0 || $bits > 32) {
        return false;
    }
    $mask = $bits === 0 ? 0 : (~((1 << (32 - $bits)) - 1));
    return ($ipLong & $mask) === ($netLong & $mask);
}

function sellerNormalizeSortDate(string $raw): string
{
    $s = trim($raw);
    if ($s === '' || $s === '-') {
        return '0000-00-00 00:00:00';
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}:\d{2}$/', $s)) {
        return $s;
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}$/', $s)) {
        return $s . ':00';
    }
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $s)) {
        return $s . ' 00:00:00';
    }
    $ts = strtotime($s);
    return $ts !== false ? date('Y-m-d H:i:s', $ts) : '0000-00-00 00:00:00';
}

/**
 * Ambil riwayat voucher live dari MikroTik untuk seller aktif (mis. root, pnote, dst.):
 *  1. /ip/hotspot/user (comment: vc-...|seller|harga|tgl) -> Belum Terpakai
 *  2. /system/script (name: tgl-|-jam-|-kode-|-modal-|-ip-|-mac-|-val-|-prof-|-vc-...|seller|harga|tgl)
 *     a. Masih ada di /ip/hotspot/user -> Aktif (atau Online jika ada di /ip/hotspot/active)
 *     b. Hanya ada di /system/script   -> Tidak Aktif
 * Dilengkapi detail: profil, seller, uptime, generate, exp, login pertama (server+IP),
 * MAC address, perangkat (DHCP lease / ARP), kuota/trafik, dan lokasi (/ip/hotspot/host server).
 *
 * @return array{ok: bool, source: string, error: ?string, counts: array<string, int>, vouchers: array<int, array<string, mixed>>}
 */
function sellerFetchMikrotikVouchers(PDO $pdo, string $sellerName): array
{
    $routerApiFile = __DIR__ . '/../../includes/routeros_api.class.php';
    if (!class_exists('RouterosAPI') && is_file($routerApiFile)) {
        require_once $routerApiFile;
    }

    $host = (defined('ROUTER_HOST') && trim((string) ROUTER_HOST) !== '')
        ? trim((string) ROUTER_HOST)
        : trim((string) ($_SESSION['router_ip'] ?? ''));
    $user = (defined('ROUTER_USER') && (string) ROUTER_USER !== '')
        ? (string) ROUTER_USER
        : (string) ($_SESSION['router_user'] ?? '');
    $pass = (defined('ROUTER_PASS') && (string) ROUTER_PASS !== '')
        ? (string) ROUTER_PASS
        : (string) ($_SESSION['router_pass'] ?? '');
    $port = (defined('ROUTER_PORT') && (int) ROUTER_PORT > 0)
        ? (int) ROUTER_PORT
        : (int) ($_SESSION['router_port'] ?? 8728);

    if ($host === '' || $user === '' || $pass === '') {
        return [
            'ok'       => false,
            'source'   => 'mikrotik',
            'error'    => 'Konfigurasi MikroTik belum lengkap.',
            'counts'   => ['all' => 0, 'belum_terpakai' => 0, 'aktif' => 0, 'tidak_aktif' => 0],
            'vouchers' => [],
        ];
    }

    // Peta profil DB untuk fallback harga jual, modal, dan label
    $profileDb = [];
    foreach (sellerGetPackages($pdo) as $pkg) {
        $pKey = trim((string) ($pkg['profile'] ?? ''));
        if ($pKey !== '') {
            $profileDb[strtolower($pKey)] = $pkg;
        }
    }

    $api           = new RouterosAPI();
    $api->debug    = false;
    $api->port     = $port > 0 ? $port : 8728;
    $api->timeout  = 6;
    $api->attempts = 1;

    if (!$api->connect($host, $user, $pass)) {
        $detail = $api->error_str ? (' — ' . $api->error_str) : '';
        return [
            'ok'       => false,
            'source'   => 'mikrotik',
            'error'    => "Gagal terhubung ke MikroTik ({$host}:{$api->port}){$detail}",
            'counts'   => ['all' => 0, 'belum_terpakai' => 0, 'aktif' => 0, 'tidak_aktif' => 0],
            'vouchers' => [],
        ];
    }

    try {
        $rawUsers   = $api->comm('/ip/hotspot/user/print', [
            '.proplist' => '.id,name,profile,mac-address,uptime,bytes-in,bytes-out,limit-uptime,limit-bytes-total,disabled,comment',
        ]) ?: [];
        $rawScripts = $api->comm('/system/script/print', [
            '.proplist' => 'name,owner,source,comment',
        ]) ?: [];
        $rawActive  = $api->comm('/ip/hotspot/active/print', [
            '.proplist' => 'user,address,mac-address,uptime,server',
        ]) ?: [];
        $rawHosts   = $api->comm('/ip/hotspot/host/print', [
            '.proplist' => 'mac-address,address,to-address,server',
        ]) ?: [];
        $rawLeases  = $api->comm('/ip/dhcp-server/lease/print', [
            '.proplist' => 'mac-address,active-mac-address,host-name,address,comment',
        ]) ?: [];
        $rawArp     = $api->comm('/ip/arp/print', [
            '.proplist' => 'address,mac-address,interface,comment',
        ]) ?: [];
        $rawAddrs   = $api->comm('/ip/address/print', [
            '.proplist' => 'address,network,interface,disabled',
        ]) ?: [];
        $rawHsSrv   = $api->comm('/ip/hotspot/print', [
            '.proplist' => 'name,interface,disabled',
        ]) ?: [];
    } finally {
        $api->disconnect();
    }

    // 1. Index Hotspot User
    $usersByCode = [];
    if (is_array($rawUsers)) {
        foreach ($rawUsers as $u) {
            $nm = trim((string) ($u['name'] ?? ''));
            if ($nm !== '') {
                $usersByCode[$nm] = $u;
            }
        }
    }

    // 2. Index Hotspot Active
    $activeByUser = [];
    if (is_array($rawActive)) {
        foreach ($rawActive as $a) {
            $un = trim((string) ($a['user'] ?? ''));
            if ($un !== '') {
                $activeByUser[$un] = $a;
            }
        }
    }

    // 3. Index Hotspot Host (Lokasi Server)
    $hostByMac = [];
    $hostByIp  = [];
    if (is_array($rawHosts)) {
        foreach ($rawHosts as $h) {
            $srv = trim((string) ($h['server'] ?? ''));
            if ($srv === '') {
                continue;
            }
            $m = strtoupper(trim((string) ($h['mac-address'] ?? '')));
            if ($m !== '' && $m !== '00:00:00:00:00:00') {
                $hostByMac[$m] = $srv;
            }
            foreach (['address', 'to-address'] as $ipK) {
                $ipV = trim((string) ($h[$ipK] ?? ''));
                if ($ipV !== '') {
                    $hostByIp[$ipV] = $srv;
                }
            }
        }
    }

    // 4. Index Perangkat dari DHCP Lease & ARP
    $deviceByMac = [];
    $deviceByIp  = [];
    if (is_array($rawLeases)) {
        foreach ($rawLeases as $l) {
            $label = trim((string) ($l['host-name'] ?? ''));
            if ($label === '') {
                $label = trim((string) ($l['comment'] ?? ''));
            }
            if ($label === '') {
                continue;
            }
            foreach (['mac-address', 'active-mac-address'] as $mk) {
                $m = strtoupper(trim((string) ($l[$mk] ?? '')));
                if ($m !== '' && $m !== '00:00:00:00:00:00' && !isset($deviceByMac[$m])) {
                    $deviceByMac[$m] = $label;
                }
            }
            $ipV = trim((string) ($l['address'] ?? ''));
            if ($ipV !== '' && !isset($deviceByIp[$ipV])) {
                $deviceByIp[$ipV] = $label;
            }
        }
    }
    if (is_array($rawArp)) {
        foreach ($rawArp as $arp) {
            $cmt = trim((string) ($arp['comment'] ?? ''));
            $ifc = trim((string) ($arp['interface'] ?? ''));
            $lbl = $cmt !== '' ? $cmt : ($ifc !== '' ? 'ARP · ' . $ifc : '');
            if ($lbl === '') {
                continue;
            }
            $m   = strtoupper(trim((string) ($arp['mac-address'] ?? '')));
            $ipV = trim((string) ($arp['address'] ?? ''));
            if ($m !== '' && $m !== '00:00:00:00:00:00' && !isset($deviceByMac[$m])) {
                $deviceByMac[$m] = $lbl;
            }
            if ($ipV !== '' && !isset($deviceByIp[$ipV])) {
                $deviceByIp[$ipV] = $lbl;
            }
        }
    }

    // 5. Index IP Subnet -> Interface -> Hotspot Server (untuk Login Pertama)
    $hsByInterface = [];
    if (is_array($rawHsSrv)) {
        foreach ($rawHsSrv as $hs) {
            $ifc = trim((string) ($hs['interface'] ?? ''));
            $sn  = trim((string) ($hs['name'] ?? ''));
            if ($ifc !== '' && $sn !== '' && !isset($hsByInterface[$ifc])) {
                $hsByInterface[$ifc] = $sn;
            }
        }
    }

    $ipSubnets = [];
    if (is_array($rawAddrs)) {
        foreach ($rawAddrs as $ad) {
            if (($ad['disabled'] ?? 'false') === 'true') {
                continue;
            }
            $cidr = trim((string) ($ad['address'] ?? ''));
            $ifc  = trim((string) ($ad['interface'] ?? ''));
            if ($cidr === '' || !str_contains($cidr, '/') || $ifc === '') {
                continue;
            }
            $prefixLen   = (int) explode('/', $cidr, 2)[1];
            $ipSubnets[] = [
                'cidr'   => $cidr,
                'prefix' => $prefixLen,
                'iface'  => $ifc,
                'server' => $hsByInterface[$ifc] ?? $ifc,
            ];
        }
        usort($ipSubnets, static fn(array $a, array $b): int => $b['prefix'] <=> $a['prefix']);
    }

    $resolveServerByIp = static function (string $ip) use ($ipSubnets): string {
        $ip = trim($ip);
        if ($ip === '') {
            return '';
        }
        foreach ($ipSubnets as $sub) {
            if (sellerIpInCidr($ip, $sub['cidr'])) {
                return $sub['server'];
            }
        }
        return '';
    };

    $calcQuota = static function (?array $u, ?array $pkg): string {
        if ($u !== null) {
            $used  = (float) ($u['bytes-in'] ?? 0) + (float) ($u['bytes-out'] ?? 0);
            $limit = (float) ($u['limit-bytes-total'] ?? 0);
            if ($limit > 0) {
                return sellerFmtBytes($used) . ' / ' . sellerFmtBytes($limit);
            }
            if ($used > 0) {
                return sellerFmtBytes($used) . ' / Unlimited';
            }
            if ($pkg !== null && (int) ($pkg['limit_bytes'] ?? 0) > 0) {
                return '0 B / ' . (int) $pkg['limit_bytes'] . ',00 GB';
            }
            return 'Unlimited';
        }
        if ($pkg !== null && (int) ($pkg['limit_bytes'] ?? 0) > 0) {
            return (int) $pkg['limit_bytes'] . ' GB';
        }
        return '-';
    };

    $sellerTarget = strtolower(trim($sellerName));
    $itemsByCode  = [];

    // -------------------------------------------------------------------------
    // SUMBER 2: /system/script (voucher yang sudah pernah login)
    // Format: 2025-10-06-|-17:00:54-|-1D5C-|-1500-|-10.10.8.242-|-B4:9D:02:E2:62:61-|-1d-|-1-HARI-|-vc-apk|root|2000|2025-10-06
    // -------------------------------------------------------------------------
    if (is_array($rawScripts)) {
        foreach ($rawScripts as $scr) {
            $sname = trim((string) ($scr['name'] ?? ''));
            if (!str_contains($sname, '-|-')) {
                continue;
            }
            $parts = explode('-|-', $sname);
            if (count($parts) < 9) {
                continue;
            }

            $loginDate = trim((string) ($parts[0] ?? ''));
            $loginTime = trim((string) ($parts[1] ?? ''));
            $code      = trim((string) ($parts[2] ?? ''));
            $costPrice = (int) preg_replace('/\D+/', '', (string) ($parts[3] ?? '0'));
            $firstIp   = trim((string) ($parts[4] ?? ''));
            $scriptMac = strtoupper(trim((string) ($parts[5] ?? '')));
            $validity  = trim((string) ($parts[6] ?? ''));
            $profile   = trim((string) ($parts[7] ?? ''));
            $origCmt   = trim((string) ($parts[8] ?? ''));

            if ($code === '' || !str_contains($origCmt, '|')) {
                continue;
            }

            $cParts  = array_map('trim', explode('|', $origCmt));
            $cSeller = trim((string) ($cParts[1] ?? ''));
            if (strtolower($cSeller) !== $sellerTarget) {
                continue;
            }

            $cSellPrice = (int) preg_replace('/\D+/', '', (string) ($cParts[2] ?? '0'));
            $cGenDate   = trim((string) ($cParts[3] ?? ''));

            $uRaw    = $usersByCode[$code] ?? null;
            $uRawCmt = trim((string) ($uRaw['comment'] ?? ''));
            $uRawPre = strtolower(substr($uRawCmt, 0, 2));
            // Jika user di /ip/hotspot/user masih ber-comment vc-/up- (kode sama dibuat ulang & belum dipakai),
            // maka entri script lama ini dianggap Tidak Aktif agar tidak menimpa voucher baru yang Belum Terpakai.
            $uIsUnusedReissue = ($uRaw !== null && str_contains($uRawCmt, '|') && ($uRawPre === 'vc' || $uRawPre === 'up'));
            $u       = $uIsUnusedReissue ? null : $uRaw;
            $act     = $u !== null ? ($activeByUser[$code] ?? null) : null;
            $profUse = ($u !== null && trim((string) ($u['profile'] ?? '')) !== '')
                ? trim((string) $u['profile'])
                : ($profile !== '' ? $profile : 'default');
            $pkg     = $profileDb[strtolower($profUse)] ?? null;

            $sellPrice = $cSellPrice > 0 ? $cSellPrice : (int) ($pkg['amount'] ?? 0);
            $costUse   = $costPrice > 0 ? $costPrice : (int) ($pkg['cost'] ?? $sellPrice);
            $profit    = max(0, $sellPrice - $costUse);

            // Tentukan status: a) ada di /ip/hotspot/user => Aktif (Online jika aktif sesi), b) hanya di script => Tidak Aktif
            if ($u !== null) {
                $uCmt    = trim((string) ($u['comment'] ?? ''));
                $isDis   = ($u['disabled'] ?? 'false') === 'true';
                if ($act !== null) {
                    $status      = 'online';
                    $statusGroup = 'aktif';
                    $statusLabel = 'Online';
                } elseif ($isDis) {
                    $status      = 'tidak_aktif';
                    $statusGroup = 'tidak_aktif';
                    $statusLabel = 'Nonaktif';
                } else {
                    $status      = 'aktif';
                    $statusGroup = 'aktif';
                    $statusLabel = 'Aktif';
                }
                $expDate = $uCmt !== '' ? $uCmt : 'Sesuai Profil';
                $uptime  = trim((string) ($act['uptime'] ?? $u['uptime'] ?? '0s')) ?: '0s';
            } else {
                $status      = 'tidak_aktif';
                $statusGroup = 'tidak_aktif';
                $statusLabel = 'Tidak Aktif';
                $expDate     = 'Expired / Terhapus';
                $uptime      = '-';
            }

            // MAC Address: prioritas /ip/hotspot/user -> active -> script
            $userMac = strtoupper(trim((string) ($u['mac-address'] ?? '')));
            $actMac  = strtoupper(trim((string) ($act['mac-address'] ?? '')));
            $mac     = ($userMac !== '' && $userMac !== '00:00:00:00:00:00')
                ? $userMac
                : (($actMac !== '' && $actMac !== '00:00:00:00:00:00')
                    ? $actMac
                    : (($scriptMac !== '' && $scriptMac !== '00:00:00:00:00:00') ? $scriptMac : '-'));

            $curIp       = trim((string) ($act['address'] ?? $firstIp));
            $firstServer = $resolveServerByIp($firstIp);
            $firstLogin  = trim($loginDate . ' ' . $loginTime);
            $login1Text  = $firstServer !== '' && $firstIp !== ''
                ? "{$firstServer} ({$firstIp})"
                : ($firstIp !== '' ? $firstIp : '-');

            // Perangkat (DHCP lease / ARP)
            $device = '-';
            if ($mac !== '-' && isset($deviceByMac[$mac])) {
                $device = $deviceByMac[$mac];
            } elseif ($curIp !== '' && isset($deviceByIp[$curIp])) {
                $device = $deviceByIp[$curIp];
            } elseif ($firstIp !== '' && isset($deviceByIp[$firstIp])) {
                $device = $deviceByIp[$firstIp];
            }

            // Lokasi (/ip/hotspot/host server -> active server)
            $lokasi = '-';
            if ($mac !== '-' && isset($hostByMac[$mac])) {
                $lokasi = $hostByMac[$mac];
            } elseif ($curIp !== '' && isset($hostByIp[$curIp])) {
                $lokasi = $hostByIp[$curIp];
            } elseif (!empty($act['server'])) {
                $lokasi = trim((string) $act['server']);
            }

            $sortKey = sellerNormalizeSortDate($firstLogin !== '' ? $firstLogin : $cGenDate);

            // Jika kode sama muncul lebih dari sekali di script, simpan yang paling baru
            if (isset($itemsByCode[$code]) && strcmp($itemsByCode[$code]['sort_key'], $sortKey) >= 0) {
                continue;
            }

            $itemsByCode[$code] = [
                'voucher_code'   => $code,
                'profile_code'   => $profUse,
                'profile_name'   => (string) ($pkg['name'] ?? $profUse),
                'seller_name'    => $cSeller,
                'status'         => $status,
                'status_group'   => $statusGroup,
                'status_label'   => $statusLabel,
                'sell_price'     => $sellPrice,
                'cost_price'     => $costUse,
                'profit'         => $profit,
                'limit_bytes'    => (int) ($pkg['limit_bytes'] ?? 0),
                'validity'       => $validity !== '' ? $validity : (string) ($pkg['validity'] ?? ''),
                'uptime'         => $uptime,
                'generate_date'  => $cGenDate !== '' ? $cGenDate : '-',
                'exp_date'       => $expDate,
                'first_login'    => $login1Text,
                'first_login_at' => $firstLogin !== '' ? $firstLogin : '-',
                'first_ip'       => $firstIp !== '' ? $firstIp : '-',
                'ip_address'     => $curIp !== '' ? $curIp : '-',
                'mac_address'    => $mac,
                'device'         => $device,
                'quota'          => $calcQuota($u, $pkg),
                'location'       => $lokasi,
                'created_at'     => $firstLogin !== '' ? $firstLogin : ($cGenDate !== '' ? $cGenDate : '-'),
                'source'         => $u !== null ? 'script+user' : 'script',
                'sort_key'       => $sortKey,
            ];
        }
    }

    // -------------------------------------------------------------------------
    // SUMBER 1: /ip/hotspot/user dengan comment vc-...|seller|harga|tgl (Belum Terpakai)
    // -------------------------------------------------------------------------
    foreach ($usersByCode as $code => $u) {
        $cmt = trim((string) ($u['comment'] ?? ''));
        if ($cmt === '' || !str_contains($cmt, '|')) {
            continue;
        }
        if (isset($itemsByCode[$code]) && ($itemsByCode[$code]['source'] ?? '') !== 'script') {
            continue;
        }
        $cParts  = array_map('trim', explode('|', $cmt));
        $cSeller = trim((string) ($cParts[1] ?? ''));
        if (strtolower($cSeller) !== $sellerTarget) {
            continue;
        }

        $cSellPrice = (int) preg_replace('/\D+/', '', (string) ($cParts[2] ?? '0'));
        $cGenDate   = trim((string) ($cParts[3] ?? ''));
        $profUse    = trim((string) ($u['profile'] ?? 'default')) ?: 'default';
        $pkg        = $profileDb[strtolower($profUse)] ?? null;
        $act        = $activeByUser[$code] ?? null;

        $sellPrice = $cSellPrice > 0 ? $cSellPrice : (int) ($pkg['amount'] ?? 0);
        $costUse   = (int) ($pkg['cost'] ?? $sellPrice);
        $profit    = max(0, $sellPrice - $costUse);

        $isDis = ($u['disabled'] ?? 'false') === 'true';
        if ($act !== null) {
            $status      = 'online';
            $statusGroup = 'aktif';
            $statusLabel = 'Online';
        } elseif ($isDis) {
            $status      = 'tidak_aktif';
            $statusGroup = 'tidak_aktif';
            $statusLabel = 'Nonaktif';
        } else {
            $status      = 'belum_terpakai';
            $statusGroup = 'belum_terpakai';
            $statusLabel = 'Belum Terpakai';
        }

        $userMac = strtoupper(trim((string) ($u['mac-address'] ?? '')));
        $actMac  = strtoupper(trim((string) ($act['mac-address'] ?? '')));
        $mac     = ($userMac !== '' && $userMac !== '00:00:00:00:00:00')
            ? $userMac
            : (($actMac !== '' && $actMac !== '00:00:00:00:00:00') ? $actMac : '-');

        $curIp  = trim((string) ($act['address'] ?? ''));
        $device = '-';
        if ($mac !== '-' && isset($deviceByMac[$mac])) {
            $device = $deviceByMac[$mac];
        } elseif ($curIp !== '' && isset($deviceByIp[$curIp])) {
            $device = $deviceByIp[$curIp];
        }

        $lokasi = '-';
        if ($mac !== '-' && isset($hostByMac[$mac])) {
            $lokasi = $hostByMac[$mac];
        } elseif ($curIp !== '' && isset($hostByIp[$curIp])) {
            $lokasi = $hostByIp[$curIp];
        } elseif (!empty($act['server'])) {
            $lokasi = trim((string) $act['server']);
        }

        $itemsByCode[$code] = [
            'voucher_code'   => $code,
            'profile_code'   => $profUse,
            'profile_name'   => (string) ($pkg['name'] ?? $profUse),
            'seller_name'    => $cSeller,
            'status'         => $status,
            'status_group'   => $statusGroup,
            'status_label'   => $statusLabel,
            'sell_price'     => $sellPrice,
            'cost_price'     => $costUse,
            'profit'         => $profit,
            'limit_bytes'    => (int) ($pkg['limit_bytes'] ?? 0),
            'validity'       => (string) ($pkg['validity'] ?? ''),
            'uptime'         => trim((string) ($act['uptime'] ?? $u['uptime'] ?? '0s')) ?: '0s',
            'generate_date'  => $cGenDate !== '' ? $cGenDate : '-',
            'exp_date'       => 'Belum Aktif',
            'first_login'    => '-',
            'first_login_at' => '-',
            'first_ip'       => '-',
            'ip_address'     => $curIp !== '' ? $curIp : '-',
            'mac_address'    => $mac,
            'device'         => $device,
            'quota'          => $calcQuota($u, $pkg),
            'location'       => $lokasi,
            'created_at'     => $cGenDate !== '' ? $cGenDate : '-',
            'source'         => 'user',
            'sort_key'       => sellerNormalizeSortDate($cGenDate),
        ];
    }

    $list = array_values($itemsByCode);
    usort($list, static fn(array $a, array $b): int => strcmp($b['sort_key'], $a['sort_key']));

    $counts = [
        'all'            => count($list),
        'belum_terpakai' => 0,
        'aktif'          => 0,
        'tidak_aktif'    => 0,
    ];
    foreach ($list as &$row) {
        $grp = $row['status_group'];
        if (isset($counts[$grp])) {
            $counts[$grp]++;
        }
        unset($row['sort_key']);
    }
    unset($row);

    return [
        'ok'       => true,
        'source'   => 'mikrotik',
        'error'    => null,
        'counts'   => $counts,
        'vouchers' => $list,
    ];
}

if (!function_exists('tg_load_config')) {
    function tg_load_config(PDO $pdo): array
    {
        $map = [];
        try {
            $cols = [];
            foreach ($pdo->query('PRAGMA table_info(app_settings)')->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $cols[] = (string) ($c['name'] ?? '');
            }
            $kCol = in_array('key', $cols, true) ? 'key' : (in_array('skey', $cols, true) ? 'skey' : 'key');
            $vCol = in_array('value', $cols, true) ? 'value' : (in_array('sval', $cols, true) ? 'sval' : 'value');
            $rows = $pdo->query("SELECT \"{$kCol}\" AS k, \"{$vCol}\" AS v FROM app_settings")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $map[(string) ($r['k'] ?? '')] = trim((string) ($r['v'] ?? ''));
            }
        } catch (Throwable $e) {
            error_log('tg_load_config: ' . $e->getMessage());
        }

        $token = '';
        foreach (['telegram_token', 'telegram_bot_token', 'tg_bot_token'] as $k) {
            if (!empty($map[$k])) {
                $token = $map[$k];
                break;
            }
        }

        $token = preg_replace('/^bot/i', '', trim($token)) ?? trim($token);

        $chatId = '';
        foreach (['telegram_chat_id', 'tg_admin_chat', 'tg_chat_id', 'chat_id'] as $k) {
            if (!empty($map[$k])) {
                $chatId = $map[$k];
                break;
            }
        }

        $apiBase = !empty($map['telegram_api_url'])
            ? rtrim($map['telegram_api_url'], '/')
            : 'https://api.telegram.org';

        return [
            'token'   => $token,
            'chat_id' => $chatId,
            'api_url' => $apiBase,
        ];
    }
}

if (!function_exists('tg_send_message')) {
    function tg_send_message(
        string $token,
        string $chatId,
        string $text,
        array $extra = [],
        string $apiBase = 'https://api.telegram.org',
        int $ttlSeconds = 86400,
        string $category = 'notif',
        int $routerId = 0
    ): array
    {
        // Bersihkan spasi & prefix "bot" bila admin tidak sengaja memasukkannya
        $token = trim($token);
        $token = preg_replace('/^bot/i', '', $token) ?? $token;

        // Dukung satu atau beberapa chat_id dipisah koma
        $chatIds = array_values(array_unique(array_filter(array_map('trim', explode(',', $chatId)))));

        if ($token === '' || $chatIds === []) {
            return ['ok' => false, 'msg' => 'Bot Token atau Chat ID Telegram belum diisi di Settings Admin.', 'messages' => []];
        }

        $url          = rtrim($apiBase, '/') . '/bot' . $token . '/sendMessage';
        $lastErr      = '';
        $sentAny      = false;
        $sentMessages = [];

        foreach ($chatIds as $cid) {
            $payload = json_encode(array_merge([
                'chat_id'    => $cid,
                'text'       => $text,
                'parse_mode' => 'HTML',
            ], $extra), JSON_UNESCAPED_UNICODE);

            if ($payload === false) {
                $lastErr = 'Gagal menyusun payload JSON Telegram.';
                continue;
            }

            $resp = false;
            $err  = '';

            if (function_exists('curl_init')) {
                $ch = curl_init($url);
                if ($ch !== false) {
                    $opts = [
                        CURLOPT_POST           => true,
                        CURLOPT_POSTFIELDS     => $payload,
                        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_FOLLOWLOCATION => true,
                        CURLOPT_CONNECTTIMEOUT => 6,
                        CURLOPT_TIMEOUT        => 10,
                        CURLOPT_SSL_VERIFYPEER => false,
                        CURLOPT_SSL_VERIFYHOST => 0,
                    ];
                    if (defined('CURL_IPRESOLVE_V4')) {
                        $opts[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
                    }
                    curl_setopt_array($ch, $opts);
                    $resp = curl_exec($ch);
                    $err  = curl_error($ch);
                    curl_close($ch);
                }
            }

            if ($resp === false) {
                $ctx = stream_context_create([
                    'http' => [
                        'method'        => 'POST',
                        'header'        => "Content-Type: application/json\r\n",
                        'content'       => $payload,
                        'timeout'       => 8,
                        'ignore_errors' => true,
                    ],
                    'ssl' => [
                        'verify_peer'      => false,
                        'verify_peer_name' => false,
                    ],
                ]);
                $resp = @file_get_contents($url, false, $ctx);
            }

            if (!is_string($resp) || $resp === '') {
                $lastErr = 'Tidak dapat menghubungi api.telegram.org' . ($err !== '' ? " ($err)" : ' (periksa koneksi internet/firewall server).');
                continue;
            }

            $json = json_decode($resp, true);
            if (is_array($json) && !empty($json['ok'])) {
                $sentAny = true;
                $msgId   = (int) ($json['result']['message_id'] ?? 0);
                if ($msgId > 0) {
                    $sentMessages[] = [
                        'chat_id'    => (string) ($json['result']['chat']['id'] ?? $cid),
                        'message_id' => $msgId,
                    ];
                }
            } else {
                $desc    = is_array($json) ? (string) ($json['description'] ?? $resp) : $resp;
                $lastErr = 'Telegram menolak: ' . $desc;
            }
        }

        if ($sentAny) {
            if ($sentMessages !== [] && $ttlSeconds > 0) {
                $cleanupFile = __DIR__ . '/../../../db/tg_cleanup.php';
                if (!function_exists('tgTrackMessages') && is_file($cleanupFile)) {
                    require_once $cleanupFile;
                }
                if (function_exists('tgTrackMessages')) {
                    tgTrackMessages($sentMessages, $category, $ttlSeconds, $routerId);
                }
            }
            return ['ok' => true, 'msg' => 'Pesan Telegram berhasil terkirim!', 'messages' => $sentMessages];
        }

        return ['ok' => false, 'msg' => $lastErr !== '' ? $lastErr : 'Gagal mengirim pesan Telegram.', 'messages' => []];
    }
}
