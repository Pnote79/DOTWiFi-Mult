<?php
/**
 * ==========================================================================
 * _handler.php — Shared Telegram Bot Engine (SQLite + Dual-Mode)
 * Path    : simple/app/admin/bot/_handler.php
 * Dipakai oleh:
 *   1. webhook.php  (Mode Webhook HTTPS — direkomendasikan produksi)
 *   2. botpoll.php  (Mode Long-Polling CLI — untuk lokal / cadangan)
 * ==========================================================================
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../../db/db.php';
require_once __DIR__ . '/../../../../db/agenda.php';
require_once __DIR__ . '/../../../../db/tg_cleanup.php';
require_once __DIR__ . '/../../../../db/billing_settings.php';
require_once __DIR__ . '/../../../includes/routeros_api.class.php';

function botEsc(string|int|float|null $val): string
{
    return htmlspecialchars((string) ($val ?? ''), ENT_QUOTES, 'UTF-8');
}

function botSettingGet(PDO $pdo, string $key, string $default = ''): string
{
    try {
        $st = $pdo->prepare('SELECT "value" FROM app_settings WHERE "key" = :k LIMIT 1');
        $st->execute([':k' => $key]);
        $val = $st->fetchColumn();
        if ($val !== false && trim((string) $val) !== '') {
            return trim((string) $val);
        }
    } catch (Throwable $e) {
        error_log('[bot] botSettingGet error: ' . $e->getMessage());
    }
    return $default;
}

function botSettingSet(PDO $pdo, string $key, string $value): void
{
    $pdo->exec('CREATE TABLE IF NOT EXISTS app_settings ("key" TEXT PRIMARY KEY, "value" TEXT NOT NULL DEFAULT \'\', updated_at DATETIME DEFAULT (datetime(\'now\', \'+7 hours\')))');
    $st = $pdo->prepare(
        'INSERT INTO app_settings ("key", "value", updated_at)
         VALUES (:k, :v, datetime(\'now\', \'+7 hours\'))
         ON CONFLICT("key") DO UPDATE SET "value" = excluded."value", updated_at = datetime(\'now\', \'+7 hours\')'
    );
    $st->execute([':k' => $key, ':v' => $value]);
}

function botEnsureWebhookSecret(PDO $pdo): string
{
    $secret = botSettingGet($pdo, 'telegram_webhook_secret', '');
    if ($secret === '' || !preg_match('/^[A-Za-z0-9_-]{16,128}$/', $secret)) {
        $secret = bin2hex(random_bytes(24));
        botSettingSet($pdo, 'telegram_webhook_secret', $secret);
    }
    return $secret;
}

/**
 * Muat seluruh konfigurasi Bot Telegram + MikroTik aktif langsung dari SQLite.
 */
function botLoadConfig(PDO $pdo): array
{
    $mt = [];
    try {
        $row = $pdo->query('SELECT * FROM mikrotik_devices ORDER BY is_active DESC, id ASC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            $mt = $row;
        }
    } catch (Throwable $e) {
        error_log('[bot] load mikrotik_devices error: ' . $e->getMessage());
    }

    // Prioritaskan token/chat_id per-router (jika ada), lalu fallback global app_settings
    $token = trim((string) ($mt['tg_bot_token'] ?? ''));
    if ($token === '') {
        $token = botSettingGet($pdo, 'telegram_token', '')
            ?: botSettingGet($pdo, 'telegram_bot_token', '')
            ?: botSettingGet($pdo, 'tg_bot_token', '');
    }
    $token = preg_replace('/^bot/i', '', trim($token)) ?? trim($token);

    $adminChatId = trim((string) ($mt['tg_chat_id'] ?? ''));
    if ($adminChatId === '') {
        $adminChatId = botSettingGet($pdo, 'telegram_chat_id', '')
            ?: botSettingGet($pdo, 'tg_admin_chat', '')
            ?: botSettingGet($pdo, 'tg_chat_id', '')
            ?: botSettingGet($pdo, 'chat_id', '');
    }

    $adminChatIds = array_values(array_unique(array_filter(array_map('trim', explode(',', $adminChatId)))));

    $apiUrl = rtrim(botSettingGet($pdo, 'telegram_api_url', 'https://api.telegram.org'), '/');
    if (!preg_match('#^https?://#i', $apiUrl)) {
        $apiUrl = 'https://api.telegram.org';
    }

    $rawBrand = trim((string) ($mt['hotspot_dns'] ?? '')) ?: 'KWHotspot';
    $brand    = preg_replace('/[\s@]+/', '', $rawBrand) ?: 'KWHotspot';
    $mtDnsRaw = trim((string) ($mt['mt_dns'] ?? ''));
    $mtDns    = rtrim((string) (preg_replace('#^https?://#i', '', $mtDnsRaw) ?? $mtDnsRaw), '/');
    if ($mtDns === '') {
        $mtDns = 'hotspot.local';
    }

    $acsUrl = trim((string) ($mt['acs_url'] ?? ''));
    if ($acsUrl === '') {
        $acsUrl = botSettingGet($pdo, 'acs_url', '');
    }

    return [
        'router_id'      => (int) (($mt['id'] ?? 1) ?: 1),
        'token'          => $token,
        'admin_chat_id'  => $adminChatId,
        'admin_chat_ids' => $adminChatIds,
        'api_url'        => $apiUrl,
        'webhook_secret' => botEnsureWebhookSecret($pdo),
        'bot_mode'       => botSettingGet($pdo, 'telegram_bot_mode', 'webhook'),
        'starlink_url'   => botSettingGet($pdo, 'starlink_url', 'http://172.17.0.2:8081'),
        'isolation_list' => botSettingGet($pdo, 'isolation_list', 'isolir'),
        'brand'          => $brand,
        'mt_dns'         => $mtDns,
        'mt_host'        => trim((string) ($mt['host'] ?? '')),
        'mt_port'        => (int) (($mt['port'] ?? 8728) ?: 8728),
        'mt_user'        => (string) ($mt['username'] ?? ''),
        'mt_pass'        => (string) ($mt['password'] ?? ''),
        'acs_url'        => $acsUrl,
        'queue_parent'   => trim((string) ($mt['queue_parent'] ?? '')),
    ];
}

/**
 * Kirim request ke Telegram Bot API.
 */
function botRequest(string $method, array $params, array $cfg, int $timeout = 18): array
{
    $token = (string) ($cfg['token'] ?? '');
    if ($token === '') {
        return ['ok' => false, 'description' => 'Bot Token kosong'];
    }

    foreach ($params as $k => $v) {
        if (is_array($v)) {
            $params[$k] = (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        }
    }

    $baseUrl = rtrim((string) ($cfg['api_url'] ?? 'https://api.telegram.org'), '/');
    $url     = $baseUrl . '/bot' . $token . '/' . ltrim($method, '/');
    $res     = false;
    $err     = '';

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch !== false) {
            $opts = [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => http_build_query($params),
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => 8,
                CURLOPT_TIMEOUT        => $timeout,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
            ];
            if (defined('CURL_IPRESOLVE_V4')) {
                $opts[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
            }
            curl_setopt_array($ch, $opts);
            $res = curl_exec($ch);
            $err = curl_error($ch);
            curl_close($ch);
        }
    }

    if ($res === false) {
        $ctx = stream_context_create([
            'http' => [
                'method'        => 'POST',
                'header'        => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content'       => http_build_query($params),
                'timeout'       => $timeout,
                'ignore_errors' => true,
            ],
            'ssl' => [
                'verify_peer'      => false,
                'verify_peer_name' => false,
            ],
        ]);
        $res = @file_get_contents($url, false, $ctx);
    }

    if (!is_string($res) || $res === '') {
        error_log("[bot] {$method} empty response: " . ($err ?: 'request failed'));
        return ['ok' => false, 'description' => $err ?: 'HTTP request gagal'];
    }

    $decoded = json_decode($res, true);
    if (!is_array($decoded)) {
        error_log("[bot] {$method} invalid JSON: " . substr($res, 0, 200));
        return ['ok' => false, 'description' => 'Invalid JSON'];
    }

    if (empty($decoded['ok'])) {
        $desc = (string) ($decoded['description'] ?? 'Unknown error');
        if (stripos($desc, 'message is not modified') === false) {
            error_log("[bot] {$method} rejected: {$desc}");
        }
    }
    return $decoded;
}

function botConnectMikrotik(array $cfg): ?RouterosAPI
{
    $host = (string) ($cfg['mt_host'] ?? '');
    $user = (string) ($cfg['mt_user'] ?? '');
    $pass = (string) ($cfg['mt_pass'] ?? '');
    $port = (int) (($cfg['mt_port'] ?? 8728) ?: 8728);

    if ($host === '' || $user === '' || $pass === '') {
        return null;
    }

    $api           = new RouterosAPI();
    $api->debug    = false;
    $api->port     = $port;
    $api->timeout  = 5;
    $api->attempts = 1;

    if (!$api->connect($host, $user, $pass)) {
        return null;
    }
    return $api;
}

/* ==========================================================================
 * SQLITE USER, PAKET & TRANSAKSI HELPERS
 * ========================================================================== */

