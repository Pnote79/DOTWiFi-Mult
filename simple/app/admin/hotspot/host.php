<?php
/**
 * ==========================================================================
 * host.php — Monitoring Hotspot Hosts (MikroTik /ip/hotspot/host)
 * Path    : simple/app/admin/hotspot/host.php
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

$initialFilter = strtolower(trim((string) ($_GET['filter'] ?? 'all')));
if (!in_array($initialFilter, ['all', 'authorized', 'bypassed', 'guest'], true)) {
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

/* ---------- AKSI POST: REMOVE HOST / MAKE BINDING ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string) ($_POST['csrf_token'] ?? '');
    $action      = trim((string) ($_POST['action'] ?? ''));

    if (!hash_equals($csrfToken, $postedToken)) {
        $errorMessage = 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.';
    } elseif ($action === 'remove_host') {
        $hostId = trim((string) ($_POST['host_id'] ?? ''));
        $label  = trim((string) ($_POST['label'] ?? 'Host'));
        if ($hostId === '') {
            $errorMessage = 'ID host tidak valid.';
        } else {
            $api = null;
            try {
                $api = $connectRouter();
                $api->comm('/ip/hotspot/host/remove', ['.id' => $hostId]);
                $successMessage = "Host {$label} berhasil dihapus dari daftar Hotspot Host.";
            } catch (Throwable $e) {
                error_log('Hotspot host remove error: ' . $e->getMessage());
                $errorMessage = $e->getMessage();
            } finally {
                if ($api instanceof RouterosAPI) {
                    $api->disconnect();
                }
            }
        }
    } elseif ($action === 'make_binding') {
        $mac       = strtoupper(trim((string) ($_POST['mac_address'] ?? '')));
        $addr      = trim((string) ($_POST['address'] ?? ''));
        $toAddr    = trim((string) ($_POST['to_address'] ?? ''));
        $server    = trim((string) ($_POST['server'] ?? 'all')) ?: 'all';
        $type      = strtolower(trim((string) ($_POST['type'] ?? 'bypassed')));
        $comment   = trim((string) ($_POST['comment'] ?? ''));

        if (!in_array($type, ['bypassed', 'blocked', 'regular'], true)) {
            $type = 'bypassed';
        }
        if ($mac === '' && $addr === '') {
            $errorMessage = 'MAC Address atau IP Address wajib diisi.';
        } else {
            $api = null;
            try {
                $api = $connectRouter();
                $params = [
                    'type'   => $type,
                    'server' => $server,
                ];
                if ($mac !== '') {
                    $params['mac-address'] = $mac;
                }
                if ($addr !== '') {
                    $params['address'] = $addr;
                }
                if ($toAddr !== '') {
                    $params['to-address'] = $toAddr;
                }
                if ($comment !== '') {
                    $params['comment'] = $comment;
                }

                $api->comm('/ip/hotspot/ip-binding/add', $params);
                $successMessage = sprintf(
                    'IP Binding (%s) untuk %s berhasil ditambahkan.',
                    strtoupper($type),
                    $mac !== '' ? $mac : $addr
                );
            } catch (Throwable $e) {
                error_log('Hotspot host make_binding error: ' . $e->getMessage());
                $errorMessage = $e->getMessage();
            } finally {
                if ($api instanceof RouterosAPI) {
                    $api->disconnect();
                }
            }
        }
    }
}

/* ---------- AMBIL DATA HOTSPOT HOSTS ---------- */
$rows            = [];
$servers         = [];
$totalHosts      = 0;
$totalAuthorized = 0;
$totalBypassed   = 0;
$totalGuest      = 0;

