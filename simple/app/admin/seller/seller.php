<?php
/**
 * ==========================================================================
 * seller.php — Manajemen Seller, Saldo & Riwayat Top Up (Admin)
 * Path    : simple/app/admin/seller/seller.php
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';
require_once __DIR__ . '/../../../../db/db.php';
require_once __DIR__ . '/../../../../db/routers.php';

session_ensure();

if (($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ' . URL_LOGIN);
    exit;
}

$pdo = routerEnsureSchema(db());
$activeRouterId = defined('ROUTER_ID') && (int) ROUTER_ID > 0
    ? (int) ROUTER_ID
    : (int) ($_SESSION['active_router_id'] ?? $_SESSION['assigned_router_id'] ?? 1);
if ($activeRouterId <= 0) {
    $activeRouterId = 1;
}

// Pastikan tabel log seller tersedia
try {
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
} catch (Throwable $e) {
    error_log('admin seller ensure topup_logs: ' . $e->getMessage());
}

if (empty($_SESSION['seller_csrf'])) {
    $_SESSION['seller_csrf'] = bin2hex(random_bytes(32));
}
$csrfToken = (string) $_SESSION['seller_csrf'];

function slEsc(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function slRupiah(int|float|string|null $amount): string
{
    return 'Rp ' . number_format((int) $amount, 0, ',', '.');
}

function slWaLink(string $phone, string $username, int $balance): string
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
    $msg = "Halo {$username}, info saldo Seller DOiTWiFi saat ini: " . slRupiah($balance) . ".";
    return 'https://wa.me/' . $digits . '?text=' . rawurlencode($msg);
}

function slRedirect(string $message, string $type = 'success'): void
{
    $_SESSION['seller_flash'] = [
        'message' => $message,
        'type'    => $type,
    ];
    header('Location: ' . strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?'));
    exit;
}

function slPost(string $key): string
{
    return trim((string) ($_POST[$key] ?? ''));
}

/* ---------- HANDLER POST (ADD / EDIT / TOPUP / TOGGLE / DELETE) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrfToken, $csrf)) {
        slRedirect('Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.', 'error');
    }

    $action = slPost('action');

    try {
        if ($action === 'add') {
            $username = slPost('username');
            $password = (string) ($_POST['password'] ?? '');
            $phone    = slPost('phone');
            $telegram = slPost('telegram');
            $chatId   = slPost('chat_id');
            $balance  = filter_var($_POST['balance'] ?? '0', FILTER_VALIDATE_INT);

            if ($username === '' || $password === '') {
                throw new RuntimeException('Username dan password wajib diisi.');
            }
            if (strlen($password) < 6) {
                throw new RuntimeException('Password minimal 6 karakter.');
            }
            if ($balance === false || $balance < 0) {
                throw new RuntimeException('Saldo awal harus berupa angka 0 atau lebih.');
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare(
                'INSERT INTO users
                    (username, password_hash, role, phone, telegram, chat_id, balance, is_active, router_id)
                 VALUES
                    (:username, :password_hash, "seller", :phone, :telegram, :chat_id, :balance, 1, :rid)'
            );
            $stmt->execute([
                ':username'      => $username,
                ':password_hash' => password_hash($password, PASSWORD_DEFAULT),
                ':phone'         => $phone,
                ':telegram'      => $telegram,
                ':chat_id'       => $chatId,
                ':balance'       => $balance,
                ':rid'           => $activeRouterId,
            ]);
            $newId = (int) $pdo->lastInsertId();

            if ($balance > 0 && $newId > 0) {
                $pdo->prepare(
                    'INSERT INTO topup_logs (user_id, seller_name, amount, balance_after, message, is_read, created_at)
                     VALUES (:uid, :name, :amt, :bal, :msg, 0, datetime(\'now\', \'+7 hours\'))'
                )->execute([
                    ':uid'  => $newId,
                    ':name' => $username,
                    ':amt'  => $balance,
                    ':bal'  => $balance,
                    ':msg'  => 'Saldo awal pendaftaran seller',
                ]);
            }

            $pdo->commit();
            slRedirect("Seller \"{$username}\" berhasil ditambahkan.");
        }

        if ($action === 'edit') {
            $id       = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
            $username = slPost('username');
            $password = (string) ($_POST['password'] ?? '');
            $phone    = slPost('phone');
            $telegram = slPost('telegram');
            $chatId   = slPost('chat_id');
            $isActive = isset($_POST['is_active']) && $_POST['is_active'] === '1' ? 1 : 0;

            if (!$id || $username === '') {
                throw new RuntimeException('Data seller tidak valid.');
            }
            if ($password !== '' && strlen($password) < 6) {
                throw new RuntimeException('Password baru minimal 6 karakter.');
            }

            if ($password !== '') {
                $stmt = $pdo->prepare(
                    'UPDATE users
                     SET username = :username, password_hash = :password_hash,
                         phone = :phone, telegram = :telegram, chat_id = :chat_id, is_active = :active
                     WHERE id = :id AND role = "seller" AND router_id = :rid'
                );
                $stmt->execute([
                    ':username'      => $username,
                    ':password_hash' => password_hash($password, PASSWORD_DEFAULT),
                    ':phone'         => $phone,
                    ':telegram'      => $telegram,
                    ':chat_id'       => $chatId,
                    ':active'        => $isActive,
                    ':id'            => $id,
                    ':rid'           => $activeRouterId,
                ]);
            } else {
                $stmt = $pdo->prepare(
                    'UPDATE users
                     SET username = :username, phone = :phone,
                         telegram = :telegram, chat_id = :chat_id, is_active = :active
                     WHERE id = :id AND role = "seller" AND router_id = :rid'
                );
                $stmt->execute([
                    ':username' => $username,
                    ':phone'    => $phone,
                    ':telegram' => $telegram,
                    ':chat_id'  => $chatId,
                    ':active'   => $isActive,
                    ':id'       => $id,
                    ':rid'      => $activeRouterId,
                ]);
            }

            slRedirect("Data seller \"{$username}\" berhasil diperbarui.");
        }

        if ($action === 'toggle_status') {
            $id     = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
            $target = ($_POST['target_active'] ?? '1') === '1' ? 1 : 0;
            if (!$id) {
                throw new RuntimeException('ID seller tidak valid.');
            }
            $st = $pdo->prepare('UPDATE users SET is_active = :a WHERE id = :id AND role = "seller" AND router_id = :rid');
            $st->execute([':a' => $target, ':id' => $id, ':rid' => $activeRouterId]);
            slRedirect($target === 1 ? 'Akun seller diaktifkan kembali.' : 'Akun seller dinonaktifkan.');
        }

        if ($action === 'delete') {
            $id = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
            if (!$id) {
                throw new RuntimeException('ID seller tidak valid.');
            }
            $st = $pdo->prepare('DELETE FROM users WHERE id = :id AND role = "seller" AND router_id = :rid');
            $st->execute([':id' => $id, ':rid' => $activeRouterId]);
            if ($st->rowCount() > 0) {
                slRedirect('Seller berhasil dihapus.');
            }
            slRedirect('Seller tidak ditemukan pada router ini.', 'error');
        }

        if ($action === 'topup') {
            $id      = filter_var($_POST['id'] ?? null, FILTER_VALIDATE_INT);
            $mode    = slPost('mode') === 'deduct' ? 'deduct' : 'add';
            $amount  = filter_var($_POST['amount'] ?? null, FILTER_VALIDATE_INT);
            $message = slPost('message');

            if (!$id || $amount === false || $amount < 1) {
                throw new RuntimeException('ID seller atau nominal saldo tidak valid.');
            }

            $pdo->beginTransaction();

            $stmt = $pdo->prepare('SELECT id, username, balance FROM users WHERE id = :id AND role = "seller" AND router_id = :rid LIMIT 1');
            $stmt->execute([':id' => $id, ':rid' => $activeRouterId]);
            $seller = $stmt->fetch(PDO::FETCH_ASSOC);

            if (!$seller) {
                throw new RuntimeException('Seller tidak ditemukan pada router ini.');
            }

            $curBal = (int) $seller['balance'];
            $delta  = $mode === 'deduct' ? -$amount : $amount;
            $newBal = $curBal + $delta;

            if ($newBal < 0) {
                throw new RuntimeException('Saldo seller tidak mencukupi untuk pemotongan ' . slRupiah($amount) . '.');
            }

            $pdo->prepare('UPDATE users SET balance = :b WHERE id = :id AND role = "seller" AND router_id = :rid')
                ->execute([':b' => $newBal, ':id' => $id, ':rid' => $activeRouterId]);

            $logNote = $message !== '' ? $message : ($mode === 'deduct' ? 'Koreksi / potong saldo oleh admin' : 'Top up saldo oleh admin');
            $pdo->prepare(
                'INSERT INTO topup_logs (user_id, seller_name, amount, balance_after, message, is_read, created_at)
                 VALUES (:uid, :name, :amt, :bal, :msg, 0, datetime(\'now\', \'+7 hours\'))'
            )->execute([
                ':uid'  => $id,
                ':name' => (string) $seller['username'],
                ':amt'  => $delta,
                ':bal'  => $newBal,
                ':msg'  => $logNote,
            ]);

            $pdo->commit();

            $verb = $mode === 'deduct' ? 'Potong saldo' : 'Top up';
            slRedirect(sprintf(
                '%s %s untuk %s berhasil. Saldo baru: %s.',
                $verb,
                slRupiah($amount),
                (string) $seller['username'],
                slRupiah($newBal)
            ));
        }

        throw new RuntimeException('Aksi tidak dikenal.');
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($ex instanceof PDOException && str_contains(strtolower($ex->getMessage()), 'unique')) {
            slRedirect('Username sudah digunakan oleh akun lain.', 'error');
        }
        slRedirect($ex->getMessage(), 'error');
    }
}

/* ---------- AMBIL DATA SELLER, PERFORMA & RIWAYAT TOP UP ---------- */
$flash = $_SESSION['seller_flash'] ?? null;
unset($_SESSION['seller_flash']);

