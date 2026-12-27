<?php
declare(strict_types=1);

date_default_timezone_set('Asia/Jakarta');

/**
 * logic.php — Logika tagihan dan pembelian paket.
 */

require_once __DIR__ . '/../config/router-config.php';
require_once __DIR__ . '/../config/router-api.php';
require_once __DIR__ . '/../db/billing_settings.php';
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/gateway.php';
require_once __DIR__ . '/settle.php';

const INVOICE_STATUS_LABELS = [
    'l' => 'Lunas',
    't' => 'Tertunda',
    '!' => 'Peringatan',
    'i' => 'Isolir',
    'b' => 'Belum Bayar',
];

const PAID_STATUSES = ['l', 'lunas', 'paid'];

const PAKET_NAMA_TAMPILAN = [
    '50'  => 'Slowly ⚠️',
    '75'  => 'Hemat ⏱️',
    '100' => 'Silver ⚡',
    '150' => 'Gold 🚀',
    '200' => 'Diamon 💎',
];

function paketLabel(string $raw): string
{
    $key = (string) (int) preg_replace('/\D+/', '', $raw);
    return PAKET_NAMA_TAMPILAN[$key] ?? ($raw !== '' ? $raw : '-');
}

if (!function_exists('qrisEnabled')) {
    function qrisEnabled(): bool
    {
        if (defined('QRIS_AUTO_ENABLED') && !QRIS_AUTO_ENABLED) {
            return false;
        }

        return function_exists('makeGateway') && makeGateway() !== null;
    }
}

if (!function_exists('ip4')) {
    function ip4(string $value): ?string
    {
        $value = trim(explode('/', $value, 2)[0]);

        return filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false
            ? null
            : $value;
    }
}

function getIpSuffix(string $ip): string
{
    $validIp = ip4($ip);

    if ($validIp === null) {
        return '';
    }

    return billingFormatCustomerId(explode('.', $validIp)[3]);
}

function queueParts(string $comment): array
{
    return trim($comment) === '' ? [] : array_map('trim', explode('|', $comment));
}

function normalizeWa(string $value): string
{
    $digits = preg_replace('/\D+/', '', $value) ?? '';

    if ($digits === '') {
        return '';
    }

    if (str_starts_with($digits, '62')) {
        $digits = substr($digits, 2);
    } elseif (str_starts_with($digits, '0')) {
        $digits = substr($digits, 1);
    }

    return $digits;
}

function findWaPartIndex(array $parts, string $needle): ?int
{
    if ($needle === '') {
        return null;
    }

    foreach ($parts as $i => $part) {
        if (normalizeWa((string) $part) === $needle) {
            return $i;
        }
    }

    if (strlen($needle) >= 8) {
        $tail = substr($needle, -8);

        foreach ($parts as $i => $part) {
            $digits = preg_replace('/\D+/', '', (string) $part) ?? '';

            if (strlen($digits) >= 8 && substr($digits, -8) === $tail) {
                return $i;
            }
        }
    }

    return null;
}

function findAnyWaPartIndex(array $parts): ?int
{
    foreach ($parts as $i => $part) {
        $digits = preg_replace('/\D+/', '', (string) $part) ?? '';

        if (preg_match('/^(0|62)?8[0-9]{7,13}$/', $digits)) {
            return $i;
        }
    }

    return null;
}

function cleanQueueName(string $name): string
{
    return billingCleanCustomerName($name);
}

if (!function_exists('h')) {
    function h(?string $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
    }
}

function normalizeInvoiceStatus(string $status): string
{
    return strtolower(trim($status));
}

function isPaid(string $status): bool
{
    return in_array(normalizeInvoiceStatus($status), PAID_STATUSES, true);
}

function invoiceStatusLabel(string $status): string
{
    $key = normalizeInvoiceStatus($status);

    if ($key === '') {
        return '-';
    }

    return INVOICE_STATUS_LABELS[$key] ?? strtoupper($key);
}

/** Nilai comment disimpan dalam ribuan, misalnya 150 berarti Rp150.000. */
function invoiceRpRaw(string $total): int
{
    $digits = (int) preg_replace('/\D+/', '', $total);

    return $digits > 0 ? $digits * 1000 : 0;
}

function invoiceRpLabel(string $total): string
{
    $rp = invoiceRpRaw($total);

    return $rp > 0 ? 'Rp ' . number_format($rp, 0, ',', '.') : '-';
}

function formatDateOnly(string $value): string
{
    $ts = strtotime(trim($value));

    return $ts === false ? '-' : date('d-M-Y', $ts);
}

function formatDateTime(string $value): string
{
    $ts = strtotime(trim($value));

    return $ts === false ? '-' : date('d-M-Y H:i:s', $ts);
}

function formatBytes(int $bytes): string
{
    if ($bytes <= 0) {
        return '0 B';
    }

    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = min((int) floor(log($bytes, 1024)), count($units) - 1);

    return round($bytes / (1024 ** $i), 2) . ' ' . $units[$i];
}

function parseRouterUptime(string $value): int
{
    $value = strtolower(trim($value));

    if ($value === '') {
        return 0;
    }

    if (preg_match('/^(?:(\d+)d)?(?:(\d+):(\d+):(\d+)|(\d+)h)?(?:(\d+)m)?(?:(\d+)s)?$/', $value, $m)) {
        return (int) ($m[1] ?? 0) * 86400
            + (int) ($m[2] ?? 0) * 3600
            + (int) ($m[3] ?? 0) * 60
            + (int) ($m[4] ?? 0)
            + (int) ($m[5] ?? 0) * 3600
            + (int) ($m[6] ?? 0) * 60
            + (int) ($m[7] ?? 0);
    }

    return 0;
}

