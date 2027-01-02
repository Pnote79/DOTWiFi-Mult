<?php
declare(strict_types=1);

/**
 * Pelanggan/helpers.php — Helper MikroTik & Database untuk Portal Pelanggan.
 */

date_default_timezone_set('Asia/Jakarta');

if (!function_exists('pelangganIsUnusedComment')) {
    /**
     * Cek apakah comment voucher menandakan BELUM AKTIF (diawali "vc").
     * Contoh belum aktif: "vc", "vc-123", "vc-qr | 0812... | ...", "VC ..."
     */
    function pelangganIsUnusedComment(string $comment): bool
    {
        $c = trim($comment);
        if ($c === '') {
            return false;
        }
        // Jika comment mengandung format tanggal yang valid tanpa awalan vc -> aktif
        if (preg_match('/^vc(\b|[-_\s|])/i', $c) === 1) {
            return true;
        }
        if (strtolower($c) === 'vc') {
            return true;
        }
        return false;
    }
}

if (!function_exists('pelangganParseDateTimestamp')) {
    /**
     * Parse berbagai format tanggal MikroTik comment menjadi Unix timestamp (atau null).
     * Mendukung:
     *  - Y-m-d H:i:s / Y-m-d H:i / Y-m-d
     *  - mmm/dd/yyyy hh:mm:ss (format RouterOS, mis. dec/31/2026 23:59:59)
     *  - dd-mm-yyyy H:i / dd/mm/yyyy
     *  - Teks comment yang mengandung tanggal di dalamnya (mis. "paket | 2026-12-31 23:59")
     */
    function pelangganParseDateTimestamp(string $comment): ?int
    {
        $c = trim($comment);
        if ($c === '' || pelangganIsUnusedComment($c)) {
            return null;
        }

        // Format RouterOS: dec/31/2026 23:59:59 atau dec/31/2026
        if (preg_match('/\b([a-z]{3})\/(\d{1,2})\/(\d{4})(?:\s+(\d{1,2}:\d{2}(?::\d{2})?))?/i', $c, $m)) {
            $normalized = $m[2] . ' ' . $m[1] . ' ' . $m[3] . (!empty($m[4]) ? ' ' . $m[4] : ' 23:59:59');
            $ts = strtotime($normalized);
            if ($ts !== false) {
                return $ts;
            }
        }

        // Format ISO: 2026-12-31 23:59(:59) atau 2026-12-31
        if (preg_match('/\b(\d{4}-\d{2}-\d{2})(?:\s+(\d{1,2}:\d{2}(?::\d{2})?))?/', $c, $m)) {
            $normalized = $m[1] . ' ' . (!empty($m[2]) ? $m[2] : '23:59:59');
            $ts = strtotime($normalized);
            if ($ts !== false) {
                return $ts;
            }
        }

        // Format ID: 31-12-2026 23:59 atau 31/12/2026
        if (preg_match('/\b(\d{1,2})[-\/](\d{1,2})[-\/](\d{4})(?:\s+(\d{1,2}:\d{2}(?::\d{2})?))?/', $c, $m)) {
            $normalized = sprintf('%04d-%02d-%02d %s', (int) $m[3], (int) $m[2], (int) $m[1], !empty($m[4]) ? $m[4] : '23:59:59');
            $ts = strtotime($normalized);
            if ($ts !== false) {
                return $ts;
            }
        }

        $ts = strtotime($c);
        return ($ts !== false && $ts > 946684800) ? $ts : null; // > tahun 2000
    }
}

if (!function_exists('pelangganFormatRemaining')) {
    function pelangganFormatRemaining(int $expiryTs): string
    {
        $diff = $expiryTs - time();
        if ($diff <= 0) {
            return 'Sudah habis';
        }
        $days  = intdiv($diff, 86400);
        $hours = intdiv($diff % 86400, 3600);
        $mins  = intdiv($diff % 3600, 60);

        $parts = [];
        if ($days > 0) {
            $parts[] = $days . ' hari';
        }
        if ($hours > 0) {
            $parts[] = $hours . ' jam';
        }
        if ($days === 0 && $mins > 0) {
            $parts[] = $mins . ' menit';
        }
        return $parts !== [] ? implode(' ', $parts) : 'Kurang dari 1 menit';
    }
}

if (!function_exists('pelangganFormatBytes')) {
    function pelangganFormatBytes(int|float $bytes): string
    {
        $b = max(0.0, (float) $bytes);
        if ($b >= 1073741824) {
            return number_format($b / 1073741824, 2, ',', '.') . ' GB';
        }
        if ($b >= 1048576) {
            return number_format($b / 1048576, 1, ',', '.') . ' MB';
        }
        if ($b >= 1024) {
            return number_format($b / 1024, 0, ',', '.') . ' KB';
        }
        return (int) $b . ' B';
    }
}

if (!function_exists('pelangganFormatDuration')) {
    function pelangganFormatDuration(int $seconds): string
    {
        if ($seconds <= 0) {
            return '-';
        }
        $days  = intdiv($seconds, 86400);
        $hours = intdiv($seconds % 86400, 3600);
        $mins  = intdiv($seconds % 3600, 60);

        $parts = [];
        if ($days > 0) {
            $parts[] = $days . ' hari';
        }
        if ($hours > 0) {
            $parts[] = $hours . ' jam';
        }
        if ($days === 0 && $hours === 0 && $mins > 0) {
            $parts[] = $mins . ' menit';
        }
        return $parts !== [] ? implode(' ', $parts) : ($seconds . ' detik');
    }
}

if (!function_exists('pelangganValidityToSeconds')) {
    /**
     * Konversi string validity paket (mis. "30d", "1d", "6h", "3 jam", "1 bulan", "2w") ke detik.
     */
    function pelangganValidityToSeconds(string $validity): int
    {
        $v = strtolower(trim($validity));
        if ($v === '') {
            return 86400; // default 1 hari
        }

        $total = 0;

        if (preg_match_all('/(\d+)\s*(bulan|month|months|mo)\b/', $v, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $total += (int) $m[1] * 30 * 86400;
            }
        }
        if (preg_match_all('/(\d+)\s*(minggu|week|weeks|w)\b/', $v, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $total += (int) $m[1] * 7 * 86400;
            }
        }
        if (preg_match_all('/(\d+)\s*(hari|day|days|d)\b/', $v, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $total += (int) $m[1] * 86400;
            }
        }
        if (preg_match_all('/(\d+)\s*(jam|hour|hours|j|h)\b/', $v, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $total += (int) $m[1] * 3600;
            }
        }
        if (preg_match_all('/(\d+)\s*(menit|minute|minutes|min|mnt)\b/', $v, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $total += (int) $m[1] * 60;
            }
        }

        // Format "1m" tanpa kata "bulan"/"month" dianggap 30 hari jika > 0 dan belum terhitung,
        // atau bila format HH:MM:SS
        if ($total === 0 && preg_match('/^(\d+):(\d{2})(?::(\d{2}))?$/', $v, $m)) {
            $total = ((int) $m[1] * 3600) + ((int) $m[2] * 60) + (int) ($m[3] ?? 0);
        }
        if ($total === 0 && preg_match('/^(\d+)m$/', $v, $m)) {
            $total = (int) $m[1] * 60;
        }
        if ($total === 0 && preg_match('/^\d+$/', $v)) {
            // Angka polos: anggap hari
            $total = (int) $v * 86400;
        }

        return $total > 0 ? $total : 86400;
    }
}

if (!function_exists('pelangganIsPrivateIpv4')) {
    /**
     * Cek apakah IPv4 termasuk IP lokal/privat (RFC 1918: 10.x, 172.16-31.x, 192.168.x).
     */
    function pelangganIsPrivateIpv4(string $ip): bool
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return false;
        }
        $long = ip2long($ip);
        if ($long === false) {
            return false;
        }
        $u = sprintf('%u', $long);
        $num = (float) $u;
        // 10.0.0.0 - 10.255.255.255
        if ($num >= 167772160 && $num <= 184549375) {
            return true;
        }
        // 172.16.0.0 - 172.31.255.255
        if ($num >= 2886729728 && $num <= 2887778303) {
            return true;
        }
        // 192.168.0.0 - 192.168.255.255
        if ($num >= 3232235520 && $num <= 3232301055) {
            return true;
        }
        return false;
    }
}

if (!function_exists('pelangganIsProxyIp')) {
    /**
     * Cek apakah IPv4/IPv6 merupakan IP proxy / loopback / bridge Docker container
     * (mis. 127.0.0.1, ::1, 172.17.x.x, 172.18.x.x) sehingga tidak dianggap IP klien lokal.
     */
    function pelangganIsProxyIp(string $ip): bool
    {
        $ip = trim($ip);
        if ($ip === '127.0.0.1' || $ip === '::1') {
            return true;
        }
        return str_starts_with($ip, '172.17.')
            || str_starts_with($ip, '172.18.')
            || str_starts_with($ip, '127.');
    }
}

if (!function_exists('pelangganClientIpCandidates')) {
    /**
     * Kumpulkan kandidat IPv4 dari header HTTP/koneksi langsung (WAN/IP router klien)
     * serta parameter eksplisit ?ip= (WebRTC IP HP).
     * Urutan prioritas:
     *   1. IP lokal/privat non-proxy dari koneksi HTTP (IP WAN router di jaringan ISP)
     *   2. IP publik dari koneksi HTTP (IP WAN publik router)
     *   3. IP hint dari ?ip= / WebRTC (fallback untuk klien hotspot di balik NAT)
     * IP proxy/container Docker (127.x, 172.17.x, 172.18.x) dipisahkan agar tidak menimpa IP klien asli.
     *
     * @return array{local:string[],public:string[],http:string[],ordered:string[]}
     */
    function pelangganClientIpCandidates(string $preferredIp = ''): array
    {
        $httpSources = [
            $_SERVER['HTTP_CF_CONNECTING_IP'] ?? '',
            $_SERVER['HTTP_X_REAL_IP'] ?? '',
            $_SERVER['HTTP_X_FORWARDED_FOR'] ?? '',
            $_SERVER['HTTP_CLIENT_IP'] ?? '',
            $_SERVER['REMOTE_ADDR'] ?? '',
        ];

        $httpLocal  = [];
        $httpPublic = [];
        $hintLocal  = [];
        $hintPublic = [];
        $other      = [];
        $proxy      = [];
        $seen       = [];

        $classify = static function (string $raw, bool $isHint) use (&$httpLocal, &$httpPublic, &$hintLocal, &$hintPublic, &$other, &$proxy, &$seen): void {
            foreach (explode(',', $raw) as $part) {
                $ip = trim($part);
                if ($ip === '' || isset($seen[$ip])) {
                    continue;
                }
                if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
                    continue;
                }
                $seen[$ip] = true;
                if (pelangganIsProxyIp($ip)) {
                    $proxy[] = $ip;
                } elseif (pelangganIsPrivateIpv4($ip)) {
                    if ($isHint) {
                        $hintLocal[] = $ip;
                    } else {
                        $httpLocal[] = $ip;
                    }
                } elseif (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 | FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false) {
                    if ($isHint) {
                        $hintPublic[] = $ip;
                    } else {
                        $httpPublic[] = $ip;
                    }
                } else {
                    $other[] = $ip;
                }
            }
        };

        // Prioritas utama: IP koneksi HTTP / header proxy (IP WAN router klien, bukan IP LAN HP dari WebRTC)
        foreach ($httpSources as $raw) {
            $classify((string) $raw, false);
        }

        // Hint WebRTC (?ip=) hanya sebagai fallback setelah IP koneksi HTTP
        if ($preferredIp !== '') {
            $classify($preferredIp, true);
        }

        $httpAll = array_values(array_merge($httpLocal, $httpPublic));
        $local   = array_values(array_merge($httpLocal, $hintLocal));
        $public  = array_values(array_merge($httpPublic, $hintPublic));

        // Jangan masukkan IP proxy/container jika ada IP klien asli
        $ordered = array_values(array_merge($httpLocal, $httpPublic, $hintLocal, $hintPublic, $other));
        if ($ordered === [] && $proxy !== []) {
            $ordered = $proxy;
        }
        return [
            'local'   => $local,
            'public'  => $public,
            'http'    => $httpAll,
            'ordered' => $ordered,
        ];
    }
}

if (!function_exists('pelangganClientIp')) {
    /**
     * Ambil IP klien dengan prioritas: IP lokal/privat dulu, lalu IP publik.
     */
    function pelangganClientIp(string $preferredIp = ''): string
    {
        $cands = pelangganClientIpCandidates($preferredIp);
        if (!empty($cands['ordered'])) {
            return $cands['ordered'][0];
        }
        return trim((string) ($_SERVER['REMOTE_ADDR'] ?? ''));
    }
}

