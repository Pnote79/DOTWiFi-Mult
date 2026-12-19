<?php
declare(strict_types=1);

/**
 * ==========================================================================
 * tg_cleanup.php — Auto-Delete Queue Pesan & Notifikasi Telegram
 * Path           : db/tg_cleanup.php
 * Database       : storage/app.sqlite (tabel tg_message_log)
 *
 * Aturan TTL:
 *   1. Hasil Voucher Bot (selain menu utama home) : 30 menit (1800 detik)
 *   2. Semua Notifikasi Telegram                  : 24 jam   (86400 detik)
 *   3. KECUALI (tidak di-track / TTL = 0):
 *      - Menu utama Home Bot Telegram
 *      - Hasil pembelian voucher sukses (shop kind='buy')
 *      - Traktir Coffee sukses (coffee_activations lunas)
 * ==========================================================================
 */

require_once __DIR__ . '/db.php';

if (!defined('TG_TTL_VOUCHER_RESULT')) {
    define('TG_TTL_VOUCHER_RESULT', 1800);  // 30 menit
}
if (!defined('TG_TTL_NOTIFICATION')) {
    define('TG_TTL_NOTIFICATION', 86400);   // 24 jam
}

if (!function_exists('tgCleanupEnsureTable')) {
    function tgCleanupEnsureTable(?PDO $pdo = null): PDO
    {
        static $ready = false;
        $pdo = $pdo ?? db();
        if (!$ready) {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS tg_message_log (
                    id         INTEGER PRIMARY KEY AUTOINCREMENT,
                    router_id  INTEGER NOT NULL DEFAULT 0,
                    chat_id    TEXT NOT NULL,
                    message_id INTEGER NOT NULL,
                    category   TEXT NOT NULL DEFAULT 'notif',
                    delete_at  INTEGER NOT NULL,
                    created_at INTEGER NOT NULL
                )
            ");
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_tg_msg_del ON tg_message_log(delete_at)');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_tg_msg_chat ON tg_message_log(chat_id, message_id)');
            $ready = true;
        }
        return $pdo;
    }
}

if (!function_exists('tgTrackMessage')) {
    /**
     * Daftarkan 1 pesan Telegram agar otomatis dihapus setelah $ttlSeconds detik.
     * Jika $ttlSeconds <= 0, pesan TIDAK akan dihapus otomatis (dikecualikan).
     */
    function tgTrackMessage(
        string|int $chatId,
        int $messageId,
        string $category = 'notif',
        int $ttlSeconds = TG_TTL_NOTIFICATION,
        int $routerId = 0,
        ?PDO $pdo = null
    ): void {
        if ($ttlSeconds <= 0 || $messageId <= 0) {
            return;
        }
        $cid = trim((string) $chatId);
        if ($cid === '') {
            return;
        }
        try {
            $db  = tgCleanupEnsureTable($pdo);
            $now = time();
            $st  = $db->prepare(
                'INSERT INTO tg_message_log (router_id, chat_id, message_id, category, delete_at, created_at)
                 VALUES (:rid, :cid, :mid, :cat, :del, :cat_at)'
            );
            $st->execute([
                ':rid'    => max(0, $routerId),
                ':cid'    => $cid,
                ':mid'    => $messageId,
                ':cat'    => mb_substr(trim($category) ?: 'notif', 0, 32),
                ':del'    => $now + $ttlSeconds,
                ':cat_at' => $now,
            ]);
        } catch (Throwable $e) {
            error_log('[tg_cleanup] tgTrackMessage error: ' . $e->getMessage());
        }
    }
}

if (!function_exists('tgTrackMessages')) {
    /**
     * Daftarkan banyak pesan Telegram sekaligus (format [['chat_id' => '...', 'message_id' => 123], ...]).
     *
     * @param array<int, array<string, mixed>> $messages
     */
    function tgTrackMessages(
        array $messages,
        string $category = 'notif',
        int $ttlSeconds = TG_TTL_NOTIFICATION,
        int $routerId = 0,
        ?PDO $pdo = null
    ): void {
        if ($ttlSeconds <= 0 || $messages === []) {
            return;
        }
        foreach ($messages as $m) {
            if (!is_array($m)) {
                continue;
            }
            $cid = trim((string) ($m['chat_id'] ?? ''));
            $mid = (int) ($m['message_id'] ?? 0);
            if ($cid !== '' && $mid > 0) {
                tgTrackMessage($cid, $mid, $category, $ttlSeconds, $routerId, $pdo);
            }
        }
    }
}

