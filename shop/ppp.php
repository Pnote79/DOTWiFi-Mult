<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

header('Access-Control-Allow-Origin: *');
header('Access-Control-Allow-Methods: GET, POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type, Accept');

if (($_SERVER['REQUEST_METHOD'] ?? '') === 'OPTIONS') {
    http_response_code(204);
    exit;
}

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
header('Pragma: no-cache');

require_once __DIR__ . '/logic.php';

$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');
function pppJson(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE
        | JSON_UNESCAPED_SLASHES
        | JSON_INVALID_UTF8_SUBSTITUTE
    );
    exit;
}

/**
 * Deteksi IPv4 klien secara otomatis.
 * Mendukung koneksi langsung (REMOTE_ADDR), parameter uji ?ip= (hanya IP privat/lokal),
 * serta header reverse proxy / Docker / Cloudflare jika REMOTE_ADDR adalah proxy internal.
 */
function pppIsPrivateOrLocalIp(string $ip): bool
{
    return filter_var(
        $ip,
        FILTER_VALIDATE_IP,
        FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
    ) === false;
}

function pppIsTrustedProxyIp(string $ip): bool
{
    if ($ip === '127.0.0.1' || $ip === '::1') {
        return true;
    }
    return str_starts_with($ip, '172.17.')
        || str_starts_with($ip, '172.18.')
        || str_starts_with($ip, '127.');
}

function pppClientIp(): ?string
{
    $queryIp = ip4((string) ($_GET['ip'] ?? ''));
    if ($queryIp !== null && pppIsPrivateOrLocalIp($queryIp)) {
        return $queryIp;
    }

    $remoteRaw = trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    $remoteIp  = ip4($remoteRaw);

    if ($remoteIp === null || pppIsTrustedProxyIp($remoteIp) || pppIsTrustedProxyIp($remoteRaw)) {
        $candidates = [];
        if (!empty($_SERVER['HTTP_CF_CONNECTING_IP'])) {
            $candidates[] = (string) $_SERVER['HTTP_CF_CONNECTING_IP'];
        }
        if (!empty($_SERVER['HTTP_X_REAL_IP'])) {
            $candidates[] = (string) $_SERVER['HTTP_X_REAL_IP'];
        }
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            foreach (explode(',', (string) $_SERVER['HTTP_X_FORWARDED_FOR']) as $part) {
                $candidates[] = $part;
            }
        }
        foreach ($candidates as $cand) {
            $ip = ip4($cand);
            if ($ip !== null && !pppIsTrustedProxyIp($ip)) {
                return $ip;
            }
        }
    }

    return $remoteIp;
}

/** Cari queue milik klien berdasarkan IP target dan QUEUE_PARENT (dengan fallback leaf queue). */
function pppFindClientQueue(string $clientIp): ?array
{
    $parent = defined('QUEUE_PARENT') ? trim((string) QUEUE_PARENT) : '';
    $queues = api('/queue/simple/print');

    if ($parent !== '') {
        foreach ($queues as $queue) {
            if ((string) ($queue['parent'] ?? '') !== $parent) {
                continue;
            }
            foreach (explode(',', (string) ($queue['target'] ?? '')) as $target) {
                if (ip4($target) === $clientIp) {
                    return $queue;
                }
            }
        }
    }

    // Fallback: cari queue leaf (bukan parent/global) bila QUEUE_PARENT kosong atau berbeda
    foreach ($queues as $queue) {
        $qName = (string) ($queue['name'] ?? '');
        if ($qName === '0.GLOBAL' || ($parent !== '' && $qName === $parent)) {
            continue;
        }
        foreach (explode(',', (string) ($queue['target'] ?? '')) as $target) {
            $target = trim($target);
            if ($target === '' || (str_contains($target, '/') && !str_ends_with($target, '/32'))) {
                continue;
            }
            if (ip4($target) === $clientIp) {
                return $queue;
            }
        }
    }

    return null;
}

