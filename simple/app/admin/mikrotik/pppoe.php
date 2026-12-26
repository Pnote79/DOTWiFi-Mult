<?php
/**
 * ==========================================================================
 * pppoe.php — Monitoring & Manajemen PPPoE Secrets MikroTik
 * Path    : simple/app/admin/mikrotik/pppoe.php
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

function mtEsc(string|int|float|null $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken      = (string) $_SESSION['csrf_token'];
$successMessage = null;
$errorMessage   = null;

$initialFilter = strtolower(trim((string) ($_GET['filter'] ?? 'all')));
if (!in_array($initialFilter, ['all', 'online', 'offline', 'disabled'], true)) {
    $initialFilter = 'all';
}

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

/* ---------- AKSI POST (KICK / ENABLE / DISABLE) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string) ($_POST['csrf_token'] ?? '');
    $action      = trim((string) ($_POST['action'] ?? ''));

    if (!hash_equals($csrfToken, $postedToken)) {
        $errorMessage = 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.';
    } elseif (in_array($action, ['kick', 'disable', 'enable'], true)) {
        $api = null;
        try {
            $api = $connectRouter();

            if ($action === 'kick') {
                $activeId = trim((string) ($_POST['active_id'] ?? ''));
                $uname    = trim((string) ($_POST['username'] ?? ''));
                if ($activeId === '') {
                    throw new RuntimeException('ID sesi aktif PPPoE tidak valid.');
                }
                $api->comm('/ppp/active/remove', ['.id' => $activeId]);
                $successMessage = 'Sesi aktif PPPoE ' . ($uname !== '' ? $uname : $activeId) . ' berhasil diputus (re-dial).';
            } elseif ($action === 'disable' || $action === 'enable') {
                $secretId = trim((string) ($_POST['secret_id'] ?? ''));
                $activeId = trim((string) ($_POST['active_id'] ?? ''));
                $uname    = trim((string) ($_POST['username'] ?? ''));
                if ($secretId === '') {
                    throw new RuntimeException('ID secret PPPoE tidak valid.');
                }
                $api->comm('/ppp/secret/set', [
                    '.id'      => $secretId,
                    'disabled' => $action === 'disable' ? 'yes' : 'no',
                ]);
                if ($action === 'disable' && $activeId !== '') {
                    $api->comm('/ppp/active/remove', ['.id' => $activeId]);
                }
                $successMessage = $action === 'disable'
                    ? 'Akun PPPoE ' . ($uname ?: $secretId) . ' berhasil dinonaktifkan.'
                    : 'Akun PPPoE ' . ($uname ?: $secretId) . ' berhasil diaktifkan kembali.';
            }
        } catch (Throwable $e) {
            error_log('PPPoE action error: ' . $e->getMessage());
            $errorMessage = $e->getMessage();
        } finally {
            if ($api instanceof RouterosAPI) {
                $api->disconnect();
            }
        }
    }
}

/* ---------- AMBIL DATA PPPoE ---------- */
$rows          = [];
$profiles      = [];
$totalSecrets  = 0;
$totalOnline   = 0;
$totalOffline  = 0;
$totalDisabled = 0;

