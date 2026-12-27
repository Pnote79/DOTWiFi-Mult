<?php
/**
 * ==========================================================================
 * income.php — Daftar Tagihan Bulanan, Pelanggan & Parent Queue (DB + MikroTik)
 * Path    : simple/app/admin/income/income.php
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';
require_once __DIR__ . '/../../../includes/routeros_api.class.php';

session_ensure();

if (($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ' . URL_LOGIN);
    exit;
}

require_once __DIR__ . '/../../../../db/billing_settings.php';
require_once __DIR__ . '/_helpers.php';

$billingSettings = billingLoadSettings();

// Baca Parent Default langsung dari database SQLite (mikrotik_devices / queue_parents)
$activeDefaultParent = getDefaultQueueParentFromDb();
$selectedParent      = trim((string) ($_GET['parent'] ?? $_POST['view_parent'] ?? ''));
if ($selectedParent === '') {
    $selectedParent = $activeDefaultParent !== '' ? $activeDefaultParent : '__ALL__';
}

$filterStatus = strtolower(trim((string) ($_GET['status'] ?? 'semua')));
$search       = trim((string) ($_GET['q'] ?? ''));
$autoOpen     = strtolower(trim((string) ($_GET['open'] ?? '')));
if (!in_array($filterStatus, ['semua', 'lunas', 'belum'], true)) {
    $filterStatus = 'semua';
}

$dueDay        = (defined('DUE_DAY') && (int) DUE_DAY >= 1 && (int) DUE_DAY <= 28) ? (int) DUE_DAY : 5;
$defaultDueYmd = sprintf('%04d-%02d-%02d', (int) date('Y'), (int) date('n'), $dueDay);
$isolationList = (defined('ISOLATION_LIST') && trim((string) ISOLATION_LIST) !== '') ? trim((string) ISOLATION_LIST) : 'isolir';

if (empty($_SESSION['csrf_token'])) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
$csrfToken      = (string) $_SESSION['csrf_token'];
$successMessage = null;
$errorMessage   = null;
$routerApi      = null;

$connectRouter = static function (): RouterosAPI {
    $host = (defined('ROUTER_HOST') && trim((string) ROUTER_HOST) !== '') ? trim((string) ROUTER_HOST) : trim((string) ($_SESSION['router_ip'] ?? ''));
    $user = (defined('ROUTER_USER') && (string) ROUTER_USER !== '') ? (string) ROUTER_USER : (string) ($_SESSION['router_user'] ?? '');
    $pass = (defined('ROUTER_PASS') && (string) ROUTER_PASS !== '') ? (string) ROUTER_PASS : (string) ($_SESSION['router_pass'] ?? '');
    $port = (defined('ROUTER_PORT') && (int) ROUTER_PORT > 0) ? (int) ROUTER_PORT : (int) ($_SESSION['router_port'] ?? 8728);

    if ($host === '' || $user === '' || $pass === '') {
        throw new RuntimeException('Konfigurasi router belum lengkap.');
    }

    $api           = new RouterosAPI();
    $api->debug    = false;
    $api->port     = $port > 0 ? $port : 8728;
    $api->timeout  = 5;
    $api->attempts = 1;

    if (!$api->connect($host, $user, $pass)) {
        $detail = $api->error_str ? (' — ' . $api->error_str) : '';
        throw new RuntimeException('Tidak dapat terhubung ke router MikroTik' . $detail);
    }

    return $api;
};

$findQueueById = static function (RouterosAPI $api, string $id): ?array {
    $queues = $api->comm('/queue/simple/print', [
        '.proplist' => '.id,name,parent,target,max-limit,comment,disabled',
    ]);
    if (!is_array($queues)) {
        return null;
    }
    foreach ($queues as $queue) {
        if ((string) ($queue['.id'] ?? '') === $id) {
            return $queue;
        }
    }
    return null;
};

require __DIR__ . '/_actions.php';

/* ---------- 1. BACA PARENT & PROFIL MEMBER DARI DATABASE ---------- */
$dbParents      = loadDbQueueParents($activeDefaultParent);
$memberProfiles = loadMemberProfilesFromDb();

/* ---------- 2. AMBIL DATA QUEUE & PARENT DARI MIKROTIK ---------- */
$rows         = [];
$mtParentsMap = [];
$childCounts  = [];
$unformatted  = [];

