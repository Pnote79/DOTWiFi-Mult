<?php
declare(strict_types=1);

/**
 * Klien RouterOS API (protokol binary) + lock agar akses paralel
 * (webhook & voucher) tidak saling bertabrakan.
 */

if (!function_exists('ip4')) {
    function ip4(string $value): ?string
    {
        $value = trim(explode('/', $value, 2)[0]);
        return filter_var($value, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false ? null : $value;
    }
}

if (!function_exists('routerWriteAll')) {
    function routerWriteAll($stream, string $data): void
    {
        $len = strlen($data);
        $off = 0;
        while ($off < $len) {
            $n = fwrite($stream, substr($data, $off));
            if ($n === false || $n === 0) {
                throw new RuntimeException('Gagal menulis ke RouterOS API');
            }
            $off += $n;
        }
    }
}

if (!function_exists('routerWriteWord')) {
    function routerWriteWord($stream, string $word): void
    {
        $len = strlen($word);
        if ($len < 0x80) {
            $prefix = chr($len);
        } elseif ($len < 0x4000) {
            $prefix = chr(($len >> 8) | 0x80) . chr($len & 0xff);
        } elseif ($len < 0x200000) {
            $prefix = chr(($len >> 16) | 0xc0) . chr(($len >> 8) & 0xff) . chr($len & 0xff);
        } elseif ($len < 0x10000000) {
            $prefix = chr(($len >> 24) | 0xe0) . chr(($len >> 16) & 0xff)
                    . chr(($len >> 8) & 0xff) . chr($len & 0xff);
        } else {
            $prefix = chr(0xf0) . pack('N', $len);
        }
        routerWriteAll($stream, $prefix . $word);
    }
}

if (!function_exists('routerReadExact')) {
    function routerReadExact($stream, int $length): string
    {
        $result = '';
        while (strlen($result) < $length) {
            $part = fread($stream, $length - strlen($result));
            if ($part === false || $part === '') {
                throw new RuntimeException('Gagal membaca respons RouterOS API');
            }
            $result .= $part;
        }
        return $result;
    }
}

if (!function_exists('routerReadLength')) {
    function routerReadLength($stream): int
    {
        $first = ord(routerReadExact($stream, 1));

        if (($first & 0x80) === 0) return $first;

        if (($first & 0xc0) === 0x80) {
            return (($first & 0x3f) << 8) | ord(routerReadExact($stream, 1));
        }
        if (($first & 0xe0) === 0xc0) {
            $b = routerReadExact($stream, 2);
            return (($first & 0x1f) << 16) | (ord($b[0]) << 8) | ord($b[1]);
        }
        if (($first & 0xf0) === 0xe0) {
            $b = routerReadExact($stream, 3);
            return (($first & 0x0f) << 24) | (ord($b[0]) << 16) | (ord($b[1]) << 8) | ord($b[2]);
        }
        if ($first === 0xf0) {
            $u = unpack('Nlength', routerReadExact($stream, 4));
            if ($u === false) throw new RuntimeException('Panjang data API tidak valid');
            return (int) $u['length'];
        }
        throw new RuntimeException('Panjang data API tidak valid');
    }
}

if (!function_exists('routerReadSentence')) {
    function routerReadSentence($stream): array
    {
        $words = [];
        while (true) {
            $len = routerReadLength($stream);
            if ($len === 0) return $words;
            $words[] = routerReadExact($stream, $len);
        }
    }
}

if (!function_exists('routerSendSentence')) {
    function routerSendSentence($stream, array $words): void
    {
        foreach ($words as $w) routerWriteWord($stream, (string) $w);
        routerWriteAll($stream, "\0");
    }
}

if (!function_exists('routerApiContext')) {
    /**
     * Context router aktif sementara untuk operasi multi-router (mis. webhook settlement).
     * Mengembalikan konfigurasi router aktif (override jika ada, atau konstanta global).
     */
    function routerApiContext(?array $override = null, bool $reset = false): array
    {
        static $ctx = null;
        if ($reset) {
            $ctx = null;
        } elseif ($override !== null) {
            $ctx = $override;
        }

        if (is_array($ctx) && trim((string) ($ctx['host'] ?? '')) !== '') {
            return [
                'id'              => (int) ($ctx['id'] ?? 0),
                'slug'            => (string) ($ctx['slug'] ?? ''),
                'name'            => (string) ($ctx['name'] ?? ''),
                'host'            => trim((string) ($ctx['host'] ?? '')),
                'port'            => ((int) ($ctx['port'] ?? 8728)) > 0 ? (int) ($ctx['port'] ?? 8728) : 8728,
                'username'        => (string) ($ctx['username'] ?? ''),
                'password'        => (string) ($ctx['password'] ?? ''),
                'hotspot_dns'     => (string) ($ctx['hotspot_dns'] ?? ''),
                'mt_dns'          => (string) ($ctx['mt_dns'] ?? ''),
                'queue_parent'    => (string) ($ctx['queue_parent'] ?? ''),
                'hotspot_profile' => (string) ($ctx['hotspot_profile'] ?? ''),
                'wa_admin'        => (string) ($ctx['wa_admin'] ?? ''),
                'qris_static'     => (string) ($ctx['qris_static'] ?? ''),
            ];
        }

        return [
            'id'              => defined('ROUTER_ID') ? (int) ROUTER_ID : 0,
            'slug'            => defined('ROUTER_SLUG') ? (string) ROUTER_SLUG : '',
            'name'            => defined('ROUTER_NAME') ? (string) ROUTER_NAME : '',
            'host'            => defined('ROUTER_HOST') ? trim((string) ROUTER_HOST) : '',
            'port'            => (defined('ROUTER_PORT') && (int) ROUTER_PORT > 0) ? (int) ROUTER_PORT : 8728,
            'username'        => defined('ROUTER_USER') ? (string) ROUTER_USER : '',
            'password'        => defined('ROUTER_PASS') ? (string) ROUTER_PASS : '',
            'hotspot_dns'     => defined('HOTSPOT_DNS') ? (string) HOTSPOT_DNS : '',
            'mt_dns'          => defined('MT_DNS') ? (string) MT_DNS : '',
            'queue_parent'    => defined('QUEUE_PARENT') ? (string) QUEUE_PARENT : '',
            'hotspot_profile' => defined('HOTSPOT_PROFILE') ? (string) HOTSPOT_PROFILE : '',
            'wa_admin'        => defined('ROUTER_WA_ADMIN') ? (string) ROUTER_WA_ADMIN : '',
            'qris_static'     => defined('QRIS_STATIC_STRING') ? (string) QRIS_STATIC_STRING : '',
        ];
    }
}

if (!function_exists('routerContextVal')) {
    function routerContextVal(string $key, string $fallback = ''): string
    {
        $ctx = routerApiContext();
        $val = trim((string) ($ctx[$key] ?? ''));
        return $val !== '' ? $val : $fallback;
    }
}

if (!function_exists('routerRunWith')) {
    /**
     * Jalankan callback dengan target MikroTik router spesifik (mis. saat webhook settle order Router #2).
     * @template T
     * @param ?array $routerRow Baris dari mikrotik_devices (null = tetap pakai router aktif)
     * @param callable():T $fn
     * @return T
     */
    function routerRunWith(?array $routerRow, callable $fn)
    {
        if (!is_array($routerRow) || trim((string) ($routerRow['host'] ?? '')) === '') {
            return $fn();
        }
        $prev = routerApiContext();
        routerApiContext($routerRow);
        try {
            return $fn();
        } finally {
            routerApiContext($prev);
        }
    }
}

if (!function_exists('api')) {
    /**
     * Jalankan satu perintah RouterOS API.
     * @param string[] $arguments contoh: ['=.id=*1', '=comment=abc', '?name=xyz']
     * @return array<int,array<string,string>>
     */
    function api(string $command, array $arguments = []): array
    {
        $ctx  = routerApiContext();
        $host = trim((string) ($ctx['host'] ?? ''));
        $port = ((int) ($ctx['port'] ?? 8728)) > 0 ? (int) ($ctx['port'] ?? 8728) : 8728;
        $user = (string) ($ctx['username'] ?? '');
        $pass = (string) ($ctx['password'] ?? '');

        if ($host === '') {
            throw new RuntimeException('Host RouterOS belum dikonfigurasi');
        }
        $stream = @fsockopen($host, $port, $errno, $errstr, 5);
        if ($stream === false) {
            throw new RuntimeException("RouterOS API ({$host}:{$port}) tidak dapat dijangkau: {$errstr} ({$errno})");
        }
        stream_set_timeout($stream, 5);

        try {
            routerSendSentence($stream, ['/login', '=name=' . $user, '=password=' . $pass]);
            if (!in_array('!done', routerReadSentence($stream), true)) {
                throw new RuntimeException('Login RouterOS API gagal');
            }

            routerSendSentence($stream, array_merge([$command], $arguments));

            $rows = [];
            while (true) {
                $sentence = routerReadSentence($stream);
                $type = $sentence[0] ?? '';

                if ($type === '!done') break;

                if ($type === '!trap') {
                    $message = 'RouterOS menolak perintah';
                    foreach (array_slice($sentence, 1) as $w) {
                        if (str_starts_with($w, '=message=')) {
                            $message = substr($w, strlen('=message='));
                            break;
                        }
                    }
                    throw new RuntimeException($message);
                }

                if ($type !== '!re') continue;

                $row = [];
                foreach (array_slice($sentence, 1) as $w) {
                    if (!str_starts_with($w, '=')) continue;
                    $pair = explode('=', substr($w, 1), 2);
                    $key  = $pair[0] ?? '';
                    if ($key !== '') $row[$key] = $pair[1] ?? '';
                }
                $rows[] = $row;
            }
            return $rows;
        } finally {
            fclose($stream);
        }
    }
}

if (!function_exists('withRouterLock')) {
    /**
     * Serialisasi akses ke router lewat flock (per-router agar multi-router tidak saling menunggu).
     * @template T
     * @param callable():T $fn
     * @return T
     */
    function withRouterLock(callable $fn)
    {
        $ctx   = routerApiContext();
        $rid   = (int) ($ctx['id'] ?? 0);
        $tag   = $rid > 0 ? ('_' . $rid) : ('_' . substr(md5((string) ($ctx['host'] ?? 'default')), 0, 8));
        $path  = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'kwh_router' . $tag . '.lock';
        $fh    = fopen($path, 'c');
        if ($fh === false) throw new RuntimeException('Gagal membuka lock file');

        try {
            if (!flock($fh, LOCK_EX)) throw new RuntimeException('Gagal mengunci akses router');
            return $fn();
        } finally {
            flock($fh, LOCK_UN);
            fclose($fh);
        }
    }
}