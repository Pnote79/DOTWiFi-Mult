<?php
/**
 * ==========================================================================
 * dashboard.php — Seller Dashboard & Generate Voucher Langsung (Saldo Seller)
 * Project : KWHotspot / DOiTWiFi
 * Path    : simple/app/seller/dashboard.php
 * ==========================================================================
 */

declare(strict_types=1);

require_once __DIR__ . '/_bootstrap.php';

$seller   = sellerRequireAuth(false);
$pdo      = db();
$baseUrl  = sellerBaseUrl();
$userId   = (int) $seller['id'];
$username = (string) $seller['username'];
$role     = (string) ($seller['role'] ?? 'seller');
$balance  = (int) ($seller['balance'] ?? 0);
$phone      = (string) ($seller['phone'] ?? '');
$csrf       = sellerCsrfToken();
$brandParts = sellerBrandParts();
$brandName  = $brandParts['plain'];
$dnsName    = sellerHotspotDns();

$packages = sellerGetPackages($pdo);
$stats    = sellerGetStats($pdo, $userId);
$vouchers = sellerGetRecentVouchers($pdo, $userId, 40);
$topups   = sellerGetTopupLogs($pdo, $userId, 20);
$billings = sellerGetRecentBillings($pdo, $userId, 30);
$unread   = count(array_filter($topups, static fn($r) => (int) ($r['is_read'] ?? 1) === 0));

$initialTab = (string) ($_GET['tab'] ?? 'generate');
if (!in_array($initialTab, ['generate', 'billing', 'vouchers', 'stats', 'profile'], true)) {
    $initialTab = 'generate';
}

$sellerMedia = ['favicon' => '', 'logo' => ''];
$sellerRoot  = defined('ROOT_URL') ? rtrim((string) ROOT_URL, '/') : '';
try {
    require_once dirname(__DIR__, 3) . '/db/media.php';
    $sellerMedia = mediaPublicConfig($sellerRoot);
} catch (Throwable) {
    $sellerMedia = ['favicon' => '', 'logo' => ''];
}

$bootPayload = [
    'csrf'        => $csrf,
    'username'    => $username,
    'role'        => $role,
    'phone'       => $phone,
    'balance'     => $balance,
    'brand'       => $brandName,
    'brand_dn'    => $brandParts['dn'],
    'brand_ns'    => $brandParts['ns'],
    'dns'         => $dnsName,
    'voucher_tpl' => sellerVoucherTemplateConfig(),
    'api_url'     => URL_SELLER_API,
    'logout_url'  => URL_LOGOUT,
    'sw_url'      => $sellerRoot . '/sw-notif.js',
    'app_icon'    => (string) ($sellerMedia['favicon'] ?: $sellerMedia['logo'] ?: ''),
    'packages'    => $packages,
    'stats'       => $stats,
    'vouchers'    => $vouchers,
    'topups'      => $topups,
    'billings'    => $billings,
    'unread'      => $unread,
    'initialTab'  => $initialTab,
];
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
    <meta name="theme-color" content="#0f172a">
    <title>Seller Dashboard — <?= sellerEsc($brandName) ?></title>
    <?php if (!empty($sellerMedia['favicon'])): ?>
    <link rel="icon" href="<?= sellerEsc((string) $sellerMedia['favicon']) ?>">
    <?php endif; ?>
    <link rel="stylesheet" href="<?= sellerEsc(backend_asset('css/themes.css')) ?>">
    <link rel="stylesheet" href="<?= sellerEsc(backend_asset('css/seller-dashboard.css')) ?>">
    <script src="<?= sellerEsc(backend_asset('js/theme.js')) ?>"></script>
</head>
<body>

<div id="toast" class="toast" role="alert"></div>

<!-- ==================== TOPBAR ==================== -->
<header class="seller-topbar">
    <div class="topbar-inner">
        <div class="brand">
            <div class="brand-logo">
                <?php if (!empty($sellerMedia['logo'])): ?>
                    <img src="<?= sellerEsc((string) $sellerMedia['logo']) ?>" alt="<?= sellerEsc($brandName) ?>" style="width:100%;height:100%;object-fit:contain;border-radius:10px;">
                <?php else: ?>
                    🏪
                <?php endif; ?>
            </div>
            <div>
                <div class="brand-name"><span class="kw"><?= sellerEsc($brandParts['dn']) ?></span><?= sellerEsc($brandParts['ns']) ?> Seller</div>
                <div class="brand-sub">Generate Voucher Langsung · Saldo Real-Time</div>
            </div>
        </div>
        <div class="top-actions">
            <?php if ($role === 'admin'): ?>
                <a class="icon-btn" href="<?= sellerEsc(URL_HOME) ?>" title="Kembali ke Admin">⚙️ Admin</a>
            <?php endif; ?>
            <button type="button" class="icon-btn" id="btn-notif" onclick="openNotifModal()" title="Notifikasi Top Up">
                🔔 <span class="notif-badge" id="notif-badge" style="<?= $unread > 0 ? '' : 'display:none;' ?>"><?= $unread ?></span>
            </button>
            <div data-theme-mount></div>
        </div>
    </div>
