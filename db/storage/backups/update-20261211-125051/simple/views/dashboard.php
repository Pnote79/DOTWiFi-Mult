<?php
/** @var array $stats @var string $pageTitle @var array $flashes */

// Peta kartu → tab tujuan (navigasi)
$cards = [
    'Profile'          => ['t' => 'profiles',         'icon' => '◍', 'color' => '#6366f1'],
    'Seller'           => ['t' => SELLER_VIEW,        'icon' => '☗', 'color' => '#0ea5e9'],
    'Seller aktif'    => ['t' => SELLER_VIEW,        'icon' => '✔', 'color' => '#10b981'],
    'App Settings'     => ['t' => 'app_settings',     'icon' => '⚙', 'color' => '#f59e0b'],
    'Mikrotik Devices' => ['t' => 'mikrotik_devices', 'icon' => '⇄', 'color' => '#ef4444'],
];
?>
<div class="page-head">
    <h1><?= h($pageTitle) ?></h1>
    <p class="muted">Ringkasan data sistem · <?= date('d M Y H:i') ?> WIB</p>
</div>

<?php foreach ($flashes as $f): ?>
    <div class="alert alert-<?= h($f['type'] ?? 'info') ?>"><?= h($f['msg'] ?? '') ?></div>
<?php endforeach; ?>

<!-- ============ KARTU STATISTIK (klik = buka tab) ============ -->
<div class="stat-grid">
    <?php foreach ($stats as $label => $total):
        $c = $cards[$label] ?? ['t' => 'dashboard', 'icon' => '▦', 'color' => '#6b7280'];
    ?>
        <a class="stat-card" href="<?= h(url(['t' => $c['t']])) ?>">
            <div class="stat-icon" style="background:<?= $c['color'] ?>1a;color:<?= $c['color'] ?>"><?= $c['icon'] ?></div>
            <div>
                <div class="stat-value"><?= number_format((int) $total) ?></div>
                <div class="stat-label"><?= h($label) ?></div>
            </div>
        </a>
    <?php endforeach; ?>
</div>

<!-- ============ AKSI CEPAT (form POST + CSRF + action) ============ -->
<h2 class="section-title">Aksi Cepat</h2>
<div class="action-grid">

    <!-- Tambah seller: cukup buka form tambah (GET) -->
    <a class="action-card" href="<?= h(url(['t' => SELLER_VIEW, 'add' => 1])) ?>">
        <span class="ac-icon">＋</span>
        <span class="ac-title">Tambah Seller</span>
        <span class="ac-desc">Buat akun seller baru</span>
    </a>

    <!-- Tambah Mikrotik: buka form tambah (GET) -->
    <a class="action-card" href="<?= h(url(['t' => 'mikrotik_devices', 'add' => 1])) ?>">
        <span class="ac-icon">＋</span>
        <span class="ac-title">Tambah Mikrotik</span>
        <span class="ac-desc">Daftarkan perangkat baru</span>
    </a>

    <!-- Bot Telegram: buka tab -->
    <a class="action-card" href="<?= h(url(['t' => 'telegram'])) ?>">
        <span class="ac-icon">✈</span>
        <span class="ac-title">Atur Bot Telegram</span>
        <span class="ac-desc">Token &amp; chat ID</span>
    </a>

    <!-- Aksi langsung: Reset password semua seller? contoh tombol POST -->
    <form method="post" class="action-card as-form"
          onsubmit="return confirm('Yakin ingin memuat ulang cache/aksi ini?')">
        <?= csrf_field() ?>
        <input type="hidden" name="<?= ACTION_FIELD ?>" value="generic">
        <input type="hidden" name="t" value="dashboard">
        <button type="submit" class="action-btn">
            <span class="ac-icon">↻</span>
            <span class="ac-title">Refresh Data</span>
            <span class="ac-desc">Muat ulang statistik</span>
        </button>
    </form>

</div>

<style>
.page-head h1{margin:0;font-size:22px}
.muted{color:#6b7280;font-size:13px;margin:4px 0 0}
.section-title{font-size:16px;margin:26px 0 10px;color:#374151}

.stat-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(200px,1fr));gap:14px;margin:20px 0}
.stat-card{display:flex;align-items:center;gap:14px;padding:18px;background:#fff;border:1px solid #e5e7eb;
  border-radius:12px;text-decoration:none;color:inherit;transition:.15s}
.stat-card:hover{transform:translateY(-2px);box-shadow:0 6px 16px rgba(0,0,0,.08)}
.stat-icon{width:44px;height:44px;border-radius:10px;display:flex;align-items:center;justify-content:center;font-size:20px}
.stat-value{font-size:24px;font-weight:700}
.stat-label{font-size:13px;color:#6b7280}

.action-grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(220px,1fr));gap:14px}
.action-card{display:flex;flex-direction:column;gap:4px;padding:16px;background:#fff;border:1px dashed #c7d2fe;
  border-radius:12px;text-decoration:none;color:inherit;cursor:pointer;text-align:left;font:inherit}
.action-card:hover{border-color:#4338ca;background:#f5f3ff}
.as-form{padding:0}
.action-btn{display:flex;flex-direction:column;gap:4px;width:100%;padding:16px;background:none;border:0;cursor:pointer;text-align:left;font:inherit;color:inherit}
.ac-icon{font-size:20px;color:#4338ca}
.ac-title{font-weight:600}
.ac-desc{font-size:12px;color:#6b7280}

.alert{padding:10px 14px;border-radius:8px;margin:10px 0;font-size:14px}
.alert-success{background:#dcfce7;color:#166534}
.alert-error{background:#fee2e2;color:#991b1b}
.alert-info{background:#e0f2fe;color:#075985}
</style>