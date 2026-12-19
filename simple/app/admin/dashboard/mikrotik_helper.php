<?php
/**
 * Helper MikroTik & Telegram Settings: ping, save, update, test kirim, konek home, telegram.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../includes/connect.php';

/* ==========================================================
   1. PING - cek apakah host bisa dijangkau & port API terbuka
   ========================================================== */
function mt_ping(string $host, int $port = 8728, int $timeout = 4): array
{
    $host = trim($host);
    // Bersihkan awalan skema (http:// / https://) jika pengguna menempelkan URL
    $host = preg_replace('#^https?://#i', '', $host) ?? $host;
    $host = trim(explode('/', $host, 2)[0]);
    if (preg_match('/^\[?([^\]]+)\]?:(\d{1,5})$/', $host, $m)) {
        $host = trim($m[1]);
        if ($port <= 0 || $port === 8728) {
            $port = max(1, min(65535, (int) $m[2]));
        }
    }
    if ($host === '') {
        return ['ok' => false, 'msg' => 'Host / IP kosong'];
    }

    $port   = ($port > 0 && $port <= 65535) ? $port : 8728;
    $start  = microtime(true);
    $errno  = 0;
    $errstr = '';
    $fp     = @fsockopen($host, $port, $errno, $errstr, $timeout);
    $ms     = round((microtime(true) - $start) * 1000);

    $scope = 'Domain/VPN';
    if (filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
        $isPublic = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        $scope    = $isPublic ? 'IP Publik' : 'IP Lokal';
    }

    if ($fp) {
        fclose($fp);
        return ['ok' => true, 'msg' => "Reachable ({$scope}), port {$port} terbuka", 'latency_ms' => $ms, 'scope' => $scope];
    }
    return ['ok' => false, 'msg' => "Tidak terjangkau ({$scope} {$host}:{$port}): {$errstr} ({$errno})", 'latency_ms' => $ms, 'scope' => $scope];
}

/* ==========================================================
   2. SAVE - tambah perangkat baru
   ========================================================== */
function mt_save(PDO $pdo, array $d): array
{
    $sql = 'INSERT INTO mikrotik_devices
            (name, host, port, username, password, hotspot_dns, mt_dns, acs_url, queue_parent, hotspot_profile, is_active)
            VALUES (:name, :host, :port, :username, :password, :hotspot_dns, :mt_dns, :acs_url, :queue_parent, :hotspot_profile, :is_active)';
    try {
        $st = $pdo->prepare($sql);
        $st->execute(_mt_bind($d));
        return ['ok' => true, 'msg' => 'Perangkat disimpan', 'id' => (int) $pdo->lastInsertId()];
    } catch (PDOException $e) {
        return ['ok' => false, 'msg' => 'Gagal simpan: ' . $e->getMessage()];
    }
}

/* ==========================================================
   3. UPDATE - ubah perangkat yang sudah ada (tanpa menghapus field lain)
   ========================================================== */
function mt_update(PDO $pdo, int $id, array $d): array
{
    try {
        $cur = $pdo->prepare('SELECT * FROM mikrotik_devices WHERE id = ? LIMIT 1');
        $cur->execute([$id]);
        $existing = $cur->fetch(PDO::FETCH_ASSOC);
        if (!$existing) {
            return ['ok' => false, 'msg' => 'Perangkat tidak ditemukan'];
        }

        $merged = array_merge($existing, array_filter($d, static fn($v) => $v !== null));
        // Jangan kosongkan queue_parent / hotspot_profile / name jika form tidak mengirimkannya
        foreach (['name', 'queue_parent', 'hotspot_profile'] as $keepKey) {
            if (!array_key_exists($keepKey, $d)) {
                $merged[$keepKey] = $existing[$keepKey] ?? '';
            }
        }

        $sql = 'UPDATE mikrotik_devices SET
                  name = :name, host = :host, port = :port,
                  username = :username, password = :password,
                  hotspot_dns = :hotspot_dns, mt_dns = :mt_dns, acs_url = :acs_url,
                  queue_parent = :queue_parent, hotspot_profile = :hotspot_profile,
                  is_active = :is_active
                WHERE id = :id';
        $st = $pdo->prepare($sql);
        $st->execute(_mt_bind($merged) + [':id' => $id]);
        return ['ok' => true, 'msg' => 'Konfigurasi MikroTik berhasil disimpan', 'id' => $id];
    } catch (PDOException $e) {
        return ['ok' => false, 'msg' => 'Gagal update: ' . $e->getMessage()];
    }
}

