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

if (!function_exists('acsActiveRouterId')) {
    function acsActiveRouterId(?int $routerId = null): int
    {
        if ($routerId !== null && $routerId > 0) {
            return $routerId;
        }
        if (defined('ROUTER_ID') && (int) ROUTER_ID > 0) {
            return (int) ROUTER_ID;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            $sessRid = (int) ($_SESSION['active_router_id'] ?? $_SESSION['assigned_router_id'] ?? 0);
            if ($sessRid > 0) {
                return $sessRid;
            }
        }
        try {
            $rid = (int) (db()->query('SELECT id FROM mikrotik_devices ORDER BY is_active DESC, id ASC LIMIT 1')->fetchColumn() ?: 0);
            if ($rid > 0) {
                return $rid;
            }
        } catch (Throwable) {
            // abaikan
        }
        return 1;
    }
}

if (!function_exists('acsServersEnsureTable')) {
    function acsServersEnsureTable(?PDO $pdo = null): PDO
    {
        static $ready = false;
        $pdo = $pdo ?? db();
        if (!$ready) {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS acs_servers (
                    id          INTEGER PRIMARY KEY AUTOINCREMENT,
                    router_id   INTEGER NOT NULL DEFAULT 0,
                    server_type TEXT NOT NULL DEFAULT 'genieacs',
                    name        TEXT NOT NULL,
                    url         TEXT NOT NULL,
                    username    TEXT NOT NULL DEFAULT '',
                    password    TEXT NOT NULL DEFAULT '',
                    api_token   TEXT NOT NULL DEFAULT '',
                    notes       TEXT NOT NULL DEFAULT '',
                    is_active   INTEGER NOT NULL DEFAULT 0,
                    created_at  DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours')),
                    updated_at  DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
                )
            ");
            try {
                $cols = $pdo->query('PRAGMA table_info(acs_servers)')->fetchAll(PDO::FETCH_COLUMN, 1) ?: [];
                if (!in_array('router_id', $cols, true)) {
                    $pdo->exec('ALTER TABLE acs_servers ADD COLUMN router_id INTEGER NOT NULL DEFAULT 0');
                }
                if (!in_array('server_type', $cols, true)) {
                    $pdo->exec("ALTER TABLE acs_servers ADD COLUMN server_type TEXT NOT NULL DEFAULT 'genieacs'");
                }
                $firstRid = (int) ($pdo->query('SELECT id FROM mikrotik_devices ORDER BY is_active DESC, id ASC LIMIT 1')->fetchColumn() ?: 1);
                if ($firstRid <= 0) {
                    $firstRid = 1;
                }
                $pdo->prepare('UPDATE acs_servers SET router_id = :rid WHERE router_id IS NULL OR router_id <= 0')
                    ->execute([':rid' => $firstRid]);
            } catch (Throwable) {
                // abaikan
            }
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_acs_servers_active ON acs_servers(router_id, is_active, id)');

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
        $rid = acsActiveRouterId();
        try {
            $pdo->prepare('UPDATE mikrotik_devices SET acs_url = :u WHERE id = :id')
                ->execute([':u' => $url, ':id' => $rid]);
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
    function acsServersList(?int $routerId = null): array
    {
        $pdo = acsServersEnsureTable();
        $rid = acsActiveRouterId($routerId);
        $st  = $pdo->prepare('SELECT * FROM acs_servers WHERE router_id = :rid ORDER BY is_active DESC, id ASC');
        $st->execute([':rid' => $rid]);
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!function_exists('acsServersFind')) {
    function acsServersFind(int $id, ?int $routerId = null): ?array
    {
        $pdo = acsServersEnsureTable();
        $rid = acsActiveRouterId($routerId);
        $st  = $pdo->prepare('SELECT * FROM acs_servers WHERE id = :id AND router_id = :rid LIMIT 1');
        $st->execute([':id' => $id, ':rid' => $rid]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }
}

if (!function_exists('acsServersGetActive')) {
    function acsServersGetActive(?int $routerId = null): ?array
    {
        $pdo = acsServersEnsureTable();
        $rid = acsActiveRouterId($routerId);
        $st  = $pdo->prepare('SELECT * FROM acs_servers WHERE router_id = :rid AND is_active = 1 ORDER BY id ASC LIMIT 1');
        $st->execute([':rid' => $rid]);
        $row = $st->fetch(PDO::FETCH_ASSOC);
        if (is_array($row)) {
            return $row;
        }
        $st2 = $pdo->prepare('SELECT * FROM acs_servers WHERE router_id = :rid ORDER BY id ASC LIMIT 1');
        $st2->execute([':rid' => $rid]);
        $first = $st2->fetch(PDO::FETCH_ASSOC);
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
        $type  = strtolower(trim((string) ($in['server_type'] ?? 'genieacs')));
        if (!in_array($type, ['genieacs', 'olt'], true)) {
            $type = 'genieacs';
        }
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
        $rid = acsActiveRouterId();
        $stC = $pdo->prepare('SELECT COUNT(*) FROM acs_servers WHERE router_id = :rid');
        $stC->execute([':rid' => $rid]);
        $cnt = (int) $stC->fetchColumn();
        if ($cnt === 0) {
            $makeActive = true;
        }

        $pdo->beginTransaction();
        try {
            if ($makeActive) {
                $pdo->prepare('UPDATE acs_servers SET is_active = 0 WHERE router_id = :rid')->execute([':rid' => $rid]);
            }

            if ($id > 0) {
                $existing = acsServersFind($id, $rid);
                if ($existing === null) {
                    throw new RuntimeException('Server ACS tidak ditemukan pada router ini.');
                }
                if ($pass === '' && empty($in['clear_auth'])) {
                    $pass = (string) ($existing['password'] ?? '');
                }
                if ($token === '' && empty($in['clear_auth'])) {
                    $token = (string) ($existing['api_token'] ?? '');
                }
                $isActVal = $makeActive ? 1 : (int) ($existing['is_active'] ?? 0);
                $pdo->prepare('
                    UPDATE acs_servers
                    SET server_type = :st, name = :n, url = :u, username = :usr, password = :pwd,
                        api_token = :tok, notes = :nt, is_active = :act, updated_at = :up
                    WHERE id = :id AND router_id = :rid
                ')->execute([
                    ':st'  => $type,
                    ':n'   => substr($name, 0, 80),
                    ':u'   => $url,
                    ':usr' => substr($user, 0, 80),
                    ':pwd' => $pass,
                    ':tok' => $token,
                    ':nt'  => substr($notes, 0, 200),
                    ':act' => $isActVal,
                    ':up'  => $now,
                    ':id'  => $id,
                    ':rid' => $rid,
                ]);
                if ($isActVal === 1) {
                    acsServersSyncLegacyUrl($url, $pdo);
                }
            } else {
                $pdo->prepare('
                    INSERT INTO acs_servers (router_id, server_type, name, url, username, password, api_token, notes, is_active, created_at, updated_at)
                    VALUES (:rid, :st, :n, :u, :usr, :pwd, :tok, :nt, :act, :c, :up)
                ')->execute([
                    ':rid' => $rid,
                    ':st'  => $type,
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
        $rid = acsActiveRouterId();
        $row = acsServersFind($id, $rid);
        if ($row === null) {
            throw new RuntimeException('Server ACS tidak ditemukan pada router ini.');
        }
        $pdo->beginTransaction();
        try {
            $pdo->prepare('UPDATE acs_servers SET is_active = 0 WHERE router_id = :rid')->execute([':rid' => $rid]);
            $pdo->prepare('UPDATE acs_servers SET is_active = 1, updated_at = :u WHERE id = :id AND router_id = :rid')
                ->execute([':u' => date('Y-m-d H:i:s'), ':id' => $id, ':rid' => $rid]);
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
        $rid = acsActiveRouterId();
        $row = acsServersFind($id, $rid);
        if ($row === null) {
            return;
        }
        $wasActive = ((int) ($row['is_active'] ?? 0)) === 1;
        $pdo->prepare('DELETE FROM acs_servers WHERE id = :id AND router_id = :rid')->execute([':id' => $id, ':rid' => $rid]);

        if ($wasActive) {
            $stN = $pdo->prepare('SELECT * FROM acs_servers WHERE router_id = :rid ORDER BY id ASC LIMIT 1');
            $stN->execute([':rid' => $rid]);
            $next = $stN->fetch(PDO::FETCH_ASSOC);
            if (is_array($next)) {
                $pdo->prepare('UPDATE acs_servers SET is_active = 1 WHERE id = :id AND router_id = :rid')->execute([':id' => (int) $next['id'], ':rid' => $rid]);
                acsServersSyncLegacyUrl((string) $next['url'], $pdo);
            } else {
                acsServersSyncLegacyUrl('', $pdo);
            }
        }
    }
}
