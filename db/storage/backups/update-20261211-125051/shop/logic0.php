<?php
declare(strict_types=1);

/**
 * logic.php — Logika tagihan & pembelian paket.
 *
 * Format comment queue simple (member/bulanan):
 *   price | total | due_date (Y-m-d H:i) | status | voucher | nowa
 *   contoh: 150 | 150 | 2026-11-04 17:33 | l | ABCD | 085755081668
 *
 * Paket (harga & nama) diambil dari tabel profiles via getPaketById() / getPaketFromDb().
 *
 * Bergantung pada: router-config.php, router-api.php, store.php, gateway.php, settle.php
 */

require_once __DIR__ . '/../config/router-config.php';
require_once __DIR__ . '/../config/router-api.php';
require_once __DIR__ . '/store.php';
require_once __DIR__ . '/gateway.php';
require_once __DIR__ . '/settle.php';


/* ============================================================
 * Konfigurasi
 * ============================================================ */

const INVOICE_STATUS_LABELS = [
    'l' => 'Lunas',
    't' => 'Tertunda',
    '!' => 'Peringatan',
    'i' => 'Isolir',
    'b' => 'Belum Bayar',
];

const PAID_STATUSES = ['l', 'lunas', 'paid'];

/** Batas nominal: di bawah ini kode unik dikurangi, di atas/sama dengan ditambah. */
const UNIQUE_AMOUNT_THRESHOLD = 30000;

/** Nama paket tampilan untuk kecepatan/nilai di comment queue. */
const PAKET_NAMA_TAMPILAN = [
    '50'  => 'Slowly ⚠️',
    '75'  => 'Hemat ⏱️',
    '100' => 'Silver ⚡',
    '150' => 'Gold 🚀',
    '200' => 'Diamon 💎',
];

/** Ubah nilai paket dari comment (mis. "150") menjadi label (mis. "Gold"). */
function paketLabel(string $raw): string
{
    $key = (string) (int) preg_replace('/\D+/', '', $raw);
    return PAKET_NAMA_TAMPILAN[$key] ?? ($raw !== '' ? $raw : '-');
}


/* ============================================================
 * Helper — status QRIS
 * ============================================================ */

if (!function_exists('qrisEnabled')) {
    function qrisEnabled(): bool
    {
        if (defined('QRIS_AUTO_ENABLED') && !QRIS_AUTO_ENABLED) {
            return false;
        }
        return function_exists('makeGateway') && makeGateway() !== null;
    }
}


/* ============================================================
 * Helper — nominal QRIS unik
 * ============================================================ */

/**
 * Nominal QRIS unik.
 *   - Tagihan < 30.000  : dikurangi acak 1–499  (mis. 15.000 → 14.6xx)
 *   - Tagihan >= 30.000 : ditambah acak 1–999   (mis. 50.000 → 50.5xx)
 * Nominal bawah dijaga agar tidak kurang dari 1.000.
 */
function uniqueQrisAmount(int $base): int
{
    if ($base < UNIQUE_AMOUNT_THRESHOLD) {
        $result = $base - random_int(1, 299);
        return max(1000, $result);
    }

    return $base + random_int(1, 999);
}


/* ============================================================
 * Helper umum
 * ============================================================ */

function ip4(string $value): ?string
{
    $value = trim(explode('/', $value, 2)[0]);
    return filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false ? null : $value;
}

