<?php
/**
 * ==========================================================================
 * binding.php — Manajemen Hotspot IP Binding (MikroTik /ip/hotspot/ip-binding)
 * Path    : simple/app/admin/hotspot/binding.php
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

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken      = (string) $_SESSION['csrf_token'];
$successMessage = null;
$errorMessage   = null;

$initialFilter = strtolower(trim((string) ($_GET['filter'] ?? 'all')));
if (!in_array($initialFilter, ['all', 'bypassed', 'blocked', 'regular', 'disabled'], true)) {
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

/* ---------- AKSI POST: SAVE / TOGGLE / DELETE BINDING ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $postedToken = (string) ($_POST['csrf_token'] ?? '');
    $action      = trim((string) ($_POST['action'] ?? ''));

    if (!hash_equals($csrfToken, $postedToken)) {
        $errorMessage = 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.';
    } elseif (in_array($action, ['save_binding', 'enable', 'disable', 'delete'], true)) {
        $api = null;
        try {
            $api = $connectRouter();

            if ($action === 'save_binding') {
                $bindId  = trim((string) ($_POST['bind_id'] ?? ''));
                $mac     = strtoupper(trim((string) ($_POST['mac_address'] ?? '')));
                $addr    = trim((string) ($_POST['address'] ?? ''));
                $toAddr  = trim((string) ($_POST['to_address'] ?? ''));
                $server  = trim((string) ($_POST['server'] ?? 'all')) ?: 'all';
                $type    = strtolower(trim((string) ($_POST['type'] ?? 'bypassed')));
                $comment = trim((string) ($_POST['comment'] ?? ''));

                if (!in_array($type, ['bypassed', 'blocked', 'regular'], true)) {
                    $type = 'bypassed';
                }
                if ($mac === '' && $addr === '') {
                    throw new RuntimeException('Isi minimal MAC Address atau IP Address.');
                }

                $params = [
                    'type'    => $type,
                    'server'  => $server,
                    'comment' => $comment,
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

                if ($bindId !== '') {
                    $params['.id'] = $bindId;
                    $api->comm('/ip/hotspot/ip-binding/set', $params);
                    $successMessage = 'IP Binding berhasil diperbarui.';
                } else {
                    $api->comm('/ip/hotspot/ip-binding/add', $params);
                    $successMessage = 'IP Binding baru (' . strtoupper($type) . ') berhasil ditambahkan.';
                }
            } else {
                $bindId = trim((string) ($_POST['bind_id'] ?? ''));
                $label  = trim((string) ($_POST['label'] ?? 'Binding'));
                if ($bindId === '') {
                    throw new RuntimeException('ID IP Binding tidak valid.');
                }

                if ($action === 'disable' || $action === 'enable') {
                    $api->comm('/ip/hotspot/ip-binding/set', [
                        '.id'      => $bindId,
                        'disabled' => $action === 'disable' ? 'yes' : 'no',
                    ]);
                    $successMessage = $action === 'disable'
                        ? "IP Binding {$label} dinonaktifkan."
                        : "IP Binding {$label} diaktifkan kembali.";
                } elseif ($action === 'delete') {
                    $api->comm('/ip/hotspot/ip-binding/remove', ['.id' => $bindId]);
                    $successMessage = "IP Binding {$label} berhasil dihapus.";
                }
            }
        } catch (Throwable $e) {
            error_log('Hotspot binding action error: ' . $e->getMessage());
            $errorMessage = $e->getMessage();
        } finally {
            if ($api instanceof RouterosAPI) {
                $api->disconnect();
            }
        }
    }
}

/* ---------- AMBIL DATA IP BINDING ---------- */
$rows          = [];
$hsServers     = [];
$totalAll      = 0;
$totalBypassed = 0;
$totalBlocked  = 0;
$totalRegular  = 0;
$totalDisabled = 0;

