<?php
declare(strict_types=1);

/**
 * settle.php — Pemrosesan akhir setelah pembayaran dinyatakan LUNAS.
 *
 * Bergantung pada:
 * - store.php
 * - voucher.php
 * - logic.php/helper yang sudah dimuat oleh pemanggil
 */

require_once __DIR__ . '/store.php';
require_once __DIR__ . '/voucher.php';
require_once __DIR__ . '/telegram.php';

function settleResolveOrderRouter(array $order): ?array
{
    $rid  = (int) ($order['router_id'] ?? 0);
    $slug = trim((string) ($order['router_slug'] ?? ''));

    if ($rid <= 0 && $slug === '') {
        return null;
    }

    $routersFile = __DIR__ . '/../db/routers.php';
    if (is_file($routersFile)) {
        require_once $routersFile;
    }

    if ($rid > 0 && function_exists('routerFindById')) {
        $found = routerFindById($rid);
        if (is_array($found) && trim((string) ($found['host'] ?? '')) !== '') {
            return $found;
        }
    }

    if ($slug !== '' && function_exists('routerFindBySlug')) {
        $found = routerFindBySlug($slug);
        if (is_array($found) && trim((string) ($found['host'] ?? '')) !== '') {
            return $found;
        }
    }

    return null;
}

/**
 * Settlement dari gateway.
 *
 * Untuk order invoice/buy, proses voucher atau queue router lalu tandai order paid.
 */
function settlePaid(
    array $order,
    int $paidAmount,
    string $source = 'gateway'
): array {
    $orderId = trim((string) ($order['order_id'] ?? ''));

    if ($orderId === '') {
        return [
            'ok' => false,
            'message' => 'Order ID tidak valid.',
        ];
    }

    if (($order['status'] ?? '') === 'paid') {
        return [
            'ok' => true,
            'already_paid' => true,
            'voucher' => (string) ($order['voucher'] ?? ''),
            'message' => 'Order sudah lunas.',
        ];
    }

    if (($order['status'] ?? '') !== 'processing') {
        $claimed = orderClaimForSettlement($orderId);

        if ($claimed === null) {
            $fresh = orderFindById($orderId);

            if (($fresh['status'] ?? '') === 'paid') {
                return [
                    'ok' => true,
                    'already_paid' => true,
                    'voucher' => (string) ($fresh['voucher'] ?? ''),
                    'message' => 'Order sudah diproses.',
                ];
            }

            return [
                'ok' => false,
                'message' => 'Order tidak dapat diproses ulang.',
            ];
        }

        $order = $claimed;
    }

    $targetRouter = settleResolveOrderRouter($order);

    try {
        $runSettle = static function () use ($order, $orderId, $paidAmount, $source): array {
            $kind = strtolower((string) ($order['kind'] ?? 'invoice'));

            if ($kind === 'invoice') {
                $generatedVoucher = settleInvoice($order);
            } elseif ($kind === 'buy') {
                $generatedVoucher = settleBuy($order);
            } elseif ($kind === 'topup') {
                $generatedVoucher = settleSellerTopup($order, $paidAmount);
            } else {
                throw new RuntimeException(
                    'Jenis order tidak dikenal: ' . $kind
                );
            }

            orderUpdate($orderId, [
                'status' => 'paid',
                'paid_amount' => $paidAmount,
                'paid_at' => date('Y-m-d H:i:s'),
                'voucher' => $generatedVoucher,
                'settle_source' => $source,
                'error' => '',
            ]);

            shopNotifyOrderPaid($order, $generatedVoucher, $paidAmount, $source);

            return [
                'ok' => true,
                'order_id' => $orderId,
                'voucher' => $generatedVoucher,
                'message' => 'Settlement berhasil.',
            ];
        };

        return function_exists('routerRunWith')
            ? routerRunWith($targetRouter, $runSettle)
            : $runSettle();
    } catch (Throwable $e) {
        error_log(
            'settle failed [' . $orderId . ']: ' . $e->getMessage()
        );

        orderReleaseClaim($orderId, $e->getMessage());
        if (function_exists('routerRunWith')) {
            routerRunWith($targetRouter, static function () use ($order, $e): void {
                shopNotifyOrderFailed($order, $e->getMessage());
            });
        } else {
            shopNotifyOrderFailed($order, $e->getMessage());
        }

        return [
            'ok' => false,
            'order_id' => $orderId,
            'message' => 'Gagal memproses settlement.',
            'error' => $e->getMessage(),
        ];
    }
}

/**
 * Menandai order invoice lunas saat queue RouterOS sudah dilunasi admin.
 *
 * Tidak membuat voucher baru dan tidak memodifikasi queue.
 */
