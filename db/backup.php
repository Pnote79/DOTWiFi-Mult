<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/db.php';

function backupRootDir(): string
{
    return dirname(__DIR__);
}

function backupStorageDir(): string
{
    return backupRootDir() . '/storage';
}

function backupDir(): string
{
    $dir = backupStorageDir() . '/backups';
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $ht = $dir . '/.htaccess';
    if (!is_file($ht)) {
        @file_put_contents($ht, "Require all denied\nDeny from all\n");
    }
    $idx = $dir . '/index.php';
    if (!is_file($idx)) {
        @file_put_contents($idx, "<?php http_response_code(403); exit('Forbidden');\n");
    }
    return $dir;
}

function backupEnsureSchema(?PDO $pdo = null): PDO
{
    $pdo = $pdo ?? db();
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS app_settings (
            key   TEXT PRIMARY KEY,
            value TEXT
        )
    ");
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS backup_logs (
            id              INTEGER PRIMARY KEY AUTOINCREMENT,
            trigger_source  TEXT NOT NULL DEFAULT 'manual',
            filename        TEXT NOT NULL DEFAULT '',
            size_bytes      INTEGER NOT NULL DEFAULT 0,
            local_ok        INTEGER NOT NULL DEFAULT 0,
            mikrotik_ok     INTEGER NOT NULL DEFAULT 0,
            mikrotik_msg    TEXT NOT NULL DEFAULT '',
            email_ok        INTEGER NOT NULL DEFAULT 0,
            email_msg       TEXT NOT NULL DEFAULT '',
            created_at      DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
        )
    ");
    return $pdo;
}

function backupSettingDefaults(): array
{
    return [
        'backup_auto_enabled'    => '1',
        'backup_schedule_time'   => '00:00',
        'backup_retain_local'    => '14',
        'backup_retain_mikrotik' => '7',
        'backup_mt_enabled'      => '1',
        'backup_mt_folder'       => 'doitwifi.backups',
        'backup_mt_ftp_host'     => '',
        'backup_mt_ftp_port'     => '21',
        'backup_mt_ftp_user'     => '',
        'backup_mt_ftp_pass'     => '',
        'backup_email_enabled'   => '0',
        'backup_email_to'        => '',
        'backup_email_folder'    => 'doitwifi.backups',
        'backup_smtp_host'       => 'smtp.gmail.com',
        'backup_smtp_port'       => '587',
        'backup_smtp_secure'     => 'tls',
        'backup_smtp_user'       => '',
        'backup_smtp_pass'       => '',
        'backup_smtp_from'       => '',
        'backup_imap_enabled'    => '0',
        'backup_imap_host'       => 'imap.gmail.com',
        'backup_imap_port'       => '993',
        'backup_tg_notify'       => '1',
        'backup_cron_key'        => '',
        'backup_last_auto_date'  => '',
        'backup_last_run_at'     => '',
    ];
}

function backupGetConfig(?PDO $pdo = null): array
{
    $pdo  = backupEnsureSchema($pdo);
    $cfg  = backupSettingDefaults();
    $rows = $pdo->query("SELECT \"key\" AS k, \"value\" AS v FROM app_settings WHERE \"key\" LIKE 'backup_%'")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $k = (string) ($r['k'] ?? '');
        if (array_key_exists($k, $cfg)) {
            $cfg[$k] = (string) ($r['v'] ?? '');
        }
    }

    if (trim($cfg['backup_cron_key']) === '') {
        $key = bin2hex(random_bytes(16));
        backupSaveSettings(['backup_cron_key' => $key], $pdo);
        $cfg['backup_cron_key'] = $key;
    }

    $cfg['backup_mt_folder']    = backupSanitizeFolder($cfg['backup_mt_folder'], 'doitwifi.backups');
    $cfg['backup_email_folder'] = backupSanitizeFolder($cfg['backup_email_folder'], 'doitwifi.backups');
    if (!preg_match('/^\d{2}:\d{2}$/', $cfg['backup_schedule_time'])) {
        $cfg['backup_schedule_time'] = '00:00';
    }
    return $cfg;
}

function backupSanitizeFolder(string $raw, string $default = 'doitwifi.backups'): string
{
    $clean = trim(str_replace(['\\', '..', "\0"], ['/', '', ''], $raw), "/ \t\r\n");
    $clean = preg_replace('/[^A-Za-z0-9._\-\/]/', '', $clean) ?? '';
    return $clean !== '' ? $clean : $default;
}

function backupSaveSettings(array $pairs, ?PDO $pdo = null): void
{
    $pdo = backupEnsureSchema($pdo);
    $st  = $pdo->prepare('INSERT INTO app_settings ("key", "value") VALUES (:k, :v) ON CONFLICT("key") DO UPDATE SET "value" = excluded."value"');
    foreach ($pairs as $k => $v) {
        $st->execute([':k' => (string) $k, ':v' => (string) $v]);
    }
}

function backupListDatabases(): array
{
    $dir  = backupStorageDir();
    $list = [];
    if (!is_dir($dir)) {
        return $list;
    }
    foreach (glob($dir . '/*.sqlite') ?: [] as $path) {
        if (!is_file($path)) {
            continue;
        }
        $name = basename($path);
        $list[] = [
            'name'     => $name,
            'path'     => $path,
            'size'     => (int) (@filesize($path) ?: 0),
            'modified' => date('Y-m-d H:i:s', (int) (@filemtime($path) ?: time())),
        ];
    }
    usort($list, static fn(array $a, array $b): int => strcmp($a['name'], $b['name']));
    return $list;
}

function backupFormatBytes(int $bytes): string
{
    if ($bytes < 1024) {
        return $bytes . ' B';
    }
    if ($bytes < 1048576) {
        return number_format($bytes / 1024, 1) . ' KB';
    }
    return number_format($bytes / 1048576, 2) . ' MB';
}

/* ============================================================================
 * PURE-PHP ZIP WRITER & READER (TANPA BUTUH EKSTENSI ZipArchive)
 * ============================================================================ */

function backupDosTime(int $ts): array
{
    $d = getdate($ts);
    $yr = max(1980, (int) $d['year']);
    $dosDate = (($yr - 1980) << 9) | ((int) $d['mon'] << 5) | (int) $d['mday'];
    $dosTime = ((int) $d['hours'] << 11) | ((int) $d['minutes'] << 5) | ((int) $d['seconds'] >> 1);
    return [$dosTime, $dosDate];
}

/**
 * Buat file ZIP standar murni PHP.
 * @param array<string, string> $entries ['doitwifi.backups/app.sqlite' => binaryData, ...]
 */
function backupBuildZip(string $destZipPath, array $entries): int
{
    $fp = @fopen($destZipPath, 'wb');
    if ($fp === false) {
        throw new RuntimeException('Tidak dapat membuat file backup ZIP: ' . basename($destZipPath));
    }

    $central = '';
    $offset  = 0;
    $count   = 0;
    [$dosTime, $dosDate] = backupDosTime(time());

    foreach ($entries as $entryName => $data) {
        $name   = ltrim(str_replace('\\', '/', (string) $entryName), '/');
        $raw    = (string) $data;
        $rawLen = strlen($raw);
        $crc    = (int) sprintf('%u', crc32($raw));

        if (function_exists('gzdeflate') && $rawLen > 0) {
            $comp   = gzdeflate($raw, 6);
            $method = 8;
            if ($comp === false) {
                $comp   = $raw;
                $method = 0;
            }
        } else {
            $comp   = $raw;
            $method = 0;
        }
        $compLen = strlen($comp);
        $nameLen = strlen($name);

        $localHdr = pack(
            'VvvvvvVVVvv',
            0x04034b50,
            20,
            0x0800,
            $method,
            $dosTime,
            $dosDate,
            $crc,
            $compLen,
            $rawLen,
            $nameLen,
            0
        );
        fwrite($fp, $localHdr . $name . $comp);

        $central .= pack(
            'VvvvvvvVVVvvvvvVV',
            0x02014b50,
            20,
            20,
            0x0800,
            $method,
            $dosTime,
            $dosDate,
            $crc,
            $compLen,
            $rawLen,
            $nameLen,
            0,
            0,
            0,
            0,
            32,
            $offset
        ) . $name;

        $offset += strlen($localHdr) + $nameLen + $compLen;
        $count++;
    }

    $cdSize = strlen($central);
    $eocd   = pack(
        'VvvvvVVv',
        0x06054b50,
        0,
        0,
        $count,
        $count,
        $cdSize,
        $offset,
        0
    );

    fwrite($fp, $central . $eocd);
    fclose($fp);

    return (int) (@filesize($destZipPath) ?: 0);
}

