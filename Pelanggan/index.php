<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

if (session_status() === PHP_SESSION_NONE) {
    session_name('DOIT_PELANGGAN_SESS');
    session_set_cookie_params([
        'httponly' => true,
        'samesite' => 'Lax',
        'path'     => '/',
    ]);
    session_start();
}

$rootDir = dirname(__DIR__);
require_once $rootDir . '/db/install_guard.php';
if (doitNeedsInstall()) {
    $sn = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/Pelanggan/index.php'));
    $pd = rtrim(str_replace('\\', '/', dirname($sn)), '/');
    $rp = rtrim(str_replace('\\', '/', dirname($pd)), '/');
    if ($rp === '.' || $rp === '\\') {
        $rp = '';
    }
    doitRedirectToInstaller($rp);
}

require_once $rootDir . '/config/router-config.php';

if (!headers_sent()) {
    header('X-Content-Type-Options: nosniff');
    header('X-Frame-Options: SAMEORIGIN');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    header_remove('X-Powered-By');
    header('Content-Type: text/html; charset=utf-8');
}

$brandRaw = defined('HOTSPOT_DNS') && trim((string) HOTSPOT_DNS) !== ''
    ? trim((string) HOTSPOT_DNS)
    : (defined('ROUTER_NAME') && trim((string) ROUTER_NAME) !== '' ? trim((string) ROUTER_NAME) : 'DOiTWiFi');
$brandName = htmlspecialchars(str_replace('@', '', $brandRaw) ?: 'DOiTWiFi', ENT_QUOTES, 'UTF-8');

$routerQuery = '';
if (!empty($_GET['r'])) {
    $routerQuery = '&r=' . rawurlencode(trim((string) $_GET['r']));
} elseif (!empty($_GET['router'])) {
    $routerQuery = '&router=' . (int) $_GET['router'];
}