</header>

<main class="wrap">
    <!-- ==================== SALDO TERSEDIA + TOP UP & DEPOSIT (LANGSUNG DI ATAS) ==================== -->
    <section class="balance-hero">
        <div class="bal-top">
            <div>
                <div class="bal-label">Saldo Seller Tersedia</div>
                <div class="bal-amount" id="balance-display">Rp <?= number_format($balance, 0, ',', '.') ?></div>
            </div>
            <span class="bal-user-pill">👤 <?= sellerEsc($username) ?></span>
        </div>
        <div class="bal-actions">
            <button type="button" class="bal-btn white" onclick="openTopUpModal()">⚡ Top Up QRIS</button>
            <button type="button" class="bal-btn glass" onclick="openDepositModal()">📥 Request Deposit</button>
            <button type="button" class="bal-btn glass" onclick="switchTab('chat')">💬 Chat Admin</button>
            <a class="bal-btn glass" href="<?= sellerEsc(URL_DOWNLOAD_APK) ?>" download="DOiTWiFi-Mobile.apk" style="text-decoration:none;">📱 Download APK</a>
            <button type="button" class="bal-btn glass" onclick="syncState(true)">🔄 Refresh</button>
        </div>
    </section>

    <div class="notif-perm-bar" id="notif-perm-bar" hidden>
        <div class="notif-perm-txt">
            <strong>🔔 Notifikasi Windows &amp; Android</strong>
            <span>Aktifkan agar saldo masuk &amp; notifikasi baru langsung tampil di layar perangkat Anda.</span>
        </div>
        <div class="notif-perm-act">
            <button type="button" class="btn-notif-enable" onclick="enableDeviceNotifications()">Aktifkan</button>
            <button type="button" class="btn-notif-dismiss" onclick="dismissNotifBanner()" aria-label="Tutup">&times;</button>
        </div>
    </div>

    <!-- ==================== DESKTOP & MOBILE TABS ==================== -->
    <nav class="nav-tabs-bar" role="tablist">
        <button type="button" class="tab-btn" data-tab="generate"><span class="t-ico">⚡</span><span class="t-full"> Generate Voucher</span><span class="t-short">Generate</span></button>
        <button type="button" class="tab-btn" data-tab="billing"><span class="t-ico">🧾</span><span class="t-full"> Cek Tagihan</span><span class="t-short">Tagihan</span></button>
        <button type="button" class="tab-btn" data-tab="vouchers"><span class="t-ico">🎟️</span><span class="t-full"> Riwayat Voucher</span><span class="t-short">Voucher</span></button>
        <button type="button" class="tab-btn" data-tab="stats"><span class="t-ico">📊</span><span class="t-full"> Statistik &amp; Top Up</span><span class="t-short">Statistik</span></button>
        <button type="button" class="tab-btn" data-tab="chat"><span class="t-ico">💬</span><span class="t-full"> Chat Admin</span><span class="t-short">Chat</span> <span class="notif-badge" id="chat-badge" style="display:none;position:static;margin-left:3px;">0</span></button>
        <button type="button" class="tab-btn" data-tab="profile"><span class="t-ico">👤</span><span class="t-full"> Akun Seller</span><span class="t-short">Akun</span></button>
    </nav>

    <!-- ==================== TAB 1: GENERATE LANGSUNG ==================== -->
    <section class="panel-section" id="sec-generate">
        <!-- PILIH PAKET HOTSPOT (LANGSUNG TERLIHAT TANPA SCROLL) -->
        <div class="card">
            <div class="card-head" style="margin-bottom:12px;">
                <div>
                    <h2>🎟️ Pilih Paket Hotspot</h2>
                    <p>Ketuk kartu voucher untuk langsung generate sesuai harga jual.</p>
                </div>
            </div>
            <div class="pkg-grid" id="pkg-grid"></div>
        </div>

        <!-- RINGKASAN KPI KOMPAK (DI BAWAH PAKET VOUCHER) -->
        <section class="kpi-compact-grid">
            <div class="kpi-box">
                <span class="kpi-lbl">Voucher Hari Ini</span>
                <span class="kpi-val blue" id="kpi-today-count"><?= $stats['today_count'] ?> pcs</span>
                <span class="kpi-sub" id="kpi-today-omset">Omset: Rp <?= number_format($stats['today_omset'], 0, ',', '.') ?></span>
            </div>
            <div class="kpi-box">
                <span class="kpi-lbl">Profit Hari Ini</span>
                <span class="kpi-val green" id="kpi-today-profit">Rp <?= number_format($stats['today_profit'], 0, ',', '.') ?></span>
                <span class="kpi-sub">Keuntungan bersih</span>
            </div>
            <div class="kpi-box">
                <span class="kpi-lbl">Omset Bulan Ini</span>
                <span class="kpi-val" id="kpi-month-omset">Rp <?= number_format($stats['month_omset'], 0, ',', '.') ?></span>
                <span class="kpi-sub" id="kpi-month-count"><?= $stats['month_count'] ?> voucher terjual</span>
            </div>
            <div class="kpi-box">
                <span class="kpi-lbl">Profit Bulan Ini</span>
                <span class="kpi-val violet" id="kpi-month-profit">Rp <?= number_format($stats['month_profit'], 0, ',', '.') ?></span>
                <span class="kpi-sub">Akumulasi bulan ini</span>
            </div>
        </section>

        <!-- RIWAYAT TERBARU RINGKAS -->
        <div class="card" style="margin-top:12px;">
            <div class="card-head">
                <div>
                    <h2>Voucher Terbaru (5)</h2>
                    <p>Live MikroTik · Ketuk baris untuk detail &amp; WA</p>
                </div>
                <button type="button" class="btn-secondary" onclick="switchTab('vouchers')">Lihat Semua →</button>
            </div>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Kode</th>
                            <th>Status</th>
                            <th>Profil</th>
                            <th>Harga</th>
                            <th>Waktu</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>
                    <tbody id="recent-tbody"></tbody>
                </table>
            </div>
        </div>
    </section>

    <!-- ==================== TAB 1b: CEK & BAYAR TAGIHAN BULANAN ==================== -->
    <section class="panel-section" id="sec-billing">
        <div class="card">
            <div class="card-head">
                <div>
                    <h2>🧾 Cek &amp; Bayar Tagihan Bulanan</h2>
                    <p>Cari pelanggan berdasarkan ID (mis. 015), Nama, No. WA, atau IP lalu bayar dengan sistem potong saldo.</p>
                </div>
            </div>

            <form id="bill-search-form" class="bill-search-row">
                <input type="text" id="bill-query" placeholder="🔍 Ketik ID (015), Nama Pelanggan, No. WA, atau IP..." autocomplete="off" required>
                <button type="submit" class="btn-bill-search" id="btn-bill-search">🔍 Cek Tagihan</button>
            </form>

            <div id="bill-results" class="bill-results">
                <div class="bill-empty">Masukkan ID, nama, No. WA, atau IP pelanggan untuk mengecek tagihan bulanan.</div>
            </div>
        </div>

        <div class="card" style="margin-top:12px;">
            <div class="card-head">
                <div>
                    <h2>📜 Riwayat Pembayaran Tagihan</h2>
                    <p>Pembayaran tagihan bulanan via potong saldo · Ketuk Kwitansi untuk cetak / kirim WA</p>
                </div>
            </div>
            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>No. Kwitansi</th>
                            <th>Pelanggan</th>
                            <th>Nominal</th>
                            <th>Tempo Baru</th>
                            <th>Waktu</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>
                    <tbody id="bill-history-tbody"></tbody>
                </table>
            </div>
        </div>
    </section>

    <!-- ==================== TAB 2: SEMUA RIWAYAT VOUCHER ==================== -->
    <section class="panel-section" id="sec-vouchers">
        <div class="card">
            <div class="card-head">
                <div>
                    <h2>Riwayat Voucher (<?= sellerEsc($username) ?>)</h2>
                    <p id="vc-source-note">Live MikroTik · Ketuk baris untuk detail lengkap</p>
                </div>
                <button type="button" class="btn-secondary" id="btn-sync-mt" onclick="loadMikrotikVouchers(true)">🔄 Sinkron</button>
            </div>

            <div class="vc-filter-bar" id="vc-filter-bar">
                <button type="button" class="vc-filter-pill active" data-vst="all">Semua (<span id="cnt-all">0</span>)</button>
                <button type="button" class="vc-filter-pill" data-vst="belum_terpakai">🟡 Belum (<span id="cnt-belum">0</span>)</button>
                <button type="button" class="vc-filter-pill" data-vst="aktif">🟢 Aktif (<span id="cnt-aktif">0</span>)</button>
                <button type="button" class="vc-filter-pill" data-vst="tidak_aktif">🔴 Nonaktif (<span id="cnt-nonaktif">0</span>)</button>
            </div>

            <div class="search-bar">
                <input type="text" id="voucher-search" placeholder="🔍 Cari kode, profil, MAC, perangkat, lokasi..." oninput="renderVoucherTables()">
            </div>

            <div class="table-wrap">
                <table class="data-table">
                    <thead>
                        <tr>
                            <th>Kode</th>
                            <th>Status</th>
                            <th>Profil</th>
                            <th>Generate</th>
                            <th>Exp / Login</th>
                            <th>Perangkat / Lokasi</th>
                            <th>Kuota</th>
                            <th>Aksi</th>
                        </tr>
                    </thead>
                    <tbody id="all-vouchers-tbody"></tbody>
                </table>
            </div>
            <div class="list-more-bar" id="all-vouchers-more" hidden></div>
        </div>
    </section>

    <!-- ==================== TAB 3: STATISTIK & TOP UP ==================== -->
    <section class="panel-section" id="sec-stats">
        <div class="stats-grid">
            <div class="card">
                <div class="card-head">
                    <div>
                        <h2>Grafik 7 Hari Terakhir</h2>
                        <p>Omset vs Profit Seller</p>
                    </div>
                </div>
                <div class="chart-wrap">
                    <canvas id="sellerChart"></canvas>
                </div>
            </div>

            <div class="card">
                <div class="card-head">
                    <div>
                        <h2>Riwayat Top Up (5 Terbaru)</h2>
                        <p>Penambahan saldo dari Admin</p>
                    </div>
                </div>
                <div class="table-wrap">
                    <table class="data-table">
                        <thead>
                            <tr>
                                <th>Nominal</th>
                                <th>Saldo Akhir</th>
                                <th>Ket.</th>
                                <th>Waktu</th>
                            </tr>
                        </thead>
                        <tbody id="topup-tbody"></tbody>
                    </table>
                </div>
                <div class="list-more-bar" id="topup-more" hidden></div>
            </div>
        </div>
    </section>

    <!-- ==================== TAB 4: CHAT ADMIN & BROADCAST ==================== -->
    <section class="panel-section" id="sec-chat">
        <div class="card" style="margin-bottom:12px;">
            <div class="card-head" style="margin-bottom:10px;">
                <div>
                    <h2>📢 Pengumuman / Broadcast Admin</h2>
                    <p>Info resmi &amp; pembaruan dari Admin ke semua Seller</p>
                </div>
                <button type="button" class="btn-secondary" onclick="loadSellerChat(true)">🔄 Muat</button>
            </div>
            <div id="seller-broadcast-list" style="display:flex;flex-direction:column;gap:8px;">
                <div style="font-size:12.5px;color:var(--muted);">Belum ada pengumuman dari admin.</div>
            </div>
        </div>

        <div class="card">
            <div class="card-head" style="margin-bottom:10px;">
                <div>
                    <h2>💬 Chat Langsung ke Admin</h2>
                    <p>Kirim pertanyaan, kendala voucher, atau konfirmasi langsung ke Admin</p>
                </div>
            </div>
            <div id="seller-chat-box" style="background:var(--th-card2,#f8fafc);border:1px solid var(--line);border-radius:12px;padding:12px;height:300px;overflow-y:auto;display:flex;flex-direction:column;gap:8px;margin-bottom:10px;">
                <div style="text-align:center;color:var(--muted);font-size:12.5px;margin:auto;">Memuat percakapan...</div>
            </div>
            <form id="seller-chat-form" style="display:flex;gap:8px;align-items:center;">
                <input type="text" id="seller-chat-input" class="form-control" style="flex:1;padding:10px 12px;border-radius:10px;border:1px solid var(--line);background:var(--th-card2,#fff);color:var(--ink);font-size:14px;" placeholder="Tulis pesan ke Admin..." autocomplete="off">
                <button type="submit" class="btn-primary-big" id="seller-chat-send" style="width:auto;padding:10px 18px;margin:0;white-space:nowrap;">Kirim ➤</button>
            </form>
        </div>
    </section>

    <!-- ==================== TAB 5: PROFIL SELLER ==================== -->
    <section class="panel-section" id="sec-profile">
        <div class="card" style="max-width:540px;margin:0 auto;">
            <div class="card-head">
                <div>
                    <h2>Pengaturan Akun Seller</h2>
                    <p>Perbarui nomor WhatsApp atau kata sandi akun Anda</p>
                </div>
            </div>

            <form id="profile-form">
                <div class="field">
                    <label>Username Seller</label>
                    <input type="text" value="<?= sellerEsc($username) ?>" readonly>
                </div>
                <div class="field">
                    <label for="prof-phone">Nomor WhatsApp</label>
                    <input type="tel" id="prof-phone" name="phone" value="<?= sellerEsc($phone) ?>" placeholder="0812xxxxxxxx">
                </div>
                <div class="field">
                    <label for="prof-pass">Password Baru (opsional)</label>
                    <input type="password" id="prof-pass" name="password" placeholder="Kosongkan jika tidak diubah (min. 6 karakter)">
                </div>
                <button type="submit" class="btn-primary-big" id="btn-save-profile">💾 Simpan Perubahan</button>
            </form>

            <hr style="border:0;border-top:1px solid var(--line);margin:20px 0;">

            <a href="<?= sellerEsc(URL_DOWNLOAD_APK) ?>" download="DOiTWiFi-Mobile.apk" class="btn-primary-big" style="display:flex;align-items:center;justify-content:center;gap:8px;text-decoration:none;margin-bottom:10px;">
                📱 Download Aplikasi Android (APK)
            </a>

            <button type="button" class="btn-secondary" style="width:100%;border-color:var(--red);color:var(--red);" onclick="doLogout()">
                🚪 Logout dari Akun Seller
            </button>
        </div>
    </section>

    <div class="seller-footer">
        <span><?= sellerEsc($brandName) ?></span>
        <span>·</span>
        <span>Login: http://<?= sellerEsc($dnsName) ?></span>
    </div>
