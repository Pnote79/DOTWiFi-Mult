<?php
declare(strict_types=1);

require_once __DIR__ . '/db.php';

if (!function_exists('setting')) {
    /**
     * Ambil satu nilai dari tabel app_settings (key/value) dengan cache per request.
     */
    function setting(string $key, $default = null)
    {
        static $cache = null;
        if ($cache === null) {
            $cache = [];
            foreach (db()->query('SELECT key, value FROM app_settings') as $row) {
                $cache[$row['key']] = $row['value'];
            }
        }
        return $cache[$key] ?? $default;
    }
}

if (!function_exists('getPaketFromDb')) {
    /**
     * Ambil paket dari tabel profiles.
     * $type: 'member' | 'hotspot' | null (semua).
     */
    function getPaketFromDb(?string $type = null): array
    {
        static $all = null;
        if ($all === null) {
            $all = db()->query(
                'SELECT id, legacy_id, type, name, profile, validity, amount, margin,
                        quantity, length, limit_bytes, comment_prefix, p_simple
                 FROM profiles
                 ORDER BY type ASC, amount ASC, name ASC'
            )->fetchAll(PDO::FETCH_ASSOC);
        }
        if ($type === null) {
            return $all;
        }
        return array_values(array_filter($all, static fn($r) => $r['type'] === $type));
    }
}

if (!function_exists('getPaketById')) {
    /** Satu paket berdasarkan id. */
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

// ---------------------------------------------------------------------------
// Seller (tabel users, role = 'seller')
// ---------------------------------------------------------------------------

function list_sellers(?string $search = null): array
{
    $sql    = "SELECT id, username, phone, telegram, chat_id,
                      balance, is_active, created_at
               FROM users
               WHERE role = 'seller'";
    $params = [];

    if ($search !== null && $search !== '') {
        $sql .= " AND (username LIKE :s OR phone LIKE :s OR telegram LIKE :s)";
        $params[':s'] = '%' . $search . '%';
    }

    $sql .= ' ORDER BY username ASC';

    $st = db()->prepare($sql);
    $st->execute($params);

    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function get_seller(int $id): ?array
{
    $st = db()->prepare(
        "SELECT id, username, phone, telegram, chat_id, balance, is_active, created_at
         FROM users WHERE id = :id AND role = 'seller' LIMIT 1"
    );
    $st->execute([':id' => $id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);

    return $row ?: null;
}

function format_balance(int $balance): string
{
    return 'Rp ' . number_format($balance, 0, ',', '.');
}

/**
 * Tambah seller baru. $passwordHash WAJIB sudah bcrypt.
 * @throws InvalidArgumentException jika username kosong / hash tidak valid.
 */
function seller_create(string $username, string $passwordHash, array $extra = []): int
{
    $username = trim($username);
    if ($username === '') {
        throw new InvalidArgumentException('Username tidak boleh kosong.');
    }
    if (!preg_match('/^\$2[aby]\$/', $passwordHash)) {
        throw new InvalidArgumentException('Password harus berupa hash bcrypt.');
    }

    return (int) db_insert('users', [
        'username'      => $username,
        'password_hash' => $passwordHash,
        'role'          => 'seller',
        'phone'         => trim((string) ($extra['phone'] ?? '')),
        'telegram'      => trim((string) ($extra['telegram'] ?? '')),
        'chat_id'       => trim((string) ($extra['chat_id'] ?? '')),
        'balance'       => max(0, (int) ($extra['balance'] ?? 0)),
        'is_active'     => 1,
    ]);
}

/**
 * Update profil seller. Username & password_hash tidak bisa lewat sini.
 * Reset password pakai seller_reset_password().
 */
function seller_update(int $id, array $data): int
{
    $allowed = ['phone', 'telegram', 'chat_id', 'balance', 'is_active'];
    $clean   = [];

    foreach ($allowed as $k) {
        if (array_key_exists($k, $data)) {
            $clean[$k] = $data[$k];
        }
    }

    if (isset($clean['balance'])) {
        $clean['balance'] = max(0, (int) $clean['balance']);
    }
    if (isset($clean['is_active'])) {
        $clean['is_active'] = ((string) $clean['is_active'] === '1') ? 1 : 0;
    }

    if (!$clean) {
        return 0;
    }
    if (get_seller($id) === null) {
        throw new InvalidArgumentException("Seller #{$id} tidak ditemukan.");
    }

    return db_update('users', $id, $clean);
}

/** Reset password seller dengan bcrypt baru. */
function seller_reset_password(int $id, string $plain): void
{
    if (strlen($plain) < MIN_PASSWORD_LEN) {
        throw new InvalidArgumentException('Password minimal ' . MIN_PASSWORD_LEN . ' karakter.');
    }
    if (get_seller($id) === null) {
        throw new InvalidArgumentException("Seller #{$id} tidak ditemukan.");
    }

    db()->prepare("UPDATE users SET password_hash = ? WHERE id = ? AND role = 'seller'")
        ->execute([password_hash($plain, PASSWORD_BCRYPT), $id]);
}

/** Toggle is_active seller. */
function seller_toggle(int $id): void
{
    if (get_seller($id) === null) {
        throw new InvalidArgumentException("Seller #{$id} tidak ditemukan.");
    }

    db()->prepare(
        "UPDATE users
         SET is_active = CASE WHEN is_active = 1 THEN 0 ELSE 1 END
         WHERE id = ? AND role = 'seller'"
    )->execute([$id]);
}