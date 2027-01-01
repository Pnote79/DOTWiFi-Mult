<?php
/**
 * ==========================================================================
 * dashboard.php — Laporan Pendapatan (Voucher, Bulanan) & Pengeluaran
 * Path    : simple/app/admin/income/dashboard.php
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';
require_once __DIR__ . '/../../../includes/routeros_api.class.php';
require_once __DIR__ . '/../../../../db/expenses.php';
require_once __DIR__ . '/../../../../db/income_logs.php';

session_ensure();

if (($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ' . URL_LOGIN);
    exit;
}

function incEsc(string|int|float|null $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function normalizeDate(string $value): ?string
{
    $value = trim($value);
    if (preg_match('/^(\d{4}-\d{2}-\d{2})/', $value, $match)) {
        $date = DateTime::createFromFormat('!Y-m-d', $match[1]);
        if ($date && $date->format('Y-m-d') === $match[1]) {
            return $match[1];
        }
    }
    // Format Mikhmon RouterOS v6/v7: jun/28/2026 atau Jun/28/2026
    if (preg_match('/^([A-Za-z]{3})\/(\d{1,2})\/(\d{4})/', $value, $match)) {
        $date = DateTime::createFromFormat('!M/d/Y', ucfirst(strtolower($match[1])) . '/' . $match[2] . '/' . $match[3]);
        if ($date) {
            return $date->format('Y-m-d');
        }
    }
    return null;
}

/**
 * Voucher (Mikhmon):
 *   name=2026-06-28-|-14:27:04-|-8352-|-1500-|-10.10.1.93-|-80:E4:BA:03:6F:D8-|-1d-|-1-HARI-|-vc-apk|AbdulSho|2000|2026-06-23
 *   comment=mikhmon
 *   -> Nilai masuk admin WAJIB ambil field index [3] (1500), BUKAN harga jual di index [8] (2000).
 *      Selisih (2000 - 1500 = 500) dicatat terpisah sebagai komisi/margin seller.
 *
 * Bulanan:
 *   name=PPPoE|1.Cayla-SOKA|100000|2026-11-06
 *   comment=DoITWifi
 */
function parseIncomeRecord(array $item): ?array
{
    $name    = trim((string) ($item['name'] ?? ''));
    $comment = strtolower(trim((string) ($item['comment'] ?? '')));

    if ($name === '') {
        return null;
    }

    $date         = null;
    $saleTime     = '';
    $amount       = null;
    $type         = null;
    $label        = '';
    $subLabel     = '';
    $retailPrice  = 0;
    $sellerMargin = 0;

    if (str_contains($name, '-|-') || str_contains($comment, 'mikhmon')) {
        $parts = explode('-|-', $name);
        if (count($parts) < 4) {
            return null;
        }
        $date      = normalizeDate((string) $parts[0]);
        $saleTime  = trim((string) ($parts[1] ?? ''));
        // Ambil nilai bersih masuk admin dari kolom [3] (mis. 1500), bukan harga jual retail di kolom [8] (mis. 2000)
        $priceText = preg_replace('/[^\d]/', '', trim((string) ($parts[3] ?? ''))) ?? '';
        if ($priceText === '') {
            return null;
        }
        $amount  = (int) $priceText;
        $type    = 'Voucher';
        $code    = trim((string) ($parts[2] ?? 'Voucher'));
        $profile = trim((string) ($parts[7] ?? ''));
        $label   = $code !== '' ? $code : 'Voucher';

        $metaNotes = [];
        if ($profile !== '') {
            $metaNotes[] = $profile;
        }
        if (isset($parts[8]) && trim((string) $parts[8]) !== '') {
            $metaParts = array_map('trim', explode('|', (string) $parts[8]));
            $seller    = trim((string) ($metaParts[1] ?? ''));
            $retailRaw = preg_replace('/[^\d]/', '', (string) ($metaParts[2] ?? '')) ?? '';
            if ($seller !== '') {
                $metaNotes[] = 'Seller: ' . $seller;
            }
            if ($retailRaw !== '') {
                $retailPrice = (int) $retailRaw;
                if ($retailPrice > $amount) {
                    $sellerMargin = $retailPrice - $amount;
                }
            }
        }
        $subLabel = implode(' · ', $metaNotes);
    } elseif (str_contains($comment, 'doitwifi')) {
        $parts = explode('|', $name);
        if (count($parts) < 4) {
            return null;
        }
        $priceText = preg_replace('/[^\d]/', '', (string) $parts[2]) ?? '';
        $date      = normalizeDate((string) end($parts));
        if ($priceText === '') {
            return null;
        }
        $amount = (int) $priceText;
        $type   = 'Bulanan';
        $label  = trim((string) ($parts[1] ?? 'Member'));
    } else {
        return null;
    }

    if ($date === null || $amount <= 0) {
        return null;
    }

    return [
        'date'          => $date,
        'time'          => $saleTime,
        'amount'        => $amount,
        'retail_price'  => $retailPrice,
        'seller_margin' => $sellerMargin,
        'type'          => $type,
        'label'         => $label,
        'sub_label'     => $subLabel,
        'source'        => 'Script',
        'dedup_key'     => incomeLogMakeDedupKey($type, $date, $saleTime, $label, $amount),
    ];
}

$months = [
    1 => 'Januari',  2 => 'Februari', 3 => 'Maret',     4 => 'April',
    5 => 'Mei',      6 => 'Juni',     7 => 'Juli',      8 => 'Agustus',
    9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
];

$currentMonth = (int) date('n');
$currentYear  = (int) date('Y');

