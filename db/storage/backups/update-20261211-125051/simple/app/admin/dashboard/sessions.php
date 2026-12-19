<?php
/**
 * Nama File : sessions.php
 * Deskripsi : Halaman daftar semua sesi (hotspot aktif, pppoe aktif, log)
 */

declare(strict_types=1);
error_reporting(E_ALL);
ini_set('display_errors', '1');

$root = dirname(__DIR__, 3);
require_once $root . '/includes/helpers.php';
require_once $root . '/includes/connect.php';

session_ensure();

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ' . URL_LOGIN);
    exit;
}

$baseUrl = defined('BASE_URL') ? rtrim(BASE_URL, '/') : '';
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>KWHotspot - Sesi Aktif</title>
    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <style>
        :root {
            --bg-body: #0d1117; --bg-card: #161b22; --bg-header: #21262d;
            --text-main: #c9d1d9; --border-color: #30363d;
        }
        body.light {
            --bg-body: #f4f7f6; --bg-card: #ffffff; --bg-header: #f8f9fa;
            --text-main: #24292e; --border-color: #d1d5da;
        }
        body { background: var(--bg-body); color: var(--text-main); }
        .card { background: var(--bg-card); border: 1px solid var(--border-color); color: var(--text-main); }
        .card-header { background: var(--bg-header) !important; color: var(--text-main) !important; border-bottom: 1px solid var(--border-color); }
        .table { color: var(--text-main); }
        .table td, .table th { border-top: 1px solid var(--border-color); font-size: 0.8rem; vertical-align: middle; }
        .table-wrap { max-height: 60vh; overflow-y: auto; }
        .table thead th { position: sticky; top: 0; background: var(--bg-header); z-index: 1; }
        .nav-tabs .nav-link { color: var(--text-main); }
        .nav-tabs .nav-link.active { background: var(--bg-card); color: #3fb950; border-color: var(--border-color) var(--border-color) var(--bg-card); }
        .badge-count { font-size: 0.7rem; }
        .theme-switch { position: fixed; top: 10px; right: 10px; z-index: 1050; }
        .text-warning-row td { color: #d29922 !important; }
        .text-danger-row td { color: #f85149 !important; }
        .text-success-row td { color: #3fb950 !important; }
        #errorBox { display: none; }
    </style>
</head>
<body>

<div class="theme-switch">
    <a href="<?= htmlspecialchars(URL_HOME) ?>" class="btn btn-sm btn-outline-secondary bg-dark text-white">⬅ Dashboard</a>
    <button type="button" onclick="toggleTheme()" class="btn btn-sm btn-outline-info bg-dark text-white">🌗 Mode</button>
</div>

<div class="container-fluid py-3">

    <div id="errorBox" class="alert alert-danger py-2 small"></div>

    <!-- RINGKASAN -->
    <div class="row mb-3">
        <div class="col-6 col-md-3 p-1">
            <div class="card text-center p-2">
                <small class="text-uppercase">Hotspot Aktif</small>
                <h4 id="sum-hotspot" class="mb-0">0</h4>
            </div>
        </div>
        <div class="col-6 col-md-3 p-1">
            <div class="card text-center p-2">
                <small class="text-uppercase">PPPoE Aktif</small>
                <h4 id="sum-pppoe" class="mb-0">0</h4>
            </div>
        </div>
        <div class="col-6 col-md-3 p-1">
            <div class="card text-center p-2">
                <small class="text-uppercase">Total Log</small>
                <h4 id="sum-logs" class="mb-0">0</h4>
            </div>
        </div>
        <div class="col-6 col-md-3 p-1 d-flex align-items-center justify-content-center">
            <input type="text" id="searchBox" class="form-control form-control-sm bg-dark text-white" placeholder="🔍 Cari user / IP / MAC...">
        </div>
    </div>

    <!-- TAB -->
    <ul class="nav nav-tabs" id="sessionTabs">
        <li class="nav-item"><a class="nav-link active" data-tab="hotspot" href="#">🔥 Hotspot Aktif <span class="badge badge-secondary badge-count" id="cnt-hotspot">0</span></a></li>
        <li class="nav-item"><a class="nav-link" data-tab="pppoe" href="#">📡 PPPoE Aktif <span class="badge badge-secondary badge-count" id="cnt-pppoe">0</span></a></li>
        <li class="nav-item"><a class="nav-link" data-tab="logs" href="#">📜 Log <span class="badge badge-secondary badge-count" id="cnt-logs">0</span></a></li>
    </ul>

    <div class="card border-top-0 shadow-sm">
        <div class="card-body p-0 table-wrap">

            <table class="table table-sm table-hover mb-0 tab-pane-table" id="tbl-hotspot">
                <thead><tr>
                    <th>User</th><th>IP Address</th><th>MAC</th><th>Server</th>
                    <th>Uptime</th><th>Download</th><th>Upload</th>
                </tr></thead>
                <tbody></tbody>
            </table>

            <table class="table table-sm table-hover mb-0 tab-pane-table d-none" id="tbl-pppoe">
                <thead><tr>
                    <th>Nama</th><th>IP Address</th><th>Caller ID</th><th>Service</th><th>Uptime</th>
                </tr></thead>
                <tbody></tbody>
            </table>

            <table class="table table-sm table-hover mb-0 tab-pane-table d-none" id="tbl-logs">
                <thead><tr>
                    <th>Waktu</th><th>Topik</th><th>Pesan</th>
                </tr></thead>
                <tbody></tbody>
            </table>

        </div>
    </div>
</div>

<script src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
<script src="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/js/bootstrap.min.js"></script>
<script>
const API_URL = <?= json_encode($baseUrl . '/api') ?>;
let activeTab = 'hotspot';
let cache = { hotspot: [], pppoe: [], logs: [] };

/* ---------- THEME ---------- */
function toggleTheme() {
    $('body').toggleClass('light');
    localStorage.setItem('theme', $('body').hasClass('light') ? 'light' : 'dark');
}
if (localStorage.getItem('theme') === 'light') $('body').addClass('light');

/* ---------- FORMAT ---------- */
function formatBytes(bytes) {
    bytes = Number(bytes) || 0;
    if (bytes === 0) return '0 B';
    const units = ['B', 'KB', 'MB', 'GB', 'TB'];
    const i = Math.min(Math.floor(Math.log(bytes) / Math.log(1024)), units.length - 1);
    return (bytes / Math.pow(1024, i)).toFixed(2) + ' ' + units[i];
}
const esc = s => $('<div>').text(s ?? '-').html();

function showError(msg) { $('#errorBox').text(msg).show(); }
function hideError()    { $('#errorBox').hide().text(''); }

/* ---------- RENDER ---------- */
function matchQuery(fields, q) {
    if (!q) return true;
    return fields.some(f => String(f ?? '').toLowerCase().includes(q));
}

function renderHotspot(rows, q) {
    const filtered = rows.filter(r => matchQuery([r.user, r.address, r.mac], q));
    $('#tbl-hotspot tbody').html(filtered.length ? filtered.map(r => `
        <tr>
            <td>${esc(r.user)}</td>
            <td>${esc(r.address)}</td>
            <td>${esc(r.mac)}</td>
            <td>${esc(r.server)}</td>
            <td>${esc(r.uptime)}</td>
            <td>${formatBytes(r.bytesIn)}</td>
            <td>${formatBytes(r.bytesOut)}</td>
        </tr>`).join('')
        : '<tr><td colspan="7" class="text-center text-muted py-3">Tidak ada data</td></tr>');
}

function renderPppoe(rows, q) {
    const filtered = rows.filter(r => matchQuery([r.name, r.address, r.callerId], q));
    $('#tbl-pppoe tbody').html(filtered.length ? filtered.map(r => `
        <tr>
            <td>${esc(r.name)}</td>
            <td>${esc(r.address)}</td>
            <td>${esc(r.callerId)}</td>
            <td>${esc(r.service)}</td>
            <td>${esc(r.uptime)}</td>
        </tr>`).join('')
        : '<tr><td colspan="5" class="text-center text-muted py-3">Tidak ada data</td></tr>');
}

function renderLogs(rows, q) {
    const filtered = rows.filter(r => matchQuery([r.message, r.topics], q));
    $('#tbl-logs tbody').html(filtered.length ? filtered.map(r => {
        const m = (r.message || '').toLowerCase();
        let cls = '';
        if (m.includes('failed') || m.includes('error')) cls = 'text-danger-row';
        else if (m.includes('logged in'))  cls = 'text-success-row';
        else if (m.includes('logged out')) cls = 'text-warning-row';
        return `<tr class="${cls}">
            <td class="text-nowrap">${esc(r.time)}</td>
            <td>${esc(r.topics)}</td>
            <td>${esc(r.message)}</td>
        </tr>`;
    }).join('')
        : '<tr><td colspan="3" class="text-center text-muted py-3">Tidak ada log</td></tr>');
}

function renderActive() {
    const q = ($('#searchBox').val() || '').toLowerCase();
    if (activeTab === 'hotspot') renderHotspot(cache.hotspot, q);
    if (activeTab === 'pppoe')   renderPppoe(cache.pppoe, q);
    if (activeTab === 'logs')    renderLogs(cache.logs, q);
}

/* ---------- FETCH (satu request per tipe) ---------- */
function loadType(type, key) {
    return $.ajax({ url: <?= json_encode(URL_API_SESSIONS) ?>, data: { type }, dataType: 'json', cache: false, timeout: 10000 })
        .done(d => {
            cache[key] = Array.isArray(d) ? d : [];
            $(`#sum-${key}, #cnt-${key}`).text(cache[key].length);
            if (activeTab === key) renderActive();
            hideError();
        })
        .fail((xhr, status, err) => {
            let msg = `Gagal memuat ${key} (status ${xhr.status || '-'}).`;
            if (xhr.status === 401) msg = 'Sesi login habis. Silakan login ulang.';
            else if (xhr.status === 404) msg = 'Endpoint API tidak ditemukan. Periksa BASE_URL / path API.';
            else if (xhr.status === 500) msg = 'Error di server: ' + (xhr.responseJSON?.error || 'lihat log PHP.');
            showError(msg);
            console.error('sessions GAGAL:', key, status, err, xhr.status, xhr.responseText);
        });
}

function loadAll() {
    loadType('hotspot', 'hotspot');
    loadType('pppoe', 'pppoe');
    loadType('logs', 'logs');
}

/* ---------- EVENTS ---------- */
$('#sessionTabs').on('click', 'a', function (e) {
    e.preventDefault();
    $('#sessionTabs a').removeClass('active');
    $(this).addClass('active');
    activeTab = $(this).data('tab');
    $('.tab-pane-table').addClass('d-none');
    $('#tbl-' + activeTab).removeClass('d-none');
    renderActive();
});

$('#searchBox').on('input', renderActive);

$(function () {
    loadAll();
    setInterval(loadAll, 5000);
});
</script>
</body>
</html>