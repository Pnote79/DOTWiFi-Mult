<?php
declare(strict_types=1);

/**
 * telegram.php — Notifikasi Telegram otomatis untuk transaksi shop/
 * - Order / Bayar Tagihan Baru (pending QRIS)
 * - Pembayaran Sukses + Kode Voucher / Token Hasil
 * - Kegagalan Settlement (opsional sesuai TELEGRAM_NOTIFY)
 */

if (!defined('TELEGRAM_BOT_TOKEN')) {
    $cfgPath = __DIR__ . '/../config/router-config.php';
    if (is_file($cfgPath)) {
        require_once $cfgPath;
    }
}

function shopTgEsc(string|int|float|null $val): string
{
    return htmlspecialchars((string) ($val ?? ''), ENT_QUOTES, 'UTF-8');
}

function shopTgNormalizeWa(string $phone): string
{
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if (strlen($digits) < 8) {
        return '';
    }
    if (str_starts_with($digits, '0')) {
        return '62' . substr($digits, 1);
    }
    if (!str_starts_with($digits, '62')) {
        return '62' . $digits;
    }
    return $digits;
}

function shopTgBrand(): string
{
    $raw = '';
    if (function_exists('routerContextVal')) {
        $raw = routerContextVal('hotspot_dns', routerContextVal('name', ''));
    }
    if ($raw === '') {
        $raw = (defined('HOTSPOT_DNS') && trim((string) HOTSPOT_DNS) !== '')
            ? trim((string) HOTSPOT_DNS)
            : ((defined('ROUTER_NAME') && trim((string) ROUTER_NAME) !== '') ? trim((string) ROUTER_NAME) : 'KWHotspot');
    }
    return str_replace('@', '', trim($raw)) ?: 'KWHotspot';
}

function shopTgConfig(): array
{
    $token   = defined('TELEGRAM_BOT_TOKEN') ? trim((string) TELEGRAM_BOT_TOKEN) : '';
    $chatRaw = defined('TELEGRAM_CHAT_ID') ? trim((string) TELEGRAM_CHAT_ID) : '';
    $apiUrl  = defined('TELEGRAM_API_URL') ? trim((string) TELEGRAM_API_URL) : '';

    // Fallback baca langsung dari SQLite app_settings jika konstanta belum terisi
    if (($token === '' || $chatRaw === '') && function_exists('db')) {
        try {
            $map = [];
            foreach (db()->query('SELECT "key" AS k, "value" AS v FROM app_settings')->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $map[(string) ($r['k'] ?? '')] = trim((string) ($r['v'] ?? ''));
            }
            if ($token === '') {
                $token = $map['telegram_token'] ?? $map['telegram_bot_token'] ?? $map['tg_bot_token'] ?? '';
            }
            if ($chatRaw === '') {
                $chatRaw = $map['telegram_chat_id'] ?? $map['tg_admin_chat'] ?? $map['chat_id'] ?? '';
            }
            if ($apiUrl === '' && !empty($map['telegram_api_url'])) {
                $apiUrl = $map['telegram_api_url'];
            }
        } catch (Throwable $e) {
            error_log('[shop/telegram] db config load error: ' . $e->getMessage());
        }
    }

    $token = preg_replace('/^bot/i', '', trim($token)) ?? trim($token);
    if ($apiUrl === '' || !preg_match('#^https?://#i', $apiUrl)) {
        $apiUrl = 'https://api.telegram.org';
    } else {
        $apiUrl = rtrim($apiUrl, '/');
    }

    $chats = [];
    foreach (explode(',', $chatRaw) as $cid) {
        $cid = trim($cid);
        if ($cid !== '' && !in_array($cid, $chats, true)) {
            $chats[] = $cid;
        }
    }
    if (defined('TELEGRAM_EXTRA_CHAT_IDS') && is_array(TELEGRAM_EXTRA_CHAT_IDS)) {
        foreach (TELEGRAM_EXTRA_CHAT_IDS as $extra) {
            $extra = trim((string) $extra);
            if ($extra !== '' && !in_array($extra, $chats, true)) {
                $chats[] = $extra;
            }
        }
    }

    return [
        'token'   => $token,
        'chats'   => $chats,
        'api_url' => $apiUrl,
    ];
}