$api = null;
try {
    $api = $connectRouter();

    $rawBindings = $api->comm('/ip/hotspot/ip-binding/print', [
        '.proplist' => '.id,mac-address,address,to-address,server,type,disabled,comment',
    ]);
    $rawServers = $api->comm('/ip/hotspot/print', ['.proplist' => 'name']);
    $rawLeases  = $api->comm('/ip/dhcp-server/lease/print', [
        '.proplist' => 'mac-address,active-mac-address,host-name',
    ]);

    if (is_array($rawServers)) {
        foreach ($rawServers as $s) {
            $sn = trim((string) ($s['name'] ?? ''));
            if ($sn !== '') {
                $hsServers[] = $sn;
            }
        }
        sort($hsServers, SORT_NATURAL | SORT_FLAG_CASE);
    }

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

    if (is_array($rawBindings)) {
        foreach ($rawBindings as $b) {
            $mac      = strtoupper(trim((string) ($b['mac-address'] ?? '')));
            $addr     = trim((string) ($b['address'] ?? ''));
            $toAddr   = trim((string) ($b['to-address'] ?? ''));
            $server   = trim((string) ($b['server'] ?? 'all')) ?: 'all';
            $type     = strtolower(trim((string) ($b['type'] ?? 'regular'))) ?: 'regular';
            $disabled = strtolower((string) ($b['disabled'] ?? 'false')) === 'true';
            $comment  = trim((string) ($b['comment'] ?? ''));
            $hostHint = $mac !== '' ? ($leaseMap[$mac] ?? '') : '';

            $totalAll++;
            if ($disabled) {
                $totalDisabled++;
            } elseif ($type === 'bypassed') {
                $totalBypassed++;
            } elseif ($type === 'blocked') {
                $totalBlocked++;
            } else {
                $totalRegular++;
            }

            $rows[] = [
                'id'         => (string) ($b['.id'] ?? ''),
                'mac'        => $mac,
                'address'    => $addr,
                'to_address' => $toAddr,
                'server'     => $server,
                'type'       => $type,
                'disabled'   => $disabled,
                'comment'    => $comment,
                'hostname'   => $hostHint,
                'label'      => $comment !== '' ? $comment : ($hostHint !== '' ? $hostHint : ($mac !== '' ? $mac : ($addr ?: 'Binding'))),
            ];
        }
    }
} catch (Throwable $e) {
    error_log('Hotspot binding list error: ' . $e->getMessage());
    if ($errorMessage === null) {
        $errorMessage = $e->getMessage();
    }
} finally {
    if ($api instanceof RouterosAPI) {
        $api->disconnect();
    }
}

// Urutkan: Aktif (Bypassed -> Blocked -> Regular) lalu Disabled
usort($rows, static function (array $a, array $b): int {
    if ($a['disabled'] !== $b['disabled']) {
        return $a['disabled'] ? 1 : -1;
    }
    $w = ['bypassed' => 0, 'blocked' => 1, 'regular' => 2];
    $wa = $w[$a['type']] ?? 9;
    $wb = $w[$b['type']] ?? 9;
    if ($wa !== $wb) {
        return $wa <=> $wb;
    }
    return strcasecmp($a['label'], $b['label']);
});

$routerName = (defined('ROUTER_NAME') && ROUTER_NAME !== '') ? ROUTER_NAME : (defined('ROUTER_HOST') ? ROUTER_HOST : 'MikroTik');

$pageTitle = 'Hotspot IP Binding';
$bodyClass = 'light';

$pageCss = 'css/hotspot-binding.css';
include __DIR__ . '/../../../partials/layout.php';
?>