/* ==========================================================
   4. TEST KIRIM - tes login API dan kirim perintah sederhana
   ========================================================== */
function mt_test_kirim(array $dev, string $cmd = '/system/identity/print'): array
{
    $client = _mt_connect($dev);
    if (!$client['ok']) {
        return $client;
    }
    $api = $client['api'];
    $res = $api->comm($cmd);
    $api->disconnect();
    return ['ok' => true, 'msg' => 'Perintah terkirim', 'data' => $res];
}

/* ==========================================================
   5. KONEK HOME - ambil perangkat aktif pertama & cek koneksi
   ========================================================== */
function mt_konek_home(PDO $pdo): array
{
    $activeRid = defined('ROUTER_ID') ? (int) ROUTER_ID : 0;
    if ($activeRid > 0) {
        $st = $pdo->prepare('SELECT * FROM mikrotik_devices WHERE id = ? LIMIT 1');
        $st->execute([$activeRid]);
        $dev = $st->fetch(PDO::FETCH_ASSOC);
    } else {
        $st  = $pdo->query('SELECT * FROM mikrotik_devices WHERE is_active = 1 ORDER BY id ASC LIMIT 1');
        $dev = $st->fetch(PDO::FETCH_ASSOC);
    }
    if (!$dev) {
        return ['ok' => false, 'msg' => 'Tidak ada perangkat aktif'];
    }
    $ping = mt_ping((string) $dev['host'], (int) ($dev['port'] ?: 8728));
    if (!$ping['ok']) {
        return ['ok' => false, 'msg' => $ping['msg'], 'device' => $dev];
    }
    $conn = _mt_connect($dev);
    if (!$conn['ok']) {
        return $conn + ['device' => $dev];
    }
    $conn['api']->disconnect();
    return ['ok' => true, 'msg' => 'Konek ke ' . $dev['host'] . ' berhasil', 'device' => $dev];
}

/* ==========================================================
   6. TELEGRAM HELPERS (simpan & kirim pesan test)
   ========================================================== */
if (!function_exists('tg_settings_schema')) {
    function tg_settings_schema(PDO $pdo): array
    {
        $cols = [];
        try {
            foreach ($pdo->query('PRAGMA table_info(app_settings)')->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $cols[] = (string) ($c['name'] ?? '');
            }
        } catch (Throwable $e) {
            $cols = [];
        }

        if ($cols === []) {
            $pdo->exec('CREATE TABLE IF NOT EXISTS app_settings ("key" TEXT PRIMARY KEY, "value" TEXT)');
            $cols = ['key', 'value'];
        }

        return [
            'key'        => in_array('key', $cols, true) ? 'key' : (in_array('skey', $cols, true) ? 'skey' : $cols[0]),
            'value'      => in_array('value', $cols, true) ? 'value' : (in_array('sval', $cols, true) ? 'sval' : ($cols[1] ?? 'value')),
            'updated_at' => in_array('updated_at', $cols, true),
        ];
    }
}

