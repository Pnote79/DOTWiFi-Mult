<?php
declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
set_time_limit(180);
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';
require_once __DIR__ . '/../../../../db/routers.php';
require_once __DIR__ . '/../../../../db/backup.php';
require_once __DIR__ . '/../../../../db/storage_sync.php';
require_once __DIR__ . '/../../../../db/mikrotik_backup.php';

session_ensure();

if (($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ' . URL_LOGIN);
    exit;
}

if (!routerIsCurrentUserSuperAdmin()) {
    if (isset($_GET['ajax']) || isset($_POST['ajax'])) {
        header('Content-Type: application/json; charset=utf-8');
        http_response_code(403);
        echo json_encode(['ok' => false, 'message' => 'Hanya Super Admin yang dapat mengelola Backup & Restore Database.']);
        exit;
    }
    header('Location: ' . URL_HOME);
    exit;
}

function bkpEsc(mixed $v): string
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

if (empty($_SESSION['csrf_backup'])) {
    $_SESSION['csrf_backup'] = bin2hex(random_bytes(24));
}
$csrfToken = (string) $_SESSION['csrf_backup'];

/* ---------- AJAX AUTO-TICK HARIAN & AUTO-SYNC STORAGE SAAT BERUBAH ---------- */
if (($_GET['ajax'] ?? '') === 'auto_tick') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $res = backupRunScheduledIfDue('auto_web', false);
        echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'ran' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

if (($_GET['ajax'] ?? '') === 'sync_tick') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $res = storageSyncRunIfChanged('server_web', false);
        echo json_encode($res, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $e) {
        echo json_encode(['ok' => false, 'changed' => false, 'error' => $e->getMessage()]);
    }
    exit;
}

if (($_GET['ajax'] ?? '') === 'mt_txt_get') {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store');
    try {
        $row = mtBackupFindById((int) ($_GET['id'] ?? 0));
        if (!$row) {
            http_response_code(404);
            echo json_encode(['ok' => false, 'message' => 'Backup TXT tidak ditemukan.']);
            exit;
        }
        echo json_encode(['ok' => true, 'item' => $row], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } catch (Throwable $e) {
        http_response_code(500);
        echo json_encode(['ok' => false, 'message' => $e->getMessage()]);
    }
    exit;
}

/* ---------- DOWNLOAD FILE STORAGE (.sqlite) SATUAN UNTUK EDIT / RESTORE ---------- */
if (isset($_GET['download_storage'])) {
    try {
        $base = basename(trim((string) $_GET['download_storage']));
        if (!preg_match('/^[A-Za-z0-9._\-]+\.sqlite$/', $base)) {
            throw new RuntimeException('Nama file database tidak valid.');
        }
        $full = backupStorageDir() . '/' . $base;
        if (!is_file($full)) {
            throw new RuntimeException('File database ' . $base . ' tidak ditemukan.');
        }
        $bin = backupSnapshotSqliteBinary($full);
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/x-sqlite3');
        header('Content-Disposition: attachment; filename="' . $base . '"');
        header('Content-Length: ' . (string) strlen($bin));
        header('Cache-Control: no-store');
        echo $bin;
        exit;
    } catch (Throwable $e) {
        $_SESSION['backup_flash'] = ['type' => 'danger', 'msg' => $e->getMessage()];
        header('Location: ' . URL_BACKUP);
        exit;
    }
}

/* ---------- DOWNLOAD BACKUP MIKROTIK (.txt) DARI storage/mikrotik.sqlite ---------- */
if (isset($_GET['download_mt_txt'])) {
    try {
        $row = mtBackupFindById((int) $_GET['download_mt_txt']);
        if (!$row) {
            throw new RuntimeException('Backup MikroTik TXT tidak ditemukan.');
        }
        $fname = preg_replace('/[^A-Za-z0-9._\-]/', '_', (string) ($row['filename'] ?? 'mikrotik.txt')) ?: 'mikrotik.txt';
        $txt   = (string) ($row['content'] ?? '');
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: text/plain; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $fname . '"');
        header('Content-Length: ' . (string) strlen($txt));
        header('Cache-Control: no-store');
        echo $txt;
        exit;
    } catch (Throwable $e) {
        $_SESSION['backup_flash'] = ['type' => 'danger', 'msg' => $e->getMessage()];
        header('Location: ' . URL_BACKUP);
        exit;
    }
}

/* ---------- DOWNLOAD BACKUP LANGSUNG (.zip) ---------- */
if (isset($_GET['download'])) {
    $target = trim((string) $_GET['download']);
    try {
        if ($target === 'live') {
            $cfg  = backupGetConfig();
            $arc  = backupCreateArchive('doitwifi-backup', $cfg['backup_mt_folder']);
            backupPruneLocal((int) ($cfg['backup_retain_local'] ?? 14));
            $path = $arc['path'];
            $name = $arc['filename'];
        } else {
            $base = basename($target);
            if (!preg_match('/^[A-Za-z0-9._\-]+\.zip$/', $base)) {
                throw new RuntimeException('Nama file backup tidak valid.');
            }
            $path = backupDir() . '/' . $base;
            $name = $base;
        }
        if (!is_file($path)) {
            throw new RuntimeException('File backup tidak ditemukan.');
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . $name . '"');
        header('Content-Length: ' . (string) filesize($path));
        header('Cache-Control: no-store');
        readfile($path);
        exit;
    } catch (Throwable $e) {
        $_SESSION['backup_flash'] = ['type' => 'danger', 'msg' => $e->getMessage()];
        header('Location: ' . URL_BACKUP);
        exit;
    }
}

$flash = $_SESSION['backup_flash'] ?? null;
unset($_SESSION['backup_flash']);

$scheme  = ((!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off')
    || strtolower((string) ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '')) === 'https') ? 'https' : 'http';
$hostHdr = trim((string) ($_SERVER['HTTP_HOST'] ?? 'localhost'));
$rootUrl = defined('ROOT_URL') ? rtrim((string) ROOT_URL, '/') : '';

