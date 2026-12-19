<?php
/**
 * ==========================================================================
 * register.php — Registrasi Admin / Router Baru via QRIS Traktir Coffee
 * Path         : simple/register.php (Route: /simple/register)
 *
 * Alur:
 *   1. Form pendaftaran: Brand Wi-Fi, Username, Password, No. WA, Email,
 *      Telegram Bot Token & Chat ID (otomatis masuk Pengaturan), + WA Bot (opsional).
 *   2. Pembayaran aktivasi via QRIS Traktir Coffee (live dari server pusat).
 *   3. Begitu lunas:
 *      - Router & akun Admin Router otomatis dibuat & terikat.
 *      - Token/Chat ID Telegram, WA Bot & Email tersimpan ke pengaturan router.
 *      - Notifikasi selamat datang langsung dikirim via Telegram, WA Bot (jika ada), & Email.
 *      - Auto-login & langsung masuk ke /simple/admin/settings?welcome=1
 *        untuk mengisi IP MikroTik (bisa IP Lokal maupun IP Publik/VPN).
 * ==========================================================================
 */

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
require_once __DIR__ . '/../db/routers.php';
require_once __DIR__ . '/app/admin/dashboard/mikrotik_helper.php';

session_ensure();

if (empty($_SESSION['reg_csrf'])) {
    $_SESSION['reg_csrf'] = bin2hex(random_bytes(24));
}
$regCsrf = (string) $_SESSION['reg_csrf'];

// Muat konfigurasi QRIS Traktir Coffee (server pusat info.kwhotspot.online)
$coffeeCfgFile = dirname(__DIR__) . '/config/installer-coffee.php';
$coffeeCfg     = is_file($coffeeCfgFile) ? (require $coffeeCfgFile) : [];
if (!is_array($coffeeCfg)) {
    $coffeeCfg = [];
}
$coffeeVerifyUrl = trim((string) ($coffeeCfg['verify_url'] ?? 'https://info.kwhotspot.online/shop/coffee_check.php'));
$coffeeMerchant  = trim((string) ($coffeeCfg['merchant_name'] ?? 'KWHotspot'));

function regEsc(mixed $v): string
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function regJson(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function regHttpGetJson(string $url, int $timeout = 10): array
{
    $resp     = false;
    $httpCode = 0;
    $errMsg   = '';

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch !== false) {
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 5,
                CURLOPT_CONNECTTIMEOUT => 6,
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
                CURLOPT_HTTPHEADER     => ['Accept: application/json', 'User-Agent: DOiTWiFi-Register/2.0'],
            ]);
            $resp     = curl_exec($ch);
            $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            if ($resp === false) {
                $errMsg = 'Koneksi ke server aktivasi gagal: ' . curl_error($ch);
            }
            curl_close($ch);
        }
    }

    if ($resp === false || $resp === '') {
        $ctx = stream_context_create([
            'http' => [
                'timeout'       => $timeout,
                'ignore_errors' => true,
                'header'        => "Accept: application/json\r\nUser-Agent: DOiTWiFi-Register/2.0\r\n",
            ],
            'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
        ]);
        $fgc = @file_get_contents($url, false, $ctx);
        if (is_string($fgc) && $fgc !== '') {
            $resp = $fgc;
            if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', (string) $http_response_header[0], $m)) {
                $httpCode = (int) $m[1];
            }
        }
    }

    if (is_string($resp) && $resp !== '') {
        $json = json_decode($resp, true);
        if (is_array($json)) {
            return ['ok' => true, 'code' => $httpCode, 'json' => $json, 'error' => ''];
        }
        return ['ok' => false, 'code' => $httpCode, 'json' => null, 'error' => "Respons server pusat HTTP {$httpCode}"];
    }

    return [
        'ok'    => false,
        'code'  => $httpCode,
        'json'  => null,
        'error' => $errMsg !== '' ? $errMsg : 'Tidak dapat terhubung ke server aktivasi QRIS.',
    ];
}