function botGetUserByChatId(PDO $pdo, string $chatId): ?array
{
    if ($chatId === '') {
        return null;
    }
    $st = $pdo->prepare(
        'SELECT id, username, role, phone, telegram, chat_id, balance, is_active
         FROM users
         WHERE chat_id = :cid AND is_active = 1
         LIMIT 1'
    );
    $st->execute([':cid' => $chatId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

function botIsAdmin(?array $user, string $chatId, array $cfg): bool
{
    if ($user !== null && strtolower((string) ($user['role'] ?? '')) === 'admin') {
        return true;
    }
    $adminIds = $cfg['admin_chat_ids'] ?? [];
    if (is_array($adminIds) && $adminIds !== []) {
        return in_array($chatId, $adminIds, true);
    }
    $adminCid = trim((string) ($cfg['admin_chat_id'] ?? ''));
    if ($adminCid === '') {
        return false;
    }
    $list = array_map('trim', explode(',', $adminCid));
    return in_array($chatId, $list, true);
}

function botGetHotspotPackages(PDO $pdo): array
{
    $rows = $pdo->query(
        "SELECT id, legacy_id, name, profile, validity, amount, margin, length, limit_bytes, comment_prefix
         FROM profiles
         WHERE type = 'hotspot'
         ORDER BY amount ASC, name ASC"
    )->fetchAll(PDO::FETCH_ASSOC);

    $out = [];
    foreach ($rows as $r) {
        $amount = max(0, (int) ($r['amount'] ?? 0));
        $margin = max(0, (int) ($r['margin'] ?? 0));
        // Sesuai skema profiles (hotspot/profile.php & seller/_bootstrap.php), kolom margin = harga modal seller
        $cost   = $margin > 0 ? $margin : $amount;
        $out[]  = [
            'id'             => (int) ($r['id'] ?? 0),
            'legacy_id'      => (int) ($r['legacy_id'] ?? 0),
            'name'           => (string) ($r['name'] ?? ''),
            'profile'        => (string) ($r['profile'] ?? ''),
            'validity'       => (string) ($r['validity'] ?? ''),
            'amount'         => $amount,
            'margin'         => $margin,
            'cost'           => $cost,
            'length'         => max(4, min(12, (int) (($r['length'] ?? 6) ?: 6))),
            'limit_bytes'    => (string) ($r['limit_bytes'] ?? ''),
            'comment_prefix' => (string) ($r['comment_prefix'] ?? ''),
        ];
    }
    return $out;
}

/**
 * Edit seluruh pesan admin yang tersimpan pada tiket deposit (hapus tombol ACC/Tolak
 * dan perbarui status menjadi SUKSES / DITOLAK).
 */
function botSyncDepositAdminMessages(
    array $ticketInfo,
    string $statusText,
    array $cfg,
    string $fallbackChatId = '',
    int $fallbackMsgId = 0
): void {
    $rawMsgs  = $ticketInfo['tg_messages'] ?? '';
    $msgItems = is_array($rawMsgs)
        ? $rawMsgs
        : (is_string($rawMsgs) && trim($rawMsgs) !== '' ? (json_decode($rawMsgs, true) ?: []) : []);

    $editedKeys = [];
    if (is_array($msgItems)) {
        foreach ($msgItems as $item) {
            if (!is_array($item)) {
                continue;
            }
            $cid = trim((string) ($item['chat_id'] ?? ''));
            $mid = (int) ($item['message_id'] ?? 0);
            if ($cid === '' || $mid <= 0) {
                continue;
            }
            $editedKeys[$cid . ':' . $mid] = true;
            botRequest('editMessageText', [
                'chat_id'      => $cid,
                'message_id'   => $mid,
                'text'         => $statusText,
                'parse_mode'   => 'HTML',
                'reply_markup' => ['inline_keyboard' => []],
            ], $cfg);
        }
    }

    if ($fallbackChatId !== '' && $fallbackMsgId > 0 && !isset($editedKeys[$fallbackChatId . ':' . $fallbackMsgId])) {
        botRequest('editMessageText', [
            'chat_id'      => $fallbackChatId,
            'message_id'   => $fallbackMsgId,
            'text'         => $statusText,
            'parse_mode'   => 'HTML',
            'reply_markup' => ['inline_keyboard' => []],
        ], $cfg);
    }

    $ticketId = (int) ($ticketInfo['ticket_id'] ?? $ticketInfo['id'] ?? 0);
    if ($ticketId > 0 && function_exists('agendaSetTicketTgMessages')) {
        agendaSetTicketTgMessages($ticketId, []);
    }
}

function botFormatDepositStatusMessage(array $info, string $status, string $actor): string
{
    $ticketNo   = botEsc((string) ($info['ticket_no'] ?? '-'));
    $sellerName = botEsc((string) ($info['seller_name'] ?? $info['customer_name'] ?? '-'));
    $amount     = max(0, (int) ($info['amount'] ?? $info['package_amount'] ?? 0));
    $balAfter   = isset($info['balance_after']) ? (int) $info['balance_after'] : null;
    $actorEsc   = botEsc($actor !== '' ? $actor : 'Telegram Bot');
    $waktu      = date('Y-m-d H:i:s');

    if ($status === 'approved' || $status === 'selesai') {
        return "✅ <b>REQ DEPOSIT SELLER — SUKSES (ACC)</b>\n\n"
            . ($ticketNo !== '-' && $ticketNo !== '' ? "🎫 Tiket: <code>{$ticketNo}</code>\n" : '')
            . "👤 Seller: <b>{$sellerName}</b>\n"
            . '💰 Nominal: <b>Rp ' . number_format($amount, 0, ',', '.') . "</b>\n"
            . ($balAfter !== null ? ('💳 Saldo Akhir: <b>Rp ' . number_format($balAfter, 0, ',', '.') . "</b>\n") : '')
            . "📌 Status: <b>SUKSES (DISETUJUI)</b>\n"
            . "🧑‍💼 Oleh: <b>{$actorEsc}</b>\n"
            . "🕒 Waktu: <code>{$waktu}</code>";
    }

    return "❌ <b>REQ DEPOSIT SELLER — DITOLAK (BATAL)</b>\n\n"
        . ($ticketNo !== '-' && $ticketNo !== '' ? "🎫 Tiket: <code>{$ticketNo}</code>\n" : '')
        . "👤 Seller: <b>{$sellerName}</b>\n"
        . '💰 Nominal: <b>Rp ' . number_format($amount, 0, ',', '.') . "</b>\n"
        . "📌 Status: <b>DITOLAK (BATAL)</b>\n"
        . "🧑‍💼 Oleh: <b>{$actorEsc}</b>\n"
        . "🕒 Waktu: <code>{$waktu}</code>";
}

function botRandomCode(int $length, string $prefix = ''): string
{
    $alphabet = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    $max      = strlen($alphabet) - 1;
    $code     = '';
    for ($i = 0; $i < $length; $i++) {
        $code .= $alphabet[random_int(0, $max)];
    }
    $cleanPrefix = preg_replace('/[^A-Za-z0-9]/', '', $prefix) ?? '';
    if (strlen($cleanPrefix) > 3) {
        $cleanPrefix = '';
    }
    return strtoupper($cleanPrefix . $code);
}

function botLimitBytesToRouterOs(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '' || $raw === '0') {
        return '0';
    }
    if (preg_match('/^(\d+(?:\.\d+)?)\s*([KMG])?B?$/i', $raw, $m)) {
        $num  = (float) $m[1];
        $unit = strtoupper($m[2] ?? '');
        if ($unit === 'G') {
            return (string) (int) round($num * 1073741824);
        }
        if ($unit === 'M') {
            return (string) (int) round($num * 1048576);
        }
        if ($unit === 'K') {
            return (string) (int) round($num * 1024);
        }
        // Angka kecil (<= 500) biasanya dalam satuan GB (sesuai format lama rate.json)
        if ($num > 0 && $num <= 500) {
            return (string) (int) round($num * 1073741824);
        }
        return (string) (int) round($num);
    }
    return '0';
}

/* ==========================================================================
 * STARLINK & UI MENU
 * ========================================================================== */

function botGetStarlinkStatus(array $cfg): string
{
    $url = (string) ($cfg['starlink_url'] ?? 'http://172.17.0.2:8081');
    if (!function_exists('curl_init')) {
        return '❌ <b>cURL tidak tersedia di PHP.</b>';
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT        => 3,
        CURLOPT_CONNECTTIMEOUT => 2,
    ]);
    $res = curl_exec($ch);
    $err = curl_errno($ch);
    curl_close($ch);

    if ($err || !is_string($res)) {
        return "❌ <b>Starlink Bridge Offline</b>\nPastikan gRPC server aktif di <code>" . botEsc($url) . '</code>.';
    }

    $raw = json_decode($res, true);
    if (!is_array($raw) || !isset($raw['dishGetStatus'])) {
        return '❌ <b>Data Starlink Tidak Ditemukan</b>';
    }

    $d      = $raw['dishGetStatus'];
    $down   = round(((float) ($d['downlinkThroughputBps'] ?? 0)) / 1000000, 1);
    $up     = round(((float) ($d['uplinkThroughputBps'] ?? 0)) / 1000000, 1);
    $ping   = round((float) ($d['popPingLatencyMs'] ?? 0));
    $snr    = !empty($d['isSnrAboveNoiseFloor']) ? '🟢 STABLE' : '🔴 WEAK';
    $sec    = (int) ($d['deviceState']['uptimeS'] ?? 0);
    $uptime = floor($sec / 3600) . 'j ' . floor(($sec % 3600) / 60) . 'm';

    return "🛰 <b>STARLINK TELEMETRY</b>\n"
        . "━━━━━━━━━━━━━━━\n"
        . "📥 Download: <b>{$down} Mbps</b>\n"
        . "📤 Upload: <b>{$up} Mbps</b>\n"
        . "⏱ Latency: <b>{$ping} ms</b>\n"
        . "📡 Signal: <b>{$snr}</b>\n"
        . "⏰ Uptime: <code>{$uptime}</code>\n"
        . "━━━━━━━━━━━━━━━\n"
        . '🕒 Update: ' . date('H:i:s');
}

/* ==========================================================================
 * BOT STATE & BILLING HELPERS (SQLITE, KOMPATIBEL WEBHOOK + POLLING)
 * ========================================================================== */

function botEnsureStateTable(PDO $pdo): void
{
    $pdo->exec('
        CREATE TABLE IF NOT EXISTS bot_user_state (
            chat_id    TEXT PRIMARY KEY,
            state      TEXT NOT NULL DEFAULT \'\',
            data       TEXT NOT NULL DEFAULT \'\',
            updated_at INTEGER NOT NULL DEFAULT 0
        )
    ');
}

function botStateSet(PDO $pdo, string $chatId, string $state, array $data = []): void
{
    try {
        botEnsureStateTable($pdo);
        $st = $pdo->prepare(
            'INSERT INTO bot_user_state (chat_id, state, data, updated_at)
             VALUES (:cid, :st, :dt, :ts)
             ON CONFLICT(chat_id) DO UPDATE SET state = excluded.state, data = excluded.data, updated_at = excluded.updated_at'
        );
        $st->execute([
            ':cid' => $chatId,
            ':st'  => $state,
            ':dt'  => (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':ts'  => time(),
        ]);
    } catch (Throwable $e) {
        error_log('[bot] botStateSet error: ' . $e->getMessage());
    }
}

function botStateGet(PDO $pdo, string $chatId): ?array
{
    try {
        botEnsureStateTable($pdo);
        $st = $pdo->prepare('SELECT state, data, updated_at FROM bot_user_state WHERE chat_id = :cid LIMIT 1');
        $st->execute([':cid' => $chatId]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row) || trim((string) ($row['state'] ?? '')) === '') {
            return null;
        }
        // State kadaluarsa setelah 15 menit
        if ((time() - (int) ($row['updated_at'] ?? 0)) > 900) {
            botStateClear($pdo, $chatId);
            return null;
        }
        return [
            'state' => (string) $row['state'],
            'data'  => json_decode((string) ($row['data'] ?? '{}'), true) ?: [],
        ];
    } catch (Throwable) {
        return null;
    }
}

function botStateClear(PDO $pdo, string $chatId): void
{
    try {
        botEnsureStateTable($pdo);
        $pdo->prepare('DELETE FROM bot_user_state WHERE chat_id = :cid')->execute([':cid' => $chatId]);
    } catch (Throwable) {
        // abaikan
    }
}

function botTrackSent(array $tgRes, string $category, int $ttlSeconds, array $cfg, string $fallbackChatId = ''): void
{
    if ($ttlSeconds <= 0 || empty($tgRes['ok']) || !function_exists('tgTrackMessage')) {
        return;
    }
    $mid = (int) ($tgRes['result']['message_id'] ?? 0);
    $cid = (string) ($tgRes['result']['chat']['id'] ?? $fallbackChatId);
    if ($mid > 0 && $cid !== '') {
        tgTrackMessage($cid, $mid, $category, $ttlSeconds, (int) ($cfg['router_id'] ?? 0));
    }
}

function botParseQueueComment(string $comment): ?array
{
    $fields = array_map('trim', explode('|', $comment));
    if (count($fields) < 4) {
        return null;
    }
    $field1 = preg_replace('/[^\d]/', '', $fields[0] ?? '') ?? '';
    $status = strtolower(trim($fields[3] ?? ''));
    if ($field1 === '' || $status === '') {
        return null;
    }
    $field2Digits = preg_replace('/[^\d]/', '', $fields[1] ?? '') ?? '';
    return [
        'field1' => (int) $field1,
        'field2' => $field2Digits !== '' ? (int) $field2Digits : (int) $field1,
        'date'   => trim($fields[2] ?? ''),
        'status' => $status,
        'note'   => trim($fields[4] ?? '0'),
        'phone'  => trim($fields[5] ?? ''),
        'fields' => $fields,
    ];
}

function botGetQueueHost(string $target): string
{
    $parts = preg_split('/[,;]/', $target) ?: [];
    $first = trim((string) ($parts[0] ?? ''));
    return str_contains($first, '/') ? explode('/', $first, 2)[0] : $first;
}

function botGetMainMenu(PDO $pdo, string $chatId, array $cfg): array
{
    $user  = botGetUserByChatId($pdo, $chatId);
    $brand = botEsc($cfg['brand'] ?? 'KWHotspot');

    if (!$user) {
        return [
            "👋 <b>Selamat Datang di {$brand}!</b>\n\n"
            . "ID Telegram Anda: <code>" . botEsc($chatId) . "</code>\n"
            . "Status: <b>Belum Terdaftar</b>\n\n"
            . 'Silakan klik tombol di bawah untuk menautkan akun Web Anda ke Telegram.',
            [[
                ['text' => '📝 Daftar / Link Akun', 'callback_data' => 'reg_user'],
            ]],
        ];
    }

    $role    = strtoupper((string) ($user['role'] ?? 'SELLER'));
    $uname   = botEsc((string) ($user['username'] ?? ''));
    $balance = number_format((int) ($user['balance'] ?? 0), 0, ',', '.');
    $isAdmin = botIsAdmin($user, $chatId, $cfg);

    $text = "─── <b>DASHBOARD {$role} ({$brand})</b> ───\n\n"
        . "👤 User: <b>{$uname}</b>\n"
        . "💳 Saldo: <b>Rp {$balance}</b>\n"
        . '🕒 Update: <code>' . date('H:i:s') . " WIB</code>\n"
        . '────────────────────';

    if ($isAdmin) {
        $depOpen = 0;
        try {
            if (function_exists('agendaEnsureTable')) {
                $apdo = agendaEnsureTable();
                $depOpen = (int) ($apdo->query("SELECT COUNT(*) FROM agenda_tickets WHERE type = 'deposit' AND status IN ('baru','proses')")->fetchColumn() ?: 0);
            }
        } catch (Throwable) {
            $depOpen = 0;
        }
        $depLabel = $depOpen > 0 ? "✅ ACC Deposit ({$depOpen})" : '✅ ACC Deposit';

        $kb = [
            [
                ['text' => '🎟 Beli Voucher', 'callback_data' => 'menu_vch'],
                ['text' => '💰 Request Saldo', 'callback_data' => 'menu_tp'],
            ],
            [
                ['text' => '🧾 Bayar Tagihan', 'callback_data' => 'menu_bill'],
                ['text' => '📊 Saldo & Riwayat', 'callback_data' => 'menu_history'],
            ],
            [
                ['text' => $depLabel, 'callback_data' => 'menu_acc_dep'],
                ['text' => '📋 Agenda & Income', 'callback_data' => 'menu_agenda_income'],
            ],
            [
                ['text' => '🌐 PPPoE', 'callback_data' => 'pop_pppoe'],
                ['text' => '📍 Static', 'callback_data' => 'pop_static'],
                ['text' => '🚫 Isolir', 'callback_data' => 'pop_isolir'],
            ],
            [
                ['text' => '🔥 Hotspot', 'callback_data' => 'pop_hsp'],
                ['text' => '📊 Resource', 'callback_data' => 'pop_res'],
            ],
            [
                ['text' => '📡 ACS ONT', 'callback_data' => 'acs_all'],
                ['text' => '🛰 Starlink', 'callback_data' => 'pop_starlink'],
            ],
            [
                ['text' => '🏠 Voucher Rumahan', 'callback_data' => 'menu_member'],
                ['text' => '🔄 Refresh', 'callback_data' => 'bot_refresh'],
            ],
        ];
    } else {
        $kb = [
            [
                ['text' => '🎟 Beli Voucher', 'callback_data' => 'menu_vch'],
                ['text' => '💰 Request Saldo', 'callback_data' => 'menu_tp'],
            ],
            [
                ['text' => '🧾 Bayar Tagihan', 'callback_data' => 'menu_bill'],
                ['text' => '📊 Saldo & Riwayat', 'callback_data' => 'menu_history'],
            ],
        ];
    }

    return [$text, $kb];
}

/* ==========================================================================
 * PROSES 1 UPDATE TELEGRAM (DIPANGGIL OLEH WEBHOOK DAN LONG-POLLING)
 * ========================================================================== */

function botProcessUpdate(array $upd, PDO $pdo, array $cfg): void
{
    $brand = (string) ($cfg['brand'] ?? 'KWHotspot');

    // Jalankan auto-cleanup pesan Telegram terjadwal (throttle maks 1x/60 detik)
    if (function_exists('tgRunAutoCleanup')) {
        tgRunAutoCleanup($pdo, 20, false, (string) ($cfg['token'] ?? ''), (string) ($cfg['api_url'] ?? ''));
    }

    /* -------------------- 1. MESSAGE -------------------- */
    if (isset($upd['message']) && is_array($upd['message'])) {
        $msg      = $upd['message'];
        $chatId   = (string) ($msg['chat']['id'] ?? '');
        $chatType = strtolower((string) ($msg['chat']['type'] ?? 'private'));
        $text     = trim((string) ($msg['text'] ?? ''));
        $fromUser = (string) ($msg['from']['username'] ?? $msg['from']['first_name'] ?? '');

        if ($chatId === '') {
            return;
        }

        // Normalisasi command dengan suffix @NamaBot (agar jalan juga di grup Telegram)
        $cmd = strtolower(explode(' ', $text, 2)[0]);
        $cmd = preg_replace('/@[A-Za-z0-9_]+$/', '', $cmd) ?? $cmd;

        $user = botGetUserByChatId($pdo, $chatId);

        if ($cmd === '/id') {
            $resId = botRequest('sendMessage', [
                'chat_id'    => $chatId,
                'text'       => "🆔 Chat ID Anda: <code>" . botEsc($chatId) . '</code>',
                'parse_mode' => 'HTML',
            ], $cfg);
            botTrackSent($resId, 'bot_info', TG_TTL_VOUCHER_RESULT, $cfg, $chatId);
            return;
        }

        if ($cmd === '/start' || $cmd === '/menu' || $cmd === '/help') {
            botStateClear($pdo, $chatId);
            // Menu utama Home TIDAK di-track (tidak pernah dihapus otomatis)
            [$textMsg, $kb] = botGetMainMenu($pdo, $chatId, $cfg);
            botRequest('sendMessage', [
                'chat_id'      => $chatId,
                'text'         => $textMsg,
                'parse_mode'   => 'HTML',
                'reply_markup' => json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE),
            ], $cfg);
            return;
        }

        // Tangani pencarian tagihan bulanan jika user berada di state 'bill_search'
        if ($user && $text !== '' && !str_starts_with($text, '/')) {
            $stInfo = botStateGet($pdo, $chatId);
            if ($stInfo !== null && $stInfo['state'] === 'bill_search') {
                botStateClear($pdo, $chatId);
                $API = botConnectMikrotik($cfg);
                if (!$API) {
                    $r = botRequest('sendMessage', [
                        'chat_id'      => $chatId,
                        'text'         => '❌ Tidak dapat terhubung ke MikroTik. Coba lagi nanti.',
                        'parse_mode'   => 'HTML',
                        'reply_markup' => json_encode(['inline_keyboard' => [[['text' => '🔙 Kembali ke Menu', 'callback_data' => 'back_main']]]], JSON_UNESCAPED_UNICODE),
                    ], $cfg);
                    botTrackSent($r, 'bot_temp', TG_TTL_VOUCHER_RESULT, $cfg, $chatId);
                    return;
                }

                try {
                    $allQueues = $API->comm('/queue/simple/print', [
                        '.proplist' => '.id,name,parent,target,max-limit,comment',
                    ]) ?: [];
                } finally {
                    $API->disconnect();
                }

                $qLower        = strtolower($text);
                $qDigits       = preg_replace('/\D+/', '', $text) ?? '';
                $qMaxDig       = max(3, billingIdLength());
                $qSuffix       = ($qDigits !== '' && strlen($qDigits) <= $qMaxDig) ? billingFormatCustomerId($qDigits) : '';
                $defaultParent = trim((string) ($cfg['queue_parent'] ?? ''));

                $matches = [];
                foreach ($allQueues as $row) {
                    if (!is_array($row)) {
                        continue;
                    }
                    $qId     = trim((string) ($row['.id'] ?? ''));
                    $qName   = trim((string) ($row['name'] ?? ''));
                    $qParent = trim((string) ($row['parent'] ?? ''));
                    $qTarget = trim((string) ($row['target'] ?? ''));
                    $qCmt    = trim((string) ($row['comment'] ?? ''));
                    if ($qId === '' || $qName === '') {
                        continue;
                    }
                    if ($defaultParent !== '' && $qParent !== $defaultParent) {
                        continue;
                    }
                    $parsed = botParseQueueComment($qCmt);
                    if ($parsed === null) {
                        continue;
                    }

                    $host    = botGetQueueHost($qTarget);
                    $custId  = billingIpSuffix($host);
                    $dispNm  = billingCleanCustomerName($qName);
                    $phone   = (string) ($parsed['phone'] ?? '');
                    $phDig   = preg_replace('/\D+/', '', $phone) ?? '';

                    $score = 0;
                    if ($qSuffix !== '' && $custId === $qSuffix) {
                        $score = 100;
                    } elseif ($host !== '' && strtolower($host) === $qLower) {
                        $score = 95;
                    } elseif ($qDigits !== '' && strlen($qDigits) >= 4 && $phDig !== '' && str_contains($phDig, $qDigits)) {
                        $score = 85;
                    } elseif (str_contains(strtolower($qName), $qLower) || str_contains(strtolower($dispNm), $qLower)) {
                        $score = 70;
                    } elseif ($host !== '' && str_contains(strtolower($host), $qLower)) {
                        $score = 60;
                    }
                    if ($score === 0) {
                        continue;
                    }

                    $amt     = max(0, (int) $parsed['field2'] * 1000);
                    $isPaid  = $parsed['status'] === 'l';
                    $matches[] = [
                        'score'   => $score,
                        'id'      => $qId,
                        'name'    => $dispNm,
                        'host'    => $host,
                        'cust_id' => $custId,
                        'phone'   => $phone,
                        'date'    => (string) $parsed['date'],
                        'status'  => (string) $parsed['status'],
                        'paid'    => $isPaid,
                        'amount'  => $amt,
                    ];
                }

                usort($matches, static function (array $a, array $b): int {
                    if ($a['score'] !== $b['score']) {
                        return $b['score'] <=> $a['score'];
                    }
                    if ($a['paid'] !== $b['paid']) {
                        return $a['paid'] <=> $b['paid'];
                    }
                    return strcmp($a['name'], $b['name']);
                });
                $matches = array_slice($matches, 0, 8);

                if ($matches === []) {
                    $r = botRequest('sendMessage', [
                        'chat_id'      => $chatId,
                        'text'         => '🔍 Tagihan untuk <b>' . botEsc($text) . "</b> tidak ditemukan.\nCoba cari dengan ID (mis. 015), Nama, No. WA, atau IP.",
                        'parse_mode'   => 'HTML',
                        'reply_markup' => json_encode(['inline_keyboard' => [
                            [['text' => '🔍 Cari Lagi', 'callback_data' => 'menu_bill'], ['text' => '🔙 Menu', 'callback_data' => 'back_main']],
                        ]], JSON_UNESCAPED_UNICODE),
                    ], $cfg);
                    botTrackSent($r, 'bot_temp', TG_TTL_VOUCHER_RESULT, $cfg, $chatId);
                    return;
                }

                $lines = ["🧾 <b>HASIL PENCARIAN TAGIHAN</b>", 'Kata kunci: <code>' . botEsc($text) . "</code>\n"];
                $kb    = [];
                foreach ($matches as $m) {
                    $stIcon = $m['paid'] ? '🟢 LUNAS' : ($m['status'] === 'i' ? '🔴 ISOLIR' : '🟡 BELUM BAYAR');
                    $lines[] = '• <b>' . botEsc($m['name']) . '</b>' . ($m['cust_id'] !== '' ? ' (ID:' . botEsc($m['cust_id']) . ')' : '')
                        . "\n  IP: <code>" . botEsc($m['host'] ?: '-') . '</code> | Rp ' . number_format($m['amount'], 0, ',', '.')
                        . "\n  Tempo: <code>" . botEsc($m['date'] ?: '-') . "</code> | {$stIcon}";
                    if (!$m['paid'] && $m['amount'] > 0) {
                        $shortName = mb_substr($m['name'], 0, 18);
                        $kb[] = [[
                            'text'          => '💳 Bayar ' . $shortName . ' (Rp ' . number_format($m['amount'], 0, ',', '.') . ')',
                            'callback_data' => 'bill_pay_' . $m['id'],
                        ]];
                    }
                }
                $kb[] = [
                    ['text' => '🔍 Cari Lagi', 'callback_data' => 'menu_bill'],
                    ['text' => '🔙 Menu', 'callback_data' => 'back_main'],
                ];

                $r = botRequest('sendMessage', [
                    'chat_id'      => $chatId,
                    'text'         => implode("\n", $lines),
                    'parse_mode'   => 'HTML',
                    'reply_markup' => json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE),
                ], $cfg);
                botTrackSent($r, 'bot_temp', TG_TTL_VOUCHER_RESULT, $cfg, $chatId);
                return;
            }
        }

        // Link akun otomatis bila user belum tertaut dan mengirim username web di chat pribadi
        if (!$user && $chatType === 'private' && $text !== '' && !str_starts_with($text, '/')) {
            $st = $pdo->prepare('SELECT id, username, chat_id FROM users WHERE LOWER(username) = LOWER(:u) AND is_active = 1 LIMIT 1');
            $st->execute([':u' => $text]);
            $found = $st->fetch(PDO::FETCH_ASSOC);

            if (!$found) {
                botRequest('sendMessage', [
                    'chat_id'    => $chatId,
                    'text'       => '❌ Akun <b>' . botEsc($text) . '</b> tidak ditemukan di database Web.',
                    'parse_mode' => 'HTML',
                ], $cfg);
                return;
            }

            if (trim((string) ($found['chat_id'] ?? '')) !== '') {
                botRequest('sendMessage', [
                    'chat_id'    => $chatId,
                    'text'       => '⚠️ Akun <b>' . botEsc((string) $found['username']) . '</b> sudah tertaut dengan Telegram lain.',
                    'parse_mode' => 'HTML',
                ], $cfg);
                return;
            }

            $tgHandle = $fromUser !== '' ? ('@' . ltrim($fromUser, '@')) : '';
            $updSt    = $pdo->prepare('UPDATE users SET chat_id = :cid, telegram = :tg WHERE id = :id');
            $updSt->execute([
                ':cid' => $chatId,
                ':tg'  => $tgHandle,
                ':id'  => (int) $found['id'],
            ]);

            botRequest('sendMessage', [
                'chat_id'    => $chatId,
                'text'       => "✅ <b>Link Akun Berhasil!</b>\nSelamat datang <b>" . botEsc((string) $found['username']) . '</b>.',
                'parse_mode' => 'HTML',
            ], $cfg);

            [$textMsg, $kb] = botGetMainMenu($pdo, $chatId, $cfg);
            botRequest('sendMessage', [
                'chat_id'      => $chatId,
                'text'         => $textMsg,
                'parse_mode'   => 'HTML',
                'reply_markup' => json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE),
            ], $cfg);
        }
        return;
    }

    /* -------------------- 2. CALLBACK QUERY -------------------- */
    if (!isset($upd['callback_query']) || !is_array($upd['callback_query'])) {
        return;
    }

    $cb      = $upd['callback_query'];
    $data    = (string) ($cb['data'] ?? '');
    $chatId  = (string) ($cb['message']['chat']['id'] ?? $cb['from']['id'] ?? '');
    $msgId   = (int) ($cb['message']['message_id'] ?? 0);
    $cbId    = (string) ($cb['id'] ?? '');
    $user    = botGetUserByChatId($pdo, $chatId);
    $isAdmin = botIsAdmin($user, $chatId, $cfg);

    // 1. REGISTRASI
    if ($data === 'reg_user') {
        botRequest('editMessageText', [
            'chat_id'    => $chatId,
            'message_id' => $msgId,
            'text'       => "🔍 <b>" . botEsc($brand) . "</b>\n\nSilakan ketikkan <b>USERNAME</b> akun Web Anda:",
            'parse_mode' => 'HTML',
        ], $cfg);
        botRequest('answerCallbackQuery', ['callback_query_id' => $cbId], $cfg);
        return;
    }

    // 2. KEMBALI KE MENU UTAMA / REFRESH
    if ($data === 'back_main' || $data === 'bot_refresh') {
        botStateClear($pdo, $chatId);
        [$text, $kb] = botGetMainMenu($pdo, $chatId, $cfg);
        botRequest('editMessageText', [
            'chat_id'      => $chatId,
            'message_id'   => $msgId,
            'text'         => $text,
            'parse_mode'   => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE),
        ], $cfg);
        botRequest('answerCallbackQuery', [
            'callback_query_id' => $cbId,
            'text'              => $data === 'bot_refresh' ? '✅ Dashboard diperbarui!' : '',
        ], $cfg);
        return;
    }

    // 2b. BAYAR TAGIHAN BULANAN (CARI -> KONFIRMASI -> BAYAR POTONG SALDO)
    if ($data === 'menu_bill') {
        if (!$user) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Akun belum tertaut. Kirim /start terlebih dahulu.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }
        botStateSet($pdo, $chatId, 'bill_search');
        botRequest('editMessageText', [
            'chat_id'      => $chatId,
            'message_id'   => $msgId,
            'text'         => "🧾 <b>BAYAR TAGIHAN BULANAN</b>\n\n"
                . "Silakan ketikkan:\n"
                . "• <b>ID Pelanggan</b> (mis. <code>015</code>)\n"
                . "• <b>Nama Pelanggan</b>\n"
                . "• <b>No. WhatsApp</b> atau <b>IP</b>",
            'parse_mode'   => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => [
                [['text' => '🔙 Batal / Kembali', 'callback_data' => 'back_main']],
            ]], JSON_UNESCAPED_UNICODE),
        ], $cfg);
        botRequest('answerCallbackQuery', ['callback_query_id' => $cbId], $cfg);
        return;
    }

    if (str_starts_with($data, 'bill_pay_') && !str_starts_with($data, 'bill_pay_ok_')) {
        if (!$user) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Akun belum tertaut.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }
        $qId = trim(substr($data, 9));
        $API = botConnectMikrotik($cfg);
        if (!$API) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Tidak dapat terhubung ke MikroTik.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }
        try {
            $resQ = $API->comm('/queue/simple/print', ['?.id=' . $qId]) ?: [];
        } finally {
            $API->disconnect();
        }
        $queue = is_array($resQ) && !empty($resQ[0]['.id']) ? $resQ[0] : null;
        if ($queue === null) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Data tagihan tidak ditemukan di MikroTik.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }
        $parsed = botParseQueueComment((string) ($queue['comment'] ?? ''));
        if ($parsed === null || $parsed['status'] === 'l') {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => 'ℹ️ Tagihan ini sudah LUNAS atau format tidak valid.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }
        $qName  = (string) ($queue['name'] ?? '-');
        $host   = botGetQueueHost((string) ($queue['target'] ?? ''));
        $amt    = max(0, (int) $parsed['field2'] * 1000);
        $curBal = (int) ($user['balance'] ?? 0);
        $remBal = $curBal - $amt;

        $kb = [
            [
                ['text' => '✅ Konfirmasi Bayar', 'callback_data' => 'bill_pay_ok_' . $qId],
                ['text' => '❌ Batal', 'callback_data' => 'back_main'],
            ],
        ];
        botRequest('editMessageText', [
            'chat_id'      => $chatId,
            'message_id'   => $msgId,
            'text'         => "🧾 <b>KONFIRMASI BAYAR TAGIHAN</b>\n\n"
                . '👤 Pelanggan: <b>' . botEsc($qName) . "</b>\n"
                . '🌐 IP: <code>' . botEsc($host ?: '-') . "</code>\n"
                . '📅 Jatuh Tempo: <code>' . botEsc((string) $parsed['date']) . "</code>\n"
                . '💰 Nominal: <b>Rp ' . number_format($amt, 0, ',', '.') . "</b>\n"
                . "────────────────────\n"
                . '💳 Saldo Anda: <b>Rp ' . number_format($curBal, 0, ',', '.') . "</b>\n"
                . '📉 Sisa Saldo: <b>' . ($remBal >= 0 ? 'Rp ' . number_format($remBal, 0, ',', '.') : '❌ Saldo Kurang!') . '</b>',
            'parse_mode'   => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => $remBal >= 0 ? $kb : [[['text' => '💰 Request Saldo', 'callback_data' => 'menu_tp'], ['text' => '🔙 Batal', 'callback_data' => 'back_main']]]], JSON_UNESCAPED_UNICODE),
        ], $cfg);
        botRequest('answerCallbackQuery', ['callback_query_id' => $cbId], $cfg);
        return;
    }

    if (str_starts_with($data, 'bill_pay_ok_')) {
        if (!$user) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Akun belum tertaut.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }
        $qId = trim(substr($data, 12));
        $API = botConnectMikrotik($cfg);
        if (!$API) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Tidak dapat terhubung ke MikroTik.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        $resQ = $API->comm('/queue/simple/print', ['?.id=' . $qId]) ?: [];
        $queue = is_array($resQ) && !empty($resQ[0]['.id']) ? $resQ[0] : null;
        if ($queue === null) {
            $API->disconnect();
            botRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => '❌ Queue tidak ditemukan.', 'show_alert' => true], $cfg);
            return;
        }
        $comment = (string) ($queue['comment'] ?? '');
        $parsed  = botParseQueueComment($comment);
        if ($parsed === null || $parsed['status'] === 'l') {
            $API->disconnect();
            botRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => 'ℹ️ Tagihan sudah berstatus LUNAS.', 'show_alert' => true], $cfg);
            return;
        }

        $qName       = (string) ($queue['name'] ?? '');
        $target      = (string) ($queue['target'] ?? '');
        $host        = botGetQueueHost($target);
        $amount      = max(0, (int) $parsed['field2'] * 1000);
        $userId      = (int) $user['id'];
        $sellerName  = (string) $user['username'];
        $today       = date('Y-m-d');
        $nowStr      = date('Y-m-d H:i:s');
        $nextDueDate = date('Y-m-d', strtotime('+30 days'));
        $balBefore   = 0;
        $balAfter    = 0;

        try {
            $pdo->exec('BEGIN IMMEDIATE');
            $stBal = $pdo->prepare('SELECT balance FROM users WHERE id = :id LIMIT 1');
            $stBal->execute([':id' => $userId]);
            $balBefore = (int) $stBal->fetchColumn();
            if ($balBefore < $amount) {
                $pdo->exec('ROLLBACK');
                $API->disconnect();
                botRequest('answerCallbackQuery', [
                    'callback_query_id' => $cbId,
                    'text'              => '❌ Saldo tidak cukup!',
                    'show_alert'        => true,
                ], $cfg);
                return;
            }
            $balAfter = $balBefore - $amount;
            $pdo->prepare('UPDATE users SET balance = :b WHERE id = :id')->execute([':b' => $balAfter, ':id' => $userId]);
            $pdo->exec('COMMIT');
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            $API->disconnect();
            error_log('[bot] bill_pay_ok db error: ' . $e->getMessage());
            botRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => '❌ Gagal potong saldo.', 'show_alert' => true], $cfg);
            return;
        }

        try {
            $addScr = $API->comm('/system/script/add', [
                'name'    => 'PPPoE|' . $qName . '|' . $amount . '|' . $today,
                'comment' => 'DoITWifi source=bot seller=' . $sellerName . ' paid own=' . $today,
                'source'  => ':log info "Queue paid via bot ' . $sellerName . '";',
            ]);
            if (is_array($addScr) && isset($addScr['!trap'])) {
                throw new RuntimeException((string) ($addScr['!trap'][0]['message'] ?? 'Gagal catat script MikroTik'));
            }

            $addrLists = $API->comm('/ip/firewall/address-list/print') ?: [];
            if (is_array($addrLists)) {
                foreach ($addrLists as $al) {
                    $alCmt  = trim((string) ($al['comment'] ?? ''));
                    $alAddr = trim((string) ($al['address'] ?? ''));
                    if (($alCmt === $qName || $alAddr === $host || $alAddr === $target) && !empty($al['.id'])) {
                        $API->comm('/ip/firewall/address-list/remove', ['.id' => $al['.id']]);
                    }
                }
            }

            $cFields = array_map('trim', explode('|', $comment));
            while (count($cFields) < 4) {
                $cFields[] = '';
            }
            $cFields[1] = (string) $parsed['field1'];
            $cFields[2] = $nextDueDate;
            $cFields[3] = 'l';

            $setRes = $API->comm('/queue/simple/set', [
                '.id'     => $qId,
                'comment' => implode(' | ', $cFields),
            ]);
            if (is_array($setRes) && isset($setRes['!trap'])) {
                throw new RuntimeException((string) ($setRes['!trap'][0]['message'] ?? 'Gagal update status queue'));
            }
            $API->disconnect();
        } catch (Throwable $e) {
            $API->disconnect();
            // Refund saldo bila gagal di MikroTik
            try {
                $pdo->exec('BEGIN IMMEDIATE');
                $pdo->prepare('UPDATE users SET balance = balance + :amt WHERE id = :id')->execute([':amt' => $amount, ':id' => $userId]);
                $pdo->exec('COMMIT');
            } catch (Throwable) {
                if ($pdo->inTransaction()) {
                    $pdo->exec('ROLLBACK');
                }
            }
            error_log('[bot] bill_pay_ok router error: ' . $e->getMessage());
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Gagal di MikroTik, saldo dikembalikan.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        $receiptNo = 'KWT-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(2)));
        try {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS seller_billing_logs (
                    id             INTEGER PRIMARY KEY AUTOINCREMENT,
                    receipt_no     TEXT NOT NULL UNIQUE,
                    user_id        INTEGER NOT NULL,
                    seller_name    TEXT NOT NULL,
                    queue_id       TEXT NOT NULL DEFAULT '',
                    customer_name  TEXT NOT NULL,
                    customer_id    TEXT NOT NULL DEFAULT '',
                    target_ip      TEXT NOT NULL DEFAULT '',
                    phone          TEXT NOT NULL DEFAULT '',
                    amount         INTEGER NOT NULL DEFAULT 0,
                    due_date_old   TEXT NOT NULL DEFAULT '',
                    due_date_new   TEXT NOT NULL DEFAULT '',
                    balance_before INTEGER NOT NULL DEFAULT 0,
                    balance_after  INTEGER NOT NULL DEFAULT 0,
                    invoice_url    TEXT NOT NULL DEFAULT '',
                    invoice_pdf    TEXT NOT NULL DEFAULT '',
                    created_at     DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
                )
            ");
            $custId = billingIpSuffix($host);
            $pdo->prepare(
                'INSERT INTO seller_billing_logs
                    (receipt_no, user_id, seller_name, queue_id, customer_name, customer_id,
                     target_ip, phone, amount, due_date_old, due_date_new,
                     balance_before, balance_after, invoice_url, invoice_pdf, created_at)
                 VALUES
                    (:rno, :uid, :sn, :qid, :cn, :cid, :tip, :ph, :amt, :dold, :dnew, :bb, :ba, \'\', \'\', :cat)'
            )->execute([
                ':rno'  => $receiptNo,
                ':uid'  => $userId,
                ':sn'   => $sellerName,
                ':qid'  => $qId,
                ':cn'   => $qName,
                ':cid'  => $custId,
                ':tip'  => $host ?: $target,
                ':ph'   => (string) ($parsed['phone'] ?? ''),
                ':amt'  => $amount,
                ':dold' => (string) $parsed['date'],
                ':dnew' => $nextDueDate,
                ':bb'   => $balBefore,
                ':ba'   => $balAfter,
                ':cat'  => $nowStr,
            ]);
        } catch (Throwable $e) {
            error_log('[bot] seller_billing_logs error: ' . $e->getMessage());
        }

        $doneText = "✅ <b>PEMBAYARAN TAGIHAN SUKSES!</b>\n\n"
            . "🧾 Kwitansi: <code>{$receiptNo}</code>\n"
            . '👤 Pelanggan: <b>' . botEsc($qName) . "</b>\n"
            . '💰 Nominal: <b>Rp ' . number_format($amount, 0, ',', '.') . "</b>\n"
            . "📅 Tempo Baru: <code>{$nextDueDate}</code>\n"
            . '💳 Sisa Saldo: <b>Rp ' . number_format($balAfter, 0, ',', '.') . "</b>\n"
            . "🕒 Waktu: <code>{$nowStr}</code>";

        botRequest('editMessageText', [
            'chat_id'      => $chatId,
            'message_id'   => $msgId,
            'text'         => $doneText,
            'parse_mode'   => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => [
                [['text' => '🔙 Kembali ke Menu', 'callback_data' => 'back_main']],
            ]], JSON_UNESCAPED_UNICODE),
        ], $cfg);

        // Kirim notif ke admin (auto-delete 24 jam) jika dibayar oleh seller non-admin
        if (!$isAdmin) {
            $adminCids = $cfg['admin_chat_ids'] ?? [];
            $admText = "🧾 <b>PEMBAYARAN TAGIHAN VIA BOT</b>\n\n"
                . "Kwitansi: <code>{$receiptNo}</code>\n"
                . 'Pelanggan: <b>' . botEsc($qName) . "</b>\n"
                . 'Nominal: <b>Rp ' . number_format($amount, 0, ',', '.') . "</b>\n"
                . "Tempo Baru: <code>{$nextDueDate}</code>\n"
                . 'Seller: <b>' . botEsc($sellerName) . '</b> (Sisa: Rp ' . number_format($balAfter, 0, ',', '.') . ')';
            foreach ($adminCids as $aCid) {
                $rAdm = botRequest('sendMessage', [
                    'chat_id'    => $aCid,
                    'text'       => $admText,
                    'parse_mode' => 'HTML',
                ], $cfg);
                botTrackSent($rAdm, 'bill_paid_notif', TG_TTL_NOTIFICATION, $cfg, $aCid);
            }
        }

        botRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => '✅ Pembayaran tagihan sukses!'], $cfg);
        return;
    }

    // 2c. SALDO & RIWAYAT (ADMIN & SELLER)
    if ($data === 'menu_history') {
        if (!$user) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Akun belum tertaut.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }
        $uid     = (int) $user['id'];
        $uname   = botEsc((string) $user['username']);
        $balance = number_format((int) ($user['balance'] ?? 0), 0, ',', '.');
        $today   = date('Y-m-d');
        $month   = date('Y-m');

        $tCnt = 0; $tOmset = 0; $tProfit = 0;
        $mCnt = 0; $mOmset = 0; $mProfit = 0;
        $recentVc = [];
        try {
            $stT = $pdo->prepare('SELECT COUNT(*) AS c, COALESCE(SUM(sell_price),0) AS o, COALESCE(SUM(profit),0) AS p FROM seller_voucher_logs WHERE user_id = :u AND substr(created_at,1,10) = :d');
            $stT->execute([':u' => $uid, ':d' => $today]);
            $rt = $stT->fetch(PDO::FETCH_ASSOC) ?: [];
            $tCnt = (int) ($rt['c'] ?? 0); $tOmset = (int) ($rt['o'] ?? 0); $tProfit = (int) ($rt['p'] ?? 0);

            $stM = $pdo->prepare('SELECT COUNT(*) AS c, COALESCE(SUM(sell_price),0) AS o, COALESCE(SUM(profit),0) AS p FROM seller_voucher_logs WHERE user_id = :u AND substr(created_at,1,7) = :m');
            $stM->execute([':u' => $uid, ':m' => $month]);
            $rm = $stM->fetch(PDO::FETCH_ASSOC) ?: [];
            $mCnt = (int) ($rm['c'] ?? 0); $mOmset = (int) ($rm['o'] ?? 0); $mProfit = (int) ($rm['p'] ?? 0);

            $stV = $pdo->prepare('SELECT voucher_code, profile_name, sell_price, created_at FROM seller_voucher_logs WHERE user_id = :u ORDER BY id DESC LIMIT 5');
            $stV->execute([':u' => $uid]);
            $recentVc = $stV->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable) {
            // tabel belum ada
        }

        $recentTp = [];
        try {
            $stTp = $pdo->prepare('SELECT amount, balance_after, message, created_at FROM topup_logs WHERE user_id = :u ORDER BY id DESC LIMIT 5');
            $stTp->execute([':u' => $uid]);
            $recentTp = $stTp->fetchAll(PDO::FETCH_ASSOC) ?: [];
        } catch (Throwable) {
            // tabel belum ada
        }

        $lines = [
            "📊 <b>SALDO &amp; RIWAYAT — {$uname}</b>",
            '━━━━━━━━━━━━━━━━━━━━',
            "💳 Saldo Saat Ini: <b>Rp {$balance}</b>",
            "📅 Hari Ini: <b>{$tCnt} vc</b> · Omset Rp " . number_format($tOmset, 0, ',', '.') . ' · Profit Rp ' . number_format($tProfit, 0, ',', '.'),
            "🗓 Bulan Ini: <b>{$mCnt} vc</b> · Omset Rp " . number_format($mOmset, 0, ',', '.') . ' · Profit Rp ' . number_format($mProfit, 0, ',', '.'),
        ];

        $lines[] = "\n🎟 <b>5 Voucher Terakhir:</b>";
        if ($recentVc === []) {
            $lines[] = '<i>Belum ada transaksi voucher.</i>';
        } else {
            foreach ($recentVc as $v) {
                $lines[] = '• <code>' . botEsc((string) $v['voucher_code']) . '</code> (' . botEsc((string) $v['profile_name']) . ') — Rp ' . number_format((int) $v['sell_price'], 0, ',', '.');
            }
        }

        $lines[] = "\n💰 <b>5 Riwayat Top Up Terakhir:</b>";
        if ($recentTp === []) {
            $lines[] = '<i>Belum ada riwayat top up.</i>';
        } else {
            foreach ($recentTp as $tp) {
                $amt = (int) ($tp['amount'] ?? 0);
                $sign = $amt >= 0 ? '+' : '-';
                $lines[] = "• {$sign}Rp " . number_format(abs($amt), 0, ',', '.') . ' (Saldo: Rp ' . number_format((int) $tp['balance_after'], 0, ',', '.') . ') · <code>' . botEsc(substr((string) $tp['created_at'], 5, 11)) . '</code>';
            }
        }

        botRequest('editMessageText', [
            'chat_id'      => $chatId,
            'message_id'   => $msgId,
            'text'         => implode("\n", $lines),
            'parse_mode'   => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => [
                [['text' => '🔄 Refresh', 'callback_data' => 'menu_history'], ['text' => '🔙 Kembali', 'callback_data' => 'back_main']],
            ]], JSON_UNESCAPED_UNICODE),
        ], $cfg);
        botRequest('answerCallbackQuery', ['callback_query_id' => $cbId], $cfg);
        return;
    }

    // 2d. ACC DEPOSIT (ADMIN — DAFTAR ANTREAN REQUEST DEPOSIT)
    if ($data === 'menu_acc_dep') {
        if (!$isAdmin) {
            botRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => '❌ Menu ini khusus admin.', 'show_alert' => true], $cfg);
            return;
        }
        $rows = [];
        try {
            if (function_exists('agendaEnsureTable')) {
                $apdo = agendaEnsureTable();
                $rows = $apdo->query(
                    "SELECT id, ticket_no, customer_name, package_amount, description, created_at
                     FROM agenda_tickets
                     WHERE type = 'deposit' AND status IN ('baru','proses')
                     ORDER BY id DESC LIMIT 10"
                )->fetchAll(PDO::FETCH_ASSOC) ?: [];
            }
        } catch (Throwable $e) {
            error_log('[bot] menu_acc_dep error: ' . $e->getMessage());
        }

        if ($rows === []) {
            botRequest('editMessageText', [
                'chat_id'      => $chatId,
                'message_id'   => $msgId,
                'text'         => "✅ <b>ANTREAN DEPOSIT SELLER</b>\n\nTidak ada permintaan deposit yang menunggu ACC.",
                'parse_mode'   => 'HTML',
                'reply_markup' => json_encode(['inline_keyboard' => [
                    [['text' => '🔄 Refresh', 'callback_data' => 'menu_acc_dep'], ['text' => '🔙 Kembali', 'callback_data' => 'back_main']],
                ]], JSON_UNESCAPED_UNICODE),
            ], $cfg);
            botRequest('answerCallbackQuery', ['callback_query_id' => $cbId], $cfg);
            return;
        }

        $lines = ['✅ <b>ANTREAN DEPOSIT (' . count($rows) . ')</b>', '━━━━━━━━━━━━━━━━━━━━'];
        $kb    = [];
        foreach ($rows as $r) {
            $id  = (int) $r['id'];
            $tNo = botEsc((string) $r['ticket_no']);
            $sn  = botEsc((string) $r['customer_name']);
            $amt = number_format((int) $r['package_amount'], 0, ',', '.');
            $dt  = botEsc(substr((string) $r['created_at'], 5, 11));
            $lines[] = "🎫 <code>{$tNo}</code> · <b>{$sn}</b> — <b>Rp {$amt}</b> ({$dt})";
            $kb[] = [
                ['text' => "✅ ACC {$r['customer_name']} Rp {$amt}", 'callback_data' => "acc_dep_{$id}"],
                ['text' => '❌ Tolak', 'callback_data' => "rej_dep_{$id}"],
            ];
        }
        $kb[] = [
            ['text' => '🔄 Refresh', 'callback_data' => 'menu_acc_dep'],
            ['text' => '🔙 Kembali', 'callback_data' => 'back_main'],
        ];

        botRequest('editMessageText', [
            'chat_id'      => $chatId,
            'message_id'   => $msgId,
            'text'         => implode("\n", $lines),
            'parse_mode'   => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE),
        ], $cfg);
        botRequest('answerCallbackQuery', ['callback_query_id' => $cbId], $cfg);
        return;
    }

    // 2e. AGENDA & INCOME (ADMIN)
    if ($data === 'menu_agenda_income') {
        if (!$isAdmin) {
            botRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => '❌ Menu ini khusus admin.', 'show_alert' => true], $cfg);
            return;
        }
        $sum = ['psb_open' => 0, 'trouble_open' => 0, 'deposit_open' => 0, 'done_total' => 0];
        $openList = [];
        try {
            if (function_exists('agendaEnsureTable')) {
                $apdo = agendaEnsureTable();
                $stC  = $apdo->query("SELECT type, status, COUNT(*) AS cnt FROM agenda_tickets GROUP BY type, status")->fetchAll(PDO::FETCH_ASSOC);
                foreach ($stC as $r) {
                    $tp = (string) $r['type']; $st = (string) $r['status']; $c = (int) $r['cnt'];
                    if (in_array($st, ['baru', 'proses'], true)) {
                        if ($tp === 'psb') $sum['psb_open'] += $c;
                        elseif ($tp === 'trouble') $sum['trouble_open'] += $c;
                        elseif ($tp === 'deposit') $sum['deposit_open'] += $c;
                    } elseif ($st === 'selesai') {
                        $sum['done_total'] += $c;
                    }
                }
                $openList = $apdo->query(
                    "SELECT type, ticket_no, customer_name, package_amount FROM agenda_tickets
                     WHERE status IN ('baru','proses') ORDER BY id DESC LIMIT 4"
                )->fetchAll(PDO::FETCH_ASSOC) ?: [];
            }
        } catch (Throwable) {
            // abaikan
        }

        // Ringkasan Income dari MikroTik /system/script (aman jika offline)
        $incToday = 0; $incMonth = 0; $mtOk = false;
        $API = botConnectMikrotik($cfg);
        if ($API) {
            $mtOk = true;
            try {
                $scripts = $API->comm('/system/script/print', ['.proplist' => 'name,source']) ?: [];
                $todayStr = date('Y-m-d');
                $monthStr = date('Y-m');
                foreach ($scripts as $sc) {
                    $name = (string) ($sc['name'] ?? '');
                    if (str_contains($name, '-|-')) {
                        $p = explode('-|-', $name);
                        if (count($p) >= 4) {
                            $dt  = trim($p[0]);
                            $amt = (int) preg_replace('/\D+/', '', $p[3]);
                            if ($dt === $todayStr) $incToday += $amt;
                            if (str_starts_with($dt, $monthStr)) $incMonth += $amt;
                        }
                    } elseif (str_starts_with($name, 'PPPoE|')) {
                        $p = explode('|', $name);
                        if (count($p) >= 4) {
                            $dt  = trim($p[3]);
                            $amt = (int) preg_replace('/\D+/', '', $p[2]);
                            if ($dt === $todayStr) $incToday += $amt;
                            if (str_starts_with($dt, $monthStr)) $incMonth += $amt;
                        }
                    }
                }
            } finally {
                $API->disconnect();
            }
        }

        $lines = [
            "📋 <b>AGENDA &amp; INCOME</b>",
            '━━━━━━━━━━━━━━━━━━━━',
            "🏠 PSB Aktif: <b>{$sum['psb_open']}</b>",
            "🛠️ Trouble Aktif: <b>{$sum['trouble_open']}</b>",
            "💰 Deposit Pending: <b>{$sum['deposit_open']}</b>",
            "✅ Total Selesai/ACC: <b>{$sum['done_total']}</b>",
            '────────────────────',
            $mtOk
                ? ('💵 Income Hari Ini: <b>Rp ' . number_format($incToday, 0, ',', '.') . "</b>\n💰 Income Bulan Ini: <b>Rp " . number_format($incMonth, 0, ',', '.') . '</b>')
                : '⚠️ <i>Income MikroTik: Router offline</i>',
        ];
        if ($openList !== []) {
            $lines[] = "\n📌 <b>Antrean Terbaru:</b>";
            foreach ($openList as $it) {
                $ico = $it['type'] === 'deposit' ? '💰' : ($it['type'] === 'psb' ? '🏠' : '🛠️');
                $amtLbl = ((int) $it['package_amount']) > 0 ? (' — Rp ' . number_format((int) $it['package_amount'], 0, ',', '.')) : '';
                $lines[] = "• {$ico} <code>" . botEsc((string) $it['ticket_no']) . '</code> ' . botEsc((string) $it['customer_name']) . $amtLbl;
            }
        }
        $kb = [
            [
                ['text' => '✅ ACC Deposit', 'callback_data' => 'menu_acc_dep'],
                ['text' => '🔄 Refresh', 'callback_data' => 'menu_agenda_income'],
            ],
            [
                ['text' => '🔙 Kembali', 'callback_data' => 'back_main'],
            ],
        ];
        botRequest('editMessageText', [
            'chat_id'      => $chatId,
            'message_id'   => $msgId,
            'text'         => implode("\n", $lines),
            'parse_mode'   => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE),
        ], $cfg);
        botRequest('answerCallbackQuery', ['callback_query_id' => $cbId], $cfg);
        return;
    }

    // 3. STARLINK TELEMETRY (ADMIN)
    if ($data === 'pop_starlink') {
        if (!$isAdmin) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Menu ini khusus admin.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }
        $res = botGetStarlinkStatus($cfg);
        $kb  = [[
            ['text' => '🔄 Refresh', 'callback_data' => 'pop_starlink'],
            ['text' => '🔙 Kembali', 'callback_data' => 'back_main'],
        ]];
        botRequest('editMessageText', [
            'chat_id'      => $chatId,
            'message_id'   => $msgId,
            'text'         => $res,
            'parse_mode'   => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE),
        ], $cfg);
        botRequest('answerCallbackQuery', ['callback_query_id' => $cbId], $cfg);
        return;
    }

    // 4a. ACC / TOLAK DEPOSIT BERBASIS TIKET AGENDA (ATOMIC, ANTI DOUBLE-ACC)
    if (str_starts_with($data, 'acc_dep_') || str_starts_with($data, 'rej_dep_')) {
        if (!$isAdmin) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Hanya admin yang dapat memproses deposit.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        $isApprove = str_starts_with($data, 'acc_dep_');
        $ticketId  = (int) substr($data, 8);
        $actor     = $user ? ((string) $user['username'] . ' (Telegram)') : 'Admin (Telegram)';

        if ($ticketId <= 0) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ ID tiket deposit tidak valid.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        try {
            if ($isApprove) {
                $info = agendaApproveDepositTicket($ticketId, $actor, 0);
                $statusMsg = botFormatDepositStatusMessage($info, 'approved', $actor);
                botSyncDepositAdminMessages($info, $statusMsg, $cfg, $chatId, $msgId);

                $targetChatId = trim((string) ($info['chat_id'] ?? ''));
                if ($targetChatId !== '') {
                    $rSel = botRequest('sendMessage', [
                        'chat_id'    => $targetChatId,
                        'text'       => "💰 <b>TOPUP / DEPOSIT BERHASIL (SUKSES)!</b>\n"
                            . 'Tiket: <code>' . botEsc((string) $info['ticket_no']) . "</code>\n"
                            . 'Saldo ditambahkan: <b>Rp ' . number_format((int) $info['amount'], 0, ',', '.') . "</b>\n"
                            . 'Saldo sekarang: <b>Rp ' . number_format((int) $info['balance_after'], 0, ',', '.') . "</b>\n"
                            . 'Disetujui oleh: <b>' . botEsc($actor) . '</b>',
                        'parse_mode' => 'HTML',
                    ], $cfg);
                    botTrackSent($rSel, 'deposit_status', TG_TTL_NOTIFICATION, $cfg, $targetChatId);
                }

                botRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => '✅ Deposit disetujui (SUKSES)!'], $cfg);
            } else {
                $info = agendaRejectDepositTicket($ticketId, $actor, 0);
                $statusMsg = botFormatDepositStatusMessage($info, 'rejected', $actor);
                botSyncDepositAdminMessages($info, $statusMsg, $cfg, $chatId, $msgId);

                $targetChatId = trim((string) ($info['chat_id'] ?? ''));
                if ($targetChatId !== '') {
                    $rSel = botRequest('sendMessage', [
                        'chat_id'    => $targetChatId,
                        'text'       => "❌ <b>Permintaan deposit Anda ditolak oleh admin.</b>\n"
                            . 'Tiket: <code>' . botEsc((string) $info['ticket_no']) . "</code>\n"
                            . 'Nominal: <b>Rp ' . number_format((int) $info['amount'], 0, ',', '.') . "</b>\n"
                            . 'Silakan hubungi admin jika ada kesalahan.',
                        'parse_mode' => 'HTML',
                    ], $cfg);
                    botTrackSent($rSel, 'deposit_status', TG_TTL_NOTIFICATION, $cfg, $targetChatId);
                }

                botRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => 'Permintaan deposit ditolak.'], $cfg);
            }
        } catch (Throwable $e) {
            // Jika tiket sudah diproses via Web / admin lain, sinkronkan tampilan pesan ini agar tombol hilang
            $existing = function_exists('agendaGetTicketById') ? agendaGetTicketById($ticketId, 0) : null;
            if (is_array($existing) && in_array((string) ($existing['status'] ?? ''), ['selesai', 'batal'], true)) {
                $stNow   = (string) $existing['status'] === 'selesai' ? 'approved' : 'rejected';
                $actorDb = trim((string) ($existing['technician'] ?? '')) ?: 'Admin Web';
                $msgSync = botFormatDepositStatusMessage($existing, $stNow, $actorDb);
                botSyncDepositAdminMessages($existing, $msgSync, $cfg, $chatId, $msgId);
                botRequest('answerCallbackQuery', [
                    'callback_query_id' => $cbId,
                    'text'              => $stNow === 'approved'
                        ? 'ℹ️ Tiket ini sudah di-ACC sebelumnya oleh ' . $actorDb . '.'
                        : 'ℹ️ Tiket ini sudah ditolak sebelumnya oleh ' . $actorDb . '.',
                    'show_alert'        => true,
                ], $cfg);
                return;
            }
            error_log('[bot] dep callback error: ' . $e->getMessage());
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ ' . mb_substr($e->getMessage(), 0, 180),
                'show_alert'        => true,
            ], $cfg);
        }
        return;
    }

    // 4b. ACC / TOLAK TOPUP LEGACY (acc_tp_, acc_web_, rej_tp_, rej_web_ — ATOMIC + CEK TIKET)
    if (str_starts_with($data, 'acc_tp_') || str_starts_with($data, 'acc_web_')) {
        if (!$isAdmin) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Hanya admin yang dapat menyetujui topup.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        $isWeb    = str_starts_with($data, 'acc_web_');
        $rest     = substr($data, $isWeb ? 8 : 7); // "{target}_{amount}"
        $lastPos  = strrpos($rest, '_');
        $targetId = $lastPos !== false ? substr($rest, 0, $lastPos) : '';
        $amount   = $lastPos !== false ? (int) substr($rest, $lastPos + 1) : 0;
        $actor    = $user ? ((string) $user['username'] . ' (Telegram)') : 'Admin (Telegram)';

        if ($targetId === '' || $amount <= 0) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Format topup tidak valid.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        try {
            if ($isWeb) {
                $st = $pdo->prepare('SELECT id, username, chat_id, balance FROM users WHERE LOWER(username) = LOWER(:t) LIMIT 1');
            } else {
                $st = $pdo->prepare('SELECT id, username, chat_id, balance FROM users WHERE chat_id = :t LIMIT 1');
            }
            $st->execute([':t' => $targetId]);
            $targetUser = $st->fetch(PDO::FETCH_ASSOC);

            if (!$targetUser) {
                botRequest('answerCallbackQuery', [
                    'callback_query_id' => $cbId,
                    'text'              => '❌ Akun seller tidak ditemukan di database.',
                    'show_alert'        => true,
                ], $cfg);
                return;
            }

            $realName = (string) $targetUser['username'];

            // Cek tiket deposit agenda_tickets terlebih dahulu agar tidak double-ACC dengan Web!
            $openTicket = null;
            $lastTicket = null;
            if (function_exists('agendaEnsureTable')) {
                $apdo = agendaEnsureTable();
                $tSt  = $apdo->prepare(
                    "SELECT * FROM agenda_tickets
                     WHERE type = 'deposit'
                       AND LOWER(customer_name) = LOWER(:u)
                       AND package_amount = :amt
                     ORDER BY CASE status WHEN 'baru' THEN 0 WHEN 'proses' THEN 1 ELSE 2 END, id DESC
                     LIMIT 1"
                );
                $tSt->execute([':u' => $realName, ':amt' => $amount]);
                $lastTicket = $tSt->fetch(PDO::FETCH_ASSOC) ?: null;
                if (is_array($lastTicket) && in_array((string) ($lastTicket['status'] ?? ''), ['baru', 'proses'], true)) {
                    $openTicket = $lastTicket;
                }
            }

            if (is_array($openTicket) && !empty($openTicket['id'])) {
                $info = agendaApproveDepositTicket((int) $openTicket['id'], $actor, 0);
                $statusMsg = botFormatDepositStatusMessage($info, 'approved', $actor);
                botSyncDepositAdminMessages($info, $statusMsg, $cfg, $chatId, $msgId);

                $targetChatId = trim((string) ($info['chat_id'] ?? ''));
                if ($targetChatId !== '') {
                    $rSel = botRequest('sendMessage', [
                        'chat_id'    => $targetChatId,
                        'text'       => "💰 <b>TOPUP / DEPOSIT BERHASIL (SUKSES)!</b>\n"
                            . 'Tiket: <code>' . botEsc((string) $info['ticket_no']) . "</code>\n"
                            . 'Saldo ditambahkan: <b>Rp ' . number_format($amount, 0, ',', '.') . "</b>\n"
                            . 'Saldo sekarang: <b>Rp ' . number_format((int) $info['balance_after'], 0, ',', '.') . '</b>',
                        'parse_mode' => 'HTML',
                    ], $cfg);
                    botTrackSent($rSel, 'deposit_status', TG_TTL_NOTIFICATION, $cfg, $targetChatId);
                }
                botRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => '✅ Topup disetujui.'], $cfg);
                return;
            }

            // Jika tiket sudah berstatus selesai/batal (mis. sudah di-ACC via Web), JANGAN tambah saldo lagi!
            if (is_array($lastTicket) && in_array((string) ($lastTicket['status'] ?? ''), ['selesai', 'batal'], true)) {
                $stNow   = (string) $lastTicket['status'] === 'selesai' ? 'approved' : 'rejected';
                $actorDb = trim((string) ($lastTicket['technician'] ?? '')) ?: 'Admin Web';
                $statusMsg = botFormatDepositStatusMessage($lastTicket, $stNow, $actorDb);
                botSyncDepositAdminMessages($lastTicket, $statusMsg, $cfg, $chatId, $msgId);
                botRequest('answerCallbackQuery', [
                    'callback_query_id' => $cbId,
                    'text'              => $stNow === 'approved'
                        ? 'ℹ️ Request saldo ini sudah di-ACC sebelumnya oleh ' . $actorDb . '.'
                        : 'ℹ️ Request saldo ini sudah ditolak sebelumnya oleh ' . $actorDb . '.',
                    'show_alert'        => true,
                ], $cfg);
                return;
            }

            // Fallback untuk pesan lama yang belum punya tiket agenda_tickets
            $pdo->exec('BEGIN IMMEDIATE');
            $reSt = $pdo->prepare('SELECT id, username, chat_id, balance FROM users WHERE id = :id LIMIT 1');
            $reSt->execute([':id' => (int) $targetUser['id']]);
            $freshUser  = $reSt->fetch(PDO::FETCH_ASSOC);
            $uid        = (int) ($freshUser['id'] ?? $targetUser['id']);
            $saldoAkhir = (int) ($freshUser['balance'] ?? 0) + $amount;

            $pdo->prepare('UPDATE users SET balance = :b WHERE id = :id')
                ->execute([':b' => $saldoAkhir, ':id' => $uid]);

            $pdo->prepare(
                'INSERT INTO topup_logs (user_id, seller_name, amount, balance_after, message, is_read, created_at)
                 VALUES (:uid, :sn, :amt, :after, :msg, 0, :dt)'
            )->execute([
                ':uid'   => $uid,
                ':sn'    => $realName,
                ':amt'   => $amount,
                ':after' => $saldoAkhir,
                ':msg'   => 'Topup ACC via Telegram Bot',
                ':dt'    => date('Y-m-d H:i:s'),
            ]);
            $pdo->exec('COMMIT');

            $targetChatId = trim((string) ($targetUser['chat_id'] ?? ''));
            if ($targetChatId !== '') {
                $rSel = botRequest('sendMessage', [
                    'chat_id'    => $targetChatId,
                    'text'       => "💰 <b>TOPUP BERHASIL (SUKSES)!</b>\n"
                        . 'Saldo ditambahkan: <b>Rp ' . number_format($amount, 0, ',', '.') . "</b>\n"
                        . 'Saldo sekarang: <b>Rp ' . number_format($saldoAkhir, 0, ',', '.') . '</b>',
                    'parse_mode' => 'HTML',
                ], $cfg);
                botTrackSent($rSel, 'deposit_status', TG_TTL_NOTIFICATION, $cfg, $targetChatId);
            }

            botRequest('editMessageText', [
                'chat_id'      => $chatId,
                'message_id'   => $msgId,
                'text'         => '✅ Topup <b>' . botEsc($realName) . '</b> sebesar <b>Rp ' . number_format($amount, 0, ',', '.') . "</b> berhasil!\nSaldo akhir: Rp " . number_format($saldoAkhir, 0, ',', '.'),
                'parse_mode'   => 'HTML',
                'reply_markup' => ['inline_keyboard' => []],
            ], $cfg);
            botRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => '✅ Topup disetujui.'], $cfg);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            error_log('[bot] acc topup error: ' . $e->getMessage());
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Gagal memproses topup di database.',
                'show_alert'        => true,
            ], $cfg);
        }
        return;
    }

    if (str_starts_with($data, 'rej_tp_') || str_starts_with($data, 'rej_web_')) {
        if (!$isAdmin) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Hanya admin yang dapat menolak topup.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        $isWeb    = str_starts_with($data, 'rej_web_');
        $targetId = substr($data, $isWeb ? 8 : 7);
        $actor    = $user ? ((string) $user['username'] . ' (Telegram)') : 'Admin (Telegram)';

        if ($isWeb) {
            $st = $pdo->prepare('SELECT username, chat_id FROM users WHERE LOWER(username) = LOWER(:t) LIMIT 1');
        } else {
            $st = $pdo->prepare('SELECT username, chat_id FROM users WHERE chat_id = :t LIMIT 1');
        }
        $st->execute([':t' => $targetId]);
        $tUser    = $st->fetch(PDO::FETCH_ASSOC);
        $realName = (string) ($tUser['username'] ?? $targetId);

        $synced = function_exists('agendaSyncDepositBySeller')
            ? agendaSyncDepositBySeller($realName, 0, 'batal', $actor)
            : null;

        if (is_array($synced)) {
            $statusMsg = botFormatDepositStatusMessage($synced, 'rejected', $actor);
            botSyncDepositAdminMessages($synced, $statusMsg, $cfg, $chatId, $msgId);
        } else {
            botRequest('editMessageText', [
                'chat_id'      => $chatId,
                'message_id'   => $msgId,
                'text'         => '❌ Permintaan topup <b>' . botEsc($realName) . '</b> telah ditolak.',
                'parse_mode'   => 'HTML',
                'reply_markup' => ['inline_keyboard' => []],
            ], $cfg);
        }

        if ($tUser && !empty($tUser['chat_id'])) {
            $rSel = botRequest('sendMessage', [
                'chat_id'    => (string) $tUser['chat_id'],
                'text'       => '❌ <b>Permintaan topup Anda ditolak oleh admin.</b> Silakan hubungi admin jika ada kesalahan.',
                'parse_mode' => 'HTML',
            ], $cfg);
            botTrackSent($rSel, 'deposit_status', TG_TTL_NOTIFICATION, $cfg, (string) $tUser['chat_id']);
        }
        botRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => 'Permintaan ditolak.'], $cfg);
        return;
    }

    // 5. MONITORING MIKROTIK (ADMIN)
    if (str_starts_with($data, 'pop_')) {
        if (!$isAdmin) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Menu ini khusus admin.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }
        $API = botConnectMikrotik($cfg);
        if (!$API) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Tidak dapat terhubung ke MikroTik.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        $res = 'Nihil.';
        try {
            if ($data === 'pop_pppoe') {
                $all     = $API->comm('/ppp/secret/print') ?: [];
                $active  = $API->comm('/ppp/active/print') ?: [];
                $act     = array_column($active, 'name');
                $off     = 0;
                $listOff = '';
                foreach ($all as $s) {
                    $sName = (string) ($s['name'] ?? '');
                    if ($sName !== '' && !in_array($sName, $act, true)) {
                        $off++;
                        if ($off <= 8) {
                            $listOff .= '• ' . $sName . "\n";
                        }
                    }
                }
                $res = "PPPoE Status\nON: " . count($act) . " | OFF: {$off}\n\nOFFLINE:\n" . ($listOff ?: '-');
            } elseif ($data === 'pop_static') {
                $nw  = $API->comm('/tool/netwatch/print', ['?status' => 'down']) ?: [];
                $res = empty($nw) ? '✅ Semua Static UP' : "❌ Down:\n";
                foreach (array_slice($nw, 0, 10) as $n) {
                    $res .= '• ' . ($n['comment'] ?? $n['host'] ?? '-') . "\n";
                }
            } elseif ($data === 'pop_isolir') {
                $sc      = $API->comm('/ppp/secret/print') ?: [];
                $isoList = [];
                foreach ($sc as $s) {
                    $comment = (string) ($s['comment'] ?? '');
                    if (str_contains($comment, '!')) {
                        $stLabel   = stripos($comment, 'isolir') !== false ? 'isolir' : 'blocked';
                        $isoList[] = '• ' . ($s['name'] ?? '-') . " ({$stLabel})";
                    }
                }
                $fw = $API->comm('/ip/firewall/address-list/print', ['?list' => $cfg['isolation_list']]) ?: [];
                foreach ($fw as $f) {
                    $label     = trim((string) ($f['comment'] ?? '')) ?: (string) ($f['address'] ?? '-');
                    $isoList[] = '• ' . $label . ' (FW)';
                }
                $res = empty($isoList)
                    ? '✅ Tidak ada user terisolir.'
                    : "🚫 ISOLIR LIST (" . count($isoList) . "):\n" . implode("\n", array_slice($isoList, 0, 10));
            } elseif ($data === 'pop_res') {
                $resource = $API->comm('/system/resource/print') ?: [];
                $r        = $resource[0] ?? [];
                $res      = "📊 SYSTEM RESOURCE\n"
                    . 'CPU: ' . ($r['cpu-load'] ?? '-') . '% | Up: ' . ($r['uptime'] ?? '-') . "\n"
                    . 'Model: ' . ($r['board-name'] ?? '-');
            } elseif ($data === 'pop_hsp') {
                $active = $API->comm('/ip/hotspot/active/print') ?: [];
                $res    = '🔥 Hotspot Aktif: ' . count($active) . ' User';
            }
        } finally {
            $API->disconnect();
        }

        // Telegram answerCallbackQuery alert max 200 karakter
        if (mb_strlen($res) > 195) {
            $res = mb_substr($res, 0, 192) . '...';
        }
        botRequest('answerCallbackQuery', [
            'callback_query_id' => $cbId,
            'text'              => strip_tags($res),
            'show_alert'        => true,
        ], $cfg);
        return;
    }

    // 6. ACS MONITORING (ADMIN)
    if ($data === 'acs_all') {
        if (!$isAdmin) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Menu ini khusus admin.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }
        if (!function_exists('curl_init')) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ cURL tidak tersedia di PHP.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }
        $acsUrl = trim((string) ($cfg['acs_url'] ?? ''));
        if ($acsUrl === '') {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ URL ACS belum dikonfigurasi di Settings.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        $endpoint = rtrim($acsUrl, '/');
        if (!str_ends_with($endpoint, '/devices')) {
            $endpoint .= '/devices/';
        }
        $proj = '_productClass,VirtualParameters.get_active_ip,VirtualParameters.rx_power,InternetGatewayDevice.LANDevice.1.WLANConfiguration.1.SSID,_lastInform';

        $ch = curl_init($endpoint . '?projection=' . urlencode($proj));
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_TIMEOUT        => 8,
        ]);
        $acsResponse = curl_exec($ch);
        curl_close($ch);

        $resACS = is_string($acsResponse) ? json_decode($acsResponse, true) : null;
        if (!is_array($resACS) || empty($resACS)) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Data ACS tidak ditemukan / server ACS offline.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        $m   = "📡 <b>DATA PERANGKAT ACS (" . count($resACS) . ")</b>\n\n";
        $now = time();
        foreach ($resACS as $d) {
            $ssid   = $d['InternetGatewayDevice']['LANDevice'][1]['WLANConfiguration'][1]['SSID']['_value'] ?? '-';
            $lastIn = isset($d['_lastInform']) ? strtotime((string) $d['_lastInform']) : 0;
            $status = ($now - $lastIn < 300) ? '🟢 Online' : '🔴 Offline';

            $deviceId = botEsc((string) ($d['_id'] ?? '-'));
            $ip       = botEsc((string) ($d['VirtualParameters']['get_active_ip']['_value'] ?? '-'));
            $ssidEsc  = botEsc((string) $ssid);
            $rx       = botEsc((string) ($d['VirtualParameters']['rx_power']['_value'] ?? '-'));

            $m .= "<b>SN:</b> <code>{$deviceId}</code>\n"
                . "<b>IP:</b> {$ip}\n"
                . "<b>SSID:</b> {$ssidEsc} | <b>RX:</b> {$rx}\n"
                . "<b>Status:</b> {$status}\n---\n";
            if (strlen($m) > 3600) {
                $m .= '<i>...dan perangkat lainnya</i>';
                break;
            }
        }

        botRequest('editMessageText', [
            'chat_id'      => $chatId,
            'message_id'   => $msgId,
            'text'         => $m,
            'parse_mode'   => 'HTML',
            'reply_markup' => json_encode([
                'inline_keyboard' => [[
                    ['text' => '🔄 Refresh', 'callback_data' => 'acs_all'],
                    ['text' => '🔙 Kembali', 'callback_data' => 'back_main'],
                ]],
            ], JSON_UNESCAPED_UNICODE),
        ], $cfg);
        botRequest('answerCallbackQuery', ['callback_query_id' => $cbId], $cfg);
        return;
    }

    // 7. MENU BELI VOUCHER (DARI SQLITE profiles WHERE type='hotspot')
    if ($data === 'menu_vch') {
        if (!$user) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Akun belum tertaut. Kirim /start terlebih dahulu.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        $rates = botGetHotspotPackages($pdo);
        $kb    = [];
        $row   = [];

        foreach ($rates as $r) {
            $row[] = [
                'text'          => '🎟 ' . $r['name'],
                'callback_data' => 'vchbuat_' . $r['id'],
            ];
            if (count($row) === 2) {
                $kb[] = $row;
                $row  = [];
            }
        }
        if (!empty($row)) {
            $kb[] = $row;
        }
        $kb[] = [['text' => '🔙 Kembali', 'callback_data' => 'back_main']];

        $balFmt = number_format((int) ($user['balance'] ?? 0), 0, ',', '.');
        botRequest('editMessageText', [
            'chat_id'      => $chatId,
            'message_id'   => $msgId,
            'text'         => "📋 <b>PILIH PAKET VOUCHER</b>\n💳 Saldo Anda: <b>Rp {$balFmt}</b>",
            'parse_mode'   => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => $kb], JSON_UNESCAPED_UNICODE),
        ], $cfg);
        botRequest('answerCallbackQuery', ['callback_query_id' => $cbId], $cfg);
        return;
    }

    // 8. BUAT VOUCHER HOTSPOT (SQLITE profiles + ATOMIC BALANCE DEDUCTION)
    if (str_starts_with($data, 'vchbuat_')) {
        if (!$user) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Akun tidak terdaftar.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        $pkgId = (int) substr($data, 8);
        $sel   = null;
        foreach (botGetHotspotPackages($pdo) as $r) {
            if ($r['id'] === $pkgId || $r['legacy_id'] === $pkgId) {
                $sel = $r;
                break;
            }
        }

        if ($sel === null) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Paket voucher tidak ditemukan di database.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        $cost   = (int) $sel['cost'];
        $curBal = (int) ($user['balance'] ?? 0);
        if ($curBal < $cost) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Saldo tidak cukup! Saldo: Rp ' . number_format($curBal, 0, ',', '.') . ', Harga: Rp ' . number_format($cost, 0, ',', '.'),
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        $API = botConnectMikrotik($cfg);
        if (!$API) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Tidak dapat terhubung ke MikroTik.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        try {
            $vc = '';
            for ($attempt = 0; $attempt < 15; $attempt++) {
                $cand   = botRandomCode((int) $sel['length'], (string) ($sel['comment_prefix'] ?? ''));
                $exists = $API->comm('/ip/hotspot/user/print', ['?name' => $cand]);
                if (empty($exists)) {
                    $vc = $cand;
                    break;
                }
            }
            if ($vc === '') {
                $API->disconnect();
                botRequest('answerCallbackQuery', [
                    'callback_query_id' => $cbId,
                    'text'              => '❌ Gagal membuat kode voucher unik di MikroTik.',
                    'show_alert'        => true,
                ], $cfg);
                return;
            }

            $limitByte = botLimitBytesToRouterOs((string) $sel['limit_bytes']);
            $payload   = [
                'name'     => $vc,
                'password' => $vc,
                'profile'  => $sel['profile'],
                'comment'  => 'vc-bot|' . $user['username'] . '|' . $sel['amount'] . '|' . date('Y-m-d H:i'),
            ];
            if ($limitByte !== '0') {
                $payload['limit-bytes-total'] = $limitByte;
            }

            $addRes = $API->comm('/ip/hotspot/user/add', $payload);
            if (is_array($addRes) && isset($addRes['!trap'])) {
                $trapMsg = (string) ($addRes['!trap'][0]['message'] ?? 'Error MikroTik');
                $API->disconnect();
                botRequest('answerCallbackQuery', [
                    'callback_query_id' => $cbId,
                    'text'              => '❌ MikroTik menolak: ' . mb_substr($trapMsg, 0, 150),
                    'show_alert'        => true,
                ], $cfg);
                return;
            }

            // Pastikan tabel log tersedia sebelum memulai transaksi SQLite
            try {
                $pdo->exec("
                    CREATE TABLE IF NOT EXISTS seller_voucher_logs (
                        id             INTEGER PRIMARY KEY AUTOINCREMENT,
                        user_id        INTEGER NOT NULL,
                        seller_name    TEXT NOT NULL,
                        profile_id     INTEGER NOT NULL DEFAULT 0,
                        profile_name   TEXT NOT NULL DEFAULT '',
                        profile_code   TEXT NOT NULL DEFAULT '',
                        voucher_code   TEXT NOT NULL,
                        sell_price     INTEGER NOT NULL DEFAULT 0,
                        cost_price     INTEGER NOT NULL DEFAULT 0,
                        profit         INTEGER NOT NULL DEFAULT 0,
                        balance_before INTEGER NOT NULL DEFAULT 0,
                        balance_after  INTEGER NOT NULL DEFAULT 0,
                        limit_bytes    INTEGER NOT NULL DEFAULT 0,
                        validity       TEXT NOT NULL DEFAULT '',
                        created_at     DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
                    )
                ");
            } catch (Throwable $ddlErr) {
                error_log('[bot] seller_voucher_logs ddl error: ' . $ddlErr->getMessage());
            }

            // Potong saldo atomik di SQLite
            $pdo->exec('BEGIN IMMEDIATE');
            $stBal = $pdo->prepare('SELECT balance FROM users WHERE id = :id LIMIT 1');
            $stBal->execute([':id' => (int) $user['id']]);
            $balBefore = (int) $stBal->fetchColumn();

            $stDed = $pdo->prepare('UPDATE users SET balance = balance - :c WHERE id = :id AND balance >= :c2');
            $stDed->execute([':c' => $cost, ':id' => (int) $user['id'], ':c2' => $cost]);
            if ($stDed->rowCount() <= 0) {
                $pdo->exec('ROLLBACK');
                // Hapus voucher yang terlanjur dibuat agar konsisten
                $createdRows = $API->comm('/ip/hotspot/user/print', ['?name' => $vc]);
                if (is_array($createdRows)) {
                    foreach ($createdRows as $cr) {
                        if (!empty($cr['.id'])) {
                            $API->comm('/ip/hotspot/user/remove', ['.id' => $cr['.id']]);
                        }
                    }
                }
                $API->disconnect();
                botRequest('answerCallbackQuery', [
                    'callback_query_id' => $cbId,
                    'text'              => '❌ Saldo tidak mencukupi. Transaksi dibatalkan.',
                    'show_alert'        => true,
                ], $cfg);
                return;
            }

            $sisaBal = max(0, $balBefore - $cost);

            // Catat log voucher agar tampil di Seller Dashboard
            try {
                $pdo->prepare(
                    'INSERT INTO seller_voucher_logs
                        (user_id, seller_name, profile_id, profile_name, profile_code, voucher_code,
                         sell_price, cost_price, profit, balance_before, balance_after, limit_bytes, validity, created_at)
                     VALUES
                        (:uid, :sn, :pid, :pname, :pcode, :vc, :sell, :cost, :profit, :bbef, :baft, :lbytes, :val, :cat)'
                )->execute([
                    ':uid'    => (int) $user['id'],
                    ':sn'     => (string) $user['username'],
                    ':pid'    => (int) $sel['id'],
                    ':pname'  => (string) $sel['name'],
                    ':pcode'  => (string) $sel['profile'],
                    ':vc'     => $vc,
                    ':sell'   => (int) $sel['amount'],
                    ':cost'   => $cost,
                    ':profit' => max(0, (int) $sel['amount'] - $cost),
                    ':bbef'   => $balBefore,
                    ':baft'   => $sisaBal,
                    ':lbytes' => (int) preg_replace('/\D+/', '', (string) ($sel['limit_bytes'] ?? '0')),
                    ':val'    => (string) $sel['validity'],
                    ':cat'    => date('Y-m-d H:i:s'),
                ]);
            } catch (Throwable $logErr) {
                error_log('[bot] seller_voucher_logs insert error: ' . $logErr->getMessage());
            }

            $pdo->exec('COMMIT');
            $API->disconnect();

            $mtDns   = (string) ($cfg['mt_dns'] ?? 'hotspot.local');
            $waText  = "*{$brand}*\nKode: {$vc}\nPaket: {$sel['name']}\nLogin: http://{$mtDns}";
            $dataLbl = $sel['limit_bytes'] !== '' ? ($sel['limit_bytes'] . (ctype_digit($sel['limit_bytes']) ? ' GB' : '')) : 'Unlimited';

            $rVc = botRequest('sendMessage', [
                'chat_id'    => $chatId,
                'text'       => "─── <b>VOUCHER " . botEsc($brand) . "</b> ───\n\n"
                    . "=========================\n"
                    . "🎫 Kode : <code>{$vc}</code>\n"
                    . '📦 Paket: <b>' . botEsc($sel['name']) . "</b>\n"
                    . '📊 Data : <b>' . botEsc($dataLbl) . "</b>\n"
                    . '💰 Harga: <b>Rp ' . number_format($sel['amount'], 0, ',', '.') . "</b>\n"
                    . '🌐 Login: <code>http://' . botEsc($mtDns) . "</code>\n"
                    . '💳 Sisa Saldo: <b>Rp ' . number_format($sisaBal, 0, ',', '.') . "</b>\n\n"
                    . "=========================\n"
                    . "<i>Internet Untuk Kebaikan.</i>\n"
                    . '<i>(Pesan ini otomatis terhapus dalam 30 menit)</i>',
                'parse_mode'   => 'HTML',
                'reply_markup' => json_encode([
                    'inline_keyboard' => [[
                        ['text' => '📤 Share WhatsApp', 'url' => 'https://wa.me/?text=' . urlencode($waText)],
                    ]],
                ], JSON_UNESCAPED_UNICODE),
            ], $cfg);
            // Hasil Voucher Bot otomatis terhapus setelah 30 menit
            botTrackSent($rVc, 'voucher_result', TG_TTL_VOUCHER_RESULT, $cfg, $chatId);
            botRequest('answerCallbackQuery', ['callback_query_id' => $cbId, 'text' => '✅ Voucher berhasil dibuat!'], $cfg);
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            $API->disconnect();
            error_log('[bot] vchbuat error: ' . $e->getMessage());
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Gagal membuat voucher: ' . mb_substr($e->getMessage(), 0, 120),
                'show_alert'        => true,
            ], $cfg);
        }
        return;
    }

    // 9. MENU TOPUP SALDO
    if ($data === 'menu_tp') {
        $btn = [
            [
                ['text' => '💰 Rp 50.000', 'callback_data' => 'req_50000'],
                ['text' => '💰 Rp 100.000', 'callback_data' => 'req_100000'],
            ],
            [
                ['text' => '💰 Rp 200.000', 'callback_data' => 'req_200000'],
                ['text' => '💰 Rp 500.000', 'callback_data' => 'req_500000'],
            ],
            [
                ['text' => '🔙 Kembali', 'callback_data' => 'back_main'],
            ],
        ];
        botRequest('editMessageText', [
            'chat_id'      => $chatId,
            'message_id'   => $msgId,
            'text'         => '💳 <b>Pilih Nominal Topup Saldo:</b>',
            'parse_mode'   => 'HTML',
            'reply_markup' => json_encode(['inline_keyboard' => $btn], JSON_UNESCAPED_UNICODE),
        ], $cfg);
        botRequest('answerCallbackQuery', ['callback_query_id' => $cbId], $cfg);
        return;
    }

    if (str_starts_with($data, 'req_')) {
        if (!$user) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Akun belum tertaut. Kirim /start terlebih dahulu.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        $nom          = (int) substr($data, 4);
        $adminChatIds = $cfg['admin_chat_ids'] ?? [];
        if (!is_array($adminChatIds) || $adminChatIds === []) {
            $rawAdminCid  = trim((string) ($cfg['admin_chat_id'] ?? ''));
            $adminChatIds = array_values(array_unique(array_filter(array_map('trim', explode(',', $rawAdminCid)))));
        }

        if ($nom <= 0 || $adminChatIds === []) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Chat ID Admin belum diatur di Settings.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        $sellerLabel = (string) $user['username'];
        $ticketId    = 0;
        $ticketNo    = '';
        if (function_exists('agendaCreateTicket')) {
            try {
                $dep = agendaCreateTicket([
                    'router_id'      => (int) ($cfg['router_id'] ?? 1),
                    'type'           => 'deposit',
                    'customer_name'  => $sellerLabel,
                    'phone'          => (string) ($user['phone'] ?? ''),
                    'address'        => 'Telegram Chat ID: ' . $chatId,
                    'package_name'   => 'Deposit Saldo Seller',
                    'package_amount' => $nom,
                    'description'    => 'Permintaan deposit via Telegram Bot',
                    'schedule_date'  => date('Y-m-d'),
                    'source'         => 'telegram_bot',
                ]);
                $ticketId = (int) ($dep['id'] ?? 0);
                $ticketNo = (string) ($dep['ticket_no'] ?? '');
            } catch (Throwable $e) {
                error_log('[bot] req deposit agenda error: ' . $e->getMessage());
            }
        }

        $accCb = $ticketId > 0 ? "acc_dep_{$ticketId}" : "acc_tp_{$chatId}_{$nom}";
        $rejCb = $ticketId > 0 ? "rej_dep_{$ticketId}" : "rej_tp_{$chatId}";
        $msgText = "💰 <b>REQ TOPUP (TELEGRAM)</b>\n\n"
            . ($ticketNo !== '' ? '🎫 Tiket: <code>' . botEsc($ticketNo) . "</code>\n" : '')
            . '👤 Seller: <b>' . botEsc($sellerLabel) . "</b> (<code>" . botEsc($chatId) . "</code>)\n"
            . '💵 Nominal: <b>Rp ' . number_format($nom, 0, ',', '.') . "</b>\n"
            . "⏳ Status: <b>Menunggu ACC</b>\n"
            . '🕒 Waktu: <code>' . date('Y-m-d H:i:s') . '</code>';

        $sentMsgs = [];
        $lastErr  = '';
        foreach ($adminChatIds as $aCid) {
            $sendRes = botRequest('sendMessage', [
                'chat_id'      => $aCid,
                'text'         => $msgText,
                'parse_mode'   => 'HTML',
                'reply_markup' => json_encode([
                    'inline_keyboard' => [[
                        ['text' => '✅ Terima', 'callback_data' => $accCb],
                        ['text' => '❌ Tolak', 'callback_data' => $rejCb],
                    ]],
                ], JSON_UNESCAPED_UNICODE),
            ], $cfg);
            if (!empty($sendRes['ok'])) {
                $mid = (int) ($sendRes['result']['message_id'] ?? 0);
                if ($mid > 0) {
                    $sentMsgs[] = [
                        'chat_id'    => (string) ($sendRes['result']['chat']['id'] ?? $aCid),
                        'message_id' => $mid,
                    ];
                }
            } else {
                $lastErr = (string) ($sendRes['description'] ?? 'Gagal kirim ke admin');
            }
        }

        if ($ticketId > 0 && $sentMsgs !== [] && function_exists('agendaSetTicketTgMessages')) {
            agendaSetTicketTgMessages($ticketId, $sentMsgs);
        }
        // Notifikasi request deposit ke admin otomatis dihapus setelah 24 jam
        if ($sentMsgs !== [] && function_exists('tgTrackMessages')) {
            tgTrackMessages($sentMsgs, 'deposit_request', TG_TTL_NOTIFICATION, (int) ($cfg['router_id'] ?? 0));
        }

        if ($sentMsgs !== []) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '✅ Permintaan topup Rp ' . number_format($nom, 0, ',', '.') . ' terkirim ke admin!',
                'show_alert'        => true,
            ], $cfg);
        } else {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Gagal mengirim permintaan ke Telegram admin' . ($lastErr !== '' ? ": {$lastErr}" : '.'),
                'show_alert'        => true,
            ], $cfg);
        }
        return;
    }

    // 10. VOUCHER RUMAHAN / MEMBER (KHUSUS ADMIN)
    if ($data === 'menu_member') {
        if (!$isAdmin) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Menu ini khusus admin.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        $API = botConnectMikrotik($cfg);
        if (!$API) {
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Tidak dapat terhubung ke MikroTik.',
                'show_alert'        => true,
            ], $cfg);
            return;
        }

        try {
            $allProfiles   = $API->comm('/ip/hotspot/user/profile/print');
            $memberProfile = null;
            if (is_array($allProfiles)) {
                foreach ($allProfiles as $profileRow) {
                    $pName = $profileRow['name'] ?? '';
                    if (is_string($pName) && strcasecmp(trim($pName), 'MEMBER') === 0) {
                        $memberProfile = $pName;
                        break;
                    }
                }
            }

            if ($memberProfile === null) {
                $API->disconnect();
                botRequest('answerCallbackQuery', [
                    'callback_query_id' => $cbId,
                    'text'              => '❌ Profile "MEMBER" tidak ditemukan di MikroTik.',
                    'show_alert'        => true,
                ], $cfg);
                return;
            }

            $vc      = botRandomCode(6);
            $comment = 'mb-bot|' . ($user['username'] ?? 'admin') . '|' . date('Y-m-d H:i');

            $API->comm('/ip/hotspot/user/add', [
                'name'     => $vc,
                'password' => $vc,
                'profile'  => $memberProfile,
                'comment'  => $comment,
            ]);

            $check         = $API->comm('/ip/hotspot/user/print', ['?name' => $vc]);
            $voucherExists = false;
            if (is_array($check)) {
                foreach ($check as $row) {
                    if (is_array($row) && (string) ($row['name'] ?? '') === $vc) {
                        $voucherExists = true;
                        break;
                    }
                }
            }
            $API->disconnect();

            if (!$voucherExists) {
                botRequest('answerCallbackQuery', [
                    'callback_query_id' => $cbId,
                    'text'              => '❌ Voucher tidak ditemukan di MikroTik setelah dibuat.',
                    'show_alert'        => true,
                ], $cfg);
                return;
            }

            $mtDns  = (string) ($cfg['mt_dns'] ?? 'hotspot.local');
            $waText = "*{$brand}*\nKode: {$vc}\nPaket: Member\nLogin: http://{$mtDns}";
            $tgRes  = botRequest('sendMessage', [
                'chat_id'    => $chatId,
                'text'       => "─── <b>KODE MEMBER</b> ───\n\n"
                    . "=========================\n"
                    . "🎫 Kode : <code>{$vc}</code>\n"
                    . "📦 Paket: <b>Member</b>\n"
                    . '🌐 Login: <code>http://' . botEsc($mtDns) . "</code>\n"
                    . "<b>Dapat digunakan di semua jaringan " . botEsc($brand) . ".</b>\n\n"
                    . "=========================\n"
                    . "<i>Internet Untuk Kebaikan.</i>\n"
                    . '<i>(Pesan ini otomatis terhapus dalam 30 menit)</i>',
                'parse_mode'   => 'HTML',
                'reply_markup' => json_encode([
                    'inline_keyboard' => [[
                        ['text' => '📤 Share WhatsApp', 'url' => 'https://wa.me/?text=' . urlencode($waText)],
                    ]],
                ], JSON_UNESCAPED_UNICODE),
            ], $cfg);
            // Hasil Voucher Rumahan / Member otomatis terhapus setelah 30 menit
            botTrackSent($tgRes, 'voucher_result', TG_TTL_VOUCHER_RESULT, $cfg, $chatId);

            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => !empty($tgRes['ok']) ? '✅ Voucher Member berhasil dibuat.' : "✅ Voucher dibuat: {$vc}.",
                'show_alert'        => empty($tgRes['ok']),
            ], $cfg);
        } catch (Throwable $e) {
            $API->disconnect();
            error_log('[bot] menu_member error: ' . $e->getMessage());
            botRequest('answerCallbackQuery', [
                'callback_query_id' => $cbId,
                'text'              => '❌ Terjadi kesalahan saat membuat voucher.',
                'show_alert'        => true,
            ], $cfg);
        }
    }
}