function jsonResponse(array $data, int $status = 200): void
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');

    echo json_encode(
        $data,
        JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
    );

    exit;
}

function paketView(array $p): array
{
    return [
        'id' => (int) ($p['id'] ?? 0),
        'name' => (string) ($p['name'] ?? $p['nama'] ?? '-'),
        'amount' => (int) ($p['amount'] ?? $p['price'] ?? $p['harga'] ?? 0),
        'validity' => (string) ($p['validity'] ?? $p['masa_aktif'] ?? ''),
        'type' => (string) ($p['type'] ?? ''),
    ];
}

function getPaketList(string $jenis): array
{
    $dbType = strtolower(trim($jenis));
    if ($dbType === 'bulanan') {
        $dbType = 'member';
    }
    $rows = getPaketFromDb($dbType);

    return array_values(array_map(
        'paketView',
        is_array($rows) ? $rows : []
    ));
}

function queuesInParent(): array
{
    if (!defined('QUEUE_PARENT')) {
        throw new RuntimeException('QUEUE_PARENT belum dikonfigurasi.');
    }

    $all = api('/queue/simple/print');

    if (!is_array($all) || $all === []) {
        throw new RuntimeException('Tidak ada queue simple diterima dari router.');
    }

    $byParent = array_values(array_filter(
        $all,
        static fn($q) => (string) ($q['parent'] ?? '') === (string) QUEUE_PARENT
    ));

    if ($byParent === []) {
        $seen = implode(', ', array_unique(array_map(
            static fn($q) => (string) ($q['parent'] ?? '(tanpa parent)'),
            $all
        )));

        throw new RuntimeException(sprintf(
            'QUEUE_PARENT "%s" tidak cocok. Parent tersedia: %s',
            QUEUE_PARENT,
            $seen
        ));
    }

    return $byParent;
}

function buildPortalInvoiceLinks(array $row): array
{
    if (!function_exists('invoiceEncodePayload') || !function_exists('invoiceLoadTemplateSettings')) {
        if (!defined('INVOICE_LIB_ONLY')) {
            define('INVOICE_LIB_ONLY', true);
        }
        $invFile = __DIR__ . '/../simple/app/admin/income/invoice.php';
        if (is_file($invFile)) {
            require_once $invFile;
        }
    }

    if (!function_exists('invoiceEncodePayload')) {
        return ['invoice_url' => '', 'invoice_embed_url' => '', 'invoice_pdf' => ''];
    }

    $tpl    = function_exists('invoiceLoadTemplateSettings') ? invoiceLoadTemplateSettings() : [];
    $isPaid = !empty($row['paid']);
    $prefix = $isPaid ? ((string) ($tpl['inv_prefix_paid'] ?? 'KWT') ?: 'KWT') : ((string) ($tpl['inv_prefix_unpaid'] ?? 'INV') ?: 'INV');
    $name   = (string) ($row['name'] ?? 'Pelanggan');
    $due    = (string) ($row['due_date'] ?? '-');
    $invNo  = $prefix . '-' . date('Ym') . '-' . strtoupper(substr(md5($name . '|' . $due), 0, 5));

    static $monthsId = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];
    $period = ($monthsId[(int) date('n')] ?? date('F')) . ' ' . date('Y');

    $signed = invoiceEncodePayload([
        'no'     => $invNo,
        'name'   => $name,
        'host'   => (string) (($row['ip'] ?? '') ?: ($row['host'] ?? '-')),
        'phone'  => (string) ($row['nowa'] ?? $row['phone'] ?? ''),
        'due'    => $due !== '' ? $due : '-',
        'amount' => max(0, (int) ($row['amount_rp'] ?? 0)),
        'paid'   => $isPaid,
        'status' => (string) ($row['status'] ?? ($isPaid ? 'l' : 'b')),
        'period' => $period,
        'issued' => date('Y-m-d H:i'),
    ]);

    $q = 'simple/invoice?d=' . rawurlencode($signed['d']) . '&sig=' . rawurlencode($signed['sig']);
    return [
        'invoice_no'        => $invNo,
        'invoice_url'       => $q,
        'invoice_embed_url' => $q . '&embed=1',
        'invoice_pdf'       => $q . '&mode=pdf&dl=1',
    ];
}

