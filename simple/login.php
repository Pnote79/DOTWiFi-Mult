<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/includes/routes.php';
require_once __DIR__ . '/../db/install_guard.php';
if (doitNeedsInstall()) {
    doitRedirectToInstaller(defined('ROOT_URL') ? (string) ROOT_URL : '..');
}
require_once __DIR__ . '/includes/helpers.php';
require_once __DIR__ . '/includes/connect.php';

session_ensure();

// Jika sudah login, langsung arahkan ke dashboard masing-masing
if (($_SESSION['role'] ?? '') === 'admin') {
    header('Location: ' . URL_HOME);
    exit;
}
if (($_SESSION['role'] ?? '') === 'seller') {
    header('Location: ' . URL_VOUCHER_GENERATE);
    exit;
}
if (($_SESSION['role'] ?? '') === 'teknisi') {
    header('Location: ' . URL_TEKNISI);
    exit;
}

if (empty($_SESSION['csrf'])) {
    $_SESSION['csrf'] = bin2hex(random_bytes(32));
}

/* ---------- BRAND DINAMIS ($dn & $ns) ---------- */
$dn = 'DOiT';
$ns = 'WiFi';

$dnsRaw = defined('HOTSPOT_DNS') ? trim((string) HOTSPOT_DNS) : '';
if ($dnsRaw === '') {
    $jsonPath = dirname(__DIR__) . '/storage/mikrotikdata.json';
    if (is_file($jsonPath)) {
        $jData = json_decode((string) @file_get_contents($jsonPath), true);
        if (is_array($jData)) {
            $dnsRaw = trim((string) ($jData[0]['dns'] ?? ''));
        }
    }
}

if ($dnsRaw !== '') {
    if (str_contains($dnsRaw, '@')) {
        [$dn, $ns] = array_map('trim', explode('@', $dnsRaw, 2));
    } elseif (str_contains($dnsRaw, ' ')) {
        [$dn, $ns] = array_map('trim', explode(' ', $dnsRaw, 2));
    } elseif (str_contains($dnsRaw, '.')) {
        [$dn, $ns] = array_map('trim', explode('.', $dnsRaw, 2));
    } else {
        $dn = $dnsRaw;
        $ns = '';
    }
    if ($dn === '') {
        $dn = 'DOiT';
        $ns = 'WiFi';
    }
}

$brandTitle = trim($dn . $ns) ?: 'DOiTWiFi';

$errorMessages = [
    1 => 'Username atau password salah.',
    2 => 'Router MikroTik sedang offline / tidak terjangkau.',
    3 => 'Sesi form kedaluwarsa. Silakan coba lagi.',
    4 => 'Terlalu banyak percobaan gagal. Tunggu beberapa menit.',
];
$errorCode = isset($_GET['error']) ? (int) $_GET['error'] : 0;
$errorText = $errorMessages[$errorCode] ?? null;

$rootUrl = defined('ROOT_URL') ? rtrim((string) ROOT_URL, '/') : '';
$cssVer  = (string) (@filemtime(__DIR__ . '/../assets/backend/css/panel.css') ?: 1);
$cssUrl  = $rootUrl . '/assets/backend/css/panel.css?v=' . $cssVer;