if (!function_exists('tg_upsert_setting')) {
    function tg_upsert_setting(PDO $pdo, string $key, string $value): void
    {
        $s    = tg_settings_schema($pdo);
        $kCol = $s['key'];
        $vCol = $s['value'];

        $check = $pdo->prepare("SELECT COUNT(*) FROM app_settings WHERE \"{$kCol}\" = :k");
        $check->execute([':k' => $key]);
        $exists = (int) $check->fetchColumn() > 0;

        if ($exists) {
            $sql = $s['updated_at']
                ? "UPDATE app_settings SET \"{$vCol}\" = :v, updated_at = datetime('now', '+7 hours') WHERE \"{$kCol}\" = :k"
                : "UPDATE app_settings SET \"{$vCol}\" = :v WHERE \"{$kCol}\" = :k";
            $pdo->prepare($sql)->execute([':k' => $key, ':v' => $value]);
        } else {
            $sql = $s['updated_at']
                ? "INSERT INTO app_settings (\"{$kCol}\", \"{$vCol}\", updated_at) VALUES (:k, :v, datetime('now', '+7 hours'))"
                : "INSERT INTO app_settings (\"{$kCol}\", \"{$vCol}\") VALUES (:k, :v)";
            $pdo->prepare($sql)->execute([':k' => $key, ':v' => $value]);
        }
    }
}

if (!function_exists('tg_load_config')) {
    function tg_load_config(PDO $pdo, ?int $routerId = null): array
    {
        $map = [];
        try {
            $s    = tg_settings_schema($pdo);
            $kCol = $s['key'];
            $vCol = $s['value'];
            foreach ($pdo->query("SELECT \"{$kCol}\" AS k, \"{$vCol}\" AS v FROM app_settings")->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $map[(string) ($r['k'] ?? '')] = trim((string) ($r['v'] ?? ''));
            }
        } catch (Throwable $e) {
            error_log('tg_load_config: ' . $e->getMessage());
        }

        // Prioritas per-router jika tersedia
        $rid = $routerId ?? (defined('ROUTER_ID') ? (int) ROUTER_ID : 0);
        $rTok = '';
        $rCid = '';
        if ($rid > 0) {
            try {
                if (function_exists('routerEnsureSchema')) {
                    routerEnsureSchema($pdo);
                }
                $stR = $pdo->prepare('SELECT tg_bot_token, tg_chat_id FROM mikrotik_devices WHERE id = ? LIMIT 1');
                $stR->execute([$rid]);
                $rr = $stR->fetch(PDO::FETCH_ASSOC);
                if (is_array($rr)) {
                    $rTok = trim((string) ($rr['tg_bot_token'] ?? ''));
                    $rCid = trim((string) ($rr['tg_chat_id'] ?? ''));
                }
            } catch (Throwable) {
                // abaikan
            }
        }

        $token = $rTok;
        if ($token === '') {
            foreach (['telegram_token', 'telegram_bot_token', 'tg_bot_token'] as $k) {
                if (!empty($map[$k])) {
                    $token = $map[$k];
                    break;
                }
            }
        }

        $chatId = $rCid;
        if ($chatId === '') {
            foreach (['telegram_chat_id', 'tg_admin_chat', 'tg_chat_id', 'chat_id'] as $k) {
                if (!empty($map[$k])) {
                    $chatId = $map[$k];
                    break;
                }
            }
        }

        $token = preg_replace('/^bot/i', '', trim($token)) ?? trim($token);

        $apiBase = !empty($map['telegram_api_url'])
            ? rtrim($map['telegram_api_url'], '/')
            : 'https://api.telegram.org';

        return [
            'token'   => $token,
            'chat_id' => $chatId,
            'api_url' => $apiBase,
        ];
    }
}