function markPaidFromQueue(
    array $order,
    string $voucher,
    int $paidAmount
): array {
    $orderId = trim((string) ($order['order_id'] ?? ''));

    if ($orderId === '') {
        return [
            'ok' => false,
            'message' => 'Order ID tidak valid.',
        ];
    }

    $fresh = orderFindById($orderId);

    if ($fresh !== null && ($fresh['status'] ?? '') === 'paid') {
        return [
            'ok' => true,
            'already_paid' => true,
            'voucher' => (string) ($fresh['voucher'] ?? $voucher),
            'message' => 'Order sudah lunas.',
        ];
    }

    $voucher = trim($voucher);

    if ($voucher === '') {
        return [
            'ok' => false,
            'message' => 'Voucher belum tersedia di queue.',
        ];
    }

    orderUpdate($orderId, [
        'status' => 'paid',
        'paid_amount' => $paidAmount,
        'paid_at' => date('Y-m-d H:i:s'),
        'voucher' => $voucher,
        'settle_source' => 'router-manual',
        'error' => '',
    ]);

    shopNotifyOrderPaid($order, $voucher, $paidAmount, 'router-manual');

    return [
        'ok' => true,
        'order_id' => $orderId,
        'voucher' => $voucher,
        'message' => 'Order ditandai lunas dari queue.',
    ];
}

/**
 * Settlement order invoice/tagihan member.
 */
function settleInvoice(array $order): string
{
    $queueId = trim((string) ($order['queue_id'] ?? ''));

    if ($queueId === '') {
        throw new RuntimeException(
            'Order invoice tidak memiliki queue_id.'
        );
    }

    $voucher = generateMemberVoucher($order);
    $extendSeconds = invoiceExtensionSeconds(
        (string) ($order['price'] ?? '')
    );

    withRouterLock(
        fn() => markPaidInRouterQueue(
            $queueId,
            $voucher,
            $extendSeconds
        )
    );

    return $voucher;
}

function settleBuy(array $order): string
{
    $jenis = strtolower((string) ($order['jenis'] ?? 'hotspot'));

    if ($jenis === 'member') {
        return settleBuyMember($order);
    }

    if ($jenis === 'hotspot') {
        return settleBuyHotspot($order);
    }

    if ($jenis === 'extend') {
        return settleExtendHotspot($order);
    }

    throw new RuntimeException(
        'Jenis pembelian tidak valid: ' . $jenis
    );
}

function settleExtendHotspot(array $order): string
{
    $code    = trim((string) ($order['client_id'] ?? ''));
    $paketId = (int) ($order['paket_id'] ?? 0);

    if ($code === '') {
        throw new RuntimeException('Kode voucher pelanggan tidak valid.');
    }

    if ($paketId <= 0) {
        throw new RuntimeException('Paket perpanjangan tidak valid.');
    }

    $paket = getPaketById($paketId);
    if ($paket === null) {
        throw new RuntimeException('Paket tidak ditemukan di database.');
    }

    $extendSeconds = function_exists('paketDurationSeconds')
        ? paketDurationSeconds($paket)
        : 86400;

    $helperFile = __DIR__ . '/../Pelanggan/helpers.php';
    if (is_file($helperFile)) {
        require_once $helperFile;
        $extendSeconds = pelangganValidityToSeconds((string) ($paket['validity'] ?? ''));
        withRouterLock(static function () use ($code, $extendSeconds): void {
            pelangganExtendUserComment($code, $extendSeconds);
        });
        return $code;
    }

    withRouterLock(static function () use ($code, $extendSeconds): void {
        $rows = api('/ip/hotspot/user/print', ['?name=' . $code]);
        $user = null;
        foreach ($rows as $row) {
            if (trim((string) ($row['name'] ?? '')) === $code) {
                $user = $row;
                break;
            }
        }
        if ($user === null) {
            throw new RuntimeException('User hotspot tidak ditemukan: ' . $code);
        }
        $comment  = trim((string) ($user['comment'] ?? ''));
        $isUnused = preg_match('/^vc(\b|[-_\s|])/i', $comment) === 1;
        $oldTs    = !$isUnused ? strtotime($comment) : false;
        $baseTs   = ($oldTs !== false && $oldTs > time()) ? $oldTs : time();
        $newDue   = date('Y-m-d H:i', $baseTs + max(60, $extendSeconds));

        api('/ip/hotspot/user/set', [
            '=.id=' . (string) $user['.id'],
            '=comment=' . $newDue,
        ]);
    });

    return $code;
}

