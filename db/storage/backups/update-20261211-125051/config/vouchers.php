<?php
declare(strict_types=1);

/**
 * voucher.php — Redeem voucher dari halaman klien.
 *
 * Format comment queue (queue-comment.php):
 *   price | total | due_date (Y-m-d H:i) | status | voucher | nowa
 *   contoh: 150 | 150 | 2026-11-04 17:33 | l | ABCD | 085755081668
 *
 * Jenis voucher (dari comment user hotspot):
 *   - mb-qris-DDMMYY → voucher TOP UP (username 8 char, profil MEMBER)
 *   - vc-qris-DDMMYY → voucher LOGIN HOTSPOT (username 4 char, profil sesuai durasi)
 *
 * Setelah dipakai, comment user hotspot diisi tanggal kedaluwarsa (+1 bulan)
 * agar tidak terhapus oleh script otomatis MikroTik.
 */

require_once __DIR__ . '/router-config.php';
require_once __DIR__ . '/router-api.php';
require_once __DIR__ . '/queue-comment.php';
date_default_timezone_set('Asia/Jakarta');

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';

// ---------------------------------------------------------------
// CORS: izinkan hanya origin yang terdaftar di ALLOWED_ORIGIN.
// ---------------------------------------------------------------
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
if ($origin !== '' && defined('ALLOWED_ORIGIN') && hash_equals((string) ALLOWED_ORIGIN, $origin)) {
    header('Access-Control-Allow-Origin: ' . ALLOWED_ORIGIN);
    header('Vary: Origin');
}
header('Access-Control-Allow-Methods: POST, OPTIONS');
header('Access-Control-Allow-Headers: Content-Type');

if ($method === 'OPTIONS') {
    http_response_code(204);
    exit;
}

/**
 * Kirim response JSON lalu hentikan eksekusi.
 */
function jsonOut(array $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    exit;
}

if ($method !== 'POST') {
    header('Allow: POST, OPTIONS');
    jsonOut(['error' => 'method_not_allowed', 'message' => 'Gunakan POST'], 405);
}

/**
 * Baca body JSON dari request. Mengembalikan array kosong bila body kosong.
 */
function readJsonBody(): array
{
    $raw  = file_get_contents('php://input') ?: '';
    $data = json_decode($raw, true);
    if ($raw !== '' && !is_array($data)) {
        jsonOut(['error' => 'invalid_json', 'message' => 'Format JSON tidak valid'], 400);
    }
    return is_array($data) ? $data : [];
}

/**
 * Normalisasi nomor WA ke format tanpa kode negara dan tanpa 0 di depan.
 * Contoh: +62 857-5508-1668 → 8575508 1668 (tanpa spasi).
 */
function normalizeWa(string $value): string
{
    $digits = preg_replace('/\D+/', '', $value) ?? '';
    if (str_starts_with($digits, '62')) return substr($digits, 2);
    if (str_starts_with($digits, '0'))  return substr($digits, 1);
    return $digits;
}

/**
 * Cari queue milik klien. Urutan prioritas:
 *   1. queue_id (.id langsung)
 *   2. IP target queue
 *   3. nomor WA di comment queue
 * Hanya queue dengan parent QUEUE_PARENT yang diproses.
 */
function findQueueForRedeem(string $queueId, string $target, string $nowa): ?array
{
    if (!defined('QUEUE_PARENT')) throw new RuntimeException('QUEUE_PARENT belum dikonfigurasi');

    $needleIp = ip4($target);
    $needleWa = normalizeWa($nowa);

    foreach (api('/queue/simple/print') as $q) {
        if ((string) ($q['parent'] ?? '') !== (string) QUEUE_PARENT) continue;

        // 1. Cocokkan berdasarkan ID queue.
        if ($queueId !== '' && (string) ($q['.id'] ?? '') === $queueId) return $q;

        // 2. Cocokkan berdasarkan IP utama target.
        if ($needleIp !== null) {
            $mainIp = ip4(explode(',', (string) ($q['target'] ?? ''))[0] ?? '');
            if ($mainIp === $needleIp) return $q;
        }

        // 3. Cocokkan berdasarkan nomor WA di comment.
        if ($needleWa !== '') {
            $nowaInQueue = qcParse((string) ($q['comment'] ?? ''))['nowa'];
            if (normalizeWa($nowaInQueue) === $needleWa) return $q;
        }
    }
    return null;
}

