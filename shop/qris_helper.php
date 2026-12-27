<?php
declare(strict_types=1);

if (!defined('UNIQUE_AMOUNT_THRESHOLD')) {
    define('UNIQUE_AMOUNT_THRESHOLD', 30000);
}

/**
 * Nilai default pengaturan kode unik pembayaran.
 */
function payUniqueSettingsDefaults(): array
{
    return [
        'pay_unique_enabled'      => '1',
        'pay_unique_min_amount'   => '1000',
        'pay_unique_voucher_mode' => 'sub',
        'pay_unique_voucher_min'  => '1',
        'pay_unique_voucher_max'  => '299',
        'pay_unique_invoice_mode' => 'add',
        'pay_unique_invoice_min'  => '1',
        'pay_unique_invoice_max'  => '999',
        'pay_unique_other_mode'   => 'add',
        'pay_unique_other_min'    => '1',
        'pay_unique_other_max'    => '999',
    ];
}

/**
 * Normalisasi jenis transaksi ke kategori aturan kode unik:
 *   - 'voucher' : pembelian voucher hotspot (buy)
 *   - 'invoice' : pembayaran tagihan member (invoice)
 *   - 'other'   : top up seller & transaksi lainnya
 */
function payUniqueNormalizeKind(string $kind): string
{
    $k = strtolower(trim($kind));
    if (in_array($k, ['buy', 'voucher', 'hotspot'], true)) {
        return 'voucher';
    }
    if (in_array($k, ['invoice', 'tagihan', 'member', 'bill'], true)) {
        return 'invoice';
    }
    return 'other';
}

/**
 * Ambil pengaturan kode unik dari konstanta config / app_settings.
 */
function payUniqueLoadSettings(): array
{
    $defaults = payUniqueSettingsDefaults();
    $mapConst = [
        'pay_unique_enabled'      => defined('PAY_UNIQUE_ENABLED') ? (PAY_UNIQUE_ENABLED ? '1' : '0') : null,
        'pay_unique_min_amount'   => defined('PAY_UNIQUE_MIN_AMOUNT') ? (string) PAY_UNIQUE_MIN_AMOUNT : null,
        'pay_unique_voucher_mode' => defined('PAY_UNIQUE_VOUCHER_MODE') ? (string) PAY_UNIQUE_VOUCHER_MODE : null,
        'pay_unique_voucher_min'  => defined('PAY_UNIQUE_VOUCHER_MIN') ? (string) PAY_UNIQUE_VOUCHER_MIN : null,
        'pay_unique_voucher_max'  => defined('PAY_UNIQUE_VOUCHER_MAX') ? (string) PAY_UNIQUE_VOUCHER_MAX : null,
        'pay_unique_invoice_mode' => defined('PAY_UNIQUE_INVOICE_MODE') ? (string) PAY_UNIQUE_INVOICE_MODE : null,
        'pay_unique_invoice_min'  => defined('PAY_UNIQUE_INVOICE_MIN') ? (string) PAY_UNIQUE_INVOICE_MIN : null,
        'pay_unique_invoice_max'  => defined('PAY_UNIQUE_INVOICE_MAX') ? (string) PAY_UNIQUE_INVOICE_MAX : null,
        'pay_unique_other_mode'   => defined('PAY_UNIQUE_OTHER_MODE') ? (string) PAY_UNIQUE_OTHER_MODE : null,
        'pay_unique_other_min'    => defined('PAY_UNIQUE_OTHER_MIN') ? (string) PAY_UNIQUE_OTHER_MIN : null,
        'pay_unique_other_max'    => defined('PAY_UNIQUE_OTHER_MAX') ? (string) PAY_UNIQUE_OTHER_MAX : null,
    ];

    $out = $defaults;
    foreach ($defaults as $key => $def) {
        if ($mapConst[$key] !== null) {
            $out[$key] = $mapConst[$key];
        } elseif (function_exists('setting')) {
            $out[$key] = (string) setting($key, $def);
        }
    }

    return $out;
}

/**
 * Ambil aturan kode unik aktif untuk jenis transaksi tertentu.
 *
 * @return array{enabled:bool, mode:string, min:int, max:int, floor:int, kind:string}
 */
function payUniqueRuleForKind(string $kind = 'other', ?array $cfg = null): array
{
    $s    = $cfg ?? payUniqueLoadSettings();
    $cat  = payUniqueNormalizeKind($kind);
    $mode = strtolower(trim((string) ($s["pay_unique_{$cat}_mode"] ?? 'add')));
    if (!in_array($mode, ['add', 'sub', 'none'], true)) {
        $mode = 'add';
    }

    $min = max(1, (int) ($s["pay_unique_{$cat}_min"] ?? 1));
    $max = max(1, (int) ($s["pay_unique_{$cat}_max"] ?? 999));
    if ($min > $max) {
        [$min, $max] = [$max, $min];
    }

    $floor   = max(100, (int) ($s['pay_unique_min_amount'] ?? 1000));
    $enabled = ((string) ($s['pay_unique_enabled'] ?? '1') === '1') && ($mode !== 'none');

    return [
        'enabled' => $enabled,
        'mode'    => $mode,
        'min'     => $min,
        'max'     => $max,
        'floor'   => $floor,
        'kind'    => $cat,
    ];
}

