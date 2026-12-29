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
require_once __DIR__ . '/_simple_sync.php';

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

/* ---------- AKSI POST (KICK / ENABLE / DISABLE / ADD / EDIT / DELETE) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string) ($_POST['csrf_token'] ?? '');
    $action      = trim((string) ($_POST['action'] ?? ''));

    if (!hash_equals($csrfToken, $postedToken)) {
        $errorMessage = 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.';
    } elseif (in_array($action, ['kick', 'disable', 'enable', 'add_pppoe', 'edit_pppoe', 'delete_pppoe'], true)) {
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
            } elseif ($action === 'add_pppoe' || $action === 'edit_pppoe') {
                $secretId    = trim((string) ($_POST['secret_id'] ?? ''));
                $oldName     = trim((string) ($_POST['old_name'] ?? ''));
                $oldRemote   = trim((string) ($_POST['old_remote'] ?? ''));
                $uname       = trim((string) ($_POST['username'] ?? ''));
                $password    = (string) ($_POST['password'] ?? '');
                $service     = trim((string) ($_POST['service'] ?? 'pppoe')) ?: 'pppoe';
                $profile     = trim((string) ($_POST['profile'] ?? 'default')) ?: 'default';
                $localAddr   = trim((string) ($_POST['local_address'] ?? ''));
                $remoteAddr  = trim((string) ($_POST['remote_address'] ?? ''));
                $comment     = trim((string) ($_POST['comment'] ?? ''));
                $syncMode    = trim((string) ($_POST['sync_mode'] ?? 'none')); // none | simple | billing
                $qParent     = trim((string) ($_POST['queue_parent'] ?? '')) ?: mkDefaultQueueParent();
                $maxLimit    = trim((string) ($_POST['max_limit'] ?? '0/0'));
                $priceRaw    = trim((string) ($_POST['bill_price'] ?? '100000'));
                $dueDate     = trim((string) ($_POST['bill_due'] ?? date('Y-m-d', strtotime('+30 days'))));
                $billStatus  = trim((string) ($_POST['bill_status'] ?? 't'));
                $billPhone   = trim((string) ($_POST['bill_phone'] ?? ''));

                if ($uname === '') {
                    throw new RuntimeException('Username PPPoE wajib diisi.');
                }
                if ($action === 'add_pppoe' && $password === '') {
                    throw new RuntimeException('Password PPPoE wajib diisi saat menambah akun baru.');
                }
                if ($remoteAddr !== '' && filter_var($remoteAddr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                    throw new RuntimeException('Remote Address harus berupa IPv4 valid (mis. 192.168.99.185).');
                }
                if ($localAddr !== '' && filter_var($localAddr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                    throw new RuntimeException('Local Address harus berupa IPv4 valid.');
                }

                // Tentukan comment PPPoE (jika sync billing/simple dan comment kosong, gunakan info urutan)
                $syncNote = '';
                $qResult  = null;
                if (in_array($syncMode, ['simple', 'billing'], true)) {
                    $qResult = mkUpsertSimpleQueue($api, [
                        'parent'         => $qParent,
                        'ip'             => $remoteAddr,
                        'old_ip'         => $oldRemote !== '' ? $oldRemote : $remoteAddr,
                        'name'           => $uname,
                        'old_name'       => $oldName !== '' ? $oldName : $uname,
                        'max_limit'      => $maxLimit,
                        'price'          => $priceRaw,
                        'due_date'       => $dueDate,
                        'status'         => $billStatus,
                        'phone'          => $billPhone,
                        'billing_format' => ($syncMode === 'billing'),
                    ]);
                    if ($comment === '') {
                        $comment = $qResult['name'];
                    }
                    $syncNote = sprintf(
                        ' & Simple Queue %s [%s → %s]',
                        $qResult['action'] === 'added' ? 'ditambahkan' : 'diperbarui',
                        $qResult['name'],
                        $qResult['target']
                    );
                }

                if ($action === 'add_pppoe') {
                    $args = [
                        'name'     => $uname,
                        'password' => $password,
                        'service'  => $service,
                        'profile'  => $profile,
                    ];
                    if ($localAddr !== '') {
                        $args['local-address'] = $localAddr;
                    }
                    if ($remoteAddr !== '') {
                        $args['remote-address'] = $remoteAddr;
                    }
                    if ($comment !== '') {
                        $args['comment'] = $comment;
                    }
                    $api->comm('/ppp/secret/add', $args);
                    $successMessage = "Akun PPPoE {$uname} berhasil ditambahkan{$syncNote}.";
                } else {
                    if ($secretId === '') {
                        throw new RuntimeException('ID secret PPPoE tidak valid.');
                    }
                    $args = [
                        '.id'     => $secretId,
                        'name'    => $uname,
                        'service' => $service,
                        'profile' => $profile,
                        'comment' => $comment,
                    ];
                    if ($password !== '') {
                        $args['password'] = $password;
                    }
                    if ($localAddr !== '') {
                        $args['local-address'] = $localAddr;
                    }
                    if ($remoteAddr !== '') {
                        $args['remote-address'] = $remoteAddr;
                    }
                    $api->comm('/ppp/secret/set', $args);
                    $successMessage = "Akun PPPoE {$uname} berhasil diperbarui{$syncNote}.";
                }
            } elseif ($action === 'delete_pppoe') {
                $secretId   = trim((string) ($_POST['secret_id'] ?? ''));
                $activeId   = trim((string) ($_POST['active_id'] ?? ''));
                $uname      = trim((string) ($_POST['username'] ?? ''));
                $remoteAddr = trim((string) ($_POST['remote_address'] ?? ''));
                $delSimple  = !empty($_POST['delete_simple']);
                $qParent    = mkDefaultQueueParent();

                if ($secretId === '') {
                    throw new RuntimeException('ID secret PPPoE tidak valid.');
                }
                $api->comm('/ppp/secret/remove', ['.id' => $secretId]);
                if ($activeId !== '') {
                    $api->comm('/ppp/active/remove', ['.id' => $activeId]);
                }
                $delNote = '';
                if ($delSimple) {
                    $removedQ = mkDeleteSimpleQueue($api, $remoteAddr, $uname, $qParent);
                    if ($removedQ !== null) {
                        $delNote = " & Simple Queue {$removedQ} ikut dihapus";
                    }
                }
                $successMessage = "Akun PPPoE {$uname} berhasil dihapus{$delNote}.";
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
$defaultParent = mkDefaultQueueParent();
$parentList    = [$defaultParent];
$nextQueueSeq  = 1;

$api = null;
try {
    $api = $connectRouter();

    $parentList   = mkLoadQueueParents($api, $defaultParent);
    $nextQueueSeq = mkNextQueueSequence($api, $defaultParent);

    $secretResult = $api->comm('/ppp/secret/print', [
        '.proplist' => '.id,name,service,profile,local-address,remote-address,disabled,last-logged-out,comment',
    ]);
    $pppProfiles = $api->comm('/ppp/profile/print', ['.proplist' => 'name']);
    if (is_array($pppProfiles)) {
        foreach ($pppProfiles as $pp) {
            $pn = trim((string) ($pp['name'] ?? ''));
            if ($pn !== '') {
                $profiles[$pn] = true;
            }
        }
    }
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
        <button type="button" class="mk-pill" style="background:#16a34a;border-color:#16a34a;color:#fff;" onclick="openPppoeModal('add')">➕ Tambah PPPoE</button>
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
                                        <button type="button" class="btn-act" style="background:#2563eb;color:#fff;"
                                                onclick="openPppoeModal('edit', this)"
                                                data-id="<?= mtEsc($row['id']) ?>"
                                                data-name="<?= mtEsc($row['name']) ?>"
                                                data-service="<?= mtEsc($row['service']) ?>"
                                                data-profile="<?= mtEsc($row['profile'] === '-' ? 'default' : $row['profile']) ?>"
                                                data-local="<?= mtEsc($row['local_address'] === '-' ? '' : $row['local_address']) ?>"
                                                data-remote="<?= mtEsc($row['remote_address'] === '-' ? '' : $row['remote_address']) ?>"
                                                data-comment="<?= mtEsc($row['comment']) ?>"
                                                title="Edit PPPoE & Simple Queue">✏️ Edit</button>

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

                                        <form method="post" class="act-form-del"
                                              data-title="Hapus Akun PPPoE?"
                                              data-text="Hapus akun PPPoE <?= mtEsc($row['name']) ?>?"
                                              data-remote="<?= mtEsc($row['remote_address'] === '-' ? '' : $row['remote_address']) ?>">
                                            <input type="hidden" name="csrf_token" value="<?= mtEsc($csrfToken) ?>">
                                            <input type="hidden" name="action" value="delete_pppoe">
                                            <input type="hidden" name="secret_id" value="<?= mtEsc($row['id']) ?>">
                                            <input type="hidden" name="active_id" value="<?= mtEsc($row['active_id']) ?>">
                                            <input type="hidden" name="username" value="<?= mtEsc($row['name']) ?>">
                                            <input type="hidden" name="remote_address" value="<?= mtEsc($row['remote_address'] === '-' ? '' : $row['remote_address']) ?>">
                                            <input type="hidden" name="delete_simple" value="0">
                                            <button type="submit" class="btn-act btn-dis" title="Hapus PPPoE">🗑️</button>
                                        </form>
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

<!-- MODAL TAMBAH / EDIT PPPoE + SINKRON SIMPLE / TAGIHAN BULANAN -->
<div class="modal fade" id="pppoeCrudModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered" role="document">
        <form method="post" class="modal-content" autocomplete="off" id="pppoeCrudForm">
            <div class="modal-header py-3">
                <h5 class="modal-title" id="pppoeModalTitle" style="font-weight:800;font-size:1rem;">➕ Tambah PPPoE Secret</h5>
                <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= mtEsc($csrfToken) ?>">
                <input type="hidden" name="action" id="pp-action" value="add_pppoe">
                <input type="hidden" name="secret_id" id="pp-id" value="">
                <input type="hidden" name="old_name" id="pp-old-name" value="">
                <input type="hidden" name="old_remote" id="pp-old-remote" value="">

                <div class="form-row">
                    <div class="col-md-6 form-group">
                        <label for="pp-name">Username PPPoE *</label>
                        <input id="pp-name" name="username" class="form-control" required placeholder="Contoh: BUDI-SOKA" oninput="updatePppQueuePreview()">
                    </div>
                    <div class="col-md-6 form-group">
                        <label for="pp-pass">Password <small id="pp-pass-hint">(wajib)</small></label>
                        <input id="pp-pass" name="password" type="text" class="form-control" placeholder="Password PPPoE">
                    </div>
                    <div class="col-md-4 form-group">
                        <label for="pp-service">Service</label>
                        <select id="pp-service" name="service" class="form-control">
                            <option value="pppoe">pppoe</option>
                            <option value="any">any</option>
                            <option value="l2tp">l2tp</option>
                            <option value="pptp">pptp</option>
                        </select>
                    </div>
                    <div class="col-md-4 form-group">
                        <label for="pp-profile">Profil PPP</label>
                        <input id="pp-profile" name="profile" list="pp-profile-list" class="form-control" value="default">
                        <datalist id="pp-profile-list">
                            <?php foreach ($profileList as $pf): ?>
                                <option value="<?= mtEsc($pf) ?>">
                            <?php endforeach; ?>
                        </datalist>
                    </div>
                    <div class="col-md-4 form-group">
                        <label for="pp-local">Local Address (Opsional)</label>
                        <input id="pp-local" name="local_address" class="form-control" placeholder="192.168.99.1">
                    </div>
                    <div class="col-md-6 form-group">
                        <label for="pp-remote">Remote Address / IP Target *</label>
                        <input id="pp-remote" name="remote_address" class="form-control" placeholder="Contoh: 192.168.99.185" oninput="updatePppQueuePreview()">
                    </div>
                    <div class="col-md-6 form-group">
                        <label for="pp-comment">Comment PPPoE (kosong = otomatis no. urut)</label>
                        <input id="pp-comment" name="comment" class="form-control" placeholder="Otomatis jika dikosongkan">
                    </div>
                </div>

                <hr>
                <div class="form-group mb-2">
                    <label style="font-weight:800;">🔗 Sinkronisasi Simple Queue / Tagihan Bulanan</label>
                    <select id="pp-sync-mode" name="sync_mode" class="form-control" onchange="togglePppSyncFields()">
                        <option value="billing">✅ Masuk Simple Queue + Format Tagihan Bulanan (price | total | tgl | status | vou | wa)</option>
                        <option value="simple">📋 Masuk Simple Queue Biasa (No. urut otomatis + target IP)</option>
                        <option value="none">⛔ Hanya PPPoE Secret (tanpa Simple Queue)</option>
                    </select>
                    <small class="text-muted" id="pp-q-preview">Preview nama Simple: <b><?= (int) $nextQueueSeq ?>.NAMA</b></small>
                </div>

                <div id="pp-sync-fields" class="form-row mt-2">
                    <div class="col-md-4 form-group">
                        <label for="pp-parent">Parent Queue</label>
                        <select id="pp-parent" name="queue_parent" class="form-control">
                            <?php foreach ($parentList as $par): ?>
                                <option value="<?= mtEsc($par) ?>" <?= $par === $defaultParent ? 'selected' : '' ?>><?= mtEsc($par) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4 form-group">
                        <label for="pp-max">Max Limit (Up/Down)</label>
                        <input id="pp-max" name="max_limit" class="form-control" value="5M/10M" placeholder="5M/10M">
                    </div>
                    <div class="col-md-4 form-group pp-bill-only">
                        <label for="pp-price">Harga / Bulan (Rp)</label>
                        <input id="pp-price" name="bill_price" type="number" min="0" step="1000" class="form-control" value="100000">
                    </div>
                    <div class="col-md-4 form-group pp-bill-only mb-md-0">
                        <label for="pp-due">Jatuh Tempo</label>
                        <input id="pp-due" name="bill_due" type="date" class="form-control" value="<?= date('Y-m-d', strtotime('+30 days')) ?>">
                    </div>
                    <div class="col-md-4 form-group pp-bill-only mb-md-0">
                        <label for="pp-status">Status Tagihan</label>
                        <select id="pp-status" name="bill_status" class="form-control">
                            <option value="t">t — Tertunda / Tagihan</option>
                            <option value="l">l — Lunas</option>
                            <option value="n">n — Notip</option>
                            <option value="!">! — Masa Tenggang</option>
                            <option value="i">i — Isolir</option>
                            <option value="b">b — Blokir</option>
                        </select>
                    </div>
                    <div class="col-md-4 form-group mb-0">
                        <label for="pp-phone">No. WA Pelanggan</label>
                        <input id="pp-phone" name="bill_phone" class="form-control" placeholder="08xxxxxxxxxx">
                    </div>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-secondary" data-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-sm btn-success font-weight-bold px-3">💾 Simpan PPPoE</button>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/_device_modal.php'; ?>
</div><!-- /#main-content -->

<script>window.MK_PPPOE_CFG = { initialFilter: <?= json_encode($initialFilter) ?>, nextSeq: <?= (int) $nextQueueSeq ?>, defaultParent: <?= json_encode($defaultParent) ?> };</script>
<script src="<?= htmlspecialchars(backend_asset('js/mikrotik-pppoe.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
</body>
</html>
