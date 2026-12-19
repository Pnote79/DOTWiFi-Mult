<?php
declare(strict_types=1);

/**
 * ==========================================================================
 * billing_settings.php — Pengaturan Tagihan Pelanggan (Parent, Filter Nama, Panjang ID)
 * Path                 : db/billing_settings.php
 * Disimpan di SQLite   : storage/app.sqlite (app_settings + mikrotik_devices)
 * ==========================================================================
 */

require_once __DIR__ . '/db.php';

if (!function_exists('billingSettingsDefaults')) {
    /**
     * @return array{strip_enabled: string, strip_words: string, strip_numbers: string, id_length: int}
     */
    function billingSettingsDefaults(): array
    {
        return [
            'strip_enabled' => '1',
            'strip_words'   => '@,KWHotspot,kwhotspot.net,kwmedia,kwmedia.id',
            'strip_numbers' => '1',
            'id_length'     => 3,
        ];
    }
}

if (!function_exists('billingLoadSettings')) {
    /**
     * Muat pengaturan Tagihan dari SQLite app_settings.
     *
     * @return array{strip_enabled: string, strip_words: string, strip_numbers: string, id_length: int}
     */
    function billingLoadSettings(?PDO $pdo = null, bool $refresh = false): array
    {
        static $cache = null;
        if ($cache !== null && !$refresh) {
            return $cache;
        }

        $cfg = billingSettingsDefaults();
        try {
            $db   = $pdo ?? db();
            $cols = [];
            foreach ($db->query('PRAGMA table_info(app_settings)')->fetchAll(PDO::FETCH_ASSOC) as $c) {
                $cols[(string) ($c['name'] ?? '')] = true;
            }
            if (!empty($cols)) {
                $kCol = isset($cols['key']) ? '"key"' : (isset($cols['skey']) ? '"skey"' : '"key"');
                $vCol = isset($cols['value']) ? '"value"' : (isset($cols['sval']) ? '"sval"' : '"value"');
                $rows = $db->query(
                    "SELECT {$kCol} AS k, {$vCol} AS v FROM app_settings
                     WHERE {$kCol} IN ('billing_strip_enabled','billing_strip_words','billing_strip_numbers','billing_id_length')"
                )->fetchAll(PDO::FETCH_ASSOC);

                foreach ($rows as $r) {
                    $k = (string) ($r['k'] ?? '');
                    $v = trim((string) ($r['v'] ?? ''));
                    if ($k === 'billing_strip_enabled') {
                        $cfg['strip_enabled'] = ($v === '0') ? '0' : '1';
                    } elseif ($k === 'billing_strip_words') {
                        $cfg['strip_words'] = $v;
                    } elseif ($k === 'billing_strip_numbers') {
                        $cfg['strip_numbers'] = ($v === '0') ? '0' : '1';
                    } elseif ($k === 'billing_id_length') {
                        $len = (int) $v;
                        $cfg['id_length'] = ($len <= 0) ? 0 : max(2, min(6, $len));
                    }
                }
            }
        } catch (Throwable $e) {
            error_log('[billing_settings] load error: ' . $e->getMessage());
        }

        return $cache = $cfg;
    }
}

