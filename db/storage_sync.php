<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/backup.php';

function storageSyncDefaults(): array
{
    return [
        'sync_enabled'        => '0',
        'sync_gh_repo'        => '',
        'sync_gh_branch'      => 'main',
        'sync_gh_token'       => '',
        'sync_gh_path'        => 'doitwifi.backups',
        'sync_encrypt'        => '1',
        'sync_enc_key'        => '',
        'sync_mt_on_change'   => '0',
        'sync_daily_only'     => '1',
        'sync_min_interval'   => '60',
        'sync_cron_key'       => '',
        'sync_owner_uid'      => '0',
        'sync_owner_user'     => '',
        'sync_last_hash'      => '',
        'sync_last_at'        => '',
        'sync_last_status'    => '',
        'sync_last_size'      => '0',
    ];
}

function storageSyncStateFile(): string
{
    return backupDir() . '/.sync-state.json';
}

function storageSyncReadStateFile(): array
{
    $f = storageSyncStateFile();
    if (!is_file($f)) {
        return [];
    }
    $j = json_decode((string) @file_get_contents($f), true);
    return is_array($j) ? $j : [];
}

function storageSyncWriteStateFile(array $state): void
{
    @file_put_contents(
        storageSyncStateFile(),
        (string) json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
    );
}

function storageSyncGetConfig(?PDO $pdo = null): array
{
    $pdo  = backupEnsureSchema($pdo);
    $cfg  = storageSyncDefaults();
    $rows = $pdo->query("SELECT \"key\" AS k, \"value\" AS v FROM app_settings WHERE \"key\" LIKE 'sync_%'")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $k = (string) ($r['k'] ?? '');
        if (array_key_exists($k, $cfg)) {
            $cfg[$k] = (string) ($r['v'] ?? '');
        }
    }

    $toSave = [];
    if (trim($cfg['sync_cron_key']) === '') {
        $cfg['sync_cron_key']    = bin2hex(random_bytes(16));
        $toSave['sync_cron_key'] = $cfg['sync_cron_key'];
    }
    if (trim($cfg['sync_enc_key']) === '') {
        $cfg['sync_enc_key']    = bin2hex(random_bytes(32));
        $toSave['sync_enc_key'] = $cfg['sync_enc_key'];
    }
    if ($toSave !== []) {
        backupSaveSettings($toSave, $pdo);
    }

    $cfg['sync_gh_path']   = backupSanitizeFolder($cfg['sync_gh_path'], 'doitwifi.backups');
    $cfg['sync_gh_branch'] = preg_replace('/[^A-Za-z0-9._\-\/]/', '', trim($cfg['sync_gh_branch'])) ?: 'main';
    $cfg['sync_gh_repo']   = storageSyncNormalizeRepo($cfg['sync_gh_repo']);

    // Sinkronkan state lokal (menghindari loop tulis ke app.sqlite yang memicu perubahan palsu)
    $st = storageSyncReadStateFile();
    foreach (['sync_last_hash', 'sync_last_at', 'sync_last_status', 'sync_last_size'] as $sk) {
        if (isset($st[$sk]) && (string) $st[$sk] !== '') {
            $cfg[$sk] = (string) $st[$sk];
        }
    }
    return $cfg;
}

function storageSyncNormalizeRepo(string $raw): string
{
    $s = trim($raw);
    $s = preg_replace('#^https?://github\.com/#i', '', $s) ?? $s;
    $s = preg_replace('#\.git$#i', '', $s) ?? $s;
    $s = trim($s, "/ \t\r\n");
    return preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $s) ? $s : '';
}

function storageSyncIsUploaderAllowed(array $cfg): bool
{
    if (session_status() !== PHP_SESSION_ACTIVE) {
        return false;
    }
    if (($_SESSION['role'] ?? '') !== 'admin') {
        return false;
    }
    if (function_exists('routerIsCurrentUserSuperAdmin') && !routerIsCurrentUserSuperAdmin()) {
        return false;
    }
    $ownerUid  = (int) ($cfg['sync_owner_uid'] ?? 0);
    $ownerUser = strtolower(trim((string) ($cfg['sync_owner_user'] ?? '')));
    $curUid    = (int) ($_SESSION['user_id'] ?? 0);
    $curUser   = strtolower(trim((string) ($_SESSION['username'] ?? '')));

    if ($ownerUid > 0 && $curUid > 0 && $ownerUid !== $curUid) {
        return false;
    }
    if ($ownerUser !== '' && $curUser !== '' && $ownerUser !== $curUser) {
        return false;
    }
    return true;
}

