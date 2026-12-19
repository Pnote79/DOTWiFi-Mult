<?php
/**
 * ==========================================================================
 * active.php — Monitoring Hotspot User Aktif (MikroTik)
 * Path    : simple/app/admin/hotspot/active.php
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

/* ---------- AKSI POST: KICK USER AKTIF ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'kick') {
    $postedToken = (string) ($_POST['csrf_token'] ?? '');
    $activeId    = trim((string) ($_POST['active_id'] ?? ''));
    $userName    = trim((string) ($_POST['username'] ?? ''));

    if (!hash_equals($csrfToken, $postedToken)) {
        $errorMessage = 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.';
    } elseif ($activeId === '') {
        $errorMessage = 'ID sesi aktif tidak valid.';
    } else {
        $api = null;
        try {
            $api = $connectRouter();
            $api->comm('/ip/hotspot/active/remove', ['.id' => $activeId]);
            $successMessage = 'User hotspot ' . ($userName !== '' ? $userName : $activeId) . ' berhasil diputus (kick).';
        } catch (Throwable $e) {
            error_log('Hotspot active kick error: ' . $e->getMessage());
            $errorMessage = $e->getMessage();
        } finally {
            if ($api instanceof RouterosAPI) {
                $api->disconnect();
            }
        }
    }
}

/* ---------- AMBIL DATA HOTSPOT AKTIF ---------- */
$rows       = [];
$profiles   = [];
$servers    = [];
$totalDown  = 0;
$totalUp    = 0;

$api = null;
try {
    $api = $connectRouter();

    $activeList = $api->comm('/ip/hotspot/active/print', [
        '.proplist' => '.id,user,address,mac-address,server,uptime,session-time-left,bytes-in,bytes-out,comment,login-by',
    ]);
    $userList = $api->comm('/ip/hotspot/user/print', [
        '.proplist' => 'name,profile,comment',
    ]);
    $leaseList = $api->comm('/ip/dhcp-server/lease/print', [
        '.proplist' => 'mac-address,active-mac-address,host-name',
    ]);

    $userMap = [];
    if (is_array($userList)) {
        foreach ($userList as $u) {
            $un = trim((string) ($u['name'] ?? ''));
            if ($un !== '') {
                $userMap[$un] = [
                    'profile' => trim((string) ($u['profile'] ?? 'default')) ?: 'default',
                    'comment' => trim((string) ($u['comment'] ?? '')),
                ];
            }
        }
    }

    $leaseMap = [];
    if (is_array($leaseList)) {
        foreach ($leaseList as $l) {
            $hn = trim((string) ($l['host-name'] ?? ''));
            if ($hn === '') {
                continue;
            }
            $m1 = strtoupper(trim((string) ($l['active-mac-address'] ?? '')));
            $m2 = strtoupper(trim((string) ($l['mac-address'] ?? '')));
            if ($m1 !== '') {
                $leaseMap[$m1] = $hn;
            }
            if ($m2 !== '') {
                $leaseMap[$m2] = $hn;
            }
        }
    }

    if (is_array($activeList)) {
        foreach ($activeList as $hs) {
            $uname   = trim((string) ($hs['user'] ?? '-'));
            $mac     = strtoupper(trim((string) ($hs['mac-address'] ?? '-')));
            $addr    = trim((string) ($hs['address'] ?? '-'));
            $server  = trim((string) ($hs['server'] ?? 'hotspot')) ?: 'hotspot';
            $uInfo   = $userMap[$uname] ?? ['profile' => '-', 'comment' => ''];
            $profile = $uInfo['profile'];
            $comment = trim((string) ($hs['comment'] ?? '')) ?: $uInfo['comment'];
            $host    = $leaseMap[$mac] ?? 'Unknown Device';

            // Di MikroTik Hotspot: bytes-out = ke client (Download), bytes-in = dari client (Upload)
            $bUp   = (int) ($hs['bytes-in'] ?? 0);
            $bDown = (int) ($hs['bytes-out'] ?? 0);
            $totalUp   += $bUp;
            $totalDown += $bDown;

            if ($profile !== '' && $profile !== '-') {
                $profiles[$profile] = true;
            }
            if ($server !== '') {
                $servers[$server] = true;
            }

            $rows[] = [
                'id'        => (string) ($hs['.id'] ?? ''),
                'user'      => $uname,
                'profile'   => $profile,
                'address'   => $addr,
                'mac'       => $mac,
                'hostname'  => $host,
                'server'    => $server,
                'uptime'    => trim((string) ($hs['uptime'] ?? '-')) ?: '-',
                'time_left' => trim((string) ($hs['session-time-left'] ?? '')),
                'login_by'  => trim((string) ($hs['login-by'] ?? '')),
                'comment'   => $comment,
                'down'      => $bDown,
                'up'        => $bUp,
                'total'     => $bDown + $bUp,
            ];
        }
    }
} catch (Throwable $e) {
    error_log('Hotspot active list error: ' . $e->getMessage());
    if ($errorMessage === null) {
        $errorMessage = $e->getMessage();
    }
} finally {
    if ($api instanceof RouterosAPI) {
        $api->disconnect();
    }
}