$filterMonth = filter_input(INPUT_GET, 'bulan', FILTER_VALIDATE_INT);
$filterYear  = filter_input(INPUT_GET, 'tahun', FILTER_VALIDATE_INT);
$activeTab   = strtolower(trim((string) ($_GET['tab'] ?? 'ringkasan')));
if (!in_array($activeTab, ['ringkasan', 'pengeluaran'], true)) {
    $activeTab = 'ringkasan';
}

if (!$filterMonth || $filterMonth < 1 || $filterMonth > 12) {
    $filterMonth = $currentMonth;
}
if (!$filterYear || $filterYear < 2000 || $filterYear > 2100) {
    $filterYear = $currentYear;
}

$activeRouterId = defined('ROUTER_ID') && (int) ROUTER_ID > 0
    ? (int) ROUTER_ID
    : (int) ($_SESSION['active_router_id'] ?? 0);

if (empty($_SESSION['csrf_income_expenses'])) {
    $_SESSION['csrf_income_expenses'] = bin2hex(random_bytes(32));
}
$csrfToken = (string) $_SESSION['csrf_income_expenses'];

$expenseCats       = expenseCategories();
$incomeStorageMode = incomeStorageMode();

/* ---------- PROSES CRUD PENGELUARAN & MODE SIMPAN ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $redirectMonth = $filterMonth;
    $redirectYear  = $filterYear;
    $redirectTab   = 'pengeluaran';
    try {
        $postedCsrf = (string) ($_POST['csrf'] ?? '');
        if (!hash_equals($csrfToken, $postedCsrf)) {
            throw new RuntimeException('Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.');
        }

        $action = trim((string) ($_POST['action'] ?? ''));
        $rm     = (int) ($_POST['filter_bulan'] ?? $filterMonth);
        $ry     = (int) ($_POST['filter_tahun'] ?? $filterYear);
        if ($rm >= 1 && $rm <= 12) {
            $redirectMonth = $rm;
        }
        if ($ry >= 2000 && $ry <= 2100) {
            $redirectYear = $ry;
        }

        if ($action === 'save_income_mode') {
            $newMode = strtolower(trim((string) ($_POST['income_storage_mode'] ?? 'both')));
            if (!in_array($newMode, ['script', 'db', 'both'], true)) {
                $newMode = 'both';
            }
            incomeStorageSaveMode($newMode);
            $modeLabel = match ($newMode) {
                'db'     => 'Database SQLite Saja',
                'script' => 'System Script MikroTik Saja',
                default  => 'Keduanya (Script + Database)',
            };
            $redirectTab = $activeTab;
            $_SESSION['income_flash'] = [
                'type' => 'success',
                'msg'  => 'Opsi penyimpanan pendapatan & tagihan diubah menjadi: ' . $modeLabel . '.',
            ];
        } elseif ($action === 'add_expense') {
            $expDate = expenseNormalizeDate((string) ($_POST['exp_date'] ?? ''));
            $amount  = (int) preg_replace('/\D+/', '', (string) ($_POST['amount'] ?? '0'));
            expenseCreate([
                'router_id'  => $activeRouterId,
                'exp_date'   => $expDate,
                'category'   => (string) ($_POST['category'] ?? 'lainnya'),
                'title'      => (string) ($_POST['title'] ?? ''),
                'amount'     => $amount,
                'notes'      => (string) ($_POST['notes'] ?? ''),
                'created_by' => (string) ($_SESSION['username'] ?? 'admin'),
            ]);
            // Arahkan ke bulan dari tanggal pengeluaran yang baru dicatat
            $expTs = strtotime($expDate);
            if ($expTs !== false) {
                $redirectMonth = (int) date('n', $expTs);
                $redirectYear  = (int) date('Y', $expTs);
            }
            $_SESSION['income_flash'] = [
                'type' => 'success',
                'msg'  => 'Pengeluaran sebesar Rp ' . number_format($amount, 0, ',', '.') . ' berhasil ditambahkan dan langsung memotong pendapatan bulan ' . ($months[$redirectMonth] ?? '') . ' ' . $redirectYear . '.',
            ];
        } elseif ($action === 'edit_expense') {
            $id      = (int) ($_POST['id'] ?? 0);
            $expDate = expenseNormalizeDate((string) ($_POST['exp_date'] ?? ''));
            $amount  = (int) preg_replace('/\D+/', '', (string) ($_POST['amount'] ?? '0'));
            expenseUpdate($id, [
                'exp_date' => $expDate,
                'category' => (string) ($_POST['category'] ?? 'lainnya'),
                'title'    => (string) ($_POST['title'] ?? ''),
                'amount'   => $amount,
                'notes'    => (string) ($_POST['notes'] ?? ''),
            ], $activeRouterId);
            $_SESSION['income_flash'] = [
                'type' => 'success',
                'msg'  => 'Data pengeluaran berhasil diperbarui.',
            ];
        } elseif ($action === 'delete_expense') {
            $id = (int) ($_POST['id'] ?? 0);
            expenseDelete($id, $activeRouterId);
            $_SESSION['income_flash'] = [
                'type' => 'success',
                'msg'  => 'Pengeluaran berhasil dihapus. Pendapatan bersih otomatis dihitung ulang.',
            ];
        } else {
            throw new RuntimeException('Aksi tidak dikenal.');
        }
    } catch (Throwable $ex) {
        $_SESSION['income_flash'] = [
            'type' => 'error',
            'msg'  => $ex->getMessage(),
        ];
    }

    header('Location: ' . URL_INCOME_DASHBOARD . '?bulan=' . $redirectMonth . '&tahun=' . $redirectYear . '&tab=' . $redirectTab);
    exit;
}

$flash = $_SESSION['income_flash'] ?? null;
unset($_SESSION['income_flash']);

// Navigasi bulan sebelumnya / berikutnya
$prevTs = mktime(0, 0, 0, $filterMonth - 1, 1, $filterYear);
$nextTs = mktime(0, 0, 0, $filterMonth + 1, 1, $filterYear);

$records = [];
$seenKeys = [];
$error   = null;

// 1. Baca dari /system/script MikroTik
try {
    if (!defined('ROUTER_HOST') || ROUTER_HOST === '' || !defined('ROUTER_USER') || !defined('ROUTER_PASS')) {
        throw new RuntimeException('Konfigurasi router belum lengkap.');
    }

    $API           = new RouterosAPI();
    $API->debug    = false;
    $API->port     = defined('ROUTER_PORT') ? (int) ROUTER_PORT : 8728;
    $API->timeout  = 5;
    $API->attempts = 1;

    if (!$API->connect((string) ROUTER_HOST, (string) ROUTER_USER, (string) ROUTER_PASS)) {
        throw new RuntimeException('Tidak dapat terhubung ke router.');
    }

    try {
        $scripts = $API->comm('/system/script/print', [
            '.proplist' => 'name,comment',
        ]);
        if (is_array($scripts)) {
            foreach ($scripts as $script) {
                $record = parseIncomeRecord($script);
                if ($record !== null) {
                    $dk = (string) ($record['dedup_key'] ?? '');
                    if ($dk !== '' && isset($seenKeys[$dk])) {
                        continue;
                    }
                    if ($dk !== '') {
                        $seenKeys[$dk] = true;
                    }
                    $records[] = $record;
                }
            }
        }
    } finally {
        $API->disconnect();
    }
} catch (Throwable $exception) {
    error_log('Income dashboard error: ' . $exception->getMessage());
    $error = 'Router tidak terjangkau — menampilkan data pendapatan yang tersimpan di Database.';
}

// 2. Baca dari Database SQLite (income_logs) tanpa dobel
$dbIncomeYears = [];
try {
    $dbIncomeYears = incomeLogAvailableYears();
    $dbLogs        = incomeLogListForMonth($filterMonth, $filterYear, $activeRouterId);
    foreach ($dbLogs as $dl) {
        $type   = strtolower((string) ($dl['type'] ?? 'voucher')) === 'bulanan' ? 'Bulanan' : 'Voucher';
        $date   = (string) ($dl['sale_date'] ?? '');
        $time   = (string) ($dl['sale_time'] ?? '');
        $label  = (string) ($dl['username'] ?? ($type === 'Bulanan' ? 'Member' : 'Voucher'));
        $amount = max(0, (int) ($dl['amount'] ?? 0));
        $retail = max(0, (int) ($dl['retail'] ?? 0));
        if ($date === '' || $amount <= 0) {
            continue;
        }
        $dk = (string) ($dl['dedup_key'] ?? incomeLogMakeDedupKey($type, $date, $time, $label, $amount));
        if (isset($seenKeys[$dk])) {
            continue;
        }
        $seenKeys[$dk] = true;

        $metaNotes = [];
        if (trim((string) ($dl['profile'] ?? '')) !== '') {
            $metaNotes[] = trim((string) $dl['profile']);
        }
        if (trim((string) ($dl['seller'] ?? '')) !== '') {
            $metaNotes[] = 'Seller: ' . trim((string) $dl['seller']);
        }
        $records[] = [
            'date'          => $date,
            'time'          => $time,
            'amount'        => $amount,
            'retail_price'  => $retail,
            'seller_margin' => $retail > $amount ? ($retail - $amount) : 0,
            'type'          => $type,
            'label'         => $label,
            'sub_label'     => implode(' · ', $metaNotes),
            'source'        => 'DB',
            'dedup_key'     => $dk,
        ];
    }
} catch (Throwable $e) {
    error_log('Income DB logs read error: ' . $e->getMessage());
}

/* ---------- AMBIL PENGELUARAN BULAN INI ---------- */
$monthExpenses = [];
$expenseError  = null;
$expenseYears  = [];
try {
    $monthExpenses = expenseListForMonth($filterMonth, $filterYear, $activeRouterId);
    $expenseYears  = expenseAvailableYears();
} catch (Throwable $e) {
    error_log('Income expenses error: ' . $e->getMessage());
    $expenseError = 'Gagal membaca data pengeluaran: ' . $e->getMessage();
}