/**
 * Baca semua isi file dari ZIP murni PHP (tanpa butuh ZipArchive).
 * @return array<string, string>
 */
function backupReadZip(string $zipPath): array
{
    $raw = @file_get_contents($zipPath);
    if (!is_string($raw) || strlen($raw) < 22) {
        throw new RuntimeException('File ZIP tidak valid atau kosong.');
    }

    $eocdPos = strrpos($raw, "\x50\x4b\x05\x06");
    if ($eocdPos === false || $eocdPos + 22 > strlen($raw)) {
        throw new RuntimeException('Format arsip ZIP rusak (EOCD tidak ditemukan).');
    }

    $eocd = unpack('Vsig/vdisk/vcdDisk/ventriesDisk/ventriesTotal/VcdSize/VcdOffset/vcommentLen', substr($raw, $eocdPos, 22));
    if (!is_array($eocd)) {
        throw new RuntimeException('Gagal membaca header EOCD ZIP.');
    }

    $pos     = (int) $eocd['cdOffset'];
    $end     = $pos + (int) $eocd['cdSize'];
    $entries = [];

    while ($pos + 46 <= $end && $pos + 46 <= strlen($raw)) {
        if (substr($raw, $pos, 4) !== "\x50\x4b\x01\x02") {
            break;
        }
        $cd = unpack(
            'Vsig/vverMade/vverNeed/vflag/vmethod/vmodTime/vmodDate/Vcrc/VcompSize/VuncompSize/vnameLen/vextraLen/vcommentLen/vdiskStart/vinternAttr/VexternAttr/VlocalOff',
            substr($raw, $pos, 46)
        );
        if (!is_array($cd)) {
            break;
        }
        $name    = substr($raw, $pos + 46, (int) $cd['nameLen']);
        $pos    += 46 + (int) $cd['nameLen'] + (int) $cd['extraLen'] + (int) $cd['commentLen'];

        if ($name === '' || str_ends_with($name, '/')) {
            continue;
        }

        $lOff = (int) $cd['localOff'];
        if ($lOff + 30 > strlen($raw) || substr($raw, $lOff, 4) !== "\x50\x4b\x03\x04") {
            continue;
        }
        $lh = unpack('Vsig/vver/vflag/vmethod/vtime/vdate/Vcrc/Vcomp/Vuncomp/vnameLen/vextraLen', substr($raw, $lOff, 30));
        if (!is_array($lh)) {
            continue;
        }
        $dataOff  = $lOff + 30 + (int) $lh['nameLen'] + (int) $lh['extraLen'];
        $compData = substr($raw, $dataOff, (int) $cd['compSize']);
        $method   = (int) $cd['method'];

        if ($method === 0) {
            $out = $compData;
        } elseif ($method === 8 && function_exists('gzinflate')) {
            $out = @gzinflate($compData);
            if ($out === false) {
                throw new RuntimeException('Gagal mengekstrak entri ZIP: ' . $name);
            }
        } else {
            throw new RuntimeException('Metode kompresi ZIP tidak didukung (' . $method . ') pada: ' . $name);
        }

        $entries[$name] = $out;
    }

    return $entries;
}

/* ============================================================================
 * SNAPSHOT & CREATE BACKUP BUNDLE (.zip berisi folder doitwifi.backups/)
 * ============================================================================ */

function backupSnapshotSqliteBinary(string $dbPath): string
{
    $tmp = backupDir() . '/.snap-' . bin2hex(random_bytes(6)) . '.sqlite';
    try {
        $pdo = new PDO('sqlite:' . $dbPath);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA busy_timeout = 5000');
        try {
            $pdo->exec('PRAGMA wal_checkpoint(TRUNCATE)');
        } catch (Throwable) {
        }
        try {
            $quoted = str_replace("'", "''", $tmp);
            $pdo->exec("VACUUM INTO '{$quoted}'");
            if (is_file($tmp) && filesize($tmp) > 0) {
                $bin = (string) file_get_contents($tmp);
                @unlink($tmp);
                return $bin;
            }
        } catch (Throwable) {
            @unlink($tmp);
        }
        $pdo = null;
    } catch (Throwable) {
        @unlink($tmp);
    }

    $bin = @file_get_contents($dbPath);
    if (!is_string($bin) || $bin === '') {
        throw new RuntimeException('Gagal membaca database: ' . basename($dbPath));
    }
    return $bin;
}

function backupCreateArchive(string $prefix = 'doitwifi-backup', string $folderInside = 'doitwifi.backups'): array
{
    $folderInside = backupSanitizeFolder($folderInside, 'doitwifi.backups');
    $dbs = backupListDatabases();
    if ($dbs === []) {
        throw new RuntimeException('Tidak ada file database SQLite ditemukan di folder storage/.');
    }

    $entries  = [];
    $manifest = [
        'app'        => 'DOiTWiFi',
        'folder'     => $folderInside,
        'created_at' => date('Y-m-d H:i:s') . ' WIB',
        'host'       => (string) ($_SERVER['HTTP_HOST'] ?? gethostname() ?: 'server'),
        'files'      => [],
    ];

    foreach ($dbs as $d) {
        $bin = backupSnapshotSqliteBinary($d['path']);
        $entries[$folderInside . '/' . $d['name']] = $bin;
        $manifest['files'][] = [
            'name'   => $d['name'],
            'size'   => strlen($bin),
            'sha256' => hash('sha256', $bin),
        ];
    }

    $entries[$folderInside . '/manifest.json'] = (string) json_encode(
        $manifest,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );

    $safePref = preg_replace('/[^A-Za-z0-9._\-]/', '', $prefix) ?: 'doitwifi-backup';
    $filename = $safePref . '-' . date('Ymd-His') . '.zip';
    $zipPath  = backupDir() . '/' . $filename;
    $size     = backupBuildZip($zipPath, $entries);

    return [
        'filename' => $filename,
        'path'     => $zipPath,
        'size'     => $size,
        'files'    => $manifest['files'],
    ];
}

function backupListLocalArchives(): array
{
    $dir  = backupDir();
    $list = [];
    foreach (glob($dir . '/*.zip') ?: [] as $path) {
        if (!is_file($path)) {
            continue;
        }
        $list[] = [
            'filename' => basename($path),
            'path'     => $path,
            'size'     => (int) (@filesize($path) ?: 0),
            'mtime'    => (int) (@filemtime($path) ?: 0),
            'modified' => date('Y-m-d H:i:s', (int) (@filemtime($path) ?: time())),
        ];
    }
    usort($list, static fn(array $a, array $b): int => $b['mtime'] <=> $a['mtime']);
    return $list;
}

function backupPruneLocal(int $keep = 14): void
{
    $keep = max(1, min(180, $keep));
    $all  = array_values(array_filter(
        backupListLocalArchives(),
        static fn(array $r): bool => !str_starts_with($r['filename'], 'pre-restore-')
    ));
    if (count($all) <= $keep) {
        return;
    }
    foreach (array_slice($all, $keep) as $old) {
        @unlink($old['path']);
    }
}

/* ============================================================================
 * RESTORE / UPLOAD DATABASE (VALIDASI INTEGRITAS + AUTO PRE-RESTORE SNAPSHOT)
 * ============================================================================ */

function backupValidateSqliteBinary(string $bin, string $label): array
{
    if (strlen($bin) < 100 || !str_starts_with($bin, "SQLite format 3\0")) {
        throw new RuntimeException("File {$label} bukan database SQLite yang valid.");
    }
    $tmp = backupDir() . '/.verify-' . bin2hex(random_bytes(6)) . '.sqlite';
    if (@file_put_contents($tmp, $bin) === false) {
        throw new RuntimeException('Gagal menulis file sementara untuk verifikasi.');
    }
    try {
        $pdo = new PDO('sqlite:' . $tmp);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $chk = strtolower(trim((string) $pdo->query('PRAGMA integrity_check')->fetchColumn()));
        if ($chk !== 'ok') {
            throw new RuntimeException("Integritas SQLite {$label} gagal: {$chk}");
        }
        $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN) ?: [];
        $pdo = null;
        return array_map('strval', $tables);
    } finally {
        @unlink($tmp);
    }
}

