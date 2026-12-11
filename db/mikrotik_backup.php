<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/db.php';

function mtBackupEnsureSchema(?PDO $pdo = null): PDO
{
    $pdo = $pdo ?? mikrotikBackupDb();
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('PRAGMA journal_mode = WAL');
    $pdo->exec("
        CREATE TABLE IF NOT EXISTS mikrotik_backups (
            id          INTEGER PRIMARY KEY AUTOINCREMENT,
            router_id   INTEGER NOT NULL DEFAULT 1,
            router_name TEXT NOT NULL DEFAULT '',
            router_host TEXT NOT NULL DEFAULT '',
            filename    TEXT NOT NULL DEFAULT '',
            format      TEXT NOT NULL DEFAULT 'txt',
            content     TEXT NOT NULL DEFAULT '',
            size_bytes  INTEGER NOT NULL DEFAULT 0,
            sha256      TEXT NOT NULL DEFAULT '',
            source      TEXT NOT NULL DEFAULT 'manual',
            notes       TEXT NOT NULL DEFAULT '',
            created_at  DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours')),
            updated_at  DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
        )
    ");
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_mtb_router_created ON mikrotik_backups(router_id, created_at DESC)');
    return $pdo;
}

/**
 * Ambil isi file teks dari MikroTik lewat FTP pasif murni PHP (tanpa ekstensi php_ftp).
 */
function mtBackupFtpFetchText(array $mt, string $remoteFile): ?string
{
    if (($mt['host'] ?? '') === '' || ($mt['user'] ?? '') === '') {
        return null;
    }
    if (!function_exists('backupFtpReadResp')) {
        require_once __DIR__ . '/backup.php';
    }

    $port = (int) ($mt['port'] ?? 21);
    $sock = @stream_socket_client("tcp://{$mt['host']}:{$port}", $en, $es, 8);
    if (!$sock) {
        return null;
    }
    stream_set_timeout($sock, 20);

    try {
        [$c] = backupFtpReadResp($sock);
        if ($c !== 220) {
            return null;
        }
        [$c] = backupFtpCmd($sock, 'USER ' . $mt['user']);
        if ($c === 331) {
            [$c] = backupFtpCmd($sock, 'PASS ' . $mt['pass']);
        }
        if ($c !== 230) {
            return null;
        }
        backupFtpCmd($sock, 'TYPE I');

        $candidates = [$remoteFile, 'flash/' . ltrim($remoteFile, '/')];
        $content    = null;
        foreach ($candidates as $path) {
            try {
                $dataSock = backupFtpOpenPasv($sock, (string) $mt['host']);
            } catch (Throwable) {
                continue;
            }
            [$rCode] = backupFtpCmd($sock, 'RETR ' . $path);
            if (!in_array($rCode, [125, 150], true)) {
                @fclose($dataSock);
                continue;
            }
            $buf = '';
            while (!feof($dataSock)) {
                $chunk = fread($dataSock, 16384);
                if ($chunk === false || $chunk === '') {
                    break;
                }
                $buf .= $chunk;
            }
            fclose($dataSock);
            backupFtpReadResp($sock);
            if ($buf !== '') {
                $content = $buf;
                // Hapus file export sementara dari MikroTik agar memori bersih
                backupFtpCmd($sock, 'DELE ' . $path);
                break;
            }
        }
        backupFtpCmd($sock, 'QUIT');
        fclose($sock);
        return $content;
    } catch (Throwable) {
        @fclose($sock);
        return null;
    }
}

/**
 * Fallback export teks konfigurasi MikroTik langsung lewat RouterOS API bila FTP tidak aktif.
 */
function mtBackupExportViaApi(string $routerName, string $routerHost): string
{
    if (!function_exists('api')) {
        throw new RuntimeException('RouterOS API tidak tersedia untuk mengambil backup teks.');
    }

    $sections = [
        '/system/identity'             => '/system/identity/print',
        '/ip/address'                  => '/ip/address/print',
        '/ip/route'                    => '/ip/route/print',
        '/ip/dns'                      => '/ip/dns/print',
        '/ip/pool'                     => '/ip/pool/print',
        '/ip/dhcp-server'              => '/ip/dhcp-server/print',
        '/ip/dhcp-server/network'      => '/ip/dhcp-server/network/print',
        '/ip/hotspot/profile'          => '/ip/hotspot/profile/print',
        '/ip/hotspot/user/profile'     => '/ip/hotspot/user/profile/print',
        '/ip/hotspot/user'             => '/ip/hotspot/user/print',
        '/ip/hotspot/ip-binding'       => '/ip/hotspot/ip-binding/print',
        '/ppp/profile'                 => '/ppp/profile/print',
        '/ppp/secret'                  => '/ppp/secret/print',
        '/queue/simple'                => '/queue/simple/print',
        '/ip/firewall/nat'             => '/ip/firewall/nat/print',
        '/ip/firewall/filter'          => '/ip/firewall/filter/print',
        '/ip/firewall/address-list'    => '/ip/firewall/address-list/print',
        '/system/scheduler'            => '/system/scheduler/print',
        '/system/script'               => '/system/script/print',
    ];

    $lines = [
        '# ============================================================',
        '# DOiTWiFi MikroTik Text Backup (RouterOS API Export)',
        '# Router : ' . $routerName . ' (' . $routerHost . ')',
        '# Waktu  : ' . date('Y-m-d H:i:s') . ' WIB',
        '# ============================================================',
        '',
    ];

    $anyData = false;
    foreach ($sections as $label => $cmd) {
        try {
            $rows = api($cmd);
            if (!is_array($rows) || $rows === []) {
                continue;
            }
            $anyData = true;
            $lines[] = $label;
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $pairs = [];
                foreach ($row as $k => $v) {
                    $ks = (string) $k;
                    if ($ks === '.id' || $ks === 'dynamic' || $ks === 'invalid' || $v === '') {
                        continue;
                    }
                    $vs = (string) $v;
                    if (preg_match('/[\s="]/', $vs)) {
                        $vs = '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $vs) . '"';
                    }
                    $pairs[] = $ks . '=' . $vs;
                }
                if ($pairs !== []) {
                    $lines[] = 'add ' . implode(' ', $pairs);
                }
            }
            $lines[] = '';
        } catch (Throwable) {
            // Lewati menu yang tidak tersedia pada model MikroTik tertentu
        }
    }

    if (!$anyData) {
        throw new RuntimeException('Router MikroTik tidak merespons atau konfigurasi kosong.');
    }

    return implode("\n", $lines);
}