</main>

<!-- ==================== MOBILE FIXED BOTTOM BAR (DIAM DI BAWAH LAYAR) ==================== -->
<nav class="bottom-bar" aria-label="Navigasi Seller Mobile">
    <button type="button" class="b-tab" data-tab="generate"><span class="b-ico">⚡</span><span>Generate</span></button>
    <button type="button" class="b-tab" data-tab="billing"><span class="b-ico">🧾</span><span>Tagihan</span></button>
    <button type="button" class="b-tab" data-tab="vouchers"><span class="b-ico">🎟️</span><span>Voucher</span></button>
    <button type="button" class="b-tab" data-tab="stats"><span class="b-ico">📊</span><span>Statistik</span></button>
    <button type="button" class="b-tab" data-tab="chat" style="position:relative;"><span class="b-ico">💬</span><span>Chat</span><span class="notif-badge" id="b-chat-badge" style="display:none;top:2px;right:10px;">0</span></button>
    <button type="button" class="b-tab" data-tab="profile"><span class="b-ico">👤</span><span>Akun</span></button>
</nav>

<!-- ==================== MODAL 0: GENERATE VOUCHER ==================== -->
<div class="modal-overlay" id="generate-modal" role="dialog" aria-modal="true">
    <div class="modal-box">
        <button type="button" class="modal-close" onclick="closeModal('generate-modal')" aria-label="Tutup">&times;</button>
        <h2 style="margin:0 36px 4px 0;font-size:19px;font-weight:800;">Generate Voucher</h2>
        <p id="sel-pkg-sub" style="margin:0 0 12px;font-size:12.5px;color:var(--muted);">Pilih paket voucher</p>

        <div class="qty-row">
            <div>
                <div style="font-size:12.5px;font-weight:700;color:var(--ink-2);">Jumlah Voucher</div>
                <div style="font-size:11px;color:var(--muted);">Maks. 20 pcs / cetak</div>
            </div>
            <div class="stepper">
                <button type="button" id="qty-dec" aria-label="Kurangi">−</button>
                <input type="number" id="qty-input" value="1" min="1" max="20">
                <button type="button" id="qty-inc" aria-label="Tambah">+</button>
            </div>
        </div>

        <div class="qty-presets" style="margin-bottom:14px;">
            <button type="button" class="qty-chip active" data-qty="1">1 pcs</button>
            <button type="button" class="qty-chip" data-qty="2">2 pcs</button>
            <button type="button" class="qty-chip" data-qty="5">5 pcs</button>
            <button type="button" class="qty-chip" data-qty="10">10 pcs</button>
        </div>

        <div class="calc-box">
            <div class="calc-row">
                <span>Paket Dipilih</span>
                <strong id="calc-pkg">-</strong>
            </div>
            <div class="calc-row">
                <span>Masa Aktif / Durasi</span>
                <strong id="calc-validity">-</strong>
            </div>
            <div class="calc-row">
                <span>Kuota Data</span>
                <strong id="calc-quota">-</strong>
            </div>
            <div class="calc-row">
                <span>Harga Satuan (Jual)</span>
                <strong id="calc-unit">Rp 0</strong>
            </div>
            <div class="calc-row total">
                <span>Total Harga Jual</span>
                <strong id="calc-sell">Rp 0</strong>
            </div>
        </div>

        <button type="button" class="btn-primary-big" id="btn-generate" disabled>
            ⚡ Generate Voucher Sekarang
        </button>
    </div>
