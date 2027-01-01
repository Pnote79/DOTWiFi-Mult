<?php
/**
 * ==========================================================================
 * user.php — Manajemen Hotspot User & Voucher (MikroTik)
 * Path    : simple/app/admin/hotspot/user.php
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';
require_once __DIR__ . '/../../../includes/routeros_api.class.php';
require_once __DIR__ . '/../../../../db/income_logs.php';

session_ensure();

if (($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ' . URL_LOGIN);
    exit;
}

function hsEsc(string|int|float|null $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function hsFmtBytes(int|float $bytes): string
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

function parseVoucherComment(string $comment): array
{
    $c = trim($comment);
    if ($c === '') {
        return ['seller' => 'Admin', 'generated' => '-', 'note' => ''];
    }
    if (stripos($c, 'qris') !== false) {
        return ['seller' => 'QRIS', 'generated' => '-', 'note' => $c];
    }
    if (str_contains($c, '|')) {
        $parts  = array_map('trim', explode('|', $c));
        $seller = ($parts[1] ?? '') !== '' ? $parts[1] : 'Admin';
        $gen    = ($parts[3] ?? '') !== '' ? $parts[3] : (($parts[2] ?? '') !== '' ? $parts[2] : '-');
        return ['seller' => $seller, 'generated' => $gen, 'note' => $c];
    }
    return ['seller' => 'Admin', 'generated' => '-', 'note' => $c];
}

function isExpiryComment(string $comment): bool
{
    $c = trim($comment);
    if ($c === '') {
        return false;
    }
    // Format ROS 7: 2025-11-01 10:02:21 atau 2025-11-01
    if (preg_match('/^\d{4}-\d{2}-\d{2}(\s+\d{2}:\d{2}(:\d{2})?)?/', $c) === 1) {
        return true;
    }
    // Format ROS 6: nov/01/2025 10:02:21 atau nov/01/2025
    if (preg_match('/^[a-z]{3}\/\d{2}\/\d{4}(\s+\d{2}:\d{2}(:\d{2})?)?/i', $c) === 1) {
        return true;
    }
    return false;
}

function genRandomVoucher(int $len = 6, string $prefix = ''): string
{
    $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $max   = strlen($chars) - 1;
    $out   = '';
    for ($i = 0; $i < $len; $i++) {
        $out .= $chars[random_int(0, $max)];
    }
    return strtoupper($prefix . $out);
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken      = (string) $_SESSION['csrf_token'];
$successMessage = null;
$errorMessage   = null;

$connectRouter = static function (): RouterosAPI {
    $host = (defined('ROUTER_HOST') && trim((string) ROUTER_HOST) !== '') ? trim((string) ROUTER_HOST) : trim((string) ($_SESSION['router_ip'] ?? ''));
    $user = (defined('ROUTER_USER') && (string) ROUTER_USER !== '') ? (string) ROUTER_USER : (string) ($_SESSION['router_user'] ?? '');
    $pass = (defined('ROUTER_PASS') && (string) ROUTER_PASS !== '') ? (string) ROUTER_PASS : (string) ($_SESSION['router_pass'] ?? '');
    $port = (defined('ROUTER_PORT') && (int) ROUTER_PORT > 0) ? (int) ROUTER_PORT : (int) ($_SESSION['router_port'] ?? 8728);

    if ($host === '' || $user === '' || $pass === '') {
        throw new RuntimeException('Konfigurasi router MikroTik belum lengkap.');
    }

    $api           = new RouterosAPI();
    $api->debug    = false;
    $api->port     = $port > 0 ? $port : 8728;
    $api->timeout  = 5;
    $api->attempts = 1;

    if (!$api->connect($host, $user, $pass)) {
        $detail = $api->error_str ? (' — ' . $api->error_str) : '';
        throw new RuntimeException('Tidak dapat terhubung ke router MikroTik (' . $host . ':' . $api->port . ')' . $detail);
    }

    return $api;
};

/* ---------- AKSI POST (ADD / UNMAC / RESET / ENABLE / DISABLE / DELETE) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string) ($_POST['csrf_token'] ?? '');
    $action      = trim((string) ($_POST['action'] ?? ''));

    if (!hash_equals($csrfToken, $postedToken)) {
        $errorMessage = 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.';
    } elseif (in_array($action, ['add_user', 'unmac', 'reset', 'enable', 'disable', 'delete'], true)) {
        $api = null;
        try {
            $api = $connectRouter();

            if ($action === 'add_user') {
                $mode      = trim((string) ($_POST['create_mode'] ?? 'manual'));
                $profile   = trim((string) ($_POST['profile'] ?? 'default')) ?: 'default';
                $limitTime = trim((string) ($_POST['limit_uptime'] ?? ''));
                $limitGb   = max(0, (int) ($_POST['limit_gb'] ?? 0));
                $comment   = trim((string) ($_POST['comment'] ?? ''));
                $adminName = (string) ($_SESSION['username'] ?? 'admin');

                if ($mode === 'auto') {
                    $qty    = max(1, min(20, (int) ($_POST['qty'] ?? 1)));
                    $len    = max(4, min(12, (int) ($_POST['code_len'] ?? 6)));
                    $prefix = preg_replace('/[^A-Za-z0-9]/', '', trim((string) ($_POST['prefix'] ?? ''))) ?? '';
                    $created = [];
                    $cmt = $comment !== '' ? $comment : sprintf('vc-adm|%s|0|%s', $adminName, date('Y-m-d H:i'));

                    for ($i = 0; $i < $qty; $i++) {
                        $code = genRandomVoucher($len, $prefix);
                        $params = [
                            'name'     => $code,
                            'password' => $code,
                            'profile'  => $profile,
                            'comment'  => $cmt,
                        ];
                        if ($limitTime !== '') {
                            $params['limit-uptime'] = $limitTime;
                        }
                        if ($limitGb > 0) {
                            $params['limit-bytes-total'] = (string) ($limitGb * 1073741824);
                        }
                        $api->comm('/ip/hotspot/user/add', $params);
                        $created[] = $code;
                    }
                    $successMessage = sprintf(
                        'Berhasil membuat %d voucher (%s): %s',
                        count($created),
                        $profile,
                        implode(', ', array_slice($created, 0, 5)) . (count($created) > 5 ? ' ...' : '')
                    );
                } else {
                    $uname = trim((string) ($_POST['username'] ?? ''));
                    $upass = trim((string) ($_POST['password'] ?? ''));
                    if ($uname === '') {
                        throw new RuntimeException('Username / Kode Voucher wajib diisi.');
                    }
                    if ($upass === '') {
                        $upass = $uname;
                    }
                    $params = [
                        'name'     => $uname,
                        'password' => $upass,
                        'profile'  => $profile,
                        'comment'  => $comment !== '' ? $comment : sprintf('vc-adm|%s|0|%s', $adminName, date('Y-m-d H:i')),
                    ];
                    if ($limitTime !== '') {
                        $params['limit-uptime'] = $limitTime;
                    }
                    if ($limitGb > 0) {
                        $params['limit-bytes-total'] = (string) ($limitGb * 1073741824);
                    }
                    $api->comm('/ip/hotspot/user/add', $params);
                    $successMessage = "User hotspot \"{$uname}\" (profil {$profile}) berhasil dibuat.";
                }
            } else {
                $uid      = trim((string) ($_POST['user_id'] ?? ''));
                $uname    = trim((string) ($_POST['username'] ?? ''));
                $activeId = trim((string) ($_POST['active_id'] ?? ''));
                if ($uid === '') {
                    throw new RuntimeException('ID user hotspot tidak valid.');
                }

                if ($action === 'unmac') {
                    $api->comm('/ip/hotspot/user/set', [
                        '.id'         => $uid,
                        'mac-address' => '00:00:00:00:00:00',
                    ]);
                    $successMessage = "MAC binding untuk {$uname} berhasil di-reset.";
                } elseif ($action === 'reset') {
                    $api->comm('/ip/hotspot/user/reset-counters', ['.id' => $uid]);
                    $successMessage = "Counter trafik & uptime {$uname} berhasil di-reset.";
                } elseif ($action === 'disable') {
                    $api->comm('/ip/hotspot/user/set', ['.id' => $uid, 'disabled' => 'yes']);
                    if ($activeId !== '') {
                        $api->comm('/ip/hotspot/active/remove', ['.id' => $activeId]);
                    }
                    $successMessage = "User {$uname} berhasil dinonaktifkan.";
                } elseif ($action === 'enable') {
                    $api->comm('/ip/hotspot/user/set', ['.id' => $uid, 'disabled' => 'no']);
                    $successMessage = "User {$uname} berhasil diaktifkan kembali.";
                } elseif ($action === 'delete') {
                    if ($activeId !== '') {
                        $api->comm('/ip/hotspot/active/remove', ['.id' => $activeId]);
                    }
                    $api->comm('/ip/hotspot/user/remove', ['.id' => $uid]);
                    $successMessage = "User {$uname} berhasil dihapus dari MikroTik.";
                }
            }
        } catch (Throwable $e) {
            error_log('Hotspot user action error: ' . $e->getMessage());
            $errorMessage = $e->getMessage();
        } finally {
            if ($api instanceof RouterosAPI) {
                $api->disconnect();
            }
        }
    }
}

/* ---------- AMBIL DATA HOTSPOT USERS ---------- */
$rows          = [];
$sellerSet     = [];
$profileList   = [];
$totalUsers    = 0;
$totalOnline   = 0;
$totalAktif    = 0;
$totalReady    = 0;
$totalDisabled = 0;

