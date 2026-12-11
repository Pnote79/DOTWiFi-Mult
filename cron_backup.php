<?php
declare(strict_types=1);

/**
 * cron_backup.php — Runner Auto-Backup Harian Jam 00:00 WIB
 *
 * Cara pakai:
 *   1) Crontab Linux/Docker/cPanel (00:00 WIB):
 *      0 0 * * * /usr/bin/php /path/to/DOiTWIFi/cron_backup.php
 *   2) MikroTik Scheduler / HTTP Cron (00:00:00):
 *      https://domain-anda.com/cron_backup.php?key=KUNCI_CRON
 */

error_reporting(E_ALL);
ini_set('display_errors', '0');
set_time_limit(180);
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/config/router-config.php';
require_once __DIR__ . '/config/router-api.php';
require_once __DIR__ . '/db/backup.php';

$isCli = (PHP_SAPI === 'cli' || PHP_SAPI === 'phpdbg');
$cfg   = backupGetConfig();

if (!$isCli) {
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

    $sentKey  = trim((string) ($_GET['key'] ?? $_POST['key'] ?? $_SERVER['HTTP_X_BACKUP_KEY'] ?? ''));
    $validKey = trim((string) ($cfg['backup_cron_key'] ?? ''));

    if ($validKey === '' || $sentKey === '' || !hash_equals($validKey, $sentKey)) {
        http_response_code(403);
        echo json_encode([
            'ok'      => false,
            'message' => 'Akses ditolak: kunci cron tidak valid.',
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }
}

$force  = $isCli
    ? in_array('--force', $argv ?? [], true)
    : ((string) ($_GET['force'] ?? $_POST['force'] ?? '0') === '1');
$source = $isCli ? 'cron' : (trim((string) ($_GET['src'] ?? '')) ?: 'mikrotik_scheduler');

try {
    $res = backupRunScheduledIfDue($source, $force);
    $out = [
        'ok'     => true,
        'ran'    => (bool) ($res['ran'] ?? false),
        'reason' => (string) ($res['reason'] ?? ''),
        'time'   => date('Y-m-d H:i:s') . ' WIB',
    ];
    if (!empty($res['result'])) {
        $r = $res['result'];
        $out['filename'] = $r['archive']['filename'] ?? '';
        $out['size']     = $r['archive']['size'] ?? 0;
        $out['mikrotik'] = $r['mikrotik'] ?? [];
        $out['email']    = $r['email'] ?? [];
    }

    if ($isCli) {
        echo json_encode($out, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL;
    } else {
        echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
} catch (Throwable $e) {
    error_log('[cron_backup] ' . $e->getMessage());
    if (!$isCli) {
        http_response_code(500);
        echo json_encode([
            'ok'      => false,
            'message' => $e->getMessage(),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    } else {
        fwrite(STDERR, 'Backup error: ' . $e->getMessage() . PHP_EOL);
        exit(1);
    }
}