function settleBuyHotspot(array $order): string
{
    $paketId = (int) ($order['paket_id'] ?? 0);
    $name = trim((string) ($order['client_name'] ?? ''));
    $wa = (string) ($order['nowa'] ?? '');

    if ($paketId <= 0) {
        throw new RuntimeException('Paket pembelian tidak valid.');
    }

    return withRouterLock(
        fn() => createHotspotVoucherInRouter($paketId, $name, $wa)
    );
}

function settleBuyMember(array $order): string
{
    $paketId = (int) ($order['paket_id'] ?? 0);
    $name = trim((string) ($order['client_name'] ?? ''));
    $wa = normalizeWa((string) ($order['nowa'] ?? ''));

    if ($paketId <= 0 || $name === '' || strlen($wa) < 8) {
        throw new RuntimeException(
            'Data member baru tidak lengkap.'
        );
    }

    $paket = getPaketById($paketId);

    if (
        $paket === null
        || strtolower((string) ($paket['type'] ?? '')) !== 'member'
    ) {
        throw new RuntimeException('Paket member tidak ditemukan.');
    }

    $existing = findMemberInQueues($wa);

    if ($existing !== null && !empty($existing['found'])) {
        $queueId = trim((string) ($existing['queue_id'] ?? ''));

        if ($queueId === '') {
            throw new RuntimeException(
                'Queue member ditemukan tanpa queue_id.'
            );
        }

        $voucher = generateMemberVoucher($order);
        $extendSeconds = paketDurationSeconds($paket);

        withRouterLock(
            fn() => markPaidInRouterQueue(
                $queueId,
                $voucher,
                $extendSeconds
            )
        );

        return $voucher;
    }

    return createNewMemberQueue($order, $paket);
}

function createNewMemberQueue(array $order, array $paket): string
{
    $name = trim((string) ($order['client_name'] ?? ''));
    $wa = normalizeWa((string) ($order['nowa'] ?? ''));

    if ($name === '' || strlen($wa) < 8) {
        throw new RuntimeException('Data member baru tidak lengkap.');
    }

    $voucher = generateMemberVoucher($order);

    $amountThousands = max(
        1,
        (int) round(((float) ($paket['amount'] ?? 0)) / 1000)
    );

    $due = date(
        'Y-m-d H:i',
        time() + paketDurationSeconds($paket)
    );

    $comment = implode(' | ', [
        (string) $amountThousands,
        (string) $amountThousands,
        $due,
        'l',
        $voucher,
        $wa,
    ]);

    $allocatedIp = allocateClientIp();

    if ($allocatedIp === '') {
        throw new RuntimeException(
            'Alokasi IP member belum dikonfigurasi.'
        );
    }

    $brandSlug = function_exists('routerContextVal')
        ? (preg_replace('/[^a-z0-9_-]+/i', '', routerContextVal('slug', 'kwhotspot')) ?: 'kwhotspot')
        : 'kwhotspot';
    $queueParent = function_exists('routerContextVal')
        ? routerContextVal('queue_parent', (string) (defined('QUEUE_PARENT') ? QUEUE_PARENT : ''))
        : (string) (defined('QUEUE_PARENT') ? QUEUE_PARENT : '');
    $queueName = cleanQueueName($name) . '@' . strtolower($brandSlug);

    withRouterLock(function () use (
        $queueName,
        $allocatedIp,
        $queueParent,
        $comment
    ): void {
        api('/queue/simple/add', [
            '=name=' . $queueName,
            '=target=' . $allocatedIp . '/32',
            '=parent=' . $queueParent,
            '=comment=' . $comment,
        ]);
    });

    return $voucher;
}

/**
 * Harga comment queue dalam satuan ribuan.
 */
function memberQueuePrice(array $order, array $paket): string
{
    $amount = $order['price'] ?? $paket['amount'] ?? 0;

    if (!is_numeric($amount)) {
        throw new RuntimeException('Harga paket member tidak valid.');
    }

    return (string) max(
        1,
        (int) round(((float) $amount) / 1000)
    );
}

/**
 * Durasi tambahan invoice.
 */
function invoiceExtensionSeconds(string $paketRaw): int
{
    $key = (string) (int) preg_replace('/\D+/', '', $paketRaw);

    return match ($key) {
        '50', '75', '100', '150', '200' => 30 * 86400,
        default => 30 * 86400,
    };
}

/**
 * Mengubah masa aktif paket menjadi detik.
 */
function paketDurationSeconds(array $paket): int
{
    $validity = strtolower(
        trim((string) ($paket['validity'] ?? $paket['masa_aktif'] ?? ''))
    );

    if (preg_match('/(\d+)\s*(hari|day|d)\b/', $validity, $m)) {
        return max(1, (int) $m[1]) * 86400;
    }

    if (preg_match('/(\d+)\s*(bulan|month|months)\b/', $validity, $m)) {
        return max(1, (int) $m[1]) * 30 * 86400;
    }

    return 30 * 86400;
}