if (!function_exists('wa_bot_send_message')) {
    /**
     * Kirim pesan WhatsApp melalui WA Bot Gateway (mendukung Fonnte, Wablas, Whacenter, maupun HTTP JSON/Form webhook umum).
     */
    function wa_bot_send_message(string $endpointUrl, string $token, string $phone, string $message): array
    {
        $url = trim($endpointUrl);
        $tok = trim($token);
        $wa  = preg_replace('/\D+/', '', $phone) ?? '';
        if (str_starts_with($wa, '0')) {
            $wa = '62' . substr($wa, 1);
        } elseif ($wa !== '' && !str_starts_with($wa, '62')) {
            $wa = '62' . $wa;
        }
        if ($url === '' || !preg_match('#^https?://#i', $url)) {
            return ['ok' => false, 'msg' => 'URL WA Bot belum diisi atau tidak valid.'];
        }
        if (strlen($wa) < 9) {
            return ['ok' => false, 'msg' => 'Nomor WhatsApp tujuan tidak valid.'];
        }

        $isFonnte = str_contains(strtolower($url), 'fonnte.com');
        $headers  = ['Accept: application/json', 'User-Agent: DOiTWiFi-WABot/1.0'];
        if ($tok !== '') {
            $headers[] = 'Authorization: ' . $tok;
        }

        if ($isFonnte) {
            $postBody = http_build_query([
                'target'      => $wa,
                'message'     => $message,
                'countryCode' => '62',
            ]);
            $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        } else {
            $postBody = (string) json_encode([
                'target'  => $wa,
                'phone'   => $wa,
                'number'  => $wa,
                'to'      => $wa,
                'message' => $message,
                'text'    => $message,
                'token'   => $tok,
            ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $headers[] = 'Content-Type: application/json';
        }

        $resp = false;
        $code = 0;
        $err  = '';

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch !== false) {
                curl_setopt_array($ch, [
                    CURLOPT_POST           => true,
                    CURLOPT_POSTFIELDS     => $postBody,
                    CURLOPT_HTTPHEADER     => $headers,
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_CONNECTTIMEOUT => 6,
                    CURLOPT_TIMEOUT        => 12,
                    CURLOPT_SSL_VERIFYPEER => false,
                ]);
                $resp = curl_exec($ch);
                $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
                $err  = curl_error($ch);
                curl_close($ch);
            }
        } else {
            $ctx = stream_context_create([
                'http' => [
                    'method'        => 'POST',
                    'header'        => implode("\r\n", $headers) . "\r\n",
                    'content'       => $postBody,
                    'timeout'       => 12,
                    'ignore_errors' => true,
                ],
                'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
            ]);
            $resp = @file_get_contents($url, false, $ctx);
            if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', (string) $http_response_header[0], $m)) {
                $code = (int) $m[1];
            }
        }

        if ($resp === false) {
            return ['ok' => false, 'msg' => 'WA Bot gagal terhubung: ' . ($err ?: 'timeout')];
        }
        $j = json_decode((string) $resp, true);
        if ($code >= 200 && $code < 300) {
            if (is_array($j) && array_key_exists('status', $j) && $j['status'] === false) {
                return ['ok' => false, 'msg' => (string) ($j['reason'] ?? $j['message'] ?? 'WA Bot menolak permintaan.')];
            }
            return ['ok' => true, 'msg' => 'Pesan WhatsApp terkirim ke ' . $wa];
        }
        return ['ok' => false, 'msg' => 'WA Bot HTTP ' . $code . (is_array($j) && !empty($j['message']) ? ': ' . $j['message'] : '')];
    }
}

if (!function_exists('notify_send_email')) {
    /**
     * Kirim notifikasi email HTML ringan via PHP mail().
     */
    function notify_send_email(string $toEmail, string $subject, string $htmlBody, string $brandName = 'DOiTWiFi'): array
    {
        $toEmail = trim($toEmail);
        if ($toEmail === '' || !filter_var($toEmail, FILTER_VALIDATE_EMAIL)) {
            return ['ok' => false, 'msg' => 'Alamat email tidak valid.'];
        }
        if (!function_exists('mail')) {
            return ['ok' => false, 'msg' => 'Fungsi mail() tidak aktif di server ini.'];
        }
        $host    = preg_replace('/[^A-Za-z0-9.\-]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost')) ?: 'localhost';
        $from    = 'noreply@' . $host;
        $safeBr  = preg_replace('/[\r\n]+/', ' ', trim($brandName)) ?: 'DOiTWiFi';
        $safeSub = preg_replace('/[\r\n]+/', ' ', trim($subject)) ?: 'Notifikasi DOiTWiFi';
        $headers = [
            'MIME-Version: 1.0',
            'Content-Type: text/html; charset=UTF-8',
            'From: ' . $safeBr . ' <' . $from . '>',
            'X-Mailer: DOiTWiFi/2.0',
        ];
        $ok = @mail($toEmail, $safeSub, $htmlBody, implode("\r\n", $headers));
        return $ok
            ? ['ok' => true, 'msg' => 'Email terkirim ke ' . $toEmail]
            : ['ok' => false, 'msg' => 'Server belum mengonfigurasi SMTP/sendmail untuk email.'];
    }
}

