<?php
declare(strict_types=1);

/**
 * _simple_sync.php — Helper sinkronisasi Client PPPoE / Static ke Simple Queue & Tagihan Bulanan.
 * Digunakan bersama oleh simple/app/admin/mikrotik/pppoe.php dan static.php.
 */

if (!function_exists('mkDefaultQueueParent')) {
    function mkDefaultQueueParent(): string
    {
        if (defined('QUEUE_PARENT') && trim((string) QUEUE_PARENT) !== '') {
            return trim((string) QUEUE_PARENT);
        }
        try {
            $pdo = db();
            $row = $pdo->query("SELECT \"value\" FROM app_settings WHERE \"key\" = 'queue_parent' LIMIT 1")->fetchColumn();
            if (is_string($row) && trim($row) !== '') {
                return trim($row);
            }
            $row2 = $pdo->query("SELECT name FROM queue_parents WHERE is_default = 1 ORDER BY id ASC LIMIT 1")->fetchColumn();
            if (is_string($row2) && trim($row2) !== '') {
                return trim($row2);
            }
        } catch (Throwable) {
            // abaikan
        }
        return '3.PPPOE-STATIC';
    }
}

if (!function_exists('mkLoadQueueParents')) {
    /**
     * @return array<int, string>
     */
    function mkLoadQueueParents(RouterosAPI $api, string $defaultParent): array
    {
        $set = [];
        if ($defaultParent !== '') {
            $set[$defaultParent] = true;
        }
        try {
            $rows = db()->query('SELECT name FROM queue_parents ORDER BY is_default DESC, name ASC')->fetchAll(PDO::FETCH_COLUMN);
            foreach ($rows ?: [] as $n) {
                $s = trim((string) $n);
                if ($s !== '') {
                    $set[$s] = true;
                }
            }
        } catch (Throwable) {
            // abaikan
        }
        try {
            $queues = $api->comm('/queue/simple/print', ['.proplist' => 'name,parent']);
            if (is_array($queues)) {
                foreach ($queues as $q) {
                    $p = trim((string) ($q['parent'] ?? ''));
                    if ($p !== '' && strtolower($p) !== 'none') {
                        $set[$p] = true;
                    }
                }
            }
        } catch (Throwable) {
            // abaikan
        }
        return array_keys($set);
    }
}

if (!function_exists('mkNextQueueSequence')) {
    /**
     * Hitung nomor urut otomatis berikutnya dari Simple Queue pada parent tertentu.
     * Contoh: jika nomor terbesar adalah "40.TALITA-SOKA", kembalikan 41.
     */
    function mkNextQueueSequence(RouterosAPI $api, string $parent): int
    {
        $max = 0;
        $queues = $api->comm('/queue/simple/print', [
            '?parent'   => $parent,
            '.proplist' => 'name',
        ]);
        if (is_array($queues)) {
            foreach ($queues as $q) {
                $nm = trim((string) ($q['name'] ?? ''));
                if (preg_match('/^(\d+)\s*\./', $nm, $m)) {
                    $num = (int) $m[1];
                    if ($num > $max) {
                        $max = $num;
                    }
                }
            }
        }
        return $max + 1;
    }
}

if (!function_exists('mkFindSimpleByIpOrName')) {
    /**
     * Cari Simple Queue yang cocok dengan IP target atau nama client (dengan/tanpa nomor urut).
     *
     * @return array<string, mixed>|null
     */
    function mkFindSimpleByIpOrName(RouterosAPI $api, string $ip, string $name, string $parent = ''): ?array
    {
        $args = ['.proplist' => '.id,name,parent,target,max-limit,comment'];
        if ($parent !== '') {
            $args['?parent'] = $parent;
        }
        $queues = $api->comm('/queue/simple/print', $args);
        if (!is_array($queues)) {
            return null;
        }

        $ipClean   = trim(explode('/', $ip, 2)[0]);
        $nameLower = strtolower(trim($name));
        $nameStripped = strtolower(trim((string) preg_replace('/^\d+\s*\.\s*/', '', $name)));

        // Prioritas 1: cocok IP target
        if ($ipClean !== '') {
            foreach ($queues as $q) {
                $targets = array_map('trim', explode(',', (string) ($q['target'] ?? '')));
                foreach ($targets as $t) {
                    $tIp = trim(explode('/', $t, 2)[0]);
                    if ($tIp !== '' && $tIp === $ipClean) {
                        return $q;
                    }
                }
            }
        }

        // Prioritas 2: cocok nama
        if ($nameLower !== '') {
            foreach ($queues as $q) {
                $qn = strtolower(trim((string) ($q['name'] ?? '')));
                $qs = strtolower(trim((string) preg_replace('/^\d+\s*\.\s*/', '', $qn)));
                if ($qn === $nameLower || ($nameStripped !== '' && $qs === $nameStripped)) {
                    return $q;
                }
            }
        }

        return null;
    }
}

if (!function_exists('mkNormalizePriceK')) {
    /**
     * Ubah input harga Rupiah (mis. 100000) atau ribuan (mis. 100) ke format ribuan comment MikroTik.
     */
    function mkNormalizePriceK(string|int $raw): int
    {
        $digits = (int) preg_replace('/\D+/', '', (string) $raw);
        if ($digits <= 0) {
            return 100;
        }
        return $digits >= 1000 ? (int) round($digits / 1000) : $digits;
    }
}

