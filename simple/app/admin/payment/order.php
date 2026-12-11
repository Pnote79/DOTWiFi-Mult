<?php
/**
 * ==========================================================================
 * order.php — Dashboard Order & Transaksi Pembayaran (SQLite order.sqlite)
 * Path    : simple/app/admin/payment/order.php
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';
require_once __DIR__ . '/../../../../db/db.php';

session_ensure();

if (($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ' . URL_LOGIN);
    exit;
}

function payEsc(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function normalizeOrderStatus(string $status): string
{
    $s = strtolower(trim($status));
    if (in_array($s, ['paid', 'ok', 'settlement', 'capture'], true)) {
        return 'paid';
    }
    if (in_array($s, ['expired', 'expire', 'cancel', 'cancelled', 'failed', 'deny'], true)) {
        return 'expired';
    }
    return $s !== '' ? $s : 'pending';
}

function extractOrderWa(string $nowa, string $orderId): string
{
    $digits = preg_replace('/\D+/', '', trim($nowa)) ?? '';
    if ($digits !== '') {
        return $digits;
    }
    if (preg_match('/^BUY-(\d+)-/', $orderId, $m)) {
        return $m[1];
    }
    return '';
}

function makeOrderWaHref(string $phone, string $orderId, int $total, string $voucher): string
{
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if (strlen($digits) < 8) {
        return '';
    }
    if (str_starts_with($digits, '0')) {
        $digits = '62' . substr($digits, 1);
    } elseif (!str_starts_with($digits, '62')) {
        $digits = '62' . $digits;
    }
    $msg = "Halo, terkait pesanan Wi-Fi Anda:\n"
         . "Order ID: {$orderId}\n"
         . "Nominal: Rp " . number_format($total, 0, ',', '.') . "\n"
         . ($voucher !== '' ? "Kode Voucher: {$voucher}\n" : '')
         . "Terima kasih.";
    return 'https://wa.me/' . $digits . '?text=' . rawurlencode($msg);
}

if (empty($_SESSION['csrf_orders'])) {
    $_SESSION['csrf_orders'] = bin2hex(random_bytes(32));
}
$csrfToken = (string) $_SESSION['csrf_orders'];

$message = '';
$error   = '';

$counts = ['all' => 0, 'paid' => 0, 'pending' => 0, 'expired' => 0];
$sums   = ['paid' => 0, 'pending' => 0, 'today_paid' => 0, 'today_count' => 0];
$orders = [];

$selectedStatus = strtolower(trim((string) ($_GET['status'] ?? 'all')));
if (!in_array($selectedStatus, ['all', 'paid', 'pending', 'expired'], true)) {
    $selectedStatus = 'all';
}

$searchDate  = trim((string) ($_GET['date'] ?? ''));
$searchQuery = trim((string) ($_GET['q'] ?? ($_GET['wa'] ?? '')));
$limit       = (int) ($_GET['limit'] ?? 30);
if (!in_array($limit, [10, 30, 50, 100], true)) {
    $limit = 30;
}

if ($searchDate !== '') {
    $dateObj = DateTime::createFromFormat('Y-m-d', $searchDate);
    if (!$dateObj || $dateObj->format('Y-m-d') !== $searchDate) {
        $error      = 'Format tanggal tidak valid.';
        $searchDate = '';
    }
}

try {
    $pdo = ordersDb();

    // Deteksi & migrasi kolom router_id agar order terisolasi per router/admin
    $cols = [];
    foreach ($pdo->query('PRAGMA table_info(orders)')->fetchAll(PDO::FETCH_ASSOC) as $ci) {
        $cols[(string) $ci['name']] = true;
    }
    if (!isset($cols['router_id'])) {
        try {
            $pdo->exec('ALTER TABLE orders ADD COLUMN router_id INTEGER NOT NULL DEFAULT 0');
            $cols['router_id'] = true;
        } catch (Throwable) {
            // abaikan
        }
    }

    // Otomatis pindahkan order pending yang > 15 menit tidak dibayar ke status EXPIRED
    try {
        require_once dirname(__DIR__, 4) . '/shop/store.php';
        if (function_exists('orderSweepExpired')) {
            orderSweepExpired(900);
        }
    } catch (Throwable $e) {
        error_log('[admin/order] auto-expire sweep error: ' . $e->getMessage());
    }
    $activeRouterId = defined('ROUTER_ID') && (int) ROUTER_ID > 0
        ? (int) ROUTER_ID
        : (int) ($_SESSION['active_router_id'] ?? $_SESSION['assigned_router_id'] ?? 1);
    if ($activeRouterId <= 0) {
        $activeRouterId = 1;
    }
    if (isset($cols['router_id'])) {
        try {
            $firstRid = (int) (db()->query('SELECT id FROM mikrotik_devices ORDER BY is_active DESC, id ASC LIMIT 1')->fetchColumn() ?: 1);
            if ($firstRid <= 0) {
                $firstRid = 1;
            }
            $pdo->prepare('UPDATE orders SET router_id = :rid WHERE router_id IS NULL OR router_id <= 0')
                ->execute([':rid' => $firstRid]);
        } catch (Throwable) {
            // abaikan
        }
    }

    // Otomatis pindahkan order pending yang > 15 menit tidak dibayar ke status EXPIRED
    try {
        require_once dirname(__DIR__, 4) . '/shop/store.php';
        if (function_exists('orderSweepExpired')) {
            orderSweepExpired(900);
        }
    } catch (Throwable $e) {
        error_log('[admin/order] auto-expire sweep error: ' . $e->getMessage());
    }

    /* ---------- AKSI POST: TANDAI PAID / EXPIRED ---------- */
    if ($_SERVER['REQUEST_METHOD'] === 'POST') {
        $csrf    = (string) ($_POST['csrf'] ?? '');
        $action  = trim((string) ($_POST['action'] ?? 'mark_paid'));
        $orderId = trim((string) ($_POST['order_id'] ?? ''));

        if (!hash_equals($csrfToken, $csrf)) {
            throw new RuntimeException('Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.');
        }
        if ($orderId === '') {
            throw new RuntimeException('ID order tidak valid.');
        }

        if ($action === 'mark_paid') {
            $stChk = $pdo->prepare("SELECT * FROM orders WHERE order_id = :id AND router_id = :rid AND LOWER(status) = 'pending' LIMIT 1");
            $stChk->execute([':id' => $orderId, ':rid' => $activeRouterId]);
            $pendingRow = $stChk->fetch(PDO::FETCH_ASSOC) ?: null;

            if ($pendingRow !== null && strtolower((string) ($pendingRow['kind'] ?? '')) === 'topup') {
                require_once dirname(__DIR__, 4) . '/shop/settle.php';
                $resSettle = settlePaid($pendingRow, (int) ($pendingRow['total'] ?? 0), 'admin_manual');
                if (!empty($resSettle['ok'])) {
                    $message = "Top Up Seller {$orderId} berhasil ditandai PAID & saldo seller otomatis ditambahkan.";
                } else {
                    throw new RuntimeException((string) ($resSettle['error'] ?? $resSettle['message'] ?? 'Gagal memproses top up seller.'));
                }
            } else {
                $sets = ["status = 'paid'"];
                if (isset($cols['paid_at'])) {
                    $sets[] = "paid_at = datetime('now', '+7 hours')";
                }
                if (isset($cols['paid_amount'])) {
                    $sets[] = 'paid_amount = CASE WHEN paid_amount > 0 THEN paid_amount ELSE total END';
                }
                if (isset($cols['settle_source'])) {
                    $sets[] = "settle_source = 'admin_manual'";
                }
                if (isset($cols['updated_at'])) {
                    $sets[] = "updated_at = datetime('now', '+7 hours')";
                }

                $st = $pdo->prepare(
                    'UPDATE orders SET ' . implode(', ', $sets) . " WHERE order_id = :id AND router_id = :rid AND LOWER(status) = 'pending'"
                );
                $st->execute([':id' => $orderId, ':rid' => $activeRouterId]);
                if ($st->rowCount() > 0) {
                    $tgFile = dirname(__DIR__, 4) . '/shop/telegram.php';
                    if (is_file($tgFile) && isset($cols['tg_pending_msgs'])) {
                        try {
                            require_once $tgFile;
                            $stMsg = $pdo->prepare('SELECT tg_pending_msgs FROM orders WHERE order_id = :id LIMIT 1');
                            $stMsg->execute([':id' => $orderId]);
                            $rawTg = trim((string) ($stMsg->fetchColumn() ?: ''));
                            if ($rawTg !== '') {
                                shopTgDeletePendingOrderMessages([
                                    'order_id'        => $orderId,
                                    'tg_pending_msgs' => $rawTg,
                                ]);
                                $pdo->prepare("UPDATE orders SET tg_pending_msgs = '' WHERE order_id = :id")
                                    ->execute([':id' => $orderId]);
                            }
                        } catch (Throwable $e) {
                            error_log('[admin/order] delete pending tg msg error: ' . $e->getMessage());
                        }
                    }
                    $message = "Order {$orderId} berhasil ditandai PAID.";
                } else {
                    $message = "Order {$orderId} tidak ditemukan atau bukan berstatus pending.";
                }
            }
        } elseif ($action === 'mark_expired') {
            $sets = ["status = 'expired'"];
            if (isset($cols['updated_at'])) {
                $sets[] = "updated_at = datetime('now', '+7 hours')";
            }
            $st = $pdo->prepare(
                'UPDATE orders SET ' . implode(', ', $sets) . " WHERE order_id = :id AND router_id = :rid AND LOWER(status) = 'pending'"
            );
            $st->execute([':id' => $orderId, ':rid' => $activeRouterId]);
            if ($st->rowCount() > 0 && isset($cols['tg_pending_msgs'])) {
                try {
                    require_once dirname(__DIR__, 4) . '/shop/telegram.php';
                    $stMsg = $pdo->prepare('SELECT tg_pending_msgs FROM orders WHERE order_id = :id LIMIT 1');
                    $stMsg->execute([':id' => $orderId]);
                    $rawTg = trim((string) ($stMsg->fetchColumn() ?: ''));
                    if ($rawTg !== '') {
                        shopTgDeletePendingOrderMessages(['order_id' => $orderId, 'tg_pending_msgs' => $rawTg]);
                        $pdo->prepare("UPDATE orders SET tg_pending_msgs = '' WHERE order_id = :id")->execute([':id' => $orderId]);
                    }
                } catch (Throwable) {
                }
            }
            $message = $st->rowCount() > 0
                ? "Order {$orderId} ditandai EXPIRED."
                : "Order {$orderId} tidak dapat diubah.";
        }
    }

    /* ---------- RINGKASAN STATUS & OMSET ---------- */
    $amtExpr = isset($cols['paid_amount'])
        ? 'CASE WHEN paid_amount > 0 THEN paid_amount ELSE total END'
        : 'total';

    $stSum = $pdo->prepare(
        "SELECT LOWER(status) AS st, COUNT(*) AS cnt, COALESCE(SUM({$amtExpr}), 0) AS amt
         FROM orders
         WHERE router_id = :rid
         GROUP BY LOWER(status)"
    );
    $stSum->execute([':rid' => $activeRouterId]);
    $summaryRows = $stSum->fetchAll(PDO::FETCH_ASSOC);

    foreach ($summaryRows as $sr) {
        $st  = normalizeOrderStatus((string) ($sr['st'] ?? ''));
        $cnt = (int) ($sr['cnt'] ?? 0);
        $amt = (int) ($sr['amt'] ?? 0);
        $counts['all'] += $cnt;
        if (isset($counts[$st])) {
            $counts[$st] += $cnt;
        }
        if ($st === 'paid') {
            $sums['paid'] += $amt;
        } elseif ($st === 'pending') {
            $sums['pending'] += $amt;
        }
    }

    // Omset hari ini
    $dateCol = isset($cols['paid_at']) ? 'COALESCE(paid_at, created_at)' : 'created_at';
    $stToday = $pdo->prepare(
        "SELECT COUNT(*) AS cnt, COALESCE(SUM({$amtExpr}), 0) AS amt
         FROM orders
         WHERE router_id = :rid
           AND LOWER(status) IN ('paid', 'ok', 'settlement', 'capture')
           AND {$dateCol} LIKE :today"
    );
    $stToday->execute([':rid' => $activeRouterId, ':today' => date('Y-m-d') . '%']);
    if ($tRow = $stToday->fetch(PDO::FETCH_ASSOC)) {
        $sums['today_count'] = (int) ($tRow['cnt'] ?? 0);
        $sums['today_paid']  = (int) ($tRow['amt'] ?? 0);
    }

    /* ---------- QUERY DAFTAR ORDER ---------- */
    $where  = ['router_id = :rid'];
    $params = [':rid' => $activeRouterId];

    if ($searchDate !== '') {
        $where[] = 'DATE(created_at) = :sdate';
        $params[':sdate'] = $searchDate;
    }

    if ($searchQuery !== '') {
        $likeParts = ['order_id LIKE :sq'];
        if (isset($cols['nowa']))        $likeParts[] = 'nowa LIKE :sq';
        if (isset($cols['client_name'])) $likeParts[] = 'client_name LIKE :sq';
        if (isset($cols['voucher']))     $likeParts[] = 'voucher LIKE :sq';
        $where[]        = '(' . implode(' OR ', $likeParts) . ')';
        $params[':sq']  = '%' . $searchQuery . '%';
    }

    if ($selectedStatus === 'paid') {
        $where[] = "LOWER(status) IN ('paid', 'ok', 'settlement', 'capture')";
    } elseif ($selectedStatus === 'expired') {
        $where[] = "LOWER(status) IN ('expired', 'expire', 'cancel', 'cancelled', 'failed', 'deny')";
    } elseif ($selectedStatus === 'pending') {
        $where[] = "LOWER(status) = 'pending'";
    }

    $selectFields = ['order_id', 'status', 'total', 'created_at'];
    foreach (['kind', 'client_name', 'nowa', 'paid_amount', 'gateway', 'voucher', 'paid_at', 'expires_at', 'settle_source', 'error', 'jenis'] as $optCol) {
        if (isset($cols[$optCol])) {
            $selectFields[] = $optCol;
        }
    }

    $whereSql = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $sql      = 'SELECT ' . implode(', ', $selectFields)
              . " FROM orders {$whereSql} ORDER BY created_at DESC LIMIT {$limit}";

    $stList = $pdo->prepare($sql);
    $stList->execute($params);
    $orders = $stList->fetchAll(PDO::FETCH_ASSOC);
} catch (Throwable $ex) {
    error_log('Admin order page error: ' . $ex->getMessage());
    $error = $error !== '' ? ($error . ' ' . $ex->getMessage()) : $ex->getMessage();
}