$loginMedia = ['favicon' => '', 'logo' => '', 'login_bg' => ''];
try {
    require_once dirname(__DIR__) . '/db/media.php';
    $loginMedia = mediaPublicConfig($rootUrl);
} catch (Throwable) {
    $loginMedia = ['favicon' => '', 'logo' => '', 'login_bg' => ''];
}
$loginFavicon = (string) ($loginMedia['favicon'] ?? '');
$loginLogo    = (string) ($loginMedia['logo'] ?? '');
$loginBg      = (string) ($loginMedia['login_bg'] ?? '');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <meta name="robots" content="noindex, nofollow">
    <title><?= htmlspecialchars($brandTitle, ENT_QUOTES, 'UTF-8') ?> — Login</title>
    <?php if ($loginFavicon !== ''): ?>
    <link rel="icon" href="<?= htmlspecialchars($loginFavicon, ENT_QUOTES, 'UTF-8') ?>">
    <?php endif; ?>
    <link rel="stylesheet" href="<?= htmlspecialchars(backend_asset('css/themes.css'), ENT_QUOTES, 'UTF-8') ?>">
    <link rel="stylesheet" href="<?= htmlspecialchars($cssUrl, ENT_QUOTES, 'UTF-8') ?>">
    <script src="<?= htmlspecialchars(backend_asset('js/theme.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
    <style>
        body.login-page { background: var(--th-bg) !important; color: var(--th-text); }
        body.login-page .login-card { background: var(--th-card) !important; border-color: var(--th-border) !important; color: var(--th-text) !important; }
        body.login-page .login-input { background: var(--th-card2) !important; border-color: var(--th-border) !important; color: var(--th-text) !important; }
        body.login-page .login-brand p, body.login-page .login-field label { color: var(--th-muted) !important; }
    </style>
    <?php if ($loginBg !== ''): ?>
    <style>
        body.login-page {
            background: linear-gradient(rgba(15, 23, 42, .68), rgba(15, 23, 42, .78)),
                        url('<?= htmlspecialchars($loginBg, ENT_QUOTES, 'UTF-8') ?>') center/cover no-repeat fixed !important;
        }
    </style>
    <?php endif; ?>
