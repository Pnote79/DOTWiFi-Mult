<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../db/db.php';

if (!function_exists('setting')) {
    /**
     * Ambil satu nilai dari tabel app_settings (key/value).
     */
    function setting(string $key, $default = null)
    {
        static $cache = null;
        if ($cache === null) {
            $cache = [];
            try {
                foreach (db()->query('SELECT key, value FROM app_settings') as $row) {
                    $cache[$row['key']] = $row['value'];
                }
            } catch (Throwable $e) {
                error_log('router-config setting: ' . $e->getMessage());
            }
        }
        return $cache[$key] ?? $default;
    }
}

if (!function_exists('getPaketFromDb')) {
    /**
     * Ambil paket dari tabel profiles (sumber tunggal untuk tampilan & pembelian).
     * $type: 'member' | 'hotspot' | null (semua).
     */
    function getPaketFromDb(?string $type = null): array
    {
        static $all = null;
        if ($all === null) {
            try {
                $all = db()->query(
                    'SELECT id, legacy_id, type, name, profile, validity, amount, margin,
                            quantity, length, limit_bytes, comment_prefix, p_simple
                     FROM profiles
                     ORDER BY type ASC, amount ASC, name ASC'
                )->fetchAll(PDO::FETCH_ASSOC);
            } catch (Throwable $e) {
                error_log('router-config profiles: ' . $e->getMessage());
                $all = [];
            }
        }
        if ($type === null) {
            return $all;
        }
        return array_values(array_filter($all, static fn($r) => $r['type'] === $type));
    }
}

if (!function_exists('getPaketById')) {
    /** Satu paket berdasarkan id (dipakai saat pembelian). */
    function getPaketById(int $id): ?array
    {
        foreach (getPaketFromDb() as $p) {
            if ((int) $p['id'] === $id) {
                return $p;
            }
        }
        return null;
    }
}

/* ---------- Router MikroTik (Multi-Router & Multi-Admin Tenant Aware) ---------- */
$router = [];
try {
    $routersFile = __DIR__ . '/../db/routers.php';
    if (is_file($routersFile)) {
        require_once $routersFile;
        $router = routerResolveActive();
    } else {
        $row = db()->query(
            'SELECT * FROM mikrotik_devices WHERE is_active = 1 ORDER BY id LIMIT 1'
        )->fetch();
        if (is_array($row)) {
            $router = $row;
        }
    }
} catch (Throwable $e) {
    error_log('router-config mikrotik_devices: ' . $e->getMessage());
}

define('ROUTER_ID',       (int)($router['id']            ?? 0));
define('ROUTER_NAME',     $router['name']                ?? '');
define('ROUTER_SLUG',     $router['slug']                ?? '');
define('ROUTER_HOST',     $router['host']                ?? '');
define('ROUTER_PORT',     (int)($router['port']          ?? 8728));
define('ROUTER_USER',     $router['username']            ?? '');
define('ROUTER_PASS',     $router['password']            ?? '');
define('HOTSPOT_DNS',     $router['hotspot_dns']         ?? '');
define('MT_DNS',          $router['mt_dns']              ?? '');
define('ACS_URL',         $router['acs_url']             ?? '');
define('QUEUE_PARENT',    $router['queue_parent']        ?? '');
define('HOTSPOT_PROFILE', $router['hotspot_profile']     ?? '');
define('ROUTER_WA_ADMIN', trim((string) ($router['wa_admin'] ?? '')));

/* ---------- Pengaturan umum (dari app_settings) ---------- */
define('ISOLATION_LIST', setting('isolation_list', ''));
define('ALLOWED_ORIGIN', setting('allowed_origin', ''));
define('DUE_DAY',        (int) setting('due_day', 5));

/* ---------- Pembayaran ---------- */
define('PAY_GATEWAY',       setting('pay_gateway', 'midtrans'));
define('QRIS_AUTO_ENABLED', setting('qris_auto_enabled', '1') === '1');
define('PAY_QR_TTL',        (int) setting('pay_qr_ttl', 900));