$api = null;
try {
    $api = $connectRouter();

    $secretResult = $api->comm('/ppp/secret/print', [
        '.proplist' => '.id,name,service,profile,local-address,remote-address,disabled,last-logged-out,comment',
    ]);
    $activeResult = $api->comm('/ppp/active/print', [
        '.proplist' => '.id,name,service,caller-id,address,uptime',
    ]);

    $activeMap = [];
    if (is_array($activeResult)) {
        foreach ($activeResult as $sess) {
            $sName = trim((string) ($sess['name'] ?? ''));
            if ($sName !== '') {
                $activeMap[$sName] = [
                    'active_id' => (string) ($sess['.id'] ?? ''),
                    'address'   => trim((string) ($sess['address'] ?? '')),
                    'caller_id' => trim((string) ($sess['caller-id'] ?? '')),
                    'uptime'    => trim((string) ($sess['uptime'] ?? '')),
                    'service'   => trim((string) ($sess['service'] ?? '')),
                ];
            }
        }
    }

    if (is_array($secretResult)) {
        foreach ($secretResult as $secret) {
            $name = trim((string) ($secret['name'] ?? ''));
            if ($name === '') {
                continue;
            }

            $disabled = strtolower((string) ($secret['disabled'] ?? 'false')) === 'true';
            $act      = $activeMap[$name] ?? null;
            $online   = $act !== null && !$disabled;

            $totalSecrets++;
            if ($disabled) {
                $totalDisabled++;
                $statusKey = 'disabled';
            } elseif ($online) {
                $totalOnline++;
                $statusKey = 'online';
            } else {
                $totalOffline++;
                $statusKey = 'offline';
            }

            $profile = trim((string) ($secret['profile'] ?? 'default'));
            if ($profile !== '') {
                $profiles[$profile] = true;
            }

            $remoteAddr = trim((string) ($secret['remote-address'] ?? ''));
            $liveIp     = $act['address'] ?? '';
            $displayIp  = $liveIp !== '' ? $liveIp : ($remoteAddr !== '' ? $remoteAddr : '-');
            $lastLogout = trim((string) ($secret['last-logged-out'] ?? ''));

            $rows[] = [
                'id'            => (string) ($secret['.id'] ?? ''),
                'active_id'     => $act['active_id'] ?? '',
                'name'          => $name,
                'service'       => trim((string) ($secret['service'] ?? 'pppoe')) ?: 'pppoe',
                'profile'       => $profile ?: '-',
                'local_address' => trim((string) ($secret['local-address'] ?? '')) ?: '-',
                'remote_address'=> $remoteAddr !== '' ? $remoteAddr : '-',
                'ip'            => $displayIp,
                'caller_id'     => $act['caller_id'] ?? '',
                'uptime'        => $act['uptime'] ?? '',
                'last_logout'   => ($lastLogout !== '' && $lastLogout !== 'jan/01/1970 00:00:00') ? $lastLogout : '-',
                'comment'       => trim((string) ($secret['comment'] ?? '')),
                'disabled'      => $disabled,
                'online'        => $online,
                'status'        => $statusKey,
            ];
        }
    }
} catch (Throwable $e) {
    error_log('PPPoE list error: ' . $e->getMessage());
    if ($errorMessage === null) {
        $errorMessage = $e->getMessage();
    }
} finally {
    if ($api instanceof RouterosAPI) {
        $api->disconnect();
    }
}

// Urutkan: Online dulu, lalu Offline, lalu Nonaktif; nama A-Z
$orderWeight = ['online' => 0, 'offline' => 1, 'disabled' => 2];
usort($rows, static function (array $a, array $b) use ($orderWeight): int {
    $wa = $orderWeight[$a['status']] ?? 9;
    $wb = $orderWeight[$b['status']] ?? 9;
    if ($wa !== $wb) {
        return $wa <=> $wb;
    }
    return strcasecmp($a['name'], $b['name']);
});

$profileList = array_keys($profiles);
sort($profileList, SORT_NATURAL | SORT_FLAG_CASE);

$onlinePct  = $totalSecrets > 0 ? round(($totalOnline / $totalSecrets) * 100) : 0;
$routerName = (defined('ROUTER_NAME') && ROUTER_NAME !== '') ? ROUTER_NAME : (defined('ROUTER_HOST') ? ROUTER_HOST : 'MikroTik');

$pageTitle = 'PPPoE Secrets';
$bodyClass = 'light';

$pageCss = 'css/mikrotik-pppoe.css';
include __DIR__ . '/../../../partials/layout.php';
?>

<header class="mk-topbar">
    <div class="mk-title-group">
        <h1>🌐 PPPoE Monitor</h1>
        <span class="mk-router-chip">📡 <?= mtEsc($routerName) ?></span>
    </div>
    <div class="mk-nav-pills">
        <a href="<?= mtEsc(URL_PPPOE) ?>" class="mk-pill active">🌐 PPPoE</a>
        <a href="<?= mtEsc(URL_STATIC_AP) ?>" class="mk-pill">📡 Static / AP</a>
        <a href="<?= mtEsc(URL_ACS) ?>" class="mk-pill">🛰️ ACS</a>
        <button type="button" class="mk-pill" onclick="location.reload()" title="Muat ulang data">🔄 Refresh</button>
    </div>
</header>