/**
 * Tentukan jenis voucher dari prefix comment user hotspot.
 *   mb- → 'bulanan' (top up)
 *   vc- → 'hotspot' (login)
 *   lainnya → null (sudah dipakai atau tidak dikenal)
 */
function voucherTypeFromComment(string $comment): ?string
{
    $c = trim($comment);
    if (preg_match('/^mb-/i', $c)) return 'bulanan';
    if (preg_match('/^vc-/i', $c)) return 'hotspot';
    return null;
}

/**
 * Hitung jatuh tempo baru: +1 bulan dari jatuh tempo lama, jam dipertahankan.
 * Jika jatuh tempo lama sudah lewat, dihitung dari hari ini.
 */
function nextDueDateFromCurrent(string $current): string
{
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})(?:\s+(\d{2}:\d{2}))?/', trim($current), $m)) {
        $time = $m[4] ?? '17:33';
        $cur  = mktime(0, 0, 0, (int) $m[2], (int) $m[3], (int) $m[1]);
        if ($cur !== false) {
            $base = $cur >= time() ? strtotime('+1 month', $cur) : time();
            return date('Y-m-d', $base ?: time()) . ' ' . $time;
        }
    }
    return date('Y-m-d H:i', strtotime('+1 month'));
}

/**
 * Bersihkan nama queue dari suffix domain dan angka (IP/ID).
 * Mengembalikan '-' jika hasilnya kosong.
 */
function cleanQueueName(string $name): string
{
    $clean = preg_replace('/@?(?:kwhotspot(?:\.net)?|kwmedia(?:\.id)?)|[0-9.]+/i', '', $name) ?? $name;
    $clean = trim($clean);
    return $clean !== '' ? $clean : '-';
}