/**
 * Deteksi status isolir/blok/notip langsung dari /ip/firewall/address-list MikroTik.
 * Prioritas: POOL-BLOK (b) > POOL-ISOLIR (i) > POOL-NOTIP (n).
 */
function pppDetectAddressListStatus(string $clientIp): ?array
{
    try {
        $entries = api('/ip/firewall/address-list/print', ['?address=' . $clientIp]);
    } catch (Throwable) {
        return null;
    }

    $priority = [
        'POOL-BLOK'   => ['code' => 'b', 'rank' => 3],
        'POOL-ISOLIR' => ['code' => 'i', 'rank' => 2],
        'POOL-NOTIP'  => ['code' => 'n', 'rank' => 1],
    ];

    $best = null;
    foreach ($entries as $entry) {
        $disabled = strtolower(trim((string) ($entry['disabled'] ?? 'false')));
        if ($disabled === 'true' || $disabled === 'yes') {
            continue;
        }
        if (ip4((string) ($entry['address'] ?? '')) !== $clientIp) {
            continue;
        }
        $listName = trim((string) ($entry['list'] ?? ''));
        if (!isset($priority[$listName])) {
            continue;
        }
        if ($best === null || $priority[$listName]['rank'] > $best['rank']) {
            $best = [
                'list'    => $listName,
                'code'    => $priority[$listName]['code'],
                'rank'    => $priority[$listName]['rank'],
                'comment' => trim((string) ($entry['comment'] ?? '')),
            ];
        }
    }

    return $best;
}

function pppIpLast6(string $ip): string
{
    $validIp = ip4($ip);
    if ($validIp === null) {
        return '';
    }
    return ltrim(substr($validIp, -6), '.');
}

function pppNormalizeStatusCode(string $raw): string
{
    $s = strtolower(trim($raw));
    return match ($s) {
        'l', 'lunas', 'paid' => 'l',
        't', 'tertunda', 'tagihan', 'pending', 'unpaid' => 't',
        'n', 'notip', 'notif', 'reminder' => 'n',
        'i', 'isolir', 'isolated' => 'i',
        'b', 'blok', 'blokir', 'blocked' => 'b',
        '!', 'tenggang' => '!',
        default => $s,
    };
}

function pppStatusLabel(string $code): string
{
    return match (pppNormalizeStatusCode($code)) {
        'l' => 'Lunas',
        't' => 'Tertunda',
        'n' => 'Pengingat (Notip)',
        'i' => 'Isolir',
        'b' => 'Diblokir',
        '!' => 'Masa Tenggang',
        default => $code !== '' ? strtoupper($code) : '-',
    };
}

/**
 * Membentuk respons yang dipakai error.html saat mengambil informasi tagihan.
 * Nilai price dan total dikirim dalam ribuan mengikuti format comment queue.
 */