function regCreateCoffeeOrder(string $verifyUrl, array $draft, string $defaultMerchant): array
{
    $scheme = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') ? 'https' : 'http';
    $host   = trim((string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $reqUrl = $scheme . '://' . $host . URL_REGISTER;

    $params = [
        'action'   => 'create',
        'domain'   => $host,
        'url'      => $reqUrl,
        'srv_type' => 'Registrasi Admin: ' . ($draft['brand'] ?? 'WiFi') . ' (@' . ($draft['username'] ?? '-') . ')',
        'os'       => PHP_OS_FAMILY . ' / PHP ' . PHP_VERSION,
        'php'      => PHP_VERSION,
        'server'   => 'WA ' . ($draft['wa'] ?? '-'),
        'hostname' => (string) (gethostname() ?: $host),
        'srv_ip'   => (string) ($_SERVER['SERVER_ADDR'] ?? ''),
        'app_ver'  => 'Multi-Admin Register',
    ];

    $sep = str_contains($verifyUrl, '?') ? '&' : '?';
    $res = regHttpGetJson($verifyUrl . $sep . http_build_query($params), 12);
    if (!$res['ok'] || !is_array($res['json']) || empty($res['json']['ok'])) {
        $msg = is_array($res['json']) ? (string) ($res['json']['message'] ?? '') : '';
        throw new RuntimeException($msg !== '' ? $msg : ($res['error'] ?: 'Gagal membuat QRIS Traktir Coffee dari server pusat.'));
    }

    $j         = $res['json'];
    $token     = trim((string) ($j['token'] ?? ''));
    $amount    = (int) ($j['amount'] ?? 0);
    $qrString  = trim((string) ($j['qr_string'] ?? ''));
    $qrImage   = trim((string) ($j['qr_image'] ?? ''));
    $merchant  = trim((string) ($j['merchant'] ?? $defaultMerchant)) ?: $defaultMerchant;
    $expiresAt = (int) ($j['expires_at'] ?? (time() + 1800));

    if ($token === '' || $amount <= 0 || ($qrString === '' && $qrImage === '')) {
        throw new RuntimeException('Data QRIS dari server aktivasi tidak lengkap.');
    }

    if ($qrImage === '' && $qrString !== '') {
        $qrImage = 'https://api.qrserver.com/v1/create-qr-code/?size=360x360&margin=10&data=' . rawurlencode($qrString);
    }

    return [
        'token'      => $token,
        'amount'     => $amount,
        'qr_string'  => $qrString,
        'qr_image'   => $qrImage,
        'merchant'   => $merchant,
        'expires_at' => $expiresAt,
        'paid'       => false,
        'paid_at'    => '',
    ];
}

/**
 * Buat Router + Akun Admin + Simpan Settings + Kirim Notifikasi Telegram/WA Bot/Email + Auto Login.
 */
function regFinalizeRegistration(array $draft, array $coffee): array
{
    $pdo = routerEnsureSchema(db());

    // Cek idempotency jika akun dengan username tersebut baru saja dibuat oleh sesi ini
    $username = trim((string) ($draft['username'] ?? ''));
    $brandRaw = trim((string) ($draft['brand'] ?? ''));
    $passHash = (string) ($draft['password_hash'] ?? '');
    $passPlain = (string) ($draft['password_plain'] ?? '');
    $waRaw    = trim((string) ($draft['wa'] ?? ''));
    $email    = trim((string) ($draft['email'] ?? ''));
    $tgToken  = trim((string) ($draft['tg_token'] ?? ''));
    $tgToken  = preg_replace('/^bot/i', '', $tgToken) ?? $tgToken;
    $tgChatId = trim((string) ($draft['tg_chat_id'] ?? ''));
    $waBotUrl = trim((string) ($draft['wa_bot_url'] ?? ''));
    $waBotTok = trim((string) ($draft['wa_bot_token'] ?? ''));

    if ($username === '' || $passHash === '') {
        throw new RuntimeException('Sesi pendaftaran tidak lengkap. Silakan isi form ulang.');
    }

    // Pastikan username belum terpakai
    $chk = $pdo->prepare('SELECT id FROM users WHERE LOWER(username) = LOWER(:u) LIMIT 1');
    $chk->execute([':u' => $username]);
    if ($chk->fetchColumn()) {
        throw new RuntimeException("Username \"{$username}\" sudah terdaftar. Silakan hubungi admin.");
    }

    $brandPlain = str_replace('@', '', $brandRaw) ?: $username;
    $slug       = routerMakeSlug($brandPlain, 0);
    $chkSlug    = $pdo->prepare('SELECT COUNT(*) FROM mikrotik_devices WHERE LOWER(slug) = LOWER(:s)');
    $chkSlug->execute([':s' => $slug]);
    if ((int) $chkSlug->fetchColumn() > 0) {
        $slug .= '-' . random_int(10, 99);
    }

    $waDigits = preg_replace('/\D+/', '', $waRaw) ?? '';
    if (str_starts_with($waDigits, '0')) {
        $waDigits = '62' . substr($waDigits, 1);
    } elseif ($waDigits !== '' && !str_starts_with($waDigits, '62')) {
        $waDigits = '62' . $waDigits;
    }

    $pdo->beginTransaction();
    try {
        // 1. Buat Router / Brand baru (host kosong agar admin mengisi IP Lokal / Publik di halaman Settings)
        $stDev = $pdo->prepare("
            INSERT INTO mikrotik_devices
                (name, slug, host, port, username, password, hotspot_dns, mt_dns, acs_url,
                 queue_parent, hotspot_profile, wa_admin, qris_static, notes,
                 tg_bot_token, tg_chat_id, wa_bot_url, wa_bot_token, admin_email, is_active)
            VALUES
                (:name, :slug, '', 8728, 'admin', '', :hdns, 'hotspot.local', '',
                 '', '', :wa, '', :notes,
                 :tgtok, :tgcid, :waurl, :watok, :email, 1)
        ");
        $stDev->execute([
            ':name'  => substr($brandPlain, 0, 80),
            ':slug'  => $slug,
            ':hdns'  => substr($brandRaw !== '' ? $brandRaw : $brandPlain, 0, 80),
            ':wa'    => $waDigits,
            ':notes' => 'Registrasi mandiri via QRIS Rp ' . number_format((int) ($coffee['amount'] ?? 0), 0, ',', '.') . ' (' . date('Y-m-d H:i') . ' WIB)',
            ':tgtok' => $tgToken,
            ':tgcid' => $tgChatId,
            ':waurl' => $waBotUrl,
            ':watok' => $waBotTok,
            ':email' => $email,
        ]);
        $newRouterId = (int) $pdo->lastInsertId();

        // 2. Buat akun Admin Router baru terikat ke router_id tersebut
        $stUser = $pdo->prepare("
            INSERT INTO users
                (username, password_hash, role, phone, email, telegram, chat_id, balance, is_active, router_id, is_superadmin, created_at)
            VALUES
                (:u, :ph, 'admin', :phone, :email, :tg, :cid, 0, 1, :rid, 0, datetime('now', '+7 hours'))
        ");
        $stUser->execute([
            ':u'     => $username,
            ':ph'    => $passHash,
            ':phone' => $waRaw,
            ':email' => $email,
            ':tg'    => $tgChatId,
            ':cid'   => $tgChatId,
            ':rid'   => $newRouterId,
        ]);
        $newUserId = (int) $pdo->lastInsertId();

        $pdo->commit();
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        throw $e;
    }

    // 3. Susun link panel & portal untuk notifikasi
    $scheme    = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
        || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') ? 'https' : 'http';
    $hostHdr   = trim((string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
    $rootUrl   = defined('ROOT_URL') ? rtrim((string) ROOT_URL, '/') : '';
    $origin    = $scheme . '://' . $hostHdr . $rootUrl;
    $loginLink = $scheme . '://' . $hostHdr . URL_LOGIN;
    $setLink   = $scheme . '://' . $hostHdr . URL_SETTINGS;
    $portalUrl = $origin . '/Tagihan/index.php?r=' . rawurlencode($slug);
    $paidRp    = 'Rp ' . number_format((int) ($coffee['amount'] ?? 0), 0, ',', '.');
    $nowWib    = date('d M Y H:i') . ' WIB';

    $notifResults = [
        'telegram' => ['sent' => false, 'msg' => 'Tidak diisi'],
        'wa_bot'   => ['sent' => false, 'msg' => 'WA Bot belum diisi'],
        'email'    => ['sent' => false, 'msg' => 'Email tidak diisi'],
    ];

    // Muat pengaturan global sebagai fallback untuk WA Bot & pemberitahuan Super Admin
    $globalSettings = [];
    try {
        foreach ($pdo->query('SELECT key, value FROM app_settings')->fetchAll(PDO::FETCH_ASSOC) as $sr) {
            $globalSettings[(string) ($sr['key'] ?? '')] = trim((string) ($sr['value'] ?? ''));
        }
    } catch (Throwable) {
        $globalSettings = [];
    }
    $globalTg = tg_load_config($pdo, 0);
    $tgApiUrl = $globalTg['api_url'] ?: 'https://api.telegram.org';

    // 4a. Kirim Notifikasi Telegram langsung dari Bot pendaftar (atau fallback bot global jika chat_id terisi)
    $escH = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $tgMsgUser = "🎉 <b>REGISTRASI ADMIN BERHASIL!</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "🏷️ Brand Wi-Fi : <b>" . $escH($brandPlain) . "</b>\n"
        . "👤 Username    : <code>" . $escH($username) . "</code>\n"
        . ($passPlain !== '' ? "🔑 Password    : <code>" . $escH($passPlain) . "</code>\n" : '')
        . "📱 WhatsApp    : <code>" . $escH($waRaw) . "</code>\n"
        . ($email !== '' ? "📧 Email       : <code>" . $escH($email) . "</code>\n" : '')
        . "☕ Aktivasi    : <b>" . $escH($paidRp) . " (LUNAS)</b>\n"
        . "━━━━━━━━━━━━━━━━━━━━\n"
        . "🔗 Panel Login : " . $escH($loginLink) . "\n"
        . "⚙️ Pengaturan  : " . $escH($setLink) . "\n"
        . "🧾 Link Portal : " . $escH($portalUrl) . "\n"
        . "🕒 Waktu       : <code>" . $escH($nowWib) . "</code>\n\n"
        . "<i>Bot Telegram Anda sudah otomatis tersimpan di Pengaturan. Silakan isi IP MikroTik (Lokal/Publik) untuk mulai mengelola jaringan.</i>";

    $useTgTok = $tgToken !== '' ? $tgToken : (string) ($globalTg['token'] ?? '');
    if ($useTgTok !== '' && $tgChatId !== '') {
        $tgRes = tg_send_message($useTgTok, $tgChatId, $tgMsgUser, [], $tgApiUrl);
        $notifResults['telegram'] = ['sent' => !empty($tgRes['ok']), 'msg' => (string) ($tgRes['msg'] ?? '')];
    }

    // Beritahu juga Super Admin via bot global bila berbeda dengan chat pendaftar
    if (!empty($globalTg['token']) && !empty($globalTg['chat_id']) && $globalTg['chat_id'] !== $tgChatId) {
        $tgMsgSa = "🆕 <b>PENDAFTAR ADMIN BARU</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n"
            . "🏷️ Brand    : <b>" . $escH($brandPlain) . "</b> (<code>" . $escH($slug) . "</code>)\n"
            . "👤 Username : <code>" . $escH($username) . "</code>\n"
            . "📱 WhatsApp : <code>" . $escH($waRaw) . "</code>\n"
            . ($email !== '' ? "📧 Email    : <code>" . $escH($email) . "</code>\n" : '')
            . "☕ Aktivasi : <b>" . $escH($paidRp) . "</b>\n"
            . "🕒 Waktu    : <code>" . $escH($nowWib) . "</code>";
        @tg_send_message($globalTg['token'], $globalTg['chat_id'], $tgMsgSa, [], $tgApiUrl);
    }

    // 4b. Kirim Notifikasi WhatsApp Bot (pakai WA Bot pendaftar atau fallback WA Bot global di app_settings)
    $useWaUrl = $waBotUrl !== '' ? $waBotUrl : (string) ($globalSettings['wa_bot_url'] ?? '');
    $useWaTok = $waBotUrl !== '' ? $waBotTok : (string) ($globalSettings['wa_bot_token'] ?? '');
    if ($useWaUrl !== '' && $waDigits !== '') {
        $waText = "*REGISTRASI ADMIN BERHASIL*\n"
            . "Brand: *{$brandPlain}*\n"
            . "Username: `{$username}`\n"
            . ($passPlain !== '' ? "Password: `{$passPlain}`\n" : '')
            . "Aktivasi QRIS: *{$paidRp} (LUNAS)*\n\n"
            . "Login Panel: {$loginLink}\n"
            . "Portal Tagihan: {$portalUrl}\n\n"
            . "Silakan lengkapi IP MikroTik (Lokal / Publik) di halaman Pengaturan.";
        $waRes = wa_bot_send_message($useWaUrl, $useWaTok, $waDigits, $waText);
        $notifResults['wa_bot'] = ['sent' => !empty($waRes['ok']), 'msg' => (string) ($waRes['msg'] ?? '')];
    }

    // 4c. Kirim Notifikasi Email (jika email diisi)
    if ($email !== '') {
        $emailHtml = '<div style="font-family:Arial,sans-serif;max-width:520px;margin:0 auto;padding:20px;border:1px solid #e2e8f0;border-radius:12px;">'
            . '<h2 style="margin:0 0 10px;color:#0f172a;">🎉 Registrasi Admin Berhasil!</h2>'
            . '<p style="color:#475569;font-size:14px;">Akun admin &amp; router baru Anda telah aktif. Berikut rincian akun Anda:</p>'
            . '<table style="width:100%;border-collapse:collapse;font-size:14px;margin:14px 0;">'
            . '<tr><td style="padding:6px 0;color:#64748b;">Brand Wi-Fi</td><td style="padding:6px 0;font-weight:bold;">' . $escH($brandPlain) . '</td></tr>'
            . '<tr><td style="padding:6px 0;color:#64748b;">Username</td><td style="padding:6px 0;font-weight:bold;">' . $escH($username) . '</td></tr>'
            . ($passPlain !== '' ? '<tr><td style="padding:6px 0;color:#64748b;">Password</td><td style="padding:6px 0;font-weight:bold;">' . $escH($passPlain) . '</td></tr>' : '')
            . '<tr><td style="padding:6px 0;color:#64748b;">WhatsApp</td><td style="padding:6px 0;">' . $escH($waRaw) . '</td></tr>'
            . '<tr><td style="padding:6px 0;color:#64748b;">Aktivasi QRIS</td><td style="padding:6px 0;color:#16a34a;font-weight:bold;">' . $escH($paidRp) . ' (LUNAS)</td></tr>'
            . '<tr><td style="padding:6px 0;color:#64748b;">Link Portal</td><td style="padding:6px 0;"><a href="' . $escH($portalUrl) . '">' . $escH($portalUrl) . '</a></td></tr>'
            . '</table>'
            . '<p style="margin:16px 0;"><a href="' . $escH($setLink) . '" style="display:inline-block;background:#2563eb;color:#fff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:bold;">Buka Pengaturan MikroTik →</a></p>'
            . '<p style="font-size:12px;color:#94a3b8;">Anda dapat menggunakan IP MikroTik Lokal (192.168.x.x / 10.x.x.x) maupun IP Publik / VPN Domain di halaman Pengaturan.</p>'
            . '</div>';
        $mailRes = notify_send_email($email, 'Akun Admin Aktif — ' . $brandPlain, $emailHtml, $brandPlain);
        $notifResults['email'] = ['sent' => !empty($mailRes['ok']), 'msg' => (string) ($mailRes['msg'] ?? '')];
    }

    // 5. Auto-Login ke sesi Admin Router baru & langsung arahkan ke Settings!
    session_regenerate_id(true);
    $_SESSION['sell']               = $username;
    $_SESSION['username']           = $username;
    $_SESSION['user_id']            = $newUserId;
    $_SESSION['role']               = 'admin';
    $_SESSION['is_superadmin']      = 0;
    $_SESSION['assigned_router_id'] = $newRouterId;
    $_SESSION['active_router_id']   = $newRouterId;
    $_SESSION['router_id']          = $newRouterId;
    $_SESSION['router_ip']          = '';
    $_SESSION['router_port']        = 8728;
    $_SESSION['router_user']        = 'admin';
    $_SESSION['router_pass']        = '';
    $_SESSION['mt_status']          = 'offline';
    $_SESSION['reg_welcome']        = [
        'brand'    => $brandPlain,
        'slug'     => $slug,
        'username' => $username,
        'paid_rp'  => $paidRp,
        'notif'    => $notifResults,
    ];

    unset($_SESSION['reg_draft'], $_SESSION['reg_coffee']);

    return [
        'router_id' => $newRouterId,
        'user_id'   => $newUserId,
        'slug'      => $slug,
        'notif'     => $notifResults,
        'redirect'  => URL_SETTINGS . '?welcome=1',
    ];
}

/* ==========================================================================
 * HANDLER AJAX REGISTRASI
 * ========================================================================== */
$ajax = trim((string) ($_GET['ajax'] ?? $_POST['ajax'] ?? ''));
if ($ajax !== '') {
    try {
        if ($ajax === 'start_payment') {
            if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
                regJson(['ok' => false, 'message' => 'Method POST diperlukan.'], 405);
            }
            $raw = file_get_contents('php://input') ?: '';
            $in  = json_decode($raw, true);
            if (!is_array($in)) {
                $in = $_POST;
            }
            $sentCsrf = trim((string) ($in['csrf'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''));
            if (!hash_equals($regCsrf, $sentCsrf)) {
                regJson(['ok' => false, 'message' => 'Sesi form kedaluwarsa. Muat ulang halaman lalu coba lagi.'], 403);
            }

            $brand    = trim((string) ($in['brand'] ?? ''));
            $username = trim((string) ($in['username'] ?? ''));
            $password = (string) ($in['password'] ?? '');
            $passConf = (string) ($in['password_confirm'] ?? '');
            $wa       = trim((string) ($in['wa'] ?? ''));
            $email    = trim((string) ($in['email'] ?? ''));
            $tgToken  = trim((string) ($in['tg_token'] ?? ''));
            $tgChatId = trim((string) ($in['tg_chat_id'] ?? ''));
            $waBotUrl = trim((string) ($in['wa_bot_url'] ?? ''));
            $waBotTok = trim((string) ($in['wa_bot_token'] ?? ''));

            if ($brand === '' || strlen(str_replace('@', '', $brand)) < 2) {
                regJson(['ok' => false, 'message' => 'Nama Brand / Wi-Fi wajib diisi (minimal 2 karakter).'], 400);
            }
            if (!preg_match('/^[A-Za-z0-9_.-]{3,32}$/', $username)) {
                regJson(['ok' => false, 'message' => 'Username harus 3–32 karakter (huruf, angka, titik, garis bawah, atau strip).'], 400);
            }
            if (strlen($password) < 6) {
                regJson(['ok' => false, 'message' => 'Password minimal 6 karakter.'], 400);
            }
            if ($password !== $passConf) {
                regJson(['ok' => false, 'message' => 'Konfirmasi password tidak cocok.'], 400);
            }
            $waDigits = preg_replace('/\D+/', '', $wa) ?? '';
            if (strlen($waDigits) < 9 || strlen($waDigits) > 15) {
                regJson(['ok' => false, 'message' => 'Nomor WhatsApp tidak valid (contoh: 0812xxxxxxxx).'], 400);
            }
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                regJson(['ok' => false, 'message' => 'Format alamat Email tidak valid.'], 400);
            }
            if ($waBotUrl !== '' && !preg_match('#^https?://#i', $waBotUrl)) {
                regJson(['ok' => false, 'message' => 'URL WA Bot harus diawali http:// atau https://.'], 400);
            }

            $pdo = routerEnsureSchema(db());
            $chk = $pdo->prepare('SELECT id FROM users WHERE LOWER(username) = LOWER(:u) LIMIT 1');
            $chk->execute([':u' => $username]);
            if ($chk->fetchColumn()) {
                regJson(['ok' => false, 'message' => "Username \"{$username}\" sudah dipakai. Pilih username lain."], 409);
            }

            $draft = [
                'brand'          => $brand,
                'username'       => $username,
                'password_hash'  => password_hash($password, PASSWORD_BCRYPT),
                'password_plain' => $password,
                'wa'             => $wa,
                'email'          => $email,
                'tg_token'       => $tgToken,
                'tg_chat_id'     => $tgChatId,
                'wa_bot_url'     => $waBotUrl,
                'wa_bot_token'   => $waBotTok,
                'created_at'     => time(),
            ];
            $_SESSION['reg_draft'] = $draft;

            $coffee = regCreateCoffeeOrder($coffeeVerifyUrl, $draft, $coffeeMerchant);
            $_SESSION['reg_coffee'] = $coffee;

            regJson([
                'ok'         => true,
                'amount'     => $coffee['amount'],
                'merchant'   => $coffee['merchant'],
                'qr_image'   => $coffee['qr_image'],
                'qr_string'  => $coffee['qr_string'],
                'expires_at' => $coffee['expires_at'],
            ]);
        }

        if ($ajax === 'coffee_refresh') {
            if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
                regJson(['ok' => false, 'message' => 'Method POST diperlukan.'], 405);
            }
            $draft = $_SESSION['reg_draft'] ?? null;
            if (!is_array($draft) || empty($draft['username'])) {
                regJson(['ok' => false, 'message' => 'Data formulir registrasi belum ada. Silakan isi form terlebih dahulu.'], 400);
            }
            $coffee = regCreateCoffeeOrder($coffeeVerifyUrl, $draft, $coffeeMerchant);
            $_SESSION['reg_coffee'] = $coffee;
            regJson([
                'ok'         => true,
                'amount'     => $coffee['amount'],
                'merchant'   => $coffee['merchant'],
                'qr_image'   => $coffee['qr_image'],
                'qr_string'  => $coffee['qr_string'],
                'expires_at' => $coffee['expires_at'],
            ]);
        }

        if ($ajax === 'coffee_status') {
            $draft  = $_SESSION['reg_draft'] ?? null;
            $coffee = $_SESSION['reg_coffee'] ?? null;
            if (!is_array($draft) || !is_array($coffee) || empty($coffee['token'])) {
                regJson(['ok' => false, 'paid' => false, 'message' => 'Sesi pembayaran belum dibuat.'], 400);
            }

            $sep = str_contains($coffeeVerifyUrl, '?') ? '&' : '?';
            $url = $coffeeVerifyUrl . $sep . http_build_query([
                'action' => 'status',
                'token'  => (string) $coffee['token'],
            ]);
            $res = regHttpGetJson($url, 10);
            if (!$res['ok'] || !is_array($res['json'])) {
                regJson(['ok' => false, 'paid' => false, 'message' => $res['error'] ?: 'Menunggu koneksi server pusat...']);
            }

            $j    = $res['json'];
            $paid = !empty($j['paid']) || strtolower((string) ($j['status'] ?? '')) === 'paid';
            $exp  = strtolower((string) ($j['status'] ?? '')) === 'expired';

            if ($paid) {
                $coffee['paid']    = true;
                $coffee['paid_at'] = (string) ($j['paid_at'] ?? date('Y-m-d H:i:s'));
                $final = regFinalizeRegistration($draft, $coffee);
                regJson([
                    'ok'       => true,
                    'paid'     => true,
                    'status'   => 'paid',
                    'redirect' => $final['redirect'],
                    'notif'    => $final['notif'],
                    'message'  => 'Pembayaran lunas! Akun aktif, mengalihkan ke Pengaturan...',
                ]);
            }

            regJson([
                'ok'      => true,
                'paid'    => false,
                'expired' => $exp,
                'status'  => (string) ($j['status'] ?? 'pending'),
                'message' => $exp ? 'Nominal QRIS kedaluwarsa. Klik Nominal Baru.' : 'Menunggu pembayaran QRIS...',
            ]);
        }

        regJson(['ok' => false, 'message' => 'Action tidak dikenal.'], 400);
    } catch (Throwable $e) {
        error_log('[register.php] ' . $e->getMessage());
        regJson(['ok' => false, 'message' => $e->getMessage()], 500);
    }
}

// Jika sudah login sebagai admin, beri opsi kembali ke panel atau tetap bisa daftar router/admin baru?
// Arahkan ke panel jika sudah login kecuali pakai ?new=1
if (($_SESSION['role'] ?? '') === 'admin' && empty($_GET['new'])) {
    header('Location: ' . URL_HOME);
    exit;
}

/* ---------- BRAND & MEDIA ---------- */
$dn = 'DOiT';
$ns = 'WiFi';
$dnsRaw = defined('HOTSPOT_DNS') ? trim((string) HOTSPOT_DNS) : '';
if ($dnsRaw !== '') {
    if (str_contains($dnsRaw, '@')) {
        [$dn, $ns] = array_map('trim', explode('@', $dnsRaw, 2));
    } elseif (str_contains($dnsRaw, ' ')) {
        [$dn, $ns] = array_map('trim', explode(' ', $dnsRaw, 2));
    } else {
        $dn = $dnsRaw;
        $ns = '';
    }
}
$brandTitle = trim($dn . $ns) ?: 'DOiTWiFi';
$rootUrl    = defined('ROOT_URL') ? rtrim((string) ROOT_URL, '/') : '';

$regMedia = ['favicon' => '', 'logo' => '', 'login_bg' => ''];
try {
    require_once dirname(__DIR__) . '/db/media.php';
    $regMedia = mediaPublicConfig($rootUrl);
} catch (Throwable) {
    // abaikan
}
$savedDraft = is_array($_SESSION['reg_draft'] ?? null) ? $_SESSION['reg_draft'] : [];
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title>Daftar Admin Baru — <?= regEsc($brandTitle) ?></title>
    <?php if (!empty($regMedia['favicon'])): ?>
    <link rel="icon" href="<?= regEsc($regMedia['favicon']) ?>">
    <?php endif; ?>
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
            background:
                radial-gradient(circle at 12% 10%, rgba(37, 99, 235, 0.28), transparent 44%),
                radial-gradient(circle at 88% 85%, rgba(245, 158, 11, 0.2), transparent 44%),
                linear-gradient(155deg, #0b1120 0%, #0f172a 55%, #1e293b 100%);
            color: #f8fafc;
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 20px 14px 36px;
        }
        <?php if (!empty($regMedia['login_bg'])): ?>
        body {
            background: linear-gradient(rgba(11, 17, 32, .76), rgba(15, 23, 42, .86)),
                        url('<?= regEsc($regMedia['login_bg']) ?>') center/cover no-repeat fixed;
        }
        <?php endif; ?>
        .reg-card {
            width: 100%;
            max-width: 560px;
            background: rgba(15, 23, 42, 0.88);
            backdrop-filter: blur(16px);
            border: 1px solid rgba(148, 163, 184, 0.22);
            border-radius: 22px;
            box-shadow: 0 28px 64px rgba(0, 0, 0, 0.55);
            overflow: hidden;
        }
        .reg-head {
            padding: 22px 24px 16px;
            text-align: center;
            border-bottom: 1px solid rgba(148, 163, 184, 0.14);
        }
        .reg-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 12px;
            border-radius: 999px;
            background: rgba(37, 99, 235, 0.18);
            border: 1px solid rgba(96, 165, 250, 0.35);
            color: #93c5fd;
            font-size: 11.5px;
            font-weight: 700;
            margin-bottom: 10px;
        }
        .reg-head h1 { margin: 0; font-size: 24px; font-weight: 900; letter-spacing: -.4px; }
        .reg-head p { margin: 5px 0 0; font-size: 12.5px; color: #94a3b8; }

        .reg-steps {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 8px;
            padding: 12px 24px;
            background: rgba(2, 6, 23, 0.45);
            border-bottom: 1px solid rgba(148, 163, 184, 0.12);
        }
        .reg-step {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 7px 11px;
            border-radius: 10px;
            font-size: 12px;
            font-weight: 700;
            color: #64748b;
            background: rgba(30, 41, 59, 0.45);
            border: 1px solid transparent;
        }
        .reg-step.active {
            color: #f8fafc;
            background: rgba(37, 99, 235, 0.22);
            border-color: rgba(59, 130, 246, 0.5);
        }
        .reg-step.done {
            color: #86efac;
            background: rgba(22, 163, 74, 0.18);
            border-color: rgba(34, 197, 94, 0.45);
        }
        .reg-step-num {
            width: 22px;
            height: 22px;
            border-radius: 50%;
            display: inline-flex;
            align-items: center;
            justify-content: center;
            background: rgba(148, 163, 184, 0.2);
            font-size: 11px;
            font-weight: 800;
            flex-shrink: 0;
        }
        .reg-step.active .reg-step-num { background: #2563eb; color: #fff; }
        .reg-step.done .reg-step-num { background: #16a34a; color: #fff; }

        .reg-body { padding: 20px 24px 24px; }
        .reg-alert {
            display: none;
            padding: 10px 13px;
            border-radius: 11px;
            font-size: 12.5px;
            font-weight: 600;
            margin-bottom: 14px;
            line-height: 1.45;
        }
        .reg-alert.err { display: block; background: rgba(220, 38, 38, 0.16); border: 1px solid rgba(248, 113, 113, 0.45); color: #fecaca; }
        .reg-alert.ok  { display: block; background: rgba(22, 163, 74, 0.18); border: 1px solid rgba(74, 222, 128, 0.45); color: #bbf7d0; }

        .reg-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 12px; }
        .reg-fg { display: flex; flex-direction: column; gap: 4px; }
        .reg-fg.full { grid-column: 1 / -1; }
        .reg-fg label { font-size: 11.5px; font-weight: 700; color: #cbd5e1; }
        .reg-fg label small { color: #94a3b8; font-weight: 500; }
        .reg-input {
            width: 100%;
            padding: 10px 12px;
            border-radius: 10px;
            border: 1px solid rgba(148, 163, 184, 0.28);
            background: rgba(15, 23, 42, 0.72);
            color: #f8fafc;
            font-size: 13.5px;
            outline: none;
            transition: border-color .15s, box-shadow .15s;
        }
        .reg-input:focus {
            border-color: #3b82f6;
            box-shadow: 0 0 0 3px rgba(59, 130, 246, 0.22);
        }
        .reg-input::placeholder { color: #64748b; }

        .reg-sec {
            margin-top: 14px;
            padding: 12px 13px;
            border-radius: 12px;
            background: rgba(30, 41, 59, 0.55);
            border: 1px solid rgba(148, 163, 184, 0.16);
        }
        .reg-sec-title {
            font-size: 12px;
            font-weight: 800;
            color: #93c5fd;
            margin-bottom: 9px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 6px;
        }
        .reg-hint { font-size: 11px; color: #94a3b8; margin-top: 4px; line-height: 1.4; }

        .reg-btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 7px;
            padding: 11px 16px;
            border: 0;
            border-radius: 11px;
            font-size: 13.5px;
            font-weight: 800;
            cursor: pointer;
            text-decoration: none;
            transition: transform .1s, opacity .15s;
        }
        .reg-btn:active { transform: scale(.99); }
        .reg-btn:disabled { opacity: .6; cursor: not-allowed; }
        .reg-btn-pri {
            width: 100%;
            background: linear-gradient(135deg, #2563eb 0%, #0ea5e9 100%);
            color: #fff;
            box-shadow: 0 10px 22px -10px rgba(37, 99, 235, 0.8);
            margin-top: 16px;
        }
        .reg-btn-soft {
            background: rgba(148, 163, 184, 0.16);
            color: #e2e8f0;
            border: 1px solid rgba(148, 163, 184, 0.25);
            font-size: 12px;
            padding: 8px 12px;
        }

        /* Step 2 QRIS */
        .qr-panel { display: none; text-align: center; }
        .qr-panel.show { display: block; }
        .qr-amt-box {
            background: linear-gradient(135deg, rgba(245, 158, 11, 0.22), rgba(217, 119, 6, 0.14));
            border: 1px solid rgba(251, 191, 36, 0.45);
            border-radius: 14px;
            padding: 12px 14px;
            margin: 10px 0 14px;
        }
        .qr-amt-lbl { font-size: 11px; text-transform: uppercase; letter-spacing: .7px; color: #fde68a; font-weight: 800; }
        .qr-amt-val { font-size: 28px; font-weight: 900; color: #fff; margin: 2px 0; letter-spacing: -.3px; }
        .qr-img-card {
            background: #fff;
            color: #0f172a;
            display: inline-block;
            padding: 14px 16px;
            border-radius: 16px;
            box-shadow: 0 14px 30px rgba(0, 0, 0, .35);
            margin-bottom: 12px;
        }
        .qr-img-card .m-title { font-size: 12px; font-weight: 800; color: #334155; margin-bottom: 6px; }
        .qr-img-card img { width: 230px; height: 230px; display: block; border-radius: 8px; }
        .qr-status-pill {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 5px 13px;
            border-radius: 999px;
            font-size: 12px;
            font-weight: 700;
            background: rgba(245, 158, 11, 0.18);
            border: 1px solid rgba(251, 191, 36, 0.45);
            color: #fde68a;
            margin-bottom: 12px;
        }
        .qr-status-pill.paid {
            background: rgba(22, 163, 74, 0.22);
            border-color: rgba(74, 222, 128, 0.6);
            color: #86efac;
        }
        .qr-acts { display: flex; flex-wrap: wrap; justify-content: center; gap: 8px; margin-top: 6px; }

        .reg-foot {
            padding: 13px 24px;
            text-align: center;
            border-top: 1px solid rgba(148, 163, 184, 0.14);
            font-size: 12.5px;
            color: #94a3b8;
        }
        .reg-foot a { color: #60a5fa; font-weight: 700; text-decoration: none; }
        .reg-foot a:hover { text-decoration: underline; }

        @media (max-width: 540px) {
            .reg-grid { grid-template-columns: 1fr; }
            .reg-body { padding: 16px; }
            .reg-steps { padding: 10px 16px; }
        }
    </style>
</head>
<body>

<main class="reg-card">
    <div class="reg-head">
        <div class="reg-badge">☕ Registrasi Multi-Admin &amp; Router</div>
        <h1>
            <span style="color:#ff5b36;"><?= regEsc($dn) ?></span><span style="color:#facc15;"><?= regEsc($ns) ?></span>
        </h1>
        <p>Daftar akun Admin Router sendiri — otomatis aktif &amp; masuk Pengaturan setelah QRIS lunas.</p>
    </div>

    <div class="reg-steps">
        <div class="reg-step active" id="stInd1">
            <span class="reg-step-num">1</span>
            <span>Data Akun &amp; Notif</span>
        </div>
        <div class="reg-step" id="stInd2">
            <span class="reg-step-num">2</span>
            <span>Aktivasi QRIS Coffee</span>
        </div>
    </div>

    <div class="reg-body">
        <div id="regAlert" class="reg-alert"></div>

        <!-- ==================== STEP 1: FORM REGISTRASI ==================== -->
        <form id="regForm" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= regEsc($regCsrf) ?>">

            <div class="reg-grid">
                <div class="reg-fg full">
                    <label for="fBrand">Nama Brand / Wi-Fi Anda * <small>(pakai @ untuk 2 warna, mis. Josjis@WiFi)</small></label>
                    <input type="text" id="fBrand" name="brand" class="reg-input" required placeholder="Contoh: Josjis@WiFi" value="<?= regEsc($savedDraft['brand'] ?? '') ?>">
                </div>

                <div class="reg-fg">
                    <label for="fUser">Username Login *</label>
                    <input type="text" id="fUser" name="username" class="reg-input" required minlength="3" maxlength="32" placeholder="Contoh: bejo" value="<?= regEsc($savedDraft['username'] ?? '') ?>">
                </div>

                <div class="reg-fg">
                    <label for="fWa">Nomor WhatsApp *</label>
                    <input type="tel" id="fWa" name="wa" class="reg-input" required placeholder="0812xxxxxxxx" value="<?= regEsc($savedDraft['wa'] ?? '') ?>">
                </div>

                <div class="reg-fg">
                    <label for="fPass">Password * <small>(min. 6 karakter)</small></label>
                    <input type="password" id="fPass" name="password" class="reg-input" required minlength="6" autocomplete="new-password" placeholder="Masukkan password">
                </div>

                <div class="reg-fg">
                    <label for="fPass2">Konfirmasi Password *</label>
                    <input type="password" id="fPass2" name="password_confirm" class="reg-input" required minlength="6" autocomplete="new-password" placeholder="Ulangi password">
                </div>

                <div class="reg-fg full">
                    <label for="fEmail">Alamat Email <small>(opsional — untuk notifikasi akun via Email)</small></label>
                    <input type="email" id="fEmail" name="email" class="reg-input" placeholder="nama@email.com" value="<?= regEsc($savedDraft['email'] ?? '') ?>">
                </div>
            </div>

            <!-- Telegram Token & Chat ID (otomatis masuk Settings & langsung kirim notif) -->
            <div class="reg-sec">
                <div class="reg-sec-title">
                    <span>✈️ Bot Telegram <small style="color:#94a3b8;font-weight:500;">(otomatis masuk Setting &amp; kirim notifikasi)</small></span>
                </div>
                <div class="reg-grid">
                    <div class="reg-fg">
                        <label for="fTgTok">Telegram Bot Token <small>(dari @BotFather)</small></label>
                        <input type="text" id="fTgTok" name="tg_token" class="reg-input" placeholder="123456789:AAH..." value="<?= regEsc($savedDraft['tg_token'] ?? '') ?>">
                    </div>
                    <div class="reg-fg">
                        <label for="fTgCid">Telegram Chat ID <small>(dari @userinfobot)</small></label>
                        <input type="text" id="fTgCid" name="tg_chat_id" class="reg-input" placeholder="123456789 / -100..." value="<?= regEsc($savedDraft['tg_chat_id'] ?? '') ?>">
                    </div>
                </div>
                <div class="reg-hint">Isi Token &amp; Chat ID agar setelah aktivasi lunas, bot Telegram Anda langsung mengirim notifikasi &amp; otomatis tersimpan di menu Pengaturan.</div>
            </div>

            <!-- WhatsApp Bot Gateway (opsional) -->
            <details class="reg-sec" style="cursor:pointer;">
                <summary class="reg-sec-title" style="margin-bottom:0;list-style:none;">
                    <span>💬 WhatsApp Bot Gateway <small style="color:#94a3b8;font-weight:500;">(opsional — Fonnte / Wablas / Webhook)</small></span>
                    <span style="font-size:11px;color:#60a5fa;">+ Buka</span>
                </summary>
                <div class="reg-grid" style="margin-top:10px;">
                    <div class="reg-fg">
                        <label for="fWaUrl">Endpoint URL WA Bot</label>
                        <input type="url" id="fWaUrl" name="wa_bot_url" class="reg-input" placeholder="https://api.fonnte.com/send" value="<?= regEsc($savedDraft['wa_bot_url'] ?? '') ?>">
                    </div>
                    <div class="reg-fg">
                        <label for="fWaTok">API Key / Token WA Bot</label>
                        <input type="text" id="fWaTok" name="wa_bot_token" class="reg-input" placeholder="Token gateway WA..." value="<?= regEsc($savedDraft['wa_bot_token'] ?? '') ?>">
                    </div>
                </div>
                <div class="reg-hint">Jika diisi (atau jika server memiliki WA Bot global), notifikasi aktivasi juga langsung dikirim ke WhatsApp Anda.</div>
            </details>

            <button type="submit" id="btnNextQris" class="reg-btn reg-btn-pri">
                ☕ Lanjut Aktivasi via QRIS Traktir Coffee →
            </button>
        </form>

        <!-- ==================== STEP 2: QRIS TRAKTIR COFFEE ==================== -->
        <div id="qrPanel" class="qr-panel">
            <div style="font-size:13px;color:#cbd5e1;margin-bottom:6px;">
                Scan QRIS di bawah ini sesuai nominal unik. Begitu terbayar, akun &amp; router Anda langsung aktif dan masuk ke halaman <b>Pengaturan MikroTik</b>.
            </div>

            <div class="qr-amt-box">
                <div class="qr-amt-lbl">Nominal Aktivasi Unik</div>
                <div class="qr-amt-val" id="qrAmountText">Rp -</div>
                <div style="font-size:11.5px;color:#fde68a;">Bayar tepat sesuai nominal agar terverifikasi otomatis real-time</div>
            </div>

            <div class="qr-img-card">
                <div class="m-title" id="qrMerchantText">QRIS · <?= regEsc($coffeeMerchant) ?></div>
                <img id="qrImgEl" src="" alt="QRIS Aktivasi">
            </div>

            <div>
                <span class="qr-status-pill" id="qrStatusPill">⏳ Menunggu pembayaran QRIS...</span>
            </div>

            <div class="qr-acts">
                <button type="button" class="reg-btn reg-btn-soft" onclick="copyNominal()">📋 Salin Nominal</button>
                <button type="button" class="reg-btn reg-btn-soft" onclick="checkPaymentNow(true)">🔍 Cek Pembayaran</button>
                <button type="button" class="reg-btn reg-btn-soft" onclick="refreshNominal()">🔄 Nominal Baru</button>
                <button type="button" class="reg-btn reg-btn-soft" onclick="backToForm()">← Ubah Data</button>
            </div>
        </div>
    </div>

    <div class="reg-foot">
        Sudah punya akun? <a href="<?= regEsc(URL_LOGIN) ?>">Masuk ke Login Panel →</a>
    </div>
</main>

<script>
const REG_URL  = <?= json_encode(URL_REGISTER, JSON_UNESCAPED_SLASHES) ?>;
const REG_CSRF = <?= json_encode($regCsrf) ?>;
let currentAmount = 0;
let pollTimer = null;
let isFinalizing = false;

function showAlert(msg, type = 'err') {
    const el = document.getElementById('regAlert');
    el.className = 'reg-alert ' + (type === 'ok' ? 'ok' : 'err');
    el.textContent = msg;
}
function clearAlert() {
    const el = document.getElementById('regAlert');
    el.className = 'reg-alert';
    el.textContent = '';
}
function fmtRp(n) {
    return 'Rp ' + Number(n || 0).toLocaleString('id-ID');
}

function showStep(step) {
    const form = document.getElementById('regForm');
    const qr   = document.getElementById('qrPanel');
    const s1   = document.getElementById('stInd1');
    const s2   = document.getElementById('stInd2');
    if (step === 2) {
        form.style.display = 'none';
        qr.classList.add('show');
        s1.className = 'reg-step done';
        s2.className = 'reg-step active';
    } else {
        form.style.display = 'block';
        qr.classList.remove('show');
        s1.className = 'reg-step active';
        s2.className = 'reg-step';
        stopPolling();
    }
}

function stopPolling() {
    if (pollTimer) {
        clearInterval(pollTimer);
        pollTimer = null;
    }
}

function renderCoffee(data) {
    currentAmount = Number(data.amount || 0);
    document.getElementById('qrAmountText').textContent = fmtRp(currentAmount);
    document.getElementById('qrMerchantText').textContent = 'QRIS · ' + (data.merchant || 'KWHotspot');
    document.getElementById('qrImgEl').src = data.qr_image || '';
    const pill = document.getElementById('qrStatusPill');
    pill.className = 'qr-status-pill';
    pill.textContent = '⏳ Menunggu pembayaran QRIS...';
}

function startPolling() {
    stopPolling();
    pollTimer = setInterval(() => checkPaymentNow(false), 3000);
}

async function checkPaymentNow(manual = false) {
    if (isFinalizing) return;
    const pill = document.getElementById('qrStatusPill');
    if (manual) {
        pill.textContent = '🔍 Memeriksa status pembayaran...';
    }
    try {
        const res = await fetch(REG_URL + '?ajax=coffee_status', { cache: 'no-store' });
        const d   = await res.json();
        if (d.paid) {
            isFinalizing = true;
            stopPolling();
            pill.className = 'qr-status-pill paid';
            pill.textContent = '✅ LUNAS! Mengaktifkan akun & mengirim notifikasi...';
            showAlert(d.message || 'Pembayaran berhasil! Mengalihkan ke Pengaturan...', 'ok');
            setTimeout(() => {
                window.location.href = d.redirect || <?= json_encode(URL_SETTINGS . '?welcome=1', JSON_UNESCAPED_SLASHES) ?>;
            }, 900);
            return;
        }
        if (d.expired) {
            stopPolling();
            pill.textContent = '⏰ QRIS kedaluwarsa — klik Nominal Baru';
            showAlert(d.message || 'QRIS kedaluwarsa.', 'err');
            return;
        }
        if (manual) {
            pill.textContent = '⏳ Belum terdeteksi masuk. Coba beberapa detik lagi...';
        }
    } catch (err) {
        if (manual) {
            pill.textContent = '⚠️ Gangguan jaringan saat cek status';
        }
    }
}

async function refreshNominal() {
    clearAlert();
    const pill = document.getElementById('qrStatusPill');
    pill.textContent = '🔄 Membuat nominal & QRIS baru...';
    try {
        const res = await fetch(REG_URL + '?ajax=coffee_refresh', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': REG_CSRF },
            body: JSON.stringify({ csrf: REG_CSRF })
        });
        const d = await res.json();
        if (!res.ok || !d.ok) {
            showAlert(d.message || 'Gagal membuat nominal baru.');
            return;
        }
        renderCoffee(d);
        startPolling();
    } catch (err) {
        showAlert('Gagal menghubungi server: ' + err.message);
    }
}

function copyNominal() {
    if (!currentAmount) return;
    const txt = String(currentAmount);
    if (navigator.clipboard && window.isSecureContext) {
        navigator.clipboard.writeText(txt).then(() => showAlert('Nominal ' + fmtRp(currentAmount) + ' berhasil disalin!', 'ok'));
    } else {
        const ta = document.createElement('textarea');
        ta.value = txt;
        document.body.appendChild(ta);
        ta.select();
        document.execCommand('copy');
        ta.remove();
        showAlert('Nominal ' + fmtRp(currentAmount) + ' berhasil disalin!', 'ok');
    }
}

function backToForm() {
    clearAlert();
    showStep(1);
}

document.getElementById('regForm').addEventListener('submit', async function (e) {
    e.preventDefault();
    clearAlert();
    const btn = document.getElementById('btnNextQris');
    const fd  = new FormData(this);
    const payload = Object.fromEntries(fd.entries());

    if (payload.password !== payload.password_confirm) {
        showAlert('Konfirmasi password tidak cocok.');
        return;
    }

    btn.disabled = true;
    btn.textContent = '⏳ Memvalidasi & menyiapkan QRIS...';

    try {
        const res = await fetch(REG_URL + '?ajax=start_payment', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': REG_CSRF },
            body: JSON.stringify(payload)
        });
        const d = await res.json();
        if (!res.ok || !d.ok) {
            showAlert(d.message || 'Registrasi gagal diproses.');
            return;
        }
        renderCoffee(d);
        showStep(2);
        startPolling();
    } catch (err) {
        showAlert('Gagal terhubung ke server: ' + err.message);
    } finally {
        btn.disabled = false;
        btn.textContent = '☕ Lanjut Aktivasi via QRIS Traktir Coffee →';
    }
});
</script>
</body>
</html>