if (!function_exists('pelangganDetectClientNetwork')) {
    /**
     * Deteksi IP, MAC, Lokasi/Host, dan info perangkat HP dari MikroTik.
     * Memprioritaskan IP lokal/privat terlebih dahulu, baru IP publik (walaupun dibuka online).
     * @return array{ip:string,ip_type:string,local_ip:string,public_ip:string,mac:string,server:string,arp_comment:string,interface:string}
     */
    function pelangganDetectClientNetwork(string $ip = ''): array
    {
        $cands    = pelangganClientIpCandidates($ip);
        $localIp  = $cands['local'][0] ?? '';
        $publicIp = $cands['public'][0] ?? '';
        $primary  = $cands['ordered'][0] ?? trim($ip !== '' ? $ip : pelangganClientIp());

        $result = [
            'ip'          => $primary,
            'ip_type'     => $primary !== '' ? (pelangganIsPrivateIpv4($primary) ? 'local' : 'public') : '',
            'local_ip'    => $localIp,
            'public_ip'   => $publicIp,
            'mac'         => '',
            'server'      => '',
            'arp_comment' => '',
            'interface'   => '',
            'arp_hostname'=> '',
        ];

        $orderedIps = $cands['ordered'];
        if ($orderedIps === []) {
            return $result;
        }

        // Cari kecocokan di router berurutan: IP lokal dulu, baru IP publik
        foreach ($orderedIps as $candIp) {
            $matchedThisIp = false;

            try {
                $hosts = api('/ip/hotspot/host/print', ['?address=' . $candIp]);
                if (!empty($hosts[0])) {
                    $result['mac']    = strtoupper(trim((string) ($hosts[0]['mac-address'] ?? '')));
                    $result['server'] = trim((string) ($hosts[0]['server'] ?? ''));
                    $matchedThisIp    = true;
                }
            } catch (Throwable) {
                // abaikan
            }

            try {
                $arps = api('/ip/arp/print', ['?address=' . $candIp]);
                if (!empty($arps[0])) {
                    if ($result['mac'] === '') {
                        $result['mac'] = strtoupper(trim((string) ($arps[0]['mac-address'] ?? '')));
                    }
                    $result['arp_comment'] = trim((string) ($arps[0]['comment'] ?? ''));
                    $result['interface']   = trim((string) ($arps[0]['interface'] ?? ''));
                    $result['arp_hostname'] = trim((string) ($arps[0]['host-name'] ?? ''));
                    $matchedThisIp         = true;
                }
            } catch (Throwable) {
                // abaikan
            }

            // Cek /ip/hotspot/active sebagai tambahan deteksi MAC & server
            if ($result['mac'] === '') {
                try {
                    $actives = api('/ip/hotspot/active/print', ['?address=' . $candIp]);
                    if (!empty($actives[0])) {
                        $result['mac'] = strtoupper(trim((string) ($actives[0]['mac-address'] ?? '')));
                        if ($result['server'] === '') {
                            $result['server'] = trim((string) ($actives[0]['server'] ?? ''));
                        }
                        $matchedThisIp = true;
                    }
                } catch (Throwable) {
                    // abaikan
                }
            }

            if ($matchedThisIp) {
                $result['ip']      = $candIp;
                $result['ip_type'] = pelangganIsPrivateIpv4($candIp) ? 'local' : 'public';
                break;
            }
        }

        return $result;
    }
}

if (!function_exists('pelangganFindBoundCodeByClient')) {
    /**
     * Cari kode voucher otomatis dari IP atau MAC perangkat yang sudah terdaftar
     * di /ip/hotspot/ip-binding (prioritas MAC lalu IP lokal -> IP publik)
     * atau sesi aktif /ip/hotspot/active.
     *
     * @return array{found:bool,code:string,source:string,matched:string,detected:array,binding:?array}
     */
    function pelangganFindBoundCodeByClient(string $ip = '', string $mac = ''): array
    {
        $cands    = pelangganClientIpCandidates($ip);
        $detected = pelangganDetectClientNetwork($ip);
        $useIp    = trim((string) ($detected['ip'] ?? ''));
        $useMac   = strtoupper(trim($mac !== '' ? $mac : ($detected['mac'] ?? '')));
        if ($useMac === '00:00:00:00:00:00') {
            $useMac = '';
        }

        $detected['ip']  = $useIp;
        $detected['mac'] = $useMac;

        // Urutan IP pencarian: IP lokal dulu, lalu IP publik
        $searchIps = $cands['ordered'];
        if ($useIp !== '' && !in_array($useIp, $searchIps, true)) {
            array_unshift($searchIps, $useIp);
        }

        $isValidCode = static function (string $val): bool {
            $v = trim($val);
            return $v !== '' && strlen($v) >= 2 && strlen($v) <= 48
                && preg_match('/^[A-Za-z0-9._-]+$/', $v) === 1;
        };

        // 1. Cek /ip/hotspot/ip-binding berdasarkan MAC (prioritas utama)
        if ($useMac !== '') {
            try {
                $rows = api('/ip/hotspot/ip-binding/print', ['?mac-address=' . $useMac]);
                foreach ($rows as $row) {
                    if (($row['disabled'] ?? 'false') === 'true') {
                        continue;
                    }
                    $cmt = trim((string) ($row['comment'] ?? ''));
                    if ($isValidCode($cmt)) {
                        return [
                            'found'    => true,
                            'code'     => $cmt,
                            'source'   => 'ip-binding',
                            'matched'  => 'mac',
                            'detected' => $detected,
                            'binding'  => $row,
                        ];
                    }
                }
            } catch (Throwable) {
                // abaikan
            }
        }

        // 2. Cek /ip/hotspot/ip-binding berdasarkan IP (lokal dulu, baru publik)
        foreach ($searchIps as $candIp) {
            $ipTag = pelangganIsPrivateIpv4($candIp) ? 'ip-lokal' : 'ip-publik';
            foreach (['address', 'to-address'] as $field) {
                try {
                    $rows = api('/ip/hotspot/ip-binding/print', ['?' . $field . '=' . $candIp]);
                    foreach ($rows as $row) {
                        if (($row['disabled'] ?? 'false') === 'true') {
                            continue;
                        }
                        $cmt = trim((string) ($row['comment'] ?? ''));
                        if ($isValidCode($cmt)) {
                            $detected['ip']      = $candIp;
                            $detected['ip_type'] = pelangganIsPrivateIpv4($candIp) ? 'local' : 'public';
                            return [
                                'found'    => true,
                                'code'     => $cmt,
                                'source'   => 'ip-binding',
                                'matched'  => $ipTag,
                                'detected' => $detected,
                                'binding'  => $row,
                            ];
                        }
                    }
                } catch (Throwable) {
                    // abaikan
                }
            }
        }

        // 3. Fallback: cek sesi login aktif di /ip/hotspot/active berdasarkan MAC atau IP (lokal dulu, baru publik)
        if ($useMac !== '') {
            try {
                $rows = api('/ip/hotspot/active/print', ['?mac-address=' . $useMac]);
                foreach ($rows as $row) {
                    $u = trim((string) ($row['user'] ?? ''));
                    if ($isValidCode($u)) {
                        return [
                            'found'    => true,
                            'code'     => $u,
                            'source'   => 'hotspot-active',
                            'matched'  => 'mac',
                            'detected' => $detected,
                            'binding'  => null,
                        ];
                    }
                }
            } catch (Throwable) {
                // abaikan
            }
        }

        foreach ($searchIps as $candIp) {
            $ipTag = pelangganIsPrivateIpv4($candIp) ? 'ip-lokal' : 'ip-publik';
            try {
                $rows = api('/ip/hotspot/active/print', ['?address=' . $candIp]);
                foreach ($rows as $row) {
                    $u = trim((string) ($row['user'] ?? ''));
                    if ($isValidCode($u)) {
                        $detected['ip']      = $candIp;
                        $detected['ip_type'] = pelangganIsPrivateIpv4($candIp) ? 'local' : 'public';
                        return [
                            'found'    => true,
                            'code'     => $u,
                            'source'   => 'hotspot-active',
                            'matched'  => $ipTag,
                            'detected' => $detected,
                            'binding'  => null,
                        ];
                    }
                }
            } catch (Throwable) {
                // abaikan
            }
        }

        // 4. Fallback pelanggan bulanan: kumpulkan IP/nama sisi router (host to-address, ARP, DHCP, PPP active)
        //    lalu cocokkan ke /queue/simple (parent sesuai DB, dengan fallback leaf queue)
        $queueIps   = [];
        $queueNames = [];
        $addQIp     = static function (string $cand) use (&$queueIps): void {
            $c = trim(explode('/', $cand, 2)[0]);
            if ($c !== '' && filter_var($c, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && !in_array($c, $queueIps, true)) {
                $queueIps[] = $c;
            }
        };
        $addQName = static function (string $name) use (&$queueNames): void {
            $n = trim($name);
            if ($n !== '' && !in_array($n, $queueNames, true)) {
                $queueNames[] = $n;
            }
        };

        foreach ($searchIps as $sip) {
            $addQIp($sip);
        }

        // Hotspot host: ambil to-address / address berdasarkan MAC atau IP
        if ($useMac !== '') {
            try {
                $hosts = api('/ip/hotspot/host/print', ['?mac-address=' . $useMac]);
                foreach ($hosts as $hr) {
                    $addQIp((string) ($hr['to-address'] ?? ''));
                    $addQIp((string) ($hr['address'] ?? ''));
                }
            } catch (Throwable) {
                // abaikan
            }
        }
        foreach ($searchIps as $sip) {
            try {
                $hosts = api('/ip/hotspot/host/print', ['?address=' . $sip]);
                foreach ($hosts as $hr) {
                    $addQIp((string) ($hr['to-address'] ?? ''));
                    $addQIp((string) ($hr['address'] ?? ''));
                }
            } catch (Throwable) {
                // abaikan
            }
        }

        // ARP: jika MAC diketahui, ambil IP sisi router
        if ($useMac !== '') {
            try {
                $arps = api('/ip/arp/print', ['?mac-address=' . $useMac]);
                foreach ($arps as $ar) {
                    $addQIp((string) ($ar['address'] ?? ''));
                }
            } catch (Throwable) {
                // abaikan
            }
        }

        // DHCP Lease: jika MAC diketahui, ambil active-address/address
        if ($useMac !== '') {
            try {
                $leases = api('/ip/dhcp-server/lease/print', ['?mac-address=' . $useMac]);
                foreach ($leases as $lr) {
                    $addQIp((string) ($lr['active-address'] ?? ''));
                    $addQIp((string) ($lr['address'] ?? ''));
                }
            } catch (Throwable) {
                // abaikan
            }
        }

        // PPP Active: cocokkan berdasarkan IP atau caller-id (MAC)
        try {
            $pppRows = api('/ppp/active/print');
            foreach ($pppRows as $pr) {
                $pAddr   = trim((string) ($pr['address'] ?? ''));
                $pCaller = strtoupper(trim((string) ($pr['caller-id'] ?? '')));
                $pName   = trim((string) ($pr['name'] ?? ''));
                $ipMatch  = $pAddr !== '' && in_array($pAddr, $queueIps, true);
                $macMatch = $useMac !== '' && $pCaller !== '' && $pCaller === $useMac;
                if ($ipMatch || $macMatch) {
                    $addQIp($pAddr);
                    $addQName($pName);
                }
            }
        } catch (Throwable) {
            // abaikan
        }

        foreach ($queueIps as $candIp) {
            $ipTag = pelangganIsPrivateIpv4($candIp) ? 'ip-lokal' : 'ip-publik';
            try {
                $q = pelangganFindSimpleQueue('', $candIp);
                if ($q !== null) {
                    $qName = trim((string) ($q['name'] ?? ''));
                    $qCode = $qName !== '' ? $qName : $candIp;
                    $detected['ip']      = $candIp;
                    $detected['ip_type'] = pelangganIsPrivateIpv4($candIp) ? 'local' : 'public';
                    return [
                        'found'    => true,
                        'code'     => $qCode,
                        'source'   => 'simple-queue',
                        'matched'  => $ipTag,
                        'detected' => $detected,
                        'binding'  => null,
                    ];
                }
            } catch (Throwable) {
                // abaikan
            }
        }

        foreach ($queueNames as $candName) {
            try {
                $q = pelangganFindSimpleQueue($candName);
                if ($q !== null) {
                    $qName = trim((string) ($q['name'] ?? ''));
                    $qCode = $qName !== '' ? $qName : $candName;
                    return [
                        'found'    => true,
                        'code'     => $qCode,
                        'source'   => 'simple-queue',
                        'matched'  => 'ppp-active',
                        'detected' => $detected,
                        'binding'  => null,
                    ];
                }
            } catch (Throwable) {
                // abaikan
            }
        }

        return [
            'found'    => false,
            'code'     => '',
            'source'   => '',
            'matched'  => '',
            'detected' => $detected,
            'binding'  => null,
        ];
    }
}

if (!function_exists('pelangganFindHotspotUser')) {
    function pelangganFindHotspotUser(string $code): ?array
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }
        $rows = api('/ip/hotspot/user/print', ['?name=' . $code]);
        foreach ($rows as $row) {
            if (trim((string) ($row['name'] ?? '')) === $code) {
                return $row;
            }
        }
        return null;
    }
}

