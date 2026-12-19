<?php
/**
 * =========================================================
 * Nama File : api/mikrotik.php
 * Deskripsi : Endpoint AJAX untuk Pengaturan Admin (index.php)
 *             action: ping | save | konek_home | test_kirim
 *                     save_telegram | test_telegram | update_admin
 * =========================================================
 */

declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);

set_exception_handler(static function (Throwable $e): void {
    error_log(sprintf('[api/mikrotik] %s @ %s:%d', $e->getMessage(), $e->getFile(), $e->getLine()));
    if (!headers_sent()) {
        http_response_code(500);
        header('Content-Type: application/json; charset=utf-8');
    }
    echo json_encode([
        'ok'  => false,
        'msg' => 'Server Error: ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')',
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
});

register_shutdown_function(static function (): void {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
        }
        echo json_encode([
            'ok'  => false,
            'msg' => 'Fatal Error: ' . $err['message'] . ' (' . basename((string) $err['file']) . ':' . $err['line'] . ')',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
});

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/connect.php';
require_once __DIR__ . '/../includes/routeros_api.class.php';
require_once __DIR__ . '/../app/admin/dashboard/mikrotik_helper.php';

session_ensure();
header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'admin') {
    http_response_code(403);
    echo json_encode(['ok' => false, 'msg' => 'Unauthorized'], JSON_UNESCAPED_UNICODE);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'msg' => 'Method harus POST'], JSON_UNESCAPED_UNICODE);
    exit;
}

$pdo    = db();
$action = (string) ($_POST['action'] ?? '');
$input  = $_POST;

// Trim semua field kecuali password (spasi di password bisa disengaja)
foreach ($input as $k => $v) {
    if (is_string($v) && !in_array($k, ['password', 'adminpass', 'action'], true)) {
        $input[$k] = trim($v);
    }
}