$api = null;
try {
    $api = $connectRouter();

    $rawUsers    = $api->comm('/ip/hotspot/user/print', [
        '.proplist' => '.id,name,password,profile,mac-address,uptime,bytes-in,bytes-out,limit-uptime,limit-bytes-total,disabled,comment',
    ]);
    $rawActive   = $api->comm('/ip/hotspot/active/print', [
        '.proplist' => '.id,user,address,mac-address,uptime,server',
    ]);
    $rawProfiles = $api->comm('/ip/hotspot/user/profile/print', ['.proplist' => 'name']);
    $rawLeases   = $api->comm('/ip/dhcp-server/lease/print', [
        '.proplist' => 'mac-address,active-mac-address,host-name,address',
    ]);
    $rawSched    = $api->comm('/system/scheduler/print', ['.proplist' => 'name,next-run']);
    $rawScripts  = $api->comm('/system/script/print', ['.proplist' => 'name,comment']);

    if (is_array($rawProfiles)) {
        foreach ($rawProfiles as $p) {
            $pn = trim((string) ($p['name'] ?? ''));
            if ($pn !== '') {
                $profileList[] = $pn;
            }
        }
        sort($profileList, SORT_NATURAL | SORT_FLAG_CASE);
    }

    $activeMap = [];
    if (is_array($rawActive)) {
        foreach ($rawActive as $a) {
            $un = trim((string) ($a['user'] ?? ''));
            if ($un !== '') {
                $activeMap[$un] = [
                    'active_id' => (string) ($a['.id'] ?? ''),
                    'address'   => trim((string) ($a['address'] ?? '')),
                    'mac'       => strtoupper(trim((string) ($a['mac-address'] ?? ''))),
                    'uptime'    => trim((string) ($a['uptime'] ?? '')),
                    'server'    => trim((string) ($a['server'] ?? '')),
                ];
            }
        }
    }

    $leaseByMac = [];
    if (is_array($rawLeases)) {
        foreach ($rawLeases as $l) {
            $hn = trim((string) ($l['host-name'] ?? ''));
            $ip = trim((string) ($l['address'] ?? ''));
            foreach (['active-mac-address', 'mac-address'] as $k) {
                $m = strtoupper(trim((string) ($l[$k] ?? '')));
                if ($m !== '') {
                    $leaseByMac[$m] = ['host' => $hn, 'ip' => $ip];
                }
            }
        }
    }

    $schedMap = [];
    if (is_array($rawSched)) {
        foreach ($rawSched as $sc) {
            $sn = trim((string) ($sc['name'] ?? ''));
            $nr = trim((string) ($sc['next-run'] ?? ''));
            if ($sn !== '' && $nr !== '') {
                $schedMap[$sn] = $nr;
            }
        }
    }

    // Index log aktivasi dari /system/script (format Mikhmon: date-|-time-|-user-|-price-|-ip-|-mac-|-val-|-profile-|-comment)
    $scriptByUser = [];
    if (is_array($rawScripts)) {
        foreach ($rawScripts as $sc) {
            $sn = trim((string) ($sc['name'] ?? ''));
            if ($sn === '' || !str_contains($sn, '-|-')) {
                continue;
            }
            $sp = explode('-|-', $sn);
            if (count($sp) < 9) {
                continue;
            }
            $sUser = trim((string) ($sp[2] ?? ''));
            if ($sUser === '') {
                continue;
            }
            $sDate    = trim((string) ($sp[0] ?? ''));
            $sTime    = trim((string) ($sp[1] ?? ''));
            $sOrigCmt = trim(implode('-|-', array_slice($sp, 8)));
            $stamp    = $sDate . ' ' . $sTime;
            if (!isset($scriptByUser[$sUser]) || strcmp($stamp, $scriptByUser[$sUser]['stamp']) >= 0) {
                $scriptByUser[$sUser] = [
                    'stamp'        => $stamp,
                    'orig_comment' => $sOrigCmt,
                ];
            }
        }
    }

    // Index log aktivasi dari Database SQLite (income_logs) — digabung tanpa dobel
    $dbLogByUser = [];
    try {
        $activeRid   = defined('ROUTER_ID') ? (int) ROUTER_ID : 0;
        $dbLogByUser = incomeLogLatestByUsers($activeRid);
    } catch (Throwable $e) {
        error_log('Hotspot user DB income log error: ' . $e->getMessage());
    }

    if (is_array($rawUsers)) {
        foreach ($rawUsers as $u) {
            $name = trim((string) ($u['name'] ?? ''));
            if ($name === '' || $name === 'default-trial') {
                continue;
            }

            $disabled = strtolower((string) ($u['disabled'] ?? 'false')) === 'true';
            $act      = $activeMap[$name] ?? null;
            $uptime   = trim((string) ($u['uptime'] ?? '0s'));
            $bIn      = (int) ($u['bytes-in'] ?? 0);
            $bOut     = (int) ($u['bytes-out'] ?? 0);
            $used     = ($uptime !== '' && $uptime !== '0s') || ($bIn + $bOut > 0);

            if ($disabled) {
                $status = 'Disabled';
                $totalDisabled++;
            } elseif ($act !== null) {
                $status = 'Online';
                $totalOnline++;
            } elseif ($used) {
                $status = 'Aktif';
                $totalAktif++;
            } else {
                $status = 'Ready';
                $totalReady++;
            }
            $totalUsers++;

            $userComment = trim((string) ($u['comment'] ?? ''));
            $scriptInfo  = $scriptByUser[$name] ?? null;
            $dbLogInfo   = $dbLogByUser[$name] ?? null;

            $useDb = false;
            if ($dbLogInfo !== null) {
                if ($scriptInfo === null) {
                    $useDb = true;
                } elseif (strcmp($dbLogInfo['stamp'], $scriptInfo['stamp']) > 0) {
                    $useDb = true;
                }
            }

            if ($useDb && $dbLogInfo !== null) {
                $parsed = [
                    'seller'    => $dbLogInfo['seller'],
                    'generated' => $dbLogInfo['generated'],
                    'note'      => $userComment,
                ];
            } elseif ($scriptInfo !== null && $scriptInfo['orig_comment'] !== '') {
                $parsed = parseVoucherComment($scriptInfo['orig_comment']);
            } else {
                $parsed = parseVoucherComment($userComment);
            }
            $seller = $parsed['seller'];
            $sellerSet[$seller] = true;

            $expDisplay = isExpiryComment($userComment)
                ? $userComment
                : ($schedMap[$name] ?? (trim((string) ($u['limit-uptime'] ?? '')) ?: 'Sesuai Profil'));

            $mac = strtoupper(trim((string) ($act['mac'] ?? ($u['mac-address'] ?? ''))));
            if ($mac === '00:00:00:00:00:00' || $mac === '') {
                $mac = '-';
            }
            $lease    = ($mac !== '-' && isset($leaseByMac[$mac])) ? $leaseByMac[$mac] : ['host' => '-', 'ip' => '-'];
            $ip       = ($act['address'] ?? '') !== '' ? $act['address'] : ($lease['ip'] ?: '-');
            $hostname = $lease['host'] ?: '-';

            $limitBytes = (int) ($u['limit-bytes-total'] ?? 0);
            $usedBytes  = $bIn + $bOut;
            $sisaKuota  = $limitBytes > 0
                ? hsFmtBytes(max(0, $limitBytes - $usedBytes)) . ' / ' . hsFmtBytes($limitBytes)
                : 'Unlimited (' . hsFmtBytes($usedBytes) . ')';

            $rows[] = [
                'id'        => (string) ($u['.id'] ?? ''),
                'active_id' => $act['active_id'] ?? '',
                'name'      => $name,
                'password'  => (string) ($u['password'] ?? ''),
                'profile'   => trim((string) ($u['profile'] ?? 'default')) ?: 'default',
                'seller'    => $seller,
                'generated' => $parsed['generated'],
                'comment'   => trim((string) ($u['comment'] ?? '')),
                'status'    => $status,
                'mac'       => $mac,
                'ip'        => $ip,
                'hostname'  => $hostname,
                'server'    => $act['server'] ?? 'Hotspot',
                'uptime'    => ($act['uptime'] ?? '') !== '' ? $act['uptime'] : ($uptime !== '' ? $uptime : '0s'),
                'exp'       => $expDisplay,
                'sisa'      => $sisaKuota,
                'used_fmt'  => hsFmtBytes($usedBytes),
            ];
        }
    }
} catch (Throwable $e) {
    error_log('Hotspot user list error: ' . $e->getMessage());
    if ($errorMessage === null) {
        $errorMessage = $e->getMessage();
    }
} finally {
    if ($api instanceof RouterosAPI) {
        $api->disconnect();
    }
}