if (!function_exists('pelangganFindIpBindingByComment')) {
    function pelangganFindIpBindingByComment(string $code): ?array
    {
        $code = trim($code);
        if ($code === '') {
            return null;
        }
        $rows = api('/ip/hotspot/ip-binding/print', ['?comment=' . $code]);
        foreach ($rows as $row) {
            if (trim((string) ($row['comment'] ?? '')) === $code) {
                return $row;
            }
        }
        return null;
    }
}

if (!function_exists('pelangganFindDbProfile')) {
    function pelangganFindDbProfile(string $profileName): ?array
    {
        $needle = strtolower(trim($profileName));
        if ($needle === '' || !function_exists('getPaketFromDb')) {
            return null;
        }
        foreach (getPaketFromDb() as $p) {
            if (strtolower(trim((string) ($p['profile'] ?? ''))) === $needle) {
                return $p;
            }
            if (strtolower(trim((string) ($p['name'] ?? ''))) === $needle) {
                return $p;
            }
        }
        return null;
    }
}

if (!function_exists('pelangganBuildProfileData')) {
    /**
     * Ambil info lengkap paket dari /ip/hotspot/user/profile dan DB profiles.
     */
    function pelangganBuildProfileData(string $profileName): array
    {
        $mtProfile = null;
        if ($profileName !== '') {
            try {
                $rows = api('/ip/hotspot/user/profile/print', ['?name=' . $profileName]);
                foreach ($rows as $r) {
                    if (trim((string) ($r['name'] ?? '')) === $profileName) {
                        $mtProfile = $r;
                        break;
                    }
                }
            } catch (Throwable) {
                // abaikan
            }
        }

        $dbPkg = pelangganFindDbProfile($profileName);

        return [
            'name'         => $profileName !== '' ? $profileName : '-',
            'display_name' => trim((string) ($dbPkg['name'] ?? $profileName ?: '-')),
            'validity'     => trim((string) ($dbPkg['validity'] ?? '')),
            'amount'       => (int) ($dbPkg['amount'] ?? 0),
            'rate_limit'   => trim((string) ($mtProfile['rate-limit'] ?? '')),
            'shared_users' => trim((string) ($mtProfile['shared-users'] ?? '')),
        ];
    }
}

if (!function_exists('pelangganGetQueueParents')) {
    /**
     * Ambil daftar queue parent dari database sesuai prioritas:
     *   1. QUEUE_PARENT (dari mikrotik_devices.queue_parent router aktif)
     *   2. app_settings (key = 'queue_parent')
     *   3. tabel queue_parents (is_default DESC, name ASC)
     *
     * @return string[]
     */
    function pelangganGetQueueParents(): array
    {
        $parents = [];
        $seen    = [];
        $add     = static function (string $name) use (&$parents, &$seen): void {
            $n = trim($name);
            if ($n === '' || strtolower($n) === 'none') {
                return;
            }
            $key = strtolower($n);
            if (!isset($seen[$key])) {
                $seen[$key] = true;
                $parents[]  = $n;
            }
        };

        if (defined('QUEUE_PARENT')) {
            $add((string) QUEUE_PARENT);
        }

        if (function_exists('db')) {
            try {
                $pdo = db();
                $row = $pdo->query("SELECT \"value\" FROM app_settings WHERE \"key\" = 'queue_parent' LIMIT 1")->fetchColumn();
                if (is_string($row)) {
                    $add($row);
                }
            } catch (Throwable) {
                // abaikan
            }
            try {
                $rows = db()->query('SELECT name FROM queue_parents ORDER BY is_default DESC, name ASC')->fetchAll(PDO::FETCH_COLUMN);
                foreach ($rows ?: [] as $n) {
                    $add((string) $n);
                }
            } catch (Throwable) {
                // abaikan
            }
        }

        return $parents;
    }
}

