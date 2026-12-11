<?php
/**
 * ==========================================================================
 * update.php — Pembaruan Sistem Otomatis dari GitHub (Gaya App Pro + Auto-Check)
 * Path       : simple/app/admin/dashboard/update.php (Route: /simple/admin/update)
 * Default    : https://github.com/Pnote79/DOTWiFi-Mult.git
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';
require_once __DIR__ . '/../../../../db/db.php';
require_once __DIR__ . '/../../../../db/routers.php';

session_ensure();

if (($_SESSION['role'] ?? '') !== 'admin') {
    if (!empty($_GET['ajax']) || !empty($_POST['ajax'])) {
        http_response_code(401);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'message' => 'Akses ditolak.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    header('Location: ' . URL_LOGIN);
    exit;
}

if (!routerIsCurrentUserSuperAdmin()) {
    if (!empty($_GET['ajax']) || !empty($_POST['ajax'])) {
        http_response_code(403);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode(['ok' => false, 'message' => 'Hanya Super Admin yang dapat mengelola pembaruan sistem.'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    header('Location: ' . URL_HOME);
    exit;
}

if (empty($_SESSION['gh_upd_csrf'])) {
    $_SESSION['gh_upd_csrf'] = bin2hex(random_bytes(24));
}
$csrfToken = (string) $_SESSION['gh_upd_csrf'];

const GH_DEFAULT_REPO      = 'https://github.com/Pnote79/DOTWiFi-Mult.git';
const GH_LEGACY_REPOS      = [
    'https://github.com/Pnote79/DOTWiFi.git',
    'https://github.com/Pnote79/DOTWiFi',
    'Pnote79/DOTWiFi',
];
const GH_AUTO_CHECK_TTL    = 60; // 60 detik (cek cepat Atom SHA, 0 kuota API)

$projectRoot = realpath(dirname(__DIR__, 4)) ?: dirname(__DIR__, 4);
$backupBase  = $projectRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'backups';

/* ==========================================================================
 * HELPER KONFIGURASI, FILTER FILE & KEAMANAN
 * ========================================================================== */
function updEsc(mixed $v): string
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function updNormalizeVer(string $raw): string
{
    $v = ltrim(trim($raw), 'vV');
    if (preg_match('/^(\d+\.\d+\.\d+(?:-[A-Za-z0-9.]+)?)$/', $v, $m)) {
        return 'v' . $m[1];
    }
    return '';
}

function updExtractVersionFromCode(string $phpSrc, string $fallbackMsg = ''): string
{
    if ($phpSrc !== '' && preg_match("/'version'\s*=>\s*'([^']+)'/", $phpSrc, $m)) {
        $v = updNormalizeVer($m[1]);
        if ($v !== '') {
            return $v;
        }
    }
    if ($fallbackMsg !== '' && preg_match('/\bv?(\d+\.\d+\.\d+(?:-[A-Za-z0-9.]+)?)\b/i', $fallbackMsg, $m)) {
        return 'v' . $m[1];
    }
    return '';
}

function updReadLocalVersion(string $projectRoot): array
{
    $verFile = $projectRoot . DIRECTORY_SEPARATOR . 'config' . DIRECTORY_SEPARATOR . 'version.php';
    $info    = ['version' => '2.4.0', 'tag' => 'v2.4.0', 'codename' => 'Pro Edition', 'released_at' => '', 'changelog' => ''];
    if (is_file($verFile)) {
        $loaded = @include $verFile;
        if (is_array($loaded) && !empty($loaded['version'])) {
            $tag = updNormalizeVer((string) $loaded['version']);
            $info['version']     = ltrim($tag ?: '2.4.0', 'v');
            $info['tag']         = $tag ?: 'v2.4.0';
            $info['codename']    = (string) ($loaded['codename'] ?? 'Pro Edition');
            $info['released_at'] = (string) ($loaded['released_at'] ?? '');
            $info['changelog']   = (string) ($loaded['changelog'] ?? '');
        }
    }
    return $info;
}

function updJsonOut(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

function updSettingsSchema(PDO $pdo): array
{
    $cols = [];
    try {
        foreach ($pdo->query('PRAGMA table_info(app_settings)')->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cols[(string) ($c['name'] ?? '')] = true;
        }
    } catch (Throwable) {
        $cols = [];
    }
    if (empty($cols)) {
        $pdo->exec("CREATE TABLE IF NOT EXISTS app_settings (\"key\" TEXT PRIMARY KEY, \"value\" TEXT NOT NULL DEFAULT '', updated_at DATETIME DEFAULT (datetime('now', '+7 hours')))");
        return ['k' => 'key', 'v' => 'value', 'ts' => true];
    }
    return [
        'k'  => isset($cols['key']) ? 'key' : (isset($cols['skey']) ? 'skey' : 'key'),
        'v'  => isset($cols['value']) ? 'value' : (isset($cols['sval']) ? 'sval' : 'value'),
        'ts' => isset($cols['updated_at']),
    ];
}

function updLoadConfig(): array
{
    $cfg = [
        'gh_repo_url'      => GH_DEFAULT_REPO,
        'gh_branch'        => '',
        'gh_token'         => '',
        'gh_last_sha'      => '',
        'gh_last_msg'      => '',
        'gh_last_updated'  => '',
        'gh_last_file_cnt' => '0',
        'gh_auto_ts'       => '0',
        'gh_auto_cnt'      => '0',
        'gh_auto_sha'      => '',
        'gh_auto_ver'      => '',
        'gh_auto_msg'      => '',
        'gh_auto_date'     => '',
        'gh_auto_branch'   => '',
    ];
    try {
        $pdo  = db();
        $sch  = updSettingsSchema($pdo);
        $kC   = '"' . $sch['k'] . '"';
        $vC   = '"' . $sch['v'] . '"';
        $rows = $pdo->query("SELECT {$kC} AS k, {$vC} AS v FROM app_settings WHERE {$kC} LIKE 'gh_%'")->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $k = (string) ($r['k'] ?? '');
            if (array_key_exists($k, $cfg)) {
                $cfg[$k] = trim((string) ($r['v'] ?? ''));
            }
        }
    } catch (Throwable $e) {
        error_log('updLoadConfig: ' . $e->getMessage());
    }
    $normRepo = strtolower(rtrim($cfg['gh_repo_url'], '/'));
    $legacyLower = array_map('strtolower', GH_LEGACY_REPOS);
    if ($normRepo === '' || in_array($normRepo, $legacyLower, true)) {
        $wasLegacy = ($normRepo !== '');
        $cfg['gh_repo_url'] = GH_DEFAULT_REPO;
        if ($wasLegacy) {
            try {
                updSaveConfig([
                    'gh_repo_url'  => GH_DEFAULT_REPO,
                    'gh_auto_ts'   => '0',
                    'gh_auto_sha'  => '',
                    'gh_auto_ver'  => '',
                    'gh_auto_cnt'  => '0',
                ]);
                $cfg['gh_auto_ts']  = '0';
                $cfg['gh_auto_sha'] = '';
                $cfg['gh_auto_ver'] = '';
                $cfg['gh_auto_cnt'] = '0';
            } catch (Throwable) {
                // abaikan
            }
        }
    }
    return $cfg;
}

function updSaveConfig(array $pairs): void
{
    $pdo = db();
    $sch = updSettingsSchema($pdo);
    $kC  = '"' . $sch['k'] . '"';
    $vC  = '"' . $sch['v'] . '"';
    $upd = $pdo->prepare(
        $sch['ts']
            ? "UPDATE app_settings SET {$vC} = :v, updated_at = datetime('now', '+7 hours') WHERE {$kC} = :k"
            : "UPDATE app_settings SET {$vC} = :v WHERE {$kC} = :k"
    );
    $ins = $pdo->prepare(
        $sch['ts']
            ? "INSERT INTO app_settings ({$kC}, {$vC}, updated_at) VALUES (:k, :v, datetime('now', '+7 hours'))"
            : "INSERT INTO app_settings ({$kC}, {$vC}) VALUES (:k, :v)"
    );
    foreach ($pairs as $k => $v) {
        $upd->execute([':k' => (string) $k, ':v' => (string) $v]);
        if ($upd->rowCount() === 0) {
            $ins->execute([':k' => (string) $k, ':v' => (string) $v]);
        }
    }
}

function updParseGitHubRepo(string $url): array
{
    $url = trim($url);
    if (preg_match('#github\.com[:/]+([A-Za-z0-9_.\-]+)/([A-Za-z0-9_.\-]+?)(?:\.git)?/?$#i', $url, $m)) {
        return ['owner' => $m[1], 'repo' => $m[2]];
    }
    if (preg_match('#^([A-Za-z0-9_.\-]+)/([A-Za-z0-9_.\-]+?)(?:\.git)?$#', $url, $m)) {
        return ['owner' => $m[1], 'repo' => $m[2]];
    }
    throw new InvalidArgumentException('URL repository GitHub tidak valid. Contoh: https://github.com/Pnote79/DOTWiFi-Mult.git');
}

function updCleanRelPath(string $rel): ?string
{
    $rel = str_replace('\\', '/', trim($rel));
    $rel = ltrim($rel, '/');
    if ($rel === '' || str_contains($rel, "\0")) {
        return null;
    }
    $parts = explode('/', $rel);
    foreach ($parts as $p) {
        if ($p === '' || $p === '.' || $p === '..') {
            return null;
        }
    }
    return implode('/', $parts);
}

/**
 * File sensitif lokal yang DILINDUNGI (tidak pernah ditimpa saat update).
 */
function updIsProtectedPath(string $relPath): bool
{
    $low = strtolower($relPath);
    if (
        str_starts_with($low, 'storage/')
        || str_starts_with($low, 'uploads/')
        || str_starts_with($low, '.git/')
        || str_starts_with($low, 'backups/')
        || str_starts_with($low, 'assets/media/')
        || str_starts_with($low, 'assets/uploads/')
        || str_starts_with($low, '.well-known/')
        || str_contains($low, 'coffee_check')
        || $low === '.env'
        || $low === '.user.ini'
        || $low === 'php.ini'
        || $low === 'error_log'
        || $low === 'config/local.php'
        || $low === 'storage'
        || $low === 'uploads'
    ) {
        return true;
    }
    if (preg_match('/\.(sqlite|sqlite3|db|db-wal|db-shm|log|bak|old|orig)$/i', $low)) {
        return true;
    }
    return false;
}

/**
 * File non-esensial / dokumentasi / developer yang DISEMBUNYIKAN seperti App Pro
 * agar tampilan update tetap bersih dan tidak menampilkan file internal/dev.
 */
function updIsHiddenRepoPath(string $relPath): bool
{
    $low  = strtolower($relPath);
    $base = basename($low);
    $segs = explode('/', $low);

    // Sembunyikan dotfile & dotfolder (.github, .vscode, .gitignore, .DS_Store, dll) KECUALI .htaccess
    foreach ($segs as $seg) {
        if (str_starts_with($seg, '.') && $seg !== '.htaccess') {
            return true;
        }
    }

    // Folder dokumentasi / test / screenshot / dev
    $hiddenDirs = ['docs', 'doc', 'tests', 'test', 'screenshots', 'screenshot', 'examples', 'example', 'node_modules'];
    if (in_array($segs[0], $hiddenDirs, true)) {
        return true;
    }

    // File dokumentasi & dev config
    $hiddenFiles = [
        'readme', 'readme.md', 'changelog', 'changelog.md', 'license', 'license.md', 'license.txt',
        'copying', 'composer.json', 'composer.lock', 'package.json', 'package-lock.json',
        'phpunit.xml', 'phpunit.xml.dist', 'dockerfile', 'docker-compose.yml', 'docker-compose.yaml',
        'makefile', 'thumbs.db', 'desktop.ini', 'upload-github.bat',
    ];
    if (in_array($base, $hiddenFiles, true)) {
        return true;
    }

    if (preg_match('/\.(md|markdown|txt|example|sample|yml|yaml|sql|sh|bat|ps1|map)$/i', $base)) {
        return true;
    }

    return false;
}

