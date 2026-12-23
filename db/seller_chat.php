<?php
/**
 * ==========================================================================
 * seller_chat.php — Sistem Chat Seller ↔ Admin & Broadcast Admin
 * Path            : db/seller_chat.php
 * ==========================================================================
 */

declare(strict_types=1);

require_once __DIR__ . '/db.php';

if (!function_exists('sellerChatEnsureTable')) {
    function sellerChatEnsureTable(?PDO $pdo = null): void
    {
        $pdo = $pdo ?? db();
        $pdo->exec("
            CREATE TABLE IF NOT EXISTS seller_messages (
                id                 INTEGER PRIMARY KEY AUTOINCREMENT,
                router_id          INTEGER NOT NULL DEFAULT 1,
                seller_id          INTEGER NOT NULL DEFAULT 0,
                target_role        TEXT NOT NULL DEFAULT 'seller',
                sender_id          INTEGER NOT NULL DEFAULT 0,
                sender_role        TEXT NOT NULL DEFAULT 'seller',
                sender_name        TEXT NOT NULL DEFAULT '',
                message            TEXT NOT NULL DEFAULT '',
                is_broadcast       INTEGER NOT NULL DEFAULT 0,
                is_read_by_admin   INTEGER NOT NULL DEFAULT 0,
                is_read_by_seller  INTEGER NOT NULL DEFAULT 0,
                created_at         DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours'))
            )
        ");
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_sm_router_seller ON seller_messages (router_id, seller_id, id DESC)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_sm_broadcast ON seller_messages (router_id, is_broadcast, id DESC)');

        $pdo->exec("
            CREATE TABLE IF NOT EXISTS broadcast_reads (
                broadcast_id INTEGER NOT NULL,
                user_id      INTEGER NOT NULL,
                read_at      DATETIME NOT NULL DEFAULT (datetime('now', '+7 hours')),
                PRIMARY KEY (broadcast_id, user_id)
            )
        ");
    }
}

if (!function_exists('sellerChatSend')) {
    function sellerChatSend(
        int $routerId,
        int $sellerId,
        int $senderId,
        string $senderRole,
        string $senderName,
        string $message
    ): int {
        $msg = trim($message);
        if ($msg === '' || $sellerId <= 0) {
            return 0;
        }
        $pdo = db();
        sellerChatEnsureTable($pdo);

        $isAdmin = ($senderRole === 'admin');
        $st = $pdo->prepare("
            INSERT INTO seller_messages (
                router_id, seller_id, target_role, sender_id, sender_role, sender_name,
                message, is_broadcast, is_read_by_admin, is_read_by_seller, created_at
            ) VALUES (
                :rid, :sid, 'seller', :snd_id, :snd_role, :snd_name,
                :msg, 0, :r_adm, :r_sel, datetime('now', '+7 hours')
            )
        ");
        $st->execute([
            ':rid'      => max(1, $routerId),
            ':sid'      => $sellerId,
            ':snd_id'   => $senderId,
            ':snd_role' => $isAdmin ? 'admin' : 'seller',
            ':snd_name' => mb_substr($senderName, 0, 80),
            ':msg'      => mb_substr($msg, 0, 2000),
            ':r_adm'    => $isAdmin ? 1 : 0,
            ':r_sel'    => $isAdmin ? 0 : 1,
        ]);
        return (int) $pdo->lastInsertId();
    }
}

if (!function_exists('sellerChatBroadcast')) {
    function sellerChatBroadcast(
        int $routerId,
        int $senderId,
        string $senderName,
        string $targetRole,
        string $message
    ): int {
        $msg = trim($message);
        if ($msg === '') {
            return 0;
        }
        if (!in_array($targetRole, ['seller', 'teknisi', 'all'], true)) {
            $targetRole = 'seller';
        }
        $pdo = db();
        sellerChatEnsureTable($pdo);

        $st = $pdo->prepare("
            INSERT INTO seller_messages (
                router_id, seller_id, target_role, sender_id, sender_role, sender_name,
                message, is_broadcast, is_read_by_admin, is_read_by_seller, created_at
            ) VALUES (
                :rid, 0, :trole, :snd_id, 'admin', :snd_name,
                :msg, 1, 1, 0, datetime('now', '+7 hours')
            )
        ");
        $st->execute([
            ':rid'      => max(1, $routerId),
            ':trole'    => $targetRole,
            ':snd_id'   => $senderId,
            ':snd_name' => mb_substr($senderName, 0, 80),
            ':msg'      => mb_substr($msg, 0, 2000),
        ]);
        return (int) $pdo->lastInsertId();
    }
}

if (!function_exists('sellerChatBroadcastsForUser')) {
    /**
     * Ambil daftar broadcast dari admin untuk role tertentu ('seller' atau 'teknisi').
     */
    function sellerChatBroadcastsForUser(int $routerId, int $userId, string $role, int $limit = 15): array
    {
        $pdo = db();
        sellerChatEnsureTable($pdo);
        $limit = max(1, min(50, $limit));
        $rFilter = ($role === 'teknisi') ? "('teknisi', 'all')" : "('seller', 'all')";

        $st = $pdo->prepare("
            SELECT m.id, m.target_role, m.sender_name, m.message, m.created_at,
                   CASE WHEN br.user_id IS NOT NULL THEN 1 ELSE 0 END AS is_read
            FROM seller_messages m
            LEFT JOIN broadcast_reads br ON br.broadcast_id = m.id AND br.user_id = :uid
            WHERE m.router_id = :rid
              AND m.is_broadcast = 1
              AND m.target_role IN {$rFilter}
            ORDER BY m.id DESC
            LIMIT {$limit}
        ");
        $st->execute([
            ':uid' => $userId,
            ':rid' => max(1, $routerId),
        ]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }
}

if (!function_exists('sellerChatForSeller')) {
    /**
     * Ambil chat 1-on-1 + broadcast untuk halaman Seller.
     */
    function sellerChatForSeller(int $routerId, int $sellerId, bool $markRead = false, int $limit = 60): array
    {
        $pdo = db();
        sellerChatEnsureTable($pdo);
        $rid   = max(1, $routerId);
        $limit = max(10, min(150, $limit));

        if ($markRead) {
            $pdo->prepare("
                UPDATE seller_messages
                SET is_read_by_seller = 1
                WHERE router_id = :rid AND seller_id = :sid AND is_broadcast = 0 AND is_read_by_seller = 0
            ")->execute([':rid' => $rid, ':sid' => $sellerId]);

            $pdo->prepare("
                INSERT OR IGNORE INTO broadcast_reads (broadcast_id, user_id, read_at)
                SELECT id, :uid, datetime('now', '+7 hours')
                FROM seller_messages
                WHERE router_id = :rid AND is_broadcast = 1 AND target_role IN ('seller', 'all')
            ")->execute([':uid' => $sellerId, ':rid' => $rid]);
        }

        $stMsg = $pdo->prepare("
            SELECT id, sender_id, sender_role, sender_name, message, is_read_by_seller, created_at
            FROM seller_messages
            WHERE router_id = :rid AND seller_id = :sid AND is_broadcast = 0
            ORDER BY id DESC
            LIMIT {$limit}
        ");
        $stMsg->execute([':rid' => $rid, ':sid' => $sellerId]);
        $messages = array_reverse($stMsg->fetchAll(PDO::FETCH_ASSOC) ?: []);

        $broadcasts = sellerChatBroadcastsForUser($rid, $sellerId, 'seller', 15);

        $stUnr = $pdo->prepare("
            SELECT COUNT(*) FROM seller_messages
            WHERE router_id = :rid AND seller_id = :sid AND is_broadcast = 0 AND sender_role = 'admin' AND is_read_by_seller = 0
        ");
        $stUnr->execute([':rid' => $rid, ':sid' => $sellerId]);
        $unreadDirect = (int) $stUnr->fetchColumn();

        $unreadBroadcast = 0;
        foreach ($broadcasts as $b) {
            if ((int) ($b['is_read'] ?? 0) === 0) {
                $unreadBroadcast++;
            }
        }

        return [
            'messages'         => $messages,
            'broadcasts'       => $broadcasts,
            'unread_direct'    => $unreadDirect,
            'unread_broadcast' => $unreadBroadcast,
            'unread_total'     => $unreadDirect + $unreadBroadcast,
        ];
    }
}

if (!function_exists('sellerChatUnreadForSeller')) {
    function sellerChatUnreadForSeller(int $routerId, int $sellerId): int
    {
        try {
            $pdo = db();
            sellerChatEnsureTable($pdo);
            $rid = max(1, $routerId);

            $st1 = $pdo->prepare("
                SELECT COUNT(*) FROM seller_messages
                WHERE router_id = :rid AND seller_id = :sid AND is_broadcast = 0 AND sender_role = 'admin' AND is_read_by_seller = 0
            ");
            $st1->execute([':rid' => $rid, ':sid' => $sellerId]);
            $c1 = (int) $st1->fetchColumn();

            $st2 = $pdo->prepare("
                SELECT COUNT(*) FROM seller_messages m
                LEFT JOIN broadcast_reads br ON br.broadcast_id = m.id AND br.user_id = :uid
                WHERE m.router_id = :rid AND m.is_broadcast = 1 AND m.target_role IN ('seller', 'all') AND br.user_id IS NULL
            ");
            $st2->execute([':uid' => $sellerId, ':rid' => $rid]);
            $c2 = (int) $st2->fetchColumn();

            return $c1 + $c2;
        } catch (Throwable) {
            return 0;
        }
    }
}

if (!function_exists('sellerChatAdminInbox')) {
    function sellerChatAdminInbox(int $routerId): array
    {
        $pdo = db();
        sellerChatEnsureTable($pdo);
        $rid = max(1, $routerId);

        $stSel = $pdo->prepare("
            SELECT id, username, phone, is_active
            FROM users
            WHERE role = 'seller' AND router_id = :rid
            ORDER BY is_active DESC, username ASC
        ");
        $stSel->execute([':rid' => $rid]);
        $sellers = $stSel->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $stMeta = $pdo->prepare("
            SELECT seller_id,
                   SUM(CASE WHEN sender_role = 'seller' AND is_read_by_admin = 0 THEN 1 ELSE 0 END) AS unread_cnt,
                   MAX(id) AS last_id
            FROM seller_messages
            WHERE router_id = :rid AND is_broadcast = 0 AND seller_id > 0
            GROUP BY seller_id
        ");
        $stMeta->execute([':rid' => $rid]);
        $metaBySid = [];
        $lastIds   = [];
        foreach ($stMeta->fetchAll(PDO::FETCH_ASSOC) ?: [] as $m) {
            $sid = (int) $m['seller_id'];
            $lid = (int) $m['last_id'];
            $metaBySid[$sid] = [
                'unread'  => (int) ($m['unread_cnt'] ?? 0),
                'last_id' => $lid,
            ];
            if ($lid > 0) {
                $lastIds[] = $lid;
            }
        }

        $lastMsgById = [];
        if ($lastIds) {
            $ph = implode(',', array_fill(0, count($lastIds), '?'));
            $stLast = $pdo->prepare("SELECT id, message, sender_role, created_at FROM seller_messages WHERE id IN ({$ph})");
            $stLast->execute($lastIds);
            foreach ($stLast->fetchAll(PDO::FETCH_ASSOC) ?: [] as $lm) {
                $lastMsgById[(int) $lm['id']] = $lm;
            }
        }

        $totalUnread = 0;
        $list = [];
        foreach ($sellers as $s) {
            $sid  = (int) $s['id'];
            $meta = $metaBySid[$sid] ?? ['unread' => 0, 'last_id' => 0];
            $lm   = $lastMsgById[$meta['last_id']] ?? null;
            $totalUnread += $meta['unread'];
            $list[] = [
                'id'           => $sid,
                'username'     => (string) $s['username'],
                'phone'        => (string) ($s['phone'] ?? ''),
                'is_active'    => (int) ($s['is_active'] ?? 1),
                'unread'       => $meta['unread'],
                'last_message' => $lm ? (string) $lm['message'] : '',
                'last_sender'  => $lm ? (string) $lm['sender_role'] : '',
                'last_at'      => $lm ? (string) $lm['created_at'] : '',
            ];
        }

        usort($list, static function (array $a, array $b): int {
            if ($a['unread'] !== $b['unread']) {
                return $b['unread'] <=> $a['unread'];
            }
            if ($a['last_at'] !== $b['last_at']) {
                return strcmp($b['last_at'], $a['last_at']);
            }
            return strcasecmp($a['username'], $b['username']);
        });

        $stBc = $pdo->prepare("
            SELECT id, target_role, sender_name, message, created_at
            FROM seller_messages
            WHERE router_id = :rid AND is_broadcast = 1
            ORDER BY id DESC
            LIMIT 20
        ");
        $stBc->execute([':rid' => $rid]);
        $broadcasts = $stBc->fetchAll(PDO::FETCH_ASSOC) ?: [];

        return [
            'sellers'      => $list,
            'total_unread' => $totalUnread,
            'broadcasts'   => $broadcasts,
        ];
    }
}

if (!function_exists('sellerChatAdminThread')) {
    function sellerChatAdminThread(int $routerId, int $sellerId, bool $markRead = true, int $limit = 80): array
    {
        $pdo = db();
        sellerChatEnsureTable($pdo);
        $rid   = max(1, $routerId);
        $limit = max(10, min(200, $limit));

        if ($markRead && $sellerId > 0) {
            $pdo->prepare("
                UPDATE seller_messages
                SET is_read_by_admin = 1
                WHERE router_id = :rid AND seller_id = :sid AND is_broadcast = 0 AND sender_role = 'seller' AND is_read_by_admin = 0
            ")->execute([':rid' => $rid, ':sid' => $sellerId]);
        }

        $st = $pdo->prepare("
            SELECT id, sender_id, sender_role, sender_name, message, is_read_by_admin, is_read_by_seller, created_at
            FROM seller_messages
            WHERE router_id = :rid AND seller_id = :sid AND is_broadcast = 0
            ORDER BY id DESC
            LIMIT {$limit}
        ");
        $st->execute([':rid' => $rid, ':sid' => $sellerId]);
        return array_reverse($st->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }
}
