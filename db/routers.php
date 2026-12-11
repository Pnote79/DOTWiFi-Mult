<?php
/**
 * ==========================================================================
 * routers.php — Engine Multi-Router & Multi-Admin (Tenant per Brand/Router)
 * Path        : db/routers.php
 * Database    : storage/app.sqlite (mikrotik_devices + users)
 *
 * Fitur:
 *   - 1 aplikasi melayani banyak Router MikroTik & banyak Brand Wi-Fi
 *     (mis. pnot -> KWH@otspot, bejo -> Josjis@WiFi, dll.)
 *   - Setiap Admin/Seller/Teknisi dapat ditugaskan ke 1 Router spesifik
 *     (router_id > 0), atau menjadi Super Admin (is_superadmin = 1) yang
 *     bisa mengelola semua router dan berpindah router 1-klik di sidebar.
 *   - Portal Tagihan mendukung parameter ?r=<slug> atau ?router=<id>
 *     agar setiap brand punya link portal sendiri dengan QRIS & WA sendiri.
 * ==========================================================================
 */

declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/db.php';

if (!function_exists('routerMakeSlug')) {
    function routerMakeSlug(string $raw, int $fallbackId = 0): string
    {
        $clean = str_replace('@', '', trim($raw));
        $slug  = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $clean) ?? '', '-'));
        $slug  = substr($slug, 0, 40);
        if ($slug === '') {
            $slug = 'router' . ($fallbackId > 0 ? ('-' . $fallbackId) : ('-' . random_int(10, 99)));
        }
        return $slug;
    }
}

if (!function_exists('routerEnsureSchema')) {
    /**
     * Pastikan kolom multi-router & multi-admin tersedia di mikrotik_devices dan users.
     */
    function routerEnsureSchema(?PDO $pdo = null): PDO
    {
        static $ready = false;
        $pdo = $pdo ?? db();
        if ($ready) {
            return $pdo;
        }

        // Migrasi kolom tambahan pada mikrotik_devices
        foreach ([
            "ALTER TABLE mikrotik_devices ADD COLUMN slug TEXT NOT NULL DEFAULT ''",
            "ALTER TABLE mikrotik_devices ADD COLUMN wa_admin TEXT NOT NULL DEFAULT ''",
            "ALTER TABLE mikrotik_devices ADD COLUMN qris_static TEXT NOT NULL DEFAULT ''",
            "ALTER TABLE mikrotik_devices ADD COLUMN notes TEXT NOT NULL DEFAULT ''",
            "ALTER TABLE mikrotik_devices ADD COLUMN tg_bot_token TEXT NOT NULL DEFAULT ''",
            "ALTER TABLE mikrotik_devices ADD COLUMN tg_chat_id TEXT NOT NULL DEFAULT ''",
            "ALTER TABLE mikrotik_devices ADD COLUMN wa_bot_url TEXT NOT NULL DEFAULT ''",
            "ALTER TABLE mikrotik_devices ADD COLUMN wa_bot_token TEXT NOT NULL DEFAULT ''",
            "ALTER TABLE mikrotik_devices ADD COLUMN admin_email TEXT NOT NULL DEFAULT ''",
        ] as $sql) {
            try {
                $pdo->exec($sql);
            } catch (Throwable $e) {
                // kolom sudah ada
            }
        }

        // Migrasi kolom tambahan pada users
        foreach ([
            'ALTER TABLE users ADD COLUMN router_id INTEGER DEFAULT NULL',
            'ALTER TABLE users ADD COLUMN is_superadmin INTEGER NOT NULL DEFAULT 0',
            "ALTER TABLE users ADD COLUMN email TEXT NOT NULL DEFAULT ''",
        ] as $sql) {
            try {
                $pdo->exec($sql);
            } catch (Throwable $e) {
                // kolom sudah ada
            }
        }

        // Pastikan selalu ada minimal 1 Super Admin (admin pertama di database)
        try {
            $saCnt = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_superadmin = 1")->fetchColumn();
            if ($saCnt === 0) {
                $firstRow = $pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                if (is_array($firstRow) && array_key_exists('id', $firstRow)) {
                    $pdo->prepare('UPDATE users SET is_superadmin = 1 WHERE id = :id')->execute([':id' => (int) $firstRow['id']]);
                }
            }
            // Ikatkan seller & teknisi lama (router_id kosong) ke router utama pertama
            $firstRid = (int) ($pdo->query('SELECT id FROM mikrotik_devices ORDER BY is_active DESC, id ASC LIMIT 1')->fetchColumn() ?: 0);
            if ($firstRid > 0) {
                $pdo->prepare("UPDATE users SET router_id = :rid WHERE role IN ('seller','teknisi') AND (router_id IS NULL OR router_id <= 0)")
                    ->execute([':rid' => $firstRid]);
            }
        } catch (Throwable $e) {
            // abaikan
        }

        // Isi slug otomatis untuk router lama yang belum punya slug
        try {
            $rows = $pdo->query("SELECT id, name, hotspot_dns, slug FROM mikrotik_devices WHERE TRIM(COALESCE(slug, '')) = ''")->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $id   = (int) ($r['id'] ?? 0);
                $base = trim((string) ($r['hotspot_dns'] ?: $r['name'] ?: ('router-' . $id)));
                $slug = routerMakeSlug($base, $id);
                $chk  = $pdo->prepare('SELECT COUNT(*) FROM mikrotik_devices WHERE slug = :s AND id != :id');
                $chk->execute([':s' => $slug, ':id' => $id]);
                if ((int) $chk->fetchColumn() > 0) {
                    $slug .= '-' . $id;
                }
                $pdo->prepare('UPDATE mikrotik_devices SET slug = :s WHERE id = :id')
                    ->execute([':s' => $slug, ':id' => $id]);
            }
        } catch (Throwable $e) {
            // abaikan
        }

        $ready = true;
        return $pdo;
    }
}

