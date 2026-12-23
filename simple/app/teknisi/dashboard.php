<?php
/**
 * ==========================================================================
 * dashboard.php — Dashboard Khusus Teknisi Lapangan (PSB, Gangguan, Peta ODP, Cek Pelanggan & Kalkulator FTTH)
 * Path          : simple/app/teknisi/dashboard.php (Route: /simple/teknisi)
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/connect.php';
require_once __DIR__ . '/../../../db/netmap.php';
require_once __DIR__ . '/../../../db/agenda.php';

session_ensure();

$role = (string) ($_SESSION['role'] ?? '');
if (!in_array($role, ['teknisi', 'admin'], true)) {
    header('Location: ' . URL_LOGIN);
    exit;
}

$username = (string) ($_SESSION['username'] ?? 'Teknisi');
if (empty($_SESSION['teknisi_csrf'])) {
    $_SESSION['teknisi_csrf'] = bin2hex(random_bytes(24));
}
$csrfToken = (string) $_SESSION['teknisi_csrf'];

// Brand 2 warna (@ sebagai pemisah tersembunyi)
$brandRaw = defined('HOTSPOT_DNS') && trim((string) HOTSPOT_DNS) !== '' ? trim((string) HOTSPOT_DNS) : 'DOiT@WiFi';
if (str_contains($brandRaw, '@')) {
    [$brandDn, $brandNs] = array_map('trim', explode('@', $brandRaw, 2));
} elseif (strlen($brandRaw) > 3) {
    $brandDn = substr($brandRaw, 0, 3);
    $brandNs = substr($brandRaw, 3);
} else {
    $brandDn = $brandRaw;
    $brandNs = '';
}
$brandPlain = trim($brandDn . $brandNs) ?: 'DOiTWiFi';

function tdEsc(mixed $v): string
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

$tkMedia = ['favicon' => '', 'logo' => ''];
try {
    require_once dirname(__DIR__, 3) . '/db/media.php';
    $tkRoot  = defined('ROOT_URL') ? rtrim((string) ROOT_URL, '/') : '';
    $tkMedia = mediaPublicConfig($tkRoot);
} catch (Throwable) {
    $tkMedia = ['favicon' => '', 'logo' => ''];
}

$tkBroadcasts = [];
try {
    require_once dirname(__DIR__, 3) . '/db/seller_chat.php';
    $tkRid = defined('ROUTER_ID') && (int) ROUTER_ID > 0 ? (int) ROUTER_ID : (int) ($_SESSION['active_router_id'] ?? $_SESSION['assigned_router_id'] ?? 1);
    $tkUid = (int) ($_SESSION['user_id'] ?? 0);
    $tkBroadcasts = sellerChatBroadcastsForUser(max(1, $tkRid), $tkUid, 'teknisi', 3);
} catch (Throwable) {
    $tkBroadcasts = [];
}
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title>Dashboard Teknisi — <?= tdEsc($brandPlain) ?></title>
    <?php if (!empty($tkMedia['favicon'])): ?>
    <link rel="icon" href="<?= tdEsc((string) $tkMedia['favicon']) ?>">
    <?php endif; ?>
    <link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">
    <link rel="stylesheet" href="<?= tdEsc(backend_asset('css/themes.css')) ?>">
    <link rel="stylesheet" href="<?= tdEsc(backend_asset('css/netmap.css')) ?>">
    <script src="<?= tdEsc(backend_asset('js/theme.js')) ?>"></script>
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        :root {
            --bg: #f1f5f9;
            --card: #ffffff;
            --ink: #0f172a;
            --muted: #64748b;
            --border: #e2e8f0;
            --pri: #2563eb;
            --grn: #16a34a;
            --red: #dc2626;
            --amb: #d97706;
        }
        body {
            margin: 0;
            padding-bottom: calc(76px + env(safe-area-inset-bottom, 0px));
            background: var(--bg);
            color: var(--ink);
            font-family: 'Inter', system-ui, -apple-system, Segoe UI, Roboto, sans-serif;
            -webkit-tap-highlight-color: transparent;
        }
        .tk-header {
            position: sticky;
            top: 0;
            z-index: 900;
            background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
            color: #ffffff;
            padding: 12px 18px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            box-shadow: 0 8px 24px rgba(15, 23, 42, .22);
        }
        .tk-brand { display: flex; align-items: center; gap: 10px; min-width: 0; }
        .tk-brand-logo { font-size: 1.25rem; font-weight: 900; letter-spacing: .2px; white-space: nowrap; }
        .tk-brand-logo .a { color: #ef4444; }
        .tk-brand-logo .b { color: #ffffff; }
        .tk-role-pill {
            font-size: 11px;
            font-weight: 800;
            padding: 3px 9px;
            border-radius: 999px;
            background: rgba(56, 189, 248, .2);
            color: #7dd3fc;
            border: 1px solid rgba(56, 189, 248, .35);
            white-space: nowrap;
            overflow: hidden;
            text-overflow: ellipsis;
            max-width: 180px;
        }
        .tk-hd-right { display: flex; align-items: center; gap: 8px; flex-shrink: 0; }
        .tk-hd-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
            padding: 6px 11px;
            border-radius: 9px;
            border: 1px solid rgba(255,255,255,.22);
            background: rgba(255,255,255,.08);
            color: #ffffff;
            font-size: 12px;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            white-space: nowrap;
        }
        .tk-hd-btn:hover { background: rgba(255,255,255,.18); }

        .tk-top-tabs {
            background: var(--card);
            border-bottom: 1px solid var(--border);
            padding: 8px 18px;
            display: flex;
            gap: 8px;
            overflow-x: auto;
        }
        .tk-tab {
            border: 1px solid var(--border);
            background: var(--th-card2, #f8fafc);
            color: var(--muted);
            padding: 8px 14px;
            border-radius: 10px;
            font-size: 13px;
            font-weight: 800;
            cursor: pointer;
            white-space: nowrap;
        }
        .tk-tab.active {
            background: #0f172a;
            border-color: #0f172a;
            color: #ffffff;
        }

        .tk-container {
            max-width: 1320px;
            margin: 14px auto 0;
            padding: 0 14px;
        }
        .tk-pane { display: none; }
        .tk-pane.active { display: block; }

        .tk-kpi-grid {
            display: grid;
            grid-template-columns: repeat(4, minmax(0, 1fr));
            gap: 10px;
            margin-bottom: 14px;
        }
        @media (max-width: 760px) { .tk-kpi-grid { grid-template-columns: repeat(2, minmax(0, 1fr)); gap: 8px; margin-bottom: 10px; } }
        .tk-kpi {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 13px 15px;
            box-shadow: 0 6px 18px -12px rgba(15, 23, 42, .16);
        }
        .tk-kpi small { font-size: 11px; font-weight: 800; text-transform: uppercase; color: var(--muted); display: block; }
        .tk-kpi strong { font-size: 24px; font-weight: 900; display: block; margin-top: 2px; }

        .tk-bar {
            display: flex;
            flex-wrap: wrap;
            align-items: center;
            justify-content: space-between;
            gap: 8px;
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 14px;
            padding: 10px 12px;
            margin-bottom: 12px;
        }
        .tk-chips { display: flex; flex-wrap: wrap; gap: 6px; }
        .tk-chip {
            border: 1px solid var(--border);
            background: var(--th-card2, #f8fafc);
            color: var(--ink);
            padding: 6px 11px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 800;
            cursor: pointer;
            white-space: nowrap;
            flex-shrink: 0;
        }
        .tk-chip.active { background: #2563eb; border-color: #2563eb; color: #ffffff; }
        .tk-search-row { display: flex; gap: 6px; flex-wrap: wrap; align-items: center; }

        .tk-ticket-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 12px;
        }
        @media (max-width: 820px) { .tk-ticket-grid { grid-template-columns: 1fr; gap: 10px; } }

        .tk-card {
            background: var(--card);
            border: 1px solid var(--border);
            border-left: 5px solid var(--pri);
            border-radius: 14px;
            padding: 14px 15px;
            box-shadow: 0 8px 20px -14px rgba(15, 23, 42, .18);
            display: flex;
            flex-direction: column;
            gap: 8px;
        }
        .tk-card.type-trouble { border-left-color: var(--red); }
        .tk-card.st-selesai   { border-left-color: var(--grn); opacity: .92; }

        .tk-card-top { display: flex; justify-content: space-between; align-items: flex-start; gap: 8px; flex-wrap: wrap; }
        .tk-no { font-family: monospace; font-size: 11.5px; color: var(--muted); font-weight: 700; }
        .tk-cust { font-size: 16px; font-weight: 900; color: var(--ink); word-break: break-word; }
        .tk-meta { font-size: 12.5px; color: var(--ink); opacity: .88; line-height: 1.55; word-break: break-word; }
        .tk-meta a { color: inherit; text-decoration: underline; text-decoration-style: dotted; }
        .tk-desc {
            background: var(--th-card2, #f8fafc);
            border: 1px solid var(--border);
            border-radius: 10px;
            padding: 8px 10px;
            font-size: 12px;
            color: var(--ink);
            opacity: .9;
            white-space: pre-line;
            word-break: break-word;
        }
        .tk-acts { display: flex; flex-wrap: wrap; gap: 6px; margin-top: 2px; }

        .tk-pill {
            display: inline-block;
            padding: 3px 8px;
            border-radius: 999px;
            font-size: 10.5px;
            font-weight: 800;
            text-transform: uppercase;
        }
        .tk-pill.psb     { background: #dbeafe; color: #1d4ed8; }
        .tk-pill.trouble { background: #fee2e2; color: #b91c1c; }
        .tk-pill.baru    { background: #fef3c7; color: #92400e; }
        .tk-pill.proses  { background: #e0f2fe; color: #0369a1; }
        .tk-pill.selesai { background: #dcfce7; color: #166534; }

        .tk-tools-grid {
            display: grid;
            grid-template-columns: 1.2fr 1fr;
            gap: 14px;
        }
        @media (max-width: 900px) { .tk-tools-grid { grid-template-columns: 1fr; } }
        .tk-panel {
            background: var(--card);
            border: 1px solid var(--border);
            border-radius: 16px;
            padding: 16px;
            box-shadow: 0 8px 20px -14px rgba(15, 23, 42, .16);
        }
        .tk-panel h3 { margin: 0 0 6px; font-size: 16px; font-weight: 900; }
        .tk-panel p.sub { margin: 0 0 12px; font-size: 12.5px; color: var(--muted); }

        .ftth-res {
            margin-top: 12px;
            padding: 14px;
            border-radius: 12px;
            text-align: center;
            border: 2px solid #cbd5e1;
            background: #f8fafc;
        }
        .ftth-res.ok   { background: #ecfdf5; border-color: #10b981; color: #065f46; }
        .ftth-res.warn { background: #fffbeb; border-color: #f59e0b; color: #92400e; }
        .ftth-res.bad  { background: #fef2f2; border-color: #ef4444; color: #991b1b; }
        .ftth-val { font-size: 28px; font-weight: 900; font-family: monospace; }

        /* BOTTOM MOBILE NAV */
        .tk-bnav {
            display: none;
            position: fixed;
            bottom: 0;
            left: 0;
            right: 0;
            background: var(--card);
            border-top: 1px solid var(--border);
            z-index: 950;
            grid-template-columns: repeat(3, 1fr);
            padding: 6px 8px calc(6px + env(safe-area-inset-bottom, 0px));
            box-shadow: 0 -6px 20px rgba(15, 23, 42, .08);
        }
        @media (max-width: 760px) {
            .tk-bnav { display: grid; }
            .tk-top-tabs { display: none; }
            .tk-container { margin-top: 10px; padding: 0 10px; }
            .tk-kpi { padding: 10px 12px; border-radius: 12px; }
            .tk-kpi small { font-size: 10px; }
            .tk-kpi strong { font-size: 20px; }
            .tk-bar { padding: 9px 10px; border-radius: 12px; }
            .tk-chips {
                width: 100%;
                flex-wrap: nowrap;
                overflow-x: auto;
                -webkit-overflow-scrolling: touch;
                scrollbar-width: none;
                padding-bottom: 2px;
            }
            .tk-chips::-webkit-scrollbar { display: none; }
            .tk-chip { padding: 7px 12px; font-size: 12px; }
            .tk-search-row { width: 100%; }
            .tk-search-row .nm-input { flex: 1 1 140px; min-width: 0; min-height: 40px; font-size: 16px; }
            .tk-search-row .nm-btn { min-height: 40px; }
            .tk-card { padding: 12px 13px; }
            .tk-acts {
                display: grid;
                grid-template-columns: repeat(2, minmax(0, 1fr));
                gap: 7px;
            }
            .tk-acts .nm-btn { min-height: 40px; width: 100%; font-size: 12.5px; }
            .tk-panel { padding: 13px; border-radius: 14px; }
            .tk-tools-search { flex-wrap: nowrap; }
            .tk-tools-search .nm-input { min-width: 0; min-height: 42px; font-size: 16px; }
            .tk-tools-search .nm-btn { min-height: 42px; flex-shrink: 0; }
            .nm-fg input, .nm-fg select, .nm-fg textarea { font-size: 16px; min-height: 42px; }
            .nm-fg textarea { min-height: 82px; }
            .nm-modal-bg { align-items: flex-end; padding: 0; }
            .nm-modal {
                max-width: 100% !important;
                border-radius: 18px 18px 0 0;
                max-height: 90vh;
                padding: 16px 14px calc(16px + env(safe-area-inset-bottom, 0px));
            }
            .nm-modal-ft { gap: 8px; }
            .nm-modal-ft .nm-btn { flex: 1; min-height: 44px; font-size: 13.5px; }
            .nm-toast {
                bottom: calc(74px + env(safe-area-inset-bottom, 0px));
                left: 12px;
                right: 12px;
                text-align: center;
            }
        }
        @media (max-width: 640px) {
            .tk-header { padding: 10px 12px; gap: 6px; }
            .tk-brand { gap: 6px; }
            .tk-brand-logo { font-size: 1.05rem; }
            .tk-role-pill { font-size: 10px; padding: 2px 7px; max-width: 112px; }
            .tk-hd-right { gap: 5px; }
            .tk-hd-btn { padding: 6px 9px; font-size: 11.5px; min-height: 34px; }
            .tk-hd-btn .tk-hd-hide-sm { display: none; }
        }
        .tk-bnav button {
            border: 0;
            background: transparent;
            color: var(--muted);
            font-size: 11px;
            font-weight: 800;
            min-height: 46px;
            padding: 6px 4px;
            border-radius: 10px;
            display: flex;
            flex-direction: column;
            align-items: center;
            justify-content: center;
            gap: 2px;
            cursor: pointer;
            -webkit-tap-highlight-color: transparent;
        }
        .tk-bnav button.active { color: #2563eb; background: rgba(37, 99, 235, .1); }
    </style>
</head>
<body>

<header class="tk-header">
    <div class="tk-brand">
        <?php if (!empty($tkMedia['logo'])): ?>
            <img src="<?= tdEsc((string) $tkMedia['logo']) ?>" alt="<?= tdEsc($brandPlain) ?>" style="width:30px;height:30px;object-fit:contain;border-radius:8px;background:#fff;padding:2px;">
        <?php endif; ?>
        <div class="tk-brand-logo"><span class="a"><?= tdEsc($brandDn) ?></span><span class="b"><?= tdEsc($brandNs) ?></span></div>
        <span class="tk-role-pill">🛠️ TEKNISI · <?= tdEsc(strtoupper($username)) ?></span>
    </div>
    <div class="tk-hd-right">
        <div data-theme-mount></div>
        <a href="<?= tdEsc(URL_DOWNLOAD_APK) ?>" download="DOiTWiFi-Mobile.apk" class="tk-hd-btn" title="Download Aplikasi Android">📱 <span class="tk-hd-hide-sm">APK</span></a>
        <?php if ($role === 'admin'): ?>
            <a href="<?= tdEsc(URL_HOME) ?>" class="tk-hd-btn" title="Panel Admin">← <span class="tk-hd-hide-sm">Panel </span>Admin</a>
        <?php endif; ?>
        <a href="<?= tdEsc(URL_LOGOUT) ?>" class="tk-hd-btn" title="Logout" onclick="return confirm('Keluar dari Dashboard Teknisi?')">🚪 <span class="tk-hd-hide-sm">Logout</span></a>
    </div>
</header>

<nav class="tk-top-tabs">
    <button type="button" class="tk-tab active" data-tktab="tasks">📋 Tugas PSB &amp; Gangguan</button>
    <button type="button" class="tk-tab" data-tktab="map">🗺️ Peta Jaringan &amp; ODP</button>
    <button type="button" class="tk-tab" data-tktab="tools">🔍 Cek Pelanggan &amp; Kalkulator FTTH</button>
</nav>

<main class="tk-container">
    <!-- TAB 1: TUGAS LAPANGAN PSB & GANGGUAN -->
    <section class="tk-pane active" id="pane-tasks">
        <?php if (!empty($tkBroadcasts)): ?>
            <div style="background:rgba(37,99,235,.08);border:1px solid rgba(37,99,235,.28);border-left:4px solid #2563eb;border-radius:12px;padding:10px 12px;margin-bottom:10px;">
                <div style="font-size:11px;font-weight:800;color:#2563eb;margin-bottom:3px;">📢 PENGUMUMAN ADMIN · <?= tdEsc((string) ($tkBroadcasts[0]['created_at'] ?? '')) ?></div>
                <div style="font-size:13px;white-space:pre-line;"><?= tdEsc((string) ($tkBroadcasts[0]['message'] ?? '')) ?></div>
            </div>
        <?php endif; ?>
        <div class="tk-kpi-grid">
            <div class="tk-kpi"><small>🏠 PSB Aktif</small><strong id="tk-kpi-psb" style="color:#2563eb;">0</strong></div>
            <div class="tk-kpi"><small>🛠️ Gangguan Aktif</small><strong id="tk-kpi-trb" style="color:#dc2626;">0</strong></div>
            <div class="tk-kpi"><small>✅ Selesai Hari Ini</small><strong id="tk-kpi-done" style="color:#16a34a;">0</strong></div>
            <div class="tk-kpi"><small>📡 ODP / Pelanggan Peta</small><strong id="tk-kpi-map" style="font-size:19px;">0 / 0</strong></div>
        </div>

        <div class="tk-bar">
            <div class="tk-chips">
                <button type="button" class="tk-chip active" data-filter="aktif">🔥 Aktif</button>
                <button type="button" class="tk-chip" data-filter="psb">🏠 Pasang Baru</button>
                <button type="button" class="tk-chip" data-filter="trouble">🛠️ Gangguan</button>
                <button type="button" class="tk-chip" data-filter="selesai">✅ Selesai</button>
                <button type="button" class="tk-chip" data-filter="all">📋 Semua</button>
            </div>
            <div class="tk-search-row">
                <input type="text" class="nm-input" id="tk-search" placeholder="Cari nama / alamat / tiket...">
                <button type="button" class="nm-btn nm-btn-primary" id="btn-new-ticket">➕ Catat</button>
                <button type="button" class="nm-btn" id="btn-refresh-tickets" title="Muat Ulang">🔄</button>
            </div>
        </div>

        <div class="tk-ticket-grid" id="tk-ticket-list"></div>
    </section>

    <!-- TAB 2: PETA JARINGAN & ODP -->
    <section class="tk-pane" id="pane-map">
        <div id="tekNetMapRoot"></div>
    </section>

    <!-- TAB 3: CEK PELANGGAN MIKROTIK & KALKULATOR REDAMAN FTTH -->
    <section class="tk-pane" id="pane-tools">
        <div class="tk-tools-grid">
            <div class="tk-panel">
                <h3>🔍 Cek Status Pelanggan (MikroTik)</h3>
                <p class="sub">Cari PPPoE / Simple Queue pelanggan secara real-time saat troubleshooting di lapangan.</p>
                <div class="tk-tools-search" style="display:flex;gap:6px;margin-bottom:10px;">
                    <input type="text" class="nm-input" id="tool-mt-q" style="flex:1;" placeholder="Ketik nama, IP, username PPPoE, atau No. WA...">
                    <button type="button" class="nm-btn nm-btn-primary" id="tool-mt-btn">🔍 Cek</button>
                </div>
                <div id="tool-mt-status" style="font-size:12px;color:#64748b;margin-bottom:8px;">Masukkan kata kunci lalu tekan Cek.</div>
                <div id="tool-mt-res" style="display:flex;flex-direction:column;gap:8px;max-height:420px;overflow-y:auto;"></div>
            </div>

            <div class="tk-panel">
                <h3>🔦 Kalkulator Redaman Optik (FTTH)</h3>
                <p class="sub">Hitung estimasi sinyal Rx di ONT pelanggan berdasarkan splitter ODC/ODP dan panjang kabel.</p>
                <div class="nm-form-grid">
                    <div class="nm-fg">
                        <label>Tx Power OLT (dBm)</label>
                        <input type="number" step="0.1" id="ftth-tx" value="4.0">
                    </div>
                    <div class="nm-fg">
                        <label>Panjang Fiber Total (km)</label>
                        <input type="number" step="0.1" min="0" id="ftth-km" value="1.5">
                    </div>
                    <div class="nm-fg">
                        <label>Splitter ODC (Tahap 1)</label>
                        <select id="ftth-sp1">
                            <option value="0">Tanpa Splitter (0 dB)</option>
                            <option value="3.7">1:2 (~3.7 dB)</option>
                            <option value="7.3" selected>1:4 (~7.3 dB)</option>
                            <option value="10.5">1:8 (~10.5 dB)</option>
                            <option value="13.8">1:16 (~13.8 dB)</option>
                        </select>
                    </div>
                    <div class="nm-fg">
                        <label>Splitter ODP (Tahap 2)</label>
                        <select id="ftth-sp2">
                            <option value="0">Tanpa Splitter (0 dB)</option>
                            <option value="3.7">1:2 (~3.7 dB)</option>
                            <option value="7.3">1:4 (~7.3 dB)</option>
                            <option value="10.5" selected>1:8 (~10.5 dB)</option>
                            <option value="13.8">1:16 (~13.8 dB)</option>
                        </select>
                    </div>
                    <div class="nm-fg">
                        <label>Jumlah Konektor SC</label>
                        <input type="number" min="0" id="ftth-conn" value="4">
                    </div>
                    <div class="nm-fg">
                        <label>Jumlah Sambungan Splice</label>
                        <input type="number" min="0" id="ftth-splice" value="4">
                    </div>
                </div>
                <div class="ftth-res ok" id="ftth-out">
                    <div style="font-size:11.5px;font-weight:800;text-transform:uppercase;">Estimasi Redaman Rx ONT</div>
                    <div class="ftth-val" id="ftth-rx">-16.9 dBm</div>
                    <div style="font-size:12px;font-weight:700;" id="ftth-note">Total Loss: 20.9 dB · Status: Sinyal Bagus &amp; Stabil</div>
                </div>
            </div>
        </div>
    </section>
</main>

<!-- BOTTOM MOBILE NAV -->
<nav class="tk-bnav">
    <button type="button" class="active" data-tktab="tasks"><span style="font-size:18px;">📋</span><span>Tugas</span></button>
    <button type="button" data-tktab="map"><span style="font-size:18px;">🗺️</span><span>Peta ODP</span></button>
    <button type="button" data-tktab="tools"><span style="font-size:18px;">🔍</span><span>Alat &amp; Cek</span></button>
</nav>

<!-- MODAL UPDATE / SELESAIKAN TIKET -->
<div class="nm-modal-bg" id="tk-upd-modal">
    <div class="nm-modal" style="max-width:460px;">
        <div class="nm-modal-hd">
            <h3 id="tk-upd-title">✅ Update Pengerjaan Tiket</h3>
            <button type="button" class="nm-close" onclick="closeTkModal('tk-upd-modal')">×</button>
        </div>
        <form id="tk-upd-form">
            <input type="hidden" name="id" id="tu-id" value="0">
            <div class="nm-fg" style="margin-bottom:10px;">
                <label>Status Tiket</label>
                <select name="status" id="tu-status">
                    <option value="proses">🔧 Sedang Dikerjakan</option>
                    <option value="selesai">✅ Selesai</option>
                    <option value="baru">🕒 Kembalikan ke Baru</option>
                </select>
            </div>
            <div class="nm-fg" style="margin-bottom:10px;">
                <label>Catatan Teknisi (ODP, redaman Rx, tindakan perbaikan, dll.)</label>
                <textarea name="note" id="tu-note" rows="3" placeholder="Mis. Sudah terpasang di ODP-03 Port 4, Rx -19.2 dBm, internet normal."></textarea>
            </div>
            <div class="nm-modal-ft">
                <button type="button" class="nm-btn" onclick="closeTkModal('tk-upd-modal')">Batal</button>
                <button type="submit" class="nm-btn nm-btn-success">💾 Simpan Status</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL CATAT LAPORAN BARU DARI LAPANGAN -->
<div class="nm-modal-bg" id="tk-new-modal">
    <div class="nm-modal" style="max-width:480px;">
        <div class="nm-modal-hd">
            <h3>➕ Catat Laporan Lapangan</h3>
            <button type="button" class="nm-close" onclick="closeTkModal('tk-new-modal')">×</button>
        </div>
        <form id="tk-new-form">
            <div class="nm-form-grid">
                <div class="nm-fg">
                    <label>Jenis Laporan</label>
                    <select name="type">
                        <option value="trouble">🛠️ Gangguan / Trouble</option>
                        <option value="psb">🏠 Pasang Baru (PSB)</option>
                    </select>
                </div>
                <div class="nm-fg">
                    <label>Status Awal</label>
                    <select name="status">
                        <option value="proses">🔧 Sedang Dikerjakan</option>
                        <option value="baru">🕒 Baru (Antrean)</option>
                        <option value="selesai">✅ Langsung Selesai</option>
                    </select>
                </div>
                <div class="nm-fg full">
                    <label>Nama Pelanggan / Lokasi *</label>
                    <input type="text" name="customer_name" required placeholder="Nama pelanggan atau ODP">
                </div>
                <div class="nm-fg">
                    <label>No. WhatsApp</label>
                    <input type="text" name="phone" placeholder="0812xxxx">
                </div>
                <div class="nm-fg">
                    <label>Paket (opsional)</label>
                    <input type="text" name="package_name" placeholder="Mis. Paket 150rb">
                </div>
                <div class="nm-fg full">
                    <label>Alamat / Patokan</label>
                    <input type="text" name="address" placeholder="Alamat rumah / patokan gang">
                </div>
                <div class="nm-fg full">
                    <label>Keterangan / Keluhan / Tindakan</label>
                    <textarea name="description" rows="3" placeholder="Jelaskan kendala atau rencana pemasangan..."></textarea>
                </div>
            </div>
            <div class="nm-modal-ft">
                <button type="button" class="nm-btn" onclick="closeTkModal('tk-new-modal')">Batal</button>
                <button type="submit" class="nm-btn nm-btn-primary">💾 Simpan Laporan</button>
            </div>
        </form>
    </div>
</div>

<div class="nm-toast" id="tk-toast"></div>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
<script src="<?= tdEsc(backend_asset('js/netmap.js')) ?>"></script>
<script>
const TEK_API  = <?= json_encode(URL_TEKNISI_API, JSON_UNESCAPED_SLASHES) ?>;
const TEK_CSRF = <?= json_encode($csrfToken) ?>;
const TEK_USER = <?= json_encode($username) ?>;

let allTickets = [];
let activeFilter = 'aktif';
let tekMap = null;

function escH(v) {
    return String(v == null ? '' : v).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

function tkToast(msg, type = 'ok') {
    const el = document.getElementById('tk-toast');
    el.textContent = msg;
    el.className = 'nm-toast ' + (type === 'err' ? 'err' : 'ok');
    el.style.display = 'block';
    setTimeout(() => { el.style.display = 'none'; }, 3500);
}

function closeTkModal(id) {
    document.getElementById(id).classList.remove('open');
}

function switchTkTab(tab) {
    document.querySelectorAll('[data-tktab]').forEach(b => b.classList.toggle('active', b.dataset.tktab === tab));
    document.querySelectorAll('.tk-pane').forEach(p => p.classList.toggle('active', p.id === 'pane-' + tab));
    if (tab === 'map') {
        if (!tekMap) {
            tekMap = window.DoitNetMap.init({
                container: '#tekNetMapRoot',
                apiUrl: TEK_API,
                csrf: TEK_CSRF,
                onSummary: (s) => {
                    document.getElementById('tk-kpi-map').textContent = `${s.odp || 0} / ${s.pelanggan || 0}`;
                }
            });
        } else {
            tekMap.invalidateSize();
        }
    }
}

document.querySelectorAll('[data-tktab]').forEach(b => b.addEventListener('click', () => switchTkTab(b.dataset.tktab)));

async function loadTickets() {
    try {
        const res = await fetch(`${TEK_API}?action=tickets`, { cache: 'no-store' });
        const data = await res.json();
        if (!res.ok || !data.ok) throw new Error(data.message || 'Gagal memuat tiket.');
        allTickets = data.items || [];
        const c = data.counts || {};
        document.getElementById('tk-kpi-psb').textContent  = String(c.psb_open || 0);
        document.getElementById('tk-kpi-trb').textContent  = String(c.trouble_open || 0);
        document.getElementById('tk-kpi-done').textContent = String(c.done_today || 0);
        if (data.map_summary) {
            document.getElementById('tk-kpi-map').textContent = `${data.map_summary.odp || 0} / ${data.map_summary.pelanggan || 0}`;
        }
        renderTickets();
    } catch (err) {
        tkToast(err.message, 'err');
    }
}

function renderTickets() {
    const kw = (document.getElementById('tk-search').value || '').trim().toLowerCase();
    const list = allTickets.filter(t => {
        if (activeFilter === 'aktif' && !['baru', 'proses'].includes(t.status)) return false;
        if (activeFilter === 'psb' && t.type !== 'psb') return false;
        if (activeFilter === 'trouble' && t.type !== 'trouble') return false;
        if (activeFilter === 'selesai' && t.status !== 'selesai') return false;
        if (kw) {
            const hay = `${t.ticket_no} ${t.customer_name} ${t.phone} ${t.address} ${t.package_name} ${t.description} ${t.technician}`.toLowerCase();
            if (!hay.includes(kw)) return false;
        }
        return true;
    });

    const box = document.getElementById('tk-ticket-list');
    if (!list.length) {
        box.innerHTML = '<div class="tk-panel" style="grid-column:1/-1;text-align:center;color:#94a3b8;">Tidak ada tiket pada filter ini.</div>';
        return;
    }

    box.innerHTML = list.map(t => {
        const wa = String(t.phone || '').replace(/\D+/g, '').replace(/^0/, '62');
        const waMsg = encodeURIComponent(`Halo ${t.customer_name}, saya ${TEK_USER} teknisi Wi-Fi terkait tiket ${t.ticket_no}.`);
        return `
        <article class="tk-card type-${escH(t.type)} st-${escH(t.status)}">
            <div class="tk-card-top">
                <div>
                    <div class="tk-no">${escH(t.ticket_no)} · ${escH(t.created_at)}</div>
                    <div class="tk-cust">${escH(t.customer_name)}</div>
                </div>
                <div style="display:flex;gap:4px;flex-wrap:wrap;justify-content:flex-end;">
                    <span class="tk-pill ${escH(t.type)}">${t.type === 'psb' ? '🏠 PSB' : '🛠️ GANGGUAN'}</span>
                    <span class="tk-pill ${escH(t.status)}">${escH(t.status)}</span>
                </div>
            </div>
            <div class="tk-meta">
                ${t.address ? `<div>📍 <b>${escH(t.address)}</b></div>` : ''}
                ${t.phone ? `<div>📞 <a href="tel:${escH(String(t.phone).replace(/[^0-9+]/g, ''))}">${escH(t.phone)}</a></div>` : ''}
                ${t.package_name ? `<div>📦 Paket: <b>${escH(t.package_name)}</b></div>` : ''}
                ${t.technician ? `<div>👷 Teknisi: <b>${escH(t.technician)}</b></div>` : ''}
            </div>
            ${t.description ? `<div class="tk-desc">${escH(t.description)}</div>` : ''}
            <div class="tk-acts">
                ${t.status === 'baru' ? `<button type="button" class="nm-btn nm-btn-primary" onclick="quickTake(${t.id})">🔧 Kerjakan</button>` : ''}
                ${t.status !== 'selesai' ? `<button type="button" class="nm-btn nm-btn-success" onclick="openUpdateModal(${t.id}, 'selesai')">✅ Selesai / Catatan</button>` : `<button type="button" class="nm-btn" onclick="openUpdateModal(${t.id}, '${escH(t.status)}')">✏️ Catatan</button>`}
                <button type="button" class="nm-btn nm-btn-warn" onclick="pinTicketToMap(${t.id})">📍 Pin ke Peta</button>
                ${wa.length >= 9 ? `<a class="nm-btn" href="https://wa.me/${wa}?text=${waMsg}" target="_blank" rel="noopener">💬 WA</a>` : ''}
            </div>
        </article>`;
    }).join('');
}

async function quickTake(id) {
    try {
        const res = await fetch(`${TEK_API}?action=ticket_update`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': TEK_CSRF },
            body: JSON.stringify({ csrf: TEK_CSRF, id, status: 'proses', technician: TEK_USER })
        });
        const data = await res.json();
        if (!res.ok || !data.ok) throw new Error(data.message || 'Gagal update tiket.');
        allTickets = data.items || allTickets;
        tkToast('Tiket diambil oleh ' + TEK_USER);
        loadTickets();
    } catch (err) {
        tkToast(err.message, 'err');
    }
}

function openUpdateModal(id, defaultStatus) {
    const t = allTickets.find(x => Number(x.id) === Number(id));
    if (!t) return;
    document.getElementById('tk-upd-title').textContent = `✅ Update ${t.ticket_no} (${t.customer_name})`;
    document.getElementById('tu-id').value = String(t.id);
    document.getElementById('tu-status').value = defaultStatus || t.status;
    document.getElementById('tu-note').value = '';
    document.getElementById('tk-upd-modal').classList.add('open');
}

function pinTicketToMap(id) {
    const t = allTickets.find(x => Number(x.id) === Number(id));
    if (!t) return;
    switchTkTab('map');
    setTimeout(() => {
        if (tekMap) {
            tekMap.startPinCustomer({
                name: t.customer_name,
                phone: t.phone || '',
                address: t.address || '',
                notes: `${t.ticket_no}${t.package_name ? ' · ' + t.package_name : ''}`
            });
        }
    }, 200);
}

document.getElementById('tk-upd-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const payload = {
        csrf: TEK_CSRF,
        id: Number(document.getElementById('tu-id').value),
        status: document.getElementById('tu-status').value,
        note: document.getElementById('tu-note').value.trim()
    };
    try {
        const res = await fetch(`${TEK_API}?action=ticket_update`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': TEK_CSRF },
            body: JSON.stringify(payload)
        });
        const data = await res.json();
        if (!res.ok || !data.ok) throw new Error(data.message || 'Gagal menyimpan status.');
        closeTkModal('tk-upd-modal');
        tkToast(data.message || 'Status diperbarui.');
        loadTickets();
    } catch (err) {
        tkToast(err.message, 'err');
    }
});