$voucherIncome       = 0;
$voucherSellerMargin = 0;
$voucherCount        = 0;
$monthlyIncome       = 0;
$monthlyCount        = 0;
$monthRecords        = [];

$daysInMonth  = (int) date('t', mktime(0, 0, 0, $filterMonth, 1, $filterYear));
$dailyVoucher = array_fill(1, $daysInMonth, 0);
$dailyMonthly = array_fill(1, $daysInMonth, 0);
$dailyExpense = array_fill(1, $daysInMonth, 0);

foreach ($records as $record) {
    $ts = strtotime($record['date']);
    if ($ts === false) {
        continue;
    }
    if ((int) date('n', $ts) !== $filterMonth || (int) date('Y', $ts) !== $filterYear) {
        continue;
    }

    $day = (int) date('j', $ts);
    if ($record['type'] === 'Voucher') {
        $voucherIncome       += $record['amount'];
        $voucherSellerMargin += (int) ($record['seller_margin'] ?? 0);
        $voucherCount++;
        $dailyVoucher[$day] += $record['amount'];
    } else {
        $monthlyIncome += $record['amount'];
        $monthlyCount++;
        $dailyMonthly[$day] += $record['amount'];
    }
    $monthRecords[] = $record;
}

$totalExpense      = 0;
$expenseByCategory = [];
foreach ($expenseCats as $catKey => $catMeta) {
    $expenseByCategory[$catKey] = 0;
}
foreach ($monthExpenses as $exp) {
    $amt = max(0, (int) ($exp['amount'] ?? 0));
    $cat = (string) ($exp['category'] ?? 'lainnya');
    if (!isset($expenseByCategory[$cat])) {
        $cat = 'lainnya';
    }
    $totalExpense += $amt;
    $expenseByCategory[$cat] += $amt;

    $ts = strtotime((string) ($exp['exp_date'] ?? ''));
    if ($ts !== false && (int) date('n', $ts) === $filterMonth && (int) date('Y', $ts) === $filterYear) {
        $day = (int) date('j', $ts);
        $dailyExpense[$day] += $amt;
    }
}

