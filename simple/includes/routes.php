<?php
/**
 * ==========================================================================
 * routes.php — Daftar Route Bersih & Konstanta URL Terpusat (Backend Panel)
 * Path       : simple/includes/routes.php
 * ==========================================================================
 */

declare(strict_types=1);

if (!defined('BASE_URL')) {
    $docRoot = str_replace('\\', '/', (string) realpath((string) ($_SERVER['DOCUMENT_ROOT'] ?? '')));
    $appRoot = str_replace('\\', '/', (string) realpath(__DIR__ . '/..'));
    $base    = ($docRoot !== '' && str_starts_with($appRoot, $docRoot))
        ? substr($appRoot, strlen($docRoot))
        : '/simple';
    define('BASE_URL', rtrim($base, '/'));
}

if (!defined('ROOT_URL')) {
    $parent = str_replace('\\', '/', dirname(BASE_URL));
    define('ROOT_URL', ($parent === '/' || $parent === '.' || $parent === '\\') ? '' : rtrim($parent, '/'));
}

if (!function_exists('panelRoutes')) {
    /**
     * Peta route bersih -> file internal + kebijakan akses.
     *
     * @return array<string, array{file: string, auth: string, json?: bool}>
     */
    function panelRoutes(): array
    {
        return [
            /* Auth */
            'login'    => ['file' => 'login.php',       'auth' => 'public'],
            'register' => ['file' => 'register.php',    'auth' => 'public'],
            'do-login' => ['file' => 'auth/login.php',  'auth' => 'public'],
            'auth'     => ['file' => 'auth/login.php',  'auth' => 'public'],
            'logout'   => ['file' => 'auth/logout.php', 'auth' => 'public'],

            /* Seller */
            'seller'     => ['file' => 'app/seller/dashboard.php', 'auth' => 'seller'],
            'seller/api' => ['file' => 'app/seller/generate.php',  'auth' => 'seller', 'json' => true],

            /* Teknisi & Peta Jaringan (akses untuk teknisi dan admin) */
            'teknisi'     => ['file' => 'app/teknisi/dashboard.php', 'auth' => 'teknisi'],
            'teknisi/api' => ['file' => 'app/teknisi/api.php',       'auth' => 'teknisi', 'json' => true],

            /* Admin Dashboard */
            'admin'          => ['file' => 'app/admin/dashboard/home.php',   'auth' => 'admin'],
            'admin/agenda'   => ['file' => 'app/admin/agenda/index.php',     'auth' => 'admin'],
            'admin/map'      => ['file' => 'app/admin/map/index.php',        'auth' => 'admin'],
            'admin/teknisi'  => ['file' => 'app/admin/teknisi/manage.php',   'auth' => 'admin'],
            'admin/settings' => ['file' => 'app/admin/dashboard/index.php',  'auth' => 'admin'],
            'admin/routers'  => ['file' => 'app/admin/routers/index.php',    'auth' => 'admin'],
            'admin/media'    => ['file' => 'app/admin/media/index.php',      'auth' => 'admin'],
            'admin/backup'   => ['file' => 'app/admin/dashboard/backup.php', 'auth' => 'admin'],
            'admin/update'   => ['file' => 'app/admin/dashboard/update.php', 'auth' => 'admin'],
            'admin/about'    => ['file' => 'app/admin/dashboard/about.php',  'auth' => 'admin'],

            /* Admin Income & Invoice (invoice mendukung tautan publik bertanda-tangan HMAC) */
            'admin/income'  => ['file' => 'app/admin/income/dashboard.php', 'auth' => 'admin'],
            'admin/billing' => ['file' => 'app/admin/income/income.php',    'auth' => 'admin'],
            'invoice'       => ['file' => 'app/admin/income/invoice.php',   'auth' => 'public'],

            /* Admin Hotspot */
            'admin/hotspot/active'   => ['file' => 'app/admin/hotspot/active.php',  'auth' => 'admin'],
            'admin/hotspot/users'    => ['file' => 'app/admin/hotspot/user.php',    'auth' => 'admin'],
            'admin/hotspot/profiles' => ['file' => 'app/admin/hotspot/profile.php', 'auth' => 'admin'],
            'admin/hotspot/hosts'    => ['file' => 'app/admin/hotspot/host.php',    'auth' => 'admin'],
            'admin/hotspot/bindings' => ['file' => 'app/admin/hotspot/binding.php', 'auth' => 'admin'],

            /* Admin MikroTik */
            'admin/pppoe'  => ['file' => 'app/admin/mikrotik/pppoe.php',  'auth' => 'admin'],
            'admin/static' => ['file' => 'app/admin/mikrotik/static.php', 'auth' => 'admin'],
            'admin/acs'    => ['file' => 'app/admin/mikrotik/acs.php',    'auth' => 'admin'],

            /* Admin Payment */
            'admin/orders'  => ['file' => 'app/admin/payment/order.php',   'auth' => 'admin'],
            'admin/gateway' => ['file' => 'app/admin/payment/gateway.php', 'auth' => 'admin'],
            'admin/qris'    => ['file' => 'app/admin/payment/qris.php',    'auth' => 'admin'],

            /* Admin Seller */
            'admin/sellers' => ['file' => 'app/admin/seller/seller.php', 'auth' => 'admin'],

            /* Telegram Bot Webhook (divalidasi dengan X-Telegram-Bot-Api-Secret-Token) */
            'bot/webhook' => ['file' => 'app/admin/bot/webhook.php', 'auth' => 'public', 'json' => true],

            /* Internal JSON APIs (pakai prefix virtual rpc/ agar tidak bentrok dengan folder fisik api/) */
            'rpc/sessions' => ['file' => 'api/sessions.php', 'auth' => 'admin', 'json' => true],
            'rpc/mikrotik' => ['file' => 'api/mikrotik.php', 'auth' => 'admin', 'json' => true],
            'rpc/map'      => ['file' => 'app/teknisi/api.php', 'auth' => 'teknisi', 'json' => true],
            'api/sessions'        => ['file' => 'api/sessions.php',        'auth' => 'admin', 'json' => true],
            'api/mikrotik'        => ['file' => 'api/mikrotik.php',        'auth' => 'admin', 'json' => true],
            'rpc/user-login-info' => ['file' => 'api/user_login_info.php', 'auth' => 'admin', 'json' => true],
            'rpc/seller-chat'     => ['file' => 'api/seller_chat.php',     'auth' => 'admin', 'json' => true],
            'rpc/queue-traffic'   => ['file' => 'app/admin/income/queue_traffic.php', 'auth' => 'admin', 'json' => true],
            'rpc/device-detail'   => ['file' => 'app/admin/mikrotik/device_detail.php', 'auth' => 'admin', 'json' => true],
            'rpc/socks-proxy'     => ['file' => 'app/admin/mikrotik/socks_proxy.php',   'auth' => 'admin'],
            'download-apk'        => ['file' => 'api/download_apk.php',    'auth' => 'public'],
        ];
    }
}