$stSellers = $pdo->prepare(
    'SELECT id, username, phone, telegram, chat_id, balance, is_active, created_at
     FROM users
     WHERE role = "seller" AND router_id = :rid
     ORDER BY is_active DESC, balance DESC, id DESC'
);
$stSellers->execute([':rid' => $activeRouterId]);
$sellers = $stSellers->fetchAll(PDO::FETCH_ASSOC);

$sellerLoginMap = [];
try {
    require_once __DIR__ . '/../../../../db/login_tracker.php';
    $sellerLoginMap = loginTrackerLatestMap(array_column($sellers, 'id'));
} catch (Throwable) {
    $sellerLoginMap = [];
}

// Performa voucher bulan ini per seller milik router aktif
$monthPrefix   = date('Y-m') . '%';
$perfByUser    = [];
$monthVcTotal  = 0;
$monthOmset    = 0;
try {
    $stPerf = $pdo->prepare(
        'SELECT l.user_id, COUNT(*) AS vc_cnt, COALESCE(SUM(l.sell_price), 0) AS omset, COALESCE(SUM(l.profit), 0) AS profit
         FROM seller_voucher_logs l
         INNER JOIN users u ON u.id = l.user_id
         WHERE l.created_at LIKE :m AND u.role = "seller" AND u.router_id = :rid
         GROUP BY l.user_id'
    );
    $stPerf->execute([':m' => $monthPrefix, ':rid' => $activeRouterId]);
    foreach ($stPerf->fetchAll(PDO::FETCH_ASSOC) as $pr) {
        $uid = (int) $pr['user_id'];
        $perfByUser[$uid] = [
            'cnt'    => (int) $pr['vc_cnt'],
            'omset'  => (int) $pr['omset'],
            'profit' => (int) $pr['profit'],
        ];
        $monthVcTotal += (int) $pr['vc_cnt'];
        $monthOmset   += (int) $pr['omset'];
    }
} catch (Throwable) {
    // tabel seller_voucher_logs belum pernah dibuat
}