// Urutkan: Online -> Aktif -> Ready -> Disabled
$stWeight = ['Online' => 0, 'Aktif' => 1, 'Ready' => 2, 'Disabled' => 3];
usort($rows, static function (array $a, array $b) use ($stWeight): int {
    $wa = $stWeight[$a['status']] ?? 9;
    $wb = $stWeight[$b['status']] ?? 9;
    if ($wa !== $wb) {
        return $wa <=> $wb;
    }
    return strcasecmp($a['name'], $b['name']);
});

$uniqueSellers = array_keys($sellerSet);
sort($uniqueSellers, SORT_NATURAL | SORT_FLAG_CASE);

$routerName = (defined('ROUTER_NAME') && ROUTER_NAME !== '') ? ROUTER_NAME : (defined('ROUTER_HOST') ? ROUTER_HOST : 'MikroTik');

$pageTitle = 'Hotspot User & Voucher';
$bodyClass = 'light';

$pageCss = 'css/hotspot-user.css';
include __DIR__ . '/../../../partials/layout.php';
?>

<header class="hs-topbar">
    <div class="hs-title-group">
        <h1>🎟️ Hotspot User &amp; Voucher</h1>
        <span class="hs-chip">📡 <?= hsEsc($routerName) ?></span>
    </div>
    <div class="hs-nav">
        <a href="<?= hsEsc(URL_HOTSPOT_ACTIVE) ?>" class="hs-pill">⚡ User Aktif</a>
        <a href="<?= hsEsc(URL_HOTSPOT_USER) ?>" class="hs-pill active">🎟️ User</a>
        <a href="<?= hsEsc(URL_HOTSPOT_PROFILE) ?>" class="hs-pill">🎛️ Profil</a>
        <a href="<?= hsEsc(URL_HOTSPOT_HOST) ?>" class="hs-pill">🖥️ Host</a>
        <a href="<?= hsEsc(URL_HOTSPOT_BINDING) ?>" class="hs-pill">🔗 Binding</a>
        <button type="button" class="hs-pill primary" onclick="$('#modalAddUser').modal('show')">＋ Tambah User</button>
        <button type="button" class="hs-pill" onclick="location.reload()">🔄</button>
    </div>