$pageTitle = 'Daftar Order & Pembayaran';
$bodyClass = 'light';

$pageCss = 'css/payment-order.css';
require_once __DIR__ . '/../../../partials/layout.php';
?>

<header class="py-topbar">
    <h1>🧾 Daftar Order &amp; QRIS</h1>
    <div class="py-nav">
        <a href="<?= payEsc(URL_ORDER) ?>" class="py-pill active">🧾 Order</a>
        <a href="<?= payEsc(URL_GATEWAY) ?>" class="py-pill">💳 Payment Gateway</a>
        <a href="<?= payEsc(URL_QRIS_TOOL) ?>" class="py-pill">📷 QRIS Converter</a>
        <button type="button" class="py-pill" onclick="location.reload()">🔄 Refresh</button>
        <button type="button" class="py-pill" id="btn-theme" onclick="togglePayTheme()">🌙 Gelap</button>
    </div>
</header>

<div class="py-wrap">
    <?php if ($message !== ''): ?>
        <div class="py-alert success" role="alert">✅ <?= payEsc($message) ?></div>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <div class="py-alert error" role="alert">⚠️ <?= payEsc($error) ?></div>
    <?php endif; ?>

    <!-- 4 KARTU RINGKASAN -->
    <section class="kpi-grid">
        <a class="kpi-card c-omset" href="?status=paid&amp;limit=<?= $limit ?>">
            <div class="kpi-lbl">Total Omset Paid</div>
            <div class="kpi-val">Rp <?= number_format($sums['paid'], 0, ',', '.') ?></div>
            <div class="kpi-sub">Hari ini: Rp <?= number_format($sums['today_paid'], 0, ',', '.') ?> (<?= $sums['today_count'] ?>)</div>
        </a>

        <a class="kpi-card c-paid" href="?status=paid&amp;limit=<?= $limit ?>">
            <div class="kpi-lbl">Order Paid</div>
            <div class="kpi-val"><?= $counts['paid'] ?></div>
            <div class="kpi-sub">Dari total <?= $counts['all'] ?> transaksi</div>
        </a>

        <a class="kpi-card c-pend" href="?status=pending&amp;limit=<?= $limit ?>">
            <div class="kpi-lbl">Menunggu (Pending)</div>
            <div class="kpi-val"><?= $counts['pending'] ?></div>
            <div class="kpi-sub">Senilai Rp <?= number_format($sums['pending'], 0, ',', '.') ?></div>
        </a>

        <a class="kpi-card c-exp" href="?status=expired&amp;limit=<?= $limit ?>">
            <div class="kpi-lbl">Expired / Batal</div>
            <div class="kpi-val"><?= $counts['expired'] ?></div>
            <div class="kpi-sub">Klik untuk melihat daftar</div>
        </a>
    </section>

    <!-- PANEL DAFTAR TRANSAKSI -->
    <section class="py-panel">
        <div class="py-toolbar">
            <form method="get" class="filter-form">
                <input type="hidden" name="status" value="<?= payEsc($selectedStatus) ?>">
                <input type="search" name="q" class="py-input" value="<?= payEsc($searchQuery) ?>"
                       placeholder="🔍 Cari Order ID, No. WA, nama, atau kode voucher...">
                <input type="date" name="date" class="py-input" value="<?= payEsc($searchDate) ?>" aria-label="Tanggal">
                <select name="limit" class="py-select" onchange="this.form.submit()" aria-label="Jumlah baris">
                    <?php foreach ([10, 30, 50, 100] as $lim): ?>
                        <option value="<?= $lim ?>" <?= $limit === $lim ? 'selected' : '' ?>><?= $lim ?> baris</option>
                    <?php endforeach; ?>
                </select>
                <button type="submit" class="btn-go">Cari</button>
                <?php if ($searchQuery !== '' || $searchDate !== ''): ?>
                    <a class="py-pill" href="?status=<?= payEsc($selectedStatus) ?>&amp;limit=<?= $limit ?>">Reset</a>
                <?php endif; ?>
            </form>

            <div class="py-nav">
                <a class="py-pill <?= $selectedStatus === 'all' ? 'active' : '' ?>" href="?status=all&amp;limit=<?= $limit ?>">Semua</a>
                <a class="py-pill <?= $selectedStatus === 'paid' ? 'active' : '' ?>" href="?status=paid&amp;limit=<?= $limit ?>">Paid</a>
                <a class="py-pill <?= $selectedStatus === 'pending' ? 'active' : '' ?>" href="?status=pending&amp;limit=<?= $limit ?>">Pending</a>
                <a class="py-pill <?= $selectedStatus === 'expired' ? 'active' : '' ?>" href="?status=expired&amp;limit=<?= $limit ?>">Expired</a>
            </div>
        </div>

        <div class="py-table-wrap">
            <table class="py-table">
                <thead>
                    <tr>
                        <th>Order &amp; Info</th>
                        <th>WhatsApp</th>
                        <th>Status</th>
                        <th>Nominal &amp; Voucher</th>
                        <th>Waktu</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$orders): ?>
                        <tr><td colspan="6" class="empty-cell">Tidak ada data transaksi yang sesuai filter.</td></tr>
                    <?php else: ?>
                        <?php foreach ($orders as $order):
                            $oid        = (string) ($order['order_id'] ?? '');
                            $rawStatus  = (string) ($order['status'] ?? 'pending');
                            $normStatus = normalizeOrderStatus($rawStatus);
                            $total      = (int) ($order['total'] ?? 0);
                            $paidAmt    = (int) ($order['paid_amount'] ?? 0);
                            $showAmt    = $paidAmt > 0 ? $paidAmt : $total;
                            $waNum      = extractOrderWa((string) ($order['nowa'] ?? ''), $oid);
                            $voucher    = trim((string) ($order['voucher'] ?? ''));
                            $clientName = trim((string) ($order['client_name'] ?? ''));
                            $gateway    = trim((string) ($order['gateway'] ?? ''));
                            $kind       = trim((string) ($order['kind'] ?? ''));
                            $waHref     = makeOrderWaHref($waNum, $oid, $showAmt, $voucher);

                            $detailPayload = [
                                'order_id'      => $oid,
                                'status'        => strtoupper($normStatus),
                                'total'         => 'Rp ' . number_format($showAmt, 0, ',', '.'),
                                'wa'            => $waNum ?: '-',
                                'client'        => $clientName ?: '-',
                                'kind'          => ($kind ?: 'order') . (!empty($order['jenis']) ? ' / ' . $order['jenis'] : ''),
                                'gateway'       => $gateway ?: '-',
                                'voucher'       => $voucher ?: '-',
                                'created_at'    => (string) ($order['created_at'] ?? '-'),
                                'paid_at'       => (string) ($order['paid_at'] ?? '-'),
                                'settle_source' => (string) ($order['settle_source'] ?? '-'),
                                'error'         => (string) ($order['error'] ?? ''),
                            ];
                        ?>
                            <tr>
                                <td>
                                    <span class="ord-id"><?= payEsc($oid) ?></span>
                                    <span class="u-meta">
                                        <?= $clientName !== '' ? payEsc($clientName) . ' · ' : '' ?>
                                        <?= $gateway !== '' ? strtoupper(payEsc($gateway)) : 'QRIS' ?>
                                        <?= $kind !== '' ? ' · ' . payEsc($kind) : '' ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if ($waNum !== ''): ?>
                                        <span style="font-family:monospace;font-size:.81rem;display:block;"><?= payEsc($waNum) ?></span>
                                        <?php if ($waHref !== ''): ?>
                                            <a class="btn-act btn-wa" style="padding:2px 7px;font-size:.7rem;margin-top:3px;display:inline-block;" href="<?= payEsc($waHref) ?>" target="_blank" rel="noopener noreferrer">💬 Chat WA</a>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span style="color:var(--py-muted);">-</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($normStatus === 'paid'): ?>
                                        <span class="st-pill paid">✔ Paid</span>
                                    <?php elseif ($normStatus === 'pending'):
                                        $creTs = strtotime((string) ($order['created_at'] ?? '')) ?: 0;
                                        $expTs = strtotime((string) ($order['expires_at'] ?? '')) ?: 0;
                                        $dlTs  = $creTs > 0 ? ($creTs + 900) : 0;
                                        if ($expTs > 0) {
                                            $dlTs = $dlTs > 0 ? min($dlTs, $expTs) : $expTs;
                                        }
                                    ?>
                                        <span class="st-pill pending">⏳ Pending</span>
                                        <?php if ($dlTs > 0): ?>
                                            <span class="u-meta ord-cd" data-exp-ts="<?= $dlTs ?>" style="font-size:.7rem;color:#d97706;font-weight:700;display:block;margin-top:2px;"></span>
                                        <?php endif; ?>
                                    <?php else: ?>
                                        <span class="st-pill expired">✕ <?= payEsc(ucfirst($normStatus)) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="amt-val">Rp <?= number_format($showAmt, 0, ',', '.') ?></span>
                                    <?php if ($voucher !== ''): ?>
                                        <span class="vc-chip">🎟️ <?= payEsc($voucher) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td style="white-space:nowrap;">
                                    <span style="font-size:.8rem;font-weight:700;display:block;"><?= payEsc((string) ($order['created_at'] ?? '-')) ?></span>
                                    <?php if (!empty($order['paid_at'])): ?>
                                        <span class="u-meta" style="color:#16a34a;">Paid: <?= payEsc((string) $order['paid_at']) ?></span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div class="act-row">
                                        <?php if ($normStatus === 'pending'): ?>
                                            <form method="post" class="act-form"
                                                  data-title="Tandai Order Paid?"
                                                  data-text="Ubah status <?= payEsc($oid) ?> (Rp <?= number_format($showAmt, 0, ',', '.') ?>) menjadi PAID?"
                                                  data-confirm="Ya, Tandai Paid"
                                                  data-color="#16a34a">
                                                <input type="hidden" name="csrf" value="<?= payEsc($csrfToken) ?>">
                                                <input type="hidden" name="action" value="mark_paid">
                                                <input type="hidden" name="order_id" value="<?= payEsc($oid) ?>">
                                                <button type="submit" class="btn-act btn-paid">✔ Paid</button>
                                            </form>

                                            <form method="post" class="act-form"
                                                  data-title="Batalkan / Expire Order?"
                                                  data-text="Tandai order <?= payEsc($oid) ?> sebagai EXPIRED?"
                                                  data-confirm="Ya, Expired"
                                                  data-color="#e11d48">
                                                <input type="hidden" name="csrf" value="<?= payEsc($csrfToken) ?>">
                                                <input type="hidden" name="action" value="mark_expired">
                                                <input type="hidden" name="order_id" value="<?= payEsc($oid) ?>">
                                                <button type="submit" class="btn-act btn-exp" title="Tandai expired">✕</button>
                                            </form>
                                        <?php endif; ?>

                                        <button type="button" class="btn-act btn-det"
                                                onclick='openOrderDetail(<?= htmlspecialchars((string) json_encode($detailPayload, JSON_UNESCAPED_UNICODE), ENT_QUOTES, "UTF-8") ?>)'>
                                            🔍 Detail
                                        </button>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>

        <div class="py-foot">
            <span>Menampilkan <?= count($orders) ?> transaksi terbaru (Filter: <?= payEsc(strtoupper($selectedStatus)) ?>)</span>
            <span>Diperbarui: <?= date('H:i:s') ?> WIB</span>
        </div>
    </section>
