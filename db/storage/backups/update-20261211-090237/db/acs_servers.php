<?php
/**
 * ==========================================================================
 * acs_servers.php — Penyimpanan & Manajemen Multi-Server ACS (GenieACS/TR-069)
 * Path            : db/acs_servers.php
 * Database        : storage/app.sqlite (tabel acs_servers)
 * ==========================================================================
 */

declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/db.php';

if (!function_exists('acsServersEnsureTable')) {
    function acsServersEnsureTable(?PDO $pdo = null): PDO
    {
        static $ready = false;
        $pdo = $pdo ?? db();
        if (!$ready) {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS acs_servers (
                    id         INTEGER PRIMARY KEY AUTOINCREMENT,
                    name       TEXT NOT NULL,
                    url        TEXT NOT NULL,
                    username   TEXT NOT NULL DEFAULT '',
                    password   TEXT NOT NULL DEFAULT '',
                    api_token  TEXT NOT NULL DEFAULT '',
                    notes      TEXT NOT NULL DEFAULT '',
                    is_active  INTEGER NOT NULL DEFAULT 0,
                    created_at DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours')),
                    updated_at DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
                )
            ");
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_acs_servers_active ON acs_servers(is_active, id)');

            // Migrasi otomatis: jika tabel kosong tetapi mikrotik_devices/app_settings sudah punya acs_url
            $cnt = (int) $pdo->query('SELECT COUNT(*) FROM acs_servers')->fetchColumn();
            if ($cnt === 0) {
                $seedUrl = '';
                try {
                    $row = $pdo->query("SELECT name, acs_url FROM mikrotik_devices WHERE is_active = 1 AND TRIM(COALESCE(acs_url, '')) != '' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                    if (is_array($row) && !empty($row['acs_url'])) {
                        $seedUrl = trim((string) $row['acs_url']);
                    }
                } catch (Throwable) {
                    // abaikan
                }
                if ($seedUrl === '') {
                    try {
                        $st = $pdo->query('SELECT "value" FROM app_settings WHERE "key" = \'acs_url\' LIMIT 1');
                        $seedUrl = trim((string) ($st ? ($st->fetchColumn() ?: '') : ''));
                    } catch (Throwable) {
                        // abaikan
                    }
                }
                if ($seedUrl !== '') {
                    $now = date('Y-m-d H:i:s');
                    $pdo->prepare('
                        INSERT INTO acs_servers (name, url, notes, is_active, created_at, updated_at)
                        VALUES (:n, :u, :nt, 1, :c, :up)
                    ')->execute([
                        ':n'  => 'Server ACS Utama',
                        ':u'  => $seedUrl,
                        ':nt' => 'Impor otomatis dari konfigurasi sebelumnya',
                        ':c'  => $now,
                        ':up' => $now,
                    ]);
                }
            }
            $ready = true;
        }
        return $pdo;
    }
}

if (!function_exists('acsServersSyncLegacyUrl')) {
    /**
     * Sinkronkan URL server ACS aktif ke mikrotik_devices & app_settings
     * agar Bot Telegram, Settings, dan modul lain otomatis memakai server aktif.
     */
    function acsServersSyncLegacyUrl(string $url, ?PDO $pdo = null): void
    {
        $pdo = $pdo ?? db();
        $url = trim($url);
        try {
            $pdo->prepare('UPDATE mikrotik_devices SET acs_url = :u WHERE is_active = 1')
                ->execute([':u' => $url]);
        } catch (Throwable) {
            // abaikan
        }
        try {
            $cols = [];
            foreach ($pdo->query('PRAGMA table_info(app_settings)')->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $cols[(string) ($c['name'] ?? '')] = true;
            }
            if (!empty($cols)) {
                $kC = isset($cols['key']) ? '"key"' : (isset($cols['skey']) ? '"skey"' : '"key"');
                $vC = isset($cols['value']) ? '"value"' : (isset($cols['sval']) ? '"sval"' : '"value"');
                if (isset($cols['updated_at'])) {
                    $pdo->prepare("INSERT INTO app_settings ({$kC}, {$vC}, updated_at) VALUES ('acs_url', :v, :t) ON CONFLICT({$kC}) DO UPDATE SET {$vC} = excluded.{$vC}, updated_at = excluded.updated_at")
                        ->execute([':v' => $url, ':t' => date('Y-m-d H:i:s')]);
                } else {
                    $pdo->prepare("INSERT INTO app_settings ({$kC}, {$vC}) VALUES ('acs_url', :v) ON CONFLICT({$kC}) DO UPDATE SET {$vC} = excluded.{$vC}")
                        ->execute([':v' => $url]);
                }
            }
        } catch (Throwable) {
            // abaikan
        }
    }
}