// Riwayat top up terbaru khusus seller milik router aktif
$topupLogs     = [];
$monthTopupSum = 0;
try {
    $stTop = $pdo->prepare(
        'SELECT t.id, t.user_id, t.seller_name, t.amount, t.balance_after, t.message, t.is_read, t.created_at
         FROM topup_logs t
         INNER JOIN users u ON u.id = t.user_id
         WHERE u.router_id = :rid
         ORDER BY t.id DESC
         LIMIT 50'
    );
    $stTop->execute([':rid' => $activeRouterId]);
    $topupLogs = $stTop->fetchAll(PDO::FETCH_ASSOC);

    $stTm = $pdo->prepare(
        'SELECT COALESCE(SUM(t.amount), 0)
         FROM topup_logs t
         INNER JOIN users u ON u.id = t.user_id
         WHERE t.amount > 0 AND t.created_at LIKE :m AND u.router_id = :rid'
    );
    $stTm->execute([':m' => $monthPrefix, ':rid' => $activeRouterId]);
    $monthTopupSum = (int) $stTm->fetchColumn();
} catch (Throwable) {
    // abaikan jika kosong
}

$totalSellers  = count($sellers);
$activeCount   = 0;
$inactiveCount = 0;
$lowBalCount   = 0;
$totalBalance  = 0;

foreach ($sellers as $s) {
    $bal = (int) ($s['balance'] ?? 0);
    $act = (int) ($s['is_active'] ?? 0) === 1;
    $totalBalance += $bal;
    if ($act) {
        $activeCount++;
        if ($bal < 50000) {
            $lowBalCount++;
        }
    } else {
        $inactiveCount++;
    }
}

$pageTitle = 'Manajemen Seller';
$bodyClass = 'light';

$pageCss = 'css/admin-seller.css';
include __DIR__ . '/../../../partials/layout.php';
?>

