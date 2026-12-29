<?php
/**
 * ==========================================================================
 * static.php — Monitoring Client Static / AP (MikroTik Netwatch + Isolir)
 * Path    : simple/app/admin/mikrotik/static.php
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

/**
 * Parsing fleksibel comment Netwatch:
 * - "Nama / AP"
 * - "Nama | Info | i"
 * - "Nama"
 */
function parseNetwatchComment(string $comment, string $host): array
{
    $raw  = trim($comment);
    $nama = $raw !== '' ? $raw : $host;
    $ap   = '';
    $flagIsolir = false;

    if ($raw !== '') {
        if (str_contains($raw, '|')) {
            $parts = array_map('trim', explode('|', $raw));
            $nama  = $parts[0] !== '' ? $parts[0] : $host;
            $ap    = $parts[1] ?? '';
            foreach ($parts as $p) {
                $pl = strtolower($p);
                if ($pl === 'i' || str_contains($pl, 'isolir')) {
                    $flagIsolir = true;
                }
            }
        } elseif (str_contains($raw, '/')) {
            $parts = array_map('trim', explode('/', $raw, 2));
            $nama  = $parts[0] !== '' ? $parts[0] : $host;
            $ap    = $parts[1] ?? '';
        }

        if (preg_match('/\b(isolir|\(i\))\b/i', $raw)) {
            $flagIsolir = true;
        }
    }

    return [
        'nama'        => $nama,
        'ap'          => $ap,
        'flag_isolir' => $flagIsolir,
    ];
}

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken      = (string) $_SESSION['csrf_token'];
$successMessage = null;
$errorMessage   = null;

$isolationList = (defined('ISOLATION_LIST') && trim((string) ISOLATION_LIST) !== '')
    ? trim((string) ISOLATION_LIST)
    : 'isolir';