/** Oktet terakhir IP sebagai ID 3 digit, mis. 15 → "015". */
function getIpSuffix(string $ip): string
{
    $validIp = ip4($ip);
    if ($validIp === null) {
        return '';
    }
    return str_pad(explode('.', $validIp)[3], 3, '0', STR_PAD_LEFT);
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

/** Cari indeks part comment yang berisi No WA (exact, lalu 8 digit terakhir). */
function findWaPartIndex(array $parts, string $needle): ?int
{
    if ($needle === '') {
        return null;
    }
    foreach ($parts as $i => $part) {
        if (normalizeWa($part) === $needle) {
            return $i;
        }
    }
    if (strlen($needle) >= 8) {
        $tail = substr($needle, -8);
        foreach ($parts as $i => $part) {
            $d = preg_replace('/\D+/', '', $part) ?? '';
            if (strlen($d) >= 8 && substr($d, -8) === $tail) {
                return $i;
            }
        }
    }
    return null;
}

/** Cari part pertama yang terlihat seperti nomor WA. */
function findAnyWaPartIndex(array $parts): ?int
{
    foreach ($parts as $i => $p) {
        $d = preg_replace('/\D+/', '', $p) ?? '';
        if (preg_match('/^(0|62)?8[0-9]{7,13}$/', $d)) {
            return $i;
        }
    }
    return null;
}

function cleanQueueName(string $name): string
{
    $name = preg_replace('/@?(?:kwhotspot(?:\.net)?|kwmedia(?:\.id)?)/i', '', $name) ?? $name;
    $name = preg_replace('/[0-9.]+/', '', $name) ?? $name;
    return trim($name) !== '' ? trim($name) : '-';
}

function h(?string $value): string
{
    return htmlspecialchars((string) $value, ENT_QUOTES, 'UTF-8');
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

/**
 * Nominal tagihan dalam rupiah dari comment queue.
 * Nilai di comment disimpan dalam ribuan (mis. "150" → 150.000).
 */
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

/** 'Y-m-d H:i' atau 'Y-m-d H:i:s' → '04-Nov-2026' (tanpa jam). */
function formatDateOnly(string $value): string
{
    $ts = strtotime(trim($value));
    return $ts === false ? '-' : date('d-M-Y', $ts);
}

/** 'Y-m-d H:i:s' → '10-Nov-2026 20:51:52'. */
function formatDateTime(string $value): string
{
    $ts = strtotime(trim($value));
    return $ts === false ? '-' : date('d-M-Y H:i:s', $ts);
}

/** Format bytes → '1.23 GB'. */
function formatBytes(int $bytes): string
{
    if ($bytes <= 0) {
        return '0 B';
    }
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = min((int) floor(log($bytes, 1024)), count($units) - 1);
    return round($bytes / (1024 ** $i), 2) . ' ' . $units[$i];
}

/** Parse '1d02:03:04', '2h30m', '45m10s', dst → detik. */
function parseRouterUptime(string $v): int
{
    $v = strtolower(trim($v));
    if ($v === '') {
        return 0;
    }
    if (preg_match('/^(?:(\d+)d)?(?:(\d+):(\d+):(\d+)|(\d+)h)?(?:(\d+)m)?(?:(\d+)s)?$/', $v, $m)) {
        return (int) ($m[1] ?? 0) * 86400
             + (int) ($m[2] ?? 0) * 3600 + (int) ($m[3] ?? 0) * 60 + (int) ($m[4] ?? 0)
             + (int) ($m[5] ?? 0) * 3600
             + (int) ($m[6] ?? 0) * 60 + (int) ($m[7] ?? 0);
    }
    return 0;
}

function jsonResponse(array $data, int $status = 200): never
{
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}


/* ============================================================
 * Paket — normalisasi bentuk data (dipakai view & JS)
 * ============================================================ */

/**
 * Samakan satu baris paket dari DB menjadi bentuk konsisten.
 * Menerima key alternatif (price/harga, nama, masa_aktif) agar aman
 * terhadap perbedaan skema tabel profiles.
 */
function paketView(array $p): array
{
    return [
        'id'       => (int) ($p['id'] ?? 0),
        'name'     => (string) ($p['name'] ?? $p['nama'] ?? '-'),
        'amount'   => (int) ($p['amount'] ?? $p['price'] ?? $p['harga'] ?? 0),
        'validity' => (string) ($p['validity'] ?? $p['masa_aktif'] ?? ''),
        'type'     => (string) ($p['type'] ?? ''),
    ];
}

/** Ambil & normalisasi daftar paket per jenis ('member' | 'hotspot'). */
function getPaketList(string $jenis): array
{
    $rows = getPaketFromDb($jenis);
    return array_values(array_map('paketView', is_array($rows) ? $rows : []));
}


/* ============================================================
 * Pencarian — queue simple (member/bulanan)
 * ============================================================ */

/** Ambil queue simple milik QUEUE_PARENT. */
function queuesInParent(): array
{
    if (!defined('QUEUE_PARENT')) {
        throw new RuntimeException('QUEUE_PARENT belum dikonfigurasi');
    }
    $all = api('/queue/simple/print');
    if (!is_array($all) || $all === []) {
        throw new RuntimeException('Router merespons tapi 0 queue simple diterima.');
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
            'QUEUE_PARENT "%s" tidak cocok dengan router. Yang tersedia: %s',
            QUEUE_PARENT,
            $seen
        ));
    }
    return $byParent;
}