function pppInvoiceResponse(string $clientIp, ?array $queue, ?array $poolInfo = null): array
{
    $parts = $queue !== null ? queueParts((string) ($queue['comment'] ?? '')) : [];

    $rawName = $queue !== null
        ? (string) ($queue['name'] ?? '')
        : (string) ($poolInfo['comment'] ?? '');
    $name = preg_replace(
        '/@?(?:kwhotspot(?:\.net)?|kwmedia(?:\.id)?)/i',
        '',
        $rawName
    ) ?? $rawName;
    $name = preg_replace('/[0-9.]+/', '', $name) ?? $name;

    $displayName = trim($name) !== '' ? trim($name) : ($rawName !== '' ? $rawName : '-');

    $commentStatus = pppNormalizeStatusCode((string) ($parts[3] ?? ''));
    $poolStatus    = (string) ($poolInfo['code'] ?? '');
    $effectiveStatus = $poolStatus !== '' ? $poolStatus : $commentStatus;
    if ($effectiveStatus === '' && $queue !== null && (invoiceRpRaw($parts[1] ?? '') > 0 || invoiceRpRaw($parts[0] ?? '') > 0)) {
        $effectiveStatus = 't';
    }

    $paid     = isPaid($effectiveStatus);
    $priceRp  = invoiceRpRaw($parts[0] ?? '');
    $totalRp  = invoiceRpRaw($parts[1] ?? '');
    $invLinks = ($queue !== null && function_exists('buildPortalInvoiceLinks')) ? buildPortalInvoiceLinks([
        'name'      => $displayName,
        'ip'        => $clientIp,
        'nowa'      => $parts[5] ?? '',
        'due_date'  => $parts[2] ?? '',
        'amount_rp' => $paid ? ($priceRp > 0 ? $priceRp : $totalRp) : $totalRp,
        'paid'      => $paid,
        'status'    => $effectiveStatus,
    ]) : [];

    return array_merge([
        'found'          => true,
        'ip'             => getIpSuffix($clientIp),
        'ip_suffix'      => getIpSuffix($clientIp),
        'ip_last6'       => pppIpLast6($clientIp),
        'client_ip'      => $clientIp,
        'queue_id'       => $queue !== null ? (string) ($queue['.id'] ?? '') : '',
        'queue_name'     => $displayName,
        'price'          => $parts[0] ?? '',
        'total'          => $parts[1] ?? '',
        'due_date'       => $parts[2] ?? '',
        'status'         => $effectiveStatus,
        'status_label'   => pppStatusLabel($effectiveStatus),
        'comment_status' => $commentStatus,
        'address_list'   => (string) ($poolInfo['list'] ?? ''),
        'voucher'        => $parts[4] ?? '',
        'wa'             => $parts[5] ?? '',
        'qris'           => qrisEnabled(),
    ], $invLinks);
}