function backupUpgradeRestoredSqlite(string $dbPath, string $baseName): void
{
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA busy_timeout = 5000');

    $tables = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    $has    = static fn(string $t): bool => in_array($t, $tables, true);

    if ($baseName === 'app.sqlite' || $has('users') || $has('mikrotik_devices')) {
        // 1. Pastikan kolom multi-router pada mikrotik_devices
        if ($has('mikrotik_devices')) {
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
                } catch (Throwable) {
                }
            }
            $devs = $pdo->query('SELECT id, slug, hotspot_dns, name FROM mikrotik_devices ORDER BY id ASC')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($devs as $dv) {
                if (trim((string) ($dv['slug'] ?? '')) === '') {
                    $raw  = str_replace('@', '', trim((string) (($dv['hotspot_dns'] ?? '') ?: ($dv['name'] ?? ''))));
                    $slug = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $raw) ?? '', '-')) ?: ('router-' . (int) $dv['id']);
                    $pdo->prepare('UPDATE mikrotik_devices SET slug = :s WHERE id = :id')
                        ->execute([':s' => substr($slug, 0, 40), ':id' => (int) $dv['id']]);
                }
            }
        }

        // 2. Pastikan kolom & CHECK role terbaru pada users + perbaiki id=0 dari backup versi lama
        if ($has('users')) {
            foreach ([
                'ALTER TABLE users ADD COLUMN router_id INTEGER DEFAULT NULL',
                'ALTER TABLE users ADD COLUMN is_superadmin INTEGER NOT NULL DEFAULT 0',
                "ALTER TABLE users ADD COLUMN email TEXT NOT NULL DEFAULT ''",
            ] as $sql) {
                try {
                    $pdo->exec($sql);
                } catch (Throwable) {
                }
            }

            // Rebuild tabel users jika CHECK constraint lama belum mengizinkan role 'teknisi'
            $uDdl = (string) ($pdo->query("SELECT sql FROM sqlite_master WHERE type='table' AND name='users'")->fetchColumn() ?: '');
            if ($uDdl !== '' && stripos($uDdl, 'CHECK') !== false && stripos($uDdl, 'teknisi') === false) {
                $pdo->exec('PRAGMA foreign_keys = OFF');
                $pdo->exec('BEGIN IMMEDIATE');
                try {
                    $pdo->exec("
                        CREATE TABLE users_new_mig (
                            id            INTEGER PRIMARY KEY AUTOINCREMENT,
                            username      TEXT NOT NULL UNIQUE,
                            password_hash TEXT NOT NULL,
                            role          TEXT NOT NULL DEFAULT 'seller' CHECK (role IN ('admin','seller','teknisi')),
                            phone         TEXT NOT NULL DEFAULT '',
                            telegram      TEXT NOT NULL DEFAULT '',
                            chat_id       TEXT NOT NULL DEFAULT '',
                            balance       INTEGER NOT NULL DEFAULT 0,
                            is_active     INTEGER NOT NULL DEFAULT 1,
                            router_id     INTEGER DEFAULT NULL,
                            is_superadmin INTEGER NOT NULL DEFAULT 0,
                            created_at    DATETIME DEFAULT (datetime('now', '+7 hours')),
                            email         TEXT NOT NULL DEFAULT ''
                        )
                    ");
                    $pdo->exec("
                        INSERT INTO users_new_mig
                            (id, username, password_hash, role, phone, telegram, chat_id, balance, is_active, router_id, is_superadmin, created_at, email)
                        SELECT
                            id, username, password_hash, role,
                            COALESCE(phone, ''), COALESCE(telegram, ''), COALESCE(chat_id, ''),
                            COALESCE(balance, 0), COALESCE(is_active, 1),
                            router_id, COALESCE(is_superadmin, 0), created_at, COALESCE(email, '')
                        FROM users
                    ");
                    $pdo->exec('DROP TABLE users');
                    $pdo->exec('ALTER TABLE users_new_mig RENAME TO users');
                    $pdo->exec('COMMIT');
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->exec('ROLLBACK');
                    }
                    throw $e;
                } finally {
                    $pdo->exec('PRAGMA foreign_keys = ON');
                }
            }

            // Perbaiki user ber-ID 0 (dari migrasi legacy JSON) -> pindahkan ke MAX(id)+1 agar lolos cek $uid > 0
            $hasZero = (int) $pdo->query('SELECT COUNT(*) FROM users WHERE id = 0')->fetchColumn();
            if ($hasZero > 0) {
                $newId = max(1, (int) $pdo->query('SELECT COALESCE(MAX(id), 0) FROM users')->fetchColumn() + 1);
                $pdo->exec('PRAGMA foreign_keys = OFF');
                $pdo->exec('BEGIN IMMEDIATE');
                try {
                    $pdo->prepare('UPDATE users SET id = :nid WHERE id = 0')->execute([':nid' => $newId]);
                    foreach (['seller_voucher_logs', 'topup_logs', 'notifications', 'seller_billing_logs'] as $refTbl) {
                        if ($has($refTbl)) {
                            $pdo->prepare("UPDATE \"{$refTbl}\" SET user_id = :nid WHERE user_id = 0")->execute([':nid' => $newId]);
                        }
                    }
                    $pdo->exec('COMMIT');
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->exec('ROLLBACK');
                    }
                } finally {
                    $pdo->exec('PRAGMA foreign_keys = ON');
                }
            }

            // Pastikan minimal 1 admin menjadi Super Admin & seller/teknisi terikat ke router utama
            $firstRid = $has('mikrotik_devices')
                ? (int) ($pdo->query('SELECT id FROM mikrotik_devices ORDER BY is_active DESC, id ASC LIMIT 1')->fetchColumn() ?: 1)
                : 1;
            $saCnt = (int) $pdo->query("SELECT COUNT(*) FROM users WHERE role = 'admin' AND is_superadmin = 1")->fetchColumn();
            if ($saCnt === 0) {
                $adm = $pdo->query("SELECT id FROM users WHERE role = 'admin' ORDER BY id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
                if (is_array($adm)) {
                    $pdo->prepare('UPDATE users SET is_superadmin = 1, router_id = NULL WHERE id = :id')
                        ->execute([':id' => (int) $adm['id']]);
                }
            }
            $pdo->prepare("UPDATE users SET router_id = :rid WHERE role IN ('seller','teknisi') AND (router_id IS NULL OR router_id <= 0)")
                ->execute([':rid' => $firstRid]);
        }

        // 3. Pastikan kolom router_id di agenda_tickets, netmap, acs_servers & tabel backup_logs
        if ($has('agenda_tickets')) {
            try {
                $pdo->exec('ALTER TABLE agenda_tickets ADD COLUMN router_id INTEGER NOT NULL DEFAULT 0');
            } catch (Throwable) {
            }
            $firstRid = $has('mikrotik_devices')
                ? (int) ($pdo->query('SELECT id FROM mikrotik_devices ORDER BY is_active DESC, id ASC LIMIT 1')->fetchColumn() ?: 1)
                : 1;
            $pdo->prepare('UPDATE agenda_tickets SET router_id = :rid WHERE router_id IS NULL OR router_id <= 0')
                ->execute([':rid' => $firstRid]);
        }
        backupEnsureSchema($pdo);
    }

    if ($baseName === 'order.sqlite' || $has('orders')) {
        if ($has('orders')) {
            foreach ([
                "ALTER TABLE orders ADD COLUMN jenis TEXT NOT NULL DEFAULT ''",
                "ALTER TABLE orders ADD COLUMN updated_at TEXT NOT NULL DEFAULT ''",
                "ALTER TABLE orders ADD COLUMN settle_source TEXT NOT NULL DEFAULT ''",
                "ALTER TABLE orders ADD COLUMN error TEXT NOT NULL DEFAULT ''",
                "ALTER TABLE orders ADD COLUMN tg_pending_msgs TEXT NOT NULL DEFAULT ''",
                'ALTER TABLE orders ADD COLUMN router_id INTEGER NOT NULL DEFAULT 0',
                "ALTER TABLE orders ADD COLUMN router_slug TEXT NOT NULL DEFAULT ''",
            ] as $sql) {
                try {
                    $pdo->exec($sql);
                } catch (Throwable) {
                }
            }
            $pdo->exec("UPDATE orders SET paid_amount = 0 WHERE paid_amount IS NULL");
            $pdo->exec("UPDATE orders SET router_id = 1 WHERE router_id IS NULL OR router_id <= 0");
        }
        if ($has('coffee_payments')) {
            foreach ([
                "ALTER TABLE coffee_payments ADD COLUMN raw_payload TEXT NOT NULL DEFAULT ''",
                'ALTER TABLE coffee_payments ADD COLUMN matched INTEGER NOT NULL DEFAULT 1',
                'ALTER TABLE coffee_payments ADD COLUMN received_ts INTEGER NOT NULL DEFAULT 0',
                "ALTER TABLE coffee_payments ADD COLUMN created_at TEXT NOT NULL DEFAULT ''",
            ] as $sql) {
                try {
                    $pdo->exec($sql);
                } catch (Throwable) {
                }
            }
        }
    }

    $pdo = null;
}

