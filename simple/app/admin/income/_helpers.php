<?php
declare(strict_types=1);

function incEsc(string|int|float|null $value): string
{
    return htmlspecialchars((string) ($value ?? ''), ENT_QUOTES, 'UTF-8');
}

function getQueryValue(array $item, string $key, string $default = ''): string
{
    return trim((string) ($item[$key] ?? $default));
}

function assertMikrotikOk(mixed $result, string $fallbackMessage): void
{
    if ($result === false) {
        throw new RuntimeException($fallbackMessage);
    }
    if (is_array($result) && !empty($result['!trap'][0]['message'])) {
        throw new RuntimeException('MikroTik: ' . (string) $result['!trap'][0]['message']);
    }
}

/**
 * Comment queue:
 * field 1 | field 2 | tanggal | status | field 5 | nomor
 * Contoh: 100 | 100 | 2026-12-05 | l | 0 | 088239607781
 */
function parseQueueComment(string $comment): ?array
{
    $fields = array_map('trim', explode('|', $comment));
    if (count($fields) < 4) {
        return null;
    }

    $field1 = preg_replace('/[^\d]/', '', $fields[0] ?? '') ?? '';
    $status = strtolower(trim($fields[3] ?? ''));
    if ($field1 === '' || $status === '') {
        return null;
    }

    $field2Digits = preg_replace('/[^\d]/', '', $fields[1] ?? '') ?? '';

    return [
        'field1' => (int) $field1,
        'field2' => $field2Digits !== '' ? (int) $field2Digits : (int) $field1,
        'date'   => trim($fields[2] ?? ''),
        'status' => $status,
        'note'   => trim($fields[4] ?? '0'),
        'phone'  => trim($fields[5] ?? ''),
        'fields' => $fields,
    ];
}

function normalizeQueueTarget(string $target): string
{
    $targets = preg_split('/[,;]/', $target) ?: [];
    return trim((string) ($targets[0] ?? ''));
}

function normalizeTargetInput(string $target): string
{
    $parts = array_filter(array_map('trim', explode(',', $target)), static fn(string $v): bool => $v !== '');
    $out   = [];
    foreach ($parts as $part) {
        if (filter_var($part, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            $out[] = $part . '/32';
        } else {
            $out[] = $part;
        }
    }
    return implode(',', $out);
}

function getQueueHost(string $target): string
{
    $target = normalizeQueueTarget($target);
    return str_contains($target, '/') ? explode('/', $target, 2)[0] : $target;
}

function queueIncomeAmount(array $parsed): int
{
    return $parsed['field2'] * 1000;
}

function formatSingleRate(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '' || $raw === '0') {
        return '0';
    }
    if (!ctype_digit($raw)) {
        return $raw;
    }
    $bits = (int) $raw;
    if ($bits <= 0) {
        return '0';
    }
    if ($bits % 1000000 === 0) {
        return ($bits / 1000000) . 'M';
    }
    if ($bits % 1000 === 0) {
        return ($bits / 1000) . 'k';
    }
    return (string) $bits;
}

function formatMaxLimit(string $raw): string
{
    $raw = trim($raw);
    if ($raw === '' || $raw === '0/0') {
        return '';
    }
    if (!str_contains($raw, '/')) {
        return formatSingleRate($raw);
    }
    [$up, $down] = explode('/', $raw, 2);
    $u = formatSingleRate($up);
    $d = formatSingleRate($down);
    return ($u === '0' && $d === '0') ? '' : ($u . '/' . $d);
}

function normalizeMaxLimitInput(string $input): string
{
    $val = preg_replace('/\s+/', '', trim($input)) ?? '';
    if ($val === '' || strtolower($val) === 'unlimited' || $val === '0' || $val === '0/0') {
        return '0/0';
    }
    if (!str_contains($val, '/')) {
        $val = $val . '/' . $val;
    }
    return $val;
}

