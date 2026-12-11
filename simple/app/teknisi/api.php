<?php
/**
 * ==========================================================================
 * api.php — JSON API Terpusat untuk Peta Jaringan (Server/ODC/ODP/Pelanggan/Jalur)
 *           dan Dashboard Teknisi (Tugas PSB & Gangguan + Cek Pelanggan MikroTik)
 * Path    : simple/app/teknisi/api.php (Routes: /simple/teknisi/api & /simple/rpc/map)
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../includes/helpers.php';
require_once __DIR__ . '/../../includes/connect.php';
require_once __DIR__ . '/../../../db/netmap.php';
require_once __DIR__ . '/../../../db/agenda.php';

session_ensure();

function tekJson(array $payload, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
    echo json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

$role = (string) ($_SESSION['role'] ?? '');
if (!in_array($role, ['teknisi', 'admin'], true)) {
    tekJson(['ok' => false, 'message' => 'Akses ditolak. Silakan login sebagai Teknisi atau Admin.'], 401);
}

$actor  = (string) ($_SESSION['username'] ?? $role);
$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));

$rawBody = file_get_contents('php://input') ?: '';
$jsonIn  = json_decode($rawBody, true);
$in      = is_array($jsonIn) ? array_merge($_POST, $jsonIn) : $_POST;
$action  = trim((string) ($_GET['action'] ?? $in['action'] ?? 'map_data'));

if (empty($_SESSION['teknisi_csrf'])) {
    $_SESSION['teknisi_csrf'] = bin2hex(random_bytes(24));
}
$tekCsrfToken = (string) $_SESSION['teknisi_csrf'];
// Lepas session lock agar polling auto-refresh peta tidak menghambat request halaman lain
if (session_status() === PHP_SESSION_ACTIVE) {
    session_write_close();
}

function tekVerifyCsrf(array $in): void
{
    global $tekCsrfToken;
    $tok  = (string) ($tekCsrfToken ?? $_SESSION['teknisi_csrf'] ?? '');
    $sent = trim((string) ($_SERVER['HTTP_X_CSRF_TOKEN'] ?? $in['csrf'] ?? ''));
    if ($tok === '' || $sent === '' || !hash_equals($tok, $sent)) {
        tekJson(['ok' => false, 'message' => 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.'], 403);
    }
}

function tekLoadTickets(string $type = '', string $status = '', string $q = ''): array
{
    $pdo    = agendaEnsureTable();
    $rid    = agendaActiveRouterId();
    $where  = ["router_id = :rid", "type IN ('psb','trouble')"];
    $params = [':rid' => $rid];

    if (in_array($type, ['psb', 'trouble'], true)) {
        $where[]        = 'type = :type';
        $params[':type'] = $type;
    }
    if (in_array($status, ['baru', 'proses', 'selesai', 'batal'], true)) {
        $where[]          = 'status = :status';
        $params[':status'] = $status;
    } elseif ($status === 'aktif') {
        $where[] = "status IN ('baru','proses')";
    }
    if ($q !== '') {
        $where[]     = '(ticket_no LIKE :q OR customer_name LIKE :q OR phone LIKE :q OR address LIKE :q OR package_name LIKE :q OR description LIKE :q OR technician LIKE :q)';
        $params[':q'] = '%' . $q . '%';
    }

    $sql = 'SELECT * FROM agenda_tickets WHERE ' . implode(' AND ', $where)
        . " ORDER BY CASE status WHEN 'baru' THEN 0 WHEN 'proses' THEN 1 WHEN 'selesai' THEN 2 ELSE 3 END, id DESC LIMIT 120";
    $st = $pdo->prepare($sql);
    $st->execute($params);
    $items = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];

    $counts = agendaSummaryCounts($rid);
    $today  = date('Y-m-d');
    $stDone = $pdo->prepare("SELECT COUNT(*) FROM agenda_tickets WHERE router_id = :rid AND type IN ('psb','trouble') AND status = 'selesai' AND substr(updated_at, 1, 10) = :d");
    $stDone->execute([':rid' => $rid, ':d' => $today]);
    $doneToday = (int) $stDone->fetchColumn();

    return [
        'items'  => $items,
        'counts' => [
            'psb_baru'       => (int) ($counts['psb_baru'] ?? 0),
            'psb_proses'     => (int) ($counts['psb_proses'] ?? 0),
            'psb_open'       => (int) ($counts['psb_open'] ?? 0),
            'trouble_baru'   => (int) ($counts['trouble_baru'] ?? 0),
            'trouble_proses' => (int) ($counts['trouble_proses'] ?? 0),
            'trouble_open'   => (int) ($counts['trouble_open'] ?? 0),
            'open_total'     => (int) ($counts['psb_open'] ?? 0) + (int) ($counts['trouble_open'] ?? 0),
            'done_today'     => $doneToday,
            'done_total'     => (int) ($counts['done_total'] ?? 0),
        ],
    ];
}

function tekGuessNodeTypeFromText(string $text): string
{
    $t = strtolower($text);
    if (preg_match('/\b(server|olt|pop|core|mikrotik|router|ccr|rb\d)\b/', $t)) {
        return 'server';
    }
    if (str_contains($t, 'odc')) {
        return 'odc';
    }
    if (str_contains($t, 'odp')) {
        return 'odp';
    }
    if (preg_match('/\b(ap|hotspot|sector|bts|tower|rocket|omni|nanostation|litebeam|mimosa|cambium|unifi)\b/', $t)) {
        return 'ap';
    }
    return 'pelanggan';
}

function tekExtractPhone(string $text): string
{
    if (preg_match('/(?:\+?62|0)8[0-9\-\s]{7,13}/', $text, $m)) {
        return preg_replace('/[^\d+]/', '', $m[0]) ?? '';
    }
    return '';
}

function tekFetchMikrotikSnapshot(): array
{
    $out = [
        'online'      => false,
        'error'       => '',
        'ppp_active'  => [], // lower(name) => [...]
        'ppp_secrets' => [], // list
        'netwatch'    => [], // list
        'netwatch_ip' => [], // ip => [...]
        'queues'      => [], // list
    ];

    try {
        if (!function_exists('api') || !defined('ROUTER_HOST') || trim((string) ROUTER_HOST) === '') {
            $out['error'] = 'Router MikroTik belum dikonfigurasi.';
            return $out;
        }

        $fp = @fsockopen((string) ROUTER_HOST, (int) (defined('ROUTER_PORT') ? ROUTER_PORT : 8728), $en, $es, 2);
        if (!$fp) {
            $out['error'] = 'Router MikroTik sedang tidak terjangkau.';
            return $out;
        }
        fclose($fp);
        $out['online'] = true;

        // 1. PPPoE Active
        try {
            $pppActive = api('/ppp/active/print');
            if (is_array($pppActive)) {
                foreach ($pppActive as $pa) {
                    $u = trim((string) ($pa['name'] ?? ''));
                    if ($u !== '') {
                        $out['ppp_active'][strtolower($u)] = [
                            'name'      => $u,
                            'ip'        => trim((string) ($pa['address'] ?? '')),
                            'uptime'    => trim((string) ($pa['uptime'] ?? '')),
                            'caller_id' => trim((string) ($pa['caller-id'] ?? '')),
                            'service'   => trim((string) ($pa['service'] ?? 'pppoe')),
                        ];
                    }
                }
            }
        } catch (Throwable) {
            // abaikan
        }

        // 2. PPPoE Secrets
        try {
            $pppSecrets = api('/ppp/secret/print');
            if (is_array($pppSecrets)) {
                $out['ppp_secrets'] = $pppSecrets;
            }
        } catch (Throwable) {
            // abaikan
        }

        // 3. Tool Netwatch
        try {
            $nwList = api('/tool/netwatch/print');
            if (is_array($nwList)) {
                foreach ($nwList as $nw) {
                    $host = trim((string) ($nw['host'] ?? ''));
                    if ($host === '') {
                        continue;
                    }
                    $dis    = (($nw['disabled'] ?? 'false') === 'true');
                    $stRaw  = strtolower(trim((string) ($nw['status'] ?? 'unknown')));
                    $cmt    = trim((string) ($nw['comment'] ?? ''));
                    $since  = trim((string) ($nw['since'] ?? ''));
                    $type   = trim((string) ($nw['type'] ?? 'icmp'));
                    $interv = trim((string) ($nw['interval'] ?? ''));
                    $entry  = [
                        'host'     => $host,
                        'comment'  => $cmt,
                        'name'     => $cmt !== '' ? $cmt : $host,
                        'status'   => $dis ? 'nonaktif' : ($stRaw === 'up' ? 'up' : ($stRaw === 'down' ? 'down' : $stRaw)),
                        'is_up'    => (!$dis && $stRaw === 'up'),
                        'disabled' => $dis,
                        'since'    => $since,
                        'nw_type'  => $type,
                        'interval' => $interv,
                    ];
                    $out['netwatch'][]        = $entry;
                    $out['netwatch_ip'][$host] = $entry;
                }
            }
        } catch (Throwable) {
            // abaikan
        }

        // 4. Simple Queue
        try {
            $queues = api('/queue/simple/print');
            if (is_array($queues)) {
                $out['queues'] = $queues;
            }
        } catch (Throwable) {
            // abaikan
        }
    } catch (Throwable $e) {
        $out['error'] = $e->getMessage();
    }

    return $out;
}

function tekFetchMikrotikClients(string $search = '', string $sourceFilter = ''): array
{
    $snap = tekFetchMikrotikSnapshot();
    $counts = [
        'pppoe_total'    => 0,
        'pppoe_online'   => 0,
        'pppoe_offline'  => 0,
        'netwatch_total' => 0,
        'netwatch_up'    => 0,
        'netwatch_down'  => 0,
        'queue_total'    => 0,
    ];

    if (!$snap['online']) {
        return ['online' => false, 'clients' => [], 'counts' => $counts, 'error' => $snap['error']];
    }

    // Cek node yang sudah terdaftar di peta agar bisa ditandai "Sudah di Peta"
    $mapData    = netmapListAll();
    $mappedUser = [];
    $mappedIp   = [];
    foreach ($mapData['nodes'] as $mn) {
        $pu = strtolower(trim((string) ($mn['pppoe_user'] ?? '')));
        $ip = trim((string) ($mn['ip_address'] ?? ''));
        if ($pu !== '') {
            $mappedUser[$pu] = (int) $mn['id'];
        }
        if ($ip !== '') {
            $mappedIp[$ip] = (int) $mn['id'];
        }
    }

    $clients   = [];
    $activeMap = $snap['ppp_active'];
    $seen      = [];

    // 1. PPPoE Secrets (cek langsung ke PPPoE Active -> jika ada di active berarti AKTIF/ONLINE)
    foreach ($snap['ppp_secrets'] as $ps) {
        $u = trim((string) ($ps['name'] ?? ''));
        if ($u === '') {
            continue;
        }
        $key      = strtolower($u);
        $act      = $activeMap[$key] ?? null;
        $ip       = ($act !== null && $act['ip'] !== '') ? $act['ip'] : trim((string) ($ps['remote-address'] ?? ''));
        $prof     = trim((string) ($ps['profile'] ?? ''));
        $cmt      = trim((string) ($ps['comment'] ?? ''));
        $dis      = (($ps['disabled'] ?? 'false') === 'true');
        $lastOut  = trim((string) ($ps['last-logged-out'] ?? ''));
        $isOnline = (!$dis && $act !== null);
        $status   = $dis ? 'nonaktif' : ($isOnline ? 'online' : 'offline');
        $mapSt    = $dis ? 'nonaktif' : ($isOnline ? 'aktif' : 'gangguan');

        $counts['pppoe_total']++;
        if ($isOnline) {
            $counts['pppoe_online']++;
        } elseif (!$dis) {
            $counts['pppoe_offline']++;
        }

        $mappedId = $mappedUser[$key] ?? ($ip !== '' ? ($mappedIp[$ip] ?? 0) : 0);
        $seen['ppp:' . $key] = true;

        $clients[] = [
            'source'         => 'pppoe',
            'name'           => $u,
            'username'       => $u,
            'ip'             => $ip,
            'profile'        => $prof,
            'phone'          => tekExtractPhone($cmt),
            'status'         => $status,
            'map_status'     => $mapSt,
            'is_active'      => $isOnline,
            'uptime'         => $act['uptime'] ?? '',
            'caller_id'      => $act['caller_id'] ?? trim((string) ($ps['caller-id'] ?? '')),
            'last_logout'    => $lastOut,
            'since'          => '',
            'comment'        => $cmt,
            'suggested_type' => 'pelanggan',
            'mapped'         => $mappedId > 0,
            'mapped_node_id' => $mappedId,
        ];
    }

    // 2. Tool Netwatch (Server / AP / OLT / Static Client)
    foreach ($snap['netwatch'] as $nw) {
        $host   = $nw['host'];
        $name   = $nw['name'];
        $status = $nw['status'];
        $isUp   = $nw['is_up'];
        $dis    = $nw['disabled'];
        $mapSt  = $dis ? 'nonaktif' : ($isUp ? 'aktif' : 'gangguan');

        $counts['netwatch_total']++;
        if ($isUp) {
            $counts['netwatch_up']++;
        } elseif (!$dis) {
            $counts['netwatch_down']++;
        }

        $mappedId = $mappedIp[$host] ?? 0;
        $clients[] = [
            'source'         => 'netwatch',
            'name'           => $name,
            'username'       => '',
            'ip'             => $host,
            'profile'        => strtoupper($nw['nw_type'] ?: 'ICMP') . ($nw['interval'] !== '' ? ' · ' . $nw['interval'] : ''),
            'phone'          => tekExtractPhone($nw['comment']),
            'status'         => $status,
            'map_status'     => $mapSt,
            'is_active'      => $isUp,
            'uptime'         => '',
            'caller_id'      => '',
            'last_logout'    => '',
            'since'          => $nw['since'],
            'comment'        => $nw['comment'],
            'suggested_type' => tekGuessNodeTypeFromText($name),
            'mapped'         => $mappedId > 0,
            'mapped_node_id' => $mappedId,
        ];
    }

    // 3. Simple Queue (pelanggan static / bulanan)
    $parent = defined('QUEUE_PARENT') ? trim((string) QUEUE_PARENT) : '';
    foreach ($snap['queues'] as $q) {
        if ($parent !== '' && trim((string) ($q['parent'] ?? '')) !== $parent) {
            continue;
        }
        $rawName = trim((string) ($q['name'] ?? ''));
        if ($rawName === '') {
            continue;
        }
        $target = trim((string) ($q['target'] ?? ''));
        $ip     = explode('/', explode(',', $target)[0])[0];
        $cmt    = trim((string) ($q['comment'] ?? ''));
        $parts  = explode(',', $cmt);
        $wa     = trim((string) ($parts[5] ?? ''));
        $stCode = strtolower(trim((string) ($parts[3] ?? '')));
        $dis    = (($q['disabled'] ?? 'false') === 'true');

        $cleanName = preg_replace('/@?(?:kwhotspot(?:\.net)?|kwmedia(?:\.id)?)/i', '', $rawName) ?? $rawName;
        $cleanName = trim($cleanName) ?: $rawName;

        $key = 'sq:' . strtolower($rawName);
        if (isset($seen[$key])) {
            continue;
        }
        $seen[$key] = true;
        $counts['queue_total']++;

        // Cek apakah IP queue ini juga dipantau di Netwatch
        $nwMatch  = ($ip !== '' && isset($snap['netwatch_ip'][$ip])) ? $snap['netwatch_ip'][$ip] : null;
        $status   = $dis ? 'nonaktif' : ($nwMatch ? ($nwMatch['is_up'] ? 'up' : 'down') : ($stCode === 'l' || $stCode === 'lunas' ? 'lunas' : ($stCode !== '' ? 'belum' : 'aktif')));
        $mapSt    = $dis ? 'nonaktif' : ($nwMatch ? ($nwMatch['is_up'] ? 'aktif' : 'gangguan') : 'aktif');
        $mappedId = $mappedUser[strtolower($rawName)] ?? ($ip !== '' ? ($mappedIp[$ip] ?? 0) : 0);

        $clients[] = [
            'source'         => 'queue',
            'name'           => $cleanName,
            'username'       => $rawName,
            'ip'             => $ip,
            'profile'        => trim((string) ($q['max-limit'] ?? '')),
            'phone'          => $wa !== '' ? $wa : tekExtractPhone($cmt),
            'status'         => $status,
            'map_status'     => $mapSt,
            'is_active'      => !$dis && ($nwMatch ? $nwMatch['is_up'] : true),
            'uptime'         => trim((string) ($parts[2] ?? '')),
            'caller_id'      => '',
            'last_logout'    => '',
            'since'          => $nwMatch['since'] ?? '',
            'comment'        => $cmt,
            'suggested_type' => 'pelanggan',
            'mapped'         => $mappedId > 0,
            'mapped_node_id' => $mappedId,
        ];
    }

    if (in_array($sourceFilter, ['pppoe', 'netwatch', 'queue'], true)) {
        $clients = array_values(array_filter($clients, static fn(array $c): bool => $c['source'] === $sourceFilter));
    }

    if ($search !== '') {
        $needle  = strtolower($search);
        $clients = array_values(array_filter($clients, static function (array $c) use ($needle): bool {
            $hay = strtolower(implode(' ', [
                (string) ($c['name'] ?? ''),
                (string) ($c['username'] ?? ''),
                (string) ($c['ip'] ?? ''),
                (string) ($c['phone'] ?? ''),
                (string) ($c['profile'] ?? ''),
                (string) ($c['comment'] ?? ''),
                (string) ($c['source'] ?? ''),
            ]));
            return str_contains($hay, $needle);
        }));
    }

    return [
        'online'  => true,
        'clients' => array_slice($clients, 0, 400),
        'counts'  => $counts,
        'error'   => '',
    ];
}

function tekComputeLiveNodeStatus(): array
{
    $snap = tekFetchMikrotikSnapshot();
    if (!$snap['online']) {
        return [
            'online'     => false,
            'checked_at' => date('H:i:s') . ' WIB',
            'error'      => $snap['error'],
            'by_node_id' => [],
            'summary'    => ['tracked' => 0, 'online' => 0, 'offline' => 0],
        ];
    }

    $secretByUser = [];
    foreach ($snap['ppp_secrets'] as $ps) {
        $u = strtolower(trim((string) ($ps['name'] ?? '')));
        if ($u !== '') {
            $secretByUser[$u] = $ps;
        }
    }
    $activeByUser = $snap['ppp_active'];
    $activeByIp   = [];
    foreach ($activeByUser as $act) {
        if ($act['ip'] !== '') {
            $activeByIp[$act['ip']] = $act;
        }
    }
    $nwByIp = $snap['netwatch_ip'];

    $mapData = netmapListAll();
    $byNode  = [];
    $sum     = ['tracked' => 0, 'online' => 0, 'offline' => 0, 'pppoe_online' => 0, 'pppoe_offline' => 0, 'netwatch_up' => 0, 'netwatch_down' => 0];

    foreach ($mapData['nodes'] as $n) {
        $nid = (int) $n['id'];
        $pu  = strtolower(trim((string) ($n['pppoe_user'] ?? '')));
        $ip  = trim((string) ($n['ip_address'] ?? ''));

        $info = null;

        // Prioritas 1: Match PPPoE Secret / Active via pppoe_user
        if ($pu !== '' && (isset($activeByUser[$pu]) || isset($secretByUser[$pu]))) {
            $act = $activeByUser[$pu] ?? null;
            $sec = $secretByUser[$pu] ?? null;
            $dis = $sec && (($sec['disabled'] ?? 'false') === 'true');
            $isOn = (!$dis && $act !== null);
            $info = [
                'source'      => 'pppoe',
                'live_state'  => $dis ? 'nonaktif' : ($isOn ? 'aktif' : 'gangguan'),
                'label'       => $dis ? 'PPPoE Disabled' : ($isOn ? 'PPPoE ONLINE' : 'PPPoE OFFLINE'),
                'ip'          => ($act && $act['ip'] !== '') ? $act['ip'] : trim((string) ($sec['remote-address'] ?? $ip)),
                'uptime'      => $act['uptime'] ?? '',
                'caller_id'   => $act['caller_id'] ?? trim((string) ($sec['caller-id'] ?? '')),
                'profile'     => trim((string) ($sec['profile'] ?? '')),
                'last_logout' => trim((string) ($sec['last-logged-out'] ?? '')),
                'since'       => '',
            ];
            if ($isOn) {
                $sum['pppoe_online']++;
            } elseif (!$dis) {
                $sum['pppoe_offline']++;
            }
        }
        // Prioritas 2: Match Netwatch via IP
        elseif ($ip !== '' && isset($nwByIp[$ip])) {
            $nw  = $nwByIp[$ip];
            $dis = $nw['disabled'];
            $up  = $nw['is_up'];
            $info = [
                'source'      => 'netwatch',
                'live_state'  => $dis ? 'nonaktif' : ($up ? 'aktif' : 'gangguan'),
                'label'       => $dis ? 'Netwatch Disabled' : ($up ? 'Netwatch UP' : 'Netwatch DOWN'),
                'ip'          => $ip,
                'uptime'      => '',
                'caller_id'   => '',
                'profile'     => strtoupper($nw['nw_type'] ?: 'ICMP'),
                'last_logout' => '',
                'since'       => $nw['since'],
            ];
            if ($up) {
                $sum['netwatch_up']++;
            } elseif (!$dis) {
                $sum['netwatch_down']++;
            }
        }
        // Prioritas 3: Match PPPoE Active via IP
        elseif ($ip !== '' && isset($activeByIp[$ip])) {
            $act = $activeByIp[$ip];
            $info = [
                'source'      => 'pppoe',
                'live_state'  => 'aktif',
                'label'       => 'PPPoE ONLINE',
                'ip'          => $ip,
                'uptime'      => $act['uptime'],
                'caller_id'   => $act['caller_id'],
                'profile'     => '',
                'last_logout' => '',
                'since'       => '',
            ];
            $sum['pppoe_online']++;
        }

        if ($info !== null) {
            $byNode[(string) $nid] = $info;
            $sum['tracked']++;
            if ($info['live_state'] === 'aktif') {
                $sum['online']++;
            } elseif ($info['live_state'] === 'gangguan') {
                $sum['offline']++;
            }
        }
    }

    return [
        'online'     => true,
        'checked_at' => date('H:i:s') . ' WIB',
        'error'      => '',
        'by_node_id' => $byNode,
        'summary'    => $sum,
    ];
}

try {
    switch ($action) {
        case 'map_data':
            $map = netmapListAll();
            tekJson([
                'ok'          => true,
                'role'        => $role,
                'actor'       => $actor,
                'router_id'   => netmapActiveRouterId(),
                'router_name' => defined('ROUTER_NAME') ? (string) ROUTER_NAME : '',
                'nodes'       => $map['nodes'],
                'links'       => $map['links'],
                'summary'     => $map['summary'],
            ]);

        case 'save_node':
            if ($method !== 'POST') {
                tekJson(['ok' => false, 'message' => 'Method POST diperlukan.'], 405);
            }
            tekVerifyCsrf($in);
            $node = netmapSaveNode($in, $actor);
            $map  = netmapListAll();
            tekJson([
                'ok'      => true,
                'message' => !empty($in['id']) ? 'Titik lokasi berhasil diperbarui.' : 'Titik lokasi berhasil ditambahkan ke peta.',
                'node'    => $node,
                'nodes'   => $map['nodes'],
                'links'   => $map['links'],
                'summary' => $map['summary'],
            ]);

        case 'move_node':
            if ($method !== 'POST') {
                tekJson(['ok' => false, 'message' => 'Method POST diperlukan.'], 405);
            }
            tekVerifyCsrf($in);
            netmapMoveNode((int) ($in['id'] ?? 0), (float) ($in['lat'] ?? 0), (float) ($in['lng'] ?? 0), $actor);
            $map = netmapListAll();
            tekJson([
                'ok'      => true,
                'message' => 'Koordinat titik berhasil diperbarui.',
                'nodes'   => $map['nodes'],
                'links'   => $map['links'],
                'summary' => $map['summary'],
            ]);

        case 'delete_node':
            if ($method !== 'POST') {
                tekJson(['ok' => false, 'message' => 'Method POST diperlukan.'], 405);
            }
            tekVerifyCsrf($in);
            netmapDeleteNode((int) ($in['id'] ?? 0));
            $map = netmapListAll();
            tekJson([
                'ok'      => true,
                'message' => 'Titik lokasi dan jalur terkait berhasil dihapus.',
                'nodes'   => $map['nodes'],
                'links'   => $map['links'],
                'summary' => $map['summary'],
            ]);

        case 'save_link':
            if ($method !== 'POST') {
                tekJson(['ok' => false, 'message' => 'Method POST diperlukan.'], 405);
            }
            tekVerifyCsrf($in);
            $link = netmapSaveLink($in, $actor);
            $map  = netmapListAll();
            tekJson([
                'ok'      => true,
                'message' => !empty($in['id']) ? 'Jalur kabel berhasil diperbarui.' : 'Jalur kabel berhasil disimpan.',
                'link'    => $link,
                'nodes'   => $map['nodes'],
                'links'   => $map['links'],
                'summary' => $map['summary'],
            ]);

        case 'delete_link':
            if ($method !== 'POST') {
                tekJson(['ok' => false, 'message' => 'Method POST diperlukan.'], 405);
            }
            tekVerifyCsrf($in);
            netmapDeleteLink((int) ($in['id'] ?? 0));
            $map = netmapListAll();
            tekJson([
                'ok'      => true,
                'message' => 'Jalur kabel berhasil dihapus.',
                'nodes'   => $map['nodes'],
                'links'   => $map['links'],
                'summary' => $map['summary'],
            ]);

        case 'mikrotik_clients':
            $q   = trim((string) ($_GET['q'] ?? $in['q'] ?? ''));
            $src = strtolower(trim((string) ($_GET['source'] ?? $in['source'] ?? '')));
            $res = tekFetchMikrotikClients($q, $src);
            tekJson([
                'ok'      => true,
                'online'  => $res['online'],
                'clients' => $res['clients'],
                'counts'  => $res['counts'],
                'error'   => $res['error'],
            ]);

        case 'live_status':
            $live = tekComputeLiveNodeStatus();
            tekJson([
                'ok'         => true,
                'online'     => $live['online'],
                'checked_at' => $live['checked_at'],
                'error'      => $live['error'],
                'by_node_id' => $live['by_node_id'],
                'summary'    => $live['summary'],
            ]);

        case 'tickets':
            $type   = strtolower(trim((string) ($_GET['type'] ?? '')));
            $status = strtolower(trim((string) ($_GET['status'] ?? '')));
            $q      = trim((string) ($_GET['q'] ?? ''));
            $res    = tekLoadTickets($type, $status, $q);
            $map    = netmapListAll();
            tekJson([
                'ok'          => true,
                'items'       => $res['items'],
                'counts'      => $res['counts'],
                'map_summary' => $map['summary'],
            ]);

        case 'ticket_update':
            if ($method !== 'POST') {
                tekJson(['ok' => false, 'message' => 'Method POST diperlukan.'], 405);
            }
            tekVerifyCsrf($in);
            $tid = (int) ($in['id'] ?? 0);
            if ($tid <= 0) {
                tekJson(['ok' => false, 'message' => 'ID tiket tidak valid.'], 400);
            }

            $pdo = agendaEnsureTable();
            $rid = agendaActiveRouterId();
            $st  = $pdo->prepare("SELECT * FROM agenda_tickets WHERE id = :id AND router_id = :rid AND type IN ('psb','trouble') LIMIT 1");
            $st->execute([':id' => $tid, ':rid' => $rid]);
            $ticket = $st->fetch(PDO::FETCH_ASSOC);
            if (!$ticket) {
                tekJson(['ok' => false, 'message' => 'Tiket PSB/Gangguan tidak ditemukan.'], 404);
            }

            $fields = [];
            $newSt  = strtolower(trim((string) ($in['status'] ?? '')));
            if (in_array($newSt, ['baru', 'proses', 'selesai', 'batal'], true)) {
                $fields['status'] = $newSt;
            }
            $techName = trim((string) ($in['technician'] ?? ''));
            if ($techName !== '') {
                $fields['technician'] = $techName;
            } elseif ($newSt === 'proses' || $newSt === 'selesai') {
                $curTech = trim((string) ($ticket['technician'] ?? ''));
                $fields['technician'] = $curTech !== '' ? $curTech : $actor;
            }

            $note = trim((string) ($in['note'] ?? ''));
            if ($note !== '') {
                $oldDesc = trim((string) ($ticket['description'] ?? ''));
                $stamp   = '[' . date('d/m H:i') . ' ' . $actor . '] ' . $note;
                $fields['description'] = $oldDesc !== '' ? ($oldDesc . "\n" . $stamp) : $stamp;
            }

            if (isset($in['schedule_date'])) {
                $fields['schedule_date'] = trim((string) $in['schedule_date']);
            }

            if (empty($fields)) {
                tekJson(['ok' => false, 'message' => 'Tidak ada perubahan yang dikirim.'], 400);
            }

            agendaUpdateTicket($tid, $fields);
            $res = tekLoadTickets();
            tekJson([
                'ok'      => true,
                'message' => 'Tiket ' . ($ticket['ticket_no'] ?? '') . ' berhasil diperbarui.',
                'items'   => $res['items'],
                'counts'  => $res['counts'],
            ]);

        case 'ticket_create':
            if ($method !== 'POST') {
                tekJson(['ok' => false, 'message' => 'Method POST diperlukan.'], 405);
            }
            tekVerifyCsrf($in);
            $tType = strtolower(trim((string) ($in['type'] ?? 'trouble')));
            if (!in_array($tType, ['psb', 'trouble'], true)) {
                $tType = 'trouble';
            }
            $created = agendaCreateTicket([
                'type'          => $tType,
                'customer_name' => (string) ($in['customer_name'] ?? ''),
                'phone'         => (string) ($in['phone'] ?? ''),
                'address'       => (string) ($in['address'] ?? ''),
                'package_name'  => (string) ($in['package_name'] ?? ''),
                'description'   => (string) ($in['description'] ?? ''),
                'status'        => (string) ($in['status'] ?? 'proses'),
                'technician'    => $actor,
                'source'        => 'teknisi',
            ]);
            $res = tekLoadTickets();
            tekJson([
                'ok'      => true,
                'message' => 'Tiket ' . $created['ticket_no'] . ' berhasil dicatat.',
                'ticket'  => $created,
                'items'   => $res['items'],
                'counts'  => $res['counts'],
            ]);

        default:
            tekJson(['ok' => false, 'message' => 'Action tidak dikenal.'], 400);
    }
} catch (InvalidArgumentException $e) {
    tekJson(['ok' => false, 'message' => $e->getMessage()], 400);
} catch (Throwable $e) {
    error_log('teknisi/api.php: ' . $e->getMessage());
    tekJson(['ok' => false, 'message' => 'Terjadi kesalahan server: ' . $e->getMessage()], 500);
}
