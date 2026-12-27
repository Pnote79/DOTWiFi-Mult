<?php
/**
 * ==========================================================================
 * invoice.php — FILE TERPUSAT INVOICE & KWITANSI + STUDIO TEMA & TAG
 * Path        : simple/app/admin/income/invoice.php (Route: /simple/invoice)
 *
 * Fitur dalam 1 file tunggal:
 *   1. Preview HTML Invoice (Belum Bayar) & Kwitansi (Lunas) sesuai tema & tag
 *   2. Mode Embed (?embed=1) untuk modal iframe di App Seller & Portal Tagihan
 *   3. Generator PDF 1.4 Native (?mode=pdf / ?mode=pdf&dl=1) mengikuti tema & tag
 *   4. Cetak Biasa (A4) & Cetak Print Thermal 58mm (monokrom tajam)
 *   5. Share PDF/Teks langsung ke WhatsApp
 *   6. Form Admin Pilih Tema & Edit Tag/Label (?settings=1) + Live Preview instan
 *
 * Dapat juga di-require sebagai library helper dengan mendefinisikan
 * INVOICE_LIB_ONLY sebelum require_once.
 * ==========================================================================
 */

declare(strict_types=1);

if (!function_exists('invoiceThemePresets')) {
    /**
     * Daftar preset tema warna untuk HTML & PDF Invoice/Kwitansi.
     *
     * @return array<string, array<string, mixed>>
     */
    function invoiceThemePresets(): array
    {
        return [
            'navy' => [
                'label'        => 'Navy Pro',
                'desc'         => 'Header navy gelap elegan',
                'hd_bg'        => 'linear-gradient(135deg, #0f172a 0%, #1e293b 100%)',
                'hd_text'      => '#ffffff',
                'hd_sub'       => '#cbd5e1',
                'hd_meta'      => '#94a3b8',
                'brand_accent' => '#ef4444',
                'paid_color'   => '#16a34a',
                'paid_grad'    => 'linear-gradient(135deg, #16a34a, #10b981)',
                'paid_soft'    => '#f0fdf4',
                'vc_accent'    => '#0f172a',
                'vc_soft'      => '#f1f5f9',
                'pdf_vc_accent'=> '0.06 0.11 0.22',
                'pdf_vc_soft'  => '0.95 0.96 0.98',
                'unpaid_color' => '#e11d48',
                'unpaid_grad'  => 'linear-gradient(135deg, #e11d48, #f97316)',
                'unpaid_soft'  => '#fff1f2',
                'tbl_bg'       => '#0f172a',
                'tbl_text'     => '#ffffff',
                'pdf_hd'       => '0.06 0.11 0.22',
                'pdf_hd_light' => false,
                'pdf_paid'     => '0.09 0.64 0.29',
                'pdf_unpaid'   => '0.88 0.11 0.28',
                'pdf_tbl'      => '0.06 0.11 0.22',
                'swatch'       => ['#0f172a', '#334155', '#ef4444'],
            ],
            'ocean' => [
                'label'        => 'Ocean Blue',
                'desc'         => 'Biru modern segar',
                'hd_bg'        => 'linear-gradient(135deg, #1e3a8a 0%, #0284c7 100%)',
                'hd_text'      => '#ffffff',
                'hd_sub'       => '#e0f2fe',
                'hd_meta'      => '#bae6fd',
                'brand_accent' => '#fde047',
                'paid_color'   => '#059669',
                'paid_grad'    => 'linear-gradient(135deg, #059669, #10b981)',
                'paid_soft'    => '#ecfdf5',
                'vc_accent'    => '#0284c7',
                'vc_soft'      => '#f0f9ff',
                'pdf_vc_accent'=> '0.01 0.52 0.78',
                'pdf_vc_soft'  => '0.94 0.98 1.00',
                'unpaid_color' => '#ea580c',
                'unpaid_grad'  => 'linear-gradient(135deg, #ea580c, #f97316)',
                'unpaid_soft'  => '#fff7ed',
                'tbl_bg'       => '#1e3a8a',
                'tbl_text'     => '#ffffff',
                'pdf_hd'       => '0.12 0.23 0.54',
                'pdf_hd_light' => false,
                'pdf_paid'     => '0.02 0.59 0.41',
                'pdf_unpaid'   => '0.92 0.35 0.05',
                'pdf_tbl'      => '0.12 0.23 0.54',
                'swatch'       => ['#1e3a8a', '#0284c7', '#38bdf8'],
            ],
            'emerald' => [
                'label'        => 'Emerald Fresh',
                'desc'         => 'Hijau zamrud bersih',
                'hd_bg'        => 'linear-gradient(135deg, #064e3b 0%, #059669 100%)',
                'hd_text'      => '#ffffff',
                'hd_sub'       => '#d1fae5',
                'hd_meta'      => '#a7f3d0',
                'brand_accent' => '#fef08a',
                'paid_color'   => '#16a34a',
                'paid_grad'    => 'linear-gradient(135deg, #15803d, #22c55e)',
                'paid_soft'    => '#f0fdf4',
                'vc_accent'    => '#059669',
                'vc_soft'      => '#ecfdf5',
                'pdf_vc_accent'=> '0.02 0.59 0.41',
                'pdf_vc_soft'  => '0.93 0.99 0.96',
                'unpaid_color' => '#dc2626',
                'unpaid_grad'  => 'linear-gradient(135deg, #dc2626, #ef4444)',
                'unpaid_soft'  => '#fef2f2',
                'tbl_bg'       => '#064e3b',
                'tbl_text'     => '#ffffff',
                'pdf_hd'       => '0.02 0.31 0.23',
                'pdf_hd_light' => false,
                'pdf_paid'     => '0.09 0.64 0.29',
                'pdf_unpaid'   => '0.86 0.15 0.15',
                'pdf_tbl'      => '0.02 0.31 0.23',
                'swatch'       => ['#064e3b', '#059669', '#22c55e'],
            ],
            'royal' => [
                'label'        => 'Royal Violet',
                'desc'         => 'Ungu premium eksklusif',
                'hd_bg'        => 'linear-gradient(135deg, #3b0764 0%, #7c3aed 100%)',
                'hd_text'      => '#ffffff',
                'hd_sub'       => '#ede9fe',
                'hd_meta'      => '#ddd6fe',
                'brand_accent' => '#f9a8d4',
                'paid_color'   => '#10b981',
                'paid_grad'    => 'linear-gradient(135deg, #059669, #10b981)',
                'paid_soft'    => '#ecfdf5',
                'vc_accent'    => '#7c3aed',
                'vc_soft'      => '#f5f3ff',
                'pdf_vc_accent'=> '0.49 0.23 0.93',
                'pdf_vc_soft'  => '0.96 0.95 1.00',
                'unpaid_color' => '#e11d48',
                'unpaid_grad'  => 'linear-gradient(135deg, #be123c, #f43f5e)',
                'unpaid_soft'  => '#fff1f2',
                'tbl_bg'       => '#4c1d95',
                'tbl_text'     => '#ffffff',
                'pdf_hd'       => '0.30 0.11 0.58',
                'pdf_hd_light' => false,
                'pdf_paid'     => '0.06 0.73 0.51',
                'pdf_unpaid'   => '0.88 0.11 0.28',
                'pdf_tbl'      => '0.30 0.11 0.58',
                'swatch'       => ['#3b0764', '#7c3aed', '#c084fc'],
            ],
            'crimson' => [
                'label'        => 'Crimson Executive',
                'desc'         => 'Merah tegas & profesional',
                'hd_bg'        => 'linear-gradient(135deg, #7f1d1d 0%, #be123c 100%)',
                'hd_text'      => '#ffffff',
                'hd_sub'       => '#ffe4e6',
                'hd_meta'      => '#fecdd3',
                'brand_accent' => '#fde047',
                'paid_color'   => '#15803d',
                'paid_grad'    => 'linear-gradient(135deg, #15803d, #16a34a)',
                'paid_soft'    => '#f0fdf4',
                'vc_accent'    => '#be123c',
                'vc_soft'      => '#fff1f2',
                'pdf_vc_accent'=> '0.75 0.07 0.24',
                'pdf_vc_soft'  => '1.00 0.95 0.95',
                'unpaid_color' => '#d97706',
                'unpaid_grad'  => 'linear-gradient(135deg, #b45309, #f59e0b)',
                'unpaid_soft'  => '#fffbeb',
                'tbl_bg'       => '#7f1d1d',
                'tbl_text'     => '#ffffff',
                'pdf_hd'       => '0.50 0.11 0.11',
                'pdf_hd_light' => false,
                'pdf_paid'     => '0.08 0.50 0.24',
                'pdf_unpaid'   => '0.85 0.47 0.02',
                'pdf_tbl'      => '0.50 0.11 0.11',
                'swatch'       => ['#7f1d1d', '#be123c', '#f43f5e'],
            ],
            'minimal' => [
                'label'        => 'Minimalist Clean',
                'desc'         => 'Putih bersih, hemat tinta',
                'hd_bg'        => 'linear-gradient(135deg, #f8fafc 0%, #ffffff 100%)',
                'hd_text'      => '#0f172a',
                'hd_sub'       => '#475569',
                'hd_meta'      => '#64748b',
                'brand_accent' => '#2563eb',
                'paid_color'   => '#15803d',
                'paid_grad'    => 'linear-gradient(135deg, #15803d, #16a34a)',
                'paid_soft'    => '#f0fdf4',
                'vc_accent'    => '#1e293b',
                'vc_soft'      => '#f8fafc',
                'pdf_vc_accent'=> '0.12 0.16 0.23',
                'pdf_vc_soft'  => '0.97 0.98 0.99',
                'unpaid_color' => '#dc2626',
                'unpaid_grad'  => 'linear-gradient(135deg, #dc2626, #ef4444)',
                'unpaid_soft'  => '#fef2f2',
                'tbl_bg'       => '#1e293b',
                'tbl_text'     => '#ffffff',
                'pdf_hd'       => '0.97 0.98 0.99',
                'pdf_hd_light' => true,
                'pdf_paid'     => '0.08 0.50 0.24',
                'pdf_unpaid'   => '0.86 0.15 0.15',
                'pdf_tbl'      => '0.12 0.16 0.23',
                'swatch'       => ['#f8fafc', '#2563eb', '#1e293b'],
            ],
        ];
    }
}

if (!function_exists('invoiceDefaultSettings')) {
    /**
     * Nilai default seluruh pengaturan tema & tag Invoice/Kwitansi.
     *
     * @return array<string, string>
     */
    function invoiceDefaultSettings(): array
    {
        return [
            'inv_theme'        => 'navy',
            'inv_brand_name'   => '',
            'inv_tagline'      => 'Layanan Internet Wi-Fi & Broadband Cepat',
            'inv_meta'         => 'Koneksi Stabil · Dukungan Cepat · Billing Otomatis',
            'inv_address'      => '',
            'inv_title_paid'   => 'KWITANSI PEMBAYARAN',
            'inv_title_unpaid' => 'INVOICE TAGIHAN',
            'inv_tag_paid'     => 'LUNAS (PAID)',
            'inv_tag_unpaid'   => 'BELUM BAYAR (UNPAID)',
            'inv_prefix_paid'  => 'KWT',
            'inv_prefix_unpaid'=> 'INV',
            'inv_billto_paid'  => 'Diterima Dari',
            'inv_billto_unpaid'=> 'Ditagihkan Kepada',
            'inv_item_desc'    => 'Langganan Internet Wi-Fi Bulanan',
            'inv_stamp_paid'   => 'PEMBAYARAN LUNAS',
            'inv_stamp_unpaid' => 'MENUNGGU PEMBAYARAN',
            'inv_note_paid'    => "Status layanan internet Anda AKTIF. Simpan dokumen ini sebagai bukti pembayaran resmi.\nHubungi admin melalui WhatsApp jika memerlukan bantuan teknis.",
            'inv_note_unpaid'  => "Harap menyelesaikan tagihan sebelum jatuh tempo ({tempo}) untuk menghindari isolir otomatis.\nSetelah melakukan pembayaran, konfirmasi ke admin agar status segera diperbarui menjadi Lunas.",
            'inv_footer_text'   => 'Terima kasih atas kepercayaan Anda.',
            'inv_show_dns'      => '1',
            // Pengaturan Tema & Tag Voucher Hotspot
            'vc_theme'          => 'navy',
            'vc_subtitle'       => 'Voucher Wi-Fi Hotspot',
            'vc_code_label'     => 'Kode Voucher',
            'vc_footer_tip'     => 'Login Hotspot: {dns}',
            'vc_thermal_footer' => 'Terima kasih · Selamat berselancar',
        ];
    }
}

if (!function_exists('invoiceAppSettingsSchema')) {
    /**
     * Deteksi skema kolom tabel app_settings (mendukung key/value maupun skey/sval, dengan/tanpa updated_at).
     *
     * @return array{k:string, v:string, ts:bool}
     */
    function invoiceAppSettingsSchema(PDO $pdo): array
    {
        $cols = [];
        try {
            foreach ($pdo->query('PRAGMA table_info(app_settings)')->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $cols[(string) ($c['name'] ?? '')] = true;
            }
        } catch (Throwable $e) {
            $cols = [];
        }
        if (empty($cols)) {
            $pdo->exec('CREATE TABLE IF NOT EXISTS app_settings ("key" TEXT PRIMARY KEY, "value" TEXT NOT NULL DEFAULT \'\', updated_at DATETIME DEFAULT (datetime(\'now\', \'+7 hours\')))');
            return ['k' => 'key', 'v' => 'value', 'ts' => true];
        }
        $kCol = isset($cols['key']) ? 'key' : (isset($cols['skey']) ? 'skey' : 'key');
        $vCol = isset($cols['value']) ? 'value' : (isset($cols['sval']) ? 'sval' : 'value');
        return ['k' => $kCol, 'v' => $vCol, 'ts' => isset($cols['updated_at'])];
    }
}