function updModuleCategory(string $relPath): string
{
    $low = strtolower($relPath);
    if (str_starts_with($low, 'simple/app/teknisi/') || str_starts_with($low, 'simple/app/admin/map/') || str_starts_with($low, 'simple/app/admin/teknisi/') || str_contains($low, 'netmap')) {
        return '🗺️ Teknisi & Peta ODP';
    }
    if (str_starts_with($low, 'simple/app/seller/') || str_contains($low, 'seller-dashboard')) {
        return '🛒 App Seller';
    }
    if (str_starts_with($low, 'simple/app/admin/income/') || str_contains($low, 'invoice')) {
        return '🧾 Invoice, Kwitansi & Income';
    }
    if (str_starts_with($low, 'simple/app/admin/')) {
        return '⚙️ Panel Admin';
    }
    if (str_starts_with($low, 'hotspot/')) {
        return '📶 Template Hotspot';
    }
    if (str_starts_with($low, 'tagihan/') || str_starts_with($low, 'views/') || $low === 'index.html' || $low === 'error.html' || $low === 'error.php' || $low === 'index.php') {
        return '🌐 Portal Tagihan & Isolir';
    }
    if (str_starts_with($low, 'shop/') || $low === 'hotspot.php') {
        return '💳 Payment QRIS & API';
    }
    if (str_starts_with($low, 'assets/')) {
        return '🎨 Tampilan & Aset';
    }
    if (str_starts_with($low, 'db/') || str_starts_with($low, 'config/') || str_starts_with($low, 'simple/includes/') || str_starts_with($low, 'simple/partials/')) {
        return '🧩 Sistem Core & Database';
    }
    return '📦 Modul Lainnya';
}

function updLocalMatchesGitSha(string $absPath, string $gitSha): bool
{
    if (!is_file($absPath)) {
        return false;
    }
    $raw = @file_get_contents($absPath);
    if ($raw === false) {
        return false;
    }
    $shaRaw = sha1('blob ' . strlen($raw) . "\0" . $raw);
    if (hash_equals($gitSha, $shaRaw)) {
        return true;
    }
    if (str_contains($raw, "\r\n")) {
        $lf    = str_replace("\r\n", "\n", $raw);
        $shaLf = sha1('blob ' . strlen($lf) . "\0" . $lf);
        if (hash_equals($gitSha, $shaLf)) {
            return true;
        }
    }
    return false;
}

function updHttpGet(string $url, string $token = '', bool $isJsonApi = true, int $timeout = 30): array
{
    $headers = ['User-Agent: DOiTWiFi-Updater/2.0'];
    if ($isJsonApi) {
        $headers[] = 'Accept: application/vnd.github+json';
        $headers[] = 'X-GitHub-Api-Version: 2022-11-28';
    }
    if ($token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
    }

    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT        => $timeout,
            CURLOPT_HTTPHEADER     => $headers,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $body = curl_exec($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        curl_close($ch);
        if ($body === false) {
            return ['code' => 0, 'body' => '', 'error' => $err ?: 'Gagal terhubung ke GitHub.'];
        }
        return ['code' => $code, 'body' => (string) $body, 'error' => ''];
    }

    $ctx = stream_context_create([
        'http' => [
            'method'        => 'GET',
            'header'        => implode("\r\n", $headers) . "\r\n",
            'timeout'       => $timeout,
            'ignore_errors' => true,
        ],
    ]);
    $body = @file_get_contents($url, false, $ctx);
    $code = 0;
    if (isset($http_response_header[0]) && preg_match('/\s(\d{3})\s/', (string) $http_response_header[0], $m)) {
        $code = (int) $m[1];
    }
    if ($body === false) {
        return ['code' => 0, 'body' => '', 'error' => 'Tidak dapat membuka koneksi HTTPS ke GitHub.'];
    }
    return ['code' => $code, 'body' => (string) $body, 'error' => ''];
}

function updGhJson(string $url, string $token = ''): array
{
    $res = updHttpGet($url, $token, true, 22);
    if ($res['code'] === 0) {
        throw new RuntimeException($res['error'] ?: 'Koneksi ke GitHub gagal.');
    }
    $data = json_decode($res['body'], true);
    if ($res['code'] >= 400 || !is_array($data)) {
        $msg = is_array($data) ? (string) ($data['message'] ?? '') : '';
        if ($res['code'] === 404) {
            $hint = preg_replace('#^https?://api\.github\.com/repos/#i', '', $url) ?? $url;
            throw new RuntimeException('Repository atau branch "' . $hint . '" tidak ditemukan di GitHub (404). Jika repository sudah Publik, kosongkan GitHub Token (PAT) lama dan kosongkan kolom Branch (otomatis main).');
        }
        if ($res['code'] === 403 && str_contains(strtolower($msg), 'rate limit')) {
            throw new RuntimeException('Batas request GitHub API tercapai. Masukkan GitHub Token (PAT) di Pengaturan Repository agar lancar.');
        }
        throw new RuntimeException('GitHub API error (' . $res['code'] . '): ' . ($msg !== '' ? $msg : 'Respons tidak valid.'));
    }
    return $data;
}

function updFormatWibIso(string $iso): string
{
    $ts = strtotime($iso);
    return $ts === false ? $iso : date('d M Y H:i', $ts) . ' WIB';
}

function updContentMatchesLocal(string $absPath, string $remoteRaw): bool
{
    if (!is_file($absPath)) {
        return false;
    }
    $localRaw = @file_get_contents($absPath);
    if ($localRaw === false) {
        return false;
    }
    if ($localRaw === $remoteRaw) {
        return true;
    }
    // Abaikan perbedaan line-ending CRLF vs LF
    return str_replace("\r\n", "\n", $localRaw) === str_replace("\r\n", "\n", $remoteRaw);
}

/**
 * Ambil daftar commit terbaru lewat feed Atom publik GitHub (BEBAS batas 60 req/jam API!).
 *
 * @return array{branch:string, commits:array<int, array<string,string>>}
 */