/* ---------- POST ACTIONS ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $sentCsrf = (string) ($_POST['csrf'] ?? '');
    $act      = trim((string) ($_POST['action'] ?? ''));

    try {
        if (!hash_equals($csrfToken, $sentCsrf)) {
            throw new RuntimeException('Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.');
        }

        $cfg = backupGetConfig();

        if ($act === 'save_settings') {
            $pairs = [
                'backup_auto_enabled'    => isset($_POST['backup_auto_enabled']) ? '1' : '0',
                'backup_schedule_time'   => preg_match('/^\d{2}:\d{2}$/', (string) ($_POST['backup_schedule_time'] ?? ''))
                    ? (string) $_POST['backup_schedule_time'] : '00:00',
                'backup_retain_local'    => (string) max(1, min(180, (int) ($_POST['backup_retain_local'] ?? 14))),
                'backup_retain_mikrotik' => (string) max(1, min(60, (int) ($_POST['backup_retain_mikrotik'] ?? 7))),
                'backup_mt_enabled'      => isset($_POST['backup_mt_enabled']) ? '1' : '0',
                'backup_mt_folder'       => backupSanitizeFolder((string) ($_POST['backup_mt_folder'] ?? 'doitwifi.backups'), 'doitwifi.backups'),
                'backup_mt_ftp_host'     => trim((string) ($_POST['backup_mt_ftp_host'] ?? '')),
                'backup_mt_ftp_port'     => (string) max(1, min(65535, (int) ($_POST['backup_mt_ftp_port'] ?? 21))),
                'backup_mt_ftp_user'     => trim((string) ($_POST['backup_mt_ftp_user'] ?? '')),
                'backup_email_enabled'   => isset($_POST['backup_email_enabled']) ? '1' : '0',
                'backup_email_to'        => trim((string) ($_POST['backup_email_to'] ?? '')),
                'backup_email_folder'    => backupSanitizeFolder((string) ($_POST['backup_email_folder'] ?? 'doitwifi.backups'), 'doitwifi.backups'),
                'backup_smtp_host'       => trim((string) ($_POST['backup_smtp_host'] ?? '')),
                'backup_smtp_port'       => (string) max(1, min(65535, (int) ($_POST['backup_smtp_port'] ?? 587))),
                'backup_smtp_secure'     => in_array(strtolower((string) ($_POST['backup_smtp_secure'] ?? 'tls')), ['tls', 'ssl', 'none'], true)
                    ? strtolower((string) $_POST['backup_smtp_secure']) : 'tls',
                'backup_smtp_user'       => trim((string) ($_POST['backup_smtp_user'] ?? '')),
                'backup_smtp_from'       => trim((string) ($_POST['backup_smtp_from'] ?? '')),
                'backup_imap_enabled'    => isset($_POST['backup_imap_enabled']) ? '1' : '0',
                'backup_imap_host'       => trim((string) ($_POST['backup_imap_host'] ?? '')),
                'backup_imap_port'       => (string) max(1, min(65535, (int) ($_POST['backup_imap_port'] ?? 993))),
                'backup_tg_notify'       => isset($_POST['backup_tg_notify']) ? '1' : '0',
            ];

            $newMtPass = (string) ($_POST['backup_mt_ftp_pass'] ?? '');
            if ($newMtPass !== '') {
                $pairs['backup_mt_ftp_pass'] = $newMtPass;
            }
            $newSmtpPass = (string) ($_POST['backup_smtp_pass'] ?? '');
            if ($newSmtpPass !== '') {
                $pairs['backup_smtp_pass'] = $newSmtpPass;
            }
            if (isset($_POST['regen_cron_key'])) {
                $pairs['backup_cron_key'] = bin2hex(random_bytes(16));
            }

            backupSaveSettings($pairs);
            $_SESSION['backup_flash'] = ['type' => 'success', 'msg' => 'Pengaturan Auto-Backup berhasil disimpan.'];
        } elseif ($act === 'run_backup') {
            $res   = backupExecuteFull('manual');
            $parts = ['Arsip lokal: ' . $res['archive']['filename'] . ' (' . backupFormatBytes((int) $res['archive']['size']) . ')'];
            if (($cfg['backup_mt_enabled'] ?? '1') === '1') {
                $parts[] = 'MikroTik: ' . (!empty($res['mikrotik']['ok']) ? '✅ ' : '❌ ') . $res['mikrotik']['msg'];
            }
            if (($cfg['backup_email_enabled'] ?? '0') === '1') {
                $parts[] = 'Email: ' . (!empty($res['email']['ok']) ? '✅ ' : '❌ ') . $res['email']['msg'];
            }
            $_SESSION['backup_flash'] = ['type' => 'success', 'msg' => implode(' · ', $parts)];
        } elseif ($act === 'restore_upload') {
            if (empty($_FILES['backup_file']['tmp_name']) || (int) ($_FILES['backup_file']['error'] ?? 1) !== UPLOAD_ERR_OK) {
                throw new RuntimeException('Pilih file .zip atau .sqlite yang valid untuk direstore.');
            }
            $res = backupRestoreFromFile((string) $_FILES['backup_file']['tmp_name'], (string) ($_FILES['backup_file']['name'] ?? 'backup.zip'));
            $_SESSION['backup_flash'] = [
                'type' => 'success',
                'msg'  => 'Restore berhasil! Database dipulihkan: ' . implode(', ', $res['restored'])
                    . ' · Snapshot pengaman otomatis: ' . $res['safety_backup'],
            ];
        } elseif ($act === 'restore_local') {
            $base = basename((string) ($_POST['filename'] ?? ''));
            if (!preg_match('/^[A-Za-z0-9._\-]+\.zip$/', $base)) {
                throw new RuntimeException('Nama arsip tidak valid.');
            }
            $path = backupDir() . '/' . $base;
            $res  = backupRestoreFromFile($path, $base);
            $_SESSION['backup_flash'] = [
                'type' => 'success',
                'msg'  => 'Restore dari ' . $base . ' berhasil! (' . implode(', ', $res['restored']) . ') · Pengaman: ' . $res['safety_backup'],
            ];
        } elseif ($act === 'upload_mt_local') {
            $base = basename((string) ($_POST['filename'] ?? ''));
            if (!preg_match('/^[A-Za-z0-9._\-]+\.zip$/', $base)) {
                throw new RuntimeException('Nama arsip tidak valid.');
            }
            $r = backupUploadToMikrotik(backupDir() . '/' . $base, $cfg);
            $_SESSION['backup_flash'] = ['type' => !empty($r['ok']) ? 'success' : 'danger', 'msg' => (string) $r['msg']];
        } elseif ($act === 'send_email_local') {
            $base = basename((string) ($_POST['filename'] ?? ''));
            if (!preg_match('/^[A-Za-z0-9._\-]+\.zip$/', $base)) {
                throw new RuntimeException('Nama arsip tidak valid.');
            }
            $r = backupSendToEmail(backupDir() . '/' . $base, $cfg, false);
            $_SESSION['backup_flash'] = ['type' => !empty($r['ok']) ? 'success' : 'danger', 'msg' => (string) $r['msg']];
        } elseif ($act === 'delete_local') {
            $base = basename((string) ($_POST['filename'] ?? ''));
            if (!preg_match('/^[A-Za-z0-9._\-]+\.zip$/', $base)) {
                throw new RuntimeException('Nama arsip tidak valid.');
            }
            @unlink(backupDir() . '/' . $base);
            $_SESSION['backup_flash'] = ['type' => 'success', 'msg' => 'Arsip lokal ' . $base . ' dihapus.'];
        } elseif ($act === 'test_mt') {
            $r = backupTestMikrotikFtp($cfg);
            $_SESSION['backup_flash'] = ['type' => !empty($r['ok']) ? 'success' : 'danger', 'msg' => (string) $r['msg']];
        } elseif ($act === 'test_email') {
            $r = backupSendToEmail(null, $cfg, true);
            $_SESSION['backup_flash'] = ['type' => !empty($r['ok']) ? 'success' : 'danger', 'msg' => (string) $r['msg']];
        } elseif ($act === 'install_mt_scheduler') {
            $cronUrl = $scheme . '://' . $hostHdr . $rootUrl . '/cron_backup.php?key=' . rawurlencode($cfg['backup_cron_key']) . '&force=1';
            $r       = backupInstallMikrotikScheduler($cronUrl, $cfg['backup_schedule_time']);
            $_SESSION['backup_flash'] = ['type' => !empty($r['ok']) ? 'success' : 'danger', 'msg' => (string) $r['msg']];
        } elseif ($act === 'save_sync') {
            $syncCfg = storageSyncGetConfig();
            if (!storageSyncIsUploaderAllowed($syncCfg)) {
                throw new RuntimeException('Hanya pengupload (Super Admin pemilik) yang boleh mengubah konfigurasi Private Storage Sync.');
            }
            $repoNorm = storageSyncNormalizeRepo((string) ($_POST['sync_gh_repo'] ?? ''));
            $pairs = [
                'sync_enabled'      => isset($_POST['sync_enabled']) ? '1' : '0',
                'sync_gh_repo'      => $repoNorm,
                'sync_gh_branch'    => preg_replace('/[^A-Za-z0-9._\-\/]/', '', trim((string) ($_POST['sync_gh_branch'] ?? 'main'))) ?: 'main',
                'sync_gh_path'      => backupSanitizeFolder((string) ($_POST['sync_gh_path'] ?? 'doitwifi.backups'), 'doitwifi.backups'),
                'sync_encrypt'      => isset($_POST['sync_encrypt']) ? '1' : '0',
                'sync_mt_on_change' => isset($_POST['sync_mt_on_change']) ? '1' : '0',
                'sync_daily_only'   => isset($_POST['sync_daily_only']) ? '1' : '0',
                'sync_min_interval' => (string) max(15, min(3600, (int) ($_POST['sync_min_interval'] ?? 60))),
                'sync_owner_uid'    => (string) ((int) ($_SESSION['user_id'] ?? 0)),
                'sync_owner_user'   => (string) ($_SESSION['username'] ?? ''),
            ];
            $newTok = trim((string) ($_POST['sync_gh_token'] ?? ''));
            if ($newTok !== '') {
                $pairs['sync_gh_token'] = $newTok;
            }
            $newKey = trim((string) ($_POST['sync_enc_key'] ?? ''));
            if ($newKey !== '' && strlen($newKey) >= 16) {
                $pairs['sync_enc_key'] = $newKey;
            }
            backupSaveSettings($pairs);
            $_SESSION['backup_flash'] = ['type' => 'success', 'msg' => 'Pengaturan Auto-Upload Privat storage/ berhasil disimpan (dikunci ke pengupload: ' . $pairs['sync_owner_user'] . ').'];
        } elseif ($act === 'sync_check_repo') {
            $syncCfg = storageSyncGetConfig();
            $r = storageSyncEnsurePrivateRepo($syncCfg, true);
            $_SESSION['backup_flash'] = ['type' => !empty($r['ok']) ? 'success' : 'danger', 'msg' => (string) $r['msg']];
        } elseif ($act === 'sync_now') {
            $r = storageSyncRunIfChanged('manual', true);
            $_SESSION['backup_flash'] = [
                'type' => !empty($r['ok']) ? 'success' : 'danger',
                'msg'  => (string) ($r['message'] ?? ($r['reason'] ?? 'Selesai.')),
            ];
        } elseif ($act === 'sync_download_private') {
            $syncCfg = storageSyncGetConfig();
            if (!storageSyncIsUploaderAllowed($syncCfg)) {
                throw new RuntimeException('Akses ditolak: hanya pengupload yang dapat mengunduh arsip privat.');
            }
            $dl = storageSyncDownloadFromPrivateGithub($syncCfg);
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            header('Content-Type: application/zip');
            header('Content-Disposition: attachment; filename="doitwifi-private-storage-' . date('Ymd-His') . '.zip"');
            header('Content-Length: ' . (string) filesize($dl['path']));
            header('Cache-Control: no-store');
            readfile($dl['path']);
            @unlink($dl['path']);
            exit;
        } elseif ($act === 'sync_pull_restore') {
            $syncCfg = storageSyncGetConfig();
            if (!storageSyncIsUploaderAllowed($syncCfg)) {
                throw new RuntimeException('Akses ditolak: hanya pengupload yang dapat me-restore arsip privat.');
            }
            $dl = storageSyncDownloadFromPrivateGithub($syncCfg);
            try {
                $res = backupRestoreFromFile($dl['path'], 'private-storage.zip');
                $_SESSION['backup_flash'] = [
                    'type' => 'success',
                    'msg'  => 'Restore dari Private Cloud berhasil! (' . implode(', ', $res['restored']) . ') · Pengaman: ' . $res['safety_backup'],
                ];
            } finally {
                @unlink($dl['path']);
            }
        } elseif ($act === 'sync_install_mt_scheduler') {
            $syncCfg = storageSyncGetConfig();
            $syncUrl = $scheme . '://' . $hostHdr . $rootUrl . '/sync_storage.php?key=' . rawurlencode($syncCfg['sync_cron_key']);
            if (!function_exists('api')) {
                throw new RuntimeException('RouterOS API tidak tersedia.');
            }
            $name = 'doitwifi-storage-sync';
            $evt  = '/tool fetch url="' . str_replace('"', '', $syncUrl) . '" keep-result=no';
            $ex   = api('/system/scheduler/print', ['?name=' . $name]);
            if (!empty($ex[0]['.id'])) {
                api('/system/scheduler/set', [
                    '=.id=' . $ex[0]['.id'],
                    '=start-time=00:05:00',
                    '=interval=1d',
                    '=on-event=' . $evt,
                    '=disabled=no',
                    '=comment=DOiTWiFi Auto-Upload Privat storage/ (1x sehari)',
                ]);
            } else {
                api('/system/scheduler/add', [
                    '=name=' . $name,
                    '=start-time=00:05:00',
                    '=interval=1d',
                    '=on-event=' . $evt,
                    '=comment=DOiTWiFi Auto-Upload Privat storage/ (1x sehari)',
                ]);
            }
            $_SESSION['backup_flash'] = ['type' => 'success', 'msg' => 'Scheduler MikroTik "doitwifi-storage-sync" (1× sehari pukul 00:05 WIB) berhasil dipasang!'];
        } elseif ($act === 'mt_txt_capture') {
            $r = mtBackupCaptureFromRouter('manual', $cfg);
            $_SESSION['backup_flash'] = ['type' => !empty($r['ok']) ? 'success' : 'danger', 'msg' => (string) ($r['msg'] ?? 'Selesai.')];
        } elseif ($act === 'mt_txt_upload') {
            if (empty($_FILES['mt_txt_file']['tmp_name']) || (int) ($_FILES['mt_txt_file']['error'] ?? 1) !== UPLOAD_ERR_OK) {
                throw new RuntimeException('Pilih file .txt atau .rsc yang valid untuk disimpan ke storage/mikrotik.sqlite.');
            }
            $origName = (string) ($_FILES['mt_txt_file']['name'] ?? 'mikrotik.txt');
            $ext      = strtolower(pathinfo($origName, PATHINFO_EXTENSION));
            if (!in_array($ext, ['txt', 'rsc', 'cfg'], true)) {
                throw new RuntimeException('Format file harus .txt atau .rsc.');
            }
            $txt = (string) file_get_contents((string) $_FILES['mt_txt_file']['tmp_name']);
            if (trim($txt) === '') {
                throw new RuntimeException('Isi file backup MikroTik kosong.');
            }
            $saved = mtBackupSaveRecord([
                'router_id'   => defined('ROUTER_ID') ? (int) ROUTER_ID : 1,
                'router_name' => defined('ROUTER_NAME') && ROUTER_NAME !== '' ? (string) ROUTER_NAME : 'MikroTik',
                'router_host' => defined('ROUTER_HOST') ? (string) ROUTER_HOST : '',
                'filename'    => $origName,
                'content'     => $txt,
                'source'      => 'upload',
                'notes'       => trim((string) ($_POST['mt_txt_notes'] ?? 'Upload manual')),
            ]);
            $_SESSION['backup_flash'] = ['type' => 'success', 'msg' => 'File ' . $saved['filename'] . ' (' . backupFormatBytes((int) $saved['size_bytes']) . ') tersimpan ke storage/mikrotik.sqlite.'];
        } elseif ($act === 'mt_txt_save') {
            $id    = (int) ($_POST['mt_txt_id'] ?? 0);
            $fname = trim((string) ($_POST['mt_txt_filename'] ?? 'mikrotik.txt'));
            $cnt   = (string) ($_POST['mt_txt_content'] ?? '');
            $notes = trim((string) ($_POST['mt_txt_notes'] ?? ''));
            if ($id <= 0 || trim($cnt) === '') {
                throw new RuntimeException('ID atau isi teks backup tidak boleh kosong.');
            }
            mtBackupUpdateContent($id, $fname, $cnt, $notes);
            $_SESSION['backup_flash'] = ['type' => 'success', 'msg' => 'Perubahan isi ' . $fname . ' berhasil disimpan ke storage/mikrotik.sqlite.'];
        } elseif ($act === 'mt_txt_delete') {
            $id = (int) ($_POST['mt_txt_id'] ?? 0);
            mtBackupDelete($id);
            $_SESSION['backup_flash'] = ['type' => 'success', 'msg' => 'Entri backup MikroTik TXT #' . $id . ' dihapus dari mikrotik.sqlite.'];
        }
    } catch (Throwable $e) {
        $_SESSION['backup_flash'] = ['type' => 'danger', 'msg' => $e->getMessage()];
    }

    header('Location: ' . URL_BACKUP);
    exit;
}

$cfg          = backupGetConfig();
$syncCfg      = storageSyncGetConfig();
$syncIsOwner  = storageSyncIsUploaderAllowed($syncCfg);
mtBackupEnsureSchema();
$mtTxtList    = mtBackupList(20);
$dbs          = backupListDatabases();
$localArcs    = backupListLocalArchives();
$logs         = backupListLogs(12);
$mtFiles      = backupListMikrotikFiles($cfg);
$mtCreds      = backupResolveMikrotikCreds($cfg);
$totalDbBytes = array_sum(array_map(static fn(array $d): int => (int) $d['size'], $dbs));
$cronUrl      = $scheme . '://' . $hostHdr . $rootUrl . '/cron_backup.php?key=' . rawurlencode($cfg['backup_cron_key']) . '&force=1';
$cliCronCmd   = '0 0 * * * php ' . str_replace('\\', '/', backupRootDir()) . '/cron_backup.php --force';
$syncUrl      = $scheme . '://' . $hostHdr . $rootUrl . '/sync_storage.php?key=' . rawurlencode($syncCfg['sync_cron_key']);
$syncCronCmd  = '5 0 * * * php ' . str_replace('\\', '/', backupRootDir()) . '/sync_storage.php';
$syncWatchCmd = 'php ' . str_replace('\\', '/', backupRootDir()) . '/sync_storage.php --watch';

$pageTitle = 'Backup & Restore Database';
$extraHead = <<<'CSS'
.bkp-wrap { max-width: 1180px; margin: 0 auto; }
.bkp-hero {
    background: linear-gradient(130deg, #0f172a 0%, #1d4ed8 58%, #0284c7 100%);
    color: #fff;
    border-radius: 16px;
    padding: 20px 22px;
    margin-bottom: 18px;
    box-shadow: 0 12px 26px rgba(15, 23, 42, .22);
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 14px;
}
.bkp-hero h4 { margin: 0; font-weight: 800; font-size: 20px; }
.bkp-hero p  { margin: 4px 0 0; font-size: 13px; color: rgba(255,255,255,.85); }
.bkp-hero-btns { display: flex; flex-wrap: wrap; gap: 8px; }
.bkp-kpi {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 12px;
    margin-bottom: 18px;
}
@media (max-width: 900px) { .bkp-kpi { grid-template-columns: repeat(2, 1fr); } }
.bkp-kpi-card {
    background: var(--th-card, #fff);
    border: 1px solid var(--th-border, #e2e8f0);
    border-radius: 14px;
    padding: 14px 16px;
    box-shadow: var(--th-shadow, 0 4px 14px rgba(15,23,42,.05));
}
.bkp-kpi-lbl { font-size: 11px; font-weight: 700; text-transform: uppercase; letter-spacing: .4px; color: var(--th-muted, #64748b); }
.bkp-kpi-val { font-size: 17px; font-weight: 800; margin-top: 4px; color: var(--th-text, #0f172a); }
.bkp-kpi-sub { font-size: 11.5px; color: var(--th-muted, #64748b); margin-top: 2px; }
.bkp-card {
    background: var(--th-card, #fff);
    border: 1px solid var(--th-border, #e2e8f0);
    border-radius: 16px;
    padding: 18px 20px;
    margin-bottom: 16px;
    box-shadow: var(--th-shadow, 0 4px 14px rgba(15,23,42,.05));
}
.bkp-card h6 { font-weight: 800; margin: 0 0 12px; font-size: 15px; color: var(--th-text, #0f172a); }
.bkp-drop {
    border: 2px dashed var(--th-border, #cbd5e1);
    border-radius: 13px;
    padding: 16px;
    background: var(--th-card2, #f8fafc);
}
.bkp-code {
    font-family: ui-monospace, Consolas, monospace;
    font-size: 12px;
    background: var(--th-card2, #f8fafc);
    color: var(--th-text, #0f172a);
    border: 1px solid var(--th-border, #e2e8f0);
    border-radius: 9px;
    padding: 8px 10px;
    word-break: break-all;
}
.bkp-sec-title {
    font-size: 12px;
    font-weight: 800;
    text-transform: uppercase;
    letter-spacing: .5px;
    color: var(--th-accent, #2563eb);
    margin: 14px 0 8px;
    padding-bottom: 5px;
    border-bottom: 1px dashed var(--th-border, #e2e8f0);
}
CSS;

include __DIR__ . '/../../../partials/layout.php';
?>

<div class="bkp-wrap">
    <div class="bkp-hero">
        <div>
            <h4>💾 Backup &amp; Restore Database</h4>
            <p>Unduh &amp; pulihkan database SQLite, unggah otomatis ke MikroTik (<code><?= bkpEsc($cfg['backup_mt_folder']) ?></code>) &amp; Email (<code><?= bkpEsc($cfg['backup_email_folder']) ?></code>) setiap hari pukul <b><?= bkpEsc($cfg['backup_schedule_time']) ?> WIB</b>.</p>
        </div>
        <div class="bkp-hero-btns">
            <a href="<?= bkpEsc(URL_BACKUP . '?download=live') ?>" class="btn btn-light btn-sm font-weight-bold" style="border-radius:10px;padding:8px 13px;">
                ⬇️ Backup &amp; Download (.zip)
            </a>
            <form method="post" class="d-inline" onsubmit="return confirm('Jalankan backup penuh sekarang (Lokal + MikroTik + Email sesuai pengaturan)?');">
                <input type="hidden" name="csrf" value="<?= bkpEsc($csrfToken) ?>">
                <input type="hidden" name="action" value="run_backup">
                <button type="submit" class="btn btn-success btn-sm font-weight-bold" style="border-radius:10px;padding:8px 13px;">
                    🚀 Backup &amp; Kirim Sekarang
                </button>
            </form>
        </div>
    </div>

    <?php if (is_array($flash) && !empty($flash['msg'])): ?>
        <div class="alert alert-<?= bkpEsc($flash['type'] ?? 'info') ?> alert-dismissible fade show" style="border-radius:12px;">
            <?= bkpEsc($flash['msg']) ?>
            <button type="button" class="close" data-dismiss="alert">&times;</button>
        </div>
    <?php endif; ?>

    <!-- KPI RINGKASAN -->
    <div class="bkp-kpi">
        <div class="bkp-kpi-card">
            <div class="bkp-kpi-lbl">Database Aktif</div>
            <div class="bkp-kpi-val"><?= count($dbs) ?> file · <?= bkpEsc(backupFormatBytes($totalDbBytes)) ?></div>
            <div class="bkp-kpi-sub"><?= bkpEsc(implode(', ', array_column($dbs, 'name')) ?: '-') ?></div>
        </div>
        <div class="bkp-kpi-card">
            <div class="bkp-kpi-lbl">Jadwal Harian</div>
            <div class="bkp-kpi-val"><?= ($cfg['backup_auto_enabled'] === '1') ? '🟢 ' . bkpEsc($cfg['backup_schedule_time']) . ' WIB' : '⚪ Nonaktif' ?></div>
            <div class="bkp-kpi-sub">Terakhir: <?= bkpEsc($cfg['backup_last_run_at'] ?: 'Belum pernah') ?></div>
        </div>
        <div class="bkp-kpi-card">
            <div class="bkp-kpi-lbl">MikroTik Backup</div>
            <div class="bkp-kpi-val"><?= ($cfg['backup_mt_enabled'] === '1') ? '🛰️ ' . bkpEsc($cfg['backup_mt_folder']) : '⚪ Nonaktif' ?></div>
            <div class="bkp-kpi-sub"><?= bkpEsc(($mtCreds['host'] ?: '-') . ':' . $mtCreds['port']) ?> · <?= count($mtFiles) ?> file</div>
        </div>
        <div class="bkp-kpi-card">
            <div class="bkp-kpi-lbl">Email Backup</div>
            <div class="bkp-kpi-val"><?= ($cfg['backup_email_enabled'] === '1') ? '📧 ' . bkpEsc($cfg['backup_email_folder']) : '⚪ Nonaktif' ?></div>
            <div class="bkp-kpi-sub"><?= bkpEsc($cfg['backup_email_to'] ?: 'Email belum diisi') ?></div>
        </div>
    </div>

    <div class="row">
        <!-- KOLOM KIRI: DOWNLOAD FILE STORAGE + MIKROTIK TXT DB + RESTORE + ARSIP LOKAL -->
        <div class="col-lg-6">
            <div class="bkp-card">
                <div class="d-flex align-items-center justify-content-between mb-2">
                    <h6 class="m-0">🗄️ File Database <code>storage/</code> (Download untuk Restore / Edit)</h6>
                    <small class="text-muted"><?= count($dbs) ?> file</small>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0" style="font-size:12.5px;">
                        <thead>
                            <tr>
                                <th>File SQLite</th>
                                <th>Ukuran</th>
                                <th class="text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($dbs as $dbItem): ?>
                                <tr>
                                    <td>
                                        <b style="font-family:monospace;"><?= bkpEsc($dbItem['name']) ?></b>
                                        <small class="d-block text-muted"><?= bkpEsc($dbItem['modified']) ?> WIB</small>
                                    </td>
                                    <td class="text-nowrap"><?= bkpEsc(backupFormatBytes((int) $dbItem['size'])) ?></td>
                                    <td class="text-right text-nowrap">
                                        <a href="<?= bkpEsc(URL_BACKUP . '?download_storage=' . rawurlencode($dbItem['name'])) ?>" class="btn btn-outline-primary btn-sm py-0 px-2 font-weight-bold" title="Download file SQLite untuk edit atau restore">⬇️ Download</a>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="bkp-card" style="border-left:4px solid #0ea5e9;">
                <div class="d-flex flex-wrap align-items-center justify-content-between mb-2" style="gap:8px;">
                    <div>
                        <h6 class="m-0">📄 Backup MikroTik (.txt) → <code>storage/mikrotik.sqlite</code></h6>
                        <small class="text-muted">Otomatis 1× sehari (00:00 WIB) &amp; ikut di-backup ke GitHub Private.</small>
                    </div>
                    <form method="post" class="d-inline">
                        <input type="hidden" name="csrf" value="<?= bkpEsc($csrfToken) ?>">
                        <input type="hidden" name="action" value="mt_txt_capture">
                        <button type="submit" class="btn btn-info btn-sm font-weight-bold" style="border-radius:9px;">🛰️ Backup MikroTik (.txt)</button>
                    </form>
                </div>

                <form method="post" enctype="multipart/form-data" class="d-flex flex-wrap align-items-center mb-3 p-2" style="gap:6px;background:var(--th-card2,#f8fafc);border:1px dashed var(--th-border,#cbd5e1);border-radius:10px;">
                    <input type="hidden" name="csrf" value="<?= bkpEsc($csrfToken) ?>">
                    <input type="hidden" name="action" value="mt_txt_upload">
                    <input type="file" name="mt_txt_file" accept=".txt,.rsc,.cfg" class="form-control-file form-control-sm" style="flex:1;min-width:160px;font-size:12px;" required>
                    <button type="submit" class="btn btn-outline-secondary btn-sm py-1 px-2 font-weight-bold">⬆️ Simpan .txt ke DB</button>
                </form>

                <div class="table-responsive">
                    <table class="table table-sm mb-0" style="font-size:12.5px;">
                        <thead>
                            <tr>
                                <th>File TXT / Router</th>
                                <th>Ukuran</th>
                                <th class="text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($mtTxtList === []): ?>
                                <tr><td colspan="3" class="text-center text-muted py-3">Belum ada backup MikroTik .txt di <code>mikrotik.sqlite</code>. Klik tombol <b>🛰️ Backup MikroTik (.txt)</b> di atas.</td></tr>
                            <?php else: ?>
                                <?php foreach ($mtTxtList as $mtb): ?>
                                    <tr>
                                        <td>
                                            <b style="word-break:break-all;"><?= bkpEsc($mtb['filename']) ?></b>
                                            <small class="d-block text-muted"><?= bkpEsc($mtb['router_name']) ?> · <?= bkpEsc($mtb['created_at']) ?> WIB</small>
                                        </td>
                                        <td class="text-nowrap"><?= bkpEsc(backupFormatBytes((int) $mtb['size_bytes'])) ?></td>
                                        <td class="text-right text-nowrap">
                                            <a href="<?= bkpEsc(URL_BACKUP . '?download_mt_txt=' . (int) $mtb['id']) ?>" class="btn btn-outline-primary btn-sm py-0 px-2" title="Download .txt">⬇️</a>
                                            <button type="button" class="btn btn-outline-info btn-sm py-0 px-2" onclick="openMtTxtEditor(<?= (int) $mtb['id'] ?>)" title="Lihat / Edit Teks">✏️</button>
                                            <form method="post" class="d-inline" onsubmit="return confirm('Hapus backup TXT <?= bkpEsc($mtb['filename']) ?>?');">
                                                <input type="hidden" name="csrf" value="<?= bkpEsc($csrfToken) ?>">
                                                <input type="hidden" name="action" value="mt_txt_delete">
                                                <input type="hidden" name="mt_txt_id" value="<?= (int) $mtb['id'] ?>">
                                                <button type="submit" class="btn btn-outline-danger btn-sm py-0 px-2" title="Hapus">🗑️</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="bkp-card">
                <h6>⬆️ Restore / Upload Database</h6>
                <form method="post" enctype="multipart/form-data" class="bkp-drop" onsubmit="return confirm('Yakin ingin me-restore database dari file ini? Snapshot pengaman (pre-restore) akan dibuat otomatis terlebih dahulu.');">
                    <input type="hidden" name="csrf" value="<?= bkpEsc($csrfToken) ?>">
                    <input type="hidden" name="action" value="restore_upload">
                    <div class="form-group mb-2">
                        <label class="small font-weight-bold mb-1">Pilih File Backup (<code>.zip</code> atau <code>.sqlite</code>)</label>
                        <input type="file" name="backup_file" accept=".zip,.sqlite,.db,.sqlite3" class="form-control-file" required>
                    </div>
                    <small class="text-muted d-block mb-3">
                        Sistem otomatis memvalidasi integritas SQLite (<code>PRAGMA integrity_check</code>) &amp; membuat salinan <code>pre-restore-*.zip</code> sebelum menimpa database.
                    </small>
                    <button type="submit" class="btn btn-warning btn-sm font-weight-bold" style="border-radius:9px;">
                        ♻️ Upload &amp; Restore Database
                    </button>
                </form>
            </div>

            <div class="bkp-card">
                <div class="d-flex align-items-center justify-content-between mb-2">
                    <h6 class="m-0">📦 Arsip Backup Lokal (<?= count($localArcs) ?>)</h6>
                    <small class="text-muted">Simpan maks. <?= (int) $cfg['backup_retain_local'] ?> file</small>
                </div>
                <div class="table-responsive">
                    <table class="table table-sm mb-0" style="font-size:12.5px;">
                        <thead>
                            <tr>
                                <th>File Arsip</th>
                                <th>Ukuran</th>
                                <th class="text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($localArcs === []): ?>
                                <tr><td colspan="3" class="text-center text-muted py-3">Belum ada arsip backup lokal.</td></tr>
                            <?php else: ?>
                                <?php foreach (array_slice($localArcs, 0, 12) as $arc): ?>
                                    <tr>
                                        <td>
                                            <div class="font-weight-bold" style="word-break:break-all;"><?= bkpEsc($arc['filename']) ?></div>
                                            <small class="text-muted"><?= bkpEsc($arc['modified']) ?> WIB</small>
                                        </td>
                                        <td class="text-nowrap"><?= bkpEsc(backupFormatBytes((int) $arc['size'])) ?></td>
                                        <td class="text-right text-nowrap">
                                            <a href="<?= bkpEsc(URL_BACKUP . '?download=' . rawurlencode($arc['filename'])) ?>" class="btn btn-outline-primary btn-sm py-0 px-2" title="Download">⬇️</a>
                                            <form method="post" class="d-inline">
                                                <input type="hidden" name="csrf" value="<?= bkpEsc($csrfToken) ?>">
                                                <input type="hidden" name="action" value="upload_mt_local">
                                                <input type="hidden" name="filename" value="<?= bkpEsc($arc['filename']) ?>">
                                                <button type="submit" class="btn btn-outline-info btn-sm py-0 px-2" title="Upload ke MikroTik">🛰️</button>
                                            </form>
                                            <form method="post" class="d-inline">
                                                <input type="hidden" name="csrf" value="<?= bkpEsc($csrfToken) ?>">
                                                <input type="hidden" name="action" value="send_email_local">
                                                <input type="hidden" name="filename" value="<?= bkpEsc($arc['filename']) ?>">
                                                <button type="submit" class="btn btn-outline-success btn-sm py-0 px-2" title="Kirim ke Email">📧</button>
                                            </form>
                                            <form method="post" class="d-inline" onsubmit="return confirm('Restore database dari <?= bkpEsc($arc['filename']) ?>?');">
                                                <input type="hidden" name="csrf" value="<?= bkpEsc($csrfToken) ?>">
                                                <input type="hidden" name="action" value="restore_local">
                                                <input type="hidden" name="filename" value="<?= bkpEsc($arc['filename']) ?>">
                                                <button type="submit" class="btn btn-outline-warning btn-sm py-0 px-2" title="Restore">♻️</button>
                                            </form>
                                            <form method="post" class="d-inline" onsubmit="return confirm('Hapus arsip lokal <?= bkpEsc($arc['filename']) ?>?');">
                                                <input type="hidden" name="csrf" value="<?= bkpEsc($csrfToken) ?>">
                                                <input type="hidden" name="action" value="delete_local">
                                                <input type="hidden" name="filename" value="<?= bkpEsc($arc['filename']) ?>">
                                                <button type="submit" class="btn btn-outline-danger btn-sm py-0 px-2" title="Hapus">🗑️</button>
                                            </form>
                                        </td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>

            <div class="bkp-card">
                <h6>🛰️ File Backup di MikroTik (<code><?= bkpEsc($cfg['backup_mt_folder']) ?></code>)</h6>
                <div class="table-responsive">
                    <table class="table table-sm mb-0" style="font-size:12.5px;">
                        <thead>
                            <tr>
                                <th>Path MikroTik</th>
                                <th>Ukuran</th>
                                <th>Waktu</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php if ($mtFiles === []): ?>
                                <tr><td colspan="3" class="text-center text-muted py-3">Belum ada file backup di folder <code><?= bkpEsc($cfg['backup_mt_folder']) ?>/</code> MikroTik.</td></tr>
                            <?php else: ?>
                                <?php foreach (array_slice($mtFiles, 0, 10) as $mf): ?>
                                    <tr>
                                        <td style="font-family:monospace;font-size:11.5px;"><?= bkpEsc($mf['name']) ?></td>
                                        <td class="text-nowrap"><?= bkpEsc(backupFormatBytes((int) $mf['size'])) ?></td>
                                        <td class="text-nowrap text-muted"><?= bkpEsc($mf['time'] ?: '-') ?></td>
                                    </tr>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>

        <!-- KOLOM KANAN: PENGATURAN AUTO-BACKUP 00:00 WIB + CRON -->
        <div class="col-lg-6">
            <div class="bkp-card">
                <h6>⚙️ Pengaturan Auto-Backup Harian (00:00 WIB)</h6>
                <form method="post">
                    <input type="hidden" name="csrf" value="<?= bkpEsc($csrfToken) ?>">
                    <input type="hidden" name="action" value="save_settings">

                    <div class="form-row">
                        <div class="form-group col-md-4">
                            <label class="small font-weight-bold">Jadwal (WIB)</label>
                            <input type="time" name="backup_schedule_time" class="form-control form-control-sm" value="<?= bkpEsc($cfg['backup_schedule_time']) ?>">
                        </div>
                        <div class="form-group col-md-4">
                            <label class="small font-weight-bold">Simpan Lokal</label>
                            <input type="number" name="backup_retain_local" class="form-control form-control-sm" min="1" max="180" value="<?= (int) $cfg['backup_retain_local'] ?>">
                        </div>
                        <div class="form-group col-md-4">
                            <label class="small font-weight-bold">Simpan MikroTik</label>
                            <input type="number" name="backup_retain_mikrotik" class="form-control form-control-sm" min="1" max="60" value="<?= (int) $cfg['backup_retain_mikrotik'] ?>">
                        </div>
                    </div>

                    <div class="custom-control custom-switch mb-2">
                        <input type="checkbox" class="custom-control-input" id="sw-auto" name="backup_auto_enabled" value="1" <?= $cfg['backup_auto_enabled'] === '1' ? 'checked' : '' ?>>
                        <label class="custom-control-label small font-weight-bold" for="sw-auto">Aktifkan Auto-Backup Harian Otomatis</label>
                    </div>
                    <div class="custom-control custom-switch mb-2">
                        <input type="checkbox" class="custom-control-input" id="sw-tg" name="backup_tg_notify" value="1" <?= $cfg['backup_tg_notify'] === '1' ? 'checked' : '' ?>>
                        <label class="custom-control-label small" for="sw-tg">Kirim laporan status backup ke Telegram Admin</label>
                    </div>

                    <div class="bkp-sec-title">🛰️ Upload ke MikroTik (FTP)</div>
                    <div class="custom-control custom-switch mb-2">
                        <input type="checkbox" class="custom-control-input" id="sw-mt" name="backup_mt_enabled" value="1" <?= $cfg['backup_mt_enabled'] === '1' ? 'checked' : '' ?>>
                        <label class="custom-control-label small font-weight-bold" for="sw-mt">Upload otomatis ke folder MikroTik</label>
                    </div>
                    <div class="form-row">
                        <div class="form-group col-md-8">
                            <label class="small font-weight-bold">Folder MikroTik</label>
                            <input type="text" name="backup_mt_folder" class="form-control form-control-sm" value="<?= bkpEsc($cfg['backup_mt_folder']) ?>" placeholder="doitwifi.backups">
                        </div>
                        <div class="form-group col-md-4">
                            <label class="small font-weight-bold">Port FTP</label>
                            <input type="number" name="backup_mt_ftp_port" class="form-control form-control-sm" value="<?= (int) $cfg['backup_mt_ftp_port'] ?>">
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-group col-md-4">
                            <label class="small">Host FTP <span class="text-muted">(opsional)</span></label>
                            <input type="text" name="backup_mt_ftp_host" class="form-control form-control-sm" value="<?= bkpEsc($cfg['backup_mt_ftp_host']) ?>" placeholder="<?= bkpEsc($mtCreds['host'] ?: 'Otomatis Router') ?>">
                        </div>
                        <div class="form-group col-md-4">
                            <label class="small">User FTP <span class="text-muted">(opsional)</span></label>
                            <input type="text" name="backup_mt_ftp_user" class="form-control form-control-sm" value="<?= bkpEsc($cfg['backup_mt_ftp_user']) ?>" placeholder="<?= bkpEsc($mtCreds['user'] ?: 'Otomatis Router') ?>">
                        </div>
                        <div class="form-group col-md-4">
                            <label class="small">Pass FTP <span class="text-muted">(opsional)</span></label>
                            <input type="password" name="backup_mt_ftp_pass" class="form-control form-control-sm" placeholder="<?= $cfg['backup_mt_ftp_pass'] !== '' ? '•••••••• (tersimpan)' : 'Otomatis Router' ?>">
                        </div>
                    </div>

                    <div class="bkp-sec-title">📧 Kirim Backup ke Email (Folder / Label)</div>
                    <div class="custom-control custom-switch mb-2">
                        <input type="checkbox" class="custom-control-input" id="sw-em" name="backup_email_enabled" value="1" <?= $cfg['backup_email_enabled'] === '1' ? 'checked' : '' ?>>
                        <label class="custom-control-label small font-weight-bold" for="sw-em">Kirim arsip backup ke Email setiap hari</label>
                    </div>
                    <div class="form-row">
                        <div class="form-group col-md-7">
                            <label class="small font-weight-bold">Email Tujuan</label>
                            <input type="email" name="backup_email_to" class="form-control form-control-sm" value="<?= bkpEsc($cfg['backup_email_to']) ?>" placeholder="admin@gmail.com">
                        </div>
                        <div class="form-group col-md-5">
                            <label class="small font-weight-bold">Folder / Label Email</label>
                            <input type="text" name="backup_email_folder" class="form-control form-control-sm" value="<?= bkpEsc($cfg['backup_email_folder']) ?>" placeholder="doitwifi.backups">
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-group col-md-5">
                            <label class="small">SMTP Host</label>
                            <input type="text" name="backup_smtp_host" class="form-control form-control-sm" value="<?= bkpEsc($cfg['backup_smtp_host']) ?>" placeholder="smtp.gmail.com">
                        </div>
                        <div class="form-group col-md-3">
                            <label class="small">Port</label>
                            <input type="number" name="backup_smtp_port" class="form-control form-control-sm" value="<?= (int) $cfg['backup_smtp_port'] ?>">
                        </div>
                        <div class="form-group col-md-4">
                            <label class="small">Enkripsi</label>
                            <select name="backup_smtp_secure" class="form-control form-control-sm">
                                <option value="tls" <?= $cfg['backup_smtp_secure'] === 'tls' ? 'selected' : '' ?>>TLS (587)</option>
                                <option value="ssl" <?= $cfg['backup_smtp_secure'] === 'ssl' ? 'selected' : '' ?>>SSL (465)</option>
                                <option value="none" <?= $cfg['backup_smtp_secure'] === 'none' ? 'selected' : '' ?>>Tanpa TLS</option>
                            </select>
                        </div>
                    </div>
                    <div class="form-row">
                        <div class="form-group col-md-6">
                            <label class="small">SMTP Username / Email Pengirim</label>
                            <input type="text" name="backup_smtp_user" class="form-control form-control-sm" value="<?= bkpEsc($cfg['backup_smtp_user']) ?>" placeholder="emailanda@gmail.com">
                        </div>
                        <div class="form-group col-md-6">
                            <label class="small">SMTP Password / App Password</label>
                            <input type="password" name="backup_smtp_pass" class="form-control form-control-sm" placeholder="<?= $cfg['backup_smtp_pass'] !== '' ? '•••••••• (tersimpan)' : 'App Password 16 digit' ?>">
                        </div>
                    </div>
                    <div class="form-group">
                        <label class="small">Email From <span class="text-muted">(opsional, kosong = sama dengan SMTP User)</span></label>
                        <input type="email" name="backup_smtp_from" class="form-control form-control-sm" value="<?= bkpEsc($cfg['backup_smtp_from']) ?>" placeholder="backup@domainanda.com">
                    </div>

                    <div class="custom-control custom-switch mb-2">
                        <input type="checkbox" class="custom-control-input" id="sw-imap" name="backup_imap_enabled" value="1" <?= $cfg['backup_imap_enabled'] === '1' ? 'checked' : '' ?>>
                        <label class="custom-control-label small" for="sw-imap">Simpan langsung ke folder IMAP <code><?= bkpEsc($cfg['backup_email_folder']) ?></code> di mailbox (Gmail/cPanel)</label>
                    </div>
                    <div class="form-row">
                        <div class="form-group col-md-8">
                            <input type="text" name="backup_imap_host" class="form-control form-control-sm" value="<?= bkpEsc($cfg['backup_imap_host']) ?>" placeholder="imap.gmail.com">
                        </div>
                        <div class="form-group col-md-4">
                            <input type="number" name="backup_imap_port" class="form-control form-control-sm" value="<?= (int) $cfg['backup_imap_port'] ?>" placeholder="993">
                        </div>
                    </div>

                    <div class="d-flex flex-wrap" style="gap:8px;">
                        <button type="submit" class="btn btn-primary btn-sm font-weight-bold" style="border-radius:9px;">💾 Simpan Pengaturan</button>
                    </div>
                </form>

                <hr class="my-3">
                <div class="d-flex flex-wrap" style="gap:8px;">
                    <form method="post" class="d-inline">
                        <input type="hidden" name="csrf" value="<?= bkpEsc($csrfToken) ?>">
                        <input type="hidden" name="action" value="test_mt">
                        <button type="submit" class="btn btn-outline-info btn-sm" style="border-radius:9px;">🧪 Tes FTP MikroTik</button>
                    </form>
                    <form method="post" class="d-inline">
                        <input type="hidden" name="csrf" value="<?= bkpEsc($csrfToken) ?>">
                        <input type="hidden" name="action" value="test_email">
                        <button type="submit" class="btn btn-outline-success btn-sm" style="border-radius:9px;">🧪 Tes Kirim Email</button>
                    </form>
                    <form method="post" class="d-inline" onsubmit="return confirm('Pasang /system/scheduler di MikroTik agar otomatis memicu backup setiap hari pukul <?= bkpEsc($cfg['backup_schedule_time']) ?> WIB?');">
                        <input type="hidden" name="csrf" value="<?= bkpEsc($csrfToken) ?>">
                        <input type="hidden" name="action" value="install_mt_scheduler">
                        <button type="submit" class="btn btn-outline-warning btn-sm font-weight-bold" style="border-radius:9px;">⏰ Pasang Scheduler <?= bkpEsc($cfg['backup_schedule_time']) ?> di MikroTik</button>
                    </form>
                </div>
            </div>

            <div class="bkp-card">
                <h6>⏰ Pemicu Cron Harian (00:00 WIB)</h6>
                <p class="small text-muted mb-2">Pilih salah satu: klik tombol <b>⏰ Pasang Scheduler di MikroTik</b> di atas, pasang Crontab server, atau gunakan URL Cron berikut (panel admin juga memiliki auto-trigger harian cadangan).</p>
                <div class="small font-weight-bold mb-1">Crontab Linux / Docker / cPanel:</div>
                <div class="bkp-code mb-2"><?= bkpEsc($cliCronCmd) ?></div>
                <div class="small font-weight-bold mb-1">URL Cron HTTP (MikroTik Scheduler / Cron-Job.org):</div>
                <div class="bkp-code"><?= bkpEsc($cronUrl) ?></div>
            </div>
        </div>
    </div>

    <!-- AUTO-UPLOAD PRIVAT STORAGE (SERVER-SIDE · HANYA ISI storage/ SAAT BERUBAH) -->
    <div class="bkp-card" style="border-left:4px solid #7c3aed;">
        <div class="d-flex flex-wrap align-items-center justify-content-between mb-2" style="gap:8px;">
            <div>
                <h6 class="m-0">🔒 Server Auto-Upload Privat <code>storage/</code> (Deteksi Perubahan Otomatis)</h6>
                <small class="text-muted">Hanya mengunggah isi folder <code>storage/</code> saat ada perubahan · Terenkripsi <b>AES-256-GCM</b> · Tersembunyi dari publik (wajib Repo Private) · Hanya pengupload (<b><?= bkpEsc($syncCfg['sync_owner_user'] ?: ($_SESSION['username'] ?? 'Super Admin')) ?></b>) yang dapat mengunduh/mendekripsi.</small>
            </div>
            <span class="badge badge-<?= $syncCfg['sync_enabled'] === '1' ? 'success' : 'secondary' ?>" style="font-size:11.5px;padding:6px 10px;">
                <?= $syncCfg['sync_enabled'] === '1' ? '🟢 Auto-Sync Aktif' : '⚪ Nonaktif' ?>
            </span>
        </div>

        <?php if ($syncCfg['sync_last_at'] !== ''): ?>
            <div class="alert alert-light border py-2 px-3 mb-3" style="font-size:12px;border-radius:10px;">
                <b>Sync Terakhir:</b> <?= bkpEsc($syncCfg['sync_last_at']) ?> WIB
                · <b>Hash:</b> <code><?= bkpEsc(substr($syncCfg['sync_last_hash'], 0, 12) ?: '-') ?></code>
                · <b>Ukuran:</b> <?= bkpEsc(backupFormatBytes((int) $syncCfg['sync_last_size'])) ?>
                <div class="text-muted mt-1"><?= bkpEsc($syncCfg['sync_last_status']) ?></div>
            </div>
        <?php endif; ?>

        <div class="row">
            <div class="col-lg-6">
                <form method="post">
                    <input type="hidden" name="csrf" value="<?= bkpEsc($csrfToken) ?>">
                    <input type="hidden" name="action" value="save_sync">

                    <div class="custom-control custom-switch mb-2">
                        <input type="checkbox" class="custom-control-input" id="sw-sync-en" name="sync_enabled" value="1" <?= $syncCfg['sync_enabled'] === '1' ? 'checked' : '' ?>>
                        <label class="custom-control-label small font-weight-bold" for="sw-sync-en">Aktifkan Upload Otomatis Server saat <code>storage/</code> Berubah</label>
                    </div>

                    <div class="form-row">
                        <div class="form-group col-md-8">
                            <label class="small font-weight-bold">GitHub Private Repository (<code>owner/repo</code>)</label>
                            <input type="text" name="sync_gh_repo" class="form-control form-control-sm" value="<?= bkpEsc($syncCfg['sync_gh_repo']) ?>" placeholder="Pnote79/doitwifi-storage-private">
                            <small class="text-muted">Sistem otomatis <b>menolak repo PUBLIC</b> agar database tersembunyi.</small>
                        </div>
                        <div class="form-group col-md-4">
                            <label class="small font-weight-bold">Branch</label>
                            <input type="text" name="sync_gh_branch" class="form-control form-control-sm" value="<?= bkpEsc($syncCfg['sync_gh_branch']) ?>" placeholder="main">
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group col-md-7">
                            <label class="small font-weight-bold">GitHub Token (PAT) Pemilik</label>
                            <input type="password" name="sync_gh_token" class="form-control form-control-sm" placeholder="<?= $syncCfg['sync_gh_token'] !== '' ? '•••••••• (PAT tersimpan)' : 'ghp_xxxx / github_pat_xxxx' ?>">
                        </div>
                        <div class="form-group col-md-5">
                            <label class="small font-weight-bold">Folder Arsip</label>
                            <input type="text" name="sync_gh_path" class="form-control form-control-sm" value="<?= bkpEsc($syncCfg['sync_gh_path']) ?>" placeholder="doitwifi.backups">
                        </div>
                    </div>

                    <div class="form-row">
                        <div class="form-group col-md-8">
                            <label class="small font-weight-bold">Kunci Enkripsi Privat AES-256-GCM <span class="text-muted">(simpan baik-baik)</span></label>
                            <input type="text" name="sync_enc_key" class="form-control form-control-sm" style="font-family:monospace;font-size:11.5px;" value="<?= $syncIsOwner ? bkpEsc($syncCfg['sync_enc_key']) : '•••••••• (khusus pengupload)' ?>" <?= $syncIsOwner ? '' : 'readonly' ?>>
                        </div>
                        <div class="form-group col-md-4">
                            <label class="small font-weight-bold">Jeda Min (detik)</label>
                            <input type="number" name="sync_min_interval" class="form-control form-control-sm" min="15" max="3600" value="<?= (int) $syncCfg['sync_min_interval'] ?>">
                        </div>
                    </div>

                    <div class="custom-control custom-switch mb-1">
                        <input type="checkbox" class="custom-control-input" id="sw-sync-daily" name="sync_daily_only" value="1" <?= ($syncCfg['sync_daily_only'] ?? '1') === '1' ? 'checked' : '' ?>>
                        <label class="custom-control-label small font-weight-bold" for="sw-sync-daily">Cukup 1× sehari (ikut jadwal harian 00:00 WIB &amp; hanya jika <code>storage/</code> berubah)</label>
                    </div>
                    <div class="custom-control custom-switch mb-1">
                        <input type="checkbox" class="custom-control-input" id="sw-sync-enc" name="sync_encrypt" value="1" <?= $syncCfg['sync_encrypt'] === '1' ? 'checked' : '' ?>>
                        <label class="custom-control-label small" for="sw-sync-enc">Enkripsi isi <code>storage/</code> dengan AES-256-GCM (<code>.dwenc</code> — tidak bisa dibuka orang lain)</label>
                    </div>
                    <div class="custom-control custom-switch mb-3">
                        <input type="checkbox" class="custom-control-input" id="sw-sync-mt" name="sync_mt_on_change" value="1" <?= $syncCfg['sync_mt_on_change'] === '1' ? 'checked' : '' ?>>
                        <label class="custom-control-label small" for="sw-sync-mt">Ikut upload ke folder MikroTik (<code><?= bkpEsc($cfg['backup_mt_folder']) ?></code>) setiap ada perubahan</label>
                    </div>

                    <button type="submit" class="btn btn-primary btn-sm font-weight-bold" style="border-radius:9px;">💾 Simpan Pengaturan Sync Privat</button>
                </form>

                <hr class="my-3">
                <div class="d-flex flex-wrap" style="gap:7px;">
                    <form method="post" class="d-inline">
                        <input type="hidden" name="csrf" value="<?= bkpEsc($csrfToken) ?>">
                        <input type="hidden" name="action" value="sync_check_repo">
                        <button type="submit" class="btn btn-outline-primary btn-sm" style="border-radius:9px;">🔒 Verifikasi / Buat Repo Private</button>
                    </form>
                    <form method="post" class="d-inline">
                        <input type="hidden" name="csrf" value="<?= bkpEsc($csrfToken) ?>">
                        <input type="hidden" name="action" value="sync_now">
                        <button type="submit" class="btn btn-success btn-sm font-weight-bold" style="border-radius:9px;">🚀 Upload Privat Sekarang</button>
                    </form>
                    <?php if ($syncIsOwner && $syncCfg['sync_gh_repo'] !== ''): ?>
                        <form method="post" class="d-inline">
                            <input type="hidden" name="csrf" value="<?= bkpEsc($csrfToken) ?>">
                            <input type="hidden" name="action" value="sync_download_private">
                            <button type="submit" class="btn btn-outline-info btn-sm" style="border-radius:9px;">⬇️ Unduh Arsip Privat</button>
                        </form>
                        <form method="post" class="d-inline" onsubmit="return confirm('Unduh, dekripsi, dan restore isi storage/ terbaru dari Private Cloud? Snapshot pengaman akan dibuat otomatis.');">
                            <input type="hidden" name="csrf" value="<?= bkpEsc($csrfToken) ?>">
                            <input type="hidden" name="action" value="sync_pull_restore">
                            <button type="submit" class="btn btn-outline-warning btn-sm font-weight-bold" style="border-radius:9px;">♻️ Restore dari Cloud Privat</button>
                        </form>
                    <?php endif; ?>
                </div>
            </div>

            <div class="col-lg-6 mt-3 mt-lg-0">
                <div class="small font-weight-bold mb-1">1. Perintah Cron di Server (1× sehari pukul 00:05 WIB · ikut <code>mikrotik.sqlite</code>):</div>
                <div class="bkp-code mb-2"><?= bkpEsc($syncCronCmd) ?></div>

                <div class="small font-weight-bold mb-1">2. URL Pemicu Server Tersembunyi (tanpa kunci = 404 untuk publik, tidak bisa di-download):</div>
                <div class="bkp-code mb-2"><?= bkpEsc($syncUrl) ?></div>

                <form method="post" class="mt-2" onsubmit="return confirm('Pasang /system/scheduler di MikroTik agar otomatis memicu backup GitHub Private 1× sehari pukul 00:05 WIB?');">
                    <input type="hidden" name="csrf" value="<?= bkpEsc($csrfToken) ?>">
                    <input type="hidden" name="action" value="sync_install_mt_scheduler">
                    <button type="submit" class="btn btn-outline-dark btn-sm font-weight-bold" style="border-radius:9px;">⏰ Pasang Scheduler GitHub Sync (1× Sehari 00:05) di MikroTik</button>
                </form>
                <small class="text-muted d-block mt-2">
                    🔒 Folder <code>storage/</code> sudah dikunci dari akses publik (403/404 via <code>.htaccess</code> &amp; <code>index.php</code>). Seluruh database (<code>app.sqlite</code>, <code>order.sqlite</code>, <code>mikrotik.sqlite</code>) otomatis ikut ter-backup 1× sehari.
                </small>
            </div>
        </div>
    </div>

    <!-- RIWAYAT LOG BACKUP -->
    <div class="bkp-card">
        <h6>📜 Riwayat Backup Terakhir</h6>
        <div class="table-responsive">
            <table class="table table-sm mb-0" style="font-size:12.5px;">
                <thead>
                    <tr>
                        <th>Waktu (WIB)</th>
                        <th>Pemicu</th>
                        <th>File</th>
                        <th>MikroTik (<?= bkpEsc($cfg['backup_mt_folder']) ?>)</th>
                        <th>Email (<?= bkpEsc($cfg['backup_email_folder']) ?>)</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if ($logs === []): ?>
                        <tr><td colspan="5" class="text-center text-muted py-3">Belum ada riwayat backup.</td></tr>
                    <?php else: ?>
                        <?php foreach ($logs as $lg): ?>
                            <tr>
                                <td class="text-nowrap"><?= bkpEsc($lg['created_at']) ?></td>
                                <td><span class="badge badge-secondary"><?= bkpEsc(strtoupper((string) $lg['trigger_source'])) ?></span></td>
                                <td class="text-nowrap">
                                    <b><?= bkpEsc($lg['filename']) ?></b>
                                    <small class="text-muted d-block"><?= bkpEsc(backupFormatBytes((int) $lg['size_bytes'])) ?></small>
                                </td>
                                <td>
                                    <span class="badge badge-<?= (int) $lg['mikrotik_ok'] === 1 ? 'success' : 'light' ?>">
                                        <?= (int) $lg['mikrotik_ok'] === 1 ? '✅ Sukses' : '—' ?>
                                    </span>
                                    <small class="d-block text-muted"><?= bkpEsc($lg['mikrotik_msg']) ?></small>
                                </td>
                                <td>
                                    <span class="badge badge-<?= (int) $lg['email_ok'] === 1 ? 'success' : 'light' ?>">
                                        <?= (int) $lg['email_ok'] === 1 ? '✅ Sukses' : '—' ?>
                                    </span>
                                    <small class="d-block text-muted"><?= bkpEsc($lg['email_msg']) ?></small>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
</div>

<!-- MODAL EDITOR BACKUP MIKROTIK (.txt) -->
<div class="modal fade" id="mtTxtModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-centered" role="document">
        <form method="post" class="modal-content">
            <input type="hidden" name="csrf" value="<?= bkpEsc($csrfToken) ?>">
            <input type="hidden" name="action" value="mt_txt_save">
            <input type="hidden" name="mt_txt_id" id="mtTxtId" value="0">
            <div class="modal-header py-2">
                <h6 class="modal-title font-weight-bold">📄 Lihat / Edit Backup MikroTik (.txt)</h6>
                <button type="button" class="close" data-dismiss="modal">&times;</button>
            </div>
            <div class="modal-body">
                <div class="form-row">
                    <div class="form-group col-md-7">
                        <label class="small font-weight-bold">Nama File</label>
                        <input type="text" name="mt_txt_filename" id="mtTxtFilename" class="form-control form-control-sm" required>
                    </div>
                    <div class="form-group col-md-5">
                        <label class="small font-weight-bold">Catatan</label>
                        <input type="text" name="mt_txt_notes" id="mtTxtNotes" class="form-control form-control-sm">
                    </div>
                </div>
                <div class="form-group mb-0">
                    <label class="small font-weight-bold">Isi Script / Konfigurasi MikroTik (.txt)</label>
                    <textarea name="mt_txt_content" id="mtTxtContent" rows="15" class="form-control form-control-sm" style="font-family:ui-monospace,Consolas,monospace;font-size:12px;" required></textarea>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-light btn-sm" data-dismiss="modal">Tutup</button>
                <button type="submit" class="btn btn-primary btn-sm font-weight-bold">💾 Simpan ke mikrotik.sqlite</button>
            </div>
        </form>
    </div>
</div>

</div><!-- /#main-content -->
<script>
function openMtTxtEditor(id) {
    fetch(<?= json_encode(URL_BACKUP) ?> + '?ajax=mt_txt_get&id=' + encodeURIComponent(id), { cache: 'no-store' })
        .then(function (r) { return r.json(); })
        .then(function (d) {
            if (!d || !d.ok || !d.item) { alert((d && d.message) || 'Gagal memuat file.'); return; }
            document.getElementById('mtTxtId').value = d.item.id || 0;
            document.getElementById('mtTxtFilename').value = d.item.filename || 'mikrotik.txt';
            document.getElementById('mtTxtNotes').value = d.item.notes || '';
            document.getElementById('mtTxtContent').value = d.item.content || '';
            $('#mtTxtModal').modal('show');
        })
        .catch(function () { alert('Gagal memuat data backup TXT.'); });
}
</script>
</body>
</html>