<div class="mk-wrap">
    <?php if ($successMessage !== null): ?>
        <div class="mk-alert success" role="alert">
            <span>✅ <?= mtEsc($successMessage) ?></span>
        </div>
    <?php endif; ?>

    <?php if ($errorMessage !== null): ?>
        <div class="mk-alert error" role="alert">
            <span>⚠️ <?= mtEsc($errorMessage) ?></span>
            <a href="<?= mtEsc(URL_SETTINGS) ?>" class="mk-pill">⚙️ Cek Pengaturan Router</a>
        </div>
    <?php endif; ?>

    <!-- 4 KARTU RINGKASAN (KLIK UNTUK FILTER) -->
    <section class="kpi-grid">
        <button type="button" class="kpi-card c-all" onclick="setStatusFilter('all')">
            <div class="kpi-lbl">Total Secret</div>
            <div class="kpi-val"><?= $totalSecrets ?></div>
            <div class="kpi-sub"><?= count($profileList) ?> profil aktif</div>
        </button>

        <button type="button" class="kpi-card c-online" onclick="setStatusFilter('online')">
            <div class="kpi-lbl">Online</div>
            <div class="kpi-val"><?= $totalOnline ?></div>
            <div class="kpi-sub"><?= $onlinePct ?>% terhubung</div>
            <div class="health-bar"><div class="health-fill" style="width:<?= $onlinePct ?>%"></div></div>
        </button>

        <button type="button" class="kpi-card c-offline" onclick="setStatusFilter('offline')">
            <div class="kpi-lbl">Offline</div>
            <div class="kpi-val"><?= $totalOffline ?></div>
            <div class="kpi-sub">Secret aktif belum dial</div>
        </button>

        <button type="button" class="kpi-card c-disabled" onclick="setStatusFilter('disabled')">
            <div class="kpi-lbl">Nonaktif</div>
            <div class="kpi-val"><?= $totalDisabled ?></div>
            <div class="kpi-sub">Secret di-disable</div>
        </button>
    </section>

    <!-- PANEL DAFTAR PPPoE -->
    <section class="mk-panel">
        <div class="mk-toolbar">
            <div class="mk-search-group">
                <input type="search" id="q" class="mk-input" placeholder="🔍 Cari username, IP, MAC, profil, atau catatan..." autocomplete="off">
                <?php if ($profileList): ?>
                    <select id="profileFilter" class="mk-select" aria-label="Filter Profil">
                        <option value="">Semua Profil</option>
                        <?php foreach ($profileList as $pf): ?>
                            <option value="<?= mtEsc($pf) ?>"><?= mtEsc($pf) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
            </div>

            <div class="mk-nav-pills">
                <button type="button" class="mk-pill <?= $initialFilter === 'all' ? 'active' : '' ?>" data-st="all">Semua (<?= $totalSecrets ?>)</button>
                <button type="button" class="mk-pill <?= $initialFilter === 'online' ? 'active' : '' ?>" data-st="online">Online (<?= $totalOnline ?>)</button>
                <button type="button" class="mk-pill <?= $initialFilter === 'offline' ? 'active' : '' ?>" data-st="offline">Offline (<?= $totalOffline ?>)</button>
                <button type="button" class="mk-pill <?= $initialFilter === 'disabled' ? 'active' : '' ?>" data-st="disabled">Nonaktif (<?= $totalDisabled ?>)</button>
            </div>
        </div>

        <div class="mk-table-wrap">
            <table class="mk-table">
                <thead>
                    <tr>
                        <th>Akun PPPoE</th>
                        <th>Status</th>
                        <th>Profil</th>
                        <th>IP Address</th>
                        <th>Uptime / Logout</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row):
                        $hasLiveIp = $row['ip'] !== '-' && filter_var($row['ip'], FILTER_VALIDATE_IP) !== false;
                    ?>
                        <tr class="pppoe-row"
                            data-status="<?= mtEsc($row['status']) ?>"
                            data-profile="<?= mtEsc($row['profile']) ?>"
                            data-search="<?= mtEsc(strtolower($row['name'] . ' ' . $row['ip'] . ' ' . $row['remote_address'] . ' ' . $row['caller_id'] . ' ' . $row['profile'] . ' ' . $row['comment'])) ?>">
                            <td>
                                <span class="u-name" role="button" tabindex="0"
                                      title="Klik untuk detail PPPoE, WiFi, ONT & Kredensial Router"
                                      onclick="openDeviceDetailModal(this)"
                                      onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openDeviceDetailModal(this);}"
                                      data-dev-type="pppoe"
                                      data-dev-name="<?= mtEsc($row['name']) ?>"
                                      data-dev-ip="<?= mtEsc($hasLiveIp ? $row['ip'] : ($row['remote_address'] ?: '')) ?>">
                                    <?= mtEsc($row['name']) ?>
                                </span>
                                <span class="u-meta">
                                    <?= mtEsc($row['service']) ?>
                                    <?= $row['caller_id'] !== '' ? ' · ' . mtEsc($row['caller_id']) : '' ?>
                                    <?= $row['comment'] !== '' ? ' · ' . mtEsc($row['comment']) : '' ?>
                                </span>
                            </td>
                            <td>
                                <?php if ($row['status'] === 'online'): ?>
                                    <span class="st-pill online"><span class="dot-live"></span> Online</span>
                                <?php elseif ($row['status'] === 'disabled'): ?>
                                    <span class="st-pill disabled"><span class="dot-live"></span> Nonaktif</span>
                                <?php else: ?>
                                    <span class="st-pill offline"><span class="dot-live"></span> Offline</span>
                                <?php endif; ?>
                            </td>
                            <td><span class="prof-tag"><?= mtEsc($row['profile']) ?></span></td>
                            <td>
                                <?php if ($hasLiveIp): ?>
                                    <a class="ip-chip" href="<?= mtEsc(BASE_URL . '/socks/' . rawurlencode($row['ip']) . '/80/') ?>" target="_blank" rel="noopener noreferrer" title="Remote perangkat via SOCKS5 Proxy MikroTik">
                                        <?= mtEsc($row['ip']) ?> ↗
                                    </a>
                                <?php else: ?>
                                    <span style="color:var(--mk-muted);"><?= mtEsc($row['ip']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td style="white-space:nowrap;">
                                <?php if ($row['online']): ?>
                                    <span style="font-weight:700;color:#16a34a;">⏱ <?= mtEsc($row['uptime'] ?: 'Aktif') ?></span>
                                <?php else: ?>
                                    <span style="font-size:.8rem;color:var(--mk-muted);"><?= mtEsc($row['last_logout']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="act-row">
                                    <?php if ($row['online'] && $row['active_id'] !== ''): ?>
                                        <form method="post" class="act-form"
                                              data-title="Putus Sesi PPPoE?"
                                              data-text="User <?= mtEsc($row['name']) ?> akan diputus sementara agar re-dial ulang."
                                              data-confirm="Ya, Kick"
                                              data-color="#f59e0b">
                                            <input type="hidden" name="csrf_token" value="<?= mtEsc($csrfToken) ?>">
                                            <input type="hidden" name="action" value="kick">
                                            <input type="hidden" name="active_id" value="<?= mtEsc($row['active_id']) ?>">
                                            <input type="hidden" name="username" value="<?= mtEsc($row['name']) ?>">
                                            <button type="submit" class="btn-act btn-kick" title="Putus sesi aktif">⚡ Kick</button>
                                        </form>
                                    <?php endif; ?>

                                    <?php if ($row['id'] !== ''): ?>
                                        <?php if (!$row['disabled']): ?>
                                            <form method="post" class="act-form"
                                                  data-title="Nonaktifkan Akun?"
                                                  data-text="Akun PPPoE <?= mtEsc($row['name']) ?> akan di-disable dan sesi aktifnya diputus."
                                                  data-confirm="Ya, Disable"
                                                  data-color="#e11d48">
                                                <input type="hidden" name="csrf_token" value="<?= mtEsc($csrfToken) ?>">
                                                <input type="hidden" name="action" value="disable">
                                                <input type="hidden" name="secret_id" value="<?= mtEsc($row['id']) ?>">
                                                <input type="hidden" name="active_id" value="<?= mtEsc($row['active_id']) ?>">
                                                <input type="hidden" name="username" value="<?= mtEsc($row['name']) ?>">
                                                <button type="submit" class="btn-act btn-dis">Disable</button>
                                            </form>
                                        <?php else: ?>
                                            <form method="post" class="act-form"
                                                  data-title="Aktifkan Akun?"
                                                  data-text="Akun PPPoE <?= mtEsc($row['name']) ?> akan diaktifkan kembali."
                                                  data-confirm="Ya, Enable"
                                                  data-color="#16a34a">
                                                <input type="hidden" name="csrf_token" value="<?= mtEsc($csrfToken) ?>">
                                                <input type="hidden" name="action" value="enable">
                                                <input type="hidden" name="secret_id" value="<?= mtEsc($row['id']) ?>">
                                                <input type="hidden" name="username" value="<?= mtEsc($row['name']) ?>">
                                                <button type="submit" class="btn-act btn-en">Enable</button>
                                            </form>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <tr id="emptyRow" style="<?= count($rows) > 0 ? 'display:none;' : '' ?>">
                        <td colspan="6" class="empty-cell">Tidak ada akun PPPoE yang sesuai filter.</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="mk-foot">
            <span id="visibleInfo">Menampilkan <?= count($rows) ?> dari <?= $totalSecrets ?> akun</span>
            <span>Terakhir dimuat: <?= date('H:i:s') ?> WIB</span>
        </div>
    </section>
</div>

<?php include __DIR__ . '/_device_modal.php'; ?>
</div><!-- /#main-content -->

<script>window.MK_PPPOE_CFG = { initialFilter: <?= json_encode($initialFilter) ?> };</script>
<script src="<?= htmlspecialchars(backend_asset('js/mikrotik-pppoe.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
</body>
</html>