/* ---------- KONSTANTA URL BERSIH ---------- */
if (!defined('URL_LOGIN'))    define('URL_LOGIN',    BASE_URL . '/login');
if (!defined('URL_REGISTER')) define('URL_REGISTER', BASE_URL . '/register');
if (!defined('URL_AUTH'))     define('URL_AUTH',     BASE_URL . '/do-login');
if (!defined('URL_LOGOUT'))   define('URL_LOGOUT',   BASE_URL . '/logout');

if (!defined('URL_HOME'))          define('URL_HOME',          BASE_URL . '/admin');
if (!defined('URL_AGENDA'))        define('URL_AGENDA',        BASE_URL . '/admin/agenda');
if (!defined('URL_MAP'))           define('URL_MAP',           BASE_URL . '/admin/map');
if (!defined('URL_ADMIN_TEKNISI')) define('URL_ADMIN_TEKNISI', BASE_URL . '/admin/teknisi');
if (!defined('URL_TEKNISI'))       define('URL_TEKNISI',       BASE_URL . '/teknisi');
if (!defined('URL_TEKNISI_API'))   define('URL_TEKNISI_API',   BASE_URL . '/teknisi/api');
if (!defined('URL_API_MAP'))         define('URL_API_MAP',         BASE_URL . '/rpc/map');
if (!defined('URL_API_USER_LOGIN'))  define('URL_API_USER_LOGIN',  BASE_URL . '/rpc/user-login-info');
if (!defined('URL_API_SELLER_CHAT'))   define('URL_API_SELLER_CHAT',   BASE_URL . '/rpc/seller-chat');
if (!defined('URL_API_QUEUE_TRAFFIC')) define('URL_API_QUEUE_TRAFFIC', BASE_URL . '/rpc/queue-traffic');
if (!defined('URL_API_DEVICE_DETAIL')) define('URL_API_DEVICE_DETAIL', BASE_URL . '/rpc/device-detail');
if (!defined('URL_API_SOCKS_PROXY'))   define('URL_API_SOCKS_PROXY',   BASE_URL . '/rpc/socks-proxy');
if (!defined('URL_DOWNLOAD_APK'))    define('URL_DOWNLOAD_APK',    BASE_URL . '/download-apk');
if (!defined('URL_SETTINGS'))      define('URL_SETTINGS',      BASE_URL . '/admin/settings');
if (!defined('URL_ROUTERS'))       define('URL_ROUTERS',       BASE_URL . '/admin/routers');
if (!defined('URL_MEDIA'))         define('URL_MEDIA',         BASE_URL . '/admin/media');
if (!defined('URL_BACKUP'))        define('URL_BACKUP',        BASE_URL . '/admin/backup');
if (!defined('URL_UPDATE'))        define('URL_UPDATE',        BASE_URL . '/admin/update');
if (!defined('URL_ABOUT'))         define('URL_ABOUT',         BASE_URL . '/admin/about');

