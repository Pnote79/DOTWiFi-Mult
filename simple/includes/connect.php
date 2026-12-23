<?php
declare(strict_types=1);

if (!defined('BASE_URL')) {
    $docRoot = str_replace('\\', '/', realpath($_SERVER['DOCUMENT_ROOT']));
    $appRoot = str_replace('\\', '/', realpath(__DIR__ . '/..'));
    $base    = substr($appRoot, strlen($docRoot));
    define('BASE_URL', rtrim($base, '/'));
}
require_once __DIR__ . '/helpers.php';
session_ensure();
require_once __DIR__ . '/../../config/router-config.php';
require_once __DIR__ . '/../../config/router-api.php';

final class Auth
{
    private const MAX_ATTEMPTS = 5;
    private const LOCK_SECONDS = 300;

private const ROUTES = [
    'admin_online'  => '/admin',
    'admin_offline' => '/admin/settings',
    'seller'        => '/seller',
    'teknisi'       => '/teknisi',
];

    /**
     * @return array{ok: bool, error: ?int, role: ?string, online: bool, redirect: ?string}
     */
    public static function attempt(string $username, string $password, string $csrf): array
    {
        session_ensure();

        if (!self::csrfValid($csrf)) {
            return self::fail(3);
        }

        if (self::isLocked()) {
            return self::fail(4);
        }

        $username = trim($username);
        if ($username === '' || $password === '') {
            self::failAttempt();
            return self::fail(1);
        }

        $user = self::findUser($username);

        if (
            !$user
            || (int) $user['is_active'] !== 1
            || !password_verify($password, (string) $user['password_hash'])
        ) {
            self::failAttempt();
            return self::fail(1);
        }

        // Login berhasil: bersihkan counter dan regenerasi session
        unset($_SESSION['login_attempts'], $_SESSION['login_locked_until']);
        session_regenerate_id(true);

        $role = (string) ($user['role'] ?? 'seller');
        $assignedRouterId = (int) ($user['router_id'] ?? 0);
        $isSuperAdmin     = ($role === 'admin') && (((int) ($user['is_superadmin'] ?? 0)) === 1 || $assignedRouterId === 0);

        $_SESSION['sell']               = $user['username'];
        $_SESSION['username']           = $user['username'];
        $_SESSION['user_id']            = (int) $user['id'];
        $_SESSION['role']               = $role;
        $_SESSION['is_superadmin']      = $isSuperAdmin ? 1 : 0;
        $_SESSION['assigned_router_id'] = $assignedRouterId;

        // Pilih router sesuai penugasan admin/seller/teknisi (Multi-Router Tenant)
        $targetRouter = [];
        if (function_exists('routerFindById') && $assignedRouterId > 0) {
            $targetRouter = routerFindById($assignedRouterId) ?? [];
        }
        if (empty($targetRouter) && function_exists('routerResolveActive')) {
            $targetRouter = routerResolveActive();
        }

        $rId   = (int) ($targetRouter['id'] ?? ROUTER_ID);
        $rHost = trim((string) ($targetRouter['host'] ?? ROUTER_HOST));
        $rPort = (int) ($targetRouter['port'] ?? ROUTER_PORT ?: 8728);
        $rUser = (string) ($targetRouter['username'] ?? ROUTER_USER);
        $rPass = (string) ($targetRouter['password'] ?? ROUTER_PASS);

        // Cek router MikroTik milik tenant/user ini
        $online = false;
        if ($rHost !== '' && $rUser !== '' && $rPass !== '') {
            $_SESSION['active_router_id'] = $rId;
            $_SESSION['router_id']        = $rId;
            $_SESSION['router_ip']        = $rHost;
            $_SESSION['router_port']      = $rPort;
            $_SESSION['router_user']      = $rUser;
            $_SESSION['router_pass']      = $rPass;
            $online = self::isRouterOnline($rHost, $rPort);
        } else {
            $_SESSION['active_router_id'] = $rId;
            $_SESSION['router_ip']        = null;
        }
        $_SESSION['mt_status'] = $online ? 'online' : 'offline';

        // =========================
        // REDIRECT
        // =========================
        if ($role === 'admin') {
            $target = self::ROUTES[$online ? 'admin_online' : 'admin_offline'];
        } elseif ($role === 'teknisi') {
            // Teknisi tetap bisa masuk meskipun router sedang offline/gangguan
            $target = self::ROUTES['teknisi'];
        } else {
            if (!$online) {
                // Seller wajib punya router online
                self::destroySession();
                return self::fail(2);
            }
            $target = self::ROUTES['seller'];
        }

        // Catat info perangkat (HP/PC), IP, dan lokasi login
        try {
            $trackerLib = __DIR__ . '/../../db/login_tracker.php';
            if (is_file($trackerLib)) {
                require_once $trackerLib;
                loginTrackerRecord((int) $user['id'], (string) $user['username'], $role, $online);
            }
        } catch (Throwable) {
            // Jangan gagalkan proses login jika pencatatan gagal
        }

        return [
            'ok'       => true,
            'error'    => null,
            'role'     => $role,
            'online'   => $online,
            'redirect' => BASE_URL . $target,
        ];
    }

    /** Logout: hapus session dan cookie. */
    public static function logout(): void
    {
        session_ensure();
        self::destroySession();
    }

    /* ================================================================
     *  PRIVATE
     * ================================================================ */

    private static function findUser(string $username): ?array
    {
        if (function_exists('routerEnsureSchema')) {
            routerEnsureSchema();
        }
        $stmt = db()->prepare(
            'SELECT id, username, password_hash, role, is_active, router_id, is_superadmin
             FROM users
             WHERE username = :username
             LIMIT 1'
        );
        $stmt->execute([':username' => $username]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ?: null;
    }

    private static function csrfValid(string $sent): bool
    {
        $token = (string) ($_SESSION['csrf'] ?? '');
        return $token !== '' && $sent !== '' && hash_equals($token, $sent);
    }

    private static function isLocked(): bool
    {
        $until = (int) ($_SESSION['login_locked_until'] ?? 0);

        if ($until > time()) {
            return true;
        }
        if ($until !== 0) {
            unset($_SESSION['login_locked_until'], $_SESSION['login_attempts']);
        }
        return false;
    }

    private static function failAttempt(): void
    {
        $n = (int) ($_SESSION['login_attempts'] ?? 0) + 1;
        $_SESSION['login_attempts'] = $n;

        if ($n >= self::MAX_ATTEMPTS) {
            $_SESSION['login_locked_until'] = time() + self::LOCK_SECONDS;
            $_SESSION['login_attempts'] = 0;
        }
    }

    private static function isRouterOnline(string $ip, int $port): bool
    {
        if ($ip === '' || $ip === '0.0.0.0') {
            return false;
        }
        $fp = @fsockopen($ip, $port, $errno, $errstr, 2);
        if ($fp) {
            fclose($fp);
            return true;
        }
        return false;
    }

    private static function destroySession(): void
    {
        $_SESSION = [];
        if (ini_get('session.use_cookies')) {
            $p = session_get_cookie_params();
            setcookie(session_name(), '', time() - 42000, $p['path'], $p['domain'], $p['secure'], $p['httponly']);
        }
        session_destroy();
    }

    private static function fail(int $code): array
    {
        return [
            'ok'       => false,
            'error'    => $code,
            'role'     => null,
            'online'   => false,
            'redirect' => null,
        ];
    }
}