try {
    $routerApi = $connectRouter();
    $allQueues = $routerApi->comm('/queue/simple/print', [
        '.proplist' => '.id,name,parent,target,max-limit,comment,disabled',
    ]);

    if (is_array($allQueues)) {
        $referencedParents = [];
        foreach ($allQueues as $q) {
            $p = getQueryValue($q, 'parent');
            if ($p !== '' && strtolower($p) !== 'none') {
                $referencedParents[$p] = true;
                $childCounts[$p] = ($childCounts[$p] ?? 0) + 1;
            }
        }

        foreach ($allQueues as $queue) {
            $qId      = getQueryValue($queue, '.id');
            $qName    = getQueryValue($queue, 'name');
            $qParent  = getQueryValue($queue, 'parent');
            $qTarget  = getQueryValue($queue, 'target');
            $qMaxRaw  = getQueryValue($queue, 'max-limit');
            $qMaxFmt  = formatMaxLimit($qMaxRaw);
            $qComment = getQueryValue($queue, 'comment');
            $parsed   = parseQueueComment($qComment);

            $isRootParent = ($qParent === '' || strtolower($qParent) === 'none')
                || isset($referencedParents[$qName])
                || isset($dbParents[$qName])
                || ($activeDefaultParent !== '' && $qName === $activeDefaultParent);

            if ($isRootParent && ($parsed === null || isset($referencedParents[$qName]) || isset($dbParents[$qName]) || $qName === $activeDefaultParent)) {
                $mtParentsMap[$qName] = [
                    'mt_id'       => $qId,
                    'name'        => $qName,
                    'target'      => $qTarget,
                    'max_limit'   => $qMaxFmt,
                    'max_raw'     => $qMaxRaw,
                    'comment'     => $qComment,
                    'child_count' => $childCounts[$qName] ?? 0,
                ];
            }

            $matchesParent = ($selectedParent === '__ALL__')
                || ($qParent === $selectedParent);

            if (!$matchesParent) {
                continue;
            }

            if ($parsed === null) {
                if ($qParent !== '' && strtolower($qParent) !== 'none' && !$isRootParent) {
                    $unformatted[] = [
                        'id'        => $qId,
                        'name'      => $qName,
                        'parent'    => $qParent,
                        'target'    => $qTarget,
                        'host'      => getQueueHost($qTarget),
                        'max_limit' => $qMaxFmt,
                        'comment'   => $qComment,
                    ];
                }
                continue;
            }

            $status    = $parsed['status'];
            $isPaid    = $status === 'l';
            $hostVal   = getQueueHost($qTarget);
            $cleanName = billingCleanCustomerName($qName);
            $custId    = billingIpSuffix($hostVal);
            $rows[] = [
                'id'           => $qId,
                'name'         => $qName,
                'display_name' => $cleanName,
                'customer_id'  => $custId,
                'parent'       => $qParent,
                'target'       => $qTarget,
                'host'         => $hostVal,
                'max_limit'    => $qMaxFmt,
                'date'         => $parsed['date'],
                'status'       => $status,
                'note'         => $parsed['note'],
                'phone'        => $parsed['phone'],
                'field1'       => $parsed['field1'],
                'field2'       => $parsed['field2'],
                'paid'         => $isPaid,
                'amount'       => queueIncomeAmount($parsed),
            ];
        }
    }
} catch (Throwable $exception) {
    error_log('Monthly income listing error: ' . $exception->getMessage());
    if ($errorMessage === null) {
        $errorMessage = 'Gagal mengambil Simple Queue dari router. Daftar Parent tetap dibaca dari database.';
    }
} finally {
    if ($routerApi instanceof RouterosAPI) {
        $routerApi->disconnect();
    }
}

/* ---------- 3. GABUNGKAN PARENT DARI DATABASE + MIKROTIK ---------- */
$allParentNamesMap = [];
foreach (array_keys($dbParents) as $n) {
    $allParentNamesMap[$n] = true;
}
foreach (array_keys($mtParentsMap) as $n) {
    $allParentNamesMap[$n] = true;
}
foreach (array_keys($childCounts) as $n) {
    $allParentNamesMap[$n] = true;
}
if ($activeDefaultParent !== '') {
    $allParentNamesMap[$activeDefaultParent] = true;
}

$parentQueues = [];
foreach (array_keys($allParentNamesMap) as $pName) {
    $dbRow = $dbParents[$pName] ?? null;
    $mtRow = $mtParentsMap[$pName] ?? null;

    $parentQueues[] = [
        'name'        => $pName,
        'db_id'       => $dbRow['db_id'] ?? 0,
        'mt_id'       => $mtRow['mt_id'] ?? '',
        'in_db'       => $dbRow !== null,
        'in_mt'       => $mtRow !== null,
        'target'      => ($mtRow !== null && $mtRow['target'] !== '') ? $mtRow['target'] : ($dbRow['target'] ?? '0.0.0.0/0'),
        'max_limit'   => ($mtRow !== null && $mtRow['max_limit'] !== '') ? $mtRow['max_limit'] : ($dbRow['max_limit'] ?? ''),
        'comment'     => ($mtRow !== null && $mtRow['comment'] !== '') ? $mtRow['comment'] : ($dbRow['comment'] ?? ''),
        'child_count' => (int) ($childCounts[$pName] ?? 0),
        'is_default'  => ($activeDefaultParent !== '' && $pName === $activeDefaultParent),
    ];
}

// Urutkan parent: Default DB paling atas, lalu tersimpan di DB, lalu jumlah client terbanyak
usort($parentQueues, static function (array $a, array $b): int {
    if ($a['is_default'] !== $b['is_default']) {
        return $a['is_default'] ? -1 : 1;
    }
    if ($a['in_db'] !== $b['in_db']) {
        return $a['in_db'] ? -1 : 1;
    }
    if ($a['child_count'] !== $b['child_count']) {
        return $b['child_count'] <=> $a['child_count'];
    }
    return strcasecmp($a['name'], $b['name']);
});

$dbSavedCount = count($dbParents);

// Urutkan pelanggan: Belum bayar di atas agar admin cepat proses
usort($rows, static function (array $a, array $b): int {
    if ($a['paid'] !== $b['paid']) {
        return $a['paid'] ? 1 : -1;
    }
    return strcasecmp($a['name'], $b['name']);
});

$totalPaid   = 0;
$totalUnpaid = 0;
$paidCount   = 0;
$unpaidCount = 0;

foreach ($rows as $row) {
    if ($row['paid']) {
        $totalPaid += $row['amount'];
        $paidCount++;
    } else {
        $totalUnpaid += $row['amount'];
        $unpaidCount++;
    }
}
$totalAll = $totalPaid + $totalUnpaid;
$paidPct  = count($rows) > 0 ? round(($paidCount / count($rows)) * 100) : 0;