// Urutkan pemakaian traffic tertinggi di atas
usort($rows, static fn(array $a, array $b): int => $b['total'] <=> $a['total']);

$profileList = array_keys($profiles);
sort($profileList, SORT_NATURAL | SORT_FLAG_CASE);
$serverList = array_keys($servers);
sort($serverList, SORT_NATURAL | SORT_FLAG_CASE);

$onlineCount = count($rows);
$routerName  = (defined('ROUTER_NAME') && ROUTER_NAME !== '') ? ROUTER_NAME : (defined('ROUTER_HOST') ? ROUTER_HOST : 'MikroTik');

$pageTitle = 'Hotspot Active';
$bodyClass = 'light';

$pageCss = 'css/hotspot-active.css';
include __DIR__ . '/../../../partials/layout.php';
?>

<header class="hs-topbar">
    <div class="hs-title-group">
        <h1>⚡ Hotspot Active</h1>
        <span class="hs-chip">📡 <?= hsEsc($routerName) ?></span>
    </div>
    <div class="hs-nav">
        <a href="<?= hsEsc(URL_HOTSPOT_ACTIVE) ?>" class="hs-pill active">⚡ User Aktif</a>
        <a href="<?= hsEsc(URL_HOTSPOT_USER) ?>" class="hs-pill">🎟️ User</a>
        <a href="<?= hsEsc(URL_HOTSPOT_PROFILE) ?>" class="hs-pill">🎛️ Profil</a>
        <a href="<?= hsEsc(URL_HOTSPOT_HOST) ?>" class="hs-pill">🖥️ Host</a>
        <a href="<?= hsEsc(URL_HOTSPOT_BINDING) ?>" class="hs-pill">🔗 Binding</a>
        <button type="button" class="hs-pill" id="btn-auto" onclick="toggleAutoRefresh()">⏱ Auto 30s</button>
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
        <div class="kpi-card c-on">
            <div class="kpi-lbl">User Online</div>
            <div class="kpi-val"><?= $onlineCount ?></div>
            <div class="kpi-sub">Sesi hotspot aktif saat ini</div>
        </div>
        <div class="kpi-card c-down">
            <div class="kpi-lbl">Total Download</div>
            <div class="kpi-val"><?= hsEsc(hsFmtBytes($totalDown)) ?></div>
            <div class="kpi-sub">Akumulasi trafik masuk client</div>
        </div>
        <div class="kpi-card c-up">
            <div class="kpi-lbl">Total Upload</div>
            <div class="kpi-val"><?= hsEsc(hsFmtBytes($totalUp)) ?></div>
            <div class="kpi-sub">Akumulasi trafik keluar client</div>
        </div>
        <div class="kpi-card c-prof">
            <div class="kpi-lbl">Profil / Server</div>
            <div class="kpi-val"><?= count($profileList) ?> / <?= count($serverList) ?></div>
            <div class="kpi-sub">Profil & server hotspot aktif</div>
        </div>
    </section>

    <!-- TABEL USER AKTIF -->
    <section class="hs-panel">
        <div class="hs-toolbar">
            <input type="search" id="q" class="hs-input" placeholder="🔍 Cari kode voucher, IP, MAC, nama perangkat, atau catatan..." autocomplete="off">
            <div class="hs-nav">
                <select id="profileFilter" class="hs-select" aria-label="Filter Profil">
                    <option value="">Semua Profil</option>
                    <?php foreach ($profileList as $pf): ?>
                        <option value="<?= hsEsc($pf) ?>"><?= hsEsc($pf) ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if (count($serverList) > 1): ?>
                    <select id="serverFilter" class="hs-select" aria-label="Filter Server">
                        <option value="">Semua Server</option>
                        <?php foreach ($serverList as $sv): ?>
                            <option value="<?= hsEsc($sv) ?>"><?= hsEsc($sv) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
            </div>
        </div>

        <div class="hs-table-wrap">
            <table class="hs-table">
                <thead>
                    <tr>
                        <th>User / Profil</th>
                        <th>IP &amp; Server</th>
                        <th>Perangkat</th>
                        <th>Traffic</th>
                        <th>Uptime &amp; Info</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr class="active-row"
                            data-profile="<?= hsEsc($row['profile']) ?>"
                            data-server="<?= hsEsc($row['server']) ?>"
                            data-search="<?= hsEsc(strtolower($row['user'] . ' ' . $row['profile'] . ' ' . $row['address'] . ' ' . $row['mac'] . ' ' . $row['hostname'] . ' ' . $row['server'] . ' ' . $row['comment'])) ?>">
                            <td>
                                <span class="u-code"><?= hsEsc($row['user']) ?></span>
                                <span class="prof-tag"><?= hsEsc($row['profile']) ?></span>
                            </td>
                            <td>
                                <span class="ip-chip" style="cursor:pointer;" data-remote-ip="<?= hsEsc($row['address']) ?>" data-remote-label="<?= hsEsc($row['user']) ?>" title="Remote Web Client di dalam aplikasi"><?= hsEsc($row['address']) ?> 🌐</span>
                                <span class="u-meta"><?= hsEsc($row['server']) ?><?= $row['login_by'] !== '' ? ' · ' . hsEsc($row['login_by']) : '' ?></span>
                            </td>
                            <td>
                                <span style="font-weight:700;display:block;"><?= hsEsc($row['hostname']) ?></span>
                                <span class="u-meta" style="font-family:monospace;"><?= hsEsc($row['mac']) ?></span>
                            </td>
                            <td>
                                <div class="trf-row">
                                    <span class="trf-dl">↓ <?= hsEsc(hsFmtBytes($row['down'])) ?></span>
                                    <span class="trf-ul">↑ <?= hsEsc(hsFmtBytes($row['up'])) ?></span>
                                </div>
                            </td>
                            <td>
                                <span class="up-badge">⏱ <?= hsEsc($row['uptime']) ?></span>
                                <?php if ($row['time_left'] !== ''): ?>
                                    <span class="u-meta">Sisa: <?= hsEsc($row['time_left']) ?></span>
                                <?php elseif ($row['comment'] !== ''): ?>
                                    <span class="u-meta"><?= hsEsc($row['comment']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($row['id'] !== ''): ?>
                                    <form method="post" class="kick-form" data-user="<?= hsEsc($row['user']) ?>">
                                        <input type="hidden" name="csrf_token" value="<?= hsEsc($csrfToken) ?>">
                                        <input type="hidden" name="action" value="kick">
                                        <input type="hidden" name="active_id" value="<?= hsEsc($row['id']) ?>">
                                        <input type="hidden" name="username" value="<?= hsEsc($row['user']) ?>">
                                        <button type="submit" class="btn-kick">⚡ Kick</button>
                                    </form>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <tr id="emptyRow" style="<?= count($rows) > 0 ? 'display:none;' : '' ?>">
                        <td colspan="6" class="empty-cell">Belum ada user hotspot yang sedang online.</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="hs-foot">
            <span id="visibleInfo">Menampilkan <?= $onlineCount ?> dari <?= $onlineCount ?> sesi aktif</span>
            <span>Terakhir dimuat: <?= date('H:i:s') ?> WIB</span>
        </div>
    </section>
</div>

</div><!-- /#main-content -->

<script src="<?= htmlspecialchars(backend_asset('js/hotspot-active.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
</body>
</html>
