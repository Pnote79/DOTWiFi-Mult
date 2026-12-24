<?php
declare(strict_types=1);

require_once __DIR__ . '/../includes/route_guard.php';
require_once __DIR__ . '/../includes/routes.php';

$baseUrl   = defined('BASE_URL') ? rtrim((string) BASE_URL, '/') : '';
$rootUrl   = defined('ROOT_URL') ? rtrim((string) ROOT_URL, '/') : '';
if (!isset($dn) || !isset($ns)) {
    $dn = 'DOiT';
    $ns = 'WiFi';
    $dnsBrand = defined('HOTSPOT_DNS') ? trim((string) HOTSPOT_DNS) : '';
    if ($dnsBrand !== '') {
        if (str_contains($dnsBrand, '@')) {
            [$dn, $ns] = array_map('trim', explode('@', $dnsBrand, 2));
        } elseif (str_contains($dnsBrand, ' ')) {
            [$dn, $ns] = array_map('trim', explode(' ', $dnsBrand, 2));
        } elseif (str_contains($dnsBrand, '.')) {
            [$dn, $ns] = array_map('trim', explode('.', $dnsBrand, 2));
        } else {
            $dn = $dnsBrand;
            $ns = '';
        }
        if ($dn === '') {
            $dn = 'DOiT';
            $ns = 'WiFi';
        }
    }
}
$pageTitle = $pageTitle ?? 'Panel';
$extraHead = $extraHead ?? '';
$pageCss   = $pageCss ?? [];
if (is_string($pageCss) && $pageCss !== '') {
    $pageCss = [$pageCss];
} elseif (!is_array($pageCss)) {
    $pageCss = [];
}
$bodyClass = $bodyClass ?? '';
$username  = strtoupper((string) ($_SESSION['username'] ?? 'ADMIN'));

$backendCssUrl = backend_asset('css/panel.css');
$backendJsUrl  = backend_asset('js/panel.js');

$sidebarAgendaOpen = 0;
try {
    require_once dirname(__DIR__, 2) . '/db/agenda.php';
    $sidebarAgendaOpen = (int) (agendaSummaryCounts()['open_total'] ?? 0);
} catch (Throwable) {
    $sidebarAgendaOpen = 0;
}

$panelMedia = ['favicon' => '', 'logo' => ''];
try {
    require_once dirname(__DIR__, 2) . '/db/media.php';
    $panelMedia = mediaPublicConfig($rootUrl);
} catch (Throwable) {
    $panelMedia = ['favicon' => '', 'logo' => ''];
}

$sidebarRouters      = [];
$sidebarIsSuperAdmin = false;
$sidebarActiveRid    = defined('ROUTER_ID') ? (int) ROUTER_ID : 0;
$sidebarRouterCsrf   = '';
try {
    $routersLib = dirname(__DIR__, 2) . '/db/routers.php';
    if (is_file($routersLib)) {
        require_once $routersLib;
        $sidebarIsSuperAdmin = routerIsCurrentUserSuperAdmin();
        if ($sidebarIsSuperAdmin) {
            $sidebarRouters = routerListAll();
            if (empty($_SESSION['sidebar_router_csrf'])) {
                $_SESSION['sidebar_router_csrf'] = bin2hex(random_bytes(20));
            }
            $sidebarRouterCsrf = (string) $_SESSION['sidebar_router_csrf'];
        }
    }
} catch (Throwable) {
    $sidebarRouters = [];
}
$defaultFaviconSvg = "data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 64 64'%3E%3Crect width='64' height='64' rx='14' fill='%230f172a'/%3E%3Cpath d='M18 28a20 20 0 0 1 28 0M24 36a12 12 0 0 1 16 0' stroke='%2338bdf8' stroke-width='4.5' stroke-linecap='round' fill='none'/%3E%3Ccircle cx='32' cy='45' r='4' fill='%2322c55e'/%3E%3C/svg%3E";
$appVersionTag = 'v2.4.0';
$verCfgFile = dirname(__DIR__, 2) . '/config/version.php';
if (is_file($verCfgFile)) {
    $verData = @include $verCfgFile;
    if (is_array($verData) && !empty($verData['version'])) {
        $appVersionTag = 'v' . ltrim((string) $verData['version'], 'vV');
    }
}
$faviconUrl = ($panelMedia['favicon'] ?? '') !== ''
    ? (string) $panelMedia['favicon']
    : $defaultFaviconSvg;