$pageTitle = 'Tagihan Bulanan & Pelanggan';
$bodyClass = 'light';

$pageCss = 'css/income-billing.css';
include __DIR__ . '/../../../partials/layout.php';
?>

<header class="inc-topbar">
    <h1>📋 Tagihan & Pelanggan Bulanan</h1>
    <div class="inc-nav-pills">
        <a href="<?= incEsc(URL_INCOME_DASHBOARD) ?>" class="inc-pill">📊 Ringkasan Income</a>
        <a href="<?= incEsc(URL_INCOME_DASHBOARD . '?tab=pengeluaran') ?>" class="inc-pill">💸 Pengeluaran</a>
        <a href="<?= incEsc(URL_INCOME_LIST) ?>" class="inc-pill active">📋 Tagihan Bulanan</a>
        <a href="<?= incEsc(URL_INVOICE . '?settings=1') ?>" class="inc-pill">🎨 Tema Invoice &amp; Voucher</a>
        <button type="button" class="inc-pill" onclick="openBillingSettingsModal()">⚙️ Pengaturan Tagihan</button>
        <button type="button" class="inc-pill add-btn" onclick="openCustomerModal('add')">➕ Tambah Pelanggan</button>
        <button type="button" class="inc-pill parent-btn" onclick="openParentModal()">🗂️ Kelola Parent (<?= $dbSavedCount ?> DB)</button>
    </div>
</header>

