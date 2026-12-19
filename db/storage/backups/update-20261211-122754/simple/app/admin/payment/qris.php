<?php
/**
 * ==========================================================================
 * qris.php — Penerjemah / Konverter QRIS Otomatis (Gambar ↔ String EMVCo)
 * Path    : simple/app/admin/payment/qris.php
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

function qrisEsc(mixed $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function qrisSettingsSchema(PDO $pdo): array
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

function qrisUpsertSetting(PDO $pdo, array $schema, string $k, string $v): void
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

if (empty($_SESSION['csrf_qris_tool'])) {
    $_SESSION['csrf_qris_tool'] = bin2hex(random_bytes(32));
}
$csrfToken = (string) $_SESSION['csrf_qris_tool'];

$pdo           = db();
$savedQris     = '';
$message       = '';
$error         = '';

try {
    $schema = qrisSettingsSchema($pdo);
    $kCol   = '"' . $schema['k'] . '"';
    $vCol   = '"' . $schema['v'] . '"';

    if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'save_qris_static') {
        $csrf = (string) ($_POST['csrf'] ?? '');
        if (!hash_equals($csrfToken, $csrf)) {
            throw new RuntimeException('Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.');
        }

        $qrisStr = trim((string) ($_POST['qris_static_string'] ?? ''));
        if ($qrisStr === '') {
            throw new RuntimeException('String QRIS tidak boleh kosong.');
        }
        if (!str_starts_with($qrisStr, '000201') || substr($qrisStr, -8, 4) !== '6304') {
            throw new RuntimeException('Format string QRIS EMVCo tidak valid (harus diawali 000201 dan berakhiran tag CRC 6304).');
        }

        qrisUpsertSetting($pdo, $schema, 'qris_static_string', $qrisStr);
        $message = 'String QRIS Statis berhasil disimpan ke pengaturan Payment Gateway (app_settings).';
    }

    $stGet = $pdo->prepare("SELECT {$vCol} FROM app_settings WHERE {$kCol} = 'qris_static_string' LIMIT 1");
    $stGet->execute();
    $savedQris = trim((string) ($stGet->fetchColumn() ?: ''));
} catch (Throwable $ex) {
    $error = $ex->getMessage();
}

$pageTitle = 'Penerjemah QRIS (Gambar ↔ String)';
$bodyClass = 'light';
$pageCss   = ['css/payment-gateway.css', 'css/payment-qris.css'];

require_once __DIR__ . '/../../../partials/layout.php';
?>

<header class="py-topbar">
    <h1>📷 Penerjemah QRIS (Gambar ↔ String)</h1>
    <div class="py-nav">
        <a href="<?= qrisEsc(URL_ORDER) ?>" class="py-pill">🧾 Order</a>
        <a href="<?= qrisEsc(URL_GATEWAY) ?>" class="py-pill">💳 Payment Gateway</a>
        <a href="<?= qrisEsc(URL_QRIS_TOOL) ?>" class="py-pill active">📷 QRIS Converter</a>
        <button type="button" class="py-pill" id="btn-theme" onclick="toggleQrisTheme()">🌙 Gelap</button>
    </div>
</header>

<div class="py-wrap qris-wrap">
    <?php if ($message !== ''): ?>
        <div class="py-alert success" role="alert">✅ <?= qrisEsc($message) ?></div>
    <?php endif; ?>
    <?php if ($error !== ''): ?>
        <div class="py-alert error" role="alert">⚠️ <?= qrisEsc($error) ?></div>
    <?php endif; ?>

    <!-- RINGKASAN INFO -->
    <section class="qris-banner">
        <div>
            <h2>Konverter QRIS EMVCo 2 Arah</h2>
            <p>Seret / unggah / tempel (<code>Ctrl+V</code>) gambar QRIS untuk membaca string secara otomatis, atau masukkan string QRIS untuk menghasilkan gambar QRIS siap unduh (mendukung nominal dinamis).</p>
        </div>
        <?php if ($savedQris !== ''): ?>
            <button type="button" class="btn-qris-ghost" id="btnLoadSaved" title="Muat string QRIS statis yang tersimpan di Payment Gateway">
                📂 Muat QRIS Tersimpan
            </button>
        <?php endif; ?>
    </section>

    <!-- DUA PANEL UTAMA: GAMBAR -> STRING & STRING -> GAMBAR -->
    <div class="qris-grid">

        <!-- ==================== PANEL 1: GAMBAR -> STRING ==================== -->
        <section class="py-panel qris-card">
            <div class="py-panel-hd">
                <h2>🖼️ Gambar QRIS → String</h2>
                <span class="qris-badge-pill">Auto Decode</span>
            </div>
            <div class="py-panel-bd">
                <div class="qris-dropzone" id="dropzone" tabindex="0" role="button" aria-label="Seret atau pilih gambar QRIS">
                    <input type="file" id="qrisFileInput" accept="image/*" hidden>
                    <div class="dz-empty" id="dzEmpty">
                        <div class="dz-icon">📤</div>
                        <div class="dz-title">Seret &amp; Lepas Gambar QRIS di sini</div>
                        <div class="dz-sub">atau klik untuk pilih file (PNG, JPG, WEBP) · bisa juga <b>Ctrl+V</b></div>
                    </div>
                    <div class="dz-preview" id="dzPreview" hidden>
                        <img id="dzPreviewImg" alt="Preview gambar QRIS">
                        <div class="dz-preview-bar">
                            <span id="dzFileName" class="dz-filename">-</span>
                            <button type="button" class="btn-mini" id="btnResetUpload">✕ Ganti Gambar</button>
                        </div>
                    </div>
                </div>

                <div class="qris-status" id="decodeStatus" hidden></div>

                <div class="form-group mt-3 mb-2">
                    <div class="qris-lbl-row">
                        <label class="form-lbl mb-0" for="decodedString">Hasil String QRIS (EMVCo)</label>
                        <span class="qris-char-cnt" id="decodedLen">0 karakter</span>
                    </div>
                    <textarea class="py-ctrl qris-textarea" id="decodedString" rows="4"
                              placeholder="String QRIS hasil pembacaan gambar akan muncul otomatis di sini..." readonly></textarea>
                </div>

                <div class="qris-meta-grid" id="decodedMeta" hidden></div>

                <div class="qris-actions">
                    <button type="button" class="btn-qris primary" id="btnCopyDecoded" disabled>📋 Salin String</button>
                    <button type="button" class="btn-qris secondary" id="btnSendToEncoder" disabled>➡️ Buat Gambar QR</button>
                    <form method="post" action="" id="saveQrisForm" class="d-inline">
                        <input type="hidden" name="csrf" value="<?= qrisEsc($csrfToken) ?>">
                        <input type="hidden" name="action" value="save_qris_static">
                        <input type="hidden" name="qris_static_string" id="saveQrisInput" value="">
                        <button type="submit" class="btn-qris success" id="btnSaveGateway" disabled
                                title="Simpan hasil string sebagai QRIS Static di Payment Gateway">
                            💾 Simpan ke Gateway
                        </button>
                    </form>
                </div>
            </div>
        </section>

        <!-- ==================== PANEL 2: STRING -> GAMBAR ==================== -->
        <section class="py-panel qris-card">
            <div class="py-panel-hd">
                <h2>🔤 String → Gambar QRIS</h2>
                <span class="qris-badge-pill purple">Live Render</span>
            </div>
            <div class="py-panel-bd">
                <div class="form-group mb-2">
                    <div class="qris-lbl-row">
                        <label class="form-lbl mb-0" for="encodeInput">String QRIS (EMVCo)</label>
                        <button type="button" class="qris-link-btn" id="btnClearEncode">Bersihkan</button>
                    </div>
                    <textarea class="py-ctrl qris-textarea" id="encodeInput" rows="4"
                              placeholder="Tempel string QRIS (diawali 000201...) untuk langsung dibuat gambar QR-nya..."><?= qrisEsc($savedQris) ?></textarea>
                </div>

                <div class="qris-opts-row">
                    <div class="form-group mb-2">
                        <label class="form-lbl" for="dynamicAmount">Nominal Dinamis (Opsional, Rp)</label>
                        <input class="py-ctrl" id="dynamicAmount" type="number" min="0" step="500" placeholder="Kosong = Statis asli">
                        <div class="preset-row">
                            <button type="button" class="preset-btn" data-amt="0">Statis</button>
                            <button type="button" class="preset-btn" data-amt="5000">5rb</button>
                            <button type="button" class="preset-btn" data-amt="10000">10rb</button>
                            <button type="button" class="preset-btn" data-amt="25000">25rb</button>
                            <button type="button" class="preset-btn" data-amt="50000">50rb</button>
                            <button type="button" class="preset-btn" data-amt="100000">100rb</button>
                        </div>
                    </div>

                    <div class="form-group mb-2">
                        <label class="form-lbl" for="qrStyle">Tampilan Gambar</label>
                        <select class="py-ctrl" id="qrStyle">
                            <option value="poster" selected>Kartu Poster QRIS (Merchant + Nominal)</option>
                            <option value="plain">QR Polos (Putih Bersih)</option>
                        </select>
                        <div class="preset-row mt-1">
                            <select class="py-ctrl qris-size-sel" id="qrSize" aria-label="Ukuran QR">
                                <option value="320">Ukuran 320px</option>
                                <option value="440" selected>Ukuran 440px (Standar)</option>
                                <option value="640">Ukuran 640px (HD Cetak)</option>
                            </select>
                        </div>
                    </div>
                </div>

                <div class="qris-meta-grid" id="encodeMeta" hidden></div>

                <div class="qris-output-box" id="qrOutputBox">
                    <div class="qris-empty-qr" id="qrEmptyHint">
                        <div>📱</div>
                        <span>Masukkan string QRIS di atas untuk menampilkan gambar QR secara otomatis.</span>
                    </div>
                    <canvas id="qrOutputCanvas" hidden></canvas>
                    <div id="qrScratch" style="position:absolute;left:-9999px;top:-9999px;" aria-hidden="true"></div>
                </div>

                <div class="qris-actions">
                    <button type="button" class="btn-qris primary" id="btnDownloadPng" disabled>⬇️ Unduh PNG</button>
                    <button type="button" class="btn-qris secondary" id="btnCopyImg" disabled>🖼️ Salin Gambar</button>
                    <button type="button" class="btn-qris secondary" id="btnCopyEncodedStr" disabled>📋 Salin String Hasil</button>
                </div>
            </div>
        </section>

    </div>
</div>

</div><!-- /#main-content -->

<script>
window.QRIS_TOOL_CFG = {
    savedQris: <?= json_encode($savedQris, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>
};
</script>
<script src="https://cdn.jsdelivr.net/npm/jsqr@1.4.0/dist/jsQR.min.js" defer></script>
<script src="https://cdn.jsdelivr.net/npm/qrcodejs@1.0.0/qrcode.min.js" defer></script>
<script src="<?= htmlspecialchars(backend_asset('js/payment-qris.js'), ENT_QUOTES, 'UTF-8') ?>" defer></script>
</body>
</html>