function buildMemberInvoice(array $queue, string $waNeedle = ''): array
{
    $parts = queueParts((string) ($queue['comment'] ?? ''));
    $targets = array_values(array_filter(array_map(
        'trim',
        explode(',', (string) ($queue['target'] ?? ''))
    )));
    $mainIp = ip4($targets[0] ?? '') ?? '-';

    $waIndex = $waNeedle !== '' ? findWaPartIndex($parts, $waNeedle) : null;
    $waIndex ??= findAnyWaPartIndex($parts);
    $nowa = $waIndex !== null ? (string) ($parts[$waIndex] ?? '') : '';

    $bytes = explode('/', (string) ($queue['bytes'] ?? '0/0'));
    $dataUsed = (int) ($bytes[0] ?? 0) + (int) ($bytes[1] ?? 0);

    $cleanName = cleanQueueName((string) ($queue['name'] ?? ''));
    $paid      = isPaid($parts[3] ?? '');
    $tagihanRp = invoiceRpRaw($parts[1] ?? '');
    $priceRp   = invoiceRpRaw($parts[0] ?? '');
    $invLinks  = buildPortalInvoiceLinks([
        'name'      => $cleanName,
        'ip'        => $mainIp,
        'nowa'      => $nowa,
        'due_date'  => $parts[2] ?? '',
        'amount_rp' => $paid ? ($priceRp > 0 ? $priceRp : $tagihanRp) : $tagihanRp,
        'paid'      => $paid,
        'status'    => $parts[3] ?? '',
    ]);

    return array_merge([
        'found' => true,
        'kind' => 'member',
        'queue_id' => (string) ($queue['.id'] ?? ''),
        'target' => (string) ($queue['target'] ?? ''),
        'id' => $mainIp !== '-' ? getIpSuffix($mainIp) : '',
        'ip' => $mainIp,
        'name' => $cleanName,
        'nowa' => $nowa,
        'paket' => paketLabel($parts[0] ?? ''),
        'paket_nilai' => $parts[0] ?? '',
        'tagihan' => invoiceRpLabel($parts[1] ?? ''),
        'tagihan_rp' => $tagihanRp,
        'data' => formatBytes($dataUsed),
        'jatuh_tempo' => formatDateOnly($parts[2] ?? ''),
        'due_date' => $parts[2] ?? '',
        'status' => $parts[3] ?? '',
        'status_label' => invoiceStatusLabel($parts[3] ?? ''),
        'voucher' => $parts[4] ?? '',
        'paid' => $paid,
        'total' => $parts[1] ?? '',
    ], $invLinks);
}

function findMemberInQueues(string $query): ?array
{
    $needleWa = normalizeWa($query);
    $digits = preg_replace('/\D+/', '', $query) ?? '';
    $isWaLike = strlen($needleWa) >= 8;

    $idLen    = billingIdLength();
    $maxDig   = max(3, $idLen);
    $suffix   = ($digits !== '' && strlen($digits) <= $maxDig)
        ? billingFormatCustomerId($digits)
        : '';

    foreach (queuesInParent() as $queue) {
        $parts = queueParts((string) ($queue['comment'] ?? ''));
        $targets = array_values(array_filter(array_map(
            'trim',
            explode(',', (string) ($queue['target'] ?? ''))
        )));

        $matchId = false;

        if ($suffix !== '') {
            foreach ($targets as $target) {
                $ip = ip4($target);

                if ($ip !== null && getIpSuffix($ip) === $suffix) {
                    $matchId = true;
                    break;
                }
            }
        }

        $matchWa = $isWaLike && findWaPartIndex($parts, $needleWa) !== null;

        if ($matchId || $matchWa) {
            return buildMemberInvoice($queue, $needleWa);
        }
    }

    return null;
}

function findHotspotHostByComment(string $code): ?array
{
    $code = trim($code);

    if ($code === '') {
        return null;
    }

    foreach (api('/ip/hotspot/host/print', ['?comment=' . $code]) as $row) {
        if (trim((string) ($row['comment'] ?? '')) === $code) {
            return $row;
        }
    }

    return null;
}

function findVoucher(string $code): ?array
{
    $code = trim($code);

    if ($code === '') {
        return null;
    }

    $user = null;

    foreach (api('/ip/hotspot/user/print', ['?name=' . $code]) as $candidate) {
        if (trim((string) ($candidate['name'] ?? '')) === $code) {
            $user = $candidate;
            break;
        }
    }

    if ($user === null) {
        return null;
    }

    $comment = trim((string) ($user['comment'] ?? ''));
    $isUnused = stripos($comment, 'vc-') === 0;

    $active = null;

    foreach (api('/ip/hotspot/active/print', ['?user=' . $code]) as $row) {
        if (trim((string) ($row['user'] ?? '')) === $code) {
            $active = $row;
            break;
        }
    }

    $host = findHotspotHostByComment($code);
    $isActive = !$isUnused && ($active !== null || $host !== null);

    if ($isUnused) {
        $statusLabel = 'Belum terpakai';
    } elseif ($isActive) {
        $statusLabel = 'Aktif';
    } else {
        $statusLabel = 'Standby';
    }

    $source = $active ?? $host ?? [];
    $paket = (string) ($source['profile'] ?? $user['profile'] ?? '-');
    $server = (string) ($source['server'] ?? $user['server'] ?? '-');

    $aktifAt = preg_match(
        '/^\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}:\d{2}$/',
        $comment
    ) ? $comment : '';

    return [
        'found' => true,
        'kind' => 'voucher',
        'queue_id' => '',
        'id' => (string) ($user['name'] ?? $code),
        'name' => (string) ($user['name'] ?? $code),
        'paket' => $paket,
        'server' => $server,
        'posisi' => $isActive ? $server : ($isUnused ? 'Belum terpakai' : 'Standby'),
        'status' => $statusLabel,
        'status_label' => $statusLabel,
        'aktif_at' => $aktifAt !== '' ? formatDateTime($aktifAt) : '-',
        'paid' => true,
    ];
}

function locateQueue(string $query): ?array
{
    $query = trim($query);

    if ($query === '') {
        return null;
    }

    $member = findMemberInQueues($query);

    return $member ?? findVoucher($query);
}

function readInvoiceFromQueue(string $queueId): ?array
{
    foreach (api('/queue/simple/print') as $queue) {
        if ((string) ($queue['.id'] ?? '') !== $queueId) {
            continue;
        }

        $parts = queueParts((string) ($queue['comment'] ?? ''));

        return [
            'status' => $parts[3] ?? '',
            'voucher' => $parts[4] ?? '',
            'due_date' => $parts[2] ?? '',
            'total' => invoiceRpRaw($parts[1] ?? ''),
        ];
    }

    return null;
}