<div class="inc-wrap">
    <?php if ($successMessage !== null): ?>
        <div class="inc-alert success" role="alert">✅ <?= incEsc($successMessage) ?></div>
    <?php endif; ?>

    <?php if ($errorMessage !== null): ?>
        <div class="inc-alert error" role="alert">⚠️ <?= incEsc($errorMessage) ?></div>
    <?php endif; ?>

    <!-- BAR PARENT QUEUE (BACA & SIMPAN DEFAULT DATABASE) -->
    <section class="parent-strip">
        <div class="parent-strip-left">
            <label for="parentFilterSelect">🗂️ Parent Queue:</label>
            <form method="get" id="parentFilterForm" style="display:inline-flex;align-items:center;gap:8px;flex-wrap:wrap;">
                <select id="parentFilterSelect" name="parent" class="parent-select" onchange="this.form.submit()">
                    <option value="__ALL__" <?= $selectedParent === '__ALL__' ? 'selected' : '' ?>>
                        Semua Parent (<?= array_sum($childCounts) ?> queue)
                    </option>
                    <?php foreach ($parentQueues as $pq): ?>
                        <option value="<?= incEsc($pq['name']) ?>" <?= $selectedParent === $pq['name'] ? 'selected' : '' ?>>
                            <?= incEsc($pq['name']) ?><?= $pq['is_default'] ? ' ★ Default' : '' ?><?= $pq['in_db'] ? ' [DB]' : ' [MT]' ?> (<?= (int) $pq['child_count'] ?>)
                        </option>
                    <?php endforeach; ?>
                </select>
            </form>

            <?php if ($selectedParent !== '__ALL__' && $selectedParent !== $activeDefaultParent): ?>
                <form method="post" style="display:inline;">
                    <input type="hidden" name="csrf_token" value="<?= incEsc($csrfToken) ?>">
                    <input type="hidden" name="action" value="set_default_parent">
                    <input type="hidden" name="parent_name" value="<?= incEsc($selectedParent) ?>">
                    <button type="submit" class="btn-inv" title="Simpan parent ini sebagai default di database">💾 Simpan sbg Default DB</button>
                </form>
            <?php endif; ?>

            <span class="db-badge" title="Parent Default yang terbaca dari tabel mikrotik_devices & queue_parents">
                💾 Default DB: <?= incEsc($activeDefaultParent !== '' ? $activeDefaultParent : 'Belum diset') ?>
            </span>
        </div>
        <div class="inc-nav-pills">
            <button type="button" class="inc-pill parent-btn" onclick="openParentModal()">🗂️ Kelola Parent DB</button>
            <button type="button" class="inc-pill add-btn" onclick="openCustomerModal('add')">➕ Tambah Pelanggan</button>
        </div>
    </section>

    <!-- 3 KARTU RINGKASAN -->
    <section class="sum-grid">
        <button type="button" class="sum-card all" onclick="setStatusFilter('semua')">
            <div class="sum-lbl">Total Tagihan</div>
            <div class="sum-val">Rp <?= number_format($totalAll, 0, ',', '.') ?></div>
            <div class="sum-sub">
                <?= count($rows) ?> pelanggan · Parent: <?= incEsc($selectedParent === '__ALL__' ? 'Semua' : $selectedParent) ?>
            </div>
        </button>

        <button type="button" class="sum-card paid" onclick="setStatusFilter('lunas')">
            <div class="sum-lbl">Sudah Bayar (<?= $paidPct ?>%)</div>
            <div class="sum-val">Rp <?= number_format($totalPaid, 0, ',', '.') ?></div>
            <div class="sum-sub"><?= $paidCount ?> pelanggan lunas</div>
        </button>

        <button type="button" class="sum-card unpaid" onclick="setStatusFilter('belum')">
            <div class="sum-lbl">Belum Bayar</div>
            <div class="sum-val">Rp <?= number_format($totalUnpaid, 0, ',', '.') ?></div>
            <div class="sum-sub"><?= $unpaidCount ?> pelanggan menunggu bayar</div>
        </button>
    </section>

    <!-- PANEL DAFTAR TAGIHAN -->
    <section class="inc-card">
        <div class="toolbar">
            <input type="search" id="q" class="search-input" value="<?= incEsc($search) ?>"
                   placeholder="🔍 Cari nama pelanggan, IP target, parent, atau nomor WA..." autocomplete="off">

            <div class="inc-nav-pills">
                <button type="button" class="inc-pill <?= $filterStatus === 'semua' ? 'active' : '' ?>" data-st="semua">Semua (<?= count($rows) ?>)</button>
                <button type="button" class="inc-pill <?= $filterStatus === 'belum' ? 'active' : '' ?>" data-st="belum">Belum Bayar (<?= $unpaidCount ?>)</button>
                <button type="button" class="inc-pill <?= $filterStatus === 'lunas' ? 'active' : '' ?>" data-st="lunas">Lunas (<?= $paidCount ?>)</button>
            </div>
        </div>

        <div class="table-wrap">
            <table class="bill-table">
                <thead>
                    <tr>
                        <th>Pelanggan</th>
                        <th>Jatuh Tempo</th>
                        <th>Status</th>
                        <th>Tagihan</th>
                        <th>Aksi</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($rows as $row):
                        $invRow = $row;
                        $invRow['name'] = $row['display_name'] ?? $row['name'];
                        $inv = buildRowInvoiceMeta($invRow);
                    ?>
                        <tr class="income-data-row"
                            data-name="<?= incEsc(($row['display_name'] ?? $row['name']) . ' ' . $row['name'] . ' ' . ($row['customer_id'] ?? '')) ?>"
                            data-target="<?= incEsc($row['target']) ?>"
                            data-parent="<?= incEsc($row['parent']) ?>"
                            data-phone="<?= incEsc($row['phone']) ?>"
                            data-status="<?= $row['paid'] ? 'lunas' : 'belum' ?>">
                            <td>
                                <span class="client-name" role="button" tabindex="0"
                                      style="cursor:pointer;"
                                      title="Klik untuk pantau live trafik & detail Simple Queue"
                                      onclick="openQueueTrafficModal(this)"
                                      onkeydown="if(event.key==='Enter'||event.key===' '){event.preventDefault();openQueueTrafficModal(this);}"
                                      data-id="<?= incEsc($row['id']) ?>"
                                      data-name="<?= incEsc($row['name']) ?>"
                                      data-display-name="<?= incEsc($row['display_name'] ?? $row['name']) ?>"
                                      data-host="<?= incEsc($row['host'] ?: $row['target']) ?>">
                                    <?php if (!empty($row['customer_id'])): ?>
                                        <span class="meta-chip" style="margin-right:4px;">#<?= incEsc($row['customer_id']) ?></span>
                                    <?php endif; ?>
                                    <?= incEsc($row['display_name'] ?? $row['name']) ?>
                                    <span style="font-size:11px;opacity:.7;margin-left:4px;">📶</span>
                                </span>
                                <span class="client-meta">
                                    <?php if (($row['display_name'] ?? $row['name']) !== $row['name']): ?>
                                        <span title="Nama asli di MikroTik">MT: <?= incEsc($row['name']) ?></span>
                                        <span>·</span>
                                    <?php endif; ?>
                                    <?php
                                        $rawHostIp = trim((string) preg_replace('#/\d+$#', '', (string) ($row['host'] ?: $row['target'])));
                                        $hasValidIp = $rawHostIp !== '' && filter_var($rawHostIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false;
                                    ?>
                                    <?php if ($hasValidIp): ?>
                                        <a href="http://<?= incEsc($rawHostIp) ?>" target="_blank" rel="noopener noreferrer"
                                           title="Remote lokal langsung ke http://<?= incEsc($rawHostIp) ?>"
                                           style="color:inherit;text-decoration:none;border-bottom:1px dashed currentColor;">
                                            <?= incEsc($rawHostIp) ?> ↗
                                        </a>
                                        <a href="<?= incEsc(BASE_URL . '/socks/' . rawurlencode($rawHostIp) . '/80/') ?>" target="_blank" rel="noopener noreferrer"
                                           title="Remote via SOCKS5 Proxy MikroTik (<?= incEsc($rawHostIp) ?>)"
                                           style="color:#38bdf8;text-decoration:none;margin-left:3px;">🔌</a>
                                    <?php else: ?>
                                        <span><?= incEsc($row['host'] ?: $row['target']) ?></span>
                                    <?php endif; ?>
                                    <?php if ($row['phone'] !== ''): ?>
                                        <span>· <?= incEsc($row['phone']) ?></span>
                                    <?php endif; ?>
                                    <?php if ($row['max_limit'] !== ''): ?>
                                        <span class="meta-chip rate">⚡ <?= incEsc($row['max_limit']) ?></span>
                                    <?php endif; ?>
                                    <?php if ($selectedParent === '__ALL__' && $row['parent'] !== ''): ?>
                                        <span class="meta-chip par">🗂️ <?= incEsc($row['parent']) ?></span>
                                    <?php endif; ?>
                                </span>
                            </td>
                            <td style="white-space:nowrap;color:var(--inc-muted);"><?= incEsc($row['date'] ?: '-') ?></td>
                            <td>
                                <?php if ($row['paid']): ?>
                                    <span class="st-badge paid">✔ Lunas</span>
                                <?php else: ?>
                                    <span class="st-badge unpaid">Belum (<?= incEsc(strtoupper($row['status'])) ?>)</span>
                                <?php endif; ?>
                            </td>
                            <td class="amt-val <?= $row['paid'] ? 'paid' : 'unpaid' ?>">
                                Rp <?= number_format($row['amount'], 0, ',', '.') ?>
                            </td>
                            <td>
                                <div class="act-group">
                                    <?php if (!$row['paid']): ?>
                                        <form method="post" class="pay-form" data-client="<?= incEsc($row['name']) ?>" data-amt="Rp <?= number_format($row['amount'], 0, ',', '.') ?>">
                                            <input type="hidden" name="action" value="bayar">
                                            <input type="hidden" name="queue_id" value="<?= incEsc($row['id']) ?>">
                                            <input type="hidden" name="view_parent" value="<?= incEsc($selectedParent) ?>">
                                            <input type="hidden" name="csrf_token" value="<?= incEsc($csrfToken) ?>">
                                            <button type="submit" class="btn-pay">✔ Bayar</button>
                                        </form>
                                    <?php endif; ?>

                                    <button type="button" class="btn-edit"
                                            onclick="openEditCustomer(this)"
                                            data-id="<?= incEsc($row['id']) ?>"
                                            data-name="<?= incEsc($row['name']) ?>"
                                            data-target="<?= incEsc($row['target']) ?>"
                                            data-parent="<?= incEsc($row['parent']) ?>"
                                            data-max-limit="<?= incEsc($row['max_limit']) ?>"
                                            data-amount="<?= (int) $row['amount'] ?>"
                                            data-field2="<?= (int) ($row['field2'] * 1000) ?>"
                                            data-date="<?= incEsc($row['date']) ?>"
                                            data-status="<?= incEsc($row['status']) ?>"
                                            data-note="<?= incEsc($row['note']) ?>"
                                            data-phone="<?= incEsc($row['phone']) ?>"
                                            title="Edit data pelanggan & queue MikroTik">
                                        ✏️ Edit
                                    </button>

                                    <a class="btn-inv" href="<?= incEsc($inv['view_url']) ?>" target="_blank" rel="noopener noreferrer"
                                       title="<?= $row['paid'] ? 'Lihat / Unduh Kwitansi Lunas PDF' : 'Lihat / Unduh Invoice Tagihan PDF' ?>">
                                        📄 <?= $row['paid'] ? 'Kwitansi' : 'Invoice' ?>
                                    </a>

                                    <?php if ($inv['wa_digits'] !== ''): ?>
                                        <a class="btn-wa-mini"
                                           href="https://wa.me/<?= incEsc($inv['wa_digits']) ?>?text=<?= rawurlencode($inv['wa_msg']) ?>"
                                           target="_blank" rel="noopener noreferrer"
                                           style="text-decoration:none;display:inline-flex;align-items:center;"
                                           title="<?= $row['paid'] ? 'Kirim Kwitansi Lunas ke WA ' . incEsc($inv['wa_digits']) : 'Kirim Invoice Tagihan ke WA ' . incEsc($inv['wa_digits']) ?>">
                                            💬 <?= $row['paid'] ? 'WA Kwitansi' : 'WA Invoice' ?>
                                        </a>
                                    <?php else: ?>
                                        <span class="btn-wa-mini" style="opacity:.45;cursor:not-allowed;" title="Nomor WA pelanggan belum diisi">
                                            💬 WA
                                        </span>
                                    <?php endif; ?>
                                </div>
                            </td>
                        </tr>
                    <?php endforeach; ?>

                    <tr id="incomeEmptyRow" style="<?= count($rows) > 0 ? 'display:none;' : '' ?>">
                        <td colspan="5" class="empty-cell">
                            Tidak ada data pelanggan di parent ini.
                            <div style="margin-top:10px;">
                                <button type="button" class="inc-pill add-btn" onclick="openCustomerModal('add')">➕ Tambah Pelanggan Baru</button>
                            </div>
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
    </section>

    <?php if (!empty($unformatted)): ?>
        <section class="unfmt-box">
            <div class="unfmt-head">
                <span>💡 <?= count($unformatted) ?> Simple Queue di parent ini belum memiliki format tagihan bulanan (klik untuk melengkapi)</span>
            </div>
            <div class="unfmt-list">
                <?php foreach (array_slice($unformatted, 0, 30) as $uf): ?>
                    <button type="button" class="unfmt-chip"
                            onclick="openEditCustomer(this)"
                            data-id="<?= incEsc($uf['id']) ?>"
                            data-name="<?= incEsc($uf['name']) ?>"
                            data-target="<?= incEsc($uf['target']) ?>"
                            data-parent="<?= incEsc($uf['parent']) ?>"
                            data-max-limit="<?= incEsc($uf['max_limit']) ?>"
                            data-amount="100000"
                            data-field2="100000"
                            data-date="<?= incEsc($defaultDueYmd) ?>"
                            data-status="b"
                            data-note="0"
                            data-phone="">
                        <b><?= incEsc($uf['name']) ?></b>
                        <span style="color:var(--inc-muted);"><?= incEsc($uf['host'] ?: $uf['target']) ?></span>
                        <span style="color:#2563eb;font-weight:700;">✏️ Atur Tagihan</span>
                    </button>
                <?php endforeach; ?>
            </div>
        </section>
    <?php endif; ?>
</div>

<?php include __DIR__ . '/_modals.php'; ?>

<!-- MODAL LIVE TRAFIK & DETAIL SIMPLE QUEUE -->
<style>
.qt-backdrop{position:fixed;inset:0;background:rgba(15,23,42,.55);backdrop-filter:blur(3px);z-index:9999;display:none;align-items:center;justify-content:center;padding:16px}
.qt-backdrop.open{display:flex}
.qt-modal{background:#fff;color:#0f172a;border-radius:16px;width:100%;max-width:640px;max-height:90vh;overflow-y:auto;box-shadow:0 24px 60px rgba(15,23,42,.28);border:1px solid #e2e8f0}
.qt-head{display:flex;align-items:flex-start;justify-content:space-between;gap:12px;padding:16px 20px;border-bottom:1px solid #e2e8f0;position:sticky;top:0;background:#fff;z-index:2}
.qt-title{margin:0;font-size:17px;font-weight:700;display:flex;align-items:center;gap:8px;flex-wrap:wrap}
.qt-sub{font-size:12px;color:#64748b;margin-top:3px}
.qt-dot{width:9px;height:9px;border-radius:50%;background:#10b981;display:inline-block;box-shadow:0 0 0 3px rgba(16,185,129,.2)}
.qt-dot.off{background:#94a3b8;box-shadow:none}
.qt-dot.err{background:#ef4444;box-shadow:0 0 0 3px rgba(239,68,68,.2)}
.qt-close{background:#f1f5f9;border:none;border-radius:8px;width:32px;height:32px;font-size:18px;cursor:pointer;color:#475569}
.qt-close:hover{background:#e2e8f0}
.qt-body{padding:16px 20px;display:flex;flex-direction:column;gap:14px}
.qt-grid2{display:grid;grid-template-columns:1fr 1fr;gap:12px}
@media(max-width:520px){.qt-grid2{grid-template-columns:1fr}}
.qt-card{background:#f8fafc;border:1px solid #e2e8f0;border-radius:12px;padding:12px 14px}
.qt-lbl{font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.4px;color:#64748b;display:flex;justify-content:space-between;align-items:center}
.qt-val{font-size:22px;font-weight:800;margin-top:4px;font-variant-numeric:tabular-nums}
.qt-val.up{color:#2563eb}
.qt-val.down{color:#059669}
.qt-bar{height:6px;background:#e2e8f0;border-radius:999px;overflow:hidden;margin-top:8px}
.qt-bar > span{display:block;height:100%;width:0%;border-radius:999px;transition:width .35s ease}
.qt-bar.up > span{background:#2563eb}
.qt-bar.down > span{background:#10b981}
.qt-chart-wrap{background:#0f172a;border-radius:12px;padding:10px 12px;color:#cbd5e1}
.qt-chart-legend{display:flex;justify-content:space-between;font-size:11px;margin-bottom:6px}
.qt-detail-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(175px,1fr));gap:8px}
.qt-kv{background:#f8fafc;border:1px solid #e2e8f0;border-radius:10px;padding:8px 10px}
.qt-kv span{display:block;font-size:10px;text-transform:uppercase;color:#64748b;font-weight:700}
.qt-kv b{display:block;font-size:13px;color:#0f172a;margin-top:2px;word-break:break-word}
.qt-foot{display:flex;align-items:center;justify-content:space-between;gap:8px;padding:12px 20px;border-top:1px solid #e2e8f0;background:#f8fafc;border-radius:0 0 16px 16px;flex-wrap:wrap}
.qt-btn{border:1px solid #cbd5e1;background:#fff;color:#0f172a;padding:6px 12px;border-radius:8px;font-size:12px;font-weight:600;cursor:pointer}
.qt-btn:hover{background:#f1f5f9}
.qt-btn.primary{background:#2563eb;color:#fff;border-color:#2563eb}
.qt-err{background:#fef2f2;color:#b91c1c;border:1px solid #fecaca;padding:8px 12px;border-radius:10px;font-size:12px;display:none}
.client-name:hover{color:#2563eb;text-decoration:underline}
</style>

<div id="queueTrafficModal" class="qt-backdrop" role="dialog" aria-modal="true" aria-labelledby="qtModalTitle" onclick="if(event.target===this)closeQueueTrafficModal()">
    <div class="qt-modal">
        <div class="qt-head">
            <div>
                <h3 class="qt-title" id="qtModalTitle">
                    <span class="qt-dot off" id="qtDot"></span>
                    <span id="qtClientName">Live Trafik Klien</span>
                </h3>
                <div class="qt-sub" id="qtClientSub">Simple Queue</div>
            </div>
            <button type="button" class="qt-close" onclick="closeQueueTrafficModal()" aria-label="Tutup">&times;</button>
        </div>
        <div class="qt-body">
            <div class="qt-err" id="qtErr"></div>

            <!-- LIVE RATE UP / DOWN -->
            <div class="qt-grid2">
                <div class="qt-card">
                    <div class="qt-lbl"><span>⬆ Upload (Live)</span><span id="qtMaxUp">Max: -</span></div>
                    <div class="qt-val up" id="qtRateUp">0 bps</div>
                    <div class="qt-bar up"><span id="qtBarUp"></span></div>
                </div>
                <div class="qt-card">
                    <div class="qt-lbl"><span>⬇ Download (Live)</span><span id="qtMaxDown">Max: -</span></div>
                    <div class="qt-val down" id="qtRateDown">0 bps</div>
                    <div class="qt-bar down"><span id="qtBarDown"></span></div>
                </div>
            </div>

            <!-- TOTAL BYTES UP / DOWN -->
            <div class="qt-grid2">
                <div class="qt-card">
                    <div class="qt-lbl"><span>Total Upload (Bytes)</span><span id="qtPktUp">0 pkt</span></div>
                    <div class="qt-val" id="qtBytesUp" style="font-size:19px;">0 B</div>
                </div>
                <div class="qt-card">
                    <div class="qt-lbl"><span>Total Download (Bytes)</span><span id="qtPktDown">0 pkt</span></div>
                    <div class="qt-val" id="qtBytesDown" style="font-size:19px;">0 B</div>
                </div>
            </div>

            <!-- MINI GRAFIK LIVE -->
            <div class="qt-chart-wrap">
                <div class="qt-chart-legend">
                    <span>📈 Grafik Live Trafik (20 sampel terakhir)</span>
                    <span>
                        <span style="color:#60a5fa;">● Upload</span> &nbsp;
                        <span style="color:#34d399;">● Download</span>
                    </span>
                </div>
                <canvas id="qtChart" width="580" height="110" style="width:100%;height:110px;display:block;"></canvas>
            </div>

            <!-- DETAIL SIMPLE QUEUE -->
            <div class="qt-detail-grid">
                <div class="qt-kv"><span>Total Gabungan</span><b id="qtBytesTotal">-</b></div>
                <div class="qt-kv"><span>Target</span><b id="qtTarget">-</b></div>
                <div class="qt-kv"><span>Parent</span><b id="qtParent">-</b></div>
                <div class="qt-kv"><span>Max Limit (Up/Down)</span><b id="qtMaxLimit">-</b></div>
                <div class="qt-kv"><span>Limit-At</span><b id="qtLimitAt">-</b></div>
                <div class="qt-kv"><span>Burst Limit</span><b id="qtBurstLimit">-</b></div>
                <div class="qt-kv"><span>Priority</span><b id="qtPriority">-</b></div>
                <div class="qt-kv"><span>Packet Rate (Up/Down)</span><b id="qtPktRate">-</b></div>
                <div class="qt-kv"><span>Dropped (Up/Down)</span><b id="qtDropped">-</b></div>
                <div class="qt-kv"><span>Status Queue</span><b id="qtStatus">-</b></div>
            </div>
        </div>
        <div class="qt-foot">
            <span style="font-size:11px;color:#64748b;" id="qtUpdated">Menunggu data...</span>
            <div style="display:flex;gap:8px;">
                <button type="button" class="qt-btn" id="qtPauseBtn" onclick="toggleQtPause()">⏸ Jeda</button>
                <button type="button" class="qt-btn primary" onclick="fetchQueueTraffic()">🔄 Refresh</button>
                <button type="button" class="qt-btn" onclick="closeQueueTrafficModal()">Tutup</button>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    const ENDPOINT = <?= json_encode(defined('URL_API_QUEUE_TRAFFIC') ? URL_API_QUEUE_TRAFFIC : (BASE_URL . '/rpc/queue-traffic'), JSON_UNESCAPED_SLASHES) ?>;
    let qtTimer = null;
    let qtPaused = false;
    let qtCurrent = null;
    let qtHistory = [];
    const MAX_POINTS = 20;

    function fmtRate(bps) {
        bps = Number(bps) || 0;
        if (bps >= 1e9) return (bps / 1e9).toFixed(2) + ' Gbps';
        if (bps >= 1e6) return (bps / 1e6).toFixed(2) + ' Mbps';
        if (bps >= 1e3) return (bps / 1e3).toFixed(1) + ' Kbps';
        return bps + ' bps';
    }

    function fmtBytes(bytes) {
        bytes = Number(bytes) || 0;
        if (bytes >= 1073741824) return (bytes / 1073741824).toFixed(2) + ' GB';
        if (bytes >= 1048576) return (bytes / 1048576).toFixed(2) + ' MB';
        if (bytes >= 1024) return (bytes / 1024).toFixed(1) + ' KB';
        return bytes + ' B';
    }

    function fmtNum(n) {
        return (Number(n) || 0).toLocaleString('id-ID');
    }

    function drawChart() {
        const canvas = document.getElementById('qtChart');
        if (!canvas) return;
        const ctx = canvas.getContext('2d');
        const w = canvas.width, h = canvas.height;
        ctx.clearRect(0, 0, w, h);

        // grid lines
        ctx.strokeStyle = 'rgba(148,163,184,0.18)';
        ctx.lineWidth = 1;
        for (let i = 1; i <= 3; i++) {
            const y = (h / 4) * i;
            ctx.beginPath(); ctx.moveTo(0, y); ctx.lineTo(w, y); ctx.stroke();
        }
        if (qtHistory.length < 2) return;

        let maxVal = 1000;
        for (const p of qtHistory) {
            if (p.up > maxVal) maxVal = p.up;
            if (p.down > maxVal) maxVal = p.down;
        }

        const stepX = w / (MAX_POINTS - 1);
        const startX = w - (qtHistory.length - 1) * stepX;

        function plot(key, color) {
            ctx.strokeStyle = color;
            ctx.lineWidth = 2.2;
            ctx.beginPath();
            qtHistory.forEach((p, idx) => {
                const x = startX + idx * stepX;
                const y = h - 6 - ((p[key] / maxVal) * (h - 14));
                if (idx === 0) ctx.moveTo(x, y); else ctx.lineTo(x, y);
            });
            ctx.stroke();
        }
        plot('up', '#60a5fa');
        plot('down', '#34d399');
    }

    window.fetchQueueTraffic = async function () {
        if (!qtCurrent) return;
        const errEl = document.getElementById('qtErr');
        const dotEl = document.getElementById('qtDot');
        try {
            const qs = new URLSearchParams({ id: qtCurrent.id || '', name: qtCurrent.name || '' });
            const res = await fetch(ENDPOINT + '?' + qs.toString(), { cache: 'no-store' });
            const data = await res.json();
            if (!data.ok || !data.queue) {
                errEl.textContent = '⚠️ ' + (data.msg || 'Gagal membaca trafik queue.');
                errEl.style.display = 'block';
                dotEl.className = 'qt-dot err';
                return;
            }
            errEl.style.display = 'none';
            const q = data.queue;
            dotEl.className = q.disabled ? 'qt-dot off' : (q.invalid ? 'qt-dot err' : 'qt-dot');

            document.getElementById('qtRateUp').textContent = fmtRate(q.rate_up);
            document.getElementById('qtRateDown').textContent = fmtRate(q.rate_down);
            document.getElementById('qtMaxUp').textContent = 'Max: ' + (q.max_up > 0 ? fmtRate(q.max_up) : 'Unl');
            document.getElementById('qtMaxDown').textContent = 'Max: ' + (q.max_down > 0 ? fmtRate(q.max_down) : 'Unl');

            const pctUp = q.max_up > 0 ? Math.min(100, (q.rate_up / q.max_up) * 100) : (q.rate_up > 0 ? 15 : 0);
            const pctDn = q.max_down > 0 ? Math.min(100, (q.rate_down / q.max_down) * 100) : (q.rate_down > 0 ? 15 : 0);
            document.getElementById('qtBarUp').style.width = pctUp.toFixed(1) + '%';
            document.getElementById('qtBarDown').style.width = pctDn.toFixed(1) + '%';

            document.getElementById('qtBytesUp').textContent = fmtBytes(q.bytes_up);
            document.getElementById('qtBytesDown').textContent = fmtBytes(q.bytes_down);
            document.getElementById('qtPktUp').textContent = fmtNum(q.packets_up) + ' pkt';
            document.getElementById('qtPktDown').textContent = fmtNum(q.packets_down) + ' pkt';
            document.getElementById('qtBytesTotal').textContent = fmtBytes(q.bytes_total);

            document.getElementById('qtTarget').textContent = q.target || '-';
            document.getElementById('qtParent').textContent = q.parent || 'none';
            document.getElementById('qtMaxLimit').textContent = q.max_limit_fmt || '-';
            document.getElementById('qtLimitAt').textContent = q.limit_at_fmt || '-';
            document.getElementById('qtBurstLimit').textContent = q.burst_limit_fmt || '-';
            document.getElementById('qtPriority').textContent = q.priority || '-';
            document.getElementById('qtPktRate').textContent = q.pkt_rate_up + ' / ' + q.pkt_rate_down + ' pps';
            document.getElementById('qtDropped').textContent = fmtNum(q.dropped_up) + ' / ' + fmtNum(q.dropped_down);
            document.getElementById('qtStatus').textContent = q.disabled ? 'Disabled' : (q.invalid ? 'Invalid' : 'Aktif');
            document.getElementById('qtUpdated').textContent = 'Update: ' + new Date().toLocaleTimeString('id-ID');

            qtHistory.push({ up: q.rate_up, down: q.rate_down });
            if (qtHistory.length > MAX_POINTS) qtHistory.shift();
            drawChart();
        } catch (e) {
            errEl.textContent = '⚠️ Gagal menghubungi server: ' + (e && e.message ? e.message : e);
            errEl.style.display = 'block';
            dotEl.className = 'qt-dot err';
        }
    };

    window.openQueueTrafficModal = function (el) {
        qtCurrent = {
            id: el.getAttribute('data-id') || '',
            name: el.getAttribute('data-name') || '',
            displayName: el.getAttribute('data-display-name') || el.getAttribute('data-name') || 'Klien',
            host: el.getAttribute('data-host') || ''
        };
        qtPaused = false;
        qtHistory = [];
        document.getElementById('qtPauseBtn').textContent = '⏸ Jeda';
        document.getElementById('qtClientName').textContent = qtCurrent.displayName;
        document.getElementById('qtClientSub').textContent = 'Queue: ' + qtCurrent.name + (qtCurrent.host ? ' · ' + qtCurrent.host : '');
        document.getElementById('qtErr').style.display = 'none';
        document.getElementById('queueTrafficModal').classList.add('open');

        drawChart();
        window.fetchQueueTraffic();
        if (qtTimer) clearInterval(qtTimer);
        qtTimer = setInterval(function () {
            if (!qtPaused) window.fetchQueueTraffic();
        }, 2000);
    };

    window.closeQueueTrafficModal = function () {
        document.getElementById('queueTrafficModal').classList.remove('open');
        if (qtTimer) { clearInterval(qtTimer); qtTimer = null; }
        qtCurrent = null;
    };

    window.toggleQtPause = function () {
        qtPaused = !qtPaused;
        document.getElementById('qtPauseBtn').textContent = qtPaused ? '▶ Lanjut' : '⏸ Jeda';
    };

    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape' && document.getElementById('queueTrafficModal').classList.contains('open')) {
            window.closeQueueTrafficModal();
        }
    });
})();
</script>

</div><!-- /#main-content -->

<script>
window.INC_BILLING_CFG = <?= json_encode([
    'defaultParent'  => $selectedParent !== '__ALL__' ? $selectedParent : ($activeDefaultParent !== '' ? $activeDefaultParent : 'none'),
    'defaultDueDate' => $defaultDueYmd,
    'autoOpen'       => $autoOpen,
    'filterStatus'   => $filterStatus,
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
</script>
<script src="<?= incEsc(backend_asset('js/income-billing.js')) ?>"></script>
</body>
</html>
