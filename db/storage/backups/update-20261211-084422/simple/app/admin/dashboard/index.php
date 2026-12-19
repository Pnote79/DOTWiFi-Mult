<?php
/**
 * =========================================================
 * Nama File    : settings.php (Admin Settings - Tema Warna Dasar)
 * Project      : KWHotspot - doitwifi support Gemini GPT
 * Deskripsi    : Pengaturan MikroTik, akun admin, dan Telegram.
 *                Palet: merah, kuning, hijau, biru, hitam, putih.
 * =========================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '1');

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';
require_once __DIR__ . '/mikrotik_helper.php';

session_ensure();

/* ---------- GUARD LOGIN ---------- */
if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ' . URL_LOGIN);
    exit;
}

$baseUrl  = defined('BASE_URL') ? rtrim(BASE_URL, '/') : '';
$username = htmlspecialchars((string)($_SESSION['username'] ?? 'admin'), ENT_QUOTES, 'UTF-8');

/* ---------- AMBIL DATA ---------- */
$data = [
    'mt'        => [],
    'tele'      => [],
    'notif'     => ['wa_admin' => '', 'admin_email' => '', 'wa_bot_url' => '', 'wa_bot_token' => ''],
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
        $data['device_id'] = (int)$mt['id'];
        $data['slug']      = (string)($mt['slug'] ?? '');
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
            'wa_admin'     => (string)($mt['wa_admin'] ?? ''),
            'admin_email'  => (string)($mt['admin_email'] ?? ''),
            'wa_bot_url'   => (string)($mt['wa_bot_url'] ?? ''),
            'wa_bot_token' => (string)($mt['wa_bot_token'] ?? ''),
        ];
    }

    $settings = [];
    foreach ($pdo->query('SELECT key, value FROM app_settings')->fetchAll(PDO::FETCH_ASSOC) as $row) {
        $settings[$row['key']] = $row['value'];
    }
    if ($data['notif']['wa_bot_url'] === '' && !empty($settings['wa_bot_url'])) {
        $data['notif']['wa_bot_url'] = (string) $settings['wa_bot_url'];
    }
    if ($data['notif']['wa_bot_token'] === '' && !empty($settings['wa_bot_token'])) {
        $data['notif']['wa_bot_token'] = (string) $settings['wa_bot_token'];
    }
    $tgConf = tg_load_config($pdo, (int) $data['device_id']);
    $data['tele'] = [
        'teletoken'   => $tgConf['token'],
        'chatid'      => $tgConf['chat_id'],
        'api_url'     => $tgConf['api_url'],
        'bot_mode'    => $settings['telegram_bot_mode'] ?? 'webhook',
        'webhook_url' => $settings['telegram_webhook_url'] ?? ('https://' . ($_SERVER['HTTP_HOST'] ?? 'api.kwhotspot.online') . URL_BOT_WEBHOOK),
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
    return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
}

$mt       = $data['mt'];
$tele     = $data['tele'];
$notif    = $data['notif'];
$acsValue = $mt['acsurl'] ?? ($data['acsurl_fallback'] ?? '');
$deviceId = (int)$data['device_id'];
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <title>KWHotspot - Pengaturan</title>

    <link rel="stylesheet" href="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/css/bootstrap.min.css">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/5.15.4/css/all.min.css">
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:wght@600;800&family=Poppins:wght@400;500;600&display=swap" rel="stylesheet">

    <link rel="stylesheet" href="<?= esc(backend_asset('css/admin-settings.css')) ?>">
</head>
<body>