try {
    switch ($action) {
        case 'ping':
            $res = mt_ping((string) ($input['host'] ?? ''), (int) (($input['port'] ?? 8728) ?: 8728));
            break;

        case 'save':
            $id  = (int) ($input['id'] ?? 0);
            $isSa = function_exists('routerIsCurrentUserSuperAdmin') ? routerIsCurrentUserSuperAdmin() : true;
            $assignedRid = (int) ($_SESSION['assigned_router_id'] ?? 0);
            if (!$isSa && $assignedRid > 0) {
                $id = $assignedRid;
            }
            // Bersihkan host (mendukung IP Lokal, IP Publik, maupun Domain/VPN + auto split host:port)
            $rawHost = trim((string) ($input['host'] ?? ''));
            $rawHost = preg_replace('#^https?://#i', '', $rawHost) ?? $rawHost;
            $rawHost = trim(explode('/', $rawHost, 2)[0]);
            if (preg_match('/^\[?([^\]]+)\]?:(\d{1,5})$/', $rawHost, $hm)) {
                $rawHost = trim($hm[1]);
                if (empty($input['port']) || (int) $input['port'] === 8728) {
                    $input['port'] = (string) max(1, min(65535, (int) $hm[2]));
                }
            }
            $input['host'] = $rawHost;
            $res = $id > 0 ? mt_update($pdo, $id, $input) : mt_save($pdo, $input);
            if (!empty($res['ok'])) {
                $_SESSION['active_router_id'] = (int) ($res['id'] ?? $id);
                $_SESSION['router_id']        = (int) ($res['id'] ?? $id);
                $_SESSION['router_ip']        = (string) ($input['host'] ?? '');
                $_SESSION['router_port']      = (int) (($input['port'] ?? 8728) ?: 8728);
                $_SESSION['router_user']      = (string) ($input['username'] ?? '');
                $_SESSION['router_pass']      = (string) ($input['password'] ?? '');
            }
            break;

        case 'konek_home':
            $res = mt_konek_home($pdo);
            if (!empty($res['ok']) && !empty($res['device'])) {
                $_SESSION['router_id']   = (int) ($res['device']['id'] ?? 0);
                $_SESSION['router_ip']   = (string) ($res['device']['host'] ?? '');
                $_SESSION['router_port'] = (int) (($res['device']['port'] ?? 8728) ?: 8728);
                $_SESSION['router_user'] = (string) ($res['device']['username'] ?? '');
                $_SESSION['router_pass'] = (string) ($res['device']['password'] ?? '');
                $_SESSION['mt_status']   = 'online';
            }
            break;

        case 'test_kirim':
            $dev = $pdo->prepare('SELECT * FROM mikrotik_devices WHERE id = ? LIMIT 1');
            $dev->execute([(int) ($input['id'] ?? 0)]);
            $row = $dev->fetch(PDO::FETCH_ASSOC);
            if (!$row && !empty($input['host'])) {
                $row = [
                    'host'     => (string) ($input['host'] ?? ''),
                    'port'     => (int) (($input['port'] ?? 8728) ?: 8728),
                    'username' => (string) ($input['username'] ?? ''),
                    'password' => (string) ($input['password'] ?? ''),
                ];
            }
            $res = $row
                ? mt_test_kirim($row, (string) ($input['cmd'] ?? '/system/identity/print'))
                : ['ok' => false, 'msg' => 'Perangkat tidak ditemukan'];
            break;

        case 'save_telegram':
            $token  = trim((string) ($input['teletoken'] ?? ''));
            $chatId = trim((string) ($input['chat_id'] ?? ''));
            $apiUrl = trim((string) ($input['telegram_api_url'] ?? ''));
            if ($token === '' || $chatId === '') {
                $res = ['ok' => false, 'msg' => 'Bot Token dan Chat ID wajib diisi.'];
                break;
            }
            $token = preg_replace('/^bot/i', '', $token) ?? $token;
            if (function_exists('routerEnsureSchema')) {
                routerEnsureSchema($pdo);
            }
            $isSa      = function_exists('routerIsCurrentUserSuperAdmin') ? routerIsCurrentUserSuperAdmin() : true;
            $activeRid = defined('ROUTER_ID') ? (int) ROUTER_ID : (int) ($_SESSION['active_router_id'] ?? $_SESSION['assigned_router_id'] ?? 0);

            if ($activeRid > 0) {
                $pdo->prepare('UPDATE mikrotik_devices SET tg_bot_token = :t, tg_chat_id = :c WHERE id = :id')
                    ->execute([':t' => $token, ':c' => $chatId, ':id' => $activeRid]);
            }
            if ($isSa) {
                tg_upsert_setting($pdo, 'telegram_token',     $token);
                tg_upsert_setting($pdo, 'telegram_bot_token', $token);
                tg_upsert_setting($pdo, 'telegram_chat_id',   $chatId);
                tg_upsert_setting($pdo, 'telegram_enabled',   '1');
                tg_upsert_setting($pdo, 'telegram_api_url',   $apiUrl !== '' ? rtrim($apiUrl, '/') : 'https://api.telegram.org');
            }
            $res = ['ok' => true, 'msg' => 'Pengaturan Telegram berhasil disimpan.'];
            break;

        case 'save_notif_channel':
            if (function_exists('routerEnsureSchema')) {
                routerEnsureSchema($pdo);
            }
            $waAdmin  = trim((string) ($input['wa_admin'] ?? ''));
            $email    = trim((string) ($input['admin_email'] ?? ''));
            $waBotUrl = trim((string) ($input['wa_bot_url'] ?? ''));
            $waBotTok = trim((string) ($input['wa_bot_token'] ?? ''));

            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                $res = ['ok' => false, 'msg' => 'Format alamat Email tidak valid.'];
                break;
            }
            if ($waBotUrl !== '' && !preg_match('#^https?://#i', $waBotUrl)) {
                $res = ['ok' => false, 'msg' => 'URL WA Bot harus diawali http:// atau https://.'];
                break;
            }

            $waDigits = preg_replace('/\D+/', '', $waAdmin) ?? '';
            if (str_starts_with($waDigits, '0')) {
                $waDigits = '62' . substr($waDigits, 1);
            } elseif ($waDigits !== '' && !str_starts_with($waDigits, '62')) {
                $waDigits = '62' . $waDigits;
            }

            $isSa      = function_exists('routerIsCurrentUserSuperAdmin') ? routerIsCurrentUserSuperAdmin() : true;
            $activeRid = defined('ROUTER_ID') ? (int) ROUTER_ID : (int) ($_SESSION['active_router_id'] ?? $_SESSION['assigned_router_id'] ?? 0);
            if ($activeRid > 0) {
                $pdo->prepare('
                    UPDATE mikrotik_devices
                    SET wa_admin = :wa, admin_email = :em, wa_bot_url = :wu, wa_bot_token = :wt
                    WHERE id = :id
                ')->execute([
                    ':wa' => $waDigits,
                    ':em' => $email,
                    ':wu' => $waBotUrl,
                    ':wt' => $waBotTok,
                    ':id' => $activeRid,
                ]);
            }
            // Sinkronkan juga nomor WA & Email pada profil akun admin aktif
            $curUser = (string) $_SESSION['username'];
            $pdo->prepare("UPDATE users SET phone = :p, email = :e WHERE username = :u AND role = 'admin'")
                ->execute([':p' => $waAdmin, ':e' => $email, ':u' => $curUser]);

            if ($isSa) {
                tg_upsert_setting($pdo, 'wa_bot_url',   $waBotUrl);
                tg_upsert_setting($pdo, 'wa_bot_token', $waBotTok);
            }
            $res = ['ok' => true, 'msg' => 'Pengaturan WhatsApp Bot & Email berhasil disimpan.'];
            break;

        case 'test_wa_bot':
            $waBotUrl = trim((string) ($input['wa_bot_url'] ?? ''));
            $waBotTok = trim((string) ($input['wa_bot_token'] ?? ''));
            $waPhone  = trim((string) ($input['wa_admin'] ?? ''));
            $brandLbl = str_replace('@', '', (string) (defined('HOTSPOT_DNS') && HOTSPOT_DNS !== '' ? HOTSPOT_DNS : 'DOiTWiFi'));
            $msg      = "*Test WA Bot Berhasil!*\nPanel: *{$brandLbl}*\nWaktu: " . date('Y-m-d H:i:s') . ' WIB';
            $res      = wa_bot_send_message($waBotUrl, $waBotTok, $waPhone, $msg);
            break;

        case 'test_email':
            $email    = trim((string) ($input['admin_email'] ?? ''));
            $brandLbl = str_replace('@', '', (string) (defined('HOTSPOT_DNS') && HOTSPOT_DNS !== '' ? HOTSPOT_DNS : 'DOiTWiFi'));
            $html     = '<div style="font-family:Arial,sans-serif;padding:16px;"><h3>✅ Test Notifikasi Email Berhasil</h3><p>Panel: <b>'
                      . htmlspecialchars($brandLbl, ENT_QUOTES, 'UTF-8') . '</b><br>Waktu: ' . date('Y-m-d H:i:s') . ' WIB</p></div>';
            $res      = notify_send_email($email, 'Test Notifikasi — ' . $brandLbl, $html, $brandLbl);
            break;

        case 'test_telegram':
            $stored = tg_load_config($pdo);
            $token  = trim((string) ($input['teletoken'] ?? '')) ?: $stored['token'];
            $chatId = trim((string) ($input['chat_id'] ?? ''))   ?: $stored['chat_id'];
            $apiUrl = trim((string) ($input['telegram_api_url'] ?? '')) ?: $stored['api_url'];
            $msg    = "✅ <b>Test Koneksi Telegram Berhasil!</b>\n"
                    . "🖥️ Panel: <b>KWHotspot / DOiTWiFi</b>\n"
                    . "🕒 Waktu: <code>" . date('Y-m-d H:i:s') . "</code>";
            $res    = tg_send_message($token, $chatId, $msg, [], $apiUrl);
            break;

        case 'bot_set_webhook':
            require_once __DIR__ . '/../app/admin/bot/_handler.php';
            $cfg   = botLoadConfig($pdo);
            $token = trim((string) ($input['teletoken'] ?? '')) ?: $cfg['token'];
            $token = preg_replace('/^bot/i', '', $token) ?? $token;
            if ($token === '') {
                $res = ['ok' => false, 'msg' => 'Bot Token Telegram belum diisi. Simpan token terlebih dahulu.'];
                break;
            }
            $cfg['token'] = $token;
            if (!empty($input['telegram_api_url'])) {
                $cfg['api_url'] = rtrim((string) $input['telegram_api_url'], '/');
            }

            $webhookUrl = trim((string) ($input['webhook_url'] ?? ''));
            if ($webhookUrl === '') {
                $hostHdr    = (string) ($_SERVER['HTTP_HOST'] ?? '');
                $webhookUrl = 'https://' . $hostHdr . URL_BOT_WEBHOOK;
            }
            if (!preg_match('#^https://#i', $webhookUrl)) {
                $res = ['ok' => false, 'msg' => 'Webhook Telegram wajib menggunakan URL HTTPS (https://...).'];
                break;
            }

            $secret = botEnsureWebhookSecret($pdo);
            $tgRes  = botRequest('setWebhook', [
                'url'                  => $webhookUrl,
                'secret_token'         => $secret,
                'allowed_updates'      => json_encode(['message', 'callback_query']),
                'drop_pending_updates' => 'false',
            ], $cfg, 18);

            if (!empty($tgRes['ok'])) {
                botSettingSet($pdo, 'telegram_bot_mode', 'webhook');
                botSettingSet($pdo, 'telegram_webhook_url', $webhookUrl);
                $res = [
                    'ok'          => true,
                    'mode'        => 'webhook',
                    'webhook_url' => $webhookUrl,
                    'msg'         => 'Webhook Telegram aktif! Endpoint: ' . $webhookUrl,
                ];
            } else {
                $res = ['ok' => false, 'msg' => 'Gagal setWebhook: ' . (string) ($tgRes['description'] ?? 'Unknown error')];
            }
            break;

        case 'bot_delete_webhook':
            require_once __DIR__ . '/../app/admin/bot/_handler.php';
            $cfg   = botLoadConfig($pdo);
            $token = trim((string) ($input['teletoken'] ?? '')) ?: $cfg['token'];
            $token = preg_replace('/^bot/i', '', $token) ?? $token;
            if ($token === '') {
                $res = ['ok' => false, 'msg' => 'Bot Token Telegram belum diisi.'];
                break;
            }
            $cfg['token'] = $token;
            if (!empty($input['telegram_api_url'])) {
                $cfg['api_url'] = rtrim((string) $input['telegram_api_url'], '/');
            }

            $tgRes = botRequest('deleteWebhook', ['drop_pending_updates' => 'false'], $cfg, 18);
            if (!empty($tgRes['ok'])) {
                botSettingSet($pdo, 'telegram_bot_mode', 'polling');
                $res = [
                    'ok'   => true,
                    'mode' => 'polling',
                    'msg'  => 'Webhook dihapus. Bot siap dijalankan dalam mode Long-Polling via CLI: php simple/app/admin/bot/botpoll.php',
                ];
            } else {
                $res = ['ok' => false, 'msg' => 'Gagal deleteWebhook: ' . (string) ($tgRes['description'] ?? 'Unknown error')];
            }
            break;

        case 'bot_webhook_info':
            require_once __DIR__ . '/../app/admin/bot/_handler.php';
            $cfg   = botLoadConfig($pdo);
            $token = trim((string) ($input['teletoken'] ?? '')) ?: $cfg['token'];
            $token = preg_replace('/^bot/i', '', $token) ?? $token;
            if ($token === '') {
                $res = ['ok' => false, 'msg' => 'Bot Token Telegram belum diisi.'];
                break;
            }
            $cfg['token'] = $token;
            if (!empty($input['telegram_api_url'])) {
                $cfg['api_url'] = rtrim((string) $input['telegram_api_url'], '/');
            }

            $me   = botRequest('getMe', [], $cfg, 12);
            $info = botRequest('getWebhookInfo', [], $cfg, 12);
            if (empty($info['ok'])) {
                $res = ['ok' => false, 'msg' => 'Gagal cek status bot: ' . (string) ($info['description'] ?? 'Unknown error')];
                break;
            }

            $r         = $info['result'] ?? [];
            $activeUrl = trim((string) ($r['url'] ?? ''));
            $botUser   = !empty($me['result']['username']) ? ('@' . $me['result']['username']) : '-';
            $pending   = (int) ($r['pending_update_count'] ?? 0);
            $lastErr   = trim((string) ($r['last_error_message'] ?? ''));
            $modeNow   = $activeUrl !== '' ? 'Webhook (Aktif)' : 'Long-Polling (Webhook Kosong)';

            $res = [
                'ok'          => true,
                'bot'         => $botUser,
                'mode'        => $activeUrl !== '' ? 'webhook' : 'polling',
                'mode_label'  => $modeNow,
                'url'         => $activeUrl,
                'pending'     => $pending,
                'last_error'  => $lastErr,
                'msg'         => "Bot: {$botUser} | Mode: {$modeNow}" . ($activeUrl !== '' ? " | URL: {$activeUrl}" : '') . " | Pending: {$pending}" . ($lastErr !== '' ? " | Last Error: {$lastErr}" : ''),
            ];
            break;

        case 'update_admin':
            $newUser = trim((string) ($input['adminname'] ?? ''));
            $newPass = (string) ($input['adminpass'] ?? '');
            if ($newUser === '' || !preg_match('/^[A-Za-z0-9_.-]{3,32}$/', $newUser)) {
                $res = ['ok' => false, 'msg' => 'Username admin harus 3–32 karakter (huruf, angka, titik, underscore, strip).'];
                break;
            }
            if ($newPass !== '' && strlen($newPass) < 6) {
                $res = ['ok' => false, 'msg' => 'Password minimal 6 karakter.'];
                break;
            }
            $curUser = (string) $_SESSION['username'];
            if (strtolower($newUser) !== strtolower($curUser)) {
                $dup = $pdo->prepare('SELECT id FROM users WHERE LOWER(username) = LOWER(:nu) LIMIT 1');
                $dup->execute([':nu' => $newUser]);
                if ($dup->fetchColumn()) {
                    $res = ['ok' => false, 'msg' => "Username \"{$newUser}\" sudah digunakan oleh akun lain."];
                    break;
                }
            }
            if ($newPass !== '') {
                $st = $pdo->prepare("UPDATE users SET username = :nu, password_hash = :ph WHERE username = :cu AND role = 'admin'");
                $st->execute([
                    ':nu' => $newUser,
                    ':ph' => password_hash($newPass, PASSWORD_BCRYPT),
                    ':cu' => $curUser,
                ]);
            } else {
                $st = $pdo->prepare("UPDATE users SET username = :nu WHERE username = :cu AND role = 'admin'");
                $st->execute([':nu' => $newUser, ':cu' => $curUser]);
            }
            $_SESSION['username'] = $newUser;
            $_SESSION['sell']     = $newUser;
            $res = ['ok' => true, 'msg' => 'Akun admin berhasil diperbarui.'];
            break;

        default:
            $res = ['ok' => false, 'msg' => 'Action tidak dikenal'];
    }
} catch (Throwable $e) {
    error_log('api/mikrotik.php error: ' . $e->getMessage());
    $res = ['ok' => false, 'msg' => 'Server error: ' . $e->getMessage()];
}

echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