function handleSearch(): void
{
    $query = trim((string) ($_GET['q'] ?? ''));

    if ($query === '') {
        jsonResponse([
            'found' => false,
            'message' => 'Masukkan No ID, No WA, atau kode voucher.',
        ], 400);
    }

    try {
        $found = withRouterLock(static fn() => locateQueue($query));

        if ($found === null) {
            jsonResponse([
                'found' => false,
                'message' => 'Tagihan atau voucher tidak ditemukan.',
            ], 404);
        }

        if (($found['kind'] ?? '') === 'member') {
            $found['qris'] = qrisEnabled();
            $found['total_rp'] = $found['tagihan_rp'];
            $found['active_order'] = null;
        }

        jsonResponse($found);
    } catch (Throwable $e) {
        error_log('index search: ' . $e->getMessage());
        $debug = defined('APP_DEBUG') && APP_DEBUG;

        jsonResponse([
            'found' => false,
            'message' => $debug
                ? '⚠️ ' . $e->getMessage()
                : 'Terjadi kesalahan saat menghubungi router.',
        ], 500);
    }
}

function handlePay(): void
{
    try {
        $input = json_decode(file_get_contents('php://input') ?: '[]', true);
        $input = is_array($input) ? $input : [];

        $queueId = trim((string) ($input['queue_id'] ?? ''));
        $clientIdRaw = preg_replace('/\D+/', '', (string) ($input['id'] ?? '')) ?? '';
        $clientId = billingFormatCustomerId($clientIdRaw);

        if ($queueId === '' || $clientId === '' || (int) $clientIdRaw <= 0) {
            jsonResponse(['ok' => false, 'message' => 'Data tagihan tidak lengkap.'], 400);
        }

        $gateway = makeGateway();

        if ($gateway === null) {
            jsonResponse([
                'ok' => false,
                'message' => 'Pembayaran otomatis belum diaktifkan. Hubungi admin.',
            ], 503);
        }

        $queue = withRouterLock(static function () use ($queueId) {
            foreach (api('/queue/simple/print') as $row) {
                if ((string) ($row['.id'] ?? '') === $queueId) {
                    return $row;
                }
            }

            return null;
        });

        if ($queue === null || (string) ($queue['parent'] ?? '') !== (string) QUEUE_PARENT) {
            jsonResponse(['ok' => false, 'message' => 'Queue tidak ditemukan.'], 404);
        }

        $queueIdSuffix = '';

        foreach (array_filter(array_map(
            'trim',
            explode(',', (string) ($queue['target'] ?? ''))
        )) as $target) {
            $ip = ip4($target);

            if ($ip !== null) {
                $queueIdSuffix = getIpSuffix($ip);
                break;
            }
        }

        if ($queueIdSuffix === '' || $queueIdSuffix !== $clientId) {
            jsonResponse(['ok' => false, 'message' => 'ID tidak cocok dengan tagihan.'], 403);
        }

        $parts = queueParts((string) ($queue['comment'] ?? ''));

        if (isPaid($parts[3] ?? '')) {
            jsonResponse([
                'ok' => false,
                'paid' => true,
                'voucher' => $parts[4] ?? '',
                'message' => 'Tagihan sudah LUNAS.',
            ]);
        }

        $total = invoiceRpRaw($parts[1] ?? '');

        if ($total < 1000) {
            jsonResponse([
                'ok' => false,
                'message' => 'Nominal tagihan tidak valid. Hubungi admin.',
            ], 400);
        }

        $orderId = 'KWH-' . $clientId . '-' . bin2hex(random_bytes(5));
        $ttl = (int) (defined('PAY_QR_TTL') ? PAY_QR_TTL : 900);
        $name = cleanQueueName((string) ($queue['name'] ?? ''));

        // Kirim nominal dasar. Gateway menghitung nominal unik satu kali sesuai kategori tagihan.
        $qr = $gateway->createQris($orderId, $total, $name, $ttl, 'invoice');
        $chargeTotal = (int) ($qr['amount'] ?? 0);

        if ($chargeTotal <= 0) {
            throw new RuntimeException('Nominal QRIS tidak valid.');
        }

        $qrString = (string) ($qr['qr_string'] ?? '');
        $qrImage = (string) ($qr['qr_image'] ?? '');

        if ($qrString === '' && $qrImage === '') {
            throw new RuntimeException('Gateway tidak mengembalikan QRIS.');
        }

        $expiredAt = (string) ($qr['expired_at'] ?? date('c', time() + $ttl));

        $waIdx = findAnyWaPartIndex($parts);
        $memberWa = $waIdx !== null ? (string) ($parts[$waIdx] ?? '') : (string) ($parts[5] ?? '');

        orderCreate([
            'order_id' => $orderId,
            'kind' => 'invoice',
            'queue_id' => $queueId,
            'target' => (string) ($queue['target'] ?? ''),
            'client_id' => $clientId,
            'client_name' => $name,
            'nowa' => $memberWa,
            'price' => (string) $total,
            'total' => $chargeTotal,
            'due_date' => $parts[2] ?? '',
            'status' => 'pending',
            'gateway' => $gateway->name(),
            'qr_string' => $qrString,
            'qr_image' => $qrImage,
            'expires_at' => $expiredAt,
            'router_id' => defined('ROUTER_ID') ? (int) ROUTER_ID : 0,
            'router_slug' => defined('ROUTER_SLUG') ? (string) ROUTER_SLUG : '',
        ]);

        jsonResponse([
            'ok' => true,
            'order_id' => $orderId,
            'total' => $chargeTotal,
            'qr_string' => $qrString,
            'qr_image' => $qrImage,
            'expired_at' => $expiredAt,
            'gateway' => $gateway->name(),
        ]);
    } catch (Throwable $e) {
        error_log('index pay: ' . $e->getMessage());

        jsonResponse([
            'ok' => false,
            'message' => 'Gagal membuat QRIS.',
        ], 500);
    }
}