$scriptName   = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? '/Pelanggan/index.php'));
$pelangganDir = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
$apiBase      = $pelangganDir . '/api.php';
$apkUrl       = $pelangganDir . '/download_apk.php';
$initialLoggedIn = !empty($_SESSION['pelanggan_code']);
$initialCode = htmlspecialchars((string) ($_SESSION['pelanggan_code'] ?? ''), ENT_QUOTES, 'UTF-8');
$waAdmin = htmlspecialchars(defined('ROUTER_WA_ADMIN') ? (string) ROUTER_WA_ADMIN : '', ENT_QUOTES, 'UTF-8');
?><!doctype html>
<html lang="id">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1,viewport-fit=cover">
<meta name="theme-color" content="#0f172a">
<title>Portal Pelanggan — <?= $brandName ?></title>
<style>
:root{
  --bg:#f1f5f9;
  --surface:#ffffff;
  --surface-2:#f8fafc;
  --text:#0f172a;
  --muted:#64748b;
  --border:#e2e8f0;
  --primary:#2563eb;
  --primary-d:#1d4ed8;
  --primary-soft:#eff6ff;
  --ok:#059669;
  --ok-soft:#ecfdf5;
  --warn:#d97706;
  --warn-soft:#fffbeb;
  --bad:#dc2626;
  --bad-soft:#fef2f2;
  --radius:16px;
  --shadow:0 10px 30px -12px rgba(15,23,42,.12),0 2px 6px rgba(15,23,42,.04);
}
*{box-sizing:border-box;-webkit-tap-highlight-color:transparent}
html,body{margin:0;padding:0;background:var(--bg);color:var(--text);font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Inter,Arial,sans-serif;line-height:1.45;min-height:100vh}
body{background:radial-gradient(circle at 15% -5%,#dbeafe 0%,transparent 42%),radial-gradient(circle at 85% 0%,#e0f2fe 0%,transparent 35%),var(--bg)}
.wrap{width:100%;max-width:460px;margin:0 auto;padding:18px 14px 40px}
.hidden{display:none!important}

/* Brand & Header */
.brand-top{display:flex;align-items:center;justify-content:center;gap:10px;margin:28px 0 22px}
.brand-logo{width:42px;height:42px;border-radius:12px;background:linear-gradient(135deg,#2563eb,#0ea5e9);display:grid;place-items:center;color:#fff;box-shadow:0 8px 20px -6px rgba(37,99,235,.55)}
.brand-name{font-size:20px;font-weight:800;letter-spacing:-.02em;color:var(--text)}
.brand-sub{font-size:12px;color:var(--muted);font-weight:500}

.topbar{display:flex;align-items:center;justify-content:space-between;gap:10px;margin:4px 0 14px}
.topbar-left{display:flex;align-items:center;gap:10px;min-width:0}
.topbar-logo{width:36px;height:36px;border-radius:10px;background:linear-gradient(135deg,#2563eb,#0ea5e9);display:grid;place-items:center;color:#fff;flex-shrink:0}
.topbar-title{font-weight:800;font-size:15px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
.topbar-code{font-size:12px;color:var(--muted);font-family:ui-monospace,SFMono-Regular,Consolas,monospace}
.icon-btns{display:flex;gap:6px}
.icon-btn{width:36px;height:36px;border-radius:10px;border:1px solid var(--border);background:var(--surface);color:var(--text);display:grid;place-items:center;cursor:pointer;transition:.15s}
.icon-btn:hover{background:var(--surface-2)}
.icon-btn:active{transform:scale(.96)}
.icon-btn.danger{color:var(--bad)}

/* Cards */
.card{background:var(--surface);border:1px solid var(--border);border-radius:var(--radius);padding:20px;box-shadow:var(--shadow)}
.card + .card{margin-top:12px}

/* Forms */
h1.title{margin:0 0 6px;font-size:20px;font-weight:800;letter-spacing:-.02em}
p.desc{margin:0 0 18px;font-size:13.5px;color:var(--muted)}
.field{margin-bottom:13px}
.field label{display:block;font-size:12px;font-weight:700;color:var(--text);margin-bottom:6px;text-transform:uppercase;letter-spacing:.03em}
.input{width:100%;height:46px;padding:0 14px;border:1.5px solid var(--border);border-radius:12px;background:var(--surface-2);color:var(--text);font-size:15px;font-weight:600;outline:none;transition:.15s}
.input:focus{border-color:var(--primary);background:#fff;box-shadow:0 0 0 3px rgba(37,99,235,.12)}
.input.mono{font-family:ui-monospace,SFMono-Regular,Consolas,monospace;letter-spacing:.06em}
.btn{width:100%;height:46px;border:none;border-radius:12px;font-size:14.5px;font-weight:700;cursor:pointer;display:inline-flex;align-items:center;justify-content:center;gap:8px;transition:.15s}
.btn:active{transform:scale(.98)}
.btn:disabled{opacity:.6;cursor:not-allowed;transform:none}
.btn-primary{background:linear-gradient(135deg,var(--primary),#0284c7);color:#fff;box-shadow:0 8px 18px -8px rgba(37,99,235,.65)}
.btn-primary:hover:not(:disabled){filter:brightness(1.04)}
.btn-soft{background:var(--surface-2);color:var(--text);border:1px solid var(--border)}
.btn-soft:hover:not(:disabled){background:#e2e8f0}
.btn-ok{background:var(--ok);color:#fff}
.btn-apk{margin-top:10px;background:linear-gradient(135deg,#0f172a,#1e3a8a);color:#fff;text-decoration:none;border:1px solid rgba(56,189,248,.35);box-shadow:0 8px 18px -10px rgba(15,23,42,.55)}
.btn-apk:hover{filter:brightness(1.08)}
.apk-note{margin:8px 0 0;font-size:11.5px;color:var(--muted);text-align:center}

/* Alerts */
.alert{padding:11px 13px;border-radius:12px;font-size:13px;font-weight:500;margin-bottom:14px;border:1px solid transparent}
.alert.err{background:var(--bad-soft);color:var(--bad);border-color:#fecaca}
.alert.ok{background:var(--ok-soft);color:var(--ok);border-color:#a7f3d0}
.alert.warn{background:var(--warn-soft);color:var(--warn);border-color:#fde68a}
.alert.info{background:var(--primary-soft);color:var(--primary-d);border-color:#bfdbfe}

/* Binding Box */
.bind-box{margin-top:14px;padding:15px;border-radius:14px;background:#f8fafc;border:1.5px dashed #93c5fd}
.bind-box h3{margin:0 0 4px;font-size:14.5px;color:var(--primary-d)}
.bind-box p{margin:0 0 12px;font-size:12.5px;color:var(--muted)}
.row2{display:grid;grid-template-columns:1fr 1fr;gap:8px}

/* Hero Status */
.hero{background:linear-gradient(135deg,#0f172a 0%,#1e3a8a 100%);color:#fff;border:none;position:relative;overflow:hidden}
.hero::after{content:"";position:absolute;right:-35px;top:-35px;width:130px;height:130px;border-radius:50%;background:rgba(56,189,248,.16)}
.hero-top{display:flex;align-items:center;justify-content:space-between;gap:8px;margin-bottom:14px;position:relative;z-index:1}
.badge{display:inline-flex;align-items:center;gap:6px;padding:5px 11px;border-radius:999px;font-size:12px;font-weight:700;letter-spacing:.01em}
.badge .dot{width:7px;height:7px;border-radius:50%;background:currentColor}
.badge.aktif{background:rgba(16,185,129,.22);color:#6ee7b7}
.badge.belum_aktif{background:rgba(245,158,11,.24);color:#fcd34d}
.badge.expired,.badge.nonaktif{background:rgba(239,68,68,.24);color:#fca5a5}
.badge.binding{background:rgba(56,189,248,.22);color:#7dd3fc}
.online-pill{font-size:11.5px;font-weight:700;color:#86efac;display:inline-flex;align-items:center;gap:5px}
.online-pill i{width:7px;height:7px;border-radius:50%;background:#4ade80;display:inline-block;box-shadow:0 0 0 3px rgba(74,222,128,.25)}
.hero-label{font-size:12px;color:rgba(255,255,255,.72);margin-bottom:3px;position:relative;z-index:1}
.hero-value{font-size:21px;font-weight:800;letter-spacing:-.015em;position:relative;z-index:1}
.hero-rem{font-size:13px;color:#93c5fd;font-weight:600;margin-top:3px;position:relative;z-index:1}
.hero-cta{margin-top:16px;position:relative;z-index:1}
.hero-cta .btn{background:#fff;color:#0f172a;box-shadow:none}
.hero-cta .btn:hover{background:#f1f5f9}

/* Info Grid */
.grid-info{display:grid;grid-template-columns:1fr 1fr;gap:10px;margin-top:12px}
.info-tile{background:var(--surface);border:1px solid var(--border);border-radius:14px;padding:13px;box-shadow:0 2px 8px -4px rgba(15,23,42,.08);min-width:0}
.info-k{display:flex;align-items:center;gap:6px;font-size:11.5px;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.03em;margin-bottom:6px}
.info-k svg{width:14px;height:14px;color:var(--primary);flex-shrink:0}
.info-v{font-size:14px;font-weight:800;color:var(--text);word-break:break-word}
.info-s{font-size:11.5px;color:var(--muted);margin-top:3px;word-break:break-word;font-family:ui-monospace,SFMono-Regular,Consolas,monospace}
.info-tile.full{grid-column:1 / -1}
.quota-bar{height:7px;border-radius:999px;background:var(--border);overflow:hidden;margin-top:8px}
.quota-bar > i{display:block;height:100%;border-radius:999px;background:linear-gradient(90deg,var(--primary),#0ea5e9);transition:width .25s ease}
.quota-bar.high > i{background:linear-gradient(90deg,var(--warn),var(--bad))}

/* Modal / Sheet */
.overlay{position:fixed;inset:0;background:rgba(15,23,42,.55);backdrop-filter:blur(2px);display:flex;align-items:flex-end;justify-content:center;z-index:50;padding:12px}
@media(min-width:520px){.overlay{align-items:center}}
.sheet{width:100%;max-width:460px;max-height:92vh;overflow:auto;background:var(--surface);border-radius:20px;padding:20px;box-shadow:0 24px 50px -12px rgba(15,23,42,.35)}
.sheet-head{display:flex;align-items:center;justify-content:space-between;margin-bottom:14px}
.sheet-head h2{margin:0;font-size:17px;font-weight:800}
.close-btn{width:34px;height:34px;border-radius:10px;border:1px solid var(--border);background:var(--surface-2);color:var(--text);font-size:18px;line-height:1;cursor:pointer}

.tabs{display:grid;grid-template-columns:1fr 1fr;gap:6px;background:var(--surface-2);padding:4px;border-radius:12px;margin-bottom:14px;border:1px solid var(--border)}
.tab{border:none;background:transparent;padding:9px 10px;border-radius:9px;font-size:13px;font-weight:700;color:var(--muted);cursor:pointer;transition:.15s}
.tab.active{background:#fff;color:var(--primary);box-shadow:0 2px 6px rgba(15,23,42,.08)}

/* Package list */
.pkg-list{display:flex;flex-direction:column;gap:8px}
.pkg-item{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:13px 14px;border:1.5px solid var(--border);border-radius:13px;background:#fff;cursor:pointer;text-align:left;width:100%;transition:.15s}
.pkg-item:hover{border-color:var(--primary);background:var(--primary-soft)}
.pkg-name{font-size:14.5px;font-weight:800;color:var(--text)}
.pkg-meta{font-size:12px;color:var(--muted);margin-top:2px}
.pkg-price{font-size:15px;font-weight:800;color:var(--primary);white-space:nowrap}

/* QRIS View */
.qris-box{text-align:center}
.qris-img{width:220px;height:220px;max-width:100%;object-fit:contain;border:1px solid var(--border);border-radius:14px;padding:8px;background:#fff;margin:8px auto;display:block}
.qris-total{font-size:24px;font-weight:900;color:var(--text);letter-spacing:-.02em;margin:6px 0 2px}
.qris-note{font-size:12px;color:var(--muted);margin:0 0 12px}
.qris-status{display:inline-flex;align-items:center;gap:7px;padding:6px 12px;border-radius:999px;background:var(--warn-soft);color:var(--warn);font-size:12.5px;font-weight:700;margin-bottom:12px}
.spin{width:13px;height:13px;border:2px solid currentColor;border-top-color:transparent;border-radius:50%;animation:sp .8s linear infinite;display:inline-block}
@keyframes sp{to{transform:rotate(360deg)}}

.foot{text-align:center;font-size:11.5px;color:var(--muted);margin-top:20px}
</style>
</head>
<body>
<div class="wrap">

  <!-- VIEW 1: LOGIN -->
  <section id="viewLogin" class="<?= $initialLoggedIn ? 'hidden' : '' ?>">
    <div class="brand-top">
      <div class="brand-logo" aria-hidden="true">
        <svg width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.55a11 11 0 0 1 14.08 0"/><path d="M1.42 9a16 16 0 0 1 21.16 0"/><path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><line x1="12" y1="20" x2="12.01" y2="20"/></svg>
      </div>
      <div>
        <div class="brand-name"><?= $brandName ?></div>
        <div class="brand-sub">Portal Pelanggan Hotspot</div>
      </div>
    </div>

    <div class="card">
      <h1 class="title">Cek &amp; Kelola Voucher</h1>
      <p class="desc">Masukkan kode voucher Anda untuk melihat masa aktif, paket, perangkat, dan perpanjang otomatis.</p>

      <div id="loginAlert" class="alert hidden"></div>

      <form id="loginForm" autocomplete="off">
        <div class="field">
          <label for="voucherCode">Kode Voucher</label>
          <input id="voucherCode" class="input mono" type="text" placeholder="Contoh: AB12CD" maxlength="48" required autofocus>
        </div>
        <button id="loginBtn" class="btn btn-primary" type="submit">Masuk</button>
      </form>

      <button id="autoLoginBtn" class="btn btn-soft" type="button" style="margin-top:8px">Deteksi Otomatis (IP / MAC Binding)</button>

      <a class="btn btn-apk" href="<?= htmlspecialchars($apkUrl, ENT_QUOTES, 'UTF-8') ?>" download="KWHotspot-Pelanggan.apk">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
        Download Aplikasi Android (APK)
      </a>
      <p class="apk-note">Akses lebih cepat dari HP · Otomatis lokal &amp; online</p>

      <!-- Auto-Binding Box jika kode belum ada di /ip/hotspot/user -->
      <div id="bindBox" class="bind-box hidden">
        <h3>Kode Belum Terdaftar</h3>
        <p>Aktifkan kode <strong id="bindCodeLabel"></strong> dengan auto-binding perangkat ini agar langsung terhubung dan login otomatis.</p>
        <div class="row2">
          <div class="field">
            <label for="bindIp">IP Perangkat</label>
            <input id="bindIp" class="input mono" style="height:40px;font-size:13px" type="text" placeholder="192.168.x.x">
          </div>
          <div class="field">
            <label for="bindMac">MAC Address</label>
            <input id="bindMac" class="input mono" style="height:40px;font-size:13px" type="text" placeholder="AA:BB:CC:DD:EE:FF">
          </div>
        </div>
        <button id="bindBtn" class="btn btn-ok" type="button">Binding &amp; Login Otomatis</button>
      </div>
    </div>

    <div class="foot">&copy; <?= date('Y') ?> <?= $brandName ?> · Ringan &amp; Cepat</div>
  </section>

  <!-- VIEW 2: DASHBOARD -->
  <section id="viewDash" class="<?= $initialLoggedIn ? '' : 'hidden' ?>">
    <header class="topbar">
      <div class="topbar-left">
        <div class="topbar-logo" aria-hidden="true">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.55a11 11 0 0 1 14.08 0"/><path d="M1.42 9a16 16 0 0 1 21.16 0"/><path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><line x1="12" y1="20" x2="12.01" y2="20"/></svg>
        </div>
        <div style="min-width:0">
          <div class="topbar-title"><?= $brandName ?></div>
          <div class="topbar-code" id="dashCode"><?= $initialCode ?></div>
        </div>
      </div>
      <div class="icon-btns">
        <button class="icon-btn" id="btnRefresh" type="button" title="Muat ulang status" aria-label="Muat ulang">
          <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><polyline points="23 4 23 10 17 10"/><path d="M20.49 15a9 9 0 1 1-2.12-9.36L23 10"/></svg>
        </button>
        <button class="icon-btn danger" id="btnLogout" type="button" title="Keluar" aria-label="Keluar">
          <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" y1="12" x2="9" y2="12"/></svg>
        </button>
      </div>
    </header>

    <div id="dashAlert" class="alert hidden"></div>

    <div class="card hero">
      <div class="hero-top">
        <span id="statusBadge" class="badge aktif"><span class="dot"></span><span id="statusText">Memuat...</span></span>
        <span id="onlinePill" class="online-pill hidden"><i></i>Online</span>
      </div>
      <div class="hero-label">Masa Aktif</div>
      <div class="hero-value" id="heroMasaAktif">-</div>
      <div class="hero-rem" id="heroRemaining"></div>
      <div class="hero-cta">
        <button id="btnOpenExtend" class="btn" type="button">+ Perpanjang Masa Aktif</button>
      </div>
    </div>

    <div class="grid-info">
      <div class="info-tile">
        <div class="info-k">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="3" y="4" width="18" height="18" rx="2"/><line x1="16" y1="2" x2="16" y2="6"/><line x1="8" y1="2" x2="8" y2="6"/><line x1="3" y1="10" x2="21" y2="10"/></svg>
          Masa Aktif
        </div>
        <div class="info-v" id="infoMasa">-</div>
        <div class="info-s" id="infoComment">-</div>
      </div>

      <div class="info-tile">
        <div class="info-k">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/></svg>
          Paket
        </div>
        <div class="info-v" id="infoPaket">-</div>
        <div class="info-s" id="infoPaketSub">-</div>
      </div>

      <div class="info-tile">
        <div class="info-k">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"/><circle cx="12" cy="10" r="3"/></svg>
          IP / Lokasi
        </div>
        <div class="info-v" id="infoIp">-</div>
        <div class="info-s" id="infoLokasi">-</div>
      </div>

      <div class="info-tile">
        <div class="info-k">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><rect x="5" y="2" width="14" height="20" rx="2"/><line x1="12" y1="18" x2="12.01" y2="18"/></svg>
          HP / Perangkat
        </div>
        <div class="info-v" id="infoHp">-</div>
        <div class="info-s" id="infoMac">-</div>
      </div>

      <div class="info-tile full">
        <div class="info-k">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M12 20V10"/><path d="M18 20V4"/><path d="M6 20v-4"/></svg>
          Kuota / Pemakaian Data
        </div>
        <div class="info-v" id="infoKuota">-</div>
        <div class="info-s" id="infoKuotaSub">-</div>
        <div class="quota-bar hidden" id="infoKuotaBar"><i id="infoKuotaFill" style="width:0%"></i></div>
      </div>
    </div>

    <div class="card" style="margin-top:12px;padding:16px">
      <a class="btn btn-apk" style="margin-top:0" href="<?= htmlspecialchars($apkUrl, ENT_QUOTES, 'UTF-8') ?>" download="KWHotspot-Pelanggan.apk">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
        Download Aplikasi Android (APK)
      </a>
      <p class="apk-note">Pasang di HP untuk cek voucher &amp; perpanjang lebih cepat</p>
    </div>

    <?php if ($waAdmin !== ''): ?>
    <div class="foot">Butuh bantuan? <a href="https://wa.me/<?= preg_replace('/\D+/', '', $waAdmin) ?>" target="_blank" rel="noopener" style="color:var(--primary);font-weight:700;text-decoration:none">Hubungi Admin WA</a></div>
    <?php else: ?>
    <div class="foot">&copy; <?= date('Y') ?> <?= $brandName ?></div>
    <?php endif; ?>
  </section>

</div>

<!-- MODAL PERPANJANG -->
<div id="extendModal" class="overlay hidden" role="dialog" aria-modal="true" aria-labelledby="extendTitle">
  <div class="sheet">
    <div class="sheet-head">
      <h2 id="extendTitle">Perpanjang Masa Aktif</h2>
      <button class="close-btn" id="btnCloseExtend" type="button" aria-label="Tutup">&times;</button>
    </div>

    <div class="tabs">
      <button class="tab active" data-tab="qris" type="button">QRIS Instan</button>
      <button class="tab" data-tab="seller" type="button">Voucher Seller</button>
    </div>

    <div id="extendAlert" class="alert hidden"></div>

    <!-- TAB QRIS -->
    <div id="tabQris">
      <div id="pkgWrap">
        <p class="desc" style="margin-bottom:10px">Pilih paket untuk menambah masa aktif voucher Anda secara otomatis setelah pembayaran.</p>
        <div id="pkgList" class="pkg-list"><div style="color:var(--muted);font-size:13px;text-align:center;padding:18px 0">Memuat daftar paket...</div></div>
      </div>

      <div id="qrisWrap" class="qris-box hidden">
        <div class="qris-status"><span class="spin"></span><span id="qrisStatusText">Menunggu pembayaran...</span></div>
        <div id="qrisPkgLabel" style="font-size:13px;font-weight:700;color:var(--muted)"></div>
        <img id="qrisImg" class="qris-img" src="" alt="QRIS Pembayaran">
        <div class="qris-total" id="qrisTotal">Rp 0</div>
        <p class="qris-note">Scan QRIS &amp; bayar <strong>tepat sesuai nominal</strong> agar masa aktif bertambah otomatis.</p>
        <div class="row2">
          <button id="btnCopyTotal" class="btn btn-soft" type="button">Salin Nominal</button>
          <button id="btnBackPkg" class="btn btn-soft" type="button">Ganti Paket</button>
        </div>
      </div>
    </div>

    <!-- TAB VOUCHER SELLER -->
    <div id="tabSeller" class="hidden">
      <p class="desc" style="margin-bottom:12px">Masukkan kode voucher baru dari seller (belum pernah dipakai). Masa aktif paketnya akan langsung ditambahkan ke voucher Anda.</p>
      <form id="sellerForm" autocomplete="off">
        <div class="field">
          <label for="sellerCode">Kode Voucher Seller</label>
          <input id="sellerCode" class="input mono" type="text" placeholder="Masukkan kode voucher..." maxlength="48" required>
        </div>
        <button id="sellerBtn" class="btn btn-primary" type="submit">Tambahkan Masa Aktif</button>
      </form>
    </div>
  </div>
</div>

<script>
(function(){
  const API = <?= json_encode($apiBase) ?>;
  const RQ  = <?= json_encode($routerQuery) ?>;
  const $   = (id) => document.getElementById(id);

  let pollTimer = null;
  let activeTotal = 0;
  let packagesLoaded = false;

  const rp = (n) => 'Rp ' + Number(n || 0).toLocaleString('id-ID');

  function url(action, extra){
    return `${API}?action=${encodeURIComponent(action)}${RQ}${extra || ''}`;
  }

  function showAlert(el, msg, type){
    if(!msg){ el.className = 'alert hidden'; el.textContent = ''; return; }
    el.className = `alert ${type || 'err'}`;
    el.textContent = msg;
  }

  async function req(action, opts, extraQuery){
    const res = await fetch(url(action, extraQuery), {
      credentials: 'same-origin',
      headers: opts && opts.body ? {'Content-Type': 'application/json'} : undefined,
      ...opts
    });
    const text = await res.text();
    let data;
    try {
      data = JSON.parse(text);
    } catch (_) {
      data = {ok:false, message:`Respons server tidak valid (HTTP ${res.status}).`};
    }
    return {status: res.status, data};
  }

  function renderDash(p){
    if(!p) return;
    $('dashCode').textContent = p.code || '-';

    const badge = $('statusBadge');
    badge.className = `badge ${p.status_key || 'aktif'}`;
    $('statusText').textContent = p.status_label || 'Aktif';
    $('onlinePill').classList.toggle('hidden', !p.is_online);

    $('heroMasaAktif').textContent = p.masa_aktif || '-';
    $('heroRemaining').textContent = (p.remaining && p.remaining !== '-') ? `Sisa: ${p.remaining}` : '';

    $('infoMasa').textContent = p.masa_aktif || '-';
    $('infoComment').textContent = p.comment ? `Comment: ${p.comment}` : (p.source === 'ip-binding' ? 'IP-Binding' : '-');

    const pkt = p.paket || {};
    $('infoPaket').textContent = pkt.display_name || pkt.name || '-';
    const subParts = [];
    if(pkt.rate_limit) subParts.push(pkt.rate_limit);
    if(pkt.validity) subParts.push(pkt.validity);
    if(pkt.name && pkt.name !== pkt.display_name) subParts.push(pkt.name);
    $('infoPaketSub').textContent = subParts.length ? subParts.join(' · ') : '-';

    $('infoIp').textContent = p.ip || '-';
    $('infoLokasi').textContent = (p.lokasi && p.lokasi !== '-') ? `Lokasi: ${p.lokasi}` : '-';

    $('infoHp').textContent = p.hp || '-';
    $('infoMac').textContent = p.mac && p.mac !== '-' ? p.mac : (p.arp_interface || '-');

    $('infoKuota').textContent = p.kuota || 'Unlimited';
    $('infoKuotaSub').textContent = p.kuota_sub || '-';
    const qBar = $('infoKuotaBar');
    const qFill = $('infoKuotaFill');
    if (typeof p.kuota_pct === 'number' && !Number.isNaN(p.kuota_pct)) {
      const pct = Math.max(0, Math.min(100, p.kuota_pct));
      qBar.classList.remove('hidden');
      qBar.classList.toggle('high', pct >= 85);
      qFill.style.width = `${pct}%`;
    } else {
      qBar.classList.add('hidden');
      qBar.classList.remove('high');
      qFill.style.width = '0%';
    }

    $('viewLogin').classList.add('hidden');
    $('viewDash').classList.remove('hidden');
  }

  function showLogin(){
    stopPoll();
    $('viewDash').classList.add('hidden');
    $('viewLogin').classList.remove('hidden');
  }

  async function loadMe(){
    showAlert($('dashAlert'), '');
    const {status, data} = await req('me', {method:'GET'});
    if(data.ok && data.pelanggan){
      renderDash(data.pelanggan);
    } else if(status === 401){
      showLogin();
      if(data.message) showAlert($('loginAlert'), data.message, 'warn');
    } else {
      showAlert($('dashAlert'), data.message || 'Gagal memuat data.', 'err');
    }
  }

  // Deteksi IP lokal (RFC1918) via WebRTC walaupun portal dibuka secara online
  function isPrivateIpv4(ip){
    const m = /^(\d+)\.(\d+)\.(\d+)\.(\d+)$/.exec(String(ip || ''));
    if(!m) return false;
    const a = Number(m[1]), b = Number(m[2]);
    return a === 10 || (a === 172 && b >= 16 && b <= 31) || (a === 192 && b === 168);
  }

  let cachedLocalIp = '';
  function detectLocalIp(){
    if(cachedLocalIp) return Promise.resolve(cachedLocalIp);
    const RTCPC = window.RTCPeerConnection || window.webkitRTCPeerConnection || window.mozRTCPeerConnection;
    if(!RTCPC) return Promise.resolve('');
    return new Promise((resolve) => {
      let done = false;
      let pc = null;
      const finish = (ip) => {
        if(done) return;
        done = true;
        if(ip) cachedLocalIp = ip;
        try { if(pc) pc.close(); } catch (_) {}
        resolve(ip || '');
      };
      const timer = setTimeout(() => finish(''), 800);
      try{
        pc = new RTCPC({iceServers: []});
        pc.createDataChannel('');
        pc.onicecandidate = (ev) => {
          if(!ev || !ev.candidate || !ev.candidate.candidate) return;
          const matches = ev.candidate.candidate.match(/(?:\d{1,3}\.){3}\d{1,3}/g) || [];
          const priv = matches.find(isPrivateIpv4);
          if(priv){
            clearTimeout(timer);
            finish(priv);
          }
        };
        pc.createOffer()
          .then((offer) => pc.setLocalDescription(offer))
          .catch(() => { clearTimeout(timer); finish(''); });
      } catch (_) {
        clearTimeout(timer);
        finish('');
      }
    });
  }

  // LOGIN
  $('loginForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const code = $('voucherCode').value.trim();
    if(!code) return;
    showAlert($('loginAlert'), '');
    $('bindBox').classList.add('hidden');

    const btn = $('loginBtn');
    btn.disabled = true; btn.textContent = 'Memeriksa...';
    try{
      const localIp = await detectLocalIp();
      const payload = localIp ? {code, ip: localIp, auto_bind: true} : {code, auto_bind: true};
      const {data} = await req('login', {method:'POST', body: JSON.stringify(payload)});
      if(data.ok && data.pelanggan){
        renderDash(data.pelanggan);
        if(data.message && data.mode === 'auto-binding'){
          showAlert($('dashAlert'), data.message, 'ok');
        }
        return;
      }
      if(data.need_binding){
        $('bindCodeLabel').textContent = data.code || code;
        $('bindIp').value = (data.detected && data.detected.ip) || '';
        $('bindMac').value = (data.detected && data.detected.mac) || '';
        $('bindBox').classList.remove('hidden');
        showAlert($('loginAlert'), data.message || 'Kode belum terdaftar.', 'info');
        return;
      }
      showAlert($('loginAlert'), data.message || 'Login gagal.', 'err');
    } finally {
      btn.disabled = false; btn.textContent = 'Masuk';
    }
  });

  // AUTO-BINDING LOGIN
  $('bindBtn').addEventListener('click', async () => {
    const code = $('voucherCode').value.trim();
    const ip   = $('bindIp').value.trim();
    const mac  = $('bindMac').value.trim();
    const btn  = $('bindBtn');
    btn.disabled = true; btn.textContent = 'Memproses Binding...';
    showAlert($('loginAlert'), '');
    try{
      const {data} = await req('bind_login', {method:'POST', body: JSON.stringify({code, ip, mac})});
      if(data.ok && data.pelanggan){
        renderDash(data.pelanggan);
        showAlert($('dashAlert'), data.message || 'Binding berhasil!', 'ok');
      } else {
        showAlert($('loginAlert'), data.message || 'Gagal melakukan binding.', 'err');
      }
    } finally {
      btn.disabled = false; btn.textContent = 'Binding & Login Otomatis';
    }
  });

  // REFRESH & LOGOUT
  $('btnRefresh').addEventListener('click', loadMe);
  $('btnLogout').addEventListener('click', async () => {
    await req('logout', {method:'POST'});
    $('voucherCode').value = '';
    $('bindBox').classList.add('hidden');
    showAlert($('loginAlert'), '');
    showLogin();
  });

  // EXTEND MODAL
  function openExtend(){
    showAlert($('extendAlert'), '');
    $('extendModal').classList.remove('hidden');
    if(!packagesLoaded) loadPackages();
  }
  function closeExtend(){
    stopPoll();
    $('extendModal').classList.add('hidden');
  }
  $('btnOpenExtend').addEventListener('click', openExtend);
  $('btnCloseExtend').addEventListener('click', closeExtend);
  $('extendModal').addEventListener('click', (e) => {
    if(e.target === $('extendModal')) closeExtend();
  });

  // TABS
  document.querySelectorAll('.tab').forEach((tab) => {
    tab.addEventListener('click', () => {
      document.querySelectorAll('.tab').forEach((t) => t.classList.remove('active'));
      tab.classList.add('active');
      const target = tab.dataset.tab;
      $('tabQris').classList.toggle('hidden', target !== 'qris');
      $('tabSeller').classList.toggle('hidden', target !== 'seller');
      showAlert($('extendAlert'), '');
    });
  });

  // PACKAGES
  async function loadPackages(){
    const list = $('pkgList');
    const {data} = await req('packages', {method:'GET'});
    if(!data.ok || !Array.isArray(data.packages) || !data.packages.length){
      list.innerHTML = '<div class="alert warn" style="margin:0">Belum ada paket tersedia di database.</div>';
      return;
    }
    packagesLoaded = true;
    list.innerHTML = '';
    data.packages.forEach((p) => {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'pkg-item';
      const meta = [p.duration_label || p.validity, p.limit_bytes ? `Kuota ${p.limit_bytes}` : ''].filter(Boolean).join(' · ');
      btn.innerHTML = `<div><div class="pkg-name"></div><div class="pkg-meta"></div></div><div class="pkg-price">${rp(p.amount)}</div>`;
      btn.querySelector('.pkg-name').textContent = p.name || p.profile;
      btn.querySelector('.pkg-meta').textContent = meta || p.profile;
      btn.addEventListener('click', () => startQris(p));
      list.appendChild(btn);
    });
  }

  // QRIS
  function stopPoll(){
    if(pollTimer){ clearInterval(pollTimer); pollTimer = null; }
  }

  async function startQris(pkg){
    showAlert($('extendAlert'), '');
    stopPoll();
    const {data} = await req('extend_qris', {method:'POST', body: JSON.stringify({paket_id: pkg.id})});
    if(!data.ok){
      showAlert($('extendAlert'), data.message || 'Gagal membuat QRIS.', 'err');
      return;
    }
    activeTotal = data.total || pkg.amount;
    $('qrisPkgLabel').textContent = `${data.package_name || pkg.name} (+${data.duration_label || pkg.duration_label})`;
    $('qrisImg').src = data.qr_image || '';
    $('qrisTotal').textContent = rp(activeTotal);
    $('qrisStatusText').textContent = 'Menunggu pembayaran...';
    $('pkgWrap').classList.add('hidden');
    $('qrisWrap').classList.remove('hidden');

    const oid = data.order_id;
    pollTimer = setInterval(async () => {
      const {data: st} = await req('order_status', {method:'GET'}, `&order_id=${encodeURIComponent(oid)}`);
      if(!st.ok) return;
      if(st.paid){
        stopPoll();
        if(st.pelanggan) renderDash(st.pelanggan);
        closeExtend();
        showAlert($('dashAlert'), 'Pembayaran diterima! Masa aktif voucher berhasil diperpanjang.', 'ok');
      } else if(st.status === 'expired' || st.status === 'failed'){
        stopPoll();
        showAlert($('extendAlert'), 'QRIS sudah kedaluwarsa. Silakan buat ulang.', 'warn');
        $('qrisWrap').classList.add('hidden');
        $('pkgWrap').classList.remove('hidden');
      }
    }, 3000);
  }

  $('btnBackPkg').addEventListener('click', () => {
    stopPoll();
    $('qrisWrap').classList.add('hidden');
    $('pkgWrap').classList.remove('hidden');
  });

  $('btnCopyTotal').addEventListener('click', () => {
    if(!activeTotal) return;
    navigator.clipboard?.writeText(String(activeTotal)).then(() => {
      const b = $('btnCopyTotal');
      b.textContent = 'Tersalin!';
      setTimeout(() => b.textContent = 'Salin Nominal', 1500);
    }).catch(() => {});
  });

  // REDEEM VOUCHER SELLER
  $('sellerForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const sellerCode = $('sellerCode').value.trim();
    if(!sellerCode) return;
    showAlert($('extendAlert'), '');
    const btn = $('sellerBtn');
    btn.disabled = true; btn.textContent = 'Memproses...';
    try{
      const {data} = await req('extend_voucher', {method:'POST', body: JSON.stringify({seller_code: sellerCode})});
      if(data.ok){
        $('sellerCode').value = '';
        if(data.pelanggan) renderDash(data.pelanggan);
        closeExtend();
        showAlert($('dashAlert'), data.message || 'Masa aktif berhasil ditambahkan!', 'ok');
      } else {
        showAlert($('extendAlert'), data.message || 'Gagal menggunakan voucher seller.', 'err');
      }
    } finally {
      btn.disabled = false; btn.textContent = 'Tambahkan Masa Aktif';
    }
  });

  // AUTO-LOGIN DARI IP / MAC BINDING
  let autoDetecting = false;
  async function tryAutoLogin(silent){
    if(autoDetecting) return;
    autoDetecting = true;
    const btn = $('autoLoginBtn');
    if(btn){
      btn.disabled = true;
      btn.textContent = 'Mendeteksi perangkat...';
    }
    if(!silent) showAlert($('loginAlert'), '');
    try{
      const localIp = await detectLocalIp();
      const extraQ = localIp ? `&ip=${encodeURIComponent(localIp)}` : '';
      const {data} = await req('auto_login', {method:'GET'}, extraQ);
      if(data.ok && data.pelanggan){
        if(data.code) $('voucherCode').value = data.code;
        renderDash(data.pelanggan);
        showAlert($('dashAlert'), data.message || 'Berhasil login otomatis dari IP/MAC binding.', 'ok');
        return;
      }
      if(!silent){
        const det = data.detected || {};
        const ipLabel = det.local_ip
          ? `IP Lokal: ${det.local_ip}` + (det.public_ip ? ` · Publik: ${det.public_ip}` : '')
          : (det.ip ? `IP: ${det.ip}` : '');
        const info = [ipLabel, det.mac ? `MAC: ${det.mac}` : ''].filter(Boolean).join(' · ');
        const msg = (data.message || 'Belum ada voucher yang ter-binding.') + (info ? ` (${info})` : '');
        showAlert($('loginAlert'), msg, 'info');
      }
    } catch (_) {
      if(!silent) showAlert($('loginAlert'), 'Gagal memeriksa binding perangkat.', 'err');
    } finally {
      autoDetecting = false;
      if(btn){
        btn.disabled = false;
        btn.textContent = 'Deteksi Otomatis (IP / MAC Binding)';
      }
    }
  }

  $('autoLoginBtn').addEventListener('click', () => tryAutoLogin(false));

  // Auto-load dashboard jika session sudah ada, jika tidak coba auto-login dari IP/MAC binding
  if(<?= $initialLoggedIn ? 'true' : 'false' ?>){
    loadMe();
  } else {
    tryAutoLogin(true);
  }
})();
</script>
</body>
</html>