if (!function_exists('invoiceLoadTemplateSettings')) {
    /**
     * Muat konfigurasi tema & tag Invoice/Kwitansi/Voucher dari SQLite app_settings.
     *
     * @return array<string, string>
     */
    function invoiceLoadTemplateSettings(): array
    {
        $cfg = invoiceDefaultSettings();
        try {
            if (function_exists('db')) {
                $pdo  = db();
                $sch  = invoiceAppSettingsSchema($pdo);
                $kCol = '"' . $sch['k'] . '"';
                $vCol = '"' . $sch['v'] . '"';
                $rows = $pdo->query("SELECT {$kCol} AS k, {$vCol} AS v FROM app_settings WHERE {$kCol} LIKE 'inv_%' OR {$kCol} LIKE 'vc_%' OR {$kCol} IN ('invoice_tagline','company_address','brand_tagline')")->fetchAll(PDO::FETCH_ASSOC);
                $map  = [];
                foreach ($rows as $r) {
                    $map[(string) ($r['k'] ?? '')] = (string) ($r['v'] ?? '');
                }
                // Kompatibilitas key lama bila key baru belum disimpan
                if (!isset($map['inv_tagline']) && (!empty($map['invoice_tagline']) || !empty($map['brand_tagline']))) {
                    $map['inv_tagline'] = trim((string) ($map['invoice_tagline'] ?: $map['brand_tagline']));
                }
                if (!isset($map['inv_address']) && !empty($map['company_address'])) {
                    $map['inv_address'] = trim((string) $map['company_address']);
                }
                foreach ($cfg as $k => $def) {
                    if (array_key_exists($k, $map)) {
                        $val = trim($map[$k]);
                        if ($val !== '' || in_array($k, ['inv_brand_name', 'inv_address', 'inv_meta', 'inv_show_dns'], true)) {
                            $cfg[$k] = $val;
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('invoiceLoadTemplateSettings: ' . $e->getMessage());
        }

        $presets = invoiceThemePresets();
        if (!isset($presets[$cfg['inv_theme']])) {
            $cfg['inv_theme'] = 'navy';
        }
        if (!isset($presets[$cfg['vc_theme']])) {
            $cfg['vc_theme'] = 'navy';
        }
        $cfg['inv_prefix_paid']   = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $cfg['inv_prefix_paid']) ?: 'KWT');
        $cfg['inv_prefix_unpaid'] = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $cfg['inv_prefix_unpaid']) ?: 'INV');
        $cfg['inv_show_dns']      = ($cfg['inv_show_dns'] === '0') ? '0' : '1';

        return $cfg;
    }
}

if (!function_exists('invoiceSaveTemplateSettings')) {
    /**
     * Simpan pengaturan tema & tag Invoice/Kwitansi/Voucher ke SQLite app_settings.
     *
     * @param array<string, mixed> $input
     * @return array<string, string>
     */
    function invoiceSaveTemplateSettings(array $input): array
    {
        $defaults = invoiceDefaultSettings();
        $presets  = invoiceThemePresets();
        $clean    = [];

        foreach ($defaults as $k => $def) {
            if ($k === 'inv_show_dns') {
                $clean[$k] = !empty($input[$k]) && (string) $input[$k] !== '0' ? '1' : '0';
                continue;
            }
            $val = trim((string) ($input[$k] ?? $def));
            if ($k === 'inv_theme' || $k === 'vc_theme') {
                $val = isset($presets[$val]) ? $val : 'navy';
            } elseif ($k === 'inv_prefix_paid' || $k === 'inv_prefix_unpaid') {
                $val = strtoupper(substr(preg_replace('/[^A-Za-z0-9]/', '', $val) ?: $def, 0, 8));
            } elseif (in_array($k, ['inv_note_paid', 'inv_note_unpaid'], true)) {
                $val = mb_substr($val !== '' ? $val : $def, 0, 600);
            } elseif (in_array($k, ['inv_brand_name', 'inv_address', 'inv_meta'], true)) {
                $val = mb_substr($val, 0, 160);
            } else {
                $val = mb_substr($val !== '' ? $val : $def, 0, 120);
            }
            $clean[$k] = $val;
        }

        $pdo  = db();
        $sch  = invoiceAppSettingsSchema($pdo);
        $kCol = '"' . $sch['k'] . '"';
        $vCol = '"' . $sch['v'] . '"';
        $upd  = $pdo->prepare(
            $sch['ts']
                ? "UPDATE app_settings SET {$vCol} = :v, updated_at = datetime('now', '+7 hours') WHERE {$kCol} = :k"
                : "UPDATE app_settings SET {$vCol} = :v WHERE {$kCol} = :k"
        );
        $ins  = $pdo->prepare(
            $sch['ts']
                ? "INSERT INTO app_settings ({$kCol}, {$vCol}, updated_at) VALUES (:k, :v, datetime('now', '+7 hours'))"
                : "INSERT INTO app_settings ({$kCol}, {$vCol}) VALUES (:k, :v)"
        );
        foreach ($clean as $k => $v) {
            $upd->execute([':k' => $k, ':v' => $v]);
            if ($upd->rowCount() === 0) {
                $ins->execute([':k' => $k, ':v' => $v]);
            }
        }

        return $clean;
    }
}

if (!function_exists('invoiceSigningSecret')) {
    function invoiceSigningSecret(): string
    {
        $parts = [
            defined('ROUTER_PASS') ? (string) ROUTER_PASS : '',
            defined('ROUTER_HOST') ? (string) ROUTER_HOST : '',
            defined('PAYHOOK_WEBHOOK_SECRET') ? (string) PAYHOOK_WEBHOOK_SECRET : '',
            __DIR__,
            'DOiTWiFi-INV-v1',
        ];
        return hash('sha256', implode('|', $parts));
    }
}

if (!function_exists('invoiceEncodePayload')) {
    function invoiceEncodePayload(array $data): array
    {
        $json = (string) json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $b64  = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
        $sig  = hash_hmac('sha256', $b64, invoiceSigningSecret());
        return ['d' => $b64, 'sig' => substr($sig, 0, 32)];
    }
}

if (!function_exists('invoiceDecodePayload')) {
    function invoiceDecodePayload(string $d, string $sig): ?array
    {
        if ($d === '' || $sig === '') {
            return null;
        }
        $expected = substr(hash_hmac('sha256', $d, invoiceSigningSecret()), 0, 32);
        if (!hash_equals($expected, $sig)) {
            return null;
        }
        $pad = str_repeat('=', (4 - strlen($d) % 4) % 4);
        $raw = base64_decode(strtr($d, '-_', '+/') . $pad, true);
        if ($raw === false) {
            return null;
        }
        $arr = json_decode($raw, true);
        return is_array($arr) ? $arr : null;
    }
}

if (!function_exists('invoiceResolveTags')) {
    /**
     * Ganti placeholder tag {nama}, {id}, {nominal}, {tempo}, {periode}, {brand}, {loket}, {dns}
     */
    function invoiceResolveTags(string $text, array $vars): string
    {
        $replace = [];
        foreach ($vars as $k => $v) {
            $replace['{' . $k . '}'] = (string) $v;
        }
        return strtr($text, $replace);
    }
}

/* Jika di-include hanya untuk library helper (mis. dari _helpers.php / shop/logic.php), berhenti di sini. */
if (defined('INVOICE_LIB_ONLY')) {
    return;
}

error_reporting(E_ALL);
ini_set('display_errors', '0');
date_default_timezone_set('Asia/Jakarta');

require_once __DIR__ . '/../../../includes/helpers.php';
require_once __DIR__ . '/../../../includes/connect.php';

session_ensure();