</div>

<!-- ==================== MODAL 1: HASIL VOUCHER ==================== -->
<div class="modal-overlay" id="result-modal" role="dialog" aria-modal="true">
    <div class="modal-box">
        <button type="button" class="modal-close no-print" onclick="closeModal('result-modal')">&times;</button>
        <div class="no-print">
            <h2 style="margin:0 34px 6px 0;font-size:20px;">🎉 Voucher Berhasil Dibuat!</h2>
            <p id="res-summary" style="margin:0;font-size:13px;color:var(--muted);"></p>
        </div>

        <div class="ticket-list" id="res-tickets"></div>

        <div class="no-print" style="display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:8px;">
            <button type="button" class="btn-secondary" onclick="copyAllGenerated()">📋 Salin Semua</button>
            <button type="button" class="btn-secondary" onclick="printVoucherResult()">🖨️ Cetak Biasa</button>
            <button type="button" class="btn-secondary" onclick="printVoucherThermal()">🧾 Thermal 58mm</button>
            <button type="button" class="btn-primary-big" style="grid-column:1 / -1;margin-top:2px;" onclick="closeModal('result-modal')">Selesai</button>
        </div>
    </div>
</div>

<!-- ==================== MODAL 2: TOP UP SALDO (QRIS OTOMATIS + MANUAL WA) ==================== -->
<div class="modal-overlay" id="topup-modal" role="dialog" aria-modal="true">
    <div class="modal-box">
        <button type="button" class="modal-close" onclick="closeTopUpModal()">&times;</button>
        <h2 style="margin:0 34px 6px 0;font-size:19px;">⚡ Top Up Saldo Seller</h2>
        <p style="margin:0 0 12px;font-size:12.5px;color:var(--muted);">Pilih <b>QRIS Otomatis</b> agar saldo masuk instan, atau transfer manual via WhatsApp.</p>

        <div class="tu-mode-tabs" role="tablist">
            <button type="button" class="tu-mode-btn active" data-tu-mode="qris" onclick="switchTopUpMode('qris')">⚡ QRIS Otomatis</button>
            <button type="button" class="tu-mode-btn" data-tu-mode="manual" onclick="switchTopUpMode('manual')">🏦 Transfer Manual</button>
        </div>

        <div id="tu-pane-qris">
            <div id="tu-qris-form">
                <div class="tu-chip-grid">
                    <button type="button" class="tu-chip" data-amt="20000" onclick="pickTopUpAmount(20000)">Rp 20rb</button>
                    <button type="button" class="tu-chip active" data-amt="50000" onclick="pickTopUpAmount(50000)">Rp 50rb</button>
                    <button type="button" class="tu-chip" data-amt="100000" onclick="pickTopUpAmount(100000)">Rp 100rb</button>
                    <button type="button" class="tu-chip" data-amt="200000" onclick="pickTopUpAmount(200000)">Rp 200rb</button>
                    <button type="button" class="tu-chip" data-amt="500000" onclick="pickTopUpAmount(500000)">Rp 500rb</button>
                </div>
                <div class="field" style="margin-top:12px;">
                    <label for="tu-qris-amount">Nominal Top Up (min. Rp 10.000)</label>
                    <input type="number" id="tu-qris-amount" value="50000" min="10000" max="10000000" step="1000" inputmode="numeric" placeholder="50000">
                </div>
                <div class="saldo-warn" id="tu-qris-err" style="margin:0 0 12px;"></div>
                <button type="button" class="btn-primary-big" id="btn-create-qris" onclick="createTopUpQris()">⚡ Buat QRIS Pembayaran</button>
            </div>

            <div id="tu-qris-stage" hidden>
                <div class="tu-qris-box">
                    <div class="tu-qris-head">
                        <span id="tu-qris-merchant" style="font-weight:800;">QRIS</span>
                        <span class="tu-timer-pill" id="tu-qris-timer">⏳ 15:00</span>
                    </div>
                    <div class="tu-qris-img-wrap">
                        <img id="tu-qris-img" src="" alt="QRIS Top Up Saldo">
                    </div>
                    <div class="tu-qris-amount-box">
                        <div class="tu-amt-lbl">Bayar Tepat (Termasuk Kode Unik)</div>
                        <div class="tu-amt-val" id="tu-qris-total">Rp 0</div>
                        <button type="button" class="btn-copy" style="margin-top:6px;" onclick="copyTopUpUniqueAmount()">📋 Salin Nominal Unik</button>
                    </div>
                    <div class="tu-qris-meta">
                        <div><span>Saldo Masuk</span><strong id="tu-qris-base">Rp 0</strong></div>
                        <div><span>Order ID</span><strong id="tu-qris-oid" style="font-family:var(--font-mono);font-size:11.5px;">-</strong></div>
                    </div>
                    <div class="tu-status-pill" id="tu-qris-status">🔄 Menunggu pembayaran otomatis...</div>
                    <div class="tu-qris-actions">
                        <button type="button" class="btn-secondary" id="btn-check-qris" onclick="checkTopUpQrisStatus(true)">🔄 Cek Status</button>
                        <a class="btn-copy" id="btn-dl-qris" href="#" download="qris-topup.png" target="_blank" rel="noopener">⬇️ Simpan QRIS</a>
                        <button type="button" class="btn-copy" onclick="resetTopUpQris()">← Ganti Nominal</button>
                    </div>
                </div>
            </div>

            <div id="tu-qris-done" hidden>
                <div class="tu-qris-done">
                    <div style="font-size:40px;line-height:1;">✅</div>
                    <h3>Top Up QRIS Berhasil!</h3>
                    <p id="tu-qris-done-msg">Saldo otomatis ditambahkan ke akun Anda.</p>
                    <button type="button" class="btn-primary-big" onclick="closeTopUpModal()">Selesai</button>
                </div>
            </div>
        </div>

        <div id="tu-pane-manual" hidden>
            <div class="field">
                <label for="tu-amount">Nominal Top Up</label>
                <select id="tu-amount">
                    <option value="20000">Rp 20.000</option>
                    <option value="50000" selected>Rp 50.000</option>
                    <option value="100000">Rp 100.000</option>
                    <option value="200000">Rp 200.000</option>
                    <option value="500000">Rp 500.000</option>
                </select>
            </div>
            <div class="field">
                <label for="tu-method">Rekening Tujuan</label>
                <select id="tu-method">
                    <option value="DANA (0813-2896-9125 a.n. SURATNA)">DANA — 0813-2896-9125 (a.n. SURATNA)</option>
                    <option value="BRI (7061 01019771530 a.n. SURATNA)">BRI — 7061 01019771530 (a.n. SURATNA)</option>
                    <option value="GoPay (0813-2896-9125 a.n. SURATNA)">GoPay — 0813-2896-9125 (a.n. SURATNA)</option>
                </select>
            </div>
            <button type="button" class="btn-primary-big" onclick="sendTopUpWA()">💬 Konfirmasi Transfer via WhatsApp</button>
        </div>
    </div>
