<?php
/**
 * ==========================================================================
 * simple/app/admin/routers/index.php — Manajemen Multi-Router & Multi-Admin
 * Route                              : /simple/admin/routers
 * Contoh                             : pnot -> KWH@otspot, bejo -> Josjis@WiFi
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';
require_once __DIR__ . '/../../../../db/routers.php';

session_ensure();

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'admin') {
    if (!empty($_POST['ajax']) || !empty($_GET['ajax'])) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'message' => 'Sesi admin berakhir. Silakan login ulang.']);
        exit;
    }
    header('Location: ' . URL_LOGIN);
    exit;
}

if (empty($_SESSION['routers_csrf'])) {
    $_SESSION['routers_csrf'] = bin2hex(random_bytes(24));
}
$csrfToken    = (string) $_SESSION['routers_csrf'];
$isSuperAdmin = routerIsCurrentUserSuperAdmin();
$currentUid   = (int) ($_SESSION['user_id'] ?? 0);
$activeRid    = defined('ROUTER_ID') ? (int) ROUTER_ID : 0;

// Admin Router non-superadmin diarahkan ke Pengaturan (link Tagihan, Hotspot & Error menyatu di Settings)
if (!$isSuperAdmin && empty($_POST['ajax']) && empty($_GET['ajax'])) {
    header('Location: ' . URL_SETTINGS);
    exit;
}

function rtEsc(mixed $v): string
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function rtJsonOut(array $payload, int $code = 200): void
{
    http_response_code($code);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

/* ==================== AJAX ENDPOINTS (SWITCH ROUTER / TEST KONEKSI) ==================== */
$ajax = trim((string) ($_POST['ajax'] ?? $_GET['ajax'] ?? ''));
if ($ajax !== '') {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
        rtJsonOut(['ok' => false, 'message' => 'Gunakan metode POST.'], 405);
    }
    $sentCsrf = (string) ($_POST['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
    // Izinkan juga CSRF global sidebar untuk switcher cepat
    $okCsrf = hash_equals($csrfToken, $sentCsrf)
        || (!empty($_SESSION['sidebar_router_csrf']) && hash_equals((string) $_SESSION['sidebar_router_csrf'], $sentCsrf));
    if (!$okCsrf) {
        rtJsonOut(['ok' => false, 'message' => 'Token keamanan tidak valid. Muat ulang halaman.'], 403);
    }

    try {
        if ($ajax === 'switch') {
            $rid = (int) ($_POST['router_id'] ?? 0);
            $r   = routerSwitchSession($rid);
            rtJsonOut([
                'ok'      => true,
                'message' => 'Berpindah ke ' . str_replace('@', '', (string) ($r['hotspot_dns'] ?: $r['name'])),
                'router'  => [
                    'id'   => (int) $r['id'],
                    'name' => (string) $r['name'],
                    'brand'=> str_replace('@', '', (string) ($r['hotspot_dns'] ?: $r['name'])),
                ],
            ]);
        }

        if ($ajax === 'test_router') {
            $rid  = (int) ($_POST['router_id'] ?? 0);
            $host = trim((string) ($_POST['host'] ?? ''));
            $port = max(1, min(65535, (int) ($_POST['port'] ?? 8728)));
            $user = trim((string) ($_POST['username'] ?? ''));
            $pass = (string) ($_POST['password'] ?? '');
            if ($rid > 0) {
                $row = routerFindById($rid);
                if ($row !== null) {
                    if ($host === '') $host = (string) $row['host'];
                    if (empty($_POST['port'])) $port = (int) ($row['port'] ?: 8728);
                    if ($user === '') $user = (string) $row['username'];
                    if ($pass === '') $pass = (string) $row['password'];
                }
            }
            if ($host === '') {
                rtJsonOut(['ok' => false, 'message' => 'Host / IP MikroTik belum diisi.']);
            }
            $t0 = microtime(true);
            $errno = 0;
            $errstr = '';
            $fp = @fsockopen($host, $port, $errno, $errstr, 3);
            $ms = (int) round((microtime(true) - $t0) * 1000);
            if (!$fp) {
                rtJsonOut(['ok' => false, 'message' => "Tidak terjangkau ({$host}:{$port} · {$errstr})"]);
            }
            fclose($fp);

            $identity = '';
            if ($user !== '' && is_file(__DIR__ . '/../../../includes/routeros_api.class.php')) {
                require_once __DIR__ . '/../../../includes/routeros_api.class.php';
                $api = new RouterosAPI();
                $api->port    = $port;
                $api->timeout = 3;
                $api->attempts = 1;
                if ($api->connect($host, $user, $pass)) {
                    $idRes = $api->comm('/system/identity/print');
                    $api->disconnect();
                    $identity = trim((string) ($idRes[0]['name'] ?? ''));
                    rtJsonOut([
                        'ok'      => true,
                        'message' => "API Terhubung ({$ms} ms)" . ($identity !== '' ? " · Identity: {$identity}" : ''),
                    ]);
                }
                rtJsonOut(['ok' => false, 'message' => "Port {$port} terbuka ({$ms} ms), tapi login API gagal (cek user/password MikroTik)."]);
            }
            rtJsonOut(['ok' => true, 'message' => "Port {$port} terbuka ({$ms} ms)."]);
        }

        rtJsonOut(['ok' => false, 'message' => 'Aksi tidak dikenal.'], 400);
    } catch (Throwable $e) {
        rtJsonOut(['ok' => false, 'message' => $e->getMessage()], 400);
    }
}

/* ==================== FORM POST ACTIONS ==================== */
$flashOk  = '';
$flashErr = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $sentCsrf = (string) ($_POST['csrf'] ?? '');
        if (!hash_equals($csrfToken, $sentCsrf)) {
            throw new RuntimeException('Token keamanan tidak valid. Muat ulang halaman.');
        }
        $act = trim((string) ($_POST['action'] ?? ''));

        if ($act === 'switch_router') {
            $rid = (int) ($_POST['router_id'] ?? 0);
            $r   = routerSwitchSession($rid);
            header('Location: ' . URL_ROUTERS . '?switched=' . (int) $r['id']);
            exit;
        }

        if ($act === 'save_router') {
            $rid = (int) ($_POST['router_id'] ?? 0);
            // Admin router non-superadmin hanya boleh edit router miliknya sendiri
            if (!$isSuperAdmin) {
                $assignedRid = (int) ($_SESSION['assigned_router_id'] ?? 0);
                if ($rid <= 0 || $rid !== $assignedRid) {
                    throw new RuntimeException('Hanya Super Admin yang dapat menambah atau mengubah router lain.');
                }
            }
            $savedId = routerSave([
                'id'              => $rid,
                'name'            => (string) ($_POST['name'] ?? ''),
                'hotspot_dns'     => (string) ($_POST['hotspot_dns'] ?? ''),
                'slug'            => (string) ($_POST['slug'] ?? ''),
                'host'            => (string) ($_POST['host'] ?? ''),
                'port'            => (int) ($_POST['port'] ?? 8728),
                'username'        => (string) ($_POST['username'] ?? ''),
                'password'        => (string) ($_POST['password'] ?? ''),
                'mt_dns'          => (string) ($_POST['mt_dns'] ?? ''),
                'queue_parent'    => (string) ($_POST['queue_parent'] ?? ''),
                'hotspot_profile' => (string) ($_POST['hotspot_profile'] ?? ''),
                'acs_url'         => (string) ($_POST['acs_url'] ?? ''),
                'wa_admin'        => (string) ($_POST['wa_admin'] ?? ''),
                'qris_static'     => (string) ($_POST['qris_static'] ?? ''),
                'notes'           => (string) ($_POST['notes'] ?? ''),
                'is_active'       => !empty($_POST['is_active']),
            ]);
            if ($rid === 0 && !empty($_POST['switch_now']) && $isSuperAdmin) {
                routerSwitchSession($savedId);
                header('Location: ' . URL_ROUTERS . '?switched=' . $savedId);
                exit;
            }
            $flashOk = $rid > 0 ? 'Konfigurasi Router & Brand berhasil diperbarui.' : 'Router / Brand Wi-Fi baru berhasil ditambahkan.';
        } elseif ($act === 'delete_router') {
            if (!$isSuperAdmin) {
                throw new RuntimeException('Hanya Super Admin yang dapat menghapus router.');
            }
            routerDelete((int) ($_POST['router_id'] ?? 0));
            $flashOk = 'Router berhasil dihapus.';
        } elseif ($act === 'save_admin') {
            if (!$isSuperAdmin) {
                throw new RuntimeException('Hanya Super Admin yang dapat mengelola akun admin lain.');
            }
            $aid = (int) ($_POST['admin_id'] ?? 0);
            routerSaveAdmin([
                'id'            => $aid,
                'username'      => (string) ($_POST['admin_username'] ?? ''),
                'password'      => (string) ($_POST['admin_password'] ?? ''),
                'phone'         => (string) ($_POST['admin_phone'] ?? ''),
                'is_superadmin' => ((string) ($_POST['admin_level'] ?? 'router')) === 'super',
                'router_id'     => (int) ($_POST['admin_router_id'] ?? 0),
                'is_active'     => !empty($_POST['admin_active']),
            ]);
            $flashOk = $aid > 0 ? 'Akun admin berhasil diperbarui.' : 'Akun admin baru berhasil dibuat.';
        } elseif ($act === 'delete_admin') {
            if (!$isSuperAdmin) {
                throw new RuntimeException('Hanya Super Admin yang dapat menghapus akun admin.');
            }
            routerDeleteAdmin((int) ($_POST['admin_id'] ?? 0), $currentUid);
            $flashOk = 'Akun admin berhasil dihapus.';
        }
    } catch (Throwable $e) {
        $flashErr = $e->getMessage();
    }
}

