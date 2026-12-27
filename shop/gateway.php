<?php
declare(strict_types=1);

/**
 * gateway.php — QRIS statis dengan nominal unik untuk rekonsiliasi PayHook.
 * Disesuaikan dengan:
 * - logic.php baru : kirim nominal DASAR, ambil $qr['amount'] sebagai $chargeTotal
 * - store.php      : SQLite, getDbConnection(), orderPendingAmountExists()
 * - qris_helper.php: getStaticQris(), makeDynamicQris(), uniqueQrisAmount(), calculateCRC16()
 *
 * Alur yang benar:
 * logic -> createQris(orderId, $totalDasar)
 *   -> generateUniqueTotal($totalDasar) = 1x hitung unik + cek pending di DB
 *   -> makeDynamicQris(static, $totalUnik)
 * logic <- $qr['amount'] = $totalUnik, disimpan ke orders.total
 */

require_once __DIR__ . '/store.php';
require_once __DIR__ . '/qris_helper.php';

final class PayhookStaticGateway
{
    private string $qrisStaticString;
    private string $merchantName;

    public function __construct(string $qrisStaticString, string $merchantName = 'KWHotspot')
    {
        $this->qrisStaticString = trim($qrisStaticString);
        $this->merchantName = $merchantName;
    }

    /**
     * Hitung nominal unik 1x berdasarkan jenis transaksi ('voucher' | 'invoice' | 'other'),
     * dengan cek DB agar tidak bentrok dengan order pending lain.
     * Mengikuti pengaturan nilai unik di menu Payment Gateway.
     */
    public function generateUniqueTotal(int $baseAmount, string $kind = 'other'): int
    {
        $rule = function_exists('payUniqueRuleForKind')
            ? payUniqueRuleForKind($kind)
            : ['enabled' => true, 'mode' => 'add', 'min' => 1, 'max' => 999, 'floor' => 1000, 'kind' => $kind];

        if (empty($rule['enabled']) || ($rule['mode'] ?? 'none') === 'none') {
            return $baseAmount;
        }

        for ($attempt = 0; $attempt < 2000; $attempt++) {
            $total = uniqueQrisAmount($baseAmount, $kind);

            if (!orderPendingAmountExists($total)) {
                return $total;
            }
        }

        throw new RuntimeException(
            'Nominal unik sedang penuh. Silakan coba lagi dalam beberapa menit.'
        );
    }

    /**
     * Deteksi kategori transaksi dari prefix order_id bila caller tidak mengirim $kind.
     */
    private function resolveKind(string $orderId, string $kind): string
    {
        $k = strtolower(trim($kind));
        if ($k !== '' && $k !== 'auto') {
            return $k;
        }

        $oid = strtoupper(trim($orderId));
        if (str_starts_with($oid, 'BUY-')) {
            return 'voucher';
        }
        if (str_starts_with($oid, 'KWH-')) {
            return 'invoice';
        }
        return 'other';
    }

    public function createQris(
        string $orderId,
        int $baseAmount,
        string $name,
        int $ttl = 900,
        string $kind = 'auto'
    ): array {
        if ($this->qrisStaticString === '') {
            throw new RuntimeException('QRIS statis belum dikonfigurasi.');
        }

        if ($baseAmount < 1000) {
            throw new RuntimeException('Nominal dasar pembayaran tidak valid.');
        }

        $resolvedKind = $this->resolveKind($orderId, $kind);
        $rule         = function_exists('payUniqueRuleForKind')
            ? payUniqueRuleForKind($resolvedKind)
            : ['enabled' => true, 'mode' => 'add', 'kind' => $resolvedKind];

        // Sesuai logic.php baru: gateway yang hitung unik, 1x saja di sini.
        $total = $this->generateUniqueTotal($baseAmount, $resolvedKind);

        // Statis -> dinamis dengan nominal unik, dari qris_helper.php
        $dynamicQris = makeDynamicQris($this->qrisStaticString, $total);

        $qrImage = 'https://api.qrserver.com/v1/create-qr-code/?size=500x500&margin=10&data=' . urlencode($dynamicQris);

        $delta = $total - $baseAmount;
        $instr = $delta === 0
            ? 'Scan QRIS ini dan bayar tepat Rp ' . number_format($total, 0, ',', '.') . '.'
            : 'Scan QRIS ini dan bayar tepat Rp ' . number_format($total, 0, ',', '.') . ' agar terdeteksi otomatis.';

        return [
            'order_id'     => $orderId,
            'merchant'     => $this->merchantName,
            'base_amount'  => $baseAmount,
            'amount'       => $total,
            'unique_delta' => $delta,
            'unique_mode'  => (string) ($rule['mode'] ?? 'add'),
            'kind'         => $resolvedKind,
            'qr_string'    => $dynamicQris,
            'qr_image'     => $qrImage,
            'expired_at'   => date('c', time() + max(60, $ttl)),
            'instructions' => $instr,
        ];
    }

    /**
     * QRIS statis tidak mendukung query status real-time.
     * Status ditentukan oleh webhook atau fallback queue/router.
     */
    public function queryStatus(string $orderId): array
    {
        $order = orderFindById($orderId);

        if ($order === null) {
            return ['status' => 'unknown'];
        }

        return match ((string)($order['status'] ?? '')) {
            'paid' => [
                'status' => 'paid',
                'amount' => (int)($order['paid_amount'] ?: $order['total']),
            ],
            'failed', 'expired' => [
                'status' => 'failed',
            ],
            default => [
                'status' => 'pending',
            ],
        };
    }

    public function name(): string
    {
        return 'payhook-static';
    }
}

if (!function_exists('makeGateway')) {
    function makeGateway(): ?PayhookStaticGateway
    {
        if (defined('QRIS_AUTO_ENABLED') && !QRIS_AUTO_ENABLED) {
            return null;
        }

        // Tentukan nama merchant berdasarkan brand router aktif
        $merchant = 'KWHotspot';
        if (defined('HOTSPOT_DNS') && trim((string) HOTSPOT_DNS) !== '') {
            $merchant = str_replace('@', '', trim((string) HOTSPOT_DNS));
        } elseif (defined('ROUTER_NAME') && trim((string) ROUTER_NAME) !== '') {
            $merchant = trim((string) ROUTER_NAME);
        } elseif (defined('MERCHANT_NAME') && trim((string) MERCHANT_NAME) !== '') {
            $merchant = (string) MERCHANT_NAME;
        }

        // 0. Prioritas tertinggi: QRIS Kustom per-Router (Multi-Router / Multi-Admin)
        if (defined('ROUTER_QRIS_STATIC') && trim((string) ROUTER_QRIS_STATIC) !== '') {
            return new PayhookStaticGateway(
                trim((string) ROUTER_QRIS_STATIC),
                $merchant
            );
        }

        // 1. Utama: dari SQLite store.php via getStaticQris() di qris_helper.php
        // qris_helper.php harus sudah versi SQLite: getStaticQris(?PDO $pdo)
        // dan di dalamnya pakai getDbConnection() kalau $pdo null.
        if (function_exists('getStaticQris')) {
            try {
                $pdo = getDbConnection();
                $static = getStaticQris($pdo);

                return new PayhookStaticGateway(
                    $static,
                    $merchant
                );
            } catch (Throwable $e) {
                // Lanjut ke fallback
            }
        }

        // 2. Fallback: constant lama
        if (!defined('QRIS_STATIC_STRING') || trim((string)QRIS_STATIC_STRING) === '') {
            return null;
        }

        return new PayhookStaticGateway(
            (string)QRIS_STATIC_STRING,
            $merchant
        );
    }
}