if (!defined('URL_INCOME_DASHBOARD')) define('URL_INCOME_DASHBOARD', BASE_URL . '/admin/income');
if (!defined('URL_INCOME_LIST'))      define('URL_INCOME_LIST',      BASE_URL . '/admin/billing');
if (!defined('URL_INVOICE'))          define('URL_INVOICE',          BASE_URL . '/invoice');

if (!defined('URL_HOTSPOT_ACTIVE'))  define('URL_HOTSPOT_ACTIVE',  BASE_URL . '/admin/hotspot/active');
if (!defined('URL_HOTSPOT_PROFILE')) define('URL_HOTSPOT_PROFILE', BASE_URL . '/admin/hotspot/profiles');
if (!defined('URL_HOTSPOT_USER'))    define('URL_HOTSPOT_USER',    BASE_URL . '/admin/hotspot/users');
if (!defined('URL_HOTSPOT_HOST'))    define('URL_HOTSPOT_HOST',    BASE_URL . '/admin/hotspot/hosts');
if (!defined('URL_HOTSPOT_BINDING')) define('URL_HOTSPOT_BINDING', BASE_URL . '/admin/hotspot/bindings');

if (!defined('URL_VOUCHER_GENERATE')) define('URL_VOUCHER_GENERATE', BASE_URL . '/seller');
if (!defined('URL_SELLER_API'))       define('URL_SELLER_API',       BASE_URL . '/seller/api');

if (!defined('URL_PPPOE'))     define('URL_PPPOE',     BASE_URL . '/admin/pppoe');
if (!defined('URL_STATIC_AP')) define('URL_STATIC_AP', BASE_URL . '/admin/static');
if (!defined('URL_ACS'))       define('URL_ACS',       BASE_URL . '/admin/acs');

if (!defined('URL_SELLER'))  define('URL_SELLER',  BASE_URL . '/admin/sellers');
if (!defined('URL_ORDER'))   define('URL_ORDER',   BASE_URL . '/admin/orders');
if (!defined('URL_GATEWAY'))   define('URL_GATEWAY',   BASE_URL . '/admin/gateway');
if (!defined('URL_QRIS'))      define('URL_QRIS',      BASE_URL . '/admin/gateway');
if (!defined('URL_QRIS_TOOL')) define('URL_QRIS_TOOL', BASE_URL . '/admin/qris');

if (!defined('URL_API_SESSIONS')) define('URL_API_SESSIONS', BASE_URL . '/rpc/sessions');
if (!defined('URL_API_MIKROTIK')) define('URL_API_MIKROTIK', BASE_URL . '/rpc/mikrotik');
if (!defined('URL_BOT_WEBHOOK'))  define('URL_BOT_WEBHOOK',  BASE_URL . '/bot/webhook');

if (!function_exists('backend_asset')) {
    /**
     * URL aset backend (/assets/backend/...) dengan cache-busting filemtime().
     */
    function backend_asset(string $relPath): string
    {
        $clean   = ltrim($relPath, '/');
        $rootUrl = defined('ROOT_URL') ? rtrim((string) ROOT_URL, '/') : '';
        $fsPath  = dirname(__DIR__, 2) . '/assets/backend/' . $clean;
        $ver     = (string) (@filemtime($fsPath) ?: 1);
        return $rootUrl . '/assets/backend/' . $clean . '?v=' . $ver;
    }
}