</header>

<div class="hs-wrap">
    <?php if ($successMessage !== null): ?>
        <div class="hs-alert success" role="alert"><span>✅ <?= hsEsc($successMessage) ?></span></div>
    <?php endif; ?>
    <?php if ($errorMessage !== null): ?>
        <div class="hs-alert error" role="alert">
            <span>⚠️ <?= hsEsc($errorMessage) ?></span>
            <a href="<?= hsEsc(URL_SETTINGS) ?>" class="hs-pill">⚙️ Cek Router</a>
        </div>
    <?php endif; ?>

    <!-- 4 KPI CARDS -->
    <section class="kpi-grid">
        <button type="button" class="kpi-card c-all" onclick="setStatusFilter('')">
            <div class="kpi-lbl">Total Voucher</div>
            <div class="kpi-val"><?= $totalUsers ?></div>
            <div class="kpi-sub"><?= count($uniqueSellers) ?> sumber seller</div>
        </button>
        <button type="button" class="kpi-card c-on" onclick="setStatusFilter('Online')">
            <div class="kpi-lbl">Online / Aktif</div>
            <div class="kpi-val"><?= $totalOnline ?> <small style="font-size:.9rem;opacity:.85;">/ <?= $totalAktif ?></small></div>
            <div class="kpi-sub"><?= $totalOnline ?> online · <?= $totalAktif ?> terpakai</div>
        </button>
        <button type="button" class="kpi-card c-ready" onclick="setStatusFilter('Ready')">
            <div class="kpi-lbl">Stok Ready</div>
            <div class="kpi-val"><?= $totalReady ?></div>
            <div class="kpi-sub">Voucher belum digunakan</div>
        </button>
        <button type="button" class="kpi-card c-dis" onclick="setStatusFilter('Disabled')">
            <div class="kpi-lbl">Disabled</div>
            <div class="kpi-val"><?= $totalDisabled ?></div>
            <div class="kpi-sub">Voucher nonaktif</div>
        </button>
    </section>

    <!-- PANEL DAFTAR USER -->
    <section class="hs-panel">
        <div class="hs-toolbar">
            <div class="hs-filters">
                <input type="search" id="q" class="hs-input" placeholder="🔍 Cari kode voucher, MAC, IP, seller, atau catatan..." autocomplete="off">
                <select id="filterSeller" class="hs-select" aria-label="Filter Seller">
                    <option value="">Semua Seller</option>
                    <?php foreach ($uniqueSellers as $sl): ?>
                        <option value="<?= hsEsc($sl) ?>"><?= hsEsc($sl) ?></option>
                    <?php endforeach; ?>
                </select>
                <select id="filterProfile" class="hs-select" aria-label="Filter Profil">
                    <option value="">Semua Profil</option>
                    <?php foreach ($profileList as $pf): ?>
                        <option value="<?= hsEsc($pf) ?>"><?= hsEsc($pf) ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <div class="hs-nav">
                <button type="button" class="hs-pill active" data-st="">Semua</button>
                <button type="button" class="hs-pill" data-st="Online">Online</button>
                <button type="button" class="hs-pill" data-st="Aktif">Aktif</button>
                <button type="button" class="hs-pill" data-st="Ready">Ready</button>
                <button type="button" class="hs-pill" data-st="Disabled">Disabled</button>
            </div>
        </div>

        <div class="hs-table-wrap">
            <table class="hs-table">
                <thead>
                    <tr>
                        <th>Kode Voucher / User</th>
                        <th>Status</th>
                        <th>Profil</th>
                        <th>Seller / Sumber</th>
                        <th>Uptime &amp; Pemakaian</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody id="vcBody"></tbody>
            </table>
        </div>

        <div class="hs-pager">
            <span id="pagerInfo">Memuat data...</span>
            <div class="pager-btns">
                <button type="button" class="pg-btn" id="btnPrev" onclick="changePage(-1)">◀ Prev</button>
                <span id="pageNum" style="font-weight:700;padding:0 6px;">1 / 1</span>
                <button type="button" class="pg-btn" id="btnNext" onclick="changePage(1)">Next ▶</button>
            </div>
        </div>
    </section>