function invEsc(mixed $v): string
{
    return htmlspecialchars((string) ($v ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function invFmtRp(int $amount): string
{
    return 'Rp ' . number_format($amount, 0, ',', '.');
}

function invCleanPhone(string $phone): string
{
    $digits = preg_replace('/\D+/', '', $phone) ?? '';
    if (strlen($digits) < 8) {
        return '';
    }
    if (str_starts_with($digits, '0')) {
        return '62' . substr($digits, 1);
    }
    if (!str_starts_with($digits, '62')) {
        return '62' . $digits;
    }
    return $digits;
}

function invSplitBrand(string $raw): array
{
    $raw = trim($raw);
    if ($raw === '') {
        return ['DOiT', 'WiFi'];
    }
    if (str_contains($raw, '@')) {
        [$a, $b] = array_map('trim', explode('@', $raw, 2));
        return [$a !== '' ? $a : 'DOiT', $b];
    }
    if (str_contains($raw, ' ')) {
        [$a, $b] = array_map('trim', explode(' ', $raw, 2));
        return [$a !== '' ? $a : $raw, $b !== '' ? (' ' . $b) : ''];
    }
    if (str_contains($raw, '.')) {
        [$a, $b] = array_map('trim', explode('.', $raw, 2));
        return [$a !== '' ? $a : $raw, $b !== '' ? ('.' . $b) : ''];
    }
    if (strlen($raw) > 3) {
        return [substr($raw, 0, 3), substr($raw, 3)];
    }
    return [$raw, ''];
}

$isAdmin = (($_SESSION['role'] ?? '') === 'admin');
$isEmbed = (($_GET['embed'] ?? '0') === '1');

if (empty($_SESSION['inv_tpl_csrf'])) {
    $_SESSION['inv_tpl_csrf'] = bin2hex(random_bytes(24));
}
$tplCsrf = (string) $_SESSION['inv_tpl_csrf'];

$tplFlashOk  = '';
$tplFlashErr = '';

/* ---------- PROSES SIMPAN / RESET TEMA & TAG (KHUSUS ADMIN) ---------- */
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $isAdmin) {
    $postAct  = trim((string) ($_POST['action'] ?? ''));
    $postCsrf = (string) ($_POST['csrf'] ?? '');
    if (!hash_equals($tplCsrf, $postCsrf)) {
        $tplFlashErr = 'Token keamanan tidak valid. Muat ulang halaman lalu coba lagi.';
    } elseif ($postAct === 'save_invoice_settings') {
        try {
            invoiceSaveTemplateSettings($_POST);
            $tplFlashOk = 'Tema & tag Invoice, Kwitansi & Voucher berhasil disimpan dan langsung aktif di seluruh sistem.';
        } catch (Throwable $e) {
            error_log('save_invoice_settings: ' . $e->getMessage());
            $tplFlashErr = 'Gagal menyimpan pengaturan: ' . $e->getMessage();
        }
    } elseif ($postAct === 'reset_invoice_settings') {
        try {
            invoiceSaveTemplateSettings(invoiceDefaultSettings());
            $tplFlashOk = 'Tema & tag Invoice, Kwitansi & Voucher berhasil dikembalikan ke default.';
        } catch (Throwable $e) {
            $tplFlashErr = 'Gagal mereset pengaturan: ' . $e->getMessage();
        }
    }
}

$tpl     = invoiceLoadTemplateSettings();
$presets = invoiceThemePresets();
$theme   = $presets[$tpl['inv_theme']] ?? $presets['navy'];
$vcTheme = $presets[$tpl['vc_theme']] ?? $presets['navy'];

// Izinkan override preview tema/status sementara via query khusus Admin Studio
$studioMode = $isAdmin && (($_GET['settings'] ?? '0') === '1' || ($_POST['return_studio'] ?? '0') === '1');
$previewPaidParam = isset($_GET['preview_paid']) ? (($_GET['preview_paid'] === '1')) : true;
$initialPreviewMode = trim((string) ($_POST['preview_mode'] ?? $_GET['tab'] ?? ''));
if (!in_array($initialPreviewMode, ['paid', 'unpaid', 'voucher'], true)) {
    $initialPreviewMode = $previewPaidParam ? 'paid' : 'unpaid';
}

/* ---------- VALIDASI AKSES & AMBIL DATA INVOICE / KWITANSI ---------- */
$dParam   = trim((string) ($_GET['d'] ?? ''));
$sigParam = trim((string) ($_GET['sig'] ?? ''));

$inv = null;
if ($dParam !== '' && $sigParam !== '') {
    $inv = invoiceDecodePayload($dParam, $sigParam);
}

// Fallback admin preview via query langsung atau Studio Mode (contoh sampel)
if ($inv === null && $isAdmin) {
    if (isset($_GET['name'])) {
        $isPaidQ = (($_GET['paid'] ?? '0') === '1');
        $pfxQ    = $isPaidQ ? $tpl['inv_prefix_paid'] : $tpl['inv_prefix_unpaid'];
        $inv     = [
            'no'     => trim((string) ($_GET['no'] ?? ($pfxQ . '-' . date('Ym') . '-' . strtoupper(substr(md5((string) $_GET['name']), 0, 5))))),
            'name'   => trim((string) ($_GET['name'] ?? 'Pelanggan')),
            'host'   => trim((string) ($_GET['host'] ?? '-')),
            'phone'  => trim((string) ($_GET['phone'] ?? '')),
            'due'    => trim((string) ($_GET['due'] ?? date('Y-m-d'))),
            'amount' => max(0, (int) ($_GET['amount'] ?? 0)),
            'paid'   => $isPaidQ,
            'status' => trim((string) ($_GET['st'] ?? ($isPaidQ ? 'l' : 'b'))),
            'seller' => trim((string) ($_GET['seller'] ?? '')),
            'period' => trim((string) ($_GET['period'] ?? '')),
            'issued' => date('Y-m-d H:i'),
        ];
    } elseif ($studioMode) {
        $pfxS = $previewPaidParam ? $tpl['inv_prefix_paid'] : $tpl['inv_prefix_unpaid'];
        $inv  = [
            'no'     => $pfxS . '-' . date('Ymd') . '-0015',
            'name'   => 'Budi Santoso',
            'host'   => '10.17.18.15',
            'phone'  => '081234567890',
            'due'    => date('Y-m-d', strtotime('+30 days')),
            'amount' => 150000,
            'paid'   => $previewPaidParam,
            'status' => $previewPaidParam ? 'l' : 'b',
            'seller' => (string) ($_SESSION['username'] ?? 'admin'),
            'period' => '',
            'issued' => date('Y-m-d H:i'),
        ];
    }

    if ($inv !== null) {
        $signed   = invoiceEncodePayload($inv);
        $dParam   = $signed['d'];
        $sigParam = $signed['sig'];
    }
}

if ($inv === null) {
    http_response_code($isAdmin ? 400 : 403);
    exit('Tautan invoice/kwitansi tidak valid atau kedaluwarsa.');
}

/* ---------- RESOLUSI BRAND, MT_DNS, DAN TAG ---------- */
$rawBrandSrc = $tpl['inv_brand_name'] !== ''
    ? $tpl['inv_brand_name']
    : (defined('HOTSPOT_DNS') && trim((string) HOTSPOT_DNS) !== '' ? trim((string) HOTSPOT_DNS) : 'DOiT@WiFi');
[$brandDn, $brandNs] = invSplitBrand($rawBrandSrc);
$brandName = trim($brandDn . $brandNs);

$mtDnsRaw  = defined('MT_DNS') ? trim((string) MT_DNS) : '';
$mtDnsHost = rtrim(trim((string) (preg_replace('#^https?://#i', '', $mtDnsRaw) ?? $mtDnsRaw)), '/');
if ($mtDnsHost === '') {
    $mtDnsHost = 'hotspot.local';
}
$mtDnsUrl = 'http://' . $mtDnsHost;

$brandTagline = $tpl['inv_tagline'];
$brandMeta    = $tpl['inv_meta'];
$brandAddress = $tpl['inv_address'];

$isPaid      = !empty($inv['paid']);
$pfxDefault  = $isPaid ? $tpl['inv_prefix_paid'] : $tpl['inv_prefix_unpaid'];
$invNo       = trim((string) ($inv['no'] ?? ($pfxDefault . '-' . date('Ymd'))));
$clientName  = trim((string) ($inv['name'] ?? 'Pelanggan'));
$clientHost  = trim((string) ($inv['host'] ?? '-')) ?: '-';
$clientPhone = trim((string) ($inv['phone'] ?? ''));
$dueDate     = trim((string) ($inv['due'] ?? '-')) ?: '-';
$amount      = max(0, (int) ($inv['amount'] ?? 0));
$sellerLoket = trim((string) ($inv['seller'] ?? ''));
$period      = trim((string) ($inv['period'] ?? ''));
if ($period === '') {
    $monthsId = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];
    $period = ($monthsId[(int) date('n')] ?? date('F')) . ' ' . date('Y');
}
$issuedAt   = trim((string) ($inv['issued'] ?? date('Y-m-d H:i')));
$docTitle   = $isPaid ? $tpl['inv_title_paid'] : $tpl['inv_title_unpaid'];
$statusText = $isPaid ? $tpl['inv_tag_paid'] : $tpl['inv_tag_unpaid'];
$billToLbl  = $isPaid ? $tpl['inv_billto_paid'] : $tpl['inv_billto_unpaid'];
$stampTitle = $isPaid ? $tpl['inv_stamp_paid'] : $tpl['inv_stamp_unpaid'];
$itemDesc   = $tpl['inv_item_desc'];
$footerText = $tpl['inv_footer_text'];
$showDns    = ($tpl['inv_show_dns'] === '1');

$tagVars = [
    'nama'    => $clientName,
    'id'      => $clientHost,
    'nominal' => invFmtRp($amount),
    'tempo'   => $dueDate,
    'periode' => $period,
    'brand'   => $brandName,
    'loket'   => $sellerLoket !== '' ? $sellerLoket : 'Admin',
    'dns'     => $mtDnsUrl,
];

$rawNote   = $isPaid ? $tpl['inv_note_paid'] : $tpl['inv_note_unpaid'];
$noteText  = invoiceResolveTags($rawNote, $tagVars);
$noteLines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\r|\n/', $noteText) ?: []), static fn(string $l): bool => $l !== ''));
$footResolved = invoiceResolveTags($footerText, $tagVars);

$safeFileBase = preg_replace('/[^A-Za-z0-9\-_]+/', '_', ($isPaid ? ($tpl['inv_prefix_paid'] . '-') : ($tpl['inv_prefix_unpaid'] . '-')) . $clientName . '-' . date('Ym')) ?? 'Invoice';
$pdfFilename  = trim($safeFileBase, '_') . '.pdf';

/* ==========================================================================
 * PURE PHP NATIVE PDF 1.4 GENERATOR (MENGIKUTI TEMA & TAG AKTIF)
 * ========================================================================== */
function pdfAscii(string $text): string
{
    $clean = preg_replace('/[^\x20-\x7E]/', ' ', $text) ?? '';
    return str_replace(['\\', '(', ')'], ['\\\\', '\\(', '\\)'], $clean);
}

function pdfTextWidth(string $text, float $fontSize, bool $bold = false): float
{
    $narrow = 'ilI1.,:;|!()[]\' ';
    $wide   = 'MWGOQ@#%&';
    $units  = 0.0;
    $len    = strlen($text);
    for ($i = 0; $i < $len; $i++) {
        $ch = $text[$i];
        if (str_contains($narrow, $ch)) {
            $units += 0.28;
        } elseif (str_contains($wide, $ch)) {
            $units += 0.78;
        } elseif ($ch >= 'A' && $ch <= 'Z') {
            $units += 0.64;
        } else {
            $units += 0.53;
        }
    }
    return $units * $fontSize * ($bold ? 1.05 : 1.0);
}

function pdfTextCmd(float $x, float $y, string $text, float $size = 10.0, bool $bold = false, string $rgb = '0.06 0.09 0.16', string $align = 'left'): string
{
    $font = $bold ? '/F2' : '/F1';
    if ($align === 'right') {
        $x -= pdfTextWidth($text, $size, $bold);
    } elseif ($align === 'center') {
        $x -= pdfTextWidth($text, $size, $bold) / 2.0;
    }
    return sprintf(
        "BT %s %.2f Tf %s rg %.2f %.2f Td (%s) Tj ET\n",
        $font,
        $size,
        $rgb,
        $x,
        $y,
        pdfAscii($text)
    );
}

function pdfRectCmd(float $x, float $y, float $w, float $h, string $fillRgb = '', string $strokeRgb = '', float $lineW = 0.75): string
{
    $out = '';
    if ($fillRgb !== '') {
        $out .= sprintf("%s rg %.2f %.2f %.2f %.2f re f\n", $fillRgb, $x, $y, $w, $h);
    }
    if ($strokeRgb !== '') {
        $out .= sprintf("%.2f w %s RG %.2f %.2f %.2f %.2f re S\n", $lineW, $strokeRgb, $x, $y, $w, $h);
    }
    return $out;
}

function pdfLineCmd(float $x1, float $y1, float $x2, float $y2, string $strokeRgb = '0.85 0.88 0.92', float $lineW = 0.75): string
{
    return sprintf("%.2f w %s RG %.2f %.2f m %.2f %.2f l S\n", $lineW, $strokeRgb, $x1, $y1, $x2, $y2);
}

function buildInvoicePdf(array $d): string
{
    $pageW = 595.28;
    $pageH = 841.89;
    $mL    = 44.0;
    $mR    = $pageW - 44.0;
    $cW    = $mR - $mL;

    $isPaid     = (bool) $d['is_paid'];
    $thm        = $d['theme'];
    $hdFill     = (string) ($thm['pdf_hd'] ?? '0.06 0.11 0.22');
    $hdLight    = !empty($thm['pdf_hd_light']);
    $accentFill = $isPaid ? (string) ($thm['pdf_paid'] ?? '0.09 0.64 0.29') : (string) ($thm['pdf_unpaid'] ?? '0.88 0.11 0.28');
    $accentSoft = $isPaid ? '0.92 0.99 0.94' : '1.00 0.94 0.95';
    $tblFill    = (string) ($thm['pdf_tbl'] ?? '0.06 0.11 0.22');
    $softBox    = '0.96 0.97 0.99';
    $borderCol  = '0.86 0.89 0.93';
    $textDark   = '0.06 0.09 0.16';
    $textMuted  = '0.39 0.45 0.55';
    $white      = '1 1 1';
    $hdTitleCol = $hdLight ? $textDark : $white;
    $hdSubCol   = $hdLight ? $textMuted : '0.80 0.86 0.95';
    $hdMetaCol  = $hdLight ? $textMuted : '0.68 0.76 0.88';
    $brandRed   = $hdLight ? '0.15 0.39 0.92' : '0.94 0.27 0.27';

    $s = '';

    // 1. HEADER BANNER
    $s .= pdfRectCmd(0, 720, $pageW, 122, $hdFill);
    $s .= pdfRectCmd(0, 715, $pageW, 5, $accentFill);

    $dnTxt = (string) ($d['brand_dn'] ?? 'DOiT');
    $nsTxt = (string) ($d['brand_ns'] ?? 'WiFi');
    $s .= pdfTextCmd($mL, 796, $dnTxt, 22, true, $brandRed);
    if ($nsTxt !== '') {
        $dnWidth = pdfTextWidth($dnTxt, 22, true);
        $s .= pdfTextCmd($mL + $dnWidth, 796, $nsTxt, 22, true, $hdTitleCol);
    }
    $s .= pdfTextCmd($mL, 774, $d['tagline'], 9.8, false, $hdSubCol);
    $subLine2 = $d['address'] !== '' ? $d['address'] : $d['meta'];
    if ($subLine2 !== '') {
        $s .= pdfTextCmd($mL, 757, $subLine2, 8.6, false, $hdMetaCol);
    }
    if (!empty($d['show_dns']) && $d['mt_dns_url'] !== '') {
        $s .= pdfTextCmd($mL, 742, 'Login Hotspot: ' . $d['mt_dns_url'], 8.3, false, $hdMetaCol);
    }

    // Judul Dokumen + Status Badge di kanan header
    $s .= pdfTextCmd($mR, 798, $d['doc_title'], 15.5, true, $hdTitleCol, 'right');
    $s .= pdfTextCmd($mR, 779, 'No: ' . $d['inv_no'], 9.5, false, $hdSubCol, 'right');

    $badgeW = 138.0;
    $badgeH = 22.0;
    $badgeX = $mR - $badgeW;
    $badgeY = 744.0;
    $s .= pdfRectCmd($badgeX, $badgeY, $badgeW, $badgeH, $accentFill);
    $s .= pdfTextCmd($badgeX + $badgeW / 2, $badgeY + 7.5, $d['status_text'], 9.2, true, $white, 'center');

    // 2. KARTU INFO PELANGGAN & DETAIL TAGIHAN
    $colGap = 14.0;
    $halfW  = ($cW - $colGap) / 2.0;
    $boxY   = 586.0;
    $boxH   = 108.0;

    $s .= pdfRectCmd($mL, $boxY, $halfW, $boxH, $softBox, $borderCol, 0.8);
    $s .= pdfTextCmd($mL + 14, $boxY + 88, strtoupper($d['billto_lbl']), 8, true, $textMuted);
    $s .= pdfTextCmd($mL + 14, $boxY + 68, $d['client_name'], 13, true, $textDark);
    $s .= pdfTextCmd($mL + 14, $boxY + 50, 'IP / Target : ' . $d['client_host'], 9.3, false, $textMuted);
    $s .= pdfTextCmd($mL + 14, $boxY + 34, 'WhatsApp    : ' . ($d['client_phone'] !== '' ? $d['client_phone'] : '-'), 9.3, false, $textMuted);
    $s .= pdfTextCmd($mL + 14, $boxY + 18, 'Kategori    : Pelanggan Bulanan', 9.3, false, $textMuted);

    $rx = $mL + $halfW + $colGap;
    $s .= pdfRectCmd($rx, $boxY, $halfW, $boxH, $softBox, $borderCol, 0.8);
    $s .= pdfTextCmd($rx + 14, $boxY + 88, $isPaid ? 'INFORMASI PEMBAYARAN' : 'INFORMASI TAGIHAN', 8, true, $textMuted);
    $s .= pdfTextCmd($rx + 14, $boxY + 68, 'Periode', 9.3, false, $textMuted);
    $s .= pdfTextCmd($rx + $halfW - 14, $boxY + 68, $d['period'], 9.3, true, $textDark, 'right');

    $s .= pdfTextCmd($rx + 14, $boxY + 50, $isPaid ? 'Jatuh Tempo Baru' : 'Jatuh Tempo', 9.3, false, $textMuted);
    $s .= pdfTextCmd($rx + $halfW - 14, $boxY + 50, $d['due_date'], 9.3, true, $textDark, 'right');

    $s .= pdfTextCmd($rx + 14, $boxY + 32, $d['seller'] !== '' ? 'Loket / Kasir' : 'Tanggal Cetak', 9.3, false, $textMuted);
    $s .= pdfTextCmd($rx + $halfW - 14, $boxY + 32, $d['seller'] !== '' ? $d['seller'] : $d['issued_at'], 9.3, false, $textDark, 'right');

    $s .= pdfTextCmd($rx + 14, $boxY + 14, 'Status', 9.3, false, $textMuted);
    $s .= pdfTextCmd($rx + $halfW - 14, $boxY + 14, $d['status_text'], 9.2, true, $accentFill, 'right');

    // 3. TABEL RINCIAN ITEM
    $tblTop = 562.0;
    $s .= pdfRectCmd($mL, $tblTop - 26, $cW, 26, $tblFill);
    $s .= pdfTextCmd($mL + 14, $tblTop - 16.5, 'DESKRIPSI LAYANAN', 8.5, true, $white);
    $s .= pdfTextCmd($mL + 275, $tblTop - 16.5, 'PERIODE', 8.5, true, $white);
    $s .= pdfTextCmd($mL + 375, $tblTop - 16.5, 'STATUS', 8.5, true, $white);
    $s .= pdfTextCmd($mR - 14, $tblTop - 16.5, 'NOMINAL', 8.5, true, $white, 'right');

    $rowY = $tblTop - 76;
    $s .= pdfRectCmd($mL, $rowY, $cW, 50, '1 1 1', $borderCol, 0.8);
    $s .= pdfTextCmd($mL + 14, $rowY + 30, $d['item_desc'], 10.5, true, $textDark);
    $s .= pdfTextCmd($mL + 14, $rowY + 14, 'Akun: ' . $d['client_name'] . ' (' . $d['client_host'] . ')', 8.8, false, $textMuted);
    $s .= pdfTextCmd($mL + 275, $rowY + 22, $d['period'], 9.5, false, $textDark);
    $s .= pdfTextCmd($mL + 375, $rowY + 22, $isPaid ? 'Lunas' : 'Belum Bayar', 9.5, true, $accentFill);
    $s .= pdfTextCmd($mR - 14, $rowY + 22, $d['amount_fmt'], 10.5, true, $textDark, 'right');

    // 4. RINGKASAN TOTAL + STEMPEL STATUS
    $sumBoxW = 240.0;
    $sumBoxX = $mR - $sumBoxW;
    $sumBoxY = 382.0;

    $s .= pdfRectCmd($mL, $sumBoxY + 10, 225, 74, $accentSoft, $accentFill, 1.4);
    $s .= pdfTextCmd($mL + 112.5, $sumBoxY + 56, $d['stamp_title'], 11.2, true, $accentFill, 'center');
    $s .= pdfTextCmd(
        $mL + 112.5,
        $sumBoxY + 38,
        $isPaid ? 'Terima kasih, pembayaran telah diterima.' : 'Mohon selesaikan sebelum jatuh tempo.',
        8.5,
        false,
        $textMuted,
        'center'
    );
    $s .= pdfTextCmd(
        $mL + 112.5,
        $sumBoxY + 22,
        $isPaid ? 'Dokumen sah sebagai bukti pembayaran.' : 'Jatuh Tempo: ' . $d['due_date'],
        8.5,
        true,
        $textDark,
        'center'
    );

    $s .= pdfRectCmd($sumBoxX, $sumBoxY + 52, $sumBoxW, 32, $softBox, $borderCol, 0.8);
    $s .= pdfTextCmd($sumBoxX + 14, $sumBoxY + 64, 'Subtotal', 9.5, false, $textMuted);
    $s .= pdfTextCmd($sumBoxX + $sumBoxW - 14, $sumBoxY + 64, $d['amount_fmt'], 9.5, true, $textDark, 'right');

    $s .= pdfRectCmd($sumBoxX, $sumBoxY + 10, $sumBoxW, 42, $accentFill);
    $s .= pdfTextCmd($sumBoxX + 14, $sumBoxY + 27, $isPaid ? 'TOTAL DIBAYAR' : 'TOTAL TAGIHAN', 9.5, true, $white);
    $s .= pdfTextCmd($sumBoxX + $sumBoxW - 14, $sumBoxY + 25, $d['amount_fmt'], 13.5, true, $white, 'right');

    // 5. CATATAN & FOOTER
    $noteLinesArr = $d['note_lines'] ?? [];
    $noteH = max(56.0, 26.0 + count($noteLinesArr) * 14.0);
    $noteY = 362.0 - $noteH;
    $s .= pdfRectCmd($mL, $noteY, $cW, $noteH, $softBox, $borderCol, 0.8);
    $s .= pdfTextCmd($mL + 14, $noteY + $noteH - 17, 'CATATAN:', 8.5, true, $textDark);
    $ny = $noteY + $noteH - 32;
    foreach (array_slice($noteLinesArr, 0, 5) as $nl) {
        $s .= pdfTextCmd($mL + 14, $ny, '- ' . substr($nl, 0, 102), 8.4, false, $textMuted);
        $ny -= 13.5;
    }

    $s .= pdfLineCmd($mL, 74, $mR, 74, $borderCol, 0.8);
    $footLeft = $d['brand'] . ($d['footer_text'] !== '' ? (' - ' . $d['footer_text']) : ' - Sistem Billing Otomatis');
    $s .= pdfTextCmd($mL, 56, substr($footLeft, 0, 72), 8.5, true, $textMuted);
    $s .= pdfTextCmd($mR, 56, 'Dicetak ' . $d['issued_at'] . ' WIB', 8.5, false, $textMuted, 'right');

    $objects = [];
    $objects[1] = "<< /Type /Catalog /Pages 2 0 R >>";
    $objects[2] = "<< /Type /Pages /Kids [3 0 R] /Count 1 >>";
    $objects[3] = sprintf(
        "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 %.2f %.2f] /Resources << /Font << /F1 4 0 R /F2 5 0 R >> >> /Contents 6 0 R >>",
        $pageW,
        $pageH
    );
    $objects[4] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica /Encoding /WinAnsiEncoding >>";
    $objects[5] = "<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica-Bold /Encoding /WinAnsiEncoding >>";
    $objects[6] = "<< /Length " . strlen($s) . " >>\nstream\n" . $s . "endstream";

    $pdf = "%PDF-1.4\n%\xE2\xE3\xCF\xD3\n";
    $offsets = [0 => 0];
    foreach ($objects as $id => $body) {
        $offsets[$id] = strlen($pdf);
        $pdf .= $id . " 0 obj\n" . $body . "\nendobj\n";
    }

    $xrefOffset = strlen($pdf);
    $count      = count($objects) + 1;
    $pdf .= "xref\n0 {$count}\n";
    $pdf .= "0000000000 65535 f \n";
    for ($i = 1; $i <= count($objects); $i++) {
        $pdf .= sprintf("%010d 00000 n \n", $offsets[$i]);
    }
    $pdf .= "trailer\n<< /Size {$count} /Root 1 0 R >>\nstartxref\n{$xrefOffset}\n%%EOF";

    return $pdf;
}

$pdfData = [
    'theme'        => $theme,
    'brand'        => $brandName,
    'brand_dn'     => $brandDn,
    'brand_ns'     => $brandNs,
    'tagline'      => $brandTagline,
    'meta'         => $brandMeta,
    'address'      => $brandAddress,
    'mt_dns_url'   => $mtDnsUrl,
    'show_dns'     => $showDns,
    'doc_title'    => $docTitle,
    'inv_no'       => $invNo,
    'status_text'  => $statusText,
    'billto_lbl'   => $billToLbl,
    'item_desc'    => $itemDesc,
    'stamp_title'  => $stampTitle,
    'note_lines'   => $noteLines,
    'footer_text'  => $footResolved,
    'client_name'  => $clientName,
    'client_host'  => $clientHost,
    'client_phone' => $clientPhone,
    'period'       => $period,
    'due_date'     => $dueDate,
    'seller'       => $sellerLoket,
    'issued_at'    => $issuedAt,
    'amount_fmt'   => invFmtRp($amount),
    'is_paid'      => $isPaid,
];

/* ---------- OUTPUT PDF LANGSUNG JIKA ?mode=pdf ---------- */
if (strtolower((string) ($_GET['mode'] ?? '')) === 'pdf') {
    $pdfBinary   = buildInvoicePdf($pdfData);
    $disposition = (($_GET['dl'] ?? '0') === '1') ? 'attachment' : 'inline';

    if (ob_get_level() > 0) {
        ob_end_clean();
    }
    header('Content-Type: application/pdf');
    header('Content-Disposition: ' . $disposition . '; filename="' . $pdfFilename . '"');
    header('Content-Length: ' . strlen($pdfBinary));
    header('Cache-Control: private, max-age=0, must-revalidate');
    echo $pdfBinary;
    exit;
}

/* ---------- TAUTAN & PESAN WA ---------- */
$scheme     = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
$hostHeader = $_SERVER['HTTP_HOST'] ?? 'localhost';
$scriptPath = defined('URL_INVOICE') ? URL_INVOICE : (strtok((string) ($_SERVER['REQUEST_URI'] ?? ''), '?') ?: (BASE_URL . '/invoice'));
$baseQuery  = 'd=' . rawurlencode($dParam) . '&sig=' . rawurlencode($sigParam);
$pdfViewUrl = $scriptPath . '?' . $baseQuery . '&mode=pdf';
$pdfDlUrl   = $scriptPath . '?' . $baseQuery . '&mode=pdf&dl=1';
$fullPdfUrl = $scheme . '://' . $hostHeader . $pdfViewUrl;
$studioUrl  = $scriptPath . '?settings=1';

if (!function_exists('billingIpSuffix')) {
    $bsFile = __DIR__ . '/../../../../db/billing_settings.php';
    if (is_file($bsFile)) {
        require_once $bsFile;
    }
}
$clientId = function_exists('billingIpSuffix') ? billingIpSuffix($clientHost) : '';
if ($clientId === '' && !empty($inv['client_id'])) {
    $clientId = trim((string) $inv['client_id']);
}

$waDigits = invCleanPhone($clientPhone);
$waMsg    = "*{$docTitle} - {$brandName}*\n"
    . "No: {$invNo}\n"
    . "Pelanggan: {$clientName}\n"
    . ($clientId !== '' ? "ID: {$clientId}\n" : '')
    . "Periode: {$period}\n"
    . ($isPaid ? "Jatuh Tempo Baru: {$dueDate}\n" : "Jatuh Tempo: {$dueDate}\n")
    . "Nominal: " . invFmtRp($amount) . "\n"
    . "Status: {$statusText}\n"
    . ($sellerLoket !== '' ? "Loket: {$sellerLoket}\n" : '')
    . ($showDns ? "Login Hotspot: {$mtDnsUrl}\n" : '')
    . "\n" . ($footResolved !== '' ? $footResolved : ($isPaid ? 'Terima kasih atas pembayaran Anda.' : 'Mohon selesaikan pembayaran sebelum jatuh tempo.'))
    . "\n\nCek Tagihan https://info.kwhotspot.online/Tagihan"
    . ($clientId !== '' ? " Dengan ID={$clientId}" : '')
    . "\n\nUnduh PDF:\n{$fullPdfUrl}";

$activeAccent = $isPaid ? $theme['paid_color'] : $theme['unpaid_color'];
$activeGrad   = $isPaid ? $theme['paid_grad']  : $theme['unpaid_grad'];
$activeSoft   = $isPaid ? $theme['paid_soft']  : $theme['unpaid_soft'];
?>
<!DOCTYPE html>
<html lang="id">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?= invEsc($studioMode ? 'Pengaturan Tema & Tag Invoice/Kwitansi' : ($docTitle . ' - ' . $clientName)) ?></title>
    <style>
        * { box-sizing: border-box; }
        :root {
            --hd-bg: <?= $theme['hd_bg'] ?>;
            --hd-text: <?= $theme['hd_text'] ?>;
            --hd-sub: <?= $theme['hd_sub'] ?>;
            --hd-meta: <?= $theme['hd_meta'] ?>;
            --brand-accent: <?= $theme['brand_accent'] ?>;
            --accent: <?= $activeAccent ?>;
            --accent-grad: <?= $activeGrad ?>;
            --accent-soft: <?= $activeSoft ?>;
            --tbl-bg: <?= $theme['tbl_bg'] ?>;
            --tbl-text: <?= $theme['tbl_text'] ?>;
        }
        body {
            margin: 0;
            background: <?= $isEmbed ? '#f1f5f9' : '#eef2f6' ?>;
            color: #0f172a;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif;
            padding: <?= $isEmbed ? '10px 10px 18px' : '20px 14px 40px' ?>;
        }
        .page-wrap { max-width: <?= $studioMode ? '1320px' : '790px' ?>; margin: 0 auto; }

        .action-bar {
            margin: 0 auto 14px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
        }
        .btn-group { display: flex; gap: 7px; flex-wrap: wrap; }
        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            gap: 5px;
            padding: 8px 13px;
            border-radius: 10px;
            border: 1px solid #cbd5e1;
            background: #ffffff;
            color: #0f172a;
            font-size: .82rem;
            font-weight: 700;
            text-decoration: none;
            cursor: pointer;
            transition: all .15s;
        }
        .btn:hover { filter: brightness(.96); }
        .btn-pdf     { background: linear-gradient(135deg, #2563eb, #0ea5e9); border: 0; color: #fff; }
        .btn-thermal { background: #0f172a; border: 0; color: #fff; }
        .btn-wa      { background: linear-gradient(135deg, #16a34a, #22c55e); border: 0; color: #fff; }
        .btn-studio  { background: linear-gradient(135deg, #7c3aed, #6366f1); border: 0; color: #fff; }
        .btn-danger  { background: #fff1f2; border: 1px solid #fecdd3; color: #be123c; }

        .flash {
            padding: 11px 14px;
            border-radius: 12px;
            font-size: .84rem;
            font-weight: 700;
            margin-bottom: 14px;
        }
        .flash.ok  { background: #dcfce7; color: #166534; border: 1px solid #86efac; }
        .flash.err { background: #fee2e2; color: #991b1b; border: 1px solid #fca5a5; }

        /* STUDIO SPLIT GRID (FORM TEMA & TAG + LIVE PREVIEW) */
        .studio-grid {
            display: grid;
            grid-template-columns: 440px minmax(0, 1fr);
            gap: 18px;
            align-items: start;
        }
        .studio-preview-col {
            position: sticky;
            top: 16px;
        }
        @media (max-width: 1020px) {
            .studio-grid { grid-template-columns: 1fr; }
            .studio-preview-col { position: static; order: -1; }
        }

        .studio-panel {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 16px;
            padding: 18px;
            box-shadow: 0 12px 30px -14px rgba(15, 23, 42, .14);
        }
        .studio-panel h2 { margin: 0 0 4px; font-size: 1.05rem; font-weight: 800; }
        .studio-panel .sub { margin: 0 0 14px; font-size: .78rem; color: #64748b; }

        .theme-grid {
            display: grid;
            grid-template-columns: repeat(2, minmax(0, 1fr));
            gap: 8px;
            margin-bottom: 14px;
        }
        .theme-opt {
            position: relative;
            display: block;
            width: 100%;
            text-align: left;
            font-family: inherit;
            border: 2px solid #e2e8f0;
            border-radius: 12px;
            padding: 9px 10px;
            cursor: pointer;
            transition: all .15s;
            background: #f8fafc;
        }
        .theme-opt:hover { border-color: #93c5fd; background: #ffffff; }
        .theme-opt.active { border-color: #2563eb; background: #eff6ff; box-shadow: 0 4px 12px rgba(37, 99, 235, .15); }
        .studio-tabs {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 6px;
            background: #e2e8f0;
            padding: 4px;
            border-radius: 12px;
            margin-bottom: 14px;
        }
        .studio-tab {
            border: 0;
            background: transparent;
            color: #475569;
            padding: 8px 10px;
            border-radius: 9px;
            font-size: .8rem;
            font-weight: 800;
            cursor: pointer;
            transition: all .15s;
        }
        .studio-tab.active {
            background: #ffffff;
            color: #0f172a;
            box-shadow: 0 2px 6px rgba(15, 23, 42, .12);
        }
        .studio-pane { display: none; }
        .studio-pane.active { display: block; }
        .theme-swatches { display: flex; gap: 4px; margin-bottom: 5px; }
        .theme-dot { width: 18px; height: 10px; border-radius: 4px; border: 1px solid rgba(15,23,42,.15); }
        .theme-name { font-size: .78rem; font-weight: 800; color: #0f172a; display: block; }
        .theme-desc { font-size: .68rem; color: #64748b; display: block; }

        .f-sec {
            margin: 14px 0 8px;
            padding-top: 10px;
            border-top: 1px dashed #e2e8f0;
            font-size: .72rem;
            font-weight: 800;
            text-transform: uppercase;
            letter-spacing: .5px;
            color: #475569;
        }
        .f-row { display: grid; grid-template-columns: 1fr 1fr; gap: 9px; }
        @media (max-width: 520px) { .f-row { grid-template-columns: 1fr; } }
        .f-grp { margin-bottom: 9px; }
        .f-grp label { display: block; font-size: .74rem; font-weight: 700; color: #334155; margin-bottom: 4px; }
        .f-grp input[type="text"],
        .f-grp textarea {
            width: 100%;
            padding: 8px 10px;
            border: 1.5px solid #cbd5e1;
            border-radius: 9px;
            font-size: .82rem;
            font-family: inherit;
            color: #0f172a;
            background: #f8fafc;
            outline: none;
        }
        .f-grp input:focus, .f-grp textarea:focus { border-color: #2563eb; background: #ffffff; }
        .f-check { display: flex; align-items: center; gap: 8px; font-size: .8rem; font-weight: 700; color: #334155; cursor: pointer; margin: 6px 0 12px; }
        .tag-chips { display: flex; flex-wrap: wrap; gap: 4px; margin-bottom: 6px; }
        .tag-chip {
            border: 1px solid #cbd5e1;
            background: #f1f5f9;
            color: #334155;
            border-radius: 6px;
            padding: 2px 6px;
            font-size: .69rem;
            font-family: monospace;
            font-weight: 700;
            cursor: pointer;
        }
        .tag-chip:hover { border-color: #2563eb; color: #2563eb; background: #eff6ff; }

        .preview-toggle {
            display: flex;
            align-items: center;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
            margin-bottom: 12px;
        }
        .seg-wrap {
            display: inline-flex;
            background: #e2e8f0;
            padding: 3px;
            border-radius: 10px;
            gap: 3px;
        }
        .seg-btn {
            border: 0;
            background: transparent;
            color: #475569;
            padding: 6px 12px;
            border-radius: 8px;
            font-size: .78rem;
            font-weight: 800;
            cursor: pointer;
            text-decoration: none;
        }
        .seg-btn.active { background: #ffffff; color: #0f172a; box-shadow: 0 2px 6px rgba(15,23,42,.1); }

        /* LEMBAR DOKUMEN INVOICE / KWITANSI */
        .sheet {
            background: #ffffff;
            border-radius: <?= $isEmbed ? '14px' : '18px' ?>;
            overflow: hidden;
            box-shadow: 0 18px 42px -16px rgba(15, 23, 42, .18);
            border: 1px solid #e2e8f0;
        }
        .inv-hd {
            background: var(--hd-bg);
            color: var(--hd-text);
            padding: 24px 28px;
            display: flex;
            justify-content: space-between;
            align-items: flex-start;
            flex-wrap: wrap;
            gap: 16px;
            border-bottom: 5px solid var(--accent);
        }
        .brand { font-size: 1.5rem; font-weight: 900; letter-spacing: .3px; }
        .brand .b-dn { color: var(--brand-accent); }
        .brand .b-ns { color: var(--hd-text); }
        .brand-sub  { font-size: .82rem; color: var(--hd-sub); margin-top: 4px; }
        .brand-meta { font-size: .74rem; color: var(--hd-meta); margin-top: 3px; }
        .doc-right { text-align: right; }
        .doc-title { font-size: 1.15rem; font-weight: 800; letter-spacing: .5px; color: var(--hd-text); }
        .doc-no { font-size: .82rem; color: var(--hd-sub); font-family: monospace; margin-top: 3px; }
        .status-pill {
            display: inline-block;
            margin-top: 9px;
            padding: 5px 14px;
            border-radius: 999px;
            font-size: .76rem;
            font-weight: 800;
            letter-spacing: .5px;
            background: var(--accent);
            color: #ffffff;
        }

        .inv-body { padding: 24px 28px 26px; }
        .info-grid {
            display: grid;
            grid-template-columns: 1fr 1fr;
            gap: 14px;
            margin-bottom: 20px;
        }
        @media (max-width: 600px) {
            .info-grid { grid-template-columns: 1fr; }
            .doc-right { text-align: left; }
            .inv-hd, .inv-body { padding: 16px; }
        }
        .info-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 13px 15px;
        }
        .info-lbl { font-size: .69rem; font-weight: 800; color: #64748b; text-transform: uppercase; letter-spacing: .6px; margin-bottom: 7px; }
        .cust-name { font-size: 1.06rem; font-weight: 800; color: #0f172a; margin-bottom: 5px; }
        .kv { display: flex; justify-content: space-between; gap: 8px; font-size: .82rem; margin-top: 4px; }
        .kv span:first-child { color: #64748b; }
        .kv span:last-child { font-weight: 700; color: #0f172a; text-align: right; }

        .items-wrap { overflow-x: auto; margin-bottom: 20px; }
        table.items {
            width: 100%;
            border-collapse: collapse;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            overflow: hidden;
        }
        table.items th {
            background: var(--tbl-bg);
            color: var(--tbl-text);
            text-align: left;
            padding: 10px 13px;
            font-size: .72rem;
            text-transform: uppercase;
            letter-spacing: .5px;
        }
        table.items td {
            padding: 13px;
            font-size: .86rem;
            border-top: 1px solid #e2e8f0;
        }
        .num { text-align: right; font-weight: 800; font-variant-numeric: tabular-nums; white-space: nowrap; }

        .total-grid {
            display: grid;
            grid-template-columns: 1fr 260px;
            gap: 14px;
            align-items: stretch;
            margin-bottom: 18px;
        }
        @media (max-width: 600px) { .total-grid { grid-template-columns: 1fr; } }

        .stamp-box {
            border: 2px solid var(--accent);
            background: var(--accent-soft);
            border-radius: 12px;
            padding: 13px 15px;
            display: flex;
            flex-direction: column;
            justify-content: center;
            text-align: center;
        }
        .stamp-title { font-size: .96rem; font-weight: 900; color: var(--accent); letter-spacing: .4px; }
        .stamp-sub { font-size: .77rem; color: #475569; margin-top: 4px; }

        .sum-box { border-radius: 12px; overflow: hidden; border: 1px solid #e2e8f0; }
        .sum-row { display: flex; justify-content: space-between; padding: 9px 13px; background: #f8fafc; font-size: .83rem; }
        .sum-total {
            display: flex;
            justify-content: space-between;
            align-items: center;
            padding: 12px 13px;
            background: var(--accent-grad);
            color: #ffffff;
            font-weight: 800;
            font-size: .82rem;
        }
        .sum-total .big { font-size: 1.12rem; font-variant-numeric: tabular-nums; }

        .note-box {
            background: #f8fafc;
            border: 1px solid #e2e8f0;
            border-radius: 12px;
            padding: 12px 15px;
            font-size: .79rem;
            color: #475569;
            line-height: 1.6;
        }
        .inv-foot {
            margin-top: 16px;
            padding-top: 11px;
            border-top: 1px solid #e2e8f0;
            display: flex;
            justify-content: space-between;
            flex-wrap: wrap;
            gap: 8px;
            font-size: .75rem;
            color: #64748b;
        }

        .vc-preview-wrap {
            max-width: 390px;
            margin: 12px auto 0;
        }
        .vc-card {
            background: #ffffff;
            border: 1px solid #e2e8f0;
            border-radius: 18px;
            overflow: hidden;
            box-shadow: 0 18px 36px -14px rgba(15, 23, 42, .18);
        }
        .vc-hd {
            background: <?= $vcTheme['hd_bg'] ?>;
            color: <?= $vcTheme['hd_text'] ?>;
            padding: 16px 18px;
            display: flex;
            align-items: center;
            justify-content: space-between;
            gap: 10px;
            border-bottom: 4px solid <?= $vcTheme['vc_accent'] ?? $vcTheme['paid_color'] ?>;
        }
        .vc-brand { font-size: 1.15rem; font-weight: 900; letter-spacing: .2px; }
        .vc-brand .b-dn { color: <?= $vcTheme['brand_accent'] ?>; }
        .vc-brand .b-ns { color: <?= $vcTheme['hd_text'] ?>; }
        .vc-sub { font-size: .72rem; color: <?= $vcTheme['hd_sub'] ?>; margin-top: 2px; }
        .vc-body { padding: 18px 18px 16px; text-align: center; }
        .vc-code-lbl { font-size: .7rem; font-weight: 800; text-transform: uppercase; letter-spacing: .9px; color: #64748b; margin-bottom: 7px; }
        .vc-code-pill {
            padding: 13px 12px;
            border-radius: 12px;
            background: <?= $vcTheme['vc_soft'] ?? $vcTheme['paid_soft'] ?>;
            border: 2px dashed <?= $vcTheme['vc_accent'] ?? $vcTheme['paid_color'] ?>;
            color: <?= $vcTheme['vc_accent'] ?? $vcTheme['paid_color'] ?>;
            font-family: ui-monospace, SFMono-Regular, Menlo, Consolas, monospace;
            font-size: 1.65rem;
            font-weight: 900;
            letter-spacing: 3px;
        }
        .vc-meta {
            display: grid;
            grid-template-columns: repeat(2, 1fr);
            gap: 8px 10px;
            margin-top: 14px;
            padding-top: 12px;
            border-top: 1px dashed #cbd5e1;
            text-align: left;
            font-size: .78rem;
        }
        .vc-meta span { display: block; font-size: .64rem; color: #64748b; text-transform: uppercase; }
        .vc-meta strong { display: block; color: #0f172a; font-weight: 800; margin-top: 1px; }
        .vc-foot { margin-top: 12px; padding-top: 10px; border-top: 1px solid #f1f5f9; font-size: .74rem; color: #64748b; }

        .toast-bar {
            position: fixed;
            bottom: 18px;
            left: 50%;
            transform: translateX(-50%);
            background: #0f172a;
            color: #ffffff;
            padding: 10px 16px;
            border-radius: 10px;
            font-size: .82rem;
            font-weight: 700;
            box-shadow: 0 10px 26px rgba(0, 0, 0, .28);
            display: none;
            z-index: 9999;
        }

        .thermal-sheet { display: none; }

        @media print {
            body { background: #fff !important; padding: 0 !important; }
            .action-bar, .toast-bar, .studio-panel, .preview-toggle, .flash { display: none !important; }
            .studio-grid { display: block !important; }
            .sheet { box-shadow: none !important; border: 0 !important; border-radius: 0 !important; max-width: 100% !important; }

            body.print-thermal .sheet,
            body.print-thermal .vc-preview-wrap { display: none !important; }
            body.print-thermal .thermal-sheet {
                display: block !important;
                width: 54mm !important;
                padding: 2mm !important;
                margin: 0 !important;
                color: #000 !important;
                background: #fff !important;
                font-family: 'Courier New', Courier, monospace !important;
                font-size: 11px !important;
                line-height: 1.35 !important;
            }
            body.print-thermal .th-code { font-size: 20px; font-weight: 900; letter-spacing: 2px; margin: 4px 0; }
            body.print-thermal .th-lbl { font-size: 9.5px; margin-top: 2px; }
            body.print-thermal .th-center { text-align: center; }
            body.print-thermal .th-title { font-size: 14px; font-weight: 800; letter-spacing: .5px; }
            body.print-thermal .th-sub { font-size: 10px; }
            body.print-thermal .th-badge { font-size: 11px; font-weight: 800; margin-top: 3px; }
            body.print-thermal .th-hr { border-top: 1px dashed #000; margin: 5px 0; }
            body.print-thermal .th-kv { display: flex; justify-content: space-between; gap: 4px; font-size: 10.5px; }
            body.print-thermal .th-kv span:last-child { text-align: right; font-weight: 700; }
            body.print-thermal .th-total { font-size: 12px; font-weight: 800; }
            body.print-thermal .th-foot { font-size: 10px; margin-top: 4px; }
            body.print-thermal .th-url { font-size: 10.5px; font-weight: 800; word-break: break-all; margin-top: 2px; }
        }
    </style>
</head>
<body>

<div class="page-wrap">
    <?php if (!$studioMode): ?>
        <div class="action-bar">
            <?php if ($isAdmin && !$isEmbed): ?>
                <a class="btn" href="<?= invEsc(URL_INCOME_LIST) ?>">← Kembali</a>
            <?php else: ?>
                <span></span>
            <?php endif; ?>

            <div class="btn-group">
                <a class="btn btn-pdf" href="<?= invEsc($pdfDlUrl) ?>">📥 Download PDF</a>
                <button type="button" class="btn" onclick="printNormal()">🖨️ Cetak</button>
                <button type="button" class="btn btn-thermal" onclick="printThermal()">🧾 Thermal 58mm</button>
                <button type="button" class="btn btn-wa" onclick="shareWaPdf()">💬 Kirim WA</button>
                <?php if ($isAdmin && !$isEmbed): ?>
                    <a class="btn btn-studio" href="<?= invEsc($studioUrl) ?>">🎨 Tema &amp; Tag</a>
                <?php endif; ?>
            </div>
        </div>
    <?php else: ?>
        <div class="action-bar">
            <a class="btn" href="<?= invEsc(URL_INCOME_LIST) ?>">← Kembali ke Tagihan Bulanan</a>
            <div class="btn-group">
                <a class="btn btn-pdf" href="<?= invEsc($pdfDlUrl) ?>">📥 Test PDF</a>
                <button type="button" class="btn" onclick="printNormal()">🖨️ Test Cetak</button>
                <button type="button" class="btn btn-thermal" onclick="printThermal()">🧾 Test Thermal 58mm</button>
            </div>
        </div>
    <?php endif; ?>

    <?php if ($tplFlashOk !== ''): ?>
        <div class="flash ok">✅ <?= invEsc($tplFlashOk) ?></div>
    <?php endif; ?>
    <?php if ($tplFlashErr !== ''): ?>
        <div class="flash err">⚠️ <?= invEsc($tplFlashErr) ?></div>
    <?php endif; ?>

    <?php if ($studioMode): ?>
    <div class="studio-grid">
        <!-- FORM PILIH TEMA & EDIT TAG INVOICE / KWITANSI / VOUCHER -->
        <aside class="studio-panel">
            <h2>🎨 Tema &amp; Tag Invoice, Kwitansi &amp; Voucher</h2>
            <p class="sub">Satu pengaturan terpusat untuk Admin, App Seller, Portal Tagihan, PDF &amp; Struk Thermal.</p>

            <form method="post" id="tplForm">
                <input type="hidden" name="csrf" value="<?= invEsc($tplCsrf) ?>">
                <input type="hidden" name="action" value="save_invoice_settings">
                <input type="hidden" name="return_studio" value="1">
                <input type="hidden" name="preview_mode" id="f_preview_mode" value="<?= invEsc($initialPreviewMode) ?>">
                <input type="hidden" name="inv_theme" id="f_inv_theme" value="<?= invEsc($tpl['inv_theme']) ?>">
                <input type="hidden" name="vc_theme" id="f_vc_theme" value="<?= invEsc($tpl['vc_theme']) ?>">

                <div class="studio-tabs">
                    <button type="button" class="studio-tab <?= $initialPreviewMode !== 'voucher' ? 'active' : '' ?>" id="tabFormInv" onclick="setPreviewMode(previewIsPaid ? 'paid' : 'unpaid')">🧾 Invoice &amp; Kwitansi</button>
                    <button type="button" class="studio-tab <?= $initialPreviewMode === 'voucher' ? 'active' : '' ?>" id="tabFormVc" onclick="setPreviewMode('voucher')">🎫 Voucher Hotspot</button>
                </div>

                <!-- TAB 1: PENGATURAN INVOICE & KWITANSI -->
                <div class="studio-pane <?= $initialPreviewMode !== 'voucher' ? 'active' : '' ?>" id="paneFormInv">
                <div class="f-sec" style="margin-top:0;border-top:0;padding-top:0;">1. Pilih Tema Invoice &amp; Kwitansi</div>
                <div class="theme-grid">
                    <?php foreach ($presets as $key => $pr):
                        $isSel = ($tpl['inv_theme'] === $key);
                    ?>
                        <button type="button" class="theme-opt <?= $isSel ? 'active' : '' ?>" data-theme-card="<?= invEsc($key) ?>" onclick="selectInvTheme('<?= invEsc($key) ?>')">
                            <div class="theme-swatches">
                                <?php foreach ($pr['swatch'] as $sw): ?>
                                    <span class="theme-dot" style="background:<?= invEsc($sw) ?>;"></span>
                                <?php endforeach; ?>
                            </div>
                            <span class="theme-name"><?= invEsc($pr['label']) ?></span>
                            <span class="theme-desc"><?= invEsc($pr['desc']) ?></span>
                        </button>
                    <?php endforeach; ?>
                </div>

                <div class="f-sec">2. Identitas Brand &amp; Header</div>
                <div class="f-grp">
                    <label for="f_brand">Nama Brand (pakai <code>@</code> untuk pisah 2 warna, mis. <code>KWH@otspot</code> · kosong = dari Settings)</label>
                    <input type="text" id="f_brand" name="inv_brand_name" value="<?= invEsc($tpl['inv_brand_name']) ?>" placeholder="<?= invEsc($rawBrandSrc) ?>" oninput="applyLivePreview()">
                </div>
                <div class="f-grp">
                    <label for="f_tagline">Subjudul / Tagline</label>
                    <input type="text" id="f_tagline" name="inv_tagline" value="<?= invEsc($tpl['inv_tagline']) ?>" oninput="applyLivePreview()">
                </div>
                <div class="f-grp">
                    <label for="f_meta">Teks Meta / Slogan Baris 2</label>
                    <input type="text" id="f_meta" name="inv_meta" value="<?= invEsc($tpl['inv_meta']) ?>" oninput="applyLivePreview()">
                </div>
                <div class="f-grp">
                    <label for="f_address">Alamat / No. WA Usaha (opsional)</label>
                    <input type="text" id="f_address" name="inv_address" value="<?= invEsc($tpl['inv_address']) ?>" placeholder="Contoh: Jl. Merdeka No. 10 · WA 0812-xxxx" oninput="applyLivePreview()">
                </div>

                <div class="f-sec">3. Judul, Tag Status &amp; Prefix Nomor</div>
                <div class="f-row">
                    <div class="f-grp">
                        <label for="f_title_paid">Judul Kwitansi (Lunas)</label>
                        <input type="text" id="f_title_paid" name="inv_title_paid" value="<?= invEsc($tpl['inv_title_paid']) ?>" oninput="applyLivePreview()">
                    </div>
                    <div class="f-grp">
                        <label for="f_title_unpaid">Judul Invoice (Belum)</label>
                        <input type="text" id="f_title_unpaid" name="inv_title_unpaid" value="<?= invEsc($tpl['inv_title_unpaid']) ?>" oninput="applyLivePreview()">
                    </div>
                </div>
                <div class="f-row">
                    <div class="f-grp">
                        <label for="f_tag_paid">Tag / Badge Lunas</label>
                        <input type="text" id="f_tag_paid" name="inv_tag_paid" value="<?= invEsc($tpl['inv_tag_paid']) ?>" oninput="applyLivePreview()">
                    </div>
                    <div class="f-grp">
                        <label for="f_tag_unpaid">Tag / Badge Belum</label>
                        <input type="text" id="f_tag_unpaid" name="inv_tag_unpaid" value="<?= invEsc($tpl['inv_tag_unpaid']) ?>" oninput="applyLivePreview()">
                    </div>
                </div>
                <div class="f-row">
                    <div class="f-grp">
                        <label for="f_pfx_paid">Prefix No. Kwitansi</label>
                        <input type="text" id="f_pfx_paid" name="inv_prefix_paid" value="<?= invEsc($tpl['inv_prefix_paid']) ?>" maxlength="8" oninput="applyLivePreview()">
                    </div>
                    <div class="f-grp">
                        <label for="f_pfx_unpaid">Prefix No. Invoice</label>
                        <input type="text" id="f_pfx_unpaid" name="inv_prefix_unpaid" value="<?= invEsc($tpl['inv_prefix_unpaid']) ?>" maxlength="8" oninput="applyLivePreview()">
                    </div>
                </div>
                <div class="f-row">
                    <div class="f-grp">
                        <label for="f_bt_paid">Label Penerima Kwitansi</label>
                        <input type="text" id="f_bt_paid" name="inv_billto_paid" value="<?= invEsc($tpl['inv_billto_paid']) ?>" oninput="applyLivePreview()">
                    </div>
                    <div class="f-grp">
                        <label for="f_bt_unpaid">Label Tujuan Invoice</label>
                        <input type="text" id="f_bt_unpaid" name="inv_billto_unpaid" value="<?= invEsc($tpl['inv_billto_unpaid']) ?>" oninput="applyLivePreview()">
                    </div>
                </div>
                <div class="f-row">
                    <div class="f-grp">
                        <label for="f_stamp_paid">Stempel Lunas</label>
                        <input type="text" id="f_stamp_paid" name="inv_stamp_paid" value="<?= invEsc($tpl['inv_stamp_paid']) ?>" oninput="applyLivePreview()">
                    </div>
                    <div class="f-grp">
                        <label for="f_stamp_unpaid">Stempel Belum Bayar</label>
                        <input type="text" id="f_stamp_unpaid" name="inv_stamp_unpaid" value="<?= invEsc($tpl['inv_stamp_unpaid']) ?>" oninput="applyLivePreview()">
                    </div>
                </div>
                <div class="f-grp">
                    <label for="f_item_desc">Deskripsi Layanan di Tabel</label>
                    <input type="text" id="f_item_desc" name="inv_item_desc" value="<?= invEsc($tpl['inv_item_desc']) ?>" oninput="applyLivePreview()">
                </div>

                <div class="f-sec">4. Catatan, Tag Dinamis &amp; Footer</div>
                <div class="tag-chips" title="Klik tag untuk menyisipkan ke catatan">
                    <?php foreach (['{nama}', '{id}', '{nominal}', '{tempo}', '{periode}', '{brand}', '{loket}', '{dns}'] as $tg): ?>
                        <button type="button" class="tag-chip" onclick="insertTag('<?= invEsc($tg) ?>')"><?= invEsc($tg) ?></button>
                    <?php endforeach; ?>
                </div>
                <div class="f-grp">
                    <label for="f_note_paid">Catatan Kwitansi (Lunas — pisah baris dengan Enter)</label>
                    <textarea id="f_note_paid" name="inv_note_paid" rows="3" onfocus="lastNoteEl=this" oninput="applyLivePreview()"><?= invEsc($tpl['inv_note_paid']) ?></textarea>
                </div>
                <div class="f-grp">
                    <label for="f_note_unpaid">Catatan Invoice (Belum Bayar)</label>
                    <textarea id="f_note_unpaid" name="inv_note_unpaid" rows="3" onfocus="lastNoteEl=this" oninput="applyLivePreview()"><?= invEsc($tpl['inv_note_unpaid']) ?></textarea>
                </div>
                <div class="f-grp">
                    <label for="f_footer">Teks Footer Bawah &amp; Struk Thermal</label>
                    <input type="text" id="f_footer" name="inv_footer_text" value="<?= invEsc($tpl['inv_footer_text']) ?>" oninput="applyLivePreview()">
                </div>
                <label class="f-check">
                    <input type="checkbox" id="f_show_dns" name="inv_show_dns" value="1" <?= $showDns ? 'checked' : '' ?> onchange="applyLivePreview()">
                    <span>Tampilkan Login Hotspot (<code><?= invEsc($mtDnsUrl) ?></code>) di dokumen &amp; thermal</span>
                </label>
                </div><!-- /#paneFormInv -->

                <!-- TAB 2: PENGATURAN TEMA & TAG VOUCHER HOTSPOT -->
                <div class="studio-pane <?= $initialPreviewMode === 'voucher' ? 'active' : '' ?>" id="paneFormVc">
                <div class="f-sec" style="margin-top:0;border-top:0;padding-top:0;">1. Pilih Tema Warna Voucher</div>
                <div class="theme-grid">
                    <?php foreach ($presets as $key => $pr):
                        $isVcSel = ($tpl['vc_theme'] === $key);
                    ?>
                        <button type="button" class="theme-opt <?= $isVcSel ? 'active' : '' ?>" data-vc-theme-card="<?= invEsc($key) ?>" onclick="selectVcTheme('<?= invEsc($key) ?>')">
                            <div class="theme-swatches">
                                <?php foreach ($pr['swatch'] as $sw): ?>
                                    <span class="theme-dot" style="background:<?= invEsc($sw) ?>;"></span>
                                <?php endforeach; ?>
                            </div>
                            <span class="theme-name"><?= invEsc($pr['label']) ?></span>
                            <span class="theme-desc"><?= invEsc($pr['desc']) ?></span>
                        </button>
                    <?php endforeach; ?>
                </div>

                <div class="f-sec">2. Tag &amp; Teks Voucher Hotspot</div>
                <div class="f-row">
                    <div class="f-grp">
                        <label for="f_vc_sub">Subjudul Voucher</label>
                        <input type="text" id="f_vc_sub" name="vc_subtitle" value="<?= invEsc($tpl['vc_subtitle']) ?>" oninput="applyLivePreview()">
                    </div>
                    <div class="f-grp">
                        <label for="f_vc_lbl">Label Kode Voucher</label>
                        <input type="text" id="f_vc_lbl" name="vc_code_label" value="<?= invEsc($tpl['vc_code_label']) ?>" oninput="applyLivePreview()">
                    </div>
                </div>
                <div class="f-row">
                    <div class="f-grp">
                        <label for="f_vc_tip">Petunjuk Login (tag: <code>{dns}</code>, <code>{brand}</code>)</label>
                        <input type="text" id="f_vc_tip" name="vc_footer_tip" value="<?= invEsc($tpl['vc_footer_tip']) ?>" oninput="applyLivePreview()">
                    </div>
                    <div class="f-grp">
                        <label for="f_vc_th_foot">Footer Struk Thermal Voucher</label>
                        <input type="text" id="f_vc_th_foot" name="vc_thermal_footer" value="<?= invEsc($tpl['vc_thermal_footer']) ?>" oninput="applyLivePreview()">
                    </div>
                </div>
                <p class="sub" style="margin-top:6px;">Nama Brand (<code><?= invEsc($rawBrandSrc) ?></code>) mengikuti tab <b>Invoice &amp; Kwitansi</b> agar seragam.</p>
                </div><!-- /#paneFormVc -->

                <div style="display:flex;gap:8px;flex-wrap:wrap;margin-top:12px;">
                    <button type="submit" class="btn btn-wa" style="flex:1;">💾 Simpan Tema &amp; Tag</button>
                </div>
            </form>

            <form method="post" style="margin-top:8px;" onsubmit="return confirm('Reset tema & semua tag Invoice/Kwitansi/Voucher ke default?');">
                <input type="hidden" name="csrf" value="<?= invEsc($tplCsrf) ?>">
                <input type="hidden" name="action" value="reset_invoice_settings">
                <input type="hidden" name="return_studio" value="1">
                <input type="hidden" name="preview_mode" id="f_reset_mode" value="<?= invEsc($initialPreviewMode) ?>">
                <button type="submit" class="btn btn-danger" style="width:100%;">↺ Reset ke Default</button>
            </form>
        </aside>

        <div class="studio-preview-col">
            <div class="preview-toggle">
                <strong style="font-size:.9rem;">👁️ Live Preview Dokumen</strong>
                <div class="seg-wrap">
                    <button type="button" class="seg-btn <?= $isPaid ? 'active' : '' ?>" id="btnPrevPaid" onclick="setPreviewMode('paid')">🧾 Kwitansi</button>
                    <button type="button" class="seg-btn <?= !$isPaid ? 'active' : '' ?>" id="btnPrevUnpaid" onclick="setPreviewMode('unpaid')">📄 Invoice</button>
                    <button type="button" class="seg-btn" id="btnPrevVoucher" onclick="setPreviewMode('voucher')">🎫 Voucher</button>
                </div>
            </div>
    <?php endif; ?>

    <!-- ==================== LEMBAR INVOICE / KWITANSI TERPUSAT ==================== -->
    <article class="sheet" id="invSheet">
        <header class="inv-hd">
            <div>
                <div class="brand" id="pv-brand"><span class="b-dn"><?= invEsc($brandDn) ?></span><span class="b-ns"><?= invEsc($brandNs) ?></span></div>
                <div class="brand-sub" id="pv-tagline"><?= invEsc($brandTagline) ?></div>
                <div class="brand-meta" id="pv-meta" style="<?= ($brandAddress !== '' || $brandMeta !== '') ? '' : 'display:none;' ?>">
                    <?= invEsc($brandAddress !== '' ? $brandAddress : $brandMeta) ?>
                </div>
                <div class="brand-meta" id="pv-dns" style="<?= $showDns ? '' : 'display:none;' ?>">
                    🌐 Login Hotspot: <strong><?= invEsc($mtDnsUrl) ?></strong>
                </div>
            </div>
            <div class="doc-right">
                <div class="doc-title" id="pv-doc-title"><?= invEsc($docTitle) ?></div>
                <div class="doc-no">No: <span id="pv-doc-no"><?= invEsc($invNo) ?></span></div>
                <span class="status-pill" id="pv-status-pill"><?= invEsc($statusText) ?></span>
            </div>
        </header>

        <div class="inv-body">
            <section class="info-grid">
                <div class="info-box">
                    <div class="info-lbl" id="pv-billto"><?= invEsc($billToLbl) ?></div>
                    <div class="cust-name"><?= invEsc($clientName) ?></div>
                    <div class="kv"><span>IP / Target</span><span style="font-family:monospace;"><?= invEsc($clientHost) ?></span></div>
                    <div class="kv"><span>WhatsApp</span><span><?= invEsc($clientPhone ?: '-') ?></span></div>
                    <div class="kv"><span>Kategori</span><span>Pelanggan Bulanan</span></div>
                </div>

                <div class="info-box">
                    <div class="info-lbl" id="pv-info-lbl"><?= $isPaid ? 'Informasi Pembayaran' : 'Informasi Tagihan' ?></div>
                    <div class="kv"><span>Periode</span><span><?= invEsc($period) ?></span></div>
                    <div class="kv"><span id="pv-due-lbl"><?= $isPaid ? 'Jatuh Tempo Baru' : 'Jatuh Tempo' ?></span><span><?= invEsc($dueDate) ?></span></div>
                    <?php if ($sellerLoket !== ''): ?>
                        <div class="kv"><span>Loket / Kasir</span><span><?= invEsc($sellerLoket) ?></span></div>
                    <?php endif; ?>
                    <div class="kv"><span>Tanggal Cetak</span><span><?= invEsc($issuedAt) ?> WIB</span></div>
                    <div class="kv">
                        <span>Status</span>
                        <span id="pv-status-inline" style="color:var(--accent);"><?= invEsc(($isPaid ? '✔ ' : '⏳ ') . $statusText) ?></span>
                    </div>
                </div>
            </section>

            <div class="items-wrap">
                <table class="items">
                    <thead>
                        <tr>
                            <th>Deskripsi Layanan</th>
                            <th>Periode</th>
                            <th>Status</th>
                            <th style="text-align:right;">Nominal</th>
                        </tr>
                    </thead>
                    <tbody>
                        <tr>
                            <td>
                                <strong id="pv-item-desc"><?= invEsc($itemDesc) ?></strong><br>
                                <small style="color:#64748b;">Pelanggan: <?= invEsc($clientName) ?> (<?= invEsc($clientHost) ?>)</small>
                            </td>
                            <td><?= invEsc($period) ?></td>
                            <td id="pv-item-status" style="font-weight:700;color:var(--accent);"><?= $isPaid ? 'Lunas' : 'Belum Bayar' ?></td>
                            <td class="num"><?= invEsc(invFmtRp($amount)) ?></td>
                        </tr>
                    </tbody>
                </table>
            </div>

            <section class="total-grid">
                <div class="stamp-box">
                    <div class="stamp-title" id="pv-stamp-title"><?= ($isPaid ? '✔ ' : '⏳ ') . invEsc($stampTitle) ?></div>
                    <div class="stamp-sub" id="pv-stamp-sub">
                        <?= $isPaid
                            ? 'Terima kasih, pembayaran Anda telah diterima. Dokumen ini sah sebagai bukti bayar.'
                            : 'Mohon selesaikan pembayaran sebelum ' . invEsc($dueDate) . ' agar layanan tetap aktif.' ?>
                    </div>
                </div>

                <div class="sum-box">
                    <div class="sum-row"><span>Subtotal</span><strong><?= invEsc(invFmtRp($amount)) ?></strong></div>
                    <div class="sum-total">
                        <span id="pv-total-lbl"><?= $isPaid ? 'TOTAL DIBAYAR' : 'TOTAL TAGIHAN' ?></span>
                        <span class="big"><?= invEsc(invFmtRp($amount)) ?></span>
                    </div>
                </div>
            </section>

            <div class="note-box" id="pv-note-box">
                <strong>Catatan:</strong><br>
                <?php foreach ($noteLines as $nl): ?>
                    • <?= invEsc($nl) ?><br>
                <?php endforeach; ?>
            </div>

            <footer class="inv-foot">
                <span id="pv-footer"><?= invEsc($brandName . ($footResolved !== '' ? (' · ' . $footResolved) : ' · Billing Otomatis')) ?></span>
                <span>Dicetak <?= invEsc($issuedAt) ?> WIB</span>
            </footer>
        </div>
    </article>

    <?php if ($studioMode): ?>
        <!-- LIVE PREVIEW VOUCHER HOTSPOT -->
        <div class="vc-preview-wrap" id="vcPreviewWrap" style="display:none;">
            <article class="vc-card" id="vcPreviewCard">
                <header class="vc-hd" id="vc-pv-hd">
                    <div>
                        <div class="vc-brand" id="vc-pv-brand"><span class="b-dn"><?= invEsc($brandDn) ?></span><span class="b-ns"><?= invEsc($brandNs) ?></span></div>
                        <div class="vc-sub" id="vc-pv-sub"><?= invEsc($tpl['vc_subtitle']) ?></div>
                    </div>
                </header>
                <div class="vc-body">
                    <div class="vc-code-lbl" id="vc-pv-lbl"><?= invEsc($tpl['vc_code_label']) ?></div>
                    <div class="vc-code-pill" id="vc-pv-code">KW7X9P</div>
                    <div class="vc-meta">
                        <div><span>Paket</span><strong>1 HARI</strong></div>
                        <div><span>Masa Aktif</span><strong>24 Jam</strong></div>
                        <div><span>Nominal</span><strong>Rp 2.000</strong></div>
                        <div><span>Tanggal</span><strong><?= invEsc($issuedAt) ?></strong></div>
                    </div>
                    <div class="vc-foot" id="vc-pv-tip"><?= invEsc(invoiceResolveTags($tpl['vc_footer_tip'], $tagVars)) ?></div>
                </div>
            </article>
        </div>

        </div><!-- /.preview col -->
    </div><!-- /.studio-grid -->
    <?php endif; ?>
</div>

<!-- STRUK THERMAL 58MM TERPUSAT -->
<div class="thermal-sheet" id="thermalSheet" aria-hidden="true">
    <div class="th-center th-title" id="th-brand"><?= invEsc($brandName) ?></div>
    <?php if ($brandAddress !== ''): ?>
        <div class="th-center th-sub" id="th-addr"><?= invEsc($brandAddress) ?></div>
    <?php endif; ?>
    <div class="th-center th-sub" id="th-title"><?= invEsc($docTitle) ?></div>
    <div class="th-center th-badge" id="th-badge">*** <?= invEsc($statusText) ?> ***</div>
    <div class="th-hr"></div>
    <div class="th-kv"><span>No</span><span id="th-no"><?= invEsc($invNo) ?></span></div>
    <div class="th-kv"><span>Pelanggan</span><span><?= invEsc($clientName) ?></span></div>
    <div class="th-kv"><span>IP / Target</span><span><?= invEsc($clientHost) ?></span></div>
    <div class="th-kv"><span>Periode</span><span><?= invEsc($period) ?></span></div>
    <div class="th-kv"><span id="th-due-lbl"><?= $isPaid ? 'Tempo Baru' : 'Jatuh Tempo' ?></span><span><?= invEsc($dueDate) ?></span></div>
    <?php if ($sellerLoket !== ''): ?>
        <div class="th-kv"><span>Loket</span><span><?= invEsc($sellerLoket) ?></span></div>
    <?php endif; ?>
    <div class="th-kv"><span>Cetak</span><span><?= invEsc($issuedAt) ?></span></div>
    <div class="th-hr"></div>
    <div class="th-kv th-total"><span id="th-total-lbl"><?= $isPaid ? 'TOTAL BAYAR' : 'TOTAL TAGIHAN' ?></span><span><?= invEsc(invFmtRp($amount)) ?></span></div>
    <div class="th-hr"></div>
    <?php if ($showDns): ?>
        <div class="th-center th-sub">Login Hotspot:</div>
        <div class="th-center th-url"><?= invEsc($mtDnsUrl) ?></div>
    <?php endif; ?>
    <div class="th-center th-foot" id="th-foot"><?= invEsc($footResolved !== '' ? $footResolved : 'Terima kasih') ?></div>
</div>

<div class="toast-bar" id="toastBar"></div>

<script>
const PDF_URL      = <?= json_encode($pdfDlUrl) ?>;
const PDF_FILENAME = <?= json_encode($pdfFilename) ?>;
const WA_DIGITS    = <?= json_encode($waDigits) ?>;
const WA_MESSAGE   = <?= json_encode($waMsg) ?>;
const THEME_MAP    = <?= json_encode($presets, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
const TAG_VARS     = <?= json_encode($tagVars, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) ?>;
const DEFAULT_BRAND = <?= json_encode($rawBrandSrc, JSON_UNESCAPED_UNICODE) ?>;
let previewMode    = <?= json_encode($initialPreviewMode) ?>;
let previewIsPaid  = <?= $initialPreviewMode === 'unpaid' ? 'false' : 'true' ?>;
let lastNoteEl     = null;

function showToast(msg) {
    const el = document.getElementById('toastBar');
    if (!el) return;
    el.textContent = msg;
    el.style.display = 'block';
    setTimeout(() => { el.style.display = 'none'; }, 4200);
}

function printNormal() {
    document.body.classList.remove('print-thermal');
    const st = document.getElementById('thermal-page-style');
    if (st) st.textContent = '';
    window.print();
}

function printThermal() {
    const thSheet = document.getElementById('thermalSheet');
    let prevHtml = null;
    if (thSheet && previewMode === 'voucher') {
        prevHtml = thSheet.innerHTML;
        const g = (id) => (document.getElementById(id)?.value || '').trim();
        const brand = plainBrandJs(g('f_brand') || DEFAULT_BRAND);
        const sub   = (g('f_vc_sub') || 'Voucher Wi-Fi Hotspot').toUpperCase();
        const lbl   = (g('f_vc_lbl') || 'Kode Voucher').toUpperCase();
        const foot  = g('f_vc_th_foot') || 'Terima kasih · Selamat berselancar';
        const esc   = (s) => String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
        thSheet.innerHTML = `
            <div class="th-center th-title">${esc(brand)}</div>
            <div class="th-center th-sub">${esc(sub)}</div>
            <div class="th-hr"></div>
            <div class="th-center th-lbl">${esc(lbl)}</div>
            <div class="th-center th-code">KW7X9P</div>
            <div class="th-hr"></div>
            <div class="th-kv"><span>Paket</span><span>1 HARI</span></div>
            <div class="th-kv"><span>Masa Aktif</span><span>24 Jam</span></div>
            <div class="th-kv"><span>Nominal</span><span>Rp 2.000</span></div>
            <div class="th-hr"></div>
            <div class="th-center th-sub">Login Hotspot:</div>
            <div class="th-center th-url">${esc(TAG_VARS.dns || 'http://hotspot.local')}</div>
            <div class="th-center th-foot">${esc(foot)}</div>`;
    }
    let st = document.getElementById('thermal-page-style');
    if (!st) {
        st = document.createElement('style');
        st.id = 'thermal-page-style';
        document.head.appendChild(st);
    }
    st.textContent = '@media print { @page { size: 58mm auto; margin: 0; } }';
    document.body.classList.add('print-thermal');
    const cleanup = () => {
        document.body.classList.remove('print-thermal');
        if (st) st.textContent = '';
        if (prevHtml !== null && thSheet) {
            thSheet.innerHTML = prevHtml;
            prevHtml = null;
        }
    };
    window.addEventListener('afterprint', cleanup, { once: true });
    window.print();
    setTimeout(cleanup, 1200);
}

function insertTag(tag) {
    const target = lastNoteEl || document.getElementById(previewIsPaid ? 'f_note_paid' : 'f_note_unpaid');
    if (!target) return;
    const s = target.selectionStart || target.value.length;
    const e = target.selectionEnd || target.value.length;
    target.value = target.value.slice(0, s) + tag + target.value.slice(e);
    target.focus();
    target.selectionStart = target.selectionEnd = s + tag.length;
    applyLivePreview();
}

function selectInvTheme(key) {
    const inp = document.getElementById('f_inv_theme');
    if (inp) inp.value = key;
    if (previewMode === 'voucher') {
        setPreviewMode(previewIsPaid ? 'paid' : 'unpaid');
    } else {
        applyLivePreview();
    }
}

function selectVcTheme(key) {
    const inp = document.getElementById('f_vc_theme');
    if (inp) inp.value = key;
    setPreviewMode('voucher');
}

function setPreviewMode(mode) {
    if (mode === true) mode = 'paid';
    if (mode === false) mode = 'unpaid';
    previewMode = mode;
    if (mode === 'paid') previewIsPaid = true;
    else if (mode === 'unpaid') previewIsPaid = false;

    const pm1 = document.getElementById('f_preview_mode');
    const pm2 = document.getElementById('f_reset_mode');
    if (pm1) pm1.value = mode;
    if (pm2) pm2.value = mode;

    const b1 = document.getElementById('btnPrevPaid');
    const b2 = document.getElementById('btnPrevUnpaid');
    const b3 = document.getElementById('btnPrevVoucher');
    if (b1) b1.classList.toggle('active', mode === 'paid');
    if (b2) b2.classList.toggle('active', mode === 'unpaid');
    if (b3) b3.classList.toggle('active', mode === 'voucher');

    const tInv = document.getElementById('tabFormInv');
    const tVc  = document.getElementById('tabFormVc');
    const pInv = document.getElementById('paneFormInv');
    const pVc  = document.getElementById('paneFormVc');
    if (tInv) tInv.classList.toggle('active', mode !== 'voucher');
    if (tVc)  tVc.classList.toggle('active', mode === 'voucher');
    if (pInv) pInv.classList.toggle('active', mode !== 'voucher');
    if (pVc)  pVc.classList.toggle('active', mode === 'voucher');

    const invSheet = document.getElementById('invSheet');
    const vcWrap   = document.getElementById('vcPreviewWrap');
    if (invSheet) invSheet.style.display = (mode === 'voucher') ? 'none' : 'block';
    if (vcWrap)   vcWrap.style.display   = (mode === 'voucher') ? 'block' : 'none';

    applyLivePreview();
}

function resolveTagsJs(str, brandVal) {
    const vars = Object.assign({}, TAG_VARS, { brand: brandVal || TAG_VARS.brand });
    return String(str || '').replace(/\{([a-z]+)\}/g, (m, k) => (vars[k] !== undefined ? vars[k] : m));
}

function plainBrandJs(raw) {
    const s = String(raw || DEFAULT_BRAND).trim() || 'DOiTWiFi';
    return s.replace(/@+/g, '').trim() || 'DOiTWiFi';
}

function splitBrandHtml(raw) {
    const esc = (s) => String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const s = String(raw || DEFAULT_BRAND).trim() || 'DOiT@WiFi';
    if (s.includes('@')) {
        const i = s.indexOf('@');
        const a = s.slice(0, i).trim();
        const b = s.slice(i + 1).trim();
        return `<span class="b-dn">${esc(a || 'DOiT')}</span><span class="b-ns">${esc(b)}</span>`;
    }
    if (s.includes(' ')) {
        const i = s.indexOf(' ');
        return `<span class="b-dn">${esc(s.slice(0, i))}</span><span class="b-ns">${esc(s.slice(i))}</span>`;
    }
    if (s.length > 3) {
        return `<span class="b-dn">${esc(s.slice(0, 3))}</span><span class="b-ns">${esc(s.slice(3))}</span>`;
    }
    return `<span class="b-ns">${esc(s)}</span>`;
}

function applyLivePreview() {
    const form = document.getElementById('tplForm');
    if (!form) return;
    const invInp = document.getElementById('f_inv_theme');
    const tKey   = (invInp && invInp.value && THEME_MAP[invInp.value]) ? invInp.value : 'navy';
    const th     = THEME_MAP[tKey] || THEME_MAP.navy;

    form.querySelectorAll('[data-theme-card]').forEach(c =>
        c.classList.toggle('active', c.dataset.themeCard === tKey)
    );

    const root = document.documentElement.style;
    root.setProperty('--hd-bg', th.hd_bg);
    root.setProperty('--hd-text', th.hd_text);
    root.setProperty('--hd-sub', th.hd_sub);
    root.setProperty('--hd-meta', th.hd_meta);
    root.setProperty('--brand-accent', th.brand_accent);
    root.setProperty('--accent', previewIsPaid ? th.paid_color : th.unpaid_color);
    root.setProperty('--accent-grad', previewIsPaid ? th.paid_grad : th.unpaid_grad);
    root.setProperty('--accent-soft', previewIsPaid ? th.paid_soft : th.unpaid_soft);
    root.setProperty('--tbl-bg', th.tbl_bg);
    root.setProperty('--tbl-text', th.tbl_text);

    const g = (id) => (document.getElementById(id)?.value || '').trim();
    const brandRaw = g('f_brand') || DEFAULT_BRAND;
    const brand    = plainBrandJs(brandRaw);
    const tagline  = g('f_tagline');
    const meta     = g('f_meta');
    const addr     = g('f_address');
    const title    = previewIsPaid ? (g('f_title_paid') || 'KWITANSI PEMBAYARAN') : (g('f_title_unpaid') || 'INVOICE TAGIHAN');
    const tagSt    = previewIsPaid ? (g('f_tag_paid') || 'LUNAS (PAID)') : (g('f_tag_unpaid') || 'BELUM BAYAR (UNPAID)');
    const pfx      = (previewIsPaid ? g('f_pfx_paid') : g('f_pfx_unpaid')).replace(/[^A-Za-z0-9]/g, '').toUpperCase() || (previewIsPaid ? 'KWT' : 'INV');
    const billto   = previewIsPaid ? (g('f_bt_paid') || 'Diterima Dari') : (g('f_bt_unpaid') || 'Ditagihkan Kepada');
    const stamp    = previewIsPaid ? (g('f_stamp_paid') || 'PEMBAYARAN LUNAS') : (g('f_stamp_unpaid') || 'MENUNGGU PEMBAYARAN');
    const itemD    = g('f_item_desc') || 'Langganan Internet Wi-Fi Bulanan';
    const noteRaw  = previewIsPaid ? g('f_note_paid') : g('f_note_unpaid');
    const footRaw  = g('f_footer');
    const showDns  = !!document.getElementById('f_show_dns')?.checked;

    const nowWib = new Date();
    const pad2 = (n) => String(n).padStart(2, '0');
    const ymdWib = `${nowWib.getFullYear()}${pad2(nowWib.getMonth() + 1)}${pad2(nowWib.getDate())}`;
    const noVal = `${pfx}-${ymdWib}-0015`;
    document.getElementById('pv-brand').innerHTML         = splitBrandHtml(brandRaw);
    document.getElementById('pv-tagline').textContent     = tagline;
    const metaEl = document.getElementById('pv-meta');
    metaEl.textContent   = addr || meta;
    metaEl.style.display = (addr || meta) ? '' : 'none';
    document.getElementById('pv-dns').style.display       = showDns ? '' : 'none';
    document.getElementById('pv-doc-title').textContent   = title;
    document.getElementById('pv-doc-no').textContent      = noVal;
    document.getElementById('pv-status-pill').textContent = tagSt;
    document.getElementById('pv-billto').textContent      = billto;
    document.getElementById('pv-info-lbl').textContent    = previewIsPaid ? 'Informasi Pembayaran' : 'Informasi Tagihan';
    document.getElementById('pv-due-lbl').textContent     = previewIsPaid ? 'Jatuh Tempo Baru' : 'Jatuh Tempo';
    document.getElementById('pv-status-inline').textContent = (previewIsPaid ? '✔ ' : '⏳ ') + tagSt;
    document.getElementById('pv-item-desc').textContent   = itemD;
    document.getElementById('pv-item-status').textContent = previewIsPaid ? 'Lunas' : 'Belum Bayar';
    document.getElementById('pv-stamp-title').textContent = (previewIsPaid ? '✔ ' : '⏳ ') + stamp;
    document.getElementById('pv-stamp-sub').textContent   = previewIsPaid
        ? 'Terima kasih, pembayaran Anda telah diterima. Dokumen ini sah sebagai bukti bayar.'
        : `Mohon selesaikan pembayaran sebelum ${TAG_VARS.tempo} agar layanan tetap aktif.`;
    document.getElementById('pv-total-lbl').textContent   = previewIsPaid ? 'TOTAL DIBAYAR' : 'TOTAL TAGIHAN';

    const esc = (s) => String(s).replace(/[&<>"']/g, c => ({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const lines = resolveTagsJs(noteRaw, brand).split(/\r?\n/).map(s => s.trim()).filter(Boolean);
    document.getElementById('pv-note-box').innerHTML = '<strong>Catatan:</strong><br>' + lines.map(l => '• ' + esc(l)).join('<br>');

    const footResolved = resolveTagsJs(footRaw, brand);
    document.getElementById('pv-footer').textContent = brand + (footResolved ? (' · ' + footResolved) : ' · Billing Otomatis');

    // Sync thermal preview juga
    if (document.getElementById('th-brand'))     document.getElementById('th-brand').textContent = brand;
    if (document.getElementById('th-title'))     document.getElementById('th-title').textContent = title;
    if (document.getElementById('th-badge'))     document.getElementById('th-badge').textContent = '*** ' + tagSt + ' ***';
    if (document.getElementById('th-no'))        document.getElementById('th-no').textContent = noVal;
    if (document.getElementById('th-due-lbl'))   document.getElementById('th-due-lbl').textContent = previewIsPaid ? 'Tempo Baru' : 'Jatuh Tempo';
    if (document.getElementById('th-total-lbl')) document.getElementById('th-total-lbl').textContent = previewIsPaid ? 'TOTAL BAYAR' : 'TOTAL TAGIHAN';
    if (document.getElementById('th-foot'))      document.getElementById('th-foot').textContent = footResolved || 'Terima kasih';

    // Sync Live Preview Voucher Hotspot
    const vcInp  = document.getElementById('f_vc_theme');
    const vcKey  = (vcInp && vcInp.value && THEME_MAP[vcInp.value]) ? vcInp.value : 'navy';
    const vth    = THEME_MAP[vcKey] || THEME_MAP.navy;
    const vcAcc  = vth.vc_accent || vth.paid_color || '#0f172a';
    const vcSoft = vth.vc_soft || vth.paid_soft || '#f1f5f9';
    form.querySelectorAll('[data-vc-theme-card]').forEach(c =>
        c.classList.toggle('active', c.dataset.vcThemeCard === vcKey)
    );
    const vcCard = document.getElementById('vcPreviewCard');
    if (vcCard) {
        vcCard.style.borderColor = vcAcc;
    }
    const vcHd = document.getElementById('vc-pv-hd');
    if (vcHd) {
        vcHd.style.background = vth.hd_bg;
        vcHd.style.color = vth.hd_text;
        vcHd.style.borderBottomColor = vcAcc;
    }
    const vcBr = document.getElementById('vc-pv-brand');
    if (vcBr) {
        vcBr.innerHTML = splitBrandHtml(brandRaw);
        const dnSpan = vcBr.querySelector('.b-dn');
        const nsSpan = vcBr.querySelector('.b-ns');
        if (dnSpan) dnSpan.style.color = vth.brand_accent;
        if (nsSpan) nsSpan.style.color = vth.hd_text;
    }
    const vcSub = document.getElementById('vc-pv-sub');
    if (vcSub) { vcSub.textContent = g('f_vc_sub') || 'Voucher Wi-Fi Hotspot'; vcSub.style.color = vth.hd_sub; }
    const vcLbl = document.getElementById('vc-pv-lbl');
    if (vcLbl) vcLbl.textContent = g('f_vc_lbl') || 'Kode Voucher';
    const vcCode = document.getElementById('vc-pv-code');
    if (vcCode) {
        vcCode.style.background = vcSoft;
        vcCode.style.borderColor = vcAcc;
        vcCode.style.color = vcAcc;
    }
    const vcTip = document.getElementById('vc-pv-tip');
    if (vcTip) vcTip.textContent = resolveTagsJs(g('f_vc_tip') || 'Login Hotspot: {dns}', brand);
}

if (document.getElementById('tplForm')) {
    setPreviewMode(previewMode);
}

async function shareWaPdf() {
    try {
        if (navigator.canShare && navigator.share) {
            const resp = await fetch(PDF_URL);
            const blob = await resp.blob();
            const file = new File([blob], PDF_FILENAME, { type: 'application/pdf' });
            if (navigator.canShare({ files: [file] })) {
                await navigator.share({
                    title: PDF_FILENAME,
                    text: WA_MESSAGE,
                    files: [file]
                });
                return;
            }
        }
    } catch (err) {
        if (err && err.name === 'AbortError') return;
    }

    let phone = WA_DIGITS;
    if (!phone) {
        const input = prompt('Nomor WhatsApp pelanggan belum tercatat. Masukkan No. WA (mis. 08123456789):', '');
        if (!input) return;
        phone = input.replace(/\D+/g, '');
        if (phone.startsWith('0')) phone = '62' + phone.slice(1);
        else if (!phone.startsWith('62')) phone = '62' + phone;
    }

    const a = document.createElement('a');
    a.href = PDF_URL;
    a.download = PDF_FILENAME;
    document.body.appendChild(a);
    a.click();
    a.remove();

    showToast('PDF diunduh! Lampirkan file ' + PDF_FILENAME + ' di chat WhatsApp.');
    const waUrl = 'https://wa.me/' + phone + '?text=' + encodeURIComponent(WA_MESSAGE);
    window.open(waUrl, '_blank', 'noopener');
}
</script>
</body>
</html>