if (!function_exists('billingSaveSettings')) {
    /**
     * Simpan pengaturan Tagihan ke SQLite app_settings.
     *
     * @param array<string, mixed> $input
     * @return array{strip_enabled: string, strip_words: string, strip_numbers: string, id_length: int}
     */
    function billingSaveSettings(array $input, ?PDO $pdo = null): array
    {
        $db = $pdo ?? db();
        $db->exec('CREATE TABLE IF NOT EXISTS app_settings ("key" TEXT PRIMARY KEY, "value" TEXT NOT NULL DEFAULT \'\', updated_at DATETIME DEFAULT (datetime(\'now\', \'+7 hours\')))');

        $cols = [];
        foreach ($db->query('PRAGMA table_info(app_settings)')->fetchAll(PDO::FETCH_ASSOC) as $c) {
            $cols[(string) ($c['name'] ?? '')] = true;
        }
        $kCol  = isset($cols['key']) ? 'key' : (isset($cols['skey']) ? 'skey' : 'key');
        $vCol  = isset($cols['value']) ? 'value' : (isset($cols['sval']) ? 'sval' : 'value');
        $hasTs = isset($cols['updated_at']);

        $stripEnabled = ((string) ($input['strip_enabled'] ?? '1') === '0') ? '0' : '1';
        $stripNumbers = ((string) ($input['strip_numbers'] ?? '1') === '0') ? '0' : '1';
        $rawWords     = trim((string) ($input['strip_words'] ?? ''));
        $wordsClean   = implode(',', array_values(array_unique(array_filter(
            array_map('trim', preg_split('/[,;\r\n]+/', $rawWords) ?: []),
            static fn(string $w): bool => $w !== ''
        ))));

        $rawLen   = (int) ($input['id_length'] ?? 3);
        $idLength = ($rawLen <= 0) ? 0 : max(2, min(6, $rawLen));

        $pairs = [
            'billing_strip_enabled' => $stripEnabled,
            'billing_strip_words'   => $wordsClean,
            'billing_strip_numbers' => $stripNumbers,
            'billing_id_length'     => (string) $idLength,
        ];

        foreach ($pairs as $k => $v) {
            $chk = $db->prepare("SELECT COUNT(*) FROM app_settings WHERE \"{$kCol}\" = :k");
            $chk->execute([':k' => $k]);
            if ((int) $chk->fetchColumn() > 0) {
                $sql = $hasTs
                    ? "UPDATE app_settings SET \"{$vCol}\" = :v, updated_at = datetime('now', '+7 hours') WHERE \"{$kCol}\" = :k"
                    : "UPDATE app_settings SET \"{$vCol}\" = :v WHERE \"{$kCol}\" = :k";
            } else {
                $sql = $hasTs
                    ? "INSERT INTO app_settings (\"{$kCol}\", \"{$vCol}\", updated_at) VALUES (:k, :v, datetime('now', '+7 hours'))"
                    : "INSERT INTO app_settings (\"{$kCol}\", \"{$vCol}\") VALUES (:k, :v)";
            }
            $db->prepare($sql)->execute([':k' => $k, ':v' => $v]);
        }

        return billingLoadSettings($db, true);
    }
}

if (!function_exists('billingIdLength')) {
    function billingIdLength(): int
    {
        $cfg = billingLoadSettings();
        return (int) ($cfg['id_length'] ?? 3);
    }
}

if (!function_exists('billingFormatCustomerId')) {
    function billingFormatCustomerId(string|int $rawDigits): string
    {
        $digits = preg_replace('/\D+/', '', (string) $rawDigits) ?? '';
        if ($digits === '') {
            return '';
        }
        $num = (string) (int) $digits;
        $len = billingIdLength();
        if ($len <= 0) {
            return $num;
        }
        return str_pad($num, $len, '0', STR_PAD_LEFT);
    }
}

if (!function_exists('billingIpSuffix')) {
    function billingIpSuffix(string $ip): string
    {
        $ip = trim(explode('/', $ip, 2)[0]);
        if ($ip === '' || !filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
            return '';
        }
        $parts = explode('.', $ip);
        return billingFormatCustomerId((string) end($parts));
    }
}

if (!function_exists('billingCleanCustomerName')) {
    function billingCleanCustomerName(string $rawName): string
    {
        $cfg  = billingLoadSettings();
        $name = trim($rawName);
        if ($name === '') {
            return '-';
        }

        if (($cfg['strip_enabled'] ?? '1') === '1') {
            $rawWords = (string) ($cfg['strip_words'] ?? '');
            $words    = array_values(array_filter(
                array_map('trim', preg_split('/[,;\r\n]+/', $rawWords) ?: []),
                static fn(string $w): bool => $w !== ''
            ));

            // Urutkan kata terpanjang lebih dulu agar "kwmedia.id" terhapus sebelum "kwmedia" dan "@"
            usort($words, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));

            foreach ($words as $w) {
                if ($w === '@') {
                    $name = str_replace('@', '', $name);
                    continue;
                }
                $quoted = preg_quote(ltrim($w, '@'), '/');
                $name   = preg_replace('/@?' . $quoted . '/iu', '', $name) ?? $name;
            }

            if (($cfg['strip_numbers'] ?? '1') === '1') {
                $name = preg_replace('/[0-9.]+/', '', $name) ?? $name;
            }

            $name = preg_replace('/\s{2,}/', ' ', $name) ?? $name;
            $name = trim($name, " \t\n\r\0\x0B.-_");
        }

        return $name !== '' ? $name : (trim($rawName) !== '' ? trim($rawName) : '-');
    }
}
