<?php
/**
 * ==========================================================================
 * dashboard.php — Laporan Pendapatan (Voucher & Bulanan)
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
        'amount'        => $amount,
        'retail_price'  => $retailPrice,
        'seller_margin' => $sellerMargin,
        'type'          => $type,
        'label'         => $label,
        'sub_label'     => $subLabel,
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

if (!$filterMonth || $filterMonth < 1 || $filterMonth > 12) {
    $filterMonth = $currentMonth;
}
if (!$filterYear || $filterYear < 2000 || $filterYear > 2100) {
    $filterYear = $currentYear;
}

// Navigasi bulan sebelumnya / berikutnya
$prevTs = mktime(0, 0, 0, $filterMonth - 1, 1, $filterYear);
$nextTs = mktime(0, 0, 0, $filterMonth + 1, 1, $filterYear);

$records = [];
$error   = null;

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
                    $records[] = $record;
                }
            }
        }
    } finally {
        $API->disconnect();
    }
} catch (Throwable $exception) {
    error_log('Income dashboard error: ' . $exception->getMessage());
    $error = 'Gagal mengambil data dari router. Periksa koneksi & konfigurasi router.';
}

$voucherIncome       = 0;
$voucherSellerMargin = 0;
$voucherCount        = 0;
$monthlyIncome       = 0;
$monthlyCount        = 0;
$monthRecords        = [];

$daysInMonth = (int) date('t', mktime(0, 0, 0, $filterMonth, 1, $filterYear));
$dailyVoucher = array_fill(1, $daysInMonth, 0);
$dailyMonthly = array_fill(1, $daysInMonth, 0);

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

usort($monthRecords, static fn($a, $b) => strcmp($b['date'], $a['date']));

$totalIncome = $voucherIncome + $monthlyIncome;
$totalCount  = $voucherCount + $monthlyCount;
$voucherPct  = $totalIncome > 0 ? round(($voucherIncome / $totalIncome) * 100, 1) : 0;
$monthlyPct  = $totalIncome > 0 ? round(($monthlyIncome / $totalIncome) * 100, 1) : 0;
$selectedMonthName = $months[$filterMonth];

$years = range($currentYear + 2, $currentYear - 5);
foreach ($records as $r) {
    $ry = (int) substr($r['date'], 0, 4);
    if ($ry >= 2000 && !in_array($ry, $years, true)) {
        $years[] = $ry;
    }
}
rsort($years);
$years = array_values(array_unique($years));

$pageTitle = 'Laporan Pendapatan';
$bodyClass = 'light';

$pageCss = 'css/income-dashboard.css';
include __DIR__ . '/../../../partials/layout.php';
?>

<header class="inc-topbar">
    <h1>📊 Laporan Pendapatan</h1>
    <div class="inc-nav-pills">
        <a href="<?= incEsc(URL_INCOME_DASHBOARD) ?>" class="inc-pill active">📊 Ringkasan Income</a>
        <a href="<?= incEsc(URL_INCOME_LIST) ?>" class="inc-pill">📋 Tagihan Bulanan</a>
        <a href="<?= incEsc(URL_INCOME_LIST) ?>?open=add" class="inc-pill add-btn">➕ Tambah Pelanggan</a>
        <a href="<?= incEsc(URL_INCOME_LIST) ?>?open=parent" class="inc-pill parent-btn">🗂️ Kelola Parent</a>
        <button type="button" class="inc-pill" id="btn-theme" onclick="toggleIncTheme()">🌙 Mode</button>
    </div>
</header>

<div class="inc-wrap">
    <?php if ($error !== null): ?>
        <div class="inc-alert" role="alert">⚠️ <?= incEsc($error) ?></div>
    <?php endif; ?>

    <!-- FILTER BULAN & TAHUN -->
    <form method="get" class="inc-filter-bar">
        <div class="inc-month-nav">
            <a class="inc-btn" href="?bulan=<?= (int) date('n', $prevTs) ?>&tahun=<?= (int) date('Y', $prevTs) ?>" title="Bulan Sebelumnya">◀</a>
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
            <a class="inc-btn" href="?bulan=<?= (int) date('n', $nextTs) ?>&tahun=<?= (int) date('Y', $nextTs) ?>" title="Bulan Berikutnya">▶</a>
        </div>
        <div class="inc-month-nav">
            <a class="inc-btn" href="?bulan=<?= $currentMonth ?>&tahun=<?= $currentYear ?>">Bulan Ini</a>
            <button type="submit" class="inc-btn primary">🔍 Tampilkan</button>
        </div>
    </form>

    <!-- 3 KARTU RINGKASAN -->
    <section class="inc-stats">
        <div class="stat-card total">
            <div class="stat-top"><span>Total Pendapatan</span><span>💰</span></div>
            <div class="stat-val">Rp <?= number_format($totalIncome, 0, ',', '.') ?></div>
            <div class="stat-sub"><?= incEsc($selectedMonthName . ' ' . $filterYear) ?> · <?= $totalCount ?> transaksi</div>
        </div>

        <div class="stat-card voucher">
            <div class="stat-top"><span>Pendapatan Voucher (Net Admin)</span><span>🎟️</span></div>
            <div class="stat-val">Rp <?= number_format($voucherIncome, 0, ',', '.') ?></div>
            <div class="stat-sub">
                <?= $voucherCount ?> voucher · <?= $voucherPct ?>% dari total<?= $voucherSellerMargin > 0 ? ' · Komisi seller Rp ' . number_format($voucherSellerMargin, 0, ',', '.') : '' ?>
            </div>
        </div>

        <div class="stat-card bulanan">
            <div class="stat-top"><span>Pendapatan Bulanan</span><span>📅</span></div>
            <div class="stat-val">Rp <?= number_format($monthlyIncome, 0, ',', '.') ?></div>
            <div class="stat-sub"><?= $monthlyCount ?> pembayaran · <?= $monthlyPct ?>% dari total</div>
        </div>
    </section>

    <!-- KOMPOSISI & GRAFIK HARIAN -->
    <section class="inc-card">
        <div class="inc-card-head">
            <h2>📈 Tren Harian — <?= incEsc($selectedMonthName . ' ' . $filterYear) ?></h2>
            <span>Perbandingan Voucher vs Bulanan</span>
        </div>

        <div class="ratio-bar" aria-label="Proporsi Pendapatan">
            <div class="ratio-v" style="width: <?= $voucherPct ?>%;"></div>
            <div class="ratio-b" style="width: <?= $monthlyPct ?>%;"></div>
        </div>
        <div class="ratio-legend" style="margin-bottom:16px;">
            <span><i class="dot" style="background:#2563eb;"></i>Voucher: <b><?= $voucherPct ?>%</b> (Rp <?= number_format($voucherIncome, 0, ',', '.') ?>)</span>
            <span><i class="dot" style="background:#7c3aed;"></i>Bulanan: <b><?= $monthlyPct ?>%</b> (Rp <?= number_format($monthlyIncome, 0, ',', '.') ?>)</span>
        </div>

        <div class="chart-box">
            <canvas id="incomeDailyChart"></canvas>
        </div>
    </section>

    <!-- TRANSAKSI TERBARU BULAN INI -->
    <section class="inc-card">
        <div class="inc-card-head">
            <h2>🧾 Riwayat Transaksi (<?= count($monthRecords) ?>)</h2>
            <div class="inc-nav-pills">
                <button type="button" class="inc-pill active" data-type-filter="all">Semua</button>
                <button type="button" class="inc-pill" data-type-filter="Voucher">Voucher</button>
                <button type="button" class="inc-pill" data-type-filter="Bulanan">Bulanan</button>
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
                    <?php if (empty($monthRecords)): ?>
                        <tr><td colspan="4" style="text-align:center;color:var(--inc-muted);padding:24px;">Belum ada data transaksi pada <?= incEsc($selectedMonthName . ' ' . $filterYear) ?>.</td></tr>
                    <?php else: ?>
                        <?php foreach (array_slice($monthRecords, 0, 80) as $rec): ?>
                            <tr class="tx-row" data-type="<?= incEsc($rec['type']) ?>">
                                <td style="white-space:nowrap;color:var(--inc-muted);"><?= incEsc($rec['date']) ?></td>
                                <td>
                                    <span class="badge-type <?= $rec['type'] === 'Voucher' ? 'v' : 'b' ?>">
                                        <?= incEsc($rec['type']) ?>
                                    </span>
                                </td>
                                <td>
                                    <b><?= incEsc($rec['label']) ?></b>
                                    <?php if (!empty($rec['sub_label'])): ?>
                                        <div style="font-size:.74rem;color:var(--inc-muted);margin-top:2px;"><?= incEsc($rec['sub_label']) ?></div>
                                    <?php endif; ?>
                                </td>
                                <td style="text-align:right;font-weight:800;white-space:nowrap;">
                                    Rp <?= number_format($rec['amount'], 0, ',', '.') ?>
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
</div>

</div><!-- /#main-content -->

<script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
<script>
window.INC_DASH_CFG = <?= json_encode([
    'labels'      => array_map(static fn($d) => (string) $d, range(1, $daysInMonth)),
    'voucherData' => array_values($dailyVoucher),
    'monthlyData' => array_values($dailyMonthly),
]) ?>;
</script>
<script src="<?= incEsc(backend_asset('js/income-dashboard.js')) ?>"></script>
</body>
</html>