function parseRupiahToThousands(string $input): int
{
    $digits = preg_replace('/[^\d]/', '', trim($input)) ?? '';
    if ($digits === '') {
        return 0;
    }
    $val = (int) $digits;
    if ($val > 0 && $val < 1000) {
        return $val;
    }
    return (int) round($val / 1000);
}

function sanitizeCommentPart(string $val): string
{
    return trim(str_replace(['|', "\r", "\n"], [' ', '', ''], $val));
}

/* ==========================================================================
 * DATABASE HELPERS UNTUK PARENT QUEUE (SQLite: storage/app.sqlite)
 * - Tabel `queue_parents` menyimpan daftar Parent Queue (nama, subnet, limit, default)
 * - Tabel `mikrotik_devices.queue_parent` tetap disinkronkan sebagai Default Sistem
 * ========================================================================== */

function ensureQueueParentsTable(): void
{
    $pdo = db();
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS queue_parents (
            id         INTEGER PRIMARY KEY AUTOINCREMENT,
            name       TEXT NOT NULL UNIQUE,
            target     TEXT NOT NULL DEFAULT \'0.0.0.0/0\',
            max_limit  TEXT NOT NULL DEFAULT \'0/0\',
            comment    TEXT NOT NULL DEFAULT \'\',
            is_default INTEGER NOT NULL DEFAULT 0,
            updated_at DATETIME DEFAULT (datetime(\'now\', \'+7 hours\'))
        )'
    );
}

function getDefaultQueueParentFromDb(): string
{
    try {
        $pdo = db();
        if (defined('ROUTER_ID') && (int) ROUTER_ID > 0) {
            $st = $pdo->prepare('SELECT queue_parent FROM mikrotik_devices WHERE id = :id LIMIT 1');
            $st->execute([':id' => (int) ROUTER_ID]);
            $val = $st->fetchColumn();
            if ($val !== false && trim((string) $val) !== '') {
                return trim((string) $val);
            }
        }
        $val = $pdo->query('SELECT queue_parent FROM mikrotik_devices WHERE is_active = 1 ORDER BY id ASC LIMIT 1')->fetchColumn();
        if ($val !== false && trim((string) $val) !== '') {
            return trim((string) $val);
        }
        $val2 = $pdo->query('SELECT name FROM queue_parents WHERE is_default = 1 ORDER BY id ASC LIMIT 1')->fetchColumn();
        if ($val2 !== false && trim((string) $val2) !== '') {
            return trim((string) $val2);
        }
    } catch (Throwable $e) {
        error_log('getDefaultQueueParentFromDb error: ' . $e->getMessage());
    }
    return defined('QUEUE_PARENT') ? trim((string) QUEUE_PARENT) : '';
}

function saveDefaultQueueParent(string $parentName, string $target = '0.0.0.0/0', string $maxLimit = '0/0', string $comment = ''): void
{
    ensureQueueParentsTable();
    $pdo = db();

    if (defined('ROUTER_ID') && (int) ROUTER_ID > 0) {
        $stmt = $pdo->prepare('UPDATE mikrotik_devices SET queue_parent = :p WHERE id = :id');
        $stmt->execute([':p' => $parentName, ':id' => (int) ROUTER_ID]);
    } else {
        $stmt = $pdo->prepare('UPDATE mikrotik_devices SET queue_parent = :p WHERE is_active = 1');
        $stmt->execute([':p' => $parentName]);
    }

    $pdo->exec('UPDATE queue_parents SET is_default = 0');
    if ($parentName !== '') {
        $st = $pdo->prepare(
            'INSERT INTO queue_parents (name, target, max_limit, comment, is_default, updated_at)
             VALUES (:name, :target, :max_limit, :comment, 1, datetime(\'now\', \'+7 hours\'))
             ON CONFLICT(name) DO UPDATE SET
                is_default = 1,
                updated_at = datetime(\'now\', \'+7 hours\')'
        );
        $st->execute([
            ':name'      => $parentName,
            ':target'    => $target !== '' ? $target : '0.0.0.0/0',
            ':max_limit' => $maxLimit !== '' ? $maxLimit : '0/0',
            ':comment'   => $comment,
        ]);
    }
}

function upsertDbQueueParent(
    string $name,
    string $target,
    string $maxLimit,
    string $comment,
    bool $makeDefault = false,
    int $dbId = 0,
    string $oldName = ''
): void {
    ensureQueueParentsTable();
    $pdo      = db();
    $target   = $target !== '' ? $target : '0.0.0.0/0';
    $maxLimit = $maxLimit !== '' ? $maxLimit : '0/0';

    if ($dbId > 0) {
        $st = $pdo->prepare(
            'UPDATE queue_parents
             SET name = :name, target = :target, max_limit = :max_limit, comment = :comment, updated_at = datetime(\'now\', \'+7 hours\')
             WHERE id = :id'
        );
        $st->execute([
            ':name'      => $name,
            ':target'    => $target,
            ':max_limit' => $maxLimit,
            ':comment'   => $comment,
            ':id'        => $dbId,
        ]);
    } elseif ($oldName !== '' && $oldName !== $name) {
        $chk = $pdo->prepare('SELECT id FROM queue_parents WHERE name = :old LIMIT 1');
        $chk->execute([':old' => $oldName]);
        $foundId = (int) ($chk->fetchColumn() ?: 0);
        if ($foundId > 0) {
            $st = $pdo->prepare(
                'UPDATE queue_parents
                 SET name = :name, target = :target, max_limit = :max_limit, comment = :comment, updated_at = datetime(\'now\', \'+7 hours\')
                 WHERE id = :id'
            );
            $st->execute([
                ':name'      => $name,
                ':target'    => $target,
                ':max_limit' => $maxLimit,
                ':comment'   => $comment,
                ':id'        => $foundId,
            ]);
        } else {
            $st = $pdo->prepare(
                'INSERT INTO queue_parents (name, target, max_limit, comment, is_default, updated_at)
                 VALUES (:name, :target, :max_limit, :comment, 0, datetime(\'now\', \'+7 hours\'))
                 ON CONFLICT(name) DO UPDATE SET
                    target     = excluded.target,
                    max_limit  = excluded.max_limit,
                    comment    = excluded.comment,
                    updated_at = datetime(\'now\', \'+7 hours\')'
            );
            $st->execute([
                ':name'      => $name,
                ':target'    => $target,
                ':max_limit' => $maxLimit,
                ':comment'   => $comment,
            ]);
        }
    } else {
        $st = $pdo->prepare(
            'INSERT INTO queue_parents (name, target, max_limit, comment, is_default, updated_at)
             VALUES (:name, :target, :max_limit, :comment, 0, datetime(\'now\', \'+7 hours\'))
             ON CONFLICT(name) DO UPDATE SET
                target     = excluded.target,
                max_limit  = excluded.max_limit,
                comment    = excluded.comment,
                updated_at = datetime(\'now\', \'+7 hours\')'
        );
        $st->execute([
            ':name'      => $name,
            ':target'    => $target,
            ':max_limit' => $maxLimit,
            ':comment'   => $comment,
        ]);
    }

    if ($makeDefault) {
        saveDefaultQueueParent($name, $target, $maxLimit, $comment);
    }
}

function deleteDbQueueParent(int $dbId, string $name = ''): void
{
    ensureQueueParentsTable();
    $pdo = db();
    if ($dbId > 0) {
        $st = $pdo->prepare('DELETE FROM queue_parents WHERE id = :id');
        $st->execute([':id' => $dbId]);
    }
    if ($name !== '') {
        $st = $pdo->prepare('DELETE FROM queue_parents WHERE name = :name');
        $st->execute([':name' => $name]);
    }
}

function loadDbQueueParents(string $activeDefault): array
{
    $list = [];
    try {
        ensureQueueParentsTable();
        $pdo = db();

        // Auto-seed parent default dari mikrotik_devices jika belum ada di queue_parents
        if ($activeDefault !== '') {
            $chk = $pdo->prepare('SELECT id FROM queue_parents WHERE name = :n LIMIT 1');
            $chk->execute([':n' => $activeDefault]);
            if (!$chk->fetchColumn()) {
                $ins = $pdo->prepare(
                    'INSERT OR IGNORE INTO queue_parents (name, target, max_limit, comment, is_default)
                     VALUES (:n, \'0.0.0.0/0\', \'0/0\', \'Parent default dari mikrotik_devices\', 1)'
                );
                $ins->execute([':n' => $activeDefault]);
            }
        }

        $rows = $pdo->query(
            'SELECT id, name, target, max_limit, comment, is_default, updated_at
             FROM queue_parents
             ORDER BY is_default DESC, name ASC'
        )->fetchAll(PDO::FETCH_ASSOC);

        foreach ($rows as $r) {
            $name = trim((string) ($r['name'] ?? ''));
            if ($name === '') {
                continue;
            }
            $list[$name] = [
                'db_id'      => (int) ($r['id'] ?? 0),
                'name'       => $name,
                'target'     => trim((string) ($r['target'] ?? '0.0.0.0/0')),
                'max_limit'  => formatMaxLimit((string) ($r['max_limit'] ?? '')),
                'max_raw'    => trim((string) ($r['max_limit'] ?? '0/0')),
                'comment'    => trim((string) ($r['comment'] ?? '')),
                'is_default' => ($activeDefault !== '' ? $name === $activeDefault : ((int) ($r['is_default'] ?? 0) === 1)),
                'updated_at' => (string) ($r['updated_at'] ?? ''),
            ];
        }
    } catch (Throwable $e) {
        error_log('loadDbQueueParents error: ' . $e->getMessage());
    }
    return $list;
}

function loadMemberProfilesFromDb(): array
{
    try {
        return db()->query(
            "SELECT name, amount, p_simple
             FROM profiles
             WHERE type = 'member'
             ORDER BY amount ASC, name ASC"
        )->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (Throwable $e) {
        return [];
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

function normalizeWaDigits(string $phone): string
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

function buildRowInvoiceMeta(array $row): array
{
    static $monthsId = [
        1 => 'Januari', 2 => 'Februari', 3 => 'Maret', 4 => 'April',
        5 => 'Mei', 6 => 'Juni', 7 => 'Juli', 8 => 'Agustus',
        9 => 'September', 10 => 'Oktober', 11 => 'November', 12 => 'Desember',
    ];

    if (!function_exists('invoiceLoadTemplateSettings')) {
        if (!defined('INVOICE_LIB_ONLY')) {
            define('INVOICE_LIB_ONLY', true);
        }
        require_once __DIR__ . '/invoice.php';
    }
    $tpl = invoiceLoadTemplateSettings();

    $rawBrand = $tpl['inv_brand_name'] !== ''
        ? $tpl['inv_brand_name']
        : ((defined('HOTSPOT_DNS') && trim((string) HOTSPOT_DNS) !== '') ? trim((string) HOTSPOT_DNS) : 'DOiTWiFi');
    $brand    = preg_replace('/[\s@]+/', '', $rawBrand) ?: 'DOiTWiFi';
    $isPaid   = !empty($row['paid']);
    $period   = ($monthsId[(int) date('n')] ?? date('F')) . ' ' . date('Y');
    $prefix   = $isPaid ? ($tpl['inv_prefix_paid'] ?: 'KWT') : ($tpl['inv_prefix_unpaid'] ?: 'INV');
    $invNo    = !empty($row['no'])
        ? trim((string) $row['no'])
        : ($prefix . '-' . date('Ym') . '-' . strtoupper(substr(md5(($row['name'] ?? '') . '|' . ($row['date'] ?? '')), 0, 5)));

    $payload = [
        'no'     => $invNo,
        'name'   => (string) ($row['name'] ?? 'Pelanggan'),
        'host'   => (string) (($row['host'] ?? '') ?: ($row['target'] ?? '-')),
        'phone'  => (string) ($row['phone'] ?? ''),
        'due'    => (string) (($row['date'] ?? '') ?: '-'),
        'amount' => (int) ($row['amount'] ?? 0),
        'paid'   => $isPaid,
        'status' => (string) ($row['status'] ?? ($isPaid ? 'l' : 'b')),
        'seller' => trim((string) ($row['seller'] ?? '')),
        'period' => $period,
        'issued' => !empty($row['issued']) ? (string) $row['issued'] : date('Y-m-d H:i'),
    ];

    $json = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $b64  = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    $sig  = substr(hash_hmac('sha256', $b64, invoiceSigningSecret()), 0, 32);

    $scheme     = (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') ? 'https' : 'http';
    $hostHeader = $_SERVER['HTTP_HOST'] ?? 'localhost';
    $basePath   = defined('URL_INVOICE') ? URL_INVOICE : '/simple/invoice';
    $query      = 'd=' . rawurlencode($b64) . '&sig=' . rawurlencode($sig);

    $viewUrl    = $basePath . '?' . $query;
    $pdfDlUrl   = $viewUrl . '&mode=pdf&dl=1';
    $fullPdfUrl = $scheme . '://' . $hostHeader . $viewUrl . '&mode=pdf';

    $safeFile = preg_replace('/[^A-Za-z0-9\-_]+/', '_', ($isPaid ? ($prefix . '-') : ($prefix . '-')) . ($row['name'] ?? 'Pelanggan') . '-' . date('Ym')) ?? 'Invoice';
    $pdfName  = trim($safeFile, '_') . '.pdf';

    if (!function_exists('billingIpSuffix')) {
        $bsFile = __DIR__ . '/../../../../db/billing_settings.php';
        if (is_file($bsFile)) {
            require_once $bsFile;
        }
    }
    $clientHostForId = (string) (($row['host'] ?? '') ?: ($row['target'] ?? ''));
    $clientId        = function_exists('billingIpSuffix') ? billingIpSuffix($clientHostForId) : '';
    if ($clientId === '' && !empty($row['client_id'])) {
        $clientId = trim((string) $row['client_id']);
    }

    $docTitle  = $isPaid ? ($tpl['inv_title_paid'] ?: 'KWITANSI PEMBAYARAN') : ($tpl['inv_title_unpaid'] ?: 'INVOICE TAGIHAN');
    $statusLbl = $isPaid ? ($tpl['inv_tag_paid'] ?: 'LUNAS') : ($tpl['inv_tag_unpaid'] ?: 'BELUM BAYAR');

    $waMsg = "*{$docTitle} - {$brand}*\n"
        . "No: {$invNo}\n"
        . "Pelanggan: " . ($row['name'] ?? '-') . "\n"
        . ($clientId !== '' ? "ID: {$clientId}\n" : '')
        . "Periode: {$period}\n"
        . (!empty($row['date']) ? "Jatuh Tempo: {$row['date']}\n" : '')
        . "Nominal: Rp " . number_format((int) ($row['amount'] ?? 0), 0, ',', '.') . "\n"
        . "Status: {$statusLbl}\n\n"
        . ($isPaid
            ? 'Terima kasih atas pembayaran Anda. Layanan internet aktif.'
            : 'Mohon selesaikan pembayaran sebelum jatuh tempo agar layanan tetap aktif.')
        . "\n\nCek Tagihan https://info.kwhotspot.online/Tagihan"
        . ($clientId !== '' ? " Dengan ID={$clientId}" : '')
        . "\n\nUnduh PDF:\n{$fullPdfUrl}";

    return [
        'no'         => $invNo,
        'view_url'   => $viewUrl,
        'embed_url'  => $viewUrl . '&embed=1',
        'pdf_dl_url' => $pdfDlUrl,
        'pdf_name'   => $pdfName,
        'wa_digits'  => normalizeWaDigits((string) ($row['phone'] ?? '')),
        'wa_msg'     => $waMsg,
    ];
}
