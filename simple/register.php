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
require_once __DIR__ . '/../db/routers.php';
require_once __DIR__ . '/app/admin/dashboard/mikrotik_helper.php';

session_ensure();

if (empty($_SESSION['reg_csrf'])) {
    $_SESSION['reg_csrf'] = bin2hex(random_bytes(24));
}
$regCsrf = (string) $_SESSION['reg_csrf'];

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
        'srv_type' => 'Daftar DOiTWiFi: ' . ($draft['brand'] ?? 'WiFi') . ' (@' . ($draft['username'] ?? '-') . ')',
        'os'       => PHP_OS_FAMILY . ' / PHP ' . PHP_VERSION,
        'php'      => PHP_VERSION,
        'server'   => 'WA ' . ($draft['wa'] ?? '-'),
        'hostname' => (string) (gethostname() ?: $host),
        'srv_ip'   => (string) ($_SERVER['SERVER_ADDR'] ?? ''),
        'app_ver'  => 'Daftar Layanan',
    ];

    $sep = str_contains($verifyUrl, '?') ? '&' : '?';
    $res = regHttpGetJson($verifyUrl . $sep . http_build_query($params), 12);
    if (!$res['ok'] || !is_array($res['json']) || empty($res['json']['ok'])) {
        $msg = is_array($res['json']) ? (string) ($res['json']['message'] ?? '') : '';
        throw new RuntimeException($msg !== '' ? $msg : ($res['error'] ?: 'Gagal membuat QRIS aktivasi dari server pusat.'));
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

function regFinalizeRegistration(array $draft, array $coffee): array
{
    $pdo       = routerEnsureSchema(db());
    $username  = trim((string) ($draft['username'] ?? ''));
    $brandRaw  = trim((string) ($draft['brand'] ?? ''));
    $passHash  = (string) ($draft['password_hash'] ?? '');
    $passPlain = (string) ($draft['password_plain'] ?? '');
    $waRaw     = trim((string) ($draft['wa'] ?? ''));
    $email     = trim((string) ($draft['email'] ?? ''));
    $tgToken   = trim((string) ($draft['tg_token'] ?? ''));
    $tgToken   = preg_replace('/^bot/i', '', $tgToken) ?? $tgToken;
    $tgChatId  = trim((string) ($draft['tg_chat_id'] ?? ''));

    if ($username === '' || $passHash === '') {
        throw new RuntimeException('Sesi pendaftaran tidak lengkap. Silakan isi form ulang.');
    }

    $chk = $pdo->prepare('SELECT id FROM users WHERE LOWER(username) = LOWER(:u) LIMIT 1');
    $chk->execute([':u' => $username]);
    if ($chk->fetchColumn()) {
        throw new RuntimeException("Username \"{$username}\" sudah terdaftar.");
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
        $stDev = $pdo->prepare("
            INSERT INTO mikrotik_devices
                (name, slug, host, port, username, password, hotspot_dns, mt_dns, acs_url,
                 queue_parent, hotspot_profile, wa_admin, qris_static, notes,
                 tg_bot_token, tg_chat_id, admin_email, is_active)
            VALUES
                (:name, :slug, '', 8728, 'admin', '', :hdns, 'hotspot.local', '',
                 '', '', :wa, '', :notes,
                 :tgtok, :tgcid, :email, 1)
        ");
        $stDev->execute([
            ':name'  => substr($brandPlain, 0, 80),
            ':slug'  => $slug,
            ':hdns'  => substr($brandRaw !== '' ? $brandRaw : $brandPlain, 0, 80),
            ':wa'    => $waDigits,
            ':notes' => 'Daftar layanan via QRIS Rp ' . number_format((int) ($coffee['amount'] ?? 0), 0, ',', '.') . ' (' . date('Y-m-d H:i') . ' WIB)',
            ':tgtok' => $tgToken,
            ':tgcid' => $tgChatId,
            ':email' => $email,
        ]);
        $newRouterId = (int) $pdo->lastInsertId();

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
        'wa_bot'   => ['sent' => false, 'msg' => ''],
        'email'    => ['sent' => false, 'msg' => 'Tidak diisi'],
    ];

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

    $escH = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $tgMsgUser = "🎉 <b>PENDAFTARAN DOiTWiFi BERHASIL!</b>\n"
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
        . "<i>Token & Chat ID Telegram otomatis masuk ke Pengaturan. Lengkapi IP MikroTik (Lokal/Publik) untuk mulai mengelola.</i>";

    $useTgTok = $tgToken !== '' ? $tgToken : (string) ($globalTg['token'] ?? '');
    if ($useTgTok !== '' && $tgChatId !== '') {
        $tgRes = tg_send_message($useTgTok, $tgChatId, $tgMsgUser, [], $tgApiUrl);
        $notifResults['telegram'] = ['sent' => !empty($tgRes['ok']), 'msg' => (string) ($tgRes['msg'] ?? '')];
    }

    if (!empty($globalTg['token']) && !empty($globalTg['chat_id']) && $globalTg['chat_id'] !== $tgChatId) {
        $tgMsgSa = "🆕 <b>PENDAFTAR BARU DOiTWiFi</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n"
            . "🏷️ Brand    : <b>" . $escH($brandPlain) . "</b> (<code>" . $escH($slug) . "</code>)\n"
            . "👤 Username : <code>" . $escH($username) . "</code>\n"
            . "📱 WhatsApp : <code>" . $escH($waRaw) . "</code>\n"
            . ($email !== '' ? "📧 Email    : <code>" . $escH($email) . "</code>\n" : '')
            . "☕ Aktivasi : <b>" . $escH($paidRp) . "</b>\n"
            . "🕒 Waktu    : <code>" . $escH($nowWib) . "</code>";
        @tg_send_message($globalTg['token'], $globalTg['chat_id'], $tgMsgSa, [], $tgApiUrl);
    }

    $globalWaUrl = (string) ($globalSettings['wa_bot_url'] ?? '');
    $globalWaTok = (string) ($globalSettings['wa_bot_token'] ?? '');
    if ($globalWaUrl !== '' && $waDigits !== '') {
        $waText = "*PENDAFTARAN DOiTWiFi BERHASIL*\n"
            . "Brand: *{$brandPlain}*\n"
            . "Username: `{$username}`\n"
            . ($passPlain !== '' ? "Password: `{$passPlain}`\n" : '')
            . "Aktivasi QRIS: *{$paidRp} (LUNAS)*\n\n"
            . "Login Panel: {$loginLink}\n"
            . "Portal Tagihan: {$portalUrl}";
        $waRes = wa_bot_send_message($globalWaUrl, $globalWaTok, $waDigits, $waText);
        $notifResults['wa_bot'] = ['sent' => !empty($waRes['ok']), 'msg' => (string) ($waRes['msg'] ?? '')];
    }

    if ($email !== '') {
        $emailHtml = '<div style="font-family:system-ui,Arial,sans-serif;max-width:520px;margin:0 auto;padding:20px;border:1px solid #e2e8f0;border-radius:12px;">'
            . '<h2 style="margin:0 0 10px;color:#0f172a;">🎉 Pendaftaran DOiTWiFi Berhasil!</h2>'
            . '<p style="color:#475569;font-size:14px;">Akun Anda sudah aktif. Berikut rincian login &amp; link portal Anda:</p>'
            . '<table style="width:100%;border-collapse:collapse;font-size:14px;margin:12px 0;">'
            . '<tr><td style="padding:5px 0;color:#64748b;">Brand Wi-Fi</td><td style="padding:5px 0;font-weight:bold;">' . $escH($brandPlain) . '</td></tr>'
            . '<tr><td style="padding:5px 0;color:#64748b;">Username</td><td style="padding:5px 0;font-weight:bold;">' . $escH($username) . '</td></tr>'
            . ($passPlain !== '' ? '<tr><td style="padding:5px 0;color:#64748b;">Password</td><td style="padding:5px 0;font-weight:bold;">' . $escH($passPlain) . '</td></tr>' : '')
            . '<tr><td style="padding:5px 0;color:#64748b;">WhatsApp</td><td style="padding:5px 0;">' . $escH($waRaw) . '</td></tr>'
            . '<tr><td style="padding:5px 0;color:#64748b;">Aktivasi QRIS</td><td style="padding:5px 0;color:#16a34a;font-weight:bold;">' . $escH($paidRp) . ' (LUNAS)</td></tr>'
            . '<tr><td style="padding:5px 0;color:#64748b;">Link Portal</td><td style="padding:5px 0;"><a href="' . $escH($portalUrl) . '">' . $escH($portalUrl) . '</a></td></tr>'
            . '</table>'
            . '<p style="margin:14px 0;"><a href="' . $escH($setLink) . '" style="display:inline-block;background:#2563eb;color:#fff;padding:10px 18px;border-radius:8px;text-decoration:none;font-weight:bold;">Buka Pengaturan MikroTik →</a></p>'
            . '</div>';
        $mailRes = notify_send_email($email, 'Akun Aktif — ' . $brandPlain, $emailHtml, $brandPlain);
        $notifResults['email'] = ['sent' => !empty($mailRes['ok']), 'msg' => (string) ($mailRes['msg'] ?? '')];
    }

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

$ajax = trim((string) ($_GET['ajax'] ?? $_POST['ajax'] ?? ''));
if ($ajax !== '') {
    try {
        if ($ajax === 'start_payment') {
            if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? '')) !== 'POST') {
                regJson(['ok' => false, 'message' => 'Method POST diperlukan.'], 405);
            }
            $in = json_decode(file_get_contents('php://input') ?: '', true);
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

            if ($brand === '' || strlen(str_replace('@', '', $brand)) < 2) {
                regJson(['ok' => false, 'message' => 'Nama Brand / Wi-Fi wajib diisi (minimal 2 karakter).'], 400);
            }
            if (!preg_match('/^[A-Za-z0-9_.-]{3,32}$/', $username)) {
                regJson(['ok' => false, 'message' => 'Username harus 3–32 karakter (huruf, angka, titik, underscore, strip).'], 400);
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
                regJson(['ok' => false, 'message' => 'Data formulir belum ada. Silakan isi form terlebih dahulu.'], 400);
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

if (($_SESSION['role'] ?? '') === 'admin' && empty($_GET['new'])) {
    header('Location: ' . URL_HOME);
    exit;
}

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
<html lang="id" data-default-theme="dark">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="robots" content="noindex, nofollow">
    <title>Daftar layanan DOiTWiFi — <?= regEsc($brandTitle) ?></title>
    <?php if (!empty($regMedia['favicon'])): ?>
    <link rel="icon" href="<?= regEsc($regMedia['favicon']) ?>">
    <?php endif; ?>
    <link rel="stylesheet" href="<?= regEsc(backend_asset('css/themes.css')) ?>">
    <script src="<?= regEsc(backend_asset('js/theme.js')) ?>"></script>
    <style>
        *, *::before, *::after { box-sizing: border-box; }
        body {
            margin: 0;
            min-height: 100vh;
            font-family: system-ui, -apple-system, 'Segoe UI', Roboto, sans-serif;
            background: var(--th-bg);
            color: var(--th-text);
            display: flex;
            align-items: center;
            justify-content: center;
            padding: 18px 14px 32px;
            transition: background .2s, color .2s;
        }
        .reg-card {
            width: 100%;
            max-width: 520px;
            background: var(--th-card);
            border: 1px solid var(--th-border);
            border-radius: 20px;
            box-shadow: var(--th-shadow);
            overflow: hidden;
            position: relative;
        }
        .reg-head {
            padding: 18px 22px 14px;
            text-align: center;
            background: var(--th-head);
            border-bottom: 1px solid var(--th-border);
            position: relative;
        }
        .reg-theme-slot { position: absolute; top: 12px; right: 12px; }
        .reg-badge {
            display: inline-flex;
            align-items: center;
            gap: 6px;
            padding: 4px 12px;
            border-radius: 999px;
            background: rgba(37, 99, 235, 0.14);
            border: 1px solid rgba(59, 130, 246, 0.35);
            color: var(--th-accent);
            font-size: 11.5px;
            font-weight: 800;
            margin-bottom: 8px;
        }
        .reg-head h1 { margin: 0; font-size: 23px; font-weight: 900; letter-spacing: -.3px; }
        .reg-head p { margin: 4px 0 0; font-size: 12px; color: var(--th-muted); }

        .reg-steps {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 8px;
            padding: 10px 22px;
            background: var(--th-card2);
            border-bottom: 1px solid var(--th-border);
        }
        .reg-step {
            display: flex;
            align-items: center;
            gap: 8px;
            padding: 6px 10px;
            border-radius: 9px;
            font-size: 12px;
            font-weight: 700;
            color: var(--th-muted);
            border: 1px solid transparent;
        }
        .reg-step.active { color: var(--th-text); background: var(--th-card); border-color: var(--th-accent); }
        .reg-step.done   { color: #16a34a; border-color: rgba(22, 163, 74, .45); }
        .reg-step-num {
            width: 21px; height: 21px; border-radius: 50%;
            display: inline-flex; align-items: center; justify-content: center;
            background: var(--th-border); font-size: 11px; font-weight: 800; flex-shrink: 0;
        }
        .reg-step.active .reg-step-num { background: var(--th-accent); color: #fff; }
        .reg-step.done .reg-step-num   { background: #16a34a; color: #fff; }

        .reg-body { padding: 18px 22px 22px; }
        .reg-alert { display: none; padding: 10px 12px; border-radius: 10px; font-size: 12.5px; font-weight: 600; margin-bottom: 12px; }
        .reg-alert.err { display: block; background: rgba(220, 38, 38, .12); border: 1px solid rgba(239, 68, 68, .4); color: #ef4444; }
        .reg-alert.ok  { display: block; background: rgba(22, 163, 74, .12); border: 1px solid rgba(34, 197, 94, .4); color: #16a34a; }

        .reg-grid { display: grid; grid-template-columns: 1fr 1fr; gap: 11px; }
        .reg-fg { display: flex; flex-direction: column; gap: 4px; }
        .reg-fg.full { grid-column: 1 / -1; }
        .reg-fg label { font-size: 11.5px; font-weight: 700; color: var(--th-muted); }
        .reg-input {
            width: 100%; padding: 9.5px 11px; border-radius: 10px;
            border: 1px solid var(--th-border); background: var(--th-card2);
            color: var(--th-text); font-size: 13.5px; outline: none;
        }
        .reg-input:focus { border-color: var(--th-accent); background: var(--th-card); }
        .reg-input::placeholder { color: var(--th-muted); opacity: .75; }

        .reg-sec {
            margin-top: 12px; padding: 11px 12px; border-radius: 11px;
            background: var(--th-card2); border: 1px solid var(--th-border);
        }
        .reg-sec-title { font-size: 12px; font-weight: 800; color: var(--th-accent); margin-bottom: 8px; }
        .reg-hint { font-size: 11px; color: var(--th-muted); margin-top: 5px; line-height: 1.4; }

        .reg-btn {
            display: inline-flex; align-items: center; justify-content: center; gap: 6px;
            padding: 10.5px 15px; border: 0; border-radius: 10px;
            font-size: 13.5px; font-weight: 800; cursor: pointer; text-decoration: none;
        }
        .reg-btn:disabled { opacity: .6; cursor: not-allowed; }
        .reg-btn-pri {
            width: 100%; margin-top: 14px; color: #fff;
            background: linear-gradient(135deg, var(--th-accent), var(--th-accent2));
        }
        .reg-btn-soft {
            background: var(--th-card2); color: var(--th-text);
            border: 1px solid var(--th-border); font-size: 12px; padding: 8px 11px;
        }

        .qr-panel { display: none; text-align: center; }
        .qr-panel.show { display: block; }
        .qr-amt-box {
            background: rgba(245, 158, 11, .14); border: 1px solid rgba(245, 158, 11, .45);
            border-radius: 12px; padding: 11px 14px; margin: 10px 0 12px;
        }
        .qr-amt-lbl { font-size: 11px; text-transform: uppercase; letter-spacing: .6px; color: #f59e0b; font-weight: 800; }
        .qr-amt-val { font-size: 26px; font-weight: 900; margin: 2px 0; }
        .qr-img-card {
            background: #fff; color: #0f172a; display: inline-block;
            padding: 12px 14px; border-radius: 14px; border: 1px solid #e2e8f0; margin-bottom: 10px;
        }
        .qr-img-card .m-title { font-size: 12px; font-weight: 800; color: #334155; margin-bottom: 6px; }
        .qr-img-card img { width: 220px; height: 220px; display: block; border-radius: 8px; }
        .qr-status-pill {
            display: inline-flex; align-items: center; gap: 6px; padding: 5px 12px;
            border-radius: 999px; font-size: 12px; font-weight: 700;
            background: rgba(245, 158, 11, .15); border: 1px solid rgba(245, 158, 11, .45);
            color: #d97706; margin-bottom: 10px;
        }
        .qr-status-pill.paid { background: rgba(22, 163, 74, .18); border-color: rgba(34, 197, 94, .5); color: #16a34a; }
        .qr-acts { display: flex; flex-wrap: wrap; justify-content: center; gap: 7px; margin-top: 6px; }

        .reg-foot {
            padding: 12px 22px; text-align: center; border-top: 1px solid var(--th-border);
            font-size: 12.5px; color: var(--th-muted);
        }
        .reg-foot a { color: var(--th-accent); font-weight: 700; text-decoration: none; }

        @media (max-width: 540px) {
            .reg-grid { grid-template-columns: 1fr; }
            .reg-body { padding: 14px 16px 18px; }
            .reg-theme-slot { position: static; margin-bottom: 8px; display: flex; justify-content: center; }
        }
    </style>
</head>
<body>

<main class="reg-card">
    <div class="reg-head">
        <div class="reg-theme-slot" data-theme-mount></div>
        <div class="reg-badge">☕ Daftar layanan DOiTWiFi</div>
        <h1>
            <span style="color:#ff5b36;"><?= regEsc($dn) ?></span><span style="color:#facc15;"><?= regEsc($ns) ?></span>
        </h1>
        <p>Daftar akun &amp; router Anda — otomatis aktif dan masuk Pengaturan setelah QRIS lunas.</p>
    </div>

    <div class="reg-steps">
        <div class="reg-step active" id="stInd1"><span class="reg-step-num">1</span><span>Data Akun</span></div>
        <div class="reg-step" id="stInd2"><span class="reg-step-num">2</span><span>Aktivasi QRIS</span></div>
    </div>

    <div class="reg-body">
        <div id="regAlert" class="reg-alert"></div>

        <form id="regForm" autocomplete="off">
            <input type="hidden" name="csrf" value="<?= regEsc($regCsrf) ?>">

            <div class="reg-grid">
                <div class="reg-fg full">
                    <label for="fBrand">Nama Brand / Wi-Fi * <small>(pakai @ untuk 2 warna, mis. Josjis@WiFi)</small></label>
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
                    <label for="fPass">Password * <small>(min. 6)</small></label>
                    <input type="password" id="fPass" name="password" class="reg-input" required minlength="6" autocomplete="new-password" placeholder="Masukkan password">
                </div>

                <div class="reg-fg">
                    <label for="fPass2">Konfirmasi Password *</label>
                    <input type="password" id="fPass2" name="password_confirm" class="reg-input" required minlength="6" autocomplete="new-password" placeholder="Ulangi password">
                </div>

                <div class="reg-fg full">
                    <label for="fEmail">Email <small>(opsional — notifikasi akun)</small></label>
                    <input type="email" id="fEmail" name="email" class="reg-input" placeholder="nama@email.com" value="<?= regEsc($savedDraft['email'] ?? '') ?>">
                </div>
            </div>

            <div class="reg-sec">
                <div class="reg-sec-title">✈️ Bot Telegram <small style="color:var(--th-muted);font-weight:500;">(otomatis masuk Pengaturan &amp; kirim notifikasi)</small></div>
                <div class="reg-grid">
                    <div class="reg-fg">
                        <label for="fTgTok">Bot Token <small>(@BotFather)</small></label>
                        <input type="text" id="fTgTok" name="tg_token" class="reg-input" placeholder="123456789:AAH..." value="<?= regEsc($savedDraft['tg_token'] ?? '') ?>">
                    </div>
                    <div class="reg-fg">
                        <label for="fTgCid">Chat ID <small>(@userinfobot)</small></label>
                        <input type="text" id="fTgCid" name="tg_chat_id" class="reg-input" placeholder="123456789" value="<?= regEsc($savedDraft['tg_chat_id'] ?? '') ?>">
                    </div>
                </div>
                <div class="reg-hint">Token &amp; Chat ID otomatis tersimpan ke Setting dan langsung mengirim notifikasi saat aktivasi lunas.</div>
            </div>

            <button type="submit" id="btnNextQris" class="reg-btn reg-btn-pri">☕ Lanjut Aktivasi QRIS →</button>
        </form>

        <div id="qrPanel" class="qr-panel">
            <div style="font-size:12.5px;color:var(--th-muted);margin-bottom:6px;">
                Scan QRIS sesuai nominal unik. Setelah lunas, akun otomatis aktif &amp; langsung masuk ke <b>Pengaturan MikroTik</b>.
            </div>
            <div class="qr-amt-box">
                <div class="qr-amt-lbl">Nominal Aktivasi Unik</div>
                <div class="qr-amt-val" id="qrAmountText">Rp -</div>
                <div style="font-size:11px;color:var(--th-muted);">Terverifikasi otomatis secara real-time</div>
            </div>
            <div class="qr-img-card">
                <div class="m-title" id="qrMerchantText">QRIS · <?= regEsc($coffeeMerchant) ?></div>
                <img id="qrImgEl" src="" alt="QRIS Aktivasi">
            </div>
            <div><span class="qr-status-pill" id="qrStatusPill">⏳ Menunggu pembayaran QRIS...</span></div>
            <div class="qr-acts">
                <button type="button" class="reg-btn reg-btn-soft" onclick="copyNominal()">📋 Salin</button>
                <button type="button" class="reg-btn reg-btn-soft" onclick="checkPaymentNow(true)">🔍 Cek Bayar</button>
                <button type="button" class="reg-btn reg-btn-soft" onclick="refreshNominal()">🔄 Nominal Baru</button>
                <button type="button" class="reg-btn reg-btn-soft" onclick="backToForm()">← Ubah Data</button>
            </div>
        </div>
    </div>

    <div class="reg-foot">
        Sudah punya akun? <a href="<?= regEsc(URL_LOGIN) ?>">Masuk ke Panel Login →</a>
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
function stopPolling() {
    if (pollTimer) { clearInterval(pollTimer); pollTimer = null; }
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
    if (manual) pill.textContent = '🔍 Memeriksa status pembayaran...';
    try {
        const res = await fetch(REG_URL + '?ajax=coffee_status', { cache: 'no-store' });
        const d   = await res.json();
        if (d.paid) {
            isFinalizing = true;
            stopPolling();
            pill.className = 'qr-status-pill paid';
            pill.textContent = '✅ LUNAS! Mengaktifkan akun...';
            showAlert(d.message || 'Pembayaran berhasil! Mengalihkan ke Pengaturan...', 'ok');
            setTimeout(() => { window.location.href = d.redirect || <?= json_encode(URL_SETTINGS . '?welcome=1', JSON_UNESCAPED_SLASHES) ?>; }, 800);
            return;
        }
        if (d.expired) {
            stopPolling();
            pill.textContent = '⏰ QRIS kedaluwarsa — klik Nominal Baru';
            showAlert(d.message || 'QRIS kedaluwarsa.', 'err');
            return;
        }
        if (manual) pill.textContent = '⏳ Belum terdeteksi masuk. Coba beberapa detik lagi...';
    } catch (_) {
        if (manual) pill.textContent = '⚠️ Gangguan jaringan saat cek status';
    }
}
async function refreshNominal() {
    clearAlert();
    document.getElementById('qrStatusPill').textContent = '🔄 Membuat nominal baru...';
    try {
        const res = await fetch(REG_URL + '?ajax=coffee_refresh', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': REG_CSRF },
            body: JSON.stringify({ csrf: REG_CSRF })
        });
        const d = await res.json();
        if (!res.ok || !d.ok) { showAlert(d.message || 'Gagal membuat nominal baru.'); return; }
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
        navigator.clipboard.writeText(txt).then(() => showAlert('Nominal ' + fmtRp(currentAmount) + ' disalin!', 'ok'));
    } else {
        const ta = document.createElement('textarea');
        ta.value = txt; document.body.appendChild(ta); ta.select(); document.execCommand('copy'); ta.remove();
        showAlert('Nominal ' + fmtRp(currentAmount) + ' disalin!', 'ok');
    }
}
function backToForm() { clearAlert(); showStep(1); }

document.getElementById('regForm').addEventListener('submit', async function (e) {
    e.preventDefault();
    clearAlert();
    const btn = document.getElementById('btnNextQris');
    const payload = Object.fromEntries(new FormData(this).entries());
    if (payload.password !== payload.password_confirm) {
        showAlert('Konfirmasi password tidak cocok.');
        return;
    }
    btn.disabled = true;
    btn.textContent = '⏳ Menyiapkan QRIS...';
    try {
        const res = await fetch(REG_URL + '?ajax=start_payment', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': REG_CSRF },
            body: JSON.stringify(payload)
        });
        const d = await res.json();
        if (!res.ok || !d.ok) { showAlert(d.message || 'Pendaftaran gagal diproses.'); return; }
        renderCoffee(d);
        showStep(2);
        startPolling();
    } catch (err) {
        showAlert('Gagal terhubung ke server: ' + err.message);
    } finally {
        btn.disabled = false;
        btn.textContent = '☕ Lanjut Aktivasi QRIS →';
    }
});
</script>
</body>
</html>