usort($monthRecords, static fn($a, $b) => strcmp($b['date'], $a['date']));

$totalIncome       = $voucherIncome + $monthlyIncome;
$netIncome         = $totalIncome - $totalExpense;
$totalCount        = $voucherCount + $monthlyCount;
$voucherPct        = $totalIncome > 0 ? round(($voucherIncome / $totalIncome) * 100, 1) : 0;
$monthlyPct        = $totalIncome > 0 ? round(($monthlyIncome / $totalIncome) * 100, 1) : 0;
$expenseRatioPct   = $totalIncome > 0 ? min(100, round(($totalExpense / $totalIncome) * 100, 1)) : ($totalExpense > 0 ? 100 : 0);
$selectedMonthName = $months[$filterMonth];
$defaultExpDate    = ($filterMonth === $currentMonth && $filterYear === $currentYear)
    ? date('Y-m-d')
    : sprintf('%04d-%02d-01', $filterYear, $filterMonth);

$years = range($currentYear + 2, $currentYear - 5);
foreach ($records as $r) {
    $ry = (int) substr($r['date'], 0, 4);
    if ($ry >= 2000 && !in_array($ry, $years, true)) {
        $years[] = $ry;
    }
}
foreach ($expenseYears as $ey) {
    if (!in_array($ey, $years, true)) {
        $years[] = $ey;
    }
}
foreach ($dbIncomeYears as $dy) {
    if (!in_array($dy, $years, true)) {
        $years[] = $dy;
    }
}
rsort($years);
$years = array_values(array_unique($years));

$pageTitle = $activeTab === 'pengeluaran' ? 'Pengeluaran & Income' : 'Laporan Pendapatan';
$bodyClass = 'light';

$pageCss = 'css/income-dashboard.css';
include __DIR__ . '/../../../partials/layout.php';
?>

<header class="inc-topbar">
    <h1><?= $activeTab === 'pengeluaran' ? '💸 Kelola Pengeluaran' : '📊 Laporan Pendapatan' ?></h1>
    <div class="inc-nav-pills">
        <a href="?bulan=<?= $filterMonth ?>&tahun=<?= $filterYear ?>&tab=ringkasan" class="inc-pill <?= $activeTab === 'ringkasan' ? 'active' : '' ?>">📊 Ringkasan Income</a>
        <a href="?bulan=<?= $filterMonth ?>&tahun=<?= $filterYear ?>&tab=pengeluaran" class="inc-pill exp-btn <?= $activeTab === 'pengeluaran' ? 'active' : '' ?>">💸 Pengeluaran<?= count($monthExpenses) > 0 ? ' (' . count($monthExpenses) . ')' : '' ?></a>
        <a href="<?= incEsc(URL_INCOME_LIST) ?>" class="inc-pill">📋 Tagihan Bulanan</a>
        <a href="<?= incEsc(URL_INCOME_LIST) ?>?open=add" class="inc-pill add-btn">➕ Tambah Pelanggan</a>
        <a href="<?= incEsc(URL_INCOME_LIST) ?>?open=parent" class="inc-pill parent-btn">🗂️ Kelola Parent</a>
    </div>
</header>