<header class="sl-topbar">
    <h1>👥 Manajemen Seller</h1>
    <div class="sl-nav">
        <button type="button" class="sl-pill active" id="tabBtnSellers" onclick="switchTab('sellers')">👥 Seller (<?= $totalSellers ?>)</button>
        <button type="button" class="sl-pill" id="tabBtnLogs" onclick="switchTab('logs')">📜 Riwayat Top Up (<?= count($topupLogs) ?>)</button>
        <button type="button" class="sl-pill" id="tabBtnChat" onclick="switchTab('chat')">💬 Chat Seller <span id="adm-chat-badge" class="badge badge-danger ml-1" style="display:none;">0</span></button>
        <button type="button" class="sl-pill" onclick="openBroadcastModal()">📢 Broadcast</button>
        <button type="button" class="sl-pill primary" onclick="openAddModal()">＋ Tambah Seller</button>
    </div>
</header>

<div class="sl-wrap">
    <?php if ($flash): ?>
        <div class="sl-alert <?= $flash['type'] === 'success' ? 'success' : 'error' ?>" role="alert">
            <?= $flash['type'] === 'success' ? '✅ ' : '⚠️ ' ?><?= slEsc($flash['message']) ?>
        </div>
    <?php endif; ?>

    <!-- 4 KARTU KPI -->
    <section class="kpi-grid">
        <button type="button" class="kpi-card c-bal" onclick="switchTab('logs')">
            <div class="kpi-lbl">Total Saldo Seller</div>
            <div class="kpi-val"><?= slEsc(slRupiah($totalBalance)) ?></div>
            <div class="kpi-sub">Top up bulan ini: <?= slEsc(slRupiah($monthTopupSum)) ?></div>
        </button>

        <button type="button" class="kpi-card c-all" onclick="switchTab('sellers'); setSellerFilter('all')">
            <div class="kpi-lbl">Total Seller</div>
            <div class="kpi-val"><?= $totalSellers ?></div>
            <div class="kpi-sub"><?= $activeCount ?> aktif · <?= $inactiveCount ?> nonaktif</div>
        </button>

        <div class="kpi-card c-vc" style="cursor:default;">
            <div class="kpi-lbl">Voucher Bulan Ini</div>
            <div class="kpi-val"><?= number_format($monthVcTotal, 0, ',', '.') ?></div>
            <div class="kpi-sub">Omset: <?= slEsc(slRupiah($monthOmset)) ?></div>
        </div>

        <button type="button" class="kpi-card c-low" onclick="switchTab('sellers'); setSellerFilter('low')">
            <div class="kpi-lbl">Saldo &lt; Rp 50rb</div>
            <div class="kpi-val"><?= $lowBalCount ?></div>
            <div class="kpi-sub"><?= $lowBalCount > 0 ? 'Seller aktif perlu top up' : 'Semua saldo aman' ?></div>
        </button>
    </section>

    <!-- TAB 1: DAFTAR SELLER -->
    <section class="sl-panel tab-pane-box" id="paneSellers">
        <div class="sl-toolbar">
            <input type="search" id="q" class="sl-input" placeholder="🔍 Cari username seller, No. WA, Telegram, atau Chat ID..." autocomplete="off">
            <div class="sl-nav">
                <button type="button" class="sl-pill active" data-sf="all">Semua (<?= $totalSellers ?>)</button>
                <button type="button" class="sl-pill" data-sf="active">Aktif (<?= $activeCount ?>)</button>
                <button type="button" class="sl-pill" data-sf="low">Saldo Rendah (<?= $lowBalCount ?>)</button>
                <button type="button" class="sl-pill" data-sf="inactive">Nonaktif (<?= $inactiveCount ?>)</button>
            </div>
        </div>

        <div class="sl-table-wrap">
            <table class="sl-table">
                <thead>
                    <tr>
                        <th>Seller</th>
                        <th>Kontak WA</th>
                        <th>Saldo</th>
                        <th>Bulan Ini</th>
                        <th>Status</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($sellers as $s):
                        $sid      = (int) $s['id'];
                        $bal      = (int) ($s['balance'] ?? 0);
                        $isAct    = (int) ($s['is_active'] ?? 0) === 1;
                        $isLow    = $isAct && $bal < 50000;
                        $perf     = $perfByUser[$sid] ?? ['cnt' => 0, 'omset' => 0, 'profit' => 0];
                        $waHref   = slWaLink((string) ($s['phone'] ?? ''), (string) $s['username'], $bal);
                        $initial  = strtoupper(substr((string) ($s['username'] ?? 'S'), 0, 2));
                        $editJson = [
                            'id'        => $sid,
                            'username'  => (string) $s['username'],
                            'phone'     => (string) ($s['phone'] ?? ''),
                            'telegram'  => (string) ($s['telegram'] ?? ''),
                            'chat_id'   => (string) ($s['chat_id'] ?? ''),
                            'is_active' => $isAct ? 1 : 0,
                        ];
                    ?>
                        <tr class="sl-row"
                            data-active="<?= $isAct ? 'yes' : 'no' ?>"
                            data-low="<?= $isLow ? 'yes' : 'no' ?>"
                            data-search="<?= slEsc(strtolower(($s['username'] ?? '') . ' ' . ($s['phone'] ?? '') . ' ' . ($s['telegram'] ?? '') . ' ' . ($s['chat_id'] ?? ''))) ?>">
                            <td>
                                <div class="seller-cell" onclick="openUserLoginInfo(<?= $sid ?>)" style="cursor:pointer;" title="Klik untuk info perangkat HP, IP &amp; lokasi login">
                                    <span class="avatar-badge"><?= slEsc($initial) ?></span>
                                    <div>
                                        <span class="u-name"><?= slEsc($s['username']) ?> <span style="font-size:11px;opacity:.75;">📱</span></span>
                                        <span class="u-meta">
                                            #<?= $sid ?>
                                            <?= !empty($s['telegram']) ? ' · TG: ' . slEsc($s['telegram']) : '' ?>
                                            <?= !empty($s['chat_id']) ? ' · ID: ' . slEsc($s['chat_id']) : '' ?>
                                        </span>
                                        <?php $sLog = $sellerLoginMap[$sid] ?? null; if ($sLog): ?>
                                        <span class="u-meta" style="color:#2563eb;">
                                            📍 <?= slEsc($sLog['location'] ?: $sLog['ip_address']) ?> · 📱 <?= slEsc($sLog['device_name'] ?: '-') ?>
                                        </span>
                                        <?php endif; ?>
                                    </div>
                                </div>
                            </td>
                            <td>
                                <?php if (!empty($s['phone'])): ?>
                                    <span style="font-family:monospace;font-size:.81rem;display:block;"><?= slEsc($s['phone']) ?></span>
                                    <?php if ($waHref !== ''): ?>
                                        <a class="btn-act btn-wa" href="<?= slEsc($waHref) ?>" target="_blank" rel="noopener noreferrer">💬 WA</a>
                                    <?php endif; ?>
                                <?php else: ?>
                                    <span style="color:var(--sl-muted);">-</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <span class="bal-val <?= $isLow ? 'bal-low' : '' ?>"><?= slEsc(slRupiah($bal)) ?></span>
                                <?php if ($isLow): ?>
                                    <span class="u-meta" style="color:#d97706;">Saldo rendah</span>
                                <?php endif; ?>
                            </td>
                            <td style="white-space:nowrap;">
                                <span style="font-weight:700;display:block;"><?= $perf['cnt'] ?> voucher</span>
                                <span class="u-meta">Omset: <?= slEsc(slRupiah($perf['omset'])) ?></span>
                            </td>
                            <td>
                                <?php if ($isAct): ?>
                                    <span class="st-pill on">✔ Aktif</span>
                                <?php else: ?>
                                    <span class="st-pill off">⛔ Nonaktif</span>
                                <?php endif; ?>
                            </td>
                            <td>
                                <div class="act-row">
                                    <button type="button" class="btn-act" style="background:#eff6ff;border-color:#93c5fd;color:#1d4ed8;"
                                            onclick="openSellerChat(<?= $sid ?>)">
                                        💬 Chat
                                    </button>
                                    <button type="button" class="btn-act btn-topup"
                                            onclick='openTopupModal(<?= $sid ?>, <?= htmlspecialchars((string) json_encode((string) $s["username"]), ENT_QUOTES, "UTF-8") ?>, <?= $bal ?>)'>
                                        💰 Top Up
                                    </button>
                                    <button type="button" class="btn-act btn-ed"
                                            onclick='openEditModal(<?= htmlspecialchars((string) json_encode($editJson, JSON_UNESCAPED_UNICODE), ENT_QUOTES, "UTF-8") ?>)'>
                                        ✏️ Edit
                                    </button>
                                    <form method="post" class="act-form"
                                          data-title="<?= $isAct ? 'Nonaktifkan Seller?' : 'Aktifkan Seller?' ?>"
                                          data-text="<?= $isAct ? 'Seller tidak akan bisa login selama dinonaktifkan.' : 'Aktifkan kembali akun seller ini?' ?>"
                                          data-confirm="Ya, Lanjutkan"
                                          data-color="<?= $isAct ? '#d97706' : '#16a34a' ?>">
                                        <input type="hidden" name="csrf_token" value="<?= slEsc($csrfToken) ?>">
                                        <input type="hidden" name="action" value="toggle_status">
                                        <input type="hidden" name="id" value="<?= $sid ?>">
                                        <input type="hidden" name="target_active" value="<?= $isAct ? '0' : '1' ?>">
                                        <button type="submit" class="btn-act btn-tog" title="<?= $isAct ? 'Nonaktifkan' : 'Aktifkan' ?>">
                                            <?= $isAct ? '⏸' : '▶' ?>
                                        </button>
                                    </form>
                                    <form method="post" class="act-form"
                                          data-title="Hapus Seller?"
                                          data-text="Akun seller <?= slEsc($s['username']) ?> akan dihapus permanen."
                                          data-confirm="Ya, Hapus"
                                          data-color="#e11d48">
                                        <input type="hidden" name="csrf_token" value="<?= slEsc($csrfToken) ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= $sid ?>">
                                        <button type="submit" class="btn-act btn-del" title="Hapus seller">🗑️</button>
                                    </form>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <tr id="emptyRow" style="<?= count($sellers) > 0 ? 'display:none;' : '' ?>">
                        <td colspan="6" class="empty-cell">Belum ada data seller yang sesuai filter.</td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    <!-- TAB 2: RIWAYAT TOP UP -->
    <section class="sl-panel tab-pane-box" id="paneLogs" hidden>
        <div class="sl-toolbar">
            <strong style="font-size:.9rem;">📜 50 Riwayat Top Up &amp; Koreksi Saldo Terbaru</strong>
            <button type="button" class="sl-pill" onclick="switchTab('sellers')">← Kembali ke Daftar Seller</button>
        </div>

        <div class="sl-table-wrap">
            <table class="sl-table">
                <thead>
                    <tr>
                        <th>Waktu</th>
                        <th>Seller</th>
                        <th>Nominal</th>
                        <th>Saldo Akhir</th>
                        <th>Catatan</th>
                        <th>Notif</th>
                    </tr>
                </thead>
                <tbody>
                    <?php if (!$topupLogs): ?>
                        <tr><td colspan="6" class="empty-cell">Belum ada riwayat top up saldo.</td></tr>
                    <?php else: ?>
                        <?php foreach ($topupLogs as $lg):
                            $amt = (int) ($lg['amount'] ?? 0);
                            $isNeg = $amt < 0;
                        ?>
                            <tr>
                                <td style="white-space:nowrap;font-size:.8rem;color:var(--sl-muted);"><?= slEsc($lg['created_at']) ?></td>
                                <td><strong><?= slEsc($lg['seller_name']) ?></strong></td>
                                <td style="font-weight:800;white-space:nowrap;color:<?= $isNeg ? '#e11d48' : '#16a34a' ?>;">
                                    <?= $isNeg ? '-' : '+' ?><?= slEsc(slRupiah(abs($amt))) ?>
                                </td>
                                <td style="font-weight:700;white-space:nowrap;"><?= slEsc(slRupiah($lg['balance_after'])) ?></td>
                                <td style="font-size:.82rem;color:var(--sl-muted);"><?= slEsc($lg['message'] ?: '-') ?></td>
                                <td>
                                    <?php if ((int) ($lg['is_read'] ?? 0) === 1): ?>
                                        <span class="st-pill on">Dibaca</span>
                                    <?php else: ?>
                                        <span class="st-pill new">Baru</span>
                                    <?php endif; ?>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </section>

    <!-- TAB 3: CHAT SELLER & BROADCAST ADMIN -->
    <section class="sl-panel tab-pane-box" id="paneChat" hidden>
        <div class="sl-toolbar" style="margin-bottom:12px;">
            <strong style="font-size:.95rem;">💬 Chat Seller &amp; Broadcast Pengumuman</strong>
            <div class="sl-nav">
                <button type="button" class="sl-pill primary" onclick="openBroadcastModal()">📢 Kirim Broadcast</button>
                <button type="button" class="sl-pill" onclick="loadAdminInbox()">🔄 Refresh</button>
            </div>
        </div>

        <div class="row">
            <div class="col-md-4 mb-3">
                <div class="card border-0 shadow-sm" style="border-radius:12px;overflow:hidden;">
                    <div class="card-header bg-white font-weight-bold py-2">👥 Daftar Seller</div>
                    <div id="adm-chat-sellers" style="max-height:420px;overflow-y:auto;"></div>
                </div>
            </div>
            <div class="col-md-8 mb-3">
                <div class="card border-0 shadow-sm" style="border-radius:12px;overflow:hidden;">
                    <div class="card-header bg-white d-flex justify-content-between align-items-center py-2">
                        <span class="font-weight-bold" id="adm-chat-title">Pilih seller untuk memulai chat</span>
                    </div>
                    <div id="adm-chat-messages" style="height:320px;overflow-y:auto;padding:12px;background:#f8fafc;display:flex;flex-direction:column;gap:8px;">
                        <div class="text-center text-muted small m-auto">Pilih salah satu seller di sebelah kiri atau klik tombol <b>💬 Chat</b> di tabel seller.</div>
                    </div>
                    <form id="adm-chat-form" class="card-footer bg-white d-flex" style="gap:8px;">
                        <input type="text" id="adm-chat-input" class="form-control form-control-sm" placeholder="Ketik balasan ke seller..." disabled>
                        <button type="submit" id="adm-chat-send" class="btn btn-primary btn-sm font-weight-bold text-nowrap" disabled>Kirim ➤</button>
                    </form>
                </div>

                <div class="card border-0 shadow-sm mt-3" style="border-radius:12px;overflow:hidden;">
                    <div class="card-header bg-white font-weight-bold py-2">📢 Riwayat Broadcast Admin</div>
                    <div id="adm-broadcast-list" class="p-3" style="max-height:200px;overflow-y:auto;display:flex;flex-direction:column;gap:8px;">
                        <div class="text-muted small">Belum ada broadcast yang dikirim.</div>
                    </div>
                </div>
            </div>
        </div>
    </section>