if (isset($_GET['switched']) && $flashOk === '') {
    $flashOk = 'Router aktif berhasil diganti! Seluruh menu panel (Dashboard, Hotspot, PPPoE, Tagihan, ACS, Settings) kini terhubung ke router ini.';
}

$allRouters = routerListAll();
$allAdmins  = routerListAdmins();
if (!$isSuperAdmin) {
    $myRid = (int) ($_SESSION['assigned_router_id'] ?? $activeRid);
    $allRouters = array_values(array_filter($allRouters, static fn(array $r): bool => (int) ($r['id'] ?? 0) === $myRid));
    $allAdmins  = array_values(array_filter($allAdmins, static fn(array $a): bool => (int) ($a['id'] ?? 0) === $currentUid));
}

$adminLoginMap = [];
try {
    require_once __DIR__ . '/../../../../db/login_tracker.php';
    $adminLoginMap = loginTrackerLatestMap(array_column($allAdmins, 'id'));
} catch (Throwable) {
    $adminLoginMap = [];
}

// Hitung jumlah admin per router
$adminCountByRouter = [];
foreach ($allAdmins as $a) {
    $rid = (int) ($a['router_id'] ?? 0);
    if ($rid > 0) {
        $adminCountByRouter[$rid] = ($adminCountByRouter[$rid] ?? 0) + 1;
    }
}