</div>

<!-- MODAL DETAIL & AKSI VOUCHER -->
<div class="modal fade" id="modalDetail" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">
            <div class="modal-header py-3">
                <h5 class="modal-title" style="font-weight:800;font-size:1rem;">
                    🎟️ <span id="dtCode" style="font-family:monospace;"></span>
                </h5>
                <button type="button" class="close" data-dismiss="modal" style="color:var(--hs-muted);"><span>&times;</span></button>
            </div>
            <div class="modal-body">
                <div class="d-flex justify-content-between align-items-center mb-3">
                    <span id="dtStatusBadge" class="st-pill Ready">Ready</span>
                    <button type="button" class="hs-pill" onclick="copyDetailCode()" id="btnCopyCode">📋 Salin Kode</button>
                </div>

                <div class="det-grid">
                    <div class="det-box"><div class="det-k">Profil</div><div class="det-v" id="dtProfile">-</div></div>
                    <div class="det-box"><div class="det-k">Seller / Sumber</div><div class="det-v" id="dtSeller">-</div></div>
                    <div class="det-box"><div class="det-k">Uptime</div><div class="det-v" id="dtUptime">-</div></div>
                    <div class="det-box"><div class="det-k">Masa Aktif / Exp</div><div class="det-v" id="dtExp">-</div></div>
                    <div class="det-box"><div class="det-k">IP Address</div><div class="det-v" id="dtIp" style="font-family:monospace;">-</div></div>
                    <div class="det-box"><div class="det-k">MAC Address</div><div class="det-v" id="dtMac" style="font-family:monospace;font-size:.76rem;">-</div></div>
                    <div class="det-box"><div class="det-k">Perangkat</div><div class="det-v" id="dtHost">-</div></div>
                    <div class="det-box"><div class="det-k">Kuota / Trafik</div><div class="det-v" id="dtSisa">-</div></div>
                </div>

                <div class="det-box mb-3">
                    <div class="det-k">Catatan / Comment</div>
                    <div class="det-v" id="dtComment" style="font-size:.78rem;font-weight:600;">-</div>
                </div>

                <div class="det-actions">
                    <button type="button" class="da-mac" onclick="runUserAction('unmac', 'Reset MAC Binding?', 'Kunci MAC perangkat voucher ini akan dihapus.')">🔓 Reset MAC</button>
                    <button type="button" class="da-reset" onclick="runUserAction('reset', 'Reset Counter?', 'Hitungan uptime dan kuota pemakaian akan di-nol-kan.')">🔄 Reset Counter</button>
                    <button type="button" class="da-tog" id="btnToggleDis" onclick="toggleSelectedUser()">⛔ Disable</button>
                    <button type="button" class="da-del" onclick="runUserAction('delete', 'Hapus Voucher?', 'Voucher akan dihapus permanen dari MikroTik.')">🗑️ Hapus</button>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- FORM TERSEMBUNYI UNTUK AKSI POST -->