</div>

<!-- MODAL BROADCAST ADMIN -->
<div class="modal fade" id="modalBroadcast" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <form id="adm-broadcast-form" class="modal-content" autocomplete="off">
            <div class="modal-header py-3">
                <h5 class="modal-title" style="font-weight:800;font-size:1rem;">📢 Kirim Broadcast Pengumuman</h5>
                <button type="button" class="close" data-dismiss="modal" style="color:var(--sl-muted);"><span>&times;</span></button>
            </div>
            <div class="modal-body">
                <div class="form-group">
                    <label for="bc-target" class="small font-weight-bold">Target Penerima</label>
                    <select id="bc-target" class="form-control">
                        <option value="seller">🏪 Semua Seller</option>
                        <option value="teknisi">🛠️ Semua Teknisi / User</option>
                        <option value="all">🌐 Semua (Seller &amp; Teknisi)</option>
                    </select>
                </div>
                <div class="form-group mb-0">
                    <label for="bc-message" class="small font-weight-bold">Isi Pesan Pengumuman *</label>
                    <textarea id="bc-message" class="form-control" rows="4" required maxlength="2000" placeholder="Tulis pengumuman harga, promo, atau info gangguan..."></textarea>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-secondary" data-dismiss="modal">Batal</button>
                <button type="submit" id="bc-submit" class="btn btn-sm btn-primary font-weight-bold px-3">📢 Kirim Broadcast</button>
            </div>
        </form>
    </div>