<header class="hs-topbar">
    <div class="hs-title-group">
        <h1>🔗 Hotspot IP Binding</h1>
        <span class="hs-chip">📡 <?= hsEsc($routerName) ?></span>
    </div>
    <div class="hs-nav">
        <a href="<?= hsEsc(URL_HOTSPOT_ACTIVE) ?>" class="hs-pill">⚡ User Aktif</a>
        <a href="<?= hsEsc(URL_HOTSPOT_USER) ?>" class="hs-pill">🎟️ User</a>
        <a href="<?= hsEsc(URL_HOTSPOT_PROFILE) ?>" class="hs-pill">🎛️ Profil</a>
        <a href="<?= hsEsc(URL_HOTSPOT_HOST) ?>" class="hs-pill">🖥️ Host</a>
        <a href="<?= hsEsc(URL_HOTSPOT_BINDING) ?>" class="hs-pill active">🔗 Binding</a>
        <button type="button" class="hs-pill primary" onclick="openAddBinding()">＋ Tambah Binding</button>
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
        <button type="button" class="kpi-card c-all" onclick="setBindFilter('all')">
            <div class="kpi-lbl">Total Binding</div>
            <div class="kpi-val"><?= $totalAll ?></div>
            <div class="kpi-sub">Aturan IP/MAC Binding</div>
        </button>
        <button type="button" class="kpi-card c-byp" onclick="setBindFilter('bypassed')">
            <div class="kpi-lbl">Bypassed</div>
            <div class="kpi-val"><?= $totalBypassed ?></div>
            <div class="kpi-sub">Bebas login (AP, CCTV, VIP)</div>
        </button>
        <button type="button" class="kpi-card c-blk" onclick="setBindFilter('blocked')">
            <div class="kpi-lbl">Blocked</div>
            <div class="kpi-val"><?= $totalBlocked ?></div>
            <div class="kpi-sub">Perangkat diblokir hotspot</div>
        </button>
        <button type="button" class="kpi-card c-dis" onclick="setBindFilter('disabled')">
            <div class="kpi-lbl">Nonaktif / Regular</div>
            <div class="kpi-val"><?= $totalDisabled ?> <small style="font-size:.9rem;opacity:.85;">/ <?= $totalRegular ?></small></div>
            <div class="kpi-sub"><?= $totalDisabled ?> nonaktif · <?= $totalRegular ?> regular</div>
        </button>
    </section>

    <!-- PANEL BINDING -->
    <section class="hs-panel">
        <div class="hs-toolbar">
            <input type="search" id="q" class="hs-input" placeholder="🔍 Cari nama/comment, MAC Address, IP, atau server..." autocomplete="off">
            <div class="hs-nav">
                <button type="button" class="hs-pill <?= $initialFilter === 'all' ? 'active' : '' ?>" data-bf="all">Semua (<?= $totalAll ?>)</button>
                <button type="button" class="hs-pill <?= $initialFilter === 'bypassed' ? 'active' : '' ?>" data-bf="bypassed">Bypassed (<?= $totalBypassed ?>)</button>
                <button type="button" class="hs-pill <?= $initialFilter === 'blocked' ? 'active' : '' ?>" data-bf="blocked">Blocked (<?= $totalBlocked ?>)</button>
                <button type="button" class="hs-pill <?= $initialFilter === 'regular' ? 'active' : '' ?>" data-bf="regular">Regular (<?= $totalRegular ?>)</button>
                <button type="button" class="hs-pill <?= $initialFilter === 'disabled' ? 'active' : '' ?>" data-bf="disabled">Nonaktif (<?= $totalDisabled ?>)</button>
            </div>
        </div>

        <div class="hs-table-wrap">
            <table class="hs-table">
                <thead>
                    <tr>
                        <th>Perangkat &amp; MAC</th>
                        <th>IP / To-Address</th>
                        <th>Tipe</th>
                        <th>Server</th>
                        <th>Status</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row): ?>
                        <tr class="bind-row <?= $row['disabled'] ? 'is-dis' : '' ?>"
                            data-type="<?= hsEsc($row['type']) ?>"
                            data-disabled="<?= $row['disabled'] ? 'yes' : 'no' ?>"
                            data-search="<?= hsEsc(strtolower($row['label'] . ' ' . $row['comment'] . ' ' . $row['hostname'] . ' ' . $row['mac'] . ' ' . $row['address'] . ' ' . $row['to_address'] . ' ' . $row['server'])) ?>">
                            <td>
                                <span class="u-name"><?= hsEsc($row['label']) ?></span>
                                <span class="mac-chip"><?= hsEsc($row['mac'] !== '' ? $row['mac'] : 'Semua MAC') ?></span>
                            </td>
                            <td>
                                <?php if ($row['address'] !== ''): ?>
                                    <span class="ip-chip" style="cursor:pointer;" data-remote-ip="<?= hsEsc($row['address']) ?>" title="Remote Web Client di dalam aplikasi"><?= hsEsc($row['address']) ?> 🌐</span>
                                <?php else: ?>
                                    <span style="color:var(--hs-muted);font-size:.8rem;">-</span>
                                <?php endif; ?>
                                <?php if ($row['to_address'] !== '' && $row['to_address'] !== $row['address']): ?>
                                    <span class="mac-chip d-block mt-1">→ <?= hsEsc($row['to_address']) ?></span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <?php if ($row['type'] === 'bypassed'): ?>
                                    <span class="tp-pill bypassed">⚡ Bypassed</span>
                                <?php elseif ($row['type'] === 'blocked'): ?>
                                    <span class="tp-pill blocked">🚫 Blocked</span>
                                <?php else: ?>
                                    <span class="tp-pill regular">🔹 Regular</span>
                                <?php endif; ?>
                            </td>
                            <td style="font-weight:700;"><?= hsEsc($row['server']) ?></td>
                            <td>
                                <?php if ($row['disabled']): ?>
                                    <span class="tp-pill off">Nonaktif</span>
                                <?php else: ?>
                                    <span class="tp-pill on">✔ Aktif</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="act-row">
                                    <button type="button" class="btn-act btn-ed"
                                            onclick='openEditBinding(<?= htmlspecialchars((string) json_encode($row, JSON_UNESCAPED_UNICODE), ENT_QUOTES, "UTF-8") ?>)'>
                                        ✏️ Edit
                                    </button>
                                    <?php if ($row['id'] !== ''): ?>
                                        <form method="post" class="act-form"
                                              data-title="<?= $row['disabled'] ? 'Aktifkan Binding?' : 'Nonaktifkan Binding?' ?>"
                                              data-text="<?= $row['disabled'] ? 'Aktifkan kembali aturan ' : 'Nonaktifkan sementara aturan ' ?><?= hsEsc($row['label']) ?>?"
                                              data-confirm="Ya, Lanjutkan"
                                              data-color="<?= $row['disabled'] ? '#16a34a' : '#d97706' ?>">
                                            <input type="hidden" name="csrf_token" value="<?= hsEsc($csrfToken) ?>">
                                            <input type="hidden" name="action" value="<?= $row['disabled'] ? 'enable' : 'disable' ?>">
                                            <input type="hidden" name="bind_id" value="<?= hsEsc($row['id']) ?>">
                                            <input type="hidden" name="label" value="<?= hsEsc($row['label']) ?>">
                                            <button type="submit" class="btn-act <?= $row['disabled'] ? 'btn-en' : 'btn-dis' ?>">
                                                <?= $row['disabled'] ? 'Enable' : 'Disable' ?>
                                            </button>
                                        </form>

                                        <form method="post" class="act-form"
                                              data-title="Hapus IP Binding?"
                                              data-text="Aturan IP Binding <?= hsEsc($row['label']) ?> akan dihapus permanen dari MikroTik."
                                              data-confirm="Ya, Hapus"
                                              data-color="#e11d48">
                                            <input type="hidden" name="csrf_token" value="<?= hsEsc($csrfToken) ?>">
                                            <input type="hidden" name="action" value="delete">
                                            <input type="hidden" name="bind_id" value="<?= hsEsc($row['id']) ?>">
                                            <input type="hidden" name="label" value="<?= hsEsc($row['label']) ?>">
                                            <button type="submit" class="btn-act btn-del" title="Hapus binding">🗑️</button>
                                        </form>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <tr id="emptyRow" style="<?= count($rows) > 0 ? 'display:none;' : '' ?>">
                        <td colspan="6" class="empty-cell">Belum ada data IP Binding yang sesuai filter.</td>
                    </tr>
                </tbody>
            </table>
        </div>

        <div class="hs-foot">
            <span id="visibleInfo">Menampilkan <?= count($rows) ?> dari <?= $totalAll ?> aturan</span>
            <span>Terakhir dimuat: <?= date('H:i:s') ?> WIB</span>
        </div>
    </section>