</div>

<!-- ==================== MODAL 3: REQUEST DEPOSIT TELEGRAM ==================== -->
<div class="modal-overlay" id="deposit-modal" role="dialog" aria-modal="true">
    <div class="modal-box">
        <button type="button" class="modal-close" onclick="closeModal('deposit-modal')">&times;</button>
        <h2 style="margin:0 34px 6px 0;font-size:19px;">📥 Request Deposit ke Admin</h2>
        <p style="margin:0 0 14px;font-size:13px;color:var(--muted);">Permintaan deposit otomatis tercatat di Dashboard Admin &amp; terkirim ke bot Telegram Admin untuk ACC cepat.</p>

        <form id="deposit-form">
            <div class="field">
                <label for="dep-amount">Nominal Deposit</label>
                <select id="dep-amount" required>
                    <option value="50000">Rp 50.000</option>
                    <option value="100000">Rp 100.000</option>
                    <option value="150000">Rp 150.000</option>
                    <option value="200000">Rp 200.000</option>
                    <option value="300000">Rp 300.000</option>
                </select>
            </div>
            <div class="field">
                <label for="dep-msg">Catatan (opsional)</label>
                <textarea id="dep-msg" rows="2" placeholder="Contoh: Sudah transfer via DANA"></textarea>
            </div>
            <div class="saldo-warn" id="dep-error" style="margin:0 0 12px;"></div>
            <button type="submit" class="btn-primary-big" id="btn-send-dep">📤 Kirim Permintaan Deposit</button>
            <button type="button" class="btn-secondary" id="btn-dep-wa" style="width:100%;margin-top:8px;display:none;" onclick="sendDepositWA()">
                💬 Kirim Permintaan via WhatsApp Admin
            </button>
        </form>
    </div>