/**
 * Nominal QRIS unik sesuai pengaturan di Payment Gateway.
 * Default bila belum diubah admin:
 *   - Voucher (buy)     : dikurangi acak 1–299 (min nominal akhir Rp 1.000)
 *   - Tagihan (invoice) : ditambah acak 1–999
 *   - Lainnya (topup)   : ditambah acak 1–999
 */
function uniqueQrisAmount(int $base, string $kind = 'other', ?array $cfg = null): int
{
    $rule = payUniqueRuleForKind($kind, $cfg);

    if (!$rule['enabled'] || $rule['mode'] === 'none') {
        return $base;
    }

    if ($rule['mode'] === 'sub') {
        $maxDelta = max(0, $base - $rule['floor']);
        if ($maxDelta < 1) {
            return max($rule['floor'], $base);
        }
        $low  = min($rule['min'], $maxDelta);
        $high = min($rule['max'], $maxDelta);
        if ($low > $high) {
            $low = $high;
        }
        return max($rule['floor'], $base - random_int($low, $high));
    }

    return $base + random_int($rule['min'], $rule['max']);
}

/**
 * Menghitung CRC16 CCITT-FALSE untuk string QRIS.
 */
function calculateCRC16(string $payload): string
{
    $crc = 0xFFFF;
    for ($i = 0; $i < strlen($payload); $i++) {
        $crc ^= (ord($payload[$i]) << 8);
        for ($j = 0; $j < 8; $j++) {
            if (($crc & 0x8000) !== 0) {
                $crc = (($crc << 1) ^ 0x1021) & 0xFFFF;
            } else {
                $crc = ($crc << 1) & 0xFFFF;
            }
        }
    }
    return strtoupper(str_pad(dechex($crc), 4, '0', STR_PAD_LEFT));
}

/**
 * Mengubah QRIS statis menjadi QRIS dinamis dengan menyisipkan nominal.
 */
function makeDynamicQris(string $staticQris, int $amount): string
{
    if ($amount <= 0) {
        throw new InvalidArgumentException('Nominal harus lebih dari 0.');
    }

    $qris = trim($staticQris);

    // 1. PERBAIKAN: Buang 8 karakter terakhir, bukan 4.
    // 8 karakter = "6304" + 4 digit CRC lama.
    // Kalau cuma buang 4, tag "6304" lama masih ketinggalan dan nanti jadi dobel.
    if (substr($qris, -8, 4) !== '6304') {
        throw new InvalidArgumentException('QRIS statis tidak valid, tidak ada tag 6304.');
    }
    $qris = substr($qris, 0, -8);

    // 2. PERBAIKAN: Ubah Point of Initiation Method (Tag 01) dari '11' jadi '12'.
    // Struktur: 000201 | 010211 | ...
    // Tag 00 = 6 karakter pertama, Tag 01 = 6 karakter berikutnya (posisi 6).
    // Jangan pakai str_replace, bisa kena angka yang sama di tempat lain.
    $tag01 = substr($qris, 6, 6);
    if ($tag01 === '010211') {
        $qris = substr($qris, 0, 6) . '010212' . substr($qris, 12);
    } elseif ($tag01 !== '010212') {
        throw new InvalidArgumentException('Tag 01 tidak ditemukan di awal QRIS. Isi: ' . $tag01);
    }

    // 3. Format Tag 54 untuk nominal (Format: 54{panjang}{nominal})
    $amountStr = (string)$amount;
    $amountLen = str_pad((string)strlen($amountStr), 2, '0', STR_PAD_LEFT);
    $tag54 = "54" . $amountLen . $amountStr;

    // 4. PERBAIKAN: Cari posisi Tag 58 (5802ID) saja sebagai patokan.
    // Jangan pakai strpos($qris, '59'), karena angka '59' bisa muncul di mana saja.
    $pos = strpos($qris, '5802ID');
    if ($pos === false) {
        throw new InvalidArgumentException('Tag 58 (5802ID) tidak ditemukan.');
    }

    // PERBAIKAN: Hapus Tag 54 lama jika sudah ada, biar tidak dobel.
    $before58 = substr($qris, 0, $pos);
    if (preg_match('/54(\d{2})(\d+)$/', $before58, $m)) {
        $before58 = substr($before58, 0, -strlen($m[0]));
        $qris = $before58 . substr($qris, $pos);
        $pos = strlen($before58);
    }

    // Sisipkan Tag 54 baru sebelum Tag 58
    $qris = substr_replace($qris, $tag54, $pos, 0);

    // 5. Tambahkan kembali Tag CRC16 (Tag 63, panjang 04)
    $qrisWithCrcTag = $qris . "6304";
    $crc = calculateCRC16($qrisWithCrcTag);

    return $qrisWithCrcTag . $crc;
}