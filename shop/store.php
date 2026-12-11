<?php
declare(strict_types=1);

/**
 * store.php — Penyimpanan transaksi/order lokal berbasis SQLite.
 */

date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/telegram.php';

const ORDER_COLUMNS = [
    'order_id',
    'kind',
    'queue_id',
    'target',
    'client_id',
    'client_name',
    'nowa',
    'price',
    'paket_id',
    'jenis',
    'total',
    'paid_amount',
    'due_date',
    'status',
    'gateway',
    'qr_string',
    'qr_image',
    'voucher',
    'expires_at',
    'created_at',
    'updated_at',
    'paid_at',
    'settle_source',
    'error',
    'tg_pending_msgs',
    'router_id',
    'router_slug',
];

function getDbConnection(): PDO
{
    $dbPath = __DIR__ . '/../storage/order.sqlite';
    $dir = dirname($dbPath);

    if (!is_dir($dir)) {
        mkdir($dir, 0750, true);
    }

    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->exec('PRAGMA busy_timeout = 5000');
    $pdo->exec('PRAGMA journal_mode = WAL');

    $pdo->exec("
        CREATE TABLE IF NOT EXISTS orders (
            order_id      TEXT PRIMARY KEY,
            kind          TEXT NOT NULL DEFAULT 'invoice',
            queue_id      TEXT NOT NULL DEFAULT '',
            target        TEXT NOT NULL DEFAULT '',
            client_id     TEXT NOT NULL DEFAULT '',
            client_name   TEXT NOT NULL DEFAULT '',
            nowa          TEXT NOT NULL DEFAULT '',
            price         TEXT NOT NULL DEFAULT '',
            paket_id      TEXT NOT NULL DEFAULT '',
            jenis         TEXT NOT NULL DEFAULT '',
            total         INTEGER NOT NULL DEFAULT 0,
            paid_amount   INTEGER NOT NULL DEFAULT 0,
            due_date      TEXT NOT NULL DEFAULT '',
            status        TEXT NOT NULL DEFAULT 'pending',
            gateway       TEXT NOT NULL DEFAULT '',
            qr_string     TEXT NOT NULL DEFAULT '',
            qr_image      TEXT NOT NULL DEFAULT '',
            voucher       TEXT NOT NULL DEFAULT '',
            expires_at    TEXT NOT NULL DEFAULT '',
            created_at    DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours')),
            updated_at    DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours')),
            paid_at       DATETIME,
            settle_source   TEXT NOT NULL DEFAULT '',
            error           TEXT NOT NULL DEFAULT '',
            tg_pending_msgs TEXT NOT NULL DEFAULT '',
            router_id       INTEGER NOT NULL DEFAULT 0,
            router_slug     TEXT NOT NULL DEFAULT ''
        )
    ");

    // Migrasi ringan untuk database lama.
    foreach ([
        "ALTER TABLE orders ADD COLUMN jenis TEXT NOT NULL DEFAULT ''",
        "ALTER TABLE orders ADD COLUMN updated_at TEXT NOT NULL DEFAULT ''",
        "ALTER TABLE orders ADD COLUMN settle_source TEXT NOT NULL DEFAULT ''",
        "ALTER TABLE orders ADD COLUMN error TEXT NOT NULL DEFAULT ''",
        "ALTER TABLE orders ADD COLUMN tg_pending_msgs TEXT NOT NULL DEFAULT ''",
        "ALTER TABLE orders ADD COLUMN router_id INTEGER NOT NULL DEFAULT 0",
        "ALTER TABLE orders ADD COLUMN router_slug TEXT NOT NULL DEFAULT ''",
    ] as $migration) {
        try {
            $pdo->exec($migration);
        } catch (Throwable) {
            // Kolom sudah ada.
        }
    }

    $pdo->exec("
        CREATE INDEX IF NOT EXISTS idx_orders_status_total_expires
        ON orders(status, total, expires_at)
    ");

    $pdo->exec("
        CREATE INDEX IF NOT EXISTS idx_orders_voucher_status
        ON orders(voucher, status)
    ");

    return $pdo;
}

function orderCreate(array $data): bool
{
    $pdo = getDbConnection();

    $columns = array_values(array_intersect(ORDER_COLUMNS, array_keys($data)));
    $columns = array_values(array_filter(
        $columns,
        static fn(string $column): bool => !in_array($column, ['created_at', 'updated_at'], true)
    ));
    $nowWib = date('Y-m-d H:i:s');
    $data['created_at'] = $nowWib;
    $data['updated_at'] = $nowWib;
    $columns[] = 'created_at';
    $columns[] = 'updated_at';

    $placeholders = array_map(
        static fn(string $column): string => ':' . $column,
        $columns
    );

    $sql = 'INSERT INTO orders ('
        . implode(', ', array_map(static fn(string $c): string => '"' . $c . '"', $columns))
        . ') VALUES ('
        . implode(', ', $placeholders)
        . ')';

    $stmt = $pdo->prepare($sql);

    foreach ($columns as $column) {
        $stmt->bindValue(':' . $column, $data[$column] ?? null);
    }

    $ok = $stmt->execute();

    if ($ok && strtolower((string) ($data['status'] ?? 'pending')) === 'pending') {
        $sentMsgs = shopNotifyOrderNew($data);
        $orderId  = trim((string) ($data['order_id'] ?? ''));
        if ($sentMsgs !== [] && $orderId !== '') {
            try {
                orderUpdate($orderId, [
                    'tg_pending_msgs' => (string) json_encode($sentMsgs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                ]);
            } catch (Throwable $e) {
                error_log('[shop/store] save tg_pending_msgs error: ' . $e->getMessage());
            }
        }
    }

    return $ok;
}

function orderFindById(string $orderId): ?array
{
    $pdo = getDbConnection();
    $stmt = $pdo->prepare('SELECT * FROM orders WHERE order_id = :order_id LIMIT 1');
    $stmt->execute([':order_id' => $orderId]);

    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row === false ? null : $row;
}

function orderUpdate(string $orderId, array $fields): bool
{
    $allowed = array_diff(ORDER_COLUMNS, ['order_id', 'created_at']);

    $set = [];
    $params = [':order_id' => $orderId];

    foreach ($fields as $key => $value) {
        if (!in_array($key, $allowed, true)) {
            throw new InvalidArgumentException('Kolom order tidak diizinkan: ' . $key);
        }

        $set[] = '"' . $key . '" = :' . $key;
        $params[':' . $key] = $value;
    }

    if ($set === []) {
        return false;
    }

    $set[] = 'updated_at = :_wib_updated_at';
    $params[':_wib_updated_at'] = date('Y-m-d H:i:s');

    $pdo = getDbConnection();
    $stmt = $pdo->prepare(
        'UPDATE orders SET ' . implode(', ', $set) . ' WHERE order_id = :order_id'
    );

    return $stmt->execute($params);
}

/**
 * Ambil satu order pending berdasarkan ID tanpa mengubah status.
 */
function orderFindPendingById(string $orderId): ?array
{
    $pdo = getDbConnection();

    $stmt = $pdo->prepare("
        SELECT *
        FROM orders
        WHERE order_id = :order_id
          AND status = 'pending'
        LIMIT 1
    ");

    $stmt->execute([':order_id' => $orderId]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row === false ? null : $row;
}

/**
 * Claim atomik pending -> processing.
 * Hanya satu request yang boleh melanjutkan settlement.
 */
function orderClaimForSettlement(string $orderId): ?array
{
    $pdo = getDbConnection();

    $pdo->beginTransaction();

    try {
        $stmt = $pdo->prepare("
            UPDATE orders
            SET status = 'processing',
                updated_at = :now_wib
            WHERE order_id = :order_id
              AND status = 'pending'
        ");

        $stmt->execute([':order_id' => $orderId, ':now_wib' => date('Y-m-d H:i:s')]);

        if ($stmt->rowCount() !== 1) {
            $pdo->rollBack();
            return null;
        }

        $find = $pdo->prepare('SELECT * FROM orders WHERE order_id = :order_id LIMIT 1');
        $find->execute([':order_id' => $orderId]);

        $row = $find->fetch(PDO::FETCH_ASSOC);
        $pdo->commit();

        return $row === false ? null : $row;
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }

        throw $e;
    }
}

function orderReleaseClaim(string $orderId, string $reason = ''): void
{
    orderUpdate($orderId, [
        'status' => 'pending',
        'error' => substr($reason, 0, 300),
    ]);
}

/**
 * Cari order pending dengan nominal unik.
 */
function orderFindPendingByAmount(int $amount): ?array
{
    if ($amount <= 0) {
        return null;
    }

    // Bersihkan order pending yang sudah melewati 15 menit / expired lebih dulu
    orderSweepExpired(900);

    $pdo = getDbConnection();

    $stmt = $pdo->prepare("
        SELECT *
        FROM orders
        WHERE LOWER(status) = 'pending'
          AND total = :amount
        ORDER BY created_at ASC
        LIMIT 1
    ");

    $stmt->execute([':amount' => $amount]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row === false ? null : $row;
}

function orderPendingAmountExists(int $amount): bool
{
    return orderFindPendingByAmount($amount) !== null;
}

/**
 * Cari order yang menyimpan kode voucher tertentu.
 */
function orderFindByVoucherCode(string $code): ?array
{
    $code = strtoupper(trim($code));

    if ($code === '') {
        return null;
    }

    $pdo = getDbConnection();

    $stmt = $pdo->prepare("
        SELECT *
        FROM orders
        WHERE UPPER(voucher) = :code
          AND status IN ('paid', 'processing')
        ORDER BY paid_at DESC
        LIMIT 1
    ");

    $stmt->execute([':code' => $code]);
    $row = $stmt->fetch(PDO::FETCH_ASSOC);

    return $row === false ? null : $row;
}

/**
 * Otomatis ubah order pending/processing yang tidak dibayar dalam 15 menit (900 detik)
 * menjadi status 'expired' dan hapus notifikasi pending Telegram bila ada.
 */
function orderSweepExpired(int $maxPendingSeconds = 900): int
{
    $pdo = getDbConnection();
    $maxPendingSeconds = max(60, $maxPendingSeconds);

    $nowTs   = time();
    $nowWib  = date('Y-m-d H:i:s', $nowTs);
    $expired = [];

    $rows = $pdo->query("
        SELECT order_id, status, created_at, updated_at, expires_at, tg_pending_msgs
        FROM orders
        WHERE LOWER(status) IN ('pending', 'processing')
    ")->fetchAll(PDO::FETCH_ASSOC);

    foreach ($rows as $r) {
        $st      = strtolower(trim((string) ($r['status'] ?? '')));
        $creRaw  = trim((string) ($r['created_at'] ?? ''));
        $updRaw  = trim((string) ($r['updated_at'] ?? ''));
        $expRaw  = trim((string) ($r['expires_at'] ?? ''));

        $creTs = $creRaw !== '' ? strtotime($creRaw) : false;
        $updTs = $updRaw !== '' ? strtotime($updRaw) : false;
        $expTs = $expRaw !== '' ? strtotime($expRaw) : false;

        $isDue = false;
        if ($st === 'pending') {
            $deadline = null;
            if ($creTs !== false) {
                $deadline = $creTs + $maxPendingSeconds;
            }
            if ($expTs !== false) {
                $deadline = ($deadline !== null) ? min($deadline, $expTs) : $expTs;
            }
            if ($deadline !== null && $nowTs >= $deadline) {
                $isDue = true;
            }
        } elseif ($st === 'processing') {
            $refTs = $updTs !== false ? $updTs : $creTs;
            if ($refTs !== false && ($nowTs - $refTs) >= $maxPendingSeconds) {
                $isDue = true;
            }
        }

        if ($isDue) {
            $expired[] = $r;
        }
    }

    if ($expired === []) {
        return 0;
    }

    $stUpd = $pdo->prepare("
        UPDATE orders
        SET status = 'expired',
            error = CASE
                WHEN error = '' THEN :reason
                ELSE error
            END,
            updated_at = :now_wib
        WHERE order_id = :id
          AND LOWER(status) IN ('pending', 'processing')
    ");

    $count = 0;
    foreach ($expired as $r) {
        $oid    = (string) ($r['order_id'] ?? '');
        $reason = strtolower((string) ($r['status'] ?? '')) === 'processing'
            ? 'processing_timeout_15m'
            : 'expired_15m';
        $stUpd->execute([
            ':reason'  => $reason,
            ':now_wib' => $nowWib,
            ':id'      => $oid,
        ]);
        if ($stUpd->rowCount() > 0) {
            $count++;
            if (trim((string) ($r['tg_pending_msgs'] ?? '')) !== '' && function_exists('shopTgDeletePendingOrderMessages')) {
                shopTgDeletePendingOrderMessages($r);
            }
        }
    }

    return $count;
}