if (!function_exists('tg_send_message')) {
    function tg_send_message(
        string $token,
        string $chatId,
        string $text,
        array $extra = [],
        string $apiBase = 'https://api.telegram.org',
        int $ttlSeconds = 86400,
        string $category = 'notif',
        int $routerId = 0
    ): array
    {
        $token = trim($token);
        $token = preg_replace('/^bot/i', '', $token) ?? $token;
        $chatIds = array_values(array_unique(array_filter(array_map('trim', explode(',', $chatId)))));

        if ($token === '' || $chatIds === []) {
            return ['ok' => false, 'msg' => 'Bot Token atau Chat ID masih kosong.', 'messages' => []];
        }

        $url          = rtrim($apiBase, '/') . '/bot' . $token . '/sendMessage';
        $lastErr      = '';
        $sentAny      = false;
        $sentMessages = [];

        foreach ($chatIds as $cid) {
            $payload = json_encode(array_merge([
                'chat_id'    => $cid,
                'text'       => $text,
                'parse_mode' => 'HTML',
            ], $extra), JSON_UNESCAPED_UNICODE);

            $resp = false;
            $err  = '';

            if (function_exists('curl_init')) {
                $ch = curl_init($url);
                if ($ch !== false) {
                    $opts = [
                        CURLOPT_POST           => true,
                        CURLOPT_POSTFIELDS     => $payload,
                        CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                        CURLOPT_RETURNTRANSFER => true,
                        CURLOPT_FOLLOWLOCATION => true,
                        CURLOPT_CONNECTTIMEOUT => 6,
                        CURLOPT_TIMEOUT        => 10,
                        CURLOPT_SSL_VERIFYPEER => false,
                        CURLOPT_SSL_VERIFYHOST => 0,
                    ];
                    if (defined('CURL_IPRESOLVE_V4')) {
                        $opts[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
                    }
                    curl_setopt_array($ch, $opts);
                    $resp = curl_exec($ch);
                    $err  = curl_error($ch);
                    curl_close($ch);
                }
            }

            if ($resp === false) {
                $ctx = stream_context_create([
                    'http' => [
                        'method'        => 'POST',
                        'header'        => "Content-Type: application/json\r\n",
                        'content'       => (string) $payload,
                        'timeout'       => 8,
                        'ignore_errors' => true,
                    ],
                    'ssl' => [
                        'verify_peer'      => false,
                        'verify_peer_name' => false,
                    ],
                ]);
                $resp = @file_get_contents($url, false, $ctx);
            }

            if (!is_string($resp) || $resp === '') {
                $lastErr = 'Tidak dapat menghubungi api.telegram.org' . ($err !== '' ? " ($err)" : ' (cek koneksi internet/firewall server)');
                continue;
            }

            $json = json_decode($resp, true);
            if (is_array($json) && !empty($json['ok'])) {
                $sentAny = true;
                $msgId   = (int) ($json['result']['message_id'] ?? 0);
                if ($msgId > 0) {
                    $sentMessages[] = [
                        'chat_id'    => (string) ($json['result']['chat']['id'] ?? $cid),
                        'message_id' => $msgId,
                    ];
                }
            } else {
                $desc    = is_array($json) ? (string) ($json['description'] ?? $resp) : $resp;
                $lastErr = 'Telegram menolak: ' . $desc;
            }
        }

        if ($sentAny) {
            if ($sentMessages !== [] && $ttlSeconds > 0) {
                $cleanupFile = __DIR__ . '/../../../../db/tg_cleanup.php';
                if (!function_exists('tgTrackMessages') && is_file($cleanupFile)) {
                    require_once $cleanupFile;
                }
                if (function_exists('tgTrackMessages')) {
                    tgTrackMessages($sentMessages, $category, $ttlSeconds, $routerId);
                }
            }
            return ['ok' => true, 'msg' => 'Pesan Telegram berhasil terkirim!', 'messages' => $sentMessages];
        }

        return ['ok' => false, 'msg' => $lastErr !== '' ? $lastErr : 'Gagal mengirim pesan Telegram.', 'messages' => []];
    }
}

if (!function_exists('tg_edit_message')) {
    /**
     * Edit pesan Telegram yang sudah terkirim (mis. ubah tombol ACC menjadi status SUKSES/DITOLAK).
     */
    function tg_edit_message(string $token, string $chatId, int $messageId, string $text, array $extra = [], string $apiBase = 'https://api.telegram.org'): array
    {
        $token  = preg_replace('/^bot/i', '', trim($token)) ?? trim($token);
        $chatId = trim($chatId);

        if ($token === '' || $chatId === '' || $messageId <= 0) {
            return ['ok' => false, 'msg' => 'Parameter editMessageText tidak lengkap.'];
        }

        $url     = rtrim($apiBase, '/') . '/bot' . $token . '/editMessageText';
        $payload = json_encode(array_merge([
            'chat_id'    => $chatId,
            'message_id' => $messageId,
            'text'       => $text,
            'parse_mode' => 'HTML',
        ], $extra), JSON_UNESCAPED_UNICODE);

        if ($payload === false) {
            return ['ok' => false, 'msg' => 'Gagal menyusun payload JSON editMessageText.'];
        }

        $resp = false;
        $err  = '';

        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch !== false) {
                $opts = [
                    CURLOPT_POST           => true,
                    CURLOPT_POSTFIELDS     => $payload,
                    CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_CONNECTTIMEOUT => 6,
                    CURLOPT_TIMEOUT        => 10,
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_SSL_VERIFYHOST => 0,
                ];
                if (defined('CURL_IPRESOLVE_V4')) {
                    $opts[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
                }
                curl_setopt_array($ch, $opts);
                $resp = curl_exec($ch);
                $err  = curl_error($ch);
                curl_close($ch);
            }
        }

        if ($resp === false) {
            $ctx = stream_context_create([
                'http' => [
                    'method'        => 'POST',
                    'header'        => "Content-Type: application/json\r\n",
                    'content'       => $payload,
                    'timeout'       => 8,
                    'ignore_errors' => true,
                ],
                'ssl' => [
                    'verify_peer'      => false,
                    'verify_peer_name' => false,
                ],
            ]);
            $resp = @file_get_contents($url, false, $ctx);
        }

        if (!is_string($resp) || $resp === '') {
            return ['ok' => false, 'msg' => 'Tidak dapat menghubungi api.telegram.org' . ($err !== '' ? " ($err)" : '')];
        }

        $json = json_decode($resp, true);
        if (is_array($json) && !empty($json['ok'])) {
            return ['ok' => true, 'msg' => 'Pesan Telegram diperbarui.'];
        }

        $desc = is_array($json) ? (string) ($json['description'] ?? $resp) : $resp;
        if (stripos($desc, 'message is not modified') !== false) {
            return ['ok' => true, 'msg' => 'Pesan Telegram sudah sesuai.'];
        }

        error_log('[tg_edit_message] ' . $desc);
        return ['ok' => false, 'msg' => 'Telegram menolak edit: ' . $desc];
    }
}