if (!function_exists('routerListAll')) {
    /**
     * @return array<int, array<string, mixed>>
     */
    function routerListAll(?PDO $pdo = null): array
    {
        $pdo = routerEnsureSchema($pdo);
        return $pdo->query('SELECT * FROM mikrotik_devices ORDER BY is_active DESC, id ASC')->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('routerFindById')) {
    function routerFindById(int $id, ?PDO $pdo = null): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $pdo = routerEnsureSchema($pdo);
        $st  = $pdo->prepare('SELECT * FROM mikrotik_devices WHERE id = :id LIMIT 1');
        $st->execute([':id' => $id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }
}

if (!function_exists('routerFindBySlug')) {
    function routerFindBySlug(string $slug, ?PDO $pdo = null): ?array
    {
        $slug = strtolower(trim($slug));
        if ($slug === '') {
            return null;
        }
        $pdo = routerEnsureSchema($pdo);
        $st  = $pdo->prepare('SELECT * FROM mikrotik_devices WHERE LOWER(slug) = :s LIMIT 1');
        $st->execute([':s' => $slug]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }
}

if (!function_exists('routerIsCurrentUserSuperAdmin')) {
    function routerIsCurrentUserSuperAdmin(): bool
    {
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }
        if (($_SESSION['role'] ?? '') !== 'admin') {
            return false;
        }
        if (!empty($_SESSION['is_superadmin'])) {
            return true;
        }
        $uid = (int) ($_SESSION['user_id'] ?? 0);
        if ($uid > 0) {
            try {
                $pdo = routerEnsureSchema();
                $st  = $pdo->prepare('SELECT is_superadmin, router_id FROM users WHERE id = :id LIMIT 1');
                $st->execute([':id' => $uid]);
                $u = $st->fetch(PDO::FETCH_ASSOC);
                if (is_array($u)) {
                    $isSa = ((int) ($u['is_superadmin'] ?? 0)) === 1 || ((int) ($u['router_id'] ?? 0)) === 0;
                    $_SESSION['is_superadmin']      = $isSa ? 1 : 0;
                    $_SESSION['assigned_router_id'] = (int) ($u['router_id'] ?? 0);
                    return $isSa;
                }
            } catch (Throwable $e) {
                return false;
            }
        }
        return false;
    }
}

if (!function_exists('routerResolveActive')) {
    /**
     * Tentukan router MikroTik aktif untuk request saat ini:
     *   1. Parameter portal publik ?router=<id> atau ?r=<slug> (hanya bila belum login panel / akses portal)
     *   2. Sesi login user:
     *      - Admin/Seller/Teknisi yang terikat pada router_id > 0 -> SELALU pakai router miliknya
     *      - Super Admin -> pakai $_SESSION['active_router_id'] (hasil pilihan switcher sidebar)
     *   3. Fallback default -> router aktif pertama di mikrotik_devices
     *
     * @return array<string, mixed>
     */
    function routerResolveActive(?PDO $pdo = null): array
    {
        $pdo = routerEnsureSchema($pdo);

        // 1. Query eksplisit Portal Publik (?router=<id> atau ?r=<slug> pada Tagihan/shop/hotspot)
        $script = str_replace('\\', '/', (string) ($_SERVER['SCRIPT_NAME'] ?? ''));
        $isPanelScript = str_contains($script, '/simple/');
        if (!$isPanelScript) {
            $qRouterId = isset($_GET['router']) ? (int) $_GET['router'] : 0;
            $qSlug     = isset($_GET['r']) ? trim((string) $_GET['r']) : '';
            if ($qRouterId > 0) {
                $found = routerFindById($qRouterId, $pdo);
                if ($found !== null) {
                    return $found;
                }
            } elseif ($qSlug !== '') {
                $found = routerFindBySlug($qSlug, $pdo);
                if ($found !== null) {
                    return $found;
                }
            }
        }

        // 2. Konteks sesi user login
        if (session_status() === PHP_SESSION_ACTIVE && !empty($_SESSION['username'])) {
            $assignedId = (int) ($_SESSION['assigned_router_id'] ?? 0);
            $isSa       = !empty($_SESSION['is_superadmin']);

            // Bila user belum punya flag di sesi lama, baca sekali dari tabel users
            if (!array_key_exists('assigned_router_id', $_SESSION) && !empty($_SESSION['user_id'])) {
                try {
                    $st = $pdo->prepare('SELECT router_id, is_superadmin, role FROM users WHERE id = :id LIMIT 1');
                    $st->execute([':id' => (int) $_SESSION['user_id']]);
                    $u = $st->fetch(PDO::FETCH_ASSOC);
                    if (is_array($u)) {
                        $assignedId = (int) ($u['router_id'] ?? 0);
                        $isSa       = ((string) ($u['role'] ?? '') === 'admin')
                            && (((int) ($u['is_superadmin'] ?? 0)) === 1 || $assignedId === 0);
                        $_SESSION['assigned_router_id'] = $assignedId;
                        $_SESSION['is_superadmin']      = $isSa ? 1 : 0;
                    }
                } catch (Throwable $e) {
                    // abaikan
                }
            }

            // Tenant Admin / Seller / Teknisi terkunci pada router yang ditugaskan
            if (!$isSa && $assignedId > 0) {
                $assigned = routerFindById($assignedId, $pdo);
                if ($assigned !== null) {
                    $_SESSION['active_router_id'] = (int) $assigned['id'];
                    return $assigned;
                }
            }

            // Super Admin: pakai router pilihan switcher di sesi
            $activeId = (int) ($_SESSION['active_router_id'] ?? $_SESSION['router_id'] ?? 0);
            if ($activeId > 0) {
                $chosen = routerFindById($activeId, $pdo);
                if ($chosen !== null) {
                    return $chosen;
                }
            }
        }

        // 3. Fallback default: router aktif pertama
        $row = $pdo->query('SELECT * FROM mikrotik_devices WHERE is_active = 1 ORDER BY id ASC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            return $row;
        }
        $any = $pdo->query('SELECT * FROM mikrotik_devices ORDER BY id ASC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        return is_array($any) ? $any : [];
    }
}

if (!function_exists('routerSwitchSession')) {
    /**
     * Pindahkan router aktif di sesi Super Admin.
     *
     * @return array<string, mixed>
     */
    function routerSwitchSession(int $routerId): array
    {
        if (!routerIsCurrentUserSuperAdmin()) {
            throw new RuntimeException('Hanya Super Admin yang dapat berpindah antar router.');
        }
        $r = routerFindById($routerId);
        if ($r === null) {
            throw new RuntimeException('Router tidak ditemukan.');
        }
        $_SESSION['active_router_id'] = (int) $r['id'];
        $_SESSION['router_id']        = (int) $r['id'];
        $_SESSION['router_ip']        = (string) ($r['host'] ?? '');
        $_SESSION['router_port']      = (int) ($r['port'] ?? 8728);
        $_SESSION['router_user']      = (string) ($r['username'] ?? '');
        $_SESSION['router_pass']      = (string) ($r['password'] ?? '');
        return $r;
    }
}

if (!function_exists('routerSave')) {
    /**
     * Tambah atau ubah router MikroTik & profil brand-nya.
     *
     * @param array<string, mixed> $in
     */
    function routerSave(array $in): int
    {
        $pdo  = routerEnsureSchema();
        $id   = max(0, (int) ($in['id'] ?? 0));
        $name = trim((string) ($in['name'] ?? ''));
        $host = trim((string) ($in['host'] ?? ''));
        $port = max(1, min(65535, (int) ($in['port'] ?? 8728)));
        $user = trim((string) ($in['username'] ?? ''));
        $pass = (string) ($in['password'] ?? '');
        $hdns = trim((string) ($in['hotspot_dns'] ?? ''));
        $mdns = trim((string) ($in['mt_dns'] ?? ''));
        $acs  = trim((string) ($in['acs_url'] ?? ''));
        $qp   = trim((string) ($in['queue_parent'] ?? ''));
        $hp   = trim((string) ($in['hotspot_profile'] ?? ''));
        $wa   = preg_replace('/\D+/', '', (string) ($in['wa_admin'] ?? '')) ?? '';
        $qris = trim((string) ($in['qris_static'] ?? ''));
        $note = trim((string) ($in['notes'] ?? ''));
        $act  = isset($in['is_active']) ? (int) ((bool) $in['is_active']) : 1;

        if ($name === '' && $hdns !== '') {
            $name = str_replace('@', '', $hdns);
        }
        if ($name === '') {
            throw new InvalidArgumentException('Nama Router / Brand wajib diisi.');
        }
        if ($host === '') {
            throw new InvalidArgumentException('IP / Host MikroTik wajib diisi.');
        }
        if ($user === '') {
            throw new InvalidArgumentException('Username API MikroTik wajib diisi.');
        }
        if ($hdns === '') {
            $hdns = $name;
        }
        if ($mdns === '') {
            $mdns = 'hotspot.local';
        }

        $slugIn = trim((string) ($in['slug'] ?? ''));
        $slug   = routerMakeSlug($slugIn !== '' ? $slugIn : $hdns, $id);
        $chkS   = $pdo->prepare('SELECT COUNT(*) FROM mikrotik_devices WHERE LOWER(slug) = LOWER(:s) AND id != :id');
        $chkS->execute([':s' => $slug, ':id' => $id]);
        if ((int) $chkS->fetchColumn() > 0) {
            $slug .= '-' . ($id > 0 ? $id : random_int(10, 99));
        }

        if ($id > 0) {
            $existing = routerFindById($id, $pdo);
            if ($existing === null) {
                throw new RuntimeException('Router tidak ditemukan.');
            }
            if ($pass === '') {
                $pass = (string) ($existing['password'] ?? '');
            }
            $pdo->prepare('
                UPDATE mikrotik_devices
                SET name = :name, slug = :slug, host = :host, port = :port,
                    username = :user, password = :pass, hotspot_dns = :hdns, mt_dns = :mdns,
                    acs_url = :acs, queue_parent = :qp, hotspot_profile = :hp,
                    wa_admin = :wa, qris_static = :qris, notes = :note, is_active = :act
                WHERE id = :id
            ')->execute([
                ':name' => substr($name, 0, 80),
                ':slug' => $slug,
                ':host' => $host,
                ':port' => $port,
                ':user' => $user,
                ':pass' => $pass,
                ':hdns' => $hdns,
                ':mdns' => $mdns,
                ':acs'  => $acs,
                ':qp'   => $qp,
                ':hp'   => $hp,
                ':wa'   => $wa,
                ':qris' => $qris,
                ':note' => substr($note, 0, 200),
                ':act'  => $act,
                ':id'   => $id,
            ]);
            return $id;
        }

        $pdo->prepare('
            INSERT INTO mikrotik_devices
                (name, slug, host, port, username, password, hotspot_dns, mt_dns, acs_url,
                 queue_parent, hotspot_profile, wa_admin, qris_static, notes, is_active)
            VALUES
                (:name, :slug, :host, :port, :user, :pass, :hdns, :mdns, :acs,
                 :qp, :hp, :wa, :qris, :note, :act)
        ')->execute([
            ':name' => substr($name, 0, 80),
            ':slug' => $slug,
            ':host' => $host,
            ':port' => $port,
            ':user' => $user,
            ':pass' => $pass,
            ':hdns' => $hdns,
            ':mdns' => $mdns,
            ':acs'  => $acs,
            ':qp'   => $qp,
            ':hp'   => $hp,
            ':wa'   => $wa,
            ':qris' => $qris,
            ':note' => substr($note, 0, 200),
            ':act'  => $act,
        ]);
        return (int) $pdo->lastInsertId();
    }
}

if (!function_exists('routerDelete')) {
    function routerDelete(int $id): void
    {
        $pdo = routerEnsureSchema();
        $cnt = (int) $pdo->query('SELECT COUNT(*) FROM mikrotik_devices')->fetchColumn();
        if ($cnt <= 1) {
            throw new RuntimeException('Minimal harus ada 1 router tersisa di sistem.');
        }
        $pdo->prepare('UPDATE users SET router_id = NULL WHERE router_id = :id')->execute([':id' => $id]);
        $pdo->prepare('DELETE FROM mikrotik_devices WHERE id = :id')->execute([':id' => $id]);
        if (session_status() === PHP_SESSION_ACTIVE && ((int) ($_SESSION['active_router_id'] ?? 0)) === $id) {
            unset($_SESSION['active_router_id'], $_SESSION['router_id']);
        }
    }
}

if (!function_exists('routerListAdmins')) {
    /**
     * Daftar seluruh akun Admin beserta router/brand yang ditugaskan.
     *
     * @return array<int, array<string, mixed>>
     */
    function routerListAdmins(?PDO $pdo = null): array
    {
        $pdo = routerEnsureSchema($pdo);
        return $pdo->query("
            SELECT u.id, u.username, u.role, u.phone, u.is_active, u.router_id, u.is_superadmin, u.created_at,
                   m.name AS router_name, m.hotspot_dns AS router_brand, m.host AS router_host, m.slug AS router_slug
            FROM users u
            LEFT JOIN mikrotik_devices m ON m.id = u.router_id
            WHERE u.role = 'admin'
            ORDER BY u.is_superadmin DESC, u.id ASC
        ")->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('routerSaveAdmin')) {
    /**
     * Tambah atau edit akun Admin (Super Admin atau Admin khusus 1 Router/Brand).
     *
     * @param array<string, mixed> $in
     */
    function routerSaveAdmin(array $in): int
    {
        $pdo      = routerEnsureSchema();
        $id       = max(0, (int) ($in['id'] ?? 0));
        $username = trim((string) ($in['username'] ?? ''));
        $password = (string) ($in['password'] ?? '');
        $phone    = trim((string) ($in['phone'] ?? ''));
        $isSa     = !empty($in['is_superadmin']) ? 1 : 0;
        $routerId = $isSa === 1 ? null : max(0, (int) ($in['router_id'] ?? 0));
        $isActive = isset($in['is_active']) ? ((int) ((bool) $in['is_active'])) : 1;

        if ($username === '' || !preg_match('/^[A-Za-z0-9_.-]{3,32}$/', $username)) {
            throw new InvalidArgumentException('Username admin harus 3–32 karakter (huruf, angka, titik, underscore, atau strip).');
        }
        if ($isSa === 0 && ($routerId === null || $routerId <= 0)) {
            throw new InvalidArgumentException('Pilih Router / Brand yang dikelola oleh admin ini (atau jadikan Super Admin).');
        }
        if ($routerId !== null && $routerId > 0 && routerFindById($routerId, $pdo) === null) {
            throw new InvalidArgumentException('Router yang dipilih tidak ditemukan.');
        }

        // Cek duplikat username
        $chk = $pdo->prepare('SELECT id FROM users WHERE LOWER(username) = LOWER(:u) AND id != :id LIMIT 1');
        $chk->execute([':u' => $username, ':id' => $id]);
        if ($chk->fetchColumn()) {
            throw new InvalidArgumentException("Username \"{$username}\" sudah dipakai oleh akun lain.");
        }

        if ($id > 0) {
            $cur = $pdo->prepare("SELECT * FROM users WHERE id = :id AND role = 'admin' LIMIT 1");
            $cur->execute([':id' => $id]);
            $existing = $cur->fetch(PDO::FETCH_ASSOC);
            if (!is_array($existing)) {
                throw new RuntimeException('Akun admin tidak ditemukan.');
            }
            // Cegah menonaktifkan/menurunkan satu-satunya Super Admin aktif
            if ((int) ($existing['is_superadmin'] ?? 0) === 1 && ($isSa === 0 || $isActive === 0)) {
                $otherSa = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_superadmin = 1 AND is_active = 1 AND id != {$id}")->fetchColumn();
                if ($otherSa === 0) {
                    throw new RuntimeException('Minimal harus ada 1 Super Admin yang aktif.');
                }
            }
            if ($password !== '' && strlen($password) < 6) {
                throw new InvalidArgumentException('Password baru minimal 6 karakter.');
            }
            if ($password !== '') {
                $pdo->prepare('
                    UPDATE users
                    SET username = :u, password_hash = :ph, phone = :p,
                        router_id = :rid, is_superadmin = :sa, is_active = :act
                    WHERE id = :id
                ')->execute([
                    ':u'   => $username,
                    ':ph'  => password_hash($password, PASSWORD_BCRYPT),
                    ':p'   => $phone,
                    ':rid' => $routerId,
                    ':sa'  => $isSa,
                    ':act' => $isActive,
                    ':id'  => $id,
                ]);
            } else {
                $pdo->prepare('
                    UPDATE users
                    SET username = :u, phone = :p, router_id = :rid, is_superadmin = :sa, is_active = :act
                    WHERE id = :id
                ')->execute([
                    ':u'   => $username,
                    ':p'   => $phone,
                    ':rid' => $routerId,
                    ':sa'  => $isSa,
                    ':act' => $isActive,
                    ':id'  => $id,
                ]);
            }
            return $id;
        }

        if (strlen($password) < 6) {
            throw new InvalidArgumentException('Password admin baru minimal 6 karakter.');
        }

        $pdo->prepare("
            INSERT INTO users (username, password_hash, role, phone, balance, is_active, router_id, is_superadmin, created_at)
            VALUES (:u, :ph, 'admin', :p, 0, :act, :rid, :sa, datetime('now', '+7 hours'))
        ")->execute([
            ':u'   => $username,
            ':ph'  => password_hash($password, PASSWORD_BCRYPT),
            ':p'   => $phone,
            ':act' => $isActive,
            ':rid' => $routerId,
            ':sa'  => $isSa,
        ]);
        return (int) $pdo->lastInsertId();
    }
}

if (!function_exists('routerDeleteAdmin')) {
    function routerDeleteAdmin(int $id, int $currentUserId = 0): void
    {
        $pdo = routerEnsureSchema();
        if ($id <= 0) {
            return;
        }
        if ($currentUserId > 0 && $id === $currentUserId) {
            throw new RuntimeException('Tidak dapat menghapus akun admin yang sedang Anda gunakan.');
        }
        $st = $pdo->prepare("SELECT is_superadmin FROM users WHERE id = :id AND role = 'admin' LIMIT 1");
        $st->execute([':id' => $id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return;
        }
        if ((int) ($row['is_superadmin'] ?? 0) === 1) {
            $otherSa = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_superadmin = 1 AND is_active = 1 AND id != {$id}")->fetchColumn();
            if ($otherSa === 0) {
                throw new RuntimeException('Tidak dapat menghapus satu-satunya Super Admin.');
            }
        }
        $pdo->prepare("DELETE FROM users WHERE id = :id AND role = 'admin'")->execute([':id' => $id]);
    }
}