<div class="app">
    <div class="sidebar-backdrop" id="backdrop" onclick="closeSidebar()"></div>

    <main class="main">
        <header class="topbar">
            <div class="topbar-left">
                <button class="hamburger" onclick="openSidebar()" aria-label="Menu">☰</button>
                <h2>Pengaturan</h2>
            </div>
            <div class="right">
                <span class="status-pill" id="conn-status">
                    <span class="status-dot" id="conn-dot"></span>
                    <span id="conn-text">Menghubungkan...</span>
                </span>
                <span class="status-pill">🕒 <span id="clock">--:--:--</span></span>
                <span class="status-pill">👤 <?= $username ?></span>
                <button onclick="toggleTheme()" class="btn-walet">🌗 Mode</button>
            </div>
        </header>

        <div class="content">
            <?php if (is_array($regWelcome)):
                $nRes = is_array($regWelcome['notif'] ?? null) ? $regWelcome['notif'] : [];
            ?>
            <div class="alert alert-success shadow-sm mb-3" style="border-radius:14px;border-left:5px solid #16a34a;">
                <div class="d-flex flex-wrap align-items-center justify-content-between" style="gap:8px;">
                    <div>
                        <h6 class="mb-1 font-weight-bold">🎉 Registrasi Berhasil — Selamat Datang, <?= esc($regWelcome['brand'] ?? '') ?>!</h6>
                        <div style="font-size:13px;">
                            Aktivasi QRIS <b><?= esc($regWelcome['paid_rp'] ?? '') ?> (LUNAS)</b>. Silakan lengkapi <b>IP MikroTik (bisa IP Lokal maupun IP Publik/VPN)</b> &amp; User/Password API di bawah ini, lalu klik <b>Simpan Konfigurasi</b>.
                        </div>
                        <div class="mt-2 d-flex flex-wrap" style="gap:6px;font-size:12px;">
                            <span class="badge <?= !empty($nRes['telegram']['sent']) ? 'badge-success' : 'badge-secondary' ?>">✈️ Telegram: <?= !empty($nRes['telegram']['sent']) ? 'Terkirim' : esc($nRes['telegram']['msg'] ?? 'Belum diisi') ?></span>
                            <span class="badge <?= !empty($nRes['wa_bot']['sent']) ? 'badge-success' : 'badge-secondary' ?>">💬 WA Bot: <?= !empty($nRes['wa_bot']['sent']) ? 'Terkirim' : esc($nRes['wa_bot']['msg'] ?? 'Opsional') ?></span>
                            <span class="badge <?= !empty($nRes['email']['sent']) ? 'badge-success' : 'badge-secondary' ?>">📧 Email: <?= !empty($nRes['email']['sent']) ? 'Terkirim' : esc($nRes['email']['msg'] ?? 'Opsional') ?></span>
                        </div>
                    </div>
                </div>
            </div>
            <?php endif; ?>

            <section class="grid-settings">

                <!-- ===== KONFIGURASI MIKROTIK ===== -->
                <div class="panel">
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
                                <small class="muted">Mendukung <b>IP Lokal</b> (<code>192.168.x.x</code>, <code>10.x.x.x</code>, <code>172.16.x.x</code>), <b>IP Publik</b>, maupun <b>Domain/VPN DDNS</b>.</small>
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
                                        <button type="button" class="input-group-text" onclick="togglePass()">
                                            <i class="fas fa-eye"></i>
                                        </button>
                                    </div>
                                </div>
                            </div>

                            <hr>

                            <div class="row">
                                <div class="col-6">
                                    <div class="form-group">
                                        <label><i class="fas fa-globe"></i> DNS Hotspot</label>
                                        <input type="text" name="hotspot_dns" class="form-control"
                                               value="<?= esc($mt['dns'] ?? '') ?>" placeholder="hotspot.net">
                                    </div>
                                </div>
                                <div class="col-6">
                                    <div class="form-group">
                                        <label><i class="fas fa-microchip"></i> MT DNS</label>
                                        <input type="text" name="mt_dns" class="form-control"
                                               value="<?= esc($mt['mtdns'] ?? '') ?>" placeholder="1.1.1.1">
                                    </div>
                                </div>
                            </div>

                            <div class="form-group">
                                <label><i class="fas fa-link"></i> GenieACS URL</label>
                                <input type="text" name="acs_url" class="form-control"
                                       value="<?= esc($acsValue) ?>" placeholder="http://10.10.10.1:7547">
                                <small class="muted">Endpoint untuk provisioning CPE.</small>
                            </div>

                            <div class="btn-stack">
                                <button type="submit" class="btn btn-green btn-block">
                                    <i class="fas fa-save"></i> Simpan Konfigurasi
                                </button>
                            </div>
                        </form>

                        <div class="btn-stack mt-2">
                            <button type="button" id="pingBtn" class="btn btn-blue btn-block">
                                <i class="fas fa-broadcast-tower"></i> Uji Ping
                            </button>
                            <button type="button" id="testKirimBtn" class="btn btn-yellow btn-block">
                                <i class="fas fa-paper-plane"></i> Test Kirim (API)
                            </button>
                        </div>
                    </div>
                </div>

                <!-- ===== ADMIN & TELEGRAM ===== -->
                <div>
                    <div class="panel mb-3">
                        <div class="panel-head"><span>🛡️ Login Admin Panel</span></div>
                        <div class="panel-body">
                            <form id="formAdmin" method="post">
                                <div class="form-group">
                                    <label>Username Baru</label>
                                    <input type="text" name="adminname" class="form-control"
                                           value="<?= esc($data['adminname']) ?>">
                                </div>
                                <div class="form-group">
                                    <label>Password Baru</label>
                                    <input type="password" name="adminpass" class="form-control"
                                           placeholder="Kosongkan jika tidak ganti" autocomplete="new-password">
                                </div>
                                <button type="submit" class="btn btn-yellow btn-block">
                                    <i class="fas fa-user-edit"></i> Update Akun
                                </button>
                            </form>
                        </div>
                    </div>

                    <div class="panel">
                        <div class="panel-head">
                            <span>✈️ Notifikasi &amp; Bot Telegram</span>
                            <span class="badge badge-info" id="botModeBadge"><?= ($tele['bot_mode'] ?? 'webhook') === 'polling' ? 'Mode: Long-Polling' : 'Mode: Webhook' ?></span>
                        </div>
                        <div class="panel-body">
                            <form id="formTelegram" method="post">
                                <div class="form-group">
                                    <label>Bot Token</label>
                                    <input type="text" id="teletoken" name="teletoken" class="form-control"
                                           placeholder="123456:ABC-DEF..." value="<?= esc($tele['teletoken'] ?? '') ?>">
                                </div>
                                <div class="form-group">
                                    <label>Chat ID</label>
                                    <input type="text" id="telechatid" name="chat_id" class="form-control"
                                           placeholder="-1001234567" value="<?= esc($tele['chatid'] ?? '') ?>">
                                </div>
                                <div class="form-group">
                                    <label>API Base URL (opsional)</label>
                                    <input type="text" id="teleapiurl" name="telegram_api_url" class="form-control"
                                           placeholder="https://api.telegram.org" value="<?= esc($tele['api_url'] ?? 'https://api.telegram.org') ?>">
                                    <small class="muted">Biarkan default https://api.telegram.org, atau isi URL relay sendiri bila ISP lokal memblokir api.telegram.org.</small>
                                </div>
                                <div class="row no-gutters">
                                    <div class="col-6 pr-1">
                                        <button type="submit" class="btn btn-green btn-block">
                                            <i class="fas fa-save"></i> Simpan
                                        </button>
                                    </div>
                                    <div class="col-6 pl-1">
                                        <button type="button" onclick="testTelegram()" class="btn btn-yellow btn-block">
                                            <i class="fas fa-paper-plane"></i> Test Telegram
                                        </button>
                                    </div>
                                </div>
                            </form>

                            <hr class="my-3">
                            <div class="form-group mb-2">
                                <label><i class="fas fa-robot"></i> Mode Bot (Webhook HTTPS / Long-Polling CLI)</label>
                                <input type="text" id="botWebhookUrl" class="form-control"
                                       value="<?= esc($tele['webhook_url'] ?? '') ?>"
                                       placeholder="https://api.kwhotspot.online/simple/bot/webhook">
                                <small class="muted">Webhook otomatis memakai <code>X-Telegram-Bot-Api-Secret-Token</code> &amp; database SQLite. Untuk Long-Polling jalankan: <code>php simple/app/admin/bot/botpoll.php</code></small>
                            </div>
                            <div class="row no-gutters">
                                <div class="col-4 pr-1">
                                    <button type="button" onclick="setBotWebhook()" class="btn btn-blue btn-sm btn-block" title="Aktifkan Webhook HTTPS">
                                        🌐 Webhook
                                    </button>
                                </div>
                                <div class="col-4 px-1">
                                    <button type="button" onclick="disableBotWebhook()" class="btn btn-yellow btn-sm btn-block" title="Hapus Webhook untuk mode Long-Polling">
                                        🔄 Polling
                                    </button>
                                </div>
                                <div class="col-4 pl-1">
                                    <button type="button" onclick="checkBotStatus()" class="btn btn-green btn-sm btn-block" title="Cek status Webhook &amp; Bot di Telegram">
                                        📡 Status
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="panel mt-3">
                        <div class="panel-head"><span>💬 WhatsApp Bot &amp; Email Notifikasi</span></div>
                        <div class="panel-body">
                            <form id="formNotifChannel" method="post">
                                <div class="row">
                                    <div class="col-md-6">
                                        <div class="form-group">
                                            <label>No. WhatsApp Admin</label>
                                            <input type="text" id="notifWa" name="wa_admin" class="form-control"
                                                   placeholder="0812xxxxxxxx" value="<?= esc($notif['wa_admin'] ?? '') ?>">
                                        </div>
                                    </div>
                                    <div class="col-md-6">
                                        <div class="form-group">
                                            <label>Email Admin</label>
                                            <input type="email" id="notifEmail" name="admin_email" class="form-control"
                                                   placeholder="nama@email.com" value="<?= esc($notif['admin_email'] ?? '') ?>">
                                        </div>
                                    </div>
                                </div>
                                <div class="form-group">
                                    <label>Endpoint URL WA Bot <small class="muted">(Fonnte / Wablas / Webhook)</small></label>
                                    <input type="url" id="notifWaUrl" name="wa_bot_url" class="form-control"
                                           placeholder="https://api.fonnte.com/send" value="<?= esc($notif['wa_bot_url'] ?? '') ?>">
                                </div>
                                <div class="form-group">
                                    <label>Token / API Key WA Bot</label>
                                    <input type="text" id="notifWaTok" name="wa_bot_token" class="form-control"
                                           placeholder="API Key WA Gateway..." value="<?= esc($notif['wa_bot_token'] ?? '') ?>">
                                </div>
                                <div class="row no-gutters">
                                    <div class="col-4 pr-1">
                                        <button type="submit" class="btn btn-green btn-sm btn-block">
                                            <i class="fas fa-save"></i> Simpan
                                        </button>
                                    </div>
                                    <div class="col-4 px-1">
                                        <button type="button" onclick="testWaBot()" class="btn btn-blue btn-sm btn-block">
                                            💬 Test WA
                                        </button>
                                    </div>
                                    <div class="col-4 pl-1">
                                        <button type="button" onclick="testEmailNotif()" class="btn btn-yellow btn-sm btn-block">
                                            📧 Test Email
                                        </button>
                                    </div>
                                </div>
                            </form>
                        </div>
                    </div>
                </div>
            </section>

            <div class="footer-bar">
                <button type="button" onclick="goHome()" class="btn btn-red btn-block py-2">
                    <i class="fas fa-rocket"></i> Masuk ke Dashboard
                </button>
            </div>
        </div>
    </main>
</div>

<script src="https://code.jquery.com/jquery-3.5.1.min.js"></script>
<script src="https://cdn.jsdelivr.net/npm/popper.js@1.16.1/dist/umd/popper.min.js"></script>
<script src="https://stackpath.bootstrapcdn.com/bootstrap/4.5.2/js/bootstrap.min.js"></script>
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