function updFetchAtomCommits(string $owner, string $repo, string $preferredBranch = ''): array
{
    $candidates = [];
    if ($preferredBranch !== '') {
        $candidates[] = $preferredBranch;
    }
    foreach (['main', 'master'] as $defBr) {
        if (!in_array($defBr, $candidates, true)) {
            $candidates[] = $defBr;
        }
    }
    $xmlBody    = '';
    $branch     = '';

    foreach ($candidates as $br) {
        $url = 'https://github.com/' . rawurlencode($owner) . '/' . rawurlencode($repo)
             . '/commits/' . rawurlencode($br) . '.atom';
        $res = updHttpGet($url, '', false, 20);
        if ($res['code'] >= 200 && $res['code'] < 300 && str_contains($res['body'], '<entry>')) {
            $xmlBody = $res['body'];
            $branch  = $br;
            break;
        }
    }

    if ($xmlBody === '' || $branch === '') {
        throw new RuntimeException('Gagal membaca commit repository publik GitHub. Jika repository bersifat Private, masukkan GitHub Token (PAT).');
    }

    $commits = [];
    if (preg_match_all('#<entry>(.*?)</entry>#s', $xmlBody, $entries)) {
        foreach (array_slice($entries[1], 0, 5) as $entry) {
            $sha = '';
            if (preg_match('#Commit/([0-9a-f]{7,40})#i', $entry, $m)) {
                $sha = $m[1];
            }
            $title = '';
            if (preg_match('#<title[^>]*>(.*?)</title>#s', $entry, $m)) {
                $title = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                $title = trim(strtok($title, "\n") ?: $title);
            }
            $updated = '';
            if (preg_match('#<updated>(.*?)</updated>#s', $entry, $m)) {
                $updated = trim($m[1]);
            }
            $author = '-';
            if (preg_match('#<author>.*?<name>(.*?)</name>.*?</author>#s', $entry, $m)) {
                $author = trim(html_entity_decode(strip_tags($m[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?: '-';
            }
            $href = '';
            if (preg_match('#<link[^>]+href="([^"]+)"#i', $entry, $m)) {
                $href = html_entity_decode($m[1], ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
            if ($sha !== '') {
                $commits[] = [
                    'sha_full' => $sha,
                    'sha'      => substr($sha, 0, 7),
                    'message'  => $title !== '' ? $title : 'Update repository',
                    'author'   => $author,
                    'date'     => updFormatWibIso($updated),
                    'url'      => $href,
                ];
            }
        }
    }

    if (empty($commits)) {
        throw new RuntimeException("Branch \"{$branch}\" belum memiliki commit yang terbaca.");
    }

    return ['branch' => $branch, 'commits' => $commits];
}

/**
 * Membaca seluruh file dari arsip ZIP: menggunakan ZipArchive bila tersedia,
 * atau parser ZIP Central-Directory pure-PHP (hanya butuh zlib/gzinflate) bila ekstensi php-zip tidak aktif.
 *
 * @param callable(string, string):void $onEntry menerima ($entryName, $rawBytes)
 */
function updIterateZipEntries(string $zipPath, callable $onEntry): void
{
    if (class_exists('ZipArchive')) {
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            throw new RuntimeException('Arsip ZIP pembaruan gagal dibuka (ZipArchive).');
        }
        try {
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entryName = str_replace('\\', '/', (string) $zip->getNameIndex($i));
                if ($entryName === '' || str_ends_with($entryName, '/')) {
                    continue;
                }
                $raw = $zip->getFromIndex($i);
                if ($raw === false) {
                    continue;
                }
                $onEntry($entryName, $raw);
            }
        } finally {
            $zip->close();
        }
        return;
    }

    $bin = @file_get_contents($zipPath);
    if ($bin === false || strlen($bin) < 22) {
        throw new RuntimeException('Arsip ZIP pembaruan tidak dapat dibaca.');
    }

    // Cari End of Central Directory (PK\x05\x06) dari akhir file
    $binLen   = strlen($bin);
    $searchAt = max(0, $binLen - 65557);
    $eocdPos  = strrpos(substr($bin, $searchAt), "\x50\x4b\x05\x06");
    if ($eocdPos === false) {
        throw new RuntimeException('Format arsip ZIP tidak valid (EOCD tidak ditemukan).');
    }
    $eocdPos += $searchAt;

    $eocd = unpack('vtotal/VcdSize/VcdOffset', substr($bin, $eocdPos + 10, 10));
    if (!is_array($eocd)) {
        throw new RuntimeException('Header arsip ZIP rusak.');
    }

    $pos   = (int) $eocd['cdOffset'];
    $cdEnd = $pos + (int) $eocd['cdSize'];

    while ($pos + 46 <= $cdEnd && $pos + 46 <= $binLen) {
        if (substr($bin, $pos, 4) !== "\x50\x4b\x01\x02") {
            break;
        }
        $hdr = unpack(
            'vmethod/x8/VcompSize/VuncompSize/vnameLen/vextraLen/vcommentLen/x8/VlocalOffset',
            substr($bin, $pos + 10, 36)
        );
        if (!is_array($hdr)) {
            break;
        }
        $nameLen    = (int) $hdr['nameLen'];
        $extraLen   = (int) $hdr['extraLen'];
        $commentLen = (int) $hdr['commentLen'];
        $entryName  = str_replace('\\', '/', substr($bin, $pos + 46, $nameLen));
        $pos       += 46 + $nameLen + $extraLen + $commentLen;

        if ($entryName === '' || str_ends_with($entryName, '/')) {
            continue;
        }

        $locOff = (int) $hdr['localOffset'];
        if ($locOff + 30 > $binLen || substr($bin, $locOff, 4) !== "\x50\x4b\x03\x04") {
            continue;
        }
        $lh = unpack('vnameLen/vextraLen', substr($bin, $locOff + 26, 4));
        if (!is_array($lh)) {
            continue;
        }
        $dataStart = $locOff + 30 + (int) $lh['nameLen'] + (int) $lh['extraLen'];
        $compSize  = (int) $hdr['compSize'];
        if ($dataStart + $compSize > $binLen) {
            continue;
        }
        $payload = substr($bin, $dataStart, $compSize);
        $method  = (int) $hdr['method'];

        if ($method === 0) {
            $raw = $payload;
        } elseif ($method === 8) {
            if (!function_exists('gzinflate')) {
                throw new RuntimeException('Ekstensi PHP zlib/zip tidak tersedia di server untuk membaca paket update.');
            }
            $raw = @gzinflate($payload);
            if ($raw === false) {
                continue;
            }
        } else {
            continue;
        }

        $onEntry($entryName, $raw);
    }
}

function updCanReadZip(): bool
{
    return class_exists('ZipArchive') || function_exists('gzinflate');
}

/**
 * Unduh & cache arsip ZIP publik dari codeload.github.com (BEBAS rate limit GitHub API).
 */
function updDownloadDirectZip(string $owner, string $repo, string $branch, string $sha, string $backupBase): string
{
    $cacheDir = $backupBase;
    if (!is_dir($cacheDir)) {
        @mkdir($cacheDir, 0750, true);
    }
    if (!is_dir($cacheDir) || !is_writable($cacheDir)) {
        $cacheDir = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR);
    }
    $safeKey  = preg_replace('/[^a-zA-Z0-9_-]/', '', substr($sha, 0, 12)) ?: 'latest';
    $cacheZip = $cacheDir . DIRECTORY_SEPARATOR . '_gh_cache_' . $safeKey . '.zip';

    // Gunakan cache ZIP jika commit SHA sama dan file masih baru (< 1 jam)
    if (is_file($cacheZip) && filesize($cacheZip) > 512 && (time() - (int) @filemtime($cacheZip)) < 3600) {
        return $cacheZip;
    }

    // Bersihkan cache ZIP lama
    foreach (glob($cacheDir . DIRECTORY_SEPARATOR . '_gh_cache_*.zip') ?: [] as $old) {
        if ($old !== $cacheZip) {
            @unlink($old);
        }
    }

    $urls = [
        'https://codeload.github.com/' . rawurlencode($owner) . '/' . rawurlencode($repo) . '/zip/' . rawurlencode($sha),
        'https://codeload.github.com/' . rawurlencode($owner) . '/' . rawurlencode($repo) . '/zip/refs/heads/' . rawurlencode($branch),
        'https://github.com/' . rawurlencode($owner) . '/' . rawurlencode($repo) . '/archive/' . rawurlencode($sha) . '.zip',
    ];

    $lastCode = 0;
    $lastErr  = '';
    foreach ($urls as $zipUrl) {
        $res = updHttpGet($zipUrl, '', false, 90);
        if ($res['code'] >= 200 && $res['code'] < 300 && strlen($res['body']) > 200 && substr($res['body'], 0, 2) === 'PK') {
            if (@file_put_contents($cacheZip, $res['body']) !== false) {
                return $cacheZip;
            }
            throw new RuntimeException('Gagal menulis file sementara update di ' . $cacheDir);
        }
        $lastCode = (int) $res['code'];
        $lastErr  = (string) $res['error'];
    }

    throw new RuntimeException(
        $lastErr !== ''
            ? $lastErr
            : "Gagal mengunduh arsip repository dari GitHub (HTTP {$lastCode})."
    );
}

/**
 * Cek update TANPA GitHub REST API (Atom feed + Codeload ZIP) — 100% bebas batas 60 req/jam!
 */
function updCheckGitHubDirect(array $cfg, string $projectRoot, string $backupBase): array
{
    if (!updCanReadZip()) {
        throw new RuntimeException('Ekstensi PHP ZipArchive maupun zlib tidak aktif di server ini.');
    }

    $parsed = updParseGitHubRepo($cfg['gh_repo_url']);
    $owner  = $parsed['owner'];
    $repo   = $parsed['repo'];
    $prefBr = trim((string) ($cfg['gh_branch'] ?? ''));

    $atom          = updFetchAtomCommits($owner, $repo, $prefBr);
    $branch        = $atom['branch'];
    $recentCommits = $atom['commits'];
    $latest        = $recentCommits[0];
    $latestSha     = (string) $latest['sha_full'];
    $latestShort   = (string) $latest['sha'];
    $latestMsg     = (string) $latest['message'];
    $latestDate    = (string) $latest['date'];

    $zipPath = updDownloadDirectZip($owner, $repo, $branch, $latestSha, $backupBase);

    $changed      = [];
    $modulesMap   = [];
    $hiddenCnt    = 0;
    $sameCount    = 0;
    $remoteVerPhp = '';
    $remoteMap    = [];

    try {
        updIterateZipEntries($zipPath, static function (string $entryName, string $raw) use (
            $projectRoot,
            &$changed,
            &$modulesMap,
            &$hiddenCnt,
            &$sameCount,
            &$remoteVerPhp,
            &$remoteMap
        ): void {
            $slashPos = strpos($entryName, '/');
            if ($slashPos === false) {
                return;
            }
            $rel = updCleanRelPath(substr($entryName, $slashPos + 1));
            if ($rel === null) {
                return;
            }
            $remoteMap[strtolower($rel)] = true;
            if (updIsProtectedPath($rel) || updIsHiddenRepoPath($rel)) {
                $hiddenCnt++;
                return;
            }
            if ($rel === 'config/version.php') {
                $remoteVerPhp = $raw;
            }
            $size    = strlen($raw);
            $gitSha  = sha1('blob ' . $size . "\0" . $raw);
            $absPath = $projectRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);

            if (!is_file($absPath)) {
                $cat = updModuleCategory($rel);
                $modulesMap[$cat] = ($modulesMap[$cat] ?? 0) + 1;
                $changed[] = [
                    'path'     => $rel,
                    'status'   => 'new',
                    'size'     => $size,
                    'sha'      => $gitSha,
                    'category' => $cat,
                ];
            } elseif (!updContentMatchesLocal($absPath, $raw)) {
                $cat = updModuleCategory($rel);
                $modulesMap[$cat] = ($modulesMap[$cat] ?? 0) + 1;
                $changed[] = [
                    'path'     => $rel,
                    'status'   => 'modified',
                    'size'     => $size,
                    'sha'      => $gitSha,
                    'category' => $cat,
                ];
            } else {
                $sameCount++;
            }
        });
    } catch (Throwable $zipErr) {
        @unlink($zipPath);
        throw $zipErr;
    }

    // Deteksi file lokal usang di server yang sudah tidak ada lagi di GitHub (termasuk upload-github.bat)
    foreach (updFindObsoleteLocalFiles($projectRoot, $remoteMap) as $obs) {
        $cat = (string) $obs['category'];
        $modulesMap[$cat] = ($modulesMap[$cat] ?? 0) + 1;
        $changed[] = $obs;
    }

    usort($changed, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));
    arsort($modulesMap);

    $modules = [];
    foreach ($modulesMap as $label => $cnt) {
        $modules[] = ['label' => $label, 'count' => $cnt];
    }

    $cleanRecent = array_map(static fn(array $c): array => [
        'sha'     => $c['sha'],
        'message' => $c['message'],
        'author'  => $c['author'],
        'date'    => $c['date'],
        'url'     => $c['url'],
    ], $recentCommits);

    $localVerInfo = updReadLocalVersion($projectRoot);
    $remoteVer    = updExtractVersionFromCode($remoteVerPhp, $latestMsg);

    try {
        updSaveConfig([
            'gh_auto_ts'     => (string) time(),
            'gh_auto_cnt'    => (string) count($changed),
            'gh_auto_sha'    => $latestShort,
            'gh_auto_ver'    => $remoteVer,
            'gh_auto_msg'    => substr($latestMsg, 0, 140),
            'gh_auto_date'   => $latestDate,
            'gh_auto_branch' => $branch,
        ]);
    } catch (Throwable) {
        // abaikan
    }

    return [
        'owner'          => $owner,
        'repo'           => $repo,
        'branch'         => $branch,
        'private'        => false,
        'mode'           => 'direct',
        'zip_cache'      => $zipPath,
        'local_version'  => $localVerInfo['tag'],
        'remote_version' => $remoteVer,
        'latest_sha'     => $latestSha,
        'latest_short'   => $latestShort,
        'latest_msg'     => $latestMsg,
        'latest_author'  => (string) $latest['author'],
        'latest_date'    => $latestDate,
        'latest_url'     => (string) $latest['url'],
        'recent_commits' => $cleanRecent,
        'modules'        => $modules,
        'changed_files'  => $changed,
        'changed_count'  => count($changed),
        'same_count'     => $sameCount,
        'hidden_count'   => $hiddenCnt,
        'checked_at'     => date('d M Y H:i:s') . ' WIB',
    ];
}

function updCheckGitHub(array $cfg, string $projectRoot, string $backupBase = ''): array
{
    $token = trim((string) ($cfg['gh_token'] ?? ''));
    if ($backupBase === '') {
        $backupBase = $projectRoot . DIRECTORY_SEPARATOR . 'storage' . DIRECTORY_SEPARATOR . 'backups';
    }

    // Jika tanpa GitHub Token (repository publik), prioritaskan mode Direct (Atom + Codeload ZIP)
    // agar 100% BEBAS batas 60 request/jam GitHub API di IP shared hosting (tanpa butuh ZipArchive)!
    $directErrorMsg = '';
    if ($token === '' && updCanReadZip()) {
        try {
            return updCheckGitHubDirect($cfg, $projectRoot, $backupBase);
        } catch (Throwable $directErr) {
            $directErrorMsg = $directErr->getMessage();
            error_log('[update] direct mode fallback to API: ' . $directErrorMsg);
        }
    }

    $parsed = updParseGitHubRepo($cfg['gh_repo_url']);
    $owner  = $parsed['owner'];
    $repo   = $parsed['repo'];

    try {
        $repoMeta = updGhJson("https://api.github.com/repos/{$owner}/{$repo}", $token);
    } catch (Throwable $apiErr) {
        // Bila token lama/tidak cocok, rate limit, atau 404/403 pada repo publik -> otomatis coba mode Direct (publik tanpa token)!
        if ($token !== '' && updCanReadZip()) {
            try {
                return updCheckGitHubDirect($cfg, $projectRoot, $backupBase);
            } catch (Throwable) {
                // tetap lempar error API asli bila memang repo private / tidak ada
            }
        }
        if ($directErrorMsg !== '' && str_contains(strtolower($apiErr->getMessage()), 'batas request')) {
            throw new RuntimeException('Mode Direct Publik gagal (' . $directErrorMsg . ') & API GitHub sedang terkena batas limit.');
        }
        throw $apiErr;
    }
    $defaultBr = (string) ($repoMeta['default_branch'] ?? 'main');
    $branch    = trim((string) ($cfg['gh_branch'] ?? ''));
    if ($branch === '') {
        $branch = $defaultBr;
    }

    try {
        $commits = updGhJson("https://api.github.com/repos/{$owner}/{$repo}/commits?sha=" . rawurlencode($branch) . '&per_page=5', $token);
    } catch (Throwable $brErr) {
        if ($branch !== $defaultBr) {
            $branch  = $defaultBr;
            $commits = updGhJson("https://api.github.com/repos/{$owner}/{$repo}/commits?sha=" . rawurlencode($branch) . '&per_page=5', $token);
        } else {
            throw $brErr;
        }
    }
    if (empty($commits) || !isset($commits[0]['sha'])) {
        throw new RuntimeException("Branch \"{$branch}\" belum memiliki commit.");
    }
    $latest    = $commits[0];
    $latestSha = (string) $latest['sha'];
    $treeSha   = (string) ($latest['commit']['tree']['sha'] ?? $latestSha);

    $recentCommits = [];
    foreach ($commits as $c) {
        $recentCommits[] = [
            'sha'     => substr((string) ($c['sha'] ?? ''), 0, 7),
            'message' => trim(strtok((string) ($c['commit']['message'] ?? ''), "\n") ?: ''),
            'author'  => (string) ($c['commit']['author']['name'] ?? ($c['author']['login'] ?? '-')),
            'date'    => updFormatWibIso((string) ($c['commit']['author']['date'] ?? '')),
            'url'     => (string) ($c['html_url'] ?? ''),
        ];
    }

    $treeRes = updGhJson("https://api.github.com/repos/{$owner}/{$repo}/git/trees/" . rawurlencode($treeSha) . '?recursive=1', $token);
    $tree    = is_array($treeRes['tree'] ?? null) ? $treeRes['tree'] : [];

    $changed    = [];
    $modulesMap = [];
    $hiddenCnt  = 0;
    $sameCount  = 0;
    $remoteMap  = [];

    foreach ($tree as $item) {
        if (($item['type'] ?? '') !== 'blob') {
            continue;
        }
        $rel = updCleanRelPath((string) ($item['path'] ?? ''));
        if ($rel === null) {
            continue;
        }
        $remoteMap[strtolower($rel)] = true;
        if (updIsProtectedPath($rel) || updIsHiddenRepoPath($rel)) {
            $hiddenCnt++;
            continue;
        }
        $gitSha  = (string) ($item['sha'] ?? '');
        $size    = (int) ($item['size'] ?? 0);
        $absPath = $projectRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);

        if (!is_file($absPath)) {
            $cat = updModuleCategory($rel);
            $modulesMap[$cat] = ($modulesMap[$cat] ?? 0) + 1;
            $changed[] = [
                'path'     => $rel,
                'status'   => 'new',
                'size'     => $size,
                'sha'      => $gitSha,
                'category' => $cat,
            ];
        } elseif (!updLocalMatchesGitSha($absPath, $gitSha)) {
            $cat = updModuleCategory($rel);
            $modulesMap[$cat] = ($modulesMap[$cat] ?? 0) + 1;
            $changed[] = [
                'path'     => $rel,
                'status'   => 'modified',
                'size'     => $size,
                'sha'      => $gitSha,
                'category' => $cat,
            ];
        } else {
            $sameCount++;
        }
    }

    foreach (updFindObsoleteLocalFiles($projectRoot, $remoteMap) as $obs) {
        $cat = (string) $obs['category'];
        $modulesMap[$cat] = ($modulesMap[$cat] ?? 0) + 1;
        $changed[] = $obs;
    }

    usort($changed, static fn(array $a, array $b): int => strcmp($a['path'], $b['path']));
    arsort($modulesMap);

    $modules = [];
    foreach ($modulesMap as $label => $cnt) {
        $modules[] = ['label' => $label, 'count' => $cnt];
    }

    $latestShort  = substr($latestSha, 0, 7);
    $latestMsg    = trim(strtok((string) ($latest['commit']['message'] ?? ''), "\n") ?: '');
    $latestDate   = updFormatWibIso((string) ($latest['commit']['author']['date'] ?? ''));
    $localVerInfo = updReadLocalVersion($projectRoot);
    $remoteVer    = updExtractVersionFromCode('', $latestMsg);

    // Simpan hasil ke cache auto-check agar notifikasi di seluruh panel Admin langsung sinkron
    try {
        updSaveConfig([
            'gh_auto_ts'     => (string) time(),
            'gh_auto_cnt'    => (string) count($changed),
            'gh_auto_sha'    => $latestShort,
            'gh_auto_ver'    => $remoteVer,
            'gh_auto_msg'    => substr($latestMsg, 0, 140),
            'gh_auto_date'   => $latestDate,
            'gh_auto_branch' => $branch,
        ]);
    } catch (Throwable) {
        // abaikan
    }

    return [
        'owner'          => $owner,
        'repo'           => $repo,
        'branch'         => $branch,
        'private'        => !empty($repoMeta['private']),
        'mode'           => 'api',
        'local_version'  => $localVerInfo['tag'],
        'remote_version' => $remoteVer,
        'latest_sha'     => $latestSha,
        'latest_short'   => $latestShort,
        'latest_msg'     => $latestMsg,
        'latest_author'  => (string) ($latest['commit']['author']['name'] ?? '-'),
        'latest_date'    => $latestDate,
        'latest_url'     => (string) ($latest['html_url'] ?? ''),
        'recent_commits' => $recentCommits,
        'modules'        => $modules,
        'changed_files'  => $changed,
        'changed_count'  => count($changed),
        'same_count'     => $sameCount,
        'hidden_count'   => $hiddenCnt,
        'checked_at'     => date('d M Y H:i:s') . ' WIB',
    ];
}

