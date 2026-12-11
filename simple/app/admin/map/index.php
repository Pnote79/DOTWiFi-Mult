<?php
/**
 * ==========================================================================
 * index.php — Peta Jaringan Interaktif (Server, ODC, ODP, Tiang, AP, Pelanggan & Jalur)
 * Path      : simple/app/admin/map/index.php (Route: /simple/admin/map)
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';
require_once __DIR__ . '/../../../../db/netmap.php';

session_ensure();

if (($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ' . URL_LOGIN);
    exit;
}

if (empty($_SESSION['teknisi_csrf'])) {
    $_SESSION['teknisi_csrf'] = bin2hex(random_bytes(24));
}
$mapCsrf = (string) $_SESSION['teknisi_csrf'];

$pageTitle = 'Peta Jaringan & ODP';
$pageCss   = ['css/netmap.css'];

require_once __DIR__ . '/../../../partials/layout.php';
?>
<link rel="stylesheet" href="https://unpkg.com/leaflet@1.9.4/dist/leaflet.css" crossorigin="">

<?php
$activeBrand = str_replace('@', '', (string) (defined('HOTSPOT_DNS') && HOTSPOT_DNS !== '' ? HOTSPOT_DNS : (defined('ROUTER_NAME') ? ROUTER_NAME : 'Router Utama')));
$activeHost  = defined('ROUTER_HOST') ? (string) ROUTER_HOST : '';
?>
<div class="container-fluid py-3">
    <div class="d-flex flex-wrap align-items-center justify-content-between mb-3" style="gap:10px;">
        <div>
            <h4 class="mb-0 font-weight-bold d-flex flex-wrap align-items-center" style="gap:8px;">
                <span>🗺️ Peta Jaringan, ODP &amp; Pelanggan</span>
                <span class="badge badge-primary" style="font-size:12px;padding:5px 10px;">📡 <?= htmlspecialchars($activeBrand, ENT_QUOTES, 'UTF-8') ?><?= $activeHost !== '' ? ' · ' . htmlspecialchars($activeHost, ENT_QUOTES, 'UTF-8') : '' ?></span>
            </h4>
            <small class="text-muted">Peta titik Server/OLT, ODC, ODP, Tiang, AP, Pelanggan &amp; jalur kabel terpisah khusus untuk router aktif ini.</small>
        </div>
        <div class="d-flex flex-wrap" style="gap:8px;">
            <a href="<?= htmlspecialchars(URL_ADMIN_TEKNISI, ENT_QUOTES, 'UTF-8') ?>" class="btn btn-sm btn-outline-primary font-weight-bold">🛠️ Kelola Teknisi</a>
            <a href="<?= htmlspecialchars(URL_TEKNISI, ENT_QUOTES, 'UTF-8') ?>" class="btn btn-sm btn-primary font-weight-bold">👷 Buka Dashboard Teknisi</a>
        </div>
    </div>

    <div id="adminNetMapRoot"></div>
</div>

<script src="https://unpkg.com/leaflet@1.9.4/dist/leaflet.js" crossorigin=""></script>
<script src="<?= htmlspecialchars(backend_asset('js/netmap.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
<script>
document.addEventListener('DOMContentLoaded', function () {
    window.ADMIN_MAP = window.DoitNetMap.init({
        container: '#adminNetMapRoot',
        apiUrl: <?= json_encode(URL_API_MAP, JSON_UNESCAPED_SLASHES) ?>,
        csrf: <?= json_encode($mapCsrf) ?>
    });
});
</script>

</div><!-- /#main-content -->
</body>
</html>