if (!function_exists('tgUntrackMessages')) {
    /**
     * Hapus catatan pesan dari antrean cleanup (mis. saat sudah dihapus lebih dulu ketika order lunas).
     *
     * @param array<int, array<string, mixed>> $messages
     */
    function tgUntrackMessages(array $messages, ?PDO $pdo = null): void
    {
        if ($messages === []) {
            return;
        }
        try {
            $db = tgCleanupEnsureTable($pdo);
            $st = $db->prepare('DELETE FROM tg_message_log WHERE chat_id = :cid AND message_id = :mid');
            foreach ($messages as $m) {
                if (!is_array($m)) {
                    continue;
                }
                $cid = trim((string) ($m['chat_id'] ?? ''));
                $mid = (int) ($m['message_id'] ?? 0);
                if ($cid !== '' && $mid > 0) {
                    $st->execute([':cid' => $cid, ':mid' => $mid]);
                }
            }
        } catch (Throwable $e) {
            error_log('[tg_cleanup] tgUntrackMessages error: ' . $e->getMessage());
        }
    }
}

if (!function_exists('tgCleanupResolveBot')) {
    /**
     * Cari token & api_url Telegram untuk sebuah router_id (fallback global app_settings).
     *
     * @return array{token: string, api_url: string}
     */
    function tgCleanupResolveBot(PDO $pdo, int $routerId = 0): array
    {
        static $cache = [];
        if (isset($cache[$routerId])) {
            return $cache[$routerId];
        }

        $token  = '';
        $apiUrl = 'https://api.telegram.org';

        try {
            if ($routerId > 0) {
                $st = $pdo->prepare('SELECT tg_bot_token FROM mikrotik_devices WHERE id = :id LIMIT 1');
                $st->execute([':id' => $routerId]);
                $token = trim((string) ($st->fetchColumn() ?: ''));
            }
            $rows = $pdo->query('SELECT "key" AS k, "value" AS v FROM app_settings')->fetchAll(PDO::FETCH_ASSOC);
            $map  = [];
            foreach ($rows as $r) {
                $map[(string) ($r['k'] ?? '')] = trim((string) ($r['v'] ?? ''));
            }
            if ($token === '') {
                $token = $map['telegram_token'] ?? $map['telegram_bot_token'] ?? $map['tg_bot_token'] ?? '';
            }
            if (!empty($map['telegram_api_url']) && preg_match('#^https?://#i', $map['telegram_api_url'])) {
                $apiUrl = rtrim($map['telegram_api_url'], '/');
            }
        } catch (Throwable $e) {
            error_log('[tg_cleanup] resolveBot error: ' . $e->getMessage());
        }

        $token = preg_replace('/^bot/i', '', trim($token)) ?? trim($token);
        return $cache[$routerId] = ['token' => $token, 'api_url' => $apiUrl];
    }
}