function handleBuy(): void
{
    try {
        $input = json_decode(file_get_contents('php://input') ?: '[]', true);
        $input = is_array($input) ? $input : [];

        $name = trim((string) ($input['nama'] ?? ''));
        $wa = normalizeWa((string) ($input['wa'] ?? ''));
        $paketId = (int) ($input['paket'] ?? 0);

        if ($name === '' || strlen($wa) < 8) {
            jsonResponse([
                'ok' => false,
                'message' => 'Nama dan No. WA wajib diisi dengan benar.',
            ], 400);
        }

        $item = getPaketById($paketId);

        if ($item === null) {
            jsonResponse(['ok' => false, 'message' => 'Paket tidak valid.'], 400);
        }

        $item = paketView($item);
        $total = (int) $item['amount'];

        if ($total < 1000) {
            jsonResponse([
                'ok' => false,
                'message' => 'Harga paket tidak valid. Hubungi admin.',
            ], 400);
        }

        $gateway = makeGateway();

        if ($gateway === null) {
            jsonResponse([
                'ok' => false,
                'message' => 'Pembayaran otomatis belum diaktifkan.',
            ], 503);
        }

        $orderId = 'BUY-' . $wa . '-' . bin2hex(random_bytes(5));
        $ttl = (int) (defined('PAY_QR_TTL') ? PAY_QR_TTL : 900);

        // Kirim nominal dasar. Gateway menghitung nominal unik satu kali sesuai kategori voucher.
        $qr = $gateway->createQris($orderId, $total, $name, $ttl, 'voucher');
        $chargeTotal = (int) ($qr['amount'] ?? 0);

        if ($chargeTotal <= 0) {
            throw new RuntimeException('Nominal QRIS tidak valid.');
        }

        $qrString = (string) ($qr['qr_string'] ?? '');
        $qrImage = (string) ($qr['qr_image'] ?? '');

        if ($qrString === '' && $qrImage === '') {
            throw new RuntimeException('Gateway tidak mengembalikan QRIS.');
        }

        $expiredAt = (string) ($qr['expired_at'] ?? date('c', time() + $ttl));

        orderCreate([
            'order_id' => $orderId,
            'kind' => 'buy',
            'queue_id' => '',
            'target' => '',
            'client_id' => '',
            'client_name' => $name,
            'nowa' => $wa,
            'price' => (string) $total,
            'paket_id' => (string) $paketId,
            'jenis' => $item['type'],
            'total' => $chargeTotal,
            'due_date' => '',
            'status' => 'pending',
            'gateway' => $gateway->name(),
            'qr_string' => $qrString,
            'qr_image' => $qrImage,
            'expires_at' => $expiredAt,
            'router_id' => defined('ROUTER_ID') ? (int) ROUTER_ID : 0,
            'router_slug' => defined('ROUTER_SLUG') ? (string) ROUTER_SLUG : '',
        ]);

        jsonResponse([
            'ok' => true,
            'order_id' => $orderId,
            'total' => $chargeTotal,
            'qr_string' => $qrString,
            'qr_image' => $qrImage,
            'expired_at' => $expiredAt,
            'gateway' => $gateway->name(),
        ]);
    } catch (Throwable $e) {
        error_log('index buy: ' . $e->getMessage());

        jsonResponse([
            'ok' => false,
            'message' => 'Gagal membuat QRIS.',
        ], 500);
    }
}

function handleStatus(): void
{
    $orderId = trim((string) ($_GET['order_id'] ?? ''));

    // Mencegah request seperti ?order_id=undefined.
    if ($orderId === '' || strtolower($orderId) === 'undefined' || strtolower($orderId) === 'null') {
        jsonResponse([
            'error' => true,
            'message' => 'order_id tidak valid.',
        ], 400);
    }

    $order = orderFindById($orderId);

    if ($order === null) {
        jsonResponse(['error' => true, 'message' => 'Order tidak ditemukan.'], 404);
    }

    if (($order['status'] ?? '') === 'pending') {
        $expiresTs = strtotime((string) ($order['expires_at'] ?? ''));

        if ($expiresTs !== false && $expiresTs < time()) {
            orderUpdate($orderId, ['status' => 'expired', 'error' => 'qr_expired']);
            $order = orderFindById($orderId);
        }
    }

    if (($order['status'] ?? '') === 'pending') {
        try {
            $gateway = makeGateway();

            if ($gateway !== null) {
                $check = $gateway->queryStatus($orderId);

                if (($check['status'] ?? '') === 'paid') {
                    $result = settlePaid(
                        $order,
                        (int) ($check['amount'] ?? $order['total']),
                        $gateway->name() . '-poll'
                    );

                    if (!empty($result['ok'])) {
                        $order = orderFindById($orderId);
                    }
                } elseif (($check['status'] ?? '') === 'failed') {
                    orderUpdate($orderId, [
                        'status' => 'failed',
                        'error' => 'gateway_expired',
                    ]);

                    $order = orderFindById($orderId);
                }
            }
        } catch (Throwable $e) {
            error_log('index status gateway: ' . $e->getMessage());
        }
    }

    if (
        ($order['status'] ?? '') === 'pending'
        && ($order['kind'] ?? 'invoice') === 'invoice'
        && !empty($order['queue_id'])
    ) {
        try {
            $orderRouter = function_exists('settleResolveOrderRouter')
                ? settleResolveOrderRouter($order)
                : null;
            $readInv = static fn() => withRouterLock(
                static fn() => readInvoiceFromQueue((string) $order['queue_id'])
            );
            $invoice = function_exists('routerRunWith')
                ? routerRunWith($orderRouter, $readInv)
                : $readInv();

            if ($invoice !== null && isPaid((string) $invoice['status'])) {
                markPaidFromQueue(
                    $order,
                    (string) $invoice['voucher'],
                    (int) $order['total']
                );

                $order = orderFindById($orderId);
            }
        } catch (Throwable $e) {
            error_log('index status queue: ' . $e->getMessage());
        }
    }

    if ($order === null) {
        jsonResponse(['error' => true, 'message' => 'Order tidak ditemukan.'], 404);
    }

    $isPaid = ($order['status'] ?? '') === 'paid';

    jsonResponse([
        'order_id' => $order['order_id'],
        'status' => $order['status'],
        'paid' => $isPaid,
        'voucher' => $isPaid ? (($order['voucher'] ?? '') ?: null) : null,
        'total' => (int) $order['total'],
        'expires_at' => $order['expires_at'],
        'message' => $order['error'] ?? null,
    ]);
}