$brandLogoUrl = (string) ($panelMedia['logo'] ?? '');
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= htmlspecialchars(trim($dn . $ns) . ' - ' . $pageTitle, ENT_QUOTES, 'UTF-8') ?></title>
    <link rel="icon" href="<?= htmlspecialchars($faviconUrl, ENT_QUOTES, 'UTF-8') ?>">
    <link rel="preconnect" href="https://cdn.jsdelivr.net" crossorigin>
    <link rel="preconnect" href="https://cdnjs.cloudflare.com" crossorigin>
    <link rel="preconnect" href="https://code.jquery.com" crossorigin>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <link rel="stylesheet" href="<?= htmlspecialchars($backendCssUrl, ENT_QUOTES, 'UTF-8') ?>">
    <?php foreach ($pageCss as $cssRel): ?>
    <link rel="stylesheet" href="<?= htmlspecialchars(backend_asset((string) $cssRel), ENT_QUOTES, 'UTF-8') ?>">
    <?php endforeach; ?>
    <link rel="stylesheet" href="<?= htmlspecialchars(backend_asset('css/themes.css'), ENT_QUOTES, 'UTF-8') ?>">
    <script src="<?= htmlspecialchars(backend_asset('js/theme.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
    <?php if ($extraHead !== ''): ?>
    <style>
        <?= $extraHead ?>
    </style>
    <?php endif; ?>
</head>
<body class="<?= htmlspecialchars($bodyClass, ENT_QUOTES, 'UTF-8') ?>">

<button id="sidebarToggle" title="Menu">☰</button>

