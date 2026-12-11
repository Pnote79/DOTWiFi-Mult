<?php
/**
 * =========================================================
 * Nama File    : home.php (Dashboard Monitoring Pro)
 * Project      : KWHotspot - DOiTWiFi
 * Deskripsi    : Dashboard monitoring MikroTik responsif
 *                Terintegrasi rapi dengan partials/layout.php
 *                dan api/sessions.php (resources, traffic, logs, stats).
 * =========================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';
require_once __DIR__ . '/../../../../db/agenda.php';

session_ensure();

/* ---------- GUARD LOGIN ---------- */
if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ' . URL_LOGIN);
    exit;
}

if (empty($_SESSION['agenda_csrf'])) {
    $_SESSION['agenda_csrf'] = bin2hex(random_bytes(24));
}
$agendaCsrf = (string) $_SESSION['agenda_csrf'];

$agendaSummary = ['psb_open' => 0, 'trouble_open' => 0, 'deposit_open' => 0, 'psb_baru' => 0, 'trouble_baru' => 0, 'deposit_baru' => 0, 'open_total' => 0];
$agendaActiveList = [];
try {
    $agendaSummary    = agendaSummaryCounts();
    $agendaActiveList = agendaListTickets(['status' => 'aktif', 'limit' => 10]);
} catch (Throwable) {
    // Abaikan jika SQLite belum siap
}

$homeAgendaOk  = (string) ($_SESSION['agenda_flash_ok'] ?? '');
$homeAgendaErr = (string) ($_SESSION['agenda_flash_err'] ?? '');
unset($_SESSION['agenda_flash_ok'], $_SESSION['agenda_flash_err']);

$baseUrl   = defined('BASE_URL') ? rtrim(BASE_URL, '/') : '';
$username  = htmlspecialchars((string) ($_SESSION['username'] ?? 'admin'), ENT_QUOTES, 'UTF-8');
$pageTitle = 'Dashboard Monitoring';
$bodyClass = 'light';

/* ---------- CSS KHUSUS HALAMAN (disuntikkan ke <style> di layout.php) ---------- */
$pageCss = 'css/admin-home.css';

include __DIR__ . '/../../../partials/layout.php';
?>

<!-- TOPBAR -->
<header class="dash-topbar">
    <div class="dash-topbar-left">
        <h2>Dashboard Monitoring</h2>
    </div>
    <div class="right">
        <span class="status-pill" id="conn-status">
            <span class="status-dot" id="conn-dot"></span>
            <span id="conn-text">Menghubungkan...</span>
        </span>
        <span class="status-pill">🕒 <span id="clock">--:--:--</span></span>
        <button type="button" onclick="refreshAll()" class="btn-dash" id="btn-refresh" title="Muat ulang data">🔄 Refresh</button>
        <button type="button" onclick="toggleTheme()" class="btn-dash" id="btn-theme">🌗 Mode</button>
    </div>
</header>

