<?php
declare(strict_types=1);

/**
 * income_logs.php — Penyimpanan ringkas & anti-dobel log pendapatan
 * (Voucher & Tagihan Bulanan) di SQLite app.sqlite (tabel `income_logs`).
 */

date_default_timezone_set('Asia/Jakarta');

if (!function_exists('incomeLogsEnsureTable')) {
    function incomeLogsEnsureTable(?PDO $pdo = null): PDO
    {
        $db = $pdo ?? db();
        $db->exec("
            CREATE TABLE IF NOT EXISTS income_logs (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                router_id  INTEGER NOT NULL DEFAULT 0,
                type       TEXT NOT NULL DEFAULT 'voucher',
                sale_date  TEXT NOT NULL,
                sale_time  TEXT NOT NULL DEFAULT '',
                username   TEXT NOT NULL,
                amount     INTEGER NOT NULL DEFAULT 0,
                retail     INTEGER NOT NULL DEFAULT 0,
                seller     TEXT NOT NULL DEFAULT '',
                profile    TEXT NOT NULL DEFAULT '',
                dedup_key  TEXT NOT NULL UNIQUE,
                created_at DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
            )
        ");
        $db->exec("
            CREATE INDEX IF NOT EXISTS idx_income_logs_date
            ON income_logs(sale_date, router_id)
        ");
        $db->exec("
            CREATE INDEX IF NOT EXISTS idx_income_logs_user
            ON income_logs(username, router_id)
        ");
        return $db;
    }
}

if (!function_exists('incomeStorageMode')) {
    /**
     * Ambil mode penyimpanan pendapatan global: 'script' | 'db' | 'both'.
     */
    function incomeStorageMode(?PDO $pdo = null): string
    {
        try {
            $db = $pdo ?? db();
            $st = $db->prepare("SELECT value FROM app_settings WHERE key = 'income_storage_mode' LIMIT 1");
            $st->execute();
            $val = strtolower(trim((string) ($st->fetchColumn() ?: 'both')));
            return in_array($val, ['script', 'db', 'both'], true) ? $val : 'both';
        } catch (Throwable $e) {
            return 'both';
        }
    }
}

if (!function_exists('incomeStorageSaveMode')) {
    function incomeStorageSaveMode(string $mode, ?PDO $pdo = null): void
    {
        $mode = in_array($mode, ['script', 'db', 'both'], true) ? $mode : 'both';
        $db   = $pdo ?? db();
        $st   = $db->prepare(
            "INSERT INTO app_settings (key, value) VALUES ('income_storage_mode', :v)
             ON CONFLICT(key) DO UPDATE SET value = excluded.value"
        );
        $st->execute([':v' => $mode]);
    }
}

if (!function_exists('incomeLogIngestToken')) {
    function incomeLogIngestToken(?PDO $pdo = null): string
    {
        $db = $pdo ?? db();
        $st = $db->prepare("SELECT value FROM app_settings WHERE key = 'income_ingest_token' LIMIT 1");
        $st->execute();
        $tok = trim((string) ($st->fetchColumn() ?: ''));
        if ($tok === '') {
            $tok = bin2hex(random_bytes(8));
            $up  = $db->prepare(
                "INSERT INTO app_settings (key, value) VALUES ('income_ingest_token', :v)
                 ON CONFLICT(key) DO UPDATE SET value = excluded.value"
            );
            $up->execute([':v' => $tok]);
        }
        return $tok;
    }
}

if (!function_exists('incomeLogNormalizeDate')) {
    function incomeLogNormalizeDate(string $raw): ?string
    {
        $raw = trim($raw);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $raw, $m)) {
            $dt = DateTime::createFromFormat('!Y-m-d', $m[1]);
            if ($dt && $dt->format('Y-m-d') === $m[1]) {
                return $m[1];
            }
        }
        if (preg_match('/^([A-Za-z]{3})\/(\d{1,2})\/(\d{4})/', $raw, $m)) {
            $dt = DateTime::createFromFormat('!M/d/Y', ucfirst(strtolower($m[1])) . '/' . $m[2] . '/' . $m[3]);
            if ($dt) {
                return $dt->format('Y-m-d');
            }
        }
        return null;
    }
}

if (!function_exists('incomeLogParseSellerFromComment')) {
    /**
     * Ekstrak seller & harga retail dari comment awal voucher, mis:
     *   "vc-apk|Djo|30000|2025-09-30" -> ['seller' => 'Djo', 'retail' => 30000]
     */
    function incomeLogParseSellerFromComment(string $comment): array
    {
        $c = trim($comment);
        if ($c === '') {
            return ['seller' => 'Admin', 'retail' => 0];
        }
        if (stripos($c, 'qris') !== false) {
            return ['seller' => 'QRIS', 'retail' => 0];
        }
        if (str_contains($c, '|')) {
            $parts     = array_map('trim', explode('|', $c));
            $seller    = ($parts[1] ?? '') !== '' ? $parts[1] : 'Admin';
            $retailRaw = preg_replace('/[^\d]/', '', (string) ($parts[2] ?? '')) ?? '';
            return ['seller' => $seller, 'retail' => $retailRaw !== '' ? (int) $retailRaw : 0];
        }
        return ['seller' => 'Admin', 'retail' => 0];
    }
}

if (!function_exists('incomeLogMakeDedupKey')) {
    /**
     * Kunci unik anti-dobel lintas /system/script dan tabel income_logs.
     */
    function incomeLogMakeDedupKey(
        string $type,
        string $saleDate,
        string $saleTime,
        string $username,
        int $amount = 0
    ): string {
        $t = strtolower(trim($type)) === 'bulanan' ? 'bulanan' : 'voucher';
        $d = incomeLogNormalizeDate($saleDate) ?? trim($saleDate);
        $u = strtolower(trim($username));
        if ($t === 'bulanan') {
            return 'b|' . $d . '|' . $u . '|' . max(0, $amount);
        }
        $tm = trim($saleTime);
        return 'v|' . $d . '|' . $tm . '|' . $u;
    }
}

if (!function_exists('incomeLogUpsert')) {
    /**
     * Simpan satu record ringkas ke income_logs. Anti-dobel (INSERT OR IGNORE).
     * Return true jika baris baru berhasil masuk.
     */
    function incomeLogUpsert(array $row, ?PDO $pdo = null): bool
    {
        $db       = incomeLogsEnsureTable($pdo);
        $type     = strtolower(trim((string) ($row['type'] ?? 'voucher'))) === 'bulanan' ? 'bulanan' : 'voucher';
        $saleDate = incomeLogNormalizeDate((string) ($row['sale_date'] ?? date('Y-m-d'))) ?? date('Y-m-d');
        $saleTime = trim((string) ($row['sale_time'] ?? ''));
        $username = trim((string) ($row['username'] ?? ''));
        $amount   = max(0, (int) ($row['amount'] ?? 0));
        $retail   = max(0, (int) ($row['retail'] ?? 0));
        $seller   = trim((string) ($row['seller'] ?? ''));
        $profile  = trim((string) ($row['profile'] ?? ''));
        $routerId = max(0, (int) ($row['router_id'] ?? 0));

        if ($username === '' || $amount <= 0) {
            return false;
        }

        $dedup = incomeLogMakeDedupKey($type, $saleDate, $saleTime, $username, $amount);
        $st    = $db->prepare(
            'INSERT OR IGNORE INTO income_logs
                (router_id, type, sale_date, sale_time, username, amount, retail, seller, profile, dedup_key)
             VALUES
                (:rid, :type, :sdate, :stime, :user, :amt, :ret, :seller, :prof, :dk)'
        );
        $st->execute([
            ':rid'    => $routerId,
            ':type'   => $type,
            ':sdate'  => $saleDate,
            ':stime'  => $saleTime,
            ':user'   => $username,
            ':amt'    => $amount,
            ':ret'    => $retail,
            ':seller' => $seller,
            ':prof'   => $profile,
            ':dk'     => $dedup,
        ]);
        return $st->rowCount() > 0;
    }
}

if (!function_exists('incomeLogListForMonth')) {
    /**
     * Ambil seluruh record income_logs pada bulan & tahun tertentu.
     *
     * @return array<int, array<string, mixed>>
     */
    function incomeLogListForMonth(int $month, int $year, int $routerId = 0, ?PDO $pdo = null): array
    {
        $db     = incomeLogsEnsureTable($pdo);
        $prefix = sprintf('%04d-%02d-%%', $year, $month);

        if ($routerId > 0) {
            $st = $db->prepare(
                'SELECT id, router_id, type, sale_date, sale_time, username, amount, retail, seller, profile, dedup_key
                 FROM income_logs
                 WHERE sale_date LIKE :p AND (router_id = :rid OR router_id = 0)
                 ORDER BY sale_date DESC, sale_time DESC, id DESC'
            );
            $st->execute([':p' => $prefix, ':rid' => $routerId]);
        } else {
            $st = $db->prepare(
                'SELECT id, router_id, type, sale_date, sale_time, username, amount, retail, seller, profile, dedup_key
                 FROM income_logs
                 WHERE sale_date LIKE :p
                 ORDER BY sale_date DESC, sale_time DESC, id DESC'
            );
            $st->execute([':p' => $prefix]);
        }
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}

if (!function_exists('incomeLogLatestByUsers')) {
    /**
     * Index log voucher terbaru per username dari DB untuk detail hotspot user.
     *
     * @return array<string, array{stamp: string, seller: string, generated: string, profile: string, amount: int}>
     */
    function incomeLogLatestByUsers(int $routerId = 0, ?PDO $pdo = null): array
    {
        $db = incomeLogsEnsureTable($pdo);
        if ($routerId > 0) {
            $st = $db->prepare(
                "SELECT username, sale_date, sale_time, seller, profile, amount
                 FROM income_logs
                 WHERE type = 'voucher' AND (router_id = :rid OR router_id = 0)
                 ORDER BY sale_date ASC, sale_time ASC, id ASC"
            );
            $st->execute([':rid' => $routerId]);
        } else {
            $st = $db->query(
                "SELECT username, sale_date, sale_time, seller, profile, amount
                 FROM income_logs
                 WHERE type = 'voucher'
                 ORDER BY sale_date ASC, sale_time ASC, id ASC"
            );
        }

        $map = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
            $u = trim((string) ($r['username'] ?? ''));
            if ($u === '') {
                continue;
            }
            $d = trim((string) ($r['sale_date'] ?? ''));
            $t = trim((string) ($r['sale_time'] ?? ''));
            $map[$u] = [
                'stamp'     => trim($d . ' ' . $t),
                'seller'    => trim((string) ($r['seller'] ?? '')) ?: 'Admin',
                'generated' => $d !== '' ? $d : '-',
                'profile'   => trim((string) ($r['profile'] ?? '')),
                'amount'    => (int) ($r['amount'] ?? 0),
            ];
        }
        return $map;
    }
}

if (!function_exists('incomeLogAvailableYears')) {
    /**
     * @return array<int, int>
     */
    function incomeLogAvailableYears(?PDO $pdo = null): array
    {
        $db  = incomeLogsEnsureTable($pdo);
        $out = [];
        foreach ($db->query("SELECT DISTINCT substr(sale_date, 1, 4) AS y FROM income_logs") ?: [] as $r) {
            $y = (int) ($r['y'] ?? 0);
            if ($y >= 2000 && $y <= 2100) {
                $out[] = $y;
            }
        }
        return $out;
    }
}