if (!function_exists('acsServersList')) {
    /**
     * @return array<int, array<string, mixed>>
     */
    function acsServersList(): array
    {
        $pdo = acsServersEnsureTable();
        return $pdo->query('SELECT * FROM acs_servers ORDER BY is_active DESC, id ASC')->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('acsServersFind')) {
    function acsServersFind(int $id): ?array
    {
        $pdo = acsServersEnsureTable();
        $st  = $pdo->prepare('SELECT * FROM acs_servers WHERE id = :id LIMIT 1');
        $st->execute([':id' => $id]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }
}

if (!function_exists('acsServersGetActive')) {
    function acsServersGetActive(): ?array
    {
        $pdo = acsServersEnsureTable();
        $row = $pdo->query('SELECT * FROM acs_servers WHERE is_active = 1 ORDER BY id ASC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            return $row;
        }
        $first = $pdo->query('SELECT * FROM acs_servers ORDER BY id ASC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
        return is_array($first) ? $first : null;
    }
}

if (!function_exists('acsServersSave')) {
    /**
     * Tambah atau perbarui server ACS.
     *
     * @param array<string, mixed> $in
     */
    function acsServersSave(array $in): int
    {
        $pdo   = acsServersEnsureTable();
        $id    = max(0, (int) ($in['id'] ?? 0));
        $name  = trim((string) ($in['name'] ?? ''));
        $url   = trim((string) ($in['url'] ?? ''));
        $user  = trim((string) ($in['username'] ?? ''));
        $pass  = (string) ($in['password'] ?? '');
        $token = trim((string) ($in['api_token'] ?? ''));
        $notes = trim((string) ($in['notes'] ?? ''));
        $makeActive = !empty($in['is_active']);

        if ($name === '') {
            throw new InvalidArgumentException('Nama Server ACS wajib diisi.');
        }
        if ($url === '') {
            throw new InvalidArgumentException('URL Server ACS wajib diisi (contoh: http://192.168.88.2:7557).');
        }
        if (!preg_match('#^https?://#i', $url)) {
            $url = 'http://' . $url;
        }
        $url = rtrim($url, '/');
        if (filter_var($url, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException('Format URL Server ACS tidak valid.');
        }

        $now = date('Y-m-d H:i:s');
        $cnt = (int) $pdo->query('SELECT COUNT(*) FROM acs_servers')->fetchColumn();
        if ($cnt === 0) {
            $makeActive = true;
        }

        $pdo->beginTransaction();
        try {
            if ($makeActive) {
                $pdo->exec('UPDATE acs_servers SET is_active = 0');
            }

            if ($id > 0) {
                $existing = acsServersFind($id);
                if ($existing === null) {
                    throw new RuntimeException('Server ACS tidak ditemukan.');
                }
                // Pertahankan password/token lama bila dikosongkan dan tidak dicentang hapus
                if ($pass === '' && empty($in['clear_auth'])) {
                    $pass = (string) ($existing['password'] ?? '');
                }
                if ($token === '' && empty($in['clear_auth'])) {
                    $token = (string) ($existing['api_token'] ?? '');
                }
                $isActVal = $makeActive ? 1 : (int) ($existing['is_active'] ?? 0);
                $pdo->prepare('
                    UPDATE acs_servers
                    SET name = :n, url = :u, username = :usr, password = :pwd,
                        api_token = :tok, notes = :nt, is_active = :act, updated_at = :up
                    WHERE id = :id
                ')->execute([
                    ':n'   => substr($name, 0, 80),
                    ':u'   => $url,
                    ':usr' => substr($user, 0, 80),
                    ':pwd' => $pass,
                    ':tok' => $token,
                    ':nt'  => substr($notes, 0, 200),
                    ':act' => $isActVal,
                    ':up'  => $now,
                    ':id'  => $id,
                ]);
                if ($isActVal === 1) {
                    acsServersSyncLegacyUrl($url, $pdo);
                }
            } else {
                $pdo->prepare('
                    INSERT INTO acs_servers (name, url, username, password, api_token, notes, is_active, created_at, updated_at)
                    VALUES (:n, :u, :usr, :pwd, :tok, :nt, :act, :c, :up)
                ')->execute([
                    ':n'   => substr($name, 0, 80),
                    ':u'   => $url,
                    ':usr' => substr($user, 0, 80),
                    ':pwd' => $pass,
                    ':tok' => $token,
                    ':nt'  => substr($notes, 0, 200),
                    ':act' => $makeActive ? 1 : 0,
                    ':c'   => $now,
                    ':up'  => $now,
                ]);
                $id = (int) $pdo->lastInsertId();
                if ($makeActive) {
                    acsServersSyncLegacyUrl($url, $pdo);
                }
            }

            $pdo->commit();
            return $id;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }
}

if (!function_exists('acsServersSetActive')) {
    function acsServersSetActive(int $id): array
    {
        $pdo = acsServersEnsureTable();
        $row = acsServersFind($id);
        if ($row === null) {
            throw new RuntimeException('Server ACS tidak ditemukan.');
        }
        $pdo->beginTransaction();
        try {
            $pdo->exec('UPDATE acs_servers SET is_active = 0');
            $pdo->prepare('UPDATE acs_servers SET is_active = 1, updated_at = :u WHERE id = :id')
                ->execute([':u' => date('Y-m-d H:i:s'), ':id' => $id]);
            acsServersSyncLegacyUrl((string) $row['url'], $pdo);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        $row['is_active'] = 1;
        return $row;
    }
}

if (!function_exists('acsServersDelete')) {
    function acsServersDelete(int $id): void
    {
        $pdo = acsServersEnsureTable();
        $row = acsServersFind($id);
        if ($row === null) {
            return;
        }
        $wasActive = ((int) ($row['is_active'] ?? 0)) === 1;
        $pdo->prepare('DELETE FROM acs_servers WHERE id = :id')->execute([':id' => $id]);

        if ($wasActive) {
            $next = $pdo->query('SELECT * FROM acs_servers ORDER BY id ASC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
            if (is_array($next)) {
                $pdo->prepare('UPDATE acs_servers SET is_active = 1 WHERE id = :id')->execute([':id' => (int) $next['id']]);
                acsServersSyncLegacyUrl((string) $next['url'], $pdo);
            } else {
                acsServersSyncLegacyUrl('', $pdo);
            }
        }
    }
}