<div id="sidebar-wrapper">
    <div class="sidebar-header">
        <div class="text-center p-4">
            <?php if ($brandLogoUrl !== ''): ?>
                <img src="<?= htmlspecialchars($brandLogoUrl, ENT_QUOTES, 'UTF-8') ?>" alt="<?= htmlspecialchars(trim($dn . $ns), ENT_QUOTES, 'UTF-8') ?>" style="width:46px;height:46px;object-fit:contain;border-radius:10px;">
            <?php else: ?>
                <svg xmlns="http://www.w3.org/2000/svg" width="35" height="35" fill="#1abc9c" viewBox="0 0 16 16">
                    <path d="M5.525 3.025a3.5 3.5 0 0 1 4.95 0 .5.5 0 1 0 .707-.707 4.5 4.5 0 0 0-6.364 0 .5.5 0 0 0 .707.707Z"/>
                    <path d="M8 7a1 1 0 1 1 0 2 1 1 0 0 1 0-2Z"/>
                    <path d="M0 13a1 1 0 0 1 1-1h14a1 1 0 0 1 1 1v2a1 1 0 0 1-1 1H1a1 1 0 0 1-1-1v-2Z"/>
                </svg>
            <?php endif; ?>
            <div class="mt-2 h5">
                <span style="font-weight:bold; color:#e74c3c;"><?= htmlspecialchars($dn, ENT_QUOTES, 'UTF-8') ?></span><span style="font-weight:bold; color:#f1c40f;"><?= htmlspecialchars($ns, ENT_QUOTES, 'UTF-8') ?></span>
            </div>
            <small id="timeDiv" class="d-block text-muted" style="font-size:10px"></small>
            <?php if ($sidebarIsSuperAdmin && count($sidebarRouters) > 1): ?>
                <div class="mt-2 px-1">
                    <select id="sidebar-router-switcher" class="form-control form-control-sm"
                            style="background:#1e293b;color:#f8fafc;border:1px solid rgba(148,163,184,.35);font-size:11.5px;font-weight:700;border-radius:8px;height:30px;">
                        <?php foreach ($sidebarRouters as $sr):
                            $srId  = (int) ($sr['id'] ?? 0);
                            $srLbl = str_replace('@', '', (string) ($sr['hotspot_dns'] ?: $sr['name'] ?: ('Router #' . $srId)));
                        ?>
                            <option value="<?= $srId ?>" <?= $srId === $sidebarActiveRid ? 'selected' : '' ?>>
                                🛰️ <?= htmlspecialchars($srLbl, ENT_QUOTES, 'UTF-8') ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
            <?php elseif ($sidebarActiveRid > 0): ?>
                <div class="mt-1">
                    <span class="badge badge-dark" style="font-size:10px;border:1px solid rgba(148,163,184,.25);">
                        🛰️ <?= htmlspecialchars((string) (defined('ROUTER_NAME') && ROUTER_NAME !== '' ? ROUTER_NAME : trim($dn . $ns)), ENT_QUOTES, 'UTF-8') ?>
                    </span>
                </div>
            <?php endif; ?>
        </div>
    </div>

    <div class="sidebar-nav-container">
        <ul class="nav flex-column">
            <li class="nav-item">
                <a class="nav-link" href="<?= URL_HOME ?>">🏠 Dashboard</a>
            </li>
            <li class="nav-item">
                <a class="nav-link d-flex align-items-center justify-content-between" href="<?= URL_AGENDA ?>">
                    <span>📋 Agenda &amp; Deposit</span>
                    <span id="sidebar-agenda-badge" class="badge badge-danger badge-pill" style="<?= $sidebarAgendaOpen > 0 ? '' : 'display:none;' ?>"><?= $sidebarAgendaOpen ?></span>
                </a>
            </li>
            <li class="nav-item">
                <a class="nav-link" href="<?= URL_MAP ?>">🗺️ Peta Jaringan &amp; ODP</a>
            </li>
            <li class="nav-item">
                <a class="nav-link" href="#incomeSub" data-toggle="collapse">🎟️ Pendapatan <span class="float-right small">▾</span></a>
                <div class="collapse" id="incomeSub">
                    <a class="nav-link" href="<?= URL_INCOME_DASHBOARD ?>">Laporan Income</a>
                    <a class="nav-link" href="<?= URL_INCOME_LIST ?>">Tagihan Bulanan</a>
                    <a class="nav-link" href="<?= URL_INVOICE . '?settings=1' ?>">🎨 Tema Invoice &amp; Voucher</a>
                </div>
            </li>
            <li class="nav-item">
                <a class="nav-link" href="#hotspotSub" data-toggle="collapse">📡 Hotspot <span class="float-right small">▾</span></a>
                <div class="collapse" id="hotspotSub">
                    <a class="nav-link" href="<?= URL_HOTSPOT_ACTIVE ?>">User Aktif</a>
                    <a class="nav-link" href="<?= URL_HOTSPOT_PROFILE ?>">Profil Paket</a>
                    <a class="nav-link" href="<?= URL_HOTSPOT_USER ?>">Hotspot User</a>
                    <a class="nav-link" href="<?= URL_HOTSPOT_HOST ?>">Hotspot Host</a>
                    <a class="nav-link" href="<?= URL_HOTSPOT_BINDING ?>">IP Binding</a>
                    <a class="nav-link" href="<?= URL_VOUCHER_GENERATE ?>">📜 Generate Voucher</a>
                </div>
            </li>
            <li class="nav-item">
                <a class="nav-link" href="#clientSub" data-toggle="collapse">👤 Client <span class="float-right small">▾</span></a>
                <div class="collapse" id="clientSub">
                    <a class="nav-link" href="<?= URL_PPPOE ?>">PPPoE Secrets</a>
                    <a class="nav-link" href="<?= URL_STATIC_AP ?>">Static / AP</a>
                    <a class="nav-link" href="<?= URL_ACS ?>">ACS Management</a>
                </div>
            </li>
            <li class="nav-item">
                <a class="nav-link" href="#paymentSub" data-toggle="collapse">📜 Payment <span class="float-right small">▾</span></a>
                <div class="collapse" id="paymentSub">
                    <a class="nav-link" href="<?= URL_ORDER ?>">Order</a>
                    <a class="nav-link" href="<?= URL_GATEWAY ?>">Payment Gateway</a>
                    <a class="nav-link" href="<?= URL_QRIS_TOOL ?>">📷 QRIS Converter</a>
                </div>
            </li>
            <li class="nav-item">
                <a class="nav-link" href="<?= URL_SELLER ?>">📋 Seller</a>
            </li>
            <li class="nav-item">
                <a class="nav-link" href="<?= URL_ADMIN_TEKNISI ?>">🛠️ Teknisi</a>
            </li>
            <li class="nav-item">
                <a class="nav-link d-flex align-items-center justify-content-between" href="#settingSub" data-toggle="collapse">
                    <span>⚙️ Settings</span>
                    <span class="d-inline-flex align-items-center" style="gap:5px;">
                        <?php if ($sidebarIsSuperAdmin): ?>
                        <span id="sidebar-setting-update-badge" class="badge badge-warning badge-pill" style="display:none;font-size:10px;">NEW</span>
                        <?php endif; ?>
                        <span class="small">▾</span>
                    </span>
                </a>
                <div class="collapse" id="settingSub">
                    <a class="nav-link" href="<?= URL_SETTINGS ?>">Pengaturan Umum</a>
                    <?php if ($sidebarIsSuperAdmin): ?>
                    <a class="nav-link" href="<?= URL_ROUTERS ?>">Router &amp; Admin</a>
                    <?php endif; ?>
                    <a class="nav-link" href="<?= URL_MEDIA ?>">Media &amp; Banner</a>
                    <?php if ($sidebarIsSuperAdmin): ?>
                    <a class="nav-link" href="<?= URL_BACKUP ?>">Backup &amp; Restore</a>
                    <a class="nav-link d-flex align-items-center justify-content-between" href="<?= URL_UPDATE ?>">
                        <span>Update GitHub</span>
                        <span id="sidebar-update-badge" class="badge badge-warning badge-pill" style="display:none;font-size:10px;">NEW</span>
                    </a>
                    <?php endif; ?>
                </div>
            </li>
            <li class="nav-item">
                <a class="nav-link d-flex align-items-center" href="<?= URL_IPTV ?>">
                    <span class="nav-icon">📺</span>
                    <span class="ml-2">IPTV Hiburan</span>
                </a>
            </li>
        </ul>
    </div>

    <div class="sidebar-footer">
        <ul class="nav flex-column mb-2">
            <li class="nav-item">
                <a class="nav-link px-0 d-flex align-items-center justify-content-between" href="<?= URL_ABOUT ?>">
                    <span>🚀 DOiTWiFi</span>
                    <span class="badge badge-secondary" style="font-size:10px;opacity:.85;"><?= htmlspecialchars($appVersionTag, ENT_QUOTES, 'UTF-8') ?></span>
                </a>
            </li>
        </ul>
        <div class="mb-2 px-1 d-flex align-items-center justify-content-between" style="gap:6px;">
            <div>
                <small class="text-muted d-block" style="font-size:10.5px;">LOGGED IN AS:</small>
                <strong style="color:#1abc9c;font-size:13.5px;"><?= htmlspecialchars($username, ENT_QUOTES, 'UTF-8') ?></strong>
            </div>
            <div data-theme-mount></div>
        </div>
        <button type="button" onclick="toggleMobileLite()" class="btn-mobile-lite" title="Tampilan HP ringan tanpa geser kanan-kiri">
            📱 Mode HP
        </button>
        <button onclick="logOut()" class="btn btn-block btn-outline-warning btn-sm" style="border-radius: 8px;">
            🚪 Logout
        </button>
    </div>
