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
$brandPlain = str_replace('@', '', $brandRaw) ?: 'DOiTWiFi';
$brandName  = htmlspecialchars($brandPlain, ENT_QUOTES, 'UTF-8');
$brandHtml  = preg_replace_callback(
    '/(kwh)(otspot)/i',
    static fn(array $m): string =>
        '<span class="brand-kwh">' . htmlspecialchars($m[1], ENT_QUOTES, 'UTF-8') . '</span>'
        . '<span class="brand-otspot">' . htmlspecialchars($m[2], ENT_QUOTES, 'UTF-8') . '</span>',
    $brandName
) ?? $brandName;
if ($brandHtml === $brandName) {
    $brandHtml = preg_replace_callback(
        '/^(kwh)(.+)$/i',
        static fn(array $m): string =>
            '<span class="brand-kwh">' . htmlspecialchars($m[1], ENT_QUOTES, 'UTF-8') . '</span>'
            . '<span class="brand-otspot">' . htmlspecialchars($m[2], ENT_QUOTES, 'UTF-8') . '</span>',
        $brandName
    ) ?? $brandName;
}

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
.brand-kwh{color:#ef4444}
.brand-otspot{color:#f59e0b;text-shadow:0 1px 0 rgba(15,23,42,.22)}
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
.fab-apk{position:fixed;right:14px;bottom:14px;z-index:40;display:inline-flex;align-items:center;gap:6px;padding:9px 13px;border-radius:999px;background:linear-gradient(135deg,#0f172a,#1e3a8a);color:#fff;text-decoration:none;font-size:12px;font-weight:700;border:1px solid rgba(56,189,248,.4);box-shadow:0 8px 20px -6px rgba(15,23,42,.55);transition:transform .15s,filter .15s}
.fab-apk:hover{filter:brightness(1.08)}
.fab-apk:active{transform:scale(.96)}
.fab-apk svg{width:15px;height:15px;flex-shrink:0}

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
.hero-cta .btn:hover:not(:disabled){background:#f1f5f9}
.hero-cta .btn.btn-pay{background:linear-gradient(135deg,#f59e0b,#ea580c);color:#fff;box-shadow:0 8px 18px -8px rgba(234,88,12,.6)}
.hero-cta .btn.btn-pay:hover:not(:disabled){filter:brightness(1.05)}
.hero-cta .btn.btn-paid{background:rgba(16,185,129,.22);color:#6ee7b7;border:1px solid rgba(110,231,183,.35);cursor:default;opacity:1}

/* Info Grid */
.grid-info{display:grid;grid-template-columns:1fr 1fr;gap:10px}
.info-tile{background:var(--surface);border:1px solid var(--border);border-radius:14px;padding:14px;box-shadow:0 4px 12px -6px rgba(15,23,42,.08);min-width:0;transition:border-color .15s,box-shadow .15s}
.info-tile:hover{border-color:#cbd5e1;box-shadow:0 6px 16px -8px rgba(15,23,42,.12)}
.info-k{display:flex;align-items:center;gap:6px;font-size:11px;font-weight:700;color:var(--muted);text-transform:uppercase;letter-spacing:.04em;margin-bottom:7px}
.info-k svg{width:14px;height:14px;color:var(--primary);flex-shrink:0}
.info-v{font-size:14.5px;font-weight:800;color:var(--text);word-break:break-word;letter-spacing:-.01em}
.info-s{font-size:12px;color:var(--muted);margin-top:4px;word-break:break-word}
.info-tile.full{grid-column:1 / -1}
.quota-bar{height:8px;border-radius:999px;background:var(--border);overflow:hidden;margin-top:10px}
.quota-bar > i{display:block;height:100%;border-radius:999px;background:linear-gradient(90deg,var(--primary),#0ea5e9);transition:width .3s ease}
.quota-bar.high > i{background:linear-gradient(90deg,var(--warn),var(--bad))}
.tagihan-head{display:flex;align-items:center;justify-content:space-between;gap:8px;flex-wrap:wrap}
.tagihan-badge{display:inline-flex;align-items:center;gap:5px;padding:5px 11px;border-radius:999px;font-size:11.5px;font-weight:700}
.tagihan-badge .dot{width:6px;height:6px;border-radius:50%;background:currentColor}
.tagihan-badge.lunas{background:var(--ok-soft);color:var(--ok)}
.tagihan-badge.belum_bayar,.tagihan-badge.tertunda{background:var(--warn-soft);color:var(--warn)}
.tagihan-badge.peringatan,.tagihan-badge.isolir{background:var(--bad-soft);color:var(--bad)}

/* Dashboard Pill Tabs */
.dash-tabs{display:flex;gap:6px;background:var(--surface);padding:5px;border-radius:14px;margin:12px 0;border:1px solid var(--border);box-shadow:0 4px 12px -8px rgba(15,23,42,.1)}
.dash-tab{flex:1;border:none;background:transparent;padding:9px 8px;border-radius:10px;font-size:12.5px;font-weight:700;color:var(--muted);cursor:pointer;display:inline-flex;align-items:center;justify-content:center;gap:6px;transition:all .18s ease}
.dash-tab svg{width:14px;height:14px;flex-shrink:0}
.dash-tab:hover:not(.active){color:var(--text);background:var(--surface-2)}
.dash-tab.active{background:linear-gradient(135deg,var(--primary),#0284c7);color:#fff;box-shadow:0 6px 14px -6px rgba(37,99,235,.55)}
.dash-pane{animation:tabFade .18s ease}
.dash-tabs.hidden + .dash-pane{margin-top:12px}
@keyframes tabFade{from{opacity:0;transform:translateY(4px)}to{opacity:1;transform:none}}

/* Clean Key-Value Card */
.kv-card{background:var(--surface);border:1px solid var(--border);border-radius:16px;padding:4px 16px;box-shadow:0 6px 18px -10px rgba(15,23,42,.1)}
.kv-row{display:flex;align-items:center;justify-content:space-between;gap:12px;padding:13px 0;border-bottom:1px solid var(--border)}
.kv-row:last-child{border-bottom:none}
.kv-k{font-size:12.5px;font-weight:600;color:var(--muted);flex-shrink:0}
.kv-v{font-size:14px;font-weight:700;color:var(--text);text-align:right;word-break:break-word;display:flex;align-items:center;justify-content:flex-end;gap:7px;min-width:0}
.kv-v.mono{font-family:ui-monospace,SFMono-Regular,Consolas,monospace;font-size:13px}
.mini-btn{border:1px solid var(--border);background:var(--surface-2);color:var(--primary);border-radius:8px;padding:4px 9px;font-size:11.5px;font-weight:700;cursor:pointer;transition:.15s;white-space:nowrap}
.mini-btn:hover{background:var(--primary-soft);border-color:#bfdbfe}
.wifi-edit{background:var(--surface-2);border:1px solid var(--border);border-radius:12px;padding:12px;margin:6px 0 12px}
.wifi-edit .field{margin-bottom:10px}
.wifi-edit .input{height:40px;font-size:14px;background:#fff}
.router-note{font-size:12.5px;color:var(--muted);text-align:center;padding:14px 8px}

/* Modal / Sheet */
.overlay{position:fixed;inset:0;background:rgba(15,23,42,.55);backdrop-filter:blur(2px);display:flex;align-items:flex-end;justify-content:center;z-index:50;padding:12px}
@media(min-width:520px){.overlay{align-items:center}}
.sheet{width:100%;max-width:460px;max-height:92vh;overflow:auto;background:var(--surface);border-radius:20px;padding:20px;box-shadow:0 24px 50px -12px rgba(15,23,42,.35)}
.sheet-head{display:flex;align-items:center;justify-content:space-between;margin-bottom:14px}
.sheet-head h2{margin:0;font-size:17px;font-weight:800}
.close-btn{width:34px;height:34px;border-radius:10px;border:1px solid var(--border);background:var(--surface-2);color:var(--text);font-size:18px;line-height:1;cursor:pointer}

.tabs{display:grid;grid-template-columns:1fr 1fr;gap:6px;background:var(--surface-2);padding:5px;border-radius:13px;margin-bottom:15px;border:1px solid var(--border)}
.tab{border:none;background:transparent;padding:10px 10px;border-radius:10px;font-size:13px;font-weight:700;color:var(--muted);cursor:pointer;display:inline-flex;align-items:center;justify-content:center;gap:6px;transition:all .18s ease}
.tab svg{width:15px;height:15px;flex-shrink:0}
.tab:hover:not(.active){color:var(--text)}
.tab.active{background:linear-gradient(135deg,var(--primary),#0284c7);color:#fff;box-shadow:0 6px 14px -6px rgba(37,99,235,.5)}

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

/* Success Popup Animation */
.ok-overlay{position:fixed;inset:0;background:rgba(15,23,42,.58);backdrop-filter:blur(4px);display:flex;align-items:center;justify-content:center;z-index:80;padding:18px;opacity:0;pointer-events:none;transition:opacity .25s ease}
.ok-overlay.show{opacity:1;pointer-events:auto}
.ok-card{position:relative;width:100%;max-width:340px;background:var(--surface);border-radius:24px;padding:28px 22px 22px;text-align:center;box-shadow:0 28px 60px -15px rgba(15,23,42,.42);overflow:hidden;transform:scale(.82) translateY(16px);opacity:0;transition:transform .38s cubic-bezier(.16,1.3,.32,1),opacity .26s ease}
.ok-overlay.show .ok-card{transform:scale(1) translateY(0);opacity:1}
.ok-icon-wrap{position:relative;width:88px;height:88px;margin:0 auto 14px;display:grid;place-items:center}
.ok-pulse{position:absolute;inset:0;border-radius:50%;background:rgba(16,185,129,.18);opacity:0}
.ok-overlay.show .ok-pulse{animation:okPulse 1.6s ease-out infinite}
.ok-svg{width:76px;height:76px;position:relative;z-index:2}
.ok-circle{fill:#ecfdf5;stroke:#10b981;stroke-width:3.5;stroke-dasharray:166;stroke-dashoffset:166;stroke-linecap:round}
.ok-check{fill:none;stroke:#059669;stroke-width:4.5;stroke-linecap:round;stroke-linejoin:round;stroke-dasharray:48;stroke-dashoffset:48}
.ok-overlay.show .ok-circle{animation:okStroke .55s cubic-bezier(.65,0,.45,1) forwards}
.ok-overlay.show .ok-check{animation:okStroke .35s cubic-bezier(.65,0,.45,1) .42s forwards}
.ok-confetti{position:absolute;left:50%;top:50%;width:0;height:0;pointer-events:none;z-index:1}
.ok-confetti i{position:absolute;left:-4px;top:-4px;width:8px;height:8px;border-radius:2px;opacity:0}
.ok-overlay.show .ok-confetti i{animation:okConfetti .95s cubic-bezier(.15,.85,.35,1) .28s forwards}
.ok-title{margin:0 0 6px;font-size:20px;font-weight:900;color:var(--text);letter-spacing:-.02em}
.ok-msg{margin:0 0 14px;font-size:13.5px;color:var(--muted);line-height:1.45}
.ok-meta{display:inline-flex;align-items:center;gap:6px;padding:7px 13px;border-radius:999px;background:var(--ok-soft);color:var(--ok);font-size:12.5px;font-weight:800;margin-bottom:18px;border:1px solid #a7f3d0}
.ok-meta.hidden{display:none!important}
.hero.flash{animation:heroFlash 1s ease}
@keyframes okStroke{to{stroke-dashoffset:0}}
@keyframes okPulse{0%{transform:scale(.85);opacity:.85}100%{transform:scale(1.42);opacity:0}}
@keyframes okConfetti{0%{transform:translate(0,0) rotate(0deg) scale(1);opacity:1}80%{opacity:1}100%{transform:translate(var(--tx),var(--ty)) rotate(var(--rot)) scale(.6);opacity:0}}
@keyframes heroFlash{0%{box-shadow:var(--shadow)}35%{box-shadow:0 0 0 5px rgba(16,185,129,.45),0 18px 36px -12px rgba(16,185,129,.45)}100%{box-shadow:var(--shadow)}}
@media(prefers-reduced-motion:reduce){.ok-overlay,.ok-card,.ok-circle,.ok-check,.ok-pulse,.ok-confetti i,.hero.flash{animation:none!important;transition:none!important}.ok-circle,.ok-check{stroke-dashoffset:0}}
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
        <div class="brand-name"><?= $brandHtml ?></div>
        <div class="brand-sub">Portal Pelanggan Hotspot</div>
      </div>
    </div>

    <div class="card">
      <h1 class="title">Cek Layanan &amp; Tagihan</h1>
      <p class="desc">Masukkan kode voucher, nama pelanggan, ID, atau No WA untuk melihat masa aktif, paket, perangkat, kuota, dan tagihan.</p>

      <div id="loginAlert" class="alert hidden"></div>

      <form id="loginForm" autocomplete="off">
        <div class="field">
          <label for="voucherCode">Kode Voucher / ID / No WA</label>
          <input id="voucherCode" class="input mono" type="text" placeholder="Contoh: AB12CD / 005 / 0812..." maxlength="64" required autofocus>
        </div>
        <button id="loginBtn" class="btn btn-primary" type="submit">Cek Status</button>
      </form>

      <button id="autoLoginBtn" class="btn btn-soft" type="button" style="margin-top:8px">Deteksi Otomatis</button>
    </div>

    <div class="foot">&copy; <?= date('Y') ?> <?= $brandName ?></div>
  </section>

  <!-- VIEW 2: DASHBOARD -->
  <section id="viewDash" class="<?= $initialLoggedIn ? '' : 'hidden' ?>">
    <header class="topbar">
      <div class="topbar-left">
        <div class="topbar-logo" aria-hidden="true">
          <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.4" stroke-linecap="round" stroke-linejoin="round"><path d="M5 12.55a11 11 0 0 1 14.08 0"/><path d="M1.42 9a16 16 0 0 1 21.16 0"/><path d="M8.53 16.11a6 6 0 0 1 6.95 0"/><line x1="12" y1="20" x2="12.01" y2="20"/></svg>
        </div>
        <div style="min-width:0">
          <div class="topbar-title"><?= $brandHtml ?></div>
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

    <div class="dash-tabs" role="tablist" aria-label="Menu informasi pelanggan">
      <button class="dash-tab active" data-dpane="ringkasan" type="button" role="tab" aria-selected="true">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M21 16V8a2 2 0 0 0-1-1.73l-7-4a2 2 0 0 0-2 0l-7 4A2 2 0 0 0 3 8v8a2 2 0 0 0 1 1.73l7 4a2 2 0 0 0 2 0l7-4A2 2 0 0 0 21 16z"/></svg>
        Ringkasan
      </button>
      <button class="dash-tab" data-dpane="profile" type="button" role="tab" aria-selected="false">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
        Profile
      </button>
      <button class="dash-tab" data-dpane="router" type="button" role="tab" aria-selected="false">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="14" width="20" height="6" rx="2"/><path d="M6 17h.01"/><path d="M10 17h.01"/><path d="M8.5 10.5a5 5 0 0 1 7 0"/><path d="M5.5 7.5a9 9 0 0 1 13 0"/></svg>
        Router
      </button>
    </div>

    <!-- PANE: RINGKASAN -->
    <div id="dpaneRingkasan" class="dash-pane">
      <div class="kv-card">
        <div class="kv-row">
          <span class="kv-k" id="sumIdNameLabel">ID / Nama</span>
          <span class="kv-v" id="sumIdName">-</span>
        </div>
        <div class="kv-row">
          <span class="kv-k">Paket</span>
          <span class="kv-v" id="sumPaket">-</span>
        </div>
        <div class="kv-row" id="sumTagihanRow">
          <span class="kv-k">Tagihan</span>
          <span class="kv-v">
            <span id="sumTagihan">-</span>
            <span class="tagihan-badge belum_bayar hidden" id="sumTagihanBadge"><span class="dot"></span><span id="sumTagihanStatus">-</span></span>
          </span>
        </div>
        <div class="kv-row">
          <span class="kv-k" id="sumDueLabel">Tgl Jatuh Tempo</span>
          <span class="kv-v" id="sumDue">-</span>
        </div>
        <div class="kv-row">
          <span class="kv-k">Data Terpakai</span>
          <span class="kv-v" id="sumData">-</span>
        </div>
        <div class="kv-row hidden" id="sumPerangkatRow">
          <span class="kv-k">Perangkat</span>
          <span class="kv-v" id="sumPerangkat">-</span>
        </div>
        <div class="kv-row hidden" id="sumLokasiRow">
          <span class="kv-k">Lokasi</span>
          <span class="kv-v" id="sumLokasi">-</span>
        </div>
      </div>
      <div class="quota-bar hidden" id="infoKuotaBar" style="margin-top:10px"><i id="infoKuotaFill" style="width:0%"></i></div>
      <button id="btnVoucherLogout" class="btn btn-soft hidden" type="button" style="margin-top:12px;color:var(--bad);border-color:#fecaca;background:var(--bad-soft)">Logout</button>
    </div>

    <!-- PANE: PROFILE -->
    <div id="dpaneProfile" class="dash-pane hidden">
      <div class="kv-card">
        <div class="kv-row">
          <span class="kv-k">ID</span>
          <span class="kv-v mono" id="profId">-</span>
        </div>
        <div class="kv-row">
          <span class="kv-k">Nama</span>
          <span class="kv-v" id="profNama">-</span>
        </div>
        <div class="kv-row">
          <span class="kv-k">No WA</span>
          <span class="kv-v mono" id="profWa">-</span>
        </div>
      </div>
    </div>

    <!-- PANE: ROUTER -->
    <div id="dpaneRouter" class="dash-pane hidden">
      <div id="routerAlert" class="alert hidden"></div>
      <div class="kv-card">
        <div class="kv-row">
          <span class="kv-k">Router</span>
          <span class="kv-v" id="rtName">-</span>
        </div>
        <div class="kv-row">
          <span class="kv-k">RX</span>
          <span class="kv-v mono" id="rtRx">-</span>
        </div>
        <div class="kv-row">
          <span class="kv-k">Temperatur</span>
          <span class="kv-v mono" id="rtTemp">-</span>
        </div>
        <div class="kv-row">
          <span class="kv-k">Uptime</span>
          <span class="kv-v mono" id="rtUptime">-</span>
        </div>
        <div class="kv-row">
          <span class="kv-k">WiFi</span>
          <span class="kv-v">
            <span id="rtSsid">-</span>
            <button type="button" class="mini-btn hidden" id="btnToggleWifiEdit">Ubah</button>
          </span>
        </div>
        <div class="kv-row">
          <span class="kv-k">Sandi</span>
          <span class="kv-v">
            <span class="mono" id="rtPass">-</span>
            <button type="button" class="mini-btn hidden" id="btnToggleWifiPass">Lihat</button>
          </span>
        </div>
      </div>

      <form id="wifiEditForm" class="wifi-edit hidden" autocomplete="off">
        <div class="field">
          <label for="newWifiSsid">Nama WiFi Baru</label>
          <input id="newWifiSsid" class="input" type="text" maxlength="32" placeholder="Masukkan nama WiFi..." required>
        </div>
        <div class="field">
          <label for="newWifiPass">Sandi WiFi Baru</label>
          <input id="newWifiPass" class="input mono" type="text" minlength="8" maxlength="63" placeholder="Minimal 8 karakter (kosongkan jika tetap)">
        </div>
        <div class="row2">
          <button type="button" class="btn btn-soft" id="btnCancelWifiEdit" style="height:40px">Batal</button>
          <button type="submit" class="btn btn-primary" id="btnSaveWifi" style="height:40px">Simpan WiFi</button>
        </div>
      </form>
      <div id="routerNote" class="router-note hidden"></div>
    </div>

    <?php if ($waAdmin !== ''): ?>
    <div class="foot">Butuh bantuan? <a href="https://wa.me/<?= preg_replace('/\D+/', '', $waAdmin) ?>" target="_blank" rel="noopener" style="color:var(--primary);font-weight:700;text-decoration:none">Hubungi Admin WA</a></div>
    <?php else: ?>
    <div class="foot">&copy; <?= date('Y') ?> <?= $brandName ?></div>
    <?php endif; ?>
  </section>

</div>

<!-- FLOATING DOWNLOAD APK -->
<a class="fab-apk" href="<?= htmlspecialchars($apkUrl, ENT_QUOTES, 'UTF-8') ?>" download="KWHotspot-Pelanggan.apk" title="Download Aplikasi Android">
  <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
  <span>APK</span>
</a>

<!-- MODAL PERPANJANG -->
<div id="extendModal" class="overlay hidden" role="dialog" aria-modal="true" aria-labelledby="extendTitle">
  <div class="sheet">
    <div class="sheet-head">
      <h2 id="extendTitle">Perpanjang Masa Aktif</h2>
      <button class="close-btn" id="btnCloseExtend" type="button" aria-label="Tutup">&times;</button>
    </div>

    <div class="tabs">
      <button class="tab active" data-tab="qris" type="button">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><rect x="3" y="3" width="7" height="7"/><rect x="14" y="3" width="7" height="7"/><rect x="3" y="14" width="7" height="7"/><path d="M14 14h3v3h-3z"/><path d="M18 18h3v3h-3z"/><path d="M14 20h1"/><path d="M20 14h1"/></svg>
        QRIS Instan
      </button>
      <button class="tab" data-tab="seller" type="button">
        <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round"><path d="M20.59 13.41l-7.17 7.17a2 2 0 0 1-2.83 0L2 12V2h10l8.59 8.59a2 2 0 0 1 0 2.82z"/><line x1="7" y1="7" x2="7.01" y2="7"/></svg>
        Voucher Seller
      </button>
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

<!-- POPUP KONFIRMASI LOGOUT -->
<div id="logoutConfirmPopup" class="ok-overlay" role="dialog" aria-modal="true" aria-labelledby="logoutConfirmTitle">
  <div class="ok-card" style="padding:24px 20px 20px">
    <h2 class="ok-title" id="logoutConfirmTitle" style="margin-bottom:8px">Yakin untuk logout?</h2>
    <p class="ok-msg" style="margin-bottom:18px">Sesi perangkat Anda akan diakhiri.</p>
    <div class="row2">
      <button type="button" class="btn btn-soft" id="btnCancelLogout">Batal</button>
      <button type="button" class="btn" id="btnConfirmLogout" style="background:var(--bad);color:#fff">Ya, Logout</button>
    </div>
  </div>
</div>

<!-- POPUP ANIMASI BERHASIL -->
<div id="successPopup" class="ok-overlay" role="dialog" aria-modal="true" aria-labelledby="okTitle">
  <div class="ok-card">
    <div class="ok-icon-wrap" aria-hidden="true">
      <div class="ok-pulse"></div>
      <div class="ok-confetti" id="okConfetti"></div>
      <svg class="ok-svg" viewBox="0 0 52 52">
        <circle class="ok-circle" cx="26" cy="26" r="24"/>
        <path class="ok-check" d="M15 27l7.5 7.5L38 19"/>
      </svg>
    </div>
    <h2 class="ok-title" id="okTitle">Perpanjangan Berhasil!</h2>
    <p class="ok-msg" id="okMsg">Masa aktif voucher Anda sudah diperpanjang.</p>
    <div class="ok-meta hidden" id="okMeta"></div>
    <button type="button" class="btn btn-ok" id="btnCloseSuccess">Mantap, Selesai</button>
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
  let currentIsMonthly = false;
  let routerLoaded = false;
  let realWifiPass = '';
  let showWifiPass = false;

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

    const isMonthly = p.source === 'simple-queue';
    const isPaidMonthly = isMonthly && !!(p.tagihan && p.tagihan.paid);
    currentIsMonthly = isMonthly;
    packagesLoaded = false;
    routerLoaded = false;
    realWifiPass = '';
    showWifiPass = false;
    $('wifiEditForm').classList.add('hidden');
    showAlert($('routerAlert'), '');

    const ctaBtn = $('btnOpenExtend');
    const modalTabs = document.querySelector('#extendModal .tabs');
    const backPkgBtn = $('btnBackPkg');
    if (isMonthly) {
      if (isPaidMonthly) {
        ctaBtn.textContent = '✓ Tagihan Lunas';
        ctaBtn.disabled = true;
        ctaBtn.className = 'btn btn-paid';
      } else {
        ctaBtn.textContent = 'Bayar Tagihan';
        ctaBtn.disabled = false;
        ctaBtn.className = 'btn btn-pay';
      }
      $('extendTitle').textContent = 'Bayar Tagihan';
      if (modalTabs) modalTabs.classList.add('hidden');
      if (backPkgBtn) backPkgBtn.classList.add('hidden');
      document.querySelectorAll('.tab').forEach((t) => t.classList.toggle('active', t.dataset.tab === 'qris'));
      $('tabQris').classList.remove('hidden');
      $('tabSeller').classList.add('hidden');
    } else {
      ctaBtn.textContent = '+ Perpanjang Masa Aktif';
      ctaBtn.disabled = false;
      ctaBtn.className = 'btn';
      $('extendTitle').textContent = 'Perpanjang Masa Aktif';
      if (modalTabs) modalTabs.classList.remove('hidden');
      if (backPkgBtn) backPkgBtn.classList.remove('hidden');
    }

    const tg = p.tagihan;
    const custId = p.customer_id || (tg && tg.customer_id) || '';
    const custName = (tg && tg.clean_name) ? tg.clean_name : (p.code || '-');
    const pkt = p.paket || {};
    const dashTabsEl = document.querySelector('.dash-tabs');

    // Tampilkan tab (Ringkasan/Profile/Router) & Tagihan hanya untuk pelanggan bulanan
    if (dashTabsEl) dashTabsEl.classList.toggle('hidden', !isMonthly);

    // RINGKASAN
    if (isMonthly) {
      $('sumIdNameLabel').textContent = 'ID / Nama';
      $('sumIdName').textContent = custId ? `${custId} · ${custName}` : custName;
      $('sumPaket').textContent = (tg && tg.paket) ? tg.paket : (pkt.display_name || pkt.name || '-');
      $('sumTagihanRow').classList.remove('hidden');
      $('sumTagihan').textContent = (tg && tg.amount_label) ? tg.amount_label : '-';
      const tgBadge = $('sumTagihanBadge');
      tgBadge.classList.remove('hidden');
      tgBadge.className = `tagihan-badge ${(tg && tg.status_key) || 'belum_bayar'}`;
      $('sumTagihanStatus').textContent = (tg && tg.status_label) ? tg.status_label : '-';
      $('sumDueLabel').textContent = 'Tgl Jatuh Tempo';
      $('sumDue').textContent = (tg && tg.jatuh_tempo && tg.jatuh_tempo !== '-') ? tg.jatuh_tempo : '-';
      $('sumData').textContent = (p.bytes_used > 0 && p.kuota) ? p.kuota : '0 B';
      $('sumPerangkatRow').classList.add('hidden');
      $('sumLokasiRow').classList.add('hidden');
      $('btnVoucherLogout').classList.add('hidden');
    } else {
      $('sumIdNameLabel').textContent = 'Kode';
      $('sumIdName').textContent = p.code || '-';
      $('sumPaket').textContent = pkt.display_name || pkt.name || '-';
      $('sumTagihanRow').classList.add('hidden');
      $('sumDueLabel').textContent = 'Masa Aktif';
      $('sumDue').textContent = p.masa_aktif || '-';
      $('sumData').textContent = p.kuota || 'Unlimited';
      $('sumPerangkatRow').classList.remove('hidden');
      $('sumLokasiRow').classList.remove('hidden');
      $('btnVoucherLogout').classList.remove('hidden');
      $('sumPerangkat').textContent = (p.hp && p.hp !== '-') ? p.hp : 'Belum terdeteksi';
      $('sumLokasi').textContent = (p.lokasi && p.lokasi !== '-') ? p.lokasi : 'Belum terdeteksi';
    }

    // PROFILE
    $('profId').textContent = custId || (p.code || '-');
    $('profNama').textContent = custName;
    $('profWa').textContent = (tg && tg.nowa) ? tg.nowa : '-';

    // Reset tampilan router sebelum lazy load
    $('rtName').textContent = p.hp && p.hp !== custName ? p.hp : '-';
    $('rtRx').textContent = '-';
    $('rtTemp').textContent = '-';
    $('rtUptime').textContent = '-';
    $('rtSsid').textContent = '-';
    $('rtPass').textContent = '-';
    $('btnToggleWifiEdit').classList.add('hidden');
    $('btnToggleWifiPass').classList.add('hidden');
    $('routerNote').classList.add('hidden');

    switchDashPane('ringkasan');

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

  // CEK VOUCHER
  $('loginForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    const code = $('voucherCode').value.trim();
    if(!code) return;
    showAlert($('loginAlert'), '');

    const btn = $('loginBtn');
    btn.disabled = true; btn.textContent = 'Memeriksa...';
    try{
      const {data} = await req('login', {method:'POST', body: JSON.stringify({code})});
      if(data.ok && data.pelanggan){
        renderDash(data.pelanggan);
        showAlert($('dashAlert'), '');
        return;
      }
      showAlert($('loginAlert'), data.message || 'Kode voucher tidak ditemukan.', 'err');
    } finally {
      btn.disabled = false; btn.textContent = 'Cek Status';
    }
  });

  // REFRESH, KELUAR (sesi portal saja) & LOGOUT VOUCHER (konfirmasi pop-up)
  async function handleSessionExit(){
    await req('logout', {
      method:'POST',
      body: JSON.stringify({remove_binding: false})
    });
    $('voucherCode').value = '';
    showLogin();
    showAlert($('loginAlert'), '');
  }
  function openLogoutConfirm(){
    const pop = $('logoutConfirmPopup');
    if(pop) pop.classList.add('show');
  }
  function closeLogoutConfirm(){
    const pop = $('logoutConfirmPopup');
    if(pop) pop.classList.remove('show');
  }
  async function doVoucherLogout(){
    const btn = $('btnConfirmLogout');
    btn.disabled = true; btn.textContent = 'Memproses...';
    try{
      const localIp = await detectLocalIp();
      const {data} = await req('logout', {
        method:'POST',
        body: JSON.stringify({remove_binding: true, ip: localIp})
      });
      closeLogoutConfirm();
      $('voucherCode').value = '';
      showLogin();
      showAlert($('loginAlert'), (data && data.message) ? data.message : 'Berhasil logout.', (data && data.ok) ? 'ok' : 'err');
    } finally {
      btn.disabled = false; btn.textContent = 'Ya, Logout';
    }
  }
  $('btnRefresh').addEventListener('click', loadMe);
  $('btnLogout').addEventListener('click', handleSessionExit);
  $('btnVoucherLogout').addEventListener('click', openLogoutConfirm);
  $('btnCancelLogout').addEventListener('click', closeLogoutConfirm);
  $('btnConfirmLogout').addEventListener('click', doVoucherLogout);
  $('logoutConfirmPopup').addEventListener('click', (e) => {
    if(e.target === $('logoutConfirmPopup')) closeLogoutConfirm();
  });

  // EXTEND MODAL
  function openExtend(){
    showAlert($('extendAlert'), '');
    $('extendModal').classList.remove('hidden');
    if (currentIsMonthly) {
      // Langsung buat QRIS sesuai paket tagihan tanpa pilihan paket
      $('pkgWrap').classList.add('hidden');
      $('qrisWrap').classList.add('hidden');
      startQris({id: 0, name: 'Tagihan Bulanan', duration_label: '1 Bulan', amount: 0});
      return;
    }
    $('pkgWrap').classList.remove('hidden');
    $('qrisWrap').classList.add('hidden');
    if(!packagesLoaded) loadPackages();
  }
  function closeExtend(){
    stopPoll();
    $('extendModal').classList.add('hidden');
  }

  // POPUP ANIMASI SUKSES
  const CONFETTI_COLORS = ['#10b981','#2563eb','#f59e0b','#0ea5e9','#ef4444','#8b5cf6'];
  function spawnConfetti(){
    const box = $('okConfetti');
    if(!box) return;
    box.innerHTML = '';
    const count = 14;
    for(let i = 0; i < count; i++){
      const p = document.createElement('i');
      const angle = (Math.PI * 2 * i) / count + (Math.random() * 0.25 - 0.125);
      const dist = 56 + Math.random() * 44;
      p.style.setProperty('--tx', `${Math.round(Math.cos(angle) * dist)}px`);
      p.style.setProperty('--ty', `${Math.round(Math.sin(angle) * dist)}px`);
      p.style.setProperty('--rot', `${Math.round(Math.random() * 360 - 180)}deg`);
      p.style.background = CONFETTI_COLORS[i % CONFETTI_COLORS.length];
      p.style.borderRadius = i % 2 === 0 ? '50%' : '2px';
      box.appendChild(p);
    }
  }
  function openSuccessPopup(title, message, metaText){
    const pop = $('successPopup');
    if(!pop) return;
    $('okTitle').textContent = title || 'Perpanjangan Berhasil!';
    $('okMsg').textContent = message || 'Masa aktif voucher Anda berhasil diperpanjang.';
    const meta = $('okMeta');
    if(metaText){
      meta.textContent = metaText;
      meta.classList.remove('hidden');
    } else {
      meta.textContent = '';
      meta.classList.add('hidden');
    }
    pop.classList.remove('show');
    spawnConfetti();
    void pop.offsetWidth; // trigger ulang animasi CSS
    pop.classList.add('show');

    const hero = document.querySelector('.hero');
    if(hero){
      hero.classList.remove('flash');
      void hero.offsetWidth;
      hero.classList.add('flash');
    }
  }
  function closeSuccessPopup(){
    const pop = $('successPopup');
    if(pop) pop.classList.remove('show');
  }
  $('btnCloseSuccess').addEventListener('click', closeSuccessPopup);
  $('successPopup').addEventListener('click', (e) => {
    if(e.target === $('successPopup')) closeSuccessPopup();
  });
  document.addEventListener('keydown', (e) => {
    if(e.key === 'Escape' && $('successPopup').classList.contains('show')) closeSuccessPopup();
  });
  $('btnOpenExtend').addEventListener('click', openExtend);
  $('btnCloseExtend').addEventListener('click', closeExtend);
  $('extendModal').addEventListener('click', (e) => {
    if(e.target === $('extendModal')) closeExtend();
  });

  // DASHBOARD TABS
  function switchDashPane(pane){
    document.querySelectorAll('.dash-tab').forEach((t) => {
      const active = t.dataset.dpane === pane;
      t.classList.toggle('active', active);
      t.setAttribute('aria-selected', active ? 'true' : 'false');
    });
    $('dpaneRingkasan').classList.toggle('hidden', pane !== 'ringkasan');
    $('dpaneProfile').classList.toggle('hidden', pane !== 'profile');
    $('dpaneRouter').classList.toggle('hidden', pane !== 'router');
    if (pane === 'router' && !routerLoaded) {
      loadRouterInfo();
    }
  }
  document.querySelectorAll('.dash-tab').forEach((tab) => {
    tab.addEventListener('click', () => switchDashPane(tab.dataset.dpane));
  });

  // ROUTER / ACS INFO
  async function loadRouterInfo(){
    const note = $('routerNote');
    note.classList.remove('hidden');
    note.textContent = 'Memuat data router...';
    showAlert($('routerAlert'), '');
    try{
      const {data} = await req('router_info', {method:'GET'});
      routerLoaded = true;
      if(data.ok && data.is_ont && data.router){
        const r = data.router;
        $('rtName').textContent = r.name || 'ONT';
        $('rtRx').textContent = r.rx || '-';
        $('rtTemp').textContent = r.temp || '-';
        $('rtUptime').textContent = r.uptime || '-';
        $('rtSsid').textContent = r.ssid || '-';
        realWifiPass = r.wifi_pass || '';
        showWifiPass = false;
        if(realWifiPass){
          $('rtPass').textContent = '••••••••';
          $('btnToggleWifiPass').textContent = 'Lihat';
          $('btnToggleWifiPass').classList.remove('hidden');
        } else {
          $('rtPass').textContent = '-';
          $('btnToggleWifiPass').classList.add('hidden');
        }
        $('newWifiSsid').value = (r.ssid && r.ssid !== '-') ? r.ssid : '';
        $('newWifiPass').value = '';
        $('btnToggleWifiEdit').classList.remove('hidden');
        note.classList.add('hidden');
      } else {
        note.textContent = data.message || 'Data router belum tersedia.';
      }
    } catch (_) {
      note.textContent = 'Gagal memuat data router.';
    }
  }

  $('btnToggleWifiPass').addEventListener('click', () => {
    if(!realWifiPass) return;
    showWifiPass = !showWifiPass;
    $('rtPass').textContent = showWifiPass ? realWifiPass : '••••••••';
    $('btnToggleWifiPass').textContent = showWifiPass ? 'Sembunyikan' : 'Lihat';
  });

  $('btnToggleWifiEdit').addEventListener('click', () => {
    showAlert($('routerAlert'), '');
    $('wifiEditForm').classList.toggle('hidden');
  });
  $('btnCancelWifiEdit').addEventListener('click', () => {
    $('wifiEditForm').classList.add('hidden');
  });

  $('wifiEditForm').addEventListener('submit', async (e) => {
    e.preventDefault();
    showAlert($('routerAlert'), '');
    const ssid = $('newWifiSsid').value.trim();
    const wifi_pass = $('newWifiPass').value.trim();
    if(!ssid) return;
    const btn = $('btnSaveWifi');
    btn.disabled = true; btn.textContent = 'Menyimpan...';
    try{
      const {data} = await req('set_wifi', {method:'POST', body: JSON.stringify({ssid, wifi_pass})});
      if(data.ok){
        $('rtSsid').textContent = ssid;
        if(wifi_pass){
          realWifiPass = wifi_pass;
          $('rtPass').textContent = showWifiPass ? realWifiPass : '••••••••';
          $('btnToggleWifiPass').classList.remove('hidden');
        }
        $('wifiEditForm').classList.add('hidden');
        showAlert($('routerAlert'), data.message || 'WiFi berhasil diperbarui.', 'ok');
      } else {
        showAlert($('routerAlert'), data.message || 'Gagal memperbarui WiFi.', 'err');
      }
    } finally {
      btn.disabled = false; btn.textContent = 'Simpan WiFi';
    }
  });

  // MODAL TABS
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
        const okMsg = currentIsMonthly
          ? 'Pembayaran tagihan diterima! Status sudah LUNAS.'
          : 'Pembayaran diterima! Masa aktif voucher berhasil diperpanjang.';
        const okMeta = (st.pelanggan && st.pelanggan.masa_aktif && st.pelanggan.masa_aktif !== '-')
          ? (currentIsMonthly ? st.pelanggan.masa_aktif : `Aktif s.d. ${st.pelanggan.masa_aktif}`)
          : '';
        showAlert($('dashAlert'), okMsg, 'ok');
        openSuccessPopup(currentIsMonthly ? 'Pembayaran Berhasil!' : 'Perpanjangan Berhasil!', okMsg, okMeta);
      } else if(st.status === 'expired' || st.status === 'failed'){
        stopPoll();
        showAlert($('extendAlert'), 'QRIS sudah kedaluwarsa. Silakan buat ulang.', 'warn');
        $('qrisWrap').classList.add('hidden');
        if(!currentIsMonthly) $('pkgWrap').classList.remove('hidden');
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
        const okMsg = data.message || 'Masa aktif berhasil ditambahkan!';
        const okMeta = (data.pelanggan && data.pelanggan.masa_aktif && data.pelanggan.masa_aktif !== '-')
          ? `Aktif s.d. ${data.pelanggan.masa_aktif}`
          : '';
        showAlert($('dashAlert'), okMsg, 'ok');
        openSuccessPopup('Perpanjangan Berhasil!', okMsg, okMeta);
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
        showAlert($('dashAlert'), data.message || 'Data pelanggan terdeteksi otomatis.', 'ok');
        return;
      }
      if(!silent){
        showAlert($('loginAlert'), 'Perangkat belum terdeteksi otomatis. Silakan masukkan kode voucher, ID, atau No WA.', 'info');
      }
    } catch (_) {
      if(!silent) showAlert($('loginAlert'), 'Gagal memeriksa perangkat.', 'err');
    } finally {
      autoDetecting = false;
      if(btn){
        btn.disabled = false;
        btn.textContent = 'Deteksi Otomatis';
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