/* ============================================================================
 * ENKRIPSI PRIVAT AES-256-GCM (HANYA BISA DIBUKA PENGUPLOAD PEMILIK KUNCI)
 * ============================================================================ */

function storageSyncEncrypt(string $plainBinary, string $secretKey): string
{
    if (!function_exists('openssl_encrypt')) {
        throw new RuntimeException('Ekstensi OpenSSL PHP tidak aktif untuk enkripsi.');
    }
    $key = hash('sha256', $secretKey, true);
    $iv  = random_bytes(12);
    $tag = '';
    $ct  = openssl_encrypt($plainBinary, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'DOiTWiFi-Storage-v1', 16);
    if (!is_string($ct) || strlen($tag) !== 16) {
        throw new RuntimeException('Gagal mengenkripsi arsip storage.');
    }
    return 'DWENC1' . $iv . $tag . $ct;
}

function storageSyncDecrypt(string $blob, string $secretKey): string
{
    if (!function_exists('openssl_decrypt')) {
        throw new RuntimeException('Ekstensi OpenSSL PHP tidak aktif untuk dekripsi.');
    }
    if (strlen($blob) < 35 || !str_starts_with($blob, 'DWENC1')) {
        throw new RuntimeException('Format file terenkripsi tidak valid (header DWENC1 tidak cocok).');
    }
    $key = hash('sha256', $secretKey, true);
    $iv  = substr($blob, 6, 12);
    $tag = substr($blob, 18, 16);
    $ct  = substr($blob, 34);
    $pt  = openssl_decrypt($ct, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, 'DOiTWiFi-Storage-v1');
    if (!is_string($pt)) {
        throw new RuntimeException('Dekripsi gagal: Kunci Privat Pengupload tidak cocok atau file rusak.');
    }
    return $pt;
}

/* ============================================================================
 * DETEKSI PERUBAHAN HANYA ISI storage/ (TANPA MENYENTUH KODE APLIKASI)
 * ============================================================================ */

/**
 * Ambil daftar seluruh file data di dalam root storage/ (kecuali subfolder backups/ & file tersembunyi).
 */
function storageSyncScanFiles(): array
{
    $dir   = backupStorageDir();
    $files = [];
    if (!is_dir($dir)) {
        return $files;
    }
    foreach (scandir($dir) ?: [] as $name) {
        if ($name === '.' || $name === '..' || str_starts_with($name, '.')) {
            continue;
        }
        $full = $dir . '/' . $name;
        if (!is_file($full)) {
            continue;
        }
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        // Abaikan file pelindung web & wal/shm sementara (wal di-checkpoint saat snapshot)
        if (in_array($ext, ['php', 'htaccess', 'lock'], true) || str_ends_with($name, '-wal') || str_ends_with($name, '-shm')) {
            continue;
        }
        $walMtime = is_file($full . '-wal') ? (int) (@filemtime($full . '-wal') ?: 0) : 0;
        $walSize  = is_file($full . '-wal') ? (int) (@filesize($full . '-wal') ?: 0) : 0;
        $files[]  = [
            'name'      => $name,
            'path'      => $full,
            'ext'       => $ext,
            'size'      => (int) (@filesize($full) ?: 0),
            'mtime'     => (int) (@filemtime($full) ?: 0),
            'wal_size'  => $walSize,
            'wal_mtime' => $walMtime,
        ];
    }
    usort($files, static fn(array $a, array $b): int => strcmp($a['name'], $b['name']));
    return $files;
}

function storageSyncQuickMetaSig(array $files): string
{
    $parts = [];
    foreach ($files as $f) {
        $parts[] = $f['name'] . ':' . $f['size'] . ':' . $f['mtime'] . ':' . $f['wal_size'] . ':' . $f['wal_mtime'];
    }
    return hash('sha256', implode('|', $parts));
}

/**
 * Bangun paket biner ZIP khusus isi storage/ dan hitung SHA-256 isi sebenarnya.
 */