<div class="dash-content">

    <!-- PERINGATAN KONEKSI ROUTER -->
    <div class="conn-alert" id="conn-alert">
        <span id="conn-alert-msg">Gagal terhubung ke router MikroTik. Periksa konfigurasi router di menu Settings.</span>
        <a href="<?= htmlspecialchars(URL_SETTINGS) ?>" class="btn btn-sm btn-danger">⚙️ Buka Settings</a>
    </div>

    <!-- KPI CARDS -->
    <section class="kpi-grid">
        <a href="<?= htmlspecialchars(URL_HOTSPOT_ACTIVE) ?>" class="kpi kpi-red">
            <div class="icon">📶</div>
            <div class="label">Hotspot Active</div>
            <div class="value" id="h-active">0</div>
            <div class="sub" id="h-total">0 Vouchers</div>
        </a>
        <a href="<?= htmlspecialchars(URL_PPPOE) ?>" class="kpi kpi-blue">
            <div class="icon">🌐</div>
            <div class="label">PPPoE Active</div>
            <div class="value" id="p-active">0</div>
            <div class="sub" id="n-up">0 AP Online</div>
        </a>
        <a href="<?= htmlspecialchars(URL_INCOME_DASHBOARD) ?>" class="kpi kpi-green">
            <div class="icon">💰</div>
            <div class="label">Income Bulan Ini</div>
            <div class="value" id="i-month">Rp 0</div>
            <div class="sub" id="i-today">Hari ini: Rp 0</div>
        </a>
        <div class="kpi kpi-yellow">
            <div class="icon">⏱️</div>
            <div class="label">Uptime Router</div>
            <div class="value" id="kpi-uptime">-</div>
            <div class="sub" id="kpi-identity">MikroTik</div>
        </div>
    </section>

    <!-- AGENDA PSB, TROUBLE & DEPOSIT SELLER -->
    <section class="panel" style="margin-bottom: 16px;">
        <div class="panel-head" style="flex-wrap:wrap; gap:10px;">
            <span>📋 Agenda PSB, Trouble &amp; Deposit Seller <span class="badge badge-success ml-1" style="font-size:10px;">🟢 LIVE</span></span>
            <div class="d-flex align-items-center flex-wrap" style="gap:8px;">
                <a href="<?= htmlspecialchars(URL_AGENDA . '?type=psb&status=aktif') ?>" class="badge badge-success" style="padding:6px 10px;font-size:12px;">
                    🏠 PSB Aktif: <span id="home-psb-cnt"><?= (int) $agendaSummary['psb_open'] ?></span>
                </a>
                <a href="<?= htmlspecialchars(URL_AGENDA . '?type=trouble&status=aktif') ?>" class="badge badge-danger" style="padding:6px 10px;font-size:12px;">
                    🛠️ Trouble Aktif: <span id="home-trb-cnt"><?= (int) $agendaSummary['trouble_open'] ?></span>
                </a>
                <a href="<?= htmlspecialchars(URL_AGENDA . '?type=deposit&status=aktif') ?>" class="badge badge-warning" style="padding:6px 10px;font-size:12px;color:#1f2937;">
                    💰 Deposit Aktif: <span id="home-dep-cnt"><?= (int) ($agendaSummary['deposit_open'] ?? 0) ?></span>
                </a>
                <a href="<?= htmlspecialchars(URL_AGENDA) ?>" class="btn-dash" style="text-decoration:none;">Kelola Agenda →</a>
            </div>
        </div>
        <div class="panel-body" id="home-agenda-body" style="padding: 0;">
            <?php if ($homeAgendaOk !== ''): ?>
                <div class="alert alert-success py-2 px-3 m-2 mb-0" style="font-size:13px;">✅ <?= htmlspecialchars($homeAgendaOk, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>
            <?php if ($homeAgendaErr !== ''): ?>
                <div class="alert alert-danger py-2 px-3 m-2 mb-0" style="font-size:13px;">⚠️ <?= htmlspecialchars($homeAgendaErr, ENT_QUOTES, 'UTF-8') ?></div>
            <?php endif; ?>
            <?php if ($agendaActiveList === []): ?>
                <div class="text-center muted py-3" style="font-size:13px;">
                    Tidak ada antrean PSB, gangguan, atau permintaan deposit seller yang belum selesai.
                    <a href="<?= htmlspecialchars(URL_AGENDA) ?>" class="ml-1 font-weight-bold">+ Tambah Agenda</a>
                </div>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0" style="font-size:13px;">
                        <thead>
                            <tr>
                                <th class="pl-3">Jenis / Tiket</th>
                                <th>Pelanggan / Seller</th>
                                <th>Paket / Nominal / Keluhan</th>
                                <th>Jadwal</th>
                                <th>Status</th>
                                <th class="text-right pr-3">Aksi Cepat</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php foreach ($agendaActiveList as $ag):
                            $agType = (string) ($ag['type'] ?? 'psb');
                            $isPsb  = $agType === 'psb';
                            $isDep  = $agType === 'deposit';
                            $agSt   = (string) ($ag['status'] ?? 'baru');
                            $agWa   = agendaNormalizePhone((string) ($ag['phone'] ?? ''));
                            $agHref = $agWa !== '' ? ('https://wa.me/' . $agWa) : '';
                        ?>
                            <tr>
                                <td class="pl-3 text-nowrap">
                                    <?php if ($isDep): ?>
                                        <span class="badge badge-warning" style="color:#1f2937;">💰 DEPOSIT</span>
                                    <?php elseif ($isPsb): ?>
                                        <span class="badge badge-success">🏠 PSB</span>
                                    <?php else: ?>
                                        <span class="badge badge-danger">🛠️ TROUBLE</span>
                                    <?php endif; ?>
                                    <div class="small text-monospace muted"><?= htmlspecialchars((string) $ag['ticket_no'], ENT_QUOTES, 'UTF-8') ?></div>
                                </td>
                                <td>
                                    <strong><?= htmlspecialchars((string) $ag['customer_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                                    <div class="small muted"><?= htmlspecialchars((string) ($ag['address'] ?: $ag['phone'] ?: ($isDep ? 'Seller Web' : '-')), ENT_QUOTES, 'UTF-8') ?></div>
                                </td>
                                <td style="max-width:260px;">
                                    <?php if ($isDep): ?>
                                        <strong class="text-primary">Rp <?= number_format((int) ($ag['package_amount'] ?? 0), 0, ',', '.') ?></strong>
                                        <span class="small muted">(Top Up Saldo)</span>
                                    <?php elseif ($isPsb && trim((string) $ag['package_name']) !== ''): ?>
                                        <strong class="text-success"><?= htmlspecialchars((string) $ag['package_name'], ENT_QUOTES, 'UTF-8') ?></strong>
                                        <?php if ((int) $ag['package_amount'] > 0): ?>
                                            <span class="small muted">(Rp <?= number_format((int) $ag['package_amount'], 0, ',', '.') ?>)</span>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                    <?php if (trim((string) $ag['description']) !== ''): ?>
                                        <div class="small"><?= htmlspecialchars(mb_substr((string) $ag['description'], 0, 90), ENT_QUOTES, 'UTF-8') ?></div>
                                    <?php endif; ?>
                                </td>
                                <td class="small text-nowrap">
                                    <?= htmlspecialchars((string) ($ag['schedule_date'] ?: substr((string) $ag['created_at'], 0, 16)), ENT_QUOTES, 'UTF-8') ?>
                                    <?php if (trim((string) $ag['technician']) !== ''): ?>
                                        <div class="muted">👷 <?= htmlspecialchars((string) $ag['technician'], ENT_QUOTES, 'UTF-8') ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge <?= $agSt === 'proses' ? 'badge-primary' : 'badge-warning' ?>"><?= strtoupper(htmlspecialchars($agSt, ENT_QUOTES, 'UTF-8')) ?></span>
                                </td>
                                <td class="text-right pr-3 text-nowrap">
                                    <?php if ($isDep): ?>
                                        <form method="post" action="<?= htmlspecialchars(URL_AGENDA) ?>" class="d-inline" onsubmit="return confirm('ACC Deposit Rp <?= number_format((int) ($ag['package_amount'] ?? 0), 0, ',', '.') ?> untuk seller <?= htmlspecialchars((string) $ag['customer_name'], ENT_QUOTES, 'UTF-8') ?>? Saldo seller akan otomatis bertambah.');">
                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($agendaCsrf, ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="acc_deposit">
                                            <input type="hidden" name="return_to" value="home">
                                            <input type="hidden" name="id" value="<?= (int) $ag['id'] ?>">
                                            <button type="submit" class="btn btn-success btn-sm py-0 px-2 font-weight-bold">✅ ACC</button>
                                        </form>
                                        <form method="post" action="<?= htmlspecialchars(URL_AGENDA) ?>" class="d-inline" onsubmit="return confirm('Tolak permintaan deposit <?= htmlspecialchars((string) $ag['ticket_no'], ENT_QUOTES, 'UTF-8') ?>?');">
                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($agendaCsrf, ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="reject_deposit">
                                            <input type="hidden" name="return_to" value="home">
                                            <input type="hidden" name="id" value="<?= (int) $ag['id'] ?>">
                                            <button type="submit" class="btn btn-outline-danger btn-sm py-0 px-2">✖ Tolak</button>
                                        </form>
                                    <?php else: ?>
                                        <?php if ($agSt === 'baru'): ?>
                                            <form method="post" action="<?= htmlspecialchars(URL_AGENDA) ?>" class="d-inline">
                                                <input type="hidden" name="csrf" value="<?= htmlspecialchars($agendaCsrf, ENT_QUOTES, 'UTF-8') ?>">
                                                <input type="hidden" name="action" value="set_status">
                                                <input type="hidden" name="return_to" value="home">
                                                <input type="hidden" name="id" value="<?= (int) $ag['id'] ?>">
                                                <input type="hidden" name="status" value="proses">
                                                <button type="submit" class="btn btn-outline-primary btn-sm py-0 px-2">▶ Proses</button>
                                            </form>
                                        <?php endif; ?>
                                        <form method="post" action="<?= htmlspecialchars(URL_AGENDA) ?>" class="d-inline">
                                            <input type="hidden" name="csrf" value="<?= htmlspecialchars($agendaCsrf, ENT_QUOTES, 'UTF-8') ?>">
                                            <input type="hidden" name="action" value="set_status">
                                            <input type="hidden" name="return_to" value="home">
                                            <input type="hidden" name="id" value="<?= (int) $ag['id'] ?>">
                                            <input type="hidden" name="status" value="selesai">
                                            <button type="submit" class="btn btn-outline-success btn-sm py-0 px-2">✅ Selesai</button>
                                        </form>
                                    <?php endif; ?>
                                    <?php if ($agHref !== ''): ?>
                                        <a href="<?= htmlspecialchars($agHref, ENT_QUOTES, 'UTF-8') ?>" target="_blank" rel="noopener" class="btn btn-success btn-sm py-0 px-2">💬 WA</a>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; ?>
        </div>
    </section>

    <!-- MAIN GRID: RESOURCES + TRAFFIC -->
    <section class="grid-main">

        <!-- RESOURCES -->
        <div class="panel">
            <div class="panel-head">
                <span>🖥️ Resources</span>
                <span class="badge" id="router-identity" style="background:var(--accent);color:#ffffff;">...</span>
            </div>
            <div class="panel-body">
                <div class="gauges">
                    <div class="gauge">
                        <div class="gauge-ring" id="cpu-ring" style="background: conic-gradient(var(--red) 0%, var(--border) 0%);">
                            <span id="cpu-text">0%</span>
                        </div>
                        <div class="gl">CPU Load</div>
                        <div class="gsub" id="cpu-sub">Beban prosesor</div>
                    </div>
                    <div class="gauge">
                        <div class="gauge-ring" id="mem-ring" style="background: conic-gradient(var(--blue) 0%, var(--border) 0%);">
                            <span id="mem-text">0%</span>
                        </div>
                        <div class="gl">RAM Usage</div>
                        <div class="gsub" id="mem-sub">- / - MB</div>
                    </div>
                </div>

                <div class="info-grid">
                    <div class="info-cell"><div class="k">Uptime</div><div class="v" id="uptime">-</div></div>
                    <div class="info-cell"><div class="k">Board</div><div class="v" id="board">-</div></div>
                    <div class="info-cell"><div class="k">Version</div><div class="v" id="version">-</div></div>
                </div>
            </div>
        </div>

        <!-- TRAFFIC -->
        <div class="panel">
            <div class="panel-head">
                <span>📈 Traffic Monitor</span>
                <div class="d-flex align-items-center flex-wrap" style="gap:10px;">
                    <div class="traffic-legend">
                        <span class="rx">RX (Down)</span>
                        <span class="tx">TX (Up)</span>
                    </div>
                    <select id="interfaceSelect" class="iface-selector" onchange="changeInterface()">
                        <option value="ether1">ether1</option>
                    </select>
                </div>
            </div>
            <div class="panel-body">
                <div class="chart-wrap">
                    <canvas id="trafficChart"></canvas>
                </div>
                <div class="traffic-stats">
                    <span>RX Saat Ini: <b class="text-danger" id="cur-rx">0 bps</b></span>
                    <span>TX Saat Ini: <b class="text-walet-ok" id="cur-tx">0 bps</b></span>
                    <span>Rata-rata RX: <b class="text-accent" id="avg-rx">0 bps</b></span>
                    <span>Rata-rata TX: <b class="text-walet-ok" id="avg-tx">0 bps</b></span>
                    <span>Puncak: <b class="text-accent" id="peak">0 bps</b></span>
                </div>
            </div>
        </div>
    </section>

    <!-- LOGS -->
    <section class="panel" style="flex:1; min-height: 240px;">
        <div class="panel-head">
            <span>📜 Router &amp; Hotspot Logs</span>
            <small id="log-count" class="muted">0 entri</small>
        </div>
        <div class="log-toolbar">
            <input type="text" id="logSearch" placeholder="Cari log user, IP, atau pesan..." oninput="renderLogs()">
            <select id="logFilter" onchange="renderLogs()">
                <option value="all">Semua Log</option>
                <option value="in">Login</option>
                <option value="out">Logout</option>
                <option value="err">Error / Gagal</option>
            </select>
        </div>
        <div class="log-box log-table-wrap">
            <table class="table table-sm table-hover table-log">
                <tbody id="logTableBody">
                    <tr><td colspan="3" class="text-center muted py-3">Memuat log...</td></tr>
                </tbody>
            </table>
        </div>
    </section>

</div>

</div><!-- /#main-content dari partials/layout.php -->

<script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
<script>
window.ADMIN_HOME_CFG = <?= json_encode([
    'apiUrl'      => $baseUrl . '/api',
    'sessionsUrl' => URL_API_SESSIONS,
], JSON_UNESCAPED_SLASHES) ?>;
</script>
<script src="<?= htmlspecialchars(backend_asset('js/admin-home.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
<script>
(function () {
    var AGENDA_URL = <?= json_encode(URL_AGENDA) ?>;
    var lastSig = null;

    function esc(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[c];
        });
    }
    function rp(n) {
        return 'Rp ' + Math.round(Number(n) || 0).toLocaleString('id-ID');
    }

    window.addEventListener('doit:agenda-live', function (ev) {
        var d = ev && ev.detail;
        if (!d || !d.ok || !d.summary) return;
        var s = d.summary;
        var psbEl = document.getElementById('home-psb-cnt');
        var trbEl = document.getElementById('home-trb-cnt');
        var depEl = document.getElementById('home-dep-cnt');
        if (psbEl) psbEl.textContent = String(s.psb_open || 0);
        if (trbEl) trbEl.textContent = String(s.trouble_open || 0);
        if (depEl) depEl.textContent = String(s.deposit_open || 0);

        var items = Array.isArray(d.recent) ? d.recent : [];
        var sig = [d.latest_id, s.psb_open, s.trouble_open, s.deposit_open, items.map(function (x) { return x.id + ':' + x.status; }).join(',')].join('|');
        if (lastSig === null) { lastSig = sig; return; }
        if (sig === lastSig) return;
        lastSig = sig;

        var body = document.getElementById('home-agenda-body');
        if (!body) return;
        if (!items.length) {
            body.innerHTML = '<div class="text-center muted py-3" style="font-size:13px;">Tidak ada antrean PSB, gangguan, atau permintaan deposit seller yang belum selesai. <a href="' + esc(AGENDA_URL) + '" class="ml-1 font-weight-bold">+ Tambah Agenda</a></div>';
            return;
        }
        var csrf = d.csrf || '';
        var rows = items.map(function (ag) {
            var tp = String(ag.type || 'psb');
            var isPsb = tp === 'psb', isDep = tp === 'deposit';
            var st = String(ag.status || 'baru');
            var badge = isDep
                ? '<span class="badge badge-warning" style="color:#1f2937;">💰 DEPOSIT</span>'
                : (isPsb ? '<span class="badge badge-success">🏠 PSB</span>' : '<span class="badge badge-danger">🛠️ TROUBLE</span>');
            var detail = '';
            if (isDep) {
                detail += '<strong class="text-primary">' + rp(ag.package_amount) + '</strong> <span class="small muted">(Top Up Saldo)</span>';
            } else if (isPsb && ag.package_name) {
                detail += '<strong class="text-success">' + esc(ag.package_name) + '</strong>' + (Number(ag.package_amount) > 0 ? ' <span class="small muted">(' + rp(ag.package_amount) + ')</span>' : '');
            }
            if (ag.description) detail += '<div class="small">' + esc(String(ag.description).slice(0, 90)) + '</div>';

            var acts = '';
            if (isDep) {
                acts += '<form method="post" action="' + esc(AGENDA_URL) + '" class="d-inline" onsubmit="return confirm(\'ACC Deposit ' + esc(rp(ag.package_amount)) + ' untuk ' + esc(ag.customer_name) + '?\');">'
                    + '<input type="hidden" name="csrf" value="' + esc(csrf) + '">'
                    + '<input type="hidden" name="action" value="acc_deposit">'
                    + '<input type="hidden" name="return_to" value="home">'
                    + '<input type="hidden" name="id" value="' + Number(ag.id) + '">'
                    + '<button type="submit" class="btn btn-success btn-sm py-0 px-2 font-weight-bold">✅ ACC</button></form> ';
                acts += '<form method="post" action="' + esc(AGENDA_URL) + '" class="d-inline" onsubmit="return confirm(\'Tolak deposit ' + esc(ag.ticket_no) + '?\');">'
                    + '<input type="hidden" name="csrf" value="' + esc(csrf) + '">'
                    + '<input type="hidden" name="action" value="reject_deposit">'
                    + '<input type="hidden" name="return_to" value="home">'
                    + '<input type="hidden" name="id" value="' + Number(ag.id) + '">'
                    + '<button type="submit" class="btn btn-outline-danger btn-sm py-0 px-2">✖ Tolak</button></form>';
            } else {
                if (st === 'baru') {
                    acts += '<form method="post" action="' + esc(AGENDA_URL) + '" class="d-inline">'
                        + '<input type="hidden" name="csrf" value="' + esc(csrf) + '">'
                        + '<input type="hidden" name="action" value="set_status">'
                        + '<input type="hidden" name="return_to" value="home">'
                        + '<input type="hidden" name="id" value="' + Number(ag.id) + '">'
                        + '<input type="hidden" name="status" value="proses">'
                        + '<button type="submit" class="btn btn-outline-primary btn-sm py-0 px-2">▶ Proses</button></form> ';
                }
                acts += '<form method="post" action="' + esc(AGENDA_URL) + '" class="d-inline">'
                    + '<input type="hidden" name="csrf" value="' + esc(csrf) + '">'
                    + '<input type="hidden" name="action" value="set_status">'
                    + '<input type="hidden" name="return_to" value="home">'
                    + '<input type="hidden" name="id" value="' + Number(ag.id) + '">'
                    + '<input type="hidden" name="status" value="selesai">'
                    + '<button type="submit" class="btn btn-outline-success btn-sm py-0 px-2">✔ Selesai</button></form>';
            }

            return '<tr>'
                + '<td class="pl-3 text-nowrap">' + badge + '<div class="small text-monospace muted">' + esc(ag.ticket_no) + '</div></td>'
                + '<td><strong>' + esc(ag.customer_name) + '</strong><div class="small muted">' + esc(ag.address || ag.phone || (isDep ? 'Seller Web' : '-')) + '</div></td>'
                + '<td style="max-width:260px;">' + detail + '</td>'
                + '<td class="small text-nowrap">' + esc(ag.schedule_date || String(ag.created_at || '').slice(0, 16)) + (ag.technician ? '<div class="muted">👷 ' + esc(ag.technician) + '</div>' : '') + '</td>'
                + '<td><span class="badge ' + (st === 'proses' ? 'badge-primary' : 'badge-warning') + '">' + esc(st.toUpperCase()) + '</span></td>'
                + '<td class="text-right pr-3 text-nowrap">' + acts + '</td>'
                + '</tr>';
        }).join('');

        body.innerHTML = '<div class="table-responsive"><table class="table table-sm table-hover mb-0" style="font-size:13px;">'
            + '<thead><tr><th class="pl-3">Jenis / Tiket</th><th>Pelanggan / Seller</th><th>Paket / Nominal / Keluhan</th><th>Jadwal</th><th>Status</th><th class="text-right pr-3">Aksi Cepat</th></tr></thead>'
            + '<tbody>' + rows + '</tbody></table></div>';
    });
})();
</script>
</body>
</html>