</div>

<!-- MODAL TAMBAH / EDIT BINDING -->
<div class="modal fade" id="modalBinding" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <form method="post" class="modal-content">
            <div class="modal-header py-3">
                <h5 class="modal-title" id="bindModalTitle" style="font-weight:800;font-size:1rem;">🔗 Tambah IP Binding</h5>
                <button type="button" class="close" data-dismiss="modal" style="color:var(--hs-muted);"><span>&times;</span></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= hsEsc($csrfToken) ?>">
                <input type="hidden" name="action" value="save_binding">
                <input type="hidden" name="bind_id" id="b_id" value="">

                <div class="form-row">
                    <div class="col-12 form-group">
                        <label for="b_mac">MAC Address</label>
                        <input type="text" name="mac_address" id="b_mac" class="form-control" style="font-family:monospace;" placeholder="AA:BB:CC:DD:EE:FF (opsional jika IP diisi)">
                    </div>
                    <div class="col-6 form-group">
                        <label for="b_addr">IP Address</label>
                        <input type="text" name="address" id="b_addr" class="form-control" style="font-family:monospace;" placeholder="Contoh: 10.10.10.50">
                    </div>
                    <div class="col-6 form-group">
                        <label for="b_to">To Address <small>(opsional)</small></label>
                        <input type="text" name="to_address" id="b_to" class="form-control" style="font-family:monospace;" placeholder="Contoh: 10.10.10.50">
                    </div>
                    <div class="col-6 form-group">
                        <label for="b_type">Tipe Akses</label>
                        <select name="type" id="b_type" class="form-control">
                            <option value="bypassed">⚡ Bypassed (Bebas Login)</option>
                            <option value="blocked">🚫 Blocked (Blokir Total)</option>
                            <option value="regular">🔹 Regular (Normal)</option>
                        </select>
                    </div>
                    <div class="col-6 form-group">
                        <label for="b_server">Server Hotspot</label>
                        <select name="server" id="b_server" class="form-control">
                            <option value="all">all (Semua Server)</option>
                            <?php foreach ($hsServers as $sv): ?>
                                <option value="<?= hsEsc($sv) ?>"><?= hsEsc($sv) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="col-12 form-group mb-0">
                        <label for="b_comment">Nama Perangkat / Comment</label>
                        <input type="text" name="comment" id="b_comment" class="form-control" placeholder="Contoh: AP-Outdoor, CCTV-Depan, HP Admin">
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

<script>window.HS_BIND_CFG = { initialFilter: <?= json_encode($initialFilter) ?> };</script>
<script src="<?= htmlspecialchars(backend_asset('js/hotspot-binding.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
</body>
</html>