function backupRestoreFromFile(string $uploadedPath, string $originalName): array
{
    if (!is_file($uploadedPath) || (int) (@filesize($uploadedPath) ?: 0) < 100) {
        throw new RuntimeException('File backup kosong atau tidak ditemukan.');
    }

    $ext   = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
    $toPut = []; // target basename => binary

    if ($ext === 'zip') {
        $entries = backupReadZip($uploadedPath);
        foreach ($entries as $entryName => $bin) {
            $base = basename(str_replace('\\', '/', $entryName));
            if (!preg_match('/^[A-Za-z0-9._\-]+\.sqlite$/', $base)) {
                continue;
            }
            backupValidateSqliteBinary($bin, $base);
            $toPut[$base] = $bin;
        }
        if ($toPut === []) {
            throw new RuntimeException('Tidak ada file *.sqlite yang valid di dalam arsip ZIP tersebut.');
        }
    } elseif (in_array($ext, ['sqlite', 'db', 'sqlite3'], true)) {
        $bin    = (string) file_get_contents($uploadedPath);
        $tables = backupValidateSqliteBinary($bin, $originalName);
        if (in_array('orders', $tables, true) && !in_array('users', $tables, true)) {
            $target = 'order.sqlite';
        } elseif (in_array('mikrotik_backups', $tables, true) && !in_array('users', $tables, true)) {
            $target = 'mikrotik.sqlite';
        } elseif (in_array('users', $tables, true) || in_array('app_settings', $tables, true)) {
            $target = 'app.sqlite';
        } else {
            $base = basename($originalName);
            $target = preg_match('/^[A-Za-z0-9._\-]+\.sqlite$/', $base) ? $base : 'app.sqlite';
        }
        $toPut[$target] = $bin;
    } else {
        throw new RuntimeException('Format file tidak didukung. Unggah file .zip hasil backup atau file .sqlite.');
    }

    // Buat safety snapshot otomatis sebelum menimpa database live
    $safety = backupCreateArchive('pre-restore', 'doitwifi.backups');

    $storage  = backupStorageDir();
    $restored = [];
    foreach ($toPut as $base => $bin) {
        $dest = $storage . '/' . $base;
        $tmp  = $storage . '/.restore-' . bin2hex(random_bytes(5)) . '-' . $base;
        if (@file_put_contents($tmp, $bin) === false) {
            throw new RuntimeException('Gagal menulis file restore: ' . $base);
        }
        // Otomatis upgrade skema backup lama agar kompatibel 100% dengan multi-router & Super Admin
        try {
            backupUpgradeRestoredSqlite($tmp, $base);
        } catch (Throwable $e) {
            @unlink($tmp);
            throw new RuntimeException('Gagal menyesuaikan skema ' . $base . ': ' . $e->getMessage());
        }
        // Hapus WAL/SHM lama agar SQLite membaca file baru bersih
        @unlink($dest . '-wal');
        @unlink($dest . '-shm');
        if (!@rename($tmp, $dest)) {
            $upgradedBin = (string) file_get_contents($tmp);
            if (@file_put_contents($dest, $upgradedBin) === false) {
                @unlink($tmp);
                throw new RuntimeException('Gagal mengganti file database: ' . $base);
            }
            @unlink($tmp);
        }
        $restored[] = $base . ' (' . backupFormatBytes((int) (@filesize($dest) ?: strlen($bin))) . ')';
    }

    return [
        'ok'            => true,
        'restored'      => $restored,
        'safety_backup' => $safety['filename'],
    ];
}

/* ============================================================================
 * UPLOAD KE MIKROTIK KE FOLDER doitwifi.backups/ (PURE-PHP FTP + FALLBACK)
 * ============================================================================ */

