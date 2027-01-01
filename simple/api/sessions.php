<?php
/**
 * Nama File : api/sessions.php
 * Deskripsi : Endpoint JSON untuk sesi aktif, log, resource, traffic, dan quick-stats
 * Pemakaian :
 *   /api/sessions.php?type=hotspot|pppoe|logs|resource|traffic|quick|all
 *   &iface=ether1  (untuk type=traffic)
 */

declare(strict_types=1);

ini_set('display_errors', '0');
error_reporting(E_ALL);
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../includes/helpers.php';
require_once __DIR__ . '/../includes/connect.php';
require_once __DIR__ . '/../includes/routeros_api.class.php';

session_ensure();
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

/* ---------- GUARD ---------- */
if (!isset($_SESSION['username']) || ($_SESSION['role'] ?? '') !== 'admin') {
    http_response_code(401);
    echo json_encode(['error' => 'Unauthorized'], JSON_UNESCAPED_UNICODE);
    exit;
}

// Simpan fallback session lalu lepas lock session segera agar polling paralel tidak antre/timeout
$sessHost = trim((string) ($_SESSION['router_ip'] ?? ''));
$sessPort = (int) ($_SESSION['router_port'] ?? 8728);
$sessUser = (string) ($_SESSION['router_user'] ?? '');
$sessPass = (string) ($_SESSION['router_pass'] ?? '');
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

$type  = $_GET['type'] ?? 'all';
$iface = $_GET['iface'] ?? 'ether1';

/* ---------- KONEKSI ROUTER (sekali per request) ---------- */
$API = null;

function getRouter(): RouterosAPI
{
    global $API, $sessHost, $sessPort, $sessUser, $sessPass;
    if ($API instanceof RouterosAPI) {
        return $API;
    }

    $API = new RouterosAPI();
    $API->debug    = false;
    $API->timeout  = 5;
    $API->attempts = 1;
    $API->port     = (int) ((defined('ROUTER_PORT') && (int) ROUTER_PORT > 0) ? ROUTER_PORT : ($sessPort > 0 ? $sessPort : 8728));

    $host = (defined('ROUTER_HOST') && trim((string) ROUTER_HOST) !== '') ? trim((string) ROUTER_HOST) : $sessHost;
    $user = (defined('ROUTER_USER') && (string) ROUTER_USER !== '') ? (string) ROUTER_USER : $sessUser;
    $pass = (defined('ROUTER_PASS') && (string) ROUTER_PASS !== '') ? (string) ROUTER_PASS : $sessPass;

    if ($host === '' || $user === '' || $pass === '') {
        throw new RuntimeException('Konfigurasi router MikroTik belum lengkap. Atur di menu Settings.');
    }

    if (!$API->connect($host, $user, $pass)) {
        $detail = $API->error_str ? (' — ' . $API->error_str) : '';
        throw new RuntimeException('Gagal terhubung ke MikroTik (' . $host . ':' . $API->port . ')' . $detail);
    }
    return $API;
}

function fetchRouter(string $path): array
{
    $rows = getRouter()->comm($path);
    return is_array($rows) ? $rows : [];
}

/* ---------- DATA ---------- */
function getHotspotActive(): array
{
    return array_map(fn($r) => [
        'user'     => $r['user'] ?? '-',
        'address'  => $r['address'] ?? '-',
        'mac'      => $r['mac-address'] ?? '-',
        'uptime'   => $r['uptime'] ?? '-',
        'bytesIn'  => (int) ($r['bytes-in'] ?? 0),
        'bytesOut' => (int) ($r['bytes-out'] ?? 0),
        'server'   => $r['server'] ?? '-',
    ], fetchRouter('/ip/hotspot/active/print'));
}

function getPppoeActive(): array
{
    return array_map(fn($r) => [
        'name'     => $r['name'] ?? '-',
        'address'  => $r['address'] ?? '-',
        'callerId' => $r['caller-id'] ?? '-',
        'service'  => $r['service'] ?? '-',
        'uptime'   => $r['uptime'] ?? '-',
    ], fetchRouter('/ppp/active/print'));
}