if (!function_exists('mkNormalizeMaxLimit')) {
    function mkNormalizeMaxLimit(string $raw): string
    {
        $s = str_replace(' ', '', trim($raw));
        if ($s === '' || strtolower($s) === 'unlimited' || $s === '0' || $s === '0/0') {
            return '0/0';
        }
        return str_contains($s, '/') ? $s : ($s . '/' . $s);
    }
}

if (!function_exists('mkBuildBillingComment')) {
    function mkBuildBillingComment(
        int $priceK,
        int $totalK,
        string $dueDate,
        string $status,
        string $voucher,
        string $phone
    ): string {
        $st = strtolower(trim($status));
        if (!in_array($st, ['l', 't', 'n', 'i', 'b', '!'], true)) {
            $st = 't';
        }
        $due = trim($dueDate);
        if ($due === '' || !preg_match('/^\d{4}-\d{2}-\d{2}/', $due)) {
            $due = date('Y-m-d', strtotime('+30 days'));
        }
        $vc = str_replace('|', '/', trim($voucher));
        if ($vc === '') {
            $vc = '0';
        }
        $ph = str_replace('|', '', trim($phone));
        return implode(' | ', [$priceK, $totalK, $due, $st, $vc, $ph]);
    }
}

if (!function_exists('mkUpsertSimpleQueue')) {
    /**
     * Tambah atau perbarui Simple Queue / Tagihan Bulanan untuk client PPPoE atau Static.
     *
     * @param array<string, mixed> $opts
     * @return array{action: string, name: string, target: string, parent: string, comment: string, seq: int}
     */
    function mkUpsertSimpleQueue(RouterosAPI $api, array $opts): array
    {
        $parent = trim((string) ($opts['parent'] ?? '')) ?: mkDefaultQueueParent();
        $rawIp  = trim((string) ($opts['ip'] ?? ''));
        $ip     = trim(explode('/', $rawIp, 2)[0]);
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new RuntimeException('IP / Remote Address wajib berupa IPv4 valid untuk membuat/update Simple Queue.');
        }

        $target    = $ip . '/32';
        $baseName  = trim((string) ($opts['name'] ?? ''));
        $oldIp     = trim((string) ($opts['old_ip'] ?? $ip));
        $oldName   = trim((string) ($opts['old_name'] ?? $baseName));
        $maxLimit  = mkNormalizeMaxLimit((string) ($opts['max_limit'] ?? '0/0'));
        $priceK    = mkNormalizePriceK($opts['price'] ?? 100);
        $totalK    = trim((string) ($opts['total'] ?? '')) !== ''
            ? mkNormalizePriceK((string) $opts['total'])
            : $priceK;
        $dueDate   = trim((string) ($opts['due_date'] ?? ''));
        $status    = trim((string) ($opts['status'] ?? 't'));
        $voucher   = trim((string) ($opts['voucher'] ?? '0'));
        $phone     = trim((string) ($opts['phone'] ?? ''));
        $useSimple = !empty($opts['billing_format']);

        $existing = mkFindSimpleByIpOrName($api, $oldIp, $oldName, $parent);
        if ($existing === null && $oldIp !== $ip) {
            $existing = mkFindSimpleByIpOrName($api, $ip, $baseName, $parent);
        }

        // Tentukan nama dengan nomor urut otomatis
        $cleanBase = trim((string) preg_replace('/^\d+\s*\.\s*/', '', $baseName));
        if ($cleanBase === '') {
            $cleanBase = $ip;
        }

        if ($existing !== null) {
            $existName = trim((string) ($existing['name'] ?? ''));
            if (preg_match('/^(\d+)\s*\./', $existName, $m)) {
                $seq = (int) $m[1];
            } else {
                $seq = mkNextQueueSequence($api, $parent);
            }
            $finalName = $seq . '.' . $cleanBase;
        } else {
            $seq       = mkNextQueueSequence($api, $parent);
            $finalName = $seq . '.' . $cleanBase;
        }

        $comment = $useSimple
            ? mkBuildBillingComment($priceK, $totalK, $dueDate, $status, $voucher, $phone)
            : ($seq . '.' . $cleanBase . ($phone !== '' ? ' | ' . $phone : ''));

        if ($existing !== null && !empty($existing['.id'])) {
            $api->comm('/queue/simple/set', [
                '.id'       => (string) $existing['.id'],
                'name'      => $finalName,
                'target'    => $target,
                'parent'    => $parent,
                'max-limit' => $maxLimit,
                'comment'   => $comment,
            ]);
            return [
                'action'  => 'updated',
                'name'    => $finalName,
                'target'  => $target,
                'parent'  => $parent,
                'comment' => $comment,
                'seq'     => $seq,
            ];
        }

        $api->comm('/queue/simple/add', [
            'name'      => $finalName,
            'target'    => $target,
            'parent'    => $parent,
            'max-limit' => $maxLimit,
            'comment'   => $comment,
        ]);

        return [
            'action'  => 'added',
            'name'    => $finalName,
            'target'  => $target,
            'parent'  => $parent,
            'comment' => $comment,
            'seq'     => $seq,
        ];
    }
}

if (!function_exists('mkDeleteSimpleQueue')) {
    function mkDeleteSimpleQueue(RouterosAPI $api, string $ip, string $name, string $parent = ''): ?string
    {
        $existing = mkFindSimpleByIpOrName($api, $ip, $name, $parent);
        if ($existing !== null && !empty($existing['.id'])) {
            $qName = (string) ($existing['name'] ?? $name);
            $api->comm('/queue/simple/remove', ['.id' => (string) $existing['.id']]);
            return $qName;
        }
        return null;
    }
}