document.getElementById('btn-new-ticket').addEventListener('click', () => {
    document.getElementById('tk-new-form').reset();
    document.getElementById('tk-new-modal').classList.add('open');
});

document.getElementById('tk-new-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const payload = Object.assign({ csrf: TEK_CSRF }, Object.fromEntries(new FormData(e.target).entries()));
    try {
        const res = await fetch(`${TEK_API}?action=ticket_create`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': TEK_CSRF },
            body: JSON.stringify(payload)
        });
        const data = await res.json();
        if (!res.ok || !data.ok) throw new Error(data.message || 'Gagal menyimpan laporan.');
        closeTkModal('tk-new-modal');
        tkToast(data.message || 'Laporan tersimpan.');
        loadTickets();
    } catch (err) {
        tkToast(err.message, 'err');
    }
});

document.querySelectorAll('[data-filter]').forEach(btn => {
    btn.addEventListener('click', () => {
        activeFilter = btn.dataset.filter;
        document.querySelectorAll('[data-filter]').forEach(b => b.classList.toggle('active', b.dataset.filter === activeFilter));
        renderTickets();
    });
});
document.getElementById('tk-search').addEventListener('input', renderTickets);
document.getElementById('btn-refresh-tickets').addEventListener('click', loadTickets);

// Tool 1: Cek Pelanggan MikroTik
async function searchMtClient() {
    const q = (document.getElementById('tool-mt-q').value || '').trim();
    const st = document.getElementById('tool-mt-status');
    const out = document.getElementById('tool-mt-res');
    st.textContent = 'Menghubungi MikroTik...';
    out.innerHTML = '';
    try {
        const res = await fetch(`${TEK_API}?action=mikrotik_clients&q=${encodeURIComponent(q)}`, { cache: 'no-store' });
        const data = await res.json();
        if (!data.ok) throw new Error(data.message || 'Gagal mengambil data.');
        const rows = data.clients || [];
        st.textContent = data.online
            ? `Ditemukan ${rows.length} pelanggan.`
            : (data.error || 'Router MikroTik sedang tidak terjangkau.');
        if (!rows.length) return;
        out.innerHTML = rows.map(c => `
            <div class="nm-mt-row">
                <div>
                    <div style="font-weight:800;font-size:13px;">${escH(c.name)} <span class="nm-badge ${['online','up','lunas','aktif'].includes(c.status) ? 'aktif' : 'gangguan'}">${escH(c.source.toUpperCase())} · ${escH(c.status)}</span></div>
                    <div style="font-size:11.5px;color:#64748b;">IP: <code>${escH(c.ip || '-')}</code>${c.username ? ` · User: <code>${escH(c.username)}</code>` : ''}${c.uptime ? ' · Uptime: ' + escH(c.uptime) : ''}${c.since ? ' · Sejak: ' + escH(c.since) : ''}${!c.is_active && c.last_logout ? ' · Logout: ' + escH(c.last_logout) : ''}</div>
                </div>
                <button type="button" class="nm-btn nm-btn-primary" onclick='pinClientFromTool(${JSON.stringify({type:c.suggested_type||"pelanggan",name:c.name,ip_address:c.ip||"",pppoe_user:c.username||"",phone:c.phone||"",status:c.map_status||"aktif"})})'>📍 Pin</button>
            </div>
        `).join('');
    } catch (err) {
        st.textContent = 'Error: ' + err.message;
    }
}
function pinClientFromTool(prefill) {
    switchTkTab('map');
    setTimeout(() => { if (tekMap) tekMap.startPinCustomer(prefill); }, 200);
}
document.getElementById('tool-mt-btn').addEventListener('click', searchMtClient);
document.getElementById('tool-mt-q').addEventListener('keydown', (e) => { if (e.key === 'Enter') searchMtClient(); });

