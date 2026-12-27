<?php
declare(strict_types=1);

/**
 * expenses.php — Manajemen Pengeluaran Operasional (BW, Alat, Teknisi, dll)
 * Tersimpan di SQLite app.sqlite (tabel `expenses`).
 */

date_default_timezone_set('Asia/Jakarta');

if (!function_exists('expenseCategories')) {
    /**
     * @return array<string, array{label: string, icon: string, color: string}>
     */
    function expenseCategories(): array
    {
        return [
            'bw' => [
                'label' => 'Bayar BW / Internet',
                'icon'  => '🌐',
                'color' => '#2563eb',
            ],
            'alat' => [
                'label' => 'Pembelian Alat',
                'icon'  => '🔧',
                'color' => '#d97706',
            ],
            'teknisi' => [
                'label' => 'Bayar Teknisi',
                'icon'  => '👷',
                'color' => '#7c3aed',
            ],
            'listrik' => [
                'label' => 'Listrik & Operasional',
                'icon'  => '⚡',
                'color' => '#0891b2',
            ],
            'sewa' => [
                'label' => 'Sewa / Lokasi',
                'icon'  => '🏠',
                'color' => '#059669',
            ],
            'lainnya' => [
                'label' => 'Lainnya',
                'icon'  => '📦',
                'color' => '#64748b',
            ],
        ];
    }
}

if (!function_exists('expenseEnsureTable')) {
    function expenseEnsureTable(?PDO $pdo = null): PDO
    {
        $db = $pdo ?? db();
        $db->exec("
            CREATE TABLE IF NOT EXISTS expenses (
                id         INTEGER PRIMARY KEY AUTOINCREMENT,
                router_id  INTEGER NOT NULL DEFAULT 0,
                exp_date   TEXT NOT NULL,
                category   TEXT NOT NULL DEFAULT 'lainnya',
                title      TEXT NOT NULL,
                amount     INTEGER NOT NULL DEFAULT 0,
                notes      TEXT NOT NULL DEFAULT '',
                created_by TEXT NOT NULL DEFAULT '',
                created_at DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
            )
        ");
        $db->exec("
            CREATE INDEX IF NOT EXISTS idx_expenses_date_router
            ON expenses(exp_date, router_id)
        ");
        return $db;
    }
}

if (!function_exists('expenseNormalizeDate')) {
    function expenseNormalizeDate(string $raw): string
    {
        $raw = trim($raw);
        if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $raw, $m)) {
            $dt = DateTime::createFromFormat('!Y-m-d', $m[1]);
            if ($dt && $dt->format('Y-m-d') === $m[1]) {
                return $m[1];
            }
        }
        return date('Y-m-d');
    }
}