$api = null;
try {
    $api = $connectRouter();

    $rawHosts = $api->comm('/ip/hotspot/host/print', [
        '.proplist' => '.id,mac-address,address,to-address,server,uptime,idle-time,bytes-in,bytes-out,authorized,bypassed,comment',
    ]);
    $rawLeases = $api->comm('/ip/dhcp-server/lease/print', [
        '.proplist' => 'mac-address,active-mac-address,host-name',
    ]);
    $rawActive = $api->comm('/ip/hotspot/active/print', [
        '.proplist' => 'mac-address,user',
    ]);
    $rawBindings = $api->comm('/ip/hotspot/ip-binding/print', [
        '.proplist' => 'mac-address,type,disabled',
    ]);

    $leaseMap = [];
    if (is_array($rawLeases)) {
        foreach ($rawLeases as $l) {
            $hn = trim((string) ($l['host-name'] ?? ''));
            if ($hn === '') {
                continue;
            }
            foreach (['active-mac-address', 'mac-address'] as $k) {
                $m = strtoupper(trim((string) ($l[$k] ?? '')));
                if ($m !== '') {
                    $leaseMap[$m] = $hn;
                }
            }
        }
    }

    $activeByMac = [];
    if (is_array($rawActive)) {
        foreach ($rawActive as $a) {
            $m = strtoupper(trim((string) ($a['mac-address'] ?? '')));
            $u = trim((string) ($a['user'] ?? ''));
            if ($m !== '' && $u !== '') {
                $activeByMac[$m] = $u;
            }
        }
    }

    $bindingByMac = [];
    if (is_array($rawBindings)) {
        foreach ($rawBindings as $b) {
            $m = strtoupper(trim((string) ($b['mac-address'] ?? '')));
            if ($m !== '' && strtolower((string) ($b['disabled'] ?? 'false')) !== 'true') {
                $bindingByMac[$m] = strtolower((string) ($b['type'] ?? 'regular'));
            }
        }
    }

    if (is_array($rawHosts)) {
        foreach ($rawHosts as $h) {
            $mac    = strtoupper(trim((string) ($h['mac-address'] ?? '')));
            $addr   = trim((string) ($h['address'] ?? '-'));
            $toAddr = trim((string) ($h['to-address'] ?? $addr));
            $server = trim((string) ($h['server'] ?? 'hotspot')) ?: 'hotspot';
            $isAuth = strtolower((string) ($h['authorized'] ?? 'false')) === 'true';
            $isByp  = strtolower((string) ($h['bypassed'] ?? 'false')) === 'true';

            if ($isByp) {
                $status = 'bypassed';
                $totalBypassed++;
            } elseif ($isAuth) {
                $status = 'authorized';
                $totalAuthorized++;
            } else {
                $status = 'guest';
                $totalGuest++;
            }
            $totalHosts++;
            $servers[$server] = true;

            $bUp   = (int) ($h['bytes-in'] ?? 0);
            $bDown = (int) ($h['bytes-out'] ?? 0);

            $rows[] = [
                'id'           => (string) ($h['.id'] ?? ''),
                'mac'          => $mac !== '' ? $mac : '-',
                'address'      => $addr,
                'to_address'   => $toAddr,
                'server'       => $server,
                'hostname'     => $leaseMap[$mac] ?? 'Unknown Device',
                'active_user'  => $activeByMac[$mac] ?? '',
                'binding_type' => $bindingByMac[$mac] ?? '',
                'status'       => $status,
                'uptime'       => trim((string) ($h['uptime'] ?? '-')) ?: '-',
                'idle'         => trim((string) ($h['idle-time'] ?? '-')) ?: '-',
                'down'         => $bDown,
                'up'           => $bUp,
                'comment'      => trim((string) ($h['comment'] ?? '')),
            ];
        }
    }
} catch (Throwable $e) {
    error_log('Hotspot host list error: ' . $e->getMessage());
    if ($errorMessage === null) {
        $errorMessage = $e->getMessage();
    }
} finally {
    if ($api instanceof RouterosAPI) {
        $api->disconnect();
    }
}