function getLogs(int $limit = 50): array
{
    $rows = array_slice(array_reverse(fetchRouter('/log/print')), 0, $limit);
    return array_map(fn($r) => [
        'time'    => $r['time'] ?? '-',
        'topics'  => $r['topics'] ?? '-',
        'message' => $r['message'] ?? '-',
    ], $rows);
}

function getResource(): array
{
    $r = fetchRouter('/system/resource/print')[0] ?? [];
    $identity = fetchRouter('/system/identity/print')[0]['name'] ?? 'MikroTik';
    $board    = fetchRouter('/system/routerboard/print')[0]['board-name'] ?? ($r['board-name'] ?? '-');

    return [
        'identity'  => $identity,
        'uptime'    => $r['uptime'] ?? '-',
        'version'   => $r['version'] ?? '-',
        'board'     => $board,
        'cpu_load'  => (int) ($r['cpu-load'] ?? 0),
        'ram_total' => (int) ($r['total-memory'] ?? 0),
        'ram_free'  => (int) ($r['free-memory'] ?? 0),
    ];
}

function getTraffic(string $iface): array
{
    // Mengambil rx/tx bps real-time untuk satu interface
    $rows = getRouter()->comm('/interface/monitor-traffic', [
        'interface' => $iface,
        'once'      => '',
    ]);
    $r = $rows[0] ?? [];
    return [
        'rx' => (int) ($r['rx-bits-per-second'] ?? 0),
        'tx' => (int) ($r['tx-bits-per-second'] ?? 0),
    ];
}

function getAllInterfaces(): array
{
    return array_map(fn($r) => [
        'name'    => $r['name'] ?? '-',
        'type'    => $r['type'] ?? '-',
        'running' => ($r['running'] ?? 'false') === 'true',
    ], fetchRouter('/interface/print'));
}

function normalizeIncomeDate(string $value): ?string
{
    $value = trim($value);
    if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $value, $m)) {
        $dt = DateTime::createFromFormat('!Y-m-d', $m[1]);
        if ($dt && $dt->format('Y-m-d') === $m[1]) {
            return $m[1];
        }
    }
    if (preg_match('/^([A-Za-z]{3})\/(\d{1,2})\/(\d{4})/', $value, $m)) {
        $dt = DateTime::createFromFormat('!M/d/Y', ucfirst(strtolower($m[1])) . '/' . $m[2] . '/' . $m[3]);
        if ($dt) {
            return $dt->format('Y-m-d');
        }
    }
    return null;
}

function getIncomeSummary(): array
{
    $sumMonth    = 0;
    $sumDaily    = 0;
    $monthPrefix = date('Y-m');
    $todayStr    = date('Y-m-d');

    // 1. Sumber utama: /system/script di MikroTik (sama persis dengan Laporan Income: Voucher Mikhmon + Bulanan DoITWifi)
    try {
        $scripts = getRouter()->comm('/system/script/print', [
            '.proplist' => 'name,comment',
        ]);
        if (is_array($scripts)) {
            foreach ($scripts as $item) {
                $name    = trim((string) ($item['name'] ?? ''));
                $comment = strtolower(trim((string) ($item['comment'] ?? '')));
                if ($name === '') {
                    continue;
                }

                $date   = null;
                $amount = 0;

                if (str_contains($name, '-|-') || str_contains($comment, 'mikhmon')) {
                    $parts = explode('-|-', $name);
                    if (count($parts) < 4) {
                        continue;
                    }
                    $date      = normalizeIncomeDate((string) $parts[0]);
                    $priceText = preg_replace('/[^\d]/', '', trim((string) ($parts[3] ?? ''))) ?? '';
                    $amount    = $priceText !== '' ? (int) $priceText : 0;
                } elseif (str_contains($comment, 'doitwifi')) {
                    $parts = explode('|', $name);
                    if (count($parts) < 4) {
                        continue;
                    }
                    $priceText = preg_replace('/[^\d]/', '', (string) $parts[2]) ?? '';
                    $date      = normalizeIncomeDate((string) end($parts));
                    $amount    = $priceText !== '' ? (int) $priceText : 0;
                } else {
                    continue;
                }

                if ($date === null || $amount <= 0) {
                    continue;
                }

                if (str_starts_with($date, $monthPrefix)) {
                    $sumMonth += $amount;
                }
                if ($date === $todayStr) {
                    $sumDaily += $amount;
                }
            }
        }
    } catch (Throwable $e) {
        error_log('sessions income mikrotik: ' . $e->getMessage());
    }

    // 2. Fallback: baca storage/order.sqlite jika belum ada pencatatan script di MikroTik
    if ($sumMonth === 0 && $sumDaily === 0) {
        $orderDbPath = __DIR__ . '/../../storage/order.sqlite';
        if (is_file($orderDbPath) && filesize($orderDbPath) > 0) {
            try {
                $pdo = new PDO('sqlite:' . $orderDbPath, null, null, [
                    PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                ]);

                $stMonth = $pdo->prepare(
                    "SELECT COALESCE(SUM(CASE WHEN paid_amount > 0 THEN paid_amount ELSE total END), 0)
                     FROM orders
                     WHERE status = 'paid' AND COALESCE(paid_at, created_at) LIKE :m"
                );
                $stMonth->execute([':m' => $monthPrefix . '%']);
                $sumMonth = (int) $stMonth->fetchColumn();

                $stDay = $pdo->prepare(
                    "SELECT COALESCE(SUM(CASE WHEN paid_amount > 0 THEN paid_amount ELSE total END), 0)
                     FROM orders
                     WHERE status = 'paid' AND COALESCE(paid_at, created_at) LIKE :d"
                );
                $stDay->execute([':d' => $todayStr . '%']);
                $sumDaily = (int) $stDay->fetchColumn();
            } catch (Throwable $e) {
                error_log('sessions income sqlite: ' . $e->getMessage());
            }
        }
    }

    return ['sumMonth' => $sumMonth, 'sumDaily' => $sumDaily];
}