/**
 * Alokasikan IP baru untuk member.
 *
 * Implementasi ini perlu disesuaikan dengan pool IP jaringan Anda.
 * Sengaja mengembalikan string kosong agar tidak memilih IP secara
 * sembarang dan berisiko bentrok.
 */
function allocateClientIp(): string
{
    return '';
}

function settleSellerTopup(array $order, int $paidAmount): string
{
    $orderId  = trim((string) ($order['order_id'] ?? ''));
    $clientId = (int) preg_replace('/\D+/', '', (string) ($order['client_id'] ?? ''));
    $uname    = trim((string) ($order['client_name'] ?? ''));
    $baseAmt  = (int) preg_replace('/\D+/', '', (string) ($order['price'] ?? ''));
    $credit   = $baseAmt >= 1000 ? $baseAmt : ($paidAmount > 0 ? $paidAmount : (int) ($order['total'] ?? 0));

    if ($credit < 1000) {
        throw new RuntimeException('Nominal top up seller tidak valid.');
    }

    if (function_exists('db')) {
        $appPdo = db();
    } else {
        $dbPath = __DIR__ . '/../storage/app.sqlite';
        $appPdo = new PDO('sqlite:' . $dbPath);
        $appPdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $appPdo->exec('PRAGMA busy_timeout = 5000');
        $appPdo->exec('PRAGMA journal_mode = WAL');
    }

    $appPdo->exec("
        CREATE TABLE IF NOT EXISTS topup_logs (
            id            INTEGER PRIMARY KEY AUTOINCREMENT,
            user_id       INTEGER NOT NULL,
            seller_name   TEXT NOT NULL DEFAULT '',
            amount        INTEGER NOT NULL DEFAULT 0,
            balance_after INTEGER NOT NULL DEFAULT 0,
            message       TEXT NOT NULL DEFAULT '',
            is_read       INTEGER NOT NULL DEFAULT 0,
            created_at    DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
        )
    ");

    $appPdo->exec('BEGIN IMMEDIATE');
    try {
        $user = null;
        if ($clientId > 0) {
            $st = $appPdo->prepare('SELECT id, username, balance FROM users WHERE id = :id LIMIT 1');
            $st->execute([':id' => $clientId]);
            $user = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if ($user === null && $uname !== '') {
            $st = $appPdo->prepare('SELECT id, username, balance FROM users WHERE LOWER(username) = LOWER(:u) LIMIT 1');
            $st->execute([':u' => $uname]);
            $user = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        }
        if ($user === null) {
            throw new RuntimeException('Akun seller tidak ditemukan untuk top up: ' . ($uname ?: (string) $clientId));
        }

        $uid        = (int) $user['id'];
        $sellerName = (string) $user['username'];

        // Cegah kredit ganda bila order_id sudah pernah dicatat di topup_logs
        if ($orderId !== '') {
            $stDup = $appPdo->prepare('SELECT id FROM topup_logs WHERE user_id = :uid AND message LIKE :tag LIMIT 1');
            $stDup->execute([':uid' => $uid, ':tag' => '%' . $orderId . '%']);
            if ($stDup->fetchColumn()) {
                $appPdo->exec('COMMIT');
                return 'SALDO+' . number_format($credit, 0, ',', '.');
            }
        }

        $newBal = (int) $user['balance'] + $credit;
        $appPdo->prepare('UPDATE users SET balance = :b WHERE id = :id')
            ->execute([':b' => $newBal, ':id' => $uid]);

        $msg = sprintf(
            'Top Up QRIS Otomatis (%s · Bayar Rp %s)',
            $orderId !== '' ? $orderId : 'QRIS',
            number_format($paidAmount > 0 ? $paidAmount : (int) ($order['total'] ?? $credit), 0, ',', '.')
        );
        $appPdo->prepare(
            'INSERT INTO topup_logs (user_id, seller_name, amount, balance_after, message, is_read, created_at)
             VALUES (:uid, :sname, :amt, :baft, :msg, 0, :cat)'
        )->execute([
            ':uid'   => $uid,
            ':sname' => $sellerName,
            ':amt'   => $credit,
            ':baft'  => $newBal,
            ':msg'   => $msg,
            ':cat'   => date('Y-m-d H:i:s'),
        ]);

        $appPdo->exec('COMMIT');
        return 'SALDO+' . number_format($credit, 0, ',', '.');
    } catch (Throwable $e) {
        if ($appPdo->inTransaction()) {
            $appPdo->exec('ROLLBACK');
        }
        throw $e;
    }
}