// Urutkan: Bypassed -> Authorized -> Belum Login, lalu trafik tertinggi
$order = ['bypassed' => 0, 'authorized' => 1, 'guest' => 2];
usort($rows, static function (array $a, array $b) use ($order): int {
    $wa = $order[$a['status']] ?? 9;
    $wb = $order[$b['status']] ?? 9;
    if ($wa !== $wb) {
        return $wa <=> $wb;
    }
    return ($b['down'] + $b['up']) <=> ($a['down'] + $a['up']);
});

$serverList = array_keys($servers);
sort($serverList, SORT_NATURAL | SORT_FLAG_CASE);
$routerName = (defined('ROUTER_NAME') && ROUTER_NAME !== '') ? ROUTER_NAME : (defined('ROUTER_HOST') ? ROUTER_HOST : 'MikroTik');

$pageTitle = 'Hotspot Host';
$bodyClass = 'light';

$pageCss = 'css/hotspot-host.css';
include __DIR__ . '/../../../partials/layout.php';
?>

<header class="hs-topbar">
    <div class="hs-title-group">
        <h1>🖥️ Hotspot Host</h1>
        <span class="hs-chip">📡 <?= hsEsc($routerName) ?></span>
    </div>
    <div class="hs-nav">
        <a href="<?= hsEsc(URL_HOTSPOT_ACTIVE) ?>" class="hs-pill">⚡ User Aktif</a>
        <a href="<?= hsEsc(URL_HOTSPOT_USER) ?>" class="hs-pill">🎟️ User</a>
        <a href="<?= hsEsc(URL_HOTSPOT_PROFILE) ?>" class="hs-pill">🎛️ Profil</a>
        <a href="<?= hsEsc(URL_HOTSPOT_HOST) ?>" class="hs-pill active">🖥️ Host</a>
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

    <!-- 4 KARTU KPI -->
    <section class="kpi-grid">
        <button type="button" class="kpi-card c-all" onclick="setStatusFilter('all')">
            <div class="kpi-lbl">Total Host</div>
            <div class="kpi-val"><?= $totalHosts ?></div>
            <div class="kpi-sub">Perangkat terdeteksi di hotspot</div>
        </button>
        <button type="button" class="kpi-card c-auth" onclick="setStatusFilter('authorized')">
            <div class="kpi-lbl">Authorized</div>
            <div class="kpi-val"><?= $totalAuthorized ?></div>
            <div class="kpi-sub">Sudah login voucher/user</div>
        </button>
        <button type="button" class="kpi-card c-byp" onclick="setStatusFilter('bypassed')">
            <div class="kpi-lbl">Bypassed</div>
            <div class="kpi-val"><?= $totalBypassed ?></div>
            <div class="kpi-sub">Bebas login via IP Binding</div>
        </button>
        <button type="button" class="kpi-card c-guest" onclick="setStatusFilter('guest')">
            <div class="kpi-lbl">Belum Login</div>
            <div class="kpi-val"><?= $totalGuest ?></div>
            <div class="kpi-sub">Terkoneksi Wi-Fi, belum auth</div>
        </button>
    </section>

    <!-- PANEL HOST -->
    <section class="hs-panel">
        <div class="hs-toolbar">
            <div class="hs-search-group">
                <input type="search" id="q" class="hs-input" placeholder="🔍 Cari nama perangkat, MAC, IP, user aktif, atau catatan..." autocomplete="off">
                <?php if (count($serverList) > 1): ?>
                    <select id="serverFilter" class="hs-select" aria-label="Filter Server">
                        <option value="">Semua Server</option>
                        <?php foreach ($serverList as $sv): ?>
                            <option value="<?= hsEsc($sv) ?>"><?= hsEsc($sv) ?></option>
                        <?php endforeach; ?>
                    </select>
                <?php endif; ?>
            </div>

            <div class="hs-nav">
                <button type="button" class="hs-pill <?= $initialFilter === 'all' ? 'active' : '' ?>" data-st="all">Semua (<?= $totalHosts ?>)</button>
                <button type="button" class="hs-pill <?= $initialFilter === 'authorized' ? 'active' : '' ?>" data-st="authorized">Authorized (<?= $totalAuthorized ?>)</button>
                <button type="button" class="hs-pill <?= $initialFilter === 'bypassed' ? 'active' : '' ?>" data-st="bypassed">Bypassed (<?= $totalBypassed ?>)</button>
                <button type="button" class="hs-pill <?= $initialFilter === 'guest' ? 'active' : '' ?>" data-st="guest">Belum Login (<?= $totalGuest ?>)</button>
            </div>
        </div>

        <div class="hs-table-wrap">
            <table class="hs-table">
                <thead>
                    <tr>
                        <th>Perangkat &amp; MAC</th>
                        <th>IP Address</th>
                        <th>Status</th>
                        <th>Server &amp; Uptime</th>
                        <th>Traffic</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr class="host-row"
                            data-status="<?= hsEsc($row['status']) ?>"
                            data-server="<?= hsEsc($row['server']) ?>"
                            data-search="<?= hsEsc(strtolower($row['hostname'] . ' ' . $row['mac'] . ' ' . $row['address'] . ' ' . $row['to_address'] . ' ' . $row['active_user'] . ' ' . $row['comment'])) ?>">
                            <td>
                                <span class="u-name">
                                    <?= hsEsc($row['hostname']) ?>
                                    <?php if ($row['active_user'] !== ''): ?>
                                        <span style="font-size:.74rem;color:#0284c7;font-weight:700;">(<?= hsEsc($row['active_user']) ?>)</span>
                                    <?php endif; ?>
                                </span>
                                <span class="mac-chip"><?= hsEsc($row['mac']) ?></span>
                                <?php if ($row['comment'] !== ''): ?>
                                    <span class="u-meta">💬 <?= hsEsc($row['comment']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="ip-chip" style="cursor:pointer;" data-remote-ip="<?= hsEsc($row['address']) ?>" title="Remote Web Client di dalam aplikasi"><?= hsEsc($row['address']) ?> 🌐</span>
                                <?php if ($row['to_address'] !== '' && $row['to_address'] !== $row['address']): ?>
                                    <span class="u-meta">→ <?= hsEsc($row['to_address']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($row['status'] === 'bypassed'): ?>
                                    <span class="st-pill bypassed">⚡ Bypassed</span>
                                <?php elseif ($row['status'] === 'authorized'): ?>
                                    <span class="st-pill authorized">✔ Authorized</span>
                                <?php else: ?>
                                    <span class="st-pill guest">⏳ Belum Login</span>
                                <?php endif; ?>
                            </td>
                            <td style="white-space:nowrap;">
                                <span style="font-weight:700;display:block;"><?= hsEsc($row['server']) ?></span>
                                <span class="u-meta">Up: <?= hsEsc($row['uptime']) ?> · Idle: <?= hsEsc($row['idle']) ?></span>
                            </td>
                            <td>
                                <div class="trf-row">
                                    <span class="trf-dl">↓ <?= hsEsc(hsFmtBytes($row['down'])) ?></span>
                                    <span class="trf-ul">↑ <?= hsEsc(hsFmtBytes($row['up'])) ?></span>
                                </div>
                            </td>
                            <td>
                                <div class="act-row">
                                    <button type="button" class="btn-act btn-bind"
                                            onclick='openBindModal(<?= htmlspecialchars((string) json_encode([
                                                "mac" => $row["mac"] !== "-" ? $row["mac"] : "",
                                                "address" => $row["address"] !== "-" ? $row["address"] : "",
                                                "to_address" => $row["to_address"] !== "-" ? $row["to_address"] : "",
                                                "server" => $row["server"],
                                                "comment" => $row["comment"] !== "" ? $row["comment"] : ($row["hostname"] !== "Unknown Device" ? $row["hostname"] : ""),
                                            ], JSON_UNESCAPED_UNICODE), ENT_QUOTES, "UTF-8") ?>)'>
                                        🔗 <?= $row['binding_type'] !== '' ? 'Bound' : 'Binding' ?>
                                    </button>
                                    <?php if ($row['id'] !== ''): ?>
                                        <form method="post" class="rm-form" data-label="<?= hsEsc($row['hostname'] . ' (' . $row['address'] . ')') ?>">
                                            <input type="hidden" name="csrf_token" value="<?= hsEsc($csrfToken) ?>">
                                            <input type="hidden" name="action" value="remove_host">
                                            <input type="hidden" name="host_id" value="<?= hsEsc($row['id']) ?>">
                                            <input type="hidden" name="label" value="<?= hsEsc($row['hostname']) ?>">
                                            <button type="submit" class="btn-act btn-del" title="Hapus dari daftar host">🗑️</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <tr id="emptyRow" style="<?= count($rows) > 0 ? 'display:none;' : '' ?>">
                        <td colspan="6" class="empty-cell">Tidak ada host hotspot yang sesuai filter.</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="hs-foot">
            <span id="visibleInfo">Menampilkan <?= count($rows) ?> dari <?= $totalHosts ?> host</span>
            <span>Terakhir dimuat: <?= date('H:i:s') ?> WIB</span>
        </div>
    </section>