</div>

<script>
window.ADMIN_SELLER_CHAT_CFG = {
    apiUrl: <?= json_encode(URL_API_SELLER_CHAT, JSON_UNESCAPED_SLASHES) ?>,
    csrf:   <?= json_encode($csrfToken) ?>
};
</script>

<!-- MODAL TAMBAH SELLER -->
<div class="modal fade" id="modalAdd" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <form method="post" class="modal-content" autocomplete="off">
            <div class="modal-header py-3">
                <h5 class="modal-title" style="font-weight:800;font-size:1rem;">➕ Tambah Seller Baru</h5>
                <button type="button" class="close" data-dismiss="modal" style="color:var(--sl-muted);"><span>&times;</span></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= slEsc($csrfToken) ?>">
                <input type="hidden" name="action" value="add">

                <div class="form-row">
                    <div class="col-6 form-group">
                        <label for="add-username">Username *</label>
                        <input id="add-username" name="username" class="form-control" required maxlength="100" placeholder="Contoh: warung_budi">
                    </div>
                    <div class="col-6 form-group">
                        <label for="add-password">Password * <small>(min 6)</small></label>
                        <input id="add-password" name="password" type="password" class="form-control" required minlength="6">
                    </div>
                    <div class="col-6 form-group">
                        <label for="add-balance">Saldo Awal (Rp)</label>
                        <input id="add-balance" name="balance" type="number" min="0" step="1000" value="0" class="form-control">
                    </div>
                    <div class="col-6 form-group">
                        <label for="add-phone">No. WhatsApp</label>
                        <input id="add-phone" name="phone" class="form-control" placeholder="08xxxxxxxxxx">
                    </div>
                    <div class="col-6 form-group mb-0">
                        <label for="add-telegram">Username Telegram</label>
                        <input id="add-telegram" name="telegram" class="form-control" placeholder="@username">
                    </div>
                    <div class="col-6 form-group mb-0">
                        <label for="add-chatid">Chat ID Telegram</label>
                        <input id="add-chatid" name="chat_id" class="form-control" placeholder="Opsional">
                    </div>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-secondary" data-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-sm btn-success font-weight-bold px-3">💾 Simpan Seller</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL EDIT SELLER -->