function shopTgNotifyEnabled(string $eventKey): bool
{
    if (defined('TELEGRAM_NOTIFY') && is_array(TELEGRAM_NOTIFY) && array_key_exists($eventKey, TELEGRAM_NOTIFY)) {
        return (bool) TELEGRAM_NOTIFY[$eventKey];
    }
    return $eventKey !== 'payment_failed';
}

function shopTgResolvePaketName(array $order): string
{
    $paketId = (int) ($order['paket_id'] ?? 0);
    if ($paketId > 0 && function_exists('getPaketById')) {
        try {
            $pkt = getPaketById($paketId);
            if (is_array($pkt) && !empty($pkt['name'])) {
                $name = trim((string) $pkt['name']);
                $val  = trim((string) ($pkt['validity'] ?? ''));
                return $val !== '' ? "{$name} ({$val})" : $name;
            }
        } catch (Throwable) {
            // abaikan
        }
    }
    $jenis = strtolower(trim((string) ($order['jenis'] ?? '')));
    if ($jenis === 'member') {
        return 'Paket Member Bulanan';
    }
    if ($jenis === 'hotspot') {
        return 'Voucher Hotspot';
    }
    return 'Tagihan Bulanan';
}

/**
 * Helper HTTP POST ke Telegram Bot API (IPv4-first, tahan SSL bundle Docker, non-fatal).
 */