try {
    $body = readJsonBody();

    $queueId = trim((string) ($body['queue_id'] ?? ''));
    $target  = trim((string) ($body['target']   ?? ''));
    $nowa    = trim((string) ($body['nowa']     ?? ''));
    $voucher = trim((string) ($body['voucher']  ?? ''));

    // Validasi input.
    if ($voucher === '' || strlen($voucher) > 64) {
        jsonOut(['error' => 'invalid_voucher', 'message' => 'Masukkan kode voucher yang valid'], 400);
    }
    if ($queueId === '' && $target === '' && $nowa === '') {
        jsonOut(['error' => 'invalid_client', 'message' => 'Identitas klien tidak lengkap'], 400);
    }

    // Seluruh proses redeem dijalankan di dalam lock agar tidak bentrok
    // dengan request lain ke router.
    $result = withRouterLock(function () use ($queueId, $target, $nowa, $voucher): array {

        // --- 1. Cari queue klien ---
        $queue = findQueueForRedeem($queueId, $target, $nowa);
        if ($queue === null) {
            return ['_status' => 404, 'error' => 'queue_not_found', 'message' => 'Queue klien tidak ditemukan'];
        }

        // --- 2. Cari voucher di user hotspot ---
        $user = null;
        foreach (api('/ip/hotspot/user/print', ['?name=' . $voucher]) as $cand) {
            if (($cand['name'] ?? '') === $voucher) { $user = $cand; break; }
        }
        if ($user === null) {
            return ['_status' => 404, 'error' => 'voucher_not_found', 'message' => 'Voucher tidak ditemukan'];
        }

        // --- 3. Pastikan voucher belum dipakai ---
        $type = voucherTypeFromComment((string) ($user['comment'] ?? ''));
        if ($type === null) {
            return ['_status' => 409, 'error' => 'voucher_used', 'message' => 'Voucher sudah digunakan'];
        }

        // --- 4. Tandai voucher terpakai ---
        // Comment diisi tanggal kedaluwarsa (+1 bulan) agar script penghapus
        // otomatis MikroTik tidak menghapus voucher ini.
        $redeemedAt = date('Y-m-d H:i:s');
        $expiredAt  = date('Y-m-d H:i:s', strtotime('+1 month'));

        api('/ip/hotspot/user/set', [
            '=.id=' . (string) $user['.id'],
            '=comment=' . $expiredAt,
        ]);

        // --- 5. Perbarui comment queue klien ---
        $f = qcParse((string) ($queue['comment'] ?? ''));
        $f['total']   = $f['price'];
        $f['status']  = QC_STATUS_PAID;
        $f['voucher'] = $voucher;

        // Top up (mb-): jatuh tempo diperpanjang 1 bulan.
        // Voucher hotspot (vc-): masa aktif diatur profil, jatuh tempo tidak diubah.
        if ($type === 'bulanan') {
            $f['due_date'] = nextDueDateFromCurrent((string) $f['due_date']);
        }

        api('/queue/simple/set', [
            '=.id=' . (string) $queue['.id'],
            '=comment=' . qcBuild($f),
        ]);

        // --- 6. Catat log pembayaran sebagai script di MikroTik ---
        // Dibuat SEBELUM address-list dihapus agar catatan tetap ada.
        // Catatan: dua redeem di tanggal yang sama untuk queue yang sama
        // akan menghasilkan nama script identik dan akan ditolak router.
        $cleanName       = cleanQueueName((string) ($queue['name'] ?? ''));
        $calculatedValue = (string) $f['total'];
        $date            = date('Y-m-d');
        $time            = date('H:i');

        $scriptName = "PPPoE|" . $cleanName . "|" . $calculatedValue . "|" . $date;

        api('/system/script/add', [
            '=name=' . $scriptName,
            '=owner=' . $date,
            '=source=Paid at ' . $time . ' WIB',
            '=comment=DoITWifi',
        ]);

        // --- 7. Hapus address-list klien ---
        // Hanya entri yang comment-nya sama dengan nama queue DAN address-nya
        // sama dengan IP target queue yang dihapus.
        $queueName = (string) ($queue['name'] ?? '');

        foreach (explode(',', (string) ($queue['target'] ?? '')) as $rawIp) {
            $clientIp = ip4($rawIp);
            if ($clientIp === null) continue;

            foreach (api('/ip/firewall/address-list/print', [
                '?address=' . $clientIp,
                '?comment=' . $queueName,
            ]) as $entry) {
                $eid = (string) ($entry['.id'] ?? '');
                if ($eid !== '') {
                    api('/ip/firewall/address-list/remove', ['=.id=' . $eid]);
                }
            }
        }

        // --- 8. Kembalikan hasil ke klien ---
        return [
            '_status'     => 200,
            'ok'          => true,
            'type'        => $type,
            'message'     => $type === 'bulanan' ? 'Top up berhasil' : 'Voucher berhasil digunakan',
            'redeemed_at' => $redeemedAt,
            'queue_name'  => cleanQueueName((string) ($queue['name'] ?? '')),
            'price'       => $f['price'],
            'total'       => $f['total'],
            'due_date'    => $f['due_date'],
        ];
    });

    $status = (int) ($result['_status'] ?? 200);
    unset($result['_status']);
    jsonOut($result, $status);

} catch (Throwable $e) {
    error_log('voucher.php: ' . $e->getMessage());
    jsonOut(['error' => 'server_error', 'message' => 'Terjadi kesalahan saat menghubungi router'], 500);
}