/* ---------- Nilai Unik / Kode Unik Pembayaran ---------- */
define('PAY_UNIQUE_ENABLED',      setting('pay_unique_enabled', '1') === '1');
define('PAY_UNIQUE_MIN_AMOUNT',   max(100, (int) setting('pay_unique_min_amount', 1000)));
define('PAY_UNIQUE_VOUCHER_MODE', (string) setting('pay_unique_voucher_mode', 'sub'));
define('PAY_UNIQUE_VOUCHER_MIN',  max(1, (int) setting('pay_unique_voucher_min', 1)));
define('PAY_UNIQUE_VOUCHER_MAX',  max(1, (int) setting('pay_unique_voucher_max', 299)));
define('PAY_UNIQUE_INVOICE_MODE', (string) setting('pay_unique_invoice_mode', 'add'));
define('PAY_UNIQUE_INVOICE_MIN',  max(1, (int) setting('pay_unique_invoice_min', 1)));
define('PAY_UNIQUE_INVOICE_MAX',  max(1, (int) setting('pay_unique_invoice_max', 999)));
define('PAY_UNIQUE_OTHER_MODE',   (string) setting('pay_unique_other_mode', 'add'));
define('PAY_UNIQUE_OTHER_MIN',    max(1, (int) setting('pay_unique_other_min', 1)));
define('PAY_UNIQUE_OTHER_MAX',    max(1, (int) setting('pay_unique_other_max', 999)));

/* ---------- Midtrans ---------- */
define('MIDTRANS_IS_PROD',    setting('midtrans_is_prod', '1') === '1');
define('MIDTRANS_BASE_URL',   setting('midtrans_base_url', 'https://api.midtrans.com'));
define('MIDTRANS_SERVER_KEY', setting('midtrans_server_key', ''));

/* ---------- Tripay (cadangan) ---------- */
define('TRIPAY_BASE_URL',      setting('tripay_base_url', 'https://tripay.co.id/api-sandbox'));
define('TRIPAY_API_KEY',       setting('tripay_api_key', ''));
define('TRIPAY_PRIVATE_KEY',   setting('tripay_private_key', ''));
define('TRIPAY_MERCHANT_CODE', setting('tripay_merchant_code', ''));

/* ---------- Telegram Bot (prioritas per-router jika diisi, fallback global app_settings) ---------- */
$_routerTgTok  = trim((string) ($router['tg_bot_token'] ?? ''));
$_routerTgChat = trim((string) ($router['tg_chat_id'] ?? ''));
$_tgToken = $_routerTgTok !== '' ? $_routerTgTok : trim((string) (
    setting('telegram_token', '')
    ?: setting('telegram_bot_token', '')
    ?: setting('tg_bot_token', '')
));
$_tgChatId = $_routerTgChat !== '' ? $_routerTgChat : trim((string) (
    setting('telegram_chat_id', '')
    ?: setting('telegram_admin_chat', '')
    ?: setting('chat_id', '')
));

define('TELEGRAM_ENABLED',   $_tgToken !== '' && $_tgChatId !== '' && setting('telegram_enabled', '1') !== 'off');
define('TELEGRAM_BOT_TOKEN', $_tgToken);
define('TELEGRAM_CHAT_ID',   $_tgChatId);
define('TELEGRAM_API_URL',   setting('telegram_api_url', 'https://api.telegram.org'));

/**
 * Chat ID tambahan (mis. grup admin / channel), dipisah koma di app_settings:
 *   telegram_extra_chat_ids = -100123,-100456
 */
define(
    'TELEGRAM_EXTRA_CHAT_IDS',
    array_values(array_filter(array_map(
        'trim',
        explode(',', (string) setting('telegram_extra_chat_ids', ''))
    )))
);

/** Notifikasi yang diaktifkan. Set '1' / '0' di app_settings. */
define('TELEGRAM_NOTIFY', [
    'payment_paid'   => setting('telegram_notify_payment_paid', '1') === '1',
    'purchase_new'   => setting('telegram_notify_purchase_new', '1') === '1',
    'voucher_used'   => setting('telegram_notify_voucher_used', '0') === '1',
    'payment_failed' => setting('telegram_notify_payment_failed', '0') === '1',
]);

/** Helper: apakah bot Telegram siap dipakai. */
function telegramReady(): bool
{
    return TELEGRAM_ENABLED && TELEGRAM_BOT_TOKEN !== '' && TELEGRAM_CHAT_ID !== '';
}

$_routerQris = trim((string) ($router['qris_static'] ?? ''));
define('ROUTER_QRIS_STATIC', $_routerQris);
define('QRIS_STATIC_STRING', $_routerQris !== '' ? $_routerQris : setting('qris_static_string', ''));
define('PAYHOOK_WEBHOOK_SECRET', setting('payhook_webhook_secret', ''));