function shopTgPost(string $method, array $body): ?array
{
    $cfg = shopTgConfig();
    if ($cfg['token'] === '') {
        return null;
    }

    $endpoint    = $cfg['api_url'] . '/bot' . $cfg['token'] . '/' . ltrim($method, '/');
    $jsonPayload = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    $resp = false;
    $err  = '';

    if (function_exists('curl_init')) {
        $ch = curl_init($endpoint);
        if ($ch !== false) {
            $opts = [
                CURLOPT_POST           => true,
                CURLOPT_POSTFIELDS     => $jsonPayload,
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
            $err  = curl_error($ch);
            curl_close($ch);
        }
    }

    if ($resp === false) {
        $ctx = stream_context_create([
            'http' => [
                'method'        => 'POST',
                'header'        => "Content-Type: application/json\r\n",
                'content'       => $jsonPayload,
                'timeout'       => 6,
                'ignore_errors' => true,
            ],
            'ssl' => [
                'verify_peer'      => false,
                'verify_peer_name' => false,
            ],
        ]);
        $resp = @file_get_contents($endpoint, false, $ctx);
    }

    if (!is_string($resp) || $resp === '') {
        error_log('[shop/telegram] ' . $method . ' failed (chat ' . ($body['chat_id'] ?? '-') . '): ' . ($err ?: 'empty response'));
        return null;
    }

    $decoded = json_decode($resp, true);
    if (!is_array($decoded) || empty($decoded['ok'])) {
        $desc = is_array($decoded) ? (string) ($decoded['description'] ?? $resp) : $resp;
        error_log('[shop/telegram] ' . $method . ' rejected (chat ' . ($body['chat_id'] ?? '-') . '): ' . $desc);
        return is_array($decoded) ? $decoded : null;
    }

    return $decoded;
}

/**
 * Kirim pesan Telegram ke seluruh Chat ID tujuan (IPv4-first, tahan SSL bundle Docker, non-fatal).
 * Mengembalikan daftar pesan terkirim: [['chat_id' => '...', 'message_id' => 123], ...]
 *
 * @param int    $ttlSeconds 0 = tidak dihapus otomatis (dikecualikan), >0 = auto-delete setelah N detik
 * @return array<int, array{chat_id: string, message_id: int}>
 */
function shopTgSend(string $htmlMessage, ?array $replyMarkup = null, int $ttlSeconds = 86400, string $category = 'notif', int $routerId = 0): array
{
    $sent = [];
    try {
        $cfg = shopTgConfig();
        if ($cfg['token'] === '' || $cfg['chats'] === []) {
            return [];
        }

        foreach ($cfg['chats'] as $chatId) {
            $body = [
                'chat_id'                  => $chatId,
                'text'                     => $htmlMessage,
                'parse_mode'               => 'HTML',
                'disable_web_page_preview' => true,
            ];
            if ($replyMarkup !== null) {
                $body['reply_markup'] = $replyMarkup;
            }

            $decoded = shopTgPost('sendMessage', $body);
            if (is_array($decoded) && !empty($decoded['ok'])) {
                $msgId = (int) ($decoded['result']['message_id'] ?? 0);
                if ($msgId > 0) {
                    $sent[] = [
                        'chat_id'    => (string) ($decoded['result']['chat']['id'] ?? $chatId),
                        'message_id' => $msgId,
                    ];
                }
            }
        }

        if ($sent !== [] && $ttlSeconds > 0) {
            $cleanupFile = __DIR__ . '/../db/tg_cleanup.php';
            if (!function_exists('tgTrackMessages') && is_file($cleanupFile)) {
                require_once $cleanupFile;
            }
            if (function_exists('tgTrackMessages')) {
                tgTrackMessages($sent, $category, $ttlSeconds, $routerId);
            }
        }
    } catch (Throwable $e) {
        error_log('[shop/telegram] send exception: ' . $e->getMessage());
    }

    return $sent;
}

/**
 * Hapus notifikasi Telegram "Order Baru / Menunggu Pembayaran" untuk order tertentu
 * saat order sudah sukses/dibayar.
 */
function shopTgDeletePendingOrderMessages(array|string $orderOrId): void
{
    try {
        $order   = is_array($orderOrId) ? $orderOrId : [];
        $orderId = is_string($orderOrId)
            ? trim($orderOrId)
            : trim((string) ($order['order_id'] ?? ''));

        $rawMsgs = trim((string) ($order['tg_pending_msgs'] ?? ''));
        if ($rawMsgs === '' && $orderId !== '' && function_exists('orderFindById')) {
            $fresh   = orderFindById($orderId);
            $rawMsgs = trim((string) ($fresh['tg_pending_msgs'] ?? ''));
        }

        if ($rawMsgs === '') {
            return;
        }

        $items = json_decode($rawMsgs, true);
        if (!is_array($items) || $items === []) {
            return;
        }

        foreach ($items as $item) {
            if (!is_array($item)) {
                continue;
            }
            $chatId = trim((string) ($item['chat_id'] ?? ''));
            $msgId  = (int) ($item['message_id'] ?? 0);
            if ($chatId === '' || $msgId <= 0) {
                continue;
            }
            shopTgPost('deleteMessage', [
                'chat_id'    => $chatId,
                'message_id' => $msgId,
            ]);
        }

        $cleanupFile = __DIR__ . '/../db/tg_cleanup.php';
        if (!function_exists('tgUntrackMessages') && is_file($cleanupFile)) {
            require_once $cleanupFile;
        }
        if (function_exists('tgUntrackMessages')) {
            tgUntrackMessages($items);
        }

        if ($orderId !== '' && function_exists('orderUpdate')) {
            orderUpdate($orderId, ['tg_pending_msgs' => '']);
        }
    } catch (Throwable $e) {
        error_log('[shop/telegram] delete pending messages error: ' . $e->getMessage());
    }
}

/**
 * Notifikasi saat ada ORDER BARU atau BAYAR TAGIHAN BARU (QRIS dibuat / status pending).
 * Mengembalikan daftar message_id yang terkirim agar bisa dihapus otomatis saat order lunas.
 *
 * @return array<int, array{chat_id: string, message_id: int}>
 */
function shopNotifyOrderNew(array $order): array
{
    if (!shopTgNotifyEnabled('purchase_new')) {
        return [];
    }

    try {
        $brand    = shopTgBrand();
        $kind     = strtolower(trim((string) ($order['kind'] ?? 'invoice')));
        $jenis    = strtolower(trim((string) ($order['jenis'] ?? '')));
        $orderId  = trim((string) ($order['order_id'] ?? '-'));
        $name     = trim((string) ($order['client_name'] ?? '')) ?: '-';
        $wa       = trim((string) ($order['nowa'] ?? ''));
        $clientId = trim((string) ($order['client_id'] ?? ''));
        $dueDate  = trim((string) ($order['due_date'] ?? ''));
        $total    = (int) ($order['total'] ?? 0);
        $gateway  = strtoupper(trim((string) ($order['gateway'] ?? 'QRIS')));
        $waktu    = date('Y-m-d H:i:s');

        if ($kind === 'topup') {
            $baseAmt = (int) preg_replace('/\D+/', '', (string) ($order['price'] ?? ''));
            $title   = '💳 <b>TOP UP SALDO SELLER (QRIS) — ' . shopTgEsc($brand) . '</b>';
            $lines   = [
                $title,
                '━━━━━━━━━━━━━━━━━━━━',
                '🆔 Order: <code>' . shopTgEsc($orderId) . '</code>',
                '👤 Seller: <b>' . shopTgEsc($name) . '</b>',
                ($wa !== '' ? '📱 WhatsApp: <code>' . shopTgEsc($wa) . '</code>' : ''),
                ($baseAmt > 0 ? '💵 Saldo Masuk: <b>Rp ' . number_format($baseAmt, 0, ',', '.') . '</b>' : ''),
                '💰 Nominal QRIS: <b>Rp ' . number_format($total, 0, ',', '.') . '</b>',
                '💳 Gateway: <b>' . shopTgEsc($gateway) . '</b>',
                '⏳ Status: <b>Menunggu Pembayaran</b>',
                '🕒 Waktu: <code>' . $waktu . '</code>',
            ];
        } elseif ($kind === 'invoice') {
            $title = '🧾 <b>BAYAR TAGIHAN BARU — ' . shopTgEsc($brand) . '</b>';
            $lines = [
                $title,
                '━━━━━━━━━━━━━━━━━━━━',
                '🆔 Order: <code>' . shopTgEsc($orderId) . '</code>',
                '👤 Pelanggan: <b>' . shopTgEsc($name) . '</b>' . ($clientId !== '' ? ' (ID: <code>' . shopTgEsc($clientId) . '</code>)' : ''),
                ($wa !== '' ? '📱 WhatsApp: <code>' . shopTgEsc($wa) . '</code>' : ''),
                ($dueDate !== '' ? '📅 Jatuh Tempo: <b>' . shopTgEsc($dueDate) . '</b>' : ''),
                '💰 Nominal QRIS: <b>Rp ' . number_format($total, 0, ',', '.') . '</b>',
                '💳 Gateway: <b>' . shopTgEsc($gateway) . '</b>',
                '⏳ Status: <b>Menunggu Pembayaran</b>',
                '🕒 Waktu: <code>' . $waktu . '</code>',
            ];
        } else {
            $paketName  = shopTgResolvePaketName($order);
            $jenisLabel = $jenis === 'member' ? 'Member Bulanan' : 'Voucher Hotspot';
            $title      = '🛒 <b>ORDER BARU — ' . shopTgEsc($brand) . '</b>';
            $lines      = [
                $title,
                '━━━━━━━━━━━━━━━━━━━━',
                '🆔 Order: <code>' . shopTgEsc($orderId) . '</code>',
                '👤 Pembeli: <b>' . shopTgEsc($name) . '</b>',
                ($wa !== '' ? '📱 WhatsApp: <code>' . shopTgEsc($wa) . '</code>' : ''),
                '📦 Paket: <b>' . shopTgEsc($paketName) . '</b> (' . shopTgEsc($jenisLabel) . ')',
                '💰 Nominal QRIS: <b>Rp ' . number_format($total, 0, ',', '.') . '</b>',
                '💳 Gateway: <b>' . shopTgEsc($gateway) . '</b>',
                '⏳ Status: <b>Menunggu Pembayaran</b>',
                '🕒 Waktu: <code>' . $waktu . '</code>',
            ];
        }

        $msg = implode("\n", array_values(array_filter($lines, static fn(string $l): bool => $l !== '')));
        // Notifikasi order baru / menunggu pembayaran otomatis dihapus setelah 24 jam
        return shopTgSend($msg, null, 86400, 'order_pending', (int) ($order['router_id'] ?? 0));
    } catch (Throwable $e) {
        error_log('[shop/telegram] shopNotifyOrderNew error: ' . $e->getMessage());
        return [];
    }
}

/**
 * Notifikasi saat ORDER / BAYAR TAGIHAN SUKSES + menyertakan KODE VOUCHER hasilnya.
 * Otomatis menghapus notifikasi pending order sebelumnya di Telegram.
 */
function shopNotifyOrderPaid(array $order, string $voucher, int $paidAmount, string $source = 'gateway'): void
{
    // Hapus pesan notifikasi "Order Baru / Menunggu Pembayaran" secara otomatis saat order lunas
    shopTgDeletePendingOrderMessages($order);

    if (!shopTgNotifyEnabled('payment_paid')) {
        return;
    }

    try {
        $brand    = shopTgBrand();
        $kind     = strtolower(trim((string) ($order['kind'] ?? 'invoice')));
        $jenis    = strtolower(trim((string) ($order['jenis'] ?? '')));
        $orderId  = trim((string) ($order['order_id'] ?? '-'));
        $name     = trim((string) ($order['client_name'] ?? '')) ?: '-';
        $wa       = trim((string) ($order['nowa'] ?? ''));
        $clientId = trim((string) ($order['client_id'] ?? ''));
        $amount   = $paidAmount > 0 ? $paidAmount : (int) ($order['total'] ?? 0);
        $voucher  = trim($voucher);
        $gateway  = strtoupper(trim((string) ($order['gateway'] ?? 'QRIS')));
        $waktu    = date('Y-m-d H:i:s');

        if ($kind === 'topup') {
            $baseAmt = (int) preg_replace('/\D+/', '', (string) ($order['price'] ?? ''));
            $credit  = $baseAmt >= 1000 ? $baseAmt : $amount;
            $title   = '✅ <b>TOP UP SALDO SELLER LUNAS — ' . shopTgEsc($brand) . '</b>';
            $lines   = [
                $title,
                '━━━━━━━━━━━━━━━━━━━━',
                '🆔 Order: <code>' . shopTgEsc($orderId) . '</code>',
                '👤 Seller: <b>' . shopTgEsc($name) . '</b>',
                ($wa !== '' ? '📱 WhatsApp: <code>' . shopTgEsc($wa) . '</code>' : ''),
                '💰 Dibayar QRIS: <b>Rp ' . number_format($amount, 0, ',', '.') . '</b>',
                '💵 Saldo Ditambahkan: <b>+Rp ' . number_format($credit, 0, ',', '.') . '</b>',
                '⚡ Verifikasi: <b>' . shopTgEsc($source) . '</b> (' . shopTgEsc($gateway) . ')',
                '🕒 Waktu: <code>' . $waktu . '</code>',
            ];
            $waText = "*{$brand} — Top Up Saldo Berhasil*\n"
                . "Seller: {$name}\n"
                . 'Saldo Masuk: +Rp ' . number_format($credit, 0, ',', '.') . "\n"
                . 'Order ID: ' . $orderId . "\n"
                . 'Saldo sudah otomatis masuk ke akun Anda.';
        } elseif ($kind === 'invoice') {
            $title = '✅ <b>TAGIHAN LUNAS — ' . shopTgEsc($brand) . '</b>';
            $lines = [
                $title,
                '━━━━━━━━━━━━━━━━━━━━',
                '🆔 Order: <code>' . shopTgEsc($orderId) . '</code>',
                '👤 Pelanggan: <b>' . shopTgEsc($name) . '</b>' . ($clientId !== '' ? ' (ID: <code>' . shopTgEsc($clientId) . '</code>)' : ''),
                ($wa !== '' ? '📱 WhatsApp: <code>' . shopTgEsc($wa) . '</code>' : ''),
                '💰 Dibayar: <b>Rp ' . number_format($amount, 0, ',', '.') . '</b>',
                '🎫 Voucher / Token: <code>' . shopTgEsc($voucher !== '' ? $voucher : '-') . '</code>',
                '⚡ Verifikasi: <b>' . shopTgEsc($source) . '</b> (' . shopTgEsc($gateway) . ')',
                '🕒 Waktu: <code>' . $waktu . '</code>',
            ];
            $waText = "*{$brand} — Pembayaran Tagihan Lunas*\n"
                . "Pelanggan: {$name}\n"
                . 'Nominal: Rp ' . number_format($amount, 0, ',', '.') . "\n"
                . ($voucher !== '' ? "Kode Voucher/Token: {$voucher}\n" : '')
                . 'Terima kasih, layanan internet Anda aktif.';
        } else {
            $paketName  = shopTgResolvePaketName($order);
            $jenisLabel = $jenis === 'member' ? 'Member Bulanan' : 'Voucher Hotspot';
            $title      = '✅ <b>ORDER SUKSES &amp; VOUCHER TERBIT — ' . shopTgEsc($brand) . '</b>';
            $lines      = [
                $title,
                '━━━━━━━━━━━━━━━━━━━━',
                '🆔 Order: <code>' . shopTgEsc($orderId) . '</code>',
                '👤 Pembeli: <b>' . shopTgEsc($name) . '</b>',
                ($wa !== '' ? '📱 WhatsApp: <code>' . shopTgEsc($wa) . '</code>' : ''),
                '📦 Paket: <b>' . shopTgEsc($paketName) . '</b> (' . shopTgEsc($jenisLabel) . ')',
                '💰 Dibayar: <b>Rp ' . number_format($amount, 0, ',', '.') . '</b>',
                '🎫 Kode Voucher: <code>' . shopTgEsc($voucher !== '' ? $voucher : '-') . '</code>',
                '⚡ Verifikasi: <b>' . shopTgEsc($source) . '</b> (' . shopTgEsc($gateway) . ')',
                '🕒 Waktu: <code>' . $waktu . '</code>',
            ];
            $waText = "*{$brand} — Voucher Anda Siap*\n"
                . "Paket: {$paketName}\n"
                . 'Nominal: Rp ' . number_format($amount, 0, ',', '.') . "\n"
                . "Kode Voucher: {$voucher}\n"
                . 'Silakan login di halaman hotspot. Terima kasih!';
        }

        $markup   = null;
        $waDigits = shopTgNormalizeWa($wa);
        if ($waDigits !== '' && $voucher !== '') {
            $markup = [
                'inline_keyboard' => [[
                    [
                        'text' => '📤 Kirim Voucher ke WA Pembeli',
                        'url'  => 'https://wa.me/' . $waDigits . '?text=' . rawurlencode($waText),
                    ],
                ]],
            ];
        }

        $msg = implode("\n", array_values(array_filter($lines, static fn(string $l): bool => $l !== '')));
        // KECUALI: hasil pembelian voucher sukses (kind === 'buy') TIDAK dihapus otomatis (ttl = 0).
        // Notifikasi topup / tagihan lunas tetap dihapus setelah 24 jam.
        $ttl = ($kind === 'buy') ? 0 : 86400;
        $cat = ($kind === 'buy') ? 'voucher_buy_paid' : 'order_paid';
        shopTgSend($msg, $markup, $ttl, $cat, (int) ($order['router_id'] ?? 0));
    } catch (Throwable $e) {
        error_log('[shop/telegram] shopNotifyOrderPaid error: ' . $e->getMessage());
    }
}

/**
 * Notifikasi opsional bila settlement gagal (aktif jika telegram_notify_payment_failed = 1).
 */
function shopNotifyOrderFailed(array $order, string $errorMsg): void
{
    if (!shopTgNotifyEnabled('payment_failed')) {
        return;
    }

    try {
        $brand   = shopTgBrand();
        $orderId = trim((string) ($order['order_id'] ?? '-'));
        $name    = trim((string) ($order['client_name'] ?? '')) ?: '-';
        $total   = (int) ($order['total'] ?? 0);

        $msg = '⚠️ <b>SETTLEMENT GAGAL — ' . shopTgEsc($brand) . "</b>\n"
            . "━━━━━━━━━━━━━━━━━━━━\n"
            . '🆔 Order: <code>' . shopTgEsc($orderId) . "</code>\n"
            . '👤 Pelanggan: <b>' . shopTgEsc($name) . "</b>\n"
            . '💰 Nominal: <b>Rp ' . number_format($total, 0, ',', '.') . "</b>\n"
            . '❌ Error: <code>' . shopTgEsc(mb_substr($errorMsg, 0, 260)) . "</code>\n"
            . '🕒 Waktu: <code>' . date('Y-m-d H:i:s') . '</code>';

        shopTgSend($msg);
    } catch (Throwable $e) {
        error_log('[shop/telegram] shopNotifyOrderFailed error: ' . $e->getMessage());
    }
}