// Tool 2: Kalkulator Redaman Optik FTTH
function calcFtth() {
    const tx     = parseFloat(document.getElementById('ftth-tx').value) || 0;
    const km     = Math.max(0, parseFloat(document.getElementById('ftth-km').value) || 0);
    const sp1    = parseFloat(document.getElementById('ftth-sp1').value) || 0;
    const sp2    = parseFloat(document.getElementById('ftth-sp2').value) || 0;
    const conn   = Math.max(0, parseInt(document.getElementById('ftth-conn').value, 10) || 0);
    const splice = Math.max(0, parseInt(document.getElementById('ftth-splice').value, 10) || 0);

    const fiberLoss  = km * 0.35;      // 1310/1490nm standar ~0.35 dB/km
    const connLoss   = conn * 0.5;     // ~0.5 dB per konektor
    const spliceLoss = splice * 0.1;   // ~0.1 dB per fusion splice
    const totalLoss  = sp1 + sp2 + fiberLoss + connLoss + spliceLoss;
    const rx         = tx - totalLoss;

    const out  = document.getElementById('ftth-out');
    const rxEl = document.getElementById('ftth-rx');
    const ntEl = document.getElementById('ftth-note');
    rxEl.textContent = `${rx.toFixed(2)} dBm`;

    let cls = 'ok', msg = 'Sinyal Bagus & Stabil (Ideal -12 s/d -23 dBm)';
    if (rx > -8) {
        cls = 'warn'; msg = 'Sinyal Terlalu Kuat (Overload > -8 dBm, cek attenuator)';
    } else if (rx < -27) {
        cls = 'bad'; msg = 'Sinyal Terlalu Lemah / Rentan LOS (< -27 dBm)';
    } else if (rx < -23) {
        cls = 'warn'; msg = 'Waspada / Mendekati Batas (-23 s/d -27 dBm)';
    }
    out.className = 'ftth-res ' + cls;
    ntEl.textContent = `Total Loss: ${totalLoss.toFixed(2)} dB · ${msg}`;
}
['ftth-tx','ftth-km','ftth-sp1','ftth-sp2','ftth-conn','ftth-splice'].forEach(id => {
    document.getElementById(id).addEventListener('input', calcFtth);
    document.getElementById(id).addEventListener('change', calcFtth);
});
calcFtth();

loadTickets();
</script>
</body>
</html>
