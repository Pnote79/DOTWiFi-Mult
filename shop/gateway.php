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
     * Hitung nominal unik 1x, dengan cek DB biar tidak bentrok order pending lain.
     * Pakai aturan dari qris_helper.php:
     * - base <= 1000       : + 1-400
     * - base < 30000       : - 1-400, minimal 1000
     * - base >= 30000      : + 1-999
     * Lalu cek orderPendingAmountExists(), kalau bentrok ulangi.
     */
    public function generateUniqueTotal(int $baseAmount): int
    {
        for ($attempt = 0; $attempt < 2000; $attempt++) {
            // uniqueQrisAmount() dari qris_helper.php
            $total = uniqueQrisAmount($baseAmount);

            if (!orderPendingAmountExists($total)) {
                return $total;
            }
        }

        throw new RuntimeException(
            'Nominal unik sedang penuh. Silakan coba lagi dalam beberapa menit.'
        );
    }

    public function createQris(
        string $orderId,
        int $baseAmount,
        string $name,
        int $ttl = 900
    ): array {
        if ($this->qrisStaticString === '') {
            throw new RuntimeException('QRIS statis belum dikonfigurasi.');
        }

        if ($baseAmount < 1000) {
            throw new RuntimeException('Nominal dasar pembayaran tidak valid.');
        }

        // Sesuai logic.php baru: gateway yang hitung unik, 1x saja di sini.
        $total = $this->generateUniqueTotal($baseAmount);

        // Statis -> dinamis dengan nominal unik, dari qris_helper.php
        $dynamicQris = makeDynamicQris($this->qrisStaticString, $total);

        $qrImage = 'https://api.qrserver.com/v1/create-qr-code/?size=500x500&margin=10&data=' . urlencode($dynamicQris);

        return [
            'order_id' => $orderId,
            'merchant' => $this->merchantName,
            'base_amount' => $baseAmount,
            'amount' => $total,
            'qr_string' => $dynamicQris,
            'qr_image' => $qrImage,
            'expired_at' => date('c', time() + max(60, $ttl)),
            'instructions' =>
                'Scan QRIS ini dan bayar tepat Rp ' . number_format($total, 0, ',', '.') . ' agar terdeteksi otomatis.',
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