/**
 * Jalankan backup konfigurasi MikroTik dalam bentuk teks (.txt) lalu simpan ke storage/mikrotik.sqlite.
 */
function mtBackupCaptureFromRouter(string $source = 'manual', ?array $backupCfg = null): array
{
    if (!function_exists('backupGetConfig')) {
        require_once __DIR__ . '/backup.php';
    }
    $cfg        = $backupCfg ?? backupGetConfig();
    $mtCreds    = backupResolveMikrotikCreds($cfg);
    $routerId   = defined('ROUTER_ID') && (int) ROUTER_ID > 0 ? (int) ROUTER_ID : 1;
    $routerName = (defined('ROUTER_NAME') && trim((string) ROUTER_NAME) !== '')
        ? trim((string) ROUTER_NAME)
        : ((defined('HOTSPOT_DNS') && trim((string) HOTSPOT_DNS) !== '') ? str_replace('@', '', trim((string) HOTSPOT_DNS)) : ('Router-' . $routerId));
    $routerHost = $mtCreds['host'] ?: (defined('ROUTER_HOST') ? trim((string) ROUTER_HOST) : '');
    $slug       = strtolower(trim(preg_replace('/[^A-Za-z0-9]+/', '-', $routerName) ?? '', '-')) ?: ('router-' . $routerId);

    $content = null;
    $method  = '';

    // Metode 1: Export RSC penuh lewat RouterOS API (/export file=...) lalu unduh via FTP sebagai .txt
    if (function_exists('api') && $mtCreds['host'] !== '' && $mtCreds['user'] !== '') {
        $tmpName = 'doitwifi_exp_' . date('His');
        try {
            try {
                api('/export', ['=file=' . $tmpName, '=show-sensitive=']);
            } catch (Throwable) {
                api('/export', ['=file=' . $tmpName]);
            }
            usleep(1200000); // tunggu MikroTik selesai menulis file .rsc
            $fetched = mtBackupFtpFetchText($mtCreds, $tmpName . '.rsc');
            if (is_string($fetched) && trim($fetched) !== '') {
                $content = $fetched;
                $method  = 'MikroTik /export (.rsc → .txt via FTP)';
            }
        } catch (Throwable) {
            // Lanjut ke Metode 2 (API murni)
        }
    }

    // Metode 2: Fallback export teks langsung lewat RouterOS API (tidak butuh FTP)
    if ($content === null || trim($content) === '') {
        $content = mtBackupExportViaApi($routerName, $routerHost);
        $method  = 'RouterOS API Text Export (.txt)';
    }

    $filename = 'mikrotik-' . $slug . '-' . date('Ymd-His') . '.txt';
    $saved    = mtBackupSaveRecord([
        'router_id'   => $routerId,
        'router_name' => $routerName,
        'router_host' => $routerHost,
        'filename'    => $filename,
        'content'     => $content,
        'source'      => $source,
        'notes'       => $method,
    ]);

    mtBackupPrune(max(7, (int) ($cfg['backup_retain_local'] ?? 14)));

    return [
        'ok'       => true,
        'id'       => $saved['id'],
        'filename' => $filename,
        'size'     => $saved['size_bytes'],
        'method'   => $method,
        'msg'      => "Backup MikroTik tersimpan ke mikrotik.sqlite: {$filename} (" . backupFormatBytes($saved['size_bytes']) . " · {$method})",
    ];
}

