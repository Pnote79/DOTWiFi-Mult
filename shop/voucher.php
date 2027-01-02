<?php
declare(strict_types=1);

/**
 * voucher.php — Pembuatan dan pengelolaan voucher MikroTik.
 */

require_once __DIR__ . '/../config/router-api.php';

const VOUCHER_CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

function voucherRandomCode(int $length = 6): string
{
    $alphabet = VOUCHER_CODE_ALPHABET;
    $max = strlen($alphabet) - 1;
    $code = '';

    for ($i = 0; $i < $length; $i++) {
        $code .= $alphabet[random_int(0, $max)];
    }

    return $code;
}

function voucherHotspotExists(string $code): bool
{
    $rows = api('/ip/hotspot/user/print', ['?name=' . $code]);

    foreach ($rows as $row) {
        if (trim((string)($row['name'] ?? '')) === $code) {
            return true;
        }
    }

    return false;
}

function generateUnusedHotspotCode(int $length = 4): string
{
    if ($length < 1) {
        throw new InvalidArgumentException('Panjang kode voucher minimal 1.');
    }

    for ($attempt = 0; $attempt < 50; $attempt++) {
        $code = strtoupper(voucherRandomCode($length));

        if (!voucherHotspotExists($code)) {
            return $code;
        }
    }

    throw new RuntimeException('Gagal membuat kode voucher unik.');
}

function normalizeRouterDate(?string $value): string
{
    $timestamp = strtotime(trim((string)$value));

    return $timestamp === false
        ? date('Y-m-d H:i:s')
        : date('Y-m-d H:i:s', $timestamp);
}

function hotspotProfileFromPaket(array $paket): string
{
    $ctxProfile = function_exists('routerContextVal')
        ? routerContextVal('hotspot_profile', defined('HOTSPOT_PROFILE') ? (string) HOTSPOT_PROFILE : '')
        : (defined('HOTSPOT_PROFILE') ? (string) HOTSPOT_PROFILE : '');

    return trim((string)(
        $paket['profile']
        ?? $paket['name']
        ?? $paket['nama']
        ?? ($ctxProfile !== '' ? $ctxProfile : null)
        ?? 'default'
    )) ?: 'default';
}

function voucherLimitBytesToRouterOs(string|int|float $raw): int
{
    $str = trim((string) $raw);
    if ($str === '' || $str === '0') {
        return 0;
    }
    if (preg_match('/^(\d+(?:\.\d+)?)\s*([KMG])?B?$/i', $str, $m)) {
        $num  = (float) $m[1];
        $unit = strtoupper($m[2] ?? '');
        if ($num <= 0) {
            return 0;
        }
        if ($unit === 'G') {
            return (int) round($num * 1073741824);
        }
        if ($unit === 'M') {
            return (int) round($num * 1048576);
        }
        if ($unit === 'K') {
            return (int) round($num * 1024);
        }
        // Angka tanpa satuan (format tabel profiles, mis. 15 / 50 / 100 / 500) dalam satuan GB
        if ($num <= 5000) {
            return (int) round($num * 1073741824);
        }
        return (int) round($num);
    }
    return 0;
}

/**
 * Membuat user hotspot baru berdasarkan profil paket.
 */
function createHotspotVoucherInRouter(
    int $paketId,
    string $name,
    string $wa
): string {
    $paket = getPaketById($paketId);

    if ($paket === null) {
        throw new RuntimeException('Paket hotspot tidak ditemukan.');
    }

    if (strtolower((string)($paket['type'] ?? '')) !== 'hotspot') {
        throw new RuntimeException('Paket tersebut bukan paket hotspot.');
    }

    $profile = hotspotProfileFromPaket($paket);
    $code = generateUnusedHotspotCode(4);

    $args = [
        '=name=' . $code,
        '=password=' . $code,
        '=profile=' . $profile,
        '=comment=' . sprintf(
            'vc-qr | %s | %s | %s',
            preg_replace('/\D+/', '', $wa) ?: '-',
            str_replace('|', '/', $name) ?: '-',
            date('Y-m-d H:i:s')
        ),
    ];

    $limitBytesTotal = voucherLimitBytesToRouterOs($paket['limit_bytes'] ?? '');
    if ($limitBytesTotal > 0) {
        $args[] = '=limit-bytes-total=' . (string) $limitBytesTotal;
    }

    api('/ip/hotspot/user/add', $args);

    return $code;
}

/**
 * Voucher login untuk member bulanan.
 */
function generateMemberVoucher(array $order): string
{
    $existing = trim((string)($order['voucher'] ?? ''));

    if ($existing !== '') {
        return strtoupper($existing);
    }

    return voucherRandomCode(5);
}

/**
 * Update comment queue menjadi lunas, tambahkan voucher ke Hotspot,
 * catat pembayaran (system script), dan hapus address-list klien.
 *
 * Format comment queue:
 * price | total | tanggal | status | voucher | nomor-telepon
 */