$scheme     = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') ? 'https' : 'http';
$rootOrigin = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . (defined('ROOT_URL') ? ROOT_URL : '');
$portalBase = $rootOrigin . '/Tagihan/index.php';
$loginBase  = $rootOrigin . '/hotspot/login.php';
$bundleBase = $rootOrigin . '/hotspot/bundle.php';
$errorBase  = $rootOrigin . '/error.php';

$pageTitle = 'Multi-Router & Admin';
require_once __DIR__ . '/../../../partials/layout.php';
?>
<style>
.mr-hero {
    background: linear-gradient(135deg, #0f172a 0%, #1e3a8a 58%, #0284c7 100%);
    color: #fff;
    border-radius: 16px;
    padding: 20px 22px;
    margin-bottom: 16px;
    box-shadow: 0 14px 32px -16px rgba(15, 23, 42, .45);
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
}
.mr-hero h3 { margin: 0 0 4px; font-size: 1.3rem; font-weight: 800; }
.mr-hero p { margin: 0; font-size: .86rem; opacity: .88; }
.mr-pill {
    background: rgba(255,255,255,.15);
    border: 1px solid rgba(255,255,255,.25);
    border-radius: 999px;
    padding: 6px 13px;
    font-size: 12px;
    font-weight: 700;
    color: #fff;
}
.mr-tabs {
    display: flex;
    gap: 8px;
    flex-wrap: wrap;
    background: var(--th-card, #fff);
    border: 1px solid var(--th-border, #e2e8f0);
    border-radius: 14px;
    padding: 8px;
    margin-bottom: 16px;
}
.mr-tab-btn {
    border: 0;
    background: transparent;
    color: var(--th-muted, #475569);
    font-weight: 700;
    font-size: 13px;
    padding: 9px 16px;
    border-radius: 10px;
    cursor: pointer;
}
.mr-tab-btn.active {
    background: linear-gradient(135deg, var(--th-accent, #2563eb), var(--th-accent2, #0ea5e9));
    color: #fff;
}
.mr-pane { display: none; }
.mr-pane.active { display: block; }
.mr-grid {
    display: grid;
    grid-template-columns: repeat(auto-fill, minmax(330px, 1fr));
    gap: 14px;
}
.mr-card {
    background: var(--th-card, #fff);
    border: 1px solid var(--th-border, #e2e8f0);
    border-radius: 16px;
    padding: 16px;
    color: var(--th-text, #0f172a);
    box-shadow: var(--th-shadow, 0 8px 22px -14px rgba(15, 23, 42, .14));
    display: flex;
    flex-direction: column;
    gap: 10px;
}
.mr-card.is-current {
    border: 2px solid var(--th-accent, #2563eb);
    box-shadow: 0 12px 28px -14px rgba(37, 99, 235, .35);
}
.mr-brand { font-size: 1.08rem; font-weight: 900; line-height: 1.2; color: var(--th-text, #0f172a); }
.mr-meta-grid {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 6px;
    background: var(--th-card2, #f8fafc);
    border: 1px solid var(--th-border, #e2e8f0);
    border-radius: 10px;
    padding: 9px 10px;
    font-size: 11.5px;
}
.mr-meta-grid span { color: var(--th-muted, #64748b); display: block; font-size: 10.5px; }
.mr-meta-grid strong { color: var(--th-text, #0f172a); word-break: break-all; }
.mr-links-stack {
    display: flex;
    flex-direction: column;
    gap: 5px;
}
.mr-portal-box {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 6px;
    background: #eff6ff;
    border: 1px solid #bfdbfe;
    border-radius: 9px;
    padding: 5px 8px;
    font-size: 11px;
    color: #1e40af;
}
.mr-portal-box.is-hs  { background: #ecfdf5; border-color: #a7f3d0; color: #065f46; }
.mr-portal-box.is-err { background: #fff7ed; border-color: #fed7aa; color: #9a3412; }
.mr-portal-box code { color: inherit; font-size: 10.5px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; flex: 1; min-width: 0; }
.mr-portal-acts { display: inline-flex; gap: 4px; flex-shrink: 0; }
</style>

<div class="container-fluid py-3">
    <section class="mr-hero">
        <div>
            <h3>🌐 Multi-Router &amp; Multi-Admin</h3>
            <p>Kelola banyak Router MikroTik &amp; banyak Brand Wi-Fi dengan Admin masing-masing (mis. <b>pnot → KWHotspot</b>, <b>bejo → Josjis WiFi</b>).</p>
        </div>
        <div class="d-flex flex-wrap" style="gap:8px;">
            <span class="mr-pill">🛰️ <?= count($allRouters) ?> Router</span>
            <span class="mr-pill">👥 <?= count($allAdmins) ?> Admin</span>
            <span class="mr-pill"><?= $isSuperAdmin ? '👑 Super Admin' : '🛡️ Admin Router' ?></span>
        </div>
    </section>

    <?php if ($flashOk !== ''): ?>
        <div class="alert alert-success alert-dismissible fade show" style="border-radius:12px;">
            ✅ <?= rtEsc($flashOk) ?>
            <button type="button" class="close" data-dismiss="alert"><span>&times;</span></button>
        </div>
    <?php endif; ?>
    <?php if ($flashErr !== ''): ?>
        <div class="alert alert-danger alert-dismissible fade show" style="border-radius:12px;">
            ⚠️ <?= rtEsc($flashErr) ?>
            <button type="button" class="close" data-dismiss="alert"><span>&times;</span></button>
        </div>
    <?php endif; ?>

    <div class="mr-tabs">
        <button type="button" class="mr-tab-btn active" data-mrtab="routers">🛰️ Daftar Router &amp; Brand Wi-Fi (<?= count($allRouters) ?>)</button>
        <button type="button" class="mr-tab-btn" data-mrtab="admins">👥 Akun Admin per Router (<?= count($allAdmins) ?>)</button>
    </div>

    <!-- ==================== TAB 1: ROUTER & BRAND ==================== -->
    <section class="mr-pane active" id="mrtab-routers">
        <div class="d-flex flex-wrap align-items-center justify-content-between mb-3" style="gap:8px;">
            <div class="small text-muted">Setiap router memiliki <b>Nama Brand, DNS Hotspot, IP MikroTik, ACS, WA Admin, QRIS, dan Link Portal Tagihan</b> sendiri.</div>
            <?php if ($isSuperAdmin): ?>
                <button type="button" class="btn btn-primary btn-sm font-weight-bold" onclick="openRouterModal()">➕ Tambah Router / Brand Baru</button>
            <?php endif; ?>
        </div>

        <div class="mr-grid">
            <?php foreach ($allRouters as $r):
                $rid      = (int) $r['id'];
                $isCur    = ($rid === $activeRid);
                $brandRaw = trim((string) ($r['hotspot_dns'] ?: $r['name']));
                if (str_contains($brandRaw, '@')) {
                    [$b1, $b2] = array_map('trim', explode('@', $brandRaw, 2));
                } else {
                    $b1 = $brandRaw;
                    $b2 = '';
                }
                $slug = trim((string) ($r['slug'] ?? '')) ?: ('router-' . $rid);
                $qsSlug    = '?r=' . rawurlencode($slug);
                $portalUrl = $portalBase . $qsSlug;
                $loginUrl  = $loginBase . $qsSlug;
                $loginDl   = $loginUrl . '&dl=1';
                $bundleDl  = $bundleBase . $qsSlug;
                $errorUrl  = $errorBase . $qsSlug;
                $errorDl   = $errorUrl . '&dl=1';
                $admCnt = $adminCountByRouter[$rid] ?? 0;
            ?>
                <div class="mr-card <?= $isCur ? 'is-current' : '' ?>">
                    <div class="d-flex align-items-start justify-content-between" style="gap:8px;">
                        <div>
                            <div class="mr-brand">
                                <span style="color:#e11d48;"><?= rtEsc($b1) ?></span><span style="color:#2563eb;"><?= rtEsc($b2) ?></span>
                            </div>
                            <div class="small text-muted"><?= rtEsc((string) $r['name']) ?> · <code><?= rtEsc($slug) ?></code></div>
                        </div>
                        <div class="text-right">
                            <?php if ($isCur): ?>
                                <span class="badge badge-primary">⚡ SEDANG DIPAKAI</span>
                            <?php elseif ((int) ($r['is_active'] ?? 1) === 1): ?>
                                <span class="badge badge-success">Aktif</span>
                            <?php else: ?>
                                <span class="badge badge-secondary">Nonaktif</span>
                            <?php endif; ?>
                        </div>
                    </div>

                    <div class="mr-meta-grid">
                        <div><span>MikroTik API</span><strong><?= rtEsc($r['host'] . ':' . ($r['port'] ?: 8728)) ?></strong></div>
                        <div><span>DNS Hotspot</span><strong><?= rtEsc($r['mt_dns'] ?: 'hotspot.local') ?></strong></div>
                        <div><span>Queue Parent</span><strong><?= rtEsc($r['queue_parent'] ?: '-') ?></strong></div>
                        <div><span>Admin &amp; QRIS</span><strong><?= $admCnt ?> Admin · <?= trim((string) ($r['qris_static'] ?? '')) !== '' ? 'QRIS Kustom' : 'QRIS Global' ?></strong></div>
                    </div>

                    <div class="mr-links-stack">
                        <div class="mr-portal-box">
                            <code title="Portal Tagihan: <?= rtEsc($portalUrl) ?>">🧾 <?= rtEsc($portalUrl) ?></code>
                            <div class="mr-portal-acts">
                                <button type="button" class="btn btn-xs btn-primary py-0 px-2" style="font-size:10.5px;font-weight:700;" onclick="copyText('<?= rtEsc($portalUrl) ?>', 'Link Portal Tagihan disalin!')">Salin</button>
                                <a class="btn btn-xs btn-outline-primary py-0 px-2" style="font-size:10.5px;font-weight:700;" href="<?= rtEsc($portalUrl) ?>" target="_blank" rel="noopener" title="Buka Portal Tagihan">↗</a>
                            </div>
                        </div>
                        <div class="mr-portal-box is-hs">
                            <code title="Hotspot login.html: <?= rtEsc($loginUrl) ?>">📶 <?= rtEsc($loginUrl) ?></code>
                            <div class="mr-portal-acts">
                                <button type="button" class="btn btn-xs btn-success py-0 px-2" style="font-size:10.5px;font-weight:700;" onclick="copyText('<?= rtEsc($loginUrl) ?>', 'Link Hotspot login.html disalin!')">Salin</button>
                                <a class="btn btn-xs btn-outline-success py-0 px-2" style="font-size:10.5px;font-weight:700;" href="<?= rtEsc($loginDl) ?>" title="Download 1 file login.html mandiri">⬇️ login.html</a>
                                <a class="btn btn-xs btn-outline-primary py-0 px-2" style="font-size:10.5px;font-weight:700;" href="<?= rtEsc($bundleDl) ?>" title="Download 1 paket lengkap folder hotspot (.zip) siap upload ke MikroTik">📦 Paket ZIP</a>
                            </div>
                        </div>
                        <div class="mr-portal-box is-err">
                            <code title="Web Proxy error.html: <?= rtEsc($errorUrl) ?>">🛡️ <?= rtEsc($errorUrl) ?></code>
                            <div class="mr-portal-acts">
                                <button type="button" class="btn btn-xs btn-warning py-0 px-2" style="font-size:10.5px;font-weight:700;" onclick="copyText('<?= rtEsc($errorUrl) ?>', 'Link Proxy error.html disalin!')">Salin</button>
                                <a class="btn btn-xs btn-outline-dark py-0 px-2" style="font-size:10.5px;font-weight:700;" href="<?= rtEsc($errorDl) ?>" title="Download file error.html (<3 KB, bebas $) siap upload ke MikroTik Web Proxy">⬇️ error.html</a>
                            </div>
                        </div>
                    </div>

                    <div class="d-flex flex-wrap mt-auto" style="gap:6px;">
                        <?php if ($isSuperAdmin && !$isCur): ?>
                            <form method="post" class="d-inline">
                                <input type="hidden" name="csrf" value="<?= rtEsc($csrfToken) ?>">
                                <input type="hidden" name="action" value="switch_router">
                                <input type="hidden" name="router_id" value="<?= $rid ?>">
                                <button type="submit" class="btn btn-sm btn-success font-weight-bold">⚡ Kelola Router Ini</button>
                            </form>
                        <?php endif; ?>
                        <button type="button" class="btn btn-sm btn-outline-info font-weight-bold" onclick="testRouterConn(<?= $rid ?>, this)">🔌 Tes</button>
                        <button type="button" class="btn btn-sm btn-outline-primary font-weight-bold"
                                onclick='editRouter(<?= json_encode([
                                    "id"              => $rid,
                                    "name"            => (string) ($r["name"] ?? ""),
                                    "hotspot_dns"     => (string) ($r["hotspot_dns"] ?? ""),
                                    "slug"            => $slug,
                                    "host"            => (string) ($r["host"] ?? ""),
                                    "port"            => (int) ($r["port"] ?: 8728),
                                    "username"        => (string) ($r["username"] ?? ""),
                                    "mt_dns"          => (string) ($r["mt_dns"] ?? ""),
                                    "queue_parent"    => (string) ($r["queue_parent"] ?? ""),
                                    "hotspot_profile" => (string) ($r["hotspot_profile"] ?? ""),
                                    "acs_url"         => (string) ($r["acs_url"] ?? ""),
                                    "wa_admin"        => (string) ($r["wa_admin"] ?? ""),
                                    "qris_static"     => (string) ($r["qris_static"] ?? ""),
                                    "notes"           => (string) ($r["notes"] ?? ""),
                                    "is_active"       => ((int) ($r["is_active"] ?? 1)) === 1,
                                ], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>)'>✏️ Edit</button>
                        <?php if ($isSuperAdmin && count($allRouters) > 1): ?>
                            <form method="post" class="d-inline" onsubmit="return confirm('Hapus router <?= rtEsc($r['name']) ?>?')">
                                <input type="hidden" name="csrf" value="<?= rtEsc($csrfToken) ?>">
                                <input type="hidden" name="action" value="delete_router">
                                <input type="hidden" name="router_id" value="<?= $rid ?>">
                                <button type="submit" class="btn btn-sm btn-outline-danger">🗑️</button>
                            </form>
                        <?php endif; ?>
                    </div>
                </div>
            <?php endforeach; ?>
        </div>
    </section>

    <!-- ==================== TAB 2: MULTI-ADMIN ==================== -->
    <section class="mr-pane" id="mrtab-admins">
        <div class="card border-0 shadow-sm" style="border-radius:16px;overflow:hidden;">
            <div class="card-header bg-white d-flex flex-wrap align-items-center justify-content-between" style="gap:8px;">
                <div>
                    <h6 class="mb-0 font-weight-bold">👥 Daftar Admin Panel (Multi-Admin per Router)</h6>
                    <small class="text-muted">Saat <b>Admin Router</b> login (mis. <code>bejo</code>), panel otomatis terkunci ke Brand &amp; MikroTik miliknya (mis. <code>Josjis WiFi</code>).</small>
                </div>
                <?php if ($isSuperAdmin): ?>
                    <button type="button" class="btn btn-primary btn-sm font-weight-bold" onclick="openAdminModal()">➕ Tambah Admin Baru</button>
                <?php endif; ?>
            </div>
            <div class="table-responsive">
                <table class="table table-hover mb-0">
                    <thead class="thead-light">
                        <tr>
                            <th>Username</th>
                            <th>Level Akses</th>
                            <th>Router / Brand Dikelola</th>
                            <th>No. WhatsApp</th>
                            <th>Status</th>
                            <th class="text-right">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($allAdmins as $a):
                            $aid  = (int) $a['id'];
                            $isSa = ((int) ($a['is_superadmin'] ?? 0)) === 1 || ((int) ($a['router_id'] ?? 0)) === 0;
                            $rBrand = str_replace('@', '', (string) ($a['router_brand'] ?: $a['router_name'] ?: ''));
                        ?>
                            <tr>
                                <td class="font-weight-bold" onclick="openUserLoginInfo(<?= $aid ?>)" style="cursor:pointer;" title="Klik untuk info perangkat HP, IP &amp; lokasi login">
                                    <span class="text-primary">👤 <?= rtEsc($a['username']) ?> 📱</span>
                                    <?php if ($aid === $currentUid): ?>
                                        <span class="badge badge-info ml-1">Anda</span>
                                    <?php endif; ?>
                                    <?php $aLog = $adminLoginMap[$aid] ?? null; if ($aLog): ?>
                                        <div class="small font-weight-normal text-info mt-1">📍 <?= rtEsc($aLog['location'] ?: $aLog['ip_address']) ?> · 📱 <?= rtEsc($aLog['device_name'] ?: '-') ?></div>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($isSa): ?>
                                        <span class="badge badge-warning">👑 Super Admin</span>
                                    <?php else: ?>
                                        <span class="badge badge-primary">🛡️ Admin Router</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($isSa): ?>
                                        <span class="text-muted font-weight-bold">Semua Router (Bisa Ganti 1-Klik)</span>
                                    <?php elseif ($rBrand !== ''): ?>
                                        <b><?= rtEsc($rBrand) ?></b> <small class="text-muted">(<?= rtEsc($a['router_host']) ?>)</small>
                                    <?php else: ?>
                                        <span class="text-danger">Belum ditugaskan</span>
                                    <?php endif; ?>
                                </td>
                                <td><?= rtEsc($a['phone'] ?: '-') ?></td>
                                <td>
                                    <?= ((int) ($a['is_active'] ?? 1)) === 1
                                        ? '<span class="badge badge-success">Aktif</span>'
                                        : '<span class="badge badge-secondary">Nonaktif</span>' ?>
                                </td>
                                <td class="text-right">
                                    <?php if ($isSuperAdmin): ?>
                                        <button type="button" class="btn btn-sm btn-outline-primary font-weight-bold"
                                                onclick='editAdmin(<?= json_encode([
                                                    "id"            => $aid,
                                                    "username"      => (string) $a["username"],
                                                    "phone"         => (string) ($a["phone"] ?? ""),
                                                    "is_superadmin" => $isSa,
                                                    "router_id"     => (int) ($a["router_id"] ?? 0),
                                                    "is_active"     => ((int) ($a["is_active"] ?? 1)) === 1,
                                                ], JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE) ?>)'>✏️ Edit</button>
                                        <?php if ($aid !== $currentUid): ?>
                                            <form method="post" class="d-inline" onsubmit="return confirm('Hapus akun admin <?= rtEsc($a['username']) ?>?')">
                                                <input type="hidden" name="csrf" value="<?= rtEsc($csrfToken) ?>">
                                                <input type="hidden" name="action" value="delete_admin">
                                                <input type="hidden" name="admin_id" value="<?= $aid ?>">
                                                <button type="submit" class="btn btn-sm btn-outline-danger">🗑️</button>
                                            </form>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="small text-muted">Terkelola Super Admin</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </section>
</div>

<!-- MODAL TAMBAH / EDIT ROUTER -->
<div class="modal fade" id="modalRouter" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered" role="document">
        <form method="post" class="modal-content" style="border-radius:16px;overflow:hidden;">
            <div class="modal-header bg-dark text-white">
                <h6 class="modal-title font-weight-bold" id="mrModalTitle">➕ Tambah Router &amp; Brand Wi-Fi</h6>
                <button type="button" class="close text-white" data-dismiss="modal"><span>&times;</span></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf" value="<?= rtEsc($csrfToken) ?>">
                <input type="hidden" name="action" value="save_router">
                <input type="hidden" name="router_id" id="rtId" value="0">

                <div class="form-row">
                    <div class="form-group col-md-4 mb-2">
                        <label class="small font-weight-bold">Nama Brand (pakai @ untuk 2 warna)</label>
                        <input type="text" class="form-control form-control-sm" name="hotspot_dns" id="rtBrand" required placeholder="Contoh: Josjis@WiFi">
                    </div>
                    <div class="form-group col-md-4 mb-2">
                        <label class="small font-weight-bold">Nama Router / Lokasi</label>
                        <input type="text" class="form-control form-control-sm" name="name" id="rtName" required placeholder="Contoh: Router Josjis Utama">
                    </div>
                    <div class="form-group col-md-4 mb-2">
                        <label class="small font-weight-bold">Slug Link Portal <small class="text-muted">(opsional)</small></label>
                        <input type="text" class="form-control form-control-sm" name="slug" id="rtSlug" placeholder="Contoh: josjiswifi">
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group col-md-4 mb-2">
                        <label class="small font-weight-bold">IP / Host MikroTik</label>
                        <input type="text" class="form-control form-control-sm" name="host" id="rtHost" required placeholder="Contoh: 192.168.88.1">
                    </div>
                    <div class="form-group col-md-2 mb-2">
                        <label class="small font-weight-bold">Port API</label>
                        <input type="number" class="form-control form-control-sm" name="port" id="rtPort" value="8728" required>
                    </div>
                    <div class="form-group col-md-3 mb-2">
                        <label class="small font-weight-bold">User API MikroTik</label>
                        <input type="text" class="form-control form-control-sm" name="username" id="rtUser" required placeholder="admin">
                    </div>
                    <div class="form-group col-md-3 mb-2">
                        <label class="small font-weight-bold">Password API</label>
                        <input type="password" class="form-control form-control-sm" name="password" id="rtPass" placeholder="Kosongkan jika tetap">
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group col-md-4 mb-2">
                        <label class="small font-weight-bold">DNS Login Hotspot (MT DNS)</label>
                        <input type="text" class="form-control form-control-sm" name="mt_dns" id="rtMtDns" placeholder="Contoh: login.josjiswifi.net">
                    </div>
                    <div class="form-group col-md-4 mb-2">
                        <label class="small font-weight-bold">Queue Parent Pelanggan</label>
                        <input type="text" class="form-control form-control-sm" name="queue_parent" id="rtQp" placeholder="Contoh: 3.PPPOE-STATIC">
                    </div>
                    <div class="form-group col-md-4 mb-2">
                        <label class="small font-weight-bold">No. WhatsApp Admin Brand</label>
                        <input type="text" class="form-control form-control-sm" name="wa_admin" id="rtWa" placeholder="Contoh: 6281234567890">
                    </div>
                </div>

                <div class="form-row">
                    <div class="form-group col-md-6 mb-2">
                        <label class="small font-weight-bold">URL Server ACS / GenieACS <small class="text-muted">(opsional)</small></label>
                        <input type="text" class="form-control form-control-sm" name="acs_url" id="rtAcs" placeholder="Contoh: http://192.168.88.2:7557">
                    </div>
                    <div class="form-group col-md-6 mb-2">
                        <label class="small font-weight-bold">Catatan / Alamat POP</label>
                        <input type="text" class="form-control form-control-sm" name="notes" id="rtNotes" placeholder="Opsional">
                    </div>
                </div>

                <div class="form-group mb-2">
                    <label class="small font-weight-bold">QRIS Statis Khusus Brand Ini <small class="text-muted">(opsional — kosongkan untuk pakai QRIS global)</small></label>
                    <textarea class="form-control form-control-sm" name="qris_static" id="rtQris" rows="2" placeholder="000201010211..."></textarea>
                </div>

                <div class="d-flex flex-wrap align-items-center justify-content-between mt-2" style="gap:10px;">
                    <div class="d-flex flex-wrap" style="gap:14px;">
                        <div class="custom-control custom-checkbox">
                            <input type="checkbox" class="custom-control-input" id="rtActive" name="is_active" value="1" checked>
                            <label class="custom-control-label small font-weight-bold" for="rtActive">Router Aktif</label>
                        </div>
                        <div class="custom-control custom-checkbox" id="rtSwitchWrap">
                            <input type="checkbox" class="custom-control-input" id="rtSwitchNow" name="switch_now" value="1" checked>
                            <label class="custom-control-label small font-weight-bold" for="rtSwitchNow">Langsung kelola router ini setelah disimpan</label>
                        </div>
                    </div>
                    <span id="rtTestMsg" class="small font-weight-bold"></span>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-sm btn-outline-info font-weight-bold mr-auto" onclick="testRouterForm(this)">🔌 Tes Koneksi MikroTik</button>
                <button type="button" class="btn btn-sm btn-light" data-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-sm btn-primary font-weight-bold">💾 Simpan Router</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL TAMBAH / EDIT ADMIN -->
<div class="modal fade" id="modalAdmin" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <form method="post" class="modal-content" style="border-radius:16px;overflow:hidden;">
            <div class="modal-header bg-dark text-white">
                <h6 class="modal-title font-weight-bold" id="admModalTitle">➕ Tambah Akun Admin</h6>
                <button type="button" class="close text-white" data-dismiss="modal"><span>&times;</span></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf" value="<?= rtEsc($csrfToken) ?>">
                <input type="hidden" name="action" value="save_admin">
                <input type="hidden" name="admin_id" id="admId" value="0">

                <div class="form-group mb-2">
                    <label class="small font-weight-bold">Username Login</label>
                    <input type="text" class="form-control form-control-sm" name="admin_username" id="admUser" required placeholder="Contoh: bejo / pnot">
                </div>
                <div class="form-group mb-2">
                    <label class="small font-weight-bold">Password <small class="text-muted" id="admPassHint">(min. 6 karakter)</small></label>
                    <input type="password" class="form-control form-control-sm" name="admin_password" id="admPass" placeholder="Password login admin">
                </div>
                <div class="form-group mb-2">
                    <label class="small font-weight-bold">No. WhatsApp <small class="text-muted">(opsional)</small></label>
                    <input type="text" class="form-control form-control-sm" name="admin_phone" id="admPhone" placeholder="08xxxxxxxxxx">
                </div>
                <div class="form-group mb-2">
                    <label class="small font-weight-bold">Level Akses</label>
                    <select class="form-control form-control-sm" name="admin_level" id="admLevel" onchange="toggleAdminRouterSelect()">
                        <option value="router">🛡️ Admin Khusus 1 Router / Brand</option>
                        <option value="super">👑 Super Admin (Akses Semua Router &amp; Admin)</option>
                    </select>
                </div>
                <div class="form-group mb-2" id="admRouterWrap">
                    <label class="small font-weight-bold">Router / Brand yang Dikelola</label>
                    <select class="form-control form-control-sm" name="admin_router_id" id="admRouterId">
                        <option value="0">-- Pilih Router / Brand --</option>
                        <?php foreach ($allRouters as $r): ?>
                            <option value="<?= (int) $r['id'] ?>">
                                <?= rtEsc(str_replace('@', '', (string) ($r['hotspot_dns'] ?: $r['name'])) . ' — ' . $r['host']) ?>
                            </option>
                        <?php endforeach; ?>
                    </select>
                </div>
                <div class="custom-control custom-switch mt-2">
                    <input type="checkbox" class="custom-control-input" id="admActive" name="admin_active" value="1" checked>
                    <label class="custom-control-label small font-weight-bold" for="admActive">Akun Aktif</label>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-sm btn-light" data-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-sm btn-primary font-weight-bold">💾 Simpan Admin</button>
            </div>
        </form>
    </div>
</div>

<script>
(function () {
    const CSRF = <?= json_encode($csrfToken) ?>;
    const API  = <?= json_encode(URL_ROUTERS) ?>;

    document.querySelectorAll('[data-mrtab]').forEach(btn => {
        btn.addEventListener('click', () => {
            const t = btn.dataset.mrtab;
            document.querySelectorAll('[data-mrtab]').forEach(b => b.classList.toggle('active', b === btn));
            document.querySelectorAll('.mr-pane').forEach(p => p.classList.toggle('active', p.id === 'mrtab-' + t));
        });
    });

    window.copyText = async function (txt, msg) {
        try {
            await navigator.clipboard.writeText(txt);
            if (window.Swal) Swal.fire({ toast: true, position: 'top-end', icon: 'success', title: msg || 'Link disalin!', showConfirmButton: false, timer: 2000 });
        } catch (e) { prompt('Salin link:', txt); }
    };

    window.openRouterModal = function () {
        document.getElementById('mrModalTitle').textContent = '➕ Tambah Router & Brand Wi-Fi Baru';
        ['rtId','rtBrand','rtName','rtSlug','rtHost','rtUser','rtPass','rtMtDns','rtQp','rtWa','rtAcs','rtNotes','rtQris'].forEach(id => {
            const el = document.getElementById(id); if (el) el.value = id === 'rtId' ? '0' : '';
        });
        document.getElementById('rtPort').value = '8728';
        document.getElementById('rtActive').checked = true;
        document.getElementById('rtSwitchWrap').style.display = '';
        document.getElementById('rtTestMsg').textContent = '';
        $('#modalRouter').modal('show');
    };

    window.editRouter = function (d) {
        document.getElementById('mrModalTitle').textContent = '✏️ Edit Router: ' + (d.name || '');
        document.getElementById('rtId').value      = String(d.id || 0);
        document.getElementById('rtBrand').value   = d.hotspot_dns || '';
        document.getElementById('rtName').value    = d.name || '';
        document.getElementById('rtSlug').value    = d.slug || '';
        document.getElementById('rtHost').value    = d.host || '';
        document.getElementById('rtPort').value    = String(d.port || 8728);
        document.getElementById('rtUser').value    = d.username || '';
        document.getElementById('rtPass').value    = '';
        document.getElementById('rtMtDns').value   = d.mt_dns || '';
        document.getElementById('rtQp').value      = d.queue_parent || '';
        document.getElementById('rtWa').value      = d.wa_admin || '';
        document.getElementById('rtAcs').value     = d.acs_url || '';
        document.getElementById('rtNotes').value   = d.notes || '';
        document.getElementById('rtQris').value    = d.qris_static || '';
        document.getElementById('rtActive').checked = !!d.is_active;
        document.getElementById('rtSwitchWrap').style.display = 'none';
        document.getElementById('rtTestMsg').textContent = '';
        $('#modalRouter').modal('show');
    };

    window.toggleAdminRouterSelect = function () {
        const isSuper = document.getElementById('admLevel').value === 'super';
        document.getElementById('admRouterWrap').style.display = isSuper ? 'none' : '';
    };

    window.openAdminModal = function () {
        document.getElementById('admModalTitle').textContent = '➕ Tambah Akun Admin Baru';
        document.getElementById('admId').value = '0';
        document.getElementById('admUser').value = '';
        document.getElementById('admPass').value = '';
        document.getElementById('admPass').required = true;
        document.getElementById('admPassHint').textContent = '(wajib, min. 6 karakter)';
        document.getElementById('admPhone').value = '';
        document.getElementById('admLevel').value = 'router';
        document.getElementById('admRouterId').value = '0';
        document.getElementById('admActive').checked = true;
        toggleAdminRouterSelect();
        $('#modalAdmin').modal('show');
    };

    window.editAdmin = function (a) {
        document.getElementById('admModalTitle').textContent = '✏️ Edit Admin: ' + (a.username || '');
        document.getElementById('admId').value = String(a.id || 0);
        document.getElementById('admUser').value = a.username || '';
        document.getElementById('admPass').value = '';
        document.getElementById('admPass').required = false;
        document.getElementById('admPassHint').textContent = '(kosongkan jika tidak ganti password)';
        document.getElementById('admPhone').value = a.phone || '';
        document.getElementById('admLevel').value = a.is_superadmin ? 'super' : 'router';
        document.getElementById('admRouterId').value = String(a.router_id || 0);
        document.getElementById('admActive').checked = !!a.is_active;
        toggleAdminRouterSelect();
        $('#modalAdmin').modal('show');
    };

    async function doTest(payload, btn, msgEl) {
        const old = btn ? btn.textContent : '';
        if (btn) { btn.disabled = true; btn.textContent = '⏳...'; }
        if (msgEl) { msgEl.style.color = '#64748b'; msgEl.textContent = 'Menguji koneksi MikroTik...'; }
        try {
            const fd = new FormData();
            fd.append('ajax', 'test_router');
            fd.append('csrf', CSRF);
            Object.entries(payload).forEach(([k, v]) => fd.append(k, String(v ?? '')));
            const res = await fetch(API, { method: 'POST', body: fd, cache: 'no-store' });
            const d   = await res.json();
            if (msgEl) {
                msgEl.style.color = d.ok ? '#16a34a' : '#dc2626';
                msgEl.textContent = (d.ok ? '✅ ' : '❌ ') + (d.message || '');
            }
            if (window.Swal) {
                Swal.fire({ toast: true, position: 'top-end', icon: d.ok ? 'success' : 'error', title: d.message || '', showConfirmButton: false, timer: 3200 });
            }
        } catch (e) {
            if (msgEl) { msgEl.style.color = '#dc2626'; msgEl.textContent = '❌ Gagal tes koneksi.'; }
        } finally {
            if (btn) { btn.disabled = false; btn.textContent = old; }
        }
    }

    window.testRouterConn = function (rid, btn) { doTest({ router_id: rid }, btn, null); };
    window.testRouterForm = function (btn) {
        doTest({
            router_id: document.getElementById('rtId').value,
            host:      document.getElementById('rtHost').value,
            port:      document.getElementById('rtPort').value,
            username:  document.getElementById('rtUser').value,
            password:  document.getElementById('rtPass').value
        }, btn, document.getElementById('rtTestMsg'));
    };
})();
</script>

<?php include __DIR__ . '/../../../partials/user_login_modal.php'; ?>
</div><!-- /#main-content -->
</body>
</html>