function updListBackups(string $backupBase): array
{
    if (!is_dir($backupBase)) {
        return [];
    }
    $dirs = glob($backupBase . DIRECTORY_SEPARATOR . 'update-*', GLOB_ONLYDIR) ?: [];
    rsort($dirs);
    $out = [];
    foreach (array_slice($dirs, 0, 12) as $d) {
        $id   = basename($d);
        $mf   = $d . DIRECTORY_SEPARATOR . 'manifest.json';
        $meta = is_file($mf) ? (json_decode((string) @file_get_contents($mf), true) ?: []) : [];
        $out[] = [
            'id'         => $id,
            'created_at' => (string) ($meta['created_at'] ?? $id),
            'target_sha' => substr((string) ($meta['target_sha'] ?? ''), 0, 7),
            'target_msg' => (string) ($meta['target_msg'] ?? ''),
            'backed_cnt' => count((array) ($meta['backed_up'] ?? [])),
            'added_cnt'  => count((array) ($meta['added'] ?? [])),
        ];
    }
    return $out;
}

function updFindObsoleteLocalFiles(string $projectRoot, array $remotePathsLower): array
{
    // Pengaman: jangan pernah menghapus file lokal bila daftar remote tidak lengkap
    if (count($remotePathsLower) < 30 || !is_dir($projectRoot)) {
        return [];
    }

    $skipDirs = [
        '.git', 'storage', 'uploads', 'backups', 'node_modules', 'vendor',
        '.well-known', 'cgi-bin', '.vscode', '.idea',
    ];
    $skipSubPrefixes = ['assets/media/', 'assets/uploads/'];
    $obsolete        = [];

    try {
        $dirIt = new RecursiveDirectoryIterator($projectRoot, FilesystemIterator::SKIP_DOTS);
        $filter = new RecursiveCallbackFilterIterator(
            $dirIt,
            static function (SplFileInfo $current) use ($projectRoot, $skipDirs, $skipSubPrefixes): bool {
                $abs = str_replace('\\', '/', $current->getPathname());
                $pre = rtrim(str_replace('\\', '/', $projectRoot), '/') . '/';
                if (!str_starts_with($abs, $pre)) {
                    return false;
                }
                $rel = ltrim(substr($abs, strlen($pre)), '/');
                $low = strtolower($rel);
                if ($current->isDir()) {
                    $first = explode('/', $low, 2)[0];
                    if (in_array($first, $skipDirs, true) || str_starts_with($first, '.')) {
                        return false;
                    }
                    foreach ($skipSubPrefixes as $sp) {
                        if (str_starts_with($low . '/', $sp)) {
                            return false;
                        }
                    }
                }
                return true;
            }
        );
        $it = new RecursiveIteratorIterator($filter, RecursiveIteratorIterator::LEAVES_ONLY);
        $pre = rtrim(str_replace('\\', '/', $projectRoot), '/') . '/';

        foreach ($it as $file) {
            if (!$file->isFile()) {
                continue;
            }
            $abs = str_replace('\\', '/', $file->getPathname());
            if (!str_starts_with($abs, $pre)) {
                continue;
            }
            $rel = updCleanRelPath(substr($abs, strlen($pre)));
            if ($rel === null) {
                continue;
            }
            $low = strtolower($rel);
            if (isset($remotePathsLower[$low])) {
                continue;
            }
            if (updIsProtectedPath($rel)) {
                continue;
            }
            // Jangan hapus dotfile server (.htaccess, .gitignore) atau dokumentasi lain kecuali upload-github*
            $base = basename($low);
            $isUploadBat = str_starts_with($base, 'upload-github');
            if (!$isUploadBat && updIsHiddenRepoPath($rel)) {
                continue;
            }
            if ($base === '.htaccess' || $base === 'error_log') {
                continue;
            }

            $obsolete[] = [
                'path'     => $rel,
                'status'   => 'deleted',
                'size'     => (int) (@$file->getSize() ?: 0),
                'sha'      => '',
                'category' => '🧹 Pembersihan File Usang',
            ];
        }
    } catch (Throwable) {
        return [];
    }

    return $obsolete;
}

function updRemoveDirRecursive(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($it as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($dir);
}

function updFetchRemoteVersionQuick(string $owner, string $repo, string $branch, string $token = ''): array
{
    $out = ['tag' => '', 'version' => '', 'changelog' => ''];
    $br  = $branch !== '' ? $branch : 'main';
    $url = 'https://raw.githubusercontent.com/' . rawurlencode($owner) . '/' . rawurlencode($repo)
         . '/' . rawurlencode($br) . '/config/version.php?t=' . time();

    $headers = [
        'User-Agent: DOiTWiFi-Updater/2.0',
        'Cache-Control: no-cache',
    ];
    if ($token !== '') {
        $headers[] = 'Authorization: Bearer ' . $token;
    }

    $body = false;
    $code = 0;
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch !== false) {
            $opts = [
                CURLOPT_HTTPHEADER     => $headers,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_CONNECTTIMEOUT => 5,
                CURLOPT_TIMEOUT        => 8,
                CURLOPT_SSL_VERIFYPEER => false,
                CURLOPT_SSL_VERIFYHOST => 0,
            ];
            if (defined('CURL_IPRESOLVE_V4')) {
                $opts[CURLOPT_IPRESOLVE] = CURL_IPRESOLVE_V4;
            }
            curl_setopt_array($ch, $opts);
            $body = curl_exec($ch);
            $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
        }
    }
    if ($body === false) {
        $ctx = stream_context_create([
            'http' => [
                'method'        => 'GET',
                'header'        => implode("\r\n", $headers) . "\r\n",
                'timeout'       => 8,
                'ignore_errors' => true,
            ],
            'ssl' => ['verify_peer' => false, 'verify_peer_name' => false],
        ]);
        $body = @file_get_contents($url, false, $ctx);
        if (isset($http_response_header[0]) && preg_match('#\s(\d{3})\s#', (string) $http_response_header[0], $m)) {
            $code = (int) $m[1];
        }
    }

    if ($code === 200 && is_string($body) && $body !== '') {
        if (preg_match("/'version'\s*=>\s*'([^']+)'/", $body, $m)) {
            $v = updNormalizeVer($m[1]);
            if ($v !== '') {
                $out['version'] = $v;
                $out['tag']     = 'v' . $v;
            }
        }
        if (preg_match("/'changelog'\s*=>\s*'([^']*)'/", $body, $m)) {
            $out['changelog'] = trim($m[1]);
        }
    }
    return $out;
}