function backupResolveMikrotikCreds(array $cfg): array
{
    $host = trim((string) ($cfg['backup_mt_ftp_host'] ?? ''));
    $port = (int) ($cfg['backup_mt_ftp_port'] ?? 21);
    $user = trim((string) ($cfg['backup_mt_ftp_user'] ?? ''));
    $pass = (string) ($cfg['backup_mt_ftp_pass'] ?? '');

    if ($host === '' && defined('ROUTER_HOST')) {
        $host = trim((string) ROUTER_HOST);
    }
    if ($user === '' && defined('ROUTER_USER')) {
        $user = trim((string) ROUTER_USER);
    }
    if ($pass === '' && defined('ROUTER_PASS')) {
        $pass = (string) ROUTER_PASS;
    }

    if ($host === '') {
        try {
            $r = db()->query("SELECT host, username, password FROM mikrotik_devices WHERE host <> '' ORDER BY is_active DESC, id ASC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
            if (is_array($r)) {
                $host = trim((string) ($r['host'] ?? ''));
                if ($user === '') {
                    $user = trim((string) ($r['username'] ?? ''));
                }
                if ($pass === '') {
                    $pass = (string) ($r['password'] ?? '');
                }
            }
        } catch (Throwable) {
        }
    }

    return [
        'host'   => $host,
        'port'   => $port > 0 ? $port : 21,
        'user'   => $user,
        'pass'   => $pass,
        'folder' => backupSanitizeFolder((string) ($cfg['backup_mt_folder'] ?? 'doitwifi.backups'), 'doitwifi.backups'),
    ];
}

function backupFtpReadResp($sock): array
{
    $lines = [];
    $code  = 0;
    while (!feof($sock)) {
        $line = fgets($sock, 4096);
        if ($line === false) {
            break;
        }
        $lines[] = rtrim($line, "\r\n");
        if (preg_match('/^(\d{3}) /', $line, $m)) {
            $code = (int) $m[1];
            break;
        }
    }
    return [$code, implode(' | ', $lines)];
}

function backupFtpCmd($sock, string $cmd): array
{
    fwrite($sock, $cmd . "\r\n");
    return backupFtpReadResp($sock);
}

function backupFtpOpenPasv($sock, string $fallbackHost)
{
    [$code, $resp] = backupFtpCmd($sock, 'PASV');
    if ($code !== 227 || !preg_match('/\((\d+),(\d+),(\d+),(\d+),(\d+),(\d+)\)/', $resp, $m)) {
        throw new RuntimeException('MikroTik FTP PASV ditolak (' . $code . '): ' . $resp);
    }
    $ip   = "{$m[1]}.{$m[2]}.{$m[3]}.{$m[4]}";
    $port = ((int) $m[5] * 256) + (int) $m[6];
    // Gunakan host target jika MikroTik di balik NAT mengembalikan IP privat berbeda
    $dataSock = @stream_socket_client("tcp://{$ip}:{$port}", $en, $es, 8);
    if (!$dataSock && $ip !== $fallbackHost) {
        $dataSock = @stream_socket_client("tcp://{$fallbackHost}:{$port}", $en, $es, 8);
    }
    if (!$dataSock) {
        throw new RuntimeException("Gagal membuka koneksi data FTP ({$fallbackHost}:{$port}): {$es}");
    }
    stream_set_timeout($dataSock, 25);
    return $dataSock;
}

function backupUploadToMikrotik(string $zipPath, array $cfg): array
{
    $mt = backupResolveMikrotikCreds($cfg);
    if ($mt['host'] === '' || $mt['user'] === '') {
        return ['ok' => false, 'msg' => 'Host / Username MikroTik belum dikonfigurasi.'];
    }
    if (!is_file($zipPath)) {
        return ['ok' => false, 'msg' => 'File backup lokal tidak ditemukan.'];
    }

    $filename = basename($zipPath);
    $folder   = $mt['folder'];
    $retain   = max(1, min(60, (int) ($cfg['backup_retain_mikrotik'] ?? 7)));

    $sock = @stream_socket_client("tcp://{$mt['host']}:{$mt['port']}", $errno, $errstr, 8);
    if (!$sock) {
        return [
            'ok'  => false,
            'msg' => "Tidak bisa terhubung ke FTP MikroTik {$mt['host']}:{$mt['port']} ({$errstr}). Pastikan service FTP aktif di IP → Services MikroTik.",
        ];
    }

    stream_set_timeout($sock, 20);
    try {
        [$code, $resp] = backupFtpReadResp($sock);
        if ($code !== 220) {
            throw new RuntimeException("Banner FTP tidak valid ({$code}): {$resp}");
        }

        [$code, $resp] = backupFtpCmd($sock, 'USER ' . $mt['user']);
        if (!in_array($code, [230, 331], true)) {
            throw new RuntimeException("FTP USER ditolak ({$code}): {$resp}");
        }
        if ($code === 331) {
            [$code, $resp] = backupFtpCmd($sock, 'PASS ' . $mt['pass']);
            if ($code !== 230) {
                throw new RuntimeException("Login FTP MikroTik gagal ({$code}): periksa username/password.");
            }
        }

        backupFtpCmd($sock, 'TYPE I');

        // Deteksi folder flash/ pada RouterBOARD bila tersedia agar backup tahan reboot
        $targetDir = $folder;
        [$cFlash] = backupFtpCmd($sock, 'CWD /flash');
        if ($cFlash === 250) {
            $targetDir = 'flash/' . $folder;
            backupFtpCmd($sock, 'CWD /');
        }

        // Buat folder doitwifi.backups secara bertahap bila belum ada
        $acc = '';
        foreach (explode('/', trim($targetDir, '/')) as $seg) {
            if ($seg === '') {
                continue;
            }
            $acc = $acc === '' ? $seg : ($acc . '/' . $seg);
            backupFtpCmd($sock, 'MKD ' . $acc);
        }

        [$cCwd] = backupFtpCmd($sock, 'CWD /' . trim($targetDir, '/'));
        $remoteTarget = ($cCwd === 250) ? $filename : (trim($targetDir, '/') . '/' . $filename);

        $dataSock = backupFtpOpenPasv($sock, $mt['host']);
        [$code, $resp] = backupFtpCmd($sock, 'STOR ' . $remoteTarget);
        if (!in_array($code, [125, 150], true)) {
            fclose($dataSock);
            throw new RuntimeException("Gagal memulai upload FTP ({$code}): {$resp}");
        }

        $fp = fopen($zipPath, 'rb');
        if ($fp !== false) {
            while (!feof($fp)) {
                $chunk = fread($fp, 16384);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                fwrite($dataSock, $chunk);
            }
            fclose($fp);
        }
        fclose($dataSock);

        [$code, $resp] = backupFtpReadResp($sock);
        if (!in_array($code, [226, 250], true)) {
            throw new RuntimeException("Upload FTP tidak selesai sempurna ({$code}): {$resp}");
        }

        // Hapus backup lama di MikroTik agar ruang disk tetap lega (simpan $retain terakhir)
        try {
            $listSock = backupFtpOpenPasv($sock, $mt['host']);
            [$lCode] = backupFtpCmd($sock, 'NLST');
            $rawList = '';
            if (in_array($lCode, [125, 150], true)) {
                while (!feof($listSock)) {
                    $c = fread($listSock, 4096);
                    if ($c === false || $c === '') {
                        break;
                    }
                    $rawList .= $c;
                }
                fclose($listSock);
                backupFtpReadResp($sock);
            } else {
                fclose($listSock);
            }

            $zips = [];
            foreach (preg_split('/\r?\n/', trim($rawList)) ?: [] as $item) {
                $b = basename(trim($item));
                if (preg_match('/^doitwifi-backup-\d{8}-\d{6}\.zip$/i', $b)) {
                    $zips[] = $b;
                }
            }
            rsort($zips);
            if (count($zips) > $retain) {
                foreach (array_slice($zips, $retain) as $oldFile) {
                    backupFtpCmd($sock, 'DELE ' . $oldFile);
                }
            }
        } catch (Throwable) {
            // Pembersihan bersifat opsional
        }

        backupFtpCmd($sock, 'QUIT');
        fclose($sock);

        return [
            'ok'   => true,
            'path' => trim($targetDir, '/') . '/' . $filename,
            'msg'  => 'Terunggah ke MikroTik: ' . trim($targetDir, '/') . '/' . $filename,
        ];
    } catch (Throwable $e) {
        @fclose($sock);
        return ['ok' => false, 'msg' => $e->getMessage()];
    }
}

function backupTestMikrotikFtp(array $cfg): array
{
    $mt = backupResolveMikrotikCreds($cfg);
    if ($mt['host'] === '' || $mt['user'] === '') {
        return ['ok' => false, 'msg' => 'Host / Username MikroTik masih kosong.'];
    }
    $sock = @stream_socket_client("tcp://{$mt['host']}:{$mt['port']}", $errno, $errstr, 6);
    if (!$sock) {
        return ['ok' => false, 'msg' => "Gagal koneksi FTP ke {$mt['host']}:{$mt['port']} ({$errstr}). Aktifkan service FTP di MikroTik."];
    }
    stream_set_timeout($sock, 10);
    try {
        [$c] = backupFtpReadResp($sock);
        if ($c !== 220) {
            throw new RuntimeException("Respon FTP tidak valid ({$c}).");
        }
        [$c] = backupFtpCmd($sock, 'USER ' . $mt['user']);
        if ($c === 331) {
            [$c] = backupFtpCmd($sock, 'PASS ' . $mt['pass']);
        }
        if ($c !== 230) {
            throw new RuntimeException('Autentikasi FTP MikroTik gagal.');
        }
        backupFtpCmd($sock, 'QUIT');
        fclose($sock);
        return ['ok' => true, 'msg' => "Koneksi FTP MikroTik {$mt['host']}:{$mt['port']} berhasil! Siap upload ke folder {$mt['folder']}/."];
    } catch (Throwable $e) {
        @fclose($sock);
        return ['ok' => false, 'msg' => $e->getMessage()];
    }
}

function backupListMikrotikFiles(array $cfg): array
{
    if (!function_exists('api')) {
        return [];
    }
    $folder = backupSanitizeFolder((string) ($cfg['backup_mt_folder'] ?? 'doitwifi.backups'), 'doitwifi.backups');
    try {
        $rows = api('/file/print', ['=.proplist=name,size,creation-time,type']);
        $out  = [];
        foreach ($rows as $r) {
            $name = (string) ($r['name'] ?? '');
            if (
                str_contains($name, $folder . '/')
                && str_ends_with(strtolower($name), '.zip')
            ) {
                $out[] = [
                    'name' => $name,
                    'size' => (int) ($r['size'] ?? 0),
                    'time' => (string) ($r['creation-time'] ?? ''),
                ];
            }
        }
        usort($out, static fn(array $a, array $b): int => strcmp($b['name'], $a['name']));
        return $out;
    } catch (Throwable) {
        return [];
    }
}

function backupInstallMikrotikScheduler(string $cronUrl, string $scheduleTime = '00:00'): array
{
    if (!function_exists('api')) {
        return ['ok' => false, 'msg' => 'RouterOS API tidak tersedia.'];
    }
    $time = preg_match('/^\d{2}:\d{2}$/', $scheduleTime) ? ($scheduleTime . ':00') : '00:00:00';
    $name = 'doitwifi-auto-backup';
    $evt  = '/tool fetch url="' . str_replace('"', '', $cronUrl) . '" keep-result=no';

    try {
        $existing = api('/system/scheduler/print', ['?name=' . $name]);
        if (!empty($existing[0]['.id'])) {
            api('/system/scheduler/set', [
                '=.id=' . $existing[0]['.id'],
                '=start-time=' . $time,
                '=interval=1d',
                '=on-event=' . $evt,
                '=disabled=no',
                '=comment=DOiTWiFi Auto Backup Harian',
            ]);
        } else {
            api('/system/scheduler/add', [
                '=name=' . $name,
                '=start-time=' . $time,
                '=interval=1d',
                '=on-event=' . $evt,
                '=comment=DOiTWiFi Auto Backup Harian',
            ]);
        }
        return ['ok' => true, 'msg' => "Scheduler MikroTik \"{$name}\" aktif setiap hari pukul {$time} WIB."];
    } catch (Throwable $e) {
        return ['ok' => false, 'msg' => 'Gagal memasang scheduler MikroTik: ' . $e->getMessage()];
    }
}

/* ============================================================================
 * KIRIM BACKUP KE EMAIL + FOLDER doitwifi.backups (PURE-PHP SMTP & IMAP)
 * ============================================================================ */

function backupBuildMimeMessage(
    string $fromAddr,
    string $fromName,
    string $toAddr,
    string $subject,
    string $htmlBody,
    string $folderLabel,
    ?string $attachPath = null,
    ?string $attachName = null
): string {
    $boundary = '==DOiTWiFi_' . bin2hex(random_bytes(10));
    $safeFrom = preg_replace('/[\r\n]+/', ' ', $fromName) ?: 'DOiTWiFi Backup';
    $safeSub  = '=?UTF-8?B?' . base64_encode($subject) . '?=';
    $dateHdr  = date('r');
    $msgId    = '<backup-' . bin2hex(random_bytes(8)) . '@' . (preg_replace('/[^A-Za-z0-9.\-]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'doitwifi.local')) ?: 'doitwifi.local') . '>';

    $headers = [
        'Date: ' . $dateHdr,
        'From: ' . $safeFrom . ' <' . $fromAddr . '>',
        'To: <' . $toAddr . '>',
        'Subject: ' . $safeSub,
        'Message-ID: ' . $msgId,
        'MIME-Version: 1.0',
        'X-DOiTWiFi-Folder: ' . $folderLabel,
        'X-Mailer: DOiTWiFi-Backup/2.0',
        'Content-Type: multipart/mixed; boundary="' . $boundary . '"',
    ];

    $body  = "--{$boundary}\r\n";
    $body .= "Content-Type: text/html; charset=UTF-8\r\n";
    $body .= "Content-Transfer-Encoding: base64\r\n\r\n";
    $body .= chunk_split(base64_encode($htmlBody)) . "\r\n";

    if ($attachPath !== null && is_file($attachPath)) {
        $fname = $attachName ?: basename($attachPath);
        $bin   = (string) file_get_contents($attachPath);
        $body .= "--{$boundary}\r\n";
        $body .= 'Content-Type: application/zip; name="' . $fname . "\"\r\n";
        $body .= "Content-Transfer-Encoding: base64\r\n";
        $body .= 'Content-Disposition: attachment; filename="' . $fname . "\"\r\n\r\n";
        $body .= chunk_split(base64_encode($bin)) . "\r\n";
    }

    $body .= "--{$boundary}--\r\n";

    return implode("\r\n", $headers) . "\r\n\r\n" . $body;
}

function backupSmtpRead($sock): array
{
    $lines = [];
    $code  = 0;
    while (!feof($sock)) {
        $line = fgets($sock, 4096);
        if ($line === false) {
            break;
        }
        $lines[] = rtrim($line, "\r\n");
        if (preg_match('/^(\d{3}) /', $line, $m)) {
            $code = (int) $m[1];
            break;
        }
    }
    return [$code, implode(' | ', $lines)];
}

function backupSmtpSendRaw(array $cfg, string $fromAddr, string $toAddr, string $rawMime): array
{
    $host   = trim((string) ($cfg['backup_smtp_host'] ?? ''));
    $port   = (int) ($cfg['backup_smtp_port'] ?? 587);
    $secure = strtolower(trim((string) ($cfg['backup_smtp_secure'] ?? 'tls')));
    $user   = trim((string) ($cfg['backup_smtp_user'] ?? ''));
    $pass   = (string) ($cfg['backup_smtp_pass'] ?? '');

    if ($host === '') {
        // Fallback PHP mail()
        if (!function_exists('mail')) {
            return ['ok' => false, 'msg' => 'SMTP belum diisi dan fungsi mail() tidak aktif.'];
        }
        $parts = explode("\r\n\r\n", $rawMime, 2);
        $hdrs  = $parts[0] ?? '';
        $body  = $parts[1] ?? '';
        $subj  = '';
        $cleanHdrs = [];
        foreach (explode("\r\n", $hdrs) as $h) {
            if (stripos($h, 'Subject:') === 0) {
                $subj = trim(substr($h, 8));
            } elseif (stripos($h, 'To:') !== 0) {
                $cleanHdrs[] = $h;
            }
        }
        $ok = @mail($toAddr, $subj, $body, implode("\r\n", $cleanHdrs));
        return $ok
            ? ['ok' => true, 'msg' => 'Terkirim via PHP mail() ke ' . $toAddr]
            : ['ok' => false, 'msg' => 'PHP mail() gagal mengirim. Isi SMTP Host/User/App Password agar lebih andal.'];
    }

    $remote = ($secure === 'ssl' ? 'ssl://' : 'tcp://') . $host . ':' . ($port > 0 ? $port : 587);
    $ctx    = stream_context_create([
        'ssl' => [
            'verify_peer'       => false,
            'verify_peer_name'  => false,
            'allow_self_signed' => true,
        ],
    ]);
    $sock = @stream_socket_client($remote, $errno, $errstr, 12, STREAM_CLIENT_CONNECT, $ctx);
    if (!$sock) {
        return ['ok' => false, 'msg' => "Gagal koneksi SMTP {$host}:{$port} ({$errstr})."];
    }

    stream_set_timeout($sock, 25);
    try {
        [$c, $r] = backupSmtpRead($sock);
        if ($c !== 220) {
            throw new RuntimeException("SMTP banner error ({$c}): {$r}");
        }

        $ehloHost = preg_replace('/[^A-Za-z0-9.\-]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'localhost')) ?: 'localhost';
        fwrite($sock, "EHLO {$ehloHost}\r\n");
        [$c, $r] = backupSmtpRead($sock);
        if ($c !== 250) {
            throw new RuntimeException("SMTP EHLO error ({$c}): {$r}");
        }

        if ($secure === 'tls') {
            fwrite($sock, "STARTTLS\r\n");
            [$c, $r] = backupSmtpRead($sock);
            if ($c !== 220) {
                throw new RuntimeException("SMTP STARTTLS gagal ({$c}): {$r}");
            }
            if (!@stream_socket_enable_crypto($sock, true, STREAM_CRYPTO_METHOD_TLS_CLIENT)) {
                throw new RuntimeException('Gagal mengaktifkan enkripsi TLS pada koneksi SMTP.');
            }
            fwrite($sock, "EHLO {$ehloHost}\r\n");
            [$c, $r] = backupSmtpRead($sock);
            if ($c !== 250) {
                throw new RuntimeException("SMTP EHLO pasca-TLS gagal ({$c}): {$r}");
            }
        }

        if ($user !== '') {
            fwrite($sock, "AUTH LOGIN\r\n");
            [$c, $r] = backupSmtpRead($sock);
            if ($c !== 334) {
                throw new RuntimeException("SMTP AUTH LOGIN ditolak ({$c}): {$r}");
            }
            fwrite($sock, base64_encode($user) . "\r\n");
            [$c, $r] = backupSmtpRead($sock);
            if ($c !== 334) {
                throw new RuntimeException("SMTP Username ditolak ({$c}): {$r}");
            }
            fwrite($sock, base64_encode($pass) . "\r\n");
            [$c, $r] = backupSmtpRead($sock);
            if ($c !== 235) {
                throw new RuntimeException("Login SMTP gagal ({$c}). Untuk Gmail gunakan App Password 16 digit.");
            }
        }

        fwrite($sock, "MAIL FROM:<{$fromAddr}>\r\n");
        [$c, $r] = backupSmtpRead($sock);
        if ($c !== 250) {
            throw new RuntimeException("SMTP MAIL FROM ditolak ({$c}): {$r}");
        }

        fwrite($sock, "RCPT TO:<{$toAddr}>\r\n");
        [$c, $r] = backupSmtpRead($sock);
        if (!in_array($c, [250, 251], true)) {
            throw new RuntimeException("SMTP RCPT TO ditolak ({$c}): {$r}");
        }

        fwrite($sock, "DATA\r\n");
        [$c, $r] = backupSmtpRead($sock);
        if ($c !== 354) {
            throw new RuntimeException("SMTP DATA ditolak ({$c}): {$r}");
        }

        // Dot-stuffing sesuai RFC 5321
        $stuffed = preg_replace('/^\./m', '..', $rawMime) ?? $rawMime;
        fwrite($sock, $stuffed . "\r\n.\r\n");
        [$c, $r] = backupSmtpRead($sock);
        if ($c !== 250) {
            throw new RuntimeException("SMTP pengiriman data gagal ({$c}): {$r}");
        }

        fwrite($sock, "QUIT\r\n");
        fclose($sock);
        return ['ok' => true, 'msg' => "Terkirim via SMTP ({$host}) ke {$toAddr}"];
    } catch (Throwable $e) {
        @fclose($sock);
        return ['ok' => false, 'msg' => $e->getMessage()];
    }
}

/**
 * Opsional: simpan salinan email langsung ke folder IMAP "doitwifi.backups" di mailbox.
 */
function backupImapAppendToFolder(array $cfg, string $folderName, string $rawMime): array
{
    $host = trim((string) ($cfg['backup_imap_host'] ?? ''));
    $port = (int) ($cfg['backup_imap_port'] ?? 993);
    $user = trim((string) ($cfg['backup_smtp_user'] ?? ''));
    $pass = (string) ($cfg['backup_smtp_pass'] ?? '');

    if ($host === '' || $user === '' || $pass === '') {
        return ['ok' => false, 'msg' => 'Kredensial IMAP belum lengkap.'];
    }

    $ctx = stream_context_create([
        'ssl' => ['verify_peer' => false, 'verify_peer_name' => false, 'allow_self_signed' => true],
    ]);
    $sock = @stream_socket_client("ssl://{$host}:{$port}", $en, $es, 10, STREAM_CLIENT_CONNECT, $ctx);
    if (!$sock) {
        return ['ok' => false, 'msg' => "IMAP {$host}:{$port} tidak terhubung ({$es})."];
    }
    stream_set_timeout($sock, 20);

    $readTag = static function ($s, string $tag): string {
        $buf = '';
        while (!feof($s)) {
            $line = fgets($s, 4096);
            if ($line === false) {
                break;
            }
            $buf .= $line;
            if (str_starts_with($line, $tag . ' ')) {
                break;
            }
        }
        return $buf;
    };

    try {
        fgets($sock, 4096); // greeting
        $uEsc = str_replace(['\\', '"'], ['\\\\', '\\"'], $user);
        $pEsc = str_replace(['\\', '"'], ['\\\\', '\\"'], $pass);
        fwrite($sock, "A1 LOGIN \"{$uEsc}\" \"{$pEsc}\"\r\n");
        $r1 = $readTag($sock, 'A1');
        if (!str_contains($r1, 'A1 OK')) {
            throw new RuntimeException('Login IMAP gagal.');
        }

        $fEsc = str_replace(['\\', '"'], ['\\\\', '\\"'], $folderName);
        fwrite($sock, "A2 CREATE \"{$fEsc}\"\r\n");
        $readTag($sock, 'A2'); // OK atau ALREADYEXISTS

        $len = strlen($rawMime);
        fwrite($sock, "A3 APPEND \"{$fEsc}\" (\\Seen) {{$len}}\r\n");
        $cont = fgets($sock, 4096);
        if (!is_string($cont) || !str_starts_with($cont, '+')) {
            throw new RuntimeException('Server IMAP menolak APPEND ke folder ' . $folderName);
        }
        fwrite($sock, $rawMime . "\r\n");
        $r3 = $readTag($sock, 'A3');
        fwrite($sock, "A4 LOGOUT\r\n");
        fclose($sock);

        if (!str_contains($r3, 'A3 OK')) {
            throw new RuntimeException('IMAP APPEND gagal disimpan ke folder ' . $folderName);
        }
        return ['ok' => true, 'msg' => "Tersimpan langsung di folder IMAP \"{$folderName}\""];
    } catch (Throwable $e) {
        @fclose($sock);
        return ['ok' => false, 'msg' => $e->getMessage()];
    }
}

function backupSendToEmail(?string $zipPath, array $cfg, bool $isTest = false): array
{
    $to = trim((string) ($cfg['backup_email_to'] ?? ''));
    if ($to === '' || !filter_var($to, FILTER_VALIDATE_EMAIL)) {
        return ['ok' => false, 'msg' => 'Alamat email tujuan belum diisi atau tidak valid.'];
    }

    $folder   = backupSanitizeFolder((string) ($cfg['backup_email_folder'] ?? 'doitwifi.backups'), 'doitwifi.backups');
    $smtpUser = trim((string) ($cfg['backup_smtp_user'] ?? ''));
    $fromAddr = trim((string) ($cfg['backup_smtp_from'] ?? ''));
    if ($fromAddr === '' || !filter_var($fromAddr, FILTER_VALIDATE_EMAIL)) {
        $fromAddr = filter_var($smtpUser, FILTER_VALIDATE_EMAIL)
            ? $smtpUser
            : ('noreply@' . (preg_replace('/[^A-Za-z0-9.\-]/', '', (string) ($_SERVER['HTTP_HOST'] ?? 'doitwifi.local')) ?: 'doitwifi.local'));
    }

    $brand = defined('HOTSPOT_DNS') && trim((string) HOTSPOT_DNS) !== ''
        ? str_replace('@', '', trim((string) HOTSPOT_DNS))
        : 'DOiTWiFi';
    $nowWib = date('d M Y H:i') . ' WIB';

    if ($isTest) {
        $subject = "[{$folder}] Tes Koneksi Email Backup — {$brand}";
        $html    = '<div style="font-family:system-ui,Arial,sans-serif;max-width:520px;padding:18px;border:1px solid #e2e8f0;border-radius:12px;">'
            . '<h2 style="margin:0 0 8px;color:#0f172a;">✅ Tes Email Backup Berhasil</h2>'
            . '<p style="color:#475569;font-size:14px;">Email ini dikirim oleh sistem Auto-Backup <b>' . htmlspecialchars($brand, ENT_QUOTES, 'UTF-8') . '</b>.</p>'
            . '<p style="font-size:13px;color:#334155;">Folder / Label target: <b>' . htmlspecialchars($folder, ENT_QUOTES, 'UTF-8') . '</b><br>'
            . 'Jadwal harian: <b>' . htmlspecialchars((string) ($cfg['backup_schedule_time'] ?? '00:00'), ENT_QUOTES, 'UTF-8') . ' WIB</b><br>'
            . 'Waktu tes: <b>' . $nowWib . '</b></p>'
            . '</div>';
        $raw = backupBuildMimeMessage($fromAddr, $brand . ' Backup', $to, $subject, $html, $folder, null, null);
    } else {
        if ($zipPath === null || !is_file($zipPath)) {
            return ['ok' => false, 'msg' => 'File backup ZIP tidak ditemukan untuk dilampirkan.'];
        }
        $sizeStr    = backupFormatBytes((int) filesize($zipPath));
        $attachName = $folder . '_' . date('Y-m-d_His') . '.zip';
        $subject    = "[{$folder}] Backup Database {$brand} — " . date('Y-m-d H:i') . ' WIB';
        $html       = '<div style="font-family:system-ui,Arial,sans-serif;max-width:560px;padding:18px;border:1px solid #e2e8f0;border-radius:12px;">'
            . '<h2 style="margin:0 0 8px;color:#0f172a;">💾 Backup Database Harian ' . htmlspecialchars($brand, ENT_QUOTES, 'UTF-8') . '</h2>'
            . '<p style="color:#475569;font-size:14px;">Lampiran arsip ZIP berisi seluruh database SQLite di dalam folder <code>' . htmlspecialchars($folder, ENT_QUOTES, 'UTF-8') . '/</code>.</p>'
            . '<table style="width:100%;border-collapse:collapse;font-size:13.5px;margin:10px 0;">'
            . '<tr><td style="padding:4px 0;color:#64748b;">Folder Arsip</td><td style="font-weight:700;">' . htmlspecialchars($folder, ENT_QUOTES, 'UTF-8') . '</td></tr>'
            . '<tr><td style="padding:4px 0;color:#64748b;">File Lampiran</td><td style="font-weight:700;">' . htmlspecialchars($attachName, ENT_QUOTES, 'UTF-8') . '</td></tr>'
            . '<tr><td style="padding:4px 0;color:#64748b;">Ukuran</td><td style="font-weight:700;">' . $sizeStr . '</td></tr>'
            . '<tr><td style="padding:4px 0;color:#64748b;">Waktu Backup</td><td>' . $nowWib . '</td></tr>'
            . '</table>'
            . '<p style="font-size:12px;color:#64748b;margin-top:12px;">Tips Gmail: buat filter dengan subjek <code>[' . htmlspecialchars($folder, ENT_QUOTES, 'UTF-8') . ']</code> → terapkan label <b>' . htmlspecialchars($folder, ENT_QUOTES, 'UTF-8') . '</b> agar semua backup tersusun otomatis.</p>'
            . '</div>';
        $raw = backupBuildMimeMessage($fromAddr, $brand . ' Backup', $to, $subject, $html, $folder, $zipPath, $attachName);
    }

    $smtpRes = backupSmtpSendRaw($cfg, $fromAddr, $to, $raw);
    $notes   = [$smtpRes['msg']];
    $okAny   = (bool) $smtpRes['ok'];

    if (($cfg['backup_imap_enabled'] ?? '0') === '1' && trim((string) ($cfg['backup_imap_host'] ?? '')) !== '') {
        $imapRes = backupImapAppendToFolder($cfg, $folder, $raw);
        $notes[] = 'IMAP: ' . $imapRes['msg'];
        if (!empty($imapRes['ok'])) {
            $okAny = true;
        }
    }

    return ['ok' => $okAny, 'msg' => implode(' · ', $notes)];
}

/* ============================================================================
 * FULL PIPELINE RUNNER (LOKAL + MIKROTIK doitwifi.backups + EMAIL + LOG + TG)
 * ============================================================================ */

function backupExecuteFull(string $source = 'manual', ?array $overrideOpts = null): array
{
    $pdo = backupEnsureSchema();
    $cfg = backupGetConfig($pdo);

    $doMt    = $overrideOpts['mikrotik'] ?? (($cfg['backup_mt_enabled'] ?? '1') === '1');
    $doEmail = $overrideOpts['email'] ?? (($cfg['backup_email_enabled'] ?? '0') === '1');
    $folder  = $cfg['backup_mt_folder'] ?: 'doitwifi.backups';

    // 1. Tangkap backup konfigurasi MikroTik (.txt) ke storage/mikrotik.sqlite sebelum mengemas arsip
    $mtTxtRes = ['ok' => false, 'msg' => 'Dilewati'];
    try {
        require_once __DIR__ . '/mikrotik_backup.php';
        mtBackupEnsureSchema();
        $mtTxtRes = mtBackupCaptureFromRouter($source, $cfg);
    } catch (Throwable $e) {
        $mtTxtRes = ['ok' => false, 'msg' => 'Export MikroTik TXT: ' . $e->getMessage()];
    }

    // 2. Kemas seluruh storage/*.sqlite (app.sqlite, order.sqlite, mikrotik.sqlite)
    $arc = backupCreateArchive('doitwifi-backup', $folder);
    backupPruneLocal((int) ($cfg['backup_retain_local'] ?? 14));

    $mtRes = ['ok' => false, 'msg' => 'Nonaktif'];
    if ($doMt) {
        $mtRes = backupUploadToMikrotik($arc['path'], $cfg);
    }

    $emRes = ['ok' => false, 'msg' => 'Nonaktif'];
    if ($doEmail) {
        $emRes = backupSendToEmail($arc['path'], $cfg, false);
    }

    // 3. Ikut upload storage/ (termasuk mikrotik.sqlite) ke GitHub Private Repo (1x sehari saat berubah)
    $ghRes = ['ok' => false, 'uploaded' => false, 'msg' => 'Nonaktif'];
    try {
        $syncLib = __DIR__ . '/storage_sync.php';
        if (is_file($syncLib)) {
            require_once $syncLib;
            $sCfg = storageSyncGetConfig($pdo);
            if (($sCfg['sync_enabled'] ?? '0') === '1' && ($sCfg['sync_gh_repo'] ?? '') !== '') {
                $ghRes = storageSyncRunIfChanged('daily_' . $source, $source === 'manual');
            }
        }
    } catch (Throwable $e) {
        $ghRes = ['ok' => false, 'uploaded' => false, 'msg' => $e->getMessage()];
    }

    $nowWib = date('Y-m-d H:i:s');
    $mtLogMsg = (string) ($mtRes['msg'] ?? '');
    if (!empty($mtTxtRes['ok'])) {
        $mtLogMsg = 'TXT→mikrotik.sqlite ✅' . ($mtLogMsg !== '' ? ' · ' . $mtLogMsg : '');
    }
    $stLog  = $pdo->prepare(
        'INSERT INTO backup_logs
            (trigger_source, filename, size_bytes, local_ok, mikrotik_ok, mikrotik_msg, email_ok, email_msg, created_at)
         VALUES
            (:src, :fn, :sz, 1, :mok, :mmsg, :eok, :emsg, :cat)'
    );
    $stLog->execute([
        ':src'  => $source,
        ':fn'   => $arc['filename'],
        ':sz'   => $arc['size'],
        ':mok'  => !empty($mtRes['ok']) ? 1 : 0,
        ':mmsg' => $mtLogMsg,
        ':eok'  => !empty($emRes['ok']) ? 1 : 0,
        ':emsg' => (string) ($emRes['msg'] ?? '') . (!empty($ghRes['uploaded']) ? ' · GitHub Private ✅' : ''),
        ':cat'  => $nowWib,
    ]);

    $updates = ['backup_last_run_at' => $nowWib];
    if (in_array($source, ['cron', 'auto_web', 'mikrotik_scheduler'], true)) {
        $updates['backup_last_auto_date'] = date('Y-m-d');
    }
    backupSaveSettings($updates, $pdo);

    // Opsional kirim ringkasan ke Telegram Admin
    if (($cfg['backup_tg_notify'] ?? '1') === '1') {
        try {
            $tgFile = backupRootDir() . '/shop/telegram.php';
            if (is_file($tgFile)) {
                require_once $tgFile;
                if (function_exists('shopTgSend')) {
                    $brand = function_exists('shopTgBrand') ? shopTgBrand() : 'DOiTWiFi';
                    $mtLine = $doMt
                        ? ((!empty($mtRes['ok']) ? '✅ ' : '❌ ') . htmlspecialchars((string) $mtRes['msg'], ENT_QUOTES, 'UTF-8'))
                        : '⏭️ Nonaktif';
                    $emLine = $doEmail
                        ? ((!empty($emRes['ok']) ? '✅ ' : '❌ ') . htmlspecialchars((string) $emRes['msg'], ENT_QUOTES, 'UTF-8'))
                        : '⏭️ Nonaktif';
                    $txtLine = !empty($mtTxtRes['ok'])
                        ? ('✅ ' . htmlspecialchars((string) ($mtTxtRes['filename'] ?? 'mikrotik.txt'), ENT_QUOTES, 'UTF-8'))
                        : ('⚠️ ' . htmlspecialchars((string) ($mtTxtRes['msg'] ?? '-'), ENT_QUOTES, 'UTF-8'));
                    $ghLine = !empty($ghRes['uploaded'])
                        ? '✅ Terunggah terenkripsi'
                        : (!empty($ghRes['reason']) ? ('ℹ️ ' . htmlspecialchars((string) $ghRes['reason'], ENT_QUOTES, 'UTF-8')) : '⏭️ Nonaktif');
                    $tgMsg = "💾 <b>BACKUP HARIAN (1×/HARI) — " . htmlspecialchars($brand, ENT_QUOTES, 'UTF-8') . "</b>\n"
                        . "━━━━━━━━━━━━━━━━━━━━\n"
                        . "📦 File: <code>" . htmlspecialchars($arc['filename'], ENT_QUOTES, 'UTF-8') . "</code> (" . backupFormatBytes($arc['size']) . ")\n"
                        . "📄 MikroTik TXT: {$txtLine}\n"
                        . "🛰️ MikroTik FTP: {$mtLine}\n"
                        . "📧 Email: {$emLine}\n"
                        . "🔒 GitHub Private: {$ghLine}\n"
                        . "⚙️ Pemicu: <b>" . htmlspecialchars(strtoupper($source), ENT_QUOTES, 'UTF-8') . "</b>\n"
                        . "🕒 Waktu: <code>{$nowWib} WIB</code>";
                    shopTgSend($tgMsg);
                }
            }
        } catch (Throwable) {
        }
    }

    return [
        'ok'           => true,
        'archive'      => $arc,
        'mikrotik_txt' => $mtTxtRes,
        'mikrotik'     => $mtRes,
        'email'        => $emRes,
        'github'       => $ghRes,
        'ran_at'       => $nowWib,
    ];
}

function backupListLogs(int $limit = 15, ?PDO $pdo = null): array
{
    $pdo = backupEnsureSchema($pdo);
    $st  = $pdo->prepare('SELECT * FROM backup_logs ORDER BY id DESC LIMIT :lim');
    $st->bindValue(':lim', max(1, min(100, $limit)), PDO::PARAM_INT);
    $st->execute();
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

/**
 * Jalankan backup harian otomatis jika sudah melewati jam jadwal (default 00:00 WIB)
 * dan hari ini belum pernah berjalan. Dilindungi lock file agar tidak jalan ganda.
 */
function backupRunScheduledIfDue(string $source = 'auto_web', bool $force = false): array
{
    $pdo = backupEnsureSchema();
    $cfg = backupGetConfig($pdo);

    if (!$force && ($cfg['backup_auto_enabled'] ?? '1') !== '1') {
        return ['ok' => true, 'ran' => false, 'reason' => 'disabled'];
    }

    $today   = date('Y-m-d');
    $sched   = (string) ($cfg['backup_schedule_time'] ?? '00:00');
    $nowHm   = date('H:i');
    $lastDay = (string) ($cfg['backup_last_auto_date'] ?? '');

    if (!$force) {
        if ($lastDay === $today) {
            return ['ok' => true, 'ran' => false, 'reason' => 'already_ran_today'];
        }
        if ($nowHm < $sched) {
            return ['ok' => true, 'ran' => false, 'reason' => 'before_schedule_time'];
        }
    }

    $lockFile = backupDir() . '/.auto-backup.lock';
    $fp       = @fopen($lockFile, 'c+');
    if (!$fp || !@flock($fp, LOCK_EX | LOCK_NB)) {
        if ($fp) {
            fclose($fp);
        }
        return ['ok' => true, 'ran' => false, 'reason' => 'locked'];
    }

    try {
        // Re-check setelah memperoleh lock
        $cfg2 = backupGetConfig($pdo);
        if (!$force && (string) ($cfg2['backup_last_auto_date'] ?? '') === $today) {
            return ['ok' => true, 'ran' => false, 'reason' => 'already_ran_today'];
        }
        $res = backupExecuteFull($source);
        return ['ok' => true, 'ran' => true, 'result' => $res];
    } finally {
        @flock($fp, LOCK_UN);
        @fclose($fp);
    }
}