function markPaidInRouterQueue(
    string $queueId,
    string $voucherCode,
    int $extendSeconds = 0
): array {
    $voucherCode = strtoupper(trim($voucherCode));

    if ($voucherCode === '') {
        throw new InvalidArgumentException('Kode voucher kosong.');
    }

    $queues = api('/queue/simple/print');

    foreach ($queues as $queue) {
        if ((string)($queue['.id'] ?? '') !== $queueId) {
            continue;
        }

        // ── 1. Parse comment DULU, hitung newDue SEBELUM dipakai ──
        $parts = array_values(array_map(
            'trim',
            explode('|', (string)($queue['comment'] ?? ''))
        ));

        while (count($parts) < 6) {
            $parts[] = '';
        }

        // Price wajib ada; fallback aman.
        if ($parts[0] === '' || (int)$parts[0] < 1) {
            $parts[0] = '1';
        }

        $oldDue = strtotime($parts[2] ?: '');
        $baseTime = ($oldDue !== false && $oldDue > time())
            ? $oldDue
            : time();

        $newDue = $extendSeconds > 0
            ? date('Y-m-d H:i', $baseTime + $extendSeconds)
            : ($parts[2] ?: date('Y-m-d H:i'));

        // ── 2. Tambahkan voucher ke Hotspot (comment pakai $newDue) ──
        // Hindari membuat user Hotspot duplikat.
        if (!voucherHotspotExists($voucherCode)) {
            api('/ip/hotspot/user/add', [
                '=name=' . $voucherCode,
                '=password=' . $voucherCode,
                '=profile=MEMBER',
                '=comment=' . $newDue,
            ]);
        }

        // ── 3. Update comment queue jadi lunas ──
        $parts[1] = $parts[0]; // total = price
        $parts[2] = $newDue;
        $parts[3] = 'l';
        $parts[4] = $voucherCode;

        $comment = implode(' | ', $parts);

        api('/queue/simple/set', [
            '=.id=' . $queueId,
            '=comment=' . $comment,
        ]);

        // ── 4. Catat pembayaran (system script) + hapus address-list ──
        $payment = recordPaymentAndDeleteAddressLists($queue, $parts[0]);

        return [
            'ok' => true,
            'comment' => $comment,
            'due_date' => $newDue,
            'voucher' => $voucherCode,
            'amount' => $parts[1],
            'script_name' => $payment['script_name'],
            'address_list_deleted' => $payment['address_list_deleted'],
        ];
    }

    throw new RuntimeException('Queue tidak ditemukan saat penandaan lunas.');
}
/**
 * Ambil IPv4 dari target queue MikroTik.
 * Contoh target: "192.168.1.10/32" → "192.168.1.10"
 */
function voucherIp4(string $value): ?string
{
    $value = trim(explode(',', $value)[0] ?? '');
    $ip = trim(explode('/', $value)[0] ?? '');

    return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)
        ? $ip
        : null;
}

// Catatan: cleanQueueName() sudah dihapus dari sini karena sudah dideklarasikan di logic.php

/**
 * Buat catatan pembayaran sebagai system script di MikroTik.
 */
/**
 * Buat catatan pembayaran sebagai system script di MikroTik.
 */
function addPaymentSystemScript(
    array $queue,
    string|int|float $amount,
    ?string $paidTime = null
): string {
    $queueName = trim((string) ($queue['name'] ?? ''));

    if ($queueName === '') {
        throw new InvalidArgumentException(
            'Nama queue tidak tersedia.'
        );
    }

    $cleanName = function_exists('cleanQueueName')
        ? cleanQueueName($queueName)
        : preg_replace('/[^A-Za-z0-9_.-]+/', '_', $queueName);

    $cleanName = trim((string) $cleanName, '_');
    $date = date('Y-m-d');
    $time = $paidTime ?? date('H:i');

    // Hindari karakter yang bermasalah pada nama script RouterOS.
    $scriptName = sprintf(
        'PPPoE-%s-%s-%s',
        $cleanName,
        preg_replace('/[^0-9.]/', '', (string) $amount),
        $date
    );

    // Nilai source dikirim sebagai satu parameter API RouterOS.
    $source = sprintf(
        ':log info "Paid at %s WIB";',
        str_replace('"', '', $time)
    );

    api('/system/script/add', [
        '=name=' . $scriptName,
        '=owner=' . $date,
        '=source=' . $source,
        '=comment=DoITWifi',
    ]);

    return $scriptName;
}

/**
 * Hapus address-list klien berdasarkan IP target queue dan comment queue.
 */
function deleteQueueAddressLists(array $queue): int
{
    $queueName = trim((string) ($queue['name'] ?? ''));
    $target = trim((string) ($queue['target'] ?? ''));

    if ($queueName === '' || $target === '') {
        return 0;
    }

    $deleted = 0;

    foreach (explode(',', $target) as $rawTarget) {
        $clientIp = voucherIp4($rawTarget);

        if ($clientIp === null) {
            continue;
        }

        $entries = api('/ip/firewall/address-list/print', [
            '?address=' . $clientIp,
            '?comment=' . $queueName,
        ]);

        foreach ($entries as $entry) {
            $entryId = trim((string) ($entry['.id'] ?? ''));

            if ($entryId === '') {
                continue;
            }

            api('/ip/firewall/address-list/remove', [
                '=.id=' . $entryId,
            ]);

            $deleted++;
        }
    }

    return $deleted;
}