if (!function_exists('tg_sync_deposit_status_messages')) {
    /**
     * Sinkronkan status request saldo/deposit ke Telegram (edit pesan admin menjadi SUKSES/DITOLAK
     * + hapus tombol ACC/Tolak + kirim notif ke seller bila chat_id tertaut).
     *
     * @param array<string, mixed> $ticketInfo Hasil dari agendaApproveDepositTicket / agendaRejectDepositTicket
     * @return array{admin_edited: int, admin_notified: bool, seller_notified: bool}
     */
    function tg_sync_deposit_status_messages(
        PDO $pdo,
        array $ticketInfo,
        string $status,
        string $actor = 'Admin Web',
        bool $notifySeller = true
    ): array {
        $result = ['admin_edited' => 0, 'admin_notified' => false, 'seller_notified' => false];
        $rid    = (int) ($ticketInfo['router_id'] ?? 0);
        $tgCfg  = tg_load_config($pdo, $rid > 0 ? $rid : null);
        if ($tgCfg['token'] === '') {
            return $result;
        }

        $isApproved = $status === 'approved' || $status === 'selesai';
        $ticketId   = (int) ($ticketInfo['ticket_id'] ?? $ticketInfo['id'] ?? 0);
        $ticketNo   = htmlspecialchars((string) ($ticketInfo['ticket_no'] ?? '-'), ENT_QUOTES, 'UTF-8');
        $sellerName = htmlspecialchars((string) ($ticketInfo['seller_name'] ?? $ticketInfo['customer_name'] ?? '-'), ENT_QUOTES, 'UTF-8');
        $amount     = max(0, (int) ($ticketInfo['amount'] ?? $ticketInfo['package_amount'] ?? 0));
        $balAfter   = isset($ticketInfo['balance_after']) ? (int) $ticketInfo['balance_after'] : null;
        $actorEsc   = htmlspecialchars($actor !== '' ? $actor : 'Admin Web', ENT_QUOTES, 'UTF-8');
        $waktu      = date('Y-m-d H:i:s');

        if ($isApproved) {
            $adminText = "✅ <b>REQ DEPOSIT SELLER — SUKSES (ACC)</b>\n\n"
                . "🎫 Tiket: <code>{$ticketNo}</code>\n"
                . "👤 Seller: <b>{$sellerName}</b>\n"
                . '💰 Nominal: <b>Rp ' . number_format($amount, 0, ',', '.') . "</b>\n"
                . ($balAfter !== null ? ('💳 Saldo Akhir: <b>Rp ' . number_format($balAfter, 0, ',', '.') . "</b>\n") : '')
                . "📌 Status: <b>SUKSES (DISETUJUI)</b>\n"
                . "🧑‍💼 Oleh: <b>{$actorEsc}</b>\n"
                . "🕒 Waktu: <code>{$waktu}</code>";
        } else {
            $adminText = "❌ <b>REQ DEPOSIT SELLER — DITOLAK (BATAL)</b>\n\n"
                . "🎫 Tiket: <code>{$ticketNo}</code>\n"
                . "👤 Seller: <b>{$sellerName}</b>\n"
                . '💰 Nominal: <b>Rp ' . number_format($amount, 0, ',', '.') . "</b>\n"
                . "📌 Status: <b>DITOLAK (BATAL)</b>\n"
                . "🧑‍💼 Oleh: <b>{$actorEsc}</b>\n"
                . "🕒 Waktu: <code>{$waktu}</code>";
        }

        // Parse daftar pesan admin yang tersimpan pada tiket
        $rawMsgs  = $ticketInfo['tg_messages'] ?? '';
        $msgItems = is_array($rawMsgs)
            ? $rawMsgs
            : (is_string($rawMsgs) && trim($rawMsgs) !== '' ? (json_decode($rawMsgs, true) ?: []) : []);

        $editedAny = false;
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
                $ed = tg_edit_message($tgCfg['token'], $cid, $mid, $adminText, [
                    'reply_markup' => ['inline_keyboard' => []],
                ], $tgCfg['api_url']);
                if (!empty($ed['ok'])) {
                    $result['admin_edited']++;
                    $editedAny = true;
                }
            }
        }

        // Fallback: jika tiket lama belum menyimpan message_id atau gagal edit, kirim pesan status baru ke admin
        if (!$editedAny && $tgCfg['chat_id'] !== '') {
            $fb = tg_send_message($tgCfg['token'], $tgCfg['chat_id'], $adminText, [], $tgCfg['api_url'], 86400, 'deposit_status', $rid);
            $result['admin_notified'] = !empty($fb['ok']);
        }

        // Bersihkan referensi tg_messages setelah disinkronkan
        if ($ticketId > 0 && function_exists('agendaSetTicketTgMessages') && $editedAny) {
            agendaSetTicketTgMessages($ticketId, []);
        }

        // Notifikasi ke seller jika chat_id tertaut
        $sellerCid = trim((string) ($ticketInfo['chat_id'] ?? ''));
        if ($notifySeller && $sellerCid !== '') {
            if ($isApproved) {
                $sellerText = "💰 <b>TOPUP / DEPOSIT BERHASIL (SUKSES)!</b>\n"
                    . "Tiket: <code>{$ticketNo}</code>\n"
                    . 'Saldo ditambahkan: <b>Rp ' . number_format($amount, 0, ',', '.') . "</b>\n"
                    . ($balAfter !== null ? ('Saldo sekarang: <b>Rp ' . number_format($balAfter, 0, ',', '.') . "</b>\n") : '')
                    . "Disetujui oleh: <b>{$actorEsc}</b>";
            } else {
                $sellerText = "❌ <b>Permintaan deposit Anda ditolak oleh admin.</b>\n"
                    . "Tiket: <code>{$ticketNo}</code>\n"
                    . 'Nominal: <b>Rp ' . number_format($amount, 0, ',', '.') . "</b>\n"
                    . 'Silakan hubungi admin jika ada kesalahan.';
            }
            $sr = tg_send_message($tgCfg['token'], $sellerCid, $sellerText, [], $tgCfg['api_url'], 86400, 'deposit_status', $rid);
            $result['seller_notified'] = !empty($sr['ok']);
        }

        return $result;
    }
}

