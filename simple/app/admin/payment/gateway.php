<?php
/**
 * ==========================================================================
 * gateway.php — Pengaturan Payment Gateway & QRIS (Midtrans / Tripay / Payhook)
 * Path    : simple/app/admin/payment/gateway.php
 * ==========================================================================
 */

declare(strict_types=1);

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';
require_once __DIR__ . '/../../../../db/db.php';

session_ensure();

if (($_SESSION['role'] ?? '') !== 'admin') {
    header('Location: ' . URL_LOGIN);
    exit;
}

function payEsc(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Deteksi skema kolom app_settings agar tahan terhadap variasi SQLite.
 */
function paySettingsSchema(PDO $pdo): array
{
    $cols = [];
    try {
        foreach ($pdo->query('PRAGMA table_info(app_settings)')->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cols[(string) $c['name']] = true;
        }
    } catch (Throwable) {
        // buat tabel jika belum ada
    }

    if (!$cols) {
        $pdo->exec('CREATE TABLE IF NOT EXISTS app_settings ("key" TEXT PRIMARY KEY, value TEXT, updated_at DATETIME DEFAULT (datetime(\'now\', \'+7 hours\')))');
        return ['k' => 'key', 'v' => 'value', 'ts' => true];
    }

    $kCol = isset($cols['key']) ? 'key' : (isset($cols['skey']) ? 'skey' : 'key');
    $vCol = isset($cols['value']) ? 'value' : (isset($cols['sval']) ? 'sval' : 'value');
    return ['k' => $kCol, 'v' => $vCol, 'ts' => isset($cols['updated_at'])];
}

function payUpsertSetting(PDO $pdo, array $schema, string $k, string $v): void
{
    $kCol = '"' . $schema['k'] . '"';
    $vCol = '"' . $schema['v'] . '"';

    $stChk = $pdo->prepare("SELECT COUNT(*) FROM app_settings WHERE {$kCol} = :k");
    $stChk->execute([':k' => $k]);

    if ((int) $stChk->fetchColumn() > 0) {
        $sql = $schema['ts']
            ? "UPDATE app_settings SET {$vCol} = :v, updated_at = datetime('now', '+7 hours') WHERE {$kCol} = :k"
            : "UPDATE app_settings SET {$vCol} = :v WHERE {$kCol} = :k";
        $pdo->prepare($sql)->execute([':k' => $k, ':v' => $v]);
    } else {
        $sql = $schema['ts']
            ? "INSERT INTO app_settings ({$kCol}, {$vCol}, updated_at) VALUES (:k, :v, datetime('now', '+7 hours'))"
            : "INSERT INTO app_settings ({$kCol}, {$vCol}) VALUES (:k, :v)";
        $pdo->prepare($sql)->execute([':k' => $k, ':v' => $v]);
    }
}

$pdo = db();

$settingsDefaults = [
    'pay_gateway'             => 'midtrans',
    'qris_auto_enabled'       => '1',
    'pay_qr_ttl'              => '900',

    'pay_unique_enabled'      => '1',
    'pay_unique_min_amount'   => '1000',
    'pay_unique_voucher_mode' => 'sub',
    'pay_unique_voucher_min'  => '1',
    'pay_unique_voucher_max'  => '299',
    'pay_unique_invoice_mode' => 'add',
    'pay_unique_invoice_min'  => '1',
    'pay_unique_invoice_max'  => '999',
    'pay_unique_other_mode'   => 'add',
    'pay_unique_other_min'    => '1',
    'pay_unique_other_max'    => '999',

    'midtrans_is_prod'        => '1',
    'midtrans_base_url'       => 'https://api.midtrans.com',
    'midtrans_server_key'     => '',

    'tripay_base_url'         => 'https://tripay.co.id/api-sandbox',
    'tripay_api_key'          => '',
    'tripay_private_key'      => '',
    'tripay_merchant_code'    => '',

    'payhook_base_url'        => 'https://payhook.freehost.id',
    'payhook_api_key'         => '',
    'payhook_webhook_secret'  => '',
    'qris_static_string'      => '',
];

$settings        = $settingsDefaults;
$message         = '';
$error           = '';
$selectedGateway = 'midtrans';

if (empty($_SESSION['csrf_payment_gateway'])) {
    $_SESSION['csrf_payment_gateway'] = bin2hex(random_bytes(32));
}
$csrfToken = (string) $_SESSION['csrf_payment_gateway'];

/* ---------- BACA PENGATURAN ---------- */
try {
    $schema = paySettingsSchema($pdo);
    $kCol   = '"' . $schema['k'] . '"';
    $vCol   = '"' . $schema['v'] . '"';

    $rows = $pdo->query("SELECT {$kCol}, {$vCol} FROM app_settings")->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($settingsDefaults as $key => $default) {
        if (array_key_exists($key, $rows)) {
            $settings[$key] = (string) $rows[$key];
        }
    }
    $selectedGateway = in_array($settings['pay_gateway'], ['midtrans', 'tripay', 'qris_static'], true)
        ? $settings['pay_gateway']
        : 'midtrans';
} catch (Throwable $ex) {
    $error = 'Gagal membaca pengaturan: ' . $ex->getMessage();
}

/* ---------- SIMPAN PENGATURAN ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $csrf = (string) ($_POST['csrf'] ?? '');
        if (!hash_equals($csrfToken, $csrf)) {
            throw new RuntimeException('Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.');
        }

        $gateway = trim((string) ($_POST['pay_gateway'] ?? ''));
        if (!in_array($gateway, ['midtrans', 'tripay', 'qris_static'], true)) {
            throw new RuntimeException('Pilihan gateway tidak valid.');
        }
        $selectedGateway = $gateway;

        $ttlInput = trim((string) ($_POST['pay_qr_ttl'] ?? ''));
        if ($ttlInput === '' || !ctype_digit($ttlInput)) {
            throw new RuntimeException('Masa berlaku QR harus berupa angka (detik).');
        }
        $ttl = (int) $ttlInput;
        if ($ttl < 60 || $ttl > 86400) {
            throw new RuntimeException('Masa berlaku QR harus antara 60 sampai 86400 detik.');
        }

        $values = [
            'pay_gateway'        => $gateway,
            'qris_auto_enabled'  => isset($_POST['qris_auto_enabled']) ? '1' : '0',
            'pay_qr_ttl'         => (string) $ttl,
            'pay_unique_enabled' => isset($_POST['pay_unique_enabled']) ? '1' : '0',
        ];

        $floorRaw = trim((string) ($_POST['pay_unique_min_amount'] ?? '1000'));
        if ($floorRaw === '' || !ctype_digit($floorRaw)) {
            throw new RuntimeException('Batas minimal nominal akhir harus berupa angka.');
        }
        $floorAmt = (int) $floorRaw;
        if ($floorAmt < 100 || $floorAmt > 1000000) {
            throw new RuntimeException('Batas minimal nominal akhir harus antara Rp 100 sampai Rp 1.000.000.');
        }
        $values['pay_unique_min_amount'] = (string) $floorAmt;

        $uniqueGroups = [
            'voucher' => 'Harga Voucher',
            'invoice' => 'Tagihan Bulanan',
            'other'   => 'Top Up / Lainnya',
        ];
        foreach ($uniqueGroups as $gKey => $gLabel) {
            $mode = trim((string) ($_POST["pay_unique_{$gKey}_mode"] ?? ($settings["pay_unique_{$gKey}_mode"] ?? 'add')));
            if (!in_array($mode, ['add', 'sub', 'none'], true)) {
                throw new RuntimeException("Mode nilai unik {$gLabel} tidak valid.");
            }
            $minRaw = array_key_exists("pay_unique_{$gKey}_min", $_POST)
                ? trim((string) $_POST["pay_unique_{$gKey}_min"])
                : (string) ($settings["pay_unique_{$gKey}_min"] ?? '1');
            $maxRaw = array_key_exists("pay_unique_{$gKey}_max", $_POST)
                ? trim((string) $_POST["pay_unique_{$gKey}_max"])
                : (string) ($settings["pay_unique_{$gKey}_max"] ?? '999');
            if ($minRaw === '' || !ctype_digit($minRaw) || $maxRaw === '' || !ctype_digit($maxRaw)) {
                throw new RuntimeException("Rentang nilai unik {$gLabel} harus berupa angka.");
            }
            $uMin = (int) $minRaw;
            $uMax = (int) $maxRaw;
            if ($uMin < 1 || $uMax < 1 || $uMax > 9999) {
                throw new RuntimeException("Rentang nilai unik {$gLabel} harus antara 1 sampai 9999.");
            }
            if ($uMin > $uMax) {
                throw new RuntimeException("Nilai unik minimal {$gLabel} tidak boleh lebih besar dari maksimal.");
            }
            $values["pay_unique_{$gKey}_mode"] = $mode;
            $values["pay_unique_{$gKey}_min"]  = (string) $uMin;
            $values["pay_unique_{$gKey}_max"]  = (string) $uMax;
        }

        if ($gateway === 'midtrans') {
            $values['midtrans_is_prod']    = isset($_POST['midtrans_is_prod']) ? '1' : '0';
            $values['midtrans_base_url']   = trim((string) ($_POST['midtrans_base_url'] ?? ''));
            $values['midtrans_server_key'] = trim((string) ($_POST['midtrans_server_key'] ?? ''));

            if ($values['midtrans_base_url'] !== '' && filter_var($values['midtrans_base_url'], FILTER_VALIDATE_URL) === false) {
                throw new RuntimeException('Base URL Midtrans tidak valid.');
            }
        } elseif ($gateway === 'tripay') {
            $values['tripay_base_url']      = trim((string) ($_POST['tripay_base_url'] ?? ''));
            $values['tripay_api_key']       = trim((string) ($_POST['tripay_api_key'] ?? ''));
            $values['tripay_private_key']   = trim((string) ($_POST['tripay_private_key'] ?? ''));
            $values['tripay_merchant_code'] = trim((string) ($_POST['tripay_merchant_code'] ?? ''));

            if ($values['tripay_base_url'] !== '' && filter_var($values['tripay_base_url'], FILTER_VALIDATE_URL) === false) {
                throw new RuntimeException('Base URL Tripay tidak valid.');
            }
        } elseif ($gateway === 'qris_static') {
            $values['qris_static_string']     = trim((string) ($_POST['qris_static_string'] ?? ''));
            $values['payhook_base_url']       = trim((string) ($_POST['payhook_base_url'] ?? ''));
            $values['payhook_api_key']        = trim((string) ($_POST['payhook_api_key'] ?? ''));
            $values['payhook_webhook_secret'] = trim((string) ($_POST['payhook_webhook_secret'] ?? ''));

            if ($values['payhook_base_url'] !== '' && filter_var($values['payhook_base_url'], FILTER_VALIDATE_URL) === false) {
                throw new RuntimeException('Base URL Payhook tidak valid.');
            }
        }

        $schema = paySettingsSchema($pdo);
        $pdo->beginTransaction();
        foreach ($values as $k => $v) {
            payUpsertSetting($pdo, $schema, $k, $v);
        }
        $pdo->commit();

        $settings = array_merge($settings, $values);
        $gwNames  = ['midtrans' => 'Midtrans', 'tripay' => 'Tripay', 'qris_static' => 'QRIS Static / Payhook'];
        $message  = 'Pengaturan gateway ' . ($gwNames[$gateway] ?? $gateway) . ' berhasil disimpan.';
    } catch (Throwable $ex) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        $error           = $ex->getMessage();
        $selectedGateway = (string) ($_POST['pay_gateway'] ?? $settings['pay_gateway']);

        foreach ($settingsDefaults as $key => $default) {
            if (isset($_POST[$key])) {
                $settings[$key] = (string) $_POST[$key];
            }
        }
        $settings['qris_auto_enabled']  = isset($_POST['qris_auto_enabled']) ? '1' : '0';
        $settings['pay_unique_enabled'] = isset($_POST['pay_unique_enabled']) ? '1' : '0';
        $settings['midtrans_is_prod']   = isset($_POST['midtrans_is_prod']) ? '1' : '0';
    }
}

$pageTitle = 'Pengaturan Payment Gateway';
$bodyClass = 'light';

$pageCss = 'css/payment-gateway.css';
require_once __DIR__ . '/../../../partials/layout.php';
?>

<header class="py-topbar">
    <h1>💳 Payment Gateway &amp; QRIS</h1>
    <div class="py-nav">
        <a href="<?= payEsc(URL_ORDER) ?>" class="py-pill">🧾 Order</a>
        <a href="<?= payEsc(URL_GATEWAY) ?>" class="py-pill active">💳 Payment Gateway</a>
        <a href="<?= payEsc(URL_QRIS_TOOL) ?>" class="py-pill">📷 QRIS Converter</a>
    </div>
</header>

<div class="py-wrap">
    <?php if ($message !== ''): ?>
        <div class="py-alert success" role="alert">✅ <?= payEsc($message) ?></div>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <div class="py-alert error" role="alert">⚠️ <?= payEsc($error) ?></div>
    <?php endif; ?>

    <form method="post" action="" autocomplete="off" id="gwForm">
        <input type="hidden" name="csrf" value="<?= payEsc($csrfToken) ?>">
        <input type="hidden" name="pay_gateway" id="pay_gateway" value="<?= payEsc($selectedGateway) ?>">

        <!-- PILIH GATEWAY (3 KARTU INTERAKTIF) -->
        <section class="gw-grid mb-3" role="radiogroup" aria-label="Pilih Payment Gateway">
            <button type="button" class="gw-card <?= $selectedGateway === 'midtrans' ? 'selected' : '' ?>" data-pick="midtrans">
                <div class="gw-top">
                    <span class="gw-icon mt">🏦</span>
                    <span class="gw-badge"><?= $selectedGateway === 'midtrans' ? '✔ Aktif' : 'Pilih' ?></span>
                </div>
                <span class="gw-name">Midtrans</span>
                <span class="gw-desc">Core API QRIS otomatis (Sandbox &amp; Produksi)</span>
            </button>

            <button type="button" class="gw-card <?= $selectedGateway === 'tripay' ? 'selected' : '' ?>" data-pick="tripay">
                <div class="gw-top">
                    <span class="gw-icon tp">⚡</span>
                    <span class="gw-badge"><?= $selectedGateway === 'tripay' ? '✔ Aktif' : 'Pilih' ?></span>
                </div>
                <span class="gw-name">Tripay</span>
                <span class="gw-desc">Payment Gateway Indonesia (QRIS &amp; Channel Lokal)</span>
            </button>

            <button type="button" class="gw-card <?= $selectedGateway === 'qris_static' ? 'selected' : '' ?>" data-pick="qris_static">
                <div class="gw-top">
                    <span class="gw-icon qr">📱</span>
                    <span class="gw-badge"><?= $selectedGateway === 'qris_static' ? '✔ Aktif' : 'Pilih' ?></span>
                </div>
                <span class="gw-name">QRIS Static / Payhook</span>
                <span class="gw-desc">QRIS statis dinamis + kode unik + webhook notifikasi</span>
            </button>
        </section>

        <!-- PANEL KONFIGURASI -->
        <section class="py-panel">
            <div class="py-panel-hd">
                <h2 id="panelHeading">⚙️ Konfigurasi Pembayaran</h2>
                <span style="font-size:.75rem;color:var(--py-muted);">Tersimpan aman di SQLite <code>app_settings</code></span>
            </div>

            <div class="py-panel-bd">
                <!-- PENGATURAN UMUM QR -->
                <div class="row">
                    <div class="col-md-6 form-group">
                        <label class="form-lbl" for="pay_qr_ttl">Masa Berlaku QR (detik)</label>
                        <input class="py-ctrl" id="pay_qr_ttl" name="pay_qr_ttl" type="number" min="60" max="86400"
                               value="<?= payEsc($settings['pay_qr_ttl']) ?>" required>
                        <div class="preset-row">
                            <button type="button" class="preset-btn" onclick="setTtl(300)">5 mnt</button>
                            <button type="button" class="preset-btn" onclick="setTtl(900)">15 mnt</button>
                            <button type="button" class="preset-btn" onclick="setTtl(1800)">30 mnt</button>
                            <button type="button" class="preset-btn" onclick="setTtl(3600)">1 jam</button>
                        </div>
                    </div>

                    <div class="col-md-6 form-group">
                        <label class="form-lbl">Mode Pembayaran QRIS</label>
                        <label class="sw-box" for="qris_auto_enabled" style="cursor:pointer;">
                            <span>
                                <span class="sw-title">Aktifkan QR Otomatis</span>
                                <span class="sw-sub">Voucher/tagihan diproses otomatis saat pembayaran masuk</span>
                            </span>
                            <input class="sw-input" type="checkbox" id="qris_auto_enabled" name="qris_auto_enabled" value="1"
                                   <?= $settings['qris_auto_enabled'] === '1' ? 'checked' : '' ?>>
                        </label>
                    </div>
                </div>

                <hr style="border-color:var(--py-border);margin:14px 0 18px;">

                <!-- SECTION: MIDTRANS -->
                <div class="gw-section" data-gateway="midtrans">
                    <div class="form-group">
                        <label class="sw-box" for="midtrans_is_prod" style="cursor:pointer;">
                            <span>
                                <span class="sw-title">Mode Produksi Midtrans</span>
                                <span class="sw-sub">Aktifkan untuk transaksi live; matikan untuk Sandbox testing</span>
                            </span>
                            <input class="sw-input" type="checkbox" id="midtrans_is_prod" name="midtrans_is_prod" value="1"
                                   <?= $settings['midtrans_is_prod'] === '1' ? 'checked' : '' ?>
                                   onchange="syncMidtransUrl()">
                        </label>
                    </div>

                    <div class="form-group">
                        <label class="form-lbl" for="midtrans_base_url">Base URL Midtrans</label>
                        <input class="py-ctrl" id="midtrans_base_url" name="midtrans_base_url" type="url"
                               value="<?= payEsc($settings['midtrans_base_url']) ?>" placeholder="https://api.midtrans.com">
                    </div>

                    <div class="form-group mb-0">
                        <label class="form-lbl" for="midtrans_server_key">Midtrans Server Key</label>
                        <div class="secret-wrap">
                            <input class="py-ctrl" id="midtrans_server_key" name="midtrans_server_key" type="password"
                                   value="<?= payEsc($settings['midtrans_server_key']) ?>" placeholder="SB-Mid-server-... atau Mid-server-...">
                            <button type="button" class="btn-mini" onclick="toggleEye('midtrans_server_key', this)">👁</button>
                        </div>
                    </div>
                </div>

                <!-- SECTION: TRIPAY -->
                <div class="gw-section" data-gateway="tripay">
                    <div class="row">
                        <div class="col-md-7 form-group">
                            <label class="form-lbl" for="tripay_base_url">Base URL Tripay</label>
                            <input class="py-ctrl" id="tripay_base_url" name="tripay_base_url" type="url"
                                   value="<?= payEsc($settings['tripay_base_url']) ?>" placeholder="https://tripay.co.id/api">
                            <div class="preset-row">
                                <button type="button" class="preset-btn" onclick="document.getElementById('tripay_base_url').value='https://tripay.co.id/api'">Produksi</button>
                                <button type="button" class="preset-btn" onclick="document.getElementById('tripay_base_url').value='https://tripay.co.id/api-sandbox'">Sandbox</button>
                            </div>
                        </div>

                        <div class="col-md-5 form-group">
                            <label class="form-lbl" for="tripay_merchant_code">Merchant Code</label>
                            <input class="py-ctrl" id="tripay_merchant_code" name="tripay_merchant_code" type="text"
                                   value="<?= payEsc($settings['tripay_merchant_code']) ?>" placeholder="Contoh: T12345">
                        </div>

                        <div class="col-md-6 form-group mb-md-0">
                            <label class="form-lbl" for="tripay_api_key">Tripay API Key</label>
                            <div class="secret-wrap">
                                <input class="py-ctrl" id="tripay_api_key" name="tripay_api_key" type="password"
                                       value="<?= payEsc($settings['tripay_api_key']) ?>">
                                <button type="button" class="btn-mini" onclick="toggleEye('tripay_api_key', this)">👁</button>
                            </div>
                        </div>

                        <div class="col-md-6 form-group mb-0">
                            <label class="form-lbl" for="tripay_private_key">Tripay Private Key</label>
                            <div class="secret-wrap">
                                <input class="py-ctrl" id="tripay_private_key" name="tripay_private_key" type="password"
                                       value="<?= payEsc($settings['tripay_private_key']) ?>">
                                <button type="button" class="btn-mini" onclick="toggleEye('tripay_private_key', this)">👁</button>
                            </div>
                        </div>
                    </div>
                </div>

                <!-- SECTION: QRIS STATIC / PAYHOOK -->
                <div class="gw-section" data-gateway="qris_static">
                    <div class="form-group">
                        <label class="form-lbl" for="qris_static_string">QRIS Static String (EMVCo)</label>
                        <textarea class="py-ctrl" id="qris_static_string" name="qris_static_string"
                                  placeholder="Tempel payload QRIS statis (diawali 000201...)"><?= payEsc($settings['qris_static_string']) ?></textarea>
                        <div id="qrisCheck"></div>
                    </div>

                    <div class="row">
                        <div class="col-md-6 form-group">
                            <label class="form-lbl" for="payhook_base_url">Payhook Base URL</label>
                            <input class="py-ctrl" id="payhook_base_url" name="payhook_base_url" type="url"
                                   value="<?= payEsc($settings['payhook_base_url']) ?>" placeholder="https://payhook.freehost.id">
                        </div>

                        <div class="col-md-6 form-group">
                            <label class="form-lbl" for="payhook_api_key">Payhook API Key</label>
                            <div class="secret-wrap">
                                <input class="py-ctrl" id="payhook_api_key" name="payhook_api_key" type="password"
                                       value="<?= payEsc($settings['payhook_api_key']) ?>">
                                <button type="button" class="btn-mini" onclick="toggleEye('payhook_api_key', this)">👁</button>
                            </div>
                        </div>

                        <div class="col-12 form-group mb-0">
                            <label class="form-lbl" for="payhook_webhook_secret">Payhook Webhook Secret (Opsional)</label>
                            <div class="secret-wrap">
                                <input class="py-ctrl" id="payhook_webhook_secret" name="payhook_webhook_secret" type="password"
                                       value="<?= payEsc($settings['payhook_webhook_secret']) ?>" placeholder="Rahasia validasi webhook">
                                <button type="button" class="btn-mini" onclick="toggleEye('payhook_webhook_secret', this)">👁</button>
                                <button type="button" class="btn-mini" onclick="genSecret()">🎲 Acak</button>
                            </div>
                        </div>
                    </div>
                </div>

            </div>
        </section>

        <!-- PANEL PENGATURAN NILAI UNIK (KODE UNIK) -->
        <section class="py-panel mt-3" id="uniquePanel">
            <div class="py-panel-hd">
                <h2>🔢 Pengaturan Nilai Unik (Kode Unik)</h2>
                <span style="font-size:.75rem;color:var(--py-muted);">Atur nominal unik untuk Voucher, Tagihan, &amp; Transaksi Lainnya</span>
            </div>

            <div class="py-panel-bd">
                <div class="row">
                    <div class="col-md-7 form-group">
                        <label class="sw-box" for="pay_unique_enabled" style="cursor:pointer;">
                            <span>
                                <span class="sw-title">Aktifkan Nilai Unik Otomatis</span>
                                <span class="sw-sub">Tambahkan/kurangi kode unik agar mutasi QRIS otomatis cocok tanpa bentrok</span>
                            </span>
                            <input class="sw-input" type="checkbox" id="pay_unique_enabled" name="pay_unique_enabled" value="1"
                                   <?= $settings['pay_unique_enabled'] === '1' ? 'checked' : '' ?>>
                        </label>
                    </div>

                    <div class="col-md-5 form-group">
                        <label class="form-lbl" for="pay_unique_min_amount">Batas Minimal Nominal Akhir (Rp)</label>
                        <input class="py-ctrl" id="pay_unique_min_amount" name="pay_unique_min_amount" type="number" min="100" max="1000000"
                               value="<?= payEsc($settings['pay_unique_min_amount']) ?>" required>
                        <div class="preset-row">
                            <button type="button" class="preset-btn" onclick="setFloorAmount(500)">Rp 500</button>
                            <button type="button" class="preset-btn" onclick="setFloorAmount(1000)">Rp 1.000</button>
                            <button type="button" class="preset-btn" onclick="setFloorAmount(2000)">Rp 2.000</button>
                        </div>
                    </div>
                </div>

                <?php
                $uniqueRows = [
                    [
                        'key'    => 'voucher',
                        'icon'   => '🎫',
                        'title'  => 'Harga Voucher (Hotspot)',
                        'desc'   => 'Berlaku untuk pembelian voucher hotspot di portal tagihan & login page.',
                        'sample' => 5000,
                    ],
                    [
                        'key'    => 'invoice',
                        'icon'   => '🧾',
                        'title'  => 'Tagihan Bulanan (Member)',
                        'desc'   => 'Berlaku untuk pembayaran tagihan/invoice pelanggan bulanan.',
                        'sample' => 100000,
                    ],
                    [
                        'key'    => 'other',
                        'icon'   => '💰',
                        'title'  => 'Top Up Seller (QRIS) & Lainnya',
                        'desc'   => 'Berlaku untuk top up saldo seller via QRIS otomatis dan transaksi lainnya. Top up manual admin tetap nominal pas.',
                        'sample' => 25000,
                    ],
                ];
                ?>

                <div class="uniq-grid" id="uniqueRulesWrap">
                    <?php foreach ($uniqueRows as $uRow):
                        $uKey  = $uRow['key'];
                        $uMode = (string) ($settings["pay_unique_{$uKey}_mode"] ?? 'add');
                        $uMin  = (string) ($settings["pay_unique_{$uKey}_min"] ?? '1');
                        $uMax  = (string) ($settings["pay_unique_{$uKey}_max"] ?? '999');
                    ?>
                        <div class="uniq-card" data-unique-group="<?= payEsc($uKey) ?>" data-sample="<?= (int) $uRow['sample'] ?>">
                            <div class="uniq-head">
                                <div>
                                    <div class="uniq-title"><?= $uRow['icon'] ?> <?= payEsc($uRow['title']) ?></div>
                                    <div class="uniq-desc"><?= payEsc($uRow['desc']) ?></div>
                                </div>
                                <span class="uniq-preview" id="uniqPrev_<?= payEsc($uKey) ?>">-</span>
                            </div>

                            <div class="row mt-2">
                                <div class="col-md-5 form-group mb-md-0">
                                    <label class="form-lbl" for="pay_unique_<?= payEsc($uKey) ?>_mode">Mode Nominal Unik</label>
                                    <select class="py-ctrl" id="pay_unique_<?= payEsc($uKey) ?>_mode" name="pay_unique_<?= payEsc($uKey) ?>_mode">
                                        <option value="add" <?= $uMode === 'add' ? 'selected' : '' ?>>➕ Tambah (+)</option>
                                        <option value="sub" <?= $uMode === 'sub' ? 'selected' : '' ?>>➖ Kurang (-)</option>
                                        <option value="none" <?= $uMode === 'none' ? 'selected' : '' ?>>⛔ Nonaktif (Harga Pas)</option>
                                    </select>
                                </div>

                                <div class="col-6 col-md-3 form-group mb-0">
                                    <label class="form-lbl" for="pay_unique_<?= payEsc($uKey) ?>_min">Min (Rp)</label>
                                    <input class="py-ctrl" id="pay_unique_<?= payEsc($uKey) ?>_min" name="pay_unique_<?= payEsc($uKey) ?>_min"
                                           type="number" min="1" max="9999" value="<?= payEsc($uMin) ?>" required>
                                </div>

                                <div class="col-6 col-md-4 form-group mb-0">
                                    <label class="form-lbl" for="pay_unique_<?= payEsc($uKey) ?>_max">Max (Rp)</label>
                                    <input class="py-ctrl" id="pay_unique_<?= payEsc($uKey) ?>_max" name="pay_unique_<?= payEsc($uKey) ?>_max"
                                           type="number" min="1" max="9999" value="<?= payEsc($uMax) ?>" required>
                                </div>
                            </div>

                            <div class="preset-row mt-2">
                                <button type="button" class="preset-btn" onclick="setUniqueRange('<?= payEsc($uKey) ?>', 1, 99)">1–99</button>
                                <button type="button" class="preset-btn" onclick="setUniqueRange('<?= payEsc($uKey) ?>', 1, 299)">1–299</button>
                                <button type="button" class="preset-btn" onclick="setUniqueRange('<?= payEsc($uKey) ?>', 1, 499)">1–499</button>
                                <button type="button" class="preset-btn" onclick="setUniqueRange('<?= payEsc($uKey) ?>', 1, 999)">1–999</button>
                            </div>
                        </div>
                    <?php endforeach; ?>
                </div>

                <div class="save-bar">
                    <span style="font-size:.78rem;color:var(--py-muted);">Perubahan gateway &amp; nilai unik langsung aktif untuk portal QRIS &amp; pembayaran member.</span>
                    <button type="submit" class="btn-save">💾 Simpan Pengaturan</button>
                </div>
            </div>
        </section>
    </form>
</div>

</div><!-- /#main-content -->

<script src="<?= htmlspecialchars(backend_asset('js/payment-gateway.js'), ENT_QUOTES, 'UTF-8') ?>"></script>
</body>
</html>