function handleRefresh(): void
{
    $queueId = trim((string) ($_GET['queue_id'] ?? ''));

    if ($queueId === '' || !preg_match('/^\*?[A-Za-z0-9]+$/', $queueId)) {
        jsonResponse(['error' => true, 'message' => 'queue_id tidak valid.'], 400);
    }

    try {
        $invoice = withRouterLock(
            static fn() => readInvoiceFromQueue($queueId)
        );

        if ($invoice === null) {
            jsonResponse(['error' => true, 'message' => 'Queue tidak ditemukan.'], 404);
        }

        jsonResponse([
            'ok' => true,
            'paid' => isPaid((string) $invoice['status']),
            'voucher' => $invoice['voucher'] !== '' ? $invoice['voucher'] : null,
            'status' => $invoice['status'],
            'status_label' => invoiceStatusLabel((string) $invoice['status']),
            'due_date' => formatDateOnly((string) $invoice['due_date']),
            'total' => $invoice['total'],
        ]);
    } catch (Throwable $e) {
        error_log('index refresh: ' . $e->getMessage());
        $debug = defined('APP_DEBUG') && APP_DEBUG;

        jsonResponse([
            'error' => true,
            'message' => $debug ? $e->getMessage() : 'Gagal membaca router.',
        ], 500);
    }
}

function buildClientAppConfig(?string $apiUrl = null): array
{
    $payData = buildPaymentData();

    $mtDnsRaw = defined('MT_DNS') ? trim((string) MT_DNS) : '';
    $mtDnsHost = preg_replace('#^https?://#i', '', $mtDnsRaw) ?? $mtDnsRaw;
    $mtDnsHost = rtrim(trim($mtDnsHost), '/');
    if ($mtDnsHost === '') {
        $mtDnsHost = 'hotspot.local';
    }
    $hotspotLoginUrl = 'http://' . $mtDnsHost;
    $brandRaw = (defined('HOTSPOT_DNS') && trim((string) HOTSPOT_DNS) !== '')
        ? trim((string) HOTSPOT_DNS)
        : ((defined('ROUTER_NAME') && trim((string) ROUTER_NAME) !== '') ? trim((string) ROUTER_NAME) : 'KWH@otspot');
    $brandDn = $brandRaw;
    $brandNs = '';
    if (str_contains($brandRaw, '@')) {
        [$a, $b] = array_map('trim', explode('@', $brandRaw, 2));
        $brandDn = $a !== '' ? $a : 'DOiT';
        $brandNs = $b;
    } elseif (str_contains($brandRaw, ' ')) {
        [$a, $b] = array_map('trim', explode(' ', $brandRaw, 2));
        $brandDn = $a !== '' ? $a : $brandRaw;
        $brandNs = $b !== '' ? (' ' . $b) : '';
    } elseif (str_contains($brandRaw, '.')) {
        [$a, $b] = array_map('trim', explode('.', $brandRaw, 2));
        $brandDn = $a !== '' ? $a : $brandRaw;
        $brandNs = $b !== '' ? ('.' . $b) : '';
    } elseif (strlen($brandRaw) > 3) {
        $brandDn = substr($brandRaw, 0, 3);
        $brandNs = substr($brandRaw, 3);
    }
    $brandName = trim($brandDn . $brandNs) ?: 'KWHotspot';

    if (!function_exists('invoiceLoadTemplateSettings') || !function_exists('invoiceThemePresets')) {
        if (!defined('INVOICE_LIB_ONLY')) {
            define('INVOICE_LIB_ONLY', true);
        }
        $invFile = __DIR__ . '/../simple/app/admin/income/invoice.php';
        if (is_file($invFile)) {
            require_once $invFile;
        }
    }
    $tplAll  = function_exists('invoiceLoadTemplateSettings') ? invoiceLoadTemplateSettings() : [];
    $presets = function_exists('invoiceThemePresets') ? invoiceThemePresets() : [];
    $vcKey   = (string) ($tplAll['vc_theme'] ?? 'navy');
    $vcTheme = $presets[$vcKey] ?? ($presets['navy'] ?? []);

    $voucherTpl = [
        'theme_key'      => $vcKey,
        'theme'          => $vcTheme,
        'subtitle'       => (string) ($tplAll['vc_subtitle'] ?? 'Voucher Wi-Fi Hotspot'),
        'code_label'     => (string) ($tplAll['vc_code_label'] ?? 'Kode Voucher'),
        'footer_tip'     => (string) ($tplAll['vc_footer_tip'] ?? 'Login Hotspot: {dns}'),
        'thermal_footer' => (string) ($tplAll['vc_thermal_footer'] ?? 'Terima kasih · Selamat berselancar'),
    ];

    $mediaCfg = ['favicon' => '', 'logo' => '', 'hero_mode' => 'both', 'autoplay' => 5, 'banners' => []];
    try {
        $mediaFile = __DIR__ . '/../db/media.php';
        if (is_file($mediaFile)) {
            require_once $mediaFile;
            if (function_exists('mediaPublicConfig')) {
                $mediaCfg = mediaPublicConfig('');
            }
        }
    } catch (Throwable) {
        // abaikan
    }

    return [
        'ok'            => true,
        'api_url'       => $apiUrl ?? ($_SERVER['PHP_SELF'] ?? 'Tagihan/index.php'),
        'qris'          => $payData['qris_active'],
        'poll_ms'       => (int) (defined('PAY_POLL_MS') ? PAY_POLL_MS : 3000),
        'due_day'       => (int) (defined('DUE_DAY') ? DUE_DAY : 5),
        'mt_dns'        => $mtDnsHost,
        'hotspot_login' => $hotspotLoginUrl,
        'brand_raw'     => $brandRaw,
        'brand_dn'      => $brandDn,
        'brand_ns'      => $brandNs,
        'brand_name'    => $brandName,
        'router_id'     => defined('ROUTER_ID') ? (int) ROUTER_ID : 0,
        'router_slug'   => defined('ROUTER_SLUG') ? (string) ROUTER_SLUG : '',
        'wa_admin'      => defined('ROUTER_WA_ADMIN') && ROUTER_WA_ADMIN !== '' ? ROUTER_WA_ADMIN : '',
        'voucher_tpl'   => $voucherTpl,
        'media'         => $mediaCfg,
        'router_name'   => defined('ROUTER_NAME') ? ROUTER_NAME : $brandName,
        'pay_targets'   => $payData['pay_targets'],
        'pay_config'    => $payData['pay_config'],
        'entry_order'   => $payData['client_order'],
        'paket'         => $payData['paket'],
        'debug'         => defined('APP_DEBUG') && APP_DEBUG,
    ];
}