/** Bentuk data tagihan member dari satu queue simple. */
function buildMemberInvoice(array $queue, string $waNeedle = ''): array
{
    $parts   = queueParts((string) ($queue['comment'] ?? ''));
    $targets = array_values(array_filter(array_map('trim', explode(',', (string) ($queue['target'] ?? '')))));
    $mainIp  = ip4($targets[0] ?? '') ?? '-';

    $waIndex = $waNeedle !== '' ? findWaPartIndex($parts, $waNeedle) : null;
    $waIndex ??= findAnyWaPartIndex($parts);
    $nowa    = $waIndex !== null ? (string) ($parts[$waIndex] ?? '') : '';

    // Data pemakaian = total up-byte + total down-byte (queue simple)
    $bytesIn  = explode('/', (string) ($queue['bytes'] ?? '0/0'));
    $dataUsed = (int) ($bytesIn[0] ?? 0) + (int) ($bytesIn[1] ?? 0);

    return [
        'found'        => true,
        'kind'         => 'member',
        'queue_id'     => (string) ($queue['.id'] ?? ''),
        'id'           => $mainIp !== '-' ? getIpSuffix($mainIp) : '',
        'ip'           => $mainIp,
        'name'         => cleanQueueName((string) ($queue['name'] ?? '')),
        'nowa'         => $nowa,
        'paket'        => paketLabel($parts[0] ?? ''),
        'paket_nilai'  => $parts[0] ?? '',
        'tagihan'      => invoiceRpLabel($parts[1] ?? ''),
        'tagihan_rp'   => invoiceRpRaw($parts[1] ?? ''),
        'data'         => formatBytes($dataUsed),
        'jatuh_tempo'  => formatDateOnly($parts[2] ?? ''),
        'due_date'     => $parts[2] ?? '',
        'status'       => $parts[3] ?? '',
        'status_label' => invoiceStatusLabel($parts[3] ?? ''),
        'voucher'      => $parts[4] ?? '',
        'paid'         => isPaid($parts[3] ?? ''),
        'total'        => $parts[1] ?? '',
    ];
}