</div>

<!-- MODAL MAKE BINDING CEPAT -->
<div class="modal fade" id="bindModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <form method="post" class="modal-content">
            <div class="modal-header py-3">
                <h5 class="modal-title" style="font-weight:800;font-size:1rem;">🔗 Buat IP Binding dari Host</h5>
                <button type="button" class="close" data-dismiss="modal" style="color:var(--hs-muted);"><span>&times;</span></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= hsEsc($csrfToken) ?>">
                <input type="hidden" name="action" value="make_binding">

                <div class="form-row">
                    <div class="col-12 form-group">
                        <label for="bmMac">MAC Address</label>
                        <input type="text" name="mac_address" id="bmMac" class="form-control" style="font-family:monospace;" placeholder="AA:BB:CC:DD:EE:FF">
                    </div>
                    <div class="col-6 form-group">
                        <label for="bmAddr">IP Address</label>
                        <input type="text" name="address" id="bmAddr" class="form-control" style="font-family:monospace;" placeholder="Opsional">
                    </div>
                    <div class="col-6 form-group">
                        <label for="bmToAddr">To Address</label>
                        <input type="text" name="to_address" id="bmToAddr" class="form-control" style="font-family:monospace;" placeholder="Opsional">
                    </div>
                    <div class="col-6 form-group">
                        <label for="bmType">Tipe Binding</label>
                        <select name="type" id="bmType" class="form-control">
                            <option value="bypassed">Bypassed (Bebas Login)</option>
                            <option value="blocked">Blocked (Blokir Akses)</option>
                            <option value="regular">Regular (Normal)</option>
                        </select>
                    </div>
                    <div class="col-6 form-group">
                        <label for="bmServer">Server Hotspot</label>
                        <input type="text" name="server" id="bmServer" class="form-control" value="all">
                    </div>
                    <div class="col-12 form-group mb-0">
                        <label for="bmComment">Catatan / Nama Perangkat</label>
                        <input type="text" name="comment" id="bmComment" class="form-control" placeholder="Contoh: AP-Lantai2 / HP Owner">
                    </div>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-secondary" data-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-sm btn-primary font-weight-bold px-3">💾 Simpan Binding</button>
            </div>
        </form>
    </div>
</div>

</div><!-- /#main-content -->

<script>window.HS_HOST_CFG = { initialFilter: <?= json_encode($initialFilter) ?> };</script>
<script src="<?= htmlspecialchars(backend_asset('js/hotspot-host.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
</body>
</html>