</div>

<!-- MODAL DETAIL ORDER -->
<div class="modal fade" id="orderModal" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <div class="modal-content">
            <div class="modal-header py-3">
                <h5 class="modal-title" style="font-weight:800;font-size:1rem;">🧾 Detail Transaksi</h5>
                <button type="button" class="close" data-dismiss="modal" style="color:var(--py-muted);"><span>&times;</span></button>
            </div>
            <div class="modal-body">
                <div class="det-grid">
                    <div class="det-box" style="grid-column:1 / -1;">
                        <div class="det-k">Order ID</div>
                        <div class="det-v" id="mdOid" style="font-family:monospace;">-</div>
                    </div>
                    <div class="det-box"><div class="det-k">Status</div><div class="det-v" id="mdSt">-</div></div>
                    <div class="det-box"><div class="det-k">Nominal</div><div class="det-v" id="mdAmt">-</div></div>
                    <div class="det-box"><div class="det-k">WhatsApp</div><div class="det-v" id="mdWa">-</div></div>
                    <div class="det-box"><div class="det-k">Pelanggan</div><div class="det-v" id="mdClient">-</div></div>
                    <div class="det-box"><div class="det-k">Gateway</div><div class="det-v" id="mdGw">-</div></div>
                    <div class="det-box"><div class="det-k">Voucher</div><div class="det-v" id="mdVc" style="font-family:monospace;color:#2563eb;">-</div></div>
                    <div class="det-box"><div class="det-k">Dibuat</div><div class="det-v" id="mdCre">-</div></div>
                    <div class="det-box"><div class="det-k">Dibayar</div><div class="det-v" id="mdPaid">-</div></div>
                    <div class="det-box"><div class="det-k">Jenis</div><div class="det-v" id="mdKind">-</div></div>
                    <div class="det-box"><div class="det-k">Settle Source</div><div class="det-v" id="mdSrc">-</div></div>
                </div>
                <div class="det-box mt-2" id="mdErrWrap" style="display:none;border-color:rgba(239,68,68,.4);">
                    <div class="det-k" style="color:#ef4444;">Catatan Error</div>
                    <div class="det-v" id="mdErr" style="color:#ef4444;font-weight:600;font-size:.78rem;"></div>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-secondary" data-dismiss="modal">Tutup</button>
            </div>
        </div>
    </div>
</div>

</div><!-- /#main-content -->

<script src="<?= htmlspecialchars(backend_asset('js/payment-order.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
<script>
(function () {
    var cds = document.querySelectorAll('.ord-cd[data-exp-ts]');
    if (!cds.length) return;
    var reloaded = false;
    function tick() {
        var now = Math.floor(Date.now() / 1000);
        var anyExpired = false;
        cds.forEach(function (el) {
            var dl = parseInt(el.getAttribute('data-exp-ts') || '0', 10);
            var left = dl - now;
            if (left <= 0) {
                el.textContent = '⌛ Kedaluwarsa';
                anyExpired = true;
            } else {
                var m = String(Math.floor(left / 60)).padStart(2, '0');
                var s = String(left % 60).padStart(2, '0');
                el.textContent = '⏱ ' + m + ':' + s;
            }
        });
        if (anyExpired && !reloaded) {
            reloaded = true;
            setTimeout(function () { location.reload(); }, 1200);
        }
    }
    tick();
    setInterval(tick, 1000);
})();
</script>
</body>
</html>