</div>

<!-- ==================== MODAL 4: NOTIFIKASI TOP UP ==================== -->
<div class="modal-overlay" id="notif-modal" role="dialog" aria-modal="true">
    <div class="modal-box">
        <button type="button" class="modal-close" onclick="closeModal('notif-modal')">&times;</button>
        <h2 style="margin:0 34px 6px 0;font-size:19px;">🔔 Notifikasi Saldo Masuk</h2>
        <div class="notif-ctrl-bar" id="notif-ctrl-bar">
            <span id="notif-perm-status">Notif Windows/Android: mengecek...</span>
            <div style="display:flex;gap:6px;">
                <button type="button" class="btn-copy" id="btn-notif-action" onclick="enableDeviceNotifications()">🔔 Aktifkan</button>
                <button type="button" class="btn-copy" id="btn-notif-test" onclick="testDeviceNotification()" hidden>🧪 Tes Notif</button>
            </div>
        </div>
        <div id="notif-list" style="margin-top:12px;display:grid;gap:10px;"></div>
    </div>
</div>

<!-- ==================== MODAL 5: DETAIL VOUCHER MIKROTIK ==================== -->
<div class="modal-overlay" id="voucher-detail-modal" role="dialog" aria-modal="true">
    <div class="modal-box vd-modal-box">
        <button type="button" class="modal-close" onclick="closeModal('voucher-detail-modal')" aria-label="Tutup">&times;</button>
        <div class="vd-title-row">
            <span class="vd-icon">🎟️</span>
            <h2 id="vd-code" class="vd-code">-</h2>
        </div>

        <div class="vd-top-bar">
            <span id="vd-status-badge" class="vc-status-badge">-</span>
            <button type="button" class="vd-copy-pill" id="vd-btn-copy-code">📋 Salin Kode</button>
        </div>

        <div class="vd-grid">
            <div class="vd-item">
                <span class="vd-lbl">PROFIL</span>
                <span class="vd-val" id="vd-profile">-</span>
            </div>
            <div class="vd-item">
                <span class="vd-lbl">SELLER</span>
                <span class="vd-val" id="vd-seller">-</span>
            </div>
            <div class="vd-item">
                <span class="vd-lbl">UPTIME</span>
                <span class="vd-val mono" id="vd-uptime">-</span>
            </div>
            <div class="vd-item">
                <span class="vd-lbl">GENERATE</span>
                <span class="vd-val" id="vd-generate">-</span>
            </div>
            <div class="vd-item">
                <span class="vd-lbl">MASA AKTIF / EXP</span>
                <span class="vd-val" id="vd-exp">-</span>
            </div>
            <div class="vd-item">
                <span class="vd-lbl">LOGIN PERTAMA</span>
                <span class="vd-val" id="vd-first-login">-</span>
                <span class="vd-sub" id="vd-first-login-at"></span>
            </div>
            <div class="vd-item">
                <span class="vd-lbl">MAC ADDRESS</span>
                <span class="vd-val mono" id="vd-mac">-</span>
            </div>
            <div class="vd-item">
                <span class="vd-lbl">PERANGKAT</span>
                <span class="vd-val" id="vd-device">-</span>
            </div>
            <div class="vd-item">
                <span class="vd-lbl">KUOTA / TRAFIK</span>
                <span class="vd-val" id="vd-quota">-</span>
            </div>
            <div class="vd-item">
                <span class="vd-lbl">LOKASI (SERVER)</span>
                <span class="vd-val" id="vd-location">-</span>
            </div>
        </div>

        <div class="vd-actions">
            <button type="button" class="btn-secondary vd-btn" id="vd-btn-copy-detail">📋 Salin Detail</button>
            <button type="button" class="btn-secondary vd-btn" id="vd-btn-thermal">🧾 Thermal 58mm</button>
            <a href="#" target="_blank" rel="noopener noreferrer" class="btn-wa vd-btn vd-btn-wa" id="vd-btn-wa">💬 Kirim via WhatsApp</a>
        </div>
    </div>