function storageSyncBuildPayload(string $folderInside = 'doitwifi.backups'): array
{
    $folderInside = backupSanitizeFolder($folderInside, 'doitwifi.backups');
    $files        = storageSyncScanFiles();
    if ($files === []) {
        throw new RuntimeException('Folder storage/ tidak memiliki file database untuk di-upload.');
    }

    $entries    = [];
    $hashCtx    = hash_init('sha256');
    $manifest   = [
        'app'        => 'DOiTWiFi-StorageSync',
        'folder'     => $folderInside,
        'created_at' => date('Y-m-d H:i:s') . ' WIB',
        'files'      => [],
    ];

    foreach ($files as $f) {
        $bin = in_array($f['ext'], ['sqlite', 'sqlite3', 'db'], true)
            ? backupSnapshotSqliteBinary($f['path'])
            : (string) @file_get_contents($f['path']);
        $sha = hash('sha256', $bin);
        hash_update($hashCtx, $f['name'] . ':' . $sha . "\n");
        $entries[$folderInside . '/' . $f['name']] = $bin;
        $manifest['files'][] = [
            'name'   => $f['name'],
            'size'   => strlen($bin),
            'sha256' => $sha,
        ];
    }

    $contentHash = hash_final($hashCtx);
    $manifest['content_sha256'] = $contentHash;
    $entries[$folderInside . '/manifest.json'] = (string) json_encode(
        $manifest,
        JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );

    $tmpZip = backupDir() . '/.sync-pkg-' . bin2hex(random_bytes(6)) . '.zip';
    $size   = backupBuildZip($tmpZip, $entries);
    $zipBin = (string) file_get_contents($tmpZip);
    @unlink($tmpZip);

    return [
        'hash'     => $contentHash,
        'meta_sig' => storageSyncQuickMetaSig($files),
        'zip_bin'  => $zipBin,
        'zip_size' => $size,
        'files'    => $manifest['files'],
    ];
}

/* ============================================================================
 * GITHUB PRIVATE REPOSITORY API CLIENT (WAJIB PRIVATE — TOLAK REPO PUBLIK)
 * ============================================================================ */

function storageSyncGhRequest(string $method, string $endpoint, string $token, ?array $body = null): array
{
    $url     = 'https://api.github.com' . $endpoint;
    $headers = [
        'Accept: application/vnd.github+json',
        'User-Agent: DOiTWiFi-PrivateSync/2.0',
        'X-GitHub-Api-Version: 2022-11-28',
    ];
    if ($token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
    }
    $payload = null;
    if ($body !== null) {
        $payload   = (string) json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $headers[] = 'Content-Type: application/json';
    }

    $resp = false;
    $code = 0;
    $err  = '';

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch !== false) {
            $opts = [
                CURLOPT_CUSTOMREQUEST  => strtoupper($method),
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT        => 45,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
            ];
            if ($payload !== null) {
                $opts[CURLOPT_POSTFIELDS] = $payload;
            }
            if (defined('CURL_IPRESOLVE_V4')) {
                $opts[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
            }
            curl_setopt_array($ch, $opts);
            $resp = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            $err  = curl_error($ch);
            curl_close($ch);
        }
    } else {
        $ctx = stream_context_create([
            'http' => [
                'method'        => strtoupper($method),
                'header'        => implode("\r\n", $headers) . "\r\n",
                'content'       => $payload ?? '',
                'timeout'       => 45,
                'ignore_errors' => true,
            ],
            'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
        ]);
        $resp = @file_get_contents($url, false, $ctx);
        if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', (string) $http_response_header[0], $m)) {
            $code = (int) $m[1];
        }
    }

    if ($resp === false) {
        return ['ok' => false, 'code' => 0, 'data' => null, 'msg' => 'Gagal terhubung ke GitHub API: ' . ($err ?: 'timeout')];
    }
    $decoded = json_decode((string) $resp, true);
    $ok      = ($code >= 200 && $code < 300);
    $msg     = is_array($decoded) && !empty($decoded['message']) ? (string) $decoded['message'] : ('HTTP ' . $code);
    return ['ok' => $ok, 'code' => $code, 'data' => is_array($decoded) ? $decoded : null, 'msg' => $msg];
}

/**
 * Pastikan repo benar-benar PRIVATE; jika belum ada dan $autoCreate = true, otomatis buat repo PRIVATE baru.
 */