<div class="modal fade" id="modalEdit" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <form method="post" class="modal-content" autocomplete="off">
            <div class="modal-header py-3">
                <h5 class="modal-title" style="font-weight:800;font-size:1rem;">✏️ Edit Data Seller</h5>
                <button type="button" class="close" data-dismiss="modal" style="color:var(--sl-muted);"><span>&times;</span></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= slEsc($csrfToken) ?>">
                <input type="hidden" name="action" value="edit">
                <input type="hidden" name="id" id="edit-id">

                <div class="form-row">
                    <div class="col-6 form-group">
                        <label for="edit-username">Username *</label>
                        <input id="edit-username" name="username" class="form-control" required>
                    </div>
                    <div class="col-6 form-group">
                        <label for="edit-password">Password Baru <small>(opsional)</small></label>
                        <input id="edit-password" name="password" type="password" minlength="6" class="form-control" placeholder="Kosongkan jika tetap">
                    </div>
                    <div class="col-6 form-group">
                        <label for="edit-phone">No. WhatsApp</label>
                        <input id="edit-phone" name="phone" class="form-control">
                    </div>
                    <div class="col-6 form-group">
                        <label for="edit-active">Status Akun</label>
                        <select id="edit-active" name="is_active" class="form-control">
                            <option value="1">✔ Aktif</option>
                            <option value="0">⛔ Nonaktif</option>
                        </select>
                    </div>
                    <div class="col-6 form-group mb-0">
                        <label for="edit-telegram">Telegram</label>
                        <input id="edit-telegram" name="telegram" class="form-control">
                    </div>
                    <div class="col-6 form-group mb-0">
                        <label for="edit-chatid">Chat ID</label>
                        <input id="edit-chatid" name="chat_id" class="form-control">
                    </div>
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-secondary" data-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-sm btn-primary font-weight-bold px-3">💾 Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>