function handleConfig(): void
{
    jsonResponse(buildClientAppConfig('Tagihan/index.php'));
}

function handleTicket(): void
{
    if (strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
        jsonResponse(['ok' => false, 'message' => 'Gunakan metode POST.'], 405);
    }

    try {
        require_once __DIR__ . '/../db/agenda.php';

        $raw = file_get_contents('php://input') ?: '';
        $input = json_decode($raw, true);
        if (!is_array($input)) {
            $input = $_POST;
        }

        $type = strtolower(trim((string) ($input['type'] ?? 'psb')));
        if (!in_array($type, ['psb', 'trouble'], true)) {
            $type = 'psb';
        }

        $name    = trim((string) ($input['nama'] ?? $input['customer_name'] ?? ''));
        $waRaw   = trim((string) ($input['wa'] ?? $input['phone'] ?? ''));
        $waDigit = preg_replace('/\D+/', '', $waRaw) ?? '';
        $address = trim((string) ($input['alamat'] ?? $input['address'] ?? ''));
        $pkgName = trim((string) ($input['paket_nama'] ?? $input['package_name'] ?? ''));
        $pkgAmt  = max(0, (int) ($input['paket_harga'] ?? $input['package_amount'] ?? 0));
        $desc    = trim((string) ($input['catatan'] ?? $input['keluhan'] ?? $input['description'] ?? ''));
        $source  = trim((string) ($input['source'] ?? 'isolir')) ?: 'isolir';

        if ($name === '' || strlen($waDigit) < 8) {
            jsonResponse([
                'ok' => false,
                'message' => 'Nama dan No. WhatsApp wajib diisi dengan benar.',
            ], 400);
        }
        if ($type === 'psb' && $address === '') {
            jsonResponse([
                'ok' => false,
                'message' => 'Alamat pemasangan wajib diisi.',
            ], 400);
        }
        if ($type === 'trouble' && $desc === '') {
            jsonResponse([
                'ok' => false,
                'message' => 'Keterangan gangguan wajib diisi.',
            ], 400);
        }

        $ticket = agendaCreateTicket([
            'type'           => $type,
            'customer_name'  => $name,
            'phone'          => $waRaw,
            'address'        => $address,
            'package_name'   => $pkgName,
            'package_amount' => $pkgAmt,
            'description'    => $desc,
            'source'         => $source,
        ]);

        // Kirim notifikasi Telegram ke Admin jika aktif
        if (function_exists('shopTgSend')) {
            $esc = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
            if ($type === 'psb') {
                $pkgInfo = $pkgName !== ''
                    ? $pkgName . ($pkgAmt > 0 ? ' (Rp ' . number_format($pkgAmt, 0, ',', '.') . '/bln)' : '')
                    : '-';
                $tgText = "🏠 <b>ORDER PASANG BARU (PSB)</b>\n"
                    . "━━━━━━━━━━━━━━━━━━━━\n"
                    . '🎫 Tiket: <code>' . $esc($ticket['ticket_no']) . "</code>\n"
                    . '📦 Paket: <b>' . $esc($pkgInfo) . "</b>\n"
                    . '👤 Nama: <b>' . $esc($name) . "</b>\n"
                    . '📱 WA: <code>' . $esc($waRaw) . "</code>\n"
                    . '📍 Alamat: ' . $esc($address) . "\n"
                    . ($desc !== '' ? '📝 Catatan: ' . $esc($desc) . "\n" : '')
                    . '🕒 Waktu: <code>' . date('Y-m-d H:i') . ' WIB</code>';
            } else {
                $tgText = "🛠️ <b>LAPORAN GANGGUAN / TROUBLE</b>\n"
                    . "━━━━━━━━━━━━━━━━━━━━\n"
                    . '🎫 Tiket: <code>' . $esc($ticket['ticket_no']) . "</code>\n"
                    . '👤 Pelanggan: <b>' . $esc($name) . "</b>\n"
                    . '📱 WA: <code>' . $esc($waRaw) . "</code>\n"
                    . ($address !== '' ? '📍 Alamat/ID: ' . $esc($address) . "\n" : '')
                    . '⚠️ Keluhan: ' . $esc($desc) . "\n"
                    . '🕒 Waktu: <code>' . date('Y-m-d H:i') . ' WIB</code>';
            }
            @shopTgSend($tgText);
        }

        jsonResponse([
            'ok'        => true,
            'ticket_no' => $ticket['ticket_no'],
            'type'      => $ticket['type'],
            'message'   => $type === 'psb'
                ? 'Order pasang baru berhasil dicatat ke agenda admin.'
                : 'Laporan gangguan berhasil dicatat ke agenda teknisi.',
        ]);
    } catch (Throwable $e) {
        error_log('ticket create error: ' . $e->getMessage());
        jsonResponse([
            'ok' => false,
            'message' => 'Gagal mencatat tiket ke server.',
        ], 500);
    }
}