function storageSyncEnsurePrivateRepo(array $cfg, bool $autoCreate = false): array
{
    $repo  = storageSyncNormalizeRepo((string) ($cfg['sync_gh_repo'] ?? ''));
    $token = trim((string) ($cfg['sync_gh_token'] ?? ''));

    if ($repo === '' || $token === '') {
        return ['ok' => false, 'msg' => 'Isi Nama Repository Private (owner/repo) dan GitHub Token (PAT) terlebih dahulu.'];
    }

    $chk = storageSyncGhRequest('GET', '/repos/' . $repo, $token);
    if ($chk['ok'] && is_array($chk['data'])) {
        if (empty($chk['data']['private'])) {
            return [
                'ok'  => false,
                'msg' => "DITOLAK DEMI KEAMANAN: Repository {$repo} berstatus PUBLIC! Ubah menjadi PRIVATE di GitHub agar database storage tersembunyi dari publik.",
            ];
        }
        return ['ok' => true, 'msg' => "Repository {$repo} terverifikasi PRIVATE 🔒 (tersembunyi dari publik)."];
    }

    if ($autoCreate && $chk['code'] === 404) {
        [, $repoName] = explode('/', $repo, 2);
        $cr = storageSyncGhRequest('POST', '/user/repos', $token, [
            'name'        => $repoName,
            'description' => 'DOiTWiFi Private Encrypted Storage Sync (Hidden from Public)',
            'private'     => true,
            'auto_init'   => true,
        ]);
        if ($cr['ok'] && !empty($cr['data']['private'])) {
            return ['ok' => true, 'msg' => "Repository PRIVATE {$repo} berhasil dibuat otomatis 🔒!"];
        }
        return ['ok' => false, 'msg' => 'Gagal membuat repo private otomatis: ' . $cr['msg']];
    }

    return ['ok' => false, 'msg' => "Repository {$repo} tidak dapat diakses ({$chk['msg']}). Pastikan PAT memiliki izin repo / Contents: Read & Write."];
}

function storageSyncPutGithubFile(array $cfg, string $remotePath, string $binaryContent, string $commitMsg): array
{
    $repo   = storageSyncNormalizeRepo((string) ($cfg['sync_gh_repo'] ?? ''));
    $branch = (string) ($cfg['sync_gh_branch'] ?? 'main');
    $token  = trim((string) ($cfg['sync_gh_token'] ?? ''));

    // Cek apakah file sudah ada untuk mengambil SHA lama (dibutuhkan GitHub API untuk update)
    $existingSha = null;
    $ep          = '/repos/' . $repo . '/contents/' . implode('/', array_map('rawurlencode', explode('/', ltrim($remotePath, '/'))));
    $get         = storageSyncGhRequest('GET', $ep . '?ref=' . rawurlencode($branch), $token);
    if ($get['ok'] && is_array($get['data']) && !empty($get['data']['sha'])) {
        $existingSha = (string) $get['data']['sha'];
    }

    $body = [
        'message' => $commitMsg,
        'content' => base64_encode($binaryContent),
        'branch'  => $branch,
    ];
    if ($existingSha !== null) {
        $body['sha'] = $existingSha;
    }

    $put = storageSyncGhRequest('PUT', $ep, $token, $body);
    if (!$put['ok']) {
        return ['ok' => false, 'msg' => 'Upload GitHub Private gagal: ' . $put['msg']];
    }
    return ['ok' => true, 'msg' => "Terunggah privat ke {$repo}/{$remotePath}"];
}

/**
 * Unduh & dekripsi arsip storage terbaru dari Private GitHub Repo (hanya untuk Super Admin pengupload).
 */