<!-- MODAL TOP UP / KOREKSI SALDO -->
<div class="modal fade" id="modalTopup" tabindex="-1" role="dialog" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered" role="document">
        <form method="post" class="modal-content" autocomplete="off">
            <div class="modal-header py-3">
                <h5 class="modal-title" style="font-weight:800;font-size:1rem;">💰 Top Up Saldo: <span id="tp-name"></span></h5>
                <button type="button" class="close" data-dismiss="modal" style="color:var(--sl-muted);"><span>&times;</span></button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= slEsc($csrfToken) ?>">
                <input type="hidden" name="action" value="topup">
                <input type="hidden" name="id" id="tp-id">

                <div class="bal-preview" id="tpPreview">
                    <span>Saldo sekarang: <strong id="tpCur">Rp 0</strong></span>
                    <span>Setelah proses: <strong id="tpAfter">Rp 0</strong></span>
                </div>

                <div class="form-row">
                    <div class="col-5 form-group">
                        <label for="tp-mode">Jenis Transaksi</label>
                        <select id="tp-mode" name="mode" class="form-control" onchange="updateTopupPreview()">
                            <option value="add">➕ Tambah Saldo</option>
                            <option value="deduct">➖ Potong / Koreksi</option>
                        </select>
                    </div>
                    <div class="col-7 form-group">
                        <label for="tp-amount">Nominal (Rp) *</label>
                        <input id="tp-amount" name="amount" type="number" min="1" step="1000" class="form-control" required oninput="updateTopupPreview()">
                    </div>
                </div>

                <div class="preset-row mb-3">
                    <button type="button" class="preset-btn" onclick="setTopupAmt(25000)">+25rb</button>
                    <button type="button" class="preset-btn" onclick="setTopupAmt(50000)">+50rb</button>
                    <button type="button" class="preset-btn" onclick="setTopupAmt(100000)">+100rb</button>
                    <button type="button" class="preset-btn" onclick="setTopupAmt(250000)">+250rb</button>
                    <button type="button" class="preset-btn" onclick="setTopupAmt(500000)">+500rb</button>
                </div>

                <div class="form-group mb-0">
                    <label for="tp-message">Catatan (tampil di notifikasi seller)</label>
                    <input id="tp-message" name="message" class="form-control" maxlength="500" placeholder="Contoh: Transfer BCA / Cash tunai">
                </div>
            </div>
            <div class="modal-footer py-2">
                <button type="button" class="btn btn-sm btn-secondary" data-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-sm btn-success font-weight-bold px-3">✔ Proses Saldo</button>
            </div>
        </form>
    </div>
</div>

<?php include __DIR__ . '/../../../partials/user_login_modal.php'; ?>
</div><!-- /#main-content -->

<script src="<?= htmlspecialchars(backend_asset('js/admin-seller.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
</body>
</html>