function mtBackupSaveRecord(array $in): array
{
    $pdo     = mtBackupEnsureSchema();
    $content = (string) ($in['content'] ?? '');
    $size    = strlen($content);
    $sha     = hash('sha256', $content);
    $nowWib  = date('Y-m-d H:i:s');
    $fname   = preg_replace('/[^A-Za-z0-9._\-]/', '_', basename((string) ($in['filename'] ?? ''))) ?: ('mikrotik-' . date('Ymd-His') . '.txt');
    if (!preg_match('/\.(txt|rsc)$/i', $fname)) {
        $fname .= '.txt';
    }

    $st = $pdo->prepare(
        'INSERT INTO mikrotik_backups
            (router_id, router_name, router_host, filename, format, content, size_bytes, sha256, source, notes, created_at, updated_at)
         VALUES
            (:rid, :rname, :rhost, :fn, :fmt, :cnt, :sz, :sha, :src, :notes, :cat, :uat)'
    );
    $st->execute([
        ':rid'   => (int) ($in['router_id'] ?? 1),
        ':rname' => (string) ($in['router_name'] ?? 'MikroTik'),
        ':rhost' => (string) ($in['router_host'] ?? ''),
        ':fn'    => $fname,
        ':fmt'   => strtolower(pathinfo($fname, PATHINFO_EXTENSION)) ?: 'txt',
        ':cnt'   => $content,
        ':sz'    => $size,
        ':sha'   => $sha,
        ':src'   => (string) ($in['source'] ?? 'manual'),
        ':notes' => (string) ($in['notes'] ?? ''),
        ':cat'   => $nowWib,
        ':uat'   => $nowWib,
    ]);

    return [
        'id'         => (int) $pdo->lastInsertId(),
        'filename'   => $fname,
        'size_bytes' => $size,
        'sha256'     => $sha,
        'created_at' => $nowWib,
    ];
}

function mtBackupUpdateContent(int $id, string $filename, string $content, string $notes = ''): bool
{
    $pdo   = mtBackupEnsureSchema();
    $fname = preg_replace('/[^A-Za-z0-9._\-]/', '_', basename($filename)) ?: ('mikrotik-' . $id . '.txt');
    if (!preg_match('/\.(txt|rsc)$/i', $fname)) {
        $fname .= '.txt';
    }
    $st = $pdo->prepare(
        'UPDATE mikrotik_backups
         SET filename = :fn, content = :cnt, size_bytes = :sz, sha256 = :sha, notes = :notes, updated_at = :uat
         WHERE id = :id'
    );
    $st->execute([
        ':fn'    => $fname,
        ':cnt'   => $content,
        ':sz'    => strlen($content),
        ':sha'   => hash('sha256', $content),
        ':notes' => $notes,
        ':uat'   => date('Y-m-d H:i:s'),
        ':id'    => $id,
    ]);
    return $st->rowCount() > 0;
}

function mtBackupList(int $limit = 20): array
{
    $pdo = mtBackupEnsureSchema();
    $st  = $pdo->prepare(
        'SELECT id, router_id, router_name, router_host, filename, format, size_bytes, sha256, source, notes, created_at, updated_at
         FROM mikrotik_backups
         ORDER BY id DESC
         LIMIT :lim'
    );
    $st->bindValue(':lim', max(1, min(100, $limit)), PDO::PARAM_INT);
    $st->execute();
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function mtBackupFindById(int $id): ?array
{
    $pdo = mtBackupEnsureSchema();
    $st  = $pdo->prepare('SELECT * FROM mikrotik_backups WHERE id = :id LIMIT 1');
    $st->execute([':id' => $id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return is_array($row) ? $row : null;
}

function mtBackupDelete(int $id): bool
{
    $pdo = mtBackupEnsureSchema();
    $st  = $pdo->prepare('DELETE FROM mikrotik_backups WHERE id = :id');
    $st->execute([':id' => $id]);
    return $st->rowCount() > 0;
}

function mtBackupPrune(int $keep = 14): void
{
    $keep = max(3, min(180, $keep));
    $pdo  = mtBackupEnsureSchema();
    $ids  = $pdo->query('SELECT id FROM mikrotik_backups ORDER BY id DESC')->fetchAll(PDO::FETCH_COLUMN) ?: [];
    if (count($ids) <= $keep) {
        return;
    }
    $delIds = array_map('intval', array_slice($ids, $keep));
    if ($delIds !== []) {
        $pdo->exec('DELETE FROM mikrotik_backups WHERE id IN (' . implode(',', $delIds) . ')');
    }
}