if (!function_exists('expenseListForMonth')) {
    /**
     * @return array<int, array<string, mixed>>
     */
    function expenseListForMonth(int $month, int $year, int $routerId = 0, ?PDO $pdo = null): array
    {
        $db     = expenseEnsureTable($pdo);
        $prefix = sprintf('%04d-%02d-%%', $year, $month);

        if ($routerId > 0) {
            $st = $db->prepare(
                'SELECT id, router_id, exp_date, category, title, amount, notes, created_by, created_at
                 FROM expenses
                 WHERE exp_date LIKE :p AND (router_id = :rid OR router_id = 0)
                 ORDER BY exp_date DESC, id DESC'
            );
            $st->execute([':p' => $prefix, ':rid' => $routerId]);
        } else {
            $st = $db->prepare(
                'SELECT id, router_id, exp_date, category, title, amount, notes, created_by, created_at
                 FROM expenses
                 WHERE exp_date LIKE :p
                 ORDER BY exp_date DESC, id DESC'
            );
            $st->execute([':p' => $prefix]);
        }

        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}

if (!function_exists('expenseAvailableYears')) {
    /**
     * @return array<int, int>
     */
    function expenseAvailableYears(?PDO $pdo = null): array
    {
        $db   = expenseEnsureTable($pdo);
        $rows = $db->query("SELECT DISTINCT substr(exp_date, 1, 4) AS y FROM expenses WHERE length(exp_date) >= 4")->fetchAll(PDO::FETCH_COLUMN);
        $out  = [];
        foreach ($rows ?: [] as $y) {
            $yi = (int) $y;
            if ($yi >= 2000 && $yi <= 2100) {
                $out[] = $yi;
            }
        }
        return $out;
    }
}

if (!function_exists('expenseCreate')) {
    /**
     * @param array<string, mixed> $data
     */
    function expenseCreate(array $data, ?PDO $pdo = null): int
    {
        $db    = expenseEnsureTable($pdo);
        $cats  = expenseCategories();
        $cat   = strtolower(trim((string) ($data['category'] ?? 'lainnya')));
        if (!isset($cats[$cat])) {
            $cat = 'lainnya';
        }
        $date   = expenseNormalizeDate((string) ($data['exp_date'] ?? ''));
        $title  = trim((string) ($data['title'] ?? ''));
        $amount = max(0, (int) ($data['amount'] ?? 0));
        $notes  = trim((string) ($data['notes'] ?? ''));
        $rid    = max(0, (int) ($data['router_id'] ?? 0));
        $by     = trim((string) ($data['created_by'] ?? 'admin'));

        if ($title === '') {
            throw new RuntimeException('Keterangan pengeluaran wajib diisi.');
        }
        if ($amount < 1) {
            throw new RuntimeException('Nominal pengeluaran harus lebih dari 0.');
        }

        $st = $db->prepare(
            "INSERT INTO expenses (router_id, exp_date, category, title, amount, notes, created_by, created_at)
             VALUES (:rid, :dt, :cat, :title, :amt, :notes, :by, datetime('now', '+7 hours'))"
        );
        $st->execute([
            ':rid'   => $rid,
            ':dt'    => $date,
            ':cat'   => $cat,
            ':title' => mb_substr($title, 0, 200),
            ':amt'   => $amount,
            ':notes' => mb_substr($notes, 0, 500),
            ':by'    => mb_substr($by, 0, 80),
        ]);

        return (int) $db->lastInsertId();
    }
}

if (!function_exists('expenseUpdate')) {
    /**
     * @param array<string, mixed> $data
     */
    function expenseUpdate(int $id, array $data, int $routerId = 0, ?PDO $pdo = null): bool
    {
        if ($id <= 0) {
            throw new RuntimeException('ID pengeluaran tidak valid.');
        }

        $db   = expenseEnsureTable($pdo);
        $cats = expenseCategories();
        $cat  = strtolower(trim((string) ($data['category'] ?? 'lainnya')));
        if (!isset($cats[$cat])) {
            $cat = 'lainnya';
        }
        $date   = expenseNormalizeDate((string) ($data['exp_date'] ?? ''));
        $title  = trim((string) ($data['title'] ?? ''));
        $amount = max(0, (int) ($data['amount'] ?? 0));
        $notes  = trim((string) ($data['notes'] ?? ''));

        if ($title === '') {
            throw new RuntimeException('Keterangan pengeluaran wajib diisi.');
        }
        if ($amount < 1) {
            throw new RuntimeException('Nominal pengeluaran harus lebih dari 0.');
        }

        if ($routerId > 0) {
            $st = $db->prepare(
                'UPDATE expenses
                 SET exp_date = :dt, category = :cat, title = :title, amount = :amt, notes = :notes
                 WHERE id = :id AND (router_id = :rid OR router_id = 0)'
            );
            $st->execute([
                ':dt'    => $date,
                ':cat'   => $cat,
                ':title' => mb_substr($title, 0, 200),
                ':amt'   => $amount,
                ':notes' => mb_substr($notes, 0, 500),
                ':id'    => $id,
                ':rid'   => $routerId,
            ]);
        } else {
            $st = $db->prepare(
                'UPDATE expenses
                 SET exp_date = :dt, category = :cat, title = :title, amount = :amt, notes = :notes
                 WHERE id = :id'
            );
            $st->execute([
                ':dt'    => $date,
                ':cat'   => $cat,
                ':title' => mb_substr($title, 0, 200),
                ':amt'   => $amount,
                ':notes' => mb_substr($notes, 0, 500),
                ':id'    => $id,
            ]);
        }

        return $st->rowCount() > 0;
    }
}

if (!function_exists('expenseDelete')) {
    function expenseDelete(int $id, int $routerId = 0, ?PDO $pdo = null): bool
    {
        if ($id <= 0) {
            throw new RuntimeException('ID pengeluaran tidak valid.');
        }

        $db = expenseEnsureTable($pdo);
        if ($routerId > 0) {
            $st = $db->prepare('DELETE FROM expenses WHERE id = :id AND (router_id = :rid OR router_id = 0)');
            $st->execute([':id' => $id, ':rid' => $routerId]);
        } else {
            $st = $db->prepare('DELETE FROM expenses WHERE id = :id');
            $st->execute([':id' => $id]);
        }

        return $st->rowCount() > 0;
    }
}