/** Cari member di queue simple: via ID (oktet IP) atau No WA. */
function findMemberInQueues(string $query): ?array
{
    $needleWa = normalizeWa($query);
    $digits   = preg_replace('/\D+/', '', $query) ?? '';
    $isWaLike = strlen($needleWa) >= 8;

    // ID: 1–3 digit dipadding ke 3 digit lalu dicocokkan dengan oktet terakhir IP.
    $suffix = ($digits !== '' && strlen($digits) <= 3)
        ? str_pad($digits, 3, '0', STR_PAD_LEFT)
        : '';

    foreach (queuesInParent() as $queue) {
        $parts   = queueParts((string) ($queue['comment'] ?? ''));
        $targets = array_values(array_filter(array_map('trim', explode(',', (string) ($queue['target'] ?? '')))));

        $matchId = false;
        if ($suffix !== '') {
            foreach ($targets as $t) {
                $ip = ip4($t);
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


/* ============================================================
 * Pencarian — voucher hotspot
 * ============================================================ */

/** Cari entry /ip/hotspot/host yang comment-nya sama dengan kode voucher. */
function findHotspotHostByComment(string $code): ?array
{
    $code = trim($code);
    if ($code === '') {
        return null;
    }
    foreach (api('/ip/hotspot/host/print', ['?comment=' . $code]) as $hostRow) {
        if (trim((string) ($hostRow['comment'] ?? '')) === $code) {
            return $hostRow;
        }
    }
    return null;
}

/**
 * Cari voucher di /ip/hotspot/user berdasarkan kode.
 * - 'Belum terpakai' : comment user diawali "vc-"
 * - 'Aktif'          : ada di /ip/hotspot/active (user = kode) ATAU /ip/hotspot/host (comment = kode)
 * - 'Standby'        : selain itu
 */
function findVoucher(string $code): ?array
{
    $code = trim($code);
    if ($code === '') {
        return null;
    }

    $user = null;
    foreach (api('/ip/hotspot/user/print', ['?name=' . $code]) as $cand) {
        if (trim((string) ($cand['name'] ?? '')) === $code) {
            $user = $cand;
            break;
        }
    }
    if ($user === null) {
        return null;
    }

    $comment  = trim((string) ($user['comment'] ?? ''));
    $isUnused = stripos($comment, 'vc-') === 0;

    $act = null;
    foreach (api('/ip/hotspot/active/print', ['?user=' . $code]) as $a) {
        if (trim((string) ($a['user'] ?? '')) === $code) {
            $act = $a;
            break;
        }
    }

    $host     = findHotspotHostByComment($code);
    $isActive = !$isUnused && ($act !== null || $host !== null);

    if ($isUnused) {
        $statusLabel = 'Belum terpakai';
    } elseif ($isActive) {
        $statusLabel = 'Aktif';
    } else {
        $statusLabel = 'Standby';
    }

    $src    = $act ?? $host ?? [];
    $paket  = (string) ($src['profile'] ?? $user['profile'] ?? '-');
    $server = (string) ($src['server'] ?? $user['server'] ?? '-');

    $aktifAt = preg_match('/^\d{4}-\d{2}-\d{2}\s+\d{2}:\d{2}:\d{2}$/', $comment) ? $comment : '';

    return [
        'found'        => true,
        'kind'         => 'voucher',
        'queue_id'     => '',
        'id'           => (string) ($user['name'] ?? $code),
        'name'         => (string) ($user['name'] ?? $code),
        'paket'        => $paket,
        'server'       => $server,
        'posisi'       => $isActive ? $server : ($isUnused ? 'Belum terpakai' : 'Standby'),
        'status'       => $statusLabel,
        'status_label' => $statusLabel,
        'aktif_at'     => $aktifAt !== '' ? formatDateTime($aktifAt) : '-',
        'paid'         => true,
    ];
}


/* ============================================================
 * Pencarian terpadu
 * ============================================================ */

/**
 * Cari tagihan via ID (oktet IP), No WA, atau kode voucher.
 * Urutan: queue simple (member) → hotspot user (voucher).
 */
function locateQueue(string $query): ?array
{
    $query = trim($query);
    if ($query === '') {
        return null;
    }

    $member = findMemberInQueues($query);
    if ($member !== null) {
        return $member;
    }

    return findVoucher($query);
}

/** Baca satu queue berdasarkan .id (dipakai status & refresh). */
function readInvoiceFromQueue(string $queueId): ?array
{
    foreach (api('/queue/simple/print') as $q) {
        if ((string) ($q['.id'] ?? '') !== $queueId) {
            continue;
        }
        $parts = queueParts((string) ($q['comment'] ?? ''));
        return [
            'status'   => $parts[3] ?? '',
            'voucher'  => $parts[4] ?? '',
            'due_date' => $parts[2] ?? '',
            'total'    => invoiceRpRaw($parts[1] ?? ''),
        ];
    }
    return null;
}


/* ============================================================
 * Endpoint AJAX — dipanggil lewat index.php?action=...
 * ============================================================ */

/** search: cari tagihan via ID, No WA, atau voucher */
function handleSearch(): void
{
    $query = trim((string) ($_GET['q'] ?? ''));

    if ($query === '') {
        jsonResponse(['found' => false, 'message' => 'Masukkan No ID, No WA, atau kode voucher.'], 400);
    }

    try {
        $found = withRouterLock(static fn() => locateQueue($query));

        if ($found === null) {
            jsonResponse(['found' => false, 'message' => 'Tagihan atau voucher tidak ditemukan.'], 404);
        }

        if (($found['kind'] ?? '') === 'member') {
            $found['qris']         = qrisEnabled();
            $found['total_rp']     = $found['tagihan_rp'];
            $found['active_order'] = null;
        }

        jsonResponse($found);
    } catch (Throwable $e) {
        error_log('index search: ' . $e->getMessage());
        $debug = defined('APP_DEBUG') && APP_DEBUG;
        jsonResponse([
            'found'   => false,
            'message' => $debug ? '⚠️ ' . $e->getMessage() : 'Terjadi kesalahan saat menghubungi router.',
        ], 500);
    }
}

/** pay: buat transaksi QRIS untuk tagihan member (nominal dari router, dibuat unik) */
function handlePay(): void
{
    try {
        $in = json_decode(file_get_contents('php://input') ?: '[]', true);
        if (!is_array($in)) {
            $in = [];
        }

        $queueId  = trim((string) ($in['queue_id'] ?? ''));
        $clientId = str_pad(
            preg_replace('/\D+/', '', (string) ($in['id'] ?? '')) ?? '',
            3, '0', STR_PAD_LEFT
        );

        if ($queueId === '' || $clientId === '') {
            jsonResponse(['ok' => false, 'message' => 'Data tagihan tidak lengkap.'], 400);
        }

        $gw = makeGateway();
        if ($gw === null) {
            jsonResponse(['ok' => false, 'message' => 'Pembayaran otomatis belum diaktifkan. Hubungi admin.'], 503);
        }

        $queue = withRouterLock(static function () use ($queueId) {
            foreach (api('/queue/simple/print') as $q) {
                if ((string) ($q['.id'] ?? '') === $queueId) {
                    return $q;
                }
            }
            return null;
        });

        if ($queue === null || (string) ($queue['parent'] ?? '') !== (string) QUEUE_PARENT) {
            jsonResponse(['ok' => false, 'message' => 'Queue tidak ditemukan.'], 404);
        }

        // ID yang dikirim harus sesuai dengan oktet IP queue
        $queueIdSuffix = '';
        foreach (array_values(array_filter(array_map('trim', explode(',', (string) ($queue['target'] ?? ''))))) as $t) {
            $ip = ip4($t);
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
                'ok'      => false,
                'paid'    => true,
                'voucher' => $parts[4] ?? '',
                'message' => 'Tagihan sudah LUNAS.',
            ], 200);
        }

        $total = invoiceRpRaw($parts[1] ?? '');
        if ($total < 1000) {
            jsonResponse(['ok' => false, 'message' => 'Nominal tagihan tidak valid. Hubungi admin.'], 400);
        }

        $orderId     = 'KWH-' . $clientId . '-' . time();
        $ttl         = (int) (defined('PAY_QR_TTL') ? PAY_QR_TTL : 900);
        $name        = cleanQueueName((string) ($queue['name'] ?? ''));
        $chargeTotal = uniqueQrisAmount($total);

        $qr       = $gw->createQris($orderId, $chargeTotal, $name, $ttl);
        $qrString = (string) ($qr['qr_string'] ?? '');
        $qrImage  = (string) ($qr['qr_image'] ?? '');
        if ($qrString === '' && $qrImage === '') {
            throw new RuntimeException('Gateway tidak mengembalikan QRIS.');
        }

        $expiredAt = (string) ($qr['expired_at'] ?? date('c', time() + $ttl));

        orderCreate([
            'order_id'    => $orderId,
            'kind'        => 'invoice',
            'queue_id'    => $queueId,
            'target'      => (string) ($queue['target'] ?? ''),
            'client_id'   => $clientId,
            'client_name' => $name,
            'nowa'        => $parts[5] ?? '',
            'price'       => (string) $total,      // nominal tagihan asli
            'total'       => $chargeTotal,         // nominal QRIS (unik)
            'due_date'    => $parts[2] ?? '',
            'status'      => 'pending',
            'gateway'     => $gw->name(),
            'qr_string'   => $qrString,
            'qr_image'    => $qrImage,
            'expires_at'  => $expiredAt,
        ]);

        jsonResponse([
            'ok'         => true,
            'order_id'   => $orderId,
            'total'      => $chargeTotal,
            'qr_string'  => $qrString,
            'qr_image'   => $qrImage,
            'expired_at' => $expiredAt,
            'gateway'    => $gw->name(),
        ]);
    } catch (Throwable $e) {
        error_log('index pay: ' . $e->getMessage());
        jsonResponse(['ok' => false, 'message' => 'Gagal membuat QRIS.'], 500);
    }
}

/**
 * buy: QRIS untuk pembelian paket baru.
 * Paket & harga diambil dari tabel profiles (id), bukan dari input bebas.
 */
function handleBuy(): void
{
    try {
        $in = json_decode(file_get_contents('php://input') ?: '[]', true);
        if (!is_array($in)) {
            $in = [];
        }

        $nama    = trim((string) ($in['nama'] ?? ''));
        $wa      = normalizeWa((string) ($in['wa'] ?? ''));
        $paketId = (int) ($in['paket'] ?? 0);

        if ($nama === '' || strlen($wa) < 8) {
            jsonResponse(['ok' => false, 'message' => 'Nama dan No. WA wajib diisi dengan benar.'], 400);
        }

        $item = getPaketById($paketId);
        if ($item === null) {
            jsonResponse(['ok' => false, 'message' => 'Paket tidak valid.'], 400);
        }
        $item = paketView($item);

        $total = (int) $item['amount'];
        if ($total < 1000) {
            jsonResponse(['ok' => false, 'message' => 'Harga paket tidak valid. Hubungi admin.'], 400);
        }

        $gw = makeGateway();
        if ($gw === null) {
            jsonResponse(['ok' => false, 'message' => 'Pembayaran otomatis belum diaktifkan.'], 503);
        }

        $orderId     = 'BUY-' . $wa . '-' . time();
        $ttl         = (int) (defined('PAY_QR_TTL') ? PAY_QR_TTL : 900);
        $chargeTotal = uniqueQrisAmount($total);

        $qr       = $gw->createQris($orderId, $chargeTotal, $nama, $ttl);
        $qrString = (string) ($qr['qr_string'] ?? '');
        $qrImage  = (string) ($qr['qr_image'] ?? '');
        if ($qrString === '' && $qrImage === '') {
            throw new RuntimeException('Gateway tidak mengembalikan QRIS.');
        }
        $expiredAt = (string) ($qr['expired_at'] ?? date('c', time() + $ttl));

        orderCreate([
            'order_id'    => $orderId,
            'kind'        => 'buy',
            'queue_id'    => '',
            'target'      => '',
            'client_id'   => '',
            'client_name' => $nama,
            'nowa'        => $wa,
            'price'       => (string) $total,      // harga paket asli
            'paket_id'    => (string) $paketId,    // ID profil
            'jenis'       => $item['type'],
            'total'       => $chargeTotal,         // nominal QRIS (unik)
            'due_date'    => '',
            'status'      => 'pending',
            'gateway'     => $gw->name(),
            'qr_string'   => $qrString,
            'qr_image'    => $qrImage,
            'expires_at'  => $expiredAt,
        ]);

        jsonResponse([
            'ok'         => true,
            'order_id'   => $orderId,
            'total'      => $chargeTotal,
            'qr_string'  => $qrString,
            'qr_image'   => $qrImage,
            'expired_at' => $expiredAt,
        ]);
    } catch (Throwable $e) {
        error_log('index buy: ' . $e->getMessage());
        jsonResponse(['ok' => false, 'message' => 'Gagal membuat QRIS.'], 500);
    }
}

/** status: polling status pembayaran (+ fallback gateway & comment queue) */
function handleStatus(): void
{
    $orderId = trim((string) ($_GET['order_id'] ?? ''));
    $order   = $orderId !== '' ? orderFindById($orderId) : null;

    if ($order === null) {
        jsonResponse(['error' => true, 'message' => 'Order tidak ditemukan.'], 404);
    }

    if ($order['status'] === 'pending') {
        $expiresTs = strtotime((string) ($order['expires_at'] ?? ''));
        if ($expiresTs !== false && $expiresTs < time()) {
            orderUpdate($orderId, ['status' => 'expired', 'error' => 'qr_expired']);
            $order = orderFindById($orderId);
        }
    }

    // Fallback 1: cek gateway (tanpa lock, network I/O)
    if ($order['status'] === 'pending') {
        try {
            if ($gw = makeGateway()) {
                $chk = $gw->queryStatus($orderId);

                if (($chk['status'] ?? '') === 'paid') {
                    $res = settlePaid($order, (int) ($chk['amount'] ?? $order['total']), $gw->name() . '-poll');
                    if (!empty($res['ok'])) {
                        $order = orderFindById($orderId);
                    }
                } elseif (($chk['status'] ?? '') === 'failed') {
                    orderUpdate($orderId, ['status' => 'failed', 'error' => 'gateway_expired']);
                    $order = orderFindById($orderId);
                }
            }
        } catch (Throwable $e) {
            error_log('index status gateway: ' . $e->getMessage());
        }
    }

    // Fallback 2: admin melunasi manual di router (hanya tagihan member)
    if (($order['status'] ?? '') === 'pending' && ($order['kind'] ?? 'invoice') === 'invoice' && !empty($order['queue_id'])) {
        try {
            $inv = withRouterLock(static fn() => readInvoiceFromQueue((string) $order['queue_id']));

            if ($inv !== null && isPaid($inv['status'])) {
                markPaidFromQueue($order, (string) $inv['voucher'], (int) $order['total']);
                $order = orderFindById($orderId);
            }
        } catch (Throwable $e) {
            error_log('index status queue: ' . $e->getMessage());
        }
    }

    $isPaidNow = ($order['status'] ?? '') === 'paid';

    jsonResponse([
        'order_id'   => $order['order_id'],
        'status'     => $order['status'],
        'paid'       => $isPaidNow,
        'voucher'    => $isPaidNow ? (($order['voucher'] ?? '') ?: null) : null,
        'total'      => (int) $order['total'],
        'expires_at' => $order['expires_at'],
        'message'    => $order['error'] ?? null,
    ]);
}

/** refresh: cek lunas manual (tanpa gateway) */
function handleRefresh(): void
{
    $queueId = trim((string) ($_GET['queue_id'] ?? ''));

    if ($queueId === '' || !preg_match('/^\*?[A-Za-z0-9]+$/', $queueId)) {
        jsonResponse(['error' => true, 'message' => 'queue_id tidak valid.'], 400);
    }

    try {
        $inv = withRouterLock(static fn() => readInvoiceFromQueue($queueId));

        if ($inv === null) {
            jsonResponse(['error' => true, 'message' => 'Queue tidak ditemukan.'], 404);
        }

        jsonResponse([
            'ok'           => true,
            'paid'         => isPaid($inv['status']),
            'voucher'      => $inv['voucher'] !== '' ? $inv['voucher'] : null,
            'status'       => $inv['status'],
            'status_label' => invoiceStatusLabel($inv['status']),
            'due_date'     => formatDateOnly($inv['due_date']),
            'total'        => $inv['total'],
        ]);
    } catch (Throwable $e) {
        error_log('index refresh: ' . $e->getMessage());
        $debug = defined('APP_DEBUG') && APP_DEBUG;
        jsonResponse([
            'error'   => true,
            'message' => $debug ? $e->getMessage() : 'Gagal membaca router.',
        ], 500);
    }
}

/**
 * Router AJAX: panggil sebelum output HTML.
 * true = request sudah ditangani, false = render halaman biasa.
 */
function routeAjax(): bool
{
    switch ((string) ($_GET['action'] ?? '')) {
        case 'search':  handleSearch();  return true;
        case 'pay':     handlePay();     return true;
        case 'buy':     handleBuy();     return true;
        case 'status':  handleStatus();  return true;
        case 'refresh': handleRefresh(); return true;
    }
    return false;
}


/* ============================================================
 * Data untuk view
 * ============================================================ */

function buildPaymentData(): array
{
    $qrisActive = qrisEnabled();

    $payConfig = [
        'qris' => [
            'label' => $qrisActive ? 'QRIS Otomatis' : 'QRIS',
            'icon'  => '📱',
            'auto'  => $qrisActive,
            'sub'   => $qrisActive
                ? 'Scan → lunas → voucher keluar sendiri'
                : 'Scan QR statis milik admin',
        ],
        'transfer' => ['label' => 'Transfer Bank', 'icon' => '🏦', 'auto' => false, 'sub' => 'Manual, konfirmasi admin'],
        'dana'     => ['label' => 'DANA',          'icon' => '💳', 'auto' => false, 'sub' => 'Manual, konfirmasi admin'],
        'gopay'    => ['label' => 'GoPay',         'icon' => '💚', 'auto' => false, 'sub' => 'Manual, konfirmasi admin'],
        'bri'      => [
            'label' => $qrisActive ? 'BRI Virtual/Auto' : 'BRI',
            'icon'  => '🏧',
            'auto'  => false,
            'sub'   => 'Manual, konfirmasi admin',
        ],
    ];

    $payTargets = [
        'dana'     => '0813-2896-9125 (a.n. SURATNA)',
        'gopay'    => '0813-2896-9125 (a.n. SURATNA)',
        'bri'      => '7061 01019771530 (a.n. SURATNA)',
        'transfer' => 'BRI 7061 01019771530 (a.n. SURATNA)',
    ];

    return [
        'qris_active'  => $qrisActive,
        'pay_config'   => $payConfig,
        'pay_targets'  => $payTargets,
        'client_order' => isset($_GET['order']) ? trim((string) $_GET['order']) : '',
        'paket'        => [
            'bulanan' => getPaketList('member'),
            'hotspot' => getPaketList('hotspot'),
        ],
    ];
}

/** Render satu kartu paket (dipakai jika render dari PHP, bukan app.js). */
function renderPaketCard(array $p, string $jenis): string
{
    $p        = paketView($p);
    $harga    = $p['amount'] > 0 ? 'Rp ' . number_format($p['amount'], 0, ',', '.') : '-';
    $icon     = $jenis === 'member' ? '📅' : '🎫';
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
    $p     = paketView($p);
    $harga = $p['amount'] > 0 ? 'Rp ' . number_format($p['amount'], 0, ',', '.') : '-';

    return '<div class="paket-card paket-banner">'
         . '<span class="paket-icon">📅</span>'
         . '<span class="paket-name">' . h($p['name']) . '</span>'
         . ($p['validity'] !== ''
             ? '<span class="paket-validity">Masa aktif: ' . h($p['validity']) . '</span>'
             : '')
         . '<span class="paket-price">' . $harga . '</span>'
         . '</div>';
}