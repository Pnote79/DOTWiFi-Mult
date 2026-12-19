<?php
/**
 * Helper MikroTik & Telegram Settings: ping, save, update, test kirim, konek home, telegram.
 */

declare(strict_types=1);

require_once __DIR__ . '/../../../includes/connect.php';

/* ==========================================================
   1. PING - cek apakah host bisa dijangkau & port API terbuka
   ========================================================== */
function mt_ping(string $host, int $port = 8728, int $timeout = 3): array
{
    $host = trim($host);
    if ($host === '') {
        return ['ok' => false, 'msg' => 'Host kosong'];
    }

    $start  = microtime(true);
    $errno  = 0;
    $errstr = '';
    $fp     = @fsockopen($host, $port > 0 ? $port : 8728, $errno, $errstr, $timeout);
    $ms     = round((microtime(true) - $start) * 1000);

    if ($fp) {
        fclose($fp);
        return ['ok' => true, 'msg' => "Reachable, port $port terbuka", 'latency_ms' => $ms];
    }
    return ['ok' => false, 'msg' => "Tidak terjangkau: $errstr ($errno)", 'latency_ms' => $ms];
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
    function tg_load_config(PDO $pdo): array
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

        $token = '';
        foreach (['telegram_token', 'telegram_bot_token', 'tg_bot_token'] as $k) {
            if (!empty($map[$k])) {
                $token = $map[$k];
                break;
            }
        }

        $chatId = '';
        foreach (['telegram_chat_id', 'tg_admin_chat', 'chat_id'] as $k) {
            if (!empty($map[$k])) {
                $chatId = $map[$k];
                break;
            }
        }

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

if (!function_exists('tg_send_message')) {
    function tg_send_message(string $token, string $chatId, string $text, array $extra = [], string $apiBase = 'https://api.telegram.org'): array
    {
        $token = trim($token);
        $token = preg_replace('/^bot/i', '', $token) ?? $token;
        $chatIds = array_values(array_filter(array_map('trim', explode(',', $chatId))));

        if ($token === '' || $chatIds === []) {
            return ['ok' => false, 'msg' => 'Bot Token atau Chat ID masih kosong.'];
        }

        $url     = rtrim($apiBase, '/') . '/bot' . $token . '/sendMessage';
        $lastErr = '';
        $sentAny = false;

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
            } else {
                $desc    = is_array($json) ? (string) ($json['description'] ?? $resp) : $resp;
                $lastErr = 'Telegram menolak: ' . $desc;
            }
        }

        if ($sentAny) {
            return ['ok' => true, 'msg' => 'Pesan Telegram berhasil terkirim!'];
        }

        return ['ok' => false, 'msg' => $lastErr !== '' ? $lastErr : 'Gagal mengirim pesan Telegram.'];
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