if (!function_exists('pelangganParseQueueBilling')) {
    /**
     * Parse data tagihan & status dari comment /queue/simple.
     * Format comment: paket|tagihan|due_date|status|voucher|...|nowa
     */
    function pelangganParseQueueBilling(array $queue): array
    {
        $comment = trim((string) ($queue['comment'] ?? ''));
        $parts   = $comment === '' ? [] : array_map('trim', explode('|', $comment));

        $rawPaket   = trim((string) ($parts[0] ?? ''));
        $rawTagihan = trim((string) ($parts[1] ?? ''));
        $rawDue     = trim((string) ($parts[2] ?? ''));
        $rawStatus  = trim((string) ($parts[3] ?? ''));
        $rawVoucher = trim((string) ($parts[4] ?? ''));

        // Ambil angka/kata pertama dari paket lalu tambahkan "K" (mis. 150 -> 150K), atau cocokkan ke DB
        $paketFirst  = trim((string) (preg_split('/\s+/', $rawPaket)[0] ?? ''));
        $paketDigits = (int) preg_replace('/\D+/', '', $paketFirst);
        $paketK      = $paketDigits > 0 ? ($paketDigits . 'K') : ($paketFirst !== '' ? $paketFirst : '-');

        $tagihanDigits = (int) preg_replace('/\D+/', '', $rawTagihan);
        $amountRp      = $tagihanDigits > 0 ? $tagihanDigits * 1000 : 0;
        if ($amountRp === 0 && $paketDigits > 0) {
            $amountRp = $paketDigits * 1000;
        }
        $amountLabel = $amountRp > 0 ? 'Rp ' . number_format($amountRp, 0, ',', '.') : '-';

        // Cek DB profiles (type='member' dulu) berdasarkan nominal/nama paket
        $dbPaketName = '';
        if (function_exists('getPaketFromDb')) {
            try {
                $dbRows = getPaketFromDb('member');
                foreach ($dbRows as $dr) {
                    $dAmt = (int) ($dr['amount'] ?? 0);
                    $dName = trim((string) ($dr['name'] ?? ''));
                    if (($paketDigits > 0 && $dAmt === $paketDigits * 1000) || ($amountRp > 0 && $dAmt === $amountRp)) {
                        $dbPaketName = $dName;
                        break;
                    }
                    if ($rawPaket !== '' && strcasecmp(trim((string) ($dr['profile'] ?? '')), $rawPaket) === 0) {
                        $dbPaketName = $dName;
                        break;
                    }
                }
            } catch (Throwable) {
                // abaikan
            }
        }

        if ($paketDigits > 0) {
            $paketLabel = $dbPaketName !== '' && stripos($dbPaketName, $paketK) === false
                ? $paketK . ' · ' . $dbPaketName
                : $paketK;
        } else {
            $paketLabel = $dbPaketName !== '' ? $dbPaketName : ($rawPaket !== '' ? $rawPaket : '-');
        }

        $statusNorm = strtolower($rawStatus);
        $isPaid     = in_array($statusNorm, ['l', 'lunas', 'paid'], true);
        if ($statusNorm === 'l' || $statusNorm === 'lunas' || $statusNorm === 'paid') {
            $statusKey   = 'lunas';
            $statusLabel = 'Lunas';
        } elseif ($statusNorm === 't') {
            $statusKey   = 'tertunda';
            $statusLabel = 'Tertunda';
        } elseif ($statusNorm === '!') {
            $statusKey   = 'peringatan';
            $statusLabel = 'Peringatan';
        } elseif ($statusNorm === 'i') {
            $statusKey   = 'isolir';
            $statusLabel = 'Isolir';
        } elseif ($statusNorm === 'b' || $statusNorm === '') {
            $statusKey   = 'belum_bayar';
            $statusLabel = 'Belum Bayar';
        } else {
            $statusKey   = 'belum_bayar';
            $statusLabel = strtoupper($rawStatus);
        }

        $dueTs = $rawDue !== '' ? strtotime($rawDue) : false;
        $jatuhTempo = ($dueTs !== false && $dueTs > 0) ? date('d M Y', $dueTs) : ($rawDue !== '' ? $rawDue : '-');

        // Cari IP utama dari target
        $mainIp  = '';
        $targets = array_values(array_filter(array_map('trim', explode(',', (string) ($queue['target'] ?? '')))));
        foreach ($targets as $t) {
            $cand = trim(explode('/', $t, 2)[0]);
            if (filter_var($cand, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                $mainIp = $cand;
                break;
            }
        }

        // Cari No WA di bagian comment mana pun
        $nowa = '';
        foreach ($parts as $p) {
            $d = preg_replace('/\D+/', '', (string) $p) ?? '';
            if (preg_match('/^(0|62)?8[0-9]{7,13}$/', $d) === 1) {
                $nowa = $p;
                break;
            }
        }

        $bytesPair = explode('/', (string) ($queue['bytes'] ?? '0/0'));
        $bytesIn   = (float) ($bytesPair[0] ?? 0);
        $bytesOut  = (float) ($bytesPair[1] ?? 0);
        $bytesUsed = $bytesIn + $bytesOut;

        $qName = trim((string) ($queue['name'] ?? ''));
        if (function_exists('billingCleanCustomerName')) {
            $cleanName = billingCleanCustomerName($qName);
        } else {
            $tmp = preg_replace('/@?(?:kwhotspot\.net|kwmedia\.id|kwhotspot|kwmedia)/iu', '', $qName) ?? $qName;
            $tmp = str_replace('@', '', $tmp);
            $tmp = preg_replace('/^[0-9.\s_-]+/', '', $tmp) ?? $tmp;
            $tmp = preg_replace('/\s{2,}/', ' ', $tmp) ?? $tmp;
            $cleanName = trim($tmp, " \t\n\r\0\x0B.-_");
        }

        // ID pelanggan = 3 angka terakhir IP (sesuai billing_settings DB)
        $customerId = '';
        if ($mainIp !== '') {
            if (function_exists('billingIpSuffix')) {
                $customerId = billingIpSuffix($mainIp);
            } else {
                $octs = explode('.', $mainIp);
                $last = (int) end($octs);
                $customerId = str_pad((string) $last, 3, '0', STR_PAD_LEFT);
            }
        }

        return [
            'found'        => true,
            'queue_id'     => (string) ($queue['.id'] ?? ''),
            'name'         => $qName,
            'clean_name'   => $cleanName !== '' ? $cleanName : $qName,
            'customer_id'  => $customerId,
            'parent'       => trim((string) ($queue['parent'] ?? '')),
            'target'       => trim((string) ($queue['target'] ?? '')),
            'ip'           => $mainIp,
            'paket'        => $paketLabel,
            'paket_k'      => $paketK,
            'paket_raw'    => $rawPaket,
            'amount_rp'    => $amountRp,
            'amount_label' => $amountLabel,
            'due_date'     => $rawDue,
            'due_ts'       => ($dueTs !== false && $dueTs > 0) ? $dueTs : null,
            'jatuh_tempo'  => $jatuhTempo,
            'status'       => $rawStatus,
            'status_key'   => $statusKey,
            'status_label' => $statusLabel,
            'paid'         => $isPaid,
            'voucher'      => $rawVoucher,
            'nowa'         => $nowa,
            'max_limit'    => trim((string) ($queue['max-limit'] ?? '')),
            'bytes_in'     => $bytesIn,
            'bytes_out'    => $bytesOut,
            'bytes_used'   => $bytesUsed,
            'comment'      => $comment,
        ];
    }
}

if (!function_exists('pelangganFindSimpleQueue')) {
    /**
     * Cari entri /queue/simple di dalam parent yang terdaftar di database.
     * Mencocokkan berdasarkan:
     *   1. Nama queue (exact / clean name, case-insensitive)
     *   2. Target IPv4 (jika $ip tersedia atau $code adalah IPv4)
     *   3. Bagian comment (kode voucher, dll.)
     *   4. No WA di comment (jika $code >= 8 digit)
     *   5. Akhiran oktet IP / ID pelanggan (jika $code numerik pendek)
     */
    function pelangganFindSimpleQueue(string $code, string $ip = ''): ?array
    {
        $code = trim($code);
        $ip   = trim($ip);
        if ($code === '' && $ip === '') {
            return null;
        }

        $parents = pelangganGetQueueParents();
        $parentSet = [];
        foreach ($parents as $p) {
            $parentSet[strtolower(trim($p))] = true;
        }

        try {
            $queues = api('/queue/simple/print');
        } catch (Throwable) {
            return null;
        }
        if (!is_array($queues) || $queues === []) {
            return null;
        }

        $allQueues = $queues;

        // Filter sesuai queue parent di DB (jika DB memiliki konfigurasi parent)
        $scopedQueues = $allQueues;
        if ($parentSet !== []) {
            $filtered = [];
            foreach ($allQueues as $q) {
                $qp = strtolower(trim((string) ($q['parent'] ?? '')));
                if ($qp !== '' && isset($parentSet[$qp])) {
                    $filtered[] = $q;
                }
            }
            $scopedQueues = $filtered;
        }

        $codeLower = strtolower($code);
        $targetIp  = $ip !== '' ? $ip : (filter_var($code, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false ? $code : '');

        $digits   = preg_replace('/\D+/', '', $code) ?? '';
        $isWaLike = strlen($digits) >= 8;
        $needleWa = $digits;
        if (str_starts_with($needleWa, '62')) {
            $needleWa = substr($needleWa, 2);
        } elseif (str_starts_with($needleWa, '0')) {
            $needleWa = substr($needleWa, 1);
        }

        $idSuffix = '';
        if ($digits !== '' && strlen($digits) <= 4 && preg_match('/^\d+$/', $code) === 1) {
            $idSuffix = function_exists('billingFormatCustomerId')
                ? billingFormatCustomerId($digits)
                : ltrim($digits, '0');
            if ($idSuffix === '') {
                $idSuffix = '0';
            }
        }

        $matchInList = static function (array $list, bool $leafOnly) use ($codeLower, $targetIp, $isWaLike, $needleWa, $idSuffix, $parentSet): ?array {
            foreach ($list as $q) {
                $qName      = trim((string) ($q['name'] ?? ''));
                $qNameLower = strtolower($qName);
                if ($leafOnly) {
                    if ($qNameLower === '0.global' || isset($parentSet[$qNameLower])) {
                        continue;
                    }
                }
                $cleanLower = function_exists('billingCleanCustomerName')
                    ? strtolower(trim(billingCleanCustomerName($qName)))
                    : $qNameLower;

                // 1. Cocok nama queue
                if ($codeLower !== '' && ($qNameLower === $codeLower || $cleanLower === $codeLower)) {
                    return $q;
                }

                // 2. Cocok target IPv4
                $targets = array_values(array_filter(array_map('trim', explode(',', (string) ($q['target'] ?? '')))));
                $qIps    = [];
                foreach ($targets as $t) {
                    if ($leafOnly && str_contains($t, '/') && !str_ends_with($t, '/32')) {
                        continue;
                    }
                    $candIp = trim(explode('/', $t, 2)[0]);
                    if (filter_var($candIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
                        $qIps[] = $candIp;
                    }
                }
                if ($targetIp !== '' && in_array($targetIp, $qIps, true)) {
                    return $q;
                }

                // 3. Cocok bagian comment (mis. voucher / kode)
                $comment = trim((string) ($q['comment'] ?? ''));
                $parts   = $comment === '' ? [] : array_map('trim', explode('|', $comment));
                if ($codeLower !== '') {
                    foreach ($parts as $part) {
                        if (strtolower($part) === $codeLower) {
                            return $q;
                        }
                    }
                }

                // 4. Cocok No WA
                if ($isWaLike && $needleWa !== '') {
                    $tail = strlen($needleWa) >= 8 ? substr($needleWa, -8) : $needleWa;
                    foreach ($parts as $part) {
                        $pd = preg_replace('/\D+/', '', $part) ?? '';
                        if (strlen($pd) >= 8) {
                            $pn = $pd;
                            if (str_starts_with($pn, '62')) {
                                $pn = substr($pn, 2);
                            } elseif (str_starts_with($pn, '0')) {
                                $pn = substr($pn, 1);
                            }
                            if ($pn === $needleWa || substr($pd, -8) === $tail) {
                                return $q;
                            }
                        }
                    }
                }

                // 5. Cocok ID pelanggan (oktet terakhir IP)
                if ($idSuffix !== '' && $qIps !== []) {
                    foreach ($qIps as $qip) {
                        $oct = explode('.', $qip)[3] ?? '';
                        $fmt = function_exists('billingFormatCustomerId')
                            ? billingFormatCustomerId($oct)
                            : ltrim($oct, '0');
                        if ($fmt === $idSuffix) {
                            return $q;
                        }
                    }
                }
            }
            return null;
        };

        // Prioritas 1: cari di dalam queue parent sesuai DB
        $matched = $scopedQueues !== [] ? $matchInList($scopedQueues, false) : null;
        if ($matched !== null) {
            return $matched;
        }

        // Prioritas 2 (fallback): cari di leaf queue lain (non-parent, target /32) bila parent DB kosong/berbeda
        if ($parentSet !== [] && $targetIp !== '') {
            return $matchInList($allQueues, true);
        }

        return null;
    }
}

if (!function_exists('pelangganBuildDashboard')) {
    /**
     * Susun data lengkap dashboard pelanggan dari MikroTik RouterOS.
     * Sumber data:
     *   - user       : /ip/hotspot/user, fallback /ip/hotspot/ip-binding, fallback /queue/simple (parent sesuai DB)
     *   - status     : aktif (comment tanpa "vc" atau sudah tanggal) / belum aktif (comment diawali "vc")
     *   - masa aktif : comment /ip/hotspot/user (atau jatuh tempo /queue/simple)
     *   - paket      : /ip/hotspot/user/profile (+ tabel profiles DB) atau paket /queue/simple
     *   - ip/lokasi  : /ip/hotspot/host (atau target/parent /queue/simple)
     *   - hp         : /ip/arp (host-name/hostname) -> fallback /ip/dhcp-server/lease (host-name)
     *   - kuota      : /ip/hotspot/user (+ /ip/hotspot/active) atau bytes /queue/simple
     *   - tagihan    : /queue/simple (parent sesuai DB) untuk nominal tagihan & status bayar
     */
    function pelangganBuildDashboard(string $code, string $hintIp = ''): ?array
    {
        $code   = trim($code);
        $hintIp = trim($hintIp);
        if ($code === '') {
            return null;
        }

        $user        = pelangganFindHotspotUser($code);
        $binding     = null;
        $simpleQueue = null;

        if ($user === null) {
            $binding = pelangganFindIpBindingByComment($code);
        }

        // Cari di /queue/simple (parent sesuai DB, fallback leaf queue) jika belum ketemu di hotspot/binding
        if ($user === null && $binding === null) {
            $simpleQueue = pelangganFindSimpleQueue($code, $hintIp);
            if ($simpleQueue === null) {
                return null;
            }
        }

        // Ambil sesi aktif (/ip/hotspot/active)
        $active = null;
        if ($user !== null || $binding !== null) {
            try {
                $actRows = api('/ip/hotspot/active/print', ['?user=' . $code]);
                foreach ($actRows as $r) {
                    if (trim((string) ($r['user'] ?? '')) === $code) {
                        $active = $r;
                        break;
                    }
                }
            } catch (Throwable) {
                // abaikan
            }
        }

        // Ambil host (/ip/hotspot/host) — prioritas: comment=$code, lalu mac, lalu ip
        $host = null;
        try {
            $hostByCmt = api('/ip/hotspot/host/print', ['?comment=' . $code]);
            foreach ($hostByCmt as $r) {
                if (trim((string) ($r['comment'] ?? '')) === $code) {
                    $host = $r;
                    break;
                }
            }
            if ($host === null) {
                $lookupMac = strtoupper(trim((string) (
                    $active['mac-address']
                    ?? $user['mac-address']
                    ?? $binding['mac-address']
                    ?? ''
                )));
                if ($lookupMac !== '' && $lookupMac !== '00:00:00:00:00:00') {
                    $hostByMac = api('/ip/hotspot/host/print', ['?mac-address=' . $lookupMac]);
                    if (!empty($hostByMac[0])) {
                        $host = $hostByMac[0];
                    }
                }
            }
            if ($host === null) {
                $lookupIp = trim((string) (
                    $active['address']
                    ?? $binding['address']
                    ?? ''
                ));
                if ($lookupIp !== '') {
                    $hostByIp = api('/ip/hotspot/host/print', ['?address=' . $lookupIp]);
                    if (!empty($hostByIp[0])) {
                        $host = $hostByIp[0];
                    }
                }
            }
        } catch (Throwable) {
            // abaikan
        }

        $ip  = trim((string) ($host['address'] ?? $active['address'] ?? $binding['address'] ?? ''));
        $mac = strtoupper(trim((string) (
            $host['mac-address']
            ?? $active['mac-address']
            ?? $user['mac-address']
            ?? $binding['mac-address']
            ?? ''
        )));
        if ($mac === '00:00:00:00:00:00') {
            $mac = '';
        }

        // Jika belum dicari atau belum ketemu di /queue/simple, cari lagi dengan menyertakan IP dari host/active/binding
        if ($simpleQueue === null) {
            $simpleQueue = pelangganFindSimpleQueue($code, $ip);
        }

        $tagihan = $simpleQueue !== null ? pelangganParseQueueBilling($simpleQueue) : null;
        if ($ip === '' && $tagihan !== null && $tagihan['ip'] !== '') {
            $ip = $tagihan['ip'];
        }

        // Jika masih belum punya host tetapi sekarang kita punya IP dari simple queue, cek host & arp
        if ($host === null && $ip !== '') {
            try {
                $hostByIp = api('/ip/hotspot/host/print', ['?address=' . $ip]);
                if (!empty($hostByIp[0])) {
                    $host = $hostByIp[0];
                    if ($mac === '') {
                        $mac = strtoupper(trim((string) ($host['mac-address'] ?? '')));
                    }
                }
            } catch (Throwable) {
                // abaikan
            }
        }

        // Ambil HP / perangkat dari /ip/arp
        $arp = null;
        try {
            if ($ip !== '') {
                $arpRows = api('/ip/arp/print', ['?address=' . $ip]);
                if (!empty($arpRows[0])) {
                    $arp = $arpRows[0];
                }
            }
            if ($arp === null && $mac !== '') {
                $arpRows = api('/ip/arp/print', ['?mac-address=' . $mac]);
                if (!empty($arpRows[0])) {
                    $arp = $arpRows[0];
                }
            }
        } catch (Throwable) {
            // abaikan
        }

        if ($arp !== null) {
            if ($ip === '') {
                $ip = trim((string) ($arp['address'] ?? ''));
            }
            if ($mac === '') {
                $mac = strtoupper(trim((string) ($arp['mac-address'] ?? '')));
            }
        }

        // Comment & Status
        $isBindingOnly = ($user === null && $binding !== null);
        $isQueueOnly   = ($user === null && $binding === null && $tagihan !== null);
        $comment       = trim((string) ($user['comment'] ?? $binding['comment'] ?? ($tagihan['comment'] ?? '')));
        $isDisabled    = $user !== null && (($user['disabled'] ?? 'false') === 'true');
        $expiryTs      = $isQueueOnly ? ($tagihan['due_ts'] ?? null) : pelangganParseDateTimestamp($comment);
        $isUnused      = $user !== null && $expiryTs === null && pelangganIsUnusedComment($comment);

        if ($isQueueOnly) {
            $statusLabel = $tagihan['status_label'];
            if ($tagihan['paid']) {
                $statusKey = 'aktif';
                $isActive  = true;
            } elseif (in_array($tagihan['status_key'], ['isolir', 'peringatan'], true)) {
                $statusKey = 'expired';
                $isActive  = false;
            } else {
                $statusKey = 'belum_aktif';
                $isActive  = false;
            }
        } elseif ($isBindingOnly) {
            $statusKey   = 'binding';
            $statusLabel = 'Aktif (Binding)';
            $isActive    = true;
        } elseif ($isDisabled) {
            $statusKey   = 'nonaktif';
            $statusLabel = 'Nonaktif';
            $isActive    = false;
        } elseif ($isUnused) {
            $statusKey   = 'belum_aktif';
            $statusLabel = 'Belum Aktif';
            $isActive    = false;
        } elseif ($expiryTs !== null && $expiryTs < time()) {
            $statusKey   = 'expired';
            $statusLabel = 'Masa Aktif Habis';
            $isActive    = false;
        } else {
            // Comment tanpa "vc" atau sudah tanggal => Aktif
            $statusKey   = 'aktif';
            $statusLabel = 'Aktif';
            $isActive    = true;
        }

        // Masa aktif display
        if ($isQueueOnly) {
            $masaAktifDisplay = $tagihan['jatuh_tempo'] !== '-'
                ? 'Jatuh Tempo: ' . $tagihan['jatuh_tempo']
                : 'Tagihan Bulanan';
            if ($expiryTs !== null) {
                $remainingLabel = $expiryTs >= time()
                    ? pelangganFormatRemaining($expiryTs)
                    : ($tagihan['paid'] ? 'Sudah Lunas' : 'Lewat jatuh tempo');
            } else {
                $remainingLabel = $tagihan['status_label'];
            }
        } elseif ($isUnused) {
            $masaAktifDisplay = 'Belum dimulai (siap dipakai)';
            $remainingLabel   = '-';
        } elseif ($expiryTs !== null) {
            $masaAktifDisplay = date('d M Y, H:i', $expiryTs) . ' WIB';
            $remainingLabel   = pelangganFormatRemaining($expiryTs);
        } elseif ($isBindingOnly) {
            $masaAktifDisplay = 'Terhubung via IP-Binding';
            $remainingLabel   = '-';
        } else {
            $masaAktifDisplay = $comment !== '' ? $comment : 'Mengikuti profil';
            $remainingLabel   = '-';
        }

        // Paket dari /ip/hotspot/user/profile atau /queue/simple
        if ($isQueueOnly) {
            $paket = [
                'name'         => $tagihan['paket'] !== '-' ? $tagihan['paket'] : $tagihan['name'],
                'display_name' => $tagihan['paket'] !== '-' ? $tagihan['paket'] : $tagihan['name'],
                'validity'     => 'Bulanan',
                'amount'       => $tagihan['amount_rp'],
                'rate_limit'   => $tagihan['max_limit'],
                'shared_users' => '',
            ];
        } else {
            $profileName = trim((string) ($user['profile'] ?? $active['profile'] ?? ''));
            $paket       = pelangganBuildProfileData($profileName);
        }

        // IP / Lokasi dari /ip/hotspot/host (hindari menampilkan nama parent internal queue ke pelanggan)
        $lokasiServer = trim((string) ($host['server'] ?? $active['server'] ?? $user['server'] ?? ''));
        if ($lokasiServer === '' && $isQueueOnly) {
            $lokasiServer = 'Bulanan';
        }
        $ipLokasiText = $ip !== ''
            ? ($lokasiServer !== '' && $lokasiServer !== 'all' ? "{$ip} · {$lokasiServer}" : $ip)
            : ($lokasiServer !== '' ? $lokasiServer : 'Belum terdeteksi');

        // HP / Perangkat: prioritas /ip/dhcp-server/lease (active host-name / host-name), fallback /ip/arp (host-name / hostname)
        $arpHostname  = trim((string) ($arp['host-name'] ?? $arp['hostname'] ?? ''));
        $arpComment   = trim((string) ($arp['comment'] ?? ''));
        $arpInterface = trim((string) ($arp['interface'] ?? ''));
        $dhcpHostname = '';
        if (!$isQueueOnly && ($ip !== '' || $mac !== '')) {
            $leaseQueries = [];
            if ($ip !== '') {
                $leaseQueries[] = ['?active-address=' . $ip];
            }
            if ($mac !== '') {
                $leaseQueries[] = ['?active-mac-address=' . $mac];
            }
            if ($ip !== '') {
                $leaseQueries[] = ['?address=' . $ip];
            }
            if ($mac !== '') {
                $leaseQueries[] = ['?mac-address=' . $mac];
            }

            try {
                $fallbackLeaseHn = '';
                foreach ($leaseQueries as $q) {
                    $leaseRows = api('/ip/dhcp-server/lease/print', $q);
                    foreach ($leaseRows as $lr) {
                        $hn = trim((string) ($lr['active-host-name'] ?? $lr['host-name'] ?? ''));
                        if ($hn === '') {
                            continue;
                        }
                        $status = strtolower(trim((string) ($lr['status'] ?? '')));
                        if ($status === 'bound' || !empty($lr['active-address']) || !empty($lr['active-mac-address'])) {
                            $dhcpHostname = $hn;
                            break 2;
                        }
                        if ($fallbackLeaseHn === '') {
                            $fallbackLeaseHn = $hn;
                        }
                    }
                }
                if ($dhcpHostname === '' && $fallbackLeaseHn !== '') {
                    $dhcpHostname = $fallbackLeaseHn;
                }
            } catch (Throwable) {
                // abaikan
            }
        }
        $hpDisplay = $isQueueOnly
            ? $tagihan['clean_name']
            : ($dhcpHostname !== ''
                ? $dhcpHostname
                : ($arpHostname !== ''
                    ? $arpHostname
                    : ($arpComment !== ''
                        ? $arpComment
                        : ($mac !== '' ? $mac : ($arpInterface !== '' ? $arpInterface : 'Belum terdeteksi')))));

        // Kuota / Trafik dari /ip/hotspot/user + sesi aktif + /queue/simple bytes
        if ($isQueueOnly) {
            $bytesUsed    = (float) $tagihan['bytes_used'];
            $bytesLimit   = 0.0;
            $bytesRem     = null;
            $kuotaPct     = null;
            $kuotaDisplay = $bytesUsed > 0 ? pelangganFormatBytes($bytesUsed) : 'Unlimited';
            $kuotaSub     = $bytesUsed > 0 ? 'Total pemakaian data' : 'Unlimited tanpa batas kuota';
        } else {
            $userBytes   = (float) ($user['bytes-in'] ?? 0) + (float) ($user['bytes-out'] ?? 0);
            $activeBytes = (float) ($active['bytes-in'] ?? 0) + (float) ($active['bytes-out'] ?? 0);
            $queueBytes  = $tagihan !== null ? max(0.0, (float) ($tagihan['bytes_used'] ?? 0)) : 0.0;
            $bytesUsed   = $userBytes + $activeBytes + $queueBytes;
            $bytesLimit  = (float) ($user['limit-bytes-total'] ?? 0);
            if ($bytesLimit > 0) {
                $bytesRem = max(0.0, $bytesLimit - $bytesUsed);
                $kuotaPct = (int) min(100, round(($bytesUsed / $bytesLimit) * 100));
                $kuotaDisplay = pelangganFormatBytes($bytesRem) . ' / ' . pelangganFormatBytes($bytesLimit);
                $kuotaSub     = 'Terpakai ' . pelangganFormatBytes($bytesUsed) . ' (' . $kuotaPct . '%)';
            } elseif ($isBindingOnly) {
                $bytesRem     = null;
                $kuotaPct     = null;
                $kuotaDisplay = $bytesUsed > 0 ? pelangganFormatBytes($bytesUsed) : 'Unlimited';
                $kuotaSub     = 'IP-Binding';
            } else {
                $bytesRem     = null;
                $kuotaPct     = null;
                $kuotaDisplay = $bytesUsed > 0 ? pelangganFormatBytes($bytesUsed) : 'Unlimited';
                $kuotaSub     = $bytesUsed > 0 ? 'Terpakai ' . pelangganFormatBytes($bytesUsed) : 'Belum ada pemakaian';
            }
        }

        $uptime = trim((string) ($active['uptime'] ?? $user['uptime'] ?? ''));

        $displayCode = $isQueueOnly && $tagihan['clean_name'] !== ''
            ? $tagihan['clean_name']
            : $code;

        return [
            'code'              => $displayCode,
            'source'            => $isQueueOnly ? 'simple-queue' : ($isBindingOnly ? 'ip-binding' : 'hotspot-user'),
            'status_key'        => $statusKey,
            'status_label'      => $statusLabel,
            'is_active'         => $isActive,
            'is_unused'         => $isUnused,
            'is_online'         => $active !== null,
            'is_disabled'       => $isDisabled,
            'comment'           => $comment,
            'expiry_ts'         => $expiryTs,
            'masa_aktif'        => $masaAktifDisplay,
            'remaining'         => $remainingLabel,
            'paket'             => $paket,
            'ip'                => $ip !== '' ? $ip : '-',
            'customer_id'       => $tagihan !== null ? (string) ($tagihan['customer_id'] ?? '') : '',
            'lokasi'            => $lokasiServer !== '' ? $lokasiServer : '-',
            'ip_lokasi'         => $ipLokasiText,
            'mac'               => $mac !== '' ? $mac : '-',
            'hp'                => $hpDisplay,
            'arp_hostname'      => $arpHostname,
            'dhcp_hostname'     => $dhcpHostname,
            'arp_comment'       => $arpComment,
            'arp_interface'     => $arpInterface,
            'kuota'             => $kuotaDisplay,
            'kuota_sub'         => $kuotaSub,
            'kuota_pct'         => $kuotaPct,
            'bytes_used'        => $bytesUsed,
            'bytes_limit'       => $bytesLimit,
            'bytes_remaining'   => $bytesRem,
            'uptime'            => $uptime !== '' ? $uptime : '-',
            'tagihan'           => $tagihan,
        ];
    }
}

if (!function_exists('pelangganExtendUserComment')) {
    /**
     * Tambahkan durasi ($extendSeconds) ke comment /ip/hotspot/user.
     * Jika comment sudah berupa tanggal di masa depan, ditambahkan dari tanggal tersebut.
     * Jika comment kosong / vc / sudah lewat, ditambahkan dari waktu sekarang (WIB).
     *
     * @return array{code:string,old_comment:string,new_comment:string,expiry_ts:int,added_label:string}
     */
    function pelangganExtendUserComment(string $code, int $extendSeconds): array
    {
        $code = trim($code);
        if ($code === '') {
            throw new InvalidArgumentException('Kode voucher kosong.');
        }
        if ($extendSeconds < 60) {
            throw new InvalidArgumentException('Durasi perpanjangan tidak valid.');
        }

        $user = pelangganFindHotspotUser($code);
        if ($user === null) {
            // Jika pelanggan login via IP-binding, buatkan user hotspot dengan comment masa aktif
            $newTs  = time() + $extendSeconds;
            $newDue = date('Y-m-d H:i', $newTs);
            $prof   = (defined('HOTSPOT_PROFILE') && trim((string) HOTSPOT_PROFILE) !== '')
                ? trim((string) HOTSPOT_PROFILE)
                : 'default';

            api('/ip/hotspot/user/add', [
                '=name=' . $code,
                '=password=' . $code,
                '=profile=' . $prof,
                '=comment=' . $newDue,
            ]);

            return [
                'code'        => $code,
                'old_comment' => '',
                'new_comment' => $newDue,
                'expiry_ts'   => $newTs,
                'added_label' => pelangganFormatDuration($extendSeconds),
            ];
        }

        $oldComment = trim((string) ($user['comment'] ?? ''));
        $oldTs      = pelangganParseDateTimestamp($oldComment);
        $baseTs     = ($oldTs !== null && $oldTs > time()) ? $oldTs : time();
        $newTs      = $baseTs + $extendSeconds;
        $newDue     = date('Y-m-d H:i', $newTs);

        $setArgs = [
            '=.id=' . (string) $user['.id'],
            '=comment=' . $newDue,
        ];
        // Aktifkan kembali jika sebelumnya disabled
        if (($user['disabled'] ?? 'false') === 'true') {
            $setArgs[] = '=disabled=no';
        }

        api('/ip/hotspot/user/set', $setArgs);

        return [
            'code'        => $code,
            'old_comment' => $oldComment,
            'new_comment' => $newDue,
            'expiry_ts'   => $newTs,
            'added_label' => pelangganFormatDuration($extendSeconds),
        ];
    }
}

if (!function_exists('pelangganRedeemSellerVoucher')) {
    /**
     * Gunakan voucher dari seller (belum aktif / comment diawali "vc") untuk menambah masa aktif
     * user pelanggan yang sedang login. Voucher seller langsung dicatat ke income_logs (terpakai)
     * dan dihapus dari /ip/hotspot/user MikroTik agar tidak bisa dipakai ulang.
     */
    function pelangganRedeemSellerVoucher(string $targetCode, string $sellerCode): array
    {
        $targetCode = trim($targetCode);
        $sellerCode = trim($sellerCode);

        if ($targetCode === '' || $sellerCode === '') {
            throw new InvalidArgumentException('Kode voucher tidak boleh kosong.');
        }
        if (strcasecmp($targetCode, $sellerCode) === 0) {
            throw new RuntimeException('Kode voucher perpanjangan tidak boleh sama dengan kode yang sedang digunakan.');
        }

        $sellerUser = pelangganFindHotspotUser($sellerCode);
        if ($sellerUser === null) {
            throw new RuntimeException('Kode voucher seller tidak ditemukan di router.');
        }
        if (($sellerUser['disabled'] ?? 'false') === 'true') {
            throw new RuntimeException('Voucher seller ini sudah tidak aktif / sudah digunakan.');
        }

        $sellerComment = trim((string) ($sellerUser['comment'] ?? ''));
        if (!pelangganIsUnusedComment($sellerComment)) {
            throw new RuntimeException('Voucher seller ini sudah terpakai atau bukan voucher baru.');
        }

        $profileName = trim((string) ($sellerUser['profile'] ?? ''));
        $dbPkg       = pelangganFindDbProfile($profileName);
        $validity    = trim((string) ($dbPkg['validity'] ?? ''));
        if ($validity === '') {
            // Fallback coba ekstrak durasi dari nama profil (mis. "30D", "1H", "24JAM", "7HARI")
            $validity = $profileName;
        }
        $addSeconds = pelangganValidityToSeconds($validity);

        // Tambah masa aktif ke user pelanggan
        $extend = pelangganExtendUserComment($targetCode, $addSeconds);

        // Catat ke database income_logs sebagai voucher terpakai untuk perhitungan income
        $incomeRecorded = false;
        $incomeData     = null;
        $incomeHelper   = dirname(__DIR__) . '/db/income_logs.php';
        if (is_file($incomeHelper)) {
            require_once $incomeHelper;
            try {
                $saleDate  = date('Y-m-d');
                $saleTime  = date('H:i:s');
                $routerId  = defined('ROUTER_ID') ? max(0, (int) ROUTER_ID) : 0;
                $meta      = function_exists('incomeLogParseSellerFromComment')
                    ? incomeLogParseSellerFromComment($sellerComment)
                    : ['seller' => 'Admin', 'retail' => 0];
                $seller    = trim((string) ($meta['seller'] ?? 'Admin')) ?: 'Admin';
                $retail    = max((int) ($meta['retail'] ?? 0), (int) ($dbPkg['amount'] ?? 0));
                $margin    = max(0, (int) ($dbPkg['margin'] ?? 0));
                $netAmount = $retail > 0 ? max(0, $retail - $margin) : 0;
                if ($netAmount <= 0 && $retail > 0) {
                    $netAmount = $retail;
                }

                // Prioritaskan harga modal/jual/seller asli dari seller_voucher_logs jika ada
                if (function_exists('db')) {
                    try {
                        $st = db()->prepare(
                            'SELECT seller_name, sell_price, cost_price
                             FROM seller_voucher_logs
                             WHERE LOWER(voucher_code) = LOWER(:code)
                             ORDER BY id DESC
                             LIMIT 1'
                        );
                        $st->execute([':code' => $sellerCode]);
                        $vlog = $st->fetch(PDO::FETCH_ASSOC);
                        if ($vlog) {
                            $vSeller = trim((string) ($vlog['seller_name'] ?? ''));
                            $vSell   = max(0, (int) ($vlog['sell_price'] ?? 0));
                            $vCost   = max(0, (int) ($vlog['cost_price'] ?? 0));
                            if ($vSeller !== '') {
                                $seller = $vSeller;
                            }
                            if ($vSell > 0) {
                                $retail = $vSell;
                            }
                            if ($vCost > 0) {
                                $netAmount = $vCost;
                            }
                        }
                    } catch (Throwable) {
                        // abaikan jika tabel seller_voucher_logs tidak tersedia
                    }
                }

                if ($netAmount > 0 && function_exists('incomeLogUpsert')) {
                    $incomeRecorded = incomeLogUpsert([
                        'router_id' => $routerId,
                        'type'      => 'voucher',
                        'sale_date' => $saleDate,
                        'sale_time' => $saleTime,
                        'username'  => $sellerCode,
                        'amount'    => $netAmount,
                        'retail'    => $retail,
                        'seller'    => $seller,
                        'profile'   => $profileName !== '' ? $profileName : '-',
                    ]);
                    $incomeData = [
                        'sale_date' => $saleDate,
                        'sale_time' => $saleTime,
                        'seller'    => $seller,
                        'amount'    => $netAmount,
                        'retail'    => $retail,
                        'profile'   => $profileName !== '' ? $profileName : '-',
                    ];
                }
            } catch (Throwable $e) {
                error_log('pelangganRedeemSellerVoucher income_logs: ' . $e->getMessage());
            }
        }

        // Hapus sesi aktif voucher seller jika ada
        try {
            $actRows = api('/ip/hotspot/active/print', ['?user=' . $sellerCode]);
            foreach ($actRows as $ar) {
                $aid = trim((string) ($ar['.id'] ?? ''));
                if ($aid !== '') {
                    api('/ip/hotspot/active/remove', ['=.id=' . $aid]);
                }
            }
        } catch (Throwable) {
            // abaikan
        }

        // Langsung hapus user voucher seller dari MikroTik agar tidak bisa dipakai ulang
        api('/ip/hotspot/user/remove', [
            '=.id=' . (string) $sellerUser['.id'],
        ]);

        return [
            'seller_code'     => $sellerCode,
            'removed_user'    => true,
            'income_recorded' => $incomeRecorded,
            'income'          => $incomeData,
            'profile'         => $profileName !== '' ? $profileName : '-',
            'package_name'    => trim((string) ($dbPkg['name'] ?? $profileName ?: '-')),
            'added_seconds'   => $addSeconds,
            'added_label'     => $extend['added_label'],
            'new_comment'     => $extend['new_comment'],
            'expiry_ts'       => $extend['expiry_ts'],
        ];
    }
}

if (!function_exists('pelangganActivateUserCommentByProfile')) {
    /**
     * Aktifkan masa aktif (comment /ip/hotspot/user) sesuai validity profile
     * ketika comment masih kosong / diawali "vc" / belum berupa tanggal aktif.
     *
     * @return array{activated:bool,profile?:string,validity?:string,duration_label?:string,old_comment?:string,new_comment?:string,expiry_ts?:int,reason?:string}
     */
    function pelangganActivateUserCommentByProfile(string $code): array
    {
        $code = trim($code);
        if ($code === '') {
            return ['activated' => false, 'reason' => 'empty_code'];
        }

        $user = pelangganFindHotspotUser($code);
        if ($user === null) {
            return ['activated' => false, 'reason' => 'no_hotspot_user'];
        }

        $oldComment = trim((string) ($user['comment'] ?? ''));
        $existingTs = pelangganParseDateTimestamp($oldComment);
        $isUnused   = pelangganIsUnusedComment($oldComment);

        // Jangan timpa tanggal masa aktif yang sudah berjalan
        if ($existingTs !== null && !$isUnused) {
            return [
                'activated'   => false,
                'reason'      => 'already_active',
                'old_comment' => $oldComment,
                'expiry_ts'   => $existingTs,
            ];
        }

        $profileName = trim((string) ($user['profile'] ?? ''));
        $dbPkg       = pelangganFindDbProfile($profileName);
        $validity    = trim((string) ($dbPkg['validity'] ?? ''));
        if ($validity === '') {
            $validity = $profileName;
        }
        $addSeconds = pelangganValidityToSeconds($validity);
        $newTs      = time() + $addSeconds;
        $newComment = date('Y-m-d H:i', $newTs);

        $setArgs = [
            '=.id=' . (string) $user['.id'],
            '=comment=' . $newComment,
        ];
        if (($user['disabled'] ?? 'false') === 'true') {
            $setArgs[] = '=disabled=no';
        }

        api('/ip/hotspot/user/set', $setArgs);

        return [
            'activated'      => true,
            'profile'        => $profileName !== '' ? $profileName : 'default',
            'validity'       => $validity,
            'duration_label' => pelangganFormatDuration($addSeconds),
            'old_comment'    => $oldComment,
            'new_comment'    => $newComment,
            'expiry_ts'      => $newTs,
        ];
    }
}

if (!function_exists('pelangganEnsureSimpleQueue')) {
    /**
     * Tambahkan entri ke /queue/simple dengan parent "4.HOTSPOT" sesuai profil user hotspot.
     *
     * @return array{created:bool,name?:string,target?:string,parent?:string,max_limit?:string,comment?:string,reason?:string}
     */
    function pelangganEnsureSimpleQueue(string $code, string $ip, ?array $activation = null, string $parent = '4.HOTSPOT'): array
    {
        $code = trim($code);
        $ip   = trim($ip);

        if ($code === '') {
            return ['created' => false, 'reason' => 'empty_code'];
        }
        if ($ip === '' || filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return ['created' => false, 'reason' => 'invalid_ip'];
        }

        $target = $ip . '/32';

        // Cek apakah sudah ada queue dengan nama kode voucher atau target IP tersebut
        try {
            $byName = api('/queue/simple/print', ['?name=' . $code]);
            if (!empty($byName[0])) {
                return [
                    'created' => false,
                    'reason'  => 'already_exists',
                    'name'    => trim((string) ($byName[0]['name'] ?? $code)),
                    'target'  => trim((string) ($byName[0]['target'] ?? $target)),
                    'parent'  => trim((string) ($byName[0]['parent'] ?? $parent)),
                ];
            }
            $byTarget = api('/queue/simple/print', ['?target=' . $target]);
            if (!empty($byTarget[0])) {
                return [
                    'created' => false,
                    'reason'  => 'target_exists',
                    'name'    => trim((string) ($byTarget[0]['name'] ?? '')),
                    'target'  => trim((string) ($byTarget[0]['target'] ?? $target)),
                    'parent'  => trim((string) ($byTarget[0]['parent'] ?? $parent)),
                ];
            }
        } catch (Throwable) {
            // lanjut coba add
        }

        // Ambil comment masa aktif & max-limit dari user/profile hotspot jika tersedia
        $user         = pelangganFindHotspotUser($code);
        $queueComment = trim((string) ($activation['new_comment'] ?? ($user['comment'] ?? '')));
        if ($queueComment === '') {
            $queueComment = $code;
        }

        $maxLimit    = '';
        $profileName = trim((string) ($activation['profile'] ?? ($user['profile'] ?? '')));
        if ($profileName !== '') {
            try {
                $profRows = api('/ip/hotspot/user/profile/print', ['?name=' . $profileName]);
                if (!empty($profRows[0]['rate-limit'])) {
                    $rawRate  = trim((string) $profRows[0]['rate-limit']);
                    $maxLimit = trim(explode(' ', $rawRate, 2)[0]);
                }
            } catch (Throwable) {
                // abaikan
            }
        }

        $args = [
            '=name=' . $code,
            '=target=' . $target,
            '=parent=' . $parent,
            '=comment=' . $queueComment,
        ];
        if ($maxLimit !== '') {
            $args[] = '=max-limit=' . $maxLimit;
        }

        api('/queue/simple/add', $args);

        return [
            'created'   => true,
            'name'      => $code,
            'target'    => $target,
            'parent'    => $parent,
            'max_limit' => $maxLimit,
            'comment'   => $queueComment,
        ];
    }
}

if (!function_exists('pelangganLogoutVoucherDevice')) {
    /**
     * Logout perangkat pelanggan voucher (khusus non simple-queue):
     *   - Hapus /ip/hotspot/ip-binding
     *   - Hapus /ip/hotspot/active
     *   - Hapus /ip/hotspot/host
     *   - Kosongkan / hapus mac-address di /ip/hotspot/user (user & /queue/simple tetap dibiarkan)
     *
     * @return array{removed_bindings:int,removed_active:int,removed_hosts:int,cleared_user_mac:bool,macs:string[],ips:string[]}
     */
    function pelangganLogoutVoucherDevice(string $code, string $hintIp = ''): array
    {
        $code   = trim($code);
        $hintIp = trim($hintIp);

        $bindingIds = [];
        $activeIds  = [];
        $hostIds    = [];
        $macs       = [];
        $ips        = [];

        $addMac = static function (string $m) use (&$macs): void {
            $m = strtoupper(trim($m));
            if ($m !== '' && $m !== '00:00:00:00:00:00' && !in_array($m, $macs, true)) {
                $macs[] = $m;
            }
        };
        $addIp = static function (string $ip) use (&$ips): void {
            $ip = trim($ip);
            if ($ip !== '' && filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false && !in_array($ip, $ips, true)) {
                $ips[] = $ip;
            }
        };

        $detected = pelangganDetectClientNetwork($hintIp);
        $addMac((string) ($detected['mac'] ?? ''));
        $addIp((string) ($detected['ip'] ?? ''));

        // 1. Cari IP-Binding berdasarkan comment kode voucher
        if ($code !== '') {
            try {
                $rows = api('/ip/hotspot/ip-binding/print', ['?comment=' . $code]);
                foreach ($rows as $r) {
                    $id = trim((string) ($r['.id'] ?? ''));
                    if ($id !== '' && !isset($bindingIds[$id])) {
                        $bindingIds[$id] = true;
                    }
                    $addMac((string) ($r['mac-address'] ?? ''));
                    $addIp((string) ($r['address'] ?? ''));
                    $addIp((string) ($r['to-address'] ?? ''));
                }
            } catch (Throwable) {
                // abaikan
            }
        }

        // 2. Cari IP-Binding berdasarkan MAC perangkat (jika comment cocok / kosong)
        foreach ($macs as $m) {
            try {
                $rows = api('/ip/hotspot/ip-binding/print', ['?mac-address=' . $m]);
                foreach ($rows as $r) {
                    $cmt = trim((string) ($r['comment'] ?? ''));
                    if ($cmt === '' || strcasecmp($cmt, $code) === 0) {
                        $id = trim((string) ($r['.id'] ?? ''));
                        if ($id !== '' && !isset($bindingIds[$id])) {
                            $bindingIds[$id] = true;
                        }
                        $addIp((string) ($r['address'] ?? ''));
                        $addIp((string) ($r['to-address'] ?? ''));
                    }
                }
            } catch (Throwable) {
                // abaikan
            }
        }

        // 3. Cari sesi aktif berdasarkan user kode voucher
        if ($code !== '') {
            try {
                $rows = api('/ip/hotspot/active/print', ['?user=' . $code]);
                foreach ($rows as $r) {
                    $id = trim((string) ($r['.id'] ?? ''));
                    if ($id !== '' && !isset($activeIds[$id])) {
                        $activeIds[$id] = true;
                    }
                    $addMac((string) ($r['mac-address'] ?? ''));
                    $addIp((string) ($r['address'] ?? ''));
                }
            } catch (Throwable) {
                // abaikan
            }
        }

        // 4. Cari host hotspot terkait MAC / IP / comment
        if ($code !== '') {
            try {
                $rows = api('/ip/hotspot/host/print', ['?comment=' . $code]);
                foreach ($rows as $r) {
                    $id = trim((string) ($r['.id'] ?? ''));
                    if ($id !== '' && !isset($hostIds[$id])) {
                        $hostIds[$id] = true;
                    }
                    $addMac((string) ($r['mac-address'] ?? ''));
                    $addIp((string) ($r['address'] ?? ''));
                }
            } catch (Throwable) {
                // abaikan
            }
        }
        foreach ($macs as $m) {
            try {
                $rows = api('/ip/hotspot/host/print', ['?mac-address=' . $m]);
                foreach ($rows as $r) {
                    $id = trim((string) ($r['.id'] ?? ''));
                    if ($id !== '' && !isset($hostIds[$id])) {
                        $hostIds[$id] = true;
                    }
                }
            } catch (Throwable) {
                // abaikan
            }
        }
        foreach ($ips as $ip) {
            try {
                $rows = api('/ip/hotspot/host/print', ['?address=' . $ip]);
                foreach ($rows as $r) {
                    $id = trim((string) ($r['.id'] ?? ''));
                    if ($id !== '' && !isset($hostIds[$id])) {
                        $hostIds[$id] = true;
                    }
                }
            } catch (Throwable) {
                // abaikan
            }
        }

        $removedBindings = 0;
        foreach (array_keys($bindingIds) as $id) {
            try {
                api('/ip/hotspot/ip-binding/remove', ['=.id=' . $id]);
                $removedBindings++;
            } catch (Throwable) {
                // abaikan
            }
        }

        $removedActive = 0;
        foreach (array_keys($activeIds) as $id) {
            try {
                api('/ip/hotspot/active/remove', ['=.id=' . $id]);
                $removedActive++;
            } catch (Throwable) {
                // abaikan
            }
        }

        $removedHosts = 0;
        foreach (array_keys($hostIds) as $id) {
            try {
                api('/ip/hotspot/host/remove', ['=.id=' . $id]);
                $removedHosts++;
            } catch (Throwable) {
                // abaikan
            }
        }

        // Hapus mac-address saja di /ip/hotspot/user (jangan hapus user & jangan sentuh /queue/simple)
        $clearedUserMac = false;
        if ($code !== '') {
            try {
                $hsUser = pelangganFindHotspotUser($code);
                if ($hsUser !== null && !empty($hsUser['.id'])) {
                    $userMac = strtoupper(trim((string) ($hsUser['mac-address'] ?? '')));
                    if ($userMac !== '' && $userMac !== '00:00:00:00:00:00') {
                        api('/ip/hotspot/user/set', [
                            '=.id=' . (string) $hsUser['.id'],
                            '=mac-address=00:00:00:00:00:00',
                        ]);
                        $clearedUserMac = true;
                    }
                }
            } catch (Throwable) {
                // abaikan
            }
        }

        return [
            'removed_bindings' => $removedBindings,
            'removed_active'   => $removedActive,
            'removed_hosts'    => $removedHosts,
            'cleared_user_mac' => $clearedUserMac,
            'macs'             => $macs,
            'ips'              => $ips,
        ];
    }
}

if (!function_exists('pelangganCreateBindingLogin')) {
    /**
     * Daftarkan IP-Binding otomatis (cukup MAC, server=all, type=bypassed, comment=kode voucher).
     * Setelah binding berhasil:
     *   1. Aktifkan comment masa aktif /ip/hotspot/user sesuai profile.
     *   2. Tambahkan otomatis ke /queue/simple dengan parent "4.HOTSPOT".
     */
    function pelangganCreateBindingLogin(string $code, string $ip = '', string $mac = ''): array
    {
        $code = trim($code);
        if ($code === '' || strlen($code) < 2 || strlen($code) > 48) {
            throw new InvalidArgumentException('Kode voucher harus 2–48 karakter.');
        }
        if (!preg_match('/^[A-Za-z0-9._-]+$/', $code)) {
            throw new InvalidArgumentException('Kode voucher hanya boleh huruf, angka, titik, strip, atau garis bawah.');
        }

        $detected = pelangganDetectClientNetwork($ip);
        $useIp    = trim($ip !== '' ? $ip : $detected['ip']);
        $useMac   = strtoupper(trim($mac !== '' ? $mac : $detected['mac']));

        // Cek apakah sudah pernah di-binding dengan comment tersebut
        $existing = pelangganFindIpBindingByComment($code);
        if ($existing !== null) {
            $activation = null;
            try {
                $activation = pelangganActivateUserCommentByProfile($code);
            } catch (Throwable) {
                // abaikan
            }
            $queue = null;
            if ($useIp !== '') {
                try {
                    $queue = pelangganEnsureSimpleQueue($code, $useIp, $activation, '4.HOTSPOT');
                } catch (Throwable) {
                    // abaikan
                }
            }
            return [
                'created'    => false,
                'binding'    => $existing,
                'ip'         => $useIp !== '' ? $useIp : trim((string) ($existing['address'] ?? '')),
                'mac'        => strtoupper(trim((string) ($existing['mac-address'] ?? $useMac))),
                'server'     => trim((string) ($existing['server'] ?? 'all')),
                'activation' => $activation,
                'queue'      => $queue,
            ];
        }

        if ($useIp !== '' && filter_var($useIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            throw new InvalidArgumentException('Format IP Address tidak valid.');
        }
        if ($useMac !== '' && !preg_match('/^([0-9A-F]{2}:){5}[0-9A-F]{2}$/', $useMac)) {
            throw new InvalidArgumentException('Format MAC Address tidak valid (contoh: AA:BB:CC:DD:EE:FF).');
        }
        if ($useIp === '' && $useMac === '') {
            throw new RuntimeException('IP atau MAC perangkat tidak terdeteksi. Silakan isi MAC/IP perangkat Anda.');
        }

        // Binding cukup MAC dengan server=all (fallback address hanya jika MAC kosong)
        $args = [
            '=type=bypassed',
            '=server=all',
            '=comment=' . $code,
        ];
        if ($useMac !== '') {
            $args[] = '=mac-address=' . $useMac;
        } elseif ($useIp !== '') {
            $args[] = '=address=' . $useIp;
        }

        api('/ip/hotspot/ip-binding/add', $args);

        $activation = null;
        try {
            $activation = pelangganActivateUserCommentByProfile($code);
        } catch (Throwable) {
            // abaikan
        }

        $queue = null;
        if ($useIp !== '') {
            try {
                $queue = pelangganEnsureSimpleQueue($code, $useIp, $activation, '4.HOTSPOT');
            } catch (Throwable) {
                // abaikan
            }
        }

        return [
            'created'    => true,
            'ip'         => $useIp,
            'mac'        => $useMac,
            'server'     => 'all',
            'comment'    => $code,
            'activation' => $activation,
            'queue'      => $queue,
        ];
    }
}

if (!function_exists('pelangganAcsConfig')) {
    /**
     * Ambil konfigurasi server GenieACS aktif dari database (db/acs_servers.php / app_settings / ACS_URL).
     * @return array{base:string,headers:string[]}|null
     */
    function pelangganAcsConfig(): ?array
    {
        $acsUrl  = '';
        $acsAuth = [];
        $acsFile = dirname(__DIR__) . '/db/acs_servers.php';
        if (is_file($acsFile)) {
            require_once $acsFile;
            try {
                $srv = function_exists('acsServersGetActive') ? acsServersGetActive() : null;
                if (is_array($srv) && strtolower((string) ($srv['server_type'] ?? 'genieacs')) === 'genieacs' && trim((string) ($srv['url'] ?? '')) !== '') {
                    $acsUrl  = rtrim(trim((string) $srv['url']), '/');
                    $acsAuth = $srv;
                } elseif (function_exists('acsServersList')) {
                    foreach (acsServersList() as $item) {
                        if (strtolower((string) ($item['server_type'] ?? 'genieacs')) === 'genieacs' && trim((string) ($item['url'] ?? '')) !== '') {
                            $acsUrl  = rtrim(trim((string) $item['url']), '/');
                            $acsAuth = $item;
                            break;
                        }
                    }
                }
            } catch (Throwable) {
                // fallback
            }
        }
        if ($acsUrl === '' && function_exists('db')) {
            try {
                $st = db()->query("SELECT \"value\" FROM app_settings WHERE \"key\" IN ('acs_url','genieacs_url') AND \"value\" != '' LIMIT 1");
                if ($st) {
                    $acsUrl = rtrim(trim((string) $st->fetchColumn()), '/');
                }
            } catch (Throwable) {
                // fallback
            }
        }
        if ($acsUrl === '' && defined('ACS_URL')) {
            $acsUrl = rtrim(trim((string) ACS_URL), '/');
        }
        if ($acsUrl === '' && defined('ROUTER_HOST') && trim((string) ROUTER_HOST) !== '') {
            $acsUrl = 'http://' . trim((string) ROUTER_HOST) . ':7557';
        }
        if ($acsUrl === '') {
            return null;
        }
        if (!preg_match('#^https?://#i', $acsUrl)) {
            $acsUrl = 'http://' . $acsUrl;
        }
        $base = preg_replace('#/devices/?$#i', '', $acsUrl) ?: $acsUrl;

        $headers = ['Accept: application/json'];
        $tok = trim((string) ($acsAuth['api_token'] ?? ''));
        $usr = trim((string) ($acsAuth['username'] ?? ''));
        $pwd = (string) ($acsAuth['password'] ?? '');
        if ($tok !== '') {
            $headers[] = 'Authorization: Bearer ' . $tok;
        } elseif ($usr !== '') {
            $headers[] = 'Authorization: Basic ' . base64_encode($usr . ':' . $pwd);
        }

        return ['base' => rtrim($base, '/'), 'headers' => $headers];
    }
}

if (!function_exists('pelangganAcsGetNested')) {
    function pelangganAcsGetNested(array $src, array $path): string
    {
        $cur = $src;
        foreach ($path as $seg) {
            if (!is_array($cur) || !array_key_exists($seg, $cur)) {
                return '';
            }
            $cur = $cur[$seg];
        }
        if (is_array($cur)) {
            return trim((string) ($cur['_value'] ?? ''));
        }
        return trim((string) $cur);
    }
}

if (!function_exists('pelangganAcsFirst')) {
    function pelangganAcsFirst(array $dev, array $paths, array $skip = []): string
    {
        $skipL = array_map('strtolower', $skip);
        foreach ($paths as $p) {
            $v = pelangganAcsGetNested($dev, $p);
            if ($v !== '' && !in_array(strtolower($v), $skipL, true)) {
                return $v;
            }
        }
        return '';
    }
}

if (!function_exists('pelangganResolvePppoeNames')) {
    /**
     * Resolusi username PPPoE dari IP target queue dengan mencocokkan:
     *   1. /ppp/secret (remote-address == target IP)
     *   2. /ppp/active (address == target IP)
     *
     * @return string[]
     */
    function pelangganResolvePppoeNames(string $targetIp): array
    {
        $targetIp = trim(explode('/', $targetIp, 2)[0]);
        if ($targetIp === '' || $targetIp === '-' || filter_var($targetIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) === false) {
            return [];
        }

        $names = [];
        $seen  = [];
        $add   = static function (string $n) use (&$names, &$seen): void {
            $n = trim($n);
            $k = strtolower($n);
            if ($n !== '' && !isset($seen[$k])) {
                $seen[$k] = true;
                $names[]  = $n;
            }
        };

        try {
            $secrets = api('/ppp/secret/print', ['?remote-address=' . $targetIp]);
            foreach ($secrets as $s) {
                $ra = trim(explode('/', (string) ($s['remote-address'] ?? ''), 2)[0]);
                if ($ra === $targetIp) {
                    $add((string) ($s['name'] ?? ''));
                }
            }
        } catch (Throwable) {
            // abaikan
        }

        try {
            $actives = api('/ppp/active/print', ['?address=' . $targetIp]);
            foreach ($actives as $a) {
                $ad = trim(explode('/', (string) ($a['address'] ?? ''), 2)[0]);
                if ($ad === $targetIp) {
                    $add((string) ($a['name'] ?? ''));
                }
            }
        } catch (Throwable) {
            // abaikan
        }

        return $names;
    }
}

if (!function_exists('pelangganAcsFindOnt')) {
    /**
     * Cari ONT milik pelanggan di GenieACS berdasarkan:
     *   target IP == /ppp/secret remote-address / /ppp/active address == PPPoE name == ACS
     *
     * @param string|string[] $pppoeUser
     */
    function pelangganAcsFindOnt(string $ip = '', string|array $pppoeUser = '', string $nameHint = ''): array
    {
        $cfg = pelangganAcsConfig();
        if ($cfg === null || !function_exists('curl_init')) {
            return [
                'ok'      => false,
                'is_ont'  => false,
                'message' => 'Data router ONT belum tersedia.',
            ];
        }

        $ch = curl_init($cfg['base'] . '/devices');
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 6,
            CURLOPT_CONNECTTIMEOUT => 3,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_HTTPHEADER     => $cfg['headers'],
        ]);
        $resp = curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlErr  = curl_error($ch);
        curl_close($ch);

        if ($resp === false || $httpCode < 200 || $httpCode >= 300) {
            return [
                'ok'      => false,
                'is_ont'  => false,
                'message' => 'Tidak dapat terhubung ke server ACS' . ($httpCode > 0 ? " (HTTP {$httpCode})" : ($curlErr !== '' ? " ({$curlErr})" : '')) . '.',
            ];
        }

        $arr = json_decode((string) $resp, true);
        if (!is_array($arr)) {
            return [
                'ok'      => false,
                'is_ont'  => false,
                'message' => 'Respons ACS tidak valid.',
            ];
        }

        $uListRaw = is_array($pppoeUser) ? $pppoeUser : [$pppoeUser];
        $uLowers  = [];
        foreach ($uListRaw as $uItem) {
            $uClean = strtolower(trim((string) $uItem));
            if ($uClean !== '' && !in_array($uClean, $uLowers, true)) {
                $uLowers[] = $uClean;
            }
        }
        $ipTrim = trim(explode('/', $ip, 2)[0]);
        $cUpper = strtoupper(trim($nameHint));
        $dev    = null;

        foreach ($arr as $cand) {
            if (!is_array($cand)) {
                continue;
            }
            if ($uLowers !== []) {
                $users = [
                    pelangganAcsGetNested($cand, ['VirtualParameters', 'pppoeUsername']),
                    pelangganAcsGetNested($cand, ['VirtualParameters', 'pppoeUsername2']),
                    pelangganAcsGetNested($cand, ['InternetGatewayDevice', 'WANDevice', '1', 'WANConnectionDevice', '1', 'WANPPPConnection', '1', 'Username']),
                    pelangganAcsGetNested($cand, ['InternetGatewayDevice', 'WANDevice', '1', 'WANConnectionDevice', '1', 'WANPPPConnection', '2', 'Username']),
                    pelangganAcsGetNested($cand, ['InternetGatewayDevice', 'WANDevice', '1', 'WANConnectionDevice', '2', 'WANPPPConnection', '1', 'Username']),
                    pelangganAcsGetNested($cand, ['InternetGatewayDevice', 'WANDevice', '1', 'WANConnectionDevice', '3', 'WANPPPConnection', '1', 'Username']),
                    pelangganAcsGetNested($cand, ['InternetGatewayDevice', 'WANDevice', '1', 'WANConnectionDevice', '4', 'WANPPPConnection', '1', 'Username']),
                ];
                foreach ($users as $cu) {
                    if ($cu !== '' && in_array(strtolower($cu), $uLowers, true)) {
                        $dev = $cand;
                        break 2;
                    }
                }
            }
            if ($ipTrim !== '' && $ipTrim !== '-' && $ipTrim !== '0.0.0.0') {
                $ips = [
                    pelangganAcsGetNested($cand, ['VirtualParameters', 'get_active_ip']),
                    pelangganAcsGetNested($cand, ['VirtualParameters', 'pppoeIP']),
                    trim((string) ($cand['_remoteIp'] ?? '')),
                    pelangganAcsGetNested($cand, ['InternetGatewayDevice', 'WANDevice', '1', 'WANConnectionDevice', '1', 'WANPPPConnection', '1', 'ExternalIPAddress']),
                    pelangganAcsGetNested($cand, ['InternetGatewayDevice', 'WANDevice', '1', 'WANConnectionDevice', '1', 'WANPPPConnection', '2', 'ExternalIPAddress']),
                    pelangganAcsGetNested($cand, ['InternetGatewayDevice', 'WANDevice', '1', 'WANConnectionDevice', '1', 'WANIPConnection', '1', 'ExternalIPAddress']),
                    pelangganAcsGetNested($cand, ['InternetGatewayDevice', 'WANDevice', '1', 'WANConnectionDevice', '1', 'WANIPConnection', '2', 'ExternalIPAddress']),
                ];
                foreach ($ips as $ci) {
                    if ($ci !== '' && $ci !== '0.0.0.0' && $ci === $ipTrim) {
                        $dev = $cand;
                        break 2;
                    }
                }
            }
            $sn = strtoupper(pelangganAcsGetNested($cand, ['_deviceId', '_SerialNumber']));
            if ($sn !== '' && strlen($sn) >= 6 && $cUpper !== '' && str_contains($cUpper, $sn)) {
                $dev = $cand;
                break;
            }
        }

        if (!is_array($dev)) {
            return [
                'ok'      => true,
                'is_ont'  => false,
                'message' => 'Router belum terdeteksi di ACS.',
                'router'  => null,
            ];
        }

        $model  = pelangganAcsGetNested($dev, ['_deviceId', '_ProductClass']);
        $vendor = pelangganAcsGetNested($dev, ['_deviceId', '_Manufacturer']);
        $routerLabel = trim($vendor . ' ' . $model);

        $rawRx = pelangganAcsFirst($dev, [
            ['VirtualParameters', 'rx_power'],
            ['VirtualParameters', 'RXPower'],
            ['VirtualParameters', 'rxPower'],
            ['InternetGatewayDevice', 'WANDevice', '1', 'X_ZTE-COM_WANPONInterfaceConfig', 'RXPower'],
            ['InternetGatewayDevice', 'WANDevice', '1', 'X_CT-COM_GponInterfaceConfig', 'RXPower'],
            ['InternetGatewayDevice', 'WANDevice', '1', 'X_CT-COM_EponInterfaceConfig', 'RXPower'],
            ['InternetGatewayDevice', 'WANDevice', '1', 'X_ZTE-COM_GponInterfaceConfig', 'RXPower'],
            ['InternetGatewayDevice', 'WANDevice', '1', 'X_GponInterafceConfig', 'RXPower'],
            ['InternetGatewayDevice', 'WANDevice', '1', 'X_ZTE-COM_OpticalInfo', 'RxPower'],
            ['InternetGatewayDevice', 'WANDevice', '1', 'X_FH_GponInterfaceConfig', 'RXPower'],
            ['InternetGatewayDevice', 'WANDevice', '1', 'X_HW_GponInterfaceConfig', 'RXPower'],
        ], ['0', '-']);
        if ($rawRx !== '' && !str_contains(strtolower($rawRx), 'dbm')) {
            $rawRx .= ' dBm';
        }

        $rawTemp = pelangganAcsFirst($dev, [
            ['VirtualParameters', 'temp'],
            ['VirtualParameters', 'gettemp'],
            ['VirtualParameters', 'temperature'],
            ['InternetGatewayDevice', 'WANDevice', '1', 'X_ZTE-COM_WANPONInterfaceConfig', 'TransceiverTemperature'],
            ['InternetGatewayDevice', 'WANDevice', '1', 'X_CT-COM_GponInterfaceConfig', 'TransceiverTemperature'],
        ], ['0', '-']);
        if ($rawTemp !== '' && !str_contains($rawTemp, '°')) {
            $rawTemp .= ' °C';
        }

        $uptime = pelangganAcsFirst($dev, [
            ['VirtualParameters', 'getdeviceuptime'],
            ['VirtualParameters', 'uptime'],
        ]);

        $ssid = pelangganAcsFirst($dev, [
            ['VirtualParameters', 'ssid'],
            ['VirtualParameters', 'SSID'],
            ['InternetGatewayDevice', 'LANDevice', '1', 'WLANConfiguration', '1', 'SSID'],
            ['InternetGatewayDevice', 'LANDevice', '1', 'WLANConfiguration', '5', 'SSID'],
            ['Device', 'WiFi', 'SSID', '1', 'SSID'],
        ]);

        $wifiPass = pelangganAcsFirst($dev, [
            ['VirtualParameters', 'wifi_pass'],
            ['VirtualParameters', 'WIFIPass'],
            ['VirtualParameters', 'wifiPassword'],
            ['InternetGatewayDevice', 'LANDevice', '1', 'WLANConfiguration', '1', 'PreSharedKey', '1', 'KeyPassphrase'],
            ['InternetGatewayDevice', 'LANDevice', '1', 'WLANConfiguration', '1', 'KeyPassphrase'],
            ['InternetGatewayDevice', 'LANDevice', '1', 'WLANConfiguration', '5', 'PreSharedKey', '1', 'KeyPassphrase'],
            ['Device', 'WiFi', 'AccessPoint', '1', 'Security', 'KeyPassphrase'],
        ]);

        return [
            'ok'      => true,
            'is_ont'  => true,
            'message' => '',
            'router'  => [
                'device_id' => (string) ($dev['_id'] ?? ''),
                'name'      => $routerLabel !== '' ? $routerLabel : 'ONT',
                'rx'        => $rawRx !== '' ? $rawRx : '-',
                'temp'      => $rawTemp !== '' ? $rawTemp : '-',
                'uptime'    => $uptime !== '' ? $uptime : '-',
                'ssid'      => $ssid !== '' ? $ssid : '-',
                'wifi_pass' => $wifiPass,
            ],
        ];
    }
}

if (!function_exists('pelangganAcsSetWifi')) {
    /**
     * Kirim pembaruan SSID & password WiFi ke GenieACS (setParameterValues).
     */
    function pelangganAcsSetWifi(string $deviceId, string $newSsid, string $newPass = ''): array
    {
        $cfg = pelangganAcsConfig();
        if ($cfg === null || !function_exists('curl_init')) {
            throw new RuntimeException('Server ACS belum dikonfigurasi.');
        }
        $deviceId = trim($deviceId);
        $newSsid  = trim($newSsid);
        $newPass  = trim($newPass);
        if ($deviceId === '') {
            throw new RuntimeException('Perangkat ONT tidak ditemukan.');
        }
        if ($newSsid === '' || strlen($newSsid) > 32) {
            throw new InvalidArgumentException('Nama WiFi wajib diisi (maks. 32 karakter).');
        }
        if ($newPass !== '' && (strlen($newPass) < 8 || strlen($newPass) > 63)) {
            throw new InvalidArgumentException('Sandi WiFi minimal 8 karakter (kosongkan jika tidak diubah).');
        }

        $params = [
            ['InternetGatewayDevice.LANDevice.1.WLANConfiguration.1.SSID', $newSsid, 'xsd:string'],
        ];
        if ($newPass !== '') {
            $params[] = ['InternetGatewayDevice.LANDevice.1.WLANConfiguration.1.PreSharedKey.1.KeyPassphrase', $newPass, 'xsd:string'];
            $params[] = ['InternetGatewayDevice.LANDevice.1.WLANConfiguration.1.KeyPassphrase', $newPass, 'xsd:string'];
        }

        $payload = json_encode([
            'name'            => 'setParameterValues',
            'parameterValues' => $params,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        $headers = array_merge($cfg['headers'], ['Content-Type: application/json']);
        $url     = $cfg['base'] . '/devices/' . rawurlencode($deviceId) . '/tasks?connection_request';

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST           => true,
            CURLOPT_POSTFIELDS     => $payload,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT        => 8,
            CURLOPT_CONNECTTIMEOUT => 4,
            CURLOPT_SSL_VERIFYPEER => false,
            CURLOPT_SSL_VERIFYHOST => 0,
            CURLOPT_HTTPHEADER     => $headers,
        ]);
        curl_exec($ch);
        $httpCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err      = curl_error($ch);
        curl_close($ch);

        if ($httpCode >= 200 && $httpCode < 300) {
            return [
                'ok'      => true,
                'queued'  => ($httpCode === 202),
                'message' => $httpCode === 202
                    ? 'Permintaan ganti WiFi dikirim (menunggu ONT online).'
                    : 'Nama & sandi WiFi berhasil diperbarui.',
            ];
        }
        throw new RuntimeException('Gagal mengirim perintah WiFi (' . ($err !== '' ? $err : 'HTTP ' . $httpCode) . ').');
    }
}