function storageSyncDownloadFromPrivateGithub(array $cfg): array
{
    $repo   = storageSyncNormalizeRepo((string) ($cfg['sync_gh_repo'] ?? ''));
    $branch = (string) ($cfg['sync_gh_branch'] ?? 'main');
    $token  = trim((string) ($cfg['sync_gh_token'] ?? ''));
    $folder = backupSanitizeFolder((string) ($cfg['sync_gh_path'] ?? 'doitwifi.backups'), 'doitwifi.backups');

    if ($repo === '' || $token === '') {
        throw new RuntimeException('Konfigurasi Private GitHub Repo / PAT belum lengkap.');
    }

    $isEnc  = ($cfg['sync_encrypt'] ?? '1') === '1';
    $fname  = $isEnc ? 'storage-latest.zip.dwenc' : 'storage-latest.zip';
    $remote = $folder . '/' . $fname;
    $ep     = '/repos/' . $repo . '/contents/' . implode('/', array_map('rawurlencode', explode('/', $remote))) . '?ref=' . rawurlencode($branch);

    $get = storageSyncGhRequest('GET', $ep, $token);
    if (!$get['ok'] || !is_array($get['data'])) {
        throw new RuntimeException('File sync privat belum tersedia di ' . $repo . '/' . $remote . ' (' . $get['msg'] . ')');
    }

    $rawB64 = str_replace(["\r", "\n", ' '], '', (string) ($get['data']['content'] ?? ''));
    $blob   = base64_decode($rawB64, true);
    if (!is_string($blob) || $blob === '') {
        // File > 1 MB di GitHub API memakai download_url dengan header Bearer token
        $dlUrl = (string) ($get['data']['download_url'] ?? '');
        if ($dlUrl === '' || !function_exists('curl_init')) {
            throw new RuntimeException('Gagal mengunduh isi file dari GitHub Private.');
        }
        $ch = curl_init($dlUrl);
        curl_setopt_array($ch, [
            CURLOPT_HTTPHEADER     => ['Authorization: Bearer ' . $token, 'User-Agent: DOiTWiFi-PrivateSync/2.0'],
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_TIMEOUT        => 45,
            CURLOPT_SSL_VERIFYPEER => false,
        ]);
        $blob = curl_exec($ch);
        curl_close($ch);
        if (!is_string($blob) || $blob === '') {
            throw new RuntimeException('Gagal mengambil blob file privat dari GitHub.');
        }
    }

    if (str_starts_with($blob, 'DWENC1')) {
        $zipBin = storageSyncDecrypt($blob, (string) ($cfg['sync_enc_key'] ?? ''));
    } else {
        $zipBin = $blob;
    }

    $tmp = backupDir() . '/.pull-' . bin2hex(random_bytes(6)) . '.zip';
    file_put_contents($tmp, $zipBin);
    return ['path' => $tmp, 'size' => strlen($zipBin), 'remote' => $remote];
}

/* ============================================================================
 * SERVER-SIDE AUTO-SYNC RUNNER (CEK PERUBAHAN -> UPLOAD PRIVAT OTOMATIS)
 * ============================================================================ */