</head>
<body class="login-page">

    <div id="loadingBar" class="login-loading" aria-hidden="true">
        <div class="login-loading-track"><div class="login-loading-bar"></div></div>
        <div class="login-loading-text" id="loadText">Memverifikasi...</div>
    </div>

    <main class="login-card">
        <div style="display:flex;justify-content:flex-end;margin-bottom:6px;" data-theme-mount></div>
        <div class="login-brand">
            <div class="logo-badge" aria-hidden="true">
                <?php if ($loginLogo !== ''): ?>
                    <img src="<?= htmlspecialchars($loginLogo, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars($brandTitle, ENT_QUOTES, 'UTF-8') ?>" style="width:36px;height:36px;object-fit:contain;border-radius:8px;">
                <?php else: ?>
                    <svg xmlns="http://www.w3.org/2000/svg" width="26" height="26" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" viewBox="0 0 24 24">
                        <path d="M5 12.55a11 11 0 0 1 14.08 0"/>
                        <path d="M1.42 9a16 16 0 0 1 21.16 0"/>
                        <path d="M8.53 16.11a6 6 0 0 1 6.95 0"/>
                        <circle cx="12" cy="20" r="1" fill="currentColor"/>
                    </svg>
                <?php endif; ?>
            </div>
            <h1>
                <span style="color:#ff5b36;"><?= htmlspecialchars($dn, ENT_QUOTES, 'UTF-8') ?></span><span style="color:#facc15;"><?= htmlspecialchars($ns, ENT_QUOTES, 'UTF-8') ?></span>
            </h1>
            <p>Panel Admin, Seller &amp; Teknisi</p>
        </div>

        <?php if ($errorText !== null): ?>
            <div class="login-err" role="alert">
                <svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <circle cx="12" cy="12" r="10"/><line x1="12" y1="8" x2="12" y2="12"/><line x1="12" y1="16" x2="12.01" y2="16"/>
                </svg>
                <span><?= htmlspecialchars($errorText, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
        <?php endif; ?>

        <form id="loginForm" action="<?= htmlspecialchars(URL_AUTH, ENT_QUOTES, 'UTF-8') ?>" method="post">
            <input type="hidden" name="csrf" value="<?= htmlspecialchars((string) $_SESSION['csrf'], ENT_QUOTES, 'UTF-8') ?>">
            <input type="hidden" name="geo_lat" id="geoLat" value="">
            <input type="hidden" name="geo_lng" id="geoLng" value="">
            <input type="hidden" name="geo_acc" id="geoAcc" value="">

            <div class="login-field">
                <label for="mtUsername">Username</label>
                <div class="input-box">
                    <span class="input-icon" aria-hidden="true">
                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/>
                        </svg>
                    </span>
                    <input type="text" class="login-input" name="mtUsername" id="mtUsername" required autofocus autocomplete="username" placeholder="Masukkan username">
                </div>
            </div>

            <div class="login-field">
                <label for="mtPassword">Password</label>
                <div class="input-box">
                    <span class="input-icon" aria-hidden="true">
                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <rect x="3" y="11" width="18" height="11" rx="2" ry="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/>
                        </svg>
                    </span>
                    <input type="password" class="login-input has-eye" name="mtPassword" id="mtPassword" required autocomplete="current-password" placeholder="Masukkan password">
                    <button type="button" class="pw-eye" id="togglePassword" aria-label="Tampilkan password" title="Tampilkan / Sembunyikan Password">
                        <svg id="eyeIcon" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>
                        </svg>
                    </button>
                </div>
            </div>

            <button type="submit" id="btnSubmit" class="btn-login">
                <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/><polyline points="10 17 15 12 10 7"/><line x1="15" y1="12" x2="3" y2="12"/>
                </svg>
                <span id="btnLabel">Masuk ke Panel</span>
            </button>
        </form>

        <div class="login-foot" style="display:flex;flex-direction:column;gap:10px;align-items:center;">
            <a href="<?= htmlspecialchars(URL_REGISTER, ENT_QUOTES, 'UTF-8') ?>"
               style="display:inline-flex;align-items:center;justify-content:center;gap:6px;width:100%;padding:10px 14px;border-radius:11px;background:rgba(245,158,11,0.16);border:1px solid rgba(251,191,36,0.42);color:#d97706;font-size:13px;font-weight:700;text-decoration:none;">
                ☕ Daftar layanan DOiTWiFi
            </a>
            <button type="button" class="login-reset-link" onclick="manualReset()">Ganti Akun / Bersihkan Sesi</button>
        </div>
    </main>

    <a href="<?= htmlspecialchars(URL_DOWNLOAD_APK, ENT_QUOTES, 'UTF-8') ?>" download="DOiTWiFi-Mobile.apk" title="Download Aplikasi Android (APK)"
       style="position:fixed;right:14px;bottom:14px;z-index:40;display:inline-flex;align-items:center;gap:6px;padding:9px 13px;border-radius:999px;background:linear-gradient(135deg,#0f172a,#1e3a8a);color:#fff;text-decoration:none;font-size:12px;font-weight:700;border:1px solid rgba(56,189,248,.4);box-shadow:0 8px 20px -6px rgba(15,23,42,.55);">
        <svg width="15" height="15" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.3" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
        <span>APK</span>
    </a>

        <script>
        window.LOGIN_CFG = { loginUrl: <?= json_encode(URL_LOGIN) ?> };
        (function () {
            if (!('geolocation' in navigator)) return;
            try {
                navigator.geolocation.getCurrentPosition(function (pos) {
                    if (!pos || !pos.coords) return;
                    var latEl = document.getElementById('geoLat');
                    var lngEl = document.getElementById('geoLng');
                    var accEl = document.getElementById('geoAcc');
                    if (latEl) latEl.value = String(pos.coords.latitude);
                    if (lngEl) lngEl.value = String(pos.coords.longitude);
                    if (accEl && pos.coords.accuracy) accEl.value = String(Math.round(pos.coords.accuracy));
                }, function () {}, { enableHighAccuracy: true, timeout: 6000, maximumAge: 60000 });
            } catch (e) {}
        })();
        </script>
    <script src="<?= htmlspecialchars(backend_asset('js/login.js'), ENT_QUOTES, 'UTF-8') ?>" defer></script>
</body>
</html>