$initialFilter = strtolower(trim((string) ($_GET['filter'] ?? 'all')));
if (!in_array($initialFilter, ['all', 'up', 'down', 'isolir'], true)) {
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

/* ---------- AKSI POST (ISOLIR / AUTO / TOGGLE / ADD / EDIT / DELETE NETWATCH) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string) ($_POST['csrf_token'] ?? '');
    $action      = trim((string) ($_POST['action'] ?? ''));

    if (!hash_equals($csrfToken, $postedToken)) {
        $errorMessage = 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.';
    } elseif (in_array($action, ['isolir', 'auto', 'disable_nw', 'enable_nw', 'add_static', 'edit_static', 'delete_static'], true)) {
        $api = null;
        try {
            $api = $connectRouter();

            if ($action === 'isolir') {
                $host = trim((string) ($_POST['host'] ?? ''));
                $name = trim((string) ($_POST['name'] ?? $host));
                if ($host === '' || filter_var($host, FILTER_VALIDATE_IP) === false) {
                    throw new RuntimeException('IP Host tidak valid untuk diisolir.');
                }

                // Cek apakah sudah ada di address-list isolir
                $existing = $api->comm('/ip/firewall/address-list/print', [
                    '?list'    => $isolationList,
                    '?address' => $host,
                ]);
                if (!is_array($existing) || count($existing) === 0) {
                    $api->comm('/ip/firewall/address-list/add', [
                        'list'    => $isolationList,
                        'address' => $host,
                        'comment' => $name,
                    ]);
                }
                $successMessage = sprintf('Host %s (%s) berhasil dimasukkan ke daftar isolir [%s].', $name, $host, $isolationList);
            } elseif ($action === 'auto') {
                $host = trim((string) ($_POST['host'] ?? ''));
                $name = trim((string) ($_POST['name'] ?? $host));
                if ($host === '') {
                    throw new RuntimeException('IP Host tidak valid.');
                }

                $allLists = $api->comm('/ip/firewall/address-list/print', [
                    '.proplist' => '.id,list,address',
                ]);
                $removed = 0;
                if (is_array($allLists)) {
                    foreach ($allLists as $item) {
                        $addr = trim((string) ($item['address'] ?? ''));
                        $list = strtolower(trim((string) ($item['list'] ?? '')));
                        $isTargetList = ($list === strtolower($isolationList)) || str_contains($list, 'isolir');
                        if ($addr === $host && $isTargetList && !empty($item['.id'])) {
                            $api->comm('/ip/firewall/address-list/remove', ['.id' => (string) $item['.id']]);
                            $removed++;
                        }
                    }
                }
                $successMessage = sprintf('Isolir untuk %s (%s) dibuka (%d entri firewall dihapus).', $name, $host, $removed);
            } elseif ($action === 'disable_nw' || $action === 'enable_nw') {
                $nwId = trim((string) ($_POST['nw_id'] ?? ''));
                $name = trim((string) ($_POST['name'] ?? 'Host'));
                if ($nwId === '') {
                    throw new RuntimeException('ID Netwatch tidak valid.');
                }
                $api->comm('/tool/netwatch/set', [
                    '.id'      => $nwId,
                    'disabled' => $action === 'disable_nw' ? 'yes' : 'no',
                ]);
                $successMessage = $action === 'disable_nw'
                    ? "Monitoring Netwatch {$name} dijeda (disabled)."
                    : "Monitoring Netwatch {$name} diaktifkan kembali.";
            } elseif ($action === 'add_static' || $action === 'edit_static') {
                $nwId       = trim((string) ($_POST['nw_id'] ?? ''));
                $oldHost    = trim((string) ($_POST['old_host'] ?? ''));
                $oldName    = trim((string) ($_POST['old_name'] ?? ''));
                $name       = trim((string) ($_POST['name'] ?? ''));
                $host       = trim((string) ($_POST['host'] ?? ''));
                $interval   = trim((string) ($_POST['interval'] ?? '30s')) ?: '30s';
                $comment    = trim((string) ($_POST['comment'] ?? ''));
                $syncMode   = trim((string) ($_POST['sync_mode'] ?? 'none')); // none | simple | billing
                $qParent    = trim((string) ($_POST['queue_parent'] ?? '')) ?: mkDefaultQueueParent();
                $maxLimit   = trim((string) ($_POST['max_limit'] ?? '0/0'));
                $priceRaw   = trim((string) ($_POST['bill_price'] ?? '100000'));
                $dueDate    = trim((string) ($_POST['bill_due'] ?? date('Y-m-d', strtotime('+30 days'))));
                $billStatus = trim((string) ($_POST['bill_status'] ?? 't'));
                $billPhone  = trim((string) ($_POST['bill_phone'] ?? ''));

                if ($name === '') {
                    throw new RuntimeException('Nama client Static wajib diisi.');
                }
                if ($host === '' || filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                    throw new RuntimeException('IP Host harus berupa IPv4 valid (mis. 192.168.99.185).');
                }

                $syncNote = '';
                $qResult  = null;
                if (in_array($syncMode, ['simple', 'billing'], true)) {
                    $qResult = mkUpsertSimpleQueue($api, [
                        'parent'         => $qParent,
                        'ip'             => $host,
                        'old_ip'         => $oldHost !== '' ? $oldHost : $host,
                        'name'           => $name,
                        'old_name'       => $oldName !== '' ? $oldName : $name,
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
                } elseif ($comment === '') {
                    $comment = $name;
                }

                if ($action === 'add_static') {
                    $api->comm('/tool/netwatch/add', [
                        'host'     => $host,
                        'interval' => $interval,
                        'comment'  => $comment,
                    ]);
                    $successMessage = "Host Static {$name} ({$host}) berhasil ditambahkan{$syncNote}.";
                } else {
                    if ($nwId === '') {
                        throw new RuntimeException('ID Netwatch tidak valid.');
                    }
                    $api->comm('/tool/netwatch/set', [
                        '.id'      => $nwId,
                        'host'     => $host,
                        'interval' => $interval,
                        'comment'  => $comment,
                    ]);
                    $successMessage = "Host Static {$name} ({$host}) berhasil diperbarui{$syncNote}.";
                }
            } elseif ($action === 'delete_static') {
                $nwId      = trim((string) ($_POST['nw_id'] ?? ''));
                $host      = trim((string) ($_POST['host'] ?? ''));
                $name      = trim((string) ($_POST['name'] ?? $host));
                $delSimple = !empty($_POST['delete_simple']);
                $qParent   = mkDefaultQueueParent();

                if ($nwId === '') {
                    throw new RuntimeException('ID Netwatch tidak valid.');
                }
                $api->comm('/tool/netwatch/remove', ['.id' => $nwId]);

                $delNote = '';
                if ($delSimple) {
                    $removedQ = mkDeleteSimpleQueue($api, $host, $name, $qParent);
                    if ($removedQ !== null) {
                        $delNote = " & Simple Queue {$removedQ} ikut dihapus";
                    }
                }
                $successMessage = "Host Static {$name} ({$host}) berhasil dihapus{$delNote}.";
            }
        } catch (Throwable $e) {
            error_log('Static netwatch action error: ' . $e->getMessage());
            $errorMessage = $e->getMessage();
        } finally {
            if ($api instanceof RouterosAPI) {
                $api->disconnect();
            }
        }
    }
}

/* ---------- AMBIL DATA NETWATCH + ADDRESS-LIST ISOLIR ---------- */
$rows          = [];
$totalAll      = 0;
$totalUp       = 0;
$totalDown     = 0;
$totalIsolir   = 0;
$defaultParent = mkDefaultQueueParent();
$parentList    = [$defaultParent];
$nextQueueSeq  = 1;

$api = null;
try {
    $api = $connectRouter();

    $parentList   = mkLoadQueueParents($api, $defaultParent);
    $nextQueueSeq = mkNextQueueSequence($api, $defaultParent);

    $nwResult   = $api->comm('/tool/netwatch/print');
    $addrResult = $api->comm('/ip/firewall/address-list/print', [
        '.proplist' => 'list,address,disabled',
    ]);

    $isolatedIps = [];
    if (is_array($addrResult)) {
        foreach ($addrResult as $item) {
            $isDisabled = strtolower((string) ($item['disabled'] ?? 'false')) === 'true';
            if ($isDisabled) {
                continue;
            }
            $list = strtolower(trim((string) ($item['list'] ?? '')));
            $addr = trim((string) ($item['address'] ?? ''));
            if ($addr !== '' && ($list === strtolower($isolationList) || str_contains($list, 'isolir'))) {
                $isolatedIps[$addr] = (string) ($item['list'] ?? $isolationList);
            }
        }
    }

    if (is_array($nwResult)) {
        foreach ($nwResult as $nw) {
            $host = trim((string) ($nw['host'] ?? ''));
            if ($host === '') {
                continue;
            }

            $disabled = strtolower((string) ($nw['disabled'] ?? 'false')) === 'true';
            $status   = strtolower(trim((string) ($nw['status'] ?? 'unknown')));
            $parsed   = parseNetwatchComment((string) ($nw['comment'] ?? ''), $host);
            $isIsolir = isset($isolatedIps[$host]) || $parsed['flag_isolir'];
            $isUp     = !$disabled && $status === 'up';
            $isDown   = !$disabled && $status !== 'up';

            $totalAll++;
            if ($isUp) {
                $totalUp++;
            } elseif ($isDown) {
                $totalDown++;
            }
            if ($isIsolir) {
                $totalIsolir++;
            }

            $rows[] = [
                'id'        => (string) ($nw['.id'] ?? ''),
                'host'      => $host,
                'nama'      => $parsed['nama'],
                'ap'        => $parsed['ap'],
                'comment'   => trim((string) ($nw['comment'] ?? '')),
                'status'    => $disabled ? 'disabled' : ($isUp ? 'up' : 'down'),
                'since'     => trim((string) ($nw['since'] ?? '')) ?: '-',
                'interval'  => trim((string) ($nw['interval'] ?? '')),
                'disabled'  => $disabled,
                'is_isolir' => $isIsolir,
                'iso_list'  => $isolatedIps[$host] ?? ($parsed['flag_isolir'] ? 'comment' : ''),
            ];
        }
    }
} catch (Throwable $e) {
    error_log('Static netwatch list error: ' . $e->getMessage());
    if ($errorMessage === null) {
        $errorMessage = $e->getMessage();
    }
} finally {
    if ($api instanceof RouterosAPI) {
        $api->disconnect();
    }
}

// Urutkan: DOWN paling atas agar gangguan langsung terlihat, lalu UP, lalu Disabled
$weight = ['down' => 0, 'up' => 1, 'disabled' => 2];
usort($rows, static function (array $a, array $b) use ($weight): int {
    $wa = $weight[$a['status']] ?? 9;
    $wb = $weight[$b['status']] ?? 9;
    if ($wa !== $wb) {
        return $wa <=> $wb;
    }
    return strcasecmp($a['nama'], $b['nama']);
});

$upPct      = $totalAll > 0 ? round(($totalUp / $totalAll) * 100) : 0;
$routerName = (defined('ROUTER_NAME') && ROUTER_NAME !== '') ? ROUTER_NAME : (defined('ROUTER_HOST') ? ROUTER_HOST : 'MikroTik');

$pageTitle = 'Static / Netwatch Monitor';
$bodyClass = 'light';

$pageCss = 'css/mikrotik-static.css';
include __DIR__ . '/../../../partials/layout.php';
?>

<header class="mk-topbar">
    <div class="mk-title-group">
        <h1>📡 Static & Netwatch</h1>
        <span class="mk-router-chip">📡 <?= mtEsc($routerName) ?></span>
    </div>
    <div class="mk-nav-pills">
        <a href="<?= mtEsc(URL_PPPOE) ?>" class="mk-pill">🌐 PPPoE</a>
        <a href="<?= mtEsc(URL_STATIC_AP) ?>" class="mk-pill active">📡 Static / AP</a>
        <a href="<?= mtEsc(URL_ACS) ?>" class="mk-pill">🛰️ ACS</a>
        <button type="button" class="mk-pill" style="background:#16a34a;border-color:#16a34a;color:#fff;" onclick="openStaticModal('add')">➕ Tambah Static</button>
        <button type="button" class="mk-pill" id="btn-auto" onclick="toggleAutoRefresh()">⏱ Auto 30s</button>
        <button type="button" class="mk-pill" onclick="location.reload()">🔄 Refresh</button>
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

    <!-- 4 KARTU RINGKASAN -->
    <section class="kpi-grid">
        <button type="button" class="kpi-card c-all" onclick="setStatusFilter('all')">
            <div class="kpi-lbl">Total Host</div>
            <div class="kpi-val"><?= $totalAll ?></div>
            <div class="kpi-sub">List Isolir: <?= mtEsc($isolationList) ?></div>
        </button>

        <button type="button" class="kpi-card c-up" onclick="setStatusFilter('up')">
            <div class="kpi-lbl">UP / Normal</div>
            <div class="kpi-val"><?= $totalUp ?></div>
            <div class="kpi-sub"><?= $upPct ?>% online</div>
            <div class="health-bar"><div class="health-fill" style="width:<?= $upPct ?>%"></div></div>
        </button>

        <button type="button" class="kpi-card c-down" onclick="setStatusFilter('down')">
            <div class="kpi-lbl">DOWN / Gangguan</div>
            <div class="kpi-val"><?= $totalDown ?></div>
            <div class="kpi-sub"><?= $totalDown > 0 ? 'Perlu pengecekan segera' : 'Semua host normal' ?></div>
        </button>

        <button type="button" class="kpi-card c-isolir" onclick="setStatusFilter('isolir')">
            <div class="kpi-lbl">Terisolir</div>
            <div class="kpi-val"><?= $totalIsolir ?></div>
            <div class="kpi-sub">Akses dibatasi firewall</div>
        </button>
    </section>

    <!-- PANEL NETWATCH -->
    <section class="mk-panel">
        <div class="mk-toolbar">
            <input type="search" id="q" class="mk-input" placeholder="🔍 Cari nama client, AP, IP host, atau comment..." autocomplete="off">

            <div class="mk-nav-pills">
                <button type="button" class="mk-pill <?= $initialFilter === 'all' ? 'active' : '' ?>" data-st="all">Semua (<?= $totalAll ?>)</button>
                <button type="button" class="mk-pill <?= $initialFilter === 'down' ? 'active' : '' ?>" data-st="down">DOWN (<?= $totalDown ?>)</button>
                <button type="button" class="mk-pill <?= $initialFilter === 'up' ? 'active' : '' ?>" data-st="up">UP (<?= $totalUp ?>)</button>
                <button type="button" class="mk-pill <?= $initialFilter === 'isolir' ? 'active' : '' ?>" data-st="isolir">Terisolir (<?= $totalIsolir ?>)</button>
            </div>
        </div>

        <div class="mk-table-wrap">
            <table class="mk-table">
                <thead>
                    <tr>
                        <th>Host / Perangkat</th>
                        <th>IP Host</th>
                        <th>Status Real</th>
                        <th>Akses</th>
                        <th>Sejak (Since)</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr class="nw-row <?= $row['status'] === 'down' ? 'row-down' : '' ?>"
                            data-status="<?= mtEsc($row['status']) ?>"
                            data-isolir="<?= $row['is_isolir'] ? 'yes' : 'no' ?>"
                            data-search="<?= mtEsc(strtolower($row['nama'] . ' ' . $row['ap'] . ' ' . $row['host'] . ' ' . $row['comment'])) ?>">
                            <td>
                                <span class="u-name" role="button" tabindex="0"
                                      title="Klik untuk detail WiFi, ONT & Kredensial Router"
                                      onclick="openDeviceDetailModal(this)"
                                      onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openDeviceDetailModal(this);}"
                                      data-dev-type="static"
                                      data-dev-name="<?= mtEsc($row['nama']) ?>"
                                      data-dev-ip="<?= mtEsc($row['host']) ?>">
                                    <?= mtEsc($row['nama']) ?>
                                </span>
                                <span class="u-meta">
                                    <?= $row['ap'] !== '' ? 'AP/Info: ' . mtEsc($row['ap']) : ($row['interval'] !== '' ? 'Interval: ' . mtEsc($row['interval']) : 'Netwatch Host') ?>
                                </span>
                            </td>
                            <td>
                                <div class="ip-group">
                                    <a class="ip-chip" href="<?= mtEsc(BASE_URL . '/socks/' . rawurlencode($row['host']) . '/80/') ?>" target="_blank" rel="noopener noreferrer" title="Remote perangkat via SOCKS5 Proxy MikroTik">
                                        <?= mtEsc($row['host']) ?> ↗
                                    </a>
                                    <button type="button" class="btn-copy" onclick="copyText('<?= mtEsc($row['host']) ?>', this)" title="Salin IP">📋</button>
                                </div>
                            </td>
                            <td>
                                <?php if ($row['status'] === 'up'): ?>
                                    <span class="st-pill up"><span class="dot-live"></span> UP</span>
                                <?php elseif ($row['status'] === 'down'): ?>
                                    <span class="st-pill down"><span class="dot-live"></span> DOWN</span>
                                <?php else: ?>
                                    <span class="st-pill disabled"><span class="dot-live"></span> Dijeda</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($row['is_isolir']): ?>
                                    <span class="st-pill isolir">🚫 Terisolir</span>
                                <?php else: ?>
                                    <span class="st-pill normal">✔ Aktif</span>
                                <?php endif; ?>
                            </td>
                            <td style="white-space:nowrap;font-size:.8rem;color:var(--mk-muted);">
                                <?= mtEsc($row['since']) ?>
                            </td>
                            <td>
                                <div class="act-row">
                                    <?php if (!$row['is_isolir']): ?>
                                        <form method="post" class="act-form"
                                              data-title="Isolir Host Static?"
                                              data-text="IP <?= mtEsc($row['host']) ?> (<?= mtEsc($row['nama']) ?>) akan dimasukkan ke address-list <?= mtEsc($isolationList) ?>."
                                              data-confirm="Ya, Isolir"
                                              data-color="#d97706">
                                            <input type="hidden" name="csrf_token" value="<?= mtEsc($csrfToken) ?>">
                                            <input type="hidden" name="action" value="isolir">
                                            <input type="hidden" name="host" value="<?= mtEsc($row['host']) ?>">
                                            <input type="hidden" name="name" value="<?= mtEsc($row['nama']) ?>">
                                            <button type="submit" class="btn-act btn-iso">🚫 Isolir</button>
                                        </form>
                                    <?php else: ?>
                                        <form method="post" class="act-form"
                                              data-title="Buka Isolir?"
                                              data-text="Hapus <?= mtEsc($row['host']) ?> (<?= mtEsc($row['nama']) ?>) dari daftar isolir firewall?"
                                              data-confirm="Ya, Buka"
                                              data-color="#16a34a">
                                            <input type="hidden" name="csrf_token" value="<?= mtEsc($csrfToken) ?>">
                                            <input type="hidden" name="action" value="auto">
                                            <input type="hidden" name="host" value="<?= mtEsc($row['host']) ?>">
                                            <input type="hidden" name="name" value="<?= mtEsc($row['nama']) ?>">
                                            <button type="submit" class="btn-act btn-open">✔ Buka</button>
                                        </form>
                                    <?php endif; ?>

                                    <?php if ($row['id'] !== ''): ?>
                                        <button type="button" class="btn-act" style="background:#2563eb;color:#fff;"
                                                onclick="openStaticModal('edit', this)"
                                                data-id="<?= mtEsc($row['id']) ?>"
                                                data-name="<?= mtEsc($row['nama']) ?>"
                                                data-host="<?= mtEsc($row['host']) ?>"
                                                data-interval="<?= mtEsc($row['interval'] ?: '30s') ?>"
                                                data-comment="<?= mtEsc($row['comment']) ?>"
                                                title="Edit Static & Simple Queue">✏️ Edit</button>

                                        <form method="post" class="act-form"
                                              data-title="<?= $row['disabled'] ? 'Aktifkan Netwatch?' : 'Jeda Netwatch?' ?>"
                                              data-text="<?= $row['disabled'] ? 'Aktifkan kembali pemantauan ' : 'Jeda sementara pemantauan ' ?><?= mtEsc($row['nama']) ?>?"
                                              data-confirm="Lanjutkan"
                                              data-color="#2563eb">
                                            <input type="hidden" name="csrf_token" value="<?= mtEsc($csrfToken) ?>">
                                            <input type="hidden" name="action" value="<?= $row['disabled'] ? 'enable_nw' : 'disable_nw' ?>">
                                            <input type="hidden" name="nw_id" value="<?= mtEsc($row['id']) ?>">
                                            <input type="hidden" name="name" value="<?= mtEsc($row['nama']) ?>">
                                            <button type="submit" class="btn-act btn-mute" title="<?= $row['disabled'] ? 'Aktifkan monitoring' : 'Jeda monitoring' ?>">
                                                <?= $row['disabled'] ? '▶' : '⏸' ?>
                                            </button>
                                        </form>

                                        <form method="post" class="act-form-del"
                                              data-title="Hapus Host Static?"
                                              data-text="Hapus host Netwatch <?= mtEsc($row['nama']) ?> (<?= mtEsc($row['host']) ?>)?"
                                              data-host="<?= mtEsc($row['host']) ?>">
                                            <input type="hidden" name="csrf_token" value="<?= mtEsc($csrfToken) ?>">
                                            <input type="hidden" name="action" value="delete_static">
                                            <input type="hidden" name="nw_id" value="<?= mtEsc($row['id']) ?>">
                                            <input type="hidden" name="host" value="<?= mtEsc($row['host']) ?>">
                                            <input type="hidden" name="name" value="<?= mtEsc($row['nama']) ?>">
                                            <input type="hidden" name="delete_simple" value="0">
                                            <button type="submit" class="btn-act btn-iso" style="background:#e11d48;color:#fff;" title="Hapus host Static">🗑️</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <tr id="emptyRow" style="<?= count($rows) > 0 ? 'display:none;' : '' ?>">
                        <td colspan="6" class="empty-cell">Tidak ada host Netwatch yang sesuai filter.</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="mk-foot">
            <span id="visibleInfo">Menampilkan <?= count($rows) ?> dari <?= $totalAll ?> host</span>
            <span>Terakhir dimuat: <?= date('H:i:s') ?> WIB</span>
        </div>
    </section>