/**
 * Catat pembayaran lalu coba hapus address-list.
 *
 * Kegagalan hapus address-list tidak membatalkan pembayaran.
 */
function recordPaymentAndDeleteAddressLists(
    array $queue,
    string|int|float $amount,
    ?string $paidTime = null
): array {
    $scriptName = null;
    $scriptError = null;
    $deleted = 0;
    $addressListError = null;

    try {
        $scriptName = addPaymentSystemScript(
            $queue,
            $amount,
            $paidTime
        );
    } catch (Throwable $e) {
        $scriptError = $e->getMessage();
        error_log('Gagal menambahkan system script: ' . $scriptError);
    }

    try {
        $deleted = deleteQueueAddressLists($queue);
    } catch (Throwable $e) {
        $addressListError = $e->getMessage();
        error_log(
            'Gagal menghapus address-list: ' . $addressListError
        );
    }

    return [
        'script_name' => $scriptName,
        'script_error' => $scriptError,
        'address_list_deleted' => $deleted,
        'address_list_error' => $addressListError,
    ];
}
/**
 * Tebus voucher hotspot/member untuk memperpanjang langganan.
 */
function redeemMemberVoucher(string $queueId, string $code): array
{
    $code = strtoupper(trim($code));
    $queueId = trim($queueId);

    if ($queueId === '' || $code === '') {
        return [
            'ok' => false,
            'message' => 'Queue dan kode voucher wajib diisi.',
        ];
    }

    // Cari user hotspot berisi voucher.
    $user = null;

    foreach (api('/ip/hotspot/user/print', ['?name=' . $code]) as $candidate) {
        if (trim((string)($candidate['name'] ?? '')) === $code) {
            $user = $candidate;
            break;
        }
    }

    if ($user === null) {
        return [
            'ok' => false,
            'message' => 'Kode voucher tidak ditemukan.',
        ];
    }

    $comment = trim((string)($user['comment'] ?? ''));

    // Cek apakah voucher sudah dipakai.
    if (preg_match('/(?:used|dipakai)[|:\s]+([^\s|]+)/i', $comment, $m)) {
        return [
            'ok' => false,
            'message' => 'Voucher sudah dipakai pada ' . $m[1],
        ];
    }

    if (stripos($comment, 'vc-used') !== false) {
        return [
            'ok' => false,
            'message' => 'Voucher sudah terpakai.',
        ];
    }

    // Pastikan queue benar-benar milik parent yang diizinkan.
    $queue = null;
    $activeParent = function_exists('routerContextVal')
        ? routerContextVal('queue_parent', defined('QUEUE_PARENT') ? (string) QUEUE_PARENT : '')
        : (defined('QUEUE_PARENT') ? (string) QUEUE_PARENT : '');

    foreach (api('/queue/simple/print') as $candidate) {
        if (
            (string)($candidate['.id'] ?? '') === $queueId &&
            (string)($candidate['parent'] ?? '') === $activeParent
        ) {
            $queue = $candidate;
            break;
        }
    }

    if ($queue === null) {
        return [
            'ok' => false,
            'message' => 'Tagihan member tidak ditemukan.',
        ];
    }

    // Tentukan durasi berdasarkan profile paket voucher.
    $duration = hotspotDurationSeconds((string)($user['profile'] ?? ''));

    // Tandai voucher sebagai dipakai sebelum memperpanjang queue.
    api('/ip/hotspot/user/set', [
        '=.id=' . (string)($user['.id'] ?? ''),
        '=comment=vc-used | ' . date('Y-m-d H:i:s'),
    ]);

    $result = markPaidInRouterQueue(
        $queueId,
        $code,
        $duration
    );

    // Ambil nilai nominal (harga/total) dari hasil comment queue yang telah diperbarui
    $parts = explode('|', $result['comment']);
    $amount = trim($parts[0] ?? '0');

    recordPaymentAndDeleteAddressLists($queue, $amount);

    return [
        'ok' => true,
        'message' => 'Top up berhasil.',
        'data' => [
            'voucher' => $code,
            'due_date' => $result['due_date'],
        ],
    ];
}

/**
 * Estimasi durasi dari nama/profile paket.
 */
function hotspotDurationSeconds(string $profile): int
{
    $profile = strtolower($profile);

    if (preg_match('/(\d+)\s*(hari|day|d)/i', $profile, $m)) {
        return max(1, (int)$m[1]) * 86400;
    }

    if (str_contains($profile, 'harian')) {
        return 86400;
    }

    if (str_contains($profile, 'minggu') || str_contains($profile, 'week')) {
        return 6 * 86400;
    }

    if (str_contains($profile, 'bulanan') || str_contains($profile, 'month')) {
        return 30 * 86400;
    }

    // Default aman.
    return 30 * 86400;
}