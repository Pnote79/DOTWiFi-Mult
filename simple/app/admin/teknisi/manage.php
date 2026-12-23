<?php
/**
 * ==========================================================================
 * manage.php — Manajemen Akun Teknisi Lapangan (Admin)
 * Path       : simple/app/admin/teknisi/manage.php (Route: /simple/admin/teknisi)
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';
require_once __DIR__ . '/../../../../db/routers.php';
require_once __DIR__ . '/../../../../db/netmap.php';
require_once __DIR__ . '/../../../../db/agenda.php';

session_ensure();

if (($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ' . URL_LOGIN);
    exit;
}

$pdo = db();
usersEnsureTeknisiRole($pdo);
routerEnsureSchema($pdo);
agendaEnsureTable();

$activeRouterId = defined('ROUTER_ID') && (int) ROUTER_ID > 0
    ? (int) ROUTER_ID
    : (int) ($_SESSION['active_router_id'] ?? $_SESSION['assigned_router_id'] ?? 1);
if ($activeRouterId <= 0) {
    $activeRouterId = 1;
}

if (empty($_SESSION['adm_tek_csrf'])) {
    $_SESSION['adm_tek_csrf'] = bin2hex(random_bytes(24));
}
$csrfToken = (string) $_SESSION['adm_tek_csrf'];

function tkEsc(mixed $v): string
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function tkRedirect(string $msg, string $type = 'success'): void
{
    $_SESSION['adm_tek_flash'] = ['msg' => $msg, 'type' => $type];
    header('Location: ' . URL_ADMIN_TEKNISI);
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $sentCsrf = (string) ($_POST['csrf_token'] ?? '');
    if (!hash_equals($csrfToken, $sentCsrf)) {
        tkRedirect('Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.', 'danger');
    }

    $act = trim((string) ($_POST['action'] ?? ''));

    try {
        if ($act === 'add') {
            $username = trim((string) ($_POST['username'] ?? ''));
            $password = (string) ($_POST['password'] ?? '');
            $phone    = trim((string) ($_POST['phone'] ?? ''));
            $telegram = trim((string) ($_POST['telegram'] ?? ''));

            if ($username === '' || $password === '') {
                throw new RuntimeException('Username dan password teknisi wajib diisi.');
            }
            if (!preg_match('/^[A-Za-z0-9._-]{3,32}$/', $username)) {
                throw new RuntimeException('Username minimal 3 karakter (huruf, angka, titik, garis bawah, atau strip).');
            }
            if (strlen($password) < 6) {
                throw new RuntimeException('Password minimal 6 karakter.');
            }

            $chk = $pdo->prepare('SELECT id FROM users WHERE LOWER(username) = LOWER(:u) LIMIT 1');
            $chk->execute([':u' => $username]);
            if ($chk->fetchColumn()) {
                throw new RuntimeException('Username "' . $username . '" sudah digunakan.');
            }

            $st = $pdo->prepare("
                INSERT INTO users (username, password_hash, role, phone, telegram, chat_id, balance, is_active, router_id)
                VALUES (:u, :ph, 'teknisi', :phone, :tg, '', 0, 1, :rid)
            ");
            $st->execute([
                ':u'     => $username,
                ':ph'    => password_hash($password, PASSWORD_DEFAULT),
                ':phone' => mb_substr($phone, 0, 32),
                ':tg'    => mb_substr($telegram, 0, 64),
                ':rid'   => $activeRouterId,
            ]);
            tkRedirect('Akun teknisi "' . $username . '" berhasil ditambahkan.');
        }

        if ($act === 'edit') {
            $id       = (int) ($_POST['id'] ?? 0);
            $phone    = trim((string) ($_POST['phone'] ?? ''));
            $telegram = trim((string) ($_POST['telegram'] ?? ''));
            $newPass  = (string) ($_POST['password'] ?? '');

            if ($id <= 0) {
                throw new RuntimeException('ID teknisi tidak valid.');
            }

            if ($newPass !== '') {
                if (strlen($newPass) < 6) {
                    throw new RuntimeException('Password baru minimal 6 karakter.');
                }
                $st = $pdo->prepare("UPDATE users SET phone = :p, telegram = :tg, password_hash = :ph WHERE id = :id AND role = 'teknisi' AND router_id = :rid");
                $st->execute([
                    ':p'   => mb_substr($phone, 0, 32),
                    ':tg'  => mb_substr($telegram, 0, 64),
                    ':ph'  => password_hash($newPass, PASSWORD_DEFAULT),
                    ':id'  => $id,
                    ':rid' => $activeRouterId,
                ]);
            } else {
                $st = $pdo->prepare("UPDATE users SET phone = :p, telegram = :tg WHERE id = :id AND role = 'teknisi' AND router_id = :rid");
                $st->execute([
                    ':p'   => mb_substr($phone, 0, 32),
                    ':tg'  => mb_substr($telegram, 0, 64),
                    ':id'  => $id,
                    ':rid' => $activeRouterId,
                ]);
            }
            tkRedirect('Data akun teknisi berhasil diperbarui.');
        }

        if ($act === 'toggle') {
            $id = (int) ($_POST['id'] ?? 0);
            $st = $pdo->prepare("UPDATE users SET is_active = CASE WHEN is_active = 1 THEN 0 ELSE 1 END WHERE id = :id AND role = 'teknisi' AND router_id = :rid");
            $st->execute([':id' => $id, ':rid' => $activeRouterId]);
            tkRedirect('Status aktif teknisi berhasil diubah.');
        }

        if ($act === 'delete') {
            $id = (int) ($_POST['id'] ?? 0);
            $st = $pdo->prepare("DELETE FROM users WHERE id = :id AND role = 'teknisi' AND router_id = :rid");
            $st->execute([':id' => $id, ':rid' => $activeRouterId]);
            tkRedirect('Akun teknisi berhasil dihapus.');
        }
    } catch (Throwable $e) {
        tkRedirect($e->getMessage(), 'danger');
    }
}

$flash = $_SESSION['adm_tek_flash'] ?? null;
unset($_SESSION['adm_tek_flash']);

$stTek = $pdo->prepare("
    SELECT id, username, phone, telegram, is_active, created_at
    FROM users
    WHERE role = 'teknisi' AND router_id = :rid
    ORDER BY id DESC
");
$stTek->execute([':rid' => $activeRouterId]);
$teknisiList = $stTek->fetchAll(PDO::FETCH_ASSOC) ?: [];

$tekLoginMap = [];
try {
    require_once __DIR__ . '/../../../../db/login_tracker.php';
    $tekLoginMap = loginTrackerLatestMap(array_column($teknisiList, 'id'));
} catch (Throwable) {
    $tekLoginMap = [];
}

// Hitung statistik pekerjaan per teknisi dari agenda_tickets khusus router aktif
$taskStats = [];
try {
    $stTs = $pdo->prepare("
        SELECT LOWER(TRIM(technician)) AS tname,
               SUM(CASE WHEN status IN ('baru','proses') THEN 1 ELSE 0 END) AS open_cnt,
               SUM(CASE WHEN status = 'selesai' THEN 1 ELSE 0 END) AS done_cnt
        FROM agenda_tickets
        WHERE router_id = :rid AND type IN ('psb','trouble') AND TRIM(technician) != ''
        GROUP BY LOWER(TRIM(technician))
    ");
    $stTs->execute([':rid' => $activeRouterId]);
    $rows = $stTs->fetchAll(PDO::FETCH_ASSOC) ?: [];
    foreach ($rows as $r) {
        $taskStats[(string) $r['tname']] = [
            'open' => (int) ($r['open_cnt'] ?? 0),
            'done' => (int) ($r['done_cnt'] ?? 0),
        ];
    }
} catch (Throwable) {
    $taskStats = [];
}

$agendaCounts = agendaSummaryCounts();
$mapSummary   = netmapListAll()['summary'];

$pageTitle = 'Manajemen Teknisi';
require_once __DIR__ . '/../../../partials/layout.php';
?>
<div class="container-fluid py-3">
    <div class="d-flex flex-wrap align-items-center justify-content-between mb-3" style="gap:10px;">
        <div>
            <h4 class="mb-0 font-weight-bold">🛠️ Manajemen Akun Teknisi</h4>
            <small class="text-muted">Teknisi login melalui halaman login standar (<code><?= tkEsc(URL_LOGIN) ?></code>) dan otomatis masuk ke Dashboard Teknisi Lapangan.</small>
        </div>
        <div class="d-flex flex-wrap" style="gap:8px;">
            <a href="<?= tkEsc(URL_MAP) ?>" class="btn btn-sm btn-outline-primary font-weight-bold">🗺️ Peta Jaringan</a>
            <a href="<?= tkEsc(URL_TEKNISI) ?>" class="btn btn-sm btn-primary font-weight-bold">👷 Buka Dashboard Teknisi</a>
        </div>
    </div>

    <?php if (is_array($flash) && !empty($flash['msg'])): ?>
        <div class="alert alert-<?= tkEsc($flash['type'] === 'danger' ? 'danger' : 'success') ?> alert-dismissible fade show">
            <?= tkEsc($flash['msg']) ?>
            <button type="button" class="close" data-dismiss="alert">&times;</button>
        </div>
    <?php endif; ?>

    <!-- RINGKASAN -->
    <div class="row mb-3">
        <div class="col-6 col-md-3 mb-2">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body py-3">
                    <div class="text-muted small font-weight-bold text-uppercase">Total Teknisi</div>
                    <div class="h4 font-weight-bold mb-0"><?= count($teknisiList) ?></div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3 mb-2">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body py-3">
                    <div class="text-muted small font-weight-bold text-uppercase">Tiket PSB Aktif</div>
                    <div class="h4 font-weight-bold mb-0 text-primary"><?= (int) ($agendaCounts['psb_open'] ?? 0) ?></div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3 mb-2">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body py-3">
                    <div class="text-muted small font-weight-bold text-uppercase">Gangguan Aktif</div>
                    <div class="h4 font-weight-bold mb-0 text-danger"><?= (int) ($agendaCounts['trouble_open'] ?? 0) ?></div>
                </div>
            </div>
        </div>
        <div class="col-6 col-md-3 mb-2">
            <div class="card border-0 shadow-sm h-100">
                <div class="card-body py-3">
                    <div class="text-muted small font-weight-bold text-uppercase">ODP / Pelanggan Peta</div>
                    <div class="h4 font-weight-bold mb-0 text-success"><?= (int) ($mapSummary['odp'] ?? 0) ?> ODP · <?= (int) ($mapSummary['pelanggan'] ?? 0) ?> Plg</div>
                </div>
            </div>
        </div>
    </div>

    <div class="row">
        <!-- FORM TAMBAH TEKNISI -->
        <div class="col-lg-4 mb-3">
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white font-weight-bold">➕ Tambah Akun Teknisi Baru</div>
                <div class="card-body">
                    <form method="post">
                        <input type="hidden" name="csrf_token" value="<?= tkEsc($csrfToken) ?>">
                        <input type="hidden" name="action" value="add">
                        <div class="form-group">
                            <label class="small font-weight-bold">Username Login *</label>
                            <input type="text" name="username" class="form-control" required placeholder="Mis. teknisi1 / budi_tek">
                        </div>
                        <div class="form-group">
                            <label class="small font-weight-bold">Password *</label>
                            <input type="password" name="password" class="form-control" required minlength="6" placeholder="Minimal 6 karakter">
                        </div>
                        <div class="form-group">
                            <label class="small font-weight-bold">No. WhatsApp</label>
                            <input type="text" name="phone" class="form-control" placeholder="0812xxxxxxxx">
                        </div>
                        <div class="form-group">
                            <label class="small font-weight-bold">Username Telegram (opsional)</label>
                            <input type="text" name="telegram" class="form-control" placeholder="@teknisi">
                        </div>
                        <button type="submit" class="btn btn-primary btn-block font-weight-bold">💾 Simpan Akun Teknisi</button>
                    </form>
                </div>
            </div>
        </div>

        <!-- DAFTAR TEKNISI -->
        <div class="col-lg-8 mb-3">
            <div class="card border-0 shadow-sm">
                <div class="card-header bg-white d-flex justify-content-between align-items-center">
                    <span class="font-weight-bold">👷 Daftar Teknisi Terdaftar</span>
                    <span class="badge badge-info"><?= count($teknisiList) ?> Akun</span>
                </div>
                <div class="table-responsive">
                    <table class="table table-hover mb-0">
                        <thead class="thead-light">
                            <tr>
                                <th>Username</th>
                                <th>Kontak</th>
                                <th>Tugas</th>
                                <th>Status</th>
                                <th class="text-right">Aksi</th>
                            </tr>
                        </thead>
                        <tbody>
                        <?php if (empty($teknisiList)): ?>
                            <tr>
                                <td colspan="5" class="text-center text-muted py-4">Belum ada akun teknisi. Tambahkan melalui form di sebelah kiri.</td>
                            </tr>
                        <?php else: ?>
                            <?php foreach ($teknisiList as $t):
                                $st = $taskStats[strtolower((string) $t['username'])] ?? ['open' => 0, 'done' => 0];
                                $active = ((int) ($t['is_active'] ?? 0) === 1);
                            ?>
                            <tr>
                                <td onclick="openUserLoginInfo(<?= (int) $t['id'] ?>)" style="cursor:pointer;" title="Klik untuk info perangkat HP, IP &amp; lokasi login">
                                    <strong class="text-primary"><?= tkEsc($t['username']) ?> 📱</strong><br>
                                    <small class="text-muted">Dibuat: <?= tkEsc($t['created_at']) ?></small>
                                    <?php $tLog = $tekLoginMap[(int) $t['id']] ?? null; if ($tLog): ?>
                                        <br><small class="text-info">📍 <?= tkEsc($tLog['location'] ?: $tLog['ip_address']) ?> · 📱 <?= tkEsc($tLog['device_name'] ?: '-') ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <div><?= tkEsc($t['phone'] ?: '-') ?></div>
                                    <?php if (!empty($t['telegram'])): ?>
                                        <small class="text-muted"><?= tkEsc($t['telegram']) ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <span class="badge badge-warning">Proses: <?= $st['open'] ?></span>
                                    <span class="badge badge-success">Selesai: <?= $st['done'] ?></span>
                                </td>
                                <td>
                                    <span class="badge badge-<?= $active ? 'success' : 'secondary' ?>"><?= $active ? 'Aktif' : 'Nonaktif' ?></span>
                                </td>
                                <td class="text-right text-nowrap">
                                    <button type="button" class="btn btn-xs btn-outline-primary btn-sm"
                                        onclick='openEditTek(<?= json_encode([
                                            "id" => (int) $t["id"],
                                            "username" => (string) $t["username"],
                                            "phone" => (string) $t["phone"],
                                            "telegram" => (string) $t["telegram"],
                                        ], JSON_HEX_APOS | JSON_HEX_QUOT) ?>)'>✏️</button>
                                    <form method="post" class="d-inline">
                                        <input type="hidden" name="csrf_token" value="<?= tkEsc($csrfToken) ?>">
                                        <input type="hidden" name="action" value="toggle">
                                        <input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-warning" title="Aktif/Nonaktifkan"><?= $active ? '⏸' : '▶' ?></button>
                                    </form>
                                    <form method="post" class="d-inline" onsubmit="return confirm('Hapus akun teknisi <?= tkEsc($t['username']) ?>?');">
                                        <input type="hidden" name="csrf_token" value="<?= tkEsc($csrfToken) ?>">
                                        <input type="hidden" name="action" value="delete">
                                        <input type="hidden" name="id" value="<?= (int) $t['id'] ?>">
                                        <button type="submit" class="btn btn-sm btn-outline-danger" title="Hapus">🗑️</button>
                                    </form>
                                </td>
                            </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
        </div>
    </div>
</div>

<!-- MODAL EDIT TEKNISI -->
<div class="modal fade" id="editTekModal" tabindex="-1">
    <div class="modal-dialog">
        <form method="post" class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title font-weight-bold">✏️ Edit Teknisi <span id="et-user"></span></h5>
                <button type="button" class="close" data-dismiss="modal">&times;</button>
            </div>
            <div class="modal-body">
                <input type="hidden" name="csrf_token" value="<?= tkEsc($csrfToken) ?>">
                <input type="hidden" name="action" value="edit">
                <input type="hidden" name="id" id="et-id" value="0">
                <div class="form-group">
                    <label class="small font-weight-bold">No. WhatsApp</label>
                    <input type="text" name="phone" id="et-phone" class="form-control">
                </div>
                <div class="form-group">
                    <label class="small font-weight-bold">Telegram</label>
                    <input type="text" name="telegram" id="et-tg" class="form-control">
                </div>
                <div class="form-group">
                    <label class="small font-weight-bold">Password Baru (kosongkan bila tidak ganti)</label>
                    <input type="password" name="password" class="form-control" minlength="6" placeholder="Minimal 6 karakter">
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-dismiss="modal">Batal</button>
                <button type="submit" class="btn btn-primary font-weight-bold">💾 Simpan Perubahan</button>
            </div>
        </form>
    </div>
</div>

<script>
function openEditTek(d) {
    document.getElementById('et-id').value = d.id;
    document.getElementById('et-user').textContent = d.username;
    document.getElementById('et-phone').value = d.phone || '';
    document.getElementById('et-tg').value = d.telegram || '';
    $('#editTekModal').modal('show');
}
</script>

<?php include __DIR__ . '/../../../partials/user_login_modal.php'; ?>
</div><!-- /#main-content -->
</body>
</html>