if (!function_exists('tgCleanupDeleteRemote')) {
    /**
     * Panggil Telegram deleteMessage untuk 1 pesan.
     *
     * @return array{ok: bool, removable: bool, error: string}
     */
    function tgCleanupDeleteRemote(string $token, string $apiUrl, string $chatId, int $messageId): array
    {
        if ($token === '' || $chatId === '' || $messageId <= 0) {
            return ['ok' => false, 'removable' => true, 'error' => 'invalid_params'];
        }

        $url     = rtrim($apiUrl, '/') . '/bot' . $token . '/deleteMessage';
        $payload = (string) json_encode([
            'chat_id'    => $chatId,
            'message_id' => $messageId,
        ]);

        $resp = false;
        if (function_exists('curl_init')) {
            $ch = curl_init($url);
            if ($ch !== false) {
                $opts = [
                    CURLOPT_POST           => true,
                    CURLOPT_POSTFIELDS     => $payload,
                    CURLOPT_HTTPHEADER     => ['Content-Type: application/json'],
                    CURLOPT_RETURNTRANSFER => true,
                    CURLOPT_FOLLOWLOCATION => true,
                    CURLOPT_CONNECTTIMEOUT => 4,
                    CURLOPT_TIMEOUT        => 6,
                    CURLOPT_SSL_VERIFYPEER => false,
                    CURLOPT_SSL_VERIFYHOST => 0,
                ];
                if (defined('CURL_IPRESOLVE_V4')) {
                    $opts[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
                }
                curl_setopt_array($ch, $opts);
                $resp = curl_exec($ch);
                curl_close($ch);
            }
        } else {
            $ctx = stream_context_create([
                'http' => [
                    'method'        => 'POST',
                    'header'        => "Content-Type: application/json\r\n",
                    'content'       => $payload,
                    'timeout'       => 6,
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
            return ['ok' => false, 'removable' => false, 'error' => 'empty_response'];
        }

        $json = json_decode($resp, true);
        if (is_array($json) && !empty($json['ok'])) {
            return ['ok' => true, 'removable' => true, 'error' => ''];
        }

        $desc = is_array($json) ? strtolower((string) ($json['description'] ?? '')) : '';
        // Jika pesan sudah terhapus / terlalu lama (>48 jam limit API Telegram) / chat tidak ada -> buang dari antrean
        $isFinal = str_contains($desc, 'message to delete not found')
            || str_contains($desc, "message can't be deleted")
            || str_contains($desc, 'message identifier is not specified')
            || str_contains($desc, 'chat not found')
            || str_contains($desc, 'bot was blocked');

        return ['ok' => false, 'removable' => $isFinal, 'error' => $desc ?: 'api_rejected'];
    }
}

if (!function_exists('tgRunAutoCleanup')) {
    /**
     * Eksekusi penghapusan pesan Telegram yang sudah melewati jadwal delete_at.
     * Dithrottle maksimal 1x per 60 detik kecuali $force = true.
     *
     * @return array{ran: bool, deleted: int, pruned: int, remaining_checked: int}
     */
    function tgRunAutoCleanup(
        ?PDO $pdo = null,
        int $limit = 60,
        bool $force = false,
        ?string $fallbackToken = null,
        ?string $fallbackApiUrl = null
    ): array {
        $res = ['ran' => false, 'deleted' => 0, 'pruned' => 0, 'remaining_checked' => 0];
        $now = time();

        // Throttle 60 detik via file stamp agar tidak membebani request webhook
        $stampDir  = __DIR__ . '/storage';
        $stampFile = $stampDir . '/.tg-cleanup-last';
        if (!$force && is_file($stampFile)) {
            $last = (int) @file_get_contents($stampFile);
            if ($last > 0 && ($now - $last) < 60) {
                return $res;
            }
        }
        if (is_dir($stampDir)) {
            @file_put_contents($stampFile, (string) $now, LOCK_EX);
        }

        try {
            $db  = tgCleanupEnsureTable($pdo);
            $lim = max(1, min(200, $limit));
            $st  = $db->prepare(
                'SELECT id, router_id, chat_id, message_id, category, delete_at
                 FROM tg_message_log
                 WHERE delete_at > 0 AND delete_at <= :now
                 ORDER BY delete_at ASC
                 LIMIT ' . $lim
            );
            $st->execute([':now' => $now]);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);

            $res['ran']               = true;
            $res['remaining_checked'] = count($rows);

            if ($rows === []) {
                return $res;
            }

            $stDel = $db->prepare('DELETE FROM tg_message_log WHERE id = :id');
            foreach ($rows as $row) {
                $rowId   = (int) ($row['id'] ?? 0);
                $rid     = (int) ($row['router_id'] ?? 0);
                $cid     = trim((string) ($row['chat_id'] ?? ''));
                $mid     = (int) ($row['message_id'] ?? 0);
                $delAt   = (int) ($row['delete_at'] ?? 0);

                // Bersihkan entri kadaluarsa > 48 jam melewati jadwal (limit API deleteMessage Telegram)
                if ($delAt > 0 && ($now - $delAt) > 172800) {
                    $stDel->execute([':id' => $rowId]);
                    $res['pruned']++;
                    continue;
                }

                $bot   = tgCleanupResolveBot($db, $rid);
                $token = $bot['token'] !== '' ? $bot['token'] : (string) ($fallbackToken ?? '');
                $api   = $bot['api_url'] !== '' ? $bot['api_url'] : (string) ($fallbackApiUrl ?? 'https://api.telegram.org');

                if ($token === '') {
                    continue;
                }

                $out = tgCleanupDeleteRemote($token, $api, $cid, $mid);
                if ($out['ok']) {
                    $stDel->execute([':id' => $rowId]);
                    $res['deleted']++;
                } elseif ($out['removable']) {
                    $stDel->execute([':id' => $rowId]);
                    $res['pruned']++;
                }
            }
        } catch (Throwable $e) {
            error_log('[tg_cleanup] tgRunAutoCleanup error: ' . $e->getMessage());
        }

        return $res;
    }
}