<div class="inc-wrap">
    <?php if (is_array($flash) && !empty($flash['msg'])): ?>
        <div class="inc-alert <?= ($flash['type'] ?? '') === 'success' ? 'success' : '' ?>" role="alert">
            <?= ($flash['type'] ?? '') === 'success' ? '✅' : '⚠️' ?> <?= incEsc((string) $flash['msg']) ?>
        </div>
    <?php endif; ?>

    <?php if ($error !== null): ?>
        <div class="inc-alert" role="alert">⚠️ <?= incEsc($error) ?></div>
    <?php endif; ?>

    <?php if ($expenseError !== null): ?>
        <div class="inc-alert" role="alert">⚠️ <?= incEsc($expenseError) ?></div>
    <?php endif; ?>

    <!-- FILTER BULAN & TAHUN -->
    <form method="get" class="inc-filter-bar">
        <input type="hidden" name="tab" value="<?= incEsc($activeTab) ?>">
        <div class="inc-month-nav">
            <a class="inc-btn" href="?bulan=<?= (int) date('n', $prevTs) ?>&tahun=<?= (int) date('Y', $prevTs) ?>&tab=<?= incEsc($activeTab) ?>" title="Bulan Sebelumnya">◀</a>
            <select id="bulan" name="bulan" class="inc-select" onchange="this.form.submit()">
                <?php foreach ($months as $num => $name): ?>
                    <option value="<?= $num ?>" <?= $filterMonth === $num ? 'selected' : '' ?>><?= incEsc($name) ?></option>
                <?php endforeach; ?>
            </select>
            <select id="tahun" name="tahun" class="inc-select" onchange="this.form.submit()">
                <?php foreach ($years as $y): ?>
                    <option value="<?= (int) $y ?>" <?= $filterYear === (int) $y ? 'selected' : '' ?>><?= (int) $y ?></option>
                <?php endforeach; ?>
            </select>
            <a class="inc-btn" href="?bulan=<?= (int) date('n', $nextTs) ?>&tahun=<?= (int) date('Y', $nextTs) ?>&tab=<?= incEsc($activeTab) ?>" title="Bulan Berikutnya">▶</a>
        </div>
        <div class="inc-month-nav">
            <a class="inc-btn" href="?bulan=<?= $currentMonth ?>&tahun=<?= $currentYear ?>&tab=<?= incEsc($activeTab) ?>">Bulan Ini</a>
            <button type="submit" class="inc-btn primary">🔍 Tampilkan</button>
        </div>
    </form>

    <!-- OPSI SUMBER SIMPAN PENDAPATAN & TAGIHAN -->
    <form method="post" class="inc-filter-bar" style="padding-top:8px;padding-bottom:8px;">
        <input type="hidden" name="csrf" value="<?= incEsc($csrfToken) ?>">
        <input type="hidden" name="action" value="save_income_mode">
        <input type="hidden" name="filter_bulan" value="<?= $filterMonth ?>">
        <input type="hidden" name="filter_tahun" value="<?= $filterYear ?>">
        <div class="inc-month-nav" style="font-size:.82rem;font-weight:700;">
            <span>💾 Simpan Pendapatan / Tagihan:</span>
            <select name="income_storage_mode" class="inc-select" onchange="this.form.submit()">
                <option value="both" <?= $incomeStorageMode === 'both' ? 'selected' : '' ?>>Keduanya (Script + DB)</option>
                <option value="script" <?= $incomeStorageMode === 'script' ? 'selected' : '' ?>>System Script Saja</option>
                <option value="db" <?= $incomeStorageMode === 'db' ? 'selected' : '' ?>>Database SQLite Saja</option>
            </select>
        </div>
        <span style="font-size:.76rem;color:#64748b;">Pembacaan otomatis gabung Script + DB (anti-dobel)</span>
    </form>

    <!-- 4 KARTU RINGKASAN (OTOMATIS POTONG PENGELUARAN) -->
    <section class="inc-stats">
        <div class="stat-card <?= $netIncome < 0 ? 'expense' : 'total' ?>">
            <div class="stat-top"><span>Pendapatan Bersih</span><span><?= $netIncome < 0 ? '📉' : '💰' ?></span></div>
            <div class="stat-val"><?= $netIncome < 0 ? '-' : '' ?>Rp <?= number_format(abs($netIncome), 0, ',', '.') ?></div>
            <div class="stat-sub">
                Kotor Rp <?= number_format($totalIncome, 0, ',', '.') ?> − Keluar Rp <?= number_format($totalExpense, 0, ',', '.') ?>
            </div>
        </div>

        <div class="stat-card voucher">
            <div class="stat-top"><span>Voucher (Net Admin)</span><span>🎟️</span></div>
            <div class="stat-val">Rp <?= number_format($voucherIncome, 0, ',', '.') ?></div>
            <div class="stat-sub">
                <?= $voucherCount ?> voucher · <?= $voucherPct ?>%<?= $voucherSellerMargin > 0 ? ' · Seller Rp ' . number_format($voucherSellerMargin, 0, ',', '.') : '' ?>
            </div>
        </div>

        <div class="stat-card bulanan">
            <div class="stat-top"><span>Pendapatan Bulanan</span><span>📅</span></div>
            <div class="stat-val">Rp <?= number_format($monthlyIncome, 0, ',', '.') ?></div>
            <div class="stat-sub"><?= $monthlyCount ?> pembayaran · <?= $monthlyPct ?>% dari kotor</div>
        </div>

        <a href="?bulan=<?= $filterMonth ?>&tahun=<?= $filterYear ?>&tab=pengeluaran" class="stat-card expense" style="text-decoration:none;">
            <div class="stat-top"><span>Pengeluaran Bulan Ini</span><span>💸</span></div>
            <div class="stat-val">Rp <?= number_format($totalExpense, 0, ',', '.') ?></div>
            <div class="stat-sub"><?= count($monthExpenses) ?> catatan · <?= $expenseRatioPct ?>% dari income kotor</div>
        </a>
    </section>

    <?php if ($activeTab === 'pengeluaran'): ?>
        <!-- ==================== TAB PENGELUARAN ==================== -->
        <section class="inc-card">
            <div class="inc-card-head">
                <h2>➕ Catat Pengeluaran Baru</h2>
                <span>Otomatis memotong Pendapatan Bersih bulan <?= incEsc($selectedMonthName . ' ' . $filterYear) ?></span>
            </div>

            <div class="exp-preset-row">
                <span style="font-size:.76rem;font-weight:700;color:var(--inc-muted);">Cepat pilih:</span>
                <button type="button" class="inc-pill" onclick="fillExpensePreset('bw','Bayar Bandwidth / Internet')">🌐 Bayar BW</button>
                <button type="button" class="inc-pill" onclick="fillExpensePreset('alat','Pembelian Alat Jaringan')">🔧 Beli Alat</button>
                <button type="button" class="inc-pill" onclick="fillExpensePreset('teknisi','Bayar Teknisi')">👷 Bayar Teknisi</button>
                <button type="button" class="inc-pill" onclick="fillExpensePreset('listrik','Bayar Listrik / Operasional')">⚡ Listrik</button>
                <button type="button" class="inc-pill" onclick="fillExpensePreset('sewa','Bayar Sewa Lokasi')">🏠 Sewa</button>
            </div>

            <form method="post" action="?bulan=<?= $filterMonth ?>&tahun=<?= $filterYear ?>&tab=pengeluaran" class="exp-form" autocomplete="off">
                <input type="hidden" name="csrf" value="<?= incEsc($csrfToken) ?>">
                <input type="hidden" name="action" value="add_expense">
                <input type="hidden" name="filter_bulan" value="<?= $filterMonth ?>">
                <input type="hidden" name="filter_tahun" value="<?= $filterYear ?>">

                <div class="exp-form-grid">
                    <div>
                        <label class="exp-lbl" for="exp_date">Tanggal *</label>
                        <input class="exp-ctrl" type="date" id="exp_date" name="exp_date" value="<?= incEsc($defaultExpDate) ?>" required>
                    </div>
                    <div>
                        <label class="exp-lbl" for="exp_cat">Kategori *</label>
                        <select class="exp-ctrl" id="exp_cat" name="category" required>
                            <?php foreach ($expenseCats as $cKey => $cMeta): ?>
                                <option value="<?= incEsc($cKey) ?>"><?= $cMeta['icon'] ?> <?= incEsc($cMeta['label']) ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="exp-span-2">
                        <label class="exp-lbl" for="exp_title">Keterangan *</label>
                        <input class="exp-ctrl" type="text" id="exp_title" name="title" maxlength="200" placeholder="Contoh: Bayar BW Dedicated / Kabel FO 100m / Jasa Teknisi" required>
                    </div>
                    <div>
                        <label class="exp-lbl" for="exp_amount">Nominal (Rp) *</label>
                        <input class="exp-ctrl" type="number" id="exp_amount" name="amount" min="1" step="1" placeholder="150000" required>
                    </div>
                    <div>
                        <label class="exp-lbl" for="exp_notes">Catatan (Opsional)</label>
                        <input class="exp-ctrl" type="text" id="exp_notes" name="notes" maxlength="500" placeholder="No. nota / nama teknisi / vendor">
                    </div>
                </div>

                <div class="exp-form-foot">
                    <span style="font-size:.77rem;color:var(--inc-muted);">Data tersimpan aman di SQLite <code>expenses</code>.</span>
                    <button type="submit" class="inc-btn primary" style="background:linear-gradient(135deg,#dc2626,#ef4444);border:0;">💾 Simpan Pengeluaran</button>
                </div>
            </form>
        </section>

        <!-- BREAKDOWN PER KATEGORI -->
        <section class="inc-card">
            <div class="inc-card-head">
                <h2>📊 Ringkasan per Kategori — <?= incEsc($selectedMonthName . ' ' . $filterYear) ?></h2>
                <span>Total: <b>Rp <?= number_format($totalExpense, 0, ',', '.') ?></b></span>
            </div>
            <div class="exp-cat-grid">
                <?php foreach ($expenseCats as $cKey => $cMeta):
                    $catSum = (int) ($expenseByCategory[$cKey] ?? 0);
                    $catPct = $totalExpense > 0 ? round(($catSum / $totalExpense) * 100, 1) : 0;
                ?>
                    <div class="exp-cat-card">
                        <div class="exp-cat-top">
                            <span><?= $cMeta['icon'] ?> <?= incEsc($cMeta['label']) ?></span>
                            <span style="color:<?= incEsc($cMeta['color']) ?>;font-weight:800;"><?= $catPct ?>%</span>
                        </div>
                        <div class="exp-cat-val">Rp <?= number_format($catSum, 0, ',', '.') ?></div>
                        <div class="exp-cat-bar">
                            <span style="width:<?= $catPct ?>%;background:<?= incEsc($cMeta['color']) ?>;"></span>
                        </div>
                    </div>
                <?php endforeach; ?>
            </div>
        </section>

        <!-- DAFTAR PENGELUARAN -->
        <section class="inc-card">
            <div class="inc-card-head">
                <h2>🧾 Daftar Pengeluaran (<?= count($monthExpenses) ?>)</h2>
                <div class="inc-nav-pills">
                    <button type="button" class="inc-pill active" data-exp-filter="all">Semua</button>
                    <?php foreach ($expenseCats as $cKey => $cMeta): ?>
                        <?php if (($expenseByCategory[$cKey] ?? 0) > 0): ?>
                            <button type="button" class="inc-pill" data-exp-filter="<?= incEsc($cKey) ?>"><?= $cMeta['icon'] ?> <?= incEsc($cKey === 'bw' ? 'BW' : ucfirst($cKey)) ?></button>
                        <?php endif; ?>
                    <?php endforeach; ?>
                </div>
            </div>

            <div class="inc-table-wrap">
                <table class="inc-table">
                    <thead>
                        <tr>
                            <th>Tanggal</th>
                            <th>Kategori</th>
                            <th>Keterangan</th>
                            <th style="text-align:right;">Nominal</th>
                            <th style="text-align:right;">Aksi</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php if (empty($monthExpenses)): ?>
                            <tr><td colspan="5" style="text-align:center;color:var(--inc-muted);padding:26px;">Belum ada catatan pengeluaran pada <?= incEsc($selectedMonthName . ' ' . $filterYear) ?>.</td></tr>
                        <?php else: ?>
                            <?php foreach ($monthExpenses as $exp):
                                $cKey  = (string) ($exp['category'] ?? 'lainnya');
                                $cMeta = $expenseCats[$cKey] ?? $expenseCats['lainnya'];
                            ?>
                                <tr class="exp-row" data-exp-cat="<?= incEsc($cKey) ?>">
                                    <td style="white-space:nowrap;color:var(--inc-muted);"><?= incEsc((string) $exp['exp_date']) ?></td>
                                    <td>
                                        <span class="badge-type e"><?= $cMeta['icon'] ?> <?= incEsc($cMeta['label']) ?></span>
                                    </td>
                                    <td>
                                        <b><?= incEsc((string) $exp['title']) ?></b>
                                        <?php if (trim((string) ($exp['notes'] ?? '')) !== ''): ?>
                                            <div style="font-size:.74rem;color:var(--inc-muted);margin-top:2px;"><?= incEsc((string) $exp['notes']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td style="text-align:right;font-weight:800;white-space:nowrap;color:#ef4444;">
                                        −Rp <?= number_format((int) $exp['amount'], 0, ',', '.') ?>
                                    </td>
                                    <td style="text-align:right;white-space:nowrap;">
                                        <button type="button" class="inc-btn btn-xs"
                                                onclick="openEditExpenseModal(this)"
                                                data-id="<?= (int) $exp['id'] ?>"
                                                data-date="<?= incEsc((string) $exp['exp_date']) ?>"
                                                data-category="<?= incEsc($cKey) ?>"
                                                data-title="<?= incEsc((string) $exp['title']) ?>"
                                                data-amount="<?= (int) $exp['amount'] ?>"
                                                data-notes="<?= incEsc((string) ($exp['notes'] ?? '')) ?>">✏️ Edit</button>
                                        <form method="post" action="?bulan=<?= $filterMonth ?>&tahun=<?= $filterYear ?>&tab=pengeluaran" style="display:inline;" onsubmit="return confirm('Hapus catatan pengeluaran ini?');">
                                            <input type="hidden" name="csrf" value="<?= incEsc($csrfToken) ?>">
                                            <input type="hidden" name="action" value="delete_expense">
                                            <input type="hidden" name="filter_bulan" value="<?= $filterMonth ?>">
                                            <input type="hidden" name="filter_tahun" value="<?= $filterYear ?>">
                                            <input type="hidden" name="id" value="<?= (int) $exp['id'] ?>">
                                            <button type="submit" class="inc-btn btn-xs danger">🗑️</button>
                                        </form>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>

        <!-- MODAL EDIT PENGELUARAN -->
        <div class="exp-modal" id="editExpenseModal" hidden>
            <div class="exp-modal-backdrop" onclick="closeEditExpenseModal()"></div>
            <div class="exp-modal-box" role="dialog" aria-modal="true" aria-labelledby="editExpTitle">
                <div class="exp-modal-hd">
                    <h3 id="editExpTitle">✏️ Edit Pengeluaran</h3>
                    <button type="button" class="exp-modal-close" onclick="closeEditExpenseModal()">×</button>
                </div>
                <form method="post" action="?bulan=<?= $filterMonth ?>&tahun=<?= $filterYear ?>&tab=pengeluaran" autocomplete="off">
                    <input type="hidden" name="csrf" value="<?= incEsc($csrfToken) ?>">
                    <input type="hidden" name="action" value="edit_expense">
                    <input type="hidden" name="filter_bulan" value="<?= $filterMonth ?>">
                    <input type="hidden" name="filter_tahun" value="<?= $filterYear ?>">
                    <input type="hidden" name="id" id="edit_exp_id">

                    <div class="exp-form-grid" style="grid-template-columns:1fr 1fr;">
                        <div>
                            <label class="exp-lbl" for="edit_exp_date">Tanggal *</label>
                            <input class="exp-ctrl" type="date" id="edit_exp_date" name="exp_date" required>
                        </div>
                        <div>
                            <label class="exp-lbl" for="edit_exp_cat">Kategori *</label>
                            <select class="exp-ctrl" id="edit_exp_cat" name="category" required>
                                <?php foreach ($expenseCats as $cKey => $cMeta): ?>
                                    <option value="<?= incEsc($cKey) ?>"><?= $cMeta['icon'] ?> <?= incEsc($cMeta['label']) ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div style="grid-column:1 / -1;">
                            <label class="exp-lbl" for="edit_exp_title">Keterangan *</label>
                            <input class="exp-ctrl" type="text" id="edit_exp_title" name="title" maxlength="200" required>
                        </div>
                        <div>
                            <label class="exp-lbl" for="edit_exp_amount">Nominal (Rp) *</label>
                            <input class="exp-ctrl" type="number" id="edit_exp_amount" name="amount" min="1" step="1" required>
                        </div>
                        <div>
                            <label class="exp-lbl" for="edit_exp_notes">Catatan</label>
                            <input class="exp-ctrl" type="text" id="edit_exp_notes" name="notes" maxlength="500">
                        </div>
                    </div>

                    <div class="exp-form-foot" style="margin-top:16px;">
                        <button type="button" class="inc-btn" onclick="closeEditExpenseModal()">Batal</button>
                        <button type="submit" class="inc-btn primary">💾 Simpan Perubahan</button>
                    </div>
                </form>
            </div>
        </div>
    <?php else: ?>
        <!-- ==================== TAB RINGKASAN INCOME ==================== -->
        <!-- KOMPOSISI & GRAFIK HARIAN -->
        <section class="inc-card">
            <div class="inc-card-head">
                <h2>📈 Tren Harian — <?= incEsc($selectedMonthName . ' ' . $filterYear) ?></h2>
                <span>Voucher, Bulanan &amp; Pengeluaran</span>
            </div>

            <div class="ratio-bar" aria-label="Proporsi Pendapatan">
                <div class="ratio-v" style="width: <?= $voucherPct ?>%;"></div>
                <div class="ratio-b" style="width: <?= $monthlyPct ?>%;"></div>
            </div>
            <div class="ratio-legend" style="margin-bottom:16px;">
                <span><i class="dot" style="background:#2563eb;"></i>Voucher: <b><?= $voucherPct ?>%</b> (Rp <?= number_format($voucherIncome, 0, ',', '.') ?>)</span>
                <span><i class="dot" style="background:#7c3aed;"></i>Bulanan: <b><?= $monthlyPct ?>%</b> (Rp <?= number_format($monthlyIncome, 0, ',', '.') ?>)</span>
                <span><i class="dot" style="background:#ef4444;"></i>Pengeluaran: <b><?= $expenseRatioPct ?>%</b> (Rp <?= number_format($totalExpense, 0, ',', '.') ?>)</span>
            </div>

            <div class="chart-box">
                <canvas id="incomeDailyChart"></canvas>
            </div>
        </section>

        <!-- TRANSAKSI TERBARU BULAN INI -->
        <section class="inc-card">
            <div class="inc-card-head">
                <h2>🧾 Riwayat Transaksi (<?= count($monthRecords) + count($monthExpenses) ?>)</h2>
                <div class="inc-nav-pills">
                    <button type="button" class="inc-pill active" data-type-filter="all">Semua</button>
                    <button type="button" class="inc-pill" data-type-filter="Voucher">Voucher</button>
                    <button type="button" class="inc-pill" data-type-filter="Bulanan">Bulanan</button>
                    <button type="button" class="inc-pill" data-type-filter="Pengeluaran">Pengeluaran</button>
                </div>
            </div>
            <div class="inc-table-wrap">
                <table class="inc-table">
                    <thead>
                        <tr>
                            <th>Tanggal</th>
                            <th>Jenis</th>
                            <th>Keterangan</th>
                            <th style="text-align:right;">Nominal</th>
                        </tr>
                    </thead>
                    <tbody id="txBody">
                        <?php
                        $combined = [];
                        foreach ($monthRecords as $rec) {
                            $combined[] = $rec;
                        }
                        foreach ($monthExpenses as $exp) {
                            $cKey  = (string) ($exp['category'] ?? 'lainnya');
                            $cMeta = $expenseCats[$cKey] ?? $expenseCats['lainnya'];
                            $combined[] = [
                                'date'      => (string) ($exp['exp_date'] ?? ''),
                                'amount'    => max(0, (int) ($exp['amount'] ?? 0)),
                                'type'      => 'Pengeluaran',
                                'label'     => (string) ($exp['title'] ?? 'Pengeluaran'),
                                'sub_label' => $cMeta['icon'] . ' ' . $cMeta['label'] . (trim((string) ($exp['notes'] ?? '')) !== '' ? ' · ' . trim((string) $exp['notes']) : ''),
                            ];
                        }
                        usort($combined, static fn($a, $b) => strcmp($b['date'], $a['date']));
                        ?>
                        <?php if (empty($combined)): ?>
                            <tr><td colspan="4" style="text-align:center;color:var(--inc-muted);padding:24px;">Belum ada data transaksi pada <?= incEsc($selectedMonthName . ' ' . $filterYear) ?>.</td></tr>
                        <?php else: ?>
                            <?php foreach (array_slice($combined, 0, 100) as $rec): ?>
                                <tr class="tx-row" data-type="<?= incEsc($rec['type']) ?>">
                                    <td style="white-space:nowrap;color:var(--inc-muted);"><?= incEsc($rec['date']) ?></td>
                                    <td>
                                        <?php if ($rec['type'] === 'Pengeluaran'): ?>
                                            <span class="badge-type e">Pengeluaran</span>
                                        <?php else: ?>
                                            <span class="badge-type <?= $rec['type'] === 'Voucher' ? 'v' : 'b' ?>">
                                                <?= incEsc($rec['type']) ?>
                                            </span>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <b><?= incEsc($rec['label']) ?></b>
                                        <?php if (!empty($rec['sub_label'])): ?>
                                            <div style="font-size:.74rem;color:var(--inc-muted);margin-top:2px;"><?= incEsc($rec['sub_label']) ?></div>
                                        <?php endif; ?>
                                    </td>
                                    <td style="text-align:right;font-weight:800;white-space:nowrap;<?= $rec['type'] === 'Pengeluaran' ? 'color:#ef4444;' : '' ?>">
                                        <?= $rec['type'] === 'Pengeluaran' ? '−' : '' ?>Rp <?= number_format($rec['amount'], 0, ',', '.') ?>
                                        <?php if (!empty($rec['seller_margin'])): ?>
                                            <div style="font-size:.71rem;font-weight:600;color:var(--inc-muted);">
                                                Jual Rp <?= number_format((int) $rec['retail_price'], 0, ',', '.') ?> · Seller Rp <?= number_format((int) $rec['seller_margin'], 0, ',', '.') ?>
                                            </div>
                                        <?php endif; ?>
                                    </td>
                                </tr>
                            <?php endforeach; ?>
                        <?php endif; ?>
                    </tbody>
                </table>
            </div>
        </section>
    <?php endif; ?>
</div>

</div><!-- /#main-content -->

<script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
<script>
window.INC_DASH_CFG = <?= json_encode([
    'labels'      => array_map(static fn($d) => (string) $d, range(1, $daysInMonth)),
    'voucherData' => array_values($dailyVoucher),
    'monthlyData' => array_values($dailyMonthly),
    'expenseData' => array_values($dailyExpense),
]) ?>;
</script>
<script src="<?= incEsc(backend_asset('js/income-dashboard.js')) ?>"></script>
</body>
</html>