/* ==========================================================================
 * HANDLER AJAX (AUTO_CHECK / CHECK / APPLY / SAVE_CONFIG / ROLLBACK / DELETE_BACKUP)
 * ========================================================================== */
$ajaxAct = trim((string) ($_GET['ajax'] ?? $_POST['ajax'] ?? ''));
if ($ajaxAct !== '') {
    $rawBody = file_get_contents('php://input') ?: '';
    $jsonIn  = json_decode($rawBody, true);
    $in      = is_array($jsonIn) ? array_merge($_POST, $jsonIn) : $_POST;

    $isMutating = in_array($ajaxAct, ['save_config', 'apply', 'rollback', 'delete_backup'], true);
    if ($isMutating) {
        $sentCsrf = trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $in['csrf'] ?? ''));
        if (!hash_equals($csrfToken, $sentCsrf)) {
            updJsonOut(['ok' => false, 'message' => 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.'], 403);
        }
    }

    try {
        // Endpoint ringan dipanggil otomatis oleh layout.php untuk Super Admin
        if ($ajaxAct === 'auto_check') {
            // Lepas session lock agar tidak bentrok dengan polling live agenda / halaman lain
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }

            $cfg   = updLoadConfig();
            $lastT = (int) ($cfg['gh_auto_ts'] ?? 0);
            $force = (($_GET['force'] ?? '0') === '1');
            $loc   = updReadLocalVersion($projectRoot);

            $isNewerVer = static function (string $localTag, string $remoteTag): bool {
                $lv = ltrim(trim($localTag), 'vV');
                $rv = ltrim(trim($remoteTag), 'vV');
                return $lv !== '' && $rv !== '' && version_compare($rv, $lv, '>');
            };

            // Cache cepat (< 60 detik) agar tidak membebani saat berpindah halaman cepat
            if (!$force && $lastT > 0 && (time() - $lastT) < GH_AUTO_CHECK_TTL) {
                $cnt    = max(0, (int) ($cfg['gh_auto_cnt'] ?? 0));
                $remVer = (string) ($cfg['gh_auto_ver'] ?? '');
                $hasUpd = $cnt > 0 || $isNewerVer($loc['tag'], $remVer);
                updJsonOut([
                    'ok'             => true,
                    'cached'         => true,
                    'has_update'     => $hasUpd,
                    'changed_count'  => $cnt,
                    'local_version'  => $loc['tag'],
                    'remote_version' => $remVer,
                    'latest_short'   => (string) ($cfg['gh_auto_sha'] ?? ''),
                    'latest_msg'     => (string) ($cfg['gh_auto_msg'] ?? ''),
                    'latest_date'    => (string) ($cfg['gh_auto_date'] ?? ''),
                    'branch'         => (string) ($cfg['gh_auto_branch'] ?? ''),
                ]);
            }

            try {
                $token    = trim((string) ($cfg['gh_token'] ?? ''));
                $parsed   = updParseGitHubRepo($cfg['gh_repo_url']);
                $prefBr   = trim((string) ($cfg['gh_branch'] ?? ''));
                $branch   = $prefBr !== '' ? $prefBr : 'main';
                $topShort = '';
                $topMsg   = '';
                $topDate  = '';

                // 1. Cek super-ringan Atom commits feed (~10 KB, 0 kuota API)
                try {
                    $atomFast = updFetchAtomCommits($parsed['owner'], $parsed['repo'], $prefBr);
                    $branch   = (string) ($atomFast['branch'] ?: $branch);
                    $topC     = $atomFast['commits'][0] ?? null;
                    if (is_array($topC) && !empty($topC['sha'])) {
                        $topShort = (string) $topC['sha'];
                        $topMsg   = (string) ($topC['message'] ?? '');
                        $topDate  = (string) ($topC['date'] ?? '');
                    }
                } catch (Throwable) {
                }

                // 2. Cek super-ringan raw config/version.php (~200 byte, 0 kuota API)
                $remVerInfo = updFetchRemoteVersionQuick($parsed['owner'], $parsed['repo'], $branch, $token);
                if ($remVerInfo['tag'] === '' && $prefBr === '' && $branch === 'main') {
                    $altVer = updFetchRemoteVersionQuick($parsed['owner'], $parsed['repo'], 'master', $token);
                    if ($altVer['tag'] !== '') {
                        $remVerInfo = $altVer;
                        $branch     = 'master';
                    }
                }
                $remVer = (string) ($remVerInfo['tag'] ?? '');
                if ($topMsg === '' && !empty($remVerInfo['changelog'])) {
                    $topMsg = (string) $remVerInfo['changelog'];
                }

                $lastAppliedShort = substr(trim((string) ($cfg['gh_last_sha'] ?? '')), 0, 7);
                $verNewer         = $isNewerVer($loc['tag'], $remVer);
                $shaNewer         = ($topShort !== '' && $lastAppliedShort !== '' && $topShort !== $lastAppliedShort);

                // Jika versi remote lebih baru ATAU commit SHA baru terdeteksi -> langsung munculkan notifikasi instan!
                if ($verNewer || $shaNewer) {
                    $estCnt = max(1, (int) ($cfg['gh_auto_cnt'] ?? 0));
                    updSaveConfig([
                        'gh_auto_ts'     => (string) time(),
                        'gh_auto_cnt'    => (string) $estCnt,
                        'gh_auto_sha'    => $topShort,
                        'gh_auto_ver'    => $remVer,
                        'gh_auto_msg'    => $topMsg !== '' ? $topMsg : ('Pembaruan ' . ($remVer ?: $topShort) . ' tersedia di GitHub.'),
                        'gh_auto_date'   => $topDate,
                        'gh_auto_branch' => $branch,
                    ]);
                    updJsonOut([
                        'ok'             => true,
                        'cached'         => false,
                        'has_update'     => true,
                        'changed_count'  => $estCnt,
                        'local_version'  => $loc['tag'],
                        'remote_version' => $remVer,
                        'latest_short'   => $topShort,
                        'latest_msg'     => $topMsg !== '' ? $topMsg : ('Pembaruan ' . ($remVer ?: $topShort) . ' tersedia di GitHub.'),
                        'latest_date'    => $topDate,
                        'branch'         => $branch,
                    ]);
                }

                // Jika SHA sama persis dengan cache sebelumnya -> hemat bandwidth, pakai hasil cache
                $cachedSh = (string) ($cfg['gh_auto_sha'] ?? '');
                if (!$force && $topShort !== '' && $cachedSh !== '' && $cachedSh === $topShort && $lastT > 0) {
                    updSaveConfig(['gh_auto_ts' => (string) time()]);
                    $cnt    = max(0, (int) ($cfg['gh_auto_cnt'] ?? 0));
                    $hasUpd = $cnt > 0 || $isNewerVer($loc['tag'], $remVer ?: (string) ($cfg['gh_auto_ver'] ?? ''));
                    updJsonOut([
                        'ok'             => true,
                        'cached'         => true,
                        'has_update'     => $hasUpd,
                        'changed_count'  => $cnt,
                        'local_version'  => $loc['tag'],
                        'remote_version' => $remVer ?: (string) ($cfg['gh_auto_ver'] ?? ''),
                        'latest_short'   => $topShort,
                        'latest_msg'     => (string) ($cfg['gh_auto_msg'] ?: $topMsg),
                        'latest_date'    => (string) ($cfg['gh_auto_date'] ?: $topDate),
                        'branch'         => $branch,
                    ]);
                }

                // Cek penuh ZIP diff (hanya bila versi sama & SHA berubah/belum pernah dicek)
                $res    = updCheckGitHub($cfg, $projectRoot, $backupBase);
                $remVer = (string) ($res['remote_version'] ?? $remVer);
                $hasUpd = ((int) ($res['changed_count'] ?? 0)) > 0 || $isNewerVer($loc['tag'], $remVer);
                updJsonOut([
                    'ok'             => true,
                    'cached'         => false,
                    'has_update'     => $hasUpd,
                    'changed_count'  => (int) ($res['changed_count'] ?? 0),
                    'local_version'  => (string) ($res['local_version'] ?? $loc['tag']),
                    'remote_version' => $remVer,
                    'latest_short'   => (string) ($res['latest_short'] ?? $topShort),
                    'latest_msg'     => (string) ($res['latest_msg'] ?? $topMsg),
                    'latest_date'    => (string) ($res['latest_date'] ?? $topDate),
                    'branch'         => (string) ($res['branch'] ?? $branch),
                ]);
            } catch (Throwable $e) {
                // Pertahankan status cache lama bila jaringan sesaat gagal agar notifikasi tidak hilang
                $oldCnt = max(0, (int) ($cfg['gh_auto_cnt'] ?? 0));
                $oldVer = (string) ($cfg['gh_auto_ver'] ?? '');
                $hasOld = $oldCnt > 0 || $isNewerVer($loc['tag'], $oldVer);
                updJsonOut([
                    'ok'             => true,
                    'cached'         => true,
                    'has_update'     => $hasOld,
                    'changed_count'  => $oldCnt,
                    'local_version'  => $loc['tag'],
                    'remote_version' => $oldVer,
                    'latest_short'   => (string) ($cfg['gh_auto_sha'] ?? ''),
                    'latest_msg'     => (string) ($cfg['gh_auto_msg'] ?? ''),
                    'offline'        => true,
                ]);
            }
        }

        if ($ajaxAct === 'save_config') {
            $repoUrl = trim((string) ($in['gh_repo_url'] ?? GH_DEFAULT_REPO));
            $branch  = trim((string) ($in['gh_branch'] ?? ''));
            $token   = trim((string) ($in['gh_token'] ?? ''));
            $clearTk = !empty($in['clear_token']);

            updParseGitHubRepo($repoUrl);
            $save = [
                'gh_repo_url' => $repoUrl,
                'gh_branch'   => preg_replace('/[^A-Za-z0-9._\-\/]/', '', $branch) ?? '',
                'gh_auto_ts'  => '0',
            ];
            if ($clearTk) {
                $save['gh_token'] = '';
            } elseif ($token !== '') {
                $save['gh_token'] = $token;
            }
            updSaveConfig($save);
            updJsonOut(['ok' => true, 'message' => 'Pengaturan repository berhasil disimpan.']);
        }

        if ($ajaxAct === 'check') {
            $cfg = updLoadConfig();
            $res = updCheckGitHub($cfg, $projectRoot, $backupBase);
            unset($res['zip_cache']);
            updJsonOut(['ok' => true, 'data' => $res, 'backups' => updListBackups($backupBase)]);
        }

        if ($ajaxAct === 'apply') {
            @set_time_limit(180);
            $cfg   = updLoadConfig();
            $check = updCheckGitHub($cfg, $projectRoot, $backupBase);
            $owner = $check['owner'];
            $repo  = $check['repo'];
            $sha   = $check['latest_sha'];
            $token = (string) ($cfg['gh_token'] ?? '');

            $selectedInput = $in['files'] ?? null;
            $wantedMap     = [];
            if (is_array($selectedInput) && count($selectedInput) > 0) {
                foreach ($selectedInput as $p) {
                    $clean = updCleanRelPath((string) $p);
                    if ($clean !== null && !updIsProtectedPath($clean)) {
                        $wantedMap[$clean] = true;
                    }
                }
            }

            $writeTargets  = [];
            $deleteTargets = [];
            foreach ($check['changed_files'] as $cf) {
                $p  = (string) $cf['path'];
                $st = (string) ($cf['status'] ?? 'modified');
                if ($wantedMap !== [] && !isset($wantedMap[$p])) {
                    continue;
                }
                if (updIsProtectedPath($p)) {
                    continue;
                }
                if ($st === 'deleted') {
                    $deleteTargets[$p] = $cf;
                } elseif (!updIsHiddenRepoPath($p)) {
                    $writeTargets[$p] = $cf;
                }
            }

            if (empty($writeTargets) && empty($deleteTargets)) {
                updJsonOut(['ok' => false, 'message' => 'Sistem sudah versi terbaru. Tidak ada pembaruan untuk dipasang.'], 400);
            }

            if (!is_dir($backupBase) && !@mkdir($backupBase, 0750, true) && !is_dir($backupBase)) {
                throw new RuntimeException('Gagal membuat direktori backup di storage/backups.');
            }
            $bkId  = 'update-' . date('Ymd-His');
            $bkDir = $backupBase . DIRECTORY_SEPARATOR . $bkId;
            if (!@mkdir($bkDir, 0750, true)) {
                throw new RuntimeException('Gagal membuat folder backup ' . $bkId);
            }

            $targets      = $writeTargets;
            $fileContents = [];
            $usedZip      = false;

            // Prioritas 1: Baca langsung dari cache ZIP codeload (0 request tambahan ke GitHub, tanpa butuh ZipArchive!)
            $cachedZip = (string) ($check['zip_cache'] ?? '');
            if (!empty($targets) && updCanReadZip() && $cachedZip !== '' && is_file($cachedZip)) {
                try {
                    updIterateZipEntries($cachedZip, static function (string $entryName, string $raw) use ($targets, &$fileContents): void {
                        $slashPos = strpos($entryName, '/');
                        if ($slashPos === false) {
                            return;
                        }
                        $rel = updCleanRelPath(substr($entryName, $slashPos + 1));
                        if ($rel !== null && isset($targets[$rel])) {
                            $fileContents[$rel] = $raw;
                        }
                    });
                    $usedZip = (count($fileContents) === count($targets));
                } catch (Throwable) {
                    $usedZip = false;
                }
            }

            // Prioritas 2: Unduh ZIP (codeload bila tanpa token, zipball API bila dengan token)
            if (!empty($targets) && !$usedZip && updCanReadZip() && count($targets) > 2) {
                $zipUrl = $token !== ''
                    ? "https://api.github.com/repos/{$owner}/{$repo}/zipball/" . rawurlencode($sha)
                    : 'https://codeload.github.com/' . rawurlencode($owner) . '/' . rawurlencode($repo) . '/zip/' . rawurlencode($sha);
                $zipRes = updHttpGet($zipUrl, $token, false, 90);
                if ($zipRes['code'] >= 200 && $zipRes['code'] < 300 && strlen($zipRes['body']) > 100) {
                    $tmpDir = is_writable($backupBase) ? $backupBase : rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR);
                    $tmpZip = $tmpDir . DIRECTORY_SEPARATOR . '_tmp_' . bin2hex(random_bytes(4)) . '.zip';
                    file_put_contents($tmpZip, $zipRes['body']);
                    try {
                        updIterateZipEntries($tmpZip, static function (string $entryName, string $raw) use ($targets, &$fileContents): void {
                            $slashPos = strpos($entryName, '/');
                            if ($slashPos === false) {
                                return;
                            }
                            $rel = updCleanRelPath(substr($entryName, $slashPos + 1));
                            if ($rel !== null && isset($targets[$rel])) {
                                $fileContents[$rel] = $raw;
                            }
                        });
                        $usedZip = (count($fileContents) === count($targets));
                    } catch (Throwable) {
                        $usedZip = false;
                    }
                    @unlink($tmpZip);
                }
            }

            if (!empty($targets) && !$usedZip) {
                foreach ($targets as $rel => $cf) {
                    if (isset($fileContents[$rel])) {
                        continue;
                    }
                    if ($token !== '') {
                        $blob = updGhJson("https://api.github.com/repos/{$owner}/{$repo}/git/blobs/" . rawurlencode((string) $cf['sha']), $token);
                        $dec  = base64_decode((string) ($blob['content'] ?? ''), true);
                        if ($dec === false) {
                            throw new RuntimeException('Gagal decode file dari GitHub: ' . $rel);
                        }
                        $fileContents[$rel] = $dec;
                    } else {
                        $encodedPath = implode('/', array_map('rawurlencode', explode('/', $rel)));
                        $rawUrl      = "https://raw.githubusercontent.com/{$owner}/{$repo}/" . rawurlencode($sha) . '/' . $encodedPath;
                        $rawRes      = updHttpGet($rawUrl, '', false, 30);
                        if ($rawRes['code'] < 200 || $rawRes['code'] >= 300) {
                            throw new RuntimeException("Gagal mengunduh pembaruan (HTTP {$rawRes['code']}).");
                        }
                        $fileContents[$rel] = $rawRes['body'];
                    }
                }
            }

            $backedUp = [];
            $added    = [];
            $updated  = [];
            $deleted  = [];
            $failed   = [];

            foreach ($targets as $rel => $cf) {
                if (!isset($fileContents[$rel])) {
                    $failed[] = $rel;
                    continue;
                }
                $absTarget = $projectRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                $targetDir = dirname($absTarget);

                if (is_file($absTarget)) {
                    $bkFile = $bkDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                    if (!is_dir(dirname($bkFile))) {
                        @mkdir(dirname($bkFile), 0750, true);
                    }
                    @copy($absTarget, $bkFile);
                    $backedUp[] = $rel;
                } else {
                    $added[] = $rel;
                }

                if (!is_dir($targetDir) && !@mkdir($targetDir, 0755, true) && !is_dir($targetDir)) {
                    $failed[] = $rel;
                    continue;
                }
                if (@file_put_contents($absTarget, $fileContents[$rel]) === false) {
                    $failed[] = $rel;
                    continue;
                }
                $updated[] = $rel;
            }

            // Hapus file usang yang sudah tidak ada di GitHub (dengan backup otomatis ke $bkDir agar bisa Rollback)
            $rootReal = realpath($projectRoot) ?: $projectRoot;
            foreach ($deleteTargets as $rel => $cf) {
                $absTarget = $projectRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                if (!is_file($absTarget)) {
                    continue;
                }
                $bkFile = $bkDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                if (!is_dir(dirname($bkFile))) {
                    @mkdir(dirname($bkFile), 0750, true);
                }
                @copy($absTarget, $bkFile);
                $backedUp[] = $rel;

                if (@unlink($absTarget)) {
                    $deleted[] = $rel;
                    // Hapus folder induk bila sekarang kosong
                    $parent = dirname($absTarget);
                    while ($parent !== '' && $parent !== $rootReal && str_starts_with($parent, $rootReal)) {
                        $items = @scandir($parent);
                        if (!is_array($items) || count($items) > 2) {
                            break;
                        }
                        if (!@rmdir($parent)) {
                            break;
                        }
                        $parent = dirname($parent);
                    }
                } else {
                    $failed[] = $rel;
                }
            }

            file_put_contents(
                $bkDir . DIRECTORY_SEPARATOR . 'manifest.json',
                (string) json_encode([
                    'id'         => $bkId,
                    'created_at' => date('Y-m-d H:i:s') . ' WIB',
                    'repo'       => $cfg['gh_repo_url'],
                    'branch'     => $check['branch'],
                    'target_sha' => $sha,
                    'target_msg' => $check['latest_msg'],
                    'backed_up'  => $backedUp,
                    'added'      => $added,
                    'updated'    => $updated,
                    'deleted'    => $deleted,
                    'failed'     => $failed,
                ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)
            );

            $doneCnt   = count($updated) + count($deleted);
            $remainCnt = max(0, count($check['changed_files']) - $doneCnt);
            updSaveConfig([
                'gh_last_sha'      => $sha,
                'gh_last_msg'      => substr($check['latest_msg'], 0, 180),
                'gh_last_updated'  => date('Y-m-d H:i:s') . ' WIB',
                'gh_last_file_cnt' => (string) $doneCnt,
                'gh_auto_ts'       => (string) time(),
                'gh_auto_cnt'      => (string) $remainCnt,
            ]);

            if (function_exists('opcache_reset')) {
                @opcache_reset();
            }

            $msgParts = [];
            if (!empty($updated)) {
                $msgParts[] = count($updated) . ' file diperbarui';
            }
            if (!empty($deleted)) {
                $msgParts[] = count($deleted) . ' file usang dihapus';
            }
            $msg = 'Pembaruan berhasil dipasang! (' . implode(', ', $msgParts ?: ['selesai']) . ', backup otomatis: ' . $bkId . ').';
            if (!empty($failed)) {
                $msg .= ' ' . count($failed) . ' gagal diproses (cek izin folder).';
            }

            updJsonOut([
                'ok'        => empty($failed) || !empty($updated) || !empty($deleted),
                'message'   => $msg,
                'backup_id' => $bkId,
                'updated'   => $updated,
                'deleted'   => $deleted,
                'failed'    => $failed,
                'backups'   => updListBackups($backupBase),
            ]);
        }

        if ($ajaxAct === 'rollback') {
            $bkId = basename(trim((string) ($in['backup_id'] ?? '')));
            if (!preg_match('/^update-\d{8}-\d{6}$/', $bkId)) {
                throw new InvalidArgumentException('ID backup tidak valid.');
            }
            $bkDir = $backupBase . DIRECTORY_SEPARATOR . $bkId;
            $mf    = $bkDir . DIRECTORY_SEPARATOR . 'manifest.json';
            if (!is_dir($bkDir) || !is_file($mf)) {
                throw new RuntimeException('Folder backup tidak ditemukan.');
            }
            $meta = json_decode((string) file_get_contents($mf), true);
            if (!is_array($meta)) {
                throw new RuntimeException('Manifest backup rusak.');
            }

            $restored = 0;
            foreach ((array) ($meta['backed_up'] ?? []) as $relRaw) {
                $rel = updCleanRelPath((string) $relRaw);
                if ($rel === null || updIsProtectedPath($rel)) {
                    continue;
                }
                $src = $bkDir . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                $dst = $projectRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $rel);
                if (is_file($src)) {
                    if (!is_dir(dirname($dst))) {
                        @mkdir(dirname($dst), 0755, true);
                    }
                    if (@copy($src, $dst)) {
                        $restored++;
                    }
                }
            }

            updSaveConfig(['gh_auto_ts' => '0']);
            if (function_exists('opcache_reset')) {
                @opcache_reset();
            }

            updJsonOut([
                'ok'      => true,
                'message' => "Rollback berhasil! {$restored} file dikembalikan dari backup {$bkId}.",
                'backups' => updListBackups($backupBase),
            ]);
        }

        if ($ajaxAct === 'delete_backup') {
            $bkId = basename(trim((string) ($in['backup_id'] ?? '')));
            if (!preg_match('/^update-\d{8}-\d{6}$/', $bkId)) {
                throw new InvalidArgumentException('ID backup tidak valid.');
            }
            $bkDir = $backupBase . DIRECTORY_SEPARATOR . $bkId;
            if (is_dir($bkDir)) {
                updRemoveDirRecursive($bkDir);
            }
            updJsonOut([
                'ok'      => true,
                'message' => "Backup {$bkId} dihapus.",
                'backups' => updListBackups($backupBase),
            ]);
        }

        updJsonOut(['ok' => false, 'message' => 'Aksi tidak dikenal.'], 400);
    } catch (Throwable $e) {
        updJsonOut(['ok' => false, 'message' => $e->getMessage()], 400);
    }
}

