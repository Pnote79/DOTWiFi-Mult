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

// Endpoint detail trafik Simple Queue untuk panel pelanggan.
if ($_SERVER['REQUEST_METHOD'] === 'GET' && isset($_GET['traffic_queue'])) {
    header('Content-Type: application/json; charset=UTF-8');

    $trafficQueueId = trim((string) $_GET['traffic_queue']);
    if ($trafficQueueId === '') {
        http_response_code(400);
        echo json_encode(['ok' => false, 'error' => 'Queue ID tidak valid.'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    try {
        $trafficApi = $connectRouter();
        $trafficRows = $trafficApi->comm('/queue/simple/print', [
            '?.id=' . $trafficQueueId,
            '.proplist' => '.id,name,target,parent,max-limit,bytes,rate,bytes-in,bytes-out,rate-in,rate-out,packets,disabled',
        ]);

        if (!is_array($trafficRows) || empty($trafficRows)) {
            throw new RuntimeException('Simple Queue tidak ditemukan.');
        }

        $trafficQueue = $trafficRows[0];
        $bytesText = (string) ($trafficQueue['bytes'] ?? '');
        if ($bytesText === '' && isset($trafficQueue['bytes-in'], $trafficQueue['bytes-out'])) {
            $bytesText = (string) $trafficQueue['bytes-in'] . '/' . (string) $trafficQueue['bytes-out'];
        }
        $bytes = explode('/', $bytesText !== '' ? $bytesText : '0/0', 2);
        $rateText = (string) ($trafficQueue['rate'] ?? '');
        if ($rateText === '' && isset($trafficQueue['rate-in'], $trafficQueue['rate-out'])) {
            $rateText = (string) $trafficQueue['rate-in'] . '/' . (string) $trafficQueue['rate-out'];
        }
        $rate = explode('/', $rateText !== '' ? $rateText : '0/0', 2);

        $parseTrafficNumber = static function (mixed $value): float {
            $text = strtolower(trim((string) $value));
            if ($text === '') {
                return 0.0;
            }
            if (preg_match('/([0-9]+(?:\.[0-9]+)?)/', $text, $match) !== 1) {
                return 0.0;
            }
            $number = (float) $match[1];
            if (str_contains($text, 'g')) {
                $number *= 1000000000;
            } elseif (str_contains($text, 'm')) {
                $number *= 1000000;
            } elseif (str_contains($text, 'k')) {
                $number *= 1000;
            }
            return $number;
        };

        echo json_encode([
            'ok' => true,
            'queue' => [
                'id' => (string) ($trafficQueue['.id'] ?? $trafficQueueId),
                'name' => (string) ($trafficQueue['name'] ?? ''),
                'target' => (string) ($trafficQueue['target'] ?? ''),
                'parent' => (string) ($trafficQueue['parent'] ?? 'none'),
                'max_limit' => (string) ($trafficQueue['max-limit'] ?? ''),
                'disabled' => (string) ($trafficQueue['disabled'] ?? 'false'),
                'total_upload' => $parseTrafficNumber($bytes[0] ?? 0),
                'total_download' => $parseTrafficNumber($bytes[1] ?? 0),
                'rate_upload' => $parseTrafficNumber($rate[0] ?? 0),
                'rate_download' => $parseTrafficNumber($rate[1] ?? 0),
            ],
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $trafficApi->disconnect();
        exit;
    } catch (Throwable $exception) {
        if (isset($trafficApi) && $trafficApi instanceof RouterosAPI) {
            $trafficApi->disconnect();
        }
        http_response_code(502);
        echo json_encode([
            'ok' => false,
            'error' => 'Gagal membaca trafik Simple Queue: ' . $exception->getMessage(),
        ], JSON_UNESCAPED_UNICODE);
        exit;
    }
}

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
                                <button type="button" class="client-name client-name-button"
                                        data-queue-id="<?= incEsc($row['id']) ?>"
                                        data-client-name="<?= incEsc($row['display_name'] ?? $row['name']) ?>"
                                        onclick="openTrafficDetail(this)"
                                        title="Lihat detail total dan trafik live pelanggan">
                                    <?php if (!empty($row['customer_id'])): ?>
                                        <span class="meta-chip" style="margin-right:4px;">#<?= incEsc($row['customer_id']) ?></span>
                                    <?php endif; ?>
                                    <?= incEsc($row['display_name'] ?? $row['name']) ?>
                                    <span class="traffic-link">↗ Trafik</span>
                                </button>
                                <span class="client-meta">
                                    <?php if (($row['display_name'] ?? $row['name']) !== $row['name']): ?>
                                        <span title="Nama asli di MikroTik">MT: <?= incEsc($row['name']) ?></span>
                                        <span>·</span>
                                    <?php endif; ?>
                                    <span><?= incEsc($row['host'] ?: $row['target']) ?></span>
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

                                    <button type="button" class="btn-wa-mini"
                                            onclick="sendWaInvoicePdf(this)"
                                            data-pdf-url="<?= incEsc($inv['pdf_dl_url']) ?>"
                                            data-pdf-name="<?= incEsc($inv['pdf_name']) ?>"
                                            data-wa="<?= incEsc($inv['wa_digits']) ?>"
                                            data-msg="<?= incEsc($inv['wa_msg']) ?>"
                                            data-client="<?= incEsc($row['name']) ?>"
                                            title="Kirim Invoice PDF via WhatsApp">
                                        💬 WA
                                    </button>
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

</div><!-- /#main-content -->

<script>
window.INC_BILLING_CFG = <?= json_encode([
    'defaultParent'  => $selectedParent !== '__ALL__' ? $selectedParent : ($activeDefaultParent !== '' ? $activeDefaultParent : 'none'),
    'defaultDueDate' => $defaultDueYmd,
    'autoOpen'       => $autoOpen,
    'filterStatus'   => $filterStatus,
    'trafficUrl'     => strtok($_SERVER['REQUEST_URI'] ?? '', '?') ?: '',
], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
</script>
<script src="<?= incEsc(backend_asset('js/income-billing.js')) ?>"></script>
</body>
</html>
