<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';
require_once __DIR__ . '/mikrotik_helper.php';

session_ensure();

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ' . URL_LOGIN);
    exit;
}

$baseUrl      = defined('BASE_URL') ? rtrim(BASE_URL, '/') : '';
$username     = htmlspecialchars((string) ($_SESSION['username'] ?? 'admin'), ENT_QUOTES, 'UTF-8');
$isSuperAdmin = function_exists('routerIsCurrentUserSuperAdmin') ? routerIsCurrentUserSuperAdmin() : false;

$data = [
    'mt'        => [],
    'tele'      => [],
    'notif'     => ['wa_admin' => '', 'admin_email' => ''],
    'adminname' => $_SESSION['username'] ?? '',
    'device_id' => 0,
    'slug'      => '',
];

$regWelcome = null;
if (!empty($_GET['welcome']) && !empty($_SESSION['reg_welcome']) && is_array($_SESSION['reg_welcome'])) {
    $regWelcome = $_SESSION['reg_welcome'];
    unset($_SESSION['reg_welcome']);
}

try {
    $pdo = db();
    if (function_exists('routerEnsureSchema')) {
        routerEnsureSchema($pdo);
    }

    $activeRid = defined('ROUTER_ID') ? (int) ROUTER_ID : 0;
    if ($activeRid > 0) {
        $st = $pdo->prepare('SELECT * FROM mikrotik_devices WHERE id = ? LIMIT 1');
        $st->execute([$activeRid]);
    } else {
        $st = $pdo->query('SELECT * FROM mikrotik_devices WHERE is_active = 1 ORDER BY id ASC LIMIT 1');
    }
    if ($mt = $st->fetch(PDO::FETCH_ASSOC)) {
        $data['device_id'] = (int) $mt['id'];
        $data['slug']      = (string) ($mt['slug'] ?? '');
        $data['mt'] = [
            'mtip'   => $mt['host']        ?? '',
            'mtport' => $mt['port']        ?? 8728,
            'mtuser' => $mt['username']    ?? '',
            'mtpass' => $mt['password']    ?? '',
            'dns'    => $mt['hotspot_dns'] ?? '',
            'mtdns'  => $mt['mt_dns']      ?? '',
            'acsurl' => $mt['acs_url']     ?? '',
        ];
        $data['notif'] = [
            'wa_admin'    => (string) ($mt['wa_admin'] ?? ''),
            'admin_email' => (string) ($mt['admin_email'] ?? ''),
        ];
    }

    $settings = [];
    foreach ($pdo->query('SELECT key, value FROM app_settings')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $settings[$row['key']] = $row['value'];
    }
    $tgConf = tg_load_config($pdo, (int) $data['device_id']);
    $data['tele'] = [
        'teletoken'   => $tgConf['token'],
        'chatid'      => $tgConf['chat_id'],
        'api_url'     => $tgConf['api_url'],
        'bot_mode'    => $settings['telegram_bot_mode'] ?? 'webhook',
        'webhook_url' => $settings['telegram_webhook_url'] ?? ('https://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . URL_BOT_WEBHOOK),
    ];
    $data['acsurl_fallback'] = $settings['acs_url'] ?? '';

    $st = $pdo->prepare("SELECT username, phone, email FROM users WHERE username = ? AND role = 'admin' LIMIT 1");
    $st->execute([$_SESSION['username']]);
    if ($u = $st->fetch(PDO::FETCH_ASSOC)) {
        $data['adminname'] = $u['username'];
        if ($data['notif']['wa_admin'] === '' && !empty($u['phone'])) {
            $data['notif']['wa_admin'] = (string) $u['phone'];
        }
        if ($data['notif']['admin_email'] === '' && !empty($u['email'])) {
            $data['notif']['admin_email'] = (string) $u['email'];
        }
    }
} catch (Throwable $e) {
    error_log('settings load error: ' . $e->getMessage());
}

function esc($v): string
{
    return htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
}

$mt       = $data['mt'];
$tele     = $data['tele'];
$notif    = $data['notif'];
$acsValue = $mt['acsurl'] ?? ($data['acsurl_fallback'] ?? '');
$deviceId = (int) $data['device_id'];

$scheme     = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') ? 'https' : 'http';
$rootOrigin = $scheme . '://' . ($_SERVER['HTTP_HOST'] ?? 'localhost') . (defined('ROOT_URL') ? ROOT_URL : '');
$slugUse    = trim($data['slug']) !== '' ? $data['slug'] : ('router-' . max(1, $deviceId));
$qsSlug     = '?r=' . rawurlencode($slugUse);
$portalUrl  = $rootOrigin . '/Tagihan/index.php' . $qsSlug;
$loginUrl   = $rootOrigin . '/hotspot/login.php' . $qsSlug;
$loginDl    = $loginUrl . '&dl=1';
$bundleDl   = $rootOrigin . '/hotspot/bundle.php' . $qsSlug;
$errorUrl   = $rootOrigin . '/error.php' . $qsSlug;
$errorDl    = $errorUrl . '&dl=1';
$brandTitle = str_replace('@', '', (string) (($mt['dns'] ?? '') !== '' ? $mt['dns'] : 'DOiTWiFi'));
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title><?= esc($brandTitle) ?> — Pengaturan</title>
    <link rel="stylesheet" href="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <link rel="stylesheet" href="<?= esc(backend_asset('css/themes.css')) ?>">
    <link rel="stylesheet" href="<?= esc(backend_asset('css/admin-settings.css')) ?>">
    <script src="<?= esc(backend_asset('js/theme.js')) ?>"></script>
</head>
<body>

<div class="app">
    <main class="main">
        <header class="topbar">
            <div class="topbar-left">
                <h2>⚙️ Pengaturan · <?= esc($brandTitle) ?></h2>
            </div>
            <div class="right">
                <span class="status-pill" id="conn-status">
                    <span class="status-dot" id="conn-dot"></span>
                    <span id="conn-text">Menghubungkan...</span>
                </span>
                <span class="status-pill">🕒 <span id="clock">--:--:--</span></span>
                <span class="status-pill">👤 <?= $username ?></span>
                <div data-theme-mount></div>
            </div>
        </header>

        <div class="content">
            <?php if (is_array($regWelcome)):
                $nRes = is_array($regWelcome['notif'] ?? null) ? $regWelcome['notif'] : [];
            ?>
            <div class="alert alert-success shadow-sm mb-0" style="border-radius:12px;border-left:4px solid #16a34a;">
                <div class="font-weight-bold mb-1">🎉 Pendaftaran Berhasil — Selamat Datang, <?= esc($regWelcome['brand'] ?? '') ?>!</div>
                <div style="font-size:13px;">
                    Aktivasi QRIS <b><?= esc($regWelcome['paid_rp'] ?? '') ?> (LUNAS)</b>. Lengkapi <b>IP MikroTik (Lokal / Publik / VPN)</b> &amp; User/Password API di bawah lalu klik <b>Simpan Konfigurasi</b>.
                </div>
                <div class="mt-2 d-flex flex-wrap" style="gap:6px;font-size:12px;">
                    <span class="badge <?= !empty($nRes['telegram']['sent']) ? 'badge-success' : 'badge-secondary' ?>">✈️ Telegram: <?= !empty($nRes['telegram']['sent']) ? 'Terkirim' : esc($nRes['telegram']['msg'] ?? 'Belum diisi') ?></span>
                    <?php if (!empty($nRes['wa_bot']['sent'])): ?>
                    <span class="badge badge-success">💬 WA: Terkirim</span>
                    <?php endif; ?>
                    <span class="badge <?= !empty($nRes['email']['sent']) ? 'badge-success' : 'badge-secondary' ?>">📧 Email: <?= !empty($nRes['email']['sent']) ? 'Terkirim' : esc($nRes['email']['msg'] ?? 'Opsional') ?></span>
                </div>
            </div>
            <?php endif; ?>

            <section class="grid-settings">
                <div>
                    <div class="panel mb-3">
                        <div class="panel-head"><span>🛰️ Konfigurasi MikroTik</span></div>
                        <div class="panel-body">
                            <form id="formMikrotik" data-id="<?= $deviceId ?>">
                                <input type="hidden" name="id" value="<?= $deviceId ?>">

                                <div class="form-group">
                                    <label class="d-flex align-items-center justify-content-between">
                                        <span><i class="fas fa-network-wired"></i> IP Address / Host (Lokal / Publik / VPN)</span>
                                        <span id="ipScopeBadge" class="badge badge-secondary" style="font-size:10.5px;">-</span>
                                    </label>
                                    <input type="text" id="ipmik" name="host" class="form-control"
                                           value="<?= esc($mt['mtip'] ?? '') ?>" placeholder="192.168.88.1 / 103.x.x.x / vpn.domain.com">
                                    <small class="muted">Bisa pakai <b>IP Lokal</b>, <b>IP Publik</b>, maupun <b>Domain/VPN DDNS</b>.</small>
                                </div>

                                <div class="row">
                                    <div class="col-md-6">
                                        <div class="form-group">
                                            <label><i class="fas fa-plug"></i> Port API</label>
                                            <input type="number" name="port" class="form-control"
                                                   value="<?= esc($mt['mtport'] ?? 8728) ?>" placeholder="8728">
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="form-group">
                                            <label><i class="fas fa-user"></i> API Username</label>
                                            <input type="text" name="username" class="form-control"
                                                   value="<?= esc($mt['mtuser'] ?? '') ?>" placeholder="admin">
                                        </div>
                                    </div>
                                </div>

                                <div class="form-group">
                                    <label><i class="fas fa-lock"></i> API Password</label>
                                    <div class="input-group">
                                        <input type="password" id="passmik" name="password" class="form-control"
                                               value="<?= esc($mt['mtpass'] ?? '') ?>" autocomplete="off">
                                        <div class="input-group-append">
                                            <button type="button" class="input-group-text" onclick="togglePass()"><i class="fas fa-eye"></i></button>
                                        </div>
                                    </div>
                                </div>

                                <hr>

                                <div class="row">
                                    <div class="col-6">
                                        <div class="form-group">
                                            <label><i class="fas fa-globe"></i> Brand / DNS Hotspot</label>
                                            <input type="text" name="hotspot_dns" class="form-control"
                                                   value="<?= esc($mt['dns'] ?? '') ?>" placeholder="DOiT@WiFi">
                                        </div>
                                    </div>
                                    <div class="col-6">
                                        <div class="form-group">
                                            <label><i class="fas fa-microchip"></i> MT DNS</label>
                                            <input type="text" name="mt_dns" class="form-control"
                                                   value="<?= esc($mt['mtdns'] ?? '') ?>" placeholder="hotspot.local">
                                        </div>
                                    </div>
                                </div>

                                <div class="form-group">
                                    <label><i class="fas fa-link"></i> GenieACS URL</label>
                                    <input type="text" name="acs_url" class="form-control"
                                           value="<?= esc($acsValue) ?>" placeholder="http://10.10.10.1:7547">
                                </div>

                                <button type="submit" class="btn btn-green btn-block">
                                    <i class="fas fa-save"></i> Simpan Konfigurasi
                                </button>
                            </form>

                            <div class="row no-gutters mt-2">
                                <div class="col-6 pr-1">
                                    <button type="button" id="pingBtn" class="btn btn-blue btn-sm btn-block">
                                        <i class="fas fa-broadcast-tower"></i> Uji Ping
                                    </button>
                                </div>
                                <div class="col-6 pl-1">
                                    <button type="button" id="testKirimBtn" class="btn btn-yellow btn-sm btn-block">
                                        <i class="fas fa-paper-plane"></i> Test API
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="panel">
                        <div class="panel-head">
                            <span>🔗 Link Layanan Router (Tagihan, Hotspot &amp; Error)</span>
                            <?php if ($isSuperAdmin): ?>
                                <a href="<?= esc(URL_ROUTERS) ?>" class="btn btn-xs btn-outline-primary py-0 px-2" style="font-size:11px;font-weight:700;">🌐 Kelola Multi-Router</a>
                            <?php endif; ?>
                        </div>
                        <div class="panel-body">
                            <div class="rt-link-row">
                                <code title="<?= esc($portalUrl) ?>">🧾 <?= esc($portalUrl) ?></code>
                                <div class="rt-link-acts">
                                    <button type="button" class="btn btn-xs btn-blue py-0 px-2" style="font-size:11px;" onclick="copyLinkText('<?= esc($portalUrl) ?>','Link Tagihan disalin!')">Salin</button>
                                    <a class="btn btn-xs btn-outline-primary py-0 px-2" style="font-size:11px;font-weight:700;" href="<?= esc($portalUrl) ?>" target="_blank" rel="noopener">↗</a>
                                </div>
                            </div>
                            <div class="rt-link-row">
                                <code title="<?= esc($loginUrl) ?>">📶 <?= esc($loginUrl) ?></code>
                                <div class="rt-link-acts">
                                    <button type="button" class="btn btn-xs btn-green py-0 px-2" style="font-size:11px;" onclick="copyLinkText('<?= esc($loginUrl) ?>','Link Hotspot disalin!')">Salin</button>
                                    <a class="btn btn-xs btn-outline-success py-0 px-2" style="font-size:11px;font-weight:700;" href="<?= esc($loginDl) ?>">⬇️ login.html</a>
                                    <a class="btn btn-xs btn-outline-primary py-0 px-2" style="font-size:11px;font-weight:700;" href="<?= esc($bundleDl) ?>">📦 ZIP</a>
                                </div>
                            </div>
                            <div class="rt-link-row">
                                <code title="<?= esc($errorUrl) ?>">🛡️ <?= esc($errorUrl) ?></code>
                                <div class="rt-link-acts">
                                    <button type="button" class="btn btn-xs btn-yellow py-0 px-2" style="font-size:11px;" onclick="copyLinkText('<?= esc($errorUrl) ?>','Link Error Proxy disalin!')">Salin</button>
                                    <a class="btn btn-xs btn-outline-secondary py-0 px-2" style="font-size:11px;font-weight:700;" href="<?= esc($errorDl) ?>">⬇️ error.html</a>
                                </div>
                            </div>
                        </div>
                    </div>
                </div>

                <div>
                    <div class="panel mb-3">
                        <div class="panel-head"><span>🛡️ Akun &amp; Kontak Admin</span></div>
                        <div class="panel-body">
                            <form id="formAdmin" method="post">
                                <div class="row">
                                    <div class="col-md-6">
                                        <div class="form-group">
                                            <label>Username</label>
                                            <input type="text" name="adminname" class="form-control" value="<?= esc($data['adminname']) ?>">
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="form-group">
                                            <label>Password Baru</label>
                                            <input type="password" name="adminpass" class="form-control" placeholder="Kosongkan jika tetap" autocomplete="new-password">
                                        </div>
                                    </div>
                                </div>
                                <button type="submit" class="btn btn-yellow btn-sm btn-block">
                                    <i class="fas fa-user-edit"></i> Update Login Admin
                                </button>
                            </form>

                            <hr class="my-3">

                            <form id="formNotifChannel" method="post">
                                <div class="row">
                                    <div class="col-md-6">
                                        <div class="form-group">
                                            <label>No. WhatsApp Admin</label>
                                            <input type="text" id="notifWa" name="wa_admin" class="form-control" placeholder="0812xxxxxxxx" value="<?= esc($notif['wa_admin'] ?? '') ?>">
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="form-group">
                                            <label>Email Notifikasi</label>
                                            <input type="email" id="notifEmail" name="admin_email" class="form-control" placeholder="nama@email.com" value="<?= esc($notif['admin_email'] ?? '') ?>">
                                        </div>
                                    </div>
                                </div>
                                <div class="row no-gutters">
                                    <div class="col-6 pr-1">
                                        <button type="submit" class="btn btn-green btn-sm btn-block"><i class="fas fa-save"></i> Simpan Kontak</button>
                                    </div>
                                    <div class="col-6 pl-1">
                                        <button type="button" onclick="testEmailNotif()" class="btn btn-blue btn-sm btn-block">📧 Test Email</button>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div>

                    <div class="panel">
                        <div class="panel-head">
                            <span>✈️ Notifikasi &amp; Bot Telegram</span>
                            <span class="badge badge-info" id="botModeBadge"><?= ($tele['bot_mode'] ?? 'webhook') === 'polling' ? 'Long-Polling' : 'Webhook' ?></span>
                        </div>
                        <div class="panel-body">
                            <form id="formTelegram" method="post">
                                <div class="form-group">
                                    <label>Bot Token</label>
                                    <input type="text" id="teletoken" name="teletoken" class="form-control" placeholder="123456:ABC-DEF..." value="<?= esc($tele['teletoken'] ?? '') ?>">
                                </div>
                                <div class="form-group">
                                    <label>Chat ID</label>
                                    <input type="text" id="telechatid" name="chat_id" class="form-control" placeholder="123456789 / -100..." value="<?= esc($tele['chatid'] ?? '') ?>">
                                </div>
                                <div class="form-group">
                                    <label>API Base URL (opsional)</label>
                                    <input type="text" id="teleapiurl" name="telegram_api_url" class="form-control" placeholder="https://api.telegram.org" value="<?= esc($tele['api_url'] ?? 'https://api.telegram.org') ?>">
                                </div>
                                <div class="row no-gutters">
                                    <div class="col-6 pr-1">
                                        <button type="submit" class="btn btn-green btn-sm btn-block"><i class="fas fa-save"></i> Simpan</button>
                                    </div>
                                    <div class="col-6 pl-1">
                                        <button type="button" onclick="testTelegram()" class="btn btn-yellow btn-sm btn-block"><i class="fas fa-paper-plane"></i> Test Telegram</button>
                                    </div>
                                </div>
                            </form>

                            <hr class="my-3">
                            <div class="form-group mb-2">
                                <label><i class="fas fa-robot"></i> Webhook HTTPS</label>
                                <input type="text" id="botWebhookUrl" class="form-control" value="<?= esc($tele['webhook_url'] ?? '') ?>">
                            </div>
                            <div class="row no-gutters">
                                <div class="col-4 pr-1"><button type="button" onclick="setBotWebhook()" class="btn btn-blue btn-sm btn-block">🌐 Webhook</button></div>
                                <div class="col-4 px-1"><button type="button" onclick="disableBotWebhook()" class="btn btn-yellow btn-sm btn-block">🔄 Polling</button></div>
                                <div class="col-4 pl-1"><button type="button" onclick="checkBotStatus()" class="btn btn-green btn-sm btn-block">📡 Status</button></div>
                            </div>
                        </div>
                    </div>
                </div>
            </section>
        </div>

        <div class="footer-bar">
            <button type="button" onclick="goHome()" class="btn btn-red btn-block py-2">
                <i class="fas fa-rocket"></i> Masuk ke Dashboard
            </button>
        </div>
    </main>
</div>

<script src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/bootstrap@4.6.2/dist/js/bootstrap.bundle.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/sweetalert2@11"></script>
<script>
window.ADMIN_SETTINGS_CFG = <?= json_encode([
    'apiMt'   => URL_API_MIKROTIK,
    'apiUrl'  => $baseUrl . '/api',
    'homeUrl' => URL_HOME,
], JSON_UNESCAPED_SLASHES) ?>;
</script>
<script src="<?= esc(backend_asset('js/admin-settings.js')) ?>"></script>
</body>
</html>