function storageSyncRunIfChanged(string $source = 'server_cron', bool $force = false): array
{
    $cfg = storageSyncGetConfig();

    if (!$force && ($cfg['sync_enabled'] ?? '0') !== '1') {
        return ['ok' => true, 'changed' => false, 'uploaded' => false, 'reason' => 'disabled'];
    }

    $lockFile = backupDir() . '/.sync-storage.lock';
    $fp       = @fopen($lockFile, 'c+');
    if (!$fp || !@flock($fp, LOCK_EX | LOCK_NB)) {
        if ($fp) {
            fclose($fp);
        }
        return ['ok' => true, 'changed' => false, 'uploaded' => false, 'reason' => 'locked'];
    }

    try {
        $st          = storageSyncReadStateFile();
        $today       = date('Y-m-d');
        $lastSyncDay = (string) ($st['last_sync_date'] ?? '');

        // Backup/upload GitHub dibatasi cukup 1 kali per hari (kecuali klik manual/force)
        if (!$force && ($cfg['sync_daily_only'] ?? '1') === '1' && $lastSyncDay === $today) {
            return ['ok' => true, 'changed' => false, 'uploaded' => false, 'reason' => 'already_synced_today'];
        }

        $minInterval = max(15, (int) ($cfg['sync_min_interval'] ?? 60));
        $lastCheckTs = (int) ($st['last_check_ts'] ?? 0);

        if (!$force && (time() - $lastCheckTs) < $minInterval) {
            return ['ok' => true, 'changed' => false, 'uploaded' => false, 'reason' => 'cooldown'];
        }

        $files   = storageSyncScanFiles();
        $metaSig = storageSyncQuickMetaSig($files);
        $prevSig = (string) ($st['last_meta_sig'] ?? '');

        // Jalur super cepat: jika ukuran & mtime file storage sama persis, tidak perlu baca ulang DB
        if (!$force && $prevSig !== '' && $prevSig === $metaSig) {
            $st['last_check_ts'] = time();
            storageSyncWriteStateFile($st);
            return ['ok' => true, 'changed' => false, 'uploaded' => false, 'reason' => 'no_change_meta'];
        }

        $folder  = $cfg['sync_gh_path'] ?: 'doitwifi.backups';
        $payload = storageSyncBuildPayload($folder);
        $prevHash = (string) ($st['sync_last_hash'] ?? '');

        if (!$force && $prevHash !== '' && $prevHash === $payload['hash']) {
            $st['last_check_ts'] = time();
            $st['last_meta_sig'] = $payload['meta_sig'];
            storageSyncWriteStateFile($st);
            return ['ok' => true, 'changed' => false, 'uploaded' => false, 'reason' => 'no_change_hash'];
        }

        // Ada perubahan nyata pada storage/ -> enkripsi AES-256-GCM & upload ke target privat!
        $useEnc   = ($cfg['sync_encrypt'] ?? '1') === '1';
        $blob     = $useEnc
            ? storageSyncEncrypt($payload['zip_bin'], (string) ($cfg['sync_enc_key'] ?? ''))
            : $payload['zip_bin'];
        $ext      = $useEnc ? 'zip.dwenc' : 'zip';
        $results  = [];
        $anyOk    = false;

        // 1. Target Utama: Private GitHub Repository (Wajib Private!)
        if ($cfg['sync_gh_repo'] !== '' && trim($cfg['sync_gh_token']) !== '') {
            $priv = storageSyncEnsurePrivateRepo($cfg, false);
            if (!$priv['ok']) {
                $results['github'] = $priv;
            } else {
                $remotePath = $folder . '/storage-latest.' . $ext;
                $commitMsg  = 'Private storage sync [' . substr($payload['hash'], 0, 10) . '] ' . date('Y-m-d H:i:s') . ' WIB (' . $source . ')';
                $ghRes      = storageSyncPutGithubFile($cfg, $remotePath, $blob, $commitMsg);
                $results['github'] = $ghRes;
                if (!empty($ghRes['ok'])) {
                    $anyOk = true;
                }
            }
        }

        // 2. Target Tambahan: MikroTik folder doitwifi.backups/ saat berubah (opsional)
        if (($cfg['sync_mt_on_change'] ?? '0') === '1') {
            $tmpUpload = backupDir() . '/storage-sync-' . date('Ymd-His') . '.' . $ext;
            file_put_contents($tmpUpload, $blob);
            try {
                $mtCfg = backupGetConfig();
                $mtRes = backupUploadToMikrotik($tmpUpload, $mtCfg);
                $results['mikrotik'] = $mtRes;
                if (!empty($mtRes['ok'])) {
                    $anyOk = true;
                }
            } finally {
                @unlink($tmpUpload);
            }
        }

        if ($results === []) {
            return [
                'ok'       => false,
                'changed'  => true,
                'uploaded' => false,
                'message'  => 'Belum ada target upload privat yang dikonfigurasi (isi GitHub Private Repo + PAT atau aktifkan MikroTik).',
            ];
        }

        $nowWib = date('Y-m-d H:i:s');
        $summaryParts = [];
        foreach ($results as $k => $r) {
            $summaryParts[] = strtoupper($k) . ': ' . (!empty($r['ok']) ? '✅ ' : '❌ ') . ($r['msg'] ?? '');
        }
        $summaryText = implode(' | ', $summaryParts);

        $st['last_check_ts']    = time();
        $st['sync_last_at']     = $nowWib;
        $st['sync_last_status'] = $summaryText;
        $st['sync_last_size']   = (string) strlen($blob);
        if ($anyOk) {
            $st['sync_last_hash'] = $payload['hash'];
            $st['last_meta_sig']  = $payload['meta_sig'];
            $st['last_sync_date'] = date('Y-m-d');
        }
        storageSyncWriteStateFile($st);

        return [
            'ok'        => $anyOk,
            'changed'   => true,
            'uploaded'  => $anyOk,
            'encrypted' => $useEnc,
            'hash'      => substr($payload['hash'], 0, 12),
            'size'      => strlen($blob),
            'results'   => $results,
            'message'   => $summaryText,
            'time'      => $nowWib . ' WIB',
        ];
    } finally {
        @flock($fp, LOCK_UN);
        @fclose($fp);
    }
}