<form method="post" id="userActionForm" style="display:none;">
    <input type="hidden" name="csrf_token" value="<?= hsEsc($csrfToken) ?>">
    <input type="hidden" name="action" id="actName">
    <input type="hidden" name="user_id" id="actUid">
    <input type="hidden" name="active_id" id="actAid">
    <input type="hidden" name="username" id="actUname">
</form>

<!-- MODAL TAMBAH USER / GENERATE CEPAT -->
<div class="modal fade" id="modalAddUser" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <form method="post" class="modal-content">
            <div class="modal-header py-3">
                <h5 class="modal-title" style="font-weight:800;font-size:1rem;">➕ Buat User / Voucher Hotspot</h5>
                <button type="button" class="close" data-dismiss="modal" style="color:var(--hs-muted);"><span>&times;</span></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= hsEsc($csrfToken) ?>">
                <input type="hidden" name="action" value="add_user">

                <div class="form-group">
                    <label>Mode Pembuatan</label>
                    <select name="create_mode" id="createMode" class="form-control" onchange="toggleCreateMode()">
                        <option value="manual">Manual (1 Username &amp; Password)</option>
                        <option value="auto">Acak Otomatis (1 – 20 Voucher)</option>
                    </select>
                </div>

                <div id="manualFields" class="form-row">
                    <div class="col-6 form-group">
                        <label>Username / Kode</label>
                        <input type="text" name="username" id="mUser" class="form-control" placeholder="Mis. tamu01">
                    </div>
                    <div class="col-6 form-group">
                        <label>Password <small>(kosong = sama)</small></label>
                        <input type="text" name="password" class="form-control" placeholder="Opsional">
                    </div>
                </div>

                <div id="autoFields" class="form-row" style="display:none;">
                    <div class="col-4 form-group">
                        <label>Jumlah (1-20)</label>
                        <input type="number" name="qty" class="form-control" min="1" max="20" value="5">
                    </div>
                    <div class="col-4 form-group">
                        <label>Panjang Kode</label>
                        <input type="number" name="code_len" class="form-control" min="4" max="12" value="6">
                    </div>
                    <div class="col-4 form-group">
                        <label>Prefix</label>
                        <input type="text" name="prefix" class="form-control" maxlength="3" placeholder="Mis. VIP">
                    </div>
                </div>

                <div class="form-row">
                    <div class="col-6 form-group">
                        <label>Profil Hotspot</label>
                        <select name="profile" class="form-control" required>
                            <?php if ($profileList): foreach ($profileList as $pf): ?>
                                <option value="<?= hsEsc($pf) ?>"><?= hsEsc($pf) ?></option>
                            <?php endforeach; else: ?>
                                <option value="default">default</option>
                            <?php endif; ?>
                        </select>
                    </div>
                    <div class="col-6 form-group">
                        <label>Limit Uptime <small>(opsional)</small></label>
                        <input type="text" name="limit_uptime" class="form-control" placeholder="Mis. 1d / 6h">
                    </div>
                    <div class="col-5 form-group mb-0">
                        <label>Limit Kuota (GB)</label>
                        <input type="number" name="limit_gb" class="form-control" min="0" value="0">
                    </div>
                    <div class="col-7 form-group mb-0">
                        <label>Catatan / Comment</label>
                        <input type="text" name="comment" class="form-control" placeholder="Opsional">
                    </div>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-secondary" data-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-sm btn-success font-weight-bold px-3">✨ Buat Sekarang</button>
            </div>
        </form>
    </div>
</div>

</div><!-- /#main-content -->

<script>window.HS_USER_CFG = { users: <?= json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?: '[]' ?> };</script>
<script src="<?= htmlspecialchars(backend_asset('js/hotspot-user.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
</body>
</html>