function routeAjax(): bool
{
    switch ((string) ($_GET['action'] ?? '')) {
        case 'config':
            handleConfig();
            return true;
        case 'search':
            handleSearch();
            return true;
        case 'pay':
            handlePay();
            return true;
        case 'buy':
            handleBuy();
            return true;
        case 'status':
            handleStatus();
            return true;
        case 'refresh':
            handleRefresh();
            return true;
        case 'ticket':
            handleTicket();
            return true;
    }

    return false;
}

function buildPaymentData(): array
{
    $qrisActive = qrisEnabled();

    $payConfig = [
        'qris' => [
            'label' => $qrisActive ? 'QRIS Otomatis' : 'QRIS',
            'icon' => '📱',
            'auto' => $qrisActive,
            'sub' => $qrisActive
                ? 'Scan → lunas → voucher keluar sendiri'
                : 'Scan QR statis milik admin',
        ],
        'transfer' => [
            'label' => 'Transfer Bank',
            'icon' => '🏦',
            'auto' => false,
            'sub' => 'Manual, konfirmasi admin',
        ],
        'dana' => [
            'label' => 'DANA',
            'icon' => '💳',
            'auto' => false,
            'sub' => 'Manual, konfirmasi admin',
        ],
        'gopay' => [
            'label' => 'GoPay',
            'icon' => '💚',
            'auto' => false,
            'sub' => 'Manual, konfirmasi admin',
        ],
        'bri' => [
            'label' => $qrisActive ? 'BRI Virtual/Auto' : 'BRI',
            'icon' => '🏧',
            'auto' => false,
            'sub' => 'Manual, konfirmasi admin',
        ],
    ];

    return [
        'qris_active' => $qrisActive,
        'pay_config' => $payConfig,
        'pay_targets' => [
            'dana' => '0813-2896-9125 (a.n. SURATNA)',
            'gopay' => '0813-2896-9125 (a.n. SURATNA)',
            'bri' => '7061 01019771530 (a.n. SURATNA)',
            'transfer' => 'BRI 7061 01019771530 (a.n. SURATNA)',
        ],
        'client_order' => isset($_GET['order']) ? trim((string) $_GET['order']) : '',
        'paket' => [
            'bulanan' => getPaketList('member'),
            'hotspot' => getPaketList('hotspot'),
        ],
    ];
}

function renderPaketCard(array $p, string $jenis): string
{
    $p = paketView($p);
    $harga = $p['amount'] > 0
        ? 'Rp ' . number_format($p['amount'], 0, ',', '.')
        : '-';
    $icon = $jenis === 'member' ? '📅' : '🎫';
    $validity = $p['validity'] !== ''
        ? '<span class="paket-validity">Masa aktif: ' . h($p['validity']) . '</span>'
        : '';

    return '<label class="paket-card">'
        . '<input type="radio" name="paket" value="' . (int) $p['id'] . '">'
        . '<span class="paket-icon">' . $icon . '</span>'
        . '<span class="paket-name">' . h($p['name']) . '</span>'
        . $validity
        . '<span class="paket-price">' . $harga . '</span>'
        . '</label>';
}

function renderBannerBulanan(array $p): string
{
    $p = paketView($p);
    $harga = $p['amount'] > 0
        ? 'Rp ' . number_format($p['amount'], 0, ',', '.')
        : '-';

    return '<div class="paket-card paket-banner">'
        . '<span class="paket-icon">📅</span>'
        . '<span class="paket-name">' . h($p['name']) . '</span>'
        . ($p['validity'] !== ''
            ? '<span class="paket-validity">Masa aktif: ' . h($p['validity']) . '</span>'
            : '')
        . '<span class="paket-price">' . $harga . '</span>'
        . '</div>';
}