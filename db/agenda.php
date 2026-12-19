<?php
declare(strict_types=1);

/**
 * agenda.php — Penyimpanan Agenda PSB (Pasang Baru), Trouble/Gangguan & Request Deposit Seller di SQLite (storage/app.sqlite).
 */

require_once __DIR__ . '/db.php';

if (!function_exists('agendaActiveRouterId')) {
    function agendaActiveRouterId(?int $routerId = null): int
    {
        if ($routerId !== null && $routerId > 0) {
            return $routerId;
        }
        if (defined('ROUTER_ID') && (int) ROUTER_ID > 0) {
            return (int) ROUTER_ID;
        }
        if (session_status() === PHP_SESSION_ACTIVE) {
            $sessRid = (int) ($_SESSION['active_router_id'] ?? $_SESSION['assigned_router_id'] ?? 0);
            if ($sessRid > 0) {
                return $sessRid;
            }
        }
        try {
            $rid = (int) (db()->query('SELECT id FROM mikrotik_devices ORDER BY is_active DESC, id ASC LIMIT 1')->fetchColumn() ?: 0);
            if ($rid > 0) {
                return $rid;
            }
        } catch (Throwable) {
            // abaikan
        }
        return 1;
    }
}

if (!function_exists('agendaEnsureTable')) {
    function agendaEnsureTable(): PDO
    {
        static $ready = false;
        $pdo = db();
        if (!$ready) {
            $pdo->exec("
                CREATE TABLE IF NOT EXISTS agenda_tickets (
                    id             INTEGER PRIMARY KEY AUTOINCREMENT,
                    router_id      INTEGER NOT NULL DEFAULT 0,
                    ticket_no      TEXT NOT NULL UNIQUE,
                    type           TEXT NOT NULL CHECK (type IN ('psb','trouble','deposit')),
                    customer_name  TEXT NOT NULL,
                    phone          TEXT NOT NULL DEFAULT '',
                    address        TEXT NOT NULL DEFAULT '',
                    package_name   TEXT NOT NULL DEFAULT '',
                    package_amount INTEGER NOT NULL DEFAULT 0,
                    description    TEXT NOT NULL DEFAULT '',
                    status         TEXT NOT NULL DEFAULT 'baru' CHECK (status IN ('baru','proses','selesai','batal')),
                    schedule_date  TEXT NOT NULL DEFAULT '',
                    technician     TEXT NOT NULL DEFAULT '',
                    source         TEXT NOT NULL DEFAULT 'portal',
                    tg_messages    TEXT NOT NULL DEFAULT '',
                    created_at     DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours')),
                    updated_at     DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
                )
            ");

            // Migrasi otomatis bila tabel lama masih memakai CHECK (type IN ('psb','trouble'))
            try {
                $tblSql = (string) ($pdo->query("SELECT sql FROM sqlite_master WHERE type = 'table' AND name = 'agenda_tickets'")->fetchColumn() ?: '');
                if ($tblSql !== '' && !str_contains($tblSql, "'deposit'")) {
                    $pdo->beginTransaction();
                    $pdo->exec('DROP TABLE IF EXISTS agenda_tickets_mig');
                    $pdo->exec("
                        CREATE TABLE agenda_tickets_mig (
                            id             INTEGER PRIMARY KEY AUTOINCREMENT,
                            router_id      INTEGER NOT NULL DEFAULT 0,
                            ticket_no      TEXT NOT NULL UNIQUE,
                            type           TEXT NOT NULL CHECK (type IN ('psb','trouble','deposit')),
                            customer_name  TEXT NOT NULL,
                            phone          TEXT NOT NULL DEFAULT '',
                            address        TEXT NOT NULL DEFAULT '',
                            package_name   TEXT NOT NULL DEFAULT '',
                            package_amount INTEGER NOT NULL DEFAULT 0,
                            description    TEXT NOT NULL DEFAULT '',
                            status         TEXT NOT NULL DEFAULT 'baru' CHECK (status IN ('baru','proses','selesai','batal')),
                            schedule_date  TEXT NOT NULL DEFAULT '',
                            technician     TEXT NOT NULL DEFAULT '',
                            source         TEXT NOT NULL DEFAULT 'portal',
                            tg_messages    TEXT NOT NULL DEFAULT '',
                            created_at     DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours')),
                            updated_at     DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
                        )
                    ");
                    $pdo->exec('
                        INSERT INTO agenda_tickets_mig
                            (id, ticket_no, type, customer_name, phone, address, package_name, package_amount,
                             description, status, schedule_date, technician, source, created_at, updated_at)
                        SELECT
                            id, ticket_no, type, customer_name, phone, address, package_name, package_amount,
                            description, status, schedule_date, technician, source, created_at, updated_at
                        FROM agenda_tickets
                    ');
                    $pdo->exec('DROP TABLE agenda_tickets');
                    $pdo->exec('ALTER TABLE agenda_tickets_mig RENAME TO agenda_tickets');
                    $pdo->commit();
                }
            } catch (Throwable $e) {
                if ($pdo->inTransaction()) {
                    $pdo->rollBack();
                }
                error_log('agendaEnsureTable migration: ' . $e->getMessage());
            }

            // Tambah kolom router_id & tg_messages, serta ikatkan data lama ke router utama pertama
            try {
                $cols = $pdo->query('PRAGMA table_info(agenda_tickets)')->fetchAll(PDO::FETCH_COLUMN, 1) ?: [];
                if (!in_array('router_id', $cols, true)) {
                    $pdo->exec('ALTER TABLE agenda_tickets ADD COLUMN router_id INTEGER NOT NULL DEFAULT 0');
                }
                if (!in_array('tg_messages', $cols, true)) {
                    $pdo->exec("ALTER TABLE agenda_tickets ADD COLUMN tg_messages TEXT NOT NULL DEFAULT ''");
                }
                $firstRid = (int) ($pdo->query('SELECT id FROM mikrotik_devices ORDER BY is_active DESC, id ASC LIMIT 1')->fetchColumn() ?: 1);
                if ($firstRid <= 0) {
                    $firstRid = 1;
                }
                $pdo->prepare('UPDATE agenda_tickets SET router_id = :rid WHERE router_id IS NULL OR router_id <= 0')
                    ->execute([':rid' => $firstRid]);
            } catch (Throwable) {
                // abaikan
            }

            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_agenda_type_status ON agenda_tickets(type, status, created_at DESC)');
            $pdo->exec('CREATE INDEX IF NOT EXISTS idx_agenda_router ON agenda_tickets(router_id, type, status)');
            $ready = true;
        }
        return $pdo;
    }
}

if (!function_exists('agendaNormalizePhone')) {
    function agendaNormalizePhone(string $phone): string
    {
        $digits = preg_replace('/\D+/', '', trim($phone)) ?? '';
        if ($digits === '') {
            return '';
        }
        if (str_starts_with($digits, '0')) {
            return '62' . substr($digits, 1);
        }
        if (!str_starts_with($digits, '62')) {
            return '62' . $digits;
        }
        return $digits;
    }
}

if (!function_exists('agendaGenerateTicketNo')) {
    function agendaGenerateTicketNo(string $type): string
    {
        $prefix = match ($type) {
            'trouble' => 'TRB',
            'deposit' => 'DEP',
            default   => 'PSB',
        };
        return $prefix . '-' . date('Ymd') . '-' . strtoupper(bin2hex(random_bytes(2)));
    }
}

if (!function_exists('agendaCreateTicket')) {
    function agendaCreateTicket(array $data): array
    {
        $pdo  = agendaEnsureTable();
        $type = strtolower(trim((string) ($data['type'] ?? 'psb')));
        if (!in_array($type, ['psb', 'trouble', 'deposit'], true)) {
            $type = 'psb';
        }

        $name = trim((string) ($data['customer_name'] ?? $data['nama'] ?? ''));
        if ($name === '') {
            throw new InvalidArgumentException('Nama pelanggan wajib diisi.');
        }

        $phone = trim((string) ($data['phone'] ?? $data['wa'] ?? ''));
        $address = trim((string) ($data['address'] ?? $data['alamat'] ?? ''));
        $pkgName = trim((string) ($data['package_name'] ?? $data['paket_nama'] ?? ''));
        $pkgAmount = max(0, (int) ($data['package_amount'] ?? $data['paket_harga'] ?? 0));
        $desc = trim((string) ($data['description'] ?? $data['catatan'] ?? $data['keluhan'] ?? ''));
        $status = strtolower(trim((string) ($data['status'] ?? 'baru')));
        if (!in_array($status, ['baru', 'proses', 'selesai', 'batal'], true)) {
            $status = 'baru';
        }
        $schedule = trim((string) ($data['schedule_date'] ?? ''));
        $tech = trim((string) ($data['technician'] ?? ''));
        $source = trim((string) ($data['source'] ?? 'portal')) ?: 'portal';

        $ticketNo = agendaGenerateTicketNo($type);
        $now = date('Y-m-d H:i:s');
        $rid = agendaActiveRouterId(isset($data['router_id']) ? (int) $data['router_id'] : null);

        $stmt = $pdo->prepare('
            INSERT INTO agenda_tickets
                (router_id, ticket_no, type, customer_name, phone, address, package_name, package_amount,
                 description, status, schedule_date, technician, source, created_at, updated_at)
            VALUES
                (:router_id, :ticket_no, :type, :customer_name, :phone, :address, :package_name, :package_amount,
                 :description, :status, :schedule_date, :technician, :source, :created_at, :updated_at)
        ');
        $stmt->execute([
            ':router_id'      => $rid,
            ':ticket_no'      => $ticketNo,
            ':type'           => $type,
            ':customer_name'  => mb_substr($name, 0, 100),
            ':phone'          => mb_substr($phone, 0, 32),
            ':address'        => mb_substr($address, 0, 300),
            ':package_name'   => mb_substr($pkgName, 0, 100),
            ':package_amount' => $pkgAmount,
            ':description'    => mb_substr($desc, 0, 500),
            ':status'         => $status,
            ':schedule_date'  => mb_substr($schedule, 0, 32),
            ':technician'     => mb_substr($tech, 0, 80),
            ':source'         => mb_substr($source, 0, 32),
            ':created_at'     => $now,
            ':updated_at'     => $now,
        ]);

        return [
            'id'             => (int) $pdo->lastInsertId(),
            'router_id'      => $rid,
            'ticket_no'      => $ticketNo,
            'type'           => $type,
            'customer_name'  => mb_substr($name, 0, 100),
            'phone'          => mb_substr($phone, 0, 32),
            'address'        => mb_substr($address, 0, 300),
            'package_name'   => mb_substr($pkgName, 0, 100),
            'package_amount' => $pkgAmount,
            'description'    => mb_substr($desc, 0, 500),
            'status'         => $status,
            'schedule_date'  => mb_substr($schedule, 0, 32),
            'technician'     => mb_substr($tech, 0, 80),
            'source'         => mb_substr($source, 0, 32),
            'created_at'     => $now,
        ];
    }
}

if (!function_exists('agendaListTickets')) {
    function agendaListTickets(array $filters = [], ?int $routerId = null): array
    {
        $pdo = agendaEnsureTable();
        $rid = agendaActiveRouterId($routerId);
        $where = ['router_id = :rid'];
        $params = [':rid' => $rid];

        $type = strtolower(trim((string) ($filters['type'] ?? '')));
        if (in_array($type, ['psb', 'trouble', 'deposit'], true)) {
            $where[] = 'type = :type';
            $params[':type'] = $type;
        }

        $status = strtolower(trim((string) ($filters['status'] ?? '')));
        if (in_array($status, ['baru', 'proses', 'selesai', 'batal'], true)) {
            $where[] = 'status = :status';
            $params[':status'] = $status;
        } elseif ($status === 'aktif') {
            $where[] = "status IN ('baru','proses')";
        }

        $q = trim((string) ($filters['q'] ?? ''));
        if ($q !== '') {
            $where[] = '(ticket_no LIKE :q OR customer_name LIKE :q OR phone LIKE :q OR address LIKE :q OR package_name LIKE :q OR description LIKE :q OR technician LIKE :q)';
            $params[':q'] = '%' . $q . '%';
        }

        $limit = max(1, min(300, (int) ($filters['limit'] ?? 100)));
        $sql = 'SELECT * FROM agenda_tickets';
        if ($where !== []) {
            $sql .= ' WHERE ' . implode(' AND ', $where);
        }
        $sql .= " ORDER BY CASE status WHEN 'baru' THEN 0 WHEN 'proses' THEN 1 WHEN 'selesai' THEN 2 ELSE 3 END, id DESC LIMIT " . $limit;

        $stmt = $pdo->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}

if (!function_exists('agendaSummaryCounts')) {
    function agendaSummaryCounts(?int $routerId = null): array
    {
        $pdo = agendaEnsureTable();
        $rid = agendaActiveRouterId($routerId);
        $out = [
            'psb_baru'       => 0,
            'psb_proses'     => 0,
            'psb_open'       => 0,
            'psb_total'      => 0,
            'trouble_baru'   => 0,
            'trouble_proses' => 0,
            'trouble_open'   => 0,
            'trouble_total'  => 0,
            'deposit_baru'   => 0,
            'deposit_proses' => 0,
            'deposit_open'   => 0,
            'deposit_total'  => 0,
            'open_total'     => 0,
            'done_total'     => 0,
        ];

        $stCnt = $pdo->prepare('SELECT type, status, COUNT(*) AS cnt FROM agenda_tickets WHERE router_id = :rid GROUP BY type, status');
        $stCnt->execute([':rid' => $rid]);
        $rows = $stCnt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $r) {
            $t = (string) ($r['type'] ?? '');
            $s = (string) ($r['status'] ?? '');
            $c = (int) ($r['cnt'] ?? 0);
            if ($t === 'psb') {
                $out['psb_total'] += $c;
                if ($s === 'baru')   { $out['psb_baru'] += $c; $out['psb_open'] += $c; }
                if ($s === 'proses') { $out['psb_proses'] += $c; $out['psb_open'] += $c; }
            } elseif ($t === 'trouble') {
                $out['trouble_total'] += $c;
                if ($s === 'baru')   { $out['trouble_baru'] += $c; $out['trouble_open'] += $c; }
                if ($s === 'proses') { $out['trouble_proses'] += $c; $out['trouble_open'] += $c; }
            } elseif ($t === 'deposit') {
                $out['deposit_total'] += $c;
                if ($s === 'baru')   { $out['deposit_baru'] += $c; $out['deposit_open'] += $c; }
                if ($s === 'proses') { $out['deposit_proses'] += $c; $out['deposit_open'] += $c; }
            }
            if ($s === 'selesai') {
                $out['done_total'] += $c;
            }
        }
        $out['open_total'] = $out['psb_open'] + $out['trouble_open'] + $out['deposit_open'];
        return $out;
    }
}

if (!function_exists('agendaUpdateTicket')) {
    function agendaUpdateTicket(int $id, array $fields): bool
    {
        if ($id <= 0) {
            return false;
        }
        $pdo = agendaEnsureTable();
        $allowed = [
            'status',
            'schedule_date',
            'technician',
            'description',
            'package_name',
            'package_amount',
            'address',
            'phone',
            'customer_name',
        ];
        $set = [];
        $params = [':id' => $id];

        foreach ($fields as $k => $v) {
            if (!in_array($k, $allowed, true)) {
                continue;
            }
            if ($k === 'status') {
                $v = strtolower(trim((string) $v));
                if (!in_array($v, ['baru', 'proses', 'selesai', 'batal'], true)) {
                    continue;
                }
            }
            $set[] = $k . ' = :' . $k;
            $params[':' . $k] = $k === 'package_amount' ? max(0, (int) $v) : trim((string) $v);
        }

        if ($set === []) {
            return false;
        }

        $rid = agendaActiveRouterId();
        $set[] = 'updated_at = :updated_at';
        $params[':updated_at'] = date('Y-m-d H:i:s');
        $params[':rid']        = $rid;

        $stmt = $pdo->prepare('UPDATE agenda_tickets SET ' . implode(', ', $set) . ' WHERE id = :id AND router_id = :rid');
        return $stmt->execute($params);
    }
}

if (!function_exists('agendaDeleteTicket')) {
    function agendaDeleteTicket(int $id): bool
    {
        if ($id <= 0) {
            return false;
        }
        $pdo = agendaEnsureTable();
        $rid = agendaActiveRouterId();
        $stmt = $pdo->prepare('DELETE FROM agenda_tickets WHERE id = :id AND router_id = :rid');
        return $stmt->execute([':id' => $id, ':rid' => $rid]);
    }
}

if (!function_exists('agendaGetTicketById')) {
    /**
     * Ambil 1 tiket berdasarkan ID.
     * Pass $routerId = 0 untuk melewati filter router (mis. dari Bot Telegram global).
     */
    function agendaGetTicketById(int $id, ?int $routerId = null): ?array
    {
        if ($id <= 0) {
            return null;
        }
        $pdo = agendaEnsureTable();
        if ($routerId === 0) {
            $st = $pdo->prepare('SELECT * FROM agenda_tickets WHERE id = :id LIMIT 1');
            $st->execute([':id' => $id]);
        } else {
            $rid = agendaActiveRouterId($routerId);
            $st  = $pdo->prepare('SELECT * FROM agenda_tickets WHERE id = :id AND router_id = :rid LIMIT 1');
            $st->execute([':id' => $id, ':rid' => $rid]);
        }
        $row = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }
}

if (!function_exists('agendaSetTicketTgMessages')) {
    /**
     * Simpan daftar message_id Telegram admin yang terkirim untuk tiket deposit
     * agar bisa diubah menjadi SUKSES/DITOLAK saat diproses via Web atau Bot.
     *
     * @param array<int, array{chat_id: string|int, message_id: int}> $messages
     */
    function agendaSetTicketTgMessages(int $id, array $messages): bool
    {
        if ($id <= 0) {
            return false;
        }
        $clean = [];
        foreach ($messages as $m) {
            if (!is_array($m)) {
                continue;
            }
            $cid = trim((string) ($m['chat_id'] ?? ''));
            $mid = (int) ($m['message_id'] ?? 0);
            if ($cid !== '' && $mid > 0) {
                $clean[] = ['chat_id' => $cid, 'message_id' => $mid];
            }
        }
        $pdo = agendaEnsureTable();
        $st  = $pdo->prepare('UPDATE agenda_tickets SET tg_messages = :tg, updated_at = :upd WHERE id = :id');
        return $st->execute([
            ':tg'  => $clean === [] ? '' : (string) json_encode($clean, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ':upd' => date('Y-m-d H:i:s'),
            ':id'  => $id,
        ]);
    }
}

if (!function_exists('agendaApproveDepositTicket')) {
    /**
     * ACC tiket deposit seller secara atomik:
     * tambah saldo seller di tabel users, catat di topup_logs, dan tandai tiket selesai.
     * Pass $routerId = 0 untuk melewati filter router (mis. dari Bot Telegram global).
     *
     * @return array<string, mixed>
     */
    function agendaApproveDepositTicket(int $id, string $adminName = 'admin', ?int $routerId = null): array
    {
        if ($id <= 0) {
            throw new RuntimeException('ID tiket deposit tidak valid.');
        }

        $pdo = agendaEnsureTable();
        $pdo->exec("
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

        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if ($routerId === 0) {
                $st = $pdo->prepare('SELECT * FROM agenda_tickets WHERE id = :id LIMIT 1');
                $st->execute([':id' => $id]);
            } else {
                $rid = agendaActiveRouterId($routerId);
                $st  = $pdo->prepare('SELECT * FROM agenda_tickets WHERE id = :id AND router_id = :rid LIMIT 1');
                $st->execute([':id' => $id, ':rid' => $rid]);
            }
            $ticket = $st->fetch(PDO::FETCH_ASSOC);

            if (!is_array($ticket) || ($ticket['type'] ?? '') !== 'deposit') {
                throw new RuntimeException('Tiket deposit tidak ditemukan.');
            }
            if (in_array((string) ($ticket['status'] ?? ''), ['selesai', 'batal'], true)) {
                throw new RuntimeException('Tiket deposit ' . $ticket['ticket_no'] . ' sudah diproses (' . strtoupper((string) $ticket['status']) . ').');
            }

            $sellerUsername = trim((string) ($ticket['customer_name'] ?? ''));
            $amount         = max(0, (int) ($ticket['package_amount'] ?? 0));
            if ($sellerUsername === '' || $amount <= 0) {
                throw new RuntimeException('Data seller atau nominal deposit tidak valid.');
            }

            $uSt = $pdo->prepare('SELECT id, username, balance, chat_id, phone FROM users WHERE LOWER(username) = LOWER(:u) LIMIT 1');
            $uSt->execute([':u' => $sellerUsername]);
            $user = $uSt->fetch(PDO::FETCH_ASSOC);
            if (!is_array($user)) {
                throw new RuntimeException('Akun seller "' . $sellerUsername . '" tidak ditemukan di database.');
            }

            $uid        = (int) $user['id'];
            $realName   = (string) $user['username'];
            $balBefore  = (int) ($user['balance'] ?? 0);
            $balAfter   = $balBefore + $amount;
            $now        = date('Y-m-d H:i:s');
            $ticketNo   = (string) ($ticket['ticket_no'] ?? '');

            $pdo->prepare('UPDATE users SET balance = :b WHERE id = :id')
                ->execute([':b' => $balAfter, ':id' => $uid]);

            $logMsg = 'ACC Deposit ' . $ticketNo . ' oleh ' . ($adminName !== '' ? $adminName : 'admin');
            $pdo->prepare(
                'INSERT INTO topup_logs (user_id, seller_name, amount, balance_after, message, is_read, created_at)
                 VALUES (:uid, :sn, :amt, :after, :msg, 0, :dt)'
            )->execute([
                ':uid'   => $uid,
                ':sn'    => $realName,
                ':amt'   => $amount,
                ':after' => $balAfter,
                ':msg'   => $logMsg,
                ':dt'    => $now,
            ]);

            $pdo->prepare(
                "UPDATE agenda_tickets
                 SET status = 'selesai', technician = :tech, updated_at = :upd
                 WHERE id = :id"
            )->execute([
                ':tech' => $adminName !== '' ? $adminName : 'admin',
                ':upd'  => $now,
                ':id'   => $id,
            ]);

            $pdo->exec('COMMIT');

            return [
                'ticket_id'      => $id,
                'router_id'      => (int) ($ticket['router_id'] ?? 0),
                'ticket_no'      => $ticketNo,
                'seller_name'    => $realName,
                'amount'         => $amount,
                'balance_before' => $balBefore,
                'balance_after'  => $balAfter,
                'chat_id'        => trim((string) ($user['chat_id'] ?? '')),
                'phone'          => trim((string) ($user['phone'] ?? '')),
                'tg_messages'    => trim((string) ($ticket['tg_messages'] ?? '')),
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            throw $e;
        }
    }
}

if (!function_exists('agendaRejectDepositTicket')) {
    /**
     * Tolak tiket deposit seller secara atomik (cegah tolak ulang / tolak tiket yang sudah ACC).
     * Pass $routerId = 0 untuk melewati filter router (mis. dari Bot Telegram global).
     *
     * @return array<string, mixed>
     */
    function agendaRejectDepositTicket(int $id, string $adminName = 'admin', ?int $routerId = null): array
    {
        if ($id <= 0) {
            throw new RuntimeException('ID tiket deposit tidak valid.');
        }

        $pdo = agendaEnsureTable();
        $pdo->exec('BEGIN IMMEDIATE');
        try {
            if ($routerId === 0) {
                $st = $pdo->prepare('SELECT * FROM agenda_tickets WHERE id = :id LIMIT 1');
                $st->execute([':id' => $id]);
            } else {
                $rid = agendaActiveRouterId($routerId);
                $st  = $pdo->prepare('SELECT * FROM agenda_tickets WHERE id = :id AND router_id = :rid LIMIT 1');
                $st->execute([':id' => $id, ':rid' => $rid]);
            }
            $ticket = $st->fetch(PDO::FETCH_ASSOC);

            if (!is_array($ticket) || ($ticket['type'] ?? '') !== 'deposit') {
                throw new RuntimeException('Tiket deposit tidak ditemukan.');
            }
            if (in_array((string) ($ticket['status'] ?? ''), ['selesai', 'batal'], true)) {
                throw new RuntimeException('Tiket deposit ' . $ticket['ticket_no'] . ' sudah diproses (' . strtoupper((string) $ticket['status']) . ').');
            }

            $sellerUsername = trim((string) ($ticket['customer_name'] ?? ''));
            $amount         = max(0, (int) ($ticket['package_amount'] ?? 0));
            $ticketNo       = (string) ($ticket['ticket_no'] ?? '');
            $now            = date('Y-m-d H:i:s');

            $pdo->prepare(
                "UPDATE agenda_tickets
                 SET status = 'batal', technician = :tech, updated_at = :upd
                 WHERE id = :id"
            )->execute([
                ':tech' => $adminName !== '' ? $adminName : 'admin',
                ':upd'  => $now,
                ':id'   => $id,
            ]);

            $uSt = $pdo->prepare('SELECT username, chat_id, phone FROM users WHERE LOWER(username) = LOWER(:u) LIMIT 1');
            $uSt->execute([':u' => $sellerUsername]);
            $user = $uSt->fetch(PDO::FETCH_ASSOC) ?: [];

            $pdo->exec('COMMIT');

            return [
                'ticket_id'   => $id,
                'router_id'   => (int) ($ticket['router_id'] ?? 0),
                'ticket_no'   => $ticketNo,
                'seller_name' => (string) ($user['username'] ?? $sellerUsername),
                'amount'      => $amount,
                'chat_id'     => trim((string) ($user['chat_id'] ?? '')),
                'phone'       => trim((string) ($user['phone'] ?? '')),
                'tg_messages' => trim((string) ($ticket['tg_messages'] ?? '')),
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->exec('ROLLBACK');
            }
            throw $e;
        }
    }
}

if (!function_exists('agendaSyncDepositBySeller')) {
    /**
     * Sinkronkan status tiket deposit terbaru milik seller (mis. saat ACC/Tolak via Telegram Bot).
     *
     * @return array<string, mixed>|null
     */
    function agendaSyncDepositBySeller(string $sellerUsername, int $amount, string $newStatus, string $actor = 'Telegram Bot'): ?array
    {
        if (!in_array($newStatus, ['selesai', 'batal'], true) || trim($sellerUsername) === '') {
            return null;
        }
        try {
            $pdo = agendaEnsureTable();
            if ($amount > 0) {
                $st = $pdo->prepare(
                    "SELECT * FROM agenda_tickets
                     WHERE type = 'deposit'
                       AND LOWER(customer_name) = LOWER(:u)
                       AND package_amount = :amt
                       AND status IN ('baru','proses')
                     ORDER BY id DESC LIMIT 1"
                );
                $st->execute([':u' => trim($sellerUsername), ':amt' => $amount]);
            } else {
                $st = $pdo->prepare(
                    "SELECT * FROM agenda_tickets
                     WHERE type = 'deposit'
                       AND LOWER(customer_name) = LOWER(:u)
                       AND status IN ('baru','proses')
                     ORDER BY id DESC LIMIT 1"
                );
                $st->execute([':u' => trim($sellerUsername)]);
            }
            $row = $st->fetch(PDO::FETCH_ASSOC);
            if (is_array($row) && !empty($row['id'])) {
                $pdo->prepare(
                    'UPDATE agenda_tickets SET status = :st, technician = :act, updated_at = :upd WHERE id = :id'
                )->execute([
                    ':st'  => $newStatus,
                    ':act' => $actor,
                    ':upd' => date('Y-m-d H:i:s'),
                    ':id'  => (int) $row['id'],
                ]);
                return $row;
            }
        } catch (Throwable $e) {
            error_log('agendaSyncDepositBySeller: ' . $e->getMessage());
        }
        return null;
    }
}