function getQuickStats(): array
{
    $activeRows = fetchRouter('/ip/hotspot/active/print');
    $hostRows   = fetchRouter('/ip/hotspot/host/print');
    $pppoe      = count(fetchRouter('/ppp/active/print'));
    $users      = count(fetchRouter('/ip/hotspot/user/print'));
    $netwatchUp = count(array_filter(
        fetchRouter('/tool/netwatch/print'),
        fn($n) => ($n['status'] ?? '') === 'up'
    ));
    $income = getIncomeSummary();

    $activeVoucher = count($activeRows);
    $activeMacs = [];
    foreach ($activeRows as $row) {
        $mac = strtoupper(trim((string) ($row['mac-address'] ?? '')));
        if ($mac !== '') {
            $activeMacs[$mac] = true;
        }
    }

    $bindingMacs = [];
    $activeBinding = 0;
    foreach ($hostRows as $host) {
        if (($host['bypassed'] ?? 'false') !== 'true') {
            continue;
        }
        $mac = strtoupper(trim((string) ($host['mac-address'] ?? '')));
        if ($mac !== '') {
            if (isset($activeMacs[$mac]) || isset($bindingMacs[$mac])) {
                continue;
            }
            $bindingMacs[$mac] = true;
        }
        $activeBinding++;
    }

    return [
        'userActive'        => $activeVoucher + $activeBinding,
        'userActiveVoucher' => $activeVoucher,
        'userActiveBinding' => $activeBinding,
        'userCount'         => $users,
        'ppoeActive'        => $pppoe,
        'netwatchUp'        => $netwatchUp,
        'sumMonth'          => $income['sumMonth'],
        'sumDaily'          => $income['sumDaily'],
    ];
}

/* ---------- ROUTING ---------- */
try {
    $result = match ($type) {
        'hotspot'  => getHotspotActive(),
        'pppoe'    => getPppoeActive(),
        'logs'     => getLogs(),
        'resource' => getResource(),
        'traffic'  => getTraffic($iface),
        'ifaces'   => getAllInterfaces(),
        'quick'    => getQuickStats(),
        default    => [
            'hotspot'  => getHotspotActive(),
            'pppoe'    => getPppoeActive(),
            'logs'     => getLogs(),
            'resource' => getResource(),
            'ifaces'   => getAllInterfaces(),
        ],
    };
    echo json_encode($result, JSON_UNESCAPED_UNICODE);
} catch (Throwable $e) {
    http_response_code(500);
    echo json_encode(['error' => $e->getMessage()], JSON_UNESCAPED_UNICODE);
} finally {
    if ($API instanceof RouterosAPI) {
        $API->disconnect();
    }
}