/* ==========================================================
   Internal
   ========================================================== */
function _mt_bind(array $d): array
{
    return [
        ':name'            => (string) ($d['name'] ?? ''),
        ':host'            => trim((string) ($d['host'] ?? '')),
        ':port'            => (int) (($d['port'] ?? 8728) ?: 8728),
        ':username'        => (string) ($d['username'] ?? ''),
        ':password'        => (string) ($d['password'] ?? ''),
        ':hotspot_dns'     => (string) ($d['hotspot_dns'] ?? ''),
        ':mt_dns'          => (string) ($d['mt_dns'] ?? ''),
        ':acs_url'         => (string) ($d['acs_url'] ?? ''),
        ':queue_parent'    => (string) ($d['queue_parent'] ?? ''),
        ':hotspot_profile' => (string) ($d['hotspot_profile'] ?? ''),
        ':is_active'       => (int) ($d['is_active'] ?? 1),
    ];
}

function _mt_connect(array $dev): array
{
    try {
        require_once __DIR__ . '/../../../includes/routeros_api.class.php';
        $api           = new RouterosAPI();
        $api->debug    = false;
        $api->port     = (int) (($dev['port'] ?? 8728) ?: 8728);
        $api->timeout  = 5;
        $api->attempts = 1;

        if (!$api->connect((string) $dev['host'], (string) $dev['username'], (string) $dev['password'])) {
            $extra = $api->error_str ? (' — ' . $api->error_str) : '';
            return [
                'ok'  => false,
                'msg' => 'Login API gagal ke ' . $dev['host'] . ':' . $api->port . $extra . ' (cek user/pass/port/izin API MikroTik)',
            ];
        }
        return ['ok' => true, 'api' => $api];
    } catch (Throwable $e) {
        return ['ok' => false, 'msg' => 'Error koneksi: ' . $e->getMessage()];
    }
}