</div>

<!-- MODAL TAMBAH / EDIT STATIC + SINKRON SIMPLE / TAGIHAN BULANAN -->
<div class="modal fade" id="staticCrudModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered" role="document">
        <form method="post" class="modal-content" autocomplete="off" id="staticCrudForm">
            <div class="modal-header py-3">
                <h5 class="modal-title" id="staticModalTitle" style="font-weight:800;font-size:1rem;">➕ Tambah Client Static / AP</h5>
                <button type="button" class="close" data-dismiss="modal"><span>&times;</span></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= mtEsc($csrfToken) ?>">
                <input type="hidden" name="action" id="st-action" value="add_static">
                <input type="hidden" name="nw_id" id="st-id" value="">
                <input type="hidden" name="old_name" id="st-old-name" value="">
                <input type="hidden" name="old_host" id="st-old-host" value="">

                <div class="form-row">
                    <div class="col-md-5 form-group">
                        <label for="st-name">Nama Client / AP *</label>
                        <input id="st-name" name="name" class="form-control" required placeholder="Contoh: BUDI-SOKA" oninput="updateStaticQueuePreview()">
                    </div>
                    <div class="col-md-4 form-group">
                        <label for="st-host">IP Address (Target) *</label>
                        <input id="st-host" name="host" class="form-control" required placeholder="192.168.99.185" oninput="updateStaticQueuePreview()">
                    </div>
                    <div class="col-md-3 form-group">
                        <label for="st-interval">Interval Ping</label>
                        <input id="st-interval" name="interval" class="form-control" value="30s" placeholder="30s">
                    </div>
                    <div class="col-12 form-group">
                        <label for="st-comment">Comment Netwatch (kosong = otomatis no. urut)</label>
                        <input id="st-comment" name="comment" class="form-control" placeholder="Otomatis jika dikosongkan">
                    </div>
                </div>

                <hr>
                <div class="form-group mb-2">
                    <label style="font-weight:800;">🔗 Sinkronisasi Simple Queue / Tagihan Bulanan</label>
                    <select id="st-sync-mode" name="sync_mode" class="form-control" onchange="toggleStaticSyncFields()">
                        <option value="billing">✅ Masuk Simple Queue + Format Tagihan Bulanan (price | total | tgl | status | vou | wa)</option>
                        <option value="simple">📋 Masuk Simple Queue Biasa (No. urut otomatis + target IP)</option>
                        <option value="none">⛔ Hanya Netwatch Static (tanpa Simple Queue)</option>
                    </select>
                    <small class="text-muted" id="st-q-preview">Preview nama Simple: <b><?= (int) $nextQueueSeq ?>.NAMA</b></small>
                </div>

                <div id="st-sync-fields" class="form-row mt-2">
                    <div class="col-md-4 form-group">
                        <label for="st-parent">Parent Queue</label>
                        <select id="st-parent" name="queue_parent" class="form-control">
                            <?php foreach ($parentList as $par): ?>
                                <option value="<?= mtEsc($par) ?>" <?= $par === $defaultParent ? 'selected' : '' ?>><?= mtEsc($par) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-md-4 form-group">
                        <label for="st-max">Max Limit (Up/Down)</label>
                        <input id="st-max" name="max_limit" class="form-control" value="5M/10M" placeholder="5M/10M">
                    </div>
                    <div class="col-md-4 form-group st-bill-only">
                        <label for="st-price">Harga / Bulan (Rp)</label>
                        <input id="st-price" name="bill_price" type="number" min="0" step="1000" class="form-control" value="100000">
                    </div>
                    <div class="col-md-4 form-group st-bill-only mb-md-0">
                        <label for="st-due">Jatuh Tempo</label>
                        <input id="st-due" name="bill_due" type="date" class="form-control" value="<?= date('Y-m-d', strtotime('+30 days')) ?>">
                    </div>
                    <div class="col-md-4 form-group st-bill-only mb-md-0">
                        <label for="st-status">Status Tagihan</label>
                        <select id="st-status" name="bill_status" class="form-control">
                            <option value="t">t — Tertunda / Tagihan</option>
                            <option value="l">l — Lunas</option>
                            <option value="n">n — Notip</option>
                            <option value="!">! — Masa Tenggang</option>
                            <option value="i">i — Isolir</option>
                            <option value="b">b — Blokir</option>
                        </select>
                    </div>
                    <div class="col-md-4 form-group mb-0">
                        <label for="st-phone">No. WA Pelanggan</label>
                        <input id="st-phone" name="bill_phone" class="form-control" placeholder="08xxxxxxxxxx">
                    </div>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-secondary" data-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-sm btn-success font-weight-bold px-3">💾 Simpan Static</button>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/_device_modal.php'; ?>
</div><!-- /#main-content -->

<script>window.MK_STATIC_CFG = { initialFilter: <?= json_encode($initialFilter) ?>, nextSeq: <?= (int) $nextQueueSeq ?>, defaultParent: <?= json_encode($defaultParent) ?> };</script>
<script src="<?= htmlspecialchars(backend_asset('js/mikrotik-static.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
</body>
</html>
