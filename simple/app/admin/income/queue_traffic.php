<?php
/**
 * ==========================================================================
 * queue_traffic.php — Endpoint JSON Live Trafik & Detail Simple Queue
 * Path    : simple/app/admin/income/queue_traffic.php
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';
require_once __DIR__ . '/../../../includes/routeros_api.class.php';
require_once __DIR__ . '/_helpers.php';

session_ensure();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate');

if (($_SESSION['role'] ?? '') !== 'admin') {
    http_response_code(403);
    echo json_encode(['ok' => false, 'msg' => 'Unauthorized'], JSON_UNESCAPED_UNICODE);
    exit;
}

$queueId   = trim((string) ($_GET['id'] ?? ''));
$queueName = trim((string) ($_GET['name'] ?? ''));

if ($queueId === '' && $queueName === '') {
    http_response_code(400);
    echo json_encode(['ok' => false, 'msg' => 'Parameter id atau name queue wajib diisi.'], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Pecah string "up/down" dari RouterOS menjadi [int up, int down]
 */
$splitPair = static function (string $val): array {
    $val = trim($val);
    if ($val === '') {
        return [0, 0];
    }
    if (!str_contains($val, '/')) {
        $n = (int) preg_replace('/[^\d]/', '', $val);
        return [$n, 0];
    }
    [$a, $b] = explode('/', $val, 2);
    return [
        (int) preg_replace('/[^\d]/', '', $a),
        (int) preg_replace('/[^\d]/', '', $b),
    ];
};

$host = (defined('ROUTER_HOST') && trim((string) ROUTER_HOST) !== '') ? trim((string) ROUTER_HOST) : trim((string) ($_SESSION['router_ip'] ?? ''));
$user = (defined('ROUTER_USER') && (string) ROUTER_USER !== '') ? (string) ROUTER_USER : (string) ($_SESSION['router_user'] ?? '');
$pass = (defined('ROUTER_PASS') && (string) ROUTER_PASS !== '') ? (string) ROUTER_PASS : (string) ($_SESSION['router_pass'] ?? '');
$port = (defined('ROUTER_PORT') && (int) ROUTER_PORT > 0) ? (int) ROUTER_PORT : (int) ($_SESSION['router_port'] ?? 8728);

if ($host === '' || $user === '' || $pass === '') {
    echo json_encode(['ok' => false, 'msg' => 'Konfigurasi router belum lengkap.'], JSON_UNESCAPED_UNICODE);
    exit;
}

$api           = new RouterosAPI();
$api->debug    = false;
$api->port     = $port > 0 ? $port : 8728;
$api->timeout  = 4;
$api->attempts = 1;

if (!$api->connect($host, $user, $pass)) {
    $detail = $api->error_str ? (' — ' . $api->error_str) : '';
    echo json_encode(['ok' => false, 'msg' => 'Gagal terhubung ke router MikroTik' . $detail], JSON_UNESCAPED_UNICODE);
    exit;
}

try {
    $params = [
        '.proplist' => '.id,name,parent,target,max-limit,limit-at,burst-limit,burst-threshold,burst-time,priority,bytes,packets,rate,packet-rate,queued-bytes,queued-packets,total-bytes,total-packets,total-rate,dropped,disabled,invalid,comment',
    ];
    if ($queueId !== '') {
        $params['?.id'] = $queueId;
    } else {
        $params['?name'] = $queueName;
    }

    $res = $api->comm('/queue/simple/print', $params);
    $row = (is_array($res) && !empty($res[0]) && is_array($res[0])) ? $res[0] : null;

    // Fallback cari by name jika .id tidak ditemukan (misal queue sempat dibuat ulang)
    if ($row === null && $queueId !== '' && $queueName !== '') {
        $res2 = $api->comm('/queue/simple/print', [
            '.proplist' => $params['.proplist'],
            '?name'     => $queueName,
        ]);
        $row = (is_array($res2) && !empty($res2[0]) && is_array($res2[0])) ? $res2[0] : null;
    }

    if ($row === null) {
        echo json_encode(['ok' => false, 'msg' => 'Simple Queue tidak ditemukan di MikroTik.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    [$rateUp, $rateDown]     = $splitPair((string) ($row['rate'] ?? '0/0'));
    [$bytesUp, $bytesDown]   = $splitPair((string) ($row['bytes'] ?? '0/0'));
    [$pktUp, $pktDown]       = $splitPair((string) ($row['packets'] ?? '0/0'));
    [$pktRateUp, $pktRateDn] = $splitPair((string) ($row['packet-rate'] ?? '0/0'));
    [$dropUp, $dropDown]     = $splitPair((string) ($row['dropped'] ?? '0/0'));
    [$maxUp, $maxDown]       = $splitPair((string) ($row['max-limit'] ?? '0/0'));
    [$qBytesUp, $qBytesDown] = $splitPair((string) ($row['queued-bytes'] ?? '0/0'));

    $disabled = strtolower((string) ($row['disabled'] ?? 'false')) === 'true';
    $invalid  = strtolower((string) ($row['invalid'] ?? 'false')) === 'true';

    echo json_encode([
        'ok'    => true,
        'ts'    => time(),
        'queue' => [
            'id'              => (string) ($row['.id'] ?? ''),
            'name'            => (string) ($row['name'] ?? ''),
            'parent'          => (string) ($row['parent'] ?? ''),
            'target'          => (string) ($row['target'] ?? ''),
            'comment'         => (string) ($row['comment'] ?? ''),
            'priority'        => (string) ($row['priority'] ?? ''),
            'max_limit_raw'   => (string) ($row['max-limit'] ?? '0/0'),
            'max_limit_fmt'   => formatMaxLimit((string) ($row['max-limit'] ?? '0/0')) ?: 'Unlimited',
            'limit_at_fmt'    => formatMaxLimit((string) ($row['limit-at'] ?? '0/0')) ?: '-',
            'burst_limit_fmt' => formatMaxLimit((string) ($row['burst-limit'] ?? '0/0')) ?: '-',
            'burst_thr_fmt'   => formatMaxLimit((string) ($row['burst-threshold'] ?? '0/0')) ?: '-',
            'burst_time'      => (string) ($row['burst-time'] ?? ''),
            'max_up'          => $maxUp,
            'max_down'        => $maxDown,
            'rate_up'         => $rateUp,
            'rate_down'       => $rateDown,
            'bytes_up'        => $bytesUp,
            'bytes_down'      => $bytesDown,
            'bytes_total'     => $bytesUp + $bytesDown,
            'packets_up'      => $pktUp,
            'packets_down'    => $pktDown,
            'pkt_rate_up'     => $pktRateUp,
            'pkt_rate_down'   => $pktRateDn,
            'dropped_up'      => $dropUp,
            'dropped_down'    => $dropDown,
            'queued_up'       => $qBytesUp,
            'queued_down'     => $qBytesDown,
            'total_bytes'     => (int) preg_replace('/[^\d]/', '', (string) ($row['total-bytes'] ?? '0')),
            'total_packets'   => (int) preg_replace('/[^\d]/', '', (string) ($row['total-packets'] ?? '0')),
            'total_rate'      => (int) preg_replace('/[^\d]/', '', (string) ($row['total-rate'] ?? '0')),
            'disabled'        => $disabled,
            'invalid'         => $invalid,
        ],
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
} catch (Throwable $e) {
    echo json_encode(['ok' => false, 'msg' => 'Error: ' . $e->getMessage()], JSON_UNESCAPED_UNICODE);
} finally {
    $api->disconnect();
}