</div>

<!-- ==================== MODAL 6: KWITANSI / INVOICE TERPUSAT (invoice.php) ==================== -->
<div class="modal-overlay" id="receipt-modal" role="dialog" aria-modal="true">
    <div class="modal-box rc-sheet-modal">
        <div class="rc-sheet-topbar no-print">
            <div style="display:flex;align-items:center;gap:10px;flex-wrap:wrap;">
                <strong id="rc-modal-title" style="font-size:15px;">🧾 Kwitansi Pembayaran</strong>
                <span class="inv-bal-pill" id="rc-bal-row" style="display:none;">
                    💳 Sisa Saldo: <strong id="rc-balance-after">-</strong>
                </span>
            </div>
            <button type="button" class="modal-close" style="position:static;" onclick="closeModal('receipt-modal')" aria-label="Tutup">&times;</button>
        </div>

        <iframe id="rc-frame" class="rc-iframe" title="Kwitansi / Invoice"></iframe>
    </div>
</div>

<!-- AREA KHUSUS CETAK THERMAL 58MM -->
<div id="thermal-print-area" class="thermal-print-area" aria-hidden="true"></div>

<script src="https://cdn.jsdelivr.net/npm/chart.js@4/dist/chart.umd.min.js"></script>
<script>window.SELLER_BOOT = <?= json_encode($bootPayload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) ?>;</script>
<script src="<?= sellerEsc(backend_asset('js/seller-dashboard.js')) ?>"></script>
</body>
</html>