try {
    if (!in_array($method, ['GET', 'POST'], true)) {
        header('Allow: GET, POST, OPTIONS');
        pppJson(['ok' => false, 'message' => 'Method tidak didukung.'], 405);
    }

    /*
     * POST dengan action=pay/status/search diteruskan ke logic.php.
     * action=pay memerlukan JSON:
     * {"queue_id":"...","id":"015"}
     */
    $action = trim((string) ($_GET['action'] ?? ''));

    if ($action !== '') {
        if (routeAjax()) {
            exit;
        }

        pppJson(['ok' => false, 'message' => 'Aksi tidak dikenal.'], 400);
    }

    $clientIp = pppClientIp();

    if ($clientIp === null) {
        pppJson([
            'found'   => false,
            'error'   => 'invalid_client_ip',
            'message' => 'IP perangkat tidak valid.',
        ], 400);
    }

    $detected = withRouterLock(
        static fn(): array => [
            'queue' => pppFindClientQueue($clientIp),
            'pool'  => pppDetectAddressListStatus($clientIp),
        ]
    );
    $queue    = $detected['queue'];
    $poolInfo = $detected['pool'];

    if ($queue === null && ($method !== 'GET' || $poolInfo === null)) {
        pppJson([
            'found'     => false,
            'error'     => 'queue_not_found',
            'message'   => 'Queue perangkat tidak ditemukan.',
            'ip'        => getIpSuffix($clientIp),
            'ip_suffix' => getIpSuffix($clientIp),
            'ip_last6'  => pppIpLast6($clientIp),
            'client_ip' => $clientIp,
        ], 404);
    }

    if ($method === 'GET') {
        pppJson(pppInvoiceResponse($clientIp, $queue, $poolInfo));
    }

    /*
     * POST tanpa action adalah pengunaan voucher, sesuai error.html saat ini.
     * Validasi dan penerapan voucher ditangani di endpoint ini.
     */
    $rawBody = file_get_contents('php://input') ?: '';
    $body = json_decode($rawBody, true);

    if ($rawBody !== '' && !is_array($body)) {
        pppJson(['ok' => false, 'message' => 'Format JSON tidak valid.'], 400);
    }

    $voucher = trim((string) (
        $body['voucher'] ?? $_POST['voucher'] ?? ''
    ));

    if ($voucher === '' || strlen($voucher) > 64) {
        pppJson([
            'ok'      => false,
            'message' => 'Masukkan kode voucher yang valid.',
        ], 400);
    }

    $users = api('/ip/hotspot/user/print', ['?name=' . $voucher]);
    $user = null;

    foreach ($users as $candidate) {
        if ((string) ($candidate['name'] ?? '') === $voucher) {
            $user = $candidate;
            break;
        }
    }

    if ($user === null) {
        pppJson([
            'ok'      => false,
            'error'   => 'voucher_not_found',
            'message' => 'Voucher tidak ditemukan.',
        ], 404);
    }

    $voucherComment = trim((string) ($user['comment'] ?? ''));

    // Menolak voucher yang komentarnya bukan kosong atau prefix yang diizinkan.
    if (
        $voucherComment !== ''
        && preg_match('/^(?:vc-|mb-|up-)/i', $voucherComment) !== 1
    ) {
        pppJson([
            'ok'      => false,
            'error'   => 'voucher_used',
            'message' => 'Voucher sudah digunakan.',
        ], 409);
    }

    $queueId = (string) ($queue['.id'] ?? '');
    $userId = (string) ($user['.id'] ?? '');

    if ($queueId === '' || $userId === '') {
        throw new RuntimeException('ID queue atau voucher tidak ditemukan.');
    }

    $parts = queueParts((string) ($queue['comment'] ?? ''));

    while (count($parts) < 6) {
        $parts[] = '';
    }

    // Format: price | total | due_date | status | voucher | nowa
    $parts[1] = $parts[0];
    $parts[3] = 'l';
    $parts[4] = $voucher;

    $newComment = implode(' | ', $parts);

    $expiry = (new DateTimeImmutable(
        'now',
        new DateTimeZone('Asia/Jakarta')
    ))->modify('+30 days')->format('Y-m-d H:i:s');

    // Tandai voucher terpakai dan lunasi queue.
    api('/ip/hotspot/user/set', [
        '=.id=' . $userId,
        '=comment=' . $expiry,
    ]);

    api('/queue/simple/set', [
        '=.id=' . $queueId,
        '=comment=' . $newComment,
    ]);

    // Hapus IP dari address-list isolir/notip/blok setelah voucher berhasil diaktifkan.
    $listsToClear = ['POOL-NOTIP', 'POOL-ISOLIR', 'POOL-BLOK'];
    if (defined('ISOLATION_LIST') && ISOLATION_LIST !== '' && !in_array(ISOLATION_LIST, $listsToClear, true)) {
        $listsToClear[] = ISOLATION_LIST;
    }
    foreach ($listsToClear as $listName) {
        $entries = api('/ip/firewall/address-list/print', [
            '?list=' . $listName,
            '?address=' . $clientIp,
        ]);

        foreach ($entries as $entry) {
            $entryId = (string) ($entry['.id'] ?? '');
            if ($entryId !== '') {
                api('/ip/firewall/address-list/remove', [
                    '=.id=' . $entryId,
                ]);
            }
        }
    }

    pppJson([
        'ok'         => true,
        'message'    => 'Voucher berhasil digunakan.',
        'expires_at' => $expiry,
        'ip'         => getIpSuffix($clientIp),
        'ip_suffix'  => getIpSuffix($clientIp),
        'ip_last6'   => pppIpLast6($clientIp),
        'client_ip'  => $clientIp,
    ]);
} catch (Throwable $e) {
    error_log('ppp.php: ' . $e->getMessage());

    $debug = defined('APP_DEBUG') && APP_DEBUG;

    pppJson([
        'ok'      => false,
        'error'   => 'server_error',
        'message' => $debug
            ? $e->getMessage()
            : 'Terjadi kesalahan saat menghubungi router.',
    ], 500);
}