</div>

<div id="main-content">
<script src="https://code.jquery.com/jquery-3.6.0.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
window.DOIT_LOGOUT_URL = <?= json_encode(URL_LOGOUT) ?>;
window.DOIT_AGENDA_URL = <?= json_encode(URL_AGENDA) ?>;
window.DOIT_ROUTER_ID  = <?= (int) $sidebarActiveRid ?>;
window.DOIT_SW_URL     = <?= json_encode($rootUrl . '/sw-notif.js') ?>;
window.DOIT_APP_ICON   = <?= json_encode($faviconUrl) ?>;
window.DOIT_UPDATE_URL = <?= $sidebarIsSuperAdmin ? json_encode(URL_UPDATE) : 'null' ?>;
window.DOIT_BACKUP_URL = <?= $sidebarIsSuperAdmin ? json_encode(URL_BACKUP) : 'null' ?>;
<?php if ($sidebarIsSuperAdmin && $sidebarRouterCsrf !== ''): ?>
(function () {
    var sw = document.getElementById('sidebar-router-switcher');
    if (!sw) return;
    sw.addEventListener('change', function () {
        var fd = new FormData();
        fd.append('ajax', 'switch');
        fd.append('csrf', <?= json_encode($sidebarRouterCsrf) ?>);
        fd.append('router_id', sw.value);
        sw.disabled = true;
        fetch(<?= json_encode(URL_ROUTERS) ?>, { method: 'POST', body: fd, cache: 'no-store' })
            .then(function (r) { return r.json(); })
            .then(function (d) {
                if (d && d.ok) { location.reload(); }
                else { alert((d && d.message) || 'Gagal mengganti router.'); sw.disabled = false; }
            })
            .catch(function () { sw.disabled = false; });
    });
})();
<?php endif; ?>
</script>
<script src="<?= htmlspecialchars($backendJsUrl, ENT_QUOTES, 'UTF-8') ?>" defer></script>
<?php include __DIR__ . '/floating_chat.php'; ?>