$cfg        = updLoadConfig();
$backups    = updListBackups($backupBase);
$isWritable = is_writable($projectRoot);

$pageTitle = 'Pembaruan Sistem';
require_once __DIR__ . '/../../../partials/layout.php';
?>
<style>
.upd-hero {
    background: linear-gradient(135deg, #0f172a 0%, #1e293b 100%);
    color: #ffffff;
    border-radius: 18px;
    padding: 22px 24px;
    box-shadow: 0 16px 36px -16px rgba(15, 23, 42, .4);
    margin-bottom: 16px;
}
.upd-hero.has-upd {
    background: linear-gradient(135deg, #1e3a8a 0%, #0284c7 100%);
}
.upd-hero.is-ok {
    background: linear-gradient(135deg, #064e3b 0%, #059669 100%);
}
.upd-hero-top {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
}
.upd-hero-title { font-size: 1.3rem; font-weight: 900; margin: 0 0 4px; }
.upd-hero-sub   { font-size: .86rem; opacity: .9; margin: 0; }
.upd-ver-pill {
    display: inline-block;
    padding: 3px 10px;
    border-radius: 999px;
    background: rgba(255,255,255,.18);
    font-size: 11.5px;
    font-weight: 800;
    margin-bottom: 8px;
}
.upd-mod-chips {
    display: flex;
    flex-wrap: wrap;
    gap: 7px;
    margin-top: 12px;
}
.upd-mod-chip {
    background: rgba(255,255,255,.16);
    border: 1px solid rgba(255,255,255,.25);
    color: #ffffff;
    padding: 4px 10px;
    border-radius: 999px;
    font-size: 12px;
    font-weight: 700;
}
.upd-card {
    background: var(--th-card, #ffffff);
    border: 1px solid var(--th-border, #e2e8f0);
    border-radius: 15px;
    color: var(--th-text, #0f172a);
    box-shadow: var(--th-shadow, 0 8px 22px -14px rgba(15, 23, 42, .14));
}
.upd-details-toggle {
    display: inline-flex;
    align-items: center;
    gap: 6px;
    background: var(--th-card2, #f1f5f9);
    border: 1px solid var(--th-border, #cbd5e1);
    color: var(--th-text, #334155);
    padding: 6px 12px;
    border-radius: 9px;
    font-size: 12px;
    font-weight: 700;
    cursor: pointer;
}
.upd-file-row {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 10px;
    padding: 7px 12px;
    border-bottom: 1px solid var(--th-border, #f1f5f9);
    font-size: 12.5px;
}
.upd-file-row:last-child { border-bottom: 0; }
.upd-file-path { font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace; font-size: 12px; color: var(--th-text, #0f172a); word-break: break-all; }
.upd-badge-new { background: #dbeafe; color: #1d4ed8; font-size: 10px; font-weight: 800; padding: 2px 7px; border-radius: 999px; }
.upd-badge-mod { background: #fef3c7; color: #92400e; font-size: 10px; font-weight: 800; padding: 2px 7px; border-radius: 999px; }
.upd-badge-del { background: #fee2e2; color: #b91c1c; font-size: 10px; font-weight: 800; padding: 2px 7px; border-radius: 999px; }
.upd-commit-item { padding: 8px 0; border-bottom: 1px dashed var(--th-border, #e2e8f0); font-size: 12.5px; }
.upd-commit-item:last-child { border-bottom: 0; }
</style>

<div class="container-fluid py-3 upd-wrap">
    <!-- HERO STATUS UPDATE (GAYA APP PRO) -->
    <section class="upd-hero" id="upd-hero-card">
        <div class="upd-hero-top">
            <div>
                <span class="upd-ver-pill" id="upd-ver-pill">🔄 Memeriksa pembaruan otomatis...</span>
                <h3 class="upd-hero-title" id="upd-hero-title">Memeriksa Versi Terbaru...</h3>
                <p class="upd-hero-sub" id="upd-hero-sub">Menghubungi server pembaruan secara aman. Database &amp; pengaturan lokal Anda tetap terlindungi.</p>
                <div class="upd-mod-chips" id="upd-mod-chips"></div>
            </div>
            <div class="d-flex flex-wrap" style="gap:8px;">
                <button type="button" class="btn btn-light font-weight-bold d-none" id="btn-apply-gh" style="color:#0f172a;border-radius:10px;padding:9px 18px;">🚀 Perbarui Sekarang</button>
                <button type="button" class="btn btn-outline-light font-weight-bold" id="btn-check-gh" style="border-radius:10px;padding:9px 14px;">🔍 Cek Ulang</button>
            </div>
        </div>
    </section>

    <div id="upd-alert" class="alert d-none"></div>

    <?php if (!$isWritable): ?>
        <div class="alert alert-danger small">⚠️ Folder aplikasi tidak memiliki izin tulis (read-only). Pastikan permission folder web server mendukung tulis file sebelum melakukan update.</div>
    <?php endif; ?>

    <div class="row">
        <div class="col-lg-8 mb-3">
            <!-- RINGKASAN PEMBARUAN & DETAIL TEKNIS TERSEMBUNYI -->
            <div class="upd-card p-3 mb-3">
                <div class="d-flex flex-wrap align-items-center justify-content-between" style="gap:8px;">
                    <div>
                        <h6 class="font-weight-bold mb-0">📋 Catatan Rilis &amp; Riwayat Pembaruan</h6>
                        <small class="text-muted" id="upd-status-sub">
                            Update terakhir: <b><?= $cfg['gh_last_updated'] !== '' ? updEsc($cfg['gh_last_updated']) : 'Belum tercatat' ?></b>
                            <?= $cfg['gh_last_sha'] !== '' ? (' · Versi <code>' . updEsc(substr($cfg['gh_last_sha'], 0, 7)) . '</code>') : '' ?>
                        </small>
                    </div>
                    <button type="button" class="upd-details-toggle d-none" id="btn-toggle-tech">
                        ▸ Detail Teknis (<span id="upd-tech-cnt">0</span> file)
                    </button>
                </div>

                <!-- DETAIL FILE (TERSEMBUNYI SECARA DEFAULT SEPERTI APP PRO) -->
                <div id="upd-tech-wrap" class="mt-3 d-none">
                    <div class="d-flex align-items-center justify-content-between mb-2">
                        <small class="text-muted">File sistem &amp; dokumen internal otomatis disembunyikan; database SQLite &amp; folder <code>storage/</code> dilindungi.</small>
                        <label class="small font-weight-bold mb-0 text-nowrap" style="cursor:pointer;">
                            <input type="checkbox" id="upd-sel-all" checked> Pilih Semua
                        </label>
                    </div>
                    <div id="upd-diff-box" class="border rounded" style="max-height:320px;overflow-y:auto;background:#fcfdff;"></div>
                </div>

                <hr class="my-3">
                <div id="upd-commits-box" class="small text-muted">Memuat catatan rilis terbaru...</div>
            </div>

            <!-- RIWAYAT BACKUP & ROLLBACK -->
            <div class="upd-card p-3">
                <div class="d-flex align-items-center justify-content-between mb-2">
                    <h6 class="font-weight-bold mb-0">🛡️ Backup Otomatis &amp; Rollback</h6>
                    <small class="text-muted">Tersimpan aman sebelum setiap pembaruan</small>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm table-hover mb-0">
                        <thead class="thead-light">
                            <tr>
                                <th>Backup</th>
                                <th>Waktu (WIB)</th>
                                <th>Versi</th>
                                <th class="text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody id="upd-backup-tbody"></tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- PENGATURAN REPO (RINGKAS & BISA DILIPAT) -->
        <div class="col-lg-4 mb-3">
            <div class="upd-card p-3 mb-3">
                <h6 class="font-weight-bold mb-2">🛡️ Proteksi Sistem</h6>
                <ul class="small text-muted pl-3 mb-0" style="line-height:1.7;">
                    <li>Pemeriksaan update berjalan <b>otomatis</b> di latar belakang (notifikasi muncul di sidebar &amp; banner saat ada versi baru).</li>
                    <li>File dev/dokumentasi (<code>.md</code>, <code>.github</code>, <code>.vscode</code>, dll.) otomatis <b>disembunyikan</b>.</li>
                    <li>Database <code>storage/*.sqlite</code>, konfigurasi &amp; data pelanggan <b>tidak pernah tertimpa</b>.</li>
                    <li>Backup otomatis dibuat sebelum update sehingga bisa <b>Rollback 1-klik</b>.</li>
                </ul>
            </div>

            <div class="upd-card p-3">
                <div class="d-flex align-items-center justify-content-between" style="cursor:pointer;" id="btn-toggle-cfg">
                    <h6 class="font-weight-bold mb-0">⚙️ Pengaturan Repository</h6>
                    <span class="small text-primary font-weight-bold" id="cfg-toggle-lbl">Buka ▾</span>
                </div>
                <div id="upd-cfg-wrap" class="mt-3 d-none">
                    <form id="upd-cfg-form">
                        <div class="form-group mb-2">
                            <label class="small font-weight-bold mb-1">URL Repository GitHub</label>
                            <input type="text" class="form-control form-control-sm" id="cfg-repo" name="gh_repo_url" value="<?= updEsc($cfg['gh_repo_url']) ?>" required>
                        </div>
                        <div class="form-group mb-2">
                            <label class="small font-weight-bold mb-1">Branch (kosong = default)</label>
                            <input type="text" class="form-control form-control-sm" id="cfg-branch" name="gh_branch" value="<?= updEsc($cfg['gh_branch']) ?>" placeholder="main / master">
                        </div>
                        <div class="form-group mb-2">
                            <label class="small font-weight-bold mb-1">GitHub Token / PAT (jika repo Private)</label>
                            <input type="password" class="form-control form-control-sm" id="cfg-token" name="gh_token" placeholder="<?= $cfg['gh_token'] !== '' ? '•••••• (tersimpan)' : 'ghp_xxxxxxxx (opsional)' ?>">
                            <?php if ($cfg['gh_token'] !== ''): ?>
                                <label class="small text-danger mt-1 mb-0" style="cursor:pointer;">
                                    <input type="checkbox" id="cfg-clear-token"> Hapus token tersimpan
                                </label>
                            <?php endif; ?>
                        </div>
                        <button type="submit" class="btn btn-sm btn-primary btn-block font-weight-bold">💾 Simpan Pengaturan</button>
                    </form>
                </div>
            </div>
        </div>
    </div>
</div>

<script>
const UPD_URL  = <?= json_encode(URL_UPDATE, JSON_UNESCAPED_SLASHES) ?>;
const UPD_CSRF = <?= json_encode($csrfToken) ?>;
let lastCheckData = null;
let backupsList   = <?= json_encode($backups, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;

function uEsc(v) {
    return String(v == null ? '' : v).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
}

function showUpdAlert(msg, type = 'info') {
    const el = document.getElementById('upd-alert');
    el.className = 'alert alert-' + type;
    el.textContent = msg;
}

function fmtBytes(b) {
    const n = Number(b) || 0;
    if (n >= 1024 * 1024) return (n / (1024 * 1024)).toFixed(2) + ' MB';
    if (n >= 1024) return (n / 1024).toFixed(1) + ' KB';
    return n + ' B';
}

function renderBackups(list) {
    backupsList = Array.isArray(list) ? list : [];
    const tb = document.getElementById('upd-backup-tbody');
    if (!backupsList.length) {
        tb.innerHTML = '<tr><td colspan="4" class="text-center text-muted py-3 small">Belum ada riwayat backup.</td></tr>';
        return;
    }
    tb.innerHTML = backupsList.map(b => `
        <tr>
            <td><code>${uEsc(b.id)}</code></td>
            <td class="small">${uEsc(b.created_at)}</td>
            <td class="small"><code>${uEsc(b.target_sha || '-')}</code></td>
            <td class="text-right text-nowrap">
                <button type="button" class="btn btn-sm btn-outline-warning font-weight-bold" onclick="doRollback('${uEsc(b.id)}')">↺ Rollback</button>
                <button type="button" class="btn btn-sm btn-outline-danger" onclick="doDeleteBackup('${uEsc(b.id)}')">🗑️</button>
            </td>
        </tr>
    `).join('');
}

async function checkGitHubUpdate() {
    const btn      = document.getElementById('btn-check-gh');
    const hero     = document.getElementById('upd-hero-card');
    const pill     = document.getElementById('upd-ver-pill');
    const title    = document.getElementById('upd-hero-title');
    const sub      = document.getElementById('upd-hero-sub');
    const chips    = document.getElementById('upd-mod-chips');
    const applyBtn = document.getElementById('btn-apply-gh');
    const techBtn  = document.getElementById('btn-toggle-tech');
    const techWrap = document.getElementById('upd-tech-wrap');
    const diffBox  = document.getElementById('upd-diff-box');

    btn.disabled = true;
    btn.textContent = '⏳ Memeriksa...';
    pill.textContent = '🔄 Memeriksa pembaruan...';

    try {
        const res  = await fetch(`${UPD_URL}?ajax=check`, { cache: 'no-store' });
        const json = await res.json();
        if (!res.ok || !json.ok) throw new Error(json.message || 'Gagal memeriksa pembaruan.');
        lastCheckData = json.data;
        renderBackups(json.backups || backupsList);

        const d = json.data;
        const files = d.changed_files || [];
        const mods  = d.modules || [];

        // Sinkronkan badge sidebar langsung (submenu & parent Settings)
        ['sidebar-update-badge', 'sidebar-setting-update-badge'].forEach(bid => {
            const sbBadge = document.getElementById(bid);
            if (!sbBadge) return;
            if (files.length > 0) {
                sbBadge.textContent = String(files.length);
                sbBadge.style.display = 'inline-block';
            } else {
                sbBadge.style.display = 'none';
            }
        });

        // Render catatan rilis (5 commit terakhir, ekstrak tag vX.Y.Z bila ada)
        document.getElementById('upd-commits-box').innerHTML = (d.recent_commits || []).map(c => {
            const vm = String(c.message || '').match(/\b(v\d+\.\d+\.\d+(?:-[A-Za-z0-9.]+)?)\b/i);
            const verTag = vm ? `<span class="badge badge-primary mr-1">${uEsc(vm[1])}</span>` : '';
            return `
            <div class="upd-commit-item">
                <div class="font-weight-bold text-dark">${verTag}${uEsc(c.message)}</div>
                <div class="text-muted">Build <code>${uEsc(c.sha)}</code> · ${uEsc(c.date)}</div>
            </div>`;
        }).join('') || 'Tidak ada catatan rilis.';

        const locVer = d.local_version || '';
        const remVer = d.remote_version || '';
        const verSummary = locVer
            ? (remVer && remVer !== locVer ? `${locVer} → ${remVer}` : `${locVer} (${d.latest_short})`)
            : d.latest_short;

        document.getElementById('upd-status-sub').innerHTML =
            `Terpasang: <b>${uEsc(locVer || d.latest_short)}</b> · Branch <b>${uEsc(d.branch)}</b> · Dicek: <b>${uEsc(d.checked_at)}</b>`;

        if (!files.length) {
            hero.className   = 'upd-hero is-ok';
            pill.textContent = `✅ Versi Terbaru · ${locVer || d.latest_short}`;
            title.textContent = 'Sistem Anda Sudah Versi Terbaru';
            sub.textContent   = `Rilis terakhir (${d.latest_date}): "${d.latest_msg}"`;
            chips.innerHTML   = '';
            applyBtn.classList.add('d-none');
            techBtn.classList.add('d-none');
            techWrap.classList.add('d-none');
        } else {
            hero.className   = 'upd-hero has-upd';
            pill.textContent = `🔔 Pembaruan Tersedia · ${verSummary}`;
            title.textContent = `Tersedia Pembaruan Sistem (${mods.length} Modul)`;
            sub.textContent   = `Catatan rilis (${d.latest_date}): "${d.latest_msg}"`;
            chips.innerHTML   = mods.map(m => `<span class="upd-mod-chip">${uEsc(m.label)} (${m.count})</span>`).join('');
            applyBtn.classList.remove('d-none');

            // Detail teknis tetap terlipat rapi secara default
            document.getElementById('upd-tech-cnt').textContent = String(files.length);
            techBtn.classList.remove('d-none');
            techWrap.classList.add('d-none');
            techBtn.innerHTML = `▸ Detail Teknis (<span id="upd-tech-cnt">${files.length}</span> file)`;

            diffBox.innerHTML = files.map(f => `
                <label class="upd-file-row mb-0" style="cursor:pointer;">
                    <div class="d-flex align-items-center" style="gap:8px;min-width:0;">
                        <input type="checkbox" class="upd-file-chk" value="${uEsc(f.path)}" checked>
                        <span class="upd-file-path">${uEsc(f.path)}</span>
                    </div>
                    <div class="d-flex align-items-center text-nowrap" style="gap:6px;">
                        <small class="text-muted">${fmtBytes(f.size)}</small>
                        <span class="${f.status === 'new' ? 'upd-badge-new' : (f.status === 'deleted' ? 'upd-badge-del' : 'upd-badge-mod')}">${f.status === 'new' ? 'BARU' : (f.status === 'deleted' ? 'HAPUS' : 'UPDATE')}</span>
                    </div>
                </label>
            `).join('');
            document.getElementById('upd-sel-all').checked = true;
        }
    } catch (err) {
        hero.className    = 'upd-hero';
        pill.textContent  = '⚠️ Tidak Dapat Memeriksa';
        title.textContent = 'Gagal Menghubungi Server Pembaruan';
        sub.textContent   = err.message;
        chips.innerHTML   = '';
        applyBtn.classList.add('d-none');
        techBtn.classList.add('d-none');
        showUpdAlert(err.message, 'danger');
    } finally {
        btn.disabled = false;
        btn.textContent = '🔍 Cek Ulang';
    }
}

document.getElementById('btn-check-gh').addEventListener('click', checkGitHubUpdate);

document.getElementById('btn-toggle-tech').addEventListener('click', () => {
    const wrap = document.getElementById('upd-tech-wrap');
    const btn  = document.getElementById('btn-toggle-tech');
    const isHidden = wrap.classList.toggle('d-none');
    const cnt = lastCheckData ? (lastCheckData.changed_count || 0) : 0;
    btn.innerHTML = `${isHidden ? '▸' : '▾'} Detail Teknis (<span id="upd-tech-cnt">${cnt}</span> file)`;
});

document.getElementById('btn-toggle-cfg').addEventListener('click', () => {
    const wrap = document.getElementById('upd-cfg-wrap');
    const lbl  = document.getElementById('cfg-toggle-lbl');
    const isHidden = wrap.classList.toggle('d-none');
    lbl.textContent = isHidden ? 'Buka ▾' : 'Tutup ▴';
});

document.getElementById('upd-sel-all').addEventListener('change', (e) => {
    document.querySelectorAll('.upd-file-chk').forEach(c => { c.checked = e.target.checked; });
});

document.getElementById('btn-apply-gh').addEventListener('click', async () => {
    const selected = Array.from(document.querySelectorAll('.upd-file-chk:checked')).map(c => c.value);
    if (!selected.length) {
        showUpdAlert('Tidak ada komponen yang dipilih untuk diperbarui.', 'warning');
        return;
    }
    if (!confirm(`Pasang pembaruan sistem sekarang?\n\nBackup otomatis akan dibuat sebelum pembaruan, dan seluruh database pelanggan tetap aman.`)) {
        return;
    }
    const btn = document.getElementById('btn-apply-gh');
    btn.disabled = true;
    btn.textContent = '⏳ Memasang Pembaruan...';
    try {
        const res = await fetch(`${UPD_URL}?ajax=apply`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': UPD_CSRF },
            body: JSON.stringify({ csrf: UPD_CSRF, files: selected })
        });
        const json = await res.json();
        if (!res.ok || !json.ok) throw new Error(json.message || 'Gagal memasang pembaruan.');
        renderBackups(json.backups || backupsList);
        showUpdAlert('✅ ' + json.message, 'success');
        await checkGitHubUpdate();
    } catch (err) {
        showUpdAlert('⚠️ ' + err.message, 'danger');
    } finally {
        btn.disabled = false;
        btn.textContent = '🚀 Perbarui Sekarang';
    }
});

document.getElementById('upd-cfg-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const payload = {
        csrf: UPD_CSRF,
        gh_repo_url: document.getElementById('cfg-repo').value.trim(),
        gh_branch: document.getElementById('cfg-branch').value.trim(),
        gh_token: document.getElementById('cfg-token').value.trim(),
        clear_token: !!document.getElementById('cfg-clear-token')?.checked
    };
    try {
        const res = await fetch(`${UPD_URL}?ajax=save_config`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': UPD_CSRF },
            body: JSON.stringify(payload)
        });
        const json = await res.json();
        if (!res.ok || !json.ok) throw new Error(json.message || 'Gagal menyimpan pengaturan.');
        showUpdAlert('✅ ' + json.message, 'success');
        await checkGitHubUpdate();
    } catch (err) {
        showUpdAlert('⚠️ ' + err.message, 'danger');
    }
});

async function doRollback(bkId) {
    if (!confirm(`Kembalikan sistem ke backup (${bkId})?`)) return;
    try {
        const res = await fetch(`${UPD_URL}?ajax=rollback`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': UPD_CSRF },
            body: JSON.stringify({ csrf: UPD_CSRF, backup_id: bkId })
        });
        const json = await res.json();
        if (!res.ok || !json.ok) throw new Error(json.message || 'Rollback gagal.');
        renderBackups(json.backups || backupsList);
        showUpdAlert('✅ ' + json.message, 'success');
        await checkGitHubUpdate();
    } catch (err) {
        showUpdAlert('⚠️ ' + err.message, 'danger');
    }
}

async function doDeleteBackup(bkId) {
    if (!confirm(`Hapus folder backup ${bkId}?`)) return;
    try {
        const res = await fetch(`${UPD_URL}?ajax=delete_backup`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', 'X-CSRF-Token': UPD_CSRF },
            body: JSON.stringify({ csrf: UPD_CSRF, backup_id: bkId })
        });
        const json = await res.json();
        if (!res.ok || !json.ok) throw new Error(json.message || 'Gagal menghapus backup.');
        renderBackups(json.backups || backupsList);
        showUpdAlert('✅ ' + json.message, 'info');
    } catch (err) {
        showUpdAlert('⚠️ ' + err.message, 'danger');
    }
}

renderBackups(backupsList);
// Periksa update secara otomatis begitu halaman dibuka
checkGitHubUpdate();
</script>

</div><!-- /#main-content -->
</body>
</html>
